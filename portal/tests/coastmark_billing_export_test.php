<?php
/** Hermetic auth/contract and disposable SQLite ownership tests; never opens a configured database. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once dirname(__DIR__) . '/lib/coastmark_billing_export.php';

// Exercise the real tenancy predicate seam with an empty private config, never the checkout's config.
$fixtureParent = realpath(sys_get_temp_dir());
if ($fixtureParent === false) exit(2);
$fixture = $fixtureParent . DIRECTORY_SEPARATOR . 'mp-coastmark-test-' . bin2hex(random_bytes(8));
mkdir($fixture, 0700);
mkdir($fixture . '/lib', 0700);
mkdir($fixture . '/config', 0700);
foreach (['bootstrap.php', 'tenancy.php'] as $file) {
    copy(dirname(__DIR__) . '/lib/' . $file, $fixture . '/lib/' . $file);
}
file_put_contents($fixture . '/config/config.php', "<?php return ['tenancy'=>['mode'=>'pool']];\n");
register_shutdown_function(static function () use ($fixture, $fixtureParent): void {
    $resolved = realpath($fixture);
    if ($resolved === false || dirname($resolved) !== $fixtureParent
        || !str_starts_with(basename($resolved), 'mp-coastmark-test-')) return;
    foreach (['lib/bootstrap.php', 'lib/tenancy.php', 'config/config.php'] as $file) unlink($resolved . '/' . $file);
    rmdir($resolved . '/lib'); rmdir($resolved . '/config'); rmdir($resolved);
});
require_once $fixture . '/lib/tenancy.php';

$passed = 0; $failed = 0;
function t(string $name, bool $ok): void {
    global $passed, $failed;
    if ($ok) { $passed++; } else { $failed++; }
    echo ($ok ? 'ok ' : 'FAIL ') . $name . PHP_EOL;
}
function refuses(string $type, callable $fn): bool {
    try { $fn(); } catch (Throwable $e) { return $e instanceof $type; }
    return false;
}
$secret = str_repeat('ab', 32);
$config = ['enabled' => true, 'secret' => $secret, 'tenant_id' => 7, 'suite_tenant_id' => 7007, 'replay_window' => 300];
$customer = '11111111-aaaa-4111-8111-111111111111';
$other = '22222222-bbbb-4222-8222-222222222222';
$empty = '33333333-cccc-4333-8333-333333333333';
$reserved = '44444444-dddd-4444-8444-444444444444';
$body = json_encode(['schema_version' => 1, 'customer_id' => $customer], JSON_THROW_ON_ERROR);
t('valid dedicated configuration opens', mp_coastmark_billing_config($config) !== null);
foreach ([null, [], array_merge($config, ['enabled' => 1]), array_merge($config, ['secret' => str_repeat('0', 64)]),
    array_merge($config, ['secret' => 'CHANGE_ME_64_HEX']), array_merge($config, ['tenant_id' => '7']),
    array_merge($config, ['suite_tenant_id' => 0]), array_merge($config, ['replay_window' => 901]),
    array_merge($config, ['replay_window' => 29])] as $i => $bad) {
    t('unsafe configuration refuses ' . $i, mp_coastmark_billing_config($bad) === null);
}
t('exact request accepted', mp_coastmark_billing_request($body) === ['schema_version' => 1, 'customer_id' => $customer]);
foreach (['', 'null', '[]', '{', str_repeat('x', 1025),
    json_encode(['schema_version' => '1', 'customer_id' => $customer]),
    json_encode(['schema_version' => 1, 'customer_id' => strtoupper($customer)]),
    json_encode(['schema_version' => 1, 'customer_id' => 4]),
    json_encode(['schema_version' => 1, 'customer_id' => $customer, 'tenant_id' => 9]),
    json_encode(['schema_version' => 1, 'customer_id' => $customer, 'suite_tenant_id' => 9]),
    json_encode(['schema_version' => 1, 'customer_id' => $customer, 'period_start' => '2026-08-01'])] as $i => $bad) {
    t('invalid or caller-scoped request refuses ' . $i, refuses(CoastmarkBillingInvalid::class,
        fn() => mp_coastmark_billing_request($bad)));
}
$stream = fopen('php://memory', 'r+'); fwrite($stream, str_repeat('x', 1025)); rewind($stream);
t('oversized streamed body refuses', refuses(CoastmarkBillingInvalid::class, fn() => mp_coastmark_billing_read_body($stream)));
fclose($stream);

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    fwrite(STDERR, "Required disposable SQLite driver unavailable\n"); exit(2);
}
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('CREATE TABLE service_nonces (nonce TEXT PRIMARY KEY, seen_at TEXT DEFAULT CURRENT_TIMESTAMP)');
$nonce = static fn(int $i): string => 'aaaaaaaa-bbbb-4ccc-8ddd-' . str_pad((string)$i, 12, '0', STR_PAD_LEFT);
$headers = static function (string $key, string $payload, string $n, int $ts, string $path = MP_COASTMARK_BILLING_PATH): array {
    $base = "POST\n" . $path . "\n" . $ts . "\n" . $n . "\n" . hash('sha256', $payload);
    return ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => $path, 'HTTP_X_MILEPOST_COASTMARK' => $key,
        'HTTP_X_MILEPOST_TIMESTAMP' => (string)$ts, 'HTTP_X_MILEPOST_NONCE' => $n,
        'HTTP_X_MILEPOST_SIGN' => hash_hmac('sha256', $base, $key)];
};
$now = 1800000000;
$valid = $headers($secret, $body, $nonce(1), $now);
t('own signed request authenticates', mp_coastmark_billing_authenticate($pdo, $valid, $body, $now, $config));
t('identical replay refuses', !mp_coastmark_billing_authenticate($pdo, $valid, $body, $now, $config));
$attempt = 1;
foreach ([
    $headers(str_repeat('cd', 32), $body, $nonce(2), $now),
    $headers($secret, $body, $nonce(3), $now - 301),
    $headers($secret, $body, $nonce(4), $now + 301),
    $headers($secret, $body, $nonce(5), $now, MP_COASTMARK_BILLING_PATH . '?customer_id=' . $other),
    $headers($secret, $body, $nonce(6), $now, '/api/svc/logbook_export.php'),
    array_merge($headers($secret, $body, $nonce(7), $now), ['REQUEST_METHOD' => 'GET']),
    array_merge($headers($secret, $body, $nonce(8), $now), ['HTTP_X_MILEPOST_COASTMARK' => null]),
    array_merge($headers($secret, $body, $nonce(9), $now), ['HTTP_X_MILEPOST_NONCE' => 'not-a-nonce']),
] as $bad) {
    t('auth boundary refuses ' . $attempt++, !mp_coastmark_billing_authenticate($pdo, $bad, $body, $now, $config));
}
t('changed body refuses', !mp_coastmark_billing_authenticate($pdo,
    $headers($secret, $body, $nonce(10), $now), str_replace($customer, $other, $body), $now, $config));
t('refused signatures do not consume nonces', (int)$pdo->query('SELECT COUNT(*) FROM service_nonces')->fetchColumn() === 1);
t('fresh nonce permits retry', mp_coastmark_billing_authenticate($pdo, $headers($secret, $body, $nonce(11), $now), $body, $now, $config));
t('disabled gate rejects even valid authentication', !mp_coastmark_billing_authenticate($pdo,
    $headers($secret, $body, $nonce(12), $now), $body, $now, array_merge($config, ['enabled' => false])));

$pdo->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY, slug TEXT, status TEXT)');
$pdo->exec('CREATE TABLE clients (id INTEGER PRIMARY KEY, tenant_id INTEGER, name TEXT, suite_customer_id TEXT)');
$pdo->exec('CREATE TABLE agents (id INTEGER PRIMARY KEY, tenant_id INTEGER, client_id INTEGER,
    is_archived INTEGER, last_seen_at TEXT, os_name TEXT, reclaimed_at TEXT)');
$pdo->exec("INSERT INTO tenants VALUES (1,'8west','active'),(7,'alpha','active'),(8,'beta','active')");
$insert = $pdo->prepare('INSERT INTO clients VALUES (?,?,?,?)');
$insert->execute([71, 7, 'Alpha Customer', $customer]);
$insert->execute([72, 7, 'Empty Customer', $empty]);
$insert->execute([81, 8, 'Beta Customer', $other]);
$insert->execute([11, 1, '8 West Reclaimed Devices', $reserved]);
$insert->execute([73, 7, 'Unadopted legacy client', null]);
$pdo->exec("INSERT INTO agents VALUES
    (1,7,71,0,CURRENT_TIMESTAMP,'Windows',NULL),
    (2,7,71,0,'2020-01-01 00:00:00','macOS',NULL),
    (3,7,71,0,NULL,'Linux','2026-01-01 00:00:00'),
    (4,7,71,1,CURRENT_TIMESTAMP,'Windows',NULL),
    (5,8,71,0,CURRENT_TIMESTAMP,'Windows',NULL),
    (6,8,81,0,CURRENT_TIMESTAMP,'Windows',NULL),
    (7,7,NULL,0,CURRENT_TIMESTAMP,'Windows',NULL),
    (8,1,11,0,CURRENT_TIMESTAMP,'Windows','2026-01-01 00:00:00')");
$snapshot = mp_coastmark_billing_fetch($pdo, 7, $customer);
t('count includes offline all-platform and deliberately restored agents only', (int)$snapshot['device_count'] === 3);
t('cross-tenant agent pointing at owned client is excluded', (int)$snapshot['device_count'] !== 4);
t('active empty customer produces real zero', (int)mp_coastmark_billing_fetch($pdo, 7, $empty)['device_count'] === 0);
t('cross-tenant customer is invisible', refuses(CoastmarkBillingNotFound::class, fn() => mp_coastmark_billing_fetch($pdo, 7, $other)));
t('unknown customer is not zero', refuses(CoastmarkBillingNotFound::class, fn() => mp_coastmark_billing_fetch($pdo, 7, $nonce(999))));
t('legacy numeric client identity refuses', refuses(CoastmarkBillingInvalid::class, fn() => mp_coastmark_billing_fetch($pdo, 7, '73')));
t('reserved reclaim holdings are not billable', refuses(CoastmarkBillingNotFound::class, fn() => mp_coastmark_billing_fetch($pdo, 1, $reserved)));
$pdo->exec("UPDATE tenants SET status='suspended' WHERE id=7");
t('suspended tenant fails closed', refuses(CoastmarkBillingNotFound::class, fn() => mp_coastmark_billing_fetch($pdo, 7, $customer)));
$pdo->exec("UPDATE tenants SET status='active' WHERE id=7");
$pdo->exec('UPDATE agents SET is_archived=1 WHERE id=1');
t('archiving removes device on next snapshot', (int)mp_coastmark_billing_fetch($pdo, 7, $customer)['device_count'] === 2);
$pdo->exec('DELETE FROM clients WHERE id=72');
t('deleted customer is not an empty customer', refuses(CoastmarkBillingNotFound::class, fn() => mp_coastmark_billing_fetch($pdo, 7, $empty)));
$insert->execute([74, 7, 'Duplicate corrupt identity', $customer]);
t('duplicate customer identity is unavailable', refuses(CoastmarkBillingUnavailable::class, fn() => mp_coastmark_billing_fetch($pdo, 7, $customer)));
$pdo->exec('DELETE FROM clients WHERE id=74');

$response = mp_coastmark_billing_response($snapshot, 7007);
t('response echoes permanent suite scope and canonical customer', $response['suite_tenant_id'] === 7007 && $response['customer_id'] === $customer);
t('response uses exact basis and integer count', $response['count_basis'] === MP_COASTMARK_BILLING_BASIS && $response['device_count'] === 3);
t('observation is strict whole-second UTC', preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $response['observed_at']) === 1);
t('response exposes only the eight contract fields', array_keys($response) ===
    ['ok','schema_version','suite_tenant_id','tenant_slug','customer_id','observed_at','count_basis','device_count']);
foreach ([null, -1, '1.5', 1.5, true, '00', '999999999999999999999'] as $bad) {
    t('invalid counts never become zero', refuses(CoastmarkBillingUnavailable::class,
        fn() => mp_coastmark_billing_response(array_merge($snapshot, ['device_count' => $bad]), 7007)));
}
t('impossible date refuses', refuses(CoastmarkBillingUnavailable::class,
    fn() => mp_coastmark_billing_response(array_merge($snapshot, ['observed_at' => '2026-02-30 00:00:00']), 7007)));
t('missing stable tenant refuses', refuses(CoastmarkBillingUnavailable::class, fn() => mp_coastmark_billing_response($snapshot, 0)));
$pdo->exec('CREATE TABLE audit_log (tenant_id INTEGER, user_id INTEGER, agent_id INTEGER, action TEXT, detail TEXT, ip TEXT)');
mp_coastmark_billing_audit($pdo, 7, $response, '127.0.0.1');
t('receipt is explicitly tenant attributed', (int)$pdo->query('SELECT tenant_id FROM audit_log')->fetchColumn() === 7);
$legacyAudit = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$legacyAudit->exec('CREATE TABLE audit_log (user_id INTEGER, agent_id INTEGER, action TEXT, detail TEXT, ip TEXT)');
t('missing audit tenant column refuses instead of legacy fallback', refuses(RuntimeException::class,
    fn() => mp_coastmark_billing_audit($legacyAudit, 7, $response, '127.0.0.1')));
t('unattributed legacy audit row was not written', (int)$legacyAudit->query('SELECT COUNT(*) FROM audit_log')->fetchColumn() === 0);
$brokenMetadata = new class('sqlite::memory:') extends PDO {
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
        throw new PDOException('fixture metadata unavailable');
    }
};
$brokenMetadata->exec('CREATE TABLE audit_log (tenant_id INTEGER, user_id INTEGER, agent_id INTEGER, action TEXT, detail TEXT, ip TEXT)');
t('audit metadata outage refuses instead of legacy fallback', refuses(RuntimeException::class,
    fn() => mp_coastmark_billing_audit($brokenMetadata, 7, $response, '127.0.0.1')));
$pdo->exec('DROP TABLE agents');
t('count database failure is never zero', refuses(PDOException::class, fn() => mp_coastmark_billing_fetch($pdo, 7, $customer)));
$pdo->exec('DROP TABLE service_nonces');
t('nonce infrastructure failure is unavailable', refuses(CoastmarkBillingUnavailable::class,
    fn() => mp_coastmark_billing_authenticate($pdo, $headers($secret, $body, $nonce(13), $now), $body, $now, $config)));
echo "$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
