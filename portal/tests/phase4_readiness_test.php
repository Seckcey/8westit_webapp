<?php
/**
 * Phase 4A automation readiness — portal unit tests (Phase 4A.1). CLI only.
 *
 *   php portal/tests/phase4_readiness_test.php
 *
 * DB-FREE and web-server-free. It exercises the pure helpers phase4_gate_is_on() and
 * phase4_readiness_snapshot() in portal/lib/automation.php by INJECTING config, so it never reads the real
 * automation/ai switches and never opens a database connection.
 *
 * Including lib/automation.php pulls the bootstrap chain, which requires a config.php to exist. To stay
 * hermetic this test writes a throwaway EMPTY config ONLY if none is present, and deletes it on shutdown —
 * it never overwrites a developer's real config.php, and it never calls db(), so no DB is ever touched.
 *
 * Exit 0 = all pass.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$configPath   = dirname(__DIR__) . '/config/config.php';
$createdConfig = false;
if (!is_file($configPath)) {
    // An empty array satisfies the bootstrap include (config.php is `require`d for its return value).
    // cfg() then returns null for every key; this test injects config explicitly, so file values are unused.
    file_put_contents($configPath, "<?php\nreturn [];\n");
    $createdConfig = true;
}
// Guarantee cleanup even on a fatal — but only remove the throwaway we created ourselves.
register_shutdown_function(static function () use ($configPath, $createdConfig): void {
    if ($createdConfig && is_file($configPath)) { @unlink($configPath); }
});

// bootstrap.php calls mb_internal_encoding() at include time. mbstring is present in CI and in production,
// but may be absent on a minimal dev PHP. Provide a no-op shim ONLY when the real extension is missing
// (this can never redeclare the built-in) so the test is portable. The snapshot helper reaches no other
// mb_* function, so nothing else needs shimming.
if (!function_exists('mb_internal_encoding')) {
    function mb_internal_encoding($encoding = null) { return true; }
}

require_once __DIR__ . '/../lib/automation.php';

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
$live   = phase4_readiness_snapshot();   // null => reads the (throwaway, empty) live config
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

/* ── The always-audit-pending surfaces never depend on a switch ────────────────────────────────────── */
foreach (['script_library', 'scheduled_scripts', 'self_healing_playbooks', 'activity_history'] as $k) {
    t("$k is audit_pending regardless of switches (all on)",  item($allOn, $k)['status'] === 'audit_pending');
    t("$k is audit_pending regardless of switches (all off)", item($allOff, $k)['status'] === 'audit_pending');
}

/* ── Every required Phase 4 surface is represented ─────────────────────────────────────────────────── */
$required = ['script_library', 'scheduled_scripts', 'event_automations', 'self_healing_playbooks', 'ai_assistant', 'activity_history'];
$present  = array_map(static fn (array $it): string => $it['key'], $allOn['items']);
$missing  = array_values(array_diff($required, $present));
t('all six required Phase 4 surfaces are present', $missing === []);
t('every item carries a renderable status', (static function () use ($allOn): bool {
    $ok = ['audit_pending' => 1, 'gate_off' => 1, 'gate_on_unverified' => 1];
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
