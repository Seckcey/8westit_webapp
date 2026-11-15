<?php
/**
 * Milepost network scanning beside ongoing SNMP health: the operator steps behind
 * `cron/snmp_health_pilot.php enable-discovery | disable-discovery` and the discovery part of Stop.
 *
 * The cron script owns the fixed files (config literal, root-owned admission) and passes them in as
 * small callables, so every step, refusal and compensation here runs against a real database in
 * tests. Nothing here reads or prints a credential, a community, a username's secret or a range in
 * an audit row; receipts and audit rows carry ids, counts and check names only.
 *
 * - enable-discovery opts ONE discovery profile in beside admitted health: consent (an explicit,
 *   active admin of the tenant and the exact ranges), then the admission opt-in, then the profile and
 *   collector rows, then the `discovery_enabled` literal. Any failure puts every step back.
 *   `--check` runs the same preflight and changes nothing.
 * - disable-discovery is safe in any state and idempotent: literal off first, then revoke consent and
 *   quiet the rows, then remove the opt-in.
 * - Stop quiets the opted-in profiles and leaves their consent intact; the literal is turned off by
 *   Stop's config step.
 * Health profiles (any health run or poll-state row, or an admitted target) are never touched.
 */
declare(strict_types=1);
require_once __DIR__.'/snmp_health_pilot.php';
require_once __DIR__.'/snmp_discovery_consent.php';

const MP_SNMP_DISCOVERY_ENABLE_CONFIRM='ENABLE_SNMP_DISCOVERY_BESIDE_ADMITTED_HEALTH';
const MP_SNMP_DISCOVERY_DISABLE_CONFIRM='DISABLE_SNMP_DISCOVERY_BESIDE_ADMITTED_HEALTH';

/** An enable step failed after it began changing things; `compensation` says what was put back and what was not. */
final class SnmpDiscoveryStepFailed extends RuntimeException
{
    /** @param array<string,mixed> $compensation */
    public function __construct(string$message,public readonly array$compensation,?Throwable$previous=null)
    {
        parent::__construct($message,0,$previous);
    }
}

/** Canonical ongoing admission with the discovery opt-in replaced (an empty list removes it), or null. */
function snmp_discovery_admission_with_opt_in(array$window,array$profileIds,?DateTimeImmutable$now=null):?array
{
    if(($window['kind']??null)!==MP_SNMP_HEALTH_MONITORING_KIND)return null;
    unset($window[MP_SNMP_DISCOVERY_OPT_IN]);
    $ids=[];foreach($profileIds as$id){if(!is_int($id)||$id<=0)return null;$ids[$id]=$id;}
    $ids=array_values($ids);sort($ids,SORT_NUMERIC);
    if($ids!==[])$window[MP_SNMP_DISCOVERY_OPT_IN]=$ids;
    return snmp_health_pilot_window_sanitize($window,$now,false,($window['status']??null)==='stopping');
}

/** A profile that is an admitted health target, or that health has ever used. */
function snmp_discovery_profile_protected(PDO$pdo,int$tenantId,int$profileId,?array$admission):bool
{
    if(is_array($admission))foreach(($admission['targets']??[])as$target)if((int)($target['profile_id']??0)===$profileId)return true;
    return snmp_discovery_profile_is_health($pdo,$tenantId,$profileId);
}

/**
 * Every precondition for opting one profile in, and what would change. Read-only.
 * @return array{ok:bool,checks:array<string,bool>,new_admission:?array,new_source:?string}
 */
function snmp_discovery_enable_preflight(PDO$pdo,array$spec,?array$admission,array$raw,string$configSource,
    int$profileId,int$approverId,array$ranges):array
{
    $safe=snmp_health_pilot_spec_sanitize($spec,false);
    if($safe===null||$safe['duration_hours']!==null||$profileId<=0||$approverId<=0)throw new InvalidArgumentException('invalid discovery scope');
    $tenantId=$safe['tenant_id'];$clientId=$safe['client_id'];$agentId=$safe['agent_id'];
    $checks=[];
    $scopeIds=$admission===null?null:snmp_health_extra_scope_device_ids($admission,$spec,true);
    $checks['admission_scope']=$scopeIds!==null;
    $checks['health_admitted_now']=$admission!==null&&snmp_health_pilot_runtime_preflight($raw,true,true,$admission)['ok'];
    $checks['not_already_on']=$admission!==null&&($admission[MP_SNMP_DISCOVERY_OPT_IN]??[])===[]
        &&($raw['discovery_enabled']??null)===false;
    $literals=snmp_health_pilot_config_literals($configSource);$editable=$literals!==null;
    if($editable)foreach(['discovery_enabled','polling_enabled','allow_v2c']as$gate)
        if(($raw[$gate]??null)!==$literals[$gate]['value'])$editable=false;
    $newSource=$editable&&$literals['discovery_enabled']['value']===false&&$literals['allow_v2c']['value']===false
        ?snmp_health_pilot_config_discovery_transition($configSource,false,true):null;
    $checks['config_editable']=$newSource!==null;
    $checks['v2c_off']=($raw['allow_v2c']??null)===false;

    $profile=tenant_prepare($pdo,"SELECT p.cidrs_json,p.protocol_policy,cr.protocol_version,cr.security_level,cr.is_active
        FROM network_scan_profiles p
        JOIN network_credentials cr ON cr.tenant_id=? AND cr.client_id=p.client_id AND cr.id=p.credential_id
        WHERE p.tenant_id=? AND p.client_id=? AND p.id=?",$tenantId);
    $profile->execute([$tenantId,$tenantId,$clientId,$profileId]);$row=$profile->fetch();
    $checks['profile_in_scope']=is_array($row);
    $checks['profile_not_health']=is_array($row)&&!snmp_discovery_profile_protected($pdo,$tenantId,$profileId,$admission);
    $checks['credential_v3_authpriv_v3_only']=is_array($row)&&(string)$row['protocol_version']==='v3'
        &&(string)$row['security_level']==='auth_priv'&&(int)$row['is_active']===1&&(string)$row['protocol_policy']==='v3_only';
    $profileRanges=is_array($row)?snmp_discovery_consent_ranges(json_decode((string)$row['cidrs_json'],true)):null;
    $requested=$ranges===[]?null:snmp_discovery_consent_ranges(array_values($ranges));
    $checks['ranges_match_profile']=$profileRanges!==null&&$requested!==null&&hash_equals($profileRanges['sha256'],$requested['sha256']);
    $collector=tenant_prepare($pdo,'SELECT nc.id FROM network_collectors nc WHERE nc.tenant_id=? AND nc.profile_id=? AND nc.agent_id=?',$tenantId);
    $collector->execute([$tenantId,$profileId,$agentId]);$checks['collector_in_scope']=$collector->fetchColumn()!==false;
    /* agents carries tenant_id but is not on the seam's list: a direct prepared read with the predicate. */
    $agent=$pdo->prepare('SELECT a.id,a.tenant_id,a.client_id,a.is_archived,a.os_name,a.agent_version,a.capabilities_json
        FROM agents a WHERE a.id=? AND a.tenant_id=?');
    $agent->execute([$agentId,$tenantId]);$agentRow=$agent->fetch();
    $checks['collector_build_1_26_24']=is_array($agentRow)&&(int)$agentRow['client_id']===$clientId&&(int)$agentRow['is_archived']===0
        &&mp_agent_platform($agentRow)==='windows'&&mp_agent_has_capability($agentRow,MP_SNMP_COLLECTOR_CAPABILITY)
        &&version_compare((string)$agentRow['agent_version'],MP_SNMP_DISCOVERY_MIN_AGENT_VERSION,'>=');
    $checks['ranges_on_collector_network']=$profileRanges!==null
        &&snmp_discovery_ranges_allowed($profileRanges['ranges'],snmp_discovery_collector_addresses($pdo,$tenantId,$clientId,$agentId));
    $approver=tenant_prepare($pdo,"SELECT u.id FROM users u WHERE u.tenant_id=? AND u.id=? AND u.role='admin' AND u.is_active=1",$tenantId);
    $approver->execute([$tenantId,$approverId]);$checks['approver_active_admin']=$approver->fetchColumn()!==false;
    $checks['consent_schema']=snmp_discovery_consent_schema_available($pdo);

    $newAdmission=$admission!==null&&$scopeIds!==null?snmp_discovery_admission_with_opt_in($admission,[$profileId]):null;
    $newLiterals=$newSource===null?null:snmp_health_pilot_config_literals($newSource);
    $newRaw=$raw;if($newLiterals!==null)foreach(['discovery_enabled','polling_enabled','allow_v2c']as$gate)$newRaw[$gate]=$newLiterals[$gate]['value'];
    $after=$newAdmission===null||$newLiterals===null?null:snmp_health_pilot_runtime_preflight($newRaw,true,true,$newAdmission);
    $checks['runtime_after']=$after!==null&&$after['ok']&&$after['discovery_opted_in']===1;
    return['ok'=>!in_array(false,$checks,true),'checks'=>$checks,'new_admission'=>$newAdmission,'new_source'=>$newSource];
}

/** Enable or quiet one discovery profile's rows (profile and its collectors). Health profiles are refused. */
function snmp_discovery_db_rows(PDO$pdo,int$tenantId,int$clientId,int$profileId,bool$enable,?int$agentId=null,?array$admission=null):array
{
    if($pdo->inTransaction()||!$pdo->beginTransaction())throw new RuntimeException('discovery rows transaction unavailable');
    try{
        $tenant=$pdo->prepare('SELECT status FROM tenants WHERE id=? FOR UPDATE');$tenant->execute([$tenantId]);
        if((string)($tenant->fetchColumn()?:'')==='')throw new DomainException('discovery tenant fence refused');
        $lock=tenant_prepare($pdo,'SELECT p.id FROM network_scan_profiles p WHERE p.tenant_id=? AND p.client_id=? AND p.id=? FOR UPDATE',$tenantId);
        $lock->execute([$tenantId,$clientId,$profileId]);
        if($lock->fetchColumn()===false){$pdo->rollBack();return['profile_rows'=>0,'collector_rows'=>0,'runs_cancelled'=>0,'leases_cleared'=>0];}
        if(snmp_discovery_profile_protected($pdo,$tenantId,$profileId,$admission))throw new DomainException('health monitoring profiles are never touched');
        $stopped=['runs_cancelled'=>0,'leases_cleared'=>0];
        if(!$enable)$stopped=snmp_discovery_consent_stop_scans($pdo,$tenantId,$clientId,$profileId);
        $p=tenant_prepare($pdo,'UPDATE network_scan_profiles SET is_enabled=? WHERE tenant_id=? AND client_id=? AND id=?',$tenantId);
        $p->execute([$enable?1:0,$tenantId,$clientId,$profileId]);
        $c=$agentId===null
            ?tenant_prepare($pdo,'UPDATE network_collectors SET is_enabled=? WHERE tenant_id=? AND profile_id=?',$tenantId)
            :tenant_prepare($pdo,'UPDATE network_collectors SET is_enabled=? WHERE tenant_id=? AND profile_id=? AND agent_id=?',$tenantId);
        $c->execute($agentId===null?[$enable?1:0,$tenantId,$profileId]:[$enable?1:0,$tenantId,$profileId,$agentId]);
        $out=['profile_rows'=>$p->rowCount(),'collector_rows'=>$c->rowCount()]+$stopped;
        if(!$pdo->commit())throw new RuntimeException('discovery rows commit failed');
        return$out;
    }catch(Throwable$e){if($pdo->inTransaction())$pdo->rollBack();throw$e;}
}

/**
 * enable-discovery. $io holds the cron script's fixed-file primitives:
 *   permitted(): bool                       operation lock held and no Stop marker
 *   write_admission(array $state): void     publish and verify the root-owned admission
 *   write_config(bool $from, bool $to, bool $cas): void change only the discovery literal; $cas
 *                                           compares against the config snapshot taken under the lock
 *                                           (true for the step's own forward write, false when undoing)
 *   read_config(): string, read_admission(): ?array
 */
function snmp_discovery_enable(PDO$pdo,array$spec,?array$admission,array$raw,string$configSource,int$profileId,
    int$approverId,array$ranges,array$io,bool$checkOnly=false):array
{
    $pre=snmp_discovery_enable_preflight($pdo,$spec,$admission,$raw,$configSource,$profileId,$approverId,$ranges);
    $safe=snmp_health_pilot_spec_sanitize($spec,false);$tenantId=$safe['tenant_id'];$clientId=$safe['client_id'];$agentId=$safe['agent_id'];
    $receipt=['ok'=>false,'profile_id'=>$profileId,'approver_user_id'=>$approverId,'checks'=>$pre['checks'],
        'would_change'=>['consent'=>'record for profile '.$profileId.' by user '.$approverId.' (earlier consent replaced, lapses settled)',
            'admission'=>'discovery_profile_ids=['.$profileId.']','rows'=>'enable profile '.$profileId.' and its collector on agent '.$agentId,
            'config'=>'discovery_enabled false -> true']];
    if($checkOnly){$receipt['ok']=$pre['ok'];$receipt['check_only']=true;$receipt['changed']=false;return$receipt;}
    /* Refused before any change: the receipt keeps every check so the operator sees why. */
    if(!$pre['ok']){$receipt['changed']=false;$receipt['error']='discovery_preflight_refused';return$receipt;}
    if(!($io['permitted'])())throw new RuntimeException('stop requested');
    $consent=null;$admissionChanged=false;$rowsChanged=false;$configChanged=false;
    try{
        snmp_discovery_consent_lapse($pdo,$tenantId,$clientId,$profileId);
        $consent=snmp_discovery_consent_record($pdo,$tenantId,$clientId,$profileId,$approverId,MP_SNMP_DISCOVERY_ENABLE_CONFIRM);
        if(!($io['permitted'])())throw new RuntimeException('stop requested');
        /* Opt-in first: with the literal still off it changes nothing that runs. */
        $admissionChanged=true;($io['write_admission'])($pre['new_admission']);
        $rowsChanged=true;snmp_discovery_db_rows($pdo,$tenantId,$clientId,$profileId,true,$agentId,$admission);
        if(!($io['permitted'])())throw new RuntimeException('stop requested');
        $configChanged=true;($io['write_config'])(false,true,true);
        if(($io['read_config'])()!==$pre['new_source']||($io['read_admission'])()!==$pre['new_admission'])
            throw new RuntimeException('discovery activation verification refused');
        mp_audit_write($pdo,$tenantId,null,$agentId,'snmp_discovery_enabled','client='.$clientId.' agent='.$agentId
            .' profile='.$profileId.' consent='.$consent['id'].' admission='.(string)($pre['new_admission']['admission_id']??''),'',true);
    }catch(Throwable$e){
        throw new SnmpDiscoveryStepFailed('discovery enable failed',
            snmp_discovery_enable_compensate($pdo,$tenantId,$clientId,$profileId,$admission,$io,$configChanged,$rowsChanged,$admissionChanged,$consent!==null),$e);
    }
    $receipt['ok']=true;$receipt['changed']=true;$receipt['consent_id']=$consent['id'];
    $receipt['admission_id']=(string)($pre['new_admission']['admission_id']??'');
    return$receipt;
}

/**
 * Undo a failed enable in reverse order and say what happened. The opt-in is removed from the
 * admission ONLY once the discovery literal is verified off: literal on without its opt-in would
 * close every path, health included. When the literal cannot be closed, the opt-in stays, and the
 * revoked consent and quieted rows already stop every scan; the operator then runs
 * disable-discovery. Nothing here swallows a failure without reporting it.
 * @return array<string,string>
 */
function snmp_discovery_enable_compensate(PDO$pdo,int$tenantId,int$clientId,int$profileId,?array$admission,array$io,
    bool$configChanged,bool$rowsChanged,bool$admissionChanged,bool$consentRecorded):array
{
    $out=[];$configOff=!$configChanged;
    if($configChanged){
        try{($io['write_config'])(true,false,false);}catch(Throwable$ignored){}
        try{$l=snmp_health_pilot_config_literals(($io['read_config'])());$configOff=$l!==null&&$l['discovery_enabled']['value']===false;}
        catch(Throwable$ignored){$configOff=false;}
        $out['config']=$configOff?'reverted':'NOT_REVERTED';
    }
    if($consentRecorded){
        try{snmp_discovery_consent_revoke($pdo,$tenantId,$clientId,$profileId,null);$out['consent']='revoked';}
        catch(Throwable$ignored){$out['consent']='NOT_REVOKED';}
    }
    if($rowsChanged){
        try{snmp_discovery_db_rows($pdo,$tenantId,$clientId,$profileId,false,null,$admission);$out['rows']='disabled';}
        catch(Throwable$ignored){$out['rows']='NOT_DISABLED';}
    }
    if($admissionChanged&&$admission!==null){
        if(!$configOff)$out['admission']='KEPT_WITH_OPT_IN_RUN_DISABLE_DISCOVERY';
        else{
            try{($io['write_admission'])($admission);$out['admission']='restored';}
            catch(Throwable$ignored){$out['admission']='NOT_RESTORED';}
        }
    }
    $out['complete']=in_array(true,array_map(static fn(string$v):bool=>strtoupper($v)===$v,$out),true)?'no':'yes';
    return$out;
}

/**
 * disable-discovery. Safe in any state and idempotent: the literal is closed first, then every
 * opted-in profile (and any named with --discovery-profile) has its consent revoked and its rows
 * quieted, then the opt-in is removed. Health profiles are skipped and reported, never touched.
 */
function snmp_discovery_disable(PDO$pdo,array$spec,?array$admission,string$configSource,array$namedProfileIds,array$io):array
{
    $safe=snmp_health_pilot_spec_sanitize($spec,false);
    if($safe===null||$safe['duration_hours']!==null)throw new InvalidArgumentException('invalid discovery scope');
    $tenantId=$safe['tenant_id'];$clientId=$safe['client_id'];
    if($admission!==null&&snmp_health_extra_scope_device_ids($admission,$spec,true)===null)throw new RuntimeException('discovery disable scope refused');
    $literals=snmp_health_pilot_config_literals($configSource);
    if($literals===null)throw new RuntimeException('discovery config not readable');
    $wasOn=$literals['discovery_enabled']['value']===true;
    if($wasOn)($io['write_config'])(true,false,true);
    $fresh=snmp_health_pilot_config_literals(($io['read_config'])());
    if($fresh===null||$fresh['discovery_enabled']['value']!==false)throw new RuntimeException('discovery config off verification refused');
    $optedIn=$admission===null?[]:array_map('intval',$admission[MP_SNMP_DISCOVERY_OPT_IN]??[]);
    $profiles=[];foreach(array_merge($optedIn,$namedProfileIds)as$id){if(!is_int($id)||$id<=0)throw new InvalidArgumentException('invalid discovery profile');$profiles[$id]=$id;}
    ksort($profiles,SORT_NUMERIC);
    $result=['revoked'=>0,'runs_cancelled'=>0,'leases_cleared'=>0,'profile_rows'=>0,'collector_rows'=>0,'skipped_health_profiles'=>[]];
    foreach($profiles as$id){
        if(snmp_discovery_profile_protected($pdo,$tenantId,$id,$admission)){$result['skipped_health_profiles'][]=$id;continue;}
        $exists=tenant_prepare($pdo,'SELECT p.id FROM network_scan_profiles p WHERE p.tenant_id=? AND p.client_id=? AND p.id=?',$tenantId);
        $exists->execute([$tenantId,$clientId,$id]);if($exists->fetchColumn()===false)continue;
        $revoked=snmp_discovery_consent_revoke($pdo,$tenantId,$clientId,$id,null);
        $rows=snmp_discovery_db_rows($pdo,$tenantId,$clientId,$id,false,null,$admission);
        foreach(['runs_cancelled','leases_cleared']as$k)$result[$k]+=$revoked[$k]+$rows[$k];
        $result['revoked']+=$revoked['revoked'];$result['profile_rows']+=$rows['profile_rows'];$result['collector_rows']+=$rows['collector_rows'];
    }
    /* The literal just closed scanning for every client, so every client's runs are quieted too. */
    $result['all_clients']=snmp_discovery_quiet_all_scans($pdo,snmp_health_pilot_tenant_ids($pdo));
    $removed=false;
    if($admission!==null&&$optedIn!==[]){
        $newAdmission=snmp_discovery_admission_with_opt_in($admission,[]);
        if($newAdmission===null)throw new RuntimeException('discovery admission refused');
        ($io['write_admission'])($newAdmission);$removed=true;
    }
    mp_audit_write($pdo,$tenantId,null,null,'snmp_discovery_disabled','client='.$clientId.' profiles='.implode(',',array_keys($profiles))
        .' revoked='.$result['revoked'].' runs_cancelled='.$result['runs_cancelled'].' leases_cleared='.$result['leases_cleared'],'',true);
    return['ok'=>true,'checks'=>['config_was_on'=>$wasOn,'config_off'=>true,'opt_in_removed'=>$removed],'stopped'=>$result,
        'profile_ids'=>array_values($profiles)];
}

/** Stop's discovery part: quiet the opted-in profiles (runs, leases, rows). Consent stays as it is. */
function snmp_discovery_stop_cleanup(PDO$pdo,int$tenantId,int$clientId,array$profileIds,?array$admission):array
{
    $out=['profiles'=>0,'runs_cancelled'=>0,'leases_cleared'=>0];
    foreach($profileIds as$id){
        $id=(int)$id;if($id<=0||snmp_discovery_profile_protected($pdo,$tenantId,$id,$admission))continue;
        $rows=snmp_discovery_db_rows($pdo,$tenantId,$clientId,$id,false,null,$admission);
        $out['profiles']+=$rows['profile_rows'];$out['runs_cancelled']+=$rows['runs_cancelled'];$out['leases_cleared']+=$rows['leases_cleared'];
    }
    return$out;
}

/**
 * The database part of Stop, exactly as cron/snmp_health_pilot.php runs it: health work for the
 * admitted scope, the opted-in scan rows, then every tenant's credential tests (the emergency
 * cancel), and LAST every client's scans, so a failure quieting scans can never skip the
 * credential-test cancel. $stopped is filled step by step, so the receipt keeps what was done even
 * when a later step throws.
 */
function snmp_health_pilot_stop_database(PDO$pdo,array$spec,?array$existing,bool$stateScopeMatched,
    string$stopRequestToken,string$operationToken,?array&$stopped):void
{
    require_once __DIR__.'/snmp_client_secrets.php';
    $stopped=snmp_health_pilot_db_stop($pdo,$spec,$stateScopeMatched);
    /* Quiet the opted-in scan profiles; their consent stays as it is. */
    $scanProfiles=$stateScopeMatched&&is_array($existing)?array_map('intval',$existing[MP_SNMP_DISCOVERY_OPT_IN]??[]):[];
    $stopped['discovery']=snmp_discovery_stop_cleanup($pdo,$spec['tenant_id'],$spec['client_id'],$scanProfiles,$existing);
    $cancelledTotal=0;$visited=0;
    foreach(snmp_health_pilot_tenant_ids($pdo)as$tenantId){
        $cancelled=snmp_credential_tests_emergency_cancel($pdo,$tenantId,$stopRequestToken,$operationToken);
        if(($cancelled['tenant_id']??null)!==$tenantId||!is_int($cancelled['tests_cancelled']??null)||$cancelled['tests_cancelled']<0)
            throw new RuntimeException('credential test emergency result refused');
        $cancelledTotal+=$cancelled['tests_cancelled'];$visited++;
        $stopped['credential_tests_cancelled']=$cancelledTotal;$stopped['credential_test_tenants_visited']=$visited;
    }
    $stopped['credential_tests_cancelled']=$cancelledTotal;$stopped['credential_test_tenants_visited']=$visited;
    /* Stop is server-wide: every client's consent-governed scan is quieted (runs cancelled, scan
       leases cleared). Consents and rows stay. */
    $stopped['scans']=snmp_discovery_quiet_all_scans($pdo,snmp_health_pilot_tenant_ids($pdo));
}

/** Read-only discovery summary for audit-monitoring: ids, states and counts only. */
function snmp_discovery_audit(PDO$pdo,?array$admission,array$raw):array
{
    $ids=$admission===null?[]:array_map('intval',$admission[MP_SNMP_DISCOVERY_OPT_IN]??[]);
    $out=['literal_on'=>($raw['discovery_enabled']??null)===true,'opted_in_profiles'=>$ids,'profiles'=>[]];
    if($admission===null)return$out;
    $tenantId=(int)$admission['tenant_id'];$clientId=(int)$admission['client_id'];$agentId=(int)$admission['agent_id'];
    $ips=snmp_discovery_collector_addresses($pdo,$tenantId,$clientId,$agentId);
    $out['collector_address_known']=$ips!==[];
    $out['scans_today']=snmp_discovery_runs_today($pdo,$tenantId,new DateTimeImmutable('now',new DateTimeZone('UTC')));
    /* Per-client scan admissions in this tenant (consent rows), whatever the legacy opt-in says. */
    $out['consented_profiles']=count(snmp_discovery_admitted_profile_ids($pdo,$tenantId));
    foreach($ids as$id){
        $state=snmp_discovery_consent_state($pdo,$tenantId,$clientId,$id);
        $p=tenant_prepare($pdo,'SELECT p.cidrs_json,p.is_enabled FROM network_scan_profiles p WHERE p.tenant_id=? AND p.client_id=? AND p.id=?',$tenantId);
        $p->execute([$tenantId,$clientId,$id]);$row=$p->fetch();
        $ranges=is_array($row)?snmp_discovery_consent_ranges(json_decode((string)$row['cidrs_json'],true)):null;
        $out['profiles'][]=['profile_id'=>$id,'enabled'=>is_array($row)&&(int)$row['is_enabled']===1,
            'consent'=>$state['valid']?'valid':($state['lapse']!==null?'lapsed:'.$state['lapse']:'none'),
            'ranges_on_collector_network'=>$ranges!==null&&snmp_discovery_ranges_allowed($ranges['ranges'],$ips)];
    }
    return$out;
}

const MP_SNMP_SCANNING_ENABLE_CONFIRM='ENABLE_SNMP_SCANNING_ALL_CLIENTS';
const MP_SNMP_SCANNING_DISABLE_CONFIRM='DISABLE_SNMP_SCANNING_ALL_CLIENTS';

/**
 * enable-scanning preflight: turn the server's `discovery_enabled` literal on for every client's
 * consent-admitted scans, beside the named ongoing health admission. Read-only.
 * @return array{ok:bool,checks:array<string,bool>,new_source:?string,consented_profiles:int}
 */
function snmp_scanning_enable_preflight(PDO$pdo,array$spec,?array$admission,array$raw,string$configSource):array
{
    $safe=snmp_health_pilot_spec_sanitize($spec,false);
    if($safe===null||$safe['duration_hours']!==null)throw new InvalidArgumentException('invalid scanning scope');
    $checks=[];
    $checks['admission_scope']=$admission!==null&&snmp_health_extra_scope_device_ids($admission,$spec,true)!==null;
    $checks['health_admitted_now']=$admission!==null&&snmp_health_pilot_runtime_preflight($raw,true,true,$admission)['ok'];
    $literals=snmp_health_pilot_config_literals($configSource);$editable=$literals!==null;
    if($editable)foreach(['discovery_enabled','polling_enabled','allow_v2c']as$gate)
        if(($raw[$gate]??null)!==$literals[$gate]['value'])$editable=false;
    $checks['not_already_on']=$literals!==null&&$literals['discovery_enabled']['value']===false&&($raw['discovery_enabled']??null)===false;
    $checks['v2c_off']=($raw['allow_v2c']??null)===false;
    $newSource=$editable&&$checks['not_already_on']&&$checks['v2c_off']
        ?snmp_health_pilot_config_discovery_transition($configSource,false,true):null;
    $checks['config_editable']=$newSource!==null;
    $checks['consent_schema']=snmp_discovery_consent_schema_available($pdo);
    $newLiterals=$newSource===null?null:snmp_health_pilot_config_literals($newSource);
    $newRaw=$raw;if($newLiterals!==null)foreach(['discovery_enabled','polling_enabled','allow_v2c']as$gate)$newRaw[$gate]=$newLiterals[$gate]['value'];
    $checks['runtime_after']=$admission!==null&&$newLiterals!==null&&snmp_health_pilot_runtime_preflight($newRaw,true,true,$admission)['ok'];
    $consented=0;
    if($checks['consent_schema'])foreach(snmp_health_pilot_tenant_ids($pdo)as$tenantId)$consented+=count(snmp_discovery_admitted_profile_ids($pdo,$tenantId));
    return['ok'=>!in_array(false,$checks,true),'checks'=>$checks,'new_source'=>$newSource,'consented_profiles'=>$consented];
}

/**
 * enable-scanning: change only the `discovery_enabled` literal false -> true, verify it and that the
 * health gate stays open, else put it back. Admission, consents and rows are never written: what
 * is scanned is decided by each client's consent admission. $io as for snmp_discovery_enable().
 */
function snmp_scanning_enable(PDO$pdo,array$spec,?array$admission,array$raw,string$configSource,array$io,bool$checkOnly=false):array
{
    $pre=snmp_scanning_enable_preflight($pdo,$spec,$admission,$raw,$configSource);
    $safe=snmp_health_pilot_spec_sanitize($spec,false);
    $receipt=['ok'=>false,'checks'=>$pre['checks'],'consented_profiles'=>$pre['consented_profiles'],
        'would_change'=>['config'=>'discovery_enabled false -> true']];
    if($checkOnly){$receipt['ok']=$pre['ok'];$receipt['check_only']=true;$receipt['changed']=false;return$receipt;}
    if(!$pre['ok']){$receipt['changed']=false;$receipt['error']='scanning_preflight_refused';return$receipt;}
    if(!($io['permitted'])())throw new RuntimeException('stop requested');
    $configChanged=false;
    try{
        $configChanged=true;($io['write_config'])(false,true,true);
        $source=($io['read_config'])();$literals=snmp_health_pilot_config_literals($source);
        $after=$raw;if($literals!==null)foreach(['discovery_enabled','polling_enabled','allow_v2c']as$gate)$after[$gate]=$literals[$gate]['value'];
        if($source!==$pre['new_source']||$literals===null||($io['read_admission'])()!==$admission
            ||!snmp_health_pilot_runtime_preflight($after,true,true,$admission)['ok'])
            throw new RuntimeException('scanning activation verification refused');
        mp_audit_write($pdo,$safe['tenant_id'],null,null,'snmp_scanning_enabled','consented_profiles='.$pre['consented_profiles']
            .' admission='.(string)($admission['admission_id']??''),'',true);
    }catch(Throwable$e){
        $out=[];
        if($configChanged){
            $off=false;
            try{($io['write_config'])(true,false,false);}catch(Throwable$ignored){}
            try{$l=snmp_health_pilot_config_literals(($io['read_config'])());$off=$l!==null&&$l['discovery_enabled']['value']===false;}
            catch(Throwable$ignored){$off=false;}
            $out['config']=$off?'reverted':'NOT_REVERTED_RUN_DISABLE_SCANNING';
        }
        $out['complete']=($out['config']??'reverted')==='reverted'?'yes':'no';
        throw new SnmpDiscoveryStepFailed('scanning enable failed',$out,$e);
    }
    $receipt['ok']=true;$receipt['changed']=true;
    return$receipt;
}

/**
 * disable-scanning. Safe in any state and idempotent: the literal is closed first and verified,
 * then every consent-governed scan on the server is quieted (unfinished runs cancelled, scan
 * leases cleared). Consents, profile rows, the admission and health work are never touched, so
 * health keeps polling and each client's scans resume after enable-scanning.
 */
function snmp_scanning_disable(PDO$pdo,array$spec,string$configSource,array$io):array
{
    $safe=snmp_health_pilot_spec_sanitize($spec,false);
    if($safe===null||$safe['duration_hours']!==null)throw new InvalidArgumentException('invalid scanning scope');
    $literals=snmp_health_pilot_config_literals($configSource);
    if($literals===null)throw new RuntimeException('scanning config not readable');
    $wasOn=$literals['discovery_enabled']['value']===true;
    if($wasOn)($io['write_config'])(true,false,true);
    $fresh=snmp_health_pilot_config_literals(($io['read_config'])());
    if($fresh===null||$fresh['discovery_enabled']['value']!==false)throw new RuntimeException('scanning config off verification refused');
    $quiet=snmp_discovery_quiet_all_scans($pdo,snmp_health_pilot_tenant_ids($pdo));
    mp_audit_write($pdo,$safe['tenant_id'],null,null,'snmp_scanning_disabled','was_on='.($wasOn?1:0).' profiles='.$quiet['profiles']
        .' runs_cancelled='.$quiet['runs_cancelled'].' leases_cleared='.$quiet['leases_cleared'],'',true);
    return['ok'=>true,'checks'=>['config_was_on'=>$wasOn,'config_off'=>true],'stopped'=>$quiet];
}
