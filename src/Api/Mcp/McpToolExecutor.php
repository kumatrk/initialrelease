<?php

declare(strict_types=1);

namespace SimpleKuma\Api\Mcp;

use mysqli;
use SimpleKuma\Api\ApiAuthContext;
use SimpleKuma\Api\Controllers\BaseController;
use SimpleKuma\Api\Services\CampaignTrackingLinkService;
use SimpleKuma\Auth\Permission;
use SimpleKuma\Entity\Campaign;
use SimpleKuma\Entity\CampaignGroup;
use SimpleKuma\Entity\CampaignSlug;
use SimpleKuma\Entity\CustomPostback;
use SimpleKuma\Entity\LandingPage;
use SimpleKuma\Entity\Network;
use SimpleKuma\Entity\Offer;
use SimpleKuma\Entity\TrackingDomain;
use SimpleKuma\Entity\TrafficSource;
use SimpleKuma\Release\TrafficSourceReleaseHelper;
use SimpleKuma\Stats\CampaignStatsBreakdownService;
use SimpleKuma\Stats\CampaignStatsService;
use SimpleKuma\Stats\ClicksQueryService;
use SimpleKuma\Stats\ConversionsQueryService;
use SimpleKuma\Utils\Formatter;

/**
 * Executes curated MCP tools against existing entities/services (in-process).
 */
final class McpToolExecutor
{
    private const MAX_PAGE = 50;

    public function __construct(
        private readonly mysqli $db,
        private readonly ApiAuthContext $ctx
    ) {
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>|list<mixed>
     */
    public function call(string $name, array $args): array
    {
        return match ($name) {
            'get_catalog' => $this->getCatalog(),
            'list_campaigns' => $this->listCampaigns(),
            'get_campaign' => $this->getCampaign($args),
            'get_tracking_link' => $this->getTrackingLink($args),
            'get_campaign_stats' => $this->getCampaignStats($args),
            'get_campaign_breakdown' => $this->getCampaignBreakdown($args),
            'list_clicks' => $this->listClicks($args),
            'list_conversions' => $this->listConversions($args),
            'set_campaign_status' => $this->setCampaignStatus($args),
            default => throw new McpException('Unknown tool: ' . $name, 400, 'unknown_tool', true),
        };
    }

    /** @return array<string, mixed> */
    private function getCatalog(): array
    {
        McpAuth::requirePerm($this->ctx, Permission::PERM_CAMPAIGN_VIEW);

        $trafficSource = new TrafficSource($this->db);
        $offer = new Offer($this->db);
        $landingPage = new LandingPage($this->db);
        $network = new Network($this->db);
        $campaignGroup = new CampaignGroup($this->db);
        $trackingDomain = new TrackingDomain($this->db);

        $trafficSources = [];
        foreach ($trafficSource->getAll() as $ts) {
            if (!TrafficSourceReleaseHelper::isSelectableForRelease($ts)) {
                continue;
            }
            $tokens = $ts['tokens'] ?? [];
            if (is_string($tokens)) {
                $tokens = json_decode($tokens, true) ?? [];
            }
            $trafficSources[] = [
                'id' => (int) $ts['id'],
                'name' => $ts['name'],
                'cost_param_key' => $ts['cost_param_key'] ?? null,
                'cost_tracking_method' => $ts['cost_tracking_method'] ?? 'manual_token',
                'tokens' => $tokens,
            ];
        }

        $offers = [];
        foreach ($offer->getAll() as $row) {
            $formatted = BaseController::formatOffer($row);
            $formatted['is_available_for_rotation'] = $offer->isAvailableForRotation($row);
            $offers[] = $formatted;
        }

        $groups = [];
        foreach ($campaignGroup->getAll() as $g) {
            $groups[] = ['id' => (int) $g['id'], 'name' => $g['name']];
        }

        $domains = [];
        foreach ($trackingDomain->getAll() as $d) {
            $status = $d['status'] ?? '';
            if (in_array($status, ['verified', 'verified_manual'], true)) {
                $domains[] = [
                    'id' => (int) $d['id'],
                    'domain' => $d['domain'],
                    'url' => $d['url'] ?? null,
                ];
            }
        }

        return [
            'traffic_sources' => $trafficSources,
            'offers' => $offers,
            'landing_pages' => array_map(
                static fn (array $row): array => BaseController::formatLandingPage($row),
                $landingPage->getAll()
            ),
            'networks' => array_map(
                static fn (array $row): array => BaseController::formatNetwork($row),
                $network->getAll()
            ),
            'campaign_groups' => $groups,
            'tracking_domains' => $domains,
        ];
    }

    /** @return list<array<string, mixed>> */
    private function listCampaigns(): array
    {
        McpAuth::requirePerm($this->ctx, Permission::PERM_CAMPAIGN_VIEW);
        $entity = new Campaign($this->db);
        $slugEntity = new CampaignSlug($this->db);
        $rows = [];
        foreach ($entity->getAll() as $row) {
            $rows[] = $this->formatCampaign($row, $slugEntity->getByCampaignId((int) $row['id']));
        }

        return $rows;
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function getCampaign(array $args): array
    {
        McpAuth::requirePerm($this->ctx, Permission::PERM_CAMPAIGN_VIEW);
        $id = $this->requireId($args, 'campaign_id');
        $entity = new Campaign($this->db);
        $row = $entity->getById($id);
        if (!$row) {
            throw new McpException('Campaign not found', 404, 'not_found', true);
        }
        $slugEntity = new CampaignSlug($this->db);
        $postbackEntity = new CustomPostback($this->db);
        $postbackIds = array_map(
            static fn (array $p): int => (int) $p['id'],
            $postbackEntity->getForCampaign($id)
        );
        $formatted = $this->formatCampaign($row, $slugEntity->getByCampaignId($id), $postbackIds);
        $formatted['tracking'] = (new CampaignTrackingLinkService())->buildForCampaign(
            $row,
            new TrafficSource($this->db)
        );

        return $formatted;
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function getTrackingLink(array $args): array
    {
        McpAuth::requirePerm($this->ctx, Permission::PERM_CAMPAIGN_VIEW);
        $id = $this->requireId($args, 'campaign_id');
        $row = (new Campaign($this->db))->getById($id);
        if (!$row) {
            throw new McpException('Campaign not found', 404, 'not_found', true);
        }
        $slug = isset($args['slug']) ? trim((string) $args['slug']) : '';
        $tsEntity = new TrafficSource($this->db);

        return (new CampaignTrackingLinkService())->buildForCampaign(
            $row,
            $tsEntity,
            $slug !== '' ? $slug : null
        );
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function getCampaignStats(array $args): array
    {
        McpAuth::requirePerm($this->ctx, Permission::PERM_STATS_VIEW);
        $id = $this->requireId($args, 'campaign_id');
        [$from, $to, $timezone] = $this->dateRange($args);
        $rows = (new CampaignStatsService($this->db))->getCampaignStats($id, $from, $to, $timezone);
        if ($rows === []) {
            throw new McpException('Campaign not found or no data', 404, 'not_found', true);
        }

        return $rows[0];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function getCampaignBreakdown(array $args): array
    {
        McpAuth::requirePerm($this->ctx, Permission::PERM_STATS_VIEW);
        $id = $this->requireId($args, 'campaign_id');
        $groupBy = trim((string) ($args['group_by'] ?? ''));
        if ($groupBy === '') {
            throw new McpException('group_by is required', 422, 'validation_failed', true);
        }
        [$from, $to, $timezone] = $this->dateRange($args);
        $page = max(1, (int) ($args['page'] ?? 1));
        $perPage = min(self::MAX_PAGE, max(1, (int) ($args['per_page'] ?? 25)));

        try {
            $result = (new CampaignStatsBreakdownService($this->db))->getGroupedStats(
                $id,
                $groupBy,
                $from,
                $to,
                $timezone,
                $page,
                $perPage,
                'clicks',
                'desc'
            );
        } catch (\InvalidArgumentException $e) {
            throw new McpException($e->getMessage(), 422, 'validation_failed', true);
        }

        return [
            'rows' => $result['rows'] ?? [],
            'total' => $result['total'] ?? 0,
            'totals' => $result['totals'] ?? null,
            'page' => $page,
            'per_page' => $perPage,
            'group_by' => $groupBy,
            'campaign_id' => $id,
            'date_from' => $from,
            'date_to' => $to,
            'timezone' => $timezone,
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function listClicks(array $args): array
    {
        McpAuth::requirePerm($this->ctx, Permission::PERM_VISITOR_LOG_VIEW);
        [$from, $to, $timezone] = $this->dateRange($args);
        $page = max(1, (int) ($args['page'] ?? 1));
        $perPage = min(self::MAX_PAGE, max(1, (int) ($args['per_page'] ?? 25)));
        $campaignId = isset($args['campaign_id']) ? (int) $args['campaign_id'] : null;
        if ($campaignId !== null && $campaignId < 1) {
            $campaignId = null;
        }
        $result = (new ClicksQueryService($this->db))->listClicks(
            $campaignId,
            $from,
            $to,
            $timezone,
            $page,
            $perPage
        );

        return [
            'rows' => $result['rows'] ?? [],
            'total' => $result['total'] ?? 0,
            'page' => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function listConversions(array $args): array
    {
        McpAuth::requirePerm($this->ctx, Permission::PERM_VISITOR_LOG_VIEW);
        [$from, $to, $timezone] = $this->dateRange($args);
        $page = max(1, (int) ($args['page'] ?? 1));
        $perPage = min(self::MAX_PAGE, max(1, (int) ($args['per_page'] ?? 25)));
        $campaignId = isset($args['campaign_id']) ? (int) $args['campaign_id'] : null;
        if ($campaignId !== null && $campaignId < 1) {
            $campaignId = null;
        }
        $result = (new ConversionsQueryService($this->db))->listConversions(
            $campaignId,
            $from,
            $to,
            $timezone,
            $page,
            $perPage
        );

        return [
            'rows' => $result['rows'] ?? [],
            'total' => $result['total'] ?? 0,
            'page' => $page,
            'per_page' => $perPage,
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function setCampaignStatus(array $args): array
    {
        McpAuth::requirePerm($this->ctx, Permission::PERM_CAMPAIGN_EDIT);
        $id = $this->requireId($args, 'campaign_id');
        $status = (string) ($args['status'] ?? '');
        if (!in_array($status, ['active', 'paused', 'archived'], true)) {
            throw new McpException('Status must be active, paused, or archived', 422, 'validation_failed', true);
        }
        $entity = new Campaign($this->db);
        $orig = $entity->getById($id);
        if (!$orig) {
            throw new McpException('Campaign not found', 404, 'not_found', true);
        }
        $entity->update($id, array_merge($orig, [
            'status' => $status,
            'rotation' => $orig['rotation_json'] ?? [],
            'custom_tokens' => $orig['custom_tokens_json'] ?? [],
            'redirect_rules' => $orig['redirect_rules_json'] ?? [],
        ]));
        $row = $entity->getById($id);

        return [
            'id' => $id,
            'status' => $row['status'] ?? $status,
            'name' => $row['name'] ?? ($orig['name'] ?? null),
        ];
    }

    /**
     * @param array<string, mixed> $args
     * @return array{0: string, 1: string, 2: string}
     */
    private function dateRange(array $args): array
    {
        $timezone = (string) ($args['timezone'] ?? ($this->ctx->user['timezone'] ?? 'UTC'));
        if ($timezone === '') {
            $timezone = 'UTC';
        }
        $today = Formatter::getTodayInTimezone($timezone);
        $from = trim((string) ($args['from'] ?? $today));
        $to = trim((string) ($args['to'] ?? $today));
        if ($from === '') {
            $from = $today;
        }
        if ($to === '') {
            $to = $today;
        }

        return [$from, $to, $timezone];
    }

    /** @param array<string, mixed> $args */
    private function requireId(array $args, string $key): int
    {
        $id = (int) ($args[$key] ?? 0);
        if ($id < 1) {
            throw new McpException("{$key} is required", 422, 'validation_failed', true);
        }

        return $id;
    }

    /**
     * @param array<string, mixed> $row
     * @param list<array<string, mixed>> $slugs
     * @param list<int> $customPostbackIds
     * @return array<string, mixed>
     */
    private function formatCampaign(array $row, array $slugs = [], array $customPostbackIds = []): array
    {
        return [
            'id' => (int) $row['id'],
            'campaign_key' => $row['campaign_key'] ?? null,
            'name' => $row['name'],
            'status' => $row['status'],
            'flow_type' => $row['flow_type'],
            'traffic_source_id' => isset($row['traffic_source_id']) ? (int) $row['traffic_source_id'] : null,
            'traffic_source_name' => $row['traffic_source_name'] ?? null,
            'campaign_group_id' => isset($row['campaign_group_id']) ? (int) $row['campaign_group_id'] : null,
            'edge_enabled' => !empty($row['edge_enabled']),
            'rotation' => $row['rotation_json'] ?? [],
            'custom_tokens' => $row['custom_tokens_json'] ?? [],
            'redirect_rules' => $row['redirect_rules_json'] ?? [],
            'custom_postback_ids' => $customPostbackIds,
            'slugs' => array_map(static fn (array $s): array => [
                'id' => (int) $s['id'],
                'slug' => $s['slug'],
                'slug_label' => $s['slug_label'] ?? '',
            ], $slugs),
            'created_at' => $row['created_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
        ];
    }
}
