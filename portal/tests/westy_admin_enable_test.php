<?php
/** Confirmed chat requests against the real approval gate, writers, ledger and audit in SQLite. */
declare(strict_types=1);
require __DIR__.'/westy_admin_actions_sqlite_fixture.php';
[$p,$root,$admin] = wa_sqlite_settings_fixture();
require_once "$root/lib/automation.php";
require_once "$root/lib/automation_approval.php";
$GLOBALS['CONFIG']['automation'] = ['enabled'=>true, 'scheduled_enabled'=>true];
$p->exec('DELETE FROM automation_approval_decisions;
    CREATE TABLE automation_standing_policy(tenant_id INTEGER PRIMARY KEY,revision INT,enabled INT,max_risk TEXT,set_by_user_id INT,set_at TEXT);
    CREATE TABLE automation_standing_policy_history(tenant_id INT,revision INT,enabled INT,max_risk TEXT,set_by_user_id INT,set_at TEXT,PRIMARY KEY(tenant_id,revision));');
wa_check(automation_standing_set_by_admin($p, 'medium', 0) === ['ok'=>true,'revision'=>1], 'admin sets medium before the chat');
$wire = static fn(string $key, array $args): array => ['key'=>$key,'args'=>json_encode((object)$args, JSON_THROW_ON_ERROR)];
$entry = array_column(mp_builtin_script_catalog(), null, 'key')['fix_restart_spooler'];
wa_check($entry['risk_level'] === 'medium' && mp_catalog_pin_ok($entry), 'three-turn fixture uses a pinned medium script');
$fix = ['automation'=>'North printer fix'];
$enable = $wire('automation_enable', $fix);
$turns = [
    ['Import fix_restart_spooler.', $wire('catalog_import', ['keys'=>['fix_restart_spooler']]), 'Imported'],
    ['Create the v2 alert-triggered fix "North printer fix" using "' . $entry['name'] . '" for client North with rule svc_running:Spooler.',
        $wire('automation_create', ['name'=>$fix['automation'],'automation_mode'=>'v2','script'=>$entry['name'],
            'scope_type'=>'client','scope'=>'North','match_rule'=>'svc_running:Spooler']), 'turned off'],
    ['Turn on North printer fix.', $enable, 'Turned on the alert-triggered fix "North printer fix".'],
];
foreach ($turns as $i=>[$message,$candidate,$receipt]) {
    $GLOBALS['wa_provider'] = static fn($system,$typed,$schema) => ['ok'=>true,'data'=>isset($schema['properties']['reply'])
        ? ['reply'=>'Synthetic provider answer','proposal'=>null,'action'=>$candidate] : ['action'=>$candidate]];
    $reply = wa_chat($root, $message);
    wa_check($reply['settings_saved'] && str_contains($reply['reply'], $receipt) && $reply['proposal'] === null,
        'chat turn ' . ($i + 1) . ' returns the server receipt: ' . $reply['reply']);
    wa_check(count($GLOBALS['wa_prompts']) === 2 && $GLOBALS['wa_prompts'][1]['user'] === $message, 'exactly one clean confirmation per turn');
    wa_check((int)$p->query('SELECT COUNT(*) FROM ai_actions')->fetchColumn() === $i + 1, 'one recorded change per turn');
    wa_check((int)$p->query('SELECT COUNT(*) FROM automation_approval_decisions')->fetchColumn() === 0, 'chat never records a personal decision');
    if ($i === 1) wa_check((int)$p->query('SELECT is_enabled FROM automations')->fetchColumn() === 0, 'created rule waits for its own enable turn');
}
wa_check($p->query("SELECT actor_type,user_id,ai_staff_id FROM audit_log WHERE action='standing_approval_set'")->fetchAll()
    === [['actor_type'=>'user','user_id'=>1,'ai_staff_id'=>null]]
    && (int)$p->query('SELECT COUNT(*) FROM automation_standing_policy_history')->fetchColumn() === 1,
    'only the fixture administrator set the policy');
$id = (int)$p->query('SELECT id FROM automations WHERE is_enabled=1')->fetchColumn();
$scriptId = (int)$p->query('SELECT script_id FROM automations')->fetchColumn();
$assertReceipt = static function (string $kind, int $id, string $itemSource, string $scriptSource, ?int $revision) use ($p): void {
    $action = $kind . '_enable';
    $approval = ['item'=>$itemSource,'script'=>$scriptSource];
    $prefix = "$kind#$id enabled";
    if ($revision !== null) {
        $approval['revision'] = $revision;
        $prefix .= " approval=standing_policy rev=$revision";
    }
    $ledger = $p->query('SELECT * FROM ai_actions ORDER BY id DESC LIMIT 1')->fetch();
    $audit = $p->query("SELECT * FROM audit_log WHERE action IN ('automation_toggle','schedule_toggle') ORDER BY id DESC LIMIT 1")->fetch();
    wa_check($ledger['action'] === $action && $ledger['action_class'] === 'A2' && $ledger['phase'] === 'recorded'
        && $ledger['ai_staff_id'] === 7 && $ledger['actor_user_id'] === 1 && $ledger['client_id'] === 10
        && json_decode($ledger['detail'], true, 8, JSON_THROW_ON_ERROR)['approval'] === $approval, "$kind ledger identifies both sources");
    wa_check($audit['action'] === $kind . '_toggle' && $audit['actor_type'] === 'ai_staff' && $audit['ai_staff_id'] === 7
        && $audit['on_behalf_of_user_id'] === 4 && $audit['user_id'] === null
        && $audit['detail'] === "$prefix item=$itemSource script=$scriptSource via=westy action=$action asked_by=1", "$kind toggle audit");
};
$assertReceipt('automation', $id, 'standing', 'standing', 1);
$task = ['schedule'=>'Nightly printer check'];
wa_reason('schedule_create', ['name'=>$task['schedule'],'script'=>$entry['name'],'scope_type'=>'client','scope'=>'North',
    'recurrence'=>'interval','interval_min'=>60], 'saved');
$sid = (int)$p->query('SELECT id FROM script_schedules')->fetchColumn();
$evidence = static fn(): array => [
    $p->query('SELECT * FROM ai_actions ORDER BY id')->fetchAll(),
    $p->query("SELECT * FROM audit_log WHERE action <> 'assistant_chat' ORDER BY id")->fetchAll(),
    wa_approvals($p),
];
$state = static fn(): array => [$evidence(), $p->query('SELECT * FROM automations ORDER BY id')->fetchAll(),
    $p->query('SELECT * FROM script_schedules ORDER BY id')->fetchAll()];
$unchanged = static function (string $key, array $args, string $reason) use ($state): array {
    $before = $state();
    $r = wa_reason($key, $args, $reason);
    wa_check(!$r['changed'] && $state() === $before, "$key $reason preserves the items and all evidence");
    return $r;
};
$unchanged('automation_enable', $fix, 'unchanged');
$refused = $unchanged('schedule_enable', $task, 'approval_blocked');
wa_check(str_contains($refused['message'], $task['schedule']) && !str_contains($refused['message'], $entry['name']), 'only the schedule needs personal approval');
$decision = static function (string $kind, int $id): void {
    $fp = automation_approval_current_fingerprint($kind, $id);
    wa_check(strlen($fp) === 64, 'fixture decision has a current fingerprint');
    db()->prepare("INSERT INTO automation_approval_decisions(tenant_id,subject_type,subject_id,fingerprint,decision,decided_by)
        VALUES(1,?,?,?,'approved',1)")->execute([$kind,$id,$fp]);
};
$decision('schedule', $sid);
wa_reason('schedule_enable', $task, 'saved');
$assertReceipt('schedule', $sid, 'person', 'standing', 1);
$unchanged('schedule_enable', $task, 'unchanged');
wa_reason('automation_disable', $fix, 'saved');
wa_reason('schedule_disable', $task, 'saved');
wa_check(automation_standing_set_by_admin($p, 'off', 1)['ok'], 'fixture administrator turns policy off');
$before = $state();
$refused = wa_checked($p, static fn() => westy_admin_chat_action($p, $admin, 'Enable North printer fix', $enable, false,
    static fn() => ['ok'=>true,'data'=>['action'=>$enable]]));
$page = automation_set_enabled($id, true);
wa_check(!$page['ok'] && $refused['reason'] === $page['reason'] && $refused['message'] === $page['error']
    && str_contains($refused['message'], $entry['name']) && str_contains($refused['message'], $fix['automation'])
    && $state() === $before, 'unapproved chat enable returns the exact page refusal and saves nothing');
$decision('script', $scriptId);
$decision('automation', $id);
// The joined gate must leave ownership with its caller on success, refusals and precondition failures.
$entered = false;
$protected = static function () use (&$entered): array { $entered = true; return ['ok'=>false,'reason'=>'fixture_refusal']; };
$foreign = new PDO('sqlite::memory:');
$foreign->beginTransaction();
foreach ([$p,$foreign] as $invalid) {
    try { automation_approval_guarded_locked($invalid,'automation',$id,$protected); throw new RuntimeException('Accepted an invalid transaction'); }
    catch (LogicException $e) { wa_check(!$entered && $foreign->inTransaction() && !$p->inTransaction(), 'idle or foreign PDO cannot enter the gate'); }
}
$foreign->rollBack();
mp_active_tenant_write($p,1,static function () use ($p,$id,$protected,&$entered): void {
    $r = automation_approval_guarded_locked($p,'automation',$id,$protected);
    wa_check($entered && $r === ['ok'=>false,'reason'=>'fixture_refusal'] && $p->inTransaction(), 'owner receives the callback refusal with its transaction still open');
});
$before = $state();
$p->beginTransaction();
try {
    $out = mp_active_tenant_write($p,1,static fn() => automation_enable_locked($p,$id));
    wa_check($out['changed'] && $p->inTransaction() && (int)$p->query('SELECT is_enabled FROM automations')->fetchColumn() === 1,
        'successful switch remains in the caller transaction');
} finally { $p->rollBack(); }
wa_check($state() === $before, 'caller rollback removes the successful switch');
$checkChatSwitch = static function (string $key, array $args, string $message, bool $shouldSave) use ($p,$admin,$wire): void {
    $candidate = $wire($key, $args);
    $calls = 0;
    $confirm = static function () use (&$calls,$candidate): array {
        ++$calls;
        return ['ok'=>true,'data'=>['action'=>$candidate]];
    };
    $writes = $p->query('SELECT total_changes()')->fetchColumn();
    $out = wa_checked($p, static fn() => westy_admin_chat_action($p,$admin,$message,$candidate,false,$confirm));
    if ($shouldSave) {
        wa_check($calls === 1 && $out['ok'] && $out['changed'] && $out['reason'] === 'saved', "$key confirms and saves: $message");
    } else {
        wa_check($calls === 0 && !$out['ok'] && !$out['changed'] && $out['reason'] === 'unmatched_message'
            && str_starts_with($out['message'], 'Suggestion only:') && $p->query('SELECT total_changes()')->fetchColumn() === $writes,
            "$key suggests without confirmation or writes: $message");
    }
};
foreach (['automation'=>[$id,$fix,'enabled','automations'], 'schedule'=>[$sid,$task,'scheduled_enabled','script_schedules']] as $kind=>[$targetId,$args,$master,$table]) {
    $key = $kind . '_enable';
    $GLOBALS['CONFIG']['automation'][$master] = false;
    $r = $unchanged($key, $args, 'writer_refused');
    wa_check(str_contains($r['message'], 'master switch is off'), "$kind master gate text");
    $GLOBALS['CONFIG']['automation'][$master] = true;
    $p->exec("UPDATE $table SET scope_type='global',scope_id=NULL WHERE id=$targetId");
    $unchanged($key, $args, 'suggest_only');
    $candidate = $wire($key, $args);
    $calls = 0;
    $before = $state();
    $confirm = static function () use (&$calls,$candidate): array { ++$calls; return ['ok'=>true,'data'=>['action'=>$candidate]]; };
    $out = westy_admin_chat_action($p,$admin,'Turn on ' . $args[$kind],$candidate,false,$confirm);
    wa_check($calls === 1 && $out['reason'] === 'suggest_only' && str_starts_with($out['message'], 'Suggestion only:')
        && !$out['changed'] && $state() === $before, "$kind global stays a suggestion after the independent confirmation");
    $p->exec("UPDATE $table SET scope_type='client',scope_id=10 WHERE id=$targetId");
    $checkChatSwitch($key, $args, 'Please enable ' . $args[$kind], true);
    $assertReceipt($kind, $targetId, 'person', 'person', null);
    $unchanged($key, $args, 'unchanged');
    wa_reason($kind . '_disable', $args, 'saved');

    $p->exec("CREATE TRIGGER refuse_switch BEFORE UPDATE OF is_enabled ON $table WHEN NEW.is_enabled=1
        BEGIN SELECT RAISE(ABORT,'fixture switch failure'); END");
    try { $unchanged($key, $args, 'writer_refused'); }
    finally { $p->exec('DROP TRIGGER refuse_switch'); }
    foreach (['ai_actions','audit_log'] as $record) {
        $p->exec("CREATE TRIGGER refuse_receipt BEFORE INSERT ON $record WHEN (SELECT is_enabled FROM $table WHERE id=$targetId)=1
            BEGIN SELECT RAISE(ABORT,'fixture receipt failure after enable'); END");
        try { $unchanged($key, $args, 'storage_unavailable'); }
        finally { $p->exec('DROP TRIGGER refuse_receipt'); }
    }
    foreach (['on'=>['enable','TURN   ON','switch on'], 'off'=>['disable','turn off','SWITCH   OFF']] as $direction=>$forms) {
        $switch = $kind . ($direction === 'on' ? '_enable' : '_disable');
        foreach ($forms as $form) wa_check(westy_admin_switch_verb_present($form . ' the item', $switch, [$kind=>'the item']), "$switch accepts $form");
        foreach (['on','off','true','false','enabled','disabled','reenable','x.disable','turn-on',"turn\ton",'enable then switch off'] as $text) {
            wa_check(!westy_admin_switch_verb_present($text, $switch, $args), "$switch requires a single complete switch verb: $text");
        }
        foreach ([$args[$kind] . ' ' . $direction, 'Enable then turn off ' . $args[$kind]] as $message) {
            $checkChatSwitch($switch, $args, $message, false);
        }
    }
    $renameFixture = $p->prepare("UPDATE $table SET name=?,is_enabled=0 WHERE id=?");
    $onName = $kind === 'automation' ? 'Enable BitLocker [pilot]' : 'Turn on BitLocker (night)';
    $renameFixture->execute([$onName,$targetId]);
    $decision($kind, $targetId);
    foreach ([$onName, 'Check ' . strtoupper($onName), "$onName, $onName", "Turn $onName on",
        "Can you turn on $onName?  \t", "Don't enable $onName", "DONT switch on $onName", "Don’t enable $onName",
        "Do not turn on $onName", "DO   NOT please switch on $onName", "Do\tnot enable $onName",
        "Never enable $onName", "No, please enable $onName",
        "Enable $onName, but never turn on $onName"] as $message) {
        $checkChatSwitch($key, [$kind=>$onName], $message, false);
    }
    $checkChatSwitch($key, [$kind=>'Not'], 'Do not enable Not', false);
    $checkChatSwitch($key, [$kind=>'No'], 'No, please turn on No', false);
    $offName = $kind === 'automation' ? 'Disable SMBv1' : 'Turn off BitLocker';
    $renameFixture->execute([$offName,$targetId]);
    $decision($kind, $targetId);
    $checkChatSwitch($key, [$kind=>$offName], 'Turn on ' . strtoupper($offName), true);
    $assertReceipt($kind, $targetId, 'person', 'person', null);
    $renameFixture->execute([$args[$kind],$targetId]);
    $decision($kind, $targetId);
    wa_check(westy_admin_switch_verb_present('Notify me, please enable No alerts, no reply needed.', $key, [$kind=>'No alerts'])
        && westy_admin_switch_verb_present('No alerts, please enable.', $key, [$kind=>'No alerts']),
        "$key ignores negation inside the name, inside a longer word or after the verb");
}

// An ignored insert can leave the previous A2 row as lastInsertId. It cannot stand in for the new receipt.
$p->beginTransaction();
ai_staff_action($p, ai_staff_member($p,'l1_tech'), 'recorded', 'synthetic', ['action_class'=>'A2']);
$p->commit();
$p->exec("CREATE TRIGGER ignore_new_ledger BEFORE INSERT ON ai_actions BEGIN SELECT RAISE(IGNORE); END");
try { $unchanged('automation_enable',$fix,'storage_unavailable'); }
finally { $p->exec('DROP TRIGGER ignore_new_ledger'); }

// Each stub would authorize the proposed item, except the deliberately mismatched confirmation.
foreach ([
    ['tech','Enable North printer fix',false,$enable,0,'admin_required'],
    ['admin',"Ticket\nEnable North printer fix",false,$enable,0,'pasted_message'],
    ['admin','Enable North printer fix',true,$enable,0,'unmatched_message'],
    ['admin','North printer fix on',false,$enable,0,'unmatched_message'],
    ['admin','Enable then turn off North printer fix',false,$enable,0,'unmatched_message'],
    ['admin','Enable North printer fix',false,$wire('automation_disable',$fix),1,'not_confirmed'],
    ['admin','Enable North printer fix',false,$wire('automation_enable',['automation'=>'Other']),1,'not_confirmed'],
    ['admin','Enable North printer fixer',false,$enable,1,'unmatched_message'],
] as [$role,$message,$network,$confirmed,$expectedCalls,$reason]) {
    $calls = 0;
    $confirm = static function () use (&$calls,$confirmed): array { ++$calls; return ['ok'=>true,'data'=>['action'=>$confirmed]]; };
    $before = $state();
    $reply = wa_checked($p, static fn() => westy_admin_chat_action($p, ['role'=>$role]+$admin, $message, $enable, $network, $confirm));
    wa_check($calls === $expectedCalls && $reply['reason'] === $reason && !$reply['changed'] && $state() === $before, "confirmation boundary $reason: $message");
}
$checkLists = static function (string $expectedReason = 'listed') use ($unchanged, $fix, $task): void {
    $allowed = $expectedReason === 'listed';
    foreach (['list_policies'=>'Office', 'list_automations'=>$fix['automation'], 'list_schedules'=>$task['schedule'],
        'list_catalog'=>mp_builtin_script_catalog()[0]['name']] as $key=>$name) {
        $result = $unchanged($key, [], $expectedReason);
        wa_check($result['ok'] === $allowed && str_contains($result['message'], $name) === $allowed,
            "$key returns its contents only to an active administrator");
    }
};
$GLOBALS['CONFIG']['ai_staff']['enabled'] = false;
$unchanged('automation_enable',$fix,'staff_stopped');
$checkLists();
unset($GLOBALS['CONFIG']['ai_staff']);
foreach ([
    ['users','is_active=0 WHERE id=1','is_active=1 WHERE id=1','admin_required'],
    ['users',"role='tech' WHERE id=1","role='admin' WHERE id=1",'admin_required'],
    ['westy_automatic_intake','stopped=1','stopped=0','intake_stopped'],
    ['westy_tenant_sponsors','revoked_at=CURRENT_TIMESTAMP','revoked_at=NULL','sponsor_missing'],
    ['ai_staff_members',"status='stopped'","status='active'",'role_stopped'],
    ['client_autonomy_policies','stopped_at=CURRENT_TIMESTAMP WHERE client_id=10','stopped_at=NULL','client_stopped'],
    ['ai_staff_caps','tenant_day_actions=NULL','tenant_day_actions=30','storage_unavailable'],
] as [$table,$stop,$restore,$reason]) {
    $p->exec("UPDATE $table SET $stop");
    $unchanged('automation_enable',$fix,$reason);
    $checkLists($reason === 'admin_required' ? 'admin_required' : 'listed');
    if ($reason === 'sponsor_missing') $unchanged('automation_enable',['automation'=>'Missing fix'],$reason);
    $p->exec("UPDATE $table SET $restore");
}
$GLOBALS['wa_user'] = ['id'=>2, 'tenant_id'=>1, 'role'=>'tech'];
$checkLists('admin_required');
$GLOBALS['wa_user'] = $admin;
$GLOBALS['CONFIG']['ai_staff']['caps']['settings_tenant_day'] = 0;
$unchanged('automation_enable',$fix,'settings_cap');
$checkLists();
unset($GLOBALS['CONFIG']['ai_staff']);
$_SERVER['REQUEST_METHOD'] = 'GET';
$unchanged('automation_enable',$fix,'admin_required');
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST['csrf'] = 'invalid';
$unchanged('automation_enable',$fix,'storage_unavailable');
$_POST['csrf'] = 'synthetic-form';

// A committed edit happens after unlocked discovery and before the next transaction begins.
foreach ([
    ["UPDATE automations SET name='Changed'",'target_missing'],
    ["UPDATE automations SET scope_id=11",'target_missing'],
    ["UPDATE automations SET scope_type='site',scope_id=100",'target_missing'], // same client
    ["UPDATE automations SET scope_id=11; UPDATE client_autonomy_policies SET stopped_at=CURRENT_TIMESTAMP WHERE client_id=11",'client_stopped'],
    ['UPDATE client_autonomy_policies SET stopped_at=CURRENT_TIMESTAMP WHERE client_id=10','client_stopped'],
    ["UPDATE automations SET tenant_id=2",'target_missing'],
] as [$edit,$reason]) {
    $before = $evidence();
    $p->beforeTransaction = static fn() => $p->exec($edit);
    wa_reason('automation_enable', $fix, $reason);
    wa_check($p->beforeTransaction === null && $evidence() === $before && (int)$p->query('SELECT is_enabled FROM automations')->fetchColumn() === 0,
        'changed binding never activates or writes evidence: ' . $edit);
    $p->exec("UPDATE automations SET name='North printer fix',scope_type='client',scope_id=10,tenant_id=1;
        UPDATE client_autonomy_policies SET stopped_at=NULL");
}
// A scope can retain its ID while its client changes. Policy assignments can change while the client set stays the same.
$p->exec("UPDATE automations SET scope_type='device',scope_id=102");
foreach ([false,true] as $stop) {
    $before = $evidence();
    $p->beforeTransaction = static function () use ($p,$stop): void {
        $p->exec('UPDATE agents SET client_id=11 WHERE id=102');
        if ($stop) $p->exec('UPDATE client_autonomy_policies SET stopped_at=CURRENT_TIMESTAMP WHERE client_id=11');
    };
    wa_reason('automation_enable',$fix,$stop ? 'client_stopped' : 'target_missing');
    wa_check($evidence() === $before && (int)$p->query('SELECT is_enabled FROM automations')->fetchColumn() === 0, 'device reassignment preserves the switch and both records');
    $p->exec('UPDATE agents SET client_id=10 WHERE id=102; UPDATE client_autonomy_policies SET stopped_at=NULL');
}
$p->exec("INSERT INTO policy_assignments VALUES(1,1,1,'client',10,1,1)");
$before = $evidence();
$p->beforeTransaction = static fn() => $p->exec("UPDATE policy_assignments SET scope_type='site',scope_id=100 WHERE id=1");
wa_reason('policy_monitor_add',['policy'=>'Office','list'=>'monitor_services','values'=>['Spooler']],'target_missing');
wa_check($evidence() === $before && $p->query('SELECT doc_json FROM policies WHERE id=1')->fetchColumn() === '{}',
    'same-client assignment change refuses the policy edit and leaves its document intact');

wa_check(automation_standing_set_by_admin($p, 'medium', 2)['ok'], 'administrator enables standing approval for the shipped fix');
$script = script_get($scriptId);
$fingerprint = automation_approval_script_fingerprint($script);
$rejection = automation_approval_record('script', $scriptId, 'rejected', 'Fixture administrator rejected this script.', $admin['id'], $fingerprint);
wa_check($rejection['ok'] && $rejection['state'] === MP_APPROVAL_REJECTED, 'administrator rejects the shipped script');
wa_check(script_save($scriptId, $script['name'], $script['description'], $script['language'], $script['body'], $admin['id'])['ok'],
    'administrator saves the rejected script unchanged in the editor');
$resaved = script_get($scriptId);
wa_check($resaved['version'] === $script['version'] + 1 && $resaved['body'] === $script['body']
    && automation_approval_script_fingerprint($resaved) !== $fingerprint
    && automation_standing_covers_subject('automation', automation_approval_fetch_subject('automation', $id), $resaved,
        automation_standing_read($p), [$entry['key']=>$entry]),
    'the re-saved script and its fix still match the shipped material and policy ceiling');
$page = automation_set_enabled($id, true);
wa_check(!$page['ok'] && $page['subject_state'] === MP_APPROVAL_STALE && $page['script_state'] === MP_APPROVAL_STALE,
    'the earlier script rejection withholds standing approval from the fix and script');
$before = $state();
$writes = $p->query('SELECT total_changes()')->fetchColumn();
$refused = westy_admin_chat_action($p, $admin, 'Turn on North printer fix', $enable, false,
    static fn() => ['ok'=>true,'data'=>['action'=>$enable]]);
wa_check(!$refused['ok'] && !$refused['changed'] && $refused['reason'] === 'stale' && $refused['message'] === $page['error']
    && str_contains($refused['message'], $fix['automation']) && str_contains($refused['message'], $entry['name']),
    'confirmed chat returns the page refusal naming the fix and its rejected script');
wa_check($state() === $before && $p->query('SELECT total_changes()')->fetchColumn() === $writes
    && (int)automation_approval_fetch_subject('automation', $id)['is_enabled'] === 0,
    'chat leaves the fix off and writes nothing after the rejected script is saved unchanged');
wa_check(automation_standing_set_by_admin($p, 'off', 3)['ok'], 'administrator restores the policy to off');

$p->prepare('UPDATE scripts SET body=? WHERE id=?')->execute([array_column(mp_builtin_script_catalog(),null,'key')['diag_print_jobs_stuck']['body'],$scriptId]);
$decision('script',$scriptId); $decision('schedule',$sid);
$cadence = $unchanged('schedule_enable',$task,'writer_refused');
wa_check(str_contains($cadence['message'], '15 minutes') && schedule_set_enabled($sid,true)['error'] === $cadence['message'],
    'even two personal approvals cannot bypass the page cadence check');
echo 'PASS ' . $GLOBALS['wa_checks'] . " Westy chat enable checks\n";
