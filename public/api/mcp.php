<?php

declare(strict_types=1);

/**
 * Kuma MCP Streamable HTTP endpoint.
 * Same Bearer API keys as /api/v1. Curated tools only (no DELETE).
 */

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../src/bootstrap_web_paths.php';

use SimpleKuma\Api\Mcp\McpServer;
use SimpleKuma\Api\Request;
use SimpleKuma\Database\DbTimezone;

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

header('X-Robots-Tag: noindex, nofollow', true);

try {
    $db = new mysqli(DB_HOST, DB_USER, DB_PASSWORD, DB_NAME);
    DbTimezone::init($db);

    $request = new Request();
    (new McpServer($db))->handle($request);
} catch (Throwable $e) {
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
    }
    error_log('api/mcp.php: ' . $e->getMessage());
    echo json_encode([
        'error' => [
            'code' => 'server_error',
            'message' => defined('DEBUG_MODE') && DEBUG_MODE
                ? $e->getMessage()
                : 'Internal server error',
        ],
    ], JSON_UNESCAPED_SLASHES);
}
