-- Source-only next-release employee device assignments. Apply before the
-- corresponding portal/desktop source; never remove rows on code rollback.
CREATE TABLE IF NOT EXISTS customer_device_access (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id INT UNSIGNED NOT NULL,
  client_id INT UNSIGNED NOT NULL,
  customer_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  agent_id INT UNSIGNED NOT NULL,
  identity_tenant_slug VARCHAR(63) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  reference CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  request_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  token_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  creator_scope_json JSON NOT NULL,
  recipient_subject VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NULL,
  recipient_identity_tenant_slug VARCHAR(63) CHARACTER SET ascii COLLATE ascii_bin NULL,
  recipient_name VARCHAR(190) NULL,
  created_at DATETIME NOT NULL,
  expires_at DATETIME NOT NULL,
  accepted_at DATETIME NULL,
  revoked_at DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_cda_reference (reference),
  UNIQUE KEY uq_cda_token (token_hash),
  UNIQUE KEY uq_cda_request (tenant_id, client_id, request_hash),
  KEY ix_cda_subject (tenant_id, client_id, agent_id, recipient_subject, revoked_at),
  CONSTRAINT fk_cda_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id),
  CONSTRAINT fk_cda_client FOREIGN KEY (client_id) REFERENCES clients(id),
  CONSTRAINT fk_cda_agent FOREIGN KEY (agent_id) REFERENCES agents(id),
  CONSTRAINT ck_cda_recipient CHECK (
    (accepted_at IS NULL AND recipient_subject IS NULL AND recipient_identity_tenant_slug IS NULL AND recipient_name IS NULL)
    OR (accepted_at IS NOT NULL AND recipient_subject IS NOT NULL AND recipient_identity_tenant_slug IS NOT NULL AND recipient_name IS NOT NULL)
  ),
  CONSTRAINT ck_cda_expiry CHECK (expires_at > created_at AND TIMESTAMPDIFF(SECOND, created_at, expires_at) <= 172800)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Existing diagnostics may now be requested by an assigned client employee.
-- Enrollment and purchasing retain their separate owner/admin constraints.
ALTER TABLE customer_device_operations
  DROP CHECK ck_cdo_role,
  ADD CONSTRAINT ck_cdo_role CHECK (issuer_role IN (_ascii'client_owner', _ascii'client_admin', _ascii'client_staff'));
