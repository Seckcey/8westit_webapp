/* Android Management API operational control plane (2026-09-24).

   Additive only. Enrollment values and QR payloads are deliberately absent: they are returned
   once to an authenticated administrator and are never persisted in plaintext. Provider payloads
   stored here are generated from Milepost's closed validators, never accepted as arbitrary JSON.

   AUTHORIZATION: this file is not authorization to apply a production migration. Use the
   Android-specific protected applier after backup and exact release verification. */

SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS android_enterprise_signups (
  id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id             INT UNSIGNED NOT NULL,
  client_id             INT UNSIGNED NOT NULL,
  mapping_id            INT UNSIGNED NULL,
  public_id             CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  suite_customer_id     CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  binding_ref           VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  connection_ref        VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  state_hash            CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  signup_url_name       VARCHAR(256) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
  enterprise_name       VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NULL,
  signup_status         ENUM('prepared','ready','completing','complete','failed','unknown','expired') NOT NULL DEFAULT 'prepared',
  failure_code          VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
  expires_at            DATETIME NOT NULL,
  created_by            INT UNSIGNED NULL,
  completed_at          DATETIME NULL,
  created_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_android_signup_public (public_id),
  UNIQUE KEY uq_android_signup_state (state_hash),
  KEY idx_android_signup_owner (tenant_id, client_id, signup_status, expires_at),
  KEY fk_android_signup_mapping (tenant_id, client_id, mapping_id),
  KEY fk_android_signup_user (created_by),
  CONSTRAINT fk_android_signup_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_android_signup_client FOREIGN KEY (tenant_id, client_id) REFERENCES clients(tenant_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_android_signup_mapping FOREIGN KEY (tenant_id, client_id, mapping_id)
    REFERENCES android_enterprise_mappings(tenant_id, client_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_android_signup_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT ck_android_signup_public CHECK (public_id REGEXP '^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$'),
  CONSTRAINT ck_android_signup_state_hash CHECK (state_hash REGEXP '^[0-9a-f]{64}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS android_policy_revisions (
  id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id             INT UNSIGNED NOT NULL,
  client_id             INT UNSIGNED NOT NULL,
  mapping_id            INT UNSIGNED NOT NULL,
  policy_id             VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  revision              INT UNSIGNED NOT NULL,
  policy_name           VARCHAR(256) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  policy_json           JSON NOT NULL,
  policy_sha256         CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  publish_status        ENUM('draft','sending','published','failed','unknown') NOT NULL DEFAULT 'draft',
  provider_version      VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
  failure_code          VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
  created_by            INT UNSIGNED NULL,
  published_at          DATETIME NULL,
  created_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_android_policy_revision (tenant_id, mapping_id, policy_id, revision),
  KEY idx_android_policy_hash (tenant_id, mapping_id, policy_sha256),
  KEY idx_android_policy_current (tenant_id, client_id, mapping_id, policy_id, publish_status, revision),
  KEY fk_android_policy_mapping (tenant_id, client_id, mapping_id),
  KEY fk_android_policy_user (created_by),
  CONSTRAINT fk_android_policy_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_android_policy_client FOREIGN KEY (tenant_id, client_id) REFERENCES clients(tenant_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_android_policy_mapping FOREIGN KEY (tenant_id, client_id, mapping_id)
    REFERENCES android_enterprise_mappings(tenant_id, client_id, id) ON DELETE CASCADE,
  CONSTRAINT fk_android_policy_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT ck_android_policy_id CHECK (policy_id REGEXP '^[a-z][a-z0-9_-]{0,63}$'),
  CONSTRAINT ck_android_policy_hash CHECK (policy_sha256 REGEXP '^[0-9a-f]{64}$'),
  CONSTRAINT ck_android_policy_revision CHECK (revision > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS android_enrollment_sessions (
  id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id             INT UNSIGNED NOT NULL,
  client_id             INT UNSIGNED NOT NULL,
  mapping_id            INT UNSIGNED NOT NULL,
  policy_revision_id    BIGINT UNSIGNED NOT NULL,
  public_id             CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  enrollment_mode       ENUM('work_profile','fully_managed','dedicated') NOT NULL,
  token_name            VARCHAR(320) CHARACTER SET ascii COLLATE ascii_bin NULL,
  token_fingerprint     CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
  qr_fingerprint        CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
  session_status        ENUM('prepared','sending','ready','failed','unknown','expired','revoked') NOT NULL DEFAULT 'prepared',
  failure_code          VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
  expires_at            DATETIME NOT NULL,
  revealed_at           DATETIME NULL,
  created_by            INT UNSIGNED NULL,
  created_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_android_enrollment_public (public_id),
  UNIQUE KEY uq_android_enrollment_token_name (token_name),
  KEY idx_android_enrollment_owner (tenant_id, client_id, mapping_id, session_status, expires_at),
  KEY fk_android_enrollment_mapping (tenant_id, client_id, mapping_id),
  KEY fk_android_enrollment_policy (policy_revision_id),
  KEY fk_android_enrollment_user (created_by),
  CONSTRAINT fk_android_enrollment_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_android_enrollment_client FOREIGN KEY (tenant_id, client_id) REFERENCES clients(tenant_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_android_enrollment_mapping FOREIGN KEY (tenant_id, client_id, mapping_id)
    REFERENCES android_enterprise_mappings(tenant_id, client_id, id) ON DELETE CASCADE,
  CONSTRAINT fk_android_enrollment_policy FOREIGN KEY (policy_revision_id) REFERENCES android_policy_revisions(id) ON DELETE RESTRICT,
  CONSTRAINT fk_android_enrollment_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT ck_android_enrollment_public CHECK (public_id REGEXP '^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS android_device_operations (
  id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id             INT UNSIGNED NOT NULL,
  client_id             INT UNSIGNED NOT NULL,
  mapping_id            INT UNSIGNED NOT NULL,
  request_key           CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  device_resource_name  VARCHAR(256) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  device_id             VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  operation_type        ENUM('assign_policy','lock','reboot','wipe') NOT NULL,
  policy_revision_id    BIGINT UNSIGNED NULL,
  destructive           TINYINT(1) NOT NULL DEFAULT 0,
  confirmation_hash     CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  operation_status      ENUM('prepared','sending','pending','succeeded','failed','unknown','cancelled') NOT NULL DEFAULT 'prepared',
  provider_operation_name VARCHAR(384) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
  failure_code          VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
  retry_after_seconds   INT UNSIGNED NULL,
  attempt_count         INT UNSIGNED NOT NULL DEFAULT 0,
  created_by            INT UNSIGNED NULL,
  approved_by           INT UNSIGNED NULL,
  last_reconciled_at    DATETIME NULL,
  finished_at           DATETIME NULL,
  created_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_android_operation_request (tenant_id, request_key),
  KEY idx_android_operation_device (tenant_id, client_id, mapping_id, device_resource_name, operation_status),
  KEY fk_android_operation_mapping (tenant_id, client_id, mapping_id),
  KEY fk_android_operation_policy (policy_revision_id),
  KEY fk_android_operation_user (created_by),
  KEY fk_android_operation_approver (approved_by),
  CONSTRAINT fk_android_operation_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_android_operation_client FOREIGN KEY (tenant_id, client_id) REFERENCES clients(tenant_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_android_operation_mapping FOREIGN KEY (tenant_id, client_id, mapping_id)
    REFERENCES android_enterprise_mappings(tenant_id, client_id, id) ON DELETE CASCADE,
  CONSTRAINT fk_android_operation_policy FOREIGN KEY (policy_revision_id) REFERENCES android_policy_revisions(id) ON DELETE RESTRICT,
  CONSTRAINT fk_android_operation_user FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_android_operation_approver FOREIGN KEY (approved_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT ck_android_operation_request CHECK (request_key REGEXP '^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$'),
  CONSTRAINT ck_android_operation_confirmation CHECK (confirmation_hash REGEXP '^[0-9a-f]{64}$'),
  CONSTRAINT ck_android_operation_destructive CHECK (destructive IN (0,1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS android_security_alerts (
  id                    BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id             INT UNSIGNED NOT NULL,
  client_id             INT UNSIGNED NOT NULL,
  mapping_id            INT UNSIGNED NOT NULL,
  device_resource_name  VARCHAR(256) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_key            CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  category              ENUM('policy_noncompliance','device_posture','security_patch','encryption','provider') NOT NULL,
  severity              ENUM('info','warning','critical') NOT NULL,
  summary               VARCHAR(255) NOT NULL,
  alert_status          ENUM('open','resolved') NOT NULL DEFAULT 'open',
  provider_reason       VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
  first_seen_at         DATETIME NOT NULL,
  last_seen_at          DATETIME NOT NULL,
  resolved_at           DATETIME NULL,
  created_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_android_alert_source (tenant_id, device_resource_name, source_key),
  KEY idx_android_alert_owner (tenant_id, client_id, alert_status, severity, last_seen_at),
  KEY fk_android_alert_mapping (tenant_id, client_id, mapping_id),
  CONSTRAINT fk_android_alert_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_android_alert_client FOREIGN KEY (tenant_id, client_id) REFERENCES clients(tenant_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_android_alert_mapping FOREIGN KEY (tenant_id, client_id, mapping_id)
    REFERENCES android_enterprise_mappings(tenant_id, client_id, id) ON DELETE CASCADE,
  CONSTRAINT ck_android_alert_source CHECK (source_key REGEXP '^[0-9a-f]{64}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
