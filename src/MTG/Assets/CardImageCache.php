<?php

declare(strict_types=1);

/*
 * This file is a part of the DiscordPHP-MTG project.
 *
 * Copyright (c) 2025-present Valithor Obsidion <valithor@discordphp.org>
 *
 * This file is subject to the MIT license that is bundled
 * with this source code in the LICENSE.md file.
 */

namespace MTG\Assets;

use MTG\Http\BrowserFactory;
use MTG\Parts\Card;
use Psr\Http\Message\ResponseInterface;
use React\EventLoop\Loop;
use React\EventLoop\LoopInterface;
use React\Promise\Deferred;
use React\Promise\PromiseInterface;
use React\Socket\ConnectionInterface;

use function React\Promise\reject;
use function React\Promise\resolve;

/**
 * Reusable two-tier (RAM + disk LRU) non-blocking Scryfall card art cache and
 * chunked HTTP streamer.
 *
 * Disk layout (`{cacheDir}/{size}/{face}/{id[0]}/{id[1]}/{id}.webp`) is shared
 * with `MTGPocket` and Civ13's `discord_activity` gateway so multiple services
 * can share one warm cache directory without re-downloading Scryfall art.
 *
 * @since 1.2.0
 */
final class CardImageCache
{
    public const string DEFAULT_CARDS_URL = 'https://cards.scryfall.io';
    public const string DEFAULT_BACKS_URL = 'https://backs.scryfall.io';
    public const string CLASSIC_BACK_ID = '0aeebaf5-8c7d-4636-9e82-8c27447861f7';

    public const int MAX_CARD_BYTES = 5 * 1024 * 1024;
    public const int DEFAULT_RAM_BYTES = 32 * 1024 * 1024;
    public const int DEFAULT_DISK_BYTES = 256 * 1024 * 1024;
    public const int STREAM_CHUNK_BYTES = 16_384;

    /** @var list<string> */
    public const array ALLOWED_SIZES = ['small', 'normal', 'large', 'art_crop', 'border_crop'];

    /** @var list<string> */
    public const array ALLOWED_FACES = ['front', 'back', 'cardback'];

    private const string UUID_PATTERN = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

    private readonly string $cacheDir;
    private readonly LoopInterface $loop;
    private readonly string $cardsUrl;
    private readonly string $backsUrl;

    /** @var ?\Closure(string, array<string, string>): PromiseInterface<array{status: int, contentType: string, body: string}> */
    private ?\Closure $fetcher;

    /** @var array<string, array{body: string, contentType: string, etag: string, bytes: int}> */
    private array $ram = [];
    private int $ramBytes = 0;

    /** @var array<string, int>|null */
    private ?array $diskIndex = null;
    private int $diskBytes = 0;

    /** @var array<string, PromiseInterface<array{body: string, contentType: string, etag: string, cache: string}>> */
    private array $pending = [];

    /** @var list<array{spec: array{size: string, face: string, id: string}, deferred: Deferred<array{body: string, contentType: string, etag: string, cache: string}>, priority: bool}> */
    private array $fetchQueue = [];
    private int $inFlight = 0;
    private float $lastUpstreamAt = 0.0;
    private bool $pacingScheduled = false;

    /** @var array<string, array{size: string, face: string, id: string}> */
    private array $warmQueue = [];
    private bool $warmScheduled = false;

    private int $ramHits = 0;
    private int $diskHits = 0;
    private int $misses = 0;
    private int $errors = 0;
    private int $warmDone = 0;

    public function __construct(
        string $cacheDir,
        ?LoopInterface $loop = null,
        ?callable $fetcher = null,
        private readonly int $maxRamBytes = self::DEFAULT_RAM_BYTES,
        private readonly int $maxDiskBytes = self::DEFAULT_DISK_BYTES,
        private readonly int $maxConcurrency = 4,
        private readonly float $minSpacingSeconds = 0.06,
        string $cardsUrl = self::DEFAULT_CARDS_URL,
        string $backsUrl = self::DEFAULT_BACKS_URL,
        private readonly string $userAgent = 'DiscordPHP-MTG-AssetCache/1.0',
    ) {
        if ($cacheDir === '' || str_contains($cacheDir, "\0")) {
            throw new \InvalidArgumentException('cacheDir must be a non-empty path.');
        }
        $this->cacheDir = rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $cacheDir), DIRECTORY_SEPARATOR);
        $this->loop = $loop ?? Loop::get();
        $this->cardsUrl = rtrim($cardsUrl, '/');
        $this->backsUrl = rtrim($backsUrl, '/');
        $this->fetcher = $fetcher !== null ? \Closure::fromCallable($fetcher) : null;
    }

    /**
     * Validates and normalizes a `{size, face, id}` specification.
     *
     * @return array{size: string, face: string, id: string}|null
     */
    public static function normalizeSpec(string $size, string $face, string $id): ?array
    {
        $size = strtolower(trim($size));
        $face = strtolower(trim($face));
        $id = strtolower(trim($id));

        if (! in_array($size, self::ALLOWED_SIZES, true) || ! in_array($face, self::ALLOWED_FACES, true)) {
            return null;
        }
        if (preg_match(self::UUID_PATTERN, $id) !== 1) {
            return null;
        }

        return ['size' => $size, 'face' => $face, 'id' => $id];
    }

    /**
     * @param array{size: string, face: string, id: string} $spec
     */
    public function upstreamUrl(array $spec): string
    {
        $base = $spec['face'] === 'cardback'
            ? "{$this->backsUrl}/{$spec['size']}"
            : "{$this->cardsUrl}/{$spec['size']}/{$spec['face']}";

        return "{$base}/{$spec['id'][0]}/{$spec['id'][1]}/{$spec['id']}.jpg";
    }

    /**
     * @param array{size: string, face: string, id: string} $spec
     */
    public function diskPath(array $spec): string
    {
        $rel = implode(DIRECTORY_SEPARATOR, [
            $spec['size'],
            $spec['face'],
            $spec['id'][0],
            $spec['id'][1],
            $spec['id'].'.webp',
        ]);
        $target = $this->cacheDir.DIRECTORY_SEPARATOR.$rel;
        if (! str_starts_with($target, $this->cacheDir.DIRECTORY_SEPARATOR) || str_contains($rel, '..')) {
            throw new \RuntimeException('Resolved card cache path escapes cacheDir.');
        }

        return $target;
    }

    /**
     * Returns a cached image synchronously from RAM or disk, or null on miss.
     *
     * @param array{size: string, face: string, id: string} $spec
     *
     * @return array{body: string, contentType: string, etag: string, cache: string}|null
     */
    public function getCached(array $spec): ?array
    {
        $key = self::cacheKey($spec);
        if (isset($this->ram[$key])) {
            $entry = $this->ram[$key];
            unset($this->ram[$key]);
            $this->ram[$key] = $entry;
            ++$this->ramHits;

            return [
                'body' => $entry['body'],
                'contentType' => $entry['contentType'],
                'etag' => $entry['etag'],
                'cache' => 'RAM',
            ];
        }

        $target = $this->diskPath($spec);
        if (! is_file($target)) {
            return null;
        }
        $body = @file_get_contents($target);
        if (! is_string($body) || $body === '') {
            return null;
        }

        @touch($target);
        $this->touchDiskIndex($target, strlen($body));
        $contentType = self::detectImageContentType($body);
        $etag = self::makeEtag($spec, $body);
        $this->putRam($key, $body, $contentType, $etag);
        ++$this->diskHits;

        return [
            'body' => $body,
            'contentType' => $contentType,
            'etag' => $etag,
            'cache' => 'DISK',
        ];
    }

    /**
     * Fetches a card image from RAM, disk, or asynchronously from Scryfall.
     *
     * @param array{size: string, face: string, id: string} $spec
     *
     * @return PromiseInterface<array{body: string, contentType: string, etag: string, cache: string}>
     */
    public function get(array $spec, bool $priority = true): PromiseInterface
    {
        $cached = $this->getCached($spec);
        if ($cached !== null) {
            return resolve($cached);
        }

        $key = self::cacheKey($spec);
        if (isset($this->pending[$key])) {
            return $this->pending[$key];
        }

        /** @var Deferred<array{body: string, contentType: string, etag: string, cache: string}> $deferred */
        $deferred = new Deferred();
        $promise = $deferred->promise()->finally(function () use ($key): void {
            unset($this->pending[$key]);
        });
        $this->pending[$key] = $promise;

        $item = ['spec' => $spec, 'deferred' => $deferred, 'priority' => $priority];
        if ($priority) {
            array_unshift($this->fetchQueue, $item);
        } else {
            $this->fetchQueue[] = $item;
        }
        $this->pumpQueue();

        return $promise;
    }

    /**
     * Streams a card asset response over a ReactPHP connection in non-blocking chunks.
     *
     * @param array{size: string, face: string, id: string} $spec
     */
    public function streamTo(ConnectionInterface $conn, array $spec, string $method = 'GET', string $ifNoneMatch = ''): void
    {
        $isHead = strtoupper($method) === 'HEAD';
        $this->get($spec, true)->then(
            function (array $asset) use ($conn, $isHead, $ifNoneMatch): void {
                if (! $conn->isWritable()) {
                    return;
                }
                if ($ifNoneMatch !== '' && self::etagMatches($ifNoneMatch, $asset['etag'])) {
                    $conn->end(
                        "HTTP/1.1 304 Not Modified\r\n"
                        ."ETag: {$asset['etag']}\r\n"
                        ."Cache-Control: public, max-age=31536000, immutable\r\n"
                        ."X-Cache: {$asset['cache']}\r\n"
                        ."Connection: close\r\n\r\n"
                    );

                    return;
                }

                $length = strlen($asset['body']);
                $header = "HTTP/1.1 200 OK\r\n"
                    ."Content-Type: {$asset['contentType']}\r\n"
                    ."Content-Length: {$length}\r\n"
                    ."ETag: {$asset['etag']}\r\n"
                    ."Cache-Control: public, max-age=31536000, immutable\r\n"
                    ."X-Cache: {$asset['cache']}\r\n"
                    ."X-Content-Type-Options: nosniff\r\n"
                    ."Connection: close\r\n\r\n";

                if ($isHead || $length === 0) {
                    $conn->end($header);

                    return;
                }
                $conn->write($header);
                $this->writeChunked($conn, $asset['body'], 0, $length);
            },
            static function (\Throwable $e) use ($conn): void {
                if (! $conn->isWritable()) {
                    return;
                }
                $status = $e->getCode() === 404 ? 404 : 502;
                $reason = $status === 404 ? 'Not Found' : 'Bad Gateway';
                $payload = json_encode(['error' => 'card_fetch_failed', 'message' => $e->getMessage()], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                $len = strlen((string) $payload);
                $conn->end(
                    "HTTP/1.1 {$status} {$reason}\r\n"
                    ."Content-Type: application/json; charset=utf-8\r\n"
                    ."Content-Length: {$len}\r\n"
                    ."Cache-Control: no-store\r\n"
                    ."X-Content-Type-Options: nosniff\r\n"
                    ."Connection: close\r\n\r\n"
                    .$payload
                );
            },
        );
    }

    /**
     * Enqueues a {@see Card} part's Scryfall art for background pre-warming.
     *
     * @param list<string> $sizes
     */
    public function warmCard(Card $card, array $sizes = ['small', Card::IMAGE_SIZE]): int
    {
        $id = $card->identifiers?->scryfallId;
        if (! is_string($id) || $id === '') {
            return 0;
        }
        $face = in_array($card->layout, Card::DOUBLE_FACED_LAYOUTS, true) && ! in_array($card->side ?? 'a', ['a', null], true)
            ? 'back'
            : 'front';
        $specs = [];
        foreach ($sizes as $size) {
            $specs[] = ['size' => $size, 'face' => $face, 'id' => $id];
        }

        return $this->enqueueWarm($specs);
    }

    /**
     * Enqueues validated specs for low-priority background pre-warming.
     *
     * @param list<array{size: string, face: string, id: string}> $specs
     */
    public function enqueueWarm(array $specs): int
    {
        $added = 0;
        foreach ($specs as $raw) {
            $spec = self::normalizeSpec((string) ($raw['size'] ?? ''), (string) ($raw['face'] ?? 'front'), (string) ($raw['id'] ?? ''));
            if ($spec === null) {
                continue;
            }
            $key = self::cacheKey($spec);
            if (isset($this->ram[$key]) || isset($this->warmQueue[$key]) || is_file($this->diskPath($spec))) {
                continue;
            }
            $this->warmQueue[$key] = $spec;
            ++$added;
        }
        if ($added > 0) {
            $this->scheduleWarmStep();
        }

        return $added;
    }

    /**
     * @return array<string, int|string>
     */
    public function stats(): array
    {
        return [
            'cacheDir' => $this->cacheDir,
            'ramHits' => $this->ramHits,
            'diskHits' => $this->diskHits,
            'misses' => $this->misses,
            'errors' => $this->errors,
            'ramEntries' => count($this->ram),
            'ramBytes' => $this->ramBytes,
            'diskEntries' => $this->diskIndex === null ? 0 : count($this->diskIndex),
            'diskBytes' => $this->diskBytes,
            'pending' => count($this->pending),
            'warmQueued' => count($this->warmQueue),
            'warmDone' => $this->warmDone,
        ];
    }

    /**
     * @return \Closure(string, array<string, string>): PromiseInterface<array{status: int, contentType: string, body: string}>
     */
    private function resolveFetcher(): \Closure
    {
        if ($this->fetcher !== null) {
            return $this->fetcher;
        }
        $browser = BrowserFactory::create($this->loop, [], 10.0);

        return $this->fetcher = static fn (string $url, array $headers): PromiseInterface => $browser->get($url, $headers)->then(
            static fn (ResponseInterface $resp): array => [
                'status' => $resp->getStatusCode(),
                'contentType' => $resp->getHeaderLine('Content-Type'),
                'body' => (string) $resp->getBody(),
            ],
        );
    }

    private function writeChunked(ConnectionInterface $conn, string $body, int $offset, int $length): void
    {
        if (! $conn->isWritable()) {
            return;
        }
        $chunk = substr($body, $offset, self::STREAM_CHUNK_BYTES);
        $next = $offset + strlen($chunk);
        if ($next >= $length) {
            $conn->end($chunk);

            return;
        }
        $conn->write($chunk);
        $this->loop->futureTick(function () use ($conn, $body, $next, $length): void {
            $this->writeChunked($conn, $body, $next, $length);
        });
    }

    private function pumpQueue(): void
    {
        while ($this->inFlight < $this->maxConcurrency && $this->fetchQueue !== []) {
            $now = microtime(true);
            $wait = ($this->lastUpstreamAt + $this->minSpacingSeconds) - $now;
            if ($wait > 0.0) {
                if (! $this->pacingScheduled) {
                    $this->pacingScheduled = true;
                    $this->loop->addTimer($wait, function (): void {
                        $this->pacingScheduled = false;
                        $this->pumpQueue();
                    });
                }

                return;
            }

            $item = array_shift($this->fetchQueue);
            if ($item === null) {
                return;
            }
            ++$this->inFlight;
            $this->lastUpstreamAt = $now;
            $this->executeFetch($item['spec'], $item['deferred'], 0);
        }
    }

    /**
     * @param array{size: string, face: string, id: string}                                   $spec
     * @param Deferred<array{body: string, contentType: string, etag: string, cache: string}> $deferred
     */
    private function executeFetch(array $spec, Deferred $deferred, int $attempt): void
    {
        $url = $this->upstreamUrl($spec);
        $headers = [
            'Accept' => 'image/jpeg,image/webp,image/*;q=0.8',
            'User-Agent' => $this->userAgent,
        ];

        try {
            $promise = ($this->resolveFetcher())($url, $headers);
        } catch (\Throwable $e) {
            $promise = reject($e);
        }

        $promise->then(
            function (array $response) use ($spec, $deferred, $attempt): void {
                $status = (int) ($response['status'] ?? 0);
                if (($status === 429 || $status === 502 || $status === 503 || $status === 504) && $attempt === 0) {
                    $this->loop->addTimer(0.25, function () use ($spec, $deferred): void {
                        $this->executeFetch($spec, $deferred, 1);
                    });

                    return;
                }

                --$this->inFlight;
                $this->pumpQueue();

                if ($status < 200 || $status >= 300) {
                    ++$this->errors;
                    $deferred->reject(new \RuntimeException("Upstream card art failed ({$status})", $status === 404 ? 404 : 502));

                    return;
                }

                $body = (string) ($response['body'] ?? '');
                $bytes = strlen($body);
                if ($bytes === 0 || $bytes > self::MAX_CARD_BYTES) {
                    ++$this->errors;
                    $deferred->reject(new \RuntimeException('Upstream card image exceeded size limits.', 502));

                    return;
                }

                $rawType = strtolower(trim(explode(';', (string) ($response['contentType'] ?? ''))[0]));
                if ($rawType !== '' && ! str_starts_with($rawType, 'image/')) {
                    ++$this->errors;
                    $deferred->reject(new \RuntimeException('Upstream returned non-image content.', 502));

                    return;
                }

                $contentType = self::detectImageContentType($body, $rawType !== '' ? $rawType : 'image/jpeg');
                $etag = self::makeEtag($spec, $body);
                $this->storeOnDisk($spec, $body);
                $this->putRam(self::cacheKey($spec), $body, $contentType, $etag);
                ++$this->misses;

                $deferred->resolve([
                    'body' => $body,
                    'contentType' => $contentType,
                    'etag' => $etag,
                    'cache' => 'MISS',
                ]);
            },
            function (\Throwable $e) use ($spec, $deferred, $attempt): void {
                if ($attempt === 0) {
                    $this->loop->addTimer(0.25, function () use ($spec, $deferred): void {
                        $this->executeFetch($spec, $deferred, 1);
                    });

                    return;
                }
                --$this->inFlight;
                ++$this->errors;
                $this->pumpQueue();
                $deferred->reject(new \RuntimeException('Upstream card art request failed: '.$e->getMessage(), 502, $e));
            },
        );
    }

    private function scheduleWarmStep(): void
    {
        if ($this->warmScheduled || $this->warmQueue === []) {
            return;
        }
        $this->warmScheduled = true;
        $this->loop->addTimer(0.05, function (): void {
            $this->warmScheduled = false;
            if ($this->warmQueue === []) {
                return;
            }
            if ($this->inFlight >= max(1, $this->maxConcurrency - 1)) {
                $this->scheduleWarmStep();

                return;
            }
            $key = array_key_first($this->warmQueue);
            if ($key === null) {
                return;
            }
            $spec = $this->warmQueue[$key];
            unset($this->warmQueue[$key]);
            $this->get($spec, false)->then(
                function (): void {
                    ++$this->warmDone;
                    $this->scheduleWarmStep();
                },
                function (): void {
                    $this->scheduleWarmStep();
                },
            );
        });
    }

    private function putRam(string $key, string $body, string $contentType, string $etag): void
    {
        $bytes = strlen($body);
        if ($this->maxRamBytes <= 0 || $bytes > $this->maxRamBytes) {
            return;
        }
        if (isset($this->ram[$key])) {
            $this->ramBytes -= $this->ram[$key]['bytes'];
            unset($this->ram[$key]);
        }
        $this->ram[$key] = ['body' => $body, 'contentType' => $contentType, 'etag' => $etag, 'bytes' => $bytes];
        $this->ramBytes += $bytes;

        while ($this->ramBytes > $this->maxRamBytes && count($this->ram) > 1) {
            $oldest = array_key_first($this->ram);
            if ($oldest === null) {
                break;
            }
            $this->ramBytes -= $this->ram[$oldest]['bytes'];
            unset($this->ram[$oldest]);
        }
    }

    /**
     * @param array{size: string, face: string, id: string} $spec
     */
    private function storeOnDisk(array $spec, string $body): void
    {
        $target = $this->diskPath($spec);
        $dir = dirname($target);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            return;
        }
        $tmp = $target.'.'.bin2hex(random_bytes(6)).'.tmp';
        if (@file_put_contents($tmp, $body) === false) {
            @unlink($tmp);

            return;
        }
        if (! @rename($tmp, $target)) {
            if (! is_file($target)) {
                @copy($tmp, $target);
            }
            @unlink($tmp);
        }

        $this->ensureDiskIndex();
        $this->touchDiskIndex($target, strlen($body));
        $this->trimDisk($target);
    }

    private function ensureDiskIndex(): void
    {
        if ($this->diskIndex !== null) {
            return;
        }
        $this->diskIndex = [];
        $this->diskBytes = 0;
        if (! is_dir($this->cacheDir)) {
            return;
        }
        $found = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->cacheDir, \FilesystemIterator::SKIP_DOTS),
        );
        /** @var \SplFileInfo $file */
        foreach ($iterator as $file) {
            if (! $file->isFile() || ! str_ends_with(strtolower($file->getFilename()), '.webp')) {
                continue;
            }
            $found[] = [$file->getPathname(), (int) $file->getSize(), (int) $file->getMTime()];
        }
        usort($found, static fn (array $a, array $b): int => $a[2] <=> $b[2]);
        foreach ($found as [$path, $size]) {
            $this->diskIndex[$path] = $size;
            $this->diskBytes += $size;
        }
    }

    private function touchDiskIndex(string $target, int $bytes): void
    {
        if ($this->diskIndex === null) {
            return;
        }
        if (isset($this->diskIndex[$target])) {
            $this->diskBytes -= $this->diskIndex[$target];
            unset($this->diskIndex[$target]);
        }
        $this->diskIndex[$target] = $bytes;
        $this->diskBytes += $bytes;
    }

    private function trimDisk(string $keepPath): void
    {
        if ($this->diskIndex === null || $this->maxDiskBytes <= 0) {
            return;
        }
        foreach (array_keys($this->diskIndex) as $oldest) {
            if ($this->diskBytes <= $this->maxDiskBytes) {
                break;
            }
            if ($oldest === $keepPath) {
                continue;
            }
            if (@unlink($oldest) || ! file_exists($oldest)) {
                $this->diskBytes -= $this->diskIndex[$oldest];
                unset($this->diskIndex[$oldest]);
            }
        }
    }

    /**
     * @param array{size: string, face: string, id: string} $spec
     */
    private static function cacheKey(array $spec): string
    {
        return "{$spec['size']}:{$spec['face']}:{$spec['id']}";
    }

    /**
     * @param array{size: string, face: string, id: string} $spec
     */
    private static function makeEtag(array $spec, string $body): string
    {
        return '"'.substr(hash('sha256', self::cacheKey($spec).':'.$body), 0, 24).'"';
    }

    private static function etagMatches(string $ifNoneMatch, string $etag): bool
    {
        foreach (explode(',', $ifNoneMatch) as $candidate) {
            $trimmed = trim($candidate);
            if ($trimmed === '*' || $trimmed === $etag || $trimmed === 'W/'.$etag) {
                return true;
            }
        }

        return false;
    }

    private static function detectImageContentType(string $body, string $fallback = 'image/jpeg'): string
    {
        if (strlen($body) >= 2 && $body[0] === "\xFF" && $body[1] === "\xD8") {
            return 'image/jpeg';
        }
        if (strlen($body) >= 12 && substr($body, 0, 4) === 'RIFF' && substr($body, 8, 4) === 'WEBP') {
            return 'image/webp';
        }
        if (strlen($body) >= 8 && substr($body, 0, 8) === "\x89PNG\r\n\x1A\n") {
            return 'image/png';
        }

        return $fallback;
    }
}
