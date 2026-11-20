<?php
/**
 * Phase 4A.4 — version-bound automation approval: portal unit tests. CLI only. FULLY HERMETIC.
 *
 *   php portal/tests/phase4a4_automation_approval_test.php
 *
 * DB-free, web-server-free, and ISOLATED FROM THE CHECKOUT. It builds a unique private portal tree beneath
 * the OS temporary directory, copies the ACTUAL current bootstrap.php + automation_approval.php into it, and
 * writes a test-only config.php INSIDE that private tree pointing at an UNREACHABLE database. It never
 * creates, modifies, requires, reads, or deletes the checkout's real portal/config/config.php.
 *
 * The approval logic lives in PURE helpers (fingerprints, decision resolution, state, gate), proven here
 * with injected data and NO database. The DB-backed wrappers are proven to FAIL CLOSED against the
 * unreachable fixture DB (a query attempt fails, so approval is refused — never silently allowed). Exit 0 =
 * all pass.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$tmpParent = realpath(sys_get_temp_dir());
if ($tmpParent === false || $tmpParent === '') { fwrite(STDERR, "no usable temp dir\n"); exit(2); }
$FIXTURE_PREFIX = 'mp-p4a4-';
$root = $tmpParent . DIRECTORY_SEPARATOR . $FIXTURE_PREFIX . bin2hex(random_bytes(9));

$hermetic_rmtree = static function (string $dir) use ($tmpParent, $FIXTURE_PREFIX): void {
    if ($dir === '' || is_link($dir)) return;
    $real = realpath($dir);
    if ($real === false) return;
    $realN   = str_replace('\\', '/', $real);
    $parentN = str_replace('\\', '/', $tmpParent);
    if (strpos($realN, $parentN . '/') !== 0) return;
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
// scripts.php is copied too so the PURE autonomous-enqueue precheck (mp_enqueue_precheck) can be proven here
// without a database; its DB-touching sibling mp_enqueue_locked_script() is never called in this DB-free test.
foreach (['bootstrap.php', 'script_catalog.php', 'automation_approval.php', 'scripts.php'] as $f) {
    if (!@copy($portalDir . '/lib/' . $f, $root . '/portal/lib/' . $f)) { fwrite(STDERR, "copy failed: $f\n"); exit(2); }
}

/* Unreachable DB placeholder — never a credential (127.0.0.1:1 refuses instantly; obvious fakes; empty pass). */
$php = "<?php\nreturn " . var_export([
    'db' => ['host' => '127.0.0.1', 'port' => 1, 'name' => 'mp_p4a4_unreachable', 'user' => 'mp_p4a4_unreachable', 'pass' => '', 'charset' => 'utf8mb4'],
], true) . ";\n";
if (file_put_contents($root . '/portal/config/config.php', $php) === false) { fwrite(STDERR, "could not write the fixture config\n"); exit(2); }

if (!function_exists('mb_internal_encoding')) { function mb_internal_encoding($encoding = null) { return true; } }

require_once $root . '/portal/lib/script_catalog.php';       // the COPY — provenance timestamp validation
require_once $root . '/portal/lib/automation_approval.php';  // the COPY, confined to the private temp tree
require_once $root . '/portal/lib/scripts.php';               // the COPY — for the PURE mp_enqueue_precheck only

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

/* A canonical, valid script row (hand-authored, non-AI). Runtime-only fields are included deliberately to
   prove they DO NOT affect the fingerprint. */
$script = [
    'id' => 7, 'name' => 'Clear temp', 'description' => 'desc', 'language' => 'powershell', 'platform' => 'powershell',
    'risk_level' => 'low', 'generated_by_ai' => 0, 'review_required' => 0, 'ai_review_status' => 'none',
    'version' => 3, 'body' => "Write-Output 'hello'\nRemove-Item x",
    // runtime-only:
    'run_count' => 42, 'is_enabled' => 1, 'last_run_at' => '2026-07-15 00:00:00', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-07-15 00:00:00',
];
$fp0 = automation_approval_script_fingerprint($script);

/* ── 1. Fingerprint: valid shape, determinism, order-independence. ─────────────────────────────────── */
t('script fingerprint is lowercase 64-hex', (bool)preg_match('/^[0-9a-f]{64}$/', $fp0));
t('script fingerprint is deterministic for identical data', automation_approval_script_fingerprint($script) === $fp0);
// Same material data, different associative-array insertion order → SAME fingerprint.
$reordered = [];
foreach (array_reverse(array_keys($script)) as $k) { $reordered[$k] = $script[$k]; }
t('script fingerprint is independent of array insertion order', automation_approval_script_fingerprint($reordered) === $fp0);
t('legacy script fingerprint remains byte-identical to the pre-provenance contract',
    $fp0 === '7210727e5cc78b8d63cb9dee0d204f18c9b772db87b7a328c98f0994a594e715');
$legacyNullProvenance = array_merge($script, [
    'tenant_id' => 7, 'catalog_key' => null, 'catalog_revision' => null, 'catalog_imported_at' => null,
    'community_publication_id' => null, 'community_publisher_tenant_id' => null,
]);
t('explicitly NULL catalog/community provenance and tenant ownership do not change a legacy fingerprint',
    automation_approval_script_fingerprint($legacyNullProvenance) === $fp0);

$provenanced = array_merge($script, [
    'tenant_id' => 7, 'catalog_key' => 'fix_restart_spooler',
    'catalog_revision' => str_repeat('a', 64), 'catalog_imported_at' => '2026-08-21 12:34:56',
]);
$provenancedFp = automation_approval_script_fingerprint($provenanced);
t('complete catalog provenance creates a valid distinct approval fingerprint',
    preg_match('/^[0-9a-f]{64}$/D', $provenancedFp) === 1 && !hash_equals($fp0, $provenancedFp));
t('built-in catalog fingerprint remains byte-identical with absent or NULL community columns',
    $provenancedFp === '0b18870a76c1c0e739f8a30944f06d8f72f3fefa852f75f1aaef6bba4426f521'
    && automation_approval_script_fingerprint(array_merge($provenanced, [
        'community_publication_id' => null, 'community_publisher_tenant_id' => null,
    ])) === $provenancedFp);
t('provenanced fingerprint binds owner, stable key, and source revision',
    automation_approval_script_fingerprint(array_merge($provenanced, ['tenant_id' => 8])) !== $provenancedFp
    && automation_approval_script_fingerprint(array_merge($provenanced, ['catalog_key' => 'fix_ensure_bits_running'])) !== $provenancedFp
    && automation_approval_script_fingerprint(array_merge($provenanced, ['catalog_revision' => str_repeat('b', 64)])) !== $provenancedFp);
t('operational import timestamp is validated but does not churn an approval revision',
    automation_approval_script_fingerprint(array_merge($provenanced,
        ['catalog_imported_at' => '2026-08-22 01:02:03'])) === $provenancedFp);
t('partial provenance fails closed instead of falling back to a legacy fingerprint',
    automation_approval_script_fingerprint(array_merge($script, ['catalog_key' => 'fix_restart_spooler'])) === ''
    && automation_approval_script_fingerprint(array_merge($script, [
        'catalog_key' => 'fix_restart_spooler', 'catalog_revision' => str_repeat('a', 64),
    ])) === ''
    && automation_approval_script_fingerprint(array_merge($script, [
        'tenant_id' => 7, 'catalog_revision' => str_repeat('a', 64),
        'catalog_imported_at' => '2026-08-21 12:34:56',
    ])) === '');
t('malformed or global provenance fails closed',
    automation_approval_script_fingerprint(array_merge($provenanced, ['tenant_id' => null])) === ''
    && automation_approval_script_fingerprint(array_merge($provenanced, ['catalog_key' => 'Bad Key'])) === ''
    && automation_approval_script_fingerprint(array_merge($provenanced,
        ['catalog_revision' => strtoupper(str_repeat('a', 64))])) === ''
    && automation_approval_script_fingerprint(array_merge($provenanced,
        ['catalog_imported_at' => '2026-02-30 12:34:56'])) === '');

$community = array_merge($script, [
    'tenant_id' => 7,
    'catalog_key' => 'community_' . str_repeat('a', 32),
    'catalog_revision' => str_repeat('b', 64),
    'catalog_imported_at' => '2026-08-21 12:34:56',
    'community_publication_id' => 51,
    'community_publisher_tenant_id' => 9,
]);
$communityFp = automation_approval_script_fingerprint($community);
t('complete community provenance creates its own valid approval fingerprint contract',
    preg_match('/^[0-9a-f]{64}$/D', $communityFp) === 1
    && !hash_equals($fp0, $communityFp) && !hash_equals($provenancedFp, $communityFp));
t('community fingerprint binds importer, publisher, publication, key, and revision',
    automation_approval_script_fingerprint(array_merge($community, ['tenant_id' => 8])) !== $communityFp
    && automation_approval_script_fingerprint(array_merge($community,
        ['community_publisher_tenant_id' => 10])) !== $communityFp
    && automation_approval_script_fingerprint(array_merge($community,
        ['community_publication_id' => 52])) !== $communityFp
    && automation_approval_script_fingerprint(array_merge($community,
        ['catalog_key' => 'community_' . str_repeat('c', 32)])) !== $communityFp
    && automation_approval_script_fingerprint(array_merge($community,
        ['catalog_revision' => str_repeat('d', 64)])) !== $communityFp);
t('the same publication imported by another tenant has a distinct approval revision',
    automation_approval_script_fingerprint(array_merge($community, ['tenant_id' => 8])) !== $communityFp);
t('a publisher cannot mint community-import approval provenance in its own tenant',
    automation_approval_script_fingerprint(array_merge($community, ['tenant_id' => 9])) === '');
t('community integer IDs and normal PDO decimal strings canonicalize identically',
    automation_approval_script_fingerprint(array_merge($community, [
        'tenant_id' => '7', 'community_publisher_tenant_id' => '9', 'community_publication_id' => '51',
    ])) === $communityFp);
t('community publication identity accepts the full BIGINT wire shape without integer truncation',
    preg_match('/^[0-9a-f]{64}$/D', automation_approval_script_fingerprint(array_merge($community, [
        'community_publication_id' => '4294967296',
    ]))) === 1);
t('community import timestamp is validated but does not churn an approval revision',
    automation_approval_script_fingerprint(array_merge($community,
        ['catalog_imported_at' => '2026-08-22 01:02:03'])) === $communityFp);
t('partial or mixed community provenance fails closed',
    automation_approval_script_fingerprint(array_merge($script, ['community_publication_id' => 51])) === ''
    && automation_approval_script_fingerprint(array_merge($script,
        ['community_publisher_tenant_id' => 9])) === ''
    && automation_approval_script_fingerprint(array_merge($script, [
        'tenant_id' => 7, 'community_publication_id' => 51, 'community_publisher_tenant_id' => 9,
    ])) === ''
    && automation_approval_script_fingerprint(array_merge($provenanced, [
        'community_publication_id' => 51, 'community_publisher_tenant_id' => 9,
    ])) === ''
    && automation_approval_script_fingerprint(array_merge($provenanced, [
        'catalog_key' => 'community_' . str_repeat('a', 32),
    ])) === '');
t('malformed, incomplete, or non-positive community provenance fails closed',
    automation_approval_script_fingerprint(array_merge($community,
        ['community_publication_id' => null])) === ''
    && automation_approval_script_fingerprint(array_merge($community,
        ['community_publisher_tenant_id' => 0])) === ''
    && automation_approval_script_fingerprint(array_merge($community, ['tenant_id' => 0])) === ''
    && automation_approval_script_fingerprint(array_merge($community,
        ['catalog_key' => 'community_' . str_repeat('A', 32)])) === ''
    && automation_approval_script_fingerprint(array_merge($community,
        ['catalog_revision' => strtoupper(str_repeat('b', 64))])) === ''
    && automation_approval_script_fingerprint(array_merge($community,
        ['catalog_imported_at' => '2026-02-30 12:34:56'])) === ''
    && automation_approval_script_fingerprint(array_merge($community,
        ['community_publication_id' => '18446744073709551616'])) === '');

/* ── 2. Fingerprint sensitivity to each material field. ────────────────────────────────────────────── */
$mut = static function (array $base, array $over): array { return array_merge($base, $over); };
t('body change changes the fingerprint',            automation_approval_script_fingerprint($mut($script, ['body' => "Write-Output 'HELLO'"])) !== $fp0);
t('version change changes the fingerprint',         automation_approval_script_fingerprint($mut($script, ['version' => 4])) !== $fp0);
t('language change changes the fingerprint',        automation_approval_script_fingerprint($mut($script, ['language' => 'cmd'])) !== $fp0);
t('platform change changes the fingerprint',        automation_approval_script_fingerprint($mut($script, ['platform' => 'bash'])) !== $fp0);
t('risk_level change changes the fingerprint',      automation_approval_script_fingerprint($mut($script, ['risk_level' => 'high'])) !== $fp0);
t('generated_by_ai change changes the fingerprint', automation_approval_script_fingerprint($mut($script, ['generated_by_ai' => 1])) !== $fp0);
t('review_required change changes the fingerprint', automation_approval_script_fingerprint($mut($script, ['review_required' => 1])) !== $fp0);
t('ai_review_status change changes the fingerprint',automation_approval_script_fingerprint($mut($script, ['ai_review_status' => 'approved'])) !== $fp0);

/* ── 3. Runtime-only fields NEVER affect the fingerprint; line-ending-only body change is neutral. ──── */
$fpNoRuntime = automation_approval_script_fingerprint([
    'id' => 7, 'language' => 'powershell', 'platform' => 'powershell', 'risk_level' => 'low',
    'generated_by_ai' => 0, 'review_required' => 0, 'ai_review_status' => 'none', 'version' => 3,
    'body' => "Write-Output 'hello'\nRemove-Item x",
]);
t('runtime-only fields (run_count/is_enabled/last_run/timestamps) do not affect the fingerprint', $fpNoRuntime === $fp0);
t('a name/description-only change does not affect the SCRIPT fingerprint (not a material execution field)',
    automation_approval_script_fingerprint($mut($script, ['name' => 'Different', 'description' => 'other'])) === $fp0);
$crlf = $mut($script, ['body' => "Write-Output 'hello'\r\nRemove-Item x"]);
t('a pure CRLF/LF body re-encoding does NOT change the fingerprint', automation_approval_script_fingerprint($crlf) === $fp0);

/* ── 4. The raw body never appears in the fingerprint (only a hash of hashes). ─────────────────────── */
$secretBody = $mut($script, ['body' => 'PASSWORD=SuperSecret123! ; Write-Output done']);
$fpSecret = automation_approval_script_fingerprint($secretBody);
t('the fingerprint never contains the raw body/secret', strpos($fpSecret, 'SuperSecret123') === false && strpos($fpSecret, 'PASSWORD') === false);

/* ── 5. Schedule + automation fingerprints bind the referenced script fingerprint. ─────────────────── */
$sched = ['id' => 5, 'script_id' => 7, 'name' => 'Nightly', 'scope_type' => 'global', 'scope_id' => null,
          'recurrence' => 'daily', 'at_time' => '02:00:00', 'dow' => null, 'interval_min' => null,
          // runtime-only:
          'is_enabled' => 1, 'last_run_at' => '2026-07-15 02:00:00'];
$schFp = automation_approval_schedule_fingerprint($sched, $fp0);
t('schedule fingerprint is 64-hex', (bool)preg_match('/^[0-9a-f]{64}$/', $schFp));
t('schedule fingerprint changes when the referenced script fingerprint changes',
    automation_approval_schedule_fingerprint($sched, automation_approval_script_fingerprint($mut($script, ['version' => 9]))) !== $schFp);
t('schedule fingerprint changes when cadence changes',
    automation_approval_schedule_fingerprint($mut($sched, ['recurrence' => 'interval', 'interval_min' => 30, 'at_time' => null]), $fp0) !== $schFp);
t('schedule fingerprint changes when scope changes',
    automation_approval_schedule_fingerprint($mut($sched, ['scope_type' => 'client', 'scope_id' => 4]), $fp0) !== $schFp);
t('schedule fingerprint changes when the name changes',
    automation_approval_schedule_fingerprint($mut($sched, ['name' => 'Renamed']), $fp0) !== $schFp);
t('schedule fingerprint ignores runtime-only fields',
    automation_approval_schedule_fingerprint($mut($sched, ['is_enabled' => 0, 'last_run_at' => '2000-01-01 00:00:00']), $fp0) === $schFp);

$auto = ['id' => 9, 'script_id' => 7, 'name' => 'Low disk', 'match_rule' => 'disk', 'match_severity' => 'warning',
         'scope_type' => 'global', 'scope_id' => null, 'cooldown_min' => 60, 'max_per_day' => 10, 'is_enabled' => 1];
$auFp = automation_approval_automation_fingerprint($auto, $fp0);
t('automation fingerprint is 64-hex', (bool)preg_match('/^[0-9a-f]{64}$/', $auFp));
t('automation fingerprint changes when the referenced script fingerprint changes',
    automation_approval_automation_fingerprint($auto, automation_approval_script_fingerprint($mut($script, ['version' => 9]))) !== $auFp);
t('automation fingerprint changes when the rule changes',     automation_approval_automation_fingerprint($mut($auto, ['match_rule' => 'cpu']), $fp0) !== $auFp);
t('automation fingerprint changes when the severity changes', automation_approval_automation_fingerprint($mut($auto, ['match_severity' => 'critical']), $fp0) !== $auFp);
t('automation fingerprint changes when the scope changes',    automation_approval_automation_fingerprint($mut($auto, ['scope_type' => 'device', 'scope_id' => 2]), $fp0) !== $auFp);
t('automation fingerprint changes when the limits change',    automation_approval_automation_fingerprint($mut($auto, ['cooldown_min' => 5, 'max_per_day' => 0]), $fp0) !== $auFp);
t('automation fingerprint ignores runtime-only fields',       automation_approval_automation_fingerprint($mut($auto, ['is_enabled' => 0]), $fp0) === $auFp);

/* Malformed inputs → empty fingerprint (→ malformed / fail-closed). */
t('a script with no id yields an empty fingerprint',   automation_approval_script_fingerprint(['body' => 'x']) === '');
t('a script with no body yields an empty fingerprint', automation_approval_script_fingerprint(['id' => 1]) === '');

/* ── 6. Decision resolution: newest exact-fingerprint decision wins; everything else fails closed. ─── */
$dec = static fn (int $id, string $fp, string $d): array => ['id' => $id, 'fingerprint' => $fp, 'decision' => $d];
t('no decisions => unreviewed', automation_approval_resolve([], $fp0) === MP_APPROVAL_UNREVIEWED);
t('null decisions => storage_unavailable', automation_approval_resolve(null, $fp0) === MP_APPROVAL_STORAGE);
t('approved exact fingerprint => approved', automation_approval_resolve([$dec(1, $fp0, 'approved')], $fp0) === MP_APPROVAL_APPROVED);
t('rejected exact fingerprint => rejected', automation_approval_resolve([$dec(1, $fp0, 'rejected')], $fp0) === MP_APPROVAL_REJECTED);
// Newest (higher id) matching decision wins regardless of list order.
t('newest exact-fingerprint decision wins (reject after approve)',
    automation_approval_resolve([$dec(1, $fp0, 'approved'), $dec(2, $fp0, 'rejected')], $fp0) === MP_APPROVAL_REJECTED);
t('newest exact-fingerprint decision wins (approve after reject)',
    automation_approval_resolve([$dec(2, $fp0, 'approved'), $dec(1, $fp0, 'rejected')], $fp0) === MP_APPROVAL_APPROVED);
// A decision for a DIFFERENT (older) fingerprint never authorizes the current one.
$fpEdited = automation_approval_script_fingerprint($mut($script, ['version' => 4]));
t('an approval for an older fingerprint => stale for the current one',
    automation_approval_resolve([$dec(1, $fpEdited, 'approved')], $fp0) === MP_APPROVAL_STALE);
t('an unknown decision value fails closed as malformed',
    automation_approval_resolve([$dec(1, $fp0, 'weird')], $fp0) === MP_APPROVAL_MALFORMED);

/* ── 7. Script/subject STATE (pure), incl. AI-review fail-closed. ──────────────────────────────────── */
t('script state: missing script => missing_reference', automation_approval_script_state(null, []) === MP_APPROVAL_MISSING_REFERENCE);
t('script state: storage null => storage_unavailable',  automation_approval_script_state($script, null) === MP_APPROVAL_STORAGE);
t('script state: approved current fingerprint => approved', automation_approval_script_state($script, [$dec(1, $fp0, 'approved')]) === MP_APPROVAL_APPROVED);
t('script state: no decision => unreviewed', automation_approval_script_state($script, []) === MP_APPROVAL_UNREVIEWED);
t('script state: edited-since-approval => stale', automation_approval_script_state($script, [$dec(1, $fpEdited, 'approved')]) === MP_APPROVAL_STALE);
// AI review fails closed even with an approved operator decision for the current fingerprint.
$aiScript = $mut($script, ['generated_by_ai' => 1, 'review_required' => 1, 'ai_review_status' => 'pending']);
$aiFp = automation_approval_script_fingerprint($aiScript);
t('AI-generated script awaiting AI review => ai_review_required even if operator-approved',
    automation_approval_script_state($aiScript, [$dec(1, $aiFp, 'approved')]) === MP_APPROVAL_AI_REVIEW);
$aiOk = $mut($script, ['generated_by_ai' => 1, 'review_required' => 1, 'ai_review_status' => 'approved']);
$aiOkFp = automation_approval_script_fingerprint($aiOk);
t('AI-generated script that is AI-approved AND operator-approved => approved',
    automation_approval_script_state($aiOk, [$dec(1, $aiOkFp, 'approved')]) === MP_APPROVAL_APPROVED);
// A subject whose referenced script is missing fails closed.
t('subject state: missing referenced script => missing_reference',
    automation_approval_subject_state('schedule', $sched, null, []) === MP_APPROVAL_MISSING_REFERENCE);
t('subject state: approved current schedule fingerprint => approved',
    automation_approval_subject_state('schedule', $sched, $script, [$dec(1, $schFp, 'approved')]) === MP_APPROVAL_APPROVED);
t('subject state: edited schedule => stale',
    automation_approval_subject_state('schedule', $mut($sched, ['name' => 'x']), $script, [$dec(1, $schFp, 'approved')]) === MP_APPROVAL_STALE);

/* ── 8. Enable/dispatch gate (pure): ON allowed ONLY when subject AND script are both approved. ─────── */
t('gate: both approved => ok', automation_approval_gate(MP_APPROVAL_APPROVED, MP_APPROVAL_APPROVED)['ok'] === true);
t('gate: subject unreviewed => refused', automation_approval_gate(MP_APPROVAL_UNREVIEWED, MP_APPROVAL_APPROVED)['ok'] === false);
t('gate: script unreviewed => refused',  automation_approval_gate(MP_APPROVAL_APPROVED, MP_APPROVAL_UNREVIEWED)['ok'] === false);
t('gate: subject stale => refused',      automation_approval_gate(MP_APPROVAL_STALE, MP_APPROVAL_APPROVED)['ok'] === false);
t('gate: subject rejected => refused',   automation_approval_gate(MP_APPROVAL_REJECTED, MP_APPROVAL_APPROVED)['ok'] === false);
t('gate: storage unavailable => refused',automation_approval_gate(MP_APPROVAL_STORAGE, MP_APPROVAL_APPROVED)['ok'] === false);
t('gate: script ai_review_required => refused', automation_approval_gate(MP_APPROVAL_APPROVED, MP_APPROVAL_AI_REVIEW)['ok'] === false);
t('gate: malformed => refused',          automation_approval_gate(MP_APPROVAL_MALFORMED, MP_APPROVAL_APPROVED)['ok'] === false);
// Reason buckets map correctly (safe cron labels).
t('bucket: stale', automation_approval_reason_bucket(MP_APPROVAL_STALE) === 'stale');
t('bucket: storage', automation_approval_reason_bucket(MP_APPROVAL_STORAGE) === 'storage_unavailable');
t('bucket: missing', automation_approval_reason_bucket(MP_APPROVAL_MISSING_REFERENCE) === 'missing_reference');
t('bucket: rejected => approval_blocked', automation_approval_reason_bucket(MP_APPROVAL_REJECTED) === 'approval_blocked');
t('bucket: ai_review => approval_blocked', automation_approval_reason_bucket(MP_APPROVAL_AI_REVIEW) === 'approval_blocked');
// Refusal messages are safe: no fingerprint/body/config/db/path/secret.
foreach (['approval_blocked', 'stale', 'missing_reference', 'storage_unavailable', 'malformed'] as $bkt) {
    $m = automation_approval_refusal($bkt);
    t("refusal '$bkt' is safe (no path/secret/sql/fingerprint)",
        is_string($m) && $m !== '' && strpos($m, '/') === false && stripos($m, 'password') === false
        && stripos($m, 'sqlstate') === false && stripos($m, 'pdo') === false && !preg_match('/[0-9a-f]{32}/', $m));
}

/* ── 9. State model + labels are the fixed safe set; only "approved" is positive. ──────────────────── */
t('there are exactly eight approval states', count(automation_approval_states()) === 8);
t('approval_states are all known + include approved/rejected/stale/etc.',
    automation_approval_states() === ['approved','rejected','unreviewed','stale','missing_reference','ai_review_required','storage_unavailable','malformed']);
foreach (automation_approval_states() as $st) {
    $lbl = automation_approval_label($st);
    t("label for '$st' is safe non-empty English and not a 'safe/healthy/production-ready' synonym",
        is_string($lbl) && $lbl !== '' && stripos($lbl, 'production-ready') === false && stripos($lbl, 'healthy') === false);
}

/* ── 10. DB-backed wrappers FAIL CLOSED against the unreachable fixture DB. ─────────────────────────── */
t('decisions_for on an unreachable DB => null (storage unavailable)', automation_approval_decisions_for('script', 1) === null);
$canS = automation_approval_can_enable('schedule', 1);
$canA = automation_approval_can_enable('automation', 1);
t('can_enable(schedule) on an unreachable DB => refused (fail closed)', empty($canS['ok']));
t('can_enable(automation) on an unreachable DB => refused (fail closed)', empty($canA['ok']));
t('can_enable rejects an invalid kind (fail closed)', empty(automation_approval_can_enable('device', 1)['ok']));
t('can_enable rejects a non-positive id (fail closed)', empty(automation_approval_can_enable('schedule', 0)['ok']));
t('current_fingerprint on an unreachable DB is empty (cannot approve)', automation_approval_current_fingerprint('schedule', 1) === '');
$rec = automation_approval_record('schedule', 1, 'approved', '', 5);
t('record() on an unreachable DB refuses (no unvalidated decision)', empty($rec['ok']));
t('record() rejects an unknown decision value', empty(automation_approval_record('script', 1, 'weird', '', 5)['ok']));

/* ── 11. EFFECTIVE combined approval state (pure) — the truthful-UI helper. "Approved" ONLY when the
      subject AND its referenced script are both approved; otherwise the blocking state is surfaced (the
      subject's first). This is what the hub + approvals page badge, so a badge can never over-report. ──── */
t('effective: both approved => approved', automation_approval_effective_state(MP_APPROVAL_APPROVED, MP_APPROVAL_APPROVED) === MP_APPROVAL_APPROVED);
t('effective: subject approved, script unreviewed => script blocks (unreviewed)',
    automation_approval_effective_state(MP_APPROVAL_APPROVED, MP_APPROVAL_UNREVIEWED) === MP_APPROVAL_UNREVIEWED);
t('effective: subject approved, script rejected => script blocks (rejected)',
    automation_approval_effective_state(MP_APPROVAL_APPROVED, MP_APPROVAL_REJECTED) === MP_APPROVAL_REJECTED);
t('effective: subject approved, script ai_review_required => script blocks',
    automation_approval_effective_state(MP_APPROVAL_APPROVED, MP_APPROVAL_AI_REVIEW) === MP_APPROVAL_AI_REVIEW);
t('effective: subject approved, script stale => script blocks (stale)',
    automation_approval_effective_state(MP_APPROVAL_APPROVED, MP_APPROVAL_STALE) === MP_APPROVAL_STALE);
t('effective: subject stale, script approved => subject blocks (stale)',
    automation_approval_effective_state(MP_APPROVAL_STALE, MP_APPROVAL_APPROVED) === MP_APPROVAL_STALE);
t('effective: subject rejected, script approved => subject blocks (rejected)',
    automation_approval_effective_state(MP_APPROVAL_REJECTED, MP_APPROVAL_APPROVED) === MP_APPROVAL_REJECTED);
t('effective: subject storage_unavailable => surfaced (fail closed)',
    automation_approval_effective_state(MP_APPROVAL_STORAGE, MP_APPROVAL_APPROVED) === MP_APPROVAL_STORAGE);
t('effective: neither approved => the SUBJECT blocking state is surfaced first',
    automation_approval_effective_state(MP_APPROVAL_STALE, MP_APPROVAL_REJECTED) === MP_APPROVAL_STALE);
// The effective state reads "approved" IFF the pure enable/dispatch gate permits — the UI and the gate agree.
foreach ([[MP_APPROVAL_APPROVED, MP_APPROVAL_APPROVED], [MP_APPROVAL_APPROVED, MP_APPROVAL_UNREVIEWED],
          [MP_APPROVAL_STALE, MP_APPROVAL_APPROVED], [MP_APPROVAL_REJECTED, MP_APPROVAL_REJECTED],
          [MP_APPROVAL_APPROVED, MP_APPROVAL_AI_REVIEW]] as $pair) {
    $eff    = automation_approval_effective_state($pair[0], $pair[1]);
    $gateOk = automation_approval_gate($pair[0], $pair[1])['ok'];
    t("effective 'approved' iff the gate permits (subject={$pair[0]}, script={$pair[1]})", ($eff === MP_APPROVAL_APPROVED) === $gateOk);
}

/* ── 12. Atomic guarded context + decision recorder: invalid input rejected PURELY; against the unreachable
      DB the context fails closed and the protected mutation is NEVER invoked (no enable/dispatch can occur
      when approval cannot be confirmed under lock). The transactional locking itself is proven structurally
      by the repo guard; behaviour against a real DB is out of scope for this DB-free test. ─────────────── */
$ran  = false;
$prot = static function (array $ctx) use (&$ran): array { $ran = true; return ['ok' => true]; };
t('guarded: invalid kind refused purely (protected NOT run)', empty(automation_approval_guarded('device', 1, $prot, true)['ok']) && $ran === false);
t('guarded: non-positive id refused purely (protected NOT run)', empty(automation_approval_guarded('schedule', 0, $prot, true)['ok']) && $ran === false);
$ran = false;
$g   = automation_approval_guarded('schedule', 1, $prot, true);
t('guarded: unreachable DB => refused (fail closed)', empty($g['ok']));
t('guarded: the protected mutation is NEVER invoked when approval is unconfirmed', $ran === false);
t('guarded: the refusal is safe English (no path/secret/sql/fingerprint)',
    !isset($g['error']) || (is_string($g['error']) && strpos($g['error'], '/') === false && stripos($g['error'], 'sqlstate') === false
        && stripos($g['error'], 'pdo') === false && !preg_match('/[0-9a-f]{32}/', $g['error'])));
// The recorder rejects invalid input PURELY (before any DB work), with a specific, safe message.
t('record: unknown kind refused purely (Unknown item.)', automation_approval_record('device', 1, 'approved', 'x', 5)['error'] === 'Unknown item.');
t('record: unknown decision refused purely (Unknown decision.)', automation_approval_record('script', 1, 'weird', '', 5)['error'] === 'Unknown decision.');
t('record: rejecting with an empty reason refused purely (reason required)',
    automation_approval_record('script', 1, 'rejected', '   ', 5)['error'] === 'A reason is required to reject.');

/* ── 13. Correction 1 — the PURE autonomous-enqueue precheck: a job is enqueued only from a runnable locked
      snapshot to a valid agent; every invalid/incomplete case is 'malformed' (the dispatchers turn that into a
      failed protected result → full rollback → never counted as fired). ─────────────────────────────────── */
$okScript = ['id' => 7, 'language' => 'powershell', 'platform' => 'powershell', 'body' => "Write-Output ok"];
t('precheck: a runnable powershell snapshot to a valid agent => ok', !empty(mp_enqueue_precheck($okScript, 3)['ok']));
t('precheck: a runnable cmd snapshot => ok', !empty(mp_enqueue_precheck(['id' => 7, 'language' => 'cmd', 'platform' => 'cmd', 'body' => 'echo hi'], 3)['ok']));
t('precheck: platform defaults to language when absent (still runnable) => ok', !empty(mp_enqueue_precheck(['id' => 7, 'language' => 'powershell', 'body' => 'x'], 3)['ok']));
t('precheck: unsupported platform => malformed (no enqueue)', mp_enqueue_precheck(['id' => 7, 'language' => 'powershell', 'platform' => 'terraform', 'body' => 'x'], 3) === ['ok' => false, 'reason' => 'malformed']);
t('precheck: unsupported language => malformed (no enqueue)', mp_enqueue_precheck(['id' => 7, 'language' => 'bash', 'platform' => 'bash', 'body' => 'x'], 3) === ['ok' => false, 'reason' => 'malformed']);
t('precheck: missing body field => malformed (no enqueue)', mp_enqueue_precheck(['id' => 7, 'language' => 'powershell', 'platform' => 'powershell'], 3) === ['ok' => false, 'reason' => 'malformed']);
t('precheck: non-positive agent => malformed (no enqueue)', empty(mp_enqueue_precheck($okScript, 0)['ok']));
t('precheck: non-positive locked script id => malformed (no enqueue)', empty(mp_enqueue_precheck(['id' => 0, 'language' => 'powershell', 'platform' => 'powershell', 'body' => 'x'], 3)['ok']));

/* ── 14. Correction 3 — the PURE approval-vs-activation guard: an APPROVAL never completes prerequisites for an
      an already-live item; REJECTION is always allowed. ─────────────────────────────────────────────────── */
t('activation guard: approving an On schedule is refused', mp_approval_activation_guard('schedule', 'approved', 1, 0) !== null);
t('activation guard: approving an On automation is refused', mp_approval_activation_guard('automation', 'approved', 1, 0) !== null);
t('activation guard: approving an Off schedule is allowed', mp_approval_activation_guard('schedule', 'approved', 0, 0) === null);
t('activation guard: approving an Off automation is allowed', mp_approval_activation_guard('automation', 'approved', 0, 0) === null);
t('activation guard: approving a script referenced by an On item is refused', mp_approval_activation_guard('script', 'approved', 0, 1) !== null);
t('activation guard: approving a script referenced only by Off items is allowed', mp_approval_activation_guard('script', 'approved', 0, 0) === null);
t('activation guard: rejecting an On schedule is allowed (containment)', mp_approval_activation_guard('schedule', 'rejected', 1, 0) === null);
t('activation guard: rejecting an On automation is allowed (containment)', mp_approval_activation_guard('automation', 'rejected', 1, 0) === null);
t('activation guard: rejecting a script referenced by an On item is allowed', mp_approval_activation_guard('script', 'rejected', 0, 5) === null);
foreach (['schedule' => [1, 0], 'automation' => [1, 0], 'script' => [0, 3]] as $k => $args) {
    $m = mp_approval_activation_guard($k, 'approved', $args[0], $args[1]);
    t("activation-guard refusal for '$k' is safe (no path/secret/sql/fingerprint)",
        is_string($m) && $m !== '' && strpos($m, '/') === false && stripos($m, 'password') === false
        && stripos($m, 'sqlstate') === false && stripos($m, 'pdo') === false && !preg_match('/[0-9a-f]{32}/', $m));
}

/* ── 15. Correction 4 — truthful success copy: the flash reports the ACTUAL effective state, names a
      script-side block, and always states nothing was turned on; it never implies activation. ───────────── */
$flashApproved = mp_approval_success_flash('approved', mp_approval_effective_label(MP_APPROVAL_APPROVED, false));
$flashAi       = mp_approval_success_flash('approved', mp_approval_effective_label(MP_APPROVAL_AI_REVIEW, false));
$flashScrBlock = mp_approval_success_flash('approved', mp_approval_effective_label(MP_APPROVAL_UNREVIEWED, true));
$flashReject   = mp_approval_success_flash('rejected', mp_approval_effective_label(MP_APPROVAL_REJECTED, false));
t('success copy (approved/Approved) matches the documented example',
    $flashApproved === 'Decision recorded: approved. Effective state: Approved. Nothing was turned on.');
t('success copy (approved/AI review required) matches the documented example',
    $flashAi === 'Decision recorded: approved. Effective state: AI review required. Nothing was turned on.');
t('success copy (approved but referenced script not approved) matches the documented example',
    $flashScrBlock === 'Decision recorded: approved. Effective state: Not reviewed, because the referenced script is not approved. Nothing was turned on.');
t('success copy (rejected/Rejected) matches the documented example',
    $flashReject === 'Decision recorded: rejected. Effective state: Rejected. Nothing was turned on.');
t('effective label adds the script-block clause only when the script blocks AND state is not approved',
    mp_approval_effective_label(MP_APPROVAL_APPROVED, true) === 'Approved'
    && strpos(mp_approval_effective_label(MP_APPROVAL_UNREVIEWED, true), 'because the referenced script is not approved') !== false
    && strpos(mp_approval_effective_label(MP_APPROVAL_UNREVIEWED, false), 'because') === false);
foreach ([$flashApproved, $flashAi, $flashScrBlock, $flashReject] as $msg) {
    t('success copy never implies activation/production-readiness',
        stripos($msg, 'turned on') !== false && stripos($msg, 'runnable') === false && stripos($msg, 'enabled') === false
        && stripos($msg, 'activated') === false && stripos($msg, 'production-ready') === false && stripos($msg, 'healthy') === false);
}

/* ── 16. Corrections 2 + 3 — the DB-backed review context + expected-fingerprint-bound recorder FAIL CLOSED
      against the unreachable fixture DB: no reviewable context (so no token can be minted) and no decision is
      recorded. The under-lock fingerprint comparison + activation guard are proven structurally by the repo
      guard; behaviour against a real DB is out of scope for this DB-free test. ─────────────────────────── */
foreach (['script', 'schedule', 'automation'] as $k) {
    $rc = automation_approval_review_context($k, 1);
    t("review context ($k) on an unreachable DB => not ok, empty fingerprint (no token issuable)",
        empty($rc['ok']) && ($rc['fingerprint'] ?? 'x') === '');
}
t('review context: invalid kind => not ok', empty(automation_approval_review_context('device', 1)['ok']));
t('review context: non-positive id => not ok', empty(automation_approval_review_context('script', 0)['ok']));
t('record with an expected fingerprint still fails closed on an unreachable DB (no unvalidated decision)',
    empty(automation_approval_record('schedule', 1, 'approved', '', 5, str_repeat('a', 64))['ok']));
t('record still rejects an unknown decision purely even when an expected fingerprint is supplied',
    automation_approval_record('script', 1, 'weird', '', 5, str_repeat('a', 64))['error'] === 'Unknown decision.');

/* ── 17. Closeout Correction 3 — a reviewed-revision fingerprint is MANDATORY: a missing or malformed expected
      fingerprint fails closed BEFORE any DB work, so no decision-recording path operates without one. ─────── */
$noFp = automation_approval_record('script', 1, 'approved', 'ctx', 5, '');
t('record: an empty expected fingerprint fails closed before any DB work (reviewed-revision message)',
    empty($noFp['ok']) && stripos((string)($noFp['error'] ?? ''), 'reviewed revision') !== false);
t('record: a malformed (non-hex) expected fingerprint fails closed',
    empty(automation_approval_record('script', 1, 'approved', 'ctx', 5, 'not-a-fingerprint')['ok']));
t('record: a too-short expected fingerprint fails closed',
    empty(automation_approval_record('schedule', 1, 'approved', '', 5, str_repeat('a', 63))['ok']));
t('record: an uppercase expected fingerprint fails closed (must be lowercase 64-hex)',
    empty(automation_approval_record('automation', 1, 'approved', '', 5, str_repeat('A', 64))['ok']));
// The kind/decision/reason validation still PRECEDES the fingerprint gate (specific safe messages preserved).
t('record: unknown kind still refused as "Unknown item." even with a bad fingerprint',
    automation_approval_record('device', 1, 'approved', 'x', 5, 'bad')['error'] === 'Unknown item.');
t('record: reject with an empty reason still refused before the fingerprint gate',
    automation_approval_record('script', 1, 'rejected', '   ', 5, str_repeat('a', 64))['error'] === 'A reason is required to reject.');

/* ── 18. Closeout Correction 2 — the review context carries its OWN append-only decision history so the badge,
      history, visible fields, and token are built from ONE fetched context (never a separate fetch, never a
      collection row). ─────────────────────────────────────────────────────────────────────────────────── */
foreach (['script', 'schedule', 'automation'] as $k) {
    $rc = automation_approval_review_context($k, 1);
    t("review context ($k) exposes a 'history' key", array_key_exists('history', $rc));
    t("review context ($k) on an unreachable DB => not ok, empty fingerprint, null history (no token issuable)",
        empty($rc['ok']) && ($rc['fingerprint'] ?? 'x') === '' && $rc['history'] === null);
}
// review_context takes ONLY (kind,id): it cannot be influenced by any caller-supplied collection row, so the
// page's rendered fields necessarily come from the fetched context, never a stale list row.
$ctxRef = new ReflectionFunction('automation_approval_review_context');
t('review_context signature is exactly (kind,id) — it cannot read a collection row', $ctxRef->getNumberOfParameters() === 2);

echo "\n";
if ($FAIL > 0) { echo "PHASE 4A.4 APPROVAL TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " failed.\n"; exit(1); }
echo "PHASE 4A.4 APPROVAL TESTS PASSED: all $PASS checks passed.\n";
exit(0);
