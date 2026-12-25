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

use Discord\Factory\Factory;
use Discord\Helpers\Collection;
use Discord\Parts\Interactions\Command\Command;
use Discord\Parts\Interactions\Command\Option;
use MTG\Helpers\CommandSignature;
use MTG\Mesh\MeshConfig;
use MTG\Mesh\MeshRuntime;
use MTG\Mesh\RigmeshBridge;
use MTG\Modules\MeshModule;
use MTG\MTG;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;

/**
 * @covers \MTG\Modules\MeshModule
 * @covers \MTG\Mesh\MeshRuntime
 */
final class MeshModuleTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mtg-mesh-module-test-'.bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0700, true);
    }

    protected function tearDown(): void
    {
        self::removeTree($this->tmpDir);
    }

    public function testAuthorizationGatesOwnerOnlyMutationsAndReadDiagnostics(): void
    {
        $config = new MeshConfig(
            enabled: true,
            stateDir: '',
            ramCache: true,
            ramMb: 16,
            ramSpillDir: $this->tmpDir.DIRECTORY_SEPARATOR.'spill',
            auditLogPath: $this->tmpDir.DIRECTORY_SEPARATOR.'audit.jsonl',
            identityPath: $this->tmpDir.DIRECTORY_SEPARATOR.'identity.json',
            backupDir: $this->tmpDir.DIRECTORY_SEPARATOR.'backups',
            peerId: 'mtg-mod-test',
        );
        $bridge = new RigmeshBridge('', loop: Loop::get(), transport: static fn (string $op): array => [
            'ok' => true,
            'peer_id' => 'sim-node',
            'os_env' => 'windows',
        ]);
        $runtime = MeshRuntime::create($config, $this->tmpDir, '999999', null, null, Loop::get(), $bridge);
        $module = new MeshModule($runtime);

        try {
            // Read-only commands: manager allowed in guild, denied in DM; owner always allowed.
            self::assertTrue($module->authorize('status', null, false, '111', true, true)['allowed']);
            self::assertFalse($module->authorize('status', null, false, '111', true, false)['allowed']);
            self::assertFalse($module->authorize('status', null, false, '111', false, true)['allowed']);
            self::assertTrue($module->authorize('status', null, false, '999999', false, false)['allowed']);

            // Owner-only mutations: manager denied, owner allowed.
            self::assertFalse($module->authorize('backup', null, false, '111', true, true)['allowed']);
            self::assertTrue($module->authorize('backup', null, false, '999999', false, false)['allowed']);
            self::assertFalse($module->authorize('shards', null, true, '111', true, true)['allowed']);
            self::assertTrue($module->authorize('shards', null, true, '999999', true, false)['allowed']);
            self::assertFalse($module->authorize('job', 'submit', false, '111', true, true)['allowed']);
            self::assertTrue($module->authorize('job', 'submit', false, '999999', true, false)['allowed']);
            self::assertFalse($module->authorize('job', 'cancel', false, '111', true, true)['allowed']);
            self::assertTrue($module->authorize('job', 'cancel', false, '999999', true, false)['allowed']);
            self::assertTrue($module->authorize('job', 'status', false, '111', true, true)['allowed']);

            // End-to-end self-test & formatter with injected bridge.
            $report = null;
            $runtime->runSelfTest()->then(static function (array $r) use (&$report): void {
                $report = $r;
            });
            self::assertIsArray($report);
            self::assertTrue($report['ok']);
            self::assertSame('pass', $report['overall']);

            $formatted = MeshModule::formatSelfTestReport($report);
            self::assertSame('Rigmesh self-test', $formatted['title']);
            self::assertNotEmpty($formatted['fields']);

            $cacheFields = MeshModule::formatCacheStats($runtime->cacheFactory()->stats());
            self::assertCount(6, $cacheFields);
        } finally {
            $runtime->shutdown();
        }
    }

    public function testMeshCommandFollowsDiscordRules(): void
    {
        $config = new MeshConfig(enabled: false, ramCache: false, peerId: 'mtg-cmd-test');
        $bridge = new RigmeshBridge('', loop: Loop::get(), transport: static fn (): array => ['ok' => true]);
        $runtime = MeshRuntime::create(
            config: $config,
            baseDir: $this->tmpDir,
            ownerId: '999999',
            loop: Loop::get(),
            bridgeOverride: $bridge,
        );
        $module = new MeshModule($runtime);
        $mtg = $this->createStub(MTG::class);
        $mtg->method('getFactory')->willReturn(new Factory($mtg));
        $mtg->method('getCollectionClass')->willReturn(Collection::class);

        try {
            $commands = $module->commands($mtg);
            self::assertCount(1, $commands);
            $command = $commands[0]->jsonSerialize();
            self::assertSame('mesh', $command['name']);
            self::assertSame(Command::CHAT_INPUT, $command['type']);
            self::assertTrue(CommandSignature::same($command, json_decode(json_encode($command), true)));
            self::assertLessThanOrEqual(25, count($command['options']));

            foreach ($command['options'] as $sub) {
                $sub = (array) $sub;
                self::assertSame(Option::SUB_COMMAND, $sub['type']);
                self::assertMatchesRegularExpression('/^[-_\p{Ll}\p{N}]{1,32}$/u', $sub['name']);
                self::assertLessThanOrEqual(100, mb_strlen($sub['description']));
                $optionalSeen = false;
                foreach ((array) ($sub['options'] ?? []) as $opt) {
                    $opt = (array) $opt;
                    if (! empty($opt['required'])) {
                        self::assertFalse($optionalSeen, "{$sub['name']} {$opt['name']}: required option must come first.");
                    } else {
                        $optionalSeen = true;
                    }
                    self::assertLessThanOrEqual(100, mb_strlen($opt['description']));
                }
            }
        } finally {
            $runtime->shutdown();
        }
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
