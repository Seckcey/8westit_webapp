-- Customer-issued, expiring enrollment authority. No existing rows are changed.
SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS customer_portal_enrollments (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id INT UNSIGNED NOT NULL,
  client_id INT UNSIGNED NOT NULL,
  enrollment_key_id INT UNSIGNED NOT NULL,
  customer_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  identity_tenant_slug VARCHAR(63) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  issuer_subject VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  issuer_session_version VARCHAR(41) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  issuer_role VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  reference CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  request_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_at DATETIME NOT NULL,
  expires_at DATETIME NOT NULL,
  revoked_at DATETIME NULL,
  consumed_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_cpe_reference (reference),
  UNIQUE KEY uq_cpe_request (tenant_id, client_id, request_hash),
  UNIQUE KEY uq_cpe_key (enrollment_key_id),
  KEY ix_cpe_scope (tenant_id, client_id, created_at),
  CONSTRAINT fk_cpe_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_cpe_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE CASCADE,
  CONSTRAINT fk_cpe_key FOREIGN KEY (enrollment_key_id) REFERENCES enrollment_keys(id) ON DELETE CASCADE,
  CONSTRAINT ck_cpe_expiry CHECK (expires_at > created_at AND TIMESTAMPDIFF(SECOND, created_at, expires_at) <= 14400),
  CONSTRAINT ck_cpe_role CHECK (issuer_role IN (_ascii'client_owner', _ascii'client_admin'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
