<?php
declare(strict_types=1);
require __DIR__.'/westy_admin_actions_sqlite_fixture.php';
[$p,$root,$admin] = wa_sqlite_settings_fixture();
$overrideSql = 'CREATE TABLE westy_recipe_overrides(tenant_id INT,catalog_key TEXT,disabled INT,changed_by_user_id INT,changed_by_ai_staff_id INT,changed_at TEXT,PRIMARY KEY(tenant_id,catalog_key))';
$policyDoc = '{"thresholds":{"x":{}},"patch_settings":{"0":"keep"},"future":9007199254740997,"allow_remote":false,"monitor_services":["Existing"],"monitor_processes":["One"]}';
$p->prepare('UPDATE policies SET doc_json=? WHERE id=1')->execute([$policyDoc]);
$doc = static fn()=>json_decode($p->query('SELECT doc_json FROM policies WHERE id=1')->fetchColumn(),true,512,JSON_THROW_ON_ERROR);
$siblings = static fn()=>$p->query("SELECT json_remove(doc_json,'$.monitor_services','$.monitor_processes','$.monitor_event_logs') FROM policies WHERE id=1")->fetchColumn();
$original=$siblings();
$fix=['catalog_key'=>'fix_restart_spooler'];
$add=['policy'=>'Office','list'=>'monitor_services','values'=>['Spooler']];
$remove=['policy'=>'Office','list'=>'monitor_services','values'=>['Existing']];
$event=['policy'=>'Office','enabled'=>true,'interval_minutes'=>9];
$scope=['script'=>'Read status','scope_type'=>'client','scope'=>'North'];
$schedule=['name'=>'Morning check','recurrence'=>'daily','at_time'=>'04:30']+$scope;
$automation=['name'=>'Disk check','match_rule'=>'disk']+$scope;
$cases=['list_policies'=>[], 'list_automations'=>[], 'list_schedules'=>[], 'list_catalog'=>[],
    'policy_monitor_add'=>$add, 'policy_monitor_remove'=>$remove, 'policy_event_logs_set'=>$event,
    'automation_create'=>$automation, 'schedule_create'=>$schedule, 'automation_rename'=>['automation'=>'Disk check','name'=>'Disk watch'],
    'schedule_rename'=>['schedule'=>'Morning check','name'=>'Morning watch'], 'automation_disable'=>['automation'=>'Disk watch'],
    'schedule_disable'=>['schedule'=>'Morning watch'], 'catalog_import'=>['keys'=>['fix_restart_spooler']],
    'builtin_fix_off'=>$fix, 'builtin_fix_on'=>$fix, 'automation_enable'=>['automation'=>'Disk watch'], 'schedule_enable'=>['schedule'=>'Morning watch'],'other'=>[]];
wa_check(array_diff_key(westy_admin_actions(),$cases)===[], 'every registered action has a test');
foreach ([
    ['policy_event_logs_set',['policy'=>'Enabled events','enabled'=>true],'Check ENABLED EVENTS',0],
    ['policy_event_logs_set',['policy'=>'Turn off alerts','enabled'=>false],'Check turn off alerts',0],
    ['automation_disable',['automation'=>'Disable SMBv1'],'Check disable SMBv1',0],
    ['schedule_disable',['schedule'=>'Turn off BitLocker'],'Turn off BitLocker',0],
    ['automation_disable',['automation'=>'Enable SMBv1'],'Can you turn off Enable SMBv1?',1],
    ['schedule_disable',['schedule'=>'Turn on BitLocker'],"Don't disable Turn on BitLocker",1],
] as [$key,$args,$message,$expectedCalls]) {
    $candidate = ['key'=>$key,'args'=>json_encode($args,JSON_THROW_ON_ERROR)];
    $calls = 0;
    $decline = static function () use (&$calls): array { ++$calls; return ['ok'=>true,'data'=>['action'=>null]]; };
    $writes = $p->query('SELECT total_changes()')->fetchColumn();
    $result = westy_admin_chat_action($p,$admin,$message,$candidate,false,$decline);
    wa_check($calls === $expectedCalls && !$result['changed'] && $result['reason'] === ($expectedCalls ? 'not_confirmed' : 'unmatched_message')
        && $p->query('SELECT total_changes()')->fetchColumn() === $writes, "$key confirmation boundary: $message");
}
foreach ([[true,'Enabled events','enable'],[false,'Disabled events','turn off']] as [$enabled,$name,$verb]) {
    $args = ['policy'=>$name,'enabled'=>$enabled];
    wa_check(!westy_admin_values_present("Check $name", $args) && !westy_admin_values_present("$verb other events", $args)
        && westy_admin_values_present("$verb " . strtoupper($name), $args), 'the boolean value and the complete policy name must both appear');
}
foreach ($cases as $key=>$args) {
    wa_reason($key,$args+['surprise'=>true],'invalid_arguments');
    if ($key==='other') { wa_reason($key,[],'suggest_only'); continue; }
    wa_reason($key,$args,'admin_required',['id'=>2,'tenant_id'=>1,'role'=>'tech']);
    wa_reason($key,$args,'admin_required',['id'=>3,'tenant_id'=>2,'role'=>'admin']);
}
wa_reason('delete_policy',[],'unknown_action');
wa_reason('policy_monitor_add',$add+['allow_remote'=>true],'invalid_arguments');
foreach (['allow_remote','allowed_tools','deny','auto_approve_tiers','max_blast_radius','metrics_interval_s','alert_dependency','sensor_av_posture','monitor_event_logs'] as $unsafe) {
    wa_reason('policy_monitor_add',array_replace($add,['list'=>$unsafe]),'invalid_arguments');
}
wa_reason('policy_monitor_add',array_replace($add,['policy'=>2]),'target_missing');
wa_reason('policy_event_logs_set',['policy_id'=>2,'enabled'=>false],'target_missing');
wa_reason('automation_create',array_replace($automation,['script'=>'Foreign script']),'target_missing');
wa_reason('schedule_create',array_replace($schedule,['script'=>'Shared']),'target_missing');
wa_reason('schedule_create',array_replace($schedule,['scope'=>'Foreign client']),'target_missing');
wa_reason('automation_create',array_replace($automation,['scope_type'=>'global']),'suggest_only');
wa_reason('schedule_create',array_replace($schedule,['scope_type'=>'global']),'suggest_only');
wa_reason('catalog_import',['keys'=>['fix_restart_spooler'],'body'=>'synthetic replacement'],'invalid_arguments');
wa_reason('builtin_fix_on',['catalog_key'=>'not_a_recipe'],'target_missing');
wa_reason('catalog_import',['keys'=>['not_a_script']],'target_missing');
wa_check(westy_repair_recipe_enabled(westy_repair_recipe('svc_running:Spooler'),$p),'pre-migration default');
$p->exec($overrideSql);
wa_reason('policy_monitor_add',$add,'saved');
wa_check($doc()['monitor_services']===['Existing','Spooler'] && $original===$siblings(),'added monitor preserves siblings');
wa_reason('policy_monitor_remove',$remove,'saved');
wa_check($doc()['monitor_services']===['Spooler'] && $original===$siblings(),'removed monitor preserves siblings');
wa_reason('policy_monitor_remove',['policy_id'=>1,'list'=>'monitor_processes','values'=>['One.exe']],'saved');
wa_reason('policy_monitor_add',['policy'=>'Office','list'=>'monitor_processes','values'=>['Second.exe']],'saved');
wa_check($doc()['monitor_processes']===['Second'] && $original===$siblings(),'process name normalization');
wa_reason('policy_event_logs_set',$event,'saved');
wa_check($doc()['monitor_event_logs']===['enabled'=>true,'interval_minutes'=>9] && $original===$siblings(),'event logs replace only one object');
wa_reason('policy_event_logs_set',['policy'=>'Office','enabled'=>false],'saved');
wa_check($doc()['monitor_event_logs']===['enabled'=>false,'interval_minutes'=>5], 'editor interval default');
$p->exec("UPDATE policies SET doc_json=json_set(doc_json,'$.monitor_event_logs',json_object('unexpected','synthetic private text')) WHERE id=1");
wa_reason('policy_event_logs_set',$event,'saved');
$historyDetail=$p->query('SELECT detail FROM ai_actions ORDER BY id DESC LIMIT 1')->fetchColumn();
wa_check(json_decode($historyDetail,true)['before']==='unrecognized setting' && !str_contains($historyDetail,'synthetic private text'),
    'malformed older event settings never copy arbitrary contents into history');
foreach ([0,61,'5',null] as $iv) wa_reason('policy_event_logs_set',array_replace($event,['interval_minutes'=>$iv]),'invalid_arguments');
wa_reason('schedule_create',$schedule,'saved'); wa_reason('automation_create',$automation,'saved');
$settingsHistory = static fn() => [
    $p->query('SELECT * FROM ai_actions ORDER BY id')->fetchAll(),
    $p->query("SELECT * FROM audit_log WHERE action <> 'assistant_chat' ORDER BY id")->fetchAll(),
];
$before = $settingsHistory();
$GLOBALS['CONFIG']['automation'] = ['enabled'=>true, 'scheduled_enabled'=>true];
foreach (['automation'=>$automation['name'],'schedule'=>$schedule['name']] as $kind=>$name) {
    $refused = wa_reason($kind.'_enable',[$kind=>$name],'approval_blocked');
    wa_check(!$refused['changed'] && str_contains($refused['message'], 'the script "Read status"')
        && $settingsHistory() === $before, "enabling $kind with an unapproved script names it without saving");
}
$approveFixture = $p->prepare("INSERT INTO automation_approval_decisions(tenant_id,subject_type,subject_id,fingerprint,decision,decided_by,decided_at)
    VALUES(1,?,?,?,'approved',1,CURRENT_TIMESTAMP)");
$approveFixture->execute(['script',1,automation_approval_current_fingerprint('script',1)]);
foreach (['schedule'=>'script_schedules','automation'=>'automations'] as $kind=>$table) {
    $row=$p->query("SELECT * FROM $table WHERE tenant_id=1")->fetch();
    wa_check((int)$row['is_enabled']===0 && $row['created_by']===null,"born off, no human attribution $kind");
    $id = (int)$row['id'];
    $approveFixture->execute([$kind,$id,automation_approval_current_fingerprint($kind,$id)]);
    $p->prepare("UPDATE $table SET is_enabled=1 WHERE tenant_id=1 AND id=?")->execute([$id]);
    wa_check(automation_approval_can_enable($kind,$id)['ok'], "enabled $kind has current item and script approvals");
    $before = $settingsHistory();
    $refused = wa_reason($kind.'_rename',$cases[$kind.'_rename'],'rename_enabled');
    wa_check(!$refused['changed'] && $refused['message'] === '"' . $row['name']
        . '" is turned on. Rename it in Scripts and fixes; it will need approval again afterwards.', "enabled $kind rename guidance");
    wa_check($p->query("SELECT * FROM $table WHERE tenant_id=1")->fetch() === array_replace($row,['is_enabled'=>1])
        && $settingsHistory() === $before, "refused $kind rename preserves the row, audit and ledger");
    $p->prepare("UPDATE $table SET is_enabled=2 WHERE tenant_id=1 AND id=?")->execute([$id]);
    wa_reason($kind.'_rename',$cases[$kind.'_rename'],'rename_enabled');
    wa_check($p->query("SELECT * FROM $table WHERE tenant_id=1")->fetch() === array_replace($row,['is_enabled'=>2])
        && $settingsHistory() === $before, "nonzero $kind switch refuses rename without side effects");
    $p->prepare("UPDATE $table SET is_enabled=1 WHERE tenant_id=1 AND id=?")->execute([$id]);
    wa_reason($kind.'_disable',[$kind=>$row['name']],'saved');
    $renameKey = $kind.'_rename';
    $rename = ['key'=>$renameKey,'args'=>json_encode($cases[$renameKey],JSON_THROW_ON_ERROR)];
    $message = 'rename "' . $row['name'] . '" to "' . $cases[$renameKey]['name'] . '"';
    $saved = wa_checked($p,static fn()=>westy_admin_chat_action($p,$admin,$message,$rename,false,
        static fn()=>['ok'=>true,'data'=>['action'=>$rename]]));
    wa_check($saved['changed'] && $saved['reason'] === 'saved', "short quoted names allow the confirmed $kind rename once off");
    $edited=$p->query("SELECT * FROM $table WHERE tenant_id=1")->fetch();
    wa_check($edited===array_replace($row,['name'=>$cases[$kind.'_rename']['name']]),"off $kind renamed with every other field intact");
    wa_check(automation_approval_state($kind,$id)['state'] === MP_APPROVAL_STALE, "old $kind approval no longer covers the new name");
    $refused=wa_reason($kind.'_enable',$cases[$kind.'_enable'],'stale');
    wa_check(str_contains($refused['message'],$edited['name']) && str_contains($refused['message'],'Approvals'),'stale enable names the renamed item');
    wa_check((int)$p->query("SELECT is_enabled FROM $table WHERE tenant_id=1")->fetchColumn()===0,'stale approval cannot turn it on');
    wa_reason($kind.'_disable',$cases[$kind.'_disable'],'unchanged');
    foreach (['rename','disable','enable'] as $op) {
        $p->exec("INSERT INTO $table(tenant_id,name,script_id,scope_type,scope_id) VALUES(2,'Foreign',2,'client',20)");
        wa_reason($kind.'_'.$op,array_replace($cases[$kind.'_'.$op],[$kind=>'Foreign']),'target_missing');
    }
}
wa_reason('catalog_import',$cases['catalog_import'],'saved');
$entry=array_column(mp_builtin_script_catalog(),null,'key')['fix_restart_spooler'];
$copy=$p->query("SELECT * FROM scripts WHERE catalog_key='fix_restart_spooler'")->fetch();
wa_check($copy['body']===$entry['body'] && $copy['catalog_revision']===mp_catalog_revision($entry) && $copy['created_by']===null,'canonical catalog content only');
wa_reason('catalog_import',$cases['catalog_import'],'unchanged');
$p->prepare("INSERT INTO scripts(tenant_id,name,body) VALUES(1,?,'local bytes')")->execute([array_column(mp_builtin_script_catalog(),null,'key')['maint_clear_temp']['name']]);
wa_reason('catalog_import',['keys'=>['maint_clear_temp']],'catalog_conflict');
$v2=['name'=>'Verified fix','match_rule'=>'svc_running:Spooler','automation_mode'=>'v2','script'=>$copy['name'],'scope_type'=>'client','scope'=>'North'];
wa_reason('automation_create',$v2,'saved');
wa_reason('automation_rename',['automation'=>'Verified fix','name'=>'Verified print'],'saved');
$p->exec("UPDATE automations SET is_enabled=1 WHERE name='Verified print'");
wa_reason('automation_rename',['automation'=>'Verified print','name'=>'Must stay'],'rename_enabled');
$input=['name'=>'Page test','script_id'=>(int)$copy['id'],'scope_type'=>'client','scope_id'=>10,
    'match_severity'=>'any','match_rule'=>'svc_running:Spooler','automation_mode'=>'v2'];
$created=wa_checked($p,static fn()=>automation_v2_save($input,1));
wa_check($created['ok'] && !$p->inTransaction(),'human v2 wrapper committed its own transaction');
$v2id=(int)$created['id'];
$edit=array_replace($input,['id'=>$v2id,'name'=>'Page rename']);
wa_check(wa_checked($p,static fn()=>automation_save_routed($edit,1))===['ok'=>true,'id'=>$v2id],'human v2 edit keeps its return shape');
$legacyId=(int)$p->query("SELECT id FROM automations WHERE tenant_id=1 AND name='Disk watch'")->fetchColumn();
$legacyEdit=array_replace($edit,['id'=>$legacyId,'name'=>'Disk watch','automation_mode'=>'legacy']);
wa_check(wa_checked($p,static fn()=>automation_save_routed($legacyEdit,1))===['ok'=>true,'id'=>$legacyId],'human legacy edit committed');
wa_check(!wa_checked($p,static fn()=>automation_save_routed(array_replace($legacyEdit,['id'=>$v2id]),1))['ok'],'human editor refuses a downgrade');
$p->beginTransaction();
try {
    $p->exec("UPDATE policies SET description='caller transaction' WHERE id=1");
    foreach ([static fn()=>automation_v2_save($edit,1),static fn()=>automation_save_routed($legacyEdit,1)] as $publicSave) {
        wa_check(wa_checked($p,$publicSave)===['ok'=>false,'error'=>'Save failed.'],'public save refuses a caller transaction');
    }
    $refused=wa_checked($p,static fn()=>mp_catalog_import($p,['skip'=>[]],1,1));
    wa_check($refused===['ok'=>false,'created'=>0,'updated'=>0,'claimed'=>0,'skipped'=>[],'error'=>'Import failed.'],'public catalog refusal shape');
    wa_check($p->inTransaction() && $p->query('SELECT description FROM policies WHERE id=1')->fetchColumn()==='caller transaction','outer work remains pending');
} finally { if ($p->inTransaction()) $p->rollBack(); }
foreach ([static fn()=>automation_v2_save_locked($p,[],1),static fn()=>automation_legacy_edit_locked($p,[],1),
    static fn()=>mp_catalog_import_locked($p,[],1,1)] as $lockedSave) {
    $threw=false; try { wa_checked($p,$lockedSave); } catch (LogicException $e) { $threw=true; }
    wa_check($threw,'inner writer requires an active transaction');
}
foreach (['list_policies','list_schedules','list_automations','list_catalog'] as $key) {
    $result=wa_reason($key,[],'listed');
    wa_check(!str_contains($result['message'],'Foreign') && !str_contains($result['message'],'synthetic body')
        && !str_contains($result['message'],$entry['body']) && count(explode("\n",$result['message']))<=26,'bounded safe list '.$key);
}
wa_reason('builtin_fix_off',$fix,'saved');
$recipe=westy_repair_recipe('svc_running:Spooler');
wa_check(!westy_repair_recipe_enabled($recipe,$p),'tenant override narrows');
$GLOBALS['CONFIG']['westy_repairs']['recipes']['fix_restart_spooler']=false;
wa_reason('builtin_fix_on',$fix,'fix_restricted');
unset($GLOBALS['CONFIG']['westy_repairs']);
wa_reason('builtin_fix_on',$fix,'saved');
wa_check(westy_repair_recipe_enabled($recipe,$p),'clear override restores ceiling');
$audit=$p->query("SELECT * FROM audit_log WHERE action='westy_recipe_override' ORDER BY id DESC LIMIT 1")->fetch();
wa_check($audit['actor_type']==='ai_staff' && $audit['ai_staff_id']===7 && $audit['user_id']===null
    && $audit['on_behalf_of_user_id']===4 && str_ends_with($audit['detail'],'via=westy action=builtin_fix_on asked_by=1'),'Westy audit identity and sponsor');
$ledger=$p->query("SELECT * FROM ai_actions WHERE action='builtin_fix_on'")->fetch();
wa_check($ledger['action_class']==='A2' && $ledger['phase']==='recorded' && $ledger['actor_user_id']===1 && $ledger['client_id']===null,'Westy A2 ledger');
wa_check($p->query("SELECT DISTINCT action_class FROM ai_actions WHERE action='policy_monitor_add'")->fetchAll(PDO::FETCH_COLUMN)===['A1'],'A1 persisted');
wa_checked($p,static fn()=>westy_recipe_override_by_admin($p,1,'maint_clear_temp',true));
$row=$p->query("SELECT * FROM westy_recipe_overrides WHERE catalog_key='maint_clear_temp'")->fetch();
wa_check($row['changed_by_user_id']===1 && $row['changed_by_ai_staff_id']===null
    && $p->query('SELECT actor_type FROM audit_log ORDER BY id DESC LIMIT 1')->fetchColumn()==='user','human override audit and identity');
$p->exec('ALTER TABLE westy_recipe_overrides RENAME COLUMN disabled TO missing');
wa_check(!westy_repair_recipe_enabled($recipe,$p),'installed unreadable override fails closed');
$p->exec('ALTER TABLE westy_recipe_overrides RENAME COLUMN missing TO disabled');

// A pre-catalog copy can be linked without changing its local version or bytes.
$p->prepare('UPDATE scripts SET catalog_key=NULL,catalog_revision=NULL,catalog_imported_at=NULL,version=7 WHERE tenant_id=1 AND id=?')
    ->execute([$copy['id']]);
wa_reason('catalog_import',$cases['catalog_import'],'saved');
$linked = $p->query("SELECT id,body,version,catalog_revision FROM scripts WHERE tenant_id=1 AND catalog_key='fix_restart_spooler'")->fetch();
wa_check($linked['id'] === $copy['id'] && $linked['body'] === $copy['body'] && $linked['version'] === 7
    && $linked['catalog_revision'] === $copy['catalog_revision'], 'claim links the original library copy in place');

$catalogState = static fn() => [
    $p->query('SELECT * FROM scripts ORDER BY id')->fetchAll(),
    $p->query('SELECT COUNT(*) FROM ai_actions')->fetchColumn(),
    $p->query('SELECT COUNT(*) FROM audit_log')->fetchColumn(),
];
$setLibraryCopy = $p->prepare('UPDATE scripts SET body=?,catalog_revision=? WHERE tenant_id=1 AND id=?');
$newEntry = array_column(mp_builtin_script_catalog(), null, 'key')['maint_flush_dns'];
$existing = $p->prepare('SELECT COUNT(*) FROM scripts WHERE tenant_id=1 AND (catalog_key=? OR name=?)');
$existing->execute([$newEntry['key'], $newEntry['name']]);
wa_check($existing->fetchColumn() === 0, 'mixed import includes a script absent from the library');
foreach ([
    'older revision' => [$copy['body'], str_repeat('0', 64), [$entry['key']]],
    'local edit' => ["Local edit\r\n", $copy['catalog_revision'], [$entry['key']]],
    'new and edited scripts' => ["Local edit\r\n", $copy['catalog_revision'], [$newEntry['key'], $entry['key']]],
] as $case => [$body, $revision, $keys]) {
    $setLibraryCopy->execute([$body, $revision, $copy['id']]);
    $before = $catalogState();
    $result = wa_reason('catalog_import', ['keys'=>$keys], 'catalog_conflict');
    wa_check(!$result['changed'] && $result['message'] === 'The library copy of "' . $entry['name']
        . '" differs from the built-in version. Review and update it in Fix library.', "catalog conflict names the script: $case");
    wa_check($catalogState() === $before, "catalog refusal preserves every script and writes no audit or ledger row: $case");
}

require __DIR__.'/westy_admin_action_guard_cases.php';
echo 'PASS ' . $GLOBALS['wa_checks'] . " Westy settings checks\n";
