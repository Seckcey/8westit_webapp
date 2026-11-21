-- Older rollout writers omit both nullable columns. Existing AI actor stamps have no member FK.
SET SESSION lock_wait_timeout=60;
DROP PROCEDURE IF EXISTS mp_add_patch_planner;
DELIMITER $$
CREATE PROCEDURE mp_add_patch_planner()
BEGIN
    IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='patch_rollouts' AND COLUMN_NAME='created_by_ai_staff_id') THEN
        ALTER TABLE patch_rollouts ADD COLUMN created_by_ai_staff_id INT UNSIGNED NULL, ALGORITHM=INSTANT;
    ELSEIF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='patch_rollouts' AND COLUMN_NAME='created_by_ai_staff_id' AND COLUMN_TYPE='int unsigned'
        AND IS_NULLABLE='YES' AND COLUMN_DEFAULT IS NULL AND EXTRA='') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Unexpected patch_rollouts.created_by_ai_staff_id definition';
    END IF;

    IF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='patch_rollouts' AND COLUMN_NAME='planned_for') THEN
        ALTER TABLE patch_rollouts ADD COLUMN planned_for DATE NULL, ALGORITHM=INSTANT;
    ELSEIF NOT EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='patch_rollouts' AND COLUMN_NAME='planned_for' AND COLUMN_TYPE='date'
        AND IS_NULLABLE='YES' AND COLUMN_DEFAULT IS NULL AND EXTRA='') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Unexpected patch_rollouts.planned_for definition';
    END IF;

    IF NOT EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='patch_rollouts' AND INDEX_NAME='uq_patch_planner_month') THEN
        ALTER TABLE patch_rollouts ADD UNIQUE KEY uq_patch_planner_month
            (tenant_id,created_by_ai_staff_id,scope_type,scope_id,planned_for), ALGORITHM=INPLACE, LOCK=NONE;
    ELSEIF NOT EXISTS (SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME='patch_rollouts' AND INDEX_NAME='uq_patch_planner_month' GROUP BY INDEX_NAME
        HAVING MAX(NON_UNIQUE)=0 AND COUNT(*)=5 AND COUNT(SUB_PART)=0
        AND GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX)='tenant_id,created_by_ai_staff_id,scope_type,scope_id,planned_for') THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Unexpected monthly patch planner index definition';
    END IF;
END$$
DELIMITER ;
CALL mp_add_patch_planner();
DROP PROCEDURE mp_add_patch_planner;
