-- Self-heal recipes for whole-computer alerts (memory and CPU).
--   Memory and CPU alerts have no instance: their rule keys are just 'mem' and 'cpu'. The
--   automation_v2_policies trigger CHECK required a 1-64 character instance, so no recipe could
--   bind to them. ck_autov2policy_trigger is replaced by ck_autov2policy_trigger_v2, which keeps
--   the old rule for every row and adds one exception: an empty instance, only when the rule key
--   equals the metric key and is 'mem' or 'cpu'. No row is added or changed.
--
-- Order: run before or after deploying the code. The code checks for ck_autov2policy_trigger_v2
-- and refuses memory and CPU recipes until it exists, so those cases keep going to a person.
--
-- Cost: the table is copied (ALGORITHM=COPY). MySQL 8.0 will not change a CHECK in place, or
-- instantly, on a table with enforced CHECK constraints (error 1845). Writes to automation
-- policies wait while it is copied; the table holds one small row per self-heal automation.
--
-- Safe to run again: nothing happens once ck_autov2policy_trigger_v2 exists. Any other state of
-- the two constraints stops the run instead of guessing.
--
-- Undo (only while no policy has an empty instance):
--   ALTER TABLE automation_v2_policies DROP CHECK ck_autov2policy_trigger_v2,
--     ADD CONSTRAINT ck_autov2policy_trigger CHECK (CHAR_LENGTH(match_rule_key) BETWEEN 1 AND 80
--     AND CHAR_LENGTH(match_metric_key) BETWEEN 1 AND 40 AND CHAR_LENGTH(match_instance) BETWEEN 1 AND 64),
--     ALGORITHM=COPY;
SET NAMES utf8mb4;
SET time_zone = '+00:00';

DROP PROCEDURE IF EXISTS mp_self_heal_device_wide_trigger;
DELIMITER $$
CREATE PROCEDURE mp_self_heal_device_wide_trigger()
BEGIN
    DECLARE has_old INT DEFAULT 0;
    DECLARE has_new INT DEFAULT 0;
    SELECT COUNT(*) INTO has_old FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='automation_v2_policies'
        AND CONSTRAINT_NAME='ck_autov2policy_trigger' AND CONSTRAINT_TYPE='CHECK';
    SELECT COUNT(*) INTO has_new FROM information_schema.TABLE_CONSTRAINTS
        WHERE CONSTRAINT_SCHEMA=DATABASE() AND TABLE_NAME='automation_v2_policies'
        AND CONSTRAINT_NAME='ck_autov2policy_trigger_v2' AND CONSTRAINT_TYPE='CHECK';
    IF has_new = 1 AND has_old = 0 THEN
        DO 0;
    ELSEIF has_new = 0 AND has_old = 1 THEN
        ALTER TABLE automation_v2_policies
            DROP CHECK ck_autov2policy_trigger,
            ADD CONSTRAINT ck_autov2policy_trigger_v2 CHECK (
                CHAR_LENGTH(match_rule_key) BETWEEN 1 AND 80
                AND CHAR_LENGTH(match_metric_key) BETWEEN 1 AND 40
                AND (
                    CHAR_LENGTH(match_instance) BETWEEN 1 AND 64
                    OR (match_instance = '' AND match_rule_key = match_metric_key
                        AND match_rule_key IN ('mem', 'cpu'))
                )
            ),
            ALGORITHM=COPY;
    ELSE
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Unexpected automation_v2_policies trigger constraints';
    END IF;
END$$
DELIMITER ;
CALL mp_self_heal_device_wide_trigger();
DROP PROCEDURE mp_self_heal_device_wide_trigger;
