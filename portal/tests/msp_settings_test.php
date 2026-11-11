<?php
/** Real recipient storage in disposable SQLite (or a caller's throwaway MySQL). No mail. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
$root = sys_get_temp_dir().'/mp-settings-'.bin2hex(random_bytes(8));
mkdir($root.'/lib',0700,true); mkdir($root.'/config',0700);
$files = ['bootstrap.php','tenancy.php','settings_access.php','msp_settings.php'];
foreach ($files as $file) copy(__DIR__.'/../lib/'.$file, $root.'/lib/'.$file);
file_put_contents($root.'/config/config.php', "<?php return ['tenancy'=>['mode'=>'pool'],'alerts'=>['email_to'=>['original@example.invalid'],'webhooks'=>[['type'=>'fake']]]];");
register_shutdown_function(static function() use ($root,$files):void {
    foreach ($files as $file) unlink($root.'/lib/'.$file);
    unlink($root.'/config/config.php'); rmdir($root.'/lib'); rmdir($root.'/config'); rmdir($root);
});
require_once $root.'/lib/tenancy.php';
require_once $root.'/lib/msp_settings.php';
$pdo = $settingsTestPdo ?? new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
if (!isset($settingsTestPdo)) $pdo->exec("CREATE TABLE tenants(id INTEGER PRIMARY KEY,status TEXT);
CREATE TABLE users(id INTEGER PRIMARY KEY,tenant_id INTEGER,role TEXT,is_active INTEGER);
CREATE TABLE tenant_settings(tenant_id INTEGER PRIMARY KEY,alert_email_to TEXT,brand_revision INTEGER DEFAULT 0);
CREATE TABLE audit_log(tenant_id INTEGER,user_id INTEGER,agent_id INTEGER,action TEXT,detail TEXT,ip TEXT);");
$pdo->exec("INSERT INTO tenants VALUES(1,'active'),(2,'active'),(3,'active');
INSERT INTO users VALUES(1,1,'admin',1),(2,2,'admin',1),(3,3,'admin',1),(4,2,'tech',1),(5,2,'admin',0);");
$checks = 0;
function settings_check(bool $ok,string $message):void { global $checks; if (!$ok) throw new RuntimeException($message); ++$checks; }
function settings_refuses(callable $fn):bool { try {$fn(); return false;} catch (Throwable) {return true;} }
$read = static fn(int $tenant):array => tenant_scope($tenant,static fn()=>mp_alert_recipients($pdo,$tenant));
settings_check($read(1)['email_to']===['original@example.invalid'],'House absence keeps config');
$q=$pdo->prepare('INSERT INTO tenant_settings(tenant_id,alert_email_to,brand_revision) VALUES(?,?,7)');
$q->execute([1,'["stale@example.invalid"]']);
settings_check($read(1)['email_to']===['original@example.invalid'],'Ignored old house array stays ignored');
foreach (['{}','null','{"contract":"wrong","email_to":[]}',
    '{"contract":"msp-alert-recipients-v1","email_to":["bad"]}',
    '{"contract":"msp-alert-recipients-v1","email_to":[],"extra":true}'] as $malformed) {
    $pdo->prepare('UPDATE tenant_settings SET alert_email_to=? WHERE tenant_id=1')->execute([$malformed]);
    settings_check($read(1)['email_to']===['original@example.invalid'],'Malformed marker preserves config');
}
tenant_bind(1);
$state=mp_msp_recipient_state($pdo,1);
mp_msp_recipient_save($pdo,1,$state['version'],"house@example.invalid\nother@example.invalid,house@example.invalid");
settings_check(mp_alert_recipients($pdo,1)['email_to']===['house@example.invalid','other@example.invalid'],'Explicit save opts house in');
settings_check(mp_alert_recipients($pdo,1)['webhooks']===[['type'=>'fake']],'House webhooks retained');
$stored=$pdo->query('SELECT alert_email_to FROM tenant_settings WHERE tenant_id=1')->fetchColumn();
settings_check(json_decode($stored,true)['contract']===MP_RECIPIENT_CONTRACT,'Closed explicit opt-in envelope');
settings_check(settings_refuses(fn()=>mp_msp_recipient_save($pdo,1,$state['version'],'stale@example.invalid')),'Concurrent stale form rejected');
$state=mp_msp_recipient_state($pdo,1);
mp_msp_recipient_save($pdo,1,$state['version'],'');
settings_check(mp_alert_recipients($pdo,1)['email_to']===[],'Only explicit empty save clears recipients');
settings_check((int)$pdo->query('SELECT brand_revision FROM tenant_settings WHERE tenant_id=1')->fetchColumn()===7,'Unrelated branding preserved');
tenant_unbind(); tenant_bind(2);
$state=mp_msp_recipient_state($pdo,2);
settings_check($state['email_to']===[],'External absence never reads house config');
// What is set, for the settings list: this MSP's own numbers, and null where a read cannot be made.
$before=[$pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn(),$pdo->query('SELECT COUNT(*) FROM tenant_settings')->fetchColumn()];
settings_check(mp_msp_settings_summary($pdo,2)===['people'=>2,'clients'=>null,'logo'=>null],'People switched on are counted; a read that cannot be made is left out, never guessed');
foreach ([3,1,0,-2] as $other) settings_check(settings_refuses(fn()=>mp_msp_settings_summary($pdo,$other)),'Another MSP, or none, is refused');
if (!isset($settingsTestPdo)) {
    $pdo->exec("ALTER TABLE users ADD COLUMN removed_at TEXT; ALTER TABLE tenant_settings ADD COLUMN brand_logo BLOB;
    CREATE TABLE clients(id INTEGER PRIMARY KEY,tenant_id INTEGER,name TEXT);
    INSERT INTO clients VALUES(1,2,'a'),(2,2,'b'),(3,3,'c'),(4,1,'d'),(5,1,'e'),(6,1,'f');
    INSERT INTO users VALUES(6,2,'tech',1,'2026-11-01 00:00:00'),(7,3,'tech',1,NULL),(8,2,'tech',0,NULL);
    INSERT INTO tenant_settings(tenant_id,alert_email_to,brand_revision,brand_logo) VALUES(3,NULL,1,x'89504e47');");
    settings_check(mp_msp_settings_summary($pdo,2)===['people'=>2,'clients'=>2,'logo'=>false],'A removed person is not counted even if still switched on; only own clients; no settings row is no logo');
    $pdo->exec("INSERT INTO tenant_settings(tenant_id,alert_email_to,brand_revision) VALUES(2,NULL,0)");
    settings_check(mp_msp_settings_summary($pdo,2)['logo']===false,'A settings row without a logo is no logo');
    $pdo->exec("UPDATE tenant_settings SET brand_logo=x'89504e47' WHERE tenant_id=2");
    settings_check(mp_msp_settings_summary($pdo,2)['logo']===true,'A stored logo is a logo');
    $pdo->exec("DELETE FROM tenant_settings WHERE tenant_id=2");
    tenant_unbind(); tenant_bind(3);
    settings_check(mp_msp_settings_summary($pdo,3)===['people'=>2,'clients'=>1,'logo'=>true],'The other MSP gets its own numbers');
    settings_check(settings_refuses(fn()=>mp_msp_settings_summary($pdo,2)),'And is refused ours');
    tenant_unbind(); tenant_bind(2);
    $pdo->exec("DELETE FROM tenant_settings WHERE tenant_id=3");
}
settings_check($before===[$pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn(),$pdo->query('SELECT COUNT(*) FROM tenant_settings')->fetchColumn()],'Reading what is set writes nothing');
foreach ([3,4,5] as $actor) settings_check(settings_refuses(fn()=>mp_msp_recipient_save($pdo,$actor,$state['version'],'bad@example.invalid')),'Foreign, technician or inactive actor rejected');
settings_check(settings_refuses(fn()=>mp_msp_recipient_state($pdo,3)),'Foreign read rejected');
settings_check(settings_refuses(fn()=>mp_msp_recipient_save($pdo,2,$state['version'],'not-an-email')),'Invalid list preserves prior state');
mp_msp_recipient_save($pdo,2,$state['version'],'alpha@example.invalid');
settings_check(mp_alert_recipients($pdo,2)===['email_to'=>['alpha@example.invalid'],'webhooks'=>[]],'Own external values only');
settings_check(json_decode($pdo->query('SELECT alert_email_to FROM tenant_settings WHERE tenant_id=2')->fetchColumn(),true)===['alpha@example.invalid'],'External array stays old-reader compatible');
$pdo->exec("UPDATE users SET role='tech' WHERE id=2");
$state=mp_msp_recipient_state($pdo,2);
settings_check(settings_refuses(fn()=>mp_msp_recipient_save($pdo,2,$state['version'],'demoted@example.invalid')),'Role change before save takes effect');
$pdo->exec("UPDATE users SET role='admin' WHERE id=2; UPDATE tenants SET status='suspended' WHERE id=2");
settings_check(settings_refuses(fn()=>mp_msp_recipient_save($pdo,2,$state['version'],'suspended@example.invalid')),'Tenant suspension before save takes effect');
tenant_unbind();
settings_check($read(3)===['email_to'=>[],'webhooks'=>[]],'Second external MSP isolated');
echo "MSP settings: $checks checks passed\n";
