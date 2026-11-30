<?php

declare(strict_types=1);

namespace SimpleKuma\Campaign;

use SimpleKuma\Entity\Campaign;
use SimpleKuma\Entity\TrafficSource;
use SimpleKuma\Release\TrafficSourceReleaseHelper;

/**
 * Parses campaign form POST data for create flows.
 * Logic mirrors views/campaigns.php save handler — keep in sync when fields change.
 */
class CampaignFormParser
{
    /**
     * @return array{
     *   data: array<string, mixed>,
     *   errors: array<string, string|array<int, string>>,
     *   custom_postback_ids: int[],
     *   slugs: array{slug: string[], slug_label: string[]}
     * }
     */
    public static function fromPost(
        array $post,
        Campaign $campaign,
        TrafficSource $trafficSource,
        bool $isCreate = true,
        ?array $origCampaign = null
    ): array {
        $rotation = self::parseRotation($post);
        $trafficSourceId = !empty($post['traffic_source_id']) && (int)$post['traffic_source_id'] > 0
            ? (int)$post['traffic_source_id']
            : null;

        $tsData = $trafficSourceId ? $trafficSource->getById($trafficSourceId) : null;
        $googleAdsIntegrationId = TrafficSourceReleaseHelper::resolveGoogleAdsIntegrationId(
            $tsData,
            $post['google_ads_integration_id'] ?? null
        );

        $data = [
            'name' => $post['name'] ?? '',
            'campaign_group_id' => !empty($post['campaign_group_id']) ? (int)$post['campaign_group_id'] : null,
            'traffic_source_id' => $trafficSourceId,
            'flow_type' => $post['flow_type'] ?? 'DTO',
            'rotation' => $rotation,
            'tracking_domain_id' => !empty($post['tracking_domain_id']) ? (int)$post['tracking_domain_id'] : null,
            'referrer_mode' => $post['referrer_mode'] ?? $post['cloaking_mode'] ?? '',
            'redirectless_tracking' => false,
            'edge_enabled' => !empty($post['edge_enabled']),
            'pass_through' => [],
            'facebook_capi_integration_id' => TrafficSourceReleaseHelper::resolveFacebookIntegrationId(
                $tsData,
                $post['facebook_capi_integration_id'] ?? null
            ),
            'facebook_marketing_integration_id' => TrafficSourceReleaseHelper::resolveFacebookIntegrationId(
                $tsData,
                $post['facebook_marketing_integration_id'] ?? null
            ),
            'facebook_marketing_ad_account_id' => TrafficSourceReleaseHelper::resolveFacebookIntegrationId(
                $tsData,
                $post['facebook_marketing_ad_account_id'] ?? null
            ),
            'facebook_marketing_campaign_id' => TrafficSourceReleaseHelper::resolveFacebookIntegrationId(
                $tsData,
                $post['facebook_marketing_campaign_id'] ?? null
            ),
            'google_ads_integration_id' => $googleAdsIntegrationId,
            'status' => $post['status'] ?? 'active',
            'default_cpc' => !empty($post['default_cpc']) ? (float)$post['default_cpc'] : null,
            'cost_model' => (($post['cost_model'] ?? 'cpc') === 'cpm') ? 'cpm' : 'cpc',
            'min_postback_payout' => self::parseMinPostbackPayoutFromPost($post),
            'allow_multiple_conversions' => !empty($post['allow_multiple_conversions']),
            'meta_capi_use_event_source_alias' => !empty($post['meta_capi_use_event_source_alias']),
            'meta_capi_event_source_url' => isset($post['meta_capi_event_source_url'])
                ? trim((string) $post['meta_capi_event_source_url']) : '',
            'fallback_offer_id' => !empty($post['fallback_offer_id']) ? (int)$post['fallback_offer_id'] : null,
            'tags' => !empty($post['tags']) ? trim((string)$post['tags']) : null,
            'traffic_source_postbacks' => self::parseTrafficSourcePostbacks($post, $trafficSourceId),
            'custom_tokens' => self::parseCustomTokens($post),
            'redirect_rules' => self::parseRedirectRules($post),
        ];
        $data = array_merge($data, InactiveRedirectParser::fromInput($post), \SimpleKuma\Tracking\BotRoute::fromInput($post), \SimpleKuma\Guard\GrizzlyGuardCampaign::fromInput($post));
        if (!$isCreate && $origCampaign && !empty($origCampaign['id'])) {
            $data['_editing_campaign_id'] = (int) $origCampaign['id'];
        }

        $errors = $campaign->validate($data);

        if (empty($errors)) {
            if ($trafficSourceId === null || $trafficSourceId === 0) {
                $errors['traffic_source_id'] = 'Please select a traffic source.';
            } elseif ($trafficSourceId > 0) {
                if (!$tsData || !TrafficSourceReleaseHelper::isSelectableForRelease($tsData)) {
                    $errors['traffic_source_id'] = 'Please select a traffic source (Bing is not available for campaigns yet).';
                }
            }
        }

        $whopLpError = self::validateWhopSingleLandingPage($tsData, (string) ($data['flow_type'] ?? ''), $rotation);
        if ($whopLpError !== null) {
            $errors['landing_pages'] = $whopLpError;
        }

        $customPostbackIds = !empty($post['custom_postback_ids']) && is_array($post['custom_postback_ids'])
            ? array_map('intval', $post['custom_postback_ids'])
            : [];

        return [
            'data' => $data,
            'errors' => $errors,
            'custom_postback_ids' => $customPostbackIds,
            'slugs' => [
                'slug' => !empty($post['slug']) && is_array($post['slug']) ? $post['slug'] : [],
                'slug_label' => !empty($post['slug_label']) && is_array($post['slug_label']) ? $post['slug_label'] : [],
            ],
        ];
    }

    /**
     * Parse JSON API body for campaign create/update.
     *
     * @return array{
     *   data: array<string, mixed>,
     *   errors: array<string, string|array<int, string>>,
     *   custom_postback_ids: int[],
     *   slugs: list<array{slug: string, slug_label: string}>
     * }
     */
    public static function fromArray(
        array $input,
        Campaign $campaign,
        TrafficSource $trafficSource,
        bool $isCreate = true,
        ?array $origCampaign = null
    ): array {
        $rotation = $input['rotation'] ?? [];
        if (!is_array($rotation)) {
            $rotation = [];
        }

        $trafficSourceId = !empty($input['traffic_source_id']) && (int)$input['traffic_source_id'] > 0
            ? (int)$input['traffic_source_id']
            : null;

        $tsData = $trafficSourceId ? $trafficSource->getById($trafficSourceId) : null;
        $googleAdsIntegrationId = TrafficSourceReleaseHelper::resolveGoogleAdsIntegrationId(
            $tsData,
            $input['google_ads_integration_id'] ?? null
        );

        $customTokens = $input['custom_tokens'] ?? [];
        if (!is_array($customTokens)) {
            $customTokens = [];
        }

        $redirectRules = $input['redirect_rules'] ?? [];
        if (!is_array($redirectRules)) {
            $redirectRules = [];
        }

        $data = [
            'name' => $input['name'] ?? '',
            'campaign_group_id' => !empty($input['campaign_group_id']) ? (int)$input['campaign_group_id'] : null,
            'traffic_source_id' => $trafficSourceId,
            'flow_type' => $input['flow_type'] ?? 'DTO',
            'rotation' => $rotation,
            'tracking_domain_id' => !empty($input['tracking_domain_id']) ? (int)$input['tracking_domain_id'] : null,
            'referrer_mode' => $input['referrer_mode'] ?? $input['cloaking_mode'] ?? '',
            'redirectless_tracking' => false,
            'edge_enabled' => !empty($input['edge_enabled']),
            'pass_through' => [],
            'facebook_capi_integration_id' => TrafficSourceReleaseHelper::resolveFacebookIntegrationId(
                $tsData,
                $input['facebook_capi_integration_id'] ?? null
            ),
            'facebook_marketing_integration_id' => TrafficSourceReleaseHelper::resolveFacebookIntegrationId(
                $tsData,
                $input['facebook_marketing_integration_id'] ?? null
            ),
            'facebook_marketing_ad_account_id' => TrafficSourceReleaseHelper::resolveFacebookIntegrationId(
                $tsData,
                $input['facebook_marketing_ad_account_id'] ?? null
            ),
            'facebook_marketing_campaign_id' => TrafficSourceReleaseHelper::resolveFacebookIntegrationId(
                $tsData,
                $input['facebook_marketing_campaign_id'] ?? null
            ),
            'google_ads_integration_id' => $googleAdsIntegrationId,
            'status' => $input['status'] ?? 'active',
            'default_cpc' => isset($input['default_cpc']) && $input['default_cpc'] !== '' && $input['default_cpc'] !== null
                ? (float)$input['default_cpc'] : null,
            'cost_model' => (($input['cost_model'] ?? 'cpc') === 'cpm') ? 'cpm' : 'cpc',
            'min_postback_payout' => self::parseMinPostbackPayoutFromArray($input),
            'allow_multiple_conversions' => !empty($input['allow_multiple_conversions']),
            'meta_capi_use_event_source_alias' => !empty($input['meta_capi_use_event_source_alias']),
            'meta_capi_event_source_url' => isset($input['meta_capi_event_source_url'])
                ? trim((string) $input['meta_capi_event_source_url']) : '',
            'fallback_offer_id' => !empty($input['fallback_offer_id']) ? (int)$input['fallback_offer_id'] : null,
            'tags' => !empty($input['tags']) ? trim((string)$input['tags']) : null,
            'traffic_source_postbacks' => is_array($input['traffic_source_postbacks'] ?? null)
                ? $input['traffic_source_postbacks'] : [],
            'custom_tokens' => $customTokens,
            'redirect_rules' => $redirectRules,
        ];
        $data = array_merge($data, InactiveRedirectParser::fromInput($input), \SimpleKuma\Tracking\BotRoute::fromInput($input), \SimpleKuma\Guard\GrizzlyGuardCampaign::fromInput($input));
        if (!$isCreate && $origCampaign && !empty($origCampaign['id'])) {
            $data['_editing_campaign_id'] = (int) $origCampaign['id'];
        }

        $errors = $campaign->validate($data);

        if (empty($errors)) {
            if ($trafficSourceId === null || $trafficSourceId === 0) {
                $errors['traffic_source_id'] = 'Please select a traffic source.';
            } elseif ($trafficSourceId > 0) {
                if (!$tsData || !TrafficSourceReleaseHelper::isSelectableForRelease($tsData)) {
                    $errors['traffic_source_id'] = 'Please select a traffic source (Bing is not available for campaigns yet).';
                }
            }
        }

        $whopLpError = self::validateWhopSingleLandingPage($tsData, (string) ($data['flow_type'] ?? ''), $rotation);
        if ($whopLpError !== null) {
            $errors['landing_pages'] = $whopLpError;
        }

        $customPostbackIds = [];
        if (!empty($input['custom_postback_ids']) && is_array($input['custom_postback_ids'])) {
            $customPostbackIds = array_map('intval', $input['custom_postback_ids']);
        }

        $slugs = [];
        if (!empty($input['slugs']) && is_array($input['slugs'])) {
            foreach ($input['slugs'] as $slugRow) {
                if (!is_array($slugRow)) {
                    continue;
                }
                $slug = trim((string)($slugRow['slug'] ?? ''));
                if ($slug === '') {
                    continue;
                }
                $slugs[] = [
                    'slug' => $slug,
                    'slug_label' => trim((string)($slugRow['slug_label'] ?? '')),
                ];
            }
        }

        return [
            'data' => $data,
            'errors' => $errors,
            'custom_postback_ids' => $customPostbackIds,
            'slugs' => $slugs,
        ];
    }

    /**
     * Whop Ads: exactly one enabled landing page (ad destination = that LP URL).
     * Returns an error message, or null when OK / not applicable.
     */
    private static function validateWhopSingleLandingPage(?array $tsData, string $flowType, array $rotation): ?string
    {
        if (!is_array($tsData) || trim((string) ($tsData['provider_key'] ?? '')) !== 'whop') {
            return null;
        }
        if (!in_array($flowType, ['LP', 'Split'], true)) {
            return null;
        }

        $lpRows = $flowType === 'LP'
            ? (is_array($rotation['landing_pages'] ?? null) ? $rotation['landing_pages'] : [])
            : (is_array($rotation['lp_path']['landing_pages'] ?? null) ? $rotation['lp_path']['landing_pages'] : []);

        $enabledWhopLps = [];
        foreach ($lpRows as $lpRow) {
            if (!empty($lpRow['enabled']) && !empty($lpRow['id'])) {
                $enabledWhopLps[] = (int) $lpRow['id'];
            }
        }

        if (count($enabledWhopLps) === 0) {
            return 'Whop Ads campaigns require exactly one landing page (the ad destination).';
        }
        if (count($enabledWhopLps) > 1) {
            return 'Whop Ads campaigns allow only one landing page. Remove extra LPs or switch traffic source.';
        }

        return null;
    }

    private static function parseMinPostbackPayoutFromArray(array $input): ?float
    {
        $raw = $input['min_postback_payout'] ?? null;
        if ($raw === null || $raw === '') {
            return null;
        }
        $val = (float)$raw;
        return $val >= 0 ? $val : null;
    }

    private static function parseRotation(array $post): array
    {
        $flowType = $post['flow_type'] ?? 'DTO';
        $offers = self::parseOffers($post);

        if ($flowType === 'DTO') {
            return $offers;
        }

        if ($flowType === 'LP') {
            $rotation = [
                'landing_pages' => [],
                'offers' => $offers,
            ];
            foreach ($post['lp_id'] ?? [] as $idx => $lpId) {
                if (!empty($lpId)) {
                    $lpEnabled = $post['lp_enabled'] ?? [];
                    $isEnabled = isset($lpEnabled[$idx]) && (
                        $lpEnabled[$idx] === '1' || $lpEnabled[$idx] === 1 || $lpEnabled[$idx] === 'true'
                    );
                    $rotation['landing_pages'][] = [
                        'type' => 'landing_page',
                        'id' => (int)$lpId,
                        'weight' => (int)(($post['lp_weight'] ?? [])[$idx] ?? 0),
                        'enabled' => $isEnabled,
                    ];
                }
            }
            return $rotation;
        }

        if ($flowType === 'Split') {
            $trafficToLP = (int)($post['split_traffic_to_lp'] ?? 50);
            $lpPathLPs = [];
            foreach ($post['lp_id'] ?? [] as $idx => $lpId) {
                if (!empty($lpId)) {
                    $lpEnabled = $post['lp_enabled'] ?? [];
                    $isEnabled = isset($lpEnabled[$idx]) && (
                        $lpEnabled[$idx] === '1' || $lpEnabled[$idx] === 1 || $lpEnabled[$idx] === 'true'
                    );
                    $lpPathLPs[] = [
                        'type' => 'landing_page',
                        'id' => (int)$lpId,
                        'weight' => (int)(($post['lp_weight'] ?? [])[$idx] ?? 0),
                        'enabled' => $isEnabled,
                    ];
                }
            }

            return [
                'split_traffic' => [
                    'lp_percent' => $trafficToLP,
                    'direct_percent' => 100 - $trafficToLP,
                ],
                'lp_path' => [
                    'landing_pages' => $lpPathLPs,
                    'offers' => $offers,
                ],
                'direct_path' => [
                    'offers' => $offers,
                ],
            ];
        }

        if ($flowType === 'DeepFunnel') {
            return self::parseDeepFunnelRotation($post, $offers);
        }

        return $offers;
    }

    /**
     * Deep Funnel: levels from deep_funnel_json (addon UI) + unified offers with slots + opaque link_keys.
     *
     * @param list<array<string,mixed>> $offers
     * @return array{deep_funnel: array{levels: list<array>, offers: list<array>, links?: list<array{from: string, to: string}>}}
     */
    public static function parseDeepFunnelRotation(array $post, array $offers): array
    {
        $usedKeys = [];
        $levels = [];
        $raw = $post['deep_funnel_json'] ?? '';
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded) && isset($decoded['levels']) && is_array($decoded['levels'])) {
                foreach (array_values($decoded['levels']) as $levelIdx => $level) {
                    if ($levelIdx >= 5) {
                        break;
                    }
                    $items = [];
                    foreach (array_values($level['items'] ?? []) as $itemIdx => $item) {
                        if ($itemIdx >= 5 || !is_array($item)) {
                            break;
                        }
                        $id = (int) ($item['id'] ?? 0);
                        if ($id < 1) {
                            continue;
                        }
                        $slot = isset($item['slot']) ? (int) $item['slot'] : ($itemIdx + 1);
                        $slot = max(1, min(5, $slot));
                        $linkKey = self::uniqueDeepFunnelLinkKey(
                            isset($item['link_key']) ? (string) $item['link_key'] : null,
                            $usedKeys
                        );
                        $items[] = [
                            'type' => 'landing_page',
                            'id' => $id,
                            'weight' => (int) ($item['weight'] ?? 0),
                            'slot' => $slot,
                            'link_key' => $linkKey,
                            'enabled' => !isset($item['enabled']) || $item['enabled'] !== false,
                        ];
                    }
                    if ($items !== []) {
                        $levelKey = self::uniqueDeepFunnelLinkKey(
                            isset($level['level_key']) ? (string) $level['level_key'] : null,
                            $usedKeys
                        );
                        $levels[] = [
                            'level_key' => $levelKey,
                            'items' => $items,
                        ];
                    }
                }
            }
        }

        // Offer link_keys may also be posted inside deep_funnel_json.offers
        $jsonOffers = [];
        if (is_string($raw) && $raw !== '') {
            $decoded = json_decode($raw, true);
            if (is_array($decoded) && isset($decoded['offers']) && is_array($decoded['offers'])) {
                foreach ($decoded['offers'] as $jo) {
                    if (!is_array($jo)) {
                        continue;
                    }
                    $oid = (int) ($jo['id'] ?? 0);
                    if ($oid > 0 && !empty($jo['link_key'])) {
                        $jsonOffers[$oid] = (string) $jo['link_key'];
                    }
                }
            }
        }

        $offersWithSlots = [];
        foreach (array_values($offers) as $idx => $offer) {
            $offer['slot'] = isset($offer['slot']) ? (int) $offer['slot'] : ($idx + 1);
            $oid = (int) ($offer['id'] ?? 0);
            $fromJson = $oid > 0 && isset($jsonOffers[$oid]) ? $jsonOffers[$oid] : null;
            $fromOffer = isset($offer['link_key']) ? (string) $offer['link_key'] : null;
            $offer['link_key'] = self::uniqueDeepFunnelLinkKey($fromJson ?? $fromOffer, $usedKeys);
            $offersWithSlots[] = $offer;
        }

        $deepFunnel = [
            'levels' => $levels,
            'offers' => $offersWithSlots,
        ];
        $links = self::parseDeepFunnelLinks($raw, $levels, $offersWithSlots);
        if ($links !== []) {
            $deepFunnel['links'] = $links;
        }

        return [
            'deep_funnel' => $deepFunnel,
        ];
    }

    /**
     * Editor arrows. Hop tracking does not read these; it follows the pasted snippet.
     *
     * @param list<array<string, mixed>> $levels
     * @param list<array<string, mixed>> $offers
     * @return list<array{from: string, to: string}>
     */
    private static function parseDeepFunnelLinks(mixed $raw, array $levels, array $offers): array
    {
        if (!is_string($raw) || $raw === '') {
            return [];
        }
        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !isset($decoded['links']) || !is_array($decoded['links'])) {
            return [];
        }

        $fromOk = [];
        $destOk = ['offer_rotate' => true];
        foreach ($levels as $level) {
            $levelKey = (string) ($level['level_key'] ?? '');
            if ($levelKey !== '') {
                $destOk['level:' . $levelKey] = true;
            }
            foreach ($level['items'] ?? [] as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $key = (string) ($item['link_key'] ?? '');
                if ($key !== '' && (int) ($item['id'] ?? 0) > 0) {
                    $fromOk[$key] = true;
                    $destOk['lp:' . $key] = true;
                }
            }
        }
        foreach ($offers as $offer) {
            if (!is_array($offer) || ($offer['enabled'] ?? true) === false) {
                continue;
            }
            $key = (string) ($offer['link_key'] ?? '');
            if ($key !== '') {
                $destOk['offer:' . $key] = true;
            }
        }

        $links = [];
        $seen = [];
        foreach ($decoded['links'] as $link) {
            if (!is_array($link) || count($links) >= 50) {
                continue;
            }
            $from = strtolower(trim((string) ($link['from'] ?? '')));
            $to = trim((string) ($link['to'] ?? ''));
            if (!isset($fromOk[$from]) || !isset($destOk[$to])) {
                continue;
            }
            $id = $from . '>' . $to;
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $links[] = ['from' => $from, 'to' => $to];
        }

        return $links;
    }

    /**
     * @param array<string, true> $usedKeys
     */
    private static function uniqueDeepFunnelLinkKey(?string $preferred, array &$usedKeys): string
    {
        $key = \SimpleKuma\Tracking\FunnelRotation::normalizeLinkKey($preferred);
        $guard = 0;
        while (isset($usedKeys[$key]) && $guard < 20) {
            $key = \SimpleKuma\Tracking\FunnelRotation::generateLinkKey();
            $guard++;
        }
        $usedKeys[$key] = true;
        return $key;
    }

    private static function parseOffers(array $post): array
    {
        $offers = [];
        $offerIds = $post['offer_id'] ?? [];
        $offerWeights = $post['offer_weight'] ?? [];
        $offerEnabled = $post['offer_enabled'] ?? [];

        if (!is_array($offerIds)) {
            return $offers;
        }

        foreach ($offerIds as $idx => $offerId) {
            $offerId = trim((string)$offerId);
            if ($offerId === '') {
                continue;
            }
            $isEnabled = isset($offerEnabled[$idx]) && (
                $offerEnabled[$idx] === '1' ||
                $offerEnabled[$idx] === 1 ||
                $offerEnabled[$idx] === 'true' ||
                $offerEnabled[$idx] === true
            );
            $slotRaw = ($post['offer_slot'] ?? [])[$idx] ?? null;
            $slot = $slotRaw !== null && $slotRaw !== '' ? (int) $slotRaw : (count($offers) + 1);
            $offers[] = [
                'type' => 'offer',
                'id' => (int)$offerId,
                'weight' => (int)($offerWeights[$idx] ?? 0),
                'slot' => max(1, min(5, $slot > 0 ? $slot : (count($offers) + 1))),
                'enabled' => $isEnabled,
            ];
        }

        return $offers;
    }

    private static function parseTrafficSourcePostbacks(array $post, ?int $trafficSourceId): array
    {
        $trafficSourcePostbacks = [];
        if ($trafficSourceId !== null && $trafficSourceId > 0) {
            return $trafficSourcePostbacks;
        }

        $tsPostbackConfigs = $post['traffic_source_postbacks'] ?? [];
        foreach ($tsPostbackConfigs as $tsId => $config) {
            $tsId = (int)$tsId;
            if ($tsId <= 0) {
                continue;
            }
            $tsPostbackConfig = [
                'facebook_capi_integration_id' => !empty($config['facebook_capi_integration_id'])
                    ? (int)$config['facebook_capi_integration_id'] : null,
                'google_ads_integration_id' => !empty($config['google_ads_integration_id'])
                    ? (int)$config['google_ads_integration_id'] : null,
            ];
            if ($tsPostbackConfig['facebook_capi_integration_id'] || $tsPostbackConfig['google_ads_integration_id']) {
                $trafficSourcePostbacks[$tsId] = $tsPostbackConfig;
            }
        }

        return $trafficSourcePostbacks;
    }

    private static function parseCustomTokens(array $post): array
    {
        $customTokens = [];
        $tokenNames = $post['custom_token_name'] ?? [];
        $tokenParameters = $post['custom_token_parameter'] ?? [];
        $tokenPlaceholders = $post['custom_token_placeholder'] ?? [];

        foreach ($tokenNames as $idx => $tokenName) {
            $parameter = trim($tokenParameters[$idx] ?? '');
            $placeholder = trim($tokenPlaceholders[$idx] ?? '');
            if ($parameter === '') {
                continue;
            }
            $passToLpKey = 'custom_token_pass_to_lp_' . $idx;
            $passToOfferKey = 'custom_token_pass_to_offer_' . $idx;
            $passToLp = isset($post[$passToLpKey]) && is_array($post[$passToLpKey]) && !empty($post[$passToLpKey][0]);
            $passToOffer = isset($post[$passToOfferKey]) && is_array($post[$passToOfferKey]) && !empty($post[$passToOfferKey][0]);

            $customTokens[] = [
                'name' => trim((string)$tokenName),
                'parameter' => $parameter,
                'placeholder' => $placeholder,
                'pass_to_lp' => $passToLp,
                'pass_to_offer' => $passToOffer,
            ];
        }

        return $customTokens;
    }

    private static function parseRedirectRules(array $post): array
    {
        $redirectRules = [];
        $ruleTokens = $post['redirect_rule_token'] ?? [];
        $ruleOperators = $post['redirect_rule_operator'] ?? [];
        $ruleValues = $post['redirect_rule_value'] ?? [];
        $ruleUrls = $post['redirect_rule_url'] ?? [];
        $ruleCaseSensitive = $post['redirect_rule_case_sensitive'] ?? [];

        foreach ($ruleTokens as $idx => $tokenIdentifier) {
            if (empty($tokenIdentifier) || empty($ruleOperators[$idx]) || empty($ruleValues[$idx]) || empty($ruleUrls[$idx])) {
                continue;
            }

            $tokenParts = explode(':', (string)$tokenIdentifier, 3);
            $tokenName = '';
            if (count($tokenParts) === 2) {
                $tokenName = $tokenParts[1];
            } elseif (count($tokenParts) === 3) {
                $tokenName = $tokenParts[2];
            } else {
                $tokenName = (string)$tokenIdentifier;
            }

            $executeOn = [];
            $executeOnKey = 'redirect_rule_execute_on_' . $idx;
            if (isset($post[$executeOnKey]) && is_array($post[$executeOnKey])) {
                $executeOn = $post[$executeOnKey];
            }
            if (empty($executeOn)) {
                continue;
            }

            $tokenSource = '';
            if (count($tokenParts) === 2) {
                $tokenSource = $tokenParts[0];
            } elseif (count($tokenParts) === 3) {
                $tokenSource = $tokenParts[0] . ':' . $tokenParts[1];
            }

            $redirectRules[] = [
                'token_name' => trim($tokenName),
                'token_source' => $tokenSource,
                'operator' => trim((string)$ruleOperators[$idx]),
                'value' => trim((string)$ruleValues[$idx]),
                'case_sensitive' => !empty($ruleCaseSensitive[$idx]),
                'redirect_url' => trim((string)$ruleUrls[$idx]),
                'execute_on' => $executeOn,
            ];
        }

        return $redirectRules;
    }

    private static function parseMinPostbackPayoutFromPost(array $post): ?float
    {
        $raw = $post['min_postback_payout'] ?? null;
        if ($raw === null || $raw === '') {
            return null;
        }
        $val = (float)$raw;
        return $val >= 0 ? $val : null;
    }
}
