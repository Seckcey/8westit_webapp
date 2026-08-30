<?php
/** Hermetic top-level contract for cron/managed_customer_identity_dispatch.php. */
declare(strict_types=1);

$passes = 0;
$failures = 0;
function mcid_driver_check(bool $condition, string $name): void
{
    global $passes, $failures;
    if ($condition) { $passes++; echo "PASS $name\n"; }
    else { $failures++; echo "FAIL $name\n"; }
}

/** @return array{status:int,output:string} */
function mcid_run_driver(string $driver, string $scenario): array
{
    putenv('MP_IDENTITY_DISPATCH_DRIVER_SCENARIO=' . $scenario);
    $pipes = [];
    $process = proc_open(
        [PHP_BINARY, $driver],
        [0=>['pipe','r'], 1=>['pipe','w'], 2=>['pipe','w']],
        $pipes
    );
    if (!is_resource($process)) throw new RuntimeException('Could not start driver fixture.');
    fclose($pipes[0]);
    $output = (string)stream_get_contents($pipes[1]) . (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $status = proc_close($process);
    putenv('MP_IDENTITY_DISPATCH_DRIVER_SCENARIO');
    return ['status' => $status, 'output' => $output];
}

$repoRoot = dirname(__DIR__, 2);
$prefix = 'milepost-managed-customer-identity-driver-test-';
$fixture = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(8));
$cronDir = $fixture . DIRECTORY_SEPARATOR . 'cron';
$libDir = $fixture . DIRECTORY_SEPARATOR . 'lib';
$cleanup = static function () use ($fixture, $prefix): void {
    if (!str_starts_with(basename($fixture), $prefix)) return;
    foreach ([
        'cron/managed_customer_identity_dispatch.php',
        'lib/managed_customer_identity_delivery.php',
    ] as $relative) {
        $path = $fixture . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        if (is_file($path)) @unlink($path);
    }
    @rmdir($fixture . DIRECTORY_SEPARATOR . 'cron');
    @rmdir($fixture . DIRECTORY_SEPARATOR . 'lib');
    @rmdir($fixture);
};
register_shutdown_function($cleanup);

if (!mkdir($cronDir, 0700, true) || !mkdir($libDir, 0700, true)) {
    fwrite(STDERR, "Could not create driver fixture.\n"); exit(2);
}
$driver = $cronDir . DIRECTORY_SEPARATOR . 'managed_customer_identity_dispatch.php';
if (!copy($repoRoot . '/portal/cron/managed_customer_identity_dispatch.php', $driver)) {
    fwrite(STDERR, "Could not copy driver fixture.\n"); exit(2);
}
$stub = <<<'PHP'
<?php
declare(strict_types=1);
function mcid_scenario(): string { return (string)getenv('MP_IDENTITY_DISPATCH_DRIVER_SCENARIO'); }
function mp_managed_customer_identity_dispatch_enabled(): bool { return mcid_scenario() !== 'disabled'; }
function mp_managed_customer_identity_dispatch_transport(): ?array {
    return mcid_scenario() === 'invalid_transport'
        ? null
        : ['endpoint'=>'https://id.example.invalid/receiver','hmac_secret'=>str_repeat('a',64),'timeout_seconds'=>1];
}
function mp_managed_customer_identity_dispatch_allowlists_required(): array {
    if (mcid_scenario() === 'invalid_allowlist') throw new RuntimeException('customer=private');
    return ['tenant_slugs'=>['8west'],'customer_ids'=>[],'tenant_wide_slugs'=>[]];
}
function mp_managed_customer_identity_dispatch_database(): stdClass {
    if (mcid_scenario() === 'db_failure') throw new RuntimeException('dsn=private');
    return new stdClass();
}
function mp_run_active_tenants(stdClass $pdo, callable $callback): array {
    $result=['attempted'=>0,'succeeded'=>0,'failed'=>0,'exit_code'=>0];
    foreach ([1,2] as $tenantId) {
        $result['attempted']++;
        try { $callback(); $result['succeeded']++; }
        catch (Throwable $e) { $result['failed']++; }
    }
    if ($result['failed'] > 0) $result['exit_code']=1;
    return $result;
}
function mp_managed_customer_identity_dispatch_due(stdClass $pdo, int $limit): array {
    static $call=0; $call++;
    $scenario=mcid_scenario();
    if ($scenario==='tenant_failure') throw new RuntimeException('email=private@example.test');
    if ($scenario==='invalid_result') return ['due'=>1,'sent'=>0,'failed'=>0,'dead'=>0];
    if ($scenario==='aggregate' && $call===1) return ['due'=>3,'sent'=>2,'failed'=>1,'dead'=>0];
    if ($scenario==='aggregate') return ['due'=>2,'sent'=>1,'failed'=>1,'dead'=>1];
    return ['due'=>0,'sent'=>0,'failed'=>0,'dead'=>0];
}
PHP;
if (file_put_contents($libDir . '/managed_customer_identity_delivery.php', $stub) !== strlen($stub)) {
    fwrite(STDERR, "Could not write driver stub.\n"); exit(2);
}

$disabled = mcid_run_driver($driver, 'disabled');
mcid_driver_check($disabled['status'] === 0 && str_contains($disabled['output'], 'dispatch disabled'),
    'default-off tick exits successfully before transport or database work');

$invalidTransport = mcid_run_driver($driver, 'invalid_transport');
mcid_driver_check($invalidTransport['status'] === 1
    && str_contains($invalidTransport['output'], 'internal_error=1')
    && !str_contains($invalidTransport['output'], 'dsn='),
    'invalid transport fails before database access and emits no detail');

$invalidAllowlist = mcid_run_driver($driver, 'invalid_allowlist');
mcid_driver_check($invalidAllowlist['status'] === 1
    && str_contains($invalidAllowlist['output'], 'internal_error=1')
    && !str_contains($invalidAllowlist['output'], 'customer=private'),
    'invalid allowlist fails before database access and hides customer facts');

$databaseFailure = mcid_run_driver($driver, 'db_failure');
mcid_driver_check($databaseFailure['status'] === 1
    && str_contains($databaseFailure['output'], 'internal_error=1')
    && !str_contains($databaseFailure['output'], 'dsn=private'),
    'missing dedicated worker database connection fails closed without leaking detail');

$idle = mcid_run_driver($driver, 'idle');
mcid_driver_check($idle['status'] === 0
    && (bool)preg_match('/managed customer identity dispatch: sent=0 deferred=0 dead=0 of 0\R$/', $idle['output']),
    'idle enabled tick prints one bounded terminal receipt');

$aggregate = mcid_run_driver($driver, 'aggregate');
mcid_driver_check($aggregate['status'] === 0
    && str_contains($aggregate['output'], 'WARNING: 1 identity event(s) dead-lettered')
    && (bool)preg_match('/managed customer identity dispatch: sent=3 deferred=2 dead=1 of 5\R$/', $aggregate['output']),
    'cross-tenant totals conserve all attempts and warn on blocked lineage');

$tenantFailure = mcid_run_driver($driver, 'tenant_failure');
mcid_driver_check($tenantFailure['status'] === 1
    && str_contains($tenantFailure['output'], 'dispatch FAILED: attempted=2 failed=2')
    && !str_contains($tenantFailure['output'], 'private@example.test'),
    'tenant-local failures are contained and sensitive exception text stays hidden');

$invalidResult = mcid_run_driver($driver, 'invalid_result');
mcid_driver_check($invalidResult['status'] === 1
    && str_contains($invalidResult['output'], 'dispatch FAILED: attempted=2 failed=2')
    && !str_contains($invalidResult['output'], 'dispatch: sent='),
    'non-conserving worker result fails closed without a success line');

$workflow = (string)file_get_contents($repoRoot . '/.github/workflows/ci.yml');
mcid_driver_check(str_contains($workflow, 'php portal/tests/managed_customer_identity_dispatch_driver_test.php'),
    'driver contract is wired into CI');

$driverSource = (string)file_get_contents(
    $repoRoot . '/portal/cron/managed_customer_identity_dispatch.php'
);
mcid_driver_check(
    str_contains(
        $driverSource,
        '* * * * * www-data /usr/bin/php /srv/8west/apps/milepost/current/cron/managed_customer_identity_dispatch.php'
    )
        && !str_contains($driverSource, '/dev/null')
        && str_contains($driverSource, 'mp_managed_customer_identity_dispatch_database()')
        && !preg_match('/\$pdo\s*=\s*db\s*\(/', $driverSource),
    'canonical cron example keeps output visible and runtime requires the dedicated database connection'
);

$mysqlJob = '';
if (preg_match(
    '/\r?\n  portal-db-tenancy:\r?\n(?<job>.*?)(?=\r?\n  [a-z][a-z0-9_-]*:\r?\n)/s',
    $workflow,
    $match
) === 1) {
    $mysqlJob = (string)$match['job'];
}
mcid_driver_check($mysqlJob !== ''
    && str_contains($mysqlJob, 'php portal/tests/managed_customer_identity_lifecycle_mysql_test.php')
    && !str_contains($mysqlJob, "github.event_name != 'pull_request'"),
    'real MySQL least-privilege proof is a pull-request gate instead of a skipped release-only job');

echo "\n$passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);
