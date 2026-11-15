<?php
/**
 * Device scan: an admin turns SNMP network scanning on or off for ONE client from Milepost.
 *
 * Each client has at most one Device scan profile (named MP_DEVICE_SCAN_PROFILE_NAME). Turning it
 * on, in one transaction under the active-tenant lock: (optionally) saves a new SNMPv3 authPriv
 * login through the existing encrypted store, writes the profile's exact range and login, makes the
 * chosen computer its only collector, records the admin's typed consent for exactly that range (the
 * client's scan admission), enables the rows and writes an audit row with ids only. Turning it off
 * revokes the consent (cancelling unfinished scans and clearing the scan lease) and disables the
 * rows, in one transaction. Health profiles are never touched.
 *
 * The caller is an admin page: require_admin() and csrf_check() before any call, tenant from the
 * session. This library also rechecks that the user is an active admin (through the consent).
 * Nothing here logs or returns a password, a secret, a username or a range in an audit row.
 */
declare(strict_types=1);
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/tenancy.php';
require_once __DIR__.'/capabilities.php';
require_once __DIR__.'/snmp_foundation.php';
require_once __DIR__.'/snmp_collector_contract.php';
require_once __DIR__.'/snmp_polling.php';
require_once __DIR__.'/snmp_client_secrets.php';
require_once __DIR__.'/snmp_discovery_consent.php';

const MP_DEVICE_SCAN_PROFILE_NAME='Device scan';
/** How often a client's network is scanned once it is on (the hourly floor and daily caps still apply). */
const MP_DEVICE_SCAN_INTERVAL_MIN=360;

function device_scan_return_path(int $clientId): string
{
    return 'network_device_scan.php?id='.$clientId;
}

/** The /24 around a private IPv4 address, or null for anything that is not a private address. */
function device_scan_suggest_range(string $ip): ?string
{
    if(filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)===false)return null;
    $n=ip2long($ip);if($n===false)return null;$start=$n&0xFFFFFF00;
    if(!snmp_private_ipv4_range($start,$start+255))return null;
    return long2ip($start).'/24';
}

/** One canonical private IPv4 range of at most 1,024 addresses (a /22), or null. */
function device_scan_range_parse($raw): ?string
{
    if(!is_string($raw))return null;$raw=trim($raw);
    if(preg_match('/^\d{1,3}(\.\d{1,3}){3}\/\d{1,2}$/D',$raw)!==1)return null;
    $clean=snmp_profile_cidrs_sanitize([$raw],MP_SNMP_DISCOVERY_MAX_RANGE_HOSTS);
    return is_array($clean)&&count($clean)===1?$clean[0]:null;
}

/** What the admin types to give consent for exactly this range. */
function device_scan_confirm_phrase(string $range): string
{
    return 'SCAN '.$range;
}

/**
 * The client's computers and whether each can run a Device scan now, with the reason in plain words.
 * @return list<array{id:int,name:string,local_ip:string,suggested_range:?string,eligible:bool,reason:string}>
 */
function device_scan_computers(PDO $pdo,int $tenantId,int $clientId,?DateTimeImmutable $now=null): array
{
    $clock=snmp_collector_now($now);$stale=snmp_collector_settings()['collector_stale_after_sec'];
    $fresh=snmp_collector_db_time($clock->modify('-'.$stale.' seconds'));
    /* agents carries tenant_id but is not on the seam's list: a direct prepared read with the predicate. */
    $st=$pdo->prepare("SELECT a.id,a.hostname,a.display_name,a.os_name,a.agent_version,a.last_seen_at,a.capabilities_json,a.local_ip
        FROM agents a WHERE a.tenant_id=? AND a.client_id=? AND a.is_archived=0 ORDER BY a.hostname,a.id");
    $st->execute([$tenantId,$clientId]);$out=[];
    foreach($st->fetchAll()as$a){
        $ip=(string)($a['local_ip']??'');$range=device_scan_suggest_range($ip);$reason='';
        if(mp_agent_platform($a)!=='windows')$reason='Only Windows computers can scan.';
        elseif(!mp_agent_has_capability($a,MP_SNMP_COLLECTOR_CAPABILITY)||!snmp_polling_agent_supported($a)
            ||!version_compare((string)$a['agent_version'],MP_SNMP_DISCOVERY_MIN_AGENT_VERSION,'>='))
            $reason='Needs the Milepost agent '.MP_SNMP_DISCOVERY_MIN_AGENT_VERSION.' or newer.';
        elseif((string)($a['last_seen_at']??'')<$fresh)$reason='This computer is offline.';
        elseif($range===null)$reason='This computer is not on a private network.';
        $name=trim((string)($a['display_name']??''));if($name==='')$name=trim((string)($a['hostname']??''));if($name==='')$name='Computer '.(int)$a['id'];
        $out[]=['id'=>(int)$a['id'],'name'=>$name,'local_ip'=>$ip,'suggested_range'=>$range,'eligible'=>$reason==='','reason'=>$reason];
    }
    return$out;
}

/** The client's active SNMPv3 authPriv logins (ids and labels only). @return list<array{id:int,label:string}> */
function device_scan_credentials(PDO $pdo,int $tenantId,int $clientId): array
{
    $st=tenant_prepare($pdo,"SELECT c.id,c.label FROM network_credentials c WHERE c.tenant_id=? AND c.client_id=?
        AND c.protocol_version='v3' AND c.security_level='auth_priv' AND c.is_active=1 ORDER BY c.label,c.id",$tenantId);
    $st->execute([$tenantId,$clientId]);
    return array_map(static fn(array$r):array=>['id'=>(int)$r['id'],'label'=>(string)$r['label']],$st->fetchAll());
}

/** The client's Device scan profile row, or null. */
function device_scan_profile(PDO $pdo,int $tenantId,int $clientId,bool $forUpdate=false): ?array
{
    $st=tenant_prepare($pdo,'SELECT p.id,p.cidrs_json,p.credential_id,p.is_enabled FROM network_scan_profiles p
        WHERE p.tenant_id=? AND p.client_id=? AND p.name=?'.($forUpdate?' FOR UPDATE':''),$tenantId);
    $st->execute([$tenantId,$clientId,MP_DEVICE_SCAN_PROFILE_NAME]);$row=$st->fetch();
    return is_array($row)?$row:null;
}

/**
 * The profiles the tenant's ongoing health admission names as targets (empty when there is none).
 * A target never becomes a Device scan profile, even before health has polled it.
 * @return list<int>
 */
function device_scan_admitted_health_profile_ids(int $tenantId): array
{
    require_once __DIR__.'/snmp_health_pilot.php';
    try{$window=snmp_health_pilot_window_load();}catch(Throwable$ignored){$window=null;}
    if(!is_array($window)||($window['tenant_id']??null)!==$tenantId)return[];
    return array_values(array_unique(array_map(static fn(array$t):int=>(int)$t['profile_id'],$window['targets']??[])));
}

/** One computer as an escaped <option> for the Device scan form. */
function device_scan_computer_option(array $computer,bool $selected): string
{
    $label=(string)$computer['name'].((string)$computer['local_ip']!==''?' ('.$computer['local_ip'].')':'')
        .($computer['eligible']?' - suggests '.$computer['suggested_range']:' - '.$computer['reason']);
    return '<option value="'.(int)$computer['id'].'"'.($selected?' selected':'').($computer['eligible']?'':' disabled').'>'.e($label).'</option>';
}

/**
 * Turn the client's Device scan on (or change its computer, range or login). $input keys:
 * agent_id, range, confirm, credential_id (an id, or 'new' with label, username, auth_protocol,
 * password, password_confirm). DomainException messages are plain words for the admin. An existing
 * "Device scan" profile that health uses (history, or an admitted target: $admittedHealthProfileIds,
 * read from the admission when null) is refused and never overwritten.
 * @return array{profile_id:int,consent_id:int,credential_id:int,credential_created:bool}
 */
function device_scan_turn_on(PDO $pdo,int $tenantId,int $clientId,int $userId,array $input,?DateTimeImmutable $now=null,
    ?array $admittedHealthProfileIds=null): array
{
    $healthTargets=array_map('intval',$admittedHealthProfileIds??device_scan_admitted_health_profile_ids($tenantId));
    if($tenantId<=0||$clientId<=0||$userId<=0)throw new InvalidArgumentException('invalid device scan request');
    $range=device_scan_range_parse($input['range']??null);
    if($range===null)throw new DomainException('Enter one private IPv4 range of /22 or smaller, for example 192.168.0.0/24.');
    $phrase=device_scan_confirm_phrase($range);$confirm=trim((string)($input['confirm']??''));
    if(!hash_equals($phrase,$confirm))throw new DomainException('To confirm, type '.$phrase.' exactly.');
    $agentId=filter_var($input['agent_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    $computer=null;
    if($agentId!==false)foreach(device_scan_computers($pdo,$tenantId,$clientId,$now)as$c)if($c['id']===$agentId)$computer=$c;
    if($computer===null)throw new DomainException('Choose one of this client\'s computers.');
    if(!$computer['eligible'])throw new DomainException('That computer cannot scan right now. '.$computer['reason']);
    if(!snmp_discovery_ranges_allowed([$range],snmp_discovery_collector_addresses($pdo,$tenantId,$clientId,(int)$agentId)))
        throw new DomainException('The range must include the computer\'s own address ('.$computer['local_ip'].').');
    $credentialChoice=(string)($input['credential_id']??'');
    if($credentialChoice!=='new'&&preg_match('/^[1-9]\d{0,9}$/D',$credentialChoice)!==1)throw new DomainException('Choose an SNMPv3 login, or add one.');
    if(!snmp_discovery_consent_schema_available($pdo))throw new DomainException('Device scan is not set up on this server yet.');
    $hosts=2**(32-(int)explode('/',$range)[1]);
    return mp_active_tenant_write($pdo,$tenantId,static function(PDO$tx)use($tenantId,$clientId,$userId,$input,$range,$confirm,$agentId,$credentialChoice,$hosts,$healthTargets):array{
        $created=false;
        if($credentialChoice==='new'){
            /* The existing encrypted store; always authPriv for scans. It runs inside this transaction. */
            $credentialId=snmp_client_credential_create($tx,$tenantId,$clientId,$userId,[
                'label'=>$input['label']??null,'security_level'=>'auth_priv','username'=>$input['username']??'',
                'auth_protocol'=>$input['auth_protocol']??'sha256','password'=>$input['password']??null,
                'password_confirm'=>$input['password_confirm']??null]);
            $created=true;
        }else $credentialId=(int)$credentialChoice;
        $cred=tenant_prepare($tx,"SELECT c.id FROM network_credentials c WHERE c.tenant_id=? AND c.client_id=? AND c.id=?
            AND c.protocol_version='v3' AND c.security_level='auth_priv' AND c.is_active=1 FOR UPDATE",$tenantId);
        $cred->execute([$tenantId,$clientId,$credentialId]);
        if($cred->fetchColumn()===false)throw new DomainException('Choose an active SNMPv3 authPriv login of this client.');
        $agent=$tx->prepare('SELECT a.id FROM agents a WHERE a.id=? AND a.tenant_id=? AND a.client_id=? AND a.is_archived=0 FOR UPDATE');
        $agent->execute([(int)$agentId,$tenantId,$clientId]);
        if($agent->fetchColumn()===false)throw new DomainException('Choose one of this client\'s computers.');
        $json=json_encode([$range],JSON_UNESCAPED_SLASHES);if(!is_string($json))throw new RuntimeException('range encoding failed');
        $profile=device_scan_profile($tx,$tenantId,$clientId,true);
        if($profile!==null){
            $profileId=(int)$profile['id'];
            if(in_array($profileId,$healthTargets,true)||snmp_discovery_profile_is_health($tx,$tenantId,$profileId))
                throw new DomainException('This client\'s Device scan profile is used for health checks and cannot be scanned.');
            snmp_discovery_consent_stop_scans($tx,$tenantId,$clientId,$profileId);
            $u=tenant_prepare($tx,"UPDATE network_scan_profiles SET site_id=NULL,credential_id=?,cidrs_json=CAST(? AS JSON),protocol_policy='v3_only',
                discovery_interval_min=?,max_hosts=?,is_enabled=1 WHERE tenant_id=? AND client_id=? AND id=?",$tenantId);
            $u->execute([$credentialId,$json,MP_DEVICE_SCAN_INTERVAL_MIN,$hosts,$tenantId,$clientId,$profileId]);
        }else{
            $i=tenant_prepare($tx,"INSERT INTO network_scan_profiles
                (tenant_id,client_id,site_id,credential_id,name,cidrs_json,protocol_policy,discovery_interval_min,polling_interval_sec,max_hosts,is_enabled,created_by)
                VALUES(?,?,NULL,?,?,CAST(? AS JSON),'v3_only',?,300,?,1,?)",$tenantId);
            $i->execute([$tenantId,$clientId,$credentialId,MP_DEVICE_SCAN_PROFILE_NAME,$json,MP_DEVICE_SCAN_INTERVAL_MIN,$hosts,$userId]);
            $profileId=(int)$tx->lastInsertId();if($profileId<=0)throw new RuntimeException('device scan profile was not saved');
        }
        /* The chosen computer becomes the only collector (one primary per profile). */
        $off=tenant_prepare($tx,'UPDATE network_collectors SET is_enabled=0 WHERE tenant_id=? AND profile_id=? AND agent_id<>?',$tenantId);
        $off->execute([$tenantId,$profileId,(int)$agentId]);
        $has=tenant_prepare($tx,'SELECT nc.id FROM network_collectors nc WHERE nc.tenant_id=? AND nc.profile_id=? AND nc.agent_id=? FOR UPDATE',$tenantId);
        $has->execute([$tenantId,$profileId,(int)$agentId]);
        if($has->fetchColumn()!==false){
            $on=tenant_prepare($tx,"UPDATE network_collectors SET is_enabled=1,collector_role='primary',priority_rank=1 WHERE tenant_id=? AND profile_id=? AND agent_id=?",$tenantId);
            $on->execute([$tenantId,$profileId,(int)$agentId]);
        }else{
            $ins=tenant_prepare($tx,"INSERT INTO network_collectors(tenant_id,profile_id,agent_id,collector_role,priority_rank,is_enabled)VALUES(?,?,?,'primary',1,1)",$tenantId);
            $ins->execute([$tenantId,$profileId,(int)$agentId]);
        }
        $consent=snmp_discovery_consent_record_in($tx,$tenantId,$clientId,$profileId,$userId,$confirm);
        mp_audit_write($tx,$tenantId,$userId,(int)$agentId,'snmp_device_scan_turned_on','client='.$clientId.' profile='.$profileId
            .' consent='.$consent['id'].' collector='.(int)$agentId.' credential='.$credentialId.' new_credential='.($created?1:0),'',true);
        return['profile_id'=>$profileId,'consent_id'=>$consent['id'],'credential_id'=>$credentialId,'credential_created'=>$created];
    });
}

/**
 * Turn the client's Device scan off: revoke the consent (unfinished scans cancelled, scan lease
 * cleared) and disable the profile and its collectors, in one transaction.
 * @return array{changed:bool,revoked:int,runs_cancelled:int}
 */
function device_scan_turn_off(PDO $pdo,int $tenantId,int $clientId,int $userId): array
{
    if($tenantId<=0||$clientId<=0||$userId<=0)throw new InvalidArgumentException('invalid device scan request');
    if(!snmp_discovery_consent_schema_available($pdo))return['changed'=>false,'revoked'=>0,'runs_cancelled'=>0];
    return mp_active_tenant_write($pdo,$tenantId,static function(PDO$tx)use($tenantId,$clientId,$userId):array{
        $profile=device_scan_profile($tx,$tenantId,$clientId,true);
        if($profile===null)return['changed'=>false,'revoked'=>0,'runs_cancelled'=>0];
        $profileId=(int)$profile['id'];
        if(snmp_discovery_profile_is_health($tx,$tenantId,$profileId))throw new DomainException('This profile is used for health checks; it is never scanned.');
        $revoked=snmp_discovery_consent_revoke_in($tx,$tenantId,$clientId,$profileId,$userId);
        $p=tenant_prepare($tx,'UPDATE network_scan_profiles SET is_enabled=0 WHERE tenant_id=? AND client_id=? AND id=?',$tenantId);
        $p->execute([$tenantId,$clientId,$profileId]);
        $c=tenant_prepare($tx,'UPDATE network_collectors SET is_enabled=0 WHERE tenant_id=? AND profile_id=?',$tenantId);
        $c->execute([$tenantId,$profileId]);
        mp_audit_write($tx,$tenantId,$userId,null,'snmp_device_scan_turned_off','client='.$clientId.' profile='.$profileId
            .' revoked='.$revoked['revoked'].' runs_cancelled='.$revoked['runs_cancelled'],'',true);
        return['changed'=>$revoked['revoked']>0||(int)$profile['is_enabled']===1,'revoked'=>$revoked['revoked'],'runs_cancelled'=>$revoked['runs_cancelled']];
    });
}

/**
 * What the admin sees: on or off, the range and computer, the last scan, the devices found, and,
 * when it is on, every reason it is not scanning right now, in plain words. Read-only. It applies
 * the same checks the collector claim applies.
 * @return array{state:string,range:?string,computer_id:?int,computer:?string,credential_id:?int,last_scan:?array,devices_found:int,reasons:list<string>}
 */
function device_scan_status(PDO $pdo,int $tenantId,int $clientId,?array $rawSettings=null,?DateTimeImmutable $now=null): array
{
    $out=['state'=>'off','range'=>null,'computer_id'=>null,'computer'=>null,'credential_id'=>null,'last_scan'=>null,'devices_found'=>0,'reasons'=>[]];
    if(!snmp_discovery_consent_schema_available($pdo)){$out['state']='unavailable';return$out;}
    $profile=device_scan_profile($pdo,$tenantId,$clientId);if($profile===null)return$out;
    $profileId=(int)$profile['id'];$clock=snmp_collector_now($now);
    $ranges=json_decode((string)$profile['cidrs_json'],true);$out['range']=is_array($ranges)&&count($ranges)===1?(string)$ranges[0]:null;
    $out['credential_id']=(int)$profile['credential_id'];
    $last=tenant_prepare($pdo,'SELECT r.run_status,r.queued_at,r.finished_at,r.devices_identified FROM network_scan_runs r
        WHERE r.tenant_id=? AND r.profile_id=? ORDER BY r.id DESC LIMIT 1',$tenantId);
    $last->execute([$tenantId,$profileId]);$row=$last->fetch();
    if(is_array($row))$out['last_scan']=['status'=>(string)$row['run_status'],'started_at'=>(string)$row['queued_at'],
        'finished_at'=>$row['finished_at']===null?null:(string)$row['finished_at'],'devices_identified'=>(int)$row['devices_identified']];
    $found=tenant_prepare($pdo,"SELECT COUNT(*) FROM network_devices d WHERE d.tenant_id=? AND d.client_id=? AND d.discovery_profile_id=? AND d.device_status<>'retired'",$tenantId);
    $found->execute([$tenantId,$clientId,$profileId]);$out['devices_found']=(int)$found->fetchColumn();
    $collector=tenant_prepare($pdo,'SELECT nc.agent_id FROM network_collectors nc WHERE nc.tenant_id=? AND nc.profile_id=? AND nc.is_enabled=1 ORDER BY nc.priority_rank,nc.id LIMIT 1',$tenantId);
    $collector->execute([$tenantId,$profileId]);$agentId=(int)($collector->fetchColumn()?:0);
    $consent=snmp_discovery_consent_state($pdo,$tenantId,$clientId,$profileId);
    if((int)$profile['is_enabled']!==1||($consent['consent_id']===null&&!$consent['valid']))return$out;
    if(!$consent['valid']){
        $out['state']='needs_consent';
        $out['reasons'][]=$consent['lapse']==='admin_lost'
            ?'The admin who allowed this scan is no longer an active admin. Turn the scan on again to give permission.'
            :'The range changed after it was allowed. Turn the scan on again to give permission.';
        return$out;
    }
    $out['state']='on';$out['computer_id']=$agentId>0?$agentId:null;
    $reasons=[];
    $settings=snmp_foundation_settings($rawSettings);
    if(!$settings['discovery_enabled']){
        require_once __DIR__.'/snmp_health_pilot_stop.php';
        $reasons[]=$rawSettings===null&&snmp_health_pilot_stop_marker_present()
            ?'A monitoring stop is in progress, so no client is scanned right now.'
            :'Device scans are turned off on this server for every client. The person who runs Milepost turns them on.';
    }
    $computer=null;foreach(device_scan_computers($pdo,$tenantId,$clientId,$now)as$c)if($c['id']===$agentId)$computer=$c;
    if($computer===null)$reasons[]='The computer that scans is gone or archived. Turn the scan on again with another computer.';
    else{
        $out['computer']=$computer['name'];
        if(!$computer['eligible'])$reasons[]=$computer['reason'];
        elseif($out['range']===null||!snmp_discovery_ranges_allowed([$out['range']],snmp_discovery_collector_addresses($pdo,$tenantId,$clientId,$agentId)))
            $reasons[]='The range no longer includes the computer\'s address ('.$computer['local_ip'].').';
    }
    $cred=tenant_prepare($pdo,"SELECT c.id FROM network_credentials c WHERE c.tenant_id=? AND c.client_id=? AND c.id=?
        AND c.protocol_version='v3' AND c.security_level='auth_priv' AND c.is_active=1",$tenantId);
    $cred->execute([$tenantId,$clientId,(int)$profile['credential_id']]);
    if($cred->fetchColumn()===false)$reasons[]='The SNMPv3 login is turned off. Turn the scan on again with an active login.';
    if(snmp_discovery_runs_today($pdo,$tenantId,$clock,$clientId)>=MP_SNMP_DISCOVERY_DAILY_RUNS)
        $reasons[]='This client reached today\'s limit of '.MP_SNMP_DISCOVERY_DAILY_RUNS.' scans. Scans start again after midnight UTC.';
    elseif(snmp_discovery_runs_today($pdo,$tenantId,$clock)>=MP_SNMP_DISCOVERY_TENANT_DAILY_RUNS)
        $reasons[]='Your clients reached today\'s limit of '.MP_SNMP_DISCOVERY_TENANT_DAILY_RUNS.' scans together. Scans start again after midnight UTC.';
    if($out['last_scan']!==null&&snmp_discovery_scanned_within_hour($pdo,$tenantId,$profileId,$clock))
        $reasons[]='Scanned less than an hour ago. The next scan can start an hour after the last one.';
    if($agentId>0&&$settings['discovery_enabled']){
        $scope=$rawSettings===null?snmp_discovery_scope_runtime($tenantId,$clientId,$agentId):snmp_discovery_scope_consented([],[]);
        if($scope['any_consented']===false)$reasons[]='A monitoring stop is in progress, so no client is scanned right now.';
        elseif(!snmp_discovery_health_clear($pdo,$tenantId,$agentId,$scope['health_device_ids'],$clock,$scope['health_agent_ids']))
            $reasons[]='The computer is busy with health checks or another scan. The scan starts when it is free.';
    }
    $out['reasons']=array_values(array_unique($reasons));
    return$out;
}
