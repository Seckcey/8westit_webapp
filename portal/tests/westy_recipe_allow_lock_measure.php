<?php
/** Manual lab measurement using the disposable repair fixture and its synthetic staff identity.
 * With the same MILEPOST_TEST_DB_* variables as westy_recipe_allow_mysql_test.php:
 * php portal/tests/westy_recipe_allow_lock_measure.php [--rows=500000]
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES'
    || !preg_match('/\Amilepost_[a-z0-9_]*test[a-z0-9_]*\z/', (string)getenv('MILEPOST_TEST_DB_NAME'))) exit(2);

function measure_wait(callable $ready, string $dir, int $seconds = 3600): void
{
    $end = hrtime(true) + $seconds * 1000000000;
    while (!$ready()) {
        clearstatcache();
        if (is_file($dir.'/abort') || hrtime(true) >= $end) throw new RuntimeException('Worker barrier failed in '.basename($dir));
        usleep(10000);
    }
}

function measure_error(Throwable $error): string
{
    for ($e=$error; $e; $e=$e->getPrevious()) {
        if ($e instanceof PDOException) {
            if ((int)($e->errorInfo[1] ?? 0) === 1205) return 'lock_wait_timeouts';
            if ((int)($e->errorInfo[1] ?? 0) === 1213 || $e->getCode() === '40001') return 'deadlocks';
        }
    }
    throw $error;
}

function measure_actor(): void
{
    $_SERVER['REQUEST_METHOD']='POST';
    $_POST=['csrf'=>'synthetic-s1-csrf'];
    $GLOBALS['s1_fixture_user']=['id'=>1,'tenant_id'=>1,'role'=>'admin'];
}

function measure_audit(PDO $db): PDOStatement
{
    return $db->prepare("INSERT INTO audit_log(tenant_id,agent_id,action,detail,actor_type,created_at)
        VALUES(1,?,'job_result',?,'system',UTC_TIMESTAMP())");
}

function measure_worker(string $root, string $phase, string $role, int $number): void
{
    global $CONFIG; // The staged bootstrap populates this request's db()/cfg() configuration.
    $root=realpath($root);
    if (!$root || dirname($root)!==realpath(sys_get_temp_dir()) || !preg_match('/\Amp-repair-[a-f0-9]{12}\z/',basename($root))
        || !in_array($phase,['absent','present'],true) || !in_array($role,['mint','audit','readwrite','stop'],true)) {
        throw new RuntimeException('Expected a disposable repair fixture');
    }
    $dir=$root.'/'.$phase;
    $tag=$role.'-'.$number;
    try {
        require_once __DIR__.'/westy_s1_fixture.php';
        require $root.'/lib/westy_diag_driver.php';
        require_once $root.'/lib/client_autonomy.php';
        tenant_bind(1);
        $db=db();
        if (!preg_match('/\A'.preg_quote((string)getenv('MILEPOST_TEST_DB_NAME'),'/').'_repair_[0-9a-f]{6}\z/',
            (string)$db->query('SELECT DATABASE()')->fetchColumn())) throw new RuntimeException('Disposable schema mismatch');
        $db->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $db->exec('SET SESSION innodb_lock_wait_timeout=5');
        $GLOBALS['CONFIG']['repair_execution']['scope']='internal_pilot';
        measure_actor();
        $key='maint_clear_temp';
        $body=array_column(mp_builtin_script_catalog(),'body','key')[$key];
        $agent=100+$number;
        if ($role==='mint' && repair_execution_required($db,$agent)) throw new RuntimeException('Measured agent unexpectedly fenced');
        $insert=measure_audit($db);
        $result=['lock_wait_timeouts'=>0,'deadlocks'=>0,'minted'=>0,'denied'=>0,'audit_inserts'=>0,'stop_committed'=>false,'ms'=>[]];
        touch($dir.'/ready-'.$tag);
        measure_wait(static fn()=>is_file($dir.'/go'),$dir);
        if ($role==='mint') {
            measure_wait(static fn()=>is_file($dir.'/load'),$dir);
            for ($i=0; $i<50; $i++) {
                if ($i===25) {
                    touch($dir.'/mid-'.$tag);
                    measure_wait(static fn()=>is_file($dir.'/second-half'),$dir);
                    touch($dir.'/resumed-'.$tag);
                }
                $start=hrtime(true);
                try { mp_job_insert($db,$agent,null,'powershell',$body); $result['minted']++; }
                catch (WestyRecipeNotAllowed) { $result['denied']++; }
                catch (Throwable $e) { $result[measure_error($e)]++; }
                $result['ms'][]=(hrtime(true)-$start)/1e6;
            }
        } elseif ($role==='audit' || $role==='readwrite') {
            do {
                try {
                    if ($role==='readwrite') {
                        $db->beginTransaction();
                        $skip=westy_recipe_allow_skip($db,$agent,$body);
                        // All five readers hold their first locking read together, before any upgrades.
                        if (!is_file($dir.'/read-'.$tag)) {
                            if ($skip!==($phase==='absent')) throw new RuntimeException('Unexpected first reader/writer decision');
                            touch($dir.'/read-'.$tag);
                            measure_wait(static fn()=>is_file($dir.'/load'),$dir);
                        }
                    }
                    $insert->execute([$agent,"measurement $role=$number event=".$result['audit_inserts']]);
                    if ($role==='readwrite') $db->commit();
                    $result['audit_inserts']++;
                } catch (Throwable $e) {
                    if ($db->inTransaction()) $db->rollBack();
                    $result[measure_error($e)]++;
                }
                usleep(50000);
                clearstatcache();
            } while (!is_file($dir.'/finish-writers') && !is_file($dir.'/abort'));
        } else {
            // Start as the minters resume. The other nineteen workers and the audit writers stay active.
            measure_wait(static fn()=>count(glob($dir.'/resumed-mint-*'))>0,$dir);
            $start=hrtime(true);
            try { client_autonomy_recipe_stop($db,1,0,$key,'Midpoint Stop on the lab'); $result['stop_committed']=true; }
            catch (Throwable $e) { $result[measure_error($e)]++; }
            $result['ms'][]=(hrtime(true)-$start)/1e6;
        }
        echo json_encode($result,JSON_THROW_ON_ERROR),"\n";
        touch($dir.'/done-'.$tag);
    } catch (Throwable $error) {
        touch($dir.'/abort');
        throw $error;
    }
}

if (($argv[1] ?? '')==='--worker') {
    if ($argc!==6) exit(2);
    measure_worker($argv[2],$argv[3],$argv[4],(int)$argv[5]);
    exit;
}

if ($argc>2 || ($argc===2 && !in_array($argv[1],['--rows=200000','--rows=500000'],true))) {
    fwrite(STDERR,"Usage: php westy_recipe_allow_lock_measure.php [--rows=200000|--rows=500000]\n"); exit(2);
}
$seedRows=($argv[1] ?? '')==='--rows=200000' ? 200000 : 500000;
define('WESTY_QUEUE_TEST_BOOTSTRAP',true);
define('WESTY_S4_TEST_BOOTSTRAP',true);
require __DIR__.'/repair_execution_mysql_test.php';
require_once $root.'/lib/client_autonomy.php';
$p->exec('ALTER TABLE clients ADD UNIQUE KEY uq_clients_tenant_id(tenant_id,id)');
mp_test_execute_sql_file($p,mp_test_migration('2026-11-19_client_autonomy.sql'));
mp_test_execute_sql_file($p,mp_test_migration('2026-10-02_westy_alert_queue.sql'));
$p->exec('ALTER TABLE jobs ADD script_run_id INT UNSIGNED NULL');
$p->exec("INSERT INTO clients(id,tenant_id) VALUES(22,2)");
$p->exec("INSERT INTO users(id,tenant_id,is_active,role) VALUES(2,2,1,'admin')");
$agent=$p->prepare("INSERT INTO agents(id,tenant_id,client_id,os_name,capabilities_json,agent_version)
    VALUES(?,?,?,'Windows 11','[\"powershell_jobs\"]','1.26.24')");
foreach ([1=>1,2=>22] as $tenant=>$client) {
    for ($n=0;$n<20;$n++) $agent->execute([$tenant*100+$n,$tenant,$client]);
}
measure_actor();
$indexes=$p->query('SHOW INDEX FROM audit_log')->fetchAll(PDO::FETCH_ASSOC);
echo 'Audit indexes ',json_encode(array_values(array_unique(array_column($indexes,'Key_name'))),JSON_THROW_ON_ERROR),"\n";
$actions=['job_result','job_queued','repair_refused','westy_repair','execution_held','unattended_script_queued',
    'agent_seen','device_updated','alert_opened','alert_closed','policy_updated','automation_run','schedule_fired','script_saved',
    'script_approved','script_rejected','queue_started','queue_closed','probe_requested','probe_completed','user_login',
    'user_logout','inventory_updated','patch_scan','patch_install','patch_result','service_checked','device_claimed',
    'client_updated','tool_enabled','queue_approved','terminal_opened','terminal_closed','update_checked','update_applied',
    'notification_sent','customer_consent','owner_updated','hardware_finding','queue_stopped'];
$frequent=['job_result','job_queued','agent_seen','inventory_updated','patch_scan','service_checked','probe_completed'];
$staffActions=array_flip(['policy_updated','script_saved','script_approved','script_rejected','user_login','user_logout',
    'client_updated','tool_enabled','queue_approved','terminal_opened','terminal_closed','customer_consent','owner_updated','queue_stopped']);
$random=new Random\Randomizer(new Random\Engine\Mt19937(20261208));
$batchSize=500;
$insert=$p->prepare('INSERT INTO audit_log(tenant_id,user_id,agent_id,action,detail,actor_type,created_at) VALUES '
    .implode(',',array_fill(0,$batchSize,'(?,?,?,?,?,?,?)')));
$now=time();
for ($baseId=0;$baseId<$seedRows;$baseId+=$batchSize) {
    foreach ([1=>1,2=>22] as $tenant=>$client) {
        $params=[];
        for ($i=$baseId;$i<$baseId+$batchSize;$i++) {
            $id=$tenant*100+$random->getInt(0,19);
            $pool=$random->getInt(1,100)<=75 ? $frequent : $actions;
            $action=$i<count($actions) ? $actions[$i] : $pool[$random->getInt(0,count($pool)-1)];
            $staff=isset($staffActions[$action]);
            array_push($params,$tenant,$staff ? $tenant : null,$id,$action,"client=$client agent=$id event=$i source=$action outcome=recorded",
                $staff ? 'user' : 'system',gmdate('Y-m-d H:i:s',$now-(int)(90*86400*(1-$i/$seedRows))));
        }
        $insert->execute($params);
    }
}
$p->query('ANALYZE TABLE audit_log')->fetchAll();
$lastSeed=(int)$p->query('SELECT MAX(id) FROM audit_log WHERE tenant_id=1')->fetchColumn();
echo "Seeded $seedRows audit events per tenant (2 tenants) across ",count($actions)," actions. Each phase uses 20 x 50 mints, 5 insert writers, 5 locking readers that then insert, and one Stop.\n";

require_once __DIR__.'/recipe_allow_explain_fixture.php';

function measure_read(PDO $reader, PDO $writer, bool $present): array
{
    $reader->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $reader->beginTransaction();
    try {
        $read=recipe_fixture_explain_read($reader,1,'maint_clear_temp');
        printf("Guard read %.3f ms. SQL %s\nParameters %s\nEXPLAIN %s\n",$read['ms'],$read['sql'],
            json_encode($read['params'],JSON_THROW_ON_ERROR),json_encode($read['plan'],JSON_THROW_ON_ERROR));
        $writer->exec('SET SESSION innodb_lock_wait_timeout=2');
        $insert=measure_audit($writer);
        $start=hrtime(true);
        try { $insert->execute([100,'independent insert during locking read']); $result='committed'; }
        catch (Throwable $e) { $result=measure_error($e); }
        $insertMs=(hrtime(true)-$start)/1e6;
        printf("Independent same-tenant insert with reader held: %s, %.3f ms (timeout 2 s)\n",$result,$insertMs);
    } finally { if ($reader->inTransaction()) $reader->rollBack(); }
    $insert->execute([100,'independent insert after read released']);
    echo "Independent insert after reader release: committed\n";
    return ['passed'=>$read['allowed']===$present && $read['indexed'] && $read['ms']<5 && $result==='committed' && $insertMs<2000,
        'lock_wait_timeouts'=>(int)($result==='lock_wait_timeouts'),'deadlocks'=>(int)($result==='deadlocks')];
}

function measure_phase(string $root,string $phase): array
{
    $dir=$root.'/'.$phase;
    if (!mkdir($dir,0700)) throw new RuntimeException('Cannot create measurement phase');
    $children=[];
    try {
        foreach (['audit'=>5,'readwrite'=>5,'stop'=>1,'mint'=>20] as $role=>$count) {
            for ($n=0;$n<$count;$n++) {
                $tag=$role.'-'.$n;
                $process=proc_open([PHP_BINARY,__FILE__,'--worker',$root,$phase,$role,(string)$n],
                    [0=>STDIN,1=>['file',$dir.'/out-'.$tag,'w'],2=>['file',$dir.'/err-'.$tag,'w']],$pipes);
                if (!is_resource($process)) throw new RuntimeException('Could not start '.$tag);
                $children[$tag]=$process;
            }
        }
        $barrier=static function(string $pattern,int $count) use($children,$dir): void {
            measure_wait(static function() use($children,$dir,$pattern,$count): bool {
                foreach ($children as $tag=>$process) {
                    if (!proc_get_status($process)['running'] && !is_file($dir.'/done-'.$tag)) {
                        throw new RuntimeException($tag.' exited early: '.file_get_contents($dir.'/err-'.$tag));
                    }
                }
                return count(glob($dir.'/'.$pattern))===$count;
            },$dir);
        };
        $barrier('ready-*',count($children)); touch($dir.'/go');
        $barrier('read-readwrite-*',5); touch($dir.'/load');
        $barrier('mid-mint-*',20); touch($dir.'/second-half');
        $barrier('done-mint-*',20); $barrier('done-stop-0',1); touch($dir.'/finish-writers');
        $barrier('done-*',count($children));
        $report=[];
        foreach ($children as $tag=>$child) {
            $exit=proc_close($child); unset($children[$tag]);
            $err=file_get_contents($dir.'/err-'.$tag);
            if ($exit!==0 || trim($err)!=='') throw new RuntimeException($tag.' failed: '.$err);
            $report[$tag]=json_decode(file_get_contents($dir.'/out-'.$tag),true,8,JSON_THROW_ON_ERROR);
        }
        return $report;
    } finally {
        // Reap children before the parent fixture's shutdown handler removes this schema and directory.
        touch($dir.'/abort');
        foreach ($children as $tag=>$child) {
            proc_terminate($child); proc_close($child);
            if (is_file($dir.'/err-'.$tag)) fwrite(STDERR,file_get_contents($dir.'/err-'.$tag));
        }
    }
}

function measure_summary(array $rows): array
{
    $all=[]; $first=[]; $second=[]; $counts=[];
    foreach ($rows as $tag=>$row) {
        $role=explode('-',$tag,2)[0];
        foreach (['lock_wait_timeouts','deadlocks','minted','denied','audit_inserts'] as $field) {
            $counts[$role][$field]=($counts[$role][$field] ?? 0)+$row[$field];
        }
        if ($role==='mint') {
            if (count($row['ms'])!==50) throw new RuntimeException('Expected 50 timed attempts per minter');
            array_push($all,...$row['ms']);
            array_push($first,...array_slice($row['ms'],0,25));
            array_push($second,...array_slice($row['ms'],25));
        }
    }
    foreach (['all'=>$all,'first 500'=>$first,'second 500'=>$second] as $label=>$times) {
        sort($times,SORT_NUMERIC);
        $n=count($times);
        printf("Mint attempts (%s, n=%d) p50 %.3f ms, p95 %.3f ms, max %.3f ms\n",
            $label,$n,$times[(int)ceil($n*.50)-1],$times[(int)ceil($n*.95)-1],$times[$n-1]);
    }
    foreach ($counts as $role=>$values) echo $role,' ',json_encode($values,JSON_THROW_ON_ERROR),"\n";
    printf("Stop committed: %s (%.3f ms)\n",$rows['stop-0']['stop_committed']?'yes':'no',$rows['stop-0']['ms'][0]);
    return [$counts,$rows['stop-0']['stop_committed']];
}

$reader=new PDO($dsn.';dbname='.$schema,$config['db']['user'],$config['db']['pass'],
    $options+[PDO::ATTR_STATEMENT_CLASS=>[RecipeAllowReadStatement::class]]);
$key='maint_clear_temp';
$body=array_column(mp_builtin_script_catalog(),'body','key')[$key];
$queuedPinned=$p->prepare("SELECT COUNT(*) FROM jobs j JOIN agents a ON a.id=j.agent_id
    WHERE a.tenant_id=? AND a.client_id=? AND j.status='queued' AND BINARY j.payload=BINARY ?");
$ok=true;
foreach (['absent','present'] as $phase) {
    // Restore the same seed distribution before the second run, including removal of the first Stop.
    $p->prepare('DELETE FROM audit_log WHERE tenant_id=? AND id>?')->execute([1,$lastSeed]);
    $present=$phase==='present';
    if ($present) {
        $revision=(int)(westy_client_policy_row($p,1)['row']['revision'] ?? 0);
        client_autonomy_recipe_allow($p,1,$revision,$key,'Lab phase with current pin allowed');
    }
    echo "\n=== Allow row $phase, REPEATABLE READ, worker lock-wait timeout 5 s ===\n";
    $control=measure_read($reader,$other,$present);
    $workers=measure_phase($root,$phase);
    [$counts,$stopped]=measure_summary($workers);
    $writersOK=true;
    foreach ($workers as $tag=>$row) {
        if ((str_starts_with($tag,'audit-') || str_starts_with($tag,'readwrite-')) && $row['audit_inserts']===0) $writersOK=false;
    }
    $queuedPinned->execute([1,1,$body]);
    $queued=(int)$queuedPinned->fetchColumn();
    $allowed=westy_recipe_allowed($p,1,$key);
    printf("Final allowed: %s, queued pinned jobs: %d\n",$allowed?'yes':'no',$queued);
    $timeouts=$control['lock_wait_timeouts']+array_sum(array_column($workers,'lock_wait_timeouts'));
    $deadlocks=$control['deadlocks']+array_sum(array_column($workers,'deadlocks'));
    $passed=$control['passed'] && $writersOK && $timeouts===0 && $deadlocks===0 && $stopped && !$allowed && $queued===0
        && ($counts['mint']['minted']+$counts['mint']['denied'])===1000
        && ($present ? $counts['mint']['minted']>=500 : $counts['mint']['minted']===0);
    printf("%s phase %s: lock-wait timeouts %d, deadlocks %d. Targets: new index, read <5 ms, independent insert <2 s, all writers committed, Stop committed, zero queued.\n",
        $passed?'PASS':'FAIL',$phase,$timeouts,$deadlocks);
    $ok=$ok && $passed;
}
exit($ok ? 0 : 1);
