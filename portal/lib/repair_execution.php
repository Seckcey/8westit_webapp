<?php
declare(strict_types=1);
require_once __DIR__ . '/script_runs.php';
require_once __DIR__.'/westy_alert_queue.php';

const MP_SHORT_JOB_RUNNING_TIMEOUT_MINUTES = 15;

/** Activation is separate from deployment and requires the additive migration first. */
function repair_execution_enabled(): bool
{
    return function_exists('cfg') && (cfg('repair_execution', [])['enabled'] ?? false) === true;
}

/** Once installed, durable ownership stays enforced even when the activation switch is turned off. */
function repair_execution_required(PDO $pdo, ?int $agentId = null): bool
{
    try { tenant_query($pdo,'SELECT generation FROM repair_executions WHERE tenant_id=? LIMIT 0',[tenant_require()]); }
    catch (PDOException $e) {
        if (!repair_execution_enabled() && ($e->errorInfo[1]??null)===1146) return false;
        throw $e;
    }
    if ($agentId === null) return true;
    require_once __DIR__.'/westy_capability_policy.php';
    if(westy_policy_read($pdo)!==null)return true;
    if (westy_queue_device_fenced($pdo,$agentId)) return true;
    $scope=cfg('repair_execution',[])['scope']??'all';
    if ($scope==='all') return true;
    if ($scope!=='internal_pilot') throw new RuntimeException('Unknown repair coordination scope');
    // This bounded rollout is anchored to the reviewed computer, not a model-editable allowlist.
    // Scope only chooses where coordination starts; it never grants execution authority.
    require_once __DIR__.'/repair_reconciliation.php';
    $pilot=repair_reconciliation_manifest();
    if (!is_int($pilot['agent_id']??null) || $pilot['agent_id']<=0) throw new RuntimeException('Repair pilot identity unavailable');
    if ($agentId===$pilot['agent_id']) return true;
    // A durable execution cannot lose its fence through a scope or tenant-binding change.
    return tenant_device_has_execution_fence($pdo,$agentId);
}

/** A real agent result is the release evidence. Expiry, timeout and worker death are not. */
function repair_execution_unsettled(array $row): bool
{
    if (!empty($row['refused_at']) && empty($row['delivered_at'])) return false;
    return !in_array($row['status'] ?? '', ['done','error'], true) || $row['exit_code'] === null;
}

/** Scheduled jobs have no personal guard actor. Under the tenant lock, fence current work only. */
function repair_execution_schedule_busy(PDO $pdo, int $agentId): bool
{
    if (!$pdo->inTransaction()) throw new LogicException('Scheduled execution requires a transaction');
    if (tenant_device_has_foreign_live_execution($pdo, $agentId)) return true;

    $tenantId = tenant_require();
    $repair = tenant_query($pdo, "SELECT 1 FROM repair_executions r
        JOIN jobs j ON j.id=r.job_id AND j.agent_id=r.agent_id
        WHERE r.tenant_id=? AND r.agent_id=? AND r.expires_at>UTC_TIMESTAMP()
          AND (r.refused_at IS NULL OR r.delivered_at IS NOT NULL)
          AND (j.status NOT IN ('done','error') OR j.exit_code IS NULL) LIMIT 1 FOR UPDATE", [$tenantId, $agentId]);
    if ($repair->fetchColumn() !== false) return true;

    require_once __DIR__ . '/endpoint_shell.php';
    if (endpoint_shell_installed($pdo)) {
        if (tenant_device_has_foreign_active_native($pdo, $agentId)) return true;
        $native = tenant_query($pdo, "SELECT 1 FROM endpoint_shell_actions
            WHERE tenant_id=? AND agent_id=? AND state IN ('queued','claimed','running')
              AND expires_at>UTC_TIMESTAMP() LIMIT 1 FOR UPDATE", [$tenantId, $agentId]);
        if ($native->fetchColumn() !== false) return true;
    }

    // Keep the same boundary as normal polling. An old running label is not a live lease.
    $recent = $pdo->prepare("SELECT 1 FROM jobs WHERE agent_id=? AND job_type IN ('powershell','cmd')
        AND status='running' AND picked_at >= UTC_TIMESTAMP() - INTERVAL " . MP_SHORT_JOB_RUNNING_TIMEOUT_MINUTES . ' MINUTE LIMIT 1 FOR UPDATE');
    $recent->execute([$agentId]);
    return $recent->fetchColumn() !== false;
}

/** Caller owns tenant then device locks. Passing false checks eligibility without retiring history. */
function repair_execution_assert_idle(PDO $pdo, int $agentId, bool $retireExpired = true, ?string $shellAction = null, ?int $shellJob = null, ?array $independent = null): void
{
    if (!$pdo->inTransaction()) throw new LogicException('Repair ownership requires a transaction');
    require_once __DIR__.'/endpoint_shell.php';
    endpoint_shell_assert_idle($pdo,$agentId,$shellAction,$independent);
    // Allow means old unresolved history does not deny this new customer request.
    // Nothing here retires, clears, replays or settles an earlier job.
    if(endpoint_execution_guard_allows($pdo,$independent))return;
    // Only an unclaimed, expired reservation can be safely retired automatically.
    if ($retireExpired) {
        require_once __DIR__.'/ai_staff.php';
        if(ai_staff_installed($pdo)){
            $expired=tenant_query($pdo,script_runs_legacy_sql($pdo,"SELECT r.* FROM repair_executions r JOIN jobs j ON j.id=r.job_id
                WHERE r.tenant_id=? AND r.agent_id=? AND r.delivered_at IS NULL AND r.refused_at IS NULL
                AND r.expires_at<=UTC_TIMESTAMP() AND j.status='queued'/*script_run_legacy*/ FOR UPDATE",'j'),[tenant_require(),$agentId])->fetchAll(PDO::FETCH_ASSOC);
            foreach($expired as $receipt)ai_staff_execution_event($pdo,$receipt,'refused','reservation_expired');
        }
        tenant_query($pdo, script_runs_legacy_sql($pdo, 'UPDATE repair_executions r JOIN jobs j ON j.id=r.job_id SET r.refused_at=UTC_TIMESTAMP(),j.status=\'expired\',j.finished_at=UTC_TIMESTAMP()
        WHERE r.tenant_id=? AND r.agent_id=? AND r.delivered_at IS NULL AND r.refused_at IS NULL AND r.expires_at<=UTC_TIMESTAMP() AND j.status=\'queued\'/*script_run_legacy*/', 'j'), [tenant_require(),$agentId]);
    }
    $q = tenant_query($pdo, 'SELECT r.*,j.status,j.exit_code,
        (r.delivered_at IS NULL AND r.refused_at IS NULL AND r.expires_at<=UTC_TIMESTAMP() AND j.status=\'queued\') AS safely_retireable
        FROM repair_executions r
        JOIN jobs j ON j.id=r.job_id AND j.agent_id=r.agent_id
        WHERE r.tenant_id=? AND r.agent_id=?
          AND (r.refused_at IS NULL OR r.delivered_at IS NOT NULL)
          AND (j.status NOT IN (\'done\',\'error\') OR j.exit_code IS NULL) ORDER BY r.generation DESC FOR UPDATE', [tenant_require(),$agentId]);
    $retireable=[];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ($shellJob!==null && (int)$r['job_id']===$shellJob) continue;
        if (!$retireExpired && (int)$r['safely_retireable']===1) { $retireable[(int)$r['job_id']]=true; continue; }
        if (repair_execution_unsettled($r)) throw new RuntimeException('Device execution requires reconciliation');
    }
    // Pre-activation jobs are equally real. A timed-out delivered job still blocks new work.
    $q = $pdo->prepare("SELECT id,status FROM jobs WHERE agent_id=? AND job_type IN ('powershell','cmd')
        AND (status IN ('queued','running') OR (status='expired' AND picked_at IS NOT NULL AND exit_code IS NULL)) FOR UPDATE");
    $q->execute([$agentId]);
    require_once __DIR__.'/repair_reconciliation.php';
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $legacy) {
        if ($shellJob!==null && (int)$legacy['id']===$shellJob) continue;
        if (!$retireExpired && $legacy['status']==='queued' && isset($retireable[(int)$legacy['id']])) continue;
        if ($legacy['status']!=='expired' || !repair_reconciliation_released($pdo,(int)$legacy['id'])) {
            throw new RuntimeException('Earlier device execution is unresolved');
        }
    }
}

final class RepairExecutionStaffRefused extends RuntimeException {}

/** Staff preferences come from the current account, never a customer actor or posted Allow flag.
 * Admission never expires, retires or settles historical execution evidence.
 */
function repair_execution_staff_assert_idle(PDO $pdo,int $agentId,int $userId,?int $sessionId=null,?int $ownJob=null,?string $ownAction=null): void
{
    if(!$pdo->inTransaction())throw new LogicException('Staff admission requires tenant/device locks');
    require_once __DIR__.'/endpoint_shell.php';
    $tid=tenant_require();
    $tenant=$pdo->prepare('SELECT status FROM tenants WHERE id=? FOR UPDATE');$tenant->execute([$tid]);
    if($tenant->fetchColumn()!=='active')throw new RepairExecutionStaffRefused('Staff tenant authority changed');
    $q=$pdo->prepare('SELECT * FROM agents WHERE id=? AND tenant_id=? AND is_archived=0 FOR UPDATE');
    $q->execute([$agentId,$tid]);$agent=$q->fetch(PDO::FETCH_ASSOC);
    $user=tenant_query($pdo,"SELECT * FROM users WHERE id=? AND tenant_id=? AND is_active=1 AND role IN ('admin','tech') FOR UPDATE",[$userId,$tid])->fetch(PDO::FETCH_ASSOC);
    if(!$agent||!$user||!empty($agent['isolated']))throw new RepairExecutionStaffRefused('Staff execution authority changed');
    $customer=tenant_query($pdo,'SELECT suite_customer_id FROM clients WHERE id=? AND tenant_id=? FOR UPDATE',[$agent['client_id']??0,$tid])->fetchColumn();
    if((int)($agent['client_id']??0)>0&&$customer===false)throw new RepairExecutionStaffRefused('Staff device assignment changed');
    if($sessionId!==null){
        $s=tenant_query($pdo,'SELECT * FROM westy_diag_sessions WHERE id=? AND tenant_id=? FOR UPDATE',[$sessionId,$tid])->fetch(PDO::FETCH_ASSOC);
        if(!$s||(int)$s['user_id']!==$userId||(int)$s['agent_id']!==$agentId
            ||!in_array($s['status'],['active','awaiting_approval'],true))throw new RepairExecutionStaffRefused('Staff session authority changed');
    }
    // Own-work exclusions require the actual immutable receipt and native binding.
    // An arbitrary job/action ID cannot suppress a different execution owner.
    if($ownJob!==null){
        $r=tenant_query($pdo,'SELECT * FROM repair_executions WHERE tenant_id=? AND agent_id=? AND job_id=? FOR UPDATE',[$tid,$agentId,$ownJob])->fetch(PDO::FETCH_ASSOC);
        $q=$pdo->prepare('SELECT * FROM jobs WHERE id=? AND agent_id=? FOR UPDATE');$q->execute([$ownJob,$agentId]);$job=$q->fetch(PDO::FETCH_ASSOC);
        if($sessionId===null||!$r||!$job||(int)$r['session_id']!==$sessionId
            ||!in_array($r['owner_kind'],['westy','automation'],true)||$job['status']!=='queued'
            ||$r['delivered_at']!==null||$r['refused_at']!==null||$r['expires_at']<=gmdate('Y-m-d H:i:s')
            ||!repair_execution_authorized($pdo,$r,$job,$agent))throw new RepairExecutionStaffRefused('Staff execution binding changed');
        require_once __DIR__.'/endpoint_shell_alert.php';
        $native=endpoint_shell_alert_for_job($pdo,$agentId,$ownJob,true);
        if($ownAction!==null){
            if(!$native||!hash_equals($native['action_id'],$ownAction)||$native['state']!=='claimed')throw new RepairExecutionStaffRefused('Staff native owner changed');
            endpoint_shell_alert_binding($pdo,$native);
        }elseif($native!==null||str_starts_with($r['owner_token'],'native:'))throw new RepairExecutionStaffRefused('Native execution owner required');
    }elseif($ownAction!==null)throw new RepairExecutionStaffRefused('Staff native receipt required');
    $subject=$user['suite_subject']??null;
    $allow=$subject===null||$subject===''||(int)($agent['client_id']??0)<1
        ?true:endpoint_execution_guard_subject_allows($pdo,(int)$agent['client_id'],(string)$subject);
    if(tenant_device_has_foreign_live_execution($pdo,$agentId))throw new RepairExecutionStaffRefused('Device execution lease is active');
    if(endpoint_shell_installed($pdo)){
        if(tenant_device_has_foreign_active_native($pdo,$agentId))throw new RepairExecutionStaffRefused('Device execution is active');
        $rows=tenant_query($pdo,"SELECT action_id,state,mode,expires_at FROM endpoint_shell_actions WHERE tenant_id=? AND agent_id=?
            AND state IN ('queued','claimed','running','unknown') FOR UPDATE",[$tid,$agentId])->fetchAll(PDO::FETCH_ASSOC);
        foreach($rows as $row){
            if($ownAction!==null&&hash_equals($row['action_id'],$ownAction))continue;
            if($row['state']!=='unknown'&&$row['expires_at']>gmdate('Y-m-d H:i:s'))throw new RepairExecutionStaffRefused('Device execution is active');
            // Match existing expiry semantics without changing the historical row:
            // expired running is uncertain; expired queued/claimed is unstarted.
            if(!$allow&&$row['mode']==='script'&&in_array($row['state'],['running','unknown'],true))
                throw new RepairExecutionStaffRefused('Execution guard Deny requires reconciliation');
        }
    }
    $q=$pdo->prepare("SELECT id,status FROM jobs WHERE agent_id=? AND job_type IN ('powershell','cmd')
        AND (status IN ('queued','running') OR (status='expired' AND picked_at IS NOT NULL AND exit_code IS NULL)) FOR UPDATE");
    $q->execute([$agentId]);
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $job){
        if($ownJob!==null&&(int)$job['id']===$ownJob)continue;
        if($job['status']!=='expired')throw new RepairExecutionStaffRefused('Device execution is active');
        if(!$allow){
            require_once __DIR__.'/repair_reconciliation.php';
            if(!repair_reconciliation_released($pdo,(int)$job['id']))throw new RepairExecutionStaffRefused('Execution guard Deny requires reconciliation');
        }
    }
    $rows=tenant_query($pdo,"SELECT r.*,j.status,j.exit_code FROM repair_executions r
        JOIN jobs j ON j.id=r.job_id AND j.agent_id=r.agent_id WHERE r.tenant_id=? AND r.agent_id=?
        AND (r.refused_at IS NULL OR r.delivered_at IS NOT NULL)
        AND (j.status NOT IN ('done','error') OR j.exit_code IS NULL) FOR UPDATE",[$tid,$agentId])->fetchAll(PDO::FETCH_ASSOC);
    foreach($rows as $row){
        if($ownJob!==null&&(int)$row['job_id']===$ownJob)continue;
        if(!repair_execution_unsettled($row))continue;
        if($row['expires_at']>gmdate('Y-m-d H:i:s'))throw new RepairExecutionStaffRefused('Device execution lease is active');
        if(!$allow)throw new RepairExecutionStaffRefused('Execution guard Deny requires reconciliation');
    }
}

/** Resolve the sponsor from a current database session at mint, claim and native start. */
function repair_execution_staff_session_idle(PDO $pdo,int $agentId,int $sessionId,?int $ownJob=null,?string $ownAction=null): void
{
    if(!$pdo->inTransaction())throw new LogicException('Staff admission requires a transaction');
    $s=tenant_query($pdo,'SELECT user_id FROM westy_diag_sessions WHERE id=? AND tenant_id=? AND agent_id=? FOR UPDATE',[$sessionId,tenant_require(),$agentId])->fetch(PDO::FETCH_ASSOC);
    if(!$s)throw new RepairExecutionStaffRefused('Staff session authority changed');
    repair_execution_staff_assert_idle($pdo,$agentId,(int)$s['user_id'],$sessionId,$ownJob,$ownAction);
}

function repair_execution_reserve(PDO $pdo, int $agentId, int $jobId, string $payload, array $context): void
{
    require_once __DIR__.'/ai_staff.php';
    if (script_runs_job_is_linked($pdo, $jobId, $agentId)) {
        if (!class_exists('ScriptRunAdmission', false) || ScriptRunAdmission::current($pdo) === null) {
            throw new ScriptRunLinkedJob('Linked job requires the ordered saved-run reservation');
        }
        require_once __DIR__ . '/script_run_admission.php';
        script_run_reserve($pdo, $agentId, $jobId, $payload, $context);
        return;
    }
    if(!empty($context['session_id'])){
        require_once __DIR__.'/westy_autonomy.php';
        $session=westy_diag_session_get($pdo,tenant_require(),(int)$context['session_id']);
        if(!$session)throw new RuntimeException('Execution session unavailable');
        westy_client_policy_context($pdo,$session);
    }
    $q=$pdo->prepare('SELECT client_id FROM agents WHERE id=? AND tenant_id=? FOR UPDATE');
    $q->execute([$agentId,tenant_require()]);
    $client=$q->fetchColumn();
    $customerQuery=tenant_query($pdo,'SELECT suite_customer_id FROM clients WHERE id=? AND tenant_id=? FOR UPDATE',[$client?:0,tenant_require()]);
    $customer=$customerQuery->fetchColumn()?:null;
    $kind=$context['kind']??'operator';
    if (!in_array($kind,['automation','schedule','westy','operator'],true)) throw new InvalidArgumentException('Invalid execution owner');
    $snapshot=['job_id'=>$jobId,'client_id'=>$client?:null,'customer_id'=>$customer,'script_sha256'=>hash('sha256',$payload),'owner_kind'=>$kind,'subject_id'=>$context['subject_id']??null,'session_id'=>$context['session_id']??null,'approval_fingerprint'=>$context['fingerprint']??null];
    // The run already exists in this transaction, but receives its job link only
    // after enqueue succeeds. This server-only hint is never stored or used at claim.
    $reservationRun=$context['automation_run_id']??null;
    if($reservationRun!==null&&(!is_int($reservationRun)||$reservationRun<1))throw new RuntimeException('Invalid automation origin');
    $agentQuery=$pdo->prepare('SELECT * FROM agents WHERE id=? AND tenant_id=? FOR UPDATE');
    $agentQuery->execute([$agentId,tenant_require()]);
    if (!repair_execution_authorized($pdo,$snapshot,['id'=>$jobId,'payload'=>$payload],$agentQuery->fetch(PDO::FETCH_ASSOC),$reservationRun)) throw new RuntimeException('Execution authority changed before queueing');
    ai_staff_insert($pdo, 'INSERT INTO repair_executions
        (tenant_id,agent_id,client_id,customer_id,job_id,owner_token,owner_kind,subject_id,session_id,script_sha256,approval_fingerprint,expires_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
        [tenant_require(),$agentId,$client?:null,$customer,$jobId,bin2hex(random_bytes(32)),$kind,
         $context['subject_id']??null,$context['session_id']??null,hash('sha256',$payload),
         $context['fingerprint']??null,gmdate('Y-m-d H:i:s',time()+300)]);
    $generation=(int)$pdo->lastInsertId();
    westy_queue_bind_execution($pdo,$context,$jobId,$payload);
    ai_staff_execution_event($pdo,$snapshot+['tenant_id'=>tenant_require(),'agent_id'=>$agentId,'generation'=>$generation,
        'ai_staff_id'=>ai_staff_stamp($pdo,tenant_require())],'reserved');
}

/** Current locking reads: a repeatable-read snapshot cannot preserve a revoked staff permission. */
function repair_execution_session_authorized(PDO $pdo, int $sid, int $agentId, bool $automatic, ?int $probeId=null): bool
{
    require_once __DIR__.'/westy_diag_driver.php';
    require_once __DIR__.'/westy_stop.php';
    if(!$pdo->inTransaction())return false;
    try{
    $device=$pdo->prepare('SELECT id FROM agents WHERE tenant_id=? AND id=? FOR UPDATE');
    $device->execute([tenant_require(),$agentId]);if(!$device->fetchColumn())return false;
    $s=tenant_query($pdo,'SELECT * FROM westy_diag_sessions WHERE id=? AND tenant_id=? FOR UPDATE',[$sid,tenant_require()])->fetch(PDO::FETCH_ASSOC);
    if (!$s || (int)$s['agent_id']!==$agentId || !in_array($s['status'],['active','awaiting_approval'],true)) return false;
    $actor=tenant_query($pdo,"SELECT * FROM users WHERE id=? AND tenant_id=? AND is_active=1 AND role IN ('admin','tech') FOR UPDATE",[$s['user_id'],tenant_require()])->fetch(PDO::FETCH_ASSOC);
    if (!$actor || westy_stop_fence($pdo,$s)!==null) return false;
    if($probeId!==null){
        $probe=$pdo->prepare('SELECT * FROM westy_diag_probes WHERE id=? AND session_id=? FOR UPDATE');
        $probe->execute([$probeId,$sid]);$probeRow=$probe->fetch(PDO::FETCH_ASSOC);$decision=$probeRow['decision']??null;
        if(!in_array($decision,['auto','approved'],true))return false;
        if(!westy_autonomy_probe_enabled($pdo,$s,$probeRow))return false;
        $automatic=$automatic||$decision==='auto';
    }
    $level=westy_autonomy_level($pdo,$s); // Locks and rechecks the current sponsor, including at delivery.
    if (!westy_policy_allows($pdo,'diagnostics')||!ai_enabled() || ($automatic && $level!=='auto')) return false;
    $decisions=mp_lock_decisions($pdo,'assistant',MP_ASSISTANT_SUBJECT_ID);$fingerprint=ai_assistant_fingerprint(ai_assistant_material());
    $state=function_exists('ai_assistant_resolve_decisions')?ai_assistant_resolve_decisions($decisions,$fingerprint):automation_approval_resolve($decisions,$fingerprint);
    if ($state!==MP_APPROVAL_APPROVED) return false;
    return westy_workflow_can_work($pdo,$sid);
    }catch(Throwable $e){if(westy_stop_retryable_database_error($e))throw $e;return false;}
}

/** Only the actual originating case grants or withholds case authority.
 * Queue reservation and the exclusive device execution lease remain separate.
 */
function repair_execution_origin_authorized(PDO $pdo,array $r,array $job,array $agent,?int $reservationRun=null): bool
{
    $jobId=(int)($job['id']??$r['job_id']??0);
    if($jobId<1||isset($r['job_id'])&&(int)$r['job_id']!==$jobId)return false;
    $where=$reservationRun===null?'ar.job_id=?':'ar.id=? AND ar.job_id IS NULL';
    $rows=tenant_query($pdo,'SELECT ar.*,al.agent_id AS alert_agent
        FROM automation_runs ar JOIN automations a ON a.id=ar.automation_id
        JOIN alerts al ON al.id=ar.alert_id
        WHERE a.tenant_id=? AND '.$where.' ORDER BY ar.id LIMIT 2 FOR UPDATE',
        [tenant_require(),$reservationRun??$jobId])->fetchAll(PDO::FETCH_ASSOC);
    if(count($rows)!==1||(int)$rows[0]['automation_id']!==(int)$r['subject_id']
        ||(int)$rows[0]['agent_id']!==(int)$agent['id']||(int)$rows[0]['alert_agent']!==(int)$agent['id'])return false;
    require_once __DIR__.'/westy_workflow.php';
    $w=tenant_query($pdo,'SELECT * FROM westy_alert_workflows WHERE tenant_id=? AND alert_id=? FOR UPDATE',
        [tenant_require(),$rows[0]['alert_id']])->fetch(PDO::FETCH_ASSOC);
    if(!empty($r['session_id'])&&(!$w||(int)$w['session_id']!==(int)$r['session_id']))return false;
    // A successor is authorized by its accepted current grant and exact parent,
    // including at delivery. The original empty-key identity stays compatible
    // with an absent/partial migration and never borrows a continuation grant.
    try{
        $successor=empty($r['session_id'])?null:westy_repair_successor_context($pdo,(int)$r['session_id']);
        $run=$rows[0];
        if($successor===null){
            if(($run['attempt_key']??'')!==''||($run['predecessor_run_id']??null)!==null)return false;
        }elseif(($run['attempt_key']??null)!==$successor['attempt_key']
            ||(int)($run['predecessor_run_id']??0)!==$successor['predecessor_run_id']
            ||(int)$run['automation_id']!==$successor['automation_id']
            ||(int)$run['id']===$successor['predecessor_run_id'])return false;
        if($successor!==null&&$reservationRun===null){
            $attempt=westy_repair_current_attempt($pdo,$w,true);
            if(!$attempt||(int)$attempt['automation_run_id']!==(int)$run['id']
                ||!hash_equals($attempt['script_sha256'],$r['script_sha256']))return false;
        }
    }catch(RuntimeException $e){
        // This runs before the session check loads the helper, so load it here.
        require_once __DIR__.'/westy_stop.php';
        if(westy_stop_retryable_database_error($e))throw $e;return false;
    }
    return !$w||((int)$w['agent_id']===(int)$agent['id']&&westy_workflow_can_work($pdo,(int)$w['session_id']));
}

/** Current exact approval and scope; the saved body is never replaced by a newer script. */
function repair_execution_authorized(PDO $pdo, array $r, array $job, array $agent,?int $reservationRun=null): bool
{
    if (script_runs_job_is_linked($pdo, (int)($job['id'] ?? 0), (int)$agent['id'])) {
        if (!class_exists('ScriptRunAdmission', false) || ScriptRunAdmission::current($pdo) === null) return false;
        require_once __DIR__ . '/script_run_admission.php';
        return saved_script_command_authorized($pdo, $r, $job, $agent);
    }
    // A cold authenticated agent poll has not loaded the cron driver. Queue
    // approval already needs its staff/assistant/workflow authority helpers.
    if(!empty($r['session_id']))require_once __DIR__.'/westy_diag_driver.php';
    if(!empty($r['session_id'])){
        try{
            $session=westy_diag_session_get($pdo,tenant_require(),(int)$r['session_id']);
            if(!$session)return false;
            westy_client_policy_context($pdo,$session);
        }catch(Throwable $e){if(westy_stop_retryable_database_error($e))throw $e;return false;}
    }
    if (!westy_queue_execution_approval($pdo,$r,$job)) return false;
    if ((int)($agent['client_id']??0)!==(int)($r['client_id']??0) || !empty($agent['isolated'])) return false;
    $cq=tenant_query($pdo,'SELECT suite_customer_id FROM clients WHERE id=? AND tenant_id=? FOR UPDATE',[$agent['client_id']??0,tenant_require()]);
    if (($cq->fetchColumn()?:null)!==($r['customer_id']??null)) return false;
    if (!hash_equals($r['script_sha256'],hash('sha256',(string)$job['payload']))) return false;
    if(is_file(__DIR__.'/westy_cleanup_stop.php')){
        require_once __DIR__.'/westy_cleanup_stop.php';
        if(mp_cleanup_payload_stopped($pdo,(int)$agent['id'],(string)$job['payload']))return false;
    }
    $kind=$r['owner_kind'];
    if($kind==='operator'&&($r['subject_id']??null)!==null){
        require_once __DIR__.'/manual_admin_commands.php';
        return manual_admin_command_authorized($pdo,$r,$job,$agent);
    }
    if (in_array($kind,['automation','schedule','westy'],true) && !repair_execution_enabled()) return false;
    // A customer receipt uses an impossible legacy automation identity. Older releases refuse it
    // as automation 0; the existing durable device fence still forces claim-time authorization.
    if ($kind==='automation' && array_key_exists('subject_id',$r) && $r['subject_id']===null
        && array_key_exists('session_id',$r) && $r['session_id']===null) {
        require_once __DIR__.'/customer_device_operations.php';
        return mp_co_execution_authorized($pdo,$r,$job,$agent);
    }
    if (in_array($kind,['automation','schedule'],true)) {
        require_once __DIR__.'/automation.php';
        require_once __DIR__.'/automation_approval.php';
        $subject=mp_lock_row($pdo,$kind==='automation'?'automations':'script_schedules',(int)$r['subject_id']);
        if (!$subject || empty($subject['is_enabled']) || !($kind==='automation'?automation_enabled():scheduled_scripts_enabled())) return false;
        $script=mp_lock_row($pdo,'scripts',(int)$subject['script_id']);
        if (!$script || !hash_equals($r['script_sha256'],hash('sha256',$script['body']))
            || !hash_equals((string)$r['approval_fingerprint'],mp_locked_fingerprint($kind,$subject,$script))
            || automation_approval_subject_state($kind,$subject,$script,mp_lock_decisions($pdo,$kind,(int)$subject['id']))!==MP_APPROVAL_APPROVED
            || automation_approval_script_state($script,mp_lock_decisions($pdo,'script',(int)$script['id']))!==MP_APPROVAL_APPROVED
            || !self_healing_v2_scope_matches($subject,$agent)) return false;
        $windows=tenant_query($pdo,'SELECT * FROM maintenance_windows WHERE tenant_id=? AND is_enabled=1 FOR UPDATE',[tenant_require()])->fetchAll(PDO::FETCH_ASSOC);
        foreach ($windows as $window) if (self_healing_v2_scope_matches($window,$agent) && self_healing_v2_window_active($window,time())) return false;
        // A schedule has no originating alert. An automation has exactly one
        // durable run origin; unrelated historical cases cannot veto new work.
        if($kind==='automation'&&!repair_execution_origin_authorized($pdo,$r,$job,$agent,$reservationRun))return false;
    }
    if (!empty($r['session_id'])) {
        require_once __DIR__.'/westy_diag_driver.php';
        $s=westy_diag_session_get($pdo,tenant_require(),(int)$r['session_id']);
        $automatic=$kind==='automation'&&!westy_repair_exact_approval($pdo,(int)$r['session_id'],$subject,$script,(int)$job['id']);
        if (!$s || !repair_execution_session_authorized($pdo,(int)$s['id'],(int)$agent['id'],$automatic,$kind==='westy'?(int)$r['subject_id']:null)) return false;
        if ($kind==='westy') {
            $q=$pdo->prepare('SELECT * FROM westy_diag_probes WHERE id=? AND session_id=? FOR UPDATE');
            $q->execute([(int)$r['subject_id'],(int)$s['id']]); $probe=$q->fetch(PDO::FETCH_ASSOC);
            if (!$probe || !hash_equals($r['script_sha256'],hash('sha256',$probe['script']))
                || !hash_equals($probe['script_sha256'],hash('sha256',$probe['script']))
                || ($probe['job_id']!==null&&(int)$probe['job_id']!==(int)$job['id'])
                || !in_array($probe['decision'],['auto','approved'],true)) return false;
            if(($probe['terminal_review_json']??null)!==null){
                require_once __DIR__.'/endpoint_terminal_alert.php';
                try{
                    endpoint_terminal_alert_probe($pdo,$s,$probe);
                }catch(Throwable $e){if(westy_stop_retryable_database_error($e))throw $e;return false;}
            }
            if($probe['decision']==='auto'&&!endpoint_terminal_alert_automatic($pdo,(int)$s['id'],(int)$probe['id'],$probe['script']))return false;
        }
        if ($kind==='automation' && !westy_repair_authority($pdo,(int)$s['id'],$subject,$script,false,(int)$job['id'])) return false;
    }
    return true;
}

/** Fence the immutable generation/token AND expiry before delivery. Never renew an old owner. */
function repair_execution_claim(PDO $pdo, int $jobId, int $agentId, ?array $owner = null, ?string $nativeAction = null): bool
{
    require_once __DIR__.'/ai_staff.php';
    return ai_staff_defer_role_lock($pdo,static fn()=>ai_staff_receipt_scope($pdo,$jobId,$agentId,
        static fn()=>repair_execution_claim_scoped($pdo,$jobId,$agentId,$owner,$nativeAction)));
}

function repair_execution_claim_scoped(PDO $pdo, int $jobId, int $agentId, ?array $owner = null, ?string $nativeAction = null): bool
{
    if (script_runs_job_is_linked($pdo, $jobId, $agentId)) {
        if ($owner !== null || $nativeAction !== null) return false;
        if (!class_exists('ScriptRunAdmission', false) || ScriptRunAdmission::current($pdo) === null) return false;
        require_once __DIR__ . '/script_run_admission.php';
        return script_run_claim_repair($pdo, $jobId, $agentId);
    }
    if (!$pdo->inTransaction()) throw new LogicException('Repair claim requires a transaction');
    $q=$pdo->prepare('SELECT j.*,a.client_id,a.site_id,a.group_id,a.isolated FROM jobs j JOIN agents a ON a.id=j.agent_id
        WHERE j.id=? AND a.id=? AND a.tenant_id=? AND a.is_archived=0 FOR UPDATE');
    $q->execute([$jobId,$agentId,tenant_require()]); $job=$q->fetch(PDO::FETCH_ASSOC);
    if (!$job || !in_array($job['job_type'],['powershell','cmd'],true)) return (bool)$job;
    $r=tenant_query($pdo,'SELECT * FROM repair_executions WHERE job_id=? AND tenant_id=? FOR UPDATE',[$jobId,tenant_require()])->fetch(PDO::FETCH_ASSOC);
    require_once __DIR__.'/endpoint_shell_alert.php';
    $native=endpoint_shell_alert_for_job($pdo,$agentId,$jobId,true);
    if (($r && str_starts_with($r['owner_token'],'native:')) || $native!==null || $nativeAction!==null) {
        // Service polling may observe the job, but cannot cancel, claim or reroute it.
        if (!$native || $nativeAction===null || !hash_equals($native['action_id'],$nativeAction)
            || $native['state']!=='claimed' || !$r || (string)$native['execution_generation']!==(string)$r['generation']) return false;
    }
    // Unreceipted queued jobs must be reviewed after activation, never silently grandfathered.
    $ok=$r && $job['status']==='queued' && $r['refused_at']===null && $r['delivered_at']===null && $r['expires_at']>gmdate('Y-m-d H:i:s');
    if ($owner!==null && (!$r || (string)($owner['generation']??'')!==(string)$r['generation'] || !hash_equals($r['owner_token'],(string)($owner['owner_token']??'')))) return false;
    if ($ok) {
        $agent=$job; $agent['id']=$agentId;
        $ok=repair_execution_authorized($pdo,$r,$job,$agent);
        if($ok&&in_array($r['owner_kind'],['westy','automation'],true)&&!empty($r['session_id'])){
            try{repair_execution_staff_session_idle($pdo,$agentId,(int)$r['session_id'],$jobId,$nativeAction);}
            catch(RepairExecutionStaffRefused|DesktopRefused){$ok=false;}
        }
    }
    $aiReason=$ok?ai_staff_claim_check($pdo,$r):null;
    if($aiReason!==null)$ok=false;
    if (!$ok) {
        if (!$r) {
            $pdo->prepare(script_runs_legacy_sql($pdo, "UPDATE jobs SET status='expired',finished_at=UTC_TIMESTAMP() WHERE id=? AND agent_id=? AND status='queued'/*script_run_legacy*/"))->execute([$jobId,$agentId]);
        }
        if (!$r || $r['delivered_at']===null) {
            mp_audit_write($pdo,tenant_require(),null,$agentId,'repair_refused',
                'job='.$jobId.' reason='.($aiReason??'authority_expired_or_changed'),'',true);
        }
        if ($r && $r['delivered_at']===null) {
            if($r['refused_at']===null)ai_staff_execution_event($pdo,$r,'refused',$aiReason??'authority_expired_or_changed');
            tenant_query($pdo,'UPDATE repair_executions SET refused_at=UTC_TIMESTAMP() WHERE generation=? AND tenant_id=?',[$r['generation'],tenant_require()]);
            $pdo->prepare(script_runs_legacy_sql($pdo, "UPDATE jobs SET status='expired',finished_at=UTC_TIMESTAMP() WHERE id=? AND agent_id=? AND status IN ('queued','running')/*script_run_legacy*/"))->execute([$jobId,$agentId]);
        }
        return false;
    }
    tenant_query($pdo,'UPDATE repair_executions SET delivered_at=UTC_TIMESTAMP() WHERE generation=? AND tenant_id=? AND delivered_at IS NULL',[$r['generation'],tenant_require()]);
    ai_staff_execution_event($pdo,$r,'delivered');
    return true;
}

/** Retain the original failure-stop policy, incorporating stricter sustained-recovery outcomes. */
function repair_execution_circuit_open(PDO $pdo, int $automationId, array $policy, int $now): bool
{
    $rows=self_healing_v2_recent_terminal_outcomes($pdo,$automationId,$policy,$now);
    foreach ($rows as &$row) {
        $state=tenant_query($pdo,'SELECT state FROM westy_repair_attempts WHERE automation_run_id=? AND tenant_id=? FOR UPDATE',
            [$row['automation_run_id'],tenant_require()])->fetchColumn();
        if (in_array($state,['failed','recurrence'],true)) $row['outcome_state']='failed';
    }
    unset($row);
    return self_healing_v2_circuit_decision($rows,$policy,$now)['open'];
}
