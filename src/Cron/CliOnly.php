<?php

declare(strict_types=1);

namespace SimpleKuma\Cron;

/**
 * Refuse HTTP execution of shipped cron / maintenance scripts.
 */
final class CliOnly
{
    public static function assertOrExit(): void
    {
        if (PHP_SAPI === 'cli') {
            return;
        }

        http_response_code(403);
        if (!headers_sent()) {
            header('Content-Type: text/plain; charset=utf-8');
            header('X-Robots-Tag: noindex, nofollow', true);
        }
        echo "Forbidden: this script is CLI-only.\n";
        exit(1);
    }
}
