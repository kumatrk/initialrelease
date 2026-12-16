<?php

declare(strict_types=1);

/**
 * Dashboard overview JSON (KPI + period totals + chart series).
 * Lazy-loaded so dashboard.php can paint chrome immediately.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../src/bootstrap_web_paths.php';

use SimpleKuma\Auth\Auth;
use SimpleKuma\Auth\Permission;
use SimpleKuma\Database\DatabaseCompatibility;
use SimpleKuma\Stats\DashboardStatsService;
use SimpleKuma\Stats\ReportingBusyException;
use SimpleKuma\Stats\ReportingConcurrencyGuard;
use SimpleKuma\Stats\ReportingQueryCancel;
use SimpleKuma\Stats\StatsResponseCache;
use SimpleKuma\Utils\Formatter;

header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex, nofollow', true);

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

ignore_user_abort(false);

$db = new mysqli(DB_HOST, DB_USER, DB_PASSWORD, DB_NAME);
if ($db->connect_error) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Database connection failed']);
    exit;
}
$db->query("SET time_zone = '+00:00'");
DatabaseCompatibility::applyReportingQueryTimeout($db, 20);
ReportingQueryCancel::arm($db);

$auth = new Auth($db);
$auth->requireAuth();

$permission = $auth->getPermission();
if ($permission && !$permission->hasPermission(Permission::PERM_DASHBOARD_VIEW)
    && !$permission->hasPermission(Permission::PERM_STATS_VIEW)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Permission denied']);
    exit;
}

$currentUser = $auth->getCurrentUser();
$userId = (int) ($currentUser['id'] ?? 0);
$userTimezone = Formatter::normalizeTimezone(
    ($currentUser && isset($currentUser['timezone'])) ? (string) $currentUser['timezone'] : 'UTC'
);
$userCurrency = ($currentUser && isset($currentUser['currency'])) ? (string) $currentUser['currency'] : 'USD';
$auth->releaseSessionLock();

if (connection_aborted()) {
    exit;
}

@set_time_limit(60);

$todayInUserTz = Formatter::getTodayInTimezone($userTimezone);
$dateFrom = trim((string) ($_GET['date_from'] ?? $todayInUserTz));
$dateTo = trim((string) ($_GET['date_to'] ?? $todayInUserTz));
$dashBucket = (string) ($_GET['dash_bucket'] ?? 'day');
if (!in_array($dashBucket, ['day', 'week', 'month'], true)) {
    $dashBucket = 'day';
}

$statusFilterRaw = $_GET['status_filter'] ?? [];
if (!is_array($statusFilterRaw)) {
    $statusFilterRaw = $statusFilterRaw !== '' ? [$statusFilterRaw] : [];
}
$validStatuses = ['active', 'paused', 'archived'];
$allowedStatuses = array_values(array_intersect($statusFilterRaw, $validStatuses));
if (count($allowedStatuses) === 0 || count($allowedStatuses) === 3) {
    $allowedStatuses = null;
}

$includeChart = !isset($_GET['include_chart']) || $_GET['include_chart'] !== '0';
$includePeriod = !isset($_GET['include_period']) || $_GET['include_period'] !== '0';

$cacheKey = StatsResponseCache::makeKey($userId, 'dashboard_overview_api', [
    $dateFrom,
    $dateTo,
    $userTimezone,
    $allowedStatuses,
    $includeChart ? 'chart' : 'nochart',
    $includePeriod ? 'period' : 'noperiod',
    $dashBucket,
    StatsResponseCache::clicksFreshnessToken($db),
]);

try {
    $payload = StatsResponseCache::remember($cacheKey, static function () use (
        $db,
        $dateFrom,
        $dateTo,
        $userTimezone,
        $allowedStatuses,
        $includeChart,
        $dashBucket,
        $includePeriod
    ) {
        return ReportingConcurrencyGuard::run(static function () use (
            $db,
            $dateFrom,
            $dateTo,
            $userTimezone,
            $allowedStatuses,
            $includeChart,
            $dashBucket,
            $includePeriod
        ) {
            $service = new DashboardStatsService($db);
            return $service->loadOverviewAndChart(
                $dateFrom,
                $dateTo,
                $userTimezone,
                $allowedStatuses,
                $includeChart,
                $dashBucket,
                $includePeriod
            );
        });
    }, StatsResponseCache::TTL_DASHBOARD);

    $clicks = (int) ($payload['clicks'] ?? 0);
    $conversions = (int) ($payload['conversions'] ?? 0);
    $revenue = (float) ($payload['revenue'] ?? 0);
    $cost = (float) ($payload['cost'] ?? 0);
    $profit = (float) ($payload['profit'] ?? 0);
    $roi = (float) ($payload['roi'] ?? 0);
    $epc = (float) ($payload['epc'] ?? 0);
    $cr = (float) ($payload['cr'] ?? 0);

    $periodRows = [];
    if (is_array($payload['periodRows'] ?? null)) {
        foreach ($payload['periodRows'] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $pCost = (float) ($row['cost'] ?? 0);
            $pRev = (float) ($row['revenue'] ?? 0);
            $pProfit = (float) ($row['profit'] ?? ($pRev - $pCost));
            $periodRows[] = array_merge($row, [
                'cost' => $pCost,
                'revenue' => $pRev,
                'profit' => $pProfit,
                'cost_fmt' => Formatter::formatCurrency($pCost, $userCurrency),
                'revenue_fmt' => Formatter::formatCurrency($pRev, $userCurrency),
                'profit_fmt' => Formatter::formatCurrency($pProfit, $userCurrency),
            ]);
        }
    }

    echo json_encode([
        'ok' => true,
        'currency' => $userCurrency,
        'source' => $payload['source'] ?? null,
        'kpi' => [
            'clicks' => $clicks,
            'conversions' => $conversions,
            'revenue' => $revenue,
            'cost' => $cost,
            'profit' => $profit,
            'roi' => $roi,
            'epc' => $epc,
            'cr' => $cr,
            'revenue_fmt' => Formatter::formatCurrency($revenue, $userCurrency),
            'cost_fmt' => Formatter::formatCurrency($cost, $userCurrency),
            'profit_fmt' => Formatter::formatCurrency($profit, $userCurrency),
            'epc_fmt' => Formatter::formatCurrency($epc, $userCurrency),
        ],
        'period' => [
            'bucket' => $payload['periodBucket'] ?? $dashBucket,
            'note' => $payload['periodNote'] ?? '',
            'rows' => $periodRows,
        ],
        'chart' => [
            'labels' => $payload['chartLabels'] ?? [],
            'clicks' => $payload['clicksData'] ?? [],
            'conversions' => $payload['conversionsData'] ?? [],
            'revenue' => $payload['revenueData'] ?? [],
            'is_single_day' => (bool) ($payload['isSingleDay'] ?? false),
        ],
    ]);
} catch (ReportingBusyException $e) {
    http_response_code(503);
    header('Retry-After: 2');
    echo json_encode([
        'ok' => false,
        'busy' => true,
        'error' => 'Server is busy running other reports. Wait a moment and try again.',
    ]);
} catch (Throwable $e) {
    error_log('api-dashboard-overview: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Failed to load dashboard overview']);
} finally {
    $db->close();
}
