/* Milepost Phase 7.3 SNMP interface snapshots and current traffic rates (2026-08-14).

   This additive migration stores one generation-fenced run for each exact-device interface walk
   and one latest row per observed interface. It deliberately stores no unbounded counter series:
   counter samples are replaced in place and only the current calculated rates are retained. When
   an interface disappears from a later full walk, its retained row deliberately keeps the last
   successful run/counter foreign key while is_present and missing_since record the newer absence.
   Current rates additionally require matching per-interface counter-discontinuity evidence across
   both samples. report_hash is server-computed canonical replay evidence and contains no lease token.

   Activation is inert by construction. The migration creates no profile, collector, credential,
   target, schedule, or enabled row. Runtime also requires the exact default-off interfaces gate,
   the existing recurring-polling and SNMPv3 gates, an active bounded pilot contract, and a capable
   collector. Every row carries direct tenant ownership and every child key preserves that lineage.

   MySQL 8 compatible. Constraint identifiers are globally unique. Block comments only.

   AUTHORIZATION: this artifact is not authorization to apply it. Production application requires
   the protected migration mechanism, an exact target SHA, a verified backup, and founder action. */

SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS network_interface_runs (
  id                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id            INT UNSIGNED NOT NULL,
  profile_id           INT UNSIGNED NOT NULL,
  device_id            BIGINT UNSIGNED NOT NULL,
  collector_agent_id   INT UNSIGNED NOT NULL,
  lease_generation     BIGINT UNSIGNED NOT NULL,
  run_status           ENUM('running','completed','failed','cancelled') NOT NULL DEFAULT 'running',
  failure_code         ENUM('','timeout','auth_report_rejected','transport_error','protocol_error','deadline','interface_limit','collector_error') NOT NULL DEFAULT '',
  interface_count      SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  sys_uptime_ticks     BIGINT UNSIGNED NULL,
  report_hash          CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
  scheduled_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  started_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  observed_at          DATETIME NULL,
  finished_at          DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_netifrun_tenant_id (tenant_id, id),
  UNIQUE KEY uq_netifrun_owner_id (tenant_id, device_id, id),
  UNIQUE KEY uq_netifrun_generation (tenant_id, profile_id, lease_generation),
  KEY idx_netifrun_device_time (tenant_id, device_id, scheduled_at, id),
  KEY idx_netifrun_status_time (tenant_id, run_status, finished_at, id),
  KEY fk_netifrun_profile (tenant_id, profile_id),
  KEY fk_netifrun_agent (collector_agent_id),
  CONSTRAINT ck_netifrun_generation CHECK (lease_generation >= 1),
  CONSTRAINT ck_netifrun_metrics CHECK (
    interface_count <= 256
    AND (sys_uptime_ticks IS NULL OR sys_uptime_ticks <= 4294967295)
  ),
  CONSTRAINT ck_netifrun_status CHECK (
    (run_status = 'running' AND failure_code = '' AND interface_count = 0
      AND sys_uptime_ticks IS NULL AND report_hash = '' AND observed_at IS NULL AND finished_at IS NULL)
    OR
    (run_status = 'completed' AND failure_code = '' AND interface_count BETWEEN 1 AND 256
      AND report_hash REGEXP '^[0-9a-f]{64}$'
      AND sys_uptime_ticks IS NOT NULL AND observed_at IS NOT NULL AND finished_at IS NOT NULL)
    OR
    (run_status = 'failed' AND failure_code <> '' AND report_hash REGEXP '^[0-9a-f]{64}$' AND interface_count = 0
      AND sys_uptime_ticks IS NULL AND observed_at IS NULL AND finished_at IS NOT NULL)
    OR
    (run_status = 'cancelled' AND failure_code = '' AND report_hash = '' AND interface_count = 0
      AND sys_uptime_ticks IS NULL AND observed_at IS NULL AND finished_at IS NOT NULL)
  ),
  CONSTRAINT ck_netifrun_times CHECK (
    started_at >= scheduled_at
    AND (observed_at IS NULL OR observed_at >= started_at)
    AND (finished_at IS NULL OR finished_at >= started_at)
    AND (finished_at IS NULL OR observed_at IS NULL OR finished_at >= observed_at)
  ),
  CONSTRAINT fk_netifrun_tenant FOREIGN KEY (tenant_id)
    REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_netifrun_profile FOREIGN KEY (tenant_id, profile_id)
    REFERENCES network_scan_profiles(tenant_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_netifrun_device FOREIGN KEY (tenant_id, device_id)
    REFERENCES network_devices(tenant_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_netifrun_agent FOREIGN KEY (collector_agent_id)
    REFERENCES agents(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS network_interfaces (
  tenant_id            INT UNSIGNED NOT NULL,
  device_id            BIGINT UNSIGNED NOT NULL,
  if_index              INT UNSIGNED NOT NULL,
  last_interface_run_id BIGINT UNSIGNED NOT NULL,
  if_name               VARCHAR(255) NOT NULL DEFAULT '',
  if_descr              VARCHAR(255) NOT NULL DEFAULT '',
  if_alias              VARCHAR(255) NOT NULL DEFAULT '',
  if_type               INT UNSIGNED NOT NULL,
  admin_status          ENUM('up','down','testing') NOT NULL,
  oper_status           ENUM('up','down','testing','unknown','dormant','not_present','lower_layer_down') NOT NULL,
  high_speed_mbps       INT UNSIGNED NULL,
  mac_address           CHAR(12) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
  in_octets             DECIMAL(20,0) UNSIGNED NULL,
  out_octets            DECIMAL(20,0) UNSIGNED NULL,
  counter_discontinuity_ticks BIGINT UNSIGNED NULL,
  sys_uptime_ticks      BIGINT UNSIGNED NOT NULL,
  counter_observed_at   DATETIME NOT NULL,
  rate_state            ENUM('learning','current','reset','unavailable') NOT NULL DEFAULT 'learning',
  in_bps                DECIMAL(30,4) UNSIGNED NULL,
  out_bps               DECIMAL(30,4) UNSIGNED NULL,
  is_present            TINYINT(1) NOT NULL DEFAULT 1,
  missing_since         DATETIME NULL,
  last_seen_at          DATETIME NOT NULL,
  updated_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (tenant_id, device_id, if_index),
  KEY idx_netif_device_present (tenant_id, device_id, is_present, if_index),
  KEY fk_netif_run (tenant_id, device_id, last_interface_run_id),
  CONSTRAINT ck_netif_identity CHECK (
    if_index BETWEEN 1 AND 2147483647
    AND if_type BETWEEN 1 AND 2147483647
    AND (mac_address = '' OR mac_address REGEXP '^[0-9a-f]{12}$')
  ),
  CONSTRAINT ck_netif_counters CHECK (
    (in_octets IS NULL OR in_octets <= 18446744073709551615)
    AND (out_octets IS NULL OR out_octets <= 18446744073709551615)
    AND (counter_discontinuity_ticks IS NULL OR counter_discontinuity_ticks <= 4294967295)
    AND sys_uptime_ticks <= 4294967295
  ),
  CONSTRAINT ck_netif_rate CHECK (
    (rate_state = 'current' AND is_present = 1
      AND in_octets IS NOT NULL AND out_octets IS NOT NULL
      AND counter_discontinuity_ticks IS NOT NULL
      AND in_bps IS NOT NULL AND out_bps IS NOT NULL)
    OR
    (rate_state IN ('learning','reset') AND is_present = 1
      AND in_octets IS NOT NULL AND out_octets IS NOT NULL
      AND counter_discontinuity_ticks IS NOT NULL
      AND in_bps IS NULL AND out_bps IS NULL)
    OR
    (rate_state = 'unavailable'
      AND in_bps IS NULL AND out_bps IS NULL)
  ),
  CONSTRAINT ck_netif_presence CHECK (
    is_present IN (0,1)
    AND ((is_present = 1 AND missing_since IS NULL)
      OR (is_present = 0 AND missing_since IS NOT NULL AND missing_since >= last_seen_at))
  ),
  CONSTRAINT ck_netif_times CHECK (counter_observed_at <= last_seen_at),
  CONSTRAINT fk_netif_tenant FOREIGN KEY (tenant_id)
    REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_netif_device FOREIGN KEY (tenant_id, device_id)
    REFERENCES network_devices(tenant_id, id) ON DELETE CASCADE,
  CONSTRAINT fk_netif_run FOREIGN KEY (tenant_id, device_id, last_interface_run_id)
    REFERENCES network_interface_runs(tenant_id, device_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
