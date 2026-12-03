-- up: ordinary refusals precede enrollment, so this table belongs to the platform.
CREATE TABLE IF NOT EXISTS enroll_refusals (
  agent_uid             CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  reason                VARCHAR(40) CHARACTER SET ascii NOT NULL,
  hostname              VARCHAR(128) NOT NULL,
  os_name               VARCHAR(128) NOT NULL,
  agent_version         VARCHAR(32) NOT NULL,
  last_ip               VARCHAR(45) CHARACTER SET ascii NOT NULL,
  first_seen_at         DATETIME NOT NULL,
  last_seen_at          DATETIME NOT NULL,
  refusal_count         INT UNSIGNED NOT NULL,
  last_audited_at       DATETIME NULL,
  burst_started_at      DATETIME NULL,
  burst_count           INT UNSIGNED NOT NULL DEFAULT 0,
  parked_at             DATETIME NULL,
  park_window_started_at DATETIME NULL,
  park_window_count     INT UNSIGNED NOT NULL DEFAULT 0,
  park_disabled         TINYINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (agent_uid),
  KEY idx_enroll_refusals_ip_burst (last_ip, burst_started_at),
  KEY idx_enroll_refusals_seen (last_seen_at),
  CONSTRAINT ck_enroll_refusals_uid CHECK (agent_uid = LOWER(agent_uid))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- down (manual, only if the release is abandoned)
-- DROP TABLE IF EXISTS enroll_refusals;
