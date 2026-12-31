-- Migration 119: campaign_id + ts + isp/connection_type/language covering indexes
-- Migration 118 added ts composites for country/device/os/browser, but ISP,
-- Connection Type, and Browser Language still forced campaign+dim indexes that
-- omit ts. A date-range Breakdown then walked every historical click for the
-- campaign (KPI cards stayed on summary). These composites keep COUNT(*) on
-- the selected window. Idempotent — safe on Upgrade Now / re-run.
-- If a column is missing (pre-091), skip that index; Breakdown falls back to
-- idx_campaign_ts.

SET @db := DATABASE();

SET @have_isp := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'clicks' AND COLUMN_NAME = 'isp');
SET @exists := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'clicks' AND INDEX_NAME = 'idx_clicks_campaign_ts_isp');
SET @sql := IF(@have_isp > 0 AND @exists = 0, 'CREATE INDEX idx_clicks_campaign_ts_isp ON clicks (campaign_id, ts, isp)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @have_conn := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'clicks' AND COLUMN_NAME = 'connection_type');
SET @exists := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'clicks' AND INDEX_NAME = 'idx_clicks_campaign_ts_connection_type');
SET @sql := IF(@have_conn > 0 AND @exists = 0, 'CREATE INDEX idx_clicks_campaign_ts_connection_type ON clicks (campaign_id, ts, connection_type)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @have_lang := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'clicks' AND COLUMN_NAME = 'language');
SET @exists := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'clicks' AND INDEX_NAME = 'idx_clicks_campaign_ts_language');
SET @sql := IF(@have_lang > 0 AND @exists = 0, 'CREATE INDEX idx_clicks_campaign_ts_language ON clicks (campaign_id, ts, language)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
