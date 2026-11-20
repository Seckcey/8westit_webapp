<?php
/** Real chat switch, human recorder, policy setter and authenticated jobs.php poll in separate InnoDB requests. */
declare(strict_types=1);
require_once __DIR__.'/automation_standing_fixture.php';
require_once __DIR__.'/automation_standing_race_cases.php';
$host = getenv('MILEPOST_TEST_DB_HOST');
$base = (string)getenv('MILEPOST_TEST_DB_NAME');
if (PHP_SAPI !== 'cli' || getenv('CI') !== 'true' || !in_array($host,['localhost','127.0.0.1'],true)
    || !preg_match('/\Amilepost_[a-z0-9_]*test[a-z0-9_]*\z/D',$base) || getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES') exit(2);

if (($argv[1] ?? '') === 'request') {
    [,,$schema,$fixture,$op,$position,$id] = $argv;
    if (!preg_match('/\A'.preg_quote($base,'/').'_repair_[a-f0-9]{6}\z/D',$schema)
        || realpath(dirname($fixture)) !== realpath(sys_get_temp_dir()) || !preg_match('/\Amp-repair-[a-f0-9]{12}\z/D',basename($fixture))) exit(2);
    $id = (int)$id;
    if ($op === 'poll') {
        require_once __DIR__.'/westy_s1_fixture.php';
        require_once "$fixture/lib/bootstrap.php";
        require_once "$fixture/lib/automation_approval.php";
        $p = db();
        $token = trim((string)fgets(STDIN));
    } else {
        $p = new PDO('mysql:host='.$host.';port='.(getenv('MILEPOST_TEST_DB_PORT') ?: 3306).';dbname='.$schema.';charset=utf8mb4',
            getenv('MILEPOST_TEST_DB_USER'),getenv('MILEPOST_TEST_DB_PASS') ?: '',
            [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false]);
        standing_test_application($p);
        $GLOBALS['CONFIG']['automation'] = ['enabled'=>true,'scheduled_enabled'=>true];
    }
    wa_check($p->query('SELECT DATABASE()')->fetchColumn() === $schema, 'participant uses the private fixture');
    $p->exec("SET SESSION time_zone='+00:00'");
    $p->exec('SET SESSION innodb_lock_wait_timeout=12');
    $p->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $firstLock = true;
    $GLOBALS['race_lock_errors'] = 0;
    register_shutdown_function(static function (): void {
        if ($GLOBALS['race_lock_errors']) fwrite(STDERR, "Participant encountered a lock error\n"); // includes recovered retries
    });
    $barrier = static function (string $mark, bool $wait): void {
        fwrite(STDOUT, $mark . "\n"); fflush(STDOUT);
        if ($wait) {
            stream_set_timeout(STDIN,15);
            if (trim((string)fgets(STDIN)) !== 'release') throw new RuntimeException('Missing barrier release');
        }
    };
    $before = static function (string $sql) use (&$firstLock,$position,$p,$barrier): void {
        if ($firstLock && preg_match('/\bFOR (?:UPDATE|SHARE)\b/i',$sql)) {
            if (!preg_match('/SELECT (?:id|status) FROM tenants WHERE id\s*=\s*\? FOR UPDATE/i',$sql)) throw new LogicException('Tenant must lock first');
            $firstLock = false;
            if ($position === 'second') $barrier('WAITING',false);
            if ($position === 'discovery') $barrier('DISCOVERED',true);
        }
        static $paused = false;
        if ($position === 'material' && !$paused && str_contains($sql,'FROM automations t') && str_contains($sql,'FOR UPDATE')) {
            $paused = true;
            $p->query('SELECT COUNT(*) FROM automation_v2_policies')->fetchColumn(); // establish the old MVCC snapshot
            $barrier('BEFORE_TARGET',true);
        }
    };
    $after = static function (string $sql) use ($position,$barrier): void {
        static $held = false;
        if ($position === 'first' && !$held && str_contains($sql,'FROM tenants') && str_contains($sql,'FOR UPDATE')) {
            $held = true;
            $barrier('HELD',true);
        }
    };
    $p->setAttribute(PDO::ATTR_STATEMENT_CLASS,[StandingRaceStatement::class,[$before,$after]]);
    if ($op === 'poll') {
        $_SERVER['REQUEST_METHOD']='GET'; $_SERVER['HTTPS']='on'; $_SERVER['REMOTE_ADDR']='127.0.0.1';
        $_SERVER['HTTP_AUTHORIZATION']='Bearer '.$token;
        require "$fixture/public/api/jobs.php"; // emits only the actual endpoint response after the barrier
    } elseif ($op === 'reject') {
        $fp = automation_approval_current_fingerprint('automation',$id);
        $result = automation_approval_record('automation',$id,'rejected','Synthetic rejection',1,$fp);
    } elseif ($op === 'lower') {
        $result = automation_standing_set_by_admin($p,'low',1);
    } elseif ($op === 'enable') {
        $name = $id === 1 ? 'Synthetic Spooler' : "Chat fix $id";
        $action = ['key'=>'automation_enable','args'=>json_encode(['automation'=>$name],JSON_THROW_ON_ERROR)];
        $result = westy_admin_chat_action($p,current_user(),"Enable $name.",$action,false,
            static fn()=>['ok'=>true,'data'=>['action'=>$action]]);
    } else { throw new LogicException('Unknown test operation'); }
    wa_check(!$firstLock,'participant took the tenant lock');
    echo json_encode($result,JSON_THROW_ON_ERROR), "\n";
    exit;
}

// Stop participants before the fixture's shutdown handler tries to drop their database.
$liveWorkers = [];
register_shutdown_function(static function () use (&$liveWorkers): void {
    foreach ($liveWorkers as $proc) {
        if (proc_get_status($proc)['running']) proc_terminate($proc);
        proc_close($proc);
    }
});

// Use the ordinary repair reservation and device polling fixture. The admin requests use the unmodified
// settings and policy libraries in their own request fixture, pointed at this very same database.
define('WESTY_PRESTATE_TEST_BOOTSTRAP',true);
if (!in_array('--standing',$argv,true)) throw new LogicException('This test needs the medium standing policy');
require __DIR__.'/repair_execution_mysql_test.php';
require_once __DIR__.'/repair_standing_fixture.php';
mp_test_execute_sql($p,"ALTER TABLE clients ADD name VARCHAR(160), ADD UNIQUE KEY fixture_client(tenant_id,id);
    ALTER TABLE agents ADD display_name VARCHAR(160), ADD hostname VARCHAR(160), ADD auth_token_hash CHAR(64);
    ALTER TABLE automation_approval_decisions ADD note VARCHAR(500), ADD decided_by INT UNSIGNED, ADD decided_at DATETIME DEFAULT CURRENT_TIMESTAMP;
    UPDATE tenants SET slug='8west' WHERE id=1;
    UPDATE clients SET name='North' WHERE id=1;
    INSERT INTO clients(id,tenant_id,name) VALUES(2,1,'South');
    UPDATE agents SET display_name='Fixture printer' WHERE id=1;
    DELETE FROM westy_alert_workflows WHERE alert_id=1;
    UPDATE westy_diag_sessions SET status='done',closed_at=UTC_TIMESTAMP() WHERE id=1;");
// Replace only this disposable base fixture's two-column S1 intake stand-in with the real S2 tables.
$p->exec('DROP TABLE westy_automatic_intake');
foreach (['2026-10-04_westy_tenant_policies.sql','2026-11-19_client_autonomy.sql','2026-11-19_westy_admin_actions.sql'] as $migration) {
    mp_test_execute_sql_file($p,mp_test_migration($migration));
}
$token = bin2hex(random_bytes(32));
$p->prepare('UPDATE agents SET auth_token_hash=? WHERE id=1')->execute([hash('sha256',$token)]);
mkdir($root.'/public/api',0700,true);
copy(__DIR__.'/../public/api/jobs.php',$root.'/public/api/jobs.php');
$start = static function (string $op,string $position,int $id) use ($schema,$root,$token,&$liveWorkers): array {
    $proc = proc_open([PHP_BINARY,__FILE__,'request',$schema,$root,$op,$position,(string)$id],
        [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if (!is_resource($proc)) throw new RuntimeException('Could not start participant');
    $liveWorkers[get_resource_id($proc)] = $proc;
    stream_set_timeout($pipes[1],18);
    if ($op === 'poll') { fwrite($pipes[0],$token."\n"); fflush($pipes[0]); }
    return [$proc,$pipes];
};
$release = static function (array $worker): void { fwrite($worker[1][0],"release\n"); fflush($worker[1][0]); };
$expect = static function (array $worker,string $mark): void {
    $line = trim((string)fgets($worker[1][1]));
    if ($line !== $mark) {
        $err = proc_get_status($worker[0])['running'] ? '' : stream_get_contents($worker[1][2]);
        throw new RuntimeException("Expected $mark. Child returned " . $line . ' ' . $err);
    }
};
$finish = static function (array $worker) use (&$liveWorkers): array {
    [$proc,$pipes] = $worker;
    $workerId = get_resource_id($proc);
    fclose($pipes[0]); $json = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $err = stream_get_contents($pipes[2]); fclose($pipes[2]);
    $exitCode = proc_close($proc);
    unset($liveWorkers[$workerId]);
    if ($exitCode !== 0 || $err !== '') throw new RuntimeException('Participant failed: '.$err);
    return json_decode($json,true,16,JSON_THROW_ON_ERROR);
};
$race = static function (string $first,string $second,int $id) use ($p,$schema,$start,$expect,$release,$finish): array {
    $one = $start($first,'first',$id); $expect($one,'HELD');
    $two = $start($second,'second',$id); $expect($two,'WAITING');
    $wait = $p->prepare("SELECT COUNT(*) FROM performance_schema.data_lock_waits w JOIN performance_schema.data_locks l
        ON l.ENGINE_LOCK_ID=w.REQUESTING_ENGINE_LOCK_ID WHERE l.OBJECT_SCHEMA=? AND l.OBJECT_NAME='tenants'");
    $deadline = microtime(true)+6;
    do {
        $wait->execute([$schema]); $waiting = (int)$wait->fetchColumn() > 0;
        if (!$waiting) usleep(10000);
    } while (!$waiting && microtime(true) < $deadline);
    $release($one);
    $out = [$first=>$finish($one),$second=>$finish($two)];
    check($waiting,"InnoDB observed $second waiting for $first on the tenant row");
    return $out;
};
$evidence = static fn(): array => [
    $p->query("SELECT * FROM ai_actions WHERE action='automation_enable' ORDER BY id")->fetchAll(),
    $p->query("SELECT * FROM audit_log WHERE action='automation_toggle' ORDER BY id")->fetchAll(),
    wa_approvals($p),
];
$seed = static function (int $id) use ($p,$profile): void {
    $p->prepare("INSERT INTO automations(id,tenant_id,name,script_id,is_enabled,scope_type,scope_id,match_rule,match_severity,cooldown_min,max_per_day)
        SELECT ?,tenant_id,?,script_id,0,'client',1,match_rule,match_severity,cooldown_min,max_per_day FROM automations WHERE id=1")
        ->execute([$id,"Chat fix $id"]);
    mp_active_tenant_write($p,1,static function (PDO $db) use ($id,$profile): void {
        self_healing_v2_policy_save($db,$id,['automation_id'=>$id]+$profile['policy']);
    });
};
$claimFirst = in_array('--claim-first',$argv,true);
if (!$claimFirst) {
    foreach ([['reject','enable'],['enable','reject']] as $n=>[$first,$second]) {
        $id = $n+2;
        $seed($id); $before = $evidence();
        $r = $race($first,$second,$id);
        $won = $first === 'enable';
        check($r['reject']['ok'] && $r['enable']['reason'] === ($won ? 'saved' : 'approval_blocked'),'rejection commits in either order');
        $after = $evidence();
        check(count($after[0]) === count($before[0])+(int)$won && count($after[1]) === count($before[1])+(int)$won
            && $after[2][0] === $before[2][0]+1 && (int)automation_approval_fetch_subject('automation',$id)['is_enabled'] === (int)$won,
            'only a winning chat writes switch evidence, only the human appends a decision');
        $fp = automation_approval_current_fingerprint('automation',$id);
        $claim = mp_active_tenant_write($p,1,static fn(PDO $db)=>automation_approval_claim_gates_locked($db,$id,$fp));
        check($claim['contract_current'] && !$claim['approval_current'] && automation_approval_state('automation',$id)['state'] === MP_APPROVAL_REJECTED,
            'the next device claim refuses the exact rejected revision even when the switch is on');
    }
    $seed(4);
    foreach ([
        ["UPDATE automations SET name='Moved' WHERE id=4;",'discovery','target_missing'],
        ['UPDATE automations SET scope_id=2 WHERE id=4;','discovery','target_missing'],
        ['UPDATE client_autonomy_policies SET stopped_at=UTC_TIMESTAMP() WHERE client_id=1;','discovery','client_stopped'],
        ['UPDATE automations SET scope_id=2 WHERE id=4; UPDATE client_autonomy_policies SET stopped_at=UTC_TIMESTAMP() WHERE client_id=2;','discovery','client_stopped'],
        ['UPDATE automation_v2_policies SET verification_timeout_min=verification_timeout_min+1 WHERE automation_id=4;','material','malformed'],
        ['UPDATE automations SET is_enabled=1 WHERE id=4;','material','unchanged'],
    ] as [$sql,$position,$reason]) {
        $worker = $start('enable',$position,4);
        $expect($worker,$position === 'material' ? 'BEFORE_TARGET' : 'DISCOVERED');
        $before = $evidence();
        $other->beginTransaction();
        try {
            $other->query('SELECT id FROM automations WHERE id=4 FOR UPDATE')->fetchColumn();
            foreach (mp_test_sql_statements($sql) as $statement) $other->exec($statement);
            $other->commit();
        } finally {
            if ($other->inTransaction()) $other->rollBack();
        }
        $release($worker);
        $reply = $finish($worker);
        check($reply['reason'] === $reason && $evidence() === $before && (int)$p->query('SELECT is_enabled FROM automations WHERE id=4')->fetchColumn() === (int)($reason==='unchanged'),
            "two connections preserve the editor result and all chat evidence on $reason");
        $p->exec("UPDATE automations SET name='Chat fix 4',scope_id=1,is_enabled=0 WHERE id=4");
        $p->exec('UPDATE client_autonomy_policies SET stopped_at=NULL');
        $p->prepare('UPDATE automation_v2_policies SET verification_timeout_min=? WHERE automation_id=4')->execute([$profile['policy']['verification_timeout_min']]);
    }
    $before = $evidence();
    $r = $race('lower','enable',4);
    check($r['lower']['ok'] && $r['enable']['reason'] === 'approval_blocked' && $evidence() === $before
        && (int)$p->query('SELECT is_enabled FROM automations WHERE id=4')->fetchColumn() === 0, 'lower ceiling commits after discovery and refuses at the gate');
    repair_test_set_standing($p,'medium',2,'a1');
}

$dispatch = automation_dispatch_candidate(1,['id'=>1,'agent_id'=>1]);
check(!empty($dispatch['ok']),'real dispatch reserved a queued managed job');
$jobId = (int)$dispatch['job_id'];
check(automation_set_enabled(1,false)['changed'],'fixture switched off after reservation and before competing requests');
$before = $evidence();
$r = $claimFirst ? $race('poll','enable',1) : $race('enable','poll',1);
$after = $evidence();
check($r['enable']['changed'] && $r['poll']['ok'] && count($after[0]) === count($before[0])+1
    && count($after[1]) === count($before[1])+1 && $after[2] === $before[2], 'one enable, one pair of receipts, no new decisions');
$status = $p->prepare('SELECT status FROM jobs WHERE id=?'); $status->execute([$jobId]);
check(($claimFirst ? $r['poll']['job'] === null : (int)$r['poll']['job']['id'] === $jobId)
    && $status->fetchColumn() === ($claimFirst ? 'expired' : 'running'), 'authenticated claim observes exactly the committed switch state');
echo "PASS Westy chat enable MySQL ($pass checks)\n";
