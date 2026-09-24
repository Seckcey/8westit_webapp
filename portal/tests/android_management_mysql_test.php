<?php
/** Executed MySQL 8 proof for the Android inventory migration and deletion boundary. */
declare(strict_types=1);
if(PHP_SAPI!=='cli'){http_response_code(404);exit;}
$host=(string)(getenv('MILEPOST_TEST_DB_HOST')?:'');$port=(int)(getenv('MILEPOST_TEST_DB_PORT')?:3306);
$user=(string)(getenv('MILEPOST_TEST_DB_USER')?:'');$pass=(string)(getenv('MILEPOST_TEST_DB_PASS')?:'');
$base=(string)(getenv('MILEPOST_TEST_DB_NAME')?:'');$allow=(string)(getenv('MILEPOST_TEST_DB_ALLOW_DROP')?:'');
if($host===''||$user===''||$allow!=='YES'||preg_match('/^[A-Za-z0-9_]*test[A-Za-z0-9_]*$/D',$base)!==1){fwrite(STDERR,"Android MySQL test requires an explicit throwaway test database\n");exit(2);}
$schema=$base.'_android';if(strlen($schema)>64||preg_match('/^[A-Za-z0-9_]+$/D',$schema)!==1)exit(2);$quoted='`'.$schema.'`';
$opts=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
$dsn="mysql:host=$host;port=$port;charset=utf8mb4";$ok=0;$fail=0;
function android_mysql_t(string$name,bool$value):void{global$ok,$fail;if($value){$ok++;echo"ok   $name\n";}else{$fail++;echo"FAIL $name\n";}}
function android_mysql_rejects(callable$fn):bool{try{$fn();return false;}catch(Throwable$e){return true;}}
function android_mysql_runner_snapshot(array$db):?array{
 $root=sys_get_temp_dir().'/mp_android_runner_'.bin2hex(random_bytes(6));$configDir=$root.'/config';
 if(!mkdir($configDir,0700,true))return null;$file=$configDir.'/config.php';
 file_put_contents($file,"<?php return ".var_export(['db'=>$db],true).";\n",LOCK_EX);@chmod($file,0600);
 $runner=dirname(__DIR__,2).'/tools/deploy/apply_android_device_management_migration.php';
 $pipes=[];$process=proc_open([PHP_BINARY,$runner,'introspect','--portal-root',$root],[1=>['pipe','w'],2=>['pipe','w']],$pipes);
 if(!is_resource($process)){$result=null;}else{$stdout=stream_get_contents($pipes[1]);stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);$code=proc_close($process);$result=$code===0&&is_string($stdout)?json_decode($stdout,true):null;}
 @unlink($file);@rmdir($configDir);@rmdir($root);return is_array($result)?$result:null;
}
try{
 $admin=new PDO($dsn,$user,$pass,$opts);$admin->exec("DROP DATABASE IF EXISTS $quoted");$admin->exec("CREATE DATABASE $quoted CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
 $pdo=new PDO($dsn.';dbname='.$schema,$user,$pass,$opts);$pdo->exec("SET time_zone = '+00:00'");
 $pdo->exec('CREATE TABLE tenants(id INT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB');
 $pdo->exec('CREATE TABLE users(id INT NOT NULL PRIMARY KEY) ENGINE=InnoDB');
 $pdo->exec('CREATE TABLE clients(id INT UNSIGNED NOT NULL PRIMARY KEY,tenant_id INT UNSIGNED NOT NULL,suite_customer_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NULL,suite_customer_version INT UNSIGNED NOT NULL DEFAULT 0,UNIQUE KEY uq_test_customer(suite_customer_id),CONSTRAINT fk_test_client_tenant FOREIGN KEY(tenant_id) REFERENCES tenants(id)) ENGINE=InnoDB');
 $bad=android_mysql_runner_snapshot(['host'=>$host,'port'=>$port,'name'=>$schema,'user'=>$user,'pass'=>$pass,'charset'=>'utf8mb4']);
 android_mysql_t('runner rejects a signed users primary-key prerequisite',is_array($bad)&&$bad['prerequisites_ok']===false&&$bad['recovery_state']==='DRIFT');
 $pdo->exec('DROP TABLE users;CREATE TABLE users(id INT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB');
 $sql=file_get_contents(dirname(__DIR__).'/db/migrations/2026-09-23_android_device_management.sql');if(!is_string($sql))throw new RuntimeException('migration unavailable');
 $statements=array_values(array_filter(array_map('trim',preg_split('/;\s*(?:\r?\n|$)/',$sql)?:[]),static fn(string$s):bool=>$s!==''));
 android_mysql_t('migration has exact bounded statement count',count($statements)===5);foreach($statements as$statement)$pdo->exec($statement);
 android_mysql_t('both Android tables created',(int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=".$pdo->quote($schema)." AND table_name IN ('android_enterprise_mappings','android_devices')")->fetchColumn()===2);
 $pdo->exec("INSERT INTO tenants VALUES(1),(2);INSERT INTO users VALUES(7);INSERT INTO clients VALUES(11,1,'01234567-89ab-4def-8abc-0123456789ab',1),(22,2,'11234567-89ab-4def-8abc-0123456789ab',1)");
 $pdo->exec("INSERT INTO android_enterprise_mappings(tenant_id,client_id,suite_customer_id,binding_ref,enterprise_name,connection_ref,created_by) VALUES(1,11,'01234567-89ab-4def-8abc-0123456789ab','customer_android','enterprises/LC01','production',7)");
 $pdo->exec("INSERT INTO android_devices(tenant_id,client_id,mapping_id,resource_name,device_id,last_seen_in_sync_at) VALUES(1,11,1,'enterprises/LC01/devices/d1','d1',UTC_TIMESTAMP())");
 android_mysql_t('mapping cannot pair a tenant with another tenant customer',android_mysql_rejects(fn()=>$pdo->exec("INSERT INTO android_enterprise_mappings(tenant_id,client_id,suite_customer_id,binding_ref,enterprise_name,connection_ref) VALUES(1,22,'11234567-89ab-4def-8abc-0123456789ab','wrong_owner','enterprises/LC02','production')")));
 android_mysql_t('enterprise cannot be mapped to another customer',android_mysql_rejects(fn()=>$pdo->exec("INSERT INTO android_enterprise_mappings(tenant_id,client_id,suite_customer_id,binding_ref,enterprise_name,connection_ref) VALUES(2,22,'11234567-89ab-4def-8abc-0123456789ab','other','enterprises/LC01','production')")));
 android_mysql_t('client deletion is restricted while mapping and inventory exist',android_mysql_rejects(fn()=>$pdo->exec('DELETE FROM clients WHERE id=11')));
 $rules=$pdo->query("SELECT constraint_name,delete_rule FROM information_schema.referential_constraints WHERE constraint_schema=".$pdo->quote($schema)." AND constraint_name IN ('fk_android_mapping_client','fk_android_device_client')")->fetchAll(PDO::FETCH_KEY_PAIR);
 android_mysql_t('both composite client foreign keys are RESTRICT',($rules['fk_android_mapping_client']??'')==='RESTRICT'&&($rules['fk_android_device_client']??'')==='RESTRICT');
}finally{if(isset($admin)&&$admin instanceof PDO)$admin->exec("DROP DATABASE IF EXISTS $quoted");}
echo"ALL $ok CHECKS PASSED; FAIL=$fail\n";exit($fail===0?0:1);
