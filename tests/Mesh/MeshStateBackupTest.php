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

use MTG\Mesh\MeshStateBackup;
use PHPUnit\Framework\TestCase;

/**
 * @covers \MTG\Mesh\MeshStateBackup
 */
final class MeshStateBackupTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mtg-mesh-backup-test-'.bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0700, true);
    }

    protected function tearDown(): void
    {
        self::removeTree($this->tmpDir);
    }

    public function testStrictlyAllowlistsAuditAndStateAndExcludesSecretsAndSqliteCaches(): void
    {
        $srcDir = $this->tmpDir.DIRECTORY_SEPARATOR.'src';
        $backupDir = $this->tmpDir.DIRECTORY_SEPARATOR.'backups';
        mkdir($srcDir, 0700, true);

        $auditFile = $srcDir.DIRECTORY_SEPARATOR.'rigmesh-audit.jsonl';
        $stateFile = $srcDir.DIRECTORY_SEPARATOR.'state.json';
        $envFile = $srcDir.DIRECTORY_SEPARATOR.'.env';
        $configFile = $srcDir.DIRECTORY_SEPARATOR.'config.json';
        $identityFile = $srcDir.DIRECTORY_SEPARATOR.'rigmesh-identity.json';
        $allPrintings = $srcDir.DIRECTORY_SEPARATOR.'AllPrintings.sqlite';
        $pricesFile = $srcDir.DIRECTORY_SEPARATOR.'prices.sqlite';

        file_put_contents($auditFile, '{"seq":1}'."\n");
        file_put_contents($stateFile, '{"ok":true}');
        file_put_contents($envFile, 'TOKEN=secret');
        file_put_contents($configFile, '{"secret":true}');
        file_put_contents($identityFile, '{"secret_key_b64":"secret"}');
        file_put_contents($allPrintings, 'huge-rebuildable-db');
        file_put_contents($pricesFile, 'daily-prices-db');

        $backup = new MeshStateBackup($backupDir, 'mtg-test', 4_194_304);
        $result = $backup->backup([
            'rigmesh-audit.jsonl' => $auditFile,
            'state.json' => $stateFile,
            '.env' => $envFile,
            'config.json' => $configFile,
            'rigmesh-identity.json' => $identityFile,
            'AllPrintings.sqlite' => $allPrintings,
            'prices.sqlite' => $pricesFile,
            '../traversal.json' => $stateFile,
        ], 'chk-test-001');

        self::assertTrue($result['ok']);
        self::assertTrue($result['committed']);
        self::assertSame(['rigmesh-audit.jsonl', 'state.json'], $result['files_included']);

        $chkDir = $backupDir.DIRECTORY_SEPARATOR.'checkpoints'.DIRECTORY_SEPARATOR.'chk-test-001';
        self::assertFileExists($chkDir.DIRECTORY_SEPARATOR.'rigmesh-audit.jsonl');
        self::assertFileExists($chkDir.DIRECTORY_SEPARATOR.'state.json');
        self::assertFileDoesNotExist($chkDir.DIRECTORY_SEPARATOR.'.env');
        self::assertFileDoesNotExist($chkDir.DIRECTORY_SEPARATOR.'config.json');
        self::assertFileDoesNotExist($chkDir.DIRECTORY_SEPARATOR.'rigmesh-identity.json');
        self::assertFileDoesNotExist($chkDir.DIRECTORY_SEPARATOR.'AllPrintings.sqlite');
        self::assertFileDoesNotExist($chkDir.DIRECTORY_SEPARATOR.'prices.sqlite');

        self::assertSame(['chk-test-001'], $backup->listCheckpoints());
        self::assertTrue($backup->selfTest()['ok']);
    }

    public function testRejectsInvalidCheckpointId(): void
    {
        $backup = new MeshStateBackup($this->tmpDir.DIRECTORY_SEPARATOR.'backups', 'mtg-test');
        $result = $backup->backup([], '../escape');

        self::assertFalse($result['ok']);
        self::assertFalse($result['committed']);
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
