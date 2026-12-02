<?php

declare(strict_types=1);

namespace SimpleKuma\Tracking;

/**
 * Auto-append offer URL suffix at redirect time.
 *
 * Examples — all of these are valid suffix input:
 *   &subid={click_id}
 *   subid={click_id}
 *   ?subid={click_id}&source=abc
 *
 * append() never duplicates a query key that already exists on the
 * offer URL, respects URL fragments (#...), and returns the URL
 * unchanged when the suffix is empty.
 *
 * Suffix tokens ({click_id}, {ts_tokenN}, ...) are replaced by the
 * caller's ClickTokenReplacer when the suffix is appended BEFORE
 * token replacement — Redirector/LPRotator do exactly that.
 */
final class OfferUrlSuffix
{
    /**
     * Normalize user input for storage: trim, drop empties, keep as-is
     * otherwise (the leading & / ? is handled by append()).
     */
    public static function normalize(?string $suffix): ?string
    {
        if ($suffix === null) {
            return null;
        }
        $suffix = trim($suffix);
        return $suffix === '' ? null : $suffix;
    }

    /**
     * Append $suffix query params to $url.
     *
     * - Fragment (#...) stays at the end.
     * - Keys already present on $url are skipped (no duplicates).
     * - A suffix without any "=" (e.g. a path fragment) is appended
     *   verbatim with the correct separator fallback.
     */
    public static function append(string $url, ?string $suffix): string
    {
        $suffix = self::normalize($suffix);
        if ($suffix === null || $url === '') {
            return $url;
        }

        // Strip fragment so query stays before #part
        $fragment = '';
        $base = $url;
        $hashPos = strpos($url, '#');
        if ($hashPos !== false) {
            $base = substr($url, 0, $hashPos);
            $fragment = substr($url, $hashPos);
        }

        // Existing query keys
        $existingKeys = [];
        $qPos = strpos($base, '?');
        if ($qPos !== false) {
            $query = substr($base, $qPos + 1);
            foreach (explode('&', $query) as $pair) {
                if ($pair === '') {
                    continue;
                }
                $eq = strpos($pair, '=');
                $key = $eq === false ? $pair : substr($pair, 0, $eq);
                $key = urldecode($key);
                if ($key !== '') {
                    $existingKeys[$key] = true;
                }
            }
        }

        // Parse suffix into params, skipping leading ? / &
        $suffixBody = ltrim($suffix, "?&");
        $toAdd = [];
        if ($suffixBody !== '') {
            foreach (explode('&', $suffixBody) as $pair) {
                if ($pair === '') {
                    continue;
                }
                $eq = strpos($pair, '=');
                $key = $eq === false ? $pair : substr($pair, 0, $eq);
                $decodedKey = urldecode($key);
                if ($decodedKey !== '' && isset($existingKeys[$decodedKey])) {
                    continue; // already on the URL/suffix — never duplicate
                }
                if ($decodedKey !== '') {
                    $existingKeys[$decodedKey] = true;
                }
                $toAdd[] = $pair;
            }
        }

        if ($toAdd === []) {
            return $url;
        }

        $query = implode('&', $toAdd);
        $separator = $qPos !== false ? '&' : '?';
        return $base . $separator . $query . $fragment;
    }
}
