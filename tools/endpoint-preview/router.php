<?php
/** Synthetic, isolated browser fixture. Never dispatches device operations. */
declare(strict_types=1);
if (getenv('MP_ENDPOINT_PREVIEW') !== '1' || PHP_SAPI !== 'cli-server') { http_response_code(404); exit; }
$public = dirname(__DIR__, 2) . '/portal/public';
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (str_starts_with($path, '/assets/')) {
    $asset = realpath($public . $path);
    if ($asset && str_starts_with($asset, $public . '/assets/')) return false;
    http_response_code(404); exit;
}
require_once dirname(__DIR__, 2) . '/portal/lib/render.php';
require_once dirname(__DIR__, 2) . '/portal/lib/native_workspace.php';
$_SESSION = ['suite_theme'=>($_GET['theme']??'dark'), 'suite_products'=>[], 'suite_preferences'=>suite_preferences_defaults()];
$platform = in_array($_GET['platform']??'', ['windows','macos'], true) ? $_GET['platform'] : 'linux';
$state = $_GET['state']??'current';
$now = gmdate('Y-m-d H:i:s');
$version = $platform==='linux' ? ($state==='older'?'0.2.2':'0.2.3') : '0.5.0';
$agent = ['id'=>17,'tenant_id'=>1,'client_id'=>2,'client_name'=>'8 West Ventures, LLC','display_name'=>$platform==='linux'?'8WV-coastline':'Studio Mac','hostname'=>'preview-device','os_name'=>$platform==='linux'?'Ubuntu Linux':'macOS','os_version'=>$platform==='linux'?'24.04.4 LTS':'15.7','agent_version'=>$version,'last_seen_at'=>$state==='offline'?gmdate('Y-m-d H:i:s',time()-7200):$now,'heartbeat_secs'=>60,'last_user'=>null,'capabilities_json'=>json_encode(array_map(fn($v)=>'native_'.$v.'_'.$platform,['jobs','telemetry','command','privileged','update']))];
$user = ['id'=>1,'role'=>($_GET['role']??'admin')==='tech'?'tech':'admin','username'=>'Preview','full_name'=>'Synthetic preview'];
$CONFIG['native_agent_management']=['pilot_customers'=>[['tenant_id'=>1,'client_id'=>2]]];
$snapshot = ['received_at'=>$state==='stale'?gmdate('Y-m-d H:i:s',time()-3600):$now,'data'=>['cpu'=>['utilization_pct'=>4.5],'memory'=>['available_bytes'=>4.6*1073741824,'total_bytes'=>7.8*1073741824],'updates'=>['available'=>36,'reboot_required'=>true],'services'=>['failed_count'=>0],'containers'=>['unhealthy'=>null],'disks'=>[['mountpoint'=>'/','fs_type'=>'ext4','available_bytes'=>64.6*1073741824,'total_bytes'=>439.4*1073741824],['mountpoint'=>'/boot','fs_type'=>'ext4','available_bytes'=>1.6*1073741824,'total_bytes'=>2*1073741824],['mountpoint'=>'/sys','fs_type'=>'sysfs','available_bytes'=>0,'total_bytes'=>0]],'network'=>['interfaces'=>[['name'=>'eth0','up'=>true,'rx_bytes'=>12800,'tx_bytes'=>24000]]],'collection_status'=>[]]];
if ($state==='empty') $snapshot=null;
$inventory=['system'=>['os'=>$platform==='linux'?'Ubuntu 24.04.4 LTS':'macOS 15.7','model'=>'Preview computer'],'software'=>[['name'=>'curl','version'=>'8.5.0','publisher'=>'Ubuntu'],['name'=>'openssl','version'=>'3.0.13','publisher'=>'Ubuntu']]];
$inventoryAt=$now;
$history = [
 ['id'=>3,'operation'=>'package_scan','status'=>'done','exit_code'=>0,'created_at'=>$now,'output'=>$state==='older'?"curl\t8.5.0\tii\nopenssl\t3.0.13\tii":json_encode(['schema'=>'milepost.package_scan.v1','complete'=>true,'updates'=>[['name'=>'curl','installed'=>'8.5.0','available'=>'8.5.0-2ubuntu10.6'],['name'=>'openssl','installed'=>'3.0.13','available'=>'3.0.13-0ubuntu3.7']]])],
 ['id'=>2,'operation'=>'command','status'=>$state==='pending'?'running':'done','exit_code'=>$state==='failed'?1:0,'created_at'=>$now,'output'=>$state==='failed'?'The device refused this action.':'Script completed.'],
 ['id'=>1,'operation'=>'agent_update','status'=>'done','exit_code'=>0,'created_at'=>$now,'output'=>'Milepost updated successfully.'],
];
if ($state==='empty') { $history=[]; $inventory=[]; }
$openAlerts=$state==='empty'?[]:[['severity'=>'warning','message'=>'Main disk has 64.6 GiB available.','opened_at'=>$now,'metric_key'=>'disk_free_gb','instance'=>'/']];
$trends=[]; for($i=0;$i<12;$i++) foreach(['cpu','mem'] as $key) $trends[]=['metric_key'=>$key,'sampled_at'=>gmdate('Y-m-d H:i:s',time()-7200+$i*600),'v'=>($key==='cpu'?10:35)+sin($i)*8];
$flash = $_SERVER['REQUEST_METHOD']==='POST'?['ok','Preview only: no request was sent to a device.']:null;
$unavailable=false; $csrf='synthetic-preview'; $healthPreview=[]; $previewKey='synthetic'; $advice=null;
$tab=$_GET['tab']??'overview';$selectedJob=(int)($_GET['job']??0);
if ($path==='/agent_jobs.php') { header('Content-Type: application/json'); echo json_encode(['ok'=>true,'jobs'=>[],'job'=>['id'=>(int)($_GET['job']??0),'status'=>'done','exit_code'=>0,'running'=>false]]);exit; }
if ($path==='/agent_timeline.php') { header('Content-Type: application/json'); echo json_encode(['ok'=>true,'events'=>[['title'=>'Software check','status'=>'Completed','severity'=>'ok','source'=>'job','epoch'=>time(),'job_id'=>3]],'has_more'=>false]);exit; }
ob_start();
layout_header('Endpoint design preview',$user,false,true,'',true);
if ($platform==='windows') {
    require_once dirname(__DIR__,2).'/portal/lib/agent_workspace.php';
    $ctx=['id'=>17,'isAdmin'=>$user['role']==='admin','toolsOn'=>false,'csrf'=>$csrf,'activeTab'=>$tab,'heartbeat'=>60,'windowsSurface'=>true,'summary'=>mp_workspace_summary(true,[['severity'=>'warning','status'=>'open']],['pending_count'=>4,'critical_count'=>0,'reboot_pending'=>1],true,[]),'recentJobs'=>[['id'=>3,'job_type'=>'patch_scan','status'=>'done','exit_code'=>0,'created_at'=>$now]],'agentVersion'=>'1.22.0'];
    $ctx['pagehead']=static function():void { ?><nav class="ep-breadcrumb" aria-label="Breadcrumb"><a href="clients.php">Clients &amp; computers</a><span>/</span><a href="client.php?id=2">8 West Ventures, LLC</a></nav><div class="page-head ep-heading"><div><div class="ep-title-line"><h1>Office computer</h1><span class="ep-presence is-online"><i></i>Online</span></div><p>Windows 11 Pro · Last seen just now</p></div><div class="ep-heading-actions"><a class="ep-button ep-button-primary" href="#">Connect to computer</a></div></div><?php };
    $ctx['flash']=static function():void {};
    $ctx['live']=static function():void { ?><section class="card mp-live"><h3>Current usage <span class="mp-fresh">Updated just now</span></h3><div class="mp-live-grid"><?php foreach([['Processor used',12.4,'cpu'],['Memory used',44.5,'mem'],['Main disk used (C:)',62.8,'disk_c']] as [$label,$value,$key]): ?><div class="mp-tile"><div class="mp-tile-label"><?= e($label) ?></div><div class="mp-tile-val"><?= $value ?>%</div><div class="mp-bar"><span class="mp-bar-fill" data-bar="<?= $key ?>" style="width:<?= $value ?>%"></span></div></div><?php endforeach; ?></div></section><?php };
    foreach(['perf'=>'Performance','system'=>'Device details','inventory'=>'Hardware and network inventory','archive'=>'Remove device','quickactions'=>'Device tools','runcmd'=>'Run a command','recent'=>'Recent commands','patch'=>'Windows updates','winget'=>'App updates','runscript'=>'Run a saved script'] as $key=>$title) $ctx[$key]=static function() use($title):void { ?><section class="card"><h3><?= e($title) ?></h3><p class="muted">Synthetic preview. Device actions are not connected.</p></section><?php };
    render_agent_workspace($ctx);
} else {
mp_native_workspace(compact('agent','user','flash','snapshot','history','trends','openAlerts','unavailable','csrf','healthPreview','previewKey','advice','inventory','inventoryAt','tab','selectedJob'));
}
layout_footer(true);
$html=ob_get_clean();
$context=http_build_query(array_intersect_key($_GET,array_flip(['platform','state','role','theme'])));
if($context!=='') $html=preg_replace_callback('/(href|action)="((?:native_device|agent)\.php\?[^"]*)"/',static function($m) use($context) { $parts=explode('#',$m[2],2);return $m[1].'="'.$parts[0].'&amp;'.e($context).(isset($parts[1])?'#'.$parts[1]:'').'"'; },$html);
echo $html;
