-- Apply after 2026-11-22_ai_supervisor.sql. Existing purpose values keep their ENUM ordinals.
SET SESSION lock_wait_timeout=60;
ALTER TABLE ai_spend_ledger
    MODIFY purpose ENUM('planner','reviewer','supervisor') NOT NULL,
    ALGORITHM=INPLACE, LOCK=NONE;

CREATE TABLE IF NOT EXISTS ai_supervisor_samples (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id INT UNSIGNED NOT NULL,
    case_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    provider VARCHAR(40) NULL,
    model VARCHAR(160) NULL,
    finding ENUM('consistent','needs_person','sample_unavailable','skipped') NOT NULL,
    reason_code VARCHAR(64) NOT NULL,
    created_at DATETIME NOT NULL,
    digest_sent_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_supervisor_sample_review (tenant_id,case_id),
    KEY ix_supervisor_sample_digest (tenant_id,finding,digest_sent_at,created_at),
    CONSTRAINT fk_supervisor_sample_review FOREIGN KEY (tenant_id,case_id)
        REFERENCES ai_supervisor_reviews (tenant_id,case_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
