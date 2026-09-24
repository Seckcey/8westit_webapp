<?php
/** GET: administrator-only, secret-free Android inventory readiness summary. */
declare(strict_types=1);
require_once __DIR__ . '/../../../lib/auth.php';
require_once __DIR__ . '/../../../lib/android_management.php';
enforce_https();
if(($_SERVER['REQUEST_METHOD']??'GET')!=='GET')json_err('GET required',405);
require_admin('../../android_devices.php');$tenantId=tenant_require();$state=android_setup_state(db(),$tenantId);
$mappings=[];foreach($state['mappings']as$m)$mappings[]=['id'=>(int)$m['id'],'client_id'=>(int)$m['client_id'],
    'enterprise_name'=>(string)$m['enterprise_name'],'setup'=>(!empty($m['setup_ready'])?'configured':'setup_required'),
    'provider_verified'=>!empty($m['setup_ready'])&&$m['provider_verified_at']!==null&&$m['last_sync_status']==='ok',
    'provider_verified_at'=>$m['provider_verified_at'],'last_sync_status'=>(string)$m['last_sync_status'],
    'last_sync_error'=>(string)$m['last_sync_error'],'last_sync_finished_at'=>$m['last_sync_finished_at']];
json_out(['ok'=>true,'state'=>$state['state'],'schema_ready'=>$state['schema_ready'],'provider_verified'=>$state['provider_verified'],'mappings'=>$mappings]);
