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

namespace MTG\Tests\Mesh;

use MTG\Mesh\MeshCacheFactory;
use MTG\Mesh\MeshConfig;
use PHPUnit\Framework\TestCase;

/**
 * @covers \MTG\Mesh\MeshCacheFactory
 */
final class MeshCacheFactoryTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mtg-mesh-cache-test-'.bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0700, true);
    }

    protected function tearDown(): void
    {
        self::removeTree($this->tmpDir);
    }

    public function testDisablesDiscordCompressionAndPassesRoundTripSelfTest(): void
    {
        $config = new MeshConfig(ramCache: true, ramMb: 16, peerId: 'mtg-cache-test');
        $factory = MeshCacheFactory::create($config, $this->tmpDir.DIRECTORY_SEPARATOR.'spill');

        try {
            self::assertFalse($factory->cacheConfig()->compress, 'CacheConfig compress must be false to avoid double compression with PageCodec.');
            self::assertTrue($factory->hasSpillStore());

            $report = null;
            $factory->selfTest()->then(static function (array $res) use (&$report): void {
                $report = $res;
            });

            self::assertIsArray($report);
            self::assertTrue($report['ok']);
            self::assertSame('pass', $report['status']);
            self::assertTrue($report['roundtrip_match']);
            self::assertTrue($report['deleted']);

            $stats = $factory->stats();
            self::assertSame('mtg-ram-pool', $stats['pool_id']);
            self::assertFalse($stats['discord_compress_flag']);
            self::assertFalse($stats['closed']);
        } finally {
            $factory->close();
        }

        self::assertTrue($factory->stats()['closed']);
        $afterClose = null;
        $factory->selfTest()->then(static function (array $res) use (&$afterClose): void {
            $afterClose = $res;
        });
        self::assertIsArray($afterClose);
        self::assertFalse($afterClose['ok']);
    }

    private static function removeTree(string $dir): void
    {
        if (! is_dir($dir) || is_link($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir.DIRECTORY_SEPARATOR.$entry;
            if (is_dir($path) && ! is_link($path)) {
                self::removeTree($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
