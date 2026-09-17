/* Additive repair coordination. No activation, approval, job, or financial writes. */
SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS repair_executions (
  generation BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id INT UNSIGNED NOT NULL,
  agent_id INT UNSIGNED NOT NULL,
  client_id INT UNSIGNED NULL,
  customer_id CHAR(36) NULL,
  job_id INT UNSIGNED NOT NULL,
  owner_token CHAR(64) NOT NULL,
  owner_kind VARCHAR(24) NOT NULL,
  subject_id INT UNSIGNED NULL,
  session_id INT UNSIGNED NULL,
  script_sha256 CHAR(64) NOT NULL,
  approval_fingerprint CHAR(64) NULL,
  expires_at DATETIME NOT NULL,
  delivered_at DATETIME NULL,
  refused_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (generation),
  UNIQUE KEY uq_repair_job (job_id),
  UNIQUE KEY uq_repair_owner (owner_token),
  KEY idx_repair_device (tenant_id,agent_id,generation),
  CONSTRAINT fk_repair_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_repair_agent FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE RESTRICT,
  CONSTRAINT fk_repair_job FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS repair_observations (
  generation BIGINT UNSIGNED NOT NULL,
  observed_at DATETIME NOT NULL,
  healthy TINYINT UNSIGNED NOT NULL,
  PRIMARY KEY (generation,observed_at),
  CONSTRAINT fk_repair_observation_execution FOREIGN KEY (generation) REFERENCES repair_executions(generation) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS westy_repair_attempts (
  workflow_id CHAR(36) NOT NULL,
  tenant_id INT UNSIGNED NOT NULL,
  automation_run_id INT UNSIGNED NOT NULL,
  script_sha256 CHAR(64) NOT NULL,
  state VARCHAR(24) NOT NULL DEFAULT 'dispatched',
  reason VARCHAR(64) NOT NULL DEFAULT 'none',
  healthy_since DATETIME NULL,
  last_evidence_at DATETIME NULL,
  verified_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (workflow_id),
  UNIQUE KEY uq_westy_repair_run (automation_run_id),
  CONSTRAINT fk_westy_repair_workflow FOREIGN KEY (workflow_id) REFERENCES westy_alert_workflows(id) ON DELETE RESTRICT,
  CONSTRAINT fk_westy_repair_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_westy_repair_run FOREIGN KEY (automation_run_id) REFERENCES automation_runs(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
