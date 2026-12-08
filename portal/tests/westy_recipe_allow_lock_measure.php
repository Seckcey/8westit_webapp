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
        || !in_array($phase,['absent','present'],true) || !in_array($role,['mint','audit','stop'],true)) {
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
        } elseif ($role==='audit') {
            do {
                try { $insert->execute([$agent,'measurement writer='.$number.' event='.$result['audit_inserts']]); $result['audit_inserts']++; }
                catch (Throwable $e) { $result[measure_error($e)]++; }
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
$seedRows=($argv[1] ?? '')==='--rows=500000' ? 500000 : 200000;
define('WESTY_QUEUE_TEST_BOOTSTRAP',true);
define('WESTY_S4_TEST_BOOTSTRAP',true);
require __DIR__.'/repair_execution_mysql_test.php';
require_once $root.'/lib/client_autonomy.php';
$p->exec('ALTER TABLE clients ADD UNIQUE KEY uq_clients_tenant_id(tenant_id,id)');
mp_test_execute_sql_file($p,mp_test_migration('2026-11-19_client_autonomy.sql'));
mp_test_execute_sql_file($p,mp_test_migration('2026-10-02_westy_alert_queue.sql'));
$p->exec('ALTER TABLE jobs ADD script_run_id INT UNSIGNED NULL');
$agent=$p->prepare("INSERT INTO agents(id,tenant_id,client_id,os_name,capabilities_json,agent_version)
    VALUES(?,1,1,'Windows 11','[\"powershell_jobs\"]','1.26.24')");
for ($i=100;$i<120;$i++) $agent->execute([$i]);
measure_actor();
// The minimal repair fixture has only PRIMARY and the registry migration's ix_audit_actor.
// Reproduce the three other shipped indexes in this generated database before explaining the query.
$p->exec('ALTER TABLE audit_log ADD INDEX idx_audit_created(created_at), ADD INDEX idx_audit_agent_created(agent_id,created_at),
    ADD INDEX idx_audit_tenant_created(tenant_id,created_at)');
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
    .implode(',',array_fill(0,$batchSize,'(1,?,?,?,?,?,?)')));
$now=time();
for ($baseId=0;$baseId<$seedRows;$baseId+=$batchSize) {
    $params=[];
    for ($i=$baseId;$i<$baseId+$batchSize;$i++) {
        $id=$random->getInt(100,119);
        $pool=$random->getInt(1,100)<=75 ? $frequent : $actions;
        $action=$i<count($actions) ? $actions[$i] : $pool[$random->getInt(0,count($pool)-1)];
        $staff=isset($staffActions[$action]);
        array_push($params,$staff ? 1 : null,$id,$action,"client=1 agent=$id event=$i source=$action outcome=recorded",
            $staff ? 'user' : 'system',gmdate('Y-m-d H:i:s',$now-(int)(90*86400*(1-$i/$seedRows))));
    }
    $insert->execute($params);
}
$p->query('ANALYZE TABLE audit_log')->fetchAll();
$lastSeed=(int)$p->query('SELECT MAX(id) FROM audit_log WHERE tenant_id=1')->fetchColumn();
echo "Seeded $seedRows audit events across ",count($actions)," actions. Each phase uses 20 x 50 mints, 5 insert writers and one Stop.\n";

// Capture the actual prepared statement and its parameters from a real transactional decision.
final class MeasureAllowStatement extends PDOStatement {
    public static array $read=[];
    public function execute(?array $params=null): bool {
        if (str_contains($this->queryString,"action='client_recipe_allow'")) self::$read=[$this->queryString,$params];
        return parent::execute($params);
    }
}

function measure_read(PDO $reader, PDO $writer, bool $present): void
{
    $reader->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $reader->beginTransaction();
    try {
        $start=hrtime(true);
        $allowed=westy_recipe_allowed($reader,1,'maint_clear_temp');
        $elapsed=(hrtime(true)-$start)/1e6;
        [$sql,$params]=MeasureAllowStatement::$read;
        if ($allowed!==$present || !str_ends_with($sql,'FOR SHARE')) throw new RuntimeException('Unexpected initial permission or reader');
        printf("Guard read %.3f ms. SQL %s\nParameters %s\n",$elapsed,$sql,json_encode($params,JSON_THROW_ON_ERROR));
        foreach (['actual'=>$sql,'index proposal only'=>str_replace('FROM audit_log','FROM audit_log FORCE INDEX (idx_audit_tenant_created)',$sql)] as $label=>$variant) {
            $plan=$reader->prepare('EXPLAIN '.$variant); $plan->execute($params);
            echo 'EXPLAIN (',$label,') ',json_encode($plan->fetchAll(PDO::FETCH_ASSOC),JSON_THROW_ON_ERROR),"\n";
        }
        $writer->exec('SET SESSION innodb_lock_wait_timeout=2');
        $insert=measure_audit($writer);
        $start=hrtime(true);
        try { $insert->execute([100,'independent insert during locking read']); $result='committed'; }
        catch (Throwable $e) { $result=measure_error($e); }
        printf("Independent same-tenant insert with reader held: %s, %.3f ms (timeout 2 s)\n",$result,(hrtime(true)-$start)/1e6);
    } finally { if ($reader->inTransaction()) $reader->rollBack(); }
    $insert->execute([100,'independent insert after read released']);
    echo "Independent insert after reader release: committed\n";
}

function measure_phase(string $root,string $phase): array
{
    $dir=$root.'/'.$phase;
    if (!mkdir($dir,0700)) throw new RuntimeException('Cannot create measurement phase');
    $children=[];
    try {
        foreach (['audit'=>5,'stop'=>1,'mint'=>20] as $role=>$count) {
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
        $barrier('ready-*',26); touch($dir.'/go');
        $barrier('mid-mint-*',20); touch($dir.'/second-half');
        $barrier('done-mint-*',20); $barrier('done-stop-0',1); touch($dir.'/finish-writers');
        $barrier('done-*',26);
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
    $options+[PDO::ATTR_STATEMENT_CLASS=>[MeasureAllowStatement::class]]);
$key='maint_clear_temp';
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
    measure_read($reader,$other,$present);
    [$counts,$stopped]=measure_summary(measure_phase($root,$phase));
    $queued=(int)$p->query("SELECT COUNT(*) FROM jobs j JOIN agents a ON a.id=j.agent_id
        WHERE a.tenant_id=1 AND a.client_id=1 AND a.id BETWEEN 100 AND 119 AND j.status='queued'")->fetchColumn();
    $allowed=westy_recipe_allowed($p,1,$key);
    printf("Final allowed: %s, queued pinned jobs: %d\n",$allowed?'yes':'no',$queued);
    $ok=$ok && $stopped && !$allowed && $queued===0 && $counts['audit']['audit_inserts']>0
        && ($present ? $counts['mint']['minted']>0 : $counts['mint']['minted']===0);
}
echo "Index proposal (EXPLAIN only): force idx_audit_tenant_created on the same predicate. Expect a tenant-prefix ref/range read, residual action/detail filtering and a filesort on id DESC. This can avoid scanning other tenants, but a missing match still requires the full tenant range. A timestamp cutoff or a fixed id window could miss the newest decision. Compare the printed plans and waits before choosing a change.\n";
exit($ok ? 0 : 1);
