<?php
/** Delivery-time Stop fence; cancellation is a separate, post-commit best effort. */
declare(strict_types=1);

/** A transient lock failure must reach the transaction owner, never become a durable refusal. */
function westy_stop_retryable_database_error(Throwable $error):bool
{
    return $error instanceof PDOException
        &&((string)$error->getCode()==='40001'||($error->errorInfo[0]??null)==='40001'
            ||in_array((int)($error->errorInfo[1]??0),[1213,1205],true));
}

function westy_stop_missing_table(PDO $pdo,PDOException $e):bool
{
    return ($e->errorInfo[1]??null)===1146
        ||($pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'&&str_contains($e->getMessage(),'no such table'));
}
function westy_stop_lock(PDO $pdo):string
{
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':'';
}
/** Only the role executing an unattended session can stop its delivery. */
function westy_stop_role(PDO $pdo,array $session):bool
{
    try{
        require_once __DIR__.'/ai_staff.php';
        if(!ai_staff_installed($pdo))return false;
        // A shared, current read (see ai_staff_share_lock): a Stop committed before this is always seen.
        $actor=ai_staff_actor_for_session($pdo,$session,$pdo->inTransaction());
        if(!$actor)return false;
        return ($actor['status']??null)!=='active'||(isset($session['ai_staff_id'])&&(int)$session['ai_staff_id']!==(int)$actor['id']);
    }catch(Throwable $e){if(westy_stop_retryable_database_error($e))throw $e;return true;}
}
/** Current execution locks, before client policy, sponsor, staff and caps. The outer delivery owns
 * the tenant/device transaction. Repeating this prefix in that transaction takes no new late locks.
 * The existing client ownership lock also precedes policy: settings take user -> client -> policy.
 */
function westy_client_policy_context(PDO $pdo,array $session,bool $readSource=false):array
{
    $tid=tenant_require();
    // As in westy_autonomy_level(): a session array that names another MSP is refused; one that
    // names none is read under the current MSP, which every query below is scoped to.
    if(isset($session['tenant_id'])&&(int)$session['tenant_id']!==$tid)throw new RuntimeException('Client policy belongs to another MSP');
    $lock=$pdo->inTransaction()?westy_stop_lock($pdo):'';
    $agent=$pdo->prepare('SELECT client_id FROM agents WHERE tenant_id=? AND id=?'.$lock);
    $agent->execute([$tid,$session['agent_id']??0]);$client=$agent->fetchColumn();
    if($client===false)throw new RuntimeException('Client policy device unavailable');
    // agents.client_id is nullable. A computer with no client has no client policy: it keeps the
    // built-in defaults and no client Stop applies, exactly as before this table existed.
    $client=$client===null?null:(int)$client;
    if($client!==null&&($client<1||!tenant_query($pdo,'SELECT id FROM clients WHERE tenant_id=? AND id=?',[$tid,$client])->fetchColumn()))
        throw new RuntimeException('Client policy client unavailable');
    if(($readSource||$pdo->inTransaction())&&!empty($session['id'])){
        $current=tenant_query($pdo,'SELECT * FROM westy_diag_sessions WHERE tenant_id=? AND id=?'.$lock,[$tid,$session['id']])->fetch(PDO::FETCH_ASSOC);
        if(!$current||(int)$current['agent_id']!==(int)$session['agent_id']||(int)$current['user_id']!==(int)$session['user_id'])
            throw new RuntimeException('Client policy session changed');
        if($pdo->inTransaction()){
            tenant_query($pdo,'SELECT id FROM users WHERE tenant_id=? AND id=?'.$lock,[$tid,$current['user_id']])->fetchColumn();
            if($client!==null)tenant_query($pdo,'SELECT id FROM clients WHERE tenant_id=? AND id=?'.$lock,[$tid,$client])->fetchColumn();
        }
    }
    $source=null;
    if($readSource||($pdo->inTransaction()&&!empty($session['id']))){
        try{
            $source=westy_session_queue_source($pdo,$session);
            if($source===null&&$readSource)$source=westy_autonomy_unqueued_source($pdo,$session);
            if($pdo->inTransaction()&&!empty($session['id'])&&westy_policy_installed($pdo))
                tenant_query($pdo,'SELECT stopped FROM westy_automatic_intake WHERE tenant_id=?'.$lock,[$tid])->fetchColumn();
        }catch(Throwable $e){
            if(!$readSource||westy_stop_retryable_database_error($e))throw $e;
            // Still read the client row: a readable Stop wins over an unknown source.
            $source=null;
        }
    }
    return ['client_id'=>$client,'source'=>$source];
}

/** Lock the session's item, queue and origin before judging queue ownership. Only the level
 * reader accepts a supplied server-read queue before its first session is created.
 */
function westy_session_queue_source(PDO $pdo,array $session,?array $queue=null):?string
{
    $sid=(int)($session['id']??0);
    if($queue===null&&$sid>0){
        $item=westy_queue_item_for_session($pdo,$sid);
        if($item){
            $queue=westy_queue_get($pdo,$item['queue_id']);
            if(!$queue)return 'unavailable';
        }
    }
    if($queue===null)return null;
    if((int)$queue['tenant_id']!==tenant_require())return 'unavailable';
    $source=westy_queue_is_automatic($pdo,$queue['id'])?'automatic_queue':'personal';
    return (int)$queue['user_id']===(int)$session['user_id']?$source:'unavailable';
}

/** The one row reader used by Stop, effective levels, settings and review hashes. Only a missing
 * table is a deployment compatibility state. Missing columns and other errors are not defaults.
 * A null client (a computer assigned to no client) has no row and is never queried.
 */
function westy_client_policy_row(PDO $pdo,?int $client,bool $lock=true):array
{
    if($client===null)return ['client_id'=>null,'row'=>null,'installed'=>true];
    try{
        $q=tenant_query($pdo,'SELECT tenant_id,client_id,level_c0,level_c1,level_c2_updates,level_c2,level_c3,level_c4,revision,
            stopped_at,stopped_by,updates_paused_at,updates_paused_until,updates_paused_by,updates_stopped_at,updates_stopped_by,
            updated_by,reason,updated_at FROM client_autonomy_policies WHERE tenant_id=? AND client_id=?'
            .($lock&&$pdo->inTransaction()?westy_stop_lock($pdo):''),[tenant_require(),$client]);
        return ['client_id'=>$client,'row'=>$q->fetch(PDO::FETCH_ASSOC)?:null,'installed'=>true];
    }catch(PDOException $e){
        if(westy_stop_retryable_database_error($e))throw $e;
        if(!westy_stop_missing_table($pdo,$e))throw $e;
        return ['client_id'=>$client,'row'=>null,'installed'=>false];
    }
}
function westy_client_policy_read(PDO $pdo,array $session,bool $readSource=false):array
{
    $context=westy_client_policy_context($pdo,$session,$readSource);
    return westy_client_policy_row($pdo,$context['client_id'])+$context;
}
function westy_stop_client(PDO $pdo,array $session):bool
{
    try{return (westy_client_policy_read($pdo,$session)['row']['stopped_at']??null)!==null;}
    catch(Throwable $e){if(westy_stop_retryable_database_error($e))throw $e;return true;}
}
function westy_stop_config():bool
{
    try{$config=cfg('ai_staff',null);return $config!==null&&(!is_array($config)||($config['enabled']??null)===false);}
    catch(Throwable $e){if(westy_stop_retryable_database_error($e))throw $e;return true;}
}

/** null permits further authorization, never grants execution. Requires current locking reads. */
function westy_stop_fence(PDO $pdo,array $session):?string
{
    require_once __DIR__.'/westy_autonomy.php';
    try{
        if(!$pdo->inTransaction()||(int)($session['tenant_id']??0)!==tenant_require())return 'stop_unavailable';
        if(westy_stop_config())return 'staff_stopped';
        if(westy_stop_client($pdo,$session))return 'client_stopped';
        $suffix=westy_stop_lock($pdo);
        $item=westy_queue_item_for_session($pdo,(int)$session['id']);
        if(!$item&&!westy_autonomy_unattended($pdo,(int)$session['id'],true))return null;
        $automatic=true;
        if($item){
            $queue=tenant_query($pdo,'SELECT status FROM westy_alert_queues WHERE tenant_id=? AND id=?'.$suffix,[tenant_require(),$item['queue_id']])->fetchColumn();
            if($queue!=='running'||$item['status']!=='active')return 'queue_stopped';
            $automatic=westy_queue_is_automatic($pdo,$item['queue_id']);
        }
        if($automatic){
            $stopped=tenant_query($pdo,'SELECT stopped FROM westy_automatic_intake WHERE tenant_id=?'.$suffix,[tenant_require()])->fetchColumn();
            if($stopped!==false&&(string)$stopped!=='0')return 'intake_stopped';
        }
        // Staff rows are last: queue, intake, session and user authority are already locked.
        return westy_stop_role($pdo,$session)?'role_stopped':null;
    }catch(Throwable $e){if(westy_stop_retryable_database_error($e))throw $e;return 'stop_unavailable';}
}

/** Retained queue state keeps late endpoint success from undoing Stop, even before cancellation
 * reaches the device or after event pruning.
 * This also holds an already-unknown action in that stopped queue for human review.
 */
function westy_stop_native_marked(PDO $pdo,array $row):bool
{
    if(empty($row['staff_session_id'])||!in_array($row['state'],['queued','claimed','running','unknown','cancelled'],true))return false;
    return tenant_query($pdo,"SELECT q.id FROM westy_alert_queues q JOIN westy_alert_queue_items i ON i.queue_id=q.id AND i.tenant_id=q.tenant_id
        WHERE q.tenant_id=? AND i.tenant_id=? AND i.session_id=? AND q.status IN ('stopping','stopped')".westy_stop_lock($pdo),
        [tenant_require(),tenant_require(),$row['staff_session_id']])->fetchColumn()!==false;
}

/** Own transaction, agent first; NEVER inside the queue Stop transaction (ST-8). */
function westy_stop_cancel(PDO $pdo,array $item):array
{
    if($pdo->inTransaction())throw new LogicException('Stop cancellation requires its own transaction');
    $counts=['receipts_refused'=>0,'jobs_expired'=>0,'native_cancelled'=>0,'native_unknown'=>0,'running_uncancellable'=>0];
    $unsent=false;
    $pdo->beginTransaction();
    try{
        $agent=$pdo->prepare('SELECT id FROM agents WHERE id=? AND tenant_id=?'.westy_stop_lock($pdo));
        $agent->execute([$item['agent_id'],tenant_require()]);
        if($agent->fetchColumn()===false||(int)$item['tenant_id']!==tenant_require())throw new RuntimeException('Stop device ownership changed');
        if(westy_queue_mac_services($pdo,$item)){
            require_once __DIR__.'/westy_mac_services.php';
            if(westy_mac_services_cancel($pdo,$item,expired:$expired)){
                ++$counts['receipts_refused'];++$counts['native_cancelled'];
            }
            if($expired)++$counts['jobs_expired'];
        }
        $rows=tenant_query($pdo,'SELECT r.*,j.status FROM jobs j JOIN repair_executions r ON r.job_id=j.id AND r.agent_id=j.agent_id
            WHERE r.tenant_id=? AND r.session_id=? AND r.agent_id=?'.westy_stop_lock($pdo),
            [tenant_require(),$item['session_id'],$item['agent_id']])->fetchAll(PDO::FETCH_ASSOC);
        require_once __DIR__.'/endpoint_shell_alert.php';
        foreach($rows as $r){
            script_runs_assert_legacy_job($pdo,(int)$r['job_id'],(int)$item['agent_id']);
            $native=endpoint_shell_alert_for_job($pdo,(int)$item['agent_id'],(int)$r['job_id'],true);
            if($native&&in_array($native['state'],['queued','claimed','running'],true)){
                $state=$native['state']==='running'?'unknown':'cancelled';
                endpoint_shell_terminate($pdo,$native,$state,'shell_westy_stopped');
                $counts[$state==='unknown'?'native_unknown':'native_cancelled']++;
                if($r['delivered_at']===null&&$r['refused_at']===null)$counts['receipts_refused']++;
                if(in_array($r['status'],['queued','running'],true))$counts['jobs_expired']++;
            }elseif($r['delivered_at']===null&&$r['refused_at']===null){
                // Counted here and cancelled below. The Stop is already committed, so no claim
                // can deliver this receipt in between: the fence refuses it.
                $unsent=true;$counts['receipts_refused']++;
                if($r['status']==='queued')$counts['jobs_expired']++;
            }elseif(!$native&&$r['status']==='running')$counts['running_uncancellable']++;
        }
        $pdo->commit();
        // One reviewed writer expires unsent jobs (script_run_writers.json): the same sweep cron
        // runs for a stopping item. It takes the tenant lock first, so it runs after this commit.
        if($unsent)westy_queue_unsettled($pdo,$item,true);
        return $counts;
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw $e;}
}

/** A failed sweep never rolls back or reports failure of the already committed Stop. */
function westy_stop_cancel_queue(PDO $pdo,string $queue,int $actor):void
{
    $counts=['items'=>0,'failures'=>0,'receipts_refused'=>0,'jobs_expired'=>0,'native_cancelled'=>0,'native_unknown'=>0,'running_uncancellable'=>0];
    try{
        $items=tenant_query($pdo,'SELECT * FROM westy_alert_queue_items WHERE tenant_id=? AND queue_id=? AND session_id IS NOT NULL ORDER BY id',[tenant_require(),$queue])->fetchAll(PDO::FETCH_ASSOC);
        foreach($items as $item){
            $counts['items']++;
            try{foreach(westy_stop_cancel($pdo,$item) as $key=>$count)$counts[$key]+=$count;}
            catch(Throwable){$counts['failures']++;error_log('[milepost] Westy Stop cancellation deferred for item '.(int)$item['id']);}
        }
    }catch(Throwable){$counts['failures']++;error_log('[milepost] Westy Stop cancellation sweep deferred for tenant '.tenant_require());}
    try{mp_audit_write($pdo,tenant_require(),$actor,null,'westy_stop_cancelled','queue='.$queue.' '.json_encode($counts,JSON_THROW_ON_ERROR),'',true);}
    catch(Throwable){error_log('[milepost] Westy Stop cancellation audit unavailable for tenant '.tenant_require());}
}
