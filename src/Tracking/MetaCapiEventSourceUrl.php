<?php

declare(strict_types=1);

namespace SimpleKuma\Tracking;

/**
 * Normalize operator-supplied CAPI event_source_url alias to origin only.
 */
final class MetaCapiEventSourceUrl
{
    /**
     * @return string|null scheme://host[:port]/ or null if invalid
     */
    public static function normalizeOrigin(?string $url): ?string
    {
        if ($url === null) {
            return null;
        }
        $url = trim($url);
        if ($url === '') {
            return null;
        }
        if (!preg_match('#^https?://#i', $url)) {
            $url = 'https://' . $url;
        }
        $parsed = parse_url($url);
        if (empty($parsed['scheme']) || empty($parsed['host'])) {
            return null;
        }
        $host = strtolower((string) $parsed['host']);
        if (!preg_match('/^[a-z0-9.-]+$/i', $host) && !filter_var($host, FILTER_VALIDATE_IP)) {
            return null;
        }
        $scheme = strtolower((string) $parsed['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            return null;
        }
        $origin = $scheme . '://' . $host;
        if (!empty($parsed['port'])) {
            $origin .= ':' . (int) $parsed['port'];
        }

        return $origin . '/';
    }
}
