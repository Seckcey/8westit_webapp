/* Milepost — install over the network: portal foundations (2026-12-04).

   Append lan_install after all 19 shipped job types, add per-target results and
   per-job encrypted account storage, and record optional usage on stored accounts.
   There is no backfill. Existing ENUM ordinals and stored account bytes are preserved.

   MySQL 8.0.46: neither jobs nor lan_deploy_creds has a CHECK constraint in the
   predecessor schema. Modifying a column on a table with an enforced CHECK can
   require COPY. This trailing ENUM addition keeps its one-byte width, and the two
   nullable usage columns append together. ALGORITHM=INSTANT is a deliberate fail-fast
   choice. An unsupported ALTER fails before changing its table. If the migration
   fails, correct the cause and retry it from the top. The ENUM MODIFY is idempotent,
   both CREATEs use IF NOT EXISTS, and the final ALTER adds both columns atomically.
   Apply through deploy.sh --migrate after the database backup. */

SET NAMES utf8mb4;
SET time_zone = '+00:00';

ALTER TABLE jobs
  MODIFY COLUMN job_type ENUM('powershell','cmd','restart','message','rustdesk_refresh',
                              'patch_scan','patch_install','patch_rollback',
                              'winget_scan','winget_install','rustdesk_update',
                              'lan_scan','wol_send','lan_deploy','host_isolate','host_isolate_lift',
                              'bitdefender_install','linux_operation','macos_operation','lan_install')
    NOT NULL DEFAULT 'powershell',
  ALGORITHM=INSTANT;

CREATE TABLE IF NOT EXISTS lan_install_targets (
  id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
  job_id            INT UNSIGNED NOT NULL,
  client_id         INT UNSIGNED NOT NULL,
  node_id           INT UNSIGNED NULL,
  ip                VARCHAR(15) NOT NULL,
  mac               VARCHAR(17) NULL,
  host_name         VARCHAR(255) NULL,
  state             ENUM('queued','checking','copying','starting','installing','installed','failed','skipped')
                    NOT NULL DEFAULT 'queued',
  reason_code       VARCHAR(40) NULL,
  detail            VARCHAR(200) NULL,
  msi_exit          INT NULL,
  cleanup           ENUM('none','done','left') NOT NULL DEFAULT 'none',
  started_at        DATETIME NULL,
  finished_at       DATETIME NULL,
  enrolled_agent_id INT UNSIGNED NULL,
  PRIMARY KEY (id),
  UNIQUE KEY uq_lan_install_targets_job_ip (job_id, ip),
  KEY idx_lan_install_targets_client_ip_id (client_id, ip, id),
  CONSTRAINT fk_lan_install_targets_job_id FOREIGN KEY (job_id)
    REFERENCES jobs(id) ON DELETE CASCADE,
  CONSTRAINT fk_lan_install_targets_client_id FOREIGN KEY (client_id)
    REFERENCES clients(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS lan_install_job_secrets (
  job_id     INT UNSIGNED NOT NULL,
  username   VARCHAR(128) NOT NULL,
  secret_enc VARBINARY(512) NOT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (job_id),
  CONSTRAINT fk_lan_install_job_secrets_job_id FOREIGN KEY (job_id)
    REFERENCES jobs(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE lan_deploy_creds
  ADD COLUMN last_used_at DATETIME NULL,
  ADD COLUMN last_used_job_id INT UNSIGNED NULL,
  ALGORITHM=INSTANT;
