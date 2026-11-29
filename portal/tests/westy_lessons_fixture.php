<?php
/** Disposable S5 case, lesson and runbook tables shared by the SQLite and MySQL suites. */
declare(strict_types=1);
$s5ExtraFiles = ['automation_approval.php','automation_standing.php','self_healing.php','westy_lessons.php',
    'operator_language.php','westy_runbooks.php','westy_runbook_read.php','westy_untrusted.php','ai.php','ai_assistant_routing.php','westy_credentials.php',
    'help_catalog.php','help_page.php','help_westy.php','help_gap_questions.php',
    'tenant_ai/tenant_ai_contract.php','tenant_ai/tenant_ai_client.php','tenant_ai/tenant_ai_provider.php','tenant_ai/tenant_ai_runner.php'];
require __DIR__.'/westy_case_log_fixture.php';
require_once __DIR__.'/fixtures/ai_role_transports.php';
s15_fixture_transports($s5Root.'/lib');
require_once $s5Root.'/lib/westy_runbooks.php';
require_once __DIR__.'/sql_file.php';

function lesson_sql(PDO $p, string $sql, array $params = []): PDOStatement
{
    $st = $p->prepare($sql);
    $st->execute($params);
    return $st;
}

function lesson_fixture(PDO $p, bool $sqlite): void
{
    s5_fixture($p);
    if ($sqlite) {
        $p->exec('PRAGMA foreign_keys=ON');
    } else {
        $p->exec('ALTER TABLE tenants MODIFY id INT UNSIGNED NOT NULL;
            ALTER TABLE users MODIFY id INT UNSIGNED NOT NULL;
            ALTER TABLE clients MODIFY id INT UNSIGNED NOT NULL, MODIFY tenant_id INT UNSIGNED NOT NULL');
    }
    $p->exec("CREATE UNIQUE INDEX uq_clients_tenant_id ON clients(tenant_id,id);
        ALTER TABLE clients ADD name VARCHAR(128);
        ALTER TABLE users ADD full_name VARCHAR(128);
        ALTER TABLE users ADD username VARCHAR(64);
        ALTER TABLE users ADD email VARCHAR(190);
        ALTER TABLE agents ADD hostname VARCHAR(128);
        ALTER TABLE agents ADD display_name VARCHAR(128);
        ALTER TABLE automation_runs ADD automation_id INT;
        ALTER TABLE automation_run_outcomes ADD approval_fingerprint CHAR(64);
        ALTER TABLE automation_run_outcomes ADD trigger_rule_key VARCHAR(80);
        UPDATE clients SET name='Example North' WHERE id=1;
        UPDATE agents SET hostname='WS-SYNTHETIC-01',display_name='Reception Computer' WHERE id=1;
        UPDATE users SET full_name='Example Technician',username='example.tech' WHERE id=1;
        INSERT INTO clients(id,tenant_id,suite_customer_id,name) VALUES
            (2,2,'33333333-3333-4333-8333-333333333333','Example South'),
            (3,1,'44444444-4444-4444-8444-444444444444','Example East');
        INSERT INTO agents(id,tenant_id,client_id,hostname,display_name) VALUES
            (2,2,2,'WS-SYNTHETIC-02','Remote Computer'),(3,1,3,'WS-SYNTHETIC-03','Desk Computer');
        CREATE TABLE ai_supervisor_reviews(tenant_id INT,case_id CHAR(36),verdict VARCHAR(16),state VARCHAR(20),PRIMARY KEY(tenant_id,case_id));
        CREATE TABLE ai_supervisor_samples(tenant_id INT,case_id CHAR(36),finding VARCHAR(32),PRIMARY KEY(tenant_id,case_id));
        CREATE TABLE scripts(id INT PRIMARY KEY,tenant_id INT,body TEXT,catalog_key VARCHAR(64),catalog_revision CHAR(64),
            catalog_imported_at DATETIME,version INT,language VARCHAR(16));
        CREATE TABLE automations(id INT PRIMARY KEY,tenant_id INT,script_id INT,name VARCHAR(80));
        CREATE TABLE automation_v2_policies(automation_id INT PRIMARY KEY,match_rule_key VARCHAR(80),match_metric_key VARCHAR(40),
            match_instance VARCHAR(64),verification_timeout_min INT,circuit_failure_limit INT,circuit_window_min INT,
            tenant_hourly_cap INT,eligible_seen_within_min INT)");
    foreach ([1,2] as $tenant) {
        foreach ([1 => 'fix_restart_spooler', 2 => 'alternate_reviewed_fix', 3 => null] as $index => $key) {
            $id = 10 * $tenant + $index;
            // Two catalog keys deliberately have identical body bytes.
            lesson_sql($p, 'INSERT INTO scripts VALUES (?,?,?,?,?,?,?,?)', [$id, $tenant, 'synthetic fixture body', $key,
                $key ? hash('sha256', $key) : null, $key ? '2026-01-01 00:00:00' : null, 1, 'powershell']);
            lesson_sql($p, 'INSERT INTO automations VALUES (?,?,?,?)', [$id, $tenant, $id, 'Synthetic automation']);
            lesson_sql($p, "INSERT INTO automation_v2_policies VALUES (?,'svc_running:Spooler','svc_running','Spooler',5,3,60,10,10)", [$id]);
        }
    }
    $idType = $sqlite ? 'INTEGER PRIMARY KEY' : 'BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY';
    $p->exec("ALTER TABLE scripts ADD name VARCHAR(190) NOT NULL DEFAULT 'Synthetic script';
        CREATE TABLE automation_approval_decisions(id INT PRIMARY KEY,tenant_id INT,subject_type VARCHAR(20),subject_id INT,
            fingerprint CHAR(64),decision VARCHAR(16),note TEXT,decided_by INT,decided_at DATETIME);
        CREATE TABLE ai_staff_caps(tenant_id INT PRIMARY KEY,case_micro_usd INT DEFAULT 1000000,
            client_month_micro_usd INT DEFAULT 20000000,tenant_day_micro_usd INT DEFAULT 10000000,
            device_day_actions INT DEFAULT 3,client_day_actions INT DEFAULT 10,tenant_day_actions INT DEFAULT 30);
        CREATE TABLE ai_spend_ledger(id $idType,tenant_id INT,case_key VARCHAR(64),purpose VARCHAR(16),provider VARCHAR(40),
            ai_staff_id BIGINT,on_behalf_of_user_id INT,case_owner_user_id INT,session_id INT,client_id INT,agent_id INT,
            model VARCHAR(160),ai_revision BIGINT,reserve_micro_usd BIGINT,cost_micro_usd BIGINT,usage_json TEXT,
            created_at DATETIME DEFAULT CURRENT_TIMESTAMP,settled_at DATETIME);
        CREATE TABLE westy_recipe_overrides(tenant_id INT,catalog_key VARCHAR(128),disabled INT,changed_by_user_id INT,
            changed_by_ai_staff_id BIGINT,changed_at DATETIME,PRIMARY KEY(tenant_id,catalog_key))");
    if (!$sqlite) {
        $p->exec("ALTER TABLE ai_staff_members MODIFY role_key ENUM('dispatcher','l1_tech','scribe','billing_clerk','supervisor','patch_planner') NOT NULL;
            ALTER TABLE ai_spend_ledger MODIFY session_id INT UNSIGNED NOT NULL, MODIFY agent_id INT UNSIGNED NOT NULL");
        $migration = mp_test_migration('2026-11-27_westy_lessons.sql');
        mp_test_execute_sql_file($p, $migration);
        mp_test_execute_sql_file($p, $migration);
        return;
    }
    // SQLite exercises the production queries. MySQL above owns the migration and FK contract.
    $p->exec("CREATE TABLE westy_lessons(id INTEGER PRIMARY KEY AUTOINCREMENT,tenant_id INT NOT NULL,client_id INT NOT NULL,
        cause_code TEXT,fix_kind TEXT,fix_key TEXT,catalog_key TEXT,script_sha256 TEXT,verify_outcome TEXT,summaries TEXT,
        failed_attempts TEXT,successes INT DEFAULT 0,didnt_work_count INT DEFAULT 0,first_success_at TEXT,last_success_at TEXT,last_failed_at TEXT,
        UNIQUE(tenant_id,client_id,cause_code,fix_kind,fix_key),FOREIGN KEY(tenant_id,client_id) REFERENCES clients(tenant_id,id) ON DELETE CASCADE);
        CREATE TABLE westy_lesson_case_marks(tenant_id INT NOT NULL,case_id TEXT,client_id INT,cause_code TEXT,result TEXT,lesson_id INT,
        created_at TEXT DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(tenant_id,case_id),FOREIGN KEY(lesson_id) REFERENCES westy_lessons(id) ON DELETE SET NULL);
        CREATE TABLE westy_runbooks(id INTEGER PRIMARY KEY,tenant_id INT,cause_code TEXT,fix_kind TEXT,fix_key TEXT,catalog_key TEXT,
            script_sha256 TEXT,title TEXT,body TEXT,status TEXT DEFAULT 'draft',drafted_by TEXT,approved_by TEXT,approved_at TEXT,reason_code TEXT,
            review_attempts INT NOT NULL DEFAULT 0,successes INT,client_count INT,withdrawn_by INT,withdrawn_at TEXT,allow_again INT DEFAULT 0,updated_at TEXT DEFAULT CURRENT_TIMESTAMP,
            UNIQUE(tenant_id,cause_code,fix_kind,fix_key),UNIQUE(tenant_id,id));
        CREATE TABLE westy_runbook_sources(tenant_id INT,runbook_id INT,lesson_id INT,PRIMARY KEY(runbook_id,lesson_id),
            FOREIGN KEY(tenant_id,runbook_id) REFERENCES westy_runbooks(tenant_id,id) ON DELETE CASCADE,
            FOREIGN KEY(lesson_id) REFERENCES westy_lessons(id) ON DELETE CASCADE);
        CREATE TABLE westy_runbook_recalls(tenant_id INT NOT NULL,case_id TEXT NOT NULL,runbook_id INT NOT NULL,
            created_at TEXT DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(tenant_id,case_id,runbook_id),
            FOREIGN KEY(tenant_id) REFERENCES tenants(id) ON DELETE CASCADE,
            FOREIGN KEY(tenant_id,runbook_id) REFERENCES westy_runbooks(tenant_id,id) ON DELETE CASCADE);
        CREATE TABLE westy_recipe_requests(id INTEGER PRIMARY KEY,tenant_id INT,cause_code TEXT,cases INT,clients INT,
            first_seen_at TEXT,last_seen_at TEXT,UNIQUE(tenant_id,cause_code))");
}
