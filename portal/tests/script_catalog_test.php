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
t('catalog has exactly 47 entries', count($cat) === 47);
t('catalog passes its own validation', mp_catalog_validate($cat) === []);

$byCat = [];
foreach ($cat as $e) $byCat[$e['category']][] = $e;
t('all four categories are populated', count($byCat) === 4
    && !empty($byCat['maintenance']) && !empty($byCat['diagnostics'])
    && !empty($byCat['remediation']) && !empty($byCat['security']));
t('category counts are pinned at 11/16/12/8',
    count($byCat['maintenance']) === 11 && count($byCat['diagnostics']) === 16
    && count($byCat['remediation']) === 12 && count($byCat['security']) === 8);

$byKey = array_column($cat, null, 'key');
$newKeys = [
    'maint_milepost_disposable_staging_cleanup',
    'diag_component_store_checkhealth', 'diag_time_sync_status',
    'diag_print_subsystem_health', 'diag_wu_error_history',
    'fix_ensure_bits_running', 'fix_ensure_wuauserv_running',
];
t('Slice 1 contributes the exact seven approved net-new keys',
    array_diff($newKeys, array_keys($byKey)) === [] && count(array_intersect($newKeys, array_keys($byKey))) === 7);

$allOk = true;
foreach ($cat as $e) {
    // Human-authored, runnable-on-the-agent content only.
    if (!in_array($e['language'], ['powershell', 'cmd'], true)) $allOk = false;
    // Name prefix must match the category label family (groups the imported library list).
    $prefix = ['maintenance' => 'Maintenance — ', 'diagnostics' => 'Diagnostics — ',
               'remediation' => 'Repair — ', 'security' => 'Security — '][$e['category']];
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
    if (in_array($e['key'], ['fix_sfc_scan', 'fix_dism_restorehealth', 'maint_component_cleanup', 'sec_defender_quick_scan'], true)
        && strpos($e['body'], 'Start-Process') === false) $longRunnersDetached = false;
}
t('long-running operations (SFC/DISM/AV scan) launch detached', $longRunnersDetached);

$profileKeys = array_keys(mp_catalog_self_heal_profiles());
$expectedProfileKeys = [
    'maint_clear_temp', 'fix_restart_spooler', 'fix_ensure_bits_running',
    'fix_ensure_wuauserv_running', 'sec_defender_update_sigs',
];
t('exactly five canonical scripts carry valid self-heal profiles', $profileKeys === $expectedProfileKeys);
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
t('all five profiles use the strict complete schema', $profilesStrict);
t('disk self-healing is scoped to the two exact C: rule keys',
    array_column(mp_catalog_self_heal_profile('maint_clear_temp')['triggers'], 'rule_key')
        === ['disk_pct:C:', 'disk_free_gb:C:']);
t('service profiles use exact service rule identities',
    mp_catalog_self_heal_profile('fix_restart_spooler')['triggers'][0]['rule_key'] === 'svc_running:Spooler'
    && mp_catalog_self_heal_profile('fix_ensure_bits_running')['triggers'][0]['rule_key'] === 'svc_running:BITS'
    && mp_catalog_self_heal_profile('fix_ensure_wuauserv_running')['triggers'][0]['rule_key'] === 'svc_running:wuauserv');
t('Defender verification allows the 360-minute alert dwell to clear',
    mp_catalog_self_heal_profile('sec_defender_update_sigs')['verification_timeout_min'] === 390);
t('services and disk use a 15-minute verification timeout',
    mp_catalog_self_heal_profile('maint_clear_temp')['verification_timeout_min'] === 15
    && mp_catalog_self_heal_profile('fix_restart_spooler')['verification_timeout_min'] === 15
    && mp_catalog_self_heal_profile('fix_ensure_bits_running')['verification_timeout_min'] === 15
    && mp_catalog_self_heal_profile('fix_ensure_wuauserv_running')['verification_timeout_min'] === 15);

$serviceBodiesSafe = true;
foreach (['fix_ensure_bits_running', 'fix_ensure_wuauserv_running'] as $key) {
    $body = $byKey[$key]['body'];
    if (stripos($body, 'Restart-Service') !== false || stripos($body, 'Set-Service') !== false
        || stripos($body, 'Start-Process') !== false || stripos($body, 'WaitForStatus') === false) {
        $serviceBodiesSafe = false;
    }
}
t('new service repairs only start a stopped service and wait synchronously', $serviceBodiesSafe);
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
t('duplicate keys are caught',      mp_catalog_validate([$good, $good]) !== []);
t('overlong name is caught',        mp_catalog_validate([['name' => str_repeat('n', 161)] + $good]) !== []);
$sameNameDifferentCase = ['key' => 'x_second', 'name' => 'maintenance — x'] + $good;
t('duplicate names are caught case-insensitively', mp_catalog_validate([$good, $sameNameDifferentCase]) !== []);

$validProfile = mp_catalog_self_heal_profile('fix_ensure_bits_running');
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

$canonicalEntry = $byKey['fix_ensure_bits_running'];
$canonicalRow = [
    'name' => $canonicalEntry['name'], 'language' => $canonicalEntry['language'],
    'platform' => $canonicalEntry['language'], 'body' => $canonicalEntry['body'],
    'risk_level' => $canonicalEntry['risk_level'], 'generated_by_ai' => 0,
    'ai_review_status' => 'none', 'review_required' => 0,
];
$resolvedProfile = mp_catalog_self_heal_profile_for_script($canonicalRow);
t('canonical imported script resolves its approved profile without returning a body',
    is_array($resolvedProfile) && $resolvedProfile['catalog_key'] === 'fix_ensure_bits_running'
    && $resolvedProfile['catalog_name'] === $canonicalEntry['name'] && !array_key_exists('body', $resolvedProfile));
t('hand-edited body is ineligible for self-healing',
    mp_catalog_self_heal_profile_for_script(['body' => $canonicalRow['body'] . "\n# drift"] + $canonicalRow) === null);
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
t('automation recommendation is limited to the same exact five canonical names',
    $recommendedNames === array_map(static fn(string $key): string => $byKey[$key]['name'], $expectedProfileKeys)
    && !mp_catalog_automation_recommended_for($byKey['fix_network_reset']['name']));

$rowSame = ['id' => 7, 'name' => $e1['name'], 'language' => $e1['language'], 'body' => $e1['body'],
    'generated_by_ai' => 0, 'version' => 3];
t('no row → not_imported',            mp_catalog_entry_status($e1, null) === 'not_imported');
t('matching row → up_to_date',        mp_catalog_entry_status($e1, $rowSame) === 'up_to_date');
t('drifted body → differs',           mp_catalog_entry_status($e1, ['body' => 'edited'] + $rowSame) === 'differs');
t('AI-generated same-name row → conflict_ai (refused)', mp_catalog_entry_status($e1, ['generated_by_ai' => 1] + $rowSame) === 'conflict_ai');

$sharedRow = ['id' => 70, 'tenant_id' => null] + $rowSame;
$ownRow = ['id' => 71, 'tenant_id' => 7] + $rowSame;
$foreignRow = ['id' => 72, 'tenant_id' => 8] + $rowSame;
$ownedIndex = mp_catalog_owned_rows_by_name([$sharedRow, $foreignRow, $ownRow], 7);
t('copy-on-import target index ignores shared and foreign rows',
    isset($ownedIndex[$e1['name']]) && (int)$ownedIndex[$e1['name']]['id'] === 71
    && count($ownedIndex) === 1);
t('a shared row alone is never an import update target',
    mp_catalog_owned_rows_by_name([$sharedRow], 7) === []);

/* ── 4. Import plan ───────────────────────────────────────────────────────────────────────────── */
$e2 = ['key' => 'x_second', 'name' => 'Maintenance — Y'] + $good;
$existing = [$e1['name'] => ['body' => 'edited'] + $rowSame];   // e1 drifted; e2 absent
$plan = mp_catalog_import_plan([$e1, $e2], ['x_ok_entry', 'x_second', 'x_second', 'ghost'], $existing);
t('drifted selection plans a version-CAS update', count($plan['update']) === 1
    && $plan['update'][0][1] === 7 && $plan['update'][0][2] === 3);
t('absent selection plans a create',   count($plan['create']) === 1 && $plan['create'][0]['key'] === 'x_second');
t('unknown key skips with reason',     in_array(['ghost', 'unknown_key'], $plan['skip'], true));
t('duplicate selection is deduplicated', count($plan['create']) + count($plan['update']) === 2);
$planAi = mp_catalog_import_plan([$e1], ['x_ok_entry'], [$e1['name'] => ['generated_by_ai' => 1] + $rowSame]);
t('AI-name conflict skips, never updates', $planAi['update'] === [] && $planAi['create'] === [] && $planAi['skip'][0][1] === 'conflict_ai');
$planUp = mp_catalog_import_plan([$e1], ['x_ok_entry'], [$e1['name'] => $rowSame]);
t('up-to-date selection skips as up_to_date', $planUp['skip'][0][1] === 'up_to_date' && $planUp['create'] === [] && $planUp['update'] === []);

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
    if (!preg_match('/^\s*(INSERT\s+INTO\s+scripts\b|UPDATE\s+scripts\b)/i', $sql)) $sqlOk = false;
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
        version INTEGER DEFAULT 1, run_count INTEGER DEFAULT 0, created_by INTEGER,
        UNIQUE (tenant_id, name))');

    $mk = static fn(string $k, string $n, string $risk) => ['key' => $k, 'category' => 'maintenance',
        'name' => $n, 'language' => 'powershell', 'risk_level' => $risk, 'description' => 'd', 'body' => 'Write-Output 1'];
    $eLow = $mk('imp_low', 'Maintenance — Low one', 'low');
    $eMed = $mk('imp_med', 'Maintenance — Med one', 'medium');

    $r = mp_catalog_import($pdo, mp_catalog_import_plan([$eLow, $eMed], ['imp_low', 'imp_med'], []), 42, 7);
    t('import creates both rows', $r['ok'] && $r['created'] === 2 && $r['updated'] === 0);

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

    // A product-shipped/shared row is not an update target. Canonical bytes come from code, so import
    // creates a tenant-owned copy with the same name and leaves the shared row byte-identical.
    $pdo->exec("INSERT INTO scripts (tenant_id, name, description, language, platform, body, generated_by_ai)
        VALUES (NULL, 'Maintenance — Shared source', 'shared', 'powershell', 'powershell', 'shared body', 0)");
    $eShared = $mk('imp_shared', 'Maintenance — Shared source', 'low');
    $visibleRows = $pdo->query("SELECT id, tenant_id, name, language, body, generated_by_ai
        FROM scripts WHERE tenant_id IS NULL OR tenant_id = 7")->fetchAll(PDO::FETCH_ASSOC);
    $ownedTargets = mp_catalog_owned_rows_by_name($visibleRows, 7);
    $rShared = mp_catalog_import($pdo,
        mp_catalog_import_plan([$eShared], ['imp_shared'], $ownedTargets), 42, 7);
    $sharedCopies = $pdo->query("SELECT tenant_id, body FROM scripts
        WHERE name='Maintenance — Shared source' ORDER BY tenant_id IS NULL DESC")->fetchAll(PDO::FETCH_ASSOC);
    t('shared source imports as a tenant-owned copy and is never updated in place',
        $rShared['ok'] && $rShared['created'] === 1 && $rShared['updated'] === 0
        && count($sharedCopies) === 2 && $sharedCopies[0]['tenant_id'] === null
        && $sharedCopies[0]['body'] === 'shared body' && (int)$sharedCopies[1]['tenant_id'] === 7
        && $sharedCopies[1]['body'] === 'Write-Output 1');

    // Re-import with no changes: everything up to date, zero writes.
    $existingNow = [];
    foreach ($byName as $n => $rr) $existingNow[$n] = $rr;
    $r2 = mp_catalog_import($pdo, mp_catalog_import_plan([$eLow, $eMed], ['imp_low', 'imp_med'], $existingNow), 42, 7);
    t('idempotent re-import writes nothing', $r2['ok'] && $r2['created'] === 0 && $r2['updated'] === 0 && count($r2['skipped']) === 2);

    // Catalog body changes → update path: version bumps, body replaced, provenance re-asserted.
    $eLow2 = ['body' => 'Write-Output 2'] + $eLow;
    $r3 = mp_catalog_import($pdo, mp_catalog_import_plan([$eLow2], ['imp_low'], $existingNow), 43, 7);
    $row3 = $pdo->query('SELECT * FROM scripts WHERE name=\'Maintenance — Low one\'')->fetch(PDO::FETCH_ASSOC);
    t('update path bumps version and replaces the body', $r3['ok'] && $r3['updated'] === 1
        && (int)$row3['version'] === 2 && $row3['body'] === 'Write-Output 2');
    t('update path re-asserts human provenance', (int)$row3['generated_by_ai'] === 0 && $row3['ai_review_status'] === 'none');

    // A hand-edited (differs) row IS overwritten — that is the documented semantic.
    $pdo->exec('UPDATE scripts SET body=\'hand edit\' WHERE name=\'Maintenance — Low one\'');
    $existsEdited = [];
    foreach ($pdo->query('SELECT id, name, language, body, generated_by_ai, version FROM scripts') as $rr) $existsEdited[$rr['name']] = $rr;
    $r4 = mp_catalog_import($pdo, mp_catalog_import_plan([$eLow2], ['imp_low'], $existsEdited), 43, 7);
    $row4 = $pdo->query('SELECT body, version FROM scripts WHERE name=\'Maintenance — Low one\'')->fetch(PDO::FETCH_ASSOC);
    t('a drifted row is overwritten with the catalog version', $r4['ok'] && $r4['updated'] === 1 && $row4['body'] === 'Write-Output 2');

    // A stale/cross-tenant update target must fail honestly and roll the whole batch back. The create
    // appears first in the plan to prove the transaction removes partial work.
    $beforeAtomic = (int)$pdo->query('SELECT COUNT(*) FROM scripts')->fetchColumn();
    $eAtomic = $mk('imp_atomic', 'Maintenance — Atomic create', 'low');
    $badPlan = ['create' => [$eAtomic], 'update' => [[$eLow2, 999999, 1]], 'skip' => []];
    $rAtomic = mp_catalog_import($pdo, $badPlan, 43, 7);
    $afterAtomic = (int)$pdo->query('SELECT COUNT(*) FROM scripts')->fetchColumn();
    t('zero-row update is reported as failure and rolls back earlier creates',
        !$rAtomic['ok'] && $rAtomic['created'] === 0 && $rAtomic['updated'] === 0
        && $afterAtomic === $beforeAtomic);

    // A legitimate concurrent edit bumps version between planning and import. The CAS must preserve
    // that newer edit and refuse the stale plan instead of silently overwriting it.
    $staleRow = $pdo->query("SELECT id, name, language, body, generated_by_ai, version FROM scripts
        WHERE tenant_id=7 AND name='Maintenance — Low one'")->fetch(PDO::FETCH_ASSOC);
    $stalePlan = mp_catalog_import_plan([$eLow], ['imp_low'], [$eLow['name'] => $staleRow]);
    $pdo->exec("UPDATE scripts SET body='newer admin edit', version=version+1
        WHERE tenant_id=7 AND name='Maintenance — Low one'");
    $rStale = mp_catalog_import($pdo, $stalePlan, 43, 7);
    $bodyAfterStale = $pdo->query("SELECT body FROM scripts
        WHERE tenant_id=7 AND name='Maintenance — Low one'")->fetchColumn();
    t('stale import plan cannot overwrite a newer tenant edit',
        !$rStale['ok'] && $rStale['created'] === 0 && $rStale['updated'] === 0
        && $bodyAfterStale === 'newer admin edit');

    // An AI-named row survives an import attempt untouched.
    $pdo->exec('INSERT INTO scripts (name, description, language, platform, body, generated_by_ai, ai_review_status) VALUES (\'Maintenance — AI made\', \'d\', \'powershell\', \'powershell\', \'ai body\', 1, \'pending\')');
    $eAi = $mk('imp_ai', 'Maintenance — AI made', 'low');
    $existsAi = [];
    foreach ($pdo->query('SELECT id, name, language, body, generated_by_ai FROM scripts') as $rr) $existsAi[$rr['name']] = $rr;
    $r5 = mp_catalog_import($pdo, mp_catalog_import_plan([$eAi], ['imp_ai'], $existsAi), 43, 7);
    $rowAi = $pdo->query('SELECT body, generated_by_ai, ai_review_status FROM scripts WHERE name=\'Maintenance — AI made\'')->fetch(PDO::FETCH_ASSOC);
    t('an AI-generated same-name row is refused and untouched', $r5['ok'] && $r5['created'] === 0 && $r5['updated'] === 0
        && $rowAi['body'] === 'ai body' && (int)$rowAi['generated_by_ai'] === 1 && $rowAi['ai_review_status'] === 'pending');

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
    t('the full 47-entry catalog imports end-to-end', $r6['ok'] && $r6['created'] === 47 && $n6 === 47);
    $enabledCols = $pdo->query('SELECT COUNT(*) FROM pragma_table_info(\'scripts\') WHERE name=\'is_enabled\'')->fetchColumn();
    t('the scripts table has no is_enabled for import to touch (sanity)', (int)$enabledCols === 0);
}

/* ── 7. The import's writes go through the tenancy seam. ──────────────────────────────────────── */
// Pays back the proof the seam double at the top removes: that stub makes the runtime path pass
// whatever the call sites do, so without this the suite would keep passing if someone reverted the
// import to raw driver calls and quietly reintroduced an unscoped write to a tenant-owned table.
$libSrc = file_get_contents(__DIR__ . '/../lib/script_catalog.php') ?: '';
t('the catalog INSERT goes through the tenancy seam', str_contains($libSrc, '$ins = tenant_prepare($pdo,'));
t('the catalog UPDATE goes through the tenancy seam', str_contains($libSrc, '$upd = tenant_prepare($pdo,'));
t('a tenancy refusal is re-thrown, never reported as an import failure',
    str_contains($libSrc, 'catch (TenantScopeMissing|TenantNotScoped $e)'));

echo "\n";
if ($FAIL === 0) { echo "ALL $PASS ASSERTIONS PASSED\n"; exit(0); }
echo "$FAIL FAILED, $PASS passed\n";
exit(1);
