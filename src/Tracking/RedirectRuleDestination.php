<?php

declare(strict_types=1);

namespace SimpleKuma\Tracking;

/**
 * Finalize a Custom redirect (rule) outbound URL.
 *
 * Offer / network destinations already replace {click_id} and append click_id=.
 * Rule matches used to skip that — affiliate networks never received the id when
 * most traffic exited via redirect rules (e.g. sub1={click_id} left literal).
 */
final class RedirectRuleDestination
{
    /**
     * @param array<string, mixed> $campaign
     * @param array<string, mixed>|null $click Row from clicks (optional; click_id alone is enough for {click_id})
     */
    public static function finalize(
        string $url,
        string $clickId,
        array $campaign = [],
        ?array $click = null
    ): string {
        $url = trim($url);
        if ($url === '' || $clickId === '') {
            return $url;
        }

        $hadClickIdToken = (strpos($url, '{click_id}') !== false || strpos($url, '{clickid}') !== false);

        $clickRow = $click ?? [];
        if (($clickRow['click_id'] ?? '') === '') {
            $clickRow['click_id'] = $clickId;
        }

        if (self::urlContainsTokens($url)) {
            $replacer = new ClickTokenReplacer();
            $url = $replacer->replace($url, [
                'click' => $clickRow,
                'campaign' => $campaign,
                'all_traffic_sources' => [],
            ]);
            // ClickTokenReplacer only maps {click_id}; support {clickid} alias too
            if (strpos($url, '{clickid}') !== false) {
                $url = str_replace('{clickid}', $clickId, $url);
            }
        }

        // Same idea as Edge buildDestinationUrl: if the template already placed
        // the id via {click_id}, do not force a second click_id= param.
        if ($hadClickIdToken || self::urlHasClickIdOrClickidParam($url)) {
            return $url;
        }

        return self::appendClickId($url, $clickId);
    }

    public static function urlContainsTokens(string $url): bool
    {
        return preg_match('/\{[a-zA-Z0-9_]+\}/', $url) === 1;
    }

    public static function appendClickId(string $url, string $clickId): string
    {
        $fragment = '';
        $hashPos = strpos($url, '#');
        if ($hashPos !== false) {
            $fragment = substr($url, $hashPos);
            $url = substr($url, 0, $hashPos);
        }

        $join = strpos($url, '?') !== false ? '&' : '?';
        return $url . $join . 'click_id=' . rawurlencode($clickId) . $fragment;
    }

    /** True when click_id= or clickid= is already present with a real value. */
    public static function urlHasClickIdOrClickidParam(string $url): bool
    {
        $keys = ['click_id' => true, 'clickid' => true];

        $qPos = strpos($url, '?');
        if ($qPos === false) {
            return false;
        }

        $query = substr($url, $qPos + 1);
        $hashPos = strpos($query, '#');
        if ($hashPos !== false) {
            $query = substr($query, 0, $hashPos);
        }

        foreach (explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }
            $eq = strpos($pair, '=');
            $key = strtolower(urldecode($eq === false ? $pair : substr($pair, 0, $eq)));
            if ($key === '' || !isset($keys[$key])) {
                continue;
            }
            $val = $eq === false ? '' : urldecode(substr($pair, $eq + 1));
            if ($val !== '' && !preg_match('/^\{[a-zA-Z0-9_]+\}$/', $val)) {
                return true;
            }
        }

        return false;
    }
}
