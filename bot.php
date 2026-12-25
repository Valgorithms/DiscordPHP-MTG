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

namespace MTG;

use Discord\Parts\Channel\Channel;
use Discord\Parts\User\Activity;
use Discord\Parts\User\User;
use Discord\WebSockets\Intents;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Level;
use Monolog\Logger;
use MTG\Mesh\MeshConfig;
use MTG\Mesh\MeshRuntime;
use MTG\Modules\About;
use MTG\Modules\Boosters;
use MTG\Modules\Cards;
use MTG\Modules\Decks;
use MTG\Modules\Help;
use MTG\Modules\Lookup;
use MTG\Modules\MeshModule;
use MTG\Modules\Sets;
use Valgorithms\Rigmesh\Protocol\Privacy\PrivacySanitizer;

use function React\Promise\set_rejection_handler;

ini_set('display_errors', 1);
error_reporting(E_ALL);

set_time_limit(0);
ignore_user_abort(true);
ini_set('max_execution_time', 0);
ini_set('memory_limit', '-1'); // Unlimited memory usage

/**
 * The project base directory. Works when run as `php bot.php` from the repo, and
 * when run as a phpacker/phpmicro binary (which lands nested under
 * `bin/build/<name>/<platform>/`) launched directly or from a shortcut, from any
 * working directory: walk up from the real executable path, then the working
 * directory, to the first ancestor with `vendor/autoload.php` or a `.env`.
 */
$baseDir = (static function (): string {
    $seen = [];
    foreach ([\Phar::running(false) ?: null, __FILE__, \getcwd() ?: null] as $start) {
        if ($start === null) {
            continue;
        }
        $dir = \is_dir($start) ? $start : \dirname((string) \preg_replace('#^phar://#', '', $start));
        for ($i = 0; $i < 12; $i++) {
            if (isset($seen[$dir])) {
                break;
            }
            $seen[$dir] = true;
            if (\is_file($dir.'/vendor/autoload.php') || \is_file($dir.'/.env')) {
                return $dir;
            }
            if (($up = \dirname($dir)) === $dir) {
                break;
            }
            $dir = $up;
        }
    }

    return \getcwd() ?: __DIR__;
})();

$autoload_path = file_exists(__DIR__.'/vendor/autoload.php') ? __DIR__.'/vendor/autoload.php'
    : (file_exists($baseDir.'/vendor/autoload.php') ? $baseDir.'/vendor/autoload.php' : null);
$autoload_path ? require ($autoload_path) : throw new \Exception('Composer autoloader not found. Run `composer install`, or keep the binary inside the project directory.');

/**
 * Minimal `KEY=value` .env loader (no dependency). The real environment wins.
 */
function loadEnv(string $filePath): void
{
    if (! file_exists($filePath)) {
        throw new \Exception('The .env file does not exist.');
    }

    $lines = file($filePath, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if ($lines === false) {
        throw new \RuntimeException('Failed to read .env file.');
    }
    $trimmedLines = array_map('trim', $lines);
    $filteredLines = array_filter($trimmedLines, fn ($line) => $line && ! str_starts_with($line, '#') && str_contains($line, '='));

    array_walk($filteredLines, function ($line) {
        [$name, $value] = array_map('trim', explode('=', $line, 2));
        if (! array_key_exists($name, $_ENV) && getenv($name) === false) {
            putenv(sprintf('%s=%s', $name, $value));
        }
    });
}

$env_path = file_exists($baseDir.'/.env') ? $baseDir.'/.env'
    : (file_exists(getcwd().'/.env') ? getcwd().'/.env' : null);
$env_path ? loadEnv($env_path) : throw new \Exception('The .env file does not exist. Create one in the project directory ('.$baseDir.').');

$technician_id = getenv('technician_id') ?: '116927250145869826'; // Default to Valithor Obsidion's ID
$owner_id = getenv('OWNER_ID') ?: null;

try {
    $level = Level::fromName(getenv('LOG_LEVEL') ?: 'debug');
} catch (\UnhandledMatchError|\ValueError) {
    $level = Level::Debug;
}
$streamHandler = new StreamHandler('php://stdout', $level);
$streamHandler->setFormatter(new LineFormatter(null, null, true, true, true));
$logger = new Logger('MTGCARDINFOBOT', [$streamHandler]);
set_rejection_handler(function (\Throwable $e) use ($logger): void {
    $message = PrivacySanitizer::sanitizeString($e->getMessage());
    $trace = PrivacySanitizer::sanitizeString(str_replace('#', "\n#", $e->getTraceAsString()));
    $logger->warning("Unhandled Promise Rejection: {$message} [{$e->getFile()}:{$e->getLine()}] {$trace}");
});

// Optional fail-soft Rigmesh integration (RAM cache, signed audit log, backups, shards, loopback IPC).
$meshConfig = MeshConfig::fromArray([], $_ENV + getenv());
$meshRuntime = MeshRuntime::create(
    config: $meshConfig,
    baseDir: $baseDir,
    ownerId: $owner_id,
    logger: $logger,
);
$logger->info('[rigmesh] initialized', $meshConfig->toSanitizedArray());
$meshRuntime->auditTrail()->record('system', 'bot.startup', 'observe', 'ok', [
    'php' => PHP_VERSION,
    'ram_cache' => $meshRuntime->cacheConfig() !== null,
]);

// `[[Card Name]]` in chat needs the privileged Message Content intent: turn it
// on for the application in the Developer Portal before setting this, or the
// gateway refuses the connection.
$inline = filter_var(getenv('MTG_INLINE_LOOKUPS') ?: false, FILTER_VALIDATE_BOOLEAN);

$mtgOptions = [
    'logger' => $logger,
    'socket_options' => [
        'dns' => '8.8.8.8',
    ],
    'token' => getenv('TOKEN'),
    'intents' => Intents::getDefaultIntents() | ($inline ? Intents::MESSAGE_CONTENT : 0),
    'useTransportCompression' => false, // Disable zlib-stream
    'usePayloadCompression' => true, // RFC1950 2.2
    'disableVoiceClient' => true, // Disable voice client
    'mtgjson' => [
        // MTGJSON's AllPrintings SQLite build (~700 MB), downloaded on first run and refreshed daily;
        // today's prices (~12 MB) are kept beside it.
        'database' => getenv('MTGJSON_DATABASE') ?: $baseDir.'/var/mtgjson/AllPrintings.sqlite',
        'prices' => in_array($prices = getenv('MTG_PRICES'), [false, ''], true) || filter_var($prices, FILTER_VALIDATE_BOOLEAN),
    ],
];
if (($cacheConfig = $meshRuntime->cacheConfig()) !== null) {
    $mtgOptions['cache'] = $cacheConfig;
}

$mtg = new MTG($mtgOptions);

// Features, booted in this order once the gateway and the application are ready.
$mtg
    ->addModule(new Cards())
    ->addModule(new Sets())
    ->addModule(new Boosters())
    ->addModule(new Decks())
    ->addModule(new Lookup($inline))
    ->addModule(new Help())
    ->addModule(new About())
    ->addModule(new MeshModule($meshRuntime));

$shutdownOnce = static function (string $reason) use ($meshRuntime): void {
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $meshRuntime->auditTrail()->record('system', 'bot.shutdown', 'observe', 'ok', ['reason' => $reason]);
    $meshRuntime->shutdown();
};
register_shutdown_function(static fn () => $shutdownOnce('php_shutdown'));

if (function_exists('pcntl_signal')) {
    foreach ([\SIGINT, \SIGTERM] as $sig) {
        $mtg->getLoop()->addSignal($sig, static function () use ($mtg, $shutdownOnce, $sig): void {
            $shutdownOnce('signal_'.$sig);
            $mtg->close();
        });
    }
}

$mtg->once('init', fn (MTG $mtg) => $mtg->updatePresence(new Activity($mtg, [
    'name' => 'Magic: The Gathering',
    'type' => Activity::TYPE_PLAYING,
])));

set_error_handler(static function (int $errno, string $errstr, ?string $errfile, ?int $errline) use (&$mtg, $logger, $technician_id): bool {
    // Respect @ suppression so benign warnings do not flood logs or DM the maintainer.
    if ((error_reporting() & $errno) === 0) {
        return false;
    }

    $safeErr = PrivacySanitizer::sanitizeString($errstr);
    $trace = implode("\n", array_map(
        static fn (array $frame): string => ($frame['file'] ?? '').':'.($frame['line'] ?? '').' '.($frame['function'] ?? ''),
        debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 20),
    ));
    $msg = sprintf("[%d] Error on `%s:%d`: %s\nBacktrace:\n```\n%s\n```", $errno, $errfile ?? '?', $errline ?? 0, $safeErr, PrivacySanitizer::sanitizeString($trace));
    $logger->error($msg);

    if (getenv('TESTING') || ! $mtg instanceof MTG) {
        return false;
    }

    $mtg->users->fetch($technician_id)
        ->then(static fn (User $user) => $user->getPrivateChannel())
        ->then(static fn (Channel $channel) => $channel->sendMessage(MTG::createBuilder(true)->setContent(substr($msg, 0, 2000))))
        ->then(null, static fn (\Throwable $e) => $logger->warning('Could not DM error report: '.PrivacySanitizer::sanitizeString($e->getMessage())));

    return false;
});

$mtg->run();
