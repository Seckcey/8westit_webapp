/* S5 records evidence only. No workflow, ownership, execution or billing transition.
 * Tables are CREATE IF NOT EXISTS; the ALTER and triggers are deliberately once-only.
 * On a partial apply, inspect information_schema and apply only missing statements in order.
 * No FK to the case: the administrative reset must retain this history.
 * The PHP writer serializes appends with FOR UPDATE on the workflow row. The insert trigger
 * uses FOR SHARE on the workflow and log entries to validate against the latest committed rows.
 */
SET SESSION lock_wait_timeout=60;
SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS westy_case_log_entries (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id INT UNSIGNED NOT NULL,
    case_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    seq INT UNSIGNED NOT NULL,
    step_key VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    occurred_at DATETIME NOT NULL,
    actor_type ENUM('user','ai_staff','system') NOT NULL,
    ai_staff_id BIGINT UNSIGNED NULL,
    user_id INT UNSIGNED NULL,
    actor_key VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    kind ENUM('detect','triage','hypothesis','probe','finding','decision','action','verify','rollback','escalate','handoff','note','qa') NOT NULL,
    summary VARCHAR(1000) NOT NULL,
    cause_code VARCHAR(64) NOT NULL DEFAULT 'unknown',
    evidence_ref JSON NULL,
    milepost_ref VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NULL,
    evidence_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    customer_visible TINYINT(1) NOT NULL DEFAULT 0,
    entry_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_westy_case_log_seq (case_id,seq),
    UNIQUE KEY uq_westy_case_log_step (case_id,step_key),
    KEY ix_westy_case_log_tenant (tenant_id,case_id,seq),
    CONSTRAINT ck_westy_case_log_visible CHECK (customer_visible IN (0,1) AND (customer_visible=0 OR kind IN ('detect','action','verify','escalate')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS westy_case_log_outbox (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id INT UNSIGNED NOT NULL,
    case_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    event_key CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    action ENUM('log','qa') NOT NULL,
    first_seq INT UNSIGNED NULL,
    last_seq INT UNSIGNED NULL,
    payload MEDIUMTEXT NOT NULL,
    state ENUM('pending','sent','refused') NOT NULL DEFAULT 'pending',
    attempts INT UNSIGNED NOT NULL DEFAULT 0,
    next_attempt_at DATETIME NULL,
    last_error VARCHAR(100) NULL,
    receipt_json JSON NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_westy_case_log_event (event_key),
    KEY ix_westy_case_log_delivery (tenant_id,state,next_attempt_at,id),
    KEY ix_westy_case_log_order (tenant_id,case_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

ALTER TABLE westy_alert_workflows
    ADD COLUMN log_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    ADD COLUMN log_sealed_seq INT UNSIGNED NULL,
    ADD COLUMN log_sealed_at DATETIME NULL,
    ADD COLUMN qa_state ENUM('pending','passed','fault_zero','void') NULL;

DELIMITER //
CREATE TRIGGER westy_case_log_insert BEFORE INSERT ON westy_case_log_entries FOR EACH ROW
BEGIN
    DECLARE case_tenant INT UNSIGNED DEFAULT NULL;
    DECLARE tail_seq INT UNSIGNED DEFAULT 0;
    DECLARE tail_tenant INT UNSIGNED DEFAULT NULL;
    SELECT tenant_id INTO case_tenant FROM westy_alert_workflows WHERE id=NEW.case_id FOR SHARE;
    SELECT COALESCE(MAX(seq),0), MIN(tenant_id) INTO tail_seq,tail_tenant FROM westy_case_log_entries WHERE case_id=NEW.case_id FOR SHARE;
    IF NEW.seq<>tail_seq+1 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='case_log_sequence'; END IF;
    IF (case_tenant IS NOT NULL AND NEW.tenant_id<>case_tenant)
        OR (tail_tenant IS NOT NULL AND NEW.tenant_id<>tail_tenant)
        THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='case_log_tenant'; END IF;
    IF NOT (
        (NEW.actor_type='system' AND NEW.user_id IS NULL AND NEW.ai_staff_id IS NULL
            AND BINARY NEW.actor_key=BINARY 'system:milepost')
        OR (NEW.actor_type='user' AND NEW.ai_staff_id IS NULL AND NEW.user_id IS NOT NULL AND NEW.user_id>0
            AND BINARY NEW.actor_key=BINARY CONCAT('milepost-user:',NEW.user_id)
            AND EXISTS (SELECT 1 FROM users u WHERE u.tenant_id=NEW.tenant_id AND u.id=NEW.user_id))
        OR (NEW.actor_type='ai_staff' AND NEW.user_id IS NULL AND NEW.ai_staff_id IS NOT NULL
            AND BINARY LEFT(NEW.actor_key,9)=BINARY 'ai-staff:' AND CHAR_LENGTH(NEW.actor_key) BETWEEN 10 AND 249
            AND NOT REGEXP_LIKE(SUBSTRING(NEW.actor_key,10),'[^a-z0-9_:-]','c')
            AND EXISTS (SELECT 1 FROM ai_staff_members m WHERE m.tenant_id=NEW.tenant_id
                AND m.id=NEW.ai_staff_id AND BINARY m.actor_key=BINARY NEW.actor_key))
    ) THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='case_log_actor_key'; END IF;
END//
CREATE TRIGGER westy_case_log_no_update BEFORE UPDATE ON westy_case_log_entries FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='case_log_append_only'//
CREATE TRIGGER westy_case_log_no_delete BEFORE DELETE ON westy_case_log_entries FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='case_log_retained'//
CREATE TRIGGER westy_case_log_seal_forward BEFORE UPDATE ON westy_alert_workflows FOR EACH ROW
BEGIN
    IF OLD.log_sealed_seq IS NOT NULL AND (NEW.log_sealed_seq IS NULL OR NEW.log_sealed_seq<OLD.log_sealed_seq
        OR (NEW.log_sealed_seq=OLD.log_sealed_seq AND NOT(NEW.log_sha256<=>OLD.log_sha256)))
        THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='case_log_seal_backward'; END IF;
    IF (NEW.log_sealed_seq IS NULL)<>(NEW.log_sha256 IS NULL)
        THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='case_log_seal_pair'; END IF;
END//
CREATE TRIGGER westy_case_log_outbox_frozen BEFORE UPDATE ON westy_case_log_outbox FOR EACH ROW
BEGIN
    IF NOT(NEW.tenant_id<=>OLD.tenant_id) OR NOT(NEW.case_id<=>OLD.case_id)
        OR NOT(NEW.event_key<=>OLD.event_key) OR NOT(NEW.action<=>OLD.action)
        OR NOT(NEW.first_seq<=>OLD.first_seq) OR NOT(NEW.last_seq<=>OLD.last_seq)
        OR NOT(BINARY NEW.payload<=>BINARY OLD.payload)
        OR (OLD.state IN ('sent','refused') AND NEW.state<>OLD.state)
        THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='case_log_outbox_frozen'; END IF;
END//
DELIMITER ;
