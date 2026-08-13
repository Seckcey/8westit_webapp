/* Milepost Phase 7.3 SNMP foundation (2026-08-13).

   This additive schema creates only the tenant-safe control-plane and identity foundation:
   encrypted credential records, bounded scan profiles, explicit primary/standby collectors,
   durable scan evidence, network-device identity, and observed addresses.

   It creates no schedule row, no credential, no assignment, and no enabled state. Every future
   scan/poll path remains separately gated by config and by per-row is_enabled=1. Interfaces,
   topology edges, metric series, alerts, traps, syslog, and SNMP SET are deliberately absent.

   Every table carries a direct tenant_id even where lineage could be inherited. Network devices
   outlive collector agents and may move addresses; direct ownership keeps isolation inspectable
   and avoids another inheriting-table family. Application writes must prove tenant/client/site/
   agent agreement and name tenant_id explicitly.

   Credential secret_enc is AES-256-GCM iv(12)||tag(16)||ciphertext. The implementation binds AAD
   to tenant, client, protocol, and key version. Plaintext SNMP communities/auth/privacy secrets
   never belong in this migration, config, logs, audit detail, or a browser response.

   MySQL 8.0.46 compatible. Constraint identifiers are globally unique. Block comments only.

   AUTHORIZATION: this artifact is not authorization to apply it. Production application requires
   a separate protected migration mechanism, verified backup, exact target SHA, and founder action. */

SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS network_credentials (
  id                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id          INT UNSIGNED NOT NULL,
  client_id          INT UNSIGNED NOT NULL,
  label              VARCHAR(64) NOT NULL DEFAULT '',
  protocol_version   ENUM('v3','v2c') NOT NULL DEFAULT 'v3',
  security_level     ENUM('auth_priv','auth_no_priv','community') NOT NULL DEFAULT 'auth_priv',
  username           VARCHAR(64) NOT NULL DEFAULT '',
  auth_protocol      ENUM('sha256','sha1','none') NOT NULL DEFAULT 'sha256',
  privacy_protocol   ENUM('aes128','none') NOT NULL DEFAULT 'aes128',
  secret_enc         VARBINARY(2048) NOT NULL,
  key_version        INT UNSIGNED NOT NULL DEFAULT 1,
  is_active          TINYINT(1) NOT NULL DEFAULT 0,
  last_test_status   ENUM('never','ok','failed') NOT NULL DEFAULT 'never',
  last_tested_at     DATETIME NULL,
  rotated_at         DATETIME NULL,
  created_by         INT UNSIGNED NULL,
  created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_netcred_tenant_client_label (tenant_id, client_id, label),
  UNIQUE KEY uq_netcred_owner_id (tenant_id, client_id, id),
  KEY fk_netcred_client (client_id),
  KEY fk_netcred_user (created_by),
  CONSTRAINT ck_netcred_envelope CHECK (OCTET_LENGTH(secret_enc) >= 29 AND key_version >= 1),
  CONSTRAINT ck_netcred_policy CHECK (
    (protocol_version = 'v3' AND security_level IN ('auth_priv','auth_no_priv')
      AND auth_protocol IN ('sha256','sha1')
      AND ((security_level = 'auth_priv' AND privacy_protocol = 'aes128')
        OR (security_level = 'auth_no_priv' AND privacy_protocol = 'none')))
    OR
    (protocol_version = 'v2c' AND security_level = 'community' AND username = ''
      AND auth_protocol = 'none' AND privacy_protocol = 'none')
  ),
  CONSTRAINT fk_netcred_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_netcred_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE RESTRICT,
  CONSTRAINT fk_netcred_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS network_scan_profiles (
  id                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id          INT UNSIGNED NOT NULL,
  client_id          INT UNSIGNED NOT NULL,
  site_id            INT UNSIGNED NULL,
  credential_id      INT UNSIGNED NULL,
  name               VARCHAR(128) NOT NULL DEFAULT '',
  cidrs_json         JSON NOT NULL,
  protocol_policy    ENUM('v3_only','v3_preferred','v2c_only') NOT NULL DEFAULT 'v3_only',
  discovery_interval_min INT UNSIGNED NOT NULL DEFAULT 360,
  polling_interval_sec   INT UNSIGNED NOT NULL DEFAULT 300,
  max_hosts          INT UNSIGNED NOT NULL DEFAULT 4096,
  is_enabled         TINYINT(1) NOT NULL DEFAULT 0,
  lease_owner_agent_id INT UNSIGNED NULL,
  lease_token_hash   CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  lease_generation   BIGINT UNSIGNED NOT NULL DEFAULT 0,
  lease_acquired_at  DATETIME NULL,
  lease_renewed_at   DATETIME NULL,
  lease_expires_at   DATETIME NULL,
  created_by         INT UNSIGNED NULL,
  created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_netprof_tenant_client_name (tenant_id, client_id, name),
  UNIQUE KEY uq_netprof_owner_id (tenant_id, client_id, id),
  UNIQUE KEY uq_netprof_tenant_id (tenant_id, id),
  KEY fk_netprof_client (client_id),
  KEY fk_netprof_site (site_id),
  KEY fk_netprof_cred (tenant_id, client_id, credential_id),
  KEY idx_netprof_lease_owner (tenant_id, lease_owner_agent_id, lease_token_hash),
  KEY idx_netprof_lease_expiry (lease_expires_at, lease_owner_agent_id),
  KEY fk_netprof_user (created_by),
  CONSTRAINT ck_netprof_bounds CHECK (
    max_hosts BETWEEN 1 AND 4096
    AND discovery_interval_min BETWEEN 5 AND 10080
    AND polling_interval_sec BETWEEN 30 AND 86400
  ),
  CONSTRAINT ck_netprof_enabled_cred CHECK (is_enabled = 0 OR credential_id IS NOT NULL),
  CONSTRAINT ck_netprof_lease_state CHECK (
    (lease_owner_agent_id IS NULL AND lease_token_hash IS NULL
      AND lease_acquired_at IS NULL AND lease_renewed_at IS NULL AND lease_expires_at IS NULL)
    OR
    (lease_owner_agent_id IS NOT NULL AND lease_token_hash IS NOT NULL AND lease_generation >= 1
      AND lease_acquired_at IS NOT NULL AND lease_renewed_at IS NOT NULL
      AND lease_expires_at IS NOT NULL AND lease_expires_at > lease_acquired_at)
  ),
  CONSTRAINT fk_netprof_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_netprof_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE RESTRICT,
  CONSTRAINT fk_netprof_site FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE RESTRICT,
  CONSTRAINT fk_netprof_cred FOREIGN KEY (tenant_id, client_id, credential_id)
    REFERENCES network_credentials(tenant_id, client_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_netprof_lease_agent FOREIGN KEY (lease_owner_agent_id)
    REFERENCES agents(id) ON DELETE RESTRICT,
  CONSTRAINT fk_netprof_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS network_collectors (
  id                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id          INT UNSIGNED NOT NULL,
  profile_id         INT UNSIGNED NOT NULL,
  agent_id           INT UNSIGNED NOT NULL,
  collector_role     ENUM('primary','standby') NOT NULL DEFAULT 'standby',
  priority_rank      INT UNSIGNED NOT NULL DEFAULT 100,
  is_enabled         TINYINT(1) NOT NULL DEFAULT 0,
  active_primary_profile_id INT UNSIGNED GENERATED ALWAYS AS
    (CASE WHEN is_enabled = 1 AND collector_role = 'primary' THEN profile_id ELSE NULL END) STORED,
  assigned_at        DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_success_at    DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_netcollector_profile_agent (profile_id, agent_id),
  UNIQUE KEY uq_netcollector_one_primary (tenant_id, active_primary_profile_id),
  KEY idx_netcollector_election (tenant_id, profile_id, is_enabled, collector_role, priority_rank),
  KEY fk_netcollector_agent (agent_id),
  CONSTRAINT fk_netcollector_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_netcollector_profile FOREIGN KEY (tenant_id, profile_id)
    REFERENCES network_scan_profiles(tenant_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_netcollector_agent FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS network_scan_runs (
  id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id          INT UNSIGNED NOT NULL,
  profile_id         INT UNSIGNED NOT NULL,
  collector_agent_id INT UNSIGNED NULL,
  run_status         ENUM('queued','running','completed','partial','failed','cancelled') NOT NULL DEFAULT 'queued',
  failure_code       VARCHAR(64) NOT NULL DEFAULT '',
  hosts_attempted    INT UNSIGNED NOT NULL DEFAULT 0,
  hosts_reachable    INT UNSIGNED NOT NULL DEFAULT 0,
  devices_identified INT UNSIGNED NOT NULL DEFAULT 0,
  is_truncated       TINYINT(1) NOT NULL DEFAULT 0,
  queued_at          DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  started_at         DATETIME NULL,
  finished_at        DATETIME NULL,
  PRIMARY KEY (id),
  KEY idx_netscan_profile_time (tenant_id, profile_id, queued_at),
  KEY idx_netscan_status (tenant_id, run_status, queued_at),
  KEY fk_netscan_agent (collector_agent_id),
  CONSTRAINT fk_netscan_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT ck_netscan_counts CHECK (
    hosts_reachable <= hosts_attempted AND devices_identified <= hosts_reachable
  ),
  CONSTRAINT fk_netscan_profile FOREIGN KEY (tenant_id, profile_id)
    REFERENCES network_scan_profiles(tenant_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_netscan_agent FOREIGN KEY (collector_agent_id) REFERENCES agents(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS network_devices (
  id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id          INT UNSIGNED NOT NULL,
  client_id          INT UNSIGNED NOT NULL,
  site_id            INT UNSIGNED NULL,
  discovery_profile_id INT UNSIGNED NOT NULL,
  durable_key        CHAR(64) NOT NULL,
  identity_source    ENUM('engine_id','chassis_id','serial','base_mac','provisional_ip') NOT NULL,
  engine_id_hex      VARCHAR(64) NOT NULL DEFAULT '',
  chassis_id_hex     VARCHAR(128) NOT NULL DEFAULT '',
  base_mac           CHAR(17) NOT NULL DEFAULT '',
  serial_number      VARCHAR(128) NOT NULL DEFAULT '',
  sys_object_id      VARCHAR(128) NOT NULL DEFAULT '',
  sys_name           VARCHAR(255) NOT NULL DEFAULT '',
  sys_description    VARCHAR(512) NOT NULL DEFAULT '',
  vendor             VARCHAR(128) NOT NULL DEFAULT '',
  model              VARCHAR(128) NOT NULL DEFAULT '',
  device_status      ENUM('discovered','reachable','unreachable','retired') NOT NULL DEFAULT 'discovered',
  first_seen_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_netdev_tenant_client_key (tenant_id, client_id, durable_key),
  UNIQUE KEY uq_netdev_tenant_id (tenant_id, id),
  KEY idx_netdev_health (tenant_id, client_id, device_status, last_seen_at),
  KEY fk_netdev_site (site_id),
  KEY fk_netdev_profile (tenant_id, client_id, discovery_profile_id),
  CONSTRAINT fk_netdev_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_netdev_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE RESTRICT,
  CONSTRAINT fk_netdev_site FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE RESTRICT,
  CONSTRAINT fk_netdev_profile FOREIGN KEY (tenant_id, client_id, discovery_profile_id)
    REFERENCES network_scan_profiles(tenant_id, client_id, id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS network_device_addresses (
  id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id          INT UNSIGNED NOT NULL,
  device_id          BIGINT UNSIGNED NOT NULL,
  ip_address         VARCHAR(45) NOT NULL,
  prefix_length      TINYINT UNSIGNED NULL,
  is_primary         TINYINT(1) NOT NULL DEFAULT 0,
  first_seen_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_netaddr_device_ip (device_id, ip_address),
  KEY idx_netaddr_tenant_ip (tenant_id, ip_address),
  CONSTRAINT ck_netaddr_ipv4_prefix CHECK (prefix_length IS NULL OR prefix_length <= 32),
  CONSTRAINT fk_netaddr_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_netaddr_device FOREIGN KEY (tenant_id, device_id)
    REFERENCES network_devices(tenant_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
