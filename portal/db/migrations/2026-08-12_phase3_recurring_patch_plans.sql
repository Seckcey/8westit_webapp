/*
  Milepost Phase 3: recurring patch-plan templates + bounded post-reboot verification.

  Recurring schedules are inert on creation (is_enabled=0). The existing one-minute
  patch_rollout.php cron expands a due schedule into an ordinary auditable patch_rollouts row.
  UNIQUE(schedule_id, scheduled_for) makes expansion idempotent across overlapping cron ticks.
*/

SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS patch_rollout_schedules (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id         INT UNSIGNED NOT NULL,
  name              VARCHAR(128) NOT NULL DEFAULT '',
  scope_type        ENUM('global','client','site','group','device') NOT NULL DEFAULT 'global',
  scope_id          INT UNSIGNED NULL,
  window_id         INT UNSIGNED NULL,
  ring_order        JSON NOT NULL,
  recurrence        ENUM('daily','weekly','monthly') NOT NULL DEFAULT 'monthly',
  at_time           TIME NOT NULL DEFAULT '03:00:00',
  dow               TINYINT UNSIGNED NULL,
  dom               TINYINT UNSIGNED NULL,
  advance_after_min INT UNSIGNED NOT NULL DEFAULT 1440,
  max_failure_pct   DECIMAL(5,2) NOT NULL DEFAULT 20.00,
  is_enabled        TINYINT(1) NOT NULL DEFAULT 0,
  enabled_at        DATETIME NULL,
  last_run_at       DATETIME NULL,
  created_by        INT UNSIGNED NULL,
  created_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_prsched_due (tenant_id, is_enabled, recurrence),
  CONSTRAINT fk_prsched_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
  CONSTRAINT fk_prsched_window FOREIGN KEY (window_id) REFERENCES maintenance_windows(id) ON DELETE SET NULL,
  CONSTRAINT fk_prsched_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

ALTER TABLE patch_rollouts
  ADD COLUMN schedule_id INT UNSIGNED NULL AFTER tenant_id,
  ADD COLUMN scheduled_for DATETIME NULL AFTER schedule_id,
  ADD UNIQUE KEY uq_prollout_schedule_slot (schedule_id, scheduled_for),
  ADD CONSTRAINT fk_prollout_schedule FOREIGN KEY (schedule_id)
    REFERENCES patch_rollout_schedules(id) ON DELETE SET NULL;

ALTER TABLE patch_rollout_targets
  ADD COLUMN reboot_scan_job_id INT UNSIGNED NULL AFTER reboot_job_id;
