<?php

declare(strict_types=1);

namespace SimpleKuma\Stats;

use mysqli;

/**
 * Optional FORCE INDEX hints for hot reporting joins.
 * Covering indexes avoid PK lookups into fat click rows (extra_json, etc.).
 *
 * Critical: idx_clicks_ts_stats_cover leads with (exclude_from_stats, ts, campaign_id, …).
 * Forcing it on a single-campaign query without (or even with) exclude equality still
 * ranges every campaign in the date window. Prefer idx_campaign_ts for one campaign.
 */
final class ClicksIndexHints
{
    public const CLICK_ID_COVER = 'idx_clicks_click_id_cover_stats';
    public const CAMPAIGN_TS = 'idx_campaign_ts';
    public const TS_STATS_COVER = 'idx_clicks_ts_stats_cover';
    public const CAMPAIGN_TS_OFFER = 'idx_clicks_campaign_ts_offer';

    /** @var array<string, bool> */
    private static array $indexCache = [];

    public static function clickIdCoverAlias(mysqli $db, string $alias = 'cl', string $table = 'clicks'): string
    {
        if ($table !== 'clicks' || !self::indexExists($db, self::CLICK_ID_COVER)) {
            return $alias;
        }

        return "{$alias} FORCE INDEX (" . self::CLICK_ID_COVER . ')';
    }

    /**
     * Single-campaign date-range aggregates (KPI lean, Hour/Date chart, breakdown L0).
     */
    public static function singleCampaignRangeForce(mysqli $db): string
    {
        return self::forceIndex($db, self::CAMPAIGN_TS);
    }

    /**
     * Multi-campaign / account-wide date-range aggregates (dashboard, combine, list).
     * Callers must put exclude_from_stats = 0 in WHERE when the column exists.
     */
    public static function multiCampaignCoverForce(mysqli $db): string
    {
        return self::forceIndex($db, self::TS_STATS_COVER);
    }

    public static function campaignOfferForce(mysqli $db): string
    {
        $force = self::forceIndex($db, self::CAMPAIGN_TS_OFFER);
        if ($force !== '') {
            return $force;
        }

        return self::singleCampaignRangeForce($db);
    }

    public static function forceIndex(mysqli $db, string $indexName): string
    {
        if ($indexName === '' || !self::indexExists($db, $indexName)) {
            return '';
        }

        return ' FORCE INDEX (' . $indexName . ')';
    }

    public static function clearCache(): void
    {
        self::$indexCache = [];
    }

    public static function indexExists(mysqli $db, string $indexName): bool
    {
        $key = spl_object_id($db) . ':' . $indexName;
        if (array_key_exists($key, self::$indexCache)) {
            return self::$indexCache[$key];
        }

        $stmt = $db->prepare(
            "SELECT 1
             FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = 'clicks'
               AND INDEX_NAME = ?
             LIMIT 1"
        );
        if ($stmt === false) {
            return self::$indexCache[$key] = false;
        }
        $stmt->bind_param('s', $indexName);
        $stmt->execute();
        $exists = (bool) $stmt->get_result()->fetch_row();
        $stmt->close();

        return self::$indexCache[$key] = $exists;
    }
}
