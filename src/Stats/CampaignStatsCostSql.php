<?php

declare(strict_types=1);

namespace SimpleKuma\Stats;

use mysqli;
use SimpleKuma\Database\SchemaProbe;
use SimpleKuma\GoogleAds\GoogleAdsTokenHelper;

/**
 * Reusable Facebook + Google + manual cost SQL (aligned with campaign-stats queries).
 *
 * Meta allocation is ad-first, then adset fallback. Click-count denominators are
 * pre-aggregated once per (ad|adset, date, hour) and joined — never correlated
 * COUNT(*) per click (that path times out around ~100k clicks).
 */
final class CampaignStatsCostSql
{
    /** Placeholders inside facebookCostJoins (click_data + ad_counts + adset_counts + adset_has_ad_cost). */
    public const FB_JOIN_DATE_BINDS = 8;

    /** Placeholders inside googleCostJoins (ga_click_data + ga_counts). */
    public const GA_JOIN_DATE_BINDS = 4;

    /** FB + Google scoped joins. */
    public const SCOPED_JOIN_DATE_BINDS = self::FB_JOIN_DATE_BINDS + self::GA_JOIN_DATE_BINDS;

    /**
     * Per-click Facebook cost CASE expression (use inside SUM()).
     * Requires facebookCostJoins() so ad_counts / adset_counts / adset_has_ad_cost are present.
     */
    public static function perClickFacebookCostCase(string $clicksTable, string $clickDataAlias = 'click_data'): string
    {
        // $clicksTable kept for call-site compatibility; denominators come from joined pre-aggs.
        unset($clicksTable);

        return "CASE
            WHEN a_cost.delta_spend IS NOT NULL THEN
                a_cost.delta_spend / GREATEST(COALESCE(ad_counts.click_count, 1), 1)
            WHEN as_cost.delta_spend IS NOT NULL
                AND adset_has_ad_cost.adset_id IS NULL THEN
                as_cost.delta_spend / GREATEST(COALESCE(adset_counts.click_count, 1), 1)
            ELSE 0
        END";
    }

    /**
     * Per-click Google Ads cost CASE (campaign hourly costs allocated by campid).
     * Requires googleCostJoins() so ga_counts is present.
     */
    public static function perClickGoogleCostCase(string $clicksTable, string $gaAlias = 'ga_click_data'): string
    {
        unset($clicksTable);
        $gaCampId = "{$gaAlias}.ga_campaign_id";

        return "CASE
            WHEN ga_cost.delta_spend IS NOT NULL AND {$gaCampId} IS NOT NULL THEN
                ga_cost.delta_spend / GREATEST(COALESCE(ga_counts.click_count, 1), 1)
            ELSE 0
        END";
    }

    /**
     * click_data + pre-agg count joins + FB cost tables (append after main FROM clicks cl).
     *
     * Bind order (8× string dates): click_data from/to, ad_counts from/to,
     * adset_counts from/to, adset_has_ad_cost from/to.
     *
     * @return array{joins: string, requires_fb_ids: bool, date_binds: int}
     */
    public static function facebookCostJoins(string $clicksTable, string $clAlias = 'cl'): array
    {
        $joins = "
            LEFT JOIN (
                SELECT
                    click_id,
                    campaign_id,
                    ad_id,
                    adset_id,
                    DATE(ts) AS click_date,
                    HOUR(ts) AS click_hour
                FROM {$clicksTable}
                WHERE ts >= ? AND ts <= ?
            ) AS click_data ON click_data.click_id = {$clAlias}.click_id
            LEFT JOIN (
                SELECT
                    ad_id,
                    DATE(ts) AS click_date,
                    HOUR(ts) AS click_hour,
                    COUNT(*) AS click_count
                FROM {$clicksTable}
                WHERE ts >= ? AND ts <= ?
                  AND ad_id IS NOT NULL
                GROUP BY ad_id, DATE(ts), HOUR(ts)
            ) AS ad_counts ON
                ad_counts.ad_id = click_data.ad_id
                AND ad_counts.click_date = click_data.click_date
                AND ad_counts.click_hour = click_data.click_hour
            LEFT JOIN (
                SELECT
                    adset_id,
                    DATE(ts) AS click_date,
                    HOUR(ts) AS click_hour,
                    COUNT(*) AS click_count
                FROM {$clicksTable}
                WHERE ts >= ? AND ts <= ?
                  AND adset_id IS NOT NULL
                GROUP BY adset_id, DATE(ts), HOUR(ts)
            ) AS adset_counts ON
                adset_counts.adset_id = click_data.adset_id
                AND adset_counts.click_date = click_data.click_date
                AND adset_counts.click_hour = click_data.click_hour
            LEFT JOIN (
                -- Adset-hours that already have ad-level spend for clicks in range
                -- (replaces correlated NOT EXISTS in the old CASE).
                SELECT DISTINCT
                    c_check.adset_id,
                    a_check.date AS cost_date,
                    a_check.hour AS cost_hour
                FROM ad_hourly_costs a_check
                INNER JOIN {$clicksTable} c_check ON c_check.ad_id = a_check.ad_id
                INNER JOIN campaigns camp_check ON c_check.campaign_id = camp_check.id
                LEFT JOIN facebook_marketing_ad_accounts fmaa_check
                    ON camp_check.facebook_marketing_ad_account_id = fmaa_check.id
                WHERE c_check.ts >= ? AND c_check.ts <= ?
                  AND c_check.adset_id IS NOT NULL
                  AND a_check.date = DATE(c_check.ts)
                  AND a_check.hour = HOUR(c_check.ts)
                  AND (
                    fmaa_check.facebook_marketing_integration_id IS NULL
                    OR a_check.ad_account_id = fmaa_check.facebook_marketing_integration_id
                  )
            ) AS adset_has_ad_cost ON
                adset_has_ad_cost.adset_id = click_data.adset_id
                AND adset_has_ad_cost.cost_date = click_data.click_date
                AND adset_has_ad_cost.cost_hour = click_data.click_hour
            LEFT JOIN campaigns camp ON click_data.campaign_id = camp.id
            LEFT JOIN facebook_marketing_ad_accounts fmaa ON camp.facebook_marketing_ad_account_id = fmaa.id
            LEFT JOIN ad_hourly_costs a_cost ON
                a_cost.ad_id = click_data.ad_id
                AND a_cost.date = click_data.click_date
                AND a_cost.hour = click_data.click_hour
                AND (fmaa.facebook_marketing_integration_id IS NULL OR a_cost.ad_account_id = fmaa.facebook_marketing_integration_id)
            LEFT JOIN adset_hourly_costs as_cost ON
                as_cost.adset_id = click_data.adset_id
                AND as_cost.date = click_data.click_date
                AND as_cost.hour = click_data.click_hour
                AND (fmaa.facebook_marketing_integration_id IS NULL OR as_cost.ad_account_id = fmaa.facebook_marketing_integration_id)
                AND a_cost.delta_spend IS NULL
        ";

        return [
            'joins' => $joins,
            'requires_fb_ids' => false,
            'date_binds' => self::FB_JOIN_DATE_BINDS,
        ];
    }

    /**
     * Google campaign hourly cost joins (separate date binds from facebookCostJoins).
     *
     * Bind order (4× string dates): ga_click_data from/to, ga_counts from/to.
     *
     * @return array{joins: string, date_binds: int}
     */
    public static function googleCostJoins(string $clicksTable, string $clAlias = 'cl'): array
    {
        $campIdExtract = GoogleAdsTokenHelper::campaignIdExtractSql('extra_json');
        $campIdExtractC2 = GoogleAdsTokenHelper::campaignIdExtractSql('c2.extra_json');

        $joins = "
            LEFT JOIN (
                SELECT
                    click_id,
                    {$campIdExtract} AS ga_campaign_id,
                    DATE(ts) AS click_date,
                    HOUR(ts) AS click_hour
                FROM {$clicksTable}
                WHERE ts >= ? AND ts <= ?
            ) AS ga_click_data ON ga_click_data.click_id = {$clAlias}.click_id
            LEFT JOIN (
                SELECT
                    {$campIdExtractC2} AS ga_campaign_id,
                    DATE(c2.ts) AS click_date,
                    HOUR(c2.ts) AS click_hour,
                    COUNT(*) AS click_count
                FROM {$clicksTable} c2
                WHERE c2.ts >= ? AND c2.ts <= ?
                  AND {$campIdExtractC2} IS NOT NULL
                GROUP BY {$campIdExtractC2}, DATE(c2.ts), HOUR(c2.ts)
            ) AS ga_counts ON
                ga_counts.ga_campaign_id = ga_click_data.ga_campaign_id
                AND ga_counts.click_date = ga_click_data.click_date
                AND ga_counts.click_hour = ga_click_data.click_hour
            LEFT JOIN campaigns ga_camp ON {$clAlias}.campaign_id = ga_camp.id
            LEFT JOIN google_campaign_hourly_costs ga_cost ON
                CAST(ga_cost.campaign_id AS CHAR) = ga_click_data.ga_campaign_id
                AND ga_cost.date = ga_click_data.click_date
                AND ga_cost.hour = ga_click_data.click_hour
                AND (
                    ga_camp.google_ads_integration_id IS NULL
                    OR ga_cost.integration_id = ga_camp.google_ads_integration_id
                )
        ";

        return ['joins' => $joins, 'date_binds' => self::GA_JOIN_DATE_BINDS];
    }

    /**
     * FB + Google joins.
     *
     * @return array{joins: string, date_binds: int}
     */
    public static function scopedApiCostJoins(string $clicksTable, string $clAlias = 'cl'): array
    {
        $fb = self::facebookCostJoins($clicksTable, $clAlias)['joins'];
        $ga = self::googleCostJoins($clicksTable, $clAlias)['joins'];

        return ['joins' => $fb . $ga, 'date_binds' => self::SCOPED_JOIN_DATE_BINDS];
    }

    /**
     * Prefixed date binds for facebookCostJoins (8 placeholders).
     *
     * @param list<mixed> $params
     * @return array{0: string, 1: list<mixed>}
     */
    public static function mergeJoinDateBinds(string $utcFrom, string $utcTo, string $types, array $params): array
    {
        $prefix = str_repeat('s', self::FB_JOIN_DATE_BINDS);
        $dates = [];
        for ($i = 0; $i < self::FB_JOIN_DATE_BINDS / 2; $i++) {
            $dates[] = $utcFrom;
            $dates[] = $utcTo;
        }

        return [$prefix . $types, array_merge($dates, $params)];
    }

    /**
     * Prefixed date binds for FB+Google scoped joins.
     *
     * @param list<mixed> $params
     * @return array{0: string, 1: list<mixed>}
     */
    public static function mergeScopedApiJoinDateBinds(string $utcFrom, string $utcTo, string $types, array $params): array
    {
        $prefix = str_repeat('s', self::SCOPED_JOIN_DATE_BINDS);
        $dates = [];
        for ($i = 0; $i < self::SCOPED_JOIN_DATE_BINDS / 2; $i++) {
            $dates[] = $utcFrom;
            $dates[] = $utcTo;
        }

        return [$prefix . $types, array_merge($dates, $params)];
    }

    /** Most ad, adset or Google campaign ids inlined into one scoped query. */
    private const MAX_INLINE_IDS = 2000;

    /** @var array<string, array{joins: string, fb: string, ga: string, binds: list<string>}> */
    private static array $campaignMemo = [];

    /**
     * Same per-click allocation as scopedApiCostJoins(), for an outer query that
     * reads one campaign (alias cl) inside [$utcFrom, $utcTo].
     *
     * Networks with no spend that can reach this campaign are left out, and the
     * click-count denominators only cover the ids this campaign used. Those
     * denominators still count matching clicks from every campaign.
     *
     * The empty UNION ALL rows keep MariaDB from re-running each grouped
     * subquery per outer row (split materialization), which times out.
     *
     * @return array{joins: string, fb: string, ga: string, binds: list<string>}
     */
    public static function campaignScopedCost(mysqli $db, string $clicksTable, int $campaignId, string $utcFrom, string $utcTo): array
    {
        $legacy = static fn (): array => [
            'joins' => self::scopedApiCostJoins($clicksTable)['joins'],
            'fb' => self::perClickFacebookCostCase($clicksTable),
            'ga' => self::perClickGoogleCostCase($clicksTable),
            'binds' => self::mergeScopedApiJoinDateBinds($utcFrom, $utcTo, '', [])[1],
        ];
        $tsPattern = '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/';
        if (!preg_match($tsPattern, $utcFrom) || !preg_match($tsPattern, $utcTo)
            || !in_array($clicksTable, ['clicks', 'clicks_unified'], true)
        ) {
            return $legacy();
        }
        $memoKey = implode('|', [$clicksTable, $campaignId, $utcFrom, $utcTo]);
        if (isset(self::$campaignMemo[$memoKey])) {
            return self::$campaignMemo[$memoKey];
        }

        try {
            $fb = self::campaignFacebookCost($db, $clicksTable, $campaignId, $utcFrom, $utcTo);
            $ga = self::campaignGoogleCost($db, $clicksTable, $campaignId, $utcFrom, $utcTo);
        } catch (\mysqli_sql_exception $e) {
            // A timeout or cancel must surface; the general joins are slower still.
            if (in_array((int) $e->getCode(), [1317, 1969, 3024], true)) {
                throw $e;
            }
            error_log('CampaignStatsCostSql::campaignScopedCost: ' . $e->getMessage());
            $fb = $ga = null;
        }
        if ($fb === null || $ga === null) {
            return $legacy();
        }

        return self::$campaignMemo[$memoKey] = [
            'joins' => $fb[0] . $ga[0],
            'fb' => $fb[1],
            'ga' => $ga[1],
            'binds' => [],
        ];
    }

    public static function clearMemo(): void
    {
        self::$campaignMemo = [];
    }

    /**
     * @return array{0: string, 1: string}|null joins and per-click expression; null = use the general joins
     */
    private static function campaignFacebookCost(mysqli $db, string $table, int $campaignId, string $from, string $to): ?array
    {
        $none = ['', '0'];
        $hasAdTable = SchemaProbe::tableExists($db, 'ad_hourly_costs');
        $hasAdsetTable = SchemaProbe::tableExists($db, 'adset_hourly_costs');
        if (!$hasAdTable && !$hasAdsetTable) {
            return $none;
        }
        if (!$hasAdTable || !$hasAdsetTable) {
            return null;
        }

        $rows = self::fetchRows($db, "
            SELECT fmaa.facebook_marketing_integration_id AS integration_id
            FROM campaigns camp
            LEFT JOIN facebook_marketing_ad_accounts fmaa ON camp.facebook_marketing_ad_account_id = fmaa.id
            WHERE camp.id = {$campaignId}
        ");
        if ($rows === null) {
            return null;
        }
        $integration = isset($rows[0]['integration_id']) ? (int) $rows[0]['integration_id'] : null;
        $account = static fn (string $alias): string => $integration !== null ? " AND {$alias}.ad_account_id = {$integration}" : '';
        $days = static fn (string $a): string => "{$a}.date >= '" . substr($from, 0, 10) . "' AND {$a}.date <= '" . substr($to, 0, 10) . "'";
        $range = "ts >= '{$from}' AND ts <= '{$to}'";

        $ids = [];
        foreach (['ad_id' => 'ad_hourly_costs', 'adset_id' => 'adset_hourly_costs'] as $col => $costTable) {
            $ids[$col] = [];
            $any = self::fetchRows($db, "SELECT 1 AS x FROM {$costTable} c WHERE " . $days('c') . $account('c') . ' LIMIT 1');
            if ($any === null) {
                return null;
            }
            if ($any === []) {
                continue;
            }
            $force = $table === 'clicks' ? ClicksIndexHints::forceIndex($db, "idx_clicks_campaign_ts_{$col}") : '';
            $limit = self::MAX_INLINE_IDS + 1;
            $used = self::fetchRows($db, "
                SELECT DISTINCT {$col} AS id FROM {$table}{$force}
                WHERE campaign_id = {$campaignId} AND {$range} AND {$col} IS NOT NULL
                LIMIT {$limit}
            ");
            $list = $used === null ? null : self::idList($used);
            if ($list === null) {
                return null;
            }
            if ($list === '') {
                continue;
            }
            $costed = self::fetchRows($db, "
                SELECT DISTINCT c.{$col} AS id FROM {$costTable} c
                WHERE c.{$col} IN ({$list}) AND " . $days('c') . $account('c')
            );
            $list = $costed === null ? null : self::idList($costed);
            if ($list === null) {
                return null;
            }
            $ids[$col] = $list;
        }

        $adList = $ids['ad_id'] ?: '';
        $adsetList = $ids['adset_id'] ?: '';
        if ($adList === '' && $adsetList === '') {
            return $none;
        }

        // Spend and click count are joined once per (id, date, hour), so each
        // click needs at most two lookups. Duplicate cost rows (no linked
        // account) stay separate, as in the general joins.
        $slots = static fn (string $col, string $costTable, string $list, string $spend, string $extra = ''): string => "
                SELECT c.{$col} AS {$col}, c.date AS click_date, c.hour AS click_hour,
                       {$spend} AS spend, GREATEST(n.click_count, 1) AS click_count
                FROM (
                    SELECT {$col}, DATE(ts) AS click_date, HOUR(ts) AS click_hour, COUNT(*) AS click_count
                    FROM {$table}
                    WHERE {$col} IN ({$list}) AND {$range}
                    GROUP BY {$col}, DATE(ts), HOUR(ts)
                    UNION ALL SELECT NULL, NULL, NULL, 0
                ) n
                STRAIGHT_JOIN {$costTable} c
                    ON c.{$col} = n.{$col} AND c.date = n.click_date AND c.hour = n.click_hour
                    AND c.delta_spend IS NOT NULL" . $account('c') . "{$extra}
                UNION ALL SELECT NULL, NULL, NULL, NULL, 1";
        $join = static fn (string $col, string $alias, string $body): string => "
            LEFT JOIN ({$body}
            ) AS {$alias} ON
                {$alias}.{$col} = cl.{$col}
                AND {$alias}.click_date = DATE(cl.ts)
                AND {$alias}.click_hour = HOUR(cl.ts)";

        $joins = '';
        $cases = '';
        if ($adList !== '') {
            $joins .= $join('ad_id', 'fb_ad', $slots('ad_id', 'ad_hourly_costs', $adList, 'c.delta_spend'));
            $cases .= "
            WHEN fb_ad.spend IS NOT NULL THEN fb_ad.spend / fb_ad.click_count";
        }
        if ($adsetList !== '') {
            $anyAdSpend = self::fetchRows($db, 'SELECT 1 AS x FROM ad_hourly_costs c WHERE ' . $days('c') . ' LIMIT 1');
            if ($anyAdSpend === null) {
                return null;
            }
            $spend = 'c.delta_spend';
            $extra = '';
            if ($anyAdSpend !== []) {
                // Adset-hours already paid for at ad level by any campaign's clicks.
                // Clicks are grouped first so the cost lookup runs once per group.
                $spend = 'CASE WHEN cov.adset_id IS NULL THEN c.delta_spend ELSE NULL END';
                $extra = "
                LEFT JOIN (
                    SELECT DISTINCT g.adset_id, g.click_date, g.click_hour
                    FROM (
                        SELECT adset_id, ad_id, campaign_id, DATE(ts) AS click_date, HOUR(ts) AS click_hour
                        FROM {$table}
                        WHERE adset_id IN ({$adsetList}) AND {$range} AND ad_id IS NOT NULL
                        GROUP BY adset_id, ad_id, campaign_id, DATE(ts), HOUR(ts)
                        UNION ALL SELECT NULL, NULL, NULL, NULL, NULL
                    ) g
                    STRAIGHT_JOIN ad_hourly_costs a_check
                        ON a_check.ad_id = g.ad_id AND a_check.date = g.click_date AND a_check.hour = g.click_hour
                    STRAIGHT_JOIN campaigns camp_check ON g.campaign_id = camp_check.id
                    LEFT JOIN facebook_marketing_ad_accounts fmaa_check
                        ON camp_check.facebook_marketing_ad_account_id = fmaa_check.id
                    WHERE fmaa_check.facebook_marketing_integration_id IS NULL
                       OR a_check.ad_account_id = fmaa_check.facebook_marketing_integration_id
                    UNION ALL SELECT NULL, NULL, NULL
                ) cov ON cov.adset_id = c.adset_id AND cov.click_date = c.date AND cov.click_hour = c.hour";
            }
            $joins .= $join('adset_id', 'fb_adset', $slots('adset_id', 'adset_hourly_costs', $adsetList, $spend, $extra));
            if ($adList !== '') {
                $joins .= "
                AND fb_ad.spend IS NULL";
            }
            $cases .= "
            WHEN fb_adset.spend IS NOT NULL THEN fb_adset.spend / fb_adset.click_count";
        }

        return [$joins . "\n", "CASE{$cases}
            ELSE 0
        END"];
    }

    /**
     * @return array{0: string, 1: string}|null
     */
    private static function campaignGoogleCost(mysqli $db, string $table, int $campaignId, string $from, string $to): ?array
    {
        $none = ['', '0'];
        if (!SchemaProbe::tableExists($db, 'google_campaign_hourly_costs')) {
            return $none;
        }
        $days = "g.date >= '" . substr($from, 0, 10) . "' AND g.date <= '" . substr($to, 0, 10) . "'";
        if (self::fetchRows($db, "SELECT 1 AS x FROM google_campaign_hourly_costs g WHERE {$days} LIMIT 1") === []) {
            return $none;
        }
        $rows = self::fetchRows($db, "SELECT google_ads_integration_id AS integration_id FROM campaigns WHERE id = {$campaignId}");
        if ($rows === null) {
            return null;
        }
        $integration = isset($rows[0]['integration_id']) ? (int) $rows[0]['integration_id'] : null;
        $account = static fn (string $alias): string => $integration !== null ? " AND {$alias}.integration_id = {$integration}" : '';
        $limit = self::MAX_INLINE_IDS + 1;
        $costed = self::fetchRows($db, "
            SELECT DISTINCT g.campaign_id AS id FROM google_campaign_hourly_costs g
            WHERE {$days}" . $account('g') . " LIMIT {$limit}"
        );
        $list = $costed === null ? null : self::idList($costed, true);
        if ($list === null) {
            return null;
        }
        if ($list === '') {
            return $none;
        }

        // MariaDB can drop every match when a condition on the JSON extract is
        // pushed into the clicks_unified view, so the extract is only filtered
        // outside a materialized subquery.
        $prefilter = static function (string $alias) use (&$costed): string {
            if (count($costed) > 20) {
                return '';
            }
            $likes = array_map(static fn (array $r): string => "{$alias}.extra_json LIKE '%{$r['id']}%'", $costed);

            return ' AND (' . implode(' OR ', $likes) . ')';
        };

        $extractC1 = GoogleAdsTokenHelper::campaignIdExtractSql('c1.extra_json');
        $own = self::fetchRows($db, "
            SELECT o.id FROM (
                SELECT DISTINCT {$extractC1} AS id
                FROM {$table} c1
                WHERE c1.campaign_id = {$campaignId} AND c1.ts >= '{$from}' AND c1.ts <= '{$to}'" . $prefilter('c1') . "
                UNION ALL SELECT NULL
            ) o
            WHERE o.id IN ({$list})
        ");
        if ($own === null) {
            return null;
        }
        if ($own === []) {
            return $none;
        }
        // Keep the canonical ids from the cost table that this campaign used.
        $ownIds = array_flip(array_map(static fn (array $r): string => rtrim((string) $r['id']), $own));
        $costed = array_values(array_filter($costed, static fn (array $r): bool => isset($ownIds[(string) $r['id']])));
        if ($costed === []) {
            return null;
        }
        $list = (string) self::idList($costed, true);

        $extract = GoogleAdsTokenHelper::campaignIdExtractSql('cl.extra_json');
        $extractC2 = GoogleAdsTokenHelper::campaignIdExtractSql('c2.extra_json');
        $joins = "
            LEFT JOIN (
                SELECT g.ga_campaign_id, g.click_date, g.click_hour, g.click_count
                FROM (
                    SELECT
                        {$extractC2} AS ga_campaign_id,
                        DATE(c2.ts) AS click_date,
                        HOUR(c2.ts) AS click_hour,
                        COUNT(*) AS click_count
                    FROM {$table} c2
                    WHERE c2.ts >= '{$from}' AND c2.ts <= '{$to}'" . $prefilter('c2') . "
                    GROUP BY {$extractC2}, DATE(c2.ts), HOUR(c2.ts)
                    UNION ALL SELECT NULL, NULL, NULL, 0
                ) g
                WHERE g.ga_campaign_id IN ({$list})
                UNION ALL SELECT NULL, NULL, NULL, 0
            ) AS ga_counts ON
                ga_counts.ga_campaign_id = {$extract}
                AND ga_counts.click_date = DATE(cl.ts)
                AND ga_counts.click_hour = HOUR(cl.ts)
            LEFT JOIN google_campaign_hourly_costs ga_cost ON
                CAST(ga_cost.campaign_id AS CHAR) = ga_counts.ga_campaign_id
                AND ga_cost.date = ga_counts.click_date
                AND ga_cost.hour = ga_counts.click_hour" . $account('ga_cost') . "\n";

        return [$joins, self::perClickGoogleCostCase($table, 'ga_counts')];
    }

    /**
     * @param list<array<string, mixed>> $rows
     */
    private static function idList(array $rows, bool $quoted = false): ?string
    {
        if (count($rows) > self::MAX_INLINE_IDS) {
            return null;
        }
        $ids = [];
        foreach ($rows as $row) {
            $id = (string) ($row['id'] ?? '');
            if (!ctype_digit($id)) {
                return null;
            }
            $ids[] = $quoted ? "'{$id}'" : $id;
        }

        return implode(',', $ids);
    }

    /**
     * @return list<array<string, mixed>>|null
     */
    private static function fetchRows(mysqli $db, string $sql): ?array
    {
        $res = $db->query($sql);
        if (!$res instanceof \mysqli_result) {
            return null;
        }
        $rows = $res->fetch_all(MYSQLI_ASSOC);
        $res->free();

        return $rows;
    }

    public static function totalCostSelectExpr(string $clicksTable, string $clAlias = 'cl'): string
    {
        $fbCase = self::perClickFacebookCostCase($clicksTable);
        $gaCase = self::perClickGoogleCostCase($clicksTable);

        return 'COALESCE(SUM(' . $clAlias . '.cost), 0) + COALESCE(SUM(' . $fbCase . '), 0) + COALESCE(SUM(' . $gaCase . '), 0)';
    }
}
