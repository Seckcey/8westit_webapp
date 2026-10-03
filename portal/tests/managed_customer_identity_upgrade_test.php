<?php
/** Hermetic SQLite proof for upgrading an existing Safeharbor-v1 customer into identity v2. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$passes = 0;
$failures = 0;
function mciu_check(bool $condition, string $name): void
{
    global $passes, $failures;
    if ($condition) { $passes++; echo "PASS $name\n"; }
    else { $failures++; echo "FAIL $name\n"; }
}

$repoRoot = dirname(__DIR__, 2);
$tempParent = realpath(sys_get_temp_dir());
if ($tempParent === false) { fwrite(STDERR, "No temporary directory.\n"); exit(2); }
$prefix = 'milepost-identity-upgrade-test-';
$fixture = $tempParent . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(8));
$removeFixture = static function () use ($fixture, $tempParent, $prefix): void {
    $real = realpath($fixture);
    if ($real === false || is_link($fixture) || !str_starts_with(basename($real), $prefix)
        || !str_starts_with(str_replace('\\', '/', $real), str_replace('\\', '/', $tempParent) . '/')) return;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $entry) {
        if (is_link($entry->getPathname()) || $entry->isFile()) @unlink($entry->getPathname());
        elseif ($entry->isDir()) @rmdir($entry->getPathname());
    }
    @rmdir($real);
};
register_shutdown_function($removeFixture);

$libDir = $fixture . '/portal/lib';
$configDir = $fixture . '/portal/config';
if (!mkdir($libDir, 0700, true) || !mkdir($configDir, 0700, true)) {
    fwrite(STDERR, "Could not create identity-upgrade fixture.\n"); exit(2);
}
foreach ([
    'bootstrap.php','tenancy.php','managed_customer.php','suite_managed_provider.php', 'managed_customer_identity_v2.php',
    'managed_customer_identity.php','installer_delivery.php','managed_customer_operator.php',
] as $file) {
    if (!copy($repoRoot . '/portal/lib/' . $file, $libDir . '/' . $file)) {
        fwrite(STDERR, "Could not copy identity-upgrade fixture library.\n"); exit(2);
    }
}
$config = <<<'PHP'
<?php
return [
    'db'=>['host'=>'127.0.0.1','name'=>'unused','user'=>'unused','pass'=>'unused','charset'=>'utf8mb4'],
    'managed_customer_dispatch'=>[
        'enabled'=>false,'tenant_slugs'=>[],'customer_ids'=>[],'tenant_wide_slugs'=>[],
        'endpoint'=>'https://safeharbor.example.invalid/api/svc/customers.php',
        'hmac_secret'=>str_repeat('a',64),'timeout_seconds'=>1,
    ],
];
PHP;
if (file_put_contents($configDir . '/config.php', $config) !== strlen($config)) {
    fwrite(STDERR, "Could not write identity-upgrade fixture config.\n"); exit(2);
}
if (!function_exists('mb_internal_encoding')) { function mb_internal_encoding($encoding = null) { return true; } }
if (!function_exists('mb_strlen')) { function mb_strlen($value, $encoding = null) { return strlen((string)$value); } }
if (!function_exists('mb_strtolower')) { function mb_strtolower($value, $encoding = null) { return strtolower((string)$value); } }
if (!function_exists('mb_substr')) {
    function mb_substr($value, $start, $length = null, $encoding = null) {
        return substr((string)$value, (int)$start, $length === null ? null : (int)$length);
    }
}
require_once $libDir . '/managed_customer_operator.php';

$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
]);
$pdo->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY,slug TEXT NOT NULL UNIQUE,name TEXT NOT NULL,status TEXT NOT NULL)');
$pdo->exec('CREATE TABLE clients (
    id INTEGER PRIMARY KEY AUTOINCREMENT,tenant_id INTEGER NOT NULL,name TEXT NOT NULL,notes TEXT,
    suite_customer_id TEXT NULL UNIQUE,suite_customer_version INTEGER NOT NULL DEFAULT 0,
    UNIQUE(tenant_id,name))');
$pdo->exec('CREATE TABLE agents (id INTEGER PRIMARY KEY AUTOINCREMENT,client_id INTEGER)');
$pdo->exec('CREATE TABLE enrollment_keys (id INTEGER PRIMARY KEY AUTOINCREMENT,client_id INTEGER)');
$pdo->exec('CREATE TABLE managed_customer_outbox (
    id INTEGER PRIMARY KEY AUTOINCREMENT,tenant_id INTEGER NOT NULL,suite_customer_id TEXT NOT NULL,
    event_id TEXT NOT NULL UNIQUE,source_version INTEGER NOT NULL,status TEXT NOT NULL,payload_json TEXT NOT NULL,
    attempts INTEGER NOT NULL DEFAULT 0,max_attempts INTEGER NOT NULL DEFAULT 10,last_error TEXT NOT NULL DEFAULT \'\',
    last_http_status INTEGER NULL,next_attempt_at TEXT NOT NULL,delivered_at TEXT NULL,dead_lettered_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,UNIQUE(suite_customer_id,source_version))');
$pdo->exec('CREATE TABLE managed_customer_identity_bindings (
    tenant_id INTEGER NOT NULL,suite_customer_id TEXT NOT NULL,identity_tenant_slug TEXT NOT NULL UNIQUE,
    weekly_report_email TEXT NULL,owner_invite_email TEXT NULL,owner_role TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,PRIMARY KEY(tenant_id,suite_customer_id),
    UNIQUE(suite_customer_id))');
$pdo->exec('CREATE TABLE managed_customer_identity_outbox (
    id INTEGER PRIMARY KEY AUTOINCREMENT,tenant_id INTEGER NOT NULL,suite_customer_id TEXT NOT NULL,
    event_id TEXT NOT NULL UNIQUE,source_version INTEGER NOT NULL,status TEXT NOT NULL,payload_json TEXT NOT NULL,
    attempts INTEGER NOT NULL DEFAULT 0,max_attempts INTEGER NOT NULL DEFAULT 10,error_code TEXT NOT NULL DEFAULT \'\',
    http_status INTEGER NULL,next_attempt_at TEXT NOT NULL,delivered_at TEXT NULL,dead_lettered_at TEXT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,UNIQUE(tenant_id,suite_customer_id,source_version))');
$pdo->exec("INSERT INTO tenants(id,slug,name,status) VALUES
    (1,'8west','8 West IT','active'),(2,'other','Other Provider','active')");

$write = static function (int $tenantId, callable $callback) use ($pdo): mixed {
    return tenant_scope(
        $tenantId,
        static fn(): mixed => mp_active_tenant_write($pdo, $tenantId, $callback)
    );
};
$signerSecret = str_repeat('identity-upgrade-fixture-secret-', 2);
$signer = static function (string $context, string $canonical) use ($signerSecret): string {
    return hash_hmac('sha256', $canonical, hash_hmac('sha256', $context, $signerSecret, true));
};
$args = static function (
    int $clientId,
    string $customerId,
    string $name,
    int $version,
    string $slug,
    string $report,
    ?string $invite = null
): array {
    $out = [
        'operator.php','upgrade-identity','--tenant=8west','--client-id=' . $clientId,
        '--customer-id=' . $customerId,'--expected-name=' . $name,'--expected-version=' . $version,
        '--identity-tenant-slug=' . $slug,'--weekly-report-email=' . $report,
    ];
    if ($invite !== null) $out[] = '--owner-invite-email=' . $invite;
    return $out;
};
$run = static function (array $baseArgs, string $mode, ?string $confirm = null) use (
    $pdo,
    $signer
): array {
    $argv = array_merge($baseArgs, ['--mode=' . $mode]);
    if ($confirm !== null) $argv[] = '--confirm=' . $confirm;
    return mp_managed_customer_operator_run($argv, $pdo, null, $signer);
};

$clientId = $write(1, static fn(PDO $tx): int => mp_managed_customer_create_client(
    $tx, 1, '8 West Lifestyle', 'preserve notes'
));
$first = $pdo->query("SELECT suite_customer_id FROM clients WHERE id=$clientId")->fetchColumn();
$renamed = $write(1, static fn(PDO $tx): array => mp_managed_customer_rename_client(
    $tx, 1, $clientId, '8 West Lifestyle', 1, '8 West Lifestyle Test'
));
$customerId = (string)$first;
$pdo->exec("INSERT INTO agents(client_id) VALUES($clientId)");
$pdo->exec("INSERT INTO enrollment_keys(client_id) VALUES($clientId)");
$pdo->exec("UPDATE managed_customer_outbox SET delivered_at='2026-08-29 01:00:00',last_http_status=200
    WHERE suite_customer_id=" . $pdo->quote($customerId) . ' AND source_version=1');
$upgradeArgs = $args(
    $clientId, $customerId, '8 West Lifestyle Test', 2, '8-west-lifestyle',
    'reports@8westit.com', 'frank@go8west.com'
);
$beforePlan = serialize([
    $pdo->query("SELECT * FROM clients WHERE id=$clientId")->fetch(),
    $pdo->query('SELECT * FROM managed_customer_outbox WHERE suite_customer_id=' . $pdo->quote($customerId)
        . ' ORDER BY source_version')->fetchAll(),
    $pdo->query('SELECT * FROM managed_customer_identity_bindings')->fetchAll(),
    $pdo->query('SELECT * FROM managed_customer_identity_outbox')->fetchAll(),
]);
$plan = $run($upgradeArgs, 'plan');
$confirmation = (string)($plan['payload']['confirmation_required'] ?? '');
$planOutput = mp_managed_customer_operator_output($plan['payload']);
mciu_check($plan['exit_code'] === 0 && $plan['payload']['eligible'] === true
    && $plan['payload']['state'] === 'existing_active_customer'
    && $plan['payload']['customer_id'] === $customerId
    && $plan['payload']['source_version'] === 2
    && $plan['payload']['identity_event_count'] === 2
    && $plan['payload']['safeharbor_v1_apply_effect'] === 'unchanged'
    && preg_match('/^APPLY MANAGED CUSTOMER IDENTITY UPGRADE :: plan-hmac-v1=[a-f0-9]{64}$/D',
        $confirmation) === 1
    && !str_contains($planOutput, 'reports@8westit.com')
    && !str_contains($planOutput, 'frank@go8west.com')
    && serialize([
        $pdo->query("SELECT * FROM clients WHERE id=$clientId")->fetch(),
        $pdo->query('SELECT * FROM managed_customer_outbox WHERE suite_customer_id=' . $pdo->quote($customerId)
            . ' ORDER BY source_version')->fetchAll(),
        $pdo->query('SELECT * FROM managed_customer_identity_bindings')->fetchAll(),
        $pdo->query('SELECT * FROM managed_customer_identity_outbox')->fetchAll(),
    ]) === $beforePlan,
    'plan is zero-write, exact-state bound, and hides both email choices');

$changedEmailArgs = array_map(
    static fn(string $arg): string => str_starts_with($arg, '--weekly-report-email=')
        ? '--weekly-report-email=changed@example.com' : $arg,
    $upgradeArgs
);
$changedPlan = $run($changedEmailArgs, 'plan');
$wrongConfirmation = $run($changedEmailArgs, 'apply', $confirmation);
mciu_check($changedPlan['exit_code'] === 0
    && $changedPlan['payload']['confirmation_required'] !== $confirmation
    && $wrongConfirmation['exit_code'] === 2
    && serialize([
        $pdo->query('SELECT * FROM managed_customer_identity_bindings')->fetchAll(),
        $pdo->query('SELECT * FROM managed_customer_identity_outbox')->fetchAll(),
    ]) === serialize([[],[]]),
    'confirmation changes with a permanent fact and cannot authorize different input');

$applied = $run($upgradeArgs, 'apply', $confirmation);
$clientAfter = $pdo->query("SELECT * FROM clients WHERE id=$clientId")->fetch();
$v1After = $pdo->query('SELECT * FROM managed_customer_outbox WHERE suite_customer_id='
    . $pdo->quote($customerId) . ' ORDER BY source_version')->fetchAll();
$v2After = $pdo->query('SELECT * FROM managed_customer_identity_outbox WHERE suite_customer_id='
    . $pdo->quote($customerId) . ' ORDER BY source_version')->fetchAll();
$v2Payloads = array_map(static fn(array $row): array => json_decode(
    (string)$row['payload_json'], true, 16, JSON_THROW_ON_ERROR
), $v2After);
mciu_check($applied['exit_code'] === 0 && $applied['payload']['upgraded'] === true
    && $applied['payload']['safeharbor_v1_changed'] === false
    && $applied['payload']['identity_event_count'] === 2
    && $clientAfter['suite_customer_id'] === $customerId
    && (int)$clientAfter['suite_customer_version'] === 2
    && $clientAfter['name'] === '8 West Lifestyle Test'
    && $clientAfter['notes'] === 'preserve notes'
    && serialize($v1After) === serialize(unserialize($beforePlan)[1])
    && count($v2After) === 2
    && array_column($v2After, 'event_id') === array_column($v1After, 'event_id')
    && array_map('intval', array_column($v2After, 'source_version')) === [1,2]
    && array_column($v2Payloads, 'display_name') === ['8 West Lifestyle','8 West Lifestyle Test']
    && array_column($v2Payloads, 'identity_tenant_slug') === ['8-west-lifestyle','8-west-lifestyle']
    && (int)$pdo->query("SELECT COUNT(*) FROM agents WHERE client_id=$clientId")->fetchColumn() === 1
    && (int)$pdo->query("SELECT COUNT(*) FROM enrollment_keys WHERE client_id=$clientId")->fetchColumn() === 1,
    'apply adds only the permanent binding and exact v2 history while preserving the customer and Safeharbor v1');

$pdo->exec("UPDATE managed_customer_identity_outbox SET delivered_at='2026-08-29 02:00:00',http_status=200
    WHERE suite_customer_id=" . $pdo->quote($customerId) . ' AND source_version=1');
$beforeReplay = serialize([
    $pdo->query("SELECT * FROM clients WHERE id=$clientId")->fetch(),
    $pdo->query('SELECT * FROM managed_customer_outbox WHERE suite_customer_id=' . $pdo->quote($customerId)
        . ' ORDER BY source_version')->fetchAll(),
    $pdo->query('SELECT * FROM managed_customer_identity_bindings WHERE suite_customer_id='
        . $pdo->quote($customerId))->fetchAll(),
    $pdo->query('SELECT * FROM managed_customer_identity_outbox WHERE suite_customer_id='
        . $pdo->quote($customerId) . ' ORDER BY source_version')->fetchAll(),
]);
$replay = $run($upgradeArgs, 'apply', $confirmation);
mciu_check($replay['exit_code'] === 0 && $replay['payload']['upgraded'] === false
    && $replay['payload']['outcome'] === 'existing'
    && serialize([
        $pdo->query("SELECT * FROM clients WHERE id=$clientId")->fetch(),
        $pdo->query('SELECT * FROM managed_customer_outbox WHERE suite_customer_id=' . $pdo->quote($customerId)
            . ' ORDER BY source_version')->fetchAll(),
        $pdo->query('SELECT * FROM managed_customer_identity_bindings WHERE suite_customer_id='
            . $pdo->quote($customerId))->fetchAll(),
        $pdo->query('SELECT * FROM managed_customer_identity_outbox WHERE suite_customer_id='
            . $pdo->quote($customerId) . ' ORDER BY source_version')->fetchAll(),
    ]) === $beforeReplay,
    'exact apply replay is a no-op even after a legitimate delivery receipt');

$pdo->exec("UPDATE managed_customer_identity_outbox
    SET error_code='transport_error',http_status=500 WHERE suite_customer_id="
    . $pdo->quote($customerId) . ' AND source_version=1');
$tamperedReplay = $run($upgradeArgs, 'apply', $confirmation);
mciu_check($tamperedReplay['exit_code'] === 1
    && $tamperedReplay['payload']['error'] === 'operation_refused',
    'impossible delivered-state edits refuse instead of being blessed as an exact replay');

$atomicId = $write(1, static fn(PDO $tx): int => mp_managed_customer_create_client(
    $tx, 1, 'Atomic Upgrade'
));
$atomicCustomer = (string)$pdo->query("SELECT suite_customer_id FROM clients WHERE id=$atomicId")->fetchColumn();
$write(1, static fn(PDO $tx): array => mp_managed_customer_rename_client(
    $tx, 1, $atomicId, 'Atomic Upgrade', 1, 'Atomic Upgrade Current'
));
$pdo->exec("CREATE TRIGGER refuse_atomic_identity_v2 BEFORE INSERT ON managed_customer_identity_outbox
    WHEN NEW.suite_customer_id=" . $pdo->quote($atomicCustomer) . " AND NEW.source_version=2
    BEGIN SELECT RAISE(ABORT,'fixture refusal'); END");
$atomicArgs = $args(
    $atomicId, $atomicCustomer, 'Atomic Upgrade Current', 2, 'atomic-upgrade',
    'atomic@example.com'
);
$atomicPlan = $run($atomicArgs, 'plan');
$atomicApply = $run(
    $atomicArgs,
    'apply',
    (string)($atomicPlan['payload']['confirmation_required'] ?? '')
);
mciu_check($atomicApply['exit_code'] === 1
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_bindings WHERE suite_customer_id='
        . $pdo->quote($atomicCustomer))->fetchColumn() === 0
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_outbox WHERE suite_customer_id='
        . $pdo->quote($atomicCustomer))->fetchColumn() === 0,
    'a later history insert failure rolls the binding and every earlier v2 insert back together');
$pdo->exec('DROP TRIGGER refuse_atomic_identity_v2');

$crossTenantCustomer = mp_managed_customer_uuidv4();
$atomicEventId = (string)$pdo->query('SELECT event_id FROM managed_customer_outbox WHERE suite_customer_id='
    . $pdo->quote($atomicCustomer) . ' AND source_version=1')->fetchColumn();
$pdo->prepare('INSERT INTO managed_customer_identity_bindings
    (tenant_id,suite_customer_id,identity_tenant_slug,weekly_report_email,owner_invite_email,owner_role)
    VALUES (?,?,?,?,?,?)')->execute([
        2,$crossTenantCustomer,'cross-tenant-event-holder','other@example.com',null,'client_owner',
    ]);
$pdo->prepare('INSERT INTO managed_customer_identity_outbox
    (tenant_id,suite_customer_id,event_id,source_version,status,payload_json,next_attempt_at)
    VALUES (?,?,?,?,?,?,?)')->execute([
        2,$crossTenantCustomer,$atomicEventId,1,'active','{}','2026-08-29 00:00:00',
    ]);
$pdo->exec("UPDATE tenants SET status='suspended' WHERE id=2");
$crossTenantEvent = $run($atomicArgs, 'plan');
$pdo->exec("UPDATE tenants SET status='active' WHERE id=2");
mciu_check($crossTenantEvent['exit_code'] === 1
    && $crossTenantEvent['payload']['error'] === 'operation_refused'
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_bindings WHERE suite_customer_id='
        . $pdo->quote($atomicCustomer))->fetchColumn() === 0,
    'plan refuses a v1 event UUID already claimed by an inactive tenant without touching the target');

$conflictId = $write(1, static fn(PDO $tx): int => mp_managed_customer_create_client(
    $tx, 1, 'Conflicting Upgrade'
));
$conflictCustomer = (string)$pdo->query("SELECT suite_customer_id FROM clients WHERE id=$conflictId")->fetchColumn();
$conflictArgs = $args(
    $conflictId, $conflictCustomer, 'Conflicting Upgrade', 1, '8-west-lifestyle',
    'conflict@example.com'
);
$conflict = $run($conflictArgs, 'plan');
mciu_check($conflict['exit_code'] === 1 && $conflict['payload']['error'] === 'operation_refused'
    && (int)$pdo->query("SELECT COUNT(*) FROM managed_customer_identity_bindings
        WHERE identity_tenant_slug='8-west-lifestyle'")->fetchColumn() === 1,
    'a permanent slug already bound to another customer refuses without a partial repair');

$otherId = $write(2, static fn(PDO $tx): int => mp_managed_customer_create_client(
    $tx, 2, 'Other Provider Customer'
));
$otherCustomer = (string)$pdo->query("SELECT suite_customer_id FROM clients WHERE id=$otherId")->fetchColumn();
$otherArgs = $args(
    $otherId, $otherCustomer, 'Other Provider Customer', 1, 'other-customer',
    'other@example.com'
);
$otherArgs[2] = '--tenant=other';
$other = $run($otherArgs, 'plan');
$masterArgs = $args(
    $clientId, MP_MANAGED_CUSTOMER_IDENTITY_V2_MASTER_CUSTOMER_ID,
    '8 West Lifestyle Test', 2, 'master-refused', 'master@example.com'
);
$master = $run($masterArgs, 'plan');
mciu_check($other['exit_code'] === 1 && $other['payload']['error'] === 'operation_refused'
    && $master['exit_code'] === 2
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_bindings WHERE tenant_id=2')->fetchColumn() === 1,
    'non-provider tenancy and the master customer UUID are refused before any identity write');

$staleVersionArgs = array_map(
    static fn(string $arg): string => str_starts_with($arg, '--expected-version=')
        ? '--expected-version=1' : $arg,
    $atomicArgs
);
$staleNameArgs = array_map(
    static fn(string $arg): string => str_starts_with($arg, '--expected-name=')
        ? '--expected-name=Changed Name' : $arg,
    $atomicArgs
);
$staleVersion = $run($staleVersionArgs, 'plan');
$staleName = $run($staleNameArgs, 'plan');
mciu_check($staleVersion['exit_code'] === 1 && $staleName['exit_code'] === 1,
    'stale source version and changed display name refuse under the locked customer row');

$portalId = $write(1, static fn(PDO $tx): int => mp_managed_customer_create_client($tx, 1, 'Portal Only'));
$portalCustomer = (string)$pdo->query("SELECT suite_customer_id FROM clients WHERE id=$portalId")->fetchColumn();
$portalArgs = array_values(array_filter(
    $args($portalId, $portalCustomer, 'Portal Only', 1, 'portal-only', 'unused@example.test'),
    static fn(string $arg): bool => !str_starts_with($arg, '--weekly-report-email=')
));
mciu_check($run($portalArgs, 'plan')['exit_code'] === 2, 'omitting report email does not silently select portal mode');
$portalArgs[] = '--portal-only=true';
$portalPlan = $run($portalArgs, 'plan');
$portalConfirmation = (string)($portalPlan['payload']['confirmation_required'] ?? '');
mciu_check($portalPlan['exit_code'] === 0 && $portalConfirmation !== '', 'explicit portal-only plan retains exact operator confirmation');
foreach (['--weekly-report-email=real@example.test', '--owner-invite-email=owner@example.test'] as $conflictingOption) {
    mciu_check($run(array_merge($portalArgs, [$conflictingOption]), 'plan')['exit_code'] === 2,
        'portal-only mode refuses conflicting contact option');
}
$portalApplied = $run($portalArgs, 'apply', $portalConfirmation);
$portalBinding = $pdo->query('SELECT * FROM managed_customer_identity_bindings WHERE suite_customer_id='.$pdo->quote($portalCustomer))->fetch();
$portalEvent = json_decode((string)$pdo->query('SELECT payload_json FROM managed_customer_identity_outbox WHERE suite_customer_id='.$pdo->quote($portalCustomer))->fetchColumn(), true, 16, JSON_THROW_ON_ERROR);
mciu_check($portalApplied['exit_code'] === 0 && $portalBinding['weekly_report_email'] === null
    && $portalBinding['owner_invite_email'] === null && $portalEvent['schema_version'] === 3
    && $portalEvent['weekly_report_email'] === null && $portalEvent['owner_invite_email'] === null,
    'portal-only upgrade freezes explicit null facts and schema 3 bytes');
mciu_check($run($portalArgs, 'apply', $portalConfirmation)['exit_code'] === 0,
    'portal-only exact operator replay succeeds');
$write(1, static fn(PDO $tx): array => mp_managed_customer_identity_rename_client($tx, 1, $portalId, 'Portal Only', 1, 'Portal Renamed'));
$portalNext = json_decode((string)$pdo->query('SELECT payload_json FROM managed_customer_identity_outbox WHERE suite_customer_id='.$pdo->quote($portalCustomer).' AND source_version=2')->fetchColumn(), true, 16, JSON_THROW_ON_ERROR);
mciu_check($portalNext['schema_version'] === 3 && $portalNext['weekly_report_email'] === null
    && $portalNext['display_name'] === 'Portal Renamed', 'later rename preserves portal-only immutable mode');
mciu_check(tenant_bound() === null, 'identity-upgrade tests clear the structural tenant scope');
echo "\n$passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);
