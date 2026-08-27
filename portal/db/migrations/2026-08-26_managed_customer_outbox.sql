/*
  Milepost — suite customer identity + durable customer-directory outbox.

  ADDITIVE and backward-compatible. Existing clients remain NULL/version 0 until an ordinary
  lifecycle action adopts them; all new ordinary clients receive an application-generated,
  lower-case UUIDv4. The reserved reclaim client remains NULL/version 0 forever.

  The outbox intentionally has no foreign key to clients. Its frozen active/inactive lifecycle
  must survive client deletion. Applying this migration performs no HTTP request and delivery stays
  DEFAULT OFF until managed_customer_dispatch.enabled is explicitly enabled in server-only config.
*/
SET NAMES utf8mb4;
SET time_zone = '+00:00';

ALTER TABLE clients
  ADD COLUMN suite_customer_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL AFTER notes,
  ADD COLUMN suite_customer_version INT UNSIGNED NOT NULL DEFAULT 0 AFTER suite_customer_id,
  ADD UNIQUE KEY uq_clients_suite_customer_id (suite_customer_id),
  ADD CONSTRAINT chk_clients_suite_customer_pair CHECK (
    (suite_customer_id IS NULL AND suite_customer_version = 0)
    OR (suite_customer_id IS NOT NULL AND suite_customer_version > 0)
  );

CREATE TABLE IF NOT EXISTS managed_customer_outbox (
  id                   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id            INT UNSIGNED NOT NULL,
  suite_customer_id    CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  event_id             CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  source_version       INT UNSIGNED NOT NULL,
  status               ENUM('active','inactive') NOT NULL,
  payload_json         MEDIUMTEXT NOT NULL,
  attempts             INT UNSIGNED NOT NULL DEFAULT 0,
  max_attempts         INT UNSIGNED NOT NULL DEFAULT 10,
  last_error           VARCHAR(64) NOT NULL DEFAULT '',
  last_http_status     SMALLINT UNSIGNED NULL,
  next_attempt_at      DATETIME NOT NULL,
  delivered_at         DATETIME NULL,
  dead_lettered_at     DATETIME NULL,
  created_at           DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_managed_customer_event (event_id),
  UNIQUE KEY uq_managed_customer_version (suite_customer_id, source_version),
  KEY ix_managed_customer_due
    (tenant_id, delivered_at, dead_lettered_at, next_attempt_at, id),
  CONSTRAINT fk_managed_customer_outbox_tenant
    FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT chk_managed_customer_source_version CHECK (source_version > 0),
  CONSTRAINT chk_managed_customer_attempts CHECK (max_attempts > 0 AND attempts <= max_attempts)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
