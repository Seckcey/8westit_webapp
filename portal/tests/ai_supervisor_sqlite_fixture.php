<?php
/** Optional local run of the MySQL suite's cases. CI uses InnoDB and the original migration. */
declare(strict_types=1);
final class S6Sqlite extends PDO
{
    public int $clock=0;
    public function prepare(string $query,array $options=[]):PDOStatement|false
    {
        $query=strtr($query,[
            ' FOR UPDATE'=>'',
            'CAST(? AS BINARY)'=>'(? COLLATE BINARY)',
            'CAST(w.id AS BINARY)'=>'(w.id COLLATE BINARY)',
            'ON DUPLICATE KEY UPDATE retry_count='=>'ON CONFLICT(tenant_id,kind,trigger_key) DO UPDATE SET retry_count=',
        ]);
        return parent::prepare($query,$options);
    }
    public function exec(string $statement):int|false
    {
        if(preg_match('/^SET timestamp=([0-9]+)$/D',$statement,$match)){$this->clock=(int)$match[1];return 0;}
        $statement=preg_replace('/^RENAME TABLE (\w+) TO (\w+)$/D','ALTER TABLE $1 RENAME TO $2',$statement);
        return parent::exec(str_replace('DEFAULT CURRENT_TIMESTAMP','DEFAULT (fixture_now())',$statement));
    }
}
function s6_sqlite_fixture():PDO
{
    $p=new S6Sqlite('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $p->sqliteCreateFunction('fixture_now',static fn()=>ai_supervisor_at($p->clock?:null),0);
    $p->sqliteCreateFunction('SUBSTRING_INDEX',static fn($s,$d,$i)=>array_slice(explode($d,$s),$i,1)[0],3);
    $p->sqliteCreateFunction('JSON_UNQUOTE',static fn($v)=>$v,1);
    s5_fixture($p);
    $p->exec("ALTER TABLE clients ADD name TEXT DEFAULT 'Synthetic client';
        ALTER TABLE agents ADD group_id INT; ALTER TABLE agents ADD site_id INT;
        ALTER TABLE alerts ADD metric_key TEXT DEFAULT 'value'; ALTER TABLE alerts ADD instance TEXT DEFAULT 'a';
        ALTER TABLE alerts ADD opened_at TEXT; ALTER TABLE alerts ADD resolved_at TEXT;
        ALTER TABLE jobs ADD script_run_id INT; ALTER TABLE jobs ADD created_at TEXT; ALTER TABLE jobs ADD picked_at TEXT;
        CREATE TABLE sites(id INT PRIMARY KEY,client_id INT); CREATE TABLE device_groups(id INT PRIMARY KEY,client_id INT);
        CREATE TABLE agent_auto_updates(id INT PRIMARY KEY,tenant_id INT,agent_id INT,created_at TEXT);
        CREATE TABLE endpoint_shell_actions(action_id INT PRIMARY KEY,tenant_id INT,agent_id INT,client_id INT,staff_session_id INT,origin_channel TEXT,state TEXT,job_id INT);
        CREATE TABLE tenant_settings(tenant_id INT PRIMARY KEY,alert_email_to TEXT);
        INSERT INTO tenant_settings VALUES(2,'[\"other@example.invalid\"]');
        INSERT INTO clients(id,tenant_id,suite_customer_id) VALUES(2,2,'33333333-3333-4333-8333-333333333333');
        INSERT INTO ai_staff_members VALUES(3,1,'supervisor','active','ai-staff:8west:supervisor:1'),
            (4,2,'supervisor','active','ai-staff:other:supervisor:1');
        CREATE TABLE ai_actions(id INTEGER PRIMARY KEY,tenant_id INT,ai_staff_id INT,actor_key TEXT,on_behalf_of_user_id INT,
            case_owner_user_id INT,actor_user_id INT,session_id INT,client_id INT,agent_id INT,job_id INT,execution_generation INT,
            script_sha256 TEXT,phase TEXT,action_class TEXT,action TEXT,outcome TEXT,detail TEXT,effective_level TEXT,
            client_policy_rev INT,created_at TEXT DEFAULT (fixture_now()));
        CREATE TABLE ai_spend_ledger(id INTEGER PRIMARY KEY,tenant_id INT,ai_staff_id INT,session_id INT,case_key TEXT COLLATE NOCASE,agent_id INT,
            purpose TEXT CHECK(purpose IN ('planner','reviewer','supervisor')),provider TEXT,model TEXT,cost_micro_usd INT,
            reserve_micro_usd INT,created_at TEXT DEFAULT CURRENT_TIMESTAMP,on_behalf_of_user_id INT,case_owner_user_id INT,
            client_id INT,ai_revision INT,usage_json TEXT,settled_at TEXT);
        CREATE TABLE ai_staff_caps(tenant_id INT PRIMARY KEY,case_micro_usd INT DEFAULT 1000000,client_month_micro_usd INT DEFAULT 20000000,
            tenant_day_micro_usd INT DEFAULT 10000000,device_day_actions INT DEFAULT 3,client_day_actions INT DEFAULT 10,tenant_day_actions INT DEFAULT 30);
        CREATE TABLE client_autonomy_policies(tenant_id INT,client_id INT,level_c0 TEXT,level_c1 TEXT,level_c2_updates TEXT,
            level_c2 TEXT,level_c3 TEXT,level_c4 TEXT,revision INT,stopped_at TEXT,stopped_by INT,updates_paused_at TEXT,
            updates_paused_until TEXT,updates_paused_by INT,updates_stopped_at TEXT,updates_stopped_by INT,updated_by INT,
            reason TEXT,updated_at TEXT,PRIMARY KEY(tenant_id,client_id));
        INSERT INTO client_autonomy_policies(tenant_id,client_id,level_c0,level_c1,level_c2_updates,level_c2,level_c3,level_c4,revision)
            VALUES(1,1,'auto','auto','auto','auto','auto','auto',1);
        CREATE TABLE ai_supervisor_reviews(tenant_id INT,case_id TEXT,alert_id INT,agent_id INT,ticket_id INT,client_id INT,action_class TEXT,
            verdict TEXT,state TEXT,reason_code TEXT,verdict_reason_code TEXT,evidence TEXT,resolved_at TEXT,created_at TEXT,updated_at TEXT,
            handled_at TEXT,handled_by INT,qa_outbox_id INT,refusal_audited_at TEXT,PRIMARY KEY(tenant_id,case_id));
        CREATE TABLE ai_supervisor_actions(tenant_id INT,kind TEXT,trigger_key TEXT,client_id INT,action_class TEXT,detail TEXT,retry_count INT DEFAULT 0,
            created_at TEXT,PRIMARY KEY(tenant_id,kind,trigger_key));
        CREATE TABLE ai_supervisor_samples(id INTEGER PRIMARY KEY,tenant_id INT,case_id TEXT,provider TEXT,model TEXT,
            finding TEXT CHECK(finding IN ('consistent','needs_person','sample_unavailable','skipped')),reason_code TEXT,created_at TEXT,digest_sent_at TEXT,
            UNIQUE(tenant_id,case_id),FOREIGN KEY(tenant_id,case_id) REFERENCES ai_supervisor_reviews(tenant_id,case_id));
        CREATE TABLE ai_supervisor_digests(tenant_id INT,digest_date TEXT,state TEXT,attempts INT,body_sha256 TEXT,sent_at TEXT,PRIMARY KEY(tenant_id,digest_date));
        ALTER TABLE westy_alert_workflows ADD supervisor_check_failed_at TEXT;
        ALTER TABLE westy_alert_workflows ADD supervisor_check_last_failed_at TEXT;");
    return $p;
}
