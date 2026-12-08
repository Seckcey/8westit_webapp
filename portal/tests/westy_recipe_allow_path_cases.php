<?php
/** Path cases for westy_recipe_allow_mysql_test.php. The caller owns the disposable database. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !isset($modes, $mode, $p, $expect)) exit(2);
$key='maint_clear_temp';
$entries=array_column(mp_builtin_script_catalog(),null,'key');
$entry=$entries[$key];
$body=$entry['body'];
$pin=MP_SCRIPT_CATALOG_PINS[$key];
$allow=static function() use($p,$key): void {
    $GLOBALS['s1_fixture_user']=['id'=>1,'tenant_id'=>1,'role'=>'admin'];
    $revision=(int)(westy_client_policy_row($p,1)['row']['revision']??0);
    client_autonomy_recipe_allow($p,1,$revision,$key,'Reviewed cleanup on this client');
};
$stop=static function() use($p,$key): void {
    $GLOBALS['s1_fixture_user']=['id'=>71,'tenant_id'=>1,'role'=>'tech'];
    client_autonomy_recipe_stop($p,1,0,$key,'Withdraw unattended permission');
};
$denied=static function(callable $mint): bool {
    try { $mint(); return false; } catch (WestyRecipeNotAllowed) { return true; }
};
if ($mode==='page') {
    require __DIR__.'/westy_recipe_allow_page_cases.php';
    return;
}
if ($mode==='operator') {
    $GLOBALS['s1_fixture_user']=['id'=>1,'tenant_id'=>1,'role'=>'admin'];
    $p->prepare('UPDATE scripts SET body=? WHERE tenant_id=1 AND id=1')->execute([$body]);
    $job=script_run_on_agent(1,4,1);
    $receipt=tenant_query($p,'SELECT owner_kind FROM repair_executions WHERE tenant_id=? AND agent_id=? AND job_id=?',
        [1,4,$job])->fetchColumn();
    $expect($receipt==='operator' && !westy_recipe_allowed($p,1,$key), 'a real fenced manual run has operator proof without a client allow');
    $p->beginTransaction();
    try { $expect(repair_execution_claim($p,$job,4), 'that operator receipt delivers without client allow'); }
    finally { $p->rollBack(); }
    return;
}
if (in_array($mode,['manual','probes','legacy-probes'],true)) {
    // Start outside the rollout. A real RT mint uses the supplied synthetic transport only.
    $GLOBALS['CONFIG']['repair_execution']['scope']='internal_pilot';
    $db=$p;
    if ($mode==='legacy-probes') {
        $p->exec('RENAME TABLE ai_staff_members TO fixture_absent_ai_staff');
        $db=$other; // a new connection also has a fresh installation cache
    }
    $expect(!repair_execution_required($db,4),'device 4 is outside the execution fence');
    $count=static fn()=>(int)$p->query('SELECT COUNT(*) FROM jobs')->fetchColumn();
    $GLOBALS['s1_fixture_user']=['id'=>71,'tenant_id'=>1,'role'=>'tech'];
    $marker=['user_id'=>71,'entry'=>'agent_queue_job','script_run_id'=>null];
    $probe=['execution'=>['kind'=>'westy','subject_id'=>1,'session_id'=>1,'probe_id'=>1]];
    if ($mode==='manual') {
        $p->prepare('UPDATE scripts SET body=? WHERE tenant_id=1 AND id=1')->execute([$body]);
        $expect($denied(fn()=>mp_job_insert($db,4,71,'cmd',$body)), 'creator alone is not a person marker on any job type');
        foreach (['westy','automation','schedule'] as $kind) {
            $expect($denied(fn()=>mp_job_insert($db,4,71,'powershell',$body,
                ['person_act'=>$marker,'execution'=>['kind'=>$kind]])), "marker on $kind cannot mint");
        }
        foreach ([['session_id'=>1],['kind'=>'operator'],['kind'=>'operator','subject_id'=>1],
            ['kind'=>'operator','subject_id'=>71,'session_id'=>1],null] as $execution) {
            $expect($denied(fn()=>mp_job_insert($db,4,71,'powershell',$body,['person_act'=>$marker,'execution'=>$execution])),
                'incomplete, mismatched or extended operator execution cannot supply a human act');
        }
        $mint=static fn(array $who)=>mp_job_insert($db,4,71,'powershell',$body,['person_act'=>$who]);
        $expect($denied(fn()=>$mint(['user_id'=>1]+$marker)), 'another signed-in user cannot be named');
        $p->exec('UPDATE users SET is_active=0 WHERE tenant_id=1 AND id=71');
        $expect($denied(fn()=>$mint($marker)), 'inactive marker user cannot mint');
        $p->exec('UPDATE users SET is_active=1 WHERE tenant_id=1 AND id=71');
        $_SERVER['REQUEST_METHOD']='GET';
        $expect($denied(fn()=>$mint($marker)), 'a GET cannot supply a manual act');
        $_SERVER['REQUEST_METHOD']='POST';
        $expect(ai_staff_scope($db,ai_staff_member($db,'l1_tech'),fn()=>$denied(fn()=>$mint($marker))),
            'an AI scope cannot mint using a person marker');
        $expect($count()===0, 'all bad markers left the queue empty');
        $queued=mp_job_dispatch_rt($db,4,71,'powershell',$body,['person_act'=>$marker,'execution'=>['kind'=>'operator','subject_id'=>71]],fn()=>false);
        $expect($queued['path']==='poll' && $queued['job_id']>0 && $count()===1 && !westy_recipe_allowed($db,1,$key),
            'marked queue_job mints exactly one polling job without an allow');
        $expect(mp_agent_tenant_lineage($db,4)===1 && mp_agent_tenant_lineage($db,2)===2,
            'pool dispatch resolves each device owner while tenant 1 is bound');
        $GLOBALS['s1_fixture_user']=['id'=>1,'tenant_id'=>1,'role'=>'admin'];
        $expect(script_run_on_agent(1,4,1)>0 && $count()===2 && !westy_recipe_allowed($db,1,$key),
            'manual library run mints exactly once without an allow');
        $expect($denied(fn()=>script_run_on_agent(1,4,null)), 'system library run receives no manual marker');
        $p->exec('CREATE TABLE script_runs(id INT PRIMARY KEY,tenant_id INT,created_by INT,script_body TEXT)');
        $p->prepare('INSERT INTO script_runs VALUES(1,1,71,?),(2,1,1,?),(3,2,1,?),(4,1,1,?)')->execute([$body,'other',$body,$body]);
        $saved=static fn(int $id,int $user)=>westy_recipe_person_act($p,$body,[
            'execution'=>['kind'=>'operator','subject_id'=>$user], 'script_run_id'=>$id,
            'person_act'=>['entry'=>'script_run_row','user_id'=>$user,'script_run_id'=>$id]]);
        $expect(!$saved(1,71) && !$saved(2,1) && !$saved(3,1) && !$saved(4,71) && $saved(4,1),
            'saved-row marker binds an active administrator, tenant, row creator and frozen body');
        $p->exec('UPDATE users SET is_active=0 WHERE id=1 AND tenant_id=1');
        $expect(!$saved(4,1), 'inactive saved-run administrator cannot authorize delivery');
        return;
    }
    $p->exec('UPDATE westy_diag_sessions SET agent_id=4 WHERE tenant_id=1 AND id=1');
    $p->exec('UPDATE westy_alert_workflows SET agent_id=4 WHERE tenant_id=1 AND session_id=1');
    $p->exec('UPDATE alerts SET agent_id=4 WHERE id=1');
    $installed=ai_staff_installed($db);
    $expect($installed===($mode==='probes'),'test the requested staff installation state');
    $actor=$installed ? ai_staff_member($db,'l1_tech') : null;
    $p->prepare("INSERT INTO westy_diag_probes(id,session_id,script,script_sha256,decision) VALUES(1,1,?,?,'auto')")->execute([$body,hash('sha256',$body)]);
    foreach ([false,true] as $online) {
        $send=static fn()=>mp_job_dispatch_rt($db,4,1,'powershell',$body,$probe,fn()=>$online,fn()=>['delivered'=>true],fn()=>true);
        $call=static fn()=>$actor ? ai_staff_scope($db,$actor,$send) : $send();
        $expect($denied($call) && $count()===0, 'unallowed auto probe refused on an unfenced '.($online?'online':'offline').' device');
    }
    $GLOBALS['CONFIG']['repair_execution']['scope']='all';
    $expect($denied(fn()=>mp_job_dispatch_rt($db,4,1,'powershell',$body,$probe)) && $count()===0,
        'unallowed auto probe refused at the fenced mint');
    $GLOBALS['CONFIG']['repair_execution']['scope']='internal_pilot';
    $allow();
    foreach ([false,true] as $online) {
        $send=static fn()=>mp_job_dispatch_rt($db,4,1,'powershell',$body,$probe,fn()=>$online,fn()=>['delivered'=>true],fn()=>true);
        $result=$actor ? ai_staff_scope($db,$actor,$send) : $send();
        $expect($result['job_id']>0 && $result['path']===($online?'realtime':'poll'),'allowed unfenced probe mints via its actual transport');
    }
    return;
}

require_once __DIR__.'/repair_standing_fixture.php';
require_once __DIR__.'/repair_policy_queue_fixture.php';
mp_test_execute_sql_file($p,mp_test_migration('2026-11-20_standing_script_approval.sql'));
mp_test_execute_sql_file($p,mp_test_migration('2026-11-21_recipe_prestate.sql'));
$rule='disk_pct:C:';
$profile=mp_catalog_self_heal_profile($key);
$p->prepare('UPDATE scripts SET name=?,description=?,body=?,risk_level=?,review_required=1,catalog_key=?,catalog_revision=? WHERE tenant_id=1 AND id=1')
    ->execute([$entry['name'],$entry['description'],$body,$entry['risk_level'],$key,mp_catalog_revision($entry)]);
$p->prepare('UPDATE automations SET match_rule=?,cooldown_min=?,max_per_day=? WHERE tenant_id=1 AND id=1')->execute([$rule,$profile['cooldown_min'],$profile['max_per_day']]);
$bound=self_healing_v2_profile_bind(1,$profile,$rule);
$p->beginTransaction(); self_healing_v2_policy_save($p,1,$bound['policy']); $p->commit();
$p->prepare("UPDATE alerts SET rule_key=?,metric_key='disk_pct',instance='C:',compare_op='gt',threshold=85 WHERE id=1")->execute([$rule]);
$p->prepare('UPDATE policies SET doc_json=? WHERE tenant_id=1 AND id=1')->execute([json_encode(['thresholds'=>[$rule=>['critical'=>85,'op'=>'gt','clear_min'=>3]]])]);
$p->exec("DELETE FROM automation_approval_decisions WHERE tenant_id=1 AND subject_type IN ('automation','script','schedule')");
$starting=array_keys(automation_standing_starting_items($p,null,['medium'])['medium']);
repair_test_set_standing($p,'medium',0,implode(',',$starting));
$dispatch=static fn(?int $sid=null)=>automation_dispatch_candidate(1,['id'=>1,'agent_id'=>1],$sid);
$history=static fn()=>$p->query('SELECT (SELECT COUNT(*) FROM jobs),(SELECT COUNT(*) FROM automation_runs),
    (SELECT COUNT(*) FROM automation_run_outcomes),(SELECT MAX(created_at) FROM automation_runs),
    (SELECT run_count FROM scripts WHERE id=1),(SELECT last_run_at FROM script_schedules WHERE id=1)')->fetch(PDO::FETCH_NUM);
if (in_array($mode,['sessionless','mixed','lone','copies'],true)) {
    $p->exec('DELETE FROM westy_alert_workflows WHERE alert_id=1');
    $p->exec("UPDATE westy_diag_sessions SET status='done',closed_at=UTC_TIMESTAMP() WHERE id=1");
    $before=$history();
    if ($mode==='sessionless') {
        $expect(!westy_temp_cleanup_tried($p, 1, time() - 7*86400), 'no delivered temp evidence on a new computer');
        $expect(($dispatch()['reason']??'')==='recipe_not_allowed' && $history()===$before,
            'enabled sessionless fix under medium standing skips on an empty allow ledger without writing any run or outcome');
        $allow();
        $result=$dispatch();
        $expect(!empty($result['ok']) && (int)($result['job_id']??0)>0, 'the same sessionless fix mints after the administrator allows it');
        return;
    }
    if ($mode==='copies') {
        $p->exec('DELETE FROM automation_v2_policies WHERE automation_id=1');
        $assertCopy=static function(string $source) use($dispatch,$history,$before,$expect,$body): void {
            approve('script',1);
            approve('automation',1);
            $approval=automation_approval_guarded('automation',1,
                static fn(array $ctx): array=>['ok'=>$ctx['script']['body']===$body],true);
            $expect(($approval['reason']??'')==='approved' && !isset($approval['standing_approval']),
                "$source copy has personal approval for the script and automation");
            $result=$dispatch();
            $reason=$result['reason']??'missing reason';
            $expect(empty($result['ok']) && $reason==='recipe_not_allowed' && $history()===$before,
                "$source copy cannot authorize unattended cleanup (dispatch returned $reason)");
        };
        // Cover the original unknown alias and an edited import of another real catalog entry.
        $setImport=$p->prepare('UPDATE scripts SET catalog_key=?,catalog_revision=? WHERE tenant_id=? AND id=?');
        foreach (['other_script'=>$entry,'fix_restart_spooler'=>$entries['fix_restart_spooler']] as $otherKey=>$origin) {
            $setImport->execute([$otherKey,mp_catalog_revision($origin),1,1]);
            $assertCopy($otherKey);
        }

        $p->prepare('UPDATE scripts SET catalog_key=? WHERE tenant_id=? AND id=?')->execute(['',1,1]);
        $malformed=$dispatch();
        $expect(($malformed['reason']??'')==='malformed' && ($malformed['script_state']??'')===MP_APPROVAL_MALFORMED
            && $history()===$before,
            'empty-string key with import metadata is refused by approval');

        // Tenant-authored scripts have no catalog provenance.
        $p->exec('UPDATE scripts SET catalog_key=NULL,catalog_revision=NULL,catalog_imported_at=NULL WHERE tenant_id=1 AND id=1');
        $assertCopy('Unkeyed tenant');
        return;
    }
    $lf=str_replace(["\r\n","\r"],"\n",$body);
    $copy=$mode==='mixed' ? preg_replace('/\n/',"\r\n",$lf,1) : str_replace("\n","\r",$lf);
    $p->prepare('UPDATE scripts SET body=? WHERE id=1')->execute([$copy]);
    $script=mp_lock_row($p,'scripts',1);
    $standing=automation_standing_covers_script($script,automation_standing_read($p),$entries);
    $expect($standing===($mode==='mixed') && westy_recipe_allow_key_for_payload($copy)===$key,'standing and matcher recognize the intended ending variant');
    if ($mode==='lone') {
        $expect(empty($dispatch()['ok']) && $history()===$before,'lone CR is outside standing approval with no allow');
        $allow();
        $expect(empty($dispatch()['ok']) && $history()===$before,'lone CR is outside standing approval even with an allow');
        return;
    }
    $allow();
    $result=$dispatch();
    $expect(!empty($result['ok']) && (int)$result['job_id']>0,'medium standing really mints the LF+CRLF tenant copy with client allow');
    if (!empty($result['job_id'])) {
        $job=(int)$result['job_id'];
        $p->beginTransaction();
        try { $expect(repair_execution_claim($p,$job,1),'the fenced job can be claimed before Stop'); }
        finally { $p->rollBack(); }
        $worker=$root.'/recipe-fenced-claim.php';
        file_put_contents($worker,"<?php\nrequire_once ".var_export(__DIR__.'/westy_s1_fixture.php',true).";\n".<<<'PHP'
require __DIR__.'/lib/westy_diag_driver.php';
tenant_bind(1);
$db=db();
echo $db->query('SELECT CONNECTION_ID()')->fetchColumn(),"\n"; fflush(STDOUT);
if (trim((string)fgets(STDIN))!=='claim') exit(2);
$db->beginTransaction();
try { $delivered=repair_execution_claim($db,(int)$argv[1],1); $db->commit(); echo $delivered?'delivered':'refused'; }
finally { if ($db->inTransaction()) $db->rollBack(); }
PHP);
        $stopDb=new class($dsn.';dbname='.$schema,$config['db']['user'],$config['db']['pass'],$options) extends PDO {
            public Closure $beforeStopCommit;
            public function commit(): bool { ($this->beforeStopCommit)(); return parent::commit(); }
        };
        $stopId=(int)$stopDb->query('SELECT CONNECTION_ID()')->fetchColumn();
        $child=proc_open([PHP_BINARY,$worker,(string)$job],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if (!is_resource($child)) throw new RuntimeException('Could not start the competing claim');
        try {
            $claimId=(int)fgets($pipes[1]);
            $stopDb->beforeStopCommit=static function() use($pipes,$p,$claimId,$stopId,$schema,$expect): void {
                fwrite($pipes[0],"claim\n"); fflush($pipes[0]);
                $expect(recipe_waits_on($p,$claimId,$stopId,$schema,'jobs'),'fenced claim actually waits on the job locked by Stop');
            };
            $GLOBALS['s1_fixture_user']=['id'=>71,'tenant_id'=>1,'role'=>'tech'];
            client_autonomy_recipe_stop($stopDb,1,0,$key,'Stop while the fenced claim is waiting');
        } finally { fclose($pipes[0]); }
        $answer=stream_get_contents($pipes[1]); fclose($pipes[1]);
        $error=stream_get_contents($pipes[2]); fclose($pipes[2]);
        $receipt=tenant_query($p,'SELECT j.status,r.delivered_at FROM repair_executions r JOIN jobs j ON j.id=r.job_id AND j.agent_id=r.agent_id
            WHERE r.tenant_id=? AND r.agent_id=? AND r.job_id=?',[1,1,$job])->fetch(PDO::FETCH_ASSOC);
        $expect(proc_close($child)===0 && $error==='' && $answer==='refused' && !westy_recipe_allowed($p,1,$key)
            && $receipt && $receipt['status']==='expired' && $receipt['delivered_at']===null,'Stop committed and the racing claim never delivered its job');
    } else { $stop(); }
    $historyAfterStop=$history();
    $expect(($dispatch()['reason']??'')==='recipe_not_allowed' && $history()===$historyAfterStop,
        'same medium-standing tenant copy skips before reserving a job, run, outcome, circuit failure or cooldown');
    if (!empty($result['job_id'])) {
        $p->beginTransaction();
        try { $expect(!repair_execution_claim($p,(int)$result['job_id'],1),'a fenced job committed before Stop cannot be delivered'); }
        finally { $p->rollBack(); }
    }
    return;
}

repair_test_queue_policy($p,$customer);
$queue=repair_test_selected_queue($p,$customer,1,$rule,'Synthetic disk pressure');
$policy=$p->prepare("UPDATE client_autonomy_policies SET level_c0='auto',level_c1='auto',level_c2_updates='propose',
    level_c2='propose',level_c3='propose',level_c4='propose',reason='Client permits reviewed low-risk fixes'
    WHERE tenant_id=? AND client_id=?");
$policy->execute([1,1]);
$expect($policy->rowCount()===1,'the session policy uses the house client row seeded by the migration');
$session=westy_diag_session_get($p,1,1);
$recipe=westy_repair_recipe($rule);
$before=$history();
$effective=static fn()=>westy_autonomy_effective($p,$session,'C1',$recipe);
$expect($effective()['level']==='propose' && $effective()['limits']['allow']==='propose','effective C1 level is Ask first until allowed');
$expect(($dispatch(1)['reason']??'')==='recipe_not_allowed' && $history()===$before,
    'session at C1 auto skips before a job, run, outcome, circuit failure or cooldown');
if ($mode==='session') {
    $allow();
    $expect($effective()['level']==='auto' && !isset($effective()['limits']['allow']), 'client allow releases only the per-fix limit');
    $result=$dispatch(1);
    $expect(!empty($result['ok']) && (int)$result['job_id']>0,'allowed unattended session mints a repair');
    return;
}
// A technician owns this queue; deciding the exact card is independent of the client allow.
$p->exec('DELETE FROM westy_automatic_queue_origins WHERE tenant_id=1');
$p->exec('UPDATE westy_alert_queues SET user_id=71 WHERE tenant_id=1');
$p->exec('UPDATE westy_diag_sessions SET user_id=71 WHERE tenant_id=1 AND id=1');
$p->exec("UPDATE users SET westy_permission='auto' WHERE id=71 AND tenant_id=1");
$session=westy_diag_session_get($p,1,1);
$expect(westy_repair_step($p,$session),'repair step offers the exact cleanup');
$card=$p->query("SELECT * FROM westy_queue_approvals WHERE kind='recipe' ORDER BY id DESC LIMIT 1")->fetch();
$expect(is_array($card) && $card['status']==='pending' && $card['script']===$body,'proposal produced one pending card with the reviewed bytes');
if (!$card) return;
$material=mp_lock_row($p,'automations',1);
$script=mp_lock_row($p,'scripts',1);
$expect(empty($card['decided_by']) && strtotime($card['expires_at'].' UTC')>time()
    && $card['approval_fingerprint']===mp_locked_fingerprint('automation',$material,$script)
    && !westy_repair_exact_approval($p,1,$material,$script),'matching pending cleanup card is not a human approval');
$expect(empty($dispatch(1)['ok']) && (int)$history()[0]===0,'Ask first refuses dispatch on the pending cleanup card');
westy_queue_decide($p,$queue,71,'tech',(int)$card['id'],$card['script_sha256'],true);
westy_queue_approval_step($p,westy_queue_item_for_session($p,1));
$job=(int)$p->query('SELECT job_id FROM westy_queue_approvals WHERE id='.(int)$card['id'])->fetchColumn();
$expect($job>0 && (int)$history()[0]===1 && !westy_recipe_allowed($p,1,$key),'technician card mints exactly one job and leaves allow false');
if ($job>0) {
    $p->beginTransaction();
    try { $expect(repair_execution_claim($p,$job,1),'card-approved automation receipt delivers its bound job'); }
    finally { $p->rollBack(); }
    $p->beginTransaction();
    try {
        $receipt=$p->prepare('SELECT * FROM repair_executions WHERE tenant_id=? AND agent_id=? AND job_id=?');
        $receipt->execute([1,1,$job]);
        $proof=$receipt->fetch(PDO::FETCH_ASSOC);
        $p->prepare("UPDATE westy_queue_approvals SET status='approved',job_id=NULL WHERE tenant_id=? AND id=?")->execute([1,$card['id']]);
        $expect(is_array($proof) && !westy_recipe_allow_delivery_ok($p,$proof,['id'=>$job,'payload'=>$body],['id'=>1,'client_id'=>1]),
            'a fresh unbound card cannot deliver a different existing receipt');
    } finally { $p->rollBack(); }
}
$expect(($dispatch(1)['reason']??'')==='recipe_not_allowed' && (int)$history()[0]===1,'consumed card cannot authorize a second run');
