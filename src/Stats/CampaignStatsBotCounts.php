<?php

declare(strict_types=1);

namespace SimpleKuma\Stats;

use mysqli;
use SimpleKuma\Database\ClicksTableResolver;
use SimpleKuma\Database\SchemaProbe;
use SimpleKuma\Tracking\TokenAggregateSkip;

/**
 * Bot counts for Campaign Stats, read from the excluded slice of clicks
 * (exclude_from_stats = 1 on idx_clicks_ts_stats_cover).
 *
 * Stored summary bot_clicks drift: hourly rebuilds before 1.1.5.59 zeroed them,
 * and older token aggregates also held included suspected bots. Callers apply
 * these counts only after the fast-path decision, so reliability checks keep
 * reading the stored values.
 *
 * Days whose raw clicks were purged or archived keep their stored counts.
 */
final class CampaignStatsBotCounts
{
    public const KEY_SEPARATOR = "\x1f";

    /** Excluded clicks read one by one per request when a grouping needs row lookups. */
    public const LOOKUP_BUDGET = 2000;

    private static ?int $budgetOverride = null;

    /** @var array<string, array<array-key, int>> */
    private static array $memo = [];

    /** @var array{0: bool, 1: ?string} */
    private static array $oldestMemo = [false, null];

    /** @var array{0: bool, 1: ?string} */
    private static array $newestArchivedMemo = [false, null];

    /** @var array<string, ?string> */
    private static array $coverageMemo = [];

    /** @var array<string, bool> */
    private static array $grainMemo = [];

    /** @var list<string>|null */
    private static ?array $externalIdMemo = null;

    public function __construct(private mysqli $db)
    {
    }

    public static function clearMemo(): void
    {
        self::$memo = [];
        self::$oldestMemo = [false, null];
        self::$newestArchivedMemo = [false, null];
        self::$coverageMemo = [];
        self::$grainMemo = [];
        self::$externalIdMemo = null;
    }

    public static function setLookupBudget(?int $budget): void
    {
        self::$budgetOverride = $budget;
    }

    private static function budget(): int
    {
        return self::$budgetOverride ?? self::LOOKUP_BUDGET;
    }

    public static function pct(int $visitors, int $bots): float
    {
        $total = $visitors + $bots;

        return $total > 0 ? round(($bots / $total) * 100, 2) : 0.0;
    }

    /**
     * Excluded clicks in a raw window. Null when the count could not be read.
     *
     * @param list<int> $campaignIds
     * @param list<mixed> $params
     */
    public function count(
        array $campaignIds,
        string $utcFrom,
        string $utcTo,
        ?string $whereSql = null,
        string $types = '',
        array $params = [],
        bool $withArchive = false
    ): ?int {
        $counts = $this->grouped($campaignIds, $utcFrom, $utcTo, [], $whereSql, $types, $params, $withArchive);

        return $counts === null ? null : (int) ($counts[''] ?? 0);
    }

    /**
     * Excluded clicks grouped by SQL expressions on alias cl.
     *
     * @param list<int> $campaignIds
     * @param list<string> $exprs
     * @param list<mixed> $params
     * @return array<array-key, int>|null
     */
    public function grouped(
        array $campaignIds,
        string $utcFrom,
        string $utcTo,
        array $exprs,
        ?string $whereSql = null,
        string $types = '',
        array $params = [],
        bool $withArchive = false
    ): ?array {
        if (!StatsExclusionFlag::columnExists($this->db, 'clicks')) {
            return null;
        }
        $in = $this->idList($campaignIds);
        if ($in === '') {
            return [];
        }
        $whereSql ??= $this->hiddenIpSql();
        $exprs = array_values($exprs);
        $memoKey = md5(serialize([$in, $utcFrom, $utcTo, $exprs, $whereSql, $params, $withArchive]));
        if (isset(self::$memo[$memoKey])) {
            return self::$memo[$memoKey];
        }
        if (!$this->coveredByIndex(implode(' ', $exprs) . ' ' . $whereSql)) {
            $bounded = $this->groupedWithinBudget($campaignIds, $utcFrom, $utcTo, $exprs, $whereSql, $types, $params, $withArchive);
            if ($bounded !== false) {
                return $bounded === null ? null : (self::$memo[$memoKey] = $bounded);
            }
        }

        $tables = ['clicks'];
        if ($withArchive
            && ClicksTableResolver::archiveHasRows($this->db)
            && StatsExclusionFlag::columnExists($this->db, 'clicks_archive')
        ) {
            $tables[] = 'clicks_archive';
        }

        $out = [];
        foreach ($tables as $table) {
            $part = $this->groupedOn($table, $in, $utcFrom, $utcTo, $exprs, $whereSql, $types, $params);
            if ($part === null) {
                return null;
            }
            foreach ($part as $k => $v) {
                $out[$k] = ($out[$k] ?? 0) + $v;
            }
        }

        return self::$memo[$memoKey] = $out;
    }

    /**
     * @param list<string> $exprs
     * @param list<mixed> $params
     * @return array<array-key, int>|null
     */
    private function groupedOn(
        string $table,
        string $in,
        string $utcFrom,
        string $utcTo,
        array $exprs,
        string $whereSql,
        string $types,
        array $params
    ): ?array {
        $force = '';
        if ($table === 'clicks') {
            $force = ClicksIndexHints::forceIndex($this->db, ClicksIndexHints::TS_STATS_COVER);
            if ($force === '') {
                $force = ClicksIndexHints::singleCampaignRangeForce($this->db);
            }
        }

        $select = [];
        $group = [];
        foreach ($exprs as $i => $expr) {
            $select[] = "{$expr} AS k{$i}";
            $group[] = "k{$i}";
        }
        $select[] = 'COUNT(*) AS bots';
        $groupSql = $group !== [] ? ' GROUP BY ' . implode(', ', $group) : '';

        $rows = $this->fetchAll(
            'SELECT ' . implode(', ', $select) . "
             FROM {$table} cl{$force}
             WHERE cl.exclude_from_stats = 1 AND cl.ts >= ? AND cl.ts <= ?
               AND cl.campaign_id IN ({$in}){$whereSql}{$groupSql}",
            'ss' . $types,
            array_merge([$utcFrom, $utcTo], $params)
        );
        if ($rows === null) {
            return null;
        }

        $out = [];
        foreach ($rows as $row) {
            $bots = (int) ($row['bots'] ?? 0);
            if ($bots <= 0) {
                continue;
            }
            $parts = [];
            foreach ($group as $alias) {
                $parts[] = CampaignStatsExpressions::normalizeGroupValue((string) ($row[$alias] ?? 'N/A'));
            }
            $key = implode(self::KEY_SEPARATOR, $parts);
            $out[$key] = ($out[$key] ?? 0) + $bots;
        }

        return $out;
    }

    /**
     * True when at least one included click matches. Null on error.
     * $whereSql must only read columns on the covering index.
     *
     * @param list<mixed> $params
     */
    public function hasVisitors(int $campaignId, string $utcFrom, string $utcTo, string $whereSql = '', string $types = '', array $params = []): ?bool
    {
        if (!StatsExclusionFlag::columnExists($this->db, 'clicks') || !$this->coveredByIndex($whereSql)) {
            return null;
        }
        $force = ClicksIndexHints::forceIndex($this->db, ClicksIndexHints::TS_STATS_COVER);
        $rows = $this->fetchAll(
            "SELECT 1 AS x FROM clicks cl{$force}
             WHERE cl.exclude_from_stats = 0 AND cl.campaign_id = ? AND cl.ts >= ? AND cl.ts <= ?{$whereSql}
             LIMIT 1",
            'iss' . $types,
            array_merge([$campaignId, $utcFrom, $utcTo], $params)
        );

        return $rows === null ? null : $rows !== [];
    }

    /**
     * True when a raw JSON scan of this window stays within the lookup budget.
     */
    public function rawScanIsCheap(int $campaignId, string $utcFrom, string $utcTo): bool
    {
        if (!StatsExclusionFlag::columnExists($this->db, 'clicks')) {
            return false;
        }
        $force = ClicksIndexHints::forceIndex($this->db, ClicksIndexHints::TS_STATS_COVER);
        $limit = self::budget() + 1;
        $rows = $this->fetchAll(
            "SELECT COUNT(*) AS c FROM (
                SELECT 1 FROM clicks cl{$force}
                WHERE cl.exclude_from_stats IN (0, 1) AND cl.ts >= ? AND cl.ts <= ? AND cl.campaign_id = ?
                LIMIT {$limit}
             ) capped",
            'ssi',
            [$utcFrom, $utcTo, $campaignId]
        );

        return $rows !== null && (int) ($rows[0]['c'] ?? $limit) < $limit;
    }

    /**
     * Whether token aggregates hold visitors for one value. Null on error.
     */
    public function tokenValueHasVisitors(int $campaignId, string $dim, string $value, string $utcFrom, string $utcTo): ?bool
    {
        if (!SchemaProbe::tableExists($this->db, 'clicks_stats_by_token_daily')) {
            return null;
        }
        $rows = $this->fetchAll(
            'SELECT 1 AS x FROM clicks_stats_by_token_daily
             WHERE campaign_id = ? AND summary_date >= ? AND summary_date <= ?
               AND token_param = ? AND token_value = ? AND visitors > 0
             LIMIT 1',
            'issss',
            [$campaignId, substr($utcFrom, 0, 10), substr($utcTo, 0, 10), CampaignStatsExpressions::unwrapDimensionKey($dim), $value]
        );

        return $rows === null ? null : $rows !== [];
    }

    /**
     * True when token aggregates deliberately leave this param out (unique per
     * click), so leftover aggregate rows cannot be matched against raw clicks.
     */
    public function isUnaggregatedToken(string $dim): bool
    {
        $param = CampaignStatsExpressions::unwrapDimensionKey($dim);
        if (CampaignStatsExpressions::sanitizeJsonTokenParam($param) === '') {
            return true;
        }
        if (self::$externalIdMemo === null) {
            self::$externalIdMemo = [];
            foreach ($this->fetchAll('SELECT tokens_json FROM traffic_sources', '', []) ?? [] as $row) {
                foreach (TokenAggregateSkip::externalIdParamsFromTokens($row['tokens_json'] ?? null) as $ext) {
                    self::$externalIdMemo[] = $ext;
                }
            }
        }

        return TokenAggregateSkip::shouldSkip($param, self::$externalIdMemo);
    }

    /**
     * Unfiltered bot total for a raw window, without hidden IPs. Hidden IPs need
     * row lookups, so very large bot volumes estimate that share from a sample.
     *
     * @param list<int> $campaignIds
     */
    public function total(array $campaignIds, string $utcFrom, string $utcTo): ?int
    {
        $raw = $this->count($campaignIds, $utcFrom, $utcTo, '');
        $ipSql = $this->hiddenIpSql();
        if (!$raw || $ipSql === '') {
            return $raw;
        }
        if ($raw <= self::budget()) {
            return $this->count($campaignIds, $utcFrom, $utcTo, $ipSql);
        }
        $step = (int) ceil($raw / max(1, self::budget()));
        $sample = " AND MOD(cl.id, {$step}) = 0";
        $all = $this->count($campaignIds, $utcFrom, $utcTo, $sample);
        $kept = $this->count($campaignIds, $utcFrom, $utcTo, $sample . $ipSql);

        return ($all && $kept !== null) ? (int) round($raw * $kept / $all) : null;
    }

    /**
     * Bot total for a window served from summary tables. Falls back to $stored.
     *
     * @param list<int> $campaignIds
     */
    public function summaryTotal(array $campaignIds, string $utcFrom, string $utcTo, int $stored): int
    {
        $plan = $this->plan($campaignIds, $utcFrom, $utcTo);
        if ($plan === null) {
            return $stored;
        }
        if ($plan['kept_to'] === null
            && $this->windowIsFullUtcDays($utcFrom, $utcTo)
            && $this->campaignGrainCurrent($campaignIds, $utcFrom, $utcTo)
        ) {
            return $stored;
        }
        $raw = $this->total($campaignIds, $plan['raw_from'], $utcTo);
        if ($raw === null) {
            return $stored;
        }
        if ($plan['kept_to'] === null) {
            return $raw;
        }
        $kept = $this->storedTotal($campaignIds, $plan['kept_from'], $plan['kept_to']);

        return $kept === null ? $stored : $raw + $kept;
    }

    /**
     * Replace bot counts on rows served from summary tables.
     *
     * @param list<array<string, mixed>> $rows formatted breakdown rows
     * @param list<int> $campaignIds
     * @param list<string> $dims one dim, or several for flat rows
     * @param list<string> $exprs SQL expression per dim
     * @param list<mixed> $params
     * @param callable(string, string): ?array $storedRows stored rows for a summary date range
     * @param (callable(string, string): ?array<string, int>)|null $storedByDay stored bots per summary date for the whole campaign
     * @return list<array<string, mixed>>
     */
    public function overlayRows(
        array $rows,
        array $campaignIds,
        string $utcFrom,
        string $utcTo,
        array $dims,
        array $exprs,
        string $whereSql,
        string $types,
        array $params,
        callable $storedRows,
        bool $flat = false,
        ?callable $storedByDay = null
    ): array {
        $plan = $this->plan($campaignIds, $utcFrom, $utcTo);
        if ($plan === null) {
            return $rows;
        }
        $rawFrom = $plan['raw_from'];
        $raw = $this->count($campaignIds, $rawFrom, $utcTo, '');
        if ($raw === null) {
            return $rows;
        }
        $stored = 0;
        foreach ($rows as $row) {
            $stored += (int) ($row['bot_clicks'] ?? 0);
        }
        if ($raw === 0 && $stored === 0) {
            return $rows;
        }
        // Current campaign summary bots already match the excluded slice.
        // Token-row sums can be lower when some bots have no token, so the
        // compare is against clicks_daily_summary, not the breakdown rows.
        if ($plan['kept_to'] === null && $this->campaignGrainCurrent($campaignIds, $rawFrom, $utcTo)) {
            if ($this->windowIsFullUtcDays($utcFrom, $utcTo)) {
                return $rows;
            }

            return $this->addEdgeBots($rows, $campaignIds, $utcFrom, $utcTo, $dims, $exprs, $whereSql, $types, $params, $flat);
        }

        $where = $whereSql . $this->hiddenIpSql();
        $keptRanges = [];
        if ($plan['kept_to'] !== null && $plan['kept_from'] <= $plan['kept_to']) {
            $keptRanges[] = [$plan['kept_from'], $plan['kept_to']];
        }

        if ($raw > self::budget() && !$this->coveredByIndex(implode(' ', $exprs) . ' ' . $where)) {
            $large = $this->largeVolumeCounts($campaignIds, $rawFrom, $utcTo, $exprs, $where, $types, $params, $storedByDay, $whereSql !== '');
            if ($large === null) {
                return $rows;
            }
            if ($large['all_trusted']) {
                return $rows;
            }
            $counts = $large['counts'];
            $keptRanges = array_merge($keptRanges, $large['trusted']);
        } else {
            $counts = $raw > 0 ? $this->grouped($campaignIds, $rawFrom, $utcTo, $exprs, $where, $types, $params) : [];
            if ($counts === null) {
                return $rows;
            }
        }

        foreach ($keptRanges as [$from, $to]) {
            $kept = $storedRows($from, $to);
            if ($kept === null) {
                return $rows;
            }
            foreach ($kept as $row) {
                $bots = (int) ($row['bot_clicks'] ?? 0);
                if ($bots > 0) {
                    $key = $this->rowKey($row, $flat);
                    $counts[$key] = ($counts[$key] ?? 0) + $bots;
                }
            }
        }

        return $this->apply($rows, $counts, $dims, $flat);
    }

    /**
     * Trust full UTC days whose stored total matches the excluded slice and read
     * only the days that drifted. Drift beyond the budget is sampled and scaled
     * to the exact total.
     *
     * @return array{all_trusted: bool, counts: array<array-key, int>, trusted: list<array{0: string, 1: string}>}|null
     */
    private function largeVolumeCounts(
        array $campaignIds,
        string $rawFrom,
        string $utcTo,
        array $exprs,
        string $where,
        string $types,
        array $params,
        ?callable $storedByDay,
        bool $scoped
    ): ?array {
        $rawByDay = $this->grouped($campaignIds, $rawFrom, $utcTo, ['DATE(cl.ts)'], '');
        if ($rawByDay === null) {
            return null;
        }
        $firstDay = substr($rawFrom, 0, 10);
        $lastDay = substr($utcTo, 0, 10);
        $storedDays = $storedByDay !== null ? $storedByDay($firstDay, $lastDay) : null;

        $trusted = [];
        $stale = [];
        $staleTotal = 0;
        $end = strtotime($lastDay . ' 00:00:00 UTC');
        for ($t = strtotime($firstDay . ' 00:00:00 UTC'); $t <= $end; $t += 86400) {
            $day = gmdate('Y-m-d', $t);
            $from = max($rawFrom, $day . ' 00:00:00');
            $to = min($utcTo, $day . ' 23:59:59');
            $full = $from === $day . ' 00:00:00' && $to === $day . ' 23:59:59';
            $n = (int) ($rawByDay[$day] ?? 0);
            if ($full && $storedDays !== null && $n === (int) ($storedDays[$day] ?? 0)) {
                $last = count($trusted) - 1;
                if ($last >= 0 && $trusted[$last][1] === gmdate('Y-m-d', $t - 86400)) {
                    $trusted[$last][1] = $day;
                } else {
                    $trusted[] = [$day, $day];
                }
                continue;
            }
            if ($n > 0) {
                $stale[] = [$from, $to, $n];
                $staleTotal += $n;
            }
        }
        if ($stale === []) {
            $exact = $storedDays !== null
                && $rawFrom === $firstDay . ' 00:00:00'
                && $utcTo === $lastDay . ' 23:59:59';
            $drift = false;
            foreach ($storedDays ?? [] as $day => $n) {
                if ((int) $n !== (int) ($rawByDay[$day] ?? 0)) {
                    $drift = true;
                    break;
                }
            }

            return ['all_trusted' => $exact && !$drift, 'counts' => [], 'trusted' => $trusted];
        }

        $budget = self::budget();
        $step = $staleTotal > $budget ? (int) ceil($staleTotal / max(1, $budget)) : 1;
        $in = $this->idList($campaignIds);
        $produce = function () use ($stale, $step, $in, $exprs, $where, $types, $params, $staleTotal, $scoped): ?array {
            $ranges = [];
            foreach ($stale as [$from, $to]) {
                $ranges[] = "(cl.ts >= '{$from}' AND cl.ts <= '{$to}')";
            }
            $sample = $step > 1 ? " AND MOD(cl.id, {$step}) = 0" : '';
            $counts = $this->groupedOn(
                'clicks',
                $in,
                $stale[0][0],
                $stale[count($stale) - 1][1],
                array_values($exprs),
                ' AND (' . implode(' OR ', $ranges) . ')' . $sample . $where,
                $types,
                $params
            );
            if ($counts === null || $step === 1) {
                return $counts;
            }
            if (!$scoped) {
                if ($where === '') {
                    // An empty sample cannot describe the split; keep stored counts.
                    return $counts === [] ? null : self::scale($counts, $staleTotal);
                }
                $all = $this->groupedOn(
                    'clicks',
                    $in,
                    $stale[0][0],
                    $stale[count($stale) - 1][1],
                    [],
                    ' AND (' . implode(' OR ', $ranges) . ')' . $sample,
                    '',
                    []
                );
                $sampled = (int) ($all[''] ?? 0);

                return $sampled > 0 ? self::scale($counts, (int) round($staleTotal * array_sum($counts) / $sampled)) : null;
            }
            foreach ($counts as $k => $v) {
                $counts[$k] = $v * $step;
            }

            return $counts;
        };

        $key = StatsResponseCache::makeKey(0, 'bot_counts_large', [$in, $stale, $exprs, $where, $params, $step]);
        $counts = StatsResponseCache::remember($key, $produce, 600);

        return is_array($counts) ? ['all_trusted' => false, 'counts' => $counts, 'trusted' => $trusted] : null;
    }

    /**
     * @param array<array-key, int> $counts
     * @return array<array-key, int>
     */
    private static function scale(array $counts, int $total): array
    {
        $sum = array_sum($counts);
        if ($sum <= 0) {
            return [];
        }
        arsort($counts);
        $out = [];
        $seen = 0;
        $given = 0;
        foreach ($counts as $k => $v) {
            $seen += $v;
            $upto = (int) round($seen * $total / $sum);
            $out[$k] = $upto - $given;
            $given = $upto;
        }

        return $out;
    }

    /**
     * Set bot counts on formatted rows and append groups that only have bots.
     *
     * @param list<array<string, mixed>> $rows
     * @param array<array-key, int> $counts
     * @param list<string> $dims
     * @return list<array<string, mixed>>
     */
    public function apply(array $rows, array $counts, array $dims, bool $flat = false, bool $addMissing = true): array
    {
        $index = [];
        $folded = [];
        $assigned = [];
        foreach ($rows as $i => $row) {
            $key = $this->rowKey($row, $flat);
            $index[$key] ??= $i;
            $folded[self::fold($key)] ??= $i;
            $assigned[$i] = 0;
        }

        $missing = [];
        foreach ($counts as $key => $bots) {
            $key = (string) $key;
            // Summary tables group case-insensitively and keep untrimmed values.
            $i = $index[$key] ?? $folded[self::fold($key)] ?? null;
            if ($i !== null) {
                $assigned[$i] += $bots;
            } elseif ($bots > 0) {
                $missing[$key] = $bots;
            }
        }

        $out = [];
        foreach ($rows as $i => $row) {
            $hadBots = (int) ($row['bot_clicks'] ?? 0) > 0;
            $bots = $assigned[$i];
            if ($hadBots && $bots === 0 && $this->isEmptyRow($row)) {
                continue;
            }
            $row['bot_clicks'] = $bots;
            $row['bot_pct'] = self::pct((int) ($row['clicks'] ?? 0), $bots);
            $out[] = $row;
        }

        if ($addMissing && $missing !== []) {
            foreach ($this->buildBotOnlyRows($missing, $dims, $flat) as $row) {
                $out[] = $row;
            }
        }

        return $out;
    }

    private static function fold(string $key): string
    {
        return self::lower(implode(self::KEY_SEPARATOR, array_map('trim', explode(self::KEY_SEPARATOR, $key))));
    }

    public static function lower(string $value): string
    {
        return function_exists('mb_strtolower') ? mb_strtolower($value) : strtolower($value);
    }

    /**
     * Group expression for bots on rows read from token aggregates. Aggregates
     * store traffic-source and custom tokens under the same param, cut at 512.
     */
    public static function tokenExpr(string $dim): string
    {
        $param = CampaignStatsExpressions::sanitizeJsonTokenParam(CampaignStatsExpressions::unwrapDimensionKey($dim));
        if ($param === '') {
            return "'N/A'";
        }
        $customFirst = str_starts_with($dim, CampaignStatsExpressions::CUSTOM_TOKEN_PREFIX);

        return 'LEFT(' . CampaignStatsExpressions::jsonTokenExpr($param, $customFirst) . ', 512)';
    }

    /**
     * @param array<string, mixed> $row
     */
    private function rowKey(array $row, bool $flat): string
    {
        if ($flat && isset($row['dim_values']) && is_array($row['dim_values'])) {
            $parts = [];
            foreach ($row['dim_values'] as $dv) {
                $parts[] = CampaignStatsExpressions::normalizeGroupValue((string) ($dv['key'] ?? 'N/A'));
            }

            return implode(self::KEY_SEPARATOR, $parts);
        }

        return CampaignStatsExpressions::normalizeGroupValue((string) ($row['group'] ?? $row['group_key'] ?? 'N/A'));
    }

    /**
     * @param array<string, mixed> $row
     */
    private function isEmptyRow(array $row): bool
    {
        foreach (['clicks', 'lp_clicks', 'direct_clicks', 'conversions', 'optins'] as $k) {
            if ((int) ($row[$k] ?? 0) !== 0) {
                return false;
            }
        }

        return (float) ($row['cost'] ?? 0) == 0.0 && (float) ($row['revenue'] ?? 0) == 0.0;
    }

    /**
     * @param array<array-key, int> $missing
     * @param list<string> $dims
     * @return list<array<string, mixed>>
     */
    private function buildBotOnlyRows(array $missing, array $dims, bool $flat): array
    {
        $dims = array_values($dims);
        $split = [];
        $idsByDim = [];
        foreach ($missing as $key => $_) {
            $parts = $flat ? explode(self::KEY_SEPARATOR, (string) $key) : [(string) $key];
            $split[$key] = $parts;
            foreach ($dims as $i => $dim) {
                if (isset($parts[$i]) && ctype_digit($parts[$i])) {
                    $idsByDim[$dim][(int) $parts[$i]] = true;
                }
            }
        }
        $names = [];
        foreach (['offer' => 'offers', 'landing' => 'landing_pages', 'kuma_campaign' => 'campaigns'] as $dim => $table) {
            if (!empty($idsByDim[$dim])) {
                $in = implode(',', array_keys($idsByDim[$dim]));
                foreach ($this->fetchAll("SELECT id, name FROM {$table} WHERE id IN ({$in})", '', []) ?? [] as $r) {
                    $names[$dim][(string) $r['id']] = (string) ($r['name'] ?? '');
                }
            }
        }
        $label = static function (string $dim, string $key) use ($names): ?string {
            if ($dim === 'hour' && ctype_digit($key)) {
                return CampaignStatsExpressions::formatHourLabel((int) $key);
            }
            if ($dim === 'day_of_week' && ctype_digit($key)) {
                return CampaignStatsExpressions::formatDayOfWeekLabel((int) $key);
            }
            $name = $names[$dim][$key] ?? '';

            return $name !== '' ? $name : null;
        };

        $out = [];
        foreach ($missing as $key => $bots) {
            $key = (string) $key;
            $metrics = ['clicks' => 0, 'lp_clicks' => 0, 'conversions' => 0, 'bot_clicks' => $bots, 'cost' => 0.0, 'revenue' => 0.0];
            $dimValues = [];
            if ($flat) {
                $display = [];
                foreach ($dims as $i => $dim) {
                    $part = $split[$key][$i] ?? 'N/A';
                    $name = $label($dim, $part) ?? $part;
                    $dimValues[] = ['dimension' => $dim, 'key' => $part, 'name' => $name];
                    $display[] = $name;
                }
                $row = CampaignStatsExpressions::formatMetricsRow($key, implode(' › ', $display), $metrics);
            } else {
                $row = CampaignStatsExpressions::formatMetricsRow($key, $label($dims[0] ?? '', $key), $metrics);
            }
            $row['group_key'] = $row['group'];
            $row['name'] = $row['group_label'] ?? $row['group'];
            $row['direct_clicks'] = 0;
            $row['action_clicks'] = 0;
            if ($flat) {
                $row['dim_values'] = $dimValues;
            }
            $out[] = $row;
        }

        return $out;
    }

    private function coveredByIndex(string $sql): bool
    {
        preg_match_all('/\bcl\.([a-z_]+)/i', $sql, $m);
        foreach ($m[1] as $col) {
            if (!in_array(strtolower($col), ['ts', 'campaign_id', 'landing_page_id', 'exclude_from_stats'], true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Split a window into raw-covered time and earlier summary days kept as stored.
     *
     * @param list<int> $campaignIds
     * @return array{raw_from: string, kept_from: string, kept_to: ?string}|null null = keep stored counts
     */
    private function plan(array $campaignIds, string $utcFrom, string $utcTo): ?array
    {
        $tsPattern = '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/';
        if (!preg_match($tsPattern, $utcFrom) || !preg_match($tsPattern, $utcTo)
            || !StatsExclusionFlag::columnExists($this->db, 'clicks')
            || !ClicksIndexHints::indexExists($this->db, ClicksIndexHints::TS_STATS_COVER)
            || $this->idList($campaignIds) === ''
        ) {
            return null;
        }
        $oldest = $this->oldestRawTs();
        if ($oldest === null) {
            return null;
        }
        // An interrupted archive run or a backdated click can leave raw clicks
        // older than archived ones. Days up to the newest archived click are partial.
        $newestArchived = $this->newestArchivedTs();
        if ($newestArchived !== null && $newestArchived > $oldest) {
            $oldest = $newestArchived;
        }
        $oldestDay = substr($oldest, 0, 10);
        $full = ['raw_from' => $utcFrom, 'kept_from' => '', 'kept_to' => null];
        if (substr($utcFrom, 0, 10) > $oldestDay) {
            return $full;
        }

        $coveredFrom = $this->firstCoveredDay($campaignIds, $oldestDay);
        if ($coveredFrom === null) {
            return null;
        }
        $coveredTs = $coveredFrom . ' 00:00:00';
        if ($utcFrom >= $coveredTs) {
            return $full;
        }
        if ($utcTo < $coveredTs) {
            return null;
        }

        // A partial leading UTC day is an edge the blend reads from raw clicks.
        $keptFrom = substr($utcFrom, 0, 10);
        if (substr($utcFrom, 11) !== '00:00:00') {
            $keptFrom = gmdate('Y-m-d', strtotime($keptFrom . ' 00:00:00 UTC') + 86400);
        }

        return [
            'raw_from' => $coveredTs,
            'kept_from' => $keptFrom,
            'kept_to' => gmdate('Y-m-d', strtotime($coveredTs . ' UTC') - 86400),
        ];
    }

    /**
     * Age purge and archive cut the oldest raw day part-way. Skip that day when
     * some of it is gone.
     *
     * @param list<int> $campaignIds
     */
    private function firstCoveredDay(array $campaignIds, string $oldestDay): ?string
    {
        $in = $this->idList($campaignIds);
        $memoKey = $in . '|' . $oldestDay;
        if (array_key_exists($memoKey, self::$coverageMemo)) {
            return self::$coverageMemo[$memoKey];
        }
        $from = $oldestDay . ' 00:00:00';
        $to = $oldestDay . ' 23:59:59';
        $next = gmdate('Y-m-d', strtotime($from . ' UTC') + 86400);

        if (ClicksTableResolver::archiveHasRows($this->db)) {
            $arch = $this->fetchAll('SELECT 1 AS x FROM clicks_archive WHERE ts >= ? AND ts <= ? LIMIT 1', 'ss', [$from, $to]);
            if ($arch === null) {
                return self::$coverageMemo[$memoKey] = null;
            }
            if ($arch !== []) {
                return self::$coverageMemo[$memoKey] = $next;
            }
        }

        if (!SchemaProbe::tableExists($this->db, 'clicks_daily_summary')) {
            return self::$coverageMemo[$memoKey] = $oldestDay;
        }
        $sum = $this->fetchAll(
            "SELECT COALESCE(SUM(clicks), 0) AS c FROM clicks_daily_summary WHERE campaign_id IN ({$in}) AND summary_date = ?",
            's',
            [$oldestDay]
        );
        if ($sum === null) {
            return self::$coverageMemo[$memoKey] = null;
        }
        $summaryClicks = (int) ($sum[0]['c'] ?? 0);
        if ($summaryClicks === 0) {
            return self::$coverageMemo[$memoKey] = $oldestDay;
        }
        $force = ClicksIndexHints::forceIndex($this->db, ClicksIndexHints::TS_STATS_COVER);
        $raw = $this->fetchAll(
            "SELECT COUNT(*) AS c FROM clicks cl{$force}
             WHERE cl.exclude_from_stats = 0 AND cl.ts >= ? AND cl.ts <= ? AND cl.campaign_id IN ({$in})",
            'ss',
            [$from, $to]
        );
        if ($raw === null) {
            return self::$coverageMemo[$memoKey] = null;
        }

        return self::$coverageMemo[$memoKey] = (int) ($raw[0]['c'] ?? 0) < $summaryClicks * 0.95 ? $next : $oldestDay;
    }

    private function newestArchivedTs(): ?string
    {
        if (!self::$newestArchivedMemo[0]) {
            $newest = null;
            if (ClicksTableResolver::archiveHasRows($this->db)) {
                $rows = $this->fetchAll('SELECT MAX(ts) AS t FROM clicks_archive', '', []);
                $newest = isset($rows[0]['t']) ? (string) $rows[0]['t'] : null;
            }
            self::$newestArchivedMemo = [true, $newest];
        }

        return self::$newestArchivedMemo[1];
    }

    private function oldestRawTs(): ?string
    {
        if (self::$oldestMemo[0]) {
            return self::$oldestMemo[1];
        }
        $force = ClicksIndexHints::forceIndex($this->db, ClicksIndexHints::TS_STATS_COVER);
        $oldest = null;
        foreach ([0, 1] as $flag) {
            $rows = $this->fetchAll(
                "SELECT MIN(cl.ts) AS t FROM clicks cl{$force} WHERE cl.exclude_from_stats = {$flag}",
                '',
                []
            );
            if ($rows === null) {
                self::$oldestMemo = [true, null];

                return null;
            }
            $t = $rows[0]['t'] ?? null;
            if ($t !== null && ($oldest === null || (string) $t < $oldest)) {
                $oldest = (string) $t;
            }
        }
        self::$oldestMemo = [true, $oldest];

        return $oldest;
    }

    /**
     * Sample a grouping that needs row lookups once the excluded slice is large.
     * Returns false when the exact scan is still within budget.
     *
     * @param list<int> $campaignIds
     * @param list<string> $exprs
     * @param list<mixed> $params
     * @return array<array-key, int>|null|false
     */
    private function groupedWithinBudget(
        array $campaignIds,
        string $utcFrom,
        string $utcTo,
        array $exprs,
        string $whereSql,
        string $types,
        array $params,
        bool $withArchive
    ): array|null|false {
        if ($withArchive) {
            return false;
        }
        $in = $this->idList($campaignIds);
        $force = ClicksIndexHints::forceIndex($this->db, ClicksIndexHints::TS_STATS_COVER);
        $limit = self::budget() + 1;
        $probe = $this->fetchAll(
            "SELECT COUNT(*) AS c FROM (
                SELECT 1 FROM clicks cl{$force}
                WHERE cl.exclude_from_stats = 1 AND cl.ts >= ? AND cl.ts <= ?
                  AND cl.campaign_id IN ({$in}){$whereSql}
                LIMIT {$limit}
             ) capped",
            'ss' . $types,
            array_merge([$utcFrom, $utcTo], $params)
        );
        if ($probe === null) {
            return null;
        }
        $seen = (int) ($probe[0]['c'] ?? $limit);
        if ($seen < $limit) {
            return false;
        }
        $raw = $this->count($campaignIds, $utcFrom, $utcTo, '');
        if ($raw === null || $raw <= 0) {
            return $raw === null ? null : [];
        }
        $step = (int) ceil($raw / max(1, self::budget()));
        $sample = $this->groupedOn(
            'clicks',
            $in,
            $utcFrom,
            $utcTo,
            $exprs,
            " AND MOD(cl.id, {$step}) = 0" . $whereSql,
            $types,
            $params
        );
        if ($sample === null) {
            return null;
        }
        $sampled = array_sum($sample);
        if ($sampled <= 0) {
            return [];
        }
        $target = $whereSql === '' || $whereSql === $this->hiddenIpSql()
            ? $raw
            : (int) round($raw * $sampled / max(1, (int) ceil($raw / $step)));

        return self::scale($sample, max($sampled, $target));
    }

    /**
     * True when clicks_daily_summary bot_clicks for the UTC days covering the
     * window already equal the excluded clicks on those days.
     *
     * @param list<int> $campaignIds
     */
    private function campaignGrainCurrent(array $campaignIds, string $utcFrom, string $utcTo): bool
    {
        $fromDay = substr($utcFrom, 0, 10);
        $toDay = substr($utcTo, 0, 10);
        $memoKey = $this->idList($campaignIds) . '|' . $fromDay . '|' . $toDay;
        if (array_key_exists($memoKey, self::$grainMemo)) {
            return self::$grainMemo[$memoKey];
        }
        $stored = $this->storedTotal($campaignIds, $fromDay, $toDay);
        if ($stored === null) {
            return false;
        }
        $raw = $this->count($campaignIds, $fromDay . ' 00:00:00', $toDay . ' 23:59:59', '');

        return self::$grainMemo[$memoKey] = ($raw !== null && $stored === $raw);
    }

    private function windowIsFullUtcDays(string $utcFrom, string $utcTo): bool
    {
        return substr($utcFrom, 11) === '00:00:00' && substr($utcTo, 11) === '23:59:59';
    }

    /**
     * Keep stored bots on full UTC days and add excluded clicks from the partial edges.
     *
     * @param list<array<string, mixed>> $rows
     * @param list<int> $campaignIds
     * @param list<string> $dims
     * @param list<string> $exprs
     * @param list<mixed> $params
     * @return list<array<string, mixed>>
     */
    private function addEdgeBots(
        array $rows,
        array $campaignIds,
        string $utcFrom,
        string $utcTo,
        array $dims,
        array $exprs,
        string $whereSql,
        string $types,
        array $params,
        bool $flat
    ): array {
        $counts = [];
        foreach ($rows as $row) {
            $key = $this->rowKey($row, $flat);
            $counts[$key] = ($counts[$key] ?? 0) + (int) ($row['bot_clicks'] ?? 0);
        }
        $where = $whereSql . $this->hiddenIpSql();
        foreach ($this->edgeRanges($utcFrom, $utcTo) as [$from, $to]) {
            $part = $this->grouped($campaignIds, $from, $to, $exprs, $where, $types, $params);
            if ($part === null) {
                return $rows;
            }
            foreach ($part as $key => $bots) {
                $counts[$key] = ($counts[$key] ?? 0) + $bots;
            }
        }

        return $this->apply($rows, $counts, $dims, $flat);
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    private function edgeRanges(string $utcFrom, string $utcTo): array
    {
        if ($this->windowIsFullUtcDays($utcFrom, $utcTo)) {
            return [];
        }
        if (substr($utcFrom, 0, 10) === substr($utcTo, 0, 10)) {
            return [[$utcFrom, $utcTo]];
        }
        $out = [];
        if (substr($utcFrom, 11) !== '00:00:00') {
            $out[] = [$utcFrom, substr($utcFrom, 0, 10) . ' 23:59:59'];
        }
        if (substr($utcTo, 11) !== '23:59:59') {
            $out[] = [substr($utcTo, 0, 10) . ' 00:00:00', $utcTo];
        }

        return $out;
    }

    /**
     * @param list<int> $campaignIds
     */
    private function storedTotal(array $campaignIds, string $from, string $to): ?int
    {
        if ($from > $to
            || !SchemaProbe::tableExists($this->db, 'clicks_daily_summary')
            || !SchemaProbe::columnExists($this->db, 'clicks_daily_summary', 'bot_clicks')
        ) {
            return 0;
        }
        $in = $this->idList($campaignIds);
        $rows = $this->fetchAll(
            "SELECT COALESCE(SUM(bot_clicks), 0) AS b FROM clicks_daily_summary
             WHERE campaign_id IN ({$in}) AND summary_date >= ? AND summary_date <= ?",
            'ss',
            [$from, $to]
        );

        return $rows === null ? null : (int) ($rows[0]['b'] ?? 0);
    }

    private function hiddenIpSql(): string
    {
        $ipSql = (new StatsHiddenIpService($this->db))->exclusionSql('cl');

        return $ipSql !== '' ? ' AND ' . $ipSql : '';
    }

    /**
     * @param list<int> $ids
     */
    private function idList(array $ids): string
    {
        return implode(',', array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0));
    }

    /**
     * @param list<mixed> $params
     * @return list<array<string, mixed>>|null
     */
    private function fetchAll(string $sql, string $types, array $params): ?array
    {
        try {
            $stmt = $this->db->prepare($sql);
            if ($stmt === false) {
                error_log('CampaignStatsBotCounts: ' . $this->db->error);

                return null;
            }
            if ($types !== '') {
                $stmt->bind_param($types, ...$params);
            }
            if (!$stmt->execute()) {
                error_log('CampaignStatsBotCounts: ' . $stmt->error);
                $stmt->close();

                return null;
            }
            $res = $stmt->get_result();
            $rows = [];
            while ($res && ($row = $res->fetch_assoc())) {
                $rows[] = $row;
            }
            $stmt->close();

            return $rows;
        } catch (\mysqli_sql_exception $e) {
            error_log('CampaignStatsBotCounts: ' . $e->getMessage());

            return null;
        }
    }
}
