<?php
/** Managed-customer identity binding/outbox pure and source contract. No network. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$passes = 0;
$failures = 0;
function mci_check(bool $condition, string $name): void
{
    global $passes, $failures;
    if ($condition) { $passes++; echo "PASS $name\n"; }
    else { $failures++; echo "FAIL $name\n"; }
}
function mci_throws(callable $callback, string $class): bool
{
    try { $callback(); } catch (Throwable $e) { return $e instanceof $class; }
    return false;
}

$repoRoot = dirname(__DIR__, 2);
$tempParent = realpath(sys_get_temp_dir());
if ($tempParent === false) { fwrite(STDERR, "No temporary directory.\n"); exit(2); }
$prefix = 'milepost-managed-customer-identity-test-';
$fixture = $tempParent . DIRECTORY_SEPARATOR . $prefix . bin2hex(random_bytes(8));
$removeFixture = static function (string $root) use ($tempParent, $prefix): void {
    $real = realpath($root);
    if ($real === false || is_link($root) || !str_starts_with(basename($real), $prefix)) return;
    $normalized = str_replace('\\', '/', $real);
    $parent = str_replace('\\', '/', $tempParent);
    if (!str_starts_with($normalized, $parent . '/')) return;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $entry) {
        $path = $entry->getPathname();
        if (is_link($path) || $entry->isFile()) @unlink($path);
        elseif ($entry->isDir()) @rmdir($path);
    }
    @rmdir($real);
};
register_shutdown_function(static function () use ($removeFixture, $fixture): void {
    $removeFixture($fixture);
});

$libDir = $fixture . '/portal/lib';
$configDir = $fixture . '/portal/config';
if (!mkdir($libDir, 0700, true) || !mkdir($configDir, 0700, true)) {
    fwrite(STDERR, "Could not create fixture.\n"); exit(2);
}
foreach ([
    'bootstrap.php', 'tenancy.php', 'managed_customer.php',
    'suite_managed_provider.php', 'managed_customer_identity_v2.php', 'managed_customer_identity.php',
] as $file) {
    if (!copy($repoRoot . '/portal/lib/' . $file, $libDir . '/' . $file)) {
        fwrite(STDERR, "Could not copy fixture library.\n"); exit(2);
    }
}
$config = <<<'PHP'
<?php
return ['db'=>['host'=>'127.0.0.1','name'=>'unused','user'=>'unused','pass'=>'','charset'=>'utf8mb4']];
PHP;
if (file_put_contents($configDir . '/config.php', $config) !== strlen($config)) {
    fwrite(STDERR, "Could not write fixture config.\n"); exit(2);
}

if (!function_exists('mb_internal_encoding')) { function mb_internal_encoding($encoding = null) { return true; } }
if (!function_exists('mb_strlen')) { function mb_strlen($value, $encoding = null) { return strlen((string)$value); } }
if (!function_exists('mb_strtolower')) { function mb_strtolower($value, $encoding = null) { return strtolower((string)$value); } }
if (!function_exists('mb_substr')) {
    function mb_substr($value, $start, $length = null, $encoding = null) {
        return substr((string)$value, (int)$start, $length === null ? null : (int)$length);
    }
}

require_once $libDir . '/managed_customer_identity.php';

$customerId = '01234567-89ab-4def-8abc-0123456789ab';
$eventId = '89abcdef-0123-4567-89ab-cdef01234567';
$payload = mp_managed_customer_identity_v2_payload(
    $customerId,
    1,
    'Example Customer',
    'active',
    'approved-customer-slug',
    ' Reports@Example.com ',
    null,
    $eventId,
    1609459200
);
$canonical = mp_managed_customer_identity_canonical_payload(array_reverse($payload, true));
$json = mp_managed_customer_identity_payload_json(array_reverse($payload, true));
mci_check(array_keys($canonical) === MP_MANAGED_CUSTOMER_IDENTITY_V2_KEYS
    && $canonical === $payload,
    'valid input is restored to the exact producer key order');
mci_check($json === '{"schema_version":2,"provider_tenant_slug":"8west",'
    . '"customer_id":"01234567-89ab-4def-8abc-0123456789ab","source_version":1,'
    . '"display_name":"Example Customer","status":"active",'
    . '"identity_tenant_slug":"approved-customer-slug",'
    . '"weekly_report_email":"reports@example.com","owner_invite_email":null,'
    . '"owner_role":"client_owner","event_id":"89abcdef-0123-4567-89ab-cdef01234567",'
    . '"occurred_at":"2021-01-01T00:00:00Z"}',
    'outbox bytes are compact, exact, ordered, and preserve a null invitation');

$facts = mp_managed_customer_identity_frozen_facts($payload);
$binding = ['suite_customer_id'=>$customerId] + $facts;
mci_check($facts === [
    'identity_tenant_slug'=>'approved-customer-slug',
    'weekly_report_email'=>'reports@example.com',
    'owner_invite_email'=>null,
    'owner_role'=>'client_owner',
] && mp_managed_customer_identity_binding_matches($binding, $payload),
    'version 1 freezes only the four approved onboarding facts');

$later = mp_managed_customer_identity_v2_payload(
    $customerId,
    2,
    'Example Customer Renamed',
    'inactive',
    'approved-customer-slug',
    'reports@example.com',
    null,
    '12345678-1234-4234-8234-123456789abc',
    1609459201
);
mci_check(mp_managed_customer_identity_binding_matches($binding, $later),
    'a later inactive event may change lifecycle facts while repeating onboarding facts');

$mutations = [
    ['identity_tenant_slug'=>'different-slug'],
    ['weekly_report_email'=>'different@example.com'],
    ['owner_invite_email'=>'owner@example.com'],
    ['owner_role'=>'msp_owner'],
    ['suite_customer_id'=>'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa'],
];
$allFrozenMutationsRefused = true;
foreach ($mutations as $mutation) {
    if (mp_managed_customer_identity_binding_matches(array_replace($binding, $mutation), $later)) {
        $allFrozenMutationsRefused = false;
    }
}
mci_check($allFrozenMutationsRefused,
    'slug, report address, invitation, role, and customer UUID cannot drift after version 1');

mci_check(mci_throws(
        fn() => mp_managed_customer_identity_payload_json(array_replace($payload, [
            'customer_id'=>MP_MANAGED_CUSTOMER_IDENTITY_V2_MASTER_CUSTOMER_ID,
        ])),
        InvalidArgumentException::class
    ) && mci_throws(
        fn() => mp_managed_customer_identity_canonical_payload($payload + ['extra'=>true]),
        InvalidArgumentException::class
    ),
    'storage helpers preserve the master UUID and exact-key refusals');
mci_check(mp_managed_customer_identity_queue_time('2026-08-29 00:00:00') === '2026-08-29 00:00:00'
    && mci_throws(
        fn() => mp_managed_customer_identity_queue_time('2026-02-31 00:00:00'),
        InvalidArgumentException::class
    ),
    'queue time accepts only a real whole-second MySQL UTC shape');

$librarySource = (string)file_get_contents($repoRoot . '/portal/lib/managed_customer_identity.php');
mci_check(!preg_match('/\b(?:curl_init|mail|cfg)\s*\(/', $librarySource)
    && !preg_match('/\b(?:INSERT|UPDATE|DELETE)\s+(?:INTO\s+)?(?:tenants|users|invitations|reports|invoices|billing)/i', $librarySource)
    && !str_contains($librarySource, 'safeharbor.8westit.com'),
    'transactional library has no transport, config, identity, report, billing, or Safeharbor mutation seam');

$runtimeFiles = [];
foreach ([$repoRoot . '/portal/public', $repoRoot . '/portal/cron'] as $runtimeRoot) {
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($runtimeRoot, FilesystemIterator::SKIP_DOTS)
    );
    foreach ($iterator as $entry) if ($entry->isFile() && $entry->getExtension() === 'php') {
        $runtimeFiles[] = $entry->getPathname();
    }
}
$runtimeIdentityLoaders = [];
foreach ($runtimeFiles as $runtimeFile) {
    $source = (string)file_get_contents($runtimeFile);
    if (str_contains($source, 'managed_customer_identity.php')
        || str_contains($source, 'mp_managed_customer_identity_store(')) {
        $runtimeIdentityLoaders[] = str_replace('\\', '/', substr($runtimeFile, strlen($repoRoot) + 1));
    }
}
sort($runtimeIdentityLoaders, SORT_STRING);
mci_check($runtimeIdentityLoaders === ['portal/public/clients.php']
    && str_contains(
        (string)file_get_contents($repoRoot . '/portal/public/clients.php'),
        'mp_managed_customer_identity_delete_client('
    ),
    'only the client-delete route loads the lifecycle mirror and no runtime caller uses raw storage');

$v1Source = (string)file_get_contents($repoRoot . '/portal/lib/managed_customer.php');
mci_check(!str_contains($v1Source, 'managed_customer_identity')
    && !str_contains($v1Source, 'schema_version\' => 2'),
    'existing Safeharbor v1 library bytes and behavior remain separate');

$portalPayload = mp_managed_customer_identity_v2_payload(
    $customerId, 1, 'Example Customer', 'active', 'approved-customer-slug', null, null, $eventId, 1609459200
);
mci_check($portalPayload['schema_version'] === 3 && $portalPayload['weekly_report_email'] === null
    && $portalPayload['owner_invite_email'] === null && mp_managed_customer_identity_v2_payload_valid($portalPayload),
    'explicit portal-only identity preserves null contact and invitation in version three');
$portalBinding = ['suite_customer_id'=>$customerId, ...mp_managed_customer_identity_frozen_facts($portalPayload)];
mci_check(mp_managed_customer_identity_binding_matches($portalBinding, $portalPayload)
    && !mp_managed_customer_identity_binding_matches($portalBinding, $payload),
    'portal-only binding cannot acquire the old reporting contract or a fabricated recipient');
foreach ([['schema_version'=>2], ['weekly_report_email'=>''], ['weekly_report_email'=>'reports@example.com'],
    ['owner_invite_email'=>'owner@example.com'], ['provider_tenant_slug'=>'internal'],
    ['provider_tenant_slug'=>'approved-customer-slug']] as $change) {
    mci_check(!mp_managed_customer_identity_v2_payload_valid(array_replace($portalPayload, $change)),
        'portal-only contract refuses incompatible field '.array_key_first($change));
}
$providerPortalPayload = mp_managed_customer_identity_v2_payload(
    $customerId, 1, 'Example Customer', 'active', 'm72-approved-customer', null, null, $eventId, 1609459200, 'other-provider'
);
mci_check($providerPortalPayload['schema_version'] === 3 && $providerPortalPayload['provider_tenant_slug'] === 'other-provider'
    && mp_managed_customer_identity_v2_payload_valid($providerPortalPayload)
    && mp_managed_customer_identity_v2_payload_valid(array_replace($portalPayload, ['provider_tenant_slug'=>'other-provider']))
    && !mp_managed_customer_identity_v2_payload_valid(array_replace($providerPortalPayload, ['owner_invite_email'=>'owner@example.com'])),
    'the portal-only wire is provider-neutral; admission is the current provider proof and the database guards');
$missingContact = $portalPayload; unset($missingContact['weekly_report_email']);
mci_check(!mp_managed_customer_identity_v2_payload_valid($missingContact), 'missing contact is not explicit null');
$laterPortal = $portalPayload; $laterPortal['status']='inactive'; $laterPortal['source_version']=2;
mci_check(mp_managed_customer_identity_binding_matches($portalBinding, $laterPortal),
    'later inactive lifecycle retains the exact portal-only onboarding choices');

// A60: the admitted ID wires append `admission` thirteenth (ID4 contact, ID5 portal-only). Without a
// tag the ID2/ID3 bytes are unchanged; the canonical JSON puts the tag last, as ID's receipt does.
$admittedContact = mp_managed_customer_identity_v2_payload(
    $customerId, 1, 'Example Customer', 'active', 'approved-customer-slug', ' Reports@Example.com ', null, $eventId,
    1609459200, '8west', 'created'
);
$admittedPortal = mp_managed_customer_identity_v2_payload(
    $customerId, 1, 'Example Customer', 'active', 'approved-customer-slug', null, null, $eventId, 1609459200, '8west', 'created'
);
mci_check(mp_managed_customer_identity_payload_json($admittedContact)
        === '{"schema_version":4,' . substr($json, strlen('{"schema_version":2,'), -1) . ',"admission":"created"}'
    && $admittedPortal['schema_version'] === 5
    && array_diff_key($admittedPortal, ['admission' => true, 'schema_version' => true])
        === array_diff_key($portalPayload, ['schema_version' => true])
    && mp_managed_customer_identity_frozen_facts($admittedContact) === $facts
    && mp_managed_customer_identity_binding_matches($binding, $admittedContact)
    && mp_managed_customer_identity_v2_payload_valid($admittedPortal)
    && array_keys(mp_managed_customer_identity_canonical_payload(array_reverse($admittedPortal, true)))
        === [...MP_MANAGED_CUSTOMER_IDENTITY_V2_KEYS, 'admission'],
    'ID4/ID5 append admission thirteenth and keep every ID2/ID3 fact and onboarding binding');
foreach ([['admission' => 'restored'], ['admission' => null], ['admission' => 'bogus'], ['schema_version' => 2],
    ['schema_version' => 5]] as $change) {
    mci_check(!mp_managed_customer_identity_v2_payload_valid(array_replace($admittedContact, $change)),
        'admitted ID wire refuses ' . json_encode($change));
}
$untagged = $admittedContact;
unset($untagged['admission']);
mci_check(!mp_managed_customer_identity_v2_payload_valid($untagged)
    && !mp_managed_customer_identity_v2_payload_valid(array_replace($payload, ['admission' => 'created']))
    && mci_throws(fn() => mp_managed_customer_identity_v2_payload($customerId, 2, 'Example Customer', 'active',
        'approved-customer-slug', 'reports@example.com', null, $eventId, 1609459200, '8west', 'created'), InvalidArgumentException::class),
    'an untagged ID4, a tagged ID2 and a misplaced tag are all refused');

echo "\n$passes passed, $failures failed\n";
exit($failures === 0 ? 0 : 1);
