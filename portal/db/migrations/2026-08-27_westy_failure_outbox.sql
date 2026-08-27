/*
  Milepost — Westy provider health + dedicated Safeharbor failure outbox.

  ADDITIVE and backward-compatible. This migration records no provider call and sends no network
  request. Delivery remains DEFAULT OFF until the server-only transport, tenant allowlist, exact
  service allowlist, receiver identity, and shared secret are deliberately provisioned.

  This outbox is intentionally separate from svc_outbox and managed_customer_outbox. Its frozen
  wire vocabulary contains only `event=failure`; success/recovery has no outbox representation and
  therefore cannot close or resolve a Safeharbor ticket.
*/
SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS westy_provider_health (
  tenant_id             INT UNSIGNED NOT NULL,
  provider              VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  model                 VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  surface               VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  health_state          ENUM('healthy','failing') NOT NULL DEFAULT 'healthy',
  consecutive_failures  INT UNSIGNED NOT NULL DEFAULT 0,
  first_failure_at      DATETIME NULL,
  last_failure_at       DATETIME NULL,
  last_success_at       DATETIME NULL,
  last_occurred_at      DATETIME NULL,
  last_failure_event_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,
  updated_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (tenant_id, provider, model, surface),
  CONSTRAINT fk_westy_provider_health_tenant
    FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT chk_westy_provider_surface CHECK (surface = 'westy_chat'),
  CONSTRAINT chk_westy_provider_failure_shape CHECK (
    (health_state = 'healthy' AND consecutive_failures = 0 AND first_failure_at IS NULL)
    OR
    (health_state = 'failing' AND consecutive_failures > 0 AND first_failure_at IS NOT NULL
      AND last_failure_at IS NOT NULL AND last_occurred_at IS NOT NULL
      AND last_failure_event_id IS NOT NULL)
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS westy_failure_outbox (
  id                 BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id          INT UNSIGNED NOT NULL,
  event_id           CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  payload_json       MEDIUMTEXT NOT NULL,
  payload_sha256     CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  attempts           INT UNSIGNED NOT NULL DEFAULT 0,
  max_attempts       INT UNSIGNED NOT NULL DEFAULT 10,
  last_error         VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
  last_http_status   SMALLINT UNSIGNED NULL,
  next_attempt_at    DATETIME NOT NULL,
  delivered_at       DATETIME NULL,
  dead_lettered_at   DATETIME NULL,
  created_at         DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_westy_failure_event (event_id),
  KEY ix_westy_failure_due
    (tenant_id, delivered_at, dead_lettered_at, next_attempt_at, id),
  CONSTRAINT fk_westy_failure_outbox_tenant
    FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT chk_westy_failure_attempts CHECK (max_attempts > 0 AND attempts <= max_attempts),
  CONSTRAINT chk_westy_failure_payload_hash CHECK (
    payload_sha256 REGEXP '^[0-9a-f]{64}$'
  )
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
