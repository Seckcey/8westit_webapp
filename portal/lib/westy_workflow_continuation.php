<?php
/** Assignee-granted continuation in a fresh session after reviewing the retained history. */
declare(strict_types=1);
require_once __DIR__.'/westy_repair_continuation.php';
require_once __DIR__.'/westy_takeback.php';

function westy_continuation_keys(array $value,array $expected): bool
{
    $keys=array_keys($value);sort($keys);sort($expected);return $keys===$expected;
}

function westy_continuation_utc(mixed $value): bool
{
    if(!is_string($value))return false;
    $date=DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z',$value,new DateTimeZone('UTC'));
    return $date!==false&&$date->format('Y-m-d\TH:i:s\Z')===$value;
}

/** Count members outside strings before decoding: duplicate/escaped-alias keys cannot disappear. */
function westy_continuation_json(string $raw): ?array
{
    if(strlen($raw)>32768)return null;
    $quoted=false;$escaped=false;$members=0;
    for($i=0,$n=strlen($raw);$i<$n;$i++){
        $c=$raw[$i];
        if($quoted){if($escaped)$escaped=false;elseif($c==='\\')$escaped=true;elseif($c==='"')$quoted=false;}
        elseif($c==='"')$quoted=true;elseif($c===':')$members++;
    }
    try{$object=json_decode($raw,false,32,JSON_THROW_ON_ERROR);}catch(JsonException){return null;}
    if(!$object instanceof stdClass)return null;
    $count=static function(mixed $v)use(&$count):int{
        if($v instanceof stdClass){$n=count(get_object_vars($v));foreach($v as $child)$n+=$count($child);return $n;}
        if(is_array($v)){ $n=0;foreach($v as $child)$n+=$count($child);return $n; }return 0;
    };
    if($count($object)!==$members)return null;
    return json_decode($raw,true,32,JSON_THROW_ON_ERROR);
}

/** The v2 envelope is deliberately separate from the unchanged v1 protocol. */
function westy_continuation_request(array $w,?array $grant=null,?string $continuation=null,bool $delivered=false): array
{
    return ['schema_version'=>2,'action'=>$grant===null?'status':'resume','event_key'=>westy_workflow_uuid(),
        'workflow_key'=>$w['id'],'tenant_slug'=>$w['tenant_slug'],'customer_id'=>$w['customer_id'],
        'alert_key'=>'alert:'.(int)$w['alert_id'],'expected_version'=>$grant===null?0:$grant['expected_version'],
        'grant_key'=>$grant['grant_key']??null,'continuation_key'=>$continuation,
        'summary'=>$grant===null?'':(($grant['issuer']??null)==='system'
            ?'Westy took the ticket back automatically. Nobody had worked it since the handoff. Prior command history is retained and the fresh session requires current authority.'
            :($delivered
            ?'The current assignee requested continuation. Previously delivered commands finished or were settled. Their original histories and any unknown results are retained. A fresh session requires current authority.'
            :'The current assignee requested continuation. The saved prior commands were never dispatched; their history is retained. A fresh session starts only after current authority is rechecked.')),
        'occurred_at'=>gmdate('Y-m-d\TH:i:s\Z')];
}

function westy_continuation_request_identity_valid(array $r): bool
{
    return $r['schema_version']===2&&westy_workflow_uuid_valid($r['event_key'])&&westy_workflow_uuid_valid($r['workflow_key'])
        &&is_string($r['tenant_slug'])&&preg_match('/^[a-z0-9][a-z0-9-]{0,63}$/D',$r['tenant_slug'])===1
        &&westy_workflow_uuid_valid($r['customer_id'])&&is_string($r['alert_key'])&&preg_match('/^alert:[1-9][0-9]*$/D',$r['alert_key'])===1
        &&westy_continuation_utc($r['occurred_at']);
}

function westy_continuation_request_valid(array $r): bool
{
    return westy_continuation_keys($r,['schema_version','action','event_key','workflow_key','tenant_slug','customer_id',
        'alert_key','expected_version','grant_key','continuation_key','summary','occurred_at'])
        &&westy_continuation_request_identity_valid($r)&&is_string($r['summary'])&&mb_check_encoding($r['summary'],'UTF-8')
        &&(($r['action']==='status'&&$r['expected_version']===0&&$r['grant_key']===null&&$r['continuation_key']===null&&$r['summary']==='')
            ||($r['action']==='resume'&&is_int($r['expected_version'])&&$r['expected_version']>0
                &&westy_workflow_uuid_valid($r['grant_key'])&&westy_workflow_uuid_valid($r['continuation_key'])
                &&trim($r['summary'])!==''&&mb_strlen($r['summary'],'UTF-8')<=2000));
}

/** Existing Safeharbor request validity, distinct from the refreshable HMAC timestamp. */
function westy_continuation_request_current(string $body,?int $now=null): bool
{
    $request=westy_continuation_json($body);
    if(!$request||!westy_continuation_request_valid($request)||$request['action']!=='resume')return false;
    $at=strtotime($request['occurred_at']);$now??=time();
    return $at!==false&&abs($now-$at)<=86400&&$at<=$now+30;
}

function westy_continuation_response_identity(array $request,array $r,int $ticket): bool
{
    foreach(['action','event_key','workflow_key','tenant_slug','customer_id','alert_key'] as $key)
        if(($r[$key]??null)!==($request[$key]??null))return false;
    return ($r['schema_version']??null)===2&&($r['ok']??null)===true
        &&is_int($r['ticket_id']??null)&&$r['ticket_id']===$ticket&&$ticket>0
        &&($r['ticket_url']??null)==='https://safeharbor.8westit.com/ticket.php?id='.$ticket
        &&is_int($r['version']??null)&&$r['version']>0&&is_bool($r['replayed']??null);
}

function westy_continuation_receipt_valid(array $request,array $r,string $body,int $ticket): bool
{
    return westy_continuation_request_valid($request)&&$request['action']==='resume'
        &&westy_continuation_keys($r,['schema_version','ok','action','event_key','workflow_key','tenant_slug','customer_id',
            'alert_key','ticket_id','ticket_url','version','state','receipt_id','replayed','grant_key','continuation_key','accepted_at','request_sha256'])
        &&westy_continuation_response_identity($request,$r,$ticket)&&$r['state']==='working'
        &&$r['version']===$request['expected_version']+1&&$r['receipt_id']===$request['event_key']
        &&$r['grant_key']===$request['grant_key']&&$r['continuation_key']===$request['continuation_key']
        &&westy_continuation_utc($r['accepted_at'])&&is_string($r['request_sha256'])
        &&hash_equals(hash('sha256',$body),$r['request_sha256']);
}

function westy_continuation_status_valid(array $request,array $r,int $ticket): bool
{
    return westy_continuation_request_valid($request)&&$request['action']==='status'
        &&($r['replayed']??null)===false&&westy_continuation_status_body_valid($request,$r,$ticket);
}

function westy_continuation_status_body_valid(array $request,array $r,int $ticket): bool
{
    if(!westy_continuation_keys($r,['schema_version','ok','action','event_key','workflow_key','tenant_slug','customer_id',
            'alert_key','ticket_id','ticket_url','version','state','receipt_id','replayed','binding','ticket','pending_grant','accepted_continuation'])
        ||!westy_continuation_response_identity($request,$r,$ticket)||$r['receipt_id']!==null
        ||!in_array($r['state'],['working','needs_human','human_owned','resolved','closed_no_action','closed_self_recovered'],true)
        ||!is_array($r['binding'])||!westy_continuation_keys($r['binding'],['client_id','status'])
        ||!is_int($r['binding']['client_id'])||$r['binding']['client_id']<1||$r['binding']['status']!=='active'
        ||!is_array($r['ticket'])||!westy_continuation_keys($r['ticket'],['client_id','status','assignee_id','merged_into_id','resolved_at'])
        ||$r['ticket']['client_id']!==$r['binding']['client_id']||!is_string($r['ticket']['status'])||$r['ticket']['status']==='')return false;
    foreach(['assignee_id','merged_into_id'] as $key)
        if($r['ticket'][$key]!==null&&(!is_int($r['ticket'][$key])||$r['ticket'][$key]<1))return false;
    if($r['ticket']['resolved_at']!==null&&!westy_continuation_utc($r['ticket']['resolved_at']))return false;
    $g=$r['pending_grant'];
    $grantFields=['grant_key','assignee_id','expected_version','created_at'];
    if(is_array($g)&&($g['issuer']??null)==='system')$grantFields[]='issuer';
    if($g!==null&&(!is_array($g)||!westy_continuation_keys($g,$grantFields)
        ||!westy_workflow_uuid_valid($g['grant_key'])||!is_int($g['assignee_id'])||$g['assignee_id']<1
        ||$g['expected_version']!==$r['version']||$g['assignee_id']!==$r['ticket']['assignee_id']
        ||$r['state']!=='needs_human'||!westy_continuation_utc($g['created_at'])))return false;
    $a=$r['accepted_continuation'];
    if($a===null)return true;
    if(!is_array($a)||!westy_continuation_keys($a,['grant_key','continuation_key','event_key','version','accepted_at','request_sha256','original_receipt'])
        ||!westy_workflow_uuid_valid($a['grant_key'])||!westy_workflow_uuid_valid($a['continuation_key'])
        ||!westy_workflow_uuid_valid($a['event_key'])||!is_int($a['version'])||$a['version']<2||$a['version']>$r['version']
        ||!westy_continuation_utc($a['accepted_at'])||!is_string($a['request_sha256'])
        ||preg_match('/^[a-f0-9]{64}$/D',$a['request_sha256'])!==1||!is_array($a['original_receipt']))return false;
    $receipt=$a['original_receipt'];
    if(!westy_continuation_keys($receipt,['schema_version','ok','action','event_key','workflow_key','tenant_slug','customer_id',
        'alert_key','ticket_id','ticket_url','version','state','receipt_id','replayed','grant_key','continuation_key','accepted_at','request_sha256']))return false;
    $original=array_replace($request,['action'=>'resume','event_key'=>$a['event_key']]);
    if(!westy_continuation_response_identity($original,$receipt,$ticket)||$receipt['state']!=='working'
        ||$receipt['receipt_id']!==$a['event_key']||$receipt['replayed']!==false)return false;
    foreach(['grant_key','continuation_key','version','accepted_at','request_sha256'] as $key)if($receipt[$key]!==$a[$key])return false;
    // A consumed grant cannot also be the current unconsumed grant. A later
    // handback follows a subsequent ownership transition at a newer version.
    if($g!==null&&($g['grant_key']===$a['grant_key']||$a['version']>=$r['version']))return false;
    return true;
}

/** The historical accepted association is evidence, never current ownership authority. */
function westy_continuation_accepted(array $intent,array $status): ?array
{
    $a=$status['accepted_continuation']??null;
    if(!is_array($a)||!is_array($a['original_receipt']??null))return null;
    $request=westy_continuation_json($intent['body']);
    if($request===null||!westy_continuation_receipt_valid($request,$a['original_receipt'],$intent['body'],(int)$intent['workflow']['ticket_id'])
        ||$a['original_receipt']['replayed']!==false)return null;
    return $a['original_receipt'];
}

function westy_continuation_owned(array $intent,array $status): bool
{
    return westy_continuation_accepted($intent,$status)!==null&&$status['state']==='working'
        &&$status['ticket']['status']==='in_progress'&&$status['ticket']['assignee_id']===null
        &&$status['ticket']['merged_into_id']===null&&$status['ticket']['resolved_at']===null
        &&$status['binding']['client_id']===$intent['remote_client_id'];
}

/** Decode the same bounded ledger envelope for single and batched readers. */
function westy_continuation_unpack(string $workflow,string $key,string $phase,string $header,array $chunks): array
{
    $prefix='v1|'.$workflow.'|'.$key.'|'.$phase.'|';
    $parts=explode('|',substr($header,strlen($prefix)));
    if(!str_starts_with($header,$prefix)||count($parts)!==2||preg_match('/^[a-f0-9]{64}$/D',$parts[0])!==1||!ctype_digit($parts[1])
        ||(int)$parts[1]<1||(int)$parts[1]>2048||count($chunks)!==(int)$parts[1])throw new RuntimeException('continuation_archive_corrupt');
    $encoded='';$count=(int)$parts[1];
    foreach($chunks as $i=>$chunk){
        $piece=explode('|',substr($chunk,strlen($prefix)),2);
        if(!str_starts_with($chunk,$prefix)||strlen($chunk)>512||count($piece)!==2||$piece[0]!==($i+1).'/'.$count)throw new RuntimeException('continuation_archive_corrupt');
        $encoded.=$piece[1];
    }
    $raw=base64_decode($encoded,true);
    if($raw===false||!hash_equals($parts[0],hash('sha256',$raw)))throw new RuntimeException('continuation_archive_corrupt');
    $saved=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
    if(!is_array($saved)||($saved['tenant_id']??null)!==tenant_require()||($saved['workflow_key']??null)!==$workflow
        ||($saved['continuation_key']??null)!==$key||($saved['phase']??null)!==$phase||!is_array($saved['data']??null))throw new RuntimeException('continuation_archive_scope');
    return $saved['data'];
}

/** Append-only, bounded, hash-checked records in the existing transactional audit ledger.
 * Payloads contain identities, receipts and history hashes, never commands, output or secrets.
 */
function westy_continuation_record(PDO $pdo,string $workflow,string $key,string $phase,?array $data=null,?int $actor=null,?int $agent=null): ?array
{
    if(!westy_workflow_uuid_valid($workflow)||!westy_workflow_uuid_valid($key)
        ||!in_array($phase,['intent','accepted','activated','stopped','escalation','escalated','takeback'],true))throw new LogicException('Invalid continuation record');
    $prefix='v1|'.$workflow.'|'.$key.'|'.$phase.'|';
    $q=$pdo->prepare("SELECT detail FROM audit_log WHERE tenant_id=? AND action='westy_continue_record' AND detail LIKE ? ORDER BY id");
    $q->execute([tenant_require(),$prefix.'%']);
    $headers=$q->fetchAll(PDO::FETCH_COLUMN);
    if(count($headers)>1)throw new RuntimeException('continuation_archive_ambiguous');
    if($headers){
        $q=$pdo->prepare("SELECT detail FROM audit_log WHERE tenant_id=? AND action='westy_continue_data' AND detail LIKE ? ORDER BY id");
        $q->execute([tenant_require(),$prefix.'%']);
        $saved=westy_continuation_unpack($workflow,$key,$phase,$headers[0],$q->fetchAll(PDO::FETCH_COLUMN));
        if($data!==null&&!hash_equals(westy_reset_hash($saved),westy_reset_hash($data)))throw new RuntimeException('continuation_record_changed');
        return $saved;
    }
    if($data===null)return null;
    if(!$pdo->inTransaction())throw new LogicException('Continuation record requires a transaction');
    $raw=westy_reset_json(['tenant_id'=>tenant_require(),'workflow_key'=>$workflow,'continuation_key'=>$key,'phase'=>$phase,'data'=>$data]);
    $chunks=str_split(base64_encode($raw),300);$count=count($chunks);
    if($count>2048)throw new RuntimeException('continuation_archive_too_large');
    foreach($chunks as $i=>$chunk)mp_audit_write($pdo,tenant_require(),$actor,$agent,'westy_continue_data',$prefix.($i+1).'/'.$count.'|'.$chunk,'',true);
    mp_audit_write($pdo,tenant_require(),$actor,$agent,'westy_continue_record',$prefix.hash('sha256',$raw).'|'.$count,'',true);
    // Readback is inside the same commit as the state change, including real 512-char storage limits.
    return westy_continuation_record($pdo,$workflow,$key,$phase,$data);
}

function westy_continuation_records(PDO $pdo,string $workflow,string $phase): array
{
    $q=$pdo->prepare("SELECT detail FROM audit_log WHERE tenant_id=? AND action='westy_continue_record' AND detail LIKE ? ORDER BY id DESC");
    $q->execute([tenant_require(),'v1|'.$workflow.'|%|'.$phase.'|%']);
    $records=[];
    foreach($q->fetchAll(PDO::FETCH_COLUMN) as $header){
        $parts=explode('|',$header);
        if(count($parts)!==6||$parts[0]!=='v1'||$parts[1]!==$workflow||$parts[3]!==$phase)throw new RuntimeException('continuation_archive_corrupt');
        if(isset($records[$parts[2]]))throw new RuntimeException('continuation_archive_ambiguous');
        $records[$parts[2]]=westy_continuation_record($pdo,$workflow,$parts[2],$phase);
    }
    return $records;
}

/** Delivered execution is covered only by a terminal device result or a bound settlement. */
function westy_continuation_delivered(PDO $pdo,array $r):bool
{
    if ($r['delivered_at']===null || $r['refused_at']!==null || $r['picked_at']===null || $r['finished_at']===null
        || $r['finished_at']<max($r['delivered_at'],$r['picked_at']) || $r['finished_at']>gmdate('Y-m-d H:i:s')) return false;
    if (in_array($r['status'],['done','error'],true)) return $r['exit_code']!==null;
    require_once __DIR__.'/repair_settlement.php';
    return $r['status']==='expired' && $r['exit_code']===null && repair_settlement_recorded($pdo,(int)$r['agent_id'],(int)$r['job_id']);
}

/** Lock the case and attest every command against its original tenant, owner and bytes. */
function westy_continuation_history(PDO $pdo,array $w): array
{
    if(!$pdo->inTransaction())throw new LogicException('Continuation history requires a transaction');
    $tid=tenant_require();$sid=(int)$w['session_id'];$lock=westy_queue_lock_suffix($pdo);
    $s=tenant_query($pdo,'SELECT id,tenant_id,user_id,agent_id,workflow_key,status,permission_snapshot,created_at,closed_at,
        SHA2(COALESCE(problem,\'\'),256) AS problem_sha256,SHA2(COALESCE(report,\'\'),256) AS report_sha256
        FROM westy_diag_sessions WHERE tenant_id=? AND id=?'.$lock,[$tid,$sid])->fetch(PDO::FETCH_ASSOC);
    if(!$s||$s['workflow_key']!==$w['id']||(int)$s['agent_id']!==(int)$w['agent_id']||$s['closed_at']===null
        ||!in_array($s['status'],['done','aborted','error'],true))throw new RuntimeException('continuation_session_not_closed');
    $item=tenant_query($pdo,'SELECT * FROM westy_alert_queue_items WHERE tenant_id=? AND session_id=?'.$lock,[$tid,$sid])->fetch(PDO::FETCH_ASSOC);
    if (($item['rule_key']??null)==='native_failed_services' && westy_queue_is_automatic($pdo,$item['queue_id']))
        throw new RuntimeException('continuation_binding_changed');
    $queue=$item?westy_queue_get($pdo,$item['queue_id']):null;
    if(!$item||!$queue||$item['status']!=='needs_human'||!in_array($item['reason'],['needs_human','execution_unknown','time_limit'],true)||$item['finished_at']===null
        ||(int)$item['alert_id']!==(int)$w['alert_id']||(int)$item['agent_id']!==(int)$w['agent_id']
        ||$item['customer_id']!==$w['customer_id']||$queue['status']!=='completed'||$queue['reason']!=='complete'
        ||$queue['active_tenant']!==null||$queue['active_item_id']!==null)throw new RuntimeException('continuation_queue_not_closed');
    $repair=null;
    if(tenant_query($pdo,'SELECT workflow_id FROM westy_repair_attempts WHERE tenant_id=? AND workflow_id=? LIMIT 1'.$lock,[$tid,$w['id']])->fetchColumn()!==false){
        if(!westy_repair_continuation_installed($pdo))throw new RuntimeException('continuation_existing_repair');
        $repair=westy_repair_predecessor_proof($pdo,$w,$item);
    }
    // The ordinary dispatcher can reconcile a standalone run into a session.
    // A handback must not rebind such a prior repair receipt to the fresh session.
    if(tenant_query($pdo,'SELECT ar.id FROM automation_runs ar JOIN automations a ON a.id=ar.automation_id
        LEFT JOIN westy_repair_attempts wr ON wr.automation_run_id=ar.id AND wr.tenant_id=a.tenant_id AND wr.workflow_id=?
        WHERE a.tenant_id=? AND ar.alert_id=? AND (wr.workflow_id IS NULL OR ?=0) LIMIT 1'.$lock,[$w['id'],$tid,$w['alert_id'],$repair===null?0:1])->fetchColumn()!==false)
        throw new RuntimeException('continuation_existing_repair');
    $q=tenant_prepare($pdo,'SELECT p.id,p.session_id,p.seq,p.script_sha256,p.decision,p.job_id FROM westy_diag_probes p
        JOIN westy_diag_sessions s ON s.id=p.session_id WHERE s.tenant_id=? AND s.id=? ORDER BY p.id'.$lock);
    $q->execute([$tid,$sid]);$probes=$q->fetchAll(PDO::FETCH_ASSOC);$jobs=$repair===null?[]:[$repair['execution']];
    if (isset($repair['rollback'])) $jobs[]=$repair['rollback'];
    foreach($probes as $probe){
        if($probe['job_id']===null){
            if($probe['decision']!=='denied')throw new RuntimeException('continuation_unsettled_probe');
            continue;
        }
        $r=tenant_query($pdo,"SELECT r.generation,r.tenant_id,r.agent_id,r.client_id,r.customer_id,r.job_id,r.owner_kind,r.subject_id,
            r.session_id,r.script_sha256,r.delivered_at,r.refused_at,r.expires_at,(r.owner_token LIKE 'native:%') AS native,
            j.status,j.exit_code,j.picked_at,j.finished_at,SHA2(j.payload,256) AS payload_sha256,CHAR_LENGTH(COALESCE(j.output,'')) AS output_length,
            SHA2(COALESCE(j.output,''),256) AS result_sha256
            FROM repair_executions r JOIN jobs j ON j.id=r.job_id AND j.agent_id=r.agent_id
            WHERE r.tenant_id=? AND r.session_id=? AND r.job_id=?".$lock,[$tid,$sid,$probe['job_id']])->fetch(PDO::FETCH_ASSOC);
        if(!$r||(int)$r['agent_id']!==(int)$w['agent_id']||(int)$r['client_id']!==(int)$item['client_id']
            ||$r['customer_id']!==$w['customer_id']||$r['owner_kind']!=='westy'||(int)$r['subject_id']!==(int)$probe['id']
            ||!hash_equals($probe['script_sha256'],$r['script_sha256'])||!hash_equals($r['script_sha256'],$r['payload_sha256']))
            throw new RuntimeException('continuation_unsent_not_proven');
        $unsent=$r['delivered_at']===null && $r['refused_at']!==null && $r['picked_at']===null && $r['finished_at']!==null
            && $r['status']==='expired' && $r['exit_code']===null && (int)$r['output_length']===0;
        if (!$unsent && (!in_array($probe['decision'],['auto','approved'],true) || !westy_continuation_delivered($pdo,$r)))
            throw new RuntimeException('continuation_unsettled_probe');
        if ($unsent) unset($r['result_sha256']); // Preserve the byte layout of existing unsent archives.
        $jobs[]=$r;
    }
    $executions=tenant_query($pdo,'SELECT generation FROM repair_executions WHERE tenant_id=? AND session_id=? ORDER BY generation'.$lock,[$tid,$sid])->fetchAll(PDO::FETCH_COLUMN);
    if(!$jobs||count($jobs)!==count($executions)||count(array_unique(array_column($jobs,'job_id')))!==count($jobs))throw new RuntimeException('continuation_uncovered_execution');
    $native=[];
    if(endpoint_shell_installed($pdo)){
        // Read the actual row so a partially installed v2 receipt cannot omit its dispatch evidence.
        $rows=tenant_query($pdo,'SELECT * FROM endpoint_shell_actions WHERE tenant_id=? AND staff_session_id=? ORDER BY action_id'.$lock,[$tid,$sid])->fetchAll(PDO::FETCH_ASSOC);
        foreach($rows as $row){
            $matches=array_values(array_filter($jobs,static fn($job)=>(int)$job['job_id']===(int)$row['job_id']));
            if(count($matches)!==1||(int)$matches[0]['native']!==1||(string)$matches[0]['generation']!==(string)$row['execution_generation']
                ||(int)$row['agent_id']!==(int)$w['agent_id']||(int)$row['client_id']!==(int)$item['client_id']
                ||(int)$row['staff_user_id']!==(int)$s['user_id']||$row['origin_channel']!=='alert'
                ||$row['finished_at']===null
                ||!hash_equals($row['script_sha256'],$matches[0]['script_sha256']))throw new RuntimeException('continuation_native_unsent_not_proven');
            $job=$matches[0];
            if ($job['delivered_at']===null) {
                if ($row['claimed_at']!==null || $row['started_at']!==null || ($row['terminal_dispatched_at']??null)!==null
                    || !in_array($row['state'],['cancelled','refused'],true) || $row['result_hash']!==null || $row['result_json']!==null
                    || ($row['terminal_progress_json']??null)!==null) throw new RuntimeException('continuation_native_unsent_not_proven');
            } elseif ($job['exit_code']!==null) {
                $result=json_decode((string)$row['result_json'],true);
                // Native result content is normally pruned after a day. Completion and its digest persist.
                if ($row['state']!=='completed' || $row['started_at']===null || !preg_match('/^[a-f0-9]{64}$/D',(string)$row['result_hash'])
                    || ($row['result_json']!==null && (($result['state']??null)!=='completed' || ($result['exit_code']??null)!==(int)$job['exit_code'])))
                    throw new RuntimeException('continuation_unsettled_probe');
            } elseif ($row['state']!=='unknown' || $row['expires_at']>gmdate('Y-m-d H:i:s')) throw new RuntimeException('continuation_unsettled_probe');
            if($row['terminal_json']??null){
                // Metadata presence without the v2 dispatch column is not an absent dispatch.
                if(!array_key_exists('terminal_dispatched_at',$row))throw new RuntimeException('continuation_native_schema_incomplete');
            }
            $native[]=array_intersect_key($row,array_flip(['action_id','job_id','execution_generation','staff_session_id','staff_user_id',
                'tenant_id','client_id','agent_id','origin_channel','script_sha256','state','claimed_at','started_at','finished_at','terminal_dispatched_at']));
            if ($job['delivered_at']!==null) $native[array_key_last($native)]['result_hash']=$row['result_hash'];
        }
    }
    if(count($native)!==count(array_filter($jobs,static fn($r)=>(int)$r['native']===1)))throw new RuntimeException('continuation_native_receipt_missing');
    return ['session'=>$s,'item_id'=>(int)$item['id'],'item_sha256'=>westy_reset_hash($item),'queue_id'=>$queue['id'],
        'queue_sha256'=>westy_reset_hash($queue),'client_id'=>(int)$item['client_id'],'rule_key'=>$item['rule_key'],
        'rule_sha256'=>$item['rule_sha256'],'automatic'=>westy_queue_is_automatic($pdo,$queue['id']),
        'probes'=>$probes,'executions'=>$jobs,'native'=>$native]+($repair===null?[]:['repair'=>$repair]);
}

/** Current policy and real execution fences; this never expires or modifies prior commands. */
function westy_continuation_ready(PDO $pdo,array $w,array $history,?int $intakeRevision=null): array
{
    if(!$pdo->inTransaction())throw new LogicException('Continuation readiness requires a transaction');
    if(!westy_queue_enabled()||!westy_workflow_enabled()||!repair_execution_enabled()||westy_policy_read($pdo)===null
        ||!westy_policy_allows($pdo,'diagnostics')||!westy_policy_allows($pdo,'automatic_diagnostics')
        ||!westy_policy_allows($pdo,'alert_automation'))throw new RuntimeException('continuation_policy_changed');
    $intake=westy_intake_state($pdo,true);
    if($intake['stopped']||($intakeRevision!==null&&$intake['revision']!==$intakeRevision))throw new RuntimeException('continuation_stopped');
    westy_queue_assert_start_free($pdo);westy_queue_assert_no_sessions($pdo);
    westy_queue_assert_sponsor($pdo,(int)$history['session']['user_id']);
    $context=westy_queue_alert($pdo,(int)$w['alert_id']);
    if($context&&westy_queue_client_paused($pdo,(int)$context['agent']['client_id'],true))throw new WestyQueueRefused('client_stopped');
    if(!$context||(int)$context['agent']['id']!==(int)$w['agent_id']||(int)$context['agent']['client_id']!==$history['client_id']
        ||$context['alert']['suite_customer_id']!==$w['customer_id']||$context['alert']['tenant_slug']!==$w['tenant_slug']
        ||$context['alert']['rule_key']!==$history['rule_key']||westy_queue_readiness($pdo,$context)!==[]
        ||!hash_equals((string)$history['rule_sha256'],westy_queue_rule_hash($context)))throw new RuntimeException('continuation_binding_changed');
    $ai=ai_tenant_readiness(tenant_require());
    if(($ai['ready']??false)!==true)throw new RuntimeException('continuation_ai_unavailable');
    try{repair_execution_staff_assert_idle($pdo,(int)$w['agent_id'],(int)$history['session']['user_id']);}
    catch(RepairExecutionStaffRefused $e){throw new RuntimeException('continuation_device_busy',0,$e);}
    if(isset($history['repair']))westy_repair_successor_window($pdo,$history['repair']);
    return ['context'=>$context,'intake'=>$intake];
}

/** A normal read-only v2 status. Wrong/partial schemas are explicit errors, never v1 fallback. */
function westy_continuation_status(array $w,?callable $sender=null): array
{
    $request=westy_continuation_request($w);$sender??='westy_workflow_send';
    $r=$sender(json_encode($request,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES));
    if(!is_array($r)||!westy_continuation_status_valid($request,$r,(int)$w['ticket_id']))throw new RuntimeException('continuation_v2_status_unavailable');
    return $r;
}

/** The caller owns queue/start-agent locks. This commit is finished BEFORE any resume send. */
function westy_continuation_prepare(PDO $pdo,string $workflow,array $status): array
{
    if($pdo->inTransaction())throw new LogicException('Continuation prepare must own its commit');
    $recoveredGrant=false;
    $intent=mp_active_tenant_write($pdo,tenant_require(),static function()use($pdo,$workflow,$status,&$recoveredGrant):array{
        $w=tenant_query($pdo,'SELECT * FROM westy_alert_workflows WHERE tenant_id=? AND id=? FOR UPDATE',[tenant_require(),$workflow])->fetch(PDO::FETCH_ASSOC);
        if(!$w)throw new RuntimeException('continuation_binding_changed');
        $request=westy_continuation_request($w);$request['event_key']=$status['event_key']??null;
        if(!westy_continuation_status_valid($request,$status,(int)$w['ticket_id']))throw new RuntimeException('continuation_status_scope');
        if(!$w||$w['remote_state']!=='needs_human'||$w['pending_payload']!==null||(int)$w['attempts']>=10
            ||$status['state']!=='needs_human'||$status['pending_grant']===null
            ||$status['ticket']['merged_into_id']!==null||$status['ticket']['resolved_at']!==null
            // Safeharbor serializes canonical ticket values, not rendered labels.
            ||!in_array($status['ticket']['status'],['open','in_progress','waiting'],true))throw new RuntimeException('continuation_not_granted');
        $grant=$status['pending_grant'];
        if(isset($grant['issuer'])||westy_continuation_record($pdo,$workflow,$grant['grant_key'],'takeback')!==null){
            westy_continuation_retry_check($pdo,$w,$grant);
            $state=westy_takeback_state($pdo,$w);
            if(!isset($state['granted_keys'][$grant['grant_key']])){
                $record=westy_continuation_record($pdo,$workflow,$grant['grant_key'],'takeback');
                westy_takeback_note($pdo,$w,$grant['grant_key'],$record['attempt'],'granted');
                $recoveredGrant=true;
            }
        }
        foreach(westy_continuation_records($pdo,$workflow,'intent') as $prior){
            if($prior['grant']['grant_key']!==$status['pending_grant']['grant_key'])continue;
            if((int)$prior['workflow']['session_id']!==(int)$w['session_id'])throw new RuntimeException('continuation_pointer_changed');
            // Even changed grant metadata must not mint another body for this key.
            return $prior;
        }
        $history=westy_continuation_history($pdo,$w);$ready=westy_continuation_ready($pdo,$w,$history);
        $engines=$pdo->query("SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE()
            AND TABLE_NAME IN ('audit_log','westy_alert_workflows','westy_diag_sessions','westy_alert_queues','westy_alert_queue_items')")->fetchAll(PDO::FETCH_COLUMN);
        if(count($engines)!==5||array_values(array_unique($engines))!==['InnoDB'])throw new RuntimeException('continuation_storage_not_transactional');
        $key=westy_workflow_uuid();
        $delivered=(bool)array_filter(array_column($history['executions'],'delivered_at'));
        $request=westy_continuation_request($w,$status['pending_grant'],$key,$delivered);
        if(!westy_continuation_request_valid($request))throw new RuntimeException('continuation_request_invalid');
        $body=json_encode($request,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        $intent=['workflow'=>$w,'history'=>$history,'history_sha256'=>westy_reset_hash($history),
            'continuation_key'=>$key,'body'=>$body,'request_sha256'=>hash('sha256',$body),
            'grant'=>$status['pending_grant'],'remote_client_id'=>$status['binding']['client_id'],
            'intake_revision'=>$ready['intake']['revision']];
        return westy_continuation_record($pdo,$workflow,$key,'intent',$intent,(int)$history['session']['user_id'],(int)$w['agent_id']);
    });
    if($recoveredGrant)westy_takeback_counts('granted');
    return $intent;
}

function westy_continuation_require_takeback(PDO $pdo,array $w,array $grant): void
{
    if(!westy_takeback_enabled())throw new WestyTakebackPaused('takeback_disabled');
    if(!westy_takeback_bound($pdo,$w,$grant))throw new WestyTakebackUnbound('continuation_not_granted');
}

/** Caller holds the workflow row lock. Waiting also prevents an immediate activation. */
function westy_continuation_retry_check(PDO $pdo,array $w,array $grant): void
{
    require_once __DIR__.'/westy_automatic_retry.php';
    westy_continuation_require_takeback($pdo,$w,$grant);
    $item=westy_queue_item_for_session($pdo,(int)$w['session_id']);
    if(!$item||westy_retry_eligible($pdo,$w,$item,time())!==null)throw new RuntimeException('continuation_retry_limit');
}

/** Multiple retained session bindings require the exact activated archive; no v1 downgrade. */
function westy_continuation_current(PDO $pdo,array $w): ?array
{
    $sessions=tenant_query($pdo,'SELECT id FROM westy_diag_sessions WHERE tenant_id=? AND workflow_key=? ORDER BY id',
        [tenant_require(),$w['id']])->fetchAll(PDO::FETCH_COLUMN);
    if(count($sessions)<2)return null;
    foreach(westy_continuation_records($pdo,$w['id'],'activated') as $key=>$active){
        if((int)$active['session_id']!==(int)$w['session_id'])continue;
        $intent=westy_continuation_record($pdo,$w['id'],$key,'intent');
        $receipt=westy_continuation_record($pdo,$w['id'],$key,'accepted');
        if(!$intent||!$receipt||$active['previous_session_id']!==(int)$intent['workflow']['session_id']
            ||$active['history_sha256']!==$intent['history_sha256']||$active['request_sha256']!==$intent['request_sha256']
            ||!westy_continuation_receipt_valid(westy_continuation_json($intent['body'])??[],$receipt,$intent['body'],(int)$w['ticket_id']))
            throw new RuntimeException('continuation_current_association_invalid');
        return $intent;
    }
    throw new RuntimeException('continuation_current_archive_missing');
}

/** Read and cache actual ownership without changing the durable accepted association. */
function westy_continuation_can_work(PDO $pdo,array $w,array $intent,?callable $sender=null): bool
{
    $r=westy_continuation_status($w,$sender);
    mp_active_tenant_write($pdo,tenant_require(),static function()use($pdo,$w,$r):void{
        tenant_query($pdo,'UPDATE westy_alert_workflows SET remote_version=?,remote_state=?,updated_at=?
            WHERE tenant_id=? AND id=? AND session_id=? AND pending_payload IS NULL AND remote_version<=?',
            [$r['version'],$r['state'],gmdate('Y-m-d H:i:s'),tenant_require(),$w['id'],$w['session_id'],$r['version']]);
        westy_workflow_log($pdo,'received',$w);
    });
    return westy_continuation_owned($intent,$r);
}

/** One atomic new binding; the old closed session and every execution/queue row remain untouched. */
function westy_continuation_activate(PDO $pdo,array $intent,array $status,int $intakeRevision): array
{
    require_once __DIR__.'/ai_staff.php';
    if(!ai_staff_intake_allowed($pdo))throw new AiStaffRefused('role_stopped');
    if($pdo->inTransaction())throw new LogicException('Continuation activation must own its commit');
    $prior=$intent['workflow'];$key=$intent['continuation_key'];
    return mp_active_tenant_write($pdo,tenant_require(),static function()use($pdo,$intent,$status,$intakeRevision,$prior,$key):array{
        $w=tenant_query($pdo,'SELECT * FROM westy_alert_workflows WHERE tenant_id=? AND id=? FOR UPDATE',[tenant_require(),$prior['id']])->fetch(PDO::FETCH_ASSOC);
        $active=westy_continuation_record($pdo,$prior['id'],$key,'activated');
        if($active){
            if(!$w||(int)$w['session_id']!==$active['session_id'])throw new RuntimeException('continuation_pointer_changed');
            westy_continuation_current($pdo,$w);return $active;
        }
        if(!$w||(int)$w['session_id']!==(int)$prior['session_id']||$w['pending_payload']!==null
            ||$w['remote_state']!=='needs_human'||(int)$w['remote_version']!==(int)$prior['remote_version']
            ||westy_continuation_record($pdo,$prior['id'],$key,'stopped')!==null)throw new RuntimeException('continuation_pointer_changed');
        $request=westy_continuation_request($w);$request['event_key']=$status['event_key']??null;
        if(!westy_continuation_status_valid($request,$status,(int)$w['ticket_id'])||!westy_continuation_owned($intent,$status))
            throw new RuntimeException('continuation_ownership_changed');
        if(isset($intent['grant']['issuer']))westy_continuation_retry_check($pdo,$w,$intent['grant']);
        $history=westy_continuation_history($pdo,$w);
        if(!hash_equals($intent['history_sha256'],westy_reset_hash($history)))throw new RuntimeException('continuation_history_changed');
        $ready=westy_continuation_ready($pdo,$w,$history,$intakeRevision);
        $receipt=westy_continuation_accepted($intent,$status);
        westy_continuation_record($pdo,$w['id'],$key,'accepted',$receipt,(int)$history['session']['user_id'],(int)$w['agent_id']);
        $uid=(int)$history['session']['user_id'];
        $queue=westy_queue_start($pdo,$uid,[(int)$w['alert_id']],$key);
        $item=tenant_query($pdo,'SELECT * FROM westy_alert_queue_items WHERE tenant_id=? AND queue_id=? AND alert_id=? FOR UPDATE',
            [tenant_require(),$queue['id'],$w['alert_id']])->fetch(PDO::FETCH_ASSOC);
        if(!$item||$item['status']!=='pending'||$item['session_id']!==null)throw new RuntimeException('continuation_queue_changed');
        $sid=westy_diag_session_create($pdo,tenant_require(),$uid,(int)$w['agent_id'],
            mb_substr('Continue the saved alert investigation: '.$ready['context']['alert']['message'],0,2000),westy_autonomy_level($pdo,['user_id'=>$uid],$queue));
        $bind=tenant_query($pdo,'UPDATE westy_diag_sessions SET workflow_key=? WHERE tenant_id=? AND id=? AND workflow_key IS NULL',[$w['id'],tenant_require(),$sid]);
        if($bind->rowCount()!==1)throw new RuntimeException('continuation_new_binding_failed');
        $cas=tenant_query($pdo,"UPDATE westy_alert_workflows SET session_id=?,remote_version=?,remote_state='working',
            attempts=0,last_error=NULL,next_attempt_at=NULL,updated_at=? WHERE tenant_id=? AND id=? AND session_id=?
            AND remote_version=? AND remote_state='needs_human' AND pending_payload IS NULL",
            [$sid,$status['version'],gmdate('Y-m-d H:i:s'),tenant_require(),$w['id'],$prior['session_id'],$prior['remote_version']]);
        if($cas->rowCount()!==1)throw new RuntimeException('continuation_pointer_changed');
        tenant_query($pdo,"UPDATE westy_alert_queue_items SET status='active',session_id=?,rule_sha256=?,started_at=UTC_TIMESTAMP(),reason='none'
            WHERE tenant_id=? AND id=? AND status='pending'",[$sid,westy_queue_rule_hash($ready['context']),tenant_require(),$item['id']]);
        tenant_query($pdo,'UPDATE westy_alert_queues SET active_item_id=?,updated_at=UTC_TIMESTAMP() WHERE tenant_id=? AND id=?',[$item['id'],tenant_require(),$queue['id']]);
        // This is a cron-driven continuation. The existing automatic origin keeps Stop
        // and current alert-automation policy effective at every later dispatch/claim.
        tenant_query($pdo,'INSERT INTO westy_automatic_queue_origins(tenant_id,queue_id,policy_revision,created_at) VALUES(?,?,?,?)',
            [tenant_require(),$queue['id'],westy_policy_read($pdo)['revision'],gmdate('Y-m-d H:i:s')]);
        $active=['session_id'=>$sid,'previous_session_id'=>(int)$prior['session_id'],'queue_id'=>$queue['id'],'item_id'=>(int)$item['id'],
            'history_sha256'=>$intent['history_sha256'],'request_sha256'=>$intent['request_sha256'],'grant_key'=>$intent['grant']['grant_key'],
            'assignee_id'=>$intent['grant']['assignee_id'],'accepted_version'=>$receipt['version'],'activated_at'=>gmdate('Y-m-d\TH:i:s\Z')];
        if(isset($intent['grant']['issuer']))$active['retry_source']='system';
        westy_continuation_record($pdo,$w['id'],$key,'activated',$active,$uid,(int)$w['agent_id']);
        westy_continuation_current($pdo,westy_workflow_for_session($pdo,$sid));
        if(!ai_staff_intake_allowed($pdo,true))throw new AiStaffRefused('role_stopped');
        return $active;
    });
}

function westy_continuation_save(PDO $pdo,array $intent,string $phase,array $data): array
{
    return mp_active_tenant_write($pdo,tenant_require(),static function()use($pdo,$intent,$phase,$data):array{
        tenant_query($pdo,'SELECT id FROM westy_alert_workflows WHERE tenant_id=? AND id=? FOR UPDATE',[tenant_require(),$intent['workflow']['id']])->fetchColumn();
        return westy_continuation_record($pdo,$intent['workflow']['id'],$intent['continuation_key'],$phase,$data,
            (int)$intent['history']['session']['user_id'],(int)$intent['workflow']['agent_id']);
    });
}

/** Stop after remote acceptance: frozen, existing v1 escalation, never a new execution identity. */
function westy_continuation_stop(PDO $pdo,array $intent,array $status,string $reason,?callable $sender=null): array
{
    $w=$intent['workflow'];$key=$intent['continuation_key'];$sender??='westy_workflow_send';
    $stopped=westy_continuation_record($pdo,$w['id'],$key,'stopped');
    if(!$stopped)$stopped=westy_continuation_save($pdo,$intent,'stopped',['reason'=>$reason,'stopped_at'=>gmdate('Y-m-d\TH:i:s\Z')]);
    $receipt=westy_continuation_accepted($intent,$status);
    if(!$receipt)return ['state'=>'stopped','reason'=>$stopped['reason']];
    westy_continuation_save($pdo,$intent,'accepted',$receipt);
    if(!westy_continuation_owned($intent,$status))return ['state'=>'stopped','reason'=>$stopped['reason']];
    $current=tenant_query($pdo,'SELECT session_id,pending_payload FROM westy_alert_workflows WHERE tenant_id=? AND id=?',
        [tenant_require(),$w['id']])->fetch(PDO::FETCH_ASSOC);
    if(!$current||(int)$current['session_id']!==(int)$w['session_id']||$current['pending_payload']!==null)
        return ['state'=>'stopped','reason'=>'current_association_changed'];
    if(westy_continuation_record($pdo,$w['id'],$key,'escalated'))return ['state'=>'stopped','reason'=>$stopped['reason']];
    $outbox=westy_continuation_record($pdo,$w['id'],$key,'escalation');
    if(!$outbox){
        $payload=westy_workflow_payload(array_replace($w,['remote_version'=>$status['version']]),'escalate',
            isset($intent['grant']['issuer'])
            ?'Westy took the ticket back automatically after nobody had worked it since the handoff. Current checks stopped the continuation before a new session or command started. Human review is needed.'
            :
            'The assignee-granted continuation stopped before a new diagnostic session or endpoint command was started. Current Stop, ownership, policy or execution checks require human review. Prior unsent command history is unchanged.');
        $outbox=westy_continuation_save($pdo,$intent,'escalation',['body'=>json_encode($payload,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES)]);
    }
    $request=json_decode($outbox['body'],true,32,JSON_THROW_ON_ERROR);
    // Later human work wins. An uncertain old escalation never gets a new event/version.
    if($request['expected_version']!==$status['version'])return ['state'=>'stopped','reason'=>'escalation_reconciliation_required'];
    $r=$sender($outbox['body']);
    if(is_array($r)&&westy_workflow_receipt_valid($request,$r)){
        westy_workflow_log($pdo,'event',$w,$request);
        westy_continuation_save($pdo,$intent,'escalated',$r);
        mp_active_tenant_write($pdo,tenant_require(),static function()use($pdo,$w,$r):void{
            tenant_query($pdo,'UPDATE westy_alert_workflows SET remote_version=?,remote_state=?,updated_at=?
                WHERE tenant_id=? AND id=? AND session_id=? AND pending_payload IS NULL AND remote_version<=?',
                [$r['version'],$r['state'],gmdate('Y-m-d H:i:s'),tenant_require(),$w['id'],$w['session_id'],$r['version']]);
            westy_workflow_log($pdo,'received',$w,$r);
        });
    }
    return ['state'=>'stopped','reason'=>$stopped['reason']];
}

/** Only known current-authority refusals stop an intent; database/commit uncertainty stays unresolved. */
function westy_continuation_refusal(Throwable $error): bool
{
    if($error instanceof PDOException)return false;
    return $error instanceof WestyQueueRefused||$error instanceof DesktopRefused
        ||in_array($error->getMessage(),['continuation_session_not_closed','continuation_queue_not_closed','continuation_existing_repair',
            'continuation_unsettled_probe','continuation_unsent_not_proven','continuation_uncovered_execution','continuation_native_unsent_not_proven',
            'continuation_native_receipt_missing','continuation_policy_changed','continuation_stopped','continuation_binding_changed',
            'continuation_repair_binding_changed','continuation_repair_unsent_not_proven','continuation_repair_approval_changed',
            'continuation_repair_native_binding','continuation_repair_history_changed','continuation_repair_window',
            'continuation_ai_unavailable','continuation_device_busy','continuation_pointer_changed','continuation_ownership_changed',
            'continuation_retry_limit','continuation_history_changed','Device execution requires reconciliation','Earlier device execution is unresolved'],true);
}

/** One idempotent two-phase attempt. Caller holds the existing queue mutex; no transaction spans the send. */
function westy_continuation_step(PDO $pdo,string $workflow,?callable $sender=null,bool $allowTakeback=false): array
{
    require_once __DIR__.'/ai_staff.php';
    $w=tenant_query($pdo,'SELECT session_id FROM westy_alert_workflows WHERE tenant_id=? AND id=?',[tenant_require(),$workflow])->fetch(PDO::FETCH_ASSOC);
    if(!$w)return ['state'=>'ineligible'];
    return ai_staff_job_scope($pdo,(int)$w['session_id'],static fn()=>westy_continuation_step_scoped($pdo,$workflow,$sender,$allowTakeback));
}

function westy_continuation_step_scoped(PDO $pdo,string $workflow,?callable $sender=null,bool $allowTakeback=false): array
{
    if($pdo->inTransaction())throw new LogicException('Continuation driver must own its commits');
    $sender??='westy_workflow_send';
    $w=tenant_query($pdo,'SELECT * FROM westy_alert_workflows WHERE tenant_id=? AND id=?',[tenant_require(),$workflow])->fetch(PDO::FETCH_ASSOC);
    if(!$w)return ['state'=>'ineligible'];
    $locks=[];
    try{
        foreach(['start-agent:'.$w['agent_id'],'session:'.$w['session_id']] as $scope){
            $l=diag_lock($pdo,$scope);if($l===null)return ['state'=>'busy'];$locks[]=$l;
        }
        $intent=null;$candidates=[];
        foreach(westy_continuation_records($pdo,$workflow,'intent') as $candidate){
            $active=westy_continuation_record($pdo,$workflow,$candidate['continuation_key'],'activated');
            if($active&&(int)$w['session_id']===$active['session_id']){
                westy_continuation_current($pdo,$w);
                $session=westy_diag_session_get($pdo,tenant_require(),(int)$w['session_id']);
                if($session&&in_array($session['status'],['active','awaiting_approval'],true))return ['state'=>'active']+$active;
            }
            if((int)$candidate['workflow']['session_id']===(int)$w['session_id'])$candidates[]=$candidate;
        }
        $status=westy_continuation_status($w,$sender);
        $grant=$status['pending_grant'];
        foreach($candidates as $candidate){
            // Current assignee intent takes precedence over old accepted/stopped
            // history. It does not settle that history or replay any older action.
            if($grant!==null?$candidate['grant']['grant_key']===$grant['grant_key']
                :westy_continuation_accepted($candidate,$status)!==null){$intent=$candidate;break;}
        }
        if($intent===null){
            if($grant===null){
                if($candidates)return ['state'=>'unresolved','continuation_key'=>$candidates[0]['continuation_key']];
                $recovery=westy_handoff_recovery_step($pdo,$w,$status);
                if($recovery!==null)return $recovery;
                if($allowTakeback)return westy_takeback_step($pdo,$w,$status,$sender);
                return ['state'=>'ineligible'];
            }
            try{$intent=westy_continuation_prepare($pdo,$workflow,$status);}
            catch(Throwable $e){
                if(!westy_continuation_refusal($e))throw $e;
                return ['state'=>'ineligible'];
            }
        }
        $key=$intent['continuation_key'];
        if(westy_continuation_record($pdo,$workflow,$key,'stopped'))return westy_continuation_stop($pdo,$intent,$status,'already_stopped',$sender);
        $receipt=westy_continuation_accepted($intent,$status);
        if(!$receipt){
            $g=$status['pending_grant'];
            if($status['state']!=='needs_human'||!is_array($g))return ['state'=>'unresolved','continuation_key'=>$key];
            if(westy_reset_hash($g)!==westy_reset_hash($intent['grant'])){
                if(isset($intent['grant']['issuer'])||isset($g['issuer']))westy_continuation_require_takeback($pdo,$w,$g);
                return ['state'=>'unresolved','continuation_key'=>$key];
            }
            try{
                $checkedRevision=mp_active_tenant_write($pdo,tenant_require(),static function()use($pdo,$intent):int{
                    $current=tenant_query($pdo,'SELECT * FROM westy_alert_workflows WHERE tenant_id=? AND id=? FOR UPDATE',[tenant_require(),$intent['workflow']['id']])->fetch(PDO::FETCH_ASSOC);
                    if(!$current||(int)$current['session_id']!==(int)$intent['workflow']['session_id'])throw new RuntimeException('continuation_pointer_changed');
                    if(isset($intent['grant']['issuer']))westy_continuation_retry_check($pdo,$current,$intent['grant']);
                    $history=westy_continuation_history($pdo,$current);
                    if(!hash_equals($intent['history_sha256'],westy_reset_hash($history)))throw new RuntimeException('continuation_history_changed');
                    return westy_continuation_ready($pdo,$current,$history)['intake']['revision'];
                });
            }catch(Throwable $e){if(westy_continuation_refusal($e))return westy_continuation_stop($pdo,$intent,$status,'current_authority_changed',$sender);throw $e;}
            if(!westy_continuation_request_current($intent['body']))return ['state'=>'unresolved','reason'=>'request_expired','continuation_key'=>$key];
            $r=$sender($intent['body']);
            $request=westy_continuation_json($intent['body']);
            if(is_array($r)&&westy_continuation_receipt_valid($request??[],$r,$intent['body'],(int)$w['ticket_id'])){
                // The protocol defines exact replay as the original receipt with only this flag changed.
                $original=$r;$original['replayed']=false;westy_continuation_save($pdo,$intent,'accepted',$original);
            }
        }
        // Even a direct success requires fresh current ownership. A historical accepted
        // receipt cannot authorize a session after takeover, closure, Stop or rebinding.
        $revision=$checkedRevision??westy_intake_state($pdo)['revision'];
        $status=westy_continuation_status($w,$sender);
        $receipt=westy_continuation_accepted($intent,$status);
        if(!$receipt)return ['state'=>'unresolved','continuation_key'=>$key];
        westy_continuation_save($pdo,$intent,'accepted',$receipt);
        if(!westy_continuation_owned($intent,$status))return westy_continuation_stop($pdo,$intent,$status,'ownership_changed',$sender);
        try{return ['state'=>'active']+westy_continuation_activate($pdo,$intent,$status,$revision);}
        catch(Throwable $e){if(westy_continuation_refusal($e))return westy_continuation_stop($pdo,$intent,$status,'current_authority_changed',$sender);throw $e;}
    }catch(WestyTakebackPaused){return ['state'=>'held','reason'=>'takeback_disabled'];}
    finally{foreach(array_reverse($locks) as $lock)diag_unlock($pdo,$lock);}
}

/** Read-only discovery, bounded network work; ordinary v1/retired workflows are never resumed. */
function westy_continuation_tick(PDO $pdo): bool
{
    if(!westy_queue_installed($pdo)||westy_policy_read($pdo)===null)return false;
    $rows=tenant_query($pdo,"SELECT w.id,w.session_id FROM westy_alert_workflows w JOIN westy_diag_sessions s ON s.id=w.session_id AND s.tenant_id=w.tenant_id
        WHERE w.tenant_id=? AND w.remote_state IN ('needs_human','working') AND w.pending_payload IS NULL AND w.attempts<10
            AND s.status IN ('done','aborted','error') AND s.closed_at IS NOT NULL
            AND EXISTS(SELECT 1 FROM westy_alert_queue_items i WHERE i.tenant_id=w.tenant_id AND i.session_id=s.id AND i.status='needs_human' AND i.reason IN ('needs_human','execution_unknown','time_limit'))
        ORDER BY w.updated_at,w.id LIMIT 5",[tenant_require()])->fetchAll(PDO::FETCH_ASSOC);
    $sentBefore=westy_takeback_counts()['sent'];
    foreach($rows as $candidate){
        $id=$candidate['id'];
        try{
            $r=westy_continuation_step($pdo,$id,null,westy_takeback_counts()['sent']===$sentBefore);
            if($r['state']==='active')return true;
            if($r['state']==='held')westy_takeback_counts('held');
            if(($r['reason']??null)==='request_expired')westy_takeback_counts('expired');
        }
        catch(WestyTakebackUnbound){
            westy_takeback_counts('unbound');
            try {
                $report=westy_takeback_unbound_seen($pdo,$id);
            } catch (TenantScopeMissing|TenantNotScoped|TenantBindInvalid|TenantModeInvalid|TenantLifecycleInvalid|TenantResolverInvalid $e) {
                throw $e;
            } catch (Throwable) {
                $report=true;
            }
            if($report)fwrite(STDERR,'Westy continuation '.$id.' held: the grant does not match a saved take-back request.'.PHP_EOL);
        }
        catch(Throwable $e){
            if($e instanceof PDOException)throw $e;
            // Do not hide missing v2 capability or corrupt evidence behind a successful v1 fallback.
            fwrite(STDERR,'Westy continuation '.$id.' held: current v2 authority or saved evidence is unavailable.'.PHP_EOL);
        }
        finally{
            // Rotate the bounded discovery page just like the ordinary workflow
            // worker; five cases without grants must not starve a later grant.
            // Only the current workflow visit time changes, never session/execution history.
            mp_active_tenant_write($pdo,tenant_require(),static function()use($pdo,$candidate):void{
                tenant_query($pdo,'UPDATE westy_alert_workflows SET updated_at=? WHERE tenant_id=? AND id=? AND session_id=?',
                    [gmdate('Y-m-d H:i:s'),tenant_require(),$candidate['id'],$candidate['session_id']]);
            });
        }
    }
    return false;
}

/** Explicit archived projection. Strict execution lookup still rejects the old binding. */
function westy_continuation_snapshot(PDO $pdo,array $session): ?array
{
    foreach(westy_continuation_records($pdo,$session['workflow_key'],'intent') as $key=>$intent){
        $prior=$intent['workflow'];
        if((int)$prior['session_id']!==(int)$session['id']||(int)$prior['agent_id']!==(int)$session['agent_id'])continue;
        $active=westy_continuation_record($pdo,$prior['id'],$key,'activated');
        if(!$active)return null;
        $w=tenant_query($pdo,'SELECT * FROM westy_alert_workflows WHERE tenant_id=? AND id=?',[tenant_require(),$prior['id']])->fetch(PDO::FETCH_ASSOC);
        if(!$w||(int)$w['session_id']===(int)$session['id'])throw new RuntimeException('continuation_history_binding_invalid');
        westy_continuation_current($pdo,$w);
        return ['id'=>$prior['id'],'ticket_id'=>$prior['ticket_id'],'ticket_url'=>$prior['ticket_url'],
            'state'=>'continued','archived'=>true,'handoff_pending'=>false,'needs_operator'=>false,
            'approval_policy'=>isset($intent['grant']['issuer'])
                ?'Westy took the ticket back automatically after nobody had worked it since the handoff. A fresh session continued the same ticket with the original command history retained.'
                :(array_filter(array_column($intent['history']['executions'],'delivered_at'))
                ?'The same ticket continued in a fresh session after an assignee grant. Previously delivered commands finished or were settled. Their original results are retained.'
                :'Saved history only. The same ticket continued in a new session after an assignee grant. These old commands were never dispatched; no repair or recovery is claimed.')];
    }
    return null;
}
