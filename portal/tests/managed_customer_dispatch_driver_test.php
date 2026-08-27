<?php
/** Hermetic top-level contract for cron/managed_customer_dispatch.php. */
declare(strict_types=1);

$passes = 0;
$failures = 0;
function check_driver(bool $condition, string $name): void
{
    global $passes, $failures;
    if ($condition) { $passes++; echo "PASS $name\n"; }
    else { $failures++; echo "FAIL $name\n"; }
}

/** @return array{status:int,output:string} */
function run_managed_customer_driver(string $driver, string $scenario): array
{
    putenv('MP_MANAGED_CUSTOMER_DRIVER_SCENARIO=' . $scenario);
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
    putenv('MP_MANAGED_CUSTOMER_DRIVER_SCENARIO');
    return ['status'=>$status, 'output'=>$output];
}

$repoRoot = dirname(__DIR__, 2);
$prefix = 'milepost-managed-customer-driver-test-';
$fixture = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(8));
$cronDir = $fixture . DIRECTORY_SEPARATOR . 'cron';
$libDir = $fixture . DIRECTORY_SEPARATOR . 'lib';
$cleanup = static function () use ($fixture, $prefix): void {
    if (!str_starts_with(basename($fixture), $prefix)) return;
    foreach (['cron/managed_customer_dispatch.php','lib/managed_customer.php'] as $relative) {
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
$driver = $cronDir . DIRECTORY_SEPARATOR . 'managed_customer_dispatch.php';
if (!copy($repoRoot . '/portal/cron/managed_customer_dispatch.php', $driver)) {
    fwrite(STDERR, "Could not copy driver fixture.\n"); exit(2);
}
$stub = <<<'PHP'
<?php
declare(strict_types=1);
function mp_managed_customer_dispatch_enabled(): bool {
    return getenv('MP_MANAGED_CUSTOMER_DRIVER_SCENARIO') !== 'disabled';
}
function db(): stdClass { return new stdClass(); }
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
function mp_managed_customer_dispatch_due(stdClass $pdo, int $limit): array {
    static $call=0; $call++;
    $scenario=(string)getenv('MP_MANAGED_CUSTOMER_DRIVER_SCENARIO');
    if ($scenario==='failure') throw new RuntimeException('customer=secret internal failure');
    if ($scenario==='invalid') return ['due'=>1,'sent'=>0,'failed'=>0,'dead'=>0];
    if ($scenario==='aggregate' && $call===1) return ['due'=>3,'sent'=>2,'failed'=>1,'dead'=>0];
    if ($scenario==='aggregate') return ['due'=>2,'sent'=>1,'failed'=>1,'dead'=>1];
    return ['due'=>0,'sent'=>0,'failed'=>0,'dead'=>0];
}
PHP;
if (file_put_contents($libDir . DIRECTORY_SEPARATOR . 'managed_customer.php', $stub) !== strlen($stub)) {
    fwrite(STDERR, "Could not write driver stub.\n"); exit(2);
}

$disabled = run_managed_customer_driver($driver, 'disabled');
check_driver($disabled['status'] === 0 && str_contains($disabled['output'], 'dispatch disabled'),
    'default-off tick is an explicit zero-status no-op');

$idle = run_managed_customer_driver($driver, 'idle');
check_driver($idle['status'] === 0
    && (bool)preg_match('/managed customer dispatch: sent=0 deferred=0 dead=0 of 0\R$/', $idle['output']),
    'idle enabled tick emits one bounded terminal receipt');

$aggregate = run_managed_customer_driver($driver, 'aggregate');
check_driver($aggregate['status'] === 0
    && str_contains($aggregate['output'], 'WARNING: 1 managed customer event(s) dead-lettered')
    && (bool)preg_match('/managed customer dispatch: sent=3 deferred=2 dead=1 of 5\R$/', $aggregate['output']),
    'cross-tenant totals and dead-letter warning are conserved');

$failure = run_managed_customer_driver($driver, 'failure');
check_driver($failure['status'] === 1
    && str_contains($failure['output'], 'managed customer dispatch FAILED: attempted=2 failed=2')
    && !str_contains($failure['output'], 'customer=secret'),
    'tenant failures are bounded and hide exception details');

$invalid = run_managed_customer_driver($driver, 'invalid');
check_driver($invalid['status'] === 1
    && str_contains($invalid['output'], 'managed customer dispatch FAILED: attempted=2 failed=2')
    && !str_contains($invalid['output'], 'managed customer dispatch: sent='),
    'non-conserving result fails closed without a success receipt');

$workflow = (string)file_get_contents($repoRoot . '/.github/workflows/ci.yml');
check_driver(str_contains($workflow, 'php portal/tests/managed_customer_dispatch_driver_test.php'),
    'driver contract is wired into CI');

echo "\n$passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);
