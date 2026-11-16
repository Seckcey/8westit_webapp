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
    'managed_customer_web_onboarding.php',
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
require_once $libDir . '/managed_customer_web_onboarding.php';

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

$linkBeforeUpgrade = tenant_scope(1, static fn(): ?string => mp_managed_customer_web_owner_status_url($pdo, 1, $clientId));
mciu_check($linkBeforeUpgrade === null, 'stable-v1 client without an identity binding has no People link');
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

$changesBeforeLink = $pdo->query('SELECT total_changes()')->fetchColumn();
$upgradedLink = tenant_scope(1, static fn(): ?string => mp_managed_customer_web_owner_status_url($pdo, 1, $clientId));
mciu_check($upgradedLink === 'https://id.8westit.com/settings.php?section=people&provider=8west&customer_id=' . $customerId
    && $pdo->query('SELECT total_changes()')->fetchColumn() === $changesBeforeLink,
    'previously upgraded v1 customer with exact binding and current history gets a read-only People link');

// Bad/missing cross-app bindings must never become a guessed Settings target.
foreach (['not-a-uuid', 'A' . substr($customerId, 1), $customerId . "\n"] as $invalidId) {
    $pdo->exec('SAVEPOINT settings_link_fixture');
    foreach (['clients','managed_customer_identity_bindings','managed_customer_outbox','managed_customer_identity_outbox'] as $table) {
        $pdo->exec("UPDATE $table SET suite_customer_id=" . $pdo->quote($invalidId)
            . ' WHERE suite_customer_id=' . $pdo->quote($customerId));
    }
    $before = $pdo->query('SELECT total_changes()')->fetchColumn();
    mciu_check(tenant_scope(1, static fn(): ?string => mp_managed_customer_web_owner_status_url($pdo, 1, $clientId)) === null
        && $pdo->query('SELECT total_changes()')->fetchColumn() === $before,
        'Malformed or noncanonical binding has no Settings link and is never repaired by a read');
    $pdo->exec('ROLLBACK TO settings_link_fixture');
    $pdo->exec('RELEASE settings_link_fixture');
}
foreach (['managed_customer_outbox','managed_customer_identity_outbox','managed_customer_identity_bindings'] as $table) {
    $pdo->exec('SAVEPOINT settings_link_fixture');
    $pdo->exec("DELETE FROM $table WHERE suite_customer_id=" . $pdo->quote($customerId));
    mciu_check(tenant_scope(1, static fn(): ?string => mp_managed_customer_web_owner_status_url($pdo, 1, $clientId)) === null,
        'Missing ' . $table . ' cannot produce a Settings link');
    $pdo->exec('ROLLBACK TO settings_link_fixture');
    $pdo->exec('RELEASE settings_link_fixture');
}
mciu_check(tenant_scope(1, static fn(): ?string => mp_managed_customer_web_owner_status_url($pdo, 1, 0)) === null
    && tenant_scope(1, static fn(): ?string => mp_managed_customer_web_owner_status_url($pdo, 1, PHP_INT_MAX)) === null
    && tenant_scope(2, static fn(): ?string => mp_managed_customer_web_owner_status_url($pdo, 2, $clientId)) === null,
    'Invalid, unknown and foreign client selection cannot fall back to another Settings target');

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
// Initial portal-only identity: one transaction, explicit null facts, exact normalized retry.
$rowCounts = static fn(): array => [
    (int)$pdo->query('SELECT COUNT(*) FROM clients')->fetchColumn(),
    (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox')->fetchColumn(),
    (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_bindings')->fetchColumn(),
    (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_outbox')->fetchColumn(),
];
$createBase = ['operator.php','create-identity','--tenant=8west','--name=Valley Farm Markets',
    '--identity-tenant-slug=valley-farm-markets'];
$portalCreateArgs = array_merge($createBase, ['--portal-only=true']);
$beforePortalCreate = $rowCounts();
$portalCreatePlan = $run($portalCreateArgs, 'plan');
$portalCreateConfirmation = (string)($portalCreatePlan['payload']['confirmation_required'] ?? '');
$reportCreatePlan = $run(array_merge($createBase, ['--weekly-report-email=reports@example.test']), 'plan');
mciu_check($portalCreatePlan['exit_code'] === 0 && $portalCreatePlan['payload']['eligible'] === true
    && $portalCreatePlan['payload']['portal_only'] === true
    && $portalCreatePlan['payload']['owner_invite_requested'] === false
    && preg_match('/^APPLY MANAGED CUSTOMER IDENTITY CREATE :: plan-hmac-v1=[a-f0-9]{64}$/D',
        $portalCreateConfirmation) === 1
    && $reportCreatePlan['exit_code'] === 0
    && $reportCreatePlan['payload']['confirmation_required'] !== $portalCreateConfirmation
    && $rowCounts() === $beforePortalCreate,
    'portal-only create plan writes nothing and its confirmation differs from a report-contact plan');
mciu_check($run($createBase, 'plan')['exit_code'] === 2
    && $run(array_merge($createBase, ['--portal-only=yes']), 'plan')['exit_code'] === 2
    && $run(array_merge($portalCreateArgs, ['--weekly-report-email=real@example.test']), 'plan')['exit_code'] === 2
    && $run(array_merge($portalCreateArgs, ['--owner-invite-email=owner@example.test']), 'plan')['exit_code'] === 2
    && $run($portalCreateArgs, 'apply', $reportCreatePlan['payload']['confirmation_required'])['exit_code'] === 2
    && $rowCounts() === $beforePortalCreate,
    'portal-only mode is explicit, refuses contact options, and cannot reuse a report-contact confirmation');

$pdo->exec("CREATE TRIGGER refuse_portal_create BEFORE INSERT ON managed_customer_identity_outbox
    WHEN NEW.payload_json LIKE '%valley-farm-markets%' BEGIN SELECT RAISE(ABORT,'fixture refusal'); END");
$portalAtomic = $run($portalCreateArgs, 'apply', $portalCreateConfirmation);
mciu_check($portalAtomic['exit_code'] === 1 && $rowCounts() === $beforePortalCreate,
    'a refused ID event rolls back the portal-only client, Safeharbor event and binding together');
$pdo->exec('DROP TRIGGER refuse_portal_create');

$portalCreated = $run($portalCreateArgs, 'apply', $portalCreateConfirmation);
$valleyCustomer = (string)($portalCreated['payload']['customer_id'] ?? '');
$valleyBinding = $pdo->query('SELECT * FROM managed_customer_identity_bindings WHERE suite_customer_id='
    . $pdo->quote($valleyCustomer))->fetch();
$valleyV1 = json_decode((string)$pdo->query('SELECT payload_json FROM managed_customer_outbox WHERE suite_customer_id='
    . $pdo->quote($valleyCustomer))->fetchColumn(), true, 16, JSON_THROW_ON_ERROR);
$valleyV2 = json_decode((string)$pdo->query('SELECT payload_json FROM managed_customer_identity_outbox WHERE suite_customer_id='
    . $pdo->quote($valleyCustomer))->fetchColumn(), true, 16, JSON_THROW_ON_ERROR);
$afterPortalCreate = [$beforePortalCreate[0] + 1, $beforePortalCreate[1] + 1,
    $beforePortalCreate[2] + 1, $beforePortalCreate[3] + 1];
mciu_check($portalCreated['exit_code'] === 0 && $portalCreated['payload']['created'] === true
    && $portalCreated['payload']['portal_only'] === true && mp_managed_customer_uuidv4_valid($valleyCustomer)
    && is_array($valleyBinding) && $valleyBinding['identity_tenant_slug'] === 'valley-farm-markets'
    && $valleyBinding['weekly_report_email'] === null && $valleyBinding['owner_invite_email'] === null
    && $valleyV1['source_version'] === 1 && $valleyV1['status'] === 'active'
    && $valleyV1['display_name'] === 'Valley Farm Markets'
    && $valleyV2['schema_version'] === 3 && $valleyV2['event_id'] === $valleyV1['event_id']
    && $valleyV2['weekly_report_email'] === null && $valleyV2['owner_invite_email'] === null
    && $valleyV2['provider_tenant_slug'] === '8west'
    && $rowCounts() === $afterPortalCreate
    && !str_contains(mp_managed_customer_operator_output($portalCreated['payload']), '@'),
    'portal-only create commits client, active v1, null-fact binding and schema 3 event as one unit');
$portalRetry = $run($portalCreateArgs, 'apply', $portalCreateConfirmation);
mciu_check($portalRetry['exit_code'] === 0 && ($portalRetry['payload']['replayed'] ?? false) === true
    && $portalRetry['payload']['customer_id'] === $valleyCustomer
    && $portalRetry['payload']['client_id'] === $portalCreated['payload']['client_id']
    && $rowCounts() === $afterPortalCreate,
    'an exact portal-only retry reuses the committed customer through its normalized null facts');

tenant_bind(1);
$webPortalPlan = mp_managed_customer_web_onboarding_plan($pdo, 1, 44, [
    'name' => 'Web Portal Client', 'identity_tenant_slug' => 'web-portal-client',
    'weekly_report_email' => 'ignored@example.test', 'invite_owner' => '1', 'portal_only' => '1',
], $signer, 1_800_000_000);
$tamperedWebPortal = $webPortalPlan;
$tamperedWebPortal['owner_invite_email'] = 'owner@example.test';
mciu_check($webPortalPlan['weekly_report_email'] === null && $webPortalPlan['owner_invite_email'] === null
    && mp_managed_customer_web_onboarding_plan_current($webPortalPlan, 1, 44, 1_800_000_100)
    && !mp_managed_customer_web_onboarding_plan_current($tamperedWebPortal, 1, 44, 1_800_000_100)
    && $rowCounts() === $afterPortalCreate,
    'browser portal-only review drops the typed address and invitation and cannot be tampered into one');
$webPortalPlan['plan_version'] = 1;
mciu_check(mp_managed_customer_web_onboarding_plan_current($webPortalPlan, 1, 44, 1_800_000_100, $pdo),
    'legacy house portal-only review preserves null contacts under current tenant authority');
$webPortalCreated = mp_managed_customer_web_onboarding_apply($pdo, 1, 44, $webPortalPlan, $signer, 1_800_000_100);
mciu_check(($webPortalCreated['created'] ?? null) === true && ($webPortalCreated['portal_only'] ?? null) === true
    // The typed 'web-portal-client' is ignored: the client ID is generated (Frank, 2026-11-15).
    && preg_match('/\Acustomer-[a-f0-9]{32}\z/D', $webPortalPlan['identity_tenant_slug']) === 1
    && $pdo->query('SELECT weekly_report_email FROM managed_customer_identity_bindings WHERE identity_tenant_slug='
        . $pdo->quote($webPortalPlan['identity_tenant_slug']))->fetchColumn() === null
    && (int)$pdo->query("SELECT COUNT(*) FROM managed_customer_identity_bindings WHERE identity_tenant_slug='web-portal-client'")
        ->fetchColumn() === 0,
    'browser portal-only apply reuses the operator engine and records null report and invite facts');
tenant_unbind();

// Per-MSP rules: an admitted managed provider keeps its own namespace; null-contact is refused
// until the admission artifact (which generalizes the database guards) is installed.
$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, role TEXT NOT NULL,
    is_active INTEGER NOT NULL, suite_subject TEXT NULL)');
$pdo->exec('CREATE TABLE suite_managed_providers (tenant_id INTEGER PRIMARY KEY, issuer_tenant_id INTEGER NOT NULL,
    provider_slug TEXT NOT NULL, owner_user_id INTEGER NOT NULL, owner_subject TEXT NOT NULL, lease_until TEXT NOT NULL)');
$pdo->exec("INSERT INTO users (id,tenant_id,role,is_active,suite_subject) VALUES (72,2,'admin',1,'t72u72')");
$pdo->prepare('INSERT INTO suite_managed_providers VALUES (?,?,?,?,?,?)')
    ->execute([2, 72, 'other', 72, 't72u72', gmdate('Y-m-d H:i:s', time() + 300)]);
$beforeProvider = $rowCounts();
$providerPortalRefused = false;
try {
    $write(2, static fn(PDO $tx): array => mp_managed_customer_identity_create_client(
        $tx, 2, 'Provider Portal Client', 'm72-provider-portal-client', null, null
    ));
} catch (TenantLifecycleInvalid $e) { $providerPortalRefused = true; }
$providerPortalPlan = mp_managed_customer_operator_run([
    'operator.php','create-identity','--tenant=other','--name=Provider Portal Client',
    '--identity-tenant-slug=m72-provider-portal-client','--portal-only=true','--mode=plan',
], $pdo, null, $signer);
$providerWebMessage = '';
tenant_bind(2);
try {
    mp_managed_customer_web_onboarding_plan($pdo, 2, 72, [
        'name' => 'Provider Web Client', 'identity_tenant_slug' => 'provider-web-client', 'portal_only' => '1',
    ], $signer, 1_800_000_000);
} catch (TenantLifecycleInvalid $e) { $providerWebMessage = $e->getMessage(); }
tenant_unbind();
mciu_check($providerPortalRefused && $providerPortalPlan['exit_code'] === 1
    && $providerPortalPlan['payload']['error'] === 'operation_refused'
    && str_contains($providerWebMessage, 'not available for this workspace')
    && $rowCounts() === $beforeProvider,
    'a managed provider cannot record a null-contact identity before the admission artifact; nothing is written');
$providerCreated = $write(2, static fn(PDO $tx): array => mp_managed_customer_identity_create_client(
    $tx, 2, 'Provider Report Client', 'm72-provider-report-client', 'reports@provider.example', null
));
$providerEvent = json_decode((string)$pdo->query('SELECT payload_json FROM managed_customer_identity_outbox WHERE suite_customer_id='
    . $pdo->quote((string)$providerCreated['customer_id']))->fetchColumn(), true, 16, JSON_THROW_ON_ERROR);
mciu_check($providerEvent['schema_version'] === 2 && $providerEvent['provider_tenant_slug'] === 'other'
    && $providerEvent['identity_tenant_slug'] === 'm72-provider-report-client'
    && (int)$pdo->query('SELECT tenant_id FROM managed_customer_identity_bindings WHERE suite_customer_id='
        . $pdo->quote((string)$providerCreated['customer_id']))->fetchColumn() === 2,
    'an admitted managed provider still creates report-contact identities under its own provider slug');

// The admission artifact: both outboxes gain the marker column; existing rows stay NULL.
$valleyBefore = $pdo->query('SELECT * FROM managed_customer_identity_outbox WHERE suite_customer_id='
    . $pdo->quote($valleyCustomer))->fetchAll();
$pdo->exec('ALTER TABLE managed_customer_outbox ADD COLUMN admission TEXT NULL');
$pdo->exec('ALTER TABLE managed_customer_identity_outbox ADD COLUMN admission TEXT NULL');
$markerPair = static fn(string $customer, int $version): array => [
    $pdo->query('SELECT admission FROM managed_customer_outbox WHERE suite_customer_id=' . $pdo->quote($customer)
        . ' AND source_version=' . $version)->fetchColumn(),
    $pdo->query('SELECT admission FROM managed_customer_identity_outbox WHERE suite_customer_id=' . $pdo->quote($customer)
        . ' AND source_version=' . $version)->fetchColumn(),
];
$valleyReplay = $run($portalCreateArgs, 'apply', $portalCreateConfirmation);
mciu_check($valleyReplay['exit_code'] === 0 && ($valleyReplay['payload']['replayed'] ?? null) === true
    && ($valleyReplay['payload']['admitted'] ?? null) === false
    && $markerPair($valleyCustomer, 1) === [null, null]
    && array_column($pdo->query('SELECT * FROM managed_customer_identity_outbox WHERE suite_customer_id='
        . $pdo->quote($valleyCustomer))->fetchAll(), 'payload_json') === array_column($valleyBefore, 'payload_json'),
    'a replay of a create made before the artifact reports it unadmitted and never upgrades its NULL');
$houseArgs = ['operator.php','create-identity','--tenant=8west','--name=House Admitted',
    '--identity-tenant-slug=house-admitted','--weekly-report-email=house@example.test'];
$housePlan = $run($houseArgs, 'plan');
$houseApplied = $run($houseArgs, 'apply', (string)($housePlan['payload']['confirmation_required'] ?? ''));
$houseCustomer = (string)($houseApplied['payload']['customer_id'] ?? '');
$bareApplied = $run(['operator.php','create','--tenant=8west','--name=Bare Operator Create'], 'apply',
    'APPLY MANAGED CUSTOMER CREATE :: 8west :: Bare Operator Create');
$bareCustomer = (string)($bareApplied['payload']['customer_id'] ?? '');
$otherCaller = $write(1, static fn(PDO $tx): array => mp_managed_customer_identity_create_client(
    $tx, 1, 'Other Caller Client', 'other-caller-client', 'other-caller@example.test', 'other-caller@example.test'));
mciu_check(($housePlan['payload']['admits_on_apply'] ?? null) === true
    && $houseApplied['exit_code'] === 0 && ($houseApplied['payload']['admitted'] ?? null) === true
    && $markerPair($houseCustomer, 1) === ['created', 'created']
    && $bareApplied['exit_code'] === 0 && mp_managed_customer_uuidv4_valid($bareCustomer)
    && $markerPair($bareCustomer, 1) === [null, false]
    && $otherCaller['admitted'] === false && $markerPair((string)$otherCaller['customer_id'], 1) === [null, null],
    'operator create-identity admits both channels at v1; a bare create and any other caller (such as self-signup) stay unadmitted');
// Linking the bare client needs no typed slug, and running it again reports already_upgraded.
$bareClient = (int)$pdo->query('SELECT id FROM clients WHERE suite_customer_id=' . $pdo->quote($bareCustomer))->fetchColumn();
$pdo->exec("UPDATE managed_customer_outbox SET delivered_at='2026-08-29 01:00:00',last_http_status=200
    WHERE suite_customer_id=" . $pdo->quote($bareCustomer) . ' AND source_version=1');
$bareUpgrade = ['operator.php','upgrade-identity','--tenant=8west','--client-id=' . $bareClient,'--customer-id=' . $bareCustomer,
    '--expected-name=Bare Operator Create','--expected-version=1','--portal-only=true'];
$barePlan = $run($bareUpgrade, 'plan');
$bareLinked = $run($bareUpgrade, 'apply', (string)($barePlan['payload']['confirmation_required'] ?? ''));
$bareSlug = $pdo->query('SELECT identity_tenant_slug FROM managed_customer_identity_bindings WHERE suite_customer_id=' . $pdo->quote($bareCustomer))->fetchColumn();
$bareReplay = $run($bareUpgrade, 'plan');
mciu_check($barePlan['exit_code'] === 0 && $bareLinked['exit_code'] === 0
    && is_string($bareSlug) && preg_match('/\Acustomer-[a-f0-9]{32}\z/D', $bareSlug) === 1
    && $bareReplay['exit_code'] === 0 && ($bareReplay['payload']['state'] ?? null) === 'already_upgraded',
    'a slug-less upgrade links the bare client with a generated slug, and running it again reports already_upgraded');
$badName = $run(['operator.php','create-identity','--tenant=8west','--name=' . "Bad\x01Name",'--portal-only=true'], 'plan');
$badUpgradeName = $run(array_replace($bareUpgrade, [5 => '--expected-name=' . "Bad\x01Name"]), 'plan');
mciu_check($badName === ['exit_code' => 2, 'payload' => ['ok' => false, 'error' => 'invalid_arguments']]
    && $badUpgradeName === ['exit_code' => 2, 'payload' => ['ok' => false, 'error' => 'invalid_arguments']],
    'an invalid name is a name error, not a slug that could not be generated');
tenant_bind(1);
$webAdmittedPlan = mp_managed_customer_web_onboarding_plan($pdo, 1, 44, [
    'name' => 'Web Admitted Client', 'identity_tenant_slug' => 'web-admitted-client',
    'weekly_report_email' => 'web-admitted@example.test',
], $signer, 1_800_000_000);
$webAdmitted = mp_managed_customer_web_onboarding_apply($pdo, 1, 44, $webAdmittedPlan, $signer, 1_800_000_100);
tenant_unbind();
mciu_check(($webAdmitted['created'] ?? null) === true && ($webAdmitted['admitted'] ?? null) === true
    && $markerPair((string)$webAdmitted['customer_id'], 1) === ['created', 'created'],
    'browser onboarding reuses the same engine and admits both channels');
// Per-MSP portal-only: an admitted managed provider now records a null-contact identity.
$providerPortal = $write(2, static fn(PDO $tx): array => mp_managed_customer_identity_create_client(
    $tx, 2, 'Provider Portal Client', 'm72-provider-portal-client', null, null, '', true));
$providerPortalEvent = json_decode((string)$pdo->query('SELECT payload_json FROM managed_customer_identity_outbox WHERE suite_customer_id='
    . $pdo->quote((string)$providerPortal['customer_id']))->fetchColumn(), true, 16, JSON_THROW_ON_ERROR);
$providerPortalBinding = $pdo->query('SELECT * FROM managed_customer_identity_bindings WHERE suite_customer_id='
    . $pdo->quote((string)$providerPortal['customer_id']))->fetch();
tenant_bind(2);
$providerWebPlan = mp_managed_customer_web_onboarding_plan($pdo, 2, 72, [
    'name' => 'Provider Web Client', 'identity_tenant_slug' => 'provider-web-client', 'portal_only' => '1',
], $signer, 1_800_000_000);
$providerWeb = mp_managed_customer_web_onboarding_apply($pdo, 2, 72, $providerWebPlan, $signer, 1_800_000_100);
$providerInvitePlan = mp_managed_customer_web_onboarding_plan($pdo, 2, 72, [
    'name' => 'Provider Invited Client', 'identity_tenant_slug' => 'provider-invited-client',
    'weekly_report_email' => ' MSP.Report@Example.test ', 'invite_owner' => '1',
    'owner_invite_email' => 'ignored@example.test',
], $signer, 1_800_000_000);
$providerInvitePlan['plan_version'] = 1;
$badLegacyProvider = $providerInvitePlan;
$badLegacyProvider['owner_invite_email'] = 'different@example.test';
$badLegacyProviderRefused = false;
try { mp_managed_customer_web_onboarding_apply($pdo, 2, 72, $badLegacyProvider, $signer, 1_800_000_100); }
catch (TenantLifecycleInvalid $e) { $badLegacyProviderRefused = true; }
mciu_check(mp_managed_customer_web_onboarding_plan_current($providerInvitePlan, 2, 72, 1_800_000_100, $pdo)
    && !mp_managed_customer_web_onboarding_plan_current($badLegacyProvider, 2, 72, 1_800_000_100, $pdo)
    && $badLegacyProviderRefused,
    'legacy independent MSP review and apply preserve the original owner-equals-report invariant');
$pdo->exec("UPDATE suite_managed_providers SET lease_until='2000-01-01 00:00:00' WHERE tenant_id=2");
$expiredLegacyProviderRefused = false;
try { mp_managed_customer_web_onboarding_apply($pdo, 2, 72, $providerInvitePlan, $signer, 1_800_000_100); }
catch (TenantLifecycleInvalid $e) { $expiredLegacyProviderRefused = true; }
mciu_check(!mp_managed_customer_web_onboarding_plan_current($providerInvitePlan, 2, 72, 1_800_000_100, $pdo)
    && $expiredLegacyProviderRefused,
    'legacy independent MSP preview and apply recheck current provider admission');
$pdo->exec("UPDATE suite_managed_providers SET lease_until='2999-01-01 00:00:00' WHERE tenant_id=2");
$providerInvite = mp_managed_customer_web_onboarding_apply($pdo, 2, 72, $providerInvitePlan, $signer, 1_800_000_100);
mciu_check($providerInvitePlan['owner_invite_email'] === 'msp.report@example.test'
    && $providerInvitePlan['weekly_report_email'] === 'msp.report@example.test'
    && preg_match('/\Am72-customer-[a-f0-9]{32}\z/D', $providerInvitePlan['identity_tenant_slug']) === 1
    && ($providerInvite['created'] ?? null) === true,
    'independent MSP retains its report-contact invitation and namespace despite a forged separate owner input');
tenant_unbind();
// A60: an admitted portal-only birth freezes the ID5 wire, carrying its marker as the 13th key.
mciu_check($providerPortal['admitted'] === true && $providerPortalEvent['schema_version'] === 5
    && array_key_last($providerPortalEvent) === 'admission' && $providerPortalEvent['admission'] === 'created'
    && $providerPortalEvent['provider_tenant_slug'] === 'other'
    && $providerPortalEvent['weekly_report_email'] === null && $providerPortalEvent['owner_invite_email'] === null
    && $providerPortalBinding['weekly_report_email'] === null && (int)$providerPortalBinding['tenant_id'] === 2
    && $markerPair((string)$providerPortal['customer_id'], 1) === ['created', 'created']
    && preg_match('/\Am72-customer-[a-f0-9]{32}\z/D', $providerWebPlan['identity_tenant_slug']) === 1
    && ($providerWeb['created'] ?? null) === true && ($providerWeb['portal_only'] ?? null) === true
    && $pdo->query('SELECT weekly_report_email FROM managed_customer_identity_bindings WHERE identity_tenant_slug='
        . $pdo->quote($providerWebPlan['identity_tenant_slug']))->fetchColumn() === null,
    'an admitted managed provider creates portal-only identities under its own namespace through the operator and the browser');
// Foreign, expired-lease, inactive-owner and suspended providers stay refused before any write.
$pdo->exec("INSERT INTO tenants(id,slug,name,status) VALUES (3,'foreign','Foreign Provider','active')");
$providerRefusals = [];
$refusedPortal = static function (int $tenantId, string $slug) use ($write): bool {
    try {
        $write($tenantId, static fn(PDO $tx): array => mp_managed_customer_identity_create_client(
            $tx, $tenantId, 'Refused ' . $slug, $slug, null, null));
    } catch (TenantLifecycleInvalid $e) { return true; }
    return false;
};
$beforeRefusals = $rowCounts();
$providerRefusals[] = $refusedPortal(3, 'm73-foreign-portal');
$pdo->exec("UPDATE suite_managed_providers SET lease_until='2000-01-01 00:00:00' WHERE tenant_id=2");
$providerRefusals[] = $refusedPortal(2, 'm72-expired-portal');
$pdo->prepare('UPDATE suite_managed_providers SET lease_until=? WHERE tenant_id=2')->execute([gmdate('Y-m-d H:i:s', time() + 300)]);
$pdo->exec('UPDATE users SET is_active=0 WHERE id=72');
$providerRefusals[] = $refusedPortal(2, 'm72-inactive-owner-portal');
$pdo->exec('UPDATE users SET is_active=1 WHERE id=72');
$pdo->exec("UPDATE tenants SET status='suspended' WHERE id=2");
$providerRefusals[] = $refusedPortal(2, 'm72-suspended-portal');
$pdo->exec("UPDATE tenants SET status='active' WHERE id=2");
mciu_check($providerRefusals === [true, true, true, true] && $rowCounts() === $beforeRefusals,
    'foreign, expired, inactive-owner and suspended providers cannot record a null-contact identity; nothing is written');

mciu_check(tenant_bound() === null, 'identity-upgrade tests clear the structural tenant scope');
echo "\n$passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);
