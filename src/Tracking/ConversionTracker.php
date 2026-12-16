<?php

declare(strict_types=1);

namespace SimpleKuma\Tracking;

use mysqli;
use SimpleKuma\Database\ClicksTableResolver;
use SimpleKuma\Database\SchemaProbe;
use SimpleKuma\Settings\SettingsManager;

/**
 * Conversion Tracker
 * Handles conversion ingestion with deduplication and attribution window
 */
class ConversionTracker
{
    private mysqli $db;
    private ?SettingsManager $settings = null;
    private const DEFAULT_ATTRIBUTION_WINDOW_DAYS = 30;

    public function __construct(mysqli $db)
    {
        $this->db = $db;
        $this->settings = new SettingsManager($db);
    }

    /**
     * Track a conversion
     */
    public function trackConversion(string $clickId, array $data): array
    {
        // Validate click exists
        $click = $this->getClick($clickId);

        if (!$click) {
            return ['success' => false, 'message' => 'Click not found'];
        }

        // Check attribution window
        if (!$this->isWithinAttributionWindow($click)) {
            return ['success' => false, 'message' => 'Conversion outside attribution window'];
        }

        $resolved = ConversionEventKey::resolveFromParams($data);
        $eventKey = $resolved['event_key'];
        $data['event_key'] = $eventKey;

        // Check for duplicate
        if ($this->isDuplicate(
            $clickId,
            $data['txid'] ?? null,
            $data['event_id'] ?? null,
            $eventKey,
            $click
        )) {
            return ['success' => false, 'message' => 'Duplicate conversion'];
        }

        // Store conversion
        if ($this->storeConversion($clickId, $data)) {
            return ['success' => true, 'message' => 'Conversion tracked', 'event_key' => $eventKey];
        }

        return ['success' => false, 'message' => 'Failed to store conversion'];
    }

    /**
     * Get click by click_id
     */
    private function getClick(string $clickId): ?array
    {
        foreach (ClicksTableResolver::getClickLookupTables($this->db) as $table) {
            $sql = "SELECT * FROM `{$table}` WHERE click_id = ? LIMIT 1";
            $stmt = $this->db->prepare($sql);
            if (!$stmt) {
                continue;
            }
            $stmt->bind_param('s', $clickId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($row) {
                return $row;
            }
        }

        return null;
    }

    /**
     * Check if conversion is within attribution window.
     * Stored 0 = unlimited. Empty/missing/invalid falls back to 30 days (not zero).
     */
    private function isWithinAttributionWindow(array $click): bool
    {
        $clickTime = strtotime($click['ts']);
        $now = time();

        $raw = $this->settings->get('attribution_window_days', self::DEFAULT_ATTRIBUTION_WINDOW_DAYS);
        if ($raw === null || $raw === '' || !is_numeric($raw)) {
            $windowDays = self::DEFAULT_ATTRIBUTION_WINDOW_DAYS;
        } else {
            $windowDays = (int) $raw;
        }

        // Explicit 0 (or negative) = unlimited attribution
        if ($windowDays <= 0) {
            return true;
        }

        $windowSeconds = $windowDays * 24 * 60 * 60;

        return ($now - $clickTime) <= $windowSeconds;
    }

    /**
     * Check if conversion is duplicate.
     *
     * Rules:
     * - Same inbound event_id → duplicate
     * - Same click + same txid + same event_key → duplicate
     * - Same click + same txid + different event_key → allowed
     * - No txid/event_id: same click + same event_key (or both null) → duplicate (legacy),
     *   unless the campaign has allow_multiple_conversions enabled (Propush-style multi-earn)
     *
     * @param array<string, mixed> $click
     */
    private function isDuplicate(
        string $clickId,
        ?string $txid,
        ?string $eventId,
        ?string $eventKey,
        array $click
    ): bool {
        if ($eventId) {
            $stmt = $this->db->prepare(
                "SELECT COUNT(*) as count FROM conversions WHERE event_id = ?"
            );
            $stmt->bind_param('s', $eventId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ((int)($row['count'] ?? 0) > 0) {
                return true;
            }
        }

        $hasEventKeyColumn = $this->hasEventKeyColumn();

        if ($txid) {
            if ($hasEventKeyColumn) {
                if ($eventKey === null) {
                    $stmt = $this->db->prepare(
                        "SELECT COUNT(*) as count FROM conversions
                         WHERE click_id = ? AND txid = ? AND event_key IS NULL"
                    );
                    $stmt->bind_param('ss', $clickId, $txid);
                } else {
                    $stmt = $this->db->prepare(
                        "SELECT COUNT(*) as count FROM conversions
                         WHERE click_id = ? AND txid = ? AND event_key = ?"
                    );
                    $stmt->bind_param('sss', $clickId, $txid, $eventKey);
                }
            } else {
                $stmt = $this->db->prepare(
                    "SELECT COUNT(*) as count FROM conversions WHERE click_id = ? AND txid = ?"
                );
                $stmt->bind_param('ss', $clickId, $txid);
            }
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ((int)($row['count'] ?? 0) > 0) {
                return true;
            }
        }

        // No txid or event_id: preserve one-conversion-per-click for same event_key (legacy),
        // unless campaign allows multiple conversions on the same click.
        if (!$txid && !$eventId) {
            if ($this->campaignAllowsMultipleConversions($click)) {
                return false;
            }
            if ($hasEventKeyColumn) {
                if ($eventKey === null) {
                    $stmt = $this->db->prepare(
                        "SELECT COUNT(*) as count FROM conversions
                         WHERE click_id = ? AND event_key IS NULL"
                    );
                    $stmt->bind_param('s', $clickId);
                } else {
                    $stmt = $this->db->prepare(
                        "SELECT COUNT(*) as count FROM conversions
                         WHERE click_id = ? AND event_key = ?"
                    );
                    $stmt->bind_param('ss', $clickId, $eventKey);
                }
            } else {
                $stmt = $this->db->prepare(
                    "SELECT COUNT(*) as count FROM conversions WHERE click_id = ?"
                );
                $stmt->bind_param('s', $clickId);
            }
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ((int)($row['count'] ?? 0) > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $click
     */
    private function campaignAllowsMultipleConversions(array $click): bool
    {
        if (!$this->campaignsTableHasAllowMultipleConversions()) {
            return false;
        }
        $campaignId = isset($click['campaign_id']) ? (int)$click['campaign_id'] : 0;
        if ($campaignId <= 0) {
            return false;
        }
        $stmt = $this->db->prepare(
            'SELECT allow_multiple_conversions FROM campaigns WHERE id = ? LIMIT 1'
        );
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('i', $campaignId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        return !empty($row['allow_multiple_conversions']);
    }

    private function campaignsTableHasAllowMultipleConversions(): bool
    {
        return SchemaProbe::columnExists($this->db, 'campaigns', 'allow_multiple_conversions');
    }

    /**
     * Store conversion in database
     */
    private function storeConversion(string $clickId, array $data): bool
    {
        $txid = $data['txid'] ?? null;
        $eventId = $data['event_id'] ?? null;
        $eventKey = $data['event_key'] ?? null;
        $value = $data['value'] ?? null;
        $status = $data['status'] ?? 'pending';
        $payout = $data['payout'] ?? null;

        $offerFx = $this->lookupOfferFxForClick($clickId);
        $paramCurrency = ConversionRevenue::normalizeCurrency(
            isset($data['currency']) ? (string) $data['currency'] : null
        );
        // pixel/postback default currency=USD when omitted — prefer offer currency for FX booking.
        if (
            ($paramCurrency === null || ConversionRevenue::isUsd($paramCurrency))
            && !empty($offerFx['currency'])
            && !ConversionRevenue::isUsd($offerFx['currency'])
        ) {
            $currency = $offerFx['currency'];
        } else {
            $currency = $paramCurrency ?? ($offerFx['currency'] ?? 'USD');
        }

        $booked = ConversionRevenue::bookUsd(
            $payout !== null ? (float) $payout : null,
            $value !== null ? (float) $value : null,
            $currency,
            $offerFx['rate'] ?? null,
            $offerFx['currency'] ?? null
        );
        $currency = $booked['currency'];
        $fxRate = $booked['rate'];
        $revenueUsd = $booked['revenue_usd'];

        $data['currency'] = $currency;
        $data['fx_rate_to_usd'] = $fxRate;
        $data['revenue_usd'] = $revenueUsd;
        $data['conversion_epoch_ms'] = (int) round(microtime(true) * 1000);
        $sourceJson = json_encode($data);

        $hasEventKeyColumn = $this->hasEventKeyColumn();
        $hasRevenueUsd = SchemaProbe::columnExists($this->db, 'conversions', 'revenue_usd');

        if ($hasEventKeyColumn) {
            $stmt = $this->db->prepare(
                "INSERT INTO conversions
                (click_id, txid, event_id, event_key, value, currency, status, ts, payout, source_json)
                VALUES (?, ?, ?, ?, ?, ?, ?, NOW(), ?, ?)"
            );
            $stmt->bind_param(
                'ssssdssds',
                $clickId,
                $txid,
                $eventId,
                $eventKey,
                $value,
                $currency,
                $status,
                $payout,
                $sourceJson
            );
        } else {
            $stmt = $this->db->prepare(
                "INSERT INTO conversions
                (click_id, txid, event_id, value, currency, status, ts, payout, source_json)
                VALUES (?, ?, ?, ?, ?, ?, NOW(), ?, ?)"
            );
            $stmt->bind_param(
                'sssdssds',
                $clickId,
                $txid,
                $eventId,
                $value,
                $currency,
                $status,
                $payout,
                $sourceJson
            );
        }

        $success = $stmt->execute();

        if ($success) {
            $conversionId = (int) $stmt->insert_id;
            $stmt->close();
            if ($hasRevenueUsd && $conversionId > 0) {
                $this->persistConversionUsd($conversionId, $fxRate, $revenueUsd);
            }
            $this->firePostbacks($conversionId);
            $updater = new DailySummaryUpdater($this->db);
            $updater->upsertConversion($clickId, $payout, $value, $eventKey, $revenueUsd);
            // Deep Funnel path pre-agg (no-op unless funnel_path_key exists / tables present)
            if (ConversionStatsClassifier::countsAsConversion($eventKey, $this->db)) {
                $funnelRev = $revenueUsd !== null
                    ? (float) $revenueUsd
                    : ($payout !== null ? (float) $payout : ($value !== null ? (float) $value : 0.0));
                (new FunnelPathTracker($this->db))->recordConversion($clickId, $funnelRev, $eventKey);
            }
        } else {
            error_log('ConversionTracker: INSERT failed: ' . $stmt->error);
            $stmt->close();
        }

        return $success;
    }

    /**
     * @return array{currency: ?string, rate: ?float}
     */
    private function lookupOfferFxForClick(string $clickId): array
    {
        if (!SchemaProbe::columnExists($this->db, 'offers', 'payout_currency')) {
            return ['currency' => null, 'rate' => null];
        }
        $hasRate = SchemaProbe::columnExists($this->db, 'offers', 'fx_rate_to_usd');
        $rateSelect = $hasRate ? 'o.fx_rate_to_usd' : 'NULL AS fx_rate_to_usd';
        foreach (\SimpleKuma\Database\ClicksTableResolver::getClickLookupTables($this->db) as $clickTable) {
            $stmt = $this->db->prepare(
                "SELECT o.payout_currency, {$rateSelect}
                 FROM `{$clickTable}` c
                 INNER JOIN offers o ON o.id = c.offer_id
                 WHERE c.click_id = ? AND c.offer_id IS NOT NULL
                 LIMIT 1"
            );
            if (!$stmt) {
                continue;
            }
            $stmt->bind_param('s', $clickId);
            if (!$stmt->execute()) {
                $stmt->close();
                continue;
            }
            $res = $stmt->get_result();
            $row = $res ? $res->fetch_assoc() : null;
            $stmt->close();
            if (!$row) {
                continue;
            }
            $rate = isset($row['fx_rate_to_usd']) && $row['fx_rate_to_usd'] !== null
                ? (float) $row['fx_rate_to_usd']
                : null;

            $currency = ConversionRevenue::normalizeCurrency(
                isset($row['payout_currency']) ? (string) $row['payout_currency'] : null
            );
            if (($rate === null || $rate <= 0) && $currency !== null && !ConversionRevenue::isUsd($currency)) {
                $cached = (new FxRateService($this->db))->getCachedRateToUsd($currency);
                if ($cached !== null && $cached > 0) {
                    $rate = $cached;
                }
            }

            return [
                'currency' => $currency,
                'rate' => ($rate !== null && $rate > 0) ? $rate : null,
            ];
        }

        return ['currency' => null, 'rate' => null];
    }

    private function persistConversionUsd(int $conversionId, ?float $fxRate, ?float $revenueUsd): void
    {
        $hasRate = SchemaProbe::columnExists($this->db, 'conversions', 'fx_rate_to_usd');
        if ($revenueUsd === null && $fxRate === null) {
            return;
        }
        if ($hasRate && $fxRate === null) {
            $stmt = $this->db->prepare('UPDATE conversions SET revenue_usd = ?, fx_rate_to_usd = NULL WHERE id = ?');
            if (!$stmt) {
                return;
            }
            $stmt->bind_param('di', $revenueUsd, $conversionId);
            $stmt->execute();
            $stmt->close();
            return;
        }
        if ($hasRate) {
            $stmt = $this->db->prepare('UPDATE conversions SET revenue_usd = ?, fx_rate_to_usd = ? WHERE id = ?');
            if (!$stmt) {
                return;
            }
            $stmt->bind_param('ddi', $revenueUsd, $fxRate, $conversionId);
            $stmt->execute();
            $stmt->close();
            return;
        }
        $stmt = $this->db->prepare('UPDATE conversions SET revenue_usd = ? WHERE id = ?');
        if (!$stmt) {
            return;
        }
        $stmt->bind_param('di', $revenueUsd, $conversionId);
        $stmt->execute();
        $stmt->close();
    }

    private function hasEventKeyColumn(): bool
    {
        return SchemaProbe::columnExists($this->db, 'conversions', 'event_key');
    }

    /**
     * Fire postbacks for conversion (simplified for MVP)
     */
    private function firePostbacks(int $conversionId): void
    {
        $dispatcher = new PostbackDispatcher($this->db);

        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }

        $dispatcher->firePostbacks($conversionId);
    }
}
