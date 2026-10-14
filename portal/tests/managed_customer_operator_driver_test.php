<?php
/** Hermetic top-level contract for cron/managed_customer_operator.php. */
declare(strict_types=1);

$passes = 0;
$failures = 0;
function operator_driver_check(bool $condition, string $name): void
{
    global $passes, $failures;
    if ($condition) { $passes++; echo "PASS $name\n"; }
    else { $failures++; echo "FAIL $name\n"; }
}

/** @return array{status:int,output:string} */
function run_operator_driver(string $driver, string $scenario): array
{
    putenv('MP_MANAGED_CUSTOMER_OPERATOR_DRIVER_SCENARIO=' . $scenario);
    $pipes = [];
    $process = proc_open(
        [PHP_BINARY, $driver, 'inspect', '--tenant=8west', '--name=8 West IT'],
        [0=>['pipe','r'], 1=>['pipe','w'], 2=>['pipe','w']],
        $pipes
    );
    if (!is_resource($process)) throw new RuntimeException('Could not start operator driver fixture.');
    fclose($pipes[0]);
    $output = (string)stream_get_contents($pipes[1]) . (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $status = proc_close($process);
    putenv('MP_MANAGED_CUSTOMER_OPERATOR_DRIVER_SCENARIO');
    return ['status'=>$status, 'output'=>$output];
}

$repoRoot = dirname(__DIR__, 2);
$prefix = 'milepost-managed-customer-operator-driver-test-';
$fixture = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(8));
$cronDir = $fixture . DIRECTORY_SEPARATOR . 'cron';
$libDir = $fixture . DIRECTORY_SEPARATOR . 'lib';
$cleanup = static function () use ($fixture, $prefix): void {
    if (!str_starts_with(basename($fixture), $prefix)) return;
    foreach (['cron/managed_customer_operator.php','lib/managed_customer_operator.php'] as $relative) {
        $path = $fixture . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        if (is_file($path)) @unlink($path);
    }
    @rmdir($fixture . DIRECTORY_SEPARATOR . 'cron');
    @rmdir($fixture . DIRECTORY_SEPARATOR . 'lib');
    @rmdir($fixture);
};
register_shutdown_function($cleanup);
if (!mkdir($cronDir, 0700, true) || !mkdir($libDir, 0700, true)) {
    fwrite(STDERR, "Could not create operator driver fixture.\n"); exit(2);
}
$driver = $cronDir . DIRECTORY_SEPARATOR . 'managed_customer_operator.php';
if (!copy($repoRoot . '/portal/cron/managed_customer_operator.php', $driver)) {
    fwrite(STDERR, "Could not copy operator driver fixture.\n"); exit(2);
}
$stub = <<<'PHP'
<?php
declare(strict_types=1);
function mp_managed_customer_operator_run(array $argv): array {
    $scenario=(string)getenv('MP_MANAGED_CUSTOMER_OPERATOR_DRIVER_SCENARIO');
    if ($scenario==='throw') throw new RuntimeException('customer=secret internal failure');
    if ($scenario==='invalid') return ['exit_code'=>2,'payload'=>['ok'=>false,'error'=>'invalid_arguments']];
    if ($scenario==='unknown') return ['exit_code'=>1,'payload'=>['ok'=>false,'operation'=>'deliver-inactive-event',
        'delivered'=>null,'sender_entered'=>true,'outcome_recorded'=>null,'delivery_error'=>'delivery_outcome_unknown']];
    if ($scenario==='refused') return ['exit_code'=>1,'payload'=>['ok'=>false,'error'=>'operation_refused']];
    return ['exit_code'=>0,'payload'=>[
        'ok'=>true,'operation'=>'inspect','tenant_slug'=>'8west','found'=>false,'selector'=>'name',
    ]];
}
function mp_managed_customer_operator_output(array $payload): string {
    if ((string)getenv('MP_MANAGED_CUSTOMER_OPERATOR_DRIVER_SCENARIO')==='output_throw') {
        throw new RuntimeException('output=secret internal failure');
    }
    return json_encode($payload, JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR) . "\n";
}
PHP;
if (file_put_contents($libDir . DIRECTORY_SEPARATOR . 'managed_customer_operator.php', $stub) !== strlen($stub)) {
    fwrite(STDERR, "Could not write operator driver stub.\n"); exit(2);
}

$success = run_operator_driver($driver, 'success');
operator_driver_check($success['status'] === 0
    && $success['output'] === '{"ok":true,"operation":"inspect","tenant_slug":"8west","found":false,"selector":"name"}' . "\n",
    'successful operator entrypoint emits exactly one bounded JSON line');

$invalid = run_operator_driver($driver, 'invalid');
operator_driver_check($invalid['status'] === 2
    && $invalid['output'] === '{"ok":false,"error":"invalid_arguments"}' . "\n",
    'argument refusal preserves the dedicated exit code and fixed JSON error');

$refused = run_operator_driver($driver, 'refused');
operator_driver_check($refused['status'] === 1
    && $refused['output'] === '{"ok":false,"error":"operation_refused"}' . "\n",
    'lifecycle refusal is one fixed nonzero JSON result');

$unknown = run_operator_driver($driver, 'unknown');
$unknownPayload = json_decode($unknown['output'], true);
operator_driver_check($unknown['status'] === 1 && is_array($unknownPayload)
    && $unknownPayload['delivered'] === null && $unknownPayload['sender_entered'] === true
    && $unknownPayload['outcome_recorded'] === null
    && $unknownPayload['delivery_error'] === 'delivery_outcome_unknown',
    'entrypoint preserves an unknown delivery receipt and nonzero exit instead of claiming refusal');

$thrown = run_operator_driver($driver, 'throw');
$outputThrown = run_operator_driver($driver, 'output_throw');
operator_driver_check($thrown['status'] === 1 && $outputThrown['status'] === 1
    && $thrown['output'] === '{"ok":false,"error":"internal_error"}' . "\n"
    && $outputThrown['output'] === '{"ok":false,"error":"internal_error"}' . "\n"
    && !str_contains($thrown['output'], 'secret') && !str_contains($outputThrown['output'], 'secret'),
    'unexpected controller/output failures discard all exception detail');

$source = (string)file_get_contents($repoRoot . '/portal/cron/managed_customer_operator.php');
operator_driver_check(str_contains($source, "PHP_SAPI !== 'cli'")
    && str_contains($source, 'Forbidden: this maintenance script is CLI-only.'),
    'operator entrypoint is hard-gated to CLI execution');
$workflow = (string)file_get_contents($repoRoot . '/.github/workflows/ci.yml');
operator_driver_check(str_contains($workflow, 'php portal/tests/managed_customer_operator_driver_test.php'),
    'operator driver contract is wired into CI');

echo "\n$passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);
