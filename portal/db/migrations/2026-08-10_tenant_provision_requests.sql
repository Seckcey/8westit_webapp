/*
  Milepost automated MSP provisioning: durable exact idempotency receipts.

  Applied ONLY through the protected migration mechanism as the fixed
  tenant_provision_requests catalog entry. Never import this file by hand.

  The table is a global control-plane ledger, not tenant-owned application data. A receipt binds one
  producer correlation id, frozen request digest, exact slug/name, and registry row. Three unique
  keys serialize same-correlation and same-tenant/slug races. ON DELETE RESTRICT preserves the
  permanent evidence; Milepost lifecycle never deletes tenant rows.

  The channel remains DEFAULT-OFF in config and the endpoint remains pool-only. Creating this table
  alone enables no behavior and inserts no rows.
*/

SET NAMES utf8mb4;

CREATE TABLE IF NOT EXISTS tenant_provision_requests (
  correlation_id VARCHAR(64)  CHARACTER SET ascii   COLLATE ascii_bin   NOT NULL,
  request_hash   CHAR(64)     CHARACTER SET ascii   COLLATE ascii_bin   NOT NULL,
  tenant_id      INT UNSIGNED                                         NOT NULL,
  slug           VARCHAR(64)  CHARACTER SET ascii   COLLATE ascii_bin   NOT NULL,
  name           VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
  created_at     DATETIME                                             NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (correlation_id),
  UNIQUE KEY uq_tenant_provision_tenant (tenant_id),
  UNIQUE KEY uq_tenant_provision_slug (slug),
  CONSTRAINT fk_tenant_provision_requests_tenant
    FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
