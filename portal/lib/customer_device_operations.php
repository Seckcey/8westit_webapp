<?php
/** Customer requests have their own authority ledger; they never borrow a staff identity. */
declare(strict_types=1);
require_once __DIR__ . '/script_runs.php';
require_once __DIR__.'/customer_portal.php';
require_once __DIR__.'/customer_device_recipes.php';
require_once __DIR__.'/westy_capability_policy.php';

function mp_co_enabled(): bool
{ return (cfg('customer_portal',[])['diagnostics_enabled'] ?? false) === true; }

function mp_co_temp_enabled(): bool
{return mp_co_workspace_enabled() && (cfg('customer_portal',[])['temp_cleanup_enabled']??false)===true;}

/** Activate only after the additive workspace constraint migration. */
function mp_co_workspace_enabled(): bool
{return (cfg('customer_portal',[])['workspace_enabled']??false)===true;}

function mp_co_script(PDO $pdo,array $row): string
{
    $preview=null;
    if($row['recipe']==='temp_cleanup'){
        $basis=mp_co_get($pdo,$row,(string)$row['basis_reference']);
        $preview=json_decode((string)$basis['result_json'],true);
        if($basis['recipe']!=='temp_preview'||$basis['state']!=='completed'||(int)$basis['agent_id']!==(int)$row['agent_id']
            ||!is_string($preview['cutoff']??null)||!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D',$preview['cutoff'])
            ||!is_string($preview['manifest_sha256']??null)||!preg_match('/^[a-f0-9]{64}$/D',$preview['manifest_sha256']))throw new CustomerPortalRefused('fresh_diagnosis_required',409);
    }
    return mp_co_recipe($row['recipe'],$preview)['script'];
}

function mp_co_available(PDO $pdo): bool
{
    require_once __DIR__.'/repair_execution.php';
    return mp_co_enabled() && repair_execution_enabled()
        && (bool)$pdo->query("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='customer_device_operations'")->fetchColumn();
}

function mp_co_scope(array $row): array
{
    return ['provider_slug'=>$row['provider_slug'],'customer_id'=>$row['customer_id'],
        'identity_tenant_slug'=>mp_ca_receipt_identity($row),'subject'=>$row['issuer_subject'],
        'session_version'=>$row['issuer_session_version'],'role'=>$row['issuer_role']]+mp_ca_receipt_scope($row);
}

/** Recognize established retirement without rewriting the frozen claim or its audit. */
function mp_co_workflow_retired(PDO $pdo, array $workflow): bool
{
    require_once __DIR__.'/westy_workflow.php';
    if (!westy_workflow_operator_retired($workflow)) return false;
    $session=tenant_query($pdo,'SELECT status,closed_at,workflow_key,agent_id FROM westy_diag_sessions WHERE tenant_id=? AND id=? FOR UPDATE',
        [tenant_require(),$workflow['session_id']])->fetch(PDO::FETCH_ASSOC);
    if (!$session || $session['status']!=='aborted' || $session['closed_at']===null
        || $session['workflow_key']!==$workflow['id'] || (int)$session['agent_id']!==(int)$workflow['agent_id']) return false;
    $probes=$pdo->prepare('SELECT id FROM westy_diag_probes WHERE session_id=? LIMIT 1 FOR UPDATE');
    $probes->execute([$workflow['session_id']]);
    $repairs=tenant_query($pdo,'SELECT workflow_id FROM westy_repair_attempts WHERE tenant_id=? AND workflow_id=? LIMIT 1 FOR UPDATE',
        [tenant_require(),$workflow['id']]);
    return $probes->fetchColumn()===false && $repairs->fetchColumn()===false
        && westy_queue_item_for_session($pdo,(int)$workflow['session_id'])===null;
}

/** Current locking reads and signed authorization, including at actual agent delivery. */
function mp_co_read_recipe(string $recipe): bool
{ return in_array($recipe,['health','temp_preview','spooler_verify','temp_verify'],true); }

function mp_co_authority(PDO $pdo, array $row, array $agent, int $now, bool $execution=false): void
{
    if(($row['recipe']??'')==='temp_cleanup'&&is_file(__DIR__.'/westy_cleanup_stop.php')){
        require_once __DIR__.'/westy_cleanup_stop.php';
        if(mp_cleanup_stopped($pdo,(int)$agent['id']))throw new CustomerPortalRefused('cleanup_stopped',409);
    }
    require_once __DIR__.'/repair_execution.php';
    if (!$pdo->inTransaction() || !mp_co_enabled() || !repair_execution_enabled()
        || (str_starts_with((string)($row['recipe']??''),'temp_')&&!mp_co_temp_enabled())
        || !in_array($row['issuer_role'],MP_CP_OPERATE_ROLES,true) || $row['expires_at']<=gmdate('Y-m-d H:i:s',$now)
        || (int)$row['agent_id']!==(int)$agent['id'] || (int)$row['client_id']!==(int)$agent['client_id']
        || !empty($agent['is_archived']) || !empty($agent['isolated'])) throw new CustomerPortalRefused('operation_unavailable');
    $scope=mp_co_scope($row); mp_cp_authorized($scope,null,$now);
    try { $bound=mp_cp_binding($pdo,mp_cp_config(cfg('customer_portal',[])),$scope,true); }
    finally { tenant_bind((int)$row['tenant_id']); }
    if ($bound['tenant_id']!==(int)$row['tenant_id'] || $bound['client_id']!==(int)$row['client_id']) throw new CustomerPortalRefused('customer_unavailable');
    mp_da_require($pdo,$bound,(int)$agent['id'],true);
    $capability=match($row['recipe']??'health') {
        'temp_preview','temp_cleanup'=>'temporary_cleanup','spooler_restart'=>'print_repair',default=>'diagnostics',
    };
    if(!westy_policy_allows($pdo,'diagnostics')||!westy_policy_allows($pdo,$capability))throw new CustomerPortalRefused('policy_restricted',409);
    require_once __DIR__.'/self_healing.php';
    $windows=tenant_query($pdo,'SELECT * FROM maintenance_windows WHERE tenant_id=? AND is_enabled=1 FOR UPDATE',[tenant_require()])->fetchAll(PDO::FETCH_ASSOC);
    $matching=array_values(array_filter($windows,static fn(array $window):bool=>self_healing_v2_scope_matches($window,$agent)));
    try { $maintenance=self_healing_v2_matching_windows_active($matching,$now); }
    catch (UnexpectedValueException) { throw new CustomerPortalRefused('maintenance_unavailable',409); }
    if ($maintenance) throw new CustomerPortalRefused('maintenance_active',409);
    // Historical case ownership is not execution ownership. Fixed diagnostics still
    // pass the shared device execution fence when queued and delivered. They never
    // claim, close, cancel, or change a technician's case or pending approval.
    if (mp_co_read_recipe((string)($row['recipe']??''))) return;
    $queue=westy_queue_active($pdo);
    if ($queue) {
        $item=tenant_query($pdo,"SELECT id FROM westy_alert_queue_items WHERE tenant_id=? AND queue_id=? AND agent_id=? AND status='active' LIMIT 1 FOR UPDATE",
            [tenant_require(),$queue['id'],$agent['id']]);
        if($item->fetchColumn()!==false)throw new CustomerPortalRefused('support_busy',409);
    }
    $sessions=tenant_query($pdo,"SELECT id FROM westy_diag_sessions WHERE tenant_id=? AND agent_id=? AND status IN ('active','awaiting_approval') LIMIT 1 FOR UPDATE",[tenant_require(),$agent['id']]);
    if ($sessions->fetchColumn()!==false) throw new CustomerPortalRefused('support_busy',409);
    // Include previously resolved cases: a later human takeover must be observed.
    // A bounded, incomplete history cannot establish mutation authority.
    $work=tenant_query($pdo,'SELECT * FROM westy_alert_workflows WHERE tenant_id=? AND agent_id=? ORDER BY id LIMIT 51 FOR UPDATE',[tenant_require(),$agent['id']]);
    $ownership=[];$history=$work->fetchAll(PDO::FETCH_ASSOC);
    if(count($history)>50)throw new CustomerPortalRefused('support_status_unavailable',409);
    foreach ($history as $workflow) {
        if (mp_co_workflow_retired($pdo,$workflow)) continue;
        $session=tenant_query($pdo,'SELECT status,closed_at,workflow_key,agent_id FROM westy_diag_sessions WHERE tenant_id=? AND id=? FOR UPDATE',
            [tenant_require(),$workflow['session_id']])->fetch(PDO::FETCH_ASSOC);
        if(!$session||!in_array($session['status'],['done','aborted','error'],true)||$session['closed_at']===null
            ||$session['workflow_key']!==$workflow['id']||(int)$session['agent_id']!==(int)$agent['id']
            ||$workflow['pending_payload']!==null||$workflow['remote_state']==='unclaimed'
            ||$workflow['tenant_slug']!==$row['provider_slug']||$workflow['customer_id']!==$row['customer_id']
            ||(int)$workflow['ticket_id']<1||(int)$workflow['remote_version']<1)throw new CustomerPortalRefused('support_busy',409);
        $ownership[]=$workflow;
    }
    if($execution){require_once __DIR__.'/customer_device_ownership.php';mp_co_ownership_clear($ownership);}
}

function mp_co_agent(PDO $pdo, array $scope, string $reference, string $secret, bool $lock=true): array
{
    if (!preg_match('/^([1-9][0-9]{0,9}):([a-f0-9]{64})$/D',$reference,$m)
        || !hash_equals(hash_hmac('sha256','device:'.$scope['tenant_id'].':'.$scope['customer_id'].':'.$m[1],$secret),$m[2])) throw new CustomerPortalRefused('device_unavailable',404);
    $q=$pdo->prepare('SELECT * FROM agents WHERE tenant_id=? AND client_id=? AND id=? AND is_archived=0'.($lock?' FOR UPDATE':''));
    $q->execute([$scope['tenant_id'],$scope['client_id'],(int)$m[1]]);$agent=$q->fetch(PDO::FETCH_ASSOC);
    if (!$agent) throw new CustomerPortalRefused('device_unavailable',404);
    mp_da_require($pdo,$scope,(int)$agent['id'],$lock);
    return $agent;
}

function mp_co_get(PDO $pdo, array $scope, string $reference): array
{
    $r=tenant_query($pdo,'SELECT o.*,t.slug AS provider_slug,b.result_json AS preview_json FROM customer_device_operations o JOIN tenants t ON t.id=o.tenant_id
        LEFT JOIN customer_device_operations b ON b.tenant_id=o.tenant_id AND b.client_id=o.client_id AND b.customer_id=o.customer_id AND b.reference=o.basis_reference AND b.recipe=\'temp_preview\'
        WHERE o.tenant_id=? AND o.client_id=? AND o.customer_id=? AND o.reference=? FOR UPDATE',[$scope['tenant_id'],$scope['client_id'],$scope['customer_id'],$reference])->fetch(PDO::FETCH_ASSOC);
    if (!$r) throw new CustomerPortalRefused('operation_unavailable',404);
    return $r;
}

function mp_co_fingerprint(array $row): string
{
    $parts=['customer-operation-v1',$row['tenant_id'],$row['client_id'],$row['agent_id'],$row['customer_id'],
        $row['identity_tenant_slug'],$row['issuer_subject'],$row['issuer_session_version'],$row['issuer_role'],$row['reference'],
        $row['recipe'],$row['script_sha256'],$row['expires_at'],$row['parent_id']??'', $row['step'],$row['basis_reference']??''];
    if(mp_ca_saved_access($row)!==null)array_push($parts,'customer-access-v1',json_encode(mp_ca_saved_access($row),JSON_THROW_ON_ERROR));
    return hash('sha256',implode("\n",$parts));
}

/** A recent receipt cannot make an old observation fresh enough to justify a repair. */
function mp_co_basis_current(PDO $pdo,array $scope,int $agentId,string $reference,int $now,string $recipe='spooler_restart'): bool
{
    $health=mp_co_get($pdo,$scope,$reference);
    $result=json_decode((string)$health['result_json'],true);
    $observed=is_string($result['observed_at']??null)?strtotime($result['observed_at']):false;
    $valid=$recipe==='temp_cleanup'?($health['recipe']==='temp_preview'&&($result['eligible_files']??0)>0):($health['recipe']==='health'&&($result['spooler']??'')==='stopped');
    return $valid && $health['state']==='completed' && (int)$health['agent_id']===$agentId
        && $observed!==false && $observed>=$now-300 && $observed<=$now+30;
}

function mp_co_insert(PDO $pdo, array $scope, int $agentId, string $recipe, string $requestHash, int $now, ?array $parent=null, int $step=0, ?string $basis=null): array
{
    $r=['tenant_id'=>$scope['tenant_id'],'client_id'=>$scope['client_id'],'agent_id'=>$agentId,'customer_id'=>$scope['customer_id'],
        'identity_tenant_slug'=>mp_ca_receipt_identity_for_scope($scope),'issuer_subject'=>$scope['subject'],'issuer_session_version'=>$scope['session_version'],
        'issuer_role'=>$scope['role'],'reference'=>bin2hex(random_bytes(16)),'request_hash'=>$requestHash,'recipe'=>$recipe,
        'script_sha256'=>'','state'=>in_array($recipe,['spooler_restart','temp_cleanup'],true)?'awaiting_approval':'authorized',
        'parent_id'=>$parent['id']??null,'basis_reference'=>$basis,'step'=>$step,'created_at'=>gmdate('Y-m-d H:i:s',$now),
        'expires_at'=>$parent['expires_at']??gmdate('Y-m-d H:i:s',$now+600),'approved_at'=>$parent['approved_at']??(in_array($recipe,['health','temp_preview'],true)?gmdate('Y-m-d H:i:s',$now):null)];
    $r['script_sha256']=hash('sha256',mp_co_script($pdo,$r));
    $access=mp_ca_receipt_json($scope);
    if($access!==null)$r['customer_access_json']=$access;
    $r['approval_fingerprint']=mp_co_fingerprint($r);
    // The nullable column is required only for explicit subject membership receipts.
    $values=$r;unset($values['customer_access_json']);
    tenant_query($pdo,'INSERT INTO customer_device_operations
        (tenant_id,client_id,agent_id,customer_id,identity_tenant_slug,issuer_subject,issuer_session_version,issuer_role,
         reference,request_hash,recipe,script_sha256,state,parent_id,basis_reference,step,created_at,expires_at,approved_at,approval_fingerprint)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',array_values($values));
    $id=(int)$pdo->lastInsertId();
    mp_ca_bind_receipt($pdo,'customer_device_operations',$id,$scope);
    return $r+['id'=>$id,'provider_slug'=>$scope['provider_slug'],'job_id'=>null,'result_json'=>null,'completed_at'=>null];
}

/** Resolve the customer actor from the authorized operation before shared job admission. */
function mp_co_execution_actor(PDO $pdo,array $context,int $agentId,string $payload):array
{
    if(!$pdo->inTransaction()||!mp_cp_reference($context['customer_operation']??null))throw new CustomerPortalRefused('operation_unavailable');
    $r=tenant_query($pdo,'SELECT o.*,t.slug AS provider_slug FROM customer_device_operations o JOIN tenants t ON t.id=o.tenant_id
        WHERE o.tenant_id=? AND o.reference=? FOR UPDATE',[tenant_require(),$context['customer_operation']])->fetch(PDO::FETCH_ASSOC);
    if(!$r||(int)$r['agent_id']!==$agentId||$r['state']!=='authorized'||$r['job_id']!==null||$r['approved_at']===null
        ||!hash_equals($r['script_sha256'],hash('sha256',$payload))
        ||!hash_equals($r['approval_fingerprint'],(string)($context['fingerprint']??'')))throw new CustomerPortalRefused('operation_unavailable');
    return ['tenant_id'=>(int)$r['tenant_id'],'client_id'=>(int)$r['client_id']]+mp_co_scope($r);
}

/** Force receipt creation for customer operations even outside the historical internal pilot. */
function mp_co_bind_execution(PDO $pdo, array $context, int $agentId, int $jobId, string $payload): void
{
    if (!$pdo->inTransaction() || ($context['kind']??null)!=='automation'
        || ($context['subject_id']??null)!==null || ($context['session_id']??null)!==null
        || !mp_cp_reference($context['customer_operation']??null)) throw new CustomerPortalRefused('operation_unavailable');
    $q=tenant_query($pdo,'SELECT * FROM customer_device_operations WHERE tenant_id=? AND reference=? FOR UPDATE',[tenant_require(),$context['customer_operation']]);
    $r=$q->fetch(PDO::FETCH_ASSOC);
    if (!$r || (int)$r['agent_id']!==$agentId || $r['state']!=='authorized' || $r['job_id']!==null || $r['approved_at']===null
        || !hash_equals($r['script_sha256'],hash('sha256',$payload))
        || !hash_equals($r['approval_fingerprint'],(string)($context['fingerprint']??''))) throw new CustomerPortalRefused('operation_unavailable');
    tenant_query($pdo,"UPDATE customer_device_operations SET job_id=?,state='queued' WHERE tenant_id=? AND id=?",[$jobId,tenant_require(),$r['id']]);
}

function mp_co_execution_authorized(PDO $pdo, array $receipt, array $job, array $agent): bool
{
    try {
        $r=tenant_query($pdo,'SELECT o.*,t.slug AS provider_slug FROM customer_device_operations o JOIN tenants t ON t.id=o.tenant_id
            WHERE o.tenant_id=? AND o.job_id=? FOR UPDATE',[tenant_require(),$job['id']])->fetch(PDO::FETCH_ASSOC);
        if (!$r || $r['state']!=='queued' || $r['approved_at']===null
            || !hash_equals($r['approval_fingerprint'],mp_co_fingerprint($r))
            || !hash_equals($r['approval_fingerprint'],(string)($receipt['approval_fingerprint']??''))
            || !hash_equals($r['script_sha256'],hash('sha256',mp_co_script($pdo,$r)))) return false;
        $q=$pdo->prepare('SELECT * FROM agents WHERE tenant_id=? AND id=? FOR UPDATE');
        $q->execute([tenant_require(),$agent['id']]);$fresh=$q->fetch(PDO::FETCH_ASSOC);
        if (!$fresh) return false;
        mp_co_authority($pdo,$r,$fresh,time(),true);
        if (in_array($r['recipe'],['spooler_restart','temp_cleanup'],true) && !mp_co_basis_current($pdo,$r,(int)$r['agent_id'],(string)$r['basis_reference'],time(),$r['recipe'])) return false;
        return true;
    } catch (Throwable) { return false; }
}

function mp_co_queue(PDO $pdo, array $r): void
{
    require_once __DIR__.'/jobs.php';
    $q=$pdo->prepare('SELECT * FROM agents WHERE tenant_id=? AND id=? FOR UPDATE');
    $q->execute([tenant_require(),$r['agent_id']]);$agent=$q->fetch(PDO::FETCH_ASSOC);
    if (!$agent || strtotime((string)$agent['last_seen_at'].' UTC')<time()-300) throw new CustomerPortalRefused('device_offline',409);
    mp_co_authority($pdo,$r,$agent,time(),true);
    $script=mp_co_script($pdo,$r);
    if (!hash_equals($r['script_sha256'],hash('sha256',$script))) throw new CustomerPortalRefused('operation_changed',409);
    mp_job_insert($pdo,(int)$r['agent_id'],null,'powershell',$script,['status'=>'queued','delivered_via'=>'poll','execution'=>[
        'kind'=>'automation','subject_id'=>null,'session_id'=>null,'fingerprint'=>$r['approval_fingerprint'],'customer_operation'=>$r['reference']]]);
    mp_cp_audit($pdo,['tenant_id'=>tenant_require(),'client_id'=>$r['client_id'],'subject'=>$r['issuer_subject']],'operation_queued',$r['reference']);
}

function mp_co_start(PDO $pdo, array $config, array $scope, array $input, string $recipe, int $now): array
{
    if(!in_array($recipe,['health','spooler_restart','temp_preview'],true))throw new CustomerPortalRefused('operation_unavailable');
    if($recipe==='temp_preview'&&!mp_co_temp_enabled())throw new CustomerPortalRefused('operation_unavailable');
    if (!in_array($scope['role'],MP_CP_OPERATE_ROLES,true)) throw new CustomerPortalRefused('role_forbidden');
    $s=mp_cp_binding($pdo,$config,$scope);
    return tenant_scope($s['tenant_id'],static fn()=>mp_active_tenant_write($pdo,$s['tenant_id'],static function()use($pdo,$config,$scope,$s,$input,$recipe,$now):array{
        $hash=hash('sha256',implode(':',[$scope['provider_slug'],$scope['customer_id'],$scope['subject'],$input['request_key']]));
        $prior=tenant_query($pdo,'SELECT reference,recipe,agent_id FROM customer_device_operations WHERE tenant_id=? AND client_id=? AND request_hash=? FOR UPDATE',[$s['tenant_id'],$s['client_id'],$hash])->fetch(PDO::FETCH_ASSOC);
        $agent=mp_co_agent($pdo,$s,$input['device_reference'],$config['secret']);
        if ($prior) {
            if ($prior['recipe']!==$recipe || (int)$prior['agent_id']!==(int)$agent['id']) throw new CustomerPortalRefused('request_changed',409);
            return mp_co_projection(mp_co_get($pdo,$s,$prior['reference']),$now,$scope);
        }
        $count=tenant_query($pdo,'SELECT COUNT(*) FROM customer_device_operations WHERE tenant_id=? AND client_id=? AND parent_id IS NULL AND created_at>?',[$s['tenant_id'],$s['client_id'],gmdate('Y-m-d H:i:s',$now-3600)])->fetchColumn();
        if ((int)$count>=20) throw new CustomerPortalRefused('rate_limited',429);
        if ($recipe==='spooler_restart') {
            if (!mp_co_basis_current($pdo,$s,(int)$agent['id'],$input['health_reference'],$now)) throw new CustomerPortalRefused('fresh_diagnosis_required',409);
            $recent=tenant_query($pdo,"SELECT id FROM customer_device_operations WHERE tenant_id=? AND agent_id=? AND recipe='spooler_restart' AND approved_at>? LIMIT 1 FOR UPDATE",[$s['tenant_id'],$agent['id'],gmdate('Y-m-d H:i:s',$now-3600)]);
            if ($recent->fetchColumn()!==false) throw new CustomerPortalRefused('repair_cooldown',409);
        }
        $r=mp_co_insert($pdo,$s,(int)$agent['id'],$recipe,$hash,$now,null,0,$input['health_reference']??null);
        require_once __DIR__.'/repair_execution.php'; mp_co_authority($pdo,$r,$agent,$now);
        repair_execution_assert_idle($pdo,(int)$agent['id'],false,null,null,$s+$scope);
        if (in_array($recipe,['health','temp_preview'],true)) mp_co_queue($pdo,$r);
        mp_cp_audit($pdo,$s,'operation_requested',$r['reference']);
        return mp_co_projection(mp_co_get($pdo,$s,$r['reference']),$now,$scope);
    }));
}

function mp_co_approve(PDO $pdo, array $config, array $scope, array $input, int $now): array
{
    if (!in_array($scope['role'],MP_CP_OPERATE_ROLES,true)) throw new CustomerPortalRefused('role_forbidden');
    $s=mp_cp_binding($pdo,$config,$scope);
    return tenant_scope($s['tenant_id'],static fn()=>mp_active_tenant_write($pdo,$s['tenant_id'],static function()use($pdo,$scope,$s,$input,$now):array{
        $r=mp_co_get($pdo,$s,$input['reference']);
        mp_da_require($pdo,$s,(int)$r['agent_id'],true);
        if ($r['issuer_subject']!==$scope['subject'] || $r['issuer_session_version']!==$scope['session_version']
            || $r['issuer_role']!==$scope['role']
            || !mp_ca_same_receipt($r,$scope)
            || !in_array($r['recipe'],['spooler_restart','temp_cleanup'],true) || !hash_equals($r['approval_fingerprint'],$input['approval_fingerprint'])
            || !hash_equals($r['approval_fingerprint'],mp_co_fingerprint($r))) throw new CustomerPortalRefused('approval_changed',409);
        if ($r['state']!=='awaiting_approval') return mp_co_projection($r,$now,$scope);
        if ($r['expires_at']<=gmdate('Y-m-d H:i:s',$now)) throw new CustomerPortalRefused('approval_expired',409);
        if (!mp_co_basis_current($pdo,$s,(int)$r['agent_id'],(string)$r['basis_reference'],$now,$r['recipe'])) throw new CustomerPortalRefused('fresh_diagnosis_required',409);
        $recent=tenant_query($pdo,"SELECT id FROM customer_device_operations WHERE tenant_id=? AND agent_id=? AND recipe=? AND approved_at>? LIMIT 1 FOR UPDATE",[$s['tenant_id'],$r['agent_id'],$r['recipe'],gmdate('Y-m-d H:i:s',$now-($r['recipe']==='temp_cleanup'?21600:3600))]);
        if ($recent->fetchColumn()!==false) throw new CustomerPortalRefused('repair_cooldown',409);
        if($r['recipe']==='temp_cleanup'){
            $daily=tenant_query($pdo,"SELECT COUNT(*) FROM customer_device_operations WHERE tenant_id=? AND agent_id=? AND recipe='temp_cleanup' AND approved_at>?",[$s['tenant_id'],$r['agent_id'],gmdate('Y-m-d H:i:s',$now-86400)])->fetchColumn();
            if((int)$daily>=2)throw new CustomerPortalRefused('repair_cooldown',409);
        }
        tenant_query($pdo,"UPDATE customer_device_operations SET state='authorized',approved_at=? WHERE tenant_id=? AND id=?",[gmdate('Y-m-d H:i:s',$now),$s['tenant_id'],$r['id']]);
        $r['state']='authorized'; $r['approved_at']=gmdate('Y-m-d H:i:s',$now);
        mp_co_queue($pdo,$r);
        return mp_co_projection(mp_co_get($pdo,$s,$r['reference']),$now,$scope);
    }));
}

function mp_co_projection(array $r, int $now, array $scope): array
{
    $recipe=mp_co_recipe($r['recipe']); $state=$r['state'];
    if ($state==='awaiting_approval' && $r['expires_at']<=gmdate('Y-m-d H:i:s',$now)) $state='expired';
    $preview=isset($r['preview_json'])?json_decode($r['preview_json'],true):null;
    if($state==='awaiting_approval'&&$r['recipe']==='temp_cleanup'&&(!is_array($preview)||strtotime((string)($preview['observed_at']??''))<$now-300))$state='expired';
    if ($state==='queued' && !empty($r['dispatch_expired'])) $state='expired';
    $canApprove=$state==='awaiting_approval' && $r['issuer_subject']===$scope['subject']
        && $r['issuer_session_version']===$scope['session_version'] && $r['issuer_role']===$scope['role'] && mp_ca_same_receipt($r,$scope);
    return ['reference'=>$r['reference'],'recipe'=>$r['recipe'],'title'=>$recipe['title'],'impact'=>$recipe['impact'],
        'basis_reference'=>$r['basis_reference']??null,'preview'=>$preview,
        'device_reference'=>$r['agent_id'].':'.hash_hmac('sha256','device:'.$r['tenant_id'].':'.$r['customer_id'].':'.$r['agent_id'],mp_cp_config(cfg('customer_portal',[]))['secret']),
        'state'=>$state,'created_at'=>gmdate('Y-m-d\TH:i:s\Z',strtotime($r['created_at'].' UTC')),
        'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',strtotime($r['expires_at'].' UTC')),
        'can_approve'=>$canApprove,'approval_fingerprint'=>$canApprove?$r['approval_fingerprint']:null,
        'can_cancel'=>mp_co_workspace_enabled()&&in_array($state,['awaiting_approval','authorized','queued','verifying'],true)&&$r['issuer_subject']===$scope['subject']&&$r['issuer_session_version']===$scope['session_version']&&$r['issuer_role']===$scope['role']&&mp_ca_same_receipt($r,$scope),
        'result'=>$r['result_json']===null?null:json_decode($r['result_json'],true)];
}

function mp_co_finish(PDO $pdo, array $r, string $state, ?array $result, int $now): void
{
    if($state==='needs_help'&&$result===null&&$r['recipe']==='temp_cleanup'&&is_string($r['result_json']??null))$result=json_decode($r['result_json'],true);
    tenant_query($pdo,'UPDATE customer_device_operations SET state=?,result_json=?,completed_at=? WHERE tenant_id=? AND id=?',
        [$state,$result===null?null:json_encode($result,JSON_THROW_ON_ERROR),gmdate('Y-m-d H:i:s',$now),tenant_require(),$r['id']]);
    mp_cp_audit($pdo,['tenant_id'=>tenant_require(),'client_id'=>$r['client_id'],'subject'=>$r['issuer_subject']],'operation_'.$state,$r['reference']);
}

function mp_co_job(PDO $pdo, array $r, ?int $jobId): ?array
{
    script_runs_assert_legacy_job($pdo, (int)$jobId, (int)$r['agent_id']);
    $q=$pdo->prepare('SELECT j.* FROM jobs j JOIN agents a ON a.id=j.agent_id
        WHERE a.tenant_id=? AND a.client_id=? AND a.is_archived=0 AND j.id=? AND j.agent_id=? FOR UPDATE');
    $q->execute([tenant_require(),$r['client_id'],$jobId,$r['agent_id']]);
    return $q->fetch(PDO::FETCH_ASSOC)?:null;
}

/** Revoke only undelivered commands. A delivered command retains its execution fence. */
function mp_co_cancel(PDO $pdo,array $config,array $scope,array $input,int $now): array
{
    if(!mp_co_workspace_enabled()||!in_array($scope['role'],MP_CP_OPERATE_ROLES,true))throw new CustomerPortalRefused('operation_unavailable');
    $s=mp_cp_binding($pdo,$config,$scope);
    return tenant_scope($s['tenant_id'],static fn()=>mp_active_tenant_write($pdo,$s['tenant_id'],static function()use($pdo,$s,$scope,$input,$now):array{
        $r=mp_co_get($pdo,$s,$input['reference']);
        if($r['parent_id']!==null||$r['issuer_subject']!==$scope['subject']||$r['issuer_session_version']!==$scope['session_version']||$r['issuer_role']!==$scope['role']||!mp_ca_same_receipt($r,$scope))throw new CustomerPortalRefused('approval_changed',409);
        if(!in_array($r['state'],['awaiting_approval','authorized','queued','verifying'],true))return mp_co_projection($r,$now,$scope);
        $rows=tenant_query($pdo,'SELECT * FROM customer_device_operations WHERE tenant_id=? AND (id=? OR parent_id=?) FOR UPDATE',[$s['tenant_id'],$r['id'],$r['id']])->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $operation) {
            if ($operation['job_id'] !== null) script_runs_assert_legacy_job($pdo, (int)$operation['job_id'], (int)$r['agent_id']);
        }
        $delivered=false;
        foreach($rows as $operation){
            if($operation['job_id']===null)continue;
            $job=mp_co_job($pdo,$r,(int)$operation['job_id']);
            $receipt=tenant_query($pdo,'SELECT * FROM repair_executions WHERE tenant_id=? AND agent_id=? AND job_id=? FOR UPDATE',[$s['tenant_id'],$r['agent_id'],$operation['job_id']])->fetch(PDO::FETCH_ASSOC);
            if(!$job||!$receipt||$receipt['delivered_at']!==null||$job['picked_at']!==null||$job['status']!=='queued'){$delivered=true;continue;}
            tenant_query($pdo,'UPDATE repair_executions SET refused_at=UTC_TIMESTAMP() WHERE tenant_id=? AND generation=? AND delivered_at IS NULL',[$s['tenant_id'],$receipt['generation']]);
            $pdo->prepare(script_runs_legacy_sql($pdo, "UPDATE jobs SET status='expired',finished_at=UTC_TIMESTAMP() WHERE id=? AND agent_id=? AND status='queued' AND picked_at IS NULL/*script_run_legacy*/"))->execute([$job['id'],$r['agent_id']]);
            if($operation['parent_id']!==null)mp_co_finish($pdo,$operation,'cancelled',null,$now);
        }
        if($delivered)tenant_query($pdo,"UPDATE customer_device_operations SET state='cancel_requested' WHERE tenant_id=? AND id=?",[$s['tenant_id'],$r['id']]);
        else mp_co_finish($pdo,$r,'cancelled',null,$now);
        mp_cp_audit($pdo,$s,'operation_cancel_requested',$r['reference']);
        return mp_co_projection(mp_co_get($pdo,$s,$r['reference']),$now,$scope);
    }));
}

/** Only advance recorded consent. Timeout never retries a repair or releases a delivered fence. */
function mp_co_reconcile_one(PDO $pdo, int $id, int $now): void
{
    mp_active_tenant_write($pdo,tenant_require(),static function()use($pdo,$id,$now):void{
        $r=tenant_query($pdo,'SELECT o.*,t.slug AS provider_slug FROM customer_device_operations o JOIN tenants t ON t.id=o.tenant_id
            WHERE o.tenant_id=? AND o.id=? AND o.parent_id IS NULL FOR UPDATE',[tenant_require(),$id])->fetch(PDO::FETCH_ASSOC);
        if (!$r || !in_array($r['state'],['queued','verifying','cancel_requested'],true)) return;
        $job=mp_co_job($pdo,$r,$r['job_id']===null?null:(int)$r['job_id']);
        if (!$job) { mp_co_finish($pdo,$r,'needs_help',null,$now); return; }
        if($r['state']==='cancel_requested'){
            // Never describe an already delivered repair as cancelled or release its lease.
            if((in_array($job['status'],['done','error'],true)&&$job['exit_code']!==null)||$r['expires_at']<=gmdate('Y-m-d H:i:s',$now)){
                $result=match($r['recipe']){'health'=>mp_co_probe_result($job,$now),'temp_preview','temp_cleanup'=>mp_co_temp_result($job,$now,$r['recipe']),default=>null};
                mp_co_finish($pdo,$r,'needs_help',$result,$now);
            }
            return;
        }
        $a=$pdo->prepare('SELECT * FROM agents WHERE tenant_id=? AND id=? FOR UPDATE');$a->execute([tenant_require(),$r['agent_id']]);$agent=$a->fetch(PDO::FETCH_ASSOC);
        try{if(!$agent)throw new CustomerPortalRefused('device_unavailable');mp_co_authority($pdo,$r,$agent,$now);}
        catch(CustomerPortalRefused){mp_co_finish($pdo,$r,'needs_help',null,$now);return;}
        if ($r['state']==='queued') {
            if (!in_array($job['status'],['done','error'],true) || $job['exit_code']===null) {
                if ($r['expires_at']<=gmdate('Y-m-d H:i:s',$now)) mp_co_finish($pdo,$r,'needs_help',null,$now);
                return;
            }
            if ($r['recipe']==='health') {
                $result=mp_co_probe_result($job,$now);
                mp_co_finish($pdo,$r,$result===null?'needs_help':'completed',$result,$now); return;
            }
            if($r['recipe']==='temp_preview'){
                $result=mp_co_temp_result($job,$now,'temp_preview');
                mp_co_finish($pdo,$r,$result===null?'needs_help':'completed',$result,$now);
                if($result!==null&&$result['eligible_files']>0){
                    $s=['tenant_id'=>(int)$r['tenant_id'],'client_id'=>(int)$r['client_id']]+mp_co_scope($r);
                    // One durable proposal per preview, with its exact manifest in the script hash.
                    mp_co_insert($pdo,$s,(int)$r['agent_id'],'temp_cleanup',hash('sha256',$r['reference'].':cleanup'),$now,null,0,$r['reference']);
                }
                return;
            }
            if ($job['status']!=='done' || (int)$job['exit_code']!==0) { mp_co_finish($pdo,$r,'needs_help',null,$now); return; }
            if($r['recipe']==='temp_cleanup'){
                $result=mp_co_temp_result($job,$now,'temp_cleanup');$basis=mp_co_get($pdo,$r,$r['basis_reference']);$preview=json_decode((string)$basis['result_json'],true);
                if($result===null||!hash_equals((string)$preview['manifest_sha256'],$result['manifest_sha256'])||$result['deleted_files']>$preview['eligible_files']||$result['deleted_bytes']>$preview['eligible_bytes']){mp_co_finish($pdo,$r,'needs_help',null,$now);return;}
                tenant_query($pdo,'UPDATE customer_device_operations SET result_json=? WHERE tenant_id=? AND id=?',[json_encode($result,JSON_THROW_ON_ERROR),tenant_require(),$id]);$r['result_json']=json_encode($result,JSON_THROW_ON_ERROR);
            }
            tenant_query($pdo,"UPDATE customer_device_operations SET state='verifying' WHERE tenant_id=? AND id=?",[tenant_require(),$id]);
        }
        if ($r['expires_at']<=gmdate('Y-m-d H:i:s',$now)) { mp_co_finish($pdo,$r,'needs_help',null,$now); return; }
        $priorFinished=strtotime((string)$job['finished_at'].' UTC'); $firstObserved=null;
        if ($priorFinished===false) { mp_co_finish($pdo,$r,'needs_help',null,$now); return; }
        $steps=$r['recipe']==='temp_cleanup'?1:2;
        for ($step=1;$step<=$steps;$step++) {
            $child=tenant_query($pdo,'SELECT * FROM customer_device_operations WHERE tenant_id=? AND parent_id=? AND step=? FOR UPDATE',[tenant_require(),$id,$step])->fetch(PDO::FETCH_ASSOC);
            if (!$child) {
                if ($now < $priorFinished+($step===1?30:60)) return;
                $s=['tenant_id'=>(int)$r['tenant_id'],'client_id'=>(int)$r['client_id']]+mp_co_scope($r);
                $pdo->exec('SAVEPOINT customer_verify');
                try {
                    $child=mp_co_insert($pdo,$s,(int)$r['agent_id'],$r['recipe']==='temp_cleanup'?'temp_verify':'spooler_verify',hash('sha256',$r['reference'].':verify:'.$step),$now,$r,$step);
                    mp_co_queue($pdo,$child);
                    $pdo->exec('RELEASE SAVEPOINT customer_verify');
                } catch (CustomerPortalRefused) {
                    $pdo->exec('ROLLBACK TO SAVEPOINT customer_verify');
                    $pdo->exec('RELEASE SAVEPOINT customer_verify');
                    mp_co_finish($pdo,$r,'needs_help',null,$now);
                }
                return;
            }
            $check=mp_co_job($pdo,$r,$child['job_id']===null?null:(int)$child['job_id']);
            if (!$check) { mp_co_finish($pdo,$r,'needs_help',null,$now); return; }
            if (!in_array($check['status'],['done','error'],true) || $check['exit_code']===null) return;
            $result=mp_co_probe_result($check,$now);
            if ($result===null || ($r['recipe']==='spooler_restart'&&$result['spooler']!=='running')
                || ($firstObserved!==null && strtotime($result['observed_at'])<$firstObserved+60)) {
                mp_co_finish($pdo,$child,'needs_help',null,$now); mp_co_finish($pdo,$r,'needs_help',null,$now); return;
            }
            if ($child['state']!=='completed') mp_co_finish($pdo,$child,'completed',$result,$now);
            $firstObserved ??= strtotime($result['observed_at']);
            $priorFinished=strtotime((string)$check['finished_at'].' UTC');
            if ($priorFinished===false) { mp_co_finish($pdo,$r,'needs_help',null,$now); return; }
            if ($step===$steps) mp_co_finish($pdo,$r,$r['recipe']==='temp_cleanup'?'cleanup_verified':'service_verified',$r['recipe']==='temp_cleanup'?json_decode((string)$r['result_json'],true)+['health'=>$result]:$result,$now);
        }
    });
}

function mp_co_list(PDO $pdo, array $scope, int $now, string $reference): array
{
    $closed=['can_check'=>false,'can_propose_repair'=>false,'reason'=>'not_available'];
    if (!mp_co_available($pdo)) return ['available'=>false,'eligibility'=>$closed,'items'=>[]];
    return mp_active_tenant_write($pdo,$scope['tenant_id'],static function()use($pdo,$scope,$now,$reference):array{
    $agent=mp_co_agent($pdo,$scope,$reference,mp_cp_config(cfg('customer_portal',[]))['secret']);
    $q=tenant_query($pdo,"SELECT o.*,b.result_json AS preview_json,
        (r.delivered_at IS NULL AND ((j.status='queued' AND r.refused_at IS NULL AND r.expires_at<=UTC_TIMESTAMP())
            OR (j.status='expired' AND r.refused_at IS NOT NULL))) AS dispatch_expired
        FROM customer_device_operations o JOIN agents a ON a.id=o.agent_id AND a.tenant_id=o.tenant_id AND a.client_id=o.client_id
        LEFT JOIN jobs j ON j.id=o.job_id AND j.agent_id=o.agent_id
        LEFT JOIN repair_executions r ON r.tenant_id=o.tenant_id AND r.job_id=o.job_id AND r.agent_id=o.agent_id
        LEFT JOIN customer_device_operations b ON b.tenant_id=o.tenant_id AND b.client_id=o.client_id AND b.customer_id=o.customer_id AND b.reference=o.basis_reference AND b.recipe='temp_preview'
        WHERE o.tenant_id=? AND o.client_id=? AND o.customer_id=? AND o.agent_id=? AND o.parent_id IS NULL AND a.is_archived=0 ORDER BY o.id DESC LIMIT 25",
        [$scope['tenant_id'],$scope['client_id'],$scope['customer_id'],$agent['id']]);
    $items=array_map(static fn(array $r):array=>mp_co_projection($r,$now,$scope),$q->fetchAll(PDO::FETCH_ASSOC));
    return ['available'=>true,'eligibility'=>mp_co_eligibility($pdo,$scope,$agent,$items,$now),'items'=>$items];
    });
}

/** A current read-only authority/fence check, never a permanent block from old history. */
function mp_co_eligibility(PDO $pdo,array $scope,array $agent,array $items,int $now):array
{
    $closed=static fn(string $reason):array=>['can_check'=>false,'can_propose_repair'=>false,'reason'=>$reason];
    if (!in_array($scope['role'],MP_CP_OPERATE_ROLES,true)) return $closed('read_only');
    if (strtotime((string)$agent['last_seen_at'].' UTC')<$now-300 || !empty($agent['isolated'])) return $closed('not_available');
    foreach ($items as $item) if(in_array($item['state'],['queued','authorized','verifying','cancel_requested'],true)) return $closed('in_progress');
    $authority=['tenant_id'=>$scope['tenant_id'],'client_id'=>$scope['client_id'],'agent_id'=>$agent['id'],
        'provider_slug'=>$scope['provider_slug'],'customer_id'=>$scope['customer_id'],'identity_tenant_slug'=>mp_ca_receipt_identity_for_scope($scope),
        'issuer_subject'=>$scope['subject'],'issuer_session_version'=>$scope['session_version'],'issuer_role'=>$scope['role'],
        'expires_at'=>gmdate('Y-m-d H:i:s',$now+600),'recipe'=>'health','customer_access_json'=>mp_ca_receipt_json($scope)];
    try {
        mp_co_authority($pdo,$authority,$agent,$now);
        // Unlike command creation, listing must not retire reservations or change job history.
        repair_execution_assert_idle($pdo,(int)$agent['id'],false,null,null,$scope);
    } catch (PDOException $e) { throw $e; }
    catch (CustomerPortalRefused $e) { return $closed(match($e->reason){'support_busy'=>'support_review','policy_restricted'=>'policy_restricted',default=>'not_available'}); }
    catch (RuntimeException) { return $closed('execution_unresolved'); }
    $repairReason='ready';
    try { mp_co_authority($pdo,array_replace($authority,['recipe'=>'spooler_restart']),$agent,$now); }
    catch (PDOException $e) { throw $e; }
    catch (CustomerPortalRefused $e) { $repairReason=match($e->reason){'support_busy'=>'support_review','policy_restricted'=>'policy_restricted',default=>'not_available'}; }
    $recent=tenant_query($pdo,"SELECT id FROM customer_device_operations WHERE tenant_id=? AND agent_id=? AND recipe='spooler_restart' AND approved_at>? LIMIT 1 FOR UPDATE",
        [$scope['tenant_id'],$agent['id'],gmdate('Y-m-d H:i:s',$now-3600)])->fetchColumn();
    if($repairReason==='ready'&&$recent!==false)$repairReason='repair_cooldown';
    return ['can_check'=>true,'can_propose_repair'=>$repairReason==='ready','reason'=>'ready','repair_reason'=>$repairReason];
}
