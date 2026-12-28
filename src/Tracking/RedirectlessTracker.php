<?php

declare(strict_types=1);

namespace SimpleKuma\Tracking;

use mysqli;
use SimpleKuma\Database\SchemaProbe;
use SimpleKuma\Settings\SettingsManager;
use SimpleKuma\Stats\CampaignStatsExpressions;
use SimpleKuma\Stats\StatsExclusionFlag;
use SimpleKuma\Support\AppDebugLog;

/**
 * Redirectless Tracker
 * Handles tracking when traffic goes directly to landing pages (no redirect)
 */
class RedirectlessTracker
{
    use AppDebugLog;

    private mysqli $db;
    private ?SettingsManager $settings = null;

    public function __construct(mysqli $db)
    {
        $this->db = $db;
        $this->settings = new SettingsManager($db);
    }

    /**
     * Track redirectless click
     * @param int $campaignId Campaign ID
     * @param int $landingPageId Landing page ID
     * @param array $params Tracking parameters (GET/POST)
     * @param string|null $failureReason Optional; when track returns null, set to the reason (campaign_not_found, campaign_not_active, lp_not_in_rotation)
     * @param array{mode: string, url: string|null}|null $botRoute Set when this visit is routed off the live destination
     * @return string|null Returns the click_id if successful, null otherwise
     */
    public function track(int $campaignId, int $landingPageId, array $params, ?string &$failureReason = null, ?array &$botRoute = null): ?string
    {
        // Load campaign
        $campaign = $this->getCampaign($campaignId);

        if (!$campaign) {
            $failureReason = 'campaign_not_found';
            return null;
        }

        if ($campaign['status'] !== 'active') {
            $failureReason = 'campaign_not_active';
            return null;
        }

        // Reuse redirect-stamped click_id before LP-rotation checks (visit already recorded).
        // Still report the bot/proxy decision so a later hit can leave for the safe URL.
        $existingClick = $this->resolveExistingClick($campaignId, $landingPageId, $params);
        if ($existingClick !== null) {
            $botRoute = BotRoute::decision($campaign, BotRoute::visitFromClick($existingClick));
            return (string) $existingClick['click_id'];
        }

        // Verify landing page is in campaign rotation
        if (!$this->verifyLandingPage($campaign, $landingPageId)) {
            $failureReason = 'lp_not_in_rotation';
            return null;
        }

        // Remove tracking parameters from params (c=, l=)
        $trackingParams = $params;
        unset($trackingParams['c'], $trackingParams['l'], $trackingParams['click_id'], $trackingParams['format']);

        // Get slug_id if slug parameter is provided
        $slugId = null;
        if (isset($trackingParams['slug']) && !empty($trackingParams['slug'])) {
            $slug = trim($trackingParams['slug']);
            $slugId = $this->getSlugId($slug, $campaignId);
            // Remove slug from tracking params (it's not a tracking parameter)
            unset($trackingParams['slug']);
        }

        // Detect traffic source from Tf parameter or use campaign default
        $detectedTrafficSourceId = $this->detectTrafficSource($campaign, $trackingParams);
        
        // Debug logging
        $this->debugLog("RedirectlessTracker: campaign_id=$campaignId, slug_id=" . ($slugId ?? 'NULL') . ", detected_traffic_source_id=" . ($detectedTrafficSourceId ?? 'NULL') . ", Tf_param=" . ($trackingParams['Tf'] ?? 'not set') . ", campaign_default_ts_id=" . ($campaign['traffic_source_id'] ?? 'NULL'));

        // Generate unique click ID
        $clickId = ClickId::generate();

        // Capture cost
        $cost = $this->captureCost($campaign, $trackingParams, $detectedTrafficSourceId);

        // Store click in database. The landing page is already open; the route
        // tells the caller to leave it (safe URL) or to keep the offer hop closed.
        $visit = $this->storeClick($campaignId, $clickId, $trackingParams, $cost, $campaign, $landingPageId, $detectedTrafficSourceId, $slugId);
        $botRoute = BotRoute::decision($campaign, $visit);

        return $clickId;
    }

    /**
     * Get detailed failure reason for debugging (does not perform tracking)
     * @return array Diagnostic info: campaign_found, campaign_status, flow_type, lp_in_rotation, lp_ids_in_rotation, error
     */
    public function getTrackDiagnostics(int $campaignId, int $landingPageId): array
    {
        $campaign = $this->getCampaign($campaignId);
        if (!$campaign) {
            return [
                'campaign_found' => false,
                'campaign_status' => null,
                'flow_type' => null,
                'lp_in_rotation' => false,
                'lp_ids_in_rotation' => [],
                'error' => 'Campaign not found'
            ];
        }
        $rotation = json_decode($campaign['rotation_json'] ?? '[]', true) ?: [];
        $lpIds = [];
        if ($campaign['flow_type'] === 'LP' && isset($rotation['landing_pages'])) {
            foreach ($rotation['landing_pages'] as $lp) {
                if (isset($lp['id'])) {
                    $lpIds[] = (int)$lp['id'];
                }
            }
        } elseif ($campaign['flow_type'] === 'Split' && isset($rotation['lp_path']['landing_pages'])) {
            foreach ($rotation['lp_path']['landing_pages'] as $lp) {
                if (isset($lp['id'])) {
                    $lpIds[] = (int)$lp['id'];
                }
            }
        }
        $lpInRotation = in_array($landingPageId, $lpIds, true);
        $status = $campaign['status'] ?? null;
        $flowType = $campaign['flow_type'] ?? null;

        if ($status !== 'active') {
            return [
                'campaign_found' => true,
                'campaign_status' => $status,
                'flow_type' => $flowType,
                'lp_in_rotation' => $lpInRotation,
                'lp_ids_in_rotation' => $lpIds,
                'error' => 'Campaign not active (status: ' . ($status ?? 'null') . ')'
            ];
        }
        if (!$lpInRotation) {
            return [
                'campaign_found' => true,
                'campaign_status' => $status,
                'flow_type' => $flowType,
                'lp_in_rotation' => false,
                'lp_ids_in_rotation' => $lpIds,
                'error' => 'Landing page ' . $landingPageId . ' not in rotation. LPs in rotation: ' . implode(', ', $lpIds)
            ];
        }
        return [
            'campaign_found' => true,
            'campaign_status' => $status,
            'flow_type' => $flowType,
            'lp_in_rotation' => true,
            'lp_ids_in_rotation' => $lpIds,
            'error' => null
        ];
    }

    /**
     * Get campaign by ID
     */
    private function getCampaign(int $id): ?array
    {
        $stmt = $this->db->prepare("SELECT * FROM campaigns WHERE id = ?");
        if (!$stmt) {
            error_log("RedirectlessTracker::getCampaign prepare failed: " . $this->db->error);
            return null;
        }
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result->fetch_assoc();

        if ($row) {
            // Decode JSON fields
            $row['custom_tokens_json'] = $row['custom_tokens_json'] ? json_decode($row['custom_tokens_json'], true) : [];
            $row['redirect_rules_json'] = $row['redirect_rules_json'] ? json_decode($row['redirect_rules_json'], true) : [];
        }

        return $row ?: null;
    }

    /**
     * Verify landing page is in campaign rotation
     */
    private function verifyLandingPage(array $campaign, int $landingPageId): bool
    {
        $rotation = json_decode($campaign['rotation_json'] ?? '[]', true) ?: [];
        
        if ($campaign['flow_type'] === 'LP' && isset($rotation['landing_pages'])) {
            foreach ($rotation['landing_pages'] as $lp) {
                if (isset($lp['id']) && (int)$lp['id'] === $landingPageId) {
                    return true;
                }
            }
        } elseif ($campaign['flow_type'] === 'Split' && isset($rotation['lp_path']['landing_pages'])) {
            foreach ($rotation['lp_path']['landing_pages'] as $lp) {
                if (isset($lp['id']) && (int)$lp['id'] === $landingPageId) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * If request already carries a redirect click_id for this campaign (+ LP when set), reuse it.
     * Unknown / wrong-campaign IDs return null so a new click is created as usual.
     *
     * @param array<string, mixed> $params
     */
    private function resolveExistingClickId(int $campaignId, int $landingPageId, array $params): ?string
    {
        $row = $this->resolveExistingClick($campaignId, $landingPageId, $params);

        return $row === null ? null : (string) $row['click_id'];
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, mixed>|null
     */
    private function resolveExistingClick(int $campaignId, int $landingPageId, array $params): ?array
    {
        $raw = $params['click_id'] ?? '';
        if (!is_string($raw) && !is_numeric($raw)) {
            return null;
        }
        $clickId = trim((string)$raw);
        if ($clickId === '' || strlen($clickId) > 64) {
            return null;
        }

        $stmt = $this->db->prepare(
            'SELECT click_id, landing_page_id, connection_type, extra_json FROM clicks WHERE click_id = ? AND campaign_id = ? LIMIT 1'
        );
        if (!$stmt) {
            $stmt = $this->db->prepare(
                'SELECT click_id, landing_page_id, extra_json FROM clicks WHERE click_id = ? AND campaign_id = ? LIMIT 1'
            );
        }
        if (!$stmt) {
            error_log('RedirectlessTracker::resolveExistingClick prepare failed: ' . $this->db->error);
            return null;
        }
        $stmt->bind_param('si', $clickId, $campaignId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();

        if (!$row) {
            return null;
        }

        // Prefer matching LP when the redirect click recorded one; allow NULL lp (edge cases)
        $rowLpId = isset($row['landing_page_id']) ? (int)$row['landing_page_id'] : 0;
        if ($rowLpId > 0 && $rowLpId !== $landingPageId) {
            return null;
        }

        $this->debugLog("RedirectlessTracker: reusing existing click_id=$clickId for campaign_id=$campaignId (skipped INSERT)");
        return $row;
    }

    /**
     * Generate unique click ID
     */
    private function generateClickId(): string
    {
        return ClickId::generate();
    }

    /**
     * Detect traffic source from Tf parameter or use campaign default
     * Returns traffic_source_id or null
     */
    private function detectTrafficSource(array $campaign, array $params): ?int
    {
        // Check for Tf parameter (traffic source ID override)
        if (isset($params['Tf']) && !empty($params['Tf'])) {
            $trafficSourceId = (int)$params['Tf'];
            // Validate that traffic source exists
            $stmt = $this->db->prepare("SELECT id FROM traffic_sources WHERE id = ?");
            if (!$stmt) {
                error_log("RedirectlessTracker::detectTrafficSource prepare failed: " . $this->db->error);
                // Fall through to campaign default
            } else {
            $stmt->bind_param('i', $trafficSourceId);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($result->fetch_assoc()) {
                return $trafficSourceId;
            }
            // Invalid Tf parameter, fall through to campaign default
            }
        }
        
        // Use campaign's default traffic source (if set)
        if (!empty($campaign['traffic_source_id'])) {
            return (int)$campaign['traffic_source_id'];
        }
        
        // No traffic source detected
        return null;
    }

    /**
     * Get traffic source configuration
     */
    private function getTrafficSourceConfig(int $trafficSourceId): ?array
    {
        $stmt = $this->db->prepare(
            "SELECT * FROM traffic_sources WHERE id = ?"
        );
        if (!$stmt) {
            error_log("RedirectlessTracker::getTrafficSourceConfig prepare failed: " . $this->db->error);
            return null;
        }
        $stmt->bind_param('i', $trafficSourceId);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result->fetch_assoc();
        
        if ($row) {
            // Decode JSON fields
            $row['tokens_json'] = $row['tokens_json'] ? json_decode($row['tokens_json'], true) : [];
        }
        
        return $row ?: null;
    }

    /**
     * Capture cost from URL parameters using the traffic source cost_param_key.
     * Do not prefer a literal params.cost when the configured key is e.g. "price".
     */
    private function captureCost(array $campaign, array $params, ?int $trafficSourceId = null): ?array
    {
        $defaultCpc = $campaign['default_cpc'] ?? null;
        $costModel = $campaign['cost_model'] ?? ClickCostResolver::MODEL_CPC;

        if (!$trafficSourceId) {
            return ClickCostResolver::resolve($params, 'cost', null, 'USD', $defaultCpc, $costModel);
        }

        $trafficSourceConfig = $this->getTrafficSourceConfig($trafficSourceId);
        if (!$trafficSourceConfig) {
            return ClickCostResolver::resolve($params, 'cost', null, 'USD', $defaultCpc, $costModel);
        }

        $costMethod = $trafficSourceConfig['cost_tracking_method'] ?? 'manual_token';
        $currency = $trafficSourceConfig['cost_currency'] ?? 'USD';
        $costParamKey = !empty($trafficSourceConfig['cost_param_key'])
            ? (string) $trafficSourceConfig['cost_param_key']
            : 'cost';

        // Integrated API: still honor a keyed URL cost if present (usually "cost"), else default CPC/CPM.
        if ($costMethod === 'integrated_api') {
            $fromUrl = ClickCostResolver::resolve($params, $costParamKey, null, $currency, null, $costModel);
            if ($fromUrl !== null) {
                return $fromUrl;
            }

            return ClickCostResolver::resolve([], null, null, $currency, $defaultCpc, $costModel);
        }

        return ClickCostResolver::resolve($params, $costParamKey, null, $currency, $defaultCpc, $costModel);
    }

    /**
     * Store click in database
     */
    /**
     * Get slug_id from slug string
     */
    private function getSlugId(string $slug, int $campaignId): ?int
    {
        $stmt = $this->db->prepare(
            "SELECT id FROM campaign_slugs WHERE slug = ? AND campaign_id = ?"
        );
        if (!$stmt) {
            error_log("RedirectlessTracker::getSlugId prepare failed: " . $this->db->error);
            return null;
        }
        $stmt->bind_param('si', $slug, $campaignId);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result->fetch_assoc();
        
        return $row ? (int)$row['id'] : null;
    }

    /**
     * @return array{classification: string, exclude_from_stats: bool, connection_type: ?string}
     */
    private function storeClick(int $campaignId, string &$clickId, array $params, ?array $cost, array $campaign, int $landingPageId, ?int $trafficSourceId = null, ?int $slugId = null): array
    {
        // Get real IP address
        $ip = $_SERVER['REMOTE_ADDR'] ?? null;
        
        // Apply IP anonymization if enabled
        $ipAnonymizationEnabled = ($this->settings->get('ip_anonymization', '0') === '1');
        if ($ipAnonymizationEnabled && $ip) {
            $ip = $this->anonymizeIp($ip);
        }
        $ua = $_SERVER['HTTP_USER_AGENT'] ?? null;
        $referrer = $_SERVER['HTTP_REFERER'] ?? null;

        // Enrich with geo and device data (postal used for Meta CAPI zp when available)
        $geoData = ['country' => null, 'region' => null, 'city' => null, 'postal' => null, 'isp' => null, 'connection_type' => null, 'language' => null];
        $deviceData = [
            'device' => null, 
            'device_brand' => null, 
            'device_model' => null, 
            'os' => null, 
            'os_version' => null, 
            'browser' => null, 
            'browser_version' => null
        ];

        // Match Redirector: skip geo lookup for localhost (no useful city/country data)
        if ($ip && $ip !== '::1' && $ip !== '127.0.0.1' && $ip !== '::') {
            try {
                $geoLocator = new \SimpleKuma\Enrichment\GeoLocator($ip);
                $geoData = array_merge($geoData, $geoLocator->getGeoData());
            } catch (\Exception $e) {
                $this->debugLog("RedirectlessTracker: GeoLocator error for IP {$ip}: " . $e->getMessage());
            }
        }

        $geoData = ClickNetworkEnrichment::enrich(
            $geoData,
            $ip,
            $params,
            $_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? null
        );

        if ($ua) {
            $deviceDetector = new \SimpleKuma\Enrichment\DeviceDetector($ua);
            $deviceData = $deviceDetector->getAll();
        }

        // Structure extra_json for queryable analytics
        $extraData = [
            'custom_tokens' => [],
            'traffic_source_tokens' => [],
            'all_params' => $params,
            'redirectless' => true,
            'landing_page_id' => $landingPageId,
            'cookies' => [] // Store Facebook cookies for CAPI postbacks
        ];

        $botDetection = \SimpleKuma\Enrichment\BotDetector::detect(
            $ua,
            $deviceData,
            $this->getBotDetectionOptions()
        );
        $extraData['bot'] = \SimpleKuma\Enrichment\BotDetector::toExtraJson($botDetection);
        $visit = [
            'classification' => (string) ($botDetection['classification'] ?? \SimpleKuma\Enrichment\BotDetector::CLASS_HUMAN),
            'exclude_from_stats' => !empty($botDetection['exclude_from_stats']),
            'connection_type' => isset($geoData['connection_type']) && is_string($geoData['connection_type']) && $geoData['connection_type'] !== ''
                ? $geoData['connection_type']
                : null,
        ];
        $extraData['exit'] = ClickExit::resolve(
            [
                'kind' => ClickExit::KIND_LANDING,
                'landing_page_id' => $landingPageId,
            ],
            BotRoute::decision($campaign, $visit)
        );
        
        // Capture Facebook cookies (_fbc and _fbp) for Conversions API
        // Meta's best practice: Use _fbc cookie directly if available
        // Reference: https://developers.facebook.com/docs/marketing-api/conversions-api/parameters/fbc-and-fbc/
        if (!empty($_COOKIE['_fbc'])) {
            $extraData['cookies']['_fbc'] = $_COOKIE['_fbc'];
            $extraData['all_params']['_fbc'] = $_COOKIE['_fbc']; // Also store in all_params for easy access
        }
        if (!empty($_COOKIE['_fbp'])) {
            $extraData['cookies']['_fbp'] = $_COOKIE['_fbp'];
            $extraData['all_params']['_fbp'] = $_COOKIE['_fbp']; // Also store in all_params for easy access
        }

        $extraData = ClickAttributionCapture::enrich($extraData, $params);

        // Extract custom token values based on campaign's custom_tokens_json
        $customTokens = $campaign['custom_tokens_json'] ?? [];
        if (!empty($customTokens) && is_array($customTokens)) {
            foreach ($customTokens as $token) {
                $parameter = $token['parameter'] ?? '';
                $name = $token['name'] ?? $parameter;
                
                if (!empty($parameter) && isset($params[$parameter])) {
                    $extraData['custom_tokens'][$parameter] = [
                        'name' => $name,
                        'value' => $params[$parameter]
                    ];
                }
            }
        }

        // Separate traffic source tokens from custom tokens
        // CRITICAL: Filter out placeholder values like '{value}' - these are template placeholders, not real values
        // Facebook automatically appends fbclid, so we should capture the real value from $_GET, not placeholders
        $placeholderPatterns = ['{value}', '{{value}}', '{value}', '{{value}}'];
        
        // CRITICAL: Store fbclid first-seen timestamp for Facebook CAPI postbacks
        // Meta requires: fbc.creation_time_millis = when fbclid was first observed/received
        // Store this explicitly to ensure accurate attribution even if click_ts has timezone issues
        $fbclidFirstSeenEpochMs = null;
        
        foreach ($params as $key => $value) {
            // Skip if value is a placeholder (not a real value)
            if (in_array(trim($value), $placeholderPatterns, true)) {
                continue;
            }
            
            $isCustomToken = false;
            foreach ($customTokens as $token) {
                if (($token['parameter'] ?? '') === $key) {
                    $isCustomToken = true;
                    break;
                }
            }
            
            if (!$isCustomToken) {
                $extraData['traffic_source_tokens'][$key] = $value;
                
                // If this is fbclid, store the first-seen timestamp (current server time in milliseconds)
                if ($key === 'fbclid' && !empty($value)) {
                    $fbclidFirstSeenEpochMs = round(microtime(true) * 1000); // Current time in milliseconds
                    $extraData['fbclid_first_seen_epoch_ms'] = $fbclidFirstSeenEpochMs;
                }
            }
        }

        $trafficSourceColumnExists = SchemaProbe::columnExists($this->db, 'clicks', 'traffic_source_id');
        $postalColumnExists = SchemaProbe::columnExists($this->db, 'clicks', 'postal');
        $statsFlagColumnExists = StatsExclusionFlag::columnExists($this->db);
        $excludeFromStats = CampaignStatsExpressions::shouldExcludeClickFromStats(
            $trafficSourceId,
            $extraData,
            $ua
        ) ? 1 : 0;
        $statsFlagColumn = $statsFlagColumnExists ? ', exclude_from_stats' : '';
        $statsFlagValue = $statsFlagColumnExists ? ', ?' : '';
        $statsFlagType = $statsFlagColumnExists ? 'i' : '';

        $geoCols = "country, region, city";
        $geoPlaceholders = "?, ?, ?";
        $geoParamTypes = "sss";
        $geoBind = [$geoData['country'], $geoData['region'], $geoData['city']];
        if ($postalColumnExists) {
            $geoCols .= ", postal";
            $geoPlaceholders .= ", ?";
            $geoParamTypes .= "s";
            $geoBind[] = $geoData['postal'] ?? null;
        }
        $geoAppend = ClickNetworkEnrichment::appendOptionalColumns(
            fn (string $table, string $column): bool => SchemaProbe::columnExists($this->db, $table, $column),
            $geoCols,
            $geoPlaceholders,
            $geoParamTypes,
            $geoBind,
            $geoData
        );
        $geoCols = $geoAppend['cols'];
        $geoPlaceholders = $geoAppend['placeholders'];
        $geoParamTypes = $geoAppend['types'];
        $geoBind = $geoAppend['bind'];

        // Build INSERT statement based on column existence (must match Redirector - include offer_id)
        // Redirectless: offer_id is NULL (visitor on LP, no offer yet)
        if ($trafficSourceColumnExists) {
            $sql = "INSERT INTO clicks
                (campaign_id, slug_id, traffic_source_id, offer_id, landing_page_id, click_id, ts, ip, ua, referrer, " . $geoCols . ",
                 device, device_brand, device_model, os, os_version, browser, browser_version, cost, cost_currency, extra_json" . $statsFlagColumn . ", ts_hour, lp_click, ts_lp)
                VALUES (?, ?, ?, ?, ?, ?, NOW(), ?, ?, ?, " . $geoPlaceholders . ", ?, ?, ?, ?, ?, ?, ?, ?, ?, ?" . $statsFlagValue . ", DATE_FORMAT(NOW(), '%Y-%m-%d %H:00:00'), ?, NULL)";
            $paramTypes = 'iiiiissss' . $geoParamTypes . 'sssssssdss' . $statsFlagType . 'i';
        } else {
            $sql = "INSERT INTO clicks
                (campaign_id, slug_id, offer_id, landing_page_id, click_id, ts, ip, ua, referrer, " . $geoCols . ",
                 device, device_brand, device_model, os, os_version, browser, browser_version, cost, cost_currency, extra_json" . $statsFlagColumn . ", ts_hour, lp_click, ts_lp)
                VALUES (?, ?, ?, ?, ?, NOW(), ?, ?, ?, " . $geoPlaceholders . ", ?, ?, ?, ?, ?, ?, ?, ?, ?, ?" . $statsFlagValue . ", DATE_FORMAT(NOW(), '%Y-%m-%d %H:00:00'), ?, NULL)";
            $paramTypes = 'iiiissss' . $geoParamTypes . 'sssssssdss' . $statsFlagType . 'i';
        }

        // For redirectless tracking, set lp_click = 0 initially
        // It will be set to 1 when user clicks the button (via LPRotator)
        $stmt = $this->db->prepare($sql);

        if (!$stmt) {
            error_log("RedirectlessTracker::storeClick prepare failed: " . $this->db->error);
            throw new \Exception("Failed to prepare INSERT statement: " . $this->db->error);
        }

        $costValue = $cost['cost'] ?? null;
        $costCurrency = $cost['currency'] ?? null;
        $extraJson = json_encode($extraData);
        $lpClick = 0; // Will be set to 1 when user clicks button
        
        // Debug logging
        $this->debugLog("RedirectlessTracker::storeClick: traffic_source_id=" . ($trafficSourceId ?? 'NULL') . ", campaign_id=$campaignId, click_id=$clickId, slug_id=" . ($slugId ?? 'NULL') . ", traffic_source_column_exists=" . ($trafficSourceColumnExists ? 'yes' : 'no'));

        $offerId = null; // Redirectless: visitor on LP, no offer yet
        $bindValues = $trafficSourceColumnExists
            ? [$campaignId, $slugId, $trafficSourceId, $offerId, $landingPageId, $clickId, $ip, $ua, $referrer]
            : [$campaignId, $slugId, $offerId, $landingPageId, $clickId, $ip, $ua, $referrer];
        $bindValues = array_merge($bindValues, $geoBind, [
            $deviceData['device'],
            $deviceData['device_brand'],
            $deviceData['device_model'],
            $deviceData['os'],
            $deviceData['os_version'],
            $deviceData['browser'],
            $deviceData['browser_version'],
            $costValue,
            $costCurrency,
            $extraJson,
        ]);
        if ($statsFlagColumnExists) {
            $bindValues[] = $excludeFromStats;
        }
        $bindValues[] = $lpClick;
        $clickIdBindIndex = $trafficSourceColumnExists ? 5 : 4;
        $stmt->bind_param($paramTypes, ...$bindValues);

        try {
            $result = false;
            for ($attempt = 1; $attempt <= 5; $attempt++) {
                $errno = 0;
                $insertErrorMessage = '';
                try {
                    $result = $stmt->execute();
                    if ($result) {
                        break;
                    }
                    $errno = (int) $stmt->errno;
                    $insertErrorMessage = (string) $stmt->error;
                } catch (\mysqli_sql_exception $insertError) {
                    $errno = (int) $insertError->getCode();
                    $insertErrorMessage = $insertError->getMessage();
                    $result = false;
                }
                if (
                    $attempt < 5
                    && ClickId::isDuplicateKeyError($errno, $insertErrorMessage)
                ) {
                    $clickId = ClickId::generate();
                    $bindValues[$clickIdBindIndex] = $clickId;
                    $stmt->bind_param($paramTypes, ...$bindValues);
                    continue;
                }
                break;
            }
            
            if (!$result) {
                error_log("RedirectlessTracker::storeClick ERROR: " . $stmt->error);
            } else {
                $this->debugLog("RedirectlessTracker::storeClick SUCCESS: click_id=$clickId, traffic_source_id=" . ($trafficSourceId ?? 'NULL'));
                // On-write: UPSERT clicks_daily_summary and token aggregates (no cron)
                $updater = new DailySummaryUpdater($this->db);
                $updater->upsertClick(
                    $campaignId,
                    $trafficSourceId,
                    null, // offer_id (redirectless: LP first)
                    $landingPageId,
                    0,    // lp_click (set to 1 when user clicks button)
                    $costValue !== null ? (float) $costValue : null,
                    $extraData,
                    $ua,
                    $ip
                );
                $updater->upsertTokenAggregatesForClick(
                    $campaignId,
                    $trafficSourceId,
                    gmdate('Y-m-d'),
                    $extraData,
                    0,    // lp_click
                    $costValue !== null ? (float) $costValue : null,
                    0,
                    0.0,
                    $ua,
                    $ip,
                    false,
                    0,
                    (int) gmdate('G')
                );
            }
        } catch (\Throwable $e) {
            error_log("RedirectlessTracker::storeClick Exception: " . $e->getMessage());
        }

        return $visit;
    }

    /**
     * Anonymize IP address (mask last octet for IPv4, last 64 bits for IPv6)
     */
    private function anonymizeIp(string $ip): string
    {
        // IPv4: mask last octet (e.g., 192.168.1.100 -> 192.168.1.0)
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $parts = explode('.', $ip);
            if (count($parts) === 4) {
                $parts[3] = '0';
                return implode('.', $parts);
            }
        }
        
        // IPv6: mask last 64 bits (e.g., 2001:0db8::1 -> 2001:0db8::)
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            // Compress IPv6 and mask last 64 bits
            $expanded = explode('::', $ip);
            if (count($expanded) === 2) {
                return $expanded[0] . '::';
            } else {
                // Full format IPv6 - mask last 4 hextets
                $parts = explode(':', $ip);
                if (count($parts) >= 5) {
                    return implode(':', array_slice($parts, 0, 4)) . '::';
                }
            }
        }
        
        return $ip; // Return as-is if unable to anonymize
    }

    /**
     * @return array{
     *   enabled: bool,
     *   exclude_known: bool,
     *   exclude_suspected: bool,
     *   check_headers: bool,
     *   check_chrome_fingerprint: bool,
     *   headers_available: bool
     * }
     */
    private function getBotDetectionOptions(): array
    {
        $defaults = [
            'bot_detection_enabled' => '1',
            'bot_exclude_known_from_stats' => '1',
            'bot_exclude_suspected_from_stats' => '0',
        ];
        $vals = $this->settings !== null
            ? $this->settings->getMany(array_keys($defaults), $defaults)
            : $defaults;

        return [
            'enabled' => ($vals['bot_detection_enabled'] ?? '1') === '1',
            'exclude_known' => ($vals['bot_exclude_known_from_stats'] ?? '1') === '1',
            'exclude_suspected' => ($vals['bot_exclude_suspected_from_stats'] ?? '0') === '1',
            'check_headers' => false,
            'check_chrome_fingerprint' => true,
            'headers_available' => true,
        ];
    }
}

