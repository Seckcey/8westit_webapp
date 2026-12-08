CREATE TABLE IF NOT EXISTS bitdefender_client_protection (
  tenant_id INT UNSIGNED NOT NULL,
  client_id INT UNSIGNED NOT NULL,
  edr_mode ENUM('on','off') NOT NULL,
  package_generation INT UNSIGNED NOT NULL DEFAULT 0,
  current_package_name VARCHAR(255) NULL,
  retired_package_names JSON NOT NULL,
  updated_by INT UNSIGNED NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (tenant_id, client_id),
  CONSTRAINT fk_bitdefender_client_protection_tenant_id FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
  CONSTRAINT fk_bitdefender_client_protection_client_id FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE,
  CONSTRAINT fk_bitdefender_client_protection_updated_by FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
