/* Explicit, assignee-granted successors of proved unsent repair attempts only.
 * Apply through the protected release procedure after the writer/rollback review.
 * Existing values stay unchanged; the empty key preserves original reservations.
 * Classify the exact schema before selecting this file; never blindly retry it.
 * Once a successor exists, old single-attempt application code is not a rollback.
 */
SET NAMES utf8mb4;
SET time_zone = '+00:00';
ALTER TABLE automation_runs
    ADD COLUMN attempt_key CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
    ADD COLUMN predecessor_run_id INT UNSIGNED NULL,
    DROP INDEX uq_autorun,
    ADD UNIQUE KEY uq_autorun (automation_id,alert_id,attempt_key),
    ADD UNIQUE KEY uq_autorun_unsent_predecessor (predecessor_run_id),
    ADD CONSTRAINT fk_autorun_unsent_predecessor FOREIGN KEY (predecessor_run_id) REFERENCES automation_runs(id) ON DELETE RESTRICT,
    ADD CONSTRAINT ck_autorun_unsent_key CHECK (
        (attempt_key='' AND predecessor_run_id IS NULL) OR
        (attempt_key REGEXP '^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$' AND predecessor_run_id IS NOT NULL));
