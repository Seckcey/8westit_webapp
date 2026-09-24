/* Native pilot operations: append explicit platform jobs and retain authorization receipts.
   No Windows value changes, activation, endpoint command, or customer binding changes. */
SET NAMES utf8mb4;
SET time_zone = '+00:00';

ALTER TABLE jobs MODIFY COLUMN job_type enum('powershell','cmd','restart','message','rustdesk_refresh','patch_scan','patch_install','patch_rollback','winget_scan','winget_install','rustdesk_update','lan_scan','wol_send','lan_deploy','host_isolate','host_isolate_lift','bitdefender_install','linux_operation','macos_operation') NOT NULL DEFAULT 'powershell';

CREATE TABLE IF NOT EXISTS native_job_requests (
  id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id INT UNSIGNED NOT NULL,
  client_id INT UNSIGNED NOT NULL,
  agent_id INT UNSIGNED NOT NULL,
  requested_by INT UNSIGNED NOT NULL,
  request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  operation VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  payload_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  job_id INT UNSIGNED NULL,
  canceled_at DATETIME NULL,
  expires_at DATETIME NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_native_request (tenant_id, requested_by, request_key),
  UNIQUE KEY uq_native_job (job_id),
  KEY ix_native_agent (tenant_id, agent_id, created_at),
  CONSTRAINT fk_native_req_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_native_req_client FOREIGN KEY (tenant_id, client_id) REFERENCES clients(tenant_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_native_req_agent FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE CASCADE,
  CONSTRAINT fk_native_req_user FOREIGN KEY (requested_by) REFERENCES users(id) ON DELETE RESTRICT,
  CONSTRAINT fk_native_req_job FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE IF NOT EXISTS native_telemetry_latest (
  tenant_id INT UNSIGNED NOT NULL,
  agent_id INT UNSIGNED NOT NULL,
  client_id INT UNSIGNED NOT NULL,
  binding_since DATETIME NOT NULL,
  data_json MEDIUMTEXT NOT NULL,
  received_at DATETIME NOT NULL,
  PRIMARY KEY (tenant_id, agent_id),
  CONSTRAINT fk_native_telemetry_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_native_telemetry_client FOREIGN KEY (tenant_id, client_id) REFERENCES clients(tenant_id, id) ON DELETE RESTRICT,
  CONSTRAINT fk_native_telemetry_agent FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
