/* Customer-owned, read-only UniFi Network connections. Additive; no customers are activated. */
SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS unifi_connections (
  id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id INT UNSIGNED NOT NULL,
  client_id INT UNSIGNED NOT NULL,
  public_ref CHAR(32) NOT NULL,
  label VARCHAR(120) NOT NULL,
  console_id VARCHAR(80) NOT NULL,
  unifi_site_id CHAR(36) NULL,
  local_site_id INT UNSIGNED NULL,
  available_sites_json JSON NOT NULL,
  key_enc VARBINARY(2080) NOT NULL,
  revision INT UNSIGNED NOT NULL DEFAULT 1,
  is_enabled TINYINT(1) NOT NULL DEFAULT 0,
  last_attempt_at DATETIME NULL,
  last_success_at DATETIME NULL,
  next_sync_at DATETIME NULL,
  failure_code VARCHAR(40) NOT NULL DEFAULT '',
  snapshot_json JSON NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_unifi_ref (public_ref),
  UNIQUE KEY uq_unifi_site (tenant_id, console_id, unifi_site_id),
  KEY idx_unifi_customer (tenant_id, client_id, id),
  KEY idx_unifi_due (tenant_id, is_enabled, next_sync_at),
  KEY fk_unifi_client (client_id),
  KEY fk_unifi_local_site (local_site_id),
  KEY fk_unifi_user (created_by),
  CONSTRAINT fk_unifi_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_unifi_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE RESTRICT,
  CONSTRAINT fk_unifi_local_site FOREIGN KEY (local_site_id) REFERENCES sites(id) ON DELETE RESTRICT,
  CONSTRAINT fk_unifi_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT ck_unifi_enabled CHECK (is_enabled IN (0,1) AND (is_enabled=0 OR unifi_site_id IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
