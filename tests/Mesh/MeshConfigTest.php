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

use MTG\Mesh\MeshConfig;
use PHPUnit\Framework\TestCase;

/**
 * @covers \MTG\Mesh\MeshConfig
 */
final class MeshConfigTest extends TestCase
{
    public function testDefaultsAndEnvPrecedence(): void
    {
        $config = MeshConfig::fromArray(
            [
                'enabled' => false,
                'state_dir' => 'C:/from-array',
                'ram_mb' => 64,
                'peer_id' => 'array-peer',
                'timeout_seconds' => 1.5,
            ],
            [
                'RIGMESH_ENABLED' => 'true',
                'RIGMESH_IPC_STATE' => 'C:/ipc-override',
                'RIGMESH_STATE_DIR' => 'C:/state-dir',
                'RIGMESH_RAM_CACHE' => '1',
                'RIGMESH_RAM_MB' => '256',
                'RIGMESH_SHARD_COUNT' => '4',
                'RIGMESH_SHARD_ID' => '2',
                'RIGMESH_PEER_ID' => 'mtg-shard-2',
                'RIGMESH_VOICE_OFFLOAD' => 'false',
                'RIGMESH_TIMEOUT_SECONDS' => '4.5',
            ],
        );

        self::assertTrue($config->enabled);
        self::assertSame('C:/ipc-override', $config->stateDir);
        self::assertTrue($config->ramCache);
        self::assertSame(256, $config->ramMb);
        self::assertSame(4, $config->shardCount);
        self::assertSame(2, $config->shardId);
        self::assertSame('mtg-shard-2', $config->peerId);
        self::assertFalse($config->voiceOffload);
        self::assertSame(4.5, $config->timeoutSeconds);

        $sanitized = $config->toSanitizedArray();
        self::assertTrue($sanitized['state_dir_configured']);
        self::assertArrayNotHasKey('state_dir', $sanitized);
    }

    public function testClampsBoundsAndSanitisesInvalidPeerId(): void
    {
        $config = MeshConfig::fromArray([], [
            'RIGMESH_RAM_MB' => '999999',
            'RIGMESH_SHARD_COUNT' => '2',
            'RIGMESH_SHARD_ID' => '99',
            'RIGMESH_PEER_ID' => '127.0.0.1',
            'RIGMESH_TIMEOUT_SECONDS' => '0.01',
        ]);

        self::assertSame(MeshConfig::MAX_RAM_MB, $config->ramMb);
        self::assertSame(1, $config->shardId);
        self::assertSame(MeshConfig::DEFAULT_PEER_ID, $config->peerId);
        self::assertSame(MeshConfig::MIN_TIMEOUT_SECONDS, $config->timeoutSeconds);
    }
}
