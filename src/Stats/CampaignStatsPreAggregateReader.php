<?php

declare(strict_types=1);

namespace SimpleKuma\Stats;

use mysqli;
use SimpleKuma\Database\SchemaProbe;

/**
 * Fast-path reads from clicks_daily_summary, clicks_stats_by_token_daily,
 * and clicks_stats_by_token_hourly (Phase 2b + token-hourly).
 */
final class CampaignStatsPreAggregateReader
{
    public function __construct(private mysqli $db)
    {
    }

    public function dailySummaryTableExists(): bool
    {
        return SchemaProbe::tableExists($this->db, 'clicks_daily_summary');
    }

    public function tokenDailyTableExists(): bool
    {
        return SchemaProbe::tableExists($this->db, 'clicks_stats_by_token_daily');
    }

    public function tokenHourlyTableExists(): bool
    {
        return SchemaProbe::tableExists($this->db, 'clicks_stats_by_token_hourly');
    }

    private function dailySummaryHasOptins(): bool
    {
        return $this->dailySummaryTableExists()
            && SchemaProbe::columnExists($this->db, 'clicks_daily_summary', 'optins');
    }

    private function dailySummaryHasBotClicks(): bool
    {
        return $this->dailySummaryTableExists()
            && SchemaProbe::columnExists($this->db, 'clicks_daily_summary', 'bot_clicks');
    }

    private function tokenDailyHasOptins(): bool
    {
        return $this->tokenDailyTableExists()
            && SchemaProbe::columnExists($this->db, 'clicks_stats_by_token_daily', 'optins');
    }

    private function tokenDailyHasBotClicks(): bool
    {
        return $this->tokenDailyTableExists()
            && SchemaProbe::columnExists($this->db, 'clicks_stats_by_token_daily', 'bot_clicks');
    }

    private function botClicksSumExpr(string $alias = 's'): string
    {
        return $this->dailySummaryHasBotClicks() ? "COALESCE(SUM({$alias}.bot_clicks), 0)" : "0";
    }

    private function optinsSumExpr(string $alias = 's'): string
    {
        return $this->dailySummaryHasOptins()
            ? "COALESCE(SUM({$alias}.optins), 0)"
            : '0';
    }

    /**
     * Pre-agg summary when token filter is off and no offer/landing/TS filter.
     * Those filters have columns on clicks_daily_summary, but unfiltered Meta/API
     * cost overlay is campaign-scoped — filtered money must use scoped/lean paths.
     */
    public function canUseSummary(CampaignStatsQueryFilters $filters): bool
    {
        if (!$this->dailySummaryTableExists() || $filters->requiresScopedCost()) {
            return false;
        }

        return !$filters->hasTokenFilter();
    }

    /**
     * Pre-agg breakdowns for date/week/offer/landing (daily summary), token dims (token daily),
     * and hour↔token nests (token hourly). Unfiltered Hour L0 stays on lean idx_campaign_ts in V2.
     *
     * @param list<array{dimension: string, value: string}> $parentPath
     */
    public function canUseBreakdown(
        string $groupBy,
        array $parentPath,
        CampaignStatsQueryFilters $filters
    ): bool {
        if ($filters->requiresScopedCost()) {
            return false;
        }

        $tokenHourlyNest = $this->isTokenHourlyNest($groupBy, $parentPath);
        if ($tokenHourlyNest) {
            return $this->tokenHourlyTableExists() && !$filters->hasTokenFilter();
        }

        foreach ($parentPath as $parent) {
            $dim = (string)($parent['dimension'] ?? '');
            if (!in_array($dim, ['offer', 'landing', 'traffic_source'], true)) {
                return false;
            }
        }

        if (in_array($groupBy, ['offer', 'landing'], true)) {
            return $this->dailySummaryTableExists();
        }
        if ($groupBy === 'campaign') {
            // Combine uses this as the Kuma campaign dim. A single campaign uses
            // the same key for a traffic-source "Campaign ID" token (param campaign).
            return $parentPath === []
                && ($this->dailySummaryTableExists() || $this->tokenDailyTableExists());
        }
        if ($groupBy === 'date' || $groupBy === 'week' || $groupBy === 'day_of_week') {
            // UTC summary_date / week / weekday — only safe with no parent and UTC-aligned callers.
            return $parentPath === [] && $this->dailySummaryTableExists();
        }
        if ($groupBy === 'hour') {
            // Unfiltered hour uses lean idx_campaign_ts; offer/landing×hour fall through to raw.
            return false;
        }
        // Built-in geo/device columns are not in daily summary — keep raw path
        if (isset(CampaignStatsExpressions::BUILTIN_COLUMN_MAP[$groupBy])) {
            return false;
        }
        if (in_array($groupBy, CampaignStatsExpressions::FIXED_GROUP_BY, true)) {
            return false;
        }
        // Token daily has no offer/landing columns — parents would be wrong.
        if ($parentPath !== []) {
            return false;
        }

        return $this->tokenDailyTableExists();
    }

    /**
     * @param list<array{dimension: string, value: string}> $parentPath
     */
    private function isTokenHourlyNest(string $groupBy, array $parentPath): bool
    {
        if (count($parentPath) !== 1) {
            return false;
        }
        $parentDim = (string)($parentPath[0]['dimension'] ?? '');

        if ($groupBy === 'hour' && $this->isTokenDimensionKey($parentDim)) {
            return true;
        }
        if ($parentDim === 'hour' && $this->isTokenDimensionKey($groupBy)) {
            return true;
        }

        return false;
    }

    private function isTokenDimensionKey(string $dim): bool
    {
        if ($dim === '' || in_array($dim, ['offer', 'landing', 'date', 'hour', 'week', 'day_of_week', 'traffic_source'], true)) {
            return false;
        }
        if (isset(CampaignStatsExpressions::BUILTIN_COLUMN_MAP[$dim])) {
            return false;
        }
        if (in_array($dim, CampaignStatsExpressions::FIXED_GROUP_BY, true)) {
            return false;
        }

        return true;
    }

    /**
     * @param int|list<int> $campaignId
     * @return array{visitors: int, lp_clicks: int, conversions: int, manual_cost: float, revenue: float}|null
     */
    public function querySummaryTotals(
        int|array $campaignId,
        string $dateFrom,
        string $dateTo,
        CampaignStatsQueryFilters $filters
    ): ?array {
        if (!$this->canUseSummary($filters)) {
            return null;
        }

        [$where, $types, $params] = $this->summaryWhere($campaignId, $dateFrom, $dateTo, $filters);

        $sql = "
            SELECT
                COALESCE(SUM(s.clicks), 0) AS visitors,
                COALESCE(SUM(s.lp_clicks), 0) AS lp_clicks,
                COALESCE(SUM(s.direct_clicks), 0) AS direct_clicks,
                COALESCE(SUM(s.conversions), 0) AS conversions,
                {$this->optinsSumExpr('s')} AS optins,
                {$this->botClicksSumExpr('s')} AS bot_clicks,
                COALESCE(SUM(s.cost), 0) AS manual_cost,
                COALESCE(SUM(s.revenue), 0) AS revenue
            FROM clicks_daily_summary s
            WHERE {$where}
        ";

        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            return null;
        }

        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc() ?: [];
        $stmt->close();

        return [
            'visitors' => (int)($row['visitors'] ?? 0),
            'lp_clicks' => (int)($row['lp_clicks'] ?? 0),
            'direct_clicks' => (int)($row['direct_clicks'] ?? 0),
            'conversions' => (int)($row['conversions'] ?? 0),
            'optins' => (int)($row['optins'] ?? 0),
            'bot_clicks' => (int)($row['bot_clicks'] ?? 0),
            'manual_cost' => (float)($row['manual_cost'] ?? 0),
            'revenue' => (float)($row['revenue'] ?? 0),
        ];
    }

    /**
     * @param int|list<int> $campaignId
     * @param list<array{dimension: string, value: string}> $parentPath
     * @return list<array<string, mixed>>|null
     */
    public function queryBreakdownRows(
        int|array $campaignId,
        string $groupBy,
        string $dateFrom,
        string $dateTo,
        array $parentPath,
        CampaignStatsQueryFilters $filters
    ): ?array {
        if (!$this->canUseBreakdown($groupBy, $parentPath, $filters)) {
            return null;
        }

        $ids = $this->normalizeCampaignIds($campaignId);
        if ($ids === []) {
            return [];
        }
        // Token paths stay single-campaign only.
        if (count($ids) > 1 && ($this->isTokenHourlyNest($groupBy, $parentPath) || !in_array($groupBy, ['date', 'week', 'day_of_week', 'offer', 'landing', 'campaign'], true))) {
            return null;
        }

        if ($this->isTokenHourlyNest($groupBy, $parentPath)) {
            return $this->queryTokenHourlyNestBreakdown(
                $ids[0],
                $groupBy,
                $dateFrom,
                $dateTo,
                $parentPath,
                $filters
            );
        }

        // Single-campaign "campaign" is the ad-network Campaign ID token, not Kuma campaign_id.
        if ($groupBy === 'campaign' && count($ids) === 1) {
            return $this->queryTokenDailyBreakdown($ids[0], $groupBy, $dateFrom, $dateTo, $filters);
        }

        if (in_array($groupBy, ['date', 'week', 'day_of_week', 'offer', 'landing', 'campaign'], true)) {
            return $this->queryDailySummaryBreakdown($campaignId, $groupBy, $dateFrom, $dateTo, $filters, $parentPath);
        }

        return $this->queryTokenDailyBreakdown($ids[0], $groupBy, $dateFrom, $dateTo, $filters);
    }

    /**
     * Stored bots per summary date for the table queryBreakdownRows() reads.
     * Covers the whole campaign (every value of the token), so callers can
     * compare it with all excluded clicks of that day.
     *
     * @param int|list<int> $campaignId
     * @param list<array{dimension: string, value: string}> $parentPath
     * @return array<string, int>|null
     */
    public function queryStoredBotsByDay(
        int|array $campaignId,
        string $groupBy,
        string $dateFrom,
        string $dateTo,
        array $parentPath = []
    ): ?array {
        $ids = $this->normalizeCampaignIds($campaignId);
        if ($ids === []) {
            return [];
        }
        $table = 'clicks_daily_summary';
        $tokenDim = null;
        if ($this->isTokenHourlyNest($groupBy, $parentPath)) {
            $table = 'clicks_stats_by_token_hourly';
            $tokenDim = $groupBy === 'hour' ? (string) $parentPath[0]['dimension'] : $groupBy;
        } elseif ($this->isTokenDimensionKey($groupBy) && !($groupBy === 'campaign' && count($ids) > 1)) {
            $table = 'clicks_stats_by_token_daily';
            $tokenDim = $groupBy;
        }
        if (!SchemaProbe::tableExists($this->db, $table) || !SchemaProbe::columnExists($this->db, $table, 'bot_clicks')) {
            return null;
        }
        $extra = $tokenDim !== null ? ' AND s.token_param = ?' : '';
        $extraTypes = $tokenDim !== null ? 's' : '';
        $extraParams = $tokenDim !== null ? [CampaignStatsExpressions::unwrapDimensionKey($tokenDim)] : [];

        [$where, $types, $params] = $this->summaryWhere($ids, $dateFrom, $dateTo, new CampaignStatsQueryFilters());
        $stmt = $this->db->prepare(
            "SELECT s.summary_date AS d, COALESCE(SUM(s.bot_clicks), 0) AS b
             FROM {$table} s WHERE {$where}{$extra} GROUP BY s.summary_date"
        );
        if ($stmt === false) {
            return null;
        }
        $stmt->bind_param($types . $extraTypes, ...array_merge($params, $extraParams));
        $stmt->execute();
        $res = $stmt->get_result();
        $out = [];
        while ($row = $res->fetch_assoc()) {
            $out[(string) $row['d']] = (int) $row['b'];
        }
        $stmt->close();

        return $out;
    }

    /**
     * @param int|list<int> $campaignId
     * @return list<array{day: string, visitors: int, lp_clicks: int, conversions: int, manual_cost: float, revenue: float}>
     */
    public function queryChartDailyRows(
        int|array $campaignId,
        string $dateFrom,
        string $dateTo,
        CampaignStatsQueryFilters $filters
    ): ?array {
        if (!$this->canUseSummary($filters)) {
            return null;
        }

        [$where, $types, $params] = $this->summaryWhere($campaignId, $dateFrom, $dateTo, $filters);

        $sql = "
            SELECT
                s.summary_date AS day,
                COALESCE(SUM(s.clicks), 0) AS visitors,
                COALESCE(SUM(s.lp_clicks), 0) AS lp_clicks,
                COALESCE(SUM(s.direct_clicks), 0) AS direct_clicks,
                COALESCE(SUM(s.conversions), 0) AS conversions,
                {$this->optinsSumExpr('s')} AS optins,
                {$this->botClicksSumExpr('s')} AS bot_clicks,
                COALESCE(SUM(s.cost), 0) AS manual_cost,
                COALESCE(SUM(s.revenue), 0) AS revenue
            FROM clicks_daily_summary s
            WHERE {$where}
            GROUP BY s.summary_date
            ORDER BY s.summary_date ASC
        ";

        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            return null;
        }

        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $result = $stmt->get_result();

        $rows = [];
        while ($row = $result->fetch_assoc()) {
            $rows[] = [
                'day' => (string)($row['day'] ?? ''),
                'visitors' => (int)($row['visitors'] ?? 0),
                'lp_clicks' => (int)($row['lp_clicks'] ?? 0),
                'direct_clicks' => (int)($row['direct_clicks'] ?? 0),
                'conversions' => (int)($row['conversions'] ?? 0),
                'optins' => (int)($row['optins'] ?? 0),
                'bot_clicks' => (int)($row['bot_clicks'] ?? 0),
                'manual_cost' => (float)($row['manual_cost'] ?? 0),
                'revenue' => (float)($row['revenue'] ?? 0),
            ];
        }
        $stmt->close();

        return $rows;
    }

    /**
     * @param int|list<int> $campaignId
     * @return list<int>
     */
    private function normalizeCampaignIds(int|array $campaignId): array
    {
        if (is_int($campaignId)) {
            return $campaignId > 0 ? [$campaignId] : [];
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $campaignId), static fn (int $id): bool => $id > 0)));
        sort($ids);

        return $ids;
    }

    /**
     * @param int|list<int> $campaignId
     * @return array{0: string, 1: string, 2: list<mixed>}
     */
    private function summaryWhere(
        int|array $campaignId,
        string $dateFrom,
        string $dateTo,
        CampaignStatsQueryFilters $filters,
        array $parentPath = []
    ): array {
        $ids = $this->normalizeCampaignIds($campaignId);
        if ($ids === []) {
            return ['1 = 0', '', []];
        }
        if (count($ids) === 1) {
            $sql = 's.campaign_id = ? AND s.summary_date >= ? AND s.summary_date <= ?';
            $types = 'iss';
            $params = [$ids[0], $dateFrom, $dateTo];
        } else {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $sql = "s.campaign_id IN ({$placeholders}) AND s.summary_date >= ? AND s.summary_date <= ?";
            $types = str_repeat('i', count($ids)) . 'ss';
            $params = array_merge($ids, [$dateFrom, $dateTo]);
        }

        if ($filters->trafficSourceId !== null) {
            $sql .= ' AND s.traffic_source_id = ?';
            $types .= 'i';
            $params[] = $filters->trafficSourceId;
        }

        if ($filters->offerId !== null) {
            $sql .= ' AND s.offer_id = ?';
            $types .= 'i';
            $params[] = $filters->offerId;
        }

        if ($filters->landingPageId !== null) {
            $sql .= ' AND s.landing_page_id = ?';
            $types .= 'i';
            $params[] = $filters->landingPageId;
        }

        foreach ($parentPath as $parent) {
            $dim = (string)($parent['dimension'] ?? '');
            $value = (string)($parent['value'] ?? '');
            if ($dim === 'offer') {
                if ($value === 'N/A' || $value === '') {
                    $sql .= ' AND s.offer_id IS NULL';
                } else {
                    $sql .= ' AND s.offer_id = ?';
                    $types .= 'i';
                    $params[] = (int)$value;
                }
            } elseif ($dim === 'landing') {
                if ($value === 'N/A' || $value === '') {
                    $sql .= ' AND s.landing_page_id IS NULL';
                } else {
                    $sql .= ' AND s.landing_page_id = ?';
                    $types .= 'i';
                    $params[] = (int)$value;
                }
            } elseif ($dim === 'traffic_source') {
                if ($value === 'N/A' || $value === '') {
                    $sql .= ' AND s.traffic_source_id IS NULL';
                } else {
                    $sql .= ' AND s.traffic_source_id = ?';
                    $types .= 'i';
                    $params[] = (int)$value;
                }
            }
        }

        return [$sql, $types, $params];
    }

    /**
     * @param int|list<int> $campaignId
     * @param list<array{dimension: string, value: string}> $parentPath
     * @return list<array<string, mixed>>
     */
    private function queryDailySummaryBreakdown(
        int|array $campaignId,
        string $groupBy,
        string $dateFrom,
        string $dateTo,
        CampaignStatsQueryFilters $filters,
        array $parentPath = []
    ): array {
        [$where, $types, $params] = $this->summaryWhere($campaignId, $dateFrom, $dateTo, $filters, $parentPath);
        if ($types === '' && $params === []) {
            return [];
        }
        $optinsSel = $this->dailySummaryHasOptins() ? 'SUM(s.optins) AS optins,' : '0 AS optins,';
        $botClicksSel = $this->dailySummaryHasBotClicks() ? 'SUM(s.bot_clicks) AS bot_clicks,' : '0 AS bot_clicks,';

        if ($groupBy === 'campaign') {
            $sql = "
                SELECT COALESCE(CAST(s.campaign_id AS CHAR), 'N/A') AS group_key,
                       c.name AS group_label,
                       SUM(s.clicks) AS clicks,
                       SUM(s.lp_clicks) AS lp_clicks,
                       SUM(s.direct_clicks) AS direct_clicks,
                       SUM(s.conversions) AS conversions,
                       {$optinsSel}
                       {$botClicksSel}
                       SUM(s.cost) AS cost,
                       SUM(s.revenue) AS revenue
                FROM clicks_daily_summary s
                LEFT JOIN campaigns c ON c.id = s.campaign_id
                WHERE {$where}
                GROUP BY s.campaign_id, c.name
            ";
            $stmt = $this->db->prepare($sql);
            if ($stmt === false) {
                return [];
            }
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $result = $stmt->get_result();
            $rows = [];
            while ($row = $result->fetch_assoc()) {
                $key = (string) ($row['group_key'] ?? 'N/A');
                $formatted = CampaignStatsExpressions::formatMetricsRow(
                    $key,
                    $row['group_label'] ?? null,
                    $row
                );
                $formatted['group_key'] = $formatted['group'];
                $formatted['name'] = $formatted['group_label'] ?? $formatted['group'];
                $direct = (int) ($row['direct_clicks'] ?? 0);
                $formatted['direct_clicks'] = $direct;
                $formatted['action_clicks'] = (int) ($row['lp_clicks'] ?? 0) + $direct;
                $rows[] = $formatted;
            }
            $stmt->close();

            return $rows;
        }

        if ($groupBy === 'date') {
            $sql = "
                SELECT s.summary_date AS group_key,
                       NULL AS group_label,
                       SUM(s.clicks) AS clicks,
                       SUM(s.lp_clicks) AS lp_clicks,
                       SUM(s.direct_clicks) AS direct_clicks,
                       SUM(s.conversions) AS conversions,
                       {$optinsSel}
                       {$botClicksSel}
                       SUM(s.cost) AS cost,
                       SUM(s.revenue) AS revenue
                FROM clicks_daily_summary s
                WHERE {$where}
                GROUP BY s.summary_date
            ";
        } elseif ($groupBy === 'week') {
            $weekExpr = 'DATE_SUB(s.summary_date, INTERVAL WEEKDAY(s.summary_date) DAY)';
            $sql = "
                SELECT {$weekExpr} AS group_key,
                       NULL AS group_label,
                       SUM(s.clicks) AS clicks,
                       SUM(s.lp_clicks) AS lp_clicks,
                       SUM(s.direct_clicks) AS direct_clicks,
                       SUM(s.conversions) AS conversions,
                       {$optinsSel}
                       {$botClicksSel}
                       SUM(s.cost) AS cost,
                       SUM(s.revenue) AS revenue
                FROM clicks_daily_summary s
                WHERE {$where}
                GROUP BY {$weekExpr}
            ";
        } elseif ($groupBy === 'day_of_week') {
            $dowExpr = 'WEEKDAY(s.summary_date)';
            $sql = "
                SELECT CAST({$dowExpr} AS CHAR) AS group_key,
                       NULL AS group_label,
                       SUM(s.clicks) AS clicks,
                       SUM(s.lp_clicks) AS lp_clicks,
                       SUM(s.direct_clicks) AS direct_clicks,
                       SUM(s.conversions) AS conversions,
                       {$optinsSel}
                       {$botClicksSel}
                       SUM(s.cost) AS cost,
                       SUM(s.revenue) AS revenue
                FROM clicks_daily_summary s
                WHERE {$where}
                GROUP BY {$dowExpr}
            ";
        } elseif ($groupBy === 'offer') {
            $sql = "
                SELECT COALESCE(CAST(s.offer_id AS CHAR), 'N/A') AS group_key,
                       o.name AS group_label,
                       SUM(s.clicks) AS clicks,
                       SUM(s.lp_clicks) AS lp_clicks,
                       SUM(s.direct_clicks) AS direct_clicks,
                       SUM(s.conversions) AS conversions,
                       {$optinsSel}
                       {$botClicksSel}
                       SUM(s.cost) AS cost,
                       SUM(s.revenue) AS revenue
                FROM clicks_daily_summary s
                LEFT JOIN offers o ON o.id = s.offer_id
                WHERE {$where}
                GROUP BY s.offer_id, o.name
            ";
        } else {
            $sql = "
                SELECT COALESCE(CAST(s.landing_page_id AS CHAR), 'N/A') AS group_key,
                       lp.name AS group_label,
                       SUM(s.clicks) AS clicks,
                       SUM(s.lp_clicks) AS lp_clicks,
                       SUM(s.direct_clicks) AS direct_clicks,
                       SUM(s.conversions) AS conversions,
                       {$optinsSel}
                       {$botClicksSel}
                       SUM(s.cost) AS cost,
                       SUM(s.revenue) AS revenue
                FROM clicks_daily_summary s
                LEFT JOIN landing_pages lp ON lp.id = s.landing_page_id
                WHERE {$where}
                GROUP BY s.landing_page_id, lp.name
            ";
        }

        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            return [];
        }

        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $result = $stmt->get_result();

        $rows = [];
        while ($row = $result->fetch_assoc()) {
            $key = (string)($row['group_key'] ?? 'N/A');
            $label = $row['group_label'] ?? null;
            if ($groupBy === 'day_of_week' && ctype_digit($key)) {
                $label = CampaignStatsExpressions::formatDayOfWeekLabel((int)$key);
            }
            $formatted = CampaignStatsExpressions::formatMetricsRow(
                $key,
                $label,
                $row
            );
            $formatted['group_key'] = $formatted['group'];
            $formatted['name'] = $formatted['group_label'] ?? $formatted['group'];
            $direct = (int)($row['direct_clicks'] ?? 0);
            $formatted['direct_clicks'] = $direct;
            $formatted['action_clicks'] = (int)($row['lp_clicks'] ?? 0) + $direct;
            $rows[] = $formatted;
        }
        $stmt->close();

        return $rows;
    }

    /**
     * Flat multi-dim from clicks_daily_summary grain only (date/week/dow + offer + landing).
     * Token / geo / hour combos are not eligible — callers must use lean/raw or token-daily flat.
     *
     * @param list<string> $dimensions
     */
    public function canUseFlatSummaryBreakdown(array $dimensions, CampaignStatsQueryFilters $filters): bool
    {
        if (!$this->dailySummaryTableExists() || $filters->requiresScopedCost() || $filters->hasTokenFilter()) {
            return false;
        }
        if (count($dimensions) < 2) {
            return false;
        }
        $allowed = ['date' => true, 'week' => true, 'day_of_week' => true, 'offer' => true, 'landing' => true];
        foreach ($dimensions as $dim) {
            if (!isset($allowed[$dim])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Flat Date|Week|DoW + one traffic-source token (e.g. Zone ID) from clicks_stats_by_token_daily.
     *
     * @param list<string> $dimensions
     */
    public function canUseFlatTokenDailyBreakdown(array $dimensions, CampaignStatsQueryFilters $filters): bool
    {
        if (!$this->tokenDailyTableExists() || $filters->requiresScopedCost() || $filters->hasTokenFilter()) {
            return false;
        }
        if (count($dimensions) !== 2) {
            return false;
        }

        $timeDims = ['date' => true, 'week' => true, 'day_of_week' => true];
        $timeCount = 0;
        $tokenCount = 0;
        foreach ($dimensions as $dim) {
            if (isset($timeDims[$dim])) {
                $timeCount++;
            } elseif ($this->isTokenDimensionKey($dim)) {
                $tokenCount++;
            } else {
                return false;
            }
        }

        return $timeCount === 1 && $tokenCount === 1;
    }

    /**
     * @param list<string> $dimensions
     * @return list<array<string, mixed>>|null
     */
    public function queryFlatDailySummaryBreakdown(
        int $campaignId,
        array $dimensions,
        string $dateFrom,
        string $dateTo,
        CampaignStatsQueryFilters $filters
    ): ?array {
        if (!$this->canUseFlatSummaryBreakdown($dimensions, $filters)) {
            return null;
        }

        [$where, $types, $params] = $this->summaryWhere($campaignId, $dateFrom, $dateTo, $filters, []);
        $optinsSel = $this->dailySummaryHasOptins() ? 'SUM(s.optins) AS optins,' : '0 AS optins,';
        $botClicksSel = $this->dailySummaryHasBotClicks() ? 'SUM(s.bot_clicks) AS bot_clicks,' : '0 AS bot_clicks,';

        $selectParts = [];
        $groupParts = [];
        $joins = '';
        $needOffer = in_array('offer', $dimensions, true);
        $needLanding = in_array('landing', $dimensions, true);
        if ($needOffer) {
            $joins .= ' LEFT JOIN offers o ON o.id = s.offer_id';
        }
        if ($needLanding) {
            $joins .= ' LEFT JOIN landing_pages lp ON lp.id = s.landing_page_id';
        }

        foreach ($dimensions as $i => $dim) {
            if ($dim === 'date') {
                $selectParts[] = "s.summary_date AS dim{$i}_key";
                $selectParts[] = "NULL AS dim{$i}_label";
                $groupParts[] = 's.summary_date';
            } elseif ($dim === 'week') {
                $weekExpr = 'DATE_SUB(s.summary_date, INTERVAL WEEKDAY(s.summary_date) DAY)';
                $selectParts[] = "{$weekExpr} AS dim{$i}_key";
                $selectParts[] = "NULL AS dim{$i}_label";
                $groupParts[] = $weekExpr;
            } elseif ($dim === 'day_of_week') {
                $dowExpr = 'WEEKDAY(s.summary_date)';
                $selectParts[] = "CAST({$dowExpr} AS CHAR) AS dim{$i}_key";
                $selectParts[] = "NULL AS dim{$i}_label";
                $groupParts[] = $dowExpr;
            } elseif ($dim === 'offer') {
                $selectParts[] = "COALESCE(CAST(s.offer_id AS CHAR), 'N/A') AS dim{$i}_key";
                $selectParts[] = "o.name AS dim{$i}_label";
                $groupParts[] = 's.offer_id';
                $groupParts[] = 'o.name';
            } else { // landing
                $selectParts[] = "COALESCE(CAST(s.landing_page_id AS CHAR), 'N/A') AS dim{$i}_key";
                $selectParts[] = "lp.name AS dim{$i}_label";
                $groupParts[] = 's.landing_page_id';
                $groupParts[] = 'lp.name';
            }
        }

        $sql = '
            SELECT ' . implode(",\n                       ", $selectParts) . ",
                       SUM(s.clicks) AS clicks,
                       SUM(s.lp_clicks) AS lp_clicks,
                       SUM(s.direct_clicks) AS direct_clicks,
                       SUM(s.conversions) AS conversions,
                       {$optinsSel}
                       {$botClicksSel}
                       SUM(s.cost) AS cost,
                       SUM(s.revenue) AS revenue
            FROM clicks_daily_summary s
            {$joins}
            WHERE {$where}
            GROUP BY " . implode(', ', $groupParts);

        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            return null;
        }
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $result = $stmt->get_result();

        $rows = [];
        while ($row = $result->fetch_assoc()) {
            $dimValues = [];
            $nameParts = [];
            $keyParts = [];
            foreach ($dimensions as $i => $dim) {
                $key = (string)($row["dim{$i}_key"] ?? 'N/A');
                $label = $row["dim{$i}_label"] ?? null;
                if ($dim === 'day_of_week' && ctype_digit($key)) {
                    $label = CampaignStatsExpressions::formatDayOfWeekLabel((int)$key);
                }
                $display = ($label !== null && $label !== '') ? (string)$label : $key;
                $dimValues[] = [
                    'dimension' => $dim,
                    'key' => $key,
                    'name' => $display,
                ];
                $keyParts[] = $key;
                $nameParts[] = $display;
            }
            $compositeKey = implode("\x1f", $keyParts);
            $formatted = CampaignStatsExpressions::formatMetricsRow(
                $compositeKey,
                implode(' › ', $nameParts),
                $row
            );
            $formatted['group_key'] = $formatted['group'];
            $formatted['name'] = $formatted['group_label'] ?? implode(' › ', $nameParts);
            $direct = (int)($row['direct_clicks'] ?? 0);
            $formatted['direct_clicks'] = $direct;
            $formatted['action_clicks'] = (int)($row['lp_clicks'] ?? 0) + $direct;
            $formatted['dim_values'] = $dimValues;
            $rows[] = $formatted;
        }
        $stmt->close();

        return $rows;
    }

    /**
     * Flat Date|Week|DoW × token_value from clicks_stats_by_token_daily (Zone ID etc.).
     *
     * @param list<string> $dimensions
     * @return list<array<string, mixed>>|null
     */
    public function queryFlatTokenDailyBreakdown(
        int $campaignId,
        array $dimensions,
        string $dateFrom,
        string $dateTo,
        CampaignStatsQueryFilters $filters
    ): ?array {
        if (!$this->canUseFlatTokenDailyBreakdown($dimensions, $filters)) {
            return null;
        }

        $timeDim = null;
        $tokenDim = null;
        foreach ($dimensions as $dim) {
            if (in_array($dim, ['date', 'week', 'day_of_week'], true)) {
                $timeDim = $dim;
            } else {
                $tokenDim = $dim;
            }
        }
        if ($timeDim === null || $tokenDim === null) {
            return null;
        }

        $storageParam = CampaignStatsExpressions::unwrapDimensionKey($tokenDim);
        $optinsSel = $this->tokenDailyHasOptins() ? 'SUM(optins) AS optins,' : '0 AS optins,';
        $botClicksSel = $this->tokenDailyHasBotClicks() ? 'SUM(bot_clicks) AS bot_clicks,' : '0 AS bot_clicks,';

        if ($timeDim === 'date') {
            $timeSelect = 'summary_date AS time_key';
            $timeGroup = 'summary_date';
        } elseif ($timeDim === 'week') {
            $weekExpr = 'DATE_SUB(summary_date, INTERVAL WEEKDAY(summary_date) DAY)';
            $timeSelect = "{$weekExpr} AS time_key";
            $timeGroup = $weekExpr;
        } else {
            $dowExpr = 'WEEKDAY(summary_date)';
            $timeSelect = "CAST({$dowExpr} AS CHAR) AS time_key";
            $timeGroup = $dowExpr;
        }

        $sql = "
            SELECT {$timeSelect},
                   token_value AS token_key,
                   SUM(visitors) AS clicks,
                   SUM(lp_clicks) AS lp_clicks,
                   SUM(conversions) AS conversions,
                   {$optinsSel}
                   {$botClicksSel}
                   SUM(cost) AS cost,
                   SUM(revenue) AS revenue
            FROM clicks_stats_by_token_daily
            WHERE campaign_id = ? AND summary_date >= ? AND summary_date <= ? AND token_param = ?
        ";
        $types = 'isss';
        $params = [$campaignId, $dateFrom, $dateTo, $storageParam];

        if ($filters->trafficSourceId !== null) {
            // trafficSourceId alone would trip requiresScopedCost — kept for future relaxed callers.
            $sql .= ' AND traffic_source_id = ?';
            $types .= 'i';
            $params[] = $filters->trafficSourceId;
        }

        $sql .= " GROUP BY {$timeGroup}, token_value";

        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            return null;
        }
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $result = $stmt->get_result();

        $rows = [];
        while ($row = $result->fetch_assoc()) {
            $timeKey = (string) ($row['time_key'] ?? 'N/A');
            $tokenKey = (string) ($row['token_key'] ?? 'N/A');
            $timeLabel = $timeKey;
            if ($timeDim === 'day_of_week' && ctype_digit($timeKey)) {
                $timeLabel = CampaignStatsExpressions::formatDayOfWeekLabel((int) $timeKey);
            }

            $dimValues = [];
            $keyParts = [];
            $nameParts = [];
            foreach ($dimensions as $dim) {
                if ($dim === $timeDim) {
                    $dimValues[] = ['dimension' => $dim, 'key' => $timeKey, 'name' => $timeLabel];
                    $keyParts[] = $timeKey;
                    $nameParts[] = $timeLabel;
                } else {
                    $dimValues[] = ['dimension' => $dim, 'key' => $tokenKey, 'name' => $tokenKey];
                    $keyParts[] = $tokenKey;
                    $nameParts[] = $tokenKey;
                }
            }

            $compositeKey = implode("\x1f", $keyParts);
            $formatted = CampaignStatsExpressions::formatMetricsRow(
                $compositeKey,
                implode(' › ', $nameParts),
                $row
            );
            $formatted['group_key'] = $formatted['group'];
            $formatted['name'] = $formatted['group_label'] ?? implode(' › ', $nameParts);
            $formatted['direct_clicks'] = 0;
            $formatted['action_clicks'] = (int) ($row['lp_clicks'] ?? 0);
            $formatted['dim_values'] = $dimValues;
            $rows[] = $formatted;
        }
        $stmt->close();

        return $rows;
    }

    /**
     * Distinct filter entities from clicks_daily_summary (summary-first meta discovery).
     * Uses UTC summary_date bounds for the converted report window.
     *
     * @param 'traffic_source'|'offer'|'landing' $kind
     * @return list<array{id: int, name: string}>|null null when summary table unavailable
     */
    public function queryMetaDistinct(
        int $campaignId,
        string $dateFrom,
        string $dateTo,
        string $kind
    ): ?array {
        if (!$this->dailySummaryTableExists()) {
            return null;
        }

        if ($kind === 'traffic_source') {
            $sql = "
                SELECT DISTINCT s.traffic_source_id AS id, ts.name
                FROM clicks_daily_summary s
                LEFT JOIN traffic_sources ts ON ts.id = s.traffic_source_id
                WHERE s.campaign_id = ? AND s.summary_date >= ? AND s.summary_date <= ?
                  AND s.traffic_source_id IS NOT NULL AND s.traffic_source_id > 0
                ORDER BY ts.name
            ";
        } elseif ($kind === 'offer') {
            $sql = "
                SELECT DISTINCT s.offer_id AS id, o.name
                FROM clicks_daily_summary s
                LEFT JOIN offers o ON o.id = s.offer_id
                WHERE s.campaign_id = ? AND s.summary_date >= ? AND s.summary_date <= ?
                  AND s.offer_id IS NOT NULL AND s.offer_id > 0
                ORDER BY o.name
            ";
        } elseif ($kind === 'landing') {
            $sql = "
                SELECT DISTINCT s.landing_page_id AS id, lp.name
                FROM clicks_daily_summary s
                LEFT JOIN landing_pages lp ON lp.id = s.landing_page_id
                WHERE s.campaign_id = ? AND s.summary_date >= ? AND s.summary_date <= ?
                  AND s.landing_page_id IS NOT NULL AND s.landing_page_id > 0
                ORDER BY lp.name
            ";
        } else {
            return null;
        }

        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            return null;
        }

        $stmt->bind_param('iss', $campaignId, $dateFrom, $dateTo);
        $stmt->execute();
        $result = $stmt->get_result();
        $rows = [];
        while ($row = $result->fetch_assoc()) {
            $id = (int)($row['id'] ?? 0);
            if ($id > 0) {
                $fallback = $kind === 'traffic_source' ? 'Unknown'
                    : ($kind === 'offer' ? 'Offer #' . $id : 'Landing #' . $id);
                $rows[] = [
                    'id' => $id,
                    'name' => (string)($row['name'] ?? $fallback),
                ];
            }
        }
        $stmt->close();

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function queryTokenDailyBreakdown(
        int $campaignId,
        string $tokenParam,
        string $dateFrom,
        string $dateTo,
        CampaignStatsQueryFilters $filters
    ): array {
        $storageParam = CampaignStatsExpressions::unwrapDimensionKey($tokenParam);
        $optinsSel = $this->tokenDailyHasOptins() ? 'SUM(optins) AS optins,' : '0 AS optins,';
        $botClicksSel = $this->tokenDailyHasBotClicks() ? 'SUM(bot_clicks) AS bot_clicks,' : '0 AS bot_clicks,';
        $sql = "
            SELECT token_value AS group_key,
                   SUM(visitors) AS clicks,
                   SUM(lp_clicks) AS lp_clicks,
                   SUM(conversions) AS conversions,
                   {$optinsSel}
                   {$botClicksSel}
                   SUM(cost) AS cost,
                   SUM(revenue) AS revenue
            FROM clicks_stats_by_token_daily
            WHERE campaign_id = ? AND summary_date >= ? AND summary_date <= ? AND token_param = ?
        ";
        $types = 'isss';
        $params = [$campaignId, $dateFrom, $dateTo, $storageParam];

        if ($filters->trafficSourceId !== null) {
            $sql .= ' AND traffic_source_id = ?';
            $types .= 'i';
            $params[] = $filters->trafficSourceId;
        }

        $sql .= ' GROUP BY token_value';

        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            return [];
        }

        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $result = $stmt->get_result();

        $rows = [];
        while ($row = $result->fetch_assoc()) {
            $formatted = CampaignStatsExpressions::formatMetricsRow(
                (string)($row['group_key'] ?? 'N/A'),
                null,
                $row
            );
            $formatted['group_key'] = $formatted['group'];
            $formatted['name'] = $formatted['group'];
            $rows[] = $formatted;
        }
        $stmt->close();

        return $rows;
    }

    /**
     * Token → Hour or Hour → Token from clicks_stats_by_token_hourly.
     *
     * @param list<array{dimension: string, value: string}> $parentPath
     * @return list<array<string, mixed>>
     */
    private function queryTokenHourlyNestBreakdown(
        int $campaignId,
        string $groupBy,
        string $dateFrom,
        string $dateTo,
        array $parentPath,
        CampaignStatsQueryFilters $filters
    ): array {
        $parent = $parentPath[0];
        $parentDim = (string)($parent['dimension'] ?? '');
        $parentValue = (string)($parent['value'] ?? '');
        $optinsSel = $this->tokenDailyHasOptins() ? 'SUM(optins) AS optins,' : '0 AS optins,';
        $botClicksSel = $this->tokenDailyHasBotClicks() ? 'SUM(bot_clicks) AS bot_clicks,' : '0 AS bot_clicks,';

        $types = 'iss';
        $params = [$campaignId, $dateFrom, $dateTo];
        $where = 'campaign_id = ? AND summary_date >= ? AND summary_date <= ?';

        if ($filters->trafficSourceId !== null) {
            $where .= ' AND traffic_source_id = ?';
            $types .= 'i';
            $params[] = $filters->trafficSourceId;
        }

        if ($groupBy === 'hour') {
            $tokenParam = CampaignStatsExpressions::unwrapDimensionKey($parentDim);
            $where .= ' AND token_param = ? AND token_value = ?';
            $types .= 'ss';
            $params[] = $tokenParam;
            $params[] = $parentValue;
            $sql = "
                SELECT CAST(hour AS CHAR) AS group_key,
                       SUM(visitors) AS clicks,
                       SUM(lp_clicks) AS lp_clicks,
                       SUM(conversions) AS conversions,
                       {$optinsSel}
                       {$botClicksSel}
                       SUM(cost) AS cost,
                       SUM(revenue) AS revenue
                FROM clicks_stats_by_token_hourly
                WHERE {$where}
                GROUP BY hour
            ";
        } else {
            $tokenParam = CampaignStatsExpressions::unwrapDimensionKey($groupBy);
            $hour = (int)$parentValue;
            $where .= ' AND token_param = ? AND hour = ?';
            $types .= 'si';
            $params[] = $tokenParam;
            $params[] = $hour;
            $sql = "
                SELECT token_value AS group_key,
                       SUM(visitors) AS clicks,
                       SUM(lp_clicks) AS lp_clicks,
                       SUM(conversions) AS conversions,
                       {$optinsSel}
                       {$botClicksSel}
                       SUM(cost) AS cost,
                       SUM(revenue) AS revenue
                FROM clicks_stats_by_token_hourly
                WHERE {$where}
                GROUP BY token_value
            ";
        }

        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            return [];
        }

        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $result = $stmt->get_result();

        $rows = [];
        while ($row = $result->fetch_assoc()) {
            $key = (string)($row['group_key'] ?? 'N/A');
            $label = null;
            if ($groupBy === 'hour' && ctype_digit($key)) {
                $label = CampaignStatsExpressions::formatHourLabel((int)$key);
            }
            $formatted = CampaignStatsExpressions::formatMetricsRow($key, $label, $row);
            $formatted['group_key'] = $formatted['group'];
            $formatted['name'] = $formatted['group_label'] ?? $formatted['group'];
            $rows[] = $formatted;
        }
        $stmt->close();

        return $rows;
    }
}
