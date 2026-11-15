<?php
/** Server-derived, exact-device assignment contract for default-off SNMP health polling. */
declare(strict_types=1);
require_once __DIR__.'/snmp_health_monitoring.php';
require_once __DIR__.'/snmp_polling.php';
require_once __DIR__.'/snmp_health_pilot.php';

function snmp_health_runtime_ready(?array $raw=null,?PDO$pdo=null,?array$pilotState=null,?DateTimeImmutable$now=null):bool
{
    $settings=snmp_foundation_settings($raw);
    if(!snmp_health_gates_exact($settings)||snmp_polling_master_secret($raw)===null)return false;
    $state=$pilotState??snmp_health_pilot_window_load($now,false);
    if($state===null||snmp_health_pilot_window_sanitize($state,$now,false)===null)return false;
    return$pdo===null||snmp_collector_health_schema_available($pdo);
}

/** @return list<array{device_id:int,ip:string}>|null */
function snmp_health_targets_sanitize($raw):?array
{
    if(!is_array($raw)||!array_is_list($raw)||count($raw)<1||count($raw)>MP_SNMP_HEALTH_MAX_TARGETS)return null;
    $out=[];$devices=[];$ips=[];
    foreach($raw as$target){
        if(!is_array($target)||array_is_list($target))return null;
        $keys=array_keys($target);sort($keys);
        if($keys!==['device_id','ip']
            ||filter_var($target['device_id']??null,FILTER_VALIDATE_INT)===false||(int)$target['device_id']<=0)return null;
        $deviceId=(int)$target['device_id'];$ip=snmp_health_private_ipv4($target['ip']??null);
        if($ip===null||isset($devices[$deviceId])||isset($ips[$ip]))return null;
        $devices[$deviceId]=true;$ips[$ip]=true;$out[]=['device_id'=>$deviceId,'ip'=>$ip];
    }
    return$out;
}

/** @return list<array<string,mixed>> */
function snmp_health_eligible_candidates(array$rows,DateTimeImmutable$freshAfter):array
{
    $eligible=snmp_collector_eligible_candidates($rows,$freshAfter);
    $eligible=array_values(array_filter($eligible,'snmp_health_pilot_agent_supported'));
    usort($eligible,'snmp_collector_candidate_compare');
    return$eligible;
}

/** @return list<array{device_id:int,ip:string}> */
function snmp_health_due_targets(PDO$pdo,int$tenantId,int$clientId,int$profileId,DateTimeImmutable$now):array
{
    $st=tenant_prepare($pdo,"SELECT d.id AS device_id,a.ip_address
        FROM network_devices d
        JOIN network_device_addresses a ON a.tenant_id=d.tenant_id AND a.device_id=d.id AND a.is_primary=1
        LEFT JOIN network_device_poll_state s ON s.tenant_id=d.tenant_id AND s.device_id=d.id
        WHERE d.tenant_id=? AND a.tenant_id=? AND (s.tenant_id=? OR s.tenant_id IS NULL)
          AND d.client_id=? AND d.discovery_profile_id=? AND d.device_status<>'retired'
          AND NOT EXISTS(
            SELECT 1 FROM network_device_addresses a2
            JOIN network_devices d2 ON d2.tenant_id=a2.tenant_id AND d2.id=a2.device_id
            WHERE a2.tenant_id=d.tenant_id AND d2.tenant_id=d.tenant_id
              AND a2.is_primary=1 AND a2.ip_address=a.ip_address AND d2.id<>d.id
              AND d2.client_id=d.client_id AND d2.discovery_profile_id=d.discovery_profile_id
              AND d2.device_status<>'retired'
          )
          AND (s.device_id IS NULL OR s.next_poll_at IS NULL OR s.next_poll_at<=?)
        ORDER BY COALESCE(s.next_poll_at,'1970-01-01 00:00:00'),d.id
        LIMIT ".MP_SNMP_HEALTH_MAX_TARGETS,$tenantId);
    $st->execute([$tenantId,$tenantId,$tenantId,$clientId,$profileId,snmp_collector_db_time($now)]);
    $out=[];foreach($st->fetchAll()as$row){$ip=snmp_health_private_ipv4($row['ip_address']??null);
        if($ip!==null)$out[]=['device_id'=>(int)$row['device_id'],'ip'=>$ip];}
    return snmp_health_targets_sanitize($out)??[];
}

/** @return array{status:string,lease?:array<string,mixed>} */
function snmp_health_claim(PDO$pdo,int$authenticatedAgentId,?DateTimeImmutable$now=null,?array$rawSettings=null,
    ?array$pilotState=null):array
{
    $settings=snmp_foundation_settings($rawSettings);if(!snmp_health_gates_exact($settings))return['status'=>'disabled'];
    if($pdo->inTransaction()||!$pdo->beginTransaction())throw new RuntimeException('health claim transaction unavailable');
    try{
        $agent=snmp_collector_agent_context($pdo,$authenticatedAgentId,true);
        if(!snmp_health_pilot_agent_supported($agent)){$pdo->rollBack();return['status'=>'unsupported'];}
        $clock=snmp_collector_now($now);$window=$pilotState??snmp_health_pilot_window_load($clock,false);
        if($window===null||snmp_health_pilot_window_sanitize($window,$clock,false)===null){
            $pdo->rollBack();return['status'=>'disabled'];
        }
        $tenantId=(int)$agent['tenant_id'];$clientId=(int)$agent['client_id'];
        if(!snmp_health_pilot_window_allows_agent($window,$tenantId,$clientId,$authenticatedAgentId,$clock)){
            $pdo->rollBack();return['status'=>'no_assignment'];
        }
        $st=tenant_prepare($pdo,"SELECT p.id,p.tenant_id,p.client_id,p.site_id,p.credential_id,p.polling_interval_sec,
                p.lease_owner_agent_id,p.lease_generation,p.lease_expires_at,nc.collector_role,nc.priority_rank,
                cr.protocol_version
            FROM network_collectors nc
            JOIN network_scan_profiles p ON p.tenant_id=nc.tenant_id AND p.id=nc.profile_id
            JOIN network_credentials cr ON cr.tenant_id=p.tenant_id AND cr.client_id=p.client_id AND cr.id=p.credential_id
            WHERE nc.tenant_id=? AND p.tenant_id=? AND cr.tenant_id=? AND nc.agent_id=? AND p.client_id=?
              AND p.is_enabled=1 AND nc.is_enabled=1 AND cr.is_active=1
            ORDER BY p.id FOR UPDATE",$tenantId);
        $st->execute([$tenantId,$tenantId,$tenantId,$authenticatedAgentId,$clientId]);$profiles=$st->fetchAll();
        foreach(is_array($profiles)?$profiles:[]as$profile){
            $profileId=(int)$profile['id'];
            $contract=snmp_health_pilot_window_contract($window,$tenantId,$clientId,$authenticatedAgentId,$profileId,$clock);
            if($contract===null)continue;
            $contractRow=snmp_health_pilot_runtime_contract_row($pdo,$tenantId,$clientId,$authenticatedAgentId,$contract);
            $agentSite=$agent['site_id']===null?null:(int)$agent['site_id'];
            if($contractRow===null||!snmp_health_pilot_runtime_contract_matches($contract,$contractRow,$authenticatedAgentId,$agentSite))continue;
            $siteId=$profile['site_id']===null?null:(int)$profile['site_id'];
            if($siteId!==null&&$siteId!==(int)($agent['site_id']??0))continue;
            if((string)$profile['protocol_version']==='v2c'&&!$settings['allow_v2c'])continue;
            $owner=(int)($profile['lease_owner_agent_id']??0);$expires=(string)($profile['lease_expires_at']??'');
            if($owner>0&&$expires>snmp_collector_db_time($clock))continue;
            $freshAfter=$clock->modify('-'.$settings['collector_stale_after_sec'].' seconds');
            $candidates=snmp_health_eligible_candidates(
                snmp_collector_profile_candidates($pdo,$tenantId,$profileId),$freshAfter);
            if($candidates===[]||(int)$candidates[0]['agent_id']!==$authenticatedAgentId)continue;
            $targets=snmp_health_due_targets($pdo,$tenantId,$clientId,$profileId,$clock);
            $windowTargets=snmp_health_pilot_window_targets($window,$tenantId,$clientId,$authenticatedAgentId,$profileId,$clock);
            if($targets===[]||$windowTargets===null||$targets!==$windowTargets)continue;
            $token=snmp_collector_token_issue();$generation=(int)$profile['lease_generation']+1;
            if($generation<1)throw new RuntimeException('health lease generation overflow');
            $expiry=snmp_health_poll_expiry($window,$clock->modify('+'.$settings['collector_lease_sec'].' seconds'),$clock);
            if($expiry===null){$pdo->rollBack();return['status'=>'disabled'];}
            snmp_collector_reclaim_profile_work($pdo,$tenantId,$profileId,$clock);
            $update=tenant_prepare($pdo,'UPDATE network_scan_profiles SET lease_owner_agent_id=?,lease_token_hash=?,
                    lease_generation=?,lease_acquired_at=?,lease_renewed_at=?,lease_expires_at=?
                WHERE tenant_id=? AND id=?',$tenantId);
            $at=snmp_collector_db_time($clock);$update->execute([$authenticatedAgentId,hash('sha256',$token),
                $generation,$at,$at,snmp_collector_db_time($expiry),$tenantId,$profileId]);
            if($update->rowCount()!==1)throw new RuntimeException('health lease write failed');
            if(!snmp_health_poll_admission_current($window,$pilotState,$now)){
                $pdo->rollBack();return['status'=>'disabled'];
            }
            if(!$pdo->commit())throw new RuntimeException('health claim commit failed');
            return['status'=>'assigned','lease'=>['operation'=>'health_poll','profile_id'=>$profileId,
                'tenant_id'=>$tenantId,'client_id'=>$clientId,'site_id'=>$siteId,
                'credential_id'=>$contract['credential_id'],'credential_protocol'=>$contract['protocol_version'],
                'polling_interval_sec'=>$contract['polling_interval_sec'],'collector_role'=>(string)$profile['collector_role'],
                'generation'=>$generation,'lease_token'=>$token,'expires_at'=>snmp_collector_db_time($expiry),
                'targets'=>$targets]];
        }
        $pdo->rollBack();return['status'=>'no_assignment'];
    }catch(Throwable$e){if($pdo->inTransaction())$pdo->rollBack();throw$e;}
}

/** @return array{run_id:int,credential:array<string,string>,targets:list<array{device_id:int,ip:string}>} */
function snmp_health_materialize_assignment(PDO$pdo,int$agentId,string$agentBearer,array$lease,?array$rawSettings=null,
    ?array$pilotState=null):array
{
    $settings=snmp_foundation_settings($rawSettings);$master=snmp_polling_master_secret($rawSettings);
    if(!snmp_health_gates_exact($settings)||$master===null)throw new RuntimeException('SNMP health polling is unavailable');
    $profileId=(int)($lease['profile_id']??0);$generation=(int)($lease['generation']??0);
    $token=(string)($lease['lease_token']??'');$targets=snmp_health_targets_sanitize($lease['targets']??null);
    if(($lease['operation']??null)!=='health_poll'||$profileId<=0||$generation<=0
        ||!snmp_collector_token_valid($token)||$targets===null)throw new InvalidArgumentException('invalid health lease');
    if($pdo->inTransaction()||!$pdo->beginTransaction())throw new RuntimeException('health assignment transaction unavailable');
    try{
        $agent=snmp_collector_agent_context($pdo,$agentId,true);if(!snmp_health_pilot_agent_supported($agent))throw new RuntimeException('unsupported health collector');
        $tenantId=(int)$agent['tenant_id'];$clientId=(int)$agent['client_id'];$hash=hash('sha256',$token);
        $clock=snmp_collector_now();$window=$pilotState??snmp_health_pilot_window_load($clock,false);
        $contract=$window===null?null:snmp_health_pilot_window_contract($window,$tenantId,$clientId,$agentId,$profileId,$clock);
        if($contract===null)throw new RuntimeException('health pilot window is closed');
        $windowTargets=snmp_health_pilot_window_targets($window,$tenantId,$clientId,$agentId,$profileId,$clock);
        if($windowTargets===null||$windowTargets!==$targets)throw new RuntimeException('health pilot target scope changed');
        $contractRow=snmp_health_pilot_runtime_contract_row($pdo,$tenantId,$clientId,$agentId,$contract);
        $agentSite=($agent['site_id']??null)===null?null:(int)$agent['site_id'];
        if($contractRow===null||!snmp_health_pilot_runtime_contract_matches($contract,$contractRow,$agentId,$agentSite))
            throw new RuntimeException('health pilot contract changed');
        $st=tenant_prepare($pdo,"SELECT p.id,p.lease_generation,p.lease_expires_at,p.client_id,p.site_id,
                p.credential_id,p.polling_interval_sec,nc.id AS collector_id,
                cr.protocol_version,cr.security_level,cr.username,cr.auth_protocol,cr.privacy_protocol,
                cr.secret_enc,cr.key_version
            FROM network_scan_profiles p
            JOIN network_credentials cr ON cr.tenant_id=p.tenant_id AND cr.client_id=p.client_id AND cr.id=p.credential_id
            JOIN network_collectors nc ON nc.tenant_id=p.tenant_id AND nc.profile_id=p.id
            WHERE p.tenant_id=? AND cr.tenant_id=? AND p.id=? AND p.client_id=? AND p.lease_owner_agent_id=?
              AND p.lease_token_hash=? AND p.lease_generation=? AND p.lease_expires_at>NOW()
              AND p.is_enabled=1 AND cr.is_active=1 AND nc.agent_id=? AND nc.id=? AND nc.is_enabled=1 FOR UPDATE",$tenantId);
        $st->execute([$tenantId,$tenantId,$profileId,$clientId,$agentId,$hash,$generation,$agentId,$contract['collector_id']]);$row=$st->fetch();
        if(!is_array($row)||($row['site_id']!==null&&(int)$row['site_id']!==(int)($agent['site_id']??0))
            ||(int)$row['credential_id']!==$contract['credential_id']
            ||(int)$row['polling_interval_sec']!==$contract['polling_interval_sec']
            ||(string)$row['protocol_version']!==$contract['protocol_version']
            ||(string)$row['security_level']!==$contract['security_level']
            ||(string)$row['auth_protocol']!==$contract['auth_protocol']
            ||(string)$row['privacy_protocol']!==$contract['privacy_protocol'])
            throw new RuntimeException('health lease is not materializable');
        $ids=array_column($targets,'device_id');$marks=implode(',',array_fill(0,count($ids),'?'));
        $verify=tenant_prepare($pdo,"SELECT d.id AS device_id,a.ip_address FROM network_devices d
            JOIN network_device_addresses a ON a.tenant_id=d.tenant_id AND a.device_id=d.id AND a.is_primary=1
            WHERE d.tenant_id=? AND a.tenant_id=? AND d.client_id=? AND d.discovery_profile_id=?
              AND d.device_status<>'retired' AND d.id IN ($marks) ORDER BY d.id",$tenantId);
        $verify->execute(array_merge([$tenantId,$tenantId,$clientId,$profileId],$ids));$stored=[];
        foreach($verify->fetchAll()as$item)$stored[(int)$item['device_id']]=(string)$item['ip_address'];
        foreach($targets as$target)if(($stored[$target['device_id']]??null)!==$target['ip'])
            throw new RuntimeException('health target changed before materialization');
        $secret=snmp_secret_decrypt((string)$row['secret_enc'],$master,$tenantId,$clientId,
            (string)$row['protocol_version'],(int)$row['key_version']);
        $payload=$secret===null?null:snmp_polling_credential_payload($row,$secret,$settings['allow_v2c']);
        if($payload===null)throw new RuntimeException('health credential is unavailable');
        /* Materialization can be retried after an interrupted HTTP response. The profile lease is
           generation-fenced, so an existing non-terminal run for this exact generation must be
           reused rather than cancelled and reinserted through the unique generation key. */
        $existing=tenant_prepare($pdo,"SELECT id,collector_agent_id,run_status FROM network_poll_runs
            WHERE tenant_id=? AND profile_id=? AND lease_generation=? FOR UPDATE",$tenantId);
        $existing->execute([$tenantId,$profileId,$generation]);$prior=$existing->fetch();
        if(is_array($prior)){
            if((int)$prior['collector_agent_id']!==$agentId
                ||!in_array((string)$prior['run_status'],['queued','running'],true))
                throw new RuntimeException('health poll generation is already terminal');
            $runId=(int)$prior['id'];
            $assigned=tenant_prepare($pdo,"SELECT device_id,ip_address FROM network_poll_run_targets
                WHERE tenant_id=? AND poll_run_id=? ORDER BY target_ordinal",$tenantId);
            $assigned->execute([$tenantId,$runId]);$persisted=[];
            foreach($assigned->fetchAll()as$item)$persisted[]=['device_id'=>(int)$item['device_id'],'ip'=>(string)$item['ip_address']];
            if($persisted!==$targets)throw new RuntimeException('health poll generation target mismatch');
        }else{
            $replace=tenant_prepare($pdo,"UPDATE network_poll_runs SET run_status='cancelled',failure_code='',
                    finished_at=GREATEST(COALESCE(started_at,scheduled_at),NOW())
                WHERE tenant_id=? AND profile_id=? AND lease_generation<>?
                  AND run_status IN ('queued','running')",$tenantId);
            $replace->execute([$tenantId,$profileId,$generation]);
            $insert=tenant_prepare($pdo,"INSERT INTO network_poll_runs
                (tenant_id,profile_id,collector_agent_id,lease_generation,run_status,scheduled_at,started_at)
                VALUES(?,?,?,?,'running',NOW(),NOW())",$tenantId);
            $insert->execute([$tenantId,$profileId,$agentId,$generation]);$runId=(int)$pdo->lastInsertId();
            if($runId<=0)throw new RuntimeException('health poll run was not created');
            $targetInsert=tenant_prepare($pdo,"INSERT INTO network_poll_run_targets
                (tenant_id,poll_run_id,device_id,target_ordinal,ip_address,target_status,assigned_at)
                VALUES(?,?,?,?,?,'pending',NOW())",$tenantId);
            foreach($targets as$index=>$target)$targetInsert->execute([$tenantId,$runId,$target['device_id'],$index+1,$target['ip']]);
        }
        $leaseExpiry=new DateTimeImmutable((string)$row['lease_expires_at'],new DateTimeZone('UTC'));
        $ttl=$clock->modify('+'.MP_SNMP_CREDENTIAL_TTL_SEC.' seconds');
        $envelopeExpiry=snmp_health_poll_expiry($window,min($ttl,$leaseExpiry),$clock);
        if($envelopeExpiry===null)throw new RuntimeException('health admission or lease is closed');
        $expiresAt=snmp_collector_db_time($envelopeExpiry);
        $json=json_encode($payload,JSON_UNESCAPED_SLASHES);if(!is_string($json))throw new RuntimeException('health credential encoding failed');
        $envelope=snmp_polling_envelope_seal($json,$agentBearer,$profileId,$generation,$expiresAt);
        if(!snmp_health_poll_admission_current($window,$pilotState))throw new RuntimeException('health admission changed');
        if(!$pdo->commit())throw new RuntimeException('health assignment commit failed');
        return['run_id'=>$runId,'credential'=>$envelope,'targets'=>$targets];
    }catch(Throwable$e){if($pdo->inTransaction())$pdo->rollBack();throw$e;}
}

/**
 * Intercept health-only renewals before the generic discovery renewer. Missing, invalid or expired
 * state clears the matching lease. Finite pilot renewals cannot cross the hard deadline.
 * @return array{matched:bool,status:string,expires_at?:string}
 */
function snmp_health_pilot_renew(PDO$pdo,int$agentId,string$token,int$generation,
    ?DateTimeImmutable$now=null,?array$rawSettings=null,?array$pilotState=null):array
{
    if($agentId<=0||$generation<=0||!snmp_collector_token_valid($token))throw new InvalidArgumentException('invalid health renewal');
    $configured=$rawSettings;
    if($configured===null){$value=cfg('network_snmp',[]);$configured=is_array($value)?$value:[];}
    /* The gate must take the same path as the claim: null on the request path, so the runtime
       interlock (Stop marker, admission, consent-scoped scanning) applies. Passing the config array
       here made it hermetic, so with scanning on every renewal cancelled its own run (2026-11-15). */
    $settings=snmp_foundation_settings($rawSettings);
    if(!snmp_collector_health_runs_available($pdo))return['matched'=>false,'status'=>'no_assignment'];
    $safeGates=snmp_health_gates_exact($settings);
    $hash=hash('sha256',$token);
    if($pdo->inTransaction()||!$pdo->beginTransaction())throw new RuntimeException('health renewal transaction unavailable');
    try{
        $agent=snmp_collector_agent_context($pdo,$agentId,true);$tenantId=(int)$agent['tenant_id'];$clientId=(int)$agent['client_id'];
        $clock=snmp_collector_now($now);
        $st=tenant_prepare($pdo,'SELECT id,lease_generation,lease_expires_at FROM network_scan_profiles
            WHERE tenant_id=? AND client_id=? AND lease_owner_agent_id=? AND lease_token_hash=? FOR UPDATE',$tenantId);
        $st->execute([$tenantId,$clientId,$agentId,$hash]);$profile=$st->fetch();
        if(!is_array($profile)){$pdo->rollBack();return['matched'=>false,'status'=>'no_assignment'];}
        $profileId=(int)$profile['id'];
        $run=tenant_prepare($pdo,'SELECT id,run_status FROM network_poll_runs
            WHERE tenant_id=? AND profile_id=? AND collector_agent_id=? AND lease_generation=? FOR UPDATE',$tenantId);
        $run->execute([$tenantId,$profileId,$agentId,$generation]);$healthRuns=$run->fetchAll();
        if(!is_array($healthRuns)||$healthRuns===[]){$pdo->rollBack();return['matched'=>false,'status'=>'no_assignment'];}
        if(count($healthRuns)!==1)throw new RuntimeException('health renewal matched multiple runs');
        $healthRun=$healthRuns[0];
        if((int)$profile['lease_generation']!==$generation){$pdo->rollBack();return['matched'=>true,'status'=>'superseded'];}
        $window=$pilotState??snmp_health_pilot_window_load($clock,false);
        $contract=$window===null?null:snmp_health_pilot_window_contract($window,$tenantId,$clientId,$agentId,$profileId,$clock);
        $contractRow=$contract===null?null:snmp_health_pilot_runtime_contract_row($pdo,$tenantId,$clientId,$agentId,$contract);
        $agentSite=($agent['site_id']??null)===null?null:(int)$agent['site_id'];
        $binding=$contract!==null&&$contractRow!==null
            &&snmp_health_pilot_runtime_contract_matches($contract,$contractRow,$agentId,$agentSite);
        $assigned=tenant_prepare($pdo,'SELECT device_id,ip_address FROM network_poll_run_targets
            WHERE tenant_id=? AND poll_run_id=? ORDER BY target_ordinal FOR UPDATE',$tenantId);
        $assigned->execute([$tenantId,(int)$healthRun['id']]);$persisted=[];
        foreach($assigned->fetchAll()as$item)$persisted[]=['device_id'=>(int)$item['device_id'],'ip'=>(string)$item['ip_address']];
        $runScope=$contract!==null&&$persisted===[['device_id'=>$contract['device_id'],'ip'=>$contract['ip']]];
        $allowed=$safeGates&&snmp_health_pilot_agent_supported($agent)
            &&$binding&&$runScope
            &&($window['kind']!==MP_SNMP_HEALTH_MONITORING_KIND
                ||snmp_health_pilot_runtime_preflight($configured,true,true,$window)['ok'])
            &&in_array((string)$healthRun['run_status'],['queued','running'],true)
            &&(string)$profile['lease_expires_at']>snmp_collector_db_time($clock);
        $expiry=$allowed?snmp_health_poll_expiry($window,$clock->modify('+'.$settings['collector_lease_sec'].' seconds'),$clock):null;
        if($expiry===null||!snmp_health_poll_admission_current($window,$pilotState,$now)){
            /* Once this lease is cleared, the agent's best-effort release can no longer identify
               its health run. Cancel the exact fenced generation first so an expired window,
               unsafe gate drift, or a lost transient timer cannot strand running work. */
            $cancel=tenant_prepare($pdo,"UPDATE network_poll_runs SET run_status='cancelled',failure_code='',
                    targets_attempted=0,targets_reachable=0,targets_failed=0,is_truncated=0,
                    finished_at=GREATEST(COALESCE(started_at,scheduled_at),NOW())
                WHERE tenant_id=? AND profile_id=? AND collector_agent_id=? AND lease_generation=?
                  AND run_status IN ('queued','running')",$tenantId);
            $cancel->execute([$tenantId,$profileId,$agentId,$generation]);
            if($cancel->rowCount()>1)throw new RuntimeException('health renewal matched multiple runs');
            $clear=tenant_prepare($pdo,'UPDATE network_scan_profiles SET lease_owner_agent_id=NULL,lease_token_hash=NULL,
                    lease_acquired_at=NULL,lease_renewed_at=NULL,lease_expires_at=NULL
                WHERE tenant_id=? AND id=? AND lease_owner_agent_id=? AND lease_token_hash=? AND lease_generation=?',$tenantId);
            $clear->execute([$tenantId,$profileId,$agentId,$hash,$generation]);$pdo->commit();
            return['matched'=>true,'status'=>'expired'];
        }
        $up=tenant_prepare($pdo,'UPDATE network_scan_profiles SET lease_renewed_at=?,lease_expires_at=?
            WHERE tenant_id=? AND id=? AND lease_owner_agent_id=? AND lease_token_hash=? AND lease_generation=?',$tenantId);
        $at=snmp_collector_db_time($clock);$until=snmp_collector_db_time($expiry);
        $up->execute([$at,$until,$tenantId,$profileId,$agentId,$hash,$generation]);
        /* MySQL reports changed rows rather than matched rows. A fast one-target poll can claim and
           renew within the same DATETIME second while the hard pilot deadline also leaves the
           expiry unchanged. The locked profile and every ownership predicate above still prove the
           exact lease, so zero changed rows is an idempotent renewal; more than one is impossible. */
        if($up->rowCount()>1)throw new RuntimeException('health renewal matched multiple leases');
        if(!snmp_health_poll_admission_current($window,$pilotState,$now)){
            $pdo->rollBack();return['matched'=>true,'status'=>'expired'];
        }
        $pdo->commit();return['matched'=>true,'status'=>'renewed','expires_at'=>$until];
    }catch(Throwable$e){if($pdo->inTransaction())$pdo->rollBack();throw$e;}
}
