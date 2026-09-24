<?php
/** Real MySQL + production policy/tenancy writers. All records are synthetic. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
$host=getenv('MILEPOST_TEST_DB_HOST'); $base=getenv('MILEPOST_TEST_DB_NAME');
if (!$host || !preg_match('/^milepost_[a-z0-9_]*test[a-z0-9_]*$/',(string)$base) || getenv('MILEPOST_TEST_DB_ALLOW_DROP')!=='YES') exit(2);
$schema=$base.'_monitor_'.bin2hex(random_bytes(3));
$root=sys_get_temp_dir().'/mp-customer-'.bin2hex(random_bytes(6));
mkdir($root.'/lib',0700,true); mkdir($root.'/config',0700,true);
foreach(glob(__DIR__.'/../lib/*.php') as $file) copy($file,$root.'/lib/'.basename($file));
$config=['db'=>['host'=>$host,'port'=>(int)(getenv('MILEPOST_TEST_DB_PORT')?:3306),'name'=>$schema,'user'=>getenv('MILEPOST_TEST_DB_USER'),'pass'=>getenv('MILEPOST_TEST_DB_PASS')?:'','charset'=>'utf8mb4'],'tenancy'=>['mode'=>'pool']];
file_put_contents($root.'/config/config.php',"<?php return ".var_export($config,true).';');
$p=new PDO('mysql:host='.$host.';port='.$config['db']['port'],$config['db']['user'],$config['db']['pass'],[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$p->exec('CREATE DATABASE `'.$schema.'`');
register_shutdown_function(static function() use($p,$schema,$root):void { $p->exec('DROP DATABASE IF EXISTS `'.$schema.'`'); foreach(glob($root.'/lib/*') as $file) unlink($file); unlink($root.'/config/config.php'); rmdir($root.'/config'); rmdir($root.'/lib'); rmdir($root); });
$p->exec('USE `'.$schema.'`');
foreach([
 'CREATE TABLE tenants (id INT PRIMARY KEY,status VARCHAR(20),slug VARCHAR(40))',
 'CREATE TABLE users (id INT PRIMARY KEY,tenant_id INT,role VARCHAR(20),is_active INT)',
 'CREATE TABLE clients (id INT PRIMARY KEY,tenant_id INT,name VARCHAR(128),notes TEXT)',
 'CREATE TABLE agents (id INT PRIMARY KEY,tenant_id INT,client_id INT,site_id INT,group_id INT,hostname VARCHAR(128),display_name VARCHAR(128),os_name VARCHAR(128),last_seen_at DATETIME,heartbeat_secs INT,is_archived INT,policy_etag VARCHAR(40))',
 'CREATE TABLE policies (id INT PRIMARY KEY AUTO_INCREMENT,tenant_id INT,name VARCHAR(128),description TEXT,doc_json JSON,created_by INT)',
 'CREATE TABLE policy_assignments (id INT PRIMARY KEY AUTO_INCREMENT,tenant_id INT,policy_id INT,scope_type VARCHAR(20),scope_id INT,priority INT,is_enabled INT)',
 'CREATE TABLE audit_log (id INT PRIMARY KEY AUTO_INCREMENT,tenant_id INT,user_id INT NULL,agent_id INT NULL,action VARCHAR(64),detail TEXT,ip VARCHAR(45),created_at DATETIME DEFAULT CURRENT_TIMESTAMP)',
 'CREATE TABLE inventory (agent_id INT PRIMARY KEY,updated_at DATETIME)',
 'CREATE TABLE alert_state (agent_id INT,rule_key VARCHAR(128),last_eval_at DATETIME)',
] as $sql) $p->exec($sql.' ENGINE=InnoDB');
$p->exec("INSERT INTO tenants VALUES (1,'active','first'),(2,'active','second'); INSERT INTO users VALUES (1,1,'admin',1),(2,2,'admin',1),(3,1,'tech',1); INSERT INTO clients VALUES (10,1,'First customer',''),(20,2,'Second customer','');
 INSERT INTO agents VALUES (1,1,10,NULL,NULL,'First','First','Windows 11',UTC_TIMESTAMP(),60,0,NULL),(2,2,20,NULL,NULL,'Second','Second','Windows 11',UTC_TIMESTAMP(),60,0,'unchanged');");
require $root.'/lib/tenancy.php'; require $root.'/lib/policy_admin.php'; require $root.'/lib/customer_monitoring.php';
tenant_bind(1); $p=db(); $count=0;
function cm_db_check(bool $ok,string $name):void { global $count; if(!$ok) throw new RuntimeException($name); $count++; }
function cm_db_denied(callable $fn):bool { try { $fn(); return false; } catch(Throwable $e) { return true; } }
$empty=mp_customer_monitoring_revision(null);
$input=['services_mode'=>'replace','services'=>'Spooler','cpu_warning'=>'80','cpu_critical'=>'95','av_mode'=>'on'];
$id=mp_customer_monitoring_save($p,1,10,1,$empty,$input);
$row=mp_customer_monitoring_find($p,1,10);
cm_db_check($id>0 && $row['doc']['monitor_services']===['Spooler'],'saved exact customer policy');
cm_db_check(effective_policy_for_agent(1)['effective']['monitor_services']===['Spooler'],'real resolver applies saved customer input');
cm_db_check($p->query('SELECT policy_etag FROM agents WHERE id=1')->fetchColumn()!==null,'saved policy refreshes endpoint etag');
cm_db_check($p->query('SELECT policy_etag FROM agents WHERE id=2')->fetchColumn()==='unchanged','foreign endpoint untouched');
cm_db_check(cm_db_denied(fn()=>mp_customer_monitoring_save($p,1,10,1,$empty,$input)),'stale editor cannot overwrite');
cm_db_check(cm_db_denied(fn()=>mp_customer_monitoring_save($p,1,20,1,$empty,$input)),'foreign customer refused');
cm_db_check(cm_db_denied(fn()=>mp_customer_monitoring_save($p,1,10,3,mp_customer_monitoring_revision($row),$input)),'technician cannot change policy');
cm_db_check(cm_db_denied(fn()=>mp_customer_monitoring_save($p,1,10,2,mp_customer_monitoring_revision($row),$input)),'foreign admin refused');
$p->exec("UPDATE tenants SET status='suspended' WHERE id=1");
cm_db_check(cm_db_denied(fn()=>mp_customer_monitoring_save($p,1,10,1,mp_customer_monitoring_revision($row),$input)),'suspended tenant refused');
$p->exec("UPDATE tenants SET status='active' WHERE id=1; UPDATE policy_assignments SET is_enabled=0 WHERE policy_id=$id");
$row=mp_customer_monitoring_find($p,1,10);
cm_db_check(cm_db_denied(fn()=>mp_customer_monitoring_save($p,1,10,1,mp_customer_monitoring_revision($row),$input)),'save cannot reactivate disabled policy');
$p->exec("UPDATE policy_assignments SET is_enabled=1 WHERE policy_id=$id; INSERT INTO policy_assignments (tenant_id,policy_id,scope_type,scope_id,priority,is_enabled) VALUES (1,$id,'global',NULL,100,1)");
cm_db_check(cm_db_denied(fn()=>mp_customer_monitoring_find($p,1,10)),'shared policy cannot be edited as customer-only');
$p->exec("DELETE FROM policy_assignments WHERE scope_type='global'");
$row=mp_customer_monitoring_find($p,1,10); mp_customer_monitoring_save($p,1,10,1,mp_customer_monitoring_revision($row),[]);
cm_db_check(!isset(effective_policy_for_agent(1)['effective']['monitor_services']),'inherit removes override through actual resolver');
cm_db_check(mp_customer_monitoring_devices($p,1,20)===[],'foreign monitoring evidence hidden');
cm_db_check(count(mp_customer_monitoring_devices($p,1,10))===1,'owned device evidence visible');
cm_db_check((int)$p->query("SELECT COUNT(*) FROM audit_log WHERE action='customer_monitoring_save'")->fetchColumn()===2,'only committed saves audit');
echo "PASS customer monitoring MySQL: $count checks\n";
