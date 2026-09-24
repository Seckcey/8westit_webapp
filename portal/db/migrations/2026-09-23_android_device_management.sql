/* Android Management API read-only inventory foundation (2026-09-23).

   This additive migration stores no Google credential or enrollment token. A mapping binds one
   Google enterprise resource to exactly one Milepost tenant and one canonical managed customer.
   Provider verification is evidence from a successful devices.list response, not a setup flag.
   No policy, enrollment, command, remote-control, or device-delete surface is created here.

   AUTHORIZATION: this file is not authorization to apply a production migration. Use the
   Android-specific protected applier after backup and exact release verification. */

SET NAMES utf8mb4;
SET time_zone = '+00:00';

/* Enables a database-enforced tenant/customer ownership foreign key. The existing id primary
   key makes these values inherently unique; this named key supplies the required FK ordering. */
ALTER TABLE clients ADD UNIQUE KEY uq_clients_tenant_id (tenant_id, id);

CREATE TABLE IF NOT EXISTS android_enterprise_mappings (
  id                    INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id             INT UNSIGNED NOT NULL,
  client_id             INT UNSIGNED NOT NULL,
  suite_customer_id     CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  binding_ref           VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  enterprise_name       VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  connection_ref        VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'default',
  provider_verified_at  DATETIME NULL,
  last_sync_status      ENUM('never','ok','failed') NOT NULL DEFAULT 'never',
  last_sync_error       VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
  last_sync_started_at  DATETIME NULL,
  last_sync_finished_at DATETIME NULL,
  sync_revision         BIGINT UNSIGNED NOT NULL DEFAULT 0,
  created_by            INT UNSIGNED NULL,
  created_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_android_enterprise_name (enterprise_name),
  UNIQUE KEY uq_android_binding_ref (binding_ref),
  UNIQUE KEY uq_android_mapping_owner (tenant_id, client_id, enterprise_name),
  UNIQUE KEY uq_android_mapping_tenant_id (tenant_id, id),
  UNIQUE KEY uq_android_mapping_tenant_client_id (tenant_id, client_id, id),
  KEY idx_android_mapping_client (tenant_id, client_id),
  KEY fk_android_mapping_user (created_by),
  CONSTRAINT ck_android_enterprise_name CHECK (
    enterprise_name REGEXP '^enterprises/[A-Za-z0-9._-]{1,100}$'
  ),
  CONSTRAINT ck_android_connection_ref CHECK (
    connection_ref REGEXP '^[a-z][a-z0-9_-]{0,63}$'
  ),
  CONSTRAINT ck_android_binding_ref CHECK (
    binding_ref REGEXP '^[a-z][a-z0-9_-]{0,63}$'
  ),
  CONSTRAINT ck_android_customer_id CHECK (
    suite_customer_id REGEXP '^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$'
  ),
  CONSTRAINT ck_android_sync_revision CHECK (sync_revision >= 0),
  CONSTRAINT fk_android_mapping_tenant FOREIGN KEY (tenant_id)
    REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_android_mapping_client FOREIGN KEY (tenant_id, client_id)
    REFERENCES clients(tenant_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_android_mapping_user FOREIGN KEY (created_by)
    REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS android_devices (
  id                       BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id                INT UNSIGNED NOT NULL,
  client_id                INT UNSIGNED NOT NULL,
  mapping_id               INT UNSIGNED NOT NULL,
  resource_name            VARCHAR(256) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  device_id                VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  display_name             VARCHAR(128) NOT NULL DEFAULT '',
  manufacturer             VARCHAR(128) NOT NULL DEFAULT '',
  model                    VARCHAR(128) NOT NULL DEFAULT '',
  serial_number            VARCHAR(128) NOT NULL DEFAULT '',
  management_mode          VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
  desired_state            VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
  applied_state            VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
  policy_compliant         TINYINT(1) NULL,
  api_level                INT UNSIGNED NULL,
  enrollment_time          DATETIME NULL,
  last_status_report_at    DATETIME NULL,
  last_policy_sync_at      DATETIME NULL,
  inventory_state          ENUM('reported','missing') NOT NULL DEFAULT 'reported',
  first_seen_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen_in_sync_at     DATETIME NOT NULL,
  missing_since            DATETIME NULL,
  updated_at               DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_android_device_resource (resource_name),
  UNIQUE KEY uq_android_device_owner_resource (tenant_id, client_id, resource_name),
  KEY idx_android_devices_customer (tenant_id, client_id, inventory_state, last_status_report_at),
  KEY fk_android_device_mapping (tenant_id, client_id, mapping_id),
  CONSTRAINT ck_android_device_resource CHECK (
    resource_name REGEXP '^enterprises/[A-Za-z0-9._-]{1,100}/devices/[A-Za-z0-9._-]{1,128}$'
  ),
  CONSTRAINT ck_android_device_compliance CHECK (policy_compliant IS NULL OR policy_compliant IN (0,1)),
  CONSTRAINT fk_android_device_tenant FOREIGN KEY (tenant_id)
    REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_android_device_client FOREIGN KEY (tenant_id, client_id)
    REFERENCES clients(tenant_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_android_device_mapping FOREIGN KEY (tenant_id, client_id, mapping_id)
    REFERENCES android_enterprise_mappings(tenant_id, client_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
