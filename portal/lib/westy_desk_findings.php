<?php
/** Findings from the last reports already held by the portal. */
declare(strict_types=1);

const WESTY_DESK_DETAIL_LIMIT = 12;

/** Match neighbouring check-in times once per client using the already scoped fleet snapshot. */
function westy_desk_quiet_peers(array $agents,int $tenantId,int $now):array
{
    $clients=[];$peers=[];
    foreach ($agents as $agent) {
        if ((int)$agent['tenant_id']!==$tenantId || empty($agent['client_id']) || !empty($agent['is_archived']) || empty($agent['last_seen_at'])) continue;
        $seen=strtotime($agent['last_seen_at'].' UTC');
        if ($seen!==false && $now-$seen>2.5*max(30,(int)($agent['heartbeat_secs']??60)))
            $clients[$agent['client_id']][(int)$agent['id']]=$seen;
    }
    foreach ($clients as $times) {
        asort($times,SORT_NUMERIC);$previousId=null;$previousTime=0;
        foreach ($times as $id=>$seen) {
            if ($previousId!==null && $seen-$previousTime<=900) { $peers[$id]=true;$peers[$previousId]=true; }
            $previousId=$id;$previousTime=$seen;
        }
    }
    return $peers;
}

/** Use the queue's priority order for detailed reads. Remaining rows use evidence already on the page. */
function westy_desk_page_notes(PDO $pdo,int $tenantId,array $items,array $alerts,array $agents):array
{
    if ($tenantId!==tenant_require()) return [];
    $byAlert=array_column($alerts,null,'id');$byAgent=array_column($agents,null,'id');
    $notes=[];$details=0;$peers=null;$now=time();
    foreach ($items as $item) {
        if ($item['kind']!=='alert') continue;
        $id=(int)($item['alert_id']??0);$aid=(int)$item['agent_id'];
        $alert=$byAlert[$id]??null;$agent=$byAgent[$aid]??null;
        if (!$agent || !$alert || (int)$agent['tenant_id']!==$tenantId || !empty($agent['is_archived']) || (int)$alert['agent_id']!==$aid
            || !in_array($alert['status'],['open','acked'],true) || !westy_desk_supported($alert['rule_key'])) continue;
        if (++$details<=WESTY_DESK_DETAIL_LIMIT) {
            $notes[$id]=westy_desk_summary(westy_desk_facts($pdo,$tenantId,$alert,$agent,$now));
        } elseif ($alert['rule_key']==='native_failed_services') {
            $notes[$id]=westy_desk_summary(['rule_key'=>$alert['rule_key'],'failed_count'=>isset($alert['last_val'])?(int)$alert['last_val']:null,'restart_required'=>null]);
        } else {
            $peers??=westy_desk_quiet_peers($agents,$tenantId,$now);
            if (empty($agent['last_seen_at']) || empty($alert['opened_at'])) $notes[$id]=westy_desk_cause_summary('unknown');
            elseif ($agent['last_seen_at']>$alert['opened_at']) $notes[$id]='The computer checked in after this alert opened.';
            elseif (isset($peers[$aid])) $notes[$id]=westy_desk_cause_summary('site_outage');
            else $notes[$id]='The computer has not checked in since this alert opened.';
        }
    }
    return $notes;
}

function westy_desk_supported(string $ruleKey): bool
{
    return in_array($ruleKey,['offline','native_failed_services'],true);
}

function westy_desk_facts(PDO $pdo,int $tenantId,array $alert,array $agent,?int $now=null): array
{
    $key=$alert['rule_key']??'';
    if (!westy_desk_supported($key) || $tenantId!==tenant_require() || (int)($alert['agent_id']??0)!==(int)($agent['id']??0)) return [];
    $now??=time();
    $id=(int)$agent['id'];
    try {
        $q=$pdo->prepare("SELECT a.client_id,a.last_seen_at,l.opened_at,l.last_val FROM agents a JOIN alerts l ON l.agent_id=a.id
            WHERE a.tenant_id=? AND a.id=? AND a.is_archived=0 AND l.id=? AND l.rule_key=? AND l.status IN ('open','acked')");
        $q->execute([$tenantId,$id,$alert['id'],$key]);
        $row=$q->fetch(PDO::FETCH_ASSOC);
        if (!$row) return [];
        if ($key==='native_failed_services') {
            $q=tenant_prepare($pdo,'SELECT n.data_json,n.received_at FROM native_telemetry_latest n JOIN agents a
                ON a.id=n.agent_id AND a.tenant_id=n.tenant_id AND a.client_id=n.client_id AND a.is_archived=0
                WHERE n.tenant_id=? AND n.agent_id=? AND n.client_id=? AND n.binding_since<=?');
            $q->execute([$tenantId,$id,$row['client_id'],$row['opened_at']]);
            $sample=$q->fetch(PDO::FETCH_ASSOC);
            $data=$sample?json_decode($sample['data_json'],true,flags:JSON_THROW_ON_ERROR):[];
            return ['rule_key'=>$key,'failed_count'=>isset($data['services']['failed_count'])?(int)$data['services']['failed_count']:
                    (isset($row['last_val'])?(int)$row['last_val']:null),
                'since'=>$row['opened_at'],'restart_required'=>$data['updates']['reboot_required']??null,
                'sample_age_minutes'=>$sample?max(0,intdiv($now-strtotime($sample['received_at'].' UTC'),60)):null];
        }
        $q=$pdo->prepare('SELECT m.uptime_secs FROM agent_metrics_latest m JOIN agents a ON a.id=m.agent_id
            WHERE a.tenant_id=? AND a.id=? AND a.is_archived=0');
        $q->execute([$tenantId,$id]);
        $uptime=$q->fetchColumn();
        $seen=$row['last_seen_at']===null?null:strtotime($row['last_seen_at'].' UTC');
        $gatewayDown=alert_dependency_reason($pdo,$id,$gatewayAvailable)!==null;
        if (!$gatewayAvailable) return [];
        $facts=['rule_key'=>$key,'minutes_since_seen'=>is_int($seen)?max(0,intdiv($now-$seen,60)):null,
            'peer_count'=>null,'gateway_down'=>$gatewayDown,
            'last_job'=>'none','job_age_minutes'=>null,'job_before_offline'=>false,
            'uptime_secs'=>is_numeric($uptime)?(int)$uptime:null];
        if (!is_int($seen) || $seen>strtotime($row['opened_at'].' UTC') || $row['client_id']===null) return $facts;
        $facts['peer_count']=0;
        $q=$pdo->prepare('SELECT last_seen_at,heartbeat_secs FROM agents WHERE tenant_id=? AND client_id=?
            AND is_archived=0 AND id<>? AND last_seen_at BETWEEN ? AND ?');
        $q->execute([$tenantId,$row['client_id'],$id,gmdate('Y-m-d H:i:s',$seen-900),gmdate('Y-m-d H:i:s',$seen+900)]);
        while ($peer=$q->fetch(PDO::FETCH_ASSOC)) {
            if ($now-strtotime($peer['last_seen_at'].' UTC')>2.5*max(30,(int)($peer['heartbeat_secs']??60))) ++$facts['peer_count'];
        }
        $q=$pdo->prepare("SELECT j.job_type,j.picked_at,CASE WHEN j.job_type IN ('linux_operation','macos_operation')
            THEN j.payload END AS operation FROM jobs j JOIN agents a ON a.id=j.agent_id
            WHERE a.tenant_id=? AND a.id=? AND a.is_archived=0 AND j.picked_at<=? AND j.status<>'queued'
            AND (j.delivered_via='poll' OR (j.delivered_via='realtime' AND j.status IN ('done','error')
                AND j.exit_code IS NOT NULL AND j.finished_at BETWEEN j.picked_at AND ?))
            ORDER BY j.picked_at DESC,j.id DESC LIMIT 1");
        $q->execute([$tenantId,$id,$row['last_seen_at'],$row['last_seen_at']]);
        if ($job=$q->fetch(PDO::FETCH_ASSOC)) {
            $op=json_decode($job['operation']??'',true);
            $kind=($op['schema']??null)==='milepost.native_job.v1'?($op['operation']??null):$job['job_type'];
            $facts['last_job']=match($kind){'restart','reboot'=>'restart','agent_update'=>'agent_update','patch_install','package_install'=>'patch_install',default=>'other'};
            $picked=strtotime($job['picked_at'].' UTC');
            $facts['job_age_minutes']=max(0,intdiv($now-$picked,60));
            $facts['job_before_offline']=$seen-$picked<=3600;
        }
        return $facts;
    } catch (TenantScopeMissing|TenantNotScoped $e) { throw $e; }
    catch (Throwable) { return []; }
}

function westy_desk_likely_cause(array $facts): string
{
    if (($facts['rule_key']??null)!=='offline') return 'unknown';
    if ($facts['gateway_down']) return 'gateway_down';
    if ($facts['peer_count']===null || $facts['minutes_since_seen']===null) return 'unknown';
    if ($facts['peer_count']>0) return 'site_outage';
    if ($facts['job_before_offline'] && $facts['last_job']==='restart') return 'after_restart_job';
    if ($facts['job_before_offline'] && $facts['last_job']==='agent_update') return 'after_agent_update';
    return 'single_device';
}

function westy_desk_summary(array $facts): string
{
    if (!$facts) return '';
    if ($facts['rule_key']==='native_failed_services') {
        if ($facts['failed_count']===0) return 'The last report showed no failed services.';
        if ($facts['failed_count']===null) return 'The failed service count is unavailable.';
        return $facts['restart_required']===true?'The computer reported failed services and a restart is pending.':'The computer reported failed services.';
    }
    return westy_desk_cause_summary(westy_desk_likely_cause($facts));
}

function westy_desk_cause_summary(string $cause):string
{
    return match($cause) {
        'site_outage'=>'Other computers for this client stopped checking in around the same time.',
        'gateway_down'=>'The network gateway for this computer is offline.',
        'after_restart_job'=>'The computer stopped checking in shortly after receiving a restart command.',
        'after_agent_update'=>'The computer stopped checking in shortly after receiving an agent update.',
        'single_device'=>'Only this computer appears to have stopped checking in around this time.',
        default=>'There is too little check-in history to identify a likely cause.',
    };
}
