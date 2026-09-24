<?php
/** POST: validate and publish one closed-shape Android policy revision. */
declare(strict_types=1);
require_once __DIR__.'/../../../lib/auth.php';
require_once __DIR__.'/../../../lib/android_management_workflows.php';
enforce_https();if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){http_response_code(405);exit('POST required');}
$user=require_admin('../../android_devices.php');csrf_check();$tenantId=tenant_require();
try{$input=['password_quality'=>(string)($_POST['password_quality']??''),'minimum_password_length'=>(int)($_POST['minimum_password_length']??0),'screen_capture_disabled'=>isset($_POST['screen_capture_disabled']),'package_name'=>(string)($_POST['package_name']??''),'install_type'=>(string)($_POST['install_type']??''),'managed_config_key'=>(string)($_POST['managed_config_key']??''),'managed_config_value'=>(string)($_POST['managed_config_value']??'')];
 $result=android_policy_publish(db(),$tenantId,(int)($_POST['mapping_id']??0),(string)($_POST['policy_id']??''),$input,(int)$user['id']);
 audit((int)$user['id'],null,'android_policy_published','policy_revision#'.(int)$result['id']);$_SESSION['mp_flash']=['ok','Android policy revision published.'];
}catch(AndroidManagementInvalid $e){$_SESSION['mp_flash']=['err',$e->getMessage()];}
catch(AndroidProviderFailure $e){audit((int)$user['id'],null,'android_policy_publish_failed','code='.$e->safeCode);$_SESSION['mp_flash']=['err',$e->outcomeUnknown?'Google did not confirm the policy update. Reconcile before publishing another revision.':'Google rejected or could not publish the policy revision.'];}
catch(Throwable $e){$_SESSION['mp_flash']=['err','Android policy revision could not be published.'];}
header('Location: ../../android_devices.php',true,303);exit;
