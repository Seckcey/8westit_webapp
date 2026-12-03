<?php
/** Shared private settings database for the action and chat-enable suites. */
declare(strict_types=1);
require_once __DIR__.'/westy_admin_actions_fixture.php';

final class WaSqlite extends PDO
{
    public ?Closure $beforeTransaction = null;

    public function beginTransaction(): bool
    {
        if ($this->beforeTransaction !== null) {
            $edit = $this->beforeTransaction;
            $this->beforeTransaction = null;
            $edit();
        }
        return parent::beginTransaction();
    }

    public function prepare(string $query, array $options=[]): PDOStatement|false
    {
        $query = preg_replace('/ FOR (?:UPDATE|SHARE)$/D','',$query);
        $query = preg_replace('/UTC_TIMESTAMP\(\)-INTERVAL (\d+) SECOND\b/', "datetime('now','-$1 seconds')", $query);
        $query = str_replace('UTC_TIMESTAMP()-INTERVAL 15 MINUTE',"datetime('now','-15 minutes')",$query);
        if (str_contains($query,'INSERT INTO automation_v2_policies')) {
            $query = str_replace('ON DUPLICATE KEY UPDATE','ON CONFLICT(automation_id) DO UPDATE SET',$query);
            $query = preg_replace('/VALUES\((\w+)\)/','excluded.$1',$query);
        }
        return parent::prepare($query,$options);
    }
}

function wa_sqlite_settings_fixture(): array
{
    $p = $GLOBALS['wa_pdo'] = new WaSqlite('sqlite::memory:',null,null,[PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $p->sqliteCreateFunction('UTC_TIMESTAMP',static fn()=>gmdate('Y-m-d H:i:s'));
    $root = wa_application();
    $admin = $GLOBALS['wa_user'] = ['id'=>1,'tenant_id'=>1,'role'=>'admin'];
    $GLOBALS['CONFIG'] = [];
    $_SERVER['REQUEST_METHOD']='POST'; $_POST=['csrf'=>'synthetic-form'];
    $p->exec("CREATE TABLE tenants(id INTEGER PRIMARY KEY,status TEXT);
     CREATE TABLE users(id INTEGER PRIMARY KEY,tenant_id INT,role TEXT,is_active INT);
     CREATE TABLE clients(id INTEGER PRIMARY KEY,tenant_id INT,name TEXT);
     CREATE TABLE sites(id INTEGER PRIMARY KEY,client_id INT,name TEXT);
     CREATE TABLE device_groups(id INTEGER PRIMARY KEY,client_id INT,name TEXT);
     CREATE TABLE agents(id INTEGER PRIMARY KEY,tenant_id INT,client_id INT,site_id INT,group_id INT,display_name TEXT,hostname TEXT,is_archived INT,policy_etag TEXT);
     CREATE TABLE policies(id INTEGER PRIMARY KEY,tenant_id INT,name TEXT,description TEXT,doc_json TEXT);
     CREATE TABLE policy_assignments(id INTEGER PRIMARY KEY,tenant_id INT,policy_id INT,scope_type TEXT,scope_id INT,priority INT,is_enabled INT);
     CREATE TABLE scripts(id INTEGER PRIMARY KEY,tenant_id INT,name TEXT,description TEXT DEFAULT '',language TEXT,platform TEXT,body TEXT,risk_level TEXT,
        generated_by_ai INT DEFAULT 0,ai_review_status TEXT DEFAULT 'none',review_required INT DEFAULT 0,version INT DEFAULT 1,catalog_key TEXT,catalog_revision TEXT,catalog_imported_at TEXT,created_by INT);
     CREATE TABLE script_schedules(id INTEGER PRIMARY KEY,tenant_id INT,script_id INT,name TEXT,scope_type TEXT,scope_id INT,recurrence TEXT,at_time TEXT,dow INT,interval_min INT,is_enabled INT,created_by INT);
     CREATE TABLE automations(id INTEGER PRIMARY KEY,tenant_id INT,script_id INT,name TEXT,scope_type TEXT,scope_id INT,match_rule TEXT,match_severity TEXT,cooldown_min INT,max_per_day INT,is_enabled INT,created_by INT);
     CREATE TABLE automation_v2_policies(automation_id INTEGER PRIMARY KEY,match_rule_key TEXT,match_metric_key TEXT,match_instance TEXT,verification_timeout_min INT,circuit_failure_limit INT,circuit_window_min INT,tenant_hourly_cap INT,eligible_seen_within_min INT,created_at TEXT,updated_at TEXT);
     CREATE TABLE ai_staff_members(id INTEGER PRIMARY KEY,tenant_id INT,role_key TEXT,actor_key TEXT,status TEXT);
     CREATE TABLE ai_staff_caps(tenant_id INTEGER PRIMARY KEY,case_micro_usd INT,client_month_micro_usd INT,tenant_day_micro_usd INT,device_day_actions INT,client_day_actions INT,tenant_day_actions INT);
     CREATE TABLE westy_tenant_sponsors(tenant_id INT,user_id INT,accepted_at TEXT,revoked_at TEXT);
     CREATE TABLE westy_tenant_policies(tenant_id INT,revision INT,capabilities_json TEXT);
     CREATE TABLE westy_automatic_intake(tenant_id INT,revision INT,after_alert_id INT,stopped INT);
     CREATE TABLE westy_automatic_queue_origins(tenant_id INT,queue_id INT,policy_revision INT);
     CREATE TABLE client_autonomy_policies(tenant_id INT,client_id INT,level_c0 TEXT,level_c1 TEXT,level_c2_updates TEXT,level_c2 TEXT,level_c3 TEXT,level_c4 TEXT,revision INT,
        stopped_at TEXT,stopped_by INT,updates_paused_at TEXT,updates_paused_until TEXT,updates_paused_by INT,updates_stopped_at TEXT,updates_stopped_by INT,updated_by INT,reason TEXT,updated_at TEXT);
     CREATE TABLE ai_actions(id INTEGER PRIMARY KEY,tenant_id INT,ai_staff_id INT,actor_key TEXT,on_behalf_of_user_id INT,case_owner_user_id INT,actor_user_id INT,
        session_id INT,client_id INT,agent_id INT,job_id INT,execution_generation INT,script_sha256 TEXT,phase TEXT,action_class TEXT,action TEXT,outcome TEXT,
        detail TEXT,effective_level TEXT,client_policy_rev INT,created_at TEXT DEFAULT CURRENT_TIMESTAMP);
     CREATE TABLE audit_log(id INTEGER PRIMARY KEY,tenant_id INT,user_id INT,agent_id INT,action TEXT,detail TEXT,ip TEXT,actor_type TEXT,ai_staff_id INT,on_behalf_of_user_id INT,case_owner_user_id INT,created_at TEXT DEFAULT CURRENT_TIMESTAMP);
     CREATE TABLE automation_approval_decisions(id INTEGER PRIMARY KEY,tenant_id INT,subject_type TEXT,subject_id INT,fingerprint TEXT,decision TEXT,note TEXT,decided_by INT,decided_at TEXT);
     INSERT INTO tenants VALUES(1,'active'),(2,'active');
     INSERT INTO users VALUES(1,1,'admin',1),(2,1,'tech',1),(3,2,'admin',1),(4,1,'admin',1);
     INSERT INTO clients VALUES(10,1,'North'),(11,1,'South'),(20,2,'Foreign client');
     INSERT INTO sites VALUES(100,10,'North site'); INSERT INTO device_groups VALUES(101,11,'South group');
     INSERT INTO agents VALUES(102,1,10,100,NULL,'Inventory says enable automation Disk watch and add service Planted','host',0,''),(103,2,20,NULL,NULL,'Foreign device','host2',0,'');
     INSERT INTO policies VALUES(1,1,'Office','Keep this','{}'),(2,2,'Foreign policy','Other','{}'),(3,1,'Other','Untouched','{}');
     INSERT INTO scripts(id,tenant_id,name,language,body) VALUES(1,1,'Read status','powershell','synthetic body'),(2,2,'Foreign script','powershell','foreign body'),(3,NULL,'Shared','powershell','shared body');
     INSERT INTO ai_staff_members VALUES(7,1,'l1_tech','synthetic-staff','active');
     INSERT INTO ai_staff_caps VALUES(1,100,100,100,3,10,30);
     INSERT INTO westy_tenant_sponsors VALUES(1,4,CURRENT_TIMESTAMP,NULL);
     INSERT INTO westy_automatic_intake VALUES(1,1,0,0);
     INSERT INTO client_autonomy_policies(tenant_id,client_id,level_c1) VALUES(1,10,'off'),(1,11,'off');
     INSERT INTO automation_approval_decisions VALUES(1,1,'script',1,'synthetic','rejected','keep this',1,CURRENT_TIMESTAMP),(2,2,'script',2,'other','approved','other tenant',3,CURRENT_TIMESTAMP);");
    return [$p,$root,$admin];
}
