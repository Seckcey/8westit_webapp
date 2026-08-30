<?php
/** Barriered second-connection worker for managed_customer_mysql_test.php. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$fixtureRoot = (string)(getenv('MILEPOST_MANAGED_CUSTOMER_TEST_FIXTURE') ?: '');
$fixtureReal = realpath($fixtureRoot);
$tempReal = realpath(sys_get_temp_dir());
if ($fixtureReal === false || $tempReal === false || is_link($fixtureRoot)
    || !str_starts_with(str_replace('\\', '/', $fixtureReal), str_replace('\\', '/', $tempReal) . '/')
    || !str_starts_with(basename($fixtureReal), 'milepost-managed-customer-mysql-test-')) {
    fwrite(STDERR, "invalid managed-customer worker fixture\n");
    exit(2);
}
$library = $fixtureReal . DIRECTORY_SEPARATOR . 'portal' . DIRECTORY_SEPARATOR
    . 'lib' . DIRECTORY_SEPARATOR . 'managed_customer_operator.php';
if (!is_file($library)) { fwrite(STDERR, "managed-customer worker library unavailable\n"); exit(2); }
require_once $library;

$scenario = (string)($argv[1] ?? '');
$workerId = (string)($argv[2] ?? '');
$operation = (string)($argv[3] ?? '');
if (preg_match('/^[a-z][a-z0-9_]{0,31}$/D', $scenario) !== 1
    || preg_match('/^[12]$/D', $workerId) !== 1
    || !in_array($operation, ['adopt', 'create', 'rename', 'identity-upgrade', 'dispatch'], true)) {
    fwrite(STDERR, "invalid managed-customer worker arguments\n");
    exit(2);
}

/** Emit one bounded result without exception or configuration detail. */
$finish = static function (array $payload, int $exitCode = 0): never {
    $raw = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    if (strlen($raw) > 2048) $raw = '{"ok":false,"error":"output_too_large"}';
    fwrite(STDOUT, $raw . "\n");
    exit($exitCode);
};

try {
    $pdo = db();
    $pdo->exec("SET time_zone = '+00:00'");
    $ready = $pdo->prepare(
        'INSERT INTO managed_customer_test_barrier_ready (scenario, worker_id) VALUES (?,?)'
    );
    $ready->execute([$scenario, (int)$workerId]);
    $released = $pdo->prepare(
        'SELECT released FROM managed_customer_test_barriers WHERE scenario = ?'
    );
    $deadline = microtime(true) + 15.0;
    do {
        $released->execute([$scenario]);
        if ((int)$released->fetchColumn() === 1) break;
        if (microtime(true) >= $deadline) {
            throw new RuntimeException('managed-customer worker barrier timed out');
        }
        usleep(20000);
    } while (true);

    $tenantId = 1;
    if ($operation === 'adopt') {
        $clientId = filter_var($argv[4] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        $expectedName = (string)($argv[5] ?? '');
        if (!is_int($clientId) || !mp_managed_customer_display_name_valid($expectedName)) {
            throw new InvalidArgumentException('invalid adoption worker target');
        }
        $result = tenant_scope(
            $tenantId,
            static fn(): array => mp_active_tenant_write(
                $pdo,
                $tenantId,
                static fn(PDO $transactionPdo): array => mp_managed_customer_adopt_client(
                    $transactionPdo,
                    $tenantId,
                    $clientId,
                    $expectedName
                )
            )
        );
        $finish(['ok'=>true, 'operation'=>'adopt', 'worker_id'=>(int)$workerId] + $result);
    }

    if ($operation === 'create') {
        $displayName = (string)($argv[4] ?? '');
        if (!mp_managed_customer_display_name_valid($displayName)) {
            throw new InvalidArgumentException('invalid create worker target');
        }
        try {
            $result = tenant_scope(
                $tenantId,
                static fn(): array => mp_managed_customer_operator_create(
                    $pdo,
                    $tenantId,
                    '8west',
                    [
                        'tenant'=>'8west',
                        'name'=>$displayName,
                        'mode'=>'apply',
                        'confirm'=>mp_managed_customer_operator_confirmation(
                            'create',
                            '8west',
                            $displayName
                        ),
                    ]
                )
            );
            $finish(['ok'=>true, 'operation'=>'create', 'outcome'=>'created', 'worker_id'=>(int)$workerId]
                + $result);
        } catch (TenantLifecycleInvalid $e) {
            $finish(['ok'=>true, 'operation'=>'create', 'outcome'=>'refused', 'worker_id'=>(int)$workerId]);
        }
    }

    if ($operation === 'rename') {
        $clientId = filter_var($argv[4] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        $expectedName = (string)($argv[5] ?? '');
        $expectedVersion = filter_var($argv[6] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        $newName = (string)($argv[7] ?? '');
        if (!is_int($clientId) || !is_int($expectedVersion)
            || !mp_managed_customer_display_name_valid($expectedName)
            || !mp_managed_customer_display_name_valid($newName)) {
            throw new InvalidArgumentException('invalid rename worker target');
        }
        try {
            $result = tenant_scope(
                $tenantId,
                static fn(): array => mp_managed_customer_operator_rename(
                    $pdo,
                    $tenantId,
                    [
                        'tenant'=>'8west',
                        'client-id'=>(string)$clientId,
                        'expected-name'=>$expectedName,
                        'expected-version'=>(string)$expectedVersion,
                        'new-name'=>$newName,
                        'mode'=>'apply',
                        'confirm'=>mp_managed_customer_operator_confirmation(
                            'rename',
                            '8west',
                            (string)$clientId,
                            (string)$expectedVersion,
                            $expectedName,
                            $newName
                        ),
                    ]
                )
            );
            $finish(['ok'=>true, 'operation'=>'rename', 'outcome'=>'renamed', 'worker_id'=>(int)$workerId]
                + $result);
        } catch (TenantLifecycleInvalid $e) {
            $finish(['ok'=>true, 'operation'=>'rename', 'outcome'=>'stale_refused', 'worker_id'=>(int)$workerId]);
        }
    }

    if ($operation === 'identity-upgrade') {
        $clientId = filter_var($argv[4] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        $customerId = (string)($argv[5] ?? '');
        $expectedName = (string)($argv[6] ?? '');
        $expectedVersion = filter_var($argv[7] ?? null, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        $identitySlug = (string)($argv[8] ?? '');
        $reportEmail = (string)($argv[9] ?? '');
        $inviteArgument = (string)($argv[10] ?? '-');
        $inviteEmail = $inviteArgument === '-' ? null : $inviteArgument;
        if (!is_int($clientId) || !is_int($expectedVersion)
            || !mp_managed_customer_uuidv4_valid($customerId)
            || !mp_managed_customer_identity_v2_display_name_valid($expectedName)
            || !mp_managed_customer_identity_v2_slug_valid($identitySlug)
            || mp_managed_customer_identity_v2_email($reportEmail) !== $reportEmail
            || ($inviteEmail !== null && mp_managed_customer_identity_v2_email($inviteEmail) !== $inviteEmail)) {
            throw new InvalidArgumentException('invalid identity-upgrade worker target');
        }
        try {
            $result = tenant_scope(
                $tenantId,
                static fn(): array => mp_active_tenant_write(
                    $pdo,
                    $tenantId,
                    static fn(PDO $transactionPdo): array => mp_managed_customer_identity_upgrade_client(
                        $transactionPdo,
                        $tenantId,
                        $clientId,
                        $customerId,
                        $expectedName,
                        $expectedVersion,
                        $identitySlug,
                        $reportEmail,
                        $inviteEmail,
                        true
                    )
                )
            );
            $finish(['ok'=>true, 'operation'=>'identity-upgrade', 'worker_id'=>(int)$workerId] + $result);
        } catch (TenantLifecycleInvalid|PDOException $e) {
            $finish([
                'ok'=>true,
                'operation'=>'identity-upgrade',
                'outcome'=>'refused',
                'worker_id'=>(int)$workerId,
            ]);
        }
    }

    $customerId = (string)($argv[4] ?? '');
    $deliveryLog = (string)($argv[5] ?? '');
    $deliveryParent = realpath(dirname($deliveryLog));
    if (!mp_managed_customer_uuidv4_valid($customerId) || $deliveryParent === false
        || !str_starts_with(str_replace('\\', '/', $deliveryParent), str_replace('\\', '/', $fixtureReal) . '/')
        || !str_starts_with(basename($deliveryLog), 'delivery-')) {
        throw new InvalidArgumentException('invalid dispatch worker target');
    }
    $CONFIG['managed_customer_dispatch']['tenant_slugs'] = ['8west'];
    $CONFIG['managed_customer_dispatch']['customer_ids'] = [$customerId];
    $CONFIG['managed_customer_dispatch']['tenant_wide_slugs'] = [];
    $sender = static function (string $rawBody, ?string &$error, ?int &$status) use (
        $deliveryLog,
        $workerId
    ): bool {
        $event = json_decode($rawBody, true, 8, JSON_THROW_ON_ERROR);
        $line = (string)($event['event_id'] ?? '') . '|' . $workerId . "\n";
        if (file_put_contents($deliveryLog, $line, FILE_APPEND | LOCK_EX) !== strlen($line)) {
            throw new RuntimeException('managed-customer delivery marker failed');
        }
        $status = 200;
        return true;
    };
    $result = tenant_scope(
        $tenantId,
        static fn(): array => mp_managed_customer_dispatch_due($pdo, 10, $sender)
    );
    $finish(['ok'=>true, 'operation'=>'dispatch', 'worker_id'=>(int)$workerId, 'result'=>$result]);
} catch (Throwable $e) {
    $finish(['ok'=>false, 'error'=>'worker_failed'], 1);
}
