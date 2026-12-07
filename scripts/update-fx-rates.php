<?php
/**
 * Refresh shared currency→USD rates (Frankfurter / ECB reference) and sync
 * non-manual offer rates.
 *
 * Privacy: outbound request sends only currency codes to api.frankfurter.dev —
 * no install URL, no SimpleKuma User-Agent, no offer/campaign data.
 *
 * Production cron (recommended daily):
 *   20 6 * * * /usr/bin/php /path/to/simplekuma/scripts/update-fx-rates.php >> /var/log/simplekuma-fx-rates.log 2>&1
 *
 * Run: C:\xampp\php\php.exe scripts/update-fx-rates.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';
\SimpleKuma\Cron\CliOnly::assertOrExit();
require_once __DIR__ . '/../config/config.php';

use SimpleKuma\Tracking\FxRateService;

$db = new mysqli(DB_HOST, DB_USER, DB_PASSWORD, DB_NAME);
if ($db->connect_error) {
    fwrite(STDERR, 'DB connect failed' . PHP_EOL);
    exit(1);
}

try {
    $service = new FxRateService($db);
    $result = $service->refresh(null, true);
    echo 'OK FX refresh date=' . $result['date']
        . ' currencies=' . count($result['rates'])
        . ' synced_offers=' . $result['synced_offers']
        . PHP_EOL;
    foreach ($result['rates'] as $code => $rate) {
        echo "  {$code} => {$rate}\n";
    }
    exit(0);
} catch (Throwable $e) {
    // CLI log can include message; still avoid dumping request URLs with tokens (none used).
    fwrite(STDERR, 'FX refresh failed: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
