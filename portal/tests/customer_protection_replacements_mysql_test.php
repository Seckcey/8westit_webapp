<?php
/** Real MySQL original-unit replacement relationships (legacy history): the protected applier, retained rows, their read-back and an independent connection. */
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
// A retained relationship exactly as the removed immediate path once wrote it (history, never a new write path).
$legacy=static fn(string $original,string $new)=>$p->prepare("INSERT INTO customer_protection_replacements (replacement_id,tenant_id,tenant_key,client_id,customer_id,
    identity_tenant,member_subject,replacement_request_key,original_intent_id,original_request_key,original_allocation_id,original_protection_resource_id,
    old_physical_binding_id,old_physical_binding_revision,old_device_identity_sha256,old_agent_id,old_deployment_id,new_intent_id,new_physical_binding_id,
    new_physical_binding_revision,new_device_identity_sha256,new_agent_id,company_ref,mapping_revision,package_ref,package_facts_hash,confirmation_receipt_ref,
    requested_by,requester_role,scope_sha256,relationship_revision,created_at)
    SELECT ?,o.tenant_id,'8west',o.client_id,o.customer_id,o.identity_tenant,o.member_subject,?,o.intent_id,o.allocation_request_key,o.allocation_id,
    o.protection_resource_id,o.physical_binding_id,o.physical_binding_revision,o.device_identity_sha256,o.agent_id,o.deployment_id,n.intent_id,
    n.physical_binding_id,n.physical_binding_revision,n.device_identity_sha256,n.agent_id,o.company_ref,1,n.package_ref,n.package_facts_hash,
    n.confirmation_receipt_ref,1,'admin',?,1,UTC_TIMESTAMP() FROM customer_benefit_protection_intents o JOIN customer_benefit_protection_intents n
    ON n.intent_id=? WHERE o.intent_id=?")->execute([bin2hex(random_bytes(16)),bin2hex(random_bytes(16)),hash('sha256',$original.$new),$new,$original]);

// 3. The immediate path is gone: no relationship or job is recorded by this library any more.
check(!function_exists('mp_cpr_record') && !function_exists('mp_cpr_handle_request') && !function_exists('mp_cpr_original_intent'),
    'the legacy immediate path (relationship and job together, without a current check of the old computer) no longer exists');
check(str_contains(mp_cpr_reason_text('replacement_requires_preparation'),'Nothing was sent'),'a direct replacement request is refused with a plain explanation');

// 4. replacement-read: a retained relationship reads back closed and read-only, by the original key and the new binding digest.
[$oldAgent,$original]=$originalUnit();
$newAgent=$replacementDevice();
$new=mp_cbp_record_intent($p,$context($newAgent),$newAgent,['id'=>1],$benefitCustomer,$package,$review(),time());
$legacy((string)$original['intent_id'],(string)$new['intent_id']);
check((int)$p->query('SELECT COUNT(*) FROM customer_protection_replacement_events')->fetchColumn()===1,'the retained relationship has its trigger-written history row');
$read=static fn(string $device):string=>json_encode(['version'=>1,'action'=>'replacement-read','tenant_key'=>'8west','customer_id'=>$customer,
    'allocation_request_key'=>$original['allocation_request_key'],'new_device_identity_sha256'=>$device],JSON_UNESCAPED_SLASHES);
$events=(int)$p->query('SELECT COUNT(*) FROM customer_benefit_protection_events')->fetchColumn();
$projection=mp_cbp_bridge_dispatch($p,mp_cbp_bridge_request($read($new['device_identity_sha256'])),time(),false);
check(array_keys($projection)===['replacement_id','replacement_request_key','relationship_revision','identity_tenant','member_subject','company_ref',
    'mapping_revision','original','replacement','created_at'] && $projection['relationship_revision']==='1'
    && $projection['original']['intent_id']===$original['intent_id'] && $projection['replacement']['intent_id']===$new['intent_id']
    && $projection['original']['deployment']!==null && $projection['replacement']['disposition']==='recorded',
    'replacement-read returns the closed relationship with both closed intent projections, admission off');
check((int)$p->query('SELECT COUNT(*) FROM customer_benefit_protection_events')->fetchColumn()===$events
    && (int)$p->query('SELECT COUNT(*) FROM jobs WHERE agent_id='.(int)$newAgent['id'])->fetchColumn()===0,'replacement-read writes nothing and creates no job');
check(denied(fn()=>mp_cbp_bridge_dispatch($p,mp_cbp_bridge_request($read(str_repeat('9',64))),time(),true)),
    'another new computer has no relationship: definitive not found');

// 5. An independent connection: one relationship per original intent; retained rows cannot change.
$third=$replacementDevice();
$thirdIntent=mp_cbp_record_intent($p,$context($third),$third,['id'=>1],$benefitCustomer,$package,$review(),time());
check(denied(fn()=>$legacy((string)$original['intent_id'],(string)$thirdIntent['intent_id'])),'a second relationship for the same original intent is refused');
foreach(['UPDATE customer_protection_replacements SET requested_by=2','DELETE FROM customer_protection_replacements',
    'UPDATE customer_protection_replacement_events SET relationship_revision=2','DELETE FROM customer_protection_replacement_events'] as $statement) {
    check(denied(fn()=>$other->exec($statement)),'retained relationship facts cannot change: '.$statement);
}
check((int)$p->query('SELECT COUNT(*) FROM customer_protection_replacements')->fetchColumn()===1
    && (int)$p->query('SELECT COUNT(*) FROM jobs WHERE agent_id='.(int)$oldAgent['id'])->fetchColumn()===1,
    'ONE relationship per original unit and its history are retained; the original job is unchanged');
unset($GLOBALS['CONFIG']['customer_protection']);
echo "PASS customer protection replacements MySQL: $pass assertions\n";
