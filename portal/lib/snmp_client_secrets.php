<?php
/**
 * Tenant/client-owned SNMPv3 credential lifecycle and explicit one-target test contract.
 *
 * Browser callers may create/rotate/disable credentials, create disabled profiles, bind a disabled
 * collector, and queue one exact private IPv4 /32 test. Agent callers can claim only a test already
 * bound to their authenticated agent. Nothing in this file enables discovery, recurring polling,
 * a scan profile, a collector, SNMPv1, or SNMPv2c.
 */
declare(strict_types=1);
require_once __DIR__ . '/snmp_polling.php';
require_once __DIR__ . '/snmp_health_pilot.php';

const MP_SNMP_TEST_RESULTS = ['passed','timeout','auth_report_rejected','transport_error','protocol_error'];

/**
 * The fixed stop marker and any persistent pilot window own the whole SNMP work lane. An invalid,
 * expired, or otherwise unreadable window object remains blocking until verified stop cleanup
 * removes it. The optional observation is an explicit pure-test seam; production callers omit it.
 */
function snmp_credential_test_activation_fenced(bool$stopRequested,bool$stateObjectPresent):bool
{
    return$stopRequested||$stateObjectPresent;
}

function snmp_credential_test_activation_blocked(?bool$observed=null,?DateTimeImmutable$now=null):bool
{
    if($observed!==null&&PHP_SAPI==='cli'&&defined('MP_SNMP_CLIENT_SECRETS_TEST_MODE')
        &&constant('MP_SNMP_CLIENT_SECRETS_TEST_MODE')===true)return$observed;
    $stopRequested=snmp_health_pilot_stop_marker_present();
    $activeWindow=!$stopRequested&&snmp_health_pilot_window_load($now,false)!==null;
    clearstatcache(true,MP_SNMP_HEALTH_PILOT_STATE_PATH);
    $stateObject=$activeWindow||file_exists(MP_SNMP_HEALTH_PILOT_STATE_PATH)||is_link(MP_SNMP_HEALTH_PILOT_STATE_PATH);
    return snmp_credential_test_activation_fenced($stopRequested,$stateObject);
}

function snmp_client_secret_schema_missing(Throwable $e): bool
{
    if (!$e instanceof PDOException) return false;
    $state = (string)($e->errorInfo[0] ?? $e->getCode());
    return in_array($state, ['42S02','42S22'], true);
}

function snmp_client_secret_label($value, int $max = 64): ?string
{
    if (!is_string($value)) return null;
    $value = trim($value);
    if ($value === '' || mb_strlen($value) > $max || preg_match('//u', $value) !== 1
        || preg_match('/[\x00-\x1F\x7F]/u', $value)) return null;
    return $value;
}

/** Exact canonical RFC1918 IPv4 /32, or null. */
function snmp_client_secret_target($value): ?string
{
    if (!is_string($value)) return null;
    $value = trim($value);
    if (strpos($value, '/') === false) $value .= '/32';
    $cidrs = snmp_profile_cidrs_sanitize([$value], 1);
    return is_array($cidrs) && count($cidrs) === 1 && str_ends_with($cidrs[0], '/32') ? $cidrs[0] : null;
}

/** @return list<string>|null */
function snmp_client_secret_cidrs($value): ?array
{
    if (!is_string($value)) return null;
    $parts = preg_split('/[\s,]+/', trim($value), -1, PREG_SPLIT_NO_EMPTY);
    if (is_array($parts)) {
        foreach ($parts as &$part) if (strpos($part, '/') === false) $part .= '/32';
        unset($part);
    }
    return is_array($parts) ? snmp_profile_cidrs_sanitize(array_values($parts), 4096) : null;
}

function snmp_client_secret_result_label(string $code): string
{
    return match ($code) {
        'passed' => 'Connected',
        'timeout' => 'No response',
        'auth_report_rejected' => 'Login rejected',
        'transport_error' => 'Network connection failed',
        'protocol_error' => 'SNMP settings did not match',
        default => 'Not tested',
    };
}

function snmp_client_secret_event_label(string $event): string
{
    return match ($event) {
        'created' => 'Login saved',
        'rotated' => 'Password changed',
        'disabled' => 'Login disabled',
        'bound' => 'Setup changed',
        'test_requested' => 'Connection test started',
        'test_completed' => 'Connection test finished',
        'test_cancelled' => 'Connection test cancelled',
        default => 'Setup activity',
    };
}

function snmp_client_secret_scope_label(string $cidr): string
{
    $cidr = trim($cidr);
    return str_ends_with($cidr, '/32') ? substr($cidr, 0, -3) : $cidr;
}

/** @param array<string,mixed> $device */
function snmp_client_device_name(array $device): string
{
    foreach (['sys_name','model'] as $key) {
        $value = trim((string)($device[$key] ?? ''));
        if ($value !== '') return $value;
    }
    return 'Network device';
}

/** @param array<string,mixed> $device */
function snmp_client_device_description(array $device): string
{
    $vendor = trim((string)($device['vendor'] ?? ''));
    $model = trim((string)($device['model'] ?? ''));
    $description = trim($vendor . ' ' . $model);
    return $description !== '' ? $description : 'SNMPv3 network device';
}

function snmp_client_device_status_label(string $status): string
{
    return match ($status) {
        'reachable' => 'Responding',
        'unreachable' => 'Not responding',
        'retired' => 'Retired',
        default => 'Found',
    };
}

function snmp_client_secret_assert_profile_no_active_test(PDO $pdo, int $tenantId, int $clientId,
                                                           int $profileId): void
{
    $st = tenant_prepare($pdo, "SELECT id FROM network_credential_tests
        WHERE tenant_id=? AND client_id=? AND profile_id=? AND request_status IN ('queued','running')
        LIMIT 1 FOR UPDATE", $tenantId);
    $st->execute([$tenantId,$clientId,$profileId]);
    if ($st->fetchColumn() !== false) throw new DomainException('Wait for or cancel the active profile test first.');
}

/** A single-password SNMPv3 form supplies both auth and privacy material for authPriv devices. */
function snmp_client_secret_payload($password, $confirmation, array $metadata): ?string
{
    if (!is_string($password) || !is_string($confirmation) || !hash_equals($password, $confirmation)) return null;
    $raw = ['auth_secret' => $password];
    if (($metadata['security_level'] ?? '') === 'auth_priv') $raw['privacy_secret'] = $password;
    return snmp_secret_payload_sanitize($raw, $metadata);
}

function snmp_client_secret_receipt(PDO $pdo, int $tenantId, int $clientId, int $credentialId,
                                    string $event, ?int $profileId, ?int $agentId, ?int $testId,
                                    ?string $target, string $outcome, ?int $actorUserId): void
{
    $events = ['created','rotated','disabled','bound','test_requested','test_completed','test_cancelled'];
    $outcomes = array_merge(['none','cancelled'], MP_SNMP_TEST_RESULTS);
    if (!in_array($event, $events, true) || !in_array($outcome, $outcomes, true)) {
        throw new InvalidArgumentException('invalid SNMP receipt');
    }
    $st = tenant_prepare($pdo, 'INSERT INTO network_credential_receipts
        (tenant_id,client_id,credential_id,profile_id,agent_id,test_id,event_type,target_cidr,outcome_code,actor_user_id)
        VALUES(?,?,?,?,?,?,?,?,?,?)', $tenantId);
    $st->execute([$tenantId,$clientId,$credentialId,$profileId,$agentId,$testId,$event,$target,$outcome,$actorUserId]);
}

function snmp_client_secret_assert_client(PDO $pdo, int $tenantId, int $clientId): void
{
    $st = tenant_prepare($pdo, 'SELECT id FROM clients WHERE tenant_id=? AND id=? FOR UPDATE', $tenantId);
    $st->execute([$tenantId,$clientId]);
    if ($st->fetchColumn() === false) throw new DomainException('Client unavailable.');
}

function snmp_client_secret_assert_no_active_test(PDO $pdo, int $tenantId, int $clientId,
                                                  int $credentialId): void
{
    $st = tenant_prepare($pdo, "SELECT id FROM network_credential_tests
        WHERE tenant_id=? AND client_id=? AND credential_id=? AND request_status IN ('queued','running')
        LIMIT 1 FOR UPDATE", $tenantId);
    $st->execute([$tenantId,$clientId,$credentialId]);
    if ($st->fetchColumn() !== false) throw new DomainException('Wait for or cancel the active credential test first.');
}

function snmp_client_credential_create(PDO $pdo, int $tenantId, int $clientId, int $userId, array $input): int
{
    $label = snmp_client_secret_label($input['label'] ?? null);
    $metadata = snmp_credential_metadata_sanitize([
        'protocol'=>'v3',
        'security_level'=>$input['security_level'] ?? 'auth_priv',
        'username'=>$input['username'] ?? '',
        'auth_protocol'=>$input['auth_protocol'] ?? 'sha256',
        'privacy_protocol'=>($input['security_level'] ?? 'auth_priv') === 'auth_no_priv' ? 'none' : 'aes128',
    ], false);
    $secret = $metadata === null ? null : snmp_client_secret_payload(
        $input['password'] ?? null, $input['password_confirm'] ?? null, $metadata
    );
    $master = snmp_polling_master_secret();
    if ($label === null) throw new DomainException('Enter a credential label up to 64 characters.');
    if ($metadata === null) throw new DomainException('Enter valid SNMPv3 security settings and username.');
    if ($secret === null) throw new DomainException('The SNMPv3 passwords must match and contain 8 to 255 printable characters.');
    if ($master === null) throw new DomainException('The protected SNMP credential key is not configured.');

    return mp_active_tenant_write($pdo, $tenantId, static function (PDO $tx) use (
        $tenantId,$clientId,$userId,$label,$metadata,$secret,$master
    ): int {
        snmp_client_secret_assert_client($tx,$tenantId,$clientId);
        $encrypted = snmp_secret_encrypt($secret,$master,$tenantId,$clientId,'v3',1);
        $st = tenant_prepare($tx, 'INSERT INTO network_credentials
            (tenant_id,client_id,label,protocol_version,security_level,username,auth_protocol,privacy_protocol,
             secret_enc,key_version,is_active,created_by)
            VALUES(?,?,?,?,?,?,?,?,?,1,1,?)', $tenantId);
        $st->execute([$tenantId,$clientId,$label,'v3',$metadata['security_level'],$metadata['username'],
            $metadata['auth_protocol'],$metadata['privacy_protocol'],$encrypted,$userId]);
        $id = (int)$tx->lastInsertId();
        if ($id <= 0) throw new RuntimeException('SNMP credential was not created');
        snmp_client_secret_receipt($tx,$tenantId,$clientId,$id,'created',null,null,null,null,'none',$userId);
        return $id;
    });
}

function snmp_client_credential_rotate(PDO $pdo, int $tenantId, int $clientId, int $credentialId,
                                      int $userId, $password, $confirmation): void
{
    if (!is_string($password) || !is_string($confirmation)) throw new DomainException('Enter and confirm the new SNMPv3 password.');
    $master = snmp_polling_master_secret();
    if ($master === null) throw new DomainException('The protected SNMP credential key is not configured.');
    mp_active_tenant_write($pdo,$tenantId,static function(PDO $tx)use(
        $tenantId,$clientId,$credentialId,$userId,$password,$confirmation,$master
    ):void{
        snmp_client_secret_assert_client($tx,$tenantId,$clientId);
        $st=tenant_prepare($tx,'SELECT id,protocol_version,security_level,username,auth_protocol,privacy_protocol
            FROM network_credentials WHERE tenant_id=? AND client_id=? AND id=? FOR UPDATE',$tenantId);
        $st->execute([$tenantId,$clientId,$credentialId]);$row=$st->fetch();
        if(!is_array($row)||(string)$row['protocol_version']!=='v3')throw new DomainException('Credential unavailable.');
        snmp_client_secret_assert_no_active_test($tx,$tenantId,$clientId,$credentialId);
        $metadata=snmp_credential_metadata_sanitize(['protocol'=>'v3','security_level'=>$row['security_level'],
            'username'=>$row['username'],'auth_protocol'=>$row['auth_protocol'],'privacy_protocol'=>$row['privacy_protocol']],false);
        $secret=$metadata===null?null:snmp_client_secret_payload($password,$confirmation,$metadata);
        if($secret===null)throw new DomainException('The SNMPv3 passwords must match and contain 8 to 255 printable characters.');
        $encrypted=snmp_secret_encrypt($secret,$master,$tenantId,$clientId,'v3',1);
        $up=tenant_prepare($tx,"UPDATE network_credentials SET secret_enc=?,key_version=1,rotated_at=NOW(),
            last_test_status='never',last_test_code='none',last_tested_at=NULL
            WHERE tenant_id=? AND client_id=? AND id=?",$tenantId);
        $up->execute([$encrypted,$tenantId,$clientId,$credentialId]);
        if($up->rowCount()!==1)throw new RuntimeException('SNMP credential rotation lost ownership');
        snmp_client_secret_receipt($tx,$tenantId,$clientId,$credentialId,'rotated',null,null,null,null,'none',$userId);
    });
}

function snmp_client_credential_disable(PDO $pdo,int $tenantId,int $clientId,int $credentialId,int$userId):void
{
    mp_active_tenant_write($pdo,$tenantId,static function(PDO$tx)use($tenantId,$clientId,$credentialId,$userId):void{
        snmp_client_secret_assert_client($tx,$tenantId,$clientId);
        $st=tenant_prepare($tx,'SELECT id,is_active FROM network_credentials
            WHERE tenant_id=? AND client_id=? AND id=? FOR UPDATE',$tenantId);
        $st->execute([$tenantId,$clientId,$credentialId]);$row=$st->fetch();
        if(!is_array($row))throw new DomainException('Credential unavailable.');
        snmp_client_secret_assert_no_active_test($tx,$tenantId,$clientId,$credentialId);
        if((int)$row['is_active']===0)return;
        $profiles=tenant_prepare($tx,'SELECT id FROM network_scan_profiles
            WHERE tenant_id=? AND client_id=? AND credential_id=? AND is_enabled=1 LIMIT 1 FOR UPDATE',$tenantId);
        $profiles->execute([$tenantId,$clientId,$credentialId]);
        if($profiles->fetchColumn()!==false)throw new DomainException('Disable the approved discovery profile before disabling its credential.');
        $up=tenant_prepare($tx,'UPDATE network_credentials SET is_active=0 WHERE tenant_id=? AND client_id=? AND id=?',$tenantId);
        $up->execute([$tenantId,$clientId,$credentialId]);
        if($up->rowCount()!==1)throw new RuntimeException('SNMP credential disable lost ownership');
        snmp_client_secret_receipt($tx,$tenantId,$clientId,$credentialId,'disabled',null,null,null,null,'none',$userId);
    });
}

function snmp_client_profile_create(PDO$pdo,int$tenantId,int$clientId,int$userId,array$input):int
{
    $name=snmp_client_secret_label($input['name']??null,128);
    $cidrs=snmp_client_secret_cidrs($input['cidrs']??null);
    $siteId=filter_var($input['site_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);$siteId=$siteId===false?null:(int)$siteId;
    $credentialId=(int)($input['credential_id']??0);$agentId=(int)($input['agent_id']??0);
    if($name===null)throw new DomainException('Enter a profile name up to 128 characters.');
    if($cidrs===null)throw new DomainException('Enter 1 to 16 non-overlapping private IPv4 CIDRs with a total of at most 4,096 addresses.');
    if($credentialId<=0||$agentId<=0)throw new DomainException('Choose an SNMPv3 credential and a collector computer.');
    return mp_active_tenant_write($pdo,$tenantId,static function(PDO$tx)use(
        $tenantId,$clientId,$userId,$name,$cidrs,$siteId,$credentialId,$agentId
    ):int{
        snmp_client_secret_assert_client($tx,$tenantId,$clientId);
        if($siteId!==null){$s=tenant_prepare($tx,'SELECT s.id FROM sites s JOIN clients c ON c.id=s.client_id AND c.tenant_id=?
            WHERE s.id=? AND s.client_id=? FOR UPDATE',$tenantId);$s->execute([$tenantId,$siteId,$clientId]);if($s->fetchColumn()===false)throw new DomainException('Site unavailable.');}
        $c=tenant_prepare($tx,"SELECT id FROM network_credentials WHERE tenant_id=? AND client_id=? AND id=?
            AND protocol_version='v3' AND is_active=1 FOR UPDATE",$tenantId);$c->execute([$tenantId,$clientId,$credentialId]);
        if($c->fetchColumn()===false)throw new DomainException('Choose an active client SNMPv3 credential.');
        $a=$tx->prepare('SELECT id,site_id,is_archived,os_name,agent_version,last_seen_at,capabilities_json
            FROM agents WHERE id=? AND tenant_id=? AND client_id=? FOR UPDATE');$a->execute([$agentId,$tenantId,$clientId]);$agent=$a->fetch();
        if(!is_array($agent)||(int)$agent['is_archived']!==0||!snmp_polling_agent_supported($agent)
            ||($siteId!==null&&(int)($agent['site_id']??0)!==$siteId))throw new DomainException('Choose a compatible client computer at this site.');
        $json=json_encode($cidrs,JSON_UNESCAPED_SLASHES);if(!is_string($json))throw new RuntimeException('SNMP profile encoding failed');
        $p=tenant_prepare($tx,'INSERT INTO network_scan_profiles
            (tenant_id,client_id,site_id,credential_id,name,cidrs_json,protocol_policy,
             discovery_interval_min,polling_interval_sec,max_hosts,is_enabled,created_by)
            VALUES(?,?,?,?,?,CAST(? AS JSON),\'v3_only\',360,300,4096,0,?)',$tenantId);
        $p->execute([$tenantId,$clientId,$siteId,$credentialId,$name,$json,$userId]);$profileId=(int)$tx->lastInsertId();
        if($profileId<=0)throw new RuntimeException('SNMP profile was not created');
        $n=tenant_prepare($tx,"INSERT INTO network_collectors
            (tenant_id,profile_id,agent_id,collector_role,priority_rank,is_enabled)
            VALUES(?,?,?,'primary',1,0)",$tenantId);$n->execute([$tenantId,$profileId,$agentId]);
        snmp_client_secret_receipt($tx,$tenantId,$clientId,$credentialId,'bound',$profileId,$agentId,null,null,'none',$userId);
        return $profileId;
    });
}

function snmp_client_profile_bind(PDO$pdo,int$tenantId,int$clientId,int$profileId,int$credentialId,
                                  int$agentId,int$userId):void
{
    mp_active_tenant_write($pdo,$tenantId,static function(PDO$tx)use(
        $tenantId,$clientId,$profileId,$credentialId,$agentId,$userId
    ):void{
        snmp_client_secret_assert_client($tx,$tenantId,$clientId);
        $p=tenant_prepare($tx,'SELECT id,site_id,is_enabled FROM network_scan_profiles
            WHERE tenant_id=? AND client_id=? AND id=? FOR UPDATE',$tenantId);$p->execute([$tenantId,$clientId,$profileId]);$profile=$p->fetch();
        if(!is_array($profile))throw new DomainException('Profile unavailable.');
        if((int)$profile['is_enabled']!==0)throw new DomainException('This page cannot change an enabled discovery profile.');
        snmp_client_secret_assert_profile_no_active_test($tx,$tenantId,$clientId,$profileId);
        $c=tenant_prepare($tx,"SELECT id FROM network_credentials WHERE tenant_id=? AND client_id=? AND id=?
            AND protocol_version='v3' AND is_active=1 FOR UPDATE",$tenantId);$c->execute([$tenantId,$clientId,$credentialId]);
        if($c->fetchColumn()===false)throw new DomainException('Choose an active client SNMPv3 credential.');
        $a=$tx->prepare('SELECT id,site_id,is_archived,os_name,agent_version,last_seen_at,capabilities_json
            FROM agents WHERE id=? AND tenant_id=? AND client_id=? FOR UPDATE');$a->execute([$agentId,$tenantId,$clientId]);$agent=$a->fetch();
        if(!is_array($agent)||(int)$agent['is_archived']!==0||!snmp_polling_agent_supported($agent)
            ||($profile['site_id']!==null&&(int)$profile['site_id']!==(int)($agent['site_id']??0)))throw new DomainException('Choose a compatible client computer at this site.');
        $up=tenant_prepare($tx,"UPDATE network_scan_profiles SET credential_id=?,protocol_policy='v3_only'
            WHERE tenant_id=? AND client_id=? AND id=? AND is_enabled=0",$tenantId);$up->execute([$credentialId,$tenantId,$clientId,$profileId]);
        $off=tenant_prepare($tx,'UPDATE network_collectors SET is_enabled=0 WHERE tenant_id=? AND profile_id=?',$tenantId);$off->execute([$tenantId,$profileId]);
        $n=tenant_prepare($tx,"INSERT INTO network_collectors(tenant_id,profile_id,agent_id,collector_role,priority_rank,is_enabled)
            VALUES(?,?,?,'primary',1,0) ON DUPLICATE KEY UPDATE collector_role='primary',priority_rank=1,is_enabled=0",$tenantId);
        $n->execute([$tenantId,$profileId,$agentId]);
        snmp_client_secret_receipt($tx,$tenantId,$clientId,$credentialId,'bound',$profileId,$agentId,null,null,'none',$userId);
    });
}

function snmp_client_credential_test_queue(PDO$pdo,int$tenantId,int$clientId,int$profileId,int$credentialId,
                                           int$agentId,int$userId,$target,?bool$runtimeBlocked=null):int
{
    $targetCidr=snmp_client_secret_target($target);if($targetCidr===null)throw new DomainException('Enter one private IPv4 address or exact /32 target.');
    if($pdo->inTransaction())throw new RuntimeException('SNMP test queue transaction already active');
    if(!snmp_health_pilot_lock($pdo))throw new DomainException('Connection tests are temporarily unavailable.');
    try{
        if(snmp_credential_test_activation_blocked($runtimeBlocked))
            throw new DomainException('Connection tests are unavailable while network monitoring changes are in progress.');
        return mp_active_tenant_write($pdo,$tenantId,static function(PDO$tx)use(
            $tenantId,$clientId,$profileId,$credentialId,$agentId,$userId,$targetCidr,$runtimeBlocked
        ):int{
        snmp_client_secret_assert_client($tx,$tenantId,$clientId);
        $p=tenant_prepare($tx,"SELECT p.id,p.site_id,p.cidrs_json,p.is_enabled,p.credential_id
            FROM network_scan_profiles p WHERE p.tenant_id=? AND p.client_id=? AND p.id=? FOR UPDATE",$tenantId);
        $p->execute([$tenantId,$clientId,$profileId]);$profile=$p->fetch();
        if(!is_array($profile)||(int)$profile['credential_id']!==$credentialId)throw new DomainException('Bind this credential to the selected profile first.');
        if((int)$profile['is_enabled']!==0)throw new DomainException('This bounded test is available only while discovery remains disabled.');
        $cidrs=json_decode((string)$profile['cidrs_json'],true);
        if(!is_array($cidrs)||!snmp_polling_ip_in_cidrs(substr($targetCidr,0,-3),$cidrs))throw new DomainException('The /32 test target must be inside the selected profile scope.');
        $c=tenant_prepare($tx,"SELECT id FROM network_credentials WHERE tenant_id=? AND client_id=? AND id=?
            AND protocol_version='v3' AND is_active=1 FOR UPDATE",$tenantId);$c->execute([$tenantId,$clientId,$credentialId]);
        if($c->fetchColumn()===false)throw new DomainException('Choose an active client SNMPv3 credential.');
        $n=tenant_prepare($tx,'SELECT nc.agent_id,nc.is_enabled,a.site_id,a.is_archived,a.os_name,a.agent_version,a.last_seen_at,a.capabilities_json
            FROM network_collectors nc JOIN agents a ON a.id=nc.agent_id AND a.tenant_id=nc.tenant_id
            WHERE nc.tenant_id=? AND nc.profile_id=? AND nc.agent_id=? AND a.client_id=? FOR UPDATE',$tenantId);
        $n->execute([$tenantId,$profileId,$agentId,$clientId]);$agent=$n->fetch();
        if(!is_array($agent)||(int)$agent['is_enabled']!==0||(int)$agent['is_archived']!==0||!snmp_polling_agent_supported($agent)
            ||($profile['site_id']!==null&&(int)$profile['site_id']!==(int)($agent['site_id']??0)))throw new DomainException('The selected disabled collector assignment is unavailable.');
        $fresh=(new DateTimeImmutable('now',new DateTimeZone('UTC')))->modify('-10 minutes')->format('Y-m-d H:i:s');
        if((string)($agent['last_seen_at']??'')<$fresh)throw new DomainException('The collector computer must be online before a test can be queued.');
        if(snmp_credential_test_activation_blocked($runtimeBlocked))
            throw new DomainException('Connection tests are unavailable while network monitoring changes are in progress.');
        $q=tenant_prepare($tx,'INSERT INTO network_credential_tests
            (tenant_id,client_id,credential_id,profile_id,agent_id,target_cidr,requested_by)
            VALUES(?,?,?,?,?,?,?)',$tenantId);$q->execute([$tenantId,$clientId,$credentialId,$profileId,$agentId,$targetCidr,$userId]);
        $testId=(int)$tx->lastInsertId();if($testId<=0)throw new RuntimeException('SNMP credential test was not queued');
        snmp_client_secret_receipt($tx,$tenantId,$clientId,$credentialId,'test_requested',$profileId,$agentId,$testId,$targetCidr,'none',$userId);
        return $testId;
        });
    }finally{snmp_health_pilot_unlock($pdo);}
}

function snmp_client_credential_test_cancel(PDO$pdo,int$tenantId,int$clientId,int$testId,int$userId):void
{
    mp_active_tenant_write($pdo,$tenantId,static function(PDO$tx)use($tenantId,$clientId,$testId,$userId):void{
        $st=tenant_prepare($tx,"SELECT id,credential_id,profile_id,agent_id,target_cidr,request_status
            FROM network_credential_tests WHERE tenant_id=? AND client_id=? AND id=? FOR UPDATE",$tenantId);
        $st->execute([$tenantId,$clientId,$testId]);$row=$st->fetch();
        if(!is_array($row))throw new DomainException('Credential test unavailable.');
        if(!in_array((string)$row['request_status'],['queued','running'],true))return;
        $up=tenant_prepare($tx,"UPDATE network_credential_tests SET request_status='cancelled',result_code='none',finished_at=NOW()
            WHERE tenant_id=? AND client_id=? AND id=? AND request_status IN ('queued','running')",$tenantId);
        $up->execute([$tenantId,$clientId,$testId]);
        snmp_client_secret_receipt($tx,$tenantId,$clientId,(int)$row['credential_id'],'test_cancelled',
            (int)$row['profile_id'],(int)$row['agent_id'],$testId,(string)$row['target_cidr'],'cancelled',$userId);
    });
}

/** Non-secret client page model. */
function snmp_client_secret_page_data(PDO$pdo,int$tenantId,int$clientId):array
{
    $credentials=tenant_query($pdo,'SELECT id,label,protocol_version,security_level,username,auth_protocol,privacy_protocol,
        is_active,last_test_status,last_test_code,last_tested_at,rotated_at,created_at
        FROM network_credentials WHERE tenant_id=? AND client_id=? ORDER BY label,id',[$tenantId,$clientId],$tenantId)->fetchAll();
    $profiles=tenant_query($pdo,'SELECT p.id,p.site_id,p.credential_id,p.name,p.cidrs_json,p.protocol_policy,p.is_enabled,
        s.name AS site_name,nc.agent_id,a.hostname AS agent_hostname,
        EXISTS(SELECT 1 FROM network_collectors ne
            WHERE ne.tenant_id=p.tenant_id AND ne.profile_id=p.id AND ne.is_enabled=1) AS collector_enabled,
        (SELECT GROUP_CONCAT(COALESCE(NULLIF(ae.display_name,\'\'),ae.hostname)
                    ORDER BY CASE WHEN ne.collector_role=\'primary\' THEN 0 ELSE 1 END,ne.priority_rank,ne.agent_id SEPARATOR \', \')
           FROM network_collectors ne
           JOIN agents ae ON ae.id=ne.agent_id AND ae.tenant_id=p.tenant_id AND ae.client_id=p.client_id
          WHERE ne.tenant_id=p.tenant_id AND ne.profile_id=p.id AND ne.is_enabled=1 AND ae.is_archived=0) AS enabled_agent_names
        FROM network_scan_profiles p LEFT JOIN sites s ON s.id=p.site_id AND s.client_id=p.client_id
        LEFT JOIN network_collectors nc ON nc.tenant_id=p.tenant_id AND nc.id=(SELECT MIN(n2.id) FROM network_collectors n2
            WHERE n2.tenant_id=p.tenant_id AND n2.profile_id=p.id AND n2.collector_role=\'primary\')
        LEFT JOIN agents a ON a.id=nc.agent_id AND a.tenant_id=p.tenant_id AND a.client_id=p.client_id
        WHERE p.tenant_id=? AND p.client_id=? ORDER BY p.name,p.id',[$tenantId,$clientId],$tenantId)->fetchAll();
    $sites=tenant_query($pdo,'SELECT s.id,s.name FROM sites s JOIN clients c ON c.id=s.client_id AND c.tenant_id=?
        WHERE s.client_id=? ORDER BY s.name,s.id',[$tenantId,$clientId],$tenantId)->fetchAll();
    $agents=$pdo->prepare('SELECT id,site_id,hostname,display_name,last_seen_at,os_name,agent_version,capabilities_json
        FROM agents WHERE tenant_id=? AND client_id=? AND is_archived=0 ORDER BY hostname,id');$agents->execute([$tenantId,$clientId]);$agents=$agents->fetchAll();
    $tests=tenant_query($pdo,'SELECT t.id,t.credential_id,t.profile_id,t.agent_id,t.target_cidr,t.request_status,t.result_code,
        t.requested_at,t.started_at,t.finished_at,c.label,p.name AS profile_name,a.hostname AS agent_hostname
        FROM network_credential_tests t JOIN network_credentials c ON c.tenant_id=t.tenant_id AND c.client_id=t.client_id AND c.id=t.credential_id
        JOIN network_scan_profiles p ON p.tenant_id=t.tenant_id AND p.client_id=t.client_id AND p.id=t.profile_id
        JOIN agents a ON a.id=t.agent_id AND a.tenant_id=t.tenant_id AND a.client_id=t.client_id
        WHERE t.tenant_id=? AND t.client_id=? ORDER BY t.id DESC LIMIT 20',[$tenantId,$clientId],$tenantId)->fetchAll();
    $receipts=tenant_query($pdo,'SELECT r.id,r.credential_id,r.profile_id,r.agent_id,r.test_id,r.event_type,r.target_cidr,
        r.outcome_code,r.occurred_at,c.label,p.name AS profile_name,a.hostname AS agent_hostname,u.username AS actor_name
        FROM network_credential_receipts r JOIN network_credentials c ON c.tenant_id=r.tenant_id AND c.client_id=r.client_id AND c.id=r.credential_id
        LEFT JOIN network_scan_profiles p ON p.tenant_id=r.tenant_id AND p.client_id=r.client_id AND p.id=r.profile_id
        LEFT JOIN agents a ON a.id=r.agent_id AND a.tenant_id=r.tenant_id AND a.client_id=r.client_id
        LEFT JOIN users u ON u.id=r.actor_user_id AND u.tenant_id=r.tenant_id
        WHERE r.tenant_id=? AND r.client_id=? ORDER BY r.id DESC LIMIT 50',[$tenantId,$clientId],$tenantId)->fetchAll();
    $devices=snmp_client_saved_devices($pdo,$tenantId,$clientId);
    return ['credentials'=>$credentials,'profiles'=>$profiles,'sites'=>$sites,'agents'=>$agents,'tests'=>$tests,
        'receipts'=>$receipts,'devices'=>$devices];
}

/** One client's saved network devices with their primary address: the one read the page and the diagram share. */
function snmp_client_saved_devices(PDO$pdo,int$tenantId,int$clientId):array
{
    return tenant_query($pdo,'SELECT d.id,d.site_id,d.discovery_profile_id,d.identity_source,d.sys_name,d.sys_description,
        d.vendor,d.model,d.device_status,d.first_seen_at,d.last_seen_at,s.name AS site_name,
        na.ip_address,na.prefix_length
        FROM network_devices d
        LEFT JOIN clients dc ON dc.id=d.client_id AND dc.tenant_id=d.tenant_id
        LEFT JOIN sites s ON s.id=d.site_id AND s.client_id=dc.id
        LEFT JOIN network_device_addresses na ON na.tenant_id=d.tenant_id AND na.device_id=d.id AND na.is_primary=1
        WHERE d.tenant_id=? AND d.client_id=?
        ORDER BY d.last_seen_at DESC,d.id',[$tenantId,$clientId],$tenantId)->fetchAll();
}

function snmp_credential_test_pending_for_agent(PDO$pdo,int$agentId,int$tenantId,?bool$runtimeBlocked=null):bool
{
    if(snmp_credential_test_activation_blocked($runtimeBlocked)
        ||snmp_polling_master_secret()===null||$agentId<=0||$tenantId<=0)return false;
    try{
        $st=tenant_prepare($pdo,"SELECT t.id FROM network_credential_tests t
            JOIN agents a ON a.id=t.agent_id AND a.tenant_id=t.tenant_id AND a.client_id=t.client_id AND a.is_archived=0
            JOIN network_credentials c ON c.tenant_id=t.tenant_id AND c.client_id=t.client_id AND c.id=t.credential_id
            JOIN network_scan_profiles p ON p.tenant_id=t.tenant_id AND p.client_id=t.client_id AND p.id=t.profile_id
              AND p.credential_id=t.credential_id
            JOIN network_collectors n ON n.tenant_id=t.tenant_id AND n.profile_id=t.profile_id AND n.agent_id=t.agent_id
            WHERE t.tenant_id=? AND t.agent_id=? AND t.request_status IN ('queued','running') AND c.protocol_version='v3' AND c.is_active=1
              AND p.is_enabled=0 AND n.is_enabled=0 LIMIT 1",$tenantId);
        $st->execute([$tenantId,$agentId]);return $st->fetchColumn()!==false;
    }catch(Throwable$e){if(snmp_client_secret_schema_missing($e))return false;throw$e;}
}

/** @return array{status:string,lease?:array<string,mixed>} */
function snmp_credential_test_claim(PDO$pdo,int$agentId,?DateTimeImmutable$now=null,?array$rawSettings=null,
                                    ?bool$runtimeBlocked=null):array
{
    if(snmp_credential_test_activation_blocked($runtimeBlocked,$now)
        ||snmp_polling_master_secret($rawSettings)===null)return ['status'=>'disabled'];
    if($pdo->inTransaction()||!$pdo->beginTransaction())throw new RuntimeException('SNMP test claim transaction unavailable');
    try{
        $clock=snmp_collector_now($now);$agent=snmp_collector_agent_context($pdo,$agentId,true);
        if(!snmp_polling_agent_supported($agent)){$pdo->rollBack();return ['status'=>'unsupported'];}
        $tenantId=(int)$agent['tenant_id'];$clientId=(int)$agent['client_id'];
        $st=tenant_prepare($pdo,"SELECT t.id,t.credential_id,t.profile_id,t.target_cidr,t.lease_generation,t.requested_by,
                p.site_id,p.is_enabled AS profile_enabled,n.is_enabled AS collector_enabled
            FROM network_credential_tests t
            JOIN network_credentials c ON c.tenant_id=t.tenant_id AND c.client_id=t.client_id AND c.id=t.credential_id
            JOIN network_scan_profiles p ON p.tenant_id=t.tenant_id AND p.client_id=t.client_id AND p.id=t.profile_id AND p.credential_id=t.credential_id
            JOIN network_collectors n ON n.tenant_id=t.tenant_id AND n.profile_id=t.profile_id AND n.agent_id=t.agent_id
            WHERE t.tenant_id=? AND t.client_id=? AND t.agent_id=? AND t.request_status='queued'
              AND c.protocol_version='v3' AND c.is_active=1 AND p.is_enabled=0 AND n.is_enabled=0
            ORDER BY t.id LIMIT 1 FOR UPDATE",$tenantId);
        $st->execute([$tenantId,$clientId,$agentId]);$row=$st->fetch();
        if(!is_array($row)){$pdo->rollBack();return ['status'=>'no_assignment'];}
        if($row['site_id']!==null&&(int)$row['site_id']!==(int)($agent['site_id']??0)){$pdo->rollBack();return ['status'=>'no_assignment'];}
        if(snmp_credential_test_activation_blocked($runtimeBlocked,$clock)){$pdo->rollBack();return ['status'=>'disabled'];}
        $target=snmp_client_secret_target($row['target_cidr']);if($target===null)throw new RuntimeException('invalid queued SNMP test target');
        $token=snmp_collector_token_issue();$hash=hash('sha256',$token);$generation=(int)$row['lease_generation']+1;
        $settings=snmp_foundation_settings($rawSettings);$expiry=$clock->modify('+'.$settings['collector_lease_sec'].' seconds');
        $up=tenant_prepare($pdo,"UPDATE network_credential_tests SET request_status='running',lease_token_hash=?,lease_generation=?,
            lease_acquired_at=?,lease_renewed_at=?,lease_expires_at=?,started_at=?
            WHERE tenant_id=? AND client_id=? AND id=? AND request_status='queued'",$tenantId);
        $time=snmp_collector_db_time($clock);$up->execute([$hash,$generation,$time,$time,snmp_collector_db_time($expiry),$time,
            $tenantId,$clientId,(int)$row['id']]);if($up->rowCount()!==1)throw new RuntimeException('SNMP test claim lost ownership');
        if(snmp_credential_test_activation_blocked($runtimeBlocked,$clock)){$pdo->rollBack();return ['status'=>'disabled'];}
        if(!$pdo->commit())throw new RuntimeException('SNMP test claim commit failed');
        return ['status'=>'assigned','lease'=>['test_id'=>(int)$row['id'],'profile_id'=>(int)$row['profile_id'],
            'tenant_id'=>$tenantId,'client_id'=>$clientId,'site_id'=>$row['site_id']===null?null:(int)$row['site_id'],
            'credential_id'=>(int)$row['credential_id'],'credential_protocol'=>'v3','cidrs'=>[$target],
            'protocol_policy'=>'v3_only','discovery_interval_min'=>10080,'polling_interval_sec'=>86400,
            'polling_enabled'=>false,'collector_role'=>'diagnostic','generation'=>$generation,
            'lease_token'=>$token,'expires_at'=>snmp_collector_db_time($expiry)]];
    }catch(Throwable$e){if($pdo->inTransaction())$pdo->rollBack();if(snmp_client_secret_schema_missing($e))return ['status'=>'no_assignment'];throw$e;}
}

/** @return array{run_id:int,credential:array<string,string>} */
function snmp_credential_test_materialize(PDO$pdo,int$agentId,string$agentBearer,array$lease,?array$rawSettings=null,
                                          ?bool$runtimeBlocked=null):array
{
    $testId=(int)($lease['test_id']??0);$profileId=(int)($lease['profile_id']??0);
    $generation=(int)($lease['generation']??0);$token=(string)($lease['lease_token']??'');
    if(snmp_credential_test_activation_blocked($runtimeBlocked)){
        if($agentId>0&&$generation>0&&snmp_collector_token_valid($token))
            try{snmp_credential_test_release($pdo,$agentId,$token,$generation);}catch(Throwable$ignored){}
        throw new RuntimeException('SNMP test materialization stopped');
    }
    $master=snmp_polling_master_secret($rawSettings);
    if($master===null||$testId<=0||$profileId<=0||$generation<=0||!snmp_collector_token_valid($token))throw new InvalidArgumentException('invalid SNMP test lease');
    if($pdo->inTransaction()||!$pdo->beginTransaction())throw new RuntimeException('SNMP test materialization transaction unavailable');
    try{
        $agent=snmp_collector_agent_context($pdo,$agentId,true);if(!snmp_polling_agent_supported($agent))throw new RuntimeException('unsupported SNMP test collector');
        $tenantId=(int)$agent['tenant_id'];$clientId=(int)$agent['client_id'];
        $st=tenant_prepare($pdo,"SELECT t.id,t.target_cidr,t.lease_expires_at,p.site_id,p.id AS profile_id,
                c.protocol_version,c.security_level,c.username,c.auth_protocol,c.privacy_protocol,c.secret_enc,c.key_version
            FROM network_credential_tests t
            JOIN network_credentials c ON c.tenant_id=t.tenant_id AND c.client_id=t.client_id AND c.id=t.credential_id
            JOIN network_scan_profiles p ON p.tenant_id=t.tenant_id AND p.client_id=t.client_id AND p.id=t.profile_id AND p.credential_id=t.credential_id
            JOIN network_collectors n ON n.tenant_id=t.tenant_id AND n.profile_id=t.profile_id AND n.agent_id=t.agent_id
            WHERE t.tenant_id=? AND t.client_id=? AND t.id=? AND t.profile_id=? AND t.agent_id=?
              AND t.request_status='running' AND t.lease_token_hash=? AND t.lease_generation=? AND t.lease_expires_at>NOW()
              AND c.protocol_version='v3' AND c.is_active=1 AND p.is_enabled=0 AND n.is_enabled=0 FOR UPDATE",$tenantId);
        $st->execute([$tenantId,$clientId,$testId,$profileId,$agentId,hash('sha256',$token),$generation]);$row=$st->fetch();
        if(!is_array($row)||($row['site_id']!==null&&(int)$row['site_id']!==(int)($agent['site_id']??0)))throw new RuntimeException('SNMP test lease is not materializable');
        if(snmp_credential_test_activation_blocked($runtimeBlocked)){
            $pdo->rollBack();try{snmp_credential_test_release($pdo,$agentId,$token,$generation);}catch(Throwable$ignored){}
            throw new RuntimeException('SNMP test materialization stopped');
        }
        $secret=snmp_secret_decrypt((string)$row['secret_enc'],$master,$tenantId,$clientId,'v3',(int)$row['key_version']);
        $payload=$secret===null?null:snmp_polling_credential_payload($row,$secret,false);if($payload===null)throw new RuntimeException('SNMP test credential is unavailable');
        $leaseExpiry=new DateTimeImmutable((string)$row['lease_expires_at'],new DateTimeZone('UTC'));
        $ttl=(new DateTimeImmutable('now',new DateTimeZone('UTC')))->modify('+'.MP_SNMP_CREDENTIAL_TTL_SEC.' seconds');
        $expiresAt=snmp_collector_db_time($ttl<$leaseExpiry?$ttl:$leaseExpiry);$json=json_encode($payload,JSON_UNESCAPED_SLASHES);
        if(!is_string($json))throw new RuntimeException('SNMP test credential encoding failed');
        $envelope=snmp_polling_envelope_seal($json,$agentBearer,$profileId,$generation,$expiresAt);
        if(snmp_credential_test_activation_blocked($runtimeBlocked)){
            $pdo->rollBack();try{snmp_credential_test_release($pdo,$agentId,$token,$generation);}catch(Throwable$ignored){}
            throw new RuntimeException('SNMP test materialization stopped');
        }
        if(!$pdo->commit())throw new RuntimeException('SNMP test materialization commit failed');
        return ['run_id'=>$testId,'credential'=>$envelope];
    }catch(Throwable$e){if($pdo->inTransaction())$pdo->rollBack();throw$e;}
}

/** @return array{matched:bool,status?:string,expires_at?:string,generation?:int} */
function snmp_credential_test_renew(PDO$pdo,int$agentId,string$token,int$generation,?DateTimeImmutable$now=null,
                                   ?array$rawSettings=null,?bool$runtimeBlocked=null):array
{
    if(!snmp_collector_token_valid($token)||$generation<=0)return ['matched'=>false];
    if(snmp_credential_test_activation_blocked($runtimeBlocked,$now)){
        $released=snmp_credential_test_release($pdo,$agentId,$token,$generation);
        if(empty($released['matched']))return ['matched'=>false];
        if(($released['status']??'')==='superseded')return ['matched'=>true,'status'=>'superseded'];
        return ['matched'=>true,'status'=>'expired'];
    }
    if($pdo->inTransaction()||!$pdo->beginTransaction())throw new RuntimeException('SNMP test renewal transaction unavailable');
    try{
        $clock=snmp_collector_now($now);$agent=snmp_collector_agent_context($pdo,$agentId,true);$tenantId=(int)$agent['tenant_id'];
        $st=tenant_prepare($pdo,"SELECT id,lease_generation,lease_expires_at FROM network_credential_tests
            WHERE tenant_id=? AND agent_id=? AND lease_token_hash=? FOR UPDATE",$tenantId);
        $st->execute([$tenantId,$agentId,hash('sha256',$token)]);$row=$st->fetch();
        if(!is_array($row)){$pdo->rollBack();return ['matched'=>false];}
        if((int)$row['lease_generation']!==$generation){$pdo->rollBack();return ['matched'=>true,'status'=>'superseded'];}
        if((string)$row['lease_expires_at']<=snmp_collector_db_time($clock)){$pdo->rollBack();return ['matched'=>true,'status'=>'expired'];}
        if(snmp_credential_test_activation_blocked($runtimeBlocked,$clock)){
            $pdo->rollBack();$released=snmp_credential_test_release($pdo,$agentId,$token,$generation);
            return empty($released['matched'])?['matched'=>false]:['matched'=>true,'status'=>'expired'];
        }
        $settings=snmp_foundation_settings($rawSettings);$expiry=$clock->modify('+'.$settings['collector_lease_sec'].' seconds');
        $up=tenant_prepare($pdo,"UPDATE network_credential_tests SET lease_renewed_at=?,lease_expires_at=?
            WHERE tenant_id=? AND id=? AND agent_id=? AND lease_token_hash=? AND request_status='running' AND lease_expires_at>?",$tenantId);
        $up->execute([snmp_collector_db_time($clock),snmp_collector_db_time($expiry),$tenantId,(int)$row['id'],$agentId,
            hash('sha256',$token),snmp_collector_db_time($clock)]);
        /* MySQL reports changed rather than matched rows. A one-host test can claim, poll, and
           renew inside one DATETIME second, so zero is a valid idempotent renewal under this lock. */
        if($up->rowCount()>1)throw new RuntimeException('SNMP test renewal matched multiple leases');
        if(snmp_credential_test_activation_blocked($runtimeBlocked,$clock)){
            $pdo->rollBack();$released=snmp_credential_test_release($pdo,$agentId,$token,$generation);
            return empty($released['matched'])?['matched'=>false]:['matched'=>true,'status'=>'expired'];
        }
        if(!$pdo->commit())throw new RuntimeException('SNMP test renewal commit failed');
        return ['matched'=>true,'status'=>'renewed','expires_at'=>snmp_collector_db_time($expiry),'generation'=>$generation];
    }catch(Throwable$e){if($pdo->inTransaction())$pdo->rollBack();if(snmp_client_secret_schema_missing($e))return ['matched'=>false];throw$e;}
}

/** @return array{matched:bool,status?:string} */
function snmp_credential_test_release(PDO$pdo,int$agentId,string$token,int$generation):array
{
    if(!snmp_collector_token_valid($token)||$generation<=0)return ['matched'=>false];
    if($pdo->inTransaction()||!$pdo->beginTransaction())throw new RuntimeException('SNMP test release transaction unavailable');
    try{
        $agent=snmp_collector_agent_context($pdo,$agentId,false);$tenantId=(int)$agent['tenant_id'];
        $st=tenant_prepare($pdo,'SELECT id,client_id,credential_id,profile_id,agent_id,target_cidr,requested_by,request_status,lease_generation
            FROM network_credential_tests WHERE tenant_id=? AND agent_id=? AND lease_token_hash=? FOR UPDATE',$tenantId);
        $st->execute([$tenantId,$agentId,hash('sha256',$token)]);$row=$st->fetch();
        if(!is_array($row)){$pdo->rollBack();return ['matched'=>false];}
        if((int)$row['lease_generation']!==$generation){$pdo->rollBack();return ['matched'=>true,'status'=>'superseded'];}
        if((string)$row['request_status']==='running'){
            $up=tenant_prepare($pdo,"UPDATE network_credential_tests SET request_status='cancelled',result_code='none',finished_at=NOW(),
                    lease_token_hash=NULL,lease_generation=0,lease_acquired_at=NULL,lease_renewed_at=NULL,lease_expires_at=NULL
                WHERE tenant_id=? AND id=? AND request_status='running'",$tenantId);$up->execute([$tenantId,(int)$row['id']]);
            snmp_client_secret_receipt($pdo,$tenantId,(int)$row['client_id'],(int)$row['credential_id'],'test_cancelled',
                (int)$row['profile_id'],$agentId,(int)$row['id'],(string)$row['target_cidr'],'cancelled',
                $row['requested_by']===null?null:(int)$row['requested_by']);
        }
        if(!$pdo->commit())throw new RuntimeException('SNMP test release commit failed');
        return ['matched'=>true,'status'=>'released'];
    }catch(Throwable$e){if($pdo->inTransaction())$pdo->rollBack();if(snmp_client_secret_schema_missing($e))return ['matched'=>false];throw$e;}
}

/**
 * Cancel one tenant's queued/running credential tests inside the caller's transaction. This core is
 * separated so the MySQL fixture can prove row fencing without pretending to own root-only files.
 */
function snmp_credential_tests_emergency_cancel_transaction(PDO$pdo,int$tenantId):int
{
    if($tenantId<=0||!$pdo->inTransaction())throw new RuntimeException('SNMP test emergency transaction refused');
    $st=tenant_prepare($pdo,"SELECT id,client_id,credential_id,profile_id,agent_id,target_cidr,requested_by
        FROM network_credential_tests WHERE tenant_id=? AND request_status IN ('queued','running') ORDER BY id FOR UPDATE",$tenantId);
    $st->execute([$tenantId]);$rows=$st->fetchAll();$cancelled=0;
    foreach($rows as$row){
        $up=tenant_prepare($pdo,"UPDATE network_credential_tests SET request_status='cancelled',result_code='none',finished_at=NOW(),
                lease_token_hash=NULL,lease_generation=0,lease_acquired_at=NULL,lease_renewed_at=NULL,lease_expires_at=NULL
            WHERE tenant_id=? AND id=? AND request_status IN ('queued','running')",$tenantId);
        $up->execute([$tenantId,(int)$row['id']]);if($up->rowCount()!==1)throw new RuntimeException('SNMP test emergency cancellation lost ownership');
        snmp_client_secret_receipt($pdo,$tenantId,(int)$row['client_id'],(int)$row['credential_id'],'test_cancelled',
            (int)$row['profile_id'],(int)$row['agent_id'],(int)$row['id'],(string)$row['target_cidr'],'cancelled',
            $row['requested_by']===null?null:(int)$row['requested_by']);
        $cancelled++;
    }
    return$cancelled;
}

/**
 * Root controller hook. The controller enumerates every tenant while holding its global DB lock and
 * calls this once per tenant before it may clear the stop marker.
 * @return array{tenant_id:int,tests_cancelled:int}
 */
function snmp_credential_tests_emergency_cancel(PDO$pdo,int$tenantId,string$stopRequestToken,
                                                string$operationLockToken):array
{
    if($tenantId<=0||$pdo->inTransaction()||!snmp_health_pilot_stop_marker_valid($stopRequestToken)
        ||!snmp_health_pilot_operation_lock_owned($operationLockToken))
        throw new RuntimeException('SNMP test emergency fence refused');
    $pdo->exec('SET TRANSACTION ISOLATION LEVEL SERIALIZABLE');
    if(!$pdo->beginTransaction())throw new RuntimeException('SNMP test emergency transaction unavailable');
    try{
        $cancelled=snmp_credential_tests_emergency_cancel_transaction($pdo,$tenantId);
        if(!snmp_health_pilot_stop_marker_valid($stopRequestToken)
            ||!snmp_health_pilot_operation_lock_owned($operationLockToken))
            throw new RuntimeException('SNMP test emergency ownership lost');
        if(!$pdo->commit())throw new RuntimeException('SNMP test emergency commit failed');
        return['tenant_id'=>$tenantId,'tests_cancelled'=>$cancelled];
    }catch(Throwable$e){if($pdo->inTransaction())$pdo->rollBack();throw$e;}
}

function snmp_credential_test_outcome(array$report):string
{
    if(($report['status']??'')==='completed'&&(int)($report['hosts_attempted']??0)===1
        &&(int)($report['hosts_reachable']??0)===1&&(int)($report['devices_identified']??0)===1)return 'passed';
    $failure=(string)($report['failure_code']??'');
    if(in_array($failure,['timeout','auth_report_rejected','transport_error','protocol_error'],true))return $failure;
    return $failure==='deadline'?'timeout':'protocol_error';
}

/** Return null when this report is not for a credential test, otherwise a normal endpoint result. */
function snmp_credential_test_ingest_report(PDO$pdo,int$agentId,array$raw):?array
{
    $testId=(int)($raw['run_id']??0);$profileId=(int)($raw['profile_id']??0);$generation=(int)($raw['generation']??0);
    $token=(string)($raw['lease_token']??'');if($testId<=0||$profileId<=0||$generation<=0||!snmp_collector_token_valid($token))return null;
    if($pdo->inTransaction()||!$pdo->beginTransaction())throw new RuntimeException('SNMP test report transaction unavailable');
    try{
        $agent=snmp_collector_agent_context($pdo,$agentId,true);$tenantId=(int)$agent['tenant_id'];$clientId=(int)$agent['client_id'];
        $st=tenant_prepare($pdo,"SELECT id,credential_id,profile_id,agent_id,target_cidr,requested_by,request_status,result_code,
                lease_generation,lease_expires_at
            FROM network_credential_tests WHERE tenant_id=? AND client_id=? AND id=? AND profile_id=? AND agent_id=?
              AND lease_token_hash=? FOR UPDATE",$tenantId);
        $st->execute([$tenantId,$clientId,$testId,$profileId,$agentId,hash('sha256',$token)]);$row=$st->fetch();
        if(!is_array($row)){$pdo->rollBack();return null;}
        $target=snmp_client_secret_target($row['target_cidr']);$report=$target===null?null:snmp_polling_report_sanitize($raw,$clientId,[$target]);
        if($report===null)throw new InvalidArgumentException('invalid SNMP credential test report');
        $outcome=snmp_credential_test_outcome($report);
        if(!in_array($outcome,MP_SNMP_TEST_RESULTS,true))throw new RuntimeException('invalid SNMP test outcome');
        if((string)$row['request_status']==='completed'){
            if(!hash_equals((string)$row['result_code'],$outcome))throw new RuntimeException('terminal SNMP test report mismatch');
            $pdo->rollBack();return ['status'=>'already_reported','devices'=>0];
        }
        if((string)$row['request_status']!=='running'||(int)$row['lease_generation']!==$generation
            ||(string)$row['lease_expires_at']<=snmp_collector_db_time(snmp_collector_now()))throw new RuntimeException('SNMP credential test lease is no longer valid');
        $up=tenant_prepare($pdo,"UPDATE network_credential_tests SET request_status='completed',result_code=?,finished_at=NOW()
            WHERE tenant_id=? AND client_id=? AND id=? AND request_status='running'",$tenantId);
        $up->execute([$outcome,$tenantId,$clientId,$testId]);if($up->rowCount()!==1)throw new RuntimeException('SNMP test completion lost ownership');
        $status=$outcome==='passed'?'ok':'failed';
        $credential=tenant_prepare($pdo,'UPDATE network_credentials SET last_test_status=?,last_test_code=?,last_tested_at=NOW()
            WHERE tenant_id=? AND client_id=? AND id=?',$tenantId);
        $credential->execute([$status,$outcome,$tenantId,$clientId,(int)$row['credential_id']]);
        if($credential->rowCount()>1)throw new RuntimeException('SNMP test credential update matched multiple rows');
        snmp_client_secret_receipt($pdo,$tenantId,$clientId,(int)$row['credential_id'],'test_completed',$profileId,$agentId,$testId,
            $target,$outcome,$row['requested_by']===null?null:(int)$row['requested_by']);
        if(!$pdo->commit())throw new RuntimeException('SNMP credential test report commit failed');
        return ['status'=>'stored','devices'=>0];
    }catch(Throwable$e){if($pdo->inTransaction())$pdo->rollBack();if(snmp_client_secret_schema_missing($e))return null;throw$e;}
}
