<?php
/**
 * Milepost Phase 7.3 recurring SNMP device-health contract.
 *
 * This module owns the closed, hardware-independent report and retention boundary for exact-device
 * polling. It never opens a network socket, chooses an OID, or enables a profile. Runtime assignment
 * is separately implemented in snmp_health_assignment.php and remains behind the independent polling
 * gate. Reports contain only reachability, sysUpTime ticks, response time, and one reviewed safe
 * failure category.
 */
declare(strict_types=1);
require_once __DIR__ . '/snmp_collector_contract.php';
require_once __DIR__ . '/snmp_network_alerts.php';

const MP_SNMP_HEALTH_REPORT_KIND = 'milepost-snmp-health-report-v1';
const MP_SNMP_HEALTH_MAX_TARGETS = 128;
const MP_SNMP_HEALTH_UNREACHABLE_AFTER = 3;
const MP_SNMP_HEALTH_MAX_UPTIME_TICKS = 4_294_967_295;
const MP_SNMP_HEALTH_MAX_RESPONSE_MS = 60_000;

/** @return list<string> */
function snmp_health_failure_codes(): array
{
    return ['timeout','auth_report_rejected','transport_error','protocol_error'];
}

function snmp_health_agent_supported(array $agent): bool
{
    return mp_agent_platform($agent)==='windows'
        &&mp_agent_has_capability($agent,MP_SNMP_COLLECTOR_CAPABILITY)
        &&preg_match('/^\d+(?:\.\d+){2,3}$/D',trim((string)($agent['agent_version']??'')))===1
        &&version_compare(trim((string)$agent['agent_version']),MP_SNMP_HEALTH_MIN_VERSION,'>=');
}

function snmp_health_private_ipv4($raw): ?string
{
    if (!is_string($raw)) return null;
    $ip = trim($raw);
    if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) return null;
    $long = ip2long($ip);
    if ($long === false) return null;
    $value = (int)sprintf('%u', $long);
    $private = ($value >= 0x0A000000 && $value <= 0x0AFFFFFF)
        || ($value >= 0xAC100000 && $value <= 0xAC1FFFFF)
        || ($value >= 0xC0A80000 && $value <= 0xC0A8FFFF);
    return $private ? long2ip($value) : null;
}

/** @return array{raw_days:int,hour_days:int,day_days:int} */
function snmp_health_retention(?array $raw = null): array
{
    $raw ??= [];
    $clamp = static function ($value, int $fallback, int $min, int $max): int {
        $parsed = filter_var($value, FILTER_VALIDATE_INT);
        return $parsed === false ? $fallback : max($min, min($max, (int)$parsed));
    };
    return [
        'raw_days' => $clamp($raw['health_raw_days'] ?? null, 30, 2, 90),
        'hour_days' => $clamp($raw['health_hour_days'] ?? null, 180, 31, 366),
        'day_days' => $clamp($raw['health_day_days'] ?? null, 730, 181, 1825),
    ];
}

function snmp_health_retention_is_sane(array $retention): bool
{
    return isset($retention['raw_days'],$retention['hour_days'],$retention['day_days'])
        && is_int($retention['raw_days']) && is_int($retention['hour_days']) && is_int($retention['day_days'])
        && $retention['raw_days'] < $retention['hour_days']
        && $retention['hour_days'] < $retention['day_days'];
}

/** @return array{raw:string,hour:string,day:string} UTC database cutoffs. */
function snmp_health_retention_cutoffs(int $now, ?array $raw = null): array
{
    $retention = snmp_health_retention($raw);
    $rawAt=$now-$retention['raw_days']*86400;
    $hourAt=$now-$retention['hour_days']*86400;
    $dayAt=$now-$retention['day_days']*86400;
    return [
        // Prune only whole source buckets. A second run must never rebuild a rollup from a
        // partially retained hour/day and overwrite a previously complete aggregate.
        'raw' => gmdate('Y-m-d H:00:00', $rawAt),
        'hour' => gmdate('Y-m-d 00:00:00', $hourAt),
        'day' => gmdate('Y-m-d 00:00:00', $dayAt),
    ];
}

/** One failed check is degraded; only the reviewed multi-miss threshold is unreachable. */
function snmp_health_state_after_result(bool $reachable, int $previousFailures): array
{
    if ($reachable) return ['status'=>'reachable','consecutive_failures'=>0];
    $failures = min(65_535, max(0, $previousFailures) + 1);
    return [
        'status' => $failures >= MP_SNMP_HEALTH_UNREACHABLE_AFTER ? 'unreachable' : 'degraded',
        'consecutive_failures' => $failures,
    ];
}

/**
 * Delay the next attempt after a device failure without replacing the configured healthy cadence.
 * The first miss uses the profile interval; later misses back off to at most one hour.
 */
function snmp_health_next_delay_seconds(int $pollingIntervalSec, int $consecutiveFailures): int
{
    $base = max(30, min(86_400, $pollingIntervalSec));
    if ($consecutiveFailures <= 1) return $base;
    $power = min(5, $consecutiveFailures - 1);
    return min(3_600, $base * (1 << $power));
}

/** @return array<string,mixed>|null strict future exact-device health report. */
function snmp_health_report_sanitize($raw): ?array
{
    if (!is_array($raw) || array_is_list($raw)) return null;
    $topKeys = ['kind','run_id','profile_id','generation','lease_token','status',
        'targets_attempted','targets_reachable','is_truncated','results'];
    foreach (array_keys($raw) as $key) {
        if (!is_string($key) || !in_array($key, $topKeys, true)) return null;
    }
    if (($raw['kind'] ?? null) !== MP_SNMP_HEALTH_REPORT_KIND) return null;
    foreach (['run_id','profile_id','generation','targets_attempted','targets_reachable'] as $key) {
        if (!array_key_exists($key, $raw)
            || filter_var($raw[$key], FILTER_VALIDATE_INT) === false
            || (int)$raw[$key] < 0) return null;
    }
    $runId=(int)$raw['run_id'];$profileId=(int)$raw['profile_id'];$generation=(int)$raw['generation'];
    if ($runId<=0||$profileId<=0||$generation<=0) return null;
    $token=is_string($raw['lease_token']??null)?$raw['lease_token']:'';
    if (!snmp_collector_token_valid($token)) return null;
    $attempted=(int)$raw['targets_attempted'];$reachable=(int)$raw['targets_reachable'];
    if ($attempted<1||$attempted>MP_SNMP_HEALTH_MAX_TARGETS||$reachable>$attempted) return null;
    $truncatedRaw=$raw['is_truncated']??null;
    if (!in_array($truncatedRaw,[false,true,0,1],true)) return null;
    $truncated=$truncatedRaw===true||$truncatedRaw===1;
    $results=$raw['results']??null;
    if (!is_array($results)||!array_is_list($results)||count($results)!==$attempted) return null;

    $clean=[];$seenDevices=[];$seenIps=[];$reachableCount=0;
    foreach ($results as $result) {
        if (!is_array($result)||array_is_list($result)) return null;
        $resultKeys=['device_id','ip','status','failure_code','sys_uptime_ticks','response_ms'];
        foreach(array_keys($result)as$key)if(!is_string($key)||!in_array($key,$resultKeys,true))return null;
        foreach($resultKeys as$key)if(!array_key_exists($key,$result))return null;
        if(filter_var($result['device_id'],FILTER_VALIDATE_INT)===false||(int)$result['device_id']<=0)return null;
        $deviceId=(int)$result['device_id'];$ip=snmp_health_private_ipv4($result['ip']);
        if($ip===null||isset($seenDevices[$deviceId])||isset($seenIps[$ip]))return null;
        $seenDevices[$deviceId]=true;$seenIps[$ip]=true;
        $status=is_string($result['status'])?$result['status']:'';
        $failure=is_string($result['failure_code'])?$result['failure_code']:'';
        if($status==='reachable'){
            if($failure!=='none'||filter_var($result['sys_uptime_ticks'],FILTER_VALIDATE_INT)===false
                ||(int)$result['sys_uptime_ticks']<0||(int)$result['sys_uptime_ticks']>MP_SNMP_HEALTH_MAX_UPTIME_TICKS
                ||filter_var($result['response_ms'],FILTER_VALIDATE_INT)===false
                ||(int)$result['response_ms']<0||(int)$result['response_ms']>MP_SNMP_HEALTH_MAX_RESPONSE_MS)return null;
            $uptime=(int)$result['sys_uptime_ticks'];$response=(int)$result['response_ms'];$reachableCount++;
        }elseif($status==='failed'){
            if(!in_array($failure,snmp_health_failure_codes(),true)
                ||$result['sys_uptime_ticks']!==null||$result['response_ms']!==null)return null;
            $uptime=null;$response=null;
        }else return null;
        $clean[]=['device_id'=>$deviceId,'ip'=>$ip,'status'=>$status,'failure_code'=>$failure,
            'sys_uptime_ticks'=>$uptime,'response_ms'=>$response];
    }
    if($reachableCount!==$reachable)return null;
    $expectedStatus=$reachable===$attempted&&!$truncated?'completed'
        :($reachable>0||$truncated?'partial':'failed');
    if(($raw['status']??null)!==$expectedStatus)return null;
    return ['kind'=>MP_SNMP_HEALTH_REPORT_KIND,'run_id'=>$runId,'profile_id'=>$profileId,
        'generation'=>$generation,'lease_token'=>$token,'status'=>$expectedStatus,
        'targets_attempted'=>$attempted,'targets_reachable'=>$reachable,
        'targets_failed'=>$attempted-$reachable,'is_truncated'=>$truncated,'results'=>$clean];
}

/** Deterministic non-secret summary category for a fully failed run. */
function snmp_health_report_failure_code(array $report): string
{
    if (($report['status'] ?? '') !== 'failed') return '';
    $codes=[];
    foreach(($report['results']??[])as$result)if(is_array($result))$codes[]=(string)($result['failure_code']??'');
    foreach(['auth_report_rejected','protocol_error','transport_error','timeout']as$code)if(in_array($code,$codes,true))return$code;
    return 'protocol_error';
}

/** Non-secret latest monitoring state for one authorized client page. */
function snmp_health_client_states(PDO $pdo,int $tenantId,int $clientId):array
{
    $rows=tenant_query($pdo,"SELECT s.device_id,s.profile_id,s.current_status,s.last_failure_code,
            s.consecutive_failures,s.last_attempt_at,s.last_success_at,s.last_failure_at,s.next_poll_at,
            s.sys_uptime_ticks,s.response_ms
        FROM network_device_poll_state s
        JOIN network_devices d ON d.tenant_id=s.tenant_id AND d.id=s.device_id
        JOIN network_scan_profiles p ON p.tenant_id=s.tenant_id AND p.id=s.profile_id
        WHERE s.tenant_id=? AND d.tenant_id=? AND p.tenant_id=? AND d.client_id=? AND p.client_id=?
        ORDER BY s.device_id",[$tenantId,$tenantId,$tenantId,$clientId,$clientId],$tenantId)->fetchAll();
    $out=[];
    foreach(is_array($rows)?$rows:[]as$row)$out[(int)$row['device_id']]=$row;
    return$out;
}

/** @return array{status:string,targets:int} */
function snmp_health_ingest_report(
    PDO $pdo,
    int $authenticatedAgentId,
    array $raw,
    ?array $rawSettings = null,
    ?DateTimeImmutable $now = null,
    ?array $pilotState = null,
    ?array $rawAlertSettings = null
): array {
    $settings=snmp_foundation_settings($rawSettings);
    if(!snmp_health_gates_exact($settings))return['status'=>'disabled','targets'=>0];
    $networkAlertsOn=snmp_network_alerts_enabled($rawSettings,$rawAlertSettings);
    $report=snmp_health_report_sanitize($raw);
    if($report===null)throw new InvalidArgumentException('invalid health report');
    $networkAlertsReady=snmp_network_alerts_schema_available($pdo);
    if($networkAlertsOn&&!$networkAlertsReady)throw new RuntimeException('SNMP network alert schema is unavailable');
    if($pdo->inTransaction()||!$pdo->beginTransaction())throw new RuntimeException('SNMP health report transaction unavailable');
    try{
        $boundTenantId=tenant_require();
        if($networkAlertsReady){
            // Tenant first, then agent/profile/device: the lifecycle transition uses the same lock
            // order, so a stale producer can never enqueue after suspend/close terminalizes outboxes.
            mp_active_tenant_write($pdo,$boundTenantId,static function(PDO $_pdo):void{});
        }
        $clock=snmp_collector_now($now);$at=snmp_collector_db_time($clock);
        $agent=snmp_collector_agent_context($pdo,$authenticatedAgentId,true);
        if(!function_exists('snmp_health_pilot_agent_supported'))require_once __DIR__.'/snmp_health_pilot.php';
        if(!snmp_health_pilot_agent_supported($agent))throw new RuntimeException('unsupported health collector');
        $tenantId=(int)$agent['tenant_id'];$clientId=(int)$agent['client_id'];
        if($tenantId!==$boundTenantId)throw new TenantLifecycleInvalid('health report tenant lineage changed');
        $profileId=$report['profile_id'];$runId=$report['run_id'];$generation=$report['generation'];
        $window=$pilotState??snmp_health_pilot_window_load($clock,false);
        $contract=$window===null?null:snmp_health_pilot_window_contract(
            $window,$tenantId,$clientId,$authenticatedAgentId,$profileId,$clock
        );
        if($contract===null)throw new RuntimeException('health pilot window is closed');
        $windowTargets=snmp_health_pilot_window_targets(
            $window,$tenantId,$clientId,$authenticatedAgentId,$profileId,$clock
        );
        $reportedTargets=array_map(static fn(array$result):array=>[
            'device_id'=>$result['device_id'],'ip'=>$result['ip'],
        ],$report['results']);
        if($windowTargets===null||$windowTargets!==$reportedTargets)
            throw new RuntimeException('health report target is outside pilot scope');
        $contractRow=snmp_health_pilot_runtime_contract_row($pdo,$tenantId,$clientId,$authenticatedAgentId,$contract);
        $agentSite=($agent['site_id']??null)===null?null:(int)$agent['site_id'];
        if($contractRow===null||!snmp_health_pilot_runtime_contract_matches(
            $contract,$contractRow,$authenticatedAgentId,$agentSite
        ))throw new RuntimeException('health pilot contract changed');
        $tokenHash=hash('sha256',$report['lease_token']);
        $st=tenant_prepare($pdo,"SELECT p.id,p.client_id,p.site_id,p.polling_interval_sec,p.lease_generation,
                    p.lease_expires_at,r.run_status,r.failure_code,r.targets_attempted,r.targets_reachable,
                    r.targets_failed,r.is_truncated,r.lease_generation AS run_generation
               FROM network_scan_profiles p
               JOIN network_poll_runs r ON r.tenant_id=p.tenant_id AND r.profile_id=p.id
              WHERE p.tenant_id=? AND r.tenant_id=? AND p.id=? AND r.id=? AND p.client_id=?
                AND p.lease_owner_agent_id=? AND p.lease_token_hash=? AND p.lease_generation=?
                AND r.collector_agent_id=? AND p.lease_expires_at>? AND p.is_enabled=1
              FOR UPDATE",$tenantId);
        $st->execute([$tenantId,$tenantId,$profileId,$runId,$clientId,$authenticatedAgentId,
            $tokenHash,$generation,$authenticatedAgentId,$at]);$run=$st->fetch();
        if(!is_array($run)||(int)$run['run_generation']!==$generation
            ||($run['site_id']!==null&&(int)$run['site_id']!==(int)($agent['site_id']??0)))
            throw new RuntimeException('health report lease is no longer valid');

        $targets=tenant_prepare($pdo,"SELECT t.device_id,t.ip_address,t.target_status,t.failure_code,
                    t.sys_uptime_ticks,t.response_ms
               FROM network_poll_run_targets t
               JOIN network_devices d ON d.tenant_id=t.tenant_id AND d.id=t.device_id
              WHERE t.tenant_id=? AND t.poll_run_id=? AND d.tenant_id=?
                AND d.client_id=? AND d.discovery_profile_id=?
              ORDER BY t.device_id FOR UPDATE",$tenantId);
        $targets->execute([$tenantId,$runId,$tenantId,$clientId,$profileId]);$assigned=$targets->fetchAll();
        if(!is_array($assigned)||count($assigned)!==$report['targets_attempted'])
            throw new RuntimeException('health report target count does not match assignment');
        $byDevice=[];foreach($assigned as$row)$byDevice[(int)$row['device_id']]=$row;
        foreach($report['results']as$result){
            $expected=$byDevice[$result['device_id']]??null;
            if(!is_array($expected)||(string)$expected['ip_address']!==$result['ip'])
                throw new RuntimeException('health report target is outside assignment');
        }

        $terminal=in_array((string)$run['run_status'],['completed','partial','failed'],true);
        if($terminal){
            $same=(string)$run['run_status']===$report['status']
                &&(string)$run['failure_code']===snmp_health_report_failure_code($report)
                &&(int)$run['targets_attempted']===$report['targets_attempted']
                &&(int)$run['targets_reachable']===$report['targets_reachable']
                &&(int)$run['targets_failed']===$report['targets_failed']
                &&(int)$run['is_truncated']===($report['is_truncated']?1:0);
            foreach($report['results']as$result){
                $stored=$byDevice[$result['device_id']];
                $same=$same&&(string)$stored['target_status']===$result['status']
                    &&(string)$stored['failure_code']===($result['failure_code']==='none'?'':$result['failure_code'])
                    &&($result['sys_uptime_ticks']===null?$stored['sys_uptime_ticks']===null:(int)$stored['sys_uptime_ticks']===$result['sys_uptime_ticks'])
                    &&($result['response_ms']===null?$stored['response_ms']===null:(int)$stored['response_ms']===$result['response_ms']);
            }
            if(!$same)throw new RuntimeException('terminal health report does not match stored result');
            $pdo->rollBack();return['status'=>'already_reported','targets'=>$report['targets_attempted']];
        }
        if((string)$run['run_status']!=='running')throw new RuntimeException('health poll run is not reportable');
        foreach($report['results']as$result){
            $deviceId=$result['device_id'];$reachable=$result['status']==='reachable';
            $prior=tenant_prepare($pdo,'SELECT current_status,consecutive_failures,last_success_at,last_failure_at,
                    sys_uptime_ticks,response_ms FROM network_device_poll_state
                WHERE tenant_id=? AND device_id=? FOR UPDATE',$tenantId);
            $prior->execute([$tenantId,$deviceId]);$old=$prior->fetch();$previousFailures=(int)($old['consecutive_failures']??0);
            $state=snmp_health_state_after_result($reachable,$previousFailures);
            $delay=snmp_health_next_delay_seconds($contract['polling_interval_sec'],$state['consecutive_failures']);
            $next=snmp_collector_db_time($clock->modify('+'.$delay.' seconds'));
            $failure=$reachable?'none':$result['failure_code'];
            $lastSuccess=$reachable?$at:($old['last_success_at']??null);
            $lastFailure=$reachable?($old['last_failure_at']??null):$at;
            $uptime=$reachable?$result['sys_uptime_ticks']:($old['sys_uptime_ticks']??null);
            $response=$reachable?$result['response_ms']:($old['response_ms']??null);
            $target=tenant_prepare($pdo,"UPDATE network_poll_run_targets SET target_status=?,failure_code=?,
                    sys_uptime_ticks=?,response_ms=?,sampled_at=?
                WHERE tenant_id=? AND poll_run_id=? AND device_id=? AND target_status='pending'",$tenantId);
            $target->execute([$result['status'],$reachable?'':$result['failure_code'],$result['sys_uptime_ticks'],
                $result['response_ms'],$at,$tenantId,$runId,$deviceId]);
            if($target->rowCount()!==1)throw new RuntimeException('health target completion lost ownership');
            $latest=tenant_prepare($pdo,"INSERT INTO network_device_poll_state
                (tenant_id,device_id,profile_id,last_poll_run_id,current_status,last_failure_code,
                 consecutive_failures,last_attempt_at,last_success_at,last_failure_at,next_poll_at,
                 sys_uptime_ticks,response_ms,updated_at)
                VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?)
                ON DUPLICATE KEY UPDATE profile_id=VALUES(profile_id),last_poll_run_id=VALUES(last_poll_run_id),
                 current_status=VALUES(current_status),last_failure_code=VALUES(last_failure_code),
                 consecutive_failures=VALUES(consecutive_failures),last_attempt_at=VALUES(last_attempt_at),
                 last_success_at=VALUES(last_success_at),last_failure_at=VALUES(last_failure_at),
                 next_poll_at=VALUES(next_poll_at),sys_uptime_ticks=VALUES(sys_uptime_ticks),
                 response_ms=VALUES(response_ms),updated_at=VALUES(updated_at)",$tenantId);
            $latest->execute([$tenantId,$deviceId,$profileId,$runId,$state['status'],$failure,
                $state['consecutive_failures'],$at,$lastSuccess,$lastFailure,$next,$uptime,$response,$at]);
            $sample=tenant_prepare($pdo,"INSERT INTO network_device_metric_samples
                (tenant_id,device_id,poll_run_id,metric_key,metric_value,observed_at) VALUES(?,?,?,?,?,?)",$tenantId);
            $sample->execute([$tenantId,$deviceId,$runId,'reachability',$reachable?1:0,$at]);
            if($reachable){
                $sample->execute([$tenantId,$deviceId,$runId,'sys_uptime_ticks',$result['sys_uptime_ticks'],$at]);
                $sample->execute([$tenantId,$deviceId,$runId,'response_ms',$result['response_ms'],$at]);
                $device=tenant_prepare($pdo,"UPDATE network_devices SET device_status='reachable',updated_at=?
                    WHERE tenant_id=? AND id=? AND device_status<>'retired'",$tenantId);
                $device->execute([$at,$tenantId,$deviceId]);
            }elseif($state['status']==='unreachable'){
                $device=tenant_prepare($pdo,"UPDATE network_devices SET device_status='unreachable',updated_at=?
                    WHERE tenant_id=? AND id=? AND device_status<>'retired'",$tenantId);
                $device->execute([$at,$tenantId,$deviceId]);
            }
            if($networkAlertsReady){
                snmp_network_alert_transition(
                    $pdo,$tenantId,$profileId,$deviceId,$runId,(string)($old['current_status']??'never'),
                    $state['status'],$state['consecutive_failures'],$failure,$at,$networkAlertsOn,$pilotState,$clock
                );
            }
        }
        $finish=tenant_prepare($pdo,"UPDATE network_poll_runs SET run_status=?,failure_code=?,targets_attempted=?,
                targets_reachable=?,targets_failed=?,is_truncated=?,finished_at=?
            WHERE tenant_id=? AND id=? AND profile_id=? AND collector_agent_id=? AND lease_generation=?
              AND run_status='running'",$tenantId);
        $finish->execute([$report['status'],snmp_health_report_failure_code($report),$report['targets_attempted'],
            $report['targets_reachable'],$report['targets_failed'],$report['is_truncated']?1:0,$at,
            $tenantId,$runId,$profileId,$authenticatedAgentId,$generation]);
        if($finish->rowCount()!==1)throw new RuntimeException('health poll completion lost ownership');
        if($report['targets_reachable']>0){
            $collector=tenant_prepare($pdo,'UPDATE network_collectors SET last_success_at=?
                WHERE tenant_id=? AND profile_id=? AND agent_id=? AND id=?',$tenantId);
            $collector->execute([$at,$tenantId,$profileId,$authenticatedAgentId,$contract['collector_id']]);
        }
        if(!snmp_health_poll_admission_current($window,$pilotState,$now))throw new RuntimeException('health admission changed');
        if(!$pdo->commit())throw new RuntimeException('SNMP health report commit failed');
        return['status'=>'stored','targets'=>$report['targets_attempted']];
    }catch(Throwable$e){if($pdo->inTransaction())$pdo->rollBack();throw$e;}
}
