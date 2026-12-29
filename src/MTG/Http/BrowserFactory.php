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

namespace MTG\Http;

use React\EventLoop\LoopInterface;
use React\Http\Browser;
use React\Socket\Connector;

/**
 * Creates configured ReactPHP {@see Browser} instances with Windows-safe DNS
 * defaults (avoiding `react/dns`'s removed `wmic` fallback on Windows 11).
 *
 * @since 1.2.0
 */
final class BrowserFactory
{
    public const string DEFAULT_WINDOWS_DNS = '1.1.1.1';

    /**
     * Returns socket options with a Windows-safe DNS default when none is set.
     *
     * @param array<string, mixed> $socketOptions
     *
     * @return array<string, mixed>
     */
    public static function socketOptions(array $socketOptions = []): array
    {
        if (PHP_OS_FAMILY === 'Windows' && ! array_key_exists('dns', $socketOptions)) {
            $socketOptions['dns'] = self::DEFAULT_WINDOWS_DNS;
        }

        return $socketOptions;
    }

    /**
     * @param LoopInterface        $loop
     * @param array<string, mixed> $socketOptions
     * @param float|null           $timeout       Optional request timeout in seconds.
     */
    public static function create(LoopInterface $loop, array $socketOptions = [], ?float $timeout = null): Browser
    {
        $browser = new Browser(new Connector(self::socketOptions($socketOptions), $loop), $loop);

        return $timeout !== null ? $browser->withTimeout($timeout) : $browser;
    }
}
