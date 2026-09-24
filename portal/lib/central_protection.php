<?php
/** Read-only customer protection. Receipts establish identity only, never health. */
declare(strict_types=1);
require_once __DIR__ . '/bitdefender_customer_deployment.php';

function central_protection_unknown(): array
{
    return ['contract'=>'central.protection.v1','state'=>'unavailable','observed_at'=>null,
        'installed'=>'unknown','licensed'=>'unknown','policy'=>'unknown','current'=>'unknown'];
}

function central_protection_project(array $e, int $now): array
{
    $out=central_protection_unknown();
    $at=is_string($e['observed_at']??null)?strtotime($e['observed_at']):false;
    if ($at===false || $at>$now+5 || ($e['detail_state']??'')==='unavailable') return $out;
    $out['observed_at']=gmdate('Y-m-d\TH:i:s\Z',$at);
    $out['installed']=trim((string)($e['security_agent']['product_version']??''))!==''?'yes':'unknown';
    $out['licensed']=match($e['license_state']??'') {'active'=>'yes','expired','none_or_not_applicable'=>'no',default=>'unknown'};
    $out['policy']=match($e['policy']['state']??'') {'applied'=>'applied','not_applied'=>'not_applied',default=>'unknown'};
    if ($now-$at>900 || ($e['detail_state']??'')==='stale') { $out['state']='stale'; return $out; }
    if (($e['detail_state']??'')!=='complete') return central_protection_unknown();
    $seen=is_string($e['last_seen_at']??null)?strtotime($e['last_seen_at']):false;
    $updated=is_string($e['security_agent']['last_update_at']??null)?strtotime($e['security_agent']['last_update_at']):false;
    $current=$out['installed']==='yes' && $out['licensed']==='yes' && $out['policy']==='applied'
        && ($e['protection_state']??'')==='agent_current' && ($e['online_state']??'')==='online'
        && $seen!==false && $seen<=$now+5 && $now-$seen<=900
        && $updated!==false && $updated<=$now+5 && $now-$updated<=86400
        && ($e['product_outdated']??null)===false && ($e['security_agent']['signatures_outdated']??'')==='no'
        && ($e['modules']['antimalware']??'')==='enabled'
        && ($e['malware']['infected']??'')==='no' && ($e['malware']['detected_last_24h']??'')==='no';
    $out['current']=$current?'yes':(($e['protection_state']??'')==='attention_required' || $out['licensed']==='no'
        || $out['policy']==='not_applied' || ($e['modules']['antimalware']??'')==='disabled'?'no':'unknown');
    $out['state']=$current?'current':($out['current']==='no'?'attention':'unavailable');
    return $out;
}

/** Latest exact company-bound, explicitly confirmed endpoint link. No hostname matching. */
function central_protection_links(PDO $pdo, array $b, array $ids): array
{
    if ($ids===[]) return [];
    $out=[];
    foreach ($ids as $id) {
        $st=tenant_prepare($pdo,'SELECT d.id,d.endpoint_ref,d.match_confidence,r.tenant_slug,r.customer_id,r.company_ref,r.mapping_revision
            FROM bitdefender_deployments d JOIN bitdefender_customer_deployments r
            ON r.deployment_id=d.id AND r.tenant_id=:receipt_tenant AND r.job_id=d.job_id
            WHERE d.tenant_id=:tenant AND d.agent_id=:agent AND r.client_id=:client AND r.customer_id=:customer
            AND NOT EXISTS (SELECT 1 FROM bitdefender_deployments newer WHERE newer.tenant_id=d.tenant_id AND newer.agent_id=d.agent_id AND newer.id>d.id)
            AND NOT EXISTS (SELECT 1 FROM bitdefender_deployments rival JOIN bitdefender_customer_deployments rr
                ON rr.deployment_id=rival.id AND rr.tenant_id=:rival_receipt_tenant
                WHERE rival.tenant_id=:rival_tenant AND rival.agent_id<>d.agent_id AND rival.endpoint_ref=d.endpoint_ref
                AND rr.company_ref=r.company_ref AND rival.match_confidence=\'confirmed\')
            ORDER BY d.id DESC LIMIT 1');
        $st->execute(['receipt_tenant'=>$b['provider_tenant_id'],'tenant'=>$b['provider_tenant_id'],
            'rival_receipt_tenant'=>$b['provider_tenant_id'],'rival_tenant'=>$b['provider_tenant_id'],
            'agent'=>$id,'client'=>$b['client_id'],'customer'=>$b['customer_id']]);
        $link=$st->fetch(PDO::FETCH_ASSOC);
        if (is_array($link) && $link['match_confidence']==='confirmed'
            && mp_security_gateway_reference_valid($link['endpoint_ref'],'endpoint')) $out[$id]=$link;
    }
    return $out;
}

function central_protection_read(PDO $pdo, array $b, array $rows, array $raw, int $now, ?callable $read=null): array
{
    $out=[]; $ids=array_map(fn($r)=>(int)$r['id'],$rows);
    foreach ($ids as $id) $out[$id]=central_protection_unknown();
    try {
        $links=central_protection_links($pdo,$b,$ids); $catalogues=[];
        foreach ($links as $id=>$link) {
            if (count(array_filter($links,fn($other)=>$other['endpoint_ref']===$link['endpoint_ref'] && $other['company_ref']===$link['company_ref']))!==1) continue;
            $scope=$link['tenant_slug'];
            if (!isset($catalogues[$scope])) $catalogues[$scope]=$read===null
                ?bd_customer_read($scope,$b['customer_id'],'endpoints',$raw,null,$now):$read($scope,$b['customer_id']);
            $response=$catalogues[$scope];
            $expected=['tenant'=>$scope,'customer_id'=>$b['customer_id'],'company_ref'=>$link['company_ref'],'mapping_revision'=>(int)$link['mapping_revision']];
            if (($response['ok']??false)!==true || !bd_customer_binding_same($expected,$response['binding']??[])) continue;
            $matches=array_values(array_filter($response['data']??[],fn($e)=>($e['endpoint_ref']??null)===$link['endpoint_ref']));
            if (count($matches)!==1) continue;
            $out[$id]=central_protection_project($matches[0],$now);
        }
        // An endpoint reassignment while the provider was read invalidates the whole projection.
        if ($links!==central_protection_links($pdo,$b,$ids)) return array_fill_keys($ids,central_protection_unknown());
    } catch (Throwable) { return array_fill_keys($ids,central_protection_unknown()); }
    return $out;
}
