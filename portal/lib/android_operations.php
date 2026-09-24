<?php
/** Tenant-safe Android policy assignment, device commands, reconciliation, and normalized alerts. */
declare(strict_types=1);

require_once __DIR__ . '/android_management_workflows.php';

function android_operation_type(string $value): ?string
{
    return in_array($value,['assign_policy','lock','reboot','wipe'],true)?$value:null;
}

function android_operation_device(PDO$pdo,int$tenantId,int$deviceRowId):?array
{
    $row=tenant_query($pdo,'SELECT d.*,m.enterprise_name,m.connection_ref,m.binding_ref,m.suite_customer_id,c.name AS client_name
        FROM android_devices d JOIN android_enterprise_mappings m ON m.tenant_id=d.tenant_id AND m.client_id=d.client_id AND m.id=d.mapping_id
        JOIN clients c ON c.tenant_id=d.tenant_id AND c.id=d.client_id AND c.suite_customer_id=m.suite_customer_id
        WHERE d.tenant_id=? AND d.id=?',[$tenantId,$deviceRowId],$tenantId)->fetch();
    return is_array($row)?$row:null;
}

function android_operation_confirmation(string$type,string$deviceId):string
{
    return strtoupper($type==='wipe'?'WIPE':'COMMAND').' '.$deviceId;
}

function android_operation_response_state(array$response):array
{
    if(isset($response['error']))return['failed',android_enum_text($response['error']['status']??'',64)?:'provider_operation_failed'];
    if(($response['done']??false)===true)return['succeeded',''];
    return['pending',''];
}

function android_operation_request_matches(array$row,array$device,string$type,?array$policy,string$confirmationHash,int$actorId,bool$destructive):bool
{
    $storedPolicy=$row['policy_revision_id']===null?null:(int)$row['policy_revision_id'];
    $expectedPolicy=$policy===null?null:(int)$policy['id'];
    return (int)($row['client_id']??0)===(int)$device['client_id']
        &&(int)($row['mapping_id']??0)===(int)$device['mapping_id']
        &&hash_equals((string)($row['device_resource_name']??''),(string)$device['resource_name'])
        &&hash_equals((string)($row['device_id']??''),(string)$device['device_id'])
        &&hash_equals((string)($row['operation_type']??''),$type)
        &&$storedPolicy===$expectedPolicy
        &&(int)($row['destructive']??0)===($destructive?1:0)
        &&hash_equals((string)($row['confirmation_hash']??''),$confirmationHash)
        &&(int)($row['created_by']??0)===$actorId;
}

/** Commands never retry blindly. A transport ambiguity is durable `unknown` for explicit reconciliation. */
function android_operation_issue(PDO$pdo,int$tenantId,int$deviceRowId,string$type,string$confirmation,bool$destructiveApproved,string$requestKey,int$actorId,string$actorRole,
    ?callable$transport=null,?callable$tokenProvider=null,?int$policyRevisionId=null):array
{
    $type=android_operation_type($type)??throw new AndroidManagementInvalid('Choose a supported Android device operation.');
    if(preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/D',$requestKey)!==1)throw new AndroidManagementInvalid('Operation request key is invalid.');
    if($actorRole!=='admin'||$actorId<=0)throw new AndroidManagementInvalid('An active administrator must authorize Android operations.');
    $device=android_operation_device($pdo,$tenantId,$deviceRowId);if($device===null)throw new AndroidManagementInvalid('Android device was not found.');
    $expected=android_operation_confirmation($type,(string)$device['device_id']);
    if(!hash_equals($expected,$confirmation))throw new AndroidManagementInvalid('Type the exact device confirmation shown.');
    $destructive=$type==='wipe';if($destructive&&!$destructiveApproved)throw new AndroidManagementInvalid('Destructive approval is required before wiping a device.');
    if(!android_binding_matches_mapping(android_enterprise_binding((string)$device['binding_ref']),$device))throw new AndroidProviderFailure('binding_not_approved');
    $policy=null;
    if($type==='assign_policy'){
        $policy=tenant_query($pdo,"SELECT * FROM android_policy_revisions WHERE tenant_id=? AND client_id=? AND mapping_id=? AND id=? AND publish_status='published'",[$tenantId,(int)$device['client_id'],(int)$device['mapping_id'],(int)$policyRevisionId],$tenantId)->fetch();
        if(!is_array($policy))throw new AndroidManagementInvalid('Choose a published policy owned by this Android customer.');
    }
    $confirmationHash=hash('sha256',$confirmation);$connection=android_connection_config((string)$device['connection_ref'])??throw new AndroidProviderFailure('connection_not_configured');$receipt=['id'=>0,'created'=>false];
    try{$receipt=mp_active_tenant_write($pdo,$tenantId,static function(PDO$tx)use($tenantId,$device,$type,$requestKey,$confirmationHash,$actorId,$destructive,$policy):array{
        $suffix=(string)$tx->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'?'':' FOR UPDATE';
        $existing=tenant_query($tx,'SELECT * FROM android_device_operations WHERE tenant_id=? AND request_key=?'.$suffix,[$tenantId,$requestKey],$tenantId)->fetch();
        if(is_array($existing)){
            if(!android_operation_request_matches($existing,$device,$type,$policy,$confirmationHash,$actorId,$destructive))throw new AndroidManagementInvalid('Operation request key was already used for a different request.');
            return['id'=>(int)$existing['id'],'created'=>false];
        }
        $st=tenant_prepare($tx,"INSERT INTO android_device_operations (tenant_id,client_id,mapping_id,request_key,device_resource_name,device_id,operation_type,policy_revision_id,destructive,confirmation_hash,operation_status,created_by,approved_by) VALUES (?,?,?,?,?,?,?,?,?,?,'sending',?,?)",$tenantId);
        $st->execute([$tenantId,(int)$device['client_id'],(int)$device['mapping_id'],$requestKey,$device['resource_name'],$device['device_id'],$type,$policy===null?null:(int)$policy['id'],$destructive?1:0,$confirmationHash,$actorId,$destructive?$actorId:null]);return['id'=>(int)$tx->lastInsertId(),'created'=>true];
    });}catch(PDOException$e){$existing=tenant_query($pdo,'SELECT * FROM android_device_operations WHERE tenant_id=? AND request_key=?',[$tenantId,$requestKey],$tenantId)->fetch();if(is_array($existing)&&android_operation_request_matches($existing,$device,$type,$policy,$confirmationHash,$actorId,$destructive))$receipt=['id'=>(int)$existing['id'],'created'=>false];else throw$e;}
    $operationId=(int)$receipt['id'];
    $current=tenant_query($pdo,'SELECT * FROM android_device_operations WHERE tenant_id=? AND id=?',[$tenantId,$operationId],$tenantId)->fetch();
    if(!is_array($current))throw new AndroidProviderFailure('operation_state_missing');
    if(!$receipt['created']||$current['operation_status']!=='sending')return$current;
    $devicePath='/'.str_replace('%2F','/',rawurlencode((string)$device['resource_name']));
    try{
        if($type==='assign_policy'){$response=android_provider_call($connection,'PATCH',$devicePath,['updateMask'=>'policyName'],['policyName'=>(string)$policy['policy_name']],$transport,$tokenProvider,true);
            $status=isset($response['policyName'])&&hash_equals((string)$policy['policy_name'],(string)$response['policyName'])?'succeeded':'unknown';$providerName='';$failure=$status==='unknown'?'provider_assignment_unconfirmed':'';
        }else{$command=['type'=>strtoupper($type)];
            $response=android_provider_call($connection,'POST',$devicePath.':issueCommand',[],$command,$transport,$tokenProvider,true);
            $providerName=$response['name']??'';if(!is_string($providerName)||strlen($providerName)>384||!str_starts_with($providerName,(string)$device['resource_name'].'/operations/'))throw new AndroidProviderFailure('provider_invalid_response',200,null,true);
            [$status,$failure]=android_operation_response_state($response);
        }
        tenant_query($pdo,'UPDATE android_device_operations SET operation_status=?,provider_operation_name=?,failure_code=?,attempt_count=attempt_count+1,finished_at=? WHERE id=? AND tenant_id=? AND operation_status=\'sending\'',[$status,$providerName,$failure,in_array($status,['succeeded','failed'],true)?gmdate('Y-m-d H:i:s'):null,$operationId,$tenantId],$tenantId);
    }catch(AndroidProviderFailure$e){$status=$e->outcomeUnknown?'unknown':'failed';tenant_query($pdo,'UPDATE android_device_operations SET operation_status=?,failure_code=?,retry_after_seconds=?,attempt_count=attempt_count+1,finished_at=? WHERE id=? AND tenant_id=?',[$status,$e->safeCode,$e->retryAfterSeconds,$status==='failed'?gmdate('Y-m-d H:i:s'):null,$operationId,$tenantId],$tenantId);throw$e;}
    return tenant_query($pdo,'SELECT * FROM android_device_operations WHERE tenant_id=? AND id=?',[$tenantId,$operationId],$tenantId)->fetch();
}

function android_operation_reconcile(PDO$pdo,int$tenantId,int$operationId,int$actorId,?callable$transport=null,?callable$tokenProvider=null):array
{
    if($actorId<=0)throw new AndroidManagementInvalid('Administrator identity is required.');
    $row=tenant_query($pdo,'SELECT o.*,m.connection_ref,m.binding_ref,m.suite_customer_id,m.enterprise_name FROM android_device_operations o JOIN android_enterprise_mappings m ON m.tenant_id=o.tenant_id AND m.client_id=o.client_id AND m.id=o.mapping_id WHERE o.tenant_id=? AND o.id=?',[$tenantId,$operationId],$tenantId)->fetch();
    if(!is_array($row))throw new AndroidManagementInvalid('Android operation was not found.');
    if(!in_array($row['operation_status'],['sending','pending','unknown'],true))return$row;
    if(!android_binding_matches_mapping(android_enterprise_binding((string)$row['binding_ref']),$row))throw new AndroidProviderFailure('binding_not_approved');
    if($row['operation_type']==='assign_policy'){
        $policy=tenant_query($pdo,"SELECT policy_name FROM android_policy_revisions WHERE tenant_id=? AND client_id=? AND mapping_id=? AND id=? AND publish_status='published'",[$tenantId,(int)$row['client_id'],(int)$row['mapping_id'],(int)$row['policy_revision_id']],$tenantId)->fetch();
        if(!is_array($policy))throw new AndroidManagementInvalid('Assigned Android policy revision is no longer available.');
        $connection=android_connection_config((string)$row['connection_ref'])??throw new AndroidProviderFailure('connection_not_configured');
        $path='/'.str_replace('%2F','/',rawurlencode((string)$row['device_resource_name']));$response=android_provider_call($connection,'GET',$path,[],null,$transport,$tokenProvider,false);
        $matched=is_string($response['policyName']??null)&&hash_equals((string)$policy['policy_name'],(string)$response['policyName']);$status=$matched?'succeeded':'failed';$failure=$matched?'':'provider_assignment_mismatch';
        tenant_query($pdo,'UPDATE android_device_operations SET operation_status=?,failure_code=?,last_reconciled_at=?,finished_at=? WHERE tenant_id=? AND id=?',[$status,$failure,gmdate('Y-m-d H:i:s'),gmdate('Y-m-d H:i:s'),$tenantId,$operationId],$tenantId);
        return tenant_query($pdo,'SELECT * FROM android_device_operations WHERE tenant_id=? AND id=?',[$tenantId,$operationId],$tenantId)->fetch();
    }
    if((string)$row['provider_operation_name']===''){tenant_query($pdo,"UPDATE android_device_operations SET last_reconciled_at=?,failure_code='manual_provider_reconciliation_required' WHERE tenant_id=? AND id=?",[gmdate('Y-m-d H:i:s'),$tenantId,$operationId],$tenantId);return tenant_query($pdo,'SELECT * FROM android_device_operations WHERE tenant_id=? AND id=?',[$tenantId,$operationId],$tenantId)->fetch();}
    $connection=android_connection_config((string)$row['connection_ref'])??throw new AndroidProviderFailure('connection_not_configured');
    $path='/'.str_replace('%2F','/',rawurlencode((string)$row['provider_operation_name']));
    $response=android_provider_call($connection,'GET',$path,[],null,$transport,$tokenProvider,false);[$status,$failure]=android_operation_response_state($response);
    tenant_query($pdo,'UPDATE android_device_operations SET operation_status=?,failure_code=?,last_reconciled_at=?,finished_at=? WHERE tenant_id=? AND id=?',[$status,$failure,gmdate('Y-m-d H:i:s'),in_array($status,['succeeded','failed'],true)?gmdate('Y-m-d H:i:s'):null,$tenantId,$operationId],$tenantId);
    return tenant_query($pdo,'SELECT * FROM android_device_operations WHERE tenant_id=? AND id=?',[$tenantId,$operationId],$tenantId)->fetch();
}

function android_operations(PDO$pdo,int$tenantId,int$limit=100):array
{
    $limit=max(1,min(200,$limit));return tenant_query($pdo,'SELECT o.*,c.name AS client_name FROM android_device_operations o JOIN clients c ON c.tenant_id=o.tenant_id AND c.id=o.client_id WHERE o.tenant_id=? ORDER BY o.created_at DESC,o.id DESC LIMIT '.$limit,[$tenantId],$tenantId)->fetchAll();
}

function android_security_ingest(PDO$pdo,int$tenantId,int$mappingId,array$devices):void
{
    if(!android_operations_schema_available($pdo,$tenantId))return;
    mp_active_tenant_write($pdo,$tenantId,static function(PDO$tx)use($tenantId,$mappingId,$devices):void{
        $mapping=android_mapping_lock($tx,$tenantId,$mappingId);if($mapping===null)throw new AndroidManagementInvalid('Android mapping was not found.');$now=gmdate('Y-m-d H:i:s');$seen=[];
        foreach($devices as$device){if(!is_array($device)||android_resource_name($device['resource_name']??null,(string)$mapping['enterprise_name'])===null)continue;
            foreach(($device['security_alerts']??[])as$alert){if(!is_array($alert))continue;$category=(string)($alert['category']??'');$severity=(string)($alert['severity']??'');$reason=android_enum_text($alert['reason']??'',64);$summary=android_text($alert['summary']??'',255);
                if(!in_array($category,['policy_noncompliance','device_posture','security_patch','encryption','provider'],true)||!in_array($severity,['info','warning','critical'],true)||$summary==='')continue;
                $key=hash('sha256',$device['resource_name'].'|'.$category.'|'.$reason.'|'.$summary);$seen[]=$key;
                $existing=tenant_query($tx,'SELECT id FROM android_security_alerts WHERE tenant_id=? AND device_resource_name=? AND source_key=?',[$tenantId,$device['resource_name'],$key],$tenantId)->fetch();
                if(is_array($existing))tenant_query($tx,"UPDATE android_security_alerts SET severity=?,summary=?,alert_status='open',provider_reason=?,last_seen_at=?,resolved_at=NULL WHERE tenant_id=? AND id=?",[$severity,$summary,$reason,$now,$tenantId,(int)$existing['id']],$tenantId);
                else{ $st=tenant_prepare($tx,"INSERT INTO android_security_alerts (tenant_id,client_id,mapping_id,device_resource_name,source_key,category,severity,summary,alert_status,provider_reason,first_seen_at,last_seen_at) VALUES (?,?,?,?,?,?,?,?, 'open',?,?,?)",$tenantId);$st->execute([$tenantId,(int)$mapping['client_id'],$mappingId,$device['resource_name'],$key,$category,$severity,$summary,$reason,$now,$now]); }
            }
        }
        if($seen===[])tenant_query($tx,"UPDATE android_security_alerts SET alert_status='resolved',resolved_at=COALESCE(resolved_at,?) WHERE tenant_id=? AND mapping_id=? AND alert_status='open'",[$now,$tenantId,$mappingId],$tenantId);
        else{$ph=implode(',',array_fill(0,count($seen),'?'));tenant_query($tx,"UPDATE android_security_alerts SET alert_status='resolved',resolved_at=COALESCE(resolved_at,?) WHERE tenant_id=? AND mapping_id=? AND alert_status='open' AND source_key NOT IN ($ph)",array_merge([$now,$tenantId,$mappingId],$seen),$tenantId);}
    });
}

function android_security_alerts(PDO$pdo,int$tenantId):array
{
    return tenant_query($pdo,"SELECT a.*,c.name AS client_name,d.device_id,d.model FROM android_security_alerts a JOIN clients c ON c.tenant_id=a.tenant_id AND c.id=a.client_id LEFT JOIN android_devices d ON d.tenant_id=a.tenant_id AND d.client_id=a.client_id AND d.mapping_id=a.mapping_id AND d.resource_name=a.device_resource_name WHERE a.tenant_id=? ORDER BY CASE WHEN a.alert_status='open' THEN 0 ELSE 1 END,CASE a.severity WHEN 'critical' THEN 0 WHEN 'warning' THEN 1 ELSE 2 END,a.last_seen_at DESC",[$tenantId],$tenantId)->fetchAll();
}
