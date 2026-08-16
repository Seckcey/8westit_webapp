/*
  Milepost Phase 7.3 — bounded per-interface reliability history.

  This protected migration is inert: it creates two empty, directly tenant-owned tables and does
  not enable polling, change an existing row, or schedule maintenance. A completed, fenced
  interface run may append one immutable sample per reported interface. Failed, cancelled, stale,
  or incomplete reports append nothing. Hour/day aggregates are built only by the separately
  operated CLI maintenance command.
*/

SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS network_interface_metric_samples (
  id                              BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id                       INT UNSIGNED NOT NULL,
  device_id                       BIGINT UNSIGNED NOT NULL,
  if_index                        INT UNSIGNED NOT NULL,
  interface_run_id                BIGINT UNSIGNED NOT NULL,
  observed_at                     DATETIME NOT NULL,
  sys_uptime_ticks                BIGINT UNSIGNED NOT NULL,
  counter_discontinuity_ticks     BIGINT UNSIGNED NULL,
  in_octets                       DECIMAL(20,0) UNSIGNED NULL,
  out_octets                      DECIMAL(20,0) UNSIGNED NULL,
  in_discards                     BIGINT UNSIGNED NULL,
  in_errors                       BIGINT UNSIGNED NULL,
  out_discards                    BIGINT UNSIGNED NULL,
  out_errors                      BIGINT UNSIGNED NULL,
  traffic_state                   ENUM('learning','current','reset','unavailable') NOT NULL,
  in_bps                          DECIMAL(30,4) UNSIGNED NULL,
  out_bps                         DECIMAL(30,4) UNSIGNED NULL,
  reliability_state               ENUM('learning','current','reset','unavailable') NOT NULL,
  in_discards_per_sec             DECIMAL(30,6) UNSIGNED NULL,
  in_errors_per_sec               DECIMAL(30,6) UNSIGNED NULL,
  out_discards_per_sec            DECIMAL(30,6) UNSIGNED NULL,
  out_errors_per_sec              DECIMAL(30,6) UNSIGNED NULL,
  recorded_at                     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_netifmetricsample_run_interface
    (tenant_id, device_id, interface_run_id, if_index),
  UNIQUE KEY uq_netifmetricsample_tenant_id (tenant_id, id),
  KEY idx_netifmetricsample_series
    (tenant_id, device_id, if_index, observed_at, id),
  KEY idx_netifmetricsample_prune (tenant_id, observed_at, id),
  KEY fk_netifmetricsample_run (tenant_id, device_id, interface_run_id),
  CONSTRAINT ck_netifmetricsample_identity CHECK (
    if_index BETWEEN 1 AND 2147483647
  ),
  CONSTRAINT ck_netifmetricsample_counters CHECK (
    sys_uptime_ticks <= 4294967295
    AND (counter_discontinuity_ticks IS NULL OR counter_discontinuity_ticks <= 4294967295)
    AND (in_octets IS NULL OR in_octets <= 18446744073709551615)
    AND (out_octets IS NULL OR out_octets <= 18446744073709551615)
    AND (in_discards IS NULL OR in_discards <= 4294967295)
    AND (in_errors IS NULL OR in_errors <= 4294967295)
    AND (out_discards IS NULL OR out_discards <= 4294967295)
    AND (out_errors IS NULL OR out_errors <= 4294967295)
  ),
  CONSTRAINT ck_netifmetricsample_traffic CHECK (
    (traffic_state = 'current'
      AND in_octets IS NOT NULL AND out_octets IS NOT NULL
      AND counter_discontinuity_ticks IS NOT NULL
      AND in_bps IS NOT NULL AND out_bps IS NOT NULL)
    OR
    (traffic_state IN ('learning','reset')
      AND in_octets IS NOT NULL AND out_octets IS NOT NULL
      AND counter_discontinuity_ticks IS NOT NULL
      AND in_bps IS NULL AND out_bps IS NULL)
    OR
    (traffic_state = 'unavailable' AND in_bps IS NULL AND out_bps IS NULL)
  ),
  CONSTRAINT ck_netifmetricsample_reliability CHECK (
    (reliability_state = 'current'
      AND counter_discontinuity_ticks IS NOT NULL
      AND in_discards IS NOT NULL AND in_errors IS NOT NULL
      AND out_discards IS NOT NULL AND out_errors IS NOT NULL
      AND in_discards_per_sec IS NOT NULL AND in_errors_per_sec IS NOT NULL
      AND out_discards_per_sec IS NOT NULL AND out_errors_per_sec IS NOT NULL)
    OR
    (reliability_state IN ('learning','reset')
      AND counter_discontinuity_ticks IS NOT NULL
      AND in_discards IS NOT NULL AND in_errors IS NOT NULL
      AND out_discards IS NOT NULL AND out_errors IS NOT NULL
      AND in_discards_per_sec IS NULL AND in_errors_per_sec IS NULL
      AND out_discards_per_sec IS NULL AND out_errors_per_sec IS NULL)
    OR
    (reliability_state = 'unavailable'
      AND in_discards_per_sec IS NULL AND in_errors_per_sec IS NULL
      AND out_discards_per_sec IS NULL AND out_errors_per_sec IS NULL)
  ),
  CONSTRAINT fk_netifmetricsample_tenant FOREIGN KEY (tenant_id)
    REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_netifmetricsample_device FOREIGN KEY (tenant_id, device_id)
    REFERENCES network_devices(tenant_id, id) ON DELETE CASCADE,
  CONSTRAINT fk_netifmetricsample_run FOREIGN KEY (tenant_id, device_id, interface_run_id)
    REFERENCES network_interface_runs(tenant_id, device_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS network_interface_metric_rollups (
  tenant_id                        INT UNSIGNED NOT NULL,
  device_id                        BIGINT UNSIGNED NOT NULL,
  if_index                         INT UNSIGNED NOT NULL,
  bucket_kind                      ENUM('hour','day') NOT NULL,
  bucket_start                     DATETIME NOT NULL,
  metric_key                       ENUM('in_bps','out_bps','in_discards_per_sec',
                                        'in_errors_per_sec','out_discards_per_sec',
                                        'out_errors_per_sec') NOT NULL,
  sample_count                     INT UNSIGNED NOT NULL,
  minimum_value                    DECIMAL(30,6) UNSIGNED NOT NULL,
  maximum_value                    DECIMAL(30,6) UNSIGNED NOT NULL,
  value_sum                        DECIMAL(40,6) UNSIGNED NOT NULL,
  average_value                    DECIMAL(30,6) UNSIGNED NOT NULL,
  first_observed_at                DATETIME NOT NULL,
  last_observed_at                 DATETIME NOT NULL,
  updated_at                       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (tenant_id, device_id, if_index, bucket_kind, bucket_start, metric_key),
  KEY idx_netifmetricrollup_bucket
    (tenant_id, bucket_kind, bucket_start, metric_key, device_id, if_index),
  CONSTRAINT ck_netifmetricrollup_identity CHECK (
    if_index BETWEEN 1 AND 2147483647
  ),
  CONSTRAINT ck_netifmetricrollup_count CHECK (
    sample_count BETWEEN 1 AND 100000
  ),
  CONSTRAINT ck_netifmetricrollup_values CHECK (
    minimum_value <= maximum_value
    AND average_value >= minimum_value AND average_value <= maximum_value
    AND value_sum >= minimum_value * sample_count
    AND value_sum <= maximum_value * sample_count
  ),
  CONSTRAINT ck_netifmetricrollup_bucket CHECK (
    MINUTE(bucket_start) = 0 AND SECOND(bucket_start) = 0
    AND (bucket_kind = 'hour' OR HOUR(bucket_start) = 0)
  ),
  CONSTRAINT ck_netifmetricrollup_times CHECK (
    first_observed_at <= last_observed_at
    AND first_observed_at >= bucket_start
    AND ((bucket_kind = 'hour' AND last_observed_at < bucket_start + INTERVAL 1 HOUR)
      OR (bucket_kind = 'day' AND last_observed_at < bucket_start + INTERVAL 1 DAY))
  ),
  CONSTRAINT fk_netifmetricrollup_tenant FOREIGN KEY (tenant_id)
    REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_netifmetricrollup_device FOREIGN KEY (tenant_id, device_id)
    REFERENCES network_devices(tenant_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
