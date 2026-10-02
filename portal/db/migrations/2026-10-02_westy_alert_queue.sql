-- Staff-selected Westy queues. Additive only; never grants client, device or recipe authority.
-- Keep these ledgers after rollback: delivered commands and their approvals remain evidence.
SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS westy_alert_queues (
    id CHAR(36) NOT NULL,
    tenant_id INT UNSIGNED NOT NULL,
    user_id INT UNSIGNED NOT NULL,
    request_key CHAR(36) NOT NULL,
    selection_sha256 CHAR(64) NOT NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'running',
    active_tenant INT UNSIGNED NULL,
    active_item_id INT UNSIGNED NULL,
    generation INT UNSIGNED NOT NULL DEFAULT 1,
    reason VARCHAR(64) NOT NULL DEFAULT 'none',
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_westy_queue_request (tenant_id,user_id,request_key),
    UNIQUE KEY uq_westy_queue_active (active_tenant),
    KEY idx_westy_queue_tenant (tenant_id,created_at),
    CONSTRAINT fk_westy_queue_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
    CONSTRAINT fk_westy_queue_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS westy_alert_queue_items (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id INT UNSIGNED NOT NULL,
    queue_id CHAR(36) NOT NULL,
    position INT UNSIGNED NOT NULL,
    alert_id INT UNSIGNED NOT NULL,
    agent_id INT UNSIGNED NOT NULL,
    client_id INT UNSIGNED NOT NULL,
    customer_id CHAR(36) NULL,
    rule_key VARCHAR(190) NOT NULL,
    device_name VARCHAR(255) NOT NULL,
    alert_message TEXT NOT NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'pending',
    reason VARCHAR(64) NOT NULL DEFAULT 'none',
    session_id INT UNSIGNED NULL,
    rule_sha256 CHAR(64) NULL,
    started_at DATETIME NULL,
    finished_at DATETIME NULL,
    PRIMARY KEY (id),
    UNIQUE KEY uq_westy_queue_position (queue_id,position),
    UNIQUE KEY uq_westy_queue_alert (queue_id,alert_id),
    UNIQUE KEY uq_westy_queue_session (session_id),
    KEY idx_westy_queue_device (agent_id,session_id),
    KEY idx_westy_queue_item_tenant (tenant_id,queue_id),
    CONSTRAINT fk_westy_queue_item_queue FOREIGN KEY (queue_id) REFERENCES westy_alert_queues(id) ON DELETE RESTRICT,
    CONSTRAINT fk_westy_queue_item_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
    CONSTRAINT fk_westy_queue_item_agent FOREIGN KEY (agent_id) REFERENCES agents(id) ON DELETE RESTRICT,
    CONSTRAINT fk_westy_queue_item_session FOREIGN KEY (session_id) REFERENCES westy_diag_sessions(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS westy_queue_approvals (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT,
    tenant_id INT UNSIGNED NOT NULL,
    item_id INT UNSIGNED NOT NULL,
    session_id INT UNSIGNED NOT NULL,
    kind VARCHAR(16) NOT NULL,
    subject_id INT UNSIGNED NOT NULL,
    script MEDIUMTEXT NOT NULL,
    script_sha256 CHAR(64) NOT NULL,
    policy_sha256 CHAR(64) NOT NULL,
    approval_fingerprint CHAR(64) NOT NULL,
    reason TEXT NOT NULL,
    impact TEXT NOT NULL,
    status VARCHAR(24) NOT NULL DEFAULT 'pending',
    expires_at DATETIME NOT NULL,
    decided_by INT UNSIGNED NULL,
    decided_at DATETIME NULL,
    job_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY uq_westy_queue_approval_job (job_id),
    KEY idx_westy_queue_approval_item (tenant_id,item_id,id),
    CONSTRAINT fk_westy_queue_approval_item FOREIGN KEY (item_id) REFERENCES westy_alert_queue_items(id) ON DELETE RESTRICT,
    CONSTRAINT fk_westy_queue_approval_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
    CONSTRAINT fk_westy_queue_approval_job FOREIGN KEY (job_id) REFERENCES jobs(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
