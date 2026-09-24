<?php
/** POST: begin one trusted customer-bound Google enterprise signup. */
declare(strict_types=1);
require_once __DIR__.'/../../../lib/auth.php';
require_once __DIR__.'/../../../lib/android_management_workflows.php';
enforce_https();if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){http_response_code(405);exit('POST required');}
$user=require_admin('../../android_devices.php');csrf_check();$tenantId=tenant_require();
try{$result=android_signup_start(db(),$tenantId,(int)($_POST['client_id']??0),(string)($_POST['binding_ref']??''),(int)$user['id']);
 audit((int)$user['id'],null,'android_enterprise_signup_started','signup#'.(int)$result['signup_id']);header('Location: '.$result['url'],true,303);exit;
}catch(AndroidManagementInvalid $e){$_SESSION['mp_flash']=['err',$e->getMessage()];}
catch(AndroidProviderFailure $e){audit((int)$user['id'],null,'android_enterprise_signup_failed','code='.$e->safeCode);$_SESSION['mp_flash']=['err','Google enterprise signup could not be started. Check provider readiness and quota, then try again.'];}
catch(Throwable $e){$_SESSION['mp_flash']=['err','Google enterprise signup could not be started.'];}
header('Location: ../../android_devices.php',true,303);exit;
