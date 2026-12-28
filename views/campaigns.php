<?php
// Campaigns CRUD Page
require_once __DIR__ . '/../config/config.php';
$__viewFile = __FILE__;
require __DIR__ . '/_deny_direct.php';
require_once __DIR__ . '/../src/Utils/Formatter.php';
use SimpleKuma\Utils\Formatter;

// Mobile detection function
function isMobileDevice(): bool {
    $userAgent = $_SERVER['HTTP_USER_AGENT'] ?? '';
    $ua = strtolower($userAgent);
    
    $mobilePatterns = [
        'mobile', 'android', 'iphone', 'ipod', 'ipad', 'blackberry',
        'windows phone', 'opera mini', 'palm', 'smartphone', 'tablet'
    ];
    
    foreach ($mobilePatterns as $pattern) {
        if (strpos($ua, $pattern) !== false) {
            return true;
        }
    }
    return false;
}
$isMobile = isMobileDevice();

// Get permission instance
$permission = $GLOBALS['permission'] ?? null;
use SimpleKuma\Auth\Auth;
use SimpleKuma\Auth\Csrf;
use SimpleKuma\Auth\Permission;
use SimpleKuma\Release\TrafficSourceReleaseHelper;
use SimpleKuma\Stats\CampaignListStatsService;
use SimpleKuma\Tracking\ClickPath;

// Check if user has no roles (fallback for legacy installations outside production only)
$hasNoRoles = empty($_SESSION['role_ids'] ?? []) && Auth::allowsLegacyNoRolesFallback();

$db = new mysqli(DB_HOST, DB_USER, DB_PASSWORD, DB_NAME);
$userTimezone = $GLOBALS['userTimezone'] ?? 'UTC';
$userCurrency = $GLOBALS['userCurrency'] ?? 'USD';
$campaign = new \SimpleKuma\Entity\Campaign($db);
$trafficSource = new \SimpleKuma\Entity\TrafficSource($db);
$offer = new \SimpleKuma\Entity\Offer($db);
$landingPage = new \SimpleKuma\Entity\LandingPage($db);
$campaignGroup = new \SimpleKuma\Entity\CampaignGroup($db);
$facebookCapi = new \SimpleKuma\Entity\FacebookCapiIntegration($db);
$facebookMarketing = new \SimpleKuma\Entity\FacebookMarketingIntegration($db);
$googleAds = new \SimpleKuma\Entity\GoogleAdsIntegration($db);
$customPostback = new \SimpleKuma\Entity\CustomPostback($db);
$trackingDomain = new \SimpleKuma\Entity\TrackingDomain($db);

// Get action and id from both GET and POST (POST takes precedence if form submitted)
$action = $_POST['action'] ?? $_GET['action'] ?? 'list';
$id = isset($_POST['id']) ? (int)$_POST['id'] : (isset($_GET['id']) ? (int)$_GET['id'] : null);
$errors = [];
$success = '';

// Handle clone action (POST + CSRF + create permission only — no GET clone)
if ($action === 'clone' && $id && $_SERVER['REQUEST_METHOD'] === 'POST') {
    // Always return to the list view after a failed clone (success redirects).
    // Leaving $action as 'clone' renders a blank page (no list/add/edit branch).
    if (!Csrf::validate()) {
        $errors['general'] = Csrf::invalidRequestMessage();
        $action = 'list';
    } elseif ($permission && !$permission->hasPermission(Permission::PERM_CAMPAIGN_CREATE) && !$hasNoRoles) {
        $errors['general'] = 'You do not have permission to clone campaigns';
        $action = 'list';
    } else {
        $originalCampaign = $campaign->getById($id);
        if ($originalCampaign) {
            $rotation = $originalCampaign['rotation_json'] ?? [];
            if (!is_array($rotation)) {
                $rotation = [];
            }

            $cloneData = [
                'name' => $originalCampaign['name'] . ' (Copy)',
                'campaign_group_id' => $originalCampaign['campaign_group_id'],
                'traffic_source_id' => $originalCampaign['traffic_source_id'],
                'flow_type' => $originalCampaign['flow_type'],
                'rotation' => $rotation,
                'tracking_domain_id' => $originalCampaign['tracking_domain_id'],
                'referrer_mode' => $originalCampaign['referrer_mode'] ?? $originalCampaign['cloaking_mode'] ?? '',
                'redirectless_tracking' => !empty($originalCampaign['redirectless_tracking']),
                'edge_enabled' => !empty($originalCampaign['edge_enabled']),
                'pass_through' => $originalCampaign['pass_through_json'] ?? [],
                'facebook_capi_integration_id' => $originalCampaign['facebook_capi_integration_id'],
                'facebook_marketing_integration_id' => $originalCampaign['facebook_marketing_integration_id'] ?? null,
                'facebook_marketing_ad_account_id' => $originalCampaign['facebook_marketing_ad_account_id'] ?? null,
                'facebook_marketing_campaign_id' => $originalCampaign['facebook_marketing_campaign_id'] ?? null,
                'google_ads_integration_id' => $originalCampaign['google_ads_integration_id'],
                'status' => 'paused',
                'default_cpc' => $originalCampaign['default_cpc'],
                'cost_model' => (($originalCampaign['cost_model'] ?? 'cpc') === 'cpm') ? 'cpm' : 'cpc',
                'min_postback_payout' => $originalCampaign['min_postback_payout'] ?? null,
                'allow_multiple_conversions' => !empty($originalCampaign['allow_multiple_conversions']),
                'meta_capi_use_event_source_alias' => !empty($originalCampaign['meta_capi_use_event_source_alias']),
                'meta_capi_event_source_url' => $originalCampaign['meta_capi_event_source_url'] ?? '',
                'fallback_offer_id' => $originalCampaign['fallback_offer_id'] ?? null,
                'inactive_redirect_mode' => $originalCampaign['inactive_redirect_mode'] ?? 'off',
                'inactive_redirect_campaign_id' => $originalCampaign['inactive_redirect_campaign_id'] ?? null,
                'inactive_redirect_url' => $originalCampaign['inactive_redirect_url'] ?? null,
                'bot_route_mode' => $originalCampaign['bot_route_mode'] ?? 'allow',
                'bot_route_url' => $originalCampaign['bot_route_url'] ?? null,
                'guard_mode' => $originalCampaign['guard_mode'] ?? 'off',
                'guard_backup_domain_id' => $originalCampaign['guard_backup_domain_id'] ?? null,
                'guard_backup_lp_id' => $originalCampaign['guard_backup_lp_id'] ?? null,
                'guard_last_resort_url' => $originalCampaign['guard_last_resort_url'] ?? null,
                'custom_tokens' => $originalCampaign['custom_tokens_json'] ?? [],
                'redirect_rules' => $originalCampaign['redirect_rules_json'] ?? []
            ];
            $cloneData = array_merge(
                $cloneData,
                \SimpleKuma\Campaign\InactiveRedirectParser::fromInput($cloneData)
            );

            $validationErrors = $campaign->validate($cloneData);
            if (!empty($validationErrors)) {
                foreach ($validationErrors as $field => $error) {
                    $errors[$field] = $error;
                }
                if (empty($errors['general'])) {
                    $errors['general'] = 'Could not clone campaign — fix the validation errors above and try again.';
                }
            } else {
                try {
                    $newId = $campaign->create($cloneData);
                    if ($newId > 0) {
                        $originalPostbacks = $customPostback->getForCampaign($id);
                        $originalPostbackIds = array_column($originalPostbacks, 'id');
                        if (!empty($originalPostbackIds)) {
                            $customPostback->setForCampaign($newId, $originalPostbackIds);
                        }
                        header('Location: ?page=campaigns&success=cloned');
                        exit;
                    }
                    $errors['general'] = 'Failed to clone campaign';
                } catch (\Throwable $e) {
                    error_log('Campaign clone failed for id ' . $id . ': ' . $e->getMessage());
                    $errors['general'] = 'Failed to clone campaign: ' . $e->getMessage();
                }
            }
        } else {
            $errors['general'] = 'Campaign not found';
        }
        $action = 'list';
    }
}

// Handle success message from redirect
if (isset($_GET['success'])) {
    if ($_GET['success'] === 'cloned') {
        $success = 'Campaign cloned successfully';
        $action = 'list';
    } elseif ($_GET['success'] === 'updated') {
        $success = 'Campaign updated successfully';
        // Keep action as 'edit' if we're on the edit page
        if ($action === 'edit' && $id) {
            // Already on edit page, just show success message
        } else {
            $action = 'list';
        }
    } elseif ($_GET['success'] === 'conversions_reset') {
        $count = isset($_GET['count']) ? (int)$_GET['count'] : 0;
        $success = "Successfully reset {$count} conversion(s) for the campaign";
        $action = 'list';
    } elseif ($_GET['success'] === 'clicks_reset') {
        $count = isset($_GET['count']) ? (int)$_GET['count'] : 0;
        $success = "Successfully reset {$count} click(s) for the campaign";
        $action = 'list';
    } elseif ($_GET['success'] === 'cpm_history_fixed') {
        $clicksUpdated = isset($_GET['clicks']) ? (int) $_GET['clicks'] : 0;
        $oldSum = isset($_GET['old']) ? (float) $_GET['old'] : 0.0;
        $newSum = isset($_GET['new']) ? (float) $_GET['new'] : 0.0;
        $success = sprintf(
            'CPM history fixed: %d click(s) updated. Cost sum %.6f → %.6f.',
            $clicksUpdated,
            $oldSum,
            $newSum
        );
        if ($action === 'edit' && $id) {
            // Stay on edit so the Fix panel flash is visible
        } else {
            $action = 'edit';
        }
    }
}

// Handle form submissions
Csrf::ensureToken();
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Clone already validated CSRF above
    if ($action === 'clone') {
        // no-op: handled in clone block
    } elseif (!Csrf::validate()) {
        $errors['general'] = Csrf::invalidRequestMessage();
        $action = 'list';
    } else {
    // Debug: Log POST data
    error_log('POST request received. POST data: ' . print_r($_POST, true));
    error_log('GET data: ' . print_r($_GET, true));
    
    // Check if this is a campaign save/update submission
    if (isset($_POST['save_campaign'])) {
        // Action and ID should come from hidden fields or URL
        $action = $_POST['action'] ?? $_GET['action'] ?? 'add';
        $id = isset($_POST['id']) ? (int)$_POST['id'] : (isset($_GET['id']) ? (int)$_GET['id'] : null);
        error_log('Save campaign POST - Action: ' . $action . ', ID: ' . ($id ?? 'null'));
    }
    
    if ($action === 'delete') {
        if (!$permission || !$permission->hasPermission(Permission::PERM_CAMPAIGN_DELETE)) {
            $errors['general'] = 'You do not have permission to delete campaigns';
            $action = 'list';
        } elseif ($campaign->delete($id)) {
            $success = 'Campaign deleted successfully';
            $action = 'list';
        } else {
            $errors['general'] = 'Failed to delete campaign';
        }
    } elseif ($action === 'reset_campaign_conversions') {
        $campaignId = (int)($_POST['campaign_id'] ?? 0);
        
        if (!$permission || !$permission->hasPermission(Permission::PERM_CAMPAIGN_EDIT)) {
            $errors['general'] = 'You do not have permission to reset conversions';
            $action = 'list';
        } elseif ($campaignId <= 0) {
            $errors['general'] = 'Invalid campaign ID';
            $action = 'list';
        } else {
            // Delete conversions for clicks belonging to this campaign
            // Use JOIN for better MySQL compatibility
            $stmt = $db->prepare("DELETE c FROM conversions c INNER JOIN clicks cl ON c.click_id = cl.click_id WHERE cl.campaign_id = ?");
            $stmt->bind_param('i', $campaignId);
            if ($stmt->execute()) {
                $deletedCount = $stmt->affected_rows;
                $stmt->close();
                // Redirect with success message
                header('Location: ?page=campaigns&success=conversions_reset&count=' . $deletedCount);
                exit;
            } else {
                $errors['general'] = 'Failed to reset conversions: ' . $stmt->error;
                $stmt->close();
                $action = 'list';
            }
        }
    } elseif ($action === 'reset_campaign_clicks') {
        $campaignId = (int)($_POST['campaign_id'] ?? 0);

        if (!$permission || !$permission->hasPermission(Permission::PERM_CAMPAIGN_EDIT)) {
            $errors['general'] = 'You do not have permission to reset clicks';
            $action = 'list';
        } elseif ($campaignId <= 0) {
            $errors['general'] = 'Invalid campaign ID';
            $action = 'list';
        } else {
            $db->begin_transaction();
            try {
                $stmt = $db->prepare("DELETE c FROM conversions c INNER JOIN clicks cl ON c.click_id = cl.click_id WHERE cl.campaign_id = ?");
                $stmt->bind_param('i', $campaignId);
                $stmt->execute();
                $stmt->close();

                $stmt = $db->prepare("DELETE FROM clicks_daily_summary WHERE campaign_id = ?");
                $stmt->bind_param('i', $campaignId);
                $stmt->execute();
                $stmt->close();

                $tables = $db->query("SHOW TABLES LIKE 'clicks_stats_by_token_daily'");
                if ($tables && $tables->num_rows > 0) {
                    $stmt = $db->prepare("DELETE FROM clicks_stats_by_token_daily WHERE campaign_id = ?");
                    $stmt->bind_param('i', $campaignId);
                    $stmt->execute();
                    $stmt->close();
                }

                $tables = $db->query("SHOW TABLES LIKE 'clicks_stats_by_token_hourly'");
                if ($tables && $tables->num_rows > 0) {
                    $stmt = $db->prepare("DELETE FROM clicks_stats_by_token_hourly WHERE campaign_id = ?");
                    $stmt->bind_param('i', $campaignId);
                    $stmt->execute();
                    $stmt->close();
                }

                $tables = $db->query("SHOW TABLES LIKE 'rollups_hourly'");
                if ($tables && $tables->num_rows > 0) {
                    $stmt = $db->prepare("DELETE FROM rollups_hourly WHERE campaign_id = ?");
                    $stmt->bind_param('i', $campaignId);
                    $stmt->execute();
                    $stmt->close();
                }

                $stmt = $db->prepare("DELETE FROM clicks WHERE campaign_id = ?");
                $stmt->bind_param('i', $campaignId);
                $stmt->execute();
                $deletedCount = $stmt->affected_rows;
                $stmt->close();

                $db->commit();
                header('Location: ?page=campaigns&success=clicks_reset&count=' . $deletedCount);
                exit;
            } catch (\Throwable $e) {
                $db->rollback();
                $errors['general'] = 'Failed to reset clicks: ' . $e->getMessage();
                error_log('reset_campaign_clicks failed: ' . $e->getMessage());
                $action = 'list';
            }
        }
    } elseif ($action === 'fix_cpm_history') {
        $campaignId = (int) ($_POST['campaign_id'] ?? $_POST['id'] ?? 0);
        $dateFrom = trim((string) ($_POST['date_from'] ?? ''));
        $dateTo = trim((string) ($_POST['date_to'] ?? ''));
        $confirmed = !empty($_POST['confirm_cpm_fix']);
        $allowRerun = !empty($_POST['allow_cpm_fix_rerun']);

        if (!$permission || !$permission->hasPermission(Permission::PERM_CAMPAIGN_EDIT)) {
            $errors['general'] = 'You do not have permission to fix CPM history';
            $action = $campaignId > 0 ? 'edit' : 'list';
            $id = $campaignId > 0 ? $campaignId : $id;
        } elseif ($campaignId <= 0) {
            $errors['general'] = 'Invalid campaign ID';
            $action = 'list';
        } elseif (!$confirmed) {
            $errors['general'] = 'Confirm that costs in this range will be divided by 1000 before running Fix CPM history.';
            $action = 'edit';
            $id = $campaignId;
        } else {
            try {
                $fixer = new \SimpleKuma\Tracking\CampaignCpmCostFixer($db);
                $result = $fixer->fixHistory($campaignId, $dateFrom, $dateTo, $allowRerun);
                $qs = http_build_query([
                    'page' => 'campaigns',
                    'action' => 'edit',
                    'id' => $campaignId,
                    'success' => 'cpm_history_fixed',
                    'clicks' => $result['clicks_updated'] + $result['archive_updated'],
                    'old' => number_format($result['old_cost_sum'], 6, '.', ''),
                    'new' => number_format($result['new_cost_sum'], 6, '.', ''),
                ]);
                header('Location: ?' . $qs);
                exit;
            } catch (\Throwable $e) {
                $errors['general'] = 'Failed to fix CPM history: ' . $e->getMessage();
                error_log('fix_cpm_history failed: ' . $e->getMessage());
                $action = 'edit';
                $id = $campaignId;
            }
        }
    } else {
        // Parse rotation data based on flow type
        // All flows now use unified offer_id[] and offer_weight[] fields
        $rotation = [];
        $flowType = $_POST['flow_type'] ?? 'DTO';
        
        // Debug: Log POST data
        error_log('Campaign POST data: ' . print_r($_POST, true));
        error_log('Flow type: ' . $flowType);
        error_log('Offer IDs: ' . print_r($_POST['offer_id'] ?? [], true));
        error_log('Offer Weights: ' . print_r($_POST['offer_weight'] ?? [], true));
        
        // Parse unified offer rotation (used by all flow types)
        $offers = [];
        $offerIds = $_POST['offer_id'] ?? [];
        $offerWeights = $_POST['offer_weight'] ?? [];
        $offerEnabled = $_POST['offer_enabled'] ?? []; // Array of values from hidden inputs
        
        error_log('DEBUG: offer_enabled POST data: ' . print_r($offerEnabled, true));
        
        if (!empty($offerIds) && is_array($offerIds)) {
            foreach ($offerIds as $idx => $offerId) {
                $offerId = trim($offerId);
                if (!empty($offerId) && $offerId !== '') {
                    // Hidden input sends value '1' when enabled, '0' when disabled
                    // Check if the hidden input value is '1'
                    $isEnabled = isset($offerEnabled[$idx]) && (
                        $offerEnabled[$idx] === '1' || 
                        $offerEnabled[$idx] === 1 || 
                        $offerEnabled[$idx] === 'true' ||
                        $offerEnabled[$idx] === true
                    );
                    
                    error_log("DEBUG: Offer idx=$idx, offerId=$offerId, enabled value=" . ($offerEnabled[$idx] ?? 'NOT SET') . ", isEnabled=" . ($isEnabled ? 'true' : 'false'));
                    
                $offers[] = [
                        'type' => 'offer',
                    'id' => (int)$offerId,
                        'weight' => (int)($offerWeights[$idx] ?? 0),
                        'slot' => count($offers) + 1,
                        'enabled' => $isEnabled
                    ];
                }
            }
        }
        
        error_log('Parsed offers array: ' . print_r($offers, true));
        
        if ($flowType === 'DeepFunnel') {
            $rotation = \SimpleKuma\Campaign\CampaignFormParser::parseDeepFunnelRotation($_POST, $offers);
        } elseif ($flowType === 'DTO') {
            // Direct to Offer - use unified offer rotation directly
            $rotation = $offers;
        } elseif ($flowType === 'LP') {
            // Landing Page → Offer flow
            $rotation = [
                'landing_pages' => [],
                'offers' => $offers
            ];
            
            // Parse landing page rotation
            $lpIds = $_POST['lp_id'] ?? [];
            $lpWeights = $_POST['lp_weight'] ?? [];
            $lpEnabled = $_POST['lp_enabled'] ?? []; // Array of checked checkbox indices
            foreach ($lpIds as $idx => $lpId) {
            if (!empty($lpId)) {
                    // Checkbox is enabled if the value is '1'
                    // When checked: checkbox value '1' overrides hidden input
                    // When unchecked: only hidden input with value '0' is sent
                    $isEnabled = isset($lpEnabled[$idx]) && ($lpEnabled[$idx] === '1' || $lpEnabled[$idx] === 1 || $lpEnabled[$idx] === 'true');
                    
                    $rotation['landing_pages'][] = [
                        'type' => 'landing_page',
                    'id' => (int)$lpId,
                        'weight' => (int)($lpWeights[$idx] ?? 0),
                        'enabled' => $isEnabled
                    ];
                }
            }
        } elseif ($flowType === 'Split') {
            // Split test: % to LP path, % to Direct path
            // Uses the SAME LPs from the LP section (lp_id) and SAME offers from unified offer rotation
            $trafficToLP = (int)($_POST['split_traffic_to_lp'] ?? 50);
            $trafficToDirect = 100 - $trafficToLP;
            
            // LP Path: Use the same LPs from the regular LP section (lp_id, not split_lp_id)
            $lpPathLPs = [];
            $lpIds = $_POST['lp_id'] ?? [];
            $lpWeights = $_POST['lp_weight'] ?? [];
            $lpEnabled = $_POST['lp_enabled'] ?? []; // Array of checked checkbox indices
            foreach ($lpIds as $idx => $lpId) {
                if (!empty($lpId)) {
                    // Checkbox is enabled if the value is '1'
                    // When checked: checkbox value '1' overrides hidden input
                    // When unchecked: only hidden input with value '0' is sent
                    $isEnabled = isset($lpEnabled[$idx]) && ($lpEnabled[$idx] === '1' || $lpEnabled[$idx] === 1 || $lpEnabled[$idx] === 'true');
                    
                    $lpPathLPs[] = [
                        'type' => 'landing_page',
                        'id' => (int)$lpId,
                        'weight' => (int)($lpWeights[$idx] ?? 0),
                        'enabled' => $isEnabled
                    ];
                }
            }
            
            $rotation = [
                'split_traffic' => [
                    'lp_percent' => $trafficToLP,
                    'direct_percent' => $trafficToDirect
                ],
                'lp_path' => [
                    'landing_pages' => $lpPathLPs,
                    'offers' => $offers  // Unified offers used for LP path
                ],
                'direct_path' => [
                    'offers' => $offers  // Unified offers used for direct path
                ]
            ];
        }
        
        error_log('Final rotation before data array: ' . print_r($rotation, true));

        $trafficSourceId = !empty($_POST['traffic_source_id']) && (int)$_POST['traffic_source_id'] > 0 ? (int)$_POST['traffic_source_id'] : null;

        $tsData = $trafficSourceId ? $trafficSource->getById($trafficSourceId) : null;
        $googleAdsIntegrationId = TrafficSourceReleaseHelper::resolveGoogleAdsIntegrationId(
            $tsData,
            $_POST['google_ads_integration_id'] ?? null
        );

        $data = [
            'name' => $_POST['name'] ?? '',
            'campaign_group_id' => !empty($_POST['campaign_group_id']) ? (int)$_POST['campaign_group_id'] : null,
            'traffic_source_id' => $trafficSourceId,
            'flow_type' => $_POST['flow_type'] ?? 'DTO',
        'rotation' => $rotation,
        'tracking_domain_id' => !empty($_POST['tracking_domain_id']) ? (int)$_POST['tracking_domain_id'] : null,
            'referrer_mode' => $_POST['referrer_mode'] ?? $_POST['cloaking_mode'] ?? '',
            'redirectless_tracking' => false, // Removed checkbox - now just informational
            'edge_enabled' => !empty($_POST['edge_enabled']),
            'pass_through' => [], // Will implement in detail later
            'facebook_capi_integration_id' => TrafficSourceReleaseHelper::resolveFacebookIntegrationId(
                $tsData,
                $_POST['facebook_capi_integration_id'] ?? null
            ),
            'facebook_marketing_integration_id' => !empty($_POST['facebook_marketing_integration_id'])
                ? TrafficSourceReleaseHelper::resolveFacebookIntegrationId($tsData, $_POST['facebook_marketing_integration_id'])
                : null,
            'facebook_marketing_ad_account_id' => TrafficSourceReleaseHelper::resolveFacebookIntegrationId(
                $tsData,
                $_POST['facebook_marketing_ad_account_id'] ?? null
            ),
            'facebook_marketing_campaign_id' => TrafficSourceReleaseHelper::resolveFacebookIntegrationId(
                $tsData,
                $_POST['facebook_marketing_campaign_id'] ?? null
            ),
            'google_ads_integration_id' => $googleAdsIntegrationId, // Explicitly null for non-Google Ads traffic sources
        'status' => $_POST['status'] ?? 'active',
        'default_cpc' => !empty($_POST['default_cpc']) ? (float)$_POST['default_cpc'] : null,
        'cost_model' => (($_POST['cost_model'] ?? 'cpc') === 'cpm') ? 'cpm' : 'cpc',
        'min_postback_payout' => (isset($_POST['min_postback_payout']) && $_POST['min_postback_payout'] !== '' && (float)$_POST['min_postback_payout'] >= 0)
            ? (float)$_POST['min_postback_payout'] : null,
        'allow_multiple_conversions' => !empty($_POST['allow_multiple_conversions']),
        'meta_capi_use_event_source_alias' => !empty($_POST['meta_capi_use_event_source_alias']),
        'meta_capi_event_source_url' => isset($_POST['meta_capi_event_source_url'])
            ? trim((string) $_POST['meta_capi_event_source_url']) : '',
        'fallback_offer_id' => !empty($_POST['fallback_offer_id']) ? (int)$_POST['fallback_offer_id'] : null,
        'tags' => !empty($_POST['tags']) ? trim((string)$_POST['tags']) : null,
    ];
        $data = array_merge(
            $data,
            \SimpleKuma\Campaign\InactiveRedirectParser::fromInput($_POST),
            \SimpleKuma\Tracking\BotRoute::fromInput($_POST),
            \SimpleKuma\Guard\GrizzlyGuardCampaign::fromInput($_POST)
        );
        if ($action === 'edit' && $id) {
            $data['_editing_campaign_id'] = (int) $id;
        }

        // Parse traffic source postbacks for auto-detect campaigns
        $trafficSourcePostbacks = [];
        if (empty($data['traffic_source_id'])) {
            // Auto-detect mode: parse per-traffic-source postback configs
            $tsPostbackConfigs = $_POST['traffic_source_postbacks'] ?? [];
            foreach ($tsPostbackConfigs as $tsId => $config) {
                $tsId = (int)$tsId;
                if ($tsId > 0) {
                    $tsPostbackConfig = [
                        'facebook_capi_integration_id' => !empty($config['facebook_capi_integration_id']) ? (int)$config['facebook_capi_integration_id'] : null,
                        'google_ads_integration_id' => !empty($config['google_ads_integration_id']) ? (int)$config['google_ads_integration_id'] : null,
                    ];
                    // Only add if at least one integration is configured
                    if ($tsPostbackConfig['facebook_capi_integration_id'] || $tsPostbackConfig['google_ads_integration_id']) {
                        $trafficSourcePostbacks[$tsId] = $tsPostbackConfig;
                    }
                }
            }
        }
        $data['traffic_source_postbacks'] = $trafficSourcePostbacks;

        // Parse custom tokens
        $customTokens = [];
        $tokenNames = $_POST['custom_token_name'] ?? [];
        $tokenParameters = $_POST['custom_token_parameter'] ?? [];
        $tokenPlaceholders = $_POST['custom_token_placeholder'] ?? [];
        
        foreach ($tokenNames as $idx => $tokenName) {
            $parameter = trim($tokenParameters[$idx] ?? '');
            $placeholder = trim($tokenPlaceholders[$idx] ?? '');
            
            // Skip if parameter is empty (name and placeholder are optional for display)
            if (empty($parameter)) {
                continue;
            }
            
            // Get pass-through options
            $passToLpKey = 'custom_token_pass_to_lp_' . $idx;
            $passToOfferKey = 'custom_token_pass_to_offer_' . $idx;
            // Checkboxes with [] return arrays, so check if array exists and has value
            $passToLp = isset($_POST[$passToLpKey]) && is_array($_POST[$passToLpKey]) && !empty($_POST[$passToLpKey][0]);
            $passToOffer = isset($_POST[$passToOfferKey]) && is_array($_POST[$passToOfferKey]) && !empty($_POST[$passToOfferKey][0]);
            
            $customTokens[] = [
                'name' => trim($tokenName),
                'parameter' => $parameter,
                'placeholder' => $placeholder,
                'pass_to_lp' => $passToLp,
                'pass_to_offer' => $passToOffer
            ];
        }
        
        $data['custom_tokens'] = $customTokens;
        
        error_log('Parsed custom tokens: ' . print_r($customTokens, true));
        error_log('Custom tokens count: ' . count($customTokens));
        
        // Parse redirect rules
        $redirectRules = [];
        $ruleTokens = $_POST['redirect_rule_token'] ?? [];
        $ruleOperators = $_POST['redirect_rule_operator'] ?? [];
        $ruleValues = $_POST['redirect_rule_value'] ?? [];
        $ruleUrls = $_POST['redirect_rule_url'] ?? [];
        $ruleCaseSensitive = $_POST['redirect_rule_case_sensitive'] ?? [];
        
        $parseRedirectTokenIdentifier = static function (string $tokenIdentifier): array {
            $tokenParts = explode(':', $tokenIdentifier, 3);
            $tokenName = '';
            $tokenSource = '';
            if (count($tokenParts) === 2) {
                $tokenName = $tokenParts[1];
                $tokenSource = $tokenParts[0];
            } elseif (count($tokenParts) === 3) {
                $tokenName = $tokenParts[2];
                $tokenSource = $tokenParts[0] . ':' . $tokenParts[1];
            } else {
                $tokenName = $tokenIdentifier;
            }

            return [trim($tokenName), trim($tokenSource)];
        };

        foreach ($ruleTokens as $idx => $tokenIdentifier) {
            $operator = trim((string) ($ruleOperators[$idx] ?? ''));
            $ruleValue = (string) ($ruleValues[$idx] ?? '');
            $ruleUrl = trim((string) ($ruleUrls[$idx] ?? ''));
            // Empty match value OK for is_empty / is_not_empty / not_equals (has param) / equals "" (missing).
            $valueAllowedEmpty = \SimpleKuma\Tracking\RedirectRuleOperators::valueOptional($operator);
            if (
                empty($tokenIdentifier)
                || $operator === ''
                || $ruleUrl === ''
                || ($ruleValue === '' && !$valueAllowedEmpty)
            ) {
                continue;
            }

            [$tokenName, $tokenSource] = $parseRedirectTokenIdentifier((string) $tokenIdentifier);
            if ($tokenName === '') {
                continue;
            }

            $executeOn = [];
            $executeOnKey = 'redirect_rule_execute_on_' . $idx;
            if (isset($_POST[$executeOnKey]) && is_array($_POST[$executeOnKey])) {
                $executeOn = $_POST[$executeOnKey];
            }
            if (empty($executeOn)) {
                continue;
            }

            $conditions = [[
                'token_name' => $tokenName,
                'token_source' => $tokenSource,
                'operator' => $operator,
                'value' => trim($ruleValue),
                'case_sensitive' => !empty($ruleCaseSensitive[$idx]),
            ]];

            // Extra AND conditions (optional): redirect_rule_extra_*[ruleIndex][]
            $extraTokens = $_POST['redirect_rule_extra_token'][$idx] ?? [];
            $extraOperators = $_POST['redirect_rule_extra_operator'][$idx] ?? [];
            $extraValues = $_POST['redirect_rule_extra_value'][$idx] ?? [];
            $extraCase = $_POST['redirect_rule_extra_case_sensitive'][$idx] ?? [];
            if (is_array($extraTokens)) {
                foreach ($extraTokens as $ei => $extraTokenId) {
                    $extraTokenId = (string) $extraTokenId;
                    $extraOp = trim((string) ($extraOperators[$ei] ?? ''));
                    $extraVal = (string) ($extraValues[$ei] ?? '');
                    $extraEmptyOk = \SimpleKuma\Tracking\RedirectRuleOperators::valueOptional($extraOp);
                    if ($extraTokenId === '' || $extraOp === '' || ($extraVal === '' && !$extraEmptyOk)) {
                        continue;
                    }
                    [$extraName, $extraSource] = $parseRedirectTokenIdentifier($extraTokenId);
                    if ($extraName === '') {
                        continue;
                    }
                    $conditions[] = [
                        'token_name' => $extraName,
                        'token_source' => $extraSource,
                        'operator' => $extraOp,
                        'value' => trim($extraVal),
                        'case_sensitive' => !empty($extraCase[$ei]),
                    ];
                }
            }

            $redirectRules[] = \SimpleKuma\Tracking\RedirectRuleConditions::withLegacyFields([
                'redirect_url' => $ruleUrl,
                'execute_on' => $executeOn,
            ], $conditions);
        }
        
        $data['redirect_rules'] = $redirectRules;
        
        error_log('Parsed redirect rules: ' . print_r($redirectRules, true));
        error_log('Redirect rules count: ' . count($redirectRules));
        error_log('Data array keys before validation: ' . print_r(array_keys($data), true));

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

        // Whop Ads: exactly one enabled landing page (ad destination = that LP URL)
        if (empty($errors) && is_array($tsData ?? null)
            && trim((string) ($tsData['provider_key'] ?? '')) === 'whop'
            && in_array($flowType, ['LP', 'Split'], true)
        ) {
            $enabledWhopLps = [];
            if ($flowType === 'LP') {
                $lpRows = is_array($rotation['landing_pages'] ?? null) ? $rotation['landing_pages'] : [];
            } else {
                $lpRows = is_array($rotation['lp_path']['landing_pages'] ?? null)
                    ? $rotation['lp_path']['landing_pages']
                    : [];
            }
            foreach ($lpRows as $lpRow) {
                if (!empty($lpRow['enabled']) && !empty($lpRow['id'])) {
                    $enabledWhopLps[] = (int) $lpRow['id'];
                }
            }
            if (count($enabledWhopLps) === 0) {
                $errors['landing_pages'] = 'Whop Ads campaigns require exactly one landing page (the ad destination).';
            } elseif (count($enabledWhopLps) > 1) {
                $errors['landing_pages'] = 'Whop Ads campaigns allow only one landing page. Remove extra LPs or switch traffic source.';
            }
        }
        
        error_log('Validation errors: ' . print_r($errors, true));
        error_log('Action before update check: ' . $action);
        error_log('ID before update check: ' . ($id ?? 'null'));

    if (empty($errors)) {
            // Check permissions before create/update
            if ($action === 'add' && $permission && !$permission->hasPermission(Permission::PERM_CAMPAIGN_CREATE) && !$hasNoRoles) {
                $errors['general'] = 'You do not have permission to create campaigns';
            } elseif ($action === 'edit' && (!$permission || !$permission->hasPermission(Permission::PERM_CAMPAIGN_EDIT))) {
                $errors['general'] = 'You do not have permission to edit campaigns';
            }
        }
        
        if (empty($errors)) {
            // Check if this is an edit operation
            if ($action === 'edit' && $id) {
                error_log('Attempting to update campaign ID: ' . $id);
                try {
                if ($campaign->update($id, $data)) {
                    // Save custom postback selections
                    $customPostbackIds = !empty($_POST['custom_postback_ids']) && is_array($_POST['custom_postback_ids']) 
                        ? array_map('intval', $_POST['custom_postback_ids']) 
                        : [];
                    $customPostback->setForCampaign($id, $customPostbackIds);
                    (new \SimpleKuma\Honeycomb\HoneycombCampaignFields($db))->saveFromPost($id, $_POST);
                    
                    // Handle slug management
                    $campaignSlug = new \SimpleKuma\Entity\CampaignSlug($db);
                    $slugIds = !empty($_POST['slug_id']) && is_array($_POST['slug_id']) ? array_map('intval', $_POST['slug_id']) : [];
                    $slugs = !empty($_POST['slug']) && is_array($_POST['slug']) ? $_POST['slug'] : [];
                    $slugLabels = !empty($_POST['slug_label']) && is_array($_POST['slug_label']) ? $_POST['slug_label'] : [];
                    
                    // Get existing slugs for this campaign
                    $existingSlugIds = [];
                    $existingSlugs = $campaignSlug->getByCampaignId($id);
                    foreach ($existingSlugs as $existing) {
                        $existingSlugIds[] = (int)$existing['id'];
                    }
                    
                    // Process each slug
                    foreach ($slugs as $idx => $slug) {
                        $slug = trim($slug);
                        $slugLabel = isset($slugLabels[$idx]) ? trim($slugLabels[$idx]) : '';
                        
                        // Skip empty slugs
                        if (empty($slug) || empty($slugLabel)) {
                            continue;
                        }
                        
                        $slugId = isset($slugIds[$idx]) && $slugIds[$idx] > 0 ? (int)$slugIds[$idx] : null;
                        
                        if ($slugId && in_array($slugId, $existingSlugIds, true)) {
                            // Update existing slug
                            try {
                                $campaignSlug->update($slugId, $slug, $slugLabel);
                            } catch (\InvalidArgumentException $e) {
                                $errors['slugs'] = $errors['slugs'] ?? [];
                                $errors['slugs'][] = "Slug '{$slug}': " . $e->getMessage();
                                error_log('Error updating slug: ' . $e->getMessage());
                            } catch (Exception $e) {
                                $errors['slugs'] = $errors['slugs'] ?? [];
                                $errors['slugs'][] = "Slug '{$slug}': " . $e->getMessage();
                                error_log('Error updating slug: ' . $e->getMessage());
                            }
                        } else {
                            // Create new slug
                            try {
                                $campaignSlug->create($id, $slug, $slugLabel);
                            } catch (\InvalidArgumentException $e) {
                                $errors['slugs'] = $errors['slugs'] ?? [];
                                $errors['slugs'][] = "Slug '{$slug}': " . $e->getMessage();
                                error_log('Error creating slug: ' . $e->getMessage());
                            } catch (Exception $e) {
                                $errors['slugs'] = $errors['slugs'] ?? [];
                                $errors['slugs'][] = "Slug '{$slug}': " . $e->getMessage();
                                error_log('Error creating slug: ' . $e->getMessage());
                            }
                        }
                    }
                    
                    // Delete slugs that were removed (exist in DB but not in POST)
                    foreach ($existingSlugIds as $existingSlugId) {
                        if (!in_array($existingSlugId, $slugIds, true)) {
                            $campaignSlug->delete($existingSlugId);
                        }
                    }
                    
                    error_log('Campaign updated successfully');
                    // Redirect back to edit screen to prevent re-submission
                    header('Location: ?page=campaigns&action=edit&id=' . $id . '&success=updated');
                    exit;
            } else {
                    $errors['general'] = 'Failed to update campaign: ' . $db->error;
                    error_log('Failed to update campaign: ' . $db->error);
                    }
                } catch (Exception $e) {
                    $errors['general'] = 'Error updating campaign: ' . $e->getMessage();
                    error_log('Error updating campaign: ' . $e->getMessage());
            }
        } else {
                // This is a create operation (not edit)
                try {
                    $newId = $campaign->create($data);
                    if ($newId > 0) {
                        // Save custom postback selections
                        $customPostbackIds = !empty($_POST['custom_postback_ids']) && is_array($_POST['custom_postback_ids']) 
                            ? array_map('intval', $_POST['custom_postback_ids']) 
                            : [];
                        $customPostback->setForCampaign($newId, $customPostbackIds);
                        (new \SimpleKuma\Honeycomb\HoneycombCampaignFields($db))->saveFromPost($newId, $_POST);
                        
                        // Handle slug creation
                        $campaignSlug = new \SimpleKuma\Entity\CampaignSlug($db);
                        $slugs = !empty($_POST['slug']) && is_array($_POST['slug']) ? $_POST['slug'] : [];
                        $slugLabels = !empty($_POST['slug_label']) && is_array($_POST['slug_label']) ? $_POST['slug_label'] : [];
                        
                        foreach ($slugs as $idx => $slug) {
                            $slug = trim($slug);
                            $slugLabel = isset($slugLabels[$idx]) ? trim($slugLabels[$idx]) : '';
                            
                            // Skip empty slugs
                            if (empty($slug) || empty($slugLabel)) {
                                continue;
                            }
                            
                            try {
                                $campaignSlug->create($newId, $slug, $slugLabel);
                            } catch (\InvalidArgumentException $e) {
                                $errors['slugs'] = $errors['slugs'] ?? [];
                                $errors['slugs'][] = "Slug '{$slug}': " . $e->getMessage();
                                error_log('Error creating slug: ' . $e->getMessage());
                            } catch (Exception $e) {
                                $errors['slugs'] = $errors['slugs'] ?? [];
                                $errors['slugs'][] = "Slug '{$slug}': " . $e->getMessage();
                                error_log('Error creating slug: ' . $e->getMessage());
                            }
                        }
                        
                        $success = 'Campaign created successfully';
                $action = 'list';
            } else {
                        $errors['general'] = 'Failed to create campaign: ' . $db->error;
                    }
                } catch (Exception $e) {
                    $errors['general'] = 'Error creating campaign: ' . $e->getMessage();
                }
            }
        } else {
            $errors['general'] = 'Please fix the validation errors';
        }
        
        // If there are slug errors, add them to general errors for display
        if (!empty($errors['slugs'])) {
            $errors['general'] = ($errors['general'] ?? 'Please fix the validation errors') . ' ' . implode(' ', $errors['slugs']);
        }
    }
    } // end CSRF-validated POST body
}

$editCampaign = null;
$editRotation = [];
if ($action === 'edit' && $id) {
    $editCampaign = $campaign->getById($id);
    if ($editCampaign) {
        $editRotation = $editCampaign['rotation_json'] ?? [];
        // Debug: Log what we're loading for edit
        error_log('Edit mode - Campaign ID: ' . $id . ', Flow type: ' . ($editCampaign['flow_type'] ?? 'unknown') . ', Rotation structure: ' . print_r($editRotation, true));
    }
}

// Form catalogs are only needed for add/edit — skip on list for faster first paint
$trafficSources = [];
$offers = [];
$landingPages = [];
$campaignGroups = [];
$facebookIntegrations = [];
$facebookMarketingIntegrations = [];
$allFacebookAdAccounts = [];
$googleAdsIntegrations = [];
$allCustomPostbacks = [];
$verifiedTrackingDomains = [];
$firstSelectableTrafficSource = null;
$honeycombAddonsByProvider = [];
$honeycombBindingsBySlug = [];
$honeycombCampaignFieldProviders = [];
$whopBizAccountId = '';
$ringbaAddonEnabled = false;
$ringbaBindingExtra = [
    'enabled' => false,
    'js_tag_id' => '',
    'click_param' => 'click_id',
    'number_to_replace' => '',
];
$isLegacyAutoDetectCampaign = $action === 'edit' && $editCampaign && empty($editCampaign['traffic_source_id']);

if ($action !== 'list') {
    $trafficSources = $trafficSource->getAll();
    $offers = $offer->getAll();
    $landingPages = $landingPage->getAll();
    $campaignGroups = $campaignGroup->getAll();
    $facebookIntegrations = $facebookCapi->getAll();
    $facebookMarketingIntegrations = $facebookMarketing->getAllIncludingPaused();
    require_once __DIR__ . '/../src/Entity/FacebookMarketingAdAccount.php';
    $facebookAdAccountEntity = new \SimpleKuma\Entity\FacebookMarketingAdAccount($db);
    $allFacebookAdAccounts = $facebookAdAccountEntity->getAll();
    $googleAdsIntegrations = $googleAds->getAll();
    $allCustomPostbacks = $customPostback->getAll();
    $verifiedTrackingDomains = $trackingDomain->getVerified();
    $firstSelectableTrafficSource = TrafficSourceReleaseHelper::getFirstSelectable($trafficSources);
    $honeyFields = new \SimpleKuma\Honeycomb\HoneycombCampaignFields($db);
    $honeycombAddonsByProvider = $honeyFields->enabledByProviderKey();
    $honeycombCampaignFieldProviders = $honeyFields->campaignFieldsProviders();
    foreach ($honeycombCampaignFieldProviders as $honeyProvider) {
        if ($honeyProvider->addonSlug() === 'ringba') {
            $ringbaAddonEnabled = true;
            break;
        }
    }
    if ($action === 'edit' && !empty($editCampaign['id'])) {
        foreach ($honeycombCampaignFieldProviders as $honeyProvider) {
            $slug = $honeyProvider->addonSlug();
            $honeycombBindingsBySlug[$slug] = $honeyFields->bindingForCampaign((int) $editCampaign['id'], $slug);
        }
        $rb = $honeycombBindingsBySlug['ringba'] ?? null;
        if (is_array($rb)) {
            $rbExtra = is_array($rb['extra'] ?? null) ? $rb['extra'] : [];
            $ringbaBindingExtra = [
                'enabled' => !empty($rbExtra['enabled']),
                'js_tag_id' => (string) ($rbExtra['js_tag_id'] ?? ''),
                'click_param' => (string) ($rbExtra['click_param'] ?? 'click_id'),
                'number_to_replace' => (string) ($rbExtra['number_to_replace'] ?? ''),
            ];
        }
    }
    // Whop Ads: biz_ for campaign-editor copy snippets
    if (isset($honeycombAddonsByProvider['whop'])) {
        $whopCredStore = new \SimpleKuma\Honeycomb\CredentialStore($db);
        foreach ($whopCredStore->listByAddon('whop-ads') as $whopMeta) {
            if (($whopMeta['status'] ?? '') !== 'active') {
                continue;
            }
            $whopFull = $whopCredStore->getById((int) ($whopMeta['id'] ?? 0), true);
            $whopPayload = is_array($whopFull['payload'] ?? null) ? $whopFull['payload'] : [];
            $whopBizAccountId = trim((string) ($whopPayload['account_id'] ?? ''));
            if ($whopBizAccountId !== '') {
                break;
            }
        }
    }
}

// Initialize CampaignSlug entity
$campaignSlug = new \SimpleKuma\Entity\CampaignSlug($db);

// Load existing slugs if editing
$existingSlugs = [];
if ($action === 'edit' && $id) {
    $existingSlugs = $campaignSlug->getByCampaignId($id);
}

// Get selected custom postbacks for this campaign (if editing)
$selectedCustomPostbackIds = [];
if ($editCampaign && isset($editCampaign['id'])) {
    $selectedCustomPostbacks = $customPostback->getForCampaign((int)$editCampaign['id']);
    $selectedCustomPostbackIds = array_column($selectedCustomPostbacks, 'id');
}

// Don't close DB connection here - it may be needed by the layout
// $db->close();
?>

<div class="campaigns-page">
<div class="page-header">
    <h1 class="page-title">Campaigns</h1>
    <p class="page-description">Create and manage your tracking campaigns.</p>
</div>

<?php if ($success): ?>
<div style="background: var(--accent-soft); color: var(--accent-hover); padding: 15px; border-radius: 4px; margin-bottom: 20px; border-left: 4px solid var(--color-success);">
        ✅ <?= htmlspecialchars($success) ?>
    </div>
<?php endif; ?>

<?php if (!empty($errors)): ?>
<div style="background: #f8d7da; color: #721c24; padding: 15px; border-radius: 4px; margin-bottom: 20px; border-left: 4px solid #d32f2f;">
    <strong>⚠️ Errors:</strong><br>
    <?php foreach ($errors as $field => $error): ?>
        • <?= htmlspecialchars($error) ?><br>
    <?php endforeach; ?>
    </div>
<?php endif; ?>

<?php if ($action === 'list'): ?>
    <?php
    $listPageSlug = ($GLOBALS['currentPage'] ?? 'campaign-list') === 'campaigns' ? 'campaigns' : 'campaign-list';
    $canCreateCampaign = (!$permission || $permission->hasPermission(Permission::PERM_CAMPAIGN_CREATE) || $hasNoRoles);
    ?>
    <div class="card">
        <div class="card-header">
            <h2 class="card-title">Your Campaigns</h2>
            <?php if ($canCreateCampaign): ?>
            <a href="?page=campaign-create" class="btn btn-primary campaign-filter-create-desktop">+ Create Campaign</a>
            <?php endif; ?>
        </div>
        <div class="card-body">
            <?php
            // Date range for performance stats - default to today in user's timezone (must be defined before preset detection)
            $todayInUserTz = Formatter::getTodayInTimezone($userTimezone);
            $dateFrom = $_GET['date_from'] ?? $todayInUserTz;
            $dateTo = $_GET['date_to'] ?? $todayInUserTz;

            // Campaign status filter: active, paused, archived (shared preference with dashboard)
            $statusFilterRaw = $_GET['status_filter'] ?? [];
            if (!is_array($statusFilterRaw)) {
                $statusFilterRaw = $statusFilterRaw !== '' ? [$statusFilterRaw] : [];
            }
            $validStatuses = ['active', 'paused', 'archived'];
            $allowedStatuses = array_values(array_intersect($statusFilterRaw, $validStatuses));
            if (count($allowedStatuses) === 0 || count($allowedStatuses) === 3) {
                $allowedStatuses = null; // show all
            }
            ?>
            
            <!-- Filter Campaigns -->
            <?php
            // Determine which preset is active (using user's timezone)
            $activePreset = null;
            try {
                $tz = new DateTimeZone($userTimezone);
                $now = new DateTime('now', $tz);
                $today = $now->format('Y-m-d');

                $yesterdayDt = clone $now;
                $yesterdayDt->modify('-1 day');
                $yesterday = $yesterdayDt->format('Y-m-d');

                $last7Dt = clone $now;
                $last7Dt->modify('-6 days');
                $last7Start = $last7Dt->format('Y-m-d');

                $last14Dt = clone $now;
                $last14Dt->modify('-13 days');
                $last14Start = $last14Dt->format('Y-m-d');

                $last30Dt = clone $now;
                $last30Dt->modify('-29 days');
                $last30Start = $last30Dt->format('Y-m-d');

                $lastMonthStartDt = clone $now;
                $lastMonthStartDt->modify('first day of last month');
                $lastMonthStart = $lastMonthStartDt->format('Y-m-d');

                $lastMonthEndDt = clone $now;
                $lastMonthEndDt->modify('last day of last month');
                $lastMonthEnd = $lastMonthEndDt->format('Y-m-d');

                $thisMonthStartDt = clone $now;
                $thisMonthStartDt->modify('first day of this month');
                $thisMonthStart = $thisMonthStartDt->format('Y-m-d');

                // All time preset: 2025-01-01 to today
                $allTimeStart = '2025-01-01';
            } catch (Exception $e) {
                // Fallback to server timezone
                $today = date('Y-m-d');
                $yesterday = date('Y-m-d', strtotime('-1 day'));
                $last7Start = date('Y-m-d', strtotime('-6 days'));
                $last14Start = date('Y-m-d', strtotime('-13 days'));
                $last30Start = date('Y-m-d', strtotime('-29 days'));
                $lastMonthStart = date('Y-m-01', strtotime('first day of last month'));
                $lastMonthEnd = date('Y-m-t', strtotime('last month'));
                $thisMonthStart = date('Y-m-01');
                $allTimeStart = '2025-01-01';
            }

            if ($dateFrom === $today && $dateTo === $today) {
                $activePreset = 'today';
            } elseif ($dateFrom === $yesterday && $dateTo === $yesterday) {
                $activePreset = 'yesterday';
            } elseif ($dateFrom === $last7Start && $dateTo === $today) {
                $activePreset = 'last7';
            } elseif ($dateFrom === $last14Start && $dateTo === $today) {
                $activePreset = 'last14';
            } elseif ($dateFrom === $last30Start && $dateTo === $today) {
                $activePreset = 'last30';
            } elseif ($dateFrom === $lastMonthStart && $dateTo === $lastMonthEnd) {
                $activePreset = 'lastmonth';
            } elseif ($dateFrom === $thisMonthStart && $dateTo === $today) {
                $activePreset = 'thismonth';
            } elseif ($dateFrom === $allTimeStart && $dateTo === $today) {
                $activePreset = 'alltime';
            }

            $statusActiveChecked = ($allowedStatuses === null || in_array('active', $allowedStatuses, true));
            $statusPausedChecked = ($allowedStatuses === null || in_array('paused', $allowedStatuses, true));
            $statusArchivedChecked = ($allowedStatuses === null || in_array('archived', $allowedStatuses, true));
            ?>
            <div class="campaign-filter-wrap">
                <div class="campaign-filter-panel" id="campaign-filter-panel">
                    <?php if ($canCreateCampaign): ?>
                    <a href="?page=campaign-create" class="campaign-filter-create campaign-filter-create-mobile">+ Create Campaign</a>
                    <?php endif; ?>

                        <form method="get" action="" id="campaign-list-date-filter-form" class="campaign-filter-form">
                        <input type="hidden" name="page" value="<?= htmlspecialchars($listPageSlug) ?>">
                        <?php
                        // Preserve list sort / page-size across date/status Apply (reset to page 1).
                        $preserveSort = (string)($_GET['campaigns_sort'] ?? '');
                        $preserveDir = (string)($_GET['campaigns_dir'] ?? '');
                        $preservePerPage = strtolower(trim((string)($_GET['campaigns_per_page'] ?? '25')));
                        if (!in_array($preservePerPage, ['25', '50', 'all', '0'], true)) {
                            $preservePerPage = '25';
                        }
                        if ($preservePerPage === '0') {
                            $preservePerPage = 'all';
                        }
                        $preserveSearchQ = trim((string)($_GET['campaigns_q'] ?? ''));
                        if ($preserveSort !== ''): ?>
                        <input type="hidden" name="campaigns_sort" value="<?= htmlspecialchars($preserveSort) ?>">
                        <?php endif;
                        if ($preserveDir !== ''): ?>
                        <input type="hidden" name="campaigns_dir" value="<?= htmlspecialchars($preserveDir) ?>">
                        <?php endif; ?>
                        <input type="hidden" name="campaigns_per_page" id="campaign-list-preserve-per-page" value="<?= htmlspecialchars($preservePerPage) ?>">
                        <?php if ($preserveSearchQ !== ''): ?>
                        <input type="hidden" name="campaigns_q" value="<?= htmlspecialchars($preserveSearchQ) ?>">
                        <?php endif; ?>

                        <div class="campaign-filter-section campaign-filter-section--presets">
                            <div class="campaign-filter-label campaign-filter-label--mobile">Date Presets</div>
                            <div class="campaign-date-presets campaign-date-presets--wrap" role="group" aria-label="Date presets">
                                <button type="button" class="campaign-preset-btn<?= $activePreset === 'today' ? ' is-active' : '' ?>" data-preset="today" onclick="setDateRange('today')">Today</button>
                                <button type="button" class="campaign-preset-btn<?= $activePreset === 'yesterday' ? ' is-active' : '' ?>" data-preset="yesterday" onclick="setDateRange('yesterday')">Yesterday</button>
                                <button type="button" class="campaign-preset-btn<?= $activePreset === 'last7' ? ' is-active' : '' ?>" data-preset="last7" onclick="setDateRange('last7')">7d</button>
                                <button type="button" class="campaign-preset-btn<?= $activePreset === 'last14' ? ' is-active' : '' ?>" data-preset="last14" onclick="setDateRange('last14')">14d</button>
                                <button type="button" class="campaign-preset-btn<?= $activePreset === 'last30' ? ' is-active' : '' ?>" data-preset="last30" onclick="setDateRange('last30')">30d</button>
                                <button type="button" class="campaign-preset-btn<?= $activePreset === 'lastmonth' ? ' is-active' : '' ?>" data-preset="lastmonth" onclick="setDateRange('lastmonth')">Last Mo</button>
                                <button type="button" class="campaign-preset-btn<?= $activePreset === 'thismonth' ? ' is-active' : '' ?>" data-preset="thismonth" onclick="setDateRange('thismonth')">This Mo</button>
                                <button type="button" class="campaign-preset-btn<?= $activePreset === 'alltime' ? ' is-active' : '' ?>" data-preset="alltime" onclick="setDateRange('alltime')">ALL TIME</button>
                            </div>
                        </div>

                        <div class="campaign-filter-section campaign-filter-section--range">
                            <div class="campaign-filter-label campaign-filter-label--mobile">Custom Date Range</div>
                            <div class="campaign-filter-label campaign-filter-label--desktop">Custom Range:</div>
                            <div class="campaign-filter-dates">
                                <label class="campaign-filter-date-field" for="date_from">
                                    <span class="campaign-filter-date-icon" aria-hidden="true">
                                        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                                    </span>
                                    <input type="date" name="date_from" id="date_from" value="<?= htmlspecialchars($dateFrom) ?>">
                                </label>
                                <span class="campaign-filter-to">to</span>
                                <div class="campaign-filter-dates-row">
                                    <label class="campaign-filter-date-field" for="date_to">
                                        <span class="campaign-filter-date-icon" aria-hidden="true">
                                            <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
                                        </span>
                                        <input type="date" name="date_to" id="date_to" value="<?= htmlspecialchars($dateTo) ?>">
                                    </label>
                                    <button type="submit" class="campaign-filter-apply campaign-filter-apply--desktop">
                                        Apply Filters
                                    </button>
                                    <a href="?page=<?= htmlspecialchars($listPageSlug) ?>" class="campaign-filter-reset">Reset</a>
                                </div>
                            </div>
                        </div>

                        <div class="campaign-filter-section campaign-filter-section--status">
                            <div class="campaign-filter-label campaign-filter-label--mobile">Show Status</div>
                            <div class="campaign-filter-label campaign-filter-label--desktop">Show:</div>
                            <div class="campaign-status-cards" role="group" aria-label="Campaign status">
                                <label class="campaign-status-card<?= $statusActiveChecked ? ' is-checked' : '' ?>">
                                    <span class="campaign-status-card__label">Active</span>
                                    <span class="campaign-status-check" aria-hidden="true"></span>
                                    <input type="checkbox" name="status_filter[]" value="active" class="campaign-status-input"<?= $statusActiveChecked ? ' checked' : '' ?>>
                                </label>
                                <label class="campaign-status-card<?= $statusPausedChecked ? ' is-checked' : '' ?>">
                                    <span class="campaign-status-card__label">Paused</span>
                                    <span class="campaign-status-check" aria-hidden="true"></span>
                                    <input type="checkbox" name="status_filter[]" value="paused" class="campaign-status-input"<?= $statusPausedChecked ? ' checked' : '' ?>>
                                </label>
                                <label class="campaign-status-card<?= $statusArchivedChecked ? ' is-checked' : '' ?>">
                                    <span class="campaign-status-card__label">Archived</span>
                                    <span class="campaign-status-check" aria-hidden="true"></span>
                                    <input type="checkbox" name="status_filter[]" value="archived" class="campaign-status-input"<?= $statusArchivedChecked ? ' checked' : '' ?>>
                                </label>
                            </div>
                        </div>

                        <div class="campaign-filter-actions campaign-filter-actions--mobile">
                            <button type="submit" class="campaign-filter-apply campaign-filter-apply--mobile">
                                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><polygon points="22 3 2 3 10 12.46 10 19 14 21 14 12.46 22 3"/></svg>
                                Apply Filters
                            </button>
                        </div>
                    </form>
                </div>
            </div>
            
            <script>
                // Pre-calculated dates in user's timezone (from PHP)
                const datePresets = {
                    today: '<?= $today ?>',
                    yesterday: '<?= $yesterday ?>',
                    last7Start: '<?= $last7Start ?>',
                    last14Start: '<?= $last14Start ?>',
                    last30Start: '<?= $last30Start ?>',
                    lastMonthStart: '<?= $lastMonthStart ?>',
                    lastMonthEnd: '<?= $lastMonthEnd ?>',
                    thisMonthStart: '<?= $thisMonthStart ?>',
                    allTimeStart: '<?= $allTimeStart ?>'
                };
                
                function setDateRange(preset) {
                    const form = document.getElementById('campaign-list-date-filter-form');
                    const dateFromInput = document.getElementById('date_from');
                    const dateToInput = document.getElementById('date_to');
                    if (!form || !dateFromInput || !dateToInput) return;
                    let fromDate, toDate;
                    
                    switch(preset) {
                        case 'today':
                            fromDate = datePresets.today;
                            toDate = datePresets.today;
                            break;
                        case 'yesterday':
                            fromDate = datePresets.yesterday;
                            toDate = datePresets.yesterday;
                            break;
                        case 'last7':
                            fromDate = datePresets.last7Start;
                            toDate = datePresets.today;
                            break;
                        case 'last14':
                            fromDate = datePresets.last14Start;
                            toDate = datePresets.today;
                            break;
                        case 'last30':
                            fromDate = datePresets.last30Start;
                            toDate = datePresets.today;
                            break;
                        case 'lastmonth':
                            fromDate = datePresets.lastMonthStart;
                            toDate = datePresets.lastMonthEnd;
                            break;
                        case 'thismonth':
                            fromDate = datePresets.thisMonthStart;
                            toDate = datePresets.today;
                            break;
                        case 'alltime':
                            fromDate = datePresets.allTimeStart;
                            toDate = datePresets.today;
                            break;
                    }
                    
                    dateFromInput.value = fromDate;
                    dateToInput.value = toDate;

                    form.querySelectorAll('.campaign-preset-btn').forEach(function (btn) {
                        btn.classList.toggle('is-active', btn.getAttribute('data-preset') === preset);
                    });

                    form.submit();
                }

                (function () {
                    var form = document.getElementById('campaign-list-date-filter-form');
                    if (!form) return;
                    form.querySelectorAll('.campaign-status-card input[type="checkbox"]').forEach(function (cb) {
                        cb.addEventListener('change', function () {
                            var card = cb.closest('.campaign-status-card');
                            if (card) card.classList.toggle('is-checked', cb.checked);
                        });
                    });
                })();
            </script>
            <?php
            // Reuse existing DB connection when possible; list only needs campaign metadata
            if (!isset($db) || !($db instanceof mysqli) || $db->connect_errno) {
                $db = new mysqli(DB_HOST, DB_USER, DB_PASSWORD, DB_NAME);
                $campaign = new \SimpleKuma\Entity\Campaign($db);
            }

            $campaignsListPage = max(1, (int)($_GET['campaigns_page'] ?? 1));
            // Accept all / 0 / All (any case). Anything else must be 25 or 50.
            $perPageParam = $_GET['campaigns_per_page'] ?? '25';
            if (is_array($perPageParam)) {
                $perPageParam = (string) (end($perPageParam) ?: '25');
            }
            $perPageRaw = strtolower(trim((string) $perPageParam));
            $campaignsShowAll = ($perPageRaw === 'all' || $perPageRaw === '0');
            if ($campaignsShowAll) {
                $perPageRaw = 'all';
                $campaignsPerPage = PHP_INT_MAX;
            } elseif (in_array($perPageRaw, ['25', '50'], true)) {
                $campaignsPerPage = (int) $perPageRaw;
            } else {
                $campaignsPerPage = 25;
                $perPageRaw = '25';
            }

            $metricSortKeys = ['id', 'views', 'clicks', 'conv', 'cost', 'revenue', 'profit', 'roi'];
            $stringSortKeys = ['name', 'traffic_source', 'flow_type', 'status'];
            $allowedSortKeys = array_merge($stringSortKeys, $metricSortKeys);
            $campaignsSortKey = (string)($_GET['campaigns_sort'] ?? '');
            if (!in_array($campaignsSortKey, $allowedSortKeys, true)) {
                $campaignsSortKey = '';
            }
            $campaignsSortDir = strtolower((string)($_GET['campaigns_dir'] ?? ''));
            if ($campaignsSortDir !== 'asc' && $campaignsSortDir !== 'desc') {
                $campaignsSortDir = $campaignsSortKey !== '' && in_array($campaignsSortKey, $metricSortKeys, true)
                    ? 'desc'
                    : 'asc';
            }

            $allCampaigns = $campaign->getAll();
            if ($allowedStatuses !== null) {
                $allCampaigns = array_values(array_filter(
                    $allCampaigns,
                    static function (array $camp) use ($allowedStatuses): bool {
                        return in_array($camp['status'] ?? 'active', $allowedStatuses, true);
                    }
                ));
            }

            // Global search across the full filtered set (before sort + pagination).
            $campaignsSearchQ = trim((string)($_GET['campaigns_q'] ?? ''));
            if (strlen($campaignsSearchQ) > 200) {
                $campaignsSearchQ = substr($campaignsSearchQ, 0, 200);
            }
            if ($campaignsSearchQ !== '') {
                $qLower = strtolower($campaignsSearchQ);
                $allCampaigns = array_values(array_filter(
                    $allCampaigns,
                    static function (array $camp) use ($qLower): bool {
                        $trafficLabel = (empty($camp['traffic_source_id']) || empty($camp['traffic_source_name']))
                            ? 'Auto Detected'
                            : (string)$camp['traffic_source_name'];
                        $hay = strtolower(
                            ($camp['name'] ?? '') . ' ' .
                            ($camp['tags'] ?? '') . ' #' .
                            ($camp['id'] ?? '') . ' ' .
                            $trafficLabel . ' ' .
                            ($camp['campaign_group_name'] ?? '') . ' ' .
                            ($camp['flow_type'] ?? '') . ' ' .
                            ($camp['status'] ?? '') . ' ' .
                            ($camp['campaign_key'] ?? '')
                        );
                        return strpos($hay, $qLower) !== false;
                    }
                ));
            }

            $emptyStats = [
                'views' => 0,
                'lp_clicks' => 0,
                'direct_clicks' => 0,
                'conversions' => 0,
                'cost' => 0,
                'revenue' => 0,
                'profit' => 0,
                'roi' => 0,
            ];

            // Global metric sort needs stats for the full filtered set before pagination.
            $statsPreloaded = false;
            if ($campaignsSortKey !== '' && in_array($campaignsSortKey, $metricSortKeys, true) && $allCampaigns !== []) {
                $sortIds = array_map(static fn (array $c): int => (int)$c['id'], $allCampaigns);
                $statsMap = (new CampaignListStatsService($db))->loadStatsForCampaignIds(
                    $sortIds,
                    $dateFrom,
                    $dateTo,
                    $userTimezone
                );
                foreach ($allCampaigns as &$camp) {
                    $cid = (int)$camp['id'];
                    $camp['stats'] = $statsMap[$cid] ?? $emptyStats;
                    $camp['slugs'] = [];
                }
                unset($camp);
                $statsPreloaded = true;
            } else {
                foreach ($allCampaigns as &$camp) {
                    $camp['stats'] = $emptyStats;
                    $camp['slugs'] = [];
                }
                unset($camp);
            }

            $campaignListSortValue = static function (array $camp, string $key) {
                $stats = $camp['stats'] ?? [];
                switch ($key) {
                    case 'id':
                        return (float)($camp['id'] ?? 0);
                    case 'name':
                        return strtolower((string)($camp['name'] ?? ''));
                    case 'traffic_source':
                        if (empty($camp['traffic_source_id']) || empty($camp['traffic_source_name'])) {
                            return 'auto detected';
                        }
                        return strtolower((string)$camp['traffic_source_name']);
                    case 'flow_type':
                        return strtolower((string)($camp['flow_type'] ?? ''));
                    case 'status':
                        return strtolower((string)($camp['status'] ?? ''));
                    case 'views':
                        return (float)($stats['views'] ?? 0);
                    case 'clicks':
                        return (float)(($stats['lp_clicks'] ?? 0) + ($stats['direct_clicks'] ?? 0));
                    case 'conv':
                        return (float)($stats['conversions'] ?? 0);
                    case 'cost':
                        return (float)($stats['cost'] ?? 0);
                    case 'revenue':
                        return (float)($stats['revenue'] ?? 0);
                    case 'profit':
                        return (float)($stats['profit'] ?? 0);
                    case 'roi':
                        return (float)($stats['roi'] ?? 0);
                    default:
                        return 0.0;
                }
            };

            if ($campaignsSortKey !== '') {
                $sortKey = $campaignsSortKey;
                $sortDir = $campaignsSortDir;
                $isStringSort = in_array($sortKey, $stringSortKeys, true);
                usort($allCampaigns, static function (array $a, array $b) use ($campaignListSortValue, $sortKey, $sortDir, $isStringSort): int {
                    $va = $campaignListSortValue($a, $sortKey);
                    $vb = $campaignListSortValue($b, $sortKey);
                    if ($isStringSort) {
                        $cmp = strnatcasecmp((string)$va, (string)$vb);
                    } else {
                        $cmp = $va <=> $vb;
                    }
                    if ($cmp === 0) {
                        return ((int)($a['id'] ?? 0)) <=> ((int)($b['id'] ?? 0));
                    }
                    return $sortDir === 'asc' ? $cmp : -$cmp;
                });
            }

            $campaignStatsTotal = count($allCampaigns);
            $campaignsTotalPages = $campaignsShowAll
                ? 1
                : max(1, (int)ceil($campaignStatsTotal / max(1, $campaignsPerPage)));
            if ($campaignsListPage > $campaignsTotalPages) {
                $campaignsListPage = $campaignsTotalPages;
            }
            $pageOffset = $campaignsShowAll ? 0 : (($campaignsListPage - 1) * $campaignsPerPage);
            $pageCampaigns = $campaignsShowAll
                ? $allCampaigns
                : array_slice($allCampaigns, $pageOffset, $campaignsPerPage);

            // Async fill only when we did not already load metrics for a global metric sort.
            if (!$statsPreloaded) {
                foreach ($pageCampaigns as &$camp) {
                    $camp['stats'] = $emptyStats;
                    $camp['slugs'] = [];
                }
                unset($camp);
            }

            $pageCampaignIds = array_map(static fn (array $c): int => (int)$c['id'], $pageCampaigns);
            $campaignListStatsApiUrl = rtrim(APP_BASE_URL, '/') . '/api-campaign-list-stats.php'
                . '?date_from=' . rawurlencode($dateFrom)
                . '&date_to=' . rawurlencode($dateTo)
                . '&campaign_ids=' . rawurlencode(implode(',', $pageCampaignIds));

            // Group campaigns (current page only)
            $groupedCampaigns = [];
            $ungroupedCampaigns = [];
            foreach ($pageCampaigns as $camp) {
                if (!empty($camp['campaign_group_name'])) {
                    if (!isset($groupedCampaigns[$camp['campaign_group_name']])) {
                        $groupedCampaigns[$camp['campaign_group_name']] = [];
                    }
                    $groupedCampaigns[$camp['campaign_group_name']][] = $camp;
                } else {
                    $ungroupedCampaigns[] = $camp;
                }
            }

            $pageShownCount = count($pageCampaigns);
            // Keep $allCampaigns as page slice for empty check / render
            $allCampaigns = $pageCampaigns;
            $GLOBALS['campaignListStatsPreloaded'] = $statsPreloaded;

            $listStatusQuery = '';
            if ($allowedStatuses !== null) {
                foreach ($allowedStatuses as $st) {
                    $listStatusQuery .= '&status_filter[]=' . urlencode($st);
                }
            }
            $listSortQuery = '';
            if ($campaignsSortKey !== '') {
                $listSortQuery .= '&campaigns_sort=' . urlencode($campaignsSortKey)
                    . '&campaigns_dir=' . urlencode($campaignsSortDir);
            }
            $listPerPageQuery = '&campaigns_per_page=' . urlencode($perPageRaw);
            $listSearchQuery = $campaignsSearchQ !== ''
                ? '&campaigns_q=' . urlencode($campaignsSearchQ)
                : '';
            $listBaseQs = 'page=' . urlencode($listPageSlug)
                . '&date_from=' . urlencode($dateFrom)
                . '&date_to=' . urlencode($dateTo)
                . $listStatusQuery
                . $listSortQuery
                . $listPerPageQuery
                . $listSearchQuery;
            $listBaseQsNoSearch = 'page=' . urlencode($listPageSlug)
                . '&date_from=' . urlencode($dateFrom)
                . '&date_to=' . urlencode($dateTo)
                . $listStatusQuery
                . $listSortQuery
                . $listPerPageQuery;
            ?>

            <?php if ($campaignStatsTotal === 0): ?>
                <div style="text-align: center; padding: 60px; color: var(--text-muted, #64748b);">
                    <img src="<?= ASSETS_BASE_URL ?>/assets/images/campaigns.png" alt="Campaigns" style="width: 64px; height: 64px; margin-bottom: 16px;">
                    <?php if ($campaignsSearchQ !== ''): ?>
                    <p>No campaigns match “<?= htmlspecialchars($campaignsSearchQ) ?>”.</p>
                    <p style="font-size: 13px; margin-top: 8px;">
                        <a href="?<?= htmlspecialchars($listBaseQsNoSearch) ?>" class="btn btn-outline" style="padding:6px 12px; font-size:13px;">Clear search</a>
                    </p>
                    <?php elseif ($allowedStatuses !== null): ?>
                    <p>No campaigns match the selected status filters.</p>
                    <p style="font-size: 13px; margin-top: 8px;">Try enabling Active, Paused, or Archived above.</p>
                    <?php else: ?>
                    <p>No campaigns yet. Create your first campaign to start tracking!</p>
                    <?php if (!$permission || $permission->hasPermission(Permission::PERM_CAMPAIGN_CREATE) || $hasNoRoles): ?>
                    <a href="?page=campaign-create" class="btn btn-primary" style="margin-top: 20px;">+ Create Campaign</a>
                    <?php endif; ?>
                    <?php endif; ?>
                </div>
                <?php if ($campaignsSearchQ !== ''): ?>
                <!-- Keep search bar visible on empty results -->
                <div style="margin: 0 auto 24px; max-width: 450px; padding: 0 16px;">
                    <input type="text" id="campaignSearchInput" value="<?= htmlspecialchars($campaignsSearchQ) ?>"
                           placeholder="🔍 Search campaigns by name, tag, #ID, source, key…"
                           class="campaign-search-input"
                           style="width: 100%; padding: 9px 14px; border: 2px solid #ddd; border-radius: 6px; font-size: 13px; background: #fff;">
                </div>
                <script>
                    (function initCampaignListSearchEmpty() {
                        var input = document.getElementById('campaignSearchInput');
                        if (!input) return;
                        var timer = null;
                        function go() {
                            var q = (input.value || '').trim();
                            var url = new URL(window.location.href);
                            url.searchParams.set('campaigns_page', '1');
                            if (q) { url.searchParams.set('campaigns_q', q); }
                            else { url.searchParams.delete('campaigns_q'); }
                            window.location = url.toString();
                        }
                        input.addEventListener('input', function () {
                            clearTimeout(timer);
                            timer = setTimeout(go, 400);
                        });
                        input.addEventListener('keydown', function (e) {
                            if (e.key === 'Enter') {
                                e.preventDefault();
                                clearTimeout(timer);
                                go();
                            }
                        });
                    })();
                </script>
                <?php endif; ?>
            <?php else: ?>
                <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:12px; font-size:13px; color:#666; flex-wrap:wrap; gap:8px;">
                    <span><?php
                        if ($campaignsShowAll) {
                            echo 'Showing all ' . (int)$campaignStatsTotal . ' campaigns';
                        } else {
                            echo 'Showing ' . (int)$pageShownCount . ' of ' . (int)$campaignStatsTotal
                                . ' campaigns (page ' . (int)$campaignsListPage . '/' . (int)$campaignsTotalPages . ')';
                        }
                        if ($campaignsSearchQ !== '') {
                            echo ' matching “' . htmlspecialchars($campaignsSearchQ) . '”';
                        }
                    ?></span>
                    <span style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                        <form method="get" action="" id="campaigns-per-page-form" style="display:inline-flex; align-items:center; gap:6px; margin:0; font-size:12px;">
                            <input type="hidden" name="page" value="<?= htmlspecialchars($listPageSlug) ?>">
                            <input type="hidden" name="date_from" value="<?= htmlspecialchars($dateFrom) ?>">
                            <input type="hidden" name="date_to" value="<?= htmlspecialchars($dateTo) ?>">
                            <input type="hidden" name="campaigns_page" value="1">
                            <?php if ($allowedStatuses !== null): foreach ($allowedStatuses as $st): ?>
                            <input type="hidden" name="status_filter[]" value="<?= htmlspecialchars($st) ?>">
                            <?php endforeach; endif; ?>
                            <?php if ($campaignsSortKey !== ''): ?>
                            <input type="hidden" name="campaigns_sort" value="<?= htmlspecialchars($campaignsSortKey) ?>">
                            <input type="hidden" name="campaigns_dir" value="<?= htmlspecialchars($campaignsSortDir) ?>">
                            <?php endif; ?>
                            <?php if ($campaignsSearchQ !== ''): ?>
                            <input type="hidden" name="campaigns_q" value="<?= htmlspecialchars($campaignsSearchQ) ?>">
                            <?php endif; ?>
                            <label for="campaignsPerPageSelect" style="display:inline-flex; align-items:center; gap:6px; margin:0;">
                                Show
                                <select name="campaigns_per_page" id="campaignsPerPageSelect"
                                        style="padding:3px 6px; font-size:12px; border:1px solid #ddd; border-radius:4px; background:#fff;"
                                        onchange="(function(sel){ var preserve=document.getElementById('campaign-list-preserve-per-page'); if(preserve){ preserve.value=sel.value; } sel.form.submit(); })(this)">
                                    <option value="25"<?= $perPageRaw === '25' ? ' selected' : '' ?>>25</option>
                                    <option value="50"<?= $perPageRaw === '50' ? ' selected' : '' ?>>50</option>
                                    <option value="all"<?= $perPageRaw === 'all' ? ' selected' : '' ?>>All</option>
                                </select>
                            </label>
                        </form>
                        <?php if (!$campaignsShowAll && $campaignsListPage > 1): ?>
                            <a class="btn btn-outline" style="padding:4px 10px; font-size:12px;" href="?<?= htmlspecialchars($listBaseQs) ?>&campaigns_page=<?= $campaignsListPage - 1 ?>">Previous</a>
                        <?php endif; ?>
                        <?php if (!$campaignsShowAll && $campaignsListPage < $campaignsTotalPages): ?>
                            <a class="btn btn-outline" style="padding:4px 10px; font-size:12px;" href="?<?= htmlspecialchars($listBaseQs) ?>&campaigns_page=<?= $campaignsListPage + 1 ?>">Next</a>
                        <?php endif; ?>
                    </span>
                </div>
                <?php
                $kumaLoaderUrl = rtrim(ASSETS_BASE_URL, '/') . '/assets/images/kuma-loader.gif';
                ?>
                <style>
                .kuma-loader {
                    display: flex;
                    flex-direction: column;
                    align-items: center;
                    justify-content: center;
                    gap: 8px;
                    padding: 12px 16px;
                    text-align: center;
                    color: #777;
                    font-size: 13px;
                }
                .kuma-loader img {
                    display: block;
                    width: 48px;
                    height: 48px;
                    object-fit: contain;
                }
                .kuma-loader--inline {
                    flex-direction: row;
                    justify-content: flex-start;
                    padding: 8px 0 12px;
                    gap: 10px;
                }
                .kuma-loader--inline img {
                    width: 36px;
                    height: 36px;
                }
                .campaign-list-stats-loading .cl-stat,
                .campaign-list-stats-loading .cl-group-stat {
                    opacity: 0.4;
                }
                </style>
                <?php if ($statsPreloaded): ?>
                <div id="campaign-list-stats-status" style="display:none;"></div>
                <?php else: ?>
                <div id="campaign-list-stats-status" class="kuma-loader kuma-loader--inline" role="status" aria-live="polite">
                    <img src="<?= htmlspecialchars($kumaLoaderUrl) ?>" alt="" width="36" height="36">
                    <div class="kuma-loader-label">Loading performance stats…</div>
                </div>
                <?php endif; ?>
                <!-- Search and Filter Bar (server-side across all campaigns) -->
                <div style="margin-bottom: 16px; display: flex; gap: 12px; align-items: center; flex-wrap: wrap;">
                    <div style="position: relative; flex: 1; min-width: 260px; max-width: 450px;">
                        <input type="text" id="campaignSearchInput" value="<?= htmlspecialchars($campaignsSearchQ) ?>"
                               placeholder="🔍 Search campaigns by name, tag, #ID, source, key…"
                               class="campaign-search-input"
                               style="width: 100%; padding: 9px 14px; border: 2px solid #ddd; border-radius: 6px; font-size: 13px; background: #fff;">
                    </div>
                    <span id="campaignSearchCount" style="font-size: 13px; color: #666; font-weight: 500;">
                        <?= (int)$campaignStatsTotal ?> match<?= $campaignStatsTotal === 1 ? '' : 'es' ?>
                    </span>
                    <?php if ($campaignsSearchQ !== ''): ?>
                    <a href="?<?= htmlspecialchars($listBaseQsNoSearch) ?>" style="font-size:12px; color:#666;">Clear</a>
                    <?php endif; ?>
                    <div class="kuma-column-picker-wrap desktop-only">
                        <button type="button" class="btn btn-secondary" id="campaign-list-customize-columns" aria-expanded="false" aria-controls="campaign-list-column-picker">Columns</button>
                        <div id="campaign-list-column-picker" class="kuma-column-picker" hidden role="dialog" aria-label="Choose campaign list columns"></div>
                    </div>
                </div>
                <?php
                $bulkCanEdit = !$permission || $permission->hasPermission(Permission::PERM_CAMPAIGN_EDIT);
                $bulkCanClone = !$permission || $permission->hasPermission(Permission::PERM_CAMPAIGN_CREATE) || !empty($hasNoRoles);
                $bulkCsrfToken = Csrf::ensureToken();
                ?>
                <div id="campaign-bulk-bar" class="campaign-bulk-bar" role="toolbar" aria-label="Selected campaign actions" hidden
                     data-csrf="<?= htmlspecialchars($bulkCsrfToken, ENT_QUOTES) ?>"
                     data-can-edit="<?= $bulkCanEdit ? '1' : '0' ?>"
                     data-can-clone="<?= $bulkCanClone ? '1' : '0' ?>">
                    <span class="campaign-bulk-bar__count"><span id="campaign-bulk-count">0</span> selected</span>
                    <button type="button" class="btn btn-outline" id="campaign-bulk-edit"<?= $bulkCanEdit ? '' : ' disabled' ?>>Edit</button>
                    <button type="button" class="btn btn-outline" id="campaign-bulk-clone"<?= $bulkCanClone ? '' : ' disabled' ?>>Clone</button>
                    <button type="button" class="btn btn-outline" id="campaign-bulk-stats">View stats</button>
                    <button type="button" class="btn btn-outline" id="campaign-bulk-clear">Clear</button>
                </div>
                <!-- Desktop Table View (hidden on mobile) -->
                <div class="table-wrapper desktop-only<?= $statsPreloaded ? '' : ' campaign-list-stats-loading' ?>" data-campaign-list-stats-url="<?= htmlspecialchars($campaignListStatsApiUrl) ?>">
                    <?php
                    // Function to render campaign row
                    function renderCampaignRow($camp, $indent = false, $trafficSources = [], $groupId = null) {
                        $userCurrency = $GLOBALS['userCurrency'] ?? 'USD';
                        // Get permission from global scope
                        $permission = $GLOBALS['permission'] ?? null;
                        
                        $stats = $camp['stats'] ?? [];
                        $rowViews = (int)($stats['views'] ?? 0);
                        $rowLp = (int)($stats['lp_clicks'] ?? 0);
                        $rowDirect = (int)($stats['direct_clicks'] ?? 0);
                        $rowClicks = $rowLp + $rowDirect;
                        $rowConv = (int)($stats['conversions'] ?? 0);
                        $rowCost = (float)($stats['cost'] ?? 0);
                        $rowRevenue = (float)($stats['revenue'] ?? 0);
                        $rowProfit = (float)($stats['profit'] ?? (($rowRevenue - $rowCost)));
                        $rowRoi = (float)($stats['roi'] ?? 0);
                        $statsReady = !empty($GLOBALS['campaignListStatsPreloaded']);
                        $fmtMoney = static function (float $n): string {
                            return '$' . number_format($n, 2);
                        };
                        $fmtRoi = static function (float $n): string {
                            if ($n >= 99999) {
                                return '∞';
                            }
                            return number_format($n, 1) . '%';
                        };
                        $trafficLabel = (empty($camp['traffic_source_id']) || empty($camp['traffic_source_name']))
                            ? 'Auto Detected'
                            : (string)$camp['traffic_source_name'];
                        $searchData = strtolower(
                            ($camp['name'] ?? '') . ' ' .
                            ($camp['tags'] ?? '') . ' #' .
                            ($camp['id'] ?? '') . ' ' .
                            $trafficLabel . ' ' .
                            ($camp['campaign_group_name'] ?? '') . ' ' .
                            ($camp['flow_type'] ?? '') . ' ' .
                            ($camp['status'] ?? '') . ' ' .
                            ($camp['campaign_key'] ?? '')
                        );
                        $campKey = trim((string)($camp['campaign_key'] ?? ''));
                        $listTrackingUrl = $campKey !== ''
                            ? ClickPath::url(Formatter::getCampaignBaseUrl($camp), $campKey)
                            : '';
                        $isWhopSource = stripos($trafficLabel, 'whop') !== false;
                        $copyLinkTitle = $isWhopSource
                            ? 'Copy tracking link (Whop Ads: use your LP URL in Whop, not this link)'
                            : 'Copy tracking link';
                        $rowStyle = $groupId !== null ? 'display: none;' : '';
                        $canEditCamp = !$permission || $permission->hasPermission(\SimpleKuma\Auth\Permission::PERM_CAMPAIGN_EDIT);
                        $campEditUrl = '?page=campaigns&action=edit&id=' . (int)$camp['id'];
                        ?>
                        <tr class="campaign-row"
                            data-campaign-id="<?= (int)$camp['id'] ?>"
                            <?= $groupId !== null ? 'data-group-id="' . htmlspecialchars($groupId, ENT_QUOTES) . '"' : '' ?>
                            data-search="<?= htmlspecialchars($searchData, ENT_QUOTES) ?>"
                            data-sort-id="<?= (int)$camp['id'] ?>"
                            data-sort-name="<?= htmlspecialchars((string)$camp['name'], ENT_QUOTES) ?>"
                            data-sort-traffic_source="<?= htmlspecialchars($trafficLabel, ENT_QUOTES) ?>"
                            data-sort-flow_type="<?= htmlspecialchars((string)$camp['flow_type'], ENT_QUOTES) ?>"
                            data-sort-status="<?= htmlspecialchars((string)$camp['status'], ENT_QUOTES) ?>"
                            data-sort-views="<?= $rowViews ?>"
                            data-sort-clicks="<?= $rowClicks ?>"
                            data-sort-conv="<?= $rowConv ?>"
                            data-sort-cost="<?= $rowCost ?>"
                            data-sort-revenue="<?= $rowRevenue ?>"
                            data-sort-profit="<?= $rowProfit ?>"
                            data-sort-roi="<?= $rowRoi ?>"
                            data-views="<?= $rowViews ?>"
                            data-lp="<?= $rowLp ?>"
                            data-direct="<?= $rowDirect ?>"
                            data-conversions="<?= $rowConv ?>"
                            data-cost="<?= htmlspecialchars(sprintf('%.6F', $rowCost), ENT_QUOTES) ?>"
                            data-revenue="<?= htmlspecialchars(sprintf('%.6F', $rowRevenue), ENT_QUOTES) ?>"
                            style="<?= $rowStyle ?>">
                            <td class="col-select" data-col="select" onclick="event.stopPropagation();">
                                <input type="checkbox"
                                       class="campaign-row-select"
                                       value="<?= (int)$camp['id'] ?>"
                                       data-campaign-id="<?= (int)$camp['id'] ?>"
                                       data-campaign-name="<?= htmlspecialchars((string)$camp['name'], ENT_QUOTES) ?>"
                                       aria-label="Select campaign <?= (int)$camp['id'] ?>">
                            </td>
                            <td class="col-id" data-col="id" title="Campaign ID (pass as {campaign_id} in offer / network URLs)"><?= (int)$camp['id'] ?></td>
                            <td class="col-name" data-col="name" style="<?= $indent ? 'padding-left: 40px;' : '' ?>">
                                <?php if ($canEditCamp): ?>
                                <a href="<?= htmlspecialchars($campEditUrl) ?>" class="campaign-list-name-link" title="Edit campaign">
                                    <strong style="font-size: 14px;"><?= htmlspecialchars($camp['name']) ?></strong>
                                </a>
                                <?php else: ?>
                                <strong style="font-size: 14px;"><?= htmlspecialchars($camp['name']) ?></strong>
                                <?php endif; ?>
                                <?php if ($camp['campaign_group_name'] && !$indent): ?>
                                    <span class="badge badge-info" style="margin-left: 8px; font-size: 10px;">
                                        <?= htmlspecialchars($camp['campaign_group_name']) ?>
                                    </span>
                                <?php endif; ?>
                                <?php if (!empty($camp['tags'])): ?>
                                    <div style="margin-top: 3px; display: flex; flex-wrap: wrap; gap: 4px;">
                                        <?php foreach (explode(',', (string)$camp['tags']) as $t): $t = trim($t); if ($t === '') continue; ?>
                                            <span style="display: inline-block; font-size: 10px; background: #e0f2fe; color: #0369a1; padding: 1px 5px; border-radius: 3px; font-weight: 500;">🏷️ <?= htmlspecialchars($t) ?></span>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                            </td>
                            <td class="col-source" data-col="source" style="font-size: 13px;">
                                <?php if (empty($camp['traffic_source_id']) || empty($camp['traffic_source_name'])): ?>
                                    <span style="color: var(--accent-hover); font-weight: 500; display: inline-flex; align-items: center; gap: 6px;">
                                        <img src="<?= ASSETS_BASE_URL ?>/assets/images/autodetectbear.png" alt="Auto Detected" style="width: 20px; height: 20px; object-fit: contain; vertical-align: middle;">
                                        Auto Detected
                                    </span>
                                <?php else: ?>
                                    <?= htmlspecialchars($camp['traffic_source_name']) ?>
                                <?php endif; ?>
                            </td>
                            <td class="col-flow" data-col="flow"><span class="badge badge-info" style="font-size: 11px;"><?= htmlspecialchars($camp['flow_type']) ?></span></td>
                            <td class="col-status" data-col="status">
                                <?php if ($camp['status'] === 'active'): ?>
                                    <span class="badge badge-success" style="font-size: 11px;">Active</span>
                                <?php elseif ($camp['status'] === 'paused'): ?>
                                    <span class="badge badge-warning" style="font-size: 11px;">Paused</span>
                                <?php else: ?>
                                    <span class="badge" style="font-size: 11px;">Archived</span>
                                <?php endif; ?>
                            </td>
                            <td class="cl-stat cl-stat-views col-num" data-col="views" style="font-size: 12px; color: #666;"><?= $statsReady ? number_format($rowViews) : '—' ?></td>
                            <td class="cl-stat cl-stat-clicks col-num" data-col="clicks" style="font-size: 12px; color: #666;"><?= $statsReady ? number_format($rowClicks) : '—' ?></td>
                            <td class="cl-stat cl-stat-conv col-num" data-col="conversions" style="font-size: 12px; color: #666;"><?= $statsReady ? number_format($rowConv) : '—' ?></td>
                            <td class="cl-stat cl-stat-cost col-money" data-col="cost" style="font-size: 12px; color: #d32f2f; font-weight: 500;"><?= $statsReady ? htmlspecialchars($fmtMoney($rowCost)) : '—' ?></td>
                            <td class="cl-stat cl-stat-revenue col-money" data-col="revenue" style="font-size: 12px; color: <?= $statsReady && $rowRevenue > 0 ? '#28a745' : '#666' ?>; font-weight: <?= $statsReady && $rowRevenue > 0 ? '600' : '400' ?>;"><?= $statsReady ? htmlspecialchars($fmtMoney($rowRevenue)) : '—' ?></td>
                            <td class="cl-stat cl-stat-profit col-money" data-col="profit" style="font-size: 12px; color: <?= $statsReady ? ($rowProfit >= 0 ? '#28a745' : '#d32f2f') : '#666' ?>; font-weight: 600;"><?= $statsReady ? htmlspecialchars($fmtMoney($rowProfit)) : '—' ?></td>
                            <td class="cl-stat cl-stat-roi col-roi" data-col="roi" style="font-size: 12px; color: <?= $statsReady ? ($rowRoi >= 0 ? '#28a745' : '#d32f2f') : '#666' ?>; font-weight: 600;"><?= $statsReady ? htmlspecialchars($fmtRoi($rowRoi)) : '—' ?></td>
                            <td class="col-actions" data-col="actions">
                                <div class="campaign-actions">
                                    <!-- Stats Button -->
                                    <a href="?page=campaign-stats&campaign_id=<?= $camp['id'] ?>" 
                                       class="campaign-action-btn"
                                       data-action="stats"
                                       title="View Stats">
                                        📊
                                    </a>
                                    <?php if ($listTrackingUrl !== ''): ?>
                                    <button type="button"
                                            class="campaign-action-btn"
                                            data-action="copy-link"
                                            data-tracking-url="<?= htmlspecialchars($listTrackingUrl, ENT_QUOTES) ?>"
                                            title="<?= htmlspecialchars($copyLinkTitle, ENT_QUOTES) ?>"
                                            aria-label="Copy tracking link"
                                            onclick="copyCampaignListTrackingLink(this)">
                                        🔗
                                    </button>
                                    <?php endif; ?>
                                    <?php if (!$permission || $permission->hasPermission(\SimpleKuma\Auth\Permission::PERM_CAMPAIGN_EDIT)): ?>
                                    <!-- Edit Button -->
                                    <a href="?page=campaigns&action=edit&id=<?= $camp['id'] ?>" 
                                       class="campaign-action-btn"
                                       data-action="edit"
                                       title="Edit Campaign">
                                        ✏️
                                    </a>
                                    
                                    <!-- Reset Conversions Button -->
                                    <form method="post" action="?page=campaigns" style="display: inline; margin: 0;">
                                        <?= Csrf::field() ?>
                                        <input type="hidden" name="action" value="reset_campaign_conversions">
                                        <input type="hidden" name="campaign_id" value="<?= $camp['id'] ?>">
                                        <button type="submit" 
                                                class="campaign-action-btn"
                                                data-action="reset-conv"
                                                title="Reset Campaign Conversions"
                                                onclick="return confirm('Are you sure you want to reset all conversions for this campaign?\\n\\nThis will permanently delete all conversion records and cannot be undone.');">
                                            🔄
                                        </button>
                                    </form>

                                    <!-- Reset Clicks Button -->
                                    <form method="post" action="?page=campaigns" style="display: inline; margin: 0;">
                                        <?= Csrf::field() ?>
                                        <input type="hidden" name="action" value="reset_campaign_clicks">
                                        <input type="hidden" name="campaign_id" value="<?= $camp['id'] ?>">
                                        <button type="submit" 
                                                class="campaign-action-btn"
                                                data-action="reset-clicks"
                                                title="Reset Campaign Clicks"
                                                onclick="return confirm('Are you sure you want to reset all clicks for this campaign?\\n\\nThis will permanently delete all click records, conversions, and related stats for this campaign. This cannot be undone.');">
                                            🖱️
                                        </button>
                                    </form>
                                    <?php endif; ?>
                                    
                                    <?php if (!$permission || $permission->hasPermission(\SimpleKuma\Auth\Permission::PERM_CAMPAIGN_CREATE)): ?>
                                    <!-- Clone Button -->
                                    <form method="post" action="?page=campaigns&action=clone&id=<?= $camp['id'] ?>" style="display: inline; margin: 0;">
                                        <?= Csrf::field() ?>
                                        <button type="submit" 
                                                class="campaign-action-btn"
                                                data-action="clone"
                                                title="Clone Campaign">
                                            📋
                                        </button>
                                    </form>
                                    <?php endif; ?>
                                    
                                    <?php if (!$permission || $permission->hasPermission(\SimpleKuma\Auth\Permission::PERM_CAMPAIGN_DELETE)): ?>
                                    <!-- Delete Button -->
                                    <form method="post" action="?page=campaigns&action=delete&id=<?= $camp['id'] ?>" 
                                          style="display: inline; margin: 0;" 
                                          onsubmit="return confirm('Are you sure you want to delete this campaign?\\n\\nThis will permanently delete all associated click data and cannot be undone.');">
                                        <?= Csrf::field() ?>
                                        <button type="submit" 
                                                class="campaign-action-btn"
                                                data-action="delete"
                                                title="Delete Campaign">
                                            🗑️
                                        </button>
                                    </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                        <?php
                    }
                    ?>
                    
                <style>
                    /* Scroll instead of crushing headers into each other */
                    .table-wrapper.desktop-only[data-campaign-list-stats-url] {
                        overflow-x: auto;
                        max-width: 100%;
                        -webkit-overflow-scrolling: touch;
                    }
                    .campaigns-table {
                        table-layout: auto;
                        width: max-content;
                        min-width: 100%;
                        border-collapse: separate;
                        border-spacing: 0;
                    }
                    .campaigns-table th,
                    .campaigns-table td {
                        box-sizing: border-box;
                    }
                    .campaigns-table thead th {
                        vertical-align: middle;
                        line-height: 1.3;
                        white-space: nowrap;
                        padding-left: 10px;
                        padding-right: 10px;
                    }
                    .campaigns-table .sortable-col {
                        cursor: pointer;
                        user-select: none;
                        white-space: nowrap;
                    }
                    .campaigns-table .sortable-col:hover {
                        background: rgba(255, 255, 255, 0.12);
                    }
                    .campaigns-table .sort-indicator {
                        margin-left: 4px;
                        opacity: 0.85;
                        font-size: 0.85em;
                        display: inline-block;
                    }
                    /* Min-widths so label + sort chevron never collide */
                    .campaigns-table col.col-select,
                    .campaigns-table th.col-select,
                    .campaigns-table td.col-select {
                        min-width: 40px;
                        width: 40px;
                        text-align: center;
                        padding-left: 8px;
                        padding-right: 4px;
                    }
                    .campaigns-table col.col-id,
                    .campaigns-table th.col-id,
                    .campaigns-table td.col-id {
                        min-width: 56px;
                        width: 64px;
                        text-align: right;
                        font-variant-numeric: tabular-nums;
                        font-weight: 600;
                        color: #64748b;
                        white-space: nowrap;
                    }
                    .campaigns-table col.col-name,
                    .campaigns-table th.col-name,
                    .campaigns-table td.col-name {
                        min-width: 180px;
                        width: 220px;
                    }
                    .campaign-list-name-link {
                        color: inherit;
                        text-decoration: none;
                    }
                    .campaign-list-name-link:hover strong {
                        color: var(--accent, #2563eb);
                        text-decoration: underline;
                    }
                    .campaign-bulk-bar {
                        display: none;
                        align-items: center;
                        flex-wrap: wrap;
                        gap: 10px;
                        margin: 0 0 14px;
                        padding: 10px 12px;
                        border: 1px solid var(--table-border, #e5e7eb);
                        border-radius: 8px;
                        background: var(--table-row-hover, #f8fafc);
                        font-size: 13px;
                    }
                    .campaign-bulk-bar.is-visible {
                        display: flex;
                    }
                    .campaign-bulk-bar__count {
                        font-weight: 600;
                        color: #475569;
                        margin-right: 4px;
                    }
                    .campaign-bulk-bar .btn {
                        padding: 6px 12px;
                        font-size: 12px;
                    }
                    .campaign-bulk-bar .btn[disabled] {
                        opacity: 0.45;
                        cursor: not-allowed;
                    }
                    .campaigns-table col.col-source,
                    .campaigns-table th.col-source,
                    .campaigns-table td.col-source {
                        min-width: 100px;
                        width: 110px;
                    }
                    .campaigns-table col.col-flow,
                    .campaigns-table th.col-flow,
                    .campaigns-table td.col-flow {
                        min-width: 72px;
                        width: 80px;
                    }
                    .campaigns-table col.col-status,
                    .campaigns-table th.col-status,
                    .campaigns-table td.col-status {
                        min-width: 88px;
                        width: 96px;
                    }
                    .campaigns-table col.col-num,
                    .campaigns-table th.col-num,
                    .campaigns-table td.col-num {
                        min-width: 80px;
                        width: 88px;
                    }
                    .campaigns-table th.col-num,
                    .campaigns-table td.col-num {
                        text-align: right;
                        white-space: nowrap;
                    }
                    .campaigns-table col.col-money,
                    .campaigns-table th.col-money,
                    .campaigns-table td.col-money {
                        min-width: 100px;
                        width: 108px;
                    }
                    .campaigns-table th.col-money,
                    .campaigns-table td.col-money {
                        text-align: right;
                        white-space: nowrap;
                    }
                    .campaigns-table col.col-roi,
                    .campaigns-table th.col-roi,
                    .campaigns-table td.col-roi {
                        min-width: 72px;
                        width: 80px;
                    }
                    .campaigns-table th.col-roi,
                    .campaigns-table td.col-roi {
                        text-align: right;
                        white-space: nowrap;
                    }
                    /* Stick Actions on the right so Edit/Clone/etc. never scroll off-screen
                       after the overflow-x + min-width header fix (1.1.5.52 class). */
                    .campaigns-table col.col-actions,
                    .campaigns-table th.col-actions,
                    .campaigns-table td.col-actions {
                        min-width: 280px;
                        width: 280px;
                    }
                    .campaigns-table th.col-actions,
                    .campaigns-table td.col-actions {
                        position: sticky;
                        right: 0;
                        z-index: 3;
                        padding-left: 10px;
                        padding-right: 12px;
                        text-align: right;
                        overflow: visible;
                        box-shadow: -6px 0 10px -6px rgba(0, 0, 0, 0.22);
                        background: var(--table-bg, #fff);
                    }
                    .campaigns-table thead th.col-actions {
                        z-index: 4;
                        background: var(--table-header-bg, #f3f4f6);
                        color: var(--table-header-text, inherit);
                    }
                    .campaigns-table tbody tr:hover td.col-actions {
                        background: var(--table-row-hover, #f9fafb);
                    }
                    .campaigns-table td.col-name strong {
                        word-break: break-word;
                    }
                    .campaigns-table td.col-source {
                        white-space: nowrap;
                        overflow: hidden;
                        text-overflow: ellipsis;
                        max-width: 140px;
                    }
                    .campaign-actions {
                        display: flex;
                        gap: 4px;
                        align-items: center;
                        flex-wrap: wrap;
                        justify-content: flex-end;
                        max-width: 100%;
                    }
                    .campaign-action-btn {
                        width: 28px;
                        height: 28px;
                        padding: 0;
                        border: 1px solid #ddd;
                        border-radius: 5px;
                        background: #fff;
                        cursor: pointer;
                        display: inline-flex;
                        align-items: center;
                        justify-content: center;
                        transition: all 0.2s;
                        color: #666;
                        text-decoration: none;
                        flex-shrink: 0;
                        font-size: 13px;
                        line-height: 1;
                        box-sizing: border-box;
                    }
                    .campaign-action-btn[data-action="stats"]:hover {
                        background: #f5f5f5;
                        border-color: var(--accent);
                        color: var(--accent);
                    }
                    .campaign-action-btn[data-action="edit"]:hover {
                        background: #e3f2fd;
                        border-color: #2196F3;
                        color: #2196F3;
                    }
                    .campaign-action-btn[data-action="reset-conv"]:hover,
                    .campaign-action-btn[data-action="delete"]:hover {
                        background: #ffebee;
                        border-color: #d32f2f;
                        color: #d32f2f;
                    }
                    .campaign-action-btn[data-action="reset-clicks"]:hover {
                        background: #fff3e0;
                        border-color: #ef6c00;
                        color: #ef6c00;
                    }
                    .campaign-action-btn[data-action="clone"]:hover {
                        background: #fff3e0;
                        border-color: #ff9800;
                        color: #ff9800;
                    }
                    .campaign-action-btn[data-action="delete"]:hover {
                        border-color: #f44336;
                        color: #f44336;
                    }
                </style>
                <table class="table campaigns-table campaigns-table-sortable"
                       data-sort-key="<?= htmlspecialchars($campaignsSortKey, ENT_QUOTES) ?>"
                       data-sort-dir="<?= htmlspecialchars($campaignsSortDir, ENT_QUOTES) ?>"
                       data-global-sort="1"
                       data-currency="<?= htmlspecialchars((string)($userCurrency ?? 'USD'), ENT_QUOTES) ?>">
                    <colgroup>
                        <col class="col-select">
                        <col class="col-id">
                        <col class="col-name">
                        <col class="col-source">
                        <col class="col-flow">
                        <col class="col-status">
                        <col class="col-num">
                        <col class="col-num">
                        <col class="col-num">
                        <col class="col-money">
                        <col class="col-money">
                        <col class="col-money">
                        <col class="col-roi">
                        <col class="col-actions">
                    </colgroup>
                    <thead>
                        <tr>
                            <?php
                            $sortIndicator = static function (string $key) use ($campaignsSortKey, $campaignsSortDir): string {
                                if ($campaignsSortKey !== $key) {
                                    return '↕';
                                }
                                return $campaignsSortDir === 'asc' ? '↑' : '↓';
                            };
                            ?>
                            <th class="col-select" data-col="select" title="Select campaigns">
                                <input type="checkbox" id="campaign-select-all" aria-label="Select all campaigns on this page">
                            </th>
                            <th class="sortable-col col-id" data-col="id" data-sort-key="id" data-sort-type="number" title="Sort all campaigns by ID">ID <span class="sort-indicator" aria-hidden="true"><?= $sortIndicator('id') ?></span></th>
                            <th class="sortable-col col-name" data-col="name" data-sort-key="name" data-sort-type="string" title="Sort all campaigns by name">Name <span class="sort-indicator" aria-hidden="true"><?= $sortIndicator('name') ?></span></th>
                            <th class="sortable-col col-source" data-col="source" data-sort-key="traffic_source" data-sort-type="string" title="Sort all campaigns by source">Source <span class="sort-indicator" aria-hidden="true"><?= $sortIndicator('traffic_source') ?></span></th>
                            <th class="sortable-col col-flow" data-col="flow" data-sort-key="flow_type" data-sort-type="string" title="Sort all campaigns by flow">Flow <span class="sort-indicator" aria-hidden="true"><?= $sortIndicator('flow_type') ?></span></th>
                            <th class="sortable-col col-status" data-col="status" data-sort-key="status" data-sort-type="string" title="Sort all campaigns by status">Status <span class="sort-indicator" aria-hidden="true"><?= $sortIndicator('status') ?></span></th>
                            <th class="sortable-col col-num" data-col="views" data-sort-key="views" data-sort-type="number" title="Sort all campaigns by views">Views <span class="sort-indicator" aria-hidden="true"><?= $sortIndicator('views') ?></span></th>
                            <th class="sortable-col col-num" data-col="clicks" data-sort-key="clicks" data-sort-type="number" title="Sort all campaigns by clicks">Clicks <span class="sort-indicator" aria-hidden="true"><?= $sortIndicator('clicks') ?></span></th>
                            <th class="sortable-col col-num" data-col="conversions" data-sort-key="conv" data-sort-type="number" title="Sort all campaigns by conversions">Conv <span class="sort-indicator" aria-hidden="true"><?= $sortIndicator('conv') ?></span></th>
                            <th class="sortable-col col-money" data-col="cost" data-sort-key="cost" data-sort-type="number" title="Sort all campaigns by cost">Cost <span class="sort-indicator" aria-hidden="true"><?= $sortIndicator('cost') ?></span></th>
                            <th class="sortable-col col-money" data-col="revenue" data-sort-key="revenue" data-sort-type="number" title="Sort all campaigns by revenue">Revenue <span class="sort-indicator" aria-hidden="true"><?= $sortIndicator('revenue') ?></span></th>
                            <th class="sortable-col col-money" data-col="profit" data-sort-key="profit" data-sort-type="number" title="Sort all campaigns by profit">Profit <span class="sort-indicator" aria-hidden="true"><?= $sortIndicator('profit') ?></span></th>
                            <th class="sortable-col col-roi" data-col="roi" data-sort-key="roi" data-sort-type="number" title="Sort all campaigns by ROI">ROI <span class="sort-indicator" aria-hidden="true"><?= $sortIndicator('roi') ?></span></th>
                            <th class="col-actions" data-col="actions">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                            <?php
                            // Render grouped campaigns
                            foreach ($groupedCampaigns as $groupName => $groupCampaigns):
                            ?>
                                <?php
                                $groupId = md5($groupName);
                                // Calculate group totals
                                $groupViews = 0;
                                $groupClicks = 0;
                                $groupConversions = 0;
                                $groupRevenue = 0;
                                $groupCost = 0;
                                foreach ($groupCampaigns as $gCamp) {
                                    $gStats = $gCamp['stats'] ?? [];
                                    $groupViews += $gStats['views'] ?? 0;
                                    $groupClicks += $gStats['lp_clicks'] ?? 0;
                                    $groupConversions += $gStats['conversions'] ?? 0;
                                    $groupRevenue += $gStats['revenue'] ?? 0;
                                    $groupCost += $gStats['cost'] ?? 0;
                                }
                                $groupProfit = $groupRevenue - $groupCost;
                                $groupRoi = $groupCost > 0 
                                    ? (($groupRevenue - $groupCost) / $groupCost) * 100 
                                    : ($groupRevenue > 0 ? 99999.9 : 0);
                                ?>
                                <tr class="group-header"
                                    data-group-id="<?= htmlspecialchars($groupId, ENT_QUOTES) ?>"
                                    data-sort-id="0"
                                    data-sort-name="<?= htmlspecialchars($groupName, ENT_QUOTES) ?>"
                                    data-sort-traffic_source=""
                                    data-sort-flow_type=""
                                    data-sort-status=""
                                    data-sort-views="0"
                                    data-sort-clicks="0"
                                    data-sort-conv="0"
                                    data-sort-cost="0"
                                    data-sort-revenue="0"
                                    data-sort-profit="0"
                                    data-sort-roi="0"
                                    onclick="toggleGroup('<?= htmlspecialchars($groupId, ENT_QUOTES) ?>')"
                                    style="cursor: pointer; background: #f9f9f9;">
                                    <td colspan="6" class="col-name" style="font-weight: 600; color: var(--accent); padding: 12px;">
                                        <span id="toggle-<?= htmlspecialchars($groupId, ENT_QUOTES) ?>">▶</span>
                                        📁 <?= htmlspecialchars($groupName) ?>
                                        <span style="color: var(--text-muted, #64748b); font-weight: normal; margin-left: 8px;">(<?= count($groupCampaigns) ?> campaigns)</span>
                                </td>
                                    <td class="cl-group-stat cl-stat-views col-num" data-col="views" style="font-size: 12px; font-weight: 600; color: #666;">—</td>
                                    <td class="cl-group-stat cl-stat-clicks col-num" data-col="clicks" style="font-size: 12px; font-weight: 600; color: #666;">—</td>
                                    <td class="cl-group-stat cl-stat-conv col-num" data-col="conversions" style="font-size: 12px; font-weight: 600; color: #666;">—</td>
                                    <td class="cl-group-stat cl-stat-cost col-money" data-col="cost" style="font-size: 12px; font-weight: 600; color: #d32f2f;">—</td>
                                    <td class="cl-group-stat cl-stat-revenue col-money" data-col="revenue" style="font-size: 12px; font-weight: 600; color: #666;">—</td>
                                    <td class="cl-group-stat cl-stat-profit col-money" data-col="profit" style="font-size: 12px; font-weight: 600; color: #666;">—</td>
                                    <td class="cl-group-stat cl-stat-roi col-roi" data-col="roi" style="font-size: 12px; font-weight: 600; color: #666;">—</td>
                                    <td class="col-actions" data-col="actions"></td>
                            </tr>
                                    <?php foreach ($groupCampaigns as $camp): ?>
                                        <?php renderCampaignRow($camp, true, $trafficSources, $groupId); ?>
                        <?php endforeach; ?>
                            <?php endforeach; ?>
                            
                            <?php
                            // Render ungrouped campaigns
                            foreach ($ungroupedCampaigns as $camp):
                                renderCampaignRow($camp, false, $trafficSources, null);
                            endforeach;
                            ?>
                    </tbody>
                </table>
                </div>
                
                <!-- Mobile Card View (hidden on desktop) -->
                <div class="mobile-campaign-cards mobile-only<?= $statsPreloaded ? '' : ' campaign-list-stats-loading' ?>">
                    <?php
                    // Render grouped campaigns as mobile cards
                    foreach ($groupedCampaigns as $groupName => $groupCampaigns):
                        // Calculate group totals
                        $groupViews = 0;
                        $groupClicks = 0;
                        $groupConversions = 0;
                        $groupRevenue = 0;
                        $groupCost = 0;
                        foreach ($groupCampaigns as $gCamp) {
                            $gStats = $gCamp['stats'] ?? [];
                            $groupViews += $gStats['views'] ?? 0;
                            $groupClicks += $gStats['lp_clicks'] ?? 0;
                            $groupConversions += $gStats['conversions'] ?? 0;
                            $groupRevenue += $gStats['revenue'] ?? 0;
                            $groupCost += $gStats['cost'] ?? 0;
                        }
                        $groupProfit = $groupRevenue - $groupCost;
                        $groupRoi = $groupCost > 0 ? (($groupProfit / $groupCost) * 100) : ($groupRevenue > 0 ? 99999.9 : 0);
                    ?>
                    <div class="mobile-group-card" style="margin-bottom: var(--spacing-md); background: var(--color-white); border: 1px solid var(--color-gray-200); border-radius: var(--radius-md); overflow: hidden;">
                        <div class="mobile-group-header" onclick="toggleMobileGroup('<?= md5($groupName) ?>')" style="background: var(--color-forest); color: var(--color-cream); padding: var(--spacing-md); cursor: pointer; display: flex; justify-content: space-between; align-items: center;">
                            <div>
                                <strong style="font-size: var(--font-size-base);">📁 <?= htmlspecialchars($groupName) ?></strong>
                                <div style="font-size: var(--font-size-xs); opacity: 0.9; margin-top: 4px;"><?= count($groupCampaigns) ?> campaigns</div>
                            </div>
                            <span id="mobile-toggle-<?= md5($groupName) ?>" style="font-size: 20px;">▶</span>
                        </div>
                        <div class="mobile-group-summary" data-group-id="<?= md5($groupName) ?>" style="background: var(--color-cream); padding: var(--spacing-sm) var(--spacing-md); border-left: 3px solid var(--color-forest); display: grid; grid-template-columns: repeat(2, 1fr); gap: var(--spacing-xs); font-size: var(--font-size-xs);">
                            <div><strong>Views:</strong> <span class="cl-group-stat cl-stat-views">—</span></div>
                            <div><strong>Clicks:</strong> <span class="cl-group-stat cl-stat-clicks">—</span></div>
                            <div><strong>Conv:</strong> <span class="cl-group-stat cl-stat-conv">—</span></div>
                            <div><strong>Cost:</strong> <span class="cl-group-stat cl-stat-cost">—</span></div>
                            <div><strong>Revenue:</strong> <span class="cl-group-stat cl-stat-revenue" style="color: #28a745;">—</span></div>
                            <div><strong>Profit:</strong> <span class="cl-group-stat cl-stat-profit">—</span></div>
                            <div><strong>ROI:</strong> <span class="cl-group-stat cl-stat-roi">—</span></div>
                        </div>
                        <div id="mobile-group-<?= md5($groupName) ?>" class="mobile-group-campaigns" style="display: none;">
                            <?php foreach ($groupCampaigns as $camp): ?>
                                <?php
                                $isAutoDetect = empty($camp['traffic_source_id']);
                                $trafficLabel = (empty($camp['traffic_source_id']) || empty($camp['traffic_source_name']))
                                    ? 'Auto Detected'
                                    : (string)$camp['traffic_source_name'];
                                $searchData = strtolower(
                                    ($camp['name'] ?? '') . ' ' .
                                    ($camp['tags'] ?? '') . ' #' .
                                    ($camp['id'] ?? '') . ' ' .
                                    $trafficLabel . ' ' .
                                    ($camp['campaign_group_name'] ?? '') . ' ' .
                                    ($camp['flow_type'] ?? '') . ' ' .
                                    ($camp['status'] ?? '') . ' ' .
                                    ($camp['campaign_key'] ?? '')
                                );
                                $campKey = trim((string)($camp['campaign_key'] ?? ''));
                                $listTrackingUrl = $campKey !== ''
                                    ? ClickPath::url(Formatter::getCampaignBaseUrl($camp), $campKey)
                                    : '';
                                $isWhopSource = stripos($trafficLabel, 'whop') !== false;
                                $copyLinkTitle = $isWhopSource
                                    ? 'Copy tracking link (Whop Ads: use your LP URL in Whop, not this link)'
                                    : 'Copy tracking link';
                                ?>
                                <div class="mobile-campaign-card" data-campaign-id="<?= (int)$camp['id'] ?>" data-search="<?= htmlspecialchars($searchData, ENT_QUOTES) ?>" style="padding: var(--spacing-md); border-bottom: 1px solid var(--color-gray-200);">
                                    <div style="display: flex; justify-content: space-between; align-items: start; margin-bottom: var(--spacing-sm);">
                                        <div style="flex: 1;">
                                            <div style="font-weight: 600; font-size: 14px; color: var(--accent); margin-bottom: 4px;">
                                                <span class="badge" style="background: #eef2f5; color: #475569; font-weight: 600; font-size: 11px; padding: 2px 6px; border-radius: 4px; margin-right: 6px;" title="Campaign ID (use {campaign_id} in offer URLs)">ID <?= (int)$camp['id'] ?></span>
                                                <?php if (!$permission || $permission->hasPermission(\SimpleKuma\Auth\Permission::PERM_CAMPAIGN_EDIT)): ?>
                                                <a href="?page=campaigns&action=edit&id=<?= (int)$camp['id'] ?>" class="campaign-list-name-link" style="color: inherit;"><?= htmlspecialchars($camp['name']) ?></a>
                                                <?php else: ?>
                                                <?= htmlspecialchars($camp['name']) ?>
                                                <?php endif; ?>
                                            </div>
                                            <?php if (!empty($camp['tags'])): ?>
                                                <div style="margin-top: 3px; margin-bottom: 4px; display: flex; flex-wrap: wrap; gap: 4px;">
                                                    <?php foreach (explode(',', (string)$camp['tags']) as $t): $t = trim($t); if ($t === '') continue; ?>
                                                        <span style="display: inline-block; font-size: 10px; background: #e0f2fe; color: #0369a1; padding: 1px 5px; border-radius: 3px; font-weight: 500;">🏷️ <?= htmlspecialchars($t) ?></span>
                                                    <?php endforeach; ?>
                                                </div>
                                            <?php endif; ?>
                                            <div style="font-size: 11px; color: #666; display: flex; flex-wrap: wrap; gap: 6px; margin-top: 4px;">
                                                <?php if ($isAutoDetect): ?>
                                                    <span style="color: var(--accent-hover); font-weight: 500; display: inline-flex; align-items: center; gap: 4px;">
                                                        <img src="<?= ASSETS_BASE_URL ?>/assets/images/autodetectbear.png" alt="Auto Detected" style="width: 16px; height: 16px;">
                                                        Auto Detected
                                                    </span>
                                                <?php else: ?>
                                                    <span><?= htmlspecialchars($camp['traffic_source_name']) ?></span>
                                                <?php endif; ?>
                                                <span class="badge badge-info" style="font-size: 10px;"><?= htmlspecialchars($camp['flow_type']) ?></span>
                                                <?php if ($camp['status'] === 'active'): ?>
                                                    <span class="badge badge-success" style="font-size: 10px;">Active</span>
                                                <?php elseif ($camp['status'] === 'paused'): ?>
                                                    <span class="badge badge-warning" style="font-size: 10px;">Paused</span>
                                                <?php else: ?>
                                                    <span class="badge" style="font-size: 10px;">Archived</span>
                                                <?php endif; ?>
                                            </div>
                                        </div>
                                    </div>
                                    
                                    <div style="display: grid; grid-template-columns: repeat(2, 1fr); gap: var(--spacing-xs); font-size: 11px; color: #666; margin-bottom: var(--spacing-sm);">
                                        <div><strong>Views:</strong> <span class="cl-stat cl-stat-views">—</span></div>
                                        <div><strong>Clicks:</strong> <span class="cl-stat cl-stat-clicks">—</span></div>
                                        <div><strong>Conv:</strong> <span class="cl-stat cl-stat-conv">—</span></div>
                                        <div><strong>Cost:</strong> <span class="cl-stat cl-stat-cost" style="color: #d32f2f;">—</span></div>
                                        <div><strong>Revenue:</strong> <span class="cl-stat cl-stat-revenue" style="color: #28a745;">—</span></div>
                                        <div><strong>Profit:</strong> <span class="cl-stat cl-stat-profit" style="font-weight: 600;">—</span></div>
                                        <div><strong>ROI:</strong> <span class="cl-stat cl-stat-roi" style="font-weight: 600;">—</span></div>
                                    </div>
                                    
                                    <div style="display: flex; gap: 6px; flex-wrap: wrap;">
                                        <a href="?page=campaign-stats&campaign_id=<?= $camp['id'] ?>" 
                                           style="padding: 8px 14px; min-height: 44px; font-size: 13px; border: 1px solid #ddd; border-radius: 6px; background: #fff; cursor: pointer; text-decoration: none; color: #666; display: inline-flex; align-items: center; justify-content: center; touch-action: manipulation; -webkit-tap-highlight-color: transparent;">
                                            📊 Stats
                                        </a>
                                        <?php if ($listTrackingUrl !== ''): ?>
                                        <button type="button"
                                                data-tracking-url="<?= htmlspecialchars($listTrackingUrl, ENT_QUOTES) ?>"
                                                title="<?= htmlspecialchars($copyLinkTitle, ENT_QUOTES) ?>"
                                                onclick="copyCampaignListTrackingLink(this)"
                                                style="padding: 8px 14px; min-height: 44px; font-size: 13px; border: 1px solid #ddd; border-radius: 6px; background: #fff; cursor: pointer; color: #666; display: inline-flex; align-items: center; justify-content: center; touch-action: manipulation; -webkit-tap-highlight-color: transparent;">
                                            🔗 Copy Link
                                        </button>
                                        <?php endif; ?>
                                        <?php if (!$permission || $permission->hasPermission(\SimpleKuma\Auth\Permission::PERM_CAMPAIGN_EDIT)): ?>
                                        <a href="?page=campaigns&action=edit&id=<?= $camp['id'] ?>" 
                                           style="padding: 8px 14px; min-height: 44px; font-size: 13px; border: 1px solid #ddd; border-radius: 6px; background: #fff; cursor: pointer; text-decoration: none; color: #666; display: inline-flex; align-items: center; justify-content: center; touch-action: manipulation; -webkit-tap-highlight-color: transparent;">
                                            ✏️ Edit
                                        </a>
                                        <form method="post" action="?page=campaigns" style="display: inline; margin: 0;">
                                            <?= Csrf::field() ?>
                                            <input type="hidden" name="action" value="reset_campaign_conversions">
                                            <input type="hidden" name="campaign_id" value="<?= $camp['id'] ?>">
                                            <button type="submit" 
                                                    style="padding: 8px 14px; min-height: 44px; font-size: 13px; border: 1px solid #ddd; border-radius: 6px; background: #fff; cursor: pointer; color: #666; display: inline-flex; align-items: center; justify-content: center; touch-action: manipulation; -webkit-tap-highlight-color: transparent;"
                                                    onclick="return confirm('Are you sure you want to reset all conversions for this campaign?\\n\\nThis will permanently delete all conversion records and cannot be undone.');">
                                                🔄 Reset Conv
                                            </button>
                                        </form>
                                        <form method="post" action="?page=campaigns" style="display: inline; margin: 0;">
                                            <?= Csrf::field() ?>
                                            <input type="hidden" name="action" value="reset_campaign_clicks">
                                            <input type="hidden" name="campaign_id" value="<?= $camp['id'] ?>">
                                            <button type="submit" 
                                                    style="padding: 8px 14px; min-height: 44px; font-size: 13px; border: 1px solid #ddd; border-radius: 6px; background: #fff; cursor: pointer; color: #666; display: inline-flex; align-items: center; justify-content: center; touch-action: manipulation; -webkit-tap-highlight-color: transparent;"
                                                    title="Reset Campaign Clicks"
                                                    onclick="return confirm('Are you sure you want to reset all clicks for this campaign?\\n\\nThis will permanently delete all click records, conversions, and related stats for this campaign. This cannot be undone.');">
                                                🖱️ Reset Clicks
                                            </button>
                                        </form>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                    
                    <?php
                    // Render ungrouped campaigns
                    foreach ($ungroupedCampaigns as $camp):
                        $isAutoDetect = empty($camp['traffic_source_id']);
                        $trafficLabel = (empty($camp['traffic_source_id']) || empty($camp['traffic_source_name']))
                            ? 'Auto Detected'
                            : (string)$camp['traffic_source_name'];
                        $searchData = strtolower(
                            ($camp['name'] ?? '') . ' ' .
                            ($camp['tags'] ?? '') . ' #' .
                            ($camp['id'] ?? '') . ' ' .
                            $trafficLabel . ' ' .
                            ($camp['campaign_group_name'] ?? '') . ' ' .
                            ($camp['flow_type'] ?? '') . ' ' .
                            ($camp['status'] ?? '') . ' ' .
                            ($camp['campaign_key'] ?? '')
                        );
                        $campKey = trim((string)($camp['campaign_key'] ?? ''));
                        $listTrackingUrl = $campKey !== ''
                            ? ClickPath::url(Formatter::getCampaignBaseUrl($camp), $campKey)
                            : '';
                        $isWhopSource = stripos($trafficLabel, 'whop') !== false;
                        $copyLinkTitle = $isWhopSource
                            ? 'Copy tracking link (Whop Ads: use your LP URL in Whop, not this link)'
                            : 'Copy tracking link';
                    ?>
                    <div class="mobile-campaign-card" data-campaign-id="<?= (int)$camp['id'] ?>" data-search="<?= htmlspecialchars($searchData, ENT_QUOTES) ?>" style="background: var(--color-white); border: 1px solid var(--color-gray-200); border-radius: var(--radius-md); padding: var(--spacing-md); margin-bottom: var(--spacing-md); box-shadow: 0 1px 3px rgba(0,0,0,0.1);">
                        <div style="display: flex; justify-content: space-between; align-items: start; margin-bottom: var(--spacing-sm);">
                            <div style="flex: 1;">
                                <div style="font-weight: 600; font-size: 14px; color: var(--accent); margin-bottom: 4px;">
                                    <span class="badge" style="background: #eef2f5; color: #475569; font-weight: 600; font-size: 11px; padding: 2px 6px; border-radius: 4px; margin-right: 6px;" title="Campaign ID (use {campaign_id} in offer URLs)">ID <?= (int)$camp['id'] ?></span>
                                    <?php if (!$permission || $permission->hasPermission(\SimpleKuma\Auth\Permission::PERM_CAMPAIGN_EDIT)): ?>
                                    <a href="?page=campaigns&action=edit&id=<?= (int)$camp['id'] ?>" class="campaign-list-name-link" style="color: inherit;"><?= htmlspecialchars($camp['name']) ?></a>
                                    <?php else: ?>
                                    <?= htmlspecialchars($camp['name']) ?>
                                    <?php endif; ?>
                                </div>
                                <?php if (!empty($camp['tags'])): ?>
                                    <div style="margin-top: 3px; margin-bottom: 4px; display: flex; flex-wrap: wrap; gap: 4px;">
                                        <?php foreach (explode(',', (string)$camp['tags']) as $t): $t = trim($t); if ($t === '') continue; ?>
                                            <span style="display: inline-block; font-size: 10px; background: #e0f2fe; color: #0369a1; padding: 1px 5px; border-radius: 3px; font-weight: 500;">🏷️ <?= htmlspecialchars($t) ?></span>
                                        <?php endforeach; ?>
                                    </div>
                                <?php endif; ?>
                                <div style="font-size: 11px; color: #666; display: flex; flex-wrap: wrap; gap: 6px; margin-top: 4px;">
                                    <?php if ($isAutoDetect): ?>
                                        <span style="color: var(--accent-hover); font-weight: 500; display: inline-flex; align-items: center; gap: 4px;">
                                            <img src="<?= ASSETS_BASE_URL ?>/assets/images/autodetectbear.png" alt="Auto Detected" style="width: 16px; height: 16px;">
                                            Auto Detected
                                        </span>
                                    <?php else: ?>
                                        <span><?= htmlspecialchars($camp['traffic_source_name']) ?></span>
                                    <?php endif; ?>
                                    <span class="badge badge-info" style="font-size: 10px;"><?= htmlspecialchars($camp['flow_type']) ?></span>
                                    <?php if ($camp['status'] === 'active'): ?>
                                        <span class="badge badge-success" style="font-size: 10px;">Active</span>
                                    <?php elseif ($camp['status'] === 'paused'): ?>
                                        <span class="badge badge-warning" style="font-size: 10px;">Paused</span>
                                    <?php else: ?>
                                        <span class="badge" style="font-size: 10px;">Archived</span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                        
                        <div style="display: grid; grid-template-columns: repeat(2, 1fr); gap: var(--spacing-xs); font-size: 11px; color: #666; margin-bottom: var(--spacing-sm);">
                            <div><strong>Views:</strong> <span class="cl-stat cl-stat-views">—</span></div>
                            <div><strong>Clicks:</strong> <span class="cl-stat cl-stat-clicks">—</span></div>
                            <div><strong>Conv:</strong> <span class="cl-stat cl-stat-conv">—</span></div>
                            <div><strong>Cost:</strong> <span class="cl-stat cl-stat-cost" style="color: #d32f2f;">—</span></div>
                            <div><strong>Revenue:</strong> <span class="cl-stat cl-stat-revenue" style="color: #28a745;">—</span></div>
                            <div><strong>Profit:</strong> <span class="cl-stat cl-stat-profit" style="font-weight: 600;">—</span></div>
                            <div><strong>ROI:</strong> <span class="cl-stat cl-stat-roi" style="font-weight: 600;">—</span></div>
                        </div>
                        
                        <div style="display: flex; gap: 6px; flex-wrap: wrap;">
                            <a href="?page=campaign-stats&campaign_id=<?= $camp['id'] ?>" 
                               style="padding: 8px 14px; min-height: 44px; font-size: 13px; border: 1px solid #ddd; border-radius: 6px; background: #fff; cursor: pointer; text-decoration: none; color: #666; display: inline-flex; align-items: center; justify-content: center; touch-action: manipulation; -webkit-tap-highlight-color: transparent;">
                                📊 Stats
                            </a>
                            <?php if ($listTrackingUrl !== ''): ?>
                            <button type="button"
                                    data-tracking-url="<?= htmlspecialchars($listTrackingUrl, ENT_QUOTES) ?>"
                                    title="<?= htmlspecialchars($copyLinkTitle, ENT_QUOTES) ?>"
                                    onclick="copyCampaignListTrackingLink(this)"
                                    style="padding: 8px 14px; min-height: 44px; font-size: 13px; border: 1px solid #ddd; border-radius: 6px; background: #fff; cursor: pointer; color: #666; display: inline-flex; align-items: center; justify-content: center; touch-action: manipulation; -webkit-tap-highlight-color: transparent;">
                                🔗 Copy Link
                            </button>
                            <?php endif; ?>
                            <?php if (!$permission || $permission->hasPermission(\SimpleKuma\Auth\Permission::PERM_CAMPAIGN_EDIT)): ?>
                            <a href="?page=campaigns&action=edit&id=<?= $camp['id'] ?>" 
                               style="padding: 8px 14px; min-height: 44px; font-size: 13px; border: 1px solid #ddd; border-radius: 6px; background: #fff; cursor: pointer; text-decoration: none; color: #666; display: inline-flex; align-items: center; justify-content: center; touch-action: manipulation; -webkit-tap-highlight-color: transparent;">
                                ✏️ Edit
                            </a>
                            <form method="post" action="?page=campaigns" style="display: inline; margin: 0;">
                                <?= Csrf::field() ?>
                                <input type="hidden" name="action" value="reset_campaign_conversions">
                                <input type="hidden" name="campaign_id" value="<?= $camp['id'] ?>">
                                <button type="submit" 
                                        style="padding: 8px 14px; min-height: 44px; font-size: 13px; border: 1px solid #ddd; border-radius: 6px; background: #fff; cursor: pointer; color: #666; display: inline-flex; align-items: center; justify-content: center; touch-action: manipulation; -webkit-tap-highlight-color: transparent;"
                                        onclick="return confirm('Are you sure you want to reset all conversions for this campaign?\\n\\nThis will permanently delete all conversion records and cannot be undone.');">
                                    🔄 Reset Conv
                                </button>
                            </form>
                            <form method="post" action="?page=campaigns" style="display: inline; margin: 0;">
                                <?= Csrf::field() ?>
                                <input type="hidden" name="action" value="reset_campaign_clicks">
                                <input type="hidden" name="campaign_id" value="<?= $camp['id'] ?>">
                                <button type="submit" 
                                        style="padding: 8px 14px; min-height: 44px; font-size: 13px; border: 1px solid #ddd; border-radius: 6px; background: #fff; cursor: pointer; color: #666; display: inline-flex; align-items: center; justify-content: center; touch-action: manipulation; -webkit-tap-highlight-color: transparent;"
                                        title="Reset Campaign Clicks"
                                        onclick="return confirm('Are you sure you want to reset all clicks for this campaign?\\n\\nThis will permanently delete all click records, conversions, and related stats for this campaign. This cannot be undone.');">
                                    🖱️ Reset Clicks
                                </button>
                            </form>
                            <?php endif; ?>
                        </div>
                    </div>
                    <?php endforeach; ?>
                </div>
                
                <script>
                    function toggleMobileGroup(groupId) {
                        const groupDiv = document.getElementById('mobile-group-' + groupId);
                        const toggle = document.getElementById('mobile-toggle-' + groupId);
                        
                        if (groupDiv.style.display === 'none') {
                            groupDiv.style.display = 'block';
                            toggle.textContent = '▼';
                        } else {
                            groupDiv.style.display = 'none';
                            toggle.textContent = '▶';
                        }
                    }

                    function copyCampaignListTrackingLink(btn) {
                        if (!btn) return;
                        var url = btn.getAttribute('data-tracking-url') || '';
                        if (!url) return;
                        var original = btn.textContent;
                        var done = function () {
                            btn.textContent = btn.classList.contains('campaign-action-btn') ? '✓' : '✓ Copied';
                            setTimeout(function () { btn.textContent = original; }, 1500);
                        };
                        var fallback = function () {
                            var ta = document.createElement('textarea');
                            ta.value = url;
                            ta.setAttribute('readonly', '');
                            ta.style.position = 'fixed';
                            ta.style.left = '-9999px';
                            document.body.appendChild(ta);
                            ta.select();
                            try { document.execCommand('copy'); done(); } catch (e) {}
                            document.body.removeChild(ta);
                        };
                        if (navigator.clipboard && navigator.clipboard.writeText) {
                            navigator.clipboard.writeText(url).then(done).catch(fallback);
                        } else {
                            fallback();
                        }
                    }

                    (function initCampaignListSearch() {
                        var input = document.getElementById('campaignSearchInput');
                        if (!input) return;
                        var timer = null;
                        var lastSubmitted = <?= json_encode($campaignsSearchQ) ?>;
                        function go() {
                            var q = (input.value || '').trim();
                            if (q === lastSubmitted) return;
                            var url = new URL(window.location.href);
                            url.searchParams.set('campaigns_page', '1');
                            if (q) { url.searchParams.set('campaigns_q', q); }
                            else { url.searchParams.delete('campaigns_q'); }
                            window.location = url.toString();
                        }
                        input.addEventListener('input', function () {
                            clearTimeout(timer);
                            timer = setTimeout(go, 400);
                        });
                        input.addEventListener('keydown', function (e) {
                            if (e.key === 'Enter') {
                                e.preventDefault();
                                clearTimeout(timer);
                                go();
                            }
                        });
                    })();
                </script>
                
</div>
                <script>
                    function toggleGroup(groupId) {
                        const rows = document.querySelectorAll('tr.campaign-row[data-group-id="' + groupId + '"]');
                        const toggle = document.getElementById('toggle-' + groupId);
                        if (!toggle || !rows.length) return;

                        const opening = toggle.textContent === '▶';
                        rows.forEach(function(row) {
                            row.style.display = opening ? '' : 'none';
                        });
                        toggle.textContent = opening ? '▼' : '▶';
                    }

                    (function loadCampaignListStats() {
                        var wrap = document.querySelector('[data-campaign-list-stats-url]');
                        var statusEl = document.getElementById('campaign-list-stats-status');
                        if (!wrap) {
                            if (statusEl) statusEl.style.display = 'none';
                            return;
                        }
                        var url = wrap.getAttribute('data-campaign-list-stats-url');
                        if (!url) return;

                        // Dim mobile metric cells too while AJAX fills in.
                        document.querySelectorAll('.mobile-only').forEach(function(el) {
                            el.classList.add('campaign-list-stats-loading');
                        });

                        function clearStatsLoading() {
                            wrap.classList.remove('campaign-list-stats-loading');
                            document.querySelectorAll('.campaign-list-stats-loading').forEach(function(el) {
                                el.classList.remove('campaign-list-stats-loading');
                            });
                            if (statusEl) statusEl.style.display = 'none';
                        }

                        function fmtMoney(n) {
                            n = Number(n) || 0;
                            return '$' + n.toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
                        }
                        function fmtInt(n) {
                            return (Number(n) || 0).toLocaleString();
                        }
                        function fmtRoi(n) {
                            n = Number(n) || 0;
                            if (n >= 99999) return '∞';
                            return n.toFixed(1) + '%';
                        }

                        function applyCampaignStats(id, s) {
                            var views = s.views || 0;
                            var lp = s.lp_clicks || 0;
                            var direct = s.direct_clicks || 0;
                            // LP CTA + direct-to-offer actions (DTO campaigns have lp_clicks=0)
                            var clicks = lp + direct;
                            var conv = s.conversions || 0;
                            var cost = s.cost || 0;
                            var revenue = s.revenue || 0;
                            var profit = (typeof s.profit === 'number') ? s.profit : (revenue - cost);
                            var roi = s.roi || 0;

                            document.querySelectorAll('[data-campaign-id="' + id + '"]').forEach(function(root) {
                                root.setAttribute('data-sort-views', views);
                                root.setAttribute('data-sort-clicks', clicks);
                                root.setAttribute('data-sort-conv', conv);
                                root.setAttribute('data-sort-cost', cost);
                                root.setAttribute('data-sort-revenue', revenue);
                                root.setAttribute('data-sort-profit', profit);
                                root.setAttribute('data-sort-roi', roi);
                                root.setAttribute('data-views', views);
                                root.setAttribute('data-lp', lp);
                                root.setAttribute('data-direct', direct);
                                root.setAttribute('data-conversions', conv);
                                root.setAttribute('data-cost', String(cost));
                                root.setAttribute('data-revenue', String(revenue));

                                var el;
                                el = root.querySelector('.cl-stat-views'); if (el) el.textContent = fmtInt(views);
                                el = root.querySelector('.cl-stat-clicks'); if (el) el.textContent = fmtInt(clicks);
                                el = root.querySelector('.cl-stat-conv'); if (el) el.textContent = fmtInt(conv);
                                el = root.querySelector('.cl-stat-cost'); if (el) el.textContent = fmtMoney(cost);
                                el = root.querySelector('.cl-stat-revenue');
                                if (el) {
                                    el.textContent = fmtMoney(revenue);
                                    el.style.color = revenue > 0 ? '#28a745' : '#666';
                                    el.style.fontWeight = revenue > 0 ? '600' : '400';
                                }
                                el = root.querySelector('.cl-stat-profit');
                                if (el) {
                                    el.textContent = fmtMoney(profit);
                                    el.style.color = profit >= 0 ? '#28a745' : '#d32f2f';
                                    el.style.fontWeight = '600';
                                }
                                el = root.querySelector('.cl-stat-roi');
                                if (el) {
                                    el.textContent = fmtRoi(roi);
                                    el.style.color = roi >= 0 ? '#28a745' : '#d32f2f';
                                }
                            });
                        }

                        function refreshGroupTotals() {
                            document.querySelectorAll('tr.group-header[data-group-id]').forEach(function(header) {
                                var gid = header.getAttribute('data-group-id');
                                var rows = document.querySelectorAll('tr.campaign-row[data-group-id="' + gid + '"]');
                                var views = 0, clicks = 0, conv = 0, cost = 0, revenue = 0, profit = 0;
                                rows.forEach(function(row) {
                                    views += parseFloat(row.getAttribute('data-sort-views') || '0') || 0;
                                    clicks += parseFloat(row.getAttribute('data-sort-clicks') || '0') || 0;
                                    conv += parseFloat(row.getAttribute('data-sort-conv') || '0') || 0;
                                    cost += parseFloat(row.getAttribute('data-sort-cost') || '0') || 0;
                                    revenue += parseFloat(row.getAttribute('data-sort-revenue') || '0') || 0;
                                    profit += parseFloat(row.getAttribute('data-sort-profit') || '0') || 0;
                                });
                                var roi = cost > 0 ? ((revenue - cost) / cost) * 100 : (revenue > 0 ? 99999.9 : 0);
                                header.setAttribute('data-sort-views', views);
                                header.setAttribute('data-sort-clicks', clicks);
                                header.setAttribute('data-sort-conv', conv);
                                header.setAttribute('data-sort-cost', cost);
                                header.setAttribute('data-sort-revenue', revenue);
                                header.setAttribute('data-sort-profit', profit);
                                header.setAttribute('data-sort-roi', roi);
                                var lpSum = 0, directSum = 0;
                                rows.forEach(function(row) {
                                    lpSum += parseFloat(row.getAttribute('data-lp') || '0') || 0;
                                    directSum += parseFloat(row.getAttribute('data-direct') || '0') || 0;
                                });
                                header.setAttribute('data-views', views);
                                header.setAttribute('data-lp', lpSum);
                                header.setAttribute('data-direct', directSum);
                                header.setAttribute('data-conversions', conv);
                                header.setAttribute('data-cost', String(cost));
                                header.setAttribute('data-revenue', String(revenue));
                                var el;
                                el = header.querySelector('.cl-stat-views'); if (el) el.textContent = fmtInt(views);
                                el = header.querySelector('.cl-stat-clicks'); if (el) el.textContent = fmtInt(clicks);
                                el = header.querySelector('.cl-stat-conv'); if (el) el.textContent = fmtInt(conv);
                                el = header.querySelector('.cl-stat-cost'); if (el) el.textContent = fmtMoney(cost);
                                el = header.querySelector('.cl-stat-revenue');
                                if (el) {
                                    el.textContent = fmtMoney(revenue);
                                    el.style.color = revenue > 0 ? '#28a745' : '#666';
                                }
                                el = header.querySelector('.cl-stat-profit');
                                if (el) {
                                    el.textContent = fmtMoney(profit);
                                    el.style.color = profit >= 0 ? '#28a745' : '#d32f2f';
                                }
                                el = header.querySelector('.cl-stat-roi');
                                if (el) {
                                    el.textContent = fmtRoi(roi);
                                    el.style.color = roi >= 0 ? '#28a745' : '#d32f2f';
                                }

                                var mobileSummary = document.querySelector('.mobile-group-summary[data-group-id="' + gid + '"]');
                                if (mobileSummary) {
                                    el = mobileSummary.querySelector('.cl-stat-views'); if (el) el.textContent = fmtInt(views);
                                    el = mobileSummary.querySelector('.cl-stat-clicks'); if (el) el.textContent = fmtInt(clicks);
                                    el = mobileSummary.querySelector('.cl-stat-conv'); if (el) el.textContent = fmtInt(conv);
                                    el = mobileSummary.querySelector('.cl-stat-cost'); if (el) el.textContent = fmtMoney(cost);
                                    el = mobileSummary.querySelector('.cl-stat-revenue'); if (el) el.textContent = fmtMoney(revenue);
                                    el = mobileSummary.querySelector('.cl-stat-profit');
                                    if (el) {
                                        el.textContent = fmtMoney(profit);
                                        el.style.color = profit >= 0 ? '#28a745' : '#d32f2f';
                                    }
                                    el = mobileSummary.querySelector('.cl-stat-roi'); if (el) el.textContent = fmtRoi(roi);
                                }
                            });
                        }

                        var listAbort = (typeof AbortController !== 'undefined') ? new AbortController() : null;
                        window.addEventListener('pagehide', function() {
                            if (listAbort) listAbort.abort();
                        });

                        function fetchListStats(attempt) {
                            return fetch(url, {
                                credentials: 'same-origin',
                                headers: { 'Accept': 'application/json' },
                                signal: listAbort ? listAbort.signal : undefined
                            }).then(function(res) {
                                return res.json().then(function(data) {
                                    return { status: res.status, data: data };
                                });
                            }).then(function(result) {
                                if (result.data && result.data.busy && attempt < 2) {
                                    return new Promise(function(resolve) {
                                        setTimeout(function() { resolve(fetchListStats(attempt + 1)); }, 800);
                                    });
                                }
                                return result;
                            });
                        }

                        fetchListStats(0)
                            .then(function(result) {
                                var data = result.data;
                                if (!data || !data.ok || !data.stats) {
                                    clearStatsLoading();
                                    if (statusEl) {
                                        statusEl.style.display = 'block';
                                        statusEl.className = '';
                                        statusEl.style.cssText = 'font-size:12px;color:#c62828;margin-bottom:8px;';
                                        statusEl.textContent = (data && data.error) ? data.error : 'Could not load performance stats.';
                                    }
                                    return;
                                }
                                Object.keys(data.stats).forEach(function(id) {
                                    applyCampaignStats(id, data.stats[id]);
                                });
                                refreshGroupTotals();
                                clearStatsLoading();
                                if (window.KumaCampaignListColumns && typeof window.KumaCampaignListColumns.apply === 'function') {
                                    window.KumaCampaignListColumns.apply();
                                }
                            })
                            .catch(function(err) {
                                if (err && (err.name === 'AbortError' || err.code === 20)) {
                                    return;
                                }
                                clearStatsLoading();
                                if (statusEl) {
                                    statusEl.style.display = 'block';
                                    statusEl.className = '';
                                    statusEl.style.cssText = 'font-size:12px;color:#c62828;margin-bottom:8px;';
                                    statusEl.textContent = 'Could not load performance stats.';
                                }
                            });
                    })();

                    (function initCampaignsTableSort() {
                        var table = document.querySelector('.campaigns-table-sortable');
                        if (!table) return;
                        var stringKeys = { name: 1, traffic_source: 1, flow_type: 1, status: 1 };
                        // Header clicks navigate so sort runs on the full filtered set before pagination.
                        table.querySelector('thead').addEventListener('click', function(e) {
                            if (e.target && (e.target.id === 'campaign-select-all' || (e.target.closest && e.target.closest('.col-select')))) {
                                return;
                            }
                            var th = e.target && e.target.closest ? e.target.closest('.sortable-col') : null;
                            if (!th || !table.contains(th)) return;
                            e.preventDefault();
                            var key = th.getAttribute('data-sort-key');
                            if (!key) return;
                            var type = th.getAttribute('data-sort-type') || (stringKeys[key] ? 'string' : 'number');
                            var currentKey = table.getAttribute('data-sort-key') || '';
                            var currentDir = table.getAttribute('data-sort-dir') || 'asc';
                            var dir;
                            if (key === currentKey) {
                                dir = currentDir === 'asc' ? 'desc' : 'asc';
                            } else {
                                dir = type === 'string' ? 'asc' : 'desc';
                            }
                            var url = new URL(window.location.href);
                            url.searchParams.set('campaigns_sort', key);
                            url.searchParams.set('campaigns_dir', dir);
                            url.searchParams.set('campaigns_page', '1');
                            if (!url.searchParams.get('campaigns_per_page')) {
                                url.searchParams.set('campaigns_per_page', '25');
                            }
                            window.location = url.toString();
                        });
                    })();

                    (function initCampaignBulkBar() {
                        var bar = document.getElementById('campaign-bulk-bar');
                        var table = document.querySelector('.campaigns-table-sortable');
                        if (!bar || !table) return;
                        var countEl = document.getElementById('campaign-bulk-count');
                        var selectAll = document.getElementById('campaign-select-all');
                        var btnEdit = document.getElementById('campaign-bulk-edit');
                        var btnClone = document.getElementById('campaign-bulk-clone');
                        var btnStats = document.getElementById('campaign-bulk-stats');
                        var btnClear = document.getElementById('campaign-bulk-clear');
                        var canEdit = bar.getAttribute('data-can-edit') === '1';
                        var canClone = bar.getAttribute('data-can-clone') === '1';
                        var csrf = bar.getAttribute('data-csrf') || '';

                        function visibleRowChecks() {
                            return Array.prototype.slice.call(table.querySelectorAll('tbody tr.campaign-row .campaign-row-select')).filter(function (cb) {
                                var row = cb.closest('tr');
                                return row && row.style.display !== 'none';
                            });
                        }

                        function selectedChecks() {
                            return visibleRowChecks().filter(function (cb) { return cb.checked; });
                        }

                        function selectedIds() {
                            return selectedChecks().map(function (cb) { return parseInt(cb.value, 10); }).filter(function (id) { return id > 0; });
                        }

                        function refreshBar() {
                            var ids = selectedIds();
                            var n = ids.length;
                            if (countEl) countEl.textContent = String(n);
                            if (n > 0) {
                                bar.classList.add('is-visible');
                                bar.removeAttribute('hidden');
                            } else {
                                bar.classList.remove('is-visible');
                                bar.setAttribute('hidden', 'hidden');
                            }
                            if (btnEdit) {
                                btnEdit.disabled = !(canEdit && n === 1);
                                btnEdit.title = n === 1 ? 'Edit selected campaign' : 'Select exactly one campaign to edit';
                            }
                            if (btnClone) {
                                btnClone.disabled = !(canClone && n >= 1);
                            }
                            if (btnStats) {
                                btnStats.disabled = n < 1;
                            }
                            if (selectAll) {
                                var vis = visibleRowChecks();
                                var checked = vis.filter(function (cb) { return cb.checked; }).length;
                                selectAll.checked = vis.length > 0 && checked === vis.length;
                                selectAll.indeterminate = checked > 0 && checked < vis.length;
                            }
                        }

                        table.addEventListener('change', function (e) {
                            if (!e.target || !e.target.classList || !e.target.classList.contains('campaign-row-select')) return;
                            refreshBar();
                        });

                        if (selectAll) {
                            selectAll.addEventListener('change', function () {
                                var on = !!selectAll.checked;
                                visibleRowChecks().forEach(function (cb) { cb.checked = on; });
                                refreshBar();
                            });
                        }

                        if (btnClear) {
                            btnClear.addEventListener('click', function () {
                                visibleRowChecks().forEach(function (cb) { cb.checked = false; });
                                if (selectAll) {
                                    selectAll.checked = false;
                                    selectAll.indeterminate = false;
                                }
                                refreshBar();
                            });
                        }

                        if (btnEdit) {
                            btnEdit.addEventListener('click', function () {
                                var ids = selectedIds();
                                if (!canEdit || ids.length !== 1) return;
                                window.location = '?page=campaigns&action=edit&id=' + ids[0];
                            });
                        }

                        if (btnStats) {
                            btnStats.addEventListener('click', function () {
                                var ids = selectedIds();
                                if (ids.length < 1) return;
                                if (ids.length === 1) {
                                    window.location = '?page=campaign-stats&campaign_id=' + ids[0];
                                    return;
                                }
                                window.location = '?page=campaign-stats&campaign_ids=' + encodeURIComponent(ids.join(','));
                            });
                        }

                        if (btnClone) {
                            btnClone.addEventListener('click', function () {
                                var ids = selectedIds();
                                if (!canClone || ids.length < 1) return;
                                var msg = ids.length === 1
                                    ? 'Clone this campaign?'
                                    : ('Clone ' + ids.length + ' selected campaigns?');
                                if (!window.confirm(msg)) return;

                                function postClone(id) {
                                    var body = new URLSearchParams();
                                    body.set('app_csrf', csrf);
                                    return fetch('?page=campaigns&action=clone&id=' + encodeURIComponent(String(id)), {
                                        method: 'POST',
                                        credentials: 'same-origin',
                                        headers: {
                                            'Content-Type': 'application/x-www-form-urlencoded',
                                            'X-CSRF-Token': csrf
                                        },
                                        body: body.toString(),
                                        redirect: 'follow'
                                    });
                                }

                                btnClone.disabled = true;
                                var chain = Promise.resolve();
                                ids.forEach(function (id) {
                                    chain = chain.then(function () { return postClone(id); });
                                });
                                chain.then(function () {
                                    window.location.reload();
                                }).catch(function () {
                                    btnClone.disabled = false;
                                    window.alert('Clone failed. Refresh and try again.');
                                });
                            });
                        }

                        refreshBar();
                    })();
                </script>
                <?php
                $campListColJs = __DIR__ . '/../public/assets/js/campaign-list-columns.js';
                $campListColVer = (string) (@filemtime($campListColJs) ?: 1);
                ?>
                <script src="<?= ASSETS_BASE_URL ?>/assets/js/campaign-list-columns.js?v=<?= htmlspecialchars($campListColVer) ?>"></script>
            <?php endif; ?>
        </div>
    </div>

<?php elseif ($action === 'add' || $action === 'edit'): 
    // Check permissions
            if ($action === 'add' && $permission && !$permission->hasPermission(Permission::PERM_CAMPAIGN_CREATE) && !$hasNoRoles) {
                $errors['general'] = 'You do not have permission to create campaigns';
                $action = 'list';
    } elseif ($action === 'edit' && (!$permission || !$permission->hasPermission(Permission::PERM_CAMPAIGN_EDIT))) {
        $errors['general'] = 'You do not have permission to edit campaigns';
        $action = 'list';
    }
    
    if ($action === 'list'): ?>
    <!-- Redirect handled above -->
<?php else: ?>
    <div class="card">
        <div class="card-header">
            <h2 class="card-title">
                <?php if ($action === 'edit' && isset($editCampaign['id'])): ?>
                    Edit Campaign #<?= (int)$editCampaign['id'] ?> (<?= htmlspecialchars($editCampaign['name']) ?>) <span style="font-size: 13px; font-weight: normal; color: #666; margin-left: 8px;">Key: <code><?= htmlspecialchars($editCampaign['campaign_key'] ?? '') ?></code></span>
                <?php elseif ($action === 'edit'): ?>
                    Edit Campaign
                <?php else: ?>
                    Create Campaign
                <?php endif; ?>
            </h2>
            <div style="display: flex; gap: 8px; align-items: center;">
                <a href="?page=campaigns" class="btn btn-secondary">← Back</a>
                <?php if ($action === 'edit' && isset($editCampaign['id'])): ?>
                    <a href="?page=campaign-stats&campaign_id=<?= (int)$editCampaign['id'] ?>" 
                       class="btn btn-secondary"
                       style="display: inline-flex; align-items: center; gap: 6px;">
                        📊 Stats
                    </a>
                <?php endif; ?>
            </div>
        </div>
        <div class="card-body">
            <form method="post" action="?page=campaigns<?= $action === 'edit' && $id ? '&action=edit&id=' . (int)$id : ($action === 'add' ? '&action=add' : '') ?>" id="campaign-form">
                <?= Csrf::field() ?>
                <input type="hidden" name="action" value="<?= htmlspecialchars($action) ?>">
                <?php if ($id): ?>
                <input type="hidden" name="id" value="<?= (int)$id ?>">
                <?php endif; ?>
                <?php include __DIR__ . '/partials/campaign-form-main-settings.php'; ?>

                <!-- Redirect Rules (Accordion) -->
                <details class="campaign-optional-details">
                    <summary>
                        <img src="<?= ASSETS_BASE_URL ?>/assets/images/redirectrulesbear.png" alt="">
                        Redirect Rules (Optional)
                    </summary>
                    <div class="campaign-optional-details__body">
                        <p class="campaign-optional-details__hint">
                            Create rules to redirect traffic based on token values. Rules are checked in order — first matching rule triggers redirect.
                            Multiple countries: use operator <strong>In List</strong> with ISO codes (e.g. <code>BG, ES, PT</code>), not full country names.
                            OR logic: add separate rules (first match wins). Conditions inside one rule are AND.
                            Connection Type values: <code>Cellular</code>, <code>Broadband</code>, <code>Corporate</code>, <code>Unknown</code> (Wi‑Fi is stored as Broadband).
                        </p>
                        
                        <div id="redirect_rules_container">
                            <?php
                            $editRedirectRules = [];
                            if ($action === 'edit' && $editCampaign && !empty($editCampaign['redirect_rules_json'])) {
                                $editRedirectRules = is_array($editCampaign['redirect_rules_json']) 
                                    ? $editCampaign['redirect_rules_json'] 
                                    : json_decode($editCampaign['redirect_rules_json'], true) ?? [];
                            }
                            // Get all available tokens for redirect rule dropdown
                            // 1. Custom campaign tokens
                            $customTokensForRules = [];
                            if ($action === 'edit' && $editCampaign && !empty($editCampaign['custom_tokens_json'])) {
                                $customTokensForRules = is_array($editCampaign['custom_tokens_json']) 
                                    ? $editCampaign['custom_tokens_json'] 
                                    : json_decode($editCampaign['custom_tokens_json'], true) ?? [];
                            }
                            
                            // 2. Built-in tracker tokens
                            $builtInTokensForRules = [
                                ['name' => 'Location (Country)', 'parameter' => 'country', 'source' => 'Built-in'],
                                ['name' => 'State/Region', 'parameter' => 'region', 'source' => 'Built-in'],
                                ['name' => 'City', 'parameter' => 'city', 'source' => 'Built-in'],
                                ['name' => 'Device', 'parameter' => 'device', 'source' => 'Built-in'],
                                ['name' => 'Device Brand', 'parameter' => 'device_brand', 'source' => 'Built-in'],
                                ['name' => 'Device Model', 'parameter' => 'device_model', 'source' => 'Built-in'],
                                ['name' => 'Operating System', 'parameter' => 'os', 'source' => 'Built-in'],
                                ['name' => 'OS Version', 'parameter' => 'os_version', 'source' => 'Built-in'],
                                ['name' => 'Browser', 'parameter' => 'browser', 'source' => 'Built-in'],
                                ['name' => 'Browser Version', 'parameter' => 'browser_version', 'source' => 'Built-in'],
                                ['name' => 'IP Address', 'parameter' => 'ip', 'source' => 'Built-in'],
                                ['name' => 'ISP / Carrier', 'parameter' => 'isp', 'source' => 'Built-in'],
                                ['name' => 'Connection Type', 'parameter' => 'connection_type', 'source' => 'Built-in'],
                            ];
                            
                            // 3. Traffic source tokens
                            $trafficSourceTokensForRules = [];
                            // Get traffic source ID from edit campaign or from POST (for new campaigns)
                            $selectedTrafficSourceId = null;
                            if ($action === 'edit' && $editCampaign) {
                                $selectedTrafficSourceId = $editCampaign['traffic_source_id'] ?? null;
                            } elseif ($action === 'add' && isset($_POST['traffic_source_id'])) {
                                $selectedTrafficSourceId = !empty($_POST['traffic_source_id']) ? (int)$_POST['traffic_source_id'] : null;
                            }
                            $isAutoDetect = empty($selectedTrafficSourceId);
                            
                            if ($isAutoDetect) {
                                // Auto-detect: Get tokens from ALL traffic sources
                                foreach ($trafficSources as $ts) {
                                    $tsTokens = is_array($ts['tokens_json']) 
                                        ? $ts['tokens_json'] 
                                        : json_decode($ts['tokens_json'] ?? '[]', true) ?? [];
                                    foreach ($tsTokens as $tsToken) {
                                        if (!empty($tsToken['name']) && !empty($tsToken['parameter'])) {
                                            $trafficSourceTokensForRules[] = [
                                                'name' => $tsToken['name'],
                                                'parameter' => $tsToken['parameter'],
                                                'source' => $ts['name'] ?? 'Unknown Traffic Source'
                                            ];
                                        }
                                    }
                                }
                            } else {
                                // Specific traffic source: Get tokens from selected traffic source only
                                foreach ($trafficSources as $ts) {
                                    if ($ts['id'] == $selectedTrafficSourceId) {
                                        $tsTokens = is_array($ts['tokens_json']) 
                                            ? $ts['tokens_json'] 
                                            : json_decode($ts['tokens_json'] ?? '[]', true) ?? [];
                                        foreach ($tsTokens as $tsToken) {
                                            if (!empty($tsToken['name']) && !empty($tsToken['parameter'])) {
                                                $trafficSourceTokensForRules[] = [
                                                    'name' => $tsToken['name'],
                                                    'parameter' => $tsToken['parameter'],
                                                    'source' => $ts['name'] ?? 'Traffic Source'
                                                ];
                                            }
                                        }
                                        break;
                                    }
                                }
                            }
                            
                            // Combine all tokens for the dropdown
                            $allTokensForRules = [];
                            
                            // Add custom tokens
                            foreach ($customTokensForRules as $token) {
                                $allTokensForRules[] = [
                                    'name' => $token['name'] ?? '',
                                    'parameter' => $token['parameter'] ?? '',
                                    'source' => 'Custom Token'
                                ];
                            }
                            
                            // Add built-in tokens
                            foreach ($builtInTokensForRules as $token) {
                                $allTokensForRules[] = $token;
                            }
                            
                            // Add traffic source tokens
                            foreach ($trafficSourceTokensForRules as $token) {
                                $allTokensForRules[] = $token;
                            }
                            
                            foreach ($editRedirectRules as $idx => $rule): 
                                $rule = $rule ?? [];
                                $ruleConditions = \SimpleKuma\Tracking\RedirectRuleConditions::fromRule(is_array($rule) ? $rule : []);
                                $primaryCond = $ruleConditions[0] ?? null;
                                if ($primaryCond !== null) {
                                    $rule = array_merge($rule, $primaryCond);
                                }
                                $extraConditions = array_slice($ruleConditions, 1);
                            ?>
                            <div class="redirect-rule-row" data-rule-index="<?= (int) $idx ?>" style="background: #f9f9f9; padding: 16px; border: 2px solid #ddd; border-radius: 4px; margin-bottom: 12px;">
                                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px; gap: 8px; flex-wrap: wrap;">
                                    <strong class="redirect-rule-number" style="color: var(--accent);">Rule #<?= $idx + 1 ?></strong>
                                    <div style="display: flex; gap: 6px; align-items: center;">
                                        <button type="button" class="btn btn-outline" onclick="moveRedirectRule(this, -1)"
                                                style="padding: 4px 8px; font-size: 12px;" title="Move up" aria-label="Move rule up">↑</button>
                                        <button type="button" class="btn btn-outline" onclick="moveRedirectRule(this, 1)"
                                                style="padding: 4px 8px; font-size: 12px;" title="Move down" aria-label="Move rule down">↓</button>
                                        <button type="button" class="btn btn-outline" onclick="removeRedirectRule(this)"
                                                style="padding: 4px 8px; font-size: 12px; color: #d32f2f;">× Remove</button>
                                    </div>
                        </div>
                                <div style="display: grid; grid-template-columns: 2fr 1.5fr 2fr 3fr; gap: 12px; margin-bottom: 12px;">
                                    <div>
                                        <label style="display: block; font-size: 12px; font-weight: 500; margin-bottom: 4px;">Token Name</label>
                                        <select name="redirect_rule_token[]"
                                                style="width: 100%; padding: 8px; border: 2px solid #ddd; border-radius: 4px;">
                                            <option value="">Select token...</option>
                                            <?php if (!empty($customTokensForRules)): ?>
                                                <optgroup label="Custom Tokens">
                                                    <?php foreach ($customTokensForRules as $token): ?>
                                                        <?php 
                                                        $tokenIdentifier = 'custom:' . htmlspecialchars($token['name']);
                                                        $savedTokenName = $rule['token_name'] ?? '';
                                                        $savedTokenSource = $rule['token_source'] ?? '';
                                                        // Match: exact source match, or backward compatibility (name match with no source = don't auto-select custom, prioritize built-in)
                                                        $isSelected = ($savedTokenSource === 'custom' && $savedTokenName === $token['name']);
                                                        ?>
                                                        <option value="<?= $tokenIdentifier ?>" 
                                                                <?= $isSelected ? 'selected' : '' ?>>
                                                            <?= htmlspecialchars($token['name']) ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </optgroup>
                                            <?php endif; ?>
                                            
                                            <?php if (!empty($builtInTokensForRules)): ?>
                                                <optgroup label="Built-in Tokens">
                                                    <?php foreach ($builtInTokensForRules as $token): ?>
                                                        <?php 
                                                        $tokenIdentifier = 'builtin:' . htmlspecialchars($token['name']);
                                                        $savedTokenName = $rule['token_name'] ?? '';
                                                        $savedTokenSource = $rule['token_source'] ?? '';
                                                        // Match: exact source match, or backward compatibility (name match with no source = assume built-in)
                                                        $isSelected = ($savedTokenSource === 'builtin' && $savedTokenName === $token['name']) 
                                                            || (empty($savedTokenSource) && $savedTokenName === $token['name']);
                                                        ?>
                                                        <option value="<?= $tokenIdentifier ?>" 
                                                                <?= $isSelected ? 'selected' : '' ?>>
                                                            <?= htmlspecialchars($token['name']) ?>
                                                        </option>
                                                    <?php endforeach; ?>
                                                </optgroup>
                                            <?php endif; ?>
                                            
                                            <?php if (!empty($trafficSourceTokensForRules)): ?>
                                                <?php 
                                                // Group traffic source tokens by source name
                                                $groupedTsTokens = [];
                                                foreach ($trafficSourceTokensForRules as $token) {
                                                    $source = $token['source'] ?? 'Unknown';
                                                    if (!isset($groupedTsTokens[$source])) {
                                                        $groupedTsTokens[$source] = [];
                                                    }
                                                    $groupedTsTokens[$source][] = $token;
                                                }
                                                ?>
                                                <?php foreach ($groupedTsTokens as $sourceName => $tokens): ?>
                                                    <optgroup label="Traffic Source: <?= htmlspecialchars($sourceName) ?>">
                                                        <?php foreach ($tokens as $token): ?>
                                                            <?php 
                                                            $tokenIdentifier = 'traffic_source:' . htmlspecialchars($sourceName) . ':' . htmlspecialchars($token['name']);
                                                            $savedTokenName = $rule['token_name'] ?? '';
                                                            $savedTokenSource = $rule['token_source'] ?? '';
                                                            $expectedSource = 'traffic_source:' . htmlspecialchars($sourceName);
                                                            // Match: exact source and name match
                                                            $isSelected = ($savedTokenSource === $expectedSource && $savedTokenName === $token['name']);
                                                            ?>
                                                            <option value="<?= $tokenIdentifier ?>" 
                                                                    <?= $isSelected ? 'selected' : '' ?>>
                                                                <?= htmlspecialchars($token['name']) ?>
                                                            </option>
                                                        <?php endforeach; ?>
                                                    </optgroup>
                                                <?php endforeach; ?>
                                            <?php endif; ?>
                                        </select>
                </div>
                                    <div>
                                        <label style="display: block; font-size: 12px; font-weight: 500; margin-bottom: 4px;">Operator</label>
                                        <select name="redirect_rule_operator[]"
                                                style="width: 100%; padding: 8px; border: 2px solid #ddd; border-radius: 4px;">
                                            <option value="equals" <?= ($rule['operator'] ?? '') === 'equals' ? 'selected' : '' ?>>Equals (=)</option>
                                            <option value="not_equals" <?= ($rule['operator'] ?? '') === 'not_equals' ? 'selected' : '' ?>>Not Equals (≠)</option>
                                            <option value="in_list" <?= ($rule['operator'] ?? '') === 'in_list' ? 'selected' : '' ?>>In List</option>
                                            <option value="not_in_list" <?= ($rule['operator'] ?? '') === 'not_in_list' ? 'selected' : '' ?>>Not In List</option>
                                            <option value="contains" <?= ($rule['operator'] ?? '') === 'contains' ? 'selected' : '' ?>>Contains</option>
                                            <option value="not_contains" <?= ($rule['operator'] ?? '') === 'not_contains' ? 'selected' : '' ?>>Doesn't Contain</option>
                                            <option value="starts_with" <?= ($rule['operator'] ?? '') === 'starts_with' ? 'selected' : '' ?>>Starts With</option>
                                            <option value="ends_with" <?= ($rule['operator'] ?? '') === 'ends_with' ? 'selected' : '' ?>>Ends With</option>
                                            <option value="is_not_empty" <?= ($rule['operator'] ?? '') === 'is_not_empty' ? 'selected' : '' ?>>Exists (is not empty)</option>
                                            <option value="is_empty" <?= ($rule['operator'] ?? '') === 'is_empty' ? 'selected' : '' ?>>Is Empty (missing)</option>
                                        </select>
                                    </div>
                                    <div>
                                        <label style="display: block; font-size: 12px; font-weight: 500; margin-bottom: 4px;">Value to Match</label>
                                        <input type="text" name="redirect_rule_value[]" 
                                               value="<?= htmlspecialchars($rule['value'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                               style="width: 100%; padding: 8px; border: 2px solid #ddd; border-radius: 4px;"
                                               placeholder="Value (or list: a,b,c)">
                                    </div>
                                    <div>
                                        <label style="display: block; font-size: 12px; font-weight: 500; margin-bottom: 4px;">Redirect URL</label>
                                        <input type="url" name="redirect_rule_url[]"
                                               class="redirect-rule-url-input"
                                               value="<?= htmlspecialchars($rule['redirect_url'] ?? '', ENT_QUOTES, 'UTF-8') ?>"
                                               style="width: 100%; padding: 8px; border: 2px solid #ddd; border-radius: 4px;"
                                               placeholder="https://example.com">
                                        <?php if (!empty($offers)): ?>
                                        <select class="redirect-rule-offer-picker"
                                                style="width: 100%; margin-top: 6px; padding: 6px 8px; border: 2px solid #ddd; border-radius: 4px; font-size: 12px;"
                                                aria-label="Fill redirect URL from an offer"
                                                onchange="applyRedirectRuleOfferPicker(this)">
                                            <option value="">Or pick an existing offer…</option>
                                            <?php foreach ($offers as $off): ?>
                                            <option value="<?= htmlspecialchars((string)($off['url'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                                                #<?= (int)$off['id'] ?> — <?= htmlspecialchars((string)($off['name'] ?? 'Offer')) ?>
                                            </option>
                                            <?php endforeach; ?>
                                        </select>
                                        <?php endif; ?>
                                    </div>
                                </div>
                                <div class="redirect-rule-extra-conditions" data-extra-conditions style="margin: 0 0 12px;">
                                    <?php foreach ($extraConditions as $extraCond): ?>
                                    <div class="redirect-rule-extra-row" style="display:grid;grid-template-columns:2fr 1.5fr 2fr 1fr auto;gap:8px;margin-bottom:8px;align-items:end;">
                                        <div>
                                            <label style="display:block;font-size:11px;font-weight:500;margin-bottom:4px;">AND token</label>
                                            <select name="redirect_rule_extra_token[<?= (int) $idx ?>][]" style="width:100%;padding:8px;border:2px solid #ddd;border-radius:4px;">
                                                <option value="">Select token...</option>
                                                <?php
                                                $extraName = $extraCond['token_name'] ?? '';
                                                $extraSource = $extraCond['token_source'] ?? '';
                                                foreach ($customTokensForRules as $token) {
                                                    $tid = 'custom:' . htmlspecialchars($token['name']);
                                                    $sel = ($extraSource === 'custom' && $extraName === $token['name']) ? ' selected' : '';
                                                    echo '<option value="' . $tid . '"' . $sel . '>' . htmlspecialchars($token['name']) . '</option>';
                                                }
                                                foreach ($builtInTokensForRules as $token) {
                                                    $tid = 'builtin:' . htmlspecialchars($token['name']);
                                                    $sel = (($extraSource === 'builtin' || $extraSource === '') && $extraName === $token['name']) ? ' selected' : '';
                                                    echo '<option value="' . $tid . '"' . $sel . '>' . htmlspecialchars($token['name']) . '</option>';
                                                }
                                                foreach ($trafficSourceTokensForRules as $token) {
                                                    $src = $token['source'] ?? 'Unknown';
                                                    $tid = 'traffic_source:' . htmlspecialchars($src) . ':' . htmlspecialchars($token['name']);
                                                    $sel = ($extraSource === ('traffic_source:' . $src) && $extraName === $token['name']) ? ' selected' : '';
                                                    echo '<option value="' . $tid . '"' . $sel . '>' . htmlspecialchars($token['name']) . ' (' . htmlspecialchars($src) . ')</option>';
                                                }
                                                ?>
                                            </select>
                                        </div>
                                        <div>
                                            <label style="display:block;font-size:11px;font-weight:500;margin-bottom:4px;">Operator</label>
                                            <select name="redirect_rule_extra_operator[<?= (int) $idx ?>][]" style="width:100%;padding:8px;border:2px solid #ddd;border-radius:4px;">
                                                <?php foreach (['equals','not_equals','in_list','not_in_list','contains','not_contains','starts_with','ends_with','is_not_empty','is_empty'] as $op): ?>
                                                <option value="<?= $op ?>" <?= ($extraCond['operator'] ?? '') === $op ? 'selected' : '' ?>><?= htmlspecialchars($op) ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                        </div>
                                        <div>
                                            <label style="display:block;font-size:11px;font-weight:500;margin-bottom:4px;">Value</label>
                                            <input type="text" name="redirect_rule_extra_value[<?= (int) $idx ?>][]" value="<?= htmlspecialchars($extraCond['value'] ?? '', ENT_QUOTES, 'UTF-8') ?>" style="width:100%;padding:8px;border:2px solid #ddd;border-radius:4px;" placeholder="Value (empty OK for not_equals)">
                                        </div>
                                        <div>
                                            <label style="display:block;font-size:11px;font-weight:500;margin-bottom:4px;">Case</label>
                                            <select name="redirect_rule_extra_case_sensitive[<?= (int) $idx ?>][]" style="width:100%;padding:8px;border:2px solid #ddd;border-radius:4px;">
                                                <option value="0" <?= empty($extraCond['case_sensitive']) ? 'selected' : '' ?>>No</option>
                                                <option value="1" <?= !empty($extraCond['case_sensitive']) ? 'selected' : '' ?>>Yes</option>
                                            </select>
                                        </div>
                                        <button type="button" class="btn btn-outline" onclick="this.closest('.redirect-rule-extra-row').remove()" style="padding:8px 10px;font-size:12px;color:#d32f2f;" aria-label="Remove condition">×</button>
                                    </div>
                                    <?php endforeach; ?>
                                </div>
                                <div style="margin:0 0 12px;">
                                    <button type="button" class="btn btn-outline btn-sm" onclick="addRedirectRuleCondition(this)" style="font-size:12px;">+ AND condition</button>
                                    <span style="font-size:11px;color:#666;margin-left:8px;">All conditions must match (e.g. country + has fbclid).</span>
                                </div>
                                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px; margin-bottom: 12px;">
                                    <div>
                                        <label style="display: block; font-size: 12px; font-weight: 500; margin-bottom: 4px;">Case Sensitive</label>
                                        <select name="redirect_rule_case_sensitive[]"
                                                style="width: 100%; padding: 8px; border: 2px solid #ddd; border-radius: 4px;">
                                            <option value="0" <?= empty($rule['case_sensitive']) ? 'selected' : '' ?>>No (Default)</option>
                                            <option value="1" <?= !empty($rule['case_sensitive']) ? 'selected' : '' ?>>Yes</option>
                                        </select>
                                    </div>
                                    <div>
                                        <label style="display: block; font-size: 12px; font-weight: 500; margin-bottom: 4px;">Execute On</label>
                                        <div style="display: flex; gap: 16px; margin-top: 8px;">
                                            <label style="display: flex; align-items: center; gap: 4px; cursor: pointer; font-size: 12px;">
                                                <input type="checkbox" name="redirect_rule_execute_on_<?= $idx ?>[]" 
                                                       value="campaign_click"
                                                       <?= !empty($rule['execute_on']) && in_array('campaign_click', $rule['execute_on']) ? 'checked' : '' ?>>
                                                Campaign Click
                                            </label>
                                            <label style="display: flex; align-items: center; gap: 4px; cursor: pointer; font-size: 12px;">
                                                <input type="checkbox" name="redirect_rule_execute_on_<?= $idx ?>[]" 
                                                       value="offer_click"
                                                       <?= !empty($rule['execute_on']) && in_array('offer_click', $rule['execute_on']) ? 'checked' : '' ?>>
                                                Offer Click
                                            </label>
                                        </div>
                                    </div>
                                </div>
                            </div>
                            <?php endforeach; ?>
                        </div>
                        <button type="button" class="btn btn-outline" onclick="addRedirectRule()" id="add_rule_btn" 
                                style="margin-top: 12px;" 
                                aria-label="Add another redirect rule">
                            + Add Redirect Rule
                        </button>
                        <div style="font-size: 12px; color: #666; margin-top: 8px;">
                            Rules are evaluated top to bottom (first match wins). Use ↑ ↓ to reorder.
                            For <strong>In List</strong> / <strong>Not In List</strong>, put multiple values in one field separated by commas or new lines
                            (country codes like <code>US, GB, DE</code>).
                        </div>
                    </div>
                </details>
                
                <!-- Initialize redirect rule tokens for JavaScript (outside details tag) -->
                <script>
                    // Make token data available to JavaScript for addRedirectRule function
                    window.redirectRuleTokens = {
                        custom: <?= json_encode(array_map(function($t) { return ['name' => $t['name'] ?? '', 'parameter' => $t['parameter'] ?? '']; }, $customTokensForRules ?? [])) ?>,
                        builtIn: <?= json_encode($builtInTokensForRules ?? []) ?>,
                        trafficSource: <?= json_encode($trafficSourceTokensForRules ?? []) ?>
                    };
                    window.redirectRuleOffers = <?= json_encode(array_map(static function ($off) {
                        return [
                            'id' => (int)($off['id'] ?? 0),
                            'name' => (string)($off['name'] ?? ''),
                            'url' => (string)($off['url'] ?? ''),
                        ];
                    }, $offers ?? []), JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
                </script>

                <!-- Custom Campaign Tokens (Accordion) -->
                <details class="campaign-optional-details">
                    <summary>
                        <img src="<?= ASSETS_BASE_URL ?>/assets/images/customtokensbear.png" alt="">
                        Custom Campaign Tokens (Optional)
                    </summary>
                    <div class="campaign-optional-details__body">
                        <p class="campaign-optional-details__hint">
                            Define custom tokens specific to this campaign. These are separate from traffic source tokens and can be used for rule-based redirects and analytics filtering.
                        </p>
                        
                        <!-- Table Header -->
                        <div class="custom-tokens-header desktop-only" style="display: grid; grid-template-columns: 60px 2fr 1.5fr 2fr 2.5fr 100px auto; gap: 12px; margin-bottom: 8px; padding: 8px; background: #f0f0f0; border-radius: 4px; font-size: 12px; font-weight: 600;">
                            <div>Token</div>
                            <div>Name</div>
                            <div>Parameter</div>
                            <div>Placeholder</div>
                            <div>URL Append</div>
                            <div style="text-align: center;">Pass To</div>
                            <div></div>
                        </div>
                        
                        <div id="custom_tokens_container">
                            <?php
                            $editCustomTokens = [];
                            if ($action === 'edit' && $editCampaign && !empty($editCampaign['custom_tokens_json'])) {
                                $editCustomTokens = is_array($editCampaign['custom_tokens_json']) 
                                    ? $editCampaign['custom_tokens_json'] 
                                    : json_decode($editCampaign['custom_tokens_json'], true) ?? [];
                            }
                            // Default to 3 rows, but show existing tokens if editing
                            $tokenCount = max(count($editCustomTokens), 3);
                            if ($tokenCount > 20) $tokenCount = 20;
                            
                            // Fill with existing tokens or empty placeholders
                            for ($i = 0; $i < $tokenCount; $i++) {
                                $token = $editCustomTokens[$i] ?? ['name' => '', 'parameter' => '', 'placeholder' => '', 'pass_to_lp' => false, 'pass_to_offer' => false];
                                $tokenNum = $i + 1;
                                $urlAppend = '';
                                if (!empty($token['parameter']) && !empty($token['placeholder'])) {
                                    $urlAppend = '&' . $token['parameter'] . '=' . $token['placeholder'];
                                }
                            ?>
                            <div class="custom-token-row" style="display: grid; grid-template-columns: 60px 2fr 1.5fr 2fr 2.5fr 100px auto; gap: 12px; margin-bottom: 8px; align-items: center;">
                                <div style="text-align: center; font-weight: 600; color: #666;">Token <?= $tokenNum ?></div>
                                <div>
                                    <input type="text" name="custom_token_name[]" 
                                           value="<?= htmlspecialchars($token['name'] ?? '') ?>"
                                           placeholder="Display name"
                                           maxlength="100"
                                           style="width: 100%; padding: 8px; border: 2px solid #ddd; border-radius: 4px; font-size: 13px;"
                                           aria-label="Token name">
                                </div>
                                <div>
                                    <input type="text" name="custom_token_parameter[]" 
                                           value="<?= htmlspecialchars($token['parameter'] ?? '') ?>"
                                           placeholder="e.g., sub1"
                                           maxlength="50"
                                           onchange="updateTokenUrlAppend(this); updateTrackingLink();"
                                           style="width: 100%; padding: 8px; border: 2px solid #ddd; border-radius: 4px; font-size: 13px;"
                                           aria-label="Parameter name">
                                </div>
                                <div>
                                    <input type="text" name="custom_token_placeholder[]" 
                                           value="<?= htmlspecialchars($token['placeholder'] ?? '') ?>"
                                           placeholder="e.g., {value}"
                                           maxlength="100"
                                           onchange="updateTokenUrlAppend(this); updateTrackingLink();"
                                           style="width: 100%; padding: 8px; border: 2px solid #ddd; border-radius: 4px; font-size: 13px;"
                                           aria-label="Placeholder">
                                </div>
                                <div>
                                    <input type="text" class="url-append-display" 
                                           value="<?= htmlspecialchars($urlAppend) ?>"
                                           readonly
                                           style="width: 100%; padding: 8px; background: #f9f9f9; border: 1px solid #ccc; border-radius: 4px; font-size: 12px; font-family: monospace; color: var(--accent);"
                                           aria-label="URL append preview">
                                </div>
                                <div style="display: flex; gap: 8px; justify-content: center;">
                                    <label style="display: flex; align-items: center; gap: 4px; cursor: pointer; font-size: 12px;">
                                        <input type="checkbox" name="custom_token_pass_to_lp_<?= $i ?>[]" 
                                               value="1"
                                               <?= !empty($token['pass_to_lp']) ? 'checked' : '' ?>
                                               style="width: 16px; height: 16px;">
                                        LP
                                    </label>
                                    <label style="display: flex; align-items: center; gap: 4px; cursor: pointer; font-size: 12px;">
                                        <input type="checkbox" name="custom_token_pass_to_offer_<?= $i ?>[]" 
                                               value="1"
                                               <?= !empty($token['pass_to_offer']) ? 'checked' : '' ?>
                                               style="width: 16px; height: 16px;">
                                        Offer
                                    </label>
                                </div>
                                <button type="button" class="btn btn-outline remove-token-btn" onclick="removeCustomTokenRow(this)" 
                                        style="padding: 6px 10px; font-size: 12px;" 
                                        aria-label="Remove token row">× Remove</button>
                            </div>
                            <?php } ?>
                        </div>
                        <button type="button" class="btn btn-outline" onclick="addCustomTokenRow()" id="add_token_btn" 
                                style="margin-top: 12px;" 
                                aria-label="Add another token row">
                            + Add Token
                        </button>
                        <div style="font-size: 12px; color: #666; margin-top: 8px;">
                            💡 Maximum 10 tokens. Parameter names must be unique. Use placeholders like {value} or {{custom_var}} for dynamic values.
                        </div>
                    </div>
                </details>

                <?php
                $guardCampaign = is_array($editCampaign) ? $editCampaign : [];
                $guardMode = $_POST['guard_mode'] ?? ($guardCampaign['guard_mode'] ?? 'off');
                $guardBackupDomainId = $_POST['guard_backup_domain_id'] ?? ($guardCampaign['guard_backup_domain_id'] ?? '');
                $guardBackupLpId = $_POST['guard_backup_lp_id'] ?? ($guardCampaign['guard_backup_lp_id'] ?? '');
                $guardLastResortUrl = $_POST['guard_last_resort_url'] ?? ($guardCampaign['guard_last_resort_url'] ?? '');
                $guardIconSrc = ASSETS_BASE_URL . '/assets/images/grizzly-guard.png';
                ?>
                <details class="campaign-optional-details"<?= ($guardMode !== 'off') ? ' open' : '' ?>>
                    <summary>
                        <img src="<?= htmlspecialchars($guardIconSrc, ENT_QUOTES, 'UTF-8') ?>" alt="">
                        Grizzly Guard (Optional)
                    </summary>
                    <div class="campaign-optional-details__body">
                        <p class="campaign-optional-details__hint">
                            Pick how this campaign should react when a link or tracking domain goes down. The dropdown explains each option. Account backup domains are under Settings → Grizzly Guard.
                        </p>
                        <?php include __DIR__ . '/partials/campaign-grizzly-guard-fields.php'; ?>
                    </div>
                </details>

                <!-- Flow Type -->
                <?php
                $deepFunnelsAddonEnabled = false;
                foreach ($honeycombCampaignFieldProviders as $honeyProvider) {
                    if ($honeyProvider->addonSlug() === 'deep-funnels') {
                        $deepFunnelsAddonEnabled = true;
                        break;
                    }
                }
                $currentFlowType = (string) ($editCampaign['flow_type'] ?? 'DTO');
                if ($currentFlowType === '') {
                    $currentFlowType = 'DTO';
                }
                $isDeepFunnelEdit = ($currentFlowType === 'DeepFunnel');
                $flowTypeOptions = [
                    'DTO' => [
                        'title' => 'Direct to Offer',
                        'blurb' => 'Send visitors straight to an offer. No landing page in between.',
                    ],
                    'LP' => [
                        'title' => 'Landing Page → Offer',
                        'blurb' => 'Show a landing page first, then send them to an offer.',
                    ],
                    'Split' => [
                        'title' => 'Split Test',
                        'blurb' => 'Split traffic between a landing-page path and going direct to offer.',
                    ],
                ];
                if ($deepFunnelsAddonEnabled || $isDeepFunnelEdit) {
                    $flowTypeOptions['DeepFunnel'] = [
                        'title' => 'Deep Funnel',
                        'blurb' => 'Multi-level landing pages (Honeycomb). Build levels below the offer list.',
                    ];
                }
                $splitLPPercent = 50;
                if ($action === 'edit' && $editCampaign && ($editCampaign['flow_type'] ?? '') === 'Split'
                    && isset($editRotation['split_traffic']['lp_percent'])) {
                    $splitLPPercent = (int) $editRotation['split_traffic']['lp_percent'];
                }
                ?>
                <fieldset class="flow-type-picker" id="flow_type_picker">
                    <legend class="flow-type-picker__legend">
                        Flow Type <span class="campaign-form-required">*</span>
                    </legend>
                    <p class="flow-type-picker__intro">How should this campaign send traffic?</p>
                    <div class="flow-type-picker__grid">
                        <?php foreach ($flowTypeOptions as $flowValue => $flowMeta): ?>
                            <?php $flowChecked = ($currentFlowType === $flowValue); ?>
                            <label class="flow-type-option<?= $flowChecked ? ' is-selected' : '' ?>">
                                <span class="flow-type-option__head">
                                    <input type="radio"
                                           name="flow_type"
                                           value="<?= htmlspecialchars($flowValue, ENT_QUOTES, 'UTF-8') ?>"
                                           <?= $flowChecked ? 'checked' : '' ?>
                                           required
                                           onchange="syncFlowTypeOptionCards(); updateFlowFields();">
                                    <span class="flow-type-option__title"><?= htmlspecialchars($flowMeta['title'], ENT_QUOTES, 'UTF-8') ?></span>
                                </span>
                                <span class="flow-type-option__blurb"><?= htmlspecialchars($flowMeta['blurb'], ENT_QUOTES, 'UTF-8') ?></span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <?php if ($deepFunnelsAddonEnabled): ?>
                    <p class="campaign-form-hint" style="margin: 12px 0 0;">Deep Funnel uses the landing-page area below the offer list. Pick levels there, then copy button code from the dropdowns.</p>
                    <?php endif; ?>
                    <input type="hidden" name="deep_funnel_json" id="deep_funnel_json" value="<?= htmlspecialchars(
                        ($isDeepFunnelEdit && !empty($editRotation['deep_funnel']))
                            ? (string) json_encode($editRotation['deep_funnel'], JSON_UNESCAPED_UNICODE)
                            : '',
                        ENT_QUOTES,
                        'UTF-8'
                    ) ?>">

                    <div id="split_fields" class="flow-split-panel" style="display: <?= $currentFlowType === 'Split' ? 'block' : 'none' ?>;">
                        <div class="flow-split-panel__title">Split traffic</div>
                        <div class="flow-split-panel__row">
                            <label class="flow-split-panel__label" for="split_traffic_to_lp_input">To landing-page path</label>
                            <span class="flow-split-panel__control">
                                <input type="number" name="split_traffic_to_lp" id="split_traffic_to_lp_input"
                                       class="campaign-form-input flow-split-panel__input"
                                       min="0" max="100" value="<?= (int) $splitLPPercent ?>"
                                       oninput="updateSplitPercentage()" aria-describedby="split_remaining_percent">
                                <span class="flow-split-panel__pct" aria-hidden="true">%</span>
                            </span>
                            <span id="split_remaining_percent" class="flow-split-panel__rest">
                                <?= 100 - (int) $splitLPPercent ?>% goes direct to offer
                            </span>
                        </div>
                        <p class="flow-split-panel__hint">
                            LP path uses the landing pages + offers below. Direct path skips the landing page and uses offers only.
                        </p>
                    </div>
                </fieldset>


                <!-- Unified Offer Rotation Section (Always Visible) -->
                <fieldset style="margin-bottom: 32px; background: linear-gradient(135deg, #f1f8e9 0%, #dcedc8 100%); padding: 20px; border-radius: 8px; border: 2px solid var(--accent);">
                    <legend style="font-weight: 600; color: var(--accent); display: flex; align-items: center; gap: 8px; padding: 0 8px;">
                        <img src="<?= ASSETS_BASE_URL ?>/assets/images/offers.png" alt="Offers" style="width: 20px; height: 20px;">
                        Offer Rotation (Weights must sum to 100%)
                        <button type="button" onclick="equalizeOfferWeights()" class="btn btn-outline" 
                                style="margin-left: auto; padding: 6px 16px; font-size: 13px; background: white; border-color: var(--accent); color: var(--accent); font-weight: 600;"
                                title="Distribute weights evenly">
                            = Equal Weights
                    </button>
                    </legend>
                    <p style="font-size: 12px; color: var(--accent-hover); margin: 0 0 12px; line-height: 1.45;">
                        Weight changes apply immediately on origin tracking links.
                        <?php if (!empty($editCampaignSafe['edge_enabled'] ?? $editEdgeEnabled ?? false)): ?>
                        With Edge redirect enabled, Cloudflare may take about a minute to use new weights after sync (see Edge status above).
                        <?php endif; ?>
                    </p>
                    <div id="offer_rotation_items">
                        <?php
                        // Determine which offers to pre-populate based on campaign type
                        $editOffers = [];
                        if ($action === 'edit' && $editCampaign && !empty($editRotation)) {
                            // Debug: Log rotation for troubleshooting
                            error_log('Loading offers for edit - Flow type: ' . ($editCampaign['flow_type'] ?? 'unknown') . ', Rotation: ' . print_r($editRotation, true));
                            
                            if ($editCampaign['flow_type'] === 'DTO') {
                                // For DTO, offers are in rotation array directly (array of offer objects)
                                $editOffers = is_array($editRotation) && isset($editRotation[0]) && isset($editRotation[0]['id']) ? $editRotation : [];
                            } elseif ($editCampaign['flow_type'] === 'LP') {
                                // For LP, offers are in rotation['offers']
                                if (isset($editRotation['offers']) && is_array($editRotation['offers'])) {
                                    $editOffers = $editRotation['offers'];
                                }
                            } elseif ($editCampaign['flow_type'] === 'Split') {
                                // For Split: Check for offers in lp_path first (most common), then direct_path, then top-level
                                $lpPathOffers = $editRotation['lp_path']['offers'] ?? [];
                                $directPathOffers = $editRotation['direct_path']['offers'] ?? [];
                                $topLevelOffers = $editRotation['offers'] ?? [];
                                
                                // Use LP path offers if available (they're the same as direct path in unified system)
                                if (!empty($lpPathOffers)) {
                                    $editOffers = $lpPathOffers;
                                } elseif (!empty($directPathOffers)) {
                                    $editOffers = $directPathOffers;
                                } elseif (!empty($topLevelOffers)) {
                                    $editOffers = $topLevelOffers;
                                }
                            } elseif ($editCampaign['flow_type'] === 'DeepFunnel') {
                                $editOffers = $editRotation['deep_funnel']['offers'] ?? [];
                            }
                            
                            // If still empty, ensure at least one row
                            if (empty($editOffers)) {
                                $editOffers = [['id' => '', 'weight' => 100]];
                            }
                        } else {
                            // New campaign - default to one empty row
                            $editOffers = [['id' => '', 'weight' => 100]];
                        }
                        
                        foreach ($editOffers as $idx => $editOffer): 
                            // Extract offer ID (handles both ['id'] and ['type' => 'offer', 'id'] formats)
                            $offerId = isset($editOffer['id']) ? (int)$editOffer['id'] : 0;
                            $offerWeight = isset($editOffer['weight']) ? (int)$editOffer['weight'] : 100;
                            $offerEnabled = !isset($editOffer['enabled']) || $editOffer['enabled'] !== false; // Default to enabled
                            
                            // Debug: Log what we're trying to match
                            if ($idx === 0 && $action === 'edit') {
                                error_log('Editing offer #' . $idx . ' - ID: ' . $offerId . ', Weight: ' . $offerWeight . ', Enabled: ' . ($offerEnabled ? 'yes' : 'no') . ', Full data: ' . print_r($editOffer, true));
                            }
                        ?>
                        <div class="offer-rotation-row">
                            <!-- Hidden input is the source of truth (only this gets submitted) -->
                            <input type="hidden" name="offer_enabled[<?= $idx ?>]" id="offer_enabled_hidden_<?= $idx ?>" value="<?= $offerEnabled ? '1' : '0' ?>">
                            <label style="display: flex; align-items: center; cursor: pointer; white-space: nowrap;">
                                <input type="checkbox" id="offer_checkbox_<?= $idx ?>" <?= $offerEnabled ? 'checked' : '' ?> 
                                       style="width: 18px; height: 18px; margin-right: 6px; cursor: pointer;" 
                                       aria-label="Enable/disable offer">
                                <span style="font-size: 12px; color: #666;">Enable</span>
                            </label>
                            <!-- Do not use HTML disabled here: disabled controls are omitted from POST and
                                 reindex offer_id[]/offer_weight[] against offer_enabled[n], breaking weight validation. -->
                            <select name="offer_id[]" id="offer_select_<?= $idx ?>"
                                    style="width: 100%; box-sizing: border-box; padding: 8px; border: 2px solid #ddd; border-radius: 4px; <?= !$offerEnabled ? 'background: #f5f5f5; color: #999; cursor: not-allowed; pointer-events: none;' : '' ?>"
                                    <?= !$offerEnabled ? 'tabindex="-1" aria-disabled="true"' : '' ?>
                                    aria-label="Select offer">
                                <option value="">Select offer...</option>
                                <?php foreach ($offers as $off): ?>
                                    <option value="<?= $off['id'] ?>" <?= ($offerId > 0 && $offerId == $off['id']) ? 'selected' : '' ?>>
                                        <?= htmlspecialchars($off['name']) ?> (<?= Formatter::formatCurrency($off['payout_value'], $userCurrency) ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <input type="number" name="offer_weight[]" id="offer_weight_<?= $idx ?>" placeholder="Weight %" min="0" max="100"
                                   value="<?= htmlspecialchars($offerWeight) ?>"
                                   <?= !$offerEnabled ? 'readonly' : '' ?>
                                   style="width: 100%; box-sizing: border-box; padding: 8px; border: 2px solid #ddd; border-radius: 4px; <?= !$offerEnabled ? 'background: #f5f5f5; color: #999; cursor: not-allowed;' : '' ?>"
                                   aria-label="Offer weight percentage">
                            <button type="button" class="btn btn-outline" onclick="addOfferRotationItem()" aria-label="Add another offer">
                                +
                            </button>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <div style="font-size: 12px; color: #666; margin-top: 8px;">
                        💡 All flow types use the same offer rotation. Add multiple offers to rotate (weights must sum to 100%).
                    </div>
                    <div style="margin-top: 16px;">
                        <label for="fallback_offer_id" style="font-weight: 600; color: var(--accent);">Fallback Offer (optional)</label>
                        <select name="fallback_offer_id" id="fallback_offer_id" style="padding: 8px; border: 2px solid #ddd; border-radius: 4px; min-width: 280px; margin-top: 8px; display: block;">
                            <option value="">None</option>
                            <?php foreach ($offers as $off): ?>
                                <option value="<?= $off['id'] ?>" <?= ((int)($editCampaign['fallback_offer_id'] ?? 0) === (int)$off['id']) ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($off['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <div style="font-size: 12px; color: #666; margin-top: 6px;">Used when no enabled offer in rotation is available. Grizzly Guard uses this as the backup offer.</div>
                    </div>
                    <?php
                    $botRouteMode = $editCampaign['bot_route_mode'] ?? ($_POST['bot_route_mode'] ?? 'allow');
                    $botRouteUrl = $editCampaign['bot_route_url'] ?? ($_POST['bot_route_url'] ?? '');
                    include __DIR__ . '/partials/campaign-bot-route-fields.php';
                    ?>
                </fieldset>

                <!-- Deep Funnel sits where landing-page rotation sits, under offers -->
                <div id="deep_funnel_fields" style="margin-bottom: 32px; display: <?= $isDeepFunnelEdit ? 'block' : 'none' ?>;">
                    <?php
                    foreach ($honeycombCampaignFieldProviders as $honeyProvider) {
                        if ($honeyProvider->addonSlug() !== 'deep-funnels') {
                            continue;
                        }
                        echo $honeyProvider->renderHtml([
                            'binding' => null,
                            'post' => [],
                            'prefer_export_on_create' => false,
                            'embedded' => true,
                            'show_link_helper' => true,
                        ]);
                    }
                    ?>
                </div>

                <!-- LP: Landing Page Rotation Only (Blue Box) -->
                <!-- Also shown for Split flow type (uses same LPs) -->
                <div id="lp_fields" style="margin-bottom: 32px; display: <?= in_array($editCampaign['flow_type'] ?? '', ['LP', 'Split']) ? 'block' : 'none' ?>;">
                    <fieldset style="background: linear-gradient(135deg, #e3f2fd 0%, #bbdefb 100%); padding: 20px; border-radius: 8px; border: 2px solid #2196F3;">
                        <legend id="lp_rotation_legend" style="font-weight: 600; color: #0d47a1; display: flex; align-items: center; gap: 8px; padding: 0 8px;">
                            <img src="<?= ASSETS_BASE_URL ?>/assets/images/landingpages.png" alt="Landing Pages" style="width: 20px; height: 20px;">
                            <span id="lp_rotation_legend_text">Landing Page Rotation (Weights must sum to 100%)</span>
                            <button type="button" id="lp_equalize_weights_btn" onclick="equalizeLPWeights()" class="btn btn-outline" 
                                    style="margin-left: auto; padding: 6px 16px; font-size: 13px; background: white; border-color: #2196F3; color: #2196F3; font-weight: 600;"
                                    title="Distribute weights evenly">
                                = Equal Weights
                            </button>
                        </legend>
                        <p id="lp_rotation_help" style="font-size: 12px; color: #1565c0; margin: 0 0 12px; line-height: 1.45;">
                            Weight changes apply immediately on origin tracking links.
                            <?php if (!empty($editCampaignSafe['edge_enabled'] ?? $editEdgeEnabled ?? false)): ?>
                            With Edge redirect enabled, edge updates usually land within about a minute after sync.
                            <?php endif; ?>
                        </p>
                        <p id="lp_rotation_whop_help" style="display:none;font-size:12px;color:#4a3563;margin:0 0 12px;line-height:1.45;padding:10px 12px;background:#f3eef8;border:1px solid #c5b3d6;border-radius:6px;">
                            Whop Ads allows <strong>one landing page</strong> — that LP URL is what you paste into Whop as the ad destination (Pixel must run there).
                        </p>
                        <div id="lp_items">
                            <?php 
                            // Load landing pages based on flow type
                            $editLPs = [];
                            if (!empty($editCampaign) && isset($editCampaign['flow_type'])) {
                                if ($editCampaign['flow_type'] === 'LP' && !empty($editRotation) && isset($editRotation['landing_pages'])) {
                                    // LP flow: LPs are in rotation['landing_pages']
                                    $editLPs = is_array($editRotation['landing_pages']) ? $editRotation['landing_pages'] : [];
                                } elseif ($editCampaign['flow_type'] === 'Split' && !empty($editRotation) && isset($editRotation['lp_path']['landing_pages'])) {
                                    // Split flow: LPs are in rotation['lp_path']['landing_pages']
                                    $editLPs = is_array($editRotation['lp_path']['landing_pages']) ? $editRotation['lp_path']['landing_pages'] : [];
                                }
                            }
                            if (empty($editLPs)) {
                                $editLPs = [['id' => '', 'weight' => 100]];
                            }
                            foreach ($editLPs as $idx => $editLP): 
                            ?>
                            <?php 
                            // Check enabled state - default to true if not set (backward compatibility)
                            $lpEnabled = !isset($editLP['enabled']) || $editLP['enabled'] === true || $editLP['enabled'] === 1 || $editLP['enabled'] === '1';
                            ?>
                            <div class="lp-rotation-row">
                                <!-- Hidden input is the source of truth (only this gets submitted) -->
                                <input type="hidden" name="lp_enabled[<?= $idx ?>]" id="lp_enabled_hidden_<?= $idx ?>" value="<?= $lpEnabled ? '1' : '0' ?>">
                                <label style="display: flex; align-items: center; cursor: pointer; white-space: nowrap;">
                                    <input type="checkbox" id="lp_checkbox_<?= $idx ?>" <?= $lpEnabled ? 'checked' : '' ?> 
                                           style="width: 18px; height: 18px; margin-right: 6px; cursor: pointer;" 
                                           aria-label="Enable/disable landing page">
                                    <span style="font-size: 12px; color: #666;">Enable</span>
                                </label>
                                <select name="lp_id[]" id="lp_select_<?= $idx ?>"
                                        style="width: 100%; box-sizing: border-box; padding: 8px; border: 2px solid #ddd; border-radius: 4px; <?= !$lpEnabled ? 'background: #f5f5f5; color: #999; cursor: not-allowed; pointer-events: none;' : '' ?>"
                                        <?= !$lpEnabled ? 'tabindex="-1" aria-disabled="true"' : '' ?>
                                        aria-label="Select landing page"
                                        onchange="if (typeof updateWhopAdDestination === 'function') updateWhopAdDestination();">
                                    <option value="">Select landing page...</option>
                                    <?php 
                                    // Extract LP ID from the stored structure
                                    $currentLpId = isset($editLP['id']) ? (int)$editLP['id'] : 0;
                                    foreach ($landingPages as $lp): ?>
                                        <option value="<?= $lp['id'] ?>"
                                                data-lp-url="<?= htmlspecialchars((string) ($lp['url'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                                <?= ($currentLpId > 0 && $currentLpId == $lp['id']) ? 'selected' : '' ?>>
                                            <?= htmlspecialchars($lp['name']) ?> (ID: <?= $lp['id'] ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <input type="number" name="lp_weight[]" id="lp_weight_<?= $idx ?>" min="0" max="100" 
                                       value="<?= htmlspecialchars(isset($editLP['weight']) ? (int)$editLP['weight'] : 100) ?>"
                                       <?= !$lpEnabled ? 'readonly' : '' ?>
                                       style="width: 100%; box-sizing: border-box; padding: 8px; border: 2px solid #ddd; border-radius: 4px; <?= !$lpEnabled ? 'background: #f5f5f5; color: #999; cursor: not-allowed;' : '' ?>"
                                       aria-label="Landing page weight percentage"
                                       onchange="if (typeof updateWhopAdDestination === 'function') updateWhopAdDestination();">
                                <button type="button" class="btn btn-outline lp-add-btn" onclick="addLPItem()" aria-label="Add another landing page">+</button>
                            </div>
                    <?php endforeach; ?>
                        </div>
                        <div id="lp_rotation_tip" style="font-size: 12px; color: #666; margin-top: 8px;">
                            💡 Make sure your LPs include the click tracker script
                        </div>
                    </fieldset>
                </div>

                <!-- Multi-Slug Management Section -->
                <details class="campaign-optional-details">
                    <summary>
                        <span aria-hidden="true">🔗</span>
                        Campaign Slugs (Optional)
                    </summary>
                    <div class="campaign-optional-details__body">
                        <p class="campaign-optional-details__hint">
                            Create multiple tracking slugs for this campaign to scale across multiple ad accounts and traffic sources. Each slug routes to the same campaign but provides unique tracking links for different ad accounts or traffic sources. Slugs must be unique across all campaigns and can only contain letters, numbers, hyphens, and underscores.
                        </p>
                        
                        <div id="slug-items-container">
                            <?php if (empty($existingSlugs)): ?>
                                <!-- Default empty row -->
                                <div class="slug-row" style="display: grid; grid-template-columns: 2fr 3fr auto; gap: 12px; margin-bottom: 12px; align-items: center;">
                                    <div>
                                        <label style="display: block; font-weight: 600; margin-bottom: 4px; font-size: 13px;">Slug <span style="color: #d32f2f;">*</span></label>
                                        <input type="text" name="slug[]" class="slug-input" placeholder="e.g., fb-ad-1" 
                                               pattern="[a-zA-Z0-9_-]+" 
                                               style="width: 100%; padding: 8px; border: 2px solid #ddd; border-radius: 4px; font-family: monospace; font-size: 13px;"
                                               oninput="validateSlugInput(this)">
                                        <div class="slug-error" style="font-size: 11px; color: #d32f2f; margin-top: 4px; display: none;"></div>
                                    </div>
                                    <div>
                                        <label style="display: block; font-weight: 600; margin-bottom: 4px; font-size: 13px;">Label <span style="color: #d32f2f;">*</span></label>
                                        <input type="text" name="slug_label[]" class="slug-label-input" placeholder="e.g., Facebook Ad Account 1" 
                                               style="width: 100%; padding: 8px; border: 2px solid #ddd; border-radius: 4px; font-size: 13px;">
                                    </div>
                                    <div style="display: flex; gap: 8px; align-items: flex-end;">
                                        <button type="button" class="btn btn-outline" onclick="addSlugRow()" style="padding: 8px 16px; font-size: 13px;">+ Add</button>
                                    </div>
                                </div>
                            <?php else: ?>
                                <!-- Existing slugs -->
                                <?php foreach ($existingSlugs as $idx => $slug): ?>
                                <div class="slug-row" style="display: grid; grid-template-columns: 2fr 3fr auto; gap: 12px; margin-bottom: 12px; align-items: center;">
                                    <input type="hidden" name="slug_id[]" value="<?= (int)$slug['id'] ?>">
                                    <div>
                                        <label style="display: block; font-weight: 600; margin-bottom: 4px; font-size: 13px;">Slug <span style="color: #d32f2f;">*</span></label>
                                        <input type="text" name="slug[]" class="slug-input" value="<?= htmlspecialchars($slug['slug']) ?>" 
                                               pattern="[a-zA-Z0-9_-]+" 
                                               style="width: 100%; padding: 8px; border: 2px solid #ddd; border-radius: 4px; font-family: monospace; font-size: 13px;"
                                               oninput="validateSlugInput(this)">
                                        <div class="slug-error" style="font-size: 11px; color: #d32f2f; margin-top: 4px; display: none;"></div>
                                    </div>
                                    <div>
                                        <label style="display: block; font-weight: 600; margin-bottom: 4px; font-size: 13px;">Label <span style="color: #d32f2f;">*</span></label>
                                        <input type="text" name="slug_label[]" class="slug-label-input" value="<?= htmlspecialchars($slug['slug_label']) ?>" 
                                               placeholder="e.g., Facebook Ad Account 1" 
                                               style="width: 100%; padding: 8px; border: 2px solid #ddd; border-radius: 4px; font-size: 13px;">
                                    </div>
                                    <div style="display: flex; gap: 8px; align-items: flex-end;">
                                        <button type="button" class="btn btn-outline" onclick="addSlugRow()" style="padding: 8px 16px; font-size: 13px;">+ Add</button>
                                        <button type="button" class="btn btn-outline" onclick="removeSlugRow(this)" style="padding: 8px 16px; font-size: 13px; background: #ffebee; border-color: #d32f2f; color: #d32f2f;">Remove</button>
                                    </div>
                                </div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </details>

                <div style="display: flex; gap: 12px;">
                    <button type="submit" class="btn btn-primary" name="save_campaign" value="1" onclick="console.log('Submit button clicked'); return true;">
                        <?= $action === 'edit' ? '💾 Update' : '✨ Create' ?> Campaign
                    </button>
                    <a href="?page=campaigns" class="btn btn-secondary">Cancel</a>
                </div>
            </form>
            <script>
                // Slug management functions
                function addSlugRow() {
                    const container = document.getElementById('slug-items-container');
                    if (!container) return;
                    
                    const existingRows = container.querySelectorAll('.slug-row');
                    const firstRow = existingRows[0];
                    if (!firstRow) return;
                    
                    const newRow = firstRow.cloneNode(true);
                    
                    // Reset form fields
                    const slugInput = newRow.querySelector('input[name="slug[]"]');
                    const labelInput = newRow.querySelector('input[name="slug_label[]"]');
                    const errorDiv = newRow.querySelector('.slug-error');
                    const hiddenIdInput = newRow.querySelector('input[name="slug_id[]"]');
                    
                    if (slugInput) {
                        slugInput.value = '';
                        slugInput.style.borderColor = '#ddd';
                    }
                    if (labelInput) labelInput.value = '';
                    if (errorDiv) {
                        errorDiv.textContent = '';
                        errorDiv.style.display = 'none';
                    }
                    if (hiddenIdInput) hiddenIdInput.remove();
                    
                    // Update button - ensure Remove button exists
                    const buttonContainer = newRow.querySelector('div[style*="display: flex"]');
                    if (buttonContainer) {
                        const removeBtn = buttonContainer.querySelector('button[onclick*="removeSlugRow"]');
                        if (!removeBtn) {
                            const addBtn = buttonContainer.querySelector('button[onclick*="addSlugRow"]');
                            if (addBtn) {
                                const removeButton = document.createElement('button');
                                removeButton.type = 'button';
                                removeButton.className = 'btn btn-outline';
                                removeButton.textContent = 'Remove';
                                removeButton.onclick = function() { removeSlugRow(this); };
                                removeButton.style.cssText = 'padding: 8px 16px; font-size: 13px; background: #ffebee; border-color: #d32f2f; color: #d32f2f;';
                                addBtn.parentNode.insertBefore(removeButton, addBtn.nextSibling);
                            }
                        }
                    }
                    
                    container.appendChild(newRow);
                }
                
                function removeSlugRow(button) {
                    const row = button.closest('.slug-row');
                    if (row) {
                        row.remove();
                    }
                }
                
                function validateSlugInput(input) {
                    const slug = input.value.trim();
                    const errorDiv = input.parentElement.querySelector('.slug-error');
                    
                    if (!errorDiv) return;
                    
                    // Reset border
                    input.style.borderColor = '#ddd';
                    errorDiv.style.display = 'none';
                    errorDiv.textContent = '';
                    
                    if (slug === '') {
                        return; // Empty is OK (will be validated on submit)
                    }
                    
                    // Check format
                    if (!/^[a-zA-Z0-9_-]+$/.test(slug)) {
                        input.style.borderColor = '#d32f2f';
                        errorDiv.textContent = 'Slug can only contain letters, numbers, hyphens, and underscores.';
                        errorDiv.style.display = 'block';
                        return;
                    }
                    
                    // Check length
                    if (slug.length > 50) {
                        input.style.borderColor = '#d32f2f';
                        errorDiv.textContent = 'Slug cannot exceed 50 characters.';
                        errorDiv.style.display = 'block';
                        return;
                    }
                    
                    // Check reserved routes
                    const reserved = ['c', 'api', 'admin', 'install', 'public', 'track', 'lp'];
                    if (reserved.includes(slug.toLowerCase())) {
                        input.style.borderColor = '#d32f2f';
                        errorDiv.textContent = 'This slug is reserved and cannot be used.';
                        errorDiv.style.display = 'block';
                        return;
                    }
                    
                    // Check for duplicates within the form (client-side check)
                    const container = document.getElementById('slug-items-container');
                    if (container) {
                        const allSlugInputs = container.querySelectorAll('input[name="slug[]"]');
                        const currentRow = input.closest('.slug-row');
                        const currentSlugId = currentRow ? (currentRow.querySelector('input[name="slug_id[]"]')?.value || null) : null;
                        
                        let duplicateFound = false;
                        allSlugInputs.forEach(otherInput => {
                            if (otherInput === input) return; // Skip self
                            
                            const otherRow = otherInput.closest('.slug-row');
                            const otherSlugId = otherRow ? (otherRow.querySelector('input[name="slug_id[]"]')?.value || null) : null;
                            
                            // If it's the same slug and not the same row (or one is new), it's a duplicate
                            if (otherInput.value.trim().toLowerCase() === slug.toLowerCase()) {
                                // If both are existing slugs with same ID, it's the same slug (not duplicate)
                                if (currentSlugId && otherSlugId && currentSlugId === otherSlugId) {
                                    return; // Same slug, same row
                                }
                                duplicateFound = true;
                            }
                        });
                        
                        if (duplicateFound) {
                            input.style.borderColor = '#d32f2f';
                            errorDiv.textContent = 'This slug is already used in another row. Each slug must be unique.';
                            errorDiv.style.display = 'block';
                            return;
                        }
                    }
                }
                
                // Validate all slugs before form submission
                function validateAllSlugs() {
                    const container = document.getElementById('slug-items-container');
                    if (!container) return true;
                    
                    const allSlugInputs = container.querySelectorAll('input[name="slug[]"]');
                    const slugs = new Set();
                    let hasErrors = false;
                    
                    allSlugInputs.forEach(input => {
                        const slug = input.value.trim();
                        if (slug === '') return; // Skip empty slugs
                        
                        // Check for duplicates
                        if (slugs.has(slug.toLowerCase())) {
                            input.style.borderColor = '#d32f2f';
                            const errorDiv = input.parentElement.querySelector('.slug-error');
                            if (errorDiv) {
                                errorDiv.textContent = 'This slug is duplicated. Each slug must be unique.';
                                errorDiv.style.display = 'block';
                            }
                            hasErrors = true;
                        } else {
                            slugs.add(slug.toLowerCase());
                        }
                    });
                    
                    return !hasErrors;
                }
                
                // Validate slugs before form submission
                document.addEventListener('DOMContentLoaded', function() {
                    const form = document.getElementById('campaign-form');
                    if (form) {
                        form.addEventListener('submit', function(e) {
                            if (!validateAllSlugs()) {
                                e.preventDefault();
                                alert('Please fix duplicate slug errors before submitting.');
                                return false;
                            }
                        });
                    }
                });
            </script>
        </div>
    </div>

    <?php if ($action === 'edit' && $editCampaign): ?>
    <!-- Tracking Link Display -->
    <div class="card">
        <div class="card-header">
            <h2 class="card-title" style="display: flex; align-items: center; gap: 8px;">
                <img src="<?= ASSETS_BASE_URL ?>/assets/images/trackinglinkbear.png" alt="Tracking Link" style="width: 24px; height: 24px;">
                Your Tracking Links
            </h2>
        </div>
        <div class="card-body">
            <div id="tracking-links-banner-default" style="background: linear-gradient(135deg, var(--accent-soft) 0%, var(--accent-soft) 100%); border-left: 4px solid var(--accent); border-radius: 6px; padding: 14px 16px; margin-bottom: 16px; box-shadow: 0 2px 4px color-mix(in srgb, var(--accent) 10%, transparent);">
                <p style="margin: 0; color: var(--accent-hover); font-size: 15px; font-weight: 700; line-height: 1.5;">
                    <span style="font-size: 18px; margin-right: 8px;">🔗</span>
                    <strong>USE THESE LINKS IN YOUR TRAFFIC SOURCE</strong> (Facebook, Google, etc.)
                </p>
                <p style="margin: 8px 0 0 0; color: var(--accent-hover); font-size: 14px; font-weight: 500; line-height: 1.4;">
                    <?php if (!empty($existingSlugs)): ?>
                        Multiple slugs available for this campaign. Each slug routes to the same campaign but allows you to differentiate traffic sources.
                    <?php else: ?>
                        Default tracking link (using campaign key). Add slugs in the campaign settings above to create multiple tracking links.
                    <?php endif; ?>
                </p>
            </div>
            <div id="tracking-links-banner-whop" style="display:none;background:linear-gradient(135deg,#f3eef8 0%,#e8dff0 100%);border-left:4px solid #6b4f8a;border-radius:6px;padding:14px 16px;margin-bottom:16px;">
                <p style="margin:0;color:#4a3563;font-size:15px;font-weight:700;line-height:1.5;">
                    Whop Ads: do <u>not</u> paste this <code>/km/</code> link into Whop
                </p>
                <p style="margin:8px 0 0;color:#5d4037;font-size:13px;font-weight:500;line-height:1.45;">
                    Put your <strong>landing page URL</strong> (or the Redirectless Direct Campaign Link below) in Whop as the ad destination —
                    the Pixel must run on that first page. This <code>/km/</code> link is only for your <strong>LP CTA button</strong>
                    (classic path), after the visitor already hit the LP. Copy Pixel + CTA from the Whop panel further down.
                </p>
            </div>
            
            <?php
            // Get campaign slugs
            $campaignSlugs = $campaignSlug->getByCampaignId($editCampaign['id']);
            $campaignKey = $editCampaign['campaign_key'] ?? $editCampaign['id'];
            $baseUrl = Formatter::getCampaignBaseUrl($editCampaign);
            
            if (!empty($campaignSlugs)): ?>
                <!-- Slug Selector Dropdown -->
                <div style="margin-bottom: 24px; padding: 16px; background: #f9f9f9; border: 2px solid #ddd; border-radius: 8px;">
                    <label style="display: block; font-weight: 600; margin-bottom: 10px; color: #333; font-size: 14px;">
                        Select Campaign Slug:
                    </label>
                    <div style="position: relative;">
                        <select id="campaign-slug-selector" 
                                onchange="updateTrackingLinkOnSlugChange()"
                                style="width: 100%; padding: 12px 40px 12px 16px; border: 2px solid var(--accent); border-radius: 6px; font-size: 14px; background: #fff; cursor: pointer; appearance: none; -webkit-appearance: none; -moz-appearance: none; color: #333; font-weight: 500; box-shadow: 0 2px 4px color-mix(in srgb, var(--accent) 15%, transparent); transition: all 0.2s;" 
                                onfocus="this.style.borderColor='var(--accent)'" 
                                onblur="this.style.borderColor='var(--accent)'">
                            <option value="" data-slug="">Default (Campaign Key: <?= htmlspecialchars($campaignKey) ?>)</option>
                            <?php foreach ($campaignSlugs as $slug): ?>
                                <option value="<?= (int)$slug['id'] ?>" 
                                        data-slug="<?= htmlspecialchars($slug['slug'], ENT_QUOTES, 'UTF-8') ?>"
                                        data-slug-label="<?= htmlspecialchars($slug['slug_label'], ENT_QUOTES, 'UTF-8') ?>">
                                    <?= htmlspecialchars($slug['slug_label']) ?> (<?= htmlspecialchars($slug['slug']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <div style="position: absolute; right: 14px; top: 50%; transform: translateY(-50%); pointer-events: none; color: var(--accent); font-size: 18px; font-weight: bold;">
                            ▼
                        </div>
                    </div>
                    <p style="font-size: 12px; color: #666; margin: 8px 0 0 0;">
                        Select a slug to use in the tracking link generator below. Each slug routes to the same campaign but allows you to differentiate traffic sources.
                    </p>
                </div>
            <?php endif; ?>
            
            <!-- Traffic Source Selector for Link Generation (show/hide dynamically based on campaign traffic source) -->
            <div id="link-traffic-source-selector-container" style="background: linear-gradient(135deg, #fff3e0 0%, #ffe0b2 100%); border: 2px solid #ff9800; border-radius: 8px; padding: 20px; margin-bottom: 24px; <?= !empty($editCampaign['traffic_source_id']) ? 'display: none;' : '' ?>">
                <p style="margin: 0 0 12px 0; color: #e65100; font-weight: 600; font-size: 15px; display: flex; align-items: center; gap: 8px;">
                    <img src="<?= ASSETS_BASE_URL ?>/assets/images/autodetectbear.png" alt="Auto Detected" style="width: 20px; height: 20px; object-fit: contain; vertical-align: middle;">
                    Select Traffic Source for Link Generation
                </p>
                <p style="margin: 0 0 16px 0; color: #bf360c; font-size: 13px; line-height: 1.5;">
                    This campaign uses auto-detect mode. Select a traffic source below to generate a link with the appropriate parameters. The link will update automatically when you make a selection.
                </p>
                <div style="display: flex; gap: 12px; align-items: center;">
                    <select id="link-traffic-source-select" 
                            onchange="updateTrackingLinkWithTrafficSource()"
                            style="flex: 1; padding: 10px; border: 2px solid #ff9800; border-radius: 4px; font-size: 14px; background: #fff;">
                        <option value="">-- Select Traffic Source --</option>
                        <?php foreach ($trafficSources as $ts): ?>
                            <option value="<?= $ts['id'] ?>"
                                    data-tokens='<?= htmlspecialchars(json_encode($ts['tokens_json'] ?? [])) ?>'
                                    data-cost-param='<?= htmlspecialchars($ts['cost_param_key'] ?? '') ?>'
                                    data-ts-name="<?= htmlspecialchars($ts['name'], ENT_QUOTES, 'UTF-8') ?>">
                                <?= htmlspecialchars($ts['name']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            </div>
            
            <div style="background: #fff; border: 2px solid #e0e0e0; border-radius: 8px; padding: 20px; margin-bottom: 24px; box-shadow: 0 2px 4px rgba(0,0,0,0.05);">
                <p id="tracking-url-label" style="margin:0 0 10px 0;font-weight:600;color:#333;font-size:14px;">Campaign tracking link</p>
                <div style="display: flex; justify-content: space-between; align-items: center; gap: 16px;">
                    <code id="full-tracking-url" style="font-size: 14px; color: #333; word-break: break-all; flex: 1; white-space: pre-wrap; font-family: 'Courier New', monospace; background: #f5f5f5; padding: 12px; border-radius: 4px; border: 1px solid #ddd;">
                        <?= htmlspecialchars(BASE_URL) ?>/km/<?= htmlspecialchars($editCampaign['campaign_key'] ?? $editCampaign['id']) ?>
                    </code>
                    <button id="copy-url-btn" onclick="copyFullTrackingUrl()" class="btn btn-primary" style="white-space: nowrap; padding: 12px 24px; background: var(--accent); border: none; border-radius: 6px; color: #fff; font-weight: 600; cursor: pointer; transition: all 0.2s; box-shadow: 0 2px 4px color-mix(in srgb, var(--accent) 30%, transparent);" aria-label="Copy full tracking URL" onmouseover="this.style.background='var(--accent-hover)'; this.style.boxShadow='0 3px 6px color-mix(in srgb, var(--accent) 40%, transparent)'" onmouseout="this.style.background='var(--accent)'; this.style.boxShadow='0 2px 4px color-mix(in srgb, var(--accent) 30%, transparent)'">
                        📋 Copy
                    </button>
                </div>
                <p id="tracking-url-whop-note" style="display:none;margin:10px 0 0;font-size:12px;color:#6b4f8a;line-height:1.45;">
                    For Whop: copy this only into the LP CTA (Whop panel step 3), or skip it and use Redirectless below.
                </p>
            </div>

            <div id="whop-ad-destination-box" style="display:none;background:linear-gradient(135deg,#f3eef8 0%,#e8dff0 100%);border:2px solid #6b4f8a;border-radius:8px;padding:20px;margin-bottom:24px;">
                <p style="margin:0 0 8px 0;font-weight:700;color:#4a3563;font-size:15px;">Whop ad destination (paste this into Whop Ads)</p>
                <p style="margin:0 0 12px 0;font-size:13px;color:#5d4037;line-height:1.45;">
                    This is your campaign’s single landing page URL — not the <code>/km/</code> link. Whop/Meta append their tracking params onto this URL.
                </p>
                <div style="display:flex;justify-content:space-between;align-items:center;gap:16px;flex-wrap:wrap;">
                    <code id="whop-ad-destination-url" style="font-size:14px;color:#333;word-break:break-all;flex:1;white-space:pre-wrap;font-family:'Courier New',monospace;background:#fff;padding:12px;border-radius:4px;border:1px solid #d4c4e4;min-width:200px;">Select a landing page above</code>
                    <button type="button" id="copy-whop-ad-destination-btn" onclick="copyWhopAdDestination()" style="white-space:nowrap;padding:12px 24px;background:#6b4f8a;border:none;border-radius:6px;color:#fff;font-weight:600;cursor:pointer;">📋 Copy</button>
                </div>
            </div>
            
            <?php /* Hidden: cloaker CTA retired from campaign editor */ if (false): ?>
            <!-- Cloaking Option -->
            <div style="background: #e7f3ff; border: 2px solid #2196F3; border-radius: 6px; padding: 16px; margin-bottom: 24px;">
                <p style="margin: 0 0 12px 0; color: #004085; font-weight: 600; font-size: 14px; display: flex; align-items: center; gap: 8px;">
                    <span>🔒</span>
                    Optional: Cloak Your Campaign Link
                </p>
                <p style="margin: 0 0 12px 0; color: #004085; font-size: 13px; line-height: 1.6;">
                    Want to hide your tracking URL from visitors? Use Simple KUMA's <strong>Short Links</strong> feature to generate a cloaked redirect file. 
                    Upload it to your server and use the cloaked URL in your traffic source (Facebook, Google, etc.) instead of the tracking link above.
                </p>
                <a href="<?= APP_BASE_URL ?>/index.php?page=short-links" 
                   style="display: inline-block; padding: 8px 16px; background: #2196F3; color: white; text-decoration: none; border-radius: 4px; font-size: 13px; font-weight: 600;">
                    ✨ Create Cloaked Redirect →
                </a>
            </div>
            <?php endif; ?>

            <?php
            // Whop Ads: one-place copy pack (Pixel + Kuma handoff) when Whop traffic source is selected
            $whopBizForSnippet = $whopBizAccountId !== '' ? $whopBizAccountId : 'biz_xxxxxxxxxxxxx';
            $whopPixelSnippet = '<script>
!function(w,d,s,u,n,a,b){if(w[n])return;a=w[n]={q:[],t:+new Date,s:[],o:u,track:function(){a.q.push([+new Date].concat([].slice.call(arguments)))},setScope:function(){a.s=[].slice.call(arguments).filter(function(x){return typeof x==="string"});a.q.push([+new Date,"setScope"].concat(a.s))},scope:function(){var c=[].slice.call(arguments);return{track:function(){a.q.push([+new Date].concat([].slice.call(arguments)).concat([{__scope:c}]))}}}};b=d.createElement(s);b.async=1;b.src=u+"/s.js";d.getElementsByTagName(s)[0].parentNode.insertBefore(b,d.getElementsByTagName(s)[0])}(window,document,"script","https://t.whop.tw","whop");
whop.setScope("' . $whopBizForSnippet . '");
whop.track("page");
</script>';
            $whopHandoffSnippet = ''; // Filled client-side from the campaign tracking URL (selected domain + slug)
            $whopCombinedSnippet = '';
            ?>
            <!-- Whop Ads LP codes (Pixel + Kuma) — show when Whop traffic source selected -->
            <div id="whop-lp-codes-panel" style="display:none;background:linear-gradient(135deg,#f3eef8 0%,#e8dff0 100%);border:2px solid #6b4f8a;border-radius:8px;padding:20px;margin-top:24px;"
                 data-default-tracking-url="<?= htmlspecialchars($baseUrl . '/km/' . ($editCampaign['campaign_key'] ?? $editCampaign['id']), ENT_QUOTES) ?>">
                <h3 style="margin:0 0 8px 0;color:#4a3563;font-size:16px;font-weight:600;">Whop Ads — copy codes for your landing page</h3>
                <p style="margin:0 0 16px 0;font-size:13px;color:#5d4037;line-height:1.5;">
                    Paste these on your <strong>owned LP</strong> (the ad destination). Funnel:
                    Whop Ad → LP (pixel + codes below) → CTA into Kuma → offer → postback → Whop Events.
                    <?php if ($whopBizAccountId === ''): ?>
                    <br><span style="color:#b71c1c;">Connect your <code>biz_…</code> account under <a href="?page=honeycomb" style="color:#4a3563;">Honeycomb → Whop Ads</a> so the pixel snippet is prefilled.</span>
                    <?php endif; ?>
                </p>

                <div style="margin-bottom:16px;">
                    <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:8px;flex-wrap:wrap;">
                        <p style="margin:0;font-weight:600;color:#333;font-size:14px;">1. Whop Pixel <span style="font-weight:400;color:#666;">(paste in <code>&lt;head&gt;</code>)</span></p>
                        <button type="button" onclick="copyWhopSnippet('whop-pixel-code', this)" style="padding:6px 14px;font-size:12px;background:#6b4f8a;color:#fff;border:none;border-radius:4px;cursor:pointer;font-weight:600;">📋 Copy Pixel</button>
                    </div>
                    <pre id="whop-pixel-code" style="margin:0;padding:12px;background:#1e1e1e;color:#d4d4d4;border-radius:6px;overflow:auto;font-size:12px;line-height:1.45;white-space:pre-wrap;"><?= htmlspecialchars($whopPixelSnippet) ?></pre>
                </div>

                <div style="margin-bottom:16px;">
                    <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:8px;flex-wrap:wrap;">
                        <p style="margin:0;font-weight:600;color:#333;font-size:14px;">2. Handoff script <span style="font-weight:400;color:#666;">(paste before <code>&lt;/body&gt;</code>)</span></p>
                        <button type="button" onclick="copyWhopSnippet('whop-handoff-code', this)" style="padding:6px 14px;font-size:12px;background:#6b4f8a;color:#fff;border:none;border-radius:4px;cursor:pointer;font-weight:600;">📋 Copy Script</button>
                    </div>
                    <pre id="whop-handoff-code" style="margin:0;padding:12px;background:#1e1e1e;color:#d4d4d4;border-radius:6px;overflow:auto;font-size:12px;line-height:1.45;white-space:pre-wrap;"></pre>
                    <p style="margin:8px 0 0;font-size:12px;color:#666;line-height:1.45;">
                        Passes <code>_wuid</code> + page URL into Kuma when the CTA is clicked. Do not also use <code>chomp.js</code> / <code>kTrack()</code> on this path.
                    </p>
                </div>

                <div style="margin-bottom:16px;padding:16px;background:#fff;border:2px solid #6b4f8a;border-radius:8px;box-shadow:0 2px 6px rgba(107,79,138,0.12);">
                    <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:10px;flex-wrap:wrap;">
                        <p style="margin:0;font-weight:700;color:#4a3563;font-size:15px;">3. Your CTA button <span style="font-weight:500;color:#666;font-size:13px;">(replace your LP button with this)</span></p>
                        <button type="button" onclick="copyWhopSnippet('whop-cta-code', this)" style="padding:8px 16px;font-size:13px;background:var(--accent);color:#fff;border:none;border-radius:4px;cursor:pointer;font-weight:600;">📋 Copy CTA</button>
                    </div>
                    <pre id="whop-cta-code" style="margin:0;padding:14px;background:#f8f5fb;color:#333;border:1px solid #d4c4e4;border-radius:6px;overflow:auto;font-size:14px;line-height:1.5;white-space:pre-wrap;font-family:'Courier New',monospace;"></pre>
                    <p style="margin:10px 0 0;font-size:12px;color:#555;line-height:1.45;">
                        <code>href</code> is prefilled with this campaign’s tracking URL (selected domain + slug). Keep <code>data-kuma-cta</code> so the handoff script can attach.
                        Change the link text to match your page.
                    </p>
                </div>

                <div style="margin-bottom:12px;">
                    <div style="display:flex;justify-content:space-between;align-items:center;gap:12px;margin-bottom:8px;flex-wrap:wrap;">
                        <p style="margin:0;font-weight:600;color:#333;font-size:14px;">Copy everything (Pixel + script + CTA)</p>
                        <button type="button" onclick="copyWhopSnippet('whop-combined-code', this)" style="padding:8px 16px;font-size:13px;background:#6b4f8a;color:#fff;border:none;border-radius:4px;cursor:pointer;font-weight:600;">📋 Copy All Codes</button>
                    </div>
                    <pre id="whop-combined-code" style="display:none;"></pre>
                </div>

                <div style="padding:12px;background:#fff;border:1px solid #c5b3d6;border-radius:6px;font-size:12px;color:#555;line-height:1.5;">
                    <strong>Prefer ads → LP directly (no /km/ link)?</strong>
                    Skip the handoff and CTA above. Keep the Whop Pixel in <code>&lt;head&gt;</code>, then open
                    <em>Optional: Redirectless</em> below and paste the single JavaScript block.
                </div>
            </div>

            <?php
            $ringbaLpCodesCompact = false;
            include __DIR__ . '/partials/campaign-ringba-lp-codes.php';
            ?>

            <!-- CTA Configuration Guide (Only show for LP and Split flows, not DTO) -->
            <?php if (!empty($editCampaign['flow_type']) && $editCampaign['flow_type'] !== 'DTO'): ?>
            <div id="standard-cta-guide-panel" class="cta-guide-panel" style="background: var(--surface, #fff); color: var(--text-primary, #333); border: 2px solid var(--accent); border-radius: 8px; padding: 20px; margin-top: 24px;">
                <h3 id="standard-cta-guide-title" style="margin: 0 0 16px 0; color: var(--accent); font-size: 16px; font-weight: 600; display: flex; align-items: center; gap: 8px;">
                    <span>🔗</span>
                    <span id="standard-cta-guide-title-text">Configure Your Landing Page CTA</span>
                </h3>

                <div id="standard-cta-classic-steps">
                <div style="margin-bottom: 20px;">
                    <p style="color: #333; margin-bottom: 12px; font-weight: 600; font-size: 14px;">Step 1: Add Simple KUMA's Click Tracker to Your Landing Page</p>
                    <div style="background: #fff3cd; border-left: 4px solid #ffc107; border-radius: 4px; padding: 12px; margin-bottom: 12px;">
                        <p style="margin: 0; color: #856404; font-size: 12px; line-height: 1.5;">
                            <strong>For regular redirect tracking</strong> (when visitors click your <code>/km/</code> tracking link first). If you use <strong>Redirectless Tracking</strong> below, skip Steps 1–2 — that snippet already includes everything.
                        </p>
                    </div>
                    <div style="background: #ffffff; border: 1px solid #ddd; border-radius: 4px; padding: 12px; margin-bottom: 12px;">
                        <code id="chomp-js-code-display" style="font-size: 13px; color: var(--accent); word-break: break-all;">&lt;script src="<?= htmlspecialchars(Formatter::getCampaignBaseUrl($editCampaign)) ?>/chomp.js"&gt;&lt;/script&gt;</code>
                        <button id="copy-chomp-js-btn" onclick="copyChompJSCode()" 
                                style="margin-left: 8px; padding: 4px 12px; font-size: 12px; background: var(--accent); color: white; border: none; border-radius: 4px; cursor: pointer;">
                            📋 Copy
                        </button>
                    </div>
                    <p style="font-size: 12px; color: #666; margin: 0;">Add this script tag to your landing page HTML, typically in the <code>&lt;head&gt;</code> or before the closing <code>&lt;/body&gt;</code> tag.</p>
                </div>

                <div style="margin-bottom: 20px;">
                    <p style="color: #333; margin-bottom: 12px; font-weight: 600; font-size: 14px;">Step 2: Configure Your CTA Button</p>
                    <p style="font-size: 12px; color: #666; margin: 0 0 12px 0; line-height: 1.5;">
                        Use <strong>either</strong> path below — both stay supported. Existing LPs already on <code>kTrack()</code> or on a direct <code>/lp/click.php</code> link keep working after updates; pick one style per button, not both on the same click.
                    </p>

                    <div style="background: #ffffff; border: 1px solid #ddd; border-radius: 4px; padding: 12px; margin-bottom: 12px;">
                        <p style="margin: 0 0 8px 0; color: #333; font-weight: 600; font-size: 13px;">Option A — JavaScript <code>kTrack()</code> <span style="font-weight: 500; color: #666;">(most LPs)</span></p>
                        <code style="font-size: 13px; color: var(--accent); display: block; white-space: pre-wrap;">&lt;a href="#" onclick="kTrack(); return false;"&gt;
    Click Here
&lt;/a&gt;</code>
                        <button onclick="copyToClipboard('&lt;a href=&quot;#&quot; onclick=&quot;kTrack(); return false;&quot;&gt;\n    Click Here\n&lt;/a&gt;')" 
                                style="margin-top: 8px; padding: 4px 12px; font-size: 12px; background: var(--accent); color: white; border: none; border-radius: 4px; cursor: pointer;">
                            📋 Copy
                        </button>
                        <p style="font-size: 12px; color: #666; margin: 8px 0 0 0;">Requires <code>chomp.js</code> from Step 1. Tracks the click and redirects to your offer (weighted rotation).</p>
                    </div>

                    <div style="background: #ffffff; border: 1px solid #ddd; border-radius: 4px; padding: 12px; margin-bottom: 12px;">
                        <p style="margin: 0 0 8px 0; color: #333; font-weight: 600; font-size: 13px;">Option B — Direct LP click URL <span style="font-weight: 500; color: #666;">(no <code>onclick</code>)</span></p>
                        <p style="font-size: 12px; color: #666; margin: 0 0 8px 0; line-height: 1.5;">
                            Same endpoint <code>kTrack()</code> uses under the hood. Useful for PHP LPs, page builders, or any CTA that can set a real <code>href</code> with the visitor’s <code>click_id</code> (from the <code>/km/</code> redirect URL, cookie, or redirectless track).
                        </p>
                        <p style="margin: 0 0 6px 0; font-size: 12px; color: #666; font-weight: 600;">Base URL</p>
                        <code id="lp-click-url-base-display" style="font-size: 13px; color: var(--accent); display: block; word-break: break-all; margin-bottom: 8px;"><?= htmlspecialchars(rtrim(Formatter::getCampaignBaseUrl($editCampaign), '/')) ?>/lp/click.php?click_id=YOUR_CLICK_ID</code>
                        <button type="button" id="copy-lp-click-url-base-btn" onclick="copyLpClickUrlBase()"
                                style="padding: 4px 12px; font-size: 12px; background: var(--accent); color: white; border: none; border-radius: 4px; cursor: pointer;">
                            📋 Copy URL pattern
                        </button>
                        <p style="margin: 12px 0 6px 0; font-size: 12px; color: #666; font-weight: 600;">PHP example (after visit is tracked)</p>
                        <code id="lp-click-url-php-display" style="font-size: 12px; color: var(--accent); display: block; white-space: pre-wrap;"><?php
                            $lpClickBase = rtrim(Formatter::getCampaignBaseUrl($editCampaign), '/');
                            echo htmlspecialchars(
                                "<?php\n"
                                . "\$trackerUrl = '{$lpClickBase}/lp/click.php';\n"
                                . "\$clickId = \$_GET['click_id'] ?? \$kumaClickId ?? \$_COOKIE['kuma_click_id'] ?? '';\n"
                                . "?>\n"
                                . "<a href=\"<?php echo htmlspecialchars(\$trackerUrl); ?>?click_id=<?php echo htmlspecialchars(\$clickId); ?>\">Click Here</a>"
                            );
                        ?></code>
                        <button type="button" id="copy-lp-click-url-php-btn" onclick="copyLpClickUrlPhp()"
                                style="margin-top: 8px; padding: 4px 12px; font-size: 12px; background: var(--accent); color: white; border: none; border-radius: 4px; cursor: pointer;">
                            📋 Copy PHP example
                        </button>
                        <p style="font-size: 12px; color: #666; margin: 8px 0 0 0;">Optional offer targeting: add <code>&amp;o=2</code> (slot) or <code>&amp;offer_id=123</code> / <code>&amp;k=…</code> (opaque key) — same as <code>kTrack(2)</code> / <code>kTrackKey()</code>.</p>
                    </div>

                    <div style="background: #ffffff; border: 1px solid #ddd; border-radius: 4px; padding: 12px; margin-top: 12px;">
                        <p style="margin: 0 0 8px 0; color: #333; font-weight: 600; font-size: 13px;">Optional: link to a specific offer <span style="font-weight: 500; color: #666;">(Option A)</span></p>
                        <p style="font-size: 12px; color: #666; margin: 0 0 8px 0;">Use the offer’s position in this campaign’s offer list (1 = first enabled offer, 2 = second, …). Plain <code>kTrack()</code> still auto-rotates.</p>
                        <code style="font-size: 13px; color: var(--accent); display: block; white-space: pre-wrap;">&lt;a href="#" onclick="kTrack(2); return false;"&gt;Go to Offer 2&lt;/a&gt;
&lt;!-- or: --&gt;
&lt;a href="#" class="k-track" data-k-offer="2"&gt;Go to Offer 2&lt;/a&gt;</code>
                        <button onclick="copyToClipboard('&lt;a href=&quot;#&quot; onclick=&quot;kTrack(2); return false;&quot;&gt;Go to Offer 2&lt;/a&gt;')"
                                style="margin-top: 8px; padding: 4px 12px; font-size: 12px; background: var(--accent); color: white; border: none; border-radius: 4px; cursor: pointer;">
                            📋 Copy example
                        </button>
                    </div>
                </div>
                </div><!-- /#standard-cta-classic-steps -->

                <p id="whop-cta-redirectless-intro" style="display:none;margin:0 0 16px 0;font-size:13px;color:#555;line-height:1.5;">
                    <strong>Whop redirectless setup (3 steps):</strong>
                    1) Paste the Whop Pixel from the panel above into your LP <code>&lt;head&gt;</code>.
                    2) Copy the Direct Campaign Link into your Whop/Meta ad destination.
                    3) Paste the JavaScript block below before <code>&lt;/body&gt;</code> (includes visit tracking + CTA).
                </p>

                <?php
                // Show redirectless tracking option for LP/Split flows
                $showRedirectless = in_array($editCampaign['flow_type'] ?? '', ['LP', 'Split']);
                if ($showRedirectless):
                    $campaignIdForRedirectless = $editCampaign['id'];
                    
                    // Get landing page IDs from rotation
                    $landingPageIdsForRedirectless = [];
                    if (!empty($editRotation)) {
                        if ($editCampaign['flow_type'] === 'LP' && isset($editRotation['landing_pages'])) {
                            foreach ($editRotation['landing_pages'] as $lp) {
                                if (!empty($lp['id'])) {
                                    $landingPageIdsForRedirectless[] = $lp['id'];
                                }
                            }
                        } elseif ($editCampaign['flow_type'] === 'Split' && isset($editRotation['lp_path']['landing_pages'])) {
                            foreach ($editRotation['lp_path']['landing_pages'] as $lp) {
                                if (!empty($lp['id'])) {
                                    $landingPageIdsForRedirectless[] = $lp['id'];
                                }
                            }
                        }
                    }
                ?>
                <!-- Optional: Redirectless Tracking -->
                <details id="standard-cta-redirectless" style="margin-top: 24px;">
                    <summary id="standard-cta-redirectless-summary" style="cursor: pointer; font-weight: 600; padding: 14px 16px; background: linear-gradient(135deg, var(--accent-hover) 0%, var(--accent) 100%); border-radius: 8px; display: flex; align-items: center; gap: 8px; border: 2px solid var(--accent); color: #fff; font-size: 15px; box-shadow: 0 2px 4px color-mix(in srgb, var(--accent) 20%, transparent);">
                        <span>📡</span>
                        <span id="standard-cta-redirectless-summary-text">Optional: Redirectless Tracking (For Google Ads & Similar)</span>
                    </summary>
                    <div style="padding: 24px; border: 2px solid #e0e0e0; border-top: none; border-radius: 0 0 8px 8px; background: #fafafa;">
                        <div style="background: var(--accent-soft); border-left: 4px solid var(--accent); border-radius: 4px; padding: 16px; margin-bottom: 20px;">
                            <p style="margin: 0 0 8px 0; color: var(--accent-hover); font-size: 14px; line-height: 1.6;">
                                <strong>When to use:</strong> Some platforms like Google Ads don't allow redirect tracking links. 
                                With redirectless tracking, traffic goes <strong>directly to your landing page URL</strong>, 
                                and the tracking code below captures visitor data on the page itself.
                            </p>
                            <p style="margin: 0 0 8px 0; color: var(--accent-hover); font-size: 13px; line-height: 1.5;">
                                Use your landing page URL directly in your traffic source (no tracking link). Copy the <strong>complete JavaScript snippet below</strong> — it includes visit tracking, CTA click tracking (<code>chomp.js</code>), and the CTA button markup. You do not need Steps 1–2 above.
                            </p>
                            <p style="margin: 0; color: var(--accent-hover); font-size: 13px; line-height: 1.5;">
                                <strong>Same LP for redirect rotation:</strong> You can keep this code on pages that also receive traffic from the campaign redirect link (for LP rotation). If the visitor already has a <code>click_id</code> from the redirect, Kuma reuses it and does <strong>not</strong> create a second visit.
                            </p>
                        </div>

                        <?php if (!empty($landingPageIdsForRedirectless)): ?>
                        <!-- Landing Page Selector -->
                        <div style="margin-bottom: 24px; padding-bottom: 16px;">
                            <label style="display: block; color: #333; margin-bottom: 10px; font-weight: 600; font-size: 14px;">
                                Select Landing Page (Code will update automatically):
                            </label>
                            <div style="position: relative;">
                                <select id="redirectless-lp-selector" onchange="updateRedirectlessCode()" style="width: 100%; padding: 12px 40px 12px 16px; border: 2px solid var(--accent); border-radius: 6px; font-size: 14px; background: #fff; cursor: pointer; appearance: none; -webkit-appearance: none; -moz-appearance: none; color: #333; font-weight: 500; box-shadow: 0 2px 4px color-mix(in srgb, var(--accent) 15%, transparent); transition: all 0.2s;" onfocus="this.style.borderColor='var(--accent)'" onblur="this.style.borderColor='var(--accent)'">
                                    <option value="">-- Select a landing page --</option>
                                <?php 
                                // Get full LP data for dropdown (including URLs)
                                $redirectlessLPData = [];
                                if ($editCampaign['flow_type'] === 'LP' && isset($editRotation['landing_pages'])) {
                                    foreach ($editRotation['landing_pages'] as $lp) {
                                        if (!empty($lp['id'])) {
                                            // Find LP name and URL from landingPages array
                                            foreach ($landingPages as $fullLP) {
                                                if ($fullLP['id'] == $lp['id']) {
                                                    $redirectlessLPData[] = [
                                                        'id' => $lp['id'], 
                                                        'name' => $fullLP['name'],
                                                        'url' => $fullLP['url'] ?? ''
                                                    ];
                                                    break;
                                                }
                                            }
                                        }
                                    }
                                } elseif ($editCampaign['flow_type'] === 'Split' && isset($editRotation['lp_path']['landing_pages'])) {
                                    foreach ($editRotation['lp_path']['landing_pages'] as $lp) {
                                        if (!empty($lp['id'])) {
                                            foreach ($landingPages as $fullLP) {
                                                if ($fullLP['id'] == $lp['id']) {
                                                    $redirectlessLPData[] = [
                                                        'id' => $lp['id'], 
                                                        'name' => $fullLP['name'],
                                                        'url' => $fullLP['url'] ?? ''
                                                    ];
                                                    break;
                                                }
                                            }
                                        }
                                    }
                                }
                                foreach ($redirectlessLPData as $lpData): 
                                ?>
                                    <option value="<?= $lpData['id'] ?>" data-lp-id="<?= $lpData['id'] ?>" data-lp-name="<?= htmlspecialchars($lpData['name']) ?>" data-lp-url="<?= htmlspecialchars($lpData['url'] ?? '') ?>">
                                        <?= htmlspecialchars($lpData['name']) ?> (ID: <?= $lpData['id'] ?>)
                                    </option>
                                <?php endforeach; ?>
                            </select>
                            <div style="position: absolute; right: 14px; top: 50%; transform: translateY(-50%); pointer-events: none; color: var(--accent); font-size: 18px; font-weight: bold;">
                                ▼
                            </div>
                        </div>
                        
                        <?php if (!empty($verifiedTrackingDomains)): ?>
                        <!-- Tracking Domain Selector for Redirectless -->
                        <div style="margin-bottom: 24px; padding-top: 16px;">
                            <label style="display: block; color: #333; margin-bottom: 10px; font-weight: 600; font-size: 14px;">
                                Select Tracking Domain (Optional):
                            </label>
                            <div style="position: relative;">
                                <select id="redirectless-tracking-domain-select" 
                                        onchange="updateRedirectlessCode()"
                                        style="width: 100%; padding: 12px 40px 12px 16px; border: 2px solid var(--accent); border-radius: 6px; font-size: 14px; background: #fff; cursor: pointer; appearance: none; -webkit-appearance: none; -moz-appearance: none; color: #333; font-weight: 500; box-shadow: 0 2px 4px color-mix(in srgb, var(--accent) 15%, transparent); transition: all 0.2s;" 
                                        onfocus="this.style.borderColor='var(--accent)'" 
                                        onblur="this.style.borderColor='var(--accent)'">
                                    <option value="">Default (<?= htmlspecialchars(parse_url(BASE_URL, PHP_URL_HOST) ?: 'Current Domain') ?>)</option>
                                    <?php foreach ($verifiedTrackingDomains as $domain): ?>
                                        <?php $domainStatusLabel = ($domain['status'] ?? '') === 'verified_manual' ? 'Manual' : 'Verified'; ?>
                                        <option value="<?= htmlspecialchars($domain['domain']) ?>" data-domain-id="<?= $domain['id'] ?>">
                                            <?= htmlspecialchars($domain['domain']) ?> (<?= $domainStatusLabel ?>)
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                                <div style="position: absolute; right: 14px; top: 50%; transform: translateY(-50%); pointer-events: none; color: var(--accent); font-size: 18px; font-weight: bold;">
                                    ▼
                                </div>
                            </div>
                            <p style="font-size: 12px; color: #666; margin: 8px 0 0 0;">
                                Used for the JavaScript/pixel tracking snippets only. The Direct Campaign Link always uses your landing page URL.
                            </p>
                        </div>
                        <?php endif; ?>
                        
                        <!-- Traffic source for redirectless: always the campaign's selected source -->
                        <div id="redirectless-traffic-source-info" style="margin-bottom: 24px; padding: 12px 14px; background: var(--accent-soft); border: 1px solid var(--accent-soft); border-radius: 6px; font-size: 13px; color: var(--accent-hover); line-height: 1.45;">
                            Using this campaign’s traffic source: <strong id="redirectless-traffic-source-label">—</strong>
                            <span style="display:block;margin-top:4px;font-size:12px;color:#555;">
                                Token parameters on the Direct Campaign Link follow that source. Change it in Traffic Source above.
                            </span>
                        </div>
                        <!-- Kept in sync with #traffic_source_id for updateRedirectlessCode -->
                        <select id="redirectless-traffic-source-select" style="display:none;" aria-hidden="true" tabindex="-1">
                            <option value="">--</option>
                            <?php
                            $redirectlessTrafficSources = $trafficSource->getAll();
                            $campaignTsIdForRedirectless = (int) ($editCampaign['traffic_source_id'] ?? 0);
                            foreach ($redirectlessTrafficSources as $ts):
                                $tsTokens = $ts['tokens_json'] ?? [];
                                if (is_string($tsTokens)) {
                                    $tsTokens = json_decode($tsTokens, true) ?? [];
                                }
                                $tsId = (int) $ts['id'];
                            ?>
                                <option value="<?= $tsId ?>"
                                        data-tokens='<?= htmlspecialchars(json_encode($tsTokens)) ?>'
                                        data-cost-param='<?= htmlspecialchars($ts['cost_param_key'] ?? '') ?>'
                                        data-ts-name="<?= htmlspecialchars($ts['name'], ENT_QUOTES, 'UTF-8') ?>"
                                        <?= $campaignTsIdForRedirectless === $tsId ? 'selected' : '' ?>>
                                    <?= htmlspecialchars($ts['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        
                        <!-- Direct Campaign Link Display -->
                        <div id="redirectless-direct-link-container" style="margin-bottom: 24px; display: none;">
                            <label style="display: block; color: #333; margin-bottom: 10px; font-weight: 600; font-size: 14px;">
                                Direct Campaign Link (Use this URL in your traffic source):
                            </label>
                            <div style="background: #fff; border: 2px solid var(--accent); border-radius: 8px; padding: 16px; box-shadow: 0 2px 4px color-mix(in srgb, var(--accent) 15%, transparent);">
                                <div style="display: flex; justify-content: space-between; align-items: center; gap: 16px; flex-wrap: wrap;">
                                    <code id="redirectless-direct-link" style="font-size: 13px; color: #333; word-break: break-all; flex: 1; white-space: pre-wrap; font-family: 'Courier New', monospace; background: #f5f5f5; padding: 12px; border-radius: 4px; border: 1px solid #ddd; min-width: 200px;">
                                        Select a landing page to generate link
                                    </code>
                                    <button id="copy-redirectless-direct-link-btn" onclick="copyRedirectlessDirectLink()" style="white-space: nowrap; padding: 12px 24px; background: var(--accent); border: none; border-radius: 6px; color: #fff; font-weight: 600; cursor: pointer; transition: all 0.2s; box-shadow: 0 2px 4px color-mix(in srgb, var(--accent) 30%, transparent);" onmouseover="this.style.background='var(--accent-hover)'; this.style.boxShadow='0 3px 6px color-mix(in srgb, var(--accent) 40%, transparent)'" onmouseout="this.style.background='var(--accent)'; this.style.boxShadow='0 2px 4px color-mix(in srgb, var(--accent) 30%, transparent)'">
                                        📋 Copy
                                    </button>
                                </div>
                            </div>
                            <p style="font-size: 12px; color: #666; margin: 8px 0 0 0;">
                                This is your landing page URL with all tracking parameters. Use this directly in your traffic source (Google Ads, Facebook, etc.) instead of the tracking link.
                            </p>
                        </div>
                    </div>
<?php endif; ?>

                        <!-- JavaScript Version -->
                        <div id="redirectless-js-options" style="margin-bottom: 20px;">
                            <p id="redirectless-js-title" style="color: #333; margin-bottom: 12px; font-weight: 600; font-size: 14px;">Complete Redirectless Code (Preferred - works on any page):</p>
                            <div style="background: #fff; border: 2px solid #e0e0e0; border-radius: 8px; padding: 20px; margin-bottom: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05);">
                                <div class="redirectless-code-container" style="display: flex; justify-content: space-between; align-items: flex-start; gap: 16px;">
                                    <code id="redirectless-js-code" class="redirectless-code" style="font-size: 13px; color: #333; word-break: break-all; flex: 1; white-space: pre-wrap; font-family: 'Courier New', monospace; background: #f5f5f5; padding: 12px; border-radius: 4px; border: 1px solid #ddd;">
&lt;!-- Visit tracking --&gt;
&lt;script&gt;
var kumaConfig = { "root": "<?= htmlspecialchars(BASE_URL) ?>/", };
&lt;/script&gt;
&lt;script src="<?= htmlspecialchars(APP_BASE_URL) ?>/redirectless.js"&gt;&lt;/script&gt;
&lt;script&gt;kumaTrack(<?= $campaignIdForRedirectless ?>, LP_ID);&lt;/script&gt;
&lt;!-- CTA click tracking + offer redirect --&gt;
&lt;script src="<?= htmlspecialchars(APP_BASE_URL) ?>/chomp.js"&gt;&lt;/script&gt;

&lt;!-- Use this markup (or onclick) on your CTA button --&gt;
&lt;a href="#" onclick="kTrack(); return false;"&gt;Click Here&lt;/a&gt;</code>
                                    <button id="copy-redirectless-js-btn" class="redirectless-copy-btn btn btn-primary" onclick="copyRedirectlessJSCode()" style="white-space: nowrap; padding: 12px 24px; background: var(--accent); border: none; border-radius: 6px; color: #fff; font-weight: 600; cursor: pointer; transition: all 0.2s; box-shadow: 0 2px 4px color-mix(in srgb, var(--accent) 30%, transparent);" aria-label="Copy JavaScript redirectless tracking code" onmouseover="this.style.background='var(--accent-hover)'; this.style.boxShadow='0 3px 6px color-mix(in srgb, var(--accent) 40%, transparent)'" onmouseout="this.style.background='var(--accent)'; this.style.boxShadow='0 2px 4px color-mix(in srgb, var(--accent) 30%, transparent)'">
                                        📋 Copy
                                    </button>
                                </div>
                            </div>
                            <p id="redirectless-js-help" style="font-size: 12px; color: #666; margin: 0;">Paste the scripts before the closing <code>&lt;/body&gt;</code> tag and put <code>onclick="kTrack(); return false;"</code> on your CTA. Select a landing page above to auto-populate the LP ID. This one block is all you need for redirectless. Safe to leave on LPs that also get redirect traffic — <code>kumaTrack()</code> skips creating a new click when <code>click_id</code> is already in the URL.</p>
                        </div>

                        <!-- PHP Pixel Version (hidden for Whop — cannot pass _wuid) -->
                        <div id="redirectless-php-options" style="margin-bottom: 20px;">
                            <p style="color: #333; margin-bottom: 12px; font-weight: 600; font-size: 14px;">PHP Pixel (Only if your page is .php):</p>
                            <div style="background: #fff; border: 2px solid #e0e0e0; border-radius: 8px; padding: 20px; margin-bottom: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05);">
                                <div class="redirectless-code-container" style="display: flex; justify-content: space-between; align-items: center; gap: 16px;">
                                    <code id="redirectless-php-code" class="redirectless-code" style="font-size: 13px; color: #333; word-break: break-all; flex: 1; white-space: pre-wrap; font-family: 'Courier New', monospace; background: #f5f5f5; padding: 12px; border-radius: 4px; border: 1px solid #ddd;">
&lt;?php if (empty($_GET['click_id'])): ?&gt;
&lt;img src="<?= htmlspecialchars(APP_BASE_URL) ?>/track.php?c=<?= $campaignIdForRedirectless ?>&amp;l=LP_ID&amp;&lt;?php echo htmlspecialchars($_SERVER['QUERY_STRING']); ?&gt;" 
     width="1" height="1" style="display:none;"&gt;
&lt;?php endif; ?&gt;</code>
                                    <button id="copy-redirectless-php-btn" class="redirectless-copy-btn btn btn-primary" onclick="copyRedirectlessPHPCode()" style="white-space: nowrap; padding: 12px 24px; background: var(--accent); border: none; border-radius: 6px; color: #fff; font-weight: 600; cursor: pointer; transition: all 0.2s; box-shadow: 0 2px 4px color-mix(in srgb, var(--accent) 30%, transparent);" aria-label="Copy PHP redirectless tracking code" onmouseover="this.style.background='var(--accent-hover)'; this.style.boxShadow='0 3px 6px color-mix(in srgb, var(--accent) 40%, transparent)'" onmouseout="this.style.background='var(--accent)'; this.style.boxShadow='0 2px 4px color-mix(in srgb, var(--accent) 30%, transparent)'">
                                        📋 Copy
                                    </button>
                                </div>
                            </div>
                            <p style="font-size: 12px; color: #666; margin: 0;">For PHP pages only. Select a landing page above to auto-populate the LP ID.</p>
                        </div>

                        <?php /* Hidden: server-side PHP tracking snippet not yet tested */ if (false): ?>
                        <!-- PHP Server-Side Version (Google-Safe) -->
                        <div style="margin-bottom: 0;">
                            <p style="color: #333; margin-bottom: 12px; font-weight: 600; font-size: 14px;">PHP Server-Side (Recommended for Google Ads - No JavaScript Required):</p>
                            <div style="background: #fff; border: 2px solid #e0e0e0; border-radius: 8px; padding: 20px; margin-bottom: 8px; box-shadow: 0 2px 4px rgba(0,0,0,0.05);">
                                <div style="background: #fff3cd; border-left: 4px solid #ffc107; border-radius: 4px; padding: 12px; margin-bottom: 12px;">
                                    <p style="margin: 0; color: #856404; font-size: 12px; line-height: 1.5;">
                                        <strong>✅ Google-Safe & JavaScript-Free:</strong> This method runs server-side before any HTML output, completely avoiding JavaScript callouts that Google flags. Your landing page will have <strong>zero JavaScript</strong> - tracking happens via simple links. Paste the code at the <strong>very top</strong> of your PHP landing page, before any HTML or whitespace.
                                    </p>
                                </div>
                                <div class="redirectless-code-container" style="display: flex; justify-content: space-between; align-items: center; gap: 16px;">
                                    <code id="redirectless-server-php-code" class="redirectless-code" style="font-size: 13px; color: #333; word-break: break-all; flex: 1; white-space: pre-wrap; font-family: 'Courier New', monospace; background: #f5f5f5; padding: 12px; border-radius: 4px; border: 1px solid #ddd;">
&lt;?php
// Place this code at the VERY TOP of your PHP landing page (before any HTML)
$kumaTrackingUrl = "<?= htmlspecialchars(APP_BASE_URL) ?>/track.php";
$campaignId = <?= $campaignIdForRedirectless ?>;
$landingPageId = LP_ID; // Replace LP_ID with your actual landing page ID

// Already arrived via campaign redirect — reuse click_id, skip track.php
$kumaClickId = null;
if (!empty($_GET['click_id'])) {
    $kumaClickId = (string)$_GET['click_id'];
    setcookie('kuma_click_id', $kumaClickId, time() + 3600, '/');
} else {
    // Collect all URL parameters
    $params = $_GET;
    $params['c'] = $campaignId;
    $params['l'] = $landingPageId;
    $params['server_side'] = 1;

    // Forward visitor data
    $params['visitor_ip'] = $_SERVER['REMOTE_ADDR'] ?? '';
    $params['visitor_ua'] = $_SERVER['HTTP_USER_AGENT'] ?? '';
    $params['visitor_referrer'] = $_SERVER['HTTP_REFERER'] ?? '';

    // Make server-to-server tracking call
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $kumaTrackingUrl . '?' . http_build_query($params));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 5);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    // Parse response and store click_id in PHP variable (and cookie as backup)
    if ($httpCode === 200 && $response) {
        $data = json_decode($response, true);
        if (isset($data['success']) && $data['success'] && isset($data['click_id'])) {
            $kumaClickId = $data['click_id'];
            setcookie('kuma_click_id', $kumaClickId, time() + 3600, '/'); // Cookie as backup
        }
    }
}
?&gt;</code>
                                    <button id="copy-redirectless-server-php-btn" class="redirectless-copy-btn btn btn-primary" onclick="copyRedirectlessServerPHPCode()" style="white-space: nowrap; padding: 12px 24px; background: #ff9800; border: none; border-radius: 6px; color: #fff; font-weight: 600; cursor: pointer; transition: all 0.2s; box-shadow: 0 2px 4px rgba(255, 152, 0, 0.3);" aria-label="Copy PHP server-side redirectless tracking code" onmouseover="this.style.background='#f57c00'; this.style.boxShadow='0 3px 6px rgba(245, 124, 0, 0.4)'" onmouseout="this.style.background='#ff9800'; this.style.boxShadow='0 2px 4px rgba(255, 152, 0, 0.3)'">
                                        📋 Copy
                                    </button>
                                </div>
                            </div>
                            <p style="font-size: 12px; color: #666; margin: 0;">Paste this code at the <strong>very top</strong> of your PHP landing page (before any HTML). Select a landing page above to auto-populate the LP ID.</p>
                            
                            <!-- Simple CTA Link Instructions -->
                            <div style="background: var(--accent-soft); border-left: 4px solid var(--accent); border-radius: 4px; padding: 16px; margin-top: 16px;">
                                <p style="margin: 0 0 12px 0; color: var(--accent-hover); font-size: 13px; font-weight: 600;">✅ How to Use (No JavaScript Required):</p>
                                
                                <div style="background: #fff; border: 1px solid var(--accent); border-radius: 4px; padding: 12px; margin: 8px 0;">
                                    <code style="font-size: 12px; color: var(--accent-hover); font-family: 'Courier New', monospace; display: block; white-space: pre-wrap;">
&lt;?php
$trackerUrl = "<?= htmlspecialchars(Formatter::getCampaignBaseUrl($editCampaign)) ?>/lp/click.php";
// Get click_id from multiple sources (in order of priority):
// 1) URL parameter (if already in URL from redirect)
// 2) PHP variable set by tracking code ($kumaClickId)
// 3) Cookie (backup)
$clickId = $_GET['click_id'] ?? $kumaClickId ?? $_COOKIE['kuma_click_id'] ?? '';
?&gt;
&lt;a href="&lt;?php echo htmlspecialchars($trackerUrl); ?&gt;?click_id=&lt;?php echo htmlspecialchars($clickId); ?&gt;"&gt;Click Here&lt;/a&gt;
                                    </code>
                                </div>
                                
                                <p style="margin: 8px 0 0 0; color: var(--accent-hover); font-size: 11px; line-height: 1.5;">
                                    <strong>Important:</strong> Make sure your landing page file has a <code>.php</code> extension (not <code>.html</code>) for PHP code to execute. The <code>$kumaClickId</code> variable is available after the tracking code runs. The tracker domain will automatically use your selected tracking domain (or default if none selected).
                                </p>
                            </div>
                        </div>
                        <?php endif; ?>
                    </div>
                </details>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>
    <?php endif; ?>
    
    <script>
        // Copy to clipboard helper for code snippets
        function copyToClipboard(text, buttonElement) {
            // Decode HTML entities for actual copy
            const textarea = document.createElement('textarea');
            textarea.value = text.replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"');
            document.body.appendChild(textarea);
            textarea.select();
            document.execCommand('copy');
            document.body.removeChild(textarea);
            
            // Show feedback
            const btn = buttonElement || event.target;
            const originalText = btn.innerHTML;
            const originalBg = btn.style.background;
            btn.innerHTML = '✓ Copied!';
            btn.style.background = 'var(--accent-hover)';
            setTimeout(() => {
                btn.innerHTML = originalText;
                btn.style.background = originalBg || 'var(--accent)';
            }, 2000);
        }
    
        // Store base tracking URL - use custom domain if available
        const campaignBaseUrl = <?= json_encode(Formatter::getCampaignBaseUrl($editCampaign)) ?>;
        const baseTrackingUrl = campaignBaseUrl + '/km/<?= htmlspecialchars($editCampaign['campaign_key'] ?? $editCampaign['id']) ?>';
        const baseUrl = campaignBaseUrl;
        
        // Get selected tracking domain URL from the campaign tracking domain selector
        function getCampaignTrackingDomainUrl() {
            const trackingDomainSelect = document.getElementById('campaign-tracking-domain-select');
            if (trackingDomainSelect) {
                const selectedOption = trackingDomainSelect.options[trackingDomainSelect.selectedIndex];
                if (selectedOption && selectedOption.getAttribute('data-domain-url')) {
                    return selectedOption.getAttribute('data-domain-url');
                }
            }
            // Fallback to campaign base URL
            return campaignBaseUrl;
        }
        
        // Update chomp.js + LP click URL snippets when tracking domain changes
        function updateChompJSCode() {
            const trackingDomainUrl = getCampaignTrackingDomainUrl().replace(/\/$/, '');
            const chompCodeElement = document.getElementById('chomp-js-code-display');
            if (chompCodeElement) {
                const chompCode = `&lt;script src="${trackingDomainUrl}/chomp.js"&gt;&lt;/script&gt;`;
                chompCodeElement.textContent = chompCode;
            }
            updateLpClickUrlSnippets(trackingDomainUrl);
        }

        function updateLpClickUrlSnippets(trackingDomainUrl) {
            const base = (trackingDomainUrl || getCampaignTrackingDomainUrl()).replace(/\/$/, '');
            const baseEl = document.getElementById('lp-click-url-base-display');
            if (baseEl) {
                baseEl.textContent = base + '/lp/click.php?click_id=YOUR_CLICK_ID';
            }
            const phpEl = document.getElementById('lp-click-url-php-display');
            if (phpEl) {
                const phpOpen = '<' + '?php';
                const phpClose = '?' + '>';
                phpEl.textContent =
                    phpOpen + '\n'
                    + "$trackerUrl = '" + base + "/lp/click.php';\n"
                    + "$clickId = $_GET['click_id'] ?? $kumaClickId ?? $_COOKIE['kuma_click_id'] ?? '';\n"
                    + phpClose + '\n'
                    + '<a href="' + phpOpen + ' echo htmlspecialchars($trackerUrl); ' + phpClose
                    + '?click_id=' + phpOpen + ' echo htmlspecialchars($clickId); ' + phpClose
                    + '">Click Here</a>';
            }
        }

        function flashCopyButton(btn) {
            if (!btn) return;
            const prev = btn.textContent;
            btn.textContent = '✓ Copied';
            setTimeout(function() { btn.textContent = prev; }, 1500);
        }

        function copyPlainSnippet(text, buttonElement) {
            const done = function() { flashCopyButton(buttonElement); };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(done).catch(function() {
                    copyToClipboard(text.replace(/</g, '&lt;').replace(/>/g, '&gt;'), buttonElement);
                });
            } else {
                copyToClipboard(text.replace(/</g, '&lt;').replace(/>/g, '&gt;'), buttonElement);
            }
        }

        function copyLpClickUrlBase() {
            const base = getCampaignTrackingDomainUrl().replace(/\/$/, '');
            copyPlainSnippet(
                base + '/lp/click.php?click_id=YOUR_CLICK_ID',
                document.getElementById('copy-lp-click-url-base-btn')
            );
        }

        function copyLpClickUrlPhp() {
            const phpEl = document.getElementById('lp-click-url-php-display');
            const text = phpEl ? phpEl.textContent : '';
            if (!text) return;
            copyPlainSnippet(text, document.getElementById('copy-lp-click-url-php-btn'));
        }
        
        // NEW FUNCTION: Fix the display of chomp.js code to show actual script tags
        // This function reads the current content, decodes HTML entities, and displays properly
        // Call this after updateChompJSCode() or on page load to fix the display
        function fixChompJSDisplay() {
            const chompCodeElement = document.getElementById('chomp-js-code-display');
            if (!chompCodeElement) return;
            
            // Get the current text content (which may have HTML entities)
            const currentText = chompCodeElement.textContent.trim();
            
            // Decode HTML entities to get the actual script tag
            const actualCode = currentText
                .replace(/&lt;/g, '<')
                .replace(/&gt;/g, '>')
                .replace(/&quot;/g, '"')
                .replace(/&amp;/g, '&');
            
            // Store the actual code in a data attribute for copying
            chompCodeElement.setAttribute('data-actual-code', actualCode);
            
            // Display using textContent with actual script tags (browser will display them correctly)
            chompCodeElement.textContent = actualCode;
        }
        
        // Copy chomp.js code
        function copyChompJSCode() {
            const chompCodeElement = document.getElementById('chomp-js-code-display');
            const copyButton = document.getElementById('copy-chomp-js-btn');
            if (!chompCodeElement) return;
            
            // Get the actual code from data attribute if available, otherwise decode from textContent
            let codeToCopy = chompCodeElement.getAttribute('data-actual-code');
            if (!codeToCopy) {
                // Fallback: decode HTML entities from textContent
            const code = chompCodeElement.textContent.trim();
                codeToCopy = code.replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"').replace(/&amp;/g, '&');
            }
            
            copyToClipboard(codeToCopy, copyButton);
        }
        
        // Get current slug from selector (or use campaign key as default)
        function getCurrentSlugUrl() {
            const slugSelector = document.getElementById('campaign-slug-selector');
            if (slugSelector && slugSelector.value) {
                const selectedOption = slugSelector.options[slugSelector.selectedIndex];
                const slug = selectedOption ? selectedOption.getAttribute('data-slug') : '';
                if (slug) {
                    return baseUrl + '/km/' + slug;
                }
            }
            // Fallback to campaign key
            return baseTrackingUrl;
        }

        // Function to update tracking link when slug changes (works for both auto-detect and specific traffic sources)
        function updateTrackingLinkOnSlugChange() {
            const campaignTrafficSourceSelect = document.getElementById('traffic_source_id');
            const linkTrafficSourceSelect = document.getElementById('link-traffic-source-select');
            
            // Check if campaign has a specific traffic source selected (not auto-detect)
            if (campaignTrafficSourceSelect && campaignTrafficSourceSelect.value && campaignTrafficSourceSelect.value !== '0') {
                // Use updateTrackingLink for specific traffic source campaigns
                updateTrackingLink();
            } else if (linkTrafficSourceSelect && linkTrafficSourceSelect.value) {
                // Use updateTrackingLinkWithTrafficSource for auto-detect campaigns with selected traffic source
                updateTrackingLinkWithTrafficSource();
            } else {
                // No traffic source selected, just show base URL with slug
                const trackingUrlElement = document.getElementById('full-tracking-url');
                if (trackingUrlElement) {
                    trackingUrlElement.textContent = getCurrentSlugUrl();
                }
            }
            
            // Also update redirectless code if slug selector exists there
            const redirectlessSlugSelector = document.getElementById('redirectless-slug-selector');
            if (redirectlessSlugSelector) {
                updateRedirectlessCode();
            }
        }

        // Function to update tracking link with selected traffic source (for auto-detect campaigns)
        function trafficSourceTokensIncludeParam(tokens, costParam) {
            if (!costParam || !Array.isArray(tokens)) {
                return false;
            }
            const key = String(costParam).toLowerCase();
            return tokens.some(function(token) {
                const parameter = String((token && (token.parameter || token.key)) || '').toLowerCase();
                return parameter === key;
            });
        }

        /** Params that platforms append themselves, or that the LP pixel/handoff must supply — never put on ad URL templates. */
        function isHandoffOnlyTrackingParam(parameter) {
            const p = String(parameter || '').toLowerCase();
            return p === 'fbclid'
                || p === '_wuid'
                || p === 'wuid'
                || p === 'whop_page_url'
                || p === 'whop_landing_url'
                || p === 'whop_visitor_id';
        }

        function updateTrackingLinkWithTrafficSource() {
            const trafficSourceSelect = document.getElementById('link-traffic-source-select');
            const trackingUrlElement = document.getElementById('full-tracking-url');
            
            if (!trafficSourceSelect || !trackingUrlElement) return;
            
            const selectedOption = trafficSourceSelect.options[trafficSourceSelect.selectedIndex];
            
            // Get current slug URL (or campaign key as fallback)
            let trackingUrl = getCurrentSlugUrl();
            
            // If no traffic source selected, check if campaign has a default
            if (!selectedOption || !selectedOption.value) {
                // Check if campaign has a default traffic source from the form
                const campaignTrafficSourceSelect = document.getElementById('traffic_source_id');
                if (campaignTrafficSourceSelect && campaignTrafficSourceSelect.value && campaignTrafficSourceSelect.value !== '0') {
                    // Use campaign default by calling the existing updateTrackingLink function
                    updateTrackingLink();
                } else {
                    // No default, show base URL (with slug if selected)
                    trackingUrlElement.textContent = trackingUrl;
                }
                return;
            }
            
            const trafficSourceId = selectedOption.value;
            
            // Get tokens and cost param from data attributes
            const tokensJson = selectedOption.getAttribute('data-tokens');
            const costParam = selectedOption.getAttribute('data-cost-param') || '';
            const trafficSourceName = selectedOption.getAttribute('data-ts-name') || 'Unknown';
            const tsNameSanitized = trafficSourceName.replace(/[^a-zA-Z0-9]/g, '');
            
            let tokens = [];
            try {
                tokens = tokensJson ? JSON.parse(tokensJson) : [];
            } catch (e) {
                console.error('Failed to parse tokens JSON:', e);
            }
            
            // Build URL with all parameters (using slug URL if selected)
            const params = [];
            
            // Add Tf parameter (traffic source ID for auto-detection/override)
            // This tells Kuma to use this specific traffic source, overriding campaign default if any
            params.push('Tf=' + trafficSourceId);
            
            // Add cost parameter if specified and not already present as a TS token
            if (costParam && !trafficSourceTokensIncludeParam(tokens, costParam)) {
                params.push(costParam + '={value}');
            }
            
            // Add traffic source token parameters using the token's placeholder (Facebook template variables)
            // Skip empty placeholders (capture-only) and handoff-only / auto-appended click ids.
            if (Array.isArray(tokens)) {
                tokens.forEach(token => {
                    const parameter = token.parameter || token.key || '';
                    const placeholder = (token.placeholder !== undefined && token.placeholder !== null)
                        ? String(token.placeholder).trim()
                        : '';
                    if (!parameter || !placeholder) return;
                    if (isHandoffOnlyTrackingParam(parameter)) return;
                    params.push(parameter + '=' + placeholder);
                });
            }
            
            // Add custom campaign tokens (if on edit page)
            const customTokenRows = document.querySelectorAll('.custom-token-row');
            if (customTokenRows) {
                customTokenRows.forEach(row => {
                    const paramInput = row.querySelector('input[name="custom_token_parameter[]"]');
                    const placeholderInput = row.querySelector('input[name="custom_token_placeholder[]"]');
                    if (paramInput && placeholderInput) {
                        const param = paramInput.value.trim();
                        const placeholder = placeholderInput.value.trim();
                        if (param && placeholder) {
                            params.push(param + '=' + placeholder);
                        }
                    }
                });
            }
            
            // Append parameters to URL
            if (params.length > 0) {
                trackingUrl += '?' + params.join('&');
            }
            
            // Update displayed URL
            trackingUrlElement.textContent = trackingUrl;
            if (typeof updateWhopHandoffCode === 'function') {
                updateWhopHandoffCode();
            }
        }

        // Show/hide traffic source selector dropdown based on campaign traffic source
        function toggleTrafficSourceSelector() {
            const campaignTrafficSourceSelect = document.getElementById('traffic_source_id');
            const selectorContainer = document.getElementById('link-traffic-source-selector-container');
            const tsPostbacksSection = document.getElementById('traffic_source_postbacks_section');
            
            if (campaignTrafficSourceSelect) {
                // Auto-detect removed for this release — hide per-source link/postback UI
                if (selectorContainer) {
                    selectorContainer.style.display = 'none';
                }
                if (tsPostbacksSection) {
                    tsPostbacksSection.style.display = 'none';
                }
                
                toggleFacebookIntegration();
                toggleGoogleAdsIntegration();
            }
        }

        // Initialize tracking link on page load
        document.addEventListener('DOMContentLoaded', function() {
            // If campaign has a default traffic source, show it initially
            const campaignTrafficSourceSelect = document.getElementById('traffic_source_id');
            if (campaignTrafficSourceSelect) {
                // Watch for changes to hide/show selector dropdown
                campaignTrafficSourceSelect.addEventListener('change', toggleTrafficSourceSelector);
                
                // Set initial state
                toggleTrafficSourceSelector();
                
                if (campaignTrafficSourceSelect.value && campaignTrafficSourceSelect.value !== '0') {
                    updateTrackingLink();
                } else {
                    // Check if link-traffic-source-select has a selection
                    const linkTrafficSourceSelect = document.getElementById('link-traffic-source-select');
                    if (linkTrafficSourceSelect && linkTrafficSourceSelect.value) {
                        updateTrackingLinkWithTrafficSource();
                    }
                }
            }
        });

        function updateTrackingLink() {
            const trafficSourceSelect = document.getElementById('traffic_source_id');
            const trackingUrlElement = document.getElementById('full-tracking-url');
            
            if (!trafficSourceSelect || !trackingUrlElement) return;
            
            const selectedOption = trafficSourceSelect.options[trafficSourceSelect.selectedIndex];
            
            // Get current slug URL (or campaign key as fallback)
            let trackingUrl = getCurrentSlugUrl();
            
            // If "Kuma Auto Detected" (value="0" or empty) is selected, show base URL only
            if (!selectedOption || !selectedOption.value || selectedOption.value === '0') {
                trackingUrlElement.textContent = trackingUrl;
                return;
            }
            
            // Get tokens and cost param from data attributes
            const tokensJson = selectedOption.getAttribute('data-tokens');
            const costParam = selectedOption.getAttribute('data-cost-param') || '';
            
            let tokens = [];
            try {
                tokens = tokensJson ? JSON.parse(tokensJson) : [];
            } catch (e) {
                console.error('Failed to parse tokens JSON:', e);
            }
            
            // Build URL with all parameters (using slug URL if selected)
            const params = [];
            
            // Add cost parameter if specified and not already present as a TS token
            if (costParam && !trafficSourceTokensIncludeParam(tokens, costParam)) {
                params.push(costParam + '={value}');
            }
            
            // Add traffic source token parameters (new detailed structure)
            // Skip empty placeholders (capture-only: Whop/Meta append these themselves)
            // and handoff-only params that must come from the LP pixel, not the ad URL.
            if (Array.isArray(tokens)) {
                tokens.forEach(token => {
                    const parameter = token.parameter || token.key || '';
                    const placeholder = (token.placeholder !== undefined && token.placeholder !== null)
                        ? String(token.placeholder).trim()
                        : '';
                    if (!parameter || !placeholder) return;
                    if (isHandoffOnlyTrackingParam(parameter)) return;
                    params.push(parameter + '=' + placeholder);
                });
            }
            
            // Add custom campaign tokens (if on edit page)
            const customTokenRows = document.querySelectorAll('.custom-token-row');
            if (customTokenRows) {
                customTokenRows.forEach(row => {
                    const paramInput = row.querySelector('input[name="custom_token_parameter[]"]');
                    const placeholderInput = row.querySelector('input[name="custom_token_placeholder[]"]');
                    if (paramInput && placeholderInput) {
                        const param = paramInput.value.trim();
                        const placeholder = placeholderInput.value.trim();
                        if (param && placeholder) {
                            params.push(param + '=' + placeholder);
                        }
                    }
                });
            }
            
            // Append parameters if any
            if (params.length > 0) {
                trackingUrl += '?' + params.join('&');
            }
            
            trackingUrlElement.textContent = trackingUrl;
            if (typeof updateWhopHandoffCode === 'function') {
                updateWhopHandoffCode();
            }
        }

        function toggleFacebookIntegration() {
            const trafficSourceSelect = document.getElementById('traffic_source_id');
            const facebookField = document.getElementById('facebook_integration_field');
            
            if (!trafficSourceSelect || !facebookField) return;
            
            const selectedOption = trafficSourceSelect.options[trafficSourceSelect.selectedIndex];
            const isFacebook = selectedOption && selectedOption.getAttribute('data-is-facebook') === '1';
            
            // Whole Facebook block (CAPI, ad account, Meta campaign linking) only when FB is source
            facebookField.style.display = isFacebook ? 'block' : 'none';
            if (typeof toggleTsIntegrationEmpty === 'function') {
                toggleTsIntegrationEmpty();
            }
        }

        function toggleGoogleAdsIntegration() {
            const trafficSourceSelect = document.getElementById('traffic_source_id');
            const googleAdsField = document.getElementById('google_ads_integration_field');
            if (!trafficSourceSelect || !googleAdsField) return;

            const selectedOption = trafficSourceSelect.options[trafficSourceSelect.selectedIndex];
            const isGoogle = selectedOption && selectedOption.getAttribute('data-is-google') === '1';
            googleAdsField.style.display = isGoogle ? 'block' : 'none';
            if (typeof toggleTsIntegrationEmpty === 'function') {
                toggleTsIntegrationEmpty();
            }
        }

        function toggleTsIntegrationEmpty() {
            const empty = document.getElementById('ts_integration_empty');
            const facebookField = document.getElementById('facebook_integration_field');
            const googleAdsField = document.getElementById('google_ads_integration_field');
            if (!empty) return;
            const fbOn = facebookField && facebookField.style.display !== 'none';
            const gaOn = googleAdsField && googleAdsField.style.display !== 'none';
            empty.style.display = (fbOn || gaOn) ? 'none' : 'block';
        }

        function toggleHoneycombBindings() {
            const trafficSourceSelect = document.getElementById('traffic_source_id');
            const wrap = document.getElementById('honeycomb_binding_fields');
            const section = document.getElementById('campaign-form-section-honeycomb');
            if (!trafficSourceSelect || !wrap) return;
            const selectedOption = trafficSourceSelect.options[trafficSourceSelect.selectedIndex];
            const providerKey = selectedOption ? (selectedOption.getAttribute('data-provider-key') || '') : '';
            let any = false;
            wrap.querySelectorAll('.honeycomb-binding-panel').forEach(function (panel) {
                const always = panel.getAttribute('data-always-visible') === '1'
                    || panel.getAttribute('data-provider-key') === '*';
                const match = always || (providerKey !== '' && panel.getAttribute('data-provider-key') === providerKey);
                panel.style.display = match ? 'block' : 'none';
                if (match) any = true;
            });
            wrap.style.display = any ? 'block' : 'none';
            if (section) {
                section.style.display = any ? '' : 'none';
            }
            if (typeof toggleRingbaLpCodes === 'function') {
                toggleRingbaLpCodes();
            }
            if (typeof tiktokInitPickers === 'function' && providerKey === 'tiktok') {
                tiktokInitPickers();
            }
        }

        function toggleWhopLpCodes() {
            const panel = document.getElementById('whop-lp-codes-panel');
            const trafficSourceSelect = document.getElementById('traffic_source_id');
            if (!trafficSourceSelect) return;
            const selectedOption = trafficSourceSelect.options[trafficSourceSelect.selectedIndex];
            const providerKey = selectedOption ? (selectedOption.getAttribute('data-provider-key') || '') : '';
            const isWhop = providerKey === 'whop';

            if (panel) {
                panel.style.display = isWhop ? 'block' : 'none';
            }

            const bannerDefault = document.getElementById('tracking-links-banner-default');
            const bannerWhop = document.getElementById('tracking-links-banner-whop');
            const urlLabel = document.getElementById('tracking-url-label');
            const urlWhopNote = document.getElementById('tracking-url-whop-note');
            if (bannerDefault) {
                bannerDefault.style.display = isWhop ? 'none' : 'block';
            }
            if (bannerWhop) {
                bannerWhop.style.display = isWhop ? 'block' : 'none';
            }
            if (urlLabel) {
                urlLabel.textContent = isWhop
                    ? 'Kuma CTA link (for your LP button — not for Whop Ads)'
                    : 'Campaign tracking link';
            }
            if (urlWhopNote) {
                urlWhopNote.style.display = isWhop ? 'block' : 'none';
            }

            // When Whop is selected, the Whop panel is the CTA setup — hide classic chomp/kTrack steps
            // so users are not offered two conflicting CTA recipes.
            const classicSteps = document.getElementById('standard-cta-classic-steps');
            const titleText = document.getElementById('standard-cta-guide-title-text');
            const whopIntro = document.getElementById('whop-cta-redirectless-intro');
            const redirectlessSummary = document.getElementById('standard-cta-redirectless-summary-text');
            const ctaPanel = document.getElementById('standard-cta-guide-panel');

            if (classicSteps) {
                classicSteps.style.display = isWhop ? 'none' : 'block';
            }
            if (whopIntro) {
                whopIntro.style.display = isWhop ? 'block' : 'none';
            }
            if (titleText) {
                titleText.textContent = isWhop
                    ? 'Optional: Redirectless Tracking (Whop)'
                    : 'Configure Your Landing Page CTA';
            }
            if (redirectlessSummary) {
                redirectlessSummary.textContent = isWhop
                    ? 'Optional: Redirectless Tracking (ads go straight to your LP)'
                    : 'Optional: Redirectless Tracking (For Google Ads & Similar)';
            }
            if (ctaPanel) {
                const hasRedirectless = !!document.getElementById('standard-cta-redirectless');
                ctaPanel.style.display = (isWhop && !hasRedirectless) ? 'none' : 'block';
            }

            // Whop cannot use PHP pixel (no access to LP _wuid) — show JS only
            const phpOptions = document.getElementById('redirectless-php-options');
            if (phpOptions) {
                phpOptions.style.display = isWhop ? 'none' : 'block';
            }
            const jsTitle = document.getElementById('redirectless-js-title');
            if (jsTitle) {
                jsTitle.textContent = isWhop
                    ? 'Paste this JavaScript on your landing page (required for Whop)'
                    : 'Complete Redirectless Code (Preferred - works on any page):';
            }
            const jsHelp = document.getElementById('redirectless-js-help');
            if (jsHelp) {
                jsHelp.innerHTML = isWhop
                    ? 'Whop Pixel must already be in <code>&lt;head&gt;</code>. Paste this before <code>&lt;/body&gt;</code>. It records the visit (with <code>_wuid</code>) and wires your CTA via <code>kTrack()</code>.'
                    : 'Paste the scripts before the closing <code>&lt;/body&gt;</code> tag and put <code>onclick="kTrack(); return false;"</code> on your CTA. Select a landing page above to auto-populate the LP ID. This one block is all you need for redirectless. Safe to leave on LPs that also get redirect traffic — <code>kumaTrack()</code> skips creating a new click when <code>click_id</code> is already in the URL.';
            }

            if (isWhop) {
                updateWhopHandoffCode();
            }

            if (typeof syncWhopLpRotationLimits === 'function') {
                syncWhopLpRotationLimits(isWhop);
            }
            if (typeof updateWhopAdDestination === 'function') {
                updateWhopAdDestination();
            }
        }

        function isWhopTrafficSourceSelected() {
            const trafficSourceSelect = document.getElementById('traffic_source_id');
            if (!trafficSourceSelect) return false;
            const selectedOption = trafficSourceSelect.options[trafficSourceSelect.selectedIndex];
            const providerKey = selectedOption ? (selectedOption.getAttribute('data-provider-key') || '') : '';
            return providerKey === 'whop';
        }

        /**
         * Whop Ads: one LP only — hide extras, force 100% weight, hide add/equalize.
         * Switching away from Whop restores the normal multi-LP UI.
         */
        function syncWhopLpRotationLimits(isWhop) {
            if (typeof isWhop === 'undefined') {
                isWhop = isWhopTrafficSourceSelected();
            }

            const legendText = document.getElementById('lp_rotation_legend_text');
            const equalizeBtn = document.getElementById('lp_equalize_weights_btn');
            const helpDefault = document.getElementById('lp_rotation_help');
            const helpWhop = document.getElementById('lp_rotation_whop_help');
            const tip = document.getElementById('lp_rotation_tip');
            const destBox = document.getElementById('whop-ad-destination-box');
            const container = document.getElementById('lp_items');

            if (legendText) {
                legendText.textContent = isWhop
                    ? 'Whop Ads allows one landing page (ad destination)'
                    : 'Landing Page Rotation (Weights must sum to 100%)';
            }
            if (equalizeBtn) {
                equalizeBtn.style.display = isWhop ? 'none' : '';
            }
            if (helpDefault) {
                helpDefault.style.display = isWhop ? 'none' : '';
            }
            if (helpWhop) {
                helpWhop.style.display = isWhop ? 'block' : 'none';
            }
            if (tip) {
                tip.textContent = isWhop
                    ? '💡 Paste this LP’s URL into Whop Ads. Put Pixel + Kuma codes on that same page.'
                    : '💡 Make sure your LPs include the click tracker script';
            }
            if (destBox) {
                destBox.style.display = isWhop ? 'block' : 'none';
            }

            document.querySelectorAll('.lp-add-btn').forEach(function (btn) {
                btn.style.display = isWhop ? 'none' : '';
            });

            if (!container) return;

            const rows = Array.from(container.querySelectorAll('.lp-rotation-row'));
            if (rows.length === 0) return;

            if (!isWhop) {
                rows.forEach(function (row) {
                    row.style.display = '';
                    const weightInput = row.querySelector('input[name="lp_weight[]"]');
                    const checkbox = row.querySelector('input[type="checkbox"]');
                    const select = row.querySelector('select[name="lp_id[]"]');
                    const hiddenInput = row.querySelector('input[type="hidden"][name^="lp_enabled"]');
                    if (weightInput) {
                        weightInput.removeAttribute('data-whop-locked');
                    }
                    if (checkbox) {
                        checkbox.disabled = false;
                        checkbox.style.pointerEvents = '';
                        checkbox.style.opacity = '';
                        if (row.hasAttribute('data-pre-whop-enabled')) {
                            const wasEnabled = row.getAttribute('data-pre-whop-enabled') === '1';
                            checkbox.checked = wasEnabled;
                            if (hiddenInput) {
                                hiddenInput.value = wasEnabled ? '1' : '0';
                            }
                            row.removeAttribute('data-pre-whop-enabled');
                        }
                    }
                    // Re-apply enable lock from checkbox state
                    if (typeof setRotationControlLocked === 'function') {
                        setRotationControlLocked(select, weightInput, !!(checkbox && checkbox.checked));
                    }
                });
                return;
            }

            // Prefer first enabled row with an LP selected; else first enabled; else first row
            let keepIdx = 0;
            for (let i = 0; i < rows.length; i++) {
                const cb = rows[i].querySelector('input[type="checkbox"]');
                const sel = rows[i].querySelector('select[name="lp_id[]"]');
                if (cb && cb.checked && sel && sel.value) {
                    keepIdx = i;
                    break;
                }
            }
            if (keepIdx === 0) {
                for (let i = 0; i < rows.length; i++) {
                    const cb = rows[i].querySelector('input[type="checkbox"]');
                    if (cb && cb.checked) {
                        keepIdx = i;
                        break;
                    }
                }
            }

            rows.forEach(function (row, idx) {
                const checkbox = row.querySelector('input[type="checkbox"]');
                const hiddenInput = row.querySelector('input[type="hidden"][name^="lp_enabled"]');
                const select = row.querySelector('select[name="lp_id[]"]');
                const weightInput = row.querySelector('input[name="lp_weight[]"]');

                if (!row.hasAttribute('data-pre-whop-enabled') && checkbox) {
                    row.setAttribute('data-pre-whop-enabled', checkbox.checked ? '1' : '0');
                }

                if (idx === keepIdx) {
                    row.style.display = '';
                    if (checkbox) {
                        checkbox.checked = true;
                        checkbox.disabled = true;
                        checkbox.style.pointerEvents = 'none';
                        checkbox.style.opacity = '0.6';
                    }
                    if (hiddenInput) {
                        hiddenInput.value = '1';
                    }
                    if (weightInput) {
                        weightInput.value = '100';
                        weightInput.setAttribute('data-whop-locked', '1');
                    }
                    if (typeof setRotationControlLocked === 'function') {
                        setRotationControlLocked(select, weightInput, true);
                    }
                    // Keep weight read-only under Whop even though enabled
                    if (weightInput) {
                        weightInput.readOnly = true;
                        weightInput.style.background = '#f5f5f5';
                        weightInput.style.color = '#999';
                        weightInput.style.cursor = 'not-allowed';
                    }
                } else {
                    row.style.display = 'none';
                    if (checkbox) {
                        checkbox.checked = false;
                        checkbox.disabled = true;
                    }
                    if (hiddenInput) {
                        hiddenInput.value = '0';
                    }
                    if (weightInput) {
                        weightInput.value = '0';
                        weightInput.setAttribute('data-whop-locked', '1');
                    }
                    if (typeof setRotationControlLocked === 'function') {
                        setRotationControlLocked(select, weightInput, false);
                    }
                }
            });
        }

        function updateWhopAdDestination() {
            const destBox = document.getElementById('whop-ad-destination-box');
            const urlEl = document.getElementById('whop-ad-destination-url');
            const copyBtn = document.getElementById('copy-whop-ad-destination-btn');
            if (!urlEl) return;

            const flowType = typeof getCampaignFlowType === 'function' ? getCampaignFlowType() : '';
            const showDest = isWhopTrafficSourceSelected() && (flowType === 'LP' || flowType === 'Split');

            if (!showDest) {
                if (destBox) destBox.style.display = 'none';
                return;
            }
            if (destBox) destBox.style.display = 'block';

            const container = document.getElementById('lp_items');
            let lpUrl = '';
            if (container) {
                const rows = Array.from(container.querySelectorAll('.lp-rotation-row'));
                for (let i = 0; i < rows.length; i++) {
                    const row = rows[i];
                    if (row.style.display === 'none') continue;
                    const checkbox = row.querySelector('input[type="checkbox"]');
                    const select = row.querySelector('select[name="lp_id[]"]');
                    if (!select || !select.value) continue;
                    if (checkbox && !checkbox.checked) continue;
                    const opt = select.options[select.selectedIndex];
                    lpUrl = opt ? (opt.getAttribute('data-lp-url') || '') : '';
                    break;
                }
            }

            if (lpUrl) {
                urlEl.textContent = lpUrl;
                if (copyBtn) copyBtn.disabled = false;
            } else {
                urlEl.textContent = 'Select a landing page above';
                if (copyBtn) copyBtn.disabled = true;
            }
        }

        function copyWhopAdDestination() {
            const urlEl = document.getElementById('whop-ad-destination-url');
            const button = document.getElementById('copy-whop-ad-destination-btn');
            if (!urlEl) return;
            const url = (urlEl.textContent || '').trim();
            if (!url || url === 'Select a landing page above') return;
            const originalText = button ? button.innerHTML : '';
            const done = function () {
                if (!button) return;
                button.innerHTML = '✓ Copied!';
                setTimeout(function () { button.innerHTML = originalText; }, 2000);
            };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(url).then(done).catch(function () {
                    fallbackCopy(url, button, originalText);
                });
            } else if (typeof fallbackCopy === 'function') {
                fallbackCopy(url, button, originalText);
            } else {
                done();
            }
        }

        /** Base /km/ tracking URL for this campaign (selected domain + slug), without traffic-source macros. */
        function getWhopCampaignTrackingUrl() {
            const panel = document.getElementById('whop-lp-codes-panel');
            let url = '';
            if (typeof getCurrentSlugUrl === 'function') {
                url = getCurrentSlugUrl();
            }
            if (!url && panel) {
                url = panel.getAttribute('data-default-tracking-url') || '';
            }
            if (!url) {
                const el = document.getElementById('full-tracking-url');
                if (el) {
                    url = (el.textContent || '').trim().split('?')[0];
                }
            }
            return (url || '').trim().split('?')[0];
        }

        function updateWhopHandoffCode() {
            const handoffEl = document.getElementById('whop-handoff-code');
            const ctaEl = document.getElementById('whop-cta-code');
            const combinedEl = document.getElementById('whop-combined-code');
            const pixelEl = document.getElementById('whop-pixel-code');
            if (!handoffEl) return;

            const trackingUrl = getWhopCampaignTrackingUrl() || 'https://YOUR-TRACKER/km/YOUR-SLUG';
            const safeUrl = JSON.stringify(trackingUrl);
            const handoff = [
                '<script>',
                'function whopVisitorId() {',
                '  const m = document.cookie.match(/(?:^|;\\s*)_wuid=([^;]*)/);',
                '  if (m) return decodeURIComponent(m[1]);',
                "  try { return localStorage.getItem('_wuid') || ''; } catch (e) { return ''; }",
                '}',
                'function kumaWhopUrl(baseTrackingUrl) {',
                '  const u = new URL(baseTrackingUrl, location.href);',
                '  const id = whopVisitorId();',
                "  if (id) u.searchParams.set('_wuid', id);",
                "  u.searchParams.set('whop_page_url', location.href);",
                '  return u.toString();',
                '}',
                "document.querySelectorAll('a[data-kuma-cta]').forEach(function (el) {",
                '  el.addEventListener(\'click\', function (e) {',
                '    e.preventDefault();',
                '    window.location.href = kumaWhopUrl(el.getAttribute(\'href\') || ' + safeUrl + ');',
                '  });',
                '});',
                '</scr' + 'ipt>'
            ].join('\n');

            const cta = '<a href="' + trackingUrl.replace(/"/g, '&quot;') + '" data-kuma-cta>Click Here</a>';

            handoffEl.textContent = handoff;
            if (ctaEl) {
                ctaEl.textContent = cta;
            }
            if (combinedEl) {
                const pixel = pixelEl ? (pixelEl.textContent || '') : '';
                combinedEl.textContent = '<!-- 1) Whop Pixel — paste in <head> -->\n'
                    + pixel
                    + '\n\n<!-- 2) Handoff script — paste before </body> -->\n'
                    + handoff
                    + '\n\n<!-- 3) CTA button — replace your LP button -->\n'
                    + cta;
            }
        }

        function copyWhopSnippet(elementId, button) {
            const el = document.getElementById(elementId);
            if (!el) return;
            const text = el.textContent || '';
            const originalText = button ? button.innerHTML : '';
            const done = function () {
                if (!button) return;
                button.innerHTML = '✓ Copied!';
                setTimeout(function () { button.innerHTML = originalText; }, 2000);
            };
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(done).catch(function () {
                    fallbackCopy(text, button, originalText);
                });
            } else {
                fallbackCopy(text, button, originalText);
            }
        }

        function copyFullTrackingUrl() {
            const element = document.getElementById('full-tracking-url');
            const button = document.getElementById('copy-url-btn');
            const url = element.textContent.trim();
            const originalText = button.innerHTML;
            
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(url).then(() => {
                    button.innerHTML = '✓ COPIED!';
                    setTimeout(() => {
                        button.innerHTML = originalText;
                    }, 2000);
                }).catch(() => {
                    fallbackCopy(url, button, originalText);
                });
            } else {
                fallbackCopy(url, button, originalText);
            }
        }
        
        function fallbackCopy(text, button, originalText) {
            const input = document.createElement('textarea');
            input.value = text;
            document.body.appendChild(input);
            input.select();
            document.execCommand('copy');
            document.body.removeChild(input);
            
            button.innerHTML = '✓ COPIED!';
            setTimeout(() => {
                button.innerHTML = originalText;
            }, 2000);
        }

        function copyRedirectlessJSCode() {
            const codeElement = document.getElementById('redirectless-js-code');
            if (!codeElement) return;
            
            const code = codeElement.textContent.trim();
            if (!code) {
                alert('No code available');
                return;
            }
            
            // Decode HTML entities for actual copy
            const textarea = document.createElement('textarea');
            textarea.value = code.replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"').replace(/&amp;/g, '&');
            document.body.appendChild(textarea);
            textarea.select();
            
            const button = document.getElementById('copy-redirectless-js-btn');
            const originalText = button.innerHTML;
            
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(textarea.value).then(() => {
                    button.innerHTML = '✓ COPIED!';
                    setTimeout(() => {
                        button.innerHTML = originalText;
                    }, 2000);
                    document.body.removeChild(textarea);
                }).catch(() => {
                    document.execCommand('copy');
                    document.body.removeChild(textarea);
                    button.innerHTML = '✓ COPIED!';
                    setTimeout(() => {
                        button.innerHTML = originalText;
                    }, 2000);
                });
            } else {
                document.execCommand('copy');
                document.body.removeChild(textarea);
                button.innerHTML = '✓ COPIED!';
                setTimeout(() => {
                    button.innerHTML = originalText;
                }, 2000);
            }
        }

        function copyRedirectlessPHPCode() {
            const codeElement = document.getElementById('redirectless-php-code');
            if (!codeElement) return;
            
            const code = codeElement.textContent.trim();
            if (!code) {
                alert('No code available');
                return;
            }
            
            // Decode HTML entities for actual copy
            const textarea = document.createElement('textarea');
            textarea.value = code.replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"').replace(/&amp;/g, '&');
            document.body.appendChild(textarea);
            textarea.select();
            
            const button = document.getElementById('copy-redirectless-php-btn');
            const originalText = button.innerHTML;
            
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(textarea.value).then(() => {
                    button.innerHTML = '✓ COPIED!';
                    setTimeout(() => {
                        button.innerHTML = originalText;
                    }, 2000);
                }).catch(() => {
                    fallbackCopy(textarea.value, button, originalText);
                });
            } else {
                fallbackCopy(textarea.value, button, originalText);
            }
            
            document.body.removeChild(textarea);
        }

        function copyRedirectlessServerPHPCode() {
            const codeElement = document.getElementById('redirectless-server-php-code');
            if (!codeElement) return;
            
            const code = codeElement.textContent.trim();
            if (!code) {
                alert('No code available');
                return;
            }
            
            // Decode HTML entities for actual copy
            const textarea = document.createElement('textarea');
            textarea.value = code.replace(/&lt;/g, '<').replace(/&gt;/g, '>').replace(/&quot;/g, '"').replace(/&amp;/g, '&');
            document.body.appendChild(textarea);
            textarea.select();
            
            const button = document.getElementById('copy-redirectless-server-php-btn');
            const originalText = button.innerHTML;
            
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(textarea.value).then(() => {
                    button.innerHTML = '✓ COPIED!';
                    setTimeout(() => {
                        button.innerHTML = originalText;
                    }, 2000);
                    document.body.removeChild(textarea);
                }).catch(() => {
                    fallbackCopy(textarea.value, button, originalText);
                    document.body.removeChild(textarea);
                });
            } else {
                fallbackCopy(textarea.value, button, originalText);
                document.body.removeChild(textarea);
            }
        }

        // Initialize tracking link on page load (for edit mode)
        if (document.getElementById('traffic_source_id') && document.getElementById('full-tracking-url')) {
            updateTrackingLink();
        }
        
        // Initialize chomp.js code on page load
        if (document.getElementById('chomp-js-code-display')) {
            updateChompJSCode();
            // Fix the display to show actual script tags (not HTML entities)
            setTimeout(function() {
                fixChompJSDisplay();
            }, 100);
            
            // Also fix display when tracking domain selector changes
            const trackingDomainSelect = document.getElementById('campaign-tracking-domain-select');
            if (trackingDomainSelect) {
                trackingDomainSelect.addEventListener('change', function() {
                    // Wait a bit for updateChompJSCode() to finish, then fix display
                    setTimeout(function() {
                        fixChompJSDisplay();
                    }, 50);
                });
            }
        }

        // Redirectless tracking code updater
        function updateRedirectlessCode() {
            const selector = document.getElementById('redirectless-lp-selector');
            if (!selector) return;
            
            const selectedOption = selector.options[selector.selectedIndex];
            const lpId = selectedOption ? selectedOption.getAttribute('data-lp-id') : null;
            const lpUrl = selectedOption ? selectedOption.getAttribute('data-lp-url') : null;
            const campaignId = <?= $campaignIdForRedirectless ?? 0 ?>;
            const baseUrl = '<?= htmlspecialchars(BASE_URL) ?>';
            const appBaseUrl = '<?= htmlspecialchars(APP_BASE_URL) ?>';
            
            // Get selected tracking domain (if any) - use for all redirectless code sections
            let trackingDomainUrl = appBaseUrl;
            const trackingDomainSelect = document.getElementById('redirectless-tracking-domain-select');
            if (trackingDomainSelect && trackingDomainSelect.value) {
                trackingDomainUrl = trackingDomainSelect.value;
            }
            
            // Get selected slug (if any) - check both redirectless-specific and main slug selector
            let selectedSlug = '';
            let slugSelector = document.getElementById('redirectless-slug-selector');
            if (!slugSelector) {
                // Fallback to main campaign slug selector
                slugSelector = document.getElementById('campaign-slug-selector');
            }
            if (slugSelector && slugSelector.value) {
                const slugOption = slugSelector.options[slugSelector.selectedIndex];
                if (slugOption) {
                    selectedSlug = slugOption.getAttribute('data-slug') || '';
                }
            }
            
            // Get traffic source data for building direct link (from redirectless traffic source selector)
            const redirectlessTrafficSourceSelect = document.getElementById('redirectless-traffic-source-select');
            let tokens = [];
            let costParam = '';
            
            if (redirectlessTrafficSourceSelect) {
                const tsOption = redirectlessTrafficSourceSelect.options[redirectlessTrafficSourceSelect.selectedIndex];
                if (tsOption && tsOption.value) {
                    const tokensJson = tsOption.getAttribute('data-tokens');
                    costParam = tsOption.getAttribute('data-cost-param') || '';
                    
                    try {
                        tokens = tokensJson ? JSON.parse(tokensJson) : [];
                    } catch (e) {
                        console.error('Failed to parse tokens JSON:', e);
                    }
                }
            }
            
            // Get custom campaign tokens
            const customTokenRows = document.querySelectorAll('.custom-token-row');
            const customTokens = [];
            if (customTokenRows) {
                customTokenRows.forEach(row => {
                    const paramInput = row.querySelector('input[name="custom_token_parameter[]"]');
                    const placeholderInput = row.querySelector('input[name="custom_token_placeholder[]"]');
                    if (paramInput && placeholderInput) {
                        const param = paramInput.value.trim();
                        const placeholder = placeholderInput.value.trim();
                        if (param && placeholder) {
                            customTokens.push({ parameter: param, placeholder: placeholder });
                        }
                    }
                });
            }
            
            if (!lpId || lpId === '') {
                // Reset to placeholder
                const jsCodeElement = document.getElementById('redirectless-js-code');
                const phpCodeElement = document.getElementById('redirectless-php-code');
                const directLinkContainer = document.getElementById('redirectless-direct-link-container');
                
                if (jsCodeElement) {
                    jsCodeElement.innerHTML = `&lt;!-- Visit tracking --&gt;
&lt;script&gt;
var kumaConfig = { "root": "${trackingDomainUrl}/", };
&lt;/script&gt;
&lt;script src="${trackingDomainUrl}/redirectless.js"&gt;&lt;/script&gt;
&lt;script&gt;kumaTrack(${campaignId}, LP_ID);&lt;/script&gt;
&lt;!-- CTA click tracking + offer redirect --&gt;
&lt;script src="${trackingDomainUrl}/chomp.js"&gt;&lt;/script&gt;

&lt;!-- Use this markup (or onclick) on your CTA button --&gt;
&lt;a href="#" onclick="kTrack(); return false;"&gt;Click Here&lt;/a&gt;`;
                }
                
                if (phpCodeElement) {
                    phpCodeElement.innerHTML = `&lt;?php if (empty(\$_GET['click_id'])): ?&gt;
&lt;img src="${trackingDomainUrl}/track.php?c=${campaignId}&amp;l=LP_ID&amp;&lt;?php echo htmlspecialchars(\$_SERVER['QUERY_STRING']); ?&gt;" 
     width="1" height="1" style="display:none;"&gt;
&lt;?php endif; ?&gt;`;
                }
                
                const serverPhpCodeElement = document.getElementById('redirectless-server-php-code');
                if (serverPhpCodeElement) {
                    
                    serverPhpCodeElement.innerHTML = `&lt;?php
// Place this code at the VERY TOP of your PHP landing page (before any HTML)
$kumaTrackingUrl = "${trackingDomainUrl}/track.php";
$campaignId = ${campaignId};
$landingPageId = LP_ID; // Replace LP_ID with your actual landing page ID

// Already arrived via campaign redirect — reuse click_id, skip track.php
$kumaClickId = null;
if (!empty(\$_GET['click_id'])) {
    $kumaClickId = (string)\$_GET['click_id'];
    setcookie('kuma_click_id', $kumaClickId, time() + 3600, '/');
} else {
    // Collect all URL parameters
    $params = \$_GET;
    $params['c'] = $campaignId;
    $params['l'] = $landingPageId;
    $params['server_side'] = 1;

    // Forward visitor data
    $params['visitor_ip'] = \$_SERVER['REMOTE_ADDR'] ?? '';
    $params['visitor_ua'] = \$_SERVER['HTTP_USER_AGENT'] ?? '';
    $params['visitor_referrer'] = \$_SERVER['HTTP_REFERER'] ?? '';

    // Make server-to-server tracking call
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $kumaTrackingUrl . '?' . http_build_query($params));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 5);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    // Parse response and store click_id in PHP variable, cookie, and URL parameter
    if ($httpCode === 200 && $response) {
        $data = json_decode($response, true);
        if (isset($data['success']) && $data['success'] && isset($data['click_id'])) {
            $kumaClickId = $data['click_id'];
            setcookie('kuma_click_id', $kumaClickId, time() + 3600, '/'); // Cookie as backup
            
            // Also add click_id to \$_GET for URL parameter access (works for static HTML too)
            if (!isset(\$_GET['click_id'])) {
                \$_GET['click_id'] = $kumaClickId;
            }
        }
    }
}
?&gt;`;
                }
                
                if (directLinkContainer) {
                    directLinkContainer.style.display = 'none';
                }
                return;
            }
            
            // Build direct campaign link from the actual LP URL + tracking params.
            // Tracking domain is only for JS/pixel snippets (root/track.php), not the visitor-facing URL.
            let directLink = lpUrl || '';
            if (directLink) {
                const params = [];
                
                // Add campaign ID and landing page ID FIRST (required for redirectless tracking)
                // These are needed by track.php to create the click
                params.push('c=' + campaignId);
                params.push('l=' + lpId);
                
                // Add slug parameter if a slug is selected (for redirectless tracking)
                if (selectedSlug) {
                    // For redirectless, we need to pass the slug to track.php
                    // The slug will be used to identify which slug was used for this click
                    params.push('slug=' + encodeURIComponent(selectedSlug));
                }
                
                // Add Tf parameter (traffic source ID for auto-detection/override)
                // This tells Kuma to use this specific traffic source, overriding campaign default if any
                if (redirectlessTrafficSourceSelect && redirectlessTrafficSourceSelect.value) {
                    params.push('Tf=' + redirectlessTrafficSourceSelect.value);
                }
                
                // Add traffic source token parameters using the token's placeholder (Facebook template variables)
                // Skip empty placeholders (capture-only) and handoff-only / auto-appended click ids.
                if (Array.isArray(tokens)) {
                    tokens.forEach(token => {
                        const parameter = token.parameter || token.key || '';
                        const placeholder = (token.placeholder !== undefined && token.placeholder !== null)
                            ? String(token.placeholder).trim()
                            : '';
                        if (!parameter || !placeholder) return;
                        if (isHandoffOnlyTrackingParam(parameter)) return;
                        params.push(parameter + '=' + placeholder);
                    });
                }
                
                // Add cost parameter if specified (after traffic source tokens)
                if (costParam && !trafficSourceTokensIncludeParam(tokens, costParam)) {
                    params.push(costParam + '={value}');
                }
                
                // Add custom campaign tokens LAST
                if (Array.isArray(customTokens)) {
                    customTokens.forEach(token => {
                        const parameter = token.parameter || '';
                        const placeholder = token.placeholder || '{value}';
                        if (parameter) {
                            params.push(parameter + '=' + placeholder);
                        }
                    });
                }
                
                // Append parameters to LP URL
                if (params.length > 0) {
                    const separator = directLink.includes('?') ? '&' : '?';
                    directLink += separator + params.join('&');
                }
            }
            
            // Update direct link display
            const directLinkElement = document.getElementById('redirectless-direct-link');
            const directLinkContainer = document.getElementById('redirectless-direct-link-container');
            if (directLinkElement && directLinkContainer) {
                if (directLink && lpUrl) {
                    directLinkElement.textContent = directLink;
                    directLinkContainer.style.display = 'block';
                } else {
                    directLinkElement.textContent = 'Landing page URL not available';
                    directLinkContainer.style.display = 'none';
                }
            }
            
            // Update JavaScript code (include slug if selected)
            const jsCodeElement = document.getElementById('redirectless-js-code');
            if (jsCodeElement) {
                let slugParam = '';
                if (selectedSlug) {
                    slugParam = `, "${selectedSlug}"`;
                }
                jsCodeElement.innerHTML = `&lt;!-- Visit tracking --&gt;
&lt;script&gt;
var kumaConfig = { "root": "${trackingDomainUrl}/", };
&lt;/script&gt;
&lt;script src="${trackingDomainUrl}/redirectless.js"&gt;&lt;/script&gt;
&lt;script&gt;kumaTrack(${campaignId}, ${lpId}${slugParam});&lt;/script&gt;
&lt;!-- CTA click tracking + offer redirect --&gt;
&lt;script src="${trackingDomainUrl}/chomp.js"&gt;&lt;/script&gt;

&lt;!-- Use this markup (or onclick) on your CTA button --&gt;
&lt;a href="#" onclick="kTrack(); return false;"&gt;Click Here&lt;/a&gt;`;
            }
            
            // Update PHP pixel code
            const phpCodeElement = document.getElementById('redirectless-php-code');
            if (phpCodeElement) {
                phpCodeElement.innerHTML = `&lt;?php if (empty(\$_GET['click_id'])): ?&gt;
&lt;img src="${trackingDomainUrl}/track.php?c=${campaignId}&amp;l=${lpId}&amp;&lt;?php echo htmlspecialchars(\$_SERVER['QUERY_STRING']); ?&gt;" 
     width="1" height="1" style="display:none;"&gt;
&lt;?php endif; ?&gt;`;
            }
            
            // Update PHP server-side code
            const serverPhpCodeElement = document.getElementById('redirectless-server-php-code');
            if (serverPhpCodeElement) {
                
                // Build parameter assignments
                let paramAssignments = [];
                
                // Add slug parameter if selected
                if (selectedSlug) {
                    paramAssignments.push(`$params['slug'] = "${selectedSlug}";`);
                }
                
                // Add Tf parameter (traffic source ID) if selected
                if (redirectlessTrafficSourceSelect && redirectlessTrafficSourceSelect.value) {
                    paramAssignments.push(`$params['Tf'] = ${redirectlessTrafficSourceSelect.value};`);
                }
                
                // Add traffic source tokens
                if (Array.isArray(tokens) && tokens.length > 0) {
                    tokens.forEach(token => {
                        const parameter = token.parameter || token.key || '';
                        const placeholder = token.placeholder || '{value}';
                        if (parameter) {
                            // Read from $_GET (Facebook will have replaced template variables like {{ad.id}} with actual values)
                            // The placeholder shows what Facebook template variable is used in the URL
                            const escapedPlaceholder = placeholder.replace(/"/g, '\\"').replace(/\$/g, '\\$');
                            paramAssignments.push(`$params['${parameter}'] = \$_GET['${parameter}'] ?? ''; // Traffic source token (from ${escapedPlaceholder})`);
                        }
                    });
                }
                
                // Add cost parameter if specified
                if (costParam && !trafficSourceTokensIncludeParam(tokens, costParam)) {
                    paramAssignments.push(`$params['${costParam}'] = '{value}'; // Cost parameter`);
                }
                
                // Add custom campaign tokens
                if (Array.isArray(customTokens) && customTokens.length > 0) {
                    customTokens.forEach(token => {
                        const parameter = token.parameter || '';
                        const placeholder = token.placeholder || '{value}';
                        if (parameter) {
                            paramAssignments.push(`$params['${parameter}'] = '${placeholder}'; // Custom token`);
                        }
                    });
                }
                
                const paramAssignmentsCode = paramAssignments.length > 0 ? '\n' + paramAssignments.join('\n') : '';
                
                serverPhpCodeElement.innerHTML = `&lt;?php
// Place this code at the VERY TOP of your PHP landing page (before any HTML)
$kumaTrackingUrl = "${trackingDomainUrl}/track.php";

// Use campaign ID and landing page ID from URL if present, otherwise use hardcoded values
$campaignId = isset(\$_GET['c']) ? (int)\$_GET['c'] : ${campaignId};
$landingPageId = isset(\$_GET['l']) ? (int)\$_GET['l'] : ${lpId};

// Already arrived via campaign redirect — reuse click_id, skip track.php
$kumaClickId = null;
if (!empty(\$_GET['click_id'])) {
    $kumaClickId = (string)\$_GET['click_id'];
    setcookie('kuma_click_id', $kumaClickId, time() + 3600, '/');
} else {
    // Collect all URL parameters (Facebook will have replaced template variables with actual values)
    $params = \$_GET;
    // Ensure c and l are set (use URL params if present, otherwise use hardcoded)
    $params['c'] = $campaignId;
    $params['l'] = $landingPageId;
    $params['server_side'] = 1;${paramAssignmentsCode}

    // Forward visitor data
    $params['visitor_ip'] = \$_SERVER['REMOTE_ADDR'] ?? '';
    $params['visitor_ua'] = \$_SERVER['HTTP_USER_AGENT'] ?? '';
    $params['visitor_referrer'] = \$_SERVER['HTTP_REFERER'] ?? '';

    // Make server-to-server tracking call
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $kumaTrackingUrl . '?' . http_build_query($params));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 5);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false); // Allow self-signed certs if needed
    $response = curl_exec($ch);
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlError = curl_error($ch);
    curl_close($ch);

    // Parse response and store click_id in PHP variable, cookie, and URL parameter
    if ($httpCode === 200 && $response) {
        $data = json_decode($response, true);
        if (isset($data['success']) && $data['success'] && isset($data['click_id'])) {
            $kumaClickId = $data['click_id'];
            setcookie('kuma_click_id', $kumaClickId, time() + 3600, '/'); // Cookie as backup
            
            // Also add click_id to \$_GET for URL parameter access (works for static HTML too)
            if (!isset(\$_GET['click_id'])) {
                \$_GET['click_id'] = $kumaClickId;
            }
        } else {
            // Log error for debugging
            error_log("Kuma tracking failed: HTTP $httpCode, Response: " . substr($response, 0, 200));
        }
    } else {
        // Log error for debugging
        error_log("Kuma tracking curl error: HTTP $httpCode, Error: $curlError");
    }
}
?&gt;`;
            }
        }
        
        // Copy redirectless direct link
        function copyRedirectlessDirectLink() {
            const linkElement = document.getElementById('redirectless-direct-link');
            const button = document.getElementById('copy-redirectless-direct-link-btn');
            if (!linkElement || !button) return;
            
            const link = linkElement.textContent.trim();
            if (!link || link === 'Select a landing page to generate link' || link === 'Landing page URL not available') {
                alert('No link available. Please select a landing page first.');
                return;
            }
            
            const originalText = button.innerHTML;
            
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(link).then(() => {
                    button.innerHTML = '✓ COPIED!';
                    setTimeout(() => {
                        button.innerHTML = originalText;
                    }, 2000);
                }).catch(() => {
                    fallbackCopy(link, button, originalText);
                });
            } else {
                fallbackCopy(link, button, originalText);
            }
        }

        // Auto-select first LP on page load if available
        document.addEventListener('DOMContentLoaded', function() {
            syncRedirectlessTrafficSourceFromCampaign();

            const selector = document.getElementById('redirectless-lp-selector');
            if (selector && selector.options.length > 1) {
                // Select first LP (skip the "-- Select --" option)
                selector.selectedIndex = 1;
                updateRedirectlessCode();
            }
            
            // Update redirectless code when custom tokens change
            const customTokenInputs = document.querySelectorAll('.custom-token-row input');
            customTokenInputs.forEach(input => {
                input.addEventListener('input', function() {
                    // Debounce to avoid too many updates
                    clearTimeout(window.redirectlessUpdateTimeout);
                    window.redirectlessUpdateTimeout = setTimeout(function() {
                        updateRedirectlessCode();
                    }, 300);
                });
            });
        });

        /** Redirectless uses the campaign traffic source — no second dropdown. */
        function syncRedirectlessTrafficSourceFromCampaign() {
            const campaignTs = document.getElementById('traffic_source_id');
            const redirectlessTs = document.getElementById('redirectless-traffic-source-select');
            const label = document.getElementById('redirectless-traffic-source-label');
            if (!campaignTs || !redirectlessTs) return;

            const selected = campaignTs.options[campaignTs.selectedIndex];
            const tsId = campaignTs.value || '';
            redirectlessTs.value = tsId;

            let name = '—';
            if (selected && tsId) {
                name = (selected.textContent || '').replace(/\s*\(Coming soon\)\s*$/i, '').trim() || '—';
            }
            if (label) {
                label.textContent = name;
            }
            if (typeof updateRedirectlessCode === 'function') {
                updateRedirectlessCode();
            }
        }    </script>
<?php endif; ?>

    <script>
        let customTokenRowCount = <?= $tokenCount ?? 3 ?>;

        function updateTokenUrlAppend(input) {
            const row = input.closest('.custom-token-row');
            if (!row) return;
            
            const paramInput = row.querySelector('input[name="custom_token_parameter[]"]');
            const placeholderInput = row.querySelector('input[name="custom_token_placeholder[]"]');
            const urlAppendDisplay = row.querySelector('.url-append-display');
            
            if (!paramInput || !placeholderInput || !urlAppendDisplay) return;
            
            const param = paramInput.value.trim();
            const placeholder = placeholderInput.value.trim();
            
            if (param && placeholder) {
                urlAppendDisplay.value = '&' + param + '=' + placeholder;
            } else if (param) {
                urlAppendDisplay.value = '&' + param + '=';
            } else {
                urlAppendDisplay.value = '';
            }
        }

        function addCustomTokenRow() {
            const container = document.getElementById('custom_tokens_container');
            if (!container) return;
            const currentRows = container.querySelectorAll('.custom-token-row').length;
            
            if (currentRows >= 10) {
                alert('Maximum 10 custom tokens allowed');
                return;
            }
            
            const tokenNum = currentRows + 1;
            const tokenIdx = currentRows;
            
            const newRow = document.createElement('div');
            newRow.className = 'custom-token-row';
            newRow.style.cssText = 'display: grid; grid-template-columns: 60px 2fr 1.5fr 2fr 2.5fr 100px auto; gap: 12px; margin-bottom: 8px; align-items: center;';
            newRow.innerHTML = `
                <div style="text-align: center; font-weight: 600; color: #666;">Token ${tokenNum}</div>
                <div>
                    <input type="text" name="custom_token_name[]" 
                           placeholder="Display name"
                           maxlength="100"
                           style="width: 100%; padding: 8px; border: 2px solid #ddd; border-radius: 4px; font-size: 13px;"
                           aria-label="Token name">
                </div>
                <div>
                    <input type="text" name="custom_token_parameter[]" 
                           placeholder="e.g., sub1"
                           maxlength="50"
                           onchange="updateTokenUrlAppend(this); updateTrackingLink();"
                           style="width: 100%; padding: 8px; border: 2px solid #ddd; border-radius: 4px; font-size: 13px;"
                           aria-label="Parameter name">
                </div>
                <div>
                    <input type="text" name="custom_token_placeholder[]" 
                           placeholder="e.g., {value}"
                           maxlength="100"
                           onchange="updateTokenUrlAppend(this); updateTrackingLink();"
                           style="width: 100%; padding: 8px; border: 2px solid #ddd; border-radius: 4px; font-size: 13px;"
                           aria-label="Placeholder">
                </div>
                <div>
                    <input type="text" class="url-append-display" 
                           readonly
                           style="width: 100%; padding: 8px; background: #f9f9f9; border: 1px solid #ccc; border-radius: 4px; font-size: 12px; font-family: monospace; color: var(--accent);"
                           aria-label="URL append preview">
                </div>
                <div style="display: flex; gap: 8px; justify-content: center;">
                    <label style="display: flex; align-items: center; gap: 4px; cursor: pointer; font-size: 12px;">
                        <input type="checkbox" name="custom_token_pass_to_lp_${tokenIdx}[]" 
                               value="1"
                               style="width: 16px; height: 16px;">
                        LP
                    </label>
                    <label style="display: flex; align-items: center; gap: 4px; cursor: pointer; font-size: 12px;">
                        <input type="checkbox" name="custom_token_pass_to_offer_${tokenIdx}[]" 
                               value="1"
                               style="width: 16px; height: 16px;">
                        Offer
                    </label>
                </div>
                <button type="button" class="btn btn-outline remove-token-btn" onclick="removeCustomTokenRow(this)" 
                        style="padding: 6px 10px; font-size: 12px;" 
                        aria-label="Remove token row">× Remove</button>
            `;
            container.appendChild(newRow);
            updateAddTokenButton();
            updateTokenNumbers();
        }

        function removeCustomTokenRow(button) {
            const container = document.getElementById('custom_tokens_container');
            if (!container) return;
            const rows = container.querySelectorAll('.custom-token-row');
            
            if (rows.length <= 1) {
                alert('At least one token row must remain');
                return;
            }
            
            button.closest('.custom-token-row').remove();
            updateAddTokenButton();
            updateTokenNumbers();
        }

        function updateTokenNumbers() {
            const container = document.getElementById('custom_tokens_container');
            if (!container) return;
            const rows = container.querySelectorAll('.custom-token-row');
            rows.forEach((row, idx) => {
                const tokenLabel = row.querySelector('div:first-child');
                if (tokenLabel) {
                    tokenLabel.textContent = 'Token ' + (idx + 1);
                }
            });
        }

        function updateAddTokenButton() {
            const container = document.getElementById('custom_tokens_container');
            if (!container) return;
            const currentRows = container.querySelectorAll('.custom-token-row').length;
            const addBtn = document.getElementById('add_token_btn');
            if (!addBtn) return;
            
            if (currentRows >= 10) {
                addBtn.disabled = true;
                addBtn.style.opacity = '0.5';
                addBtn.style.cursor = 'not-allowed';
            } else {
                addBtn.disabled = false;
                addBtn.style.opacity = '1';
                addBtn.style.cursor = 'pointer';
            }
        }

        // Initialize button state on page load
        if (document.getElementById('add_token_btn')) {
            updateAddTokenButton();
        }
        
        // Helper function to escape HTML
        function escapeHtml(text) {
            const div = document.createElement('div');
            div.textContent = text;
            return div.innerHTML;
        }
        
        // Ensure redirectRuleTokens is initialized (fallback if script tag didn't execute)
        if (typeof window.redirectRuleTokens === 'undefined') {
            window.redirectRuleTokens = {
                custom: [],
                builtIn: [],
                trafficSource: []
            };
        }

        function addRedirectRule() {
            const container = document.getElementById('redirect_rules_container');
            if (!container) {
                console.error('redirect_rules_container not found');
                return;
            }
            
            // Get all tokens from window.redirectRuleTokens (set by PHP)
            const tokenData = window.redirectRuleTokens || { custom: [], builtIn: [], trafficSource: [] };
            
            console.log('Token data:', tokenData); // Debug log
            
            // Build token options HTML
            let tokenOptionsHtml = '<option value="">Select token...</option>';
            
            // Custom tokens
            if (tokenData.custom && tokenData.custom.length > 0) {
                tokenOptionsHtml += '<optgroup label="Custom Tokens">';
                tokenData.custom.forEach(token => {
                    if (token.name) {
                        const tokenIdentifier = `custom:${escapeHtml(token.name)}`;
                        tokenOptionsHtml += `<option value="${tokenIdentifier}">${escapeHtml(token.name)}</option>`;
                    }
                });
                tokenOptionsHtml += '</optgroup>';
            }
            
            // Built-in tokens
            if (tokenData.builtIn && tokenData.builtIn.length > 0) {
                tokenOptionsHtml += '<optgroup label="Built-in Tokens">';
                tokenData.builtIn.forEach(token => {
                    if (token.name) {
                        const tokenIdentifier = `builtin:${escapeHtml(token.name)}`;
                        tokenOptionsHtml += `<option value="${tokenIdentifier}">${escapeHtml(token.name)}</option>`;
                    }
                });
                tokenOptionsHtml += '</optgroup>';
            }
            
            // Traffic source tokens (grouped by source)
            if (tokenData.trafficSource && tokenData.trafficSource.length > 0) {
                // Group by source
                const grouped = {};
                tokenData.trafficSource.forEach(token => {
                    const source = token.source || 'Unknown Traffic Source';
                    if (!grouped[source]) {
                        grouped[source] = [];
                    }
                    grouped[source].push(token);
                });
                
                // Add optgroups for each traffic source
                Object.keys(grouped).forEach(sourceName => {
                    tokenOptionsHtml += `<optgroup label="Traffic Source: ${escapeHtml(sourceName)}">`;
                    grouped[sourceName].forEach(token => {
                        if (token.name) {
                            const tokenIdentifier = `traffic_source:${escapeHtml(sourceName)}:${escapeHtml(token.name)}`;
                            tokenOptionsHtml += `<option value="${tokenIdentifier}">${escapeHtml(token.name)}</option>`;
                        }
                    });
                    tokenOptionsHtml += '</optgroup>';
                });
            }
            
            const ruleIndex = container.querySelectorAll('.redirect-rule-row').length;
            
            const newRow = document.createElement('div');
            newRow.className = 'redirect-rule-row';
            newRow.setAttribute('data-rule-index', String(ruleIndex));
            newRow.style.cssText = 'background: #f9f9f9; padding: 16px; border: 2px solid #ddd; border-radius: 4px; margin-bottom: 12px;';
            newRow.innerHTML = `
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px; gap: 8px; flex-wrap: wrap;">
                    <strong class="redirect-rule-number" style="color: var(--accent);">Rule #${ruleIndex + 1}</strong>
                    <div style="display: flex; gap: 6px; align-items: center;">
                        <button type="button" class="btn btn-outline" onclick="moveRedirectRule(this, -1)"
                                style="padding: 4px 8px; font-size: 12px;" title="Move up" aria-label="Move rule up">↑</button>
                        <button type="button" class="btn btn-outline" onclick="moveRedirectRule(this, 1)"
                                style="padding: 4px 8px; font-size: 12px;" title="Move down" aria-label="Move rule down">↓</button>
                        <button type="button" class="btn btn-outline" onclick="removeRedirectRule(this)"
                                style="padding: 4px 8px; font-size: 12px; color: #d32f2f;">× Remove</button>
                    </div>
                </div>
                <div style="display: grid; grid-template-columns: 2fr 1.5fr 2fr 3fr; gap: 12px; margin-bottom: 12px;">
                    <div>
                        <label style="display: block; font-size: 12px; font-weight: 500; margin-bottom: 4px;">Token Name</label>
                        <select name="redirect_rule_token[]"
                                style="width: 100%; padding: 8px; border: 2px solid #ddd; border-radius: 4px;">
                            ${tokenOptionsHtml}
                        </select>
                    </div>
                    <div>
                        <label style="display: block; font-size: 12px; font-weight: 500; margin-bottom: 4px;">Operator</label>
                        <select name="redirect_rule_operator[]"
                                style="width: 100%; padding: 8px; border: 2px solid #ddd; border-radius: 4px;">
                            <option value="equals">Equals (=)</option>
                            <option value="not_equals">Not Equals (≠)</option>
                            <option value="in_list">In List</option>
                            <option value="not_in_list">Not In List</option>
                            <option value="contains">Contains</option>
                            <option value="not_contains">Doesn't Contain</option>
                            <option value="starts_with">Starts With</option>
                            <option value="ends_with">Ends With</option>
                            <option value="is_not_empty">Exists (is not empty)</option>
                            <option value="is_empty">Is Empty (missing)</option>
                        </select>
                    </div>
                    <div>
                        <label style="display: block; font-size: 12px; font-weight: 500; margin-bottom: 4px;">Value to Match</label>
                        <input type="text" name="redirect_rule_value[]" 
                               style="width: 100%; padding: 8px; border: 2px solid #ddd; border-radius: 4px;"
                               placeholder="Value (or list: a,b,c)">
                    </div>
                    <div>
                        <label style="display: block; font-size: 12px; font-weight: 500; margin-bottom: 4px;">Redirect URL</label>
                        <input type="url" name="redirect_rule_url[]"
                               class="redirect-rule-url-input"
                               style="width: 100%; padding: 8px; border: 2px solid #ddd; border-radius: 4px;"
                               placeholder="https://example.com">
                        ${buildRedirectRuleOfferPickerHtml()}
                    </div>
                </div>
                <div class="redirect-rule-extra-conditions" data-extra-conditions style="margin: 0 0 12px;"></div>
                <div style="margin:0 0 12px;">
                    <button type="button" class="btn btn-outline btn-sm" onclick="addRedirectRuleCondition(this)" style="font-size:12px;">+ AND condition</button>
                    <span style="font-size:11px;color:#666;margin-left:8px;">All conditions must match (e.g. country + has fbclid).</span>
                </div>
                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 12px;">
                    <div>
                        <label style="display: block; font-size: 12px; font-weight: 500; margin-bottom: 4px;">Case Sensitive</label>
                        <select name="redirect_rule_case_sensitive[]"
                                style="width: 100%; padding: 8px; border: 2px solid #ddd; border-radius: 4px;">
                            <option value="0">No (Case-insensitive)</option>
                            <option value="1">Yes (Case-sensitive)</option>
                        </select>
                    </div>
                    <div>
                        <label style="display: block; font-size: 12px; font-weight: 500; margin-bottom: 4px;">Execute On</label>
                        <div style="display: flex; gap: 16px; margin-top: 8px;">
                            <label style="display: flex; align-items: center; gap: 6px; cursor: pointer;">
                                <input type="checkbox" name="redirect_rule_execute_on_${ruleIndex}[]" 
                                       value="campaign_click" checked>
                                <span style="font-size: 12px;">Campaign Click</span>
                            </label>
                            <label style="display: flex; align-items: center; gap: 6px; cursor: pointer;">
                                <input type="checkbox" name="redirect_rule_execute_on_${ruleIndex}[]" 
                                       value="offer_click" checked>
                                <span style="font-size: 12px;">Offer Click</span>
                            </label>
                        </div>
                    </div>
                </div>
            `;
            container.appendChild(newRow);
            updateRuleNumbers();
        }

        function buildRedirectRuleOfferPickerHtml() {
            const offers = Array.isArray(window.redirectRuleOffers) ? window.redirectRuleOffers : [];
            if (!offers.length) {
                return '';
            }
            let opts = '<option value="">Or pick an existing offer…</option>';
            offers.forEach((off) => {
                if (!off || !off.url) return;
                const label = `#${off.id || ''} — ${escapeHtml(off.name || 'Offer')}`;
                opts += `<option value="${escapeHtml(off.url)}">${label}</option>`;
            });
            return `<select class="redirect-rule-offer-picker" style="width:100%;margin-top:6px;padding:6px 8px;border:2px solid #ddd;border-radius:4px;font-size:12px;" aria-label="Fill redirect URL from an offer" onchange="applyRedirectRuleOfferPicker(this)">${opts}</select>`;
        }

        function applyRedirectRuleOfferPicker(selectEl) {
            if (!selectEl) return;
            const wrap = selectEl.closest('.redirect-rule-row') || selectEl.parentElement;
            const urlInput = wrap ? wrap.querySelector('.redirect-rule-url-input, input[name="redirect_rule_url[]"]') : null;
            if (!urlInput) return;
            const url = selectEl.value || '';
            if (url) {
                urlInput.value = url;
            }
        }

        function addRedirectRuleCondition(button) {
            const row = button.closest('.redirect-rule-row');
            if (!row) return;
            const wrap = row.querySelector('[data-extra-conditions]');
            const tokenSelect = row.querySelector('select[name="redirect_rule_token[]"]');
            if (!wrap || !tokenSelect) return;
            updateRuleNumbers();
            const idx = row.getAttribute('data-rule-index') || '0';
            const optionsHtml = tokenSelect.innerHTML;
            const extra = document.createElement('div');
            extra.className = 'redirect-rule-extra-row';
            extra.style.cssText = 'display:grid;grid-template-columns:2fr 1.5fr 2fr 1fr auto;gap:8px;margin-bottom:8px;align-items:end;';
            extra.innerHTML = `
                <div>
                    <label style="display:block;font-size:11px;font-weight:500;margin-bottom:4px;">AND token</label>
                    <select name="redirect_rule_extra_token[${idx}][]" style="width:100%;padding:8px;border:2px solid #ddd;border-radius:4px;">${optionsHtml}</select>
                </div>
                <div>
                    <label style="display:block;font-size:11px;font-weight:500;margin-bottom:4px;">Operator</label>
                    <select name="redirect_rule_extra_operator[${idx}][]" style="width:100%;padding:8px;border:2px solid #ddd;border-radius:4px;">
                        <option value="equals">equals</option>
                        <option value="not_equals">not_equals</option>
                        <option value="in_list">in_list</option>
                        <option value="not_in_list">not_in_list</option>
                        <option value="contains">contains</option>
                        <option value="not_contains">not_contains</option>
                        <option value="starts_with">starts_with</option>
                        <option value="ends_with">ends_with</option>
                        <option value="is_not_empty" selected>is_not_empty (exists)</option>
                        <option value="is_empty">is_empty (missing)</option>
                    </select>
                </div>
                <div>
                    <label style="display:block;font-size:11px;font-weight:500;margin-bottom:4px;">Value</label>
                    <input type="text" name="redirect_rule_extra_value[${idx}][]" style="width:100%;padding:8px;border:2px solid #ddd;border-radius:4px;" placeholder="Leave empty for is_empty / is_not_empty">
                </div>
                <div>
                    <label style="display:block;font-size:11px;font-weight:500;margin-bottom:4px;">Case</label>
                    <select name="redirect_rule_extra_case_sensitive[${idx}][]" style="width:100%;padding:8px;border:2px solid #ddd;border-radius:4px;">
                        <option value="0" selected>No</option>
                        <option value="1">Yes</option>
                    </select>
                </div>
                <button type="button" class="btn btn-outline" onclick="this.closest('.redirect-rule-extra-row').remove()" style="padding:8px 10px;font-size:12px;color:#d32f2f;" aria-label="Remove condition">×</button>
            `;
            wrap.appendChild(extra);
        }

        function removeRedirectRule(button) {
            const container = document.getElementById('redirect_rules_container');
            if (!container) return;
            
            button.closest('.redirect-rule-row').remove();
            updateRuleNumbers();
        }

        function moveRedirectRule(button, direction) {
            const row = button.closest('.redirect-rule-row');
            const container = document.getElementById('redirect_rules_container');
            if (!row || !container) return;
            if (direction < 0 && row.previousElementSibling) {
                container.insertBefore(row, row.previousElementSibling);
            } else if (direction > 0 && row.nextElementSibling) {
                container.insertBefore(row.nextElementSibling, row);
            }
            updateRuleNumbers();
        }

        function updateRuleNumbers() {
            const container = document.getElementById('redirect_rules_container');
            if (!container) return;
            const rows = container.querySelectorAll('.redirect-rule-row');
            rows.forEach((row, idx) => {
                row.setAttribute('data-rule-index', String(idx));
                const title = row.querySelector('.redirect-rule-number') || row.querySelector('strong');
                if (title) {
                    title.textContent = `Rule #${idx + 1}`;
                }
                row.querySelectorAll('input[type="checkbox"]').forEach((cb) => {
                    const name = cb.getAttribute('name') || '';
                    if (name.indexOf('redirect_rule_execute_on_') === 0) {
                        cb.setAttribute('name', 'redirect_rule_execute_on_' + idx + '[]');
                    }
                });
                row.querySelectorAll('[name^="redirect_rule_extra_"]').forEach((el) => {
                    const name = el.getAttribute('name') || '';
                    const next = name.replace(
                        /^redirect_rule_extra_(token|operator|value|case_sensitive)\[\d+\]\[\]$/,
                        'redirect_rule_extra_$1[' + idx + '][]'
                    );
                    if (next !== name) {
                        el.setAttribute('name', next);
                    }
                });
            });
        }

        function equalizeOfferWeights() {
            const container = document.getElementById('offer_rotation_items');
            if (!container) return;
            
            const rows = Array.from(container.querySelectorAll('.offer-rotation-row'));
            
            // Filter to only enabled rows
            const enabledRows = rows.filter(row => {
                const checkbox = row.querySelector('input[type="checkbox"]');
                return checkbox && checkbox.checked;
            });
            
            const count = enabledRows.length;
            if (count === 0) {
                alert('At least one offer must be enabled to equalize weights.');
                return;
            }
            
            const baseWeight = Math.floor(100 / count);
            const remainder = 100 - (baseWeight * count);
            
            enabledRows.forEach((row, idx) => {
                const weightInput = row.querySelector('input[name="offer_weight[]"]');
                if (weightInput && !weightInput.readOnly) {
                    // Give remainder to the last enabled item
                    weightInput.value = idx === count - 1 ? baseWeight + remainder : baseWeight;
                }
            });
        }
        
        function setRotationControlLocked(select, weightInput, isEnabled) {
            // Never use HTML disabled — those controls are omitted from POST and break
            // index alignment with offer_enabled[n] / lp_enabled[n].
            if (select) {
                select.disabled = false;
                select.setAttribute('aria-disabled', isEnabled ? 'false' : 'true');
                select.tabIndex = isEnabled ? 0 : -1;
                select.style.pointerEvents = isEnabled ? '' : 'none';
                select.style.background = isEnabled ? '' : '#f5f5f5';
                select.style.color = isEnabled ? '' : '#999';
                select.style.cursor = isEnabled ? '' : 'not-allowed';
            }
            if (weightInput) {
                weightInput.disabled = false;
                weightInput.readOnly = !isEnabled;
                weightInput.setAttribute('aria-disabled', isEnabled ? 'false' : 'true');
                weightInput.style.background = isEnabled ? '' : '#f5f5f5';
                weightInput.style.color = isEnabled ? '' : '#999';
                weightInput.style.cursor = isEnabled ? '' : 'not-allowed';
            }
        }

        function handleOfferEnabledChange(idx, isEnabled) {
            // Update hidden input
            const hiddenInput = document.getElementById('offer_enabled_hidden_' + idx);
            if (!hiddenInput) {
                console.error('handleOfferEnabledChange: Hidden input not found for idx:', idx);
                return;
            }
            hiddenInput.value = isEnabled ? '1' : '0';
            
            const weightInput = document.getElementById('offer_weight_' + idx);
            setRotationControlLocked(
                document.getElementById('offer_select_' + idx),
                weightInput,
                isEnabled
            );
            if (!isEnabled && weightInput) {
                weightInput.value = '0';
            }
            
            // Redistribute weights among enabled items
            redistributeOfferWeights();
        }
        
        function redistributeOfferWeights() {
            const container = document.getElementById('offer_rotation_items');
            if (!container) return;
            
            const rows = Array.from(container.querySelectorAll('.offer-rotation-row'));
            const enabledRows = rows.filter(row => {
                const checkbox = row.querySelector('input[type="checkbox"]');
                return checkbox && checkbox.checked;
            });
            
            const count = enabledRows.length;
            if (count === 0) return;
            
            // Get total current weight of enabled items
            let totalWeight = 0;
            enabledRows.forEach(row => {
                const weightInput = row.querySelector('input[name="offer_weight[]"]');
                if (weightInput) {
                    totalWeight += parseFloat(weightInput.value) || 0;
                }
            });
            
            // If total is 0 or disabled item had weight, redistribute evenly
            if (totalWeight === 0) {
                const baseWeight = Math.floor(100 / count);
                const remainder = 100 - (baseWeight * count);
                
                enabledRows.forEach((row, idx) => {
                    const weightInput = row.querySelector('input[name="offer_weight[]"]');
                    if (weightInput) {
                        weightInput.value = idx === count - 1 ? baseWeight + remainder : baseWeight;
                    }
                });
            } else if (totalWeight !== 100) {
                // Proportionally redistribute to sum to 100
                enabledRows.forEach(row => {
                    const weightInput = row.querySelector('input[name="offer_weight[]"]');
                    if (weightInput) {
                        const currentWeight = parseFloat(weightInput.value) || 0;
                        const newWeight = Math.round((currentWeight / totalWeight) * 100);
                        weightInput.value = newWeight;
                    }
                });
                
                // Adjust for rounding errors
                let adjustedTotal = 0;
                enabledRows.forEach(row => {
                    const weightInput = row.querySelector('input[name="offer_weight[]"]');
                    if (weightInput) {
                        adjustedTotal += parseFloat(weightInput.value) || 0;
                    }
                });
                
                if (adjustedTotal !== 100 && enabledRows.length > 0) {
                    const lastRow = enabledRows[enabledRows.length - 1];
                    const lastWeightInput = lastRow.querySelector('input[name="offer_weight[]"]');
                    if (lastWeightInput) {
                        const currentLast = parseFloat(lastWeightInput.value) || 0;
                        lastWeightInput.value = currentLast + (100 - adjustedTotal);
                    }
                }
            }
        }

        function equalizeLPWeights() {
            if (typeof isWhopTrafficSourceSelected === 'function' && isWhopTrafficSourceSelected()) {
                return;
            }
            const container = document.getElementById('lp_items');
            if (!container) return;
            
            const rows = Array.from(container.querySelectorAll('.lp-rotation-row'));
            
            // Filter to only enabled rows
            const enabledRows = rows.filter(row => {
                const checkbox = row.querySelector('input[type="checkbox"]');
                return checkbox && checkbox.checked;
            });
            
            const count = enabledRows.length;
            if (count === 0) {
                alert('At least one landing page must be enabled to equalize weights.');
                return;
            }
            
            const baseWeight = Math.floor(100 / count);
            const remainder = 100 - (baseWeight * count);
            
            enabledRows.forEach((row, idx) => {
                const weightInput = row.querySelector('input[name="lp_weight[]"]');
                if (weightInput && !weightInput.readOnly) {
                    // Give remainder to the last enabled item
                    weightInput.value = idx === count - 1 ? baseWeight + remainder : baseWeight;
                }
            });
        }
        
        function handleLPEnabledChange(idx, isEnabled) {
            if (typeof isWhopTrafficSourceSelected === 'function' && isWhopTrafficSourceSelected()) {
                // Whop locks to a single enabled LP — re-sync instead of allowing multi-enable
                if (typeof syncWhopLpRotationLimits === 'function') {
                    syncWhopLpRotationLimits(true);
                }
                if (typeof updateWhopAdDestination === 'function') {
                    updateWhopAdDestination();
                }
                return;
            }
            // Update hidden input
            const hiddenInput = document.getElementById('lp_enabled_hidden_' + idx);
            if (hiddenInput) {
                hiddenInput.value = isEnabled ? '1' : '0';
            }
            
            const weightInput = document.getElementById('lp_weight_' + idx);
            setRotationControlLocked(
                document.getElementById('lp_select_' + idx),
                weightInput,
                isEnabled
            );
            if (!isEnabled && weightInput) {
                weightInput.value = '0';
            }
            
            // Redistribute weights among enabled items
            redistributeLPWeights();
            if (typeof updateWhopAdDestination === 'function') {
                updateWhopAdDestination();
            }
        }
        
        function redistributeLPWeights() {
            const container = document.getElementById('lp_items');
            if (!container) return;
            
            const rows = Array.from(container.querySelectorAll('.lp-rotation-row'));
            const enabledRows = rows.filter(row => {
                const checkbox = row.querySelector('input[type="checkbox"]');
                return checkbox && checkbox.checked;
            });
            
            const count = enabledRows.length;
            if (count === 0) return;
            
            // Get total current weight of enabled items
            let totalWeight = 0;
            enabledRows.forEach(row => {
                const weightInput = row.querySelector('input[name="lp_weight[]"]');
                if (weightInput) {
                    totalWeight += parseFloat(weightInput.value) || 0;
                }
            });
            
            // If total is 0 or disabled item had weight, redistribute evenly
            if (totalWeight === 0) {
                const baseWeight = Math.floor(100 / count);
                const remainder = 100 - (baseWeight * count);
                
                enabledRows.forEach((row, idx) => {
                    const weightInput = row.querySelector('input[name="lp_weight[]"]');
                    if (weightInput) {
                        weightInput.value = idx === count - 1 ? baseWeight + remainder : baseWeight;
                    }
                });
            } else if (totalWeight !== 100) {
                // Proportionally redistribute to sum to 100
                enabledRows.forEach(row => {
                    const weightInput = row.querySelector('input[name="lp_weight[]"]');
                    if (weightInput) {
                        const currentWeight = parseFloat(weightInput.value) || 0;
                        const newWeight = Math.round((currentWeight / totalWeight) * 100);
                        weightInput.value = newWeight;
                    }
                });
                
                // Adjust for rounding errors
                let adjustedTotal = 0;
                enabledRows.forEach(row => {
                    const weightInput = row.querySelector('input[name="lp_weight[]"]');
                    if (weightInput) {
                        adjustedTotal += parseFloat(weightInput.value) || 0;
                    }
                });
                
                if (adjustedTotal !== 100 && enabledRows.length > 0) {
                    const lastRow = enabledRows[enabledRows.length - 1];
                    const lastWeightInput = lastRow.querySelector('input[name="lp_weight[]"]');
                    if (lastWeightInput) {
                        const currentLast = parseFloat(lastWeightInput.value) || 0;
                        lastWeightInput.value = currentLast + (100 - adjustedTotal);
                    }
                }
            }
        }

        // Initialize disabled states and attach event listeners on page load
        function initializeDisabledStates() {
            // Initialize offer checkboxes
            const offerRows = document.querySelectorAll('.offer-rotation-row');
            offerRows.forEach((row) => {
                const checkbox = row.querySelector('input[type="checkbox"]');
                if (checkbox && checkbox.id && checkbox.id.startsWith('offer_checkbox_')) {
                    const idx = checkbox.id.replace('offer_checkbox_', '');
                    
                    // Remove any existing onchange to avoid duplicates
                    checkbox.removeAttribute('onchange');
                    
                    // Attach event listener
                    checkbox.addEventListener('change', function() {
                        handleOfferEnabledChange(idx, this.checked);
                    });
                    
                    // Lock without HTML disabled so values still post on save
                    setRotationControlLocked(
                        document.getElementById('offer_select_' + idx),
                        document.getElementById('offer_weight_' + idx),
                        checkbox.checked
                    );
                }
            });
            
            // Initialize LP checkboxes
            const lpContainer = document.getElementById('lp_items');
            if (lpContainer) {
                const lpRows = lpContainer.querySelectorAll('.lp-rotation-row');
                lpRows.forEach((row) => {
                    const checkbox = row.querySelector('input[type="checkbox"]');
                    if (checkbox && checkbox.id && checkbox.id.startsWith('lp_checkbox_')) {
                        const idx = checkbox.id.replace('lp_checkbox_', '');
                        
                        // Remove any existing onchange to avoid duplicates
                        checkbox.removeAttribute('onchange');
                        
                        // Attach event listener
                        checkbox.addEventListener('change', function() {
                            handleLPEnabledChange(idx, this.checked);
                        });
                        
                        setRotationControlLocked(
                            document.getElementById('lp_select_' + idx),
                            document.getElementById('lp_weight_' + idx),
                            checkbox.checked
                        );
                    }
                });
            }
            
            // Note: Split flow type uses the same LPs as LP flow type (lp_items container)
            // So we don't need separate split LP checkbox handlers - they use handleLPEnabledChange
            // The split_lp_items container doesn't exist - Split uses lp_items
            const splitLPContainer = null; // Dead code - container doesn't exist
            if (false && splitLPContainer) { // Never executes
                const splitLPRows = splitLPContainer.querySelectorAll('div[style*="grid-template-columns"]');
                splitLPRows.forEach((row) => {
                    const checkbox = row.querySelector('input[type="checkbox"]');
                    if (checkbox && checkbox.id && checkbox.id.startsWith('split_lp_checkbox_')) {
                        const idx = checkbox.id.replace('split_lp_checkbox_', '');
                        
                        // Remove any existing onchange to avoid duplicates
                        checkbox.removeAttribute('onchange');
                        
                        // Attach event listener
                        checkbox.addEventListener('change', function() {
                            handleSplitLPEnabledChange(idx, this.checked);
                        });
                        
                        setRotationControlLocked(
                            document.getElementById('split_lp_select_' + idx),
                            document.getElementById('split_lp_weight_' + idx),
                            checkbox.checked
                        );
                    }
                });
            }
        }

        // Disabled <select>/<input> are omitted from POST, which reindexes offer_id[] /
        // offer_weight[] (and LP equivalents) against offer_enabled[n] / lp_enabled[n].
        // Re-enable right before submit so disabled rows still post (weight 0 + enabled 0).
        function enableDisabledRotationFieldsForSubmit() {
            const selectors = [
                '#offer_rotation_items select[name="offer_id[]"]',
                '#offer_rotation_items input[name="offer_weight[]"]',
                '#lp_items select[name="lp_id[]"]',
                '#lp_items input[name="lp_weight[]"]'
            ];
            selectors.forEach(function (sel) {
                document.querySelectorAll(sel).forEach(function (el) {
                    if (el.disabled) {
                        el.disabled = false;
                    }
                });
            });
        }

        function bindCampaignFormRotationSubmit() {
            const form = document.getElementById('campaign-form');
            if (!form || form.dataset.rotationSubmitBound === '1') {
                return;
            }
            form.dataset.rotationSubmitBound = '1';
            form.addEventListener('submit', function () {
                enableDisabledRotationFieldsForSubmit();
            });
        }

        // Initialize Facebook integration field visibility on page load
        document.addEventListener('DOMContentLoaded', function() {
            toggleFacebookIntegration();
            toggleGoogleAdsIntegration();
            if (typeof toggleTsIntegrationEmpty === 'function') {
                toggleTsIntegrationEmpty();
            }
            if (typeof toggleHoneycombBindings === 'function') {
                toggleHoneycombBindings();
            }
            if (typeof toggleWhopLpCodes === 'function') {
                toggleWhopLpCodes();
            }
            initializeDisabledStates();
            if (typeof syncFlowTypeOptionCards === 'function') {
                syncFlowTypeOptionCards();
            }
            updateFlowFields(); // Initialize flow fields visibility
            bindCampaignFormRotationSubmit();
        });
        
        // Also call on immediate load (for edit pages that may load before DOMContentLoaded)
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', toggleFacebookIntegration);
            document.addEventListener('DOMContentLoaded', initializeDisabledStates);
            document.addEventListener('DOMContentLoaded', updateFlowFields);
            document.addEventListener('DOMContentLoaded', bindCampaignFormRotationSubmit);
        } else {
            toggleFacebookIntegration();
            toggleGoogleAdsIntegration();
            if (typeof toggleTsIntegrationEmpty === 'function') {
                toggleTsIntegrationEmpty();
            }
            if (typeof toggleHoneycombBindings === 'function') {
                toggleHoneycombBindings();
            }
            if (typeof toggleWhopLpCodes === 'function') {
                toggleWhopLpCodes();
            }
            initializeDisabledStates();
            if (typeof syncFlowTypeOptionCards === 'function') {
                syncFlowTypeOptionCards();
            }
            updateFlowFields(); // Initialize flow fields visibility
            bindCampaignFormRotationSubmit();
        }

        function getCampaignFlowType() {
            const checked = document.querySelector('input[name="flow_type"]:checked');
            if (checked && checked.value) {
                return checked.value;
            }
            // Legacy select fallback (classic wizard / older markup)
            const select = document.getElementById('flow_type');
            if (select && select.tagName === 'SELECT') {
                return select.value || 'DTO';
            }
            return 'DTO';
        }

        function syncFlowTypeOptionCards() {
            document.querySelectorAll('.flow-type-option').forEach(function (label) {
                const input = label.querySelector('input[type="radio"]');
                label.classList.toggle('is-selected', !!(input && input.checked));
            });
        }

        function updateFlowFields() {
            const flowType = getCampaignFlowType();
            // LP and Split: Show LP rotation box (both use the same LPs). DeepFunnel uses Honeycomb level builder.
            const lpFields = document.getElementById('lp_fields');
            if (lpFields) {
                lpFields.style.display = (flowType === 'LP' || flowType === 'Split') ? 'block' : 'none';
            }
            const dfFields = document.getElementById('deep_funnel_fields');
            if (dfFields) {
                dfFields.style.display = flowType === 'DeepFunnel' ? 'block' : 'none';
            }
            const splitFields = document.getElementById('split_fields');
            if (splitFields) {
                splitFields.style.display = flowType === 'Split' ? 'block' : 'none';
            }
            document.querySelectorAll('.honeycomb-deep-funnels-panel').forEach(function (el) {
                el.style.display = flowType === 'DeepFunnel' ? 'block' : 'none';
            });
            if (typeof window.kumaDeepFunnelsOnFlowChange === 'function') {
                window.kumaDeepFunnelsOnFlowChange(flowType);
            }
            if (typeof syncWhopLpRotationLimits === 'function') {
                syncWhopLpRotationLimits();
            }
            if (typeof updateWhopAdDestination === 'function') {
                updateWhopAdDestination();
            }
        }
        
        function updateSplitPercentage() {
            const input = document.getElementById('split_traffic_to_lp_input');
            const remainingSpan = document.getElementById('split_remaining_percent');
            if (input && remainingSpan) {
                let lpPercent = parseInt(input.value, 10);
                if (isNaN(lpPercent)) lpPercent = 0;
                if (lpPercent < 0) lpPercent = 0;
                if (lpPercent > 100) lpPercent = 100;
                const directPercent = 100 - lpPercent;
                remainingSpan.textContent = directPercent + '% goes direct to offer';
            }
        }

        function addOfferRotationItem() {
            const container = document.getElementById('offer_rotation_items');
            if (!container) return;
            const existingRows = container.querySelectorAll('.offer-rotation-row');
            const newIndex = existingRows.length;
            if (existingRows.length === 0) return;
            const newItem = existingRows[0].cloneNode(true);
            
            // Reset form fields
            newItem.querySelector('select[name="offer_id[]"]').selectedIndex = 0;
            const weightInput = newItem.querySelector('input[name="offer_weight[]"]');
            if (weightInput) weightInput.value = '';
            
            // Update hidden input name and value to use new index
            const hiddenInput = newItem.querySelector('input[type="hidden"][name^="offer_enabled"]');
            const checkbox = newItem.querySelector('input[type="checkbox"]');
            const select = newItem.querySelector('select[name="offer_id[]"]');
            
            if (hiddenInput) {
                hiddenInput.name = 'offer_enabled[' + newIndex + ']';
                hiddenInput.id = 'offer_enabled_hidden_' + newIndex;
                hiddenInput.value = '1'; // Default enabled
            }
            if (checkbox) {
                checkbox.id = 'offer_checkbox_' + newIndex;
                checkbox.checked = true; // Default enabled
                checkbox.removeAttribute('name'); // Checkbox has no name, only updates hidden input
                checkbox.removeAttribute('onchange'); // Remove inline handler
                
                // Attach event listener
                checkbox.addEventListener('change', function() {
                    handleOfferEnabledChange(newIndex, this.checked);
                });
            }
            if (select) {
                select.id = 'offer_select_' + newIndex;
            }
            if (weightInput) {
                weightInput.id = 'offer_weight_' + newIndex;
            }
            setRotationControlLocked(select, weightInput, true);
            
            container.appendChild(newItem);
        }

        function addLPItem() {
            if (typeof isWhopTrafficSourceSelected === 'function' && isWhopTrafficSourceSelected()) {
                alert('Whop Ads campaigns allow only one landing page (the ad destination).');
                return;
            }
            const container = document.getElementById('lp_items');
            const existingRows = container.querySelectorAll('.lp-rotation-row');
            const newIndex = existingRows.length;
            const firstItem = existingRows[0];
            if (!firstItem) return;
            const newItem = firstItem.cloneNode(true);
            
            // Reset form fields
            newItem.querySelector('select[name="lp_id[]"]').selectedIndex = 0;
            const weightInput = newItem.querySelector('input[name="lp_weight[]"]');
            if (weightInput) weightInput.value = '';
            
            // Update hidden input name and value to use new index
            const hiddenInput = newItem.querySelector('input[type="hidden"][name^="lp_enabled"]');
            const checkbox = newItem.querySelector('input[type="checkbox"]');
            const select = newItem.querySelector('select[name="lp_id[]"]');
            
            if (hiddenInput) {
                hiddenInput.name = 'lp_enabled[' + newIndex + ']';
                hiddenInput.id = 'lp_enabled_hidden_' + newIndex;
                hiddenInput.value = '1'; // Default enabled
            }
            if (checkbox) {
                checkbox.id = 'lp_checkbox_' + newIndex;
                checkbox.checked = true; // Default enabled
                checkbox.removeAttribute('name'); // Checkbox has no name, only updates hidden input
                checkbox.removeAttribute('onchange'); // Remove inline handler
                
                // Attach event listener
                checkbox.addEventListener('change', function() {
                    handleLPEnabledChange(newIndex, this.checked);
                });
            }
            if (select) {
                select.id = 'lp_select_' + newIndex;
            }
            if (weightInput) {
                weightInput.id = 'lp_weight_' + newIndex;
            }
            setRotationControlLocked(select, weightInput, true);
            
            container.appendChild(newItem);
            equalizeLPWeights();
        }

        function copyTrackingLink(fullUrl, btnElement) {
            // fullUrl already contains the complete URL with all parameters
            const btn = btnElement;
            
            if (!btn) {
                console.error('Button element not found');
                return;
            }
            
            const originalText = btn.innerHTML;
            const originalBackground = btn.style.background;
            const originalColor = btn.style.color;
            const originalBorderColor = btn.style.borderColor;
            
            // Function to restore original button appearance
            const restoreButton = () => {
                btn.innerHTML = originalText;
                btn.style.background = originalBackground;
                btn.style.color = originalColor;
                btn.style.borderColor = originalBorderColor;
            };
            
            // Function to show success feedback
            const showSuccess = () => {
                btn.innerHTML = '✓';
                btn.style.background = 'var(--accent)';
                btn.style.color = '#fff';
                btn.style.borderColor = 'var(--accent)';
                btn.style.transform = 'scale(1.1)';
                btn.title = 'Copied!';
                setTimeout(() => {
                    restoreButton();
                    btn.style.transform = '';
                    btn.title = 'Copy full tracking link with all parameters';
                }, 2000);
            };
            
            // Fallback copy function
            const fallbackCopy = () => {
                try {
                    const input = document.createElement('textarea');
                    input.value = fullUrl;
                    input.style.position = 'fixed';
                    input.style.opacity = '0';
                    document.body.appendChild(input);
                    input.select();
                    const success = document.execCommand('copy');
                    document.body.removeChild(input);
                    
                    if (success) {
                        showSuccess();
                    } else {
                        console.error('Fallback copy failed');
                        alert('Failed to copy. Please copy manually: ' + fullUrl);
                    }
                } catch (err) {
                    console.error('Copy error:', err);
                    alert('Failed to copy. Please copy manually: ' + fullUrl);
                }
            };
            
            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(fullUrl).then(() => {
                    showSuccess();
                }).catch(err => {
                    console.error('Clipboard API error:', err);
                    fallbackCopy();
                });
            } else {
                fallbackCopy();
            }
        }
    </script>
<?php
$fbPickerJsPath = __DIR__ . '/../public/assets/js/facebook-campaign-picker.js';
$fbPickerJs = ASSETS_BASE_URL . '/assets/js/facebook-campaign-picker.js?v=' . (file_exists($fbPickerJsPath) ? filemtime($fbPickerJsPath) : '1');
?>
<script>window.APP_BASE_URL = <?= json_encode(rtrim(APP_BASE_URL, '/'), JSON_THROW_ON_ERROR) ?>;</script>
<?php include __DIR__ . '/partials/honeycomb-frontend-assets.php'; ?>
<script src="<?= htmlspecialchars($fbPickerJs) ?>"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    if (window.FacebookCampaignPicker) {
        window.FacebookCampaignPicker.init({
            selectedCampaignId: <?= json_encode($editCampaign ? ($editCampaign['facebook_marketing_campaign_id'] ?? null) : null) ?>,
        });
    }
    if (typeof toggleRingbaLpCodes === 'function') {
        toggleRingbaLpCodes();
    }
    // Re-init TikTok pickers after scripts load if TikTok traffic source is selected.
    if (typeof toggleHoneycombBindings === 'function') {
        toggleHoneycombBindings();
    }
});
</script>
<?php endif; ?>
