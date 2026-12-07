<?php

declare(strict_types=1);

namespace SimpleKuma\Tracking;

use RuntimeException;

/**
 * Privacy-safe FX fetch from Frankfurter (ECB reference rates).
 *
 * Hardening goals:
 * - HTTPS only to a fixed host allowlist (no open SSRF)
 * - No SimpleKuma / install / domain identifiers in User-Agent, Referer, query, or body
 * - Request only ISO currency codes — never offer names, URLs, or account data
 * - TLS verify on; redirects re-checked against allowlist
 */
final class FxRateClient
{
    private const HOST = 'api.frankfurter.dev';
    private const MAX_BYTES = 65536;
    private const TIMEOUT = 12;

    /**
     * Fetch USD-per-1-unit rates for the given ISO currencies (excludes USD).
     *
     * Uses one batched request: base=USD quotes=… then inverts (1/quote).
     *
     * @param list<string> $currencies
     * @return array{date: string, rates: array<string, float>}
     */
    public function fetchRatesToUsd(array $currencies): array
    {
        $codes = [];
        foreach ($currencies as $code) {
            $n = ConversionRevenue::normalizeCurrency($code);
            if ($n === null || ConversionRevenue::isUsd($n)) {
                continue;
            }
            $codes[$n] = true;
        }
        $codes = array_keys($codes);
        if ($codes === []) {
            return ['date' => gmdate('Y-m-d'), 'rates' => []];
        }
        sort($codes);

        // base=USD → values are "units of quote per 1 USD". Invert for rate_to_usd.
        $url = 'https://' . self::HOST . '/v2/rates?base=USD&quotes=' . rawurlencode(implode(',', $codes));
        $payload = $this->getJson($url);

        // v2 returns a list: [{base, quote, rate, date}, ...] where rate = quote per 1 USD.
        $rows = $payload;
        if (isset($payload['rates']) && is_array($payload['rates'])) {
            // Legacy object shape fallback: { base, date, rates: { EUR: 0.92 } }
            $rows = [];
            foreach ($payload['rates'] as $quote => $rate) {
                $rows[] = [
                    'base' => (string) ($payload['base'] ?? 'USD'),
                    'quote' => (string) $quote,
                    'rate' => $rate,
                    'date' => $payload['date'] ?? null,
                ];
            }
        }
        if ($rows === [] || !array_is_list($rows)) {
            throw new RuntimeException('FX provider returned an unexpected payload.');
        }

        $out = [];
        $date = gmdate('Y-m-d');
        $wanted = array_fill_keys($codes, true);
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $quote = ConversionRevenue::normalizeCurrency(isset($row['quote']) ? (string) $row['quote'] : null);
            if ($quote === null || !isset($wanted[$quote])) {
                continue;
            }
            $perUsd = (float) ($row['rate'] ?? 0);
            if ($perUsd <= 0) {
                continue;
            }
            $out[$quote] = round(1.0 / $perUsd, 8);
            if (!empty($row['date'])) {
                $date = (string) $row['date'];
            }
        }

        return ['date' => $date, 'rates' => $out];
    }

    /**
     * @return array<int|string, mixed>
     */
    private function getJson(string $url): array
    {
        $this->assertAllowlistedUrl($url);

        if (!function_exists('curl_init')) {
            throw new RuntimeException('cURL is required for FX rate updates.');
        }

        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 2,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            // Generic UA on purpose — do not fingerprint installs as Kuma.
            CURLOPT_USERAGENT => 'PHP-HTTP-Client/1.0',
            CURLOPT_TIMEOUT => self::TIMEOUT,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HTTPHEADER => [
                'Accept: application/json',
                // Explicitly suppress Referer leakage on some libcurl builds.
                'Referer:',
            ],
            // Do not send cookies or install auth anywhere.
            CURLOPT_COOKIEFILE => '',
            CURLOPT_COOKIEJAR => '',
        ]);

        $body = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $effectiveUrl = (string) curl_getinfo($ch, CURLINFO_EFFECTIVE_URL);
        $error = curl_error($ch);
        curl_close($ch);

        if ($effectiveUrl !== '') {
            $this->assertAllowlistedUrl($effectiveUrl);
        }
        if ($error !== '') {
            throw new RuntimeException('FX network error.');
        }
        if (!is_string($body) || $body === '') {
            throw new RuntimeException('FX provider returned an empty response.');
        }
        if (strlen($body) > self::MAX_BYTES) {
            throw new RuntimeException('FX provider response too large.');
        }
        if ($httpCode !== 200) {
            throw new RuntimeException('FX provider HTTP ' . $httpCode . '.');
        }

        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('FX provider returned invalid JSON.');
        }

        return $decoded;
    }

    private function assertAllowlistedUrl(string $url): void
    {
        $parts = parse_url($url);
        if (!is_array($parts)) {
            throw new RuntimeException('Invalid FX URL.');
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = (string) ($parts['path'] ?? '');
        if ($scheme !== 'https' || $host !== self::HOST) {
            throw new RuntimeException('FX host not allowlisted.');
        }
        // Only the public rates endpoints — never arbitrary paths on that host.
        if (!preg_match('#^/v2/rates/?$#', $path) && !preg_match('#^/v2/rate/[a-z]{3}/[a-z]{3}/?$#i', $path)) {
            throw new RuntimeException('FX path not allowlisted.');
        }
        // Reject userinfo / non-default ports.
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new RuntimeException('FX URL credentials not allowed.');
        }
        if (isset($parts['port']) && (int) $parts['port'] !== 443) {
            throw new RuntimeException('FX URL port not allowlisted.');
        }
    }
}
