<?php
/** Exact protected-applier and storage proof on a uniquely named synthetic MySQL database only. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require_once dirname(__DIR__,2).'/tools/deploy/apply_tenant_branding_migration.php';
$host=(string)getenv('MILEPOST_TEST_DB_HOST');$user=(string)getenv('MILEPOST_TEST_DB_USER');
$pass=(string)getenv('MILEPOST_TEST_DB_PASS');$base=(string)getenv('MILEPOST_TEST_DB_NAME');
$port=(int)(getenv('MILEPOST_TEST_DB_PORT')?:3306);
if (!$host || !$user || getenv('MILEPOST_TEST_DB_ALLOW_DROP')!=='YES'
    || preg_match('/\Amilepost_[a-z0-9_]*test[a-z0-9_]*\z/D',$base)!==1) exit(2);
$schema=$base.'_brand_'.bin2hex(random_bytes(3));
if (strlen($schema)>64) exit(2);
$parent=realpath(sys_get_temp_dir());if (!$parent) exit(2);
$root=$parent.'/mp-brand-mysql-'.bin2hex(random_bytes(8));
$options=[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
    PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_CASE=>PDO::CASE_LOWER];
$admin=new PDO("mysql:host=$host;port=$port;charset=utf8mb4",$user,$pass,$options);
$admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
$brandTestPdo=new PDO("mysql:host=$host;port=$port;dbname=$schema;charset=utf8mb4",$user,$pass,$options);
mkdir($root.'/config',0700,true);
register_shutdown_function(static function()use($admin,$schema,$root,$parent):void {
    if (preg_match('/\Amilepost_[a-z0-9_]*test[a-z0-9_]*_brand_[a-f0-9]{6}\z/D',$schema)!==1) return;
    $admin->exec("DROP DATABASE IF EXISTS `$schema`");
    $resolved=realpath($root);
    if (!$resolved || dirname($resolved)!==$parent || !str_starts_with(basename($resolved),'mp-brand-mysql-')) return;
    if (is_file($resolved.'/config/config.php')) unlink($resolved.'/config/config.php');
    rmdir($resolved.'/config');rmdir($resolved);
});
$config=['db'=>['host'=>$host,'port'=>$port,'name'=>$schema,'user'=>$user,'pass'=>$pass]];
file_put_contents($root.'/config/config.php','<?php return '.var_export($config,true).';');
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
$pre=tbm_snapshot($p,$schema);
if ($pre['recovery_state']!=='S0') {
    echo json_encode($pre),"\n";
    echo json_encode($p->query("SELECT column_name,column_type,is_nullable,column_default,extra,collation_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='tenant_settings' ORDER BY ordinal_position")->fetchAll()),"\n";
    throw new RuntimeException('Exact T-6 S0 not recognized.');
}
$sql=(string)file_get_contents(__DIR__.'/../db/migrations/2026-10-11_tenant_branding.sql');
try { tbm_payload($sql.'tamper'); throw new RuntimeException('Tampered payload accepted.'); }
catch (RuntimeException $e) { if ($e->getMessage()==='Tampered payload accepted.') throw $e; }
ob_start();tbm_main(['branding','apply','--portal-root',$root,'--migration-file',__DIR__.'/../db/migrations/2026-10-11_tenant_branding.sql']);
$applied=json_decode((string)ob_get_clean(),true,32,JSON_THROW_ON_ERROR);
if (!($applied['ok']??false) || tbm_snapshot($p,$schema)['recovery_state']!=='S1') throw new RuntimeException('Exact S1 apply failed.');
$p->exec('ALTER TABLE tenant_settings MODIFY brand_logo_width BIGINT UNSIGNED NULL');
if (tbm_snapshot($p,$schema)['recovery_state']!=='DRIFT') throw new RuntimeException('Column drift accepted.');
$p->exec('ALTER TABLE tenant_settings MODIFY brand_logo_width INT UNSIGNED NULL');
$p->exec('ALTER TABLE tenant_settings DROP COLUMN brand_logo_height');
if (tbm_snapshot($p,$schema)['recovery_state']!=='DRIFT') throw new RuntimeException('Partial column state accepted.');
$p->exec('ALTER TABLE tenant_settings ADD COLUMN brand_logo_height INT UNSIGNED NULL');
ob_start();
try { tbm_main(['branding','apply','--portal-root',$root,'--migration-file',__DIR__.'/../db/migrations/2026-10-11_tenant_branding.sql']);throw new RuntimeException('Unreceipted repeat accepted.'); }
catch (RuntimeException $e) { if ($e->getMessage()==='Unreceipted repeat accepted.') throw $e; }
finally { ob_end_clean(); }
require __DIR__.'/tenant_branding_test.php';
echo "Exact MySQL migration and storage cases passed; synthetic resources cleaned at shutdown.\n";
