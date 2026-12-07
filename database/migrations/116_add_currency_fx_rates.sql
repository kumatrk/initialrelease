-- 37.1 follow-up — shared FX rates cache + per-offer manual lock.
-- Additive. Auto-refresh never overwrites offers.fx_rate_manual = 1.

SET @db := DATABASE();

CREATE TABLE IF NOT EXISTS currency_fx_rates (
    currency CHAR(3) NOT NULL,
    rate_to_usd DECIMAL(18,8) NOT NULL,
    provider VARCHAR(32) NOT NULL DEFAULT 'frankfurter',
    fetched_at DATETIME NOT NULL,
    PRIMARY KEY (currency)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @col_exists := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db
      AND TABLE_NAME = 'offers'
      AND COLUMN_NAME = 'fx_rate_manual'
);

SET @sql := IF(
    @col_exists = 0,
    'ALTER TABLE offers ADD COLUMN fx_rate_manual TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''1 = operator locked rate; cron/auto sync skips''',
    'SELECT 1'
);

PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
