/* Milepost Phase 7.3 recurring SNMP device-health foundation (2026-08-14).

   This additive migration stores generation-fenced polling evidence, the exact devices and
   addresses assigned to each run, one latest health row per device, a closed set of raw health
   metrics, and hour/day rollups. It creates no profile, target, schedule, sample, rollup, or
   enabled state. Runtime polling remains separately protected by the global polling flag and
   existing per-profile and per-collector activation gates.

   Every table carries a direct tenant_id. Failure values are intentionally limited to the four
   safe diagnostic categories already accepted by the collector protocol. There is no packet,
   credential, community, authentication report, or vendor payload storage in this schema.

   MySQL 8 compatible. Constraint identifiers are globally unique. Block comments only.

   AUTHORIZATION: this artifact is not authorization to apply it. Production application requires
   the protected migration mechanism, an exact target SHA, a verified backup, and founder action. */

SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS network_poll_runs (
  id                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id            INT UNSIGNED NOT NULL,
  profile_id           INT UNSIGNED NOT NULL,
  collector_agent_id   INT UNSIGNED NOT NULL,
  lease_generation     BIGINT UNSIGNED NOT NULL,
  run_status           ENUM('queued','running','completed','partial','failed','cancelled') NOT NULL DEFAULT 'queued',
  failure_code         ENUM('','timeout','auth_report_rejected','transport_error','protocol_error') NOT NULL DEFAULT '',
  targets_attempted    SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  targets_reachable    SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  targets_failed       SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  is_truncated         TINYINT(1) NOT NULL DEFAULT 0,
  scheduled_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  started_at           DATETIME NULL,
  finished_at          DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_netpollrun_tenant_id (tenant_id, id),
  UNIQUE KEY uq_netpollrun_generation (tenant_id, profile_id, lease_generation),
  KEY idx_netpollrun_profile_time (tenant_id, profile_id, scheduled_at),
  KEY idx_netpollrun_status (tenant_id, run_status, scheduled_at),
  KEY idx_netpollrun_retention (tenant_id, run_status, finished_at, id),
  KEY fk_netpollrun_agent (collector_agent_id),
  CONSTRAINT ck_netpollrun_generation CHECK (lease_generation >= 1),
  CONSTRAINT ck_netpollrun_counts CHECK (
    targets_attempted <= 128
    AND targets_reachable <= targets_attempted
    AND targets_failed <= targets_attempted
    AND targets_reachable + targets_failed = targets_attempted
    AND is_truncated IN (0,1)
  ),
  CONSTRAINT ck_netpollrun_status CHECK (
    (run_status = 'queued' AND failure_code = '' AND targets_attempted = 0
      AND is_truncated = 0 AND started_at IS NULL AND finished_at IS NULL)
    OR
    (run_status = 'running' AND failure_code = '' AND started_at IS NOT NULL
      AND targets_attempted = 0 AND is_truncated = 0 AND finished_at IS NULL)
    OR
    (run_status = 'completed' AND failure_code = '' AND targets_attempted >= 1
      AND targets_reachable = targets_attempted AND targets_failed = 0 AND is_truncated = 0
      AND started_at IS NOT NULL AND finished_at IS NOT NULL)
    OR
    (run_status = 'partial' AND failure_code = '' AND targets_attempted >= 1
      AND (targets_reachable > 0 OR is_truncated = 1)
      AND (targets_failed > 0 OR is_truncated = 1)
      AND started_at IS NOT NULL AND finished_at IS NOT NULL)
    OR
    (run_status = 'failed' AND failure_code <> '' AND targets_attempted >= 1
      AND targets_reachable = 0 AND targets_failed = targets_attempted AND is_truncated = 0
      AND started_at IS NOT NULL AND finished_at IS NOT NULL)
    OR
    (run_status = 'cancelled' AND failure_code = '' AND targets_attempted = 0
      AND is_truncated = 0 AND finished_at IS NOT NULL)
  ),
  CONSTRAINT ck_netpollrun_times CHECK (
    (started_at IS NULL OR started_at >= scheduled_at)
    AND (finished_at IS NULL OR started_at IS NULL OR finished_at >= started_at)
  ),
  CONSTRAINT fk_netpollrun_tenant FOREIGN KEY (tenant_id)
    REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_netpollrun_profile FOREIGN KEY (tenant_id, profile_id)
    REFERENCES network_scan_profiles(tenant_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_netpollrun_agent FOREIGN KEY (collector_agent_id)
    REFERENCES agents(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS network_poll_run_targets (
  tenant_id            INT UNSIGNED NOT NULL,
  poll_run_id          BIGINT UNSIGNED NOT NULL,
  device_id            BIGINT UNSIGNED NOT NULL,
  target_ordinal       TINYINT UNSIGNED NOT NULL,
  ip_address           VARCHAR(45) NOT NULL,
  target_status        ENUM('pending','reachable','failed') NOT NULL DEFAULT 'pending',
  failure_code         ENUM('','timeout','auth_report_rejected','transport_error','protocol_error') NOT NULL DEFAULT '',
  sys_uptime_ticks     BIGINT UNSIGNED NULL,
  response_ms          INT UNSIGNED NULL,
  assigned_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  sampled_at           DATETIME NULL,
  PRIMARY KEY (tenant_id, poll_run_id, device_id),
  UNIQUE KEY uq_netpolltarget_ordinal (tenant_id, poll_run_id, target_ordinal),
  UNIQUE KEY uq_netpolltarget_ip (tenant_id, poll_run_id, ip_address),
  KEY fk_netpolltarget_device (tenant_id, device_id),
  CONSTRAINT ck_netpolltarget_ordinal CHECK (target_ordinal BETWEEN 1 AND 128),
  CONSTRAINT ck_netpolltarget_metrics CHECK (
    (sys_uptime_ticks IS NULL OR sys_uptime_ticks <= 4294967295)
    AND (response_ms IS NULL OR response_ms <= 60000)
  ),
  CONSTRAINT ck_netpolltarget_status CHECK (
    (target_status = 'pending' AND failure_code = '' AND sys_uptime_ticks IS NULL
      AND response_ms IS NULL AND sampled_at IS NULL)
    OR
    (target_status = 'reachable' AND failure_code = '' AND sys_uptime_ticks IS NOT NULL
      AND response_ms IS NOT NULL AND sampled_at IS NOT NULL)
    OR
    (target_status = 'failed' AND failure_code <> '' AND sys_uptime_ticks IS NULL
      AND response_ms IS NULL AND sampled_at IS NOT NULL)
  ),
  CONSTRAINT ck_netpolltarget_time CHECK (sampled_at IS NULL OR sampled_at >= assigned_at),
  CONSTRAINT fk_netpolltarget_tenant FOREIGN KEY (tenant_id)
    REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_netpolltarget_run FOREIGN KEY (tenant_id, poll_run_id)
    REFERENCES network_poll_runs(tenant_id, id) ON DELETE CASCADE,
  CONSTRAINT fk_netpolltarget_device FOREIGN KEY (tenant_id, device_id)
    REFERENCES network_devices(tenant_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS network_device_poll_state (
  tenant_id            INT UNSIGNED NOT NULL,
  device_id            BIGINT UNSIGNED NOT NULL,
  profile_id           INT UNSIGNED NOT NULL,
  last_poll_run_id     BIGINT UNSIGNED NULL,
  current_status       ENUM('never','reachable','degraded','unreachable') NOT NULL DEFAULT 'never',
  last_failure_code    ENUM('none','timeout','auth_report_rejected','transport_error','protocol_error') NOT NULL DEFAULT 'none',
  consecutive_failures INT UNSIGNED NOT NULL DEFAULT 0,
  last_attempt_at      DATETIME NULL,
  last_success_at      DATETIME NULL,
  last_failure_at      DATETIME NULL,
  next_poll_at         DATETIME NULL,
  sys_uptime_ticks     BIGINT UNSIGNED NULL,
  response_ms          INT UNSIGNED NULL,
  updated_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (tenant_id, device_id),
  KEY idx_netpollstate_due (tenant_id, profile_id, next_poll_at, current_status),
  KEY fk_netpollstate_run (tenant_id, last_poll_run_id),
  CONSTRAINT ck_netpollstate_metrics CHECK (
    (sys_uptime_ticks IS NULL OR sys_uptime_ticks <= 4294967295)
    AND (response_ms IS NULL OR response_ms <= 60000)
  ),
  CONSTRAINT ck_netpollstate_status CHECK (
    (current_status = 'never' AND last_failure_code = 'none' AND consecutive_failures = 0
      AND last_poll_run_id IS NULL AND last_attempt_at IS NULL
      AND last_success_at IS NULL AND last_failure_at IS NULL
      AND next_poll_at IS NULL AND sys_uptime_ticks IS NULL AND response_ms IS NULL)
    OR
    (current_status = 'reachable' AND last_failure_code = 'none' AND consecutive_failures = 0
      AND last_poll_run_id IS NOT NULL AND last_attempt_at IS NOT NULL
      AND last_success_at IS NOT NULL AND next_poll_at IS NOT NULL
      AND sys_uptime_ticks IS NOT NULL AND response_ms IS NOT NULL)
    OR
    (current_status = 'degraded' AND last_failure_code <> 'none'
      AND consecutive_failures BETWEEN 1 AND 2 AND last_poll_run_id IS NOT NULL
      AND last_attempt_at IS NOT NULL AND last_failure_at IS NOT NULL AND next_poll_at IS NOT NULL)
    OR
    (current_status = 'unreachable' AND last_failure_code <> 'none'
      AND consecutive_failures >= 3 AND last_poll_run_id IS NOT NULL
      AND last_attempt_at IS NOT NULL AND last_failure_at IS NOT NULL AND next_poll_at IS NOT NULL)
  ),
  CONSTRAINT ck_netpollstate_times CHECK (
    (last_success_at IS NULL OR last_success_at <= last_attempt_at)
    AND (last_failure_at IS NULL OR last_failure_at <= last_attempt_at)
    AND (next_poll_at IS NULL OR last_attempt_at IS NULL OR next_poll_at >= last_attempt_at)
  ),
  CONSTRAINT fk_netpollstate_tenant FOREIGN KEY (tenant_id)
    REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_netpollstate_device FOREIGN KEY (tenant_id, device_id)
    REFERENCES network_devices(tenant_id, id) ON DELETE CASCADE,
  CONSTRAINT fk_netpollstate_profile FOREIGN KEY (tenant_id, profile_id)
    REFERENCES network_scan_profiles(tenant_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_netpollstate_run FOREIGN KEY (tenant_id, last_poll_run_id)
    REFERENCES network_poll_runs(tenant_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS network_device_metric_samples (
  id                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id            INT UNSIGNED NOT NULL,
  poll_run_id          BIGINT UNSIGNED NOT NULL,
  device_id            BIGINT UNSIGNED NOT NULL,
  metric_key           ENUM('reachability','sys_uptime_ticks','response_ms') NOT NULL,
  metric_value         BIGINT UNSIGNED NOT NULL,
  observed_at          DATETIME NOT NULL,
  recorded_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_netmetricsample_run_metric (tenant_id, device_id, poll_run_id, metric_key),
  KEY idx_netmetricsample_device_time (tenant_id, device_id, metric_key, observed_at),
  KEY idx_netmetricsample_prune (tenant_id, observed_at, id),
  KEY fk_netmetricsample_target (tenant_id, poll_run_id, device_id),
  CONSTRAINT ck_netmetricsample_value CHECK (
    (metric_key = 'reachability' AND metric_value <= 1)
    OR (metric_key = 'sys_uptime_ticks' AND metric_value <= 4294967295)
    OR (metric_key = 'response_ms' AND metric_value <= 60000)
  ),
  CONSTRAINT fk_netmetricsample_tenant FOREIGN KEY (tenant_id)
    REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_netmetricsample_target FOREIGN KEY (tenant_id, poll_run_id, device_id)
    REFERENCES network_poll_run_targets(tenant_id, poll_run_id, device_id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS network_device_metric_rollups (
  tenant_id            INT UNSIGNED NOT NULL,
  device_id            BIGINT UNSIGNED NOT NULL,
  bucket_kind          ENUM('hour','day') NOT NULL,
  bucket_start         DATETIME NOT NULL,
  metric_key           ENUM('reachability','sys_uptime_ticks','response_ms') NOT NULL,
  sample_count         INT UNSIGNED NOT NULL,
  minimum_value        BIGINT UNSIGNED NOT NULL,
  maximum_value        BIGINT UNSIGNED NOT NULL,
  value_sum            DECIMAL(30,0) UNSIGNED NOT NULL,
  average_value        DECIMAL(24,4) UNSIGNED NOT NULL,
  first_observed_at    DATETIME NOT NULL,
  last_observed_at     DATETIME NOT NULL,
  updated_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (tenant_id, device_id, bucket_kind, bucket_start, metric_key),
  KEY idx_netmetricrollup_bucket (tenant_id, bucket_kind, bucket_start, metric_key),
  CONSTRAINT ck_netmetricrollup_count CHECK (sample_count BETWEEN 1 AND 100000),
  CONSTRAINT ck_netmetricrollup_values CHECK (
    minimum_value <= maximum_value
    AND average_value >= minimum_value AND average_value <= maximum_value
    AND value_sum >= minimum_value * sample_count
    AND value_sum <= maximum_value * sample_count
    AND ((metric_key = 'reachability' AND maximum_value <= 1)
      OR (metric_key = 'sys_uptime_ticks' AND maximum_value <= 4294967295)
      OR (metric_key = 'response_ms' AND maximum_value <= 60000))
  ),
  CONSTRAINT ck_netmetricrollup_bucket CHECK (
    MINUTE(bucket_start) = 0 AND SECOND(bucket_start) = 0
    AND (bucket_kind = 'hour' OR HOUR(bucket_start) = 0)
  ),
  CONSTRAINT ck_netmetricrollup_times CHECK (
    first_observed_at <= last_observed_at
    AND first_observed_at >= bucket_start
    AND ((bucket_kind = 'hour' AND last_observed_at < bucket_start + INTERVAL 1 HOUR)
      OR (bucket_kind = 'day' AND last_observed_at < bucket_start + INTERVAL 1 DAY))
  ),
  CONSTRAINT fk_netmetricrollup_tenant FOREIGN KEY (tenant_id)
    REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_netmetricrollup_device FOREIGN KEY (tenant_id, device_id)
    REFERENCES network_devices(tenant_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
