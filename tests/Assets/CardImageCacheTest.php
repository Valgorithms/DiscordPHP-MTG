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

namespace MTG\Tests\Assets;

use MTG\Assets\CardImageCache;
use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use React\Promise\PromiseInterface;

use function React\Promise\resolve;

final class CardImageCacheTest extends TestCase
{
    private const string ID_A = 'aaaaaaaa-bbbb-cccc-dddd-eeeeeeeeeeee';
    private const string ID_B = '11111111-2222-3333-4444-555555555555';

    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mtg-asset-cache-'.bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0775, true);
    }

    protected function tearDown(): void
    {
        if (! is_dir($this->tempDir)) {
            return;
        }
        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->tempDir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        /** @var \SplFileInfo $f */
        foreach ($it as $f) {
            $f->isDir() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($this->tempDir);
    }

    public function testNormalizeSpecAndUpstreamUrls(): void
    {
        self::assertSame(
            ['size' => 'small', 'face' => 'front', 'id' => self::ID_A],
            CardImageCache::normalizeSpec('SMALL', 'FRONT', strtoupper(self::ID_A)),
        );
        self::assertNull(CardImageCache::normalizeSpec('huge', 'front', self::ID_A));
        self::assertNull(CardImageCache::normalizeSpec('small', 'side', self::ID_A));
        self::assertNull(CardImageCache::normalizeSpec('small', 'front', '../evil'));

        $cache = new CardImageCache($this->tempDir, new StreamSelectLoop());
        self::assertSame(
            'https://cards.scryfall.io/small/front/a/a/'.self::ID_A.'.jpg',
            $cache->upstreamUrl(['size' => 'small', 'face' => 'front', 'id' => self::ID_A]),
        );
        self::assertSame(
            'https://backs.scryfall.io/normal/a/a/'.self::ID_A.'.jpg',
            $cache->upstreamUrl(['size' => 'normal', 'face' => 'cardback', 'id' => self::ID_A]),
        );
    }

    public function testTwoTierCacheDeduplicatesRetriesAndPersists(): void
    {
        $loop = new StreamSelectLoop();
        $jpeg = "\xFF\xD8\xFF\xE0".str_repeat('X', 128);
        $calls = 0;

        $fetcher = static function () use (&$calls, $jpeg): PromiseInterface {
            ++$calls;
            if ($calls === 1) {
                return resolve(['status' => 429, 'contentType' => 'application/json', 'body' => '{}']);
            }

            return resolve(['status' => 200, 'contentType' => 'image/jpeg', 'body' => $jpeg]);
        };

        $cache = new CardImageCache($this->tempDir, $loop, $fetcher, minSpacingSeconds: 0.0);
        $spec = ['size' => 'small', 'face' => 'front', 'id' => self::ID_A];

        $got = [];
        $cache->get($spec)->then(static function (array $r) use (&$got): void {
            $got[] = $r;
        });
        $cache->get($spec)->then(static function (array $r) use (&$got): void {
            $got[] = $r;
        });
        $loop->run();

        self::assertSame(2, $calls, 'One initial 429 plus one retry shared across concurrent callers.');
        self::assertCount(2, $got);
        self::assertSame('MISS', $got[0]['cache']);
        self::assertSame($jpeg, $got[0]['body']);

        // RAM hit
        $ram = $cache->getCached($spec);
        self::assertNotNull($ram);
        self::assertSame('RAM', $ram['cache']);

        // Disk hit on fresh instance
        $fresh = new CardImageCache($this->tempDir, $loop, $fetcher, minSpacingSeconds: 0.0);
        $disk = $fresh->getCached($spec);
        self::assertNotNull($disk);
        self::assertSame('DISK', $disk['cache']);
        self::assertSame($jpeg, $disk['body']);
        self::assertSame(2, $calls);
    }

    public function testBackgroundWarmingAndChunkedStreaming(): void
    {
        $loop = new StreamSelectLoop();
        $jpeg = "\xFF\xD8\xFF\xE0".str_repeat('Y', 36_000);

        $cache = new CardImageCache(
            $this->tempDir,
            $loop,
            static fn (): PromiseInterface => resolve(['status' => 200, 'contentType' => 'image/jpeg', 'body' => $jpeg]),
            minSpacingSeconds: 0.0,
        );

        self::assertSame(1, $cache->enqueueWarm([['size' => 'small', 'face' => 'front', 'id' => self::ID_B]]));
        $loop->run();

        $stats = $cache->stats();
        self::assertSame(1, $stats['warmDone']);
        self::assertSame(1, $stats['ramEntries']);
    }
}
