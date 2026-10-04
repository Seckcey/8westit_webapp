-- Additive tenant restrictions. No row means all supported capabilities enabled.
-- This table grants neither credentials, device ownership nor action approval.
SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE westy_tenant_policies (
    tenant_id INT UNSIGNED NOT NULL,
    revision BIGINT UNSIGNED NOT NULL,
    capabilities_json JSON NOT NULL,
    updated_by INT UNSIGNED NOT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (tenant_id),
    CONSTRAINT fk_westy_policy_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
    CONSTRAINT fk_westy_policy_actor FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT ck_westy_policy_revision CHECK (revision >= 1),
    CONSTRAINT ck_westy_policy_object CHECK (JSON_TYPE(capabilities_json) = 'OBJECT')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- A bounded scan cursor advances even when older alerts are not eligible.
-- Stop is separate from capability preferences and survives unrelated settings saves.
CREATE TABLE westy_automatic_intake (
    tenant_id INT UNSIGNED NOT NULL,
    revision BIGINT UNSIGNED NOT NULL,
    after_alert_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
    stopped TINYINT UNSIGNED NOT NULL DEFAULT 0,
    changed_by INT UNSIGNED NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (tenant_id),
    CONSTRAINT fk_westy_intake_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
    CONSTRAINT fk_westy_intake_actor FOREIGN KEY (changed_by) REFERENCES users(id) ON DELETE RESTRICT,
    CONSTRAINT ck_westy_intake_revision CHECK (revision >= 1),
    CONSTRAINT ck_westy_intake_stopped CHECK (stopped IN (0,1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Durable origin evidence remains available after queues finish or are retried.
CREATE TABLE westy_automatic_queue_origins (
    tenant_id INT UNSIGNED NOT NULL,
    queue_id CHAR(36) NOT NULL,
    policy_revision BIGINT UNSIGNED NOT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (tenant_id,queue_id),
    CONSTRAINT fk_westy_origin_tenant FOREIGN KEY (tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT,
    CONSTRAINT fk_westy_origin_queue FOREIGN KEY (queue_id) REFERENCES westy_alert_queues(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
