<?php
/** S0: server identity is authority; a model verdict can only narrow it. */
declare(strict_types=1);
require_once __DIR__.'/westy_workflow_policy.php';
require_once __DIR__.'/westy_probe_policy.php';
require_once __DIR__.'/westy_adaptive.php';

/** Only proved standalone sessions are attended. Missing storage is uncertainty. */
function westy_autonomy_unattended(PDO $pdo,int $sid):bool
{
    try{
        $q=tenant_prepare($pdo,'SELECT s.workflow_key,
            EXISTS(SELECT 1 FROM westy_alert_workflows w WHERE w.tenant_id=s.tenant_id AND w.session_id=s.id) AS has_workflow,
            EXISTS(SELECT 1 FROM westy_alert_queue_items i WHERE i.tenant_id=s.tenant_id AND i.session_id=s.id) AS has_queue
            FROM westy_diag_sessions s WHERE s.tenant_id=? AND s.id=?');
        $q->execute([tenant_require(),$sid]);$row=$q->fetch(PDO::FETCH_ASSOC);
        return !$row||!empty($row['workflow_key'])||(int)$row['has_workflow']!==0||(int)$row['has_queue']!==0;
    }catch(Throwable){return true;}
}

/** Rebuild exact server bytes. Stage names, model prose and classifier labels are not identities.
 * Recipes retain their separate existing dispatcher/approval rules; matching their text here
 * would bypass those rules. The adaptive preparation entries are the existing server catalog.
 */
function westy_autonomy_identity(string $script,?array $stage=null):?array
{
    if($stage!==null&&in_array($stage['name']??null,['assess','recheck_updates','install_updates'],true)){
        if(!endpoint_terminal_staff_stage($stage))return null;
        $name=$stage['name'];
        if($name==='install_updates'){
            if(!$stage['updates']||$stage['timeout_seconds']!==3600)return null;
            $built=westy_adaptive_install_script($stage['updates']);$class='C2-updates';
        }else{
            if($stage['updates']!==[]||$stage['timeout_seconds']!==300)return null;
            $built=westy_adaptive_assessment_script($name);$class='read_only';
        }
        return hash_equals($built,$script)?['key'=>'adaptive:'.$name,'script'=>$built,'class'=>$class]:null;
    }
    foreach(westy_workflow_checks() as $key=>$built)
        if(hash_equals($built,$script))return ['key'=>'check:'.$key,'script'=>$built,'class'=>'read_only'];
    $plan=endpoint_shell_script_plan($script);
    if($plan!==null){
        $built=endpoint_shell_compile($plan);
        if(hash_equals($built,$script))return ['key'=>'plan:'.hash('sha256',$built),'script'=>$built,'class'=>'read_only'];
    }
    return null;
}

/** Meet of two decisions. Missing/malformed/unavailable reviews never grant permission. */
function westy_autonomy_review_gate(string $base,?array $review):string
{
    if(!in_array($base,['run','prompt','refuse'],true))return 'refuse';
    if($base==='refuse'||($review['decision']??null)==='refuse')return 'refuse';
    if($review===null)return $base; // Existing legacy route has no reviewer.
    return $base==='run'&&($review['decision']??null)==='ordinary'&&($review['review_available']??false)===true?'run':'prompt';
}

/** The only automatic decision. No caller-supplied class or catalog key is accepted. */
function westy_autonomy_decision(string $level,string $script,bool $unattended,?array $policy,
    bool $automaticDiagnostics,?array $review=null,?array $stage=null,bool $legacyReadOnly=false,bool $legacyClassifierRequired=false):string
{
    $base='prompt';
    $identity=westy_autonomy_identity($script,$stage);
    $class=$identity['class']??(westy_probe_classify($script)['class']??'unknown');
    // Read the compatibility rule and clamp attempts to disable the mandatory floor.
    $dangerousApproval=$policy['dangerous_actions_require_approval']??true;
    if($dangerousApproval!==true)$dangerousApproval=true;
    if($automaticDiagnostics&&in_array($level,['auto','yolo'],true)){
        if($identity!==null){
            if($class!=='C2-updates'||($policy['capabilities']['automatic_updates']??false)===true)$base='run';
        }elseif(!$unattended&&$legacyReadOnly&&$class==='read_only'&&$stage===null){
            $base='run';
        }
    }
    if($identity===null&&$dangerousApproval&&$class!=='read_only')$base='prompt';
    // Before policy storage, standalone legacy sessions also required the classifier.
    // A newly recognized catalog identity must not turn that former prompt into run.
    // Compiled plans already carried a read_only override in the original driver.
    if($legacyClassifierRequired&&!str_starts_with($identity['key']??'','plan:')
        &&(westy_probe_classify($script)['class']??'unknown')!=='read_only')$base='prompt';
    return westy_autonomy_review_gate($base,$review);
}

/** Fresh policy and DB attendance at every decision, reservation, claim and start. */
function westy_autonomy_gate(PDO $pdo,array $session,string $script,?array $saved,bool $terminal):string
{
    try{
        $policy=westy_policy_read($pdo,$pdo->inTransaction());
        return westy_autonomy_decision(westy_diag_fresh_level($pdo,(int)$session['user_id']),$script,
            westy_autonomy_unattended($pdo,(int)$session['id']),$policy,westy_policy_allows($pdo,'automatic_diagnostics'),
            $saved['review']??($terminal?['decision'=>'approval','review_available'=>false]:null),$saved['stage']??null,
            $terminal,!$terminal&&$policy===null&&westy_workflow_for_session($pdo,(int)$session['id'])===null);
    }catch(Throwable){return 'prompt';}
}
