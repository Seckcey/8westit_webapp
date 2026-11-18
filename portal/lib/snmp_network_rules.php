<?php
/**
 * Tenant-owned SNMP interface rule engine; ongoing monitoring uses exact-device opt-ins.
 *
 * Evaluation consumes only an already-validated complete interface snapshot. The interface ingest
 * caller owns the transaction, tenant registry lock, profile/device fence, and replay boundary, so
 * state, incident, delivery, and report persistence commit or roll back together. No SNMP request,
 * job, automation, ticket, or guessed interface/capacity relationship is introduced here.
 */
declare(strict_types=1);
require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/tenancy.php';
require_once __DIR__ . '/snmp_network_alerts.php';

const MP_SNMP_NETWORK_RULE_KINDS = ['link_down','utilization','error_rate','discard_rate'];
const MP_SNMP_NETWORK_RULE_DIRECTIONS = ['any','in','out'];
const MP_SNMP_NETWORK_RULE_SEVERITIES = ['warning','critical'];

/** Exact, fail-closed rule gate. General outbound alerts remains an independent prerequisite. */
function snmp_network_rules_enabled(?array$networkSettings=null,?array$alertSettings=null): bool
{
    if($networkSettings===null){$raw=cfg('network_snmp',[]);$networkSettings=is_array($raw)?$raw:[];}
    if($alertSettings===null){$raw=cfg('alerts',[]);$alertSettings=is_array($raw)?$raw:[];}
    return($networkSettings['rules_enabled']??false)===true
        &&($alertSettings['enabled']??false)===true;
}

/** Four-table runtime probe; callers fail closed when the exact gate is on. */
function snmp_network_rules_schema_available(PDO$pdo): bool
{
    try{
        $driver=(string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $st=$driver==='sqlite'
            ?$pdo->query("SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name IN(
                'network_rule_policies','network_rule_states','network_rule_alerts','network_rule_deliveries')")
            :$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN(
                'network_rule_policies','network_rule_states','network_rule_alerts','network_rule_deliveries')");
        return$st instanceof PDOStatement&&(int)$st->fetchColumn()===4;
    }catch(Throwable$e){return false;}
}

/** Strict absent-vs-partial/error lifecycle probe for retirement and tenant shutdown. */
function snmp_network_rules_lifecycle_schema_present(PDO$pdo): bool
{
    return mp_lifecycle_optional_tables_present(
        $pdo,
        "SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name IN(
          'network_rule_policies','network_rule_states','network_rule_alerts','network_rule_deliveries')",
        "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name IN(
          'network_rule_policies','network_rule_states','network_rule_alerts','network_rule_deliveries')",
        4
    );
}

/** Canonical unsigned DECIMAL(30,6), or null for non-exact input. */
function snmp_network_rule_decimal6($raw): ?string
{
    if(is_int($raw))$raw=(string)$raw;
    if(!is_string($raw))return null;
    $raw=trim($raw);
    if(preg_match('/^(0|[1-9][0-9]{0,23})(?:\.([0-9]{1,6}))?$/D',$raw,$m)!==1)return null;
    $whole=ltrim($m[1],'0');if($whole==='')$whole='0';
    return$whole.'.'.str_pad($m[2]??'',6,'0');
}

function snmp_network_rule_decimal_compare(string$a,string$b): int
{
    $a=snmp_network_rule_decimal6($a);$b=snmp_network_rule_decimal6($b);
    if($a===null||$b===null)throw new InvalidArgumentException('invalid rule decimal');
    [$aw,$af]=explode('.',$a,2);[$bw,$bf]=explode('.',$b,2);
    $cmp=(strlen($aw)<=>strlen($bw))?:strcmp($aw,$bw);
    return$cmp!==0?$cmp:strcmp($af,$bf);
}

/** Exact long division of a non-negative integer, formatted with six decimal places. */
function snmp_network_rule_divide6(string$numerator,int$divisor): string
{
    if(preg_match('/^(?:0|[1-9][0-9]*)$/D',$numerator)!==1||$divisor<1)
        throw new InvalidArgumentException('invalid rule division');
    $quotient='';$remainder=0;
    foreach(str_split($numerator)as$digit){$value=$remainder*10+(ord($digit)-48);
        $quotient.=chr(48+intdiv($value,$divisor));$remainder=$value%$divisor;}
    $quotient=ltrim($quotient,'0');if($quotient==='')$quotient='0';$fraction='';
    for($i=0;$i<6;$i++){$value=$remainder*10;$fraction.=chr(48+intdiv($value,$divisor));$remainder=$value%$divisor;}
    return$quotient.'.'.$fraction;
}

/** Convert DECIMAL(...,4) bps and ifHighSpeed Mbps to an exact six-place utilization percent. */
function snmp_network_rule_utilization_percent($bps,$speedMbps): ?string
{
    if(!is_string($bps)||preg_match('/^(0|[1-9][0-9]{0,25})\.([0-9]{4})$/D',$bps,$m)!==1)return null;
    if(!is_int($speedMbps)&&!(is_string($speedMbps)&&preg_match('/^[1-9][0-9]{0,9}$/D',$speedMbps)===1))return null;
    $speed=(int)$speedMbps;if($speed<1||$speed>4294967295)return null;
    $scaled=ltrim($m[1].$m[2],'0');if($scaled==='')$scaled='0';
    return snmp_network_rule_divide6($scaled,$speed*100000000);
}

/** @return array{state:string,value:?string} */
function snmp_network_rule_measure(array$policy,array$interface,?array$sample): array
{
    $unknown=['state'=>'unknown','value'=>null];
    $kind=(string)($policy['rule_kind']??'');$direction=(string)($policy['direction']??'');
    if(!in_array($kind,MP_SNMP_NETWORK_RULE_KINDS,true)
        ||!in_array($direction,MP_SNMP_NETWORK_RULE_DIRECTIONS,true))return$unknown;
    if((int)($interface['is_present']??0)!==1)return$unknown;

    if($kind==='link_down'){
        if($direction!=='any'||(string)($interface['admin_status']??'')!=='up')return$unknown;
        $oper=(string)($interface['oper_status']??'');
        if($oper==='up')return['state'=>'clear','value'=>'0.000000'];
        if(in_array($oper,['down','lower_layer_down'],true))return['state'=>'breach','value'=>'1.000000'];
        return$unknown;
    }

    $trigger=snmp_network_rule_decimal6($policy['threshold_value']??null);
    $clear=snmp_network_rule_decimal6($policy['clear_threshold_value']??null);
    if($trigger===null||$clear===null||snmp_network_rule_decimal_compare($clear,$trigger)>=0)return$unknown;
    $in=null;$out=null;
    if($kind==='utilization'){
        if((string)($interface['rate_state']??'')!=='current')return$unknown;
        $in=snmp_network_rule_utilization_percent($interface['in_bps']??null,$interface['high_speed_mbps']??null);
        $out=snmp_network_rule_utilization_percent($interface['out_bps']??null,$interface['high_speed_mbps']??null);
    }else{
        if(!is_array($sample)||(string)($sample['reliability_state']??'')!=='current')return$unknown;
        $suffix=$kind==='error_rate'?'errors_per_sec':'discards_per_sec';
        $in=snmp_network_rule_decimal6($sample['in_'.$suffix]??null);
        $out=snmp_network_rule_decimal6($sample['out_'.$suffix]??null);
    }
    if($in===null||$out===null)return$unknown;
    $value=$direction==='in'?$in:($direction==='out'?$out:
        (snmp_network_rule_decimal_compare($in,$out)>=0?$in:$out));
    if(snmp_network_rule_decimal_compare($value,$trigger)>=0)return['state'=>'breach','value'=>$value];
    if(snmp_network_rule_decimal_compare($value,$clear)<=0)return['state'=>'clear','value'=>$value];
    return['state'=>'hold','value'=>$value];
}

/** @return array{state:string,breach_streak:int,clear_streak:int,value:?string} */
function snmp_network_rule_state_transition(?array$prior,array$measurement): array
{
    $state=(string)($measurement['state']??'unknown');$value=$measurement['value']??null;
    $priorState=(string)($prior['condition_state']??$prior['state']??'');
    if(!in_array($state,['unknown','hold','clear','breach'],true))$state='unknown';
    if($state==='unknown'||snmp_network_rule_decimal6($value)===null)
        return['state'=>'unknown','breach_streak'=>0,'clear_streak'=>0,'value'=>null];
    $value=snmp_network_rule_decimal6($value);
    if($state==='hold')return['state'=>'hold','breach_streak'=>0,'clear_streak'=>0,'value'=>$value];
    if($state==='breach')return['state'=>'breach',
        'breach_streak'=>min(12,$priorState==='breach'
            ?(int)($prior['breach_streak']??0)+1:1),'clear_streak'=>0,'value'=>$value];
    return['state'=>'clear','breach_streak'=>0,
        'clear_streak'=>min(12,$priorState==='clear'
            ?(int)($prior['clear_streak']??0)+1:1),'value'=>$value];
}

function snmp_network_rule_message(array$policy,array$interface,string$value): string
{
    $name=trim((string)($interface['if_name']??''));
    if($name==='')$name=trim((string)($interface['if_alias']??''));
    if($name==='')$name='ifIndex '.(int)($policy['if_index']??0);
    $name=mb_substr($name,0,80);$kind=(string)($policy['rule_kind']??'');
    $direction=(string)($policy['direction']??'any');$dir=$direction==='any'?'either direction':$direction.'bound';
    if($kind==='link_down')return mb_substr("Interface {$name} is administratively up but operationally down",0,255);
    $unit=$kind==='utilization'?'%':' packets/s';
    $label=['utilization'=>'utilization','error_rate'=>'error rate','discard_rate'=>'discard rate'][$kind]??'metric';
    $trigger=snmp_network_rule_decimal6($policy['threshold_value']??null)??'0.000000';
    return mb_substr("Interface {$name} {$label} ({$dir}) is {$value}{$unit}; trigger {$trigger}{$unit}",0,255);
}

/** Enqueue one incident edge inside the caller-owned tenant transaction. */
function snmp_network_rule_enqueue(
    PDO$pdo,int$tenantId,int$alertId,string$event,?string$suppressReason=null,bool$openingBeforeOptIn=false
): void {
    if(!in_array($event,['open','resolve'],true))throw new InvalidArgumentException('invalid network rule event');
    if(!$pdo->inTransaction())throw new RuntimeException('network rule enqueue requires a transaction');
    if($tenantId!==tenant_require())throw new TenantLifecycleInvalid('network rule enqueue is outside the bound tenant');
    $st=tenant_prepare($pdo,'SELECT notification_snapshot_enabled FROM network_rule_alerts
        WHERE tenant_id=? AND id=? FOR UPDATE',$tenantId);
    $st->execute([$tenantId,$alertId]);$snapshot=$st->fetchColumn();
    if($snapshot===false)throw new TenantScopeMissing('network rule alert lineage is missing');
    if((int)$snapshot!==1)return;
    $recipients=mp_alert_recipients($pdo,$tenantId);$status=$suppressReason===null?'pending':'skipped';
    $error=$suppressReason===null?'':mb_substr($suppressReason,0,255);$now=gmdate('Y-m-d H:i:s');
    $insert=tenant_prepare($pdo,'INSERT INTO network_rule_deliveries
        (tenant_id,network_rule_alert_id,event,channel,target,status,last_error,next_try_at)
        VALUES(?,?,?,?,?,?,?,?)',$tenantId);
    if(snmp_network_ticket_enabled($pdo))
        $insert->execute([$tenantId,$alertId,$event,'svc','',$status,$error,$now]);
    if($suppressReason===null && $openingBeforeOptIn && !snmp_network_incident_open_sent($pdo,$tenantId,$alertId,true,true)){
        $status='skipped';
        $error='No opening email or webhook was sent before monitoring resumed';
    }
    $email=array_values(array_unique(array_filter(array_map(
        static fn($v):string=>trim((string)$v),$recipients['email_to']??[]),
        static fn(string$v):bool=>$v!=='')));
    if($email!==[])$insert->execute([$tenantId,$alertId,$event,'email',
        mb_substr(implode(',',$email),0,255),$status,$error,$now]);
    $targets=[];foreach(($recipients['webhooks']??[])as$webhook){if(!is_array($webhook))continue;
        $target=snmp_network_alert_webhook_target_string($webhook);
        if($target===''||isset($targets[$target]))continue;$targets[$target]=true;
        $insert->execute([$tenantId,$alertId,$event,'webhook',mb_substr($target,0,255),$status,$error,$now]);}
}

function snmp_network_rule_skip_pending(PDO$pdo,int$tenantId,int$alertId,string$reason): int
{
    if(!$pdo->inTransaction())throw new RuntimeException('network rule shutdown requires a transaction');
    $st=tenant_prepare($pdo,"UPDATE network_rule_deliveries SET status='skipped',last_error=?
        WHERE tenant_id=? AND network_rule_alert_id=? AND status='pending'",$tenantId);
    $st->execute([mb_substr($reason,0,255),$tenantId,$alertId]);return$st->rowCount();
}

/** Resolve one locked active incident with monotonic time and optional skipped delivery. */
function snmp_network_rule_resolve_locked(
    PDO$pdo,int$tenantId,array$active,int$runId,string$value,string$at,string$reason,?string$suppressReason=null,
    bool$openingBeforeOptIn=false
): void {
    if(!in_array($reason,['recovered','policy_disabled','policy_changed','retired'],true))
        throw new InvalidArgumentException('invalid network rule resolution');
    $effective=max($at,(string)$active['opened_at'],(string)$active['last_observed_at'],
        (string)($active['acked_at']??''));
    $st=tenant_prepare($pdo,"UPDATE network_rule_alerts SET status='resolved',last_interface_run_id=?,
            observed_value=?,last_observed_at=?,resolved_at=?,resolution_reason=?
        WHERE tenant_id=? AND id=? AND status IN('open','acked')",$tenantId);
    $st->execute([$runId,$value,$effective,$effective,$reason,$tenantId,(int)$active['id']]);
    if($st->rowCount()!==1)throw new RuntimeException('network rule resolution lost ownership');
    snmp_network_rule_skip_pending($pdo,$tenantId,(int)$active['id'],'Superseded by '.$reason);
    snmp_network_rule_enqueue($pdo,$tenantId,(int)$active['id'],'resolve',$suppressReason,$openingBeforeOptIn);
}

/** Only a run from this rule evidence window may update rule state, even on failure. */
function snmp_network_rule_run_admitted(PDO$pdo,int$tenantId,int$deviceId,int$runId,array$window):bool
{
    if($window['kind']!==MP_SNMP_HEALTH_MONITORING_KIND)return true;
    $profileId=0;foreach($window['targets']as$target)if($target['device_id']===$deviceId)$profileId=$target['profile_id'];
    $run=tenant_prepare($pdo,'SELECT started_at FROM network_interface_runs
        WHERE tenant_id=? AND device_id=? AND profile_id=? AND id=? AND collector_agent_id=?',$tenantId);
    $run->execute([$tenantId,$deviceId,$profileId,$runId,$window['agent_id']]);$started=$run->fetchColumn();
    return is_string($started)&&$started>snmp_health_pilot_utc($window['rules_started_at'])->format('Y-m-d H:i:s');
}

/**
 * Evaluate every exact-interface policy for one complete fenced report.
 *
 * Gate-off still lets valid clear evidence resolve an already-active incident, but blocks all new
 * opens and snapshots the recovery delivery as skipped. Unknown or hysteresis-band observations
 * reset streaks and never masquerade as recovery.
 *
 * @return array{evaluated:int,opened:int,updated:int,resolved:int,unknown:int}
 */
function snmp_network_rules_evaluate_device(
    PDO$pdo,int$tenantId,int$deviceId,int$interfaceRunId,string$observedAt,bool$allowOpen,
    ?array$admission=null,?DateTimeImmutable$now=null,?array$networkSettings=null
): array {
    if(!$pdo->inTransaction())throw new RuntimeException('network rule evaluation requires a transaction');
    if($tenantId<=0||$deviceId<=0||$interfaceRunId<=0||$tenantId!==tenant_require())
        throw new TenantLifecycleInvalid('network rule evaluation scope is invalid');
    $result=['evaluated'=>0,'opened'=>0,'updated'=>0,'resolved'=>0,'unknown'=>0];
    $window=snmp_network_evaluation_admission($pdo,$tenantId,$deviceId,'rules_enabled',$admission,$now,false);
    if($window===null)return$result;
    if($window['kind']===MP_SNMP_HEALTH_MONITORING_KIND){
        $networkSettings??=cfg('network_snmp',[]);
        if(($networkSettings['interfaces_enabled']??false)!==true
            ||!snmp_health_extra_window_admits($window,'interfaces_enabled',$deviceId,$now))return$result;
    }
    $optedIn=$window['kind']!==MP_SNMP_HEALTH_MONITORING_KIND
        ||in_array($deviceId,snmp_health_admission_opt_in($window,'rules_enabled',$now),true);
    if($optedIn&&!snmp_network_rule_run_admitted($pdo,$tenantId,$deviceId,$interfaceRunId,$window))return$result;
    $allowOpen=$allowOpen&&$optedIn&&snmp_health_extra_window_admits($window,'interfaces_enabled',$deviceId,$now);
    $since=$optedIn&&$window['kind']===MP_SNMP_HEALTH_MONITORING_KIND
        ?snmp_health_pilot_utc($window['rules_started_at'])->format('Y-m-d H:i:s'):null;
    $previousSt=tenant_prepare($pdo,'SELECT id,run_status,started_at FROM network_interface_runs
        WHERE tenant_id=? AND device_id=? AND id<? ORDER BY id DESC LIMIT 1 FOR UPDATE',$tenantId);
    $previousSt->execute([$tenantId,$deviceId,$interfaceRunId]);$previous=$previousSt->fetch();
    $previousCompletedId=is_array($previous)&&(string)$previous['run_status']==='completed'
        &&($since===null||(string)$previous['started_at']>$since)
        ?(int)$previous['id']:0;
    // Without notification admission, only maintain existing incidents in the exact health scope.
    $existingOnly=$optedIn?'':" AND EXISTS(SELECT 1 FROM network_rule_alerts a
        WHERE a.tenant_id=p.tenant_id AND a.policy_id=p.id AND a.status IN('open','acked'))";
    $policies=tenant_prepare($pdo,'SELECT p.* FROM network_rule_policies p
        WHERE p.tenant_id=? AND p.device_id=?'.$existingOnly.' ORDER BY p.id FOR UPDATE',$tenantId);
    $policies->execute([$tenantId,$deviceId]);
    foreach($policies->fetchAll()as$policy){
        $policyId=(int)$policy['id'];$ifIndex=(int)$policy['if_index'];$result['evaluated']++;
        $stateSt=tenant_prepare($pdo,'SELECT * FROM network_rule_states
            WHERE tenant_id=? AND policy_id=? FOR UPDATE',$tenantId);
        $stateSt->execute([$tenantId,$policyId]);$priorState=$stateSt->fetch();
        $activeSt=tenant_prepare($pdo,"SELECT * FROM network_rule_alerts
            WHERE tenant_id=? AND policy_id=? AND status IN('open','acked') FOR UPDATE",$tenantId);
        $activeSt->execute([$tenantId,$policyId]);$active=$activeSt->fetch();
        $notify=$allowOpen&&(!is_array($active)||$since===null||(string)$active['opened_at']>$since
            ||snmp_network_incident_open_sent($pdo,$tenantId,(int)$active['id'],true));
        if(is_array($active)&&!$notify)snmp_network_rule_skip_pending($pdo,$tenantId,(int)$active['id'],
            'Outside the current SNMP rules evidence window');

        $interfaceSt=tenant_prepare($pdo,'SELECT * FROM network_interfaces
            WHERE tenant_id=? AND device_id=? AND if_index=? FOR UPDATE',$tenantId);
        $interfaceSt->execute([$tenantId,$deviceId,$ifIndex]);$interface=$interfaceSt->fetch();
        if(!is_array($interface))throw new TenantScopeMissing('network rule interface lineage is missing');
        $sampleSt=tenant_prepare($pdo,'SELECT reliability_state,in_discards_per_sec,in_errors_per_sec,
                out_discards_per_sec,out_errors_per_sec
            FROM network_interface_metric_samples
            WHERE tenant_id=? AND device_id=? AND if_index=? AND interface_run_id=?',$tenantId);
        $sampleSt->execute([$tenantId,$deviceId,$ifIndex,$interfaceRunId]);$sample=$sampleSt->fetch();

        $priorForTransition=is_array($priorState)&&$previousCompletedId>0
            &&(int)$priorState['last_interface_run_id']===$previousCompletedId
            &&($since===null||(string)$priorState['last_evaluated_at']>$since)?$priorState:null;
        $measurement=(int)$policy['is_enabled']===1
            ?snmp_network_rule_measure($policy,$interface,is_array($sample)?$sample:null)
            :['state'=>'unknown','value'=>null];
        // Rates need both endpoints after opt-in; old counters must not create a breach across the gap.
        if($since!==null&&$previousCompletedId===0&&$policy['rule_kind']!=='link_down')
            $measurement=['state'=>'unknown','value'=>null];
        $next=snmp_network_rule_state_transition($priorForTransition,$measurement);
        $stateWrite=tenant_prepare($pdo,'INSERT INTO network_rule_states
            (tenant_id,policy_id,device_id,if_index,last_interface_run_id,condition_state,
             breach_streak,clear_streak,observed_value,last_evaluated_at)
            VALUES(?,?,?,?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE last_interface_run_id=VALUES(last_interface_run_id),
             condition_state=VALUES(condition_state),breach_streak=VALUES(breach_streak),
             clear_streak=VALUES(clear_streak),observed_value=VALUES(observed_value),
             last_evaluated_at=VALUES(last_evaluated_at)',$tenantId);
        $stateWrite->execute([$tenantId,$policyId,$deviceId,$ifIndex,$interfaceRunId,$next['state'],
            $next['breach_streak'],$next['clear_streak'],$next['value'],$observedAt]);

        if((int)$policy['is_enabled']!==1){
            if(is_array($active)){
                snmp_network_rule_resolve_locked($pdo,$tenantId,$active,$interfaceRunId,
                    (string)$active['observed_value'],$observedAt,'policy_disabled','Policy is disabled');
                $result['resolved']++;
            }
            $result['unknown']++;continue;
        }
        if($next['state']==='unknown'){$result['unknown']++;continue;}
        if($next['state']==='hold'){
            if(is_array($active)){
                $hold=tenant_prepare($pdo,'UPDATE network_rule_alerts SET last_interface_run_id=?,
                    observed_value=?,last_observed_at=? WHERE tenant_id=? AND id=? AND status IN(\'open\',\'acked\')',$tenantId);
                $hold->execute([$interfaceRunId,$next['value'],max($observedAt,(string)$active['last_observed_at']),
                    $tenantId,(int)$active['id']]);$result['updated']++;
            }
            continue;
        }
        if($next['state']==='clear'){
            if(is_array($active)&&(int)$next['clear_streak']>=(int)$policy['clear_count']){
                snmp_network_rule_resolve_locked($pdo,$tenantId,$active,$interfaceRunId,(string)$next['value'],
                    $observedAt,'recovered',$notify?null:'Outside the current SNMP rules evidence window',
                    $since!==null && (string)$active['opened_at']<=$since);
                $result['resolved']++;
            }elseif(is_array($active)){
                $clearUpdate=tenant_prepare($pdo,'UPDATE network_rule_alerts SET last_interface_run_id=?,
                    observed_value=?,last_observed_at=? WHERE tenant_id=? AND id=? AND status IN(\'open\',\'acked\')',$tenantId);
                $clearUpdate->execute([$interfaceRunId,$next['value'],
                    max($observedAt,(string)$active['last_observed_at']),$tenantId,(int)$active['id']]);
                $result['updated']++;
            }
            continue;
        }

        $message=snmp_network_rule_message($policy,$interface,(string)$next['value']);
        if(is_array($active)){
            $update=tenant_prepare($pdo,'UPDATE network_rule_alerts SET last_interface_run_id=?,observed_value=?,
                    last_observed_at=?,message=? WHERE tenant_id=? AND id=? AND status IN(\'open\',\'acked\')',$tenantId);
            $update->execute([$interfaceRunId,$next['value'],max($observedAt,(string)$active['last_observed_at']),
                $message,$tenantId,(int)$active['id']]);$result['updated']++;continue;
        }
        if(!$allowOpen||(int)$next['breach_streak']<(int)$policy['sustain_count'])continue;
        $insert=tenant_prepare($pdo,'INSERT INTO network_rule_alerts
            (tenant_id,policy_id,device_id,if_index,rule_kind,direction,severity,status,
             notification_snapshot_enabled,opened_interface_run_id,last_interface_run_id,
             threshold_snapshot,clear_threshold_snapshot,opened_value,observed_value,message,
             opened_at,last_observed_at)
            VALUES(?,?,?,?,?,?,?,\'open\',?,?,?,?,?,?,?,?,?,?)',$tenantId);
        $insert->execute([$tenantId,$policyId,$deviceId,$ifIndex,$policy['rule_kind'],$policy['direction'],
            $policy['severity'],(int)$policy['notifications_enabled'],$interfaceRunId,$interfaceRunId,
            $policy['threshold_value'],$policy['clear_threshold_value'],$next['value'],$next['value'],$message,
            $observedAt,$observedAt]);
        $alertId=(int)$pdo->lastInsertId();if($alertId<=0)throw new RuntimeException('network rule alert insert failed');
        snmp_network_rule_enqueue($pdo,$tenantId,$alertId,'open');$result['opened']++;
    }
    return$result;
}

/** Reset all streaks after a failed interface attempt without opening or clearing an incident. */
function snmp_network_rules_mark_device_unknown(
    PDO$pdo,int$tenantId,int$deviceId,int$interfaceRunId,string$at,?array$admission=null,?DateTimeImmutable$now=null
): int {
    if(!$pdo->inTransaction()||$tenantId!==tenant_require())
        throw new TenantLifecycleInvalid('network rule unknown transition requires the bound transaction');
    $window=snmp_network_evaluation_admission($pdo,$tenantId,$deviceId,'rules_enabled',$admission,$now);
    if($window===null||!snmp_network_rule_run_admitted($pdo,$tenantId,$deviceId,$interfaceRunId,$window))return 0;
    $policies=tenant_prepare($pdo,'SELECT id,if_index FROM network_rule_policies
        WHERE tenant_id=? AND device_id=? ORDER BY id FOR UPDATE',$tenantId);
    $policies->execute([$tenantId,$deviceId]);$rows=$policies->fetchAll();
    $write=tenant_prepare($pdo,'INSERT INTO network_rule_states
        (tenant_id,policy_id,device_id,if_index,last_interface_run_id,condition_state,
         breach_streak,clear_streak,observed_value,last_evaluated_at)
        VALUES(?,?,?,?,?,\'unknown\',0,0,NULL,?)
        ON DUPLICATE KEY UPDATE last_interface_run_id=VALUES(last_interface_run_id),
         condition_state=\'unknown\',breach_streak=0,clear_streak=0,observed_value=NULL,
         last_evaluated_at=VALUES(last_evaluated_at)',$tenantId);
    foreach($rows as$row)$write->execute([$tenantId,(int)$row['id'],$deviceId,(int)$row['if_index'],$interfaceRunId,$at]);
    return count($rows);
}

/** @return array<string,mixed>|null */
function snmp_network_rule_policy_sanitize(array$raw): ?array
{
    foreach(['device_id','if_index','sustain_count','clear_count']as$key)
        if(!is_int($raw[$key]??null))return null;
    $deviceId=$raw['device_id'];$ifIndex=$raw['if_index'];$sustain=$raw['sustain_count'];$clearCount=$raw['clear_count'];
    $kind=is_string($raw['rule_kind']??null)?$raw['rule_kind']:'';
    $direction=is_string($raw['direction']??null)?$raw['direction']:'';
    $severity=is_string($raw['severity']??null)?$raw['severity']:'';
    if($deviceId<1||$ifIndex<1||$ifIndex>2147483647||$sustain<1||$sustain>12||$clearCount<1||$clearCount>12
        ||!in_array($kind,MP_SNMP_NETWORK_RULE_KINDS,true)
        ||!in_array($direction,MP_SNMP_NETWORK_RULE_DIRECTIONS,true)
        ||!in_array($severity,MP_SNMP_NETWORK_RULE_SEVERITIES,true)
        ||!is_bool($raw['is_enabled']??null)||!is_bool($raw['notifications_enabled']??null))return null;
    $trigger=null;$clear=null;
    if($kind==='link_down'){
        if($direction!=='any'||($raw['threshold_value']??null)!==null
            ||($raw['clear_threshold_value']??null)!==null)return null;
    }else{
        $trigger=snmp_network_rule_decimal6($raw['threshold_value']??null);
        $clear=snmp_network_rule_decimal6($raw['clear_threshold_value']??null);
        if($trigger===null||$clear===null||snmp_network_rule_decimal_compare($trigger,'0')<=0
            ||snmp_network_rule_decimal_compare($clear,$trigger)>=0)return null;
        if($kind==='utilization'&&snmp_network_rule_decimal_compare($trigger,'100')>0)return null;
    }
    $enabled=$raw['is_enabled'];$notifications=$enabled&&$raw['notifications_enabled'];
    return['device_id'=>$deviceId,'if_index'=>$ifIndex,'rule_kind'=>$kind,'direction'=>$direction,
        'severity'=>$severity,'threshold_value'=>$trigger,'clear_threshold_value'=>$clear,
        'sustain_count'=>$sustain,'clear_count'=>$clearCount,'is_enabled'=>$enabled,
        'notifications_enabled'=>$notifications];
}

/**
 * Create or update one exact-interface rule. No delete/unretire/global activation path exists.
 *
 * @return array{id:int,created:bool,incident_resolved:bool}
 */
function snmp_network_rule_policy_save(
    PDO$pdo,int$tenantId,int$clientId,array$raw,int$actorId,?DateTimeImmutable$now=null
): array {
    $clean=snmp_network_rule_policy_sanitize($raw);
    if($clean===null||$tenantId<=0||$clientId<=0||$actorId<=0)
        throw new InvalidArgumentException('invalid network rule policy');
    return mp_active_tenant_write($pdo,$tenantId,
        static function(PDO$tx)use($tenantId,$clientId,$clean,$actorId,$now):array{
            if($tenantId!==tenant_require())throw new TenantLifecycleInvalid('network rule policy is outside the bound tenant');
            if(!snmp_network_rules_schema_available($tx))throw new RuntimeException('SNMP network rule schema is unavailable');
            $scope=tenant_prepare($tx,'SELECT d.id FROM network_devices d
                JOIN clients c ON c.tenant_id=d.tenant_id AND c.id=d.client_id
                JOIN network_interfaces i ON i.tenant_id=d.tenant_id AND i.device_id=d.id
                    AND i.if_index=? AND i.is_present=1
                JOIN network_interface_runs r ON r.tenant_id=i.tenant_id
                    AND r.device_id=i.device_id AND r.id=i.last_interface_run_id
                    AND r.run_status=\'completed\'
                WHERE d.tenant_id=? AND d.client_id=? AND d.id=? AND d.device_status<>\'retired\'
                  AND NOT EXISTS(SELECT 1 FROM network_interface_runs newer
                    WHERE newer.tenant_id=r.tenant_id AND newer.device_id=r.device_id
                      AND (newer.scheduled_at>r.scheduled_at
                        OR (newer.scheduled_at=r.scheduled_at AND newer.id>r.id)))
                FOR UPDATE',$tenantId);
            $scope->execute([$clean['if_index'],$tenantId,$clientId,$clean['device_id']]);
            if($scope->fetchColumn()===false)throw new TenantScopeMissing('network rule interface is unavailable');
            $actor=tenant_prepare($tx,'SELECT id FROM users WHERE tenant_id=? AND id=? FOR UPDATE',$tenantId);
            $actor->execute([$tenantId,$actorId]);if($actor->fetchColumn()===false)
                throw new TenantScopeMissing('network rule actor is unavailable');
            $existingSt=tenant_prepare($tx,'SELECT * FROM network_rule_policies WHERE tenant_id=?
                AND device_id=? AND if_index=? AND rule_kind=? AND direction=? FOR UPDATE',$tenantId);
            $existingSt->execute([$tenantId,$clean['device_id'],$clean['if_index'],$clean['rule_kind'],$clean['direction']]);
            $existing=$existingSt->fetch();$created=!is_array($existing);$resolved=false;
            if($created){
                $insert=tenant_prepare($tx,'INSERT INTO network_rule_policies
                    (tenant_id,device_id,if_index,rule_kind,direction,severity,threshold_value,
                     clear_threshold_value,sustain_count,clear_count,is_enabled,notifications_enabled)
                    VALUES(?,?,?,?,?,?,?,?,?,?,?,?)',$tenantId);
                $insert->execute([$tenantId,$clean['device_id'],$clean['if_index'],$clean['rule_kind'],$clean['direction'],
                    $clean['severity'],$clean['threshold_value'],$clean['clear_threshold_value'],$clean['sustain_count'],
                    $clean['clear_count'],$clean['is_enabled']?1:0,$clean['notifications_enabled']?1:0]);
                $policyId=(int)$tx->lastInsertId();
            }else{
                $policyId=(int)$existing['id'];
                $semanticChanged=(string)$existing['severity']!==$clean['severity']
                    ||snmp_network_rule_decimal6($existing['threshold_value'])!==$clean['threshold_value']
                    ||snmp_network_rule_decimal6($existing['clear_threshold_value'])!==$clean['clear_threshold_value']
                    ||(int)$existing['sustain_count']!==$clean['sustain_count']
                    ||(int)$existing['clear_count']!==$clean['clear_count'];
                $disable=(int)$existing['is_enabled']===1&&!$clean['is_enabled'];
                if($semanticChanged||$disable){
                    $activeSt=tenant_prepare($tx,"SELECT * FROM network_rule_alerts WHERE tenant_id=?
                        AND policy_id=? AND status IN('open','acked') FOR UPDATE",$tenantId);
                    $activeSt->execute([$tenantId,$policyId]);$active=$activeSt->fetch();
                    if(is_array($active)){
                        $clock=$now??new DateTimeImmutable('now',new DateTimeZone('UTC'));
                        $at=$clock->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
                        snmp_network_rule_resolve_locked($tx,$tenantId,$active,(int)$active['last_interface_run_id'],
                            (string)$active['observed_value'],$at,$disable?'policy_disabled':'policy_changed',
                            $disable?'Policy is disabled':'Policy changed');$resolved=true;
                    }
                    $reset=tenant_prepare($tx,'DELETE FROM network_rule_states WHERE tenant_id=? AND policy_id=?',$tenantId);
                    $reset->execute([$tenantId,$policyId]);
                }
                $update=tenant_prepare($tx,'UPDATE network_rule_policies SET severity=?,threshold_value=?,
                        clear_threshold_value=?,sustain_count=?,clear_count=?,is_enabled=?,notifications_enabled=?
                    WHERE tenant_id=? AND id=?',$tenantId);
                $update->execute([$clean['severity'],$clean['threshold_value'],$clean['clear_threshold_value'],
                    $clean['sustain_count'],$clean['clear_count'],$clean['is_enabled']?1:0,
                    $clean['notifications_enabled']?1:0,$tenantId,$policyId]);
            }
            if($policyId<=0)throw new RuntimeException('network rule policy write failed');
            return['id'=>$policyId,'created'=>$created,'incident_resolved'=>$resolved];
        }
    );
}

/** Terminalize one device's rule family while the caller holds tenant and device locks. */
function snmp_network_rules_retire_device(
    PDO$pdo,int$tenantId,int$deviceId,string$retiredAt
): array {
    if(!$pdo->inTransaction()||$tenantId!==tenant_require())
        throw new TenantLifecycleInvalid('network rule retirement requires the bound transaction');
    $policies=tenant_prepare($pdo,'SELECT id FROM network_rule_policies
        WHERE tenant_id=? AND device_id=? ORDER BY id FOR UPDATE',$tenantId);
    $policies->execute([$tenantId,$deviceId]);$policyIds=array_map('intval',$policies->fetchAll(PDO::FETCH_COLUMN));
    $alerts=tenant_prepare($pdo,"SELECT * FROM network_rule_alerts WHERE tenant_id=? AND device_id=?
        AND status IN('open','acked') ORDER BY id FOR UPDATE",$tenantId);
    $alerts->execute([$tenantId,$deviceId]);$active=$alerts->fetchAll();
    $skip=tenant_prepare($pdo,"UPDATE network_rule_deliveries d JOIN network_rule_alerts a
        ON a.tenant_id=d.tenant_id AND a.id=d.network_rule_alert_id
        SET d.status='skipped',d.last_error='Stopped because network device was retired'
        WHERE d.tenant_id=? AND a.tenant_id=? AND a.device_id=? AND d.status='pending'",$tenantId);
    $skip->execute([$tenantId,$tenantId,$deviceId]);$skipped=$skip->rowCount();
    foreach($active as$alert)snmp_network_rule_resolve_locked($pdo,$tenantId,$alert,
        (int)$alert['last_interface_run_id'],(string)$alert['observed_value'],$retiredAt,'retired',
        'Stopped because network device was retired');
    $disable=tenant_prepare($pdo,'UPDATE network_rule_policies SET is_enabled=0,notifications_enabled=0
        WHERE tenant_id=? AND device_id=? AND (is_enabled=1 OR notifications_enabled=1)',$tenantId);
    $disable->execute([$tenantId,$deviceId]);
    return['policies_locked'=>count($policyIds),'policies_disabled'=>$disable->rowCount(),
        'alerts_resolved'=>count($active),'deliveries_skipped'=>$skipped];
}

function snmp_network_rule_alerts_open_count(): int
{
    $pdo=db();if(!snmp_network_rules_schema_available($pdo))return 0;$tenantId=tenant_require();
    $st=tenant_prepare($pdo,"SELECT COUNT(*) FROM network_rule_alerts
        WHERE tenant_id=? AND status='open'",$tenantId);
    $st->execute([$tenantId]);return(int)$st->fetchColumn();
}

/** @return list<array<string,mixed>> */
/** $clientId (optional): one client's equipment, inside the tenant-bound query and before the LIMIT, bound
    as a parameter (the client filter on the Alerts page, audit D D12). */
function snmp_network_rule_alerts_list(string$status='active',int$limit=200,?int$clientId=null): array
{
    if(!in_array($status,['active','resolved','all'],true))$status='active';$limit=max(1,min(500,$limit));
    $pdo=db();if(!snmp_network_rules_schema_available($pdo))return[];$tenantId=tenant_require();
    $st=tenant_prepare($pdo,"SELECT a.*,d.client_id,d.site_id,d.sys_name,d.vendor,d.model,
            i.if_name,i.if_alias,i.if_descr,c.name AS client_name,s.name AS site_name,
            (SELECT da.ip_address FROM network_device_addresses da
              WHERE da.tenant_id=a.tenant_id AND da.device_id=a.device_id
              ORDER BY da.is_primary DESC,da.id LIMIT 1) AS ip_address
        FROM network_rule_alerts a
        JOIN network_devices d ON d.tenant_id=a.tenant_id AND d.id=a.device_id
        JOIN network_interfaces i ON i.tenant_id=a.tenant_id AND i.device_id=a.device_id AND i.if_index=a.if_index
        JOIN clients c ON c.tenant_id=a.tenant_id AND c.id=d.client_id
        LEFT JOIN sites s ON s.id=d.site_id AND s.client_id=c.id
        WHERE a.tenant_id=? AND d.tenant_id=? AND c.tenant_id=?
          AND ((?='active' AND a.status IN('open','acked'))
            OR (?='resolved' AND a.status='resolved') OR ?='all')".($clientId!==null?' AND d.client_id=?':'')."
        ORDER BY CASE a.severity WHEN 'critical' THEN 0 ELSE 1 END,a.opened_at DESC,a.id DESC LIMIT ?",$tenantId);
    foreach([1,2,3]as$position)$st->bindValue($position,$tenantId,PDO::PARAM_INT);
    foreach([4,5,6]as$position)$st->bindValue($position,$status,PDO::PARAM_STR);
    $next=7;if($clientId!==null)$st->bindValue($next++,$clientId,PDO::PARAM_INT);
    $st->bindValue($next,$limit,PDO::PARAM_INT);$st->execute();return$st->fetchAll();
}

function snmp_network_rule_alert_ack(int$alertId,int$userId,?DateTimeImmutable$now=null): bool
{
    if($alertId<=0||$userId<=0)return false;$pdo=db();$tenantId=tenant_require();
    if(!snmp_network_rules_schema_available($pdo))return false;
    return mp_active_tenant_write($pdo,$tenantId,
        static function(PDO$tx)use($tenantId,$alertId,$userId,$now):bool{
            $user=tenant_prepare($tx,'SELECT id FROM users WHERE tenant_id=? AND id=? FOR UPDATE',$tenantId);
            $user->execute([$tenantId,$userId]);if($user->fetchColumn()===false)return false;
            $lock=tenant_prepare($tx,'SELECT opened_at,last_observed_at FROM network_rule_alerts
                WHERE tenant_id=? AND id=? AND status=\'open\' FOR UPDATE',$tenantId);
            $lock->execute([$tenantId,$alertId]);$row=$lock->fetch();if(!is_array($row))return false;
            $clock=$now??new DateTimeImmutable('now',new DateTimeZone('UTC'));
            $at=max($clock->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
                (string)$row['opened_at'],(string)$row['last_observed_at']);
            $st=tenant_prepare($tx,"UPDATE network_rule_alerts SET status='acked',acked_at=?,acked_by=?
                WHERE tenant_id=? AND id=? AND status='open'",$tenantId);
            $st->execute([$at,$userId,$tenantId,$alertId]);return$st->rowCount()===1;
        }
    );
}

/** Read-only exact client policy/state/active-incident view for Network integrations. */
function snmp_network_rule_client_snapshot(PDO$pdo,int$tenantId,int$clientId): array
{
    if($tenantId<=0||$clientId<=0)throw new InvalidArgumentException('invalid network rule client scope');
    if(!snmp_network_rules_schema_available($pdo))return['schema_available'=>false,'policies'=>[]];
    $st=tenant_prepare($pdo,"SELECT p.*,i.if_name,i.if_alias,i.if_descr,
            rs.condition_state,rs.breach_streak,rs.clear_streak,rs.observed_value,rs.last_evaluated_at,
            a.id AS active_alert_id,a.status AS active_alert_status,a.opened_at AS active_opened_at
        FROM network_rule_policies p
        JOIN network_devices d ON d.tenant_id=p.tenant_id AND d.id=p.device_id AND d.client_id=?
        JOIN network_interfaces i ON i.tenant_id=p.tenant_id AND i.device_id=p.device_id AND i.if_index=p.if_index
        LEFT JOIN network_rule_states rs ON rs.tenant_id=p.tenant_id AND rs.policy_id=p.id
        LEFT JOIN network_rule_alerts a ON a.tenant_id=p.tenant_id AND a.policy_id=p.id
            AND a.status IN('open','acked')
        WHERE p.tenant_id=? AND d.tenant_id=? ORDER BY p.device_id,p.if_index,p.rule_kind,p.direction,p.id",$tenantId);
    $st->execute([$clientId,$tenantId,$tenantId]);return['schema_available'=>true,'policies'=>$st->fetchAll()];
}
