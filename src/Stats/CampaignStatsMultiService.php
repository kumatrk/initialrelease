<?php

declare(strict_types=1);

namespace SimpleKuma\Stats;

use mysqli;
use SimpleKuma\Entity\Campaign;
use SimpleKuma\Facebook\FacebookCostAggregator;
use SimpleKuma\Honeycomb\HoneycombCostAggregator;
use SimpleKuma\Tracking\ConversionStatsClassifier;
use SimpleKuma\Utils\Formatter;

/**
 * Combined multi/all-campaign Hermes stats (additive path).
 * Single-campaign callers must keep using CampaignStatsV2Service directly.
 */
final class CampaignStatsMultiService
{
    /** @var list<string> */
    public const ALLOWED_BREAKDOWN_DIMS = ['campaign', 'date', 'week', 'day_of_week', 'offer', 'landing'];

    private mysqli $db;
    private CampaignStatsPreAggregateReader $preAggregateReader;
    private CampaignStatsV2Service $v2;
    private CampaignStatsBotCounts $botCounts;
    private bool $withBots = true;

    /** @var array<int, int> Opt-ins per hour from the last hourly breakdown scan. */
    private array $hourOptins = [];

    public function __construct(mysqli $db)
    {
        $this->db = $db;
        $this->botCounts = new CampaignStatsBotCounts($db);
        $this->preAggregateReader = new CampaignStatsPreAggregateReader($db);
        $this->v2 = new CampaignStatsV2Service($db);
    }

    /**
     * @param list<int> $campaignIds
     * @return array<string, mixed>
     */
    public function getSummary(
        array $campaignIds,
        string $dateFrom,
        string $dateTo,
        string $timezone,
        ?CampaignStatsQueryFilters $filters = null
    ): array {
        $campaignIds = $this->normalizeIds($campaignIds);
        $this->assertMultiFilters($filters ??= new CampaignStatsQueryFilters());
        if (count($campaignIds) === 1) {
            return $this->v2->getSummary($campaignIds[0], $dateFrom, $dateTo, $timezone, $filters);
        }

        ReportingQueryCancel::throwIfAborted();
        $utcRange = Formatter::convertDateRangeToUTC($dateFrom, $dateTo, $timezone);
        $totals = null;
        $source = 'raw_clicks_cover';

        if ($this->preAggregateReader->canUseSummary($filters)) {
            if (Formatter::canUseUtcSummaryDateRange($dateFrom, $dateTo, $utcRange['from'], $utcRange['to'])) {
                $summaryDateFrom = substr($utcRange['from'], 0, 10);
                $summaryDateTo = substr($utcRange['to'], 0, 10);
                // Per-campaign reliability: aggregate ratio can hide one incomplete campaign.
                if ($this->allCampaignsSummaryReliable($campaignIds, $summaryDateFrom, $summaryDateTo)) {
                    $totals = $this->preAggregateReader->querySummaryTotals(
                        $campaignIds,
                        $summaryDateFrom,
                        $summaryDateTo,
                        $filters
                    );
                    if ($totals !== null && !TimezoneSummaryBlend::summaryVisitorTotalsSuspect($totals)) {
                        $source = 'pre_aggregate';
                    } else {
                        $totals = null;
                    }
                }
            } else {
                // Non-UTC: same hard rule as Dashboard / single-campaign Hermes —
                // full UTC days from clicks_daily_summary, thin raw edges only.
                $segments = TimezoneSummaryBlend::segments($utcRange['from'], $utcRange['to']);
                if (TimezoneSummaryBlend::resolveSource($segments) !== 'raw_clicks') {
                    $blended = $this->querySummaryTotalsBlendedMulti($campaignIds, $segments, $filters);
                    if ($blended !== null
                        && !TimezoneSummaryBlend::summaryVisitorTotalsSuspect($blended['totals'] ?? [])
                    ) {
                        $totals = $blended['totals'];
                        $source = $blended['source'];
                    }
                }
            }
        }

        if ($totals === null) {
            // Single non-UTC day (or unreliable summary): indexed lean cover / campaign_ts.
            // Classifier keeps opt-ins out of Conversions/Revenue (Dashboard parity).
            $totals = $this->queryLeanSummaryTotalsMulti(
                $campaignIds,
                $utcRange['from'],
                $utcRange['to'],
                $filters
            );
            $source = 'raw_clicks_cover';
        }

        if ($totals === null) {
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
            $source = 'empty';
        }

        // After routing: reliability checks above keep reading stored bot_clicks.
        if ($this->withBots && $source !== 'empty') {
            $stored = (int) ($totals['bot_clicks'] ?? 0);
            $totals['bot_clicks'] = $source === 'raw_clicks_cover'
                ? ($this->botCounts->total($campaignIds, $utcRange['from'], $utcRange['to']) ?? $stored)
                : $this->botCounts->summaryTotal($campaignIds, $utcRange['from'], $utcRange['to'], $stored);
        }

        $totalCost = $this->resolveTotalCost(
            $campaignIds,
            $utcRange['from'],
            $utcRange['to'],
            $timezone,
            (float) ($totals['manual_cost'] ?? 0)
        );

        return $this->formatSummaryPayload(
            $campaignIds,
            $dateFrom,
            $dateTo,
            $timezone,
            $totals,
            $totalCost,
            $source
        );
    }

    /**
     * @param list<int> $campaignIds
     * @return array{labels: list<string>, datasets: array<string, list<float|int>>, granularity: string}
     */
    public function getChart(
        array $campaignIds,
        string $dateFrom,
        string $dateTo,
        string $timezone,
        string $granularity = 'auto',
        ?CampaignStatsQueryFilters $filters = null
    ): array {
        $campaignIds = $this->normalizeIds($campaignIds);
        $this->assertMultiFilters($filters ??= new CampaignStatsQueryFilters());
        if (count($campaignIds) === 1) {
            return $this->v2->getChart($campaignIds[0], $dateFrom, $dateTo, $timezone, $granularity, $filters);
        }

        ReportingQueryCancel::throwIfAborted();
        $utcRange = Formatter::convertDateRangeToUTC($dateFrom, $dateTo, $timezone);
        $isSingleDay = ($dateFrom === $dateTo);
        $useHourly = ($granularity === 'hour') || ($granularity === 'auto' && $isSingleDay);

        if ($useHourly) {
            return $this->chartHourlyMulti(
                $campaignIds,
                $dateFrom,
                $utcRange['from'],
                $utcRange['to'],
                $timezone,
                $filters
            );
        }

        return $this->chartDailyMulti(
            $campaignIds,
            $dateFrom,
            $dateTo,
            $utcRange['from'],
            $utcRange['to'],
            $timezone,
            $filters
        );
    }

    /**
     * Chart insights for multi: hour + day_of_week via summary-safe breakdown.
     *
     * @param list<int> $campaignIds
     * @return array<string, mixed>
     */
    public function getChartInsights(
        array $campaignIds,
        string $dateFrom,
        string $dateTo,
        string $timezone,
        ?CampaignStatsQueryFilters $filters = null
    ): array {
        $campaignIds = $this->normalizeIds($campaignIds);
        $this->assertMultiFilters($filters ??= new CampaignStatsQueryFilters());
        if (count($campaignIds) === 1) {
            return $this->v2->getChartInsights($campaignIds[0], $dateFrom, $dateTo, $timezone, $filters);
        }

        $hour = $this->insightFromBreakdown($campaignIds, $dateFrom, $dateTo, $timezone, 'hour', $filters);
        $dayOfWeek = $this->insightFromBreakdown($campaignIds, $dateFrom, $dateTo, $timezone, 'day_of_week', $filters);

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
     * @param list<int> $campaignIds
     * @param list<string> $dimensions
     * @param list<array{dimension: string, value: string}> $parentPath
     * @return array<string, mixed>
     */
    public function getBreakdown(
        array $campaignIds,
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
        string $layout = 'nested',
        bool $exportAll = false
    ): array {
        $campaignIds = $this->normalizeIds($campaignIds);
        $this->assertMultiFilters($filters ??= new CampaignStatsQueryFilters());
        if (count($campaignIds) === 1) {
            return $this->v2->getBreakdown(
                $campaignIds[0],
                $dateFrom,
                $dateTo,
                $timezone,
                $dimensions,
                $parentPath,
                $page,
                $perPage,
                $sort,
                $order,
                $filters,
                false,
                $layout,
                $exportAll
            );
        }

        ReportingQueryCancel::throwIfAborted();
        $dimensions = array_values(array_filter(array_map('strval', $dimensions)));
        if ($dimensions === []) {
            throw new \InvalidArgumentException('At least one breakdown dimension is required.');
        }
        if ($parentPath !== []) {
            throw new \InvalidArgumentException('Nested breakdown expand is not available for multi-campaign reports.');
        }
        if ($layout === 'flat' && count($dimensions) > 1) {
            throw new \InvalidArgumentException('Flat multi-dimension layout is not available for multi-campaign reports.');
        }

        $groupBy = $dimensions[0];
        // Hour L0 is lean cover — for multi we only allow day_of_week/date/week/offer/landing/campaign from summary.
        // Hour: use lean cover IN like chart.
        if (!in_array($groupBy, self::ALLOWED_BREAKDOWN_DIMS, true) && $groupBy !== 'hour') {
            throw new \InvalidArgumentException(
                'Dimension "' . $groupBy . '" is not available for multi-campaign reports. '
                . 'Use Campaign, Date, Week, Day of week, Offer, Landing, or Hour.'
            );
        }

        $utcRange = Formatter::convertDateRangeToUTC($dateFrom, $dateTo, $timezone);
        $rows = [];

        if ($groupBy === 'hour') {
            $chart = $this->chartHourlyMulti(
                $campaignIds,
                $dateFrom,
                $utcRange['from'],
                $utcRange['to'],
                $timezone,
                $filters,
                $this->withBots
            );
            $hourBots = [];
            if ($this->withBots) {
                $hourExpr = CampaignStatsExpressions::groupKeyParts(
                    'hour',
                    CampaignStatsExpressions::mysqlTimezoneOffset($timezone, $dateFrom)
                )['expr'];
                $hourBots = $this->botCounts->grouped($campaignIds, $utcRange['from'], $utcRange['to'], [$hourExpr]) ?? [];
            }
            foreach ($chart['labels'] as $i => $label) {
                $visitors = (int) ($chart['datasets']['visitors'][$i] ?? 0);
                $clicks = (int) ($chart['datasets']['clicks'][$i] ?? 0);
                $conversions = (int) ($chart['datasets']['conversions'][$i] ?? 0);
                $cost = (float) ($chart['datasets']['cost'][$i] ?? 0);
                $revenue = (float) ($chart['datasets']['revenue'][$i] ?? 0);
                // Must use formatMetricsRow — raw rows omit conversion_rate/roi and Hermes prints NaN%.
                $formatted = CampaignStatsExpressions::formatMetricsRow(
                    (string) $i,
                    (string) $label,
                    [
                        'clicks' => $visitors,
                        'lp_clicks' => $clicks,
                        'conversions' => $conversions,
                        'optins' => $this->hourOptins[$i] ?? 0,
                        'bot_clicks' => $hourBots[$i] ?? 0,
                        'cost' => $cost,
                        'revenue' => $revenue,
                    ]
                );
                $formatted['group_key'] = (string) $i;
                $formatted['name'] = (string) $label;
                $formatted['direct_clicks'] = 0;
                $formatted['action_clicks'] = $clicks;
                $rows[] = $formatted;
            }
        } else {
            $canUtc = Formatter::canUseUtcSummaryDateRange($dateFrom, $dateTo, $utcRange['from'], $utcRange['to']);
            $summaryDateFrom = substr($utcRange['from'], 0, 10);
            $summaryDateTo = substr($utcRange['to'], 0, 10);
            $useSummary = $canUtc && $this->allCampaignsSummaryReliable($campaignIds, $summaryDateFrom, $summaryDateTo);
            if ($useSummary) {
                $fetched = $this->preAggregateReader->queryBreakdownRows(
                    $campaignIds,
                    $groupBy,
                    $summaryDateFrom,
                    $summaryDateTo,
                    [],
                    $filters
                );
                $rows = $fetched ?? [];
            } elseif ($groupBy === 'campaign') {
                $rows = $this->queryLeanCampaignBreakdown(
                    $campaignIds,
                    $utcRange['from'],
                    $utcRange['to'],
                    $filters
                );
            } else {
                throw new \InvalidArgumentException(
                    'Multi-campaign breakdown for this dimension needs a reliable daily summary for every selected campaign. Try UTC dates, Campaign dimension, or a shorter range.'
                );
            }

            // Overlay batch API costs for Campaign dim (exact per row); others keep summary manual cost
            // and add a proportional share of combined API spend.
            $costByCampaign = $this->batchCostByCampaignId(
                $campaignIds,
                $utcRange['from'],
                $utcRange['to'],
                $timezone
            );
            if ($groupBy === 'campaign') {
                foreach ($rows as &$row) {
                    $cid = (int) ($row['group'] ?? $row['group_key'] ?? 0);
                    $manual = (float) ($row['cost'] ?? 0);
                    $apiTotal = (float) ($costByCampaign[$cid] ?? $manual);
                    $row['cost'] = round($apiTotal, 4);
                    $rev = (float) ($row['revenue'] ?? 0);
                    $row['profit'] = round($rev - $apiTotal, 4);
                    $row['roi'] = $apiTotal > 0 ? round((($rev - $apiTotal) / $apiTotal) * 100, 2) : 0.0;
                }
                unset($row);
            } else {
                $manualSum = 0.0;
                $visitorSum = 0;
                foreach ($rows as $row) {
                    $manualSum += (float) ($row['cost'] ?? 0);
                    $visitorSum += (int) ($row['clicks'] ?? 0);
                }
                $combinedApi = array_sum($costByCampaign);
                $apiExtra = max(0.0, $combinedApi - $manualSum);
                foreach ($rows as &$row) {
                    $share = $visitorSum > 0
                        ? ((int) ($row['clicks'] ?? 0) / $visitorSum)
                        : 0.0;
                    $cost = (float) ($row['cost'] ?? 0) + ($apiExtra * $share);
                    $row['cost'] = round($cost, 4);
                    $rev = (float) ($row['revenue'] ?? 0);
                    $row['profit'] = round($rev - $cost, 4);
                    $row['roi'] = $cost > 0 ? round((($rev - $cost) / $cost) * 100, 2) : 0.0;
                }
                unset($row);
            }

            if ($this->withBots) {
                $botDim = $groupBy === 'campaign' ? 'kuma_campaign' : $groupBy;
                $botExpr = $groupBy === 'campaign'
                    ? 'cl.campaign_id'
                    : CampaignStatsExpressions::groupKeyParts($groupBy, '+00:00')['expr'];
                $reader = $this->preAggregateReader;
                $rows = $useSummary
                    ? $this->botCounts->overlayRows(
                        $rows,
                        $campaignIds,
                        $utcRange['from'],
                        $utcRange['to'],
                        [$botDim],
                        [$botExpr],
                        '',
                        '',
                        [],
                        static fn (string $from, string $to): ?array => $reader->queryBreakdownRows($campaignIds, $groupBy, $from, $to, [], $filters),
                        false,
                        static fn (string $from, string $to): ?array => $reader->queryStoredBotsByDay($campaignIds, $groupBy, $from, $to)
                    )
                    : $this->botCounts->apply(
                        $rows,
                        $this->botCounts->grouped($campaignIds, $utcRange['from'], $utcRange['to'], [$botExpr]) ?? [],
                        [$botDim]
                    );
            }
        }

        // Match single-campaign time dims: default metric sort → chronological group order.
        if (in_array($groupBy, ['hour', 'date', 'week', 'day_of_week'], true)
            && ($sort === 'clicks' || $sort === 'visitors')
        ) {
            $sort = 'group';
            $order = 'asc';
        }

        // Time dims store a sortable key in group (0–23 / YYYY-MM-DD / weekday index).
        // Sorting by name must use that key — labels like "1 AM" / "1 PM" sort alphabetically.
        $timeDims = ['hour', 'date', 'week', 'day_of_week'];
        $sortByGroup = ($sort === 'group' || $sort === 'name')
            && in_array($groupBy, $timeDims, true);
        $sortKey = ($sort === 'group' || $sort === 'name')
            ? ($sortByGroup ? 'group' : 'name')
            : $sort;
        $orderDir = strtolower($order) === 'asc' ? 1 : -1;
        usort($rows, static function (array $a, array $b) use ($sortKey, $sortByGroup, $orderDir): int {
            if ($sortByGroup || $sortKey === 'group') {
                return CampaignStatsExpressions::compareBreakdownRowsByGroup($a, $b) * $orderDir;
            }
            $av = $a[$sortKey] ?? $a['clicks'] ?? 0;
            $bv = $b[$sortKey] ?? $b['clicks'] ?? 0;
            if ($av == $bv) {
                return CampaignStatsExpressions::compareBreakdownRowsByGroup($a, $b) * $orderDir;
            }
            $cmp = CampaignStatsExpressions::compareSortKeys($av, $bv);

            return $cmp * $orderDir;
        });

        $total = count($rows);
        $perPage = max(1, min(200, $perPage));
        $page = max(1, $page);
        $slice = array_slice($rows, ($page - 1) * $perPage, $perPage);

        $totals = [
            'visitors' => 0,
            'clicks' => 0,
            'lp_clicks' => 0,
            'conversions' => 0,
            'optins' => 0,
            'bot_clicks' => 0,
            'bot_pct' => 0.0,
            'cost' => 0.0,
            'revenue' => 0.0,
            'profit' => 0.0,
            'conversion_rate' => 0.0,
            'ctr' => 0.0,
            'roi' => 0.0,
        ];
        foreach ($rows as $row) {
            $totals['clicks'] += (int) ($row['clicks'] ?? 0);
            $totals['visitors'] += (int) ($row['clicks'] ?? $row['visitors'] ?? 0);
            $totals['lp_clicks'] += (int) ($row['lp_clicks'] ?? $row['action_clicks'] ?? 0);
            $totals['conversions'] += (int) ($row['conversions'] ?? 0);
            $totals['optins'] += (int) ($row['optins'] ?? 0);
            $totals['bot_clicks'] += (int) ($row['bot_clicks'] ?? 0);
            $totals['cost'] += (float) ($row['cost'] ?? 0);
            $totals['revenue'] += (float) ($row['revenue'] ?? 0);
        }
        $totals['bot_pct'] = CampaignStatsBotCounts::pct($totals['visitors'], $totals['bot_clicks']);
        $totals['profit'] = $totals['revenue'] - $totals['cost'];
        $totals['cost'] = round($totals['cost'], 4);
        $totals['revenue'] = round($totals['revenue'], 4);
        $totals['profit'] = round($totals['profit'], 4);
        $totals['conversion_rate'] = $totals['clicks'] > 0
            ? round(($totals['conversions'] / $totals['clicks']) * 100, 2)
            : 0.0;
        $totals['ctr'] = $totals['clicks'] > 0
            ? round(($totals['lp_clicks'] / $totals['clicks']) * 100, 2)
            : 0.0;
        $totals['roi'] = $totals['cost'] > 0
            ? round(($totals['profit'] / $totals['cost']) * 100, 2)
            : 0.0;

        return [
            'rows' => $slice,
            'total' => $total,
            'page' => $page,
            'per_page' => $perPage,
            'totals' => $totals,
            'dimension' => $groupBy,
            'level' => 0,
            'layout' => 'nested',
            'dimensions' => [$groupBy],
            'has_children' => false,
            'multi_campaign' => true,
            'campaign_ids' => $campaignIds,
        ];
    }

    /**
     * @param list<int> $campaignIds
     * @return list<array<string, mixed>>
     */
    public function getDimensions(array $campaignIds): array
    {
        $labels = [
            'campaign' => 'Campaign',
            'date' => 'Date',
            'week' => 'Week',
            'day_of_week' => 'Day of week',
            'hour' => 'Hour',
            'offer' => 'Offer',
            'landing' => 'Landing page',
        ];
        $out = [];
        foreach (array_merge(['campaign'], array_diff(self::ALLOWED_BREAKDOWN_DIMS, ['campaign']), ['hour']) as $key) {
            $out[] = [
                'key' => $key,
                'label' => $labels[$key] ?? $key,
                'group' => 'multi',
            ];
        }

        return $out;
    }

    /**
     * @param list<int> $campaignIds
     * @return array<string, mixed>
     */
    public function getCampaignMeta(array $campaignIds, string $dateFrom, string $dateTo, string $timezone): array
    {
        $campaignIds = $this->normalizeIds($campaignIds);
        if (count($campaignIds) === 1) {
            return $this->v2->getCampaignMeta($campaignIds[0], $dateFrom, $dateTo, $timezone);
        }

        // Union offer / landing / traffic source from summary across scope (no token filters).
        $utcRange = Formatter::convertDateRangeToUTC($dateFrom, $dateTo, $timezone);
        $from = substr($utcRange['from'], 0, 10);
        $to = substr($utcRange['to'], 0, 10);
        $offers = $this->preAggregateReader->queryMetaDistinct($campaignIds[0], $from, $to, 'offer');
        // queryMetaDistinct is still single-campaign — union manually
        $offerMap = [];
        $landingMap = [];
        $tsMap = [];
        foreach ($campaignIds as $cid) {
            foreach (['offer' => &$offerMap, 'landing' => &$landingMap, 'traffic_source' => &$tsMap] as $kind => &$map) {
                $found = $this->preAggregateReader->queryMetaDistinct($cid, $from, $to, $kind);
                if (!is_array($found)) {
                    continue;
                }
                foreach ($found as $row) {
                    $map[(string) ($row['id'] ?? '')] = $row;
                }
            }
            unset($map);
        }

        return [
            'campaign_id' => 0,
            'campaign_ids' => $campaignIds,
            'multi_campaign' => true,
            'auto_detect' => false,
            'traffic_source_id' => null,
            'traffic_sources' => array_values($tsMap),
            'show_traffic_source_filter' => count($tsMap) > 1,
            'offers' => array_values($offerMap),
            'landing_pages' => array_values($landingMap),
            'filter_tokens' => [],
            'flow_type' => null,
        ];
    }

    /**
     * @param list<int> $campaignIds
     */
    private function allCampaignsSummaryReliable(array $campaignIds, string $dateFrom, string $dateTo): bool
    {
        foreach ($campaignIds as $cid) {
            if (!TimezoneSummaryBlend::isSummaryReliable($this->db, [(int) $cid], $dateFrom, $dateTo)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Multi-campaign timezone blend: pre-agg full UTC days + lean edges (classifier-aware).
     *
     * @param list<int> $campaignIds
     * @param list<array{type: 'preagg'|'raw', from: string, to: string}> $segments
     * @return array{
     *   totals: array{visitors: int, lp_clicks: int, direct_clicks: int, conversions: int, optins: int, bot_clicks: int, manual_cost: float, revenue: float},
     *   source: string
     * }|null
     */
    private function querySummaryTotalsBlendedMulti(
        array $campaignIds,
        array $segments,
        CampaignStatsQueryFilters $filters
    ): ?array {
        foreach ($segments as $segment) {
            if ($segment['type'] === 'preagg'
                && !$this->allCampaignsSummaryReliable($campaignIds, $segment['from'], $segment['to'])
            ) {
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
                    $campaignIds,
                    $segment['from'],
                    $segment['to'],
                    $filters
                );
                if ($part === null) {
                    return null;
                }
            } else {
                $part = $this->queryLeanSummaryTotalsMulti(
                    $campaignIds,
                    $segment['from'],
                    $segment['to'],
                    $filters
                );
                if ($part === null) {
                    return null;
                }
            }
            $totals['visitors'] += (int) ($part['visitors'] ?? 0);
            $totals['lp_clicks'] += (int) ($part['lp_clicks'] ?? 0);
            $totals['direct_clicks'] += (int) ($part['direct_clicks'] ?? 0);
            $totals['conversions'] += (int) ($part['conversions'] ?? 0);
            $totals['optins'] += (int) ($part['optins'] ?? 0);
            $totals['bot_clicks'] += (int) ($part['bot_clicks'] ?? 0);
            $totals['manual_cost'] += (float) ($part['manual_cost'] ?? 0);
            $totals['revenue'] += (float) ($part['revenue'] ?? 0);
        }

        return [
            'totals' => $totals,
            'source' => TimezoneSummaryBlend::resolveSource($segments),
        ];
    }

    /**
     * Cover-index Campaign L0 when daily summary is incomplete for any selected campaign.
     *
     * @param list<int> $campaignIds
     * @return list<array<string, mixed>>
     */
    private function queryLeanCampaignBreakdown(
        array $campaignIds,
        string $utcFrom,
        string $utcTo,
        CampaignStatsQueryFilters $filters
    ): array {
        $placeholders = implode(',', array_fill(0, count($campaignIds), '?'));
        $force = count($campaignIds) === 1
            ? ClicksIndexHints::singleCampaignRangeForce($this->db)
            : ClicksIndexHints::multiCampaignCoverForce($this->db);
        $hasExclusionFlag = StatsExclusionFlag::columnExists($this->db, 'clicks');
        [$filterSql, $filterTypes, $filterParams] = $filters->clickFilterSql($this->db, 'cl', []);
        $included = $hasExclusionFlag ? ' AND cl.exclude_from_stats = 0' : '';

        $sql = "
            SELECT cl.campaign_id AS group_key,
                   c.name AS group_label,
                   COUNT(*) AS clicks,
                   SUM(CASE WHEN cl.lp_click = 1 AND cl.landing_page_id IS NOT NULL THEN 1 ELSE 0 END) AS lp_clicks,
                   SUM(CASE WHEN cl.lp_click = 1 AND cl.landing_page_id IS NULL THEN 1 ELSE 0 END) AS direct_clicks,
                   COALESCE(SUM(cl.cost), 0) AS cost
            FROM clicks cl{$force}
            LEFT JOIN campaigns c ON c.id = cl.campaign_id
            WHERE cl.campaign_id IN ({$placeholders}) AND cl.ts >= ? AND cl.ts <= ?{$included}{$filterSql}
            GROUP BY cl.campaign_id, c.name
        ";
        $types = str_repeat('i', count($campaignIds)) . 'ss' . $filterTypes;
        $params = array_merge($campaignIds, [$utcFrom, $utcTo], $filterParams);
        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            return [];
        }
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $result = $stmt->get_result();
        $rows = [];
        $byId = [];
        while ($row = $result->fetch_assoc()) {
            $cid = (int) ($row['group_key'] ?? 0);
            $lp = (int) ($row['lp_clicks'] ?? 0);
            $direct = (int) ($row['direct_clicks'] ?? 0);
            $byId[$cid] = [
                'group_key' => (string) $cid,
                'group_label' => (string) ($row['group_label'] ?? ('#' . $cid)),
                'clicks' => (int) ($row['clicks'] ?? 0),
                'lp_clicks' => $lp,
                'direct_clicks' => $direct,
                'conversions' => 0,
                'cost' => (float) ($row['cost'] ?? 0),
                'revenue' => 0.0,
            ];
        }
        $stmt->close();

        [$convSelect, $convWhere] = $this->conversionSelect(true);
        $convSql = "
            SELECT cl.campaign_id AS group_key,
                   {$convSelect}
            FROM {$this->conversionsFrom($utcFrom, $utcTo, $force)}
            WHERE cl.campaign_id IN ({$placeholders}) AND cl.ts >= ? AND cl.ts <= ?{$included}{$filterSql}
              AND cv.ts >= ? AND cv.ts <= ?
              AND {$convWhere}
            GROUP BY cl.campaign_id
        ";
        $cvTo = gmdate('Y-m-d H:i:s', strtotime($utcTo . ' UTC') + 14 * 86400);
        $convTypes = $types . 'ss';
        $convParams = array_merge($params, [$utcFrom, $cvTo]);
        $convStmt = $this->db->prepare($convSql);
        if ($convStmt !== false) {
            $convStmt->bind_param($convTypes, ...$convParams);
            $convStmt->execute();
            $convRes = $convStmt->get_result();
            while ($row = $convRes->fetch_assoc()) {
                $cid = (int) ($row['group_key'] ?? 0);
                if (!isset($byId[$cid])) {
                    continue;
                }
                $byId[$cid]['conversions'] = (int) ($row['conversions'] ?? 0);
                $byId[$cid]['optins'] = (int) ($row['optins'] ?? 0);
                $byId[$cid]['revenue'] = (float) ($row['revenue'] ?? 0);
            }
            $convStmt->close();
        }

        $out = [];
        foreach ($byId as $cid => $raw) {
            $formatted = CampaignStatsExpressions::formatMetricsRow(
                (string) $cid,
                (string) ($raw['group_label'] ?? ('#' . $cid)),
                $raw
            );
            $formatted['group_key'] = (string) $cid;
            $formatted['name'] = (string) ($raw['group_label'] ?? ('#' . $cid));
            $formatted['direct_clicks'] = (int) ($raw['direct_clicks'] ?? 0);
            $formatted['action_clicks'] = (int) ($raw['lp_clicks'] ?? 0) + (int) ($raw['direct_clicks'] ?? 0);
            $out[] = $formatted;
        }

        return $out;
    }

    /**
     * @param list<int> $ids
     * @return list<int>
     */
    private function normalizeIds(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
        sort($ids);
        if ($ids === []) {
            throw new \InvalidArgumentException('At least one campaign is required.');
        }
        if (count($ids) > CampaignStatsMultiScope::MAX_CAMPAIGNS) {
            throw new \InvalidArgumentException(
                'Too many campaigns selected (max ' . CampaignStatsMultiScope::MAX_CAMPAIGNS . ').'
            );
        }

        return $ids;
    }

    private function assertMultiFilters(?CampaignStatsQueryFilters $filters): void
    {
        $filters ??= new CampaignStatsQueryFilters();
        if ($filters->hasTokenFilter()) {
            throw new \InvalidArgumentException('Token filters are not available for multi-campaign reports.');
        }
        if ($filters->requiresScopedCost()) {
            throw new \InvalidArgumentException('Scoped cost filters are not available for multi-campaign reports.');
        }
    }

    /**
     * @param list<int> $campaignIds
     * @param array<string, mixed> $totals
     * @return array<string, mixed>
     */
    private function formatSummaryPayload(
        array $campaignIds,
        string $dateFrom,
        string $dateTo,
        string $timezone,
        array $totals,
        float $totalCost,
        string $source
    ): array {
        $visitorsCount = (int) ($totals['visitors'] ?? 0);
        $lpClicksCount = (int) ($totals['lp_clicks'] ?? 0);
        $directClicksCount = (int) ($totals['direct_clicks'] ?? 0);
        $conversionsCount = (int) ($totals['conversions'] ?? 0);
        $optinsCount = (int) ($totals['optins'] ?? 0);
        $botClicksCount = (int) ($totals['bot_clicks'] ?? 0);
        $revenue = (float) ($totals['revenue'] ?? 0);
        $profit = $revenue - $totalCost;
        $roi = $totalCost > 0 ? (($revenue - $totalCost) / $totalCost) * 100 : 0.0;
        $cr = $visitorsCount > 0 ? ($conversionsCount / $visitorsCount) * 100 : 0.0;
        $ctr = $visitorsCount > 0 ? ($lpClicksCount / $visitorsCount) * 100 : 0.0;
        $totalTraffic = $visitorsCount + $botClicksCount;
        $botPct = $totalTraffic > 0 ? ($botClicksCount / $totalTraffic) * 100 : 0.0;

        return [
            'campaign_id' => 0,
            'campaign_ids' => $campaignIds,
            'multi_campaign' => true,
            'date_from' => $dateFrom,
            'date_to' => $dateTo,
            'timezone' => $timezone,
            'visitors' => $visitorsCount,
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
     * @param list<int> $campaignIds
     */
    private function resolveTotalCost(
        array $campaignIds,
        string $utcFrom,
        string $utcTo,
        string $timezone,
        float $manualCost
    ): float {
        $byId = $this->batchCostByCampaignId($campaignIds, $utcFrom, $utcTo, $timezone);
        $sum = array_sum($byId);
        // batchCost already includes manual for FB API campaigns; for pure manual it's summary/manual peel.
        // If batch returned empty maps, fall back to manual.
        if ($byId === []) {
            return $manualCost;
        }

        return (float) $sum;
    }

    /**
     * Per-campaign final cost (manual + API peel), same split as CampaignListStatsService.
     *
     * @param list<int> $campaignIds
     * @return array<int, float>
     */
    private function batchCostByCampaignId(
        array $campaignIds,
        string $utcFrom,
        string $utcTo,
        string $timezone
    ): array {
        $manualById = $this->manualCostByCampaignFromSummary($campaignIds, substr($utcFrom, 0, 10), substr($utcTo, 0, 10));
        $fbIds = [];
        $gaIds = [];
        $placeholders = implode(',', array_fill(0, count($campaignIds), '?'));
        $types = str_repeat('i', count($campaignIds));
        $stmt = $this->db->prepare(
            "SELECT id, facebook_marketing_ad_account_id, google_ads_integration_id
             FROM campaigns WHERE id IN ({$placeholders})"
        );
        if ($stmt !== false) {
            $stmt->bind_param($types, ...$campaignIds);
            $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $id = (int) $row['id'];
                if (!empty($row['facebook_marketing_ad_account_id'])) {
                    $fbIds[] = $id;
                }
                if (!empty($row['google_ads_integration_id'])) {
                    $gaIds[] = $id;
                }
            }
            $stmt->close();
        }

        $fbMap = [];
        if ($fbIds !== []) {
            try {
                $fbMap = (new FacebookCostAggregator($this->db))
                    ->getAggregatedCostsByCampaignIds($fbIds, $utcFrom, $utcTo, $timezone);
            } catch (\Throwable $e) {
                error_log('CampaignStatsMultiService FB cost: ' . $e->getMessage());
            }
        }
        $gaMap = [];
        if ($gaIds !== []) {
            try {
                $gaMap = (new \SimpleKuma\GoogleAds\GoogleAdsCostAggregator($this->db))
                    ->getGoogleAdsCostsByCampaignIds($gaIds, $utcFrom, $utcTo);
            } catch (\Throwable $e) {
                error_log('CampaignStatsMultiService GA cost: ' . $e->getMessage());
            }
        }
        $honeyMap = [];
        try {
            $honeyMap = (new HoneycombCostAggregator($this->db))
                ->getCostsByCampaignIds($campaignIds, $utcFrom, $utcTo, $timezone);
        } catch (\Throwable $e) {
            error_log('CampaignStatsMultiService Honeycomb cost: ' . $e->getMessage());
        }
        $nbMap = [];
        try {
            $nbMap = (new \SimpleKuma\NewsBreak\NewsBreakCostAggregator($this->db))
                ->getCostsByCampaignIds($campaignIds, $utcFrom, $utcTo);
        } catch (\Throwable $e) {
            error_log('CampaignStatsMultiService NewsBreak cost: ' . $e->getMessage());
        }

        $out = [];
        foreach ($campaignIds as $id) {
            $manual = (float) ($manualById[$id] ?? 0);
            $cost = $manual;
            if (isset($fbMap[$id])) {
                $cost = $manual + max(0.0, (float) $fbMap[$id] - $manual);
            }
            if (isset($gaMap[$id])) {
                $cost += (float) $gaMap[$id];
            }
            if (isset($honeyMap[$id])) {
                $cost += (float) $honeyMap[$id];
            }
            if (isset($nbMap[$id])) {
                $cost += (float) $nbMap[$id];
            }
            $out[$id] = $cost;
        }

        return $out;
    }

    /**
     * @param list<int> $campaignIds
     * @return array<int, float>
     */
    private function manualCostByCampaignFromSummary(array $campaignIds, string $dateFrom, string $dateTo): array
    {
        $out = [];
        foreach ($campaignIds as $id) {
            $out[$id] = 0.0;
        }
        $placeholders = implode(',', array_fill(0, count($campaignIds), '?'));
        $types = str_repeat('i', count($campaignIds)) . 'ss';
        $params = array_merge($campaignIds, [$dateFrom, $dateTo]);
        $stmt = $this->db->prepare(
            "SELECT campaign_id, COALESCE(SUM(cost), 0) AS manual_cost
             FROM clicks_daily_summary
             WHERE campaign_id IN ({$placeholders}) AND summary_date >= ? AND summary_date <= ?
             GROUP BY campaign_id"
        );
        if ($stmt === false) {
            return $out;
        }
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $res = $stmt->get_result();
        while ($row = $res->fetch_assoc()) {
            $out[(int) $row['campaign_id']] = (float) $row['manual_cost'];
        }
        $stmt->close();

        return $out;
    }

    /**
     * @param list<int> $campaignIds
     * @return array{visitors: int, lp_clicks: int, direct_clicks: int, conversions: int, optins: int, bot_clicks: int, manual_cost: float, revenue: float}|null
     */
    private function queryLeanSummaryTotalsMulti(
        array $campaignIds,
        string $utcFrom,
        string $utcTo,
        CampaignStatsQueryFilters $filters
    ): ?array {
        $placeholders = implode(',', array_fill(0, count($campaignIds), '?'));
        $force = count($campaignIds) === 1
            ? ClicksIndexHints::singleCampaignRangeForce($this->db)
            : ClicksIndexHints::multiCampaignCoverForce($this->db);
        $hasExclusionFlag = StatsExclusionFlag::columnExists($this->db, 'clicks');
        [$filterSql, $filterTypes, $filterParams] = $filters->clickFilterSql($this->db, 'cl', []);
        // Single-campaign: CASE WHEN on campaign_ts keeps bot_clicks. Multi + cover: put
        // exclude in WHERE so the leading column can range (CASE-only → full index scan).
        $useCoverWhere = $hasExclusionFlag && str_contains($force, ClicksIndexHints::TS_STATS_COVER);
        $excludeWhere = $useCoverWhere ? ' AND cl.exclude_from_stats = 0' : '';

        if ($hasExclusionFlag && !$useCoverWhere) {
            $sql = "
                SELECT SUM(CASE WHEN cl.exclude_from_stats = 0 THEN 1 ELSE 0 END) AS visitors,
                       SUM(CASE WHEN cl.exclude_from_stats = 0 AND cl.lp_click = 1 AND cl.landing_page_id IS NOT NULL THEN 1 ELSE 0 END) AS lp_clicks,
                       SUM(CASE WHEN cl.exclude_from_stats = 0 AND cl.lp_click = 1 AND cl.landing_page_id IS NULL THEN 1 ELSE 0 END) AS direct_clicks,
                       SUM(CASE WHEN cl.exclude_from_stats = 1 THEN 1 ELSE 0 END) AS bot_clicks,
                       COALESCE(SUM(CASE WHEN cl.exclude_from_stats = 0 THEN cl.cost ELSE 0 END), 0) AS manual_cost
                FROM clicks cl{$force}
                WHERE cl.campaign_id IN ({$placeholders}) AND cl.ts >= ? AND cl.ts <= ?{$filterSql}
            ";
        } elseif ($hasExclusionFlag) {
            $sql = "
                SELECT COUNT(*) AS visitors,
                       SUM(CASE WHEN cl.lp_click = 1 AND cl.landing_page_id IS NOT NULL THEN 1 ELSE 0 END) AS lp_clicks,
                       SUM(CASE WHEN cl.lp_click = 1 AND cl.landing_page_id IS NULL THEN 1 ELSE 0 END) AS direct_clicks,
                       0 AS bot_clicks,
                       COALESCE(SUM(cl.cost), 0) AS manual_cost
                FROM clicks cl{$force}
                WHERE cl.campaign_id IN ({$placeholders}) AND cl.ts >= ? AND cl.ts <= ?{$excludeWhere}{$filterSql}
            ";
        } else {
            $sql = "
                SELECT COUNT(*) AS visitors,
                       SUM(CASE WHEN cl.lp_click = 1 AND cl.landing_page_id IS NOT NULL THEN 1 ELSE 0 END) AS lp_clicks,
                       SUM(CASE WHEN cl.lp_click = 1 AND cl.landing_page_id IS NULL THEN 1 ELSE 0 END) AS direct_clicks,
                       0 AS bot_clicks,
                       COALESCE(SUM(cl.cost), 0) AS manual_cost
                FROM clicks cl{$force}
                WHERE cl.campaign_id IN ({$placeholders}) AND cl.ts >= ? AND cl.ts <= ?{$filterSql}
            ";
        }

        $types = str_repeat('i', count($campaignIds)) . 'ss' . $filterTypes;
        $params = array_merge($campaignIds, [$utcFrom, $utcTo], $filterParams);
        $stmt = $this->db->prepare($sql);
        if ($stmt === false) {
            return null;
        }
        $stmt->bind_param($types, ...$params);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc() ?: [];
        $stmt->close();

        $includedSql = $hasExclusionFlag ? ' AND cl.exclude_from_stats = 0' : '';
        // Match Dashboard / summary: opt-ins are not Conversions or Revenue.
        $convCount = ConversionStatsClassifier::conversionCountCaseSql('cv.event_key', $this->db);
        $optCount = ConversionStatsClassifier::optinCountCaseSql('cv.event_key');
        $revCase = ConversionStatsClassifier::conversionRevenueCaseSql(
            'cv.event_key',
            $this->conversionAmountSql('cv'),
            $this->db
        );
        $convSql = "
            SELECT COALESCE(SUM({$convCount}), 0) AS conversions,
                   COALESCE(SUM({$optCount}), 0) AS optins,
                   COALESCE(SUM({$revCase}), 0) AS revenue
            FROM {$this->conversionsFrom($utcFrom, $utcTo, $force)}
            WHERE cl.campaign_id IN ({$placeholders}) AND cl.ts >= ? AND cl.ts <= ?{$includedSql}{$filterSql}
              AND cv.ts >= ? AND cv.ts <= ?
        ";
        $conversions = 0;
        $optins = 0;
        $revenue = 0.0;
        $cvTo = gmdate('Y-m-d H:i:s', strtotime($utcTo . ' UTC') + 14 * 86400);
        $convTypes = $types . 'ss';
        $convParams = array_merge($params, [$utcFrom, $cvTo]);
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
     * @param list<int> $campaignIds
     * @return array{labels: list<string>, datasets: array<string, list<float|int>>, granularity: string}
     */
    private function chartDailyMulti(
        array $campaignIds,
        string $dateFrom,
        string $dateTo,
        string $utcFrom,
        string $utcTo,
        string $timezone,
        CampaignStatsQueryFilters $filters
    ): array {
        if ($this->preAggregateReader->canUseSummary($filters)
            && Formatter::canUseUtcSummaryDateRange($dateFrom, $dateTo, $utcFrom, $utcTo)
        ) {
            $summaryDateFrom = substr($utcFrom, 0, 10);
            $summaryDateTo = substr($utcTo, 0, 10);
            if ($this->allCampaignsSummaryReliable($campaignIds, $summaryDateFrom, $summaryDateTo)) {
                $rows = $this->preAggregateReader->queryChartDailyRows(
                    $campaignIds,
                    $summaryDateFrom,
                    $summaryDateTo,
                    $filters
                );
                if ($rows !== null) {
                    $labels = [];
                    $datasets = [
                        'visitors' => [],
                        'clicks' => [],
                        'conversions' => [],
                        'revenue' => [],
                        'cost' => [],
                    ];
                    foreach ($rows as $row) {
                        $labels[] = (string) ($row['day'] ?? '');
                        $datasets['visitors'][] = (int) ($row['visitors'] ?? 0);
                        $datasets['clicks'][] = (int) ($row['lp_clicks'] ?? 0) + (int) ($row['direct_clicks'] ?? 0);
                        $datasets['conversions'][] = (int) ($row['conversions'] ?? 0);
                        $datasets['revenue'][] = (float) ($row['revenue'] ?? 0);
                        $datasets['cost'][] = (float) ($row['manual_cost'] ?? 0);
                    }
                    $filled = CampaignStatsExpressions::fillChartDailySeries($dateFrom, $dateTo, $labels, $datasets);

                    // Distribute combined API extra across days by visitor share.
                    $manualSum = array_sum($filled['datasets']['cost']);
                    $visitorSum = array_sum($filled['datasets']['visitors']);
                    $combined = array_sum($this->batchCostByCampaignId($campaignIds, $utcFrom, $utcTo, $timezone));
                    $apiExtra = max(0.0, $combined - $manualSum);
                    if ($apiExtra > 0 && $visitorSum > 0) {
                        foreach ($filled['datasets']['cost'] as $i => $c) {
                            $share = ((int) $filled['datasets']['visitors'][$i]) / $visitorSum;
                            $filled['datasets']['cost'][$i] = round((float) $c + $apiExtra * $share, 4);
                        }
                    }

                    return [
                        'labels' => $filled['labels'],
                        'datasets' => $filled['datasets'],
                        'granularity' => 'day',
                    ];
                }
            }
        }

        // Non-UTC / unreliable summary: lean daily buckets (same shape as chartHourlyMulti).
        // Never return an all-zero series when clicks exist — that blanked Combine charts.
        if (!$filters->requiresScopedCost() && !$filters->hasTokenFilter()) {
            return $this->chartDailyLeanMulti(
                $campaignIds,
                $dateFrom,
                $dateTo,
                $utcFrom,
                $utcTo,
                $timezone
            );
        }

        $filled = CampaignStatsExpressions::fillChartDailySeries($dateFrom, $dateTo, [], [
            'visitors' => [],
            'clicks' => [],
            'conversions' => [],
            'revenue' => [],
            'cost' => [],
        ]);

        return [
            'labels' => $filled['labels'],
            'datasets' => $filled['datasets'],
            'granularity' => 'day',
        ];
    }

    /**
     * Multi-campaign daily chart without pre-agg: COUNT(*) + classifier conversions.
     * One campaign → idx_campaign_ts; many → cover with exclude_from_stats = 0.
     *
     * @param list<int> $campaignIds
     * @return array{labels: list<string>, datasets: array<string, list<float|int>>, granularity: string}
     */
    private function chartDailyLeanMulti(
        array $campaignIds,
        string $dateFrom,
        string $dateTo,
        string $utcFrom,
        string $utcTo,
        string $timezone
    ): array {
        $includedSql = StatsExclusionFlag::columnExists($this->db, 'clicks')
            ? ' AND cl.exclude_from_stats = 0'
            : '';
        $timezoneOffset = CampaignStatsExpressions::mysqlTimezoneOffset($timezone, $dateFrom);
        $useUtcDay = ($timezoneOffset === '+00:00' || strtoupper($timezone) === 'UTC'
            || Formatter::canUseUtcSummaryDateRange($dateFrom, $dateTo, $utcFrom, $utcTo));

        $dayKeys = [];
        $userTz = null;
        try {
            $userTz = new \DateTimeZone($timezone);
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

        $placeholders = implode(',', array_fill(0, count($campaignIds), '?'));
        $force = count($campaignIds) === 1
            ? ClicksIndexHints::singleCampaignRangeForce($this->db)
            : ClicksIndexHints::multiCampaignCoverForce($this->db);

        $sql = "
            SELECT {$dayExpr} AS day,
                   COUNT(*) AS visitors,
                   SUM(CASE WHEN cl.lp_click = 1 THEN 1 ELSE 0 END) AS clicks,
                   COALESCE(SUM(cl.cost), 0) AS manual_cost
            FROM clicks cl{$force}
            WHERE cl.campaign_id IN ({$placeholders}) AND cl.ts >= ? AND cl.ts <= ?
            {$includedSql}
            GROUP BY day
            ORDER BY day ASC
        ";
        $types = $caseBindTypes . str_repeat('i', count($campaignIds)) . 'ss';
        $params = array_merge($caseBindParams, $campaignIds, [$utcFrom, $utcTo]);
        $labels = [];
        $datasets = [
            'visitors' => [],
            'clicks' => [],
            'conversions' => [],
            'revenue' => [],
            'cost' => [],
        ];
        $stmt = $this->db->prepare($sql);
        if ($stmt !== false) {
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $result = $stmt->get_result();
            while ($row = $result->fetch_assoc()) {
                $labels[] = (string) ($row['day'] ?? '');
                $datasets['visitors'][] = (int) ($row['visitors'] ?? 0);
                $datasets['clicks'][] = (int) ($row['clicks'] ?? 0);
                $datasets['conversions'][] = 0;
                $datasets['revenue'][] = 0.0;
                $datasets['cost'][] = (float) ($row['manual_cost'] ?? 0);
            }
            $stmt->close();
        }

        $convWhere = ConversionStatsClassifier::conversionWhereSql('cv.event_key', $this->db);
        $convSql = "
            SELECT {$dayExpr} AS day,
                   COUNT(*) AS conversions,
                   COALESCE(SUM({$this->conversionAmountSql('cv')}), 0) AS revenue
            FROM {$this->conversionsFrom($utcFrom, $utcTo, $force)}
            WHERE cl.campaign_id IN ({$placeholders}) AND cl.ts >= ? AND cl.ts <= ?
            {$includedSql}
              AND cv.ts >= ? AND cv.ts <= ?
              AND {$convWhere}
            GROUP BY day
        ";
        $convByDay = [];
        $cvTo = gmdate('Y-m-d H:i:s', strtotime($utcTo . ' UTC') + 14 * 86400);
        $convTypes = $types . 'ss';
        $convParams = array_merge($params, [$utcFrom, $cvTo]);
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
        foreach ($labels as $i => $day) {
            if (isset($convByDay[$day])) {
                $datasets['conversions'][$i] = $convByDay[$day]['conversions'];
                $datasets['revenue'][$i] = $convByDay[$day]['revenue'];
            }
        }

        $filled = CampaignStatsExpressions::fillChartDailySeries($dateFrom, $dateTo, $labels, $datasets);
        $manualSum = array_sum($filled['datasets']['cost']);
        $visitorSum = array_sum($filled['datasets']['visitors']);
        $combined = array_sum($this->batchCostByCampaignId($campaignIds, $utcFrom, $utcTo, $timezone));
        $apiExtra = max(0.0, $combined - $manualSum);
        if ($apiExtra > 0 && $visitorSum > 0) {
            foreach ($filled['datasets']['cost'] as $i => $c) {
                $share = ((int) $filled['datasets']['visitors'][$i]) / $visitorSum;
                $filled['datasets']['cost'][$i] = round((float) $c + $apiExtra * $share, 4);
            }
        }

        return [
            'labels' => $filled['labels'],
            'datasets' => $filled['datasets'],
            'granularity' => 'day',
        ];
    }

    /**
     * @param list<int> $campaignIds
     * @return array{labels: list<string>, datasets: array<string, list<float|int>>, granularity: string}
     */
    private function chartHourlyMulti(
        array $campaignIds,
        string $dateFrom,
        string $utcFrom,
        string $utcTo,
        string $timezone,
        CampaignStatsQueryFilters $filters,
        bool $withOptins = false
    ): array {
        $this->hourOptins = [];
        $byHour = array_fill(0, 24, ['visitors' => 0, 'clicks' => 0, 'conversions' => 0, 'revenue' => 0.0, 'cost' => 0.0]);
        if ($filters->hasActiveFilters()) {
            // Multi + advanced filters: not supported beyond TS/offer/landing on summary paths.
            // For hourly with filters, fall back to lean without filter (caller already asserts no token/scoped).
        }

        $placeholders = implode(',', array_fill(0, count($campaignIds), '?'));
        $includedSql = '';
        if (StatsExclusionFlag::columnExists($this->db, 'clicks')) {
            $includedSql = ' AND cl.exclude_from_stats = 0';
        }
        $timezoneOffset = CampaignStatsExpressions::mysqlTimezoneOffset($timezone, $dateFrom);
        $useUtcHour = ($timezoneOffset === '+00:00' || strtoupper($timezone) === 'UTC');

        // One campaign → campaign_ts; many → cover (with exclude equality above).
        $force = count($campaignIds) === 1
            ? ClicksIndexHints::singleCampaignRangeForce($this->db)
            : ClicksIndexHints::multiCampaignCoverForce($this->db);

        // Hour-of-day across the full range. TIMESTAMPDIFF from range-start midnight
        // only keeps hours 0–23 of the first local day, so Last 7 / Last 30 Combine
        // Hour undercounts every later day (Kelson-class KPI vs Breakdown mismatch).
        $safeOffset = preg_match('/^[+-]\d{2}:\d{2}$/', $timezoneOffset) === 1 ? $timezoneOffset : '+00:00';
        $hourExpr = $useUtcHour
            ? 'HOUR(cl.ts)'
            : "HOUR(CONVERT_TZ(cl.ts, '+00:00', '{$safeOffset}'))";
        $types = str_repeat('i', count($campaignIds)) . 'ss';
        $params = array_merge($campaignIds, [$utcFrom, $utcTo]);

        $sql = "
            SELECT {$hourExpr} AS hour,
                   COUNT(*) AS visitors,
                   SUM(CASE WHEN cl.lp_click = 1 THEN 1 ELSE 0 END) AS clicks,
                   COALESCE(SUM(cl.cost), 0) AS manual_cost
            FROM clicks cl{$force}
            WHERE cl.campaign_id IN ({$placeholders}) AND cl.ts >= ? AND cl.ts <= ?
            {$includedSql}
            GROUP BY hour
            ORDER BY hour ASC
        ";
        $stmt = $this->db->prepare($sql);
        if ($stmt !== false) {
            $stmt->bind_param($types, ...$params);
            $stmt->execute();
            $result = $stmt->get_result();
            while ($row = $result->fetch_assoc()) {
                $hour = (int) ($row['hour'] ?? -1);
                if ($hour < 0 || $hour > 23) {
                    continue;
                }
                $byHour[$hour]['visitors'] = (int) ($row['visitors'] ?? 0);
                $byHour[$hour]['clicks'] = (int) ($row['clicks'] ?? 0);
                $byHour[$hour]['cost'] = (float) ($row['manual_cost'] ?? 0);
            }
            $stmt->close();
        }

        $convHourExpr = $hourExpr;
        $convTypes = $types;
        $convParams = $params;
        [$convSelect, $convWhere] = $this->conversionSelect($withOptins);
        $convSql = "
            SELECT {$convHourExpr} AS hour,
                   {$convSelect}
            FROM {$this->conversionsFrom($utcFrom, $utcTo, $force)}
            WHERE cl.campaign_id IN ({$placeholders}) AND cl.ts >= ? AND cl.ts <= ?
            {$includedSql}
              AND cv.ts >= ? AND cv.ts <= ?
              AND {$convWhere}
            GROUP BY hour
        ";
        $cvTo = gmdate('Y-m-d H:i:s', strtotime($utcTo . ' UTC') + 14 * 86400);
        $convTypes .= 'ss';
        $convParams = array_merge($convParams, [$utcFrom, $cvTo]);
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
                $this->hourOptins[$hour] = (int) ($row['optins'] ?? 0);
                $byHour[$hour]['revenue'] = (float) ($row['revenue'] ?? 0);
            }
            $convStmt->close();
        }

        // API cost: distribute day's API extra across hours by visitor share (no click cost joins).
        $manualSum = 0.0;
        $visitorSum = 0;
        for ($h = 0; $h < 24; $h++) {
            $manualSum += (float) $byHour[$h]['cost'];
            $visitorSum += (int) $byHour[$h]['visitors'];
        }
        $combined = array_sum($this->batchCostByCampaignId($campaignIds, $utcFrom, $utcTo, $timezone));
        $apiExtra = max(0.0, $combined - $manualSum);
        if ($apiExtra > 0 && $visitorSum > 0) {
            for ($h = 0; $h < 24; $h++) {
                $share = ((int) $byHour[$h]['visitors']) / $visitorSum;
                $byHour[$h]['cost'] = round((float) $byHour[$h]['cost'] + $apiExtra * $share, 4);
            }
        }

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
     * @param list<int> $campaignIds
     * @return array{labels: list<string>, visitors: list<int>, clicks: list<int>, conversions: list<int>, cost: list<float>, revenue: list<float>, profit: list<float>}
     */
    private function insightFromBreakdown(
        array $campaignIds,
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
                $campaignIds,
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
        } catch (\Throwable $e) {
            return [
                'labels' => [],
                'visitors' => [],
                'clicks' => [],
                'conversions' => [],
                'cost' => [],
                'revenue' => [],
                'profit' => [],
            ];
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
            $labels[] = (string) ($row['name'] ?? $row['group_label'] ?? $row['group'] ?? '');
            $v = (int) ($row['clicks'] ?? $row['visitors'] ?? 0);
            $visitors[] = $v;
            $clicks[] = (int) ($row['lp_clicks'] ?? $row['action_clicks'] ?? 0);
            $conversions[] = (int) ($row['conversions'] ?? 0);
            $c = (float) ($row['cost'] ?? 0);
            $r = (float) ($row['revenue'] ?? 0);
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
        $extreme = (float) $profits[0];
        foreach ($profits as $i => $p) {
            $p = (float) $p;
            if ($best ? ($p > $extreme) : ($p < $extreme)) {
                $extreme = $p;
                $idx = (int) $i;
            }
        }

        return [
            'label' => (string) ($labels[$idx] ?? ''),
            'profit' => round($extreme, 2),
        ];
    }

    /**
     * @return array{0: string, 1: string} select list, WHERE fragment
     */
    private function conversionSelect(bool $withOptins): array
    {
        $amount = $this->conversionAmountSql('cv');
        $where = ConversionStatsClassifier::conversionWhereSql('cv.event_key', $this->db);
        if (!$withOptins) {
            return ["COUNT(*) AS conversions, COALESCE(SUM({$amount}), 0) AS revenue", $where];
        }
        $conv = ConversionStatsClassifier::conversionCountCaseSql('cv.event_key', $this->db);
        $opt = ConversionStatsClassifier::optinCountCaseSql('cv.event_key');
        $rev = ConversionStatsClassifier::conversionRevenueCaseSql('cv.event_key', $amount, $this->db);

        return [
            "COALESCE(SUM({$conv}), 0) AS conversions, COALESCE(SUM({$opt}), 0) AS optins, COALESCE(SUM({$rev}), 0) AS revenue",
            "({$where} OR ({$opt}) = 1)",
        ];
    }

    /**
     * Start conversion joins from the small conversions table. Forcing the
     * clicks range index here reads every click row in the window (~20s / 100k).
     */
    private function conversionsFirstFrom(): string
    {
        return 'conversions cv STRAIGHT_JOIN clicks ' . ClicksIndexHints::clickIdCoverAlias($this->db)
            . ' ON cl.click_id = cv.click_id';
    }

    /**
     * Short windows stay clicks-first so a hybrid edge with no clicks does not
     * scan conversions. Longer Combine ranges start from conversions.
     */
    private function conversionsFrom(string $utcFrom, string $utcTo, string $clicksForce): string
    {
        $start = strtotime($utcFrom . ' UTC');
        $end = strtotime($utcTo . ' UTC');
        if ($start !== false && $end !== false && ($end - $start) <= 2 * 86400) {
            return 'clicks cl' . $clicksForce . ' INNER JOIN conversions cv ON cv.click_id = cl.click_id';
        }

        return $this->conversionsFirstFrom();
    }

    private function conversionAmountSql(string $alias = 'cv'): string
    {
        return \SimpleKuma\Tracking\ConversionRevenue::amountSql($this->db, $alias);
    }
}
