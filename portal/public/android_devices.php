<?php
/** Administrator view for Android Management API setup and read-only inventory. */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/android_management.php';
require_once __DIR__ . '/../lib/android_management_view.php';
enforce_https();
$user=require_admin('android_devices.php');$tenantId=tenant_require();
$flash=$_SESSION['mp_flash']??null;unset($_SESSION['mp_flash']);
$state=android_setup_state(db(),$tenantId);$customers=[];$devices=[];
if($state['schema_ready']){$customers=android_managed_customers(db(),$tenantId);$devices=android_devices_for_tenant(db(),$tenantId);}
layout_header('Android devices',$user,false);
android_render_page($state,$customers,$devices,csrf_token(),is_array($flash)?$flash:null);
layout_footer();
