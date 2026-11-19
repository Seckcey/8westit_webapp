-- Apply after S4. Both statements can be repeated without changing existing rows.
CREATE TABLE IF NOT EXISTS westy_recipe_overrides (
 tenant_id INT UNSIGNED NOT NULL,
 catalog_key VARCHAR(96) NOT NULL,
 disabled TINYINT UNSIGNED NOT NULL,
 changed_by_user_id INT UNSIGNED NULL,
 changed_by_ai_staff_id BIGINT UNSIGNED NULL,
 changed_at DATETIME NOT NULL,
 PRIMARY KEY (tenant_id,catalog_key),
 CONSTRAINT fk_westy_recipe_overrides_tenant_id FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
 CONSTRAINT chk_westy_recipe_disabled CHECK (disabled IN (0,1)),
 CONSTRAINT chk_westy_recipe_writer CHECK ((changed_by_user_id IS NULL) <> (changed_by_ai_staff_id IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

ALTER TABLE ai_actions MODIFY COLUMN action_class ENUM('C0','C1','C2-updates','C2','C3','C4','A1','A2') NOT NULL;
