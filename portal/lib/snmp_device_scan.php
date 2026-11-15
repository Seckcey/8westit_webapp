<?php
/**
 * Device scan: an admin turns SNMP network scanning on or off for ONE client from Milepost, for one
 * or more of the client's networks (VLANs).
 *
 * Each network is its own scan profile with exactly one range, so each gets its own lease, run, hourly
 * floor and consent, and a scan never has to cover several networks before its deadline. The client's
 * first one is named MP_DEVICE_SCAN_PROFILE_NAME and the others "Device scan <range>". The chosen
 * computer is the only collector of every one. A network is accepted only when something shows it is
 * the client's (snmp_discovery_range_rule): the computer's own network, a network of the client's own
 * fresh UniFi site, another of the client's computers, or a range near the computer that the admin
 * types as ROUTED. The admin's typed permission lists every range, for example
 * "SCAN 192.168.0.0/24 192.168.3.0/24 ROUTED 192.168.4.0/24", and is recorded on every profile.
 *
 * Turning on (or changing the list), in one transaction under the active-tenant lock: (optionally)
 * saves a new SNMPv3 authPriv login through the existing encrypted store, writes each profile's range
 * and login, makes the chosen computer the only collector, records the consent, enables the rows,
 * revokes and disables the networks that left the list, and writes audit rows with ids, counts and
 * the rule only. Turning off revokes every consent (cancelling unfinished scans and clearing scan
 * leases) and disables the rows. Health profiles are never touched.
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

const MP_DEVICE_SCAN_PROFILE_NAME=MP_SNMP_DEVICE_SCAN_PROFILE_NAME;
/** How often each network is scanned once it is on (the hourly floor, the gap and the daily caps still apply). */
const MP_DEVICE_SCAN_INTERVAL_MIN=MP_SNMP_DEVICE_SCAN_INTERVAL_MIN;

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

/**
 * The networks in a request: ticked ones (ranges[]), one typed per line or space (extra), and the
 * single range of older callers (range). Canonical, without repeats, in address order; anything that
 * is not one private range of /22 or smaller is returned in bad, cut short.
 * @return array{ranges:list<string>,bad:list<string>}
 */
function device_scan_ranges_input(array $input): array
{
    $raw=[];
    foreach(is_array($input['ranges']??null)?$input['ranges']:[] as$value)if(is_string($value))$raw[]=$value;
    if(is_string($input['range']??null))$raw[]=$input['range'];
    $extra=$input['extra']??'';
    if(is_string($extra)&&$extra!=='')foreach(preg_split('/[\s,;]+/',substr($extra,0,2000))?:[] as$token)if($token!=='')$raw[]=$token;
    $ranges=[];$bad=[];
    foreach(array_slice($raw,0,64)as$token){
        $range=device_scan_range_parse($token);
        if($range===null){$bad[]=mb_substr(trim($token),0,40);continue;}
        if(!in_array($range,$ranges,true))$ranges[]=$range;
    }
    usort($ranges,static fn(string$a,string$b):int=>snmp_discovery_cidr_bounds($a)<=>snmp_discovery_cidr_bounds($b));
    return['ranges'=>$ranges,'bad'=>array_values(array_unique(array_filter($bad,static fn(string$t):bool=>$t!=='')))];
}

/**
 * What the admin types to give permission for exactly these networks: SCAN, then every range in
 * order, with ROUTED after each range only the admin can vouch for ("typed").
 * @param list<array{cidr:string,rule:?string}> $ranges
 */
function device_scan_confirm_phrase(array $ranges): string
{
    $words=['SCAN'];
    foreach($ranges as$r){$words[]=(string)$r['cidr'];if(($r['rule']??null)==='typed')$words[]='ROUTED';}
    return implode(' ',$words);
}

/** Plain words for what shows a network is the client's. */
function device_scan_rule_words(?string $rule): string
{
    return match($rule){
        'own'=>'This computer\'s network',
        'unifi'=>'From this client\'s UniFi',
        'computer'=>'Another of this client\'s computers is on it',
        'typed'=>'Added by hand, near this computer\'s network (type ROUTED after it)',
        default=>'Not allowed',
    };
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

/** The client's first Device scan profile row (named exactly MP_DEVICE_SCAN_PROFILE_NAME), or null. */
function device_scan_profile(PDO $pdo,int $tenantId,int $clientId,bool $forUpdate=false): ?array
{
    $st=tenant_prepare($pdo,'SELECT p.id,p.cidrs_json,p.credential_id,p.is_enabled FROM network_scan_profiles p
        WHERE p.tenant_id=? AND p.client_id=? AND p.name=?'.($forUpdate?' FOR UPDATE':''),$tenantId);
    $st->execute([$tenantId,$clientId,MP_DEVICE_SCAN_PROFILE_NAME]);$row=$st->fetch();
    return is_array($row)?$row:null;
}

/**
 * Every Device scan profile of the client, in id order: one this page made (snmp_discovery_is_device_scan:
 * named MP_DEVICE_SCAN_PROFILE_NAME or "Device scan <its only range>", with the Device scan interval and
 * a creator). A hand-made profile that only borrows the name is never one, so it is never changed here.
 * @return list<array{id:int|string,name:string,cidrs_json:string,credential_id:int|string,is_enabled:int|string,discovery_interval_min:int|string,created_by:int|string|null}>
 */
function device_scan_profiles(PDO $pdo,int $tenantId,int $clientId,bool $forUpdate=false): array
{
    $st=tenant_prepare($pdo,'SELECT p.id,p.name,p.cidrs_json,p.credential_id,p.is_enabled,p.discovery_interval_min,p.created_by FROM network_scan_profiles p
        WHERE p.tenant_id=? AND p.client_id=? AND (p.name=? OR p.name LIKE ?) ORDER BY p.id'.($forUpdate?' FOR UPDATE':''),$tenantId);
    $st->execute([$tenantId,$clientId,MP_DEVICE_SCAN_PROFILE_NAME,MP_DEVICE_SCAN_PROFILE_NAME.' %']);
    return array_values(array_filter($st->fetchAll(),static fn(array$p):bool=>snmp_discovery_is_device_scan($p)));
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
 * The networks of the client's own UniFi connections, to offer as choices. They are only suggestions:
 * nothing is scanned without the admin's typed permission, and the claim checks UniFi again itself.
 * Names come from UniFi and must be escaped where shown. state: none (no UniFi connection), not_read,
 * failed (message says why), stale (not read in the last 24 hours), fresh.
 * @return array{state:string,observed_at:?string,message:string,networks:list<array{cidr:string,name:string,vlan_id:?int,usable:bool,note:string}>}
 */
function device_scan_unifi_choices(PDO $pdo,int $tenantId,int $clientId,?DateTimeImmutable $now=null): array
{
    $out=['state'=>'none','observed_at'=>null,'message'=>'','networks'=>[]];
    $has=$pdo->prepare("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='unifi_connections' LIMIT 1");
    $has->execute();if($has->fetchColumn()===false)return$out;
    require_once __DIR__.'/unifi_network.php';
    $clock=snmp_collector_now($now);
    $st=tenant_prepare($pdo,'SELECT u.id,u.unifi_site_id,JSON_EXTRACT(u.snapshot_json,\'$.networks\') AS networks FROM unifi_connections u
        WHERE u.tenant_id=? AND u.client_id=? AND u.is_enabled=1 AND u.unifi_site_id IS NOT NULL ORDER BY u.id',$tenantId);
    $st->execute([$tenantId,$clientId]);$rows=$st->fetchAll();if($rows===[])return$out;
    $states=[];$seen=[];
    foreach($rows as$row){
        $block=is_string($row['networks']??null)?unifi_networks_block($row['networks'],(string)$row['unifi_site_id']):null;
        if($block===null){$states[]='not_read';continue;}
        if($block['observed_at']===null){$states[]='failed';$out['message']=unifi_networks_message($block['status']);continue;}
        $at=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$block['observed_at'],new DateTimeZone('UTC'));
        $age=$at===false?-1:$clock->getTimestamp()-$at->getTimestamp();
        $fresh=$age>=0&&$age<=MP_SNMP_DISCOVERY_UNIFI_FRESH_SEC;$states[]=$fresh?'fresh':'stale';
        if($out['observed_at']===null||$block['observed_at']>$out['observed_at'])$out['observed_at']=$block['observed_at'];
        foreach($block['list']as$network){
            $key=$network['cidr']!==''?$network['cidr']:'id:'.$network['id'];if(isset($seen[$key]))continue;$seen[$key]=true;
            $note='';
            if($network['cidr']==='')$note='UniFi gives this network no address range.';
            elseif(!$network['enabled'])$note='Turned off in UniFi.';
            elseif(!$fresh)$note='UniFi has not been read in the last 24 hours.';
            elseif(device_scan_range_parse($network['cidr'])===null)$note='Too big to scan. Add a /22 or smaller part of it by hand.';
            $out['networks'][]=['cidr'=>$network['cidr'],'name'=>$network['name'],'vlan_id'=>$network['vlan_id'],'usable'=>$note==='','note'=>$note];
        }
    }
    foreach(['fresh','stale','failed','not_read']as$state)if(in_array($state,$states,true)){$out['state']=$state;break;}
    return$out;
}

/**
 * What turning the scan on with this input would do, saving nothing: the chosen computer, each network
 * with what shows it is the client's or why it is refused, and the exact permission text to type. The
 * plan is good only when errors is empty; every error is in plain words (escape it where shown).
 * $healthProfileIds are the admission's health target profiles (read from it when null).
 * @return array{computer:?array,ranges:list<array{cidr:string,rule:?string,ok:bool,reason:string}>,phrase:?string,errors:list<string>}
 */
function device_scan_plan(PDO $pdo,int $tenantId,int $clientId,array $input,?DateTimeImmutable $now=null,?array $healthProfileIds=null): array
{
    $out=['computer'=>null,'ranges'=>[],'phrase'=>null,'errors'=>[]];
    $agentId=filter_var($input['agent_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    if($agentId!==false)foreach(device_scan_computers($pdo,$tenantId,$clientId,$now)as$c)if($c['id']===$agentId)$out['computer']=$c;
    if($out['computer']===null){$out['errors'][]='Choose one of this client\'s computers.';return$out;}
    if(!$out['computer']['eligible']){$out['errors'][]='That computer cannot scan right now. '.$out['computer']['reason'];return$out;}
    $parsed=device_scan_ranges_input($input);$ranges=$parsed['ranges'];
    if($parsed['bad']!==[])$out['errors'][]='These are not private ranges of /22 or smaller: '.implode(', ',$parsed['bad']).'. Enter ranges like 192.168.3.0/24.';
    if($ranges===[]){if($parsed['bad']===[])$out['errors'][]='Choose or add at least one network, for example 192.168.0.0/24.';return$out;}
    if(count($ranges)>MP_SNMP_DISCOVERY_CLIENT_MAX_RANGES)$out['errors'][]='Choose at most '.MP_SNMP_DISCOVERY_CLIENT_MAX_RANGES.' networks.';
    $hosts=0;foreach($ranges as$cidr){$b=snmp_discovery_cidr_bounds($cidr);$hosts+=$b[1]-$b[0]+1;}
    if($hosts>MP_SNMP_DISCOVERY_CLIENT_MAX_HOSTS)$out['errors'][]='These networks have more than '.MP_SNMP_DISCOVERY_CLIENT_MAX_HOSTS.' addresses together. Remove one.';
    for($i=0;$i<count($ranges);$i++)for($j=$i+1;$j<count($ranges);$j++)
        if(snmp_discovery_cidrs_overlap($ranges[$i],$ranges[$j]))$out['errors'][]=$ranges[$i].' and '.$ranges[$j].' overlap. Keep one.';
    $clock=snmp_collector_now($now);$ips=snmp_discovery_collector_addresses($pdo,$tenantId,$clientId,(int)$agentId);
    $ownIps=snmp_discovery_collector_own_addresses($pdo,$tenantId,$clientId,(int)$agentId);
    $unifi=snmp_discovery_once(static fn():array=>snmp_discovery_unifi_networks($pdo,$tenantId,$clientId,$clock));
    $computers=snmp_discovery_once(static fn():array=>snmp_discovery_client_computer_addresses($pdo,$tenantId,$clientId,(int)$agentId,$clock));
    /* Every scan or health range of the tenant's other clients (snmp_discovery_other_client_ranges). This
       client's own Device scan networks are replaced by this list, and its health profiles are never compared. */
    $targets=array_map('intval',$healthProfileIds??device_scan_admitted_health_profile_ids($tenantId));
    $others=snmp_discovery_once(static fn():array=>snmp_discovery_other_client_ranges($pdo,$tenantId,$clientId,$targets));
    $address=$out['computer']['local_ip']!==''?$out['computer']['local_ip']:'unknown';
    foreach($ranges as$cidr){
        $rule=snmp_discovery_range_rule($cidr,$ownIps,$ips,$unifi,$computers,true);$reason='';
        if($rule===null)$reason='Milepost cannot tell this network is the client\'s: it does not include the computer\'s own address ('.$address
            .'), does not start with the same two numbers, and is not a network of this client\'s UniFi.';
        if($reason===''&&(!MP_SNMP_DISCOVERY_OWN_NETWORK_EXEMPT||$rule!=='own'))foreach($others()as$taken)
            if($reason===''&&snmp_discovery_cidrs_overlap($cidr,$taken))$reason='Another client of yours already scans or health-checks part of this network.';
        $out['ranges'][]=['cidr'=>$cidr,'rule'=>$rule,'ok'=>$reason==='','reason'=>$reason];
        if($reason!=='')$out['errors'][]=$cidr.': '.$reason;
    }
    if($out['errors']===[]){
        $phrase=device_scan_confirm_phrase($out['ranges']);
        if(strlen($phrase)>MP_SNMP_DISCOVERY_CONSENT_CONFIRM_MAX)$out['errors'][]='Too many networks for one permission. Remove one.';
        else $out['phrase']=$phrase;
    }
    return$out;
}

/**
 * What admits one Device scan network now, for its audit row: own, unifi, computer, typed, or none.
 * Seen from the profile's collector (the given computer when it has none) with ROUTED read from its
 * latest unrevoked consent.
 */
function device_scan_profile_rule(PDO $pdo,int $tenantId,int $clientId,int $profileId,string $cidr,int $fallbackAgentId,DateTimeImmutable $clock): string
{
    $st=tenant_prepare($pdo,'SELECT nc.agent_id FROM network_collectors nc WHERE nc.tenant_id=? AND nc.profile_id=? ORDER BY nc.is_enabled DESC,nc.priority_rank,nc.id LIMIT 1',$tenantId);
    $st->execute([$tenantId,$profileId]);$agentId=(int)($st->fetchColumn()?:$fallbackAgentId);
    if($agentId<=0)return'none';
    $consent=tenant_prepare($pdo,'SELECT c.confirm_text FROM network_scan_consents c WHERE c.tenant_id=? AND c.client_id=? AND c.profile_id=?
        AND c.revoked_at IS NULL ORDER BY c.id DESC LIMIT 1',$tenantId);
    $consent->execute([$tenantId,$clientId,$profileId]);$confirm=(string)($consent->fetchColumn()?:'');
    $rule=snmp_discovery_range_rule($cidr,snmp_discovery_collector_own_addresses($pdo,$tenantId,$clientId,$agentId),
        snmp_discovery_collector_addresses($pdo,$tenantId,$clientId,$agentId),
        snmp_discovery_once(static fn():array=>snmp_discovery_unifi_networks($pdo,$tenantId,$clientId,$clock)),
        snmp_discovery_once(static fn():array=>snmp_discovery_client_computer_addresses($pdo,$tenantId,$clientId,$agentId,$clock)),
        snmp_discovery_confirm_marks_routed($confirm,$cidr));
    return$rule??'none';
}

/**
 * Stop scanning one Device scan network inside the caller's transaction: revoke its consent (which
 * cancels unfinished scans and clears its scan lease), disable it and its collectors, and audit it with
 * ids, counts and its rule. A profile health has used, or one the health admission names as a target
 * ($healthTargets), is never touched.
 * @param list<int> $healthTargets
 * @return array{changed:bool,revoked:int,runs_cancelled:int}
 */
function device_scan_remove_in(PDO $tx,int $tenantId,int $clientId,int $userId,array $profile,int $fallbackAgentId,DateTimeImmutable $clock,array $healthTargets): array
{
    $profileId=(int)$profile['id'];
    if(in_array($profileId,$healthTargets,true)||snmp_discovery_profile_is_health($tx,$tenantId,$profileId))return['changed'=>false,'revoked'=>0,'runs_cancelled'=>0];
    $cidrs=snmp_discovery_json_cidrs($profile['cidrs_json']);
    $rule=count($cidrs)===1?device_scan_profile_rule($tx,$tenantId,$clientId,$profileId,$cidrs[0],$fallbackAgentId,$clock):'none';
    $revoked=snmp_discovery_consent_revoke_in($tx,$tenantId,$clientId,$profileId,$userId);
    $p=tenant_prepare($tx,'UPDATE network_scan_profiles SET is_enabled=0 WHERE tenant_id=? AND client_id=? AND id=?',$tenantId);
    $p->execute([$tenantId,$clientId,$profileId]);
    $c=tenant_prepare($tx,'UPDATE network_collectors SET is_enabled=0 WHERE tenant_id=? AND profile_id=?',$tenantId);
    $c->execute([$tenantId,$profileId]);
    $changed=$revoked['revoked']>0||(int)$profile['is_enabled']===1;
    if($changed)mp_audit_write($tx,$tenantId,$userId,null,'snmp_device_scan_range_removed','client='.$clientId.' profile='.$profileId
        .' rule='.$rule.' revoked='.$revoked['revoked'].' runs_cancelled='.$revoked['runs_cancelled'],'',true);
    return['changed'=>$changed,'revoked'=>$revoked['revoked'],'runs_cancelled'=>$revoked['runs_cancelled']];
}

/**
 * Turn the client's Device scan on, or change its computer, networks or login. $input keys: agent_id,
 * ranges (list) and/or extra (text) and/or range, confirm, credential_id (an id, or 'new' with label,
 * username, auth_protocol, password, password_confirm). DomainException messages are plain words for
 * the admin. An existing Device scan profile that health uses (history, or an admitted target:
 * $admittedHealthProfileIds, read from the admission when null) is refused and never overwritten.
 * @return array{profile_id:int,consent_id:int,profile_ids:list<int>,consent_ids:list<int>,credential_id:int,credential_created:bool,removed:int}
 */
function device_scan_turn_on(PDO $pdo,int $tenantId,int $clientId,int $userId,array $input,?DateTimeImmutable $now=null,
    ?array $admittedHealthProfileIds=null): array
{
    $healthTargets=array_map('intval',$admittedHealthProfileIds??device_scan_admitted_health_profile_ids($tenantId));
    if($tenantId<=0||$clientId<=0||$userId<=0)throw new InvalidArgumentException('invalid device scan request');
    $plan=device_scan_plan($pdo,$tenantId,$clientId,$input,$now,$healthTargets);
    if($plan['errors']!==[])throw new DomainException($plan['errors'][0]);
    $phrase=(string)$plan['phrase'];$confirm=trim((string)($input['confirm']??''));
    if(!hash_equals($phrase,$confirm))throw new DomainException('To confirm, type '.$phrase.' exactly.');
    $agentId=(int)$plan['computer']['id'];
    $credentialChoice=(string)($input['credential_id']??'');
    if($credentialChoice!=='new'&&preg_match('/^[1-9]\d{0,9}$/D',$credentialChoice)!==1)throw new DomainException('Choose an SNMPv3 login, or add one.');
    if(!snmp_discovery_consent_schema_available($pdo))throw new DomainException('Device scan is not set up on this server yet.');
    $clock=snmp_collector_now($now);
    return mp_active_tenant_write($pdo,$tenantId,static function(PDO$tx)use($tenantId,$clientId,$userId,$input,$now,$clock,$phrase,$agentId,$credentialChoice,$healthTargets):array{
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
        $agent->execute([$agentId,$tenantId,$clientId]);
        if($agent->fetchColumn()===false)throw new DomainException('Choose one of this client\'s computers.');
        $existing=device_scan_profiles($tx,$tenantId,$clientId,true);
        /* A Device scan profile that health uses, or that the admission names, is refused and never overwritten or disabled. */
        foreach($existing as$p)if(in_array((int)$p['id'],$healthTargets,true)||snmp_discovery_profile_is_health($tx,$tenantId,(int)$p['id']))
            throw new DomainException('This client\'s Device scan profile is used for health checks and cannot be scanned.');
        /* The plan again under the tenant lock: what is saved is exactly what was typed. */
        $again=device_scan_plan($tx,$tenantId,$clientId,$input,$now,$healthTargets);
        if($again['errors']!==[]||$again['phrase']!==$phrase||(int)$again['computer']['id']!==$agentId)
            throw new DomainException('The networks changed while you were typing. Check them again.');
        $plainNameFree=true;foreach($existing as$p)if((string)$p['name']===MP_DEVICE_SCAN_PROFILE_NAME)$plainNameFree=false;
        $kept=[];$profileIds=[];$consentIds=[];$counts=['own'=>0,'unifi'=>0,'computer'=>0,'typed'=>0];
        foreach($again['ranges']as$planned){
            $cidr=$planned['cidr'];$rule=(string)$planned['rule'];$counts[$rule]=($counts[$rule]??0)+1;
            $bounds=snmp_discovery_cidr_bounds($cidr);$hosts=$bounds[1]-$bounds[0]+1;
            $json=json_encode([$cidr],JSON_UNESCAPED_SLASHES);if(!is_string($json))throw new RuntimeException('range encoding failed');
            $match=null;foreach($existing as$p)if($match===null&&snmp_discovery_json_cidrs($p['cidrs_json'])===[$cidr])$match=$p;
            if($match!==null){
                $profileId=(int)$match['id'];$reused=1;
                snmp_discovery_consent_stop_scans($tx,$tenantId,$clientId,$profileId);
                $u=tenant_prepare($tx,"UPDATE network_scan_profiles SET site_id=NULL,credential_id=?,cidrs_json=CAST(? AS JSON),protocol_policy='v3_only',
                    discovery_interval_min=?,max_hosts=?,is_enabled=1 WHERE tenant_id=? AND client_id=? AND id=?",$tenantId);
                $u->execute([$credentialId,$json,MP_DEVICE_SCAN_INTERVAL_MIN,$hosts,$tenantId,$clientId,$profileId]);
            }else{
                $reused=0;$name=$plainNameFree?MP_DEVICE_SCAN_PROFILE_NAME:MP_DEVICE_SCAN_PROFILE_NAME.' '.$cidr;$plainNameFree=false;
                $taken=tenant_prepare($tx,'SELECT p.id FROM network_scan_profiles p WHERE p.tenant_id=? AND p.client_id=? AND p.name=? FOR UPDATE',$tenantId);
                $taken->execute([$tenantId,$clientId,$name]);
                $takenId=$taken->fetchColumn();
                /* A hand-made profile that only borrows the name is never overwritten; if health uses it, say so. */
                if($takenId!==false)throw new DomainException(in_array((int)$takenId,$healthTargets,true)||snmp_discovery_profile_is_health($tx,$tenantId,(int)$takenId)
                    ?'This client\'s Device scan profile is used for health checks and cannot be scanned.'
                    :'This client already has another scan named '.$name.'. Rename it first.');
                $i=tenant_prepare($tx,"INSERT INTO network_scan_profiles
                    (tenant_id,client_id,site_id,credential_id,name,cidrs_json,protocol_policy,discovery_interval_min,polling_interval_sec,max_hosts,is_enabled,created_by)
                    VALUES(?,?,NULL,?,?,CAST(? AS JSON),'v3_only',?,300,?,1,?)",$tenantId);
                $i->execute([$tenantId,$clientId,$credentialId,$name,$json,MP_DEVICE_SCAN_INTERVAL_MIN,$hosts,$userId]);
                $profileId=(int)$tx->lastInsertId();if($profileId<=0)throw new RuntimeException('device scan profile was not saved');
            }
            /* The chosen computer becomes the only collector (one primary per profile). */
            $off=tenant_prepare($tx,'UPDATE network_collectors SET is_enabled=0 WHERE tenant_id=? AND profile_id=? AND agent_id<>?',$tenantId);
            $off->execute([$tenantId,$profileId,$agentId]);
            $has=tenant_prepare($tx,'SELECT nc.id FROM network_collectors nc WHERE nc.tenant_id=? AND nc.profile_id=? AND nc.agent_id=? FOR UPDATE',$tenantId);
            $has->execute([$tenantId,$profileId,$agentId]);
            if($has->fetchColumn()!==false){
                $on=tenant_prepare($tx,"UPDATE network_collectors SET is_enabled=1,collector_role='primary',priority_rank=1 WHERE tenant_id=? AND profile_id=? AND agent_id=?",$tenantId);
                $on->execute([$tenantId,$profileId,$agentId]);
            }else{
                $ins=tenant_prepare($tx,"INSERT INTO network_collectors(tenant_id,profile_id,agent_id,collector_role,priority_rank,is_enabled)VALUES(?,?,?,'primary',1,1)",$tenantId);
                $ins->execute([$tenantId,$profileId,$agentId]);
            }
            $consent=snmp_discovery_consent_record_in($tx,$tenantId,$clientId,$profileId,$userId,$phrase);
            mp_audit_write($tx,$tenantId,$userId,$agentId,'snmp_device_scan_range_added','client='.$clientId.' profile='.$profileId
                .' consent='.$consent['id'].' rule='.$rule.' reused='.$reused,'',true);
            $kept[$profileId]=true;$profileIds[]=$profileId;$consentIds[]=(int)$consent['id'];
        }
        $removed=0;
        foreach($existing as$p){
            if(isset($kept[(int)$p['id']]))continue;
            if(device_scan_remove_in($tx,$tenantId,$clientId,$userId,$p,$agentId,$clock,$healthTargets)['changed'])$removed++;
        }
        mp_audit_write($tx,$tenantId,$userId,$agentId,'snmp_device_scan_turned_on','client='.$clientId.' collector='.$agentId
            .' credential='.$credentialId.' new_credential='.($created?1:0).' ranges='.count($profileIds).' own='.$counts['own']
            .' unifi='.$counts['unifi'].' computers='.$counts['computer'].' typed='.$counts['typed'].' removed='.$removed
            .' profiles='.implode(',',$profileIds).' consents='.implode(',',$consentIds),'',true);
        return['profile_id'=>$profileIds[0],'consent_id'=>$consentIds[0],'profile_ids'=>$profileIds,'consent_ids'=>$consentIds,
            'credential_id'=>$credentialId,'credential_created'=>$created,'removed'=>$removed];
    });
}

/**
 * Turn the client's Device scan off: revoke every network's consent (unfinished scans cancelled, scan
 * leases cleared) and disable the profiles and their collectors, in one transaction. A profile health
 * uses, or that the admission names ($admittedHealthProfileIds, read from it when null), is left as it is.
 * @return array{changed:bool,revoked:int,runs_cancelled:int}
 */
function device_scan_turn_off(PDO $pdo,int $tenantId,int $clientId,int $userId,?array $admittedHealthProfileIds=null): array
{
    if($tenantId<=0||$clientId<=0||$userId<=0)throw new InvalidArgumentException('invalid device scan request');
    if(!snmp_discovery_consent_schema_available($pdo))return['changed'=>false,'revoked'=>0,'runs_cancelled'=>0];
    $healthTargets=array_map('intval',$admittedHealthProfileIds??device_scan_admitted_health_profile_ids($tenantId));
    $clock=snmp_collector_now();
    return mp_active_tenant_write($pdo,$tenantId,static function(PDO$tx)use($tenantId,$clientId,$userId,$clock,$healthTargets):array{
        $changed=false;$revoked=0;$runs=0;$networks=0;
        foreach(device_scan_profiles($tx,$tenantId,$clientId,true)as$profile){
            $one=device_scan_remove_in($tx,$tenantId,$clientId,$userId,$profile,0,$clock,$healthTargets);
            if($one['changed']){$changed=true;$networks++;}$revoked+=$one['revoked'];$runs+=$one['runs_cancelled'];
        }
        if($changed)mp_audit_write($tx,$tenantId,$userId,null,'snmp_device_scan_turned_off','client='.$clientId.' profiles='.$networks
            .' revoked='.$revoked.' runs_cancelled='.$runs,'',true);
        return['changed'=>$changed,'revoked'=>$revoked,'runs_cancelled'=>$runs];
    });
}

/** Plain words for why one network is held at the claim (snmp_discovery_profile_ranges_check reasons). */
function device_scan_hold_words(string $reason,string $cidr,string $address,bool $routed,bool $unifiStale): string
{
    return match($reason){
        'not_shown'=>$unifiStale
            ?$cidr.' comes from UniFi, which has not been read in the last 24 hours, so it is not scanned. Check this client\'s UniFi connection.'
            :($routed?$cidr.' is no longer near the computer\'s address ('.$address.').'
                :$cidr.' is no longer shown to be this client\'s network: it does not include the computer\'s address ('.$address
                    .'), this client\'s UniFi does not list it, and none of its other computers is on it.'),
        'too_big'=>$cidr.' is larger than a /22.',
        'overlap_client'=>$cidr.' overlaps another Device scan network of this client that was allowed first.',
        'too_many'=>$cidr.' is past this client\'s limit of '.MP_SNMP_DISCOVERY_CLIENT_MAX_RANGES.' networks or '.MP_SNMP_DISCOVERY_CLIENT_MAX_HOSTS.' addresses.',
        'overlap_other_client'=>$cidr.' overlaps a network that another client of yours scans or health-checks.',
        default=>$cidr.' cannot be scanned right now.',
    };
}

/**
 * What the admin sees: on or off, each network with what admits it and its last scan, the devices
 * found, and, when it is on, every reason it is not scanning right now, in plain words. Read-only. It
 * applies the same checks the collector claim applies. range, last_scan and reasons also summarise
 * all networks together (the first range, the latest scan, every reason).
 * @return array{state:string,range:?string,computer_id:?int,computer:?string,credential_id:?int,last_scan:?array,devices_found:int,reasons:list<string>,
 *   ranges:list<array{cidr:string,profile_id:int,rule:?string,last_scan:?array,reasons:list<string>}>}
 */
function device_scan_status(PDO $pdo,int $tenantId,int $clientId,?array $rawSettings=null,?DateTimeImmutable $now=null): array
{
    $out=['state'=>'off','range'=>null,'computer_id'=>null,'computer'=>null,'credential_id'=>null,'last_scan'=>null,'devices_found'=>0,'reasons'=>[],'ranges'=>[]];
    if(!snmp_discovery_consent_schema_available($pdo)){$out['state']='unavailable';return$out;}
    $all=device_scan_profiles($pdo,$tenantId,$clientId);
    $profiles=array_values(array_filter($all,static fn(array$p):bool=>(int)$p['is_enabled']===1));
    if($all!==[]){
        $ids=array_map(static fn(array$p):int=>(int)$p['id'],$all);$marks=implode(',',array_fill(0,count($ids),'?'));
        $found=tenant_prepare($pdo,"SELECT COUNT(*) FROM network_devices d WHERE d.tenant_id=? AND d.client_id=? AND d.discovery_profile_id IN ($marks) AND d.device_status<>'retired'",$tenantId);
        $found->execute(array_merge([$tenantId,$clientId],$ids));$out['devices_found']=(int)$found->fetchColumn();
    }
    if($profiles===[])return$out;
    $clock=snmp_collector_now($now);$lastRun=static function(int$profileId)use($pdo,$tenantId):?array{
        $st=tenant_prepare($pdo,'SELECT r.run_status,r.queued_at,r.finished_at,r.devices_identified FROM network_scan_runs r
            WHERE r.tenant_id=? AND r.profile_id=? ORDER BY r.id DESC LIMIT 1',$tenantId);
        $st->execute([$tenantId,$profileId]);$row=$st->fetch();
        return is_array($row)?['status'=>(string)$row['run_status'],'started_at'=>(string)$row['queued_at'],
            'finished_at'=>$row['finished_at']===null?null:(string)$row['finished_at'],'devices_identified'=>(int)$row['devices_identified']]:null;
    };
    $first=$profiles[0];$out['credential_id']=(int)$first['credential_id'];
    $collector=tenant_prepare($pdo,'SELECT nc.agent_id FROM network_collectors nc WHERE nc.tenant_id=? AND nc.profile_id=? AND nc.is_enabled=1 ORDER BY nc.priority_rank,nc.id LIMIT 1',$tenantId);
    $collector->execute([$tenantId,(int)$first['id']]);$agentId=(int)($collector->fetchColumn()?:0);
    $computer=null;foreach(device_scan_computers($pdo,$tenantId,$clientId,$now)as$c)if($c['id']===$agentId)$computer=$c;
    $address=$computer!==null&&$computer['local_ip']!==''?$computer['local_ip']:'unknown';
    $ips=$agentId>0?snmp_discovery_collector_addresses($pdo,$tenantId,$clientId,$agentId):[];
    /* The same health targets the claim sees: the admission's, on the real path only. */
    $healthTargets=$rawSettings===null?device_scan_admitted_health_profile_ids($tenantId):[];
    $staleUnifi=snmp_discovery_once(static fn():array=>array_values(array_filter(snmp_discovery_unifi_networks($pdo,$tenantId,$clientId,$clock,true),
        static fn(array$site):bool=>!$site['fresh'])));
    $valid=0;$lapses=[];$latest=null;
    foreach($profiles as$profile){
        $profileId=(int)$profile['id'];$cidrs=snmp_discovery_json_cidrs($profile['cidrs_json']);$cidr=$cidrs[0]??'';
        $row=['cidr'=>$cidr,'profile_id'=>$profileId,'rule'=>null,'last_scan'=>$lastRun($profileId),'reasons'=>[]];
        if($row['last_scan']!==null&&($latest===null||$row['last_scan']['started_at']>$latest['started_at']))$latest=$row['last_scan'];
        $consent=snmp_discovery_consent_state($pdo,$tenantId,$clientId,$profileId);
        if(!$consent['valid']){
            if($consent['consent_id']===null)continue;
            $words=$consent['lapse']==='admin_lost'
                ?'The admin who allowed this scan is no longer an active admin. Turn the scan on again to give permission.'
                :'The range changed after it was allowed. Turn the scan on again to give permission.';
            $row['reasons'][]=$words;$lapses[]=$words;$out['ranges'][]=$row;continue;
        }
        $valid++;
        if($agentId>0&&$cidrs!==[]){
            $check=snmp_discovery_profile_ranges_check($pdo,$tenantId,$clientId,$agentId,$profileId,$cidrs,$ips,$clock,$healthTargets);
            $row['rule']=$check['rules'][$cidr]??null;
            if($check['reason']!==null){
                $stale=false;
                if($check['reason']==='not_shown')foreach($staleUnifi()as$site)foreach($site['enabled']as$network)
                    if(snmp_discovery_cidr_within($cidr,$network))$stale=true;
                $confirm=tenant_prepare($pdo,'SELECT c.confirm_text FROM network_scan_consents c WHERE c.tenant_id=? AND c.client_id=? AND c.profile_id=?
                    AND c.revoked_at IS NULL ORDER BY c.id DESC LIMIT 1',$tenantId);
                $confirm->execute([$tenantId,$clientId,$profileId]);
                $row['reasons'][]=device_scan_hold_words($check['reason'],$cidr,$address,
                    snmp_discovery_confirm_marks_routed((string)($confirm->fetchColumn()?:''),$cidr),$stale);
            }
        }
        if($row['last_scan']!==null&&snmp_discovery_scanned_within_hour($pdo,$tenantId,$profileId,$clock))
            $row['reasons'][]=(count($profiles)===1?'Scanned':$cidr.' was scanned').' less than an hour ago. The next scan can start an hour after the last one.';
        $out['ranges'][]=$row;
    }
    $out['range']=$out['ranges'][0]['cidr']??null;$out['last_scan']=$latest;
    if($valid===0&&$lapses===[])return$out;
    if($valid===0){$out['state']='needs_consent';$out['reasons']=array_values(array_unique($lapses));return$out;}
    $out['state']='on';$out['computer_id']=$agentId>0?$agentId:null;
    $reasons=[];
    $settings=snmp_foundation_settings($rawSettings);
    if(!$settings['discovery_enabled']){
        require_once __DIR__.'/snmp_health_pilot_stop.php';
        $reasons[]=$rawSettings===null&&snmp_health_pilot_stop_marker_present()
            ?'A monitoring stop is in progress, so no client is scanned right now.'
            :'Device scans are turned off on this server for every client. The person who runs Milepost turns them on.';
    }
    if($computer===null)$reasons[]='The computer that scans is gone or archived. Turn the scan on again with another computer.';
    else{$out['computer']=$computer['name'];if(!$computer['eligible'])$reasons[]=$computer['reason'];}
    $cred=tenant_prepare($pdo,"SELECT c.id FROM network_credentials c WHERE c.tenant_id=? AND c.client_id=? AND c.id=?
        AND c.protocol_version='v3' AND c.security_level='auth_priv' AND c.is_active=1",$tenantId);
    $cred->execute([$tenantId,$clientId,(int)$first['credential_id']]);
    if($cred->fetchColumn()===false)$reasons[]='The SNMPv3 login is turned off. Turn the scan on again with an active login.';
    if(snmp_discovery_runs_today($pdo,$tenantId,$clock,$clientId)>=MP_SNMP_DISCOVERY_DAILY_RUNS)
        $reasons[]='This client reached today\'s limit of '.MP_SNMP_DISCOVERY_DAILY_RUNS.' scans. Scans start again after midnight UTC.';
    elseif(snmp_discovery_runs_today($pdo,$tenantId,$clock)>=MP_SNMP_DISCOVERY_TENANT_DAILY_RUNS)
        $reasons[]='Your clients reached today\'s limit of '.MP_SNMP_DISCOVERY_TENANT_DAILY_RUNS.' scans together. Scans start again after midnight UTC.';
    if($agentId>0&&snmp_discovery_collector_started_recently($pdo,$tenantId,$agentId,$clock))
        $reasons[]='The computer started a scan in the last '.MP_SNMP_DISCOVERY_COLLECTOR_GAP_MIN.' minutes. Its next network starts after that.';
    if($agentId>0&&$settings['discovery_enabled']){
        $scope=$rawSettings===null?snmp_discovery_scope_runtime($tenantId,$clientId,$agentId):snmp_discovery_scope_consented([],[]);
        if($scope['any_consented']===false)$reasons[]='A monitoring stop is in progress, so no client is scanned right now.';
        elseif(!snmp_discovery_health_clear($pdo,$tenantId,$agentId,$scope['health_device_ids'],$clock,$scope['health_agent_ids']))
            $reasons[]='The computer is busy with health checks or another scan. The scan starts when it is free.';
    }
    foreach($out['ranges']as$row)foreach($row['reasons']as$reason)$reasons[]=$reason;
    $out['reasons']=array_values(array_unique($reasons));
    return$out;
}
