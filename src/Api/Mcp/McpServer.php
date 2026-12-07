<?php

declare(strict_types=1);

namespace SimpleKuma\Api\Mcp;

use mysqli;
use SimpleKuma\Api\ApiAuthContext;
use SimpleKuma\Api\Request;
use SimpleKuma\Update\UpdateChecker;

/**
 * Minimal MCP Streamable HTTP JSON-RPC handler (no mcp/sdk dependency).
 *
 * Supports initialize, tools/list, tools/call, prompts/list, prompts/get, ping.
 * DELETE tools are intentionally omitted.
 */
final class McpServer
{
    private const PROTOCOL = '2024-11-05';

    public function __construct(private readonly mysqli $db)
    {
    }

    public function handle(Request $request): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
            header('Access-Control-Allow-Origin: *');
            header('Access-Control-Allow-Methods: POST, GET, DELETE, OPTIONS');
            header('Access-Control-Allow-Headers: Authorization, Content-Type, Accept, Mcp-Session-Id, MCP-Protocol-Version');
            http_response_code(204);
            return;
        }

        $method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

        // Session teardown (Streamable HTTP); no server-side session store required for v1.
        if ($method === 'DELETE') {
            http_response_code(200);
            header('Content-Type: application/json; charset=utf-8');
            echo '{}';
            return;
        }

        if ($method === 'GET') {
            // SSE stream not required for request/response tools; clients use POST.
            http_response_code(405);
            header('Content-Type: application/json; charset=utf-8');
            header('Allow: POST, OPTIONS, DELETE');
            echo json_encode([
                'error' => [
                    'code' => 'method_not_allowed',
                    'message' => 'Kuma MCP uses POST JSON-RPC on this endpoint (Streamable HTTP without SSE).',
                ],
            ], JSON_UNESCAPED_SLASHES);
            return;
        }

        if ($method !== 'POST') {
            http_response_code(405);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => ['code' => 'method_not_allowed', 'message' => 'POST required']]);
            return;
        }

        try {
            $ctx = McpAuth::authenticate($this->db, $request);
        } catch (McpException $e) {
            $this->sendHttpError($e);
            return;
        }

        $raw = file_get_contents('php://input');
        $payload = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        if (!is_array($payload)) {
            $this->sendJsonRpcError(null, -32700, 'Parse error');
            return;
        }

        // Batch not required for v1 — process first object only if list.
        if (array_is_list($payload) && isset($payload[0]) && is_array($payload[0])) {
            $payload = $payload[0];
        }

        $rpcMethod = (string) ($payload['method'] ?? '');
        $id = $payload['id'] ?? null;
        $params = isset($payload['params']) && is_array($payload['params']) ? $payload['params'] : [];

        // Notifications have no id — acknowledge with 202 / empty.
        if ($id === null && str_starts_with($rpcMethod, 'notifications/')) {
            http_response_code(202);
            return;
        }

        try {
            $result = $this->dispatchRpc($ctx, $rpcMethod, $params);
            $this->sendJsonRpcResult($id, $result);
        } catch (McpException $e) {
            if ($e->isToolError() && $rpcMethod === 'tools/call') {
                $this->sendJsonRpcResult($id, [
                    'content' => [[
                        'type' => 'text',
                        'text' => json_encode([
                            'error' => $e->errorCode(),
                            'message' => $e->getMessage(),
                        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                    ]],
                    'isError' => true,
                ]);
                return;
            }
            $this->sendJsonRpcError($id, -32000, $e->getMessage(), [
                'http_status' => $e->httpStatus(),
                'code' => $e->errorCode(),
            ]);
        } catch (\Throwable $e) {
            error_log('MCP error: ' . $e->getMessage());
            $this->sendJsonRpcError($id, -32603, 'Internal error');
        }
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>|\stdClass|list<mixed>
     */
    private function dispatchRpc(ApiAuthContext $ctx, string $method, array $params): array|\stdClass
    {
        return match ($method) {
            'initialize' => [
                'protocolVersion' => self::PROTOCOL,
                'capabilities' => [
                    'tools' => new \stdClass(),
                    'prompts' => new \stdClass(),
                ],
                'serverInfo' => [
                    'name' => 'kuma',
                    'version' => $this->appVersion(),
                ],
                'instructions' => 'Kuma MCP uses the same Bearer API keys and permissions as REST /api/v1. Prefer curated tools over inventing REST paths. DELETE is not available via MCP.',
            ],
            'ping' => new \stdClass(),
            'tools/list' => [
                'tools' => McpToolRegistry::tools(),
            ],
            'tools/call' => $this->toolsCall($ctx, $params),
            'prompts/list' => [
                'prompts' => McpToolRegistry::prompts($this->apiBaseUrl()),
            ],
            'prompts/get' => $this->promptsGet($params),
            default => throw new McpException('Method not found: ' . $method, 404, 'method_not_found'),
        };
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function toolsCall(ApiAuthContext $ctx, array $params): array
    {
        $name = trim((string) ($params['name'] ?? ''));
        $args = isset($params['arguments']) && is_array($params['arguments']) ? $params['arguments'] : [];
        if ($name === '') {
            throw new McpException('Tool name is required', 422, 'validation_failed', true);
        }

        $data = (new McpToolExecutor($this->db, $ctx))->call($name, $args);
        $text = json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($text === false) {
            throw new McpException('Failed to encode tool result', 500, 'encode_failed', true);
        }

        // Cap agent context: truncate extremely large payloads.
        if (strlen($text) > 200000) {
            $text = substr($text, 0, 200000) . '…[truncated]';
        }

        return [
            'content' => [[
                'type' => 'text',
                'text' => $text,
            ]],
            'structuredContent' => $data,
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function promptsGet(array $params): array
    {
        $name = trim((string) ($params['name'] ?? ''));
        $base = $this->apiBaseUrl();
        foreach (\SimpleKuma\Api\ApiAgentPrompts::all($base) as $prompt) {
            if ((string) ($prompt['id'] ?? '') === $name) {
                $body = (string) ($prompt['prompt'] ?? $prompt['body'] ?? $prompt['text'] ?? '');
                if ($body === '' && isset($prompt['content'])) {
                    $body = is_string($prompt['content']) ? $prompt['content'] : json_encode($prompt['content']);
                }

                return [
                    'description' => (string) ($prompt['label'] ?? $name),
                    'messages' => [[
                        'role' => 'user',
                        'content' => [
                            'type' => 'text',
                            'text' => $body !== '' ? $body : json_encode($prompt, JSON_UNESCAPED_SLASHES),
                        ],
                    ]],
                ];
            }
        }

        throw new McpException('Unknown prompt: ' . $name, 404, 'not_found');
    }

    private function appVersion(): string
    {
        try {
            return (new UpdateChecker($this->db))->getCurrentVersion();
        } catch (\Throwable $e) {
            return 'unknown';
        }
    }

    private function apiBaseUrl(): string
    {
        $base = defined('APP_BASE_URL') ? rtrim((string) APP_BASE_URL, '/') : '';

        return $base . '/api/v1';
    }

    private function sendHttpError(McpException $e): void
    {
        if (!headers_sent()) {
            http_response_code($e->httpStatus());
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
        }
        echo json_encode([
            'error' => [
                'code' => $e->errorCode(),
                'message' => $e->getMessage(),
            ],
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** @param mixed $id */
    private function sendJsonRpcResult($id, mixed $result): void
    {
        if (!headers_sent()) {
            http_response_code(200);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
            header('MCP-Protocol-Version: ' . self::PROTOCOL);
        }
        echo json_encode([
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => $result,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /** @param mixed $id @param array<string, mixed>|null $data */
    private function sendJsonRpcError($id, int $code, string $message, ?array $data = null): void
    {
        if (!headers_sent()) {
            http_response_code(200);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
        }
        $error = ['code' => $code, 'message' => $message];
        if ($data !== null) {
            $error['data'] = $data;
        }
        echo json_encode([
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => $error,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
