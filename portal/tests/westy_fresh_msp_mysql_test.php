<?php
/** Real signed fixed-host ID status + real policy/queue/delivery, no paid inference. */
declare(strict_types=1);
if(getenv('MILEPOST_REAL_TENANT_AI_TEST')!=='YES')exit(2);
define('WESTY_REAL_TENANT_AI_TEST',true);
define('WESTY_POLICY_TEST_BOOTSTRAP',true);
define('WESTY_LEGACY_INTAKE_FIXTURE',true);
require __DIR__.'/westy_alert_queue_mysql_test.php';
require $root.'/lib/westy_automatic_queue.php';
require_once __DIR__.'/sql_file.php';
function fresh_ai(array $state):void{
    $path='/fixture-state/state.json';$next=$path.'.next';
    if(file_put_contents($next,json_encode($state,JSON_THROW_ON_ERROR))===false||!rename($next,$path))throw new RuntimeException('Fixture state unavailable');
}
queue_reset();
$p->exec("UPDATE tenants SET slug='fresh-msp' WHERE id=1");
$p->exec('ALTER TABLE users ADD suite_subject VARCHAR(64)');
$p->exec("UPDATE users SET suite_subject='t17u1',westy_permission='ask' WHERE id=1");
$p->exec('ALTER TABLE clients ADD suite_customer_version INT UNSIGNED NOT NULL DEFAULT 1');
$p->exec('CREATE TABLE managed_customer_identity_bindings(tenant_id INT UNSIGNED,suite_customer_id CHAR(36),identity_tenant_slug VARCHAR(63))');
$p->prepare("INSERT INTO managed_customer_identity_bindings VALUES(1,?,'alpha')")->execute([$customer]);
foreach(['managed_customer_outbox','managed_customer_identity_outbox'] as $table){
    $p->exec('CREATE TABLE '.$table.'(tenant_id INT UNSIGNED,suite_customer_id CHAR(36),source_version INT UNSIGNED,status VARCHAR(16),delivered_at DATETIME)');
    $p->prepare('INSERT INTO '.$table." VALUES(1,?,1,'active',UTC_TIMESTAMP())")->execute([$customer]);
}
$providerSql=file_get_contents(__DIR__.'/../db/migrations/2026-09-23_managed_providers.sql');
if(!preg_match('/CREATE TABLE IF NOT EXISTS suite_managed_providers \([\s\S]*?ENGINE=InnoDB[^;]*;/',$providerSql,$definition))throw new RuntimeException('Provider schema missing');
$p->exec($definition[0]);
$p->exec("INSERT INTO suite_managed_providers VALUES(1,17,'fresh-msp',1,'t17u1',UTC_TIMESTAMP()+INTERVAL 5 MINUTE)");
$GLOBALS['CONFIG']['westy_workflow']['managed_providers_enabled']=true;
$GLOBALS['CONFIG']['westy_workflow']['tenant_slugs']=[];
$GLOBALS['CONFIG']['westy_workflow']['customer_ids']=[];
$GLOBALS['CONFIG']['westy_workflow']['agent_ids']=[];
$GLOBALS['CONFIG']['westy_workflow']['auto_start']=[];
mp_test_execute_sql_file($p,mp_test_migration('2026-10-04_westy_tenant_policies.sql'));
$p->exec("UPDATE alerts SET status='resolved' WHERE id<>100");
check((int)$p->query("SELECT COUNT(*) FROM automation_approval_decisions WHERE subject_type='assistant'")->fetchColumn()===0,'fresh MSP has no seeded assistant decision');
check(westy_policy_read($p)['revision']===0&&westy_permission_level($p,1)==='ask','fresh installed defaults preserve unaudited ask');
s1_fixture_sponsor($p); // Named synthetic administrator accepts through the settings POST seam.
$lock=diag_lock($p,'queue');check($lock!==null,'fresh fixture holds shared queue driver lock');
try{
    foreach(['unconfigured','skipped','disabled'] as $status){
        fresh_ai(['status'=>$status,'revision'=>0]);
        check(ai_provider_catalog()===[]&&!ai_enabled()&&!ai_provider_ready('anthropic'),
            'signed '.$status.' public catalog and readiness never use house credentials');
        check(westy_automatic_queue_start($p)===null&&westy_queue_active($p)===null,'signed '.$status.' setup cannot create automatic work');
    }
    fresh_ai(['status'=>'active','revision'=>1,'bad_signature'=>true]);
    check(westy_automatic_queue_start($p)===null,'invalid signed activation cannot create work');
    fresh_ai(['status'=>'active','revision'=>1]);
    $publicCatalog=ai_provider_catalog();
    $expectedCatalog=['openai'=>['label'=>'OpenAI','default_model'=>'gpt-6-luna',
        'models'=>[['id'=>'gpt-6-luna','label'=>'gpt-6-luna','efforts'=>['low']]]]];
    check($publicCatalog===$expectedCatalog,'signed external catalog offers only the centrally selected model and effort');
    $selected=ai_resolve_selection(['provider'=>'xai','model'=>'grok-4','effort'=>'high']);
    check($selected===['provider'=>'openai','model'=>'gpt-6-luna','effort'=>'low',
        '_tenant_ai_revision'=>1,'_tenant_ai_status'=>'active'],'external public selection ignores forged browser provider and effort');
    check(ai_enabled()&&ai_provider_ready('openai')&&!ai_provider_ready('anthropic')&&!ai_provider_ready('xai'),
        'external public readiness admits only its signed provider');
    $catalogSafe=static function(array $catalog):bool{
        $wire=json_encode($catalog,JSON_THROW_ON_ERROR);
        return !str_contains($wire,'api_key')&&!str_contains($wire,'PUBLIC_CATALOG_PRIVATE_CANARY');
    };
    $privateCanary='PUBLIC_CATALOG_PRIVATE_CANARY';
    check($catalogSafe($publicCatalog)&&!$catalogSafe($publicCatalog+['api_key'=>$privateCanary])
        &&!$catalogSafe(['openai'=>['label'=>'PUBLIC_CATALOG_PRIVATE_CANARY']]),
        'public catalog privacy proof rejects synthetic credentials and nested secret material');
    $p->exec('RENAME TABLE automation_approval_decisions TO fixture_hidden_decisions');
    try{
        check(ai_assistant_approval_state()['state']===MP_APPROVAL_STORAGE,'failed decision storage read never becomes empty-history activation');
        check(denied(static fn()=>westy_automatic_queue_start(db()))&&westy_queue_active($p)===null,'unavailable approval storage refuses actual automatic intake');
    }finally{$p->exec('RENAME TABLE fixture_hidden_decisions TO automation_approval_decisions');}
    $activation=ai_assistant_approval_state();
    check($activation['state']===MP_APPROVAL_APPROVED&&$activation['source']==='tenant_ai_activation'&&$activation['ai_revision']===1,'actual TLS signed own-MSP activation supplies the effective basic approval');
    check(westy_workflow_allowed(westy_workflow_alert($p,100),$p),'fresh current external provider and customer binding replaces pilot arrays');
    $queue=westy_automatic_queue_start($p);
    check($queue!==null&&westy_queue_is_automatic($p,$queue['id']),'fresh MSP enters automatic intake without legacy assistant approval or pilot lists');
    westy_queue_tick($p);$item=queue_item($queue);$sid=(int)$item['session_id'];
    check($item['status']==='active'&&$sid>0,'fresh intake creates its real diagnostic session and workflow');
    $script=westy_workflow_checks()['storage'];
    $probe=westy_diag_probe_add($p,$sid,1,'Synthetic reviewed check','Read-only disk facts',$script,'read_only','auto');
    $job=mp_active_tenant_write($p,1,static function()use($p,$sid,$script,$probe):int{
        $job=mp_job_insert($p,3,1,'powershell',$script,['execution'=>['kind'=>'westy','subject_id'=>(int)$probe['id'],'session_id'=>$sid,'probe_id'=>(int)$probe['id']]]);
        westy_diag_probe_attach_job($p,(int)$probe['id'],$job);return $job;
    });
    $p->beginTransaction();check(repair_execution_claim($p,$job,3),'fresh MSP passes actual fixed-probe delivery with current signed activation');$p->rollBack();
    check((int)$p->query("SELECT COUNT(*) FROM automation_approval_decisions WHERE subject_type='assistant'")->fetchColumn()===0,'intake and delivery fabricate no assistant approval rows');
    fresh_ai(['status'=>'disabled','revision'=>2]);
    $p->beginTransaction();check(!repair_execution_claim($p,$job,3),'signed disable after reservation refuses real delivery');$p->rollBack();
    fresh_ai(['status'=>'active','revision'=>3]);
    $fp=ai_assistant_approval_state()['fingerprint'];
    $p->prepare("INSERT INTO automation_approval_decisions(tenant_id,subject_type,subject_id,fingerprint,decision) VALUES(1,'assistant',1,?,'rejected')")->execute([$fp]);
    $p->beginTransaction();check(!repair_execution_claim($p,$job,3),'explicit assistant rejection defeats enabled defaults at delivery');$p->rollBack();
    $p->prepare("INSERT INTO automation_approval_decisions(tenant_id,subject_type,subject_id,fingerprint,decision) VALUES(1,'assistant',1,?,'approved')")->execute([$fp]);
    fresh_ai(['status'=>'active','revision'=>4,'credential_version'=>2]);
    $rotated=ai_assistant_approval_state();
    check($rotated['state']===MP_APPROVAL_APPROVED&&$rotated['fingerprint']===$fp,'signed key-only rotation preserves explicit review for the same provider model and effort');
    $p->beginTransaction();check(repair_execution_claim($p,$job,3),'current key-only rotation permits the reviewed fixed probe at actual delivery');$p->rollBack();
    foreach([
        ['status'=>'active','revision'=>5,'model'=>'gpt-6-astra'],
        ['status'=>'active','revision'=>6,'provider'=>'anthropic','model'=>'claude-sonnet-5-5'],
    ] as $changed){
        fresh_ai($changed);
        $activation=ai_assistant_approval_state();
        check($activation['state']===MP_APPROVAL_APPROVED&&$activation['source']==='tenant_ai_activation'&&$activation['ai_revision']===$changed['revision'],'explicit signed provider or model activation carries forward only the same approved behavior');
        $p->beginTransaction();check(repair_execution_claim($p,$job,3),'current model activation permits the still-approved fixed probe at actual delivery');$p->rollBack();
    }
    fresh_ai(['status'=>'active','revision'=>7,'effort'=>'medium']);
    check(ai_assistant_approval_state()['state']===MP_APPROVAL_APPROVED,'explicit signed effort activation carries forward approved behavior');
    $p->beginTransaction();check(repair_execution_claim($p,$job,3),'signed effort activation permits the still-approved fixed probe at actual delivery');$p->rollBack();
    check((int)$p->query("SELECT COUNT(*) FROM automation_approval_decisions WHERE subject_type='assistant'")->fetchColumn()===2,'model and effort activation fabricate no decision rows');
    $append=static function(string $fingerprint,string $decision)use($p):void{
        $p->prepare("INSERT INTO automation_approval_decisions(tenant_id,subject_type,subject_id,fingerprint,decision) VALUES(1,'assistant',1,?,?)")->execute([$fingerprint,$decision]);
    };
    $append($fp,'rejected');
    check(ai_assistant_approval_state()['state']!==MP_APPROVAL_APPROVED,'newest historical rejection is never superseded by model activation');
    $p->beginTransaction();check(!repair_execution_claim($p,$job,3),'historical rejection still refuses actual delivery');$p->rollBack();
    $current=ai_assistant_material();
    $unknown=array_replace($current,['model'=>'unknown-custom-model']);
    $append(ai_assistant_fingerprint($unknown),'approved');
    check(ai_assistant_approval_state()['state']!==MP_APPROVAL_APPROVED,'unknown prior custom model cannot inherit approval');
    $p->beginTransaction();check(!repair_execution_claim($p,$job,3),'unknown provenance refuses actual delivery');$p->rollBack();
    foreach(['system_prompt','diag_prompt','script_types'] as $field){
        $prior=array_replace($current,['model'=>'gpt-6-astra']);
        if($field==='script_types')$prior[$field][]='unknown-prior-script-type';else $prior[$field].=' Different approved behavior.';
        $append(ai_assistant_fingerprint($prior),'approved');
        check(ai_assistant_approval_state()['state']!==MP_APPROVAL_APPROVED,'changed '.$field.' cannot inherit model-only activation');
        $p->beginTransaction();check(!repair_execution_claim($p,$job,3),'changed '.$field.' refuses actual delivery');$p->rollBack();
    }
    foreach([
        [['id'=>0,'fingerprint'=>$fp,'decision'=>'approved']],
        [['id'=>1,'fingerprint'=>'malformed','decision'=>'approved']],
        [['id'=>1,'fingerprint'=>$fp,'decision'=>'unknown']],
        [['id'=>1,'fingerprint'=>$fp,'decision'=>'approved'],['id'=>1,'fingerprint'=>$fp,'decision'=>'approved']],
    ] as $malformed)check(!ai_assistant_prior_approval_same_behavior($malformed,$current),'malformed or ambiguous history never establishes activation provenance');
    $legacy=array_replace($current,['provider'=>'anthropic','model'=>'claude-opus-4-8']);unset($legacy['tenant_ai_effort']);
    $append(ai_assistant_fingerprint($legacy),'approved');
    check(ai_assistant_approval_state()['state']===MP_APPROVAL_APPROVED,'exact known legacy fingerprint can transition to explicitly activated tenant AI');
    $p->beginTransaction();check(repair_execution_claim($p,$job,3),'known legacy transition permits the still-approved fixed probe');$p->rollBack();
    foreach(['skipped','disabled','unavailable','internal_legacy'] as $status){
        fresh_ai(['status'=>$status,'revision'=>8]);
        check(ai_assistant_approval_state()['state']!==MP_APPROVAL_APPROVED,'a stale positive review never derives approval from '.$status);
    }
}finally{diag_unlock($p,$lock);}
echo "$pass fresh signed MSP activation, intake and delivery checks passed\n";
