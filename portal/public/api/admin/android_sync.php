<?php
/** POST: synchronously run one bounded, read-only devices.list inventory sync. */
declare(strict_types=1);
require_once __DIR__ . '/../../../lib/auth.php';
require_once __DIR__ . '/../../../lib/android_operations.php';
enforce_https();
if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){http_response_code(405);exit('POST required');}
$user=require_admin('../../android_devices.php');csrf_check();$tenantId=tenant_require();
$mappingId=(int)($_POST['mapping_id']??0);
try{
    $result=android_sync(db(),$tenantId,$mappingId);
    android_security_ingest(db(),$tenantId,$mappingId,$result['projected_devices']??[]);
    audit((int)$user['id'],null,'android_inventory_sync','mapping#'.$mappingId.' devices='.(int)$result['devices']);
    $_SESSION['mp_flash']=['ok','Android inventory synchronized: '.(int)$result['devices'].' device(s) returned by Google.'];
}catch(AndroidManagementInvalid$e){$_SESSION['mp_flash']=['err',$e->getMessage()];}
catch(AndroidManagementUnavailable$e){
    audit((int)$user['id'],null,'android_inventory_sync_failed','mapping#'.$mappingId.' code='.$e->safeCode);
    $_SESSION['mp_flash']=['err','Latest attempt failed. Check the Google connection and try again. The last complete inventory was kept.'];
}catch(Throwable$e){
    audit((int)$user['id'],null,'android_inventory_sync_failed','mapping#'.$mappingId.' code=internal_error');
    $_SESSION['mp_flash']=['err','Android inventory sync did not complete. No device was marked missing from a partial response.'];
}
header('Location: ../../android_devices.php');exit;
