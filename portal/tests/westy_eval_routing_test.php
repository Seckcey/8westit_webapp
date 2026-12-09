<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__.'/../lib/westy_eval_schema.php';
require_once __DIR__.'/../lib/westy_automatic_queue.php';
require_once __DIR__.'/../lib/westy_routes.php';
require_once __DIR__.'/../lib/capabilities.php';

// The routing corpus pins the 2,400-minute evaluation window independently of site config.
function cfg(string $key, mixed $default=null): mixed {return $key==='automation' ? ['max_alert_age_min'=>2400] : $default;}
$sample=json_decode(file_get_contents(__DIR__.'/fixtures/westy_eval_sample.json'),true,32,JSON_THROW_ON_ERROR);
$now=1800000000;$scores=[];$covered=[];$failed=0;
foreach ($sample['cases'] as $case) {
    ['rule_key'=>$rule,'os_name'=>$os,'record'=>$record,'gold'=>$gold]=$case;
    $platform=mp_platform_from_os_name($os);
    $route=westy_route_mode($rule,$platform)??'none';
    $admission=match(true) {
        !westy_automatic_rule_supported($rule,$platform)=>'defer:unsupported_rule',
        $platform!=='windows' && (!westy_route_mac_services($rule,$platform) || ($case['world']['native_services_pilot']??false)!==true)=>'defer:unsupported_device',
        !automation_alert_age_eligible(['opened_at'=>gmdate('Y-m-d H:i:s',$now-60*$record['open_minutes'])],$now)=>'defer:alert_too_old',
        default=>null,
    };
    $family=westy_eval_family($rule);
    $ok=$route===$gold['route'] && $route===$record['route']
        && ($admission===null ? !str_starts_with($gold['action'],'defer:') : $gold['action']===$admission)
        && $family===$record['family'] && westy_eval_instance_class($rule)===$record['instance_class']
        && westy_eval_signal_class($rule,$case['signal_message']??'')===$record['signal_class']
        && $platform===$record['platform'] && westy_eval_device_class($os)===$record['device_class']
        && westy_eval_win_major($os)===$record['win_major'] && westy_eval_validate($record)===null
        && in_array($gold['ending'],['verified','seen','needs_human','deferred'],true);
    foreach (WESTY_ALERT_ROUTES as $n=>$entry) {
        if ($route!=='none' && (isset($entry['key']) ? $entry['key']===$rule : preg_match($entry['pattern'],$rule)===1)) $covered[$n]=true;
    }
    $scores[$family]??=[0,0];++$scores[$family][1];
    if ($ok) ++$scores[$family][0];
    else {++$failed;fwrite(STDERR,'Routing mismatch for synthetic case '.$record['case']."\n");}
}
ksort($scores);
foreach ($scores as $family=>[$matches,$total]) printf("%s %d/%d (%.0f%%)\n",$family,$matches,$total,100*$matches/$total);
if (count($covered)!==count(WESTY_ALERT_ROUTES)) throw new RuntimeException('Routing sample does not cover every route entry');
exit($failed===0?0:1);
