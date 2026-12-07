<?php

declare(strict_types=1);

/**
 * Authenticated FX rate fetch / refresh (offer form button + optional full refresh).
 * Outbound call is allowlisted and does not identify this install to the provider.
 */

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../src/bootstrap_web_paths.php';

use SimpleKuma\Auth\Auth;
use SimpleKuma\Auth\Csrf;
use SimpleKuma\Auth\Permission;
use SimpleKuma\Tracking\ConversionRevenue;
use SimpleKuma\Tracking\FxRateService;

header('Content-Type: application/json; charset=utf-8');
header('X-Robots-Tag: noindex, nofollow', true);
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

$db = new mysqli(DB_HOST, DB_USER, DB_PASSWORD, DB_NAME);
if ($db->connect_error) {
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'Database unavailable']);
    exit;
}

$auth = new Auth($db);
$auth->requireAuth();

if (!Csrf::validate()) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Invalid CSRF token']);
    exit;
}

$permission = $auth->getPermission();
$legacyNoRoles = empty($_SESSION['role_ids'] ?? [])
    && Auth::allowsLegacyNoRolesFallback();
$canManage = \SimpleKuma\Auth\SingleAdminMode::isEnabled()
    || $legacyNoRoles
    || ($permission && (
        $permission->hasPermission(Permission::PERM_OFFER_MANAGE)
        || $permission->hasPermission(Permission::PERM_SETTINGS_EDIT)
    ));
if (!$canManage) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Forbidden']);
    exit;
}

// Simple per-session throttle (before releasing the session lock).
$throttleKey = 'fx_rate_fetch_at';
$now = time();
$last = (int) ($_SESSION[$throttleKey] ?? 0);
if ($last > 0 && ($now - $last) < 3) {
    http_response_code(429);
    echo json_encode(['ok' => false, 'error' => 'Please wait a moment before fetching rates again.']);
    exit;
}
$_SESSION[$throttleKey] = $now;

$auth->releaseSessionLock();

$action = trim((string) ($_POST['action'] ?? 'fetch_one'));
$service = new FxRateService($db);

try {
    if ($action === 'refresh_all') {
        @set_time_limit(30);
        $result = $service->refresh(null, true);
        echo json_encode([
            'ok' => true,
            'date' => $result['date'],
            'rates' => $result['rates'],
            'synced_offers' => $result['synced_offers'],
        ]);
        exit;
    }

    // Default: fetch_one — update cache for one currency and return rate_to_usd.
    $currency = ConversionRevenue::normalizeCurrency((string) ($_POST['currency'] ?? ''));
    if ($currency === null || ConversionRevenue::isUsd($currency)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Pick a non-USD payout currency first.']);
        exit;
    }
    if (!in_array($currency, ConversionRevenue::COMMON_CURRENCIES, true)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Currency is not in the supported list.']);
        exit;
    }

    @set_time_limit(20);
    $result = $service->refresh([$currency], false);
    $rate = $result['rates'][$currency] ?? null;
    if ($rate === null) {
        http_response_code(502);
        echo json_encode(['ok' => false, 'error' => 'No rate available for that currency right now.']);
        exit;
    }

    echo json_encode([
        'ok' => true,
        'currency' => $currency,
        'rate_to_usd' => $rate,
        'date' => $result['date'],
        // Hint for the form: this value came from auto fetch (not a typed override).
        'fx_rate_manual' => 0,
    ]);
} catch (Throwable $e) {
    // Do not leak provider URLs / internals to the browser.
    error_log('api-fx-rate: ' . $e->getMessage());
    http_response_code(502);
    echo json_encode(['ok' => false, 'error' => 'Could not refresh exchange rates. Try again later.']);
}
