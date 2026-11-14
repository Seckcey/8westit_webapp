<?php
/** POST: create and reveal one enrollment secret exactly once to the authorized administrator. */
declare(strict_types=1);
require_once __DIR__.'/../../../lib/render.php';
require_once __DIR__.'/../../../lib/android_management_workflows.php';
enforce_https();if(($_SERVER['REQUEST_METHOD']??'')!=='POST'){http_response_code(405);exit('POST required');}
$user=require_admin('../../android_devices.php');csrf_check();$tenantId=tenant_require();
header('Cache-Control: no-store, private, max-age=0');header('Pragma: no-cache');header('Referrer-Policy: no-referrer');
try{$result=android_enrollment_create(db(),$tenantId,(int)($_POST['policy_revision_id']??0),(string)($_POST['enrollment_mode']??''),(int)($_POST['duration_minutes']??30),(string)($_POST['request_key']??''),(int)$user['id']);
 audit((int)$user['id'],null,'android_enrollment_created','session='.$result['public_id'].' mode='.$result['mode']);
 layout_header('Android enrollment',$user,false,true);?>
 <div class="page-head"><div><h2>Enroll Android device</h2><p class="muted">This enrollment secret is shown once and is not stored by Milepost.</p></div></div>
 <section class="card"><div class="mp-panel is-info" role="status"><div class="mp-panel-title">Keep this page private</div><p>Use the QR code only on the intended device. It expires at <?=e($result['expires_at'])?> UTC. Closing this page permanently removes Milepost's copy.</p></div>
 <div class="qr setup-qr" id="android-enrollment-qr" data-qr-text="<?=e($result['qr_code'])?>" aria-label="Android enrollment QR code"></div>
 <details><summary>Manual enrollment token</summary><code style="overflow-wrap:anywhere"><?=e($result['token'])?></code></details>
 <p><a class="btn-primary" href="../../android_devices.php">Return to Phones &amp; tablets</a></p></section>
 <script src="../../assets/js/qrcode.min.js?v=<?=e(MP_ASSET_VER)?>"></script><script>(function(){var e=document.getElementById('android-enrollment-qr');if(e&&window.QRCode)new QRCode(e,{text:e.dataset.qrText,width:256,height:256,correctLevel:QRCode.CorrectLevel.M});})();</script>
 <?php layout_footer(true);exit;
}catch(AndroidManagementInvalid $e){$_SESSION['mp_flash']=['err',$e->getMessage()];}
catch(AndroidProviderFailure $e){audit((int)$user['id'],null,'android_enrollment_create_failed','code='.$e->safeCode);$_SESSION['mp_flash']=['err',$e->outcomeUnknown?'Google did not confirm enrollment-token creation. Do not create another until the provider token list is reconciled.':'Google could not create an enrollment token. Check quota and policy readiness.'];}
catch(Throwable $e){$_SESSION['mp_flash']=['err','Android enrollment could not be created.'];}
header('Location: ../../android_devices.php',true,303);exit;
