<?php
/**
 * Phase 4A.8 — assistant activation bound to the version-bound approval gate: portal unit tests. CLI only.
 * FULLY HERMETIC.
 *
 *   php portal/tests/phase4a8_assistant_approval_test.php
 *
 * DB-free, web-server-free, and ISOLATED FROM THE CHECKOUT. It builds a unique private portal tree beneath
 * the OS temporary directory, copies ai.php and its dependencies, installs the signed in-process ID
 * transport, and writes a test-only config.php inside that tree pointing at an unreachable database.
 * It never creates, modifies, requires, reads, or deletes the checkout's real portal/config/config.php.
 *
 * The assistant fingerprint canon, the PURE activation gate, and decision resolution are proven with
 * injected data and NO database. The DB-backed state/review/record paths are proven to FAIL CLOSED against
 * the unreachable fixture DB. There is no web server here, so the endpoint gate is proven through the exact
 * pure helper the endpoint calls (ai_assistant_gate). Exit 0 = all pass.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/fixtures/ai_role_transports.php';

$tmpParent = realpath(sys_get_temp_dir());
if ($tmpParent === false || $tmpParent === '') { fwrite(STDERR, "no usable temp dir\n"); exit(2); }
$FIXTURE_PREFIX = 'mp-p4a8-';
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
    || !@mkdir($root . '/portal/lib/tenant_ai', 0700, true)
    || !@mkdir($root . '/portal/config', 0700, true)) {
    fwrite(STDERR, "could not create the private fixture tree\n"); exit(2);
}
echo "MP_TEMP_ROOT=$root\n";   // the repo guard asserts this path no longer exists after the process exits.

$portalDir = dirname(__DIR__);
foreach (['bootstrap.php', 'tenancy.php', 'automation_approval.php', 'ai.php', 'ai_assistant_routing.php', 'westy_credentials.php',
    'tenant_ai/tenant_ai_contract.php', 'tenant_ai/tenant_ai_client.php', 'tenant_ai/tenant_ai_provider.php', 'tenant_ai/tenant_ai_runner.php'] as $f) {
    if (!@copy($portalDir . '/lib/' . $f, $root . '/portal/lib/' . $f)) { fwrite(STDERR, "copy failed: $f\n"); exit(2); }
}
s15_fixture_transports($root . '/portal/lib');

/* Unreachable DB placeholder — never a credential (127.0.0.1:1 refuses instantly; obvious fakes; empty pass). */
$php = "<?php\nreturn " . var_export([
    'db' => ['host' => '127.0.0.1', 'port' => 1, 'name' => 'mp_p4a8_unreachable', 'user' => 'mp_p4a8_unreachable', 'pass' => '', 'charset' => 'utf8mb4'],
], true) . ";\n";
if (file_put_contents($root . '/portal/config/config.php', $php) === false) { fwrite(STDERR, "could not write the fixture config\n"); exit(2); }

if (!function_exists('mb_internal_encoding')) { function mb_internal_encoding($encoding = null) { return true; } }

require_once $root . '/portal/lib/ai.php';   // the COPY (pulls in the bootstrap + approval copies)

$PASS = 0; $FAIL = 0;
function t(string $name, bool $cond): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

/* ── 1. The material revision contains ONLY non-secret fields. ─────────────────────────────────────── */
// Only the signed internal house route uses the built-in provider and model defaults.
s15_reset_ai();
$s15_ai['status'] = 'internal_legacy';
$CONFIG['tenant_ai'] += ['internal_tenant_id' => 41, 'internal_local_tenant_key' => '1'];
$mat = tenant_scope(1, 'ai_assistant_material');
t('material is exactly provider/model/system_prompt/diag_prompt/script_types',
    array_keys($mat) === ['provider', 'model', 'system_prompt', 'diag_prompt', 'script_types']);
t('material binds the phase-6.3 diagnostics prompt (spec §6: edits stale the approval)',
    array_key_exists('diag_prompt', $mat) && is_string($mat['diag_prompt']));
t('material defaults resolve to the built-in anthropic default model',
    $mat['provider'] === 'anthropic' && $mat['model'] === 'claude-opus-4-8');
t('material script_types match the ai_script_types() catalog keys',
    $mat['script_types'] === array_map(static fn ($x) => (string)$x['key'], ai_script_types()));
t('material carries no api key/endpoint/secret field',
    !isset($mat['api_key'], $mat['endpoint'], $mat['key'], $mat['secret'], $mat['providers']));

/* ── 2. Fingerprint: shape, determinism, and sensitivity to each material field. ───────────────────── */
$fp0 = ai_assistant_fingerprint($mat);
t('assistant fingerprint is lowercase 64-hex', (bool)preg_match('/^[0-9a-f]{64}$/', $fp0));
t('assistant fingerprint is deterministic for identical data', ai_assistant_fingerprint($mat) === $fp0);
$mut = static function (array $base, array $over): array { return array_merge($base, $over); };
t('provider change changes the fingerprint',      ai_assistant_fingerprint($mut($mat, ['provider' => 'openai'])) !== $fp0);
t('model change changes the fingerprint',         ai_assistant_fingerprint($mut($mat, ['model' => 'gpt-5'])) !== $fp0);
t('system prompt change changes the fingerprint', ai_assistant_fingerprint($mut($mat, ['system_prompt' => 'different prompt'])) !== $fp0);
t('script-type catalog change changes the fingerprint',
    ai_assistant_fingerprint($mut($mat, ['script_types' => ['powershell']])) !== $fp0);
t('script-type ORDER change changes the fingerprint (catalog order is material)',
    ai_assistant_fingerprint($mut($mat, ['script_types' => array_reverse($mat['script_types'])])) !== $fp0);

/* ── 3. Secrets NEVER affect the fingerprint (whitelist canon ignores non-material keys). ───────────── */
$withSecrets = $mut($mat, ['api_key' => 'CHANGE_ME_FAKE_API_KEY', 'endpoint' => 'https://example.invalid/',
                           'providers' => ['anthropic' => ['api_key' => 'CHANGE_ME_TOO']]]);
t('an injected api_key/endpoint/providers in the input does NOT change the fingerprint',
    ai_assistant_fingerprint($withSecrets) === $fp0);
t('the fingerprint never contains a secret substring',
    strpos(ai_assistant_fingerprint($withSecrets), 'CHANGE_ME_FAKE_API_KEY') === false
    && strpos(ai_assistant_fingerprint($withSecrets), 'example.invalid') === false);

/* ── 4. State resolution over injected decisions (the exact layer the state helper uses). ───────────── */
$dec = static fn (int $id, string $fp, string $d): array => ['id' => $id, 'fingerprint' => $fp, 'decision' => $d];
t('no decisions => unreviewed', automation_approval_resolve([], $fp0) === MP_APPROVAL_UNREVIEWED);
t('null decisions => storage_unavailable (fail closed)', automation_approval_resolve(null, $fp0) === MP_APPROVAL_STORAGE);
t('approved current fingerprint => approved', automation_approval_resolve([$dec(1, $fp0, 'approved')], $fp0) === MP_APPROVAL_APPROVED);
t('rejected current fingerprint => rejected', automation_approval_resolve([$dec(1, $fp0, 'rejected')], $fp0) === MP_APPROVAL_REJECTED);
$fpEdited = ai_assistant_fingerprint($mut($mat, ['model' => 'claude-sonnet-5']));
t('an approval for an older configuration => stale for the current one',
    automation_approval_resolve([$dec(1, $fpEdited, 'approved')], $fp0) === MP_APPROVAL_STALE);
t('newest matching decision wins (reject after approve)',
    automation_approval_resolve([$dec(1, $fp0, 'approved'), $dec(2, $fp0, 'rejected')], $fp0) === MP_APPROVAL_REJECTED);

/* ── 5. The PURE activation gate the endpoint calls: ONLY approved-current permits use. ─────────────── */
t('gate: approved => ok with no error', ai_assistant_gate(MP_APPROVAL_APPROVED) === ['ok' => true, 'reason' => 'approved', 'error' => null]);
foreach ([MP_APPROVAL_UNREVIEWED, MP_APPROVAL_REJECTED, MP_APPROVAL_STALE, MP_APPROVAL_STORAGE, MP_APPROVAL_MALFORMED] as $st) {
    $g = ai_assistant_gate($st);
    t("gate: '$st' => refused (fail closed)", empty($g['ok']) && is_string($g['error']) && $g['error'] !== '');
    t("gate refusal for '$st' is safe (no path/secret/sql/fingerprint)",
        strpos($g['error'], '/') === false && stripos($g['error'], 'password') === false
        && stripos($g['error'], 'api key') === false && stripos($g['error'], 'sqlstate') === false
        && stripos($g['error'], 'pdo') === false && !preg_match('/[0-9a-f]{32}/', $g['error']));
}
t('gate: an unknown state fails closed as approval_blocked', empty(ai_assistant_gate('weird')['ok']));

/* ── 6. The sentinel subject id is fixed and the approval plumbing admits 'assistant'. ──────────────── */
t('the assistant subject id is the fixed sentinel 1', MP_ASSISTANT_SUBJECT_ID === 1);

/* ── 7. DB-backed paths FAIL CLOSED against the unreachable fixture DB. ─────────────────────────────── */
$st = ai_assistant_approval_state();
t('approval_state() on an unreachable DB => storage_unavailable (never approved)',
    $st['state'] === MP_APPROVAL_STORAGE && preg_match('/^[0-9a-f]{64}$/', (string)$st['fingerprint']) === 1);
t('gate over the unreachable-DB state => refused (the endpoint would 403)',
    empty(ai_assistant_gate($st['state'])['ok']));
$ctx = ai_assistant_review_context();
t('review context exposes the same shape as automation_approval_review_context',
    array_key_exists('history', $ctx)
    && isset($ctx['ok'], $ctx['kind'], $ctx['id'], $ctx['subject'], $ctx['fingerprint'], $ctx['subject_state'], $ctx['effective_state'])
    && $ctx['kind'] === 'assistant' && $ctx['id'] === MP_ASSISTANT_SUBJECT_ID);
t('review context on an unreachable DB => null history, storage_unavailable (no usable approval)',
    $ctx['history'] === null && $ctx['effective_state'] === MP_APPROVAL_STORAGE);
t('review context subject carries no secrets',
    isset($ctx['subject']['provider'], $ctx['subject']['model'], $ctx['subject']['system_prompt'], $ctx['subject']['script_types'])
    && !isset($ctx['subject']['api_key'], $ctx['subject']['endpoint']));
t('record_decision on an unreachable DB fails closed (no unvalidated decision)',
    empty(ai_assistant_record_decision('approved', '', 5, str_repeat('a', 64))['ok']));
t('record_decision with an empty expected fingerprint fails closed BEFORE any DB work',
    empty(ai_assistant_record_decision('approved', '', 5, '')['ok'])
    && stripos((string)ai_assistant_record_decision('approved', '', 5, '')['error'], 'reviewed revision') !== false);
t('record_decision rejects an unknown decision purely',
    ai_assistant_record_decision('weird', '', 5, str_repeat('a', 64))['error'] === 'Unknown decision.');
t('record_decision requires a reason to reject (pure)',
    ai_assistant_record_decision('rejected', '   ', 5, str_repeat('a', 64))['error'] === 'A reason is required to reject.');
t('record_decision rejects a malformed (non-hex) expected fingerprint',
    empty(ai_assistant_record_decision('approved', '', 5, 'not-a-fingerprint')['ok']));
$threw = false;
try { ai_assistant_approval_state(); ai_assistant_review_context(); ai_assistant_record_decision('approved', '', 5, str_repeat('a', 64)); }
catch (Throwable $e) { $threw = true; }
t('no DB-backed assistant path throws on failure (fail closed, no driver message)', !$threw);

echo "\n";
if ($FAIL > 0) { echo "PHASE 4A.8 ASSISTANT APPROVAL TESTS FAILED: $FAIL of " . ($PASS + $FAIL) . " failed.\n"; exit(1); }
echo "PHASE 4A.8 ASSISTANT APPROVAL TESTS PASSED: all $PASS checks passed.\n";
exit(0);
