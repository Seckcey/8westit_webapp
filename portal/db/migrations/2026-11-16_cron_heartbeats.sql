-- Operational, application-wide scheduler health; no agent or tenant data.
-- Additive only. Applying this file is a separately owned release operation.
SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS cron_heartbeats (
  job_name VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  expected_interval_s INT UNSIGNED NOT NULL,
  last_started_at DATETIME(6) NULL,
  last_finished_at DATETIME(6) NULL,
  last_exit ENUM('ok','error') NULL,
  last_error VARCHAR(160) NOT NULL DEFAULT '',
  host VARCHAR(128) NOT NULL DEFAULT '',
  updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
  PRIMARY KEY (job_name),
  CONSTRAINT chk_cron_heartbeats_interval CHECK (expected_interval_s > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
