<?php
/**
 * Local-only: wipe all campaigns + click/stats data for a fresh tutorial install.
 * Leaves offers, landing pages, traffic sources, domains, users, integrations.
 */
declare(strict_types=1);

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
require $root . '/config/config.php';

$db = new mysqli(DB_HOST, DB_USER, DB_PASSWORD, DB_NAME);
if ($db->connect_error) {
    fwrite(STDERR, "DB connect failed: {$db->connect_error}\n");
    exit(1);
}
$db->set_charset(DB_CHARSET);

$before = (int) ($db->query('SELECT COUNT(*) c FROM campaigns')->fetch_assoc()['c'] ?? 0);
echo "Campaigns before: {$before}\n";

$cleanup = new \SimpleKuma\DataRetention\DataManagementCleanup($db);
$clickResult = $cleanup->deleteAllClicks();
echo 'Clicks wiped: ' . json_encode($clickResult) . "\n";

$campaign = new \SimpleKuma\Entity\Campaign($db);
$ids = [];
$res = $db->query('SELECT id FROM campaigns ORDER BY id');
while ($row = $res->fetch_assoc()) {
    $ids[] = (int) $row['id'];
}

$deleted = 0;
$failed = [];
foreach ($ids as $id) {
    // Child rows that may block DELETE (FKs without ON DELETE CASCADE on some installs)
    foreach ([
        'campaign_addon_bindings',
        'campaign_custom_postbacks',
        'campaign_slugs',
        'campaign_stats_saved_views',
        'campaign_groups',
    ] as $table) {
        if ($db->query("SHOW TABLES LIKE '{$table}'")->num_rows > 0) {
            // campaign_groups may be a join table or groups of campaigns — only delete by campaign_id if column exists
            $col = $db->query("SHOW COLUMNS FROM `{$table}` LIKE 'campaign_id'");
            if ($col && $col->num_rows > 0) {
                $stmt = $db->prepare("DELETE FROM `{$table}` WHERE campaign_id = ?");
                if ($stmt) {
                    $stmt->bind_param('i', $id);
                    $stmt->execute();
                    $stmt->close();
                }
            }
        }
    }

    // Optional cost / funnel tables keyed by campaign_id (no FK required)
    foreach ([
        'facebook_ad_insights_hourly',
        'facebook_adset_insights_hourly',
        'facebook_campaign_insights_hourly',
        'google_ads_insights_hourly',
        'newsbreak_ad_insights_hourly',
        'meta_delivery_daily',
        'meta_entity_status',
        'clicks_funnel_step_daily',
        'clicks_funnel_path_daily',
        'honeycomb_hourly_costs',
        'rollups_hourly',
        'clicks_daily_summary',
        'clicks_stats_by_token_daily',
        'clicks_stats_by_token_hourly',
    ] as $table) {
        $exists = $db->query("SHOW TABLES LIKE '{$table}'");
        if (!$exists || $exists->num_rows === 0) {
            continue;
        }
        $col = $db->query("SHOW COLUMNS FROM `{$table}` LIKE 'campaign_id'");
        if ($col && $col->num_rows > 0) {
            $stmt = $db->prepare("DELETE FROM `{$table}` WHERE campaign_id = ?");
            if ($stmt) {
                $stmt->bind_param('i', $id);
                $stmt->execute();
                $stmt->close();
            }
        }
    }

    if ($campaign->delete($id)) {
        $deleted++;
    } else {
        $failed[] = $id . ': ' . $db->error;
    }
}

$after = (int) ($db->query('SELECT COUNT(*) c FROM campaigns')->fetch_assoc()['c'] ?? 0);
$clicksLeft = (int) ($db->query('SELECT COUNT(*) c FROM clicks')->fetch_assoc()['c'] ?? 0);
$convsLeft = (int) ($db->query('SELECT COUNT(*) c FROM conversions')->fetch_assoc()['c'] ?? 0);

echo "Campaigns deleted: {$deleted}\n";
echo "Campaigns after: {$after}\n";
echo "Clicks left: {$clicksLeft}\n";
echo "Conversions left: {$convsLeft}\n";
if ($failed !== []) {
    echo "FAILED:\n- " . implode("\n- ", $failed) . "\n";
    exit(1);
}
echo "OK — local campaigns cleared for tutorials.\n";
