<?php

declare(strict_types=1);

/**
 * Campaign Stats JSON API (session-authenticated UI endpoints).
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../src/bootstrap_web_paths.php';

use SimpleKuma\Auth\Auth;
use SimpleKuma\Auth\Permission;
use SimpleKuma\Database\DatabaseCompatibility;
use SimpleKuma\Database\DbTimezone;
use SimpleKuma\Entity\Campaign;
use SimpleKuma\Stats\CampaignStatsMultiScope;
use SimpleKuma\Stats\CampaignStatsMultiService;
use SimpleKuma\Stats\CampaignStatsQueryFilters;
use SimpleKuma\Stats\CampaignStatsResponseCache;
use SimpleKuma\Stats\CampaignStatsV2Service;
use SimpleKuma\Stats\FunnelStatsService;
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

// If the browser navigates away, stop PHP work ASAP (MySQL still needs statement timeout below).
ignore_user_abort(false);

$db = new mysqli(DB_HOST, DB_USER, DB_PASSWORD, DB_NAME);
DbTimezone::init($db);
DatabaseCompatibility::applyReportingQueryTimeout($db, 20);
ReportingQueryCancel::arm($db);

$auth = new Auth($db);
$auth->requireAuth();

$permission = $auth->getPermission();
if ($permission && !$permission->hasPermission(Permission::PERM_STATS_VIEW)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Permission denied']);
    exit;
}

$currentUser = $auth->getCurrentUser();
$userId = (int)($currentUser['id'] ?? 0);
$userTimezone = Formatter::normalizeTimezone(
    ($currentUser && isset($currentUser['timezone'])) ? (string)$currentUser['timezone'] : 'UTC'
);
// Long stats queries must not hold the session lock (blocks Campaigns / other tabs).
$auth->releaseSessionLock();

if (connection_aborted()) {
    exit;
}

@set_time_limit(25);

$action = trim((string)($_GET['action'] ?? 'summary'));
$campaignEntity = new Campaign($db);

try {
    $scope = CampaignStatsMultiScope::fromRequest($_GET, $campaignEntity);
} catch (\InvalidArgumentException $e) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
    exit;
}

$campaignIds = $scope['ids'];
$isMulti = $scope['is_multi'];
$campaignId = $campaignIds[0];
$campaignRow = null;

foreach ($campaignIds as $cid) {
    $row = $campaignEntity->getById($cid);
    if ($row === null) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'Campaign not found: ' . $cid]);
        exit;
    }
    if ($cid === $campaignId) {
        $campaignRow = $row;
    }
}

$today = Formatter::getTodayInTimezone($userTimezone);
$dateFrom = trim((string)($_GET['date_from'] ?? $today));
$dateTo = trim((string)($_GET['date_to'] ?? $today));
$filters = CampaignStatsQueryFilters::fromRequest($_GET);

try {
    $service = new CampaignStatsV2Service($db);
    $multiService = $isMulti ? new CampaignStatsMultiService($db) : null;

    $cacheParts = [
        'campaign_id' => $isMulti ? 0 : $campaignId,
        'campaign_ids' => $isMulti ? implode(',', $campaignIds) : (string) $campaignId,
        'campaign_ids_all' => !empty($scope['is_all']) ? 1 : 0,
        'date_from' => $dateFrom,
        'date_to' => $dateTo,
        'timezone' => $userTimezone,
        'action' => $action,
        'traffic_source_id' => $filters->trafficSourceId,
        'offer_id' => $filters->offerId,
        'landing_page_id' => $filters->landingPageId,
        'token_param' => $filters->tokenParam,
        'token_value' => $filters->tokenValue,
        // Match list/dashboard: invalidate as soon as a new click lands
        'clicks_freshness' => StatsResponseCache::clicksFreshnessToken($db),
    ];

    switch ($action) {
        case 'summary':
            $cacheKey = CampaignStatsResponseCache::makeKey($userId, 'summary', $cacheParts);
            $payload = CampaignStatsResponseCache::remember($cacheKey, static function () use ($service, $multiService, $isMulti, $campaignIds, $campaignId, $dateFrom, $dateTo, $userTimezone, $filters) {
                return ReportingConcurrencyGuard::run(
                    static function () use ($service, $multiService, $isMulti, $campaignIds, $campaignId, $dateFrom, $dateTo, $userTimezone, $filters) {
                        if ($isMulti && $multiService !== null) {
                            return $multiService->getSummary($campaignIds, $dateFrom, $dateTo, $userTimezone, $filters);
                        }

                        return $service->getSummary($campaignId, $dateFrom, $dateTo, $userTimezone, $filters);
                    }
                );
            }, StatsResponseCache::TTL_SUMMARY);
            echo json_encode(['ok' => true, 'data' => $payload]);
            break;

        case 'chart':
            $granularity = trim((string)($_GET['granularity'] ?? 'auto'));
            $cacheParts['granularity'] = $granularity;
            $cacheKey = CampaignStatsResponseCache::makeKey($userId, 'chart', $cacheParts);
            $payload = CampaignStatsResponseCache::remember($cacheKey, static function () use ($service, $multiService, $isMulti, $campaignIds, $campaignId, $dateFrom, $dateTo, $userTimezone, $granularity, $filters) {
                return ReportingConcurrencyGuard::run(
                    static function () use ($service, $multiService, $isMulti, $campaignIds, $campaignId, $dateFrom, $dateTo, $userTimezone, $granularity, $filters) {
                        if ($isMulti && $multiService !== null) {
                            return $multiService->getChart($campaignIds, $dateFrom, $dateTo, $userTimezone, $granularity, $filters);
                        }

                        return $service->getChart($campaignId, $dateFrom, $dateTo, $userTimezone, $granularity, $filters);
                    }
                );
            }, StatsResponseCache::TTL_CHART);
            echo json_encode(['ok' => true, 'data' => $payload]);
            break;

        case 'chart_insights':
            $cacheKey = CampaignStatsResponseCache::makeKey($userId, 'chart_insights', $cacheParts);
            $payload = CampaignStatsResponseCache::remember($cacheKey, static function () use ($service, $multiService, $isMulti, $campaignIds, $campaignId, $dateFrom, $dateTo, $userTimezone, $filters) {
                return ReportingConcurrencyGuard::run(
                    static function () use ($service, $multiService, $isMulti, $campaignIds, $campaignId, $dateFrom, $dateTo, $userTimezone, $filters) {
                        if ($isMulti && $multiService !== null) {
                            return $multiService->getChartInsights($campaignIds, $dateFrom, $dateTo, $userTimezone, $filters);
                        }

                        return $service->getChartInsights($campaignId, $dateFrom, $dateTo, $userTimezone, $filters);
                    }
                );
            }, StatsResponseCache::TTL_CHART);
            echo json_encode(['ok' => true, 'data' => $payload]);
            break;

        case 'dimensions':
            $cacheKey = CampaignStatsResponseCache::makeKey($userId, 'dimensions', [
                'campaign_id' => $isMulti ? 0 : $campaignId,
                'campaign_ids' => $isMulti ? implode(',', $campaignIds) : (string) $campaignId,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'timezone' => $userTimezone,
                'clicks_freshness' => StatsResponseCache::clicksFreshnessToken($db),
            ]);
            $payload = CampaignStatsResponseCache::remember($cacheKey, static function () use (
                $service,
                $multiService,
                $isMulti,
                $campaignIds,
                $campaignId,
                $dateFrom,
                $dateTo,
                $userTimezone
            ) {
                if ($isMulti && $multiService !== null) {
                    return $multiService->getDimensions($campaignIds);
                }

                return $service->getDimensions($campaignId, $dateFrom, $dateTo, $userTimezone);
            });
            echo json_encode(['ok' => true, 'data' => $payload]);
            break;

        case 'meta':
            $cacheKey = CampaignStatsResponseCache::makeKey($userId, 'meta', [
                'campaign_id' => $isMulti ? 0 : $campaignId,
                'campaign_ids' => $isMulti ? implode(',', $campaignIds) : (string) $campaignId,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'timezone' => $userTimezone,
                'clicks_freshness' => StatsResponseCache::clicksFreshnessToken($db),
            ]);
            $payload = CampaignStatsResponseCache::remember($cacheKey, static function () use (
                $service,
                $multiService,
                $isMulti,
                $campaignIds,
                $campaignId,
                $dateFrom,
                $dateTo,
                $userTimezone
            ) {
                if ($isMulti && $multiService !== null) {
                    return $multiService->getCampaignMeta($campaignIds, $dateFrom, $dateTo, $userTimezone);
                }

                return $service->getCampaignMeta($campaignId, $dateFrom, $dateTo, $userTimezone);
            });
            echo json_encode(['ok' => true, 'data' => $payload]);
            break;

        case 'token_values':
            if ($isMulti) {
                http_response_code(422);
                echo json_encode(['ok' => false, 'error' => 'Token filters are not available for multi-campaign reports']);
                break;
            }
            $tokenParam = trim((string)($_GET['token_param'] ?? ''));
            if ($tokenParam === '') {
                http_response_code(422);
                echo json_encode(['ok' => false, 'error' => 'token_param is required']);
                break;
            }
            $cacheKey = CampaignStatsResponseCache::makeKey($userId, 'token_values', [
                'campaign_id' => $campaignId,
                'date_from' => $dateFrom,
                'date_to' => $dateTo,
                'timezone' => $userTimezone,
                'token_param' => $tokenParam,
                'clicks_freshness' => StatsResponseCache::clicksFreshnessToken($db),
            ]);
            $payload = CampaignStatsResponseCache::remember($cacheKey, static function () use (
                $service,
                $campaignId,
                $dateFrom,
                $dateTo,
                $userTimezone,
                $tokenParam
            ) {
                return [
                    'token_param' => $tokenParam,
                    'values' => $service->getTokenFilterValues(
                        $campaignId,
                        $dateFrom,
                        $dateTo,
                        $userTimezone,
                        $tokenParam
                    ),
                ];
            });
            echo json_encode(['ok' => true, 'data' => $payload]);
            break;

        case 'breakdown':
            $dimensionsRaw = trim((string)($_GET['dimensions'] ?? ''));
            $dimensions = $dimensionsRaw !== '' ? array_map('trim', explode(',', $dimensionsRaw)) : [];
            $parentRaw = trim((string)($_GET['parent_path'] ?? ''));
            $parentPath = [];
            if ($parentRaw !== '') {
                $decoded = json_decode($parentRaw, true);
                if (is_array($decoded)) {
                    $parentPath = $decoded;
                }
            }
            $page = max(1, (int)($_GET['page'] ?? 1));
            $exportAll = (string)($_GET['export'] ?? '') === '1';
            $perPageMax = $exportAll ? CampaignStatsV2Service::MAX_BREAKDOWN_EXPORT_ROWS : 200;
            $perPage = max(1, min($perPageMax, (int)($_GET['per_page'] ?? ($exportAll ? $perPageMax : 25))));
            $sort = trim((string)($_GET['sort'] ?? 'clicks'));
            $order = trim((string)($_GET['order'] ?? 'desc'));
            $metaDelivery = (string)($_GET['meta_delivery'] ?? '') === '1';
            $layout = strtolower(trim((string)($_GET['layout'] ?? 'nested'))) === 'flat' ? 'flat' : 'nested';
            if ($layout === 'flat') {
                $parentPath = [];
            }
            if ($isMulti) {
                $metaDelivery = false;
            }
            if ($exportAll) {
                // One aggregation + full row set — allow slightly longer wall time (still lean/pre-agg).
                @set_time_limit(60);
                $page = 1;
            }

            $cacheParts['dimensions'] = $dimensions;
            $cacheParts['parent_path'] = $parentPath;
            $cacheParts['page'] = $page;
            $cacheParts['per_page'] = $perPage;
            $cacheParts['sort'] = $sort;
            $cacheParts['order'] = $order;
            $cacheParts['meta_delivery'] = $metaDelivery ? 1 : 0;
            $cacheParts['layout'] = $layout;
            $cacheParts['export'] = $exportAll ? 1 : 0;

            $cacheKey = CampaignStatsResponseCache::makeKey($userId, 'breakdown', $cacheParts);
            $payload = CampaignStatsResponseCache::remember($cacheKey, static function () use (
                $service,
                $multiService,
                $isMulti,
                $campaignIds,
                $campaignId,
                $dateFrom,
                $dateTo,
                $userTimezone,
                $dimensions,
                $parentPath,
                $page,
                $perPage,
                $sort,
                $order,
                $filters,
                $metaDelivery,
                $layout,
                $exportAll
            ) {
                return ReportingConcurrencyGuard::run(static function () use (
                    $service,
                    $multiService,
                    $isMulti,
                    $campaignIds,
                    $campaignId,
                    $dateFrom,
                    $dateTo,
                    $userTimezone,
                    $dimensions,
                    $parentPath,
                    $page,
                    $perPage,
                    $sort,
                    $order,
                    $filters,
                    $metaDelivery,
                    $layout,
                    $exportAll
                ) {
                    if ($isMulti && $multiService !== null) {
                        return $multiService->getBreakdown(
                            $campaignIds,
                            $dateFrom,
                            $dateTo,
                            $userTimezone,
                            $dimensions,
                            $parentPath,
                            $page,
                            $perPage,
                            $sort,
                            $order,
                            $filters,
                            $layout,
                            $exportAll
                        );
                    }

                    return $service->getBreakdown(
                        $campaignId,
                        $dateFrom,
                        $dateTo,
                        $userTimezone,
                        $dimensions,
                        $parentPath,
                        $page,
                        $perPage,
                        $sort,
                        $order,
                        $filters,
                        $metaDelivery,
                        $layout,
                        $exportAll
                    );
                });
            }, StatsResponseCache::TTL_BREAKDOWN);
            echo json_encode(['ok' => true, 'data' => $payload]);
            break;

        case 'funnel':
            if ($isMulti) {
                http_response_code(422);
                echo json_encode(['ok' => false, 'error' => 'Funnel report is only available for a single campaign']);
                break;
            }
            if (($campaignRow['flow_type'] ?? '') !== 'DeepFunnel') {
                http_response_code(422);
                echo json_encode(['ok' => false, 'error' => 'Funnel report is only available for Deep Funnel campaigns']);
                break;
            }
            $nodePrefix = trim((string) ($_GET['node'] ?? ''));
            $edgeKey = trim((string) ($_GET['edge'] ?? ''));
            $pathPage = max(1, (int) ($_GET['path_page'] ?? $_GET['page'] ?? 1));
            $pathPerPage = max(1, min(
                FunnelStatsService::MAX_PATH_PER_PAGE,
                (int) ($_GET['path_per_page'] ?? $_GET['per_page'] ?? FunnelStatsService::DEFAULT_PATH_PER_PAGE)
            ));
            $pathSort = trim((string) ($_GET['path_sort'] ?? $_GET['sort'] ?? 'revenue'));
            $pathOrder = trim((string) ($_GET['path_order'] ?? $_GET['order'] ?? 'desc'));
            $hideZeroPaths = !isset($_GET['hide_zero']) || (string) $_GET['hide_zero'] !== '0';
            $pathStatus = strtolower(trim((string) ($_GET['path_status'] ?? 'all')));
            if (!in_array($pathStatus, ['all', 'offer_reached', 'abandoned', 'converted'], true)) {
                $pathStatus = 'all';
            }
            $cacheParts['node'] = $nodePrefix;
            $cacheParts['edge'] = $edgeKey;
            $cacheParts['path_page'] = $pathPage;
            $cacheParts['path_per_page'] = $pathPerPage;
            $cacheParts['path_sort'] = $pathSort;
            $cacheParts['path_order'] = $pathOrder;
            $cacheParts['hide_zero'] = $hideZeroPaths ? 1 : 0;
            $cacheParts['path_status'] = $pathStatus;
            $cacheKey = CampaignStatsResponseCache::makeKey($userId, 'funnel', $cacheParts);
            $payload = CampaignStatsResponseCache::remember($cacheKey, static function () use (
                $db,
                $campaignId,
                $dateFrom,
                $dateTo,
                $nodePrefix,
                $edgeKey,
                $pathPage,
                $pathPerPage,
                $pathSort,
                $pathOrder,
                $hideZeroPaths,
                $pathStatus
            ) {
                return ReportingConcurrencyGuard::run(static function () use (
                    $db,
                    $campaignId,
                    $dateFrom,
                    $dateTo,
                    $nodePrefix,
                    $edgeKey,
                    $pathPage,
                    $pathPerPage,
                    $pathSort,
                    $pathOrder,
                    $hideZeroPaths,
                    $pathStatus
                ) {
                    $funnel = new FunnelStatsService($db);
                    return $funnel->getFunnelReport(
                        $campaignId,
                        $dateFrom,
                        $dateTo,
                        $nodePrefix !== '' ? $nodePrefix : null,
                        $edgeKey !== '' ? $edgeKey : null,
                        $pathPage,
                        $pathPerPage,
                        $pathSort,
                        $pathOrder,
                        $hideZeroPaths,
                        $pathStatus
                    );
                });
            }, StatsResponseCache::TTL_BREAKDOWN);
            echo json_encode(['ok' => true, 'data' => $payload]);
            break;

        default:
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'Unknown action']);
    }
} catch (ReportingBusyException $e) {
    http_response_code(503);
    header('Retry-After: 2');
    echo json_encode([
        'ok' => false,
        'busy' => true,
        'error' => 'Server is busy running other reports. Wait a moment and try again.',
    ]);
} catch (\InvalidArgumentException $e) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
} catch (\mysqli_sql_exception $e) {
    error_log('Campaign Stats V2 SQL error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Couldn’t load this report. Try again or change your filters.']);
} catch (\RuntimeException $e) {
    $msg = $e->getMessage();
    // Never leak raw SQL / driver errors to the browser.
    if (preg_match('/sql_mode|only_full_group_by|SQLSTATE|mysqli|GROUP BY clause|syntax error/i', $msg)) {
        error_log('Campaign Stats V2 runtime SQL-like error: ' . $msg);
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'Couldn’t load this report. Try again or change your filters.']);
    } else {
        http_response_code(422);
        echo json_encode(['ok' => false, 'error' => $msg]);
    }
} catch (\Throwable $e) {
    error_log('Campaign Stats V2 API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'An error occurred loading stats.']);
}
