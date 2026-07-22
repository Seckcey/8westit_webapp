/* Milepost — LAN push-deploy (PR 2): lan_deploy job type + deploy-credential store (2026-07-23).

   Two additive changes for the push-deploy feature (agent silently installs Milepost on peer
   Windows machines, queued from the Network page; everything sits behind the DEFAULT-OFF
   `lan_deploy.enabled` config gate, independent of `lan_discovery.enabled`):

   1. jobs.job_type gains 'lan_deploy', APPENDED AT THE END of the ENUM — instant metadata-only
      change on MySQL 8 (precedent: 2026-07-09_rustdesk_reliability.sql). The portal-side grace
      class is 90 minutes (api/jobs.php) — MSI copy + remote install can take tens of minutes.

   2. New table lan_deploy_creds: OPTIONAL per-client deploy accounts a technician stores so
      pushes can run unattended. secret_enc is AES-256-GCM (12-byte IV || 16-byte tag ||
      ciphertext) under a key derived solely from app_secret
      (hash_hkdf('sha256', app_secret, 32, 'milepost:lan-deploy-creds:v1')) — raw passwords are
      never stored, never re-displayed, and are decrypted ONLY into the lan_deploy claim
      response at the moment an agent claims the job (api/jobs.php; the jobs row keeps just the
      cred_ref id). client_id CASCADE: deleting a client destroys its deploy credentials.
      ROTATION: an app_secret rotation invalidates every stored credential by construction
      (decryption fails closed = the job errors, never a wrong password) — re-enter credentials
      after any app_secret rotation; that is the documented, acceptable cost of keying this to
      app_secret (the same trust class as the Phase 1D install tickets).

   MySQL 8.0.46 (Percona) compatible: plain statements. Block comments so a pasted application
   cannot break on lost newlines.

   AUTHORIZATION: this artifact existing in the repo is NOT authorization to apply it. Applying
   it in production requires the separately approved mechanism (founder-executed, after a
   verified backup — precedent: the 2026-07-04 script-metadata migration, roadmap Phase 1E row). */

SET NAMES utf8mb4;
SET time_zone = '+00:00';

ALTER TABLE jobs
  MODIFY job_type ENUM('powershell','cmd','restart','message','rustdesk_refresh',
                       'patch_scan','patch_install','patch_rollback',
                       'winget_scan','winget_install','rustdesk_update',
                       'lan_scan','wol_send','lan_deploy')
  NOT NULL DEFAULT 'powershell';

CREATE TABLE IF NOT EXISTS lan_deploy_creds (
  id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
  client_id   INT UNSIGNED NOT NULL,
  label       VARCHAR(64)  NOT NULL DEFAULT '',        -- "domain admin", "workstation local admin"
  username    VARCHAR(128) NOT NULL DEFAULT '',        -- DOMAIN\user, .\user, or user@domain
  secret_enc  VARBINARY(512) NOT NULL,                 -- AES-256-GCM (iv || tag || ciphertext)
  created_by  INT UNSIGNED NULL,
  created_at  DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_lan_cred_client_label (client_id, label),
  CONSTRAINT fk_lan_cred_client FOREIGN KEY (client_id)
    REFERENCES clients(id) ON DELETE CASCADE,
  CONSTRAINT fk_lan_cred_user FOREIGN KEY (created_by)
    REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
