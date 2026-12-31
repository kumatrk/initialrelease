<?php

declare(strict_types=1);

namespace SimpleKuma\Stats;

use SimpleKuma\Tracking\ConversionOptInClassifier;
use SimpleKuma\Tracking\ConversionStatsClassifier;

/**
 * Shared SQL fragments for API stats (aligned with campaign-stats.php semantics).
 */
class CampaignStatsExpressions
{
    /** @var list<string> */
    public const FIXED_GROUP_BY = ['date', 'hour', 'week', 'day_of_week', 'country', 'browser', 'os', 'isp', 'landing', 'offer'];

    /** @var array<string, string> built-in click columns for group_by */
    public const BUILTIN_COLUMN_MAP = [
        'country' => 'cl.country',
        'region' => 'cl.region',
        'city' => 'cl.city',
        'device' => 'cl.device',
        'device_brand' => 'cl.device_brand',
        'device_model' => 'cl.device_model',
        'os' => 'cl.os',
        'os_version' => 'cl.os_version',
        'browser' => 'cl.browser',
        'browser_version' => 'cl.browser_version',
        'isp' => 'cl.isp',
        'connection_type' => 'cl.connection_type',
        'language' => 'cl.language',
        'ip' => 'cl.ip',
        'offer_id' => 'cl.offer_id',
        'landing_page_id' => 'cl.landing_page_id',
    ];

    /**
     * Sargable equality for a built-in click column so date-range filters can
     * stay on idx_clicks_campaign_ts_{dim}. GROUP BY still uses
     * COALESCE(NULLIF(TRIM(col), ''), 'N/A'); ingest stores trimmed values.
     *
     * @return array{0: string, 1: string, 2: list<mixed>}|null
     */
    public static function builtinColumnFilterSql(string $dim, string $value, string $alias = 'cl'): ?array
    {
        $dim = self::unwrapDimensionKey($dim);
        if (!isset(self::BUILTIN_COLUMN_MAP[$dim])) {
            return null;
        }
        $col = self::BUILTIN_COLUMN_MAP[$dim];
        if (str_starts_with($col, 'cl.')) {
            $col = $alias . '.' . substr($col, 3);
        }
        $value = trim($value);
        if ($value === '' || strcasecmp($value, 'N/A') === 0) {
            return [" AND ({$col} IS NULL OR {$col} = '')", '', []];
        }

        return [" AND {$col} = ?", 's', [$value]];
    }

    /**
     * Prefix for traffic-source token dims whose param collides with a tracker/core key
     * (e.g. RollerAds "TS Device" uses param `device` → dimension key `ts:device`).
     */
    public const TS_TOKEN_PREFIX = 'ts:';

    /** Prefix for campaign custom tokens that collide with reserved keys. */
    public const CUSTOM_TOKEN_PREFIX = 'token:';

    /**
     * Storage / JSON param name for a dimension key (strips ts:/token: namespace).
     */
    public static function unwrapDimensionKey(string $groupBy): string
    {
        if (str_starts_with($groupBy, self::TS_TOKEN_PREFIX)) {
            return substr($groupBy, strlen(self::TS_TOKEN_PREFIX));
        }
        if (str_starts_with($groupBy, self::CUSTOM_TOKEN_PREFIX)) {
            return substr($groupBy, strlen(self::CUSTOM_TOKEN_PREFIX));
        }

        return $groupBy;
    }

    public static function isNamespacedTokenKey(string $groupBy): bool
    {
        return str_starts_with($groupBy, self::TS_TOKEN_PREFIX)
            || str_starts_with($groupBy, self::CUSTOM_TOKEN_PREFIX);
    }

    public const FACEBOOK_TRAFFIC_SOURCE_ID = 4;

    public static function facebookTrafficCondition(string $tsAlias = 'ts'): string
    {
        return "{$tsAlias}.id = " . self::FACEBOOK_TRAFFIC_SOURCE_ID;
    }


    public const FACEBOOK_CRAWLER_UA_FRAGMENT = 'facebookexternalhit/1.1';
    public const META_EXTERNAL_ADS_UA_FRAGMENT = 'meta-externalads/1.1';

    /**
     * Valid Facebook ad_id/adset_id using generated columns (indexed; no JSON_EXTRACT).
     */
    public static function validFacebookIdsCondition(string $clAlias = 'cl'): string
    {
        return "{$clAlias}.ad_id IS NOT NULL
            AND {$clAlias}.ad_id != ''
            AND {$clAlias}.ad_id != 'null'
            AND {$clAlias}.ad_id NOT LIKE '{{%'
            AND {$clAlias}.ad_id NOT LIKE '{ts:%'
            AND {$clAlias}.adset_id IS NOT NULL
            AND {$clAlias}.adset_id != ''
            AND {$clAlias}.adset_id != 'null'
            AND {$clAlias}.adset_id NOT LIKE '{{%'
            AND {$clAlias}.adset_id NOT LIKE '{ts:%'";
    }

    /**
     * Cheap WHERE fragment so list/dashboard raw paths can keep COUNT(*) while omitting
     * Meta approval/crawler clicks (aligned with validClickCase / visitor log).
     * Uses clicks.traffic_source_id — no traffic_sources join required.
     */
    public static function excludeInvalidClickWhere(string $clAlias = 'cl'): string
    {
        $validIds = self::validFacebookIdsCondition($clAlias);
        $fbId = self::FACEBOOK_TRAFFIC_SOURCE_ID;
        $facebookUa = self::FACEBOOK_CRAWLER_UA_FRAGMENT;
        $metaAdsUa = self::META_EXTERNAL_ADS_UA_FRAGMENT;

        return "{$clAlias}.ua NOT LIKE '%{$facebookUa}%'
            AND {$clAlias}.ua NOT LIKE '%{$metaAdsUa}%'
            AND NOT (
                {$clAlias}.traffic_source_id = {$fbId}
                AND NOT ({$validIds})
            )";
    }

    /**
     * Whether a token value is missing or a traffic-source placeholder (approval/test clicks).
     */
    public static function isInvalidFacebookTokenValue(?string $value): bool
    {
        $value = trim((string) $value);
        if ($value === '' || strcasecmp($value, 'null') === 0) {
            return true;
        }
        if (str_starts_with($value, '{{') || str_starts_with($value, '{ts:')) {
            return true;
        }

        return false;
    }

    public static function isFacebookCrawlerUa(?string $ua): bool
    {
        if ($ua === null || $ua === '') {
            return false;
        }

        return stripos($ua, self::FACEBOOK_CRAWLER_UA_FRAGMENT) !== false
            || stripos($ua, self::META_EXTERNAL_ADS_UA_FRAGMENT) !== false;
    }

    /**
     * PHP write-path mirror of excludeInvalidClickWhere / validClickCase.
     *
     * Also honors write-time bot classification in extra_json.bot (set by BotDetector)
     * so DailySummaryUpdater skips aggregates without re-running UA detection.
     *
     * @param array<string, mixed>|null $extraData
     */
    public static function shouldExcludeClickFromStats(
        ?int $trafficSourceId,
        ?array $extraData,
        ?string $ua = null
    ): bool {
        if (self::isFacebookCrawlerUa($ua)) {
            return true;
        }

        // Write-time bot flag (known bots / optional suspected) — no re-detection
        if (is_array($extraData) && isset($extraData['bot']) && is_array($extraData['bot'])) {
            if (!empty($extraData['bot']['exclude_from_stats'])) {
                return true;
            }
        }

        if ($trafficSourceId !== self::FACEBOOK_TRAFFIC_SOURCE_ID) {
            return false;
        }
        $tokens = is_array($extraData) ? ($extraData['traffic_source_tokens'] ?? []) : [];
        if (!is_array($tokens)) {
            $tokens = [];
        }
        $adId = isset($tokens['ad_id']) ? (string) $tokens['ad_id'] : '';
        $adsetId = isset($tokens['adset_id']) ? (string) $tokens['adset_id'] : '';

        return self::isInvalidFacebookTokenValue($adId) || self::isInvalidFacebookTokenValue($adsetId);
    }

    /**
     * Click id expression for a valid visitor (excludes FB bots and invalid FB clicks).
     */
    public static function validClickCase(
        string $clAlias = 'cl',
        string $tsAlias = 'ts',
        bool $usePersistedFlag = false
    ): string
    {
        if ($usePersistedFlag) {
            return "CASE WHEN {$clAlias}.exclude_from_stats = 0 THEN {$clAlias}.id ELSE NULL END";
        }

        $fb = self::facebookTrafficCondition($tsAlias);
        $validIds = self::validFacebookIdsCondition($clAlias);
        $facebookUa = self::FACEBOOK_CRAWLER_UA_FRAGMENT;
        $metaAdsUa = self::META_EXTERNAL_ADS_UA_FRAGMENT;

        return "CASE
            WHEN {$clAlias}.ua LIKE '%{$facebookUa}%' THEN NULL
            WHEN {$clAlias}.ua LIKE '%{$metaAdsUa}%' THEN NULL
            WHEN {$fb} THEN
                CASE
                    WHEN {$validIds}
                    THEN {$clAlias}.id
                    ELSE NULL
                END
            ELSE {$clAlias}.id
        END";
    }

    /**
     * Expression to count bot clicks in raw SQL queries.
     */
    public static function botClicksCountExpr(
        string $clAlias = 'cl',
        string $tsAlias = 'ts',
        bool $usePersistedFlag = false
    ): string {
        $facebookUa = self::FACEBOOK_CRAWLER_UA_FRAGMENT;
        $metaAdsUa = self::META_EXTERNAL_ADS_UA_FRAGMENT;

        // The persisted flag decides: included clicks (soft-classified or promoted
        // by a conversion) stay Visitors and are never counted twice.
        if ($usePersistedFlag) {
            return "COUNT(DISTINCT CASE
                WHEN {$clAlias}.exclude_from_stats = 1
                THEN {$clAlias}.id
                ELSE NULL
            END)";
        }

        return "COUNT(DISTINCT CASE
            WHEN {$clAlias}.ua LIKE '%{$facebookUa}%' OR {$clAlias}.ua LIKE '%{$metaAdsUa}%'
                 OR {$clAlias}.extra_json LIKE '%\"exclude_from_stats\":true%'
                 OR {$clAlias}.extra_json LIKE '%\"classification\":\"known_bot\"%'
            THEN {$clAlias}.id
            ELSE NULL
        END)";
    }

    public static function visitorCountExpr(
        string $clAlias = 'cl',
        string $tsAlias = 'ts',
        bool $usePersistedFlag = false
    ): string
    {
        return 'COUNT(DISTINCT ' . self::validClickCase($clAlias, $tsAlias, $usePersistedFlag) . ')';
    }

    public static function lpClicksCountExpr(
        string $clAlias = 'cl',
        string $tsAlias = 'ts',
        bool $usePersistedFlag = false
    ): string
    {
        $valid = self::validClickCase($clAlias, $tsAlias, $usePersistedFlag);

        // True LP CTR only (landing page present). DTO sets lp_click=1 with NULL landing_page_id
        // and is tracked separately as direct_clicks in daily summary — do not count it here.
        return "COUNT(DISTINCT CASE WHEN {$clAlias}.lp_click = 1 AND {$clAlias}.landing_page_id IS NOT NULL THEN {$valid} ELSE NULL END)";
    }

    /**
     * Direct-to-offer "clicks" (DTO / no landing page).
     */
    public static function directClicksCountExpr(
        string $clAlias = 'cl',
        string $tsAlias = 'ts',
        bool $usePersistedFlag = false
    ): string
    {
        $valid = self::validClickCase($clAlias, $tsAlias, $usePersistedFlag);

        return "COUNT(DISTINCT CASE WHEN {$clAlias}.lp_click = 1 AND {$clAlias}.landing_page_id IS NULL THEN {$valid} ELSE NULL END)";
    }

    /**
     * Action clicks = LP CTA + direct-to-offer (matches campaign list "Clicks" and KPI clicks).
     */
    public static function actionClicksCountExpr(
        string $clAlias = 'cl',
        string $tsAlias = 'ts',
        bool $usePersistedFlag = false
    ): string
    {
        $valid = self::validClickCase($clAlias, $tsAlias, $usePersistedFlag);

        return "COUNT(DISTINCT CASE WHEN {$clAlias}.lp_click = 1 THEN {$valid} ELSE NULL END)";
    }

    public static function conversionsCountExpr(
        string $clAlias = 'cl',
        string $tsAlias = 'ts',
        bool $usePersistedFlag = false
    ): string
    {
        if ($usePersistedFlag) {
            return "COALESCE(SUM(CASE
                WHEN {$clAlias}.exclude_from_stats = 0 THEN COALESCE(conv.conversion_count, 0)
                ELSE 0
            END), 0)";
        }

        $fb = self::facebookTrafficCondition($tsAlias);
        $validIds = self::validFacebookIdsCondition($clAlias);

        // Requires conversionsAggJoin() — uses pre-aggregated conversion_count so SUM(cl.cost)
        // on the outer query is not inflated by multi-conversion clicks.
        return "COALESCE(SUM(CASE
            WHEN {$fb} THEN
                CASE
                    WHEN {$validIds} THEN COALESCE(conv.conversion_count, 0)
                    ELSE 0
                END
            ELSE COALESCE(conv.conversion_count, 0)
        END), 0)";
    }

    /**
     * Placeholders inside conversionsAggJoin() when $bindCampaignId is true (campaign_id, from, to).
     */
    public const CONVERSIONS_AGG_JOIN_BINDS = 3;

    /**
     * Placeholders inside conversionsAggJoin() when $bindCampaignId is false (from, to only).
     */
    public const CONVERSIONS_AGG_JOIN_DATE_ONLY_BINDS = 2;

    /**
     * 1:1 conversions join (one row per click) so click-level SUMs (cost/FB/GA) stay accurate.
     *
     * Scoped to the campaign click window via clicks-first join — never aggregate the entire
     * conversions table. Bind order (prefix before outer WHERE): campaign_id (i), utcFrom (s),
     * utcTo (s). Use mergeConversionsAggJoinBinds() at call sites.
     *
     * When $bindCampaignId is false (admin/parity scripts), only utcFrom/utcTo are bound (ss).
     */
    public static function conversionsAggJoin(
        string $clAlias = 'cl',
        string $clicksTable = 'clicks',
        bool $bindCampaignId = true,
        ?\mysqli $db = null
    ): string {
        $convCase = ConversionStatsClassifier::conversionCountCaseSql('cv.event_key', $db);
        $optCase = ConversionStatsClassifier::optinCountCaseSql('cv.event_key');
        $revCase = ConversionStatsClassifier::conversionRevenueCaseSql(
            'cv.event_key',
            \SimpleKuma\Tracking\ConversionRevenue::amountSql($db, 'cv'),
            $db
        );
        $table = ($clicksTable === 'clicks_archive') ? 'clicks_archive' : 'clicks';
        $campaignPred = $bindCampaignId ? 'clx.campaign_id = ? AND ' : '';

        return "LEFT JOIN (
            SELECT cv.click_id,
                   SUM({$convCase}) AS conversion_count,
                   SUM({$optCase}) AS optin_count,
                   SUM({$revCase}) AS revenue_sum
            FROM {$table} clx
            INNER JOIN conversions cv ON cv.click_id = clx.click_id
            WHERE {$campaignPred}clx.ts >= ? AND clx.ts <= ?
            GROUP BY cv.click_id
        ) conv ON conv.click_id = {$clAlias}.click_id";
    }

    /**
     * Prefix campaign+date binds for conversionsAggJoin() (before outer WHERE / after SELECT CASE).
     *
     * @param list<mixed> $params
     * @return array{0: string, 1: list<mixed>}
     */
    public static function mergeConversionsAggJoinBinds(
        int $campaignId,
        string $utcFrom,
        string $utcTo,
        string $types,
        array $params
    ): array {
        return ['iss' . $types, array_merge([$campaignId, $utcFrom, $utcTo], $params)];
    }

    /**
     * Prefix date-only binds for conversionsAggJoin(..., bindCampaignId: false).
     *
     * @param list<mixed> $params
     * @return array{0: string, 1: list<mixed>}
     */
    public static function mergeConversionsAggJoinDateOnlyBinds(
        string $utcFrom,
        string $utcTo,
        string $types,
        array $params
    ): array {
        return ['ss' . $types, array_merge([$utcFrom, $utcTo], $params)];
    }

    /**
     * 1:1 conversions join that keeps every conversions row (including opt-ins)
     * in conversion_count / revenue_sum. Used by the daily-summary cron so we
     * fix SUM(cl.cost) fan-out without changing how that rebuild counts events.
     */
    public static function conversionsCountJoinAllEvents(string $clAlias = 'cl', ?\mysqli $db = null): string
    {
        $amount = \SimpleKuma\Tracking\ConversionRevenue::amountSql($db, '');

        return "LEFT JOIN (
            SELECT click_id,
                   COUNT(*) AS conversion_count,
                   COALESCE(SUM({$amount}), 0) AS revenue_sum
            FROM conversions
            GROUP BY click_id
        ) conv ON conv.click_id = {$clAlias}.click_id";
    }

    public static function optinsCountExpr(
        string $clAlias = 'cl',
        string $tsAlias = 'ts',
        bool $usePersistedFlag = false
    ): string {
        if ($usePersistedFlag) {
            return "COALESCE(SUM(CASE
                WHEN {$clAlias}.exclude_from_stats = 0 THEN COALESCE(conv.optin_count, 0)
                ELSE 0
            END), 0)";
        }

        $fb = self::facebookTrafficCondition($tsAlias);
        $validIds = self::validFacebookIdsCondition($clAlias);

        return "COALESCE(SUM(CASE
            WHEN {$fb} THEN
                CASE
                    WHEN {$validIds} THEN COALESCE(conv.optin_count, 0)
                    ELSE 0
                END
            ELSE COALESCE(conv.optin_count, 0)
        END), 0)";
    }

    public static function revenueSumExpr(string $convAlias = 'conv'): string
    {
        return "COALESCE(SUM({$convAlias}.revenue_sum), 0)";
    }

    /**
     * ROI percent stored in clicks_daily_summary.roi DECIMAL(20,4).
     * NULL when cost is not positive or the percent does not fit, so one cheap
     * click cannot fail the statement under strict SQL mode.
     *
     * Each expression is inlined more than once. Do not pass placeholders.
     */
    public static function storedRoiPercentSql(string $revenueExpr, string $costExpr): string
    {
        $max = '9999999999999999.9999';

        return "CASE
            WHEN ({$costExpr}) > 0
             AND ABS((({$revenueExpr}) - ({$costExpr})) / ({$costExpr}) * 100) <= {$max}
            THEN (({$revenueExpr}) - ({$costExpr})) / ({$costExpr}) * 100
            ELSE NULL
        END";
    }

    /**
     * Invalid Facebook clicks count (approval/test clicks missing ad tokens).
     */
    public static function invalidClicksCountExpr(string $clAlias = 'cl', string $tsAlias = 'ts'): string
    {
        $fb = self::facebookTrafficCondition($tsAlias);
        $validIds = self::validFacebookIdsCondition($clAlias);

        return "COUNT(DISTINCT CASE
            WHEN {$fb} AND NOT ({$validIds}) THEN {$clAlias}.id
            ELSE NULL
        END)";
    }

    /**
     * MySQL CONVERT_TZ offset string (e.g. `-08:00`) for a user timezone.
     */
    public static function mysqlTimezoneOffset(string $userTimezone, ?string $referenceDate = null): string
    {
        try {
            $tz = new \DateTimeZone($userTimezone);
            $ref = $referenceDate ?? date('Y-m-d');
            $testDate = new \DateTime($ref . ' 12:00:00', $tz);
            $offset = $tz->getOffset($testDate);
            $hours = intdiv($offset, 3600);
            $minutes = intdiv($offset % 3600, 60);

            return sprintf('%+03d:%02d', $hours, abs($minutes));
        } catch (\Exception $e) {
            return '+00:00';
        }
    }

    /**
     * SQL expression for the group key (SELECT + GROUP BY).
     *
     * @return array{expr: string, label_expr: ?string}
     */
    public static function groupKeyParts(string $groupBy, ?string $timezoneOffset = null): array
    {
        if ($groupBy === 'date') {
            $offset = self::sanitizeTimezoneOffset($timezoneOffset ?? '+00:00');

            return [
                'expr' => "DATE(CONVERT_TZ(cl.ts, '+00:00', '{$offset}'))",
                'label_expr' => null,
            ];
        }

        if ($groupBy === 'hour') {
            $offset = self::sanitizeTimezoneOffset($timezoneOffset ?? '+00:00');
            // UTC/offset-zero: HOUR(ts) matches chart hourly and skips CONVERT_TZ.
            $expr = ($offset === '+00:00')
                ? 'HOUR(cl.ts)'
                : "HOUR(CONVERT_TZ(cl.ts, '+00:00', '{$offset}'))";

            return [
                'expr' => $expr,
                'label_expr' => null,
            ];
        }

        if ($groupBy === 'week') {
            $offset = self::sanitizeTimezoneOffset($timezoneOffset ?? '+00:00');
            $dayExpr = "DATE(CONVERT_TZ(cl.ts, '+00:00', '{$offset}'))";

            return [
                'expr' => "DATE_SUB({$dayExpr}, INTERVAL WEEKDAY({$dayExpr}) DAY)",
                'label_expr' => null,
            ];
        }

        if ($groupBy === 'day_of_week') {
            $offset = self::sanitizeTimezoneOffset($timezoneOffset ?? '+00:00');
            $dayExpr = "DATE(CONVERT_TZ(cl.ts, '+00:00', '{$offset}'))";

            return [
                // MySQL WEEKDAY: Monday=0 … Sunday=6
                'expr' => "WEEKDAY({$dayExpr})",
                'label_expr' => null,
            ];
        }

        if ($groupBy === 'landing') {
            return [
                'expr' => "COALESCE(NULLIF(CAST(cl.landing_page_id AS CHAR), ''), 'N/A')",
                'label_expr' => 'lp.name',
            ];
        }

        if ($groupBy === 'offer') {
            return [
                'expr' => "COALESCE(NULLIF(CAST(cl.offer_id AS CHAR), ''), 'N/A')",
                'label_expr' => 'o.name',
            ];
        }

        // Namespaced token dims must use JSON even when the bare param matches a click column
        // (e.g. ts:device → $.traffic_source_tokens.device, not cl.device).
        if (self::isNamespacedTokenKey($groupBy)) {
            $param = self::sanitizeJsonTokenParam(self::unwrapDimensionKey($groupBy));
            if ($param === '') {
                return [
                    'expr' => "'N/A'",
                    'label_expr' => null,
                ];
            }

            return [
                'expr' => self::jsonTokenExpr($param, str_starts_with($groupBy, self::CUSTOM_TOKEN_PREFIX)),
                'label_expr' => null,
            ];
        }

        if (isset(self::BUILTIN_COLUMN_MAP[$groupBy])) {
            $col = self::BUILTIN_COLUMN_MAP[$groupBy];

            return [
                'expr' => "COALESCE(NULLIF(TRIM({$col}), ''), 'N/A')",
                'label_expr' => null,
            ];
        }

        if ($groupBy === 'ad_id' || $groupBy === 'adset_id') {
            return [
                'expr' => "COALESCE(NULLIF(TRIM(CAST(cl.{$groupBy} AS CHAR)), ''), 'N/A')",
                'label_expr' => null,
            ];
        }

        if ($groupBy === 'ad_name') {
            return [
                'expr' => "COALESCE(NULLIF(TRIM(cl.ad_name_value), ''), 'N/A')",
                'label_expr' => null,
            ];
        }

        if ($groupBy === 'adset_name') {
            return [
                'expr' => "COALESCE(NULLIF(TRIM(cl.adset_name_value), ''), 'N/A')",
                'label_expr' => null,
            ];
        }

        $param = self::sanitizeJsonTokenParam($groupBy);
        if ($param === '') {
            return [
                'expr' => "'N/A'",
                'label_expr' => null,
            ];
        }

        return [
            'expr' => self::jsonTokenExpr($param),
            'label_expr' => null,
        ];
    }

    /**
     * Token value from either JSON bag, matching what DailySummaryUpdater stores
     * in the token aggregates. Custom tokens are saved as {name, value}.
     *
     * @param string $param already passed through sanitizeJsonTokenParam()
     */
    public static function jsonTokenExpr(string $param, bool $customFirst = false): string
    {
        $read = static fn (string $path): string => "NULLIF(TRIM(JSON_UNQUOTE(JSON_EXTRACT(cl.extra_json, '\$.{$path}'))), '')";
        // MySQL rejects unquoted path keys with hyphens or a leading digit.
        $key = preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $param) ? $param : "\"{$param}\"";
        $ts = $read("traffic_source_tokens.{$key}");
        $custom = "CASE WHEN cl.extra_json LIKE '%\"{$param}\"%' THEN COALESCE("
            . $read("custom_tokens.{$key}.value") . ', '
            . "CASE WHEN JSON_TYPE(JSON_EXTRACT(cl.extra_json, '\$.custom_tokens.{$key}')) NOT IN ('OBJECT', 'NULL') THEN "
            . $read("custom_tokens.{$key}") . ' END) END';

        return $customFirst
            ? "COALESCE({$custom}, {$ts}, 'N/A')"
            : "COALESCE({$ts}, {$custom}, 'N/A')";
    }

    /**
     * Allow only safe JSON path key characters (param names from traffic source config).
     */
    public static function sanitizeJsonTokenParam(string $param): string
    {
        $param = trim($param);
        if ($param === '' || !preg_match('/^[A-Za-z0-9_.-]+$/', $param)) {
            return '';
        }

        return $param;
    }

    public static function normalizeGroupValue(?string $value): string
    {
        if ($value === null || trim($value) === '') {
            return 'N/A';
        }

        return $value;
    }

    /**
     * @param array{clicks: int, lp_clicks?: int, conversions: int, cost: float, revenue: float} $raw
     * @return array<string, mixed>
     */
    public static function formatMetricsRow(string $group, ?string $groupLabel, array $raw): array
    {
        $clicks = (int)($raw['clicks'] ?? 0);
        $lpClicks = (int)($raw['lp_clicks'] ?? 0);
        $conversions = (int)($raw['conversions'] ?? 0);
        $optins = (int)($raw['optins'] ?? 0);
        $botClicks = (int)($raw['bot_clicks'] ?? 0);
        $cost = (float)($raw['cost'] ?? 0);
        $revenue = (float)($raw['revenue'] ?? 0);
        $profit = $revenue - $cost;
        $roi = $cost > 0 ? (($revenue - $cost) / $cost) * 100 : 0.0;
        $cr = $clicks > 0 ? ($conversions / $clicks) * 100 : 0.0;
        $ctr = $clicks > 0 ? ($lpClicks / $clicks) * 100 : 0.0;
        $totalTraffic = $clicks + $botClicks;
        $botPct = $totalTraffic > 0 ? ($botClicks / $totalTraffic) * 100 : 0.0;

        $row = [
            'group' => self::normalizeGroupValue($group),
            'clicks' => $clicks,
            'lp_clicks' => $lpClicks,
            'conversions' => $conversions,
            'optins' => $optins,
            'bot_clicks' => $botClicks,
            'bot_pct' => round($botPct, 2),
            'cost' => round($cost, 4),
            'revenue' => round($revenue, 4),
            'profit' => round($profit, 4),
            'roi' => round($roi, 2),
            'conversion_rate' => round($cr, 2),
            'ctr' => round($ctr, 2),
        ];

        if ($groupLabel !== null && $groupLabel !== '') {
            $row['group_label'] = $groupLabel;
        }

        return $row;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, mixed>
     */
    public static function sumMetricsRows(array $rows): array
    {
        $clicks = 0;
        $lpClicks = 0;
        $conversions = 0;
        $optins = 0;
        $botClicks = 0;
        $cost = 0.0;
        $revenue = 0.0;

        foreach ($rows as $row) {
            $clicks += (int)($row['clicks'] ?? 0);
            $lpClicks += (int)($row['lp_clicks'] ?? 0);
            $conversions += (int)($row['conversions'] ?? 0);
            $optins += (int)($row['optins'] ?? 0);
            $botClicks += (int)($row['bot_clicks'] ?? 0);
            $cost += (float)($row['cost'] ?? 0);
            $revenue += (float)($row['revenue'] ?? 0);
        }

        return self::formatMetricsRow('', null, [
            'clicks' => $clicks,
            'lp_clicks' => $lpClicks,
            'conversions' => $conversions,
            'optins' => $optins,
            'bot_clicks' => $botClicks,
            'cost' => $cost,
            'revenue' => $revenue,
        ]);
    }

    public static function isFixedGroupBy(string $groupBy): bool
    {
        return in_array($groupBy, self::FIXED_GROUP_BY, true);
    }

    public static function sortColumn(string $sort): string
    {
        $allowed = [
            'clicks' => 'clicks',
            'visitors' => 'clicks',
            'lp_clicks' => 'lp_clicks',
            'ctr' => 'ctr',
            'conversions' => 'conversions',
            'optins' => 'optins',
            'bot_clicks' => 'bot_clicks',
            'bots' => 'bot_clicks',
            'bot_pct' => 'bot_pct',
            'cost' => 'cost',
            'revenue' => 'revenue',
            'profit' => 'profit',
            'roi' => 'roi',
            'conversion_rate' => 'conversion_rate',
            'cr' => 'conversion_rate',
            'group' => 'group',
            'name' => 'group',
        ];

        return $allowed[$sort] ?? 'clicks';
    }

    /**
     * Compare two scalar breakdown keys chronologically when numeric (hour 0–23, DoW 0–6, ids).
     */
    public static function compareSortKeys(mixed $a, mixed $b): int
    {
        if (is_numeric($a) && is_numeric($b)) {
            return $a <=> $b;
        }

        return strcasecmp((string) $a, (string) $b);
    }

    /**
     * Chronological / stable Name-column compare for breakdown rows.
     * Prefers per-dimension dim_values keys so flat composites with hour (…\\x1f10 vs …\\x1f2)
     * do not sort as plain strings. Falls back to group / group_key.
     *
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    public static function compareBreakdownRowsByGroup(array $a, array $b): int
    {
        $aDims = $a['dim_values'] ?? null;
        $bDims = $b['dim_values'] ?? null;
        if (is_array($aDims) && is_array($bDims) && $aDims !== [] && count($aDims) === count($bDims)) {
            foreach ($aDims as $i => $dv) {
                $ak = $dv['key'] ?? '';
                $bk = $bDims[$i]['key'] ?? '';
                $cmp = self::compareSortKeys($ak, $bk);
                if ($cmp !== 0) {
                    return $cmp;
                }
            }

            return 0;
        }

        return self::compareSortKeys(
            $a['group'] ?? $a['group_key'] ?? '',
            $b['group'] ?? $b['group_key'] ?? ''
        );
    }

    private static function sanitizeTimezoneOffset(string $offset): string
    {
        if (preg_match('/^[+-]\d{2}:\d{2}$/', $offset) === 1) {
            return $offset;
        }

        return '+00:00';
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public static function fillDateRangeRows(array $rows, string $dateFrom, string $dateTo): array
    {
        $byDate = [];
        foreach ($rows as $row) {
            $key = (string)($row['group'] ?? $row['group_key'] ?? '');
            if ($key !== '') {
                $byDate[$key] = $row;
            }
        }

        $filled = [];
        try {
            $from = new \DateTimeImmutable($dateFrom);
            $to = new \DateTimeImmutable($dateTo);
        } catch (\Exception $e) {
            return $rows;
        }

        if ($to < $from) {
            return $rows;
        }

        for ($d = $from; $d <= $to; $d = $d->modify('+1 day')) {
            $key = $d->format('Y-m-d');
            if (isset($byDate[$key])) {
                $filled[] = $byDate[$key];
                continue;
            }

            $empty = self::formatMetricsRow($key, null, [
                'clicks' => 0,
                'lp_clicks' => 0,
                'conversions' => 0,
                'cost' => 0.0,
                'revenue' => 0.0,
            ]);
            $empty['group_key'] = $key;
            $empty['name'] = $key;
            $filled[] = $empty;
        }

        return $filled;
    }

    /**
     * Human label for hour 0–23 (matches chart hourly axis).
     */
    public static function formatHourLabel(int $hour): string
    {
        if ($hour < 0 || $hour > 23) {
            return (string) $hour;
        }
        if ($hour === 0) {
            return '12 AM';
        }
        if ($hour < 12) {
            return $hour . ' AM';
        }
        if ($hour === 12) {
            return '12 PM';
        }

        return ($hour - 12) . ' PM';
    }

    /**
     * Zero-fill hours 0–23 for breakdown Hour dimension.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public static function fillHourRangeRows(array $rows): array
    {
        $byHour = [];
        foreach ($rows as $row) {
            $key = (string)($row['group'] ?? $row['group_key'] ?? '');
            if ($key !== '' && ctype_digit($key)) {
                $byHour[(int)$key] = $row;
            }
        }

        $filled = [];
        for ($h = 0; $h < 24; $h++) {
            if (isset($byHour[$h])) {
                $row = $byHour[$h];
                $label = self::formatHourLabel($h);
                $row['group_label'] = $label;
                $row['name'] = $label;
                $row['group'] = (string)$h;
                $row['group_key'] = (string)$h;
                $filled[] = $row;
                continue;
            }

            $label = self::formatHourLabel($h);
            $empty = self::formatMetricsRow((string)$h, $label, [
                'clicks' => 0,
                'lp_clicks' => 0,
                'conversions' => 0,
                'cost' => 0.0,
                'revenue' => 0.0,
            ]);
            $empty['group_key'] = (string)$h;
            $empty['name'] = $label;
            $filled[] = $empty;
        }

        return $filled;
    }

    /**
     * Human label for WEEKDAY() 0–6 (Monday … Sunday).
     */
    public static function formatDayOfWeekLabel(int $weekday): string
    {
        return match ($weekday) {
            0 => 'Monday',
            1 => 'Tuesday',
            2 => 'Wednesday',
            3 => 'Thursday',
            4 => 'Friday',
            5 => 'Saturday',
            6 => 'Sunday',
            default => (string) $weekday,
        };
    }

    /**
     * Zero-fill Monday…Sunday for breakdown Day of week dimension.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    public static function fillDayOfWeekRows(array $rows): array
    {
        $byDow = [];
        foreach ($rows as $row) {
            $key = (string)($row['group'] ?? $row['group_key'] ?? '');
            if ($key !== '' && ctype_digit($key)) {
                $byDow[(int)$key] = $row;
            }
        }

        $filled = [];
        for ($d = 0; $d <= 6; $d++) {
            $label = self::formatDayOfWeekLabel($d);
            if (isset($byDow[$d])) {
                $row = $byDow[$d];
                $row['group_label'] = $label;
                $row['name'] = $label;
                $row['group'] = (string)$d;
                $row['group_key'] = (string)$d;
                $filled[] = $row;
                continue;
            }

            $empty = self::formatMetricsRow((string)$d, $label, [
                'clicks' => 0,
                'lp_clicks' => 0,
                'conversions' => 0,
                'cost' => 0.0,
                'revenue' => 0.0,
            ]);
            $empty['group_key'] = (string)$d;
            $empty['name'] = $label;
            $filled[] = $empty;
        }

        return $filled;
    }

    /**
     * Zero-fill daily chart series so every calendar day in the range has a label and data point.
     *
     * @param list<string> $labels
     * @param array<string, list<int|float>> $datasets
     * @return array{labels: list<string>, datasets: array<string, list<int|float>>}
     */
    public static function fillChartDailySeries(
        string $dateFrom,
        string $dateTo,
        array $labels,
        array $datasets
    ): array {
        $byDay = [];
        foreach ($labels as $i => $day) {
            $row = [];
            foreach ($datasets as $key => $series) {
                $row[$key] = $series[$i] ?? 0;
            }
            $byDay[(string)$day] = $row;
        }

        try {
            $from = new \DateTimeImmutable($dateFrom);
            $to = new \DateTimeImmutable($dateTo);
        } catch (\Exception $e) {
            return ['labels' => $labels, 'datasets' => $datasets];
        }

        if ($to < $from) {
            return ['labels' => $labels, 'datasets' => $datasets];
        }

        $filledLabels = [];
        $filledDatasets = [];
        foreach (array_keys($datasets) as $key) {
            $filledDatasets[$key] = [];
        }

        for ($d = $from; $d <= $to; $d = $d->modify('+1 day')) {
            $key = $d->format('Y-m-d');
            $filledLabels[] = $key;
            $row = $byDay[$key] ?? [];
            foreach (array_keys($datasets) as $metric) {
                $filledDatasets[$metric][] = $row[$metric] ?? 0;
            }
        }

        return ['labels' => $filledLabels, 'datasets' => $filledDatasets];
    }
}
