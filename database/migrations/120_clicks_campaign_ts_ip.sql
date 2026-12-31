-- Migration 120: campaign_id + ts + ip covering index for IP Breakdown
-- IP GROUP BY on idx_campaign_ts forces a fat row lookup per click (~20s / 100k
-- Last 7). The ts composite keeps COUNT(*) on the selected window. Idempotent —
-- safe on Upgrade Now / re-run. If ip is missing, skip; Breakdown falls back
-- to idx_campaign_ts.

SET @db := DATABASE();

SET @have_ip := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'clicks' AND COLUMN_NAME = 'ip');
SET @exists := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'clicks' AND INDEX_NAME = 'idx_clicks_campaign_ts_ip');
SET @sql := IF(@have_ip > 0 AND @exists = 0, 'CREATE INDEX idx_clicks_campaign_ts_ip ON clicks (campaign_id, ts, ip)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
