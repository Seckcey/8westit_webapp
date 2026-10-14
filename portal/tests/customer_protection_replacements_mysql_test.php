<?php
/** Real MySQL original-unit replacement relationships: the protected applier, canonical intents and an independent connection. */
declare(strict_types=1);
define('WESTY_QUEUE_TEST_BOOTSTRAP',true);
require __DIR__.'/repair_execution_mysql_test.php';
$p->exec("UPDATE tenants SET slug='8west' WHERE id=1");
$p->exec("ALTER TABLE clients ADD name VARCHAR(128) DEFAULT 'Synthetic business',ADD notes TEXT");
$p->exec('ALTER TABLE agents ADD agent_uid CHAR(36),ADD hostname VARCHAR(128) DEFAULT "Synthetic computer",ADD display_name VARCHAR(128) DEFAULT "",ADD enrolled_at DATETIME NULL');
$p->exec('CREATE TABLE managed_customer_identity_bindings (tenant_id INT UNSIGNED,suite_customer_id CHAR(36),identity_tenant_slug VARCHAR(63))');
$p->prepare('INSERT INTO managed_customer_identity_bindings VALUES(1,?,?)')->execute([$customer,'alpha']);
$p->exec(file_get_contents(__DIR__.'/../db/migrations/2026-10-02_westy_alert_queue.sql'));
$p->exec(file_get_contents(__DIR__.'/../db/migrations/2026-09-11_bitdefender_deployments.sql'));
require_once __DIR__.'/../../tools/deploy/customer_protection_replacements_migration_contract.php';
cso_apply_statements($p,$schema,cso_split_statements(cso_exec_section(file_get_contents(__DIR__.'/../db/migrations/2026-10-03_customer_security_orders.sql'))));
$p->exec(file_get_contents(__DIR__.'/../db/migrations/2026-09-14_bitdefender_customer_deployments.sql'));
cbpm_apply_statements($p,$schema,cso_split_statements(cso_exec_section(file_get_contents(__DIR__.'/../db/migrations/2026-10-15_customer_benefit_protection.sql'))));
$cprMigration=file_get_contents(__DIR__.'/../db/migrations/2026-10-19_customer_protection_replacements.sql');
$cprStatements=cso_split_statements(cso_exec_section($cprMigration));
// The catalog is hand-predicted; this mode measures the actual MySQL 8.0.46 objects for the owner (A110/A113).
if(getenv('MILEPOST_TEST_EXPORT_REPLACEMENT_CATALOG')==='YES') {
    foreach($cprStatements as $statement)$p->exec($statement);
    $catalog=['tables'=>[],'triggers'=>cprm_trigger_signature($p,$schema)];
    foreach(MP_CPRM_TABLES as $table)$catalog['tables'][$table]=cso_table_signature($p,$schema,$table);
    file_put_contents('/tmp/customer_protection_replacements_migration_catalog.json',str_replace($schema,'@schema@',json_encode($catalog,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR))."\n");
    exit(0);
}

// 1. The protected migration: exact bytes, pristine S0, partial-DDL refusal, advisory lock, S2, drift.
check(cprm_payload_errors($cprMigration,true)===[],'protected replacement SQL has its exact bytes and shape');
check(cprm_migration_snapshot($p,$schema)['recovery_state']==='S0','pristine replacement schema admitted on the exact benefit ledger');
$p->exec($cprStatements[2]);
check(cprm_migration_snapshot($p,$schema)['recovery_state']==='DRIFT' && denied(fn()=>cprm_apply_statements($p,$schema,$cprStatements)),
    'partial replacement DDL refuses automatic resume');
$p->exec('DROP TABLE customer_protection_replacements');
check(cprm_migration_lock($p) && !cprm_migration_lock($other),'the replacement migration advisory lock serializes appliers');
cprm_migration_unlock($p);
$applied=cprm_apply_statements($p,$schema,$cprStatements);
check($applied['post']['schema_ok'] && $applied['post']['row_count']===0,'the actual protected applier installs both exact empty objects and five guards');
check(denied(fn()=>cprm_apply_statements($p,$schema,$cprStatements)),'unreceipted replacement S2 cannot silently replay');
$retained=null;foreach($cprStatements as $statement)if(str_starts_with($statement,'CREATE TRIGGER cpr_retained '))$retained=$statement;
$p->exec('DROP TRIGGER cpr_retained');
$p->exec(str_replace("SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Original-unit replacement relationships are retained'",'SET @cpr_weakened=1',$retained));
check(cprm_migration_snapshot($p,$schema)['recovery_state']==='DRIFT','a same-name weakened retention guard is drift');
$p->exec('DROP TRIGGER cpr_retained');$p->exec($retained);
$p->exec('CREATE TRIGGER cpr_test_extra BEFORE INSERT ON customer_protection_replacement_events FOR EACH ROW SET @cpr_extra=1');
check(cprm_migration_snapshot($p,$schema)['recovery_state']==='DRIFT','an extra guard on the history is drift');
$p->exec('DROP TRIGGER cpr_test_extra');
check(cprm_migration_snapshot($p,$schema)['schema_ok'],'exact replacement schema restored in the disposable fixture');
check(in_array('customer_protection_replacements',tenant_scoped_tables(),true) && in_array('customer_protection_replacement_events',tenant_scoped_tables(),true)
    && denied(fn()=>tenant_query($p,'SELECT COUNT(*) FROM customer_protection_replacements',[])),
    'both replacement tables are tenant scoped and an unscoped read is refused at the seam');

// 2. Canonical fixtures: the actual owner request, selected intent, physical binding and the Gateway's typed start.
require_once $root.'/lib/bitdefender_deploy_store.php';
$GLOBALS['CONFIG']['customer_protection']=['enabled'=>true,'bridge_key'=>str_repeat('ab',32),
    'gateway'=>['origin'=>'https://gateway.example.test','key_id'=>'milepost-customer-allocations','secret'=>str_repeat('k',40)]];
$benefitCustomer=['binding'=>['tenant'=>'8west','customer_id'=>$customer,'company_ref'=>'cmp_'.str_repeat('a',32),'mapping_revision'=>1],'client_id'=>1];
$s=['tenant_id'=>1,'client_id'=>1,'provider_slug'=>'8west','customer_id'=>$customer,'identity_tenant_slug'=>'alpha',
    'subject'=>'t10u12','session_version'=>'1.1','role'=>'client_owner'];
$authorized=static function(array $principal):void {}; // The suite revocation feed is exercised by the orders suite.
$package=bd_customer_package(['package_ref'=>'pkg_'.str_repeat('b',32),'name'=>'8 West protection','description'=>'Synthetic package',
    'platform'=>'windows','modules'=>['antimalware'=>'enabled','edr_sensor'=>'disabled','advanced_threat_control'=>'disabled',
        'advanced_anti_exploit'=>'disabled','network_attack_defense'=>'disabled','firewall'=>'disabled','content_control'=>'disabled',
        'device_control'=>'disabled'],'removes_competitors'=>'unknown','warnings'=>[],'observed_at'=>gmdate('c'),'facts_hash'=>str_repeat('c',64)]);
check($package!==null,'the synthetic reviewed package is a valid customer package');
$replacementDevice=static function()use($p,$s):array {
    static $next=3;$id=$next++;
    $p->prepare("INSERT INTO agents (id,tenant_id,client_id,agent_uid,os_name,capabilities_json,agent_version,last_seen_at,presence,enrolled_at)
        VALUES(?,1,1,?,'Windows 11','[\"bitdefender_install\"]','1.25.2',UTC_TIMESTAMP(),'online',UTC_TIMESTAMP())")
        ->execute([$id,sprintf('11111111-1111-4111-8111-%012d',$id)]);
    $agent=$p->query('SELECT * FROM agents WHERE id='.$id)->fetch(PDO::FETCH_ASSOC);
    $p->beginTransaction();
    try { mp_cbp_record_owner_request($p,$s,$agent,'new_computer',null,bin2hex(random_bytes(16)),time());$p->commit(); }
    catch(Throwable $e){ if($p->inTransaction())$p->rollBack();throw $e; }
    return $agent;
};
$review=static fn(int $for=900):array=>['expires'=>time()+$for,'idempotency_key'=>'bdc-'.bin2hex(random_bytes(16)),'correlation_id'=>mp_security_gateway_intent_id('corr')];
$context=static fn(array $agent):array=>mp_cbp_context($p,$agent,$benefitCustomer,$authorized);
$intentRow=static fn(string $id):array=>$p->query('SELECT * FROM customer_benefit_protection_intents WHERE intent_id='.$p->quote($id))->fetch(PDO::FETCH_ASSOC);
// One started ORIGINAL unit: the canonical intent and the Gateway's typed start under its committing lease.
$originalUnit=static function()use($p,$replacementDevice,$context,$benefitCustomer,$package,$review,$intentRow,$customer):array {
    $agent=$replacementDevice();
    $intent=mp_cbp_record_intent($p,$context($agent),$agent,['id'=>1],$benefitCustomer,$package,$review(),time());
    $start=json_encode(['version'=>1,'action'=>'start','tenant_key'=>'8west','customer_id'=>$customer,'allocation_request_key'=>$intent['allocation_request_key'],
        'allocation_id'=>bin2hex(random_bytes(16)),'protection_resource_id'=>bin2hex(random_bytes(16)),'device_identity_sha256'=>$intent['device_identity_sha256'],
        'request_sha256'=>$intent['request_sha256'],'allocation_revision'=>'2','lease_expires_at'=>time()+120,'intent_revision'=>(string)$intent['intent_revision']],
        JSON_UNESCAPED_SLASHES);
    mp_cbp_bridge_dispatch($p,mp_cbp_bridge_request($start),time(),true);
    return [$agent,$intentRow((string)$intent['intent_id'])];
};
// [relationships, history rows, deployments of the agent, jobs of the agent]
$effects=static function(array $agent)use($p):array {
    $id=(int)$agent['id'];
    return [(int)$p->query('SELECT COUNT(*) FROM customer_protection_replacements')->fetchColumn(),
        (int)$p->query('SELECT COUNT(*) FROM customer_protection_replacement_events')->fetchColumn(),
        (int)$p->query("SELECT COUNT(*) FROM bitdefender_deployments WHERE agent_id=$id")->fetchColumn(),
        (int)$p->query("SELECT COUNT(*) FROM jobs WHERE agent_id=$id")->fetchColumn()];
};

[$oldAgent,$original]=$originalUnit();
check($original['disposition']==='job_created' && $original['allocation_id']!==null && $original['deployment_id']!==null,
    'the ORIGINAL unit was started by the Gateway\'s typed start on its own computer');
$originalRevision=(string)$original['intent_revision'];

// 3. The positive replacement: ONE relationship and ONE job for the ORIGINAL unit, no Gateway call or new unit.
$newAgent=$replacementDevice();$newReview=$review();
check($effects($newAgent)===[0,0,0,0],'nothing exists for the replacement computer before its reviewed INSTALL');
[$level,$message,$newIntentId]=mp_cpr_handle_request($p,$context($newAgent),$newAgent,['id'=>1],$benefitCustomer,$package,$newReview,(string)$oldAgent['id']);
$new=$intentRow((string)$newIntentId);
$relationship=$p->query('SELECT * FROM customer_protection_replacements')->fetch(PDO::FETCH_ASSOC);
check($level==='ok' && $effects($newAgent)===[1,1,1,1],'one relationship, its history row and one canonical job for the replacement computer: '.$message);
check($new['disposition']==='job_created' && $new['allocation_id']===$original['allocation_id'] && $new['protection_resource_id']===$original['protection_resource_id']
    && $new['gateway_outcome']==='pending' && $new['physical_binding_id']!==$original['physical_binding_id'],
    'the NEW intent carries the ORIGINAL allocation and resource on its own physical binding, never a new unit or Gateway outcome');
check($relationship['original_intent_id']===$original['intent_id'] && $relationship['new_intent_id']===$new['intent_id']
    && $relationship['original_request_key']===$original['allocation_request_key'] && (int)$relationship['old_deployment_id']===(int)$original['deployment_id']
    && $relationship['new_device_identity_sha256']===$new['device_identity_sha256'] && $relationship['requester_role']==='admin'
    && $relationship['confirmation_receipt_ref']===$newReview['idempotency_key'] && (int)$relationship['relationship_revision']===1,
    'the relationship binds the stored original and new facts and the actual requester and review');
check((string)$intentRow((string)$original['intent_id'])['intent_revision']===$originalRevision && $effects($oldAgent)[2]===1,
    'the ORIGINAL intent and its one job are unchanged');
[$level]=mp_cpr_handle_request($p,$context($newAgent),$newAgent,['id'=>1],$benefitCustomer,$package,$newReview,(string)$oldAgent['id']);
check($level==='ok' && $effects($newAgent)===[1,1,1,1],'the same review replays: no second relationship or job');

// 4. replacement-read: closed, read-only, by the original key and the new binding digest.
$read=static fn(string $device):string=>json_encode(['version'=>1,'action'=>'replacement-read','tenant_key'=>'8west','customer_id'=>$customer,
    'allocation_request_key'=>$original['allocation_request_key'],'new_device_identity_sha256'=>$device],JSON_UNESCAPED_SLASHES);
$events=(int)$p->query('SELECT COUNT(*) FROM customer_benefit_protection_events')->fetchColumn();
$projection=mp_cbp_bridge_dispatch($p,mp_cbp_bridge_request($read($new['device_identity_sha256'])),time(),false);
check(array_keys($projection)===['replacement_id','replacement_request_key','relationship_revision','identity_tenant','member_subject','company_ref',
    'mapping_revision','original','replacement','created_at'] && $projection['relationship_revision']==='1'
    && $projection['original']['intent_id']===$original['intent_id'] && $projection['replacement']['intent_id']===$new['intent_id']
    && $projection['replacement']['allocation_id']===$original['allocation_id'] && $projection['original']['deployment']!==null,
    'replacement-read returns the closed relationship with both closed intent projections, admission off');
check((int)$p->query('SELECT COUNT(*) FROM customer_benefit_protection_events')->fetchColumn()===$events && $effects($newAgent)===[1,1,1,1],
    'replacement-read writes nothing');
check(denied(fn()=>mp_cbp_bridge_dispatch($p,mp_cbp_bridge_request($read(str_repeat('9',64))),time(),true)),
    'another new computer has no relationship: definitive not found');

// 5. Every missing or conflicting fact: refused with ZERO relationship, job or start.
$third=$replacementDevice();
[$level]=mp_cpr_handle_request($p,$context($third),$third,['id'=>1],$benefitCustomer,$package,$review(),(string)$oldAgent['id']);
check($level==='err' && $effects($third)===[1,1,0,0],'the original unit already has its replacement: a second one is refused');
[$level]=mp_cpr_handle_request($p,$context($third),$third,['id'=>1],$benefitCustomer,$package,$review(),(string)$newAgent['id']);
check($level==='err' && $effects($third)===[1,1,0,0],'a replacement\'s own intent is never replaced again in this slice');
[$level]=mp_cpr_handle_request($p,$context($third),$third,['id'=>1],$benefitCustomer,$package,$review(),(string)$third['id']);
check($level==='err' && $effects($third)===[1,1,0,0],'a computer cannot replace itself');
$unstarted=$replacementDevice();
mp_cbp_record_intent($p,$context($unstarted),$unstarted,['id'=>1],$benefitCustomer,$package,$review(),time());
[$level]=mp_cpr_handle_request($p,$context($third),$third,['id'=>1],$benefitCustomer,$package,$review(),(string)$unstarted['id']);
check($level==='err' && $effects($third)===[1,1,0,0],'a computer without a started original unit has nothing to move');
foreach(['0','-1','abc',' 5',(string)PHP_INT_MAX,7] as $bad) {
    [$level]=mp_cpr_handle_request($p,$context($third),$third,['id'=>1],$benefitCustomer,$package,$review(),$bad);
    check($level==='err' && $effects($third)===[1,1,0,0],'a malformed replaced computer is refused: '.var_export($bad,true));
}
[$oldAgent2,$original2]=$originalUnit();
$p->exec('UPDATE users SET is_active=0 WHERE id=1');
[$level]=mp_cpr_handle_request($p,$context($third),$third,['id'=>1],$benefitCustomer,$package,$review(),(string)$oldAgent2['id']);
$p->exec('UPDATE users SET is_active=1 WHERE id=1');
check($level==='err' && $effects($third)===[1,1,0,0],'a requester who is no longer an active admin or tech creates nothing');
[$level]=mp_cpr_handle_request($p,$context($third),$third,['id'=>1],$benefitCustomer,$package,$review(1),(string)$oldAgent2['id']);
check($level==='err' && $effects($third)===[1,1,0,0],'a review that ends before the job rolls the relationship back with it');

// 6. An independent connection: the ORIGINAL unit held by another writer fails closed; retained rows cannot change.
$other->beginTransaction();
$other->prepare('SELECT intent_id FROM customer_benefit_protection_intents WHERE tenant_id=1 AND intent_id=? FOR UPDATE')->execute([$original2['intent_id']]);
$p->exec('SET innodb_lock_wait_timeout=1');
[$level]=mp_cpr_handle_request($p,$context($third),$third,['id'=>1],$benefitCustomer,$package,$review(),(string)$oldAgent2['id']);
$p->exec('SET innodb_lock_wait_timeout=50');
$other->rollBack();
check($level==='err' && $effects($third)===[1,1,0,0],'while another connection holds the original unit the replacement waits and writes nothing');
[$level]=mp_cpr_handle_request($p,$context($third),$third,['id'=>1],$benefitCustomer,$package,$review(),(string)$oldAgent2['id']);
check($level==='ok' && $effects($third)===[2,2,1,1],'after the holder releases it, exactly one relationship and job are created');
$second=$p->query("SELECT * FROM customer_protection_replacements WHERE original_intent_id=".$p->quote($original2['intent_id']))->fetch(PDO::FETCH_ASSOC);
$copy=static fn(string $newIntent,string $device):string=>"INSERT INTO customer_protection_replacements
    (replacement_id,tenant_id,tenant_key,client_id,customer_id,identity_tenant,member_subject,replacement_request_key,original_intent_id,original_request_key,
     original_allocation_id,original_protection_resource_id,old_physical_binding_id,old_physical_binding_revision,old_device_identity_sha256,old_agent_id,
     old_deployment_id,new_intent_id,new_physical_binding_id,new_physical_binding_revision,new_device_identity_sha256,new_agent_id,company_ref,mapping_revision,
     package_ref,package_facts_hash,confirmation_receipt_ref,requested_by,requester_role,scope_sha256,relationship_revision,created_at)
    SELECT '".bin2hex(random_bytes(16))."',tenant_id,tenant_key,client_id,customer_id,identity_tenant,member_subject,'".bin2hex(random_bytes(16))."',
     original_intent_id,original_request_key,original_allocation_id,original_protection_resource_id,old_physical_binding_id,old_physical_binding_revision,
     old_device_identity_sha256,old_agent_id,old_deployment_id,".$other->quote($newIntent).",new_physical_binding_id,new_physical_binding_revision,
     ".$other->quote($device).",new_agent_id,company_ref,mapping_revision,package_ref,package_facts_hash,confirmation_receipt_ref,requested_by,requester_role,
     scope_sha256,relationship_revision,created_at FROM customer_protection_replacements WHERE replacement_id=".$other->quote($second['replacement_id']);
$unstartedIntent=$p->query('SELECT intent_id,device_identity_sha256 FROM customer_benefit_protection_intents WHERE agent_id='.(int)$unstarted['id'])->fetch(PDO::FETCH_ASSOC);
check(denied(fn()=>$other->exec($copy($unstartedIntent['intent_id'],$unstartedIntent['device_identity_sha256']))),
    'another connection cannot add a second relationship for the same original unit');
foreach(['UPDATE customer_protection_replacements SET requested_by=2','DELETE FROM customer_protection_replacements',
    'UPDATE customer_protection_replacement_events SET relationship_revision=2','DELETE FROM customer_protection_replacement_events'] as $statement) {
    check(denied(fn()=>$other->exec($statement)),'retained relationship facts cannot change: '.$statement);
}
check($effects($third)===[2,2,1,1] && $effects($oldAgent2)[2]===1,'ONE relationship per original unit and its history are retained');
unset($GLOBALS['CONFIG']['customer_protection']);
echo "PASS customer protection replacements MySQL: $pass assertions\n";
