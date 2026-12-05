<?php

declare(strict_types=1);

namespace SimpleKuma\Stats;

use mysqli;
use SimpleKuma\Database\SchemaProbe;

/**
 * Deep Funnel reporting from clicks_funnel_step_daily + clicks_funnel_path_daily only.
 * Never scans clicks.extra_json for unfiltered reports.
 *
 * Edges and LP downstream revenue are derived from observed path_key rows so the
 * Funnel workspace stays on the pre-agg fast path.
 */
final class FunnelStatsService
{
    public const DEFAULT_PATH_PER_PAGE = 50;
    public const MAX_PATH_PER_PAGE = 200;

    public function __construct(private mysqli $db)
    {
    }

    public function tablesReady(): bool
    {
        return SchemaProbe::tableExists($this->db, 'clicks_funnel_step_daily')
            && SchemaProbe::tableExists($this->db, 'clicks_funnel_path_daily');
    }

    /**
     * @return array<string, mixed>
     */
    public function getFunnelReport(
        int $campaignId,
        string $dateFrom,
        string $dateTo,
        ?string $nodePrefix = null,
        ?string $edgeKey = null,
        int $pathPage = 1,
        int $pathPerPage = self::DEFAULT_PATH_PER_PAGE,
        string $pathSort = 'revenue',
        string $pathOrder = 'desc',
        bool $hideZeroPaths = true,
        string $pathStatusFilter = 'all'
    ): array {
        if (!$this->tablesReady()) {
            return [
                'totals' => $this->emptyTotals(),
                'levels' => [],
                'steps' => [],
                'nodes' => [],
                'offers' => [],
                'edges' => [],
                'paths' => [],
                'paths_meta' => ['total' => 0, 'page' => 1, 'per_page' => $pathPerPage],
                'matrix' => [],
                'node_prefix' => $nodePrefix,
                'edge' => $edgeKey,
                'warnings' => ['Funnel aggregate tables missing. Run migration 096.'],
                'error' => 'Funnel aggregate tables missing. Run migration 096.',
            ];
        }

        $pathPage = max(1, $pathPage);
        $pathPerPage = max(1, min(self::MAX_PATH_PER_PAGE, $pathPerPage));
        $nodePrefix = $this->normalizeNodeToken($nodePrefix);
        $edgeKey = $this->normalizeEdgeToken($edgeKey);

        $stepsRaw = $this->querySteps($campaignId, $dateFrom, $dateTo);
        $allPaths = $this->queryAllPaths($campaignId, $dateFrom, $dateTo);
        $names = $this->resolveNames($stepsRaw);
        $slotNames = $this->buildSlotNameMap($stepsRaw, $names);

        $steps = [];
        foreach ($stepsRaw as $s) {
            $steps[] = $this->enrichStep($s, $names, $allPaths);
        }

        $levels = $this->aggregateLevels($steps);
        $funnelEntries = $this->levelEntries($levels, 1);
        $offerEntries = $this->levelEntries($levels, 0);

        // Downstream LP metrics from paths containing each node token.
        $nodeDownstream = $this->downstreamByNode($allPaths);
        foreach ($steps as &$s) {
            $token = $this->stepToken($s);
            $down = $nodeDownstream[$token] ?? null;
            if ($down !== null && (int) ($s['level'] ?? 0) !== 0) {
                $s['downstream_offer_clicks'] = $down['offer_clicks'];
                $s['downstream_conversions'] = $down['conversions'];
                $s['downstream_revenue'] = $down['revenue'];
                $entries = (int) ($s['entries'] ?? 0);
                $s['downstream_cr'] = $entries > 0
                    ? round(100.0 * $down['conversions'] / $entries, 2)
                    : null;
                $s['rpe'] = $entries > 0
                    ? round($down['revenue'] / $entries, 4)
                    : null;
            }
        }
        unset($s);

        $offers = $this->buildOffers($steps);
        $nodes = $this->buildNodes($steps);

        $pathStatusFilter = strtolower(trim($pathStatusFilter));
        if (!in_array($pathStatusFilter, ['all', 'offer_reached', 'abandoned', 'converted'], true)) {
            $pathStatusFilter = 'all';
        }
        $filteredPaths = $this->filterPaths($allPaths, $nodePrefix, $edgeKey, $hideZeroPaths, $pathStatusFilter);
        // Sankey/edges ignore path-status pills (Paths-tab only). Focus still boundary-filters edges.
        $edgeSourcePaths = ($nodePrefix !== null && $nodePrefix !== '') || ($edgeKey !== null && $edgeKey !== '')
            ? $this->filterPaths($allPaths, $nodePrefix, $edgeKey, false, 'all')
            : $allPaths;
        $edges = $this->deriveEdges($edgeSourcePaths, $slotNames);
        $sortedPaths = $this->sortPaths($filteredPaths, $pathSort, $pathOrder);
        $pathTotal = count($sortedPaths);
        $offset = ($pathPage - 1) * $pathPerPage;
        $pagePaths = array_slice($sortedPaths, $offset, $pathPerPage);
        foreach ($pagePaths as &$p) {
            $p['path_label'] = $this->prettyPath((string) $p['path_key'], $slotNames);
            $p['chips'] = $this->pathChips((string) $p['path_key'], $slotNames);
            $visitors = (int) ($p['visitors'] ?? 0);
            $convs = (int) ($p['conversions'] ?? 0);
            $rev = (float) ($p['revenue'] ?? 0);
            $p['cr'] = $visitors > 0 ? round(100.0 * $convs / $visitors, 2) : null;
            $p['rpe'] = $visitors > 0 ? round($rev / $visitors, 4) : null;
            $p['status'] = $this->pathStatus((string) $p['path_key'], $visitors, (int) ($p['offer_clicks'] ?? 0), $convs);
        }
        unset($p);

        $offerClicks = 0;
        $conversions = 0;
        $revenue = 0.0;
        $cost = 0.0;
        foreach ($offers as $o) {
            $offerClicks += (int) ($o['offer_clicks'] ?? 0);
            $conversions += (int) ($o['conversions'] ?? 0);
            $revenue += (float) ($o['revenue'] ?? 0);
        }
        foreach ($steps as $s) {
            if ((int) ($s['level'] ?? 0) === 1) {
                $cost += (float) ($s['cost'] ?? 0);
            }
        }

        $totals = [
            'entries' => $funnelEntries,
            'offer_clicks' => $offerClicks,
            'conversions' => $conversions,
            'revenue' => round($revenue, 4),
            'cost' => round($cost, 4),
            'offer_reach_rate' => $funnelEntries > 0
                ? round(100.0 * $offerEntries / $funnelEntries, 2)
                : null,
            'rpe' => $funnelEntries > 0 ? round($revenue / $funnelEntries, 4) : null,
            'cr' => $funnelEntries > 0 ? round(100.0 * $conversions / $funnelEntries, 2) : null,
            'epc' => $offerClicks > 0 ? round($revenue / $offerClicks, 4) : null,
        ];

        $matrix = $this->buildMatrix($steps);
        $warnings = [
            'Path visitors are current path occupancy from on-write aggregates (not unique people).',
            'Landing-page downstream revenue/CR are derived from observed path rows that contain the node.',
        ];

        return [
            'totals' => $totals,
            'levels' => $levels,
            'steps' => $steps,
            'nodes' => $nodes,
            'offers' => $offers,
            'edges' => $edges,
            'paths' => $pagePaths,
            'paths_meta' => [
                'total' => $pathTotal,
                'page' => $pathPage,
                'per_page' => $pathPerPage,
                'sort' => $pathSort,
                'order' => strtolower($pathOrder) === 'asc' ? 'asc' : 'desc',
                'hide_zero' => $hideZeroPaths,
                'status' => $pathStatusFilter,
            ],
            'matrix' => $matrix,
            'slot_names' => $slotNames,
            'node_prefix' => $nodePrefix,
            'edge' => $edgeKey,
            'warnings' => $warnings,
        ];
    }

    /** @return array<string, mixed> */
    private function emptyTotals(): array
    {
        return [
            'entries' => 0,
            'offer_clicks' => 0,
            'conversions' => 0,
            'revenue' => 0.0,
            'cost' => 0.0,
            'offer_reach_rate' => null,
            'rpe' => null,
            'cr' => null,
            'epc' => null,
        ];
    }

    /** @return list<array<string,mixed>> */
    private function querySteps(int $campaignId, string $dateFrom, string $dateTo): array
    {
        $sql = 'SELECT level, slot, landing_page_id, offer_id,
                       SUM(entries) AS entries,
                       SUM(continues) AS continues,
                       SUM(offer_clicks) AS offer_clicks,
                       SUM(conversions) AS conversions,
                       SUM(revenue) AS revenue,
                       SUM(cost) AS cost
                FROM clicks_funnel_step_daily
                WHERE campaign_id = ? AND summary_date >= ? AND summary_date <= ?
                GROUP BY level, slot, landing_page_id, offer_id
                ORDER BY level ASC, slot ASC, landing_page_id ASC, offer_id ASC';
        $stmt = $this->db->prepare($sql);
        if (!$stmt) {
            return [];
        }
        $stmt->bind_param('iss', $campaignId, $dateFrom, $dateTo);
        $stmt->execute();
        $res = $stmt->get_result();
        $rows = [];
        while ($row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
        $stmt->close();
        return $rows;
    }

    /** @return list<array<string,mixed>> */
    private function queryAllPaths(int $campaignId, string $dateFrom, string $dateTo): array
    {
        $sql = 'SELECT path_key,
                       SUM(visitors) AS visitors,
                       SUM(offer_clicks) AS offer_clicks,
                       SUM(conversions) AS conversions,
                       SUM(revenue) AS revenue,
                       SUM(cost) AS cost
                FROM clicks_funnel_path_daily
                WHERE campaign_id = ? AND summary_date >= ? AND summary_date <= ?
                GROUP BY path_key';
        $stmt = $this->db->prepare($sql);
        if (!$stmt) {
            return [];
        }
        $stmt->bind_param('iss', $campaignId, $dateFrom, $dateTo);
        $stmt->execute();
        $res = $stmt->get_result();
        $rows = [];
        while ($row = $res->fetch_assoc()) {
            $rows[] = $row;
        }
        $stmt->close();
        return $rows;
    }

    /**
     * @param array<string,mixed> $s
     * @param array{lp: array<int,string>, offer: array<int,string>} $names
     * @param list<array<string,mixed>> $allPaths
     * @return array<string,mixed>
     */
    private function enrichStep(array $s, array $names, array $allPaths): array
    {
        $level = (int) ($s['level'] ?? 0);
        $slot = (int) ($s['slot'] ?? 0);
        $lpId = (int) ($s['landing_page_id'] ?? 0);
        $offId = (int) ($s['offer_id'] ?? 0);
        $entries = (int) ($s['entries'] ?? 0);
        $continues = (int) ($s['continues'] ?? 0);
        $isOffer = $level === 0;

        $s['kind'] = $isOffer ? 'offer' : 'landing';
        $s['token'] = $isOffer ? ('o:' . $slot) : ($level . ':' . $slot);
        $s['landing_page_name'] = $lpId > 0 ? ($names['lp'][$lpId] ?? ('LP #' . $lpId)) : null;
        $s['offer_name'] = $offId > 0 ? ($names['offer'][$offId] ?? ('Offer #' . $offId)) : null;
        $s['name'] = $isOffer
            ? ($s['offer_name'] ?: ('Offer slot ' . $slot))
            : ($s['landing_page_name'] ?: ('L' . $level . ' slot ' . $slot));

        if ($isOffer) {
            // Terminal nodes are reached, not abandoned.
            $s['drop_off'] = null;
            $s['drop_off_pct'] = null;
            $s['terminal'] = true;
            $s['continuation_rate'] = null;
            $oc = (int) ($s['offer_clicks'] ?? 0);
            $conv = (int) ($s['conversions'] ?? 0);
            $rev = (float) ($s['revenue'] ?? 0);
            $s['cr'] = $oc > 0 ? round(100.0 * $conv / $oc, 2) : null;
            $s['epc'] = $oc > 0 ? round($rev / $oc, 4) : null;
            $s['rpe'] = $entries > 0 ? round($rev / $entries, 4) : null;
        } else {
            // offer_clicks on an LP step = CTA straight to an offer from this page
            // (e.g. L1 → Offer). That is a successful exit, not drop-off.
            $offerExits = (int) ($s['offer_clicks'] ?? 0);
            $drop = max(0, $entries - $continues - $offerExits);
            $s['offer_exits'] = $offerExits;
            $s['drop_off'] = $drop;
            $s['drop_off_pct'] = $entries > 0 ? round(100.0 * $drop / $entries, 1) : null;
            $s['terminal'] = false;
            // Next-LP continuation only (offer CTAs are separate).
            $s['continuation_rate'] = $entries > 0 ? round(100.0 * $continues / $entries, 1) : null;
            $s['progress_rate'] = $entries > 0
                ? round(100.0 * ($continues + $offerExits) / $entries, 1)
                : null;
            $s['cr'] = null;
            $s['epc'] = null;
            $s['rpe'] = null;
            $s['downstream_offer_clicks'] = 0;
            $s['downstream_conversions'] = 0;
            $s['downstream_revenue'] = 0.0;
            $s['downstream_cr'] = null;
        }

        return $s;
    }

    /**
     * @param list<array<string,mixed>> $steps
     * @return list<array<string,mixed>>
     */
    private function aggregateLevels(array $steps): array
    {
        $byLevel = [];
        foreach ($steps as $s) {
            $level = (int) ($s['level'] ?? 0);
            if (!isset($byLevel[$level])) {
                $byLevel[$level] = [
                    'level' => $level,
                    'label' => $level === 0 ? 'Offers' : ('Level ' . $level),
                    'kind' => $level === 0 ? 'offers' : 'landing',
                    'entries' => 0,
                    'continues' => 0,
                    'offer_clicks' => 0,
                    'conversions' => 0,
                    'revenue' => 0.0,
                    'cost' => 0.0,
                ];
            }
            $byLevel[$level]['entries'] += (int) ($s['entries'] ?? 0);
            $byLevel[$level]['continues'] += (int) ($s['continues'] ?? 0);
            $byLevel[$level]['offer_clicks'] += (int) ($s['offer_clicks'] ?? 0);
            $byLevel[$level]['conversions'] += (int) ($s['conversions'] ?? 0);
            $byLevel[$level]['revenue'] += (float) ($s['revenue'] ?? 0);
            $byLevel[$level]['cost'] += (float) ($s['cost'] ?? 0);
        }

        ksort($byLevel);
        $l1 = (int) ($byLevel[1]['entries'] ?? 0);
        $out = [];
        foreach ($byLevel as $row) {
            $e = (int) $row['entries'];
            $c = (int) $row['continues'];
            $isOffer = ((int) $row['level']) === 0;
            if ($isOffer) {
                $row['drop_off'] = null;
                $row['drop_off_pct'] = null;
                $row['reach_pct_of_entries'] = $l1 > 0 ? round(100.0 * $e / $l1, 1) : null;
                $row['terminal'] = true;
            } else {
                $drop = max(0, $e - $c);
                $row['drop_off'] = $drop;
                $row['drop_off_pct'] = $e > 0 ? round(100.0 * $drop / $e, 1) : null;
                $row['reach_pct_of_entries'] = $l1 > 0 ? round(100.0 * $e / $l1, 1) : null;
                $row['terminal'] = false;
                $row['continuation_rate'] = $e > 0 ? round(100.0 * $c / $e, 1) : null;
            }
            $out[] = $row;
        }
        return $out;
    }

    /**
     * @param list<array<string,mixed>> $levels
     */
    private function levelEntries(array $levels, int $level): int
    {
        foreach ($levels as $lv) {
            if ((int) ($lv['level'] ?? -1) === $level) {
                return (int) ($lv['entries'] ?? 0);
            }
        }
        return 0;
    }

    /**
     * @param list<array<string,mixed>> $steps
     * @return list<array<string,mixed>>
     */
    private function buildOffers(array $steps): array
    {
        $offers = [];
        $totalRev = 0.0;
        foreach ($steps as $s) {
            if ((int) ($s['level'] ?? 0) !== 0) {
                continue;
            }
            $rev = (float) ($s['revenue'] ?? 0);
            $totalRev += $rev;
            $offers[] = [
                'token' => (string) ($s['token'] ?? ('o:' . (int) ($s['slot'] ?? 0))),
                'slot' => (int) ($s['slot'] ?? 0),
                'offer_id' => (int) ($s['offer_id'] ?? 0),
                'name' => (string) ($s['name'] ?? 'Offer'),
                'entries' => (int) ($s['entries'] ?? 0),
                'offer_clicks' => (int) ($s['offer_clicks'] ?? 0),
                'conversions' => (int) ($s['conversions'] ?? 0),
                'revenue' => $rev,
                'cr' => $s['cr'] ?? null,
                'epc' => $s['epc'] ?? null,
                'rpe' => $s['rpe'] ?? null,
            ];
        }
        usort($offers, static function ($a, $b) {
            $c = ((float) ($b['revenue'] ?? 0)) <=> ((float) ($a['revenue'] ?? 0));
            if ($c !== 0) {
                return $c;
            }
            return ((int) ($b['conversions'] ?? 0)) <=> ((int) ($a['conversions'] ?? 0));
        });
        foreach ($offers as &$o) {
            $o['revenue_share'] = $totalRev > 0
                ? round(100.0 * ((float) $o['revenue']) / $totalRev, 2)
                : null;
        }
        unset($o);
        return $offers;
    }

    /**
     * @param list<array<string,mixed>> $steps
     * @return list<array<string,mixed>>
     */
    private function buildNodes(array $steps): array
    {
        $nodes = [];
        foreach ($steps as $s) {
            $nodes[] = [
                'id' => (string) ($s['token'] ?? ''),
                'kind' => (string) ($s['kind'] ?? 'landing'),
                'level' => (int) ($s['level'] ?? 0),
                'slot' => (int) ($s['slot'] ?? 0),
                'name' => (string) ($s['name'] ?? ''),
                'landing_page_id' => (int) ($s['landing_page_id'] ?? 0),
                'offer_id' => (int) ($s['offer_id'] ?? 0),
                'entries' => (int) ($s['entries'] ?? 0),
                'continues' => (int) ($s['continues'] ?? 0),
                'drop_off' => $s['drop_off'] ?? null,
                'drop_off_pct' => $s['drop_off_pct'] ?? null,
                'offer_clicks' => (int) ($s['offer_clicks'] ?? 0),
                'conversions' => (int) ($s['conversions'] ?? 0),
                'revenue' => (float) ($s['revenue'] ?? 0),
                'downstream_offer_clicks' => (int) ($s['downstream_offer_clicks'] ?? 0),
                'downstream_conversions' => (int) ($s['downstream_conversions'] ?? 0),
                'downstream_revenue' => (float) ($s['downstream_revenue'] ?? 0),
                'downstream_cr' => $s['downstream_cr'] ?? null,
                'rpe' => $s['rpe'] ?? null,
                'terminal' => !empty($s['terminal']),
            ];
        }
        return $nodes;
    }

    /**
     * @param list<array<string,mixed>> $steps
     * @return array<int, array<int, array<string,mixed>|null>>
     */
    private function buildMatrix(array $steps): array
    {
        $matrix = [];
        for ($level = 1; $level <= 5; $level++) {
            $matrix[$level] = [];
            for ($slot = 1; $slot <= 5; $slot++) {
                $matrix[$level][$slot] = null;
            }
        }
        foreach ($steps as $s) {
            $level = (int) ($s['level'] ?? 0);
            $slot = (int) ($s['slot'] ?? 0);
            if ($level < 1 || $level > 5 || $slot < 1 || $slot > 5) {
                continue;
            }
            $matrix[$level][$slot] = [
                'token' => (string) ($s['token'] ?? ''),
                'name' => (string) ($s['name'] ?? ''),
                'entries' => (int) ($s['entries'] ?? 0),
                'continues' => (int) ($s['continues'] ?? 0),
                'drop_off' => $s['drop_off'] ?? null,
                'drop_off_pct' => $s['drop_off_pct'] ?? null,
                'continuation_rate' => $s['continuation_rate'] ?? null,
                'downstream_conversions' => (int) ($s['downstream_conversions'] ?? 0),
                'downstream_revenue' => (float) ($s['downstream_revenue'] ?? 0),
                'downstream_cr' => $s['downstream_cr'] ?? null,
                'rpe' => $s['rpe'] ?? null,
            ];
        }
        return $matrix;
    }

    /**
     * @param list<array<string,mixed>> $paths
     * @return array<string, array{offer_clicks:int,conversions:int,revenue:float,visitors:int}>
     */
    private function downstreamByNode(array $paths): array
    {
        $out = [];
        foreach ($paths as $p) {
            $key = (string) ($p['path_key'] ?? '');
            if ($key === '') {
                continue;
            }
            $parts = explode('>', $key);
            $oc = (int) ($p['offer_clicks'] ?? 0);
            $conv = (int) ($p['conversions'] ?? 0);
            $rev = (float) ($p['revenue'] ?? 0);
            $vis = (int) ($p['visitors'] ?? 0);
            foreach ($parts as $token) {
                $token = trim($token);
                if ($token === '' || str_starts_with($token, 'o:')) {
                    continue;
                }
                if (!isset($out[$token])) {
                    $out[$token] = [
                        'offer_clicks' => 0,
                        'conversions' => 0,
                        'revenue' => 0.0,
                        'visitors' => 0,
                    ];
                }
                $out[$token]['offer_clicks'] += $oc;
                $out[$token]['conversions'] += $conv;
                $out[$token]['revenue'] += $rev;
                $out[$token]['visitors'] += $vis;
            }
        }
        return $out;
    }

    /**
     * @param list<array<string,mixed>> $paths
     * @param array<string,string> $slotNames
     * @return list<array<string,mixed>>
     */
    private function deriveEdges(array $paths, array $slotNames): array
    {
        $edges = [];
        foreach ($paths as $p) {
            $key = (string) ($p['path_key'] ?? '');
            if ($key === '' || !str_contains($key, '>')) {
                continue;
            }
            $parts = explode('>', $key);
            $n = count($parts);
            $vis = (int) ($p['visitors'] ?? 0);
            $oc = (int) ($p['offer_clicks'] ?? 0);
            $conv = (int) ($p['conversions'] ?? 0);
            $rev = (float) ($p['revenue'] ?? 0);
            for ($i = 0; $i < $n - 1; $i++) {
                $from = trim($parts[$i]);
                $to = trim($parts[$i + 1]);
                if ($from === '' || $to === '') {
                    continue;
                }
                $ek = $from . '>' . $to;
                if (!isset($edges[$ek])) {
                    $edges[$ek] = [
                        'id' => $ek,
                        'source' => $from,
                        'target' => $to,
                        'source_label' => $slotNames[$from] ?? $this->tokenLabel($from),
                        'target_label' => $slotNames[$to] ?? $this->tokenLabel($to),
                        'transitions' => 0,
                        'offer_clicks' => 0,
                        'conversions' => 0,
                        'revenue' => 0.0,
                    ];
                }
                $edges[$ek]['transitions'] += $vis;
                $edges[$ek]['offer_clicks'] += $oc;
                $edges[$ek]['conversions'] += $conv;
                $edges[$ek]['revenue'] += $rev;
            }
        }
        $list = array_values($edges);
        usort($list, static function ($a, $b) {
            return ((int) ($b['transitions'] ?? 0)) <=> ((int) ($a['transitions'] ?? 0));
        });
        return $list;
    }

    /**
     * @param list<array<string,mixed>> $paths
     * @return list<array<string,mixed>>
     */
    private function filterPaths(
        array $paths,
        ?string $nodePrefix,
        ?string $edgeKey,
        bool $hideZero,
        string $statusFilter = 'all'
    ): array {
        $out = [];
        foreach ($paths as $p) {
            $key = (string) ($p['path_key'] ?? '');
            $vis = (int) ($p['visitors'] ?? 0);
            $oc = (int) ($p['offer_clicks'] ?? 0);
            $conv = (int) ($p['conversions'] ?? 0);
            $rev = (float) ($p['revenue'] ?? 0);
            if ($hideZero && $vis <= 0 && $oc <= 0 && $conv <= 0 && $rev <= 0.0) {
                continue;
            }
            if ($nodePrefix !== null && $nodePrefix !== '' && !$this->pathContainsNode($key, $nodePrefix)) {
                continue;
            }
            if ($edgeKey !== null && $edgeKey !== '' && !$this->pathContainsEdge($key, $edgeKey)) {
                continue;
            }
            if ($statusFilter !== 'all') {
                $st = $this->pathStatus($key, $vis, $oc, $conv);
                if ($statusFilter === 'offer_reached') {
                    // Offer reached includes converted rows (they also reached an offer).
                    if ($st !== 'offer_reached' && $st !== 'converted') {
                        continue;
                    }
                } elseif ($st !== $statusFilter) {
                    continue;
                }
            }
            $out[] = $p;
        }
        return $out;
    }

    /**
     * @param list<array<string,mixed>> $paths
     * @return list<array<string,mixed>>
     */
    private function sortPaths(array $paths, string $sort, string $order): array
    {
        $sort = strtolower(trim($sort));
        $allowed = ['revenue', 'conversions', 'visitors', 'offer_clicks', 'cr', 'path_key'];
        if (!in_array($sort, $allowed, true)) {
            $sort = 'revenue';
        }
        $dir = strtolower($order) === 'asc' ? 1 : -1;
        usort($paths, static function ($a, $b) use ($sort, $dir) {
            $av = match ($sort) {
                'conversions' => (int) ($a['conversions'] ?? 0),
                'visitors' => (int) ($a['visitors'] ?? 0),
                'offer_clicks' => (int) ($a['offer_clicks'] ?? 0),
                'cr' => ((int) ($a['visitors'] ?? 0)) > 0
                    ? ((int) ($a['conversions'] ?? 0)) / max(1, (int) ($a['visitors'] ?? 0))
                    : 0.0,
                'path_key' => (string) ($a['path_key'] ?? ''),
                default => (float) ($a['revenue'] ?? 0),
            };
            $bv = match ($sort) {
                'conversions' => (int) ($b['conversions'] ?? 0),
                'visitors' => (int) ($b['visitors'] ?? 0),
                'offer_clicks' => (int) ($b['offer_clicks'] ?? 0),
                'cr' => ((int) ($b['visitors'] ?? 0)) > 0
                    ? ((int) ($b['conversions'] ?? 0)) / max(1, (int) ($b['visitors'] ?? 0))
                    : 0.0,
                'path_key' => (string) ($b['path_key'] ?? ''),
                default => (float) ($b['revenue'] ?? 0),
            };
            if ($av == $bv) {
                // Deterministic tie-breakers: conversions, visitors, path_key.
                $c = ((int) ($b['conversions'] ?? 0)) <=> ((int) ($a['conversions'] ?? 0));
                if ($c !== 0) {
                    return $c;
                }
                $c = ((int) ($b['visitors'] ?? 0)) <=> ((int) ($a['visitors'] ?? 0));
                if ($c !== 0) {
                    return $c;
                }
                return strcmp((string) ($a['path_key'] ?? ''), (string) ($b['path_key'] ?? ''));
            }
            $cmp = $av <=> $bv;
            return $dir * $cmp;
        });
        return $paths;
    }

    /**
     * @param list<array<string,mixed>> $steps
     * @param array{lp: array<int,string>, offer: array<int,string>} $names
     * @return array<string,string>
     */
    private function buildSlotNameMap(array $steps, array $names): array
    {
        $map = [];
        foreach ($steps as $s) {
            $level = (int) ($s['level'] ?? 0);
            $slot = (int) ($s['slot'] ?? 0);
            $token = $level === 0 ? ('o:' . $slot) : ($level . ':' . $slot);
            if (isset($map[$token])) {
                continue;
            }
            if ($level === 0) {
                $offId = (int) ($s['offer_id'] ?? 0);
                $map[$token] = $offId > 0
                    ? ($names['offer'][$offId] ?? ('Offer slot ' . $slot))
                    : ('Offer slot ' . $slot);
            } else {
                $lpId = (int) ($s['landing_page_id'] ?? 0);
                $map[$token] = $lpId > 0
                    ? ($names['lp'][$lpId] ?? ('L' . $level . ' slot ' . $slot))
                    : ('L' . $level . ' slot ' . $slot);
            }
        }
        return $map;
    }

    /**
     * @param list<array<string,mixed>> $steps
     * @return array{lp: array<int,string>, offer: array<int,string>}
     */
    private function resolveNames(array $steps): array
    {
        $lpIds = [];
        $offerIds = [];
        foreach ($steps as $s) {
            $lp = (int) ($s['landing_page_id'] ?? 0);
            $off = (int) ($s['offer_id'] ?? 0);
            if ($lp > 0) {
                $lpIds[$lp] = true;
            }
            if ($off > 0) {
                $offerIds[$off] = true;
            }
        }
        $lpNames = [];
        if ($lpIds !== []) {
            $ids = implode(',', array_map('intval', array_keys($lpIds)));
            $res = $this->db->query("SELECT id, name FROM landing_pages WHERE id IN ($ids)");
            if ($res) {
                while ($row = $res->fetch_assoc()) {
                    $lpNames[(int) $row['id']] = (string) $row['name'];
                }
            }
        }
        $offerNames = [];
        if ($offerIds !== []) {
            $ids = implode(',', array_map('intval', array_keys($offerIds)));
            $res = $this->db->query("SELECT id, name FROM offers WHERE id IN ($ids)");
            if ($res) {
                while ($row = $res->fetch_assoc()) {
                    $offerNames[(int) $row['id']] = (string) $row['name'];
                }
            }
        }
        return ['lp' => $lpNames, 'offer' => $offerNames];
    }

    /** @param array<string,mixed> $s */
    private function stepToken(array $s): string
    {
        $level = (int) ($s['level'] ?? 0);
        $slot = (int) ($s['slot'] ?? 0);
        return $level === 0 ? ('o:' . $slot) : ($level . ':' . $slot);
    }

    /**
     * @param array<string,string> $slotNames
     */
    private function prettyPath(string $pathKey, array $slotNames = []): string
    {
        $parts = explode('>', $pathKey);
        $labels = [];
        foreach ($parts as $p) {
            $p = trim($p);
            if ($p === '') {
                continue;
            }
            $labels[] = $slotNames[$p] ?? $this->tokenLabel($p);
        }
        return implode(' → ', $labels);
    }

    /**
     * @param array<string,string> $slotNames
     * @return list<array{token:string,label:string,compact:string,kind:string,level:int|null,slot:int|null}>
     */
    private function pathChips(string $pathKey, array $slotNames): array
    {
        $chips = [];
        foreach (explode('>', $pathKey) as $p) {
            $p = trim($p);
            if ($p === '') {
                continue;
            }
            $isOffer = str_starts_with($p, 'o:');
            $level = null;
            $slot = null;
            if ($isOffer) {
                $slot = (int) substr($p, 2);
            } else {
                $bits = explode(':', $p);
                $level = isset($bits[0]) && $bits[0] !== '' ? (int) $bits[0] : null;
                $slot = isset($bits[1]) && $bits[1] !== '' ? (int) $bits[1] : null;
            }
            $chips[] = [
                'token' => $p,
                'label' => $slotNames[$p] ?? $this->tokenLabel($p),
                'compact' => $slot !== null && $slot > 0 ? (string) $slot : '?',
                'kind' => $isOffer ? 'offer' : 'landing',
                'level' => $level,
                'slot' => $slot,
            ];
        }
        return $chips;
    }

    private function tokenLabel(string $token): string
    {
        if (str_starts_with($token, 'o:')) {
            return 'Offer slot ' . substr($token, 2);
        }
        $bits = explode(':', $token);
        return 'L' . ($bits[0] ?? '?') . ' slot ' . ($bits[1] ?? '?');
    }

    /**
     * Path occupancy status for filters.
     * "converted" means the path row has conversions — UI must not imply every visitor converted.
     */
    private function pathStatus(string $pathKey, int $visitors, int $offerClicks, int $conversions): string
    {
        $reachedOffer = str_contains($pathKey, '>o:') || str_starts_with($pathKey, 'o:') || $offerClicks > 0;
        if ($conversions > 0) {
            return 'converted';
        }
        if ($reachedOffer) {
            return 'offer_reached';
        }
        if ($visitors > 0) {
            return 'abandoned';
        }
        return 'unknown';
    }

    private function pathContainsNode(string $pathKey, string $node): bool
    {
        $node = $this->normalizeNodeToken($node) ?? '';
        if ($node === '') {
            return true;
        }
        foreach (explode('>', $pathKey) as $part) {
            if (trim($part) === $node) {
                return true;
            }
            // Level-only focus: "1" or "1:" matches any L1 slot token "1:n".
            if (str_ends_with($node, ':') && str_starts_with(trim($part) . ':', $node)) {
                // e.g. node "1:" vs part "1:3"
                $p = trim($part);
                if (preg_match('/^' . preg_quote(rtrim($node, ':'), '/') . ':\d+$/', $p) === 1) {
                    return true;
                }
            }
            if ($node === 'o:' && str_starts_with(trim($part), 'o:')) {
                return true;
            }
        }
        return false;
    }

    private function pathContainsEdge(string $pathKey, string $edgeKey): bool
    {
        $edgeKey = $this->normalizeEdgeToken($edgeKey) ?? '';
        if ($edgeKey === '') {
            return true;
        }
        $needle = '>' . $edgeKey . '>';
        $hay = '>' . $pathKey . '>';
        return str_contains($hay, $needle);
    }

    private function normalizeNodeToken(?string $node): ?string
    {
        if ($node === null) {
            return null;
        }
        $node = strtolower(trim($node));
        if ($node === '') {
            return null;
        }
        // Allow "1", "1:", "1:3", "o", "o:", "o:2"
        if ($node === 'o' || $node === 'offers') {
            return 'o:';
        }
        if (preg_match('/^o:?(\d+)?$/', $node, $m) === 1) {
            return isset($m[1]) && $m[1] !== '' ? ('o:' . $m[1]) : 'o:';
        }
        if (preg_match('/^([1-5]):?(\d+)?$/', $node, $m) === 1) {
            if (isset($m[2]) && $m[2] !== '') {
                return $m[1] . ':' . $m[2];
            }
            return $m[1] . ':';
        }
        if (preg_match('/^[1-5]:\d+$/', $node) === 1 || preg_match('/^o:\d+$/', $node) === 1) {
            return $node;
        }
        return $node;
    }

    private function normalizeEdgeToken(?string $edge): ?string
    {
        if ($edge === null) {
            return null;
        }
        $edge = strtolower(trim($edge));
        if ($edge === '') {
            return null;
        }
        if (preg_match('/^([1-5]:\d+|o:\d+)>([1-5]:\d+|o:\d+)$/', $edge) !== 1) {
            return null;
        }
        return $edge;
    }
}
