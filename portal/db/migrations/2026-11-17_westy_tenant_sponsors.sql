-- Additive responsibility record. Deliberately no seed, acceptance or backfill.
SET NAMES utf8mb4;
SET time_zone = '+00:00';
CREATE TABLE westy_tenant_sponsors (
    tenant_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    accepted_at DATETIME NOT NULL,
    recorded_by INT UNSIGNED NOT NULL,
    audit_id INT UNSIGNED NOT NULL,
    revoked_at DATETIME NULL,
    revoked_by INT UNSIGNED NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (tenant_id),
    CONSTRAINT fk_westy_tenant_sponsors_tenant_id FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
    CONSTRAINT fk_westy_tenant_sponsors_user_id FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_westy_tenant_sponsors_recorded_by FOREIGN KEY (recorded_by) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT fk_westy_tenant_sponsors_audit_id FOREIGN KEY (audit_id) REFERENCES audit_log(id) ON DELETE RESTRICT,
    CONSTRAINT fk_westy_tenant_sponsors_revoked_by FOREIGN KEY (revoked_by) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
