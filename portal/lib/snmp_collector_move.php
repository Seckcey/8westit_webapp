<?php
/** Stopped health-collector reassignment. No credential bytes are read or rewritten here. */
declare(strict_types=1);
require_once __DIR__.'/snmp_health_pilot.php';

/**
 * The CLI holds the controller operation lock and fixed pilot DB lock throughout this call;
 * operators also use the normal host deploy flock. Dry runs take the same row locks, then roll
 * back. Tenant-first ordering fences claim, report, credential-test and lifecycle writers.
 * $permitted rechecks operation ownership and Stop before the transaction can commit.
 */
function snmp_health_pilot_move_collectors(PDO$pdo,array$spec,int$toAgentId,bool$sourceRetired,
    bool$apply,?DateTimeImmutable$now,?array$rawSettings,callable$permitted):array
{
    $safe=snmp_health_pilot_spec_sanitize($spec);
    if($safe===null||$safe['duration_hours']!==null||$toAgentId<=0||$toAgentId===$safe['agent_id'])
        throw new InvalidArgumentException('invalid collector move scope');
    $result=['ok'=>false,'status'=>'refused','dry_run'=>!$apply,'changed'=>false,'source_retired'=>$sourceRetired,
        'collectors_moved'=>0,'already_moved'=>[],'site_assignment'=>null,'targets'=>[],'failures'=>[]];
    $refuse=static function(string$reason)use(&$result):void{$result['failures'][]=$reason;};
    $guard=static function()use($permitted):?string{
        if(snmp_health_pilot_state_exists())return'monitoring_state_present_finish_stop_first';
        if(snmp_health_pilot_stop_marker_present())return'stop_requested';
        return$permitted()?null:'operation_lock_not_owned';
    };
    if(($blocked=$guard())!==null){
        $refuse($blocked);return$result;
    }
    if($pdo->inTransaction())throw new RuntimeException('collector move transaction already active');
    $pdo->exec('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');$pdo->beginTransaction();
    try{
        $tenantId=$safe['tenant_id'];$clientId=$safe['client_id'];$fromAgentId=$safe['agent_id'];
        $tenant=$pdo->prepare('SELECT status FROM tenants WHERE id=? FOR UPDATE');$tenant->execute([$tenantId]);
        if($tenant->fetchColumn()!=='active')$refuse('tenant_not_active');
        $client=tenant_prepare($pdo,'SELECT id FROM clients WHERE tenant_id=? AND id=? FOR UPDATE',$tenantId);
        $client->execute([$tenantId,$clientId]);
        if($client->fetchColumn()===false)$refuse('client_not_in_tenant');
        // agents inherits tenancy; the client join makes that boundary explicit to the seam.
        $agents=tenant_prepare($pdo,'SELECT a.id,a.site_id,a.is_archived,a.isolated,a.os_name,a.agent_version,a.last_seen_at,a.capabilities_json
            FROM agents a JOIN clients c ON c.id=a.client_id AND c.tenant_id=?
            WHERE a.tenant_id=? AND a.client_id=? AND a.id IN (?,?) ORDER BY a.id FOR UPDATE',$tenantId);
        $agents->execute([$tenantId,$tenantId,$clientId,$fromAgentId,$toAgentId]);$byId=[];
        foreach($agents->fetchAll()as$row)$byId[(int)$row['id']]=$row;
        $source=$byId[$fromAgentId]??null;$target=$byId[$toAgentId]??null;
        $settings=snmp_foundation_settings($rawSettings);$clock=snmp_collector_now($now);
        $freshAfter=snmp_collector_db_time($clock->modify('-'.$settings['collector_stale_after_sec'].' seconds'));
        if($source===null)$refuse('source_agent_not_in_tenant_client');
        elseif(!$sourceRetired&&(string)($source['last_seen_at']??'')>=$freshAfter)$refuse('source_recently_seen_use_source_retired');
        if($target===null)$refuse('target_agent_not_in_tenant_client');
        else{
            if((int)$target['is_archived']!==0)$refuse('target_agent_archived');
            if((int)$target['isolated']!==0)$refuse('target_agent_isolated');
            if(!snmp_health_pilot_agent_supported($target)||version_compare((string)$target['agent_version'],'1.26.24','<'))
                $refuse('target_requires_windows_1_26_24_and_snmp_collector');
            if((string)($target['last_seen_at']??'')<$freshAfter)$refuse('target_agent_not_recently_seen');
        }
        $sourceSite=$source===null||$source['site_id']===null?null:(int)$source['site_id'];
        $targetSite=$target===null||$target['site_id']===null?null:(int)$target['site_id'];
        $pending=[];$profileSites=[];$assignSiteId=null;
        foreach($safe['targets']as$t){
            $tag='profile_'.$t['profile_id'];
            $st=tenant_prepare($pdo,"SELECT p.site_id,s.id AS profile_site_id,p.cidrs_json,p.protocol_policy,p.is_enabled AS profile_enabled,
                    p.lease_owner_agent_id,p.lease_token_hash,p.lease_acquired_at,p.lease_renewed_at,p.lease_expires_at,
                    nc.agent_id,nc.is_enabled AS collector_enabled,d.site_id AS device_site_id,d.device_status,
                    cr.protocol_version,cr.security_level,cr.auth_protocol,cr.privacy_protocol,cr.is_active
                FROM network_scan_profiles p
                LEFT JOIN sites s ON s.id=p.site_id AND s.client_id=p.client_id
                JOIN network_collectors nc ON nc.tenant_id=p.tenant_id AND nc.profile_id=p.id AND nc.id=?
                JOIN network_credentials cr ON cr.tenant_id=p.tenant_id AND cr.client_id=p.client_id AND cr.id=p.credential_id
                JOIN network_devices d ON d.tenant_id=p.tenant_id AND d.client_id=p.client_id AND d.discovery_profile_id=p.id AND d.id=?
                JOIN network_device_addresses a ON a.tenant_id=d.tenant_id AND a.device_id=d.id AND a.is_primary=1 AND a.ip_address=?
                WHERE p.tenant_id=? AND p.client_id=? AND p.id=? FOR UPDATE",$tenantId);
            $st->execute([$t['collector_id'],$t['device_id'],$t['ip'],$tenantId,$clientId,$t['profile_id']]);$rows=$st->fetchAll();
            if(count($rows)!==1){$refuse($tag.':target_relationship_mismatch');continue;}
            $row=$rows[0];$owner=(int)$row['agent_id'];
            if(!in_array($owner,[$fromAgentId,$toAgentId],true))$refuse($tag.':collector_agent_mismatch');
            if((int)$row['collector_enabled']!==0)$refuse($tag.':collector_enabled');
            if((int)$row['profile_enabled']!==0)$refuse($tag.':profile_enabled');
            foreach(['lease_owner_agent_id','lease_token_hash','lease_acquired_at','lease_renewed_at','lease_expires_at']as$key)
                if($row[$key]!==null){$refuse($tag.':lease_not_clear');break;}
            $site=$row['site_id']===null?null:(int)$row['site_id'];
            $profileSites[]=$site;
            if($site!==null&&$row['profile_site_id']===null)$refuse($tag.':site_not_in_client');
            if(($site!==null&&($site!==$sourceSite||($targetSite!==null&&$site!==$targetSite)))
                ||($site===null&&$sourceSite!==$targetSite)
                ||($row['device_site_id']!==null&&(int)$row['device_site_id']!==$site))$refuse($tag.':site_mismatch');
            if((string)$row['protocol_policy']!=='v3_only'||(string)$row['protocol_version']!=='v3'
                ||(string)$row['security_level']!=='auth_priv'||(int)$row['is_active']!==1
                ||!in_array((string)$row['auth_protocol'],['sha1','sha256'],true)||(string)$row['privacy_protocol']!=='aes128')
                $refuse($tag.':active_v3_auth_priv_credential_required');
            if((string)$row['device_status']==='retired'
                ||snmp_profile_cidrs_sanitize(json_decode((string)$row['cidrs_json'],true),1)!==[$t['ip'].'/32'])
                $refuse($tag.':exact_health_target_required');
            /* Reject extra saved targets/primary addresses instead of moving an ambiguous profile. */
            $devices=tenant_prepare($pdo,"SELECT d.id,a.ip_address FROM network_devices d
                JOIN network_device_addresses a ON a.tenant_id=d.tenant_id AND a.device_id=d.id AND a.is_primary=1
                WHERE d.tenant_id=? AND d.client_id=? AND d.discovery_profile_id=? AND d.device_status<>'retired' FOR UPDATE",$tenantId);
            $devices->execute([$tenantId,$clientId,$t['profile_id']]);$saved=$devices->fetchAll();
            if(count($saved)!==1||(int)$saved[0]['id']!==$t['device_id']||(string)$saved[0]['ip_address']!==$t['ip'])
                $refuse($tag.':saved_target_set_mismatch');
            $duplicate=tenant_prepare($pdo,'SELECT id FROM network_collectors
                WHERE tenant_id=? AND profile_id=? AND agent_id=? AND id<>? FOR UPDATE',$tenantId);
            $duplicate->execute([$tenantId,$t['profile_id'],$toAgentId,$t['collector_id']]);
            if($duplicate->fetchColumn()!==false)$refuse($tag.':replacement_already_has_collector');
            $status=$owner===$toAgentId?'already_moved':'pending';
            $result['targets'][]=$t+['status'=>$status];
            if($owner===$toAgentId)$result['already_moved'][]=$t['collector_id'];
            elseif($owner===$fromAgentId)$pending[]=$t;
        }
        if(count(array_unique($profileSites,SORT_REGULAR))>1)$refuse('profile_sites_must_match');
        // Infer a missing replacement site only from a unanimous, non-null, client-owned site.
        // Site-less profiles instead require identical source/target sites, including both null.
        if($targetSite===null&&$profileSites!==[]&&!in_array(null,$profileSites,true)
            &&count(array_unique($profileSites,SORT_REGULAR))===1)$assignSiteId=$profileSites[0];
        /* All reads are limited to the named profiles. Finished work remains historical evidence
           of the old computer, including interface/LLDP runs, scans, samples and receipts. */
        $profileIds=array_column($safe['targets'],'profile_id');$marks=implode(',',array_fill(0,count($profileIds),'?'));
        $work=[
            'network_credential_tests'=>tenant_prepare($pdo,"SELECT id FROM network_credential_tests
                WHERE tenant_id=? AND profile_id IN ($marks) AND request_status IN ('queued','running') ORDER BY id FOR UPDATE",$tenantId),
            'network_scan_runs'=>tenant_prepare($pdo,"SELECT id FROM network_scan_runs
                WHERE tenant_id=? AND profile_id IN ($marks) AND run_status IN ('queued','running') ORDER BY id FOR UPDATE",$tenantId),
            'network_poll_runs'=>tenant_prepare($pdo,"SELECT id FROM network_poll_runs
                WHERE tenant_id=? AND profile_id IN ($marks) AND run_status IN ('queued','running') ORDER BY id FOR UPDATE",$tenantId),
        ];
        if(snmp_collector_interface_runs_available($pdo))$work['network_interface_runs']=tenant_prepare($pdo,
            "SELECT id FROM network_interface_runs WHERE tenant_id=? AND profile_id IN ($marks)
                AND run_status IN ('queued','running') ORDER BY id FOR UPDATE",$tenantId);
        if(snmp_collector_lldp_runs_available($pdo))$work['network_lldp_runs']=tenant_prepare($pdo,
            "SELECT id FROM network_lldp_runs WHERE tenant_id=? AND profile_id IN ($marks)
                AND run_status IN ('queued','running') ORDER BY id FOR UPDATE",$tenantId);
        foreach($work as$table=>$st){
            $st->execute(array_merge([$tenantId],$profileIds));
            if($st->fetchColumn()!==false)$refuse($table.':unfinished_work');
        }
        if(($blocked=$guard())!==null)$refuse($blocked);
        if($result['failures']!==[]){$pdo->rollBack();return$result;}
        $result['ok']=true;$result['would_move']=array_column($pending,'collector_id');
        if($assignSiteId!==null)$result['site_assignment']=['agent_id'=>$toAgentId,'site_id'=>$assignSiteId,'status'=>'would_assign'];
        if(!$apply||($pending===[]&&$assignSiteId===null)){
            $pdo->rollBack();$result['status']=$pending===[]&&$assignSiteId===null?'already_moved':'ready';return$result;
        }
        if($assignSiteId!==null){
            $up=tenant_prepare($pdo,'UPDATE agents a JOIN clients c ON c.id=a.client_id AND c.tenant_id=?
                SET a.site_id=? WHERE a.tenant_id=? AND a.client_id=? AND a.id=? AND a.is_archived=0
                AND (a.site_id IS NULL OR a.site_id=?)',$tenantId);
            $up->execute([$tenantId,$assignSiteId,$tenantId,$clientId,$toAgentId,$assignSiteId]);
            if($up->rowCount()!==1)throw new RuntimeException('collector site changed before update');
            mp_audit_write($pdo,$tenantId,null,$toAgentId,'snmp_collector_site_assigned',
                'client#'.$clientId.' agent#'.$toAgentId.' site#'.$assignSiteId,'',true);
        }
        foreach($pending as$t){
            $up=tenant_prepare($pdo,'UPDATE network_collectors SET agent_id=?,assigned_at=?,last_success_at=NULL
                WHERE tenant_id=? AND id=? AND profile_id=? AND agent_id=? AND is_enabled=0',$tenantId);
            $up->execute([$toAgentId,snmp_collector_db_time($clock),$tenantId,$t['collector_id'],$t['profile_id'],$fromAgentId]);
            if($up->rowCount()!==1)throw new RuntimeException('collector move changed before update');
        }
        /* audit_log.detail is 512 characters. Split large exact scopes, never silently truncate
           a target; each row repeats both computers and the explicit live-source override. */
        $prefix='client#'.$clientId.' from_agent#'.$fromAgentId.' to_agent#'.$toAgentId
            .' source_retired='.($sourceRetired?'1':'0').' targets=';$detail=$prefix;
        foreach($pending as$t){
            $part=$t['profile_id'].':'.$t['collector_id'].':'.$t['device_id'].':'.$t['ip'].';';
            if(strlen($detail.$part)>512){mp_audit_write($pdo,$tenantId,null,$toAgentId,'snmp_collectors_moved',$detail,'',true);$detail=$prefix;}
            $detail.=$part;
        }
        if($pending!==[])mp_audit_write($pdo,$tenantId,null,$toAgentId,'snmp_collectors_moved',$detail,'',true);
        if($guard()!==null)throw new RuntimeException('collector move admission or operation changed');
        if(!$pdo->commit())throw new RuntimeException('collector move commit failed');
        $result['changed']=true;$result['collectors_moved']=count($pending);$result['status']=$pending===[]?'site_assigned':'moved';
        if($assignSiteId!==null)$result['site_assignment']['status']='assigned';
        foreach($result['targets']as&$t)if($t['status']==='pending')$t['status']='moved';unset($t);
        return$result;
    }catch(Throwable$e){if($pdo->inTransaction())$pdo->rollBack();throw$e;}
}
