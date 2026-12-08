<?php
/** Real allow/Stop transactions and delivery decisions in the disposable two-tenant repair fixture. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
define('WESTY_QUEUE_TEST_BOOTSTRAP', true);
define('WESTY_S4_TEST_BOOTSTRAP', true);
$repairFixtureTenantSlug='8west';
require __DIR__.'/repair_execution_mysql_test.php';
require_once $root.'/lib/client_autonomy.php';
require_once $root.'/lib/westy_recipe_allow.php';

$p->exec('ALTER TABLE clients ADD UNIQUE KEY uq_clients_tenant_id(tenant_id,id)');
mp_test_execute_sql_file($p, mp_test_migration('2026-11-19_client_autonomy.sql'));
$p->exec('ALTER TABLE jobs ADD script_run_id INT UNSIGNED NULL');
$p->exec("INSERT INTO users(id,tenant_id,is_active,role) VALUES(71,1,1,'tech')");
$p->exec("INSERT INTO clients(id,tenant_id) VALUES(12,1),(22,2)");
$p->exec("UPDATE agents SET client_id=22 WHERE tenant_id=2 AND id=2");
$p->exec("INSERT INTO agents(id,tenant_id,client_id,os_name,capabilities_json,agent_version) VALUES
    (3,1,12,'Windows 11','[]','1.26.24'),(4,1,1,'Windows 11','[\"powershell_jobs\"]','1.26.24')");
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['csrf'=>'synthetic-s1-csrf'];
$failures = 0;
$expect = static function (bool $ok, string $label) use (&$failures): void {
    echo ($ok ? 'PASS ' : 'FAIL ').$label."\n";
    if (!$ok) $failures++;
};
$expect(tenant_mode($p)==='pool','runtime accepts the recipe fixture registry in pool mode');
/** Observe the competing connection waiting on a row held by the real Stop transaction. */
function recipe_waits_on(PDO $observer,int $waiter,int $owner,string $schema,string $table): bool
{
    $q=$observer->prepare('SELECT 1 FROM performance_schema.data_lock_waits w
        JOIN performance_schema.threads waiter ON waiter.THREAD_ID=w.REQUESTING_THREAD_ID
        JOIN performance_schema.threads owner ON owner.THREAD_ID=w.BLOCKING_THREAD_ID
        JOIN performance_schema.data_locks l ON l.ENGINE_LOCK_ID=w.REQUESTING_ENGINE_LOCK_ID AND l.ENGINE=w.ENGINE
        WHERE waiter.PROCESSLIST_ID=? AND owner.PROCESSLIST_ID=? AND l.OBJECT_SCHEMA=? AND l.OBJECT_NAME=?');
    $until=microtime(true)+5;
    do {
        $q->execute([$waiter,$owner,$schema,$table]);
        if ($q->fetchColumn()) return true;
        usleep(20000);
    } while (microtime(true)<$until);
    return false;
}

$modes = ['sessionless','mixed','lone','copies','session','card','probes','legacy-probes','manual','operator','page'];
if (!in_array($argv[1] ?? '', ['page','session','card'], true)) {
    mp_test_execute_sql_file($p,mp_test_migration('2026-10-02_westy_alert_queue.sql'));
}
if (isset($argv[1])) {
    if (count($argv) !== 2 || !in_array($argv[1], $modes, true)) exit(2);
    $mode = $argv[1];
    require __DIR__.'/westy_recipe_allow_path_cases.php';
    exit($failures ? 1 : 0);
}
// Give the optimizer representative selectivity, with ordinary audit rows in both tenant ranges.
require_once __DIR__.'/recipe_allow_explain_fixture.php';
$p->beginTransaction();
try {
    $event=$p->prepare('INSERT INTO audit_log(tenant_id,action,detail) VALUES(?,?,?)');
    for ($i=0;$i<2048;$i++) $event->execute([1+$i%2,'ordinary_'.intdiv($i%80,2),'Synthetic audit history']);
    $p->commit();
} finally { if ($p->inTransaction()) $p->rollBack(); }
$p->query('ANALYZE TABLE audit_log')->fetchAll();
$planReader=new PDO($dsn.';dbname='.$schema,$config['db']['user'],$config['db']['pass'],
    $options+[PDO::ATTR_STATEMENT_CLASS=>[RecipeAllowReadStatement::class]]);
$checkPlan=static function(bool $present, string $key='maint_clear_temp') use($planReader,$expect): void {
    $planReader->beginTransaction();
    try {
        $read=recipe_fixture_explain_read($planReader,1,$key);
        $expect($read['allowed']===$present && $read['indexed'],
            'exact FOR SHARE reader uses idx_audit_tenant_action_id '.($present?'with':'without').' an allow: '.json_encode($read['plan']));
    } finally { $planReader->rollBack(); }
};
$checkPlan(false);
// Only the expected form refusal counts. Storage and runtime errors fail the suite.
$succeeds = static function (callable $write): bool {
    try { $write(); return true; } catch (DomainException) { return false; }
};
$catalog = array_column(mp_builtin_script_catalog(), 'body', 'key');
$record = $p->prepare("INSERT INTO audit_log(tenant_id,user_id,action,detail,actor_type,ai_staff_id,created_at)
    VALUES(?,?,'client_recipe_allow',?,?,?,?)");
foreach (WESTY_ALLOW_RECIPES as $key) {
    $body = $catalog[$key] ?? null;
    $expect(is_string($body) && isset(MP_SCRIPT_CATALOG_PINS[$key]), "$key is available for the two-tenant cases");
    if (!is_string($body) || !isset(MP_SCRIPT_CATALOG_PINS[$key])) continue;
    $compact = $key === 'fix_compact_os';
    $pin = MP_SCRIPT_CATALOG_PINS[$key];
    $detail = static fn(int $client, string $state): string => "client=$client recipe=$key pin=$pin state=$state";
    $allowed = static fn(): bool => westy_recipe_allowed($p, 1, $key);
    $job = ['payload'=>$body];
    $agent = ['id'=>1, 'client_id'=>1, 'tenant_id'=>1];
    $delivery = static fn(string $owner, ?int $session=null): bool =>
        westy_recipe_allow_delivery_ok($p, ['owner_kind'=>$owner, 'session_id'=>$session], $job, $agent);
    $expect(!$allowed(), "$key starts without an allow");
    $expect($delivery('operator') === !$compact, "$key operator delivery follows the one-card rule for CompactOS");
    foreach (['automation', 'schedule', 'westy', 'rollback', 'unrecognised'] as $owner) {
        $expect(!$delivery($owner), "$key refuses an unallowed $owner receipt");
    }
    $expect(!$delivery('automation', 1), "$key session receipt without an approved card refuses");
    // Call the actual mint directly, bypassing the friendly tick skip. A general queue or
    // provenance error is not evidence of a recipe refusal. Every trial rolls back its writes.
    foreach (['unmarked'=>[], 'auto probe'=>['execution'=>['kind'=>'westy','session_id'=>1,'probe_id'=>1]],
        'sessionless'=>['execution'=>['kind'=>'automation','subject_id'=>1]],
        'session'=>['execution'=>['kind'=>'automation','subject_id'=>1,'session_id'=>1]],
        'schedule'=>['execution'=>['kind'=>'schedule','subject_id'=>1]]] as $entry=>$mintOptions) {
        $p->beginTransaction();
        try {
            $before = (int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn();
            $typed = false;
            try { mp_job_insert($p, 1, null, 'powershell', $body, $mintOptions); }
            catch (WestyRecipeNotAllowed) { $typed = true; }
            catch (RuntimeException|LogicException) { /* A different refusal fails the assertion. */ }
            $expect($typed && (int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn() === $before,
                "$key $entry cannot mint through the guard without an allow");
        } finally { $p->rollBack(); }
    }
    $p->beginTransaction();
    try {
        $record->execute([2, 1, $detail(1, 'allowed'), 'user', null, '2020-01-03']);
        $record->execute([1, 1, $detail(12, 'allowed'), 'user', null, '2020-01-03']);
        $expect(!$allowed(), "$key another tenant and client 12 cannot allow client 1");
        $record->execute([1, 1, $detail(12, 'stopped'), 'user', null, '2020-01-03']);
        $record->execute([1, 1, $detail(1, 'allowed'), 'user', null, '2020-01-03']);
        $expect($allowed() && !westy_recipe_allowed($p, 12, $key), "$key human allow is client-specific");
        $expect($delivery('schedule') === !$compact && westy_recipe_allow_skip($p, 1, $body) === $compact, "$key saved client allow respects card-only status");
        $expect(!$delivery('rollback') && !$delivery('unrecognised'), "$key an allow cannot authorize a rollback or unknown owner");
        foreach ([
            ['ai_staff', 1, 9, $detail(1, 'allowed')], ['system', null, null, $detail(1, 'stopped')],
            ['user', 1, null, $detail(1, 'allowed').' extra'],
            ['user', 1, null, str_replace($pin, str_repeat('0', 64), $detail(1, 'allowed'))],
            ['ai_staff', 1, 9, $detail(1, 'stopped')],
        ] as [$actor, $user, $staff, $text]) {
            $record->execute([1, 1, $detail(1, 'allowed'), 'user', null, '2020-01-04']);
            $record->execute([1, $user, $text, $actor, $staff, '2020-01-01']);
            $expect(!$allowed(), "$key newest ID wins even with earlier timestamp, $actor: $text");
        }
    } finally { $p->rollBack(); }
    $expect(!$allowed(), "$key removing the allow leaves no permission");

    $record->execute([1,1,$detail(1,'allowed'),'user',null,'2020-01-03']);
    $rowId=(int)$p->lastInsertId();
    $expect($allowed(), 'explicit human decision exists before deletion');
    $p->prepare('DELETE FROM audit_log WHERE tenant_id=? AND id=?')->execute([1,$rowId]);
    $expect(!$allowed(),'deleting the only allowed row removes permission');

    // A plain read pins the reader's repeatable-read snapshot. A locking read must see a later Stop.
    $record->execute([1, 1, $detail(1, 'allowed'), 'user', null, '2020-01-03']);
    $other->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $other->beginTransaction();
    try {
        $snapshot = $other->prepare("SELECT detail FROM audit_log WHERE tenant_id=? AND action=? ORDER BY id DESC LIMIT 1");
        $snapshot->execute([1,'client_recipe_allow']);
        $sawAllow = $snapshot->fetchColumn() === $detail(1,'allowed');
        $record->execute([1, 1, $detail(1, 'stopped'), 'user', null, '2020-01-04']);
        $snapshot->execute([1,'client_recipe_allow']);
        $expect($sawAllow && $snapshot->fetchColumn() === $detail(1,'allowed')
            && !westy_recipe_allowed($other, 1, $key), "$key an older transaction sees the committed Stop");
    } finally { $other->rollBack(); }
    $GLOBALS['s1_fixture_user'] = ['id'=>71, 'role'=>'tech', 'tenant_id'=>1];
    $revision = (int)(westy_client_policy_row($p, 1)['row']['revision'] ?? 0);
    $expect(!$succeeds(fn()=>client_autonomy_recipe_allow($p, 1, $revision, $key, 'Test request')), "$key technician cannot allow");
    $GLOBALS['s1_fixture_user'] = ['id'=>1, 'role'=>'admin', 'tenant_id'=>1];
    $expect(!$succeeds(fn()=>client_autonomy_recipe_allow($p, 1, $revision, 'other', 'Test request')), 'unknown recipe refuses');
    if ($compact) {
        $audit=$p->prepare("SELECT COUNT(*) FROM audit_log WHERE tenant_id=? AND action='client_recipe_allow'");
        $audit->execute([1]);
        $before=(int)$audit->fetchColumn();
        $refused=false;
        try { client_autonomy_recipe_allow($p,1,$revision,$key,'Administrator request'); }
        catch (DomainException $e) { $refused=$e->getMessage()==='A technician approves each CompactOS run.'; }
        $audit->execute([1]);
        $expect($refused && !$allowed() && (int)$audit->fetchColumn()===$before,'CompactOS Allow refuses without writing a decision');
        // Model a decision saved before D2. It cannot authorize a new job.
        $record->execute([1,1,$detail(1,'allowed'),'user',null,'2020-01-04']);
        $checkPlan(true,$key);
        foreach ([[],['execution'=>['kind'=>'schedule','subject_id'=>1]],['execution'=>['kind'=>'automation','subject_id'=>1]],
            ['execution'=>['kind'=>'automation','subject_id'=>1,'session_id'=>1]]] as $mintOptions) {
            $refused=false;
            try { mp_job_insert($p,4,null,'powershell',$body,$mintOptions); } catch (WestyRecipeNotAllowed) { $refused=true; }
            $expect($refused,'a saved CompactOS allow cannot mint without this run\'s exact card, including off the fence');
        }
        client_autonomy_recipe_stop($p,1,0,$key,'Stop card-only CompactOS');
        $expect(!$allowed(),'a client can withdraw the saved CompactOS decision');
        continue;
    }
    $expect($succeeds(fn()=>client_autonomy_recipe_allow($p, 1, $revision, $key, 'Reviewed test fix')) && $allowed(),
        "$key administrator allows and the committed audit decision reads true");
    $checkPlan(true,$key);
    $baseId = 210;
    foreach (['unmarked','manual without receipt','operator receipt','saved run','picked','unrelated'] as $offset=>$kind) {
        $id = $baseId + $offset;
        repair_test_seed_unknown_job($p, $id, 1, $kind === 'unrelated' ? 'Write-Output 1' : $body, 120,
            $kind === 'manual without receipt' || $kind === 'operator receipt' ? 1 : null);
        $p->prepare("UPDATE jobs SET status=?,picked_at=?,finished_at=NULL,script_run_id=? WHERE id=? AND agent_id=?")
            ->execute([$kind === 'picked' ? 'running' : 'queued', $kind === 'picked' ? gmdate('Y-m-d H:i:s') : null,
                $kind === 'saved run' ? 17 : null, $id, 1]);
        if ($kind === 'operator receipt') {
            $p->prepare("INSERT INTO repair_executions(tenant_id,agent_id,client_id,customer_id,job_id,owner_token,owner_kind,script_sha256,expires_at)
                VALUES(1,1,1,?,?,?,'operator',?,UTC_TIMESTAMP()+INTERVAL 1 HOUR)")
                ->execute([$customer, $id, hash('sha256', "operator $id"), hash('sha256', $body)]);
        }
    }
    foreach ([2=>230,3=>231] as $otherAgent=>$id) {
        repair_test_seed_unknown_job($p, $id, $otherAgent, $body);
        $p->prepare("UPDATE jobs SET status='queued',picked_at=NULL,finished_at=NULL WHERE id=?")->execute([$id]);
    }
    $GLOBALS['CONFIG']['repair_execution']['scope']='internal_pilot';
    $expect(!repair_execution_required($p,4), 'unfenced mint control');
    $minted=mp_job_insert($p,4,null,'powershell',$body);
    $GLOBALS['s1_fixture_user'] = ['id'=>71, 'role'=>'tech', 'tenant_id'=>1];
    $other->beginTransaction();
    try {
        $other->query('SELECT id FROM agents WHERE tenant_id=1 AND id=4 FOR SHARE')->fetchColumn();
        $other->query('SELECT id FROM agents WHERE tenant_id=1 AND id=3 FOR UPDATE')->fetchColumn();
        $other->query('SELECT id FROM agents WHERE tenant_id=2 AND id=2 FOR UPDATE')->fetchColumn();
        $p->exec('SET SESSION innodb_lock_wait_timeout=2');
        $expect($succeeds(fn()=>client_autonomy_recipe_stop($p, 1, 0, $key, 'Stop test fix')) && !$allowed(),
            "$key technician can stop with a stale revision while another reader holds a shared lock on the matching agent");
    } finally { $other->rollBack(); }
    $jobs = $p->prepare('SELECT status,output FROM jobs WHERE agent_id=? AND id BETWEEN ? AND ? ORDER BY id');
    $jobs->execute([1,$baseId,$baseId+5]);
    $rows = $jobs->fetchAll(PDO::FETCH_ASSOC);
    $expect(array_column($rows,'status') === ['expired','expired','queued','queued','running','queued']
        && $rows[0]['output'] === 'Stopped by staff before delivery.' && $rows[1]['output'] === $rows[0]['output'],
        "$key Stop cancels unpicked matches, preserves positive operator and saved-run proof, picked jobs and unrelated work");
    $expect($p->query('SELECT status FROM jobs WHERE id IN (230,231) ORDER BY id')->fetchAll(PDO::FETCH_COLUMN) === ['queued','queued'],
        'Stop leaves matching unpicked jobs of tenant 2 and client 12 queued');
    $status=$p->prepare('SELECT status FROM jobs WHERE id=? AND agent_id=4');
    $status->execute([$minted]);
    $expect($status->fetchColumn()==='expired', 'a real unfenced mint committed before Stop is cancelled');
    $expect(!$delivery('automation') && !$delivery('schedule'), 'fenced unattended receipts cannot deliver after Stop');
    $GLOBALS['s1_fixture_user']=['id'=>1,'role'=>'admin','tenant_id'=>1];
    $revision=(int)westy_client_policy_row($p,1)['row']['revision'];
    client_autonomy_recipe_allow($p,1,$revision,$key,'Set up a stale mint snapshot');
    // The child holds a repeatable-read snapshot. Release it only after the real Stop owns the tenant row.
    $worker=$root.'/recipe-mint-wait.php';
    file_put_contents($worker, "<?php\nrequire_once ".var_export(__DIR__.'/westy_s1_fixture.php',true).";\n".<<<'PHP'
require __DIR__.'/lib/westy_diag_driver.php';
tenant_bind(1); $db=db();
$db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ'); $db->beginTransaction();
$row=$db->query("SELECT detail FROM audit_log WHERE tenant_id=1 AND action='client_recipe_allow' ORDER BY id DESC LIMIT 1")->fetchColumn();
echo json_encode([(int)$db->query('SELECT CONNECTION_ID()')->fetchColumn(),$row]),"\n"; fflush(STDOUT);
if (trim((string)fgets(STDIN))!=='mint') exit(2);
try { mp_job_insert($db,4,null,'powershell',array_column(mp_builtin_script_catalog(),'body','key')['maint_clear_temp']); echo 'minted'; }
catch (WestyRecipeNotAllowed) { echo 'refused'; }
finally { if ($db->inTransaction()) $db->rollBack(); }
PHP);
    $child=proc_open([PHP_BINARY,$worker],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if (!is_resource($child)) throw new RuntimeException('Could not start the competing mint');
    try {
        [$connection,$prior]=json_decode((string)fgets($pipes[1]),true,8,JSON_THROW_ON_ERROR);
        $expect($prior===$detail(1,'allowed'),'mint snapshot predates the real Stop');
        $stopDb=new class($dsn.';dbname='.$schema,$config['db']['user'],$config['db']['pass'],$options) extends PDO {
            public Closure $afterTenantLock;
            public function prepare(string $query,array $options=[]): PDOStatement|false {
                if (isset($this->afterTenantLock) && str_contains($query,'SELECT id,role FROM users')) {
                    $hook=$this->afterTenantLock; unset($this->afterTenantLock); $hook();
                }
                return parent::prepare($query,$options);
            }
        };
        $stopConnection=(int)$stopDb->query('SELECT CONNECTION_ID()')->fetchColumn();
        $stopDb->afterTenantLock=static function() use($p,$pipes,$connection,$stopConnection,$schema,$expect): void {
            fwrite($pipes[0],"mint\n"); fflush($pipes[0]);
            $expect(recipe_waits_on($p,$connection,$stopConnection,$schema,'tenants'),'mint actually waits on the tenant row held by Stop');
        };
        client_autonomy_recipe_stop($stopDb,1,0,$key,'Stop during a concurrent mint');
    } finally { fclose($pipes[0]); }
    $answer=stream_get_contents($pipes[1]);fclose($pipes[1]);$error=stream_get_contents($pipes[2]);fclose($pipes[2]);
    $expect(proc_close($child)===0 && $answer==='refused' && $error==='','blocked real mint reads committed Stop after acquiring the tenant lock');
    $actor=ai_staff_member($p,'l1_tech');
    $revision=(int)westy_client_policy_row($p,1)['row']['revision'];
    $expect(!ai_staff_scope($p,$actor,fn()=>$succeeds(fn()=>client_autonomy_recipe_allow($p,1,$revision,$key,'AI scope'))),
        'AI scope cannot grant a client allow');
    client_autonomy_recipe_allow($p,1,$revision,$key,'Administrator decision');
    ai_staff_scope($p,$actor,fn()=>client_autonomy_recipe_stop($p,1,0,$key,'Stop in AI scope'));
    $refused=false;
    try { mp_job_insert($p,4,null,'powershell',$body); } catch (WestyRecipeNotAllowed) { $refused=true; }
    $expect(!$allowed() && $refused,'human allow then AI-stamped Stop refuses the next unattended mint');

}
// Each path starts with its own disposable database, including queues, cooldowns and schema caches.
foreach ($modes as $mode) {
    $child=proc_open([PHP_BINARY,__FILE__,$mode],[STDIN,STDOUT,STDERR],$pipes);
    $expect(is_resource($child) && proc_close($child)===0, "real $mode path");
}
exit($failures ? 1 : 0);
