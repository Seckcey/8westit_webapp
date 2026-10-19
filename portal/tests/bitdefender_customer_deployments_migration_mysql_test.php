<?php
/** Real MySQL 8.0.46 plain-SQL migration and package-facts proof in a uniquely created scratch DB. */
declare(strict_types=1);
require_once __DIR__ . '/sql_file.php';
require_once __DIR__ . '/../lib/bitdefender_customer_deployment.php';
$host=getenv('MILEPOST_TEST_DB_HOST')?:'127.0.0.1'; $port=getenv('MILEPOST_TEST_DB_PORT')?:'3306';
$user=getenv('MILEPOST_TEST_DB_USER')?:'root'; $pass=getenv('MILEPOST_TEST_DB_PASS')?:null;
$opts=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,PDO::ATTR_EMULATE_PREPARES=>false];
$admin=new PDO("mysql:host=$host;port=$port;charset=utf8mb4",$user,$pass,$opts);
$schema='milepost_bcd_test_'.bin2hex(random_bytes(6));
$admin->exec("CREATE DATABASE `$schema` DEFAULT CHARSET=utf8mb4");
$checks=0;
function bcd_mysql_check(bool $ok,string $name):void { global $checks; if (!$ok) throw new RuntimeException($name); $checks++; }
try {
    $pdo=new PDO("mysql:host=$host;port=$port;dbname=$schema;charset=utf8mb4",$user,$pass,$opts);
    foreach (['tenants','clients','jobs'] as $table) $pdo->exec("CREATE TABLE `$table` (id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY) ENGINE=InnoDB");
    $pdo->exec('CREATE TABLE bitdefender_deployments (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,tenant_id INT UNSIGNED NOT NULL) ENGINE=InnoDB');
    mp_test_execute_sql_file($pdo,mp_test_migration('2026-09-14_bitdefender_customer_deployments.sql'));
    bcd_mysql_check((int)$pdo->query('SELECT COUNT(*) FROM bitdefender_customer_deployments')->fetchColumn()===0,'real DDL creates an empty table');
    foreach (['tenants','clients','jobs'] as $table) $pdo->exec("INSERT INTO `$table` VALUES (1)");
    $pdo->exec('INSERT INTO bitdefender_deployments VALUES (1,1)');
    $insert=$pdo->prepare('INSERT INTO bitdefender_customer_deployments (tenant_id,deployment_id,client_id,job_id,tenant_slug,customer_id,company_ref,mapping_revision,package_facts) VALUES (1,1,1,1,?,?,?,?,?)');
    try { $insert->execute(['tenant-a','01234567-89ab-4def-8123-456789abcdef','cmp_'.str_repeat('a',32),2,'{}']); throw new RuntimeException('bad revision accepted'); }
    catch (PDOException $e) { bcd_mysql_check((int)($e->errorInfo[1]??0)===3819,'immutable revision check enforced'); }
    $insert->execute(['tenant-a','01234567-89ab-4def-8123-456789abcdef','cmp_'.str_repeat('a',32),1,'{}']);
    $modules=array_fill_keys(['edr_sensor','firewall','antimalware','advanced_threat_control','advanced_anti_exploit','network_attack_defense','content_control','device_control'],'enabled');
    $package=['package_ref'=>'pkg_'.str_repeat('a',32),'name'=>'Package','platform'=>'windows','modules'=>$modules,'removes_competitors'=>'unknown','warnings'=>[],'observed_at'=>gmdate('c'),'facts_hash'=>str_repeat('a',64)];
    $pdo->prepare('UPDATE bitdefender_customer_deployments SET package_facts=?')->execute([json_encode($package)]);
    $stored=json_decode((string)$pdo->query('SELECT package_facts FROM bitdefender_customer_deployments')->fetchColumn(),true);
    bcd_mysql_check(bd_customer_package($stored)===bd_customer_package($package),'real MySQL JSON roundtrip preserves package identity');
} finally { $admin->exec("DROP DATABASE `$schema`"); }
echo "BITDEFENDER CUSTOMER MIGRATION MYSQL TESTS PASSED ($checks checks)\n";
