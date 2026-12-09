-- Trailing ENUM values preserve every historical ordinal and the default.
SET NAMES utf8mb4;
SET time_zone = '+00:00';

ALTER TABLE jobs
  MODIFY COLUMN job_type ENUM('powershell','cmd','restart','message','rustdesk_refresh',
                              'patch_scan','patch_install','patch_rollback',
                              'winget_scan','winget_install','rustdesk_update',
                              'lan_scan','wol_send','lan_deploy','host_isolate','host_isolate_lift',
                              'bitdefender_install','linux_operation','macos_operation','lan_install',
                              'file_push','file_pull')
    NOT NULL DEFAULT 'powershell',
  ALGORITHM=INSTANT;

CREATE TABLE IF NOT EXISTS file_transfers (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id        INT UNSIGNED NOT NULL,
  agent_id         INT UNSIGNED NULL,
  requester_id     INT UNSIGNED NULL,
  direction        ENUM('push','pull') NOT NULL,
  state            ENUM('uploading','queued','delivering','receiving','ready','downloaded','done','failed','expired') NOT NULL,
  job_id           INT UNSIGNED NULL,
  file_name        VARCHAR(120) NOT NULL,
  remote_path      VARCHAR(240) NULL,
  file_bytes       INT UNSIGNED NULL,
  stored_bytes     INT UNSIGNED NOT NULL DEFAULT 0,
  last_chunk_bytes INT UNSIGNED NOT NULL DEFAULT 0,
  sha256           CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  storage_name     CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  reason_code      VARCHAR(40) NULL,
  created_at       DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_progress_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
  expires_at       DATETIME NOT NULL,
  finished_at      DATETIME NULL,
  downloaded_at    DATETIME NULL,
  purged_at        DATETIME NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_file_transfers_job (job_id),
  UNIQUE KEY uq_file_transfers_storage (tenant_id, storage_name),
  KEY idx_file_transfers_expiry (tenant_id, purged_at, expires_at, id),
  KEY idx_file_transfers_idle (tenant_id, state, last_progress_at, id),
  KEY idx_file_transfers_agent (tenant_id, agent_id, state),
  KEY idx_file_transfers_state (tenant_id, state),
  CONSTRAINT fk_file_transfers_tenant_id FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_file_transfers_agent_id FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE SET NULL,
  CONSTRAINT fk_file_transfers_requester_id FOREIGN KEY (requester_id) REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_file_transfers_job_id FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
