<?php
/** Hermetic operator-controller proof: private SQLite/config fixture, no network or server state. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$passes = 0;
$failures = 0;
function operator_check(bool $condition, string $name): void
{
    global $passes, $failures;
    if ($condition) { $passes++; echo "PASS $name\n"; }
    else { $failures++; echo "FAIL $name\n"; }
}

$repoRoot = dirname(__DIR__, 2);
$tempParent = realpath(sys_get_temp_dir());
if ($tempParent === false) { fwrite(STDERR, "No temporary directory.\n"); exit(2); }
$prefix = 'milepost-managed-customer-operator-test-';
$fixture = $tempParent . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(8));
$removeFixture = static function (string $root) use ($tempParent, $prefix): void {
    $real = realpath($root);
    if ($real === false || is_link($root) || !str_starts_with(basename($real), $prefix)) return;
    if (!str_starts_with(str_replace('\\', '/', $real), str_replace('\\', '/', $tempParent) . '/')) return;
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
register_shutdown_function(static function () use ($removeFixture, $fixture): void { $removeFixture($fixture); });

$libDir = $fixture . DIRECTORY_SEPARATOR . 'portal' . DIRECTORY_SEPARATOR . 'lib';
$configDir = $fixture . DIRECTORY_SEPARATOR . 'portal' . DIRECTORY_SEPARATOR . 'config';
if (!mkdir($libDir, 0700, true) || !mkdir($configDir, 0700, true)) {
    fwrite(STDERR, "Could not create operator fixture.\n"); exit(2);
}
foreach ([
    'bootstrap.php', 'tenancy.php', 'managed_customer.php', 'suite_managed_provider.php', 'managed_customer_identity_v2.php',
    'managed_customer_identity.php', 'installer_delivery.php', 'managed_customer_operator.php',
    'managed_customer_web_onboarding.php', 'managed_customer_identity_delivery.php', 'suite_link_health.php',
] as $file) {
    if (!copy($repoRoot . '/portal/lib/' . $file, $libDir . DIRECTORY_SEPARATOR . $file)) {
        fwrite(STDERR, "Could not copy operator fixture library.\n"); exit(2);
    }
}
$fixtureConfig = <<<'PHP'
<?php
return [
    'db' => ['host'=>'127.0.0.1','name'=>'unused','user'=>'unused','pass'=>'unused','charset'=>'utf8mb4'],
    'managed_customer_dispatch' => [
        'enabled' => true,
        'tenant_slugs' => [],
        'customer_ids' => [],
        'tenant_wide_slugs' => [],
        'endpoint' => 'https://safeharbor.example.invalid/api/svc/customers.php',
        'hmac_secret' => str_repeat('a', 64),
        'timeout_seconds' => 1,
    ],
];
PHP;
if (file_put_contents($configDir . DIRECTORY_SEPARATOR . 'config.php', $fixtureConfig) !== strlen($fixtureConfig)) {
    fwrite(STDERR, "Could not write operator fixture config.\n"); exit(2);
}
if (!function_exists('mb_internal_encoding')) { function mb_internal_encoding($encoding = null) { return true; } }
if (!function_exists('mb_strlen')) { function mb_strlen($value, $encoding = null) { return strlen((string)$value); } }
if (!function_exists('mb_strtolower')) { function mb_strtolower($value, $encoding = null) { return strtolower((string)$value); } }
if (!function_exists('mb_substr')) {
    function mb_substr($value, $start, $length = null, $encoding = null) {
        return substr((string)$value, (int)$start, $length === null ? null : (int)$length);
    }
}
require_once $libDir . DIRECTORY_SEPARATOR . 'managed_customer_operator.php';
require_once $libDir . DIRECTORY_SEPARATOR . 'managed_customer_web_onboarding.php';

class InactiveDeliveryFixturePDO extends PDO
{
    public string $commitFault = '';
    public ?Closure $onBegin = null;
    public function beginTransaction(): bool
    {
        if ($this->onBegin !== null) { $hook=$this->onBegin; $this->onBegin=null; $hook(); }
        return parent::beginTransaction();
    }
    public function commit(): bool
    {
        if ($this->commitFault === 'before') throw new RuntimeException('synthetic commit failure');
        $committed = parent::commit();
        if ($this->commitFault === 'after') throw new RuntimeException('synthetic lost commit acknowledgement');
        return $committed;
    }
}
$pdo = new InactiveDeliveryFixturePDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$pdo->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY, slug TEXT NOT NULL UNIQUE, name TEXT NOT NULL, status TEXT NOT NULL)');
$pdo->exec('CREATE TABLE clients (
    id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, name TEXT NOT NULL, notes TEXT,
    suite_customer_id TEXT NULL UNIQUE, suite_customer_version INTEGER NOT NULL DEFAULT 0,
    UNIQUE(tenant_id,name))');
$pdo->exec('CREATE TABLE agents (id INTEGER PRIMARY KEY AUTOINCREMENT, client_id INTEGER)');
$pdo->exec('CREATE TABLE enrollment_keys (id INTEGER PRIMARY KEY AUTOINCREMENT, client_id INTEGER)');
$pdo->exec('CREATE TABLE managed_customer_outbox (
    id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, suite_customer_id TEXT NOT NULL,
    event_id TEXT NOT NULL UNIQUE, source_version INTEGER NOT NULL, status TEXT NOT NULL,
    payload_json TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0, max_attempts INTEGER NOT NULL DEFAULT 10,
    last_error TEXT NOT NULL DEFAULT \'\', last_http_status INTEGER NULL, next_attempt_at TEXT NOT NULL,
    delivered_at TEXT NULL, dead_lettered_at TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(suite_customer_id,source_version))');
$pdo->exec('CREATE TABLE managed_customer_identity_bindings (
    tenant_id INTEGER NOT NULL, suite_customer_id TEXT NOT NULL, identity_tenant_slug TEXT NOT NULL UNIQUE,
    weekly_report_email TEXT NOT NULL, owner_invite_email TEXT NULL, owner_role TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP, PRIMARY KEY(tenant_id,suite_customer_id))');
$pdo->exec('CREATE TABLE managed_customer_identity_outbox (
    id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, suite_customer_id TEXT NOT NULL,
    event_id TEXT NOT NULL UNIQUE, source_version INTEGER NOT NULL, status TEXT NOT NULL,
    payload_json TEXT NOT NULL, attempts INTEGER NOT NULL DEFAULT 0, max_attempts INTEGER NOT NULL DEFAULT 10,
    error_code TEXT NOT NULL DEFAULT \'\', http_status INTEGER NULL, next_attempt_at TEXT NOT NULL,
    delivered_at TEXT NULL, dead_lettered_at TEXT NULL, created_at TEXT NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE(tenant_id,suite_customer_id,source_version))');
$pdo->exec("INSERT INTO tenants(id,slug,name,status) VALUES
    (1,'8west','8 West','active'),(2,'other','Other','active')");
$pdo->exec("INSERT INTO clients(tenant_id,name,notes) VALUES
    (1,'Unrelated Customer','do not output'),(1,'Legacy Active','preserve me'),
    (1," . $pdo->quote(MP_HOUSE_RECLAIM_CLIENT_NAME) . "," . $pdo->quote(MP_HOUSE_RECLAIM_CLIENT_NOTE) . "),
    (2,'Other Tenant Legacy','outside scope')");
$legacyId = (int)$pdo->query("SELECT id FROM clients WHERE tenant_id=1 AND name='Legacy Active'")->fetchColumn();
$reservedId = (int)$pdo->query('SELECT id FROM clients WHERE tenant_id=1 AND name=' . $pdo->quote(MP_HOUSE_RECLAIM_CLIENT_NAME))->fetchColumn();
$otherId = (int)$pdo->query("SELECT id FROM clients WHERE tenant_id=2 AND name='Other Tenant Legacy'")->fetchColumn();
$pdo->exec("INSERT INTO agents(client_id) VALUES($legacyId)");
$pdo->exec("INSERT INTO enrollment_keys(client_id) VALUES($legacyId)");

$inspect = mp_managed_customer_operator_run(
    ['operator.php', 'inspect', '--tenant=8west', '--name=8 West IT'],
    $pdo
);
$inspectOutput = mp_managed_customer_operator_output($inspect['payload']);
operator_check($inspect['exit_code'] === 0 && $inspect['payload']['found'] === false
    && !str_contains($inspectOutput, 'Unrelated Customer') && !str_contains($inspectOutput, 'do not output'),
    'exact-name inspect returns only the targeted absence and no unrelated customer data');

$beforePlan = serialize([
    $pdo->query('SELECT * FROM clients ORDER BY id')->fetchAll(),
    $pdo->query('SELECT * FROM managed_customer_outbox ORDER BY id')->fetchAll(),
]);
$createPlan = mp_managed_customer_operator_run(
    ['operator.php', 'create', '--tenant=8west', '--name=8 West IT', '--mode=plan'],
    $pdo
);
operator_check($createPlan['exit_code'] === 0 && $createPlan['payload']['eligible'] === true
    && $createPlan['payload']['confirmation_required'] === 'APPLY MANAGED CUSTOMER CREATE :: 8west :: 8 West IT'
    && serialize([
        $pdo->query('SELECT * FROM clients ORDER BY id')->fetchAll(),
        $pdo->query('SELECT * FROM managed_customer_outbox ORDER BY id')->fetchAll(),
    ]) === $beforePlan,
    'create plan is an exact zero-write preflight with a target-bound confirmation');

$wrongConfirm = mp_managed_customer_operator_run(
    [
        'operator.php', 'create', '--tenant=8west', '--name=8 West IT', '--mode=apply',
        '--confirm=almost',
    ],
    $pdo
);
operator_check($wrongConfirm['exit_code'] === 2 && $wrongConfirm['payload']['error'] === 'invalid_arguments'
    && serialize([
        $pdo->query('SELECT * FROM clients ORDER BY id')->fetchAll(),
        $pdo->query('SELECT * FROM managed_customer_outbox ORDER BY id')->fetchAll(),
    ]) === $beforePlan,
    'apply refuses a non-exact confirmation before any write');

$created = mp_managed_customer_operator_run(
    [
        'operator.php', 'create', '--tenant=8west', '--name=8 West IT', '--mode=apply',
        '--confirm=APPLY MANAGED CUSTOMER CREATE :: 8west :: 8 West IT',
    ],
    $pdo
);
$createdCustomerId = (string)($created['payload']['customer_id'] ?? '');
$createdEventId = (string)($created['payload']['event_id'] ?? '');
operator_check($created['exit_code'] === 0 && $created['payload']['created'] === true
    && mp_managed_customer_uuidv4_valid($createdCustomerId)
    && mp_managed_customer_uuidv4_valid($createdEventId)
    && (int)$pdo->query("SELECT COUNT(*) FROM clients WHERE tenant_id=1 AND name='8 West IT'")->fetchColumn() === 1
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox WHERE event_id='
        . $pdo->quote($createdEventId))->fetchColumn() === 1,
    'confirmed create atomically returns the new stable customer and frozen event ids');
$duplicateCreate = mp_managed_customer_operator_run(
    [
        'operator.php', 'create', '--tenant=8west', '--name=8 West IT', '--mode=apply',
        '--confirm=APPLY MANAGED CUSTOMER CREATE :: 8west :: 8 West IT',
    ],
    $pdo
);
operator_check($duplicateCreate['exit_code'] === 1 && $duplicateCreate['payload']['error'] === 'operation_refused'
    && (int)$pdo->query("SELECT COUNT(*) FROM clients WHERE tenant_id=1 AND name='8 West IT'")->fetchColumn() === 1,
    'one-shot create refuses an exact duplicate instead of choosing or duplicating it');

$identityWeekly = 'reports@example.com';
$identityInvite = 'owner@example.com';
$identitySignerSecret = str_repeat('fixture-only-plan-signing-key-', 2);
$identitySigner = static function (string $context, string $canonical) use ($identitySignerSecret): string {
    return hash_hmac(
        'sha256',
        $canonical,
        hash_hmac('sha256', $context, $identitySignerSecret, true)
    );
};
$identityArgs = [
    'operator.php', 'create-identity', '--tenant=8west', '--name=8 West Lifestyle',
    '--identity-tenant-slug=8-west-lifestyle', '--weekly-report-email=' . $identityWeekly,
    '--owner-invite-email=' . $identityInvite,
];
$beforeIdentityPlan = serialize([
    $pdo->query('SELECT * FROM clients ORDER BY id')->fetchAll(),
    $pdo->query('SELECT * FROM managed_customer_outbox ORDER BY id')->fetchAll(),
    $pdo->query('SELECT * FROM managed_customer_identity_bindings ORDER BY suite_customer_id')->fetchAll(),
    $pdo->query('SELECT * FROM managed_customer_identity_outbox ORDER BY id')->fetchAll(),
]);
$identityNoSecret = mp_managed_customer_operator_run(
    array_merge($identityArgs, ['--mode=plan']),
    $pdo
);
operator_check($identityNoSecret['exit_code'] === 1
    && $identityNoSecret['payload']['error'] === 'operation_refused'
    && serialize([
        $pdo->query('SELECT * FROM clients ORDER BY id')->fetchAll(),
        $pdo->query('SELECT * FROM managed_customer_outbox ORDER BY id')->fetchAll(),
        $pdo->query('SELECT * FROM managed_customer_identity_bindings ORDER BY suite_customer_id')->fetchAll(),
        $pdo->query('SELECT * FROM managed_customer_identity_outbox ORDER BY id')->fetchAll(),
    ]) === $beforeIdentityPlan,
    'identity planning fails closed without a validated server-only confirmation secret');
$identityPlan = mp_managed_customer_operator_run(
    array_merge($identityArgs, ['--mode=plan']),
    $pdo,
    null,
    $identitySigner
);
$identityConfirmation = (string)($identityPlan['payload']['confirmation_required'] ?? '');
$identityPlanOutput = mp_managed_customer_operator_output($identityPlan['payload']);
operator_check($identityPlan['exit_code'] === 0 && $identityPlan['payload']['eligible'] === true
    && preg_match('/^APPLY MANAGED CUSTOMER IDENTITY CREATE :: plan-hmac-v1=[a-f0-9]{64}$/D',
        $identityConfirmation) === 1
    && $identityPlan['payload']['safeharbor_v1_apply_effect'] === 'queued_for_existing_dispatch_policy'
    && $identityPlan['payload']['identity_v2_apply_effect'] === 'stored_locally_without_delivery'
    && !str_contains($identityPlanOutput, $identityWeekly)
    && !str_contains($identityPlanOutput, $identityInvite)
    && !str_contains($identityPlanOutput, hash('sha256', $identityWeekly))
    && !str_contains($identityPlanOutput, hash('sha256', $identityInvite))
    && serialize([
        $pdo->query('SELECT * FROM clients ORDER BY id')->fetchAll(),
        $pdo->query('SELECT * FROM managed_customer_outbox ORDER BY id')->fetchAll(),
        $pdo->query('SELECT * FROM managed_customer_identity_bindings ORDER BY suite_customer_id')->fetchAll(),
        $pdo->query('SELECT * FROM managed_customer_identity_outbox ORDER BY id')->fetchAll(),
    ]) === $beforeIdentityPlan,
    'identity create plan is zero-write, provider-bound, and prints only an opaque plan HMAC');
$changedReportArgs = array_map(
    static fn(string $arg): string => str_starts_with($arg, '--weekly-report-email=')
        ? '--weekly-report-email=changed@example.com'
        : $arg,
    $identityArgs
);
$changedReportPlan = mp_managed_customer_operator_run(
    array_merge($changedReportArgs, ['--mode=plan']),
    $pdo,
    null,
    $identitySigner
);
$changedAddress = mp_managed_customer_operator_run(
    array_merge(
        $changedReportArgs,
        ['--mode=apply', '--confirm=' . $identityConfirmation]
    ),
    $pdo,
    null,
    $identitySigner
);
operator_check($changedReportPlan['exit_code'] === 0
    && $changedReportPlan['payload']['confirmation_required'] !== $identityConfirmation
    && $changedAddress['exit_code'] === 2
    && $changedAddress['payload']['error'] === 'invalid_arguments'
    && serialize([
        $pdo->query('SELECT * FROM clients ORDER BY id')->fetchAll(),
        $pdo->query('SELECT * FROM managed_customer_outbox ORDER BY id')->fetchAll(),
        $pdo->query('SELECT * FROM managed_customer_identity_bindings ORDER BY suite_customer_id')->fetchAll(),
        $pdo->query('SELECT * FROM managed_customer_identity_outbox ORDER BY id')->fetchAll(),
    ]) === $beforeIdentityPlan,
    'identity HMAC changes and apply refuses when the one report recipient option changes');
$changedInviteArgs = array_map(
    static fn(string $arg): string => str_starts_with($arg, '--owner-invite-email=')
        ? '--owner-invite-email=changed-owner@example.com'
        : $arg,
    $identityArgs
);
$changedInvitePlan = mp_managed_customer_operator_run(
    array_merge($changedInviteArgs, ['--mode=plan']),
    $pdo,
    null,
    $identitySigner
);
$changedInvite = mp_managed_customer_operator_run(
    array_merge(
        $changedInviteArgs,
        ['--mode=apply', '--confirm=' . $identityConfirmation]
    ),
    $pdo,
    null,
    $identitySigner
);
operator_check($changedInvitePlan['exit_code'] === 0
    && $changedInvitePlan['payload']['confirmation_required'] !== $identityConfirmation
    && $changedInvite['exit_code'] === 2
    && $changedInvite['payload']['error'] === 'invalid_arguments'
    && serialize([
        $pdo->query('SELECT * FROM clients ORDER BY id')->fetchAll(),
        $pdo->query('SELECT * FROM managed_customer_outbox ORDER BY id')->fetchAll(),
        $pdo->query('SELECT * FROM managed_customer_identity_bindings ORDER BY suite_customer_id')->fetchAll(),
        $pdo->query('SELECT * FROM managed_customer_identity_outbox ORDER BY id')->fetchAll(),
    ]) === $beforeIdentityPlan,
    'identity HMAC changes and apply refuses when the one invite recipient option changes');
$identityCreated = mp_managed_customer_operator_run(
    array_merge($identityArgs, ['--mode=apply', '--confirm=' . $identityConfirmation]),
    $pdo,
    null,
    $identitySigner
);
$identityClientId = (int)($identityCreated['payload']['client_id'] ?? 0);
$identityCustomerId = (string)($identityCreated['payload']['customer_id'] ?? '');
$identityEventId = (string)($identityCreated['payload']['event_id'] ?? '');
$identityOutput = mp_managed_customer_operator_output($identityCreated['payload']);
operator_check($identityCreated['exit_code'] === 0 && $identityCreated['payload']['created'] === true
    && $identityCreated['payload']['safeharbor_v1_queued'] === true
    && $identityCreated['payload']['safeharbor_v1_delivery'] === 'existing_dispatch_policy_applies'
    && $identityCreated['payload']['identity_v2_queued'] === true
    && $identityCreated['payload']['identity_v2_delivery'] === 'not_configured'
    && mp_managed_customer_uuidv4_valid($identityCustomerId)
    && mp_managed_customer_uuidv4_valid($identityEventId)
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_bindings WHERE suite_customer_id='
        . $pdo->quote($identityCustomerId))->fetchColumn() === 1
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_outbox WHERE event_id='
        . $pdo->quote($identityEventId))->fetchColumn() === 1
    && !str_contains($identityOutput, $identityWeekly) && !str_contains($identityOutput, $identityInvite)
    && !str_contains($identityOutput, hash('sha256', $identityWeekly))
    && !str_contains($identityOutput, hash('sha256', $identityInvite)),
    'confirmed identity create reports live-v1 queue exposure while v2 stays undeliverable and hides addresses');

tenant_bind(1);
$beforeWebPlan = serialize([
    $pdo->query('SELECT * FROM clients ORDER BY id')->fetchAll(),
    $pdo->query('SELECT * FROM managed_customer_outbox ORDER BY id')->fetchAll(),
    $pdo->query('SELECT * FROM managed_customer_identity_bindings ORDER BY suite_customer_id')->fetchAll(),
    $pdo->query('SELECT * FROM managed_customer_identity_outbox ORDER BY id')->fetchAll(),
]);
$webPlan = mp_managed_customer_web_onboarding_plan(
    $pdo,
    1,
    44,
    [
        'name' => ' Web Customer ',
        'identity_tenant_slug' => 'WEB-CUSTOMER',
        'weekly_report_email' => ' Web.Admin@Example.COM ',
        'owner_invite_email' => ' First.Owner@Example.COM ',
        'invite_owner' => '1',
    ],
    $identitySigner,
    1_800_000_000
);
operator_check($webPlan['display_name'] === 'Web Customer'
    // A submitted client ID is ignored: the slug is generated, never typed (Frank, 2026-11-15).
    && preg_match('/\Acustomer-[a-f0-9]{32}\z/D', $webPlan['identity_tenant_slug']) === 1
    && $webPlan['weekly_report_email'] === 'web.admin@example.com'
    && $webPlan['owner_invite_email'] === 'first.owner@example.com'
    && $webPlan['issued_at'] === 1_800_000_000
    && $webPlan['expires_at'] === 1_800_000_600
    && mp_managed_customer_web_onboarding_plan_current($webPlan, 1, 44, 1_800_000_600)
    && !mp_managed_customer_web_onboarding_plan_current($webPlan, 1, 45, 1_800_000_100)
    && serialize([
        $pdo->query('SELECT * FROM clients ORDER BY id')->fetchAll(),
        $pdo->query('SELECT * FROM managed_customer_outbox ORDER BY id')->fetchAll(),
        $pdo->query('SELECT * FROM managed_customer_identity_bindings ORDER BY suite_customer_id')->fetchAll(),
        $pdo->query('SELECT * FROM managed_customer_identity_outbox ORDER BY id')->fetchAll(),
    ]) === $beforeWebPlan,
    'browser onboarding normalizes and binds a ten-minute actor session plan without writing');
// The same business always gets its own generated slug, whatever was typed into the old field.
$webAgain = mp_managed_customer_web_onboarding_plan($pdo, 1, 44, ['name' => 'Web Customer', 'identity_tenant_slug' => 'typed-by-hand',
    'portal_only' => '1'], $identitySigner, 1_800_000_000);
// Operator runs clear the tenant scope on exit; restore the fixture's binding for the checks after.
$boundBeforeGenerated = tenant_bound();
$generatedArgs = ['operator.php', 'create-identity', '--tenant=8west', '--name=Generated Slug Customer', '--portal-only=true'];
$generatedPlan = mp_managed_customer_operator_run(array_merge($generatedArgs, ['--mode=plan']), $pdo, null, $identitySigner);
$generatedAgain = mp_managed_customer_operator_run(array_merge($generatedArgs, ['--mode=plan']), $pdo, null, $identitySigner);
operator_check($generatedPlan['exit_code'] === 0 && $generatedPlan['payload']['eligible'] === true
    && preg_match('/\Acustomer-[a-f0-9]{32}\z/D', (string)$generatedPlan['payload']['identity_tenant_slug']) === 1
    && $generatedAgain['payload']['identity_tenant_slug'] === $generatedPlan['payload']['identity_tenant_slug']
    && $generatedAgain['payload']['confirmation_required'] === $generatedPlan['payload']['confirmation_required'],
    'create-identity without a slug generates the same customer-<32 hex> for the plan and its apply');
$otherGenerated = mp_managed_customer_operator_run(['operator.php', 'create-identity', '--tenant=8west', '--name=Another Customer',
    '--portal-only=true', '--mode=plan'], $pdo, null, $identitySigner);
if ($boundBeforeGenerated !== null && tenant_bound() === null) tenant_bind($boundBeforeGenerated);
operator_check(preg_match('/\Acustomer-[a-f0-9]{32}\z/D', (string)($otherGenerated['payload']['identity_tenant_slug'] ?? '')) === 1
    && $otherGenerated['payload']['identity_tenant_slug'] !== $generatedPlan['payload']['identity_tenant_slug']
    && $webAgain['identity_tenant_slug'] === $webPlan['identity_tenant_slug'],
    'different businesses get different generated slugs; the same business always gets its own, whatever was typed');

$invalidOwnerRefusals = [];
foreach ([null, '', 'not-an-address'] as $owner) {
    try {
        $input = ['name' => 'Invalid Owner', 'identity_tenant_slug' => 'invalid-owner',
            'weekly_report_email' => 'reports@example.com', 'invite_owner' => '1'];
        if ($owner !== null) $input['owner_invite_email'] = $owner;
        mp_managed_customer_web_onboarding_plan($pdo, 1, 44, $input, $identitySigner, 1_800_000_000);
        $invalidOwnerRefusals[] = false;
    } catch (InvalidArgumentException $e) { $invalidOwnerRefusals[] = true; }
}
operator_check($invalidOwnerRefusals === [true, true, true],
    'house invitation requires an explicitly entered valid owner and never infers the report contact');

$legacyPlan = $webPlan;
$legacyPlan['plan_version'] = 1;
$legacyPlan['owner_invite_email'] = $legacyPlan['weekly_report_email'];
$wrongTenantPlan = $webPlan;
$wrongTenantPlan['tenant_id'] = 2;
$ownerOnlyTamper = $webPlan;
$ownerOnlyTamper['owner_invite_email'] = 'replacement@example.com';
$badTtl = $webPlan;
$badTtl['expires_at']++;
$futurePlan = $webPlan;
$futurePlan['issued_at'] += 200;
$futurePlan['expires_at'] += 200;
$planRefusals = [];
foreach ([$legacyPlan, $wrongTenantPlan, $ownerOnlyTamper, $badTtl, $futurePlan] as $badPlan) {
    try {
        mp_managed_customer_web_onboarding_apply($pdo, 1, 44, $badPlan, $identitySigner, 1_800_000_100);
        $planRefusals[] = false;
    } catch (InvalidArgumentException | TenantLifecycleInvalid $e) { $planRefusals[] = true; }
}
operator_check($planRefusals === [true, true, true, true, true]
    && !mp_managed_customer_web_onboarding_plan_current($legacyPlan, 1, 44, 1_800_000_100, $pdo),
    'old inferred reviews, foreign tenant, changed owner, altered TTL and future plans cannot apply');

$tamperedWebPlan = $webPlan;
$tamperedWebPlan['weekly_report_email'] = 'changed@example.com';
$tamperedWebPlan['owner_invite_email'] = 'changed@example.com';
$tamperedRefused = false;
try {
    mp_managed_customer_web_onboarding_apply(
        $pdo,
        1,
        44,
        $tamperedWebPlan,
        $identitySigner,
        1_800_000_100
    );
} catch (InvalidArgumentException | TenantLifecycleInvalid $e) {
    $tamperedRefused = true;
}
$expiredRefused = false;
try {
    mp_managed_customer_web_onboarding_apply(
        $pdo,
        1,
        44,
        $webPlan,
        $identitySigner,
        1_800_000_601
    );
} catch (InvalidArgumentException | TenantLifecycleInvalid $e) {
    $expiredRefused = true;
}
operator_check($tamperedRefused && $expiredRefused
    && serialize([
        $pdo->query('SELECT * FROM clients ORDER BY id')->fetchAll(),
        $pdo->query('SELECT * FROM managed_customer_outbox ORDER BY id')->fetchAll(),
        $pdo->query('SELECT * FROM managed_customer_identity_bindings ORDER BY suite_customer_id')->fetchAll(),
        $pdo->query('SELECT * FROM managed_customer_identity_outbox ORDER BY id')->fetchAll(),
    ]) === $beforeWebPlan,
    'browser apply refuses changed facts and an expired plan before any write');

$webCreated = mp_managed_customer_web_onboarding_apply(
    $pdo,
    1,
    44,
    $webPlan,
    $identitySigner,
    1_800_000_100
);
$webCustomerId = (string)($webCreated['customer_id'] ?? '');
operator_check(($webCreated['created'] ?? null) === true
    && mp_managed_customer_uuidv4_valid($webCustomerId)
    && (int)$pdo->query("SELECT COUNT(*) FROM clients WHERE tenant_id=1 AND name='Web Customer'")->fetchColumn() === 1
    && (string)$pdo->query('SELECT weekly_report_email FROM managed_customer_identity_bindings WHERE suite_customer_id='
        . $pdo->quote($webCustomerId))->fetchColumn() === 'web.admin@example.com'
    && (string)$pdo->query('SELECT owner_invite_email FROM managed_customer_identity_bindings WHERE suite_customer_id='
        . $pdo->quote($webCustomerId))->fetchColumn() === 'first.owner@example.com'
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox WHERE suite_customer_id='
        . $pdo->quote($webCustomerId))->fetchColumn() === 1
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_outbox WHERE suite_customer_id='
        . $pdo->quote($webCustomerId))->fetchColumn() === 1,
    'browser apply atomically creates the customer plus Safeharbor and ID events from the reviewed plan');

$replayedWeb = mp_managed_customer_web_onboarding_apply($pdo, 1, 44, $webPlan, $identitySigner, 1_800_000_100);
operator_check(($replayedWeb['replayed'] ?? false) === true
    && $replayedWeb['customer_id'] === $webCreated['customer_id']
    && $replayedWeb['client_id'] === $webCreated['client_id']
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_identity_outbox WHERE suite_customer_id='
        . $pdo->quote($webCustomerId))->fetchColumn() === 1,
    'retry after committed create reuses the exact immutable client without a duplicate event');

$noInvitePlan = mp_managed_customer_web_onboarding_plan(
    $pdo,
    1,
    44,
    [
        'name' => 'No Invite Customer',
        'identity_tenant_slug' => 'no-invite-customer',
        'weekly_report_email' => 'reports@example.com',
        'owner_invite_email' => 'ignored@example.com',
    ],
    $identitySigner,
    1_800_000_000
);
$wrongActorRefused = false;
try {
    mp_managed_customer_web_onboarding_apply(
        $pdo,
        1,
        45,
        $noInvitePlan,
        $identitySigner,
        1_800_000_100
    );
} catch (TenantLifecycleInvalid $e) {
    $wrongActorRefused = true;
}
operator_check($noInvitePlan['owner_invite_email'] === null && $wrongActorRefused
    && (int)$pdo->query("SELECT COUNT(*) FROM clients WHERE name='No Invite Customer'")->fetchColumn() === 0,
    'browser plan keeps invitation opt-in explicit and cannot move between signed-in admins');
$legacyReportPlan = $noInvitePlan;
$legacyReportPlan['plan_version'] = 1;
operator_check(mp_managed_customer_web_onboarding_plan_current($legacyReportPlan, 1, 44, 1_800_000_100, $pdo)
    && !mp_managed_customer_web_onboarding_plan_current($legacyReportPlan, 1, 45, 1_800_000_100, $pdo)
    && !mp_managed_customer_web_onboarding_plan_current($legacyReportPlan, 2, 44, 1_800_000_100, $pdo)
    && !mp_managed_customer_web_onboarding_plan_current($legacyReportPlan, 1, 44, 1_800_000_601, $pdo),
    'legacy report-only review retains exact actor tenant and expiry checks');
$legacyReportCreated = mp_managed_customer_web_onboarding_apply($pdo, 1, 44, $legacyReportPlan, $identitySigner, 1_800_000_100);
operator_check(($legacyReportCreated['created'] ?? false) === true
    && $pdo->query('SELECT owner_invite_email FROM managed_customer_identity_bindings WHERE suite_customer_id='
        . $pdo->quote($legacyReportCreated['customer_id']))->fetchColumn() === null,
    'legacy house report-only apply preserves its signed null owner intent');
tenant_unbind();

$adoptPlan = mp_managed_customer_operator_run(
    [
        'operator.php', 'adopt', '--tenant=8west', "--client-id=$legacyId",
        '--expected-name=Legacy Active', '--expected-version=0', '--mode=plan',
    ],
    $pdo
);
operator_check($adoptPlan['exit_code'] === 0 && $adoptPlan['payload']['state'] === 'legacy_active'
    && (int)$pdo->query("SELECT suite_customer_version FROM clients WHERE id=$legacyId")->fetchColumn() === 0,
    'active-only adoption plan recognizes the exact legacy row without changing it');
$adopted = mp_managed_customer_operator_run(
    [
        'operator.php', 'adopt', '--tenant=8west', "--client-id=$legacyId",
        '--expected-name=Legacy Active', '--expected-version=0', '--mode=apply',
        '--confirm=APPLY MANAGED CUSTOMER ADOPT :: 8west :: ' . $legacyId . ' :: 0 :: Legacy Active',
    ],
    $pdo
);
$adoptedCustomerId = (string)($adopted['payload']['customer_id'] ?? '');
$adoptionCount = (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox WHERE suite_customer_id='
    . $pdo->quote($adoptedCustomerId))->fetchColumn();
operator_check($adopted['exit_code'] === 0 && $adopted['payload']['adopted'] === true
    && $adoptionCount === 1
    && (int)$pdo->query("SELECT COUNT(*) FROM agents WHERE client_id=$legacyId")->fetchColumn() === 1
    && (int)$pdo->query("SELECT COUNT(*) FROM enrollment_keys WHERE client_id=$legacyId")->fetchColumn() === 1
    && $pdo->query("SELECT notes FROM clients WHERE id=$legacyId")->fetchColumn() === 'preserve me',
    'confirmed adoption preserves the active client and all local ownership rows');
$adoptRetry = mp_managed_customer_operator_run(
    [
        'operator.php', 'adopt', '--tenant=8west', "--client-id=$legacyId",
        '--expected-name=Legacy Active', '--expected-version=0', '--mode=apply',
        '--confirm=APPLY MANAGED CUSTOMER ADOPT :: 8west :: ' . $legacyId . ' :: 0 :: Legacy Active',
    ],
    $pdo
);
operator_check($adoptRetry['exit_code'] === 0 && $adoptRetry['payload']['adopted'] === false
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox WHERE suite_customer_id='
        . $pdo->quote($adoptedCustomerId))->fetchColumn() === $adoptionCount,
    'operator adoption retry is idempotent even though the original expectation was version zero');

$reservedAdopt = mp_managed_customer_operator_run(
    [
        'operator.php', 'adopt', '--tenant=8west', "--client-id=$reservedId",
        '--expected-name=' . MP_HOUSE_RECLAIM_CLIENT_NAME, '--expected-version=0', '--mode=apply',
        '--confirm=APPLY MANAGED CUSTOMER ADOPT :: 8west :: ' . $reservedId . ' :: 0 :: ' . MP_HOUSE_RECLAIM_CLIENT_NAME,
    ],
    $pdo
);
$crossTenantAdopt = mp_managed_customer_operator_run(
    [
        'operator.php', 'adopt', '--tenant=8west', "--client-id=$otherId",
        '--expected-name=Other Tenant Legacy', '--expected-version=0', '--mode=apply',
        '--confirm=APPLY MANAGED CUSTOMER ADOPT :: 8west :: ' . $otherId . ' :: 0 :: Other Tenant Legacy',
    ],
    $pdo
);
operator_check($reservedAdopt['exit_code'] === 1 && $crossTenantAdopt['exit_code'] === 1
    && (int)$pdo->query("SELECT COUNT(*) FROM clients WHERE id=$reservedId AND suite_customer_id IS NULL")->fetchColumn() === 1
    && (int)$pdo->query("SELECT COUNT(*) FROM clients WHERE id=$otherId AND suite_customer_id IS NULL")->fetchColumn() === 1,
    'operator adoption preserves reserved-row and cross-tenant refusal gates');

$renamePlan = mp_managed_customer_operator_run(
    [
        'operator.php', 'rename', '--tenant=8west', "--client-id=$legacyId",
        '--expected-name=Legacy Active', '--expected-version=1', '--new-name=Legacy Renamed', '--mode=plan',
    ],
    $pdo
);
$renamed = mp_managed_customer_operator_run(
    [
        'operator.php', 'rename', '--tenant=8west', "--client-id=$legacyId",
        '--expected-name=Legacy Active', '--expected-version=1', '--new-name=Legacy Renamed', '--mode=apply',
        '--confirm=APPLY MANAGED CUSTOMER RENAME :: 8west :: ' . $legacyId
            . ' :: 1 :: Legacy Active :: Legacy Renamed',
    ],
    $pdo
);
operator_check($renamePlan['exit_code'] === 0 && $renamePlan['payload']['state'] === 'rename'
    && $renamed['exit_code'] === 0 && $renamed['payload']['renamed'] === true
    && $renamed['payload']['customer_id'] === $adoptedCustomerId
    && $renamed['payload']['source_version'] === 2
    && $pdo->query("SELECT name FROM clients WHERE id=$legacyId")->fetchColumn() === 'Legacy Renamed',
    'plan/apply rename keeps the stable UUID and advances to active v2');
$renameNoop = mp_managed_customer_operator_run(
    [
        'operator.php', 'rename', '--tenant=8west', "--client-id=$legacyId",
        '--expected-name=Legacy Renamed', '--expected-version=2', '--new-name=Legacy Renamed', '--mode=apply',
        '--confirm=APPLY MANAGED CUSTOMER RENAME :: 8west :: ' . $legacyId
            . ' :: 2 :: Legacy Renamed :: Legacy Renamed',
    ],
    $pdo
);
operator_check($renameNoop['exit_code'] === 0 && $renameNoop['payload']['renamed'] === false
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox WHERE suite_customer_id='
        . $pdo->quote($adoptedCustomerId))->fetchColumn() === 2,
    'operator exact rename no-op emits no third event');

$identityRenamed = mp_managed_customer_operator_run(
    [
        'operator.php', 'rename', '--tenant=8west', '--client-id=' . $identityClientId,
        '--expected-name=8 West Lifestyle', '--expected-version=1',
        '--new-name=8 West Lifestyle Test', '--mode=apply',
        '--confirm=APPLY MANAGED CUSTOMER RENAME :: 8west :: ' . $identityClientId
            . ' :: 1 :: 8 West Lifestyle :: 8 West Lifestyle Test',
    ],
    $pdo
);
$identityV2Event = $pdo->query(
    'SELECT event_id,payload_json FROM managed_customer_identity_outbox WHERE suite_customer_id='
        . $pdo->quote($identityCustomerId) . ' AND source_version=2'
)->fetch();
$safeharborV2Event = $pdo->query(
    'SELECT event_id,payload_json FROM managed_customer_outbox WHERE suite_customer_id='
        . $pdo->quote($identityCustomerId) . ' AND source_version=2'
)->fetch();
operator_check($identityRenamed['exit_code'] === 0 && $identityRenamed['payload']['source_version'] === 2
    && is_array($identityV2Event) && is_array($safeharborV2Event)
    && $identityV2Event['event_id'] === $safeharborV2Event['event_id']
    && (json_decode((string)$identityV2Event['payload_json'], true)['display_name'] ?? null)
        === '8 West Lifestyle Test',
    'operator rename mirrors a bound customer with the exact v1 event id and next version');

$pdo->exec("UPDATE managed_customer_outbox SET delivered_at='2026-08-27 00:00:00'
    WHERE event_id=" . $pdo->quote($createdEventId));
$CONFIG['managed_customer_dispatch']['tenant_slugs'] = ['8west'];
$CONFIG['managed_customer_dispatch']['customer_ids'] = [$createdCustomerId];
$replayArgs = [
    'operator.php', 'replay', '--tenant=8west', "--event-id=$createdEventId",
    "--customer-id=$createdCustomerId", '--expected-name=8 West IT', '--expected-version=1',
    '--expected-status=active',
];
$replaySenderCalls = 0;
$replaySender = static function (string $rawBody, ?string &$error, ?int &$status) use (&$replaySenderCalls): bool {
    $replaySenderCalls++;
    $status = 200;
    return true;
};
$beforeReplay = serialize($pdo->query('SELECT * FROM managed_customer_outbox ORDER BY id')->fetchAll());
$replayPlan = mp_managed_customer_operator_run(array_merge($replayArgs, ['--mode=plan']), $pdo, $replaySender);
$replayApply = mp_managed_customer_operator_run(array_merge(
    $replayArgs,
    [
        '--mode=apply',
        '--confirm=APPLY MANAGED CUSTOMER REPLAY :: 8west :: ' . $createdEventId
            . ' :: ' . $createdCustomerId . ' :: 1 :: active :: 8 West IT',
    ]
), $pdo, $replaySender);
operator_check($replayPlan['exit_code'] === 0 && $replaySenderCalls === 1
    && $replayApply['exit_code'] === 0 && $replayApply['payload']['replayed'] === true
    && serialize($pdo->query('SELECT * FROM managed_customer_outbox ORDER BY id')->fetchAll()) === $beforeReplay,
    'replay plan performs no external send and apply sends once without altering outbox state');

$secretFailureSender = static function (string $rawBody, ?string &$error, ?int &$status): bool {
    $error = 'customer-secret-token';
    $status = 503;
    return false;
};
$failedReplay = mp_managed_customer_operator_run(array_merge(
    $replayArgs,
    [
        '--mode=apply',
        '--confirm=APPLY MANAGED CUSTOMER REPLAY :: 8west :: ' . $createdEventId
            . ' :: ' . $createdCustomerId . ' :: 1 :: active :: 8 West IT',
    ]
), $pdo, $secretFailureSender);
$failedOutput = mp_managed_customer_operator_output($failedReplay['payload']);
operator_check($failedReplay['exit_code'] === 1
    && $failedReplay['payload']['delivery_error'] === 'delivery_failed'
    && !str_contains($failedOutput, 'customer-secret-token')
    && strlen($failedOutput) <= MP_MANAGED_CUSTOMER_OPERATOR_MAX_OUTPUT_BYTES
    && serialize($pdo->query('SELECT * FROM managed_customer_outbox ORDER BY id')->fetchAll()) === $beforeReplay,
    'failed replay output is bounded and sanitizes sender detail while keeping outbox byte-for-byte unchanged');

// One original inactive event through the real operator, with a synthetic excluded customer.
$makeInactive = static function (string $name) use ($pdo): array {
    return tenant_scope(1, static function () use ($pdo, $name): array {
        $id = mp_active_tenant_write($pdo, 1,
            static fn(PDO $tx): int => mp_managed_customer_create_client($tx, 1, $name));
        $customer = (string)$pdo->query("SELECT suite_customer_id FROM clients WHERE id=$id")->fetchColumn();
        $deleted = mp_active_tenant_write($pdo, 1,
            static fn(PDO $tx): array => mp_managed_customer_delete_client($tx, 1, $id));
        if (($deleted['ok'] ?? false) !== true) throw new RuntimeException('synthetic deletion failed');
        $pdo->exec("UPDATE managed_customer_outbox SET delivered_at='2026-08-27 00:00:00' WHERE source_version=1"
            . ' AND suite_customer_id=' . $pdo->quote($customer));
        return $pdo->query('SELECT * FROM managed_customer_outbox WHERE source_version=2 AND suite_customer_id='
            . $pdo->quote($customer))->fetch();
    });
};
$inactive = $makeInactive('Synthetic Retired Customer');
$inactiveId = (int)$inactive['id'];
$inactiveCustomer = (string)$inactive['suite_customer_id'];
$CONFIG['managed_customer_dispatch']['customer_ids'] = [];
$CONFIG['managed_customer_dispatch']['tenant_wide_slugs'] = [];
$inactiveOptions = [
    'tenant'=>'8west', 'outbox-id'=>(string)$inactiveId, 'event-id'=>$inactive['event_id'],
    'customer-id'=>$inactiveCustomer, 'expected-version'=>'2', 'expected-status'=>'inactive',
    'expected-name'=>'Synthetic Retired Customer', 'expected-payload-sha256'=>hash('sha256', $inactive['payload_json']),
];
$inactiveRun = static function (array $options, ?callable $sender = null) use ($pdo): array {
    $args = ['operator.php', 'deliver-inactive-event'];
    foreach ($options as $key=>$value) $args[] = '--' . $key . '=' . $value;
    return mp_managed_customer_operator_run($args, $pdo, $sender);
};
$snapshot = static fn(): string => serialize($pdo->query('SELECT * FROM managed_customer_outbox ORDER BY id')->fetchAll());
$sendCount = 0;
$inactiveSender = static function (string $raw, ?string &$error, ?int &$status) use (&$sendCount, $inactive): bool {
    $sendCount++;
    if ($raw !== $inactive['payload_json']) throw new RuntimeException('changed frozen body');
    $status = 200;
    return true;
};
$beforeInactive = $snapshot();
$plan = $inactiveRun($inactiveOptions + ['mode'=>'plan'], $inactiveSender);
operator_check($plan['exit_code'] === 0 && $plan['payload']['eligible'] === true
    && $sendCount === 0 && $snapshot() === $beforeInactive,
    'exact inactive plan validates the excluded customer with no sender or outbox writes');
$confirmed = $inactiveOptions + ['mode'=>'apply', 'confirm'=>$plan['payload']['confirmation_required'] ?? 'missing'];
$badConfirmation = $confirmed; $badConfirmation['confirm'] .= ' changed';
operator_check($inactiveRun($badConfirmation, $inactiveSender)['exit_code'] === 2 && $sendCount === 0,
    'inactive apply requires the complete exact tuple and raw digest confirmation');
foreach (['tenant'=>'other', 'outbox-id'=>'4294967295', 'event-id'=>mp_managed_customer_uuidv4(),
    'customer-id'=>mp_managed_customer_uuidv4(), 'expected-version'=>'3', 'expected-status'=>'active',
    'expected-name'=>'synthetic retired customer', 'expected-payload-sha256'=>str_repeat('0',64)] as $key=>$value) {
    $changed = $inactiveOptions; $changed[$key]=$value;
    operator_check($inactiveRun($changed + ['mode'=>'plan'], $inactiveSender)['exit_code'] !== 0
        && $sendCount === 0 && $snapshot() === $beforeInactive, 'inactive expectation refuses changed ' . $key);
}
$CONFIG['managed_customer_dispatch']['enabled'] = false;
operator_check($inactiveRun($inactiveOptions + ['mode'=>'plan'])['exit_code'] === 1, 'inactive plan honors master off');
$CONFIG['managed_customer_dispatch']['enabled'] = true;
$CONFIG['managed_customer_dispatch']['tenant_slugs'] = [];
operator_check($inactiveRun($inactiveOptions + ['mode'=>'plan'])['exit_code'] === 1, 'inactive plan requires primary provider admission');
$CONFIG['managed_customer_dispatch']['tenant_slugs'] = ['8west'];
$pdo->exec("UPDATE tenants SET status='suspended' WHERE id=1");
operator_check($inactiveRun($inactiveOptions + ['mode'=>'plan'])['exit_code'] === 1, 'inactive plan refuses suspended actual tenant');
$pdo->exec("UPDATE tenants SET status='active' WHERE id=1");
$pdo->beginTransaction();
$nested = $inactiveRun($confirmed, $inactiveSender);
operator_check($nested['exit_code'] === 1 && $sendCount === 0 && $pdo->inTransaction(),
    'inactive apply refuses caller-owned transaction without sending or committing caller work');
$pdo->rollBack();
foreach (["next_attempt_at='2999-01-01 00:00:00'", "dead_lettered_at='2026-08-27 00:00:00'", 'attempts=max_attempts'] as $state) {
    $pdo->exec("UPDATE managed_customer_outbox SET $state WHERE id=$inactiveId");
    operator_check($inactiveRun($inactiveOptions + ['mode'=>'plan'])['exit_code'] === 1 && $sendCount === 0,
        'inactive operator preserves due, dead-letter and attempt-limit predicate: ' . $state);
    $pdo->exec("UPDATE managed_customer_outbox SET next_attempt_at='2000-01-01 00:00:00', dead_lettered_at=NULL, attempts=0 WHERE id=$inactiveId");
}
foreach (['master','provider','payload'] as $drift) {
    $pdo->onBegin=static function () use($pdo,$drift,$inactiveId): void {
        global $CONFIG;
        if($drift==='master') $CONFIG['managed_customer_dispatch']['enabled']=false;
        elseif($drift==='provider') $CONFIG['managed_customer_dispatch']['tenant_slugs']=[];
        else $pdo->exec("UPDATE managed_customer_outbox SET payload_json=payload_json || ' ' WHERE id=$inactiveId");
    };
    operator_check($inactiveRun($confirmed,$inactiveSender)['exit_code']===1 && $sendCount===0,
        'inactive locked recheck catches '.$drift.' drift after initial selection without sending');
    $CONFIG['managed_customer_dispatch']['enabled']=true;
    $CONFIG['managed_customer_dispatch']['tenant_slugs']=['8west'];
    $pdo->prepare('UPDATE managed_customer_outbox SET payload_json=? WHERE id=?')->execute([$inactive['payload_json'],$inactiveId]);
}
// Break lineage in committed synthetic state, then restore it without touching production.
$pdo->exec('UPDATE managed_customer_outbox SET delivered_at=NULL WHERE source_version=1 AND suite_customer_id='
    . $pdo->quote($inactiveCustomer));
operator_check($inactiveRun($inactiveOptions + ['mode'=>'plan'])['exit_code'] === 1 && $sendCount === 0,
    'inactive candidate cannot overtake its undelivered original active predecessor');
$pdo->exec("UPDATE managed_customer_outbox SET delivered_at='2026-08-27 00:00:00' WHERE source_version=1 AND suite_customer_id="
    . $pdo->quote($inactiveCustomer));
// Future active and all other rows must remain outside this exact operator invocation.
tenant_scope(1, static fn() => mp_active_tenant_write($pdo,1,
    static fn(PDO $tx) => mp_managed_customer_enqueue($tx,1,'8west',$inactiveCustomer,3,
        'Synthetic Retired Customer','active')));
$otherBefore = serialize($pdo->query("SELECT * FROM managed_customer_outbox WHERE id<>$inactiveId ORDER BY id")->fetchAll());
$applied = $inactiveRun($confirmed, $inactiveSender);
operator_check($applied['exit_code'] === 0 && $applied['payload']['delivered'] === true
    && $applied['payload']['outcome_recorded'] === true && $sendCount === 1
    && $pdo->query("SELECT delivered_at FROM managed_customer_outbox WHERE id=$inactiveId")->fetchColumn() !== null
    && serialize($pdo->query("SELECT * FROM managed_customer_outbox WHERE id<>$inactiveId ORDER BY id")->fetchAll()) === $otherBefore
    && $CONFIG['managed_customer_dispatch']['customer_ids'] === [],
    'inactive apply sends original bytes once and changes only its delivery metadata, not routes or future active');
operator_check($inactiveRun($confirmed, $inactiveSender)['exit_code'] === 1 && $sendCount === 1,
    'a committed delivered event cannot be resent through pending inactive recovery');

foreach (['before','after','sender'] as $fault) {
    $faultRow = $makeInactive('Synthetic Unknown ' . $fault);
    $faultOptions = $inactiveOptions;
    $faultOptions['outbox-id']=(string)$faultRow['id']; $faultOptions['event-id']=$faultRow['event_id'];
    $faultOptions['customer-id']=$faultRow['suite_customer_id']; $faultOptions['expected-name']='Synthetic Unknown ' . $fault;
    $faultOptions['expected-payload-sha256']=hash('sha256',$faultRow['payload_json']);
    $faultPlan=$inactiveRun($faultOptions + ['mode'=>'plan']);
    $calls=0;
    $pdo->commitFault=$fault === 'sender' ? '' : $fault;
    $unknown=$inactiveRun($faultOptions + ['mode'=>'apply','confirm'=>$faultPlan['payload']['confirmation_required']],
        static function (string $raw, ?string &$error, ?int &$status) use (&$calls,$fault): bool {
            $calls++; if($fault==='sender') throw new RuntimeException('private transport detail');
            $status=200; return true;
        });
    $pdo->commitFault='';
    $persisted=$pdo->query('SELECT delivered_at FROM managed_customer_outbox WHERE id='.(int)$faultRow['id'])->fetchColumn();
    operator_check($unknown['exit_code'] === 1 && $calls === 1
        && $unknown['payload']['delivered'] === null && $unknown['payload']['outcome_recorded'] === null
        && $unknown['payload']['sender_entered'] === true
        && $unknown['payload']['delivery_error'] === 'delivery_outcome_unknown'
        && !str_contains(mp_managed_customer_operator_output($unknown['payload']), 'private')
        && (($persisted !== null) === ($fault === 'after')) && !$pdo->inTransaction(),
        'inactive ' . $fault . ' failure after sender entry is unknown with no automatic resend');
}

// Same-UUID restore of a removed identity-bound customer through the supported operator.
$restoreFixture = tenant_scope(1, static fn(): array => mp_active_tenant_write($pdo, 1,
    static fn(PDO $tx): array => mp_managed_customer_identity_create_client(
        $tx, 1, 'Removed Bound Customer', 'removed-bound-customer', 'removed@example.com', null
    )));
$restoreCustomer = (string)$restoreFixture['customer_id'];
tenant_scope(1, static fn(): array => mp_active_tenant_write($pdo, 1,
    static fn(PDO $tx): array => mp_managed_customer_identity_delete_client($tx, 1, (int)$restoreFixture['client_id'])));
$restoreArgs = [
    'operator.php', 'restore', '--tenant=8west', '--customer-id=' . $restoreCustomer,
    '--expected-name=Removed Bound Customer', '--expected-version=2', '--identity-tenant-slug=removed-bound-customer',
];
$restoreSnapshot = static fn(): string => serialize([
    $pdo->query('SELECT * FROM clients ORDER BY id')->fetchAll(),
    $pdo->query('SELECT * FROM managed_customer_outbox ORDER BY id')->fetchAll(),
    $pdo->query('SELECT * FROM managed_customer_identity_bindings ORDER BY suite_customer_id')->fetchAll(),
    $pdo->query('SELECT * FROM managed_customer_identity_outbox ORDER BY id')->fetchAll(),
]);
$beforeRestore = $restoreSnapshot();
$restoreNoSecret = mp_managed_customer_operator_run(array_merge($restoreArgs, ['--mode=plan']), $pdo);
$restorePlan = mp_managed_customer_operator_run(array_merge($restoreArgs, ['--mode=plan']), $pdo, null, $identitySigner);
$restoreConfirmation = (string)($restorePlan['payload']['confirmation_required'] ?? '');
$restorePlanOutput = mp_managed_customer_operator_output($restorePlan['payload']);
operator_check($restoreNoSecret['exit_code'] === 1 && $restorePlan['exit_code'] === 0
    && $restorePlan['payload']['state'] === 'removed_restorable'
    && $restorePlan['payload']['restored_version'] === 3
    && $restorePlan['payload']['identity_schema_version'] === 2
    && $restorePlan['payload']['keys_devices_accounts_restored'] === false
    && $restorePlan['payload']['admitted'] === false && $restorePlan['payload']['admits_on_apply'] === false
    && preg_match('/^APPLY MANAGED CUSTOMER IDENTITY RESTORE :: plan-hmac-v1=[a-f0-9]{64}$/D',
        $restoreConfirmation) === 1
    && !str_contains($restorePlanOutput, 'removed@example.com')
    && !str_contains($restorePlanOutput, hash('sha256', 'removed@example.com'))
    && $restoreSnapshot() === $beforeRestore,
    'restore plan is zero-write, fails closed without the confirmation secret, and prints only an opaque HMAC');
$restoreWrong = mp_managed_customer_operator_run(
    array_merge($restoreArgs, ['--mode=apply', '--confirm=' . $restoreConfirmation . '0']), $pdo, null, $identitySigner
);
$restoreChanged = mp_managed_customer_operator_run(array_merge(array_map(
    static fn(string $arg): string => str_starts_with($arg, '--expected-name=') ? '--expected-name=Other Name' : $arg,
    $restoreArgs
), ['--mode=plan']), $pdo, null, $identitySigner);
operator_check($restoreWrong['exit_code'] === 2 && $restoreChanged['exit_code'] === 1
    && $restoreSnapshot() === $beforeRestore,
    'restore apply needs the exact plan confirmation and a changed expectation refuses before any write');
$pdo->onBegin = static function () use ($pdo): void {
    // Plan transaction first; the apply transaction then finds a competing same-name client.
    $pdo->onBegin = static function () use ($pdo): void {
        $pdo->exec("INSERT INTO clients(tenant_id,name,notes) VALUES (1,'Removed Bound Customer','competing writer')");
    };
};
$restoreRaced = mp_managed_customer_operator_run(
    array_merge($restoreArgs, ['--mode=apply', '--confirm=' . $restoreConfirmation]), $pdo, null, $identitySigner
);
$pdo->onBegin = null;
operator_check($restoreRaced['exit_code'] === 1
    && (int)$pdo->query('SELECT COUNT(*) FROM clients WHERE suite_customer_id=' . $pdo->quote($restoreCustomer))->fetchColumn() === 0
    && (int)$pdo->query('SELECT COUNT(*) FROM managed_customer_outbox WHERE suite_customer_id=' . $pdo->quote($restoreCustomer))
        ->fetchColumn() === 2,
    'the locked apply recheck refuses a competing same-name client that appeared after confirmation');
$pdo->exec("DELETE FROM clients WHERE tenant_id=1 AND name='Removed Bound Customer' AND notes='competing writer'");
$restoreApplied = mp_managed_customer_operator_run(
    array_merge($restoreArgs, ['--mode=apply', '--confirm=' . $restoreConfirmation]), $pdo, null, $identitySigner
);
$restoredV1 = $pdo->query('SELECT event_id,status FROM managed_customer_outbox WHERE suite_customer_id='
    . $pdo->quote($restoreCustomer) . ' AND source_version=3')->fetch();
$restoredV2 = $pdo->query('SELECT id,event_id,status FROM managed_customer_identity_outbox WHERE suite_customer_id='
    . $pdo->quote($restoreCustomer) . ' AND source_version=3')->fetch();
operator_check($restoreApplied['exit_code'] === 0 && $restoreApplied['payload']['restored'] === true
    && $restoreApplied['payload']['source_version'] === 3
    && $restoreApplied['payload']['identity_v2_delivery'] === 'existing_dispatch_policy_applies'
    && $restoreApplied['payload']['admitted'] === false
    && is_array($restoredV1) && is_array($restoredV2)
    && $restoredV1['event_id'] === $restoreApplied['payload']['event_id']
    && $restoredV2['event_id'] === $restoredV1['event_id']
    && $restoredV1['status'] === 'active' && $restoredV2['status'] === 'active'
    && (int)$restoredV2['id'] === $restoreApplied['payload']['identity_outbox_id']
    && (int)$pdo->query('SELECT COUNT(*) FROM clients WHERE suite_customer_id=' . $pdo->quote($restoreCustomer))->fetchColumn() === 1,
    'confirmed restore appends the active version on both channels and, without the artifact, truthfully reports it unadmitted');
$afterRestore = $restoreSnapshot();
$restoreReplayed = mp_managed_customer_operator_run(
    array_merge($restoreArgs, ['--mode=apply', '--confirm=' . $restoreConfirmation]), $pdo, null, $identitySigner
);
$restoreReplanned = mp_managed_customer_operator_run(array_merge($restoreArgs, ['--mode=plan']), $pdo, null, $identitySigner);
operator_check($restoreReplayed['exit_code'] === 0 && $restoreReplayed['payload']['restored'] === false
    && $restoreReplayed['payload']['event_id'] === $restoreApplied['payload']['event_id']
    && $restoreReplayed['payload']['client_id'] === $restoreApplied['payload']['client_id']
    && $restoreReplayed['payload']['identity_outbox_id'] === $restoreApplied['payload']['identity_outbox_id']
    && $restoreReplanned['payload']['state'] === 'already_restored'
    && $restoreReplanned['payload']['confirmation_required'] === $restoreConfirmation
    && $restoreSnapshot() === $afterRestore,
    'a repeated confirmed restore returns the same v3, event and result without writing');

// A80: exact steps of an already-restored chain on both channels. The admission columns make the
// restore below genuinely `restored`; the ID steps use the dedicated-connection test seam.
require_once $libDir . DIRECTORY_SEPARATOR . 'managed_customer_identity_delivery.php';
$armedCases = [null, '', 'http_500', 'opexact_armed_' . str_repeat('a', 32), 'opexact_armed_' . str_repeat('A', 32),
    'OPEXACT_ARMED_' . str_repeat('a', 32), 'opexact_armed_' . str_repeat('a', 31), 'opexact_armed_' . str_repeat('a', 33),
    'opexact_armed_' . str_repeat('a', 32) . "\n", 'opexact_armed_' . str_repeat('g', 32),
    'xopexact_armed_' . str_repeat('a', 31), 'opexact_armed_'];
$armedParity = [];
foreach (['o.last_error' => 'last_error', 'o.error_code' => 'error_code'] as $column => $alias) {
    $probe = $pdo->prepare('SELECT ' . mp_managed_customer_exact_armed_sql($pdo, $column) . " FROM (SELECT ? AS $alias) o");
    foreach ($armedCases as $case) {
        $probe->execute([$case]);
        $armedParity[] = ((int)$probe->fetchColumn() === 1) === mp_managed_customer_exact_armed($case);
    }
}
$closedColumn = false;
try { mp_managed_customer_exact_armed_sql($pdo, 'last_error'); } catch (InvalidArgumentException $e) { $closedColumn = true; }
operator_check(count($armedParity) === 24 && !in_array(false, $armedParity, true) && $closedColumn
    && count(array_filter($armedCases, 'mp_managed_customer_exact_armed')) === 1,
    'the exact sentinel PHP predicate and its SQL twin agree on NULL, case, length and malformed lookalikes');
$armedState = static fn(array $changes): bool => mp_managed_customer_identity_upgrade_delivery_state_valid(array_replace([
    'attempts' => 0, 'max_attempts' => 10, 'error_code' => 'opexact_armed_' . str_repeat('d', 32), 'http_status' => null,
    'next_attempt_at' => '2026-08-27 00:00:00', 'created_at' => '2026-08-27 00:00:00',
    'delivered_at' => null, 'dead_lettered_at' => null,
], $changes));
operator_check($armedState([]) && !$armedState(['http_status' => 500])
    && $armedState(['attempts' => 3, 'http_status' => 500]) && $armedState(['attempts' => 10])
    && !$armedState(['attempts' => 11]) && !$armedState(['delivered_at' => '2026-08-27 00:00:00', 'http_status' => 200])
    && !$armedState(['attempts' => 1, 'dead_lettered_at' => '2026-08-27 00:00:00']),
    'ID state validation accepts an armed row only with its old counter rules and a coherent prior status');

$pdo->exec('ALTER TABLE managed_customer_outbox ADD COLUMN admission TEXT NULL');
$pdo->exec('ALTER TABLE managed_customer_identity_outbox ADD COLUMN admission TEXT NULL');
$CONFIG['managed_customer_dispatch']['enabled'] = true;
$CONFIG['managed_customer_dispatch']['tenant_slugs'] = ['8west'];
$CONFIG['managed_customer_dispatch']['customer_ids'] = [];
$CONFIG['managed_customer_dispatch']['tenant_wide_slugs'] = [];
$CONFIG['managed_customer_identity_dispatch'] = ['enabled' => true, 'tenant_slugs' => ['8west'], 'customer_ids' => [],
    'tenant_wide_slugs' => [], 'endpoint' => 'https://id.8westit.com/api/svc/milepost-customer-provision-v2.php',
    'hmac_secret' => str_repeat('b', 64), 'timeout_seconds' => 1];
$exactChain = static function (string $name, string $slug, bool $restore = true) use ($pdo): string {
    return tenant_scope(1, static function () use ($pdo, $name, $slug, $restore): string {
        $created = mp_active_tenant_write($pdo, 1, static fn(PDO $tx): array =>
            mp_managed_customer_identity_create_client($tx, 1, $name, $slug, $slug . '@example.com', null));
        $customer = (string)$created['customer_id'];
        mp_active_tenant_write($pdo, 1, static fn(PDO $tx): array =>
            mp_managed_customer_identity_delete_client($tx, 1, (int)$created['client_id']));
        if ($restore) {
            mp_active_tenant_write($pdo, 1, static fn(PDO $tx): array =>
                mp_managed_customer_identity_restore_client($tx, 1, $customer, $name, 2, $slug, true));
        }
        $pdo->exec("UPDATE managed_customer_outbox SET delivered_at='2026-08-27 00:00:00', last_http_status=200"
            . ' WHERE source_version=1 AND suite_customer_id=' . $pdo->quote($customer));
        $pdo->exec("UPDATE managed_customer_identity_outbox SET delivered_at='2026-08-27 00:00:00', http_status=200"
            . ' WHERE source_version=1 AND suite_customer_id=' . $pdo->quote($customer));
        return $customer;
    });
};
$exactRowsOf = static fn(string $table, string $customer): array => $pdo->query("SELECT * FROM $table WHERE suite_customer_id="
    . $pdo->quote($customer) . ' ORDER BY source_version')->fetchAll();
$exactOptions = static function (string $table, string $customer, int $version) use ($exactRowsOf): array {
    $rows = $exactRowsOf($table, $customer);
    $target = $rows[$version - 1];
    return ['tenant' => '8west', 'outbox-id' => (string)$target['id'], 'event-id' => (string)$target['event_id'],
        'customer-id' => $customer, 'expected-version' => (string)$version, 'expected-status' => (string)$target['status'],
        'expected-name' => (string)json_decode((string)$target['payload_json'], true)['display_name'],
        'expected-payload-sha256' => hash('sha256', (string)$target['payload_json']),
        'expected-restored-version' => '3', 'expected-restored-event-id' => (string)($rows[2]['event_id'] ?? mp_managed_customer_uuidv4()),
        'expected-restored-payload-sha256' => hash('sha256', (string)($rows[2]['payload_json'] ?? ''))];
};
$exactExpected = static fn(array $o): array => ['tenant_slug' => $o['tenant'], 'outbox_id' => (int)$o['outbox-id'],
    'event_id' => $o['event-id'], 'customer_id' => $o['customer-id'], 'source_version' => (int)$o['expected-version'],
    'status' => $o['expected-status'], 'display_name' => $o['expected-name'], 'payload_sha256' => $o['expected-payload-sha256'],
    'restored_source_version' => (int)$o['expected-restored-version'], 'restored_event_id' => $o['expected-restored-event-id'],
    'restored_payload_sha256' => $o['expected-restored-payload-sha256']];
$exactConfirm = static fn(string $operation, array $o): string => mp_managed_customer_operator_confirmation($operation,
    $o['tenant'], $o['outbox-id'], $o['event-id'], $o['customer-id'], $o['expected-version'], $o['expected-status'],
    $o['expected-name'], $o['expected-payload-sha256'], $o['expected-restored-version'], $o['expected-restored-event-id'],
    $o['expected-restored-payload-sha256']);
$exactRun = static function (string $operation, array $options, ?callable $sender = null) use ($pdo): array {
    $args = ['operator.php', $operation];
    foreach ($options as $key => $value) $args[] = '--' . $key . '=' . $value;
    return mp_managed_customer_operator_run($args, $pdo, $sender, null, $pdo);
};
$exactApply = static fn(string $operation, array $options, ?callable $sender = null): array =>
    $exactRun($operation, $options + ['mode' => 'apply', 'confirm' => $exactConfirm($operation, $options)], $sender);
$exactCalls = [];
$stubSender = static function (bool $result, ?int $code, ?string $failure = null, bool $throw = false) use (&$exactCalls): Closure {
    return static function (string $raw, ?string &$error, ?int &$status) use (&$exactCalls, $result, $code, $failure, $throw): bool {
        $exactCalls[] = $raw;
        if ($throw) throw new RuntimeException('private transport detail');
        $status = $code;
        $error = $failure;
        return $result;
    };
};
$idAck = static function (string $raw, ?string &$error, ?int &$status): bool {
    $event = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
    $ack = ['ok' => true, 'schema_version' => $event['schema_version'], 'provider_tenant_slug' => $event['provider_tenant_slug'],
        'customer_id' => $event['customer_id'], 'source_version' => $event['source_version'], 'event_id' => $event['event_id'],
        'status' => $event['status'], 'identity_tenant_slug' => $event['identity_tenant_slug'],
        'receipt_id' => mp_managed_customer_identity_expected_receipt_id($raw, $event)];
    $status = 200;
    $error = mp_managed_customer_identity_validate_response(json_encode($ack, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 200, $raw, $event);
    return $error === null;
};
$idSender = static function (string $raw, ?string &$error, ?int &$status) use (&$exactCalls, $idAck): bool {
    $exactCalls[] = $raw;
    return $idAck($raw, $error, $status);
};
$outboxSnapshot = static fn(): string => serialize([
    $pdo->query('SELECT * FROM managed_customer_outbox ORDER BY id')->fetchAll(),
    $pdo->query('SELECT * FROM managed_customer_identity_outbox ORDER BY id')->fetchAll(),
]);
$exactRow = static fn(string $table, int $id): array => $pdo->query("SELECT * FROM $table WHERE id=$id")->fetch();
$secondCommitFault = static function (string $fault) use ($pdo): void {
    $pdo->onBegin = static function () use ($pdo, $fault): void {
        $pdo->onBegin = static function () use ($pdo, $fault): void { $pdo->commitFault = $fault; };
    };
};

$exactCustomer = $exactChain('Exact Chain Customer', 'exact-chain-customer');
$shV2 = $exactOptions('managed_customer_outbox', $exactCustomer, 2);
$shV3 = $exactOptions('managed_customer_outbox', $exactCustomer, 3);
$shV2Id = (int)$shV2['outbox-id'];
$shV3Id = (int)$shV3['outbox-id'];
$exactRestoredRows = [$exactRow('managed_customer_outbox', $shV3Id),
    $exactRowsOf('managed_customer_identity_outbox', $exactCustomer)[2]];
$frozenSnapshot = static fn(): string => serialize(array_map(static fn(string $table): array => $pdo->query(
    "SELECT id, payload_json, admission FROM $table WHERE suite_customer_id=" . $pdo->quote($exactCustomer) . ' ORDER BY id')
    ->fetchAll(), ['managed_customer_outbox', 'managed_customer_identity_outbox']));
$frozenBefore = $frozenSnapshot();
operator_check(array_column($exactRestoredRows, 'admission') === ['restored', 'restored']
    && json_decode((string)$exactRestoredRows[0]['payload_json'], true)['schema_version'] === 2
    && json_decode((string)$exactRestoredRows[1]['payload_json'], true)['schema_version'] === 4,
    'the exact-step fixture is an already-restored chain with genuine SH2/ID4 restored markers');

// PLAN: zero sends and writes, an eleven-field confirmation, and bounded receiver context only.
$beforeExactPlan = $outboxSnapshot();
$shPlan = $exactRun('deliver-restored-event', $shV2 + ['mode' => 'plan'], $stubSender(true, 200));
$shPlanOutput = mp_managed_customer_operator_output($shPlan['payload']);
operator_check($shPlan['exit_code'] === 0 && $shPlan['payload']['state'] === 'planned'
    && $shPlan['payload']['channel'] === 'safeharbor_v1'
    && $shPlan['payload']['confirmation_required'] === $exactConfirm('deliver-restored-event', $shV2)
    && $shPlan['payload']['safeharbor_expected']['request_sha256'] === $shV2['expected-payload-sha256']
    && $shPlan['payload']['safeharbor_expected']['provider_tenant_slug'] === '8west'
    && !str_contains($shPlanOutput, 'receipt_id') && !str_contains($shPlanOutput, '"tenant_id"')
    && !str_contains($shPlanOutput, 'exact-chain-customer@example.com')
    && $exactCalls === [] && $outboxSnapshot() === $beforeExactPlan,
    'exact Safeharbor plan proves the chain with no sender or write and prints only the receiver tuple');
$shapeRefusals = [
    $exactRun('deliver-restored-event', $shV2 + ['mode' => 'plan', 'nonce' => str_repeat('a', 32)]),
    $exactRun('deliver-restored-event', array_diff_key($shV2, ['expected-restored-version' => true]) + ['mode' => 'plan']),
    $exactRun('deliver-restored-event', $shV2 + ['mode' => 'apply', 'confirm' => $exactConfirm('deliver-restored-event', $shV2) . 'x']),
    $exactRun('deliver-identity-event', $shV2 + ['mode' => 'apply', 'confirm' => $exactConfirm('deliver-restored-event', $shV2)]),
];
operator_check(array_column($shapeRefusals, 'exit_code') === [2, 2, 2, 2] && $exactCalls === []
    && $outboxSnapshot() === $beforeExactPlan,
    'exact operations refuse a nonce option, a missing field and a confirmation for another field set or operation');
foreach (['tenant' => 'other', 'outbox-id' => (string)$shV3Id, 'event-id' => mp_managed_customer_uuidv4(),
    'customer-id' => mp_managed_customer_uuidv4(), 'expected-name' => 'exact chain customer',
    'expected-payload-sha256' => str_repeat('0', 64), 'expected-restored-event-id' => mp_managed_customer_uuidv4(),
    'expected-restored-payload-sha256' => str_repeat('1', 64), 'expected-restored-version' => '4'] as $key => $value) {
    $changed = $shV2; $changed[$key] = $value;
    operator_check($exactRun('deliver-restored-event', $changed + ['mode' => 'plan'])['exit_code'] !== 0
        && $exactCalls === [] && $outboxSnapshot() === $beforeExactPlan, 'exact expectation refuses changed ' . $key);
}
operator_check($exactRun('deliver-restored-event', $shV3 + ['mode' => 'plan'])['exit_code'] === 1
    && $exactRun('deliver-identity-event', $exactOptions('managed_customer_identity_outbox', $exactCustomer, 3) + ['mode' => 'plan'])['exit_code'] === 1
    && $exactCalls === [],
    'on both channels the active restored step waits for its original inactive event');
$unrestored = $exactChain('Exact Unrestored Customer', 'exact-unrestored-customer', false);
$unmarkedRows = $exactRowsOf('managed_customer_outbox', $restoreCustomer);
$pdo->exec("UPDATE managed_customer_outbox SET delivered_at='2026-08-27 00:00:00', last_http_status=200 WHERE id="
    . (int)$unmarkedRows[0]['id']);
operator_check($exactRun('deliver-restored-event', $exactOptions('managed_customer_outbox', $unrestored, 2) + ['mode' => 'plan'])['exit_code'] === 1
    && $unmarkedRows[2]['admission'] === null
    && $exactRun('deliver-restored-event', $exactOptions('managed_customer_outbox', $restoreCustomer, 2) + ['mode' => 'plan'])['exit_code'] === 1
    && $exactCalls === [],
    'a v2 without a committed current restore, or behind an unmarked restore, refuses');

// The unrestored deletion has two valid routes. Cron can win after an exact operator plan.
$overlapTarget = $exactRowsOf('managed_customer_outbox', $unrestored)[1];
$overlapOptions = $inactiveOptions;
$overlapOptions['outbox-id'] = (string)$overlapTarget['id'];
$overlapOptions['event-id'] = $overlapTarget['event_id'];
$overlapOptions['customer-id'] = $unrestored;
$overlapOptions['expected-name'] = 'Exact Unrestored Customer';
$overlapOptions['expected-payload-sha256'] = hash('sha256', $overlapTarget['payload_json']);
$overlapPlan = $inactiveRun($overlapOptions + ['mode'=>'plan']);
$overlapBodies = [];
$overlapSender = static function (string $raw, ?string &$error, ?int &$http) use (&$overlapBodies): bool {
    $overlapBodies[] = $raw;
    $http = 200;
    return true;
};
$overlapDrain = tenant_scope(1, static fn(): array => mp_managed_customer_dispatch_due($pdo, 100, $overlapSender));
$afterCron = $inactiveRun($overlapOptions + ['mode'=>'apply', 'confirm'=>$overlapPlan['payload']['confirmation_required'] ?? ''],
    $overlapSender);
operator_check($overlapPlan['exit_code'] === 0 && $afterCron['exit_code'] === 1
    && ($afterCron['payload']['error'] ?? null) === 'operation_refused'
    && $overlapDrain['sent'] === count($overlapBodies)
    && count(array_keys($overlapBodies, $overlapTarget['payload_json'], true)) === 1
    && $exactRow('managed_customer_outbox', $shV2Id)['delivered_at'] === null,
    'cron sends an unrestored deletion once, holds the restored chain and invalidates the earlier exact plan');

// HOLD: an earlier invocation armed the target and stopped before HTTP (its committed sentinel).
$foreignNonce = 'opexact_armed_' . str_repeat('c', 32);
$pdo->exec("UPDATE managed_customer_outbox SET last_error='$foreignNonce' WHERE id=$shV2Id");
$held = $exactApply('deliver-restored-event', $shV2, $stubSender(true, 200));
$heldPlan = $exactRun('deliver-restored-event', $shV2 + ['mode' => 'plan']);
operator_check($held['exit_code'] === 1 && $held['payload']['state'] === 'unresolved'
    && $held['payload']['sender_entered'] === false && $held['payload']['armed_by_this_invocation'] === false
    && $held['payload']['nonce'] === str_repeat('c', 32) && $held['payload']['delivered'] === null
    && $heldPlan['exit_code'] === 1 && $heldPlan['payload']['state'] === 'unresolved'
    && $exactCalls === [] && $exactRow('managed_customer_outbox', $shV2Id)['last_error'] === $foreignNonce,
    'an armed target from another invocation (crash before HTTP, wrong nonce) holds nonzero with no send');
// Ordinary dispatch skips only the armed row; its successor waits and another customer continues.
// The exact-route allowlist keeps this check to these two customers' rows.
$bystander = tenant_scope(1, static fn(): int => mp_active_tenant_write($pdo, 1,
    static fn(PDO $tx): int => mp_managed_customer_create_client($tx, 1, 'Exact Bystander')));
$bystanderCustomer = (string)$pdo->query("SELECT suite_customer_id FROM clients WHERE id=$bystander")->fetchColumn();
$ordinarySent = [];
$ordinarySender = static function (string $raw, ?string &$error, ?int &$status) use (&$ordinarySent): bool {
    $ordinarySent[] = (string)json_decode($raw, true)['customer_id'];
    $status = 200;
    return true;
};
$CONFIG['managed_customer_dispatch']['customer_ids'] = [$exactCustomer, $bystanderCustomer];
tenant_scope(1, static fn(): array => mp_managed_customer_dispatch_due($pdo, 100, $ordinarySender));
$skippedArmed = $ordinarySent === [$bystanderCustomer];
// A candidate selected before the ARM commits is excluded by the locked recheck.
$pdo->exec("UPDATE managed_customer_outbox SET last_error='' WHERE id=$shV2Id");
$ordinarySent = [];
$pdo->onBegin = static function () use ($pdo, $shV2Id, $foreignNonce): void {
    $pdo->exec("UPDATE managed_customer_outbox SET last_error='$foreignNonce' WHERE id=$shV2Id");
};
tenant_scope(1, static fn(): array => mp_managed_customer_dispatch_due($pdo, 100, $ordinarySender));
$pdo->onBegin = null;
$CONFIG['managed_customer_dispatch']['customer_ids'] = [];
operator_check($skippedArmed && $ordinarySent === []
    && $exactRow('managed_customer_outbox', $shV2Id)['last_error'] === $foreignNonce
    && $exactRow('managed_customer_outbox', $shV2Id)['delivered_at'] === null,
    'ordinary dispatch excludes an armed row in selection and after its lock while other customers continue');
$pdo->exec("UPDATE managed_customer_outbox SET last_error='' WHERE id=$shV2Id"); // test-only stand-in for reviewed recovery

// ARM whose commit is unconfirmed never sends: rolled back (not armed) or committed (armed and held).
// A188: it still reports the receiver tuple and the stored prior status of the target it proved.
$armFaultCases = [
    'before commit, no prior status' => ['before', 0, '', null],
    'after commit, no prior status' => ['after', 0, '', null],
    'before commit, prior 500' => ['before', 2, 'http_500', 500],
    'after commit, prior 500' => ['after', 2, 'http_500', 500],
];
foreach ($armFaultCases as $label => [$fault, $priorAttempts, $priorError, $priorStatus]) {
    $pdo->prepare('UPDATE managed_customer_outbox SET attempts=?, last_error=?, last_http_status=? WHERE id=?')
        ->execute([$priorAttempts, $priorError, $priorStatus, $shV2Id]);
    $pdo->commitFault = $fault;
    $armFault = $exactApply('deliver-restored-event', $shV2, $stubSender(true, 200));
    $pdo->commitFault = '';
    $armedError = (string)$exactRow('managed_customer_outbox', $shV2Id)['last_error'];
    operator_check($armFault['exit_code'] === 1 && $armFault['payload']['state'] === 'unresolved'
        && $armFault['payload']['arm_committed'] === null && $armFault['payload']['sender_entered'] === false
        && $armFault['payload']['stored_prior_http_status'] === $priorStatus
        && ($armFault['payload']['safeharbor_expected']['request_sha256'] ?? null) === $shV2['expected-payload-sha256']
        && $exactCalls === []
        && ($fault === 'before' ? $armedError === $priorError : $armedError === 'opexact_armed_' . $armFault['payload']['nonce']),
        'an exact Safeharbor ARM commit failure ' . $label . ' sends nothing and keeps the proved receiver and prior status');
    $pdo->exec("UPDATE managed_customer_outbox SET attempts=0, last_error='', last_http_status=NULL WHERE id=$shV2Id");
}

// Every unconfirmed send outcome is UNRESOLVED: nonce kept, counters and prior HTTP 500 preserved.
$pdo->exec("UPDATE managed_customer_outbox SET attempts=2, last_error='http_500', last_http_status=500 WHERE id=$shV2Id");
$counters = static fn(array $row): array => [$row['attempts'], $row['max_attempts'], $row['next_attempt_at'],
    $row['last_http_status'], $row['delivered_at'], $row['dead_lettered_at']];
$priorCounters = $counters($exactRow('managed_customer_outbox', $shV2Id));
foreach ([
    'false 500' => [$stubSender(false, 500, 'http_500'), 500],
    'true 202' => [$stubSender(true, 202), 202],
    'invalid receipt' => [$stubSender(false, 200, 'invalid_response'), 200],
    'sender exception' => [$stubSender(true, 200, null, true), null],
] as $label => [$outcomeSender, $observed]) {
    $callsBefore = count($exactCalls);
    $unresolved = $exactApply('deliver-restored-event', $shV2, $outcomeSender);
    $row = $exactRow('managed_customer_outbox', $shV2Id);
    $again = $exactApply('deliver-restored-event', $shV2, $stubSender(true, 200));
    operator_check($unresolved['exit_code'] === 1 && $unresolved['payload']['state'] === 'unresolved'
        && $unresolved['payload']['sender_entered'] === true && $unresolved['payload']['delivered'] === null
        && $unresolved['payload']['outcome_recorded'] === false
        && $unresolved['payload']['armed_by_this_invocation'] === true
        && $unresolved['payload']['observed_http_status'] === $observed
        && $unresolved['payload']['stored_prior_http_status'] === 500
        && $row['last_error'] === 'opexact_armed_' . $unresolved['payload']['nonce']
        && $counters($row) === $priorCounters
        && !str_contains(mp_managed_customer_operator_output($unresolved['payload']), 'private')
        && $again['exit_code'] === 1 && $again['payload']['state'] === 'unresolved'
        && $again['payload']['sender_entered'] === false
        && count($exactCalls) === $callsBefore + 1
        && $exactCalls[$callsBefore] === (string)$exactRow('managed_customer_outbox', $shV2Id)['payload_json'],
        'exact Safeharbor ' . $label . ' is unresolved, keeps its nonce and counters, and a later invocation holds');
    $pdo->exec("UPDATE managed_customer_outbox SET last_error='http_500' WHERE id=$shV2Id");
}

// A lost final commit acknowledgement is UNKNOWN; the committed success then replays with no send.
$secondCommitFault('after');
$lostAck = $exactApply('deliver-restored-event', $shV2, $stubSender(true, 200));
$pdo->commitFault = '';
$pdo->onBegin = null;
$lostAckRow = $exactRow('managed_customer_outbox', $shV2Id);
$callsAfterLostAck = count($exactCalls);
$replayed = $exactApply('deliver-restored-event', $shV2, $stubSender(true, 200));
operator_check($lostAck['exit_code'] === 1 && $lostAck['payload']['state'] === 'unresolved'
    && $lostAck['payload']['delivered'] === null && $lostAck['payload']['outcome_recorded'] === null
    && $lostAckRow['delivered_at'] !== null && $lostAckRow['last_error'] === '' && (int)$lostAckRow['last_http_status'] === 200
    && (int)$lostAckRow['attempts'] === 2
    && $replayed['exit_code'] === 0 && $replayed['payload']['state'] === 'already_delivered'
    && $replayed['payload']['sender_entered'] === false && count($exactCalls) === $callsAfterLostAck,
    'a server-committed success with a lost acknowledgement is unknown, then replays as already delivered with no send');
// A rolled-back final commit keeps the nonce and holds.
$secondCommitFault('before');
$rolledBack = $exactApply('deliver-restored-event', $shV3, $stubSender(true, 200));
$pdo->commitFault = '';
$pdo->onBegin = null;
$rolledBackRow = $exactRow('managed_customer_outbox', $shV3Id);
operator_check($rolledBack['exit_code'] === 1 && $rolledBack['payload']['state'] === 'unresolved'
    && $rolledBack['payload']['outcome_recorded'] === null && $rolledBackRow['delivered_at'] === null
    && $rolledBackRow['last_error'] === 'opexact_armed_' . $rolledBack['payload']['nonce']
    && $exactApply('deliver-restored-event', $shV3, $stubSender(true, 200))['payload']['state'] === 'unresolved',
    'a rolled-back final commit keeps the nonce durable and later invocations hold');
$pdo->exec("UPDATE managed_customer_outbox SET last_error='' WHERE id=$shV3Id"); // test-only stand-in for reviewed recovery
// Two confirmed applies: the one started during the other's SEND holds; the owner of the nonce sends once.
$raceResult = null;
$raceSender = $stubSender(true, 200);
$pdo->onBegin = static function () use ($pdo, &$raceResult, $raceSender, $exactExpected, $shV3): void {
    $pdo->onBegin = static function () use ($pdo, &$raceResult, $raceSender, $exactExpected, $shV3): void {
        $raceResult = mp_managed_customer_deliver_restored_event($pdo, 1, '8west', $exactExpected($shV3), false, $raceSender);
    };
};
$callsBeforeRace = count($exactCalls);
$raced = $exactApply('deliver-restored-event', $shV3, $stubSender(true, 200));
$pdo->onBegin = null;
$racedRow = $exactRow('managed_customer_outbox', $shV3Id);
operator_check($raced['exit_code'] === 0 && $raced['payload']['state'] === 'delivered'
    && $raced['payload']['observed_http_status'] === 200
    && is_array($raceResult) && $raceResult['state'] === 'unresolved' && $raceResult['sender_entered'] === false
    && $raceResult['armed_by_this_invocation'] === false
    && count($exactCalls) === $callsBeforeRace + 1 && $racedRow['last_error'] === ''
    && (int)$racedRow['last_http_status'] === 200 && $racedRow['delivered_at'] !== null,
    'concurrent exact applies send once: only the invocation whose ARM committed its nonce enters the sender');

// ID v2 -> v3 through the dedicated-connection seam, with a repairable attempts == max target.
$idV2 = $exactOptions('managed_customer_identity_outbox', $exactCustomer, 2);
$idV3 = $exactOptions('managed_customer_identity_outbox', $exactCustomer, 3);
$idV2Id = (int)$idV2['outbox-id'];
$idV2Raw = (string)$exactRow('managed_customer_identity_outbox', $idV2Id)['payload_json'];
$idV2ReceiptId = mp_managed_customer_identity_expected_receipt_id($idV2Raw, json_decode($idV2Raw, true));
$callsBeforeIdArm = count($exactCalls);
foreach ($armFaultCases as $label => [$fault, $priorAttempts, $priorError, $priorStatus]) {
    $pdo->prepare('UPDATE managed_customer_identity_outbox SET attempts=?, error_code=?, http_status=? WHERE id=?')
        ->execute([$priorAttempts, $priorError, $priorStatus, $idV2Id]);
    $pdo->commitFault = $fault;
    $idArmFault = $exactApply('deliver-identity-event', $idV2, $stubSender(true, 200));
    $pdo->commitFault = '';
    $idArmedError = (string)$exactRow('managed_customer_identity_outbox', $idV2Id)['error_code'];
    operator_check($idArmFault['exit_code'] === 1 && $idArmFault['payload']['state'] === 'unresolved'
        && $idArmFault['payload']['arm_committed'] === null && $idArmFault['payload']['sender_entered'] === false
        && $idArmFault['payload']['stored_prior_http_status'] === $priorStatus
        && ($idArmFault['payload']['expected_receipt_id'] ?? null) === $idV2ReceiptId
        && count($exactCalls) === $callsBeforeIdArm
        && ($fault === 'before' ? $idArmedError === $priorError : $idArmedError === 'opexact_armed_' . $idArmFault['payload']['nonce']),
        'an exact ID ARM commit failure ' . $label . ' sends nothing and keeps the proved receipt id and prior status');
    $pdo->exec("UPDATE managed_customer_identity_outbox SET attempts=0, error_code='', http_status=NULL WHERE id=$idV2Id");
}
$pdo->exec("UPDATE managed_customer_identity_outbox SET attempts=max_attempts, error_code='transport_error', http_status=NULL WHERE id=$idV2Id");
$idPriorCounters = $counters(array_replace($exactRow('managed_customer_identity_outbox', $idV2Id),
    ['last_http_status' => $exactRow('managed_customer_identity_outbox', $idV2Id)['http_status']]));
$idPlan = $exactRun('deliver-identity-event', $idV2 + ['mode' => 'plan']);
$idTarget = $exactRow('managed_customer_identity_outbox', $idV2Id);
operator_check($idPlan['exit_code'] === 0 && $idPlan['payload']['state'] === 'planned'
    && $idPlan['payload']['channel'] === 'identity_v2'
    && $idPlan['payload']['expected_receipt_id'] === mp_managed_customer_identity_expected_receipt_id(
        (string)$idTarget['payload_json'], json_decode((string)$idTarget['payload_json'], true))
    && !array_key_exists('safeharbor_expected', $idPlan['payload']),
    'exact ID plan reports the deterministic receipt id of the original bytes');
$idUnresolved = $exactApply('deliver-identity-event', $idV2, $stubSender(false, 503, 'http_503'));
$idArmedRow = $exactRow('managed_customer_identity_outbox', $idV2Id);
operator_check($idUnresolved['exit_code'] === 1 && $idUnresolved['payload']['state'] === 'unresolved'
    && $idUnresolved['payload']['observed_http_status'] === 503 && $idUnresolved['payload']['stored_prior_http_status'] === null
    && $idArmedRow['error_code'] === 'opexact_armed_' . $idUnresolved['payload']['nonce']
    && $counters(array_replace($idArmedRow, ['last_http_status' => $idArmedRow['http_status']])) === $idPriorCounters
    && mp_managed_customer_identity_upgrade_delivery_state_valid($idArmedRow),
    'an unconfirmed ID send at attempts == max keeps its nonce, counters and NULL prior status');
$CONFIG['managed_customer_identity_dispatch']['customer_ids'] = [$exactCustomer, $unrestored];
$ordinarySent = [];
$ordinaryIdSender = static function (string $raw, ?string &$error, ?int &$status) use (&$ordinarySent, $idAck): bool {
    $ordinarySent[] = (string)json_decode($raw, true)['customer_id'];
    return $idAck($raw, $error, $status);
};
tenant_scope(1, static fn(): array => mp_managed_customer_identity_dispatch_due($pdo, 100, $ordinaryIdSender));
$CONFIG['managed_customer_identity_dispatch']['customer_ids'] = [];
operator_check($ordinarySent === [$unrestored]
    && $exactRow('managed_customer_identity_outbox', $idV2Id)['error_code'] === $idArmedRow['error_code'],
    'ordinary ID dispatch excludes the armed row and holds its successor');
$pdo->exec("UPDATE managed_customer_identity_outbox SET error_code='transport_error' WHERE id=$idV2Id"); // test-only recovery
$callsBeforeId = count($exactCalls);
$idSent2 = $exactApply('deliver-identity-event', $idV2, $idSender);
$idSent3 = $exactApply('deliver-identity-event', $idV3, $idSender);
$idReplay = $exactApply('deliver-identity-event', $idV3, $idSender);
$idRows = $exactRowsOf('managed_customer_identity_outbox', $exactCustomer);
operator_check($idSent2['exit_code'] === 0 && $idSent2['payload']['state'] === 'delivered'
    && $idSent3['exit_code'] === 0 && $idSent3['payload']['state'] === 'delivered'
    && $idReplay['exit_code'] === 0 && $idReplay['payload']['state'] === 'already_delivered'
    && count($exactCalls) === $callsBeforeId + 2
    && $exactCalls[$callsBeforeId] === (string)$idRows[1]['payload_json']
    && $exactCalls[$callsBeforeId + 1] === (string)$idRows[2]['payload_json']
    && array_column($idRows, 'error_code') === ['', '', ''] && array_map('intval', array_column($idRows, 'http_status')) === [200, 200, 200]
    && (int)$idRows[1]['attempts'] === 10,
    'confirmed ID v2 then v3 send the original bytes once each, record observed 200 and replay with no send');
operator_check($frozenSnapshot() === $frozenBefore && $CONFIG['managed_customer_dispatch']['customer_ids'] === []
    && $CONFIG['managed_customer_identity_dispatch']['customer_ids'] === [],
    'exact steps change no frozen payload, marker or route configuration');

$invalidShape = mp_managed_customer_operator_run(
    ['operator.php', 'inspect', '--tenant=8west', '--tenant=other', '--name=8 West IT'],
    $pdo
);
operator_check($invalidShape['exit_code'] === 2 && $invalidShape['payload'] === [
    'ok'=>false, 'error'=>'invalid_arguments',
], 'duplicate or ambiguous operator options fail closed with one fixed error code');

operator_check(tenant_bound() === null, 'every operator success and refusal structurally clears tenant scope');

// Read-only link health: one row per client, with no email, note or payload, and no writes.
require_once $libDir . DIRECTORY_SEPARATOR . 'suite_link_health.php';
$healthBefore = serialize([$pdo->query('SELECT * FROM clients ORDER BY id')->fetchAll(),
    $pdo->query('SELECT * FROM managed_customer_identity_outbox ORDER BY id')->fetchAll()]);
$health = tenant_scope(1, static fn(): array => mp_suite_link_health($pdo, 1));
$healthByName = array_column($health, null, 'name');
$healthJson = json_encode($health, JSON_THROW_ON_ERROR);
operator_check(count($health) === (int)$pdo->query('SELECT COUNT(*) FROM clients WHERE tenant_id=1')->fetchColumn()
    && ($healthByName[MP_HOUSE_RECLAIM_CLIENT_NAME]['state'] ?? null) === 'excluded_reclaim'
    && ($healthByName['Unrelated Customer']['state'] ?? null) === 'not_registered'
    && ($healthByName['8 West Lifestyle Test']['identity_tenant_slug'] ?? null) === '8-west-lifestyle'
    && ($healthByName['8 West Lifestyle Test']['state'] ?? null) === 'incomplete'
    && array_key_exists('identity_tenant_slug', $healthByName['8 West IT'] ?? []) && $healthByName['8 West IT']['identity_tenant_slug'] === null
    && preg_match('/\Acustomer-[a-f0-9]{32}\z/D', (string)($healthByName['Web Customer']['identity_tenant_slug'] ?? '')) === 1
    && !str_contains($healthJson, '@') && !str_contains($healthJson, 'do not output') && !str_contains($healthJson, 'payload')
    && serialize([$pdo->query('SELECT * FROM clients ORDER BY id')->fetchAll(),
        $pdo->query('SELECT * FROM managed_customer_identity_outbox ORDER BY id')->fetchAll()]) === $healthBefore
    && !array_filter($health, static fn(array $row): bool => ($row['name'] ?? '') === 'Other Tenant Legacy'),
    'link health lists every client of one provider, excludes the reclaim client, prints no address and writes nothing');

// Isolate held/requeue cases from the pending rows used to exercise earlier operator failures.
$heldDb = new PDO('sqlite::memory:', null, null,
    [PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
foreach (['tenants', 'managed_customer_outbox'] as $table) {
    $heldDb->exec($pdo->query('SELECT sql FROM sqlite_master WHERE name=' . $pdo->quote($table))->fetchColumn());
}
$heldDb->exec('CREATE TABLE audit_log (id INTEGER PRIMARY KEY, tenant_id INTEGER NOT NULL, user_id INTEGER,
    agent_id INTEGER, action TEXT NOT NULL, detail TEXT NOT NULL, ip TEXT NOT NULL)');
$heldDb->exec("INSERT INTO tenants (id,slug,name,status) VALUES (1,'8west','House','active'),(2,'other','Other','active')");
$CONFIG['managed_customer_dispatch']['enabled'] = true;
$CONFIG['managed_customer_dispatch']['tenant_slugs'] = ['8west'];
$CONFIG['managed_customer_dispatch']['tenant_wide_slugs'] = [];
$CONFIG['managed_customer_dispatch']['customer_ids'] = [];
$heldRun = static function (string $operation, array $options, ?callable $sender = null) use ($heldDb): array {
    $args = ['operator.php', $operation];
    foreach ($options as $key => $value) $args[] = "--$key=$value";
    return mp_managed_customer_operator_run($args, $heldDb, $sender);
};
$heldRow = static fn(int $id): array => $heldDb->query("SELECT * FROM managed_customer_outbox WHERE id=$id")->fetch();
$heldSnapshot = static fn(): array => $heldDb->query('SELECT * FROM managed_customer_outbox ORDER BY id')->fetchAll();
$auditRows = static fn(): array => $heldDb->query('SELECT tenant_id, user_id, agent_id, action, detail, ip
    FROM audit_log ORDER BY id')->fetchAll();
$heldEvent = static function (string $customer, int $version, string $status, string $name, int $tenant = 1)
    use ($heldDb, $heldRow): array {
    tenant_scope($tenant, static fn() => mp_active_tenant_write($heldDb, $tenant, static fn(PDO $tx) =>
        mp_managed_customer_enqueue($tx, $tenant, $tenant === 1 ? '8west' : 'other', $customer, $version, $name, $status)));
    return $heldRow((int)$heldDb->lastInsertId());
};
$eventOptions = static fn(array $row): array => [
    'tenant'=>'8west', 'outbox-id'=>(string)$row['id'], 'event-id'=>$row['event_id'],
    'customer-id'=>$row['suite_customer_id'], 'expected-version'=>(string)$row['source_version'],
    'expected-status'=>$row['status'], 'expected-name'=>json_decode($row['payload_json'], true)['display_name'],
    'expected-payload-sha256'=>hash('sha256', $row['payload_json']),
];
$markDead = static function (array $row) use ($heldDb): void {
    $heldDb->prepare("UPDATE managed_customer_outbox SET dead_lettered_at=CURRENT_TIMESTAMP, attempts=max_attempts,
        last_error='http_503', last_http_status=503, next_attempt_at='2999-01-01 00:00:00' WHERE id=?")->execute([$row['id']]);
};
$sentBodies = [];
$heldSender = static function (string $raw, ?string &$error, ?int &$status) use (&$sentBodies): bool {
    $sentBodies[] = $raw;
    $status = 200;
    return true;
};
$heldDrain = static fn(): array => tenant_scope(1, static fn(): array => mp_managed_customer_dispatch_due($heldDb, 10, $heldSender));
$recover = mp_managed_customer_uuidv4();
$birth = $heldEvent($recover, 1, 'active', 'Recover Customer');
$deletion = $heldEvent($recover, 2, 'inactive', 'Recover Customer');
$otherHeld = $heldEvent(mp_managed_customer_uuidv4(), 1, 'active', 'Other Tenant Held', 2);
$markDead($otherHeld);
$markDead($birth);
$heldDb->prepare("UPDATE managed_customer_outbox SET created_at='2000-01-01 00:00:00' WHERE id=?")->execute([$deletion['id']]);
$beforeHeld = $heldSnapshot();
$list = $heldRun('list-held', ['tenant'=>'8west']);
$listed = $list['payload']['rows'] ?? [];
$listOutput = mp_managed_customer_operator_output($list['payload']);
operator_check($list['exit_code'] === 0 && $list['payload']['more'] === false && count($listed) === 2
    && $listed[0]['reason'] === 'dead_lettered' && $listed[0]['attempts'] === 10
    && $listed[1] === ['outbox_id'=>(int)$deletion['id'], 'event_id'=>$deletion['event_id'], 'customer_id'=>$recover,
        'source_version'=>2, 'status'=>'inactive', 'display_name'=>'Recover Customer',
        'payload_sha256'=>hash('sha256',$deletion['payload_json']), 'attempts'=>0, 'reason'=>'blocked_dead_letter']
    && !str_contains($listOutput, 'Other Tenant Held') && !str_contains($listOutput, 'payload_json')
    && $heldSnapshot() === $beforeHeld, 'list-held gives the blocked deletion tuple, bounded to the requested tenant without writes');

$birthOptions = $eventOptions($birth);
$requeue = static fn(array $options): array => $heldRun('requeue-dead-letter', $options, $heldSender);
$requeuePlan = $requeue($birthOptions + ['mode'=>'plan']);
$confirmBirth = $requeuePlan['payload']['confirmation_required'] ?? '';
$applyBirth = $birthOptions + ['mode'=>'apply', 'confirm'=>$confirmBirth];
operator_check($requeuePlan['exit_code'] === 0 && $requeuePlan['payload']['eligible'] === true
    && $confirmBirth === 'APPLY MANAGED CUSTOMER REQUEUE-DEAD-LETTER :: ' . implode(' :: ', $birthOptions)
    && $heldSnapshot() === $beforeHeld && $auditRows() === [] && $sentBodies === [],
    'requeue plan confirms the whole tuple and writes and sends nothing');
operator_check($requeue(array_replace($applyBirth, ['confirm'=>'wrong']))['exit_code'] === 2 && $auditRows() === [],
    'requeue requires the operation-specific exact confirmation');
foreach (['outbox-id'=>(string)$deletion['id'], 'event-id'=>mp_managed_customer_uuidv4(), 'customer-id'=>mp_managed_customer_uuidv4(),
    'expected-version'=>'2', 'expected-status'=>'inactive', 'expected-name'=>'Changed', 'expected-payload-sha256'=>str_repeat('0',64)] as $key=>$value) {
    $mismatch = $requeue(array_replace($birthOptions, [$key=>$value]) + ['mode'=>'plan']);
    operator_check($mismatch['exit_code'] === 1 && $mismatch['payload']['error'] === 'operation_refused',
        'requeue refuses a mismatched ' . $key);
}
$CONFIG['managed_customer_dispatch']['enabled'] = false;
operator_check($requeue($applyBirth)['exit_code'] === 1, 'requeue apply rechecks enabled dispatch');
$CONFIG['managed_customer_dispatch']['enabled'] = true;
$CONFIG['managed_customer_dispatch']['tenant_slugs'] = [];
operator_check($requeue($applyBirth)['exit_code'] === 1, 'requeue apply requires the configured primary tenant');
$CONFIG['managed_customer_dispatch']['tenant_slugs'] = ['8west', 'other'];
operator_check($requeue(array_replace($birthOptions, ['tenant'=>'other']) + ['mode'=>'plan'])['exit_code'] === 1,
    'another allowlisted tenant cannot requeue this outbox row');
$CONFIG['managed_customer_dispatch']['tenant_slugs'] = ['8west'];
$heldDb->prepare('UPDATE managed_customer_outbox SET delivered_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$birth['id']]);
operator_check($requeue($applyBirth)['exit_code'] === 1, 'a delivered event with a dead-letter stamp cannot be made pending');
$heldDb->prepare('UPDATE managed_customer_outbox SET delivered_at=NULL WHERE id=?')->execute([$birth['id']]);
$heldDb->prepare('UPDATE managed_customer_outbox SET last_error=? WHERE id=?')->execute([mp_managed_customer_exact_sentinel(), $birth['id']]);
operator_check($requeue($applyBirth)['exit_code'] === 1, 'an armed event cannot be requeued');
$heldDb->prepare("UPDATE managed_customer_outbox SET last_error='http_503' WHERE id=?")->execute([$birth['id']]);
operator_check($requeue($eventOptions($deletion) + ['mode'=>'plan'])['exit_code'] === 1
    && $heldSnapshot() === $beforeHeld && $auditRows() === [] && $sentBodies === [],
    'a non-dead event and every refused tuple leave the outbox and audit log untouched');

$heldDb->exec("CREATE TEMP TRIGGER refuse_requeue_audit BEFORE INSERT ON audit_log
    BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
foreach ([false, true] as $callerOwnsTransaction) {
    if ($callerOwnsTransaction) $heldDb->beginTransaction();
    $auditFailure = $requeue($applyBirth);
    if ($callerOwnsTransaction) $heldDb->commit();
    operator_check($auditFailure['exit_code'] === 1 && $heldSnapshot() === $beforeHeld
        && $auditRows() === [] && $sentBodies === [], 'a failed audit rolls back the retry reset in a '
        . ($callerOwnsTransaction ? 'caller-owned transaction' : 'standalone apply'));
}
$heldDb->exec('DROP TRIGGER refuse_requeue_audit');

$appliedBirth = $requeue($applyBirth);
$newBirth = $heldRow((int)$birth['id']);
$expectedSnapshot = $beforeHeld;
$expectedSnapshot[0] = array_replace($beforeHeld[0], ['dead_lettered_at'=>null, 'attempts'=>0,
    'next_attempt_at'=>$newBirth['next_attempt_at'], 'last_error'=>'']);
$expectedAudit = [['tenant_id'=>1, 'user_id'=>null, 'agent_id'=>null, 'action'=>'managed_customer_requeue_dead_letter',
    'detail'=>"outbox_id={$birth['id']} event_id={$birth['event_id']} customer_id=$recover source_version=1", 'ip'=>'']];
operator_check($appliedBirth['exit_code'] === 0 && $appliedBirth['payload']['requeued'] === true
    && $newBirth['next_attempt_at'] >= $birth['next_attempt_at'] && $newBirth['next_attempt_at'] <= gmdate('Y-m-d H:i:s')
    && $heldSnapshot() === $expectedSnapshot && $auditRows() === $expectedAudit && $sentBodies === [],
    'requeue resets exactly one dead event, preserves its original bytes and observed HTTP status, and never sends');
$repeatApply = $requeue($applyBirth);
operator_check($repeatApply['exit_code'] === 1 && $repeatApply['payload']['error'] === 'operation_refused'
    && $heldSnapshot() === $expectedSnapshot && $auditRows() === $expectedAudit && $sentBodies === [],
    'a repeated apply leaves the reset outbox and its single tenant-stamped audit row intact and sends nothing');
$CONFIG['managed_customer_dispatch']['customer_ids'] = [$recover];
$birthDrain = $heldDrain();
$CONFIG['managed_customer_dispatch']['customer_ids'] = [];
$inactiveDrain = $heldDrain();
operator_check($birthDrain['sent'] === 1 && $inactiveDrain['sent'] === 1 && $heldDrain()['due'] === 0
    && $sentBodies === [$birth['payload_json'], $deletion['payload_json']]
    && $requeue($birthOptions + ['mode'=>'plan'])['exit_code'] === 1,
    'requeued v1 drains on its original route, inactive v2 follows by prior delivery, and a delivered event refuses requeue');
$deliveredSnapshot = $heldSnapshot();
$bodiesBeforeApply = $sentBodies;
$deliveredApply = $requeue($applyBirth);
operator_check($deliveredApply['exit_code'] === 1 && $deliveredApply['payload']['error'] === 'operation_refused'
    && $heldSnapshot() === $deliveredSnapshot && $auditRows() === $expectedAudit && $sentBodies === $bodiesBeforeApply,
    'applying the original confirmation after delivery preserves every outbox row, the audit log and all sender calls');

$recoverInactive = mp_managed_customer_uuidv4();
$prior = $heldEvent($recoverInactive, 1, 'active', 'Recover Inactive');
$target = $heldEvent($recoverInactive, 2, 'inactive', 'Recover Inactive');
$targetOptions = $eventOptions($target);
$markDead($target);
operator_check($requeue($targetOptions + ['mode'=>'plan'])['exit_code'] === 1,
    'requeue cannot skip a pending predecessor');
$markDead($prior);
$heldDb->prepare('UPDATE managed_customer_outbox SET delivered_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$prior['id']]);
operator_check($requeue($targetOptions + ['mode'=>'plan'])['exit_code'] === 1,
    'requeue refuses a predecessor with both delivery and dead-letter timestamps');
$heldDb->prepare('UPDATE managed_customer_outbox SET dead_lettered_at=NULL WHERE id=?')->execute([$prior['id']]);
$targetPlan = $requeue($targetOptions + ['mode'=>'plan']);
operator_check($targetPlan['exit_code'] === 0 && $auditRows() === $expectedAudit,
    'predecessor refusals and the next valid plan add no audit rows');
$targetApply = $requeue($targetOptions + ['mode'=>'apply', 'confirm'=>$targetPlan['payload']['confirmation_required'] ?? '']);
$deliver = static fn(array $options): array => $heldRun('deliver-inactive-event', $options, $heldSender);
$deliverPlan = $deliver($targetOptions + ['mode'=>'plan']);
$routable = tenant_scope(1, static fn() => mp_active_tenant_write($heldDb, 1, static fn(PDO $tx) =>
    mp_managed_customer_locked_route($tx, 1, '8west', mp_managed_customer_dispatch_allowlists_required(), false, $target)));
$deliverApply = $deliver($targetOptions + ['mode'=>'apply', 'confirm'=>$deliverPlan['payload']['confirmation_required'] ?? '']);
operator_check($targetPlan['exit_code'] === 0 && $targetApply['exit_code'] === 0 && $deliverPlan['exit_code'] === 0
    && $routable === 'prior_delivery' && $deliverApply['exit_code'] === 0 && $deliverApply['payload']['delivered'] === true
    && $heldDrain()['due'] === 0 && $sentBodies === [$birth['payload_json'], $deletion['payload_json'], $target['payload_json']],
    'after requeue the exact inactive plan and apply can deliver a cron-routable customer once');

$pageStart = $target['id'];
$pageIds = [];
for ($i = 0; $i < 6; $i++) {
    $longName = str_repeat(chr(65 + $i), 128);
    $long = $heldEvent(mp_managed_customer_uuidv4(), 1, 'active', $longName);
    $markDead($long);
    $pageIds[] = (int)$long['id'];
}
$page = $heldRun('list-held', ['tenant'=>'8west', 'after-outbox-id'=>(string)$pageStart]);
$pageRows = $page['payload']['rows'] ?? [];
$last = $heldRun('list-held', ['tenant'=>'8west', 'after-outbox-id'=>(string)$pageIds[4]]);
operator_check($page['exit_code'] === 0 && $page['payload']['more'] === true
    && array_column($pageRows, 'outbox_id') === array_slice($pageIds, 0, 5)
    && array_map('strlen', array_column($pageRows, 'display_name')) === array_fill(0, 5, 128)
    && strlen(mp_managed_customer_operator_output($page['payload'])) < MP_MANAGED_CUSTOMER_OPERATOR_MAX_OUTPUT_BYTES
    && $last['exit_code'] === 0 && $last['payload']['more'] === false
    && array_column($last['payload']['rows'], 'outbox_id') === [$pageIds[5]],
    'five full-length names fit a bounded page and the exclusive cursor resumes at the next row');

$reasonNames = ['routable_pending', 'armed', 'retrying', 'unroutable', 'blocked_pending'];
foreach ($reasonNames as $reason) {
    $customer = mp_managed_customer_uuidv4();
    if ($reason !== 'unroutable') {
        $first = $heldEvent($customer, 1, 'active', $reason);
        if ($reason !== 'blocked_pending') {
            $heldDb->prepare('UPDATE managed_customer_outbox SET delivered_at=CURRENT_TIMESTAMP WHERE id=?')->execute([$first['id']]);
        }
    }
    $row = $heldEvent($customer, 2, 'inactive', $reason);
    if ($reason === 'routable_pending') $stranded = $row;
    $heldDb->prepare("UPDATE managed_customer_outbox SET created_at='2000-01-01 00:00:00', last_error=?, attempts=? WHERE id=?")
        ->execute([$reason === 'armed' ? mp_managed_customer_exact_sentinel() : '', $reason === 'retrying' ? 1 : 0, $row['id']]);
}
$reasonPage = $heldRun('list-held', ['tenant'=>'8west', 'after-outbox-id'=>(string)$pageIds[5]]);
operator_check($reasonPage['exit_code'] === 0 && $reasonPage['payload']['more'] === false
    && array_column($reasonPage['payload']['rows'], 'reason') === $reasonNames
    && $reasonPage['payload']['rows'][0] === [
        'outbox_id'=>(int)$stranded['id'], 'event_id'=>$stranded['event_id'], 'customer_id'=>$stranded['suite_customer_id'],
        'source_version'=>2, 'status'=>'inactive', 'display_name'=>'routable_pending',
        'payload_sha256'=>hash('sha256', $stranded['payload_json']), 'attempts'=>0, 'reason'=>'routable_pending',
    ],
    'list-held distinguishes a routable stranded deletion, an armed target, retry, missing history and a pending predecessor');
operator_check($heldRun('list-held', ['tenant'=>'8west','after-outbox-id'=>'-1'])['exit_code'] === 2
    && $heldRun('list-held', ['tenant'=>'8west','mode'=>'apply'])['exit_code'] === 2,
    'list-held accepts only its tenant and optional unsigned cursor');

// A full Unicode name can expand to 768 bytes when JSON escapes its line separators.
$wideCursor = (int)$row['id'];
$wideChar = mb_strlen("\u{2028}", 'UTF-8') === 1 ? "\u{2028}" : '"';
$wideName = str_repeat($wideChar, 128);
$wideIds = [];
for ($i = 0; $i < 5; $i++) {
    $wide = $heldEvent(mp_managed_customer_uuidv4(), 1, 'active', $wideName);
    $markDead($wide);
    $wideIds[] = (int)$wide['id'];
}
$allWide = [];
$bounded = true;
do {
    $widePage = $heldRun('list-held', ['tenant'=>'8west', 'after-outbox-id'=>(string)$wideCursor]);
    $wire = mp_managed_customer_operator_output($widePage['payload']);
    $decoded = json_decode($wire, true, 8, JSON_THROW_ON_ERROR);
    $batch = $decoded['rows'] ?? [];
    $bounded = $bounded && $widePage['exit_code'] === 0 && $batch !== []
        && strlen($wire) <= MP_MANAGED_CUSTOMER_OPERATOR_MAX_OUTPUT_BYTES && $batch[0]['outbox_id'] > $wideCursor;
    if (!$bounded) break;
    array_push($allWide, ...$batch);
    $wideCursor = end($batch)['outbox_id'];
} while ($decoded['more'] && count($allWide) < count($wideIds));
operator_check($bounded && !$decoded['more'] && array_column($allWide, 'outbox_id') === $wideIds
    && array_column($allWide, 'display_name') === array_fill(0, 5, $wideName),
    'byte-aware pagination returns every complete JSON-escaped name and tuple within the wire limit');

echo "\n$passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);
