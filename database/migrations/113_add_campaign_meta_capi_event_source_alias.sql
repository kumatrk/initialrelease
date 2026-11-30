-- Optional Meta CAPI event_source_url alias domain (burnable / restricted-category workaround).
-- Safe to re-run.

SET @db := DATABASE();

SET @col_exists := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db
      AND TABLE_NAME = 'campaigns'
      AND COLUMN_NAME = 'meta_capi_use_event_source_alias'
);

SET @sql := IF(
    @col_exists = 0,
    'ALTER TABLE campaigns ADD COLUMN meta_capi_use_event_source_alias TINYINT(1) NOT NULL DEFAULT 0 COMMENT ''When 1, CAPI website events use meta_capi_event_source_url instead of offer/LP origin'' AFTER facebook_capi_integration_id',
    'SELECT 1'
);

PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

SET @col_exists := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = @db
      AND TABLE_NAME = 'campaigns'
      AND COLUMN_NAME = 'meta_capi_event_source_url'
);

SET @sql := IF(
    @col_exists = 0,
    'ALTER TABLE campaigns ADD COLUMN meta_capi_event_source_url VARCHAR(512) NULL DEFAULT NULL COMMENT ''Alias origin for CAPI event_source_url e.g. https://alias.example/'' AFTER meta_capi_use_event_source_alias',
    'SELECT 1'
);

PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
