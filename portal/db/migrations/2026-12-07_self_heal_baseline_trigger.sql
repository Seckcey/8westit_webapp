-- Extend whole-computer trigger and outcome CHECKs with exact baseline and patch-failure identities.
-- Deploy and verify the new code first. The previous code on the v3 constraints suspends memory and CPU helper repairs.
-- ALGORITHM=COPY blocks writes during each table copy. Each ALTER commits independently.
-- Both tables are checked before the first copy. Rerun to resume an interrupted migration.
-- Undo only while neither table contains a row using a new empty-instance form:
-- ALTER TABLE automation_run_outcomes
-- DROP CHECK ck_autorunoutcome_snapshot_v3,
-- ADD CONSTRAINT ck_autorunoutcome_snapshot_v2 CHECK (
-- CHAR_LENGTH(trigger_rule_key) BETWEEN 1 AND 80
-- AND CHAR_LENGTH(trigger_metric_key) BETWEEN 1 AND 40
-- AND (CHAR_LENGTH(trigger_instance) BETWEEN 1 AND 64
-- OR (CHAR_LENGTH(trigger_instance) = 0 AND CAST(trigger_rule_key AS BINARY) = CAST(trigger_metric_key AS BINARY)
-- AND CAST(trigger_rule_key AS BINARY) IN ('mem', 'cpu')))
-- AND verification_timeout_min BETWEEN 1 AND 1440
-- ),
-- ALGORITHM=COPY;
-- ALTER TABLE automation_v2_policies
-- DROP CHECK ck_autov2policy_trigger_v3,
-- ADD CONSTRAINT ck_autov2policy_trigger_v2 CHECK (
-- CHAR_LENGTH(match_rule_key) BETWEEN 1 AND 80
-- AND CHAR_LENGTH(match_metric_key) BETWEEN 1 AND 40
-- AND (
-- CHAR_LENGTH(match_instance) BETWEEN 1 AND 64
-- OR (CHAR_LENGTH(match_instance) = 0 AND CAST(match_rule_key AS BINARY) = CAST(match_metric_key AS BINARY)
-- AND CAST(match_rule_key AS BINARY) IN ('mem', 'cpu'))
-- )
-- ),
-- ALGORITHM=COPY;
SET NAMES utf8mb4;
SET time_zone = '+00:00';

DROP PROCEDURE IF EXISTS mp_self_heal_baseline_trigger;
DELIMITER $$
CREATE PROCEDURE mp_self_heal_baseline_trigger()
BEGIN
    DECLARE has_old INT DEFAULT 0;
    DECLARE has_new INT DEFAULT 0;
    DECLARE old_snapshot INT DEFAULT 0;
    DECLARE new_snapshot INT DEFAULT 0;
    SELECT COUNT(*) INTO has_old FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='automation_v2_policies'
        AND CONSTRAINT_NAME='ck_autov2policy_trigger_v2' AND CONSTRAINT_TYPE='CHECK';
    SELECT COUNT(*) INTO has_new FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='automation_v2_policies'
        AND CONSTRAINT_NAME='ck_autov2policy_trigger_v3' AND CONSTRAINT_TYPE='CHECK';
    IF has_old + has_new <> 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Unexpected automation_v2_policies trigger constraints';
    END IF;
    SELECT COUNT(*) INTO old_snapshot FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='automation_run_outcomes'
        AND CONSTRAINT_NAME='ck_autorunoutcome_snapshot_v2' AND CONSTRAINT_TYPE='CHECK';
    SELECT COUNT(*) INTO new_snapshot FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='automation_run_outcomes'
        AND CONSTRAINT_NAME='ck_autorunoutcome_snapshot_v3' AND CONSTRAINT_TYPE='CHECK';
    IF old_snapshot + new_snapshot <> 1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Unexpected automation_run_outcomes snapshot constraints';
    END IF;
    IF old_snapshot = 1 THEN
        ALTER TABLE automation_run_outcomes
            DROP CHECK ck_autorunoutcome_snapshot_v2,
            ADD CONSTRAINT ck_autorunoutcome_snapshot_v3 CHECK (
                CHAR_LENGTH(trigger_rule_key) BETWEEN 1 AND 80
                AND CHAR_LENGTH(trigger_metric_key) BETWEEN 1 AND 40
                AND (CHAR_LENGTH(trigger_instance) BETWEEN 1 AND 64
                    OR (CHAR_LENGTH(trigger_instance) = 0 AND (
                        (CAST(trigger_rule_key AS BINARY) = 'mem' AND CAST(trigger_metric_key AS BINARY) = 'mem')
                        OR (CAST(trigger_rule_key AS BINARY) = 'cpu' AND CAST(trigger_metric_key AS BINARY) = 'cpu')
                        OR (CAST(trigger_rule_key AS BINARY) = 'baseline:mem' AND CAST(trigger_metric_key AS BINARY) = 'mem')
                        OR (CAST(trigger_rule_key AS BINARY) = 'baseline:cpu' AND CAST(trigger_metric_key AS BINARY) = 'cpu')
                        OR (CAST(trigger_rule_key AS BINARY) = 'win_patch_install_failed' AND CAST(trigger_metric_key AS BINARY) = 'win_patch_install_failed'))))
                AND verification_timeout_min BETWEEN 1 AND 1440
            ),
            ALGORITHM=COPY;
    END IF;
    IF has_old = 1 THEN
        ALTER TABLE automation_v2_policies
            DROP CHECK ck_autov2policy_trigger_v2,
            ADD CONSTRAINT ck_autov2policy_trigger_v3 CHECK (
                CHAR_LENGTH(match_rule_key) BETWEEN 1 AND 80
                AND CHAR_LENGTH(match_metric_key) BETWEEN 1 AND 40
                AND (
                    CHAR_LENGTH(match_instance) BETWEEN 1 AND 64
                    OR (CHAR_LENGTH(match_instance) = 0 AND (
                        (CAST(match_rule_key AS BINARY) = 'mem' AND CAST(match_metric_key AS BINARY) = 'mem')
                        OR (CAST(match_rule_key AS BINARY) = 'cpu' AND CAST(match_metric_key AS BINARY) = 'cpu')
                        OR (CAST(match_rule_key AS BINARY) = 'baseline:mem' AND CAST(match_metric_key AS BINARY) = 'mem')
                        OR (CAST(match_rule_key AS BINARY) = 'baseline:cpu' AND CAST(match_metric_key AS BINARY) = 'cpu')
                        OR (CAST(match_rule_key AS BINARY) = 'win_patch_install_failed' AND CAST(match_metric_key AS BINARY) = 'win_patch_install_failed')))
                )
            ),
            ALGORITHM=COPY;
    END IF;
END$$
DELIMITER ;
CALL mp_self_heal_baseline_trigger();
DROP PROCEDURE mp_self_heal_baseline_trigger;
