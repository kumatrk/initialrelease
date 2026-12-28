<?php

declare(strict_types=1);

namespace SimpleKuma\Tracking;

/**
 * Token params that are unique per click (or otherwise not reportable) must stay
 * on clicks.extra_json for postbacks/CAPI, but must not be written into
 * clicks_stats_by_token_daily / hourly.
 */
final class TokenAggregateSkip
{
    /**
     * Normalized names (lowercase, no underscores/hyphens/spaces).
     *
     * @var list<string>
     */
    private const SKIP_NORMALIZED = [
        'clickid',
        'userid',
        'transactionid',
        'timestamp',
        'time',
        'ipaddress',
        'txid',
        'eventid',
        'conversionstracking',
        'gclid',
        'gbraid',
        'wbraid',
        'fbclid',
        'msclkid',
        'ttclid',
        'dclid',
    ];

    public static function normalizeParam(string $param): string
    {
        $param = strtolower(trim($param));

        return str_replace(['_', '-', ' '], '', $param);
    }

    /**
     * @param list<string> $externalIdParams Traffic-source External ID parameter names
     */
    public static function shouldSkip(string $param, array $externalIdParams = []): bool
    {
        $normalized = self::normalizeParam($param);
        if ($normalized === '') {
            return true;
        }
        if (in_array($normalized, self::SKIP_NORMALIZED, true)) {
            return true;
        }
        foreach ($externalIdParams as $external) {
            if (self::normalizeParam((string) $external) === $normalized) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    public static function skipNormalizedNames(): array
    {
        return self::SKIP_NORMALIZED;
    }

    /**
     * Collect External ID parameter names from traffic_sources.tokens_json.
     *
     * @param mixed $tokensJson decoded array or JSON string
     * @return list<string>
     */
    public static function externalIdParamsFromTokens($tokensJson): array
    {
        if (is_string($tokensJson) && $tokensJson !== '') {
            $decoded = json_decode($tokensJson, true);
            $tokensJson = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($tokensJson)) {
            return [];
        }

        $params = [];
        foreach ($tokensJson as $token) {
            if (!is_array($token)) {
                continue;
            }
            $name = strtolower(trim((string) ($token['name'] ?? '')));
            $parameter = trim((string) ($token['parameter'] ?? ''));
            if ($parameter === '') {
                continue;
            }
            if ($name === 'external id' || $name === 'external id token' || str_starts_with($name, 'external id')) {
                $params[] = $parameter;
            }
        }

        return array_values(array_unique($params));
    }
}
