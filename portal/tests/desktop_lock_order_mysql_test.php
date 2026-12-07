<?php
/** The Companion and script dispatch must be able to finish under the same tenant lock. */
declare(strict_types=1);
require __DIR__.'/desktop_connection_mysql_test.php';

// Each child opens its own PDO connection to the harness's disposable schema.
$worker = <<<'PHP'
require $argv[1].'/lib/tenancy.php';
require $argv[1].'/lib/desktop_cleanup.php';
$pdo = db();
$pdo->exec('SET SESSION innodb_lock_wait_timeout=20');
echo $pdo->query('SELECT CONNECTION_ID()')->fetchColumn(), "\n";
fflush(STDOUT);
try {
    $operation = $argv[2];
    if ($operation !== 'bind-inside') tenant_bind(1);
    if ($operation === 'prune') {
        $result = desktop_prune_tenant($pdo, 1, 1);
        if ($result['deleted'] !== 1) throw new RuntimeException('Expected one expired pairing');
    } else {
        desktop_transaction($pdo, static function () use ($pdo): void {
            // Pairing can first bind the tenant inside the transaction.
            tenant_bind(1);
            desktop_agent($pdo, 1, 1);
        });
    }
    echo "ok\n";
} catch (PDOException $error) {
    fwrite(STDERR, 'MySQL '.($error->errorInfo[1] ?? 'unknown')."\n");
    exit(1);
}
PHP;

$holder = db();
$holder->exec('SET SESSION innodb_lock_wait_timeout=20');
$contend = static function (string $operation) use ($p, $holder, $root, $worker): void {
    $process = null;
    $holder->beginTransaction();
    try {
        dx_check((int)$holder->query('SELECT id FROM tenants WHERE id=1 FOR UPDATE')->fetchColumn() === 1,
            "$operation holder locked the tenant");
        $process = proc_open([PHP_BINARY, '-r', $worker, '--', $root, $operation],
            [1 => ['pipe','w'], 2 => ['redirect',1]], $pipes);
        dx_check(is_resource($process), "$operation worker started");
        $read = [$pipes[1]];
        $write = $except = null;
        dx_check(stream_select($read, $write, $except, 10) === 1, "$operation worker announced its connection");
        $hello = trim((string)fgets($pipes[1]));
        dx_check(ctype_digit($hello) && (int)$hello > 0, "$operation worker connection id ($hello)");
        $connection = (int)$hello;

        // Observe this worker's actual wait from an independent autocommit connection.
        $wait = $p->prepare("SELECT trx_state FROM information_schema.innodb_trx WHERE trx_mysql_thread_id=?");
        $deadline = microtime(true) + 10;
        do {
            $wait->execute([$connection]);
            $waiting = $wait->fetchColumn() === 'LOCK WAIT';
            if ($waiting) break;
            usleep(100000);
        } while (microtime(true) < $deadline);
        dx_check($waiting, "$operation worker $connection reached LOCK WAIT");

        // The waiting Companion must leave the agent available to the tenant holder.
        $sql = 'SELECT id FROM agents WHERE tenant_id=1 AND id=1 FOR UPDATE';
        if ($operation === 'prune') $sql .= ' NOWAIT';
        dx_check((int)$holder->query($sql)->fetchColumn() === 1, "$operation holder locked the agent");
        if ($operation === 'agent') {
            $stop = mp_cleanup_stop_row($holder, 1);
            dx_check((int)($stop['agent_id'] ?? 0) === 1, 'dispatch locked the real cleanup Stop row');
            dx_check(!$p->inTransaction() && desktop_agent($p, 1, 1, false)['tenant_status'] === 'active',
                'unlocked lookup reads tenant status while dispatch holds both rows');
        }
        $holder->commit();
        $read = [$pipes[1]];
        dx_check(stream_select($read, $write, $except, 20) === 1, "$operation worker replied after commit");
        $out = trim(stream_get_contents($pipes[1]));
        fclose($pipes[1]);
        $exit = proc_close($process);
        dx_check($exit === 0 && $out === 'ok', "$operation worker finished after commit (exit $exit, $out)");
    } finally {
        if ($holder->inTransaction()) $holder->rollBack();
        if (is_resource($process)) {
            proc_terminate($process);
            if (is_resource($pipes[1])) fclose($pipes[1]);
            proc_close($process);
        }
    }
};

tenant_unbind();
dx_check(tenant_scope(999, static fn() => desktop_transaction($p, static fn() => true)),
    'a missing tenant row still lets the transaction callback run');
tenant_bind(1);
$contend('agent');
$contend('bind-inside');

$live = desktop_pair($p, ['id'=>1, 'tenant_id'=>1], $pairInput);
$shellSvc('bind', ['session_id'=>$live['pairing_id']]);
$nativeOnce = static fn(string $operation, array $data): array => desktop_native_once($p, $live['native_capability'],
    ['contract'=>MP_DESKTOP_CONTRACT, 'pairing_id'=>$live['pairing_id'], 'operation'=>$operation, 'data'=>$data]);
$requests = ['poll'=>[], 'connection'=>['version'=>1]];
foreach ($requests as $operation => $data) {
    dx_check($nativeOnce($operation, $data)['ok'] === true, "active pairing accepts $operation");
}
$p->exec("UPDATE tenants SET status='suspended' WHERE id=1");
try {
    foreach ($requests as $operation => $data) {
        $refusal = null;
        try { $nativeOnce($operation, $data); }
        catch (DesktopRefused $error) { $refusal = [$error->status, $error->reason]; }
        dx_check($refusal === [403, 'device_unavailable'], "suspended tenant refuses $operation");
    }
    // Make this pairing the first cleanup candidate even if the shared fixture retained older ones.
    $p->prepare('UPDATE desktop_interactive_sessions SET expires_at=UTC_TIMESTAMP()-INTERVAL 1 YEAR WHERE session_id=?')
        ->execute([$live['pairing_id']]);
    $contend('prune');
    $remaining = $p->prepare('SELECT 1 FROM desktop_interactive_sessions WHERE session_id=?');
    $remaining->execute([$live['pairing_id']]);
    dx_check($remaining->fetchColumn() === false, 'cleanup erased the expired pairing of a suspended tenant');
} finally {
    $p->exec("UPDATE tenants SET status='active' WHERE id=1");
}

$error = new PDOException('SELECT private_sql WHERE parameter=private_value', 1213);
$error->errorInfo = ['40001', 1213, 'private_driver_detail'];
$logFile = $root.'/desktop-http-error.log';
$previousLog = ini_set('error_log', $logFile);
dx_check($previousLog !== false, 'capture the desktop HTTP error log');
ob_start();
try {
    desktop_http_fail($error);
    $body = ob_get_contents();
} finally {
    ob_end_clean();
    ini_set('error_log', $previousLog);
}
dx_check(http_response_code() === 503 && $body === '{"ok":false,"reason":"service_unavailable"}',
    'deadlock keeps the native HTTP status and body');
$lines = is_file($logFile) ? file($logFile, FILE_IGNORE_NEW_LINES) : [];
dx_check(count($lines) === 1 && str_contains($lines[0], '1213') && str_contains($lines[0], '40001')
    && !str_contains($lines[0], 'private_'), 'one diagnostic line gives the driver code and SQLSTATE without SQL or parameters');
echo "PASS $checks desktop lock-order database assertions\n";
