-- Auto-append offer URL suffix: network default + per-offer override.
-- Safe to re-run. Existing offers/networks stay valid (suffix NULL = no suffix).

SET @db := DATABASE();

SET @col_exists := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db
      AND TABLE_NAME = 'networks'
      AND COLUMN_NAME = 'url_suffix'
);

SET @sql := IF(
    @col_exists = 0,
    'ALTER TABLE networks ADD COLUMN url_suffix VARCHAR(2048) NULL DEFAULT NULL COMMENT ''Default suffix auto-appended to every offer URL from this network, e.g. &subid={click_id}''',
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
      AND COLUMN_NAME = 'url_suffix'
);

SET @sql := IF(
    @col_exists = 0,
    'ALTER TABLE offers ADD COLUMN url_suffix VARCHAR(2048) NULL DEFAULT NULL COMMENT ''Per-offer suffix auto-appended at redirect time; when empty the network default applies''',
    'SELECT 1'
);

PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
