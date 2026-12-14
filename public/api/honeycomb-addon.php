<?php

declare(strict_types=1);

/**
 * Generic Honeycomb addon JSON API (and optional binary download).
 *
 * GET/POST /api/honeycomb-addon.php?slug={addon-slug}&action={action}
 *
 * Addons register AddonHttpHandler via HoneycombKernel::addHttpHandler().
 * Handlers may return _download meta to stream a file instead of JSON:
 *   ['_download' => true, 'path' => '/abs/file', 'filename' => 'name.zip', 'content_type' => '...']
 */

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../config/config.php';

use SimpleKuma\Auth\ApiAuth;
use SimpleKuma\Auth\Auth;
use SimpleKuma\Auth\Csrf;
use SimpleKuma\Auth\Permission;
use SimpleKuma\Honeycomb\AddonLoader;

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$db = new mysqli(DB_HOST, DB_USER, DB_PASSWORD, DB_NAME);
if ($db->connect_error) {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Database connection failed']);
    exit;
}

$auth = new Auth($db);
ApiAuth::requireAnyPermission($auth, [
    Permission::PERM_CAMPAIGN_EDIT,
    Permission::PERM_SETTINGS_EDIT,
    Permission::PERM_UPDATE_MANAGE,
]);

$slug = strtolower(trim((string) ($_GET['slug'] ?? '')));
$action = strtolower(trim((string) ($_GET['action'] ?? 'status')));

if ($slug === '' || preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) !== 1) {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(400);
    echo json_encode(['success' => false, 'error' => 'Missing or invalid slug.']);
    exit;
}

$body = [];
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method === 'POST' || $method === 'PUT' || $method === 'PATCH') {
    if (!Csrf::validate()) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(403);
        echo json_encode(['success' => false, 'error' => Csrf::invalidRequestMessage()]);
        exit;
    }
    $raw = file_get_contents('php://input');
    if (is_string($raw) && $raw !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $body = $decoded;
        }
    }
    if ($body === [] && is_array($_POST) && $_POST !== []) {
        $body = $_POST;
    }
    // Multipart file metadata for handlers that accept uploads via http_api
    if (!empty($_FILES) && is_array($_FILES)) {
        $body['_files'] = $_FILES;
    }
}

try {
    $loader = new AddonLoader($db);
    $enabled = false;
    foreach ($loader->describeInstalled() as $row) {
        if (($row['slug'] ?? '') === $slug && ($row['status'] ?? '') === 'enabled' && !empty($row['valid'])) {
            $enabled = true;
            break;
        }
    }
    if (!$enabled) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(404);
        echo json_encode(['success' => false, 'error' => 'Honeycomb addon is not enabled: ' . $slug]);
        exit;
    }

    $handler = $loader->kernel()->httpHandler($slug);
    if ($handler === null) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(404);
        echo json_encode([
            'success' => false,
            'error' => 'Addon does not expose an HTTP API (missing http_api handler).',
        ]);
        exit;
    }

    /** @var array<string, mixed> $query */
    $query = $_GET;
    $result = $handler->handle($action, $query, $body);
    if (!is_array($result)) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(500);
        echo json_encode(['success' => false, 'error' => 'Handler returned an invalid payload.']);
        exit;
    }

    // Binary download path (streams a local file under storage/ or geoip/)
    if (!empty($result['_download'])) {
        $path = (string) ($result['path'] ?? '');
        $filename = (string) ($result['filename'] ?? 'download.bin');
        $contentType = (string) ($result['content_type'] ?? 'application/octet-stream');
        $real = $path !== '' && is_file($path) ? realpath($path) : false;
        $root = realpath(dirname(__DIR__, 2));
        $allowed = false;
        if ($real !== false && $root !== false) {
            $norm = str_replace('\\', '/', $real);
            $rootNorm = str_replace('\\', '/', $root);
            foreach (['/storage/', '/geoip/', '/honeycomb/'] as $seg) {
                if (str_starts_with($norm, $rootNorm . $seg) || $norm === $rootNorm . rtrim($seg, '/')) {
                    $allowed = true;
                    break;
                }
            }
            // Also allow files directly under storage without trailing nuance
            if (!$allowed && str_starts_with($norm, $rootNorm . '/storage')) {
                $allowed = true;
            }
        }
        if (!$allowed || $real === false) {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code(404);
            echo json_encode(['success' => false, 'error' => 'Download file not found or not allowed.']);
            exit;
        }
        $safeName = preg_replace('/[^A-Za-z0-9._-]+/', '_', $filename) ?: 'download.bin';
        header('Content-Type: ' . $contentType);
        header('Content-Length: ' . (string) filesize($real));
        header('Content-Disposition: attachment; filename="' . $safeName . '"');
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: no-store');
        readfile($real);
        exit;
    }

    header('Content-Type: application/json; charset=utf-8');

    $status = 200;
    if (isset($result['_http_status'])) {
        $status = (int) $result['_http_status'];
        unset($result['_http_status']);
    }
    $errorText = '';
    if (isset($result['error']) && is_string($result['error']) && $result['error'] !== '') {
        $errorText = $result['error'];
    } elseif (($result['success'] ?? true) === false && isset($result['message']) && is_string($result['message'])) {
        $errorText = $result['message'];
    }
    if ($errorText !== '' || $status >= 400) {
        \SimpleKuma\Support\ApiFailureLog::record(
            $db,
            'honeycomb',
            $action,
            $status >= 400 ? $status : null,
            $errorText !== '' ? $errorText : 'Addon request failed.',
            $slug
        );
    }
    http_response_code($status > 0 ? $status : 200);
    echo json_encode($result);
} catch (Throwable $e) {
    header('Content-Type: application/json; charset=utf-8');
    error_log('honeycomb-addon: ' . $e->getMessage());
    \SimpleKuma\Support\ApiFailureLog::record($db, 'honeycomb', $action, 500, $e->getMessage(), $slug);
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => 'Addon request failed.']);
}
