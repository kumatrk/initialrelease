-- Migration 121: campaign_id + ts + traffic_source covering index for Dashboard auto-detect
-- Auto-detect traffic-source rows used COUNT(DISTINCT) + conversionsAggJoin and
-- GROUP BY traffic_source_id on idx_campaign_ts. That fat lookup trips
-- max_statement_time on a 100k Last 7 campaign. This cover keeps COUNT/SUM
-- (views, lp, cost) on the selected window. Idempotent — safe on Upgrade Now.
-- If traffic_source_id is missing, skip; Dashboard then omits the per-source rows
-- rather than running the old timeout query.

SET @db := DATABASE();

SET @have_tsrc := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'clicks' AND COLUMN_NAME = 'traffic_source_id');
SET @have_lp := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'clicks' AND COLUMN_NAME = 'lp_click');
SET @have_lpid := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'clicks' AND COLUMN_NAME = 'landing_page_id');
SET @have_cost := (SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'clicks' AND COLUMN_NAME = 'cost');
SET @exists := (SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = @db AND TABLE_NAME = 'clicks' AND INDEX_NAME = 'idx_clicks_campaign_ts_traffic_source_cover');
SET @sql := IF(@have_tsrc > 0 AND @have_lp > 0 AND @have_lpid > 0 AND @have_cost > 0 AND @exists = 0, 'CREATE INDEX idx_clicks_campaign_ts_traffic_source_cover ON clicks (campaign_id, ts, traffic_source_id, lp_click, landing_page_id, cost)', 'SELECT 1');
PREPARE stmt FROM @sql; EXECUTE stmt; DEALLOCATE PREPARE stmt;
