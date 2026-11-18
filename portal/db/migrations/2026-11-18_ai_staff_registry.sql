-- S3. Ship with the role-aware code. Do not rerun completed ALTER statements.
-- No ALGORITHM clause: MySQL picks the cheapest way each table allows.
-- No backfill: audit_log rows written before this file keep actor_type NULL, and a reader takes
-- NULL to mean a person when user_id is set and Milepost itself when it is not. Every row
-- written after this file names its actor.
SET NAMES utf8mb4;
SET time_zone = '+00:00';
CREATE TABLE ai_staff_members (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 tenant_id INT UNSIGNED NOT NULL,
 role_key ENUM('dispatcher','l1_tech','scribe','billing_clerk','supervisor','patch_planner') NOT NULL,
 display_name VARCHAR(120) NOT NULL,
 actor_key VARCHAR(255) NOT NULL,
 status ENUM('active','paused','stopped') NOT NULL DEFAULT 'active',
 created_by INT UNSIGNED NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 stopped_by INT UNSIGNED NULL,
 stopped_at DATETIME NULL,
 stop_reason VARCHAR(512) NULL,
 updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(id), UNIQUE KEY uq_ai_staff_actor(actor_key), UNIQUE KEY uq_ai_staff_role(tenant_id,role_key),
 CONSTRAINT fk_ai_staff_members_tenant_id FOREIGN KEY(tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
CREATE TABLE ai_staff_member_events (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 tenant_id INT UNSIGNED NOT NULL, ai_staff_id BIGINT UNSIGNED NULL,
 event VARCHAR(40) NOT NULL, actor_user_id INT UNSIGNED NULL,
 reason VARCHAR(512) NOT NULL, detail JSON NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 -- History is validated by the tenant-bound writer, without implicit parent locks after a role Stop.
 PRIMARY KEY(id), KEY ix_ai_staff_member_events_tenant(tenant_id,ai_staff_id,id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
CREATE TABLE ai_staff_caps (
 tenant_id INT UNSIGNED NOT NULL,
 case_micro_usd BIGINT UNSIGNED NOT NULL DEFAULT 1000000,
 client_month_micro_usd BIGINT UNSIGNED NOT NULL DEFAULT 20000000,
 tenant_day_micro_usd BIGINT UNSIGNED NOT NULL DEFAULT 10000000,
 device_day_actions INT UNSIGNED NOT NULL DEFAULT 3,
 client_day_actions INT UNSIGNED NOT NULL DEFAULT 10,
 tenant_day_actions INT UNSIGNED NOT NULL DEFAULT 30,
 updated_by INT UNSIGNED NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(tenant_id),
 CONSTRAINT fk_ai_staff_caps_tenant_id FOREIGN KEY(tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
CREATE TABLE ai_actions (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 tenant_id INT UNSIGNED NOT NULL, ai_staff_id BIGINT UNSIGNED NOT NULL,
 -- on_behalf_of_user_id is the sponsor when the row was written (NULL: nobody was responsible).
 -- case_owner_user_id is the person whose case it is. They are often different people.
 actor_key VARCHAR(255) NOT NULL, on_behalf_of_user_id INT UNSIGNED NULL, case_owner_user_id INT UNSIGNED NULL,
 actor_user_id INT UNSIGNED NULL, session_id INT UNSIGNED NULL,
 client_id INT UNSIGNED NULL, agent_id INT UNSIGNED NULL, job_id INT UNSIGNED NULL,
 execution_generation BIGINT UNSIGNED NULL, script_sha256 CHAR(64) NULL,
 phase ENUM('recorded','reserved','delivered','refused','settled') NOT NULL,
 action_class ENUM('C0','C1') NOT NULL, action VARCHAR(64) NOT NULL,
 outcome VARCHAR(64) NULL, detail JSON NULL,
 client_policy_rev BIGINT UNSIGNED NULL, consent_id BIGINT UNSIGNED NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
 PRIMARY KEY(id), KEY ix_ai_actions_caps(tenant_id,phase,created_at,client_id,agent_id),
 -- The daily fix counts per computer and per client each read one short index range.
 KEY ix_ai_actions_device(tenant_id,phase,agent_id,created_at), KEY ix_ai_actions_client(tenant_id,phase,client_id,created_at),
 -- No parent FKs: reserving history must not acquire staff locks before the remaining job locks.
 KEY ix_ai_actions_job(tenant_id,job_id,phase)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
CREATE TABLE ai_spend_ledger (
 id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 tenant_id INT UNSIGNED NOT NULL, ai_staff_id BIGINT UNSIGNED NOT NULL,
 on_behalf_of_user_id INT UNSIGNED NULL, case_owner_user_id INT UNSIGNED NULL, session_id INT UNSIGNED NOT NULL,
 -- One case is one alert workflow, however many sessions continue it: the workflow id, or the
 -- word session, a colon and the session id when there is no workflow. The case cap sums on this.
 case_key VARCHAR(64) NOT NULL,
 client_id INT UNSIGNED NULL, agent_id INT UNSIGNED NOT NULL,
 purpose ENUM('planner','reviewer') NOT NULL, provider VARCHAR(40) NOT NULL, model VARCHAR(160) NOT NULL,
 ai_revision BIGINT UNSIGNED NULL, reserve_micro_usd BIGINT UNSIGNED NOT NULL,
 cost_micro_usd BIGINT UNSIGNED NULL, usage_json JSON NULL,
 created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP, settled_at DATETIME NULL,
 -- One index per cap: the case, the tenant day, and the client month.
 PRIMARY KEY(id), KEY ix_ai_spend_case(tenant_id,case_key),
 -- No parent FKs: the member/caps reservation lock must remain the last authority lock.
 KEY ix_ai_spend_period(tenant_id,created_at), KEY ix_ai_spend_client(tenant_id,client_id,created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
CREATE TRIGGER ai_actions_no_update BEFORE UPDATE ON ai_actions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='AI action history is append-only';
CREATE TRIGGER ai_actions_no_delete BEFORE DELETE ON ai_actions FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='AI action history is append-only';
CREATE TRIGGER ai_staff_events_no_update BEFORE UPDATE ON ai_staff_member_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='AI member history is append-only';
CREATE TRIGGER ai_staff_events_no_delete BEFORE DELETE ON ai_staff_member_events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='AI member history is append-only';
ALTER TABLE audit_log ADD COLUMN actor_type ENUM('user','ai_staff','service','system') NULL, ADD COLUMN ai_staff_id BIGINT UNSIGNED NULL, ADD COLUMN on_behalf_of_user_id INT UNSIGNED NULL, ADD COLUMN case_owner_user_id INT UNSIGNED NULL;
ALTER TABLE westy_alert_workflows ADD COLUMN ai_staff_id BIGINT UNSIGNED NULL;
ALTER TABLE westy_diag_sessions ADD COLUMN ai_staff_id BIGINT UNSIGNED NULL;
ALTER TABLE repair_executions ADD COLUMN ai_staff_id BIGINT UNSIGNED NULL;
ALTER TABLE westy_repair_attempts ADD COLUMN ai_staff_id BIGINT UNSIGNED NULL;
ALTER TABLE automation_runs ADD COLUMN ai_staff_id BIGINT UNSIGNED NULL;
ALTER TABLE endpoint_shell_actions ADD COLUMN ai_staff_id BIGINT UNSIGNED NULL;
ALTER TABLE jobs ADD COLUMN created_by_ai_staff_id BIGINT UNSIGNED NULL;
ALTER TABLE audit_log ADD INDEX ix_audit_actor(tenant_id,actor_type,on_behalf_of_user_id,created_at);
INSERT INTO ai_staff_members(tenant_id,role_key,display_name,actor_key,created_by)
 SELECT t.id,r.role_key,r.display_name,CONCAT('ai-staff:',t.slug,':',r.role_key,':1'),NULL
 FROM tenants t CROSS JOIN (
 SELECT 'dispatcher' role_key,'Dispatcher' display_name UNION ALL SELECT 'l1_tech','L1 Technician'
 UNION ALL SELECT 'scribe','Scribe' UNION ALL SELECT 'billing_clerk','Billing Clerk'
 UNION ALL SELECT 'supervisor','Supervisor' UNION ALL SELECT 'patch_planner','Update Planner'
 ) r WHERE t.id=1 AND t.slug='8west';
INSERT INTO ai_staff_member_events(tenant_id,ai_staff_id,event,actor_user_id,reason)
 SELECT m.tenant_id,m.id,'created',NULL,'Seeded by the S3 migration; no human acceptance recorded'
 FROM ai_staff_members m JOIN tenants t ON t.id=m.tenant_id WHERE t.id=1 AND t.slug='8west';
INSERT INTO ai_staff_caps(tenant_id) SELECT id FROM tenants WHERE id=1 AND slug='8west';
