<?php

declare(strict_types=1);

namespace SimpleKuma\Api;

/**
 * Safety net when /api/mcp falls through to the admin front controller.
 */
final class ApiMcpFrontDispatch
{
    public static function isMcpUri(string $requestUri): bool
    {
        $path = parse_url($requestUri, PHP_URL_PATH);
        if (!is_string($path) || $path === '') {
            return false;
        }

        return preg_match('~(?:^|/)api/mcp(?:/|$)~', $path) === 1;
    }

    public static function dispatchIfNeeded(string $mcpPhpPath): void
    {
        $requestUri = $_SERVER['REQUEST_URI'] ?? '';
        if (!is_string($requestUri) || !self::isMcpUri($requestUri)) {
            return;
        }

        if (!is_file($mcpPhpPath)) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'error' => [
                    'code' => 'mcp_missing',
                    'message' => 'MCP front controller is missing',
                ],
            ], JSON_UNESCAPED_SLASHES);
            exit;
        }

        require $mcpPhpPath;
        exit;
    }
}
