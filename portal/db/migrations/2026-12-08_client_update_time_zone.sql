-- NULL preserves the existing UTC interpretation of a client's update schedules.
SET SESSION lock_wait_timeout=60;
DROP PROCEDURE IF EXISTS mp_add_client_update_time_zone;
DELIMITER $$
CREATE PROCEDURE mp_add_client_update_time_zone()
migration: BEGIN
    IF EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='clients' AND COLUMN_NAME='update_time_zone') THEN
        IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME='clients' AND COLUMN_NAME='update_time_zone'
            AND BINARY COLUMN_TYPE='varchar(64)' AND CHARACTER_SET_NAME='ascii' AND COLLATION_NAME='ascii_bin'
            AND IS_NULLABLE='YES' AND COLUMN_DEFAULT IS NULL AND EXTRA='') THEN
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Unexpected clients.update_time_zone definition';
        END IF;
        LEAVE migration;
    END IF;
    ALTER TABLE clients ADD COLUMN update_time_zone VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL DEFAULT NULL;
END$$
DELIMITER ;
CALL mp_add_client_update_time_zone();
DROP PROCEDURE mp_add_client_update_time_zone;
