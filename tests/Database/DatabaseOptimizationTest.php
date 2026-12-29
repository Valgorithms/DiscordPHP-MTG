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

namespace MTG\Tests\Database;

use MTG\Database\Database;
use MTG\Database\PriceDatabase;
use MTG\Database\Suggestions;
use MTG\Http\BrowserFactory;
use MTG\Http\Http;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use React\EventLoop\StreamSelectLoop;

final class DatabaseOptimizationTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mtg-db-opt-'.bin2hex(random_bytes(4));
        mkdir($this->tempDir, 0775, true);
    }

    protected function tearDown(): void
    {
        if (! is_dir($this->tempDir)) {
            return;
        }
        foreach (glob($this->tempDir.DIRECTORY_SEPARATOR.'*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->tempDir);
    }

    public function testPriceDatabaseChunksLargeUuidBatchesSafely(): void
    {
        $path = $this->tempDir.DIRECTORY_SEPARATOR.'prices.sqlite';
        $pdo = new PDO('sqlite:'.$path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE "meta" ("version" TEXT, "date" TEXT)');
        $pdo->exec('INSERT INTO "meta" VALUES ("5.3.0", "2026-12-29")');
        $pdo->exec('CREATE TABLE "priceColumns" ("column" TEXT, "medium" TEXT, "provider" TEXT, "kind" TEXT, "finish" TEXT, "currency" TEXT)');
        $pdo->exec('INSERT INTO "priceColumns" VALUES ("p1", "paper", "tcgplayer", "retail", "normal", "USD")');
        $pdo->exec('CREATE TABLE "prices" ("uuid" TEXT PRIMARY KEY, "p1" REAL)');

        $stmt = $pdo->prepare('INSERT INTO "prices" ("uuid", "p1") VALUES (?, ?)');
        $uuids = [];
        for ($i = 0; $i < 1100; ++$i) {
            $u = sprintf('uuid-%04d', $i);
            $uuids[] = $u;
            $stmt->execute([$u, 1.50]);
        }
        $pdo = null;

        $loop = new StreamSelectLoop();
        $logger = new NullLogger();
        $prices = new PriceDatabase($loop, $logger, new Http('', $loop, $logger), BrowserFactory::create($loop), $path, 0);
        $prices->ready();

        // >999 parameters would fail SQLite's variable limit without chunking.
        $result = $prices->prices($uuids);
        self::assertCount(1100, $result);
        self::assertSame(1.5, $result['uuid-1099']['paper']['tcgplayer']['retail']['normal']);
        $prices->close();
    }

    public function testDatabaseStatementCacheDecodeAndSuggestionsPrecomputedMaps(): void
    {
        $path = $this->tempDir.DIRECTORY_SEPARATOR.'cards.sqlite';
        $pdo = new PDO('sqlite:'.$path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('CREATE TABLE "meta" ("version" TEXT, "date" TEXT)');
        $pdo->exec('INSERT INTO "meta" VALUES ("5.3.0", "2026-12-29")');
        $pdo->exec('CREATE TABLE "sets" ("code" TEXT, "name" TEXT, "releaseDate" TEXT, "type" TEXT)');
        $pdo->exec('INSERT INTO "sets" VALUES ("FDN", "Foundations", "2024-11-15", "core")');
        $pdo->exec('CREATE TABLE "setBoosterContentWeights" ("setCode" TEXT, "boosterName" TEXT)');
        $pdo->exec('INSERT INTO "setBoosterContentWeights" VALUES ("FDN", "play")');
        $pdo->exec('CREATE TABLE "cards" ("uuid" TEXT, "name" TEXT, "setCode" TEXT, "colors" TEXT, "keywords" TEXT, "isFoil" BOOLEAN)');
        $pdo->exec('INSERT INTO "cards" VALUES ("u1", "Lightning Bolt", "FDN", "R", "Flash, Haste", 1)');
        $pdo->exec('CREATE TABLE "cardLegalities" ("uuid" TEXT, "standard" TEXT, "commander" TEXT)');
        $pdo = null;

        $loop = new StreamSelectLoop();
        $logger = new NullLogger();
        $db = new Database($loop, $logger, new Http('', $loop, $logger), BrowserFactory::create($loop), $path, 0);
        $db->ready();

        // Repeated select reuses prepared statement cache.
        $r1 = $db->select('SELECT * FROM "cards" WHERE "uuid" = ?', ['u1']);
        $r2 = $db->select('SELECT * FROM "cards" WHERE "uuid" = ?', ['u1']);
        self::assertSame($r1, $r2);

        $decoded = $db->decode('cards', $r1[0]);
        self::assertSame(['R'], $decoded['colors']);
        self::assertSame(['Flash', 'Haste'], $decoded['keywords']);
        self::assertTrue($decoded['isFoil']);

        $suggestions = new Suggestions($db);
        self::assertSame(['Lightning Bolt'], $suggestions->cardNames('bolt'));
        self::assertArrayHasKey('FDN', $suggestions->sets('fdn'));
        self::assertSame(['core'], $suggestions->setTypes('co'));
        self::assertSame(['Flash'], $suggestions->keywords('fla'));
        self::assertArrayHasKey('commander', $suggestions->formats('comm'));

        $db->close();
    }
}
