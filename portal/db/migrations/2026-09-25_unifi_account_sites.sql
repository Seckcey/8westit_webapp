/* Tenant-owned Site Manager discovery and explicit client assignments.
   Existing customer-owned Network connections and credentials are untouched. */
SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS unifi_accounts (
  tenant_id INT UNSIGNED NOT NULL,
  public_ref CHAR(32) NOT NULL,
  key_enc VARBINARY(2080) NOT NULL,
  sites_json JSON NOT NULL,
  revision INT UNSIGNED NOT NULL DEFAULT 1,
  last_attempt_at DATETIME NULL,
  last_success_at DATETIME NULL,
  failure_code VARCHAR(40) NOT NULL DEFAULT '',
  created_by INT UNSIGNED NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (tenant_id),
  UNIQUE KEY uq_unifi_account_ref (public_ref),
  CONSTRAINT fk_unifi_account_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_unifi_account_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS unifi_account_site_maps (
  tenant_id INT UNSIGNED NOT NULL,
  site_id VARCHAR(64) NOT NULL,
  client_id INT UNSIGNED NOT NULL,
  created_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (tenant_id, site_id),
  KEY idx_unifi_account_site_client (tenant_id, client_id),
  KEY fk_unifi_account_site_client (client_id),
  KEY fk_unifi_account_site_user (created_by),
  CONSTRAINT fk_unifi_account_site_tenant FOREIGN KEY (tenant_id) REFERENCES unifi_accounts(tenant_id) ON DELETE RESTRICT,
  CONSTRAINT fk_unifi_account_site_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE RESTRICT,
  CONSTRAINT fk_unifi_account_site_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
