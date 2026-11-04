/* Apply only after the exact runs migration, through the protected release procedure.
 * Classify the schema before selecting this file; a complete schema needs no SQL.
 * Existing values stay unchanged. Do not remove identities after a successor exists.
 */
SET NAMES utf8mb4;
SET time_zone = '+00:00';
ALTER TABLE westy_repair_attempts
    ADD COLUMN attempt_key CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
    DROP PRIMARY KEY,
    ADD PRIMARY KEY (workflow_id,attempt_key),
    ADD CONSTRAINT ck_westy_repair_attempt_key CHECK (
        attempt_key='' OR attempt_key REGEXP '^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$');
