<?php

declare(strict_types=1);

namespace SimpleKuma\Tracking;

use mysqli;

/**
 * Write-time final destination for Click Lookup / audit.
 * Stored under clicks.extra_json.exit — additive; old rows may omit it.
 */
final class ClickExit
{
    public const KIND_OFFER = 'offer';
    public const KIND_LANDING = 'landing';
    public const KIND_REDIRECT_RULE = 'redirect_rule';
    public const KIND_SAFE_URL = 'safe_url';
    public const KIND_RECORD_ONLY = 'record_only';
    public const KIND_NO_DESTINATION = 'no_destination';
    public const KIND_LAST_RESORT = 'last_resort';

    /** @var array<string, string> */
    private const LABELS = [
        self::KIND_OFFER => 'Offer',
        self::KIND_LANDING => 'Landing page',
        self::KIND_REDIRECT_RULE => 'Custom redirect (rule)',
        self::KIND_SAFE_URL => 'Safe URL (bot/proxy route)',
        self::KIND_RECORD_ONLY => 'Record only (no redirect)',
        self::KIND_NO_DESTINATION => 'No destination',
        self::KIND_LAST_RESORT => 'Last-resort URL',
    ];

    /**
     * Build the exit snapshot for a live path, then overlay BotRoute when it applies.
     *
     * @param array{
     *   kind: string,
     *   url?: string|null,
     *   offer_id?: int|null,
     *   landing_page_id?: int|null
     * } $live
     * @param array{mode: string, url: string|null}|null $botDecision from BotRoute::decision()
     * @return array<string, mixed>
     */
    public static function resolve(array $live, ?array $botDecision = null): array
    {
        $liveKind = self::normalizeKind((string) ($live['kind'] ?? self::KIND_NO_DESTINATION));
        $liveUrl = self::clipUrl(isset($live['url']) ? (string) $live['url'] : null);
        $offerId = isset($live['offer_id']) ? (int) $live['offer_id'] : null;
        if ($offerId !== null && $offerId <= 0) {
            $offerId = null;
        }
        $landingPageId = isset($live['landing_page_id']) ? (int) $live['landing_page_id'] : null;
        if ($landingPageId !== null && $landingPageId <= 0) {
            $landingPageId = null;
        }

        $kind = $liveKind;
        $url = $liveUrl;
        if (is_array($botDecision) && isset($botDecision['mode'])) {
            $mode = (string) $botDecision['mode'];
            if ($mode === BotRoute::MODE_SAFE_URL) {
                $kind = self::KIND_SAFE_URL;
                $url = self::clipUrl($botDecision['url'] ?? null) ?? $url;
            } elseif ($mode === BotRoute::MODE_RECORD_ONLY) {
                $kind = self::KIND_RECORD_ONLY;
                $url = null;
            }
        }

        $out = [
            'kind' => $kind,
            'label' => self::labelFor($kind),
            'url' => $url,
            'live_kind' => $liveKind,
            'live_label' => self::labelFor($liveKind),
            'live_url' => $liveUrl,
        ];
        if ($offerId !== null) {
            $out['offer_id'] = $offerId;
        }
        if ($landingPageId !== null) {
            $out['landing_page_id'] = $landingPageId;
        }
        if ($kind !== $liveKind) {
            $out['diverted_from_live'] = true;
        }

        return $out;
    }

    /**
     * Infer a display card for Click Lookup when exit was never written.
     *
     * @param array<string, mixed> $clickRow
     * @param array<string, mixed> $extra
     * @return array{kind: string, label: string, url: ?string, inferred: bool, note: ?string, live_kind: ?string, live_label: ?string, diverted_from_live: bool}
     */
    public static function present(array $clickRow, array $extra): array
    {
        $exit = is_array($extra['exit'] ?? null) ? $extra['exit'] : null;
        if ($exit !== null && isset($exit['kind'])) {
            $kind = self::normalizeKind((string) $exit['kind']);

            return [
                'kind' => $kind,
                'label' => isset($exit['label']) && is_string($exit['label']) && $exit['label'] !== ''
                    ? $exit['label']
                    : self::labelFor($kind),
                'url' => isset($exit['url']) && is_string($exit['url']) && $exit['url'] !== ''
                    ? $exit['url']
                    : null,
                'inferred' => false,
                'note' => null,
                'live_kind' => isset($exit['live_kind']) ? self::normalizeKind((string) $exit['live_kind']) : null,
                'live_label' => isset($exit['live_label']) && is_string($exit['live_label'])
                    ? $exit['live_label']
                    : (isset($exit['live_kind']) ? self::labelFor(self::normalizeKind((string) $exit['live_kind'])) : null),
                'diverted_from_live' => !empty($exit['diverted_from_live']),
            ];
        }

        // Best-effort for older rows (cannot recover Safe URL / Record only reliably).
        if (!empty($extra['redirect_rule_matched'])) {
            return [
                'kind' => self::KIND_REDIRECT_RULE,
                'label' => self::labelFor(self::KIND_REDIRECT_RULE),
                'url' => null,
                'inferred' => true,
                'note' => 'Inferred from older click data. Safe URL / Record only exits were not stored yet.',
                'live_kind' => null,
                'live_label' => null,
                'diverted_from_live' => false,
            ];
        }

        $offerId = isset($clickRow['offer_id']) ? (int) $clickRow['offer_id'] : 0;
        $lpId = isset($clickRow['landing_page_id']) ? (int) $clickRow['landing_page_id'] : 0;
        $lpClick = !empty($clickRow['lp_click']);

        if ($offerId > 0 && ($lpClick || $lpId <= 0)) {
            $kind = self::KIND_OFFER;
        } elseif ($lpId > 0) {
            $kind = self::KIND_LANDING;
        } else {
            $kind = self::KIND_NO_DESTINATION;
        }

        return [
            'kind' => $kind,
            'label' => self::labelFor($kind),
            'url' => null,
            'inferred' => true,
            'note' => 'Inferred from older click data. If Bot / proxy Safe URL or Record only was on, the real exit may differ.',
            'live_kind' => null,
            'live_label' => null,
            'diverted_from_live' => false,
        ];
    }

    public static function labelFor(string $kind): string
    {
        $kind = self::normalizeKind($kind);

        return self::LABELS[$kind] ?? 'Unknown';
    }

    /**
     * Patch exit (+ redirect_rule_matched) on an existing click without rewriting other extra_json keys.
     *
     * @param array<string, mixed> $exit
     */
    public static function updateStored(mysqli $db, string $clickId, array $exit, bool $redirectRuleMatched = false): void
    {
        $clickId = trim($clickId);
        if ($clickId === '') {
            return;
        }
        $stmt = $db->prepare('SELECT extra_json FROM clicks WHERE click_id = ? LIMIT 1');
        if ($stmt === false) {
            return;
        }
        $stmt->bind_param('s', $clickId);
        if (!$stmt->execute()) {
            $stmt->close();

            return;
        }
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) {
            return;
        }
        $extra = json_decode((string) ($row['extra_json'] ?? ''), true);
        if (!is_array($extra)) {
            $extra = [];
        }
        $extra['exit'] = $exit;
        if ($redirectRuleMatched) {
            $extra['redirect_rule_matched'] = true;
        }
        $json = json_encode($extra);
        if (!is_string($json)) {
            return;
        }
        $upd = $db->prepare('UPDATE clicks SET extra_json = ? WHERE click_id = ?');
        if ($upd === false) {
            return;
        }
        $upd->bind_param('ss', $json, $clickId);
        $upd->execute();
        $upd->close();
    }

    private static function normalizeKind(string $kind): string
    {
        $kind = strtolower(trim($kind));
        if (isset(self::LABELS[$kind])) {
            return $kind;
        }

        return self::KIND_NO_DESTINATION;
    }

    private static function clipUrl(?string $url): ?string
    {
        if ($url === null) {
            return null;
        }
        $url = trim($url);
        if ($url === '') {
            return null;
        }
        if (strlen($url) > 2000) {
            return substr($url, 0, 2000);
        }

        return $url;
    }
}
