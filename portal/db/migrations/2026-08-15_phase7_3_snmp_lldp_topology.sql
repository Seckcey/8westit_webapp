/* Milepost Phase 7.3 SNMP LLDP topology snapshots (2026-08-15).

   This additive migration stores one generation-fenced run for each exact-device LLDP walk and
   one latest row per stable local-port/remote-chassis/remote-port identity. A completed empty
   snapshot is valid and marks prior neighbors missing. Failed or cancelled runs never mutate the
   retained snapshot. LLDP port numbers are evidence only and are never treated as IF-MIB ifIndex.

   Activation is inert by construction. The migration creates no profile, collector, credential,
   target, schedule, or enabled row. Runtime additionally requires the exact default-off LLDP gate,
   the recurring SNMPv3 health posture, an active bounded pilot contract, and an exact capable
   collector. Every row carries direct tenant ownership and every child key preserves lineage.

   MySQL 8 compatible. Constraint identifiers are globally unique. Block comments only.

   AUTHORIZATION: this artifact is not authorization to apply it. Production application requires
   the protected migration mechanism, an exact target SHA, a verified backup, and founder action. */

SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS network_lldp_runs (
  id                         BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id                  INT UNSIGNED NOT NULL,
  profile_id                 INT UNSIGNED NOT NULL,
  device_id                  BIGINT UNSIGNED NOT NULL,
  collector_agent_id         INT UNSIGNED NOT NULL,
  lease_generation           BIGINT UNSIGNED NOT NULL,
  run_status                 ENUM('running','completed','failed','cancelled') NOT NULL DEFAULT 'running',
  failure_code               ENUM('','unsupported','timeout','auth_report_rejected','transport_error','protocol_error','deadline','neighbor_limit','collector_error') NOT NULL DEFAULT '',
  neighbor_count             SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  sys_uptime_ticks           BIGINT UNSIGNED NULL,
  remote_table_change_ticks  BIGINT UNSIGNED NULL,
  local_chassis_subtype      TINYINT UNSIGNED NULL,
  local_chassis_id_hex       VARCHAR(510) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
  report_hash                CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
  scheduled_at               DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  started_at                 DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  observed_at                DATETIME NULL,
  finished_at                DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_netlldprun_tenant_id (tenant_id, id),
  UNIQUE KEY uq_netlldprun_owner_id (tenant_id, device_id, id),
  UNIQUE KEY uq_netlldprun_generation (tenant_id, profile_id, lease_generation),
  KEY idx_netlldprun_device_time (tenant_id, device_id, scheduled_at, id),
  KEY idx_netlldprun_status_time (tenant_id, run_status, finished_at, id),
  KEY fk_netlldprun_profile (tenant_id, profile_id),
  KEY fk_netlldprun_agent (collector_agent_id),
  CONSTRAINT ck_netlldprun_generation CHECK (lease_generation >= 1),
  CONSTRAINT ck_netlldprun_metrics CHECK (
    neighbor_count <= 256
    AND (sys_uptime_ticks IS NULL OR sys_uptime_ticks <= 4294967295)
    AND (remote_table_change_ticks IS NULL OR remote_table_change_ticks <= 4294967295)
    AND (local_chassis_subtype IS NULL OR local_chassis_subtype BETWEEN 1 AND 7)
    AND (local_chassis_id_hex = '' OR (
      CHAR_LENGTH(local_chassis_id_hex) BETWEEN 2 AND 510
      AND MOD(CHAR_LENGTH(local_chassis_id_hex),2) = 0
      AND local_chassis_id_hex REGEXP '^[0-9a-f]+$'
    ))
  ),
  CONSTRAINT ck_netlldprun_status CHECK (
    (run_status = 'running' AND failure_code = '' AND neighbor_count = 0
      AND sys_uptime_ticks IS NULL AND remote_table_change_ticks IS NULL
      AND local_chassis_subtype IS NULL AND local_chassis_id_hex = ''
      AND report_hash = '' AND observed_at IS NULL AND finished_at IS NULL)
    OR
    (run_status = 'completed' AND failure_code = '' AND neighbor_count BETWEEN 0 AND 256
      AND sys_uptime_ticks IS NOT NULL AND remote_table_change_ticks IS NOT NULL
      AND local_chassis_subtype IS NOT NULL AND local_chassis_id_hex <> ''
      AND report_hash REGEXP '^[0-9a-f]{64}$'
      AND observed_at IS NOT NULL AND finished_at IS NOT NULL)
    OR
    (run_status = 'failed' AND failure_code <> '' AND neighbor_count = 0
      AND sys_uptime_ticks IS NULL AND remote_table_change_ticks IS NULL
      AND local_chassis_subtype IS NULL AND local_chassis_id_hex = ''
      AND report_hash REGEXP '^[0-9a-f]{64}$' AND observed_at IS NULL AND finished_at IS NOT NULL)
    OR
    (run_status = 'cancelled' AND failure_code = '' AND neighbor_count = 0
      AND sys_uptime_ticks IS NULL AND remote_table_change_ticks IS NULL
      AND local_chassis_subtype IS NULL AND local_chassis_id_hex = ''
      AND report_hash = '' AND observed_at IS NULL AND finished_at IS NOT NULL)
  ),
  CONSTRAINT ck_netlldprun_times CHECK (
    started_at >= scheduled_at
    AND (observed_at IS NULL OR observed_at >= started_at)
    AND (finished_at IS NULL OR finished_at >= started_at)
    AND (finished_at IS NULL OR observed_at IS NULL OR finished_at >= observed_at)
  ),
  CONSTRAINT fk_netlldprun_tenant FOREIGN KEY (tenant_id)
    REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_netlldprun_profile FOREIGN KEY (tenant_id, profile_id)
    REFERENCES network_scan_profiles(tenant_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_netlldprun_device FOREIGN KEY (tenant_id, device_id)
    REFERENCES network_devices(tenant_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_netlldprun_agent FOREIGN KEY (collector_agent_id)
    REFERENCES agents(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS network_lldp_neighbors (
  tenant_id                     INT UNSIGNED NOT NULL,
  device_id                     BIGINT UNSIGNED NOT NULL,
  neighbor_key                  CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  last_lldp_run_id              BIGINT UNSIGNED NOT NULL,
  local_port_num                SMALLINT UNSIGNED NOT NULL,
  local_port_id_subtype         TINYINT UNSIGNED NOT NULL,
  local_port_id_hex             VARCHAR(510) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  local_port_desc               VARCHAR(255) NOT NULL DEFAULT '',
  remote_chassis_id_subtype     TINYINT UNSIGNED NOT NULL,
  remote_chassis_id_hex         VARCHAR(510) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  remote_port_id_subtype        TINYINT UNSIGNED NOT NULL,
  remote_port_id_hex            VARCHAR(510) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  remote_port_desc              VARCHAR(255) NOT NULL DEFAULT '',
  remote_system_name            VARCHAR(255) NOT NULL DEFAULT '',
  remote_system_desc            VARCHAR(255) NOT NULL DEFAULT '',
  remote_capabilities_supported CHAR(2) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
  remote_capabilities_enabled   CHAR(2) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
  is_present                    TINYINT(1) NOT NULL DEFAULT 1,
  missing_since                 DATETIME NULL,
  last_seen_at                  DATETIME NOT NULL,
  updated_at                    DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (tenant_id, device_id, neighbor_key),
  KEY idx_netlldpneighbor_present (tenant_id, device_id, is_present, local_port_num, neighbor_key),
  KEY idx_netlldpneighbor_remote_chassis (tenant_id, remote_chassis_id_subtype, remote_chassis_id_hex, is_present),
  KEY fk_netlldpneighbor_run (tenant_id, device_id, last_lldp_run_id),
  CONSTRAINT ck_netlldpneighbor_key CHECK (neighbor_key REGEXP '^[0-9a-f]{64}$'),
  CONSTRAINT ck_netlldpneighbor_ids CHECK (
    local_port_num BETWEEN 1 AND 4096
    AND local_port_id_subtype BETWEEN 1 AND 7
    AND remote_chassis_id_subtype BETWEEN 1 AND 7
    AND remote_port_id_subtype BETWEEN 1 AND 7
    AND CHAR_LENGTH(local_port_id_hex) BETWEEN 2 AND 510
    AND CHAR_LENGTH(remote_chassis_id_hex) BETWEEN 2 AND 510
    AND CHAR_LENGTH(remote_port_id_hex) BETWEEN 2 AND 510
    AND MOD(CHAR_LENGTH(local_port_id_hex),2) = 0
    AND MOD(CHAR_LENGTH(remote_chassis_id_hex),2) = 0
    AND MOD(CHAR_LENGTH(remote_port_id_hex),2) = 0
    AND local_port_id_hex REGEXP '^[0-9a-f]+$'
    AND remote_chassis_id_hex REGEXP '^[0-9a-f]+$'
    AND remote_port_id_hex REGEXP '^[0-9a-f]+$'
  ),
  CONSTRAINT ck_netlldpneighbor_caps CHECK (
    (remote_capabilities_supported = '' OR remote_capabilities_supported REGEXP '^[0-9a-f]{2}$')
    AND (remote_capabilities_enabled = '' OR remote_capabilities_enabled REGEXP '^[0-9a-f]{2}$')
  ),
  CONSTRAINT ck_netlldpneighbor_presence CHECK (
    is_present IN (0,1)
    AND ((is_present = 1 AND missing_since IS NULL)
      OR (is_present = 0 AND missing_since IS NOT NULL AND missing_since >= last_seen_at))
  ),
  CONSTRAINT fk_netlldpneighbor_tenant FOREIGN KEY (tenant_id)
    REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_netlldpneighbor_device FOREIGN KEY (tenant_id, device_id)
    REFERENCES network_devices(tenant_id, id) ON DELETE CASCADE,
  CONSTRAINT fk_netlldpneighbor_run FOREIGN KEY (tenant_id, device_id, last_lldp_run_id)
    REFERENCES network_lldp_runs(tenant_id, device_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
