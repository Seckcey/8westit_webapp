-- Deploy the compatible code first. This InnoDB ALTER installs all six nullable columns atomically.
-- If an earlier/manual apply left a subset, inspect SHOW CREATE TABLE westy_repair_attempts.
-- Verify the existing types and nullability, then apply only the missing clauses in one ALTER.
-- If all six already match, the migration is complete. Preserve any facts already recorded.
SET NAMES utf8mb4;
SET time_zone = '+00:00';

ALTER TABLE westy_repair_attempts
 ADD COLUMN prestate_state VARCHAR(16) NULL,
 ADD COLUMN prestate_json VARCHAR(2048) NULL,
 ADD COLUMN prestate_sha256 CHAR(64) NULL,
 ADD COLUMN rollback_state VARCHAR(24) NULL,
 ADD COLUMN rollback_reason VARCHAR(64) NULL,
 ADD COLUMN rollback_job_id INT UNSIGNED NULL;
