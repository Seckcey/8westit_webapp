-- Additive agent update policy. Activation and intentional hold seeding are separate.
SET NAMES utf8mb4;
SET time_zone = '+00:00';

ALTER TABLE agents
  ADD COLUMN update_held TINYINT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN update_hold_reason VARCHAR(255) NOT NULL DEFAULT '',
  ADD COLUMN update_policy_revision BIGINT UNSIGNED NOT NULL DEFAULT 0,
  ADD COLUMN update_policy_changed_at DATETIME NULL;

CREATE TABLE agent_auto_updates (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id INT UNSIGNED NOT NULL,
  client_id INT UNSIGNED NOT NULL,
  agent_id INT UNSIGNED NOT NULL,
  platform VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  target_version VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  release_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  payload_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  job_id INT UNSIGNED NULL,
  superseded_job_id INT UNSIGNED NULL,
  superseded_by BIGINT UNSIGNED NULL,
  superseded_at DATETIME NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_auto_update_release (tenant_id,agent_id,platform,target_version),
  UNIQUE KEY uq_auto_update_job (job_id),
  KEY ix_auto_update_client (tenant_id,client_id),
  KEY ix_auto_update_agent (agent_id),
  KEY ix_auto_update_superseded (superseded_by),
  CONSTRAINT fk_auto_update_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_auto_update_client FOREIGN KEY (tenant_id,client_id) REFERENCES clients(tenant_id,id) ON DELETE RESTRICT,
  CONSTRAINT fk_auto_update_agent FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE CASCADE,
  CONSTRAINT fk_auto_update_job FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE RESTRICT,
  CONSTRAINT fk_auto_update_successor FOREIGN KEY (superseded_by) REFERENCES agent_auto_updates(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
