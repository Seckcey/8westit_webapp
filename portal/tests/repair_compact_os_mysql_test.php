<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
define('WESTY_QUEUE_TEST_BOOTSTRAP', true);
define('WESTY_S4_TEST_BOOTSTRAP', true);
require __DIR__.'/repair_execution_mysql_test.php';

$failures = 0;
$expect = static function (bool $ok, string $label) use (&$failures): void {
    echo ($ok ? 'PASS ' : 'FAIL ').$label."\n";
    if (!$ok) $failures++;
};
$now = strtotime('2026-11-21 04:30:00 UTC');
$expect(westy_compact_prior_run($p, 1) === null, 'an untouched computer has no previous CompactOS run');
$expect(!westy_compact_in_flight($p, 1), 'an untouched computer has no outstanding CompactOS verification');
$expect(!westy_temp_cleanup_tried($p, 1, $now - 7*86400), 'no delivered temp evidence on a new computer');
$window = westy_repair_local_window($p, 1, $now);
$expect(!$window['open'] && !$window['unattended'], 'both clock sources missing closes the window');

// Use the shipped L10 schema and a real device inventory. At this instant Pacific time is 20:30.
mp_test_execute_sql_file($p, mp_test_migration('2026-12-08_client_update_time_zone.sql'));
$device = $p->prepare('INSERT INTO inventory(agent_id,data_json,updated_at) VALUES(1,?,?)
    ON DUPLICATE KEY UPDATE data_json=VALUES(data_json),updated_at=VALUES(updated_at)');
$reportClock = static function (int $at) use ($device): void {
    $device->execute([json_encode(['computer_clock'=>['schema'=>'milepost.computer_clock.v1', 'timezone_kind'=>'iana',
        'timezone_id'=>'America/Los_Angeles', 'utc_offset_seconds'=>-28800, 'supports_dst'=>true,
        'observed_at'=>gmdate('Y-m-d\TH:i:s\Z', $at)]], JSON_THROW_ON_ERROR), gmdate('Y-m-d H:i:s', $at)]);
};
$reportClock($now);
$zone = $p->prepare('UPDATE clients SET update_time_zone=? WHERE tenant_id=? AND id=?');
foreach ([[null, false], ['America/Los_Angeles', true], ['America/New_York', false]] as [$clientZone, $unattended]) {
    $zone->execute([$clientZone, 1, 1]);
    $window = westy_repair_local_window($p, 1, $now);
    $expect($window['open'] && $window['unattended'] === $unattended, '20:30 device time with client zone '.($clientZone ?? 'absent'));
}
$zone->execute(['America/Los_Angeles',1,1]);
foreach (['03:59'=>449, '04:00'=>450, '04:30'=>480] as $time=>$minutes) {
    $at = $now + $minutes*60;
    $reportClock($at);
    $window = westy_repair_local_window($p, 1, $at);
    $expect($window['open'] === ($time === '03:59') && $window['unattended'] === $window['open'],
        "a fresh device and agreeing client zone at $time local");
}
$rule = 'custom_compact_os_due:C:';
$recipe = westy_repair_recipe($rule);
$expect(($recipe['catalog_key'] ?? null) === 'fix_compact_os' && ($recipe['action_class'] ?? null) === 'C2', 'exact C2 recipe registered');
$profile = mp_catalog_self_heal_profile('fix_compact_os');
$expect($profile !== null && $profile['cooldown_min'] === 10080 && $profile['max_per_day'] === 1
    && $profile['circuit_failure_limit'] === 1 && $profile['circuit_window_min'] === 1440
    && $profile['tenant_hourly_cap'] === 1 && $profile['verification_timeout_min'] === 240, 'once-per-week profile validates with a four-hour verification window');
$catalog = array_column(mp_builtin_script_catalog(), null, 'key');
$bodies = array_column($catalog, 'body', 'key');
$body = $bodies['fix_compact_os'] ?? null;
$expect(is_string($body) && mp_catalog_compact_os($rule, $body)
    && !mp_catalog_compact_os($rule, $body.' ') && !mp_catalog_compact_os('disk_pct:C:', $body), 'CompactOS matcher binds the rule and reviewed body');
$undo = $bodies['undo_compact_os'] ?? null;
$expect(is_string($body) && is_string($undo), 'reviewed fix and undo are available for the delivered-history cases');
if (is_string($body) && is_string($undo)) {
    mp_test_execute_sql_file($p, mp_test_migration('2026-11-21_recipe_prestate.sql'));
    $entry = $catalog['fix_compact_os'];
    $p->prepare('UPDATE scripts SET name=?,description=?,body=?,catalog_key=?,catalog_revision=?,risk_level=? WHERE tenant_id=1 AND id=1')
        ->execute([$entry['name'],$entry['description'],$body,$entry['key'],mp_catalog_revision($entry),$entry['risk_level']]);
    $p->prepare('UPDATE automations SET match_rule=?,cooldown_min=?,max_per_day=? WHERE tenant_id=1 AND id=1')
        ->execute([$rule,10080,1]);
    repair_test_seed_unknown_job($p, 80, 1, $body, 600);
    $p->exec("UPDATE jobs SET status='done',exit_code=0 WHERE agent_id=1 AND id=80");
    $p->prepare("INSERT INTO repair_executions(tenant_id,agent_id,client_id,customer_id,job_id,owner_token,owner_kind,session_id,subject_id,script_sha256,expires_at,delivered_at)
        VALUES(1,1,1,?,80,?,'automation',1,1,?,UTC_TIMESTAMP(),UTC_TIMESTAMP()-INTERVAL 10 MINUTE)")
        ->execute([$customer,hash('sha256','compact-history'),mp_approval_body_hash($body)]);
    $p->exec("UPDATE alerts SET rule_key='custom_compact_os_due:C:',metric_key='custom_compact_os_due',instance='C:' WHERE agent_id=1 AND id=1");
    $p->exec("INSERT INTO automation_runs(id,automation_id,agent_id,alert_id,job_id) VALUES(80,1,1,1,80)");
    $p->prepare("INSERT INTO westy_repair_attempts(workflow_id,tenant_id,automation_run_id,script_sha256) VALUES(?,1,80,?)")
        ->execute([$wf,mp_approval_body_hash($body)]);
    $expect(westy_compact_prior_run($p,1) === 'fix', 'delivered fix with no captured prestate counts as a prior run');
    $save = $p->prepare("UPDATE westy_repair_attempts SET prestate_state='captured',prestate_json=?,prestate_sha256=? WHERE tenant_id=1 AND workflow_id=?");
    foreach ([['none','on_battery',null],['act','act','fix']] as [$decision,$reason,$prior]) {
        $facts = ['kind'=>'compact_os','free_bytes'=>2147483648,'size_bytes'=>107374182400,'state'=>'not_compact',
            'estimate_bytes'=>2147483648,'cpu_class'=>'standard','workstation'=>true,'on_ac'=>$decision==='act',
            'decision'=>$decision,'reason'=>$reason];
        $captured = westy_repair_prestate_parse($recipe ?? [], $rule, 'MP-PRESTATE-V1 '.json_encode($facts, JSON_THROW_ON_ERROR));
        $expect($captured['state'] === 'captured', "history accepts the closed $decision prestate");
        $save->execute([$captured['json'],$captured['sha256'],$wf]);
        $expect(westy_compact_prior_run($p,1) === $prior, "prior fix distinguishes a delivered $decision");
    }
    // Isolate the undo case from the fix so the test does not prescribe precedence between the two.
    $p->exec('UPDATE repair_executions SET delivered_at=NULL WHERE tenant_id=1 AND job_id=80');
    repair_test_seed_unknown_job($p, 81, 1, $undo, 60, 1);
    $p->exec("UPDATE jobs SET status='done',exit_code=0 WHERE agent_id=1 AND id=81");
    $p->prepare("INSERT INTO repair_executions(tenant_id,agent_id,client_id,customer_id,job_id,owner_token,owner_kind,script_sha256,expires_at,delivered_at)
        VALUES(1,1,1,?,81,?,'operator',?,UTC_TIMESTAMP(),UTC_TIMESTAMP()-INTERVAL 1 MINUTE)")
        ->execute([$customer,hash('sha256','compact-undo'),mp_approval_body_hash($undo)]);
    $expect(westy_compact_prior_run($p,1) === 'undo', 'completed manual undo closes the unattended path');
    tenant_unbind();
    $expect(tenant_scope(2, static fn()=>westy_compact_prior_run($p,1)) === null, 'another tenant cannot see either historical run');
    tenant_bind(1);
}
exit($failures ? 1 : 0);
