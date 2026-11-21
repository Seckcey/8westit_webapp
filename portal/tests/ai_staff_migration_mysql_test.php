<?php
/** S3 migration on the actual source-defined predecessor tables, including S1/S2 and native v2.
 * This is a disposable schema test, not a production-history/row-version rehearsal.
 */
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(2);
require_once __DIR__.'/sql_file.php';
require_once __DIR__.'/../lib/audit_trail.php';
$host=getenv('MILEPOST_TEST_DB_HOST');$base=getenv('MILEPOST_TEST_DB_NAME');
if(getenv('CI')!=='true'||!in_array($host,['127.0.0.1','localhost'],true)
    ||!preg_match('/^milepost_[a-z0-9_]*test[a-z0-9_]*$/',(string)$base)||getenv('MILEPOST_TEST_DB_ALLOW_DROP')!=='YES')exit(2);
$dsn='mysql:host='.$host.';port='.(getenv('MILEPOST_TEST_DB_PORT')?:3306).';charset=utf8mb4';
$user=getenv('MILEPOST_TEST_DB_USER');$password=getenv('MILEPOST_TEST_DB_PASS')?:'';
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
$admin=new PDO($dsn,$user,$password,$options);$checks=0;
function s3m_check(bool $ok,string $name):void{if(!$ok)throw new RuntimeException('FAIL '.$name);$GLOBALS['checks']++;echo 'PASS '.$name.PHP_EOL;}
foreach(['8west','different'] as $slug){
    $schema=$base.'_s3_'.bin2hex(random_bytes(3));$admin->exec('CREATE DATABASE `'.$schema.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci');
    try{
        $pdo=new PDO($dsn.';dbname='.$schema,$user,$password,$options);
        mp_test_execute_sql($pdo,file_get_contents(__DIR__.'/../db/schema.sql'));
        $pdo->exec('ALTER TABLE audit_log ADD COLUMN tenant_id INT UNSIGNED NULL');
        // schema.sql already incorporates diagnostics and saved-script columns. Reapplying those
        // historical ALTERs would test duplicate columns instead of the S3 upgrade.
        $predecessors=['2026-07-03_phase4_scripts_automations.sql','2026-09-07_westy_alert_workflows.sql',
            '2026-09-17_repair_execution.sql','2026-10-02_westy_alert_queue.sql','2026-10-04_westy_tenant_policies.sql',
            '2026-11-04_westy_unsent_repair_runs.sql','2026-11-04_westy_unsent_repair_attempts.sql',
            'desktop_interactive_sessions_v1.sql','endpoint_shell_v1.sql','endpoint_terminal_v2.sql',
            '2026-11-16_cron_heartbeats.sql','2026-11-17_westy_tenant_sponsors.sql'];
        foreach($predecessors as $file)mp_test_execute_sql_file($pdo,mp_test_migration($file));
        $pdo->prepare('INSERT INTO tenants(id,slug,name) VALUES(1,?,?),(2,?,?)')->execute([$slug,'Synthetic one','other','Synthetic two']);
        $pdo->exec("INSERT INTO users(id,username,password_hash) VALUES(1,'synthetic','not-a-credential')");
        $pdo->exec("INSERT INTO agents(id,agent_uid,auth_token_hash,os_name) VALUES(1,'11111111-1111-4111-8111-111111111111','synthetic-hash','Windows 11')");
        $pdo->exec("INSERT INTO jobs(id,agent_id,created_by,job_type,payload,status) VALUES(1,1,1,'powershell','Synthetic prior command','queued')");
        $pdo->exec("INSERT INTO audit_log(user_id,agent_id,action,detail,ip,tenant_id) VALUES(1,1,'synthetic_human','','',1),(NULL,1,'synthetic_system','','',1)");
        $pdo->exec("INSERT INTO westy_diag_sessions(id,tenant_id,user_id,agent_id,problem) VALUES(1,1,1,1,'Synthetic existing case')");
        $beforeJob=$pdo->query('SELECT * FROM jobs')->fetch();$beforeSession=$pdo->query('SELECT * FROM westy_diag_sessions')->fetch();
        $oldTables=['jobs','audit_log','westy_diag_sessions','westy_alert_workflows','repair_executions','westy_repair_attempts','automation_runs','endpoint_shell_actions'];
        $fkQuery=$pdo->prepare('SELECT TABLE_NAME,CONSTRAINT_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=? ORDER BY TABLE_NAME,CONSTRAINT_NAME');$fkQuery->execute([$schema]);$beforeFks=$fkQuery->fetchAll();
        mp_test_execute_sql_file($pdo,mp_test_migration('2026-11-18_ai_staff_registry.sql'));
        s3m_check((int)$pdo->query('SELECT COUNT(*) FROM ai_staff_members')->fetchColumn()===($slug==='8west'?6:0),'T1 exact seed condition '.$slug);
        s3m_check((int)$pdo->query('SELECT COUNT(*) FROM ai_staff_caps')->fetchColumn()===($slug==='8west'?1:0),'T1 caps seed condition '.$slug);
        s3m_check((int)$pdo->query('SELECT COUNT(*) FROM ai_staff_members WHERE tenant_id=2')->fetchColumn()===0,'T1 never seeds another tenant');
        s3m_check((int)$pdo->query('SELECT COUNT(*) FROM ai_staff_members WHERE created_by IS NOT NULL')->fetchColumn()===0
            &&(int)$pdo->query('SELECT COUNT(*) FROM ai_staff_member_events WHERE actor_user_id IS NOT NULL')->fetchColumn()===0
            &&(int)$pdo->query('SELECT COUNT(*) FROM westy_tenant_sponsors')->fetchColumn()===0,'T24 seed never names a human approval or sponsor');
        s3m_check((int)$pdo->query('SELECT COUNT(*) FROM ai_staff_member_events')->fetchColumn()===($slug==='8west'?6:0),'T1 one created event per seeded role');
        $afterJob=$pdo->query('SELECT * FROM jobs')->fetch();$stamp=$afterJob['created_by_ai_staff_id'];unset($afterJob['created_by_ai_staff_id']);
        s3m_check($stamp===null&&$afterJob===$beforeJob,'T1 every previous jobs value, including status, is unchanged');
        $afterSession=$pdo->query('SELECT * FROM westy_diag_sessions')->fetch();$stamp=$afterSession['ai_staff_id'];unset($afterSession['ai_staff_id']);
        s3m_check($stamp===null&&$afterSession===$beforeSession,'T1 preexisting session is not retroactively stamped');
        $audit=$pdo->query('SELECT actor_type,ai_staff_id,on_behalf_of_user_id FROM audit_log ORDER BY id')->fetchAll();
        s3m_check($audit===[['actor_type'=>null,'ai_staff_id'=>null,'on_behalf_of_user_id'=>null],['actor_type'=>null,'ai_staff_id'=>null,'on_behalf_of_user_id'=>null]],'T1 no backfill: rows written before the migration keep an empty actor_type');
        // M1 the read rule, on the real migrated rows and through the page's own filter: an empty
        // actor_type is a person when user_id is set and Milepost itself when it is not.
        $m1Read=static function(string $actor)use($pdo):array{
            [$where,$bind]=mp_audit_actor_where(mp_audit_actor_filters(['actor_type'=>$actor]),mp_audit_actor_columns($pdo));
            $q=$pdo->prepare('SELECT action FROM audit_log WHERE tenant_id=1'.$where.' ORDER BY id');$q->execute($bind);return $q->fetchAll(PDO::FETCH_COLUMN);
        };
        s3m_check(mp_audit_actor_columns($pdo),'M1 the audit page sees the migrated actor columns');
        s3m_check($m1Read('user')===['synthetic_human']&&$m1Read('system')===['synthetic_system']&&$m1Read('ai_staff')===[],
            'M1 an old row with no actor_type reads as a person when user_id is set and as Milepost when it is not');
        $pdo->exec("INSERT INTO audit_log(user_id,agent_id,action,detail,ip,tenant_id,actor_type) VALUES(1,1,'synthetic_new_human','','',1,'user'),(NULL,1,'synthetic_new_system','','',1,'system')");
        s3m_check($m1Read('user')===['synthetic_human','synthetic_new_human']&&$m1Read('system')===['synthetic_system','synthetic_new_system'],
            'M1 old rows and rows that name their actor are read together by the same filter');
        $fkQuery->execute([$schema]);$afterFks=array_values(array_filter($fkQuery->fetchAll(),static fn(array $fk):bool=>in_array($fk['TABLE_NAME'],$oldTables,true)));
        $beforeFks=array_values(array_filter($beforeFks,static fn(array $fk):bool=>in_array($fk['TABLE_NAME'],$oldTables,true)));
        s3m_check($afterFks===$beforeFks,'T1 no foreign key added to a hot existing table');
        foreach($oldTables as $table){$column=$table==='jobs'?'created_by_ai_staff_id':'ai_staff_id';$c=$pdo->query("SHOW COLUMNS FROM $table LIKE '$column'")->fetch();s3m_check($c&&$c['Null']==='YES','T1 additive nullable identity on '.$table);}
        mp_test_execute_sql_file($pdo,mp_test_migration('2026-11-22_ai_supervisor.sql'));
        $pdo->exec("INSERT INTO ai_spend_ledger(tenant_id,ai_staff_id,session_id,case_key,agent_id,purpose,provider,model,reserve_micro_usd)
            VALUES(1,1,1,'existing',1,'reviewer','openai','gpt-6-luna',100)");
        for($i=0;$i<2;++$i)mp_test_execute_sql_file($pdo,mp_test_migration('2026-11-23_ai_supervisor_samples.sql'));
        s3m_check($pdo->query("SHOW COLUMNS FROM ai_spend_ledger LIKE 'purpose'")->fetch()['Type']==="enum('planner','reviewer','supervisor')"
            && $pdo->query("SELECT purpose FROM ai_spend_ledger WHERE case_key='existing'")->fetchColumn()==='reviewer','S15 repeatable purpose extension preserves old rows');
        $indexes=$pdo->query("SHOW INDEX FROM ai_supervisor_samples WHERE Key_name='uq_supervisor_sample_review'")->fetchAll();
        s3m_check(array_column($indexes,'Column_name')===['tenant_id','case_id'] && (int)$indexes[0]['Non_unique']===0,'S15 only one sample per tenant and review');
    }finally{$admin->exec('DROP DATABASE `'.$schema.'`');}
}
echo "PASS $checks S3 migration checks\n";
