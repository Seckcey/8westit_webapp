<?php
/** Hermetic executed storage/service tests; optional caller-supplied disposable MySQL connection. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__.'/../lib/tenant_branding_service.php';
$parent=realpath(sys_get_temp_dir());
if ($parent===false) exit(2);
$fixture=$parent.'/mp-brand-test-'.bin2hex(random_bytes(8));
mkdir($fixture.'/lib',0700,true); mkdir($fixture.'/config',0700);
foreach (['bootstrap.php','tenancy.php','suite_managed_provider.php'] as $file) copy(__DIR__.'/../lib/'.$file,$fixture.'/lib/'.$file);
file_put_contents($fixture.'/config/config.php',"<?php return ['tenancy'=>['mode'=>'pool']];\n");
register_shutdown_function(static function()use($fixture,$parent):void {
    $resolved=realpath($fixture);
    if (!$resolved || dirname($resolved)!==$parent || !str_starts_with(basename($resolved),'mp-brand-test-')) return;
    foreach (['lib/bootstrap.php','lib/tenancy.php','lib/suite_managed_provider.php','config/config.php'] as $file) unlink($resolved.'/'.$file);
    rmdir($resolved.'/lib'); rmdir($resolved.'/config'); rmdir($resolved);
});
require_once $fixture.'/lib/suite_managed_provider.php';
$checks=0;
function brand_check(bool $ok,string $name):void { global $checks; if (!$ok) throw new RuntimeException('FAIL '.$name); ++$checks; echo "ok $name\n"; }
function brand_refuses(callable $fn):bool { try { $fn(); return false; } catch (Throwable $error) { return true; } }
function brand_png(int $width=64,int $height=32):string {
    $chunk=static fn(string $type,string $data):string=>pack('N',strlen($data)).$type.$data.pack('N',crc32($type.$data));
    return "\x89PNG\r\n\x1a\n".$chunk('IHDR',pack('NNCCCCC',$width,$height,8,6,0,0,0))
        .$chunk('IDAT',gzcompress(str_repeat("\0".str_repeat("\xff\0\0\xff",$width),$height))).$chunk('IEND','');
}
$bytes=brand_png(); $logo=mp_brand_image($bytes);
brand_check($logo['mime']==='image/png' && $logo['width']===64 && $logo['height']===32,'actual raster accepted');
foreach (['','<svg width="64" height="32"></svg>',str_repeat('x',2097153),brand_png(63,32),brand_png(64,31),brand_png(2401,32)] as $bad) {
    brand_check(brand_refuses(fn()=>mp_brand_image($bad)),'invalid raster refused');
}
$body='{"version":1,"provider_tenant_slug":"alpha"}'; $key=str_repeat('ab',32);
$vector=mp_brand_request_signature($key,'id','1800000000','0123456789abcdef0123456789abcdef',$body);
brand_check($vector==='fe813598f083099472e6beeee9952f8e9c5877bae7fcbc4470bb413fe97a32d5','literal hex ASCII HMAC known vector');
brand_check(mp_brand_json('{"version":1,"version":1,"provider_tenant_slug":"alpha"}',2)===null,'duplicate request member refused');
brand_check(mp_brand_json('{"version":1,"provider_tenant_slug":"a:b"}',2)!==null,'colon inside string is not a member');
$pdo=$brandTestPdo??new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
if (!isset($brandTestPdo)) {
    $pdo->exec('CREATE TABLE tenants(id INTEGER PRIMARY KEY,slug TEXT,status TEXT,name TEXT)');
    $pdo->exec('CREATE TABLE users(id INTEGER PRIMARY KEY,tenant_id INTEGER,role TEXT,is_active INTEGER,suite_subject TEXT)');
    $pdo->exec('CREATE TABLE suite_managed_providers(tenant_id INTEGER PRIMARY KEY,provider_slug TEXT,owner_user_id INTEGER,owner_subject TEXT,lease_until TEXT)');
    $pdo->exec('CREATE TABLE tenant_settings(tenant_id INTEGER PRIMARY KEY,alert_email_to TEXT,brand_revision INTEGER NOT NULL DEFAULT 0,brand_logo BLOB,brand_logo_mime TEXT,brand_logo_sha256 TEXT,brand_logo_width INTEGER,brand_logo_height INTEGER)');
    $pdo->exec('CREATE TABLE service_nonces(nonce TEXT PRIMARY KEY,seen_at TEXT DEFAULT CURRENT_TIMESTAMP)');
    $pdo->exec('CREATE TABLE audit_log(tenant_id INTEGER,user_id INTEGER,agent_id INTEGER,action TEXT,detail TEXT,ip TEXT)');
}
$pdo->exec("INSERT INTO tenants(id,slug,status) VALUES(1,'8west','active'),(2,'alpha','active'),(3,'beta','active');
    INSERT INTO users(id,tenant_id,role,is_active,suite_subject) VALUES(2,2,'admin',1,'t2u2'),(3,3,'admin',1,'t3u3'),(4,2,'tech',1,'t2u4'),(5,2,'admin',0,'t2u5')");
$q=$pdo->prepare('INSERT INTO suite_managed_providers(tenant_id,provider_slug,owner_user_id,owner_subject,lease_until) VALUES(?,?,?,?,?)');
foreach ([[2,'alpha',2,'t2u2'],[3,'beta',3,'t3u3']] as $row) $q->execute([...$row,gmdate('Y-m-d H:i:s',time()+300)]);
tenant_bind(2);
brand_check(mp_brand_read($pdo,2)===['revision'=>0,'logo'=>null],'absent row uses default');
$pdo->exec("INSERT INTO tenant_settings(tenant_id,alert_email_to) VALUES(2,'keep-me')");
brand_check(mp_brand_write($pdo,2,$bytes)===1,'first replace advances revision');
brand_check(mp_brand_read($pdo,2)['logo']===$logo,'stored bytes and metadata match');
brand_check($pdo->query('SELECT alert_email_to FROM tenant_settings WHERE tenant_id=2')->fetchColumn()==='keep-me','alert setting preserved');
brand_check(brand_refuses(fn()=>mp_brand_write($pdo,3,$bytes)),'other tenant admin cannot write');
brand_check(brand_refuses(fn()=>mp_brand_write($pdo,4,$bytes)),'technician cannot write');
brand_check(brand_refuses(fn()=>mp_brand_write($pdo,5,$bytes)),'inactive admin cannot write');
brand_check(brand_refuses(fn()=>mp_brand_write($pdo,2,'invalid')) && mp_brand_read($pdo,2)['revision']===1,'rejected upload preserves last logo');
tenant_unbind(); tenant_bind(3);
brand_check(mp_brand_read($pdo,3)['logo']===null,'other provider starts with default');
brand_check(brand_refuses(fn()=>mp_brand_read($pdo,2)),'pool tenant seam refuses foreign read');
tenant_unbind();
$nonce=0;
$headers=static function(string $payload,string $slug='alpha')use($key,&$nonce):array {
    $n=str_pad(dechex(++$nonce),32,'0',STR_PAD_LEFT); $ts='1800000000';
    return ['REQUEST_METHOD'=>'POST','REQUEST_URI'=>MP_BRAND_API_PATH,'HTTP_X_8W_BRAND_APP'=>'id',
        'HTTP_X_8W_BRAND_TIMESTAMP'=>$ts,'HTTP_X_8W_BRAND_NONCE'=>$n,
        'HTTP_X_8W_BRAND_SIGNATURE'=>mp_brand_request_signature($key,'id',$ts,$n,$payload)];
};
$server=$headers($body); $response=mp_brand_service($pdo,$server,$body,['id'=>$key],1800000000);
if ($response['status'] !== 200) fwrite(STDERR, 'Service fixture response: '.$response['body']."\n");
brand_check($response['status']===200 && json_decode($response['body'],true)['logo']===$logo,'signed enrolled provider read');
brand_check(hash_equals(mp_brand_response_signature($key,'id',200,$server['HTTP_X_8W_BRAND_TIMESTAMP'],$server['HTTP_X_8W_BRAND_NONCE'],$response['body']),$response['signature']),'response bound to request context');
brand_check(mp_brand_service($pdo,$server,$body,['id'=>$key],1800000000)['status']===401,'replay rejected');
brand_check(mp_brand_service($pdo,$headers($body),$body,[],1800000000)['status']===401,'unconfigured key rejects');
$opened=false;
$lazy=static function()use(&$opened):PDO { $opened=true; throw new RuntimeException('Synthetic DB unavailable.'); };
brand_check(mp_brand_service($lazy,$headers($body),$body,[],1800000000)['status']===401 && !$opened,'unconfigured request never opens database');
$signedFailure=mp_brand_service($lazy,$headers($body),$body,['id'=>$key],1800000000);
brand_check($signedFailure['status']===503 && $signedFailure['signature']!==null,'authenticated database failure remains signed');
brand_check(mp_brand_service($pdo,$headers($body),$body,['id'=>$key],1800000061)['status']===401,'stale request rejects');
$bad=$headers($body); $bad['REQUEST_URI'].='?provider=beta';
brand_check(mp_brand_service($pdo,$bad,$body,['id'=>$key],1800000000)['status']===400,'query endpoint rejects');
$duplicate='{"version":1,"version":1,"provider_tenant_slug":"alpha"}';
brand_check(mp_brand_service($pdo,$headers($duplicate),$duplicate,['id'=>$key],1800000000)['status']===400,'signed duplicate JSON rejects');
$missing='{"version":1,"provider_tenant_slug":"absent"}';
brand_check(mp_brand_service($pdo,$headers($missing),$missing,['id'=>$key],1800000000)['status']===403,'unknown provider refuses');
$pdo->exec("UPDATE suite_managed_providers SET lease_until='2000-01-01 00:00:00' WHERE tenant_id=2");
brand_check(mp_brand_service($pdo,$headers($body),$body,['id'=>$key],1800000000)['status']===403,'expired provider refuses');
$q=$pdo->prepare('UPDATE suite_managed_providers SET lease_until=? WHERE tenant_id=2');$q->execute([gmdate('Y-m-d H:i:s',time()+300)]);
tenant_bind(2);
brand_check(mp_brand_write($pdo,2,null)===2 && mp_brand_read($pdo,2)===['revision'=>2,'logo'=>null],'reset clears all logo fields and advances revision');
brand_check(mp_brand_write($pdo,2,$bytes)===3,'replacement after reset is current');
$pdo->exec('DROP TABLE audit_log');
brand_check(brand_refuses(fn()=>mp_brand_write($pdo,2,null)) && mp_brand_read($pdo,2)['revision']===3,'audit failure rolls back logo and revision');
tenant_unbind();
echo "$checks passed, 0 failed\n";
