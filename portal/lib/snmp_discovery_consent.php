<?php
/**
 * Milepost network scanning consent: who allowed a discovery profile's exact ranges to be scanned.
 *
 * A consent is valid only while it is unrevoked, its ranges hash equals the profile's current ranges,
 * and its approving user is still an active admin of the same tenant. Recording a new consent revokes
 * the profile's earlier one. Revoking stops scans at once: it cancels the profile's unfinished
 * discovery runs and clears its lease in the same transaction. Every read and write carries the
 * tenant boundary. Audit rows hold ids and counts only, never ranges, usernames or credentials.
 *
 * PDO-injected plumbing; the caller decides who may call it.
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

/** The profile has a valid consent for exactly its current ranges, given by a still-active admin of the tenant. */
function snmp_discovery_consent_valid(PDO $pdo,int $tenantId,int $clientId,int $profileId):bool
{
    if($tenantId<=0||$clientId<=0||$profileId<=0||!snmp_discovery_consent_schema_available($pdo))return false;
    $profile=tenant_prepare($pdo,'SELECT p.cidrs_json FROM network_scan_profiles p WHERE p.tenant_id=? AND p.client_id=? AND p.id=?',$tenantId);
    $profile->execute([$tenantId,$clientId,$profileId]);$json=$profile->fetchColumn();
    $ranges=is_string($json)?snmp_discovery_consent_ranges(json_decode($json,true)):null;if($ranges===null)return false;
    $st=tenant_prepare($pdo,"SELECT 1 FROM network_scan_consents c
        JOIN users u ON u.tenant_id=? AND u.id=c.approved_by_user_id AND u.role='admin' AND u.is_active=1
        WHERE c.tenant_id=? AND c.client_id=? AND c.profile_id=? AND c.revoked_at IS NULL AND c.ranges_sha256=? LIMIT 1",$tenantId);
    $st->execute([$tenantId,$tenantId,$clientId,$profileId,$ranges['sha256']]);
    return $st->fetchColumn()!==false;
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
        $user=tenant_prepare($pdo,"SELECT u.username FROM users u WHERE u.tenant_id=? AND u.id=? AND u.role='admin' AND u.is_active=1 FOR SHARE",$tenantId);
        $user->execute([$tenantId,$approverUserId]);$username=$user->fetchColumn();
        if(!is_string($username)||$username==='')throw new RuntimeException('consent needs an active admin of this tenant');
        $profile=tenant_prepare($pdo,'SELECT p.cidrs_json FROM network_scan_profiles p WHERE p.tenant_id=? AND p.client_id=? AND p.id=? FOR UPDATE',$tenantId);
        $profile->execute([$tenantId,$clientId,$profileId]);$json=$profile->fetchColumn();
        $ranges=is_string($json)?snmp_discovery_consent_ranges(json_decode($json,true)):null;
        if($ranges===null)throw new RuntimeException('profile is not in this tenant and client, or its ranges are not valid');
        $revoke=tenant_prepare($pdo,'UPDATE network_scan_consents SET revoked_at=GREATEST(created_at,NOW()),revoked_by_user_id=?,revoked_by_username=?
            WHERE tenant_id=? AND client_id=? AND profile_id=? AND revoked_at IS NULL',$tenantId);
        $revoke->execute([$approverUserId,$username,$tenantId,$clientId,$profileId]);$replaced=$revoke->rowCount();
        $insert=tenant_prepare($pdo,'INSERT INTO network_scan_consents
            (tenant_id,client_id,profile_id,ranges_json,ranges_sha256,approved_by_user_id,approved_by_username,confirm_text)
            VALUES(?,?,?,?,?,?,?,?)',$tenantId);
        $insert->execute([$tenantId,$clientId,$profileId,$ranges['json'],$ranges['sha256'],$approverUserId,$username,$confirm]);
        $id=(int)$pdo->lastInsertId();if($id<=0)throw new RuntimeException('consent was not saved');
        mp_audit_write($pdo,$tenantId,$approverUserId,null,'snmp_discovery_consent_recorded',
            'consent='.$id.' client='.$clientId.' profile='.$profileId.' ranges='.count($ranges['ranges']).' replaced='.$replaced,'',true);
        if(!$pdo->commit())throw new RuntimeException('consent commit failed');
        return['id'=>$id,'revoked'=>$replaced];
    }catch(Throwable$e){if($pdo->inTransaction())$pdo->rollBack();throw$e;}
}

/**
 * Revoke the profile's consent and stop its scans now: unfinished discovery runs are cancelled and
 * the profile's lease is cleared, so the collector's next renewal or report is refused.
 * A null user is the operator controller acting as "system".
 * @return array{revoked:int,runs_cancelled:int,leases_cleared:int}
 */
function snmp_discovery_consent_revoke(PDO $pdo,int $tenantId,int $clientId,int $profileId,?int $revokerUserId):array
{
    if($tenantId<=0||$clientId<=0||$profileId<=0||($revokerUserId!==null&&$revokerUserId<=0))throw new InvalidArgumentException('invalid revoke request');
    if($pdo->inTransaction()||!$pdo->beginTransaction())throw new RuntimeException('revoke transaction unavailable');
    try{
        $username='system';
        if($revokerUserId!==null){
            $user=tenant_prepare($pdo,'SELECT u.username FROM users u WHERE u.tenant_id=? AND u.id=?',$tenantId);
            $user->execute([$tenantId,$revokerUserId]);$name=$user->fetchColumn();
            if(!is_string($name)||$name==='')throw new RuntimeException('revoking user is not in this tenant');$username=$name;
        }
        $lock=tenant_prepare($pdo,'SELECT p.id FROM network_scan_profiles p WHERE p.tenant_id=? AND p.client_id=? AND p.id=? FOR UPDATE',$tenantId);
        $lock->execute([$tenantId,$clientId,$profileId]);if($lock->fetchColumn()===false)throw new RuntimeException('profile is not in this tenant and client');
        $revoke=tenant_prepare($pdo,'UPDATE network_scan_consents SET revoked_at=GREATEST(created_at,NOW()),revoked_by_user_id=?,revoked_by_username=?
            WHERE tenant_id=? AND client_id=? AND profile_id=? AND revoked_at IS NULL',$tenantId);
        $revoke->execute([$revokerUserId,$username,$tenantId,$clientId,$profileId]);$revoked=$revoke->rowCount();
        $runs=tenant_prepare($pdo,"UPDATE network_scan_runs SET run_status='cancelled',failure_code='lease_released',hosts_attempted=0,
            hosts_reachable=0,devices_identified=0,is_truncated=0,finished_at=GREATEST(COALESCE(started_at,queued_at),NOW())
            WHERE tenant_id=? AND profile_id=? AND run_status IN ('queued','running')",$tenantId);
        $runs->execute([$tenantId,$profileId]);$cancelled=$runs->rowCount();
        $lease=tenant_prepare($pdo,'UPDATE network_scan_profiles SET lease_owner_agent_id=NULL,lease_token_hash=NULL,
            lease_acquired_at=NULL,lease_renewed_at=NULL,lease_expires_at=NULL
            WHERE tenant_id=? AND client_id=? AND id=? AND lease_owner_agent_id IS NOT NULL',$tenantId);
        $lease->execute([$tenantId,$clientId,$profileId]);$cleared=$lease->rowCount();
        mp_audit_write($pdo,$tenantId,$revokerUserId,null,'snmp_discovery_consent_revoked',
            'client='.$clientId.' profile='.$profileId.' revoked='.$revoked.' runs_cancelled='.$cancelled.' leases_cleared='.$cleared,'',true);
        if(!$pdo->commit())throw new RuntimeException('revoke commit failed');
        return['revoked'=>$revoked,'runs_cancelled'=>$cancelled,'leases_cleared'=>$cleared];
    }catch(Throwable$e){if($pdo->inTransaction())$pdo->rollBack();throw$e;}
}
