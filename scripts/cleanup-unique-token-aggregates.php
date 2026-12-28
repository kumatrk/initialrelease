<?php
/**
 * Opt-in cleanup: delete unique-per-click token aggregate rows.
 *
 * Values stay on clicks.extra_json. This only removes rows from
 * clicks_stats_by_token_daily / clicks_stats_by_token_hourly that should
 * never have been aggregated (clickid, fbclid, External ID, etc.).
 *
 * Dry-run by default. Pass --yes to delete.
 *
 *   php scripts/cleanup-unique-token-aggregates.php
 *   php scripts/cleanup-unique-token-aggregates.php --yes
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only.\n");
    exit(1);
}

require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/../config/config.php';

use SimpleKuma\Tracking\TokenAggregateSkip;

$apply = in_array('--yes', $argv, true);

$db = new mysqli(DB_HOST, DB_USER, DB_PASSWORD, DB_NAME);
if ($db->connect_error) {
    fwrite(STDERR, "DB connection failed.\n");
    exit(1);
}

$externalIds = [];
$ts = $db->query('SELECT tokens_json FROM traffic_sources');
if ($ts) {
    while ($row = $ts->fetch_assoc()) {
        foreach (TokenAggregateSkip::externalIdParamsFromTokens($row['tokens_json'] ?? null) as $param) {
            $externalIds[] = $param;
        }
    }
    $ts->free();
}
$externalIds = array_values(array_unique($externalIds));

$tables = ['clicks_stats_by_token_daily', 'clicks_stats_by_token_hourly'];
foreach ($tables as $table) {
    $exists = $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($table) . "'");
    if (!$exists || $exists->num_rows === 0) {
        echo "{$table}: table missing, skip\n";
        continue;
    }

    $params = [];
    $distinct = $db->query("SELECT DISTINCT token_param FROM {$table}");
    if ($distinct) {
        while ($row = $distinct->fetch_assoc()) {
            $param = (string) ($row['token_param'] ?? '');
            if ($param !== '' && TokenAggregateSkip::shouldSkip($param, $externalIds)) {
                $params[] = $param;
            }
        }
        $distinct->free();
    }

    if ($params === []) {
        echo "{$table}: no unique-per-click params\n";
        continue;
    }

    $placeholders = implode(',', array_fill(0, count($params), '?'));
    $types = str_repeat('s', count($params));
    $countStmt = $db->prepare("SELECT COUNT(*) FROM {$table} WHERE token_param IN ({$placeholders})");
    if (!$countStmt) {
        fwrite(STDERR, "{$table}: count prepare failed\n");
        exit(1);
    }
    $countStmt->bind_param($types, ...$params);
    $countStmt->execute();
    $countRow = $countStmt->get_result()->fetch_row();
    $count = (int) ($countRow[0] ?? 0);
    $countStmt->close();

    echo "{$table}: {$count} rows across " . count($params) . " unique params (" . implode(', ', $params) . ")\n";
    if (!$apply || $count === 0) {
        continue;
    }

    $deleted = 0;
    $del = $db->prepare("DELETE FROM {$table} WHERE token_param IN ({$placeholders}) LIMIT 5000");
    if (!$del) {
        fwrite(STDERR, "{$table}: delete prepare failed\n");
        exit(1);
    }
    $del->bind_param($types, ...$params);
    do {
        $del->execute();
        $batch = $del->affected_rows;
        $deleted += max(0, $batch);
    } while ($batch > 0);
    $del->close();
    echo "{$table}: deleted {$deleted}\n";
}

if (!$apply) {
    echo "Dry-run only. Re-run with --yes to delete these aggregate rows.\n";
}

$db->close();
