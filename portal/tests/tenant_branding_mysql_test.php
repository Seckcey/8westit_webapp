<?php
/** Branding migration and storage proof on a uniquely named synthetic MySQL database only. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__.'/sql_file.php';
$host=(string)getenv('MILEPOST_TEST_DB_HOST');$user=(string)getenv('MILEPOST_TEST_DB_USER');
$pass=(string)getenv('MILEPOST_TEST_DB_PASS');$base=(string)getenv('MILEPOST_TEST_DB_NAME');
$port=(int)(getenv('MILEPOST_TEST_DB_PORT')?:3306);
if (!$host || !$user || getenv('MILEPOST_TEST_DB_ALLOW_DROP')!=='YES'
    || preg_match('/\Amilepost_[a-z0-9_]*test[a-z0-9_]*\z/D',$base)!==1) exit(2);
$schema=$base.'_brand_'.bin2hex(random_bytes(3));
if (strlen($schema)>64) exit(2);
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_CASE=>PDO::CASE_LOWER];
$admin=new PDO("mysql:host=$host;port=$port;charset=utf8mb4",$user,$pass,$options);
$admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
$brandTestPdo=new PDO("mysql:host=$host;port=$port;dbname=$schema;charset=utf8mb4",$user,$pass,$options);
register_shutdown_function(static function()use($admin,$schema):void {
    if (preg_match('/\Amilepost_[a-z0-9_]*test[a-z0-9_]*_brand_[a-f0-9]{6}\z/D',$schema)!==1) return;
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
});
$p=$brandTestPdo;
$p->exec("CREATE TABLE tenants(id INT UNSIGNED PRIMARY KEY,slug VARCHAR(63),status VARCHAR(20),name VARCHAR(128)) ENGINE=InnoDB");
$p->exec("CREATE TABLE users(id INT UNSIGNED PRIMARY KEY,tenant_id INT UNSIGNED,role VARCHAR(20),is_active TINYINT,suite_subject VARCHAR(64)) ENGINE=InnoDB");
$p->exec("CREATE TABLE suite_managed_providers(tenant_id INT UNSIGNED PRIMARY KEY,provider_slug VARCHAR(63),owner_user_id INT UNSIGNED,owner_subject VARCHAR(64),lease_until DATETIME) ENGINE=InnoDB");
$p->exec("CREATE TABLE service_nonces(nonce VARCHAR(36) PRIMARY KEY,seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,KEY idx_sn_seen(seen_at)) ENGINE=InnoDB");
$p->exec("CREATE TABLE audit_log(id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,tenant_id INT UNSIGNED,user_id INT UNSIGNED,agent_id INT UNSIGNED,action VARCHAR(64),detail TEXT,ip VARCHAR(45)) ENGINE=InnoDB");
// Use the released T-6 CREATE verbatim; its house-row seed requires a real house tenant and is not this fixture's authority.
$t6=(string)file_get_contents(__DIR__.'/../db/migrations/2026-08-10_phase7_t6_tenant_settings.sql');
if (preg_match('/CREATE TABLE IF NOT EXISTS tenant_settings \(.*?\) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;/s',$t6,$match)!==1) throw new RuntimeException('T-6 fixture unavailable.');
$p->exec($match[0]);
$p->exec("INSERT INTO tenants(id,slug,status) VALUES(9,'existing','active')");
$p->exec("INSERT INTO tenant_settings(tenant_id,alert_email_to) VALUES(9,'existing-alerts')");
mp_test_execute_sql_file($p,mp_test_migration('2026-10-11_tenant_branding.sql'));
$columns=[];
foreach ($p->query("SELECT column_name,column_type,is_nullable,column_default,collation_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='tenant_settings' AND column_name LIKE 'brand\\_%' ORDER BY ordinal_position") as $row) {
    $columns[$row['column_name']]=[$row['column_type'],$row['is_nullable'],$row['column_default'],$row['collation_name']];
}
$tableCollation=(string)$p->query("SELECT table_collation FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='tenant_settings'")->fetchColumn();
$expected=[
    'brand_revision'=>['bigint unsigned','NO','0',null],
    'brand_logo'=>['mediumblob','YES',null,null],
    'brand_logo_mime'=>['varchar(32)','YES',null,$tableCollation],
    'brand_logo_sha256'=>['char(64)','YES',null,'ascii_bin'],
    'brand_logo_width'=>['int unsigned','YES',null,null],
    'brand_logo_height'=>['int unsigned','YES',null,null],
];
if ($columns!==$expected) throw new RuntimeException('Branding columns differ: '.json_encode($columns));
echo "ok branding migration adds the six branding columns\n";
$kept=$p->query('SELECT alert_email_to,brand_revision,brand_logo FROM tenant_settings WHERE tenant_id=9')->fetch();
if ($kept!==['alert_email_to'=>'existing-alerts','brand_revision'=>0,'brand_logo'=>null]) throw new RuntimeException('Existing tenant settings changed: '.json_encode($kept));
echo "ok branding migration keeps existing tenant settings\n";
$p->exec('DELETE FROM tenant_settings');$p->exec('DELETE FROM tenants');
require __DIR__.'/tenant_branding_test.php';
echo "MySQL branding migration and storage cases passed; synthetic resources cleaned at shutdown.\n";
