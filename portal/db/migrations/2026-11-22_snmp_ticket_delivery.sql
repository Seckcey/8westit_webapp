-- AI staff S11: SNMP network incidents can open helpdesk tickets.
--   network_alert_deliveries.channel and network_rule_deliveries.channel gain 'svc', appended to
--     the ENUM, so stored email and webhook rows keep their values. No row is added or changed.
--   svc_outbox.source says which table alert_id points into: 'alert' (alerts.id) is the default,
--     so every existing row and the previous application code keep their meaning.
-- source is INVISIBLE so that SELECT * returns the same columns as before: the historical
-- ticket-reset tool hashes whole svc_outbox rows, and its saved receipts must keep matching.
-- New code reads the column by name.
--
-- Run this before deploying the code. The other order is safe too: the new code queues no ticket
-- delivery until source exists.
--
-- Cost: the two channel changes each copy their table (ALGORITHM=COPY). MySQL 8.0 will not change
-- a column in place, or instantly, on a table that has enforced CHECK constraints, and both
-- delivery tables have them; asking for INPLACE fails with error 1845. Writes to a delivery table
-- wait while it is copied, and reads continue. Both tables hold only SNMP notification rows, so
-- the copy is short: 50,000 rows took under a second on the small test database. Adding source
-- is instant and changes metadata only.
--
-- Safe to run again: each change is applied only when missing, and a column with any other
-- definition stops the run instead of being used. source is added last, so a run that stops
-- part-way leaves ticket delivery off; run the file again to finish it.
-- Needs MySQL 8.0.23 or later for INVISIBLE columns. Production and CI run 8.0.46.
DROP PROCEDURE IF EXISTS mp_s11_outbox_source;
DROP PROCEDURE IF EXISTS mp_s11_ticket_channel;
DELIMITER $$
CREATE PROCEDURE mp_s11_outbox_source()
BEGIN
    IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='svc_outbox' AND COLUMN_NAME='source') THEN
        ALTER TABLE svc_outbox ADD COLUMN source ENUM('alert','network_alert','network_rule_alert')
            NOT NULL DEFAULT 'alert' INVISIBLE, ALGORITHM=INSTANT;
    ELSEIF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='svc_outbox' AND COLUMN_NAME='source'
        AND BINARY COLUMN_TYPE='enum(''alert'',''network_alert'',''network_rule_alert'')'
        AND IS_NULLABLE='NO' AND BINARY COLUMN_DEFAULT='alert' AND UPPER(EXTRA)='INVISIBLE') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Unexpected service outbox source definition';
    END IF;
END$$
CREATE PROCEDURE mp_s11_ticket_channel(IN delivery_table VARCHAR(64))
BEGIN
    DECLARE existing_type VARCHAR(255);
    SELECT COLUMN_TYPE INTO existing_type FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=delivery_table AND COLUMN_NAME='channel'
        AND IS_NULLABLE='NO' AND COLUMN_DEFAULT IS NULL AND EXTRA='';
    IF BINARY existing_type='enum(''email'',''webhook'')' THEN
        IF delivery_table='network_alert_deliveries' THEN
            ALTER TABLE network_alert_deliveries MODIFY COLUMN channel ENUM('email','webhook','svc')
                NOT NULL, ALGORITHM=COPY;
        ELSEIF delivery_table='network_rule_deliveries' THEN
            ALTER TABLE network_rule_deliveries MODIFY COLUMN channel ENUM('email','webhook','svc')
                NOT NULL, ALGORITHM=COPY;
        ELSE
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Unknown network delivery table';
        END IF;
    ELSEIF existing_type IS NULL OR BINARY existing_type<>'enum(''email'',''webhook'',''svc'')' THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Unexpected network delivery channel definition';
    END IF;
END$$
DELIMITER ;
CALL mp_s11_ticket_channel('network_alert_deliveries');
CALL mp_s11_ticket_channel('network_rule_deliveries');
CALL mp_s11_outbox_source();
DROP PROCEDURE mp_s11_ticket_channel;
DROP PROCEDURE mp_s11_outbox_source;
