-- Multi-computer script runs, slice 1. MySQL 8.0.12+ / InnoDB.
-- Apply only in the approved stopped-portal deploy.sh --migrate window.
-- Down/rollback: retain these additive tables, nullable column and indexes.
-- Roll code back only while there are no linked jobs, or use compatible runtime
-- with admission disabled and preserve receipts/history. No destructive down SQL.
-- DDL commits independently. Reruns resume missing column/index additions; existing
-- jobs definitions are verified. CREATE IF NOT EXISTS does not validate table drift.
SET NAMES utf8mb4;
SET time_zone = '+00:00';

DROP PROCEDURE IF EXISTS mp_migrate_script_runs_20261115;
DELIMITER $$
CREATE PROCEDURE mp_migrate_script_runs_20261115()
BEGIN
  DECLARE prior_lock_wait BIGINT DEFAULT 60;
  DECLARE unique_parts INT DEFAULT 0;
  DECLARE status_parts INT DEFAULT 0;
  DECLARE index_definition TEXT;
  DECLARE EXIT HANDLER FOR SQLEXCEPTION
  BEGIN
    SET SESSION lock_wait_timeout = prior_lock_wait;
    RESIGNAL;
  END;
  SET prior_lock_wait = @@SESSION.lock_wait_timeout;
  SET SESSION lock_wait_timeout = 60;

CREATE TABLE IF NOT EXISTS script_runs (
  id                    INT UNSIGNED NOT NULL AUTO_INCREMENT,
  tenant_id             INT UNSIGNED NOT NULL,
  created_by            INT UNSIGNED NULL,
  creator_snapshot_json JSON NOT NULL,
  request_key           CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  request_sha256        CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  retry_of_run_id        INT UNSIGNED NULL,
  script_id             INT UNSIGNED NULL,
  script_name           VARCHAR(160) NOT NULL,
  script_description    VARCHAR(500) NOT NULL,
  script_version        INT UNSIGNED NOT NULL,
  script_language       VARCHAR(16) NOT NULL,
  script_platform       VARCHAR(32) NOT NULL,
  script_risk           VARCHAR(16) NOT NULL,
  script_sha256         CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  approval_fingerprint  CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  approval_snapshot_json JSON NOT NULL,
  script_body           MEDIUMTEXT NOT NULL,
  selection_json        JSON NOT NULL,
  target_count          SMALLINT UNSIGNED NOT NULL,
  offline_policy        VARCHAR(16) NOT NULL,
  concurrency_limit     TINYINT UNSIGNED NOT NULL DEFAULT 10,
  phase                 VARCHAR(24) NOT NULL,
  pilot_agent_id        INT UNSIGNED NULL,
  expires_at            DATETIME NOT NULL,
  released_by           INT UNSIGNED NULL,
  released_at           DATETIME NULL,
  paused_at             DATETIME NULL,
  pause_reason          VARCHAR(32) NOT NULL DEFAULT '',
  review_epoch          INT UNSIGNED NOT NULL DEFAULT 1,
  resume_sample_floor   SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  admission_actor_id    INT UNSIGNED NULL,
  admission_actor_json  JSON NOT NULL,
  admission_revision    INT UNSIGNED NOT NULL DEFAULT 1,
  resumed_by            INT UNSIGNED NULL,
  resumed_at            DATETIME NULL,
  cancel_requested_by   INT UNSIGNED NULL,
  cancel_requested_at   DATETIME NULL,
  closed_at             DATETIME NULL,
  close_reason          VARCHAR(32) NOT NULL DEFAULT '',
  settled_at            DATETIME NULL,
  revision              INT UNSIGNED NOT NULL DEFAULT 1,
  created_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                        ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (id),
  UNIQUE KEY uq_script_runs_id_tenant (id, tenant_id),
  UNIQUE KEY uq_script_runs_request (tenant_id, request_key),
  KEY idx_script_runs_due (tenant_id, closed_at, expires_at, id),
  KEY idx_script_runs_history (tenant_id, created_at, id),
  KEY idx_script_runs_retry (retry_of_run_id),
  KEY idx_script_runs_catalog (script_id, tenant_id, closed_at, id),
  CONSTRAINT fk_script_runs_tenant_id FOREIGN KEY (tenant_id)
    REFERENCES tenants(id) ON DELETE RESTRICT,
  CONSTRAINT fk_script_runs_created_by FOREIGN KEY (created_by)
    REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_script_runs_released_by FOREIGN KEY (released_by)
    REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_script_runs_resumed_by FOREIGN KEY (resumed_by)
    REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_script_runs_admission_actor FOREIGN KEY (admission_actor_id)
    REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_script_runs_cancel_requested_by FOREIGN KEY (cancel_requested_by)
    REFERENCES users(id) ON DELETE SET NULL,
  CONSTRAINT fk_script_runs_script_id FOREIGN KEY (script_id)
    REFERENCES scripts(id) ON DELETE SET NULL,
  CONSTRAINT fk_script_runs_retry_of_run_id FOREIGN KEY (retry_of_run_id)
    REFERENCES script_runs(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS script_run_targets (
  run_id                INT UNSIGNED NOT NULL,
  tenant_id             INT UNSIGNED NOT NULL,
  agent_id              INT UNSIGNED NOT NULL,
  client_id_snapshot    INT UNSIGNED NULL,
  site_id_snapshot      INT UNSIGNED NULL,
  group_id_snapshot     INT UNSIGNED NULL,
  agent_uid_snapshot    VARCHAR(128) NOT NULL,
  computer_name         VARCHAR(255) NOT NULL,
  client_name           VARCHAR(255) NOT NULL,
  credential_sha256     CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  state                 VARCHAR(24) NOT NULL DEFAULT 'pending',
  reason_code           VARCHAR(64) NOT NULL DEFAULT '',
  job_id                INT UNSIGNED NULL,
  job_status            VARCHAR(16) NULL,
  exit_code             INT NULL,
  sent_at               DATETIME NULL,
  slot_expires_at       DATETIME NULL,
  result_received_at    DATETIME NULL,
  result_sha256         CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
  admission_actor_json  JSON NULL,
  admission_revision    INT UNSIGNED NULL,
  finished_at           DATETIME NULL,
  review_epoch          INT UNSIGNED NOT NULL DEFAULT 1,
  last_considered_at    DATETIME NULL,
  created_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at            DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
                        ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (run_id, agent_id),
  UNIQUE KEY uq_script_run_targets_job (job_id),
  KEY idx_script_run_targets_parent_tenant (run_id, tenant_id),
  KEY idx_script_run_targets_agent_state
    (agent_id, state, last_considered_at, run_id),
  KEY idx_script_run_targets_tenant_slot
    (tenant_id, state, slot_expires_at, run_id),
  KEY idx_script_run_targets_tenant_sent (tenant_id, sent_at, run_id),
  KEY idx_script_run_targets_run_state (run_id, state, review_epoch),
  CONSTRAINT fk_script_run_targets_run_id FOREIGN KEY (run_id, tenant_id)
    REFERENCES script_runs(id, tenant_id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

  -- Metadata-only append, separate from the potentially long index build.
  IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='jobs' AND COLUMN_NAME='script_run_id') THEN
    ALTER TABLE jobs ADD COLUMN script_run_id INT UNSIGNED NULL, ALGORITHM=INSTANT;
  ELSEIF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS
      WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='jobs' AND COLUMN_NAME='script_run_id'
        AND DATA_TYPE='int' AND COLUMN_TYPE LIKE '%unsigned'
        AND IS_NULLABLE='YES' AND COLUMN_DEFAULT IS NULL AND EXTRA=''
        AND GENERATION_EXPRESSION='') THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='jobs.script_run_id definition mismatch';
  END IF;

  SELECT COUNT(*), GROUP_CONCAT(CONCAT(COLUMN_NAME, ':', NON_UNIQUE, ':',
      COALESCE(SUB_PART, ''), ':', COLLATION, ':', INDEX_TYPE, ':', IS_VISIBLE)
      ORDER BY SEQ_IN_INDEX SEPARATOR ',') INTO unique_parts, index_definition
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='jobs' AND INDEX_NAME='uq_jobs_script_run_agent';
  IF unique_parts > 0 AND (unique_parts <> 2 OR NOT (index_definition <=>
      'script_run_id:0::A:BTREE:YES,agent_id:0::A:BTREE:YES')) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='uq_jobs_script_run_agent definition mismatch';
  END IF;
  SELECT COUNT(*), GROUP_CONCAT(CONCAT(COLUMN_NAME, ':', NON_UNIQUE, ':',
      COALESCE(SUB_PART, ''), ':', COLLATION, ':', INDEX_TYPE, ':', IS_VISIBLE)
      ORDER BY SEQ_IN_INDEX SEPARATOR ',') INTO status_parts, index_definition
    FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='jobs' AND INDEX_NAME='idx_jobs_script_run_status';
  IF status_parts > 0 AND (status_parts <> 4 OR NOT (index_definition <=>
      'script_run_id:1::A:BTREE:YES,status:1::A:BTREE:YES,picked_at:1::A:BTREE:YES,id:1::A:BTREE:YES')) THEN
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='idx_jobs_script_run_status definition mismatch';
  END IF;

  -- One index build on normal upgrade; only the missing index on partial rerun.
  -- Never combine the INSTANT column append with this ALTER, or fall back to COPY.
  IF unique_parts = 0 AND status_parts = 0 THEN
    ALTER TABLE jobs
      ADD UNIQUE KEY uq_jobs_script_run_agent (script_run_id, agent_id),
      ADD KEY idx_jobs_script_run_status (script_run_id, status, picked_at, id),
      ALGORITHM=INPLACE, LOCK=NONE;
  ELSEIF unique_parts = 0 THEN
    ALTER TABLE jobs ADD UNIQUE KEY uq_jobs_script_run_agent (script_run_id, agent_id),
      ALGORITHM=INPLACE, LOCK=NONE;
  ELSEIF status_parts = 0 THEN
    ALTER TABLE jobs ADD KEY idx_jobs_script_run_status (script_run_id, status, picked_at, id),
      ALGORITHM=INPLACE, LOCK=NONE;
  END IF;
  -- Deliberately no jobs -> script_runs FK. Canonical later writers enforce links.
  SET SESSION lock_wait_timeout = prior_lock_wait;
END$$
DELIMITER ;
CALL mp_migrate_script_runs_20261115();
DROP PROCEDURE IF EXISTS mp_migrate_script_runs_20261115;
