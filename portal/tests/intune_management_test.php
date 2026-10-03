<?php
declare(strict_types=1);
require_once __DIR__.'/../lib/intune_management.php';
require_once __DIR__.'/../lib/mobile_capabilities.php';
$checks = 0;
function im_check(bool $ok, string $name): void { global $checks; if (!$ok) throw new RuntimeException('FAIL '.$name); $checks++; }
function im_refused(callable $fn): bool { try { $fn(); return false; } catch (IntuneUnavailable) { return true; } }
$uuid = static fn(int $n): string => sprintf('00000000-0000-4000-8000-%012d', $n);
$scope = ['provider_slug'=>'8west','customer_id'=>$uuid(1)];
$root = sys_get_temp_dir().'/mp-intune-'.bin2hex(random_bytes(6)); mkdir($root,0700);
$credential = $root.'-credential.json';
$values = ['tenant_id'=>$uuid(2),'client_id'=>$uuid(3),'client_secret'=>str_repeat('synthetic-',8)];
file_put_contents($credential,json_encode($values)); chmod($credential,0600);
register_shutdown_function(static function () use ($credential,$root): void {
    foreach (glob($root.'/*') as $file) unlink($file);
    unlink($credential); rmdir($root);
});
$binding = ['provider_slug'=>'8west','suite_customer_id'=>$uuid(1),'entra_tenant_id'=>$uuid(2),'credential_file'=>$credential];
$config = ['bindings'=>['test'=>$binding]];
im_check(mp_intune_binding($scope,$config)===$binding,'exact triple binding');
im_check(mp_intune_binding(['provider_slug'=>'other','customer_id'=>$uuid(1)],$config)===null,'foreign MSP refused');
im_check(mp_intune_binding(['provider_slug'=>'8west','customer_id'=>$uuid(9)],$config)===null,'foreign customer refused');
$duplicate=$config; $duplicate['bindings']['second']=$binding; $duplicate['bindings']['second']['suite_customer_id']=$uuid(9);
im_check(mp_intune_binding($scope,$duplicate)===null,'flat shared Microsoft tenant refused');
$duplicate['bindings']['second']=$binding;
im_check(mp_intune_binding($scope,$duplicate)===null,'ambiguous duplicate customer refused');
im_check(mp_intune_credentials($binding,$root)===$values,'protected credential read');
$bad=$binding; $bad['entra_tenant_id']=$uuid(4);
im_check(im_refused(fn()=>mp_intune_credentials($bad,$root)),'credential tenant substitution refused');
copy($credential,$root.'/inside.json'); $bad=$binding; $bad['credential_file']=$root.'/inside.json';
im_check(im_refused(fn()=>mp_intune_credentials($bad,$root)),'web/source credential refused');
if (DIRECTORY_SEPARATOR==='/') {
    chmod($credential,0644); im_check(im_refused(fn()=>mp_intune_credentials($binding,$root)),'world-readable credential refused'); chmod($credential,0600);
    symlink($credential,$root.'/link.json'); $bad=$binding; $bad['credential_file']=$root.'/link.json';
    im_check(im_refused(fn()=>mp_intune_credentials($bad,$root)),'symlink refused');
}
$claims=['tid'=>$uuid(2),'appid'=>$uuid(3),'aud'=>'https://graph.microsoft.com','roles'=>['DeviceManagementManagedDevices.Read.All'],'exp'=>time()+3600,'nbf'=>time()-60];
$jwt=static fn(array $c): string => 'eyJhbGciOiJSUzI1NiJ9.'.rtrim(strtr(base64_encode(json_encode($c)),'+/','-_'),'=').'.synthetic';
im_check(mp_intune_token_matches($jwt($claims),$values,time()),'returned token exact claims');
foreach (['tid'=>$uuid(8),'appid'=>$uuid(8),'aud'=>'https://untrusted.invalid','roles'=>['DeviceManagementManagedDevices.ReadWrite.All'],'exp'=>time(),'nbf'=>time()+1,'scp'=>'DeviceManagementManagedDevices.Read.All'] as $key=>$value) {
    $bad=$claims; $bad[$key]=$value; im_check(!mp_intune_token_matches($jwt($bad),$values,time()),'token fence '.$key);
}
$raw=['id'=>$uuid(4),'deviceName'=>'Personal phone','operatingSystem'=>'iOS','osVersion'=>'18.0','managedDeviceOwnerType'=>'personal',
    'complianceState'=>'compliant','lastSyncDateTime'=>'2026-10-02T12:00:00.0000000Z','isSupervised'=>false,'deviceEnrollmentType'=>'appleUserEnrollment',
    'userPrincipalName'=>'private@example.invalid','serialNumber'=>'private-serial','phoneNumber'=>'private-number'];
$device=mp_intune_device($raw);
im_check($device['platform']==='ios' && $device['ownership']==='personal' && $device['last_reported_at']==='2026-10-02T12:00:00Z','Apple device projection');
im_check(!str_contains(json_encode($device),'private-') && !str_contains(json_encode($device),'example.invalid'),'personal inventory omitted');
im_check(mp_intune_device(['operatingSystem'=>'Windows'])===null,'desktop inventory remains separate');
im_check(mp_intune_time('2026-02-31T00:00:00Z')===null && mp_intune_time('0001-01-01T00:00:00Z')===null,'invalid/default timestamps unknown');
foreach ([
    '2026-10-02T12:00:00Z'=>'2026-10-02T12:00:00Z',
    '2026-10-02T12:00:00.1234567Z'=>'2026-10-02T12:00:00Z',
    '2017-01-01T00:02:49.3205976-08:00'=>'2017-01-01T08:02:49Z', // Graph list-managedDevices example.
    '2026-01-01T01:15:00.1+05:45'=>'2025-12-31T19:30:00Z',
    '2025-12-31T23:30:00-03:30'=>'2026-01-01T03:00:00Z',
    '2024-02-29T23:59:59.9999999-00:01'=>'2024-03-01T00:00:59Z',
    '2026-10-02T12:00:00+14:00'=>'2026-10-01T22:00:00Z',
    '2026-10-02T12:00:00-14:00'=>'2026-10-03T02:00:00Z',
    '2026-10-02T12:00:00+00:00'=>'2026-10-02T12:00:00Z',
    '2026-10-02T12:00:00-00:00'=>'2026-10-02T12:00:00Z',
    '2000-01-01T14:00:00+14:00'=>'2000-01-01T00:00:00Z',
    '9999-12-31T09:59:59-14:00'=>'9999-12-31T23:59:59Z',
] as $input=>$expected) im_check(mp_intune_time($input)===$expected,'DateTimeOffset normalizes '.$input);
foreach ([
    '2026-02-29T00:00:00+00:00','2024-02-30T00:00:00-08:00',
    '2026-13-01T00:00:00Z','2026-10-00T00:00:00+01:00',
    '2026-10-02T24:00:00-08:00','2026-10-02T12:60:00+01:00','2026-10-02T12:00:60Z',
    '0001-01-01T00:00:00-08:00','1999-12-31T23:59:59-14:00',
    '2000-01-01T00:00:00+00:01','9999-12-31T23:59:59-00:01',
    '2026-10-02T12:00:00+14:01','2026-10-02T12:00:00-14:01',
    '2026-10-02T12:00:00+15:00','2026-10-02T12:00:00-15:00',
    '2026-10-02T12:00:00+01:60','2026-10-02T12:00:00-01:60',
    '2026-10-02T12:00:00+24:00','2026-10-02T12:00:00-24:00',
    '2026-10-02T12:00:00+0800','2026-10-02T12:00:00+8:00',
    '2026-10-02T12:00:00.Z','2026-10-02T12:00:00.12345678-08:00',
    '2026-10-02T12:00:00','2026-10-02T12:00:00 America/Los_Angeles',
    "2026-10-02T12:00:00Z\n",null,0,[],
] as $input) im_check(mp_intune_time($input)===null,'invalid DateTimeOffset refused '.json_encode($input));
$offsetDevice=$raw;$offsetDevice['lastSyncDateTime']='2017-01-01T00:02:49.3205976-08:00';
im_check(mp_intune_device($offsetDevice)['last_reported_at']==='2017-01-01T08:02:49Z','Graph offset survives customer projection');
$calls=[];
$transport=static function(string $method,string $url,array $headers,string $body,int $timeout) use (&$calls,$claims,$jwt,$raw): array {
    $calls[]=[$method,$url,$body];
    return ['status'=>200,'body'=>json_encode($method==='POST' ? ['access_token'=>$jwt($claims),'token_type'=>'Bearer'] : ['value'=>[$raw]])];
};
im_check(count(mp_intune_devices($binding,$root,$transport))===1,'complete fake Graph inventory');
im_check(count($calls)===2 && str_starts_with($calls[0][1],'https://login.microsoftonline.com/'.$uuid(2).'/') && $calls[1][0]==='GET','tenant-pinned OAuth and read-only Graph');
im_check(!str_contains($calls[1][1],'serialNumber') && !str_contains($calls[1][1],'userPrincipalName'),'minimal Graph select');
foreach (['https://evil.invalid/v1.0/deviceManagement/managedDevices','https://graph.microsoft.com.evil.invalid/v1.0/deviceManagement/managedDevices',
    'https://graph.microsoft.com:443/v1.0/deviceManagement/managedDevices','https://user@graph.microsoft.com/v1.0/deviceManagement/managedDevices',
    'https://graph.microsoft.com/beta/deviceManagement/managedDevices','https://graph.microsoft.com/v1.0/users',
    'https://graph.microsoft.com/v1.0/deviceManagement/managedDevices?$expand=users'] as $url) {
    im_check(!mp_intune_page_url($url),'unsafe page URL refused');
    $badTransport=static fn($m,$u,$h,$b,$t)=>['status'=>200,'body'=>json_encode($m==='POST'?['access_token'=>$jwt($claims),'token_type'=>'Bearer']:['value'=>[$raw],'@odata.nextLink'=>$url])];
    im_check(im_refused(fn()=>mp_intune_devices($binding,$root,$badTransport)),'no unsafe next-page request');
}
$pageUrl='https://graph.microsoft.com/v1.0/deviceManagement/managedDevices?$skiptoken=opaque';
$loop=static fn($m,$u,$h,$b,$t)=>['status'=>200,'body'=>json_encode($m==='POST'?['access_token'=>$jwt($claims),'token_type'=>'Bearer']:['value'=>[],'@odata.nextLink'=>$pageUrl])];
im_check(im_refused(fn()=>mp_intune_devices($binding,$root,$loop)),'pagination cycle refused');
$duplicatePage=static fn($m,$u,$h,$b,$t)=>['status'=>200,'body'=>json_encode($m==='POST'?['access_token'=>$jwt($claims),'token_type'=>'Bearer']:['value'=>[$raw,$raw]])];
im_check(im_refused(fn()=>mp_intune_devices($binding,$root,$duplicatePage)),'duplicate device identity refused');
foreach ([401,403,429,500,302] as $status) im_check(im_refused(fn()=>mp_intune_json(['status'=>$status,'body'=>'sensitive provider diagnostics'])),'provider refusal redacted');
$plan=mp_mobile_plan('ios','personal');
im_check($plan['method']==='apple_account_driven_user' && !$plan['may_require_erase'] && $plan['portal_commands']===[],'BYOD Apple privacy contract');
im_check(mp_mobile_plan('ios','company')['may_require_erase'] && mp_mobile_plan('android','personal')['method']==='android_work_profile','ownership changes guidance');
im_check(mp_mobile_plan('macos','personal')['method']==='macos_company_portal','Mac supports Intune without Jamf');
im_check(mp_intune_discovery($uuid(2))['Servers'][0]['BaseURL']==='https://manage.microsoft.com/EnrollmentServer/PostReportDeviceInfoForUEV2?aadTenantId='.$uuid(2),'exact Microsoft discovery artifact');
$review=['methods'=>['apple_account_driven_user'],'account_domain'=>'example.test','checked_at'=>gmdate('Y-m-d\TH:i:s\Z',time()-60),'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',time()+3600)];
$reviewed=$binding+['enrollment_review'=>$review];
im_check(mp_intune_enrollment_review($reviewed,'apple_account_driven_user',time())===['account_domain'=>'example.test'],'current owner evidence accepted');
im_check(mp_intune_enrollment_review($reviewed,'apple_automated_device',time())===null,'BYOD review cannot authorize company enrollment');
foreach(['account_domain'=>'example.test@evil.invalid','checked_at'=>gmdate('Y-m-d\TH:i:s\Z',time()+60),'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',time()-1),'methods'=>['unknown']]as$key=>$value){
    $bad=$reviewed;$bad['enrollment_review'][$key]=$value;im_check(mp_intune_enrollment_review($bad,'apple_account_driven_user',time())===null,'bad enrollment evidence '.$key);
}
$bad=$reviewed;$bad['enrollment_review']['expires_at']=gmdate('Y-m-d\TH:i:s\Z',time()+2592001);
im_check(mp_intune_enrollment_review($bad,'apple_account_driven_user',time())===null,'review lifetime bounded to 30 days');
echo "Intune and mobile capability checks: $checks passed\n";
