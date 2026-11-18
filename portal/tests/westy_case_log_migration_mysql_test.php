<?php
/** Exact S0-S3 predecessor DDL, including native terminal tables. No S4 dependency. */
declare(strict_types=1);
if(PHP_SAPI!=='cli')exit(2);
require_once __DIR__.'/sql_file.php';
$host=getenv('MILEPOST_TEST_DB_HOST');$base=getenv('MILEPOST_TEST_DB_NAME');
if(getenv('CI')!=='true'||!in_array($host,['127.0.0.1','localhost'],true)
    ||!preg_match('/^milepost_[a-z0-9_]*test[a-z0-9_]*$/',(string)$base)||getenv('MILEPOST_TEST_DB_ALLOW_DROP')!=='YES')exit(2);
$dsn='mysql:host='.$host.';port='.(getenv('MILEPOST_TEST_DB_PORT')?:3306).';charset=utf8mb4';
$user=getenv('MILEPOST_TEST_DB_USER');$password=getenv('MILEPOST_TEST_DB_PASS')?:'';
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
$admin=new PDO($dsn,$user,$password,$options);$schema=$base.'_s5_migration_'.bin2hex(random_bytes(3));
$admin->exec('CREATE DATABASE `'.$schema.'` CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci');
try {
    $p=new PDO($dsn.';dbname='.$schema,$user,$password,$options);
    mp_test_execute_sql($p,file_get_contents(__DIR__.'/../db/schema.sql'));
    // The base snapshot predates pool tenancy. The S5 actor trigger reads the T2 user binding.
    $p->exec('ALTER TABLE users ADD COLUMN tenant_id INT UNSIGNED NOT NULL DEFAULT 1 AFTER id');
    $p->exec('ALTER TABLE audit_log ADD COLUMN tenant_id INT UNSIGNED NULL');
    foreach (['2026-07-03_phase4_scripts_automations.sql','2026-09-07_westy_alert_workflows.sql',
        '2026-09-17_repair_execution.sql','2026-10-02_westy_alert_queue.sql','2026-10-04_westy_tenant_policies.sql',
        '2026-11-04_westy_unsent_repair_runs.sql','2026-11-04_westy_unsent_repair_attempts.sql',
        'desktop_interactive_sessions_v1.sql','endpoint_shell_v1.sql','endpoint_terminal_v2.sql',
        '2026-11-16_cron_heartbeats.sql','2026-11-17_westy_tenant_sponsors.sql','2026-11-18_ai_staff_registry.sql'] as $file)
        mp_test_execute_sql_file($p,mp_test_migration($file));
    $case='22222222-2222-4222-8222-222222222222';
    $p->exec("INSERT INTO tenants(id,slug,name) VALUES(1,'8west','Synthetic tenant')");
    $p->exec("INSERT INTO agents(id,agent_uid,auth_token_hash) VALUES(1,'11111111-1111-4111-8111-111111111111',REPEAT('0',64))");
    $p->prepare("INSERT INTO westy_diag_sessions(id,tenant_id,agent_id,workflow_key,problem) VALUES(1,1,1,?,'Synthetic case')")->execute([$case]);
    $p->prepare("INSERT INTO westy_alert_workflows(id,tenant_id,alert_id,agent_id,session_id,tenant_slug,customer_id)
        VALUES(?,1,1,1,1,'8west','11111111-1111-4111-8111-111111111111')")->execute([$case]);
    $migration=mp_test_migration('2026-11-20_westy_case_log.sql');
    $p->exec('SET SESSION lock_wait_timeout=7');
    mp_test_execute_sql_file($p,$migration);
    if ((int)$p->query('SELECT @@SESSION.lock_wait_timeout')->fetchColumn()!==60) throw new RuntimeException('M1 metadata lock timeout');
    // Replay just the first statement. The existing ALTER and triggers are once-only.
    $p->exec('SET SESSION lock_wait_timeout=7');
    $p->exec(mp_test_sql_statements(file_get_contents($migration))[0]);
    if ((int)$p->query('SELECT @@SESSION.lock_wait_timeout')->fetchColumn()!==60) throw new RuntimeException('M1 first statement must restore the metadata lock timeout on replay');
    $columns=$p->query('SHOW COLUMNS FROM westy_alert_workflows')->fetchAll();
    foreach (['log_sha256','log_sealed_seq','log_sealed_at','qa_state'] as $name) {
        $found=array_values(array_filter($columns,static fn(array $c):bool=>$c['Field']===$name));
        if (count($found)!==1 || $found[0]['Null']!=='YES') throw new RuntimeException('M1 additive nullable column '.$name);
    }
    $triggers=$p->query('SHOW TRIGGERS')->fetchAll();
    $names=['westy_case_log_insert','westy_case_log_no_update','westy_case_log_no_delete','westy_case_log_seal_forward','westy_case_log_outbox_frozen'];
    if (count(array_intersect($names,array_column($triggers,'Trigger')))!==count($names)) throw new RuntimeException('M1 missing trigger');
    $fk=$p->prepare("SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA=? AND TABLE_NAME IN ('westy_case_log_entries','westy_case_log_outbox')");$fk->execute([$schema]);
    if ((int)$fk->fetchColumn()!==0) throw new RuntimeException('M9 new history must have no reset-blocking FK');

    // Exercise the trigger directly so the PHP writer's exclusive workflow lock is out of the test.
    $append=$p->prepare("INSERT INTO westy_case_log_entries(tenant_id,case_id,seq,step_key,occurred_at,actor_type,actor_key,kind,summary,entry_sha256)
        VALUES(1,?,?,?,UTC_TIMESTAMP(),'system','system:milepost','note','Synthetic step.',?)");
    $append->execute([$case,1,'migration:1',hash('sha256','migration:1')]);
    $firstId=$p->lastInsertId();
    $p->exec('SET SESSION innodb_lock_wait_timeout=2');
    $reader=new PDO($dsn.';dbname='.$schema,$user,$password,$options);
    // Only the two existing records should be locked by the reader, leaving room for sequence two.
    $reader->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    $reader->beginTransaction();
    try {
        $hold=$reader->prepare('SELECT e.seq FROM westy_alert_workflows w JOIN westy_case_log_entries e ON e.tenant_id=w.tenant_id AND e.case_id=w.id
            WHERE w.tenant_id=1 AND w.id=? AND e.id=? FOR SHARE');
        $hold->execute([$case,$firstId]);
        if ((int)$hold->fetchColumn()!==1) throw new RuntimeException('M1 reader must hold the workflow and first log entry');
        $p->beginTransaction();
        $append->execute([$case,2,'migration:2',hash('sha256','migration:2')]);
        if ($append->rowCount()!==1) throw new RuntimeException('M1 next sequence must append while both rows are share-locked');
        $p->commit();
    } finally {
        if ($p->inTransaction()) $p->rollBack();
        $reader->rollBack();
    }
    // A full replay must stop at the existing once-only ALTER, with the timeout set and the two rows intact.
    $p->exec('SET SESSION lock_wait_timeout=7');
    try {
        mp_test_execute_sql_file($p,$migration);
        throw new RuntimeException('M1 expected duplicate column on full replay');
    } catch (PDOException $error) {
        if ((int)($error->errorInfo[1] ?? 0) !== 1060) throw $error;
    }
    $saved=$p->prepare('SELECT seq FROM westy_case_log_entries WHERE tenant_id=1 AND case_id=? ORDER BY seq');
    $saved->execute([$case]);
    if ((int)$p->query('SELECT @@SESSION.lock_wait_timeout')->fetchColumn()!==60
        || array_map('intval',$saved->fetchAll(PDO::FETCH_COLUMN))!==[1,2]) throw new RuntimeException('M1 replay affected timeout or history');
    echo "PASS M1 exact predecessor migration, replay timeout, nullable columns, triggers, shared-lock append, no reset-blocking FK\n";
} finally { $admin->exec('DROP DATABASE `'.$schema.'`'); }
