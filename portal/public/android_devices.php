<?php
/** Phones & tablets, Google Android view: administrator Android Management API setup and read-only inventory. */
declare(strict_types=1);
require_once __DIR__ . '/../lib/render.php';
require_once __DIR__ . '/../lib/mobile_devices.php';
require_once __DIR__ . '/../lib/android_operations.php';
require_once __DIR__ . '/../lib/android_management_view.php';
require_once __DIR__ . '/../lib/android_operations_view.php';
enforce_https();
$user=require_admin('android_devices.php');$tenantId=tenant_require();
$flash=$_SESSION['mp_flash']??null;unset($_SESSION['mp_flash']);
$state=android_setup_state(db(),$tenantId);$customers=[];$devices=[];
if($state['schema_ready']){$customers=android_managed_customers(db(),$tenantId);$devices=android_devices_for_tenant(db(),$tenantId);}
$operationsReady=$state['schema_ready']&&android_operations_schema_available(db(),$tenantId);
$operationsData=['schema_ready'=>$operationsReady,'mappings'=>$state['mappings'],'devices'=>$devices,'signup_bindings'=>[],'policies'=>[],'enrollment_sessions'=>[],'operations'=>[],'alerts'=>[]];
if($operationsReady){$operationsData['signup_bindings']=android_available_signup_bindings(db(),$tenantId);$operationsData['policies']=android_policies(db(),$tenantId);$operationsData['enrollment_sessions']=android_enrollment_sessions(db(),$tenantId);$operationsData['operations']=android_operations(db(),$tenantId);$operationsData['alerts']=android_security_alerts(db(),$tenantId);}
layout_header('Phones & tablets',$user,false);
echo '<link rel="stylesheet" href="assets/css/phones.css?v='.e(MP_ASSET_VER).'-ph1">';
mp_phones_tablets_head('google',true);
android_render_page($state,$customers,$devices,csrf_token(),is_array($flash)?$flash:null);
android_render_operations($operationsData,csrf_token());
layout_footer();
