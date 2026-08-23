/*
  Milepost — Smarter Alerts v1 workflow foundation.
  Additive and tenant-owned. It changes no alert lifecycle row and creates no assignment or mute
  by itself. The generic source key lets endpoint, SNMP availability, and SNMP interface alerts
  share one technician workflow without adding nullable workflow columns to three alert tables.
*/
SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS alert_workflows (
  tenant_id        INT UNSIGNED NOT NULL,
  source_type      ENUM('endpoint','network','network_rule') NOT NULL,
  source_id        BIGINT UNSIGNED NOT NULL,
  assigned_user_id INT UNSIGNED NULL,
  muted_until      DATETIME NULL,
  muted_by         INT UNSIGNED NULL,
  updated_by       INT UNSIGNED NULL,
  created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (tenant_id, source_type, source_id),
  KEY idx_alertworkflow_assignee (assigned_user_id, tenant_id, updated_at),
  KEY idx_alertworkflow_muted (tenant_id, muted_until),
  KEY idx_alertworkflow_mutedby (muted_by),
  KEY idx_alertworkflow_updatedby (updated_by),
  CONSTRAINT fk_alertworkflow_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_alertworkflow_assignee FOREIGN KEY (assigned_user_id) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_alertworkflow_mutedby FOREIGN KEY (muted_by) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_alertworkflow_updatedby FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
