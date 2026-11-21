<?php
/** Run the planner decisions and the failed-target calculation without site configuration or a database. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit(2);
$dir = sys_get_temp_dir().'/mp-patch-planner-'.bin2hex(random_bytes(6));
mkdir($dir, 0700);
register_shutdown_function(static function () use ($dir): void {
    foreach (glob($dir.'/*.php') as $file) unlink($file);
    rmdir($dir);
});
foreach (['bootstrap','tenancy','winget','capabilities','patch_schedule','patch_health_gate','ai_staff','client_autonomy'] as $dependency) {
    file_put_contents($dir.'/'.$dependency.'.php', '<?php');
}
foreach (['policy','patch','patch_planner'] as $name) {
    copy(__DIR__.'/../lib/'.$name.'.php', $dir.'/'.$name.'.php');
    require_once $dir.'/'.$name.'.php';
}
$checks = 0;
function planner_check(bool $ok, string $name): void
{
    if (!$ok) throw new RuntimeException($name);
    ++$GLOBALS['checks'];
}
date_default_timezone_set('America/Los_Angeles');
foreach (['2028-02-29T23:59:59Z'=>['2028-02-01',false], '2028-03-01T00:00:00Z'=>['2028-03-01',true],
          '2028-03-07T23:59:59Z'=>['2028-03-01',true], '2028-03-08T00:00:00Z'=>['2028-03-01',false]] as $utc=>[$month,$due]) {
    planner_check(patch_planner_month(strtotime($utc)) === $month && patch_planner_due(strtotime($utc)) === $due, $utc);
}
foreach ([[['broad','canary','early','canary'],['canary','early','broad']], [['exclude','broad','early'],['early','broad']],
          [['early'],['early']], [['exclude'],[]], [[],[]]] as [$occupied,$expected]) {
    planner_check(patch_planner_ring_order($occupied) === $expected, 'stage order '.json_encode($occupied));
}
foreach ([[[],null], [['23'],23], [[23,24],null]] as [$enabled,$expected]) {
    planner_check(patch_planner_window_id($enabled) === $expected, 'enabled client windows '.json_encode($enabled));
}
foreach ([['Drivers'],['FeaturePacks'],['Feature Updates'],['Upgrades']] as $classes) {
    planner_check(patch_planner_review_classes($classes), 'review '.implode(',', $classes));
}
planner_check(!patch_planner_review_classes(['SecurityUpdates','CriticalUpdates','UpdateRollups']), 'ordinary classes');
$computers = [['id'=>1,'client_id'=>1], ['id'=>2,'client_id'=>1,'site_id'=>8], ['id'=>3,'client_id'=>2]];
$policies = ['client:1'=>[['doc'=>['patch_settings'=>['auto_approve'=>['Drivers']]]]],
    'device:1'=>[['doc'=>['patch_settings'=>['auto_approve'=>['CriticalUpdates']]]]]];
$scopes = patch_planner_review_scopes($computers, $policies);
planner_check(isset($scopes['global:'], $scopes['client:1'], $scopes['site:8'], $scopes['device:2']), 'one inherited driver approval flags its scopes');
planner_check(!isset($scopes['client:2']) && !isset($scopes['device:1']), 'unrelated client and device override do not inherit the warning');
$recent = [['kb_list'=>'KB5001001,kb5001002,KB5001001'], ['kb_list'=>' KB5001002 '], ['kb_list'=>'KB50010020'], ['kb_list'=>'']];
$pending = json_encode([['kb'=>'kb5001001'], ['kb'=>'KB5001002'], ['kb'=>'KB5001002'], ['kb'=>'broken']], JSON_THROW_ON_ERROR);
planner_check(patch_failed_install_count($recent, $pending) === 2, 'count targets once and match whole KB numbers');
planner_check(patch_failed_install_count($recent, '[{"kb":"KB9999999"}]') === 0, 'cleared or superseded KBs');
planner_check(patch_failed_install_count([], $pending) === 0 && patch_failed_install_count($recent, '[]') === 0, 'empty evidence');
planner_check(patch_failed_install_count($recent, null) === 0 && patch_failed_install_count($recent, 'null') === 0, 'no pending list');
$offers = array_map(static fn(int $n): array => ['kb'=>'KB'.(6000000+$n)], range(1, 500));
planner_check(patch_failed_install_count([['kb_list'=>'KB6000500']], json_encode($offers)) === 1, 'last KB on a full scan');
echo "$checks patch planner checks passed\n";
