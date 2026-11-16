<?php
/** CI-only InnoDB settlement/race proof. Seeded evidence only; no computer executes a job. */
declare(strict_types=1);
require_once __DIR__ . '/sql_file.php';
$host = (string)getenv('MILEPOST_TEST_DB_HOST');
$base = (string)getenv('MILEPOST_TEST_DB_NAME');
if (PHP_SAPI !== 'cli' || getenv('CI') !== 'true' || !in_array($host, ['127.0.0.1', 'localhost'], true)
    || !preg_match('/^milepost_[a-z0-9_]*test[a-z0-9_]*$/D', $base)
    || getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES') exit(2);
$port = (int)(getenv('MILEPOST_TEST_DB_PORT') ?: 3306);
$user = (string)getenv('MILEPOST_TEST_DB_USER'); $pass = (string)getenv('MILEPOST_TEST_DB_PASS');
$suffix = bin2hex(random_bytes(6)); $schema = 'milepost_run_settlement_test_' . $suffix;
$root = sys_get_temp_dir() . '/mp-run-settlement-' . $suffix;
$options = [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES=>false];
$admin = new PDO("mysql:host=$host;port=$port;charset=utf8mb4", $user, $pass, $options);
$admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
$children = [];
mkdir($root . '/lib', 0700, true); mkdir($root . '/config', 0700); mkdir($root . '/public/api', 0700, true); mkdir($root . '/cron', 0700);
register_shutdown_function(static function () use ($admin, $schema, $root, &$children): void {
    global $p;
    if (isset($p) && $p->inTransaction()) $p->rollBack();
    foreach ($children as $process) if (is_resource($process)) { proc_terminate($process); proc_close($process); }
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
    $real = realpath($root); $parent = realpath(sys_get_temp_dir());
    if ($real === false || $parent === false || dirname($real) !== $parent || !str_starts_with(basename($real), 'mp-run-settlement-')) return;
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) { if ($file->isDir() && !$file->isLink()) rmdir($file->getPathname()); else unlink($file->getPathname()); }
    rmdir($real);
});
foreach (glob(__DIR__ . '/../lib/*.php') as $file) copy($file, $root . '/lib/' . basename($file));
copy(__DIR__ . '/../public/api/jobs.php', $root . '/public/api/jobs.php');
copy(__DIR__ . '/../cron/script_run_reconcile.php', $root . '/cron/script_run_reconcile.php');
$config = ['db'=>['host'=>$host,'port'=>$port,'name'=>$schema,'user'=>$user,'pass'=>$pass,'charset'=>'utf8mb4'],
    'tenancy'=>['mode'=>'pool'],'script_runs'=>['enabled'=>false],'force_https'=>false];
file_put_contents($root . '/config/config.php', '<?php return ' . var_export($config, true) . ';');
require_once $root . '/lib/tenancy.php';
require_once $root . '/lib/script_run_lifecycle.php';
$p = db();
mp_test_execute_sql($p, file_get_contents(__DIR__ . '/../db/schema.sql'));
$p->exec('ALTER TABLE users ADD tenant_id INT UNSIGNED NOT NULL DEFAULT 1');
$p->exec('ALTER TABLE clients ADD tenant_id INT UNSIGNED NOT NULL DEFAULT 1');
$p->exec('ALTER TABLE scripts ADD tenant_id INT UNSIGNED NULL DEFAULT 1');
$p->exec('ALTER TABLE agents ADD tenant_id INT UNSIGNED NOT NULL DEFAULT 1, ADD site_id INT UNSIGNED NULL,
    ADD group_id INT UNSIGNED NULL, ADD capabilities_json JSON NULL, ADD isolated TINYINT NOT NULL DEFAULT 0');
$p->exec("ALTER TABLE jobs ADD delivered_via VARCHAR(16) NOT NULL DEFAULT 'poll', ADD queued_at DATETIME NULL, ADD tool_action_id VARCHAR(64) NULL");
$p->exec('ALTER TABLE audit_log ADD tenant_id INT UNSIGNED NULL');
// Exact existing repair definition; the other migration tables belong to other subsystems.
foreach (mp_test_sql_statements(file_get_contents(mp_test_migration('2026-09-17_repair_execution.sql'))) as $sql) {
    if (preg_match('/CREATE TABLE IF NOT EXISTS repair_executions\s*\(/', $sql)) $p->exec($sql);
}
$p->exec("INSERT INTO tenants(id,slug,name) VALUES(1,'8west','Synthetic house'),(2,'synthetic-two','Synthetic two')");
tenant_bind(1);
$p->exec("INSERT INTO users(id,tenant_id,username,password_hash,role) VALUES(7,1,'synthetic-admin','fixture','admin'),(8,1,'synthetic-tech','fixture','tech'),(9,2,'synthetic-other','fixture','admin')");
$p->exec("INSERT INTO clients(id,tenant_id,name) VALUES(10,1,'Synthetic A'),(11,1,'Synthetic B'),(20,2,'Synthetic C')");
$agentInsert = $p->prepare("INSERT INTO agents(id,tenant_id,client_id,agent_uid,auth_token_hash,os_name) VALUES(?,?,?,?,?,'Windows 11')");
for ($id=1; $id<=14; $id++) $agentInsert->execute([$id,$id<=12?1:2,$id<=12?10:20,
    sprintf('00000000-0000-4000-8000-%012d',$id),hash('sha256','synthetic-token-'.$id)]);
$p->exec("INSERT INTO scripts(id,tenant_id,name,body) VALUES(3,1,'Synthetic script','Write-Output fixture'),(4,2,'Synthetic script two','Write-Output fixture')");
$checks = 0;
function srm_check(bool $ok, string $label, array $diagnostic=[]): void
{
    global $checks;
    if (!$ok) throw new RuntimeException($label . ($diagnostic === [] ? '' : ' | ' . json_encode($diagnostic,
        JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR)));
    $checks++;
}
function srm_row(string $table, int $id): array
{
    global $p;
    // Test-only fixed vocabulary, never request data.
    if (!in_array($table, ['jobs','script_runs','agents'], true)) throw new LogicException('fixture table');
    $q=$p->prepare("SELECT * FROM $table WHERE id=?"); $q->execute([$id]); return $q->fetch();
}
function srm_targets(int $run): array
{
    global $p; $q=$p->prepare('SELECT * FROM script_run_targets WHERE run_id=? ORDER BY agent_id'); $q->execute([$run]); return $q->fetchAll();
}
function srm_events(int $run, string $event): int
{
    // execute([...]) binds values as strings. Compare SQL text, not a JSON number to a JSON string.
    global $p; $q=$p->prepare('SELECT COUNT(*) FROM audit_log WHERE action=? AND JSON_UNQUOTE(JSON_EXTRACT(detail,\'$.run_id\'))=?');
    $q->execute(['script_run_'.$event,(string)$run]); return (int)$q->fetchColumn();
}
function srm_refuses(callable $call, string $label): void
{
    global $p;
    try { $call(); } catch (ScriptRunRefused $e) {
        srm_check(!$p->inTransaction(),$label.' leaves no open transaction');
        srm_check(true,$label); return;
    }
    throw new RuntimeException('Expected refusal: '.$label);
}
/** The real tenant seam deliberately refuses nesting a different binding. */
function srm_tenant(int $tenantId, callable $call): mixed
{
    $before=tenant_bound(); tenant_unbind();
    try { return tenant_scope($tenantId,$call); }
    finally { if($before!==null)tenant_bind($before); }
}
/** Only the guarded scratch test seeds prior delivery, including its actual repair receipt. */
function srm_seed(int $count=2, int $sent=1, int $age=0, array $overrides=[]): array
{
    global $p;
    $now=(string)$p->query('SELECT UTC_TIMESTAMP()')->fetchColumn();
    $run=['tenant_id'=>1,'created_by'=>7,'creator_snapshot_json'=>'{"id":7,"tenant_id":1,"role":"admin"}',
        'request_key'=>sprintf('%08x-0000-4000-8000-%012x',random_int(1,0x7fffffff),random_int(1,0x7fffffff)),
        'request_sha256'=>str_repeat('a',64),'script_id'=>3,'script_name'=>'Synthetic script','script_description'=>'Fixture',
        'script_version'=>1,'script_language'=>'powershell','script_platform'=>'powershell','script_risk'=>'low',
        'script_sha256'=>hash('sha256','Write-Output fixture'),'approval_fingerprint'=>str_repeat('b',64),
        'approval_snapshot_json'=>'{}','script_body'=>'Write-Output fixture','selection_json'=>'{}','target_count'=>$count,
        'offline_policy'=>'wait','concurrency_limit'=>10,'phase'=>'all','expires_at'=>gmdate('Y-m-d H:i:s',strtotime($now.' UTC')+3600),
        'admission_actor_id'=>7,'admission_actor_json'=>'{"id":7}','review_epoch'=>1,'resume_sample_floor'=>0];
    $run=array_replace($run,$overrides);
    $agentQuery=$p->prepare('SELECT * FROM agents WHERE tenant_id=? ORDER BY id');
    $agentQuery->execute([$run['tenant_id']]); $agents=array_slice($agentQuery->fetchAll(),0,$count);
    if(count($agents)!==$count)throw new LogicException('Insufficient synthetic agents');
    $q=$p->prepare('INSERT INTO script_runs ('.implode(',',array_keys($run)).') VALUES ('.implode(',',array_fill(0,count($run),'?')).')');
    $q->execute(array_values($run)); $rid=(int)$p->lastInsertId(); $jobs=[];
    for($i=1;$i<=$count;$i++) {
        $agent=$agents[$i-1]; $agentId=(int)$agent['id']; $delivered=$i<=$sent;
        $picked=$delivered?gmdate('Y-m-d H:i:s',strtotime($now.' UTC')-$age):null;
        $slot=$delivered?gmdate('Y-m-d H:i:s',strtotime($picked.' UTC')+360):null;
        $job=null;
        if($delivered) {
            $q=$p->prepare("INSERT INTO jobs(agent_id,created_by,job_type,payload,status,picked_at,script_run_id) VALUES(?,?,'powershell','Write-Output fixture','running',?,?)");
            $q->execute([$agentId,$run['created_by'],$picked,$rid]); $job=(int)$p->lastInsertId(); $jobs[]=$job;
            $q=$p->prepare("INSERT INTO repair_executions(tenant_id,agent_id,client_id,job_id,owner_token,owner_kind,subject_id,script_sha256,expires_at,delivered_at) VALUES(?,?,?,?,?,'operator',?,?,?,?)");
            $q->execute([$run['tenant_id'],$agentId,$agent['client_id'],$job,bin2hex(random_bytes(32)),$run['created_by'],
                $run['script_sha256'],gmdate('Y-m-d H:i:s',strtotime($picked.' UTC')+300),$picked]);
        }
        $q=$p->prepare('INSERT INTO script_run_targets(run_id,tenant_id,agent_id,client_id_snapshot,agent_uid_snapshot,computer_name,client_name,credential_sha256,state,job_id,job_status,sent_at,slot_expires_at,review_epoch) VALUES(?,?,?,?,?,\'Synthetic\',\'Synthetic client\',?,?,?,?,?,?,?)');
        $q->execute([$rid,$run['tenant_id'],$agentId,$agent['client_id'],$agent['agent_uid'],script_run_credential_sha256($agent['agent_uid'],$agent['auth_token_hash']),
            $delivered?'sent':'pending',$job,$delivered?'running':null,$picked,$slot,$run['review_epoch']]);
    }
    return [$rid,$jobs];
}
/** Drain both pipes without blocking; retain the first exit status even on PHP versions that reap it. */
function srm_poll_worker(array &$worker): void
{
    if ($worker['running'] && is_resource($worker['process'])) {
        $status=proc_get_status($worker['process']);
        $worker['running']=$status['running'];
        if (!$status['running']) { $worker['exit']=$status['exitcode']; $worker['signal']=$status['termsig']; }
    }
    foreach ([1=>'out',2=>'err'] as $fd=>$key) {
        if (is_resource($worker['pipes'][$fd])) $worker[$key] .= stream_get_contents($worker['pipes'][$fd]);
    }
}
/** Diagnostic queries never decide whether a barrier passed. They must not hide the original failure. */
function srm_worker_diagnostic(array &$worker): array
{
    global $admin;
    srm_poll_worker($worker);
    $detail=['worker'=>$worker['name'],'connection'=>$worker['connection'],'owner'=>$worker['owner']??null,
        'running'=>$worker['running'],'exit'=>$worker['exit'],'signal'=>$worker['signal']??null,
        'session'=>$worker['session']??null,'last_observed_waits'=>$worker['waits']??[],
        'stdout'=>substr($worker['out'],0,600),'stderr'=>substr($worker['err'],0,1200)];
    if (!empty($worker['probe_error'])) $detail['probe_error']=$worker['probe_error'];
    if ($worker['connection'] !== null) {
        foreach ([
            'threads'=>'SELECT PROCESSLIST_ID, PROCESSLIST_COMMAND, PROCESSLIST_STATE, LEFT(PROCESSLIST_INFO,240) AS sql_text
                FROM performance_schema.threads WHERE PROCESSLIST_ID IN (?,?)',
            'transactions'=>'SELECT trx_mysql_thread_id, trx_id, trx_state, LEFT(trx_query,240) AS sql_text
                FROM information_schema.innodb_trx WHERE trx_mysql_thread_id IN (?,?)',
        ] as $name=>$sql) {
            try { $q=$admin->prepare($sql); $q->execute([$worker['connection'],$worker['owner']??0]); $detail[$name]=$q->fetchAll(); }
            catch (Throwable $error) { $detail[$name]=substr($error->getMessage(),0,300); }
        }
    }
    return $detail;
}
function srm_worker_check(bool $ok, string $label, array &$worker): void
{
    srm_check($ok,$label,$ok?[]:srm_worker_diagnostic($worker));
}
function srm_start_worker(array $command, string $input=''): array
{
    global $children;
    $process=proc_open($command,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    srm_check(is_resource($process),'worker starts',['worker'=>basename($command[1]),'running'=>false,
        'connection'=>null,'exit'=>null,'stderr'=>null,'start_error'=>error_get_last()['message']??null]);
    $children[]=$process;
    stream_set_blocking($pipes[1],false); stream_set_blocking($pipes[2],false);
    if ($input!=='') fwrite($pipes[0],$input);
    fclose($pipes[0]);
    return ['name'=>basename($command[1]),'process'=>$process,'pipes'=>$pipes,'out'=>'','err'=>'',
        'running'=>true,'exit'=>null,'connection'=>null];
}
function srm_finish_worker(array &$worker): void
{
    $until=microtime(true)+30;
    do { srm_poll_worker($worker); if (!$worker['running']) break; usleep(20000); } while (microtime(true)<$until);
    srm_worker_check(!$worker['running'],'worker exits within 30 seconds',$worker);
    // One last drain after exit, then close. Do not replace a captured exit code with proc_close()'s -1.
    srm_poll_worker($worker);
    fclose($worker['pipes'][1]); fclose($worker['pipes'][2]);
    $exit=proc_close($worker['process']);
    if ($worker['exit']===null || $worker['exit']<0) $worker['exit']=$exit;
    srm_worker_check($worker['exit']===0 && $worker['err']==='','worker exits successfully without stderr',$worker);
}
/** Identify B by its connection; the independently cached INNODB_TRX view is diagnostic only. */
function srm_wait_on_tenant(array &$worker, int $owner, string $label): void
{
    global $admin,$schema;
    $worker['owner']=$owner;
    $until=microtime(true)+10;
    do {
        srm_poll_worker($worker);
        if (str_contains($worker['out'],"\n") || !$worker['running']) break;
        usleep(20000);
    } while (microtime(true)<$until);
    $line=explode("\n",$worker['out'],2)[0];
    $session=json_decode($line,true);
    if (is_array($session)) {
        $worker['session']=$session;
        $worker['connection']=isset($session['connection'])?(int)$session['connection']:null;
    }
    srm_worker_check(str_contains($worker['out'],"\n") && ($worker['connection']??0)>0
        && $worker['connection']!==$owner && ($session['autocommit']??null)===1
        && ($session['isolation']??null)==='REPEATABLE-READ' && ($session['lock_wait_timeout']??null)===60,
        $label.'; worker reports its connection and session',$worker);
    $blocked=false;$until=microtime(true)+10;
    try {
        $wait=$admin->prepare('SELECT waiter.PROCESSLIST_ID AS waiter, holder.PROCESSLIST_ID AS holder,
            requested.OBJECT_SCHEMA AS requested_schema, requested.OBJECT_NAME AS requested_table,
            requested.INDEX_NAME AS requested_index, requested.LOCK_TYPE AS requested_type,
            requested.LOCK_MODE AS requested_mode, requested.LOCK_STATUS AS requested_status, requested.LOCK_DATA AS requested_row,
            granted.OBJECT_SCHEMA AS granted_schema, granted.OBJECT_NAME AS granted_table,
            granted.INDEX_NAME AS granted_index, granted.LOCK_TYPE AS granted_type,
            granted.LOCK_MODE AS granted_mode, granted.LOCK_STATUS AS granted_status, granted.LOCK_DATA AS granted_row
            FROM performance_schema.data_lock_waits w
            JOIN performance_schema.data_locks requested
                ON requested.ENGINE=w.ENGINE AND requested.ENGINE_LOCK_ID=w.REQUESTING_ENGINE_LOCK_ID
            JOIN performance_schema.data_locks granted
                ON granted.ENGINE=w.ENGINE AND granted.ENGINE_LOCK_ID=w.BLOCKING_ENGINE_LOCK_ID
            JOIN performance_schema.threads waiter ON waiter.THREAD_ID=w.REQUESTING_THREAD_ID
            JOIN performance_schema.threads holder ON holder.THREAD_ID=w.BLOCKING_THREAD_ID
            WHERE waiter.PROCESSLIST_ID=?');
        do {
            srm_poll_worker($worker);
            $wait->execute([$worker['connection']]);$worker['waits']=$wait->fetchAll();
            $onlyTenant=$worker['waits']!==[];$heldByOwner=false;
            foreach ($worker['waits'] as $row) {
                $onlyTenant=$onlyTenant && (int)$row['waiter']===$worker['connection']
                    && $row['requested_schema']===$schema && $row['requested_table']==='tenants'
                    && $row['requested_index']==='PRIMARY' && $row['requested_type']==='RECORD'
                    && $row['requested_status']==='WAITING' && str_starts_with($row['requested_mode'],'X')
                    && (string)$row['requested_row']==='1';
                // A second duplicate can also wait behind the first waiting child. Require A's granted lock too.
                if ((int)$row['holder']===$owner && $row['granted_schema']===$schema
                    && $row['granted_table']==='tenants' && $row['granted_index']==='PRIMARY'
                    && $row['granted_type']==='RECORD' && $row['granted_status']==='GRANTED'
                    && str_starts_with($row['granted_mode'],'X') && (string)$row['granted_row']==='1') $heldByOwner=true;
            }
            $blocked=$onlyTenant && $heldByOwner;
            if ($blocked || !$worker['running']) break;
            usleep(20000);
        } while (microtime(true)<$until);
    } catch (Throwable $error) { $worker['probe_error']=substr($error->getMessage(),0,500); }
    srm_worker_check($blocked,$label,$worker);
}
/** Return the decoded endpoint response and its completed worker for assertion diagnostics. */
function srm_page(array $env, array $body=[]): array
{
    global $root;
    $worker=srm_start_worker([PHP_BINARY,__DIR__.'/run_page.php',$root.'/public/api/jobs.php',base64_encode(json_encode($env))],json_encode($body));
    srm_finish_worker($worker);
    $response=json_decode($worker['out'],true);
    srm_worker_check(is_array($response),'endpoint worker returns a JSON object',$worker);
    return [$response,$worker];
}
srm_check(script_runs_storage_available($p) && !script_runs_enabled(), 'installed storage with default-off admission');
[$run,$jobs]=srm_seed();
$jobBefore=srm_row('jobs',$jobs[0]);$runBefore=srm_row('script_runs',$run);$targetsBefore=srm_targets($run);
// run_page assigns $_GET verbatim; an HTTP query parameter is a string, not a JSON integer.
[$r,$pageWorker]=srm_page(['method'=>'GET','auth'=>'synthetic-token-1','get'=>['job_id'=>(string)$jobs[0]]]);
srm_worker_check(($r['ok']??false) && array_key_exists('job',$r) && $r['job']===null && ($r['reason']??'')==='polling_required'
    && srm_row('jobs',$jobs[0])===$jobBefore && srm_row('script_runs',$run)===$runBefore && srm_targets($run)===$targetsBefore,
    '#974 by-ID path refuses a valid linked delivery without mutation',$pageWorker);
[$r,$pageWorker]=srm_page(['method'=>'POST','auth'=>'synthetic-token-1'],['job_id'=>$jobs[0],'status'=>'done','exit_code'=>0,'output'=>'Synthetic result']);
srm_worker_check(($r['ok']??false) && srm_targets($run)[0]['state']==='succeeded', 'actual polling POST accepts installed receipt with switch off',$pageWorker);
// Independently inspect the physical row before relying on the run-scoped counting helper.
$audits=$p->query("SELECT tenant_id,agent_id,detail FROM audit_log WHERE action='script_run_result' ORDER BY id")->fetchAll();
srm_worker_check(count($audits)===1,'one physical result audit row',$pageWorker);
$detail=json_decode($audits[0]['detail'],true,512,JSON_THROW_ON_ERROR);
srm_worker_check((int)$audits[0]['tenant_id']===1 && (int)$audits[0]['agent_id']===1
    && $detail['run_id']===$run && $detail['job_id']===$jobs[0] && $detail['agent_id']===1
    && $detail['job_status']==='done' && $detail['exit_code']===0,'result audit preserves numeric IDs and receipt provenance',$pageWorker);
srm_worker_check(srm_events($run,'result')===1,'single run-scoped result audit',$pageWorker);
srm_worker_check(srm_row('jobs',$jobs[0])['delivered_via']==='poll','receipt preserves polling provenance',$pageWorker);
$before=srm_row('script_runs',$run);$jobBefore=srm_row('jobs',$jobs[0]);$targetsBefore=srm_targets($run);
script_run_receive($p,srm_row('agents',1),$jobs[0],'done',0,'Synthetic result');
srm_check(srm_row('script_runs',$run)===$before && srm_row('jobs',$jobs[0])===$jobBefore
    && srm_targets($run)===$targetsBefore && srm_events($run,'result')===1, 'duplicate is a no-write success');
$r=script_run_receive($p,srm_row('agents',1),$jobs[0],'error',1,'Conflicting result');
srm_check(($r['conflict']??false) && srm_row('jobs',$jobs[0])['output']==='Synthetic result' && srm_events($run,'result_conflict')===1, 'first terminal receipt survives conflict');
srm_refuses(fn()=>script_run_cancel($p,$run,8),'technician controls wait for PR T');
$r=script_run_cancel($p,$run,7);
srm_check($r['totals']['not_started']===1 && srm_row('script_runs',$run)['close_reason']==='cancelled','cancel unsent remainder while off');
$revision=srm_row('script_runs',$run)['revision']; script_run_cancel($p,$run,7);
srm_check(srm_row('script_runs',$run)['revision']===$revision && srm_events($run,'cancelled')===1,'cancel replay is idempotent');

[$run,$jobs]=srm_seed(2,1);
script_run_cancel($p,$run,7);
srm_check(srm_row('jobs',$jobs[0])['status']==='running','cancel preserves delivered job');
script_run_receive($p,srm_row('agents',1),$jobs[0],'done',0,'Late after cancel');
srm_check(srm_row('script_runs',$run)['close_reason']==='cancelled' && srm_events($run,'late_result')===1,'late receipt does not reopen admission');

// Time is fixed on this connection for exact 359/360/361-second boundaries.
$clock=time(); $p->exec('SET timestamp='.$clock);
foreach([359=>'sent',360=>'unknown',361=>'unknown'] as $age=>$state) {
    [$run,$jobs]=srm_seed(2,1,$age); script_run_reconcile($p,$run);
    srm_check(srm_targets($run)[0]['state']===$state,'slot boundary '.$age);
    if($age>=360) {
        $job=srm_row('jobs',$jobs[0]);
        srm_check($job['status']==='expired' && $job['exit_code']===null && $job['output']===null,'timeout invents no exit/output');
        srm_check(srm_row('script_runs',$run)['pause_reason']==='outcome_threshold','initial unknown pauses pending work');
        script_run_receive($p,srm_row('agents',1),$jobs[0],'done',0,'Late success');
        srm_check(srm_targets($run)[0]['state']==='succeeded' && srm_row('script_runs',$run)['paused_at']!==null,'late success replaces unknown without auto-resume');
    }
}
$p->exec('SET timestamp=0');
[$run,$jobs]=srm_seed(4,3,400,['review_epoch'=>2,'resume_sample_floor'=>10]); script_run_reconcile($p,$run);
srm_check(srm_row('script_runs',$run)['paused_at']!==null && srm_events($run,'paused')===1,'third timeout-only unknown pauses floor-ten epoch');
script_run_reconcile($p,$run);srm_check(srm_events($run,'paused')===1,'repeated cron does not duplicate pause');
[$run,$jobs]=srm_seed(6,5,0,['review_epoch'=>2,'resume_sample_floor'=>5]);
foreach($jobs as $index=>$job) {
    script_run_receive($p,srm_row('agents',$index+1),$job,'error',1,'Synthetic failure');
    srm_check((srm_row('script_runs',$run)['paused_at']!==null)===($index===4),'post-resume bad-outcome floor '.$index);
}
[$run,$jobs]=srm_seed(3,2,0,['review_epoch'=>2,'resume_sample_floor'=>5]);
$p->prepare('UPDATE script_run_targets SET review_epoch=1 WHERE run_id=? AND agent_id=1')->execute([$run]);
script_run_receive($p,srm_row('agents',1),$jobs[0],'error',1,'Old acknowledged failure');
script_run_receive($p,srm_row('agents',2),$jobs[1],'done',null,'No exit');
srm_check(srm_row('script_runs',$run)['paused_at']===null && srm_targets($run)[1]['state']==='unknown','old epoch and NULL-exit evidence stay distinct');
[$run,$jobs]=srm_seed(2,1,0,['phase'=>'pilot','pilot_agent_id'=>1]);
script_run_receive($p,srm_row('agents',1),$jobs[0],'done',0,'Pilot result');
srm_check(srm_row('script_runs',$run)['phase']==='awaiting_release' && srm_targets($run)[1]['job_id']===null,'pilot never auto-promotes');

[$run,$jobs]=srm_seed(2,1);
$p->exec("UPDATE agents SET client_id=11,auth_token_hash=SHA2('synthetic-replacement',256) WHERE id=1");
[$r,$pageWorker]=srm_page(['method'=>'POST','auth'=>'synthetic-token-1'],['job_id'=>$jobs[0],'status'=>'done','exit_code'=>0]);
srm_worker_check(($r['ok']??true)===false && srm_row('jobs',$jobs[0])['status']==='running','revoked token fails normal authentication',$pageWorker);
[$r,$pageWorker]=srm_page(['method'=>'POST','auth'=>'synthetic-replacement'],['job_id'=>$jobs[0],'status'=>'done','exit_code'=>0,'output'=>'Moved and reset']);
srm_worker_check(($r['ok']??false) && srm_targets($run)[0]['state']==='succeeded','valid replacement token and same-tenant client move accepted',$pageWorker);
$p->exec("UPDATE agents SET client_id=10,auth_token_hash=SHA2('synthetic-token-1',256) WHERE id=1");
[$run,$jobs]=srm_seed(2,1);$stale=srm_row('agents',1);
$p->exec("UPDATE agents SET auth_token_hash=SHA2('synthetic-replacement',256) WHERE id=1");
srm_refuses(fn()=>script_run_receive($p,$stale,$jobs[0],'done',0,'stale'),'token rotates between authentication and locked receipt');
$p->exec("UPDATE agents SET auth_token_hash=SHA2('synthetic-token-1',256),tenant_id=2,client_id=20 WHERE id=1");
srm_tenant(2,static function()use($p,$run,$jobs):void {
    srm_refuses(fn()=>script_run_receive($p,srm_row('agents',1),$jobs[0],'done',0,'foreign'),'cross-tenant reassignment refuses receipt');
    $filter=script_runs_history_filter($p);$q=$p->prepare('SELECT id FROM jobs WHERE id=? AND '.$filter['sql']);$q->execute(array_merge([$jobs[0]],$filter['params']));
    srm_check($q->fetchColumn()===false,'computer history hides former tenant run');
    $filter=script_runs_history_filter($p,'j');$q=$p->prepare('SELECT j.id FROM jobs j WHERE j.id=? AND '.$filter['sql']);$q->execute(array_merge([$jobs[0]],$filter['params']));
    srm_check($q->fetchColumn()===false,'aliased detail/timeline history also hides former tenant run');
});
$p->exec('UPDATE agents SET tenant_id=1,client_id=10 WHERE id=1');
srm_refuses(fn()=>script_run_receive($p,srm_row('agents',2),$jobs[0],'done',0,'wrong computer'),'wrong agent cannot report child');
$filter=script_runs_history_filter($p);$q=$p->prepare('SELECT id FROM jobs WHERE id=? AND '.$filter['sql']);$q->execute(array_merge([$jobs[0]],$filter['params']));
srm_check((int)$q->fetchColumn()===$jobs[0],'original tenant history retains linked evidence');

// Required audit failure rolls back job, target and parent, including cancelled/pause flags.
[$run,$jobs]=srm_seed(2,1);$jobBefore=srm_row('jobs',$jobs[0]);$targetsBefore=srm_targets($run);$runBefore=srm_row('script_runs',$run);
// Fail after the result audit, so that earlier evidence must also roll back.
$p->exec("CREATE TRIGGER synthetic_audit_failure BEFORE INSERT ON audit_log FOR EACH ROW BEGIN
    IF NEW.action='script_run_paused' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic audit failure'; END IF; END");
try { script_run_receive($p,srm_row('agents',1),$jobs[0],'error',1,'must rollback'); throw new LogicException('audit failure ignored'); }
catch(PDOException $error) { srm_check((int)($error->errorInfo[1]??0)===1644 && !$p->inTransaction()
    && srm_row('jobs',$jobs[0])===$jobBefore && srm_targets($run)===$targetsBefore && srm_row('script_runs',$run)===$runBefore
    && srm_events($run,'result')===0 && srm_events($run,'paused')===0,'atomic receipt and pause rollback on audit failure'); }
$p->exec('DROP TRIGGER synthetic_audit_failure');
// Cancellation has written its parent request, target and target audit before this failure.
$p->exec("CREATE TRIGGER synthetic_audit_failure BEFORE INSERT ON audit_log FOR EACH ROW BEGIN
    IF NEW.action='script_run_cancelled' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic audit failure'; END IF; END");
try { script_run_cancel($p,$run,7); throw new LogicException('cancel audit failure ignored'); }
catch(PDOException $error) { srm_check((int)($error->errorInfo[1]??0)===1644 && !$p->inTransaction()
    && srm_row('jobs',$jobs[0])===$jobBefore && srm_targets($run)===$targetsBefore && srm_row('script_runs',$run)===$runBefore
    && srm_events($run,'target_closed')===0 && srm_events($run,'cancelled')===0,'atomic cancel rollback on audit failure'); }
$p->exec('DROP TRIGGER synthetic_audit_failure');

[$run,$jobs]=srm_seed(2,1);
$p->prepare('DELETE FROM repair_executions WHERE job_id=?')->execute([$jobs[0]]);$p->prepare('DELETE FROM jobs WHERE id=?')->execute([$jobs[0]]);
script_run_reconcile($p,$run);
srm_check(srm_targets($run)[0]['state']==='unavailable' && srm_targets($run)[0]['job_id']===$jobs[0],'missing child retains immutable link and unknown evidence');
[$run,$jobs]=srm_seed(1,1);script_run_receive($p,srm_row('agents',1),$jobs[0],'done',0,'retained');
$p->prepare('DELETE FROM repair_executions WHERE job_id=?')->execute([$jobs[0]]);$p->prepare('DELETE FROM jobs WHERE id=?')->execute([$jobs[0]]);
script_run_reconcile($p,$run);srm_check(srm_targets($run)[0]['state']==='succeeded','missing output does not erase definite prior result');

// Never-delivered linked rows can only expire; unsolicited completion is refused.
[$run,$jobs]=srm_seed(1,1);
$p->prepare("UPDATE jobs SET status='queued',picked_at=NULL WHERE id=?")->execute([$jobs[0]]);
$p->prepare('UPDATE repair_executions SET delivered_at=NULL WHERE job_id=?')->execute([$jobs[0]]);
$p->prepare("UPDATE script_run_targets SET state='pending',sent_at=NULL,slot_expires_at=NULL WHERE run_id=?")->execute([$run]);
srm_refuses(fn()=>script_run_receive($p,srm_row('agents',1),$jobs[0],'done',0,'unsolicited'),'unsent receipt refused');
script_run_cancel($p,$run,7);
srm_check(srm_row('jobs',$jobs[0])['status']==='expired' && srm_targets($run)[0]['reason_code']==='cancelled','canonical unclaimed expiry writer');
srm_refuses(fn()=>script_run_receive($p,srm_row('agents',1),$jobs[0],'done',0,'unsolicited'),'expired-before-delivery receipt refused');

// A deterministic process barrier proves the tenant lock comes BEFORE the job writer.
file_put_contents($root.'/settlement-worker.php', <<<'PHP'
<?php
declare(strict_types=1);
require __DIR__.'/lib/tenancy.php'; require __DIR__.'/lib/script_run_lifecycle.php'; tenant_bind(1); $p=db();
// Longer than both workers' bounded startup/wait probes together; never change global server settings.
$p->exec('SET SESSION innodb_lock_wait_timeout=60');
$session=$p->query('SELECT CONNECTION_ID() AS connection, @@SESSION.autocommit AS autocommit,
    @@SESSION.transaction_isolation AS isolation, @@SESSION.innodb_lock_wait_timeout AS lock_wait_timeout')->fetch();
foreach (['connection','autocommit','lock_wait_timeout'] as $key) $session[$key]=(int)$session[$key];
echo json_encode($session,JSON_THROW_ON_ERROR)."\n"; fflush(STDOUT);
try {
    $job=(int)$argv[1]; $q=$p->query('SELECT * FROM agents WHERE id=1');
    script_run_receive($p,$q->fetch(),$job,'done',0,'race receipt'); echo "received\n";
} catch (Throwable $error) { fwrite(STDERR,get_class($error).': '.$error->getMessage()."\n"); exit(1); }
PHP);
$ownerSession=$p->query('SELECT CONNECTION_ID() AS connection, @@SESSION.autocommit AS autocommit,
    @@SESSION.transaction_isolation AS isolation')->fetch();
$owner=(int)$ownerSession['connection'];
srm_check(!$p->inTransaction() && (int)$ownerSession['autocommit']===1 && $ownerSession['isolation']==='REPEATABLE-READ',
    'race owner starts outside a transaction with normal session settings',$ownerSession);
[$run,$jobs]=srm_seed(2,1,400);$worker=[];
script_run_transaction($p,$run,static function(array $lockedRun,array $targets,array $tenant,string $now)use($p,$root,$jobs,$owner,&$worker):void {
    // The real root has already locked tenant -> run -> targets; no job lock has been taken yet.
    $worker=srm_start_worker([PHP_BINARY,$root.'/settlement-worker.php',(string)$jobs[0]]);
    srm_wait_on_tenant($worker,$owner,'receipt waits on tenant while reconciler owns ordered transaction');
    srm_worker_check(srm_row('jobs',$jobs[0])['status']==='running','blocked receipt performs no early job UPDATE',$worker);
    [$lockedJobs,$repairs]=script_run_lock_children($p,$targets);
    $changed=script_run_fold_due($p,$lockedRun,$targets,$lockedJobs,$repairs,$tenant,$now);
    script_run_finish($p,$lockedRun,$targets,$now,$changed);
});
srm_finish_worker($worker);
srm_worker_check(str_ends_with($worker['out'],"\nreceived\n"),'blocked receipt completes after reconciliation commits',$worker);
srm_worker_check(srm_targets($run)[0]['state']==='succeeded' && srm_events($run,'late_result')===1
    && srm_events($run,'paused')===1 && srm_row('script_runs',$run)['paused_at']!==null,
    'race converges once without reopening pause',$worker);

// Concurrent retries contend on the same tenant and still persist exactly one receipt.
[$run,$jobs]=srm_seed(2,1);$p->beginTransaction();$p->query('SELECT id FROM tenants WHERE id=1 FOR UPDATE')->fetchAll();
$workers=[];
for($i=0;$i<2;$i++) {
    $workers[]=srm_start_worker([PHP_BINARY,$root.'/settlement-worker.php',(string)$jobs[0]]);
    srm_wait_on_tenant($workers[$i],$owner,'concurrent duplicate '.$i.' waits at tenant barrier');
    srm_worker_check(srm_row('jobs',$jobs[0])['status']==='running','blocked duplicate '.$i.' performs no early job UPDATE',$workers[$i]);
}
$p->commit();
foreach($workers as $i=>&$worker) {
    srm_finish_worker($worker);
    srm_worker_check(str_ends_with($worker['out'],"\nreceived\n"),'concurrent duplicate '.$i.' returns success',$worker);
}
unset($worker);
$once=srm_events($run,'result')===1 && srm_events($run,'result_conflict')===0 && srm_targets($run)[0]['state']==='succeeded';
srm_check($once,'two polling retries write one first receipt',
    $once?[]:['workers'=>[srm_worker_diagnostic($workers[0]),srm_worker_diagnostic($workers[1])]]);

[$run,$jobs]=srm_seed(2,1,400,['expires_at'=>'2000-01-01 00:00:00']);
$worker=srm_start_worker([PHP_BINARY,$root.'/cron/script_run_reconcile.php']);
srm_finish_worker($worker);
srm_worker_check(str_contains($worker['out'],'"internal_error":0'),'actual CLI cron works while admission is off',$worker);
srm_worker_check(srm_targets($run)[0]['state']==='unknown' && srm_targets($run)[1]['reason_code']==='deadline','cron settles due slots and deadline',$worker);
[$run,$jobs]=srm_seed(2,1,400,['tenant_id'=>2,'created_by'=>9,'creator_snapshot_json'=>'{"id":9,"tenant_id":2,"role":"admin"}',
    'script_id'=>4,'admission_actor_id'=>9,'admission_actor_json'=>'{"id":9}']);
$p->exec("UPDATE tenants SET status='suspended' WHERE id=2");
$counts=srm_tenant(2,static fn()=>script_run_reconcile_tenant($p));
srm_check($counts['internal_error']===0 && srm_targets($run)[0]['state']==='unknown' && srm_targets($run)[1]['reason_code']==='tenant_access_changed','inactive tenant retains settlement with no admission');
$p->exec("UPDATE tenants SET status='active' WHERE id=2");
[$planRun,$planJobs]=srm_seed(2,1,400,['expires_at'=>'2000-01-01 00:00:00']);
$plan=$p->query("EXPLAIN SELECT id FROM script_runs FORCE INDEX (idx_script_runs_due) WHERE tenant_id=1 AND closed_at IS NULL AND expires_at<=UTC_TIMESTAMP() AND id>0 ORDER BY id LIMIT 32")->fetch();
srm_check($plan['key']==='idx_script_runs_due','deadline page uses reviewed parent index');
$plan=$p->query("EXPLAIN SELECT DISTINCT run_id FROM script_run_targets FORCE INDEX (idx_script_run_targets_tenant_slot) WHERE tenant_id=1 AND state='sent' AND slot_expires_at<=UTC_TIMESTAMP() AND run_id>0 ORDER BY run_id LIMIT 32")->fetch();
srm_check($plan['key']==='idx_script_run_targets_tenant_slot','slot page uses reviewed target index');

// Compatibility after rollback: fresh PDO probes, no generic fallback on partial storage.
$fresh=static fn()=>new PDO("mysql:host=$host;port=$port;dbname=$schema;charset=utf8mb4",$user,$pass,$options);
$jobBefore=srm_row('jobs',$planJobs[0]);$runBefore=srm_row('script_runs',$planRun);$targetsBefore=srm_targets($planRun);
$p->exec('ALTER TABLE script_run_targets DROP INDEX idx_script_run_targets_tenant_slot');
srm_check(script_run_reconcile_tenant($fresh())['storage_unavailable']===1,'partial index installation safely skips cron');
// $jobs belongs to tenant 2 here. Use the valid tenant-1 child so discovery reaches the schema probe.
$partial=$fresh();
try { script_run_receive($partial,srm_row('agents',1),$planJobs[0],'done',0,'partial'); throw new LogicException('partial schema accepted receipt'); }
catch(ScriptRunUnavailable) { srm_check(!$partial->inTransaction()
    && srm_row('jobs',$planJobs[0])===$jobBefore && srm_row('script_runs',$planRun)===$runBefore && srm_targets($planRun)===$targetsBefore,
    'partial schema receipt remains unavailable without mutation'); }
srm_check(script_runs_history_filter($fresh())['sql']==='jobs.script_run_id IS NULL','partial history hides all linked output');
echo "script-run lifecycle MySQL: $checks passed\n";
