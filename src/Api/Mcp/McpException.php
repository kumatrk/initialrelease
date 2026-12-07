<?php

declare(strict_types=1);

namespace SimpleKuma\Api\Mcp;

use Exception;

/**
 * Non-exiting error for MCP JSON-RPC / HTTP handling.
 */
final class McpException extends Exception
{
    public function __construct(
        string $message,
        private readonly int $httpStatus = 400,
        private readonly string $errorCode = 'error',
        private readonly bool $isToolError = false
    ) {
        parent::__construct($message);
    }

    public function httpStatus(): int
    {
        return $this->httpStatus;
    }

    public function errorCode(): string
    {
        return $this->errorCode;
    }

    public function isToolError(): bool
    {
        return $this->isToolError;
    }
}
