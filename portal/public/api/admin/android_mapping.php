<?php
/** POST: create a tenant/customer-scoped mapping for a preexisting Google enterprise. */
declare(strict_types=1);
require_once __DIR__ . '/../../../lib/auth.php';
require_once __DIR__ . '/../../../lib/android_management.php';
enforce_https();
if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){http_response_code(405);exit('POST required');}
$user=require_admin('../../android_devices.php');csrf_check();$tenantId=tenant_require();
try{
    $id=android_mapping_create(db(),$tenantId,(int)($_POST['client_id']??0),
        (string)($_POST['binding_ref']??''),(int)$user['id']);
    audit((int)$user['id'],null,'android_enterprise_mapping_created','mapping#'.$id);
    $_SESSION['mp_flash']=['ok','Android inventory mapping saved. Run a read-only sync to verify provider access.'];
}catch(AndroidManagementInvalid$e){$_SESSION['mp_flash']=['err',$e->getMessage()];}
catch(PDOException$e){$_SESSION['mp_flash']=['err',(($e->errorInfo[0]??'')==='23000')?'That enterprise is already mapped.':'Android setup could not be saved.'];}
catch(Throwable$e){$_SESSION['mp_flash']=['err','Android setup could not be saved.'];}
header('Location: ../../android_devices.php');exit;
