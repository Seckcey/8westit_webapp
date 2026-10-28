<?php
/** Real configured issuer verification and existing producer primitives in a disposable fixture. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(1);
$root = sys_get_temp_dir().'/mp-client-company-'.bin2hex(random_bytes(8));
$files = ['auth.php','bootstrap.php','tenancy.php','client_dashboard.php','suite_preferences.php','suite_revocation.php',
    'managed_customer.php','managed_customer_identity.php','managed_customer_identity_v2.php','suite_managed_provider.php','suite_customer_metadata.php','suite_client_company.php','customer_access.php','private_file_cache.php','trusted_jwks.php'];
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
    'coastmark_billing_export'=>['tenant_id'=>1,'suite_tenant_id'=>71],
], true).';');
require_once $root.'/lib/auth.php';
require_once $root.'/lib/suite_client_company.php';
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

$pdo->exec("CREATE TABLE customer_subject_access(tenant_id INTEGER,client_id INTEGER,customer_id TEXT,reference TEXT,generation INTEGER,status TEXT,issuer_subject TEXT,identity_tenant_slug TEXT,identity_role TEXT,customer_role TEXT);
CREATE TABLE suite_managed_providers(tenant_id INTEGER,issuer_tenant_id INTEGER,provider_slug TEXT,owner_user_id INTEGER,owner_subject TEXT,lease_until TEXT);
UPDATE managed_customer_outbox SET delivered_at=CURRENT_TIMESTAMP;
UPDATE managed_customer_identity_outbox SET delivered_at=CURRENT_TIMESTAMP;");
$claims=['iss'=>'https://id.8westit.com','sub'=>'t91u5','email'=>'synthetic@example.invalid','exp'=>time()+3600,
    '8west:tenant'=>'synthetic-client','8west:role'=>'client_owner','8west:products'=>['safeharbor'],'8west:session_version'=>'1.2'];
$encode=static fn(string $s):string=>rtrim(strtr(base64_encode($s),'+/','-_'),'=');
$sign=static function(array $c)use($encode,$secret):string {
    $input=$encode(json_encode(['alg'=>'HS256','typ'=>'JWT'])).'.'.$encode(json_encode($c));
    return $input.'.'.$encode(hash_hmac('sha256',$input,$secret,true));
};
$token=$sign($claims);
$feed=['status'=>'ok','snapshot'=>['mode'=>'versioned','generated_at'=>time(),'revoked'=>[],'authorizations'=>['t91u5'=>'1.2','t1u8'=>'1.2']]];
$passed=0;
$check=static function(string $name,bool $ok)use(&$passed):void{if(!$ok)throw new RuntimeException('FAIL '.$name);$passed++;};
$refused=static function(callable $call,?string $reason=null):bool{
    try{$call();return false;}catch(MpCustomerMetadataException $e){return $reason===null || $e->reason===$reason;}
};
$target=['provider_slug'=>'8west','customer_id'=>$customer,'access'=>null];
$read=['contract'=>MP_CLIENT_COMPANY_CONTRACT,'action'=>'read','expected_subject'=>$claims['sub'],'read_nonce'=>mp_managed_customer_uuidv4(),'target'=>$target];
$call=static fn(array $r)=>mp_client_company_dispatch($pdo,$token,$r,$feed);
$list=['contract'=>MP_CLIENT_COMPANY_CONTRACT,'action'=>'access_list','expected_subject'=>$claims['sub'],'read_nonce'=>mp_managed_customer_uuidv4()];
$first=$call($read);
$check('provider issuer ID distinct from original home/local client', $first['context']['provider_suite_tenant_id']===71
    && $first['context']['identity_tenant_slug']==='synthetic-client' && $claims['sub']==='t91u5');
$check('list carries integer provider issuer ID',$call($list)['items'][0]['provider_suite_tenant_id']===71);
$mapping=$CONFIG['coastmark_billing_export'];
foreach ([[],['tenant_id'=>2,'suite_tenant_id'=>71],['tenant_id'=>1,'suite_tenant_id'=>'71'],['tenant_id'=>1,'suite_tenant_id'=>0],['tenant_id'=>1,'suite_tenant_id'=>4294967296]] as $badMapping) {
    $CONFIG['coastmark_billing_export']=$badMapping;
    $check('house tuple must be exact/current UINT32',$refused(fn()=>$call($read),'customer_unavailable'));
}
$CONFIG['coastmark_billing_export']=['tenant_id'=>1,'suite_tenant_id'=>4294967295];
$check('UINT32 upper bound stays JSON integer',$call($read)['context']['provider_suite_tenant_id']===4294967295);
$CONFIG['coastmark_billing_export']=$mapping;
$check('actual canonical layout without old key',$call($read)['context']['provider_suite_tenant_id']===71 && !array_key_exists('coastmark_billing',$CONFIG));
$CONFIG['coastmark_billing']=['tenant_id'=>1,'suite_tenant_id'=>72];
$check('conflicting old and canonical mappings refused',$refused(fn()=>$call($read),'customer_unavailable'));
$CONFIG['coastmark_billing']=$mapping;
$check('agreeing legacy/canonical mappings compatible',$call($read)['context']['provider_suite_tenant_id']===71);
unset($CONFIG['coastmark_billing_export']);
$check('old layout remains supported when canonical absent',$call($read)['context']['provider_suite_tenant_id']===71);
$CONFIG['coastmark_billing_export']=null;
$check('present null canonical never falls back',$refused(fn()=>$call($read),'customer_unavailable'));
$CONFIG['coastmark_billing_export']=$mapping;$CONFIG['coastmark_billing']=null;
$check('present null legacy conflicts with canonical',$refused(fn()=>$call($read),'customer_unavailable'));
$CONFIG['coastmark_billing']=$mapping;
$CONFIG['coastmark_billing_export']=['tenant_id'=>1,'suite_tenant_id'=>'71'];
$check('invalid canonical never falls back',$refused(fn()=>$call($read),'customer_unavailable'));
unset($CONFIG['coastmark_billing']);$CONFIG['coastmark_billing_export']=$mapping;

$check('native owner no operator admitted', $first['context']['identity_tenant_slug']==='synthetic-client' && $first['context']['role']==='client_owner'
    && $first['actor_subject']==='t91u5' && is_int($first['read_at']) && $first['read_nonce']===$read['read_nonce']);
$check('list only own admin contexts',count($call($list)['items'])===1);
$check('no operator/session created',(int)$pdo->query('SELECT COUNT(*) FROM users')->fetchColumn()===3 && session_status()===PHP_SESSION_NONE);
foreach (['client_staff','client_viewer','msp_admin','msp_owner'] as $role) $check('raw role cannot act '.$role,
    $refused(fn()=>mp_client_company_dispatch($pdo,$sign(array_replace($claims,['8west:role'=>$role])),$read,$feed),'not_permitted'));
foreach ([['8west:tenant'=>'foreign-client'],['8west:products'=>['milepost']],['8west:session_version'=>'1.3'],['8west:session_version'=>null],['exp'=>time()-60],['iss'=>'https://foreign.invalid'],['aud'=>'milepost'],['azp'=>'milepost'],['nonce'=>'oidc']] as $delta)
    $check('wrong/stale original claims rejected',$refused(fn()=>mp_client_company_dispatch($pdo,$sign(array_replace($claims,$delta)),$read,$feed)));
$check('subject is comparison only',$refused(fn()=>$call(array_replace($read,['expected_subject'=>'t1u8'])),'sign_in'));
$check('invalid signature',$refused(fn()=>mp_client_company_dispatch($pdo,$token.'x',$read,$feed),'sign_in'));
foreach ([-301,61] as $offset) {
    $bad=$feed;$bad['snapshot']['generated_at']=time()+$offset;
    $check('stale/future feed',$refused(fn()=>mp_client_company_dispatch($pdo,$token,$read,$bad),'authorization_unavailable'));
}
$bad=$feed;$bad['snapshot']['authorizations']['t91u5']='1.3';
$check('revoked session',$refused(fn()=>mp_client_company_dispatch($pdo,$token,$read,$bad),'not_permitted'));
$intent=['contract'=>MP_CLIENT_COMPANY_CONTRACT,'action'=>'mutate','expected_subject'=>$claims['sub'],'target'=>$target,'intent_id'=>mp_managed_customer_uuidv4(),
    'expected_version'=>1,'expected_name'=>'Synthetic client','expected_status'=>'active','name'=>'Updated client'];
$check('missing receipt null',$call(array_replace($intent,['action'=>'receipt']))['receipt']===null);
$saved=$call($intent);
$check('atomic canonical name and receipt',$saved['receipt']['source_version']===2 && $saved['current']['name']==='Updated client');
$check('pending name delivery permits read',$call($read)['current']['source_version']===2 && !$pdo->query('SELECT delivered_at FROM managed_customer_identity_outbox WHERE source_version=2')->fetchColumn());
$check('receipt recovery',$call(array_replace($intent,['action'=>'receipt']))['receipt']===$saved['receipt']);
$check('exact replay no extra audit',$call($intent)['receipt']===$saved['receipt'] && (int)$pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn()===1);
$check('original subject audit no user',$pdo->query('SELECT user_id FROM audit_log')->fetchColumn()===null && str_contains($pdo->query('SELECT detail FROM audit_log')->fetchColumn(),'t91u5'));
$check('altered output intent conflict',$refused(fn()=>$call(array_replace($intent,['name'=>'Other'])),'intent_conflict'));
$check('altered before intent conflict',$refused(fn()=>$call(array_replace($intent,['expected_name'=>'Other'])),'intent_conflict'));
$check('stale new intent CAS conflict',$refused(fn()=>$call(array_replace($intent,['intent_id'=>mp_managed_customer_uuidv4()])),'state_changed'));
$noop=array_replace($intent,['intent_id'=>mp_managed_customer_uuidv4(),'expected_version'=>2,'expected_name'=>'Updated client']);
$check('no-op preserves receipt/version',$call($noop)['receipt']['source_version']===3);
$check('old receipt separate from current',$call(array_replace($intent,['action'=>'receipt']))['current']['source_version']===3);
$ref=str_repeat('a',32);
$q=$pdo->prepare('INSERT INTO customer_subject_access VALUES(?,?,?,?,?,?,?,?,?,?)');
$q->execute([1,$clientId,$customer,$ref,1,'active','t1u8','8west','msp_tech','client_admin']);
$delegated=$sign(array_replace($claims,['sub'=>'t1u8','8west:tenant'=>'8west','8west:role'=>'msp_tech']));
$dread=array_replace($read,['expected_subject'=>'t1u8','target'=>array_replace($target,['access'=>['reference'=>$ref,'generation'=>1]])]);
$dcall=static fn(array $r)=>mp_client_company_dispatch($pdo,$delegated,$r,$feed);
$check('CSA derives effective admin original actor',$dcall($dread)['context']['role']==='client_admin' && $dcall($dread)['actor_subject']==='t1u8');
$check('CSA discovery for ID People/report adapter',count($dcall(array_replace($list,['expected_subject'=>'t1u8']))['items'])===1);
$check('CSA cannot drop grant',$refused(fn()=>$dcall(array_replace($dread,['target'=>$target])),'not_permitted'));
foreach (['status'=>'revoked','generation'=>2,'issuer_subject'=>'t1u7','identity_role'=>'msp_admin','identity_tenant_slug'=>'foreign','customer_role'=>'client_viewer'] as $column=>$value) {
    $old=$pdo->query("SELECT $column FROM customer_subject_access")->fetchColumn();
    $q=$pdo->prepare("UPDATE customer_subject_access SET $column=?");$q->execute([$value]);
    $check('current grant '.$column,$refused(fn()=>$dcall($dread),'not_permitted'));$q->execute([$old]);
}
$dintent=array_replace($noop,['expected_subject'=>'t1u8','target'=>$dread['target'],'intent_id'=>mp_managed_customer_uuidv4(),'expected_version'=>3,'name'=>'Delegated name']);
$check('CSA write same receipt',$dcall($dintent)['receipt']['source_version']===4);
$pdo->exec("UPDATE customer_subject_access SET status='revoked'");
$check('revoked grant blocks old receipt',$refused(fn()=>$dcall(array_replace($dintent,['action'=>'receipt'])),'not_permitted'));
$pdo->exec("UPDATE customer_subject_access SET status='active'");
$pdo->prepare('INSERT INTO suite_managed_providers VALUES(2,72,?,?,?,?)')->execute(['separate-msp',9,'t2u9',gmdate('Y-m-d H:i:s',time()+300)]);
$other=tenant_scope(2,static fn()=>mp_active_tenant_write($pdo,2,static fn(PDO $w)=>mp_managed_customer_identity_create_client($w,2,'Other client','other-client','other@example.invalid',null)));
$pdo->exec('UPDATE managed_customer_outbox SET delivered_at=CURRENT_TIMESTAMP; UPDATE managed_customer_identity_outbox SET delivered_at=CURRENT_TIMESTAMP');
$foreign=array_replace($read,['target'=>['provider_slug'=>'separate-msp','customer_id'=>$other['customer_id'],'access'=>null]]);
$check('cross provider native refused',$refused(fn()=>$call($foreign),'not_permitted'));
$q=$pdo->prepare('INSERT INTO customer_subject_access VALUES(?,?,?,?,?,?,?,?,?,?)');
$q->execute([2,$other['client_id'],$other['customer_id'],str_repeat('b',32),1,'active','t1u8','8west','msp_tech','client_owner']);
$otherRead=array_replace($dread,['target'=>['provider_slug'=>'separate-msp','customer_id'=>$other['customer_id'],'access'=>['reference'=>str_repeat('b',32),'generation'=>1]]]);
$check('explicit second provider grant',$dcall($otherRead)['context']['identity_tenant_slug']==='other-client');
$check('external issuer mapping distinct from local/home IDs',$dcall($otherRead)['context']['provider_suite_tenant_id']===72);
foreach ([null,0,4294967296,'not-an-id'] as $invalidIssuer) {
    $pdo->prepare('UPDATE suite_managed_providers SET issuer_tenant_id=?')->execute([$invalidIssuer]);
    $check('invalid external issuer unavailable',$refused(fn()=>$dcall($otherRead),'customer_unavailable'));
}
$pdo->exec('UPDATE suite_managed_providers SET issuer_tenant_id=72');
$q=$pdo->prepare('UPDATE suite_managed_providers SET lease_until=?');$q->execute([gmdate('Y-m-d H:i:s',time()-1)]);
$check('expired lease refused',$refused(fn()=>$dcall($otherRead),'customer_unavailable'));$q->execute([gmdate('Y-m-d H:i:s',time()+300)]);
$pdo->exec("UPDATE tenants SET status='suspended' WHERE id=2");
$check('suspended provider',$refused(fn()=>$dcall($otherRead),'customer_unavailable'));
$pdo->exec("UPDATE tenants SET status='active' WHERE id=2; UPDATE users SET is_active=0 WHERE id=9");
$check('inactive provider owner',$refused(fn()=>$dcall($otherRead),'customer_unavailable'));$pdo->exec('UPDATE users SET is_active=1 WHERE id=9');
$pdo->exec('UPDATE managed_customer_identity_outbox SET delivered_at=NULL WHERE tenant_id=2 AND source_version=1');
$check('unproved creation refused',$refused(fn()=>$dcall($otherRead),'customer_unavailable'));$pdo->exec('UPDATE managed_customer_identity_outbox SET delivered_at=CURRENT_TIMESTAMP');
$q=$pdo->prepare('UPDATE managed_customer_identity_bindings SET identity_tenant_slug=? WHERE tenant_id=2');$q->execute(['changed-client']);
$check('immutable binding mismatch',$refused(fn()=>$dcall($otherRead),'projection_unavailable'));$q->execute(['other-client']);
$before=(int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox')->fetchColumn();
$pdo->exec("CREATE TRIGGER reject_company_audit BEFORE INSERT ON audit_log BEGIN SELECT RAISE(ABORT,'synthetic audit failure'); END");
$failed=array_replace($intent,['intent_id'=>mp_managed_customer_uuidv4(),'expected_version'=>4,'expected_name'=>'Delegated name','name'=>'Must roll back']);
$check('audit failure rolls back pair and name',$refused(fn()=>$call($failed),'audit_unavailable') && $call($read)['current']['name']==='Delegated name'
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox')->fetchColumn()===$before);$pdo->exec('DROP TRIGGER reject_company_audit');
foreach (['name'=>[], 'expected_version'=>'4','expected_status'=>'inactive','status'=>'active','report_email'=>'x@example.invalid'] as $key=>$value)
    $check('closed input '.$key,$refused(fn()=>$call(array_replace($failed,[$key=>$value])),'invalid_request'));
$check('duplicate keys',$refused(fn()=>mp_customer_metadata_decode('{"action":"read","action":"mutate"}'),'invalid_request'));
$check('body bound',$refused(fn()=>mp_customer_metadata_decode(str_repeat(' ',8193)),'invalid_request'));
for($v=4;$v<1023;$v++) tenant_scope(1,static fn()=>mp_active_tenant_write($pdo,1,static fn(PDO $w)=>
    mp_managed_customer_identity_update_metadata($w,1,$clientId,$v,'Delegated name','active','Delegated name','active',mp_managed_customer_uuidv4())));
$last=array_replace($failed,['expected_version'=>1023,'name'=>'Terminal name']);
$check('1023 advances1024',$call($last)['receipt']['source_version']===1024);
$check('1024 readable/recoverable',$call($read)['current']['source_version']===1024 && $call(array_replace($last,['action'=>'receipt']))['receipt']['source_version']===1024);
$check('beyond1024 refused',$refused(fn()=>$call(array_replace($last,['expected_version'=>1024])),'invalid_request'));
$check('contact fields unchanged',$pdo->query('SELECT weekly_report_email FROM managed_customer_identity_bindings WHERE tenant_id=1')->fetchColumn()==='reports@example.invalid');
// Overflow is a fixed refusal, never a truncated success that hides more memberships.
for($i=0;$i<49;$i++) {
    $extra=tenant_scope(1,static fn()=>mp_active_tenant_write($pdo,1,static fn(PDO $w)=>
        mp_managed_customer_identity_create_client($w,1,'Extra '.$i,'extra-'.$i,'extra@example.invalid',null)));
    $pdo->prepare('INSERT INTO customer_subject_access VALUES(?,?,?,?,?,?,?,?,?,?)')->execute(
        [1,$extra['client_id'],$extra['customer_id'],md5('synthetic-grant-'.$i),1,'active','t1u8','8west','msp_tech','client_admin']);
}
$pdo->exec('UPDATE managed_customer_outbox SET delivered_at=CURRENT_TIMESTAMP; UPDATE managed_customer_identity_outbox SET delivered_at=CURRENT_TIMESTAMP');
$check('more than50 current contexts never truncate',$refused(fn()=>$dcall(array_replace($list,['expected_subject'=>'t1u8'])),'discovery_unavailable'));
echo "suite client company: $passed checks passed\n";
