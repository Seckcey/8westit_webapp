-- up
ALTER TABLE agents
  ADD COLUMN enroll_key_id          INT UNSIGNED NULL,
  ADD COLUMN enroll_cred_kind       VARCHAR(8)  CHARACTER SET ascii NULL,
  ADD COLUMN enroll_cred_fp         CHAR(32)    CHARACTER SET ascii NULL,
  ADD COLUMN enroll_cred_auth_hash  CHAR(64)    CHARACTER SET ascii NULL,
  ADD COLUMN enroll_cred_at         DATETIME NULL,
  ADD COLUMN enroll_cred_offered_at DATETIME NULL;
-- down (manual, only if the release is abandoned)
-- ALTER TABLE agents DROP COLUMN enroll_key_id, DROP COLUMN enroll_cred_kind,
--   DROP COLUMN enroll_cred_fp, DROP COLUMN enroll_cred_auth_hash,
--   DROP COLUMN enroll_cred_at, DROP COLUMN enroll_cred_offered_at;
