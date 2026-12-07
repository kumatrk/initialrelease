<?php

declare(strict_types=1);

namespace SimpleKuma\Tracking;

use mysqli;
use SimpleKuma\Database\SchemaProbe;

/**
 * Book-time USD normalization for conversion revenue (37.1).
 *
 * Historical rows keep NULL revenue_usd → SQL falls back to COALESCE(payout, value)
 * so existing USD installs stay numerically identical.
 */
final class ConversionRevenue
{
    /** Common affiliate payout currencies for the Offer form. */
    public const COMMON_CURRENCIES = ['USD', 'EUR', 'GBP', 'CAD', 'AUD', 'CHF', 'PLN', 'BRL', 'SEK', 'NOK', 'DKK', 'CZK', 'RON', 'HUF', 'MXN', 'JPY', 'INR', 'TRY', 'ZAR'];

    public static function normalizeCurrency(?string $code): ?string
    {
        if ($code === null) {
            return null;
        }
        $code = strtoupper(trim($code));
        if ($code === '' || !preg_match('/^[A-Z]{3}$/', $code)) {
            return null;
        }

        return $code;
    }

    public static function isUsd(?string $code): bool
    {
        $code = self::normalizeCurrency($code);

        return $code === null || $code === 'USD';
    }

    /**
     * SQL amount expression for reporting. Prefers revenue_usd when the column exists.
     */
    public static function amountSql(?mysqli $db = null, string $alias = 'cv'): string
    {
        $p = $alias !== '' ? rtrim($alias, '.') . '.' : '';
        if ($db !== null && SchemaProbe::columnExists($db, 'conversions', 'revenue_usd')) {
            return "COALESCE({$p}revenue_usd, {$p}payout, {$p}value)";
        }

        return "COALESCE({$p}payout, {$p}value)";
    }

    /**
     * @return array{currency: string, rate: float|null, revenue_usd: float|null}
     */
    public static function bookUsd(
        ?float $payout,
        ?float $value,
        ?string $currency,
        ?float $offerRateToUsd,
        ?string $offerCurrency = null
    ): array {
        $native = $payout !== null ? (float) $payout : ($value !== null ? (float) $value : null);
        $cur = self::normalizeCurrency($currency);
        if ($cur === null) {
            $cur = self::normalizeCurrency($offerCurrency) ?? 'USD';
        }

        if ($native === null) {
            return ['currency' => $cur, 'rate' => null, 'revenue_usd' => null];
        }

        if (self::isUsd($cur)) {
            return ['currency' => 'USD', 'rate' => 1.0, 'revenue_usd' => $native];
        }

        $rate = $offerRateToUsd !== null && $offerRateToUsd > 0 ? (float) $offerRateToUsd : null;
        if ($rate === null) {
            // No rate yet — leave revenue_usd NULL so stats keep legacy native amount.
            return ['currency' => $cur, 'rate' => null, 'revenue_usd' => null];
        }

        return [
            'currency' => $cur,
            'rate' => $rate,
            'revenue_usd' => round($native * $rate, 6),
        ];
    }
}
