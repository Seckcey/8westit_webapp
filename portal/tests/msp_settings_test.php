<?php
/** Real recipient storage in disposable SQLite (or a caller's throwaway MySQL). No mail. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
$root = sys_get_temp_dir().'/mp-settings-'.bin2hex(random_bytes(8));
mkdir($root.'/lib',0700,true); mkdir($root.'/config',0700);
$files = ['bootstrap.php','tenancy.php','settings_access.php','msp_settings.php','user_accounts.php','suite_managed_provider.php','tenant_branding.php'];
foreach ($files as $file) copy(__DIR__.'/../lib/'.$file, $root.'/lib/'.$file);
file_put_contents($root.'/config/config.php', "<?php return ['tenancy'=>['mode'=>'pool'],'alerts'=>['email_to'=>['original@example.invalid'],'webhooks'=>[['type'=>'fake']]]];");
register_shutdown_function(static function() use ($root,$files):void {
    foreach ($files as $file) unlink($root.'/lib/'.$file);
    unlink($root.'/config/config.php'); rmdir($root.'/lib'); rmdir($root.'/config'); rmdir($root);
});
require_once $root.'/lib/tenancy.php';
require_once $root.'/lib/msp_settings.php';
require_once $root.'/lib/user_accounts.php';
require_once $root.'/lib/suite_managed_provider.php';
require_once $root.'/lib/tenant_branding.php';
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
settings_check(mp_msp_settings_summary($pdo,2)===['people'=>2,'clients'=>null,'logo'=>null],'Before the removed_at column: people switched on. A read that cannot be made is left out, never guessed');
foreach ([3,1,0,-2] as $other) settings_check(settings_refuses(fn()=>mp_msp_settings_summary($pdo,$other)),'Another MSP, or none, is refused');
if (!isset($settingsTestPdo)) {
    $pdo->exec("ALTER TABLE users ADD COLUMN removed_at TEXT; ALTER TABLE users ADD COLUMN suite_subject TEXT; ALTER TABLE tenants ADD COLUMN slug TEXT;
    ALTER TABLE tenant_settings ADD COLUMN brand_logo BLOB; ALTER TABLE tenant_settings ADD COLUMN brand_logo_mime TEXT; ALTER TABLE tenant_settings ADD COLUMN brand_logo_sha256 TEXT;
    ALTER TABLE tenant_settings ADD COLUMN brand_logo_width INTEGER; ALTER TABLE tenant_settings ADD COLUMN brand_logo_height INTEGER;
    CREATE TABLE clients(id INTEGER PRIMARY KEY,tenant_id INTEGER,name TEXT);
    CREATE TABLE suite_managed_providers(tenant_id INTEGER PRIMARY KEY,provider_slug TEXT,lease_until TEXT,owner_user_id INTEGER,owner_subject TEXT);
    INSERT INTO clients VALUES(1,2,'a'),(2,2,'b'),(3,3,'c'),(4,1,'d'),(5,1,'e'),(6,1,'f');
    INSERT INTO users(id,tenant_id,role,is_active,removed_at) VALUES(6,2,'tech',1,'2026-11-01 00:00:00'),(7,3,'tech',1,NULL),(8,2,'tech',0,NULL);
    UPDATE tenants SET slug='acme-it' WHERE id=2; UPDATE tenants SET slug='other-msp' WHERE id=3; UPDATE users SET suite_subject='subject-2' WHERE id=2;");
    // People: with the column, a removed person is not counted even if still switched on.
    settings_check(mp_msp_settings_summary($pdo,2)===['people'=>2,'clients'=>2,'logo'=>false],'A removed person is not counted even if still switched on; only own clients; not an enrolled provider is not "your logo"');
    // People: when the check fails for any reason other than the missing column, there is no count. A wider count is never a fallback.
    $pdo->exec('ALTER TABLE users RENAME TO users_away');
    settings_check(mp_msp_settings_summary($pdo,2)['people']===null,'An error that is not the missing column leaves the count out');
    $pdo->exec('ALTER TABLE users_away RENAME TO users');
    settings_check(mp_msp_settings_summary($pdo,2)['people']===2,'And the count is back with the table');

    // The logo: "Your logo" only when clients really see it. A made-up 64 x 32 PNG.
    $chunk=static fn(string $type,string $data):string=>pack('N',strlen($data)).$type.$data.pack('N',crc32($type.$data));
    $png="\x89PNG\r\n\x1a\n".$chunk('IHDR',pack('NNCCCCC',64,32,8,2,0,0,0)).$chunk('IDAT',gzcompress(str_repeat("\0",(64*3+1)*32))).$chunk('IEND','');
    $store=static function(?string $bytes,array $meta=[])use($pdo):void{
        $pdo->exec('DELETE FROM tenant_settings WHERE tenant_id=2');
        $real=$bytes===null?['mime'=>null,'sha256'=>null,'width'=>null,'height'=>null]:['mime'=>'image/png','sha256'=>hash('sha256',$bytes),'width'=>64,'height'=>32];
        $m=$meta+$real;
        $pdo->prepare('INSERT INTO tenant_settings(tenant_id,alert_email_to,brand_revision,brand_logo,brand_logo_mime,brand_logo_sha256,brand_logo_width,brand_logo_height) VALUES(2,NULL,3,?,?,?,?,?)')
            ->execute([$bytes,$m['mime'],$m['sha256'],$m['width'],$m['height']]);
    };
    $logo=static fn()=>mp_msp_settings_summary($pdo,2)['logo'];
    $store($png);
    settings_check($logo()===false,'A good stored logo, but this MSP is not an enrolled provider: clients do not see it, so it is not "your logo"');
    $pdo->exec("INSERT INTO suite_managed_providers VALUES(2,'acme-it','2099-01-01 00:00:00',2,'subject-2')");
    settings_check($logo()===true,'An enrolled provider with a good stored logo: clients see it');
    settings_check(mp_brand_read($pdo,2)['logo']['width']===64,'(the made-up image is one the real reader accepts)');
    // A saved logo that fails the checks is not what clients see. The value is left out, never "Your logo".
    foreach ([
        'bytes that are not an image' => ['not an image at all', []],
        'a recorded hash that does not match the bytes' => [$png, ['sha256'=>str_repeat('0',64)]],
        'a recorded type that does not match the bytes' => [$png, ['mime'=>'image/jpeg']],
        'a recorded size that does not match the bytes' => [$png, ['width'=>640]],
        'an image smaller than a logo may be' => ["\x89PNG\r\n\x1a\n".$chunk('IHDR',pack('NNCCCCC',8,8,8,2,0,0,0)).$chunk('IDAT',gzcompress(str_repeat("\0",(8*3+1)*8))).$chunk('IEND',''), ['width'=>8,'height'=>8]],
    ] as $what=>[$bytes,$meta]) {
        $store($bytes,$meta);
        settings_check(settings_refuses(fn()=>mp_brand_read($pdo,2)),"The real reader refuses $what");
        settings_check($logo()===null,"A saved logo that fails the checks ($what) is left out");
    }
    $store(null);
    settings_check($logo()===false,'An enrolled provider with no logo stored: clients see the Milepost logo');
    // The provider checks themselves: an expired enrolment, an owner who was switched off, a workspace that is not active.
    $store($png);
    $pdo->exec("UPDATE suite_managed_providers SET lease_until='2001-01-01 00:00:00' WHERE tenant_id=2");
    settings_check($logo()===false,'An expired enrolment: clients no longer see the stored logo');
    $pdo->exec("UPDATE suite_managed_providers SET lease_until='2099-01-01 00:00:00',owner_subject='someone-else' WHERE tenant_id=2");
    settings_check($logo()===false,'An enrolment owned by someone else: not shown');
    $pdo->exec("UPDATE suite_managed_providers SET owner_subject='subject-2' WHERE tenant_id=2");
    settings_check($logo()===true,'Restored: shown again');
    $pdo->exec('ALTER TABLE suite_managed_providers RENAME TO providers_away; CREATE TABLE suite_managed_providers(broken INTEGER)');
    settings_check($logo()===null,'An error while checking the enrolment leaves the value out');
    $pdo->exec('DROP TABLE suite_managed_providers; ALTER TABLE providers_away RENAME TO suite_managed_providers');
    settings_check($logo()===true,'And it is back with the table');
    tenant_unbind(); tenant_bind(3);
    settings_check(mp_msp_settings_summary($pdo,3)===['people'=>2,'clients'=>1,'logo'=>false],'The other MSP gets its own numbers, and nothing of ours');
    settings_check(settings_refuses(fn()=>mp_msp_settings_summary($pdo,2)),'And is refused ours');
    tenant_unbind(); tenant_bind(2);
    $pdo->exec('DELETE FROM tenant_settings WHERE tenant_id=2; DELETE FROM suite_managed_providers');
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
// Westy's switches on the Westy settings row: counted from the policy westy_policy_read() returns.
settings_check(mp_msp_westy_switches(['revision' => 3, 'capabilities' => ['diagnostics' => true, 'computer_use' => false, 'network_topology' => true]])
    === ['on' => 2, 'all' => 3], 'Westy switches: two of three on');
settings_check(mp_msp_westy_switches(['capabilities' => ['diagnostics' => false]]) === ['on' => 0, 'all' => 1], 'Westy switches: none on is 0, not missing');
settings_check(mp_msp_westy_switches(null) === null, 'Westy switches: no policy storage, no number');
settings_check(mp_msp_westy_switches(['capabilities' => []]) === null && mp_msp_westy_switches([]) === null, 'Westy switches: an empty policy shows nothing');
settings_check(mp_msp_westy_switches(['capabilities' => ['diagnostics' => 1]]) === null
    && mp_msp_westy_switches(['capabilities' => [0 => true]]) === null && mp_msp_westy_switches(['capabilities' => 'all']) === null,
    'Westy switches: a policy of another shape shows nothing rather than a guess');
echo "MSP settings: $checks checks passed\n";
