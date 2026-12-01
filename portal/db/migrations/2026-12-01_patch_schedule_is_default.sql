-- Existing schedules and schedules created by staff are custom by default.
SET SESSION lock_wait_timeout=60;
DROP PROCEDURE IF EXISTS mp_add_patch_schedule_is_default;
DELIMITER $$
CREATE PROCEDURE mp_add_patch_schedule_is_default()
migration: BEGIN
    IF EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='patch_rollout_schedules' AND COLUMN_NAME='is_default') THEN
        IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='patch_rollout_schedules' AND COLUMN_NAME='is_default'
            AND BINARY COLUMN_TYPE='tinyint(1)'
            AND IS_NULLABLE='NO' AND BINARY COLUMN_DEFAULT='0' AND EXTRA='') THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Unexpected patch_rollout_schedules.is_default definition';
        END IF;
        LEAVE migration;
    END IF;
    ALTER TABLE patch_rollout_schedules
        ADD COLUMN is_default TINYINT(1) NOT NULL DEFAULT 0, ALGORITHM=INSTANT;
END$$
DELIMITER ;
CALL mp_add_patch_schedule_is_default();
DROP PROCEDURE mp_add_patch_schedule_is_default;
