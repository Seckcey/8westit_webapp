-- An absent tenant row means Off. Saving a policy records its setting and author at that revision.
CREATE TABLE IF NOT EXISTS automation_standing_policy (
    tenant_id INT UNSIGNED NOT NULL,
    enabled TINYINT UNSIGNED NOT NULL,
    max_risk ENUM('low','medium') NOT NULL,
    revision BIGINT NOT NULL,
    set_by_user_id INT UNSIGNED NOT NULL,
    set_at DATETIME NOT NULL,
    PRIMARY KEY (tenant_id),
    CONSTRAINT fk_standing_policy_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
    CONSTRAINT chk_standing_policy_values CHECK (enabled IN (0,1) AND revision > 0 AND set_by_user_id > 0 AND max_risk IN ('low','medium'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Keep the original operator ID when an account is removed. The setter checks the live operator under lock.
CREATE TABLE IF NOT EXISTS automation_standing_policy_history (
    tenant_id INT UNSIGNED NOT NULL,
    revision BIGINT NOT NULL,
    enabled TINYINT UNSIGNED NOT NULL,
    max_risk ENUM('low','medium') NOT NULL,
    set_by_user_id INT UNSIGNED NOT NULL,
    set_at DATETIME NOT NULL,
    PRIMARY KEY (tenant_id, revision),
    CONSTRAINT fk_standing_history_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
    CONSTRAINT chk_standing_history_values CHECK (enabled IN (0,1) AND revision > 0 AND set_by_user_id > 0 AND max_risk IN ('low','medium'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TRIGGER IF NOT EXISTS standing_policy_history_no_update
    BEFORE UPDATE ON automation_standing_policy_history FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Standing policy history is append-only';
CREATE TRIGGER IF NOT EXISTS standing_policy_history_no_delete
    BEFORE DELETE ON automation_standing_policy_history FOR EACH ROW
    SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Standing policy history is append-only';
