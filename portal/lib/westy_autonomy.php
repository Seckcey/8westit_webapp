<?php
/** S0: server identity is authority; a model verdict can only narrow it. */
declare(strict_types=1);
require_once __DIR__.'/westy_workflow_policy.php';
require_once __DIR__.'/westy_probe_policy.php';
require_once __DIR__.'/westy_adaptive.php';
require_once __DIR__.'/westy_sponsor.php';

/** One effective level for decisions AND policy hashes. A supplied queue is the current
 * server-read queue, including the interval before its first session is created.
 */
function westy_autonomy_level(PDO $pdo,array $session,?array $queue=null):string
{
    try{
        if(isset($session['tenant_id'])&&(int)$session['tenant_id']!==tenant_require())return 'ask';
        if($queue===null&&!empty($session['id'])){
            $item=westy_queue_item_for_session($pdo,(int)$session['id']);
            if($item){$queue=westy_queue_get($pdo,$item['queue_id']);if(!$queue)return 'ask';}
        }
        if($queue!==null){
            if((int)$queue['tenant_id']!==tenant_require()||(int)$queue['user_id']!==(int)$session['user_id'])return 'ask';
            $unattended=westy_queue_is_automatic($pdo,$queue['id']);
        }else $unattended=!empty($session['id'])?westy_autonomy_unattended($pdo,(int)$session['id'],true):!empty($session['workflow_key']);
        if($unattended){
            $sponsor=westy_sponsor_active($pdo,$pdo->inTransaction());
            return $sponsor&&(int)$sponsor['user_id']===(int)$session['user_id']?'auto':'ask';
        }
        $level=westy_diag_fresh_level($pdo,(int)$session['user_id']);
        return in_array($level,['auto','yolo'],true)?'auto':'ask';
    }catch(Throwable $e){if(westy_stop_retryable_database_error($e))throw $e;return 'ask';}
}

/** Only proved standalone sessions are attended. Missing storage is uncertainty.
 * Attendance never widens what runs automatically (see westy_autonomy_decision). It decides only
 * how a refused step is handled: an attended session shows an approval card, and an unattended
 * one skips the update-install stage instead of stranding the case on a card nobody is watching.
 */
function westy_autonomy_unattended(PDO $pdo,int $sid,bool $strict=false):bool
{
    try{
        // Authorization callers must see errors, not confuse uncertainty with proved
        // unattended work. Lock the subqueries too: outer FOR UPDATE does not lock them.
        $lock=$strict&&$pdo->inTransaction()&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
        $q=tenant_prepare($pdo,'SELECT s.workflow_key,
            EXISTS(SELECT 1 FROM westy_alert_workflows w WHERE w.tenant_id=s.tenant_id AND w.session_id=s.id'.$lock.') AS has_workflow,
            EXISTS(SELECT 1 FROM westy_alert_queue_items i WHERE i.tenant_id=s.tenant_id AND i.session_id=s.id'.$lock.') AS has_queue
            FROM westy_diag_sessions s WHERE s.tenant_id=? AND s.id=?'.$lock);
        $q->execute([tenant_require(),$sid]);$row=$q->fetch(PDO::FETCH_ASSOC);
        if($strict&&!$row)throw new RuntimeException('Session attendance is unavailable');
        return !$row||!empty($row['workflow_key'])||(int)$row['has_workflow']!==0||(int)$row['has_queue']!==0;
    }catch(Throwable $e){if($strict)throw $e;return true;}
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
            // A saved stage comes back from MySQL JSON with its object keys reordered. Rebuild from
            // the planner's fixed key order, or the same updates would produce different bytes.
            $built=westy_adaptive_install_script(array_map(
                static fn(array $u):array=>['id'=>$u['id'],'revision'=>$u['revision'],'type'=>$u['type']],$stage['updates']));
            $class='C2-updates';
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

/** dangerous_actions_require_approval stays in the policy output for compatibility. It is a floor,
 * not a switch: a script without a server identity always needs an exact human approval.
 */
function westy_autonomy_dangerous_needs_approval(?array $policy):bool
{
    // Deliberately not `return $policy['dangerous_actions_require_approval']`: a stored false, a
    // missing key or a malformed row must never turn the approval requirement off.
    return true;
}

/** The only automatic decision. No caller-supplied class or catalog key is accepted.
 *
 * A script runs without a human only when the server can rebuild its exact bytes. That holds for
 * every session, attended or not: westy_probe_classify() is a heuristic and labels real mutations
 * read_only (`Get-Date > C:\x`, `Get-Date; C:\Temp\a.exe`, `[Diagnostics.Process]::Start(...)`),
 * so its label is never authority here. It is used below only to refuse more.
 */
function westy_autonomy_decision(string $level,string $script,?array $policy,
    bool $automaticDiagnostics,?array $review=null,?array $stage=null,bool $legacyClassifierRequired=false):string
{
    $base='prompt';
    $identity=westy_autonomy_identity($script,$stage);
    if($identity!==null&&$automaticDiagnostics&&in_array($level,['auto','yolo'],true)
        &&($identity['class']!=='C2-updates'||($policy['capabilities']['automatic_updates']??false)===true))$base='run';
    if($identity===null&&westy_autonomy_dangerous_needs_approval($policy))$base='prompt';
    // Before policy storage, standalone legacy sessions also required the classifier.
    // A newly recognized catalog identity must not turn that former prompt into run.
    // Compiled plans already carried a read_only override in the original driver.
    if($legacyClassifierRequired&&!str_starts_with($identity['key']??'','plan:')
        &&(westy_probe_classify($script)['class']??'unknown')!=='read_only')$base='prompt';
    return westy_autonomy_review_gate($base,$review);
}

/** Fresh policy and level at every decision, reservation, claim and start. */
function westy_autonomy_gate(PDO $pdo,array $session,string $script,?array $saved,bool $terminal):string
{
    try{
        $policy=westy_policy_read($pdo,$pdo->inTransaction());
        return westy_autonomy_decision(westy_autonomy_level($pdo,$session),$script,
            $policy,westy_policy_allows($pdo,'automatic_diagnostics'),
            $saved['review']??($terminal?['decision'=>'approval','review_available'=>false]:null),$saved['stage']??null,
            !$terminal&&$policy===null&&westy_workflow_for_session($pdo,(int)$session['id'])===null);
    }catch(Throwable $e){if(westy_stop_retryable_database_error($e))throw $e;return 'prompt';}
}
