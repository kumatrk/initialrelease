-- Honeycomb on-demand addon jobs (export/import, long-running utility work).
-- Not the hourly cost_sync path — polled via http_api and ticked by Honeycomb cron.

CREATE TABLE IF NOT EXISTS honeycomb_addon_jobs (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    addon_slug VARCHAR(64) NOT NULL,
    job_type VARCHAR(64) NOT NULL,
    status ENUM('pending', 'running', 'completed', 'failed', 'cancelled') NOT NULL DEFAULT 'pending',
    progress_pct TINYINT UNSIGNED NOT NULL DEFAULT 0,
    progress_message VARCHAR(512) NULL,
    payload_json LONGTEXT NULL COMMENT 'Input parameters (JSON)',
    result_json LONGTEXT NULL COMMENT 'Output / error details (JSON)',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    started_at DATETIME NULL,
    finished_at DATETIME NULL,
    PRIMARY KEY (id),
    KEY idx_honeycomb_jobs_status (status, updated_at),
    KEY idx_honeycomb_jobs_slug (addon_slug, status)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
