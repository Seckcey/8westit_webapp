<?php
/**
 * Milepost network scanning consent: who allowed a discovery profile's exact ranges to be scanned.
 *
 * A consent is valid only while it is unrevoked, its ranges hash equals the profile's current ranges,
 * and its approving user is still an active admin of the same tenant. A lapse is permanent: once a
 * claim, renewal or check sees a consent whose ranges changed or whose admin is gone (demoted,
 * disabled, moved or deleted), it is marked revoked with that reason, and restoring the admin or the
 * ranges never brings it back. A new consent is needed. Recording a new consent replaces the
 * profile's earlier one. Revoking or a lapse stops scans at once: unfinished discovery runs are
 * cancelled and the profile's scan lease is cleared in the same transaction.
 *
 * Consent applies to discovery profiles only. A profile that health monitoring has ever used is
 * refused for record and revoke, so these paths can never clear a health, port-listing or
 * link-mapping lease. Every read and write carries the tenant boundary; the validity reads are
 * locking reads, so a revoke that commits while a claim waits is seen. Audit rows hold ids, counts
 * and the lapse reason only, never ranges, usernames or credentials.
 *
 * PDO-injected plumbing; the caller decides who may call it (the future page caller is admin-only).
 */
declare(strict_types=1);
require_once __DIR__.'/bootstrap.php';
require_once __DIR__.'/tenancy.php';
require_once __DIR__.'/snmp_foundation.php';

const MP_SNMP_DISCOVERY_CONSENT_CONFIRM_MAX = 128;

/** Canonical sorted ranges and their hash, or null when the ranges are not a valid private profile scope. */
function snmp_discovery_consent_ranges($cidrs):?array
{
    $clean=snmp_profile_cidrs_sanitize($cidrs,4096);if($clean===null)return null;
    sort($clean,SORT_STRING);$json=json_encode($clean,JSON_UNESCAPED_SLASHES);
    return is_string($json)?['ranges'=>$clean,'json'=>$json,'sha256'=>hash('sha256',$json)]:null;
}

/** True while the table exists; a database without it gives no valid consent (fail closed). */
function snmp_discovery_consent_schema_available(PDO $pdo):bool
{
    $st=$pdo->prepare("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='network_scan_consents' LIMIT 1");
    $st->execute();return $st->fetchColumn()!==false;
}

/** A profile health monitoring has ever used (a health run or a latest-health row) is never a consent profile. */
function snmp_discovery_profile_is_health(PDO $pdo,int $tenantId,int $profileId):bool
{
    $has=$pdo->prepare("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='network_poll_runs' LIMIT 1");
    $has->execute();if($has->fetchColumn()===false)return false;
    $st=tenant_prepare($pdo,'SELECT (EXISTS(SELECT 1 FROM network_poll_runs r WHERE r.tenant_id=? AND r.profile_id=?)
        OR EXISTS(SELECT 1 FROM network_device_poll_state s WHERE s.tenant_id=? AND s.profile_id=?)) AS used',$tenantId);
    $st->execute([$tenantId,$profileId,$tenantId,$profileId]);return(int)$st->fetchColumn()===1;
}

/**
 * The profile's current consent and whether it holds. Locking reads (FOR SHARE, or FOR UPDATE when
 * the caller will write), so they see the latest committed revoke and wait for one in flight.
 * @return array{valid:bool,consent_id:?int,lapse:?string}
 */
function snmp_discovery_consent_state(PDO $pdo,int $tenantId,int $clientId,int $profileId,bool $forUpdate=false):array
{
    $none=['valid'=>false,'consent_id'=>null,'lapse'=>null];$lock=$forUpdate?'FOR UPDATE':'FOR SHARE';
    if($tenantId<=0||$clientId<=0||$profileId<=0||!snmp_discovery_consent_schema_available($pdo))return$none;
    $consent=tenant_prepare($pdo,"SELECT c.id,c.ranges_sha256,c.approved_by_user_id FROM network_scan_consents c
        WHERE c.tenant_id=? AND c.client_id=? AND c.profile_id=? AND c.revoked_at IS NULL ORDER BY c.id DESC LIMIT 1 $lock",$tenantId);
    $consent->execute([$tenantId,$clientId,$profileId]);$row=$consent->fetch();
    if(!is_array($row))return$none;$id=(int)$row['id'];
    $profile=tenant_prepare($pdo,"SELECT p.cidrs_json FROM network_scan_profiles p WHERE p.tenant_id=? AND p.client_id=? AND p.id=? $lock",$tenantId);
    $profile->execute([$tenantId,$clientId,$profileId]);$json=$profile->fetchColumn();
    $ranges=is_string($json)?snmp_discovery_consent_ranges(json_decode($json,true)):null;
    if($ranges===null||!hash_equals((string)$row['ranges_sha256'],$ranges['sha256']))return['valid'=>false,'consent_id'=>$id,'lapse'=>'ranges_changed'];
    $approver=$row['approved_by_user_id']===null?0:(int)$row['approved_by_user_id'];
    $admin=false;
    if($approver>0){
        $user=tenant_prepare($pdo,"SELECT u.id FROM users u WHERE u.tenant_id=? AND u.id=? AND u.role='admin' AND u.is_active=1 FOR SHARE",$tenantId);
        $user->execute([$tenantId,$approver]);$admin=$user->fetchColumn()!==false;
    }
    return$admin?['valid'=>true,'consent_id'=>$id,'lapse'=>null]:['valid'=>false,'consent_id'=>$id,'lapse'=>'admin_lost'];
}

/** The profile has a valid consent for exactly its current ranges, given by a still-active admin of the tenant. */
function snmp_discovery_consent_valid(PDO $pdo,int $tenantId,int $clientId,int $profileId):bool
{
    return snmp_discovery_consent_state($pdo,$tenantId,$clientId,$profileId)['valid'];
}

/** Cancel the profile's unfinished discovery runs and clear its scan lease (never a health generation's). */
function snmp_discovery_consent_stop_scans(PDO $pdo,int $tenantId,int $clientId,int $profileId):array
{
    $runs=tenant_prepare($pdo,"UPDATE network_scan_runs SET run_status='cancelled',failure_code='lease_released',hosts_attempted=0,
        hosts_reachable=0,devices_identified=0,is_truncated=0,finished_at=GREATEST(COALESCE(started_at,queued_at),NOW())
        WHERE tenant_id=? AND profile_id=? AND run_status IN ('queued','running')",$tenantId);
    $runs->execute([$tenantId,$profileId]);
    $lease=tenant_prepare($pdo,'UPDATE network_scan_profiles SET lease_owner_agent_id=NULL,lease_token_hash=NULL,
        lease_acquired_at=NULL,lease_renewed_at=NULL,lease_expires_at=NULL
        WHERE tenant_id=? AND client_id=? AND id=? AND lease_owner_agent_id IS NOT NULL',$tenantId);
    $lease->execute([$tenantId,$clientId,$profileId]);
    return['runs_cancelled'=>$runs->rowCount(),'leases_cleared'=>$lease->rowCount()];
}

/** @return array{id:int,revoked:int} the new consent id and how many earlier consents it replaced */
function snmp_discovery_consent_record(PDO $pdo,int $tenantId,int $clientId,int $profileId,int $approverUserId,string $confirmText):array
{
    $confirm=trim($confirmText);
    if($tenantId<=0||$clientId<=0||$profileId<=0||$approverUserId<=0||$confirm===''
        ||strlen($confirm)>MP_SNMP_DISCOVERY_CONSENT_CONFIRM_MAX||preg_match('/^[\x20-\x7e]+$/D',$confirm)!==1)
        throw new InvalidArgumentException('invalid consent request');
    if($pdo->inTransaction()||!$pdo->beginTransaction())throw new RuntimeException('consent transaction unavailable');
    try{
        $out=snmp_discovery_consent_record_in($pdo,$tenantId,$clientId,$profileId,$approverUserId,$confirm);
        if(!$pdo->commit())throw new RuntimeException('consent commit failed');
        return$out;
    }catch(Throwable$e){if($pdo->inTransaction())$pdo->rollBack();throw$e;}
}

/**
 * The body of snmp_discovery_consent_record() inside the caller's open transaction (the Device scan
 * page records the consent and enables its rows in one transaction). Same checks, same audit row.
 * @return array{id:int,revoked:int}
 */
function snmp_discovery_consent_record_in(PDO $pdo,int $tenantId,int $clientId,int $profileId,int $approverUserId,string $confirmText):array
{
    $confirm=trim($confirmText);
    if($tenantId<=0||$clientId<=0||$profileId<=0||$approverUserId<=0||$confirm===''
        ||strlen($confirm)>MP_SNMP_DISCOVERY_CONSENT_CONFIRM_MAX||preg_match('/^[\x20-\x7e]+$/D',$confirm)!==1)
        throw new InvalidArgumentException('invalid consent request');
    if(!$pdo->inTransaction())throw new RuntimeException('consent needs an open transaction');
    {
        $user=tenant_prepare($pdo,"SELECT u.username FROM users u WHERE u.tenant_id=? AND u.id=? AND u.role='admin' AND u.is_active=1 FOR SHARE",$tenantId);
        $user->execute([$tenantId,$approverUserId]);$username=$user->fetchColumn();
        if(!is_string($username)||$username==='')throw new RuntimeException('consent needs an active admin of this tenant');
        $profile=tenant_prepare($pdo,'SELECT p.cidrs_json FROM network_scan_profiles p WHERE p.tenant_id=? AND p.client_id=? AND p.id=? FOR UPDATE',$tenantId);
        $profile->execute([$tenantId,$clientId,$profileId]);$json=$profile->fetchColumn();
        $ranges=is_string($json)?snmp_discovery_consent_ranges(json_decode($json,true)):null;
        if($ranges===null)throw new RuntimeException('profile is not in this tenant and client, or its ranges are not valid');
        if(snmp_discovery_profile_is_health($pdo,$tenantId,$profileId))throw new RuntimeException('health monitoring profiles are never scanned');
        $revoke=tenant_prepare($pdo,"UPDATE network_scan_consents SET revoked_at=GREATEST(created_at,NOW()),revoked_by_user_id=?,revoked_by_username=?,revoked_reason='replaced'
            WHERE tenant_id=? AND client_id=? AND profile_id=? AND revoked_at IS NULL",$tenantId);
        $revoke->execute([$approverUserId,$username,$tenantId,$clientId,$profileId]);$replaced=$revoke->rowCount();
        $insert=tenant_prepare($pdo,'INSERT INTO network_scan_consents
            (tenant_id,client_id,profile_id,ranges_json,ranges_sha256,approved_by_user_id,approved_by_username,confirm_text)
            VALUES(?,?,?,?,?,?,?,?)',$tenantId);
        $insert->execute([$tenantId,$clientId,$profileId,$ranges['json'],$ranges['sha256'],$approverUserId,$username,$confirm]);
        $id=(int)$pdo->lastInsertId();if($id<=0)throw new RuntimeException('consent was not saved');
        mp_audit_write($pdo,$tenantId,$approverUserId,null,'snmp_discovery_consent_recorded',
            'consent='.$id.' client='.$clientId.' profile='.$profileId.' ranges='.count($ranges['ranges']).' replaced='.$replaced,'',true);
        return['id'=>$id,'revoked'=>$replaced];
    }
}

/**
 * Revoke the profile's consent and stop its scans now. A null user is the operator controller
 * acting as "system". A health monitoring profile is refused, so its leases are never touched.
 * @return array{revoked:int,runs_cancelled:int,leases_cleared:int}
 */
function snmp_discovery_consent_revoke(PDO $pdo,int $tenantId,int $clientId,int $profileId,?int $revokerUserId):array
{
    if($tenantId<=0||$clientId<=0||$profileId<=0||($revokerUserId!==null&&$revokerUserId<=0))throw new InvalidArgumentException('invalid revoke request');
    if($pdo->inTransaction()||!$pdo->beginTransaction())throw new RuntimeException('revoke transaction unavailable');
    try{
        $out=snmp_discovery_consent_revoke_in($pdo,$tenantId,$clientId,$profileId,$revokerUserId);
        if(!$pdo->commit())throw new RuntimeException('revoke commit failed');
        return$out;
    }catch(Throwable$e){if($pdo->inTransaction())$pdo->rollBack();throw$e;}
}

/**
 * The body of snmp_discovery_consent_revoke() inside the caller's open transaction.
 * @return array{revoked:int,runs_cancelled:int,leases_cleared:int}
 */
function snmp_discovery_consent_revoke_in(PDO $pdo,int $tenantId,int $clientId,int $profileId,?int $revokerUserId):array
{
    if($tenantId<=0||$clientId<=0||$profileId<=0||($revokerUserId!==null&&$revokerUserId<=0))throw new InvalidArgumentException('invalid revoke request');
    if(!$pdo->inTransaction())throw new RuntimeException('revoke needs an open transaction');
    {
        $username='system';
        if($revokerUserId!==null){
            $user=tenant_prepare($pdo,'SELECT u.username FROM users u WHERE u.tenant_id=? AND u.id=?',$tenantId);
            $user->execute([$tenantId,$revokerUserId]);$name=$user->fetchColumn();
            if(!is_string($name)||$name==='')throw new RuntimeException('revoking user is not in this tenant');$username=$name;
        }
        $lock=tenant_prepare($pdo,'SELECT p.id FROM network_scan_profiles p WHERE p.tenant_id=? AND p.client_id=? AND p.id=? FOR UPDATE',$tenantId);
        $lock->execute([$tenantId,$clientId,$profileId]);if($lock->fetchColumn()===false)throw new RuntimeException('profile is not in this tenant and client');
        if(snmp_discovery_profile_is_health($pdo,$tenantId,$profileId))throw new RuntimeException('health monitoring profiles have no scan consent');
        $revoke=tenant_prepare($pdo,"UPDATE network_scan_consents SET revoked_at=GREATEST(created_at,NOW()),revoked_by_user_id=?,revoked_by_username=?,revoked_reason='revoked'
            WHERE tenant_id=? AND client_id=? AND profile_id=? AND revoked_at IS NULL",$tenantId);
        $revoke->execute([$revokerUserId,$username,$tenantId,$clientId,$profileId]);$revoked=$revoke->rowCount();
        $stopped=snmp_discovery_consent_stop_scans($pdo,$tenantId,$clientId,$profileId);
        mp_audit_write($pdo,$tenantId,$revokerUserId,null,'snmp_discovery_consent_revoked',
            'client='.$clientId.' profile='.$profileId.' revoked='.$revoked.' runs_cancelled='.$stopped['runs_cancelled'].' leases_cleared='.$stopped['leases_cleared'],'',true);
        return['revoked'=>$revoked]+$stopped;
    }
}

/**
 * Make a seen lapse permanent: if the profile's consent no longer holds (ranges changed or admin
 * gone), mark it revoked with that reason and stop its scans. Its own transaction. True when it lapsed.
 */
function snmp_discovery_consent_lapse(PDO $pdo,int $tenantId,int $clientId,int $profileId):bool
{
    if($pdo->inTransaction()||!$pdo->beginTransaction())throw new RuntimeException('lapse transaction unavailable');
    try{
        $lock=tenant_prepare($pdo,'SELECT p.id FROM network_scan_profiles p WHERE p.tenant_id=? AND p.client_id=? AND p.id=? FOR UPDATE',$tenantId);
        $lock->execute([$tenantId,$clientId,$profileId]);
        $state=$lock->fetchColumn()===false?['lapse'=>null,'consent_id'=>null]:snmp_discovery_consent_state($pdo,$tenantId,$clientId,$profileId,true);
        if($state['lapse']===null||$state['consent_id']===null||snmp_discovery_profile_is_health($pdo,$tenantId,$profileId)){$pdo->rollBack();return false;}
        $mark=tenant_prepare($pdo,"UPDATE network_scan_consents SET revoked_at=GREATEST(created_at,NOW()),revoked_by_user_id=NULL,revoked_by_username='system',revoked_reason=?
            WHERE tenant_id=? AND id=? AND revoked_at IS NULL",$tenantId);
        $mark->execute([$state['lapse'],$tenantId,$state['consent_id']]);
        $stopped=snmp_discovery_consent_stop_scans($pdo,$tenantId,$clientId,$profileId);
        mp_audit_write($pdo,$tenantId,null,null,'snmp_discovery_consent_lapsed','consent='.$state['consent_id'].' client='.$clientId
            .' profile='.$profileId.' reason='.$state['lapse'].' runs_cancelled='.$stopped['runs_cancelled'].' leases_cleared='.$stopped['leases_cleared'],'',true);
        if(!$pdo->commit())throw new RuntimeException('lapse commit failed');
        return true;
    }catch(Throwable$e){if($pdo->inTransaction())$pdo->rollBack();throw$e;}
}

/**
 * The tenant's per-client scan admissions: profiles whose consent is VALID right now (unrevoked,
 * ranges unchanged, approving admin still an active admin) and that health has never used. A
 * lapsed-but-unrevoked consent does not count. Empty when the consent table does not exist yet.
 * Read-only: a lapse seen here is not recorded (claims, renewals and the operator steps do that).
 * @return list<int>
 */
function snmp_discovery_admitted_profile_ids(PDO $pdo,int $tenantId):array
{
    if($tenantId<=0||!snmp_discovery_consent_schema_available($pdo))return[];
    $st=tenant_prepare($pdo,'SELECT DISTINCT c.client_id,c.profile_id FROM network_scan_consents c
        WHERE c.tenant_id=? AND c.revoked_at IS NULL ORDER BY c.profile_id',$tenantId);
    $st->execute([$tenantId]);$ids=[];
    foreach($st->fetchAll()as$row){
        $id=(int)$row['profile_id'];$clientId=(int)$row['client_id'];
        if($id>0&&$clientId>0&&!snmp_discovery_profile_is_health($pdo,$tenantId,$id)
            &&snmp_discovery_consent_valid($pdo,$tenantId,$clientId,$id))$ids[]=$id;
    }
    return array_values(array_unique($ids));
}

/**
 * Quiet every consent-governed scan of one tenant: cancel its unfinished discovery runs and clear
 * its scan leases. Consents and profile rows stay as they are, so scans resume once the switch is
 * back on. Profiles health has used are never touched. Same lock order as the producers (tenant
 * row, then profiles). Used by Stop and disable-scanning.
 * @return array{profiles:int,runs_cancelled:int,leases_cleared:int}
 */
function snmp_discovery_quiet_tenant_scans(PDO $pdo,int $tenantId):array
{
    $out=['profiles'=>0,'runs_cancelled'=>0,'leases_cleared'=>0];
    if($tenantId<=0||!snmp_discovery_consent_schema_available($pdo))return$out;
    if($pdo->inTransaction()||!$pdo->beginTransaction())throw new RuntimeException('scan quiet transaction unavailable');
    try{
        $tenant=$pdo->prepare('SELECT status FROM tenants WHERE id=? FOR UPDATE');$tenant->execute([$tenantId]);
        if((string)($tenant->fetchColumn()?:'')===''){$pdo->rollBack();return$out;}
        $st=tenant_prepare($pdo,'SELECT DISTINCT c.client_id,c.profile_id FROM network_scan_consents c
            WHERE c.tenant_id=? ORDER BY c.profile_id',$tenantId);
        $st->execute([$tenantId]);
        foreach($st->fetchAll()as$row){
            $clientId=(int)$row['client_id'];$profileId=(int)$row['profile_id'];
            if($clientId<=0||$profileId<=0||snmp_discovery_profile_is_health($pdo,$tenantId,$profileId))continue;
            $lock=tenant_prepare($pdo,'SELECT p.id FROM network_scan_profiles p WHERE p.tenant_id=? AND p.client_id=? AND p.id=? FOR UPDATE',$tenantId);
            $lock->execute([$tenantId,$clientId,$profileId]);if($lock->fetchColumn()===false)continue;
            $stopped=snmp_discovery_consent_stop_scans($pdo,$tenantId,$clientId,$profileId);
            $out['profiles']++;$out['runs_cancelled']+=$stopped['runs_cancelled'];$out['leases_cleared']+=$stopped['leases_cleared'];
        }
        if(!$pdo->commit())throw new RuntimeException('scan quiet commit failed');
        return$out;
    }catch(Throwable$e){if($pdo->inTransaction())$pdo->rollBack();throw$e;}
}

/**
 * Quiet consent-governed scans across every tenant (server-wide, like Stop's credential-test sweep).
 * @param list<int> $tenantIds
 * @return array{tenants:int,profiles:int,runs_cancelled:int,leases_cleared:int}
 */
function snmp_discovery_quiet_all_scans(PDO $pdo,array $tenantIds):array
{
    $out=['tenants'=>0,'profiles'=>0,'runs_cancelled'=>0,'leases_cleared'=>0];
    foreach($tenantIds as$tenantId){
        if(!is_int($tenantId)||$tenantId<=0)throw new InvalidArgumentException('invalid tenant');
        $one=snmp_discovery_quiet_tenant_scans($pdo,$tenantId);$out['tenants']++;
        foreach(['profiles','runs_cancelled','leases_cleared']as$k)$out[$k]+=$one[$k];
    }
    return$out;
}
