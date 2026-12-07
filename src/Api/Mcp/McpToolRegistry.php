<?php

declare(strict_types=1);

namespace SimpleKuma\Api\Mcp;

/**
 * Curated MCP tools (not a 1:1 OpenAPI dump). v1 omits DELETE.
 */
final class McpToolRegistry
{
    /**
     * @return list<array{name: string, description: string, inputSchema: array<string, mixed>}>
     */
    public static function tools(): array
    {
        return [
            [
                'name' => 'get_catalog',
                'description' => 'Bootstrap catalog: traffic sources, offers, landing pages, networks, campaign groups, verified tracking domains.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => (object) [],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'list_campaigns',
                'description' => 'List campaigns with status, flow type, traffic source, and slugs.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => (object) [],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'get_campaign',
                'description' => 'Get one campaign by id, including rotation/tokens/redirect rules and tracking URL.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'campaign_id' => ['type' => 'integer', 'minimum' => 1],
                    ],
                    'required' => ['campaign_id'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'get_tracking_link',
                'description' => 'Build the campaign tracking URL (with traffic-source token placeholders).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'campaign_id' => ['type' => 'integer', 'minimum' => 1],
                        'slug' => ['type' => 'string', 'description' => 'Optional slug path segment'],
                    ],
                    'required' => ['campaign_id'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'get_campaign_stats',
                'description' => 'Campaign KPI summary for a date range (clicks, conversions, cost, revenue, profit, ROI). Uses the same services as REST /stats.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'campaign_id' => ['type' => 'integer', 'minimum' => 1],
                        'from' => ['type' => 'string', 'description' => 'YYYY-MM-DD (defaults to today in user timezone)'],
                        'to' => ['type' => 'string', 'description' => 'YYYY-MM-DD'],
                        'timezone' => ['type' => 'string'],
                    ],
                    'required' => ['campaign_id'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'get_campaign_breakdown',
                'description' => 'Campaign stats grouped by one dimension (e.g. date, offer, country, zoneid). Separate from summary because shape differs.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'campaign_id' => ['type' => 'integer', 'minimum' => 1],
                        'group_by' => ['type' => 'string'],
                        'from' => ['type' => 'string'],
                        'to' => ['type' => 'string'],
                        'timezone' => ['type' => 'string'],
                        'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
                        'page' => ['type' => 'integer', 'minimum' => 1],
                    ],
                    'required' => ['campaign_id', 'group_by'],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'list_clicks',
                'description' => 'Visitor/click log for a date range. Default per_page 25 (max 50) for agent context.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'campaign_id' => ['type' => 'integer', 'minimum' => 1],
                        'from' => ['type' => 'string'],
                        'to' => ['type' => 'string'],
                        'timezone' => ['type' => 'string'],
                        'page' => ['type' => 'integer', 'minimum' => 1],
                        'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
                    ],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'list_conversions',
                'description' => 'Conversion log for a date range. Default per_page 25 (max 50).',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'campaign_id' => ['type' => 'integer', 'minimum' => 1],
                        'from' => ['type' => 'string'],
                        'to' => ['type' => 'string'],
                        'timezone' => ['type' => 'string'],
                        'page' => ['type' => 'integer', 'minimum' => 1],
                        'per_page' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50],
                    ],
                    'additionalProperties' => false,
                ],
            ],
            [
                'name' => 'set_campaign_status',
                'description' => 'Set campaign status to active, paused, or archived. Requires campaign edit permission. DELETE is not available via MCP.',
                'inputSchema' => [
                    'type' => 'object',
                    'properties' => [
                        'campaign_id' => ['type' => 'integer', 'minimum' => 1],
                        'status' => ['type' => 'string', 'enum' => ['active', 'paused', 'archived']],
                    ],
                    'required' => ['campaign_id', 'status'],
                    'additionalProperties' => false,
                ],
            ],
        ];
    }

    /**
     * @return list<array{name: string, description: string, arguments: list<array<string, mixed>>}>
     */
    public static function prompts(string $baseUrl): array
    {
        $out = [];
        foreach (\SimpleKuma\Api\ApiAgentPrompts::all($baseUrl) as $prompt) {
            $out[] = [
                'name' => (string) ($prompt['id'] ?? 'prompt'),
                'description' => (string) ($prompt['label'] ?? $prompt['id'] ?? 'Kuma agent prompt'),
                'arguments' => [],
            ];
        }

        return $out;
    }
}
