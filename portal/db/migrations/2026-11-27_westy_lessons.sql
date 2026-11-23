/* Client lessons, permanent case marks and tenant-owned runbook records. Additive and rerunnable. */
SET NAMES utf8mb4;
SET time_zone = '+00:00';

/* Append the role without changing existing ENUM ordinals. Existing members keep their status. */
ALTER TABLE ai_staff_members
    MODIFY role_key ENUM('dispatcher','l1_tech','scribe','billing_clerk','supervisor','patch_planner','reviewer') NOT NULL;
/* MSP-wide reviews have a runbook case_key and no diagnostic session, device or customer. */
ALTER TABLE ai_spend_ledger
    MODIFY session_id INT UNSIGNED NULL,
    MODIFY agent_id INT UNSIGNED NULL;

CREATE TABLE IF NOT EXISTS westy_lessons (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id INT UNSIGNED NOT NULL,
    client_id INT UNSIGNED NOT NULL,
    cause_code VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    fix_kind ENUM('recipe','catalog') NOT NULL,
    fix_key VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    catalog_key VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    script_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    verify_outcome VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    summaries JSON NOT NULL,
    failed_attempts JSON NOT NULL,
    successes INT UNSIGNED NOT NULL DEFAULT 0,
    didnt_work_count INT UNSIGNED NOT NULL DEFAULT 0,
    first_success_at DATETIME NOT NULL,
    last_success_at DATETIME NOT NULL,
    last_failed_at DATETIME NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_westy_lessons_fix (tenant_id, client_id, cause_code, fix_kind, fix_key),
    UNIQUE KEY uq_westy_lessons_tenant_id (tenant_id, id),
    KEY ix_westy_lessons_cause (tenant_id, cause_code),
    KEY ix_westy_lessons_retention (tenant_id, last_success_at),
    CONSTRAINT fk_westy_lessons_tenant_id FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
    CONSTRAINT fk_westy_lessons_client_id FOREIGN KEY (tenant_id, client_id) REFERENCES clients(tenant_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS westy_lesson_case_marks (
    tenant_id INT UNSIGNED NOT NULL,
    case_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    client_id INT UNSIGNED NULL,
    cause_code VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    result ENUM('lesson','no_fix','needs_person','failed_note','not_eligible') NOT NULL,
    lesson_id BIGINT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (tenant_id, case_id),
    KEY ix_westy_lesson_case_marks_result (tenant_id, cause_code, result),
    CONSTRAINT fk_westy_lesson_case_marks_tenant_id FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
    CONSTRAINT fk_westy_lesson_case_marks_lesson_id FOREIGN KEY (lesson_id) REFERENCES westy_lessons(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS westy_runbooks (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id INT UNSIGNED NOT NULL,
    cause_code VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    fix_kind ENUM('recipe','catalog') NOT NULL,
    fix_key VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    catalog_key VARCHAR(128) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    script_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    title VARCHAR(200) NOT NULL,
    body MEDIUMTEXT NOT NULL,
    status ENUM('draft','refused_scrub','needs_reviewer','reviewing','approved','refused','withdrawn','stale') NOT NULL DEFAULT 'draft',
    drafted_by VARCHAR(64) NOT NULL,
    approved_by VARCHAR(160) NULL,
    approved_at DATETIME NULL,
    reason_code VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    review_attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    successes INT UNSIGNED NOT NULL DEFAULT 0,
    client_count INT UNSIGNED NOT NULL DEFAULT 0,
    withdrawn_by INT UNSIGNED NULL,
    withdrawn_at DATETIME NULL,
    allow_again TINYINT(1) NOT NULL DEFAULT 0,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_westy_runbooks_fix (tenant_id, cause_code, fix_kind, fix_key),
    UNIQUE KEY uq_westy_runbooks_tenant_id (tenant_id, id),
    KEY ix_westy_runbooks_status (tenant_id, status),
    CONSTRAINT fk_westy_runbooks_tenant_id FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
    CONSTRAINT fk_westy_runbooks_withdrawn_by FOREIGN KEY (withdrawn_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS westy_runbook_sources (
    tenant_id INT UNSIGNED NOT NULL,
    runbook_id BIGINT UNSIGNED NOT NULL,
    lesson_id BIGINT UNSIGNED NOT NULL,
    PRIMARY KEY (runbook_id, lesson_id),
    KEY ix_westy_runbook_sources_tenant (tenant_id),
    CONSTRAINT fk_westy_runbook_sources_runbook_id FOREIGN KEY (tenant_id, runbook_id) REFERENCES westy_runbooks(tenant_id, id) ON DELETE CASCADE,
    CONSTRAINT fk_westy_runbook_sources_lesson_id FOREIGN KEY (tenant_id, lesson_id) REFERENCES westy_lessons(tenant_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS westy_runbook_recalls (
    tenant_id INT UNSIGNED NOT NULL,
    case_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    runbook_id BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (tenant_id, case_id, runbook_id),
    KEY ix_westy_runbook_recalls_runbook (tenant_id, runbook_id),
    CONSTRAINT fk_westy_runbook_recalls_tenant_id FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
    CONSTRAINT fk_westy_runbook_recalls_runbook_id FOREIGN KEY (tenant_id, runbook_id) REFERENCES westy_runbooks(tenant_id, id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS westy_recipe_requests (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id INT UNSIGNED NOT NULL,
    cause_code VARCHAR(96) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    cases INT UNSIGNED NOT NULL,
    clients INT UNSIGNED NOT NULL,
    first_seen_at DATETIME NOT NULL,
    last_seen_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_westy_recipe_requests_cause (tenant_id, cause_code),
    CONSTRAINT fk_westy_recipe_requests_tenant_id FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
