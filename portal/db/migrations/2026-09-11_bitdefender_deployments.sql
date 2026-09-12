/* 8 West IT RMM — migration: Bitdefender Phase 2D deployment ledger + jobs.job_type widen.

   Applied ONLY through the protected migration mechanism, which verifies this file's pinned
   checksums, takes a verified logical backup first, and writes a bounded receipt. Never import
   by hand. A migration artifact existing in this repository is NOT authorization to apply it.

   Three statements, in this order, and nothing else. No trigger, no event, no seed row, no
   feature activation.

   1. bitdefender_deployments — the deployment ledger. Milepost owns this record (founder ruling
      2026-09-11); the Security Gateway owns the provider identifiers and the final verdict.

      Note what is deliberately ABSENT: there is no column for an installation link, an installer
      URL, a GravityZone company, package or endpoint identifier, or any provider payload. The
      private installation link is read from the gateway and handed to one authenticated agent in
      one response; it is never written down. `package_ref` and `endpoint_ref` are the gateway's
      opaque references, which carry no provider meaning on their own.

      active_agent_id is a STORED generated column that is NULL in every terminal state and the
      agent id otherwise. Combined with the unique key below, the DATABASE prevents two
      overlapping deployments against the same endpoint — MySQL does not collide NULLs in a
      unique index, so any number of finished deployments coexist while at most one may be live.
      This is the containment guarantee, enforced below the application rather than in it.

      ticket_hash is the SHA-256 of the agent's one-shot ticket. The RAW ticket exists only in the
      job payload the agent claims — the same shape as lan_deploy storing a credential reference
      rather than a password. link_delivered_at is the consumption marker: the exchange is an
      atomic UPDATE guarded on it being NULL, so a replayed ticket finds nothing left to consume.

   2. bitdefender_deployment_events — the append-only transition history behind the technician's
      audit view. reason_code is a bounded code from the application's closed vocabulary; agent
      output is never stored, because agent output can contain the private installer URL.

   3. jobs.job_type — widened by exactly one appended value, 'bitdefender_install'. The existing
      sixteen production job kinds are preserved verbatim and in order. This is the same gap the
      Phase 6.1c i3 drill exposed: the application can know about a job type the dispatch table
      cannot store, and the first mint then dies at "Data truncated for column 'job_type'". An
      ENUM widen rewrites no job rows, re-applying the same MODIFY COLUMN is a no-op, and old
      portal code never produces the new value.

   Deploy order is safe either way: until the deployment gates are configured and a 1.25.0 agent
   advertises the capability, nothing can mint a bitdefender_install job at all. */

SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS bitdefender_deployments (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id INT UNSIGNED NOT NULL,
  agent_id INT UNSIGNED NOT NULL,
  package_ref VARCHAR(36) NOT NULL,
  package_name VARCHAR(255) NOT NULL,
  removes_competitors VARCHAR(16) NOT NULL DEFAULT 'unknown',
  state VARCHAR(32) NOT NULL DEFAULT 'requested',
  state_reason VARCHAR(80) NOT NULL DEFAULT '',
  job_id BIGINT UNSIGNED NULL,
  correlation_id VARCHAR(80) NOT NULL,
  idempotency_key VARCHAR(80) NOT NULL,
  requested_by INT UNSIGNED NOT NULL,
  ticket_hash CHAR(64) NOT NULL,
  link_issued_at DATETIME NULL,
  link_delivered_at DATETIME NULL,
  installer_exit_code INT NULL,
  endpoint_ref VARCHAR(35) NULL,
  match_confidence VARCHAR(16) NOT NULL DEFAULT 'none',
  active_agent_id INT UNSIGNED GENERATED ALWAYS AS (
    CASE WHEN state IN ('succeeded','failed','canceled','unknown') THEN NULL ELSE agent_id END
  ) STORED,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_bitdefender_deploy_idempotency (tenant_id, idempotency_key),
  UNIQUE KEY uq_bitdefender_deploy_active_agent (tenant_id, active_agent_id),
  KEY idx_bitdefender_deploy_agent (tenant_id, agent_id, id),
  KEY idx_bitdefender_deploy_state (tenant_id, state, id),
  CONSTRAINT fk_bitdefender_deployments_tenant_id FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_bitdefender_deployments_agent_id FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE RESTRICT,
  CONSTRAINT fk_bitdefender_deployments_job_id FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE SET NULL,
  CONSTRAINT fk_bitdefender_deployments_requested_by FOREIGN KEY (requested_by) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS bitdefender_deployment_events (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id INT UNSIGNED NOT NULL,
  deployment_id BIGINT UNSIGNED NOT NULL,
  from_state VARCHAR(32) NOT NULL,
  to_state VARCHAR(32) NOT NULL,
  reason_code VARCHAR(80) NOT NULL DEFAULT '',
  actor_user_id INT UNSIGNED NULL,
  source VARCHAR(16) NOT NULL DEFAULT 'portal',
  occurred_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_bitdefender_deploy_event_row (tenant_id, deployment_id, id),
  CONSTRAINT fk_bitdefender_deployment_events_tenant_id FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_bitdefender_deployment_events_deployment_id FOREIGN KEY (deployment_id) REFERENCES bitdefender_deployments(id) ON DELETE CASCADE,
  CONSTRAINT fk_bitdefender_deployment_events_actor_user_id FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE jobs
  MODIFY COLUMN job_type enum('powershell','cmd','restart','message','rustdesk_refresh','patch_scan','patch_install','patch_rollback','winget_scan','winget_install','rustdesk_update','lan_scan','wol_send','lan_deploy','host_isolate','host_isolate_lift','bitdefender_install') NOT NULL DEFAULT 'powershell';
