<?php
/**
 * Executable contract for cron/svc_dispatch.php.
 *
 * The production driver is copied beside a stub svc_notify.php so the real
 * top-level control flow can be exercised without config, a database, or HTTP.
 */
declare(strict_types=1);

$passes = 0;
$failures = 0;

function check(bool $ok, string $name): void
{
    global $passes, $failures;
    if ($ok) {
        $passes++;
        echo "PASS $name\n";
        return;
    }
    $failures++;
    echo "FAIL $name\n";
}

/** @return array{status:int,output:string} */
function run_driver(string $driver, string $scenario): array
{
    putenv('MP_SVC_DRIVER_SCENARIO=' . $scenario);
    $pipes = [];
    $process = proc_open(
        [PHP_BINARY, $driver],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
    );
    if (!is_resource($process)) {
        throw new RuntimeException('Unable to start svc dispatch fixture.');
    }
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    putenv('MP_SVC_DRIVER_SCENARIO');
    return ['status' => $status, 'output' => (string)$stdout . (string)$stderr];
}

function remove_fixture_tree(string $root): void
{
    if (!str_starts_with(basename($root), 'milepost-svc-dispatch-driver-test-')) {
        throw new RuntimeException('Refusing unsafe fixture cleanup.');
    }
    foreach (['cron/svc_dispatch.php', 'lib/svc_notify.php'] as $relative) {
        $path = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        if (is_file($path)) {
            unlink($path);
        }
    }
    @rmdir($root . DIRECTORY_SEPARATOR . 'cron');
    @rmdir($root . DIRECTORY_SEPARATOR . 'lib');
    @rmdir($root);
}

$repoRoot = dirname(__DIR__, 2);
$source = $repoRoot . DIRECTORY_SEPARATOR . 'portal' . DIRECTORY_SEPARATOR . 'cron' . DIRECTORY_SEPARATOR . 'svc_dispatch.php';
$fixture = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'milepost-svc-dispatch-driver-test-' . bin2hex(random_bytes(8));
$cronDir = $fixture . DIRECTORY_SEPARATOR . 'cron';
$libDir = $fixture . DIRECTORY_SEPARATOR . 'lib';

try {
    if (!mkdir($cronDir, 0700, true) || !mkdir($libDir, 0700, true)) {
        throw new RuntimeException('Unable to create svc dispatch fixture.');
    }
    $driver = $cronDir . DIRECTORY_SEPARATOR . 'svc_dispatch.php';
    $stub = $libDir . DIRECTORY_SEPARATOR . 'svc_notify.php';
    if (!copy($source, $driver)) {
        throw new RuntimeException('Unable to copy svc dispatch driver.');
    }
    $stubSource = <<<'PHP'
<?php
declare(strict_types=1);
function svc_enabled(): bool { return getenv('MP_SVC_DRIVER_SCENARIO') !== 'disabled'; }
function db(): stdClass { return new stdClass(); }
function mp_active_tenants(stdClass $pdo): array { return [1, 2]; }
function tenant_scope(int $tenantId, callable $fn): mixed { return $fn(); }
function svc_dispatch_due(stdClass $pdo, int $limit): array {
    static $call = 0;
    $call++;
    $scenario = (string)getenv('MP_SVC_DRIVER_SCENARIO');
    if ($scenario === 'failure') { throw new RuntimeException('fixture failure'); }
    if ($scenario === 'invalid') { return ['sent' => 0, 'failed' => 0, 'dead' => 0]; }
    if ($scenario === 'inconsistent_count') { return ['sent' => 1, 'failed' => 0, 'dead' => 0, 'due' => 0]; }
    if ($scenario === 'inconsistent_dead') { return ['sent' => 0, 'failed' => 0, 'dead' => 1, 'due' => 0]; }
    if ($scenario === 'aggregate' && $call === 1) { return ['sent' => 1, 'failed' => 2, 'dead' => 0, 'due' => 3]; }
    if ($scenario === 'aggregate') { return ['sent' => 4, 'failed' => 1, 'dead' => 1, 'due' => 5]; }
    return ['sent' => 0, 'failed' => 0, 'dead' => 0, 'due' => 0];
}
PHP;
    if (file_put_contents($stub, $stubSource) !== strlen($stubSource)) {
        throw new RuntimeException('Unable to write svc dispatch fixture.');
    }

    $idle = run_driver($driver, 'idle');
    check($idle['status'] === 0, 'idle tick exits zero');
    check((bool)preg_match('/^\[[^\]]+Z\] svc dispatch: sent=0 deferred=0 dead=0 of 0\R$/', $idle['output']), 'idle tick emits bounded terminal summary');

    $aggregate = run_driver($driver, 'aggregate');
    check($aggregate['status'] === 0, 'aggregate tick exits zero');
    check(str_contains($aggregate['output'], 'WARNING: 1 svc event(s) dead-lettered'), 'aggregate tick preserves dead-letter warning');
    check((bool)preg_match('/svc dispatch: sent=5 deferred=3 dead=1 of 8\R$/', $aggregate['output']), 'aggregate tick emits cross-tenant totals');

    $failure = run_driver($driver, 'failure');
    check($failure['status'] === 1, 'caught dispatch failure exits nonzero');
    check(str_contains($failure['output'], 'svc dispatch FAILED: fixture failure'), 'caught dispatch failure emits explicit refusal');

    $invalid = run_driver($driver, 'invalid');
    check($invalid['status'] === 1, 'malformed dispatch result exits nonzero');
    check(str_contains($invalid['output'], 'svc dispatch FAILED: Invalid svc dispatch result.'), 'malformed dispatch result emits explicit refusal');

    $inconsistentCount = run_driver($driver, 'inconsistent_count');
    check($inconsistentCount['status'] === 1, 'non-conserving dispatch totals exit nonzero');
    check(str_contains($inconsistentCount['output'], 'svc dispatch FAILED: Inconsistent svc dispatch result.'), 'non-conserving dispatch totals emit explicit refusal');
    check(!str_contains($inconsistentCount['output'], 'svc dispatch: sent='), 'non-conserving dispatch totals emit no terminal success summary');

    $inconsistentDead = run_driver($driver, 'inconsistent_dead');
    check($inconsistentDead['status'] === 1, 'dead-not-failed dispatch totals exit nonzero');
    check(str_contains($inconsistentDead['output'], 'svc dispatch FAILED: Inconsistent svc dispatch result.'), 'dead-not-failed dispatch totals emit explicit refusal');
    check(!str_contains($inconsistentDead['output'], 'svc dispatch: sent='), 'dead-not-failed dispatch totals emit no terminal success summary');

    $disabled = run_driver($driver, 'disabled');
    check($disabled['status'] === 0, 'disabled tick exits zero');
    check(str_contains($disabled['output'], 'svc emission disabled'), 'disabled tick emits explicit no-op marker');

    $workflow = file_get_contents($repoRoot . DIRECTORY_SEPARATOR . '.github' . DIRECTORY_SEPARATOR . 'workflows' . DIRECTORY_SEPARATOR . 'ci.yml');
    check(is_string($workflow) && str_contains($workflow, 'php portal/tests/svc_dispatch_driver_test.php'), 'driver contract is wired into CI');
} finally {
    remove_fixture_tree($fixture);
}

echo "\n$passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);
