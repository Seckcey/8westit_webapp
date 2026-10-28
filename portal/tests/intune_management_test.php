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
$permissionReview = ['status'=>'approved','tenant_id'=>$uuid(2),'client_id'=>$uuid(3),
    'application_permissions'=>['DeviceManagementManagedDevices.Read.All'],'evidence_reference'=>'synthetic-permission-review',
    'checked_at'=>gmdate('Y-m-d\TH:i:s\Z',time()-60),'review_due_at'=>gmdate('Y-m-d\TH:i:s\Z',time()+3600)];
$binding['permission_review'] = $permissionReview;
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
$opaque='synthetic-opaque-token-without-jwt-segments';
$tokenResponse=['access_token'=>$opaque,'token_type'=>'Bearer','expires_in'=>3600];
im_check(mp_intune_permission_review($binding,$values,time()),'exact reviewed dedicated application');
$unreviewed=$binding;unset($unreviewed['permission_review']);$reviewCalls=0;
$noCall=static function(...$args)use(&$reviewCalls):array{$reviewCalls++;throw new RuntimeException('Unreviewed provider called');};
im_check(im_refused(fn()=>mp_intune_devices($unreviewed,$root,$noCall))&&$reviewCalls===0,'missing permission review stops before token exchange');
foreach ([
    ['tenant_id',$uuid(8)],['client_id',$uuid(8)],['application_permissions',[]],
    ['status',null],['status','revoked'],['status','contradicted'],
    ['application_permissions',['DeviceManagementManagedDevices.ReadWrite.All']],
    ['application_permissions',['DeviceManagementManagedDevices.Read.All','User.Read.All']],
    ['application_permissions','DeviceManagementManagedDevices.Read.All'],
    ['evidence_reference',''],['evidence_reference',"receipt\nunsafe"],
    ['checked_at',gmdate('Y-m-d\TH:i:s\Z',time()+60)],
    ['checked_at','invalid'],
] as [$key,$value]) {
    $bad=$binding;$bad['permission_review'][$key]=$value;
    im_check(im_refused(fn()=>mp_intune_devices($bad,$root,$noCall))&&$reviewCalls===0,'invalid permission evidence stops exchange '.$key);
}
$bad=$binding;$bad['entra_tenant_id']=$uuid(8);
im_check(im_refused(fn()=>mp_intune_devices($bad,$root,$noCall))&&$reviewCalls===0,'credential tenant mismatch stops exchange');
$changedCredentials=$values;$changedCredentials['client_id']=$uuid(8);
im_check(!mp_intune_permission_review($binding,$changedCredentials,time()),'credential app rotation requires matching reviewed application');
im_check(im_refused(fn()=>mp_intune_bearer($tokenResponse,1000,4571)),'expired metadata cannot authorize a delayed request');
$raw=['id'=>$uuid(4),'deviceName'=>'Personal phone','operatingSystem'=>'iOS','osVersion'=>'18.0','managedDeviceOwnerType'=>'personal',
    'complianceState'=>'compliant','lastSyncDateTime'=>'2026-10-02T12:00:00.0000000Z','isSupervised'=>false,'deviceEnrollmentType'=>'appleUserEnrollment',
    'userPrincipalName'=>'private@example.invalid','serialNumber'=>'private-serial','phoneNumber'=>'private-number'];
$device=mp_intune_device($raw);
im_check($device['platform']==='ios' && $device['ownership']==='personal' && $device['last_reported_at']==='2026-10-02T12:00:00Z','Apple device projection');
im_check(!str_contains(json_encode($device),'private-') && !str_contains(json_encode($device),'example.invalid'),'personal inventory omitted');
im_check(mp_intune_device(['operatingSystem'=>'Windows'])===null,'desktop inventory remains separate');
$android=['id'=>$uuid(5),'deviceName'=>'','operatingSystem'=>'Android','osVersion'=>'15','managedDeviceOwnerType'=>'company',
    'complianceState'=>'noncompliant','lastSyncDateTime'=>'2026-10-18T09:30:00Z','isSupervised'=>false,'deviceEnrollmentType'=>'unknownFutureValue',
    'manufacturer'=>'samsung','model'=>'SM-X210','userPrincipalName'=>'private@example.invalid','imei'=>'private-imei','phoneNumber'=>'private-number'];
$androidDevice=mp_intune_device($android);
im_check($androidDevice['platform']==='android'&&$androidDevice['ownership']==='company'&&$androidDevice['compliance']==='attention'
    &&$androidDevice['label']==='samsung SM-X210'&&$androidDevice['hardware']==='samsung SM-X210'&&!$androidDevice['supervised'],'Intune Android device projection');
im_check(!str_contains(json_encode($androidDevice),'private-')&&!str_contains(json_encode($androidDevice),'example.invalid'),'Android personal inventory omitted');
$personalAndroid=mp_intune_device(array_replace($android,['deviceName'=>'Work phone','managedDeviceOwnerType'=>'personal','manufacturer'=>null,'model'=>null]));
im_check($personalAndroid['ownership']==='personal'&&$personalAndroid['label']==='Work phone'&&$personalAndroid['hardware']==='','personal Android ownership comes from Intune');
im_check(mp_intune_device(array_replace($android,['manufacturer'=>'','model'=>'']))['label']==='Android device','Android label falls back without hardware');
im_check(im_refused(fn()=>mp_intune_device(array_replace($android,['model'=>['nested']]))),'malformed Android hardware refused');
im_check(mp_intune_device(array_replace($android,['operatingSystem'=>'Linux']))===null,'other operating systems remain separate');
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
$transport=static function(string $method,string $url,array $headers,string $body,int $timeout) use (&$calls,$tokenResponse,$raw): array {
    $calls[]=[$method,$url,$body,$headers,$timeout];
    return ['status'=>200,'body'=>json_encode($method==='POST' ? $tokenResponse : ['value'=>[$raw]])];
};
im_check(count(mp_intune_devices($binding,$root,$transport))===1,'opaque non-JWT token completes Graph inventory');
im_check(count($calls)===2 && $calls[0][0]==='POST' && $calls[0][1]==='https://login.microsoftonline.com/'.$uuid(2).'/oauth2/v2.0/token' && $calls[1][0]==='GET','tenant-pinned OAuth and read-only Graph');
parse_str($calls[0][2],$tokenRequest);
im_check($tokenRequest===['client_id'=>$values['client_id'],'client_secret'=>$values['client_secret'],'grant_type'=>'client_credentials','scope'=>'https://graph.microsoft.com/.default'],'only dedicated application and fixed Graph resource requested');
im_check($calls[1][2]===''&&$calls[1][3]===['Authorization: Bearer '.$opaque,'Accept: application/json']&&mp_intune_page_url($calls[1][1]),'opaque bearer forwarded only to pinned read collection');
im_check($calls[0][4]===3000&&$calls[1][4]>0&&$calls[1][4]<=3000,'token and Graph timeouts remain bounded');
im_check(!str_contains($calls[1][1],'serialNumber') && !str_contains($calls[1][1],'userPrincipalName'),'minimal Graph select');
im_check(str_contains(rawurldecode($calls[1][1]),'isSupervised,manufacturer,model&') && !str_contains($calls[1][1],'imei') && !str_contains($calls[1][1],'phoneNumber'),'hardware fields selected without phone identifiers');
$mixed=static fn($m,$u,$h,$b,$t)=>['status'=>200,'body'=>json_encode($m==='POST'?$tokenResponse:['value'=>[$raw,$android,['id'=>$uuid(6),'operatingSystem'=>'Windows']]])];
im_check(array_column(mp_intune_devices($binding,$root,$mixed),'platform')===['ios','android'],'one Graph list returns Apple and Android but not Windows');
$duplicateAndroid=static fn($m,$u,$h,$b,$t)=>['status'=>200,'body'=>json_encode($m==='POST'?$tokenResponse:['value'=>[$android,$android]])];
im_check(im_refused(fn()=>mp_intune_devices($binding,$root,$duplicateAndroid)),'duplicate Android identity refused');
$reviewDue=$binding;$reviewDue['permission_review']['checked_at']='2020-01-01T00:00:00Z';
$reviewDue['permission_review']['review_due_at']='2020-02-01T00:00:00Z';$before=count($calls);
im_check(count(mp_intune_devices($reviewDue,$root,$transport))===1&&count($calls)===$before+2,'past review-due reminder does not disable otherwise authorized inventory');
unset($reviewDue['permission_review']['review_due_at']);
im_check(count(mp_intune_devices($reviewDue,$root,$transport))===1,'historical approved evidence does not require a review scheduler');
foreach(['not-a-jwt','opaque.encrypted.token.in.five-parts','header.not_base64!.signature']as$bearer){
    $forwarded=false;
    $opaqueTransport=static function($m,$u,$h,$b,$t)use($bearer,$raw,&$forwarded):array{
        if($m==='GET')$forwarded=in_array('Authorization: Bearer '.$bearer,$h,true);
        return ['status'=>200,'body'=>json_encode($m==='POST'?['access_token'=>$bearer,'token_type'=>'bearer','expires_in'=>3600]:['value'=>[$raw]])];
    };
    im_check(count(mp_intune_devices($binding,$root,$opaqueTransport))===1&&$forwarded,'token contents are opaque '.$bearer);
}
foreach([
    ['access_token',''],['access_token',[]],['access_token',"opaque\r\nInjected: yes"],['access_token',"opaque\tvalue"],
    ['access_token','opaque value'],['access_token',"opaque\x7fvalue"],['access_token',"opaque\x80value"],['access_token',str_repeat('a',16385)],
    ['token_type',null],['token_type',[]],['token_type','Basic'],['expires_in',null],['expires_in','3600'],
    ['expires_in',3600.5],['expires_in',true],['expires_in',-1],['expires_in',0],['expires_in',30],['expires_in',86401],
    ['error','invalid_client'],
]as[$key,$value]){
    $badToken=$tokenResponse;$badToken[$key]=$value;$tokenCalls=0;
    $invalid=static function($m,$u,$h,$b,$t)use($badToken,&$tokenCalls):array{$tokenCalls++;return ['status'=>200,'body'=>json_encode($badToken,JSON_INVALID_UTF8_SUBSTITUTE)];};
    im_check(im_refused(fn()=>mp_intune_devices($binding,$root,$invalid))&&$tokenCalls===1,'malformed token metadata stops Graph '.$key);
}
foreach([['status'=>400,'body'=>'private error'],['status'=>302,'body'=>'redirect'],['status'=>500,'body'=>'private error'],
    ['status'=>200,'body'=>'invalid-json'],['status'=>200,'body'=>'[]']]as$failedResponse){
    $tokenCalls=0;$failed=static function(...$args)use($failedResponse,&$tokenCalls):array{$tokenCalls++;return $failedResponse;};
    im_check(im_refused(fn()=>mp_intune_devices($binding,$root,$failed))&&$tokenCalls===1,'failed exchange never reaches Graph');
}
foreach([401,403,429,302,500]as$status){
    $graphCalls=0;$denied=static function($m,$u,$h,$b,$t)use($tokenResponse,$status,&$graphCalls):array{
        $graphCalls++;return $m==='POST'?['status'=>200,'body'=>json_encode($tokenResponse)]:['status'=>$status,'body'=>'private Graph diagnostics'];
    };
    im_check(im_refused(fn()=>mp_intune_devices($binding,$root,$denied))&&$graphCalls===2,'runtime Graph authorization remains separate '.$status);
}
foreach (['https://evil.invalid/v1.0/deviceManagement/managedDevices','https://graph.microsoft.com.evil.invalid/v1.0/deviceManagement/managedDevices',
    'https://graph.microsoft.com:443/v1.0/deviceManagement/managedDevices','https://user@graph.microsoft.com/v1.0/deviceManagement/managedDevices',
    'https://graph.microsoft.com/beta/deviceManagement/managedDevices','https://graph.microsoft.com/v1.0/users',
    'https://graph.microsoft.com/v1.0/deviceManagement/managedDevices?$expand=users'] as $url) {
    im_check(!mp_intune_page_url($url),'unsafe page URL refused');
    $pageCalls=0;$badTransport=static function($m,$u,$h,$b,$t)use($tokenResponse,$raw,$url,&$pageCalls):array{$pageCalls++;return ['status'=>200,'body'=>json_encode($m==='POST'?$tokenResponse:['value'=>[$raw],'@odata.nextLink'=>$url])];};
    im_check(im_refused(fn()=>mp_intune_devices($binding,$root,$badTransport))&&$pageCalls===2,'no unsafe next-page request');
}
$pageUrl='https://graph.microsoft.com/v1.0/deviceManagement/managedDevices?$skiptoken=opaque';
$loop=static fn($m,$u,$h,$b,$t)=>['status'=>200,'body'=>json_encode($m==='POST'?$tokenResponse:['value'=>[],'@odata.nextLink'=>$pageUrl])];
im_check(im_refused(fn()=>mp_intune_devices($binding,$root,$loop)),'pagination cycle refused');
$duplicatePage=static fn($m,$u,$h,$b,$t)=>['status'=>200,'body'=>json_encode($m==='POST'?$tokenResponse:['value'=>[$raw,$raw]])];
im_check(im_refused(fn()=>mp_intune_devices($binding,$root,$duplicatePage)),'duplicate device identity refused');
foreach ([401,403,429,500,302] as $status) im_check(im_refused(fn()=>mp_intune_json(['status'=>$status,'body'=>'sensitive provider diagnostics'])),'provider refusal redacted');
$plan=mp_mobile_plan('ios','personal');
im_check($plan['method']==='apple_account_driven_user' && !$plan['may_require_erase'] && $plan['portal_commands']===[],'BYOD Apple privacy contract');
im_check(mp_mobile_plan('ios','company')['may_require_erase'] && mp_mobile_plan('android','personal')['method']==='android_work_profile','ownership changes guidance');
im_check(mp_mobile_plan('macos','personal')['method']==='macos_company_portal','Mac supports Intune without Jamf');
$androidPersonal=mp_mobile_plan('android','personal');$androidSteps=implode(' ',$androidPersonal['steps']);
im_check(!$androidPersonal['may_require_erase']&&$androidPersonal['portal_commands']===[]&&str_contains($androidSteps,'Intune Company Portal')
    &&!str_contains($androidSteps,'Android Device Policy')&&!str_contains($androidSteps,'reports to Google'),'personal Android enrolls through Intune Company Portal');
$androidCompany=mp_mobile_plan('android','company');
im_check($androidCompany['method']==='android_fully_managed'&&$androidCompany['may_require_erase']&&!$androidCompany['automatic_enrollment']
    &&$androidCompany['portal_commands']===[]&&str_contains(implode(' ',$androidCompany['steps']),'Intune enrollment profile'),'company Android uses Intune setup enrollment without automatic reset');
$companyMac=mp_mobile_plan('macos','company');
im_check($companyMac['method']==='macos_automated_device'&&$companyMac['may_require_erase']&&$companyMac['portal_commands']===[]&&!$companyMac['automatic_enrollment'],'company Mac uses reviewed corporate enrollment without automatic erase');
im_check(str_contains(implode(' ',$companyMac['steps']),'existing-device')&&str_contains(implode(' ',$companyMac['steps']),'Company Portal may be required'),'corporate Mac preserves supported existing-device and authentication alternatives');
im_check(!mp_mobile_plan('macos','personal')['may_require_erase'],'personal Mac retains user-approved enrollment');
im_check(mp_intune_discovery($uuid(2))['Servers'][0]['BaseURL']==='https://manage.microsoft.com/EnrollmentServer/PostReportDeviceInfoForUEV2?aadTenantId='.$uuid(2),'exact Microsoft discovery artifact');
$review=['methods'=>['apple_account_driven_user'],'account_domain'=>'example.test','checked_at'=>gmdate('Y-m-d\TH:i:s\Z',time()-60),'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',time()+3600)];
$reviewed=$binding+['enrollment_review'=>$review];
im_check(mp_intune_enrollment_review($reviewed,'apple_account_driven_user',time())===['account_domain'=>'example.test'],'current owner evidence accepted');
im_check(mp_intune_enrollment_review($reviewed,'apple_automated_device',time())===null,'BYOD review cannot authorize company enrollment');
$macReviewed=$binding+['enrollment_review'=>array_replace($review,['methods'=>['macos_company_portal']])];
im_check(mp_intune_enrollment_review($macReviewed,'macos_automated_device',time())===null,'personal Mac review cannot authorize corporate enrollment');
$macReviewed['enrollment_review']['methods']=['macos_automated_device'];
im_check(mp_intune_enrollment_review($macReviewed,'macos_automated_device',time())!==null&&mp_intune_enrollment_review($macReviewed,'macos_company_portal',time())===null,'corporate Mac review is method specific');
foreach(['account_domain'=>'example.test@evil.invalid','checked_at'=>gmdate('Y-m-d\TH:i:s\Z',time()+60),'expires_at'=>gmdate('Y-m-d\TH:i:s\Z',time()-1),'methods'=>['unknown']]as$key=>$value){
    $bad=$reviewed;$bad['enrollment_review'][$key]=$value;im_check(mp_intune_enrollment_review($bad,'apple_account_driven_user',time())===null,'bad enrollment evidence '.$key);
}
$bad=$reviewed;$bad['enrollment_review']['expires_at']=gmdate('Y-m-d\TH:i:s\Z',time()+2592001);
im_check(mp_intune_enrollment_review($bad,'apple_account_driven_user',time())===null,'review lifetime bounded to 30 days');
$androidReviewed=$binding+['enrollment_review'=>array_replace($review,['methods'=>['android_work_profile']])];
im_check(mp_intune_enrollment_review($androidReviewed,'android_work_profile',time())===['account_domain'=>'example.test']
    &&mp_intune_enrollment_review($androidReviewed,'android_fully_managed',time())===null,'Android review is method specific');
$androidReviewed['enrollment_review']['methods']=['android_fully_managed'];
im_check(mp_intune_enrollment_review($androidReviewed,'android_fully_managed',time())!==null&&mp_intune_enrollment_review($androidReviewed,'apple_automated_device',time())===null,'company Android review cannot authorize Apple enrollment');
echo "Intune and mobile capability checks: $checks passed\n";
