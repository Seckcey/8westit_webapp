<?php
/**
 * Milepost Phase 7.3 collector assignment and lease contract.
 *
 * This is the server-side coordination boundary used by the authenticated SNMP collector endpoint.
 * It does not decrypt or return an SNMP secret itself and never opens a network socket. Callers may
 * use it only after bearer authentication has produced the exact agents.id passed here.
 * Tenant/client/site identifiers are derived from that row, never trusted from a request.
 */
declare(strict_types=1);
require_once __DIR__ . '/snmp_foundation.php';
require_once __DIR__ . '/tenancy.php';
require_once __DIR__ . '/capabilities.php';

const MP_SNMP_COLLECTOR_CAPABILITY = 'snmp_collector';
const MP_SNMP_COLLECTOR_MIN_VERSION = '1.17.0';
const MP_SNMP_HEALTH_MIN_VERSION = '1.18.0';

function snmp_collector_agent_version_supported(array $agent):bool
{
    $version=trim((string)($agent['agent_version']??''));
    return preg_match('/^\d+(?:\.\d+){2,3}$/D',$version)===1
        && version_compare($version,MP_SNMP_COLLECTOR_MIN_VERSION,'>=');
}

/** @return array{discovery_enabled:bool,polling_enabled:bool,allow_v2c:bool,max_profile_hosts:int,collector_lease_sec:int,collector_stale_after_sec:int} */
function snmp_collector_settings(?array $raw = null): array
{
    return snmp_foundation_settings($raw);
}

function snmp_collector_now(?DateTimeImmutable $now = null): DateTimeImmutable
{
    return ($now ?? new DateTimeImmutable('now', new DateTimeZone('UTC')))
        ->setTimezone(new DateTimeZone('UTC'));
}

function snmp_collector_db_time(DateTimeImmutable $time): string
{
    return $time->format('Y-m-d H:i:s');
}

/** 32 random bytes, base64url without padding (43 ASCII characters). */
function snmp_collector_token_issue(): string
{
    return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
}

function snmp_collector_token_valid(string $token): bool
{
    return preg_match('/^[A-Za-z0-9_-]{43}$/D', $token) === 1;
}

/** Primary wins; then lower configured priority; then lower immutable agent id. */
function snmp_collector_candidate_compare(array $a, array $b): int
{
    $ar = (($a['collector_role'] ?? '') === 'primary') ? 0 : 1;
    $br = (($b['collector_role'] ?? '') === 'primary') ? 0 : 1;
    return ($ar <=> $br)
        ?: ((int)($a['priority_rank'] ?? PHP_INT_MAX) <=> (int)($b['priority_rank'] ?? PHP_INT_MAX))
        ?: ((int)($a['agent_id'] ?? PHP_INT_MAX) <=> (int)($b['agent_id'] ?? PHP_INT_MAX));
}

/**
 * @param list<array<string,mixed>> $rows
 * @return list<array<string,mixed>> fresh Windows agents that explicitly advertised the capability
 */
function snmp_collector_eligible_candidates(array $rows, DateTimeImmutable $freshAfter): array
{
    $out = [];
    foreach ($rows as $row) {
        $seen = (string)($row['last_seen_at'] ?? '');
        if ($seen === '' || $seen < snmp_collector_db_time($freshAfter)) continue;
        if ((int)($row['is_archived'] ?? 1) !== 0) continue;
        if (mp_agent_platform($row) !== 'windows') continue;
        if (!mp_agent_has_capability($row, MP_SNMP_COLLECTOR_CAPABILITY)) continue;
        if (!snmp_collector_agent_version_supported($row)) continue;
        $out[] = $row;
    }
    usort($out, 'snmp_collector_candidate_compare');
    return $out;
}

/** @return array<string,mixed> exact authenticated agent ownership context, locked for the lease transaction */
function snmp_collector_agent_context(PDO $pdo, int $authenticatedAgentId, bool $requireActiveTenant = true): array
{
    if ($authenticatedAgentId <= 0) throw new InvalidArgumentException('invalid authenticated agent');
    /* Resolve tentatively, then take the same tenant-first lock order as lifecycle transitions and
       re-read the agent under that owner. A concurrent reclaim can only win before this lock (and the
       re-read refuses) or after this transaction commits; it cannot cross the lease write. */
    $resolve=$pdo->prepare('SELECT tenant_id FROM agents WHERE id = ?');
    $resolve->execute([$authenticatedAgentId]);
    $tenantId=(int)($resolve->fetchColumn() ?: 0);
    if ($tenantId<=0) throw new RuntimeException('collector agent is unavailable');
    $tenant=$pdo->prepare('SELECT status FROM tenants WHERE id = ? FOR UPDATE');
    $tenant->execute([$tenantId]);
    $tenantStatus=(string)($tenant->fetchColumn() ?: '');
    if ($tenantStatus==='' || ($requireActiveTenant && $tenantStatus!=='active')) {
        throw new RuntimeException('collector tenant is not active');
    }
    $st=$pdo->prepare(
        'SELECT id, tenant_id, client_id, site_id, is_archived, os_name, agent_version, last_seen_at, capabilities_json
           FROM agents WHERE id = ? AND tenant_id = ? FOR UPDATE'
    );
    $st->execute([$authenticatedAgentId,$tenantId]); $row=$st->fetch();
    if (!is_array($row) || (int)($row['is_archived'] ?? 1) !== 0
        || (int)($row['tenant_id'] ?? 0) <= 0 || (int)($row['client_id'] ?? 0) <= 0) {
        throw new RuntimeException('collector agent is unavailable');
    }
    $row['tenant_status']=$tenantStatus;
    return $row;
}

/** @return list<array<string,mixed>> */
function snmp_collector_profile_candidates(PDO $pdo, int $tenantId, int $profileId): array
{
    $st = tenant_prepare($pdo,
            "SELECT nc.agent_id, nc.collector_role, nc.priority_rank,
                a.is_archived, a.os_name, a.agent_version, a.last_seen_at, a.capabilities_json
           FROM network_collectors nc
           JOIN agents a ON a.id = nc.agent_id AND a.tenant_id = ?
          WHERE nc.tenant_id = ? AND nc.profile_id = ? AND nc.is_enabled = 1
          ORDER BY nc.agent_id
          FOR UPDATE",
        $tenantId
    );
    $st->execute([$tenantId, $tenantId, $profileId]);
    $rows = $st->fetchAll();
    return is_array($rows) ? $rows : [];
}

/** Pure bounded retry schedule for consecutive failed/cancelled discovery attempts. */
function snmp_collector_retry_backoff_minutes(int $consecutiveFailures): int
{
    if ($consecutiveFailures <= 1) return 1;
    if ($consecutiveFailures === 2) return 5;
    return 15;
}

/** Health polling has a stricter agent contract than identity discovery. */
function snmp_collector_health_candidates(array $rows,DateTimeImmutable $freshAfter):array
{
    $eligible=snmp_collector_eligible_candidates($rows,$freshAfter);
    $eligible=array_values(array_filter($eligible,static function(array$row):bool{
        $version=trim((string)($row['agent_version']??''));
        return preg_match('/^\d+(?:\.\d+){2,3}$/D',$version)===1
            &&version_compare($version,MP_SNMP_HEALTH_MIN_VERSION,'>=');
    }));
    usort($eligible,'snmp_collector_candidate_compare');
    return$eligible;
}

/** The health migration is additive and can legitimately precede or follow a mixed-host deploy. */
function snmp_collector_health_runs_available(PDO $pdo):bool
{
    $st=$pdo->prepare("SELECT 1 FROM information_schema.tables
        WHERE table_schema=DATABASE() AND table_name='network_poll_runs' LIMIT 1");
    $st->execute();
    return $st->fetchColumn()!==false;
}

/** Mixed-deploy probe used only by the gate-independent generic emergency release path. */
function snmp_collector_interface_runs_available(PDO $pdo):bool
{
    $st=$pdo->prepare("SELECT 1 FROM information_schema.tables
        WHERE table_schema=DATABASE() AND table_name='network_interface_runs' LIMIT 1");
    $st->execute();
    return $st->fetchColumn()!==false;
}

/** Latest interface rows may be absent during a protected prefix-recovery deployment. */
function snmp_collector_interface_state_available(PDO $pdo):bool
{
    $st=$pdo->prepare("SELECT 1 FROM information_schema.tables
        WHERE table_schema=DATABASE() AND table_name='network_interfaces' LIMIT 1");
    $st->execute();
    return $st->fetchColumn()!==false;
}

/** Mixed-deploy probe for the additive LLDP run family. */
function snmp_collector_lldp_runs_available(PDO $pdo):bool
{
    $st=$pdo->prepare("SELECT 1 FROM information_schema.tables
        WHERE table_schema=DATABASE() AND table_name='network_lldp_runs' LIMIT 1");
    $st->execute();
    return $st->fetchColumn()!==false;
}

/**
 * Before a shared profile advances to another operation generation, retire every queued/running
 * operation stranded behind its ownerless/expired lease. The caller already holds the exact
 * tenant/profile row lock. Additive run families are probed independently for code-first and
 * partial-prefix deploys; interface rates are quieted before their running evidence is cancelled
 * so the device join remains exact.
 *
 * @return array{discovery_runs_cancelled:int,health_runs_cancelled:int,
 *     interface_rates_quieted:int,interface_runs_cancelled:int,lldp_runs_cancelled:int}
 */
function snmp_collector_reclaim_profile_work(
    PDO $pdo,int $tenantId,int $profileId,DateTimeImmutable $clock
):array {
    if($tenantId<=0||$profileId<=0)throw new InvalidArgumentException('invalid profile reclaim scope');
    if(!$pdo->inTransaction())throw new RuntimeException('profile reclaim requires the locked claim transaction');
    $counts=['discovery_runs_cancelled'=>0,'health_runs_cancelled'=>0,
        'interface_rates_quieted'=>0,'interface_runs_cancelled'=>0,'lldp_runs_cancelled'=>0];
    $at=snmp_collector_db_time(snmp_collector_now($clock));
    $cancelDiscovery=tenant_prepare($pdo,"UPDATE network_scan_runs
        SET run_status='cancelled',failure_code='lease_released',hosts_attempted=0,hosts_reachable=0,
            devices_identified=0,is_truncated=0,
            finished_at=GREATEST(COALESCE(started_at,queued_at),?)
        WHERE tenant_id=? AND profile_id=? AND run_status IN ('queued','running')",$tenantId);
    $cancelDiscovery->execute([$at,$tenantId,$profileId]);
    $counts['discovery_runs_cancelled']=$cancelDiscovery->rowCount();
    if(snmp_collector_health_runs_available($pdo)){
        $cancelHealth=tenant_prepare($pdo,"UPDATE network_poll_runs
            SET run_status='cancelled',failure_code='',targets_attempted=0,targets_reachable=0,
                targets_failed=0,is_truncated=0,
                finished_at=GREATEST(COALESCE(started_at,scheduled_at),?)
            WHERE tenant_id=? AND profile_id=? AND run_status IN ('queued','running')",$tenantId);
        $cancelHealth->execute([$at,$tenantId,$profileId]);
        $counts['health_runs_cancelled']=$cancelHealth->rowCount();
    }
    if(snmp_collector_interface_runs_available($pdo)){
        if(snmp_collector_interface_state_available($pdo)){
            $quiet=tenant_prepare($pdo,"UPDATE network_interfaces i
                JOIN network_interface_runs r ON r.tenant_id=i.tenant_id AND r.device_id=i.device_id
                SET i.rate_state='unavailable',i.in_bps=NULL,i.out_bps=NULL,
                    i.updated_at=GREATEST(i.updated_at,?)
                WHERE r.tenant_id=? AND r.profile_id=? AND r.run_status='running'
                  AND r.id>i.last_interface_run_id",$tenantId);
            $quiet->execute([$at,$tenantId,$profileId]);
            $counts['interface_rates_quieted']=$quiet->rowCount();
        }
        $cancelInterfaces=tenant_prepare($pdo,"UPDATE network_interface_runs
            SET run_status='cancelled',failure_code='',interface_count=0,sys_uptime_ticks=NULL,
                report_hash='',observed_at=NULL,finished_at=GREATEST(started_at,?)
            WHERE tenant_id=? AND profile_id=? AND run_status='running'",$tenantId);
        $cancelInterfaces->execute([$at,$tenantId,$profileId]);
        $counts['interface_runs_cancelled']=$cancelInterfaces->rowCount();
    }
    if(snmp_collector_lldp_runs_available($pdo)){
        $cancelLldp=tenant_prepare($pdo,"UPDATE network_lldp_runs
            SET run_status='cancelled',failure_code='',neighbor_count=0,sys_uptime_ticks=NULL,
                remote_table_change_ticks=NULL,local_chassis_subtype=NULL,local_chassis_id_hex='',
                report_hash='',observed_at=NULL,finished_at=GREATEST(started_at,?)
            WHERE tenant_id=? AND profile_id=? AND run_status='running'",$tenantId);
        $cancelLldp->execute([$at,$tenantId,$profileId]);
        $counts['lldp_runs_cancelled']=$cancelLldp->rowCount();
    }
    return$counts;
}

/** All five tables are required before heartbeat or claim may advertise recurring health work. */
function snmp_collector_health_schema_available(PDO $pdo):bool
{
    $st=$pdo->prepare("SELECT COUNT(DISTINCT table_name) FROM information_schema.tables
        WHERE table_schema=DATABASE() AND table_name IN (
            'network_poll_runs','network_poll_run_targets','network_device_poll_state',
            'network_device_metric_samples','network_device_metric_rollups'
        )");
    $st->execute();
    return (int)$st->fetchColumn()===5;
}

/** Identify a health operation from its persisted fenced run, never from caller-supplied mode. */
function snmp_collector_active_health_generation(
    PDO $pdo,int $tenantId,int $profileId,int $agentId,int $generation
):bool {
    if(!snmp_collector_health_runs_available($pdo))return false;
    $st=tenant_prepare($pdo,"SELECT 1 FROM network_poll_runs
        WHERE tenant_id=? AND profile_id=? AND collector_agent_id=? AND lease_generation=?
          AND run_status IN ('queued','running') LIMIT 1",$tenantId);
    $st->execute([$tenantId,$profileId,$agentId,$generation]);
    return $st->fetchColumn()!==false;
}

/**
 * A terminal discovery run suppresses another claim until its applicable delay is due.
 * Completed/partial runs use the configured discovery cadence. Consecutive failed/cancelled
 * attempts use a short 1/5/15-minute retry schedule so a broken target cannot hot-loop claims.
 */
function snmp_collector_profile_due(PDO $pdo,int $tenantId,int $profileId,int $intervalMinutes,DateTimeImmutable $now):bool
{
    $st=tenant_prepare($pdo,"SELECT id, run_status, COALESCE(finished_at,queued_at) AS terminal_at
        FROM network_scan_runs
        WHERE tenant_id=? AND profile_id=?
          AND run_status IN ('completed','partial','failed','cancelled')
        ORDER BY COALESCE(finished_at,queued_at) DESC, id DESC
        LIMIT 3",$tenantId);
    $st->execute([$tenantId,$profileId]);
    $runs=$st->fetchAll();
    if(!is_array($runs)||$runs===[])return true;
    $latest=$runs[0];
    try{$lastAt=new DateTimeImmutable((string)$latest['terminal_at'],new DateTimeZone('UTC'));}
    catch(Throwable$e){return false;}

    $status=(string)$latest['run_status'];
    if($status==='completed'||$status==='partial'){
        $delayMinutes=max(5,min(10080,$intervalMinutes));
    }else{
        $consecutiveFailures=0;
        foreach($runs as $run){
            $runStatus=(string)($run['run_status']??'');
            if($runStatus==='completed'||$runStatus==='partial')break;
            $consecutiveFailures++;
        }
        $delayMinutes=snmp_collector_retry_backoff_minutes($consecutiveFailures);
    }
    return $lastAt->modify('+'.$delayMinutes.' minutes')<=$now;
}

/** A discovery generation may hold its lease for at most this long from its claim, however often it renews. */
const MP_SNMP_DISCOVERY_MAX_LEASE_SEC = 180;
/** A scan is offered only when no health poll on the same collector falls due within this window. */
const MP_SNMP_DISCOVERY_HEALTH_CLEARANCE_SEC = MP_SNMP_DISCOVERY_MAX_LEASE_SEC;

/**
 * Beside health a scanned profile needs a valid recorded consent; loaded only on that path. A consent
 * seen to have lapsed is remembered and made permanent once this claim's transaction has ended.
 */
function snmp_collector_discovery_consent_valid(PDO $pdo,int $tenantId,int $clientId,int $profileId):bool
{
    require_once __DIR__.'/snmp_discovery_consent.php';
    $state=snmp_discovery_consent_state($pdo,$tenantId,$clientId,$profileId);
    if($state['lapse']!==null)$GLOBALS['MP_SNMP_DISCOVERY_LAPSES']["$tenantId:$clientId:$profileId"]=[$tenantId,$clientId,$profileId];
    return $state['valid'];
}

/** After the claim or renewal transaction: mark every lapse it saw as permanent. Never fails the caller. */
function snmp_collector_discovery_lapses_flush(PDO $pdo):void
{
    $seen=$GLOBALS['MP_SNMP_DISCOVERY_LAPSES']??[];$GLOBALS['MP_SNMP_DISCOVERY_LAPSES']=[];
    if($seen===[]||$pdo->inTransaction())return;
    foreach($seen as[$tenantId,$clientId,$profileId]){
        try{snmp_discovery_consent_lapse($pdo,$tenantId,$clientId,$profileId);}
        catch(Throwable$e){error_log('[milepost] snmp discovery consent lapse not recorded: profile='.$profileId.' '.get_class($e));}
    }
}

/**
 * Beside health (and everywhere at runtime) a profile may be scanned only while health has never
 * used it and it holds a valid recorded consent: the per-client scan admission. Loaded only on
 * that path. A lapse it sees is made permanent once the caller's transaction has ended.
 */
function snmp_collector_discovery_profile_admitted(PDO $pdo,int $tenantId,int $clientId,int $profileId):bool
{
    require_once __DIR__.'/snmp_discovery_consent.php';
    if(snmp_discovery_profile_is_health($pdo,$tenantId,$profileId))return false;
    return snmp_collector_discovery_consent_valid($pdo,$tenantId,$clientId,$profileId);
}

/**
 * Which profiles a discovery claim may take at runtime. Every runtime scope is consent-restricted:
 * a profile is taken only with a valid per-client scan admission (its consent row), never because
 * a file names it, and never when health has used it.
 * - Stop marker present: nothing, for every client.
 * - A health state file that request paths refuse (unreadable, malformed, expired) or a finite
 *   pilot: nothing, for every client (fail closed; the gate closes too).
 * - No health state file, or an ongoing admission: any consent-admitted profile. Health goes first
 *   for every collector of the admitted client (not only the collector the admission names): its
 *   targets' devices are the clearance list, the admission's collector is a busy-check agent, and
 *   its target profiles are never scanned.
 * @return array{restricted:bool,any_consented:bool,profile_ids:list<int>,health_profile_ids:list<int>,health_device_ids:list<int>,health_agent_ids:list<int>}
 */
function snmp_discovery_scope_runtime(int $tenantId,int $clientId,int $agentId):array
{
    require_once __DIR__.'/snmp_health_pilot_stop.php';
    require_once __DIR__.'/snmp_health_pilot.php';
    $none=snmp_discovery_scope_none();
    if(snmp_health_pilot_stop_marker_present())return$none;
    if(!snmp_health_pilot_state_exists())return snmp_discovery_scope_consented([],[]);
    $window=snmp_health_pilot_window_load();
    if($window===null||$window['kind']!==MP_SNMP_HEALTH_MONITORING_KIND)return$none;
    if($window['tenant_id']!==$tenantId)return snmp_discovery_scope_consented([],[]);
    $profiles=array_values(array_unique(array_map(static fn(array$target):int=>$target['profile_id'],$window['targets'])));
    /* A second collector of the admitted client could reach the same devices: the clearance and the
       admission collector's busy check apply to every collector of that client. */
    if($window['client_id']!==$clientId)return snmp_discovery_scope_consented($profiles,[]);
    $devices=array_values(array_unique(array_map(static fn(array$target):int=>$target['device_id'],$window['targets'])));
    $agents=$window['agent_id']===$agentId?[]:[$window['agent_id']];
    return snmp_discovery_scope_consented($profiles,$devices,$agents);
}

function snmp_discovery_scope_none():array
{
    return['restricted'=>true,'any_consented'=>false,'profile_ids'=>[],'health_profile_ids'=>[],'health_device_ids'=>[],'health_agent_ids'=>[]];
}

function snmp_discovery_scope_unrestricted():array
{
    return['restricted'=>false,'any_consented'=>false,'profile_ids'=>[],'health_profile_ids'=>[],'health_device_ids'=>[],'health_agent_ids'=>[]];
}

/**
 * Any consent-admitted profile, never the listed health profiles, with health first for the listed
 * devices and while any listed agent (the admission's collector) holds a live lease.
 */
function snmp_discovery_scope_consented(array $healthProfileIds,array $healthDeviceIds,array $healthAgentIds=[]):array
{
    return['restricted'=>true,'any_consented'=>true,'profile_ids'=>[],
        'health_profile_ids'=>array_values($healthProfileIds),'health_device_ids'=>array_values($healthDeviceIds),
        'health_agent_ids'=>array_values($healthAgentIds)];
}

/** @return array{restricted:bool,any_consented:bool,profile_ids:list<int>,health_profile_ids:list<int>,health_device_ids:list<int>,health_agent_ids:list<int>}|null */
function snmp_discovery_scope_sanitize($scope):?array
{
    if(!is_array($scope)||!is_bool($scope['restricted']??null))return null;
    $any=$scope['any_consented']??false;if(!is_bool($any))return null;
    $lists=[];
    foreach(['profile_ids','health_profile_ids','health_device_ids','health_agent_ids']as$key){
        $ids=$key==='health_agent_ids'?($scope[$key]??[]):($scope[$key]??null);if(!is_array($ids)||!array_is_list($ids))return null;
        foreach($ids as$id)if(!is_int($id)||$id<=0)return null;
        $lists[$key]=$ids;
    }
    if(array_intersect($lists['profile_ids'],$lists['health_profile_ids'])!==[])return null;
    /* A consent scope never names profiles, and is always restricted. */
    if($any&&(!$scope['restricted']||$lists['profile_ids']!==[]))return null;
    if(!$any&&$scope['restricted']&&($lists['health_profile_ids']===[])!==($lists['health_device_ids']===[]))return null;
    return['restricted'=>$scope['restricted'],'any_consented'=>$any,'profile_ids'=>$lists['profile_ids'],
        'health_profile_ids'=>$lists['health_profile_ids'],'health_device_ids'=>$lists['health_device_ids'],
        'health_agent_ids'=>$lists['health_agent_ids']];
}

/** Explicit scope wins; runtime config resolves the admission; hermetic settings stay unrestricted. */
function snmp_discovery_scope_resolve(?array $scope,?array $rawSettings,int $tenantId,int $clientId,int $agentId):array
{
    if($scope!==null)return snmp_discovery_scope_sanitize($scope)??snmp_discovery_scope_none();
    if($rawSettings!==null)return snmp_discovery_scope_unrestricted();
    return snmp_discovery_scope_runtime($tenantId,$clientId,$agentId);
}

/**
 * Health goes first. The agent runs one SNMP operation at a time, so a scan is refused while the
 * scanning collector, or the admission's own collector ($otherAgentIds, for another collector of
 * the admitted client), holds any live lease (health, port listing, link mapping or a scan: the
 * database's record of work in progress), or while any ADMITTED health device of that client has
 * no health state yet, has never been polled, or falls due before the clearance window ends. Which
 * devices and agents those are comes from the admission, never a fixed agent. Both reads are
 * locking reads, so a lease or poll result that commits while this claim waits is seen, never a
 * stale snapshot. Only admitted devices count: a dropped device's leftover state never blocks scans.
 */
function snmp_discovery_health_clear(PDO $pdo,int $tenantId,int $agentId,array $healthDeviceIds,DateTimeImmutable $clock,array $otherAgentIds=[]):bool
{
    $now=snmp_collector_db_time($clock);
    $agents=array_values(array_unique(array_merge([$agentId],array_map('intval',$otherAgentIds))));
    $agentMarks=implode(',',array_fill(0,count($agents),'?'));
    $busy=tenant_prepare($pdo,"SELECT p.id FROM network_scan_profiles p
        WHERE p.tenant_id=? AND p.lease_owner_agent_id IN ($agentMarks) AND p.lease_expires_at>? ORDER BY p.id FOR UPDATE",$tenantId);
    $busy->execute(array_merge([$tenantId],$agents,[$now]));if($busy->fetchAll()!==[])return false;
    $devices=array_values(array_unique($healthDeviceIds));if($devices===[])return true;
    if(!snmp_collector_health_runs_available($pdo))return false;
    $until=snmp_collector_db_time($clock->modify('+'.MP_SNMP_DISCOVERY_HEALTH_CLEARANCE_SEC.' seconds'));
    $marks=implode(',',array_fill(0,count($devices),'?'));
    $states=tenant_prepare($pdo,"SELECT s.device_id,s.next_poll_at FROM network_device_poll_state s
        WHERE s.tenant_id=? AND s.device_id IN ($marks) ORDER BY s.device_id FOR SHARE",$tenantId);
    $states->execute(array_merge([$tenantId],$devices));
    $clear=[];
    foreach($states->fetchAll()as$row){
        $next=$row['next_poll_at']??null;
        if(is_string($next)&&$next!==''&&$next>=$until)$clear[(int)$row['device_id']]=true;
    }
    foreach($devices as$id)if(!isset($clear[$id]))return false;
    return true;
}

/** Beside health a scan runs gently: these limits go to the agent in the lease (1.26.24 honours them). */
const MP_SNMP_DISCOVERY_LIMITS = ['max_concurrency'=>8,'timeout_ms'=>1500,'retries'=>1,'deadline_sec'=>150];
/** Beside health each range is at most a /22 (1024 addresses). */
const MP_SNMP_DISCOVERY_MAX_RANGE_HOSTS = 1024;
/**
 * A profile is scanned at most once an hour. A client is scanned at most MP_SNMP_DISCOVERY_DAILY_RUNS
 * times a UTC day, and a tenant (all its clients together) at most MP_SNMP_DISCOVERY_TENANT_DAILY_RUNS.
 */
const MP_SNMP_DISCOVERY_MIN_INTERVAL_MIN = 60;
const MP_SNMP_DISCOVERY_DAILY_RUNS = 24;
const MP_SNMP_DISCOVERY_TENANT_DAILY_RUNS = 96;

/**
 * The collector computer's own IPv4 addresses: its reported local_ip and the address other agents'
 * LAN scans saw for it (newest first, last 7 days). Scans beside health stay on the collector's
 * own network: a range must contain one of these.
 * @return list<string>
 */
function snmp_discovery_collector_addresses(PDO $pdo,int $tenantId,int $clientId,int $agentId):array
{
    /* agents carries tenant_id but is not on the seam's list, so this is a direct prepared read with the predicate. */
    $own=$pdo->prepare('SELECT a.local_ip FROM agents a WHERE a.id=? AND a.tenant_id=? AND a.client_id=?');
    $own->execute([$agentId,$tenantId,$clientId]);$ips=[];
    $local=(string)($own->fetchColumn()?:'');if(filter_var($local,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)!==false)$ips[]=$local;
    $has=$pdo->prepare("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='lan_nodes' LIMIT 1");
    $has->execute();
    if($has->fetchColumn()!==false){
        $seen=$pdo->prepare('SELECT ln.ip FROM lan_nodes ln JOIN agents a ON a.id=ln.matched_agent_id
            WHERE a.id=? AND a.tenant_id=? AND ln.client_id=? AND ln.last_seen_at>=UTC_TIMESTAMP()-INTERVAL 7 DAY
            ORDER BY ln.last_seen_at DESC LIMIT 4');
        $seen->execute([$agentId,$tenantId,$clientId]);
        foreach($seen->fetchAll(PDO::FETCH_COLUMN)as$ip)if(filter_var((string)$ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)!==false)$ips[]=(string)$ip;
    }
    return array_values(array_unique($ips));
}

/** Every range is at most a /22 and contains one of the collector's own addresses. */
function snmp_discovery_ranges_allowed(array $cidrs,array $collectorIps):bool
{
    if($cidrs===[]||$collectorIps===[])return false;
    foreach($cidrs as$cidr){
        if(!preg_match('/^(\d+\.\d+\.\d+\.\d+)\/(\d+)$/D',(string)$cidr,$m))return false;
        $prefix=(int)$m[2];$size=2**(32-$prefix);if($size>MP_SNMP_DISCOVERY_MAX_RANGE_HOSTS)return false;
        $start=ip2long($m[1]);if($start===false)return false;$inside=false;
        foreach($collectorIps as$ip){$n=ip2long($ip);if($n!==false&&$n>=$start&&$n<$start+$size){$inside=true;break;}}
        if(!$inside)return false;
    }
    return true;
}

/** Only this collector build honours the lease `limits`, so a scan beside health needs it. */
const MP_SNMP_DISCOVERY_MIN_AGENT_VERSION = '1.26.24';

/**
 * Scans counted against the tenant's (or, with $clientId, that client's) UTC day: runs started since
 * midnight, plus scans already claimed today whose run does not exist yet (a live lease on a
 * non-health profile with no running scan run). Locking reads under the tenant row lock every claim
 * takes, so collectors that claim one after another all see each other and the caps hold.
 */
function snmp_discovery_runs_today(PDO $pdo,int $tenantId,DateTimeImmutable $clock,?int $clientId=null):int
{
    $midnight=snmp_collector_db_time($clock->setTime(0,0,0));$now=snmp_collector_db_time($clock);
    $runClient=$clientId===null?'':' AND EXISTS(SELECT 1 FROM network_scan_profiles cp WHERE cp.tenant_id=? AND cp.id=r.profile_id AND cp.client_id=?)';
    $st=tenant_prepare($pdo,"SELECT r.id FROM network_scan_runs r WHERE r.tenant_id=? AND r.queued_at>=?$runClient FOR SHARE",$tenantId);
    $st->execute($clientId===null?[$tenantId,$midnight]:[$tenantId,$midnight,$tenantId,$clientId]);$runs=count($st->fetchAll());
    $healthExclusion=snmp_collector_health_runs_available($pdo)
        ?' AND NOT EXISTS(SELECT 1 FROM network_poll_runs h WHERE h.tenant_id=? AND h.profile_id=p.id)':'';
    $profileClient=$clientId===null?'':' AND p.client_id=?';
    $pending=tenant_prepare($pdo,"SELECT p.id FROM network_scan_profiles p
        WHERE p.tenant_id=?$profileClient AND p.lease_owner_agent_id IS NOT NULL AND p.lease_expires_at>? AND p.lease_acquired_at>=?
          AND NOT EXISTS(SELECT 1 FROM network_scan_runs x WHERE x.tenant_id=? AND x.profile_id=p.id AND x.run_status='running')
          $healthExclusion FOR SHARE",$tenantId);
    $params=[$tenantId];if($clientId!==null)$params[]=$clientId;
    array_push($params,$now,$midnight,$tenantId);if($healthExclusion!=='')$params[]=$tenantId;
    $pending->execute($params);
    return$runs+count($pending->fetchAll());
}

/** True while the client and its tenant both have scans left today. */
function snmp_discovery_daily_room(PDO $pdo,int $tenantId,int $clientId,DateTimeImmutable $clock):bool
{
    return snmp_discovery_runs_today($pdo,$tenantId,$clock)<MP_SNMP_DISCOVERY_TENANT_DAILY_RUNS
        &&snmp_discovery_runs_today($pdo,$tenantId,$clock,$clientId)<MP_SNMP_DISCOVERY_DAILY_RUNS;
}

/** Beside health a profile waits an hour after ANY scan of it, whatever its outcome (failures included). */
function snmp_discovery_scanned_within_hour(PDO $pdo,int $tenantId,int $profileId,DateTimeImmutable $clock):bool
{
    $since=snmp_collector_db_time($clock->modify('-'.MP_SNMP_DISCOVERY_MIN_INTERVAL_MIN.' minutes'));
    $st=tenant_prepare($pdo,'SELECT r.id FROM network_scan_runs r WHERE r.tenant_id=? AND r.profile_id=?
        AND (r.queued_at>? OR r.finished_at>?) LIMIT 1 FOR SHARE',$tenantId);
    $st->execute([$tenantId,$profileId,$since,$since]);return$st->fetchColumn()!==false;
}

/** @return array{status:string,lease?:array<string,mixed>} */
function snmp_collector_claim(
    PDO $pdo,
    int $authenticatedAgentId,
    ?DateTimeImmutable $now = null,
    ?array $rawSettings = null,
    ?array $discoveryScope = null
): array {
    $settings = snmp_collector_settings($rawSettings);
    if (!$settings['discovery_enabled']) return ['status' => 'disabled'];
    if ($pdo->inTransaction()) throw new RuntimeException('collector claim requires a standalone transaction');
    if (!$pdo->beginTransaction()) throw new RuntimeException('collector claim could not start transaction');

    try {
        $clock = snmp_collector_now($now);
        $agent = snmp_collector_agent_context($pdo, $authenticatedAgentId, true);
        if (mp_agent_platform($agent) !== 'windows'
            || !mp_agent_has_capability($agent, MP_SNMP_COLLECTOR_CAPABILITY)
            || !snmp_collector_agent_version_supported($agent)) {
            $pdo->rollBack();
            return ['status' => 'unsupported'];
        }
        $tenantId = (int)$agent['tenant_id'];
        $clientId = (int)$agent['client_id'];
        $scope = snmp_discovery_scope_resolve($discoveryScope,$rawSettings,$tenantId,$clientId,$authenticatedAgentId);
        /* A restricted scope (every runtime scope) needs a consent admission or a named opt-in and
           a clear collector. The unrestricted scope exists only for hermetic contract tests. */
        if ($scope['restricted'] && ((!$scope['any_consented'] && $scope['profile_ids'] === [])
            || !snmp_discovery_health_clear($pdo,$tenantId,$authenticatedAgentId,$scope['health_device_ids'],$clock,$scope['health_agent_ids']))) {
            $pdo->rollBack();
            return ['status' => 'no_assignment'];
        }
        $collectorIps = [];
        if ($scope['restricted']) {
            if (!version_compare((string)$agent['agent_version'], MP_SNMP_DISCOVERY_MIN_AGENT_VERSION, '>=')) {
                $pdo->rollBack();
                return ['status' => 'unsupported'];
            }
            if (!snmp_discovery_daily_room($pdo,$tenantId,$clientId,$clock)) {
                $pdo->rollBack();
                return ['status' => 'no_assignment'];
            }
            $collectorIps = snmp_discovery_collector_addresses($pdo,$tenantId,$clientId,$authenticatedAgentId);
        }

        /* Lock all of this agent's enabled profile assignments in deterministic profile order. */
        $st = tenant_prepare($pdo,
            "SELECT p.id, p.tenant_id, p.client_id, p.site_id, p.credential_id, p.cidrs_json,
                    p.protocol_policy, p.discovery_interval_min, p.polling_interval_sec, p.max_hosts,
                    p.lease_owner_agent_id, p.lease_generation, p.lease_expires_at,
                    nc.collector_role, nc.priority_rank, cr.protocol_version, cr.security_level
               FROM network_collectors nc
               JOIN network_scan_profiles p
                 ON p.id = nc.profile_id AND p.tenant_id = nc.tenant_id
               JOIN network_credentials cr
                 ON cr.id = p.credential_id AND cr.client_id = p.client_id AND cr.tenant_id = p.tenant_id
              WHERE nc.agent_id = ? AND nc.tenant_id = ? AND p.tenant_id = ? AND cr.tenant_id = ?
                AND p.client_id = ? AND p.is_enabled = 1 AND nc.is_enabled = 1 AND cr.is_active = 1
              ORDER BY p.id
              FOR UPDATE",
            $tenantId
        );
        $st->execute([$authenticatedAgentId, $tenantId, $tenantId, $tenantId, $clientId]);
        $profiles = $st->fetchAll();

        foreach (is_array($profiles) ? $profiles : [] as $profile) {
            if ($scope['restricted'] && !$scope['any_consented'] && !in_array((int)$profile['id'], $scope['profile_ids'], true)) continue;
            if (in_array((int)$profile['id'], $scope['health_profile_ids'], true)) continue;
            /* Restricted scans run on SNMPv3 authPriv under v3_only only. */
            if ($scope['restricted'] && ((string)$profile['protocol_version'] !== 'v3'
                || (string)$profile['security_level'] !== 'auth_priv' || (string)$profile['protocol_policy'] !== 'v3_only')) continue;
            if ($scope['restricted'] && !snmp_collector_discovery_profile_admitted($pdo, $tenantId, $clientId, (int)$profile['id'])) continue;
            $siteId = $profile['site_id'] === null ? null : (int)$profile['site_id'];
            if ($siteId !== null && (int)($agent['site_id'] ?? 0) !== $siteId) continue;
            if ((string)$profile['protocol_version'] === 'v2c' && !$settings['allow_v2c']) continue;

            $decoded = json_decode((string)$profile['cidrs_json'], true);
            $cidrs = snmp_profile_cidrs_sanitize($decoded, min((int)$profile['max_hosts'], $settings['max_profile_hosts']));
            if ($cidrs === null) continue;
            if ($scope['restricted'] && !snmp_discovery_ranges_allowed($cidrs, $collectorIps)) continue;

            $expires = (string)($profile['lease_expires_at'] ?? '');
            $owner = (int)($profile['lease_owner_agent_id'] ?? 0);
            /* Claim is not renewal. Any live lease, including one already held by this agent, is
               left untouched so a retried claim cannot mint a second generation/run. */
            if ($owner > 0 && $expires > snmp_collector_db_time($clock)) continue;

            $freshAfter = $clock->modify('-' . $settings['collector_stale_after_sec'] . ' seconds');
            $candidates = snmp_collector_eligible_candidates(
                snmp_collector_profile_candidates($pdo, $tenantId, (int)$profile['id']),
                $freshAfter
            );
            if ($candidates === [] || (int)$candidates[0]['agent_id'] !== $authenticatedAgentId) continue;
            if ($scope['restricted'] && snmp_discovery_scanned_within_hour($pdo,$tenantId,(int)$profile['id'],$clock)) continue;
            if (!snmp_collector_profile_due($pdo,$tenantId,(int)$profile['id'],
                    $scope['restricted'] ? max(MP_SNMP_DISCOVERY_MIN_INTERVAL_MIN,(int)$profile['discovery_interval_min'])
                        : (int)$profile['discovery_interval_min'],$clock)) continue;

            $token = snmp_collector_token_issue();
            $hash = hash('sha256', $token);
            $generation = (int)$profile['lease_generation'] + 1;
            if ($generation < 1) throw new RuntimeException('collector lease generation overflow');
            $leaseSec = $scope['restricted'] ? min($settings['collector_lease_sec'], MP_SNMP_DISCOVERY_MAX_LEASE_SEC) : $settings['collector_lease_sec'];
            $expiry = $clock->modify('+' . $leaseSec . ' seconds');
            snmp_collector_reclaim_profile_work($pdo,$tenantId,(int)$profile['id'],$clock);
            $update = tenant_prepare($pdo,
                'UPDATE network_scan_profiles
                    SET lease_owner_agent_id = ?, lease_token_hash = ?, lease_generation = ?,
                        lease_acquired_at = ?, lease_renewed_at = ?, lease_expires_at = ?
                  WHERE tenant_id = ? AND id = ?',
                $tenantId
            );
            $update->execute([
                $authenticatedAgentId, $hash, $generation, snmp_collector_db_time($clock),
                snmp_collector_db_time($clock), snmp_collector_db_time($expiry), $tenantId, (int)$profile['id'],
            ]);
            if ($update->rowCount() !== 1) throw new RuntimeException('collector lease write failed');
            if (!$pdo->commit()) throw new RuntimeException('collector lease commit failed');
            snmp_collector_discovery_lapses_flush($pdo);

            return ['status' => 'assigned', 'lease' => [
                'profile_id' => (int)$profile['id'],
                'tenant_id' => $tenantId,
                'client_id' => $clientId,
                'site_id' => $siteId,
                'credential_id' => (int)$profile['credential_id'],
                'credential_protocol' => (string)$profile['protocol_version'],
                'cidrs' => $cidrs,
                'protocol_policy' => (string)$profile['protocol_policy'],
                'discovery_interval_min' => (int)$profile['discovery_interval_min'],
                'polling_interval_sec' => (int)$profile['polling_interval_sec'],
                'polling_enabled' => $settings['polling_enabled'],
                'collector_role' => (string)$profile['collector_role'],
                'generation' => $generation,
                'lease_token' => $token,
                'expires_at' => snmp_collector_db_time($expiry),
            ] + ($scope['restricted'] ? ['limits' => MP_SNMP_DISCOVERY_LIMITS
                + ['max_hosts' => min((int)$profile['max_hosts'], MP_SNMP_DISCOVERY_MAX_RANGE_HOSTS)]] : [])];
        }

        $pdo->rollBack();
        snmp_collector_discovery_lapses_flush($pdo);
        return ['status' => 'no_assignment'];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** @return array{status:string,expires_at?:string,generation?:int} */
function snmp_collector_renew(
    PDO $pdo,
    int $authenticatedAgentId,
    string $leaseToken,
    ?DateTimeImmutable $now = null,
    ?array $rawSettings = null,
    ?int $expectedGeneration = null,
    ?array $discoveryScope = null
): array {
    $settings = snmp_collector_settings($rawSettings);
    if (!$settings['discovery_enabled'] && !$settings['polling_enabled']) return ['status' => 'disabled'];
    if (!snmp_collector_token_valid($leaseToken)) return ['status' => 'invalid_lease'];
    if ($pdo->inTransaction()) throw new RuntimeException('collector renewal requires a standalone transaction');
    if (!$pdo->beginTransaction()) throw new RuntimeException('collector renewal could not start transaction');

    try {
        $clock = snmp_collector_now($now);
        $agent = snmp_collector_agent_context($pdo, $authenticatedAgentId, true);
        if (mp_agent_platform($agent) !== 'windows'
            || !mp_agent_has_capability($agent, MP_SNMP_COLLECTOR_CAPABILITY)
            || !snmp_collector_agent_version_supported($agent)) {
            $pdo->rollBack();
            return ['status' => 'unsupported'];
        }
        $tenantId = (int)$agent['tenant_id'];
        $hash = hash('sha256', $leaseToken);
        $st = tenant_prepare($pdo,
            "SELECT p.id, p.client_id, p.site_id, p.cidrs_json, p.max_hosts,
                    p.lease_generation, p.lease_acquired_at, p.lease_expires_at, cr.protocol_version
               FROM network_scan_profiles p
               JOIN network_collectors nc
                 ON nc.profile_id = p.id AND nc.tenant_id = p.tenant_id
               JOIN network_credentials cr
                 ON cr.id = p.credential_id AND cr.client_id = p.client_id AND cr.tenant_id = p.tenant_id
              WHERE p.tenant_id = ? AND nc.tenant_id = ? AND cr.tenant_id = ?
                AND p.lease_owner_agent_id = ? AND p.lease_token_hash = ?
                AND p.is_enabled = 1 AND nc.agent_id = ? AND nc.is_enabled = 1 AND cr.is_active = 1
              FOR UPDATE",
            $tenantId
        );
        $st->execute([$tenantId, $tenantId, $tenantId, $authenticatedAgentId, $hash, $authenticatedAgentId]);
        $profile = $st->fetch();
        if (!is_array($profile)) {
            $pdo->rollBack();
            return ['status' => 'invalid_lease'];
        }
        if ($expectedGeneration !== null && $expectedGeneration !== (int)$profile['lease_generation']) {
            $pdo->rollBack();
            return ['status' => 'superseded'];
        }
        $isHealth=snmp_collector_active_health_generation(
            $pdo,$tenantId,(int)$profile['id'],$authenticatedAgentId,(int)$profile['lease_generation']
        );
        if(($isHealth&&!$settings['polling_enabled'])||(!$isHealth&&!$settings['discovery_enabled'])){
            $pdo->rollBack();
            return ['status'=>'disabled'];
        }
        if ((int)$profile['client_id'] !== (int)$agent['client_id']
            || ($profile['site_id'] !== null && (int)$profile['site_id'] !== (int)($agent['site_id'] ?? 0))) {
            $pdo->rollBack();
            return ['status' => 'superseded'];
        }
        $decoded=json_decode((string)$profile['cidrs_json'],true);
        if (snmp_profile_cidrs_sanitize($decoded,min((int)$profile['max_hosts'],$settings['max_profile_hosts']))===null
            || ((string)$profile['protocol_version']==='v2c'&&!$settings['allow_v2c'])) {
            $pdo->rollBack();
            return ['status' => 'superseded'];
        }
        if ((string)$profile['lease_expires_at'] <= snmp_collector_db_time($clock)) {
            $pdo->rollBack();
            return ['status' => 'expired'];
        }
        $freshAfter = $clock->modify('-' . $settings['collector_stale_after_sec'] . ' seconds');
        $candidateRows=snmp_collector_profile_candidates($pdo,$tenantId,(int)$profile['id']);
        $candidates=$isHealth
            ?snmp_collector_health_candidates($candidateRows,$freshAfter)
            :snmp_collector_eligible_candidates($candidateRows,$freshAfter);
        if ($candidates === [] || (int)$candidates[0]['agent_id'] !== $authenticatedAgentId) {
            $pdo->rollBack();
            return ['status' => 'superseded'];
        }

        $expiry = $clock->modify('+' . $settings['collector_lease_sec'] . ' seconds');
        if (!$isHealth) {
            /* A restricted scan renews only while its profile is still admitted (consent valid,
               never used by health, opted in where the scope names profiles), and never past its
               total cap: revoking consent stops the scan at its next renewal. */
            $scope = snmp_discovery_scope_resolve($discoveryScope,$rawSettings,$tenantId,(int)$profile['client_id'],$authenticatedAgentId);
            if ($scope['restricted']) {
                if ((!$scope['any_consented'] && !in_array((int)$profile['id'], $scope['profile_ids'], true))
                    || in_array((int)$profile['id'], $scope['health_profile_ids'], true)
                    || !snmp_collector_discovery_profile_admitted($pdo, $tenantId, (int)$profile['client_id'], (int)$profile['id'])) {
                    $pdo->rollBack();
                    snmp_collector_discovery_lapses_flush($pdo);
                    return ['status' => 'superseded'];
                }
                $acquiredAt = (string)($profile['lease_acquired_at'] ?? '');
                $acquired = preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $acquiredAt) === 1
                    ? DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $acquiredAt, new DateTimeZone('UTC')) : false;
                /* No trustworthy claim time means no way to enforce the cap: fail closed. */
                $hardEnd = $acquired instanceof DateTimeImmutable
                    ? $acquired->modify('+' . MP_SNMP_DISCOVERY_MAX_LEASE_SEC . ' seconds') : null;
                if ($hardEnd === null || $hardEnd <= $clock) {
                    $pdo->rollBack();
                    return ['status' => 'expired'];
                }
                if ($hardEnd < $expiry) $expiry = $hardEnd;
            }
        }
        $update = tenant_prepare($pdo,
            'UPDATE network_scan_profiles
                SET lease_renewed_at = ?, lease_expires_at = ?
              WHERE tenant_id = ? AND id = ? AND lease_owner_agent_id = ? AND lease_token_hash = ?
                AND lease_expires_at > ?',
            $tenantId
        );
        $update->execute([
            snmp_collector_db_time($clock), snmp_collector_db_time($expiry), $tenantId,
            (int)$profile['id'], $authenticatedAgentId, $hash, snmp_collector_db_time($clock),
        ]);
        // MySQL reports changed rows, not matched rows. A fast collector can claim, poll, and
        // renew inside one DATETIME second, leaving both timestamps byte-identical and therefore
        // returning rowCount() === 0. The profile is still locked from the SELECT ... FOR UPDATE
        // above and every lease predicate was verified under that lock, so zero is a valid
        // idempotent renewal; more than one match remains impossible for the profile primary key.
        if ($update->rowCount() > 1) throw new RuntimeException('collector renewal matched multiple leases');
        if (!$pdo->commit()) throw new RuntimeException('collector renewal commit failed');
        return [
            'status' => 'renewed',
            'expires_at' => snmp_collector_db_time($expiry),
            'generation' => (int)$profile['lease_generation'],
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}

/** Release is deliberately independent of the discovery gate so a shutdown can relinquish safely. */
function snmp_collector_release(PDO $pdo,int $authenticatedAgentId,string $leaseToken,?int $expectedGeneration=null):array
{
    if (!snmp_collector_token_valid($leaseToken)) return ['status' => 'invalid_lease'];
    if ($pdo->inTransaction()) throw new RuntimeException('collector release requires a standalone transaction');
    if (!$pdo->beginTransaction()) throw new RuntimeException('collector release could not start transaction');
    try {
        $agent = snmp_collector_agent_context($pdo, $authenticatedAgentId, false);
        $tenantId = (int)$agent['tenant_id'];
        $hash = hash('sha256', $leaseToken);
        $st = tenant_prepare($pdo,
            'SELECT id,lease_generation FROM network_scan_profiles
              WHERE tenant_id = ? AND lease_owner_agent_id = ? AND lease_token_hash = ?
              FOR UPDATE',
            $tenantId
        );
        $st->execute([$tenantId, $authenticatedAgentId, $hash]);
        $profile=$st->fetch();$profileId=(int)($profile['id']??0);
        if ($profileId <= 0) {
            $pdo->rollBack();
            return ['status' => 'invalid_lease'];
        }
        if($expectedGeneration!==null&&$expectedGeneration!==(int)$profile['lease_generation']){
            $pdo->rollBack();return ['status'=>'superseded'];
        }
        /* A shutdown, directive omission, or locally refused assignment must not strand a run in
           running state. Terminal reports are unaffected by this predicate. */
        $cancel = tenant_prepare($pdo,
            "UPDATE network_scan_runs
                SET run_status = 'cancelled', failure_code = 'lease_released', finished_at = NOW()
              WHERE tenant_id = ? AND profile_id = ? AND collector_agent_id = ? AND run_status = 'running'",
            $tenantId
        );
        $cancel->execute([$tenantId, $profileId, $authenticatedAgentId]);
        /* Release is an emergency-stop path and must not depend on a runtime gate. The additive
           table probe keeps a mixed-version deployment safe before this migration is present. */
        if(snmp_collector_health_runs_available($pdo)){
            $cancelHealth=tenant_prepare($pdo,"UPDATE network_poll_runs
                SET run_status='cancelled',failure_code='',
                    finished_at=GREATEST(COALESCE(started_at,scheduled_at),NOW())
                WHERE tenant_id=? AND profile_id=? AND collector_agent_id=?
                  AND lease_generation=? AND run_status IN ('queued','running')",$tenantId);
            $cancelHealth->execute([$tenantId,$profileId,$authenticatedAgentId,(int)$profile['lease_generation']]);
        }
        if(snmp_collector_interface_runs_available($pdo)){
            if(snmp_collector_interface_state_available($pdo)){
                $at=snmp_collector_db_time(snmp_collector_now());
                $quietInterfaces=tenant_prepare($pdo,"UPDATE network_interfaces i
                    JOIN network_interface_runs r ON r.tenant_id=i.tenant_id AND r.device_id=i.device_id
                    SET i.rate_state='unavailable',i.in_bps=NULL,i.out_bps=NULL,
                        i.updated_at=GREATEST(i.updated_at,?)
                    WHERE r.tenant_id=? AND r.profile_id=? AND r.collector_agent_id=?
                      AND r.lease_generation=? AND r.run_status='running'
                      AND r.id>i.last_interface_run_id",$tenantId);
                $quietInterfaces->execute([$at,$tenantId,$profileId,$authenticatedAgentId,
                    (int)$profile['lease_generation']]);
            }
            $cancelInterfaces=tenant_prepare($pdo,"UPDATE network_interface_runs
                SET run_status='cancelled',failure_code='',interface_count=0,sys_uptime_ticks=NULL,
                    report_hash='',observed_at=NULL,finished_at=GREATEST(started_at,NOW())
                WHERE tenant_id=? AND profile_id=? AND collector_agent_id=?
                  AND lease_generation=? AND run_status='running'",$tenantId);
            $cancelInterfaces->execute([$tenantId,$profileId,$authenticatedAgentId,(int)$profile['lease_generation']]);
        }
        if(snmp_collector_lldp_runs_available($pdo)){
            $cancelLldp=tenant_prepare($pdo,"UPDATE network_lldp_runs
                SET run_status='cancelled',failure_code='',neighbor_count=0,sys_uptime_ticks=NULL,
                    remote_table_change_ticks=NULL,local_chassis_subtype=NULL,local_chassis_id_hex='',
                    report_hash='',observed_at=NULL,finished_at=GREATEST(started_at,NOW())
                WHERE tenant_id=? AND profile_id=? AND collector_agent_id=?
                  AND lease_generation=? AND run_status='running'",$tenantId);
            $cancelLldp->execute([$tenantId,$profileId,$authenticatedAgentId,(int)$profile['lease_generation']]);
        }
        $update = tenant_prepare($pdo,
            'UPDATE network_scan_profiles
                SET lease_owner_agent_id = NULL, lease_token_hash = NULL,
                    lease_acquired_at = NULL, lease_renewed_at = NULL, lease_expires_at = NULL
              WHERE tenant_id = ? AND id = ? AND lease_owner_agent_id = ? AND lease_token_hash = ?',
            $tenantId
        );
        $update->execute([$tenantId, $profileId, $authenticatedAgentId, $hash]);
        if ($update->rowCount() !== 1) throw new RuntimeException('collector release lost lease');
        if (!$pdo->commit()) throw new RuntimeException('collector release commit failed');
        return ['status' => 'released'];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
