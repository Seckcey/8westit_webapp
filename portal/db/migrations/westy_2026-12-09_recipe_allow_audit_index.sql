-- The recipe allow guard reads the newest client decision FOR SHARE while a mint or claim is open.
-- Production audit_log has about 420,600 rows (33 MB of data). The online index build takes seconds.
-- Apply with deploy.sh --migrate before deploying the portal code. The code is safe without this index, only slower.
-- On a second run, "Duplicate key name 'idx_audit_tenant_action_id'" means the index is already applied.
ALTER TABLE audit_log ADD INDEX idx_audit_tenant_action_id (tenant_id, action, id), ALGORITHM=INPLACE, LOCK=NONE;
