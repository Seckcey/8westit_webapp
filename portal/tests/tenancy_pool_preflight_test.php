<?php
/** Phase 7 pool-activation Stage-A decision tests. CLI only, DB-free and hermetic. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$tmpParent = realpath(sys_get_temp_dir());
if ($tmpParent === false) { fwrite(STDERR, "no temp directory\n"); exit(2); }
$root = $tmpParent . DIRECTORY_SEPARATOR . 'mp-pool-preflight-' . bin2hex(random_bytes(8));
$portal = $root . '/portal';
if (!@mkdir($portal . '/lib', 0700, true) || !@mkdir($portal . '/config', 0700, true)
    || !@mkdir($portal . '/cron', 0700, true)) {
    fwrite(STDERR, "fixture creation failed\n"); exit(2);
}
register_shutdown_function(static function () use ($root): void {
    if (strpos(str_replace('\\', '/', $root), str_replace('\\', '/', sys_get_temp_dir()) . '/') !== 0) return;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $p) { $p->isDir() ? @rmdir($p->getPathname()) : @unlink($p->getPathname()); }
    @rmdir($root);
});

$source = dirname(__DIR__);
foreach (['bootstrap.php', 'tenancy.php', 'tenancy_readiness.php'] as $file) {
    if (!@copy($source . '/lib/' . $file, $portal . '/lib/' . $file)) { fwrite(STDERR, "copy failed\n"); exit(2); }
}
if (!@copy($source . '/cron/tenancy_pool_preflight.php', $portal . '/cron/tenancy_pool_preflight.php')) {
    fwrite(STDERR, "CLI copy failed\n"); exit(2);
}
if (file_put_contents($portal . '/config/config.php', "<?php\nreturn [];\n") === false) { exit(2); }
if (!function_exists('mb_internal_encoding')) { function mb_internal_encoding($encoding = null) { return true; } }
require_once $portal . '/lib/tenancy_readiness.php';

$PASS = 0; $FAIL = 0;
function t(string $name, bool $condition): void
{
    global $PASS, $FAIL;
    if ($condition) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

/** Execute the real CLI with exact argv and return [status, stdout, stderr]. */
function run_preflight_cli(string $cli, array $args): array
{
    $proc = proc_open([PHP_BINARY, $cli, ...$args], [
        0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
    ], $pipes);
    if (!is_resource($proc)) return [-1, '', ''];
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]); fclose($pipes[1]);
    $err = stream_get_contents($pipes[2]); fclose($pipes[2]);
    return [proc_close($proc), (string)$out, (string)$err];
}

$base = [
    'runtime_mode' => 'single',
    'tenant_admission_disabled' => true,
    'tenant_count' => 1,
    'house_anchor_count' => 1,
    'owner_tables_checked' => count(mp_pool_preflight_owner_tables()),
    'foreign_owner_rows' => 0,
    'agent_client_mismatches' => 0,
    'clientless_active_agents' => 0,
    'reclaimed_nonhouse_agents' => 0,
    'bad_active_enrollment_keys' => 0,
    'tenant_admission_events' => 0,
    'safety_recheck_stable' => true,
];

echo "pool activation preflight: house-only fail-closed decisions\n";
$expectedOwnerTables = array_merge(tenant_scoped_tables(), ['agents', 'audit_log']);
$actualOwnerTables = mp_pool_preflight_owner_tables();
sort($expectedOwnerTables); sort($actualOwnerTables);
t('the owner sweep tracks the whole direct-stamp vocabulary plus agents and audit_log',
    $actualOwnerTables === $expectedOwnerTables);
t('exact house-only single snapshot is GO before the flip', mp_pool_preflight_decide($base, 'single')['ok'] === true);
$pool = $base; $pool['runtime_mode'] = 'pool';
t('the same house-only ownership snapshot is GO after the pool flip', mp_pool_preflight_decide($pool, 'pool')['ok'] === true);
$malformedMode = $base; $malformedMode['runtime_mode'] = 'malformed';
t('rollback eligibility ignores an unusable mode when house ownership is still safe',
    mp_pool_house_decide($malformedMode)['ok'] === true
    && mp_pool_preflight_decide($malformedMode, 'pool')['ok'] === false);

foreach ([
    'an open tenant-admission window' => ['tenant_admission_disabled', false],
    'wrong runtime mode' => ['runtime_mode', 'pool'],
    'a second tenant row' => ['tenant_count', 2],
    'invalid house anchor' => ['house_anchor_count', 0],
    'incomplete owner-table sweep' => ['owner_tables_checked', count(mp_pool_preflight_owner_tables()) - 1],
    'foreign stamped owner' => ['foreign_owner_rows', 1],
    'agent/client split lineage' => ['agent_client_mismatches', 1],
    'live client-less agent' => ['clientless_active_agents', 1],
    'reclaimed non-house device history' => ['reclaimed_nonhouse_agents', 1],
    'bad active enrollment lineage' => ['bad_active_enrollment_keys', 1],
    'a prior tenant-admission marker' => ['tenant_admission_events', 1],
    'unstable full safety recheck' => ['safety_recheck_stable', false],
] as $name => [$key, $value]) {
    $bad = $base; $bad[$key] = $value;
    t("$name is NO-GO", mp_pool_preflight_decide($bad, 'single')['ok'] === false);
}

$missing = $base; unset($missing['foreign_owner_rows']);
t('a missing measurement is NO-GO', mp_pool_preflight_decide($missing, 'single')['ok'] === false);
$badExpected = false;
try { mp_pool_preflight_decide($base, 'POOL'); } catch (InvalidArgumentException $e) { $badExpected = true; }
t('an unknown expected mode refuses', $badExpected);

$missingHouse = $base; unset($missingHouse['tenant_count']);
t('rollback eligibility also refuses missing ownership evidence', mp_pool_house_decide($missingHouse)['ok'] === false);

// Execute the actual owner-run entry point in a child process. bootstrap.php's generic missing-config
// browser response exits 0, so the CLI must intercept that condition BEFORE loading bootstrap.
@unlink($portal . '/config/config.php');
[$cliStatus, $cliOut, $cliErr] = run_preflight_cli(
    $portal . '/cron/tenancy_pool_preflight.php', ['--stage=house-only', '--expect-mode=single']
);
$cliReceipt = json_decode(trim((string)$cliOut), true);
t('the real CLI returns bounded NO-GO JSON and exit 1 when config is missing',
    $cliStatus === 1 && $cliErr === '' && is_array($cliReceipt)
    && ($cliReceipt['ok'] ?? null) === false
    && ($cliReceipt['error'] ?? null) === 'preflight_unavailable');

[$rollbackStatus, $rollbackOut, $rollbackErr] = run_preflight_cli(
    $portal . '/cron/tenancy_pool_preflight.php', ['--stage=rollback-eligibility']
);
$rollbackReceipt = json_decode(trim((string)$rollbackOut), true);
t('rollback CLI also fails closed with bounded output when bootstrap is unavailable',
    $rollbackStatus === 1 && $rollbackErr === '' && is_array($rollbackReceipt)
    && ($rollbackReceipt['stage'] ?? null) === 'rollback-eligibility'
    && !array_key_exists('expected_mode', $rollbackReceipt)
    && ($rollbackReceipt['error'] ?? null) === 'preflight_unavailable');

$usage = "usage: php cron/tenancy_pool_preflight.php --stage=house-only --expect-mode=single|pool | --stage=rollback-eligibility\n";
foreach ([
    'missing option value' => ['--stage=rollback-eligibility', '--expect-mode'],
    'duplicate option' => ['--stage=rollback-eligibility', '--stage=rollback-eligibility'],
    'unknown option' => ['--stage=rollback-eligibility', '--surprise=yes'],
    'positional argument' => ['--stage=rollback-eligibility', 'extra'],
    'reversed house options' => ['--expect-mode=single', '--stage=house-only'],
] as $name => $args) {
    [$badStatus, $badOut, $badErr] = run_preflight_cli($portal . '/cron/tenancy_pool_preflight.php', $args);
    t("the CLI refuses $name with only fixed usage", $badStatus === 2 && $badOut === '' && $badErr === $usage);
}

// Exercise the second half of the missing-config defense directly. The CLI precheck handles the
// ordinary absent-file case above; this constant converts a disappearance at bootstrap's own check
// (the TOCTOU boundary) from the historical status-0 exit into a catchable refusal.
$bootstrapProbe = $root . '/bootstrap_missing_probe.php';
$bootstrapCode = <<<'PHP'
<?php
define('MP_BOOTSTRAP_THROW_ON_MISSING_CONFIG', true);
try {
    require __DIR__ . '/portal/lib/bootstrap.php';
} catch (RuntimeException $e) {
    echo "caught\n";
    exit(1);
}
exit(0);
PHP;
if (file_put_contents($bootstrapProbe, $bootstrapCode) === false) exit(2);
[$bootstrapStatus, $bootstrapOut, $bootstrapErr] = run_preflight_cli($bootstrapProbe, []);
t('bootstrap turns a preflight-boundary config disappearance into a catchable non-zero refusal',
    $bootstrapStatus === 1 && $bootstrapOut === "caught\n" && $bootstrapErr === '');

// Once the path exists, bootstrap still must not let an unreadable/malformed/non-array include leak
// path or parser detail. A non-array return exercises the fixed post-include boundary deterministically.
if (file_put_contents($portal . '/config/config.php', "<?php return 'not-an-array';\n") === false) exit(2);
[$invalidConfigStatus, $invalidConfigOut, $invalidConfigErr] = run_preflight_cli($bootstrapProbe, []);
t('preflight bootstrap bounds an unusable existing config to the same catchable refusal',
    $invalidConfigStatus === 1 && $invalidConfigOut === "caught\n" && $invalidConfigErr === '');

$secretSentinel = 'SHOULD_NEVER_ESCAPE_PREFLIGHT';
if (file_put_contents($portal . '/config/config.php', $secretSentinel . "\n") === false) exit(2);
[$plainStatus, $plainOut, $plainErr] = run_preflight_cli(
    $portal . '/cron/tenancy_pool_preflight.php', ['--stage=house-only', '--expect-mode=single']
);
$plainReceipt = json_decode(trim((string)$plainOut), true);
t('a plaintext/partial config cannot leak its contents outside bounded CLI JSON',
    $plainStatus === 1 && $plainErr === '' && is_array($plainReceipt)
    && ($plainReceipt['error'] ?? null) === 'preflight_unavailable'
    && !str_contains($plainOut, $secretSentinel));
@unlink($portal . '/config/config.php');

echo "\n$PASS passed, $FAIL failed\n";
exit($FAIL === 0 ? 0 : 1);
