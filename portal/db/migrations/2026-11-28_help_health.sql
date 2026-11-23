/* Short-lived technician questions and administrator decisions for Help health. Additive and rerunnable. */
SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS help_gap_questions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NULL,
    surface ENUM('technician') NOT NULL,
    question VARCHAR(200) NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at DATETIME NOT NULL DEFAULT (created_at + INTERVAL 90 DAY),
    PRIMARY KEY (id),
    KEY ix_help_gap_questions_created (tenant_id, created_at),
    KEY ix_help_gap_questions_expiry (tenant_id, expires_at),
    CONSTRAINT fk_help_gap_questions_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
    CONSTRAINT fk_help_gap_questions_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS help_health_marks (
    tenant_id INT UNSIGNED NOT NULL,
    row_kind ENUM('disliked_answer','gap','unhelpful_guide','runbook_failed','stale_guide') NOT NULL,
    row_key VARCHAR(191) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    state ENUM('marked','dismissed') NOT NULL,
    metric INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (tenant_id, row_kind, row_key),
    CONSTRAINT fk_help_health_marks_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
    CONSTRAINT fk_help_health_marks_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
