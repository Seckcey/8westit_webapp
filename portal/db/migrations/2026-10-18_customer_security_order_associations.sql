SET NAMES utf8mb4;
SET time_zone = '+00:00';

/* Apply only through the reviewed protected migration. Retain on source rollback. */
/* One stable Coastmark association request key per ORIGINAL commercial order and Gateway claim,
   minted once and reused by every retry. Each signed claim assertion Milepost relays for that key
   is retained append-only BEFORE it is sent, so the FIRST accepted assertion hash that Coastmark
   returns on every replay always names a retained original. No key or secret is stored. */
CREATE TABLE IF NOT EXISTS customer_security_order_associations (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id INT UNSIGNED NOT NULL,
  client_id INT UNSIGNED NOT NULL,
  root_order_id BIGINT UNSIGNED NOT NULL,
  commercial_reference CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  allocation_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  association_request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  state VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  association_reference CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
  claim_assertion_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  created_at DATETIME NOT NULL,
  associated_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_csoa_order (tenant_id,commercial_reference),
  UNIQUE KEY uq_csoa_request_key (association_request_key),
  UNIQUE KEY uq_csoa_reference (association_reference),
  CONSTRAINT fk_csoa_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_csoa_client FOREIGN KEY (client_id) REFERENCES clients(id) ON DELETE RESTRICT,
  CONSTRAINT fk_csoa_root FOREIGN KEY (root_order_id) REFERENCES customer_security_orders(id) ON DELETE RESTRICT,
  CONSTRAINT ck_csoa_state CHECK ((state=_ascii'pending' AND association_reference IS NULL AND claim_assertion_sha256 IS NULL AND associated_at IS NULL)
    OR (state=_ascii'associated' AND association_reference IS NOT NULL AND claim_assertion_sha256 IS NOT NULL AND associated_at IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS customer_security_order_association_assertions (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id INT UNSIGNED NOT NULL,
  association_id BIGINT UNSIGNED NOT NULL,
  assertion_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  assertion_json VARCHAR(2048) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  created_at DATETIME NOT NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_csoaa_assertion (tenant_id,assertion_sha256),
  KEY ix_csoaa_association (tenant_id,association_id,id),
  CONSTRAINT fk_csoaa_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_csoaa_association FOREIGN KEY (association_id) REFERENCES customer_security_order_associations(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
