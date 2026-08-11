<?php
/** Automated MSP provisioning contract and durable idempotency tests. CLI, hermetic. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

$tmpParent = realpath(sys_get_temp_dir());
if ($tmpParent === false) { fwrite(STDERR, "temp unavailable\n"); exit(2); }
$root = $tmpParent . DIRECTORY_SEPARATOR . 'mp-provision-' . bin2hex(random_bytes(8));
if (!mkdir($root . '/portal/lib', 0700, true) || !mkdir($root . '/portal/config', 0700, true)) {
    fwrite(STDERR, "fixture create failed\n"); exit(2);
}
register_shutdown_function(static function () use ($root, $tmpParent): void {
    $real = realpath($root);
    if ($real === false || strpos(str_replace('\\', '/', $real), str_replace('\\', '/', $tmpParent) . '/') !== 0) return;
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($real, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($it as $p) { $p->isDir() ? @rmdir($p->getPathname()) : @unlink($p->getPathname()); }
    @rmdir($real);
});

$portal = dirname(__DIR__);
foreach (['bootstrap.php', 'tenancy.php', 'tenant_provisioning.php'] as $file) {
    if (!copy($portal . '/lib/' . $file, $root . '/portal/lib/' . $file)) { fwrite(STDERR, "copy failed\n"); exit(2); }
}
file_put_contents($root . '/portal/config/config.php', "<?php return [];\n");
if (!function_exists('mb_internal_encoding')) { function mb_internal_encoding($e = null) { return true; } }
if (!function_exists('mb_strlen')) { function mb_strlen($s, $e = null) { return strlen((string)$s); } }
if (!function_exists('mb_substr')) { function mb_substr($s, $a, $b = null, $e = null) { return $b === null ? substr((string)$s, (int)$a) : substr((string)$s, (int)$a, (int)$b); } }
require $root . '/portal/lib/tenant_provisioning.php';

$pass = 0; $fail = 0; $skip = 0;
function t(string $name, bool $ok): void { global $pass, $fail; if ($ok) { $pass++; echo "ok   $name\n"; } else { $fail++; echo "FAIL $name\n"; } }
function throws(string $class, callable $fn): bool { try { $fn(); } catch (Throwable $e) { return $e instanceof $class; } return false; }

$secret = str_repeat('ab', 32);
$cfg = ['enabled' => true, 'secret' => $secret, 'replay_window' => 300];
t('channel is default-closed for missing config', mp_tenant_provisioning_config(null) === null);
t('channel rejects truthy enabled and placeholder secret', mp_tenant_provisioning_config(['enabled' => 1, 'secret' => $secret]) === null
    && mp_tenant_provisioning_config(['enabled' => true, 'secret' => 'CHANGE_ME_64_HEX']) === null);
t('channel accepts only bounded explicit config', mp_tenant_provisioning_config($cfg) !== null
    && mp_tenant_provisioning_config(array_merge($cfg, ['replay_window' => 9999])) === null);

$validRaw = json_encode(['correlation_id' => 'ewid:tenant:42:g1', 'slug' => 'north-star', 'name' => 'North Star MSP'], JSON_UNESCAPED_SLASHES);
$request = mp_tenant_provision_request((string)$validRaw);
t('exact request parses without normalization', $request === ['correlation_id' => 'ewid:tenant:42:g1', 'slug' => 'north-star', 'name' => 'North Star MSP']);
t('reserved and noncanonical slugs refuse', throws(TenantProvisionInvalid::class, fn() => mp_tenant_provision_request('{"correlation_id":"x","slug":"8west","name":"X"}'))
    && throws(TenantProvisionInvalid::class, fn() => mp_tenant_provision_request('{"correlation_id":"x","slug":"North-Star","name":"X"}')));
t('extra keys, padded names, and malformed correlations refuse',
    throws(TenantProvisionInvalid::class, fn() => mp_tenant_provision_request('{"correlation_id":"x","slug":"x","name":"X","extra":1}'))
    && throws(TenantProvisionInvalid::class, fn() => mp_tenant_provision_request('{"correlation_id":"x","slug":"x","name":" X "}'))
    && throws(TenantProvisionInvalid::class, fn() => mp_tenant_provision_request('{"correlation_id":"bad value","slug":"x","name":"X"}')));
t('request digest is exact and deterministic', mp_tenant_provision_request_hash('north-star', 'North Star MSP') === mp_tenant_provision_request_hash('north-star', 'North Star MSP')
    && mp_tenant_provision_request_hash('north-star', 'North Star MSP') !== mp_tenant_provision_request_hash('north-star', 'north star msp'));
$bounded = fopen('php://temp', 'w+b');
fwrite($bounded, str_repeat('x', MP_TENANT_PROVISION_MAX_BODY)); rewind($bounded);
t('body reader accepts exactly the cap', strlen(mp_tenant_provision_read_body($bounded)) === MP_TENANT_PROVISION_MAX_BODY);
fclose($bounded);
$oversized = fopen('php://temp', 'w+b');
fwrite($oversized, str_repeat('x', MP_TENANT_PROVISION_MAX_BODY + 5000)); rewind($oversized);
t('body reader stops at cap plus one and refuses oversize', throws(TenantProvisionInvalid::class,
    fn() => mp_tenant_provision_read_body($oversized)) && ftell($oversized) === MP_TENANT_PROVISION_MAX_BODY + 1);
fclose($oversized);

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    echo "skip sqlite driver unavailable\n"; $skip++;
} else {
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('PRAGMA foreign_keys = ON');
    $pdo->exec("CREATE TABLE service_nonces (nonce TEXT PRIMARY KEY, seen_at TEXT DEFAULT CURRENT_TIMESTAMP)");
    $pdo->exec("CREATE TABLE tenants (id INTEGER PRIMARY KEY AUTOINCREMENT, slug TEXT NOT NULL UNIQUE, name TEXT NOT NULL, status TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE tenant_provision_requests (correlation_id TEXT PRIMARY KEY, request_hash TEXT NOT NULL, tenant_id INTEGER NOT NULL UNIQUE, slug TEXT NOT NULL UNIQUE, name TEXT NOT NULL, created_at TEXT DEFAULT CURRENT_TIMESTAMP, FOREIGN KEY (tenant_id) REFERENCES tenants(id))");
    $pdo->exec("CREATE TABLE audit_log (tenant_id INTEGER, action TEXT, detail TEXT)");

    $now = 1786320000;
    $nonce = '12345678-1234-4123-8123-123456789abc';
    $server = [
        'REQUEST_METHOD' => 'POST', 'REQUEST_URI' => MP_TENANT_PROVISION_PATH,
        'HTTP_X_MILEPOST_PROVISIONING' => $secret, 'HTTP_X_MILEPOST_TIMESTAMP' => (string)$now,
        'HTTP_X_MILEPOST_NONCE' => $nonce,
    ];
    $base = "POST\n" . MP_TENANT_PROVISION_PATH . "\n$now\n$nonce\n" . hash('sha256', (string)$validRaw);
    $server['HTTP_X_MILEPOST_SIGN'] = hash_hmac('sha256', $base, $secret);
    t('dedicated HMAC request authenticates and consumes nonce', mp_tenant_provision_authenticate($pdo, $server, (string)$validRaw, $now, $cfg));
    t('nonce replay refuses', !mp_tenant_provision_authenticate($pdo, $server, (string)$validRaw, $now, $cfg));
    $fresh = $server; $fresh['HTTP_X_MILEPOST_NONCE'] = '22345678-1234-4123-8123-123456789abc';
    $freshBase = "POST\n" . MP_TENANT_PROVISION_PATH . "\n$now\n" . $fresh['HTTP_X_MILEPOST_NONCE'] . "\n" . hash('sha256', (string)$validRaw);
    $fresh['HTTP_X_MILEPOST_SIGN'] = hash_hmac('sha256', $freshBase, $secret);
    $bad = $fresh; $bad['REQUEST_URI'] = MP_TENANT_PROVISION_PATH . '?x=1';
    t('wrong path, stale timestamp, and wrong dedicated secret refuse',
        !mp_tenant_provision_authenticate($pdo, $bad, (string)$validRaw, $now, $cfg)
        && !mp_tenant_provision_authenticate($pdo, $fresh, (string)$validRaw, $now + 301, $cfg)
        && !mp_tenant_provision_authenticate($pdo, $fresh, (string)$validRaw, $now, ['enabled' => true, 'secret' => str_repeat('cd', 32), 'replay_window' => 300]));

    $audit = static function (int $tenantId, PDO $tx, string $correlation, string $slug): void {
        $st = $tx->prepare("INSERT INTO audit_log (tenant_id, action, detail) VALUES (?, 'tenant_create', ?)");
        $st->execute([$tenantId, 'source=provisioning correlation=' . $correlation . ' slug=' . $slug]);
    };
    $created = mp_tenant_provision($pdo, $request['correlation_id'], $request['slug'], $request['name'], $audit);
    t('first request creates active tenant', $created['outcome'] === 'created' && $created['status'] === 'active');
    t('tenant, receipt, and permanent audit marker commit together',
        (int)$pdo->query('SELECT COUNT(*) FROM tenants')->fetchColumn() === 1
        && (int)$pdo->query('SELECT COUNT(*) FROM tenant_provision_requests')->fetchColumn() === 1
        && (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE action='tenant_create'")->fetchColumn() === 1);
    $retry = mp_tenant_provision($pdo, $request['correlation_id'], $request['slug'], $request['name'], $audit);
    t('exact retry is idempotent and adds no rows or audit', $retry['outcome'] === 'existing'
        && (int)$pdo->query('SELECT COUNT(*) FROM tenants')->fetchColumn() === 1
        && (int)$pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn() === 1);
    t('correlation reuse with changed payload conflicts', throws(TenantProvisionConflict::class,
        fn() => mp_tenant_provision($pdo, $request['correlation_id'], 'other-slug', 'Other MSP', $audit)));
    t('new correlation cannot claim existing slug', throws(TenantProvisionConflict::class,
        fn() => mp_tenant_provision($pdo, 'ewid:tenant:42:g2', $request['slug'], $request['name'], $audit)));
    $pdo->exec("UPDATE tenants SET name='Human Rename' WHERE slug='north-star'");
    $renamedRetry = mp_tenant_provision($pdo, $request['correlation_id'], $request['slug'], $request['name'], $audit);
    t('mutable live name does not break exact frozen retry', $renamedRetry['outcome'] === 'existing'
        && $renamedRetry['name'] === 'North Star MSP');
    $pdo->exec("UPDATE tenants SET status='suspended' WHERE slug='north-star'");
    t('provision retry never reactivates a suspended tenant', throws(TenantProvisionConflict::class,
        fn() => mp_tenant_provision($pdo, $request['correlation_id'], $request['slug'], $request['name'], $audit)));

    $beforeTenants = (int)$pdo->query('SELECT COUNT(*) FROM tenants')->fetchColumn();
    $beforeReceipts = (int)$pdo->query('SELECT COUNT(*) FROM tenant_provision_requests')->fetchColumn();
    t('audit failure rolls back tenant and receipt atomically', throws(RuntimeException::class, fn() => mp_tenant_provision(
        $pdo, 'ewid:tenant:99:g1', 'rollback-msp', 'Rollback MSP',
        static function (): void { throw new RuntimeException('audit failed'); }
    )) && (int)$pdo->query('SELECT COUNT(*) FROM tenants')->fetchColumn() === $beforeTenants
       && (int)$pdo->query('SELECT COUNT(*) FROM tenant_provision_requests')->fetchColumn() === $beforeReceipts);
}

echo "\nPASS=$pass FAIL=$fail SKIP=$skip\n";
exit($fail === 0 ? 0 : 1);
