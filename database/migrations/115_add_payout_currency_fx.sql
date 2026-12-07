-- 37.1 — Offer payout currency + book-time USD normalization on conversions.
-- Additive only. NULL payout_currency / NULL revenue_usd = legacy USD-comparable behavior.

SET @db := DATABASE();

SET @col_exists := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db
      AND TABLE_NAME = 'offers'
      AND COLUMN_NAME = 'payout_currency'
);

SET @sql := IF(
    @col_exists = 0,
    'ALTER TABLE offers ADD COLUMN payout_currency CHAR(3) NULL DEFAULT NULL COMMENT ''ISO currency for payout_value; NULL/USD = legacy''',
    'SELECT 1'
);

PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @col_exists := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db
      AND TABLE_NAME = 'offers'
      AND COLUMN_NAME = 'fx_rate_to_usd'
);

SET @sql := IF(
    @col_exists = 0,
    'ALTER TABLE offers ADD COLUMN fx_rate_to_usd DECIMAL(18,8) NULL DEFAULT NULL COMMENT ''Manual units of USD per 1 unit of payout_currency; booked onto conversions at write''',
    'SELECT 1'
);

PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @col_exists := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db
      AND TABLE_NAME = 'conversions'
      AND COLUMN_NAME = 'fx_rate_to_usd'
);

SET @sql := IF(
    @col_exists = 0,
    'ALTER TABLE conversions ADD COLUMN fx_rate_to_usd DECIMAL(18,8) NULL DEFAULT NULL COMMENT ''USD per 1 native unit at booking time; never rewrite historical rows''',
    'SELECT 1'
);

PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @col_exists := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db
      AND TABLE_NAME = 'conversions'
      AND COLUMN_NAME = 'revenue_usd'
);

SET @sql := IF(
    @col_exists = 0,
    'ALTER TABLE conversions ADD COLUMN revenue_usd DECIMAL(12,6) NULL DEFAULT NULL COMMENT ''COALESCE(payout,value) converted to USD at booking; stats prefer this''',
    'SELECT 1'
);

PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
