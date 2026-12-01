-- up
ALTER TABLE agents ADD COLUMN modules_json TEXT NULL;
-- down (manual, only if the release is abandoned)
-- ALTER TABLE agents DROP COLUMN modules_json;
