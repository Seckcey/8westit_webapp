USE milepost_tsr_drill;
SET SESSION sql_mode = 'NO_ENGINE_SUBSTITUTION';

-- Tenants
INSERT INTO tenants (id, slug, name, status) VALUES
  (1, '8west', '8 West IT', 'active'),
  (2, 'drillmsp', 'Drill MSP', 'active')
ON DUPLICATE KEY UPDATE name = VALUES(name);

-- Clients
INSERT INTO clients (id, tenant_id, name, notes) VALUES
  (11, 1, 'T1-Client', 'House tenant client'),
  (12, 1, 'T1-Archived', 'Archived house client'),
  (21, 2, 'T2-Client', 'Drill tenant client'),
  (22, 2, 'T2-Archived', 'Archived drill client')
ON DUPLICATE KEY UPDATE name = VALUES(name);

-- Users (password_hash is a dummy bcrypt of 'password')
INSERT INTO users (id, tenant_id, username, password_hash, full_name, email, role, is_active) VALUES
  (1, 1, 't1-admin', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'T1 Admin', 't1-admin@example.com', 'admin', 1),
  (2, 2, 't2-admin', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'T2 Admin', 't2-admin@example.com', 'admin', 1),
  (3, 1, 't1-tech', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'T1 Tech', 't1-tech@example.com', 'tech', 1),
  (4, 2, 't2-tech', '$2y$10$92IXUNpkjO0rOQ5byMi.Ye4oKoEa3Ro9llC/.og/at2.uheWG/igi', 'T2 Tech', 't2-tech@example.com', 'tech', 1)
ON DUPLICATE KEY UPDATE username = VALUES(username);

-- Sites
INSERT INTO sites (id, client_id, name) VALUES
  (1, 11, 'T1-Site'),
  (2, 21, 'T2-Site')
ON DUPLICATE KEY UPDATE name = VALUES(name);

-- Device groups
INSERT INTO device_groups (id, client_id, name) VALUES
  (1, 11, 'T1-Group'),
  (2, 21, 'T2-Group')
ON DUPLICATE KEY UPDATE name = VALUES(name);

-- Agents
INSERT INTO agents (id, tenant_id, client_id, site_id, group_id, hostname, display_name, agent_uid, auth_token_hash, is_archived, heartbeat_secs, presence, last_seen_at, local_ip) VALUES
  (101, 1, 11, 1, 1, 'T1-PC-ONE', 'T1 Desktop One', 't1-uid-001', repeat('a', 64), 0, 60, 'online', NOW(), '10.0.1.5'),
  (102, 1, 11, 1, 1, 'T1-PC-TWO', 'T1 Desktop Two', 't1-uid-002', repeat('b', 64), 0, 60, 'offline', NULL, '10.0.1.6'),
  (201, 2, 21, 2, 2, 'T2-PC-ONE', 'T2 Desktop One', 't2-uid-001', repeat('c', 64), 0, 60, 'online', NOW(), '10.0.2.5'),
  (202, 2, 21, 2, 2, 'T2-PC-TWO', 'T2 Desktop Two', 't2-uid-002', repeat('d', 64), 0, 60, 'offline', NULL, '10.0.2.6')
ON DUPLICATE KEY UPDATE hostname = VALUES(hostname);

-- Scripts
INSERT INTO scripts (id, tenant_id, name, language, body, created_by) VALUES
  (1, NULL, 'builtin-audit', 'powershell', 'Write-Output "builtin"', NULL),
  (2, 1, 't1-fix', 'powershell', 'Write-Output "t1"', 1),
  (3, 2, 't2-fix', 'powershell', 'Write-Output "t2"', 2)
ON DUPLICATE KEY UPDATE name = VALUES(name);

-- Script schedules
INSERT INTO script_schedules (id, tenant_id, script_id, name, is_enabled) VALUES
  (1, 1, 2, 't1-schedule', 1),
  (2, 2, 3, 't2-schedule', 1)
ON DUPLICATE KEY UPDATE name = VALUES(name);

-- Policies
INSERT INTO policies (id, tenant_id, name, doc_json) VALUES
  (1, 1, 't1-policy', '{"thresholds":{}}'),
  (2, 2, 't2-policy', '{"thresholds":{}}')
ON DUPLICATE KEY UPDATE name = VALUES(name);

-- Policy assignments
INSERT INTO policy_assignments (id, tenant_id, policy_id, scope_type, scope_id, is_enabled) VALUES
  (1, 1, 1, 'client', 11, 1),
  (2, 2, 2, 'client', 21, 1)
ON DUPLICATE KEY UPDATE policy_id = VALUES(policy_id);

-- Automations
INSERT INTO automations (id, tenant_id, name, script_id, is_enabled, match_rule, match_severity) VALUES
  (1, 1, 't1-automation', 2, 0, 'alert_opened', 'any'),
  (2, 2, 't2-automation', 3, 0, 'alert_opened', 'any')
ON DUPLICATE KEY UPDATE name = VALUES(name);

-- Maintenance windows
INSERT INTO maintenance_windows (id, tenant_id, name, is_enabled, starts_at, ends_at) VALUES
  (1, 1, 't1-maintenance', 1, NOW(), DATE_ADD(NOW(), INTERVAL 1 HOUR)),
  (2, 2, 't2-maintenance', 1, NOW(), DATE_ADD(NOW(), INTERVAL 1 HOUR))
ON DUPLICATE KEY UPDATE name = VALUES(name);

-- Software licenses
INSERT INTO software_licenses (id, tenant_id, product, match_name) VALUES
  (1, 1, 'T1-License', 'T1-App'),
  (2, 2, 'T2-License', 'T2-App')
ON DUPLICATE KEY UPDATE product = VALUES(product);

-- Alerts
INSERT INTO alerts (id, agent_id, rule_key, metric_key, severity, status, message, opened_at) VALUES
  (1, 101, 't1-cpu', 'cpu', 'critical', 'open', 'T1 CPU critical', NOW()),
  (2, 201, 't2-cpu', 'cpu', 'critical', 'open', 'T2 CPU critical', NOW())
ON DUPLICATE KEY UPDATE message = VALUES(message);

-- Alert state
INSERT INTO alert_state (agent_id, rule_key, breach_level, breach_since) VALUES
  (101, 't1-cpu', 'critical', NOW()),
  (201, 't2-cpu', 'critical', NOW())
ON DUPLICATE KEY UPDATE breach_level = VALUES(breach_level);

-- Audit log
INSERT INTO audit_log (id, tenant_id, user_id, agent_id, action, detail, ip, created_at) VALUES
  (1, 1, 1, 101, 't1-login', 'T1 admin logged in', '127.0.0.1', NOW()),
  (2, 2, 2, 201, 't2-login', 'T2 admin logged in', '127.0.0.1', NOW())
ON DUPLICATE KEY UPDATE detail = VALUES(detail);

-- Agent patch status
INSERT INTO agent_patch_status (agent_id, last_scan_at, compliance_pct, pending_count, critical_count, reboot_pending, pending_json) VALUES
  (101, NOW(), 90.0, 3, 1, 0, '[{"kb":"T1-KB1"}]'),
  (201, NOW(), 50.0, 99, 9, 1, '[{"kb":"T2-KB1"}]')
ON DUPLICATE KEY UPDATE pending_count = VALUES(pending_count);

-- Inventory
INSERT INTO inventory (agent_id, data_json) VALUES
  (101, '{"software":[{"name":"T1-App","version":"1.0","publisher":"T1-Pub"}]}'),
  (201, '{"software":[{"name":"T2-App","version":"2.0","publisher":"T2-Pub"}]}')
ON DUPLICATE KEY UPDATE data_json = VALUES(data_json);

-- LAN nodes
INSERT INTO lan_nodes (id, client_id, agent_id, ip, mac, os_guess, is_online, matched_agent_id) VALUES
  (1, 11, 101, '10.0.1.5', '00:11:22:33:44:55', 'Windows', 1, 101),
  (2, 21, 201, '10.0.2.5', '00:11:22:33:44:66', 'Windows', 1, 201)
ON DUPLICATE KEY UPDATE ip = VALUES(ip);

-- LAN deploy creds
INSERT INTO lan_deploy_creds (id, client_id, label, username, secret_enc, created_by) VALUES
  (1, 11, 't1-cred', 't1-admin', UNHEX(repeat('aa', 100)), 1),
  (2, 21, 't2-cred', 't2-admin', UNHEX(repeat('bb', 100)), 2)
ON DUPLICATE KEY UPDATE label = VALUES(label);

-- Enrollment keys
INSERT INTO enrollment_keys (id, client_id, label, key_value, is_active, bundle_rustdesk) VALUES
  (1, 11, 't1-key', repeat('1', 64), 1, 1),
  (2, 21, 't2-key', repeat('2', 64), 1, 1)
ON DUPLICATE KEY UPDATE label = VALUES(label);

-- Jobs
INSERT INTO jobs (id, agent_id, created_by, job_type, payload, status, created_at) VALUES
  (1, 101, 1, 'powershell', 'T1 job payload', 'done', NOW()),
  (2, 201, 2, 'powershell', 'T2 job payload', 'done', NOW())
ON DUPLICATE KEY UPDATE payload = VALUES(payload);

-- Tool actions
INSERT INTO tool_actions (id, tenant_id, display_name, is_enabled, tier, max_blast_radius, requires_approval, job_type, params_schema) VALUES
  ('host_isolate', NULL, 'Isolate host', 1, 'destructive', 1, 1, 'host_isolate', '{}'),
  ('host_lift', NULL, 'Lift isolation', 1, 'destructive', 1, 1, 'host_isolate_lift', '{}'),
  ('t1-action', 1, 'T1 Action', 1, 'standard', 1, 0, 'powershell', '{}'),
  ('t2-action', 2, 'T2 Action', 1, 'standard', 1, 0, 'powershell', '{}')
ON DUPLICATE KEY UPDATE display_name = VALUES(display_name);

-- Tenant settings
INSERT INTO tenant_settings (tenant_id, alert_email_to) VALUES
  (1, '["t1@example.com"]'),
  (2, '["t2@example.com"]')
ON DUPLICATE KEY UPDATE alert_email_to = VALUES(alert_email_to);

-- SVC outbox
INSERT INTO svc_outbox (id, tenant_id, alert_id, event, payload_json, max_attempts, next_attempt_at) VALUES
  (1, 1, 1, 'opened', '{"client":{"name":"T1-Client"}}', 10, NOW()),
  (2, 2, 2, 'opened', '{"client":{"name":"T2-Client"}}', 10, NOW())
ON DUPLICATE KEY UPDATE payload_json = VALUES(payload_json);

-- Agent metric samples
INSERT INTO agent_metric_samples (agent_id, metric_key, instance, value, sampled_at) VALUES
  (101, 'cpu', '', 50.0, NOW()),
  (201, 'cpu', '', 75.0, NOW())
ON DUPLICATE KEY UPDATE value = VALUES(value);

-- Agent metrics latest
INSERT INTO agent_metrics_latest (agent_id, cpu, mem, disk_c, uptime_secs, logged_user) VALUES
  (101, 50.0, 30.0, 40.0, 1000, 't1-user'),
  (201, 75.0, 60.0, 70.0, 2000, 't2-user')
ON DUPLICATE KEY UPDATE cpu = VALUES(cpu);
