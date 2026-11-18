-- AI staff S11: two nullable clocks on agent_patch_status, one per condition.
--   critical_pending_since: when this computer first showed a critical or security update pending
--                           and has shown one on every scan since. NULL when none is pending.
--   reboot_pending_since:   the same for a pending restart.
-- Both start NULL. A computer's clock starts on its first scan after this migration, so no alert
-- can fire on the day of the deploy. The previous application code ignores both columns.
--
-- Safe to run again: each column is added only when missing, and an existing column with a
-- different definition stops the run instead of being used. Each ALTER is a single instant
-- statement, so a run that stops after the first column is completed by running the file again.
DROP PROCEDURE IF EXISTS mp_add_patch_pending_since;
DELIMITER $$
CREATE PROCEDURE mp_add_patch_pending_since(IN col VARCHAR(64))
BEGIN
    IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='agent_patch_status' AND COLUMN_NAME=col) THEN
        SET @mp_patch_since_sql = CONCAT('ALTER TABLE agent_patch_status ADD COLUMN ', col, ' DATETIME NULL, ALGORITHM=INSTANT');
        PREPARE mp_patch_since_stmt FROM @mp_patch_since_sql;
        EXECUTE mp_patch_since_stmt;
        DEALLOCATE PREPARE mp_patch_since_stmt;
        SET @mp_patch_since_sql = NULL;
    ELSEIF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='agent_patch_status' AND COLUMN_NAME=col
        AND COLUMN_TYPE='datetime' AND IS_NULLABLE='YES' AND COLUMN_DEFAULT IS NULL AND EXTRA='') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='agent_patch_status pending-since column definition mismatch';
    END IF;
END$$
DELIMITER ;
CALL mp_add_patch_pending_since('critical_pending_since');
CALL mp_add_patch_pending_since('reboot_pending_since');
DROP PROCEDURE mp_add_patch_pending_since;
