-- maintenance_windows has foreign keys and no CHECK constraint in the shipped migrations.
-- Append one column with INSTANT. Existing windows and older inserts default to quiet hours.
SET SESSION lock_wait_timeout=60;
DROP PROCEDURE IF EXISTS mp_add_maintenance_window_purpose;
DELIMITER $$
CREATE PROCEDURE mp_add_maintenance_window_purpose()
migration: BEGIN
    IF EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='maintenance_windows' AND COLUMN_NAME='purpose') THEN
        IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='maintenance_windows' AND COLUMN_NAME='purpose'
            AND BINARY COLUMN_TYPE='enum(''quiet_hours'',''restarts_only'')'
            AND IS_NULLABLE='NO' AND BINARY COLUMN_DEFAULT='quiet_hours' AND EXTRA='') THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Unexpected maintenance_windows.purpose definition';
        END IF;
        LEAVE migration;
    END IF;
    ALTER TABLE maintenance_windows
        ADD COLUMN purpose ENUM('quiet_hours','restarts_only') NOT NULL DEFAULT 'quiet_hours', ALGORITHM=INSTANT;
END$$
DELIMITER ;
CALL mp_add_maintenance_window_purpose();
DROP PROCEDURE mp_add_maintenance_window_purpose;
