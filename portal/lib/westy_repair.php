<?php
declare(strict_types=1);
require_once __DIR__.'/automation_dispatch.php';
require_once __DIR__.'/repair_execution.php';
require_once __DIR__.'/repair_observation.php';

/** No schedule, script import or model response can enable this slice. */
function westy_repair_enabled(): bool
{
    return repair_execution_enabled() && (cfg('westy_repairs',[])['enabled']??false)===true;
}

/** The existing internal pilot excludes service restarts between 07:00 and 19:00 Pacific. */
function westy_repair_window_open(?int $now=null): bool
{
    $hour=(int)(new DateTimeImmutable('@'.($now??time())))->setTimezone(new DateTimeZone('America/Los_Angeles'))->format('G');
    return $hour<7 || $hour>=19;
}

/** Resolve an exact reviewed recipe and its immutable script only on the server. */
function westy_repair_authority(PDO $pdo, int $sid, array $automation, array $script, bool $proposal=false, ?int $jobId=null): bool
{
    if (!westy_repair_enabled()) return false;
    $s=westy_diag_session_get($pdo,tenant_require(),$sid);
    $w=westy_workflow_for_session($pdo,$sid);
    try{if($s)westy_client_policy_context($pdo,$s);}
    catch(Throwable $e){if(westy_stop_retryable_database_error($e))throw $e;return false;}
    if($s&&is_file(__DIR__.'/westy_cleanup_stop.php')){
        require_once __DIR__.'/westy_cleanup_stop.php';
        if(mp_cleanup_catalog_stopped($pdo,(int)$s['agent_id'],$script))return false;
    }
    $human=westy_repair_exact_approval($pdo,$sid,$automation,$script,$jobId);
    // Preview can produce a card, but cannot reserve or deliver a job. Execution always rechecks it.
    $card=$proposal&&westy_queue_item_for_session($pdo,$sid)!==null;
    if (!$s || !$w || $s['status']!=='active' || !repair_execution_required($pdo,(int)$s['agent_id'])
        || !repair_execution_session_authorized($pdo,$sid,(int)$s['agent_id'],!$human&&!$card)
        || !westy_workflow_can_work($pdo,$sid)) return false;
    $al=westy_workflow_alert($pdo,(int)$w['alert_id']);
    if (!$al || !westy_workflow_allowed($al, $pdo) || $al['suite_customer_id']!==$w['customer_id']
        || (int)$al['agent_id']!==(int)$s['agent_id']) return false;
    $recipe=westy_repair_recipe((string)$al['rule_key']);
    if(!$recipe)return false;
    $effective=westy_autonomy_effective($pdo,$s,$recipe['action_class'],$recipe);
    if($effective['level']==='off'||(!$human&&!$card&&!in_array($effective['level'],['auto_notify','auto'],true)))return false;
    if(westy_policy_read($pdo)!==null){
        if(!$recipe)return false;
        // Only the current WindowsTemp-only catalog body/profile can enter the
        // existing exact per-action approval. Old recursive/profile cleanup cannot.
        if($recipe['catalog_key']==='maint_clear_temp'
            &&(!westy_policy_allows($pdo,'temporary_cleanup')||!westy_repair_cleanup_material($automation,$script)))return false;
        if($recipe['catalog_key']==='fix_restart_spooler'&&!westy_policy_allows($pdo,'print_repair'))return false;
        if($recipe['catalog_key']==='sec_defender_update_sigs'&&!westy_policy_allows($pdo,'low_risk_actions'))return false;
        // Per-action approval is supplied by the durable queue, never a legacy
        // standing approval on an unattended session without a queue.
        if(!westy_queue_item_for_session($pdo,$sid))return false;
    }
    if (!$recipe || !westy_repair_recipe_enabled($recipe,$pdo)
        || ($script['catalog_key']??'')!==$recipe['catalog_key']
        || ($recipe['restart'] && $effective['level']!=='auto' && !westy_repair_window_open())) return false;
    if(westy_policy_read($pdo)!==null)return true;
    // Legacy pre-policy releases retain the scoped pilot.
    foreach (westy_workflow_config()['auto_start']??[] as $policy) {
        if (($policy['enabled']??false)===true && (int)($policy['tenant_id']??0)===tenant_require()
            && (int)($policy['sponsor_user_id']??0)===(int)$s['user_id']
            && in_array($al['rule_key'],$policy['rule_keys']??[],true)) return true;
    }
    return false;
}

/** Only the current exact action card can replace automatic sponsor authority. */
function westy_repair_exact_approval(PDO $pdo,int $sid,array $automation,array $script,?int $jobId=null):bool
{
    $item=westy_queue_item_for_session($pdo,$sid);
    if(!$item)return false;
    $a=tenant_query($pdo,"SELECT * FROM westy_queue_approvals WHERE tenant_id=? AND item_id=? AND kind='recipe' AND subject_id=? ORDER BY id DESC LIMIT 1",
        [tenant_require(),$item['id'],$automation['id']])->fetch(PDO::FETCH_ASSOC);
    if(!$a||empty($a['decided_by']))return false;
    $fingerprint=mp_locked_fingerprint('automation',$automation,$script);
    return hash_equals((string)$a['approval_fingerprint'],$fingerprint)
        &&westy_queue_approval_matches($a,hash('sha256',$script['body']),westy_queue_policy_hash($pdo,$item,$fingerprint),$jobId);
}

function westy_repair_event(PDO $pdo, array $w, string $event, string $reason): void
{
    mp_audit_write($pdo,tenant_require(),null,(int)$w['agent_id'],'westy_repair',
        'workflow='.$w['id'].' alert='.(int)$w['alert_id'].' event='.$event.' reason='.$reason,'',true);
}

/** Called inside the existing guarded dispatch transaction: job/run/case commit together. */
function westy_repair_bind(PDO $pdo, int $sid, int $runId, array $script): void
{
    require_once __DIR__.'/ai_staff.php';
    $w=westy_workflow_for_session($pdo,$sid);
    if (!$w || !$pdo->inTransaction()) throw new LogicException('Repair case binding unavailable');
    $context=westy_repair_successor_context($pdo,$sid);
    $prior=westy_repair_current_attempt($pdo,$w,true);
    if ($prior!==null) {
        if ((int)$prior['automation_run_id']!==$runId) throw new RuntimeException('Case already owns another attempt');
        return;
    }
    if($context!==null){
        $run=$pdo->prepare('SELECT automation_id,attempt_key,predecessor_run_id FROM automation_runs WHERE id=? FOR UPDATE');$run->execute([$runId]);$r=$run->fetch(PDO::FETCH_ASSOC);
        if(!$r||$r['attempt_key']!==$context['attempt_key']||(int)$r['predecessor_run_id']!==$context['predecessor_run_id']
            ||(int)$r['automation_id']!==$context['automation_id'])throw new RuntimeException('Repair successor binding changed');
        ai_staff_insert($pdo,'INSERT INTO westy_repair_attempts (workflow_id,tenant_id,automation_run_id,script_sha256,attempt_key) VALUES (?,?,?,?,?)',
            [$w['id'],tenant_require(),$runId,hash('sha256',$script['body']),$context['attempt_key']]);
    }else ai_staff_insert($pdo,'INSERT INTO westy_repair_attempts (workflow_id,tenant_id,automation_run_id,script_sha256) VALUES (?,?,?,?)',
        [$w['id'],tenant_require(),$runId,hash('sha256',$script['body'])]);
    westy_repair_event($pdo,$w,'selected','exact_approved_'.$script['catalog_key']);
}

/** Same guarded evaluator as dispatch, including caps, current alert, ownership and maintenance. */
function westy_repair_choices(PDO $pdo, array $w): array
{
    if (!westy_repair_enabled()) return [];
    $al=westy_workflow_alert($pdo,(int)$w['alert_id']);
    $recipe=$al ? westy_repair_recipe((string)$al['rule_key']) : null;
    if (!$recipe || !westy_repair_recipe_enabled($recipe,$pdo)) return [];
    $rows=tenant_query($pdo,"SELECT a.id FROM automations a JOIN scripts s ON s.id=a.script_id AND s.tenant_id=a.tenant_id
        WHERE a.tenant_id=? AND a.is_enabled=1 AND s.catalog_key=? ORDER BY a.id",[tenant_require(),$recipe['catalog_key']])->fetchAll(PDO::FETCH_COLUMN);
    $choices=[];
    foreach ($rows as $id) {
        $r=automation_dispatch_candidate((int)$id,$al,(int)$w['session_id'],true);
        if (empty($r['ok'])) westy_repair_event($pdo,$w,'refused',(string)($r['reason']??'safety_blocked'));
        if (!empty($r['ok'])) $choices[]=['automation_id'=>(int)$id,'recipe'=>$recipe['catalog_key'],'symptom'=>$al['rule_key']];
    }
    return $choices;
}

/** One attempt per original case or explicit continuation key. Uncertain sends reuse that attempt. */
function westy_repair_step(PDO $pdo, array $session): bool
{
    if (!westy_repair_enabled()) return false;
    if (!westy_queue_session_can_dispatch($pdo,(int)$session['id'])) return true;
    $w=westy_workflow_for_session($pdo,(int)$session['id']);
    if (!$w) return false;
    $old=westy_repair_current_attempt($pdo,$w);
    if ($old) { westy_repair_reconcile($pdo,$w); return true; }
    if ($session['status']!=='active') return false;
    $choices=westy_repair_choices($pdo,$w);
    if (!$choices) return false;
    if (westy_queue_recipe_proposal($pdo,$w,$choices)) return true;
    // Deterministic controller selection: the language model cannot supply code or parameters.
    $al=westy_workflow_alert($pdo,(int)$w['alert_id']);
    $r=automation_dispatch_candidate($choices[0]['automation_id'],$al,(int)$session['id']);
    if (empty($r['ok'])) westy_repair_event($pdo,$w,'refused',(string)($r['reason']??'safety_blocked'));
    return true;
}

/** Monitoring samples must span the complete window with no gap exceeding two minutes. */
function westy_repair_recovery(array $r, array $e, int $now): array
{
    $out=['state'=>$r['state'],'reason'=>$r['reason'],'healthy_since'=>$r['healthy_since'],'last_evidence_at'=>$r['last_evidence_at'],'verified_at'=>$r['verified_at']];
    if (in_array($r['state'],['failed','recurrence'],true)) return $out;
    if (($e['lineage_valid']??false)!==true) { $out['state']='failed'; $out['reason']='lineage_changed'; return $out; }
    $recipe=westy_repair_recipe((string)($e['rule_key']??''));
    if (!$recipe) { $out['state']='failed'; $out['reason']='lineage_changed'; return $out; }
    $gap=$recipe['max_gap_seconds'];
    $finish=self_healing_v2_utc_parse($e['finished_at']??null);
    $sample=self_healing_v2_utc_parse($e['last_eval_at']??null);
    $healthy=($e['lineage_valid']??false)===true && ($e['breach_level']??'')==='none'
        && westy_repair_sample_healthy($recipe,(string)($e['breach_level']??''),$e['last_val']??null) && (int)($e['active_same_rule_count']??-1)===0
        && westy_repair_original_threshold_clear($recipe,$e['last_val']??null,$e['op']??null,$e['threshold']??null)
        && ($e['alert_status']??'')==='resolved' && $sample!==null && $finish!==null
        && $sample>$finish && $sample<=$now && $now-$sample<=$gap;
    if ($r['state']==='verified') {
        if (count(array_filter($e['samples']??[],static fn($sample)=>(int)$sample['healthy']!==1))>0 || ($e['active_same_rule_count']??0)>0 || ($sample!==null && $sample>$finish && ($e['breach_level']??'none')!=='none')) {
            $out['state']='recurrence'; $out['reason']='symptom_returned';
        }
        return $out;
    }
    if (in_array($e['outcome_state']??'',self_healing_v2_failure_states(),true) || in_array($e['job_status']??'', ['error','expired'],true) || ($e['job_status']??'')==='done' && (string)($e['exit_code']??'')!=='0') {
        $out['state']='failed'; $out['reason']='execution_not_successful'; return $out;
    }
    if (($e['job_status']??'')!=='done' || $finish===null) return $out;
    $window=(int)($e['verification_timeout_min']??0)*60;
    if ($window<60 || ($e['lineage_valid']??false)!==true) { $out['state']='failed'; $out['reason']='lineage_changed'; return $out; }
    if (!isset($e['samples']) || !is_array($e['samples'])) $healthy=false;
    $observed=repair_observation_window($e['samples']??[],$now,$gap);
    $since=$observed['since'];
    if ($observed['last']!==$sample) $healthy=false;
    if ($healthy && $since!==null) {
        $out['healthy_since']=gmdate('Y-m-d H:i:s',$since);
        $out['last_evidence_at']=gmdate('Y-m-d H:i:s',$sample);
        if (($e['outcome_state']??'')==='healed' && $sample-$since >= $window && $sample<=$finish+2*$window+$gap) { $out['state']='verified'; $out['reason']='sustained_monitoring'; $out['verified_at']=gmdate('Y-m-d H:i:s',$now); return $out; }
    } elseif (!$healthy) $out['healthy_since']=null;
    // Bounded observation: allow one clear/dwell window then one complete sustained window.
    if ($now>$finish+2*$window+$gap) { $out['state']='failed'; $out['reason']=$healthy?'recovery_window_incomplete':'recovery_not_verified'; }
    else $out['state']='observing';
    return $out;
}

function westy_repair_reconcile(PDO $pdo, array $w): ?array
{
    return mp_active_tenant_write($pdo,tenant_require(),static function(PDO $pdo) use($w): ?array {
        $r=westy_repair_current_attempt($pdo,$w,true);
        if (!$r) return null;
        self_healing_v2_outcome_reconcile_one($pdo,(int)$r['automation_run_id']);
        $q=tenant_prepare($pdo,"SELECT j.id AS job_id,j.status AS job_status,j.exit_code,j.finished_at,a.status AS alert_status,a.resolved_at,a.rule_key,a.compare_op AS op,a.threshold,
            st.last_eval_at,st.last_val,st.breach_level,o.verification_timeout_min,o.outcome_state,ex.generation,ex.delivered_at,ex.refused_at,ex.script_sha256 AS execution_sha256,j.payload,
            (SELECT COUNT(*) FROM alerts x WHERE x.agent_id=a.agent_id AND x.rule_key=a.rule_key AND x.status IN ('open','acked')) AS active_same_rule_count
            FROM automation_runs ar JOIN jobs j ON j.id=ar.job_id AND j.agent_id=ar.agent_id
            JOIN automation_run_outcomes o ON o.automation_run_id=ar.id
            JOIN agents ag ON ag.id=ar.agent_id AND ag.tenant_id=? AND ag.is_archived=0
            JOIN repair_executions ex ON ex.job_id=j.id AND ex.tenant_id=?
            JOIN clients c ON c.id=ag.client_id AND c.tenant_id=? AND c.suite_customer_id=?
            JOIN alerts a ON a.id=ar.alert_id AND a.agent_id=ar.agent_id AND a.rule_key=o.trigger_rule_key
            LEFT JOIN alert_state st ON st.agent_id=a.agent_id AND st.rule_key=a.rule_key
            WHERE ar.id=? AND ar.alert_id=? AND ar.agent_id=?");
        $q->execute([tenant_require(),tenant_require(),tenant_require(),$w['customer_id'],$r['automation_run_id'],$w['alert_id'],$w['agent_id']]);
        $e=$q->fetch(PDO::FETCH_ASSOC)?:[];
        $e['lineage_valid']=$e && westy_repair_recipe((string)$e['rule_key'])!==null && hash_equals($r['script_sha256'],(string)$e['execution_sha256'])
            && hash_equals($r['script_sha256'],hash('sha256',(string)$e['payload']))
            && ($e['job_status']!=='done' || $e['delivered_at']!==null && $e['refused_at']===null);
        unset($e['payload']);
        $sampleQuery=$pdo->prepare('SELECT observed_at,healthy FROM repair_observations WHERE generation=? AND observed_at>? ORDER BY observed_at');
        $sampleQuery->execute([$e['generation']??0,$r['verified_at']??($e['finished_at']??gmdate('Y-m-d H:i:s'))]);
        $e['samples']=$sampleQuery->fetchAll(PDO::FETCH_ASSOC);
        $next=westy_repair_recovery($r,$e,time());
        if (!in_array($r['state'],['verified','recurrence','failed'],true)) {
            $receipt=tenant_query($pdo,'SELECT * FROM repair_executions WHERE job_id=? AND tenant_id=? FOR UPDATE',[$e['job_id']??0,tenant_require()])->fetch(PDO::FETCH_ASSOC);
            $agentQuery=$pdo->prepare('SELECT * FROM agents WHERE id=? AND tenant_id=? AND is_archived=0 FOR UPDATE');
            $agentQuery->execute([$w['agent_id'],tenant_require()]); $agent=$agentQuery->fetch(PDO::FETCH_ASSOC);
            $jobQuery=$pdo->prepare('SELECT id,payload FROM jobs WHERE id=? AND agent_id=?');
            $jobQuery->execute([$e['job_id']??0,$w['agent_id']]); $job=$jobQuery->fetch(PDO::FETCH_ASSOC);
            // Consumed queue approval remains bound to this exact dispatched job.
            if (!$receipt || !$agent || !$job || !repair_execution_authorized($pdo,$receipt,$job,$agent)) {
                $next['state']='failed'; $next['reason']='authority_or_ownership_changed'; $next['verified_at']=null;
            }
        }
        $w=westy_workflow_for_session($pdo,(int)$w['session_id']);
        tenant_query($pdo,'UPDATE westy_repair_attempts SET state=?,reason=?,healthy_since=?,last_evidence_at=?,verified_at=? WHERE workflow_id=? AND tenant_id=? AND automation_run_id=?',
            [$next['state'],$next['reason'],$next['healthy_since'],$next['last_evidence_at'],$next['verified_at'],$w['id'],tenant_require(),$r['automation_run_id']]);
        if (in_array($next['state'],['verified','failed','recurrence'],true)) {
            westy_diag_session_close($pdo,tenant_require(),(int)$w['session_id'],
                $next['state']==='verified'?'done':'error',
                $next['state']==='verified'?'Approved repair completed with sustained monitoring of the original symptom.':null);
        }
        if ($next['state']!==$r['state']) westy_repair_event($pdo,$w,$next['state'],$next['reason']);
        if (in_array($next['state'],['verified','failed','recurrence'],true) && $w['remote_state']==='working' && $w['pending_payload']===null) {
            if ($next['state']==='verified') {
                $proof=['job_id'=>(int)$e['job_id'],'job_completed_at'=>gmdate('Y-m-d\TH:i:s\Z',strtotime($e['finished_at'].' UTC')),
                    'alert_resolved_at'=>gmdate('Y-m-d\TH:i:s\Z',strtotime($e['resolved_at'].' UTC')),'verification_method'=>'agent_job_and_alert_recovery'];
                $proof['evidence_sha256']=hash('sha256',json_encode([$r,$next,$e],JSON_THROW_ON_ERROR));
                $title=westy_repair_recipe((string)$e['rule_key'])['title'];
                westy_workflow_enqueue($pdo,$w,'resolve',$title.' completed. Fresh monitoring of the original symptom remained healthy for the full recovery window.',$proof);
            } else {
                require_once __DIR__.'/westy_hardware.php';
                $hardware=mp_hw_session_conclusion($pdo,['id'=>(int)$w['session_id']]);
                if(!$hardware)westy_workflow_enqueue($pdo,$w,'escalate','The repair did not produce verified sustained recovery. Frankie must review the saved attempt.');
            }
        }
        return $next;
    });
}

/** Passive recurrence reconciliation continues after the case is closed; it never queues device work. */
function westy_repair_recurrences(PDO $pdo): void
{
    if (!repair_execution_required($pdo)) return;
    $rows=tenant_query($pdo,"SELECT DISTINCT w.* FROM westy_repair_attempts r
        JOIN westy_alert_workflows w ON w.id=r.workflow_id AND w.tenant_id=r.tenant_id
        JOIN automation_runs ar ON ar.id=r.automation_run_id
        JOIN repair_executions ex ON ex.job_id=ar.job_id AND ex.tenant_id=r.tenant_id
        JOIN repair_observations o ON o.generation=ex.generation AND o.observed_at>r.verified_at AND o.healthy=0
        WHERE r.tenant_id=? AND w.tenant_id=? AND ex.tenant_id=? AND r.state='verified' ORDER BY w.updated_at LIMIT 50",
        [tenant_require(),tenant_require(),tenant_require()])->fetchAll(PDO::FETCH_ASSOC);
    foreach($rows as $w) westy_repair_reconcile($pdo,$w);
}

/** Historical outcomes can inform a suggestion, never an approval or execution gate. */
function westy_repair_lessons(PDO $pdo,array $w): array
{
    if (!repair_execution_required($pdo)) return [];
    return tenant_query($pdo,"SELECT r.state,r.reason,r.script_sha256,r.verified_at FROM westy_repair_attempts r
        JOIN westy_alert_workflows prior ON prior.id=r.workflow_id AND prior.tenant_id=r.tenant_id
        JOIN alerts a ON a.id=prior.alert_id AND a.agent_id=prior.agent_id
        JOIN alerts current_alert ON current_alert.id=? AND current_alert.rule_key=a.rule_key
        WHERE r.tenant_id=? AND prior.tenant_id=? AND prior.customer_id=? AND prior.id<>?
          AND r.created_at>=UTC_TIMESTAMP()-INTERVAL 30 DAY ORDER BY r.created_at DESC LIMIT 5",
        [$w['alert_id'],tenant_require(),tenant_require(),$w['customer_id'],$w['id']])->fetchAll(PDO::FETCH_ASSOC);
}
