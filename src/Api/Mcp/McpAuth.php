<?php

declare(strict_types=1);

namespace SimpleKuma\Api\Mcp;

use mysqli;
use SimpleKuma\Api\ApiAuthContext;
use SimpleKuma\Api\Middleware\ApiRateLimiter;
use SimpleKuma\Api\Request;
use SimpleKuma\Entity\ApiKey;

/**
 * Bearer API key auth for MCP — same keys/permissions as REST, no Response::exit.
 */
final class McpAuth
{
    public static function authenticate(mysqli $db, Request $request): ApiAuthContext
    {
        $token = $request->bearerToken();
        if ($token === null || $token === '') {
            throw new McpException('Unauthorized - Bearer API key required', 401, 'unauthorized');
        }

        $apiKeyEntity = new ApiKey($db);
        $auth = $apiKeyEntity->authenticate($token);
        if ($auth === null) {
            throw new McpException('Unauthorized - Invalid or revoked API key', 401, 'unauthorized');
        }

        $context = ApiAuthContext::fromUserId($db, $auth['user_id'], $auth['api_key_id']);
        if ($context === null) {
            throw new McpException('Unauthorized - API key user not found or inactive', 401, 'unauthorized');
        }

        if (!ApiRateLimiter::allow($db, $auth['api_key_id'])) {
            throw new McpException('Rate limit exceeded. Max 120 requests per minute.', 429, 'rate_limit');
        }

        return $context;
    }

    public static function requirePerm(ApiAuthContext $ctx, string $permission): void
    {
        if (!$ctx->hasPermission($permission)) {
            throw new McpException('Forbidden - Insufficient permissions', 403, 'forbidden', true);
        }
    }
}
