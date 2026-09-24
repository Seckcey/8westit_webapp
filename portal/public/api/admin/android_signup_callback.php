<?php
/** GET: authenticated callback that binds only the enterprise returned by the trusted signup flow. */
declare(strict_types=1);
require_once __DIR__.'/../../../lib/auth.php';
require_once __DIR__.'/../../../lib/android_management_workflows.php';
enforce_https();if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET'){http_response_code(405);exit('GET required');}
header('Cache-Control: no-store, private, max-age=0');header('Pragma: no-cache');header('Referrer-Policy: no-referrer');
$user=require_admin('../../android_devices.php');$tenantId=tenant_require();
try{$result=android_signup_complete(db(),$tenantId,(string)($_GET['signup']??''),(string)($_GET['state']??''),(string)($_GET['enterpriseToken']??''),(int)$user['id']);
 audit((int)$user['id'],null,'android_enterprise_signup_completed','mapping#'.(int)$result['mapping_id']);$_SESSION['mp_flash']=['ok','Google enterprise created and bound to the approved customer.'];
}catch(AndroidManagementInvalid $e){$_SESSION['mp_flash']=['err',$e->getMessage()];}
catch(AndroidProviderFailure $e){audit((int)$user['id'],null,'android_enterprise_signup_completion_failed','code='.$e->safeCode);$_SESSION['mp_flash']=['err',$e->outcomeUnknown?'Google did not confirm whether enterprise creation completed. Do not restart signup until an operator reconciles the provider account.':'Google enterprise creation failed.'];}
catch(Throwable $e){$_SESSION['mp_flash']=['err','Google enterprise signup did not complete.'];}
header('Location: ../../android_devices.php',true,303);exit;
