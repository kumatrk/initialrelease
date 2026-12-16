-- Migration 118: campaign_id + ts + tracker-dim covering indexes for Hermes Breakdown
-- Lean GROUP BY country/device/os/… on idx_campaign_ts alone forces fat row lookups
-- (~8s / 75k) because the dim column is not in the index. These composites keep
-- COUNT(*) index-only (same pattern as idx_clicks_campaign_ts_offer).
-- Idempotent — safe on Upgrade Now / re-run.

SET @db := DATABASE();

-- Helper pattern repeated per index
SET @exists := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'clicks' AND INDEX_NAME = 'idx_clicks_campaign_ts_country');
SET @sql := IF(@exists = 0, 'CREATE INDEX idx_clicks_campaign_ts_country ON clicks (campaign_id, ts, country)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @exists := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'clicks' AND INDEX_NAME = 'idx_clicks_campaign_ts_region');
SET @sql := IF(@exists = 0, 'CREATE INDEX idx_clicks_campaign_ts_region ON clicks (campaign_id, ts, region)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @exists := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'clicks' AND INDEX_NAME = 'idx_clicks_campaign_ts_city');
SET @sql := IF(@exists = 0, 'CREATE INDEX idx_clicks_campaign_ts_city ON clicks (campaign_id, ts, city)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @exists := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'clicks' AND INDEX_NAME = 'idx_clicks_campaign_ts_device');
SET @sql := IF(@exists = 0, 'CREATE INDEX idx_clicks_campaign_ts_device ON clicks (campaign_id, ts, device)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @exists := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'clicks' AND INDEX_NAME = 'idx_clicks_campaign_ts_device_brand');
SET @sql := IF(@exists = 0, 'CREATE INDEX idx_clicks_campaign_ts_device_brand ON clicks (campaign_id, ts, device_brand)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @exists := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'clicks' AND INDEX_NAME = 'idx_clicks_campaign_ts_device_model');
SET @sql := IF(@exists = 0, 'CREATE INDEX idx_clicks_campaign_ts_device_model ON clicks (campaign_id, ts, device_model)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @exists := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'clicks' AND INDEX_NAME = 'idx_clicks_campaign_ts_os');
SET @sql := IF(@exists = 0, 'CREATE INDEX idx_clicks_campaign_ts_os ON clicks (campaign_id, ts, os)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @exists := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'clicks' AND INDEX_NAME = 'idx_clicks_campaign_ts_os_version');
SET @sql := IF(@exists = 0, 'CREATE INDEX idx_clicks_campaign_ts_os_version ON clicks (campaign_id, ts, os_version)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @exists := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'clicks' AND INDEX_NAME = 'idx_clicks_campaign_ts_browser');
SET @sql := IF(@exists = 0, 'CREATE INDEX idx_clicks_campaign_ts_browser ON clicks (campaign_id, ts, browser)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @exists := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'clicks' AND INDEX_NAME = 'idx_clicks_campaign_ts_browser_version');
SET @sql := IF(@exists = 0, 'CREATE INDEX idx_clicks_campaign_ts_browser_version ON clicks (campaign_id, ts, browser_version)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @exists := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'clicks' AND INDEX_NAME = 'idx_clicks_campaign_ts_ad_id');
SET @sql := IF(@exists = 0, 'CREATE INDEX idx_clicks_campaign_ts_ad_id ON clicks (campaign_id, ts, ad_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;

SET @exists := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'clicks' AND INDEX_NAME = 'idx_clicks_campaign_ts_adset_id');
SET @sql := IF(@exists = 0, 'CREATE INDEX idx_clicks_campaign_ts_adset_id ON clicks (campaign_id, ts, adset_id)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
