<?php
/** Exercise the two switch transactions and the read-only summary on the two-tenant repair fixture. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
define('WESTY_QUEUE_TEST_BOOTSTRAP', true);
define('WESTY_S4_TEST_BOOTSTRAP', true);
require __DIR__.'/repair_execution_mysql_test.php';
require_once __DIR__.'/repair_policy_queue_fixture.php';
require_once $root.'/lib/client_autonomy.php';

$p->exec('ALTER TABLE clients ADD UNIQUE KEY uq_clients_tenant_id(tenant_id,id)');
mp_test_execute_sql_file($p, mp_test_migration('2026-11-19_client_autonomy.sql'));
repair_test_queue_policy($p, $customer);
$p->exec('ALTER TABLE jobs ADD script_run_id INT UNSIGNED NULL');
$p->exec("INSERT INTO users(id,tenant_id,is_active,role) VALUES(71,1,1,'tech')");
$p->exec('INSERT INTO clients(id,tenant_id) VALUES(12,1),(22,2)');
$p->exec('UPDATE agents SET client_id=22 WHERE id=2');
$p->exec('INSERT INTO agents(id,tenant_id,client_id,is_archived) VALUES(3,1,12,0),(4,1,1,1)');
$signedAdmin = ['id'=>1, 'role'=>'admin', 'tenant_id'=>1];
$signedTech = ['id'=>71, 'role'=>'tech', 'tenant_id'=>1];
$GLOBALS['s1_fixture_user'] = $signedAdmin;
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = ['csrf'=>'synthetic-s1-csrf'];
$pins = array_intersect_key(MP_SCRIPT_CATALOG_PINS, array_flip(WESTY_ALLOW_RECIPES));
check($pins !== [], 'the fixture exercises at least one current reviewed pin');
$policy = static fn() => westy_client_policy_row($p, 1)['row'];
$recipeAudit = static fn() => $p->query("SELECT detail FROM audit_log WHERE tenant_id=1 AND action='client_recipe_allow' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
$switchAudit = static fn() => $p->query("SELECT user_id,detail FROM audit_log WHERE tenant_id=1 AND action='client_westy_switch' ORDER BY id")->fetchAll();
$raises = static fn() => $p->query("SELECT action_class,phase,actor_user_id,client_policy_rev,detail FROM ai_actions
    WHERE tenant_id=1 AND client_id=1 AND action='autonomy_raised' ORDER BY id")->fetchAll();
$summary = static fn() => client_autonomy_westy_summary($p, 1, $policy());

// 1 and 2. Every refusal leaves the stopped policy, both audit ledgers and all recipe decisions intact.
check($policy() === null && $summary()['state'] === 'custom' && $policy() === null, 'viewing a new client uses the defaults without materializing a row');
$initial = ['C0'=>'off','C1'=>'auto_notify','C2-updates'=>'off','C2'=>'propose','C3'=>'off','C4'=>'propose'];
client_autonomy_save_levels($p, 1, 0, $initial, 'Fixture starting levels');
$stopped = client_autonomy_stop($p, 1);
$revision = (int)$stopped['revision'];
$turnOn = static fn() => client_autonomy_westy_on($p, 1, $revision);
$snapshot = static fn() => [
    $p->query('SELECT * FROM client_autonomy_policies ORDER BY tenant_id,client_id')->fetchAll(),
    $p->query('SELECT * FROM audit_log ORDER BY id')->fetchAll(),
    $p->query('SELECT * FROM ai_actions ORDER BY id')->fetchAll(),
];
$refused = static function (callable $operation, string $message, int $code=0) use ($snapshot): void {
    $before = $snapshot();
    try { $operation(); }
    catch (DomainException|RuntimeException $error) {
        check($error->getCode() === $code && stripos($error->getMessage(), $message) !== false, 'specific refusal for '.$message);
        check($snapshot() === $before, 'no policy, revision, recipe or ledger change after '.$message);
        return;
    }
    throw new RuntimeException('Expected refusal for '.$message);
};
$GLOBALS['CONFIG']['automation']['enabled'] = false;
$refused($turnOn, 'master switch');
$GLOBALS['CONFIG']['automation']['enabled'] = true;
s1_fixture_sponsor($p, 1, false);
$refused($turnOn, 'An active sponsor must accept responsibility');
s1_fixture_sponsor($p);
$GLOBALS['s1_fixture_user'] = $signedTech;
$refused($turnOn, 'Only a current MSP administrator');
$GLOBALS['s1_fixture_user'] = $signedAdmin;
$refused(fn() => ai_staff_scope($p, ai_staff_member($p,'l1_tech'), $turnOn), 'signed-in administrator');
$refused(fn() => client_autonomy_westy_on($p, 1, $revision-1), 'Reload before saving');
$refused(fn() => client_autonomy_westy_on($p, 22, 0), 'Client unavailable', 404);
$_SERVER['REQUEST_METHOD'] = 'GET';
$refused($turnOn, 'signed-in form');
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = [];
$refused($turnOn, 'Invalid CSRF token');
$refused(fn() => client_autonomy_westy_off($p, 1), 'Invalid CSRF token');
$_POST = ['csrf'=>'synthetic-s1-csrf'];

$before = $policy();
$on = $turnOn();
check($on === $policy() && (int)$on['revision'] === $revision+1 && $on['reason'] === 'Turned on with the Westy switch', 'On stores its note and bumps the revision once');
foreach (westy_autonomy_columns() as $class=>$column) {
    check($on[$column] === (in_array($class, ['C0','C1','C2'], true) ? 'auto' : $initial[$class]), 'On sets the intended level for '.$class);
}
check($on['stopped_at'] === null && $on['stopped_by'] === null, 'On clears the existing client Stop');
$allowedDetails = [];
foreach ($pins as $key=>$pin) {
    $allowedDetails[] = westy_recipe_allow_detail(1, $key, $pin, 'allowed');
    check(westy_recipe_allowed($p, 1, $key), 'On gives the real allow reader the current pin for '.$key);
}
$actual = $recipeAudit();
sort($actual); sort($allowedDetails);
check($actual === $allowedDetails, 'one canonical audit decision per pinned fix');
$audit = $switchAudit();
check(count($audit) === 1 && (int)$audit[0]['user_id'] === 1, 'one administrator switch audit row');
$detail = json_decode($audit[0]['detail'], true, 16, JSON_THROW_ON_ERROR);
check($detail['client_id'] === 1 && $detail['state'] === 'on' && (int)$detail['old']['revision'] === $revision
    && (int)$detail['new']['revision'] === $revision+1 && $detail['old']['stopped_at'] === $before['stopped_at']
    && array_key_exists('stopped_at', $detail['new']) && $detail['new']['stopped_at'] === null, 'the stored On audit contains readable before and after values');
foreach (westy_autonomy_columns() as $column) {
    check($detail['old'][$column] === $before[$column] && $detail['new'][$column] === $on[$column], 'On audit preserves the before and after '.$column);
}
$ledger = $raises();
check(array_column($ledger, 'action_class') === ['C0','C1','C2'], 'only actual raises enter the AI ledger');
foreach ($ledger as $entry) {
    $class = $entry['action_class'];
    $change = json_decode($entry['detail'], true, 8, JSON_THROW_ON_ERROR);
    check($entry['phase'] === 'recorded' && (int)$entry['actor_user_id'] === 1 && (int)$entry['client_policy_rev'] === $revision+1
        && $change['class'] === $class && $change['old'] === $initial[$class] && $change['new'] === 'auto', 'ledger attributes the '.$class.' raise');
}

// 3. Existing grants and higher-risk levels survive another explicit On.
$p->exec("UPDATE client_autonomy_policies SET level_c3='auto',level_c4='auto' WHERE tenant_id=1 AND client_id=1");
$on = client_autonomy_westy_on($p, 1, (int)$on['revision']);
check($on['level_c3'] === 'auto' && $on['level_c4'] === 'auto' && $on['level_c2_updates'] === 'off', 'On never lowers C3/C4 or raises updates');
check(count($recipeAudit()) === count($pins) && $raises() === $ledger, 'current pins and unchanged levels have no duplicate grant or raise');

// 5. State is saved intent. Sponsor, MSP and server holds explain why that intent is not in force.
check($summary()['state'] === 'on' && $summary()['held'] === null, 'all pins and saved On levels, no hold');
s1_fixture_sponsor($p, 1, false);
check($summary()['state'] === 'on' && str_contains((string)$summary()['held'], 'No active sponsor'), 'the sponsor hold keeps the saved On state');
s1_fixture_sponsor($p);
$msPolicy = westy_policy_read($p);
$caps = $msPolicy['capabilities'];
foreach (['automatic_diagnostics','alert_automation'] as $capability) {
    $caps[$capability] = false;
    $msPolicy = westy_policy_save($p, 1, $msPolicy['revision'], $caps);
    check($summary()['state'] === 'on' && str_contains((string)$summary()['held'], 'MSP setting is off'), 'the MSP hold on '.$capability.' is explained');
    if ($capability === 'alert_automation') {
        $code = <<<'PHP'
            require $argv[1].'/lib/tenancy.php';
            require $argv[1].'/lib/automation.php';
            require $argv[1].'/lib/client_autonomy.php';
            tenant_bind(1);
            $pdo = db();
            $row = westy_client_policy_row($pdo, 1)['row'];
            $effective = array_fill_keys(['C0','C1','C2'], ['level'=>'auto','limits'=>[]]);
            if (function_exists('westy_policy_allows')) throw new LogicException('The fixture already loaded the capability policy');
            $summary = client_autonomy_westy_summary($pdo, 1, $row, effective: $effective);
            echo json_encode([$summary['state'], $summary['held']], JSON_THROW_ON_ERROR);
            PHP;
        $child = proc_open([PHP_BINARY, '-r', $code, $root], [1=>['pipe','w'], 2=>STDERR], $pipes);
        if (!is_resource($child)) throw new RuntimeException('Could not start the summary check');
        $result = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        check(proc_close($child) === 0 && json_decode($result, true) === ['on','The MSP setting is off'],
            'a fresh summary with supplied levels loads the policy and reports the disabled alert automation capability');
    }
    $caps[$capability] = true;
    $msPolicy = westy_policy_save($p, 1, $msPolicy['revision'], $caps);
}
$GLOBALS['CONFIG']['ai_staff']['enabled'] = false;
check($summary()['state'] === 'on' && $summary()['held'] === 'Work is stopped or paused', 'the shared staff Stop holds saved On');
unset($GLOBALS['CONFIG']['ai_staff']['enabled']);
$GLOBALS['CONFIG']['automation']['enabled'] = false;
check($summary()['state'] === 'on' && stripos((string)$summary()['held'], 'master switch is off') !== false, 'server hold is shown on the saved On state');
$GLOBALS['CONFIG']['automation']['enabled'] = true;
$key = array_key_first($pins);
client_autonomy_recipe_stop($p, 1, 0, $key, 'Remove one permission');
check($summary()['state'] === 'custom' && $summary()['held'] === null, 'an otherwise On policy missing a pinned allow is Custom');
$p->prepare("INSERT INTO audit_log(tenant_id,user_id,actor_type,action,detail) VALUES(1,1,'user','client_recipe_allow',?)")
    ->execute([westy_recipe_allow_detail(1, $key, str_repeat('0',64), 'allowed')]);
check($summary()['state'] === 'custom', 'a superseded pin cannot make the switch On');
client_autonomy_westy_on($p, 1, (int)$policy()['revision']);
check(westy_recipe_allowed($p, 1, $key), 'explicit On renews a superseded pin');

// 4. Both staff roles can turn Off with all gates closed, and cancel only this client's eligible jobs.
$catalog = array_column(mp_builtin_script_catalog(), 'body', 'key');
foreach ([$signedAdmin, $signedTech] as $index=>$person) {
    $GLOBALS['s1_fixture_user'] = $signedAdmin;
    $GLOBALS['CONFIG']['automation']['enabled'] = true;
    s1_fixture_sponsor($p);
    client_autonomy_westy_on($p, 1, (int)$policy()['revision']);
    $p->exec("UPDATE client_autonomy_policies SET level_c0='auto_notify',level_c1='auto',level_c2_updates='auto_notify',
        level_c2='auto',level_c3='off',level_c4='auto' WHERE tenant_id=1 AND client_id=1");
    if ($index === 1) {
        client_autonomy_stop($p, 1);
        check($summary()['state'] === 'off' && $summary()['held'] === null, 'client Stop overrides active grants and automatic changes');
    }
    $start = $policy();
    $jobs = [];
    foreach ([1,3,2] as $agentId) {
        $jobs[] = $jobId = 300 + $index*10 + $agentId;
        repair_test_seed_unknown_job($p, $jobId, $agentId, $catalog[$key]);
        $p->prepare("UPDATE jobs SET status='queued',picked_at=NULL,finished_at=NULL WHERE id=?")->execute([$jobId]);
    }
    $GLOBALS['CONFIG']['automation']['enabled'] = false;
    s1_fixture_sponsor($p, 1, false);
    $GLOBALS['s1_fixture_user'] = $person;
    $priorGrants = count($recipeAudit());
    $priorSwitches = count($switchAudit());
    if ($index === 0) {
        $beforeFailure = $snapshot();
        $p->exec("CREATE TRIGGER fixture_switch_audit_failure BEFORE INSERT ON audit_log FOR EACH ROW
            BEGIN IF NEW.action='client_westy_switch' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Fixture switch audit unavailable'; END IF; END");
        try {
            try {
                client_autonomy_westy_off($p, 1);
                throw new RuntimeException('Off succeeded with its switch audit unavailable');
            } catch (PDOException $e) { check(str_contains($e->getMessage(), 'Fixture switch audit unavailable'), 'the late audit failure reaches the caller'); }
            $queued = $p->prepare('SELECT status FROM jobs WHERE id=?');
            $queued->execute([$jobs[0]]);
            check($snapshot() === $beforeFailure && $queued->fetchColumn() === 'queued', 'failed Off rolls back the policy, prior grants and job expiry together');
        } finally { $p->exec('DROP TRIGGER fixture_switch_audit_failure'); }
    }
    $off = client_autonomy_westy_off($p, 1);
    check($off === $policy() && (int)$off['revision'] === (int)$start['revision']+1 && $off['reason'] === 'Turned off with the Westy switch', $person['role'].' Off stores once with its note');
    foreach (['level_c1','level_c2_updates','level_c2','level_c4'] as $field) check($off[$field] === 'propose', 'Off lowers '.$field);
    check($off['level_c3'] === 'off' && $off['level_c0'] === $start['level_c0'] && $off['stopped_at'] === $start['stopped_at']
        && $off['stopped_by'] === $start['stopped_by'], 'Off preserves existing Off, read-only checks and client Stop');
    $stops = array_slice($recipeAudit(), $priorGrants);
    check(count($stops) === count($pins), 'Off records exactly the previously allowed pins');
    foreach ($pins as $recipeKey=>$pin) {
        check(!westy_recipe_allowed($p, 1, $recipeKey) && in_array(westy_recipe_allow_detail(1, $recipeKey, $pin, 'stopped'), $stops, true), 'Off stops '.$recipeKey);
    }
    $readJob = $p->prepare('SELECT status FROM jobs WHERE id=?');
    foreach ($jobs as $n=>$jobId) {
        $readJob->execute([$jobId]);
        check($readJob->fetchColumn() === ($n === 0 ? 'expired' : 'queued'), 'queued job scoped to its client and tenant '.$jobId);
    }
    $audit = $switchAudit();
    check(count($audit) === $priorSwitches+1 && (int)end($audit)['user_id'] === $person['id'], 'one switch Off audit by the actual actor');
    $detail = json_decode(end($audit)['detail'], true, 16, JSON_THROW_ON_ERROR);
    check($detail['state'] === 'off' && $detail['client_id'] === 1 && $detail['old']['level_c4'] === 'auto'
        && $detail['new']['level_c4'] === 'propose', 'Off audit records the client and level change');
    foreach (westy_autonomy_columns() as $column) {
        check($detail['old'][$column] === $start[$column] && $detail['new'][$column] === $off[$column], 'Off audit preserves the before and after '.$column);
    }
    check($summary()['state'] === 'off' && $summary()['held'] === null, 'Off without a hold');
    client_autonomy_westy_off($p, 1);
    check($summary()['state'] === 'off' && count($recipeAudit()) === $priorGrants+count($pins), 'repeated Off succeeds without duplicate recipe stops');
    if ($index === 0) {
        $GLOBALS['s1_fixture_user'] = $signedAdmin;
        client_autonomy_recipe_allow($p, 1, (int)$policy()['revision'], $key, 'Fixture individual grant');
        check($summary()['state'] === 'custom', 'one allowed fix makes an otherwise Off policy Custom');
    }
}

// 5. Real workflow/alert joins, the exact UTC boundary, and the latest local reason for each alert.
$now = strtotime('2026-12-08 12:00:00 UTC');
$seed = static function (int $alert, int $tenant, int $agent, string $remote, int $stamp, string $status='open', ?int $alertAgent=null) use ($p, $customer): void {
    $p->prepare("INSERT INTO alerts(id,agent_id,rule_key,status,opened_at) VALUES(?,?,'fixture',?,UTC_TIMESTAMP())")
        ->execute([$alert,$alertAgent ?? $agent,$status]);
    $p->prepare('INSERT INTO westy_diag_sessions(id,tenant_id,user_id,agent_id) VALUES(?,?,1,?)')->execute([$alert,$tenant,$agent]);
    $p->prepare("INSERT INTO westy_alert_workflows(id,tenant_id,alert_id,agent_id,session_id,tenant_slug,customer_id,remote_state,updated_at)
        VALUES(?,?,?,?,?,'test',?,?,?)")->execute([westy_workflow_uuid(),$tenant,$alert,$agent,$alert,$customer,$remote,gmdate('Y-m-d H:i:s',$stamp)]);
};
foreach ([
    [50,1,1,'resolved',$now-7*86400], [51,1,1,'resolved',$now-7*86400-1], [52,1,1,'resolved',$now+1],
    [53,1,1,'resolved',$now], [54,1,3,'resolved',$now], [55,2,2,'resolved',$now], [56,2,1,'resolved',$now],
    [57,1,1,'resolved',$now,'resolved',3], [58,1,4,'resolved',$now],
    [60,1,1,'needs_human',$now], [61,1,1,'needs_human',$now,'acked'], [62,1,1,'needs_human',$now],
    [63,1,1,'needs_human',$now,'resolved'], [64,1,4,'needs_human',$now], [65,1,3,'needs_human',$now],
    [66,2,2,'needs_human',$now], [67,2,1,'needs_human',$now], [68,1,1,'needs_human',$now,'open',3],
] as $args) $seed(...$args);
$reasonRow = static function (int $alert, int $tenant, int $client, int $agent, string $reason) use ($p): void {
    $queue = westy_workflow_uuid();
    $p->prepare('INSERT INTO westy_alert_queues(id,tenant_id,user_id,request_key,selection_sha256) VALUES(?,?,1,?,?)')
        ->execute([$queue,$tenant,westy_workflow_uuid(),hash('sha256',$queue)]);
    $p->prepare("INSERT INTO westy_alert_queue_items(tenant_id,queue_id,position,alert_id,agent_id,client_id,rule_key,device_name,alert_message,reason)
        VALUES(?,?,1,?,?,?,'fixture','unit','test',?)")->execute([$tenant,$queue,$alert,$agent,$client,$reason]);
};
$reasonRow(60,1,1,1,'execution_unknown');
foreach ([60,61] as $alert) $reasonRow($alert,1,1,1,'time_limit');
$reasonRow(62,1,1,1,'do not display this private text');
$reasonRow(60,2,1,1,'approval_denied');
$reasonRow(61,1,12,1,'approval_denied');
$reasonRow(61,1,1,3,'approval_denied');
$counts = client_autonomy_westy_summary($p, 1, $policy(), $now);
check($counts['fixed'] === 3 && $counts['need'] === 3, 'the week includes archived computers; only current client open/acked handoffs need a person');
check(str_contains(strtolower($counts['reason']), 'the time limit was reached')
    && str_ends_with($counts['reason'], ' and 1 more'), 'most common latest queue label with one other reason');
$p->exec("UPDATE alerts SET status='resolved' WHERE id IN (60,61)");
$counts = client_autonomy_westy_summary($p, 1, $policy(), $now);
check($counts['need'] === 1 && $counts['reason'] === 'a person needs to review them', 'an unknown code is never rendered');
$p->exec("UPDATE alerts SET status='resolved' WHERE id=62");
$counts = client_autonomy_westy_summary($p, 1, $policy(), $now);
check($counts['need'] === 0 && $counts['reason'] === null, 'no outstanding handoffs means no reason');
$p->exec('RENAME TABLE westy_alert_queue_items TO fixture_unavailable_items');
$counts = client_autonomy_westy_summary($p, 1, $policy(), $now);
check($counts['state'] === 'off' && $counts['fixed'] === null && $counts['need'] === null, 'an unavailable status read preserves the switch and omits both counts');
$retryDb = new class($dsn.';dbname='.$schema, $config['db']['user'], $config['db']['pass'], $options) extends PDO {
    public function prepare(string $sql, array $options=[]): PDOStatement|false {
        if (str_contains($sql, 'westy_alert_workflows')) {
            $e = new PDOException('Synthetic lock timeout');
            $e->errorInfo = ['HY000',1205,'Synthetic lock timeout'];
            throw $e;
        }
        return parent::prepare($sql, $options);
    }
};
try {
    client_autonomy_westy_summary($retryDb, 1, $policy(), $now);
    throw new RuntimeException('The retryable summary read was swallowed');
} catch (PDOException $e) { check(westy_stop_retryable_database_error($e), 'retryable read reaches the caller'); }
echo "Client Westy switch MySQL checks passed\n";
