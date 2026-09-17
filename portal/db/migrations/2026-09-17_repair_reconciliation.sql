/* Additive operator receipts. Does not close jobs or activate repair execution. */
SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS repair_reconciliations (
  job_id INT UNSIGNED NOT NULL,
  tenant_id INT UNSIGNED NOT NULL,
  agent_id INT UNSIGNED NOT NULL,
  client_id INT UNSIGNED NOT NULL,
  customer_id CHAR(36) NOT NULL,
  actor_id INT UNSIGNED NOT NULL,
  evidence_job_id INT UNSIGNED NOT NULL,
  review_fingerprint CHAR(64) NOT NULL,
  job_sha256 CHAR(64) NOT NULL,
  evidence_sha256 CHAR(64) NOT NULL,
  job_picked_at DATETIME NOT NULL,
  boot_at DATETIME NOT NULL,
  observed_at DATETIME NOT NULL,
  disposition VARCHAR(32) NOT NULL DEFAULT 'ended_result_unknown',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (job_id),
  KEY idx_reconciliation_device (tenant_id,agent_id),
  CONSTRAINT fk_reconciliation_job FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE RESTRICT,
  CONSTRAINT fk_reconciliation_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_reconciliation_agent FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE RESTRICT,
  CONSTRAINT fk_reconciliation_actor FOREIGN KEY (actor_id) REFERENCES users(id) ON DELETE RESTRICT,
  CONSTRAINT fk_reconciliation_evidence FOREIGN KEY (evidence_job_id) REFERENCES jobs(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
