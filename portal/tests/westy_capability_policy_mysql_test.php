<?php
/** Real policy/queue transactions with the existing synthetic transport and provider fixture. */
declare(strict_types=1);
define('WESTY_POLICY_TEST_BOOTSTRAP',true);
define('WESTY_LEGACY_INTAKE_FIXTURE',true);
require __DIR__.'/westy_alert_queue_mysql_test.php';
require $root.'/lib/westy_automatic_queue.php';
queue_reset();
check(westy_policy_read($p)===null,'absent capability schema preserves legacy policy');
check(!westy_policy_allows($p,'screen_read')&&!westy_policy_allows($p,'computer_use'),'absent policy cannot grant either new desktop capability');
check(!westy_policy_allows($p,'network_topology'),'absent policy storage cannot turn on the opt-in network map');
require_once __DIR__.'/sql_file.php';
mp_test_execute_sql_file($p,mp_test_migration('2026-10-04_westy_tenant_policies.sql'));
check((int)$p->query('SELECT (SELECT COUNT(*) FROM westy_tenant_policies)+(SELECT COUNT(*) FROM westy_automatic_intake)+(SELECT COUNT(*) FROM westy_automatic_queue_origins)')->fetchColumn()===0,'capability migration creates empty tables without application rows');
$stopClause=(string)$p->query("SELECT check_clause FROM information_schema.check_constraints WHERE constraint_schema=DATABASE() AND constraint_name='ck_westy_intake_stopped'")->fetchColumn();
check(preg_replace('/[\s`]+/','',strtolower($stopClause))==='(stoppedin(0,1))','Stop flag only accepts 0 or 1');
$policy=westy_policy_read($p);
// Later opt-in capabilities are disabled on first read and on policies stored before their introduction.
$offByDefault=array_keys(array_filter($policy['capabilities'],static fn(bool $on):bool=>!$on));
check($policy['revision']===0&&$offByDefault===['automatic_updates','computer_restart','component_cleanup','network_topology']&&$policy['capabilities']===westy_policy_defaults()
    &&$policy['dangerous_actions_require_approval'],
    'installed policy enables every supported capability except opt-in updates, computer restarts, component cleanup and the network map, without granting dangerous action approval');
check(!westy_policy_allows($p,'network_topology'),'installed default policy does not send network data to the AI provider');
$p->exec('RENAME TABLE westy_automatic_intake TO hidden_intake');
check(denied(static fn()=>westy_policy_read(db())),'partial policy migration refuses instead of downgrading to legacy authority');
$p->exec('RENAME TABLE hidden_intake TO westy_automatic_intake');
$p->exec("UPDATE users SET westy_permission='ask' WHERE id=1");
check(westy_permission_level($p,1)==='ask','T11 unaudited seeded ask stays ask');
westy_permission_set($p,1,'ask',1);
check(westy_permission_level($p,1)==='ask','explicit personal ask survives enabled defaults');
westy_permission_set($p,1,'auto',1);
check(westy_permission_level($p,3)==='ask','other tenant user cannot receive implicit auto');
check($policy['capabilities']['compact_os']===true,'new policy enables CompactOS');
$explicit=westy_policy_defaults(); $explicit['compact_os']=false;
check(westy_policy_validate($explicit,true)['compact_os']===false,'an explicit CompactOS deny survives');
$legacy=westy_policy_defaults(); unset($legacy['component_cleanup'],$legacy['compact_os']);
check(westy_policy_validate($legacy,true)===westy_policy_defaults(),'a legacy policy keeps component cleanup off and defaults CompactOS on');
unset($legacy['computer_restart']);
check(westy_policy_validate($legacy,true)===westy_policy_defaults(),'a stored policy predating computer restarts keeps the new capability off');
$defaults=westy_policy_defaults();$restricted=$defaults;$restricted['print_repair']=false;
$saved=westy_policy_save($p,1,0,$restricted);
check(!$saved['capabilities']['print_repair']&&$saved['revision']===1,'current admin saves a versioned restriction');
check(denied(static fn()=>westy_policy_save(db(),1,0,westy_policy_defaults())),'stale settings cannot overwrite a newer restriction');
check(denied(static fn()=>westy_policy_save(db(),3,1,westy_policy_defaults())),'cross-tenant administrator cannot save');
$p->exec("UPDATE users SET role='tech' WHERE id=2");
check(denied(static fn()=>westy_policy_save(db(),2,1,westy_policy_defaults())),'technician cannot change workspace restrictions');
westy_policy_save($p,1,1,$defaults);
$p->exec("UPDATE tenants SET slug='8west' WHERE id=1");
$p->exec('ALTER TABLE clients ADD suite_customer_version INT UNSIGNED NOT NULL DEFAULT 1');
$p->exec('CREATE TABLE managed_customer_identity_bindings(tenant_id INT UNSIGNED,suite_customer_id CHAR(36),identity_tenant_slug VARCHAR(63))');
foreach(['managed_customer_outbox','managed_customer_identity_outbox'] as $table){
    $p->exec('CREATE TABLE '.$table.'(tenant_id INT UNSIGNED,suite_customer_id CHAR(36),source_version INT UNSIGNED,status VARCHAR(16),delivered_at DATETIME)');
    $p->prepare('INSERT INTO '.$table." VALUES(1,?,1,'active',UTC_TIMESTAMP())")->execute([$customer]);
}
$p->prepare("INSERT INTO managed_customer_identity_bindings VALUES(1,?,'alpha')")->execute([$customer]);
$GLOBALS['CONFIG']['westy_workflow']['agent_ids']=[];
$GLOBALS['CONFIG']['westy_workflow']['customer_ids']=[];
check(westy_workflow_allowed(westy_workflow_alert($p,100),$p),'current delivered identity admission replaces old pilot allowlists');
$p->exec('UPDATE clients SET suite_customer_version=2 WHERE id=1');
check(!westy_workflow_allowed(westy_workflow_alert($p,100),$p),'stale provisioning receipts cannot authorize the current customer version');
$p->exec('UPDATE clients SET suite_customer_version=1 WHERE id=1');
$p->exec("UPDATE managed_customer_identity_outbox SET status='inactive'");
check(!westy_workflow_allowed(westy_workflow_alert($p,100),$p),'inactive identity receipt refuses admission');
$p->exec("UPDATE managed_customer_identity_outbox SET status='active'");
$p->exec('DELETE FROM alerts WHERE id>1');$p->exec("UPDATE alerts SET status='resolved' WHERE id=1");
$insert=$p->prepare("INSERT INTO alerts(id,agent_id,rule_key,metric_key,instance,severity,status,opened_at,message) VALUES(?,?,?,'cpu','','warning','open',UTC_TIMESTAMP(),'Synthetic alert')");
for($id=200;$id<260;$id++)$insert->execute([$id,3,'unsupported_'.$id]);
for($id=260;$id<320;$id++)$insert->execute([$id,5,'mem']);
$insert->execute([1000,3,'disk_free_gb:E:']);
$lock=diag_lock($p,'queue');check($lock!==null,'fixture holds the real queue mutex');
try{
    $intakeBefore=westy_intake_state($p);$queueBefore=(int)$p->query('SELECT COUNT(*) FROM westy_alert_queues')->fetchColumn();
    foreach(['missing','skipped','disabled','unavailable'] as $setup){
        $GLOBALS['policy_ai_readiness']=['ready'=>false,'status'=>$setup];
        check(westy_automatic_queue_start($p)===null&&westy_intake_state($p)===$intakeBefore,'AI '.$setup.' defers without intake or ticket activity');
    }
    check((int)$p->query('SELECT COUNT(*) FROM westy_alert_queues')->fetchColumn()===$queueBefore,'unconfigured AI cannot create repeated automatic queues');
    unset($GLOBALS['policy_ai_readiness']);
    check(westy_automatic_queue_start($p)===null&&westy_intake_state($p)['after_alert_id']===249,'first bounded page advances through fifty unsupported alerts');
    check(westy_automatic_queue_start($p)===null&&westy_intake_state($p)['after_alert_id']===299,'second bounded page advances through unsupported and unadmitted alerts');
    $GLOBALS['queue_presence_hook']=static function()use($p):void{$state=westy_intake_state($p);westy_intake_update($p,$state['revision'],$state['after_alert_id'],true,1);};
    check(westy_automatic_queue_start($p)===null&&!$p->inTransaction(),'Stop during the bounded readiness scan refuses queue creation and ends the intake transaction');
    $raced=westy_intake_state($p);
    check($raced['stopped']&&$raced['after_alert_id']===299&&westy_queue_active($p)===null,'Stop race preserves its cursor and creates no queue');
    westy_intake_resume($p,1,$raced['revision']);
    $auto=westy_automatic_queue_start($p);
    check($auto!==null&&(int)queue_item($auto)['alert_id']===1000,'later eligible non-C diagnostic reaches the queue after more than fifty unready alerts');
    check(westy_queue_is_automatic($p,$auto['id']),'automatic origin is durable and tenant scoped');
    $origin=$p->query('SELECT * FROM westy_automatic_queue_origins')->fetchAll();
    westy_queue_control($p,$auto['id'],1,'admin','pause');
    $p->beginTransaction();
    try{
        $current=westy_policy_read($p);$blocked=$current['capabilities'];$blocked['alert_automation']=false;
        westy_policy_save($p,1,$current['revision'],$blocked);
        check(denied(static fn()=>westy_queue_control(db(),$auto['id'],1,'admin','resume')),'automatic queue cannot resume after automation is restricted');
    }finally{$p->rollBack();}
    westy_queue_control($p,$auto['id'],1,'admin','resume');
    check($p->query('SELECT * FROM westy_automatic_queue_origins')->fetchAll()===$origin,'pause and authorized resume preserve durable automatic origin');
    tenant_unbind();tenant_bind(2);check(!westy_queue_is_automatic($p,$auto['id']),'other tenant cannot borrow an automatic queue origin');tenant_unbind();tenant_bind(1);
    westy_queue_control($p,$auto['id'],1,'admin','stop');$stopped=westy_intake_state($p);
    check($stopped['stopped'],'Stop durably stops automatic intake');
    westy_queue_tick($p);
    check(westy_queue_active($p)===null&&westy_automatic_queue_start($p)===null,'finished stopped queue cannot silently restart');
    westy_policy_save($p,1,2,$defaults);
    check(westy_intake_state($p)===$stopped,'unrelated settings save preserves Stop and its revision');
    check(denied(static fn()=>westy_intake_resume(db(),2,$stopped['revision'])),'nonadmin cannot resume automatic intake');
    check(denied(static fn()=>westy_intake_resume(db(),3,$stopped['revision'])),'cross-tenant admin cannot resume intake');
    check(denied(static fn()=>westy_intake_resume(db(),1,$stopped['revision']-1)),'stale Resume loses to a newer Stop');
    westy_intake_resume($p,1,$stopped['revision']);
    check(!westy_intake_state($p)['stopped'],'explicit current admin Resume reopens intake');
    for($tick=0;$tick<4;$tick++)check(westy_automatic_queue_start($p)===null,'cursor wrap does not replay stopped alert '.$tick);
    check((int)$p->query('SELECT COUNT(*) FROM westy_alert_queue_items WHERE alert_id=1000')->fetchColumn()===1,'stopped item and its origin remain unchanged');
    $manual=westy_queue_start($p,1,[1000],westy_workflow_uuid());
    $restricted=$defaults;$restricted['alert_automation']=false;westy_policy_save($p,1,3,$restricted);
    check(!westy_automatic_queue_permitted($p,$auto['id']),'revoked alert automation blocks an old automatic queue');
    check(westy_automatic_queue_permitted($p,$manual['id']),'alert automation opt-out leaves explicit manual diagnostics available');
    westy_queue_control($p,$manual['id'],1,'admin','stop');westy_queue_tick($p);
    check(!westy_intake_state($p)['stopped'],'stopping a manual queue does not fabricate an automatic Stop');
}finally{diag_unlock($p,$lock);}
check(westy_diag_probe_gate('yolo','mutating')==='prompt'&&westy_diag_probe_gate('yolo','unknown')==='prompt','legacy mode cannot bypass exact approval');
check(!westy_automatic_rule_supported('disk_free_gb:E:;Remove-Item')&&westy_automatic_rule_supported('disk_free_gb:E:'),'supported non-C diagnostic is a rule, never injected cleanup code');
$GLOBALS['CONFIG']['westy_repairs']['enabled']=true;$remote='working';
foreach(mp_builtin_script_catalog() as $entry)if($entry['key']==='sec_defender_update_sigs')$defender=$entry;
$p->prepare('INSERT INTO scripts(id,tenant_id,name,description,language,platform,body,risk_level,review_required,catalog_key,catalog_revision,catalog_imported_at) VALUES(2,1,?,?,?,?,?,?,0,?,?,UTC_TIMESTAMP())')
    ->execute([$defender['name'],$defender['description'],$defender['language'],$defender['language'],$defender['body'],$defender['risk_level'],$defender['key'],mp_catalog_revision($defender)]);
$p->exec("INSERT INTO automations VALUES(2,1,'Synthetic signatures',2,1,'device',3,'av_signature_age_days:Microsoft Defender Antivirus','critical',720,1)");
$profile=self_healing_v2_profile_bind(2,mp_catalog_self_heal_profile('sec_defender_update_sigs'),'av_signature_age_days:Microsoft Defender Antivirus');
$p->beginTransaction();self_healing_v2_policy_save($p,2,$profile['policy']);$p->commit();approve('script',2);approve('automation',2);
$p->exec("INSERT INTO alerts(id,agent_id,rule_key,metric_key,instance,severity,status,opened_at,message) VALUES(2000,3,'av_signature_age_days:Microsoft Defender Antivirus','av_signature_age_days','Microsoft Defender Antivirus','critical','open',UTC_TIMESTAMP(),'Synthetic stale signatures')");
$p->exec("INSERT INTO policies VALUES(2,1,'{\"thresholds\":{\"av_signature_age_days:Microsoft Defender Antivirus\":{\"critical\":7,\"op\":\"gt\",\"clear_min\":3}}}')");
$p->exec("INSERT INTO policy_assignments VALUES(2,1,2,'device',3,100,1)");
$q=westy_queue_start($p,1,[2000],westy_workflow_uuid());westy_queue_tick($p);$i=queue_item($q);
check(westy_queue_recipe_automatic($p,$i,2,$defender['body']),'exact reviewed signature refresh is eligible for automatic execution');
check(!westy_queue_recipe_automatic($p,array_replace($i,['rule_key'=>'svc_running:Spooler']),2,$defender['body']),'different symptom cannot borrow automatic signature authority');
check(!westy_queue_recipe_automatic($p,$i,2,$defender['body']."\nRemove-Item C:\\example"),'appended mutating code cannot borrow the reviewed recipe');
$beforeJobs=(int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn();
foreach(['needs_human','human_owned'] as $ownership){
    $remote=$ownership;
    $refused=automation_dispatch_candidate(2,westy_workflow_alert($p,2000));
    check(empty($refused['ok'])&&(int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===$beforeJobs,
        'current reviewed material cannot reserve a global automation while the case is '.$ownership);
    $p->exec("UPDATE westy_alert_workflows SET remote_state='working',pending_payload=NULL,attempts=0");
}
$remote='working';
westy_repair_step($p,westy_diag_session_get($p,1,(int)$i['session_id']));
check((int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===$beforeJobs+1&&(int)$p->query('SELECT COUNT(*) FROM westy_queue_approvals')->fetchColumn()===0,'approved exact low-risk recipe enters the durable dispatcher without a redundant per-action prompt');
$job=(int)$p->query('SELECT id FROM jobs ORDER BY id DESC LIMIT 1')->fetchColumn();
foreach(['needs_human','human_owned'] as $ownership){
    $remote=$ownership;$p->beginTransaction();
    try{check(!repair_execution_claim($p,$job,3),'current reviewed material cannot deliver while the case is '.$ownership);}
    finally{$p->rollBack();}
}
$remote='working';
$p->beginTransaction();check(repair_execution_claim($p,$job,3),'exact approved low-risk recipe passes the actual delivery authority');$p->rollBack();
$current=westy_policy_read($p);$revoke=$current['capabilities'];$revoke['low_risk_actions']=false;
westy_policy_save($p,1,$current['revision'],$revoke);
$p->beginTransaction();check(!repair_execution_claim($p,$job,3),'low-risk restriction applied after reservation blocks actual delivery');$p->commit();

// The system temp cleanup requires the existing exact queue approval for this case.
$p->exec('DELETE FROM westy_automatic_queue_origins');
queue_reset();$current=westy_policy_read($p);westy_policy_save($p,1,$current['revision'],$defaults);
$GLOBALS['CONFIG']['westy_repairs']['enabled']=true;
foreach(mp_builtin_script_catalog() as $entry)if($entry['key']==='maint_clear_temp')$temp=$entry;
$p->prepare('INSERT INTO scripts(id,tenant_id,name,description,language,platform,body,risk_level,review_required,catalog_key,catalog_revision,catalog_imported_at) VALUES(3,1,?,?,?,?,?,?,1,?,?,UTC_TIMESTAMP())')
    ->execute([$temp['name'],$temp['description'],$temp['language'],$temp['language'],$temp['body'],$temp['risk_level'],$temp['key'],mp_catalog_revision($temp)]);
$tempProfile=mp_catalog_self_heal_profile('maint_clear_temp');
$p->prepare("INSERT INTO automations VALUES(3,1,'Synthetic current system temp cleanup',3,1,'device',3,'disk_pct:C:','critical',?,?)")
    ->execute([$tempProfile['cooldown_min'],$tempProfile['max_per_day']]);
$profile=self_healing_v2_profile_bind(3,$tempProfile,'disk_pct:C:');
$p->beginTransaction();self_healing_v2_policy_save($p,3,$profile['policy']);$p->commit();approve('script',3);approve('automation',3);
$p->exec("INSERT INTO alerts(id,agent_id,rule_key,metric_key,instance,severity,status,opened_at,message) VALUES(2001,3,'disk_pct:C:','disk_pct','C:','critical','open',UTC_TIMESTAMP(),'Synthetic disk pressure')");
$p->exec("INSERT INTO policies VALUES(3,1,'{\"thresholds\":{\"disk_pct:C:\":{\"critical\":85,\"op\":\"gt\",\"clear_min\":3}}}')");
$p->exec("INSERT INTO policy_assignments VALUES(3,1,3,'device',3,100,1)");
$q=westy_queue_start($p,1,[2001],westy_workflow_uuid());westy_queue_tick($p);$i=queue_item($q);
repair_fixture_allow_temp_dispatch($p,3,['id'=>2001,'agent_id'=>3],(int)$i['session_id']);
check(westy_repair_recipe_enabled(westy_repair_recipe('disk_pct:C:'),$p),'installed supported cleanup policy admits the current catalog option');
$GLOBALS['CONFIG']['westy_repairs']['recipes']['maint_clear_temp']=false;
check(westy_repair_choices($p,westy_workflow_for_session($p,(int)$i['session_id']))===[],'explicit cleanup restriction remains authoritative');
unset($GLOBALS['CONFIG']['westy_repairs']['recipes']);
$p->beginTransaction();
try{
    $p->exec("UPDATE scripts SET catalog_revision='f66a39c2b5399f0800aaf34e48ec19a3cbef869e480b0575f23576e3a4788e8f' WHERE id=3");
    check(westy_repair_choices($p,westy_workflow_for_session($p,(int)$i['session_id']))===[],'old recursive cleanup revision cannot enter reviewed current choices');
}finally{$p->rollBack();}
$beforeJobs=(int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn();
westy_repair_step($p,westy_diag_session_get($p,1,(int)$i['session_id']));
$approval=$p->query("SELECT * FROM westy_queue_approvals WHERE kind='recipe' ORDER BY id DESC LIMIT 1")->fetch();
check($approval&&$approval['status']==='pending'&&$approval['script']===$temp['body']
    &&(int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===$beforeJobs,'current cleanup presents exact material without dispatching on preview');
check(!westy_queue_recipe_automatic($p,$i,3,$temp['body']),'cleanup cannot borrow automatic Defender approval');
westy_queue_decide($p,$q['id'],1,'admin',(int)$approval['id'],$approval['script_sha256'],true);
check((int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===$beforeJobs,'exact cleanup approval itself creates no endpoint job');
westy_queue_approval_step($p,$i);
$job=(int)$p->query('SELECT id FROM jobs ORDER BY id DESC LIMIT 1')->fetchColumn();
$repairWorkflow=westy_workflow_for_session($p,(int)$i['session_id']);
$queuedHistory=static fn():array=>[
    $p->query('SELECT * FROM jobs WHERE id='.(int)$job)->fetch(),
    $p->query('SELECT * FROM repair_executions WHERE job_id='.(int)$job)->fetch(),
    $p->query('SELECT * FROM westy_queue_approvals WHERE job_id='.(int)$job)->fetch(),
];
$queuedBefore=$queuedHistory();
check($queuedBefore[0]['status']==='queued'&&$queuedBefore[0]['picked_at']===null
    &&$queuedBefore[1]['delivered_at']===null&&$queuedBefore[1]['expires_at']>gmdate('Y-m-d H:i:s')
    &&$queuedBefore[2]['status']==='consumed','cleanup reproduction has an approved consumed action and an unexpired undelivered own lease');
$p->beginTransaction();
try{
    foreach([1,2] as $tick){
        $revalidated=westy_repair_reconcile($p,$repairWorkflow);
        check($revalidated['state']==='dispatched'&&$revalidated['reason']==='none',
            'consumed cleanup approval retains exact job authority before pickup on reconciliation '.$tick);
    }
    check($queuedHistory()===$queuedBefore,'repair reconciliation preserves the queued job, receipt and consumed approval byte for byte');
    check(westy_diag_session_get($p,1,(int)$i['session_id'])['status']==='active'
        &&(int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===$beforeJobs+1,
        'queued cleanup monitoring keeps the case active without creating a second job');
    check(repair_execution_claim($p,$job,3),'revalidated cleanup retains its own lease and still passes actual delivery checks');
}finally{$p->rollBack();}

// Revalidation supplies identity; it does not waive consumed approval, material,
// case, sponsor, tenant or Stop checks. Each inverse restores the original job.
$repairAuthorityChanges=[
    'missing consumed job'=>static fn()=>$p->exec('UPDATE westy_queue_approvals SET job_id=NULL WHERE job_id='.(int)$job),
    'different session'=>static fn()=>$p->exec('UPDATE repair_executions SET session_id=session_id+100000 WHERE job_id='.(int)$job),
    'different automation'=>static fn()=>$p->exec('UPDATE repair_executions SET subject_id=1 WHERE job_id='.(int)$job),
    'changed material'=>static fn()=>$p->exec("UPDATE jobs SET payload=CONCAT(payload,' changed') WHERE id=".(int)$job),
    'disabled recipe'=>static fn()=>$p->exec('UPDATE automations SET is_enabled=0 WHERE id=3'),
    'expired approval'=>static fn()=>$p->exec('UPDATE westy_queue_approvals SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 SECOND WHERE job_id='.(int)$job),
    'denied action'=>static fn()=>$p->exec("UPDATE westy_queue_approvals SET status='denied' WHERE job_id=".(int)$job),
    'inactive sponsor'=>static fn()=>$p->exec('UPDATE users SET is_active=0 WHERE id=1'),
    'other tenant'=>static fn()=>$p->exec('UPDATE agents SET tenant_id=2 WHERE id=3'),
    'human-owned current case'=>static function()use(&$remote):void{$remote='human_owned';},
    'Stop'=>static fn()=>westy_queue_control($p,$q['id'],1,'admin','stop'),
];
foreach($repairAuthorityChanges as $name=>$change){
    $p->beginTransaction();
    try{
        $change();
        $revalidated=westy_repair_reconcile($p,$repairWorkflow);
        check($revalidated['state']==='failed'&&$revalidated['reason']==='authority_or_ownership_changed',
            $name.' still refuses cleanup revalidation');
        check($p->query('SELECT delivered_at FROM repair_executions WHERE job_id='.(int)$job)->fetchColumn()===null,
            $name.' cannot deliver or replay the cleanup');
    }finally{$p->rollBack();$remote='working';}
}
check($queuedHistory()===$queuedBefore,'all authority inverses preserve the original queued evidence after fixture rollback');
$p->beginTransaction();check(repair_execution_claim($p,$job,3),'current cleanup with exact action approval passes actual delivery authority');$p->rollBack();
$current=westy_policy_read($p);$restricted=$current['capabilities'];$restricted['temporary_cleanup']=false;
westy_policy_save($p,1,$current['revision'],$restricted);
$p->beginTransaction();check(!repair_execution_claim($p,$job,3),'cleanup restriction after approval blocks delivery');$p->rollBack();

// Case authority follows the real origin. Separate queue and real execution
// ownership remain exclusive; unrelated saved case history is never replayed.
$originFixture=static function(bool $sameOrigin,string $ownership='human_owned',bool $pending=true)use($p):array{
    global $remote;
    $p->exec('DELETE FROM westy_automatic_queue_origins');$p->exec('DELETE FROM westy_automatic_intake');queue_reset();
    $policy=westy_policy_read($p);westy_policy_save($p,1,$policy['revision'],westy_policy_defaults());
    $p->exec("INSERT INTO alerts(id,agent_id,rule_key,metric_key,instance,severity,status,opened_at,message) VALUES(2000,3,'av_signature_age_days:Microsoft Defender Antivirus','av_signature_age_days','Microsoft Defender Antivirus','critical','open',UTC_TIMESTAMP(),'Synthetic independent signatures')");
    $sid=westy_diag_session_create($p,1,1,3,'Synthetic historical case','auto');
    mp_active_tenant_write($p,1,static function()use($p,$sid,$sameOrigin):void{westy_workflow_attach($p,$sid,westy_workflow_alert($p,$sameOrigin?2000:100));});
    westy_diag_session_close($p,1,$sid,'error',null);
    $p->prepare('UPDATE westy_alert_workflows SET remote_state=?,remote_version=2,ticket_id=10,ticket_url=?,pending_payload=NULL WHERE session_id=?')
        ->execute([$ownership,'https://safeharbor.8westit.com/ticket.php?id=10',$sid]);
    if(!$sameOrigin&&$pending){
        $w=westy_workflow_for_session($p,$sid);
        $body=json_encode(westy_workflow_payload($w,'progress','Synthetic frozen historical message.'),JSON_THROW_ON_ERROR);
        $p->prepare('UPDATE westy_alert_workflows SET pending_payload=? WHERE session_id=?')->execute([$body,$sid]);
    }
    $remote=$ownership;return westy_workflow_for_session($p,$sid);
};
foreach(['needs_human','human_owned'] as $owner){
    $w=$originFixture(true,$owner);
    $r=automation_dispatch_candidate(2,westy_workflow_alert($p,2000));
    check(empty($r['ok'])&&westy_queue_active($p)===null&&(int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===0,
        'same-origin '.$owner.' prevents real reservation with no queue or execution-lease confounder');
}
$w=$originFixture(false);
$r=automation_dispatch_candidate(2,westy_workflow_alert($p,2000));
check(!empty($r['ok'])&&$r['reason']==='fired','unrelated human-owned historical case permits a newly approved independent origin');
$job=(int)$r['job_id'];$run=(int)$r['run_id'];
$p->beginTransaction();check(repair_execution_claim($p,$job,3),'independent origin passes actual delivery despite unrelated historical case');$p->rollBack();
check(westy_workflow_for_session($p,(int)$w['session_id'])===$w,'independent reservation and claim do not send or rewrite unrelated frozen case events');
foreach(['missing','ambiguous','foreign','wrong_agent'] as $fault){
    $p->beginTransaction();
    try{
        if($fault==='missing')$p->exec('UPDATE automation_runs SET job_id=NULL WHERE id='.$run);
        if($fault==='ambiguous')$p->exec('INSERT INTO automation_runs(automation_id,alert_id,agent_id,job_id) VALUES(3,103,3,'.$job.')');
        if($fault==='foreign'){
            $p->exec("INSERT INTO automations VALUES(99,2,'Synthetic foreign origin',2,1,'device',3,'av_signature_age_days:Microsoft Defender Antivirus','critical',720,1)");
            $p->exec('UPDATE automation_runs SET automation_id=99 WHERE id='.$run);
        }
        if($fault==='wrong_agent')$p->exec('UPDATE automation_runs SET agent_id=1 WHERE id='.$run);
        check(!repair_execution_claim($p,$job,3),$fault.' durable automation origin cannot deliver or borrow another case');
    }finally{$p->rollBack();}
}
foreach(['active_queue','unknown_lease'] as $barrier){
    $w=$originFixture(false,'human_owned',$barrier!=='active_queue');$held=null;
    if($barrier==='active_queue')$q=westy_queue_start($p,1,[103],westy_workflow_uuid());
    else{
        $held=mp_job_insert($p,3,1,'powershell','Synthetic existing exclusive execution');
        $p->beginTransaction();check(repair_execution_claim($p,$held,3),'lease fixture records a real delivered execution');$p->commit();
        $p->exec("UPDATE jobs SET status='expired' WHERE id=".$held);
        $heldBefore=$p->query('SELECT * FROM jobs WHERE id='.$held)->fetch();
        $leaseBefore=$p->query('SELECT * FROM repair_executions WHERE job_id='.$held)->fetch();
    }
    $count=(int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn();
    $r=automation_dispatch_candidate(2,westy_workflow_alert($p,2000));
    check(empty($r['ok'])&&(int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===$count,$barrier.' still prevents independent automation reservation');
    check(westy_workflow_for_session($p,(int)$w['session_id'])===$w,$barrier.' does not rewrite unrelated historical case');
    if($held!==null)check($p->query('SELECT * FROM jobs WHERE id='.$held)->fetch()===$heldBefore&&$p->query('SELECT * FROM repair_executions WHERE job_id='.$held)->fetch()===$leaseBefore,
        'unknown delivered execution remains byte-identical and exclusive');
}
foreach(['missing','foreign','wrong_agent','already_bound'] as $fault){
    $w=$originFixture(false);
    $r=automation_approval_guarded('automation',2,static function(array $ctx)use($fault):array{
        $pdo=$ctx['pdo'];$run=null;
        if($fault!=='missing'){
            if($fault==='foreign')$pdo->exec("INSERT INTO automations VALUES(99,2,'Synthetic foreign reservation',2,1,'device',3,'av_signature_age_days:Microsoft Defender Antivirus','critical',720,1)");
            $pdo->prepare('INSERT INTO automation_runs(automation_id,alert_id,agent_id,job_id) VALUES(?,?,?,?)')
                ->execute([$fault==='foreign'?99:2,2000,$fault==='wrong_agent'?1:3,$fault==='already_bound'?999999:null]);
            $run=(int)$pdo->lastInsertId();
        }
        return mp_enqueue_locked_script($pdo,$ctx['script'],3,['kind'=>'automation','subject_id'=>2,'automation_run_id'=>$run,
            'fingerprint'=>mp_locked_fingerprint('automation',$ctx['subject'],$ctx['script'])]);
    },true);
    check(empty($r['ok'])&&(int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn()===0
        &&(int)$p->query('SELECT COUNT(*) FROM automation_runs')->fetchColumn()===0,$fault.' reservation origin refuses and rolls back its job/run');
}
$w=$originFixture(false);$p->exec('UPDATE script_schedules SET scope_id=3 WHERE id=1');approve('schedule',1);
$scheduled=automation_approval_guarded('schedule',1,static function(array $ctx):array{
    return mp_enqueue_locked_script($ctx['pdo'],$ctx['script'],3,['kind'=>'schedule','subject_id'=>1,
        'fingerprint'=>mp_locked_fingerprint('schedule',$ctx['subject'],$ctx['script'])]);
},true);
check(!empty($scheduled['ok']),'a schedule with no origin case does not invent a historical case veto');
$p->beginTransaction();check(repair_execution_claim($p,(int)$scheduled['job_id'],3),'no-origin scheduled execution passes its real delivery authority');$p->rollBack();
check(westy_workflow_for_session($p,(int)$w['session_id'])===$w,'schedule leaves unrelated frozen case history untouched');

// A temporary admission failure has no session or command to replay. Once the
// condition clears, append fresh automatic work while retaining the full past.
$resetContinuation=static function()use($p,$defaults):void{
    $p->exec('DELETE FROM westy_automatic_queue_origins');
    $p->exec('DELETE FROM westy_automatic_intake');
    queue_reset();
    $current=westy_policy_read($p);westy_policy_save($p,1,$current['revision'],$defaults);
    $p->exec("UPDATE alerts SET status='resolved' WHERE id<>100");
};
$scanContinuation=static function()use($p):?array{
    $state=westy_intake_state($p);westy_intake_update($p,$state['revision'],0,$state['stopped']);
    return westy_automatic_queue_start($p);
};
$defer=static function(string $reason,bool $automatic=true)use($p,$resetContinuation):array{
    $resetContinuation();
    $q=$automatic?westy_automatic_queue_start($p):westy_queue_start($p,1,[100],westy_workflow_uuid());
    check($q!==null,'synthetic candidate admitted before '.$reason);
    $job=null;
    if($reason==='device_busy'){
        $job=mp_job_insert($p,3,1,'powershell','Synthetic independently running command');
        $p->exec("UPDATE jobs SET status='running',picked_at=UTC_TIMESTAMP() WHERE id=".$job);
    }else $GLOBALS['queue_online']=false;
    westy_queue_tick($p);westy_queue_tick($p);$GLOBALS['queue_online']=true;
    $item=queue_item($q);
    check($item['status']==='deferred'&&$item['reason']===$reason&&$item['session_id']===null
        &&$item['started_at']===null&&$item['finished_at']!==null,'real queue defers before starting for '.$reason);
    check(westy_queue_get($p,$q['id'])['status']==='completed','deferred queue finishes normally');
    return [$q,$item,$job];
};
$history=static function(array $q)use($p):array{
    return [westy_queue_get($p,$q['id']),queue_item($q),
        tenant_query($p,'SELECT * FROM westy_automatic_queue_origins WHERE tenant_id=? AND queue_id=?',[1,$q['id']])->fetch()];
};
$lock=diag_lock($p,'queue');check($lock!==null,'continuation fixture holds the real queue mutex');
try{
    [$previous,$item,$busy]=$defer('device_busy');$before=$history($previous);
    $p->exec("UPDATE jobs SET status='expired' WHERE id=".$busy);
    $unknown=$p->query('SELECT * FROM jobs WHERE id='.$busy)->fetch();
    for($tick=0;$tick<2;$tick++)check($scanContinuation()===null,'unresolved delivered execution still fences continuation '.$tick);
    check($p->query('SELECT * FROM jobs WHERE id='.$busy)->fetch()===$unknown&&$history($previous)===$before,
        'eligibility does not clear, settle or rewrite uncertain execution or deferred history');
    queue_finish_job($busy); // Independent synthetic completion, never a continuation side effect.
    $settled=$p->query('SELECT * FROM jobs WHERE id='.$busy)->fetch();
    $next=$scanContinuation();$nextItem=$next?queue_item($next):null;
    check($next!==null&&$next['id']!==$previous['id']&&(int)$nextItem['id']>(int)$item['id']
        &&$nextItem['session_id']===null,'cleared busy condition appends a fresh queue and unstarted item');
    check($history($previous)===$before&&$p->query('SELECT * FROM jobs WHERE id='.$busy)->fetch()===$settled,
        'fresh admission preserves every predecessor field and the independent result');
    $audit=$p->prepare("SELECT detail FROM audit_log WHERE tenant_id=? AND action='westy_queue_continued' ORDER BY id DESC LIMIT 1");$audit->execute([1]);$detail=$audit->fetchColumn();
    check($detail==='queue='.$next['id'].' alert=100 previous_item='.$item['id'].' item='.$nextItem['id'],
        'attributable continuation audit links the original and fresh identities');
    check(westy_automatic_queue_start($p)===null&&(int)$p->query('SELECT COUNT(*) FROM westy_alert_queue_items')->fetchColumn()===2,
        'repeated intake cannot duplicate the active continuation');
    westy_queue_tick($p);$started=queue_item($next);
    check($started['status']==='active'&&$started['session_id']!==null&&$history($previous)===$before,
        'fresh session starts only through the ordinary queue driver');

    [$previous,$item]=$defer('device_offline');$before=$history($previous);
    $p->exec("UPDATE agents SET last_seen_at=UTC_TIMESTAMP()-INTERVAL 1 HOUR WHERE id=3");
    check($scanContinuation()===null,'continued offline condition creates no fresh work');
    $p->exec('UPDATE agents SET last_seen_at=UTC_TIMESTAMP() WHERE id=3');
    $next=$scanContinuation();
    check($next!==null&&$next['id']!==$previous['id']&&$history($previous)===$before,'fresh heartbeat and presence permit a new offline continuation');

    foreach(['manual','human','stopped_item','stopped_queue','started','unfinished','binding','rule','workflow','older_manual'] as $barrier){
        [$previous,$item]=$defer('device_offline',$barrier!=='manual'&&$barrier!=='older_manual');
        if($barrier==='human')$p->exec("UPDATE westy_alert_queue_items SET status='needs_human',reason='needs_human'");
        if($barrier==='stopped_item')$p->exec("UPDATE westy_alert_queue_items SET reason='stopped'");
        if($barrier==='stopped_queue')$p->exec("UPDATE westy_alert_queues SET status='stopped',reason='stopped'");
        if($barrier==='started')$p->exec('UPDATE westy_alert_queue_items SET started_at=UTC_TIMESTAMP()');
        if($barrier==='unfinished')$p->exec('UPDATE westy_alert_queue_items SET finished_at=NULL');
        if($barrier==='binding')$p->exec('UPDATE westy_alert_queue_items SET client_id=2');
        if($barrier==='rule')$p->exec("UPDATE westy_alert_queue_items SET rule_key='cpu'");
        if($barrier==='workflow'){
            $sid=westy_diag_session_create($p,1,1,3,'Synthetic prior human investigation','auto');
            westy_workflow_attach($p,$sid,westy_workflow_alert($p,100));
            westy_diag_session_close($p,1,$sid,'done',null);
            $p->exec("UPDATE westy_alert_workflows SET remote_state='needs_human',pending_payload=NULL");
        }
        if($barrier==='older_manual'){
            $newer=westy_queue_start($p,1,[100],westy_workflow_uuid());
            tenant_query($p,'INSERT INTO westy_automatic_queue_origins(tenant_id,queue_id,policy_revision,created_at) VALUES(?,?,?,UTC_TIMESTAMP())',[1,$newer['id'],westy_policy_read($p)['revision']]);
            $GLOBALS['queue_online']=false;westy_queue_tick($p);westy_queue_tick($p);$GLOBALS['queue_online']=true;
        }
        $before=$history($previous);$count=(int)$p->query('SELECT COUNT(*) FROM westy_alert_queue_items')->fetchColumn();
        check($scanContinuation()===null&&$history($previous)===$before
            &&(int)$p->query('SELECT COUNT(*) FROM westy_alert_queue_items')->fetchColumn()===$count,
            $barrier.' history cannot be silently reclaimed or overwritten');
    }
    foreach(['stop','policy','rebind','tenant','sponsor'] as $race){
        [$previous]=$defer('device_offline');$before=$history($previous);
        $GLOBALS['queue_presence_hook']=static function()use($other,$race):void{
            if($race==='stop'){$state=westy_intake_state($other);westy_intake_update($other,$state['revision'],$state['after_alert_id'],true,1);}
            if($race==='policy'){$current=westy_policy_read($other);$caps=$current['capabilities'];$caps['alert_automation']=false;westy_policy_save($other,1,$current['revision'],$caps);}
            if($race==='rebind')$other->exec('UPDATE agents SET client_id=2 WHERE id=3');
            if($race==='tenant')$other->exec('UPDATE agents SET tenant_id=2 WHERE id=3');
            if($race==='sponsor')$other->exec('UPDATE users SET is_active=0 WHERE tenant_id=1');
        };
        check($scanContinuation()===null&&$history($previous)===$before
            &&(int)$p->query('SELECT COUNT(*) FROM westy_alert_queue_items')->fetchColumn()===1,
            $race.' during presence scan defeats stale continuation');
    }
    [$previous]=$defer('device_offline');$before=$history($previous);
    foreach(['desktop_interactive_sessions_v1.sql','endpoint_shell_v1.sql','endpoint_terminal_v2.sql'] as $migration)
        mp_test_execute_sql_file($p,mp_test_migration($migration));
    s3_fixture_shell($p);
    $action=str_repeat('a',32);$scope=['tenant_id'=>1,'client_id'=>1,'subject'=>'synthetic-customer'];
    $native=$p->prepare("INSERT INTO endpoint_shell_actions(action_id,tenant_id,client_id,agent_id,session_id,subject,actor_scope_json,
        conversation_id,run_id,origin_channel,request_key,request_hash,script_sha256,mode,effect,state,created_at,expires_at,finished_at)
        VALUES(?,1,1,3,?,?,?, ?,?,'portal',?,?,?,'inspect','Synthetic historical inspection','unknown',UTC_TIMESTAMP(),UTC_TIMESTAMP()-INTERVAL 1 HOUR,UTC_TIMESTAMP())");
    $native->execute([$action,str_repeat('b',32),$scope['subject'],json_encode($scope),str_repeat('c',32),str_repeat('d',32),str_repeat('e',32),str_repeat('f',64),str_repeat('1',64)]);
    $nativeBefore=$p->query('SELECT * FROM endpoint_shell_actions')->fetch();
    check(endpoint_execution_guard_allows($p,$scope),'missing customer execution preference remains Allow');
    $next=$scanContinuation();
    check($next!==null&&$history($previous)===$before&&$p->query('SELECT * FROM endpoint_shell_actions')->fetch()===$nativeBefore,
        'historical UNKNOWN inspection does not become a blanket continuation guard or lose evidence');
    // Distinct authenticated customer requests keep their existing Allow/Deny
    // behavior. Automatic staff intake cannot borrow that customer identity.
    $p->exec("UPDATE endpoint_shell_actions SET mode='script'");
    $p->beginTransaction();
    try{repair_execution_assert_idle($p,3,false,null,null,$scope);check(true,'customer default-Allow admits independent work while UNKNOWN history remains');}
    finally{$p->rollBack();}
    $p->prepare('INSERT INTO endpoint_shell_preferences(tenant_id,client_id,subject,tool_restrictions_json,updated_at) VALUES(1,1,?,?,UTC_TIMESTAMP())')
        ->execute([$scope['subject'],'{"execution_guard":"deny"}']);
    $p->beginTransaction();
    try{check(denied(static fn()=>repair_execution_assert_idle(db(),3,false,null,null,$scope)),'explicit customer Deny retains the existing unresolved guard');}
    finally{$p->rollBack();}
    $p->exec('DELETE FROM endpoint_shell_actions');$p->exec('DELETE FROM endpoint_shell_preferences');
    [$previous]=$defer('device_offline');$before=$history($previous);
    $native->execute([$action,str_repeat('b',32),$scope['subject'],json_encode($scope),str_repeat('c',32),str_repeat('d',32),str_repeat('e',32),str_repeat('f',64),str_repeat('1',64)]);
    $p->exec("UPDATE endpoint_shell_actions SET state='running',mode='script',started_at=UTC_TIMESTAMP(),finished_at=NULL,expires_at=UTC_TIMESTAMP()+INTERVAL 5 MINUTE");
    $held=$p->query('SELECT * FROM endpoint_shell_actions')->fetch();
    check($scanContinuation()===null&&$history($previous)===$before&&$p->query('SELECT * FROM endpoint_shell_actions')->fetch()===$held,
        'actual unexpired native execution ownership blocks intake without expiring or rewriting the old action');
    $p->exec('UPDATE endpoint_shell_actions SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 HOUR');
    $held=$p->query('SELECT * FROM endpoint_shell_actions')->fetch();
    check($scanContinuation()!==null&&$history($previous)===$before&&$p->query('SELECT * FROM endpoint_shell_actions')->fetch()===$held,
        'actual automatic continuation admits expired native history under default staff Allow without rewriting it');
    $p->exec('ALTER TABLE users ADD COLUMN suite_subject VARCHAR(64) NULL');
    $p->exec("UPDATE users SET suite_subject='synthetic-staff' WHERE id=1");
    foreach(['missing','unset','allow','deny'] as $guard){
        $p->exec('DELETE FROM endpoint_shell_actions');$p->exec('DELETE FROM endpoint_shell_preferences');
        [$previous]=$defer('device_offline');$before=$history($previous);
        $native->execute([$action,str_repeat('b',32),$scope['subject'],json_encode($scope),str_repeat('c',32),str_repeat('d',32),str_repeat('e',32),str_repeat('f',64),str_repeat('1',64)]);
        $p->exec("UPDATE endpoint_shell_actions SET mode='script'");
        $held=$p->query('SELECT * FROM endpoint_shell_actions')->fetch();
        // The customer's explicit Deny must not substitute for the actual staff preference.
        $p->prepare('INSERT INTO endpoint_shell_preferences(tenant_id,client_id,subject,tool_restrictions_json,updated_at) VALUES(1,1,?,?,UTC_TIMESTAMP())')
            ->execute([$scope['subject'],'{"execution_guard":"deny"}']);
        if($guard!=='missing')$p->prepare("INSERT INTO endpoint_shell_preferences(tenant_id,client_id,subject,tool_restrictions_json,updated_at) VALUES(1,1,'synthetic-staff',?,UTC_TIMESTAMP())")
            ->execute([$guard==='unset'?'{}':json_encode(['execution_guard'=>$guard])]);
        $next=$scanContinuation();
        check(($next===null)===($guard==='deny'),'automatic continuation honors current staff '.$guard.' despite separate customer Deny');
        check($history($previous)===$before&&$p->query('SELECT * FROM endpoint_shell_actions')->fetch()===$held,
            'automatic continuation preserves predecessor and unknown bytes for staff '.$guard);
    }
}finally{diag_unlock($p,$lock);}

// Retain a failed repair with an accepted human handoff and a job that expired
// before pickup. Only queue disposition changes; neither evidence nor retry
// authority is manufactured. The existing native schema is now installed too.
$p->exec('DELETE FROM endpoint_shell_actions');$p->exec('DELETE FROM endpoint_shell_preferences');
$p->exec('UPDATE users SET suite_subject=NULL WHERE id=1');
$resetContinuation();$GLOBALS['CONFIG']['westy_repairs']['enabled']=true;
$p->exec("INSERT INTO alerts(id,agent_id,rule_key,metric_key,instance,severity,status,opened_at,message) VALUES(2001,3,'disk_pct:C:','disk_pct','C:','critical','open',UTC_TIMESTAMP(),'Synthetic retained disk pressure')");
$q=westy_queue_start($p,1,[2001],westy_workflow_uuid());westy_queue_tick($p);$i=queue_item($q);
repair_fixture_allow_temp_dispatch($p,3,['id'=>2001,'agent_id'=>3],(int)$i['session_id']);
westy_repair_step($p,westy_diag_session_get($p,1,(int)$i['session_id']));
$approval=$p->query("SELECT * FROM westy_queue_approvals WHERE kind='recipe' ORDER BY id DESC LIMIT 1")->fetch();
check($approval&&$approval['status']==='pending','terminal repair fixture uses a real current cleanup proposal');
westy_queue_decide($p,$q['id'],1,'admin',(int)$approval['id'],$approval['script_sha256'],true);
westy_queue_approval_step($p,$i);
$job=(int)$p->query('SELECT id FROM jobs ORDER BY id DESC LIMIT 1')->fetchColumn();
$w=westy_workflow_for_session($p,(int)$i['session_id']);
$p->exec("UPDATE westy_repair_attempts SET state='failed',reason='authority_or_ownership_changed'");
westy_diag_session_close($p,1,(int)$i['session_id'],'error',null);
westy_workflow_enqueue($p,$w,'escalate','Synthetic retained failure handoff.');
westy_workflow_deliver($p,(int)$i['session_id']);
$p->exec("UPDATE jobs SET status='expired',picked_at=NULL,finished_at=UTC_TIMESTAMP()-INTERVAL 1 MINUTE WHERE id=".$job);
$p->exec('UPDATE repair_executions SET expires_at=UTC_TIMESTAMP()-INTERVAL 2 MINUTE WHERE job_id='.$job);
$w=westy_workflow_for_session($p,(int)$i['session_id']);
$receipt=$p->query('SELECT * FROM repair_executions WHERE job_id='.$job)->fetch();
$repairHistory=static function()use($p):array{
    $rows=[];
    foreach(['jobs','repair_executions','westy_queue_approvals','westy_repair_attempts','automation_runs','automation_run_outcomes',
        'westy_diag_sessions','westy_diag_probes','repair_observations','endpoint_shell_actions','endpoint_shell_preferences'] as $table)
        $rows[$table]=$p->query('SELECT * FROM '.$table)->fetchAll();
    return $rows;
};
$retained=$repairHistory();
$nativeOwner=static function(int $tenant=1,?int $boundJob=null)use($p,$receipt,$i):void{
    $p->prepare("INSERT INTO endpoint_shell_actions(action_id,tenant_id,client_id,agent_id,session_id,subject,actor_scope_json,
        conversation_id,run_id,origin_channel,request_key,request_hash,script_sha256,mode,effect,state,created_at,expires_at,
        job_id,execution_generation,staff_session_id,staff_user_id)
        VALUES(?,?,1,3,?,'synthetic-owner','{}',?,?,?, ?,?,?,'inspect','Synthetic separate ownership',?,UTC_TIMESTAMP(),
        UTC_TIMESTAMP()+INTERVAL 5 MINUTE,?,?,?,?)")
        ->execute([str_repeat('f',32),$tenant,str_repeat('b',32),str_repeat('c',32),str_repeat('d',32),$boundJob===null?'portal':'alert',
            str_repeat('e',32),str_repeat('f',64),$receipt['script_sha256'],$boundJob===null?'running':'unknown',
            $boundJob,$boundJob===null?null:$receipt['generation'],$boundJob===null?null:$i['session_id'],$boundJob===null?null:1]);
};
$liveLease=static function(int $tenant=1)use($p,$customer):void{
    repair_test_seed_unknown_job($p,11510,3,'Synthetic separate current lease');
    $p->prepare("INSERT INTO repair_executions(tenant_id,agent_id,client_id,customer_id,job_id,owner_token,owner_kind,script_sha256,expires_at)
        VALUES(?,3,1,?,11510,?,'operator',?,UTC_TIMESTAMP()+INTERVAL 5 MINUTE)")
        ->execute([$tenant,$customer,hash('sha256','separate-current-lease'),hash('sha256','Synthetic separate current lease')]);
};
$repairDispositionChanges=[
    'picked job'=>static fn()=>$p->exec('UPDATE jobs SET picked_at=UTC_TIMESTAMP()-INTERVAL 2 MINUTE WHERE id='.$job),
    'delivered receipt'=>static fn()=>$p->exec('UPDATE repair_executions SET delivered_at=created_at WHERE job_id='.$job),
    'unexpired own lease'=>static fn()=>$p->exec('UPDATE repair_executions SET expires_at=UTC_TIMESTAMP()+INTERVAL 5 MINUTE WHERE job_id='.$job),
    'unfinished job'=>static fn()=>$p->exec('UPDATE jobs SET finished_at=NULL WHERE id='.$job),
    'running job'=>static fn()=>$p->exec("UPDATE jobs SET status='running' WHERE id=".$job),
    'changed job material'=>static fn()=>$p->exec("UPDATE jobs SET payload=CONCAT(payload,' changed') WHERE id=".$job),
    'changed approval material'=>static fn()=>$p->exec("UPDATE westy_queue_approvals SET script=CONCAT(script,' changed') WHERE job_id=".$job),
    'changed approval fingerprint'=>static fn()=>$p->exec("UPDATE westy_queue_approvals SET approval_fingerprint=REPEAT('0',64) WHERE job_id=".$job),
    'unconsumed approval'=>static fn()=>$p->exec("UPDATE westy_queue_approvals SET status='denied' WHERE job_id=".$job),
    'another consumed job'=>static fn()=>$p->exec('UPDATE westy_queue_approvals SET job_id=NULL WHERE job_id='.$job),
    'another approval session'=>static fn()=>$p->exec('UPDATE westy_queue_approvals SET session_id=session_id+100000 WHERE job_id='.$job),
    'another automation'=>static fn()=>$p->exec('UPDATE repair_executions SET subject_id=1 WHERE job_id='.$job),
    'another receipt client'=>static fn()=>$p->exec('UPDATE repair_executions SET client_id=2 WHERE job_id='.$job),
    'another receipt customer'=>static fn()=>$p->exec("UPDATE repair_executions SET customer_id='33333333-3333-4333-8333-333333333333' WHERE job_id=".$job),
    'another device tenant'=>static fn()=>$p->exec('UPDATE agents SET tenant_id=2 WHERE id=3'),
    'another session sponsor'=>static fn()=>$p->exec('UPDATE westy_diag_sessions SET user_id=2'),
    'another origin alert'=>static fn()=>$p->exec('UPDATE automation_runs SET alert_id=100'),
    'another failed reason'=>static fn()=>$p->exec("UPDATE westy_repair_attempts SET reason='job_failed'"),
    'unaccepted handoff'=>static fn()=>$p->exec("UPDATE westy_alert_workflows SET pending_payload='{}'"),
    'working case'=>static fn()=>$p->exec("UPDATE westy_alert_workflows SET remote_state='working'"),
    'native owner token'=>static fn()=>$p->exec("UPDATE repair_executions SET owner_token=CONCAT('native:',REPEAT('a',32)) WHERE job_id=".$job),
    'bound native action'=>static fn()=>$nativeOwner(1,$job),
    'expired foreign native binding'=>static function()use($p,$nativeOwner,$job):void{
        $nativeOwner(2,$job);$p->exec('UPDATE endpoint_shell_actions SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 HOUR');
    },
    'current native owner'=>static fn()=>$nativeOwner(),
    'current queued native owner'=>static function()use($p,$nativeOwner):void{$nativeOwner();$p->exec("UPDATE endpoint_shell_actions SET state='queued'");},
    'current claimed native owner'=>static function()use($p,$nativeOwner):void{$nativeOwner();$p->exec("UPDATE endpoint_shell_actions SET state='claimed'");},
    'foreign native owner'=>static fn()=>$nativeOwner(2),
    'current separate lease'=>static fn()=>$liveLease(),
    'foreign separate lease'=>static fn()=>$liveLease(2),
    'current separate job'=>static function()use($p):void{
        repair_test_seed_unknown_job($p,11510,3,'Synthetic separate current job');
        $p->exec("UPDATE jobs SET status='queued',picked_at=NULL,finished_at=NULL WHERE id=11510");
    },
];
foreach($repairDispositionChanges as $name=>$change){
    $p->beginTransaction();
    try{
        $change();$before=$repairHistory();
        check(westy_queue_unsettled($p,$i),$name.' still holds the failed repair queue');
        check($repairHistory()===$before,$name.' does not rewrite historical or competing execution evidence');
    }finally{$p->rollBack();}
}
check($repairHistory()===$retained,'all disposition inverses restore the retained historical fixture');
$lock=diag_lock($p,'queue');check($lock!==null,'terminal repair disposition holds the actual queue mutex');
try{
    $p->beginTransaction();
    try{
        westy_queue_control($p,$q['id'],1,'admin','stop');westy_queue_tick($p);westy_queue_tick($p);
        check(westy_queue_get($p,$q['id'])['status']==='stopped','explicit Stop remains stopped after historical handoff');
        check($repairHistory()===$retained,'Stop does not mark the expired historical job refused or replay it');
    }finally{$p->rollBack();}
    // Disabled future dispatch and an expired historical approval do not rewrite
    // already accepted handoff evidence or turn this disposition into execution.
    $p->exec('UPDATE automations SET is_enabled=0 WHERE id=3');
    $p->exec('UPDATE westy_queue_approvals SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 MINUTE WHERE job_id='.$job);
    $retained=$repairHistory();
    westy_queue_tick($p);westy_queue_tick($p);
    $finished=westy_queue_get($p,$q['id']);$item=queue_item($q);
    check($finished['status']==='completed'&&$finished['active_tenant']===null&&$finished['active_item_id']===null
        &&$item['status']==='needs_human'&&$item['reason']==='needs_human'&&$item['finished_at']!==null,
        'expired unpicked repair finishes only the queue through its accepted human handoff');
    check($repairHistory()===$retained,'ordinary queue ticks preserve every saved job receipt approval session run and failed attempt');
    // A fresh Safeharbor grant still cannot bypass the immutable prior repair.
    // Exercise the ordinary v2 entry point and the exact preparation refusal.
    $resumeCalls=0;$statusReply=null;$grant=westy_workflow_uuid();
    $receiver=static function(string $body)use(&$resumeCalls,&$statusReply,$w,$grant):array{
        $request=westy_continuation_json($body);
        check(westy_continuation_request_valid($request),'retained repair continuation uses a valid current v2 request');
        if($request['action']==='resume'){$resumeCalls++;return ['ok'=>false];}
        return $statusReply=['schema_version'=>2,'ok'=>true]+array_intersect_key($request,array_flip(['action','event_key','workflow_key','tenant_slug','customer_id','alert_key']))
            +['ticket_id'=>(int)$w['ticket_id'],'ticket_url'=>$w['ticket_url'],'version'=>(int)$w['remote_version'],'state'=>'needs_human','receipt_id'=>null,'replayed'=>false,
                'binding'=>['client_id'=>41,'status'=>'active'],'ticket'=>['client_id'=>41,'status'=>'open','assignee_id'=>7,'merged_into_id'=>null,'resolved_at'=>null],
                'pending_grant'=>['grant_key'=>$grant,'assignee_id'=>7,'expected_version'=>(int)$w['remote_version'],'created_at'=>gmdate('Y-m-d\TH:i:s\Z')],
                'accepted_continuation'=>null];
    };
    $continued=westy_continuation_step($p,$w['id'],$receiver);$refusal=null;
    try{westy_continuation_prepare($p,$w['id'],$statusReply);}catch(RuntimeException $e){$refusal=$e->getMessage();}
    check($continued['state']==='ineligible'&&$refusal==='continuation_existing_repair'&&$resumeCalls===0,
        'fresh current grant is held by continuation_existing_repair before any resume or next repair');
    check($repairHistory()===$retained&&westy_continuation_records($p,$w['id'],'intent')===[],
        'retained repair continuation creates no intent session job or replacement attempt and preserves all saved history');
}finally{diag_unlock($p,$lock);}
echo "$pass policy, fairness and Stop checks passed\n";
