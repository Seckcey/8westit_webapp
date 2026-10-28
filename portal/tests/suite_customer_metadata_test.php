<?php
/** Real configured issuer verification and existing producer primitives in a disposable fixture. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
$root = sys_get_temp_dir().'/mp-customer-metadata-'.bin2hex(random_bytes(8));
$files = ['auth.php','bootstrap.php','tenancy.php','client_dashboard.php','suite_preferences.php','suite_revocation.php',
    'managed_customer.php','managed_customer_identity.php','managed_customer_identity_v2.php','suite_managed_provider.php','suite_customer_metadata.php','private_file_cache.php','trusted_jwks.php'];
mkdir($root.'/lib', 0700, true); mkdir($root.'/config', 0700);
register_shutdown_function(static function () use ($root, $files): void {
    foreach ($files as $file) @unlink($root.'/lib/'.$file);
    @unlink($root.'/config/config.php'); @rmdir($root.'/lib'); @rmdir($root.'/config'); @rmdir($root);
});
foreach ($files as $file) if (!copy(dirname(__DIR__).'/lib/'.$file, $root.'/lib/'.$file)) exit(2);
$secret = str_repeat('synthetic-metadata-only-', 4);
file_put_contents($root.'/config/config.php', '<?php return '.var_export([
    'tenancy'=>['mode'=>'pool'],
    'suite_sso'=>['enabled'=>true,'issuer'=>'https://id.8westit.com','sso_secret'=>$secret,'token_algorithms'=>['HS256'],'mfa_policy_mode'=>'report'],
    'coastmark_billing'=>['tenant_id'=>1,'suite_tenant_id'=>71],
], true).';');
require_once $root.'/lib/auth.php';
require_once $root.'/lib/suite_customer_metadata.php';
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$pdo->exec("CREATE TABLE tenants(id INTEGER PRIMARY KEY,slug TEXT,name TEXT,status TEXT);
INSERT INTO tenants VALUES(1,'8west','House','active'),(2,'separate-msp','Other','active');
CREATE TABLE users(id INTEGER PRIMARY KEY,tenant_id INTEGER,suite_subject TEXT UNIQUE,role TEXT,is_active INTEGER);
INSERT INTO users VALUES(7,1,'t1u7','admin',1),(8,1,'t1u8','tech',1),(9,2,'t2u9','admin',1);
CREATE TABLE clients(id INTEGER PRIMARY KEY AUTOINCREMENT,tenant_id INTEGER,name TEXT,notes TEXT,suite_customer_id TEXT UNIQUE,suite_customer_version INTEGER DEFAULT 0,UNIQUE(tenant_id,name));
CREATE TABLE agents(id INTEGER PRIMARY KEY,client_id INTEGER);
CREATE TABLE enrollment_keys(id INTEGER PRIMARY KEY,client_id INTEGER,is_active INTEGER,expires_at TEXT);
CREATE TABLE managed_customer_outbox(id INTEGER PRIMARY KEY AUTOINCREMENT,tenant_id INTEGER,suite_customer_id TEXT,event_id TEXT UNIQUE,source_version INTEGER,status TEXT,payload_json TEXT,max_attempts INTEGER,next_attempt_at TEXT,attempts INTEGER DEFAULT 0,last_error TEXT DEFAULT '',last_http_status INTEGER,delivered_at TEXT,dead_lettered_at TEXT,created_at TEXT DEFAULT CURRENT_TIMESTAMP,UNIQUE(suite_customer_id,source_version));
CREATE TABLE managed_customer_identity_bindings(tenant_id INTEGER,suite_customer_id TEXT,identity_tenant_slug TEXT UNIQUE,weekly_report_email TEXT,owner_invite_email TEXT,owner_role TEXT,created_at TEXT DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(tenant_id,suite_customer_id));
CREATE TABLE managed_customer_identity_outbox(id INTEGER PRIMARY KEY AUTOINCREMENT,tenant_id INTEGER,suite_customer_id TEXT,event_id TEXT UNIQUE,source_version INTEGER,status TEXT,payload_json TEXT,next_attempt_at TEXT,attempts INTEGER DEFAULT 0,max_attempts INTEGER DEFAULT 10,error_code TEXT DEFAULT '',http_status INTEGER,delivered_at TEXT,dead_lettered_at TEXT,created_at TEXT DEFAULT CURRENT_TIMESTAMP,UNIQUE(tenant_id,suite_customer_id,source_version));
CREATE TABLE audit_log(id INTEGER PRIMARY KEY AUTOINCREMENT,tenant_id INTEGER,user_id INTEGER,agent_id INTEGER,action TEXT,detail TEXT,ip TEXT);");
$created = tenant_scope(1, static fn() => mp_active_tenant_write($pdo, 1, static fn(PDO $write) =>
    mp_managed_customer_identity_create_client($write, 1, 'Synthetic client', 'synthetic-client', 'reports@example.invalid', null)));
$customer = $created['customer_id']; $clientId = $created['client_id'];
$pdo->exec("INSERT INTO agents VALUES(1,$clientId); INSERT INTO enrollment_keys VALUES(1,$clientId,1,NULL)");
$claims = ['iss'=>'https://id.8westit.com','sub'=>'t1u7','email'=>'synthetic@example.invalid','exp'=>time()+3600,
    '8west:tenant'=>'8west','8west:role'=>'msp_admin','8west:products'=>['milepost','coastmark','safeharbor'],'8west:session_version'=>'1.2'];
$encode = static fn(string $s): string => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
$sign = static function (array $c) use ($encode, $secret): string {
    $input = $encode(json_encode(['alg'=>'HS256','typ'=>'JWT'])).'.'.$encode(json_encode($c));
    return $input.'.'.$encode(hash_hmac('sha256', $input, $secret, true));
};
$token = $sign($claims);
$feed = ['status'=>'ok','snapshot'=>['mode'=>'versioned','revoked'=>[],'authorizations'=>['t1u7'=>'1.2','t1u8'=>'1.2','t2u9'=>'1.2']]];
$passed = 0;
$check = static function (string $name, bool $condition) use (&$passed): void {
    if (!$condition) throw new RuntimeException('FAIL '.$name);
    $passed++;
};
$refused = static function (callable $call, ?int $status = null): bool {
    try { $call(); return false; } catch (MpCustomerMetadataException $error) { return $status === null || $error->status === $status; }
};
$read = ['contract'=>MP_CUSTOMER_METADATA_CONTRACT,'action'=>'read','customer_id'=>$customer,'expected_subject'=>'t1u7','read_nonce'=>mp_managed_customer_uuidv4()];
$first = mp_customer_metadata_read($pdo, $token, $read, $feed);
$check('issuer and local tenant namespaces stay distinct', $first['issuer_suite_tenant_id'] === 71 && $first['provider_tenant_id'] === 1);
$check('read is complete, nonce-correlated, and names the verified subject', count($first['events']) === 1 && $first['current'] === $first['events'][0]
    && $first['read_nonce'] === $read['read_nonce'] && $first['actor_subject'] === 't1u7');
$check('consumer expected subject is comparison only', $refused(fn()=>mp_customer_metadata_read($pdo,$token,array_replace($read,['expected_subject'=>'t1u8']),$feed),401));
$check('unmapped signed user cannot provision through metadata', $refused(fn()=>mp_customer_metadata_read($pdo,$sign(array_replace($claims,['sub'=>'t1u999'])),$read,$feed),403)
    && (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn() === 3 && session_status() === PHP_SESSION_NONE);
$countsBeforeLookup = [(int)$pdo->query('SELECT COUNT(*) FROM tenants')->fetchColumn(),
    (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(), (int)$pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn()];
foreach (['unmapped-tenant','separate-msp'] as $signedTenant) {
    $check('unmapped tenant or signed tenant-subject mismatch cannot admit existing user',
        $refused(fn()=>mp_customer_metadata_read($pdo,$sign(array_replace($claims,['8west:tenant'=>$signedTenant])),$read,$feed),403));
}
$check('verified other-tenant actor cannot read the house customer',
    $refused(fn()=>mp_customer_metadata_read($pdo,$sign(array_replace($claims,['sub'=>'t2u9','8west:tenant'=>'separate-msp'])),
        array_replace($read,['expected_subject'=>'t2u9']),$feed),403));
$check('rejected signed registry lookup creates no tenant user or audit', $countsBeforeLookup === [
    (int)$pdo->query('SELECT COUNT(*) FROM tenants')->fetchColumn(), (int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn(),
    (int)$pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn()]);
$tech = $sign(array_replace($claims,['sub'=>'t1u8','8west:role'=>'msp_tech']));
$check('existing technician visibility still reads metadata', mp_customer_metadata_read($pdo,$tech,array_replace($read,['expected_subject'=>'t1u8']),$feed)['client_exists']);
foreach ([['8west:products'=>['coastmark']],['8west:session_version'=>'1.3'],['iss'=>'https://wrong.invalid'],['exp'=>time()-20]] as $delta) {
    $check('stale or incompatible signed identity refused', $refused(fn()=>mp_customer_metadata_read($pdo,$sign(array_replace($claims,$delta)),$read,$feed)));
}
$check('invalid signature refused', $refused(fn()=>mp_customer_metadata_read($pdo,$token.'tampered',$read,$feed),401));
$check('unavailable revocation evidence refused', $refused(fn()=>mp_customer_metadata_read($pdo,$token,$read,['status'=>'unavailable']),503));
$intent = ['contract'=>MP_CUSTOMER_METADATA_CONTRACT,'action'=>'mutate','customer_id'=>$customer,'expected_subject'=>'t1u7',
    'intent_id'=>mp_managed_customer_uuidv4(),'expected_version'=>1,'expected_name'=>'Synthetic client','expected_status'=>'active','name'=>'Shared new name','status'=>'inactive'];
$actor = mp_customer_metadata_actor($pdo, $token, false, $feed);
$eventId = mp_customer_metadata_intent_event($actor, $intent);
$renderUser = $pdo->query('SELECT * FROM users WHERE id=7')->fetch(PDO::FETCH_ASSOC);
$renderTenant = auth_tenant_row(1,$pdo);
$localSession = ['uid'=>7,'auth_origin'=>'local'];
$suiteSession = ['uid'=>7,'auth_origin'=>'sso','suite_subject'=>'t1u7','suite_tenant_slug'=>'8west',
    'suite_role'=>'msp_admin','suite_session_version'=>'1.2'];
$check('same existing local session may use shared chrome',
    mp_customer_metadata_renderer_session_compatible($actor,$renderUser,$renderTenant,$claims,$localSession));
$check('same canonical decimal UID remains compatible',
    mp_customer_metadata_renderer_session_compatible($actor,$renderUser,$renderTenant,$claims,array_replace($localSession,['uid'=>'7'])));
$check('same current suite session may use shared chrome',
    mp_customer_metadata_renderer_session_compatible($actor,$renderUser,$renderTenant,$claims,$suiteSession));
foreach ([null,8,999,'7abc','07','7.0',7.0,true,'9223372036854775808'] as $uid) {
    $check('absent different stale or noncanonical UID uses endpoint-local rendering',
        !mp_customer_metadata_renderer_session_compatible($actor,$renderUser,$renderTenant,$claims,array_replace($localSession,['uid'=>$uid])));
}
foreach ([['suite_subject'=>'t1u8'],['suite_session_version'=>'1.1'],['suite_session_version'=>null],['auth_origin'=>'unknown']] as $delta) {
    $check('mismatched suite presentation uses endpoint-local rendering',
        !mp_customer_metadata_renderer_session_compatible($actor,$renderUser,$renderTenant,$claims,array_replace($suiteSession,$delta)));
}
$check('inactive existing session row cannot use shared chrome',
    !mp_customer_metadata_renderer_session_compatible($actor,array_replace($renderUser,['is_active'=>0]),$renderTenant,$claims,$localSession));
$check('presentation decision changes neither canonical authority nor session',
    mp_customer_metadata_actor($pdo,$token,false,$feed) === $actor && $localSession === ['uid'=>7,'auth_origin'=>'local']);
unset($CONFIG['suite_sso']['issuer']);
$defaultActor = mp_customer_metadata_actor($pdo, $token, false, $feed);
$check('omitted issuer uses exact configured verifier default for actor and intent',
    $defaultActor['issuer'] === 'https://id.8westit.com' && $defaultActor === $actor
    && mp_customer_metadata_intent_event($defaultActor, $intent) === $eventId);
$check('intent identity excludes editable input', $eventId === mp_customer_metadata_intent_event($actor,array_replace($intent,['name'=>'Other'])));
$check('intent identity binds original actor and issuer', $eventId !== mp_customer_metadata_intent_event(array_replace($actor,['subject'=>'t1u8']),$intent)
    && $eventId !== mp_customer_metadata_intent_event(array_replace($actor,['issuer'=>'https://other.invalid']),$intent));
$frozenV1 = $pdo->query('SELECT payload_json FROM managed_customer_outbox WHERE source_version=1')->fetchColumn();
$replaceFrozen = $pdo->prepare('UPDATE managed_customer_outbox SET payload_json = ? WHERE source_version = 1');
foreach (['"status":"inactive","status":"active"', '"status":"inactive","\\u0073tatus":"active"'] as $ambiguousStatus) {
    $ambiguous = str_replace('"status":"active"', $ambiguousStatus, $frozenV1);
    $check('fixture ambiguity would otherwise decode to the valid active event', $ambiguous !== $frozenV1
        && json_decode($ambiguous, true) === json_decode($frozenV1, true));
    $replaceFrozen->execute([$ambiguous]);
    $check('ambiguous frozen event makes metadata projection unavailable',
        $refused(fn()=>mp_customer_metadata_read($pdo,$token,$read,$feed),503) && !$pdo->inTransaction());
    try {
        tenant_scope(1, fn()=>mp_active_tenant_write($pdo,1,fn(PDO $write)=>
            mp_managed_customer_identity_rename_client($write,1,$clientId,'Synthetic client',1,'Must not rename')));
        $check('ambiguous retained-current mutation must fail',false);
    } catch (TenantLifecycleInvalid) {}
    $check('ambiguous retained-current mutation changes no client event or audit', !$pdo->inTransaction()
        && $pdo->query('SELECT name FROM clients')->fetchColumn() === 'Synthetic client'
        && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox')->fetchColumn() === 1
        && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_outbox')->fetchColumn() === 1
        && (int)$pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn() === 0);
    $replaceFrozen->execute([$frozenV1]);
}
$check('restored valid frozen bytes remain readable without normalization',
    mp_customer_metadata_read($pdo,$token,$read,$feed)['current'] === $first['current']
    && $pdo->query('SELECT payload_json FROM managed_customer_outbox WHERE source_version=1')->fetchColumn() === $frozenV1);
$check('technician read permission never grants management writes', $refused(fn()=>mp_customer_metadata_mutate($pdo,$tech,array_replace($intent,['expected_subject'=>'t1u8']),$feed),403));
$result = mp_customer_metadata_mutate($pdo, $token, $intent, $feed);
$check('inactive metadata is retained, not physical deletion', $result['result']['status'] === 'inactive'
    && (int)$pdo->query("SELECT COUNT(*) FROM clients WHERE id=$clientId")->fetchColumn() === 1
    && (int)$pdo->query('SELECT COUNT(*) FROM agents')->fetchColumn() === 1 && (int)$pdo->query('SELECT COUNT(*) FROM enrollment_keys')->fetchColumn() === 1);
$check('one atomic ordered v1/v2 and audit receipt', (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox')->fetchColumn() === 2
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_outbox')->fetchColumn() === 2
    && $pdo->query('SELECT status FROM managed_customer_identity_outbox WHERE source_version=2')->fetchColumn() === 'inactive'
    && (int)$pdo->query('SELECT user_id FROM audit_log')->fetchColumn() === 7);
$audit = json_decode($pdo->query('SELECT detail FROM audit_log')->fetchColumn(), true);
$check('omitted supported issuer default remains exact in atomic audit', $audit['issuer'] === $defaultActor['issuer']);
$CONFIG['suite_sso']['issuer'] = $actor['issuer'];
$check('audit has complete opaque association and no token or name', $audit['intent_id'] === $intent['intent_id'] && $audit['event_id'] === $eventId
    && $audit['subject'] === 't1u7' && !str_contains(json_encode($audit),$token) && !str_contains(json_encode($audit),'Shared new name'));
$again = mp_customer_metadata_mutate($pdo, $token, $intent, $feed);
$check('same intent returns one committed result', $again['result'] === $result['result'] && (int)$pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn() === 1);
foreach ([['name'=>'Changed'],['status'=>'active'],['expected_name'=>'Wrong old name'],['expected_status'=>'inactive'],['expected_version'=>2]] as $delta) {
    $check('same intent with altered full CAS input conflicts', $refused(fn()=>mp_customer_metadata_mutate($pdo,$token,array_replace($intent,$delta),$feed),409));
}
$receipt = mp_customer_metadata_read($pdo,$token,array_replace($intent,['action'=>'receipt']),$feed);
$check('unknown response recovers original result without writing', $receipt['result'] === $result['result']
    && $receipt['current']['source_version'] === 2 && (int)$pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn() === 1);
$unknown = array_replace($intent,['action'=>'receipt','intent_id'=>mp_managed_customer_uuidv4()]);
$check('absent receipt is unconfirmed and creates no event', mp_customer_metadata_read($pdo,$token,$unknown,$feed)['result'] === null
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox')->fetchColumn() === 2);
$rename = array_replace($intent,['intent_id'=>mp_managed_customer_uuidv4(),'expected_version'=>2,'expected_name'=>'Shared new name','expected_status'=>'inactive','name'=>'Inactive renamed']);
mp_customer_metadata_mutate($pdo,$token,$rename,$feed);
$check('rename preserves inactive state', $pdo->query('SELECT status FROM managed_customer_outbox WHERE source_version=3')->fetchColumn() === 'inactive');
tenant_scope(1, fn()=>mp_active_tenant_write($pdo,1,fn(PDO $write)=>mp_managed_customer_identity_rename_client($write,1,$clientId,'Inactive renamed',3,'CLI renamed')));
$check('existing rename seam also preserves inactive state', $pdo->query('SELECT status FROM managed_customer_identity_outbox WHERE source_version=4')->fetchColumn() === 'inactive');
$restore = array_replace($intent,['intent_id'=>mp_managed_customer_uuidv4(),'expected_version'=>4,'expected_name'=>'CLI renamed','expected_status'=>'inactive','name'=>'Explicit active','status'=>'active']);
mp_customer_metadata_mutate($pdo,$token,$restore,$feed);
$check('active requires explicit current-version intent', $pdo->query('SELECT status FROM managed_customer_outbox WHERE source_version=5')->fetchColumn() === 'active');
$before = [$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox')->fetchColumn(),$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_outbox')->fetchColumn(),$pdo->query('SELECT name FROM clients')->fetchColumn()];
$pdo->exec("CREATE TRIGGER refuse_audit BEFORE INSERT ON audit_log BEGIN SELECT RAISE(ABORT,'audit refusal'); END");
$failed = array_replace($restore,['intent_id'=>mp_managed_customer_uuidv4(),'expected_version'=>5,'expected_name'=>'Explicit active','expected_status'=>'active','name'=>'Must roll back']);
try { mp_customer_metadata_mutate($pdo,$token,$failed,$feed); $check('audit refusal must fail',false); } catch (PDOException) {}
$check('audit failure rolls back client and both outboxes', !$pdo->inTransaction() && $before === [$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox')->fetchColumn(),$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_outbox')->fetchColumn(),$pdo->query('SELECT name FROM clients')->fetchColumn()]);
$pdo->exec('DROP TRIGGER refuse_audit');
$pdo->exec("UPDATE users SET role='tech' WHERE id=7");
$check('current local role change refuses stale admin token', $refused(fn()=>mp_customer_metadata_mutate($pdo,$token,$failed,$feed),403));
$pdo->exec("UPDATE users SET role='admin' WHERE id=7");
$CONFIG['suite_sso']['mfa_policy_mode'] = 'enforce';
$check('configured MFA enforcement preserved', $refused(fn()=>mp_customer_metadata_read($pdo,$token,$read,$feed),403));
$CONFIG['suite_sso']['mfa_policy_mode'] = 'report';
$CONFIG['coastmark_billing']['suite_tenant_id'] = '71';
$check('house mapping never coerces an unverified ID pair', mp_customer_metadata_read($pdo,$token,$read,$feed)['issuer_suite_tenant_id'] === null);
$CONFIG['coastmark_billing']['suite_tenant_id'] = 71;
$pdo->exec("DELETE FROM clients WHERE id=$clientId");
$removed = mp_customer_metadata_read($pdo,$token,$read,$feed);
$check('absent client with historical active receipt is removed', !$removed['client_exists'] && $removed['current'] === null && end($removed['events'])['status'] === 'active');
$check('metadata route cannot recreate removed client', $refused(fn()=>mp_customer_metadata_mutate($pdo,$token,$failed,$feed),409)
    && (int)$pdo->query('SELECT COUNT(*) FROM clients')->fetchColumn() === 0);
$check('old intent receipt cannot resurrect current projection', mp_customer_metadata_read($pdo,$token,array_replace($intent,['action'=>'receipt']),$feed)['current'] === null);
// Same-UUID restore: the ordinary removed refusal stays until the reviewed restore appends active v3.
$restoreCreated = tenant_scope(1, static fn() => mp_active_tenant_write($pdo, 1, static fn(PDO $write) =>
    mp_managed_customer_identity_create_client($write, 1, 'Restored metadata client', 'restored-metadata-client',
        'reports@example.invalid', null)));
$restoreCustomer = $restoreCreated['customer_id'];
tenant_scope(1, static fn() => mp_active_tenant_write($pdo, 1, static fn(PDO $write) =>
    mp_managed_customer_identity_delete_client($write, 1, (int)$restoreCreated['client_id'])));
$restoreRead = array_replace($read, ['customer_id'=>$restoreCustomer, 'read_nonce'=>mp_managed_customer_uuidv4()]);
$restoreIntent = array_replace($intent, ['customer_id'=>$restoreCustomer, 'intent_id'=>mp_managed_customer_uuidv4(),
    'expected_version'=>2, 'expected_name'=>'Restored metadata client', 'expected_status'=>'inactive',
    'name'=>'Restored metadata client', 'status'=>'active']);
$removedBeforeRestore = mp_customer_metadata_read($pdo, $token, $restoreRead, $feed);
$check('removed bound client stays removed and the metadata route cannot recreate it',
    !$removedBeforeRestore['client_exists'] && $removedBeforeRestore['current'] === null
    && $refused(fn()=>mp_customer_metadata_mutate($pdo,$token,$restoreIntent,$feed),409)
    && (int)$pdo->query('SELECT COUNT(*) FROM clients WHERE suite_customer_id='.$pdo->quote($restoreCustomer))->fetchColumn() === 0);
$restoredByOperator = tenant_scope(1, static fn() => mp_active_tenant_write($pdo, 1, static fn(PDO $write) =>
    mp_managed_customer_identity_restore_client($write, 1, $restoreCustomer, 'Restored metadata client', 2,
        'restored-metadata-client', true)));
$restoredRead = mp_customer_metadata_read($pdo, $token, $restoreRead, $feed);
$check('restored projection is the normal current v3 under the same UUID with complete history',
    $restoredByOperator['outcome'] === 'created' && $restoredRead['client_exists']
    && $restoredRead['customer_id'] === $restoreCustomer
    && $restoredRead['current']['source_version'] === 3 && $restoredRead['current']['status'] === 'active'
    && $restoredRead['current']['event_id'] === $restoredByOperator['event_id']
    && array_column($restoredRead['events'], 'status') === ['active', 'inactive', 'active']);
$afterRestoreEdit = mp_customer_metadata_mutate($pdo, $token, array_replace($restoreIntent, [
    'intent_id'=>mp_managed_customer_uuidv4(), 'expected_version'=>3, 'expected_status'=>'active',
    'name'=>'Restored metadata renamed']), $feed);
$check('ordinary authorized edits continue from the restored version on both channels',
    $afterRestoreEdit['result']['source_version'] === 4
    && $afterRestoreEdit['result']['display_name'] === 'Restored metadata renamed'
    && $pdo->query('SELECT status FROM managed_customer_identity_outbox WHERE suite_customer_id='
        .$pdo->quote($restoreCustomer).' AND source_version=4')->fetchColumn() === 'active');
// suite-client-directory-v1: the complete per-MSP roster on the same endpoint and authority.
$directoryRead = ['contract'=>MP_CLIENT_DIRECTORY_CONTRACT,'action'=>'read','expected_subject'=>'t1u7',
    'read_nonce'=>mp_managed_customer_uuidv4()];
$refusedReason = static function (callable $call, string $reason, int $status): bool {
    try { $call(); return false; }
    catch (MpCustomerMetadataException $error) { return $error->reason === $reason && $error->status === $status; }
};
foreach ([array_replace($directoryRead,['customer_id'=>$customer]), array_diff_key($directoryRead,['read_nonce'=>true]),
          array_replace($directoryRead,['contract'=>MP_CUSTOMER_METADATA_CONTRACT]), array_replace($directoryRead,['action'=>'receipt']),
          array_replace($directoryRead,['read_nonce'=>'not-a-uuid']), array_replace($directoryRead,['expected_subject'=>7])] as $badDirectory) {
    $check('directory request keys and values are exact', $refusedReason(fn()=>mp_client_directory_read($pdo,$token,$badDirectory,$feed),'invalid_request',400));
}
$check('directory without an approved snapshot or marker is complete and empty',
    mp_client_directory_read($pdo,$token,$directoryRead,$feed)['customers'] === []);
// A bound LISTED retired canary: named in customer_ids, bound, then retired, and never approved.
$canaryCreated = tenant_scope(1, static fn() => mp_active_tenant_write($pdo, 1, static fn(PDO $write) =>
    mp_managed_customer_identity_create_client($write, 1, 'Bound listed retired canary', 'bound-listed-retired-canary', 'reports@example.invalid', null)));
tenant_scope(1, static fn() => mp_active_tenant_write($pdo, 1, static fn(PDO $write) =>
    mp_managed_customer_identity_delete_client($write, 1, (int)$canaryCreated['client_id'])));
$canary = $canaryCreated['customer_id'];
$unboundListed = mp_managed_customer_uuidv4();
$masterId = MP_MANAGED_CUSTOMER_IDENTITY_V2_MASTER_CUSTOMER_ID;
$pdo->exec("INSERT INTO managed_customer_identity_bindings(tenant_id,suite_customer_id,identity_tenant_slug,weekly_report_email,owner_invite_email,owner_role)
    VALUES(1,'$masterId','synthetic-master',NULL,NULL,NULL)");
$CONFIG['managed_customer_dispatch'] = ['tenant_slugs'=>['8west'],'customer_ids'=>[$restoreCustomer,$unboundListed,$masterId,$customer,$canary]];
// The approved legacy snapshot pins each business's ORIGINAL stored v1 bytes on both channels.
$birth = static fn(string $table, string $id): array => $pdo->query("SELECT event_id,payload_json FROM $table
    WHERE tenant_id=1 AND source_version=1 AND suite_customer_id=".$pdo->quote($id))->fetch(PDO::FETCH_ASSOC);
$legacyTuple = static fn(string $id, string $slug): array => ['tenant_id'=>1,'provider_tenant_slug'=>'8west',
    'issuer_suite_tenant_id'=>71,'customer_id'=>$id,'identity_tenant_slug'=>$slug,
    'initial_event_id'=>$birth('managed_customer_outbox',$id)['event_id'],
    'initial_payload_sha256'=>hash('sha256',$birth('managed_customer_outbox',$id)['payload_json']),
    'initial_identity_payload_sha256'=>hash('sha256',$birth('managed_customer_identity_outbox',$id)['payload_json'])];
$snapshot = static fn(array $entries): array => ['legacy_admissions'=>['contract'=>'milepost-legacy-business-admissions-v1','entries'=>$entries]];
$approved = [$legacyTuple($customer,'synthetic-client'), $legacyTuple($restoreCustomer,'restored-metadata-client')];
$check('both channels share one birth event, with distinct original bytes per channel',
    $birth('managed_customer_identity_outbox',$customer)['event_id'] === $approved[0]['initial_event_id']
    && $approved[0]['initial_payload_sha256'] !== $approved[0]['initial_identity_payload_sha256']);
$CONFIG['managed_customer_directory'] = $snapshot($approved);
$beforeDirectory = time();
$directory = mp_client_directory_read($pdo,$token,$directoryRead,$feed);
$afterDirectory = time();
$expectedOrder = [$customer,$restoreCustomer]; sort($expectedOrder, SORT_STRING);
$byId = array_column($directory['customers'], null, 'customer_id');
$latestEvent = static fn(string $id): array => mp_managed_customer_event_from_outbox_row(
    $pdo->query('SELECT * FROM managed_customer_outbox WHERE suite_customer_id='.$pdo->quote($id).' ORDER BY source_version DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC), 1, '8west');
$check('directory reply has exactly the frozen envelope keys', mp_customer_metadata_keys($directory, ['ok','contract','actor_subject',
    'provider_tenant_id','provider_tenant_slug','issuer_suite_tenant_id','read_nonce','read_at','customers'])
    && $directory['ok'] === true && $directory['contract'] === 'suite-client-directory-v1' && $directory['actor_subject'] === 't1u7'
    && $directory['provider_tenant_id'] === 1 && $directory['provider_tenant_slug'] === '8west'
    && $directory['issuer_suite_tenant_id'] === 71 && $directory['read_nonce'] === $directoryRead['read_nonce']);
$check('directory read_at is integer Unix UTC seconds from this read', is_int($directory['read_at'])
    && $directory['read_at'] >= $beforeDirectory && $directory['read_at'] <= $afterDirectory);
$check('only exact approved legacy tuples are members; a bound listed retired canary, an unbound listed id and the master UUID stay out, in UUID order',
    array_column($directory['customers'], 'customer_id') === $expectedOrder
    && !isset($byId[$canary]) && !isset($byId[$unboundListed]) && !isset($byId[$masterId]));
$routing = mp_managed_customer_dispatch_allowlists();
$check('the retired canary keeps the same delivery routing as the approved businesses; routing is never membership',
    is_array($routing) && mp_managed_customer_dispatch_route($routing,'8west',$canary) === 'customer'
    && mp_managed_customer_dispatch_route($routing,'8west',$customer) === 'customer');
$check('each entry has exactly the frozen item keys and no contact, legal, billing or local id',
    array_reduce($directory['customers'], static fn(bool $ok, array $item): bool => $ok && mp_customer_metadata_keys($item,
        ['customer_id','source_version','event_id','display_name','status','client_exists']), true)
    && !str_contains(json_encode($directory), 'reports@example.invalid')
    && !str_contains(json_encode($directory), '"client_id"'));
$restoredLatest = $latestEvent($restoreCustomer); $removedLatest = $latestEvent($customer);
$check('each entry is the latest event of its full history, including a removed tombstone',
    $byId[$restoreCustomer] === ['customer_id'=>$restoreCustomer,'source_version'=>4,'event_id'=>$restoredLatest['event_id'],
        'display_name'=>'Restored metadata renamed','status'=>'active','client_exists'=>true]
    && $byId[$customer] === ['customer_id'=>$customer,'source_version'=>5,'event_id'=>$removedLatest['event_id'],
        'display_name'=>'Explicit active','status'=>'active','client_exists'=>false]);
$selectedEvents = mp_customer_metadata_read($pdo,$token,array_replace($read,['customer_id'=>$restoreCustomer,
    'read_nonce'=>mp_managed_customer_uuidv4()]),$feed)['events'];
$check('directory entry agrees with the selected-customer read of the same history',
    end($selectedEvents)['event_id'] === $byId[$restoreCustomer]['event_id']
    && count($selectedEvents) === $byId[$restoreCustomer]['source_version']);
foreach (['tenant-wide route' => ['tenant_slugs'=>['8west'],'customer_ids'=>[],'tenant_wide_slugs'=>['8west']],
    'empty allowlists' => ['tenant_slugs'=>[],'customer_ids'=>[]],
    'invalid duplicate allowlist' => ['tenant_slugs'=>['8west'],'customer_ids'=>[$restoreCustomer,$restoreCustomer]],
    'malformed dispatch block' => 'not-an-array'] as $label => $dispatchConfig) {
    $CONFIG['managed_customer_dispatch'] = $dispatchConfig;
    $check('dispatch configuration never changes directory membership: '.$label,
        array_column(mp_client_directory_read($pdo,$token,$directoryRead,$feed)['customers'], 'customer_id') === $expectedOrder);
}
$CONFIG['managed_customer_dispatch'] = ['tenant_slugs'=>['8west'],'customer_ids'=>[$restoreCustomer,$customer,$canary]];
$CONFIG['managed_customer_directory'] = $snapshot([]);
$check('an empty approved snapshot admits no legacy business', mp_client_directory_read($pdo,$token,$directoryRead,$feed)['customers'] === []);
unset($CONFIG['managed_customer_directory']);
$check('an absent snapshot admits no legacy business', mp_client_directory_read($pdo,$token,$directoryRead,$feed)['customers'] === []);
$CONFIG['managed_customer_directory'] = [];
$check('a directory block without legacy_admissions admits no legacy business',
    mp_client_directory_read($pdo,$token,$directoryRead,$feed)['customers'] === []);
$CONFIG['managed_customer_directory'] = $snapshot(array_merge($approved, [array_replace($approved[0], ['tenant_id'=>2,
    'provider_tenant_slug'=>'separate-msp','issuer_suite_tenant_id'=>72,'customer_id'=>mp_managed_customer_uuidv4(),
    'identity_tenant_slug'=>'separate-legacy','initial_event_id'=>mp_managed_customer_uuidv4()])]));
$check("another provider's well-formed entry is neither proved against nor served to this provider",
    array_column(mp_client_directory_read($pdo,$token,$directoryRead,$feed)['customers'], 'customer_id') === $expectedOrder);
$v1Raw = $birth('managed_customer_outbox',$customer)['payload_json'];
$reencoded = json_encode(json_decode($v1Raw, true, 16, JSON_THROW_ON_ERROR), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
$wrapper = $snapshot($approved)['legacy_admissions'];
$withFirst = static fn(array $change): array => $snapshot([array_replace($approved[0], $change), $approved[1]]);
$withBoth = static fn(array $change): array => $snapshot([array_replace($approved[0], $change), array_replace($approved[1], $change)]);
$refusedSnapshots = [
    'wrong contract' => ['legacy_admissions'=>array_replace($wrapper, ['contract'=>'milepost-legacy-business-admissions-v2'])],
    'extra wrapper key' => ['legacy_admissions'=>$wrapper + ['note'=>'unexpected']],
    'associative entries' => ['legacy_admissions'=>array_replace($wrapper, ['entries'=>['first'=>$approved[0]]])],
    'list directory block' => [$wrapper],
    'missing entry key' => $snapshot([array_diff_key($approved[0], ['initial_identity_payload_sha256'=>true]), $approved[1]]),
    'extra entry key' => $snapshot([$approved[0] + ['display_name'=>'Synthetic client'], $approved[1]]),
    'string tenant id' => $withFirst(['tenant_id'=>'1']),
    'string issuer' => $withBoth(['issuer_suite_tenant_id'=>'71']),
    'uppercase customer UUID' => $withFirst(['customer_id'=>strtoupper($customer)]),
    'uppercase digest' => $withFirst(['initial_payload_sha256'=>strtoupper($approved[0]['initial_payload_sha256'])]),
    'master UUID' => $withFirst(['customer_id'=>$masterId]),
    'duplicate customer' => $snapshot([$approved[0], $approved[0]]),
    'duplicate birth event' => $snapshot([$approved[0], array_replace($approved[1], ['initial_event_id'=>$approved[0]['initial_event_id']])]),
    'duplicate identity slug' => $snapshot([$approved[0], array_replace($approved[1], ['identity_tenant_slug'=>'synthetic-client'])]),
    'one tenant with two provider tuples' => $snapshot([$approved[0], array_replace($approved[1], ['issuer_suite_tenant_id'=>72])]),
    'wrong validated issuer' => $withBoth(['issuer_suite_tenant_id'=>72]),
    'this tenant under another provider slug' => $withBoth(['provider_tenant_slug'=>'house-alias']),
    'this provider slug under another tenant id' => $withBoth(['tenant_id'=>2]),
    'wrong identity namespace' => $withFirst(['identity_tenant_slug'=>'synthetic-other']),
    'a later event as the birth' => $withFirst(['initial_event_id'=>$latestEvent($customer)['event_id']]),
    'wrong Safeharbor-channel digest' => $withFirst(['initial_payload_sha256'=>hash('sha256', 'not the birth')]),
    're-encoded Safeharbor-channel JSON' => $withFirst(['initial_payload_sha256'=>hash('sha256', $reencoded)]),
    'wrong ID-channel digest' => $withFirst(['initial_identity_payload_sha256'=>hash('sha256', 'not the birth')]),
    'one channel digest on both channels' => $withFirst(['initial_identity_payload_sha256'=>$approved[0]['initial_payload_sha256']]),
    'configured but unbound' => $snapshot([...$approved, array_replace($approved[0], ['customer_id'=>$unboundListed,
        'identity_tenant_slug'=>'unbound-listed','initial_event_id'=>mp_managed_customer_uuidv4()])]),
];
$durableRows = static fn(): array => array_map(static fn(string $table): array => $pdo->query("SELECT * FROM $table ORDER BY 1,2")->fetchAll(),
    ['clients','managed_customer_outbox','managed_customer_identity_outbox','managed_customer_identity_bindings']);
$rowsBeforeRefusals = $durableRows();
$check('the re-encoded fixture really differs from the frozen bytes', $reencoded !== $v1Raw);
foreach ($refusedSnapshots as $label => $value) {
    $CONFIG['managed_customer_directory'] = $value;
    $check('the whole directory is unavailable, never a shorter list: '.$label,
        $refusedReason(fn()=>mp_client_directory_read($pdo,$token,$directoryRead,$feed),'directory_unavailable',503) && !$pdo->inTransaction());
}
$check('refused snapshots write nothing', $durableRows() === $rowsBeforeRefusals);
$CONFIG['managed_customer_directory'] = $snapshot($approved);
$check('technician visibility reads the directory; subject mismatch refuses',
    count(mp_client_directory_read($pdo,$tech,array_replace($directoryRead,['expected_subject'=>'t1u8']),$feed)['customers']) === 2
    && $refusedReason(fn()=>mp_client_directory_read($pdo,$token,array_replace($directoryRead,['expected_subject'=>'t1u8']),$feed),'sign_in',401));
$check('a verified unadmitted provider gets directory_unavailable, never another tenant roster',
    $refusedReason(fn()=>mp_client_directory_read($pdo,$sign(array_replace($claims,['sub'=>'t2u9','8west:tenant'=>'separate-msp'])),
        array_replace($directoryRead,['expected_subject'=>'t2u9']),$feed),'directory_unavailable',503));
$CONFIG['coastmark_billing']['suite_tenant_id'] = '71';
$check('a missing issuer relation makes the directory unavailable',
    $refusedReason(fn()=>mp_client_directory_read($pdo,$token,$directoryRead,$feed),'directory_unavailable',503));
$CONFIG['coastmark_billing']['suite_tenant_id'] = 71;
// A proved birth never makes a later invalid event acceptable.
$removedV2 = $pdo->query('SELECT payload_json FROM managed_customer_outbox WHERE suite_customer_id='.$pdo->quote($customer).' AND source_version=2')->fetchColumn();
$pdo->prepare('UPDATE managed_customer_outbox SET payload_json = ? WHERE suite_customer_id = ? AND source_version = 2')
    ->execute([str_replace('"status":"inactive"', '"status":"active","status":"inactive"', $removedV2), $customer]);
$check('one invalid lineage after an approved birth makes the whole directory unavailable, not a shorter list',
    str_contains((string)$removedV2, '"status":"inactive"')
    && $refusedReason(fn()=>mp_client_directory_read($pdo,$token,$directoryRead,$feed),'directory_unavailable',503) && !$pdo->inTransaction());
$pdo->prepare('UPDATE managed_customer_outbox SET payload_json = ? WHERE suite_customer_id = ? AND source_version = 2')->execute([$removedV2, $customer]);
$pdo->exec("UPDATE users SET is_active=0 WHERE id=7");
$check('the current actor is rechecked: a deactivated user cannot read the directory',
    $refusedReason(fn()=>mp_client_directory_read($pdo,$token,$directoryRead,$feed),'not_permitted',403));
$pdo->exec("UPDATE users SET is_active=1 WHERE id=7");
$check('revocation evidence is still required', $refusedReason(fn()=>mp_client_directory_read($pdo,$token,$directoryRead,['status'=>'unavailable']),'authorization_unavailable',503));
$base = ['ok'=>true,'contract'=>MP_CLIENT_DIRECTORY_CONTRACT,'actor_subject'=>'t1u7','provider_tenant_id'=>1,'provider_tenant_slug'=>'8west',
    'issuer_suite_tenant_id'=>71,'read_nonce'=>$directoryRead['read_nonce'],'read_at'=>time()];
$entry = ['customer_id'=>$customer,'source_version'=>1,'event_id'=>$customer,'display_name'=>'x','status'=>'active','client_exists'=>true];
$check('more than 256 entries is unavailable, never truncated', $refusedReason(fn()=>mp_client_directory_bounded($base + ['customers'=>array_fill(0,257,$entry)]),'directory_unavailable',503)
    && count(mp_client_directory_bounded($base + ['customers'=>array_fill(0,256,$entry)])['customers']) === 256);
$check('more than 512 KiB as served is unavailable, never truncated',
    $refusedReason(fn()=>mp_client_directory_bounded($base + ['customers'=>[array_replace($entry,['display_name'=>str_repeat("\u{e9}",90000)])]]),'directory_unavailable',503));
$check('v1 selected read keeps its exact reply keys and ISO read_at',
    mp_customer_metadata_keys($v1Reply = mp_customer_metadata_read($pdo,$token,array_replace($read,['customer_id'=>$restoreCustomer]),$feed),
        ['ok','contract','actor_subject','read_at','provider_tenant_id','provider_tenant_slug','issuer_suite_tenant_id',
         'customer_id','client_exists','current','events','read_nonce'])
    && preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z\z/D', $v1Reply['read_at']) === 1);
// Durable admission markers join the approved legacy snapshot; installed all-NULL history never does.
$CONFIG['managed_customer_dispatch'] = ['tenant_slugs'=>['8west'],'customer_ids'=>[$restoreCustomer,$canary]];
$pdo->exec('ALTER TABLE managed_customer_outbox ADD COLUMN admission TEXT NULL');
$pdo->exec('ALTER TABLE managed_customer_identity_outbox ADD COLUMN admission TEXT NULL');
$check('the installed column with all-NULL history admits no new member',
    array_column(mp_client_directory_read($pdo,$token,$directoryRead,$feed)['customers'], 'customer_id') === $expectedOrder);
$admittedDirectory = tenant_scope(1, static fn() => mp_active_tenant_write($pdo, 1, static fn(PDO $write) =>
    mp_managed_customer_identity_create_client($write, 1, 'Admitted directory client', 'admitted-directory-client', 'reports@example.invalid', null, '', true)));
$markerDirectory = mp_client_directory_read($pdo,$token,$directoryRead,$feed);
$markerIds = [$customer, $restoreCustomer, $admittedDirectory['customer_id']]; sort($markerIds, SORT_STRING);
$markerById = array_column($markerDirectory['customers'], null, 'customer_id');
$check('a created marker admits a bound customer outside the snapshot and customer_ids; the listed retired canary stays out',
    $admittedDirectory['admitted'] === true && array_column($markerDirectory['customers'], 'customer_id') === $markerIds
    && $markerById[$admittedDirectory['customer_id']]['display_name'] === 'Admitted directory client'
    && $markerById[$admittedDirectory['customer_id']]['source_version'] === 1
    && !isset($markerById[$canary]));
$CONFIG['managed_customer_dispatch'] = ['tenant_slugs'=>[],'customer_ids'=>[]];
$CONFIG['managed_customer_directory'] = $snapshot([]);
$check('a marker is durable admission that depends on neither the dispatch allowlist nor the snapshot',
    array_column(mp_client_directory_read($pdo,$token,$directoryRead,$feed)['customers'], 'customer_id') === [$admittedDirectory['customer_id']]);
// Mixed history: an approved legacy business is later deleted and restored with a genuine marker.
$CONFIG['managed_customer_directory'] = $snapshot($approved);
$restoreClient = (int)$pdo->query('SELECT id FROM clients WHERE suite_customer_id='.$pdo->quote($restoreCustomer))->fetchColumn();
tenant_scope(1, static fn() => mp_active_tenant_write($pdo, 1, static fn(PDO $write) =>
    mp_managed_customer_identity_delete_client($write, 1, $restoreClient)));
$reRestored = tenant_scope(1, static fn() => mp_active_tenant_write($pdo, 1, static fn(PDO $write) =>
    mp_managed_customer_identity_restore_client($write, 1, $restoreCustomer, 'Restored metadata renamed', 5,
        'restored-metadata-client', true)));
$mixed = mp_client_directory_read($pdo,$token,$directoryRead,$feed);
$mixedById = array_column($mixed['customers'], null, 'customer_id');
$check('an approved legacy business with a later genuine restored marker is one member at its latest version',
    ($reRestored['admitted'] ?? null) === true && array_column($mixed['customers'], 'customer_id') === $markerIds
    && $mixedById[$restoreCustomer]['source_version'] === 6 && $mixedById[$restoreCustomer]['status'] === 'active'
    && $mixedById[$restoreCustomer]['client_exists'] === true);
$CONFIG['managed_customer_directory'] = $snapshot([$approved[0]]);
$check('its restored marker alone keeps it once the snapshot no longer names it',
    array_column(mp_client_directory_read($pdo,$token,$directoryRead,$feed)['customers'], 'customer_id') === $markerIds);
$CONFIG['managed_customer_directory'] = $snapshot($approved);
$check('directory reads never write a marker: only the two genuine markers exist on each channel',
    (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox WHERE admission IS NOT NULL')->fetchColumn() === 2
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_outbox WHERE admission IS NOT NULL')->fetchColumn() === 2
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox WHERE admission IS NOT NULL AND suite_customer_id IN ('
        .$pdo->quote($customer).','.$pdo->quote($canary).')')->fetchColumn() === 0);
$pdo->exec("UPDATE managed_customer_outbox SET admission='restored' WHERE source_version=1 AND suite_customer_id="
    . $pdo->quote($canary));
$check('an invalid marker makes the directory unavailable, never a guessed roster',
    $refusedReason(fn()=>mp_client_directory_read($pdo,$token,$directoryRead,$feed),'directory_unavailable',503));
$pdo->exec('UPDATE managed_customer_outbox SET admission=NULL WHERE suite_customer_id=' . $pdo->quote($canary));
$pdo->exec("DELETE FROM managed_customer_identity_bindings WHERE suite_customer_id='$masterId'");
unset($CONFIG['managed_customer_dispatch'], $CONFIG['managed_customer_directory']);
$check('duplicate JSON member rejected', $refused(fn()=>mp_customer_metadata_decode('{"action":"read","action":"receipt"}'),400));
$check('escaped duplicate member rejected', $refused(fn()=>mp_customer_metadata_decode('{"action":"read","\u0061ction":"receipt"}'),400));
$check('whole response bound is enforced', $refused(fn()=>mp_customer_metadata_bounded(['large'=>str_repeat('x',524289)]),503));
$source = file_get_contents(dirname(__DIR__).'/public/suite_customer_metadata.php');
$check('JSON endpoint cannot submit mutations', str_contains($source,"['read', 'receipt']") && !str_contains($source,'$user = require_login('));
$check('JSON endpoint routes only the exact directory contract to the directory read and keeps the v1 read',
    str_contains($source, "(\$request['contract'] ?? null) === MP_CLIENT_DIRECTORY_CONTRACT")
    && str_contains($source, 'if ($directory) json_out(mp_client_directory_read(db(), $matches[1], $request));')
    && str_contains($source, 'json_out(mp_customer_metadata_read(db(), $matches[1], $request));')
    && str_contains($source, "\$directory ? 'directory_unavailable' : 'projection_unavailable'"));
echo "$passed metadata checks passed\n";
