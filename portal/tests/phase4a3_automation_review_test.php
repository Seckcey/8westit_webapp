<?php
/**
 * Phase 4A.3 — Automation Safety Inventory: portal unit tests. CLI only. FULLY HERMETIC and DB-FREE.
 *
 *   php portal/tests/phase4a3_automation_review_test.php
 *
 * It builds a unique private portal tree beneath the OS temp dir, copies the ACTUAL current bootstrap.php /
 * scripts.php / automation.php / automation_review.php into it, and writes a test-only config.php INSIDE
 * that private tree pointing at an UNREACHABLE database. It never creates, modifies, requires, reads, or
 * deletes the checkout's real portal/config/config.php. The whole tree is torn down on shutdown.
 *
 * automation_review_snapshot() is PURE (no DB/network/filesystem/logging), so it is proven here purely with
 * injected fixtures. The unreachable DB is deliberate: if the snapshot ever tried to touch db() it would
 * fail loudly, so a clean pass is itself evidence the helper never reaches the database.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/* ── Build a unique, private, confined temporary portal tree (same safety model as the 4A.2 test) ────── */
$tmpParent = realpath(sys_get_temp_dir());
if ($tmpParent === false || $tmpParent === '') { fwrite(STDERR, "no usable temp dir\n"); exit(2); }
$FIXTURE_PREFIX = 'mp-p4a3-';
$root = $tmpParent . DIRECTORY_SEPARATOR . $FIXTURE_PREFIX . bin2hex(random_bytes(9));

$hermetic_rmtree = static function (string $dir) use ($tmpParent, $FIXTURE_PREFIX): void {
    if ($dir === '') return;
    if (is_link($dir)) return;                                   // never delete through a symlinked root
    $real = realpath($dir);
    if ($real === false) return;
    $realN   = str_replace('\\', '/', $real);
    $parentN = str_replace('\\', '/', $tmpParent);
    if (strpos($realN, $parentN . '/') !== 0) return;            // must be strictly BELOW the temp parent
    if (strlen($realN) <= strlen($parentN) + 1) return;
    if (strncmp(basename($realN), $FIXTURE_PREFIX, strlen($FIXTURE_PREFIX)) !== 0) return;
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $p) {
        $path = $p->getPathname();
        if (is_link($path) || $p->isFile()) { @unlink($path); }
        elseif ($p->isDir()) { @rmdir($path); }
    }
    @rmdir($real);
};
register_shutdown_function(static function () use ($hermetic_rmtree, $root): void { $hermetic_rmtree($root); });

if (!@mkdir($root, 0700, true)
    || !@mkdir($root . '/portal/lib', 0700, true)
    || !@mkdir($root . '/portal/config', 0700, true)) {
    fwrite(STDERR, "could not create the private fixture tree\n"); exit(2);
}
echo "MP_TEMP_ROOT=$root\n";   // the repo guard asserts this path no longer exists after the process exits.

$portalDir = dirname(__DIR__);
foreach (['bootstrap.php', 'scripts.php', 'automation.php', 'automation_review.php'] as $f) {
    if (!@copy($portalDir . '/lib/' . $f, $root . '/portal/lib/' . $f)) { fwrite(STDERR, "copy failed: $f\n"); exit(2); }
}

// Private fixture config: DELIBERATELY UNREACHABLE db (127.0.0.1:1, fake name/user, empty pass — never a credential).
$php = "<?php\nreturn " . var_export([
    'db' => ['host' => '127.0.0.1', 'port' => 1, 'name' => 'mp_p4a3_unreachable', 'user' => 'mp_p4a3_unreachable', 'pass' => '', 'charset' => 'utf8mb4'],
    'automation' => [],
], true) . ";\n";
if (file_put_contents($root . '/portal/config/config.php', $php) === false) { fwrite(STDERR, "config write failed\n"); exit(2); }

// bootstrap.php calls mb_internal_encoding() at include time; shim only when the extension is absent.
if (!function_exists('mb_internal_encoding')) { function mb_internal_encoding($encoding = null) { return true; } }

require_once $root . '/portal/lib/automation_review.php';   // the COPY, confined to the private temp tree

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

/* Fixtures. Each row deliberately carries HOSTILE extra keys (body/payload/secret/token/stdout/ip/…) that
   MUST be discarded by the whitelist. */
$SENTINEL = 'FAKE_SECRET_MUST_NOT_LEAK';
$scripts = [
    ['id' => 1, 'name' => 'Clear temp', 'language' => 'powershell', 'version' => 3, 'description' => 'reclaim disk',
     'run_count' => 12, 'updated_at' => '2026-07-01 10:00:00', 'body' => "Remove-Item $SENTINEL", 'platform' => 'powershell'],
    ['id' => 2, 'name' => 'Unused helper', 'language' => 'cmd', 'version' => 1, 'description' => 'not referenced',
     'run_count' => 0, 'updated_at' => '2026-07-02 10:00:00', 'body' => "echo $SENTINEL"],
];
$schedules = [
    // On + (gate governs), scoped, valid daily → containment depends on the scheduled gate.
    ['id' => 10, 'script_id' => 1, 'name' => 'Nightly cleanup', 'scope_type' => 'client', 'scope_id' => 5,
     'recurrence' => 'daily', 'at_time' => '02:00:00', 'dow' => null, 'interval_min' => null, 'is_enabled' => 1,
     'last_run_at' => '2026-07-10 02:00:00', 'script_name' => 'Clear temp'],
    // Off, global, valid → individually off, flagged global.
    ['id' => 11, 'script_id' => 1, 'name' => 'Global off', 'scope_type' => 'global', 'scope_id' => null,
     'recurrence' => 'interval', 'at_time' => null, 'dow' => null, 'interval_min' => 15, 'is_enabled' => 0,
     'last_run_at' => null, 'script_name' => 'Clear temp'],
    // On, missing script (id 999 not in $scripts), malformed recurrence → flagged missing + bad recurrence.
    ['id' => 12, 'script_id' => 999, 'name' => 'Broken', 'scope_type' => 'device', 'scope_id' => 7,
     'recurrence' => 'whenever', 'at_time' => null, 'dow' => null, 'interval_min' => null, 'is_enabled' => 1,
     'last_run_at' => null, 'script_name' => ''],
];
$automations = [
    // On, tight guards, scoped → containment depends on the event gate; no broad flags.
    ['id' => 20, 'name' => 'Low disk fix', 'match_rule' => 'disk_free_gb', 'match_severity' => 'critical',
     'scope_type' => 'client', 'scope_id' => 5, 'script_id' => 1, 'cooldown_min' => 60, 'max_per_day' => 5,
     'is_enabled' => 1, 'script_name' => 'Clear temp', 'payload' => $SENTINEL],
    // Off, broad on every axis + missing script → flagged global/any-name/any-sev/cooldown0/maxperday0/missing.
    ['id' => 21, 'name' => 'Broad off', 'match_rule' => '', 'match_severity' => 'any',
     'scope_type' => 'global', 'scope_id' => null, 'script_id' => 998, 'cooldown_min' => 0, 'max_per_day' => 0,
     'is_enabled' => 0, 'script_name' => '', 'body' => $SENTINEL],
];
$recent = [];
for ($i = 0; $i < 50; $i++) {
    $recent[] = ['created_at' => '2026-07-10 0' . ($i % 9) . ':00:00', 'automation_name' => 'Low disk fix',
                 'device' => 'PC-' . $i, 'rule_key' => 'disk_free_gb', 'severity' => 'critical',
                 'job_id' => 1000 + $i, 'job_status' => 'success',
                 // hostile fields that must never appear:
                 'payload' => $SENTINEL, 'stdout' => $SENTINEL, 'ip' => '10.0.0.' . $i, 'alert_payload' => $SENTINEL];
}

$cfgOff  = ['automation' => ['enabled' => false, 'scheduled_enabled' => false], 'ai' => ['enabled' => false]];
$cfgEvt  = ['automation' => ['enabled' => true,  'scheduled_enabled' => false], 'ai' => ['enabled' => false]];
$cfgSch  = ['automation' => ['enabled' => false, 'scheduled_enabled' => true],  'ai' => ['enabled' => false]];
$cfgSecret = ['automation' => ['enabled' => true, 'scheduled_enabled' => true, 'secret' => $SENTINEL, 'relay_key' => $SENTINEL], 'ai' => ['enabled' => true, 'api_key' => $SENTINEL]];

$snapOff = automation_review_snapshot($cfgOff, $scripts, $schedules, $automations, $recent);
$snapEvt = automation_review_snapshot($cfgEvt, $scripts, $schedules, $automations, $recent);
$snapSch = automation_review_snapshot($cfgSch, $scripts, $schedules, $automations, $recent);

/* ── 1. Pure + DB-free: a clean pass with an unreachable fixture DB proves db() was never reached. ───── */
t('helper ran without touching the (unreachable) database', is_array($snapOff) && isset($snapOff['gates']));

/* ── 2. Missing/malformed config fails closed. ─────────────────────────────────────────────────────── */
$empty = automation_review_snapshot([], $scripts, $schedules, $automations, $recent);
t('empty config => all gates off', $empty['gates']['event']['on'] === false && $empty['gates']['scheduled']['on'] === false && $empty['gates']['ai']['on'] === false);
$malformed = automation_review_snapshot(['automation' => 'yes', 'ai' => 7], $scripts, $schedules, $automations, $recent);
t('malformed config sections => gates off', $malformed['gates']['event']['on'] === false && $malformed['gates']['scheduled']['on'] === false && $malformed['gates']['ai']['on'] === false);

/* ── 3. production_ready always false. ─────────────────────────────────────────────────────────────── */
t('production_ready false (all off)',   $snapOff['production_ready'] === false);
t('production_ready false (all gates on + successes)', automation_review_snapshot($cfgSecret, $scripts, $schedules, $automations, $recent)['production_ready'] === false);
t('status is Review required',          $snapOff['status'] === 'Review required');

/* ── 4. Event and scheduled gates are independent. ─────────────────────────────────────────────────── */
t('event on alone does not open scheduled', $snapEvt['gates']['event']['on'] === true && $snapEvt['gates']['scheduled']['on'] === false);
t('scheduled on alone does not open event', $snapSch['gates']['scheduled']['on'] === true && $snapSch['gates']['event']['on'] === false);

/* ── 5/6. Gate ON = operational-but-unverified (never approved); gate OFF = contained. ──────────────── */
t('gate on => operational_unverified',  $snapEvt['gates']['event']['state'] === 'operational_unverified');
t('gate off => contained',              $snapOff['gates']['event']['state'] === 'contained');
$gateText = strtolower(json_encode([$snapEvt['gates'], $snapSch['gates']]));
foreach (['approved', 'healthy', ' ready', 'production-ready', 'production ready'] as $bad) {
    t("gate text never says '$bad'", strpos($gateText, $bad) === false);
}
t('gate on label is the not-signed-off wording', stripos($snapEvt['gates']['event']['label'], 'not yet signed off') !== false);

/* ── 7-9. Row containment: off stays off; on+gate-off contained; on+gate-on execution-capable. ─────── */
$sSchedOn  = null; foreach ($snapSch['schedules'] as $r) { if ($r['name'] === 'Nightly cleanup') $sSchedOn = $r; }
$sSchedOff = null; foreach ($snapOff['schedules'] as $r) { if ($r['name'] === 'Nightly cleanup') $sSchedOff = $r; }
$sSchedRowOff = null; foreach ($snapSch['schedules'] as $r) { if ($r['name'] === 'Global off') $sSchedRowOff = $r; }
t('schedule On + scheduled gate ON => execution_capable_unverified', $sSchedOn['containment'] === 'execution_capable_unverified');
t('schedule On + scheduled gate OFF => contained_by_master_switch',   $sSchedOff['containment'] === 'contained_by_master_switch');
t('schedule individually Off stays Off even with gate ON',            $sSchedRowOff['containment'] === 'individually_off');

$aEvtOn  = null; foreach ($snapEvt['automations'] as $r) { if ($r['name'] === 'Low disk fix') $aEvtOn = $r; }
$aEvtOff = null; foreach ($snapOff['automations'] as $r) { if ($r['name'] === 'Low disk fix') $aEvtOff = $r; }
$aRowOff = null; foreach ($snapEvt['automations'] as $r) { if ($r['name'] === 'Broad off') $aRowOff = $r; }
t('automation On + event gate ON => execution_capable_unverified', $aEvtOn['containment'] === 'execution_capable_unverified');
t('automation On + event gate OFF => contained_by_master_switch',  $aEvtOff['containment'] === 'contained_by_master_switch');
t('automation individually Off stays Off even with gate ON',       $aRowOff['containment'] === 'individually_off');

/* Independence sanity: turning the SCHEDULED gate on must not make an event automation execution-capable. */
$aUnderSched = null; foreach ($snapSch['automations'] as $r) { if ($r['name'] === 'Low disk fix') $aUnderSched = $r; }
t('scheduled gate does not make an event automation execution-capable', $aUnderSched['containment'] === 'contained_by_master_switch');

/* ── 10-15. Objective broad / missing findings (labeled review, never "unsafe"/"prohibited"). ──────── */
$fjoin = static fn(array $r): string => strtolower(implode(' | ', $r['findings']));
$schGlobal = null; foreach ($snapOff['schedules'] as $r) { if ($r['name'] === 'Global off') $schGlobal = $r; }
$schBroken = null; foreach ($snapOff['schedules'] as $r) { if ($r['name'] === 'Broken') $schBroken = $r; }
t('10a schedule global scope flagged', strpos($fjoin($schGlobal), 'global scope') !== false);
t('15a schedule missing script flagged', $schBroken['script_missing'] === true && strpos($fjoin($schBroken), 'missing referenced script') !== false);
t('schedule malformed recurrence flagged', $schBroken['recurrence_valid'] === false && strpos($fjoin($schBroken), 'recurrence') !== false);

$auBroad = null; foreach ($snapOff['automations'] as $r) { if ($r['name'] === 'Broad off') $auBroad = $r; }
$auTight = null; foreach ($snapOff['automations'] as $r) { if ($r['name'] === 'Low disk fix') $auTight = $r; }
t('10b automation global scope flagged', strpos($fjoin($auBroad), 'global scope') !== false);
t('11 blank alert-name identified as broad', $auBroad['match_any'] === true && strpos($fjoin($auBroad), 'any alert name') !== false);
t('12 any severity identified', $auBroad['severity_any'] === true && strpos($fjoin($auBroad), 'any severity') !== false);
t('13 cooldown zero identified', strpos($fjoin($auBroad), 'cooldown of zero') !== false);
t('14 max-per-day zero identified as no daily cap', strpos($fjoin($auBroad), 'no configured daily cap') !== false);
t('15b automation missing script flagged', $auBroad['script_missing'] === true && strpos($fjoin($auBroad), 'missing referenced script') !== false);
t('every finding is labeled "requires explicit review"', (static function () use ($snapOff): bool {
    foreach (array_merge($snapOff['schedules'], $snapOff['automations']) as $r) {
        foreach ($r['findings'] as $f) { if (stripos($f, 'requires explicit review') === false) return false; }
    }
    return true;
})());
t('a well-guarded automation carries no broad findings', $auTight['findings'] === []);
// Broad flags must never be phrased as automatically unsafe / prohibited.
$findText = strtolower(json_encode([$snapOff['schedules'], $snapOff['automations']]));
t('findings never say "unsafe"',     strpos($findText, 'unsafe') === false);
t('findings never say "prohibited"', strpos($findText, 'prohibited') === false);

/* Script reference identification (never calls an unreferenced script "safe"/"approved"). */
$refMap = [];
foreach ($snapOff['scripts'] as $s) { $refMap[$s['name']] = $s['referenced']; }
t('referenced script marked referenced', $refMap['Clear temp'] === true);
t('unreferenced script marked not referenced', $refMap['Unused helper'] === false);
$scriptText = strtolower(json_encode($snapOff['scripts']));
t('script inventory never labels a row "approved"', strpos($scriptText, 'approved') === false);

/* ── 16-18. Sensitive data never leaves the snapshot, even when injected maliciously. ──────────────── */
$blob = json_encode($snapOff) . json_encode($snapEvt) . json_encode(automation_review_snapshot($cfgSecret, $scripts, $schedules, $automations, $recent));
t('16/18 no script body / injected sentinel anywhere in the snapshot', strpos($blob, $SENTINEL) === false);
t('17 no raw config array leaks (no api_key/relay_key/secret keys)',
    strpos($blob, 'api_key') === false && strpos($blob, 'relay_key') === false && stripos($blob, '"secret"') === false);
t('no payload/body/stdout keys leak into the snapshot',
    strpos($blob, 'stdout') === false && strpos($blob, '"payload"') === false && strpos($blob, '"body"') === false);
t('no IP address leaks into recent history', preg_match('/\b10\.0\.0\.\d+\b/', $blob) === 0);

/* ── 19. Recent history is bounded to the configured limit. ────────────────────────────────────────── */
t('recent history bounded to MP_AUTOMATION_REVIEW_RECENT_LIMIT',
    count($snapOff['recent']) === MP_AUTOMATION_REVIEW_RECENT_LIMIT && count($snapOff['recent']) <= 30);
t('recent count matches totals.recent_runs', $snapOff['totals']['recent_runs'] === count($snapOff['recent']));
// Recent rows carry only the safe whitelist keys.
t('recent rows expose only safe keys', (static function () use ($snapOff): bool {
    $allowed = ['at', 'automation_name', 'device', 'rule_key', 'severity', 'job_id', 'job_status'];
    foreach ($snapOff['recent'] as $r) { if (array_keys($r) !== $allowed) return false; }
    return true;
})());

/* ── 20. Historical success never changes production_ready. ────────────────────────────────────────── */
$allSuccess = automation_review_snapshot($cfgSecret, $scripts, $schedules, $automations, $recent);
t('all-success history still not production_ready', $allSuccess['production_ready'] === false && $allSuccess['totals']['recent_runs'] > 0);

/* ── M1: GET-only method policy (pure; the page emits the 405 — proven statically by the repo guard). ── */
t('GET is allowed',                     mp_review_method_allowed('GET') === true);
t('lowercase get is allowed',           mp_review_method_allowed('get') === true);
t('missing method (null) behaves as GET', mp_review_method_allowed(null) === true);
t('empty method behaves as GET',        mp_review_method_allowed('') === true);
t('POST is rejected',                   mp_review_method_allowed('POST') === false);
t('PUT is rejected',                    mp_review_method_allowed('PUT') === false);
t('PATCH is rejected',                  mp_review_method_allowed('PATCH') === false);
t('DELETE is rejected',                 mp_review_method_allowed('DELETE') === false);
t('HEAD is rejected (strict GET-only)', mp_review_method_allowed('HEAD') === false);

/* ── M2: strict recurrence validation (pure). ─────────────────────────────────────────────────────── */
// interval
t('interval valid (min>=1)',            mp_review_schedule_valid(['recurrence' => 'interval', 'interval_min' => 5]) === true);
t('interval min 1 boundary valid',      mp_review_schedule_valid(['recurrence' => 'interval', 'interval_min' => 1]) === true);
t('interval min 0 invalid',             mp_review_schedule_valid(['recurrence' => 'interval', 'interval_min' => 0]) === false);
t('interval min negative invalid',      mp_review_schedule_valid(['recurrence' => 'interval', 'interval_min' => -3]) === false);
t('interval min missing invalid',       mp_review_schedule_valid(['recurrence' => 'interval']) === false);
t('interval min non-integer invalid',   mp_review_schedule_valid(['recurrence' => 'interval', 'interval_min' => 'abc']) === false);
// daily
t('daily HH:MM valid',                  mp_review_schedule_valid(['recurrence' => 'daily', 'at_time' => '02:30']) === true);
t('daily HH:MM:SS valid',               mp_review_schedule_valid(['recurrence' => 'daily', 'at_time' => '23:59:59']) === true);
t('daily hour 24 invalid',              mp_review_schedule_valid(['recurrence' => 'daily', 'at_time' => '24:00']) === false);
t('daily minute 60 invalid',            mp_review_schedule_valid(['recurrence' => 'daily', 'at_time' => '02:60']) === false);
t('daily second 60 invalid',            mp_review_schedule_valid(['recurrence' => 'daily', 'at_time' => '02:00:60']) === false);
t('daily single-digit hour invalid',    mp_review_schedule_valid(['recurrence' => 'daily', 'at_time' => '2:00']) === false);
t('daily malformed time text invalid',  mp_review_schedule_valid(['recurrence' => 'daily', 'at_time' => 'noon']) === false);
t('daily missing time invalid',         mp_review_schedule_valid(['recurrence' => 'daily']) === false);
// weekly
t('weekly dow 0 valid',                 mp_review_schedule_valid(['recurrence' => 'weekly', 'at_time' => '06:00', 'dow' => 0]) === true);
t('weekly dow 6 valid',                 mp_review_schedule_valid(['recurrence' => 'weekly', 'at_time' => '06:00', 'dow' => 6]) === true);
t('weekly dow -1 invalid',              mp_review_schedule_valid(['recurrence' => 'weekly', 'at_time' => '06:00', 'dow' => -1]) === false);
t('weekly dow 7 invalid',               mp_review_schedule_valid(['recurrence' => 'weekly', 'at_time' => '06:00', 'dow' => 7]) === false);
t('weekly bad time invalid',            mp_review_schedule_valid(['recurrence' => 'weekly', 'at_time' => '99:00', 'dow' => 3]) === false);
t('weekly missing dow invalid',         mp_review_schedule_valid(['recurrence' => 'weekly', 'at_time' => '06:00']) === false);
// unknown / malformed
t('unknown recurrence invalid',         mp_review_schedule_valid(['recurrence' => 'whenever']) === false);
t('empty recurrence invalid',           mp_review_schedule_valid([]) === false);
// Snapshot integration: an invalid schedule shows "unrecognized schedule" + the explicit-review finding, unmutated.
$badSched = automation_review_snapshot($cfgSch, $scripts, [
    ['id' => 30, 'script_id' => 1, 'name' => 'Bad daily', 'scope_type' => 'client', 'scope_id' => 5,
     'recurrence' => 'daily', 'at_time' => '25:00', 'dow' => null, 'interval_min' => null, 'is_enabled' => 1, 'last_run_at' => null],
    ['id' => 31, 'script_id' => 1, 'name' => 'Bad weekly', 'scope_type' => 'client', 'scope_id' => 5,
     'recurrence' => 'weekly', 'at_time' => '06:00', 'dow' => 9, 'interval_min' => null, 'is_enabled' => 1, 'last_run_at' => null],
], [], []);
foreach ($badSched['schedules'] as $bs) {
    t($bs['name'] . ' => recurrence_valid false', $bs['recurrence_valid'] === false);
    t($bs['name'] . ' => cadence "unrecognized schedule"', $bs['cadence'] === 'unrecognized schedule');
    t($bs['name'] . ' => explicit-review recurrence finding',
        strpos(strtolower(implode(' | ', $bs['findings'])), 'unrecognized recurrence data; requires explicit review') !== false);
}

/* ── M3: unknown severity reported truthfully (never normalized to any; raw value never surfaces). ──── */
$sevSnap = automation_review_snapshot($cfgEvt, $scripts, [], [
    ['id' => 40, 'name' => 'Warn rule', 'match_rule' => 'x', 'match_severity' => 'warning', 'scope_type' => 'client', 'scope_id' => 5, 'script_id' => 1, 'cooldown_min' => 60, 'max_per_day' => 5, 'is_enabled' => 1],
    ['id' => 41, 'name' => 'Crit rule', 'match_rule' => 'x', 'match_severity' => 'critical', 'scope_type' => 'client', 'scope_id' => 5, 'script_id' => 1, 'cooldown_min' => 60, 'max_per_day' => 5, 'is_enabled' => 1],
    ['id' => 42, 'name' => 'Any rule',  'match_rule' => 'x', 'match_severity' => 'any', 'scope_type' => 'client', 'scope_id' => 5, 'script_id' => 1, 'cooldown_min' => 60, 'max_per_day' => 5, 'is_enabled' => 1],
    ['id' => 43, 'name' => 'Weird rule','match_rule' => 'x', 'match_severity' => 'emergency', 'scope_type' => 'client', 'scope_id' => 5, 'script_id' => 1, 'cooldown_min' => 60, 'max_per_day' => 5, 'is_enabled' => 1],
], []);
$byName = [];
foreach ($sevSnap['automations'] as $r) { $byName[$r['name']] = $r; }
$warn = $byName['Warn rule']; $crit = $byName['Crit rule']; $anyR = $byName['Any rule']; $weird = $byName['Weird rule'];
t('warning preserved (valid, not any)',  $warn['severity'] === 'warning' && $warn['severity_valid'] === true && $warn['severity_any'] === false);
t('critical preserved (valid, not any)', $crit['severity'] === 'critical' && $crit['severity_valid'] === true && $crit['severity_any'] === false);
t('any preserved as any (valid, any)',   $anyR['severity'] === 'any' && $anyR['severity_valid'] === true && $anyR['severity_any'] === true);
t('any still gets the broad-condition finding',
    strpos(strtolower(implode(' | ', $anyR['findings'])), 'any severity') !== false);
t('unknown severity => "unrecognized"',  $weird['severity'] === 'unrecognized');
t('unknown severity => severity_valid false', $weird['severity_valid'] === false);
t('unknown severity => severity_any false',   $weird['severity_any'] === false);
t('unknown severity => explicit-review finding',
    strpos(strtolower(implode(' | ', $weird['findings'])), 'unrecognized severity condition; requires explicit review') !== false);
t('warning/critical carry NO severity finding',
    strpos(strtolower(implode(' | ', $warn['findings'])), 'severity') === false
    && strpos(strtolower(implode(' | ', $crit['findings'])), 'severity') === false);
t('raw malformed severity value never enters the snapshot', strpos(json_encode($sevSnap), 'emergency') === false);

/* ── Totals + scope + cadence sanity. ──────────────────────────────────────────────────────────────── */
t('totals: 2 scripts, 3 schedules (2 on/1 off), 2 automations (1 on/1 off)',
    $snapSch['totals']['scripts'] === 2 && $snapSch['totals']['schedules'] === 3
    && $snapSch['totals']['schedules_on'] === 2 && $snapSch['totals']['schedules_off'] === 1
    && $snapEvt['totals']['automations'] === 2 && $snapEvt['totals']['automations_on'] === 1 && $snapEvt['totals']['automations_off'] === 1);
t('scope label is safe id-based (no name lookup)', $sSchedOn['scope_display'] === 'Client #5' && $schGlobal['scope_display'] === 'All computers');
t('cadence is deterministic display text', $sSchedOn['cadence'] === 'daily 02:00 UTC');

echo "\n";
if ($FAIL > 0) { echo "PHASE 4A.3 REVIEW TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " failed.\n"; exit(1); }
echo "PHASE 4A.3 REVIEW TESTS PASSED: all $PASS checks passed.\n";
exit(0);
