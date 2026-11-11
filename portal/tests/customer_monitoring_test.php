<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
require_once __DIR__.'/../lib/customer_monitoring.php';
$count = 0;
function cm_check(bool $ok, string $message): void { global $count; if (!$ok) throw new RuntimeException($message); $count++; }
function cm_refuses(array $input): bool { try { mp_customer_monitoring_validate($input); return false; } catch (DomainException $e) { return true; } }
cm_check(mp_customer_monitoring_validate([]) === [], 'empty input inherits');
$doc = mp_customer_monitoring_validate(['services_mode'=>'replace','services'=>"Spooler\r\nspooler\nMy Service",'cpu_warning'=>'85','cpu_critical'=>'95','av_mode'=>'on']);
cm_check($doc['monitor_services'] === ['Spooler','My Service'], 'service names normalize without duplicates');
cm_check($doc['thresholds']['cpu']['for_min'] === 10 && $doc['sensor_av_posture']['interval_minutes'] === 15, 'bounded schedules');
foreach (mp_customer_monitoring_metrics() as $key => [$label, $op, $max]) {
    $rule = mp_customer_monitoring_validate([$key . '_warning' => $op === 'gt' ? '80' : '20', $key . '_critical' => $op === 'gt' ? '95' : '5'])['thresholds'][$key];
    cm_check($rule['enabled'] === true, $key . ' values explicitly turn the client rule on');
}
cm_check(mp_customer_monitoring_validate(['services_mode'=>'replace','services'=>''])['monitor_services'] === [], 'explicit empty list is not inherit');
foreach ([['services_mode'=>'replace','services'=>"Spooler; reboot"], ['services_mode'=>[]], ['cpu_warning'=>'97','cpu_critical'=>'90'], ['cpu_warning'=>'90'], ['mem_warning'=>'90','mem_critical'=>'101'], ['disk_free_gb_warning'=>'2','disk_free_gb_critical'=>'5'], ['av_mode'=>'yes'], ['cpu_warning'=>'NaN','cpu_critical'=>'95']] as $bad) cm_check(cm_refuses($bad), 'invalid field refused');
cm_check(cm_refuses(['services_mode'=>'replace','services'=>implode("\n",array_map(fn($i)=>'Service'.$i,range(1,33)))]), 'bounded service list');
$merged = mp_customer_monitoring_merge(['patch_settings'=>['ring'=>'slow'],'thresholds'=>['disk_pct:C:'=>['critical'=>99],'cpu'=>['critical'=>90]],'monitor_services'=>['Old']], []);
cm_check($merged === ['patch_settings'=>['ring'=>'slow'],'thresholds'=>['disk_pct:C:'=>['critical'=>99]]], 'inherit removes only owned fields and preserves exact-instance thresholds and patch settings');
cm_check(mp_customer_monitoring_revision(null) !== mp_customer_monitoring_revision(['id'=>1]), 'revision detects create race');
echo "PASS customer monitoring validation: $count checks\n";
