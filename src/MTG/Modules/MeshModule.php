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

namespace MTG\Modules;

use Discord\Parts\Embed\Embed;
use Discord\Parts\Guild\Guild;
use Discord\Parts\Guild\Role;
use Discord\Parts\Interactions\Command\Choice;
use Discord\Parts\Interactions\Command\Option;
use Discord\Parts\Interactions\Interaction;
use Discord\Parts\Permissions\RolePermission;
use Discord\Parts\User\Member;
use MTG\Helpers\Text;
use MTG\Mesh\MeshRuntime;
use MTG\Mesh\RigmeshBridge;
use MTG\MTG;
use React\Promise\PromiseInterface;
use Valgorithms\Rigmesh\Protocol\Enum\CapabilityScope;
use Valgorithms\Rigmesh\Protocol\Privacy\PrivacySanitizer;

use function React\Promise\all;

/**
 * `/mesh` — live operator surface and self-test suite for MTG's Rigmesh integration.
 *
 * Read-only diagnostics are gated on Manage Server (or configured `OWNER_ID`).
 * State-mutating operations (`backup`, `shards restart_plan`, `job submit/cancel`)
 * are strictly gated on `AuthorizationGate` (owner-only via `OWNER_ID`).
 */
final class MeshModule implements Module
{
    use InteractionTrait;

    private const int COLOR_OK = 0x57F287;
    private const int COLOR_WARN = 0xFEE75C;
    private const int COLOR_ERR = 0xED4245;
    private const int HEARTBEAT_SECONDS = 60;

    private ?float $lastLatencyMs = null;

    public function __construct(private readonly MeshRuntime $runtime)
    {
    }

    public function name(): string
    {
        return 'mesh';
    }

    public function runtime(): MeshRuntime
    {
        return $this->runtime;
    }

    public function commands(MTG $mtg): array
    {
        $jobAction = self::option($mtg, Option::STRING, 'action', 'Job operation.', true);
        foreach (['status', 'logs', 'submit', 'cancel'] as $act) {
            $jobAction->addChoice(Choice::new($mtg, $act, $act));
        }

        return [
            self::command('mesh', 'Inspect and self-test Rigmesh RAM cache, audit log, backups, shards, and IPC.')
                ->addOption(self::subcommand($mtg, 'status', 'Show local Rigmesh daemon, RAM cache, audit, and shard status.'))
                ->addOption(self::subcommand(
                    $mtg,
                    'metrics',
                    'Show live host metrics from the local Rigmesh daemon.',
                    self::option($mtg, Option::STRING, 'peer', 'Optional peer id filter.'),
                ))
                ->addOption(self::subcommand($mtg, 'peers', 'Show known Rigmesh peer status.'))
                ->addOption(self::subcommand($mtg, 'cache', 'Show rigmesh-ram VirtualRamPool stats and pressure status.'))
                ->addOption(self::subcommand(
                    $mtg,
                    'shards',
                    'Show registered shard coordinator stats (restart_plan is owner-only).',
                    self::option($mtg, Option::BOOLEAN, 'restart_plan', 'Generate an advisory rolling restart plan (owner-only).'),
                ))
                ->addOption(self::subcommand($mtg, 'audit', 'Verify the Ed25519-signed SHA-256 hash-chained audit trail.'))
                ->addOption(self::subcommand($mtg, 'backup', 'Run an allowlisted chunk-verified backup of MTG audit state (owner-only).'))
                ->addOption(self::subcommand(
                    $mtg,
                    'job',
                    'Query or control Rigmesh daemon jobs (submit/cancel owner-only).',
                    $jobAction,
                    self::option($mtg, Option::STRING, 'job_id', 'Job identifier (for status/logs/cancel).'),
                    self::option($mtg, Option::STRING, 'workload_id', 'Workload identifier (for submit).'),
                    self::option($mtg, Option::STRING, 'params_json', 'Optional JSON object of workload params (for submit).'),
                ))
                ->addOption(self::subcommand($mtg, 'selftest', 'Run end-to-end Rigmesh subsystem self-tests.')),
        ];
    }

    public function boot(MTG $mtg): void
    {
        $mtg->listenCommand('mesh', fn (Interaction $i) => $this->route($mtg, $i));

        $this->runtime->registerLocalShard(count($mtg->guilds), $this->lastLatencyMs, 'ready');

        $mtg->on('heartbeat-ack', function (mixed $time) use ($mtg): void {
            if (is_int($time) || is_float($time)) {
                $ms = (float) $time;
                if (is_finite($ms) && $ms >= 0.0) {
                    $this->lastLatencyMs = round($ms, 2);
                }
            }
            $this->runtime->heartbeatLocalShard(count($mtg->guilds), $this->lastLatencyMs, 'ready');
        });

        $mtg->getLoop()->addPeriodicTimer(self::HEARTBEAT_SECONDS, function () use ($mtg): void {
            $this->runtime->heartbeatLocalShard(count($mtg->guilds), $this->lastLatencyMs, 'ready');
        });
    }

    /**
     * Pure authorization check for `/mesh` subcommands (unit-testable without a gateway).
     *
     * @return array{allowed: bool, reason?: string}
     */
    public function authorize(string $sub, ?string $jobAction, bool $restartPlan, string $userId, bool $isGuild, bool $isManager): array
    {
        $ownerOnlyScope = match (true) {
            $sub === 'backup' => CapabilityScope::StorageWrite,
            $sub === 'shards' && $restartPlan => CapabilityScope::Control,
            $sub === 'job' && $jobAction === 'submit' => CapabilityScope::Compute,
            $sub === 'job' && $jobAction === 'cancel' => CapabilityScope::Control,
            default => null,
        };

        if ($ownerOnlyScope !== null) {
            if ($this->runtime->isOwnerAuthorized($userId, $ownerOnlyScope)) {
                return ['allowed' => true];
            }

            return ['allowed' => false, 'reason' => 'This action is restricted to the configured bot owner (`OWNER_ID`).'];
        }

        if ($this->runtime->isOwnerAuthorized($userId, CapabilityScope::Observe)) {
            return ['allowed' => true];
        }

        if ($isGuild && $isManager) {
            return ['allowed' => true];
        }

        return [
            'allowed' => false,
            'reason' => $isGuild
                ? 'You need **Manage Server** (or be the configured `OWNER_ID`) to inspect Rigmesh.'
                : 'DM access to `/mesh` is restricted to the configured `OWNER_ID`.',
        ];
    }

    /**
     * Format a self-test report array into `[title, color, description, fields]` for Discord embeds.
     *
     * @param array<string, mixed> $report
     *
     * @return array{title: string, color: int, description: string, fields: list<array{0: string, 1: string, 2: bool}>}
     */
    public static function formatSelfTestReport(array $report): array
    {
        $overall = (string) ($report['overall'] ?? 'fail');
        $color = match ($overall) {
            'pass' => self::COLOR_OK,
            'pass_offline_ipc' => self::COLOR_WARN,
            default => self::COLOR_ERR,
        };

        $description = match ($overall) {
            'pass' => 'All Rigmesh subsystems and local daemon IPC passed.',
            'pass_offline_ipc' => 'All in-process Rigmesh subsystems passed; local Rigmesh daemon IPC is currently offline.',
            default => 'One or more Rigmesh subsystem checks failed.',
        };

        $fields = [];
        $checks = is_array($report['checks'] ?? null) ? $report['checks'] : [];
        foreach ($checks as $name => $check) {
            if (! is_array($check)) {
                continue;
            }
            $status = strtoupper((string) ($check['status'] ?? 'unknown'));
            $prov = (string) ($check['provenance'] ?? 'untested');
            $badge = match ($status) {
                'PASS' => '✅',
                'OFFLINE', 'UNTESTED' => '🟡',
                default => '❌',
            };
            $lines = ["{$badge} **{$status}** (`{$prov}`)"];
            if (isset($check['mode']) && is_string($check['mode'])) {
                $lines[] = 'mode: `'.$check['mode'].'`';
            }
            if (isset($check['entries_verified'])) {
                $lines[] = 'entries: `'.(int) $check['entries_verified'].'`';
            }
            if (isset($check['secrets_excluded'])) {
                $lines[] = 'secrets excluded: `'.($check['secrets_excluded'] ? 'yes' : 'no').'`';
            }
            if (isset($check['peer_id']) && is_string($check['peer_id'])) {
                $lines[] = 'peer: `'.PrivacySanitizer::sanitizeString($check['peer_id']).'`';
            }
            if (isset($check['error']) && is_string($check['error']) && $check['error'] !== '') {
                $lines[] = PrivacySanitizer::sanitizeString($check['error']);
            }
            $fields[] = self::field((string) $name, implode("\n", $lines), true);
        }

        return [
            'title' => 'Rigmesh self-test',
            'color' => $color,
            'description' => $description,
            'fields' => $fields,
        ];
    }

    /**
     * Format a RAM cache stats map into `[name, value, inline]` fields.
     *
     * @param array<string, mixed> $stats
     *
     * @return list<array{0: string, 1: string, 2: bool}>
     */
    public static function formatCacheStats(array $stats): array
    {
        $capMb = round(((int) ($stats['capacity_bytes'] ?? 0)) / 1048576, 1);
        $usedMb = round(((int) ($stats['used_bytes'] ?? 0)) / 1048576, 2);

        return [
            self::field('Capacity', "{$usedMb} / {$capMb} MiB", true),
            self::field('Pages / Regions', (int) ($stats['page_count'] ?? 0).' / '.(int) ($stats['region_count'] ?? 0), true),
            self::field('Encrypted Spill', ! empty($stats['spill_enabled']) ? 'enabled' : 'disabled', true),
            self::field('Compression', 'PageCodec deflate-1; DiscordPHP compress='.(! empty($stats['discord_compress_flag']) ? 'true' : 'false'), true),
            self::field('Host Pressure', ! empty($stats['under_pressure']) ? 'HIGH' : 'normal ('.($stats['free_host_ram_percent'] ?? 0).'% free)', true),
            self::field('Provenance', '`'.(string) ($stats['provenance'] ?? 'untested').'`', true),
        ];
    }

    private function route(MTG $mtg, Interaction $interaction): PromiseInterface
    {
        $sub = $interaction->data->options?->first();
        $name = (string) ($sub?->name ?? 'status');
        $arg = static fn (string $k, mixed $default = null): mixed => $sub?->options?->get('name', $k)?->value ?? $default;

        $jobAction = $name === 'job' ? (string) $arg('action', 'status') : null;
        $restartPlan = $name === 'shards' && (bool) $arg('restart_plan', false);
        $userId = (string) ($interaction->user->id ?? ($interaction->member?->user?->id ?? ''));
        $isGuild = $interaction->guild instanceof Guild;
        $isManager = $isGuild && self::isGuildManager($interaction);

        $auth = $this->authorize($name, $jobAction, $restartPlan, $userId, $isGuild, $isManager);
        if (! $auth['allowed']) {
            $this->runtime->auditTrail()->record($userId, 'mesh.'.$name, 'control', 'denied');

            return $interaction->respondWithMessage(
                MTG::createBuilder(true)->setContent($auth['reason'] ?? 'Not authorized.'),
                true,
            );
        }

        return $interaction->acknowledgeWithResponse(true)->then(fn () => match ($name) {
            'status' => $this->handleStatus($mtg, $interaction),
            'metrics' => $this->handleMetrics($mtg, $interaction, $arg('peer') !== null ? (string) $arg('peer') : null),
            'peers' => $this->handlePeers($mtg, $interaction),
            'cache' => $this->handleCache($mtg, $interaction),
            'shards' => $this->handleShards($mtg, $interaction, $restartPlan, $userId),
            'audit' => $this->handleAudit($mtg, $interaction),
            'backup' => $this->handleBackup($mtg, $interaction, $userId),
            'job' => $this->handleJob(
                $mtg,
                $interaction,
                (string) $jobAction,
                $arg('job_id') !== null ? (string) $arg('job_id') : null,
                $arg('workload_id') !== null ? (string) $arg('workload_id') : null,
                $arg('params_json') !== null ? (string) $arg('params_json') : null,
                $userId,
            ),
            'selftest' => $this->handleSelfTest($mtg, $interaction, $userId),
            default => $interaction->updateOriginalResponse(MTG::createBuilder(true)->setContent('Unknown `/mesh` sub-command.')),
        });
    }

    private function handleStatus(MTG $mtg, Interaction $interaction): PromiseInterface
    {
        return all([
            'node' => $this->runtime->bridge()->status(),
        ])->then(function (array $res) use ($mtg, $interaction): PromiseInterface {
            $node = $res['node'];
            $cache = $this->runtime->cacheFactory()?->stats();
            $audit = $this->runtime->auditTrail()->summary();
            $shardStats = $this->runtime->shardCoordinator()->aggregateStats();

            $online = ($node['ok'] ?? false) === true;
            $embed = (new Embed($mtg))
                ->setColor($online ? self::COLOR_OK : self::COLOR_WARN)
                ->setTitle('Rigmesh status')
                ->setTimestamp()
                ->addFieldValues(...self::field(
                    'Local Daemon IPC',
                    $online
                        ? '🟢 online · peer `'.PrivacySanitizer::sanitizeString((string) ($node['peer_id'] ?? '?')).'` · OS `'.(string) ($node['os_env'] ?? '?').'`'
                        : '🟡 offline · '.PrivacySanitizer::sanitizeString((string) ($node['error'] ?? 'daemon unreachable')),
                    false,
                ))
                ->addFieldValues(...self::field(
                    'RAM Cache',
                    $cache !== null
                        ? sprintf('%.2f / %.1f MiB · spill=%s', ((int) $cache['used_bytes']) / 1048576, ((int) $cache['capacity_bytes']) / 1048576, $cache['spill_enabled'] ? 'on' : 'off')
                        : 'disabled',
                    true,
                ))
                ->addFieldValues(...self::field(
                    'Signed Audit',
                    ($audit['ok'] ? '✅ ' : '❌ ').$audit['entries_verified'].' entries · head `'.$audit['head_hash_short'].'`',
                    true,
                ))
                ->addFieldValues(...self::field(
                    'Shards',
                    $shardStats['active_shards'].'/'.$shardStats['total_shards'].' active · guilds='.$shardStats['total_guilds'],
                    true,
                ));

            return $interaction->updateOriginalResponse(MTG::createBuilder(true)->addEmbed($embed));
        });
    }

    private function handleMetrics(MTG $mtg, Interaction $interaction, ?string $peer): PromiseInterface
    {
        return $this->runtime->bridge()->metrics($peer)->then(function (array $res) use ($mtg, $interaction): PromiseInterface {
            $embed = $this->jsonEmbed($mtg, 'Rigmesh host metrics', $res);

            return $interaction->updateOriginalResponse(MTG::createBuilder(true)->addEmbed($embed));
        });
    }

    private function handlePeers(MTG $mtg, Interaction $interaction): PromiseInterface
    {
        return $this->runtime->bridge()->peers()->then(function (array $res) use ($mtg, $interaction): PromiseInterface {
            $embed = $this->jsonEmbed($mtg, 'Rigmesh peers', $res);

            return $interaction->updateOriginalResponse(MTG::createBuilder(true)->addEmbed($embed));
        });
    }

    private function handleCache(MTG $mtg, Interaction $interaction): PromiseInterface
    {
        $factory = $this->runtime->cacheFactory();
        if ($factory === null) {
            return $interaction->updateOriginalResponse(MTG::createBuilder(true)->setContent('Rigmesh RAM cache is disabled.'));
        }

        $embed = (new Embed($mtg))
            ->setColor(self::COLOR_OK)
            ->setTitle('Rigmesh RAM cache')
            ->setTimestamp();
        foreach (self::formatCacheStats($factory->stats()) as $field) {
            $embed->addFieldValues(...$field);
        }

        return $interaction->updateOriginalResponse(MTG::createBuilder(true)->addEmbed($embed));
    }

    private function handleShards(MTG $mtg, Interaction $interaction, bool $restartPlan, string $userId): PromiseInterface
    {
        $coord = $this->runtime->shardCoordinator();
        $payload = [
            'stats' => $coord->aggregateStats(),
            'shards' => $coord->shards(),
        ];
        if ($restartPlan) {
            $payload['restart_plan'] = $coord->requestRollingRestart(['max_concurrent' => 1, 'reason' => 'discord_mesh_command']);
            $this->runtime->auditTrail()->record($userId, 'mesh.shards.restart_plan', 'control', 'ok', [
                'plan_id' => $payload['restart_plan']['plan_id'] ?? '',
            ]);
        }

        return $interaction->updateOriginalResponse(MTG::createBuilder(true)->addEmbed($this->jsonEmbed($mtg, 'Rigmesh shard coordinator', $payload)));
    }

    private function handleAudit(MTG $mtg, Interaction $interaction): PromiseInterface
    {
        $summary = $this->runtime->auditTrail()->summary();
        $embed = (new Embed($mtg))
            ->setColor(! empty($summary['ok']) ? self::COLOR_OK : self::COLOR_ERR)
            ->setTitle('Rigmesh signed audit trail')
            ->setTimestamp()
            ->addFieldValues(...self::field('Integrity', ! empty($summary['ok']) ? '✅ verified' : '❌ failed', true))
            ->addFieldValues(...self::field('Entries Verified', (string) ($summary['entries_verified'] ?? 0), true))
            ->addFieldValues(...self::field('Head Hash', '`'.(string) ($summary['head_hash_short'] ?? '').'`', true))
            ->addFieldValues(...self::field('Signer Peer ID', '`'.(string) ($summary['signer_peer_id'] ?? 'unavailable').'`', true))
            ->addFieldValues(...self::field('Provenance', '`'.(string) ($summary['provenance'] ?? 'measured').'`', true));

        if (! empty($summary['error'])) {
            $embed->addFieldValues(...self::field('Error', PrivacySanitizer::sanitizeString((string) $summary['error']), false));
        }

        return $interaction->updateOriginalResponse(MTG::createBuilder(true)->addEmbed($embed));
    }

    private function handleBackup(MTG $mtg, Interaction $interaction, string $userId): PromiseInterface
    {
        $result = $this->runtime->runBackup();
        $ok = ($result['ok'] ?? false) === true;
        $this->runtime->auditTrail()->record($userId, 'mesh.backup', 'storage_write', $ok ? 'ok' : 'error', [
            'checkpoint_id' => (string) ($result['checkpoint_id'] ?? ''),
            'files_count' => (int) ($result['files_count'] ?? 0),
        ]);

        return $interaction->updateOriginalResponse(MTG::createBuilder(true)->addEmbed($this->jsonEmbed($mtg, 'Rigmesh state backup', $result)));
    }

    private function handleJob(
        MTG $mtg,
        Interaction $interaction,
        string $action,
        ?string $jobId,
        ?string $workloadId,
        ?string $paramsJson,
        string $userId,
    ): PromiseInterface {
        $bridge = $this->runtime->bridge();

        $promise = match ($action) {
            'status' => $bridge->jobStatus($jobId),
            'logs' => $jobId !== null && $jobId !== ''
                ? $bridge->jobLogs($jobId)
                : null,
            'cancel' => $jobId !== null && $jobId !== ''
                ? $bridge->jobCancel($jobId)
                : null,
            'submit' => $this->submitJob($bridge, $workloadId, $paramsJson),
            default => null,
        };

        if ($promise === null) {
            $hint = match ($action) {
                'logs', 'cancel' => 'Provide `job_id` for `/mesh job action:'.$action.'`.',
                'submit' => 'Provide `workload_id` (and optional valid JSON object `params_json`) for `/mesh job action:submit`.',
                default => 'Unknown job action.',
            };

            return $interaction->updateOriginalResponse(MTG::createBuilder(true)->setContent($hint));
        }

        return $promise->then(function (array $res) use ($mtg, $interaction, $action, $userId): PromiseInterface {
            if ($action === 'submit' || $action === 'cancel') {
                $this->runtime->auditTrail()->record($userId, 'mesh.job.'.$action, $action === 'submit' ? 'compute' : 'control', ($res['ok'] ?? false) ? 'ok' : 'error');
            }

            return $interaction->updateOriginalResponse(MTG::createBuilder(true)->addEmbed($this->jsonEmbed($mtg, 'Rigmesh job '.$action, $res)));
        });
    }

    private function submitJob(RigmeshBridge $bridge, ?string $workloadId, ?string $paramsJson): ?PromiseInterface
    {
        if ($workloadId === null || trim($workloadId) === '') {
            return null;
        }
        $params = [];
        if ($paramsJson !== null && trim($paramsJson) !== '') {
            $decoded = json_decode($paramsJson, true);
            if (! is_array($decoded) || ($decoded !== [] && array_is_list($decoded))) {
                return null;
            }
            $params = $decoded;
        }

        return $bridge->jobSubmit(trim($workloadId), $params);
    }

    private function handleSelfTest(MTG $mtg, Interaction $interaction, string $userId): PromiseInterface
    {
        return $this->runtime->runSelfTest()->then(function (array $report) use ($mtg, $interaction, $userId): PromiseInterface {
            $this->runtime->auditTrail()->record($userId, 'mesh.selftest.command', 'observe', ($report['ok'] ?? false) ? 'ok' : 'error', [
                'overall' => (string) ($report['overall'] ?? 'unknown'),
            ]);

            $formatted = self::formatSelfTestReport($report);
            $embed = (new Embed($mtg))
                ->setColor($formatted['color'])
                ->setTitle($formatted['title'])
                ->setDescription($formatted['description'])
                ->setTimestamp();
            foreach ($formatted['fields'] as $field) {
                $embed->addFieldValues(...$field);
            }

            return $interaction->updateOriginalResponse(MTG::createBuilder(true)->addEmbed($embed));
        });
    }

    /** @param array<string, mixed> $data */
    private function jsonEmbed(MTG $mtg, string $title, array $data): Embed
    {
        $ok = ($data['ok'] ?? true) === true && empty($data['error']);
        $offline = ! empty($data['offline']);
        $color = $ok ? self::COLOR_OK : ($offline ? self::COLOR_WARN : self::COLOR_ERR);
        $safe = PrivacySanitizer::sanitizeArray($data);
        $json = json_encode($safe, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}';

        return (new Embed($mtg))
            ->setColor($color)
            ->setTitle($title)
            ->setDescription("```json\n".Text::clip($json, 3900)."\n```")
            ->setTimestamp();
    }

    /** @return array{0: string, 1: string, 2: bool} */
    private static function field(string $name, string $value, bool $inline = false): array
    {
        return [Text::clip($name, 256), $value !== '' ? Text::clip($value, 1024) : '—', $inline];
    }

    private static function isGuildManager(Interaction $interaction): bool
    {
        $rawMember = $interaction->getRawAttributes()['member'] ?? null;
        $rawPerms = is_array($rawMember) ? ($rawMember['permissions'] ?? null) : (is_object($rawMember) ? ($rawMember->permissions ?? null) : null);
        if (is_int($rawPerms) || (is_string($rawPerms) && $rawPerms !== '' && ctype_digit($rawPerms))) {
            $bits = (int) $rawPerms;
            if ((($bits >> RolePermission::ADMINISTRATOR) & 1) === 1 || (($bits >> RolePermission::MANAGE_GUILD) & 1) === 1) {
                return true;
            }
        }

        $member = $interaction->member ?? null;
        if (! $member instanceof Member) {
            return false;
        }

        $guild = $member->guild;
        if ($guild !== null && (string) $guild->owner_id === (string) $member->id) {
            return true;
        }

        try {
            $perms = $member->getPermissions();
            if ($perms instanceof RolePermission && (! empty($perms->administrator) || ! empty($perms->manage_guild))) {
                return true;
            }
        } catch (\Throwable) {
        }

        if ($guild !== null) {
            try {
                foreach ($member->roles as $role) {
                    if ($role instanceof Role && $role->permissions instanceof RolePermission && (! empty($role->permissions->administrator) || ! empty($role->permissions->manage_guild))) {
                        return true;
                    }
                }
            } catch (\Throwable) {
            }
        }

        return false;
    }
}
