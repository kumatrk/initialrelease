<?php

declare(strict_types=1);

namespace SimpleKuma\Tracking;

use mysqli;
use RuntimeException;
use SimpleKuma\Database\SchemaProbe;

/**
 * Shared currency→USD cache + optional sync onto non-manual offers.
 */
final class FxRateService
{
    private mysqli $db;
    private FxRateClient $client;

    public function __construct(mysqli $db, ?FxRateClient $client = null)
    {
        $this->db = $db;
        $this->client = $client ?? new FxRateClient();
    }

    public function tableExists(): bool
    {
        return SchemaProbe::tableExists($this->db, 'currency_fx_rates');
    }

    /**
     * Refresh cache for common (or provided) currencies. Returns updated map.
     *
     * @param list<string>|null $currencies
     * @return array{date: string, rates: array<string, float>, synced_offers: int}
     */
    public function refresh(?array $currencies = null, bool $syncAutoOffers = true): array
    {
        if (!$this->tableExists()) {
            throw new RuntimeException('currency_fx_rates table missing. Run migrations.');
        }

        $list = $currencies ?? ConversionRevenue::COMMON_CURRENCIES;
        $fetched = $this->client->fetchRatesToUsd($list);
        $now = gmdate('Y-m-d H:i:s');

        $stmt = $this->db->prepare(
            'INSERT INTO currency_fx_rates (currency, rate_to_usd, provider, fetched_at)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE rate_to_usd = VALUES(rate_to_usd),
                                     provider = VALUES(provider),
                                     fetched_at = VALUES(fetched_at)'
        );
        if (!$stmt) {
            throw new RuntimeException('Failed to prepare FX upsert.');
        }

        $provider = 'frankfurter';
        foreach ($fetched['rates'] as $currency => $rate) {
            $cur = (string) $currency;
            $rateF = (float) $rate;
            $stmt->bind_param('sdss', $cur, $rateF, $provider, $now);
            $stmt->execute();
        }
        $stmt->close();

        $synced = 0;
        if ($syncAutoOffers) {
            $synced = $this->syncAutoOffers();
        }

        return [
            'date' => $fetched['date'],
            'rates' => $fetched['rates'],
            'synced_offers' => $synced,
        ];
    }

    public function getCachedRateToUsd(string $currency): ?float
    {
        $currency = ConversionRevenue::normalizeCurrency($currency);
        if ($currency === null || ConversionRevenue::isUsd($currency) || !$this->tableExists()) {
            return ConversionRevenue::isUsd($currency) ? 1.0 : null;
        }
        $stmt = $this->db->prepare(
            'SELECT rate_to_usd FROM currency_fx_rates WHERE currency = ? LIMIT 1'
        );
        if (!$stmt) {
            return null;
        }
        $stmt->bind_param('s', $currency);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) {
            return null;
        }
        $rate = (float) $row['rate_to_usd'];

        return $rate > 0 ? $rate : null;
    }

    /**
     * Update offers that are non-USD and not manually locked.
     */
    public function syncAutoOffers(): int
    {
        if (
            !SchemaProbe::columnExists($this->db, 'offers', 'fx_rate_to_usd')
            || !SchemaProbe::columnExists($this->db, 'offers', 'payout_currency')
            || !$this->tableExists()
        ) {
            return 0;
        }

        $hasManual = SchemaProbe::columnExists($this->db, 'offers', 'fx_rate_manual');
        $manualPred = $hasManual ? 'AND COALESCE(o.fx_rate_manual, 0) = 0' : '';

        $sql = "
            UPDATE offers o
            INNER JOIN currency_fx_rates r ON r.currency = UPPER(o.payout_currency)
            SET o.fx_rate_to_usd = r.rate_to_usd
            WHERE o.payout_currency IS NOT NULL
              AND UPPER(o.payout_currency) <> 'USD'
              AND r.rate_to_usd > 0
              {$manualPred}
        ";
        if (!$this->db->query($sql)) {
            return 0;
        }

        return (int) $this->db->affected_rows;
    }
}
