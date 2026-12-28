<?php

declare(strict_types=1);

namespace SimpleKuma\Tracking;

/**
 * Click IDs are UUID v4 from a CSPRNG. Never mt_rand.
 */
final class ClickId
{
    public static function generate(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        $hex = bin2hex($bytes);

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12)
        );
    }

    public static function isDuplicateKeyError(int $errno, string $message): bool
    {
        if ($errno === 1062) {
            return true;
        }

        return stripos($message, 'Duplicate entry') !== false
            || stripos($message, 'Duplicate key') !== false;
    }
}
