/* New columns plus a reviewed constraint replacement. Apply only through the protected release procedure. */
SET NAMES utf8mb4;
SET time_zone = '+00:00';
ALTER TABLE endpoint_shell_actions
    ADD COLUMN terminal_json JSON NULL,
    ADD COLUMN terminal_progress_json JSON NULL,
    ADD COLUMN terminal_control_json JSON NULL,
    ADD COLUMN terminal_dispatched_at DATETIME NULL;
ALTER TABLE endpoint_shell_preferences
    ADD COLUMN tool_restrictions_json JSON NULL,
    ADD COLUMN tool_revision INT UNSIGNED NOT NULL DEFAULT 0;
ALTER TABLE desktop_interactive_sessions
    ADD COLUMN control_version TINYINT UNSIGNED NOT NULL DEFAULT 1;
ALTER TABLE westy_diag_probes
    ADD COLUMN terminal_review_json JSON NULL;
/* Add the replacement before removing v1: interruption never leaves the table without a binding constraint. */
ALTER TABLE endpoint_shell_actions ADD CONSTRAINT endpoint_terminal_staff_binding CHECK (
    (origin_channel='alert' AND (mode='inspect' OR terminal_json IS NOT NULL)
        AND job_id IS NOT NULL AND execution_generation IS NOT NULL AND staff_session_id IS NOT NULL AND staff_user_id IS NOT NULL)
    OR (origin_channel IN ('portal','companion') AND job_id IS NULL AND execution_generation IS NULL AND staff_session_id IS NULL AND staff_user_id IS NULL));
ALTER TABLE endpoint_shell_actions DROP CHECK endpoint_shell_staff_binding;
