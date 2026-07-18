<?php
/**
 * Phase 4A readiness — portal unit tests (Phase 4A.1). CLI only. FULLY HERMETIC.
 *
 *   php portal/tests/phase4_readiness_test.php
 *
 * DB-free, web-server-free, and fully ISOLATED FROM THE CHECKOUT. It builds a unique private portal tree
 * beneath the OS temporary directory, copies the ACTUAL current bootstrap.php / scripts.php / automation.php
 * into it, drops an empty test-only config.php INSIDE that private tree, and requires the COPY. It therefore
 * never creates, modifies, replaces, requires, reads, hashes, or deletes the checkout's real
 * portal/config/config.php, and it does not fail if one already exists. The entire temporary tree is torn
 * down on shutdown (success or failure). Test configuration is injected directly into
 * phase4_readiness_snapshot(), so no database connection is ever opened. Exit 0 = all pass.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

/* ── Build a unique, private, confined temporary portal tree ───────────────────────────────────────── */
$tmpParent = realpath(sys_get_temp_dir());
if ($tmpParent === false || $tmpParent === '') { fwrite(STDERR, "no usable temp dir\n"); exit(2); }
$FIXTURE_PREFIX = 'mp-p4a1-';
$root = $tmpParent . DIRECTORY_SEPARATOR . $FIXTURE_PREFIX . bin2hex(random_bytes(9));

/**
 * Confined recursive delete. Removes a directory tree ONLY when it resolves strictly beneath the OS temp
 * parent AND its leaf carries our unique fixture prefix AND it is not a symlink. It rejects an empty, root,
 * equal-to-parent, symlinked, or unexpected target, and never follows a symlink out of the tree.
 */
$hermetic_rmtree = static function (string $dir) use ($tmpParent, $FIXTURE_PREFIX): void {
    if ($dir === '') return;
    if (is_link($dir)) return;                                   // never delete through a symlinked root
    $real = realpath($dir);
    if ($real === false) return;                                 // already gone / unresolved
    $realN   = str_replace('\\', '/', $real);
    $parentN = str_replace('\\', '/', $tmpParent);
    if (strpos($realN, $parentN . '/') !== 0) return;            // must be strictly BELOW the temp parent
    if (strlen($realN) <= strlen($parentN) + 1) return;          // reject empty / root / equal-to-parent
    if (strncmp(basename($realN), $FIXTURE_PREFIX, strlen($FIXTURE_PREFIX)) !== 0) return; // reject unexpected
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $p) {
        $path = $p->getPathname();
        if (is_link($path) || $p->isFile()) { @unlink($path); }  // unlink a symlink itself, never recurse it
        elseif ($p->isDir()) { @rmdir($path); }
    }
    @rmdir($real);
};

// Register cleanup IMMEDIATELY — before any copy — so even a fatal tears the whole tree down.
register_shutdown_function(static function () use ($hermetic_rmtree, $root): void { $hermetic_rmtree($root); });

if (!@mkdir($root, 0700, true) || !@mkdir($root . '/portal/lib', 0700, true) || !@mkdir($root . '/portal/config', 0700, true)) {
    fwrite(STDERR, "could not create the private fixture tree\n"); exit(2);
}

echo "MP_TEMP_ROOT=$root\n";   // the repo guard asserts this path no longer exists after the process exits.

// Copy the ACTUAL current source into the private tree. The real checkout config is never read or copied.
$realLib = dirname(__DIR__) . '/lib';
foreach (['bootstrap.php', 'scripts.php', 'automation.php'] as $f) {
    if (!@copy($realLib . '/' . $f, $root . '/portal/lib/' . $f)) {
        fwrite(STDERR, "copy failed: $f\n"); exit(2);
    }
}
// Empty, test-only config INSIDE the private tree — satisfies the copied bootstrap's require (cfg() then
// returns null for every key; this test injects config explicitly, so file values are unused).
if (file_put_contents($root . '/portal/config/config.php', "<?php\nreturn [];\n") === false) {
    fwrite(STDERR, "could not write the fixture config\n"); exit(2);
}

// The copied bootstrap.php calls mb_internal_encoding() at include time. mbstring is present in CI and in
// production but may be absent on a minimal dev PHP; shim it ONLY when the extension is missing (this can
// never redeclare the built-in). The snapshot helper reaches no other mb_* function.
if (!function_exists('mb_internal_encoding')) {
    function mb_internal_encoding($encoding = null) { return true; }
}

require_once $root . '/portal/lib/automation.php';   // the COPY, confined to the private temp tree.

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

/** Find one surface item by key. */
function item(array $snap, string $key): ?array
{
    foreach ($snap['items'] as $it) { if ($it['key'] === $key) return $it; }
    return null;
}

/* ── phase4_gate_is_on: missing / malformed / false => OFF, true => ON ─────────────────────────────── */
t('gate off: null section',            phase4_gate_is_on(null) === false);
t('gate off: missing enabled key',     phase4_gate_is_on([]) === false);
t('gate off: non-array (string)',      phase4_gate_is_on('yes') === false);
t('gate off: non-array (int)',         phase4_gate_is_on(1) === false);
t('gate off: enabled=false',           phase4_gate_is_on(['enabled' => false]) === false);
t('gate off: enabled=0',               phase4_gate_is_on(['enabled' => 0]) === false);
t('gate on:  enabled=true',            phase4_gate_is_on(['enabled' => true]) === true);
t('gate on:  enabled=1',               phase4_gate_is_on(['enabled' => 1]) === true);

/* ── The overall result is NEVER production-ready, in any configuration ────────────────────────────── */
$allOn  = phase4_readiness_snapshot(['automation' => ['enabled' => true], 'ai' => ['enabled' => true]]);
$allOff = phase4_readiness_snapshot(['automation' => ['enabled' => false], 'ai' => ['enabled' => false]]);
$empty  = phase4_readiness_snapshot([]);
$live   = phase4_readiness_snapshot();   // null => reads the (throwaway, empty) fixture config
t('production_ready is false when both switches are ON',  $allOn['production_ready'] === false);
t('production_ready is false when both switches are OFF', $allOff['production_ready'] === false);
t('production_ready is false when config is empty',       $empty['production_ready'] === false);
t('production_ready is false from live (null) config',    $live['production_ready'] === false);
t('phase label is 4A',                                    $allOn['phase'] === '4A');

/* ── Event-driven automation follows automation.enabled ────────────────────────────────────────────── */
t('missing automation config => event gate_off',  item($empty, 'event_automations')['status'] === 'gate_off');
t('non-array automation => event gate_off',        item(phase4_readiness_snapshot(['automation' => 'on']), 'event_automations')['status'] === 'gate_off');
t('automation.enabled=false => event gate_off',    item($allOff, 'event_automations')['status'] === 'gate_off');
t('automation.enabled=true => gate_on_unverified', item($allOn, 'event_automations')['status'] === 'gate_on_unverified');
t('automation ON is still not production-ready',   $allOn['production_ready'] === false && item($allOn, 'event_automations')['switch_on'] === true);
t('gates.automation.enabled mirrors the switch (on)',  $allOn['gates']['automation.enabled'] === true);
t('gates.automation.enabled mirrors the switch (off)', $allOff['gates']['automation.enabled'] === false);

/* ── AI Automation Assistant follows ai.enabled (separately) ───────────────────────────────────────── */
t('missing ai config => assistant gate_off',   item($empty, 'ai_assistant')['status'] === 'gate_off');
t('non-array ai => assistant gate_off',         item(phase4_readiness_snapshot(['ai' => 'on']), 'ai_assistant')['status'] === 'gate_off');
t('ai.enabled=false => assistant gate_off',     item($allOff, 'ai_assistant')['status'] === 'gate_off');
t('ai.enabled=true => gate_on_unverified',      item($allOn, 'ai_assistant')['status'] === 'gate_on_unverified');
t('gates.ai.enabled mirrors the switch (on)',   $allOn['gates']['ai.enabled'] === true);
t('gates.ai.enabled mirrors the switch (off)',  $allOff['gates']['ai.enabled'] === false);

/* ── The two switches are independent ──────────────────────────────────────────────────────────────── */
$autoOnly = phase4_readiness_snapshot(['automation' => ['enabled' => true], 'ai' => ['enabled' => false]]);
t('automation ON, ai OFF: event on-unverified, assistant off',
    item($autoOnly, 'event_automations')['status'] === 'gate_on_unverified'
    && item($autoOnly, 'ai_assistant')['status'] === 'gate_off');

/* ── The always-audit-pending surfaces never depend on a switch ──────────────────────────────────────
   `scheduled_scripts` was in this list until Phase 4A.2 gave scheduled dispatch its own master gate
   (automation.scheduled_enabled). It is now a GATED surface, so it belongs with the gated ones below —
   asserting it is "audit_pending regardless of switches" would now assert the very default that put an
   unreviewed automation into production. Its gated behaviour is proven exhaustively in
   portal/tests/phase4a2_containment_test.php. */
// script_library stays audit_pending (its 4A.5 audit surface exists but that slice did not flip the readiness
// status). Phase 4A.6 flips self_healing_playbooks and activity_history to review_available now that their
// read-only review surfaces are delivered. None depends on a switch.
t('script_library is audit_pending regardless of switches (all on)',  item($allOn, 'script_library')['status'] === 'audit_pending');
t('script_library is audit_pending regardless of switches (all off)', item($allOff, 'script_library')['status'] === 'audit_pending');
foreach (['self_healing_playbooks', 'activity_history'] as $k) {
    t("$k is review_available regardless of switches (all on)",  item($allOn, $k)['status'] === 'review_available');
    t("$k is review_available regardless of switches (all off)", item($allOff, $k)['status'] === 'review_available');
}

/* ── Scheduled scripts follow their OWN gate (Phase 4A.2) and fail closed ──────────────────────────── */
t('missing config => scheduled gate_off', item($empty, 'scheduled_scripts')['status'] === 'gate_off');
t('scheduled_enabled absent => gate_off',  item($allOff, 'scheduled_scripts')['status'] === 'gate_off');
t('scheduled_enabled=true => gate_on_unverified',
    item(phase4_readiness_snapshot(['automation' => ['scheduled_enabled' => true]]), 'scheduled_scripts')['status'] === 'gate_on_unverified');
t('automation.enabled=true alone leaves scheduled gate_off',
    item($allOn, 'scheduled_scripts')['status'] === 'gate_off');

/* ── Every required Phase 4 surface is represented ─────────────────────────────────────────────────── */
$required = ['script_library', 'scheduled_scripts', 'event_automations', 'self_healing_playbooks', 'ai_assistant', 'activity_history'];
$present  = array_map(static fn (array $it): string => $it['key'], $allOn['items']);
$missing  = array_values(array_diff($required, $present));
t('all six required Phase 4 surfaces are present', $missing === []);
t('every item carries a renderable status', (static function () use ($allOn): bool {
    $ok = ['audit_pending' => 1, 'review_available' => 1, 'gate_off' => 1, 'gate_on_unverified' => 1];
    foreach ($allOn['items'] as $it) { if (!isset($ok[$it['status']])) return false; }
    return true;
})());

/* ── No secret / API key ever enters the snapshot (it reads only the boolean gate) ─────────────────── */
$SENTINEL_AI  = 'FAKE_APIKEY_MUST_NOT_LEAK';   // an obvious placeholder, never a real key
$SENTINEL_SEC = 'FAKE_SECRET_MUST_NOT_LEAK';
$withSecrets  = phase4_readiness_snapshot([
    'automation' => ['enabled' => true, 'thresholds' => ['disk' => 90], 'secret' => $SENTINEL_SEC],
    'ai'         => ['enabled' => true, 'api_key' => $SENTINEL_AI, 'endpoint' => 'https://example.invalid/v1'],
]);
$blob = json_encode($withSecrets);
t('snapshot carries no injected api_key value',   strpos((string)$blob, $SENTINEL_AI) === false);
t('snapshot carries no injected secret value',    strpos((string)$blob, $SENTINEL_SEC) === false);
t('snapshot carries no injected endpoint value',  strpos((string)$blob, 'example.invalid') === false);
t('snapshot carries no raw threshold array',      strpos((string)$blob, '"thresholds"') === false && strpos((string)$blob, '"disk"') === false);
t('snapshot with secrets still not production-ready', $withSecrets['production_ready'] === false);
// The gates sub-structure holds only booleans, never the source arrays.
t('gates values are strictly booleans', (static function () use ($withSecrets): bool {
    foreach ($withSecrets['gates'] as $v) { if (!is_bool($v)) return false; }
    return true;
})());

echo "\n";
if ($FAIL > 0) { echo "PHASE 4A READINESS TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " failed.\n"; exit(1); }
echo "PHASE 4A READINESS TESTS PASSED: all $PASS checks passed.\n";
exit(0);
