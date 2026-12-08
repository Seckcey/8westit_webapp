<?php
declare(strict_types=1);
require_once __DIR__.'/westy_workflow.php';
require_once __DIR__.'/westy_hardware_contract.php';

function mp_hw_available(PDO $pdo): bool
{
    try{
        tenant_query($pdo,'SELECT reference FROM westy_device_contacts WHERE tenant_id=? LIMIT 0',[tenant_require()]);
        tenant_query($pdo,'SELECT agent_id FROM westy_device_cleanup_stops WHERE tenant_id=? LIMIT 0',[tenant_require()]);
        tenant_query($pdo,'SELECT issue_key FROM westy_hardware_issues WHERE tenant_id=? LIMIT 0',[tenant_require()]);
        tenant_query($pdo,'SELECT finding_key FROM westy_hardware_findings WHERE tenant_id=? LIMIT 0',[tenant_require()]);
        tenant_query($pdo,'SELECT event_key FROM westy_hardware_deliveries WHERE tenant_id=? LIMIT 0',[tenant_require()]);return true;
    }catch(Throwable){return false;}
}
function mp_hw_lock(PDO $pdo): string
{ return $pdo->inTransaction()&&$pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'?' FOR UPDATE':''; }
function mp_hw_actor(PDO $pdo,int $uid): void
{
    if(!tenant_query($pdo,"SELECT id FROM users WHERE tenant_id=? AND id=? AND is_active=1 AND role IN ('admin','tech')".mp_hw_lock($pdo),[tenant_require(),$uid])->fetchColumn())
        throw new RuntimeException('staff_access_changed');
}
function mp_hw_device(PDO $pdo,int $agentId,bool $lock=true): array
{
    $q=tenant_query($pdo,"SELECT a.id,a.tenant_id,a.client_id,a.agent_uid,a.os_name,a.agent_version,a.target_version,a.update_held,c.suite_customer_id,t.slug AS tenant_slug
        FROM agents a JOIN clients c ON c.id=a.client_id AND c.tenant_id=?
        JOIN managed_customer_outbox b ON b.tenant_id=? AND b.suite_customer_id=c.suite_customer_id AND b.source_version=c.suite_customer_version AND b.status='active'
        JOIN tenants t ON t.id=a.tenant_id AND t.status='active'
        WHERE a.tenant_id=? AND a.id=? AND a.is_archived=0".($lock?mp_hw_lock($pdo):''),[tenant_require(),tenant_require(),tenant_require(),$agentId]);
    $a=$q->fetch(PDO::FETCH_ASSOC);
    if(!$a||!mp_hw_uuid($a['suite_customer_id']??null))throw new RuntimeException('device_binding_changed');return $a;
}
function mp_hw_lineage(PDO $pdo,string $workflow,bool $lock=true): array
{
    $w=tenant_query($pdo,'SELECT * FROM westy_alert_workflows WHERE tenant_id=? AND id=?'.($lock?mp_hw_lock($pdo):''),[tenant_require(),$workflow])->fetch(PDO::FETCH_ASSOC);
    if(!$w||!mp_hw_uuid($w['id'])||(int)$w['ticket_id']<1||$w['ticket_url']!=='https://safeharbor.8westit.com/ticket.php?id='.(int)$w['ticket_id'])throw new RuntimeException('workflow_binding_changed');
    $a=mp_hw_device($pdo,(int)$w['agent_id'],$lock);
    $s=tenant_query($pdo,'SELECT id FROM westy_diag_sessions WHERE tenant_id=? AND id=? AND agent_id=? AND workflow_key=?',
        [tenant_require(),$w['session_id'],$w['agent_id'],$w['id']])->fetchColumn();
    $alert=$pdo->prepare('SELECT id FROM alerts WHERE id=? AND agent_id=?');$alert->execute([$w['alert_id'],$w['agent_id']]);
    if(!$s||!$alert->fetchColumn()||$a['suite_customer_id']!==$w['customer_id']||$a['tenant_slug']!==$w['tenant_slug'])throw new RuntimeException('workflow_binding_changed');
    return [$w,$a];
}
function mp_hw_contact(PDO $pdo,int $agentId,bool $lock=true): ?array
{
    return tenant_query($pdo,'SELECT * FROM westy_device_contacts WHERE tenant_id=? AND agent_id=?'.($lock?mp_hw_lock($pdo):''),[tenant_require(),$agentId])->fetch(PDO::FETCH_ASSOC)?:null;
}
function mp_hw_save_contact(PDO $pdo,int $agentId,int $uid,string $email,int $expected): void
{
    $email=strtolower(trim($email));
    if($email!==''&&(strlen($email)>190||preg_match('/[^\x21-\x7e]/',$email)||!filter_var($email,FILTER_VALIDATE_EMAIL)))throw new InvalidArgumentException('Enter a valid email address of at most 190 characters.');
    mp_active_tenant_write($pdo,tenant_require(),static function(PDO $pdo)use($agentId,$uid,$email,$expected):void{
        mp_hw_actor($pdo,$uid);$a=mp_hw_device($pdo,$agentId);$r=mp_hw_contact($pdo,$agentId);
        if(($r?(int)$r['revision']:0)!==$expected)throw new RuntimeException('The device contact changed. Reload before saving.');
        $identity=hash('sha256',$a['agent_uid']);$value=$email===''?null:$email;
        if($r&&$r['email']===$value&&(int)$r['client_id']===(int)$a['client_id']&&$r['customer_id']===$a['suite_customer_id']&&$r['agent_identity_sha256']===$identity)return;
        if($r)tenant_query($pdo,'UPDATE westy_device_contacts SET client_id=?,customer_id=?,agent_identity_sha256=?,email=?,revision=revision+1,updated_by=?,updated_at=? WHERE tenant_id=? AND agent_id=?',
            [$a['client_id'],$a['suite_customer_id'],$identity,$value,$uid,gmdate('Y-m-d H:i:s'),tenant_require(),$agentId]);
        else tenant_query($pdo,'INSERT INTO westy_device_contacts(tenant_id,agent_id,client_id,customer_id,agent_identity_sha256,reference,revision,email,updated_by,updated_at) VALUES(?,?,?,?,?,?,1,?,?,?)',
            [tenant_require(),$agentId,$a['client_id'],$a['suite_customer_id'],$identity,bin2hex(random_bytes(16)),$value,$uid,gmdate('Y-m-d H:i:s')]);
    });
}

/** Read-only current relation; no billing, requester, staff, directory or pairing fallback. */
function mp_hw_resolve_contact(PDO $pdo,array $request,int $now): array
{
    $r=mp_hw_contact_request($request);
    // The signed stable slug resolves only the global tenant registry. Every domain read
    // below additionally proves the complete current workflow/customer/device lineage.
    $q=$pdo->prepare("SELECT id,status FROM tenants WHERE slug=? AND status='active'");$q->execute([$r['tenant_slug']]);$tenant=$q->fetch(PDO::FETCH_ASSOC);
    if(!$tenant)throw new RuntimeException('contact_unavailable');
    $bound=tenant_bound();
    try{return tenant_scope((int)$tenant['id'],static function()use($pdo,$r,$now):array{
        if(!mp_hw_available($pdo))throw new RuntimeException('contact_unavailable');
        $state='stale';$ref=null;$revision=null;$email=null;
        try{[$w,$a]=mp_hw_lineage($pdo,$r['workflow_key'],false);}catch(RuntimeException $e){
            if(!in_array($e->getMessage(),['device_binding_changed','workflow_binding_changed'],true))throw $e;
            $w=null;$a=null;
        }
        $f=tenant_query($pdo,'SELECT * FROM westy_hardware_findings WHERE tenant_id=? AND finding_key=?',[tenant_require(),$r['finding_key']])->fetch(PDO::FETCH_ASSOC);
        $issue=tenant_query($pdo,'SELECT decision_revision FROM westy_hardware_issues WHERE tenant_id=? AND issue_key=?',[tenant_require(),$r['issue_key']])->fetch(PDO::FETCH_ASSOC);
        if($w&&$f&&$w['customer_id']===$r['customer_id']&&'alert:'.(int)$w['alert_id']===$r['alert_key']
            &&(int)$w['ticket_id']===$r['ticket_id']&&(int)$a['id']===$r['device_id']&&$f['workflow_id']===$w['id']
            &&$issue&&(int)$issue['decision_revision']===$r['decision_revision']&&$f['issue_key']===$r['issue_key']&&(int)$f['decision_revision']===$r['decision_revision']
            &&hash_equals($r['device_binding_key'],mp_hw_binding($w,$a))&&hash_equals($f['device_binding_key'],$r['device_binding_key'])){
            $contact=mp_hw_contact($pdo,(int)$a['id'],false);
            if(!$contact)$state='absent';
            elseif((int)$contact['client_id']===(int)$a['client_id']&&$contact['customer_id']===$w['customer_id']&&hash_equals($contact['agent_identity_sha256'],hash('sha256',$a['agent_uid']))){
                if($contact['email']===null)$state='absent';
                elseif(strlen($contact['email'])<=190&&$contact['email']===strtolower($contact['email'])&&filter_var($contact['email'],FILTER_VALIDATE_EMAIL)&&preg_match('/^[a-f0-9]{32}$/D',$contact['reference'])===1&&(int)$contact['revision']>0){
                    $state='present';$ref=$contact['reference'];$revision=(int)$contact['revision'];$email=$contact['email'];
                }else $state='ambiguous';
            }
        }
        return $r+['ok'=>true,'contact_state'=>$state,'contact_reference'=>$ref,'contact_revision'=>$revision,'email'=>$email,
            'resolved_at'=>gmdate('Y-m-d\TH:i:s\Z',$now),'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',$now+30)];
    });}finally{if($bound!==null)tenant_bind($bound);}
}

function mp_hw_job(PDO $pdo,array $w,int $jobId): array
{
    $q=$pdo->prepare('SELECT j.id,j.agent_id,j.status,j.exit_code,j.finished_at,j.payload,j.output FROM jobs j JOIN agents a ON a.id=j.agent_id WHERE j.id=? AND a.id=? AND a.tenant_id=? AND a.is_archived=0');
    $q->execute([$jobId,$w['agent_id'],tenant_require()]);$j=$q->fetch(PDO::FETCH_ASSOC);
    if(!$j||$j['status']!=='done'||$j['exit_code']===null||(int)$j['exit_code']!==0||!$j['finished_at'])throw new RuntimeException('A successful completed job from this device is required.');
    $receipt=tenant_query($pdo,'SELECT generation,client_id,customer_id,script_sha256,delivered_at,refused_at FROM repair_executions WHERE tenant_id=? AND agent_id=? AND job_id=?',
        [tenant_require(),$w['agent_id'],$jobId])->fetch(PDO::FETCH_ASSOC);
    $a=mp_hw_device($pdo,(int)$w['agent_id']);
    if(!$receipt||(int)$receipt['client_id']!==(int)$a['client_id']||$receipt['customer_id']!==$w['customer_id']
        ||$receipt['delivered_at']===null||$receipt['refused_at']!==null||!hash_equals($receipt['script_sha256'],hash('sha256',$j['payload'])))
        throw new RuntimeException('The completed job has no matching immutable device/customer execution receipt.');
    $j['execution_generation']=(int)$receipt['generation'];
    $j['execution_delivered_at']=$receipt['delivered_at'];
    return $j;
}

/** Existing approved repair + measured capacity + sustained fresh breach, never model prose alone. */
function mp_hw_capacity_after_repair(PDO $pdo,array $w,array $measurement): ?array
{
    $capacity=null;foreach($measurement['facts'] as $fact)if(($fact['drive']??null)==='C:')$capacity=$fact;
    if(!$capacity)return null;
    try{
        $attempt=westy_repair_current_attempt($pdo,$w);
        if(!$attempt)return null;
        $r=tenant_query($pdo,"SELECT r.automation_run_id,ar.job_id,j.status AS repair_status,j.exit_code AS repair_exit_code,o.outcome_state,o.reason_code,o.approval_fingerprint,
            a.rule_key,a.compare_op,a.threshold,a.status AS alert_status,st.last_val,st.breach_level,st.last_eval_at,
            ex.session_id,ex.owner_kind,ex.approval_fingerprint AS execution_approval
            FROM westy_repair_attempts r JOIN automation_runs ar ON ar.id=r.automation_run_id AND ar.agent_id=? AND ar.alert_id=?
            JOIN jobs j ON j.id=ar.job_id AND j.agent_id=ar.agent_id
            JOIN automation_run_outcomes o ON o.automation_run_id=ar.id
            JOIN repair_executions ex ON ex.job_id=ar.job_id AND ex.tenant_id=?
            JOIN alerts a ON a.id=ar.alert_id AND a.agent_id=ar.agent_id AND a.rule_key=o.trigger_rule_key
            JOIN alert_state st ON st.agent_id=a.agent_id AND st.rule_key=a.rule_key
            WHERE r.tenant_id=? AND r.workflow_id=? AND r.automation_run_id=? AND ex.session_id=?",
            [$w['agent_id'],$w['alert_id'],tenant_require(),tenant_require(),$w['id'],$attempt['automation_run_id'],$w['session_id']])->fetch(PDO::FETCH_ASSOC);
    }catch(PDOException $e){
        if(str_contains($e->getMessage(),'no such table')||$e->getCode()==='42S02')return null;throw $e;
    }
    if(!$r||$r['repair_status']!=='done'||$r['repair_exit_code']===null||(int)$r['repair_exit_code']!==0||$r['outcome_state']!=='not_healed'||!in_array($r['reason_code'],['alert_still_open','verification_timeout'],true)
        ||!in_array($r['rule_key'],['disk_pct:C:','disk_free_gb:C:'],true)||!in_array($r['alert_status'],['open','acked'],true)
        ||$r['owner_kind']!=='automation'||(int)$r['session_id']!==(int)$w['session_id']||!mp_hw_hash($r['approval_fingerprint'])
        ||$r['execution_approval']!==$r['approval_fingerprint']||!is_numeric($r['threshold'])||!is_numeric($r['last_val']))return null;
    $value=(float)$r['last_val'];$threshold=(float)$r['threshold'];
    if(!is_finite($value)||!is_finite($threshold)||$value<0||$threshold<0||$r['breach_level']==='none')return null;
    $breached=match($r['compare_op']){'gt'=>$value>$threshold,'gte'=>$value>=$threshold,'lt'=>$value<$threshold,'lte'=>$value<=$threshold,default=>false};
    if(!$breached||($r['rule_key']==='disk_pct:C:'&&($value>100||$threshold>100||!in_array($r['compare_op'],['gt','gte'],true)))
        ||($r['rule_key']==='disk_free_gb:C:'&&!in_array($r['compare_op'],['lt','lte'],true)))return null;
    $repair=mp_hw_job($pdo,$w,(int)$r['job_id']);
    require_once __DIR__.'/repair_recipes.php';
    $known=null;foreach(mp_builtin_script_catalog() as $entry)if($entry['key']==='maint_clear_temp')$known=$entry['body'];
    if($known===null||str_replace(["\r\n","\r"],"\n",$repair['payload'])!==str_replace(["\r\n","\r"],"\n",$known))return null;
    $finished=strtotime($repair['finished_at'].' UTC');$sample=strtotime($r['last_eval_at'].' UTC');$checked=mp_hw_stamp($measurement['measured_at']);$now=time();
    $delivered=strtotime($repair['execution_delivered_at'].' UTC');
    if($finished===false||$sample===false||$delivered===false||$finished<$delivered||$checked===null||$sample<=$finished||$sample>$now||$now-$sample>120||$checked>$sample||$sample-$checked>86400)return null;
    $q=$pdo->prepare('SELECT observed_at,healthy FROM repair_observations WHERE generation=? AND observed_at>? AND observed_at>=? AND observed_at<=? ORDER BY observed_at');
    $q->execute([$repair['execution_generation'],$repair['finished_at'],gmdate('Y-m-d H:i:s',$sample-120),$r['last_eval_at']]);$samples=$q->fetchAll(PDO::FETCH_ASSOC);
    if(count($samples)<2||$samples[count($samples)-1]['observed_at']!==$r['last_eval_at']
        ||count(array_filter($samples,static fn($s)=>(int)$s['healthy']!==0))>0
        ||strtotime($samples[count($samples)-1]['observed_at'].' UTC')-strtotime($samples[0]['observed_at'].' UTC')<60)return null;
    $values=westy_repair_temp_values($r['rule_key'],$attempt);
    $kind=westy_repair_recipe($r['rule_key'])['value_kind'];
    return ['below_floor'=>$values!==null && $values['candidate_bytes']<WESTY_TEMP_CLEANUP_FLOOR_BYTES,
        'reclaimed_bytes'=>$values===null ? null : westy_repair_reclaimed_bytes($values,$kind,$value),
        'basis'=>'bounded_cleanup_did_not_restore_original_capacity_target','repair_job_id'=>(int)$r['job_id'],
        'execution_generation'=>$repair['execution_generation'],'repair_script_sha256'=>hash('sha256',$repair['payload']),
        'repair_output_sha256'=>hash('sha256',$repair['output']),'repair_finished_at'=>$repair['finished_at'],
        'approval_fingerprint'=>$r['approval_fingerprint'],'automation_run_id'=>(int)$r['automation_run_id'],
        'attempt_key'=>$attempt['attempt_key']??'','session_id'=>(int)$w['session_id'],
        'rule_key'=>$r['rule_key'],'compare_op'=>$r['compare_op'],'threshold'=>$threshold,'post_repair_value'=>$value,
        'post_repair_measured_at'=>$r['last_eval_at'],'observations'=>$samples,
        'scope'=>'Windows Temp and eligible signed-out workstation profiles. Other remediation, required-data placement and drive compatibility remain unassessed.'];
}

/** Explicit assessments name an existing completed job. Automatic callers cannot invent decisions. */
function mp_hw_record(PDO $pdo,string $workflow,int $jobId,string $code,string $choice,string $basis,string $reason,int $uid,?callable $sender=null): array
{
    if(!mp_hw_uuid($workflow)||!in_array($code,MP_HW_CODES,true)||!in_array($choice,['component_upgrade','replace_computer'],true)
        ||!in_array($basis,['owner_preserve_data','technician_assessment','predictive_failure','native_x64_requirement','post_repair_capacity'],true)||!mp_hw_text($reason,1000)
        ||($basis==='owner_preserve_data'&&$code!=='storage_capacity'))throw new InvalidArgumentException('Invalid hardware assessment.');
    $sender??='westy_workflow_send';
    return mp_active_tenant_write($pdo,tenant_require(),static function(PDO $pdo)use($workflow,$jobId,$code,$choice,$basis,$reason,$uid,$sender):array{
        if($uid>0)mp_hw_actor($pdo,$uid);
        [$w,$a]=mp_hw_lineage($pdo,$workflow);$job=mp_hw_job($pdo,$w,$jobId);
        $issue=tenant_query($pdo,'SELECT * FROM westy_hardware_issues WHERE tenant_id=? AND workflow_id=? AND constraint_code=?'.mp_hw_lock($pdo),[tenant_require(),$workflow,$code])->fetch(PDO::FETCH_ASSOC)?:null;
        $measurement=mp_hw_measurement($job,$code);
        if($uid===0){
            $probe=$pdo->prepare("SELECT p.id FROM westy_diag_probes p WHERE p.session_id=? AND p.job_id=? AND p.decision IN ('auto','approved')");$probe->execute([$w['session_id'],$jobId]);
            if(!$probe->fetchColumn()||mp_hw_source_kind($job['payload'])!==$code||!$measurement)throw new RuntimeException('hardware_evidence_unproven');
            if($issue){$choice=$issue['decision_code'];$basis=$issue['decision_basis'];$reason=$issue['decision_reason'];}
            elseif($code!=='hardware_failure'||$basis!=='predictive_failure'){
                if(!($code==='unsupported_hardware'&&$basis==='native_x64_requirement')&&$code!=='storage_capacity')throw new RuntimeException('hardware_decision_unproven');
            }
            if($code==='storage_capacity'&&(!$issue||$basis==='post_repair_capacity')){
                $followup=mp_hw_capacity_after_repair($pdo,$w,$measurement);
                if(!$followup)throw new RuntimeException('hardware_decision_unproven');
                $basis='post_repair_capacity';$choice='component_upgrade';
                $unit=$followup['rule_key']==='disk_pct:C:'?'% used':' GB free';
                $cleanup=$followup['below_floor'] ? 'The cleanup found less than 100 MB to remove.' : 'The approved temporary-file cleanup completed successfully.';
                if ($followup['reclaimed_bytes']>0) $cleanup.=' Free space increased by about '.number_format($followup['reclaimed_bytes']/1073741824,1).' GB.';
                $reason=$cleanup.' Fresh C: monitoring reports '.number_format($followup['post_repair_value'],1).$unit
                    .' against the original '.number_format($followup['threshold'],1).$unit.' target. Assess larger storage if required data must remain; other software/storage options and hardware compatibility have not been established.';
                $measurement['capacity_followup']=$followup;
            }
            if($code==='unsupported_hardware'&&$basis==='native_x64_requirement'){
                $requirement=mp_hw_native_requirement($a);
                if(!$requirement)throw new RuntimeException('hardware_decision_unproven');
                $choice='replace_computer';$reason='The selected Milepost agent target '.$requirement['target_version'].' requires 64-bit Windows. The measured physical processor supports only 32-bit operation; assess a compatible replacement computer if this selected release is required.';
                $measurement['required_capability']=$requirement;
            }
        }
        if(!$measurement){
            if(in_array($code,['storage_capacity','memory_capacity'],true))throw new RuntimeException('Capacity facts are missing from the completed result.');
            $at=strtotime($job['finished_at'].' UTC');if($at===false)throw new RuntimeException('invalid_measurement_time');
            $measurement=['measured_at'=>gmdate('Y-m-d\TH:i:s\Z',$at),'facts'=>['basis'=>'Explicit technician assessment of the completed device result.'],
                'source_job_id'=>$jobId,'source_script_sha256'=>hash('sha256',$job['payload']),'source_output_sha256'=>hash('sha256',(string)$job['output'])];
        }
        $measurement['execution_generation']=$job['execution_generation'];
        // Save evidence even while the receiver is unavailable. The delivery phase commits a
        // fresh version/time and freezes the body BEFORE its first external mutation.
        if($w['pending_payload']!==null)throw new RuntimeException('Existing ticket handoff must be reconciled first.');
        $decisionSha=hash('sha256',json_encode([$code,$choice,$basis],JSON_THROW_ON_ERROR));
        $revision=$issue?(int)$issue['decision_revision']:1;
        if($issue&&!hash_equals($issue['decision_sha256'],$decisionSha)){
            if($uid===0)throw new RuntimeException('hardware_decision_changed');
            if(!tenant_query($pdo,"SELECT finding_key FROM westy_hardware_findings WHERE tenant_id=? AND issue_key=? AND decision_revision=? AND delivery_state='accepted' LIMIT 1",[tenant_require(),$issue['issue_key'],$revision])->fetchColumn())
                throw new RuntimeException('The previous upgrade plan is still awaiting its ticket receipt.');
            $revision++;
        }
        $issueKey=$issue?$issue['issue_key']:westy_workflow_uuid();$now=gmdate('Y-m-d H:i:s');
        $evidence=['schema'=>'milepost-hardware-evidence-v1','workflow_key'=>$workflow,'device_binding_key'=>mp_hw_binding($w,$a),
            'constraint_code'=>$code,'decision_revision'=>$revision,'decision_code'=>$choice,'decision_basis'=>$basis,
            'decision_reason'=>$reason,'decided_by'=>$uid>0?$uid:($issue['decided_by']??null),'measurement'=>$measurement];
        $evidenceJson=json_encode($evidence,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);$evidenceSha=hash('sha256',$evidenceJson);
        $existing=tenant_query($pdo,'SELECT * FROM westy_hardware_findings WHERE tenant_id=? AND issue_key=? AND decision_revision=? AND evidence_sha256=?',
            [tenant_require(),$issueKey,$revision,$evidenceSha])->fetch(PDO::FETCH_ASSOC);
        if($existing)return $existing;
        if($issue){
            if($revision!==(int)$issue['decision_revision'])tenant_query($pdo,'UPDATE westy_hardware_issues SET decision_revision=?,decision_code=?,decision_basis=?,decision_reason=?,decision_sha256=?,decided_by=?,updated_at=? WHERE tenant_id=? AND issue_key=?',
                [$revision,$choice,$basis,$reason,$decisionSha,$uid,$now,tenant_require(),$issueKey]);
        }else tenant_query($pdo,'INSERT INTO westy_hardware_issues(issue_key,tenant_id,workflow_id,constraint_code,decision_revision,decision_code,decision_basis,decision_reason,decision_sha256,decided_by,created_at,updated_at) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)',
            [$issueKey,tenant_require(),$workflow,$code,$revision,$choice,$basis,$reason,$decisionSha,$uid>0?$uid:null,$now,$now]);
        $finding=westy_workflow_uuid();
        $lead=match(true){
            $code==='hardware_failure'&&$basis==='predictive_failure'=>'A completed read-only disk diagnostic reports predictive hardware failure. The recommendation is',
            $code==='unsupported_hardware'&&$basis==='native_x64_requirement'=>'The measured processor cannot run the selected 64-bit Milepost release. The recommendation is',
            $code==='storage_capacity'&&$basis==='post_repair_capacity'=>'Completed capacity checks and the bounded repair support assessing',
            default=>'The recorded owner/technician decision is',
        };
        $summary=$lead
            .' a hardware upgrade; the original problem remains unresolved. '.$reason.($basis==='post_repair_capacity'?' Recorded capacity check: ':' ').mp_hw_fact_summary($measurement['facts']);
        $payload=['schema_version'=>3,'action'=>'hardware_outcome','event_key'=>westy_workflow_uuid(),'workflow_key'=>$workflow,
            'tenant_slug'=>$w['tenant_slug'],'customer_id'=>$w['customer_id'],'alert_key'=>'alert:'.(int)$w['alert_id'],
            'occurred_at'=>gmdate('Y-m-d\TH:i:s\Z'),'expected_version'=>(int)$w['remote_version'],
            'finding_key'=>$finding,'issue_key'=>$issueKey,'decision_revision'=>$revision,'device_id'=>(int)$a['id'],
            'device_binding_key'=>$evidence['device_binding_key'],'evidence_sha256'=>$evidenceSha,'measured_at'=>$measurement['measured_at'],
            'constraint_code'=>$code,'summary'=>mb_substr($summary,0,2000),'upgrade_options'=>mp_hw_options($code,$choice)];
        tenant_query($pdo,'INSERT INTO westy_hardware_findings(finding_key,tenant_id,workflow_id,issue_key,decision_revision,device_binding_key,evidence_sha256,source_job_id,evidence_json,pending_payload,created_at) VALUES(?,?,?,?,?,?,?,?,?,?,?)',
            [$finding,tenant_require(),$workflow,$issueKey,$revision,$payload['device_binding_key'],$evidenceSha,$jobId,$evidenceJson,json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),$now]);
        return tenant_query($pdo,'SELECT * FROM westy_hardware_findings WHERE tenant_id=? AND finding_key=?',[tenant_require(),$finding])->fetch(PDO::FETCH_ASSOC);
    });
}

function mp_hw_receipt_valid(array $q,array $r,int $ticket): bool
{
    $keys=['schema_version','ok','action','event_key','workflow_key','tenant_slug','customer_id','alert_key','ticket_id','ticket_url','version','state','receipt_id','finding_key','issue_key','decision_revision','outcome','notice_id','deduplicated','request_sha256','replayed'];
    if(!mp_hw_keys($r,$keys)||$r['schema_version']!==3||$r['ok']!==true||$r['action']!=='hardware_outcome'||$r['ticket_id']!==$ticket
        ||$r['ticket_url']!=='https://safeharbor.8westit.com/ticket.php?id='.$ticket||$r['receipt_id']!==$q['event_key']
        ||$r['outcome']!=='needs_hardware_upgrade'||!is_int($r['version'])||$r['version']<1||!in_array($r['state'],['needs_human','human_owned'],true)
        ||!is_int($r['notice_id'])||$r['notice_id']<1||!is_bool($r['deduplicated'])||!is_bool($r['replayed'])||!mp_hw_hash($r['request_sha256']))return false;
    foreach(['event_key','workflow_key','tenant_slug','customer_id','alert_key','finding_key','issue_key','decision_revision'] as $k)if($r[$k]!==$q[$k])return false;
    return true;
}

/** This outbox sends metadata only. It never starts/resumes a diagnostic or changes remote ownership. */
function mp_hw_send_safely(callable $sender,string $body): array
{
    try{$r=$sender($body);return is_array($r)?$r:['ok'=>false,'error'=>'hardware_transport_unavailable'];}
    catch(Throwable){return ['ok'=>false,'error'=>'hardware_transport_unavailable'];}
}
function mp_hw_finding(PDO $pdo,string $id): array
{
    $f=tenant_query($pdo,'SELECT * FROM westy_hardware_findings WHERE tenant_id=? AND finding_key=?'.mp_hw_lock($pdo),[tenant_require(),$id])->fetch(PDO::FETCH_ASSOC);
    if(!$f)throw new RuntimeException('finding_unavailable');return $f;
}
function mp_hw_delivery(PDO $pdo,string $finding): ?array
{
    return tenant_query($pdo,'SELECT * FROM westy_hardware_deliveries WHERE tenant_id=? AND finding_key=? ORDER BY sequence_number DESC LIMIT 1'.mp_hw_lock($pdo),[tenant_require(),$finding])->fetch(PDO::FETCH_ASSOC)?:null;
}
function mp_hw_append_delivery(PDO $pdo,array $f,array $q,int $sequence): void
{
    $raw=json_encode($q,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
    tenant_query($pdo,'INSERT INTO westy_hardware_deliveries(tenant_id,finding_key,sequence_number,event_key,payload,request_sha256,created_at) VALUES(?,?,?,?,?,?,?)',
        [tenant_require(),$f['finding_key'],$sequence,$q['event_key'],$raw,hash('sha256',$raw),gmdate('Y-m-d H:i:s')]);
}
function mp_hw_status_request(array $q): array
{
    return ['schema_version'=>3,'action'=>'hardware_status','event_key'=>westy_workflow_uuid(),'workflow_key'=>$q['workflow_key'],
        'tenant_slug'=>$q['tenant_slug'],'customer_id'=>$q['customer_id'],'alert_key'=>$q['alert_key'],
        'occurred_at'=>gmdate('Y-m-d\TH:i:s\Z'),'finding_key'=>$q['finding_key']];
}
function mp_hw_cache_current(PDO $pdo,array $w,array $r): void
{
    tenant_query($pdo,'UPDATE westy_alert_workflows SET remote_version=?,remote_state=?,updated_at=? WHERE tenant_id=? AND id=? AND remote_version<=? AND pending_payload IS NULL',
        [$r['version'],$r['state'],gmdate('Y-m-d H:i:s'),tenant_require(),$w['id'],$r['version']]);
    westy_workflow_log($pdo,'received',$w);
}
function mp_hw_status_failed(PDO $pdo,array $f): void
{
    $attempt=(int)$f['status_attempts']+1;
    tenant_query($pdo,'UPDATE westy_hardware_findings SET status_attempts=?,status_pending=?,delivery_state=?,next_status_at=?,last_error=? WHERE tenant_id=? AND finding_key=?',
        [$attempt,$attempt<10?1:0,$attempt>=10&&$f['receipt_json']===null?'needs_operator':$f['delivery_state'],gmdate('Y-m-d H:i:s',time()+min(900,60*$attempt)),
            $attempt<10?'hardware_status_unavailable':'hardware_status_needs_operator',tenant_require(),$f['finding_key']]);
}

/** A current read can reconcile acceptance or append a proved-refused event. It never rewrites history. */
function mp_hw_refresh_status(PDO $pdo,string $id,?callable $sender=null): array
{
    $sender??='westy_workflow_send';
    return mp_active_tenant_write($pdo,tenant_require(),static function(PDO $pdo)use($id,$sender):array{
        $f=mp_hw_finding($pdo,$id);
        if($f['delivery_state']==='prepared'||$f['last_error']==='hardware_status_needs_operator'||($f['next_status_at']!==null&&$f['next_status_at']>gmdate('Y-m-d H:i:s')))return $f;
        [$w,$a]=mp_hw_lineage($pdo,$f['workflow_id']);
        if(!hash_equals($f['device_binding_key'],mp_hw_binding($w,$a)))throw new RuntimeException('finding_binding_changed');
        $initial=json_decode($f['pending_payload'],true,16,JSON_THROW_ON_ERROR);$status=mp_hw_status_request($initial);
        $r=mp_hw_send_safely($sender,json_encode($status,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
        if(($r['ok']??null)===true&&is_array($r['original_receipt']??null)){
            $event=$r['original_receipt']['event_key']??'';
            $d=tenant_query($pdo,'SELECT * FROM westy_hardware_deliveries WHERE tenant_id=? AND finding_key=? AND event_key=?'.mp_hw_lock($pdo),[tenant_require(),$id,$event])->fetch(PDO::FETCH_ASSOC);
            $q=$d?json_decode($d['payload'],true,16,JSON_THROW_ON_ERROR):null;
            if($d&&$d['state']!=='refused'&&is_array($q)&&mp_hw_status_valid($status,$r,$q,(int)$w['ticket_id'])
                &&hash_equals($d['request_sha256'],$r['original_receipt']['request_sha256'])){
                $receipt=json_encode($r['original_receipt'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
                tenant_query($pdo,"UPDATE westy_hardware_deliveries SET state='accepted',response_json=COALESCE(response_json,?),last_error=NULL,finished_at=COALESCE(finished_at,?) WHERE tenant_id=? AND event_key=?",
                    [$receipt,gmdate('Y-m-d H:i:s'),tenant_require(),$event]);
                // Acceptance is immutable, but the receiver's asynchronous notice can still advance.
                $followup=!in_array($r['notice']['state'],['no_device_contact','provider_accepted','uncertain','superseded','suppressed'],true);
                $cached = json_decode($f['current_status_json'] ?? '', true, 16);
                if (is_array($cached['staff_status'] ?? null)) {
                    $r['staff_status'] = $cached['staff_status'];
                }
                tenant_query($pdo,"UPDATE westy_hardware_findings SET receipt_json=COALESCE(receipt_json,?),delivery_state='accepted',status_pending=?,status_attempts=0,next_status_at=?,last_status_at=?,current_status_json=?,last_error=NULL WHERE tenant_id=? AND finding_key=?",
                    [$receipt,$followup?1:0,$followup?gmdate('Y-m-d H:i:s',time()+30):null,gmdate('Y-m-d H:i:s'),json_encode($r,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),tenant_require(),$id]);
                mp_hw_cache_current($pdo,$w,$r);return mp_hw_finding($pdo,$id);
            }
        }elseif(($r['ok']??null)===false&&($r['error']??null)==='hardware_finding_not_found'){
            $d=mp_hw_delivery($pdo,$id);
            if($f['receipt_json']===null&&$d&&$d['state']==='refused'&&$d['last_error']==='version_conflict'&&(int)$f['attempts']<10){
                $read=westy_workflow_payload($w,'status','Reading current ownership after a confirmed unaccepted hardware event.');
                $current=mp_hw_send_safely($sender,json_encode($read,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
                if(westy_workflow_receipt_valid($read,$current)&&(int)$current['ticket_id']===(int)$w['ticket_id']&&!in_array($current['state'],['resolved','closed_no_action','closed_self_recovered'],true)){
                    $q=json_decode($d['payload'],true,16,JSON_THROW_ON_ERROR);
                    // Only transport identity/version/time change. Every finding fact remains identical.
                    $q['event_key']=westy_workflow_uuid();$q['expected_version']=$current['version'];$q['occurred_at']=gmdate('Y-m-d\TH:i:s\Z');
                    mp_hw_append_delivery($pdo,$f,$q,(int)$d['sequence_number']+1);
                    tenant_query($pdo,"UPDATE westy_hardware_findings SET delivery_state='pending',status_pending=0,next_attempt_at=NULL,next_status_at=NULL,last_error=NULL WHERE tenant_id=? AND finding_key=?",[tenant_require(),$id]);
                    mp_hw_cache_current($pdo,$w,$current);return mp_hw_finding($pdo,$id);
                }
            }elseif($f['receipt_json']===null&&$d&&$d['state']==='pending'){
                $q=json_decode($d['payload'],true,16,JSON_THROW_ON_ERROR);$expired=(mp_hw_stamp($q['occurred_at'])??0)<time()-86400;
                // Absence alone never proves an uncertain submission unsent and never rebases it.
                tenant_query($pdo,'UPDATE westy_hardware_findings SET status_pending=0,delivery_state=?,last_error=? WHERE tenant_id=? AND finding_key=?',
                    [$expired?'needs_operator':$f['delivery_state'],$expired?'expired_finding_needs_reconciliation':'hardware_handoff_pending',tenant_require(),$id]);
                return mp_hw_finding($pdo,$id);
            }
        }
        mp_hw_status_failed($pdo,$f);return mp_hw_finding($pdo,$id);
    });
}

function mp_hw_deliver(PDO $pdo,string $finding,?callable $sender=null): array
{
    $sender??='westy_workflow_send';
    if($pdo->inTransaction())throw new LogicException('Hardware delivery requires a standalone transaction.');
    // This transaction MUST commit the first frozen body before any mutating receiver call.
    $f=mp_active_tenant_write($pdo,tenant_require(),static function(PDO $pdo)use($finding,$sender):array{
        $f=mp_hw_finding($pdo,$finding);
        if($f['delivery_state']!=='prepared'||($f['next_attempt_at']!==null&&$f['next_attempt_at']>gmdate('Y-m-d H:i:s')))return $f;
        [$w,$a]=mp_hw_lineage($pdo,$f['workflow_id']);
        if(!hash_equals($f['device_binding_key'],mp_hw_binding($w,$a)))throw new RuntimeException('finding_binding_changed');
        $read=westy_workflow_payload($w,'status','Reading current ownership before handing off hardware evidence.');
        $current=mp_hw_send_safely($sender,json_encode($read,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
        if(!westy_workflow_receipt_valid($read,$current)||(int)$current['ticket_id']!==(int)$w['ticket_id']||in_array($current['state'],['resolved','closed_no_action','closed_self_recovered'],true)){
            $attempt=(int)$f['attempts']+1;
            tenant_query($pdo,'UPDATE westy_hardware_findings SET attempts=?,delivery_state=?,next_attempt_at=?,last_error=? WHERE tenant_id=? AND finding_key=?',
                [$attempt,$attempt>=10?'needs_operator':'prepared',gmdate('Y-m-d H:i:s',time()+min(900,60*$attempt)),'current_ticket_unavailable',tenant_require(),$finding]);return mp_hw_finding($pdo,$finding);
        }
        $q=json_decode($f['pending_payload'],true,16,JSON_THROW_ON_ERROR);$q['expected_version']=$current['version'];$q['occurred_at']=gmdate('Y-m-d\TH:i:s\Z');
        if((mp_hw_stamp($q['measured_at'])??PHP_INT_MAX)>time())throw new RuntimeException('invalid_measurement_time');
        tenant_query($pdo,"UPDATE westy_hardware_findings SET pending_payload=?,delivery_state='pending',next_attempt_at=NULL,last_error=NULL WHERE tenant_id=? AND finding_key=? AND delivery_state='prepared'",
            [json_encode($q,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES),tenant_require(),$finding]);
        mp_hw_append_delivery($pdo,$f,$q,1);mp_hw_cache_current($pdo,$w,$current);return mp_hw_finding($pdo,$finding);
    });
    if($f['delivery_state']==='pending'&&($f['next_attempt_at']===null||$f['next_attempt_at']<=gmdate('Y-m-d H:i:s'))){
        $f=mp_active_tenant_write($pdo,tenant_require(),static function(PDO $pdo)use($finding,$sender):array{
            $f=mp_hw_finding($pdo,$finding);$d=mp_hw_delivery($pdo,$finding);
            if($f['delivery_state']!=='pending'||!$d||$d['state']!=='pending')return $f;
            [$w,$a]=mp_hw_lineage($pdo,$f['workflow_id']);
            if(!hash_equals($f['device_binding_key'],mp_hw_binding($w,$a)))throw new RuntimeException('finding_binding_changed');
            $q=json_decode($d['payload'],true,16,JSON_THROW_ON_ERROR);
            if((mp_hw_stamp($q['occurred_at'])??0)<time()-86400){tenant_query($pdo,'UPDATE westy_hardware_findings SET status_pending=1,next_status_at=NULL WHERE tenant_id=? AND finding_key=?',[tenant_require(),$finding]);return mp_hw_finding($pdo,$finding);}
            $r=mp_hw_send_safely($sender,$d['payload']);$attempt=(int)$f['attempts']+1;$eventAttempts=(int)$d['attempts']+1;
            if(mp_hw_receipt_valid($q,$r,(int)$w['ticket_id'])&&hash_equals($d['request_sha256'],$r['request_sha256'])){
                $receipt=json_encode($r,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
                tenant_query($pdo,"UPDATE westy_hardware_deliveries SET state='accepted',response_json=?,attempts=?,last_error=NULL,finished_at=? WHERE tenant_id=? AND event_key=?",
                    [$receipt,$eventAttempts,gmdate('Y-m-d H:i:s'),tenant_require(),$d['event_key']]);
                tenant_query($pdo,"UPDATE westy_hardware_findings SET receipt_json=COALESCE(receipt_json,?),delivery_state='accepted',attempts=?,status_pending=1,next_status_at=NULL,last_error=NULL WHERE tenant_id=? AND finding_key=?",
                    [$receipt,$attempt,tenant_require(),$finding]);
            }elseif(($r['ok']??null)===false&&($r['error']??null)==='version_conflict'){
                tenant_query($pdo,"UPDATE westy_hardware_deliveries SET state='refused',response_json=?,attempts=?,last_error='version_conflict',finished_at=? WHERE tenant_id=? AND event_key=?",
                    [json_encode(['ok'=>false,'error'=>'version_conflict'],JSON_THROW_ON_ERROR),$eventAttempts,gmdate('Y-m-d H:i:s'),tenant_require(),$d['event_key']]);
                tenant_query($pdo,'UPDATE westy_hardware_findings SET attempts=?,delivery_state=?,status_pending=1,next_status_at=NULL,last_error=? WHERE tenant_id=? AND finding_key=?',
                    [$attempt,$attempt>=10?'needs_operator':'pending','version_conflict',tenant_require(),$finding]);
            }else{
                tenant_query($pdo,'UPDATE westy_hardware_deliveries SET attempts=?,last_error=? WHERE tenant_id=? AND event_key=?',[$eventAttempts,'hardware_handoff_pending',tenant_require(),$d['event_key']]);
                tenant_query($pdo,'UPDATE westy_hardware_findings SET attempts=?,delivery_state=?,next_attempt_at=?,status_pending=1,next_status_at=NULL,last_error=? WHERE tenant_id=? AND finding_key=?',
                    [$attempt,$attempt>=10?'needs_operator':'pending',gmdate('Y-m-d H:i:s',time()+min(900,60*$attempt)),'hardware_handoff_pending',tenant_require(),$finding]);
            }
            return mp_hw_finding($pdo,$finding);
        });
    }
    return (int)$f['status_pending']===1?mp_hw_refresh_status($pdo,$finding,$sender):$f;
}
function mp_hw_status_valid(array $s,array $r,array $original,int $ticket): bool
{
    if(!mp_hw_keys($r,['schema_version','ok','action','event_key','workflow_key','tenant_slug','customer_id','alert_key','ticket_id','finding_key','outcome','version','state','ticket','notice','original_receipt'])
        ||$r['schema_version']!==3||$r['ok']!==true||$r['action']!=='hardware_status'||$r['ticket_id']!==$ticket
        ||$r['outcome']!=='needs_hardware_upgrade'||!is_int($r['version'])||$r['version']<1
        ||!in_array($r['state'],['working','needs_human','human_owned','resolved','closed_no_action','closed_self_recovered'],true)||!is_array($r['original_receipt'])
        ||!is_array($r['ticket'])||!mp_hw_keys($r['ticket'],['status','assignee_id','client_id'])
        ||!in_array($r['ticket']['status'],['open','in_progress','waiting','resolved'],true)||!is_int($r['ticket']['client_id'])||$r['ticket']['client_id']<1
        ||($r['ticket']['assignee_id']!==null&&(!is_int($r['ticket']['assignee_id'])||$r['ticket']['assignee_id']<1))
        ||!is_array($r['notice'])||!mp_hw_keys($r['notice'],['id','state','detail_code','mail_queue_id'])
        ||!is_int($r['notice']['id'])||$r['notice']['id']<1||!is_string($r['notice']['state'])||!is_string($r['notice']['detail_code'])
        ||($r['notice']['mail_queue_id']!==null&&(!is_int($r['notice']['mail_queue_id'])||$r['notice']['mail_queue_id']<1)))return false;
    foreach(['event_key','workflow_key','tenant_slug','customer_id','alert_key','finding_key'] as $k)if($r[$k]!==$s[$k])return false;
    return mp_hw_receipt_valid($original,$r['original_receipt'],$ticket)&&$r['notice']['id']===$r['original_receipt']['notice_id']&&$r['version']>=$r['original_receipt']['version'];
}

function mp_hw_staff_status_valid(array $request, array $response, int $ticket, int $notice): bool
{
    $scope = ['event_key', 'workflow_key', 'tenant_slug', 'customer_id', 'alert_key', 'finding_key'];
    if (!mp_hw_keys($response, [...$scope, 'schema_version', 'ok', 'action', 'ticket_id', 'notice_id',
            'recommendation_message_id', 'no_device_contact_message_id', 'staff_notice'])
        || $response['schema_version'] !== 3 || $response['ok'] !== true
        || $response['action'] !== 'hardware_staff_status' || $response['action'] !== ($request['action'] ?? null)
        || $ticket < 1 || $notice < 1 || $response['ticket_id'] !== $ticket || $response['notice_id'] !== $notice) {
        return false;
    }
    foreach ($scope as $key) {
        if ($response[$key] !== $request[$key]) return false;
    }
    $positive = static fn(mixed $value): bool => is_int($value) && $value > 0;
    if (!$positive($response['recommendation_message_id'])
        || ($response['no_device_contact_message_id'] !== null && !$positive($response['no_device_contact_message_id']))) {
        return false;
    }
    $staff = $response['staff_notice'];
    if ($staff === null) return true;
    if (!is_array($staff) || !mp_hw_keys($staff, ['id', 'recipient_user_id', 'recipient_role', 'mail_queue_id', 'state', 'detail_code', 'attempt'])
        || !$positive($staff['id']) || !in_array($staff['state'], ['queued', 'provider_accepted', 'failed', 'uncertain', 'no_recipient', 'suppressed'], true)
        || !is_string($staff['detail_code']) || preg_match('/\A[a-z0-9_]{1,64}\z/D', $staff['detail_code']) !== 1) {
        return false;
    }
    $attempt = $staff['attempt'];
    if ($staff['recipient_user_id'] === null) {
        return $staff['recipient_role'] === null && $staff['mail_queue_id'] === null && $attempt === null
            && in_array($staff['state'], ['no_recipient', 'suppressed'], true);
    }
    if (!$positive($staff['recipient_user_id']) || !in_array($staff['recipient_role'], ['owner', 'admin', 'tech'], true)
        || !$positive($staff['mail_queue_id']) || $staff['state'] === 'no_recipient'
        || !is_array($attempt) || !mp_hw_keys($attempt, ['number', 'outcome', 'transport', 'provider_http', 'attempted_at', 'completed_at'])
        || !$positive($attempt['number']) || $attempt['number'] > 5 || ($started = mp_hw_stamp($attempt['attempted_at'])) === null) {
        return false;
    }
    if ($staff['state'] === 'queued') {
        return $attempt['outcome'] === null && $attempt['transport'] === null
            && $attempt['provider_http'] === null && $attempt['completed_at'] === null;
    }
    $completed = mp_hw_stamp($attempt['completed_at']);
    $http = $attempt['provider_http'];
    return $completed !== null && $completed >= $started
        && in_array($attempt['outcome'], ['provider_accepted', 'failed', 'uncertain'], true)
        && ($staff['state'] === 'suppressed' || $staff['state'] === $attempt['outcome'])
        && in_array($attempt['transport'], ['none', 'graph', 'smtp', 'php_mail'], true)
        && ($http === null || (is_int($http) && $http >= 100 && $http <= 599));
}

/** A new observation can advance the same receipt. It cannot replace a settled attempt. */
function mp_hw_staff_status_advances(?array $previous, array $response): bool
{
    if ($previous === null) return true;
    if ($previous['recommendation_message_id'] !== $response['recommendation_message_id']
        || ($previous['no_device_contact_message_id'] !== null
            && $previous['no_device_contact_message_id'] !== $response['no_device_contact_message_id'])) {
        return false;
    }
    $before = $previous['staff_notice'];
    $after = $response['staff_notice'];
    if ($before === null) return true;
    if ($after === null || $before['id'] !== $after['id']) return false;
    if (in_array($before['state'], ['provider_accepted', 'uncertain', 'no_recipient', 'suppressed'], true)
        && $before['state'] !== $after['state']) return false;
    if ($before['attempt'] === null) return true;
    foreach (['recipient_user_id', 'recipient_role', 'mail_queue_id'] as $key) {
        if ($before[$key] !== $after[$key]) return false;
    }
    $oldAttempt = $before['attempt'];
    $newAttempt = $after['attempt'];
    if ($newAttempt['number'] < $oldAttempt['number']) return false;
    if ($newAttempt['number'] > $oldAttempt['number']) {
        return in_array($before['state'], ['queued', 'failed'], true)
            && $newAttempt['attempted_at'] >= ($oldAttempt['completed_at'] ?? $oldAttempt['attempted_at']);
    }
    return $newAttempt['attempted_at'] === $oldAttempt['attempted_at']
        && ($oldAttempt['outcome'] === null || $newAttempt == $oldAttempt);
}

/** Recheck the current binding and validate the retained device response against its frozen delivery. */
function mp_hw_staff_lookup_request(PDO $pdo, array $finding, array $deviceStatus): ?array
{
    try {
        [$workflow, $agent] = mp_hw_lineage($pdo, $finding['workflow_id']);
    } catch (RuntimeException $error) {
        if (in_array($error->getMessage(), ['workflow_binding_changed', 'device_binding_changed'], true)) return null;
        throw $error;
    }
    if (!hash_equals($finding['device_binding_key'], mp_hw_binding($workflow, $agent))) return null;
    $delivery = mp_hw_delivery($pdo, $finding['finding_key']);
    if (!$delivery || $delivery['state'] !== 'accepted'
        || !hash_equals($delivery['request_sha256'], hash('sha256', $delivery['payload']))) return null;
    $original = json_decode($delivery['payload'], true, 16);
    $receipt = json_decode($finding['receipt_json'] ?? '', true, 16);
    $ticket = (int)$workflow['ticket_id'];
    if (!is_array($original) || !is_array($receipt)
        || ($original['finding_key'] ?? null) !== $finding['finding_key']
        || ($original['device_binding_key'] ?? null) !== $finding['device_binding_key']
        || ($original['workflow_key'] ?? null) !== $workflow['id']
        || ($original['tenant_slug'] ?? null) !== $workflow['tenant_slug']
        || ($original['customer_id'] ?? null) !== $workflow['customer_id']
        || ($original['alert_key'] ?? null) !== 'alert:'.$workflow['alert_id']
        || !mp_hw_receipt_valid($original, $receipt, $ticket)
        || !hash_equals($delivery['request_sha256'], $receipt['request_sha256'])) return null;

    $request = mp_hw_status_request($original);
    $savedRequest = array_replace($request, ['event_key' => $deviceStatus['event_key'] ?? null]);
    if (!mp_hw_uuid($savedRequest['event_key']) || !mp_hw_status_valid($savedRequest, $deviceStatus, $original, $ticket)
        || $deviceStatus['notice']['id'] !== $receipt['notice_id']
        || !hash_equals($delivery['request_sha256'], $deviceStatus['original_receipt']['request_sha256'])) return null;
    $request['action'] = 'hardware_staff_status';
    return $request;
}

function mp_hw_refresh_staff_status(PDO $pdo, string $id, ?callable $sender = null): void
{
    $sender ??= 'westy_workflow_send';
    mp_active_tenant_write($pdo, tenant_require(), static function(PDO $pdo) use ($id, $sender): void {
        $finding = mp_hw_finding($pdo, $id);
        $status = json_decode($finding['current_status_json'] ?? '', true, 16);
        if ($finding['delivery_state'] !== 'accepted' || (int)$finding['status_pending'] !== 0
            || $finding['next_status_at'] !== null || $finding['last_error'] !== null
            || ($status['notice']['state'] ?? null) !== 'no_device_contact') return;
        $previous = $status['staff_status'] ?? null;
        $now = time();
        if ($previous !== null && (!is_string($previous['next_check_at'] ?? null)
            || $previous['next_check_at'] > gmdate('Y-m-d H:i:s', $now))) return;

        // Validate only the original wire object. The staff envelope is local cache metadata.
        unset($status['staff_status']);
        $request = mp_hw_staff_lookup_request($pdo, $finding, $status);
        $observedAt = $previous['observed_at'] ?? null;
        $lastResponse = $previous['response'] ?? null;
        $checkState = 'unavailable';
        $delay = 900;
        if ($request !== null) {
            $ticket = $status['ticket_id'];
            $notice = $status['notice']['id'];
            $savedRequest = array_replace($request, ['event_key' => $lastResponse['event_key'] ?? null]);
            if (!is_array($lastResponse) || mp_hw_stamp($observedAt) === null || !mp_hw_uuid($savedRequest['event_key'])
                || !mp_hw_staff_status_valid($savedRequest, $lastResponse, $ticket, $notice)) {
                $observedAt = null;
                $lastResponse = null;
            }
            $response = mp_hw_send_safely($sender, json_encode($request, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
            if (mp_hw_staff_status_valid($request, $response, $ticket, $notice)
                && mp_hw_staff_status_advances($lastResponse, $response)) {
                $checkState = 'verified';
                $observedAt = gmdate('Y-m-d\TH:i:s\Z');
                $lastResponse = $response;
                $staff = $response['staff_notice'];
                $delay = null;
                if ($staff === null) $delay = 300;
                elseif ($staff['state'] === 'queued' || ($staff['state'] === 'failed' && $staff['attempt']['number'] < 5)) $delay = 30;
            } elseif (($response['ok'] ?? null) === false && ($response['error'] ?? null) === 'handoff_http_422') {
                $checkState = 'unsupported';
            }
        }
        $status['staff_status'] = [
            'checked_at' => gmdate('Y-m-d\TH:i:s\Z'),
            'check_state' => $checkState,
            'observed_at' => $observedAt,
            'response' => $lastResponse,
            'next_check_at' => $delay === null ? null : gmdate('Y-m-d H:i:s', time() + $delay),
        ];
        tenant_query($pdo, 'UPDATE westy_hardware_findings SET current_status_json=? WHERE tenant_id=? AND finding_key=?',
            [json_encode($status, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), tenant_require(), $id]);
    });
}

function mp_hw_tick(PDO $pdo): void
{
    if(!mp_hw_available($pdo))return;
    $callerTransaction = $pdo->inTransaction();
    $noticeState = "JSON_EXTRACT(current_status_json,'$.notice.state')";
    $staffNext = "JSON_EXTRACT(current_status_json,'$.staff_status.next_check_at')";
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
        $noticeState = "JSON_UNQUOTE($noticeState)";
        $staffNext = "JSON_UNQUOTE($staffNext)";
    }
    // The two schedules are disjoint. A terminal device notice can have a due staff read.
    $rows = tenant_query($pdo, "SELECT finding_key,delivery_state,staff_due FROM (
        SELECT id,finding_key,delivery_state,
            CASE WHEN delivery_state IN ('prepared','pending') THEN COALESCE(next_attempt_at,'1000-01-01 00:00:00')
                WHEN delivery_state='accepted' AND (status_pending=1 OR next_status_at IS NOT NULL)
                    AND (last_error IS NULL OR last_error<>'hardware_status_needs_operator')
                THEN COALESCE(next_status_at,'1000-01-01 00:00:00') END AS device_due,
            CASE WHEN delivery_state='accepted' AND status_pending=0 AND next_status_at IS NULL
                AND last_error IS NULL AND JSON_VALID(current_status_json)
                THEN CASE WHEN $noticeState='no_device_contact' THEN
                    CASE WHEN JSON_EXTRACT(current_status_json,'$.staff_status') IS NULL
                        THEN COALESCE(last_status_at,'1000-01-01 00:00:00') ELSE NULLIF($staffNext,'null') END
                END END AS staff_due
        FROM westy_hardware_findings WHERE tenant_id=? AND delivery_state IN ('prepared','pending','accepted')
        ) AS due_findings WHERE COALESCE(device_due,staff_due)<=?
        ORDER BY COALESCE(device_due,staff_due),id LIMIT 5",
        [tenant_require(), gmdate('Y-m-d H:i:s')])->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        try {
            if ($row['staff_due'] !== null) mp_hw_refresh_staff_status($pdo, $row['finding_key']);
            elseif ($row['delivery_state'] === 'accepted') mp_hw_refresh_status($pdo, $row['finding_key']);
            else mp_hw_deliver($pdo, $row['finding_key']);
        } catch (Throwable $error) {
            if ($callerTransaction && $error instanceof WestyCaseLogTransactionLost) throw $error;
            error_log('[westy-hardware] handoff_unavailable');
        }
    }
}
function mp_hw_refresh_workflow(PDO $pdo,string $workflow): void
{
    $id=tenant_query($pdo,"SELECT finding_key FROM westy_hardware_findings WHERE tenant_id=? AND workflow_id=? AND delivery_state='accepted' ORDER BY id DESC LIMIT 1",[tenant_require(),$workflow])->fetchColumn();
    if($id)mp_hw_refresh_status($pdo,$id);
}
function mp_hw_session_conclusion(PDO $pdo,array $session): bool
{
    if(!mp_hw_available($pdo))return false;
    $w=westy_workflow_for_session($pdo,(int)$session['id']);if(!$w)return false;
    $q=$pdo->prepare("SELECT j.id,j.payload FROM westy_diag_probes p JOIN jobs j ON j.id=p.job_id AND j.agent_id=? WHERE p.session_id=? AND p.decision IN ('auto','approved') AND j.status='done' AND j.exit_code=0 ORDER BY p.seq DESC LIMIT 8");
    $q->execute([$w['agent_id'],$session['id']]);$recorded=false;
    foreach($q->fetchAll(PDO::FETCH_ASSOC) as $job){
        $code=mp_hw_source_kind($job['payload']);if(!$code)continue;
        $issue=tenant_query($pdo,'SELECT issue_key FROM westy_hardware_issues WHERE tenant_id=? AND workflow_id=? AND constraint_code=?',[tenant_require(),$w['id'],$code])->fetchColumn();
        if(!$issue&&!in_array($code,['hardware_failure','unsupported_hardware','storage_capacity'],true))continue;
        try{mp_hw_record($pdo,$w['id'],(int)$job['id'],$code,'component_upgrade',$code==='unsupported_hardware'?'native_x64_requirement':'predictive_failure','The disk reports predictive failure; retain data and arrange a hardware assessment.',0);$recorded=true;}
        catch(RuntimeException $e){if(!in_array($e->getMessage(),['hardware_evidence_unproven','hardware_decision_unproven'],true))throw $e;}
    }
    return $recorded;
}

function mp_hw_workflow_outcome(PDO $pdo,string $workflow): bool
{
    if(!mp_hw_available($pdo))return false;
    return tenant_query($pdo,'SELECT finding_key FROM westy_hardware_findings WHERE tenant_id=? AND workflow_id=? LIMIT 1',[tenant_require(),$workflow])->fetchColumn()!==false;
}
