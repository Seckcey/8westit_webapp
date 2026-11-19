-- Apply once after S3, S4 and S5. On a partial apply, inspect the schema before continuing.
SET SESSION lock_wait_timeout=60;
SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS ai_supervisor_reviews (
    tenant_id INT UNSIGNED NOT NULL,
    case_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    alert_id BIGINT UNSIGNED NOT NULL,
    agent_id INT UNSIGNED NOT NULL,
    ticket_id INT UNSIGNED NULL,
    client_id INT UNSIGNED NULL,
    action_class ENUM('C0','C1','C2-updates','C2','C3','C4') NULL,
    verdict ENUM('passed','fault_zero','void') NULL,
    state ENUM('enqueued','delivered','refused','held','not_applicable') NOT NULL,
    reason_code VARCHAR(100) NOT NULL,
    verdict_reason_code VARCHAR(100) NULL,
    qa_outbox_id BIGINT UNSIGNED NULL,
    refusal_audited_at DATETIME NULL,
    evidence JSON NOT NULL,
    resolved_at DATETIME NULL,
    created_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL,
    handled_at DATETIME NULL,
    handled_by INT UNSIGNED NULL,
    PRIMARY KEY (tenant_id,case_id),
    UNIQUE KEY uq_supervisor_qa_event (tenant_id,qa_outbox_id),
    KEY ix_supervisor_reviews_state (tenant_id,state,handled_at),
    KEY ix_supervisor_reviews_time (tenant_id,created_at),
    KEY ix_supervisor_reviews_recurrence (tenant_id,verdict,verdict_reason_code,resolved_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS ai_supervisor_actions (
    tenant_id INT UNSIGNED NOT NULL,
    kind ENUM('demote','stop','lost_retry') NOT NULL,
    trigger_key VARCHAR(160) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    client_id INT UNSIGNED NULL,
    action_class ENUM('C0','C1','C2-updates','C2','C3','C4') NULL,
    detail JSON NOT NULL,
    retry_count INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (tenant_id,kind,trigger_key),
    KEY ix_supervisor_actions_time (tenant_id,kind,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS ai_supervisor_digests (
    tenant_id INT UNSIGNED NOT NULL,
    digest_date DATE NOT NULL,
    state ENUM('sending','sent','failed','no_recipients') NOT NULL,
    attempts TINYINT UNSIGNED NOT NULL,
    body_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    sent_at DATETIME NULL,
    PRIMARY KEY (tenant_id,digest_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- The first failure dates the 24-hour hold. The latest failure dates the next hourly attempt.
ALTER TABLE westy_alert_workflows
    ADD COLUMN supervisor_check_failed_at DATETIME NULL,
    ADD COLUMN supervisor_check_last_failed_at DATETIME NULL;
