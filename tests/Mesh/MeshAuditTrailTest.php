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

use MTG\Mesh\MeshAuditTrail;
use PHPUnit\Framework\TestCase;

/**
 * @covers \MTG\Mesh\MeshAuditTrail
 */
final class MeshAuditTrailTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mtg-mesh-audit-test-'.bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0700, true);
    }

    protected function tearDown(): void
    {
        self::removeTree($this->tmpDir);
    }

    public function testRecordsAndVerifiesHashChainedEd25519Entries(): void
    {
        $logPath = $this->tmpDir.DIRECTORY_SEPARATOR.'rigmesh-audit.jsonl';
        $identityPath = $this->tmpDir.DIRECTORY_SEPARATOR.'rigmesh-identity.json';

        $trail = MeshAuditTrail::create($logPath, $identityPath);
        self::assertTrue($trail->isAvailable());
        self::assertNotNull($trail->peerId());
        self::assertNotNull($trail->publicKeyB64());

        $first = $trail->record('12345', 'mesh.backup', 'storage_write', 'ok', ['checkpoint_id' => 'chk-1']);
        $second = $trail->record('system', 'bot.startup', 'observe', 'ok', ['php' => PHP_VERSION]);

        self::assertNotNull($first);
        self::assertNotNull($second);

        $verify = $trail->verify();
        self::assertTrue($verify['ok']);
        self::assertSame(2, $verify['entries_verified']);

        // Tamper with the log and confirm verification catches it.
        $content = (string) file_get_contents($logPath);
        $tampered = str_replace('chk-1', 'chk-X', $content);
        file_put_contents($logPath, $tampered);

        $afterTamper = $trail->verify();
        self::assertFalse($afterTamper['ok']);
    }

    public function testRefusesEmptyPathsFailSoft(): void
    {
        $trail = MeshAuditTrail::create('', $this->tmpDir.DIRECTORY_SEPARATOR.'id.json');
        self::assertFalse($trail->isAvailable());
        self::assertNull($trail->record('1', 'op', 'observe', 'ok'));
        self::assertFalse($trail->verify()['ok']);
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
