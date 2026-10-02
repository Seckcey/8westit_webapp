<?php
/** Real MySQL automatic signup and provenance-only delivery. No real network/recipient. */
declare(strict_types=1);
$dsn=getenv('CUSTOMER_SIGNUP_TEST_DSN');
if (!$dsn) { echo "Milepost signup db skipped: CUSTOMER_SIGNUP_TEST_DSN unset\n";exit; }
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false,PDO::MYSQL_ATTR_INIT_COMMAND=>"SET time_zone='+00:00'"];
$root=new PDO($dsn,getenv('CUSTOMER_SIGNUP_TEST_USER')?:'root',getenv('CUSTOMER_SIGNUP_TEST_PASS')?:'root',$options);
$schema=$root->query('SELECT DATABASE()')->fetchColumn();
if (!is_string($schema) || preg_match('/\Asignup_test[a-z0-9_]*\z/D',$schema)!==1) throw new RuntimeException('Disposable signup database required.');
$root->exec("CREATE TABLE tenants(id INT UNSIGNED PRIMARY KEY,slug VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL UNIQUE,name VARCHAR(128) NOT NULL,status ENUM('active','suspended','closed') NOT NULL DEFAULT 'active') ENGINE=InnoDB");
$root->exec("CREATE TABLE clients(id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,tenant_id INT UNSIGNED NOT NULL,name VARCHAR(128) NOT NULL,notes TEXT NULL,UNIQUE KEY uq_clients_tenant_name(tenant_id,name),CONSTRAINT fk_clients_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id) ON DELETE RESTRICT) ENGINE=InnoDB");
$root->exec("CREATE TABLE agents(id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,client_id INT UNSIGNED NULL,FOREIGN KEY(client_id) REFERENCES clients(id)) ENGINE=InnoDB");
$root->exec("CREATE TABLE enrollment_keys(id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,client_id INT UNSIGNED NULL,is_active TINYINT NOT NULL DEFAULT 1,expires_at DATETIME NULL,FOREIGN KEY(client_id) REFERENCES clients(id)) ENGINE=InnoDB");
$root->exec("CREATE TABLE audit_log(id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,tenant_id INT UNSIGNED NULL,user_id INT UNSIGNED NULL,agent_id INT UNSIGNED NULL,action VARCHAR(64),detail VARCHAR(512),ip VARCHAR(45),created_at DATETIME DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB");
$root->exec("INSERT INTO tenants VALUES(1,'8west','8 West IT','active'),(2,'foreign','Other MSP','active')");
$repo=dirname(__DIR__,2);
require $repo.'/tools/deploy/managed_customer_outbox_migration_contract.php';
require $repo.'/tools/deploy/managed_customer_identity_outbox_migration_contract.php';
mco_apply_statements($root,$schema,mco_split_statements(mco_exec_section(file_get_contents($repo.'/'.MP_MCO_MIGRATION_REPO_PATH))));
mcio_apply_statements($root,$schema,mcio_split_statements(mcio_exec_section(file_get_contents($repo.'/'.MP_MCIO_MIGRATION_REPO_PATH))));
define('BSC_MIGRATION_LIBRARY_ONLY',true);
require $repo.'/tools/deploy/business_customer_signup_migration.php';
$checks=0;$check=static function(bool $ok,string $label)use(&$checks):void{if(!$ok)throw new RuntimeException($label);$checks++;echo "PASS $label\n";};
$refused=static function(callable $f):bool {try{$f();return false;}catch(Throwable){return true;}};
$migration=$repo.'/'.BSC_MIGRATION_PATH;
$statements=bsc_sql_statements(file_get_contents($migration));
for($prefix=0;$prefix<=count($statements);$prefix++) {
    $root->exec('DROP TABLE IF EXISTS business_customer_signups');
    foreach(array_slice($statements,0,$prefix) as $statement)$root->exec($statement);
    $applied=bsc_apply($root,$migration);
    $check($applied['schema_ok'] && !$applied['drift'],'pinned migration resumes empty DDL prefix '.$prefix);
}
$check(bsc_apply($root,$migration)['resumed_from']==='FINAL','exact final migration replay is inert');
$root->exec('ALTER TABLE business_customer_signups ADD unexpected_column INT NULL');
$check($refused(fn()=>bsc_apply($root,$migration)),'migration refuses structural drift');
// Rebuild only this still-empty disposable fixture. MySQL ALTER rewrites CHECK charset metadata.
$root->exec('DROP TABLE business_customer_signups');
bsc_apply($root,$migration);
$root->query("SELECT GET_LOCK('milepost:business-signup-migration',0)");
$otherConnection=new PDO($dsn,getenv('CUSTOMER_SIGNUP_TEST_USER')?:'root',getenv('CUSTOMER_SIGNUP_TEST_PASS')?:'root',$options);
$check($refused(fn()=>bsc_apply($otherConnection,$migration)),'concurrent migration cannot acquire the advisory lock');
$root->query("SELECT RELEASE_LOCK('milepost:business-signup-migration')");
$root->exec("CREATE USER IF NOT EXISTS 'milepost_signup_worker'@'%' IDENTIFIED BY 'synthetic-signup-only'");
$root->exec("REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'milepost_signup_worker'@'%'");
foreach (['tenants','clients','managed_customer_outbox','managed_customer_identity_bindings','managed_customer_identity_outbox','business_customer_signups'] as $table) $root->exec("GRANT SELECT ON `$schema`.`$table` TO 'milepost_signup_worker'@'%'");
$root->exec("GRANT LOCK TABLES ON `$schema`.* TO 'milepost_signup_worker'@'%'");
$root->exec("GRANT SELECT(id,client_id) ON `$schema`.agents TO 'milepost_signup_worker'@'%'");
$root->exec("GRANT SELECT(id,client_id,is_active,expires_at) ON `$schema`.enrollment_keys TO 'milepost_signup_worker'@'%'");
foreach (['clients','managed_customer_outbox','managed_customer_identity_bindings','managed_customer_identity_outbox','business_customer_signups','audit_log'] as $table) $root->exec("GRANT INSERT ON `$schema`.`$table` TO 'milepost_signup_worker'@'%'");
$root->exec("GRANT UPDATE(suite_customer_id,suite_customer_version) ON `$schema`.clients TO 'milepost_signup_worker'@'%'");
$worker=new PDO($dsn,'milepost_signup_worker','synthetic-signup-only',$options);
$fixture=sys_get_temp_dir().'/customer-signup-'.bin2hex(random_bytes(8));mkdir($fixture,0700);mkdir($fixture.'/portal',0700);mkdir($fixture.'/portal/lib',0700);mkdir($fixture.'/portal/config',0700);mkdir($fixture.'/portal/cron',0700);
foreach (['bootstrap.php','tenancy.php','managed_customer.php','managed_customer_identity.php','managed_customer_identity_v2.php','managed_customer_identity_delivery.php','suite_managed_provider.php','customer_signup.php'] as $file) copy($repo.'/portal/lib/'.$file,$fixture.'/portal/lib/'.$file);
copy($repo.'/portal/cron/customer_signup.php',$fixture.'/portal/cron/customer_signup.php');
preg_match('/host=([^;]+)/',$dsn,$host);preg_match('/port=([0-9]+)/',$dsn,$port);
$d=['host'=>$host[1],'port'=>isset($port[1])?(int)$port[1]:3306,'name'=>$schema,'charset'=>'utf8mb4','user'=>getenv('CUSTOMER_SIGNUP_TEST_USER')?:'root','pass'=>getenv('CUSTOMER_SIGNUP_TEST_PASS')?:'root'];
$config=['db'=>$d,'tenancy'=>['mode'=>'pool'],'customer_signup'=>['enabled'=>true,'database_config_path'=>$fixture.'/worker-db.php'],
    'managed_customer_dispatch'=>['enabled'=>true,'tenant_slugs'=>['8west'],'customer_ids'=>[],'tenant_wide_slugs'=>[],'endpoint'=>'https://safeharbor.example.invalid/api/svc/customers.php','hmac_secret'=>str_repeat('a',64)],
    'managed_customer_identity_dispatch'=>['enabled'=>true,'tenant_slugs'=>['8west'],'customer_ids'=>[],'tenant_wide_slugs'=>[]]];
file_put_contents($fixture.'/portal/config/config.php','<?php return '.var_export($config,true).';');
$d['user']='milepost_signup_worker';$d['pass']='synthetic-signup-only';file_put_contents($fixture.'/worker-db.php','<?php return '.var_export($d,true).';');chmod($fixture.'/worker-db.php',0600);
require $fixture.'/portal/lib/customer_signup.php';require $fixture.'/portal/lib/managed_customer_identity_delivery.php';
$input=['signup_id'=>str_repeat('a',64),'business'=>'Synthetic Auto Customer','email'=>'auto@example.invalid','verified_at'=>time()-1];
$created=mp_customer_signup_create($worker,$input);
$check($created['provider']==='8west' && $created['identity_tenant_slug']==='customer-'.str_repeat('a',24),'provider and customer slug are server pinned');
$check(mp_customer_signup_create($worker,$input)===$created,'same verified request returns exact existing customer');
$check((int)$root->query('SELECT COUNT(*) FROM clients')->fetchColumn()===1,'retry creates one client');
$check($refused(fn()=>mp_customer_signup_create($worker,$input+['provider'=>'foreign'])),'caller-selected provider rejected');
$changed=$input;$changed['email']='attacker@example.invalid';$check($refused(fn()=>mp_customer_signup_create($worker,$changed)),'changed replay contact rejected');
$changed=$input;$changed['signup_id']=str_repeat('b',64);$check($refused(fn()=>mp_customer_signup_create($worker,$changed)),'second signup for same company/contact cannot duplicate client');
$check($refused(fn()=>$root->exec('DELETE FROM business_customer_signups')),'signup provenance cannot be deleted');
$other=$input;$other['signup_id']=str_repeat('c',64);$other['business']='Wrong Writer';$other['email']='other@example.invalid';
$check($refused(fn()=>mp_customer_signup_create($root,$other)),'ordinary database writer cannot mark a client as verified signup');
$check((int)$root->query('SELECT COUNT(*) FROM clients')->fetchColumn()===1,'refused provenance insert rolls customer and both outboxes back');
tenant_scope(1,fn()=>mp_active_tenant_write($root,1,fn($tx)=>mp_managed_customer_identity_create_client($tx,1,'Historical Held','historical-held','held@example.invalid','held@example.invalid')));
$sent=[];$send=static function(string $body,?string &$error,?int &$status)use(&$sent):bool{$sent[]=json_decode($body,true);$status=200;return true;};
$v1=tenant_scope(1,fn()=>mp_managed_customer_dispatch_due($root,10,$send));
$root->exec("CREATE USER IF NOT EXISTS 'signup_identity_dispatch_test'@'%' IDENTIFIED BY 'synthetic-signup-only'");
$root->exec("REVOKE ALL PRIVILEGES, GRANT OPTION FROM 'signup_identity_dispatch_test'@'%'");
foreach(['tenants','managed_customer_identity_bindings'] as $table)$root->exec("GRANT SELECT ON `$schema`.`$table` TO 'signup_identity_dispatch_test'@'%'");
$root->exec("GRANT SELECT, UPDATE(attempts,error_code,http_status,next_attempt_at,delivered_at,dead_lettered_at) ON `$schema`.managed_customer_identity_outbox TO 'signup_identity_dispatch_test'@'%'");
$dispatch=new PDO($dsn,'signup_identity_dispatch_test','synthetic-signup-only',$options);
$check($refused(fn()=>tenant_scope(1,fn()=>mp_managed_customer_identity_dispatch_due($dispatch,10,$send))),'existing restricted dispatcher requires explicit provenance read grant');
$root->exec("GRANT SELECT ON `$schema`.business_customer_signups TO 'signup_identity_dispatch_test'@'%'");
$v2=tenant_scope(1,fn()=>mp_managed_customer_identity_dispatch_due($dispatch,10,$send));
$check($v1['sent']===1 && $v2['sent']===1 && count($sent)===2,'only signup customer passes new automatic v1/v2 route');
$check((int)$root->query('SELECT COUNT(*) FROM managed_customer_outbox WHERE delivered_at IS NULL')->fetchColumn()===1
    && (int)$root->query('SELECT COUNT(*) FROM managed_customer_identity_outbox WHERE delivered_at IS NULL')->fetchColumn()===1,'historical held v1/v2 rows remain untouched');
$check(mp_customer_signup_create($worker,$input)['directory_delivered']===true,'source readback proves directory delivery before ID readiness');
$concurrent=['signup_id'=>str_repeat('d',64),'business'=>'Concurrent Auto Customer','email'=>'concurrent@example.invalid','verified_at'=>time()-1];$processes=[];
for($i=0;$i<5;$i++){$p=proc_open([PHP_BINARY,$fixture.'/portal/cron/customer_signup.php','create'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);fwrite($pipes[0],json_encode($concurrent,JSON_THROW_ON_ERROR));fclose($pipes[0]);$processes[]=[$p,$pipes];}
$ids=[];foreach($processes as [$p,$pipes]){$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$exit=proc_close($p);if($exit!==0)throw new RuntimeException('Concurrent CLI failed: '.$err);$ids[]=json_decode($out,true,8,JSON_THROW_ON_ERROR)['result']['customer_id'];}
$check(count(array_unique($ids))===1 && (int)$root->query('SELECT COUNT(*) FROM clients')->fetchColumn()===3,'five concurrent real CLI retries create exactly one additional customer');
$root->exec("UPDATE tenants SET status='suspended' WHERE id=1");
$check($refused(fn()=>mp_customer_signup_create($worker,$input)),'suspended provider cannot create or resume signup');
$root->exec("UPDATE tenants SET status='active' WHERE id=1");
$root->exec('DROP TRIGGER business_signup_no_delete');
$check($refused(fn()=>bsc_apply($root,$migration)),'populated partial migration is held for inspection');
$root->exec($statements[count($statements)-1]);
$check(bsc_apply($root,$migration)['schema_ok'],'populated complete schema replays without changing customers');
echo "$checks Milepost signup database checks passed\n";
