/* Additive, default-off alert workflow ledger. Apply only through an approved protected migration. */
SET NAMES utf8mb4;
SET time_zone = '+00:00';

ALTER TABLE westy_diag_sessions ADD COLUMN workflow_key CHAR(36) NULL;

CREATE TABLE IF NOT EXISTS westy_alert_workflows (
  id CHAR(36) NOT NULL,
  tenant_id INT UNSIGNED NOT NULL,
  alert_id INT UNSIGNED NOT NULL,
  agent_id INT UNSIGNED NOT NULL,
  session_id INT UNSIGNED NOT NULL,
  tenant_slug VARCHAR(100) NOT NULL,
  customer_id CHAR(36) NOT NULL,
  remote_version INT UNSIGNED NOT NULL DEFAULT 0,
  remote_state VARCHAR(24) NOT NULL DEFAULT 'unclaimed',
  ticket_id INT UNSIGNED NULL,
  ticket_url VARCHAR(255) NULL,
  pending_payload MEDIUMTEXT NULL,
  attempts INT UNSIGNED NOT NULL DEFAULT 0,
  next_attempt_at DATETIME NULL,
  last_error VARCHAR(100) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_westy_workflow_alert (tenant_id, alert_id),
  UNIQUE KEY uq_westy_workflow_session (session_id),
  KEY idx_westy_workflow_agent (agent_id),
  CONSTRAINT fk_westy_workflow_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_westy_workflow_session FOREIGN KEY (session_id) REFERENCES westy_diag_sessions(id) ON DELETE RESTRICT,
  CONSTRAINT fk_westy_workflow_agent FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
