<?php
/** POST: reconcile one pending/unknown provider operation without reissuing it. */
declare(strict_types=1);
require_once __DIR__.'/../../../lib/render.php';
require_once __DIR__.'/../../../lib/android_operations.php';
enforce_https();if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){http_response_code(405);exit('POST required');}
$user=require_admin('../../android_devices.php');csrf_check();$tenantId=tenant_require();$kind=(string)($_POST['kind']??'operation');
try{
 if($kind==='policy'){$result=android_policy_reconcile(db(),$tenantId,(int)($_POST['policy_revision_id']??0),(int)$user['id']);audit((int)$user['id'],null,'android_policy_reconciled','policy_revision#'.(int)$result['id'].' status='.$result['publish_status']);$_SESSION['mp_flash']=['ok','Android policy status: '.$result['publish_status'].'.'];}
 elseif($kind==='enrollment'){$result=android_enrollment_reconcile(db(),$tenantId,(int)($_POST['enrollment_session_id']??0),(int)$user['id']);$session=$result['session'];audit((int)$user['id'],null,'android_enrollment_reconciled','session#'.(int)$session['id'].' status='.$session['session_status']);
  if(is_string($result['token'])&&is_string($result['qr_code'])){header('Cache-Control: no-store, private, max-age=0');header('Pragma: no-cache');header('Referrer-Policy: no-referrer');layout_header('Android enrollment reconciliation',$user,false,true);?><div class="page-head"><div><h2>Recovered Android enrollment</h2><p class="muted">Google confirmed the earlier token. This secret is shown once and is not stored by Milepost.</p></div></div><section class="card"><div class="qr setup-qr" id="android-enrollment-qr" data-qr-text="<?=e($result['qr_code'])?>" aria-label="Android enrollment QR code"></div><details><summary>Manual enrollment token</summary><code style="overflow-wrap:anywhere"><?=e($result['token'])?></code></details><p><a class="btn-primary" href="../../android_devices.php">Return to Phones &amp; tablets</a></p></section><script src="../../assets/js/qrcode.min.js?v=<?=e(MP_ASSET_VER)?>"></script><script>(function(){var e=document.getElementById('android-enrollment-qr');if(e&&window.QRCode)new QRCode(e,{text:e.dataset.qrText,width:256,height:256,correctLevel:QRCode.CorrectLevel.M});})();</script><?php layout_footer(true);exit;}
  $_SESSION['mp_flash']=['err','Google did not return the correlated enrollment token. No replacement token was created.'];}
 elseif($kind==='operation'){$result=android_operation_reconcile(db(),$tenantId,(int)($_POST['operation_id']??0),(int)$user['id']);audit((int)$user['id'],null,'android_device_operation_reconciled','operation#'.(int)$result['id'].' status='.$result['operation_status']);$_SESSION['mp_flash']=['ok','Android operation status: '.$result['operation_status'].'.'];}
 else throw new AndroidManagementInvalid('Choose a supported reconciliation type.');
}
catch(AndroidManagementInvalid $e){$_SESSION['mp_flash']=['err',$e->getMessage()];}
catch(AndroidProviderFailure $e){$_SESSION['mp_flash']=['err','Google status could not be read. No mutation was reissued.'];}
catch(Throwable $e){$_SESSION['mp_flash']=['err','Android provider state could not be reconciled.'];}
header('Location: ../../android_devices.php',true,303);exit;
