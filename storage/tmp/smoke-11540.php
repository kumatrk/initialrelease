<?php
declare(strict_types=1);

require dirname(__DIR__, 2) . '/vendor/autoload.php';

use SimpleKuma\Tracking\RedirectRuleOperators;
use SimpleKuma\Tracking\MetaCapiEventSourceUrl;
use SimpleKuma\Stats\CampaignStatsMultiScope;

$fails = [];

if (RedirectRuleOperators::matches('in_list', 'us', "us,ca,uk") !== true) {
    $fails[] = 'in_list hit';
}
if (RedirectRuleOperators::matches('in_list', 'de', "us,ca,uk") !== false) {
    $fails[] = 'in_list miss';
}
if (RedirectRuleOperators::matches('not_in_list', 'de', "us\nca") !== true) {
    $fails[] = 'not_in_list hit';
}
if (RedirectRuleOperators::evaluateEmptyToken('not_in_list') !== true) {
    $fails[] = 'empty not_in_list';
}
if (RedirectRuleOperators::evaluateEmptyToken('in_list') !== false) {
    $fails[] = 'empty in_list';
}

$n = MetaCapiEventSourceUrl::normalizeOrigin('https://alias.example.com/path?x=1');
if ($n !== 'https://alias.example.com/') {
    $fails[] = 'alias origin got ' . var_export($n, true);
}
$n2 = MetaCapiEventSourceUrl::normalizeOrigin('https://alias.example.com');
if ($n2 !== 'https://alias.example.com/') {
    $fails[] = 'alias no-path got ' . var_export($n2, true);
}
$n3 = MetaCapiEventSourceUrl::normalizeOrigin('');
if ($n3 !== null && $n3 !== '') {
    $fails[] = 'empty alias got ' . var_export($n3, true);
}

$get = ['campaign_ids' => '1,2,3', 'campaign_id' => '1'];
// CampaignStatsMultiScope::fromRequest needs Campaign entity - just check class loads
if (!class_exists(CampaignStatsMultiScope::class)) {
    $fails[] = 'MultiScope missing';
}
if (!class_exists(\SimpleKuma\Stats\CampaignStatsMultiService::class)) {
    $fails[] = 'MultiService missing';
}
if (!method_exists(\SimpleKuma\Stats\CampaignStatsV2Service::class, 'isTokenUnderOfferOrLandingNest')
    && !is_callable([\SimpleKuma\Stats\CampaignStatsV2Service::class, 'isTokenUnderOfferOrLandingNest'])) {
    // private method — check via reflection
    $ref = new ReflectionClass(\SimpleKuma\Stats\CampaignStatsV2Service::class);
    if (!$ref->hasMethod('isTokenUnderOfferOrLandingNest')) {
        $fails[] = 'missing isTokenUnderOfferOrLandingNest';
    }
    if (!$ref->hasMethod('queryLeanBreakdownAggregateRows')) {
        $fails[] = 'missing queryLeanBreakdownAggregateRows';
    }
}

$v = include dirname(__DIR__, 2) . '/version.php';
if (($v['version'] ?? '') !== '1.1.5.40') {
    $fails[] = 'version not 1.1.5.40';
}

// File presence
$need = [
    'src/Tracking/MetaCapiEventSourceUrl.php',
    'src/Tracking/RedirectRuleOperators.php',
    'src/Tracking/CampaignCpmCostFixer.php',
    'src/Stats/CampaignStatsMultiScope.php',
    'src/Stats/CampaignStatsMultiService.php',
    'database/migrations/111_add_campaign_cost_model.sql',
    'database/migrations/112_add_campaign_cpm_history_fixed.sql',
    'database/migrations/113_add_campaign_meta_capi_event_source_alias.sql',
    'views/settings-partials/data-management-tab.php',
];
$root = dirname(__DIR__, 2);
foreach ($need as $rel) {
    if (!is_file($root . '/' . $rel)) {
        $fails[] = "missing $rel";
    }
}

$dm = (string) file_get_contents($root . '/views/settings-partials/data-management-tab.php');
if (!str_contains($dm, 'fix_cpm_history') || !str_contains($dm, 'fix-cpm')) {
    $fails[] = 'DM tab missing Fix CPM';
}
$settings = (string) file_get_contents($root . '/views/settings.php');
if (!str_contains($settings, "action === 'fix_cpm_history'")) {
    $fails[] = 'settings missing fix_cpm handler';
}
$editor = (string) file_get_contents($root . '/views/partials/campaign-form-main-settings.php');
if (!str_contains($editor, 'meta_capi_event_source_url') || !str_contains($editor, 'meta_capi_use_event_source_alias')) {
    $fails[] = 'editor missing CAPI alias fields';
}
$wizard = (string) file_get_contents($root . '/views/campaign-create/step-traffic.php');
if (!str_contains($wizard, 'meta_capi_event_source_url') || !str_contains($wizard, 'meta_capi_use_event_source_alias')) {
    $fails[] = 'wizard missing CAPI alias fields';
}
// Deep link from editor to Data Management for Fix CPM
if (!str_contains($editor, 'data-management') && !str_contains($editor, 'fix-cpm') && !str_contains($editor, 'Fix CPM')) {
    // soft check — look across campaigns.php cost model hint
    $camp = (string) file_get_contents($root . '/views/campaigns.php');
    $formHint = $editor . $camp;
    if (!str_contains($formHint, 'data-management') && !str_contains($formHint, 'Fix CPM')) {
        $fails[] = 'no Fix CPM deep link / hint in editor';
    }
}
$statsJs = (string) file_get_contents($root . '/public/assets/js/campaign-stats.js');
if (!str_contains($statsJs, 'applyCombineSelectionFromPanel') || !str_contains($statsJs, 'campaign_ids')) {
    $fails[] = 'campaign-stats.js missing Combine wiring';
}
$statsPhp = (string) file_get_contents($root . '/views/campaign-stats.php');
if (!str_contains($statsPhp, 'Combine…') && !str_contains($statsPhp, 'Combine...')) {
    $fails[] = 'campaign-stats.php missing Combine UI';
}
$api = (string) file_get_contents($root . '/public/api-campaign-stats.php');
if (!str_contains($api, 'CampaignStatsMultiService') || !str_contains($api, 'CampaignStatsMultiScope')) {
    $fails[] = 'api-campaign-stats missing multi route';
}
$redir = (string) file_get_contents($root . '/src/Tracking/Redirector.php');
if (!str_contains($redir, 'RedirectRuleOperators')) {
    $fails[] = 'Redirector not using RedirectRuleOperators';
}
$lp = (string) file_get_contents($root . '/src/Tracking/LPRotator.php');
if (!str_contains($lp, 'RedirectRuleOperators')) {
    $fails[] = 'LPRotator not using RedirectRuleOperators';
}
$pb = (string) file_get_contents($root . '/src/Tracking/PostbackDispatcher.php');
if (!str_contains($pb, 'MetaCapiEventSourceUrl')) {
    $fails[] = 'PostbackDispatcher missing MetaCapiEventSourceUrl';
}
$pv = (string) file_get_contents($root . '/src/Tracking/MetaCapiPageViewSender.php');
if (!str_contains($pv, 'MetaCapiEventSourceUrl')) {
    $fails[] = 'MetaCapiPageViewSender missing MetaCapiEventSourceUrl';
}

if ($fails === []) {
    echo "PASS smoke-11540\n";
    exit(0);
}
echo "FAIL\n";
foreach ($fails as $f) {
    echo "- $f\n";
}
exit(1);
