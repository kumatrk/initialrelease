<?php

declare(strict_types=1);

namespace SimpleKuma\Stats;

use mysqli;
use SimpleKuma\Database\ClicksTableResolver;
use SimpleKuma\Entity\Campaign;
use SimpleKuma\Entity\TrafficSource;
use SimpleKuma\Facebook\FacebookCostAggregator;
use SimpleKuma\Facebook\MetaDeliveryStore;
use SimpleKuma\Facebook\MetaEntityStatus;
use SimpleKuma\Honeycomb\BindingStore;
use SimpleKuma\Honeycomb\HoneycombCostAggregator;
use SimpleKuma\Tracking\ConversionStatsClassifier;
use SimpleKuma\Utils\Formatter;

/**
 * Campaign Stats V2 — summary, chart, and hierarchical breakdown with accurate cost.
 */
class CampaignStatsV2Service
{
    private mysqli $db;
    private string $clicksTable;
    private CampaignStatsBreakdownService $breakdownService;
    private CampaignStatsPreAggregateReader $preAggregateReader;
    private CampaignStatsBotCounts $botCounts;
    private bool $withBots = true;

    /** @var array<array-key, int> Excluded clicks seen by the last lean breakdown scan. */
    private array $leanBots = [];

    /** @var list<string> Allowed token filter keys for the breakdown in progress. */
    private array $activeFilterKeys = [];

    /** @var array<string, array<string, mixed>> */
    private array $summaryMemo = [];

    /** Max calendar days for raw-click breakdown queries. */
    public const MAX_BREAKDOWN_DAYS = 90;

    /** Cap for one-shot Export CSV / export=1 breakdown responses. */
    public const MAX_BREAKDOWN_EXPORT_ROWS = 50000;

    public function __construct(mysqli $db)
    {
        $this->db = $db;
        $this->clicksTable = ClicksTableResolver::getStatsTable($db);
        $this->breakdownService = new CampaignStatsBreakdownService($db);
        $this->preAggregateReader = new CampaignStatsPreAggregateReader($db);
        $this->botCounts = new CampaignStatsBotCounts($db);
    }

    /** Callers that never show bots (public API, chart insights) skip that work. */
    public function withoutBotCounts(): self
    {
        $this->withBots = false;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function getSummary(
        int $campaignId,
        string $dateFrom,
        string $dateTo,
        string $timezone,
        ?CampaignStatsQueryFilters $filters = null
    ): array {
        $filters ??= new CampaignStatsQueryFilters();
        $memoKey = $campaignId . '|' . $dateFrom . '|' . $dateTo . '|' . $timezone . '|'
            . (int) $this->withBots . '|'
            . (string) $filters->trafficSourceId . '|' . (string) $filters->offerId . '|'
            . (string) $filters->landingPageId . '|' . (string) $filters->tokenParam . '|'
            . (string) $filters->tokenValue;
        if (isset($this->summaryMemo[$memoKey])) {
            return $this->summaryMemo[$memoKey];
        }
        $summary = $this->computeSummary($campaignId, $dateFrom, $dateTo, $timezone, $filters);
        $this->summaryMemo[$memoKey] = $summary;

        return $summary;
    }

    private function computeSummary(
        int $campaignId,
        string $dateFrom,
        string $dateTo,
        string $timezone,
        CampaignStatsQueryFilters $filters
    ): array {
        ReportingQueryCancel::throwIfAborted();
        $utcRange = Formatter::convertDateRangeToUTC($dateFrom, $dateTo, $timezone);
        $segments = TimezoneSummaryBlend::segments($utcRange['from'], $utcRange['to']);
        $campaign = (new Campaign($this->db))->getById($campaignId);

        if ($this->preAggregateReader->canUseSummary($filters)) {
            if (Formatter::canUseUtcSummaryDateRange($dateFrom, $dateTo, $utcRange['from'], $utcRange['to'])) {
                $summaryDateFrom = substr($utcRange['from'], 0, 10);
                $summaryDateTo = substr($utcRange['to'], 0, 10);
                if (TimezoneSummaryBlend::isSummaryReliable($this->db, [$campaignId], $summaryDateFrom, $summaryDateTo)) {
                    $preAgg = $this->preAggregateReader->querySummaryTotals(
                        $campaignId,
                        $summaryDateFrom,
                        $summaryDateTo,
                        $filters
                    );
                    // Reject Kelson-class summary (0 visitors, or bots dominating visitors).
                    if ($preAgg !== null && !TimezoneSummaryBlend::summaryVisitorTotalsSuspect($preAgg)) {
                        ReportingQueryCancel::throwIfAborted();
                        return $this->buildSummaryFromTotals(
                            $campaignId,
                            $dateFrom,
                            $dateTo,
                            $timezone,
                            $preAgg,
                            'pre_aggregate',
                            null,
                            $campaign
                        );
                    }
                }
                // UTC-aligned but summary incomplete/unreliable: lean COUNT(*) before fat joins.
                if (!$filters->requiresScopedCost() && !$filters->hasTokenFilter()) {
                    $lean = $this->queryLeanSummaryTotals(
                        $campaignId,
                        $utcRange['from'],
                        $utcRange['to'],
                        $filters
                    );
                    if ($lean !== null) {
                        ReportingQueryCancel::throwIfAborted();
                        return $this->buildSummaryFromTotals(
                            $campaignId,
                            $dateFrom,
                            $dateTo,
                            $timezone,
                            $lean,
                            'raw_clicks_cover',
                            null,
                            $campaign
                        );
                    }
                }
            } else {
                $source = TimezoneSummaryBlend::resolveSource($segments);
                if ($source !== 'raw_clicks') {
                    $blended = $this->querySummaryTotalsBlended(
                        $campaignId,
                        $segments,
                        $dateFrom,
                        $dateTo,
                        $timezone,
                        $filters
                    );
                    if ($blended !== null
                        && !TimezoneSummaryBlend::summaryVisitorTotalsSuspect($blended['totals'] ?? [])
                    ) {
                        ReportingQueryCancel::throwIfAborted();
                        return $this->buildSummaryFromTotals(
                            $campaignId,
                            $dateFrom,
                            $dateTo,
                            $timezone,
                            $blended['totals'],
                            $blended['source'],
                            null,
                            $campaign
                        );
                    }
                }

                // Single non-UTC day: no full UTC summary days to blend. Campaign-scoped
                // lean COUNT(*) stays timezone-accurate (idx_campaign_ts — not shared cover).
                if (!$filters->requiresScopedCost() && !$filters->hasTokenFilter()) {
                    $lean = $this->queryLeanSummaryTotals(
                        $campaignId,
                        $utcRange['from'],
                        $utcRange['to'],
                        $filters
                    );
                    if ($lean !== null) {
                        ReportingQueryCancel::throwIfAborted();
                        return $this->buildSummaryFromTotals(
                            $campaignId,
                            $dateFrom,
                            $dateTo,
                            $timezone,
                            $lean,
                            'raw_clicks_cover',
                            null,
                            $campaign
                        );
                    }
                }
            }
        }

        // Token / offer / landing filters cannot use daily summary. Stay on lean
        // COUNT(*) + conversions-first; never wrap visitor totals in scoped cost joins.
        if ($filters->hasActiveFilters()) {
            $this->activeFilterKeys = $this->filterableKeys($campaignId, $dateFrom, $dateTo, $timezone);
            $lean = $this->queryLeanSummaryTotals(
                $campaignId,
                $utcRange['from'],
                $utcRange['to'],
                $filters
            );
            if ($lean !== null) {
                ReportingQueryCancel::throwIfAborted();
                $costOverride = $this->filteredSummaryCostOverride(
                    $campaignId,
                    $dateFrom,
                    $dateTo,
                    $timezone,
                    $lean,
                    $campaign
                );
                $lean['bot_clicks'] = $this->filteredBotTotal(
                    $campaignId,
                    $utcRange['from'],
                    $utcRange['to'],
                    $filters,
                    $this->activeFilterKeys
                );

                return $this->buildSummaryFromTotals(
                    $campaignId,
                    $dateFrom,
                    $dateTo,
                    $timezone,
                    $lean,
                    'raw_clicks',
                    $costOverride,
                    $campaign
                );
            }
        }

        ReportingQueryCancel::throwIfAborted();
        $filterKeys = $this->filterableKeys($campaignId, $dateFrom, $dateTo, $timezone);
        $clicksTable = $this->clicksTable;
        $usePersistedFlag = StatsExclusionFlag::columnExists($this->db, $clicksTable);

        $visitors = CampaignStatsExpressions::visitorCountExpr('cl', 'ts', $usePersistedFlag);
        $lpClicks = CampaignStatsExpressions::lpClicksCountExpr('cl', 'ts', $usePersistedFlag);
        $conversions = CampaignStatsExpressions::conversionsCountExpr('cl', 'ts', $usePersistedFlag);
        $optins = CampaignStatsExpressions::optinsCountExpr('cl', 'ts', $usePersistedFlag);
        $lpValid = CampaignStatsExpressions::validClickCase('cl', 'ts', $usePersistedFlag);
        [$filterSql, $filterTypes, $filterParams] = $filters->clickFilterSql($this->db, 'cl', $filterKeys);

        $useScopedCost = $filters->requiresScopedCost();
        $scopedCost = ['joins' => '', 'fb' => '0', 'ga' => '0', 'binds' => []];
        $fbCase = $gaCase = '0';
        $fbJoins = '';
        if ($useScopedCost) {
            $scopedCost = CampaignStatsCostSql::campaignScopedCost($this->db, $clicksTable, $campaignId, $utcRange['from'], $utcRange['to']);
            $fbCase = $scopedCost['fb'];
            $gaCase = $scopedCost['ga'];
            $fbJoins = $scopedCost['joins'];
        }

        $costSelect = $useScopedCost
            ? "COALESCE(SUM(cl.cost), 0) AS manual_cost, COALESCE(SUM({$fbCase}), 0) AS fb_cost, COALESCE(SUM({$gaCase}), 0) AS ga_cost"
            : "COALESCE(SUM(cl.cost), 0) AS manual_cost";

        $sql = "
            SELECT
                {$visitors} AS visitors,
                {$lpClicks} AS lp_clicks,
                COUNT(DISTINCT CASE WHEN cl.lp_click = 1 AND cl.landing_page_id IS NULL THEN {$lpValid} ELSE NULL END) AS direct_clicks,
                {$conversions} AS conversions,
                {$optins} AS optins,
                {$costSelect},
                COALESCE(SUM(conv.revenue_sum), 0) AS revenue
            FROM {$clicksTable} cl
            INNER JOIN campaigns cp ON cl.campaign_id = cp.id
            LEFT JOIN traffic_sources ts ON cp.traffic_source_id = ts.id
            " . CampaignStatsExpressions::conversionsAggJoin('cl', $clicksTable, true, $this->db) . "
            {$fbJoins}
            WHERE cl.campaign_id = ? AND cl.ts >= ? AND cl.ts <= ?{$filterSql}
        ";

        $types = 'iss' . $filterTypes;
        $params = array_merge([$campaignId, $utcRange['from'], $utcRange['to']], $filterParams);
        if ($useScopedCost) {
            $types = str_repeat('s', count($scopedCost['binds'])) . $types;
            $params = array_merge($scopedCost['binds'], $params);
        }
        [$types, $params] = CampaignStatsExpressions::mergeConversionsAggJoinBinds(
            $campaignId,
            $utcRange['from'],
            $utcRange['to'],
            $types,
            $params
        );

        $stmt = $this->db->prepare($sql);
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc() ?: [];
        $stmt->close();

        $manualCost = (float)($row['manual_cost'] ?? 0);

        if ($useScopedCost) {
            $totalCost = $manualCost + (float)($row['fb_cost'] ?? 0) + (float)($row['ga_cost'] ?? 0);
        } else {
            // Same per-click allocator as dashboard KPI (do not use getAggregatedCost —
            // it undercounts when clicks lack both ad_id and adset_id).
            $aggregator = new FacebookCostAggregator($this->db);
            $totalFromAggregator = $aggregator->getCampaignTotalCost(
                $campaignId,
                $utcRange['from'],
                $utcRange['to'],
                $timezone
            );
            $fbCost = max(0.0, $totalFromAggregator - $manualCost);
            $gaAggregator = new \SimpleKuma\GoogleAds\GoogleAdsCostAggregator($this->db);
            $gaCost = $gaAggregator->getTotalGoogleAdsCost(
                $utcRange['from'],
                $utcRange['to'],
                (string)$campaignId
            );
            $honeyCost = (new HoneycombCostAggregator($this->db))->getCampaignTotalCost(
                $campaignId,
                $utcRange['from'],
                $utcRange['to'],
                $timezone
            );
            $nbCost = (new \SimpleKuma\NewsBreak\NewsBreakCostAggregator($this->db))->getCampaignTotalCost(
                $campaignId,
                $utcRange['from'],
                $utcRange['to']
            );
            $totalCost = $manualCost + $fbCost + $gaCost + $honeyCost + $nbCost;
        }

        return $this->buildSummaryFromTotals(
            $campaignId,
            $dateFrom,
            $dateTo,
            $timezone,
            [
                'visitors' => (int)($row['visitors'] ?? 0),
                'lp_clicks' => (int)($row['lp_clicks'] ?? 0),
                'direct_clicks' => (int)($row['direct_clicks'] ?? 0),
                'conversions' => (int)($row['conversions'] ?? 0),
                'optins' => (int)($row['optins'] ?? 0),
                'bot_clicks' => $this->filteredBotTotal($campaignId, $utcRange['from'], $utcRange['to'], $filters, $filterKeys),
                'manual_cost' => $manualCost,
                'revenue' => (float)($row['revenue'] ?? 0),
            ],
            'raw_clicks',
            $totalCost
        );
    }

    /**
     * @param array{visitors: int, lp_clicks: int, direct_clicks?: int, conversions: int, manual_cost: float, revenue: float} $totals
     * @param array<string, mixed>|null $campaign
     */
    private function buildSummaryFromTotals(
        int $campaignId,
        string $dateFrom,
        string $dateTo,
        string $timezone,
        array $totals,
        string $source,
        ?float $totalCostOverride = null,
        ?array $campaign = null
    ): array {
        $manualCost = (float)($totals['manual_cost'] ?? 0);
        if ($totalCostOverride !== null) {
            $totalCost = $totalCostOverride;
        } elseif (!$this->campaignUsesIntegratedApiCost($campaign)) {
            // Manual-cost campaigns: summary/table cost is authoritative — skip FB/GA aggregators.
            $totalCost = $manualCost;
        } else {
            $utcRange = Formatter::convertDateRangeToUTC($dateFrom, $dateTo, $timezone);
            $aggregator = new FacebookCostAggregator($this->db);
            $totalFromAggregator = $aggregator->getCampaignTotalCost(
                $campaignId,
                $utcRange['from'],
                $utcRange['to'],
                $timezone
            );
            $fbCost = max(0.0, $totalFromAggregator - $manualCost);
            $gaAggregator = new \SimpleKuma\GoogleAds\GoogleAdsCostAggregator($this->db);
            $gaCost = $gaAggregator->getTotalGoogleAdsCost(
                $utcRange['from'],
                $utcRange['to'],
                (string)$campaignId
            );
            $honeyCost = (new HoneycombCostAggregator($this->db))->getCampaignTotalCost(
                $campaignId,
                $utcRange['from'],
                $utcRange['to'],
                $timezone
            );
            $nbCost = (new \SimpleKuma\NewsBreak\NewsBreakCostAggregator($this->db))->getCampaignTotalCost(
                $campaignId,
                $utcRange['from'],
                $utcRange['to']
            );
            $totalCost = $manualCost + $fbCost + $gaCost + $honeyCost + $nbCost;
        }

        $visitorsCount = (int)($totals['visitors'] ?? 0);
        $lpClicksCount = (int)($totals['lp_clicks'] ?? 0);
        $directClicksCount = (int)($totals['direct_clicks'] ?? 0);
        $conversionsCount = (int)($totals['conversions'] ?? 0);
        $optinsCount = (int)($totals['optins'] ?? 0);
        // After routing: reliability checks above keep reading stored bot_clicks.
        $botClicksCount = (int)($totals['bot_clicks'] ?? 0);
        if ($this->withBots && $source !== 'raw_clicks') {
            $botRange = Formatter::convertDateRangeToUTC($dateFrom, $dateTo, $timezone);
            $botClicksCount = $source === 'raw_clicks_cover'
                ? ($this->botCounts->total([$campaignId], $botRange['from'], $botRange['to']) ?? $botClicksCount)
                : $this->botCounts->summaryTotal([$campaignId], $botRange['from'], $botRange['to'], $botClicksCount);
        }
        $revenue = (float)($totals['revenue'] ?? 0);
        $profit = $revenue - $totalCost;
        $roi = $totalCost > 0 ? (($revenue - $totalCost) / $totalCost) * 100 : 0.0;
        $cr = $visitorsCount > 0 ? ($conversionsCount / $visitorsCount) * 100 : 0.0;
        // CTR is landing-page CTR only (exclude DTO "direct" from the rate)
        $ctr = $visitorsCount > 0 ? ($lpClicksCount / $visitorsCount) * 100 : 0.0;
        $totalTraffic = $visitorsCount + $botClicksCount;
        $botPct = $totalTraffic > 0 ? ($botClicksCount / $totalTraffic) * 100 : 0.0;

        return [
            'campaign_id' => $campaignId,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'timezone' => $timezone,
            'visitors' => $visitorsCount,
            // Match campaign list: Clicks = LP CTA + direct-to-offer
            'clicks' => $lpClicksCount + $directClicksCount,
            'lp_clicks' => $lpClicksCount,
            'direct_clicks' => $directClicksCount,
            'conversions' => $conversionsCount,
            'optins' => $optinsCount,
            'bot_clicks' => $botClicksCount,
            'bot_pct' => round($botPct, 2),
            'conversion_rate' => round($cr, 2),
            'ctr' => round($ctr, 2),
            'cost' => round($totalCost, 4),
            'revenue' => round($revenue, 4),
            'profit' => round($profit, 4),
            'roi' => round($roi, 2),
            'source' => $source,
        ];
    }

    /**
     * @param list<array{type: 'preagg'|'raw', from: string, to: string}> $segments
     * @return array{totals: array{visitors: int, lp_clicks: int, conversions: int, manual_cost: float, revenue: float}, source: string}|null
     */
    private function querySummaryTotalsBlended(
        int $campaignId,
        array $segments,
        string $dateFrom,
        string $dateTo,
        string $timezone,
        CampaignStatsQueryFilters $filters
    ): ?array {
        foreach ($segments as $segment) {
            if ($segment['type'] === 'preagg'
                && !TimezoneSummaryBlend::isSummaryReliable($this->db, [$campaignId], $segment['from'], $segment['to'])
            ) {
                // Incomplete daily summary — caller falls through to full raw path
                return null;
            }
        }

        $totals = [
            'visitors' => 0,
            'lp_clicks' => 0,
            'direct_clicks' => 0,
            'conversions' => 0,
            'optins' => 0,
            'bot_clicks' => 0,
            'manual_cost' => 0.0,
            'revenue' => 0.0,
        ];

        foreach ($segments as $segment) {
            if ($segment['type'] === 'preagg') {
                $part = $this->preAggregateReader->querySummaryTotals(
                    $campaignId,
                    $segment['from'],
                    $segment['to'],
                    $filters
                );
                if ($part === null) {
                    return null;
                }
            } else {
                $part = $this->querySummaryRawWindow(
                    $campaignId,
                    $segment['from'],
                    $segment['to'],
                    $dateFrom,
                    $dateTo,
                    $timezone,
                    $filters
                );
            }
            $totals['visitors'] += (int)($part['visitors'] ?? 0);
            $totals['lp_clicks'] += (int)($part['lp_clicks'] ?? 0);
            $totals['direct_clicks'] += (int)($part['direct_clicks'] ?? 0);
            $totals['conversions'] += (int)($part['conversions'] ?? 0);
            $totals['optins'] += (int)($part['optins'] ?? 0);
            $totals['bot_clicks'] += (int)($part['bot_clicks'] ?? 0);
            $totals['manual_cost'] += (float)($part['manual_cost'] ?? 0);
            $totals['revenue'] += (float)($part['revenue'] ?? 0);
        }

        return [
            'totals' => $totals,
            'source' => TimezoneSummaryBlend::resolveSource($segments),
        ];
    }

    /**
     * @return array{visitors: int, lp_clicks: int, conversions: int, manual_cost: float, revenue: float}
     */
    private function querySummaryRawWindow(
        int $campaignId,
        string $utcFrom,
        string $utcTo,
        string $dateFrom,
        string $dateTo,
        string $timezone,
        CampaignStatsQueryFilters $filters
    ): array {
        // Non-UTC hybrid edges must stay timezone-accurate without conversionsAggJoin.
        // A 29k partial-day edge with that join was ~10s and made filtered Last 7
        // KPI + Breakdown miss the 20s reporting timeout.
        $this->activeFilterKeys = $this->filterableKeys($campaignId, $dateFrom, $dateTo, $timezone);
        $lean = $this->queryLeanSummaryTotals($campaignId, $utcFrom, $utcTo, $filters);
        if ($lean !== null) {
            return [
                'visitors' => (int) ($lean['visitors'] ?? 0),
                'lp_clicks' => (int) ($lean['lp_clicks'] ?? 0),
                'direct_clicks' => (int) ($lean['direct_clicks'] ?? 0),
                'conversions' => (int) ($lean['conversions'] ?? 0),
                'optins' => (int) ($lean['optins'] ?? 0),
                // Keep the pre-overlay value for the reliability check on blended totals.
                'bot_clicks' => 0,
                'manual_cost' => (float) ($lean['manual_cost'] ?? 0),
                'revenue' => (float) ($lean['revenue'] ?? 0),
            ];
        }

        $filterKeys = $this->activeFilterKeys;
        $clicksTable = $this->clicksTable;
        $usePersistedFlag = StatsExclusionFlag::columnExists($this->db, $clicksTable);
        $visitors = CampaignStatsExpressions::visitorCountExpr('cl', 'ts', $usePersistedFlag);
        $lpClicks = CampaignStatsExpressions::lpClicksCountExpr('cl', 'ts', $usePersistedFlag);
        $conversions = CampaignStatsExpressions::conversionsCountExpr('cl', 'ts', $usePersistedFlag);
        $optins = CampaignStatsExpressions::optinsCountExpr('cl', 'ts', $usePersistedFlag);
        $lpValid = CampaignStatsExpressions::validClickCase('cl', 'ts', $usePersistedFlag);
        [$filterSql, $filterTypes, $filterParams] = $filters->clickFilterSql($this->db, 'cl', $filterKeys);

        $sql = "
            SELECT
                {$visitors} AS visitors,
                {$lpClicks} AS lp_clicks,
                COUNT(DISTINCT CASE WHEN cl.lp_click = 1 AND cl.landing_page_id IS NULL THEN {$lpValid} ELSE NULL END) AS direct_clicks,
                {$conversions} AS conversions,
                {$optins} AS optins,
                COALESCE(SUM(cl.cost), 0) AS manual_cost,
                COALESCE(SUM(conv.revenue_sum), 0) AS revenue
            FROM {$clicksTable} cl
            INNER JOIN campaigns cp ON cl.campaign_id = cp.id
            LEFT JOIN traffic_sources ts ON cp.traffic_source_id = ts.id
            " . CampaignStatsExpressions::conversionsAggJoin('cl', $clicksTable, true, $this->db) . "
            WHERE cl.campaign_id = ? AND cl.ts >= ? AND cl.ts <= ?{$filterSql}
        ";

        $types = 'iss' . $filterTypes;
        $params = array_merge([$campaignId, $utcFrom, $utcTo], $filterParams);
        [$types, $params] = CampaignStatsExpressions::mergeConversionsAggJoinBinds(
            $campaignId,
            $utcFrom,
            $utcTo,
            $types,
            $params
        );
        $stmt = $this->db->prepare($sql);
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
            // Keep the pre-overlay value for the reliability check on blended totals.
            'bot_clicks' => 0,
            'manual_cost' => (float)($row['manual_cost'] ?? 0),
            'revenue' => (float)($row['revenue'] ?? 0),
        ];
    }

    /**
     * True when campaign cost may include Facebook/Google API spend (not in daily summary cost).
     *
     * @param array<string, mixed>|null $campaign
     */
    private function campaignUsesIntegratedApiCost(?array $campaign): bool
    {
        if ($campaign === null) {
            return true;
        }
        if (!empty($campaign['facebook_marketing_ad_account_id'])
            || !empty($campaign['facebook_marketing_integration_id'])
            || !empty($campaign['google_ads_integration_id'])
        ) {
            return true;
        }

        $campaignId = (int)($campaign['id'] ?? 0);
        if ($campaignId > 0 && (new BindingStore($this->db))->campaignHasBinding($campaignId)) {
            return true;
        }

        $tsId = (int)($campaign['traffic_source_id'] ?? 0);
        if ($tsId < 1) {
            return false;
        }
        $ts = (new TrafficSource($this->db))->getById($tsId);
        if ($ts === null) {
            return false;
        }

        return ($ts['cost_tracking_method'] ?? '') === 'integrated_api';
    }

    /**
     * Attempt summary/token pre-agg breakdown when safe.
     * Meta/Google API-cost campaigns may use pre-agg for unfiltered L0 rows;
     * Meta spend is overlaid from hourly cost tables (no per-click scan).
     * Supports offer/landing parent drill-downs on clicks_daily_summary.
     * Date dimension only when user calendar aligns with UTC summary days.
     *
     * @param list<array{dimension: string, value: string}> $parentPath
     * @param list<string> $filterKeys
     * @param array<string, mixed>|null $campaign
     * @return list<array<string, mixed>>|null
     */
    private function tryPreAggregateBreakdownRows(
        int $campaignId,
        string $groupBy,
        string $dateFrom,
        string $dateTo,
        string $userTimezone,
        string $utcFrom,
        string $utcTo,
        array $parentPath,
        CampaignStatsQueryFilters $filters,
        array $filterKeys,
        ?array $campaign
    ): ?array {
        if (!$this->preAggregateReader->canUseBreakdown($groupBy, $parentPath, $filters)) {
            return null;
        }

        $apiCost = $this->campaignUsesIntegratedApiCost($campaign);
        // Filtered expands still need scoped per-click cost allocation.
        // Token↔hour nests stay on hourly pre-agg + Meta overlay (no scoped joins).
        $tokenHourlyNest = $this->isTokenHourlyBreakdownNest($groupBy, $parentPath);
        if ($apiCost && $filters->requiresScopedCost()) {
            return null;
        }
        if ($apiCost && $parentPath !== [] && !$tokenHourlyNest) {
            return null;
        }

        $utcAligned = Formatter::canUseUtcSummaryDateRange($dateFrom, $dateTo, $utcFrom, $utcTo);

        // summary_date / UTC hour — never map onto non-UTC calendar labels for these dims.
        if (in_array($groupBy, ['date', 'week', 'day_of_week', 'hour'], true) && !$utcAligned) {
            return null;
        }
        if ($tokenHourlyNest && !$utcAligned) {
            return null;
        }

        $rows = null;
        if ($utcAligned) {
            $summaryDateFrom = substr($utcFrom, 0, 10);
            $summaryDateTo = substr($utcTo, 0, 10);
            if (!TimezoneSummaryBlend::isSummaryReliable($this->db, [$campaignId], $summaryDateFrom, $summaryDateTo)) {
                return null;
            }

            $rows = $this->preAggregateReader->queryBreakdownRows(
                $campaignId,
                $groupBy,
                $summaryDateFrom,
                $summaryDateTo,
                $parentPath,
                $filters
            );
            // Empty token daily is missing pre-agg, not zero traffic. Lean GROUP BY
            // still has the click values (source / ad_id / campaign_id on PERF seed).
            if ($rows === [] && $this->isTokenBreakdownDimension($groupBy)) {
                return null;
            }
        } elseif ($parentPath === [] && $this->isTokenBreakdownDimension($groupBy)) {
            // Token daily is already one row per name. A non-UTC "today" must not
            // replace those costs with a visitor share of the campaign total.
            $rows = $this->preAggregateReader->queryBreakdownRows(
                $campaignId,
                $groupBy,
                $dateFrom,
                $dateTo,
                $parentPath,
                $filters
            );
            if ($rows === null || $rows === []) {
                return null;
            }
        } else {
            $segments = TimezoneSummaryBlend::segments($utcFrom, $utcTo);
            // Edges-only non-UTC windows have no full UTC summary days — fall through to
            // lean covering-index raw (timezone-accurate). Do not expand to UTC summary
            // dates (that over-counts PT "today" by including adjacent calendar hours).
            if (TimezoneSummaryBlend::resolveSource($segments) === 'raw_clicks') {
                return null;
            }

            $rows = $this->queryBreakdownRowsBlended(
                $campaignId,
                $groupBy,
                $segments,
                $dateFrom,
                $dateTo,
                $userTimezone,
                $parentPath,
                $filters,
                $filterKeys,
                $campaign
            );
        }

        if ($rows === null) {
            return null;
        }
        $isTokenGrain = $tokenHourlyNest || $this->isTokenBreakdownDimension($groupBy);
        if ($rows === []) {
            if (!$this->withBots) {
                return $rows;
            }
            if ($isTokenGrain) {
                $tokenDim = $groupBy === 'hour' ? (string) ($parentPath[0]['dimension'] ?? '') : $groupBy;
                if ($this->botCounts->isUnaggregatedToken($tokenDim)) {
                    return $rows;
                }
            }

            return $this->overlayPreAggregateBots($rows, $campaignId, $groupBy, $dateFrom, $userTimezone, $utcFrom, $utcTo, $parentPath, $filters, $utcAligned);
        }

        if ($apiCost) {
            $rows = $this->overlayMappedMetaCostsOnBreakdownRows(
                $campaignId,
                $groupBy,
                $rows,
                $utcFrom,
                $utcTo,
                $campaign,
                $parentPath,
                CampaignStatsExpressions::mysqlTimezoneOffset($userTimezone, $dateFrom)
            );
        }

        return $this->overlayPreAggregateBots($rows, $campaignId, $groupBy, $dateFrom, $userTimezone, $utcFrom, $utcTo, $parentPath, $filters, $utcAligned);
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<array{dimension: string, value: string}> $parentPath
     * @return list<array<string, mixed>>
     */
    private function overlayPreAggregateBots(
        array $rows,
        int $campaignId,
        string $groupBy,
        string $dateFrom,
        string $userTimezone,
        string $utcFrom,
        string $utcTo,
        array $parentPath,
        CampaignStatsQueryFilters $filters,
        bool $utcAligned
    ): array {
        if (!$this->withBots) {
            return $rows;
        }
        $tokenDim = $this->isTokenHourlyBreakdownNest($groupBy, $parentPath) && $groupBy === 'hour'
            ? (string) ($parentPath[0]['dimension'] ?? '')
            : $groupBy;
        if ($this->isTokenBreakdownDimension($tokenDim) && $this->botCounts->isUnaggregatedToken($tokenDim)) {
            return $rows;
        }
        $offset = $utcAligned ? '+00:00' : CampaignStatsExpressions::mysqlTimezoneOffset($userTimezone, $dateFrom);
        [$where, $types, $params] = $this->botScopeSql($parentPath, $offset);

        return $this->botCounts->overlayRows(
            $rows,
            [$campaignId],
            $utcFrom,
            $utcTo,
            [$groupBy],
            [$this->preAggregateBotExpr($groupBy, $offset)],
            $where,
            $types,
            $params,
            fn (string $from, string $to): ?array => $this->preAggregateReader->queryBreakdownRows($campaignId, $groupBy, $from, $to, $parentPath, $filters),
            false,
            fn (string $from, string $to): ?array => $this->preAggregateReader->queryStoredBotsByDay($campaignId, $groupBy, $from, $to, $parentPath)
        );
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<string> $dimensions
     * @return list<array<string, mixed>>
     */
    private function overlayFlatPreAggregateBots(
        array $rows,
        int $campaignId,
        array $dimensions,
        string $utcFrom,
        string $utcTo,
        CampaignStatsQueryFilters $filters,
        bool $tokenGrain
    ): array {
        if (!$this->withBots) {
            return $rows;
        }
        $exprs = [];
        $grainDim = 'date';
        foreach ($dimensions as $dim) {
            $exprs[] = $this->preAggregateBotExpr($dim, '+00:00');
            if ($tokenGrain && $this->isTokenBreakdownDimension($dim)) {
                $grainDim = $dim;
            }
        }
        if ($tokenGrain) {
            if ($this->botCounts->isUnaggregatedToken($grainDim)) {
                return $rows;
            }
            if ($rows === [] && !$this->botCounts->count([$campaignId], $utcFrom, $utcTo, '')) {
                return $rows;
            }
        }
        $reader = $this->preAggregateReader;

        return $this->botCounts->overlayRows(
            $rows,
            [$campaignId],
            $utcFrom,
            $utcTo,
            $dimensions,
            $exprs,
            '',
            '',
            [],
            static fn (string $from, string $to): ?array => $tokenGrain
                ? $reader->queryFlatTokenDailyBreakdown($campaignId, $dimensions, $from, $to, $filters)
                : $reader->queryFlatDailySummaryBreakdown($campaignId, $dimensions, $from, $to, $filters),
            true,
            static fn (string $from, string $to): ?array => $reader->queryStoredBotsByDay($campaignId, $grainDim, $from, $to)
        );
    }

    private function preAggregateBotExpr(string $dim, string $offset): string
    {
        return $this->isTokenBreakdownDimension($dim)
            ? CampaignStatsBotCounts::tokenExpr($dim)
            : CampaignStatsExpressions::groupKeyParts($dim, $offset)['expr'];
    }

    /**
     * Parent filter for bots under summary-served rows.
     *
     * @param list<array{dimension: string, value: string}> $parentPath
     * @return array{0: string, 1: string, 2: list<mixed>}
     */
    private function botScopeSql(array $parentPath, string $offset): array
    {
        if (count($parentPath) === 1) {
            $dim = (string) ($parentPath[0]['dimension'] ?? '');
            if ($dim !== '' && $this->isTokenBreakdownDimension($dim)) {
                return [' AND (' . CampaignStatsBotCounts::tokenExpr($dim) . ') = ?', 's', [trim((string) ($parentPath[0]['value'] ?? ''))]];
            }
        }
        [$sql, $params, $types] = $this->buildParentFilterSql($parentPath, $offset);

        return [$sql, $types, $params];
    }

    /**
     * @param list<string> $filterKeys
     */
    private function filteredBotTotal(int $campaignId, string $utcFrom, string $utcTo, CampaignStatsQueryFilters $filters, array $filterKeys): int
    {
        if (!$this->withBots) {
            return 0;
        }
        [$where, $types, $params] = $filters->clickFilterSql($this->db, 'cl', $filterKeys, false);

        return $this->botCounts->count([$campaignId], $utcFrom, $utcTo, $where, $types, $params, $this->clicksTable !== 'clicks') ?? 0;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @param list<string> $dims
     * @param array<array-key, int> $counts
     * @return list<array<string, mixed>>
     */
    private function applyRawBots(array $rows, array $counts, array $dims, bool $flat = false): array
    {
        if (!$this->withBots || $counts === []) {
            return $rows;
        }

        return $this->botCounts->apply($rows, $counts, $dims, $flat);
    }

    /**
     * @param list<array{dimension: string, value: string}> $parentPath
     */
    private function isTokenBreakdownDimension(string $groupBy): bool
    {
        return !in_array($groupBy, ['offer', 'landing', 'date', 'week', 'day_of_week', 'hour'], true);
    }

    private function isTokenHourlyBreakdownNest(string $groupBy, array $parentPath): bool
    {
        if (count($parentPath) !== 1) {
            return false;
        }
        $parentDim = (string)($parentPath[0]['dimension'] ?? '');
        $isToken = static function (string $dim): bool {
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
        };

        return ($groupBy === 'hour' && $isToken($parentDim))
            || ($parentDim === 'hour' && $isToken($groupBy));
    }

    /**
     * Replace pre-agg (usually $0) cost with Meta hourly spend for ad/adset dimensions.
     * Other dimensions get visitor-proportional share of campaign Meta total.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed>|null $campaign
     * @return list<array<string, mixed>>
     */
    private function overlayMappedMetaCostsOnBreakdownRows(
        int $campaignId,
        string $groupBy,
        array $rows,
        string $utcFrom,
        string $utcTo,
        ?array $campaign,
        array $parentPath = [],
        string $timezoneOffset = '+00:00'
    ): array {
        $dim = CampaignStatsExpressions::unwrapDimensionKey($groupBy);
        $aggregator = new FacebookCostAggregator($this->db);
        $campaignTotal = $aggregator->getCampaignTotalCost($campaignId, $utcFrom, $utcTo, null);
        $manual = 0.0;
        foreach ($rows as $row) {
            $manual += (float) ($row['cost'] ?? 0);
        }
        $fbTotal = max(0.0, $campaignTotal - $manual);

        // Nested under Ad Set / Ad: allocate that parent's mapped Meta spend, not campaign total.
        $parentPool = $this->parentMappedMetaSpendPool($campaignId, $parentPath, $utcFrom, $utcTo, $campaign);
        if ($parentPool === null && $parentPath !== []) {
            // Country / language / device / token parents have no mapped Meta grain.
            // Keep nest cost on the parent's visitor share so children cannot sum to campaign spend.
            $parentPool = $this->parentVisitorShareMetaPool(
                $campaignId,
                $parentPath,
                $utcFrom,
                $utcTo,
                $campaignTotal,
                $timezoneOffset
            );
        }
        if ($parentPool !== null) {
            $fbTotal = max(0.0, $parentPool);
        }

        if ($fbTotal <= 0) {
            return $rows;
        }

        $parentDim = $parentPath !== []
            ? CampaignStatsExpressions::unwrapDimensionKey((string) ($parentPath[count($parentPath) - 1]['dimension'] ?? ''))
            : '';
        $mapSpendByName = ($dim === 'adset_name' || $dim === 'ad_name')
            && ($parentPath === [] || $parentDim === 'adset_name' || $parentDim === 'ad_name');
        if ($mapSpendByName) {
            $byName = $this->mappedMetaSpendByDimensionName($campaignId, $dim, $utcFrom, $utcTo, $campaign);
            if ($byName !== []) {
                foreach ($rows as &$row) {
                    $key = (string) ($row['group'] ?? $row['group_key'] ?? '');
                    $fb = (float) ($byName[$key] ?? 0);
                    $row['cost'] = round((float) ($row['cost'] ?? 0) + $fb, 4);
                    $rev = (float) ($row['revenue'] ?? 0);
                    $cost = (float) $row['cost'];
                    $row['profit'] = round($rev - $cost, 4);
                    $row['roi'] = $cost > 0 ? round((($rev - $cost) / $cost) * 100, 2) : 0.0;
                }
                unset($row);

                return $rows;
            }
        }

        $visitorSum = 0;
        foreach ($rows as $row) {
            $visitorSum += (int) ($row['clicks'] ?? $row['visitors'] ?? 0);
        }
        if ($visitorSum <= 0) {
            return $rows;
        }
        foreach ($rows as &$row) {
            $share = ((int) ($row['clicks'] ?? $row['visitors'] ?? 0)) / $visitorSum;
            $row['cost'] = round((float) ($row['cost'] ?? 0) + ($fbTotal * $share), 4);
            $rev = (float) ($row['revenue'] ?? 0);
            $cost = (float) $row['cost'];
            $row['profit'] = round($rev - $cost, 4);
            $row['roi'] = $cost > 0 ? round((($rev - $cost) / $cost) * 100, 2) : 0.0;
        }
        unset($row);

        return $rows;
    }

    /**
     * When drilling under adset_name / ad_name, Meta pool is that parent's mapped spend.
     *
     * @param list<array{dimension: string, value: string}> $parentPath
     * @param array<string, mixed>|null $campaign
     */
    private function parentMappedMetaSpendPool(
        int $campaignId,
        array $parentPath,
        string $utcFrom,
        string $utcTo,
        ?array $campaign
    ): ?float {
        if ($parentPath === []) {
            return null;
        }
        $last = $parentPath[count($parentPath) - 1];
        $dim = CampaignStatsExpressions::unwrapDimensionKey((string) ($last['dimension'] ?? ''));
        if ($dim !== 'adset_name' && $dim !== 'ad_name') {
            return null;
        }
        $name = (string) ($last['value'] ?? '');
        if ($name === '') {
            return null;
        }
        $byName = $this->mappedMetaSpendByDimensionName($campaignId, $dim, $utcFrom, $utcTo, $campaign);

        return isset($byName[$name]) ? (float) $byName[$name] : 0.0;
    }

    /**
     * Meta pool for a non-ad nest (country / language / device / token parent).
     *
     * @param list<array{dimension: string, value: string}> $parentPath
     */
    private function parentVisitorShareMetaPool(
        int $campaignId,
        array $parentPath,
        string $utcFrom,
        string $utcTo,
        float $campaignTotal,
        string $timezoneOffset = '+00:00'
    ): ?float {
        if ($parentPath === [] || $campaignTotal <= 0) {
            return null;
        }
        $filters = new CampaignStatsQueryFilters();
        $parentVisitors = $this->queryLeanParentVisitorCount(
            $campaignId,
            $utcFrom,
            $utcTo,
            $filters,
            $parentPath,
            $timezoneOffset
        );
        $all = $this->queryLeanSummaryTotals($campaignId, $utcFrom, $utcTo, $filters, []);
        if ($parentVisitors === null || $all === null) {
            return 0.0;
        }
        $allVisitors = (int) ($all['visitors'] ?? 0);
        if ($allVisitors <= 0) {
            return 0.0;
        }

        return $campaignTotal * ($parentVisitors / $allVisitors);
    }

    /**
     * @param array<string, mixed>|null $campaign
     * @return array<string, float> dimension name => spend
     */
    private function mappedMetaSpendByDimensionName(
        int $campaignId,
        string $dim,
        string $utcFrom,
        string $utcTo,
        ?array $campaign
    ): array {
        if ($campaign === null || empty($campaign['facebook_marketing_campaign_id'])) {
            return [];
        }

        $adAccountRowId = (int) ($campaign['facebook_marketing_ad_account_id'] ?? 0);
        $stmt = $this->db->prepare(
            'SELECT meta_campaign_id FROM facebook_marketing_campaigns WHERE id = ? LIMIT 1'
        );
        if ($stmt === false) {
            return [];
        }
        $fmcId = (int) $campaign['facebook_marketing_campaign_id'];
        $stmt->bind_param('i', $fmcId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row || empty($row['meta_campaign_id'])) {
            return [];
        }
        $metaCampaignId = (string) $row['meta_campaign_id'];

        $integrationId = null;
        if ($adAccountRowId > 0) {
            $s = $this->db->prepare(
                'SELECT facebook_marketing_integration_id FROM facebook_marketing_ad_accounts WHERE id = ? LIMIT 1'
            );
            if ($s !== false) {
                $s->bind_param('i', $adAccountRowId);
                $s->execute();
                $ar = $s->get_result()->fetch_assoc();
                $s->close();
                if ($ar && $ar['facebook_marketing_integration_id'] !== null) {
                    $integrationId = (int) $ar['facebook_marketing_integration_id'];
                }
            }
        }

        $dateFromDay = substr($utcFrom, 0, 10);
        $dateToDay = substr($utcTo, 0, 10);
        $dateFromHour = (int) substr($utcFrom, 11, 2);
        $dateToHour = (int) substr($utcTo, 11, 2);
        $idCol = $dim === 'ad_name' ? 'ad_id' : 'adset_id';
        $nameCol = $dim === 'ad_name' ? 'ad_name_value' : 'adset_name_value';
        $accountSql = ($integrationId !== null && $integrationId > 0) ? ' AND a.ad_account_id = ?' : '';

        if ($dim === 'ad_name') {
            $sql = "
                SELECT a.ad_id AS entity_id, COALESCE(SUM(a.delta_spend), 0) AS spend
                FROM ad_hourly_costs a
                INNER JOIN facebook_adset_campaign_map facm
                    ON facm.adset_id = a.adset_id
                    AND facm.meta_campaign_id = ?
                    AND facm.facebook_marketing_ad_account_id = ?
                WHERE (a.date > ? OR (a.date = ? AND a.hour >= ?))
                  AND (a.date < ? OR (a.date = ? AND a.hour <= ?))
                  {$accountSql}
                GROUP BY a.ad_id
            ";
        } else {
            $sql = "
                SELECT entity_id, SUM(spend) AS spend FROM (
                    SELECT a.adset_id AS entity_id, SUM(a.delta_spend) AS spend
                    FROM ad_hourly_costs a
                    INNER JOIN facebook_adset_campaign_map facm
                        ON facm.adset_id = a.adset_id
                        AND facm.meta_campaign_id = ?
                        AND facm.facebook_marketing_ad_account_id = ?
                    WHERE (a.date > ? OR (a.date = ? AND a.hour >= ?))
                      AND (a.date < ? OR (a.date = ? AND a.hour <= ?))
                      {$accountSql}
                    GROUP BY a.adset_id
                    UNION ALL
                    SELECT as_cost.adset_id AS entity_id, SUM(as_cost.delta_spend) AS spend
                    FROM adset_hourly_costs as_cost
                    INNER JOIN facebook_adset_campaign_map facm
                        ON facm.adset_id = as_cost.adset_id
                        AND facm.meta_campaign_id = ?
                        AND facm.facebook_marketing_ad_account_id = ?
                    WHERE (as_cost.date > ? OR (as_cost.date = ? AND as_cost.hour >= ?))
                      AND (as_cost.date < ? OR (as_cost.date = ? AND as_cost.hour <= ?))
                      " . (($integrationId !== null && $integrationId > 0) ? ' AND as_cost.ad_account_id = ?' : '') . "
                      AND NOT EXISTS (
                        SELECT 1 FROM ad_hourly_costs a
                        WHERE a.adset_id = as_cost.adset_id
                          AND a.date = as_cost.date
                          AND a.hour = as_cost.hour
                          " . (($integrationId !== null && $integrationId > 0) ? ' AND a.ad_account_id = as_cost.ad_account_id' : '') . "
                      )
                    GROUP BY as_cost.adset_id
                ) x
                GROUP BY entity_id
            ";
        }

        $types = 'sississi';
        $params = [
            $metaCampaignId,
            $adAccountRowId,
            $dateFromDay,
            $dateFromDay,
            $dateFromHour,
            $dateToDay,
            $dateToDay,
            $dateToHour,
        ];
        if ($integrationId !== null && $integrationId > 0) {
            $types .= 'i';
            $params[] = $integrationId;
        }
        if ($dim === 'adset_name') {
            $types .= 'sississi';
            $params = array_merge($params, [
                $metaCampaignId,
                $adAccountRowId,
                $dateFromDay,
                $dateFromDay,
                $dateFromHour,
                $dateToDay,
                $dateToDay,
                $dateToHour,
            ]);
            if ($integrationId !== null && $integrationId > 0) {
                $types .= 'i';
                $params[] = $integrationId;
            }
        }

        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            return [];
        }
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $res = $stmt->get_result();
        $spendById = [];
        while ($r = $res->fetch_assoc()) {
            $spendById[(int) $r['entity_id']] = (float) $r['spend'];
        }
        $stmt->close();
        if ($spendById === []) {
            return [];
        }

        $out = [];
        foreach ($spendById as $entityId => $spend) {
            $q = $this->db->prepare(
                "SELECT {$nameCol} AS n FROM clicks
                 WHERE campaign_id = ? AND {$idCol} = ? AND {$nameCol} IS NOT NULL AND {$nameCol} != ''
                 LIMIT 1"
            );
            if ($q === false) {
                continue;
            }
            $q->bind_param('ii', $campaignId, $entityId);
            $q->execute();
            $nr = $q->get_result()->fetch_assoc();
            $q->close();
            $name = trim((string) ($nr['n'] ?? ''));
            if ($name === '') {
                $name = (string) $entityId;
            }
            $out[$name] = ($out[$name] ?? 0.0) + $spend;
        }

        return $out;
    }

    /**
     * @param list<array{type: 'preagg'|'raw', from: string, to: string}> $segments
     * @param list<array{dimension: string, value: string}> $parentPath
     * @param list<string> $filterKeys
     * @param array<string, mixed>|null $campaign
     * @return list<array<string, mixed>>|null
     */
    private function queryBreakdownRowsBlended(
        int $campaignId,
        string $groupBy,
        array $segments,
        string $dateFrom,
        string $dateTo,
        string $userTimezone,
        array $parentPath,
        CampaignStatsQueryFilters $filters,
        array $filterKeys,
        ?array $campaign = null
    ): ?array {
        foreach ($segments as $segment) {
            if ($segment['type'] === 'preagg'
                && !TimezoneSummaryBlend::isSummaryReliable($this->db, [$campaignId], $segment['from'], $segment['to'])
            ) {
                return null;
            }
        }

        $parts = [];
        foreach ($segments as $segment) {
            if ($segment['type'] === 'preagg') {
                $rows = $this->preAggregateReader->queryBreakdownRows(
                    $campaignId,
                    $groupBy,
                    $segment['from'],
                    $segment['to'],
                    $parentPath,
                    $filters
                );
                if ($rows === null) {
                    return null;
                }
                $parts[] = $rows;
            } else {
                // Bots for the whole window are applied once after the merge.
                $withBots = $this->withBots;
                $this->withBots = false;
                try {
                    $parts[] = $this->queryRawBreakdownAggregateRows(
                        $campaignId,
                        $groupBy,
                        $segment['from'],
                        $segment['to'],
                        $userTimezone,
                        $dateFrom,
                        $dateTo,
                        $parentPath,
                        $filters,
                        $filterKeys,
                        $campaign
                    );
                } finally {
                    $this->withBots = $withBots;
                }
            }
        }

        return TimezoneSummaryBlend::mergeBreakdownRows(...$parts);
    }

    /**
     * @param list<array{dimension: string, value: string}> $parentPath
     * @param list<string> $filterKeys
     * @return list<array<string, mixed>>
     */
    private function queryRawBreakdownAggregateRows(
        int $campaignId,
        string $groupBy,
        string $utcFrom,
        string $utcTo,
        string $userTimezone,
        string $dateFrom,
        string $dateTo,
        array $parentPath,
        CampaignStatsQueryFilters $filters,
        array $filterKeys,
        ?array $campaign = null
    ): array {
        unset($campaign);

        // Metrics only — Meta overlay is applied once by tryPreAggregate / queryBreakdownLevel.
        return $this->queryLeanBreakdownAggregateRows(
            $campaignId,
            $groupBy,
            $utcFrom,
            $utcTo,
            $userTimezone,
            $dateFrom,
            $dateTo,
            $parentPath,
            $filters,
            $filterKeys
        );
    }

    /**
     * @return array{labels: list<string>, datasets: array<string, list<float|int>>}
     */
    public function getChart(
        int $campaignId,
        string $dateFrom,
        string $dateTo,
        string $timezone,
        string $granularity = 'auto',
        ?CampaignStatsQueryFilters $filters = null
    ): array {
        ReportingQueryCancel::throwIfAborted();
        $filters ??= new CampaignStatsQueryFilters();
        $utcRange = Formatter::convertDateRangeToUTC($dateFrom, $dateTo, $timezone);
        $isSingleDay = ($dateFrom === $dateTo);
        $useHourly = ($granularity === 'hour') || ($granularity === 'auto' && $isSingleDay);
        $campaign = (new Campaign($this->db))->getById($campaignId);

        if ($useHourly) {
            return $this->chartHourly(
                $campaignId,
                $dateFrom,
                $dateTo,
                $utcRange['from'],
                $utcRange['to'],
                $timezone,
                $filters,
                $campaign
            );
        }

        return $this->chartDaily(
            $campaignId,
            $dateFrom,
            $dateTo,
            $utcRange['from'],
            $utcRange['to'],
            $timezone,
            $filters,
            $campaign
        );
    }

    /**
     * Chart-tab insights (hour + day-of-week). Uses summary-first / lean breakdown paths.
     * Not loaded on Overview first paint — Chart tab only.
     *
     * @return array{
     *   hour: array{labels: list<string>, visitors: list<int>, clicks: list<int>, conversions: list<int>, cost: list<float>, revenue: list<float>, profit: list<float>},
     *   day_of_week: array{labels: list<string>, visitors: list<int>, clicks: list<int>, conversions: list<int>, cost: list<float>, revenue: list<float>, profit: list<float>},
     *   highlights: array{best_hour: ?array{label: string, profit: float}, worst_hour: ?array{label: string, profit: float}, best_day: ?array{label: string, profit: float}, worst_day: ?array{label: string, profit: float}}
     * }
     */
    public function getChartInsights(
        int $campaignId,
        string $dateFrom,
        string $dateTo,
        string $timezone,
        ?CampaignStatsQueryFilters $filters = null
    ): array {
        ReportingQueryCancel::throwIfAborted();
        $filters ??= new CampaignStatsQueryFilters();

        if ($filters->hasActiveFilters()) {
            [$hour, $dayOfWeek] = $this->insightSeriesFromFilteredLean(
                $campaignId,
                $dateFrom,
                $dateTo,
                $timezone,
                $filters
            );
        } else {
            $hour = $this->insightSeriesFromBreakdown(
                $campaignId,
                $dateFrom,
                $dateTo,
                $timezone,
                'hour',
                $filters
            );
            ReportingQueryCancel::throwIfAborted();
            $dayOfWeek = $this->insightSeriesFromBreakdown(
                $campaignId,
                $dateFrom,
                $dateTo,
                $timezone,
                'day_of_week',
                $filters
            );
        }

        return [
            'hour' => $hour,
            'day_of_week' => $dayOfWeek,
            'highlights' => [
                'best_hour' => $this->insightExtreme($hour, true),
                'worst_hour' => $this->insightExtreme($hour, false),
                'best_day' => $this->insightExtreme($dayOfWeek, true),
                'worst_day' => $this->insightExtreme($dayOfWeek, false),
            ],
        ];
    }

    /**
     * Filtered Chart insights: one covering scan for hour + day-of-week.
     * Two full filtered Breakdowns were ~12–16s each and missed the 20s timeout.
     *
     * @return array{0: array{labels: list<string>, visitors: list<int>, clicks: list<int>, conversions: list<int>, cost: list<float>, revenue: list<float>, profit: list<float>}, 1: array{labels: list<string>, visitors: list<int>, clicks: list<int>, conversions: list<int>, cost: list<float>, revenue: list<float>, profit: list<float>}}
     */
    private function insightSeriesFromFilteredLean(
        int $campaignId,
        string $dateFrom,
        string $dateTo,
        string $timezone,
        CampaignStatsQueryFilters $filters
    ): array {
        $utcRange = Formatter::convertDateRangeToUTC($dateFrom, $dateTo, $timezone);
        $this->activeFilterKeys = $this->filterableKeys($campaignId, $dateFrom, $dateTo, $timezone);
        $hourCounts = $this->queryLeanCoveringBreakdownCounts(
            $campaignId,
            $utcRange['from'],
            $utcRange['to'],
            $timezone,
            ['hour'],
            [],
            $filters,
            $this->activeFilterKeys
        );
        $dowCounts = $this->queryLeanCoveringBreakdownCounts(
            $campaignId,
            $utcRange['from'],
            $utcRange['to'],
            $timezone,
            ['day_of_week'],
            [],
            $filters,
            $this->activeFilterKeys
        );
        $offset = CampaignStatsExpressions::mysqlTimezoneOffset($timezone, $dateFrom);
        $hourParts = CampaignStatsExpressions::groupKeyParts('hour', $offset);
        $dowParts = CampaignStatsExpressions::groupKeyParts('day_of_week', $offset);
        [$filterSql, $filterTypes, $filterParams] = $filters->clickFilterSql(
            $this->db,
            'cl',
            $this->activeFilterKeys,
            false
        );
        $this->attachLeanConversionBreakdownByGroup(
            $hourCounts,
            $hourParts['expr'],
            $campaignId,
            $utcRange['from'],
            $utcRange['to'],
            '',
            '',
            $filterSql,
            $filterTypes,
            $filterParams,
            '',
            '',
            []
        );
        $this->attachLeanConversionBreakdownByGroup(
            $dowCounts,
            $dowParts['expr'],
            $campaignId,
            $utcRange['from'],
            $utcRange['to'],
            '',
            '',
            $filterSql,
            $filterTypes,
            $filterParams,
            '',
            '',
            []
        );
        $summary = $this->getSummary($campaignId, $dateFrom, $dateTo, $timezone, $filters);
        $cost = (float) ($summary['cost'] ?? 0);
        $hourVisitors = 0;
        foreach ($hourCounts as $row) {
            $hourVisitors += (int) ($row['clicks'] ?? 0);
        }

        return [
            $this->insightSeriesFromCountMap($hourCounts, $cost, $hourVisitors, 'hour'),
            $this->insightSeriesFromCountMap($dowCounts, $cost, $hourVisitors, 'day_of_week'),
        ];
    }

    /**
     * @param array<string, array<string, mixed>> $byKey
     * @return array{labels: list<string>, visitors: list<int>, clicks: list<int>, conversions: list<int>, cost: list<float>, revenue: list<float>, profit: list<float>}
     */
    private function insightSeriesFromCountMap(array $byKey, float $campaignCost, int $visitorSum, string $dimension): array
    {
        $filled = [];
        if ($dimension === 'hour') {
            for ($h = 0; $h < 24; $h++) {
                $filled[(string) $h] = $byKey[(string) $h] ?? ['clicks' => 0, 'lp_clicks' => 0, 'conversions' => 0, 'revenue' => 0.0];
            }
        } elseif ($dimension === 'day_of_week') {
            for ($d = 0; $d < 7; $d++) {
                $filled[(string) $d] = $byKey[(string) $d] ?? ['clicks' => 0, 'lp_clicks' => 0, 'conversions' => 0, 'revenue' => 0.0];
            }
        } else {
            $filled = $byKey;
            ksort($filled, SORT_NATURAL);
        }
        $labels = [];
        $visitors = [];
        $clicks = [];
        $conversions = [];
        $cost = [];
        $revenue = [];
        $profit = [];
        foreach ($filled as $key => $row) {
            $v = (int) ($row['clicks'] ?? 0);
            $rowCost = $visitorSum > 0 ? round($campaignCost * ($v / $visitorSum), 4) : 0.0;
            $rev = (float) ($row['revenue'] ?? 0);
            if ($dimension === 'hour' && ctype_digit((string) $key)) {
                $labels[] = CampaignStatsExpressions::formatHourLabel((int) $key);
            } elseif ($dimension === 'day_of_week' && ctype_digit((string) $key)) {
                $labels[] = CampaignStatsExpressions::formatDayOfWeekLabel((int) $key);
            } else {
                $labels[] = (string) $key;
            }
            $visitors[] = $v;
            $clicks[] = (int) ($row['lp_clicks'] ?? 0);
            $conversions[] = (int) ($row['conversions'] ?? 0);
            $cost[] = $rowCost;
            $revenue[] = round($rev, 4);
            $profit[] = round($rev - $rowCost, 4);
        }

        return [
            'labels' => $labels,
            'visitors' => $visitors,
            'clicks' => $clicks,
            'conversions' => $conversions,
            'cost' => $cost,
            'revenue' => $revenue,
            'profit' => $profit,
        ];
    }

    /**
     * @return array{labels: list<string>, visitors: list<int>, clicks: list<int>, conversions: list<int>, cost: list<float>, revenue: list<float>, profit: list<float>}
     */
    private function insightSeriesFromBreakdown(
        int $campaignId,
        string $dateFrom,
        string $dateTo,
        string $timezone,
        string $dimension,
        CampaignStatsQueryFilters $filters
    ): array {
        $withBots = $this->withBots;
        $this->withBots = false;
        try {
            $bd = $this->getBreakdown(
                $campaignId,
                $dateFrom,
                $dateTo,
                $timezone,
                [$dimension],
                [],
                1,
                50,
                'group',
                'asc',
                $filters
            );
        } finally {
            $this->withBots = $withBots;
        }
        $labels = [];
        $visitors = [];
        $clicks = [];
        $conversions = [];
        $cost = [];
        $revenue = [];
        $profit = [];
        foreach ($bd['rows'] ?? [] as $row) {
            $labels[] = (string)($row['name'] ?? $row['group_label'] ?? $row['group'] ?? '');
            $v = (int)($row['clicks'] ?? $row['visitors'] ?? 0);
            $visitors[] = $v;
            $clicks[] = (int)($row['lp_clicks'] ?? $row['action_clicks'] ?? 0);
            $conversions[] = (int)($row['conversions'] ?? 0);
            $c = (float)($row['cost'] ?? 0);
            $r = (float)($row['revenue'] ?? 0);
            $cost[] = round($c, 4);
            $revenue[] = round($r, 4);
            $profit[] = round($r - $c, 4);
        }

        return [
            'labels' => $labels,
            'visitors' => $visitors,
            'clicks' => $clicks,
            'conversions' => $conversions,
            'cost' => $cost,
            'revenue' => $revenue,
            'profit' => $profit,
        ];
    }

    /**
     * @param array{labels: list<string>, profit: list<float>} $series
     * @return array{label: string, profit: float}|null
     */
    private function insightExtreme(array $series, bool $best): ?array
    {
        $labels = $series['labels'] ?? [];
        $profits = $series['profit'] ?? [];
        if ($labels === [] || $profits === []) {
            return null;
        }
        $idx = 0;
        $extreme = (float)$profits[0];
        foreach ($profits as $i => $p) {
            $p = (float)$p;
            if ($best ? ($p > $extreme) : ($p < $extreme)) {
                $extreme = $p;
                $idx = (int)$i;
            }
        }

        return [
            'label' => (string)($labels[$idx] ?? ''),
            'profit' => round($extreme, 2),
        ];
    }

    /**
     * @param list<string> $dimensions Ordered dimension keys
     * @param list<array{dimension: string, value: string}> $parentPath
     * @param 'nested'|'flat' $layout Nested expand tree (default) or flat multi-column rows
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, per_page: int, totals: array<string, mixed>, dimension: string, level: int, layout: string, dimensions: list<string>, has_children: bool}
     */
    public function getBreakdown(
        int $campaignId,
        string $dateFrom,
        string $dateTo,
        string $timezone,
        array $dimensions,
        array $parentPath,
        int $page,
        int $perPage,
        string $sort = 'clicks',
        string $order = 'desc',
        ?CampaignStatsQueryFilters $filters = null,
        bool $metaDelivery = false,
        string $layout = 'nested',
        bool $exportAll = false
    ): array {
        ReportingQueryCancel::throwIfAborted();
        $filters ??= new CampaignStatsQueryFilters();
        $dimensions = CampaignStatsDimensionRegistry::normalizeDimensionList($dimensions);
        if ($dimensions === []) {
            throw new \InvalidArgumentException('At least one breakdown dimension is required.');
        }

        $layout = strtolower(trim($layout)) === 'flat' ? 'flat' : 'nested';
        if ($layout === 'flat') {
            return $this->getFlatBreakdown(
                $campaignId,
                $dateFrom,
                $dateTo,
                $timezone,
                $dimensions,
                $page,
                $perPage,
                $sort,
                $order,
                $filters,
                $metaDelivery,
                $exportAll
            );
        }

        $level = count($parentPath);
        if ($level >= count($dimensions)) {
            throw new \InvalidArgumentException('No further breakdown level available.');
        }

        $days = $this->calendarDaysBetween($dateFrom, $dateTo);
        if ($days > self::MAX_BREAKDOWN_DAYS) {
            throw new \RuntimeException(
                'Date range too large for breakdown (' . $days . ' days). Please use ' . self::MAX_BREAKDOWN_DAYS . ' days or fewer.'
            );
        }

        $dimension = $dimensions[$level];
        $campaign = (new Campaign($this->db))->getById($campaignId);
        if ($campaign === null) {
            return [
                'rows' => [],
                'total' => 0,
                'page' => $page,
                'per_page' => $perPage,
                'totals' => [],
                'dimension' => $dimension,
                'level' => $level,
                'layout' => 'nested',
                'dimensions' => $dimensions,
                'has_children' => false,
                'meta_controls' => false,
            ];
        }

        // Validate every selected level up front so expand arrows are not shown
        // for tokens that belong to a different traffic source.
        foreach ($dimensions as $dimKey) {
            $this->breakdownService->assertValidGroupBy($dimKey, $campaign, $dateFrom, $dateTo, $timezone);
        }
        $this->assertValidParentPath($parentPath, $campaign, $dateFrom, $dateTo, $timezone);

        $utcRange = Formatter::convertDateRangeToUTC($dateFrom, $dateTo, $timezone);
        $perPageCap = $exportAll ? self::MAX_BREAKDOWN_EXPORT_ROWS : 1000;
        $perPage = max(1, min($perPageCap, $perPage));
        $page = max(1, $page);

        $filterKeys = $this->filterableKeys($campaignId, $dateFrom, $dateTo, $timezone);
        $this->activeFilterKeys = $filterKeys;

        ReportingQueryCancel::throwIfAborted();
        $result = $this->queryBreakdownLevel(
            $campaignId,
            $dimension,
            $dateFrom,
            $dateTo,
            $timezone,
            $utcRange['from'],
            $utcRange['to'],
            $parentPath,
            $page,
            $perPage,
            $sort,
            $order,
            $filters,
            $filterKeys,
            $campaign
        );

        // Totals row is only needed for L0; expands should not re-run full summary.
        $totals = [];
        if ($level === 0) {
            ReportingQueryCancel::throwIfAborted();
            $summary = $this->getSummary($campaignId, $dateFrom, $dateTo, $timezone, $filters);
            $totals = [
                'visitors' => $summary['visitors'],
                'clicks' => $summary['clicks'],
                'lp_clicks' => $summary['lp_clicks'] ?? 0,
                'direct_clicks' => $summary['direct_clicks'] ?? 0,
                'conversions' => $summary['conversions'],
                'optins' => $summary['optins'] ?? 0,
                'bot_clicks' => $summary['bot_clicks'] ?? 0,
                'bot_pct' => $summary['bot_pct'] ?? 0.0,
                'conversion_rate' => $summary['conversion_rate'],
                'ctr' => $summary['ctr'],
                'cost' => $summary['cost'],
                'revenue' => $summary['revenue'],
                'profit' => $summary['profit'],
                'roi' => $summary['roi'],
            ];
        }

        if ($metaDelivery) {
            $delivery = MetaDeliveryStore::overlay(
                $this->db,
                $campaign,
                $dimension,
                $result['rows'],
                $dateFrom,
                $dateTo
            );
            $result['rows'] = $delivery['rows'];
            if ($level === 0 && $parentPath === [] && !$filters->hasActiveFilters() && $delivery['totals'] !== null) {
                $totals = array_merge($totals, $delivery['totals']);
            }
        }

        $controls = MetaEntityStatus::attach($this->db, $campaign, $dimension, $result['rows']);
        $result['rows'] = $controls['rows'];

        return [
            'rows' => $result['rows'],
            'total' => $result['total'],
            'page' => $page,
            'per_page' => $perPage,
            'totals' => $totals,
            'dimension' => $dimension,
            'level' => $level,
            'layout' => 'nested',
            'dimensions' => $dimensions,
            'has_children' => $level + 1 < count($dimensions),
            'meta_controls' => $controls['enabled'],
        ];
    }

    /**
     * Flat multi-dimension breakdown: one row per combination, no expand tree.
     *
     * @param list<string> $dimensions
     * @return array{rows: list<array<string, mixed>>, total: int, page: int, per_page: int, totals: array<string, mixed>, dimension: string, level: int, layout: string, dimensions: list<string>, has_children: bool}
     */
    private function getFlatBreakdown(
        int $campaignId,
        string $dateFrom,
        string $dateTo,
        string $timezone,
        array $dimensions,
        int $page,
        int $perPage,
        string $sort,
        string $order,
        CampaignStatsQueryFilters $filters,
        bool $metaDelivery,
        bool $exportAll = false
    ): array {
        // Single dim flat ≡ nested L0 (same query path).
        if (count($dimensions) === 1) {
            $nested = $this->getBreakdown(
                $campaignId,
                $dateFrom,
                $dateTo,
                $timezone,
                $dimensions,
                [],
                $page,
                $perPage,
                $sort,
                $order,
                $filters,
                $metaDelivery,
                'nested',
                $exportAll
            );
            $dim = $dimensions[0];
            foreach ($nested['rows'] as &$row) {
                $key = (string)($row['group_key'] ?? $row['group'] ?? 'N/A');
                $name = (string)($row['name'] ?? $row['group_label'] ?? $key);
                $row['dim_values'] = [
                    ['dimension' => $dim, 'key' => $key, 'name' => $name],
                ];
            }
            unset($row);
            $nested['layout'] = 'flat';
            $nested['has_children'] = false;
            $nested['dimensions'] = $dimensions;

            return $nested;
        }

        $days = $this->calendarDaysBetween($dateFrom, $dateTo);
        if ($days > self::MAX_BREAKDOWN_DAYS) {
            throw new \RuntimeException(
                'Date range too large for breakdown (' . $days . ' days). Please use ' . self::MAX_BREAKDOWN_DAYS . ' days or fewer.'
            );
        }

        $campaign = (new Campaign($this->db))->getById($campaignId);
        if ($campaign === null) {
            return [
                'rows' => [],
                'total' => 0,
                'page' => $page,
                'per_page' => $perPage,
                'totals' => [],
                'dimension' => $dimensions[0],
                'level' => 0,
                'layout' => 'flat',
                'dimensions' => $dimensions,
                'has_children' => false,
                'meta_controls' => false,
            ];
        }

        foreach ($dimensions as $dimension) {
            $this->breakdownService->assertValidGroupBy($dimension, $campaign, $dateFrom, $dateTo, $timezone);
        }

        $utcRange = Formatter::convertDateRangeToUTC($dateFrom, $dateTo, $timezone);
        $perPageCap = $exportAll ? self::MAX_BREAKDOWN_EXPORT_ROWS : 1000;
        $perPage = max(1, min($perPageCap, $perPage));
        $page = max(1, $page);
        $filterKeys = $this->filterableKeys($campaignId, $dateFrom, $dateTo, $timezone);

        ReportingQueryCancel::throwIfAborted();
        // Cache the full flat aggregation without page/per_page so Export CSV and
        // page 2+ do not re-scan clicks / rebuild the same Date×Zone matrix.
        $flatCacheKey = StatsResponseCache::makeKey($campaignId, $this->withBots ? 'flat_multi_all' : 'flat_multi_all_nobots', [
            'dimensions' => $dimensions,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'timezone' => $timezone,
            'utc_from' => $utcRange['from'],
            'utc_to' => $utcRange['to'],
            'filters' => [
                'traffic_source_id' => $filters->trafficSourceId,
                'offer_id' => $filters->offerId,
                'landing_page_id' => $filters->landingPageId,
                'token_param' => $filters->tokenParam,
                'token_value' => $filters->tokenValue,
            ],
        ]);
        $allRows = StatsResponseCache::remember(
            $flatCacheKey,
            function () use (
                $campaignId,
                $dimensions,
                $dateFrom,
                $dateTo,
                $timezone,
                $utcRange,
                $filters,
                $filterKeys,
                $campaign
            ) {
                return $this->queryFlatMultiDimensionRows(
                    $campaignId,
                    $dimensions,
                    $dateFrom,
                    $dateTo,
                    $timezone,
                    $utcRange['from'],
                    $utcRange['to'],
                    $filters,
                    $filterKeys,
                    $campaign
                );
            },
            StatsResponseCache::TTL_BREAKDOWN
        );

        if ($exportAll) {
            $page = 1;
            $perPage = max(count($allRows), 1);
        }

        $result = $this->paginateBreakdownRows(
            $allRows,
            'flat',
            $dateFrom,
            $dateTo,
            $page,
            $perPage,
            $sort,
            $order
        );

        ReportingQueryCancel::throwIfAborted();
        $summary = $this->getSummary($campaignId, $dateFrom, $dateTo, $timezone, $filters);
        $totals = [
            'visitors' => $summary['visitors'],
            'clicks' => $summary['clicks'],
            'lp_clicks' => $summary['lp_clicks'] ?? 0,
            'direct_clicks' => $summary['direct_clicks'] ?? 0,
            'conversions' => $summary['conversions'],
            'optins' => $summary['optins'] ?? 0,
            'bot_clicks' => $summary['bot_clicks'] ?? 0,
            'bot_pct' => $summary['bot_pct'] ?? 0.0,
            'conversion_rate' => $summary['conversion_rate'],
            'ctr' => $summary['ctr'],
            'cost' => $summary['cost'],
            'revenue' => $summary['revenue'],
            'profit' => $summary['profit'],
            'roi' => $summary['roi'],
        ];

        // Meta delivery overlays only map cleanly to a single entity dim — skip in flat multi.
        $controls = ['rows' => $result['rows'], 'enabled' => false];
        if (count($dimensions) === 1) {
            $controls = MetaEntityStatus::attach($this->db, $campaign, $dimensions[0], $result['rows']);
        }

        return [
            'rows' => $controls['rows'],
            'total' => $result['total'],
            'page' => $page,
            'per_page' => $perPage,
            'totals' => $totals,
            'dimension' => $dimensions[0],
            'level' => 0,
            'layout' => 'flat',
            'dimensions' => $dimensions,
            'has_children' => false,
            'meta_controls' => $controls['enabled'],
        ];
    }

    /**
     * @param list<string> $dimensions
     * @param list<string> $filterKeys
     * @param array<string, mixed>|null $campaign
     * @return list<array<string, mixed>>
     */
    private function queryFlatMultiDimensionRows(
        int $campaignId,
        array $dimensions,
        string $dateFrom,
        string $dateTo,
        string $userTimezone,
        string $utcFrom,
        string $utcTo,
        CampaignStatsQueryFilters $filters,
        array $filterKeys,
        ?array $campaign
    ): array {
        $apiCost = $this->campaignUsesIntegratedApiCost($campaign);
        if ($apiCost && $filters->requiresScopedCost()) {
            // Last resort: fall through to nested L0 of first dim only would be wrong.
            // Use lean multi GROUP BY without scoped joins — proportional Meta overlay after.
        }

        $utcAligned = Formatter::canUseUtcSummaryDateRange($dateFrom, $dateTo, $utcFrom, $utcTo);
        if ($utcAligned) {
            $summaryDateFrom = substr($utcFrom, 0, 10);
            $summaryDateTo = substr($utcTo, 0, 10);
            if (TimezoneSummaryBlend::isSummaryReliable($this->db, [$campaignId], $summaryDateFrom, $summaryDateTo)) {
                if ($this->preAggregateReader->canUseFlatSummaryBreakdown($dimensions, $filters)) {
                    $pre = $this->preAggregateReader->queryFlatDailySummaryBreakdown(
                        $campaignId,
                        $dimensions,
                        $summaryDateFrom,
                        $summaryDateTo,
                        $filters
                    );
                    if ($pre !== null) {
                        if ($apiCost) {
                            $pre = $this->overlayMappedMetaCostsOnFlatRows(
                                $campaignId,
                                $dimensions,
                                $pre,
                                $utcFrom,
                                $utcTo,
                                $campaign
                            );
                        }

                        return $this->overlayFlatPreAggregateBots($pre, $campaignId, $dimensions, $utcFrom, $utcTo, $filters, false);
                    }
                }


                // Date|Week|DoW × Zone ID (and other TS tokens) — token daily, not raw JSON scan.
                if ($this->preAggregateReader->canUseFlatTokenDailyBreakdown($dimensions, $filters)) {
                    $pre = $this->preAggregateReader->queryFlatTokenDailyBreakdown(
                        $campaignId,
                        $dimensions,
                        $summaryDateFrom,
                        $summaryDateTo,
                        $filters
                    );
                    if ($pre !== null) {
                        if ($apiCost) {
                            $pre = $this->overlayMappedMetaCostsOnFlatRows(
                                $campaignId,
                                $dimensions,
                                $pre,
                                $utcFrom,
                                $utcTo,
                                $campaign
                            );
                        }

                        return $this->overlayFlatPreAggregateBots($pre, $campaignId, $dimensions, $utcFrom, $utcTo, $filters, true);
                    }
                }
            }
        }

        $rows = $this->queryLeanFlatBreakdownAggregateRows(
            $campaignId,
            $dimensions,
            $utcFrom,
            $utcTo,
            $userTimezone,
            $dateFrom,
            $dateTo,
            $filters,
            $filterKeys
        );

        if ($apiCost && !$filters->requiresScopedCost()) {
            $rows = $this->overlayMappedMetaCostsOnFlatRows(
                $campaignId,
                $dimensions,
                $rows,
                $utcFrom,
                $utcTo,
                $campaign
            );
        }

        if ($filters->requiresScopedCost()) {
            $rows = $this->shareFilteredCostOnBreakdownRows(
                $campaignId,
                $dateFrom,
                $dateTo,
                $userTimezone,
                $filters,
                $rows,
                $campaign
            );
        }

        return $this->applyRawBots($rows, $this->leanBots, $dimensions, true);
    }

    /**
     * @param list<string> $dimensions
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed>|null $campaign
     * @return list<array<string, mixed>>
     */
    private function overlayMappedMetaCostsOnFlatRows(
        int $campaignId,
        array $dimensions,
        array $rows,
        string $utcFrom,
        string $utcTo,
        ?array $campaign
    ): array {
        $overlayDim = $dimensions[0];
        foreach ($dimensions as $dim) {
            $u = CampaignStatsExpressions::unwrapDimensionKey($dim);
            if (in_array($u, ['ad_name', 'adset_name', 'ad_id', 'adset_id'], true)) {
                $overlayDim = $dim;
                break;
            }
        }

        $prepared = [];
        foreach ($rows as $idx => $row) {
            $copy = $row;
            foreach ($row['dim_values'] ?? [] as $dv) {
                if (($dv['dimension'] ?? '') === $overlayDim) {
                    $copy['group'] = (string)($dv['name'] ?? $dv['key'] ?? '');
                    $copy['group_key'] = (string)($dv['key'] ?? '');
                    break;
                }
            }
            $prepared[$idx] = $copy;
        }

        $overlaid = $this->overlayMappedMetaCostsOnBreakdownRows(
            $campaignId,
            $overlayDim,
            $prepared,
            $utcFrom,
            $utcTo,
            $campaign,
            []
        );

        foreach ($overlaid as $idx => $orow) {
            if (!isset($rows[$idx])) {
                continue;
            }
            $rows[$idx]['cost'] = $orow['cost'] ?? $rows[$idx]['cost'];
            $rows[$idx]['profit'] = $orow['profit'] ?? $rows[$idx]['profit'];
            $rows[$idx]['roi'] = $orow['roi'] ?? $rows[$idx]['roi'];
        }

        return $rows;
    }

    /**
     * @return list<array{key: string, label: string, group: string, traffic_source?: string}>
     */
    public function getDimensions(
        int $campaignId,
        ?string $dateFrom = null,
        ?string $dateTo = null,
        string $timezone = 'UTC'
    ): array {
        $campaign = (new Campaign($this->db))->getById($campaignId);
        if ($campaign === null) {
            return [];
        }

        return CampaignStatsDimensionRegistry::availableForCampaign(
            $campaign,
            new TrafficSource($this->db),
            $this->db,
            $dateFrom,
            $dateTo,
            $timezone
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function getCampaignMeta(
        int $campaignId,
        string $dateFrom,
        string $dateTo,
        string $timezone
    ): array {
        $campaign = (new Campaign($this->db))->getById($campaignId);
        if ($campaign === null) {
            return [
                'campaign_id' => $campaignId,
                'auto_detect' => false,
                'traffic_source_id' => null,
                'traffic_sources' => [],
                'show_traffic_source_filter' => false,
                'offers' => [],
                'landing_pages' => [],
                'filter_tokens' => [],
            ];
        }

        $campaignTsId = (int)($campaign['traffic_source_id'] ?? 0);
        $autoDetect = $campaignTsId < 1;
        $utcRange = Formatter::convertDateRangeToUTC($dateFrom, $dateTo, $timezone);
        $summaryDateFrom = substr($utcRange['from'], 0, 10);
        $summaryDateTo = substr($utcRange['to'], 0, 10);
        $clicksTable = $this->clicksTable;

        // Summary-first discovery; per-dimension raw fallback when summary empty/unavailable.
        $trafficSources = $this->preAggregateReader->queryMetaDistinct(
            $campaignId,
            $summaryDateFrom,
            $summaryDateTo,
            'traffic_source'
        );
        $offers = $this->preAggregateReader->queryMetaDistinct(
            $campaignId,
            $summaryDateFrom,
            $summaryDateTo,
            'offer'
        );
        $landingPages = $this->preAggregateReader->queryMetaDistinct(
            $campaignId,
            $summaryDateFrom,
            $summaryDateTo,
            'landing'
        );

        $dbName = $this->db->query('SELECT DATABASE()')->fetch_row()[0] ?? '';
        $persisted = StatsExclusionFlag::includedWhere($this->db, 'cl', $clicksTable);
        $includedSql = $persisted !== '' ? ' AND ' . $persisted : '';
        $column = 'traffic_source_id';
        $stmt = $this->db->prepare(
            "SELECT 1 FROM information_schema.COLUMNS
             WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1"
        );
        $hasTsColumn = false;
        if ($stmt !== false) {
            $stmt->bind_param('sss', $dbName, $clicksTable, $column);
            $stmt->execute();
            $hasTsColumn = (bool)$stmt->get_result()->fetch_row();
            $stmt->close();
        }

        if ($trafficSources === null || $trafficSources === []) {
            $trafficSources = [];
            if ($hasTsColumn) {
                $sql = "
                    SELECT DISTINCT cl.traffic_source_id AS id, ts.name
                    FROM {$clicksTable} cl
                    LEFT JOIN traffic_sources ts ON ts.id = cl.traffic_source_id
                    WHERE cl.campaign_id = ? AND cl.ts >= ? AND cl.ts <= ?
                      AND cl.traffic_source_id IS NOT NULL
                      {$includedSql}
                    ORDER BY ts.name
                ";
                $q = $this->db->prepare($sql);
                $q->bind_param('iss', $campaignId, $utcRange['from'], $utcRange['to']);
                $q->execute();
                $res = $q->get_result();
                while ($row = $res->fetch_assoc()) {
                    $id = (int)($row['id'] ?? 0);
                    if ($id > 0) {
                        $trafficSources[] = [
                            'id' => $id,
                            'name' => (string)($row['name'] ?? 'Unknown'),
                        ];
                    }
                }
                $q->close();
            } elseif ($campaignTsId > 0) {
                $ts = (new TrafficSource($this->db))->getById($campaignTsId);
                if ($ts) {
                    $trafficSources[] = [
                        'id' => $campaignTsId,
                        'name' => (string)($ts['name'] ?? 'Traffic Source'),
                    ];
                }
            }
        }

        if ($offers === null || $offers === []) {
            $offers = [];
            $offerSql = "
                SELECT DISTINCT cl.offer_id AS id, o.name
                FROM {$clicksTable} cl
                LEFT JOIN offers o ON o.id = cl.offer_id
                WHERE cl.campaign_id = ? AND cl.ts >= ? AND cl.ts <= ?
                  AND cl.offer_id IS NOT NULL AND cl.offer_id > 0
                  {$includedSql}
                ORDER BY o.name
            ";
            $offerQ = $this->db->prepare($offerSql);
            if ($offerQ !== false) {
                $offerQ->bind_param('iss', $campaignId, $utcRange['from'], $utcRange['to']);
                $offerQ->execute();
                $offerRes = $offerQ->get_result();
                while ($row = $offerRes->fetch_assoc()) {
                    $id = (int)($row['id'] ?? 0);
                    if ($id > 0) {
                        $offers[] = [
                            'id' => $id,
                            'name' => (string)($row['name'] ?? 'Offer #' . $id),
                        ];
                    }
                }
                $offerQ->close();
            }
        }

        if ($landingPages === null || $landingPages === []) {
            $landingPages = [];
            $lpSql = "
                SELECT DISTINCT cl.landing_page_id AS id, lp.name
                FROM {$clicksTable} cl
                LEFT JOIN landing_pages lp ON lp.id = cl.landing_page_id
                WHERE cl.campaign_id = ? AND cl.ts >= ? AND cl.ts <= ?
                  AND cl.landing_page_id IS NOT NULL AND cl.landing_page_id > 0
                  {$includedSql}
                ORDER BY lp.name
            ";
            $lpQ = $this->db->prepare($lpSql);
            if ($lpQ !== false) {
                $lpQ->bind_param('iss', $campaignId, $utcRange['from'], $utcRange['to']);
                $lpQ->execute();
                $lpRes = $lpQ->get_result();
                while ($row = $lpRes->fetch_assoc()) {
                    $id = (int)($row['id'] ?? 0);
                    if ($id > 0) {
                        $landingPages[] = [
                            'id' => $id,
                            'name' => (string)($row['name'] ?? 'Landing #' . $id),
                        ];
                    }
                }
                $lpQ->close();
            }
        }

        return [
            'campaign_id' => $campaignId,
            'auto_detect' => $autoDetect,
            'traffic_source_id' => $campaignTsId > 0 ? $campaignTsId : null,
            'traffic_sources' => $trafficSources,
            'show_traffic_source_filter' => $autoDetect || count($trafficSources) > 1,
            'offers' => $offers,
            'landing_pages' => $landingPages,
            'filter_tokens' => CampaignStatsDimensionRegistry::filterableDimensionsForCampaign(
                $campaign,
                new TrafficSource($this->db),
                $this->db,
                $dateFrom,
                $dateTo,
                $timezone
            ),
        ];
    }

    /**
     * Distinct token values seen in the date range (for filter autocomplete).
     *
     * @return list<string>
     */
    public function getTokenFilterValues(
        int $campaignId,
        string $dateFrom,
        string $dateTo,
        string $timezone,
        string $tokenParam
    ): array {
        $allowed = $this->filterableKeys($campaignId, $dateFrom, $dateTo, $timezone);
        if (!in_array($tokenParam, $allowed, true)) {
            return [];
        }

        $utcRange = Formatter::convertDateRangeToUTC($dateFrom, $dateTo, $timezone);
        $clicksTable = $this->clicksTable;
        $parts = CampaignStatsExpressions::groupKeyParts($tokenParam);
        $groupExpr = $parts['expr'];
        $usePersistedFlag = StatsExclusionFlag::columnExists($this->db, $clicksTable);
        $visitors = CampaignStatsExpressions::visitorCountExpr('cl', 'ts', $usePersistedFlag);
        $includedSql = $usePersistedFlag ? ' AND cl.exclude_from_stats = 0' : '';

        $sql = "
            SELECT ({$groupExpr}) AS token_value, {$visitors} AS cnt
            FROM {$clicksTable} cl
            INNER JOIN campaigns cp ON cl.campaign_id = cp.id
            LEFT JOIN traffic_sources ts ON cp.traffic_source_id = ts.id
            WHERE cl.campaign_id = ? AND cl.ts >= ? AND cl.ts <= ?{$includedSql}
            GROUP BY token_value
            HAVING token_value IS NOT NULL
               AND TRIM(token_value) != ''
               AND token_value != 'N/A'
            ORDER BY cnt DESC
            LIMIT 50
        ";

        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            return [];
        }

        $stmt->bind_param('iss', $campaignId, $utcRange['from'], $utcRange['to']);
        $stmt->execute();
        $result = $stmt->get_result();

        $values = [];
        while ($row = $result->fetch_assoc()) {
            $val = trim((string)($row['token_value'] ?? ''));
            if ($val !== '') {
                $values[] = $val;
            }
        }
        $stmt->close();

        return $values;
    }

    /**
     * @param list<array{dimension: string, value: string}> $parentPath
     * @param array<string, mixed> $campaign
     */
    private function assertValidParentPath(
        array $parentPath,
        array $campaign,
        string $dateFrom,
        string $dateTo,
        string $timezone
    ): void {
        if ($parentPath === []) {
            return;
        }

        $allowed = CampaignStatsDimensionRegistry::allowedKeysForCampaign(
            $campaign,
            new TrafficSource($this->db),
            $this->db,
            $dateFrom,
            $dateTo,
            $timezone
        );

        foreach ($parentPath as $index => $segment) {
            if (!is_array($segment)) {
                throw new \InvalidArgumentException('Invalid parent_path segment at index ' . $index);
            }
            $dim = trim((string)($segment['dimension'] ?? ''));
            if ($dim === '' || !in_array($dim, $allowed, true)) {
                throw new \InvalidArgumentException("Invalid parent_path dimension: {$dim}");
            }
            if (!array_key_exists('value', $segment)) {
                throw new \InvalidArgumentException('parent_path segment missing value at index ' . $index);
            }
            if (!is_scalar($segment['value'])) {
                throw new \InvalidArgumentException('parent_path value must be scalar at index ' . $index);
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $allRows
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    private function paginateBreakdownRows(
        array $allRows,
        string $groupBy,
        string $dateFrom,
        string $dateTo,
        int $page,
        int $perPage,
        string $sort,
        string $order
    ): array {
        // Flat multi-dim rows already have every combination; do not fill sparse calendars.
        if ($groupBy !== 'flat') {
            if ($groupBy === 'date') {
                $allRows = CampaignStatsExpressions::fillDateRangeRows($allRows, $dateFrom, $dateTo);
                if ($sort === 'clicks') {
                    $sort = 'group';
                    $order = 'asc';
                }
            } elseif ($groupBy === 'hour') {
                $allRows = CampaignStatsExpressions::fillHourRangeRows($allRows);
                if ($sort === 'clicks') {
                    $sort = 'group';
                    $order = 'asc';
                }
            } elseif ($groupBy === 'day_of_week') {
                $allRows = CampaignStatsExpressions::fillDayOfWeekRows($allRows);
                if ($sort === 'clicks') {
                    $sort = 'group';
                    $order = 'asc';
                }
            } elseif ($groupBy === 'week' && ($sort === 'clicks' || $sort === 'visitors')) {
                // Sparse weeks still order chronologically by Monday Y-m-d group key.
                $sort = 'group';
                $order = 'asc';
            }
        }

        $sortCol = CampaignStatsExpressions::sortColumn($sort);
        $orderDir = strtolower($order) === 'asc' ? 1 : -1;
        usort($allRows, static function (array $a, array $b) use ($sortCol, $orderDir): int {
            if ($sortCol === 'group') {
                return CampaignStatsExpressions::compareBreakdownRowsByGroup($a, $b) * $orderDir;
            }
            $av = $a[$sortCol] ?? 0;
            $bv = $b[$sortCol] ?? 0;
            if ($av === $bv) {
                // Tie-break chronologically (critical for flat Offer›Hour composites).
                return CampaignStatsExpressions::compareBreakdownRowsByGroup($a, $b) * $orderDir;
            }
            if (is_numeric($av) && is_numeric($bv)) {
                return ($av <=> $bv) * $orderDir;
            }

            return strcmp((string) $av, (string) $bv) * $orderDir;
        });

        $total = count($allRows);
        $offset = ($page - 1) * $perPage;
        $pageRows = array_slice($allRows, $offset, $perPage);

        return ['rows' => $pageRows, 'total' => $total];
    }

    /**
     * @param list<array{dimension: string, value: string}> $parentPath
     * @param array<string, mixed>|null $campaign
     * @return array{rows: list<array<string, mixed>>, total: int}
     */
    private function queryBreakdownLevel(
        int $campaignId,
        string $groupBy,
        string $dateFrom,
        string $dateTo,
        string $userTimezone,
        string $utcFrom,
        string $utcTo,
        array $parentPath,
        int $page,
        int $perPage,
        string $sort,
        string $order,
        ?CampaignStatsQueryFilters $filters = null,
        array $filterKeys = [],
        ?array $campaign = null
    ): array {
        $filters ??= new CampaignStatsQueryFilters();

        // Prefer summary/token pre-agg when eligible (Hermes summary-first path).
        $preAggRows = $this->tryPreAggregateBreakdownRows(
            $campaignId,
            $groupBy,
            $dateFrom,
            $dateTo,
            $userTimezone,
            $utcFrom,
            $utcTo,
            $parentPath,
            $filters,
            $filterKeys,
            $campaign
        );
        if ($preAggRows !== null) {
            return $this->paginateBreakdownRows(
                $preAggRows,
                $groupBy,
                $dateFrom,
                $dateTo,
                $page,
                $perPage,
                $sort,
                $order
            );
        }

        // Raw path: metrics from clicks; Meta/Google spend overlaid from hourly tables.
        // Filtered reports stay on the lean COUNT(*) path — scoped cost joins on 100k
        // visitor rows exceed max_statement_time (KPI cards can still load from summary).
        $apiCost = $this->campaignUsesIntegratedApiCost($campaign);
        $useApiCostJoins = false;

        if (!$useApiCostJoins) {
            $allRows = $this->queryLeanBreakdownAggregateRows(
                $campaignId,
                $groupBy,
                $utcFrom,
                $utcTo,
                $userTimezone,
                $dateFrom,
                $dateTo,
                $parentPath,
                $filters,
                $filterKeys
            );
            if ($apiCost && !$filters->requiresScopedCost()) {
                $allRows = $this->overlayMappedMetaCostsOnBreakdownRows(
                    $campaignId,
                    $groupBy,
                    $allRows,
                    $utcFrom,
                    $utcTo,
                    $campaign,
                    $parentPath,
                    CampaignStatsExpressions::mysqlTimezoneOffset($userTimezone, $dateFrom)
                );
            } elseif ($filters->requiresScopedCost()) {
                $allRows = $this->shareFilteredCostOnBreakdownRows(
                    $campaignId,
                    $dateFrom,
                    $dateTo,
                    $userTimezone,
                    $filters,
                    $allRows,
                    $campaign
                );
            }
            $allRows = $this->applyRawBots($allRows, $this->leanBots, [$groupBy]);

            return $this->paginateBreakdownRows($allRows, $groupBy, $dateFrom, $dateTo, $page, $perPage, $sort, $order);
        }

        $clicksTable = $this->clicksTable;
        $usePersistedFlag = StatsExclusionFlag::columnExists($this->db, $clicksTable);
        $timezoneOffset = CampaignStatsExpressions::mysqlTimezoneOffset($userTimezone, $dateFrom);
        $parts = CampaignStatsExpressions::groupKeyParts($groupBy, $timezoneOffset);
        $groupExpr = $parts['expr'];
        $labelExpr = $parts['label_expr'];
        $visitors = CampaignStatsExpressions::visitorCountExpr('cl', 'ts', $usePersistedFlag);
        $lpClicks = CampaignStatsExpressions::lpClicksCountExpr('cl', 'ts', $usePersistedFlag);
        $directClicks = CampaignStatsExpressions::directClicksCountExpr('cl', 'ts', $usePersistedFlag);
        $conversions = CampaignStatsExpressions::conversionsCountExpr('cl', 'ts', $usePersistedFlag);
        $optins = CampaignStatsExpressions::optinsCountExpr('cl', 'ts', $usePersistedFlag);
        $scopedCost = CampaignStatsCostSql::campaignScopedCost($this->db, $clicksTable, $campaignId, $utcFrom, $utcTo);
        $fbCase = $scopedCost['fb'];
        $gaCase = $scopedCost['ga'];
        $fbJoins = $scopedCost['joins'];

        $selectLabel = $labelExpr !== null ? ", {$labelExpr} AS group_label" : ', NULL AS group_label';
        $joinOffer = ($groupBy === 'offer') ? 'LEFT JOIN offers o ON o.id = cl.offer_id' : '';
        $joinLp = ($groupBy === 'landing') ? 'LEFT JOIN landing_pages lp ON lp.id = cl.landing_page_id' : '';
        $groupBySql = $groupExpr . ($labelExpr !== null ? ", {$labelExpr}" : '');

        [$parentSql, $parentParams, $parentTypes] = $this->buildParentFilterSql($parentPath, $timezoneOffset);
        [$filterSql, $filterTypes, $filterParams] = $filters->clickFilterSql($this->db, 'cl', $filterKeys);

        $baseFrom = "
            FROM {$clicksTable} cl
            INNER JOIN campaigns cp ON cl.campaign_id = cp.id
            LEFT JOIN traffic_sources ts ON cp.traffic_source_id = ts.id
            " . CampaignStatsExpressions::conversionsAggJoin('cl', $clicksTable, true, $this->db) . "
            {$joinOffer}
            {$joinLp}
            {$fbJoins}
            WHERE cl.campaign_id = ? AND cl.ts >= ? AND cl.ts <= ?{$filterSql}
            {$parentSql}
        ";

        $types = 'iss' . $filterTypes . $parentTypes;
        $params = array_merge([$campaignId, $utcFrom, $utcTo], $filterParams, $parentParams);
        $types = str_repeat('s', count($scopedCost['binds'])) . $types;
        $params = array_merge($scopedCost['binds'], $params);
        [$types, $params] = CampaignStatsExpressions::mergeConversionsAggJoinBinds(
            $campaignId,
            $utcFrom,
            $utcTo,
            $types,
            $params
        );

        $sql = "
            SELECT {$groupExpr} AS group_key
                   {$selectLabel},
                   {$visitors} AS clicks,
                   {$lpClicks} AS lp_clicks,
                   {$directClicks} AS direct_clicks,
                   {$conversions} AS conversions,
                   {$optins} AS optins,
                   COALESCE(SUM(cl.cost), 0) AS manual_cost,
                   COALESCE(SUM({$fbCase}), 0) AS fb_cost,
                   COALESCE(SUM({$gaCase}), 0) AS ga_cost,
                   COALESCE(SUM(conv.revenue_sum), 0) AS revenue
            {$baseFrom}
            GROUP BY {$groupBySql}
        ";
        $stmt = $this->db->prepare($sql);
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $result = $stmt->get_result();
        $allRows = [];
        while ($row = $result->fetch_assoc()) {
            $allRows[] = $this->formatBreakdownRow($row);
        }
        $stmt->close();

        if ($this->withBots) {
            [$botWhere, $botTypes, $botParams] = $filters->clickFilterSql($this->db, 'cl', $filterKeys, false);
            $counts = $this->botCounts->grouped(
                [$campaignId],
                $utcFrom,
                $utcTo,
                [$groupExpr],
                $botWhere . $parentSql,
                $botTypes . $parentTypes,
                array_merge($botParams, $parentParams),
                $clicksTable !== 'clicks'
            );
            $allRows = $this->applyRawBots($allRows, $counts ?? [], [$groupBy]);
        }

        return $this->paginateBreakdownRows($allRows, $groupBy, $dateFrom, $dateTo, $page, $perPage, $sort, $order);
    }

    /**
     * Proportional lp/cost totals for lean breakdown. Prefer daily summary when the
     * window is the full UTC-aligned range and visitor grain is reliable.
     *
     * @param list<array{dimension: string, value: string}> $parentPath
     * @return array{visitors: int, lp_clicks: int, direct_clicks: int, conversions: int, manual_cost: float, revenue: float}|null
     */
    private function queryBreakdownShareTotals(
        int $campaignId,
        string $utcFrom,
        string $utcTo,
        string $userTimezone,
        string $dateFrom,
        string $dateTo,
        CampaignStatsQueryFilters $filters,
        array $parentPath,
        string $timezoneOffset
    ): ?array {
        if ($parentPath === []
            && $this->preAggregateReader->canUseSummary($filters)
            && Formatter::canUseUtcSummaryDateRange($dateFrom, $dateTo, $utcFrom, $utcTo)
        ) {
            $fullUtc = Formatter::convertDateRangeToUTC($dateFrom, $dateTo, $userTimezone);
            $windowIsFullRange = ((string) ($fullUtc['from'] ?? '') === $utcFrom)
                && ((string) ($fullUtc['to'] ?? '') === $utcTo);
            if ($windowIsFullRange) {
                $summaryDateFrom = substr($utcFrom, 0, 10);
                $summaryDateTo = substr($utcTo, 0, 10);
                if (TimezoneSummaryBlend::isSummaryReliable($this->db, [$campaignId], $summaryDateFrom, $summaryDateTo)) {
                    $preAgg = $this->preAggregateReader->querySummaryTotals(
                        $campaignId,
                        $summaryDateFrom,
                        $summaryDateTo,
                        $filters
                    );
                    if ($preAgg !== null && !TimezoneSummaryBlend::summaryVisitorTotalsSuspect($preAgg)) {
                        return $preAgg;
                    }
                }
            }
        }

        // Tracker/token nests cannot SUM lp/cost on a parent filter without fat row
        // lookups (~12s / 100k). Keep lp/cost on campaign share × parent visitors,
        // and take real parent conversions from the conv-first path.
        if ($parentPath !== [] && !$this->parentPathIsOnlyOfferOrLanding($parentPath)) {
            $fastNest = $this->queryFastNestShareTotals(
                $campaignId,
                $utcFrom,
                $utcTo,
                $userTimezone,
                $dateFrom,
                $dateTo,
                $filters,
                $parentPath,
                $timezoneOffset
            );
            if ($fastNest !== null) {
                return $fastNest;
            }
        }

        $totals = $this->queryLeanSummaryTotals(
            $campaignId,
            $utcFrom,
            $utcTo,
            $filters,
            $parentPath,
            $timezoneOffset
        );
        if ($totals !== null && $filters->requiresScopedCost()) {
            $campaign = (new Campaign($this->db))->getById($campaignId);
            $totals['manual_cost'] = $this->filteredSummaryCostOverride(
                $campaignId,
                $dateFrom,
                $dateTo,
                $userTimezone,
                $totals,
                $campaign
            ) ?? (float) ($totals['manual_cost'] ?? 0);
        }

        return $totals;
    }

    /**
     * Parent-scoped nest totals without SUM(lp_click)/SUM(cost) row lookups.
     *
     * @param list<array{dimension: string, value: string}> $parentPath
     * @return array{visitors: int, lp_clicks: int, direct_clicks: int, conversions: int, manual_cost: float, revenue: float}|null
     */
    private function queryFastNestShareTotals(
        int $campaignId,
        string $utcFrom,
        string $utcTo,
        string $userTimezone,
        string $dateFrom,
        string $dateTo,
        CampaignStatsQueryFilters $filters,
        array $parentPath,
        string $timezoneOffset
    ): ?array {
        $campaignTotals = $this->queryBreakdownShareTotals(
            $campaignId,
            $utcFrom,
            $utcTo,
            $userTimezone,
            $dateFrom,
            $dateTo,
            $filters,
            [],
            $timezoneOffset
        );
        if ($campaignTotals === null) {
            return null;
        }
        $parentVisitors = $this->queryLeanParentVisitorCount(
            $campaignId,
            $utcFrom,
            $utcTo,
            $filters,
            $parentPath,
            $timezoneOffset
        );
        if ($parentVisitors === null) {
            return null;
        }
        $parentConv = $this->queryLeanParentConversionTotals(
            $campaignId,
            $utcFrom,
            $utcTo,
            $filters,
            $parentPath,
            $timezoneOffset
        );
        $allVisitors = (int) ($campaignTotals['visitors'] ?? 0);
        $share = ($allVisitors > 0) ? ($parentVisitors / $allVisitors) : 0.0;

        return [
            'visitors' => $parentVisitors,
            'lp_clicks' => (int) round(((int) ($campaignTotals['lp_clicks'] ?? 0)) * $share),
            'direct_clicks' => (int) round(((int) ($campaignTotals['direct_clicks'] ?? 0)) * $share),
            'conversions' => (int) ($parentConv['conversions'] ?? 0),
            'optins' => (int) ($parentConv['optins'] ?? 0),
            'bot_clicks' => 0,
            'manual_cost' => round(((float) ($campaignTotals['manual_cost'] ?? 0)) * $share, 4),
            'revenue' => (float) ($parentConv['revenue'] ?? 0),
        ];
    }

    /**
     * Index-friendly parent visitor COUNT for nest share / Meta overlay.
     *
     * @param list<array{dimension: string, value: string}> $parentPath
     */
    private function queryLeanParentVisitorCount(
        int $campaignId,
        string $utcFrom,
        string $utcTo,
        CampaignStatsQueryFilters $filters,
        array $parentPath,
        string $timezoneOffset
    ): ?int {
        [$parentSql, $parentParams, $parentTypes] = $this->buildParentFilterSql($parentPath, $timezoneOffset);
        // Do not let clickFilterSql inject exclude_from_stats — country/device indexes
        // omit that column, and a blind equality forces fat row lookups (~6s / 100k).
        [$filterSql, $filterTypes, $filterParams] = $filters->clickFilterSql($this->db, 'cl', $this->activeFilterKeys, false);
        $force = $this->nestParentCountForceIndex($parentPath);
        $includedSql = $this->leanIncludedExclusionSql($force, $campaignId, $utcFrom, $utcTo);
        $sql = "
            SELECT COUNT(*) AS visitors
            FROM clicks cl{$force}
            WHERE cl.campaign_id = ? AND cl.ts >= ? AND cl.ts <= ?{$includedSql}{$filterSql}{$parentSql}
        ";
        $types = 'iss' . $filterTypes . $parentTypes;
        $params = array_merge([$campaignId, $utcFrom, $utcTo], $filterParams, $parentParams);
        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            return null;
        }
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc() ?: [];
        $stmt->close();

        $visitors = (int) ($row['visitors'] ?? 0);
        if ($includedSql === '') {
            $visitors -= $this->countExcludedLeanClicks(
                $campaignId,
                $utcFrom,
                $utcTo,
                $filterSql,
                $filterTypes,
                $filterParams,
                $parentSql,
                $parentTypes,
                $parentParams
            );
        }

        return max(0, $visitors);
    }

    /**
     * Parent conversions/revenue via conversions-first join (idx_ts).
     *
     * @param list<array{dimension: string, value: string}> $parentPath
     * @return array{conversions: int, optins: int, revenue: float}
     */
    private function queryLeanParentConversionTotals(
        int $campaignId,
        string $utcFrom,
        string $utcTo,
        CampaignStatsQueryFilters $filters,
        array $parentPath,
        string $timezoneOffset
    ): array {
        [$parentSql, $parentParams, $parentTypes] = $this->buildParentFilterSql($parentPath, $timezoneOffset);
        [$filterSql, $filterTypes, $filterParams] = $filters->clickFilterSql($this->db, 'cl', $this->activeFilterKeys);
        $hasExclusionFlag = StatsExclusionFlag::columnExists($this->db, 'clicks');
        $includedSql = $hasExclusionFlag ? ' AND cl.exclude_from_stats = 0' : '';
        $convCount = ConversionStatsClassifier::conversionCountCaseSql('cv.event_key', $this->db);
        $optCount = ConversionStatsClassifier::optinCountCaseSql('cv.event_key');
        $revCase = ConversionStatsClassifier::conversionRevenueCaseSql(
            'cv.event_key',
            $this->conversionAmountSql('cv'),
            $this->db
        );
        $cvTo = gmdate('Y-m-d H:i:s', strtotime($utcTo . ' UTC') + 14 * 86400);
        $convForce = $this->conversionsTsForceIndex();
        $convSql = "
            SELECT COALESCE(SUM({$convCount}), 0) AS conversions,
                   COALESCE(SUM({$optCount}), 0) AS optins,
                   COALESCE(SUM({$revCase}), 0) AS revenue
            FROM conversions cv{$convForce}
            INNER JOIN clicks cl ON cl.click_id = cv.click_id
            WHERE cv.ts >= ? AND cv.ts <= ?
              AND cl.campaign_id = ? AND cl.ts >= ? AND cl.ts <= ?{$includedSql}{$filterSql}{$parentSql}
        ";
        $conversions = 0;
        $optins = 0;
        $revenue = 0.0;
        $convTypes = 'ssiss' . $filterTypes . $parentTypes;
        $convParams = array_merge([$utcFrom, $cvTo, $campaignId, $utcFrom, $utcTo], $filterParams, $parentParams);
        $convStmt = $this->db->prepare($convSql);
        if ($convStmt !== false) {
            $convStmt->bind_param($convTypes, ...$convParams);
            $convStmt->execute();
            $convRow = $convStmt->get_result()->fetch_assoc() ?: [];
            $convStmt->close();
            $conversions = (int) ($convRow['conversions'] ?? 0);
            $optins = (int) ($convRow['optins'] ?? 0);
            $revenue = (float) ($convRow['revenue'] ?? 0);
        }

        return [
            'conversions' => $conversions,
            'optins' => $optins,
            'revenue' => $revenue,
        ];
    }

    /**
     * FORCE INDEX for a nest parent visitor COUNT. Prefer ts-leading composites;
     * language/isp indexes omit ts and must not be forced on a date-range scan.
     *
     * @param list<array{dimension: string, value: string}> $parentPath
     */
    private function nestParentCountForceIndex(array $parentPath): string
    {
        if ($parentPath === []) {
            return ClicksIndexHints::singleCampaignRangeForce($this->db);
        }
        $parentDim = CampaignStatsExpressions::unwrapDimensionKey(
            (string) ($parentPath[count($parentPath) - 1]['dimension'] ?? '')
        );
        if ($parentDim === 'landing') {
            $cover = ClicksIndexHints::forceIndex($this->db, ClicksIndexHints::TS_STATS_COVER);
            if ($cover !== '') {
                return $cover;
            }
        }
        $dimIndex = $this->campaignTsCompositeIndexForDim($parentDim);
        if ($dimIndex !== null) {
            $force = ClicksIndexHints::forceIndex($this->db, $dimIndex);
            if ($force !== '') {
                return $force;
            }
        }

        return ClicksIndexHints::singleCampaignRangeForce($this->db);
    }

    /**
     * Campaign + ts + dim composites from migrations 118–119 / Meta generated columns.
     * ISP / Connection Type / Language must include ts: the older campaign+dim
     * indexes walk every historical click for the campaign on a date-range COUNT.
     */
    private function campaignTsCompositeIndexForDim(string $dim): ?string
    {
        return match ($dim) {
            'offer' => ClicksIndexHints::CAMPAIGN_TS_OFFER,
            'country' => 'idx_clicks_campaign_ts_country',
            'region' => 'idx_clicks_campaign_ts_region',
            'city' => 'idx_clicks_campaign_ts_city',
            'device' => 'idx_clicks_campaign_ts_device',
            'device_brand' => 'idx_clicks_campaign_ts_device_brand',
            'device_model' => 'idx_clicks_campaign_ts_device_model',
            'os' => 'idx_clicks_campaign_ts_os',
            'os_version' => 'idx_clicks_campaign_ts_os_version',
            'browser' => 'idx_clicks_campaign_ts_browser',
            'browser_version' => 'idx_clicks_campaign_ts_browser_version',
            'isp' => 'idx_clicks_campaign_ts_isp',
            'connection_type' => 'idx_clicks_campaign_ts_connection_type',
            'language' => 'idx_clicks_campaign_ts_language',
            'ip' => 'idx_clicks_campaign_ts_ip',
            'ad_name' => 'idx_clicks_campaign_ts_ad_name_value',
            'adset_name' => 'idx_clicks_campaign_ts_adset_name_value',
            'ad_id' => 'idx_clicks_campaign_ts_ad_id',
            'adset_id' => 'idx_clicks_campaign_ts_adset_id',
            default => null,
        };
    }

    /**
     * Timezone-accurate summary via covering index (no COUNT DISTINCT / fat joins).
     * Optional $parentPath scopes totals to a nest (proportional child metrics).
     *
     * @param list<array{dimension: string, value: string}> $parentPath
     * @return array{visitors: int, lp_clicks: int, direct_clicks: int, conversions: int, manual_cost: float, revenue: float}|null
     */
    private function queryLeanSummaryTotals(
        int $campaignId,
        string $utcFrom,
        string $utcTo,
        CampaignStatsQueryFilters $filters,
        array $parentPath = [],
        string $timezoneOffset = '+00:00'
    ): ?array {
        [$parentSql, $parentParams, $parentTypes] = $this->buildParentFilterSql($parentPath, $timezoneOffset);
        $hasExclusionFlag = StatsExclusionFlag::columnExists($this->db, 'clicks');
        [$filterSql, $filterTypes, $filterParams] = $filters->clickFilterSql($this->db, 'cl', $this->activeFilterKeys);

        // Filters / nest parents read columns the cover omits. COUNT(*) on the
        // matching ts composite, then share campaign lp/cost — never SUM(lp_click)
        // on idx_campaign_ts with exclude_from_stats (fat lookups, ~20s / 100k).
        if ($parentPath !== [] || $filters->hasActiveFilters()) {
            $scoped = $this->queryLeanScopedShareTotals(
                $campaignId,
                $utcFrom,
                $utcTo,
                $filters,
                $parentPath,
                $timezoneOffset,
                $parentSql,
                $parentParams,
                $parentTypes,
                $filterSql,
                $filterTypes,
                $filterParams
            );
            if ($scoped !== null) {
                return $scoped;
            }
        }

        // Prefer cover when we need exclude + lp_click + cost in one pass: those columns
        // live on idx_clicks_ts_stats_cover. Putting exclude_from_stats on idx_campaign_ts
        // forces fat row lookups (~8s / 75k) and breaks Offer proportional lean.
        // Nest under offer keeps the offer composite (parent filter selectivity).
        // Other nest parents stay on campaign_ts for SUM(lp_click)/SUM(cost): those
        // columns are not on the dim ts composites. A token filter reads columns
        // cover omits, so keep that scan on one campaign.
        $useCoverTotals = $hasExclusionFlag && $parentPath === []
            && !($filters->hasTokenFilter() && in_array($filters->tokenParam, $this->activeFilterKeys, true))
            && ClicksIndexHints::forceIndex($this->db, ClicksIndexHints::TS_STATS_COVER) !== '';
        if ($parentPath !== []) {
            if ($this->parentPathIsOnlyOfferOrLanding($parentPath)) {
                $parentDim = (string) ($parentPath[count($parentPath) - 1]['dimension'] ?? 'offer');
                $force = $this->leanBreakdownForceIndex($parentDim !== '' ? $parentDim : 'offer', $parentPath);
            } else {
                $force = ClicksIndexHints::singleCampaignRangeForce($this->db);
            }
        } elseif ($useCoverTotals) {
            $force = ClicksIndexHints::multiCampaignCoverForce($this->db);
        } else {
            $force = ClicksIndexHints::singleCampaignRangeForce($this->db);
        }

        if ($useCoverTotals) {
            // Cover is index-only with exclude equality — no CASE on exclude needed.
            $sql = "
                SELECT COUNT(*) AS visitors,
                       SUM(CASE WHEN cl.lp_click = 1 AND cl.landing_page_id IS NOT NULL THEN 1 ELSE 0 END) AS lp_clicks,
                       SUM(CASE WHEN cl.lp_click = 1 AND cl.landing_page_id IS NULL THEN 1 ELSE 0 END) AS direct_clicks,
                       0 AS bot_clicks,
                       COALESCE(SUM(cl.cost), 0) AS manual_cost
                FROM clicks cl{$force}
                WHERE cl.campaign_id = ? AND cl.ts >= ? AND cl.ts <= ?
                  AND cl.exclude_from_stats = 0{$filterSql}{$parentSql}
            ";
        } elseif ($hasExclusionFlag) {
            $sql = "
                SELECT SUM(CASE WHEN cl.exclude_from_stats = 0 THEN 1 ELSE 0 END) AS visitors,
                       SUM(CASE WHEN cl.exclude_from_stats = 0 AND cl.lp_click = 1 AND cl.landing_page_id IS NOT NULL THEN 1 ELSE 0 END) AS lp_clicks,
                       SUM(CASE WHEN cl.exclude_from_stats = 0 AND cl.lp_click = 1 AND cl.landing_page_id IS NULL THEN 1 ELSE 0 END) AS direct_clicks,
                       SUM(CASE WHEN cl.exclude_from_stats = 1 THEN 1 ELSE 0 END) AS bot_clicks,
                       COALESCE(SUM(CASE WHEN cl.exclude_from_stats = 0 THEN cl.cost ELSE 0 END), 0) AS manual_cost
                FROM clicks cl{$force}
                WHERE cl.campaign_id = ? AND cl.ts >= ? AND cl.ts <= ?{$filterSql}{$parentSql}
            ";
        } else {
            $sql = "
                SELECT COUNT(*) AS visitors,
                       SUM(CASE WHEN cl.lp_click = 1 AND cl.landing_page_id IS NOT NULL THEN 1 ELSE 0 END) AS lp_clicks,
                       SUM(CASE WHEN cl.lp_click = 1 AND cl.landing_page_id IS NULL THEN 1 ELSE 0 END) AS direct_clicks,
                       0 AS bot_clicks,
                       COALESCE(SUM(cl.cost), 0) AS manual_cost
                FROM clicks cl{$force}
                WHERE cl.campaign_id = ? AND cl.ts >= ? AND cl.ts <= ?{$filterSql}{$parentSql}
            ";
        }

        $types = 'iss' . $filterTypes . $parentTypes;
        $params = array_merge([$campaignId, $utcFrom, $utcTo], $filterParams, $parentParams);
        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            return null;
        }
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc() ?: [];
        $stmt->close();

        $includedSql = $hasExclusionFlag ? ' AND cl.exclude_from_stats = 0' : '';
        // Drive from conversions (idx_ts) then filter to this campaign's click window.
        // Clicks-first + cover/campaign_ts was ~8s / 75k (PK lookup per click); conv-first
        // is ~0.5s for the same window. Keep cl.ts as attribution; widen cv.ts for delayed
        // postbacks so idx_ts still bounds the scan.
        $convCount = ConversionStatsClassifier::conversionCountCaseSql('cv.event_key', $this->db);
        $optCount = ConversionStatsClassifier::optinCountCaseSql('cv.event_key');
        $revCase = ConversionStatsClassifier::conversionRevenueCaseSql(
            'cv.event_key',
            $this->conversionAmountSql('cv'),
            $this->db
        );
        $cvTo = gmdate('Y-m-d H:i:s', strtotime($utcTo . ' UTC') + 14 * 86400);
        $convForce = $this->conversionsTsForceIndex();
        $convSql = "
            SELECT COALESCE(SUM({$convCount}), 0) AS conversions,
                   COALESCE(SUM({$optCount}), 0) AS optins,
                   COALESCE(SUM({$revCase}), 0) AS revenue
            FROM conversions cv{$convForce}
            INNER JOIN clicks cl ON cl.click_id = cv.click_id
            WHERE cv.ts >= ? AND cv.ts <= ?
              AND cl.campaign_id = ? AND cl.ts >= ? AND cl.ts <= ?{$includedSql}{$filterSql}{$parentSql}
        ";
        $conversions = 0;
        $optins = 0;
        $revenue = 0.0;
        $convTypes = 'ssiss' . $filterTypes . $parentTypes;
        $convParams = array_merge([$utcFrom, $cvTo, $campaignId, $utcFrom, $utcTo], $filterParams, $parentParams);
        $convStmt = $this->db->prepare($convSql);
        if ($convStmt !== false) {
            $convStmt->bind_param($convTypes, ...$convParams);
            $convStmt->execute();
            $convRow = $convStmt->get_result()->fetch_assoc() ?: [];
            $convStmt->close();
            $conversions = (int) ($convRow['conversions'] ?? 0);
            $optins = (int) ($convRow['optins'] ?? 0);
            $revenue = (float) ($convRow['revenue'] ?? 0);
        }

        return [
            'visitors' => (int) ($row['visitors'] ?? 0),
            'lp_clicks' => (int) ($row['lp_clicks'] ?? 0),
            'direct_clicks' => (int) ($row['direct_clicks'] ?? 0),
            'conversions' => $conversions,
            'optins' => $optins,
            'bot_clicks' => (int) ($row['bot_clicks'] ?? 0),
            'manual_cost' => (float) ($row['manual_cost'] ?? 0),
            'revenue' => $revenue,
        ];
    }

    /**
     * Filtered / nested totals: index-only visitor COUNT, campaign lp/cost share,
     * conversions-first. Avoids SUM(lp_click)/SUM(cost) fat lookups.
     *
     * @param list<array{dimension: string, value: string}> $parentPath
     * @param list<mixed> $parentParams
     * @param list<mixed> $filterParams
     * @return array{visitors: int, lp_clicks: int, direct_clicks: int, conversions: int, manual_cost: float, revenue: float}|null
     */
    private function queryLeanScopedShareTotals(
        int $campaignId,
        string $utcFrom,
        string $utcTo,
        CampaignStatsQueryFilters $filters,
        array $parentPath,
        string $timezoneOffset,
        string $parentSql,
        array $parentParams,
        string $parentTypes,
        string $filterSql,
        string $filterTypes,
        array $filterParams
    ): ?array {
        unset($filterSql, $filterTypes, $filterParams);
        $campaignTotals = $this->queryLeanSummaryTotals(
            $campaignId,
            $utcFrom,
            $utcTo,
            new CampaignStatsQueryFilters(),
            [],
            $timezoneOffset
        );
        if ($campaignTotals === null) {
            return null;
        }

        [$leanFilterSql, $leanFilterTypes, $leanFilterParams] = $filters->clickFilterSql(
            $this->db,
            'cl',
            $this->activeFilterKeys,
            false
        );
        $force = $this->leanScopedCountForce($filters, $parentPath);
        $includedSql = $this->leanIncludedExclusionSql($force, $campaignId, $utcFrom, $utcTo);
        $sql = "
            SELECT COUNT(*) AS visitors
            FROM clicks cl{$force}
            WHERE cl.campaign_id = ? AND cl.ts >= ? AND cl.ts <= ?{$includedSql}{$leanFilterSql}{$parentSql}
        ";
        $types = 'iss' . $leanFilterTypes . $parentTypes;
        $params = array_merge([$campaignId, $utcFrom, $utcTo], $leanFilterParams, $parentParams);
        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            return null;
        }
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc() ?: [];
        $stmt->close();
        $visitors = (int) ($row['visitors'] ?? 0);
        if ($includedSql === '') {
            $visitors -= $this->countExcludedLeanClicks(
                $campaignId,
                $utcFrom,
                $utcTo,
                $leanFilterSql,
                $leanFilterTypes,
                $leanFilterParams,
                $parentSql,
                $parentTypes,
                $parentParams
            );
        }
        $visitors = max(0, $visitors);

        $parentConv = $this->queryLeanParentConversionTotals(
            $campaignId,
            $utcFrom,
            $utcTo,
            $filters,
            $parentPath,
            $timezoneOffset
        );
        $allVisitors = (int) ($campaignTotals['visitors'] ?? 0);
        $share = ($allVisitors > 0) ? ($visitors / $allVisitors) : 0.0;

        return [
            'visitors' => $visitors,
            'lp_clicks' => (int) round(((int) ($campaignTotals['lp_clicks'] ?? 0)) * $share),
            'direct_clicks' => (int) round(((int) ($campaignTotals['direct_clicks'] ?? 0)) * $share),
            'conversions' => (int) ($parentConv['conversions'] ?? 0),
            'optins' => (int) ($parentConv['optins'] ?? 0),
            'bot_clicks' => 0,
            'manual_cost' => round(((float) ($campaignTotals['manual_cost'] ?? 0)) * $share, 4),
            'revenue' => (float) ($parentConv['revenue'] ?? 0),
        ];
    }

    /**
     * FORCE INDEX for a filtered or nested visitor COUNT.
     *
     * @param list<array{dimension: string, value: string}> $parentPath
     */
    private function leanScopedCountForce(CampaignStatsQueryFilters $filters, array $parentPath): string
    {
        if ($parentPath !== []) {
            return $this->nestParentCountForceIndex($parentPath);
        }
        if ($filters->hasTokenFilter()) {
            $index = $this->campaignTsCompositeIndexForDim(
                CampaignStatsExpressions::unwrapDimensionKey((string) $filters->tokenParam)
            );
            if ($index !== null) {
                $force = ClicksIndexHints::forceIndex($this->db, $index);
                if ($force !== '') {
                    return $force;
                }
            }
        }
        if ($filters->offerId !== null) {
            $force = ClicksIndexHints::forceIndex($this->db, ClicksIndexHints::CAMPAIGN_TS_OFFER);
            if ($force !== '') {
                return $force;
            }
        }
        if ($filters->landingPageId !== null) {
            $force = ClicksIndexHints::forceIndex($this->db, ClicksIndexHints::TS_STATS_COVER);
            if ($force !== '') {
                return $force;
            }
        }

        return ClicksIndexHints::singleCampaignRangeForce($this->db);
    }

    /**
     * FORCE INDEX for multi-dim flat COUNT(*). Prefer the first dim ts composite.
     *
     * @param list<string> $dimensions
     */
    private function leanFlatForceIndex(array $dimensions, CampaignStatsQueryFilters $filters): string
    {
        if ($filters->hasTokenFilter()) {
            $filterIndex = $this->campaignTsCompositeIndexForDim(
                CampaignStatsExpressions::unwrapDimensionKey((string) $filters->tokenParam)
            );
            if ($filterIndex !== null) {
                $force = ClicksIndexHints::forceIndex($this->db, $filterIndex);
                if ($force !== '') {
                    return $force;
                }
            }
        }
        $first = CampaignStatsExpressions::unwrapDimensionKey((string) ($dimensions[0] ?? ''));
        if ($first === 'landing') {
            $cover = ClicksIndexHints::forceIndex($this->db, ClicksIndexHints::TS_STATS_COVER);
            if ($cover !== '') {
                return $cover;
            }
        }
        $index = $this->campaignTsCompositeIndexForDim($first);
        if ($index !== null) {
            $force = ClicksIndexHints::forceIndex($this->db, $index);
            if ($force !== '') {
                return $force;
            }
        }
        if ($first === 'offer') {
            $force = ClicksIndexHints::forceIndex($this->db, ClicksIndexHints::CAMPAIGN_TS_OFFER);
            if ($force !== '') {
                return $force;
            }
        }

        return ClicksIndexHints::singleCampaignRangeForce($this->db);
    }

    /**
     * Filtered KPI cost: share the unfiltered campaign total by visitor grain.
     *
     * @param array<string, mixed> $lean
     * @param array<string, mixed>|null $campaign
     */
    private function filteredSummaryCostOverride(
        int $campaignId,
        string $dateFrom,
        string $dateTo,
        string $timezone,
        array $lean,
        ?array $campaign
    ): ?float {
        if (!$this->campaignUsesIntegratedApiCost($campaign)) {
            return (float) ($lean['manual_cost'] ?? 0);
        }
        $unfiltered = $this->getSummary($campaignId, $dateFrom, $dateTo, $timezone, new CampaignStatsQueryFilters());
        $allVisitors = (int) ($unfiltered['visitors'] ?? 0);
        $share = $allVisitors > 0 ? ((int) ($lean['visitors'] ?? 0) / $allVisitors) : 0.0;

        return round(((float) ($unfiltered['cost'] ?? 0)) * $share, 4);
    }

    /**
     * Put filtered campaign cost onto lean breakdown rows by visitor share.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<string, mixed>|null $campaign
     * @return list<array<string, mixed>>
     */
    private function shareFilteredCostOnBreakdownRows(
        int $campaignId,
        string $dateFrom,
        string $dateTo,
        string $timezone,
        CampaignStatsQueryFilters $filters,
        array $rows,
        ?array $campaign
    ): array {
        $summary = $this->getSummary($campaignId, $dateFrom, $dateTo, $timezone, $filters);
        $cost = (float) ($summary['cost'] ?? 0);
        $visitorSum = 0;
        foreach ($rows as $row) {
            $visitorSum += (int) ($row['clicks'] ?? $row['visitors'] ?? 0);
        }
        if ($visitorSum <= 0) {
            return $rows;
        }
        foreach ($rows as &$row) {
            $visitors = (int) ($row['clicks'] ?? $row['visitors'] ?? 0);
            $rowCost = round($cost * ($visitors / $visitorSum), 4);
            $row['cost'] = $rowCost;
            $row['manual_cost'] = $rowCost;
            $revenue = (float) ($row['revenue'] ?? 0);
            $row['profit'] = $revenue - $rowCost;
            $row['roi'] = $rowCost > 0 ? (($revenue - $rowCost) / $rowCost) * 100 : 0.0;
        }
        unset($row, $campaign);

        return $rows;
    }

    /**
     * Covering id scans + PHP GROUP BY when nest/filter/flat needs a column the
     * forced index does not cover. Fat-reading a second dim on 50k+ rows hits
     * max_statement_time (~22s / 72k).
     *
     * @param list<string> $dimensions
     * @param list<array{dimension: string, value: string}> $parentPath
     * @param list<string> $filterKeys
     * @return array<string, array<string, mixed>>
     */
    private function queryLeanCoveringBreakdownCounts(
        int $campaignId,
        string $utcFrom,
        string $utcTo,
        string $userTimezone,
        array $dimensions,
        array $parentPath,
        CampaignStatsQueryFilters $filters,
        array $filterKeys
    ): array {
        $ids = $this->scanCoveringClickIds($campaignId, $utcFrom, $utcTo);
        if ($ids === []) {
            return [];
        }
        $excluded = $this->scanExcludedClickIdSet($campaignId, $utcFrom, $utcTo);
        $maps = [];
        $needed = $dimensions;
        foreach ($parentPath as $parent) {
            $needed[] = (string) ($parent['dimension'] ?? '');
        }
        if ($filters->hasTokenFilter() && in_array((string) $filters->tokenParam, $filterKeys, true)) {
            $needed[] = (string) $filters->tokenParam;
        }
        if ($filters->offerId !== null) {
            $needed[] = 'offer';
        }
        if ($filters->landingPageId !== null) {
            $needed[] = 'landing';
        }
        foreach (array_unique($needed) as $dim) {
            if ($dim === '') {
                continue;
            }
            $maps[$dim] = $this->scanCoveringDimMap($campaignId, $utcFrom, $utcTo, $dim, $userTimezone);
        }

        $byKey = [];
        $multi = count($dimensions) > 1;
        foreach ($ids as $id) {
            if (isset($excluded[$id])) {
                $botParts = [];
                foreach ($dimensions as $dim) {
                    $botParts[] = CampaignStatsExpressions::normalizeGroupValue($maps[$dim][$id] ?? 'N/A');
                }
                $botKey = $multi ? implode("\x1f", $botParts) : ($botParts[0] ?? 'N/A');
                $this->leanBots[$botKey] = ($this->leanBots[$botKey] ?? 0) + 1;
                continue;
            }
            $keep = true;
            foreach ($parentPath as $parent) {
                $pDim = (string) ($parent['dimension'] ?? '');
                $pVal = (string) ($parent['value'] ?? '');
                if ($pDim === '') {
                    continue;
                }
                if (!$this->coveringValueMatches($maps[$pDim][$id] ?? 'N/A', $pVal, $pDim)) {
                    $keep = false;
                    break;
                }
            }
            if (!$keep) {
                continue;
            }
            if ($filters->offerId !== null && (string) ($maps['offer'][$id] ?? 'N/A') !== (string) $filters->offerId) {
                continue;
            }
            if ($filters->landingPageId !== null && (string) ($maps['landing'][$id] ?? 'N/A') !== (string) $filters->landingPageId) {
                continue;
            }
            if ($filters->hasTokenFilter() && in_array((string) $filters->tokenParam, $filterKeys, true)) {
                $tokenDim = (string) $filters->tokenParam;
                if (!$this->coveringValueMatches($maps[$tokenDim][$id] ?? 'N/A', (string) $filters->tokenValue, $tokenDim)) {
                    continue;
                }
            }
            $keyParts = [];
            $dimValues = [];
            $nameParts = [];
            foreach ($dimensions as $dim) {
                $key = (string) ($maps[$dim][$id] ?? 'N/A');
                $keyParts[] = $key;
                $dimValues[] = ['dimension' => $dim, 'key' => $key, 'name' => $key];
                $nameParts[] = $key;
            }
            $composite = $multi ? implode("\x1f", $keyParts) : $keyParts[0];
            if (!isset($byKey[$composite])) {
                $byKey[$composite] = [
                    'group_key' => $composite,
                    'group_label' => $multi ? implode(' › ', $nameParts) : null,
                    'clicks' => 0,
                    'lp_clicks' => 0,
                    'direct_clicks' => 0,
                    'conversions' => 0,
                    'manual_cost' => 0.0,
                    'fb_cost' => 0.0,
                    'ga_cost' => 0.0,
                    'revenue' => 0.0,
                ];
                if ($multi) {
                    $byKey[$composite]['dim_values'] = $dimValues;
                }
            }
            $byKey[$composite]['clicks']++;
        }

        return $byKey;
    }

    private function coveringValueMatches(string $actual, string $expected, string $dim): bool
    {
        $expected = trim($expected);
        if ($dim === 'offer' || $dim === 'landing') {
            if ($expected === '' || strcasecmp($expected, 'N/A') === 0) {
                return $actual === 'N/A';
            }

            return $actual === (string) (int) $expected;
        }
        if ($expected === '' || strcasecmp($expected, 'N/A') === 0) {
            return $actual === 'N/A';
        }

        return strcasecmp($actual, $expected) === 0 || $actual === $expected;
    }

    /**
     * @return list<int>
     */
    private function scanCoveringClickIds(int $campaignId, string $utcFrom, string $utcTo): array
    {
        $force = ClicksIndexHints::singleCampaignRangeForce($this->db);
        $sql = "SELECT cl.id FROM clicks cl{$force} WHERE cl.campaign_id = ? AND cl.ts >= ? AND cl.ts <= ?";
        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            return [];
        }
        $stmt->bind_param('iss', $campaignId, $utcFrom, $utcTo);
        $stmt->execute();
        $result = $stmt->get_result();
        $ids = [];
        while ($row = $result->fetch_row()) {
            $ids[] = (int) $row[0];
        }
        $stmt->close();

        return $ids;
    }

    /**
     * @return array<int, true>
     */
    private function scanExcludedClickIdSet(int $campaignId, string $utcFrom, string $utcTo): array
    {
        if (!StatsExclusionFlag::columnExists($this->db, 'clicks')
            || !$this->rangeHasExcludedClicks($campaignId, $utcFrom, $utcTo)
        ) {
            return [];
        }
        $force = ClicksIndexHints::forceIndex($this->db, ClicksIndexHints::TS_STATS_COVER);
        if ($force === '') {
            $force = ClicksIndexHints::singleCampaignRangeForce($this->db);
        }
        $sql = "
            SELECT cl.id
            FROM clicks cl{$force}
            WHERE cl.exclude_from_stats = 1 AND cl.ts >= ? AND cl.ts <= ? AND cl.campaign_id = ?
        ";
        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            return [];
        }
        $stmt->bind_param('ssi', $utcFrom, $utcTo, $campaignId);
        $stmt->execute();
        $result = $stmt->get_result();
        $ids = [];
        while ($row = $result->fetch_row()) {
            $ids[(int) $row[0]] = true;
        }
        $stmt->close();

        return $ids;
    }

    /**
     * @return array<int, string>
     */
    private function scanCoveringDimMap(
        int $campaignId,
        string $utcFrom,
        string $utcTo,
        string $dim,
        string $userTimezone
    ): array {
        $unwrapped = CampaignStatsExpressions::unwrapDimensionKey($dim);
        $parts = CampaignStatsExpressions::groupKeyParts($dim, CampaignStatsExpressions::mysqlTimezoneOffset($userTimezone));
        $usesJson = str_contains($parts['expr'], 'JSON_EXTRACT') || str_contains($parts['expr'], 'extra_json');
        if ($usesJson) {
            return $this->scanJsonTokenDimMap($campaignId, $utcFrom, $utcTo, $parts['expr']);
        }

        $select = 'cl.id';
        $force = ClicksIndexHints::singleCampaignRangeForce($this->db);
        $coverLanding = false;
        if ($unwrapped === 'offer') {
            $select .= ', cl.offer_id AS dim_val';
            $offerForce = ClicksIndexHints::forceIndex($this->db, ClicksIndexHints::CAMPAIGN_TS_OFFER);
            if ($offerForce !== '') {
                $force = $offerForce;
            }
        } elseif ($unwrapped === 'landing') {
            $select .= ', cl.landing_page_id AS dim_val';
            $cover = ClicksIndexHints::forceIndex($this->db, ClicksIndexHints::TS_STATS_COVER);
            if ($cover !== '') {
                $force = $cover;
                $coverLanding = true;
            }
        } elseif (in_array($unwrapped, ['date', 'hour', 'week', 'day_of_week'], true)) {
            $select .= ', cl.ts AS dim_val';
        } elseif (isset(CampaignStatsExpressions::BUILTIN_COLUMN_MAP[$unwrapped])) {
            $col = CampaignStatsExpressions::BUILTIN_COLUMN_MAP[$unwrapped];
            $select .= ', ' . $col . ' AS dim_val';
            $index = $this->campaignTsCompositeIndexForDim($unwrapped);
            if ($index !== null) {
                $dimForce = ClicksIndexHints::forceIndex($this->db, $index);
                if ($dimForce !== '') {
                    $force = $dimForce;
                }
            }
        } elseif ($unwrapped === 'ad_id' || $unwrapped === 'adset_id') {
            $select .= ', cl.' . $unwrapped . ' AS dim_val';
            $index = $this->campaignTsCompositeIndexForDim($unwrapped);
            if ($index !== null) {
                $dimForce = ClicksIndexHints::forceIndex($this->db, $index);
                if ($dimForce !== '') {
                    $force = $dimForce;
                }
            }
        } elseif ($unwrapped === 'ad_name' || $unwrapped === 'adset_name') {
            $col = $unwrapped === 'ad_name' ? 'cl.ad_name_value' : 'cl.adset_name_value';
            $select .= ', ' . $col . ' AS dim_val';
            $index = $this->campaignTsCompositeIndexForDim($unwrapped);
            if ($index !== null) {
                $dimForce = ClicksIndexHints::forceIndex($this->db, $index);
                if ($dimForce !== '') {
                    $force = $dimForce;
                }
            }
        } else {
            $select .= ', NULL AS dim_val';
        }

        $excl = $coverLanding && StatsExclusionFlag::columnExists($this->db, 'clicks')
            ? ' AND cl.exclude_from_stats = 0'
            : '';
        $sql = "SELECT {$select} FROM clicks cl{$force} WHERE cl.campaign_id = ? AND cl.ts >= ? AND cl.ts <= ?{$excl}";
        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            return [];
        }
        $stmt->bind_param('iss', $campaignId, $utcFrom, $utcTo);
        $stmt->execute();
        $result = $stmt->get_result();
        $map = [];
        $tz = null;
        if (in_array($unwrapped, ['date', 'hour', 'week', 'day_of_week'], true)) {
            try {
                $tz = new \DateTimeZone($userTimezone);
            } catch (\Exception $e) {
                $tz = new \DateTimeZone('UTC');
            }
        }
        while ($row = $result->fetch_assoc()) {
            $id = (int) ($row['id'] ?? 0);
            if ($id < 1) {
                continue;
            }
            $map[$id] = $this->coveringDimValue($unwrapped, $row['dim_val'] ?? null, $tz);
        }
        $stmt->close();

        return $map;
    }

    private function coveringDimValue(string $dim, mixed $raw, ?\DateTimeZone $tz): string
    {
        if (in_array($dim, ['date', 'hour', 'week', 'day_of_week'], true)) {
            try {
                $utc = new \DateTimeImmutable((string) $raw, new \DateTimeZone('UTC'));
                $local = $tz !== null ? $utc->setTimezone($tz) : $utc;
            } catch (\Exception $e) {
                return 'N/A';
            }
            if ($dim === 'date') {
                return $local->format('Y-m-d');
            }
            if ($dim === 'hour') {
                return (string) (int) $local->format('G');
            }
            if ($dim === 'day_of_week') {
                return (string) (((int) $local->format('N')) - 1);
            }
            $monday = $local->modify('monday this week');

            return $monday->format('Y-m-d');
        }
        if ($dim === 'offer' || $dim === 'landing') {
            if ($raw === null || $raw === '' || (int) $raw < 1) {
                return 'N/A';
            }

            return (string) (int) $raw;
        }
        $val = trim((string) ($raw ?? ''));

        return $val === '' ? 'N/A' : $val;
    }

    /**
     * @return array<int, string>
     */
    private function scanJsonTokenDimMap(int $campaignId, string $utcFrom, string $utcTo, string $groupExpr): array
    {
        $ids = $this->scanCoveringClickIds($campaignId, $utcFrom, $utcTo);
        sort($ids, SORT_NUMERIC);
        $map = [];
        foreach (array_chunk($ids, 2000) as $chunk) {
            $in = implode(',', $chunk);
            $sql = "SELECT cl.id, {$groupExpr} AS group_key FROM clicks cl WHERE cl.id IN ({$in})";
            $res = $this->db->query($sql);
            if ($res === false) {
                continue;
            }
            while ($row = $res->fetch_assoc()) {
                $map[(int) $row['id']] = CampaignStatsExpressions::normalizeGroupValue((string) ($row['group_key'] ?? 'N/A'));
            }
            $res->free();
        }

        return $map;
    }

    /**
     * Fast raw breakdown: covering/index-only GROUP BY + COUNT(*), conversions in a second
     * pass. Avoids COUNT(DISTINCT), full conversions derived table, and fat extra_json reads.
     *
     * @param list<array{dimension: string, value: string}> $parentPath
     * @param list<string> $filterKeys
     * @return list<array<string, mixed>>
     */
    private function queryLeanBreakdownAggregateRows(
        int $campaignId,
        string $groupBy,
        string $utcFrom,
        string $utcTo,
        string $userTimezone,
        string $dateFrom,
        string $dateTo,
        array $parentPath,
        CampaignStatsQueryFilters $filters,
        array $filterKeys
    ): array {
        $timezoneOffset = CampaignStatsExpressions::mysqlTimezoneOffset($userTimezone, $dateFrom);
        $parts = CampaignStatsExpressions::groupKeyParts($groupBy, $timezoneOffset);
        $groupExpr = $parts['expr'];
        $labelExpr = $parts['label_expr'];
        $force = $this->leanBreakdownForceIndex($groupBy, $parentPath);
        if ($parentPath === [] && $filters->hasTokenFilter()) {
            $filterIndex = $this->campaignTsCompositeIndexForDim(
                CampaignStatsExpressions::unwrapDimensionKey((string) $filters->tokenParam)
            );
            if ($filterIndex !== null) {
                $filterForce = ClicksIndexHints::forceIndex($this->db, $filterIndex);
                if ($filterForce !== '') {
                    $force = $filterForce;
                }
            }
        }
        // Cover leads with exclude_from_stats — always equality-filter when forcing it.
        // Other indexes omit that column; COUNT stays index-only, then excluded buckets are subtracted.
        $includedSql = $this->leanIncludedExclusionSql($force, $campaignId, $utcFrom, $utcTo);

        $dim = CampaignStatsExpressions::unwrapDimensionKey($groupBy);
        // ALL lean breakdown dims use COUNT(*) + proportional campaign totals.
        // SUM(lp_click)/SUM(cost) on idx_campaign_ts forces fat row lookups (~8s/75k) and
        // a second clicks→conversions join doubles that past max_statement_time (Hermes
        // "Couldn't load breakdown"). Cover/offer/time indexes stay index-only for COUNT(*);
        // lp/cost/conv come from queryBreakdownShareTotals (summary when eligible, else lean cover + conv-first).
        $indexOnlyCounts = true;
        $skipLabelJoin = in_array($dim, ['offer', 'landing'], true);

        $selectLabel = ($labelExpr !== null && !$skipLabelJoin)
            ? ", {$labelExpr} AS group_label"
            : ', NULL AS group_label';
        $joinOffer = ($groupBy === 'offer' && !$skipLabelJoin)
            ? 'LEFT JOIN offers o ON o.id = cl.offer_id'
            : '';
        $joinLp = ($groupBy === 'landing' && !$skipLabelJoin)
            ? 'LEFT JOIN landing_pages lp ON lp.id = cl.landing_page_id'
            : '';
        $groupBySql = $skipLabelJoin
            ? $groupExpr
            : ($groupExpr . ($labelExpr !== null ? ", {$labelExpr}" : ''));

        [$parentSql, $parentParams, $parentTypes] = $this->buildParentFilterSql($parentPath, $timezoneOffset);
        // Do not let clickFilterSql inject exclude_from_stats — leanIncludedExclusionSql
        // owns that predicate (cover always; other indexes stay index-only).
        [$filterSql, $filterTypes, $filterParams] = $filters->clickFilterSql($this->db, 'cl', $filterKeys, false);

        // Landing L0 on cover: landing_page_id is in idx_clicks_ts_stats_cover — real
        // lp/cost aggregates stay index-only (more accurate than visitor-share).
        $coverDimMetrics = $dim === 'landing' && $parentPath === []
            && str_contains($force, ClicksIndexHints::TS_STATS_COVER);
        $usesJsonGroup = str_contains($groupExpr, 'JSON_EXTRACT') || str_contains($groupExpr, 'extra_json');
        $byKey = [];
        $usedJsonBatch = false;
        $usedCoveringJoin = false;
        $this->leanBots = [];
        $crossDimFilter = $filters->hasTokenFilter()
            && CampaignStatsExpressions::unwrapDimensionKey((string) $filters->tokenParam) !== $dim;
        $needsCoveringJoin = !$usesJsonGroup && !$coverDimMetrics && (
            $parentPath !== []
            || $crossDimFilter
            || ($filters->offerId !== null && $dim !== 'offer')
            || ($filters->landingPageId !== null && $dim !== 'landing')
        );
        if ($needsCoveringJoin) {
            $byKey = $this->queryLeanCoveringBreakdownCounts(
                $campaignId,
                $utcFrom,
                $utcTo,
                $userTimezone,
                [$groupBy],
                $parentPath,
                $filters,
                $filterKeys
            );
            $usedCoveringJoin = true;
        }
        if ($usesJsonGroup && !$coverDimMetrics) {
            $jsonCounts = $this->queryLeanJsonBreakdownCounts(
                $campaignId,
                $utcFrom,
                $utcTo,
                $groupExpr,
                $labelExpr,
                $force,
                $includedSql,
                $filterSql,
                $filterTypes,
                $filterParams,
                $parentSql,
                $parentTypes,
                $parentParams
            );
            if ($jsonCounts !== null) {
                $byKey = $jsonCounts;
                $usedJsonBatch = true;
            }
        }

        $this->leanBots = ($usedJsonBatch || $usedCoveringJoin) ? $this->leanBots : [];
        if (!$usedJsonBatch && !$usedCoveringJoin) {
        if ($coverDimMetrics) {
            $sql = "
                SELECT {$groupExpr} AS group_key
                       {$selectLabel},
                       COUNT(*) AS clicks,
                       SUM(CASE WHEN cl.lp_click = 1 AND cl.landing_page_id IS NOT NULL THEN 1 ELSE 0 END) AS lp_clicks,
                       SUM(CASE WHEN cl.lp_click = 1 AND cl.landing_page_id IS NULL THEN 1 ELSE 0 END) AS direct_clicks,
                       COALESCE(SUM(cl.cost), 0) AS manual_cost
                FROM clicks cl{$force}
                WHERE cl.campaign_id = ? AND cl.ts >= ? AND cl.ts <= ?{$includedSql}{$filterSql}
                {$parentSql}
                GROUP BY {$groupBySql}
            ";
        } else {
            $sql = "
                SELECT {$groupExpr} AS group_key
                       {$selectLabel},
                       COUNT(*) AS clicks,
                       0 AS lp_clicks,
                       0 AS direct_clicks,
                       0 AS manual_cost
                FROM clicks cl{$force}
                {$joinOffer}
                {$joinLp}
                WHERE cl.campaign_id = ? AND cl.ts >= ? AND cl.ts <= ?{$includedSql}{$filterSql}
                {$parentSql}
                GROUP BY {$groupBySql}
            ";
        }
        $types = 'iss' . $filterTypes . $parentTypes;
        $params = array_merge([$campaignId, $utcFrom, $utcTo], $filterParams, $parentParams);
        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            return [];
        }
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $result = $stmt->get_result();
        $byKey = [];
        while ($row = $result->fetch_assoc()) {
            $key = (string) ($row['group_key'] ?? 'N/A');
            $byKey[$key] = [
                'group_key' => $key,
                'group_label' => $row['group_label'] ?? null,
                'clicks' => (int) ($row['clicks'] ?? 0),
                'lp_clicks' => (int) ($row['lp_clicks'] ?? 0),
                'direct_clicks' => (int) ($row['direct_clicks'] ?? 0),
                'conversions' => 0,
                'manual_cost' => (float) ($row['manual_cost'] ?? 0),
                'fb_cost' => 0.0,
                'ga_cost' => 0.0,
                'revenue' => 0.0,
            ];
        }
        $stmt->close();
        }

        // Dim / campaign_ts COUNTs stay index-only. Subtract the excluded slice
        // instead of putting exclude_from_stats on an index that omits that column.
        // JSON PK fetch already skipped exclude_from_stats=1 rows.
        if (!$usedJsonBatch && !$usedCoveringJoin && !$coverDimMetrics && $includedSql === '' && $byKey !== []) {
            $this->subtractExcludedLeanBreakdownCounts(
                $byKey,
                $campaignId,
                $groupExpr,
                // Names are attached after the scan; this query has no label join.
                $skipLabelJoin ? null : $labelExpr,
                $groupBySql,
                $utcFrom,
                $utcTo,
                $filterSql,
                $filterTypes,
                $filterParams,
                $parentSql,
                $parentTypes,
                $parentParams
            );
        } elseif ($includedSql !== '' && $this->withBots && $this->rangeHasExcludedClicks($campaignId, $utcFrom, $utcTo)) {
            $this->leanBots = $this->botCounts->grouped(
                [$campaignId],
                $utcFrom,
                $utcTo,
                [$groupExpr],
                $filterSql . $parentSql,
                $filterTypes . $parentTypes,
                array_merge($filterParams, $parentParams)
            ) ?? [];
        }

        if ($skipLabelJoin && $dim === 'offer' && $byKey !== []) {
            $this->attachOfferLabelsToBreakdownKeys($byKey);
        }
        if ($skipLabelJoin && $dim === 'landing' && $byKey !== []) {
            $this->attachLandingLabelsToBreakdownKeys($byKey);
        }

        if ($byKey !== []) {
            // Nest expands must scope totals to the parent row. Campaign-wide share
            // makes Language → Zone ID (and other tracker × token nests) add up to
            // the campaign instead of the expanded parent.
            $shareParentPath = $parentPath;
            $scopedTotals = $this->queryBreakdownShareTotals(
                $campaignId,
                $utcFrom,
                $utcTo,
                $userTimezone,
                $dateFrom,
                $dateTo,
                $filters,
                $shareParentPath,
                $timezoneOffset
            );
            if ($scopedTotals !== null && !$coverDimMetrics) {
                $visitorSum = 0;
                foreach ($byKey as $row) {
                    $visitorSum += (int) $row['clicks'];
                }
                if ($visitorSum > 0) {
                    $lpTotal = (int) $scopedTotals['lp_clicks'];
                    $directTotal = (int) $scopedTotals['direct_clicks'];
                    $manualTotal = (float) $scopedTotals['manual_cost'];
                    foreach ($byKey as &$row) {
                        $share = $row['clicks'] / $visitorSum;
                        $row['lp_clicks'] = (int) round($lpTotal * $share);
                        $row['direct_clicks'] = (int) round($directTotal * $share);
                        $row['manual_cost'] = round($manualTotal * $share, 4);
                    }
                    unset($row);
                }
            }

            // Real per-bucket conversions when the group key is not JSON (conv-first ~0.5s).
            // JSON token dims stay on visitor-share at L0 to avoid extra_json scans.
            // Nested expands already filter to the parent, so JSON children can use conv-first.
            $usesJson = str_contains($groupExpr, 'JSON_EXTRACT') || str_contains($groupExpr, 'extra_json');
            if (!$usesJson || $parentPath !== []) {
                $this->attachLeanConversionBreakdownByGroup(
                    $byKey,
                    $groupExpr,
                    $campaignId,
                    $utcFrom,
                    $utcTo,
                    $force,
                    $includedSql,
                    $filterSql,
                    $filterTypes,
                    $filterParams,
                    $parentSql,
                    $parentTypes,
                    $parentParams
                );
            } elseif ($scopedTotals !== null) {
                $visitorSum = 0;
                foreach ($byKey as $row) {
                    $visitorSum += (int) $row['clicks'];
                }
                if ($visitorSum > 0) {
                    $convTotal = (int) $scopedTotals['conversions'];
                    $revTotal = (float) $scopedTotals['revenue'];
                    $optTotal = (int) ($scopedTotals['optins'] ?? 0);
                    foreach ($byKey as &$row) {
                        $share = $row['clicks'] / $visitorSum;
                        $row['conversions'] = (int) round($convTotal * $share);
                        $row['optins'] = (int) round($optTotal * $share);
                        $row['revenue'] = round($revTotal * $share, 4);
                    }
                    unset($row);
                }
            }
        }

        $rows = [];
        foreach ($byKey as $row) {
            $rows[] = $this->formatBreakdownRow($row);
        }

        return $rows;
    }

    /**
     * Lean flat multi-dimension GROUP BY (no scoped cost joins).
     *
     * @param list<string> $dimensions
     * @param list<string> $filterKeys
     * @return list<array<string, mixed>>
     */
    private function queryLeanFlatBreakdownAggregateRows(
        int $campaignId,
        array $dimensions,
        string $utcFrom,
        string $utcTo,
        string $userTimezone,
        string $dateFrom,
        string $dateTo,
        CampaignStatsQueryFilters $filters,
        array $filterKeys
    ): array {
        $timezoneOffset = CampaignStatsExpressions::mysqlTimezoneOffset($userTimezone, $dateFrom);
        $joinOffer = in_array('offer', $dimensions, true);
        $joinLp = in_array('landing', $dimensions, true);
        $joinSql = '';
        if ($joinOffer) {
            $joinSql .= ' LEFT JOIN offers o ON o.id = cl.offer_id';
        }
        if ($joinLp) {
            $joinSql .= ' LEFT JOIN landing_pages lp ON lp.id = cl.landing_page_id';
        }
        [$filterSql, $filterTypes, $filterParams] = $filters->clickFilterSql($this->db, 'cl', $filterKeys, false);
        $this->leanBots = [];
        // Multi-dim GROUP BY cannot stay index-only on a single ts composite.
        // Covering id scans + PHP GROUP BY avoid fat second-column lookups.
        $byKey = $this->queryLeanCoveringBreakdownCounts(
            $campaignId,
            $utcFrom,
            $utcTo,
            $userTimezone,
            $dimensions,
            [],
            $filters,
            $filterKeys
        );

        $convSelect = [];
        $convGroup = [];
        foreach ($dimensions as $i => $dim) {
            $parts = CampaignStatsExpressions::groupKeyParts($dim, $timezoneOffset);
            $convSelect[] = "{$parts['expr']} AS dim{$i}_key";
            $convGroup[] = $parts['expr'];
        }
        [$convSelectSql, $convWhere] = $this->leanConversionSelect();
        $cvTo = gmdate('Y-m-d H:i:s', strtotime($utcTo . ' UTC') + 14 * 86400);
        $convForce = $this->conversionsTsForceIndex();
        $convSql = '
            SELECT ' . implode(",\n                       ", $convSelect) . ',
                   ' . $convSelectSql . '
            FROM conversions cv' . $convForce . '
            INNER JOIN clicks cl ON cl.click_id = cv.click_id
            ' . $joinSql . '
            WHERE cv.ts >= ? AND cv.ts <= ?
              AND cl.campaign_id = ? AND cl.ts >= ? AND cl.ts <= ?' . $this->leanJoinExclusionSql() . $filterSql . '
              AND ' . $convWhere . '
            GROUP BY ' . implode(', ', $convGroup);
        $convTypes = 'ssiss' . $filterTypes;
        $convParams = array_merge([$utcFrom, $cvTo, $campaignId, $utcFrom, $utcTo], $filterParams);
        $convStmt = $this->db->prepare($convSql);
        if ($convStmt !== false) {
            $convStmt->bind_param($convTypes, ...$convParams);
            $convStmt->execute();
            $convRes = $convStmt->get_result();
            while ($row = $convRes->fetch_assoc()) {
                $keyParts = [];
                foreach ($dimensions as $i => $_) {
                    $keyParts[] = (string)($row["dim{$i}_key"] ?? 'N/A');
                }
                $composite = implode("\x1f", $keyParts);
                if (!isset($byKey[$composite])) {
                    if ((int) ($row['conversions'] ?? 0) === 0) {
                        continue;
                    }
                    $dimValues = [];
                    $nameParts = [];
                    foreach ($dimensions as $i => $dim) {
                        $key = (string) ($row["dim{$i}_key"] ?? 'N/A');
                        $display = $key;
                        if ($dim === 'hour' && ctype_digit($key)) {
                            $display = CampaignStatsExpressions::formatHourLabel((int) $key);
                        } elseif ($dim === 'day_of_week' && ctype_digit($key)) {
                            $display = CampaignStatsExpressions::formatDayOfWeekLabel((int) $key);
                        }
                        $dimValues[] = ['dimension' => $dim, 'key' => $key, 'name' => $display];
                        $nameParts[] = $display;
                    }
                    $byKey[$composite] = [
                        'group_key' => $composite,
                        'group_label' => implode(' › ', $nameParts),
                        'dim_values' => $dimValues,
                        'clicks' => 0,
                        'lp_clicks' => 0,
                        'direct_clicks' => 0,
                        'conversions' => 0,
                        'manual_cost' => 0.0,
                        'fb_cost' => 0.0,
                        'ga_cost' => 0.0,
                        'revenue' => 0.0,
                    ];
                }
                $byKey[$composite]['conversions'] = (int)($row['conversions'] ?? 0);
                $byKey[$composite]['optins'] = (int)($row['optins'] ?? 0);
                $byKey[$composite]['revenue'] = (float)($row['revenue'] ?? 0);
            }
            $convStmt->close();
        }

        if ($byKey !== []) {
            $scopedTotals = $this->queryBreakdownShareTotals(
                $campaignId,
                $utcFrom,
                $utcTo,
                $userTimezone,
                $dateFrom,
                $dateTo,
                $filters,
                [],
                $timezoneOffset
            );
            if ($scopedTotals !== null) {
                $visitorSum = 0;
                foreach ($byKey as $row) {
                    $visitorSum += (int) $row['clicks'];
                }
                if ($visitorSum > 0) {
                    $lpTotal = (int) $scopedTotals['lp_clicks'];
                    $directTotal = (int) $scopedTotals['direct_clicks'];
                    $manualTotal = (float) $scopedTotals['manual_cost'];
                    foreach ($byKey as &$row) {
                        $share = $row['clicks'] / $visitorSum;
                        $row['lp_clicks'] = (int) round($lpTotal * $share);
                        $row['direct_clicks'] = (int) round($directTotal * $share);
                        $row['manual_cost'] = round($manualTotal * $share, 4);
                    }
                    unset($row);
                }
            }
        }

        $rows = [];
        foreach ($byKey as $row) {
            $formatted = $this->formatBreakdownRow($row);
            $formatted['dim_values'] = $row['dim_values'];
            $rows[] = $formatted;
        }

        return $rows;
    }

    /**
     * Cheap covering-index probe: any exclude_from_stats=1 rows in the window?
     */
    private function rangeHasExcludedClicks(int $campaignId, string $utcFrom, string $utcTo): bool
    {
        static $memo = [];
        $key = $campaignId . '|' . $utcFrom . '|' . $utcTo;
        if (array_key_exists($key, $memo)) {
            return $memo[$key];
        }
        // Cover leads with exclude_from_stats — EXISTS for =1 stays index-only.
        // campaign_ts + exclude=1 forces fat row lookups (full day scan when no bots).
        $cover = ClicksIndexHints::multiCampaignCoverForce($this->db);
        $force = $cover !== '' ? $cover : ClicksIndexHints::singleCampaignRangeForce($this->db);
        $stmt = $this->db->prepare(
            "SELECT 1 FROM clicks cl{$force}
             WHERE cl.campaign_id = ? AND cl.ts >= ? AND cl.ts <= ? AND cl.exclude_from_stats = 1
             LIMIT 1"
        );
        if ($stmt === false) {
            $memo[$key] = true;

            return true;
        }
        $stmt->bind_param('iss', $campaignId, $utcFrom, $utcTo);
        $stmt->execute();
        $has = $stmt->get_result()->fetch_assoc() !== null;
        $stmt->close();
        $memo[$key] = $has;

        return $has;
    }

    /**
     * JSON token counts without GROUP BY JSON_EXTRACT on secondary-index row lookups.
     * Scan matching click ids on the lean index, then read extra_json by primary key.
     *
     * @param list<mixed> $filterParams
     * @param list<mixed> $parentParams
     * @return array<string, array<string, mixed>>|null null = caller should fall back to SQL GROUP BY
     */
    private function queryLeanJsonBreakdownCounts(
        int $campaignId,
        string $utcFrom,
        string $utcTo,
        string $groupExpr,
        ?string $labelExpr,
        string $force,
        string $includedSql,
        string $filterSql,
        string $filterTypes,
        array $filterParams,
        string $parentSql,
        string $parentTypes,
        array $parentParams
    ): ?array {
        $idSql = "
            SELECT cl.id
            FROM clicks cl{$force}
            WHERE cl.campaign_id = ? AND cl.ts >= ? AND cl.ts <= ?{$includedSql}{$filterSql}{$parentSql}
        ";
        $types = 'iss' . $filterTypes . $parentTypes;
        $params = array_merge([$campaignId, $utcFrom, $utcTo], $filterParams, $parentParams);
        $stmt = $this->db->prepare($idSql);
        if ($stmt === false) {
            return null;
        }
        $stmt->bind_param($types, ...$params);
        if (!$stmt->execute()) {
            $stmt->close();
            return null;
        }
        $result = $stmt->get_result();
        $ids = [];
        while ($row = $result->fetch_row()) {
            $ids[] = (int) $row[0];
        }
        $stmt->close();
        if ($ids === []) {
            return [];
        }
        // PK order turns random extra_json lookups into sequential InnoDB reads.
        sort($ids, SORT_NUMERIC);

        $labelSelect = $labelExpr !== null
            ? ", {$labelExpr} AS group_label"
            : ', NULL AS group_label';
        $excludeSelect = StatsExclusionFlag::columnExists($this->db, 'clicks')
            ? ', cl.exclude_from_stats'
            : ', 0 AS exclude_from_stats';
        $byKey = [];
        foreach (array_chunk($ids, 2000) as $chunk) {
            $in = implode(',', $chunk);
            $sql = "SELECT {$groupExpr} AS group_key{$labelSelect}{$excludeSelect} FROM clicks cl WHERE cl.id IN ({$in})";
            $res = $this->db->query($sql);
            if ($res === false) {
                return null;
            }
            while ($row = $res->fetch_assoc()) {
                if ((int) ($row['exclude_from_stats'] ?? 0) === 1) {
                    $botKey = CampaignStatsExpressions::normalizeGroupValue((string) ($row['group_key'] ?? 'N/A'));
                    $this->leanBots[$botKey] = ($this->leanBots[$botKey] ?? 0) + 1;
                    continue;
                }
                $key = (string) ($row['group_key'] ?? 'N/A');
                if (!isset($byKey[$key])) {
                    $byKey[$key] = [
                        'group_key' => $key,
                        'group_label' => $row['group_label'] ?? null,
                        'clicks' => 0,
                        'lp_clicks' => 0,
                        'direct_clicks' => 0,
                        'conversions' => 0,
                        'manual_cost' => 0.0,
                        'fb_cost' => 0.0,
                        'ga_cost' => 0.0,
                        'revenue' => 0.0,
                    ];
                } elseif (($byKey[$key]['group_label'] ?? null) === null && ($row['group_label'] ?? null) !== null) {
                    $byKey[$key]['group_label'] = $row['group_label'];
                }
                $byKey[$key]['clicks']++;
            }
        }

        return $byKey;
    }

    /**
     * Exclusion predicate for lean COUNT / id scans.
     * Cover leads with exclude_from_stats — equality is required or MariaDB walks
     * every campaign in the window. Dimension / campaign_ts indexes omit that
     * column; putting exclude_from_stats = 0 on them forces fat row lookups
     * (~12s / 100k) and Breakdown hits max_statement_time. Those paths COUNT
     * index-only, then subtract the excluded slice.
     */
    private function leanIncludedExclusionSql(
        string $forceIndex,
        int $campaignId,
        string $utcFrom,
        string $utcTo
    ): string {
        unset($campaignId, $utcFrom, $utcTo);
        if (!StatsExclusionFlag::columnExists($this->db, 'clicks')) {
            return '';
        }
        if (str_contains($forceIndex, 'idx_clicks_ts_stats_cover')) {
            return ' AND cl.exclude_from_stats = 0';
        }

        return '';
    }

    /**
     * Conversion joins touch far fewer click rows than a campaign COUNT.
     * Keep exclude_from_stats = 0 here so excluded clicks do not add Conv/Revenue.
     */
    private function leanJoinExclusionSql(): string
    {
        if (!StatsExclusionFlag::columnExists($this->db, 'clicks')) {
            return '';
        }

        return ' AND cl.exclude_from_stats = 0';
    }

    /**
     * Excluded click counts by chart bucket. Cover leads with exclude_from_stats.
     *
     * @param list<mixed> $bucketBindParams
     * @return array<string, int>
     */
    private function queryExcludedChartBucketCounts(
        int $campaignId,
        string $utcFrom,
        string $utcTo,
        string $bucketExpr,
        string $bucketBindTypes,
        array $bucketBindParams,
        string $filterSql = '',
        string $filterTypes = '',
        array $filterParams = []
    ): array {
        if (!StatsExclusionFlag::columnExists($this->db, 'clicks')
            || !$this->rangeHasExcludedClicks($campaignId, $utcFrom, $utcTo)
        ) {
            return [];
        }

        $force = ClicksIndexHints::forceIndex($this->db, ClicksIndexHints::TS_STATS_COVER);
        $sql = "
            SELECT {$bucketExpr} AS bucket, COUNT(*) AS excluded
            FROM clicks cl{$force}
            WHERE cl.exclude_from_stats = 1 AND cl.ts >= ? AND cl.ts <= ? AND cl.campaign_id = ?{$filterSql}
            GROUP BY bucket
        ";
        $types = $bucketBindTypes . 'ssi' . $filterTypes;
        $params = array_merge($bucketBindParams, [$utcFrom, $utcTo, $campaignId], $filterParams);
        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            return [];
        }
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $result = $stmt->get_result();
        $out = [];
        while ($row = $result->fetch_assoc()) {
            $key = (string) ($row['bucket'] ?? '');
            if ($key === '') {
                continue;
            }
            $out[$key] = (int) ($row['excluded'] ?? 0);
        }
        $stmt->close();

        return $out;
    }

    /**
     * Per-bucket lp clicks + manual cost. Cover includes those columns; campaign_ts does not.
     *
     * @param list<mixed> $bucketBindParams
     * @return array<string, array{lp: int, cost: float}>
     */
    private function queryLeanChartLpCostByBucket(
        int $campaignId,
        string $utcFrom,
        string $utcTo,
        string $bucketExpr,
        string $bucketBindTypes,
        array $bucketBindParams
    ): array {
        $hasExclusionFlag = StatsExclusionFlag::columnExists($this->db, 'clicks');
        $cover = ClicksIndexHints::forceIndex($this->db, ClicksIndexHints::TS_STATS_COVER);
        if ($cover !== '' && $hasExclusionFlag) {
            $force = $cover;
            $where = 'cl.exclude_from_stats = 0 AND cl.ts >= ? AND cl.ts <= ? AND cl.campaign_id = ?';
            $types = $bucketBindTypes . 'ssi';
            $params = array_merge($bucketBindParams, [$utcFrom, $utcTo, $campaignId]);
        } else {
            $force = ClicksIndexHints::singleCampaignRangeForce($this->db);
            $where = 'cl.campaign_id = ? AND cl.ts >= ? AND cl.ts <= ?';
            $types = $bucketBindTypes . 'iss';
            $params = array_merge($bucketBindParams, [$campaignId, $utcFrom, $utcTo]);
        }
        $sql = "
            SELECT {$bucketExpr} AS bucket,
                   SUM(CASE WHEN cl.lp_click = 1 THEN 1 ELSE 0 END) AS lp_clicks,
                   COALESCE(SUM(cl.cost), 0) AS manual_cost
            FROM clicks cl{$force}
            WHERE {$where}
            GROUP BY bucket
        ";
        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            return [];
        }
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $result = $stmt->get_result();
        $out = [];
        while ($row = $result->fetch_assoc()) {
            $key = (string) ($row['bucket'] ?? '');
            if ($key === '') {
                continue;
            }
            $out[$key] = [
                'lp' => (int) ($row['lp_clicks'] ?? 0),
                'cost' => (float) ($row['manual_cost'] ?? 0),
            ];
        }
        $stmt->close();

        return $out;
    }

    /**
     * @param list<mixed> $filterParams
     * @param list<mixed> $parentParams
     */
    private function countExcludedLeanClicks(
        int $campaignId,
        string $utcFrom,
        string $utcTo,
        string $filterSql,
        string $filterTypes,
        array $filterParams,
        string $parentSql,
        string $parentTypes,
        array $parentParams
    ): int {
        if (!StatsExclusionFlag::columnExists($this->db, 'clicks')
            || !$this->rangeHasExcludedClicks($campaignId, $utcFrom, $utcTo)
        ) {
            return 0;
        }

        $force = ClicksIndexHints::forceIndex($this->db, ClicksIndexHints::TS_STATS_COVER);
        $sql = "
            SELECT COUNT(*) AS excluded
            FROM clicks cl{$force}
            WHERE cl.exclude_from_stats = 1 AND cl.ts >= ? AND cl.ts <= ? AND cl.campaign_id = ?{$filterSql}{$parentSql}
        ";
        $types = 'ssi' . $filterTypes . $parentTypes;
        $params = array_merge([$utcFrom, $utcTo, $campaignId], $filterParams, $parentParams);
        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            return 0;
        }
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc() ?: [];
        $stmt->close();

        return (int) ($row['excluded'] ?? 0);
    }

    /**
     * @param array<string, array<string, mixed>> $byKey
     * @param list<mixed> $filterParams
     * @param list<mixed> $parentParams
     */
    private function subtractExcludedLeanBreakdownCounts(
        array &$byKey,
        int $campaignId,
        string $groupExpr,
        ?string $labelExpr,
        string $groupBySql,
        string $utcFrom,
        string $utcTo,
        string $filterSql,
        string $filterTypes,
        array $filterParams,
        string $parentSql,
        string $parentTypes,
        array $parentParams
    ): void {
        if (!StatsExclusionFlag::columnExists($this->db, 'clicks')
            || !$this->rangeHasExcludedClicks($campaignId, $utcFrom, $utcTo)
        ) {
            return;
        }

        $force = ClicksIndexHints::forceIndex($this->db, ClicksIndexHints::TS_STATS_COVER);
        $selectLabel = $labelExpr !== null
            ? ", {$labelExpr} AS group_label"
            : ', NULL AS group_label';
        $sql = "
            SELECT {$groupExpr} AS group_key
                   {$selectLabel},
                   COUNT(*) AS clicks
            FROM clicks cl{$force}
            WHERE cl.exclude_from_stats = 1 AND cl.ts >= ? AND cl.ts <= ? AND cl.campaign_id = ?{$filterSql}
            {$parentSql}
            GROUP BY {$groupBySql}
        ";
        $types = 'ssi' . $filterTypes . $parentTypes;
        $params = array_merge([$utcFrom, $utcTo, $campaignId], $filterParams, $parentParams);
        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            return;
        }
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $result = $stmt->get_result();
        $folded = null;
        while ($row = $result->fetch_assoc()) {
            $key = (string) ($row['group_key'] ?? 'N/A');
            $botKey = CampaignStatsExpressions::normalizeGroupValue($key);
            $this->leanBots[$botKey] = ($this->leanBots[$botKey] ?? 0) + (int) ($row['clicks'] ?? 0);
            $key = $this->matchLeanKey($byKey, $key, $folded);
            if ($key === null) {
                continue;
            }
            $byKey[$key]['clicks'] = max(0, (int) $byKey[$key]['clicks'] - (int) ($row['clicks'] ?? 0));
            if ((int) $byKey[$key]['clicks'] === 0) {
                unset($byKey[$key]);
            }
        }
        $stmt->close();
    }

    /**
     * @param array<string, array<string, mixed>> $byKey
     * @param list<string> $dimensions
     * @param list<mixed> $filterParams
     */
    private function subtractExcludedLeanFlatBreakdownCounts(
        array &$byKey,
        array $dimensions,
        string $timezoneOffset,
        int $campaignId,
        string $utcFrom,
        string $utcTo,
        string $filterSql,
        string $filterTypes,
        array $filterParams
    ): void {
        if (!StatsExclusionFlag::columnExists($this->db, 'clicks')
            || !$this->rangeHasExcludedClicks($campaignId, $utcFrom, $utcTo)
        ) {
            return;
        }

        $selectParts = [];
        $groupParts = [];
        foreach ($dimensions as $i => $dim) {
            $parts = CampaignStatsExpressions::groupKeyParts($dim, $timezoneOffset);
            $selectParts[] = "{$parts['expr']} AS dim{$i}_key";
            $groupParts[] = $parts['expr'];
        }
        $force = ClicksIndexHints::forceIndex($this->db, ClicksIndexHints::TS_STATS_COVER);
        $sql = '
            SELECT ' . implode(",\n                       ", $selectParts) . ',
                       COUNT(*) AS clicks,
                       SUM(CASE WHEN cl.lp_click = 1 AND cl.landing_page_id IS NOT NULL THEN 1 ELSE 0 END) AS lp_clicks,
                       SUM(CASE WHEN cl.lp_click = 1 AND cl.landing_page_id IS NULL THEN 1 ELSE 0 END) AS direct_clicks,
                       COALESCE(SUM(cl.cost), 0) AS manual_cost
            FROM clicks cl' . $force . '
            WHERE cl.exclude_from_stats = 1 AND cl.ts >= ? AND cl.ts <= ? AND cl.campaign_id = ?' . $filterSql . '
            GROUP BY ' . implode(', ', $groupParts);
        $types = 'ssi' . $filterTypes;
        $params = array_merge([$utcFrom, $utcTo, $campaignId], $filterParams);
        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            return;
        }
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $result = $stmt->get_result();
        $folded = null;
        while ($row = $result->fetch_assoc()) {
            $keyParts = [];
            foreach ($dimensions as $i => $_) {
                $keyParts[] = (string) ($row["dim{$i}_key"] ?? 'N/A');
            }
            $composite = implode("\x1f", $keyParts);
            $botKey = implode("\x1f", array_map([CampaignStatsExpressions::class, 'normalizeGroupValue'], $keyParts));
            $this->leanBots[$botKey] = ($this->leanBots[$botKey] ?? 0) + (int) ($row['clicks'] ?? 0);
            $composite = $this->matchLeanKey($byKey, $composite, $folded);
            if ($composite === null) {
                continue;
            }
            $byKey[$composite]['clicks'] = max(0, (int) $byKey[$composite]['clicks'] - (int) ($row['clicks'] ?? 0));
            $byKey[$composite]['lp_clicks'] = max(0, (int) $byKey[$composite]['lp_clicks'] - (int) ($row['lp_clicks'] ?? 0));
            $byKey[$composite]['direct_clicks'] = max(0, (int) $byKey[$composite]['direct_clicks'] - (int) ($row['direct_clicks'] ?? 0));
            $byKey[$composite]['manual_cost'] = max(0.0, (float) $byKey[$composite]['manual_cost'] - (float) ($row['manual_cost'] ?? 0));
            if ((int) $byKey[$composite]['clicks'] === 0) {
                unset($byKey[$composite]);
            }
        }
        $stmt->close();
    }

    /**
     * Per-bucket conversions/revenue via conversions-first join (idx_ts), keyed by $groupExpr.
     * Attribution stays on click ts; cv.ts window is widened for delayed postbacks.
     *
     * @param array<string, array<string, mixed>> $byKey
     * @param list<mixed> $filterParams
     * @param list<mixed> $parentParams
     */
    private function attachLeanConversionBreakdownByGroup(
        array &$byKey,
        string $groupExpr,
        int $campaignId,
        string $utcFrom,
        string $utcTo,
        string $force,
        string $includedSql,
        string $filterSql,
        string $filterTypes,
        array $filterParams,
        string $parentSql,
        string $parentTypes,
        array $parentParams
    ): void {
        [$convSelectSql, $convWhere] = $this->leanConversionSelect();
        $cvTo = gmdate('Y-m-d H:i:s', strtotime($utcTo . ' UTC') + 14 * 86400);
        $convForce = $this->conversionsTsForceIndex();
        $sql = "
            SELECT {$groupExpr} AS group_key,
                   {$convSelectSql}
            FROM conversions cv{$convForce}
            INNER JOIN clicks cl ON cl.click_id = cv.click_id
            WHERE cv.ts >= ? AND cv.ts <= ?
              AND cl.campaign_id = ? AND cl.ts >= ? AND cl.ts <= ?{$this->leanJoinExclusionSql()}{$filterSql}
              {$parentSql}
              AND {$convWhere}
            GROUP BY {$groupExpr}
        ";
        $types = 'ssiss' . $filterTypes . $parentTypes;
        $params = array_merge([$utcFrom, $cvTo, $campaignId, $utcFrom, $utcTo], $filterParams, $parentParams);
        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            return;
        }
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $key = (string) ($row['group_key'] ?? 'N/A');
            if (!isset($byKey[$key])) {
                continue;
            }
            $byKey[$key]['conversions'] = (int) ($row['conversions'] ?? 0);
            $byKey[$key]['optins'] = (int) ($row['optins'] ?? 0);
            $byKey[$key]['revenue'] = (float) ($row['revenue'] ?? 0);
        }
        $stmt->close();
    }

    /**
     * Conversions, opt-ins and revenue in one pass over conversion rows.
     *
     * @return array{0: string, 1: string} select list, WHERE fragment
     */
    private function leanConversionSelect(): array
    {
        $conv = ConversionStatsClassifier::conversionCountCaseSql('cv.event_key', $this->db);
        $opt = ConversionStatsClassifier::optinCountCaseSql('cv.event_key');
        $rev = ConversionStatsClassifier::conversionRevenueCaseSql('cv.event_key', $this->conversionAmountSql('cv'), $this->db);
        $where = ConversionStatsClassifier::conversionWhereSql('cv.event_key', $this->db);

        return [
            "COALESCE(SUM({$conv}), 0) AS conversions, COALESCE(SUM({$opt}), 0) AS optins, COALESCE(SUM({$rev}), 0) AS revenue",
            "({$where} OR ({$opt}) = 1)",
        ];
    }

    /**
     * Case-insensitive GROUP BY can return a different spelling from each scan.
     *
     * @param array<array-key, mixed> $byKey
     * @param array<array-key, string>|null $folded
     */
    private function matchLeanKey(array $byKey, string $key, ?array &$folded): ?string
    {
        if (isset($byKey[$key])) {
            return $key;
        }
        if ($folded === null) {
            $folded = [];
            foreach (array_keys($byKey) as $k) {
                $folded[CampaignStatsBotCounts::lower((string) $k)] = (string) $k;
            }
        }
        $hit = $folded[CampaignStatsBotCounts::lower($key)] ?? null;

        return ($hit !== null && isset($byKey[$hit])) ? $hit : null;
    }

    /**
     * Optional FORCE INDEX (idx_ts) on conversions when present.
     */
    private function conversionsTsForceIndex(): string
    {
        static $force = null;
        if ($force !== null) {
            return $force;
        }
        $stmt = $this->db->prepare(
            "SELECT 1 FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'conversions' AND INDEX_NAME = 'idx_ts'
             LIMIT 1"
        );
        if ($stmt === false) {
            return $force = '';
        }
        $stmt->execute();
        $ok = $stmt->get_result()->fetch_assoc() !== null;
        $stmt->close();

        return $force = $ok ? ' FORCE INDEX (idx_ts)' : '';
    }

    /**
     * Resolve offer names after an index-only GROUP BY offer_id (no JOIN offers in the scan).
     *
     * @param array<string, array<string, mixed>> $byKey
     */
    private function attachOfferLabelsToBreakdownKeys(array &$byKey): void
    {
        $this->attachIdTableLabelsToBreakdownKeys($byKey, 'offers');
    }

    /**
     * Resolve landing page names after cover/index-only GROUP BY landing_page_id.
     *
     * @param array<string, array<string, mixed>> $byKey
     */
    private function attachLandingLabelsToBreakdownKeys(array &$byKey): void
    {
        $this->attachIdTableLabelsToBreakdownKeys($byKey, 'landing_pages');
    }

    /**
     * @param array<string, array<string, mixed>> $byKey
     */
    private function attachIdTableLabelsToBreakdownKeys(array &$byKey, string $table): void
    {
        if (!in_array($table, ['offers', 'landing_pages'], true)) {
            return;
        }
        $ids = [];
        foreach (array_keys($byKey) as $key) {
            if ($key !== 'N/A' && ctype_digit((string) $key)) {
                $ids[] = (int) $key;
            }
        }
        $ids = array_values(array_unique($ids));
        if ($ids === []) {
            return;
        }
        // Int-only IN list (no user input) — avoids mysqli bind_param spread edge cases.
        $in = implode(',', $ids);
        $res = $this->db->query("SELECT id, name FROM {$table} WHERE id IN ({$in})");
        if ($res === false) {
            return;
        }
        $names = [];
        while ($row = $res->fetch_assoc()) {
            $names[(string) (int) $row['id']] = (string) ($row['name'] ?? '');
        }
        foreach ($byKey as $key => &$row) {
            if (isset($names[$key]) && $names[$key] !== '') {
                $row['group_label'] = $names[$key];
            }
        }
        unset($row);
    }

    /**
     * @param list<array{dimension: string, value: string}> $parentPath
     */
    private function leanBreakdownForceIndex(string $groupBy, array $parentPath = []): string
    {
        // Offer→token expand: cover omits offer_id; force the offer composite so the
        // parent filter can narrow before JSON_EXTRACT grouping. Does not change L0
        // (empty parentPath) index choice.
        $index = null;
        if ($this->parentPathIsOnlyOfferOrLanding($parentPath)) {
            $hasOfferParent = false;
            $hasLandingParent = false;
            foreach ($parentPath as $parent) {
                $pDim = (string) ($parent['dimension'] ?? '');
                if ($pDim === 'offer') {
                    $hasOfferParent = true;
                } elseif ($pDim === 'landing') {
                    $hasLandingParent = true;
                }
            }
            if ($hasOfferParent) {
                $index = ClicksIndexHints::CAMPAIGN_TS_OFFER;
            } elseif ($hasLandingParent) {
                // Landing parent filter: campaign_ts keeps the scan on one campaign
                // (landing_page_ts is landing-leading and can walk other campaigns).
                $index = ClicksIndexHints::CAMPAIGN_TS;
            }
        }

        if ($index === null) {
            $dim = CampaignStatsExpressions::unwrapDimensionKey($groupBy);
            $index = match ($dim) {
                // Offer L0: campaign+ts+offer composite when present.
                'offer' => ClicksIndexHints::CAMPAIGN_TS_OFFER,
                // Landing L0: cover includes landing_page_id + lp_click + cost (index-only).
                // Prefer cover over campaign_ts (which forces row lookups for landing_page_id).
                'landing' => ClicksIndexHints::TS_STATS_COVER,
                'adset_name' => 'idx_clicks_campaign_ts_adset_name_value',
                'ad_name' => 'idx_clicks_campaign_ts_ad_name_value',
                'ad_id' => 'idx_clicks_campaign_ts_ad_id',
                'adset_id' => 'idx_clicks_campaign_ts_adset_id',
                'isp' => 'idx_clicks_campaign_ts_isp',
                'connection_type' => 'idx_clicks_campaign_ts_connection_type',
                'language' => 'idx_clicks_campaign_ts_language',
                'ip' => 'idx_clicks_campaign_ts_ip',
                'country' => 'idx_clicks_campaign_ts_country',
                'region' => 'idx_clicks_campaign_ts_region',
                'city' => 'idx_clicks_campaign_ts_city',
                'device' => 'idx_clicks_campaign_ts_device',
                'device_brand' => 'idx_clicks_campaign_ts_device_brand',
                'device_model' => 'idx_clicks_campaign_ts_device_model',
                'os' => 'idx_clicks_campaign_ts_os',
                'os_version' => 'idx_clicks_campaign_ts_os_version',
                'browser' => 'idx_clicks_campaign_ts_browser',
                'browser_version' => 'idx_clicks_campaign_ts_browser_version',
                // Time dims: campaign_ts — COUNT(*) on ts expressions stays Using index.
                // Never force shared cover for Hour L0 (walks all campaigns).
                // JSON tokens: no safe covering index (extra_json).
                'date', 'hour', 'week', 'day_of_week' => ClicksIndexHints::CAMPAIGN_TS,
                default => ClicksIndexHints::CAMPAIGN_TS,
            };
            // Nest under a tracker parent: force the parent ts-composite so the parent
            // equality stays on the index. Child GROUP BY may still read the child column.
            if ($parentPath !== []) {
                $parentDim = CampaignStatsExpressions::unwrapDimensionKey(
                    (string) ($parentPath[count($parentPath) - 1]['dimension'] ?? '')
                );
                $parentIndex = $this->campaignTsCompositeIndexForDim($parentDim);
                if ($parentIndex !== null) {
                    $index = $parentIndex;
                }
            }
        }

        $force = ClicksIndexHints::forceIndex($this->db, $index);
        if ($force !== '') {
            return $force;
        }

        // Nest preferred index missing — fall back to dim-based choice (empty parentPath).
        if ($parentPath !== [] && $index === ClicksIndexHints::CAMPAIGN_TS_OFFER) {
            return $this->leanBreakdownForceIndex($groupBy, []);
        }

        return ClicksIndexHints::singleCampaignRangeForce($this->db);
    }

    /**
     * True when every parent segment is offer or landing (Hermes nest under Offer/LP).
     *
     * @param list<array{dimension: string, value: string}> $parentPath
     */
    private function parentPathIsOnlyOfferOrLanding(array $parentPath): bool
    {
        if ($parentPath === []) {
            return false;
        }
        foreach ($parentPath as $parent) {
            $dim = (string) ($parent['dimension'] ?? '');
            if (!in_array($dim, ['offer', 'landing'], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Token (or Meta ad*) child under offer/landing — no pre-agg grain; use lean COUNT(*).
     *
     * @param list<array{dimension: string, value: string}> $parentPath
     */
    private function isTokenUnderOfferOrLandingNest(string $groupBy, array $parentPath): bool
    {
        if (!$this->parentPathIsOnlyOfferOrLanding($parentPath)) {
            return false;
        }
        $dim = CampaignStatsExpressions::unwrapDimensionKey($groupBy);
        if (in_array($dim, ['offer', 'landing', 'date', 'hour', 'week', 'day_of_week', 'traffic_source'], true)) {
            return false;
        }
        // Built-in geo/device columns under nest keep the fat path + idx_campaign_ts — not this nest.
        if (!CampaignStatsExpressions::isNamespacedTokenKey($groupBy)
            && isset(CampaignStatsExpressions::BUILTIN_COLUMN_MAP[$dim])
        ) {
            return false;
        }

        return true;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatBreakdownRow(array $row): array
    {
        $cost = (float)($row['manual_cost'] ?? 0) + (float)($row['fb_cost'] ?? 0) + (float)($row['ga_cost'] ?? 0);
        $lpClicks = (int)($row['lp_clicks'] ?? 0);
        $directClicks = (int)($row['direct_clicks'] ?? 0);
        $formatted = CampaignStatsExpressions::formatMetricsRow(
            (string)($row['group_key'] ?? 'N/A'),
            $row['group_label'] ?? null,
            [
                'clicks' => (int)($row['clicks'] ?? 0),
                'lp_clicks' => $lpClicks,
                'conversions' => (int)($row['conversions'] ?? 0),
                'optins' => (int)($row['optins'] ?? 0),
                'bot_clicks' => (int)($row['bot_clicks'] ?? 0),
                'cost' => $cost,
                'revenue' => (float)($row['revenue'] ?? 0),
            ]
        );
        $formatted['group_key'] = $formatted['group'];
        $formatted['name'] = $formatted['group_label'] ?? $formatted['group'];
        $formatted['direct_clicks'] = $directClicks;
        // UI "Clicks" column = LP CTA + direct (same as campaign list / KPI)
        $formatted['action_clicks'] = $lpClicks + $directClicks;

        return $formatted;
    }

    /**
     * @param list<array{dimension: string, value: string}> $parentPath
     * @return array{0: string, 1: list<mixed>, 2: string}
     */
    private function buildParentFilterSql(array $parentPath, string $timezoneOffset = '+00:00'): array
    {
        $sql = '';
        $params = [];
        $types = '';
        $offset = preg_match('/^[+-]\d{2}:\d{2}$/', $timezoneOffset) ? $timezoneOffset : '+00:00';

        foreach ($parentPath as $parent) {
            $dim = (string)($parent['dimension'] ?? '');
            $value = (string)($parent['value'] ?? '');
            if ($dim === '') {
                continue;
            }

            if ($dim === 'offer') {
                if ($value === 'N/A' || $value === '') {
                    $sql .= ' AND cl.offer_id IS NULL';
                } else {
                    $sql .= ' AND cl.offer_id = ?';
                    $params[] = (int)$value;
                    $types .= 'i';
                }
                continue;
            }

            if ($dim === 'landing') {
                if ($value === 'N/A' || $value === '') {
                    $sql .= ' AND cl.landing_page_id IS NULL';
                } else {
                    $sql .= ' AND cl.landing_page_id = ?';
                    $params[] = (int)$value;
                    $types .= 'i';
                }
                continue;
            }

            if ($dim === 'date') {
                $sql .= " AND DATE(CONVERT_TZ(cl.ts, '+00:00', '{$offset}')) = ?";
                $params[] = $value;
                $types .= 's';
                continue;
            }

            $builtin = CampaignStatsExpressions::builtinColumnFilterSql($dim, $value);
            if ($builtin !== null) {
                $sql .= $builtin[0];
                $types .= $builtin[1];
                foreach ($builtin[2] as $bound) {
                    $params[] = $bound;
                }
                continue;
            }

            $parts = CampaignStatsExpressions::groupKeyParts($dim, $offset);
            $sql .= ' AND (' . $parts['expr'] . ') = ?';
            $params[] = $value;
            $types .= 's';
        }

        return [$sql, $params, $types];
    }

    /**
     * @param array<string, mixed>|null $campaign
     * @return array{labels: list<string>, datasets: array<string, list<float|int>>}
     */
    private function chartHourly(
        int $campaignId,
        string $dateFrom,
        string $dateTo,
        string $utcFrom,
        string $utcTo,
        string $userTimezone,
        CampaignStatsQueryFilters $filters,
        ?array $campaign = null
    ): array {
        ReportingQueryCancel::throwIfAborted();
        $needsScopedCost = $this->campaignUsesIntegratedApiCost($campaign) && $filters->requiresScopedCost();

        // Lean hour buckets for unfiltered and filtered charts. Scoped cost joins on
        // 100k visitor rows exceed max_statement_time.
        if (!$needsScopedCost || $filters->hasActiveFilters()) {
            return $this->chartHourlyFastUnfiltered(
                $campaignId,
                $dateFrom,
                $utcFrom,
                $utcTo,
                $userTimezone,
                $campaign,
                $filters
            );
        }

        $clicksTable = $this->clicksTable;
        $usePersistedFlag = StatsExclusionFlag::columnExists($this->db, $clicksTable);
        $fbCase = '0';
        $gaCase = '0';
        $fbJoins = '';
        if ($needsScopedCost) {
            $scopedCost = CampaignStatsCostSql::campaignScopedCost($this->db, $clicksTable, $campaignId, $utcFrom, $utcTo);
            $fbCase = $scopedCost['fb'];
            $gaCase = $scopedCost['ga'];
            $fbJoins = $scopedCost['joins'];
        }
        $filterKeys = $this->filterableKeys($campaignId, $dateFrom, $dateTo, $userTimezone);
        $visitors = CampaignStatsExpressions::visitorCountExpr('cl', 'ts', $usePersistedFlag);
        $actionClicks = CampaignStatsExpressions::actionClicksCountExpr('cl', 'ts', $usePersistedFlag);
        $conversions = CampaignStatsExpressions::conversionsCountExpr('cl', 'ts', $usePersistedFlag);
        $timezoneOffset = CampaignStatsExpressions::mysqlTimezoneOffset($userTimezone, $dateFrom);
        $useUtcHour = ($timezoneOffset === '+00:00' || strtoupper($userTimezone) === 'UTC');

        try {
            $userTz = new \DateTimeZone($userTimezone);
            $utcTz = new \DateTimeZone('UTC');
            $dayStartLocal = new \DateTimeImmutable($dateFrom . ' 00:00:00', $userTz);
            $utcDayStart = $dayStartLocal->setTimezone($utcTz)->format('Y-m-d H:i:s');
        } catch (\Exception $e) {
            $utcDayStart = $utcFrom;
            $useUtcHour = true;
        }

        if ($useUtcHour) {
            $hourExpr = 'COALESCE(HOUR(cl.ts), -1)';
            $hourBindPrefix = '';
            $hourBindParams = [];
        } else {
            $hourExpr = 'FLOOR(TIMESTAMPDIFF(SECOND, ?, cl.ts) / 3600)';
            $hourBindPrefix = 's';
            $hourBindParams = [$utcDayStart];
        }

        [$filterSql, $filterTypes, $filterParams] = $filters->clickFilterSql($this->db, 'cl', $filterKeys);

        // Not aliased "hour": GROUP BY hour would bind to a cost table's hour column.
        $sql = "
            SELECT
                {$hourExpr} AS chart_hour,
                {$visitors} AS visitors,
                {$actionClicks} AS clicks,
                {$conversions} AS conversions,
                COALESCE(SUM(conv.revenue_sum), 0) AS revenue,
                COALESCE(SUM(cl.cost), 0) AS manual_cost,
                COALESCE(SUM({$fbCase}), 0) AS fb_cost,
                COALESCE(SUM({$gaCase}), 0) AS ga_cost
            FROM {$clicksTable} cl
            INNER JOIN campaigns cp ON cl.campaign_id = cp.id
            LEFT JOIN traffic_sources ts ON cp.traffic_source_id = ts.id
            " . CampaignStatsExpressions::conversionsAggJoin('cl', $clicksTable, true, $this->db) . "
            {$fbJoins}
            WHERE cl.campaign_id = ? AND cl.ts >= ? AND cl.ts <= ?{$filterSql}
            GROUP BY chart_hour
            ORDER BY chart_hour ASC
        ";

        if ($needsScopedCost) {
            $types = $hourBindPrefix;
            $params = $hourBindParams;
            $types .= 'iss';
            $types .= str_repeat('s', count($scopedCost['binds'])) . 'iss' . $filterTypes;
            $params = array_merge($params, [$campaignId, $utcFrom, $utcTo], $scopedCost['binds'], [$campaignId, $utcFrom, $utcTo], $filterParams);
        } else {
            $types = $hourBindPrefix . 'iss' . 'iss' . $filterTypes;
            $params = array_merge(
                $hourBindParams,
                [$campaignId, $utcFrom, $utcTo],
                [$campaignId, $utcFrom, $utcTo],
                $filterParams
            );
        }

        $stmt = $this->db->prepare($sql);
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $result = $stmt->get_result();

        $byHour = array_fill(0, 24, ['visitors' => 0, 'clicks' => 0, 'conversions' => 0, 'revenue' => 0.0, 'cost' => 0.0]);
        while ($row = $result->fetch_assoc()) {
            $hour = (int)($row['chart_hour'] ?? -1);
            if ($hour < 0 || $hour > 23) {
                continue;
            }
            $byHour[$hour] = [
                'visitors' => (int)($row['visitors'] ?? 0),
                'clicks' => (int)($row['clicks'] ?? 0),
                'conversions' => (int)($row['conversions'] ?? 0),
                'revenue' => (float)($row['revenue'] ?? 0),
                'cost' => (float)($row['manual_cost'] ?? 0) + (float)($row['fb_cost'] ?? 0) + (float)($row['ga_cost'] ?? 0),
            ];
        }
        $stmt->close();

        if (!$needsScopedCost && $this->campaignUsesIntegratedApiCost($campaign)) {
            $apiByHour = $this->metaApiSpendByUserHour(
                $campaignId,
                $dateFrom,
                $utcFrom,
                $utcTo,
                $userTimezone,
                $campaign
            );
            for ($h = 0; $h < 24; $h++) {
                $byHour[$h]['cost'] = round((float) $byHour[$h]['cost'] + (float) ($apiByHour[$h] ?? 0), 4);
            }
        }

        return $this->formatHourlyChartPayload($byHour);
    }

    /**
     * Fast unfiltered hourly chart: covering-index COUNT(*) + conversion join via click_id cover.
     *
     * @param array<string, mixed>|null $campaign
     * @return array{labels: list<string>, datasets: array<string, list<float|int>>, granularity: string}
     */
    private function chartHourlyFastUnfiltered(
        int $campaignId,
        string $dateFrom,
        string $utcFrom,
        string $utcTo,
        string $userTimezone,
        ?array $campaign,
        ?CampaignStatsQueryFilters $filters = null
    ): array {
        $filters ??= new CampaignStatsQueryFilters();
        $byHour = array_fill(0, 24, ['visitors' => 0, 'clicks' => 0, 'conversions' => 0, 'revenue' => 0.0, 'cost' => 0.0]);
        $timezoneOffset = CampaignStatsExpressions::mysqlTimezoneOffset($userTimezone, $dateFrom);
        $useUtcHour = ($timezoneOffset === '+00:00' || strtoupper($userTimezone) === 'UTC');

        try {
            $userTz = new \DateTimeZone($userTimezone);
            $utcTz = new \DateTimeZone('UTC');
            $dayStartLocal = new \DateTimeImmutable($dateFrom . ' 00:00:00', $userTz);
            $utcDayStart = $dayStartLocal->setTimezone($utcTz)->format('Y-m-d H:i:s');
        } catch (\Exception $e) {
            $utcDayStart = $utcFrom;
            $useUtcHour = true;
        }

        // Single-campaign hourly visitors: campaign_ts COUNT(*) without exclude.
        // lp/cost live on cover; SUM on campaign_ts is a ~12s fat lookup.
        $force = ClicksIndexHints::singleCampaignRangeForce($this->db);

        if ($useUtcHour) {
            $hourExpr = 'HOUR(cl.ts)';
            $types = 'iss';
            $params = [$campaignId, $utcFrom, $utcTo];
            $bucketBindTypes = '';
            $bucketBindParams = [];
        } else {
            $hourExpr = 'FLOOR(TIMESTAMPDIFF(SECOND, ?, cl.ts) / 3600)';
            $types = 'siss';
            $params = [$utcDayStart, $campaignId, $utcFrom, $utcTo];
            $bucketBindTypes = 's';
            $bucketBindParams = [$utcDayStart];
        }

        $sql = "
            SELECT {$hourExpr} AS hour,
                   COUNT(*) AS visitors
            FROM clicks cl{$force}
            WHERE cl.campaign_id = ? AND cl.ts >= ? AND cl.ts <= ?
            GROUP BY hour
            ORDER BY hour ASC
        ";
        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            return $this->formatHourlyChartPayload($byHour);
        }
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $hour = (int) ($row['hour'] ?? -1);
            if ($hour < 0 || $hour > 23) {
                continue;
            }
            $byHour[$hour]['visitors'] = (int) ($row['visitors'] ?? 0);
        }
        $stmt->close();

        foreach ($this->queryExcludedChartBucketCounts(
            $campaignId,
            $utcFrom,
            $utcTo,
            $hourExpr,
            $bucketBindTypes,
            $bucketBindParams
        ) as $hourKey => $excluded) {
            $hour = (int) $hourKey;
            if ($hour < 0 || $hour > 23) {
                continue;
            }
            $byHour[$hour]['visitors'] = max(0, $byHour[$hour]['visitors'] - $excluded);
        }

        foreach ($this->queryLeanChartLpCostByBucket(
            $campaignId,
            $utcFrom,
            $utcTo,
            $hourExpr,
            $bucketBindTypes,
            $bucketBindParams
        ) as $hourKey => $metrics) {
            $hour = (int) $hourKey;
            if ($hour < 0 || $hour > 23) {
                continue;
            }
            $byHour[$hour]['clicks'] = (int) ($metrics['lp'] ?? 0);
            $byHour[$hour]['cost'] = (float) ($metrics['cost'] ?? 0);
        }

        $convHourExpr = $hourExpr;
        $convWhere = ConversionStatsClassifier::conversionWhereSql('cv.event_key', $this->db);
        $convForce = $this->conversionsTsForceIndex();
        $joinExcl = $this->leanJoinExclusionSql();
        if ($useUtcHour) {
            $convTypes = 'ssiss';
            $convParams = [$utcFrom, $utcTo, $campaignId, $utcFrom, $utcTo];
        } else {
            $convTypes = 'sssiss';
            $convParams = [$utcDayStart, $utcFrom, $utcTo, $campaignId, $utcFrom, $utcTo];
        }
        $convSql = "
            SELECT {$convHourExpr} AS hour,
                   COUNT(*) AS conversions,
                   COALESCE(SUM({$this->conversionAmountSql('cv')}), 0) AS revenue
            FROM conversions cv{$convForce}
            INNER JOIN clicks cl ON cl.click_id = cv.click_id
            WHERE cv.ts >= ? AND cv.ts <= ?
              AND cl.campaign_id = ? AND cl.ts >= ? AND cl.ts <= ?{$joinExcl}
              AND {$convWhere}
            GROUP BY hour
        ";
        $convStmt = $this->db->prepare($convSql);
        if ($convStmt !== false) {
            $convStmt->bind_param($convTypes, ...$convParams);
            $convStmt->execute();
            $convRes = $convStmt->get_result();
            while ($row = $convRes->fetch_assoc()) {
                $hour = (int) ($row['hour'] ?? -1);
                if ($hour < 0 || $hour > 23) {
                    continue;
                }
                $byHour[$hour]['conversions'] = (int) ($row['conversions'] ?? 0);
                $byHour[$hour]['revenue'] = (float) ($row['revenue'] ?? 0);
            }
            $convStmt->close();
        }

        if ($this->campaignUsesIntegratedApiCost($campaign)) {
            $apiByHour = $this->metaApiSpendByUserHour(
                $campaignId,
                $dateFrom,
                $utcFrom,
                $utcTo,
                $userTimezone,
                $campaign
            );
            for ($h = 0; $h < 24; $h++) {
                $byHour[$h]['cost'] = round((float) $byHour[$h]['cost'] + (float) ($apiByHour[$h] ?? 0), 4);
            }
        }

        if ($filters->hasActiveFilters()) {
            $byHour = $this->applyFiltersToHourlyChart(
                $campaignId,
                $utcFrom,
                $utcTo,
                $filters,
                $byHour,
                $hourExpr,
                $bucketBindTypes,
                $bucketBindParams,
                $force
            );
        }

        return $this->formatHourlyChartPayload($byHour);
    }

    /**
     * @param array<int, array{visitors: int, clicks: int, conversions: int, revenue: float, cost: float}> $byHour
     * @return array{labels: list<string>, datasets: array<string, list<float|int>>, granularity: string}
     */
    private function formatHourlyChartPayload(array $byHour): array
    {
        $labels = [];
        $datasets = [
            'visitors' => [],
            'clicks' => [],
            'conversions' => [],
            'revenue' => [],
            'cost' => [],
        ];
        for ($h = 0; $h < 24; $h++) {
            $labels[] = ($h === 0 ? '12 AM' : ($h < 12 ? $h . ' AM' : ($h === 12 ? '12 PM' : ($h - 12) . ' PM')));
            foreach (array_keys($datasets) as $key) {
                $datasets[$key][] = $byHour[$h][$key];
            }
        }

        return ['labels' => $labels, 'datasets' => $datasets, 'granularity' => 'hour'];
    }

    /**
     * @param array<string, mixed>|null $campaign
     * @return array{labels: list<string>, datasets: array<string, list<float|int>>, granularity: string}
     */
    private function chartDaily(
        int $campaignId,
        string $dateFrom,
        string $dateTo,
        string $utcFrom,
        string $utcTo,
        string $userTimezone,
        CampaignStatsQueryFilters $filters,
        ?array $campaign = null
    ): array {
        ReportingQueryCancel::throwIfAborted();
        $fromPreAgg = $this->chartDailyFromPreAggregate(
            $campaignId,
            $dateFrom,
            $dateTo,
            $utcFrom,
            $utcTo,
            $userTimezone,
            $filters,
            $campaign
        );
        if ($fromPreAgg !== null) {
            return $fromPreAgg;
        }

        $needsScopedCost = $this->campaignUsesIntegratedApiCost($campaign) && $filters->requiresScopedCost();
        if (!$needsScopedCost || $filters->hasActiveFilters()) {
            return $this->chartDailyFastUnfiltered(
                $campaignId,
                $dateFrom,
                $dateTo,
                $utcFrom,
                $utcTo,
                $userTimezone,
                $campaign,
                $filters
            );
        }

        $clicksTable = $this->clicksTable;
        $usePersistedFlag = StatsExclusionFlag::columnExists($this->db, $clicksTable);
        $fbCase = '0';
        $gaCase = '0';
        $fbJoins = '';
        if ($needsScopedCost) {
            $scopedCost = CampaignStatsCostSql::campaignScopedCost($this->db, $clicksTable, $campaignId, $utcFrom, $utcTo);
            $fbCase = $scopedCost['fb'];
            $gaCase = $scopedCost['ga'];
            $fbJoins = $scopedCost['joins'];
        }
        $visitors = CampaignStatsExpressions::visitorCountExpr('cl', 'ts', $usePersistedFlag);
        $actionClicks = CampaignStatsExpressions::actionClicksCountExpr('cl', 'ts', $usePersistedFlag);
        $conversions = CampaignStatsExpressions::conversionsCountExpr('cl', 'ts', $usePersistedFlag);
        $filterKeys = $this->filterableKeys($campaignId, $dateFrom, $dateTo, $userTimezone);
        $timezoneOffset = CampaignStatsExpressions::mysqlTimezoneOffset($userTimezone, $dateFrom);
        $useUtcDay = ($timezoneOffset === '+00:00' || strtoupper($userTimezone) === 'UTC'
            || Formatter::canUseUtcSummaryDateRange($dateFrom, $dateTo, $utcFrom, $utcTo));

        [$filterSql, $filterTypes, $filterParams] = $filters->clickFilterSql($this->db, 'cl', $filterKeys);

        // Build CASE day buckets for non-UTC (same pattern as dashboard).
        $dayKeys = [];
        try {
            $userTz = new \DateTimeZone($userTimezone);
            $start = new \DateTimeImmutable($dateFrom . ' 00:00:00', $userTz);
            $end = new \DateTimeImmutable($dateTo . ' 00:00:00', $userTz);
            for ($d = $start; $d <= $end; $d = $d->modify('+1 day')) {
                $dayKeys[] = $d->format('Y-m-d');
            }
        } catch (\Exception $e) {
            $dayKeys = [];
            $useUtcDay = true;
        }

        $dayExpr = 'DATE(cl.ts)';
        $caseBindTypes = '';
        $caseBindParams = [];
        if (!$useUtcDay && $dayKeys !== []) {
            $utcTz = new \DateTimeZone('UTC');
            $parts = [];
            foreach ($dayKeys as $dayKey) {
                $dayStart = new \DateTimeImmutable($dayKey . ' 00:00:00', $userTz);
                $dayEndEx = $dayStart->modify('+1 day');
                $parts[] = 'WHEN cl.ts >= ? AND cl.ts < ? THEN ?';
                $caseBindParams[] = $dayStart->setTimezone($utcTz)->format('Y-m-d H:i:s');
                $caseBindParams[] = $dayEndEx->setTimezone($utcTz)->format('Y-m-d H:i:s');
                $caseBindParams[] = $dayKey;
                $caseBindTypes .= 'sss';
            }
            $dayExpr = 'CASE ' . implode(' ', $parts) . ' END';
        }

        $sql = "
            SELECT
                {$dayExpr} AS day,
                {$visitors} AS visitors,
                {$actionClicks} AS clicks,
                {$conversions} AS conversions,
                COALESCE(SUM(conv.revenue_sum), 0) AS revenue,
                COALESCE(SUM(cl.cost), 0) AS manual_cost,
                COALESCE(SUM({$fbCase}), 0) AS fb_cost,
                COALESCE(SUM({$gaCase}), 0) AS ga_cost
            FROM {$clicksTable} cl
            INNER JOIN campaigns cp ON cl.campaign_id = cp.id
            LEFT JOIN traffic_sources ts ON cp.traffic_source_id = ts.id
            " . CampaignStatsExpressions::conversionsAggJoin('cl', $clicksTable, true, $this->db) . "
            {$fbJoins}
            WHERE cl.campaign_id = ? AND cl.ts >= ? AND cl.ts <= ?{$filterSql}
            GROUP BY day
            ORDER BY day ASC
        ";

        $types = $caseBindTypes . 'iss' . $filterTypes;
        $params = array_merge($caseBindParams, [$campaignId, $utcFrom, $utcTo], $filterParams);
        if ($needsScopedCost) {
            // Join date binds sit between SELECT CASE placeholders and WHERE binds.
            // Order: CASE → conversionsAggJoin → scoped cost joins → WHERE.
            $types = $caseBindTypes . 'iss';
            $params = $caseBindParams;
            $types .= str_repeat('s', count($scopedCost['binds'])) . 'iss' . $filterTypes;
            $params = array_merge($params, [$campaignId, $utcFrom, $utcTo], $scopedCost['binds'], [$campaignId, $utcFrom, $utcTo], $filterParams);
        } else {
            $types = $caseBindTypes . 'iss' . 'iss' . $filterTypes;
            $params = array_merge(
                $caseBindParams,
                [$campaignId, $utcFrom, $utcTo],
                [$campaignId, $utcFrom, $utcTo],
                $filterParams
            );
        }

        $stmt = $this->db->prepare($sql);
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $result = $stmt->get_result();

        $labels = [];
        $datasets = [
            'visitors' => [],
            'clicks' => [],
            'conversions' => [],
            'revenue' => [],
            'cost' => [],
        ];
        while ($row = $result->fetch_assoc()) {
            $labels[] = (string)($row['day'] ?? '');
            $datasets['visitors'][] = (int)($row['visitors'] ?? 0);
            $datasets['clicks'][] = (int)($row['clicks'] ?? 0);
            $datasets['conversions'][] = (int)($row['conversions'] ?? 0);
            $datasets['revenue'][] = (float)($row['revenue'] ?? 0);
            $datasets['cost'][] = (float)($row['manual_cost'] ?? 0) + (float)($row['fb_cost'] ?? 0) + (float)($row['ga_cost'] ?? 0);
        }
        $stmt->close();

        $filled = CampaignStatsExpressions::fillChartDailySeries($dateFrom, $dateTo, $labels, $datasets);

        if (!$needsScopedCost && $this->campaignUsesIntegratedApiCost($campaign)) {
            $this->applyMetaSpendToDailyChartDatasets(
                $filled,
                $campaignId,
                $dateFrom,
                $dateTo,
                $utcFrom,
                $utcTo,
                $userTimezone,
                $campaign
            );
        }

        return ['labels' => $filled['labels'], 'datasets' => $filled['datasets'], 'granularity' => 'day'];
    }

    /**
     * Unfiltered multi-day chart without COUNT(DISTINCT) / conversions derived join.
     *
     * @param array<string, mixed>|null $campaign
     * @return array{labels: list<string>, datasets: array<string, list<float|int>>, granularity: string}
     */
    private function chartDailyFastUnfiltered(
        int $campaignId,
        string $dateFrom,
        string $dateTo,
        string $utcFrom,
        string $utcTo,
        string $userTimezone,
        ?array $campaign,
        ?CampaignStatsQueryFilters $filters = null
    ): array {
        $filters ??= new CampaignStatsQueryFilters();
        $timezoneOffset = CampaignStatsExpressions::mysqlTimezoneOffset($userTimezone, $dateFrom);
        $useUtcDay = ($timezoneOffset === '+00:00' || strtoupper($userTimezone) === 'UTC'
            || Formatter::canUseUtcSummaryDateRange($dateFrom, $dateTo, $utcFrom, $utcTo));

        $dayKeys = [];
        $userTz = null;
        try {
            $userTz = new \DateTimeZone($userTimezone);
            $start = new \DateTimeImmutable($dateFrom . ' 00:00:00', $userTz);
            $end = new \DateTimeImmutable($dateTo . ' 00:00:00', $userTz);
            for ($d = $start; $d <= $end; $d = $d->modify('+1 day')) {
                $dayKeys[] = $d->format('Y-m-d');
            }
        } catch (\Exception $e) {
            $dayKeys = [];
            $useUtcDay = true;
        }

        $dayExpr = 'DATE(cl.ts)';
        $caseBindTypes = '';
        $caseBindParams = [];
        if (!$useUtcDay && $dayKeys !== [] && $userTz instanceof \DateTimeZone) {
            $utcTz = new \DateTimeZone('UTC');
            $parts = [];
            foreach ($dayKeys as $dayKey) {
                $dayStart = new \DateTimeImmutable($dayKey . ' 00:00:00', $userTz);
                $dayEndEx = $dayStart->modify('+1 day');
                $parts[] = 'WHEN cl.ts >= ? AND cl.ts < ? THEN ?';
                $caseBindParams[] = $dayStart->setTimezone($utcTz)->format('Y-m-d H:i:s');
                $caseBindParams[] = $dayEndEx->setTimezone($utcTz)->format('Y-m-d H:i:s');
                $caseBindParams[] = $dayKey;
                $caseBindTypes .= 'sss';
            }
            $dayExpr = 'CASE ' . implode(' ', $parts) . ' END';
        }

        // Single-campaign daily visitors: campaign_ts COUNT(*) without exclude.
        $force = ClicksIndexHints::singleCampaignRangeForce($this->db);

        $sql = "
            SELECT {$dayExpr} AS day,
                   COUNT(*) AS visitors
            FROM clicks cl{$force}
            WHERE cl.campaign_id = ? AND cl.ts >= ? AND cl.ts <= ?
            GROUP BY day
            ORDER BY day ASC
        ";
        $types = $caseBindTypes . 'iss';
        $params = array_merge($caseBindParams, [$campaignId, $utcFrom, $utcTo]);
        $stmt = $this->db->prepare($sql);
        $labels = [];
        $datasets = [
            'visitors' => [],
            'clicks' => [],
            'conversions' => [],
            'revenue' => [],
            'cost' => [],
        ];
        $visByDay = [];
        if ($stmt !== false) {
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $result = $stmt->get_result();
            while ($row = $result->fetch_assoc()) {
                $day = (string) ($row['day'] ?? '');
                if ($day === '') {
                    continue;
                }
                $visByDay[$day] = (int) ($row['visitors'] ?? 0);
            }
            $stmt->close();
        }
        foreach ($this->queryExcludedChartBucketCounts(
            $campaignId,
            $utcFrom,
            $utcTo,
            $dayExpr,
            $caseBindTypes,
            $caseBindParams
        ) as $day => $excluded) {
            if (!isset($visByDay[$day])) {
                continue;
            }
            $visByDay[$day] = max(0, $visByDay[$day] - $excluded);
        }
        $lpCostByDay = $this->queryLeanChartLpCostByBucket(
            $campaignId,
            $utcFrom,
            $utcTo,
            $dayExpr,
            $caseBindTypes,
            $caseBindParams
        );
        foreach ($visByDay as $day => $visitors) {
            if ($visitors <= 0 && !isset($lpCostByDay[$day])) {
                continue;
            }
            $labels[] = $day;
            $datasets['visitors'][] = $visitors;
            $datasets['clicks'][] = (int) ($lpCostByDay[$day]['lp'] ?? 0);
            $datasets['conversions'][] = 0;
            $datasets['revenue'][] = 0.0;
            $datasets['cost'][] = (float) ($lpCostByDay[$day]['cost'] ?? 0);
        }
        $convWhere = ConversionStatsClassifier::conversionWhereSql('cv.event_key', $this->db);
        $convForce = $this->conversionsTsForceIndex();
        $joinExcl = $this->leanJoinExclusionSql();
        $convSql = "
            SELECT {$dayExpr} AS day,
                   COUNT(*) AS conversions,
                   COALESCE(SUM({$this->conversionAmountSql('cv')}), 0) AS revenue
            FROM conversions cv{$convForce}
            INNER JOIN clicks cl ON cl.click_id = cv.click_id
            WHERE cv.ts >= ? AND cv.ts <= ?
              AND cl.campaign_id = ? AND cl.ts >= ? AND cl.ts <= ?{$joinExcl}
              AND {$convWhere}
            GROUP BY day
        ";
        $convTypes = $caseBindTypes . 'ssiss';
        $convParams = array_merge($caseBindParams, [$utcFrom, $utcTo, $campaignId, $utcFrom, $utcTo]);
        $convStmt = $this->db->prepare($convSql);
        $convByDay = [];
        if ($convStmt !== false) {
            $convStmt->bind_param($convTypes, ...$convParams);
            $convStmt->execute();
            $convRes = $convStmt->get_result();
            while ($row = $convRes->fetch_assoc()) {
                $day = (string) ($row['day'] ?? '');
                if ($day !== '') {
                    $convByDay[$day] = [
                        'conversions' => (int) ($row['conversions'] ?? 0),
                        'revenue' => (float) ($row['revenue'] ?? 0),
                    ];
                }
            }
            $convStmt->close();
        }
        foreach ($labels as $i => $day) {
            if (isset($convByDay[$day])) {
                $datasets['conversions'][$i] = $convByDay[$day]['conversions'];
                $datasets['revenue'][$i] = $convByDay[$day]['revenue'];
            }
        }

        $filled = CampaignStatsExpressions::fillChartDailySeries($dateFrom, $dateTo, $labels, $datasets);
        if ($this->campaignUsesIntegratedApiCost($campaign)) {
            $this->applyMetaSpendToDailyChartDatasets(
                $filled,
                $campaignId,
                $dateFrom,
                $dateTo,
                $utcFrom,
                $utcTo,
                $userTimezone,
                $campaign
            );
        }

        if ($filters->hasActiveFilters()) {
            $filled = $this->applyFiltersToDailyChart(
                $campaignId,
                $utcFrom,
                $utcTo,
                $filters,
                $filled,
                $dayExpr,
                $caseBindTypes,
                $caseBindParams
            );
        }

        return ['labels' => $filled['labels'], 'datasets' => $filled['datasets'], 'granularity' => 'day'];
    }

    /**
     * Re-scale an unfiltered hourly chart to a token/offer/landing filter.
     *
     * @param array<int, array{visitors: int, clicks: int, conversions: int, revenue: float, cost: float}> $byHour
     * @param list<mixed> $bucketBindParams
     * @return array<int, array{visitors: int, clicks: int, conversions: int, revenue: float, cost: float}>
     */
    private function applyFiltersToHourlyChart(
        int $campaignId,
        string $utcFrom,
        string $utcTo,
        CampaignStatsQueryFilters $filters,
        array $byHour,
        string $hourExpr,
        string $bucketBindTypes,
        array $bucketBindParams,
        string $force
    ): array {
        $this->activeFilterKeys = $this->filterableKeys($campaignId, substr($utcFrom, 0, 10), substr($utcTo, 0, 10), 'UTC');
        [$filterSql, $filterTypes, $filterParams] = $filters->clickFilterSql($this->db, 'cl', $this->activeFilterKeys, false);
        $countForce = $this->leanScopedCountForce($filters, []);
        if ($countForce !== '') {
            $force = $countForce;
        }
        $sql = "
            SELECT {$hourExpr} AS hour, COUNT(*) AS visitors
            FROM clicks cl{$force}
            WHERE cl.campaign_id = ? AND cl.ts >= ? AND cl.ts <= ?{$filterSql}
            GROUP BY hour
        ";
        $types = $bucketBindTypes . 'iss' . $filterTypes;
        $params = array_merge($bucketBindParams, [$campaignId, $utcFrom, $utcTo], $filterParams);
        $stmt = $this->db->prepare($sql);
        $filteredVis = array_fill(0, 24, 0);
        if ($stmt !== false) {
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $result = $stmt->get_result();
            while ($row = $result->fetch_assoc()) {
                $hour = (int) ($row['hour'] ?? -1);
                if ($hour >= 0 && $hour <= 23) {
                    $filteredVis[$hour] = (int) ($row['visitors'] ?? 0);
                }
            }
            $stmt->close();
        }
        foreach ($this->queryExcludedChartBucketCounts(
            $campaignId,
            $utcFrom,
            $utcTo,
            $hourExpr,
            $bucketBindTypes,
            $bucketBindParams,
            $filterSql,
            $filterTypes,
            $filterParams
        ) as $hourKey => $excluded) {
            $hour = (int) $hourKey;
            if ($hour >= 0 && $hour <= 23) {
                $filteredVis[$hour] = max(0, $filteredVis[$hour] - $excluded);
            }
        }
        for ($h = 0; $h < 24; $h++) {
            $all = (int) $byHour[$h]['visitors'];
            $share = $all > 0 ? ($filteredVis[$h] / $all) : 0.0;
            $byHour[$h]['visitors'] = $filteredVis[$h];
            $byHour[$h]['clicks'] = (int) round(((int) $byHour[$h]['clicks']) * $share);
            $byHour[$h]['cost'] = round(((float) $byHour[$h]['cost']) * $share, 4);
            $byHour[$h]['conversions'] = 0;
            $byHour[$h]['revenue'] = 0.0;
        }
        $convWhere = ConversionStatsClassifier::conversionWhereSql('cv.event_key', $this->db);
        $convForce = $this->conversionsTsForceIndex();
        $joinExcl = $this->leanJoinExclusionSql();
        [$convFilterSql, $convFilterTypes, $convFilterParams] = $filters->clickFilterSql($this->db, 'cl', $this->activeFilterKeys);
        $convSql = "
            SELECT {$hourExpr} AS hour,
                   COUNT(*) AS conversions,
                   COALESCE(SUM({$this->conversionAmountSql('cv')}), 0) AS revenue
            FROM conversions cv{$convForce}
            INNER JOIN clicks cl ON cl.click_id = cv.click_id
            WHERE cv.ts >= ? AND cv.ts <= ?
              AND cl.campaign_id = ? AND cl.ts >= ? AND cl.ts <= ?{$joinExcl}{$convFilterSql}
              AND {$convWhere}
            GROUP BY hour
        ";
        $convTypes = $bucketBindTypes . 'ssiss' . $convFilterTypes;
        $convParams = array_merge($bucketBindParams, [$utcFrom, $utcTo, $campaignId, $utcFrom, $utcTo], $convFilterParams);
        $convStmt = $this->db->prepare($convSql);
        if ($convStmt !== false) {
            $convStmt->bind_param($convTypes, ...$convParams);
            $convStmt->execute();
            $convRes = $convStmt->get_result();
            while ($row = $convRes->fetch_assoc()) {
                $hour = (int) ($row['hour'] ?? -1);
                if ($hour >= 0 && $hour <= 23) {
                    $byHour[$hour]['conversions'] = (int) ($row['conversions'] ?? 0);
                    $byHour[$hour]['revenue'] = (float) ($row['revenue'] ?? 0);
                }
            }
            $convStmt->close();
        }

        return $byHour;
    }

    /**
     * Re-scale an unfiltered daily chart to a token/offer/landing filter.
     *
     * @param array{labels: list<string>, datasets: array<string, list<float|int>>} $filled
     * @param list<mixed> $caseBindParams
     * @return array{labels: list<string>, datasets: array<string, list<float|int>>}
     */
    private function applyFiltersToDailyChart(
        int $campaignId,
        string $utcFrom,
        string $utcTo,
        CampaignStatsQueryFilters $filters,
        array $filled,
        string $dayExpr,
        string $caseBindTypes,
        array $caseBindParams
    ): array {
        $this->activeFilterKeys = $this->filterableKeys($campaignId, substr($utcFrom, 0, 10), substr($utcTo, 0, 10), 'UTC');
        [$filterSql, $filterTypes, $filterParams] = $filters->clickFilterSql($this->db, 'cl', $this->activeFilterKeys, false);
        $force = $this->leanScopedCountForce($filters, []);
        $sql = "
            SELECT {$dayExpr} AS day, COUNT(*) AS visitors
            FROM clicks cl{$force}
            WHERE cl.campaign_id = ? AND cl.ts >= ? AND cl.ts <= ?{$filterSql}
            GROUP BY day
        ";
        $types = $caseBindTypes . 'iss' . $filterTypes;
        $params = array_merge($caseBindParams, [$campaignId, $utcFrom, $utcTo], $filterParams);
        $stmt = $this->db->prepare($sql);
        $filteredVis = [];
        if ($stmt !== false) {
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $result = $stmt->get_result();
            while ($row = $result->fetch_assoc()) {
                $day = (string) ($row['day'] ?? '');
                if ($day !== '') {
                    $filteredVis[$day] = (int) ($row['visitors'] ?? 0);
                }
            }
            $stmt->close();
        }
        foreach ($this->queryExcludedChartBucketCounts(
            $campaignId,
            $utcFrom,
            $utcTo,
            $dayExpr,
            $caseBindTypes,
            $caseBindParams,
            $filterSql,
            $filterTypes,
            $filterParams
        ) as $day => $excluded) {
            if (isset($filteredVis[$day])) {
                $filteredVis[$day] = max(0, $filteredVis[$day] - $excluded);
            }
        }
        $convByDay = [];
        $convWhere = ConversionStatsClassifier::conversionWhereSql('cv.event_key', $this->db);
        $convForce = $this->conversionsTsForceIndex();
        $joinExcl = $this->leanJoinExclusionSql();
        [$convFilterSql, $convFilterTypes, $convFilterParams] = $filters->clickFilterSql($this->db, 'cl', $this->activeFilterKeys);
        $convSql = "
            SELECT {$dayExpr} AS day,
                   COUNT(*) AS conversions,
                   COALESCE(SUM({$this->conversionAmountSql('cv')}), 0) AS revenue
            FROM conversions cv{$convForce}
            INNER JOIN clicks cl ON cl.click_id = cv.click_id
            WHERE cv.ts >= ? AND cv.ts <= ?
              AND cl.campaign_id = ? AND cl.ts >= ? AND cl.ts <= ?{$joinExcl}{$convFilterSql}
              AND {$convWhere}
            GROUP BY day
        ";
        $convTypes = $caseBindTypes . 'ssiss' . $convFilterTypes;
        $convParams = array_merge($caseBindParams, [$utcFrom, $utcTo, $campaignId, $utcFrom, $utcTo], $convFilterParams);
        $convStmt = $this->db->prepare($convSql);
        if ($convStmt !== false) {
            $convStmt->bind_param($convTypes, ...$convParams);
            $convStmt->execute();
            $convRes = $convStmt->get_result();
            while ($row = $convRes->fetch_assoc()) {
                $day = (string) ($row['day'] ?? '');
                if ($day !== '') {
                    $convByDay[$day] = [
                        'conversions' => (int) ($row['conversions'] ?? 0),
                        'revenue' => (float) ($row['revenue'] ?? 0),
                    ];
                }
            }
            $convStmt->close();
        }
        foreach ($filled['labels'] as $i => $day) {
            $all = (int) ($filled['datasets']['visitors'][$i] ?? 0);
            $filt = (int) ($filteredVis[$day] ?? 0);
            $share = $all > 0 ? ($filt / $all) : 0.0;
            $filled['datasets']['visitors'][$i] = $filt;
            $filled['datasets']['clicks'][$i] = (int) round(((int) ($filled['datasets']['clicks'][$i] ?? 0)) * $share);
            $filled['datasets']['cost'][$i] = round(((float) ($filled['datasets']['cost'][$i] ?? 0)) * $share, 4);
            $filled['datasets']['conversions'][$i] = (int) ($convByDay[$day]['conversions'] ?? 0);
            $filled['datasets']['revenue'][$i] = (float) ($convByDay[$day]['revenue'] ?? 0);
        }

        return $filled;
    }

    /**
     * @param array{labels: list<string>, datasets: array<string, list<float|int>>} $filled
     * @param array<string, mixed>|null $campaign
     */
    private function applyMetaSpendToDailyChartDatasets(
        array &$filled,
        int $campaignId,
        string $dateFrom,
        string $dateTo,
        string $utcFrom,
        string $utcTo,
        string $userTimezone,
        ?array $campaign
    ): void {
        $apiByDay = $this->metaApiSpendByUserDay(
            $campaignId,
            $dateFrom,
            $dateTo,
            $utcFrom,
            $utcTo,
            $userTimezone,
            $campaign
        );
        $dayIndex = 0;
        try {
            $userTz = new \DateTimeZone($userTimezone);
            $start = new \DateTimeImmutable($dateFrom . ' 00:00:00', $userTz);
            $end = new \DateTimeImmutable($dateTo . ' 00:00:00', $userTz);
            for ($d = $start; $d <= $end; $d = $d->modify('+1 day')) {
                $key = $d->format('Y-m-d');
                if (isset($filled['datasets']['cost'][$dayIndex])) {
                    $filled['datasets']['cost'][$dayIndex] = round(
                        (float) $filled['datasets']['cost'][$dayIndex] + (float) ($apiByDay[$key] ?? 0),
                        4
                    );
                }
                $dayIndex++;
            }
        } catch (\Exception $e) {
            // leave manual-only
        }
    }

    /**
     * Multi-day chart from clicks_daily_summary when filters allow (same eligibility as summary pre-agg).
     * Manual cost from summary; Meta API spend overlaid from hourly tables when present.
     *
     * @param array<string, mixed>|null $campaign
     * @return array{labels: list<string>, datasets: array<string, list<float|int>>, granularity: string}|null
     */
    private function chartDailyFromPreAggregate(
        int $campaignId,
        string $dateFrom,
        string $dateTo,
        string $utcFrom,
        string $utcTo,
        string $userTimezone,
        CampaignStatsQueryFilters $filters,
        ?array $campaign = null
    ): ?array {
        if (!$this->preAggregateReader->canUseSummary($filters)) {
            return null;
        }

        // summary_date is UTC DATE(ts). When the user calendar range does not match the
        // UTC summary_date span (common for non-UTC timezones), fall back to raw day buckets.
        if (!Formatter::canUseUtcSummaryDateRange($dateFrom, $dateTo, $utcFrom, $utcTo)) {
            return null;
        }

        $summaryDateFrom = substr($utcFrom, 0, 10);
        $summaryDateTo = substr($utcTo, 0, 10);

        if (!TimezoneSummaryBlend::isSummaryReliable($this->db, [$campaignId], $summaryDateFrom, $summaryDateTo)) {
            return null;
        }

        $rows = $this->preAggregateReader->queryChartDailyRows(
            $campaignId,
            $summaryDateFrom,
            $summaryDateTo,
            $filters
        );
        if ($rows === null) {
            return null;
        }

        $labels = [];
        $datasets = [
            'visitors' => [],
            'clicks' => [],
            'conversions' => [],
            'revenue' => [],
            'cost' => [],
        ];
        foreach ($rows as $row) {
            $labels[] = (string)($row['day'] ?? '');
            $datasets['visitors'][] = (int)($row['visitors'] ?? 0);
            $datasets['clicks'][] = (int)($row['lp_clicks'] ?? 0) + (int)($row['direct_clicks'] ?? 0);
            $datasets['conversions'][] = (int)($row['conversions'] ?? 0);
            $datasets['revenue'][] = (float)($row['revenue'] ?? 0);
            $datasets['cost'][] = (float)($row['manual_cost'] ?? 0);
        }

        $filled = CampaignStatsExpressions::fillChartDailySeries($dateFrom, $dateTo, $labels, $datasets);

        if ($this->campaignUsesIntegratedApiCost($campaign) && !$filters->requiresScopedCost()) {
            $apiByDay = $this->metaApiSpendByUserDay(
                $campaignId,
                $dateFrom,
                $dateTo,
                $utcFrom,
                $utcTo,
                $userTimezone,
                $campaign
            );
            $dayIndex = 0;
            try {
                $userTz = new \DateTimeZone($userTimezone);
                $start = new \DateTimeImmutable($dateFrom . ' 00:00:00', $userTz);
                $end = new \DateTimeImmutable($dateTo . ' 00:00:00', $userTz);
                for ($d = $start; $d <= $end; $d = $d->modify('+1 day')) {
                    $key = $d->format('Y-m-d');
                    if (isset($filled['datasets']['cost'][$dayIndex])) {
                        $filled['datasets']['cost'][$dayIndex] = round(
                            (float) $filled['datasets']['cost'][$dayIndex] + (float) ($apiByDay[$key] ?? 0),
                            4
                        );
                    }
                    $dayIndex++;
                }
            } catch (\Exception $e) {
                // leave manual-only
            }
        }

        return ['labels' => $filled['labels'], 'datasets' => $filled['datasets'], 'granularity' => 'day'];
    }

    /**
     * Meta hourly spend bucketed into user-timezone hours (single calendar day).
     * Runs over ad_hourly_costs rows only — never scans clicks.
     *
     * @param array<string, mixed>|null $campaign
     * @return array<int, float> hour (0-23) => spend
     */
    private function metaApiSpendByUserHour(
        int $campaignId,
        string $dateFrom,
        string $utcFrom,
        string $utcTo,
        string $userTimezone,
        ?array $campaign
    ): array {
        $out = array_fill(0, 24, 0.0);
        $meta = $this->resolveMetaCampaignMapContext($campaign);
        if ($meta === null) {
            return $out;
        }

        $offset = CampaignStatsExpressions::mysqlTimezoneOffset($userTimezone, $dateFrom);
        $dateFromDay = substr($utcFrom, 0, 10);
        $dateToDay = substr($utcTo, 0, 10);
        $dateFromHour = (int) substr($utcFrom, 11, 2);
        $dateToHour = (int) substr($utcTo, 11, 2);
        $accountSql = ($meta['integration_id'] !== null && $meta['integration_id'] > 0)
            ? ' AND a.ad_account_id = ?'
            : '';

        $hourExpr = "COALESCE(HOUR(CONVERT_TZ(TIMESTAMP(a.date, MAKETIME(a.hour, 0, 0)), '+00:00', ?)), -1)";
        $sql = "
            SELECT {$hourExpr} AS hour, COALESCE(SUM(a.delta_spend), 0) AS spend
            FROM ad_hourly_costs a
            INNER JOIN facebook_adset_campaign_map facm
                ON facm.adset_id = a.adset_id
                AND facm.meta_campaign_id = ?
                AND facm.facebook_marketing_ad_account_id = ?
            WHERE (a.date > ? OR (a.date = ? AND a.hour >= ?))
              AND (a.date < ? OR (a.date = ? AND a.hour <= ?))
              {$accountSql}
            GROUP BY hour
        ";
        $types = 'ssississi';
        $params = [
            $offset,
            $meta['meta_campaign_id'],
            $meta['ad_account_row_id'],
            $dateFromDay,
            $dateFromDay,
            $dateFromHour,
            $dateToDay,
            $dateToDay,
            $dateToHour,
        ];
        if ($meta['integration_id'] !== null && $meta['integration_id'] > 0) {
            $types .= 'i';
            $params[] = $meta['integration_id'];
        }

        $stmt = $this->db->prepare($sql);
        if ($stmt !== false) {
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $h = (int) ($row['hour'] ?? -1);
                if ($h >= 0 && $h <= 23) {
                    $out[$h] += (float) ($row['spend'] ?? 0);
                }
            }
            $stmt->close();
        }

        // Adset-only hours (no ad-level cost that hour).
        $asAccountSql = ($meta['integration_id'] !== null && $meta['integration_id'] > 0)
            ? ' AND as_cost.ad_account_id = ?'
            : '';
        $asHourExpr = "COALESCE(HOUR(CONVERT_TZ(TIMESTAMP(as_cost.date, MAKETIME(as_cost.hour, 0, 0)), '+00:00', ?)), -1)";
        $asSql = "
            SELECT {$asHourExpr} AS hour, COALESCE(SUM(as_cost.delta_spend), 0) AS spend
            FROM adset_hourly_costs as_cost
            INNER JOIN facebook_adset_campaign_map facm
                ON facm.adset_id = as_cost.adset_id
                AND facm.meta_campaign_id = ?
                AND facm.facebook_marketing_ad_account_id = ?
            WHERE (as_cost.date > ? OR (as_cost.date = ? AND as_cost.hour >= ?))
              AND (as_cost.date < ? OR (as_cost.date = ? AND as_cost.hour <= ?))
              {$asAccountSql}
              AND NOT EXISTS (
                SELECT 1 FROM ad_hourly_costs a
                WHERE a.adset_id = as_cost.adset_id
                  AND a.date = as_cost.date
                  AND a.hour = as_cost.hour
                  " . (($meta['integration_id'] !== null && $meta['integration_id'] > 0)
                    ? ' AND a.ad_account_id = as_cost.ad_account_id'
                    : '') . "
              )
            GROUP BY hour
        ";
        $asTypes = 'ssississi';
        $asParams = [
            $offset,
            $meta['meta_campaign_id'],
            $meta['ad_account_row_id'],
            $dateFromDay,
            $dateFromDay,
            $dateFromHour,
            $dateToDay,
            $dateToDay,
            $dateToHour,
        ];
        if ($meta['integration_id'] !== null && $meta['integration_id'] > 0) {
            $asTypes .= 'i';
            $asParams[] = $meta['integration_id'];
        }
        $asStmt = $this->db->prepare($asSql);
        if ($asStmt !== false) {
            $asStmt->bind_param($asTypes, ...$asParams);
            $asStmt->execute();
            $asRes = $asStmt->get_result();
            while ($row = $asRes->fetch_assoc()) {
                $h = (int) ($row['hour'] ?? -1);
                if ($h >= 0 && $h <= 23) {
                    $out[$h] += (float) ($row['spend'] ?? 0);
                }
            }
            $asStmt->close();
        }

        return $out;
    }

    /**
     * Meta hourly spend bucketed into user calendar days.
     *
     * @param array<string, mixed>|null $campaign
     * @return array<string, float> Y-m-d => spend
     */
    private function metaApiSpendByUserDay(
        int $campaignId,
        string $dateFrom,
        string $dateTo,
        string $utcFrom,
        string $utcTo,
        string $userTimezone,
        ?array $campaign
    ): array {
        $out = [];
        $meta = $this->resolveMetaCampaignMapContext($campaign);
        if ($meta === null) {
            return $out;
        }

        $offset = CampaignStatsExpressions::mysqlTimezoneOffset($userTimezone, $dateFrom);
        $dateFromDay = substr($utcFrom, 0, 10);
        $dateToDay = substr($utcTo, 0, 10);
        $dateFromHour = (int) substr($utcFrom, 11, 2);
        $dateToHour = (int) substr($utcTo, 11, 2);
        $accountSql = ($meta['integration_id'] !== null && $meta['integration_id'] > 0)
            ? ' AND a.ad_account_id = ?'
            : '';

        $dayExpr = "DATE(CONVERT_TZ(TIMESTAMP(a.date, MAKETIME(a.hour, 0, 0)), '+00:00', ?))";
        $sql = "
            SELECT {$dayExpr} AS day, COALESCE(SUM(a.delta_spend), 0) AS spend
            FROM ad_hourly_costs a
            INNER JOIN facebook_adset_campaign_map facm
                ON facm.adset_id = a.adset_id
                AND facm.meta_campaign_id = ?
                AND facm.facebook_marketing_ad_account_id = ?
            WHERE (a.date > ? OR (a.date = ? AND a.hour >= ?))
              AND (a.date < ? OR (a.date = ? AND a.hour <= ?))
              {$accountSql}
            GROUP BY day
        ";
        $types = 'ssississi';
        $params = [
            $offset,
            $meta['meta_campaign_id'],
            $meta['ad_account_row_id'],
            $dateFromDay,
            $dateFromDay,
            $dateFromHour,
            $dateToDay,
            $dateToDay,
            $dateToHour,
        ];
        if ($meta['integration_id'] !== null && $meta['integration_id'] > 0) {
            $types .= 'i';
            $params[] = $meta['integration_id'];
        }

        $stmt = $this->db->prepare($sql);
        if ($stmt !== false) {
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $day = (string) ($row['day'] ?? '');
                if ($day !== '') {
                    $out[$day] = ($out[$day] ?? 0.0) + (float) ($row['spend'] ?? 0);
                }
            }
            $stmt->close();
        }

        $asAccountSql = ($meta['integration_id'] !== null && $meta['integration_id'] > 0)
            ? ' AND as_cost.ad_account_id = ?'
            : '';
        $asDayExpr = "DATE(CONVERT_TZ(TIMESTAMP(as_cost.date, MAKETIME(as_cost.hour, 0, 0)), '+00:00', ?))";
        $asSql = "
            SELECT {$asDayExpr} AS day, COALESCE(SUM(as_cost.delta_spend), 0) AS spend
            FROM adset_hourly_costs as_cost
            INNER JOIN facebook_adset_campaign_map facm
                ON facm.adset_id = as_cost.adset_id
                AND facm.meta_campaign_id = ?
                AND facm.facebook_marketing_ad_account_id = ?
            WHERE (as_cost.date > ? OR (as_cost.date = ? AND as_cost.hour >= ?))
              AND (as_cost.date < ? OR (as_cost.date = ? AND as_cost.hour <= ?))
              {$asAccountSql}
              AND NOT EXISTS (
                SELECT 1 FROM ad_hourly_costs a
                WHERE a.adset_id = as_cost.adset_id
                  AND a.date = as_cost.date
                  AND a.hour = as_cost.hour
                  " . (($meta['integration_id'] !== null && $meta['integration_id'] > 0)
                    ? ' AND a.ad_account_id = as_cost.ad_account_id'
                    : '') . "
              )
            GROUP BY day
        ";
        $asTypes = 'ssississi';
        $asParams = [
            $offset,
            $meta['meta_campaign_id'],
            $meta['ad_account_row_id'],
            $dateFromDay,
            $dateFromDay,
            $dateFromHour,
            $dateToDay,
            $dateToDay,
            $dateToHour,
        ];
        if ($meta['integration_id'] !== null && $meta['integration_id'] > 0) {
            $asTypes .= 'i';
            $asParams[] = $meta['integration_id'];
        }
        $asStmt = $this->db->prepare($asSql);
        if ($asStmt !== false) {
            $asStmt->bind_param($asTypes, ...$asParams);
            $asStmt->execute();
            $asRes = $asStmt->get_result();
            while ($row = $asRes->fetch_assoc()) {
                $day = (string) ($row['day'] ?? '');
                if ($day !== '') {
                    $out[$day] = ($out[$day] ?? 0.0) + (float) ($row['spend'] ?? 0);
                }
            }
            $asStmt->close();
        }

        return $out;
    }

    /**
     * @param array<string, mixed>|null $campaign
     * @return array{meta_campaign_id: string, ad_account_row_id: int, integration_id: int|null}|null
     */
    private function resolveMetaCampaignMapContext(?array $campaign): ?array
    {
        if ($campaign === null || empty($campaign['facebook_marketing_campaign_id'])) {
            return null;
        }
        $mapCheck = $this->db->query("SHOW TABLES LIKE 'facebook_adset_campaign_map'");
        if (!$mapCheck || $mapCheck->num_rows === 0) {
            return null;
        }

        $adAccountRowId = (int) ($campaign['facebook_marketing_ad_account_id'] ?? 0);
        $stmt = $this->db->prepare(
            'SELECT meta_campaign_id FROM facebook_marketing_campaigns WHERE id = ? LIMIT 1'
        );
        if ($stmt === false) {
            return null;
        }
        $fmcId = (int) $campaign['facebook_marketing_campaign_id'];
        $stmt->bind_param('i', $fmcId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row || empty($row['meta_campaign_id'])) {
            return null;
        }

        $integrationId = null;
        if ($adAccountRowId > 0) {
            $s = $this->db->prepare(
                'SELECT facebook_marketing_integration_id FROM facebook_marketing_ad_accounts WHERE id = ? LIMIT 1'
            );
            if ($s !== false) {
                $s->bind_param('i', $adAccountRowId);
                $s->execute();
                $ar = $s->get_result()->fetch_assoc();
                $s->close();
                if ($ar && $ar['facebook_marketing_integration_id'] !== null) {
                    $integrationId = (int) $ar['facebook_marketing_integration_id'];
                }
            }
        }

        return [
            'meta_campaign_id' => (string) $row['meta_campaign_id'],
            'ad_account_row_id' => $adAccountRowId,
            'integration_id' => $integrationId,
        ];
    }

    private function calendarDaysBetween(string $dateFrom, string $dateTo): int
    {
        $from = new \DateTimeImmutable($dateFrom);
        $to = new \DateTimeImmutable($dateTo);
        if ($to < $from) {
            return 0;
        }

        return (int)$from->diff($to)->days + 1;
    }

    /**
     * @return list<string>
     */
    private function filterableKeys(int $campaignId, string $dateFrom, string $dateTo, string $timezone): array
    {
        $campaign = (new Campaign($this->db))->getById($campaignId);
        if ($campaign === null) {
            return [];
        }

        return CampaignStatsDimensionRegistry::filterableKeysForCampaign(
            $campaign,
            new TrafficSource($this->db),
            $this->db,
            $dateFrom,
            $dateTo,
            $timezone
        );
    }

    private function conversionAmountSql(string $alias = 'cv'): string
    {
        return \SimpleKuma\Tracking\ConversionRevenue::amountSql($this->db, $alias);
    }
}
