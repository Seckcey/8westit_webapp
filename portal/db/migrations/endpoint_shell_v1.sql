/* Additive general endpoint execution. Apply only through the reviewed migration procedure. */
SET NAMES utf8mb4;
SET time_zone = '+00:00';
CREATE TABLE endpoint_shell_presence (
    session_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    tenant_id INT UNSIGNED NOT NULL,
    agent_id INT UNSIGNED NOT NULL,
    policy_version INT UNSIGNED NOT NULL,
    last_seen_at DATETIME NOT NULL,
    KEY endpoint_shell_present (tenant_id,agent_id,last_seen_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE endpoint_shell_actions (
    action_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL PRIMARY KEY,
    tenant_id INT UNSIGNED NOT NULL,
    client_id INT UNSIGNED NOT NULL,
    agent_id INT UNSIGNED NOT NULL,
    session_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    subject VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    actor_scope_json JSON NOT NULL,
    conversation_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    run_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    origin_channel VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    request_key CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    request_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    script_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    mode VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    effect VARCHAR(600) NOT NULL,
    state VARCHAR(24) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    payload_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
    result_json JSON NULL,
    result_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    approval_fingerprint CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    job_id INT UNSIGNED NULL,
    execution_generation BIGINT UNSIGNED NULL,
    staff_session_id INT UNSIGNED NULL,
    staff_user_id INT UNSIGNED NULL,
    created_at DATETIME NOT NULL,
    expires_at DATETIME NOT NULL,
    claimed_at DATETIME NULL,
    started_at DATETIME NULL,
    finished_at DATETIME NULL,
    UNIQUE KEY endpoint_shell_request (tenant_id,subject,run_id,request_key),
    UNIQUE KEY endpoint_shell_job (job_id),
    KEY endpoint_shell_device (tenant_id,agent_id,state),
    KEY endpoint_shell_pairing (tenant_id,session_id,state),
    KEY endpoint_shell_retention (tenant_id,finished_at),
    CONSTRAINT endpoint_shell_state CHECK (state IN ('queued','claimed','running','completed','refused','unknown','cancelled')),
    CONSTRAINT endpoint_shell_mode CHECK (mode IN ('inspect','script')),
    CONSTRAINT endpoint_shell_origin CHECK (origin_channel IN ('portal','companion','alert')),
    CONSTRAINT endpoint_shell_staff_binding CHECK (
        (origin_channel='alert' AND mode='inspect' AND job_id IS NOT NULL AND execution_generation IS NOT NULL AND staff_session_id IS NOT NULL AND staff_user_id IS NOT NULL)
        OR (origin_channel IN ('portal','companion') AND job_id IS NULL AND execution_generation IS NULL AND staff_session_id IS NULL AND staff_user_id IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;

CREATE TABLE endpoint_shell_preferences (
    tenant_id INT UNSIGNED NOT NULL,
    client_id INT UNSIGNED NOT NULL,
    subject VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    automatic_diagnostics TINYINT(1) NOT NULL DEFAULT 1,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (tenant_id,client_id,subject),
    CONSTRAINT endpoint_shell_preference CHECK (automatic_diagnostics IN (0,1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin;
