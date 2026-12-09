<?php
/**
 * Built-in Script Catalog — hermetic unit tests (Script Library v1.3). CLI only.
 *
 *   php portal/tests/script_catalog_test.php
 *
 * DB-free for every pure helper (catalog content, validation, fingerprints, status, plan). The one DB
 * function, mp_catalog_import(), runs against a THROWAWAY in-memory SQLite database (never MySQL, never a
 * config.php, never the network). Exit 0 = all pass. If pdo_sqlite is unavailable the import section is
 * skipped locally but FAILS under CI=true — a guard that silently skips protects nothing.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/**
 * Tenancy-seam double, declared BEFORE the lib so mp_catalog_import() finds it.
 *
 * `scripts` is a tenant-scoped table, so the import's two statements go through tenant_prepare()
 * (lib/tenancy.php). In the portal, public/script_catalog.php loads lib/auth.php — and therefore the
 * real seam — long before it calls the import, so a request with no tenant in scope is REFUSED before
 * the driver is touched. This suite is deliberately database-free and bootstrap-free (it imports into
 * a throwaway in-memory SQLite), and requiring tenancy.php here would pull bootstrap.php in behind it,
 * which exits 'Configuration missing' wherever config.php is absent — i.e. in CI. So it supplies the
 * one seam function the lib calls. The source assertion at the end of this file is what proves the
 * real call sites still route through the seam; this double only keeps the import testable.
 */
function tenant_prepare(PDO $pdo, string $sql, ?int $tenantId = null): PDOStatement
{
    // SQLite exercises the transaction/CAS behavior but has no FOR UPDATE syntax. Production and the
    // real-MySQL tenancy suite execute the exact locking SQL; remove only that unsupported terminal token.
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
        $sql = preg_replace('/\s+FOR\s+UPDATE\s*$/i', '', $sql) ?? $sql;
    }
    return $pdo->prepare($sql);
}

require_once __DIR__ . '/../lib/script_catalog.php';

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

/* ── 1. Catalog content invariants ────────────────────────────────────────────────────────────── */
$cat = mp_builtin_script_catalog();
t('catalog has exactly 75 entries', count($cat) === 75);
t('catalog passes its own validation', mp_catalog_validate($cat) === []);

$byCat = [];
foreach ($cat as $e) $byCat[$e['category']][] = $e;
t('all four categories are populated', count($byCat) === 4
    && !empty($byCat['maintenance']) && !empty($byCat['diagnostics'])
    && !empty($byCat['remediation']) && !empty($byCat['security']));
t('category counts are pinned at 20/24/23/8',
    count($byCat['maintenance']) === 20 && count($byCat['diagnostics']) === 24
    && count($byCat['remediation']) === 23 && count($byCat['security']) === 8);

$byKey = array_column($cat, null, 'key');
require_once __DIR__.'/../lib/script_catalog_pins.php';
$tempBody = $byKey['maint_clear_temp']['body'];
$tempProfile = mp_catalog_self_heal_profile('maint_clear_temp');
t('temp keeps its reviewed profile', array_map(static fn($k)=>$tempProfile[$k],
    ['cooldown_min','max_per_day','verification_timeout_min','circuit_failure_limit','circuit_window_min','tenant_hourly_cap'])
    === [360,2,15,2,1440,10]);
t('temp cleanup uses no path delete, recursive cmdlet or environment temp root',
    !preg_match('/Remove-Item|-Recurse\b|\$env:(?:TEMP|TMP)\b|GetTempPath/i', $tempBody));
foreach (['maint_clear_temp', 'fix_compact_os', 'diag_compact_os_due', 'undo_compact_os'] as $key) {
    $body = $byKey[$key]['body'] ?? null;
    t("$key is ASCII with its current literal pin", is_string($body) && isset(MP_SCRIPT_CATALOG_PINS[$key])
        && !preg_match('/[^\x09\x0a\x20-\x7e]/', str_replace("\r\n", "\n", $body))
        && hash_equals(MP_SCRIPT_CATALOG_PINS[$key], hash('sha256', str_replace(["\r\n", "\r"], "\n", $body))));
}
$recyclePins = [
    'd'=>'eeb8b6ddccbaf5d1f4d772c5b7cfd5cbf720a55defd031a481eb275bb017815f',
    'e'=>'1c4e589d170f8ea0d640e8483ae5c2f5adb8cbadcb1ef85241f1ba7528b6ed80',
    'f'=>'1ccd7257244f7551f9e048773c6f9a63136d009631a41e05d8f81709b1873d28',
    'g'=>'47b89b69a1b9b644cc457587a09e60495ef9b9ab56662c91a3bc863e784b582e',
    'h'=>'7628202c5de498616810585df4cb564b384b8c685300fe337fe3ba6df8cb9bb8',
];
foreach ($recyclePins as $drive=>$hash) {
    $key = 'maint_recycle_cleanup_'.$drive;
    t("$key retains its reviewed body and pin", MP_SCRIPT_CATALOG_PINS[$key] === $hash
        && hash('sha256', str_replace("\r\n", "\n", $byKey[$key]['body'])) === $hash);
}
$newKeys = [
    'maint_milepost_disposable_staging_cleanup',
    'diag_compact_os_due', 'fix_compact_os', 'undo_compact_os',
    'diag_component_store_checkhealth', 'diag_time_sync_status',
    'diag_print_subsystem_health', 'diag_wu_error_history',
    'fix_ensure_bits_running', 'fix_ensure_wuauserv_running',
];
t('Slice 1 and CompactOS include the ten reviewed keys',
    array_diff($newKeys, array_keys($byKey)) === [] && count(array_intersect($newKeys, array_keys($byKey))) === 10);

$allOk = true;
foreach ($cat as $e) {
    // Human-authored, runnable-on-the-agent content only.
    if (!in_array($e['language'], ['powershell', 'cmd'], true)) $allOk = false;
    // Name prefix must match the category label family (groups the imported library list).
    $prefix = ['maintenance' => 'Maintenance — ', 'diagnostics' => 'Diagnostics — ',
               'remediation' => 'Repair — ', 'security' => 'Security — '][$e['category']];
    if (in_array($e['key'], ['undo_start_spooler','undo_compact_os'], true) && $e['category'] === 'remediation') $prefix = 'Undo — ';
    if (in_array($e['key'], ['diag_print_jobs_stuck','diag_restart_overdue','diag_compact_os_due','diag_restart_signal_state','diag_system_drive_cleanup_due'], true) && $e['category'] === 'diagnostics') $prefix = 'Check — ';
    if (strpos($e['name'], $prefix) !== 0) $allOk = false;
}
t('every entry is powershell/cmd with a category-prefixed name', $allOk);

$noPs7 = true;
foreach ($cat as $e) {
    // The agent pipes bodies to Windows PowerShell 5.1: PS7-only operators must never appear.
    if (preg_match('/\?\?|\?\./', $e['body'])) $noPs7 = false;
}
t('no PowerShell-7-only operators (??, ?.) in any body', $noPs7);

$boundedInteractive = true;
foreach ($cat as $e) {
    // Non-interactive execution: nothing may prompt.
    if (preg_match('/Read-Host|Get-Credential|Out-GridView|\bpause\b/i', $e['body'])) $boundedInteractive = false;
}
t('no interactive prompts (Read-Host etc.) in any body', $boundedInteractive);

$longRunnersDetached = true;
foreach ($cat as $e) {
    // The known >5-minute operations must launch detached (Start-Process), never inline.
    if (in_array($e['key'], ['fix_sfc_scan', 'fix_dism_restorehealth', 'maint_component_cleanup', 'fix_component_cleanup_low_disk', 'fix_compact_os', 'undo_compact_os', 'sec_defender_quick_scan'], true)
        && strpos($e['body'], 'Start-Process') === false) $longRunnersDetached = false;
}
t('long-running operations (SFC/DISM/AV scan) launch detached', $longRunnersDetached);

$profileKeys = array_keys(mp_catalog_self_heal_profiles());
$expectedProfileKeys = [
    'maint_clear_temp', 'maint_recycle_cleanup_d', 'maint_recycle_cleanup_e', 'maint_recycle_cleanup_f', 'maint_recycle_cleanup_g', 'maint_recycle_cleanup_h',
    'maint_memory_helper_restart', 'maint_cpu_helper_restart', 'maint_clear_print_queue', 'fix_restart_spooler', 'fix_restart_audiosrv', 'fix_restart_wsearch', 'fix_update_service_wuauserv', 'fix_update_service_bits', 'fix_component_cleanup_low_disk', 'fix_compact_os', 'fix_restart_overdue', 'sec_defender_update_sigs',
    'maint_memory_helper_baseline', 'maint_cpu_helper_baseline',
];
t('exactly twenty canonical scripts carry valid self-heal profiles', $profileKeys === $expectedProfileKeys);
$profileFields = [
    'triggers', 'cooldown_min', 'max_per_day', 'verification_timeout_min',
    'circuit_failure_limit', 'circuit_window_min', 'tenant_hourly_cap', 'eligible_seen_within_min',
];
$profilesStrict = true;
foreach (mp_catalog_self_heal_profiles() as $profile) {
    $actualFields = array_keys($profile); sort($actualFields);
    $wantFields = $profileFields; sort($wantFields);
    if ($actualFields !== $wantFields || mp_catalog_self_heal_profile_validate($profile) !== []) $profilesStrict = false;
}
t('all twenty profiles use the strict complete schema', $profilesStrict);
$memoryProfile = $byKey['fix_restart_wsearch']['self_heal'];
$memoryProfile['triggers'] = [['rule_key'=>'mem','metric_key'=>'mem','instance'=>'']];
t('memory recovery has one exact trigger and the service restart limits',
    mp_catalog_self_heal_profile('maint_memory_helper_restart') === $memoryProfile);
$cpuProfile = $memoryProfile;
$cpuProfile['triggers'] = [['rule_key'=>'cpu','metric_key'=>'cpu','instance'=>'']];
t('CPU recovery has only its own trigger and the same limits', mp_catalog_self_heal_profile('maint_cpu_helper_restart') === $cpuProfile
    && $byKey['maint_cpu_helper_restart']['risk_level']==='medium');
foreach (['mem'=>'memory','cpu'=>'cpu'] as $metric=>$label) {
    $key='maint_'.$label.'_helper_baseline';
    $original='maint_'.$label.'_helper_restart';
    $expected=['triggers'=>[['rule_key'=>'baseline:'.$metric,'metric_key'=>$metric,'instance'=>'']],
        'cooldown_min'=>720,'max_per_day'=>1,'verification_timeout_min'=>360,'circuit_failure_limit'=>2,
        'circuit_window_min'=>1440,'tenant_hourly_cap'=>5,'eligible_seen_within_min'=>5];
    t($key.' has its own bounded profile', mp_catalog_self_heal_profile($key)===$expected);
    $matching=array_column(array_filter($cat,static fn($e)=>$e['body']===$byKey[$original]['body']),'key');
    t($key.' shares its reviewed body only with its threshold twin', $matching===[$original,$key]);
}
t('exact Automatic-only service identities', MP_RESTART_SERVICES === [
    'Audiosrv'=>['catalog_key'=>'fix_restart_audiosrv','label'=>'Windows Audio','symptom'=>'sound'],
    'WSearch'=>['catalog_key'=>'fix_restart_wsearch','label'=>'Windows Search','symptom'=>'search'],
]);
$digests=[
    'Audiosrv'=>'e8f1aa4f78767e4052cc952f32a166769f5d7621cb58c5b629870a93d9f5437c',
    'WSearch'=>'365170abc239fdafa17e28ed665abf1d2217351d54f141f8dfd11bf20b10435f',
];
$forms=[];
$orderedKeys=array_column($cat,'key');
t('service starts follow the existing undo',array_slice($orderedKeys,array_search('undo_start_spooler',$orderedKeys,true)+1,2)
    ===array_column(MP_RESTART_SERVICES,'catalog_key'));
foreach (MP_RESTART_SERVICES as $name=>$service) {
    $entry=$byKey[$service['catalog_key']];
    $body=$entry['body'];
    $label=$service['label'];
    t($name.' catalog identity and operator description',$entry['name']==='Repair — Start '.$label
        && $entry['category']==='remediation' && $entry['language']==='powershell' && $entry['risk_level']==='medium'
        && $entry['description']==="Starts $label if it has stopped and is set to start automatically. Restarts it only if it does not come up. Never changes its startup setting and never stops another service. Changes nothing if the service is missing or is not set to Automatic.");
    t($name.' exact reviewed bytes, no tokens',hash('sha256',$body)===$digests[$name]
        && !preg_match('/__\w+__|\{\{|\$args\b|param/i',$body));
    $forms[]=strtr($body,[$name=>'__SERVICE__',$service['label']=>'__LABEL__']);
    $expectedProfile=$byKey['fix_restart_spooler']['self_heal'];
    $expectedProfile['triggers']=[['rule_key'=>'svc_running:'.$name,'metric_key'=>'svc_running','instance'=>$name]];
    t($name.' exact trigger and Spooler limits',$entry['self_heal']===$expectedProfile);
    $row=$entry+['tenant_id'=>1,'platform'=>'powershell','catalog_key'=>$entry['key'],'catalog_imported_at'=>'2026-11-18 00:00:00',
        'catalog_revision'=>mp_catalog_revision($entry),'review_required'=>1,'generated_by_ai'=>0,'ai_review_status'=>'none'];
    t($name.' import resolves to its exact profile',mp_catalog_self_heal_profile_for_script($row)['catalog_key']===$entry['key']
        && mp_catalog_self_heal_profile_for_script(array_replace($row,['catalog_revision'=>str_repeat('0',64)]))===null);
}
t('service bodies differ only in literal identity',$forms[0]===$forms[1]);
// Every approved name/label pair already satisfies both patterns. With the closed map in place,
// no input can isolate either regex. The Node renderer test pins both preg_match terms independently.
foreach ([['Audiosrv;','Windows Audio'],['WSearch','Windows Search$'],['Bits','Windows Audio'],['Audiosrv','Windows Search'],
          [str_repeat('A',33),'Windows Audio'],['Audiosrv',str_repeat('A',41)]] as [$name,$label]) {
    $refused=false;
    try { mp_catalog_service_restart_body($name,$label); } catch (InvalidArgumentException) { $refused=true; }
    t('renderer refuses unsafe or unlisted inputs',$refused);
}
$queueProfile=mp_catalog_self_heal_profile('maint_clear_print_queue');
$restartProfile = $queueProfile;
$restartProfile['triggers'] = [['rule_key'=>'custom_restart_overdue_days:Windows','metric_key'=>'custom_restart_overdue_days','instance'=>'Windows']];
$restartProfile['verification_timeout_min'] = 720;
t('restart has exactly its single trigger and reviewed circuit, frequency, freshness and verification limits',
    mp_catalog_self_heal_profile('fix_restart_overdue') === $restartProfile);
t('restart check is low risk, read only, and suggests an hourly interval', $byKey['diag_restart_overdue']['risk_level'] === 'low'
    && mp_catalog_self_heal_profile('diag_restart_overdue') === null && $byKey['diag_restart_overdue']['name'] === 'Check — Restart overdue'
    && mp_catalog_schedule_hint_for($byKey['diag_restart_overdue']['name']) === ['recurrence'=>'interval','interval_min'=>60]);
t('restart remediation is high risk with operator-visible name', $byKey['fix_restart_overdue']['risk_level'] === 'high'
    && $byKey['fix_restart_overdue']['name'] === 'Repair — Restart computer (restart overdue)');
$cleanupProfile = $queueProfile;
$cleanupProfile['triggers'] = [['rule_key'=>'custom_component_cleanup_due:C:','metric_key'=>'custom_component_cleanup_due','instance'=>'C:']];
$cleanupProfile['cooldown_min'] = 10080;
$cleanupProfile['verification_timeout_min'] = 240;
t('component cleanup has its exact trigger and limits', mp_catalog_self_heal_profile('fix_component_cleanup_low_disk') === $cleanupProfile);
$check = $byKey['diag_system_drive_cleanup_due'];
t('component cleanup check is read-only and hourly', $check['risk_level'] === 'low' && $check['name'] === 'Check — System drive cleanup due'
    && mp_catalog_self_heal_profile($check['key']) === null && mp_catalog_schedule_hint_for($check['name']) === ['recurrence'=>'interval','interval_min'=>60]);
t('component cleanup has its reviewed library name and risk', $byKey['fix_component_cleanup_low_disk']['risk_level'] === 'medium'
    && $byKey['fix_component_cleanup_low_disk']['name'] === 'Repair — Component store cleanup (system drive low)');
t('the destructive print repair has one trigger and the reviewed limits', $queueProfile === [
    'triggers'=>[['rule_key'=>'custom_print_jobs_stuck:Spooler','metric_key'=>'custom_print_jobs_stuck','instance'=>'Spooler']],
    'cooldown_min'=>1440,'max_per_day'=>1,'verification_timeout_min'=>60,'circuit_failure_limit'=>2,
    'circuit_window_min'=>1440,'tenant_hourly_cap'=>1,'eligible_seen_within_min'=>5]);
t('the read-only check has no repair profile', $byKey['diag_print_jobs_stuck']['risk_level']==='low'
    && $byKey['diag_print_jobs_stuck']['name']==='Check — Stuck print jobs' && mp_catalog_self_heal_profile('diag_print_jobs_stuck')===null);
t('disk self-healing is scoped to the two exact C: rule keys',
    array_column(mp_catalog_self_heal_profile('maint_clear_temp')['triggers'], 'rule_key')
        === ['disk_pct:C:', 'disk_free_gb:C:']);
t('the continuously-running Spooler profile uses its exact service rule identity',
    mp_catalog_self_heal_profile('fix_restart_spooler')['triggers'][0]['rule_key'] === 'svc_running:Spooler');
t('Manual BITS and Windows Update repairs are never self-healing recommendations',
    mp_catalog_self_heal_profile('fix_ensure_bits_running') === null
    && mp_catalog_self_heal_profile('fix_ensure_wuauserv_running') === null);
t('Defender verification allows the 360-minute alert dwell to clear',
    mp_catalog_self_heal_profile('sec_defender_update_sigs')['verification_timeout_min'] === 390);
t('Spooler and disk repairs use a 15-minute verification timeout',
    mp_catalog_self_heal_profile('maint_clear_temp')['verification_timeout_min'] === 15
    && mp_catalog_self_heal_profile('fix_restart_spooler')['verification_timeout_min'] === 15);

$serviceBodiesSafe = true;
foreach (['fix_ensure_bits_running', 'fix_ensure_wuauserv_running'] as $key) {
    $body = $byKey[$key]['body'];
    if (stripos($body, 'Restart-Service') !== false || stripos($body, 'Set-Service') !== false
        || stripos($body, 'Start-Process') !== false || stripos($body, 'WaitForStatus') === false) {
        $serviceBodiesSafe = false;
    }
}
t('new service repairs only start a stopped service and wait synchronously', $serviceBodiesSafe);
t('Manual-service repair descriptions say idle Stopped is not a self-healing signal',
    str_contains($byKey['fix_ensure_bits_running']['description'], 'idle is normal')
    && str_contains($byKey['fix_ensure_wuauserv_running']['description'], 'idle is normal'));
$stagingBody = $byKey['maint_milepost_disposable_staging_cleanup']['body'];
t('staging cleanup selects only exact disposable direct-child names older than seven days',
    str_contains($stagingBody, "^\\.staging-[a-f0-9]{32}$")
    && str_contains($stagingBody, 'AddDays(-7)') && str_contains($stagingBody, 'Select-Object -First 20'));
$childReparseCheck = strpos($stagingBody, '($child.Attributes -band [IO.FileAttributes]::ReparsePoint)');
$childDescent = strpos($stagingBody, '$stack.Push($childFull)');
t('staging cleanup checks reparse points before explicit descent and never recursively deletes',
    str_contains($stagingBody, 'System.Collections.Stack')
    && $childReparseCheck !== false && $childDescent !== false && $childReparseCheck < $childDescent
    && !preg_match('/Remove-Item[^\r\n]*-Recurse/i', $stagingBody)
    && !preg_match('/Get-ChildItem[^\r\n]*-Recurse/i', $stagingBody));
t('staging cleanup never names protected retained MSI or Agent cache paths as deletion targets',
    stripos($stagingBody, 'milepost-agent-') === false
    && stripos($stagingBody, 'Agent\\update') === false && stripos($stagingBody, 'Agent\\deploy') === false);

/* ── 2. Validation catches malformed catalogs ─────────────────────────────────────────────────── */
$good = ['key' => 'x_ok_entry', 'category' => 'maintenance', 'name' => 'Maintenance — X',
         'language' => 'powershell', 'risk_level' => 'low', 'description' => 'd', 'body' => 'b'];
t('a minimal valid entry validates', mp_catalog_validate([$good]) === []);
t('missing field is caught',        mp_catalog_validate([array_diff_key($good, ['body' => 1])]) !== []);
t('bad language is caught',         mp_catalog_validate([['language' => 'bash'] + $good]) !== []);
t('bad risk is caught',             mp_catalog_validate([['risk_level' => 'extreme'] + $good]) !== []);
t('bad category is caught',         mp_catalog_validate([['category' => 'nope'] + $good]) !== []);
t('bad key shape is caught',        mp_catalog_validate([['key' => 'Bad Key!'] + $good]) !== []);
t('catalog keys reject a trailing newline instead of accepting a prefix match',
    mp_catalog_validate([['key' => "x_bad\n"] + $good]) !== []);
t('an explicit platform must exactly match language',
    mp_catalog_validate([['platform' => 'powershell'] + $good]) === []
    && mp_catalog_validate([['platform' => 'cmd'] + $good]) !== []);
t('a 64-hex key is reserved and refused',
    mp_catalog_validate([['key' => str_repeat('a', 64)] + $good]) !== []);
t('duplicate keys are caught',      mp_catalog_validate([$good, $good]) !== []);
t('overlong name is caught',        mp_catalog_validate([['name' => str_repeat('n', 161)] + $good]) !== []);
$sameNameDifferentCase = ['key' => 'x_second', 'name' => 'maintenance — x'] + $good;
t('duplicate names are caught case-insensitively', mp_catalog_validate([$good, $sameNameDifferentCase]) !== []);

$validProfile = mp_catalog_self_heal_profile('sec_defender_update_sigs');
t('a complete canonical profile validates', is_array($validProfile) && mp_catalog_self_heal_profile_validate($validProfile) === []);
$profileExtra = $validProfile; $profileExtra['eligible'] = true;
t('profile validation rejects unknown keys', mp_catalog_self_heal_profile_validate($profileExtra) !== []);
$profileMissing = $validProfile; unset($profileMissing['tenant_hourly_cap']);
t('profile validation rejects missing safety fields', mp_catalog_self_heal_profile_validate($profileMissing) !== []);
$profileStringInt = $validProfile; $profileStringInt['cooldown_min'] = '120';
t('profile validation rejects numeric strings', mp_catalog_self_heal_profile_validate($profileStringInt) !== []);
$profileBroad = $validProfile; $profileBroad['triggers'][0]['rule_key'] = 'svc_running';
t('profile validation rejects non-exact trigger keys', mp_catalog_self_heal_profile_validate($profileBroad) !== []);
$profileExtraTriggerField = $validProfile; $profileExtraTriggerField['triggers'][0]['wildcard'] = true;
t('profile validation rejects extra trigger fields', mp_catalog_self_heal_profile_validate($profileExtraTriggerField) !== []);
$profileShortCircuit = $validProfile; $profileShortCircuit['verification_timeout_min'] = 390; $profileShortCircuit['circuit_window_min'] = 60;
t('profile validation requires circuit window to cover verification', mp_catalog_self_heal_profile_validate($profileShortCircuit) !== []);
$badProfileEntry = $good; $badProfileEntry['self_heal'] = $profileBroad;
t('whole-catalog validation rejects malformed optional metadata', mp_catalog_validate([$badProfileEntry]) !== []);

/* ── 3. Fingerprint + status semantics ────────────────────────────────────────────────────────── */
$e1 = $good;
t('fingerprint is 64-hex', preg_match('/^[0-9a-f]{64}$/', mp_catalog_fingerprint($e1)) === 1);
t('fingerprint ignores CRLF vs LF', mp_catalog_fingerprint(['body' => "a\r\nb"] + $e1) === mp_catalog_fingerprint(['body' => "a\nb"] + $e1));
t('fingerprint changes with the body', mp_catalog_fingerprint(['body' => 'other'] + $e1) !== mp_catalog_fingerprint($e1));
t('fingerprint ignores the description', mp_catalog_fingerprint(['description' => 'changed'] + $e1) === mp_catalog_fingerprint($e1));

$revisionEntry = array_merge($e1, [
    'description' => "line one\nline two",
    'body' => "Write-Output 1\nWrite-Output 2",
    'self_heal' => $validProfile,
]);
$revision = mp_catalog_revision($revisionEntry);
t('catalog revision is deterministic lowercase SHA-256',
    preg_match('/^[0-9a-f]{64}$/D', $revision) === 1
    && mp_catalog_revision($revisionEntry) === $revision);
$revisionCrLf = array_merge($revisionEntry, [
    'description' => "line one\r\nline two",
    'body' => "Write-Output 1\rWrite-Output 2",
]);
t('catalog revision normalizes CRLF and bare CR throughout string material',
    mp_catalog_revision($revisionCrLf) === $revision);
$revisionProfileReordered = $revisionEntry;
$revisionProfileReordered['self_heal'] = array_reverse($validProfile, true);
$revisionProfileReordered['self_heal']['triggers'][0] = array_reverse($validProfile['triggers'][0], true);
t('catalog revision sorts associative profile keys without reordering lists',
    mp_catalog_revision($revisionProfileReordered) === $revision);
$revisionSensitivity = true;
foreach (['key', 'category', 'name', 'description', 'language', 'risk_level', 'body'] as $field) {
    $changed = $revisionEntry;
    $changed[$field] = (string)($changed[$field] ?? $changed['language']) . '_changed';
    if (mp_catalog_revision($changed) === $revision) $revisionSensitivity = false;
}
$changedProfile = $revisionEntry;
$changedProfile['self_heal']['tenant_hourly_cap']++;
t('catalog revision binds every copied field and the complete safety profile',
    $revisionSensitivity && mp_catalog_revision($changedProfile) !== $revision);
t('catalog revision derives platform from language rather than invalid optional input',
    mp_catalog_revision(array_merge($revisionEntry, ['platform' => 'cmd'])) === $revision);
$orderedProfileEntry = $revisionEntry;
$orderedProfileEntry['self_heal'] = mp_catalog_self_heal_profile('maint_clear_temp');
$reversedTriggerEntry = $orderedProfileEntry;
$reversedTriggerEntry['self_heal']['triggers'] = array_reverse($orderedProfileEntry['self_heal']['triggers']);
t('catalog revision preserves list order while normalizing associative objects',
    mp_catalog_revision($reversedTriggerEntry) !== mp_catalog_revision($orderedProfileEntry));
t('import timestamps accept only exact valid UTC DATETIME wire values',
    mp_catalog_imported_at_valid('2026-08-21 12:34:56')
    && !mp_catalog_imported_at_valid('')
    && !mp_catalog_imported_at_valid('2026-02-30 12:34:56')
    && !mp_catalog_imported_at_valid('2026-08-21T12:34:56Z'));

$canonicalEntry = $byKey['sec_defender_update_sigs'];
$canonicalRow = [
    'tenant_id' => 7, 'name' => $canonicalEntry['name'], 'description' => $canonicalEntry['description'],
    'language' => $canonicalEntry['language'],
    'platform' => $canonicalEntry['language'], 'body' => $canonicalEntry['body'],
    'risk_level' => $canonicalEntry['risk_level'], 'generated_by_ai' => 0,
    'ai_review_status' => 'none', 'review_required' => 0,
    'catalog_key' => $canonicalEntry['key'],
    'catalog_revision' => mp_catalog_revision($canonicalEntry),
    'catalog_imported_at' => '2026-08-21 12:34:56',
];
$resolvedProfile = mp_catalog_self_heal_profile_for_script($canonicalRow);
t('canonical imported script resolves its approved profile without returning a body',
    is_array($resolvedProfile) && $resolvedProfile['catalog_key'] === 'sec_defender_update_sigs'
    && $resolvedProfile['catalog_revision'] === mp_catalog_revision($canonicalEntry)
    && $resolvedProfile['catalog_name'] === $canonicalEntry['name'] && !array_key_exists('body', $resolvedProfile));
t('global, unprovenanced, wrong-key, stale, and malformed provenance is ineligible',
    mp_catalog_self_heal_profile_for_script(array_merge($canonicalRow, ['tenant_id' => null])) === null
    && mp_catalog_self_heal_profile_for_script(array_diff_key($canonicalRow,
        ['catalog_key' => true, 'catalog_revision' => true, 'catalog_imported_at' => true])) === null
    && mp_catalog_self_heal_profile_for_script(array_merge($canonicalRow, ['catalog_key' => 'fix_restart_spooler'])) === null
    && mp_catalog_self_heal_profile_for_script(array_merge($canonicalRow, ['catalog_revision' => str_repeat('0', 64)])) === null
    && mp_catalog_self_heal_profile_for_script(array_merge($canonicalRow, ['catalog_imported_at' => 'not-a-date'])) === null);
t('hand-edited body is ineligible for self-healing',
    mp_catalog_self_heal_profile_for_script(['body' => $canonicalRow['body'] . "\n# drift"] + $canonicalRow) === null);
t('renamed or re-described imported copy is ineligible for self-healing',
    mp_catalog_self_heal_profile_for_script(array_merge($canonicalRow, ['name' => 'Local rename'])) === null
    && mp_catalog_self_heal_profile_for_script(array_merge($canonicalRow, ['description' => 'Local edit'])) === null);
t('AI provenance is ineligible for self-healing',
    mp_catalog_self_heal_profile_for_script(['generated_by_ai' => 1] + $canonicalRow) === null
    && mp_catalog_self_heal_profile_for_script(['generated_by_ai' => 'not-a-number'] + $canonicalRow) === null);
t('wrong risk, platform, review state, or review flag is ineligible',
    mp_catalog_self_heal_profile_for_script(['risk_level' => 'medium'] + $canonicalRow) === null
    && mp_catalog_self_heal_profile_for_script(['platform' => 'cmd'] + $canonicalRow) === null
    && mp_catalog_self_heal_profile_for_script(['ai_review_status' => 'approved'] + $canonicalRow) === null
    && mp_catalog_self_heal_profile_for_script(['review_required' => 1] + $canonicalRow) === null);
$recommendedNames = [];
foreach ($cat as $entry) if (mp_catalog_automation_recommended_for($entry['name'])) $recommendedNames[] = $entry['name'];
t('the read-only print check suggests its 15-minute schedule',
    mp_catalog_schedule_hint_for($byKey['diag_print_jobs_stuck']['name']) === ['recurrence'=>'interval','interval_min'=>15]);
t('automation recommendation is limited to the twenty canonical names',
    $recommendedNames === array_map(static fn(string $key): string => $byKey[$key]['name'], $expectedProfileKeys)
    && !mp_catalog_automation_recommended_for($byKey['fix_network_reset']['name'])
    && !mp_catalog_automation_recommended_for($byKey['fix_ensure_bits_running']['name'])
    && !mp_catalog_automation_recommended_for($byKey['fix_ensure_wuauserv_running']['name']));

$rowSame = ['id' => 7, 'name' => $e1['name'], 'description' => $e1['description'],
    'language' => $e1['language'], 'platform' => $e1['language'], 'body' => $e1['body'],
    'risk_level' => $e1['risk_level'], 'generated_by_ai' => 0, 'ai_review_status' => 'none',
    'review_required' => 0, 'version' => 3,
    'catalog_key' => null, 'catalog_revision' => null, 'catalog_imported_at' => null];
$linkedSame = array_merge($rowSame, [
    'tenant_id' => 7, 'catalog_key' => $e1['key'], 'catalog_revision' => mp_catalog_revision($e1),
    'catalog_imported_at' => '2026-08-21 12:34:56',
]);
t('no row → not_imported',            mp_catalog_entry_status($e1, null) === 'not_imported');
t('exact unlinked row → legacy_exact', mp_catalog_entry_status($e1, $rowSame) === 'legacy_exact');
t('exact linked row → up_to_date',     mp_catalog_entry_status($e1, $linkedSame) === 'up_to_date');
t('linked drift or stale revision → differs',
    mp_catalog_entry_status($e1, array_merge($linkedSame, ['body' => 'edited'])) === 'differs'
    && mp_catalog_entry_status($e1, array_merge($linkedSame, ['catalog_revision' => str_repeat('0', 64)])) === 'differs');
t('unlinked local drift → conflict_name',
    mp_catalog_entry_status($e1, array_merge($rowSame, ['body' => 'edited'])) === 'conflict_name');
t('partial or wrong-key provenance → conflict_provenance',
    mp_catalog_entry_status($e1, array_merge($rowSame, ['catalog_key' => $e1['key']])) === 'conflict_provenance'
    && mp_catalog_entry_status($e1, array_merge($linkedSame, ['catalog_key' => 'x_second'])) === 'conflict_provenance');
t('AI-generated same-name row → conflict_ai (refused)', mp_catalog_entry_status($e1, ['generated_by_ai' => 1] + $rowSame) === 'conflict_ai');

$sharedRow = ['id' => 70, 'tenant_id' => null] + $rowSame;
$ownRow = ['id' => 71, 'tenant_id' => 7] + $rowSame;
$foreignRow = ['id' => 75, 'tenant_id' => 8] + $rowSame;
$ownedIndex = mp_catalog_owned_rows_index([$sharedRow, $foreignRow, $ownRow], 7);
t('copy-on-import target indexes ignore shared and foreign rows',
    isset($ownedIndex['by_name'][$e1['name']]) && (int)$ownedIndex['by_name'][$e1['name']]['id'] === 71
    && $ownedIndex['by_key'] === [] && count($ownedIndex['by_name']) === 1);
t('a shared row alone is never an import update target',
    mp_catalog_owned_rows_index([$sharedRow], 7) === ['by_key' => [], 'by_name' => []]);

/* ── 4. Import plan ───────────────────────────────────────────────────────────────────────────── */
$e2 = ['key' => 'x_second', 'name' => 'Maintenance — Y'] + $good;
$existing = ['by_key' => [$e1['key'] => array_merge($linkedSame, ['body' => 'edited'])],
    'by_name' => [$e1['name'] => array_merge($linkedSame, ['body' => 'edited'])]]; // e1 drifted; e2 absent
$plan = mp_catalog_import_plan([$e1, $e2], ['x_ok_entry', 'x_second', 'x_second', 'ghost'], $existing);
t('drifted selection plans a version-CAS update', count($plan['update']) === 1
    && $plan['update'][0][1] === 7 && $plan['update'][0][2] === 3);
t('absent selection plans a create',   count($plan['create']) === 1 && $plan['create'][0]['key'] === 'x_second');
t('unknown key skips with reason',     in_array(['ghost', 'unknown_key'], $plan['skip'], true));
t('duplicate selection is deduplicated', count($plan['create']) + count($plan['update']) + count($plan['claim']) === 2);
$planAi = mp_catalog_import_plan([$e1], ['x_ok_entry'], [$e1['name'] => ['generated_by_ai' => 1] + $rowSame]);
t('AI-name conflict skips, never updates', $planAi['update'] === [] && $planAi['create'] === [] && $planAi['skip'][0][1] === 'conflict_ai');
$planClaim = mp_catalog_import_plan([$e1], ['x_ok_entry'], [$e1['name'] => $rowSame]);
t('exact unprovenanced row plans a provenance-only claim',
    count($planClaim['claim']) === 1 && $planClaim['create'] === [] && $planClaim['update'] === []);
$planConflict = mp_catalog_import_plan([$e1], ['x_ok_entry'], [$e1['name'] => array_merge($rowSame, ['body' => 'local'])]);
t('unprovenanced local edits are refused rather than silently adopted',
    $planConflict['claim'] === [] && $planConflict['update'] === [] && $planConflict['skip'][0][1] === 'conflict_name');
$planUp = mp_catalog_import_plan([$e1], ['x_ok_entry'], [
    'by_key' => [$e1['key'] => $linkedSame], 'by_name' => [$e1['name'] => $linkedSame],
]);
t('up-to-date selection skips as up_to_date', $planUp['skip'][0][1] === 'up_to_date' && $planUp['create'] === [] && $planUp['update'] === []);
t('up-to-date selection also carries an exact in-transaction verification tuple',
    count($planUp['verify']) === 1 && $planUp['verify'][0][1] === 7 && $planUp['verify'][0][2] === 3);
$ambiguousName = array_merge($linkedSame, ['id' => 8, 'catalog_key' => 'x_second']);
$planAmbiguous = mp_catalog_import_plan([$e1], ['x_ok_entry'], [
    'by_key' => [$e1['key'] => $linkedSame], 'by_name' => [$e1['name'] => $ambiguousName],
]);
t('different key and name targets are refused as ambiguous provenance',
    $planAmbiguous['create'] === [] && $planAmbiguous['update'] === [] && $planAmbiguous['claim'] === []
    && $planAmbiguous['skip'][0][1] === 'conflict_provenance');

/* ── 5. The import path source must never touch activation/dispatch surfaces ──────────────────── */
// Two scopes, deliberately:
//   • php_strip_whitespace removes comments — the boundary DOCUMENTATION in the lib header may (and
//     does) name the forbidden tables; the CODE must not.
//   • The scan starts AFTER the catalog definition (at mp_catalog_validate) — the PowerShell BODIES
//     legitimately contain words like "jobs" ("BITS transfer jobs") and "Update services"; the
//     invariant is about the import machinery, which lives entirely below the catalog function.
$libSrc = (string)php_strip_whitespace(__DIR__ . '/../lib/script_catalog.php');
$cut    = strpos($libSrc, 'function mp_catalog_validate');
$machinery = $cut !== false ? substr($libSrc, $cut) : '';
t('the machinery section was located for scanning', $machinery !== '');

// Every SQL statement the lib prepares must target the scripts table and nothing else.
// The pattern accepts BOTH shapes — a raw `$pdo->prepare('…')` and the Phase 7 seam call
// `tenant_prepare($pdo, '…')` — so routing the import through the tenancy seam cannot make the
// statements invisible to this scan. Broadening what the scan FINDS, never what it ASSERTS: a
// statement that matched neither shape would leave $sqlOk false via the `> 0` check below, which is
// what stops the invariant from being switched off by renaming the call.
$sqlOk = preg_match_all(
    '/(?:->\s*prepare|\btenant_prepare)\s*\(\s*(?:\$\w+\s*,\s*)?(?<q>[\'"])(?<sql>.*?)\k<q>/s',
    $machinery, $mm) > 0;
foreach ($mm['sql'] ?? [] as $sql) {
    if (!preg_match('/^\s*(INSERT\s+INTO\s+scripts\b|UPDATE\s+scripts\b|SELECT\s+\*\s+FROM\s+scripts\b)/i', $sql)) $sqlOk = false;
}
t('every prepared statement targets ONLY the scripts table', $sqlOk);
t('the machinery never references is_enabled / schedules / automations / jobs tables',
    stripos($machinery, 'is_enabled') === false && stripos($machinery, 'script_schedules') === false
    && stripos($machinery, 'automations') === false && !preg_match('/\bjobs\b/i', $machinery));
t('the lib never calls a dispatch/toggle/enable function',
    stripos($libSrc, 'script_run_on_agent') === false && stripos($libSrc, 'mp_enqueue') === false
    && stripos($libSrc, 'set_enabled') === false);

/* ── 6. mp_catalog_import() against a throwaway in-memory SQLite ──────────────────────────────── */
if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    $inCi = getenv('CI') !== false && getenv('CI') !== '';
    if ($inCi) { $FAIL++; echo "FAIL  pdo_sqlite is unavailable in CI — the import test must not skip\n"; }
    else       { echo "  --  pdo_sqlite unavailable locally; import-path tests skipped (CI enforces them)\n"; }
} else {
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->exec('CREATE TABLE scripts (
        id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER DEFAULT 1, name TEXT,
        description TEXT, language TEXT,
        platform TEXT, body TEXT, risk_level TEXT, generated_by_ai INTEGER DEFAULT 0,
        ai_review_status TEXT DEFAULT \'none\', review_required INTEGER DEFAULT 0,
        catalog_key TEXT NULL, catalog_revision TEXT NULL, catalog_imported_at TEXT NULL,
        version INTEGER DEFAULT 1, run_count INTEGER DEFAULT 0, created_by INTEGER,
        UNIQUE (tenant_id, name), UNIQUE (tenant_id, catalog_key))');

    $mk = static fn(string $k, string $n, string $risk) => ['key' => $k, 'category' => 'maintenance',
        'name' => $n, 'language' => 'powershell', 'risk_level' => $risk, 'description' => 'd', 'body' => 'Write-Output 1'];
    $eLow = $mk('imp_low', 'Maintenance — Low one', 'low');
    $eMed = $mk('imp_med', 'Maintenance — Med one', 'medium');

    $r = mp_catalog_import($pdo, mp_catalog_import_plan([$eLow, $eMed], ['imp_low', 'imp_med'], []), 42, 7);
    t('import creates both rows', $r['ok'] && $r['created'] === 2 && $r['updated'] === 0
        && $r['claimed'] === 0);

    $rows = $pdo->query('SELECT * FROM scripts ORDER BY name')->fetchAll(PDO::FETCH_ASSOC);
    t('created rows carry human provenance', count($rows) === 2
        && (int)$rows[0]['generated_by_ai'] === 0 && $rows[0]['ai_review_status'] === 'none'
        && (int)$rows[1]['generated_by_ai'] === 0 && $rows[1]['ai_review_status'] === 'none');
    t('review_required follows risk (low=0, medium=1)',
        (int)$rows[0]['review_required'] === 1 && $rows[0]['name'] === 'Maintenance — Low one' ? false : true);
    // Explicit per-row check (avoid ordering confusion): map by name.
    $byName = [];
    foreach ($rows as $rr) $byName[$rr['name']] = $rr;
    t('low-risk row has review_required=0', (int)$byName['Maintenance — Low one']['review_required'] === 0);
    t('medium-risk row has review_required=1', (int)$byName['Maintenance — Med one']['review_required'] === 1);
    t('created_by is recorded', (int)$byName['Maintenance — Low one']['created_by'] === 42);
    t('platform mirrors language', $byName['Maintenance — Low one']['platform'] === 'powershell');
    // R2 (T-3): the importing tenant is stamped onto created rows — a copied catalog script belongs
    // to the tenant that imported it, never to the column default.
    t('created rows are stamped with the importing tenant', (int)$byName['Maintenance — Low one']['tenant_id'] === 7
        && (int)$byName['Maintenance — Med one']['tenant_id'] === 7);
    t('created rows carry exact catalog key/revision/time provenance',
        $byName['Maintenance — Low one']['catalog_key'] === 'imp_low'
        && $byName['Maintenance — Low one']['catalog_revision'] === mp_catalog_revision($eLow)
        && mp_catalog_imported_at_valid($byName['Maintenance — Low one']['catalog_imported_at'])
        && $byName['Maintenance — Med one']['catalog_key'] === 'imp_med'
        && $byName['Maintenance — Med one']['catalog_revision'] === mp_catalog_revision($eMed)
        && mp_catalog_imported_at_valid($byName['Maintenance — Med one']['catalog_imported_at']));

    // A product-shipped/shared row is not an update target. Canonical bytes come from code, so import
    // creates a tenant-owned copy with the same name and leaves the shared row byte-identical.
    $pdo->exec("INSERT INTO scripts (tenant_id, name, description, language, platform, body, generated_by_ai)
        VALUES (NULL, 'Maintenance — Shared source', 'shared', 'powershell', 'powershell', 'shared body', 0)");
    $eShared = $mk('imp_shared', 'Maintenance — Shared source', 'low');
    $visibleRows = $pdo->query("SELECT *
        FROM scripts WHERE tenant_id IS NULL OR tenant_id = 7")->fetchAll(PDO::FETCH_ASSOC);
    $ownedTargets = mp_catalog_owned_rows_index($visibleRows, 7);
    $rShared = mp_catalog_import($pdo,
        mp_catalog_import_plan([$eShared], ['imp_shared'], $ownedTargets), 42, 7);
    $sharedCopies = $pdo->query("SELECT tenant_id, body, catalog_key, catalog_revision, catalog_imported_at FROM scripts
        WHERE name='Maintenance — Shared source' ORDER BY tenant_id IS NULL DESC")->fetchAll(PDO::FETCH_ASSOC);
    t('shared source imports as a tenant-owned copy and is never updated in place',
        $rShared['ok'] && $rShared['created'] === 1 && $rShared['updated'] === 0
        && count($sharedCopies) === 2 && $sharedCopies[0]['tenant_id'] === null
        && $sharedCopies[0]['body'] === 'shared body' && $sharedCopies[0]['catalog_key'] === null
        && (int)$sharedCopies[1]['tenant_id'] === 7 && $sharedCopies[1]['body'] === 'Write-Output 1'
        && $sharedCopies[1]['catalog_key'] === 'imp_shared'
        && $sharedCopies[1]['catalog_revision'] === mp_catalog_revision($eShared)
        && mp_catalog_imported_at_valid($sharedCopies[1]['catalog_imported_at']));

    // Re-import with no changes: everything up to date, zero writes.
    $existingNow = mp_catalog_owned_rows_index(
        $pdo->query('SELECT * FROM scripts WHERE tenant_id=7')->fetchAll(PDO::FETCH_ASSOC), 7);
    $r2 = mp_catalog_import($pdo, mp_catalog_import_plan([$eLow, $eMed], ['imp_low', 'imp_med'], $existingNow), 42, 7);
    t('idempotent re-import writes nothing', $r2['ok'] && $r2['created'] === 0
        && $r2['updated'] === 0 && $r2['claimed'] === 0 && count($r2['skipped']) === 2);

    // Catalog body changes → update path: version bumps, body replaced, provenance re-asserted.
    $eLow2 = array_merge($eLow, ['description' => 'd2', 'body' => 'Write-Output 2', 'risk_level' => 'medium']);
    $r3 = mp_catalog_import($pdo, mp_catalog_import_plan([$eLow2], ['imp_low'], $existingNow), 43, 7);
    $row3 = $pdo->query('SELECT * FROM scripts WHERE name=\'Maintenance — Low one\'')->fetch(PDO::FETCH_ASSOC);
    t('update path bumps version and replaces the body', $r3['ok'] && $r3['updated'] === 1
        && (int)$row3['version'] === 2 && $row3['body'] === 'Write-Output 2'
        && $row3['description'] === 'd2' && $row3['risk_level'] === 'medium'
        && (int)$row3['review_required'] === 1);
    t('update path re-asserts human and exact source provenance',
        (int)$row3['generated_by_ai'] === 0 && $row3['ai_review_status'] === 'none'
        && $row3['catalog_key'] === 'imp_low'
        && $row3['catalog_revision'] === mp_catalog_revision($eLow2)
        && mp_catalog_imported_at_valid($row3['catalog_imported_at']));

    // A hand-edited (differs) row IS overwritten — that is the documented semantic.
    $pdo->exec('UPDATE scripts SET body=\'hand edit\' WHERE name=\'Maintenance — Low one\'');
    $existsEdited = mp_catalog_owned_rows_index(
        $pdo->query('SELECT * FROM scripts WHERE tenant_id=7')->fetchAll(PDO::FETCH_ASSOC), 7);
    $r4 = mp_catalog_import($pdo, mp_catalog_import_plan([$eLow2], ['imp_low'], $existsEdited), 43, 7);
    $row4 = $pdo->query('SELECT body, version FROM scripts WHERE name=\'Maintenance — Low one\'')->fetch(PDO::FETCH_ASSOC);
    t('a drifted row is overwritten with the catalog version', $r4['ok'] && $r4['updated'] === 1 && $row4['body'] === 'Write-Output 2');

    // Stable provenance key wins over a mutable local name: the same row is restored, never duplicated.
    $medId = (int)$pdo->query("SELECT id FROM scripts WHERE tenant_id=7 AND catalog_key='imp_med'")->fetchColumn();
    $pdo->exec("UPDATE scripts SET name='Maintenance — Locally renamed', version=version+1
        WHERE tenant_id=7 AND catalog_key='imp_med'");
    $renamedIndex = mp_catalog_owned_rows_index(
        $pdo->query('SELECT * FROM scripts WHERE tenant_id=7')->fetchAll(PDO::FETCH_ASSOC), 7);
    $rRenamed = mp_catalog_import($pdo,
        mp_catalog_import_plan([$eMed], ['imp_med'], $renamedIndex), 43, 7);
    $renamedRestored = $pdo->query("SELECT id, name FROM scripts
        WHERE tenant_id=7 AND catalog_key='imp_med'")->fetch(PDO::FETCH_ASSOC);
    t('a renamed keyed copy updates in place through its stable provenance key',
        $rRenamed['ok'] && $rRenamed['updated'] === 1 && (int)$renamedRestored['id'] === $medId
        && $renamedRestored['name'] === $eMed['name']
        && (int)$pdo->query("SELECT COUNT(*) FROM scripts WHERE tenant_id=7 AND catalog_key='imp_med'")->fetchColumn() === 1);

    // Exact legacy rows are linked without changing their local bytes or version.
    $eClaim = $mk('imp_claim', 'Maintenance — Exact legacy claim', 'low');
    $claimInsert = $pdo->prepare("INSERT INTO scripts
        (tenant_id,name,description,language,platform,body,risk_level,generated_by_ai,ai_review_status,review_required,version,created_by)
        VALUES (?,?,?,?,?,?,?,0,'none',0,5,?)");
    $claimInsert->execute([7, $eClaim['name'], $eClaim['description'], $eClaim['language'], $eClaim['language'],
        $eClaim['body'], $eClaim['risk_level'], 99]);
    $claimId = (int)$pdo->lastInsertId();
    $claimIndex = mp_catalog_owned_rows_index(
        $pdo->query('SELECT * FROM scripts WHERE tenant_id=7')->fetchAll(PDO::FETCH_ASSOC), 7);
    $claimPlan = mp_catalog_import_plan([$eClaim], ['imp_claim'], $claimIndex);
    $rClaim = mp_catalog_import($pdo, $claimPlan, 43, 7);
    $claimedRow = $pdo->query("SELECT * FROM scripts WHERE id=$claimId")->fetch(PDO::FETCH_ASSOC);
    t('an exact legacy row is claimed without changing id, version, or body',
        count($claimPlan['claim']) === 1 && $rClaim['ok'] && $rClaim['created'] === 0
        && $rClaim['updated'] === 0 && $rClaim['claimed'] === 1
        && (int)$claimedRow['id'] === $claimId && (int)$claimedRow['version'] === 5
        && $claimedRow['body'] === $eClaim['body'] && $claimedRow['catalog_key'] === 'imp_claim'
        && $claimedRow['catalog_revision'] === mp_catalog_revision($eClaim)
        && mp_catalog_imported_at_valid($claimedRow['catalog_imported_at']));

    // A stale claim is all-or-nothing even when a create precedes it in the same batch.
    $eStaleClaim = $mk('imp_stale_claim', 'Maintenance — Stale legacy claim', 'low');
    $claimInsert->execute([7, $eStaleClaim['name'], $eStaleClaim['description'], $eStaleClaim['language'],
        $eStaleClaim['language'], $eStaleClaim['body'], $eStaleClaim['risk_level'], 99]);
    $staleClaimId = (int)$pdo->lastInsertId();
    $staleClaimIndex = mp_catalog_owned_rows_index(
        $pdo->query('SELECT * FROM scripts WHERE tenant_id=7')->fetchAll(PDO::FETCH_ASSOC), 7);
    $staleClaimPlan = mp_catalog_import_plan([$eStaleClaim], ['imp_stale_claim'], $staleClaimIndex);
    $eBeforeClaim = $mk('imp_before_claim', 'Maintenance — Rolled back before claim', 'low');
    array_unshift($staleClaimPlan['create'], $eBeforeClaim);
    $pdo->exec("UPDATE scripts SET version=version+1 WHERE id=$staleClaimId");
    $rStaleClaim = mp_catalog_import($pdo, $staleClaimPlan, 43, 7);
    $staleClaimRow = $pdo->query("SELECT version,catalog_key,catalog_revision,catalog_imported_at
        FROM scripts WHERE id=$staleClaimId")->fetch(PDO::FETCH_ASSOC);
    t('a stale claim rolls back earlier creates and leaves provenance unclaimed',
        !$rStaleClaim['ok'] && $rStaleClaim['created'] === 0 && $rStaleClaim['updated'] === 0
        && $rStaleClaim['claimed'] === 0
        && (int)$pdo->query("SELECT COUNT(*) FROM scripts WHERE catalog_key='imp_before_claim'")->fetchColumn() === 0
        && (int)$staleClaimRow['version'] === 6 && $staleClaimRow['catalog_key'] === null
        && $staleClaimRow['catalog_revision'] === null && $staleClaimRow['catalog_imported_at'] === null);

    $eForeignClaim = $mk('imp_foreign_claim', 'Maintenance — Foreign legacy claim', 'low');
    $claimInsert->execute([8, $eForeignClaim['name'], $eForeignClaim['description'], $eForeignClaim['language'],
        $eForeignClaim['language'], $eForeignClaim['body'], $eForeignClaim['risk_level'], 99]);
    $foreignClaimId = (int)$pdo->lastInsertId();
    $eBeforeForeignClaim = $mk('imp_before_foreign_claim', 'Maintenance — Rolled back before foreign claim', 'low');
    $foreignClaimPlan = ['create' => [$eBeforeForeignClaim], 'update' => [],
        'claim' => [[$eForeignClaim, $foreignClaimId, 5]], 'skip' => []];
    $rForeignClaim = mp_catalog_import($pdo, $foreignClaimPlan, 43, 7);
    $foreignClaimRow = $pdo->query("SELECT tenant_id,catalog_key FROM scripts WHERE id=$foreignClaimId")
        ->fetch(PDO::FETCH_ASSOC);
    t('a cross-tenant claim is refused and rolls back the full batch',
        !$rForeignClaim['ok'] && $rForeignClaim['created'] === 0 && $rForeignClaim['updated'] === 0
        && $rForeignClaim['claimed'] === 0 && (int)$foreignClaimRow['tenant_id'] === 8
        && $foreignClaimRow['catalog_key'] === null
        && (int)$pdo->query("SELECT COUNT(*) FROM scripts WHERE catalog_key='imp_before_foreign_claim'")->fetchColumn() === 0);

    // A stale/cross-tenant update target must fail honestly and roll the whole batch back. The create
    // appears first in the plan to prove the transaction removes partial work.
    $beforeAtomic = (int)$pdo->query('SELECT COUNT(*) FROM scripts')->fetchColumn();
    $eAtomic = $mk('imp_atomic', 'Maintenance — Atomic create', 'low');
    $badPlan = ['create' => [$eAtomic], 'update' => [[$eLow2, 999999, 1]], 'claim' => [], 'skip' => []];
    $rAtomic = mp_catalog_import($pdo, $badPlan, 43, 7);
    $afterAtomic = (int)$pdo->query('SELECT COUNT(*) FROM scripts')->fetchColumn();
    t('zero-row update is reported as failure and rolls back earlier creates',
        !$rAtomic['ok'] && $rAtomic['created'] === 0 && $rAtomic['updated'] === 0 && $rAtomic['claimed'] === 0
        && $afterAtomic === $beforeAtomic);

    // A legitimate concurrent edit bumps version between planning and import. The CAS must preserve
    // that newer edit and refuse the stale plan instead of silently overwriting it.
    $staleRow = $pdo->query("SELECT * FROM scripts
        WHERE tenant_id=7 AND name='Maintenance — Low one'")->fetch(PDO::FETCH_ASSOC);
    $stalePlan = mp_catalog_import_plan([$eLow2], ['imp_low'], mp_catalog_owned_rows_index([$staleRow], 7));
    $pdo->exec("UPDATE scripts SET body='newer admin edit', version=version+1
        WHERE tenant_id=7 AND name='Maintenance — Low one'");
    $rStale = mp_catalog_import($pdo, $stalePlan, 43, 7);
    $bodyAfterStale = $pdo->query("SELECT body FROM scripts
        WHERE tenant_id=7 AND name='Maintenance — Low one'")->fetchColumn();
    t('stale import plan cannot overwrite a newer tenant edit',
        count($stalePlan['verify']) === 1 && !$rStale['ok']
        && $rStale['created'] === 0 && $rStale['updated'] === 0 && $rStale['claimed'] === 0
        && $bodyAfterStale === 'newer admin edit');

    // An AI-named row survives an import attempt untouched.
    $pdo->exec('INSERT INTO scripts (tenant_id, name, description, language, platform, body, generated_by_ai, ai_review_status) VALUES (7, \'Maintenance — AI made\', \'d\', \'powershell\', \'powershell\', \'ai body\', 1, \'pending\')');
    $eAi = $mk('imp_ai', 'Maintenance — AI made', 'low');
    $existsAi = [];
    foreach ($pdo->query('SELECT * FROM scripts WHERE tenant_id=7') as $rr) $existsAi[$rr['name']] = $rr;
    $r5 = mp_catalog_import($pdo, mp_catalog_import_plan([$eAi], ['imp_ai'], $existsAi), 43, 7);
    $rowAi = $pdo->query('SELECT body, generated_by_ai, ai_review_status FROM scripts WHERE name=\'Maintenance — AI made\'')->fetch(PDO::FETCH_ASSOC);
    t('an AI-generated same-name row is refused and untouched', $r5['ok'] && $r5['created'] === 0 && $r5['updated'] === 0
        && $rowAi['body'] === 'ai body' && (int)$rowAi['generated_by_ai'] === 1 && $rowAi['ai_review_status'] === 'pending');

    // The same stable catalog identity is independent per tenant; one tenant's update cannot move the other.
    $eTenant = $mk('imp_two_tenant', 'Maintenance — Two tenant copy', 'low');
    $indexT7 = mp_catalog_owned_rows_index(
        $pdo->query('SELECT * FROM scripts WHERE tenant_id=7')->fetchAll(PDO::FETCH_ASSOC), 7);
    $rT7 = mp_catalog_import($pdo, mp_catalog_import_plan([$eTenant], ['imp_two_tenant'], $indexT7), 43, 7);
    $indexT8 = mp_catalog_owned_rows_index(
        $pdo->query('SELECT * FROM scripts WHERE tenant_id=8')->fetchAll(PDO::FETCH_ASSOC), 8);
    $rT8 = mp_catalog_import($pdo, mp_catalog_import_plan([$eTenant], ['imp_two_tenant'], $indexT8), 44, 8);
    $tenantCopies = $pdo->query("SELECT id,tenant_id,body,catalog_revision FROM scripts
        WHERE catalog_key='imp_two_tenant' ORDER BY tenant_id")->fetchAll(PDO::FETCH_ASSOC);
    t('two tenants independently import the same stable catalog key',
        $rT7['ok'] && $rT7['created'] === 1 && $rT8['ok'] && $rT8['created'] === 1
        && count($tenantCopies) === 2 && (int)$tenantCopies[0]['tenant_id'] === 7
        && (int)$tenantCopies[1]['tenant_id'] === 8 && (int)$tenantCopies[0]['id'] !== (int)$tenantCopies[1]['id']
        && $tenantCopies[0]['catalog_revision'] === mp_catalog_revision($eTenant)
        && $tenantCopies[1]['catalog_revision'] === mp_catalog_revision($eTenant));
    $eTenant2 = array_merge($eTenant, ['body' => 'Write-Output tenant-seven-update']);
    $beforeT8 = $tenantCopies[1];
    $indexT7 = mp_catalog_owned_rows_index(
        $pdo->query('SELECT * FROM scripts WHERE tenant_id=7')->fetchAll(PDO::FETCH_ASSOC), 7);
    $rT7Update = mp_catalog_import($pdo,
        mp_catalog_import_plan([$eTenant2], ['imp_two_tenant'], $indexT7), 43, 7);
    $afterTenantCopies = $pdo->query("SELECT tenant_id,body,catalog_revision FROM scripts
        WHERE catalog_key='imp_two_tenant' ORDER BY tenant_id")->fetchAll(PDO::FETCH_ASSOC);
    t('one tenant catalog update leaves the other tenant copy byte- and revision-identical',
        $rT7Update['ok'] && $rT7Update['updated'] === 1
        && $afterTenantCopies[0]['body'] === $eTenant2['body']
        && $afterTenantCopies[0]['catalog_revision'] === mp_catalog_revision($eTenant2)
        && $afterTenantCopies[1]['body'] === $beforeT8['body']
        && $afterTenantCopies[1]['catalog_revision'] === $beforeT8['catalog_revision']);

    // A PRE-MIGRATION scripts table (no 2026-07-04 metadata columns) must fail CLOSED: ok=false, a
    // non-empty honest error, no exception escaping, and no partial row surviving. (The 42S22-specific
    // message is MySQL-only — SQLite reports a generic code — so the mapping text itself is exercised in
    // production MySQL; here we prove the failure contract.)
    $pdoOld = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdoOld->exec('CREATE TABLE scripts (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT UNIQUE,
        description TEXT, language TEXT, body TEXT, version INTEGER DEFAULT 1, created_by INTEGER)');
    $rOld = mp_catalog_import($pdoOld, mp_catalog_import_plan([$eLow], ['imp_low'], []), 42, 7);
    $nOld = (int)$pdoOld->query('SELECT COUNT(*) FROM scripts')->fetchColumn();
    t('a pre-migration schema fails closed (ok=false, honest error, no partial row)',
        $rOld['ok'] === false && is_string($rOld['error']) && $rOld['error'] !== '' && $nOld === 0);

    // The full real catalog imports cleanly end-to-end.
    $pdo->exec('DELETE FROM scripts');
    $r6 = mp_catalog_import($pdo, mp_catalog_import_plan($cat, array_column($cat, 'key'), []), 1, 7);
    $n6 = (int)$pdo->query('SELECT COUNT(*) FROM scripts')->fetchColumn();
    t('the full 75-entry catalog imports end-to-end', $r6['ok'] && $r6['created'] === 75 && $n6 === 75);
    $provenance6 = $pdo->query("SELECT COUNT(*) AS total,
        COUNT(DISTINCT catalog_key) AS distinct_keys,
        SUM(tenant_id=7 AND catalog_key IS NOT NULL AND catalog_revision IS NOT NULL
            AND catalog_imported_at IS NOT NULL) AS exact_count FROM scripts")->fetch(PDO::FETCH_ASSOC);
    t('the full catalog is tenant-owned with one complete provenance tuple per entry',
        (int)$provenance6['total'] === 75 && (int)$provenance6['distinct_keys'] === 75
        && (int)$provenance6['exact_count'] === 75);
    $enabledCols = $pdo->query('SELECT COUNT(*) FROM pragma_table_info(\'scripts\') WHERE name=\'is_enabled\'')->fetchColumn();
    t('the scripts table has no is_enabled for import to touch (sanity)', (int)$enabledCols === 0);
}

/* ── 7. The import's writes go through the tenancy seam. ──────────────────────────────────────── */
// Pays back the proof the seam double at the top removes: that stub makes the runtime path pass
// whatever the call sites do, so without this the suite would keep passing if someone reverted the
// import to raw driver calls and quietly reintroduced an unscoped write to a tenant-owned table.
$libSrc = file_get_contents(__DIR__ . '/../lib/script_catalog.php') ?: '';
t('the up-to-date verifier lock goes through the tenancy seam', str_contains($libSrc, '$verify = tenant_prepare($pdo,'));
t('the catalog INSERT goes through the tenancy seam', str_contains($libSrc, '$ins = tenant_prepare($pdo,'));
t('the catalog UPDATE goes through the tenancy seam', str_contains($libSrc, '$upd = tenant_prepare($pdo,'));
t('the catalog provenance CLAIM goes through the tenancy seam', str_contains($libSrc, '$claim = tenant_prepare($pdo,'));
t('a tenancy refusal is re-thrown, never reported as an import failure',
    str_contains($libSrc, 'catch (TenantScopeMissing|TenantNotScoped $e)'));

echo "\n";
if ($FAIL === 0) { echo "ALL $PASS ASSERTIONS PASSED\n"; exit(0); }
echo "$FAIL FAILED, $PASS passed\n";
exit(1);
