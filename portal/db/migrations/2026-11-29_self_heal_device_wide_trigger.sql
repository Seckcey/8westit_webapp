-- Self-heal recipes for whole-computer alerts (memory and CPU).
--   Memory and CPU alerts have no instance: their rule keys are just 'mem' and 'cpu'. The
--   automation_v2_policies trigger CHECK required a 1-64 character instance, so no recipe could
--   bind to them. ck_autov2policy_trigger is replaced by ck_autov2policy_trigger_v2, which keeps
--   the old rule for every row and adds one exception: an empty instance, only when the rule key
--   equals the metric key and is 'mem' or 'cpu'. No row is added or changed.
--
-- Dispatch also writes the exact trigger to automation_run_outcomes. Replace its snapshot
-- CHECK first. Code requires both enforced checks before binding a whole-computer policy.
--
-- Apply before or after the code. ALGORITHM=COPY blocks writes to each table during its copy.
-- Allow space and time for the run history as well as the smaller policy table.
--
-- Each ALTER commits independently. Rerunning resumes a partial migration. Both tables must
-- have exactly one of their old or new checks before the first ALTER.
--
-- Undo only while no policy or run outcome has an empty instance:
--   ALTER TABLE automation_v2_policies DROP CHECK ck_autov2policy_trigger_v2,
--     ADD CONSTRAINT ck_autov2policy_trigger CHECK (CHAR_LENGTH(match_rule_key) BETWEEN 1 AND 80
--     AND CHAR_LENGTH(match_metric_key) BETWEEN 1 AND 40 AND CHAR_LENGTH(match_instance) BETWEEN 1 AND 64),
--     ALGORITHM=COPY;
--   ALTER TABLE automation_run_outcomes DROP CHECK ck_autorunoutcome_snapshot_v2,
--     ADD CONSTRAINT ck_autorunoutcome_snapshot CHECK (CHAR_LENGTH(trigger_rule_key) BETWEEN 1 AND 80
--     AND CHAR_LENGTH(trigger_metric_key) BETWEEN 1 AND 40 AND CHAR_LENGTH(trigger_instance) BETWEEN 1 AND 64
--     AND verification_timeout_min BETWEEN 1 AND 1440), ALGORITHM=COPY;
SET NAMES utf8mb4;
SET time_zone = '+00:00';

DROP PROCEDURE IF EXISTS mp_self_heal_device_wide_trigger;
DELIMITER $$
CREATE PROCEDURE mp_self_heal_device_wide_trigger()
BEGIN
    DECLARE has_old INT DEFAULT 0;
    DECLARE has_new INT DEFAULT 0;
    DECLARE old_snapshot INT DEFAULT 0;
    DECLARE new_snapshot INT DEFAULT 0;
    SELECT COUNT(*) INTO has_old FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='automation_v2_policies'
        AND CONSTRAINT_NAME='ck_autov2policy_trigger' AND CONSTRAINT_TYPE='CHECK';
    SELECT COUNT(*) INTO has_new FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='automation_v2_policies'
        AND CONSTRAINT_NAME='ck_autov2policy_trigger_v2' AND CONSTRAINT_TYPE='CHECK';
    IF has_old + has_new <> 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Unexpected automation_v2_policies trigger constraints';
    END IF;
    SELECT COUNT(*) INTO old_snapshot FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='automation_run_outcomes'
        AND CONSTRAINT_NAME='ck_autorunoutcome_snapshot' AND CONSTRAINT_TYPE='CHECK';
    SELECT COUNT(*) INTO new_snapshot FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='automation_run_outcomes'
        AND CONSTRAINT_NAME='ck_autorunoutcome_snapshot_v2' AND CONSTRAINT_TYPE='CHECK';
    IF old_snapshot + new_snapshot <> 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Unexpected automation_run_outcomes snapshot constraints';
    END IF;
    IF old_snapshot = 1 THEN
        ALTER TABLE automation_run_outcomes
            DROP CHECK ck_autorunoutcome_snapshot,
            ADD CONSTRAINT ck_autorunoutcome_snapshot_v2 CHECK (
                CHAR_LENGTH(trigger_rule_key) BETWEEN 1 AND 80
                AND CHAR_LENGTH(trigger_metric_key) BETWEEN 1 AND 40
                AND (CHAR_LENGTH(trigger_instance) BETWEEN 1 AND 64
                    OR (CHAR_LENGTH(trigger_instance) = 0 AND CAST(trigger_rule_key AS BINARY) = CAST(trigger_metric_key AS BINARY)
                        AND CAST(trigger_rule_key AS BINARY) IN ('mem', 'cpu')))
                AND verification_timeout_min BETWEEN 1 AND 1440
            ),
            ALGORITHM=COPY;
    END IF;
    IF has_old = 1 THEN
        ALTER TABLE automation_v2_policies
            DROP CHECK ck_autov2policy_trigger,
            ADD CONSTRAINT ck_autov2policy_trigger_v2 CHECK (
                CHAR_LENGTH(match_rule_key) BETWEEN 1 AND 80
                AND CHAR_LENGTH(match_metric_key) BETWEEN 1 AND 40
                AND (
                    CHAR_LENGTH(match_instance) BETWEEN 1 AND 64
                    OR (CHAR_LENGTH(match_instance) = 0 AND CAST(match_rule_key AS BINARY) = CAST(match_metric_key AS BINARY)
                        AND CAST(match_rule_key AS BINARY) IN ('mem', 'cpu'))
                )
            ),
            ALGORITHM=COPY;
    END IF;
END$$
DELIMITER ;
CALL mp_self_heal_device_wide_trigger();
DROP PROCEDURE mp_self_heal_device_wide_trigger;
