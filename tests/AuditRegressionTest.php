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

namespace MTG\Tests;

use MTG\Database\Booster;
use MTG\Database\Database;
use MTG\Database\PriceBuilder;
use MTG\Http\Http;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use React\EventLoop\Loop;
use React\Http\Browser;
use React\Http\Message\Response;
use React\Promise\PromiseInterface;
use React\Stream\ReadableStreamInterface;
use React\Stream\ThroughStream;

use function React\Promise\resolve;

/**
 * Regression tests for bugs discovered during the MTG audit.
 *
 * @covers \MTG\Database\PriceBuilder::build
 * @covers \MTG\Database\Booster::fill
 * @covers \MTG\Database\Booster::weighted
 * @covers \MTG\Database\Booster::open
 * @covers \MTG\Database\Database::download
 */
final class AuditRegressionTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mtg-audit-regression-'.bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0700, true);
    }

    protected function tearDown(): void
    {
        foreach (scandir($this->tmpDir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            @unlink($this->tmpDir.DIRECTORY_SEPARATOR.$entry);
        }
        @rmdir($this->tmpDir);
    }

    public function testPriceBuilderHandlesEmptyDataAndWritesAtomically(): void
    {
        $path = $this->tmpDir.DIRECTORY_SEPARATOR.'prices.sqlite';

        $count = PriceBuilder::build([], ['date' => '2026-12-25', 'version' => '5.3.0'], $path);
        self::assertSame(0, $count);
        self::assertFileExists($path);
        self::assertFileDoesNotExist($path.'.tmp');

        $pdo = new PDO('sqlite:'.$path);
        $meta = $pdo->query('SELECT "date", "version" FROM "meta"')->fetch(PDO::FETCH_ASSOC);
        self::assertSame(['date' => '2026-12-25', 'version' => '5.3.0'], $meta);
        $pdo = null;

        // Rebuilding over an existing database succeeds atomically and keeps no .tmp artifact.
        $rebuilt = PriceBuilder::build([
            'uuid-1' => ['paper' => ['tcgplayer' => ['currency' => 'USD', 'retail' => ['normal' => ['2026-12-25' => 1.25]]]]],
        ], ['date' => '2026-12-26', 'version' => '5.3.1'], $path);
        self::assertSame(1, $rebuilt);
        self::assertFileDoesNotExist($path.'.tmp');
    }

    public function testBoosterSkipsOrphanSheetCardsZeroWeightsAndRejectsEmptyWeighted(): void
    {
        self::assertSame(['a'], Booster::fill(['a' => ['weight' => 1, 'colors' => 'R'], 'b' => ['weight' => 0, 'colors' => 'G']], 5));

        $this->expectException(\InvalidArgumentException::class);
        Booster::weighted([]);
    }

    public function testBoosterOpenIgnoresCardsReferencingMissingSheetMetadata(): void
    {
        $dbPath = $this->tmpDir.DIRECTORY_SEPARATOR.'mini.sqlite';
        $pdo = new PDO('sqlite:'.$dbPath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE "meta" ("version" TEXT, "date" TEXT)');
        $pdo->exec('INSERT INTO "meta" VALUES ("1.0", "2026-01-01")');
        $pdo->exec('CREATE TABLE "cards" ("uuid" TEXT, "colors" TEXT)');
        $pdo->exec('INSERT INTO "cards" VALUES ("u1", "R")');
        $pdo->exec('CREATE TABLE "setBoosterContentWeights" ("setCode" TEXT, "boosterName" TEXT, "boosterIndex" INTEGER, "boosterWeight" INTEGER)');
        $pdo->exec('INSERT INTO "setBoosterContentWeights" VALUES ("TST", "draft", 0, 1)');
        $pdo->exec('CREATE TABLE "setBoosterContents" ("setCode" TEXT, "boosterName" TEXT, "boosterIndex" INTEGER, "sheetName" TEXT, "sheetPicks" INTEGER)');
        $pdo->exec('INSERT INTO "setBoosterContents" VALUES ("TST", "draft", 0, "common", 1)');
        $pdo->exec('INSERT INTO "setBoosterContents" VALUES ("TST", "draft", 0, "orphan", 1)');
        $pdo->exec('CREATE TABLE "setBoosterSheets" ("setCode" TEXT, "boosterName" TEXT, "sheetName" TEXT, "sheetIsFoil" INTEGER, "sheetHasBalanceColors" INTEGER)');
        $pdo->exec('INSERT INTO "setBoosterSheets" VALUES ("TST", "draft", "common", 0, 0)');
        $pdo->exec('CREATE TABLE "setBoosterSheetCards" ("setCode" TEXT, "boosterName" TEXT, "sheetName" TEXT, "cardUuid" TEXT, "cardWeight" INTEGER)');
        $pdo->exec('INSERT INTO "setBoosterSheetCards" VALUES ("TST", "draft", "common", "u1", 1)');
        $pdo->exec('INSERT INTO "setBoosterSheetCards" VALUES ("TST", "draft", "orphan", "u1", 1)');
        $pdo = null;

        $loop = Loop::get();
        $logger = new NullLogger();
        $db = new Database($loop, $logger, new Http('', $loop, $logger), \MTG\Http\BrowserFactory::create($loop), $dbPath, 0);

        $pack = null;
        $db->ready()->then(static function () use ($db, &$pack): void {
            $pack = (new Booster($db))->open('TST', 'draft');
        });
        $db->close();

        self::assertSame([['uuid' => 'u1', 'foil' => false]], $pack);
    }

    public function testDatabaseClosesResponseBodyOnNon200Download(): void
    {
        $closed = false;
        $stream = new ThroughStream();
        $stream->on('close', static function () use (&$closed): void {
            $closed = true;
        });

        $browser = new class($stream) extends Browser {
            public function __construct(private ReadableStreamInterface $stream)
            {
            }

            public function requestStreaming($method, $url, $headers = [], $body = ''): PromiseInterface
            {
                return resolve(new Response(503, [], $this->stream));
            }
        };

        $loop = Loop::get();
        $logger = new NullLogger();
        $target = $this->tmpDir.DIRECTORY_SEPARATOR.'download.sqlite';
        $db = new class($loop, $logger, new Http('', $loop, $logger), $browser, $target) extends Database {
            public function probeDownload(string $url, string $target): PromiseInterface
            {
                return $this->download($url, $target);
            }
        };

        $caught = null;
        $db->probeDownload('https://example.invalid/build.sqlite.gz', $target)->then(null, static function (\Throwable $e) use (&$caught): void {
            $caught = $e;
        });

        self::assertInstanceOf(\RuntimeException::class, $caught);
        self::assertTrue($closed, 'Streaming response body must be closed on HTTP error responses.');
        self::assertFileDoesNotExist($target);
    }
}
