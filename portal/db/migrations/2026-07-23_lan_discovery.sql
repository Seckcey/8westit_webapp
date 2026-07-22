/* Milepost — LAN discovery (PR 1): discovered-nodes table + two job types (2026-07-23).

   Two additive changes for the LAN discovery feature (agent-side subnet scan reports +
   Wake-on-LAN jobs; the whole feature sits behind the DEFAULT-OFF `lan_discovery.enabled`
   config gate):

   1. jobs.job_type gains 'lan_scan' (on-demand subnet scan) and 'wol_send' (Wake-on-LAN
      magic packet), APPENDED AT THE END of the ENUM — an instant metadata-only change on
      MySQL 8 (precedent: 2026-07-09_rustdesk_reliability.sql). Push-deploy ('lan_deploy')
      is deliberately NOT here: it is PR 2 and gets its own reviewed migration.

   2. New table lan_nodes: hosts discovered by agent subnet scans. Upsert identity is
      application-side (lib/lan.php): (client_id, mac) when the MAC is known, else
      (client_id, ip) — a UNIQUE key cannot express that fallback, so the table carries
      ordinary indexes only and lib/lan.php owns the dedup. agent_id is the LAST REPORTING
      scanner (a network can have several Milepost agents over time); matched_agent_id links
      a discovered node to an enrolled agent (same client, same local_ip) so the UI can badge
      "already managed" instead of offering actions for it.

   MySQL 8.0.46 (Percona) compatible: plain statements (no IF NOT EXISTS on ALTER). Written
   with block comments so a pasted application cannot break on lost newlines.

   AUTHORIZATION: this artifact existing in the repo is NOT authorization to apply it.
   Applying it in production requires the separately approved mechanism (founder-executed,
   after a verified backup — precedent: the 2026-07-04 script-metadata migration, roadmap
   Phase 1E row). */

SET NAMES utf8mb4;
SET time_zone = '+00:00';

ALTER TABLE jobs
  MODIFY job_type ENUM('powershell','cmd','restart','message','rustdesk_refresh',
                       'patch_scan','patch_install','patch_rollback',
                       'winget_scan','winget_install','rustdesk_update',
                       'lan_scan','wol_send')
  NOT NULL DEFAULT 'powershell';

CREATE TABLE IF NOT EXISTS lan_nodes (
  id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
  client_id        INT UNSIGNED NULL,                 -- copied from the reporting agent
  agent_id         INT UNSIGNED NOT NULL,             -- last scanner that reported this node
  ip               VARCHAR(45)  NOT NULL DEFAULT '',
  mac              VARCHAR(17)  NOT NULL DEFAULT '',  -- normalized AA:BB:CC:DD:EE:FF ('' = unknown)
  hostname         VARCHAR(128) NOT NULL DEFAULT '',
  os_guess         VARCHAR(16)  NOT NULL DEFAULT '',  -- windows | windows? | linux/ssh | other
  open_ports       VARCHAR(64)  NOT NULL DEFAULT '',  -- csv subset of 22,445,3389,5900
  is_online        TINYINT(1)   NOT NULL DEFAULT 1,
  is_gateway       TINYINT(1)   NOT NULL DEFAULT 0,
  matched_agent_id INT UNSIGNED NULL,                 -- set when the node is an enrolled agent
  first_seen_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  last_seen_at     DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  KEY idx_lan_client_mac (client_id, mac),
  KEY idx_lan_client_ip  (client_id, ip),
  KEY idx_lan_agent (agent_id),
  KEY idx_lan_seen  (last_seen_at),
  CONSTRAINT fk_lan_client FOREIGN KEY (client_id)
    REFERENCES clients(id) ON DELETE SET NULL,
  CONSTRAINT fk_lan_agent FOREIGN KEY (agent_id)
    REFERENCES agents(id) ON DELETE CASCADE,
  CONSTRAINT fk_lan_matched FOREIGN KEY (matched_agent_id)
    REFERENCES agents(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
