<?php

declare(strict_types=1);

namespace SimpleKuma\Stats;

use mysqli;
use SimpleKuma\Database\ClicksTableResolver;
use SimpleKuma\Database\SchemaProbe;
use SimpleKuma\Facebook\FacebookCostAggregator;
use SimpleKuma\GoogleAds\GoogleAdsCostAggregator;
use SimpleKuma\Tracking\ConversionRevenue;
use SimpleKuma\Tracking\ConversionStatsClassifier;
use SimpleKuma\Utils\Formatter;

/**
 * Dashboard overview, campaign table, and charts — prefers clicks_daily_summary.
 *
 * Overview+chart load separately from the campaign table so first paint does not
 * wait on per-campaign Facebook cost allocation.
 */
final class DashboardStatsService
{
    public const DEFAULT_PER_PAGE = 25;

    private mysqli $db;
    private ?bool $summaryExists = null;

    private function clicksTable(): string
    {
        return ClicksTableResolver::getStatsTable($this->db);
    }

    private function includedClickSql(string $alias = 'cl', ?string $table = null): string
    {
        $predicate = StatsExclusionFlag::includedWhere(
            $this->db,
            $alias,
            $table ?? $this->clicksTable()
        );

        return $predicate !== '' ? ' AND ' . $predicate : '';
    }

    public function __construct(mysqli $db)
    {
        $this->db = $db;
    }

    /**
     * Full payload used by CSV export (includes all campaign rows with costs).
     *
     * @param list<string>|null $allowedStatuses null = all
     * @return array<string, mixed>
     */
    public function load(
        string $dateFrom,
        string $dateTo,
        string $userTimezone,
        ?array $allowedStatuses,
        int $page = 1,
        int $perPage = self::DEFAULT_PER_PAGE,
        bool $exportAll = false
    ): array {
        $overview = $this->loadOverviewAndChart($dateFrom, $dateTo, $userTimezone, $allowedStatuses);
        $table = $this->loadCampaignTable(
            $dateFrom,
            $dateTo,
            $userTimezone,
            $allowedStatuses,
            $page,
            $perPage,
            $exportAll
        );

        return array_merge($overview, $table);
    }

    /**
     * Lightweight first paint: KPI totals + optional chart (no campaign table / per-row FB costs).
     *
     * @param list<string>|null $allowedStatuses
     * @return array<string, mixed>
     */
    public function loadOverviewAndChart(
        string $dateFrom,
        string $dateTo,
        string $userTimezone,
        ?array $allowedStatuses,
        bool $includeChart = true,
        string $periodBucket = 'day',
        bool $includePeriod = true
    ): array {
        $utcRange = Formatter::convertDateRangeToUTC($dateFrom, $dateTo, $userTimezone);
        $utcFrom = $utcRange['from'];
        $utcTo = $utcRange['to'];
        // summary_date is UTC date of click — only safe when it aligns with the user calendar span
        $summaryDateFrom = substr($utcFrom, 0, 10);
        $summaryDateTo = substr($utcTo, 0, 10);
        $segments = TimezoneSummaryBlend::segments($utcFrom, $utcTo);

        // No campaigns in scope: return zeros immediately. After a large wipe InnoDB can
        // leave hundreds of MB of dead index pages — raw COUNT(*) still walks them (~1–3s)
        // even when live row count is 0. Empty scope must not pay that tax.
        $scopeIds = $this->campaignIdsForScope($allowedStatuses);
        if ($scopeIds === []) {
            return $this->emptyOverviewPayload(
                $dateFrom,
                $dateTo,
                $utcFrom,
                $utcTo,
                $userTimezone,
                $includeChart,
                $periodBucket,
                $includePeriod
            );
        }

        if (!$this->dailySummaryExists()) {
            $totals = $this->queryOverviewTotalsFromRaw($utcFrom, $utcTo, $allowedStatuses);
            $source = 'raw_clicks';
        } elseif (Formatter::canUseUtcSummaryDateRange($dateFrom, $dateTo, $utcFrom, $utcTo)) {
            if (TimezoneSummaryBlend::isSummaryReliable($this->db, $scopeIds, $summaryDateFrom, $summaryDateTo)) {
                $totals = $this->queryOverviewTotalsFromSummary($summaryDateFrom, $summaryDateTo, $allowedStatuses);
                $source = 'pre_aggregate';
                if (TimezoneSummaryBlend::summaryVisitorTotalsSuspect($totals)) {
                    $totals = $this->queryOverviewTotalsFromRaw($utcFrom, $utcTo, $allowedStatuses);
                    $source = 'raw_clicks';
                }
            } else {
                $totals = $this->queryOverviewTotalsFromRaw($utcFrom, $utcTo, $allowedStatuses);
                $source = 'raw_clicks';
            }
        } else {
            if (!TimezoneSummaryBlend::areSegmentsReliable($this->db, $scopeIds, $segments)) {
                $totals = $this->queryOverviewTotalsFromRaw($utcFrom, $utcTo, $allowedStatuses);
                $source = 'raw_clicks';
            } else {
                $totals = $this->queryOverviewTotalsBlended($segments, $allowedStatuses);
                $source = TimezoneSummaryBlend::resolveSource($segments);
                if ($source !== 'raw_clicks' && TimezoneSummaryBlend::summaryVisitorTotalsSuspect($totals)) {
                    $totals = $this->queryOverviewTotalsFromRaw($utcFrom, $utcTo, $allowedStatuses);
                    $source = 'raw_clicks';
                }
            }
        }

        $clicks = (int)($totals['views'] ?? 0);
        $lpClicks = (int)($totals['lp_clicks'] ?? 0);
        $conversions = (int)($totals['conversions'] ?? 0);
        $revenue = (float)($totals['revenue'] ?? 0);
        $activeCampaigns = (int)($totals['active_campaigns'] ?? 0);

        $overviewCost = $this->resolveOverviewCost($utcFrom, $utcTo, $userTimezone, $allowedStatuses);

        $isSingleDay = ($dateFrom === $dateTo);
        if ($includeChart) {
            $chart = $isSingleDay
                ? $this->chartHourly($utcFrom, $utcTo, $userTimezone, $dateFrom)
                : $this->chartDaily($summaryDateFrom, $summaryDateTo, $dateFrom, $dateTo, $userTimezone, $utcFrom, $utcTo);
        } else {
            $chart = [
                'labels' => [],
                'clicks' => [],
                'conversions' => [],
                'revenue' => [],
            ];
        }

        $profit = $revenue - $overviewCost;
        $roi = $overviewCost > 0 ? (($revenue - $overviewCost) / $overviewCost) * 100 : 0.0;
        $epc = $clicks > 0 ? $revenue / $clicks : 0.0;
        $ctr = $clicks > 0 ? ($lpClicks / $clicks) * 100 : 0.0;
        $cr = $clicks > 0 ? ($conversions / $clicks) * 100 : 0.0;

        $periodBucket = in_array($periodBucket, ['day', 'week', 'month'], true) ? $periodBucket : 'day';
        if (!$includePeriod) {
            $period = [
                'rows' => [],
                'note' => null,
            ];
        } elseif (!$this->dailySummaryExists()) {
            $period = [
                'rows' => [],
                'note' => 'The daily summary is not available yet.',
            ];
        } else {
            $period = $this->queryPeriodTotalsFromSummary($summaryDateFrom, $summaryDateTo, $allowedStatuses, $periodBucket);
            if ($source !== 'pre_aggregate') {
                $alignNote = 'These rows are the daily summary for the UTC dates in this range. The cards above can include hours outside those dates.';
                $period['note'] = $period['note'] !== null && $period['note'] !== ''
                    ? $alignNote . ' ' . $period['note']
                    : $alignNote;
            }
        }

        return [
            'source' => $source,
            'stats' => [
                'total_clicks' => $clicks,
                'lp_clicks' => $lpClicks,
                'conversions' => $conversions,
                'total_cost' => $overviewCost,
                'total_revenue' => $revenue,
                'active_campaigns' => $activeCampaigns,
            ],
            'clicks' => $clicks,
            'lpClicks' => $lpClicks,
            'conversions' => $conversions,
            'revenue' => $revenue,
            'cost' => $overviewCost,
            'profit' => $profit,
            'roi' => $roi,
            'epc' => $epc,
            'ctr' => $ctr,
            'cr' => $cr,
            'chartLabels' => $chart['labels'],
            'clicksData' => $chart['clicks'],
            'conversionsData' => $chart['conversions'],
            'revenueData' => $chart['revenue'],
            'isSingleDay' => $isSingleDay,
            'utcDateFrom' => $utcFrom,
            'utcDateTo' => $utcTo,
            'chartIncluded' => $includeChart,
            'periodBucket' => $periodBucket,
            'periodRows' => $period['rows'],
            'periodNote' => $period['note'],
        ];
    }

    /**
     * Campaign Performance table data (paginated). Costs only for rows being returned.
     *
     * @param list<string>|null $allowedStatuses
     * @return array<string, mixed>
     */
    public function loadCampaignTable(
        string $dateFrom,
        string $dateTo,
        string $userTimezone,
        ?array $allowedStatuses,
        int $page = 1,
        int $perPage = self::DEFAULT_PER_PAGE,
        bool $exportAll = false
    ): array {
        $page = max(1, $page);
        $perPage = max(1, min(100, $perPage));
        $utcRange = Formatter::convertDateRangeToUTC($dateFrom, $dateTo, $userTimezone);
        $utcFrom = $utcRange['from'];
        $utcTo = $utcRange['to'];
        $summaryDateFrom = substr($utcFrom, 0, 10);
        $summaryDateTo = substr($utcTo, 0, 10);
        $segments = TimezoneSummaryBlend::segments($utcFrom, $utcTo);

        $scopeIds = $this->campaignIdsForScope($allowedStatuses);
        if ($scopeIds === []) {
            return [
                'source' => 'empty',
                'campaignStats' => [],
                'campaignStatsAll' => $exportAll ? [] : null,
                'campaignStatsTotal' => 0,
                'campaignsPage' => $page,
                'campaignsPerPage' => $perPage,
                'utcDateFrom' => $utcFrom,
                'utcDateTo' => $utcTo,
            ];
        }

        if (!$this->dailySummaryExists()) {
            $campaignRows = $this->queryCampaignRowsFromRaw($utcFrom, $utcTo, $allowedStatuses);
            $source = 'raw_clicks';
        } elseif (Formatter::canUseUtcSummaryDateRange($dateFrom, $dateTo, $utcFrom, $utcTo)) {
            if (TimezoneSummaryBlend::isSummaryReliable($this->db, $scopeIds, $summaryDateFrom, $summaryDateTo)) {
                $campaignRows = $this->queryCampaignRowsFromSummary($summaryDateFrom, $summaryDateTo, $allowedStatuses);
                $source = 'pre_aggregate';
                foreach ($campaignRows as $campRow) {
                    if (TimezoneSummaryBlend::summaryVisitorTotalsSuspect($campRow)) {
                        $campaignRows = $this->queryCampaignRowsFromRaw($utcFrom, $utcTo, $allowedStatuses);
                        $source = 'raw_clicks';
                        break;
                    }
                }
            } else {
                $campaignRows = $this->queryCampaignRowsFromRaw($utcFrom, $utcTo, $allowedStatuses);
                $source = 'raw_clicks';
            }
        } else {
            if (!TimezoneSummaryBlend::areSegmentsReliable($this->db, $scopeIds, $segments)) {
                $campaignRows = $this->queryCampaignRowsFromRaw($utcFrom, $utcTo, $allowedStatuses);
                $source = 'raw_clicks';
            } else {
                $campaignRows = $this->queryCampaignRowsBlended($segments, $allowedStatuses);
                $source = TimezoneSummaryBlend::resolveSource($segments);
                if ($source !== 'raw_clicks') {
                    foreach ($campaignRows as $campRow) {
                        if (TimezoneSummaryBlend::summaryVisitorTotalsSuspect($campRow)) {
                            $campaignRows = $this->queryCampaignRowsFromRaw($utcFrom, $utcTo, $allowedStatuses);
                            $source = 'raw_clicks';
                            break;
                        }
                    }
                }
            }
        }

        $totalRows = count($campaignRows);
        if (!$exportAll) {
            usort($campaignRows, static function (array $a, array $b): int {
                $va = (int)($a['views'] ?? 0);
                $vb = (int)($b['views'] ?? 0);
                if ($va !== $vb) {
                    return $vb <=> $va;
                }
                $ga = (string)($a['campaign_group_name'] ?? '');
                $gb = (string)($b['campaign_group_name'] ?? '');
                if ($ga !== $gb) {
                    return strcmp($ga, $gb);
                }

                return strcmp((string)($a['name'] ?? ''), (string)($b['name'] ?? ''));
            });
            $offset = ($page - 1) * $perPage;
            $pageRows = array_slice($campaignRows, $offset, $perPage);
        } else {
            $pageRows = $campaignRows;
        }

        // Cost only campaigns that have activity (zeros stay on manual_cost)
        $idsForCost = [];
        foreach ($pageRows as $row) {
            if ((int)($row['views'] ?? 0) > 0 || (float)($row['manual_cost'] ?? 0) > 0 || (float)($row['revenue'] ?? 0) > 0) {
                $idsForCost[] = (int)$row['id'];
            }
        }
        $costMap = $this->batchCampaignCosts($idsForCost, $utcFrom, $utcTo, $userTimezone);
        $fbCostMap = $costMap['fb'] ?? [];
        $gaCostMap = $costMap['ga'] ?? [];
        $honeyCostMap = $costMap['honey'] ?? [];
        $nbCostMap = $costMap['newsbreak'] ?? [];

        foreach ($pageRows as &$row) {
            $cid = (int)$row['id'];
            $manual = (float)($row['manual_cost'] ?? 0);
            $gaCost = (float)($gaCostMap[$cid] ?? 0.0);
            $honeyCost = (float)($honeyCostMap[$cid] ?? 0.0);
            $nbCost = (float)($nbCostMap[$cid] ?? 0.0);
            if (isset($fbCostMap[$cid])) {
                $fbPlusManual = (float)$fbCostMap[$cid];
                $row['fb_cost'] = max(0.0, $fbPlusManual - $manual);
                $row['cost'] = $fbPlusManual + $gaCost + $honeyCost + $nbCost;
            } else {
                $row['fb_cost'] = 0.0;
                $row['cost'] = $manual + $gaCost + $honeyCost + $nbCost;
            }
            $row['ga_cost'] = $gaCost;
            $row['honey_cost'] = $honeyCost;
            $row['newsbreak_cost'] = $nbCost;
            $row['invalid_clicks'] = (int)($row['invalid_clicks'] ?? 0);
        }
        unset($row);

        $this->attachAutoDetectTrafficSourceStats($pageRows, $utcFrom, $utcTo);

        return [
            'source' => $source,
            'campaignStats' => $pageRows,
            'campaignStatsAll' => $exportAll ? $pageRows : null,
            'campaignStatsTotal' => $totalRows,
            'campaignsPage' => $page,
            'campaignsPerPage' => $perPage,
            'utcDateFrom' => $utcFrom,
            'utcDateTo' => $utcTo,
        ];
    }

    /**
     * Zeroed overview when the account has no campaigns in scope (avoids raw scans of
     * InnoDB dead pages left after a large click wipe).
     *
     * @return array<string, mixed>
     */
    private function emptyOverviewPayload(
        string $dateFrom,
        string $dateTo,
        string $utcFrom,
        string $utcTo,
        string $userTimezone,
        bool $includeChart,
        string $periodBucket,
        bool $includePeriod
    ): array {
        $labels = [];
        $zeros = [];
        if ($includeChart) {
            if ($dateFrom === $dateTo) {
                for ($h = 0; $h < 24; $h++) {
                    $labels[] = sprintf('%02d:00', $h);
                    $zeros[] = 0;
                }
            }
        }

        return [
            'source' => 'empty',
            'stats' => [
                'total_clicks' => 0,
                'lp_clicks' => 0,
                'conversions' => 0,
                'total_cost' => 0.0,
                'total_revenue' => 0.0,
                'active_campaigns' => 0,
            ],
            'clicks' => 0,
            'lpClicks' => 0,
            'conversions' => 0,
            'revenue' => 0.0,
            'cost' => 0.0,
            'profit' => 0.0,
            'roi' => 0.0,
            'epc' => 0.0,
            'ctr' => 0.0,
            'cr' => 0.0,
            'chartLabels' => $labels,
            'clicksData' => $zeros,
            'conversionsData' => $zeros,
            'revenueData' => array_map(static fn () => 0.0, $zeros),
            'isSingleDay' => ($dateFrom === $dateTo),
            'utcDateFrom' => $utcFrom,
            'utcDateTo' => $utcTo,
            'chartIncluded' => $includeChart,
            'periodBucket' => in_array($periodBucket, ['day', 'week', 'month'], true) ? $periodBucket : 'day',
            'periodRows' => [],
            'periodNote' => $includePeriod ? null : null,
        ];
    }

    /**
     * Overview spend: same allocator as Campaign Performance (batched per-campaign FB + GA).
     *
     * Do not use FacebookCostAggregator::getAggregatedCost() overall / no-filter path — its
     * midnight-safety branch can lock in a tiny delta (~$0.00–$0.10) while the table shows
     * real hourly spend.
     *
     * @param list<string>|null $allowedStatuses
     */
    private function resolveOverviewCost(
        string $utcFrom,
        string $utcTo,
        string $userTimezone,
        ?array $allowedStatuses
    ): float {
        $ids = ($allowedStatuses === null || $allowedStatuses === [])
            ? $this->allCampaignIds()
            : $this->campaignIdsForStatuses($allowedStatuses);
        if ($ids === []) {
            return 0.0;
        }

        $costMap = $this->batchCampaignCosts($ids, $utcFrom, $utcTo, $userTimezone);
        $total = 0.0;
        foreach (['fb', 'ga', 'honey', 'newsbreak'] as $bucket) {
            foreach ($costMap[$bucket] ?? [] as $amount) {
                $total += (float) $amount;
            }
        }

        return $total;
    }

    /**
     * @return list<int>
     */
    private function allCampaignIds(): array
    {
        $result = $this->db->query('SELECT id FROM campaigns');
        if ($result === false) {
            return [];
        }
        $ids = [];
        while ($row = $result->fetch_assoc()) {
            $ids[] = (int)$row['id'];
        }

        return $ids;
    }

    /**
     * @param list<string>|null $allowedStatuses
     * @return list<int>
     */
    private function campaignIdsForScope(?array $allowedStatuses): array
    {
        if ($allowedStatuses === null || $allowedStatuses === [] || count($allowedStatuses) >= 2) {
            return $this->allCampaignIds();
        }

        return $this->campaignIdsForStatuses($allowedStatuses);
    }

    /**
     * @param list<string> $statuses
     * @return list<int>
     */
    private function campaignIdsForStatuses(array $statuses): array
    {
        $placeholders = implode(',', array_fill(0, count($statuses), '?'));
        $types = str_repeat('s', count($statuses));
        $stmt = $this->db->prepare("SELECT id FROM campaigns WHERE status IN ({$placeholders})");
        if ($stmt === false) {
            return [];
        }
        $stmt->bind_param($types, ...$statuses);
        $stmt->execute();
        $result = $stmt->get_result();
        $ids = [];
        while ($row = $result->fetch_assoc()) {
            $ids[] = (int)$row['id'];
        }
        $stmt->close();

        return $ids;
    }

    /**
     * Auto-detect traffic source breakdown without per-source FB cost N+1 (manual cost only).
     * COUNT/SUM stay on the campaign+ts+source cover; conversions come from a conversions-first
     * GROUP BY. The old COUNT(DISTINCT) + conversionsAggJoin path trips max_statement_time on 100k.
     *
     * @param list<array<string, mixed>> $pageRows
     */
    private function attachAutoDetectTrafficSourceStats(array &$pageRows, string $utcFrom, string $utcTo): void
    {
        $clicksTable = $this->clicksTable();
        $cover = 'idx_clicks_campaign_ts_traffic_source_cover';
        $canCover = $clicksTable === 'clicks' && ClicksIndexHints::indexExists($this->db, $cover);
        $force = $canCover ? ClicksIndexHints::forceIndex($this->db, $cover) : '';

        foreach ($pageRows as &$camp) {
            $isAutoDetect = empty($camp['traffic_source_id']) || (int)$camp['traffic_source_id'] === 0;
            if (!$isAutoDetect) {
                continue;
            }
            $campaignId = (int)$camp['id'];
            if (!$canCover) {
                // Missing cover: skip per-source rows rather than fat-scan idx_campaign_ts.
                $camp['traffic_source_stats'] = [];
                continue;
            }

            $stmt = $this->db->prepare("
                SELECT
                    cl.traffic_source_id,
                    COUNT(*) AS views,
                    SUM(CASE WHEN cl.lp_click = 1 AND cl.landing_page_id IS NOT NULL THEN 1 ELSE 0 END) AS lp_clicks,
                    SUM(CASE WHEN cl.lp_click = 1 AND cl.landing_page_id IS NULL THEN 1 ELSE 0 END) AS direct_clicks,
                    COALESCE(SUM(cl.cost), 0) AS manual_cost
                FROM {$clicksTable} cl{$force}
                WHERE cl.campaign_id = ?
                  AND cl.ts >= ? AND cl.ts <= ?
                  AND cl.traffic_source_id IS NOT NULL
                GROUP BY cl.traffic_source_id
            ");
            if ($stmt === false) {
                $camp['traffic_source_stats'] = [];
                continue;
            }
            $stmt->bind_param('iss', $campaignId, $utcFrom, $utcTo);
            $stmt->execute();
            $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC) ?: [];
            $stmt->close();

            $byId = [];
            foreach ($rows as $row) {
                $id = (int)($row['traffic_source_id'] ?? 0);
                if ($id <= 0) {
                    continue;
                }
                $byId[$id] = [
                    'traffic_source_id' => $id,
                    'traffic_source_name' => 'Unknown',
                    'views' => (int)($row['views'] ?? 0),
                    'lp_clicks' => (int)($row['lp_clicks'] ?? 0),
                    'direct_clicks' => (int)($row['direct_clicks'] ?? 0),
                    'conversions' => 0,
                    'manual_cost' => (float)($row['manual_cost'] ?? 0),
                    'cost' => (float)($row['manual_cost'] ?? 0),
                    'revenue' => 0.0,
                ];
            }

            if ($byId !== []) {
                $ids = array_keys($byId);
                $placeholders = implode(',', array_fill(0, count($ids), '?'));
                $nameStmt = $this->db->prepare("SELECT id, name FROM traffic_sources WHERE id IN ({$placeholders})");
                if ($nameStmt !== false) {
                    $nameStmt->bind_param(str_repeat('i', count($ids)), ...$ids);
                    $nameStmt->execute();
                    $nameRes = $nameStmt->get_result();
                    while ($nameRow = $nameRes->fetch_assoc()) {
                        $nid = (int)$nameRow['id'];
                        if (isset($byId[$nid])) {
                            $byId[$nid]['traffic_source_name'] = (string)($nameRow['name'] ?? 'Unknown');
                        }
                    }
                    $nameStmt->close();
                }

                $convCase = ConversionStatsClassifier::conversionCountCaseSql('cv.event_key', $this->db);
                $revCase = ConversionStatsClassifier::conversionRevenueCaseSql(
                    'cv.event_key',
                    ConversionRevenue::amountSql($this->db, 'cv'),
                    $this->db
                );
                $convWhere = ConversionStatsClassifier::conversionWhereSql('cv.event_key', $this->db);
                $cvTo = gmdate('Y-m-d H:i:s', strtotime($utcTo . ' UTC') + 14 * 86400);
                $convStmt = $this->db->prepare("
                    SELECT
                        cl.traffic_source_id,
                        COALESCE(SUM({$convCase}), 0) AS conversions,
                        COALESCE(SUM({$revCase}), 0) AS revenue
                    FROM conversions cv
                    INNER JOIN {$clicksTable} cl ON cl.click_id = cv.click_id
                    WHERE cv.ts >= ? AND cv.ts <= ?
                      AND cl.campaign_id = ?
                      AND cl.ts >= ? AND cl.ts <= ?
                      AND cl.traffic_source_id IS NOT NULL
                      AND {$convWhere}
                    GROUP BY cl.traffic_source_id
                ");
                if ($convStmt !== false) {
                    $convStmt->bind_param('ssiss', $utcFrom, $cvTo, $campaignId, $utcFrom, $utcTo);
                    $convStmt->execute();
                    $convRes = $convStmt->get_result();
                    while ($convRow = $convRes->fetch_assoc()) {
                        $cid = (int)($convRow['traffic_source_id'] ?? 0);
                        if (!isset($byId[$cid])) {
                            continue;
                        }
                        $byId[$cid]['conversions'] = (int)($convRow['conversions'] ?? 0);
                        $byId[$cid]['revenue'] = (float)($convRow['revenue'] ?? 0);
                    }
                    $convStmt->close();
                }
            }

            $tsStats = array_values($byId);
            usort($tsStats, static function (array $a, array $b): int {
                return strcmp((string)$a['traffic_source_name'], (string)$b['traffic_source_name']);
            });
            $camp['traffic_source_stats'] = $tsStats;
        }
        unset($camp);
    }

    /**
     * @param list<string>|null $allowedStatuses
     * @return array{views: int, lp_clicks: int, conversions: int, revenue: float, active_campaigns: int}
     */
    private function queryOverviewTotalsFromSummary(string $dateFrom, string $dateTo, ?array $allowedStatuses): array
    {
        $statusSql = '';
        $types = 'ss';
        $params = [$dateFrom, $dateTo];
        if ($allowedStatuses !== null && $allowedStatuses !== []) {
            $placeholders = implode(',', array_fill(0, count($allowedStatuses), '?'));
            $statusSql = " AND cp.status IN ({$placeholders})";
            $types .= str_repeat('s', count($allowedStatuses));
            $params = array_merge($params, $allowedStatuses);
        }

        $sql = "
            SELECT
                COALESCE(SUM(s.clicks), 0) AS views,
                COALESCE(SUM(s.lp_clicks), 0) AS lp_clicks,
                COALESCE(SUM(s.conversions), 0) AS conversions,
                COALESCE(SUM(s.revenue), 0) AS revenue,
                " . (SchemaProbe::columnExists($this->db, 'clicks_daily_summary', 'bot_clicks')
                    ? 'COALESCE(SUM(s.bot_clicks), 0)'
                    : '0') . " AS bot_clicks,
                COALESCE(SUM(s.cost), 0) AS cost,
                COUNT(DISTINCT CASE WHEN s.clicks > 0 THEN s.campaign_id END) AS active_campaigns
            FROM clicks_daily_summary s
            INNER JOIN campaigns cp ON cp.id = s.campaign_id
            WHERE s.summary_date >= ? AND s.summary_date <= ?
            {$statusSql}
        ";

        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            return ['views' => 0, 'lp_clicks' => 0, 'conversions' => 0, 'revenue' => 0.0, 'active_campaigns' => 0];
        }
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc() ?: [];
        $stmt->close();

        return [
            'views' => (int)($row['views'] ?? 0),
            'lp_clicks' => (int)($row['lp_clicks'] ?? 0),
            'conversions' => (int)($row['conversions'] ?? 0),
            'revenue' => (float)($row['revenue'] ?? 0),
            'bot_clicks' => (int)($row['bot_clicks'] ?? 0),
            'cost' => (float)($row['cost'] ?? 0),
            'active_campaigns' => (int)($row['active_campaigns'] ?? 0),
        ];
    }

    /**
     * Account totals by day, Monday-start week, or month from clicks_daily_summary.
     * Cost is the summary's tracked click cost, not an ad-network overlay and not a clicks-table scan.
     *
     * @param list<string>|null $allowedStatuses
     * @return array{rows: list<array<string, mixed>>, note: ?string}
     */
    private function queryPeriodTotalsFromSummary(
        string $dateFrom,
        string $dateTo,
        ?array $allowedStatuses,
        string $bucket
    ): array {
        $bucketExpr = match ($bucket) {
            'week' => 'DATE_SUB(s.summary_date, INTERVAL WEEKDAY(s.summary_date) DAY)',
            'month' => "DATE_FORMAT(s.summary_date, '%Y-%m-01')",
            default => 's.summary_date',
        };

        $statusSql = '';
        $types = 'ss';
        $params = [$dateFrom, $dateTo];
        if ($allowedStatuses !== null && $allowedStatuses !== []) {
            $placeholders = implode(',', array_fill(0, count($allowedStatuses), '?'));
            $statusSql = " AND cp.status IN ({$placeholders})";
            $types .= str_repeat('s', count($allowedStatuses));
            $params = array_merge($params, $allowedStatuses);
        }

        $sql = "
            SELECT
                {$bucketExpr} AS bucket_date,
                COALESCE(SUM(s.clicks), 0) AS views,
                COALESCE(SUM(s.lp_clicks), 0) AS lp_clicks,
                COALESCE(SUM(s.direct_clicks), 0) AS direct_clicks,
                COALESCE(SUM(s.conversions), 0) AS conversions,
                COALESCE(SUM(s.revenue), 0) AS revenue,
                COALESCE(SUM(s.cost), 0) AS cost
            FROM clicks_daily_summary s
            INNER JOIN campaigns cp ON cp.id = s.campaign_id
            WHERE s.summary_date >= ? AND s.summary_date <= ?
            {$statusSql}
            GROUP BY bucket_date
            ORDER BY bucket_date DESC
            LIMIT 400
        ";

        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            return [
                'rows' => [],
                'note' => 'The daily summary could not be grouped for this range.',
            ];
        }
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $result = $stmt->get_result();
        $rows = [];
        if ($result) {
            while ($row = $result->fetch_assoc()) {
                $views = (int)($row['views'] ?? 0);
                $lp = (int)($row['lp_clicks'] ?? 0);
                $direct = (int)($row['direct_clicks'] ?? 0);
                $conversions = (int)($row['conversions'] ?? 0);
                $revenue = (float)($row['revenue'] ?? 0);
                $cost = (float)($row['cost'] ?? 0);
                $profit = $revenue - $cost;
                $rows[] = [
                    'bucket' => (string)($row['bucket_date'] ?? ''),
                    'label' => $this->formatPeriodLabel((string)($row['bucket_date'] ?? ''), $bucket),
                    'views' => $views,
                    'lp_clicks' => $lp,
                    'direct_clicks' => $direct,
                    'clicks' => $lp + $direct,
                    'conversions' => $conversions,
                    'revenue' => $revenue,
                    'cost' => $cost,
                    'profit' => $profit,
                    'roi' => $cost > 0 ? ($profit / $cost) * 100 : 0.0,
                ];
            }
        }
        $stmt->close();

        return [
            'rows' => $rows,
            'note' => count($rows) >= 400 ? 'Showing the latest 400 periods.' : null,
        ];
    }

    private function formatPeriodLabel(string $bucketDate, string $bucket): string
    {
        $date = substr($bucketDate, 0, 10);
        $dt = \DateTimeImmutable::createFromFormat('Y-m-d', $date);
        if ($dt === false) {
            return $bucketDate;
        }
        if ($bucket === 'week') {
            return 'Week of ' . $dt->format('M j, Y');
        }
        if ($bucket === 'month') {
            return $dt->format('F Y');
        }

        return $dt->format('M j, Y');
    }

    /**
     * @param list<string>|null $allowedStatuses
     * @return array{views: int, lp_clicks: int, conversions: int, revenue: float, active_campaigns: int}
     */
    private function queryOverviewTotalsFromRaw(string $utcFrom, string $utcTo, ?array $allowedStatuses): array
    {
        // Aggregate on indexed clicks.ts first — never COUNT(DISTINCT) + full conversions subquery.
        $statusJoin = '';
        $statusSql = '';
        $types = 'ss';
        $params = [$utcFrom, $utcTo];
        if ($allowedStatuses !== null && $allowedStatuses !== []) {
            $placeholders = implode(',', array_fill(0, count($allowedStatuses), '?'));
            $statusJoin = ' INNER JOIN campaigns cp ON cp.id = cl.campaign_id ';
            $statusSql = " AND cp.status IN ({$placeholders})";
            $types .= str_repeat('s', count($allowedStatuses));
            $params = array_merge($params, $allowedStatuses);
        }
        $includedSql = $this->includedClickSql('cl', 'clicks');

        $sql = "
            SELECT
                COUNT(*) AS views,
                SUM(CASE WHEN cl.lp_click = 1 AND cl.landing_page_id IS NOT NULL THEN 1 ELSE 0 END) AS lp_clicks,
                SUM(CASE WHEN cl.lp_click = 1 AND cl.landing_page_id IS NULL THEN 1 ELSE 0 END) AS direct_clicks,
                COUNT(DISTINCT cl.campaign_id) AS active_campaigns
            FROM clicks cl
            {$statusJoin}
            WHERE cl.ts >= ? AND cl.ts <= ?
            {$includedSql}
            {$statusSql}
        ";
        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            return ['views' => 0, 'lp_clicks' => 0, 'conversions' => 0, 'revenue' => 0.0, 'active_campaigns' => 0];
        }
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc() ?: [];
        $stmt->close();

        $convTypes = 'ss';
        $convParams = [$utcFrom, $utcTo];
        $convStatusJoin = '';
        $convStatusSql = '';
        if ($allowedStatuses !== null && $allowedStatuses !== []) {
            $placeholders = implode(',', array_fill(0, count($allowedStatuses), '?'));
            $convStatusJoin = ' INNER JOIN campaigns cp ON cp.id = cl.campaign_id ';
            $convStatusSql = " AND cp.status IN ({$placeholders})";
            $convTypes .= str_repeat('s', count($allowedStatuses));
            $convParams = array_merge($convParams, $allowedStatuses);
        }
        $force = ClicksIndexHints::multiCampaignCoverForce($this->db);
        $convWhere = \SimpleKuma\Tracking\ConversionStatsClassifier::conversionWhereSql('cv.event_key', $this->db);
        $convSql = "
            SELECT COUNT(*) AS conversions,
                   COALESCE(SUM({$this->conversionAmountSql('cv')}), 0) AS revenue
            FROM clicks cl{$force}
            INNER JOIN conversions cv ON cv.click_id = cl.click_id
            {$convStatusJoin}
            WHERE cl.ts >= ? AND cl.ts <= ?
            {$includedSql}
            {$convStatusSql}
              AND {$convWhere}
        ";
        $conversions = 0;
        $revenue = 0.0;
        $convStmt = $this->db->prepare($convSql);
        if ($convStmt !== false) {
            $convStmt->bind_param($convTypes, ...$convParams);
            $convStmt->execute();
            $convRow = $convStmt->get_result()->fetch_assoc() ?: [];
            $convStmt->close();
            $conversions = (int)($convRow['conversions'] ?? 0);
            $revenue = (float)($convRow['revenue'] ?? 0);
        }

        return [
            'views' => (int)($row['views'] ?? 0),
            'lp_clicks' => (int)($row['lp_clicks'] ?? 0),
            'conversions' => $conversions,
            'revenue' => $revenue,
            'active_campaigns' => (int)($row['active_campaigns'] ?? 0),
        ];
    }

    private function dailySummaryExists(): bool
    {
        if ($this->summaryExists !== null) {
            return $this->summaryExists;
        }
        $result = $this->db->query(
            "SELECT 1 FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'clicks_daily_summary' LIMIT 1"
        );
        $this->summaryExists = $result !== false && $result->num_rows > 0;

        return $this->summaryExists;
    }

    /**
     * @param list<array{type: 'preagg'|'raw', from: string, to: string}> $segments
     * @param list<string>|null $allowedStatuses
     * @return array{views: int, lp_clicks: int, conversions: int, revenue: float, active_campaigns: int}
     */
    private function queryOverviewTotalsBlended(array $segments, ?array $allowedStatuses): array
    {
        $scopeIds = $this->campaignIdsForScope($allowedStatuses);
        foreach ($segments as $segment) {
            if ($segment['type'] === 'preagg'
                && !TimezoneSummaryBlend::isSummaryReliable($this->db, $scopeIds, $segment['from'], $segment['to'])
            ) {
                return $this->queryOverviewTotalsFromRaw(
                    $this->blendWindowStart($segments),
                    $this->blendWindowEnd($segments),
                    $allowedStatuses
                );
            }
        }

        $parts = [];
        foreach ($segments as $segment) {
            if ($segment['type'] === 'preagg') {
                $parts[] = $this->queryOverviewTotalsFromSummary($segment['from'], $segment['to'], $allowedStatuses);
            } else {
                $parts[] = $this->queryOverviewTotalsFromRaw($segment['from'], $segment['to'], $allowedStatuses);
            }
        }

        $merged = TimezoneSummaryBlend::mergeOverviewTotals(...$parts);
        $merged['active_campaigns'] = $this->countActiveCampaignsBlended($segments, $allowedStatuses);

        return $merged;
    }

    /**
     * @param list<array{type: 'preagg'|'raw', from: string, to: string}> $segments
     */
    private function blendWindowStart(array $segments): string
    {
        $first = $segments[0];
        return $first['type'] === 'preagg' ? $first['from'] . ' 00:00:00' : $first['from'];
    }

    /**
     * @param list<array{type: 'preagg'|'raw', from: string, to: string}> $segments
     */
    private function blendWindowEnd(array $segments): string
    {
        $last = $segments[count($segments) - 1];
        return $last['type'] === 'preagg' ? $last['to'] . ' 23:59:59' : $last['to'];
    }

    /**
     * @param list<array{type: 'preagg'|'raw', from: string, to: string}> $segments
     * @param list<string>|null $allowedStatuses
     */
    private function countActiveCampaignsBlended(array $segments, ?array $allowedStatuses): int
    {
        $ids = [];
        foreach ($segments as $segment) {
            if ($segment['type'] === 'preagg') {
                foreach ($this->queryActiveCampaignIdsFromSummary($segment['from'], $segment['to'], $allowedStatuses) as $id) {
                    $ids[$id] = true;
                }
            } else {
                foreach ($this->queryActiveCampaignIdsFromRaw($segment['from'], $segment['to'], $allowedStatuses) as $id) {
                    $ids[$id] = true;
                }
            }
        }

        return count($ids);
    }

    /**
     * @param list<string>|null $allowedStatuses
     * @return list<int>
     */
    private function queryActiveCampaignIdsFromSummary(string $dateFrom, string $dateTo, ?array $allowedStatuses): array
    {
        $statusSql = '';
        $types = 'ss';
        $params = [$dateFrom, $dateTo];
        if ($allowedStatuses !== null && $allowedStatuses !== []) {
            $placeholders = implode(',', array_fill(0, count($allowedStatuses), '?'));
            $statusSql = " AND cp.status IN ({$placeholders})";
            $types .= str_repeat('s', count($allowedStatuses));
            $params = array_merge($params, $allowedStatuses);
        }

        $sql = "
            SELECT DISTINCT s.campaign_id
            FROM clicks_daily_summary s
            INNER JOIN campaigns cp ON cp.id = s.campaign_id
            WHERE s.summary_date >= ? AND s.summary_date <= ? AND s.clicks > 0
            {$statusSql}
        ";
        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            return [];
        }
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC) ?: [];
        $stmt->close();

        return array_map(static fn(array $row): int => (int)$row['campaign_id'], $rows);
    }

    /**
     * @param list<string>|null $allowedStatuses
     * @return list<int>
     */
    private function queryActiveCampaignIdsFromRaw(string $utcFrom, string $utcTo, ?array $allowedStatuses): array
    {
        $clicksTable = $this->clicksTable();
        $includedSql = $this->includedClickSql('cl', $clicksTable);
        $statusSql = '';
        $types = 'ss';
        $params = [$utcFrom, $utcTo];
        if ($allowedStatuses !== null && $allowedStatuses !== []) {
            $placeholders = implode(',', array_fill(0, count($allowedStatuses), '?'));
            $statusSql = " AND cp.status IN ({$placeholders})";
            $types .= str_repeat('s', count($allowedStatuses));
            $params = array_merge($params, $allowedStatuses);
        }

        $sql = "
            SELECT DISTINCT cl.campaign_id
            FROM {$clicksTable} cl
            INNER JOIN campaigns cp ON cp.id = cl.campaign_id
            WHERE cl.ts >= ? AND cl.ts <= ?
            {$includedSql}
            {$statusSql}
        ";
        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            return [];
        }
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC) ?: [];
        $stmt->close();

        return array_map(static fn(array $row): int => (int)$row['campaign_id'], $rows);
    }

    /**
     * @param list<array{type: 'preagg'|'raw', from: string, to: string}> $segments
     * @param list<string>|null $allowedStatuses
     * @return list<array<string, mixed>>
     */
    private function queryCampaignRowsBlended(array $segments, ?array $allowedStatuses): array
    {
        $scopeIds = $this->campaignIdsForScope($allowedStatuses);
        foreach ($segments as $segment) {
            if ($segment['type'] === 'preagg'
                && !TimezoneSummaryBlend::isSummaryReliable($this->db, $scopeIds, $segment['from'], $segment['to'])
            ) {
                return $this->queryCampaignRowsFromRaw(
                    $this->blendWindowStart($segments),
                    $this->blendWindowEnd($segments),
                    $allowedStatuses
                );
            }
        }

        $parts = [];
        foreach ($segments as $segment) {
            if ($segment['type'] === 'preagg') {
                $parts[] = $this->queryCampaignRowsFromSummary($segment['from'], $segment['to'], $allowedStatuses);
            } else {
                $parts[] = $this->queryCampaignRowsFromRaw($segment['from'], $segment['to'], $allowedStatuses);
            }
        }

        return TimezoneSummaryBlend::mergeCampaignTableRows(...$parts);
    }

    /**
     * @param list<string>|null $allowedStatuses
     * @return list<array<string, mixed>>
     */
    private function queryCampaignRowsFromSummary(string $dateFrom, string $dateTo, ?array $allowedStatuses): array
    {
        $statusSql = '';
        $types = 'ss';
        $params = [$dateFrom, $dateTo];
        if ($allowedStatuses !== null && $allowedStatuses !== []) {
            $placeholders = implode(',', array_fill(0, count($allowedStatuses), '?'));
            $statusSql = " AND cp.status IN ({$placeholders})";
            $types .= str_repeat('s', count($allowedStatuses));
            $params = array_merge($params, $allowedStatuses);
        }

        $sql = "
            SELECT
                cp.id,
                cp.name,
                cp.status,
                cp.flow_type,
                cp.traffic_source_id,
                cg.name AS campaign_group_name,
                ts.name AS traffic_source_name,
                COALESCE(SUM(s.clicks), 0) AS views,
                COALESCE(SUM(s.lp_clicks), 0) AS lp_clicks,
                COALESCE(SUM(s.direct_clicks), 0) AS direct_clicks,
                COALESCE(SUM(s.conversions), 0) AS conversions,
                " . (SchemaProbe::columnExists($this->db, 'clicks_daily_summary', 'bot_clicks')
                    ? 'COALESCE(SUM(s.bot_clicks), 0)'
                    : '0') . " AS bot_clicks,
                COALESCE(SUM(s.cost), 0) AS manual_cost,
                COALESCE(SUM(s.revenue), 0) AS revenue,
                0 AS invalid_clicks
            FROM campaigns cp
            LEFT JOIN campaign_groups cg ON cp.campaign_group_id = cg.id
            LEFT JOIN traffic_sources ts ON cp.traffic_source_id = ts.id
            LEFT JOIN clicks_daily_summary s
                ON s.campaign_id = cp.id
                AND s.summary_date >= ?
                AND s.summary_date <= ?
            WHERE 1=1 {$statusSql}
            GROUP BY cp.id, cp.name, cp.status, cp.flow_type, cp.traffic_source_id, cg.name, ts.name
            ORDER BY campaign_group_name ASC, cp.name ASC
        ";

        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            return [];
        }
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        return $rows ?: [];
    }

    /**
     * @param list<string>|null $allowedStatuses
     * @return list<array<string, mixed>>
     */
    private function queryCampaignRowsFromRaw(string $utcFrom, string $utcTo, ?array $allowedStatuses): array
    {
        // Pre-aggregate clicks by campaign_id on the indexed table, then join metadata.
        // The old COUNT(DISTINCT) + conversionsAggJoin pattern scanned for minutes on large installs.
        $statusSql = '';
        $types = 'ssss';
        $params = [$utcFrom, $utcTo, $utcFrom, $utcTo];
        if ($allowedStatuses !== null && $allowedStatuses !== []) {
            $placeholders = implode(',', array_fill(0, count($allowedStatuses), '?'));
            $statusSql = " AND cp.status IN ({$placeholders})";
            $types .= str_repeat('s', count($allowedStatuses));
            $params = array_merge($params, $allowedStatuses);
        }
        $includedSql = $this->includedClickSql('cl', 'clicks');
        $convWhere = \SimpleKuma\Tracking\ConversionStatsClassifier::conversionWhereSql('cv.event_key', $this->db);

        $sql = "
            SELECT
                cp.id,
                cp.name,
                cp.status,
                cp.flow_type,
                cp.traffic_source_id,
                cg.name AS campaign_group_name,
                ts.name AS traffic_source_name,
                COALESCE(agg.views, 0) AS views,
                COALESCE(agg.lp_clicks, 0) AS lp_clicks,
                COALESCE(agg.direct_clicks, 0) AS direct_clicks,
                COALESCE(conv.conversions, 0) AS conversions,
                COALESCE(agg.manual_cost, 0) AS manual_cost,
                COALESCE(conv.revenue, 0) AS revenue,
                0 AS invalid_clicks
            FROM campaigns cp
            LEFT JOIN campaign_groups cg ON cp.campaign_group_id = cg.id
            LEFT JOIN traffic_sources ts ON cp.traffic_source_id = ts.id
            LEFT JOIN (
                SELECT
                    cl.campaign_id,
                    COUNT(*) AS views,
                    SUM(CASE WHEN cl.lp_click = 1 AND cl.landing_page_id IS NOT NULL THEN 1 ELSE 0 END) AS lp_clicks,
                    SUM(CASE WHEN cl.lp_click = 1 AND cl.landing_page_id IS NULL THEN 1 ELSE 0 END) AS direct_clicks,
                    COALESCE(SUM(cl.cost), 0) AS manual_cost
                FROM clicks cl
                WHERE cl.ts >= ? AND cl.ts <= ?
                {$includedSql}
                GROUP BY cl.campaign_id
            ) agg ON agg.campaign_id = cp.id
            LEFT JOIN (
                SELECT
                    cl.campaign_id,
                    COUNT(*) AS conversions,
                    COALESCE(SUM({$this->conversionAmountSql('cv')}), 0) AS revenue
                FROM clicks cl
                INNER JOIN conversions cv ON cv.click_id = cl.click_id
                WHERE cl.ts >= ? AND cl.ts <= ?
                {$includedSql}
                  AND {$convWhere}
                GROUP BY cl.campaign_id
            ) conv ON conv.campaign_id = cp.id
            WHERE 1=1 {$statusSql}
            ORDER BY campaign_group_name ASC, cp.name ASC
        ";

        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            return [];
        }
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
        $stmt->close();

        return $rows ?: [];
    }

    /**
     * @param list<int> $campaignIds
     * @return array{fb: array<int, float>, ga: array<int, float>, honey: array<int, float>}
     */
    private function batchCampaignCosts(array $campaignIds, string $utcFrom, string $utcTo, string $userTimezone): array
    {
        if ($campaignIds === []) {
            return ['fb' => [], 'ga' => [], 'honey' => []];
        }

        $fbIds = [];
        $gaIds = [];
        $manualIds = [];
        $placeholders = implode(',', array_fill(0, count($campaignIds), '?'));
        $types = str_repeat('i', count($campaignIds));
        $stmt = $this->db->prepare(
            "SELECT id,
                    facebook_marketing_ad_account_id,
                    google_ads_integration_id
             FROM campaigns
             WHERE id IN ({$placeholders})"
        );
        if ($stmt !== false) {
            $stmt->bind_param($types, ...$campaignIds);
            $stmt->execute();
            $result = $stmt->get_result();
            while ($row = $result->fetch_assoc()) {
                $id = (int)$row['id'];
                $needsFb = !empty($row['facebook_marketing_ad_account_id']);
                $needsGa = !empty($row['google_ads_integration_id']);
                if ($needsFb) {
                    $fbIds[] = $id;
                } else {
                    // Pure manual + Google-only: cheap SUM(cost). FB path already includes manual.
                    $manualIds[] = $id;
                }
                if ($needsGa) {
                    $gaIds[] = $id;
                }
            }
            $stmt->close();
        } else {
            $manualIds = $campaignIds;
        }

        $fbMap = [];
        foreach ($campaignIds as $id) {
            $fbMap[$id] = 0.0;
        }

        // Manual / non-API campaigns: indexed SUM(cost) only — never the FB per-click allocator.
        if ($manualIds !== []) {
            $mph = implode(',', array_fill(0, count($manualIds), '?'));
            $mTypes = 'ss' . str_repeat('i', count($manualIds));
            $mParams = array_merge([$utcFrom, $utcTo], $manualIds);
            $includedSql = $this->includedClickSql('cl', 'clicks');
            $mStmt = $this->db->prepare(
                "SELECT campaign_id, COALESCE(SUM(cost), 0) AS total_cost
                 FROM clicks cl
                 WHERE cl.ts >= ? AND cl.ts <= ?
                   AND cl.campaign_id IN ({$mph})
                   {$includedSql}
                 GROUP BY cl.campaign_id"
            );
            if ($mStmt !== false) {
                $mStmt->bind_param($mTypes, ...$mParams);
                $mStmt->execute();
                $mRes = $mStmt->get_result();
                while ($row = $mRes->fetch_assoc()) {
                    $fbMap[(int)$row['campaign_id']] = (float)$row['total_cost'];
                }
                $mStmt->close();
            }
        }

        if ($fbIds !== []) {
            try {
                $apiFb = (new FacebookCostAggregator($this->db))
                    ->getAggregatedCostsByCampaignIds($fbIds, $utcFrom, $utcTo, $userTimezone);
                foreach ($apiFb as $cid => $amount) {
                    $fbMap[(int)$cid] = (float)$amount;
                }
            } catch (\Exception $e) {
                error_log('DashboardStatsService: batch FB cost error: ' . $e->getMessage());
            }
        }

        $gaMap = [];
        foreach ($campaignIds as $id) {
            $gaMap[$id] = 0.0;
        }
        if ($gaIds !== []) {
            try {
                $apiGa = (new GoogleAdsCostAggregator($this->db))
                    ->getGoogleAdsCostsByCampaignIds($gaIds, $utcFrom, $utcTo);
                foreach ($apiGa as $cid => $amount) {
                    $gaMap[(int)$cid] = (float)$amount;
                }
            } catch (\Exception $e) {
                error_log('DashboardStatsService: batch Google Ads cost error: ' . $e->getMessage());
            }
        }

        $honeyMap = [];
        try {
            $apiHoney = (new \SimpleKuma\Honeycomb\HoneycombCostAggregator($this->db))
                ->getCostsByCampaignIds($campaignIds, $utcFrom, $utcTo, $userTimezone);
            foreach ($apiHoney as $cid => $amount) {
                if ((float)$amount > 0) {
                    $honeyMap[(int)$cid] = (float)$amount;
                }
            }
        } catch (\Exception $e) {
            error_log('DashboardStatsService: batch Honeycomb cost error: ' . $e->getMessage());
        }

        $nbMap = [];
        try {
            $apiNb = (new \SimpleKuma\NewsBreak\NewsBreakCostAggregator($this->db))
                ->getCostsByCampaignIds($campaignIds, $utcFrom, $utcTo);
            foreach ($apiNb as $cid => $amount) {
                if ((float)$amount > 0) {
                    $nbMap[(int)$cid] = (float)$amount;
                }
            }
        } catch (\Exception $e) {
            error_log('DashboardStatsService: batch NewsBreak cost error: ' . $e->getMessage());
        }

        return ['fb' => $fbMap, 'ga' => $gaMap, 'honey' => $honeyMap, 'newsbreak' => $nbMap];
    }

    /**
     * @return array{labels: list<string>, clicks: list<int>, conversions: list<int>, revenue: list<float>}
     */
    private function chartHourly(string $utcFrom, string $utcTo, string $userTimezone, string $dateFrom): array
    {
        $labels = [];
        $clicks = array_fill(0, 24, 0);
        $conversions = array_fill(0, 24, 0);
        $revenue = array_fill(0, 24, 0.0);
        for ($h = 0; $h < 24; $h++) {
            $labels[] = sprintf('%02d:00', $h);
        }

        $offset = CampaignStatsExpressions::mysqlTimezoneOffset($userTimezone, $dateFrom);
        $includedSql = $this->includedClickSql('cl', 'clicks');

        // UTC / UTC-aligned ranges: prefer ts_hour (indexed) — CONVERT_TZ over 100k fat rows is ~1.5s+.
        $useUtcHour = ($offset === '+00:00' || strtoupper($userTimezone) === 'UTC');
        if ($useUtcHour) {
            $sql = "
                SELECT HOUR(cl.ts_hour) AS hour,
                       COUNT(*) AS clicks
                FROM clicks cl
                WHERE cl.ts >= ? AND cl.ts <= ?
                {$includedSql}
                GROUP BY HOUR(cl.ts_hour)
                ORDER BY hour ASC
            ";
            $stmt = $this->db->prepare($sql);
            if ($stmt === false) {
                return ['labels' => $labels, 'clicks' => array_values($clicks), 'conversions' => array_values($conversions), 'revenue' => array_values($revenue)];
            }
            $stmt->bind_param('ss', $utcFrom, $utcTo);
            $stmt->execute();
            $result = $stmt->get_result();
            while ($row = $result->fetch_assoc()) {
                $hour = (int)$row['hour'];
                if ($hour >= 0 && $hour <= 23) {
                    $clicks[$hour] = (int)$row['clicks'];
                }
            }
            $stmt->close();

            $convWhereHour = \SimpleKuma\Tracking\ConversionStatsClassifier::conversionWhereSql('cv.event_key', $this->db);
            $convSql = "
                SELECT HOUR(cl.ts_hour) AS hour,
                       COUNT(*) AS conversions,
                       COALESCE(SUM({$this->conversionAmountSql('cv')}), 0) AS revenue
                FROM clicks cl
                INNER JOIN conversions cv ON cv.click_id = cl.click_id
                WHERE cl.ts >= ? AND cl.ts <= ?
                {$includedSql}
                  AND {$convWhereHour}
                GROUP BY HOUR(cl.ts_hour)
            ";
            $convStmt = $this->db->prepare($convSql);
            if ($convStmt !== false) {
                $convStmt->bind_param('ss', $utcFrom, $utcTo);
                $convStmt->execute();
                $convResult = $convStmt->get_result();
                while ($row = $convResult->fetch_assoc()) {
                    $hour = (int)$row['hour'];
                    if ($hour >= 0 && $hour <= 23) {
                        $conversions[$hour] = (int)$row['conversions'];
                        $revenue[$hour] = (float)$row['revenue'];
                    }
                }
                $convStmt->close();
            }
        } else {
            // Non-UTC single day: one range scan, bucket by seconds from user-midnight UTC.
            try {
                $userTz = new \DateTimeZone($userTimezone);
                $utcTz = new \DateTimeZone('UTC');
                $dayStartLocal = new \DateTimeImmutable($dateFrom . ' 00:00:00', $userTz);
                $dayEndLocal = $dayStartLocal->modify('+1 day');
                $utcDayStart = $dayStartLocal->setTimezone($utcTz)->format('Y-m-d H:i:s');
                $utcDayEndEx = $dayEndLocal->setTimezone($utcTz)->format('Y-m-d H:i:s');
            } catch (\Exception $e) {
                return ['labels' => $labels, 'clicks' => array_values($clicks), 'conversions' => array_values($conversions), 'revenue' => array_values($revenue)];
            }

            $hourExpr = 'FLOOR(TIMESTAMPDIFF(SECOND, ?, cl.ts) / 3600)';
            $sql = "
                SELECT {$hourExpr} AS hour,
                       COUNT(*) AS clicks
                FROM clicks cl
                WHERE cl.ts >= ? AND cl.ts < ?
                {$includedSql}
                GROUP BY hour
                ORDER BY hour ASC
            ";
            $stmt = $this->db->prepare($sql);
            if ($stmt === false) {
                return ['labels' => $labels, 'clicks' => array_values($clicks), 'conversions' => array_values($conversions), 'revenue' => array_values($revenue)];
            }
            $stmt->bind_param('sss', $utcDayStart, $utcDayStart, $utcDayEndEx);
            $stmt->execute();
            $result = $stmt->get_result();
            while ($row = $result->fetch_assoc()) {
                $hour = (int) $row['hour'];
                if ($hour >= 0 && $hour <= 23) {
                    $clicks[$hour] = (int) $row['clicks'];
                }
            }
            $stmt->close();

            $convWhereHourTz = \SimpleKuma\Tracking\ConversionStatsClassifier::conversionWhereSql('cv.event_key', $this->db);
            $convSql = "
                SELECT {$hourExpr} AS hour,
                       COUNT(*) AS conversions,
                       COALESCE(SUM({$this->conversionAmountSql('cv')}), 0) AS revenue
                FROM clicks cl
                INNER JOIN conversions cv ON cv.click_id = cl.click_id
                WHERE cl.ts >= ? AND cl.ts < ?
                {$includedSql}
                  AND {$convWhereHourTz}
                GROUP BY hour
            ";
            $convStmt = $this->db->prepare($convSql);
            if ($convStmt !== false) {
                $convStmt->bind_param('sss', $utcDayStart, $utcDayStart, $utcDayEndEx);
                $convStmt->execute();
                $convResult = $convStmt->get_result();
                while ($row = $convResult->fetch_assoc()) {
                    $hour = (int) $row['hour'];
                    if ($hour >= 0 && $hour <= 23) {
                        $conversions[$hour] = (int) $row['conversions'];
                        $revenue[$hour] = (float) $row['revenue'];
                    }
                }
                $convStmt->close();
            }
        }

        return [
            'labels' => $labels,
            'clicks' => array_values($clicks),
            'conversions' => array_values($conversions),
            'revenue' => array_values($revenue),
        ];
    }

    /**
     * @return array{labels: list<string>, clicks: list<int>, conversions: list<int>, revenue: list<float>}
     */
    private function chartDaily(
        string $summaryFrom,
        string $summaryTo,
        string $dateFrom,
        string $dateTo,
        string $userTimezone,
        string $utcFrom,
        string $utcTo
    ): array {
        $labels = [];
        $clicksMap = [];
        $convMap = [];
        $revMap = [];

        try {
            $tz = new \DateTimeZone($userTimezone);
            $start = new \DateTime($dateFrom . ' 00:00:00', $tz);
            $end = new \DateTime($dateTo . ' 23:59:59', $tz);
            $endForPeriod = clone $end;
            $endForPeriod->modify('+1 day');
            $period = new \DatePeriod($start, new \DateInterval('P1D'), $endForPeriod);
            foreach ($period as $date) {
                $key = $date->format('Y-m-d');
                $labels[] = $date->format('M j');
                $clicksMap[$key] = 0;
                $convMap[$key] = 0;
                $revMap[$key] = 0.0;
            }
        } catch (\Exception $e) {
            // leave empty
        }

        // Fast path: when user calendar days align with UTC summary_date, use pre-agg
        // (avoids CONVERT_TZ over fat click rows — ~1.5s+ on 100k).
        if (
            $this->dailySummaryExists()
            && Formatter::canUseUtcSummaryDateRange($dateFrom, $dateTo, $utcFrom, $utcTo)
        ) {
            $sql = "
                SELECT s.summary_date AS day,
                       COALESCE(SUM(s.clicks), 0) AS clicks,
                       COALESCE(SUM(s.conversions), 0) AS conversions,
                       COALESCE(SUM(s.revenue), 0) AS revenue
                FROM clicks_daily_summary s
                WHERE s.summary_date >= ? AND s.summary_date <= ?
                GROUP BY s.summary_date
                ORDER BY s.summary_date ASC
            ";
            $stmt = $this->db->prepare($sql);
            if ($stmt) {
                $stmt->bind_param('ss', $summaryFrom, $summaryTo);
                $stmt->execute();
                $result = $stmt->get_result();
                while ($row = $result->fetch_assoc()) {
                    $day = (string)$row['day'];
                    if (isset($clicksMap[$day])) {
                        $clicksMap[$day] = (int)$row['clicks'];
                        $convMap[$day] = (int)$row['conversions'];
                        $revMap[$day] = (float)$row['revenue'];
                    }
                }
                $stmt->close();
            }

            return [
                'labels' => $labels,
                'clicks' => array_values($clicksMap),
                'conversions' => array_values($convMap),
                'revenue' => array_values($revMap),
            ];
        }

        // Non-UTC: one range scan with CASE day buckets (precomputed UTC windows).
        $includedSql = $this->includedClickSql('cl', 'clicks');
        $dayKeys = array_keys($clicksMap);
        if ($dayKeys === []) {
            return [
                'labels' => $labels,
                'clicks' => [],
                'conversions' => [],
                'revenue' => [],
            ];
        }

        try {
            $userTz = new \DateTimeZone($userTimezone);
            $utcTz = new \DateTimeZone('UTC');
        } catch (\Exception $e) {
            return [
                'labels' => $labels,
                'clicks' => array_values($clicksMap),
                'conversions' => array_values($convMap),
                'revenue' => array_values($revMap),
            ];
        }

        $caseParts = [];
        $bindValues = [];
        $bindTypes = '';
        foreach ($dayKeys as $dayKey) {
            $dayStart = new \DateTimeImmutable($dayKey . ' 00:00:00', $userTz);
            $dayEndExclusive = $dayStart->modify('+1 day');
            $utcStart = $dayStart->setTimezone($utcTz)->format('Y-m-d H:i:s');
            $utcEndEx = $dayEndExclusive->setTimezone($utcTz)->format('Y-m-d H:i:s');
            $caseParts[] = 'WHEN cl.ts >= ? AND cl.ts < ? THEN ?';
            $bindValues[] = $utcStart;
            $bindValues[] = $utcEndEx;
            $bindValues[] = $dayKey;
            $bindTypes .= 'sss';
        }
        $dayExpr = 'CASE ' . implode(' ', $caseParts) . ' END';
        $rangeBinds = [$utcFrom, $utcTo];
        $rangeTypes = 'ss';

        $sql = "
            SELECT {$dayExpr} AS day,
                   COUNT(*) AS clicks
            FROM clicks cl
            WHERE cl.ts >= ? AND cl.ts <= ?
            {$includedSql}
            GROUP BY day
        ";
        $stmt = $this->db->prepare($sql);
        if ($stmt) {
            $stmt->bind_param($bindTypes . $rangeTypes, ...array_merge($bindValues, $rangeBinds));
            $stmt->execute();
            $result = $stmt->get_result();
            while ($row = $result->fetch_assoc()) {
                $day = (string) ($row['day'] ?? '');
                if ($day !== '' && isset($clicksMap[$day])) {
                    $clicksMap[$day] = (int) $row['clicks'];
                }
            }
            $stmt->close();
        }

        $convWhereDay = \SimpleKuma\Tracking\ConversionStatsClassifier::conversionWhereSql('cv.event_key', $this->db);
        $convSql = "
            SELECT {$dayExpr} AS day,
                   COUNT(*) AS conversions,
                   COALESCE(SUM({$this->conversionAmountSql('cv')}), 0) AS revenue
            FROM clicks cl
            INNER JOIN conversions cv ON cv.click_id = cl.click_id
            WHERE cl.ts >= ? AND cl.ts <= ?
            {$includedSql}
              AND {$convWhereDay}
            GROUP BY day
        ";
        $convStmt = $this->db->prepare($convSql);
        if ($convStmt) {
            $convStmt->bind_param($bindTypes . $rangeTypes, ...array_merge($bindValues, $rangeBinds));
            $convStmt->execute();
            $convResult = $convStmt->get_result();
            while ($row = $convResult->fetch_assoc()) {
                $day = (string) ($row['day'] ?? '');
                if ($day !== '' && isset($convMap[$day])) {
                    $convMap[$day] = (int) $row['conversions'];
                    $revMap[$day] = (float) $row['revenue'];
                }
            }
            $convStmt->close();
        }

        return [
            'labels' => $labels,
            'clicks' => array_values($clicksMap),
            'conversions' => array_values($convMap),
            'revenue' => array_values($revMap),
        ];
    }

    private function conversionAmountSql(string $alias = 'cv'): string
    {
        return \SimpleKuma\Tracking\ConversionRevenue::amountSql($this->db, $alias);
    }
}
