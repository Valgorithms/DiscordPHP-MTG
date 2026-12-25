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

use MTG\Mesh\RigmeshBridge;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use Valgorithms\Rigmesh\Protocol\Framing\Frame;

/**
 * @covers \MTG\Mesh\RigmeshBridge
 */
final class RigmeshBridgeTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'mtg-mesh-bridge-test-'.bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0700, true);
    }

    protected function tearDown(): void
    {
        self::removeTree($this->tmpDir);
    }

    public function testInjectedTransportScrubsTokensAndFallsBackForPeers(): void
    {
        $seenOps = [];
        $bridge = new RigmeshBridge(
            stateDir: '',
            loop: Loop::get(),
            transport: static function (string $op, array $header) use (&$seenOps): Frame|array {
                $seenOps[] = $op;
                if ($op === 'peers') {
                    return ['ok' => false, 'error' => 'unknown op: peers'];
                }
                if ($op === 'status') {
                    return new Frame([
                        'peer_id' => 'local-node',
                        'token' => 'MUST_NEVER_LEAK',
                        'network_exposed' => false,
                    ]);
                }
                if ($op === 'metrics') {
                    return ['ok' => true, 'authorization' => 'Bearer secret-value', 'cpu_pct' => 12.5];
                }

                return ['ok' => true, 'received' => $header];
            },
        );

        $peers = null;
        $bridge->peers()->then(static function (array $r) use (&$peers): void {
            $peers = $r;
        });

        self::assertIsArray($peers);
        self::assertTrue($peers['ok']);
        self::assertSame(['peers', 'status'], $seenOps);
        self::assertSame('local-node', $peers['peer_id']);
        self::assertArrayNotHasKey('token', $peers);

        $metrics = null;
        $bridge->metrics('local-node')->then(static function (array $r) use (&$metrics): void {
            $metrics = $r;
        });
        self::assertIsArray($metrics);
        self::assertStringNotContainsString('secret-value', json_encode($metrics) ?: '');
    }

    public function testRejectsNonLoopbackAndTraversalTokenFile(): void
    {
        file_put_contents($this->tmpDir.DIRECTORY_SEPARATOR.'ipc-token', 'super-secret-token');
        file_put_contents($this->tmpDir.DIRECTORY_SEPARATOR.'ipc.json', json_encode([
            'schema' => 'rigmesh.ipc.v1',
            'host' => '0.0.0.0',
            'port' => 12345,
            'pid' => 1234,
            'token_file' => 'ipc-token',
        ]));

        $bridge = new RigmeshBridge($this->tmpDir, loop: Loop::get());
        self::assertFalse($bridge->probeAvailable());

        $reply = null;
        $bridge->status()->then(static function (array $r) use (&$reply): void {
            $reply = $r;
        });
        self::assertIsArray($reply);
        self::assertFalse($reply['ok']);
        self::assertTrue($reply['offline']);
    }

    public function testRejectsInvalidOpName(): void
    {
        $bridge = new RigmeshBridge('', loop: Loop::get());
        $reply = null;
        $bridge->request('bad op!')->then(static function (array $r) use (&$reply): void {
            $reply = $r;
        });
        self::assertIsArray($reply);
        self::assertFalse($reply['ok']);
        self::assertFalse($reply['offline']);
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
