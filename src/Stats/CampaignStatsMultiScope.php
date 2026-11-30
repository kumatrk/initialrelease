<?php

declare(strict_types=1);

namespace SimpleKuma\Stats;

use SimpleKuma\Entity\Campaign;

/**
 * Parse / normalize multi-campaign scope for Hermes V2.
 * Exactly one ID stays on the single-campaign path; 2+ or all uses multi.
 */
final class CampaignStatsMultiScope
{
    public const MAX_CAMPAIGNS = 250;

    /**
     * @return array{ids: list<int>, is_multi: bool, is_all: bool}
     */
    public static function fromRequest(array $get, Campaign $campaignEntity): array
    {
        $rawIds = trim((string) ($get['campaign_ids'] ?? ''));
        $singleId = isset($get['campaign_id']) ? (int) $get['campaign_id'] : 0;
        $isAll = strcasecmp($rawIds, 'all') === 0;

        if ($isAll) {
            $all = $campaignEntity->getAll();
            $ids = [];
            foreach ($all as $row) {
                $id = (int) ($row['id'] ?? 0);
                if ($id > 0) {
                    $ids[] = $id;
                }
            }
            $ids = array_values(array_unique($ids));
            sort($ids);
            if (count($ids) > self::MAX_CAMPAIGNS) {
                throw new \InvalidArgumentException(
                    'Too many campaigns for a combined report (max ' . self::MAX_CAMPAIGNS
                    . '). Narrow the selection instead of All.'
                );
            }
            if ($ids === []) {
                throw new \InvalidArgumentException('No campaigns available for combined stats.');
            }

            return [
                'ids' => $ids,
                'is_multi' => count($ids) > 1,
                'is_all' => true,
            ];
        }

        $ids = [];
        if ($rawIds !== '') {
            foreach (explode(',', $rawIds) as $part) {
                $id = (int) trim($part);
                if ($id > 0) {
                    $ids[] = $id;
                }
            }
        }
        if ($ids === [] && $singleId > 0) {
            $ids = [$singleId];
        }
        $ids = array_values(array_unique($ids));
        sort($ids);

        if ($ids === []) {
            throw new \InvalidArgumentException('campaign_id or campaign_ids is required');
        }
        if (count($ids) > self::MAX_CAMPAIGNS) {
            throw new \InvalidArgumentException(
                'Too many campaigns selected (max ' . self::MAX_CAMPAIGNS . ').'
            );
        }

        return [
            'ids' => $ids,
            'is_multi' => count($ids) > 1,
            'is_all' => false,
        ];
    }
}
