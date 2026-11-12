<?php
/**
 * Default-off, exact-device SNMP interface snapshots, current rates, and bounded history.
 *
 * This is a persistence and assignment boundary only. It opens no network socket, stores no
 * credential plaintext and never changes device availability state.
 */
declare(strict_types=1);
require_once __DIR__.'/snmp_health_assignment.php';

const MP_SNMP_INTERFACE_REPORT_KIND = 'milepost-snmp-interface-report-v2';
const MP_SNMP_INTERFACE_CAPABILITY = 'snmp_interface_polling';
const MP_SNMP_INTERFACE_MAX_INTERFACES = 256;
const MP_SNMP_INTERFACE_INTERVAL_SEC = 900;
const MP_SNMP_INTERFACE_RATE_MAX_INTERVAL_SEC = 1800;
const MP_SNMP_INTERFACE_RATE_MAX_INTERVAL_TICKS = MP_SNMP_INTERFACE_RATE_MAX_INTERVAL_SEC * 100;
const MP_SNMP_UINT64_MAX = '18446744073709551615';
/* Server-side hard cap on one interface generation's total lease lifetime, measured from the claim.
   The collector's own walk deadline is 60 seconds; renewals can never stretch a lease beyond this. */
const MP_SNMP_INTERFACE_MAX_LEASE_SEC = 300;

require_once __DIR__.'/snmp_interface_history.php';
require_once __DIR__.'/snmp_network_rules.php';

/** Exact boolean interface gate layered on the existing polling-only SNMPv3 posture. */
function snmp_interfaces_enabled(?array $raw = null): bool
{
    $configured=$raw;
    if($configured===null){$value=cfg('network_snmp',[]);$configured=is_array($value)?$value:[];}
    return ($configured['interfaces_enabled']??false)===true
        &&snmp_health_gates_exact(snmp_foundation_settings($raw));
}

/** Both additive tables are required before interface work may be advertised or accepted. */
function snmp_interface_schema_available(PDO $pdo): bool
{
    $st=$pdo->prepare("SELECT COUNT(DISTINCT table_name) FROM information_schema.tables
        WHERE table_schema=DATABASE() AND table_name IN ('network_interface_runs','network_interfaces')");
    $st->execute();
    return (int)$st->fetchColumn()===2;
}

/** Retirement needs absent-vs-partial/error semantics, unlike an ordinary runtime readiness probe. */
function snmp_interface_lifecycle_schema_present(PDO $pdo): bool
{
    return mp_lifecycle_optional_tables_present(
        $pdo,
        "SELECT COUNT(*) FROM sqlite_master WHERE type='table'
          AND name IN('network_interface_runs','network_interfaces')",
        "SELECT COUNT(*) FROM information_schema.tables
          WHERE table_schema=DATABASE()
            AND table_name IN('network_interface_runs','network_interfaces')",
        2
    );
}

function snmp_interface_runtime_ready(
    ?array $raw=null,?PDO $pdo=null,?array $pilotState=null,?DateTimeImmutable $now=null
): bool {
    if(!snmp_interfaces_enabled($raw)||snmp_polling_master_secret($raw)===null)return false;
    $state=$pilotState??snmp_health_pilot_window_load($now,false);
    $safe=$state===null?null:snmp_health_pilot_window_sanitize($state,$now,false);
    if($safe===null)return false;
    if($safe['kind']===MP_SNMP_HEALTH_PILOT_KIND?snmp_health_pilot_window_deadline($safe,$now)===null
        :snmp_health_admission_opt_in($safe,'interfaces_enabled',$now)===[])return false;
    return $pdo===null
        ||(snmp_interface_schema_available($pdo)&&snmp_interface_history_schema_available($pdo));
}

/**
 * Whether this admission lets interface work touch one exact device. A bounded pilot keeps its
 * original all-targets-until-the-deadline scope. Ongoing monitoring admits only devices that the
 * reviewed controller step opted in by name.
 */
function snmp_interface_window_admits(?array $window,int $deviceId,?DateTimeImmutable $now=null): bool
{
    if($window===null||$deviceId<=0)return false;
    $safe=snmp_health_pilot_window_sanitize($window,$now,false);
    if($safe===null)return false;
    if($safe['kind']===MP_SNMP_HEALTH_PILOT_KIND)return snmp_health_pilot_window_deadline($safe,$now)!==null;
    return in_array($deviceId,snmp_health_admission_opt_in($safe,'interfaces_enabled',$now),true);
}

/**
 * The only expiry an interface lease may get: the normal lease step, never past the generation's
 * total cap from its claim time, and never past a bounded pilot's deadline. Null means stop now.
 */
function snmp_interface_lease_expiry(
    array $window,DateTimeImmutable $now,DateTimeImmutable $acquiredAt,int $leaseSec
): ?DateTimeImmutable {
    $safe=snmp_health_pilot_window_sanitize($window,$now,false);
    if($safe===null||$leaseSec<=0||$acquiredAt>$now)return null;
    $expiry=$now->modify('+'.$leaseSec.' seconds');
    $cap=$acquiredAt->modify('+'.MP_SNMP_INTERFACE_MAX_LEASE_SEC.' seconds');
    if($cap<$expiry)$expiry=$cap;
    if($safe['kind']===MP_SNMP_HEALTH_PILOT_KIND){
        $deadline=snmp_health_pilot_window_deadline($safe,$now);
        if($deadline===null)return null;
        if($deadline<$expiry)$expiry=$deadline;
    }
    return $expiry>$now?$expiry:null;
}

/** The combined collector must support the health contract and advertise the dedicated capability. */
function snmp_interface_agent_supported(array $agent): bool
{
    return snmp_health_pilot_agent_supported($agent)
        &&mp_agent_has_capability($agent,MP_SNMP_INTERFACE_CAPABILITY);
}

/**
 * Lock and prove the request-bound tenant before locking its authenticated agent.
 *
 * Interface claim/materialize/report/renew transactions all use this tenant-first path so a
 * concurrent suspension either commits first and refuses the producer, or waits until the
 * producer transaction commits. Release intentionally does not use this helper: cleanup must
 * remain available after suspension or close.
 *
 * @return array<string,mixed>
 */
function snmp_interface_active_agent_context(PDO $pdo,int $authenticatedAgentId): array
{
    if(!$pdo->inTransaction())throw new RuntimeException('interface agent context requires a transaction');
    if($authenticatedAgentId<=0)throw new InvalidArgumentException('invalid authenticated agent');
    $tenantId=tenant_require();
    mp_active_tenant_write($pdo,$tenantId,static function(PDO $_pdo):void{});
    $st=$pdo->prepare('SELECT id,tenant_id,client_id,site_id,is_archived,os_name,agent_version,
            last_seen_at,capabilities_json
        FROM agents WHERE tenant_id=? AND id=? FOR UPDATE');
    $st->execute([$tenantId,$authenticatedAgentId]);$agent=$st->fetch();
    if(!is_array($agent)||(int)($agent['is_archived']??1)!==0
        ||(int)($agent['tenant_id']??0)!==$tenantId||(int)($agent['client_id']??0)<=0)
        throw new RuntimeException('collector agent is unavailable');
    $agent['tenant_status']='active';
    return$agent;
}

/** @return list<array<string,mixed>> */
function snmp_interface_eligible_candidates(array $rows,DateTimeImmutable $freshAfter): array
{
    $eligible=array_values(array_filter(
        snmp_collector_eligible_candidates($rows,$freshAfter),
        'snmp_interface_agent_supported'
    ));
    usort($eligible,'snmp_collector_candidate_compare');
    return $eligible;
}

/**
 * Exact device ids for which interface polling is honestly live in one tenant/client view.
 * Cadence is intentionally excluded: a target remains runtime-enabled between its 15-minute runs.
 *
 * @return list<int>
 */
function snmp_interface_client_runtime_device_ids(
    PDO $pdo,int $tenantId,int $clientId,?array $rawSettings=null,?array $pilotState=null,
    ?DateTimeImmutable $now=null
): array {
    if($tenantId<=0||$clientId<=0)throw new InvalidArgumentException('invalid interface runtime scope');
    if(!snmp_interfaces_enabled($rawSettings)||snmp_polling_master_secret($rawSettings)===null
        ||!snmp_interface_schema_available($pdo)||!snmp_interface_history_schema_available($pdo))return[];
    $clock=snmp_collector_now($now);$state=$pilotState??snmp_health_pilot_window_load($clock,false);
    $safe=snmp_health_pilot_window_sanitize($state,$clock,false);
    if($safe===null||$safe['tenant_id']!==$tenantId||$safe['client_id']!==$clientId)return[];
    $tenant=$pdo->prepare('SELECT status FROM tenants WHERE id=?');$tenant->execute([$tenantId]);
    if((string)($tenant->fetchColumn()?:'')!=='active')return[];
    $agentSt=$pdo->prepare('SELECT id AS agent_id,id,tenant_id,client_id,site_id,is_archived,
            os_name,agent_version,last_seen_at,capabilities_json
        FROM agents WHERE tenant_id=? AND client_id=? AND id=?');
    $agentSt->execute([$tenantId,$clientId,(int)$safe['agent_id']]);$agent=$agentSt->fetch();
    $settings=snmp_foundation_settings($rawSettings);
    $freshAfter=$clock->modify('-'.$settings['collector_stale_after_sec'].' seconds');
    if(!is_array($agent)||snmp_interface_eligible_candidates([$agent],$freshAfter)===[])return[];
    $agentId=(int)$safe['agent_id'];$agentSite=($agent['site_id']??null)===null?null:(int)$agent['site_id'];
    $deviceIds=[];
    foreach($safe['targets']as$contract){
        $row=snmp_health_pilot_runtime_contract_row($pdo,$tenantId,$clientId,$agentId,$contract);
        if($row!==null&&snmp_health_pilot_runtime_contract_matches($contract,$row,$agentId,$agentSite)
            &&snmp_interface_window_admits($safe,(int)$contract['device_id'],$clock))
            $deviceIds[]=(int)$contract['device_id'];
    }
    sort($deviceIds,SORT_NUMERIC);
    return array_values(array_unique($deviceIds,SORT_NUMERIC));
}

/** @return array{device_id:int,ip:string}|null */
function snmp_interface_target_sanitize($raw): ?array
{
    if(!is_array($raw)||array_is_list($raw))return null;
    $keys=array_keys($raw);sort($keys);
    if($keys!==['device_id','ip']||filter_var($raw['device_id'],FILTER_VALIDATE_INT)===false
        ||(int)$raw['device_id']<=0)return null;
    $ip=snmp_health_private_ipv4($raw['ip']);
    return $ip===null?null:['device_id'=>(int)$raw['device_id'],'ip'=>$ip];
}

/** Fixed 15-minute cadence after any terminal attempt; failures cannot create a hot claim loop. */
function snmp_interface_device_due(
    PDO $pdo,int $tenantId,int $deviceId,DateTimeImmutable $now
): bool {
    $st=tenant_prepare($pdo,"SELECT run_status,COALESCE(finished_at,started_at) AS terminal_at
        FROM network_interface_runs WHERE tenant_id=? AND device_id=?
        ORDER BY scheduled_at DESC,id DESC LIMIT 1",$tenantId);
    $st->execute([$tenantId,$deviceId]);$row=$st->fetch();
    if(!is_array($row))return true;
    if(!in_array((string)$row['run_status'],['completed','failed','cancelled'],true))return false;
    try{$last=new DateTimeImmutable((string)$row['terminal_at'],new DateTimeZone('UTC'));}
    catch(Throwable $e){return false;}
    return $last->modify('+'.MP_SNMP_INTERFACE_INTERVAL_SEC.' seconds')<=snmp_collector_now($now);
}

/** @return array{status:string,lease?:array<string,mixed>} */
function snmp_interface_claim(
    PDO $pdo,int $authenticatedAgentId,?DateTimeImmutable $now=null,?array $rawSettings=null,
    ?array $pilotState=null
): array {
    if(!snmp_interfaces_enabled($rawSettings))return['status'=>'disabled'];
    if(!snmp_interface_schema_available($pdo)||!snmp_interface_history_schema_available($pdo))
        throw new RuntimeException('SNMP interface schema is unavailable');
    $clock=snmp_collector_now($now);$window=$pilotState??snmp_health_pilot_window_load($clock,false);
    if($window===null||snmp_health_pilot_window_sanitize($window,$clock,false)===null)return['status'=>'disabled'];
    $settings=snmp_foundation_settings($rawSettings);
    if($pdo->inTransaction()||!$pdo->beginTransaction())throw new RuntimeException('interface claim transaction unavailable');
    try{
        $agent=snmp_interface_active_agent_context($pdo,$authenticatedAgentId);
        if(!snmp_interface_agent_supported($agent)){$pdo->rollBack();return['status'=>'unsupported'];}
        $tenantId=(int)$agent['tenant_id'];$clientId=(int)$agent['client_id'];
        $at=snmp_collector_db_time($clock);
        $st=tenant_prepare($pdo,"SELECT p.id,p.site_id,p.lease_owner_agent_id,p.lease_generation,p.lease_expires_at,
                nc.collector_role,nc.priority_rank,cr.protocol_version
            FROM network_collectors nc
            JOIN network_scan_profiles p ON p.tenant_id=nc.tenant_id AND p.id=nc.profile_id
            JOIN network_credentials cr ON cr.tenant_id=p.tenant_id AND cr.client_id=p.client_id AND cr.id=p.credential_id
            WHERE nc.tenant_id=? AND p.tenant_id=? AND cr.tenant_id=? AND nc.agent_id=? AND p.client_id=?
              AND p.is_enabled=1 AND nc.is_enabled=1 AND cr.is_active=1
              AND p.protocol_policy='v3_only' AND cr.protocol_version='v3'
            ORDER BY p.id FOR UPDATE",$tenantId);
        $st->execute([$tenantId,$tenantId,$tenantId,$authenticatedAgentId,$clientId]);$profiles=$st->fetchAll();
        $staleRunsClosed=false;
        foreach(is_array($profiles)?$profiles:[]as$profile){
            $profileId=(int)$profile['id'];
            $contract=snmp_health_pilot_window_contract(
                $window,$tenantId,$clientId,$authenticatedAgentId,$profileId,$clock
            );
            $target=$contract===null?null:snmp_interface_target_sanitize([
                'device_id'=>$contract['device_id']??null,'ip'=>$contract['ip']??null,
            ]);
            if($contract===null||$target===null
                ||!snmp_interface_window_admits($window,$target['device_id'],$clock))continue;
            $row=snmp_health_pilot_runtime_contract_row(
                $pdo,$tenantId,$clientId,$authenticatedAgentId,$contract
            );
            $agentSite=($agent['site_id']??null)===null?null:(int)$agent['site_id'];
            if($row===null||!snmp_health_pilot_runtime_contract_matches(
                $contract,$row,$authenticatedAgentId,$agentSite
            ))continue;
            $siteId=$profile['site_id']===null?null:(int)$profile['site_id'];
            if($siteId!==null&&$siteId!==(int)($agent['site_id']??0))continue;
            $owner=(int)($profile['lease_owner_agent_id']??0);
            if($owner>0&&(string)($profile['lease_expires_at']??'')>snmp_collector_db_time($clock))continue;
            /* An ownerless/expired shared profile cannot keep work from any prior operation alive.
               Close the exact locked-profile families before cadence evaluation; if no new
               interface assignment is due, the cleanup-only transaction still commits below. */
            $reclaimed=snmp_collector_reclaim_profile_work($pdo,$tenantId,$profileId,$clock);
            if(array_sum($reclaimed)>0)$staleRunsClosed=true;
            $freshAfter=$clock->modify('-'.$settings['collector_stale_after_sec'].' seconds');
            $candidates=snmp_interface_eligible_candidates(
                snmp_collector_profile_candidates($pdo,$tenantId,$profileId),$freshAfter
            );
            if($candidates===[]||(int)$candidates[0]['agent_id']!==$authenticatedAgentId)continue;
            if(!snmp_interface_device_due($pdo,$tenantId,$target['device_id'],$clock))continue;
            $token=snmp_collector_token_issue();$generation=(int)$profile['lease_generation']+1;
            if($generation<1)throw new RuntimeException('interface lease generation overflow');
            $expiry=snmp_interface_lease_expiry($window,$clock,$clock,$settings['collector_lease_sec']);
            if($expiry===null){$pdo->rollBack();return['status'=>'disabled'];}
            $update=tenant_prepare($pdo,'UPDATE network_scan_profiles SET lease_owner_agent_id=?,lease_token_hash=?,
                    lease_generation=?,lease_acquired_at=?,lease_renewed_at=?,lease_expires_at=?
                WHERE tenant_id=? AND id=?',$tenantId);
            $update->execute([$authenticatedAgentId,hash('sha256',$token),$generation,$at,$at,
                snmp_collector_db_time($expiry),$tenantId,$profileId]);
            if($update->rowCount()!==1)throw new RuntimeException('interface lease write failed');
            if(!$pdo->commit())throw new RuntimeException('interface claim commit failed');
            return['status'=>'assigned','lease'=>[
                'operation'=>'interface_poll','profile_id'=>$profileId,'tenant_id'=>$tenantId,
                'client_id'=>$clientId,'site_id'=>$siteId,'credential_id'=>(int)$contract['credential_id'],
                'credential_protocol'=>'v3','collector_role'=>(string)$profile['collector_role'],
                'generation'=>$generation,'lease_token'=>$token,
                'expires_at'=>snmp_collector_db_time($expiry),'target'=>$target,
            ]];
        }
        if($staleRunsClosed){
            if(!$pdo->commit())throw new RuntimeException('interface stale-run cleanup commit failed');
        }else{$pdo->rollBack();}
        return['status'=>'no_assignment'];
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw$e;}
}

/** @return array{run_id:int,credential:array<string,string>,target:array{device_id:int,ip:string}} */
function snmp_interface_materialize_assignment(
    PDO $pdo,int $agentId,string $agentBearer,array $lease,?array $rawSettings=null,
    ?array $pilotState=null,?DateTimeImmutable $now=null
): array {
    $settings=snmp_foundation_settings($rawSettings);$master=snmp_polling_master_secret($rawSettings);
    if(!snmp_interfaces_enabled($rawSettings)||$master===null)throw new RuntimeException('SNMP interface polling is unavailable');
    if(!snmp_interface_schema_available($pdo)||!snmp_interface_history_schema_available($pdo))
        throw new RuntimeException('SNMP interface schema is unavailable');
    $profileId=(int)($lease['profile_id']??0);$generation=(int)($lease['generation']??0);
    $token=(string)($lease['lease_token']??'');$target=snmp_interface_target_sanitize($lease['target']??null);
    if(($lease['operation']??null)!=='interface_poll'||$profileId<=0||$generation<=0
        ||!snmp_collector_token_valid($token)||$target===null)throw new InvalidArgumentException('invalid interface lease');
    if($pdo->inTransaction()||!$pdo->beginTransaction())throw new RuntimeException('interface assignment transaction unavailable');
    try{
        $clock=snmp_collector_now($now);$agent=snmp_interface_active_agent_context($pdo,$agentId);
        if(!snmp_interface_agent_supported($agent))throw new RuntimeException('unsupported interface collector');
        $tenantId=(int)$agent['tenant_id'];$clientId=(int)$agent['client_id'];$hash=hash('sha256',$token);
        $window=$pilotState??snmp_health_pilot_window_load($clock,false);
        $contract=$window===null?null:snmp_health_pilot_window_contract(
            $window,$tenantId,$clientId,$agentId,$profileId,$clock
        );
        if($contract===null||snmp_interface_target_sanitize([
            'device_id'=>$contract['device_id']??null,'ip'=>$contract['ip']??null,
        ])!==$target||!snmp_interface_window_admits($window,$target['device_id'],$clock))
            throw new RuntimeException('interface pilot target scope changed');
        $contractRow=snmp_health_pilot_runtime_contract_row($pdo,$tenantId,$clientId,$agentId,$contract);
        $agentSite=($agent['site_id']??null)===null?null:(int)$agent['site_id'];
        if($contractRow===null||!snmp_health_pilot_runtime_contract_matches(
            $contract,$contractRow,$agentId,$agentSite
        ))throw new RuntimeException('interface pilot contract changed');
        $st=tenant_prepare($pdo,"SELECT p.id,p.lease_generation,p.lease_expires_at,p.site_id,p.credential_id,
                nc.id AS collector_id,cr.protocol_version,cr.security_level,cr.username,cr.auth_protocol,
                cr.privacy_protocol,cr.secret_enc,cr.key_version
            FROM network_scan_profiles p
            JOIN network_credentials cr ON cr.tenant_id=p.tenant_id AND cr.client_id=p.client_id AND cr.id=p.credential_id
            JOIN network_collectors nc ON nc.tenant_id=p.tenant_id AND nc.profile_id=p.id
            JOIN network_devices d ON d.tenant_id=p.tenant_id AND d.client_id=p.client_id
                AND d.discovery_profile_id=p.id AND d.id=? AND d.device_status<>'retired'
            JOIN network_device_addresses a ON a.tenant_id=d.tenant_id AND a.device_id=d.id
                AND a.is_primary=1 AND a.ip_address=?
            WHERE p.tenant_id=? AND cr.tenant_id=? AND p.id=? AND p.client_id=?
              AND p.lease_owner_agent_id=? AND p.lease_token_hash=? AND p.lease_generation=?
              AND p.lease_expires_at>NOW() AND p.is_enabled=1 AND p.protocol_policy='v3_only'
              AND cr.protocol_version='v3' AND cr.is_active=1 AND nc.agent_id=? AND nc.id=? AND nc.is_enabled=1
            FOR UPDATE",$tenantId);
        $st->execute([$target['device_id'],$target['ip'],$tenantId,$tenantId,$profileId,$clientId,$agentId,
            $hash,$generation,$agentId,$contract['collector_id']]);$row=$st->fetch();
        if(!is_array($row)||($row['site_id']!==null&&(int)$row['site_id']!==(int)($agent['site_id']??0))
            ||(int)$row['credential_id']!==(int)$contract['credential_id'])
            throw new RuntimeException('interface lease is not materializable');
        $secret=snmp_secret_decrypt((string)$row['secret_enc'],$master,$tenantId,$clientId,'v3',(int)$row['key_version']);
        $payload=$secret===null?null:snmp_polling_credential_payload($row,$secret,false);
        if($payload===null)throw new RuntimeException('interface credential is unavailable');
        $existing=tenant_prepare($pdo,"SELECT id,device_id,collector_agent_id,run_status
            FROM network_interface_runs WHERE tenant_id=? AND profile_id=? AND lease_generation=? FOR UPDATE",$tenantId);
        $existing->execute([$tenantId,$profileId,$generation]);$prior=$existing->fetch();
        if(is_array($prior)){
            if((int)$prior['device_id']!==$target['device_id']||(int)$prior['collector_agent_id']!==$agentId
                ||(string)$prior['run_status']!=='running')
                throw new RuntimeException('interface generation is already terminal');
            $runId=(int)$prior['id'];
        }else{
            $quiet=tenant_prepare($pdo,"UPDATE network_interfaces i
                JOIN network_interface_runs r ON r.tenant_id=i.tenant_id AND r.device_id=i.device_id
                SET i.rate_state='unavailable',i.in_bps=NULL,i.out_bps=NULL,
                    i.updated_at=GREATEST(i.updated_at,?)
                WHERE r.tenant_id=? AND r.profile_id=? AND r.run_status='running'",$tenantId);
            $at=snmp_collector_db_time($clock);$quiet->execute([$at,$tenantId,$profileId]);
            $cancel=tenant_prepare($pdo,"UPDATE network_interface_runs SET run_status='cancelled',failure_code='',
                    interface_count=0,sys_uptime_ticks=NULL,report_hash='',observed_at=NULL,
                    finished_at=GREATEST(started_at,?)
                WHERE tenant_id=? AND profile_id=? AND run_status='running'",$tenantId);
            $cancel->execute([$at,$tenantId,$profileId]);
            $insert=tenant_prepare($pdo,"INSERT INTO network_interface_runs
                (tenant_id,profile_id,device_id,collector_agent_id,lease_generation,run_status,scheduled_at,started_at)
                VALUES(?,?,?,?,?,'running',?,?)",$tenantId);
            $insert->execute([$tenantId,$profileId,$target['device_id'],$agentId,$generation,$at,$at]);
            $runId=(int)$pdo->lastInsertId();if($runId<=0)throw new RuntimeException('interface run was not created');
        }
        $leaseExpiry=new DateTimeImmutable((string)$row['lease_expires_at'],new DateTimeZone('UTC'));
        $ttl=$clock->modify('+'.MP_SNMP_CREDENTIAL_TTL_SEC.' seconds');
        $bound=snmp_interface_lease_expiry($window,$clock,$clock,MP_SNMP_INTERFACE_MAX_LEASE_SEC);
        if($bound===null)throw new RuntimeException('interface admission is closed');
        $envelopeExpiry=$ttl<$leaseExpiry?$ttl:$leaseExpiry;if($bound<$envelopeExpiry)$envelopeExpiry=$bound;
        $expiresAt=snmp_collector_db_time($envelopeExpiry);
        $json=json_encode($payload,JSON_UNESCAPED_SLASHES);
        if(!is_string($json))throw new RuntimeException('interface credential encoding failed');
        $envelope=snmp_polling_envelope_seal($json,$agentBearer,$profileId,$generation,$expiresAt);
        if(!$pdo->commit())throw new RuntimeException('interface assignment commit failed');
        return['run_id'=>$runId,'credential'=>$envelope,'target'=>$target];
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw$e;}
}

function snmp_interface_uint64($raw): ?string
{
    if(!is_string($raw)||preg_match('/^(?:0|[1-9][0-9]{0,19})$/D',$raw)!==1)return null;
    return strlen($raw)<strlen(MP_SNMP_UINT64_MAX)
        ||(strlen($raw)===strlen(MP_SNMP_UINT64_MAX)&&strcmp($raw,MP_SNMP_UINT64_MAX)<=0)?$raw:null;
}

function snmp_interface_decimal_compare(string $a,string $b): int
{
    $a=ltrim($a,'0');$b=ltrim($b,'0');$a=$a===''?'0':$a;$b=$b===''?'0':$b;
    return (strlen($a)<=>strlen($b))?:strcmp($a,$b);
}

/** $a - $b for canonical non-negative decimals where $a >= $b. */
function snmp_interface_decimal_subtract(string $a,string $b): string
{
    if(snmp_interface_decimal_compare($a,$b)<0)throw new InvalidArgumentException('negative decimal subtraction');
    $i=strlen($a)-1;$j=strlen($b)-1;$borrow=0;$out='';
    while($i>=0){$digit=(ord($a[$i])-48)-$borrow-($j>=0?ord($b[$j])-48:0);$borrow=0;
        if($digit<0){$digit+=10;$borrow=1;}$out=chr(48+$digit).$out;$i--;$j--;}
    $out=ltrim($out,'0');return$out===''?'0':$out;
}

function snmp_interface_decimal_multiply_small(string $value,int $factor): string
{
    if($factor<0||$factor>9)throw new InvalidArgumentException('decimal factor out of range');
    $carry=0;$out='';
    for($i=strlen($value)-1;$i>=0;$i--){$product=(ord($value[$i])-48)*$factor+$carry;
        $out=chr(48+($product%10)).$out;$carry=intdiv($product,10);}
    while($carry>0){$out=chr(48+($carry%10)).$out;$carry=intdiv($carry,10);}
    $out=ltrim($out,'0');return$out===''?'0':$out;
}

/** Exact long division formatted for DECIMAL(...,4); divisor is deliberately small and bounded. */
function snmp_interface_decimal_divide4(string $numerator,int $divisor): string
{
    if($divisor<1||$divisor>MP_SNMP_INTERFACE_RATE_MAX_INTERVAL_TICKS)
        throw new InvalidArgumentException('rate divisor out of range');
    $quotient='';$remainder=0;
    foreach(str_split($numerator)as$digit){$value=$remainder*10+(ord($digit)-48);
        $quotient.=chr(48+intdiv($value,$divisor));$remainder=$value%$divisor;}
    $quotient=ltrim($quotient,'0');if($quotient==='')$quotient='0';$fraction='';
    for($i=0;$i<4;$i++){$value=$remainder*10;$fraction.=chr(48+intdiv($value,$divisor));$remainder=$value%$divisor;}
    return$quotient.'.'.$fraction;
}

/** @return array{state:string,in_bps:?string,out_bps:?string} */
function snmp_interface_rate_transition(
    ?array $prior,?string $inOctets,?string $outOctets,int $uptime,string $observedAt,
    ?int $counterDiscontinuityTicks,int $ifType=0,string $macAddress=''
): array {
    $none=['state'=>'unavailable','in_bps'=>null,'out_bps'=>null];
    if($inOctets===null||$outOctets===null||$counterDiscontinuityTicks===null
        ||$counterDiscontinuityTicks<0||$counterDiscontinuityTicks>4294967295)return$none;
    if($prior===null||(int)($prior['is_present']??0)!==1)return['state'=>'learning','in_bps'=>null,'out_bps'=>null];
    $priorDiscontinuity=$prior['counter_discontinuity_ticks']??null;
    if($priorDiscontinuity===null)return['state'=>'learning','in_bps'=>null,'out_bps'=>null];
    if(filter_var($priorDiscontinuity,FILTER_VALIDATE_INT)===false
        ||(int)$priorDiscontinuity<0||(int)$priorDiscontinuity>4294967295)return$none;
    $oldIn=snmp_interface_uint64($prior['in_octets']??null);
    $oldOut=snmp_interface_uint64($prior['out_octets']??null);
    if($oldIn===null||$oldOut===null)return['state'=>'learning','in_bps'=>null,'out_bps'=>null];
    $oldMac=(string)($prior['mac_address']??'');
    if(($ifType>0&&(int)($prior['if_type']??0)!==$ifType)
        ||($oldMac!==''&&$macAddress!==''&&!hash_equals($oldMac,$macAddress)))
        return['state'=>'learning','in_bps'=>null,'out_bps'=>null];
    if((int)$priorDiscontinuity!==$counterDiscontinuityTicks)
        return['state'=>'reset','in_bps'=>null,'out_bps'=>null];
    try{$oldAt=new DateTimeImmutable((string)($prior['counter_observed_at']??''),new DateTimeZone('UTC'));
        $newAt=new DateTimeImmutable($observedAt,new DateTimeZone('UTC'));}
    catch(Throwable $e){return$none;}
    if($newAt<$oldAt)return$none;
    $priorUptime=(int)($prior['sys_uptime_ticks']??0);
    if($uptime<$priorUptime
        ||snmp_interface_decimal_compare($inOctets,$oldIn)<0
        ||snmp_interface_decimal_compare($outOctets,$oldOut)<0)
        return['state'=>'reset','in_bps'=>null,'out_bps'=>null];
    $elapsedTicks=$uptime-$priorUptime;
    if($elapsedTicks<1||$elapsedTicks>MP_SNMP_INTERFACE_RATE_MAX_INTERVAL_TICKS)return$none;
    $inBits=snmp_interface_decimal_multiply_small(snmp_interface_decimal_subtract($inOctets,$oldIn),8);
    $outBits=snmp_interface_decimal_multiply_small(snmp_interface_decimal_subtract($outOctets,$oldOut),8);
    /* sysUpTime is the device's monotonic centisecond clock. Multiplying bits by 100 before
       division avoids wall-clock drift and never coerces a Counter64 value into a PHP integer. */
    return['state'=>'current','in_bps'=>snmp_interface_decimal_divide4($inBits.'00',$elapsedTicks),
        'out_bps'=>snmp_interface_decimal_divide4($outBits.'00',$elapsedTicks)];
}

function snmp_interface_text($raw,int $max): ?string
{
    if(!is_string($raw)||preg_match('//u',$raw)!==1||strlen($raw)>$max*4
        ||preg_match('/[\x00-\x1F\x7F]/u',$raw))return null;
    return mb_strlen($raw)>$max?null:$raw;
}

/** @return array<string,mixed>|null strict full-snapshot or failed report. */
function snmp_interface_report_sanitize($raw): ?array
{
    if(!is_array($raw)||array_is_list($raw))return null;
    $keys=array_keys($raw);sort($keys);$expected=['device_id','failure_code','generation','interfaces','is_truncated',
        'kind','lease_token','profile_id','run_id','status','sys_uptime_ticks'];sort($expected);
    if($keys!==$expected||($raw['kind']??null)!==MP_SNMP_INTERFACE_REPORT_KIND)return null;
    foreach(['run_id','profile_id','device_id','generation']as$key)
        if(filter_var($raw[$key],FILTER_VALIDATE_INT)===false||(int)$raw[$key]<=0)return null;
    $token=is_string($raw['lease_token'])?$raw['lease_token']:'';
    if(!snmp_collector_token_valid($token)||$raw['is_truncated']!==false)return null;
    $status=is_string($raw['status'])?$raw['status']:'';$failure=is_string($raw['failure_code'])?$raw['failure_code']:'';
    $failures=['timeout','auth_report_rejected','transport_error','protocol_error','deadline','interface_limit','collector_error'];
    $interfaces=$raw['interfaces'];if(!is_array($interfaces)||!array_is_list($interfaces)
        ||count($interfaces)>MP_SNMP_INTERFACE_MAX_INTERFACES)return null;
    if($status==='failed'){
        if(!in_array($failure,$failures,true)||$raw['sys_uptime_ticks']!==null||$interfaces!==[])return null;
        $uptime=null;
    }elseif($status==='completed'){
        if($failure!=='none'||filter_var($raw['sys_uptime_ticks'],FILTER_VALIDATE_INT)===false
            ||(int)$raw['sys_uptime_ticks']<0||(int)$raw['sys_uptime_ticks']>4294967295
            ||count($interfaces)<1)return null;
        $uptime=(int)$raw['sys_uptime_ticks'];
    }else return null;
    $clean=[];$seen=[];
    foreach($interfaces as$item){
        if(!is_array($item)||array_is_list($item))return null;
        $itemKeys=array_keys($item);sort($itemKeys);$wanted=['admin_status','counter_discontinuity_ticks',
            'high_speed_mbps','if_alias','if_descr','if_index','if_name','if_type','in_discards','in_errors',
            'in_octets','mac_address','oper_status','out_discards','out_errors','out_octets'];sort($wanted);
        if($itemKeys!==$wanted||filter_var($item['if_index'],FILTER_VALIDATE_INT)===false
            ||(int)$item['if_index']<1||(int)$item['if_index']>2147483647||isset($seen[(int)$item['if_index']]))return null;
        $ifIndex=(int)$item['if_index'];$seen[$ifIndex]=true;
        if(filter_var($item['if_type'],FILTER_VALIDATE_INT)===false||(int)$item['if_type']<1
            ||(int)$item['if_type']>2147483647)return null;
        $high=$item['high_speed_mbps'];
        if($high!==null&&(filter_var($high,FILTER_VALIDATE_INT)===false||(int)$high<0||(int)$high>4294967295))return null;
        $discontinuity=$item['counter_discontinuity_ticks'];
        if($discontinuity!==null&&(!is_int($discontinuity)
            ||$discontinuity<0||$discontinuity>4294967295))return null;
        $reliability=[];
        foreach(['in_discards','in_errors','out_discards','out_errors']as$key){$value=$item[$key];
            if($value!==null&&(!is_int($value)||$value<0||$value>4294967295))return null;
            $reliability[$key]=$value===null?null:(int)$value;}
        $admin=is_string($item['admin_status'])?$item['admin_status']:'';
        $oper=is_string($item['oper_status'])?$item['oper_status']:'';
        if(!in_array($admin,['up','down','testing'],true)
            ||!in_array($oper,['up','down','testing','unknown','dormant','not_present','lower_layer_down'],true))return null;
        $mac=is_string($item['mac_address'])?$item['mac_address']:'';
        if($mac!==''&&preg_match('/^[0-9a-f]{12}$/D',$mac)!==1)return null;
        $name=snmp_interface_text($item['if_name'],255);$descr=snmp_interface_text($item['if_descr'],255);
        $alias=snmp_interface_text($item['if_alias'],255);
        if($name===null||$descr===null||$alias===null)return null;
        $in=($item['in_octets']??null)===null?null:snmp_interface_uint64($item['in_octets']);
        $out=($item['out_octets']??null)===null?null:snmp_interface_uint64($item['out_octets']);
        if(($item['in_octets']!==null&&$in===null)||($item['out_octets']!==null&&$out===null))return null;
        $clean[]=['if_index'=>$ifIndex,'if_name'=>$name,'if_descr'=>$descr,'if_alias'=>$alias,
            'if_type'=>(int)$item['if_type'],'admin_status'=>$admin,'oper_status'=>$oper,
            'high_speed_mbps'=>$high===null?null:(int)$high,'mac_address'=>$mac,
            'in_octets'=>$in,'out_octets'=>$out,
            'in_discards'=>$reliability['in_discards'],'in_errors'=>$reliability['in_errors'],
            'out_discards'=>$reliability['out_discards'],'out_errors'=>$reliability['out_errors'],
            'counter_discontinuity_ticks'=>$discontinuity===null?null:(int)$discontinuity];
    }
    usort($clean,static fn(array$a,array$b):int=>$a['if_index']<=>$b['if_index']);
    return['kind'=>MP_SNMP_INTERFACE_REPORT_KIND,'run_id'=>(int)$raw['run_id'],
        'profile_id'=>(int)$raw['profile_id'],'device_id'=>(int)$raw['device_id'],
        'generation'=>(int)$raw['generation'],'lease_token'=>$token,'status'=>$status,
        'failure_code'=>$failure,'sys_uptime_ticks'=>$uptime,'is_truncated'=>false,'interfaces'=>$clean];
}

/** Fingerprint excludes the opaque lease token; the profile already stores its dedicated hash. */
function snmp_interface_report_fingerprint(array $report): string
{
    $copy=$report;unset($copy['lease_token']);$json=json_encode($copy,JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
    if(!is_string($json))throw new RuntimeException('interface report fingerprint unavailable');
    return hash('sha256',$json);
}

/** @return array{status:string,interfaces:int} */
function snmp_interface_ingest_report(
    PDO $pdo,int $authenticatedAgentId,array $raw,?array $rawSettings=null,
    ?DateTimeImmutable $now=null,?array $pilotState=null
): array {
    if(!snmp_interfaces_enabled($rawSettings))return['status'=>'disabled','interfaces'=>0];
    if(!snmp_interface_schema_available($pdo)||!snmp_interface_history_schema_available($pdo))
        throw new RuntimeException('SNMP interface schema is unavailable');
    $networkRulesOn=snmp_network_rules_enabled($rawSettings);
    $networkRulesReady=snmp_network_rules_schema_available($pdo);
    if($networkRulesOn&&!$networkRulesReady)throw new RuntimeException('SNMP network rule schema is unavailable');
    $report=snmp_interface_report_sanitize($raw);
    if($report===null)throw new InvalidArgumentException('invalid interface report');
    if($pdo->inTransaction()||!$pdo->beginTransaction())throw new RuntimeException('interface report transaction unavailable');
    try{
        $boundTenantId=tenant_require();$clock=snmp_collector_now($now);$at=snmp_collector_db_time($clock);
        $agent=snmp_interface_active_agent_context($pdo,$authenticatedAgentId);
        if(!snmp_interface_agent_supported($agent))throw new RuntimeException('unsupported interface collector');
        $tenantId=(int)$agent['tenant_id'];$clientId=(int)$agent['client_id'];
        if($tenantId!==$boundTenantId)throw new TenantLifecycleInvalid('interface report tenant lineage changed');
        $profileId=$report['profile_id'];$deviceId=$report['device_id'];$generation=$report['generation'];
        $window=$pilotState??snmp_health_pilot_window_load($clock,false);
        $contract=$window===null?null:snmp_health_pilot_window_contract(
            $window,$tenantId,$clientId,$authenticatedAgentId,$profileId,$clock
        );
        $expectedTarget=$contract===null?null:snmp_interface_target_sanitize([
            'device_id'=>$contract['device_id']??null,'ip'=>$contract['ip']??null,
        ]);
        if($contract===null||$expectedTarget===null||$expectedTarget['device_id']!==$deviceId
            ||!snmp_interface_window_admits($window,$deviceId,$clock))
            throw new RuntimeException('interface report target is outside pilot scope');
        $contractRow=snmp_health_pilot_runtime_contract_row(
            $pdo,$tenantId,$clientId,$authenticatedAgentId,$contract
        );
        $agentSite=($agent['site_id']??null)===null?null:(int)$agent['site_id'];
        if($contractRow===null||!snmp_health_pilot_runtime_contract_matches(
            $contract,$contractRow,$authenticatedAgentId,$agentSite
        ))throw new RuntimeException('interface pilot contract changed');
        $tokenHash=hash('sha256',$report['lease_token']);
        $st=tenant_prepare($pdo,"SELECT p.client_id,p.site_id,p.lease_generation,p.lease_expires_at,
                r.device_id,r.collector_agent_id,r.lease_generation AS run_generation,r.run_status,
                r.report_hash,r.started_at,r.observed_at
            FROM network_scan_profiles p
            JOIN network_interface_runs r ON r.tenant_id=p.tenant_id AND r.profile_id=p.id
            JOIN network_devices d ON d.tenant_id=p.tenant_id AND d.client_id=p.client_id
                AND d.discovery_profile_id=p.id AND d.id=r.device_id AND d.device_status<>'retired'
            WHERE p.tenant_id=? AND r.tenant_id=? AND p.id=? AND r.id=? AND p.client_id=?
              AND p.lease_owner_agent_id=? AND p.lease_token_hash=? AND p.lease_generation=?
              AND p.lease_expires_at>? AND p.is_enabled=1
            FOR UPDATE",$tenantId);
        $st->execute([$tenantId,$tenantId,$profileId,$report['run_id'],$clientId,$authenticatedAgentId,
            $tokenHash,$generation,$at]);$run=$st->fetch();
        if(!is_array($run)||(int)$run['device_id']!==$deviceId
            ||(int)$run['collector_agent_id']!==$authenticatedAgentId||(int)$run['run_generation']!==$generation
            ||($run['site_id']!==null&&(int)$run['site_id']!==(int)($agent['site_id']??0)))
            throw new RuntimeException('interface report lease is no longer valid');
        $fingerprint=snmp_interface_report_fingerprint($report);
        if(in_array((string)$run['run_status'],['completed','failed'],true)){
            if(!hash_equals((string)$run['report_hash'],$fingerprint))
                throw new RuntimeException('terminal interface report does not match stored result');
            $pdo->rollBack();return['status'=>'already_reported','interfaces'=>count($report['interfaces'])];
        }
        if((string)$run['run_status']!=='running')throw new RuntimeException('interface run is not reportable');
        $effectiveAt=max($at,(string)$run['started_at']);
        if($report['status']==='failed'){
            $unavailable=tenant_prepare($pdo,"UPDATE network_interfaces SET rate_state='unavailable',
                    in_bps=NULL,out_bps=NULL,updated_at=? WHERE tenant_id=? AND device_id=? AND is_present=1",$tenantId);
            $unavailable->execute([$effectiveAt,$tenantId,$deviceId]);
            if($networkRulesReady)snmp_network_rules_mark_device_unknown(
                $pdo,$tenantId,$deviceId,$report['run_id'],$effectiveAt
            );
            $finish=tenant_prepare($pdo,"UPDATE network_interface_runs SET run_status='failed',failure_code=?,
                    interface_count=0,sys_uptime_ticks=NULL,report_hash=?,observed_at=NULL,finished_at=?
                WHERE tenant_id=? AND id=? AND run_status='running'",$tenantId);
            $finish->execute([$report['failure_code'],$fingerprint,$effectiveAt,$tenantId,$report['run_id']]);
            if($finish->rowCount()!==1)throw new RuntimeException('interface failure completion lost ownership');
            if(!$pdo->commit())throw new RuntimeException('interface report commit failed');
            return['status'=>'stored','interfaces'=>0];
        }
        $priorSt=tenant_prepare($pdo,'SELECT * FROM network_interfaces
            WHERE tenant_id=? AND device_id=? ORDER BY if_index FOR UPDATE',$tenantId);
        $priorSt->execute([$tenantId,$deviceId]);$priorRows=$priorSt->fetchAll();$prior=[];
        foreach(is_array($priorRows)?$priorRows:[]as$row){$prior[(int)$row['if_index']]=$row;
            if((string)$row['counter_observed_at']>$effectiveAt)$effectiveAt=(string)$row['counter_observed_at'];}
        $priorSamples=snmp_interface_prior_metric_samples($pdo,$tenantId,$deviceId);
        $upsert=tenant_prepare($pdo,"INSERT INTO network_interfaces
            (tenant_id,device_id,if_index,last_interface_run_id,if_name,if_descr,if_alias,if_type,
             admin_status,oper_status,high_speed_mbps,mac_address,in_octets,out_octets,
             counter_discontinuity_ticks,sys_uptime_ticks,
             counter_observed_at,rate_state,in_bps,out_bps,is_present,missing_since,last_seen_at,updated_at)
            VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,1,NULL,?,?)
            ON DUPLICATE KEY UPDATE last_interface_run_id=VALUES(last_interface_run_id),if_name=VALUES(if_name),
             if_descr=VALUES(if_descr),if_alias=VALUES(if_alias),if_type=VALUES(if_type),
             admin_status=VALUES(admin_status),oper_status=VALUES(oper_status),high_speed_mbps=VALUES(high_speed_mbps),
             mac_address=VALUES(mac_address),in_octets=VALUES(in_octets),out_octets=VALUES(out_octets),
             counter_discontinuity_ticks=VALUES(counter_discontinuity_ticks),
             sys_uptime_ticks=VALUES(sys_uptime_ticks),counter_observed_at=VALUES(counter_observed_at),
             rate_state=VALUES(rate_state),in_bps=VALUES(in_bps),out_bps=VALUES(out_bps),
             is_present=1,missing_since=NULL,last_seen_at=VALUES(last_seen_at),updated_at=VALUES(updated_at)",$tenantId);
        $seen=[];
        foreach($report['interfaces']as$item){
            $ifIndex=$item['if_index'];$seen[]=$ifIndex;
            $rate=snmp_interface_rate_transition(
                $prior[$ifIndex]??null,$item['in_octets'],$item['out_octets'],
                (int)$report['sys_uptime_ticks'],$effectiveAt,$item['counter_discontinuity_ticks'],
                $item['if_type'],$item['mac_address']
            );
            $identityChanged=snmp_interface_identity_changed(
                $prior[$ifIndex]??null,$item['if_type'],$item['mac_address']
            );
            $reliability=snmp_interface_reliability_transition(
                $priorSamples[$ifIndex]??null,$item,(int)$report['sys_uptime_ticks'],
                $item['counter_discontinuity_ticks'],$identityChanged
            );
            $upsert->execute([$tenantId,$deviceId,$ifIndex,$report['run_id'],$item['if_name'],$item['if_descr'],
                $item['if_alias'],$item['if_type'],$item['admin_status'],$item['oper_status'],$item['high_speed_mbps'],
                $item['mac_address'],$item['in_octets'],$item['out_octets'],$item['counter_discontinuity_ticks'],
                $report['sys_uptime_ticks'],$effectiveAt,$rate['state'],$rate['in_bps'],$rate['out_bps'],
                $effectiveAt,$effectiveAt]);
            snmp_interface_metric_sample_insert(
                $pdo,$tenantId,$deviceId,$report['run_id'],$effectiveAt,
                (int)$report['sys_uptime_ticks'],$item,$rate,$reliability
            );
        }
        if($seen===[]){
            $missing=tenant_prepare($pdo,"UPDATE network_interfaces SET is_present=0,
                missing_since=COALESCE(missing_since,?),rate_state='unavailable',in_bps=NULL,out_bps=NULL,updated_at=?
                WHERE tenant_id=? AND device_id=? AND is_present=1",$tenantId);
            $missing->execute([$effectiveAt,$effectiveAt,$tenantId,$deviceId]);
        }else{
            $marks=implode(',',array_fill(0,count($seen),'?'));
            $missing=tenant_prepare($pdo,"UPDATE network_interfaces SET is_present=0,
                missing_since=COALESCE(missing_since,?),rate_state='unavailable',in_bps=NULL,out_bps=NULL,updated_at=?
                WHERE tenant_id=? AND device_id=? AND is_present=1 AND if_index NOT IN ($marks)",$tenantId);
            $missing->execute(array_merge([$effectiveAt,$effectiveAt,$tenantId,$deviceId],$seen));
        }
        if($networkRulesReady)snmp_network_rules_evaluate_device(
            $pdo,$tenantId,$deviceId,$report['run_id'],$effectiveAt,$networkRulesOn
        );
        $finish=tenant_prepare($pdo,"UPDATE network_interface_runs SET run_status='completed',failure_code='',
                interface_count=?,sys_uptime_ticks=?,report_hash=?,observed_at=?,finished_at=?
            WHERE tenant_id=? AND id=? AND run_status='running'",$tenantId);
        $finish->execute([count($report['interfaces']),$report['sys_uptime_ticks'],$fingerprint,$effectiveAt,
            $effectiveAt,$tenantId,$report['run_id']]);
        if($finish->rowCount()!==1)throw new RuntimeException('interface completion lost ownership');
        if(!$pdo->commit())throw new RuntimeException('interface report commit failed');
        return['status'=>'stored','interfaces'=>count($report['interfaces'])];
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw$e;}
}

/** Intercept and hard-cap an active interface lease before the generic discovery renewer. */
function snmp_interface_renew(
    PDO $pdo,int $agentId,string $token,int $generation,?DateTimeImmutable $now=null,
    ?array $rawSettings=null,?array $pilotState=null
): array {
    if($agentId<=0||$generation<=0||!snmp_collector_token_valid($token))throw new InvalidArgumentException('invalid interface renewal');
    if(!snmp_interface_schema_available($pdo))return['matched'=>false,'status'=>'no_assignment'];
    if($pdo->inTransaction()||!$pdo->beginTransaction())throw new RuntimeException('interface renewal transaction unavailable');
    try{
        $clock=snmp_collector_now($now);$agent=snmp_interface_active_agent_context($pdo,$agentId);
        $tenantId=(int)$agent['tenant_id'];$clientId=(int)$agent['client_id'];$hash=hash('sha256',$token);
        $st=tenant_prepare($pdo,'SELECT id,lease_generation,lease_acquired_at,lease_expires_at FROM network_scan_profiles
            WHERE tenant_id=? AND client_id=? AND lease_owner_agent_id=? AND lease_token_hash=? FOR UPDATE',$tenantId);
        $st->execute([$tenantId,$clientId,$agentId,$hash]);$profile=$st->fetch();
        if(!is_array($profile)){$pdo->rollBack();return['matched'=>false,'status'=>'no_assignment'];}
        $profileId=(int)$profile['id'];
        $run=tenant_prepare($pdo,'SELECT id,device_id,run_status FROM network_interface_runs
            WHERE tenant_id=? AND profile_id=? AND collector_agent_id=? AND lease_generation=? FOR UPDATE',$tenantId);
        $run->execute([$tenantId,$profileId,$agentId,$generation]);$interfaceRun=$run->fetch();
        if(!is_array($interfaceRun)){$pdo->rollBack();return['matched'=>false,'status'=>'no_assignment'];}
        if((int)$profile['lease_generation']!==$generation){$pdo->rollBack();return['matched'=>true,'status'=>'superseded'];}
        $window=$pilotState??snmp_health_pilot_window_load($clock,false);
        $contract=$window===null?null:snmp_health_pilot_window_contract($window,$tenantId,$clientId,$agentId,$profileId,$clock);
        $contractRow=$contract===null?null:snmp_health_pilot_runtime_contract_row($pdo,$tenantId,$clientId,$agentId,$contract);
        $agentSite=($agent['site_id']??null)===null?null:(int)$agent['site_id'];
        $binding=$contract!==null&&$contractRow!==null
            &&snmp_health_pilot_runtime_contract_matches($contract,$contractRow,$agentId,$agentSite)
            &&(int)$contract['device_id']===(int)$interfaceRun['device_id'];
        $allowed=snmp_interfaces_enabled($rawSettings)&&snmp_interface_agent_supported($agent)&&$binding
            &&(string)$interfaceRun['run_status']==='running'
            &&(string)$profile['lease_expires_at']>snmp_collector_db_time($clock)
            &&snmp_interface_window_admits($window,(int)$interfaceRun['device_id'],$clock);
        $expiry=null;
        if($allowed){
            /* Total-lifetime hard cap: measured from the generation's claim, not from this renewal. */
            try{$acquiredAt=new DateTimeImmutable((string)($profile['lease_acquired_at']??''),new DateTimeZone('UTC'));}
            catch(Throwable $e){$acquiredAt=null;}
            $settings=snmp_foundation_settings($rawSettings);
            if(($profile['lease_acquired_at']??null)!==null&&$acquiredAt!==null)
                $expiry=snmp_interface_lease_expiry($window,$clock,$acquiredAt,$settings['collector_lease_sec']);
        }
        if(!$allowed||$expiry===null){
            $at=snmp_collector_db_time($clock);
            $quiet=tenant_prepare($pdo,"UPDATE network_interfaces i
                JOIN network_interface_runs r ON r.tenant_id=i.tenant_id AND r.device_id=i.device_id
                SET i.rate_state='unavailable',i.in_bps=NULL,i.out_bps=NULL,
                    i.updated_at=GREATEST(i.updated_at,?)
                WHERE r.tenant_id=? AND r.id=? AND r.run_status='running'",$tenantId);
            $quiet->execute([$at,$tenantId,(int)$interfaceRun['id']]);
            $cancel=tenant_prepare($pdo,"UPDATE network_interface_runs SET run_status='cancelled',failure_code='',
                    interface_count=0,sys_uptime_ticks=NULL,report_hash='',observed_at=NULL,
                    finished_at=GREATEST(started_at,?)
                WHERE tenant_id=? AND id=? AND run_status='running'",$tenantId);
            $cancel->execute([$at,$tenantId,(int)$interfaceRun['id']]);
            $clear=tenant_prepare($pdo,'UPDATE network_scan_profiles SET lease_owner_agent_id=NULL,lease_token_hash=NULL,
                    lease_acquired_at=NULL,lease_renewed_at=NULL,lease_expires_at=NULL
                WHERE tenant_id=? AND id=? AND lease_owner_agent_id=? AND lease_token_hash=? AND lease_generation=?',$tenantId);
            $clear->execute([$tenantId,$profileId,$agentId,$hash,$generation]);
            if(!$pdo->commit())throw new RuntimeException('interface renewal stop commit failed');
            return['matched'=>true,'status'=>'expired'];
        }
        $at=snmp_collector_db_time($clock);$until=snmp_collector_db_time($expiry);
        $up=tenant_prepare($pdo,'UPDATE network_scan_profiles SET lease_renewed_at=?,lease_expires_at=?
            WHERE tenant_id=? AND id=? AND lease_owner_agent_id=? AND lease_token_hash=? AND lease_generation=?',$tenantId);
        $up->execute([$at,$until,$tenantId,$profileId,$agentId,$hash,$generation]);
        if($up->rowCount()>1)throw new RuntimeException('interface renewal matched multiple leases');
        if(!$pdo->commit())throw new RuntimeException('interface renewal commit failed');
        return['matched'=>true,'status'=>'renewed','expires_at'=>$until];
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw$e;}
}

/** Release is gate-independent so shutdown and directive omission cannot strand a running run. */
function snmp_interface_release(PDO $pdo,int $agentId,string $token,int $generation): array
{
    if($agentId<=0||$generation<=0||!snmp_collector_token_valid($token))throw new InvalidArgumentException('invalid interface release');
    if(!snmp_interface_schema_available($pdo))return['matched'=>false,'status'=>'no_assignment'];
    if($pdo->inTransaction()||!$pdo->beginTransaction())throw new RuntimeException('interface release transaction unavailable');
    try{
        $agent=snmp_collector_agent_context($pdo,$agentId,false);$tenantId=(int)$agent['tenant_id'];$hash=hash('sha256',$token);
        $st=tenant_prepare($pdo,'SELECT id,lease_generation FROM network_scan_profiles
            WHERE tenant_id=? AND lease_owner_agent_id=? AND lease_token_hash=? FOR UPDATE',$tenantId);
        $st->execute([$tenantId,$agentId,$hash]);$profile=$st->fetch();
        if(!is_array($profile)){$pdo->rollBack();return['matched'=>false,'status'=>'no_assignment'];}
        $profileId=(int)$profile['id'];
        $run=tenant_prepare($pdo,'SELECT id FROM network_interface_runs
            WHERE tenant_id=? AND profile_id=? AND collector_agent_id=? AND lease_generation=? FOR UPDATE',$tenantId);
        $run->execute([$tenantId,$profileId,$agentId,$generation]);$runId=(int)($run->fetchColumn()?:0);
        if((int)$profile['lease_generation']!==$generation){$pdo->rollBack();return['matched'=>true,'status'=>'superseded'];}
        if($runId>0){
            $at=snmp_collector_db_time(snmp_collector_now());
            $quiet=tenant_prepare($pdo,"UPDATE network_interfaces i
                JOIN network_interface_runs r ON r.tenant_id=i.tenant_id AND r.device_id=i.device_id
                SET i.rate_state='unavailable',i.in_bps=NULL,i.out_bps=NULL,
                    i.updated_at=GREATEST(i.updated_at,?)
                WHERE r.tenant_id=? AND r.id=? AND r.run_status='running'",$tenantId);
            $quiet->execute([$at,$tenantId,$runId]);
            $cancel=tenant_prepare($pdo,"UPDATE network_interface_runs SET run_status='cancelled',failure_code='',
                    interface_count=0,sys_uptime_ticks=NULL,report_hash='',observed_at=NULL,
                    finished_at=GREATEST(started_at,?)
                WHERE tenant_id=? AND id=? AND run_status='running'",$tenantId);
            $cancel->execute([$at,$tenantId,$runId]);
        }
        $clear=tenant_prepare($pdo,'UPDATE network_scan_profiles SET lease_owner_agent_id=NULL,lease_token_hash=NULL,
                lease_acquired_at=NULL,lease_renewed_at=NULL,lease_expires_at=NULL
            WHERE tenant_id=? AND id=? AND lease_owner_agent_id=? AND lease_token_hash=? AND lease_generation=?',$tenantId);
        $clear->execute([$tenantId,$profileId,$agentId,$hash,$generation]);
        if($clear->rowCount()!==1)throw new RuntimeException('interface release lost lease');
        if(!$pdo->commit())throw new RuntimeException('interface release commit failed');
        return['matched'=>true,'status'=>'released'];
    }catch(Throwable $e){if($pdo->inTransaction())$pdo->rollBack();throw$e;}
}

/**
 * Cancel exact-device work during retirement while retaining its last interface snapshot.
 * Caller must already hold the tenant/device lifecycle transaction.
 */
function snmp_interface_cancel_device_runs(PDO $pdo,int $tenantId,int $deviceId,string $at): int
{
    if(!$pdo->inTransaction()||$tenantId<=0||$deviceId<=0)throw new InvalidArgumentException('invalid interface retirement');
    if(!snmp_interface_lifecycle_schema_present($pdo))return 0;
    $st=tenant_prepare($pdo,"SELECT id,profile_id,collector_agent_id,lease_generation FROM network_interface_runs
        WHERE tenant_id=? AND device_id=? AND run_status='running' ORDER BY id FOR UPDATE",$tenantId);
    $st->execute([$tenantId,$deviceId]);$runs=$st->fetchAll();
    $quiet=tenant_prepare($pdo,"UPDATE network_interfaces SET rate_state='unavailable',in_bps=NULL,out_bps=NULL,
            updated_at=GREATEST(updated_at,?)
        WHERE tenant_id=? AND device_id=?",$tenantId);
    $quiet->execute([$at,$tenantId,$deviceId]);
    $cancel=tenant_prepare($pdo,"UPDATE network_interface_runs SET run_status='cancelled',failure_code='',
            interface_count=0,sys_uptime_ticks=NULL,report_hash='',observed_at=NULL,
            finished_at=GREATEST(started_at,?)
        WHERE tenant_id=? AND device_id=? AND run_status='running'",$tenantId);
    $cancel->execute([$at,$tenantId,$deviceId]);
    foreach(is_array($runs)?$runs:[]as$run){
        $clear=tenant_prepare($pdo,'UPDATE network_scan_profiles SET lease_owner_agent_id=NULL,lease_token_hash=NULL,
                lease_acquired_at=NULL,lease_renewed_at=NULL,lease_expires_at=NULL
            WHERE tenant_id=? AND id=? AND lease_owner_agent_id=? AND lease_generation=?',$tenantId);
        $clear->execute([$tenantId,(int)$run['profile_id'],(int)$run['collector_agent_id'],(int)$run['lease_generation']]);
    }
    return$cancel->rowCount();
}

/**
 * Atomically close one bounded batch of interface runs whose shared profile lease is no longer
 * authoritative. The captured IDs drive both rate invalidation and terminalization so a lease
 * transition between separate statements cannot leave a cancelled attempt displaying Current.
 */
function snmp_interface_close_stale_runs(
    PDO $pdo,int $tenantId,?DateTimeImmutable $now=null,int $limit=1000
): int {
    if($tenantId<=0||$limit<1||$limit>1000)throw new InvalidArgumentException('invalid interface stale-run request');
    if(!snmp_interface_schema_available($pdo))return 0;
    if($pdo->inTransaction()||!$pdo->beginTransaction())throw new RuntimeException('interface stale-run transaction unavailable');
    try{
        $tenant=$pdo->prepare('SELECT status FROM tenants WHERE id=? FOR UPDATE');
        $tenant->execute([$tenantId]);$status=(string)($tenant->fetchColumn()?:'');
        if($status==='')throw new TenantLifecycleInvalid('interface stale-run tenant is unavailable');
        if($status!=='active'){$pdo->rollBack();return 0;}
        $ids=tenant_prepare($pdo,"SELECT r.id FROM network_interface_runs r
            JOIN network_scan_profiles p ON p.tenant_id=r.tenant_id AND p.id=r.profile_id
            WHERE r.tenant_id=? AND p.tenant_id=? AND r.run_status='running'
              AND (p.lease_owner_agent_id IS NULL OR p.lease_generation<>r.lease_generation
                OR p.lease_expires_at IS NULL OR p.lease_expires_at<NOW())
            ORDER BY r.id LIMIT ".$limit." FOR UPDATE",$tenantId);
        $ids->execute([$tenantId,$tenantId]);$staleIds=array_map('intval',$ids->fetchAll(PDO::FETCH_COLUMN));
        if($staleIds===[]){
            if(!$pdo->commit())throw new RuntimeException('interface stale-run empty commit failed');
            return 0;
        }
        $marks=implode(',',array_fill(0,count($staleIds),'?'));
        $at=snmp_collector_db_time(snmp_collector_now($now));
        $quiet=tenant_prepare($pdo,"UPDATE network_interfaces i
            JOIN network_interface_runs r ON r.tenant_id=i.tenant_id AND r.device_id=i.device_id
            SET i.rate_state='unavailable',i.in_bps=NULL,i.out_bps=NULL,
                i.updated_at=GREATEST(i.updated_at,?)
            WHERE r.tenant_id=? AND r.id IN ($marks) AND r.run_status='running'
              AND r.id>i.last_interface_run_id",$tenantId);
        $quiet->execute(array_merge([$at,$tenantId],$staleIds));
        $close=tenant_prepare($pdo,"UPDATE network_interface_runs
            SET run_status='cancelled',failure_code='',interface_count=0,sys_uptime_ticks=NULL,
                report_hash='',observed_at=NULL,finished_at=GREATEST(started_at,?)
            WHERE tenant_id=? AND id IN ($marks) AND run_status='running'",$tenantId);
        $close->execute(array_merge([$at,$tenantId],$staleIds));
        if($close->rowCount()!==count($staleIds))throw new RuntimeException('interface stale-run batch lost ownership');
        if(!$pdo->commit())throw new RuntimeException('interface stale-run commit failed');
        return count($staleIds);
    }catch(Throwable$e){if($pdo->inTransaction())$pdo->rollBack();throw$e;}
}

/**
 * Prune bounded terminal run evidence while preserving both the latest device attempt and every
 * run still named as an interface row's last successful present/counter source.
 */
function snmp_interface_prune_runs(PDO $pdo,int $tenantId,string $cutoff,int $limit=1000): int
{
    if($tenantId<=0||$limit<1||$limit>1000
        ||preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',$cutoff)!==1)
        throw new InvalidArgumentException('invalid interface retention request');
    if(!snmp_interface_schema_available($pdo))return 0;
    $historyGuard=snmp_interface_history_lifecycle_schema_present($pdo)
        ?"AND NOT EXISTS(SELECT 1 FROM network_interface_metric_samples m
            WHERE m.tenant_id=r.tenant_id AND m.interface_run_id=r.id)":'';
    $ids=tenant_prepare($pdo,"SELECT r.id FROM network_interface_runs r
        WHERE r.tenant_id=? AND r.run_status IN ('completed','failed','cancelled')
          AND r.finished_at<?
          AND NOT EXISTS(SELECT 1 FROM network_interfaces i
            WHERE i.tenant_id=r.tenant_id AND i.last_interface_run_id=r.id)
          $historyGuard
          AND EXISTS(SELECT 1 FROM network_interface_runs newer
            WHERE newer.tenant_id=r.tenant_id AND newer.device_id=r.device_id
              AND (newer.scheduled_at>r.scheduled_at
                OR (newer.scheduled_at=r.scheduled_at AND newer.id>r.id)))
        ORDER BY r.finished_at,r.id LIMIT ".$limit,$tenantId);
    $ids->execute([$tenantId,$cutoff]);$expired=array_map('intval',$ids->fetchAll(PDO::FETCH_COLUMN));
    if($expired===[])return 0;$marks=implode(',',array_fill(0,count($expired),'?'));
    $delete=tenant_prepare($pdo,"DELETE FROM network_interface_runs
        WHERE tenant_id=? AND id IN ($marks)",$tenantId);
    $delete->execute(array_merge([$tenantId],$expired));return$delete->rowCount();
}

function snmp_interface_retention_backlog(PDO $pdo,int $tenantId,string $cutoff): bool
{
    if($tenantId<=0||preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',$cutoff)!==1)
        throw new InvalidArgumentException('invalid interface retention request');
    if(!snmp_interface_schema_available($pdo))return false;
    $historyGuard=snmp_interface_history_lifecycle_schema_present($pdo)
        ?"AND NOT EXISTS(SELECT 1 FROM network_interface_metric_samples m
            WHERE m.tenant_id=r.tenant_id AND m.interface_run_id=r.id)":'';
    $st=tenant_prepare($pdo,"SELECT EXISTS(SELECT 1 FROM network_interface_runs r
        WHERE r.tenant_id=? AND r.run_status IN ('completed','failed','cancelled') AND r.finished_at<?
          AND NOT EXISTS(SELECT 1 FROM network_interfaces i
            WHERE i.tenant_id=r.tenant_id AND i.last_interface_run_id=r.id)
          $historyGuard
          AND EXISTS(SELECT 1 FROM network_interface_runs newer
            WHERE newer.tenant_id=r.tenant_id AND newer.device_id=r.device_id
              AND (newer.scheduled_at>r.scheduled_at
                OR (newer.scheduled_at=r.scheduled_at AND newer.id>r.id))) LIMIT 1)",$tenantId);
    $st->execute([$tenantId,$cutoff]);return(int)$st->fetchColumn()===1;
}

/**
 * Tenant/client-scoped latest interface presentation model. No table means a protected update is
 * not installed; partial schema is also unavailable and is never queried.
 * @return array{schema_available:bool,history_schema_available:bool,devices:array<int,array<string,mixed>>}
 */
function snmp_interface_client_snapshot(PDO $pdo,int $tenantId,int $clientId): array
{
    if($tenantId<=0||$clientId<=0)throw new InvalidArgumentException('invalid interface snapshot scope');
    if(!snmp_interface_schema_available($pdo))
        return['schema_available'=>false,'history_schema_available'=>false,'devices'=>[]];
    $historyAvailable=snmp_interface_history_schema_available($pdo);
    $runs=tenant_prepare($pdo,"SELECT r.id AS run_id,r.device_id,r.run_status,r.failure_code,r.interface_count,
            r.sys_uptime_ticks,r.observed_at,r.finished_at
        FROM network_interface_runs r
        JOIN network_devices d ON d.tenant_id=r.tenant_id AND d.id=r.device_id
        WHERE r.tenant_id=? AND d.tenant_id=? AND d.client_id=?
          AND r.id=(SELECT r2.id FROM network_interface_runs r2
            WHERE r2.tenant_id=r.tenant_id AND r2.device_id=r.device_id
            ORDER BY r2.scheduled_at DESC,r2.id DESC LIMIT 1)
        ORDER BY r.device_id",$tenantId);
    $runs->execute([$tenantId,$tenantId,$clientId]);$devices=[];
    foreach($runs->fetchAll()as$row){$deviceId=(int)$row['device_id'];$devices[$deviceId]=[
        'device_id'=>$deviceId,'history_schema_available'=>$historyAvailable,
        'run_id'=>(int)$row['run_id'],'run_status'=>(string)$row['run_status'],
        'failure_code'=>(string)$row['failure_code'],'interface_count'=>(int)$row['interface_count'],
        'sys_uptime_ticks'=>$row['sys_uptime_ticks']===null?null:(int)$row['sys_uptime_ticks'],
        'observed_at'=>$row['observed_at'],'finished_at'=>$row['finished_at'],'interfaces'=>[],
    ];}
    $rows=tenant_prepare($pdo,"SELECT i.device_id,i.if_index,i.last_interface_run_id,
            i.if_name,i.if_descr,i.if_alias,i.if_type,
            i.admin_status,i.oper_status,i.high_speed_mbps,i.mac_address,i.in_octets,i.out_octets,
            i.counter_discontinuity_ticks,i.sys_uptime_ticks,i.counter_observed_at,
            i.rate_state,i.in_bps,i.out_bps,i.is_present,
            i.missing_since,i.last_seen_at,i.updated_at
        FROM network_interfaces i JOIN network_devices d ON d.tenant_id=i.tenant_id AND d.id=i.device_id
        WHERE i.tenant_id=? AND d.tenant_id=? AND d.client_id=?
        ORDER BY i.device_id,i.is_present DESC,i.if_index",$tenantId);
    $rows->execute([$tenantId,$tenantId,$clientId]);
    $metricRows=[];
    if($historyAvailable){
        $metrics=tenant_prepare($pdo,"SELECT s.device_id,s.if_index,s.interface_run_id,
                s.in_discards,s.in_errors,s.out_discards,s.out_errors,s.reliability_state,
                s.in_discards_per_sec,s.in_errors_per_sec,s.out_discards_per_sec,s.out_errors_per_sec
            FROM network_interface_metric_samples s
            JOIN network_interfaces i ON i.tenant_id=s.tenant_id AND i.device_id=s.device_id
              AND i.if_index=s.if_index AND i.last_interface_run_id=s.interface_run_id
            JOIN network_devices d ON d.tenant_id=s.tenant_id AND d.id=s.device_id
            WHERE s.tenant_id=? AND d.tenant_id=? AND d.client_id=?
            ORDER BY s.device_id,s.if_index",$tenantId);
        $metrics->execute([$tenantId,$tenantId,$clientId]);
        foreach($metrics->fetchAll()as$metric){
            $metricDevice=(int)$metric['device_id'];$metricIndex=(int)$metric['if_index'];
            $metricRows[$metricDevice][$metricIndex]=$metric;
        }
    }
    foreach($rows->fetchAll()as$row){$deviceId=(int)$row['device_id'];if(!isset($devices[$deviceId]))continue;
        foreach(['device_id','if_index','last_interface_run_id','if_type','sys_uptime_ticks','is_present']as$key)
            $row[$key]=(int)$row[$key];
        $row['high_speed_mbps']=$row['high_speed_mbps']===null?null:(int)$row['high_speed_mbps'];
        $row['counter_discontinuity_ticks']=$row['counter_discontinuity_ticks']===null
            ?null:(int)$row['counter_discontinuity_ticks'];
        $metric=$metricRows[$deviceId][$row['if_index']]??null;
        $metricCurrent=is_array($metric)&&$row['is_present']===1
            &&$devices[$deviceId]['run_status']==='completed'
            &&$devices[$deviceId]['run_id']===(int)$metric['interface_run_id'];
        foreach(['in_discards','in_errors','out_discards','out_errors']as$key)
            $row[$key]=$metricCurrent&&$metric[$key]!==null?(int)$metric[$key]:null;
        $row['reliability_state']=$metricCurrent?(string)$metric['reliability_state']:'unavailable';
        foreach(['in_discards_per_sec','in_errors_per_sec','out_discards_per_sec','out_errors_per_sec']as$key)
            $row[$key]=$metricCurrent?$metric[$key]:null;
        $devices[$deviceId]['interfaces'][]=$row;}
    return['schema_available'=>true,'history_schema_available'=>$historyAvailable,'devices'=>$devices];
}
