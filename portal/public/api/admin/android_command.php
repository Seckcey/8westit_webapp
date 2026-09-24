<?php
/** POST: issue one explicitly targeted, administrator-confirmed Android operation. */
declare(strict_types=1);
require_once __DIR__.'/../../../lib/auth.php';
require_once __DIR__.'/../../../lib/android_operations.php';
enforce_https();if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){http_response_code(405);exit('POST required');}
$user=require_admin('../../android_devices.php');csrf_check();$tenantId=tenant_require();
try{$result=android_operation_issue(db(),$tenantId,(int)($_POST['device_row_id']??0),(string)($_POST['operation_type']??''),(string)($_POST['target_confirmation']??''),isset($_POST['destructive_approved']),(string)($_POST['request_key']??''),(int)$user['id'],(string)$user['role'],null,null,isset($_POST['policy_revision_id'])?(int)$_POST['policy_revision_id']:null);
 audit((int)$user['id'],null,'android_device_operation_requested','operation#'.(int)$result['id'].' type='.$result['operation_type'].' status='.$result['operation_status']);$_SESSION['mp_flash']=['ok','Android operation recorded with provider status: '.$result['operation_status'].'.'];
}catch(AndroidManagementInvalid $e){$_SESSION['mp_flash']=['err',$e->getMessage()];}
catch(AndroidProviderFailure $e){audit((int)$user['id'],null,'android_device_operation_provider_failure','code='.$e->safeCode);$_SESSION['mp_flash']=['err',$e->outcomeUnknown?'Google did not confirm the command outcome. Do not repeat it; reconcile the existing operation.':($e->safeCode==='provider_quota'?'Google quota is temporarily unavailable. No automatic retry was sent.':'Google rejected or could not accept the Android operation.')];}
catch(Throwable $e){$_SESSION['mp_flash']=['err','Android operation could not be submitted.'];}
header('Location: ../../android_devices.php',true,303);exit;
