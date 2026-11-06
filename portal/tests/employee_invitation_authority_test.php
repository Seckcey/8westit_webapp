<?php
/** Signed ID wire and exact authority, with an optional disposable MySQL lock proof. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

function eia_check(bool $condition, string $message): void
{
    if (!$condition) throw new RuntimeException('FAIL ' . $message);
    echo 'PASS ', $message, "\n";
}

function eia_status(callable $run): int
{
    try { $run(); return 200; }
    catch (MpEmployeeInvitationAuthorityRefused $error) { return $error->status; }
    catch (PDOException|TenantLifecycleInvalid $error) { return 503; }
}

/** Exercise the installed route in a disposable document root behind a simulated TLS proxy. */
function eia_http_test(string $root, array $dbConfig, array $config, string $body, callable $sign, string $key): void
{
    mkdir($root . '/public/api/svc', 0700, true);
    if (!copy(__DIR__ . '/../public' . MP_EIA_PATH, $root . '/public' . MP_EIA_PATH)) {
        throw new RuntimeException('Endpoint fixture copy failed');
    }
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    if ($socket === false) throw new RuntimeException('Fixture port selection failed');
    $address = stream_socket_get_name($socket, false);
    fclose($socket);
    $server = proc_open([PHP_BINARY, '-S', $address, '-t', $root . '/public'],
        [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($server)) throw new RuntimeException('Endpoint fixture server failed');
    fclose($pipes[0]);
    stream_set_blocking($pipes[2], false);
    try {
        $ready = false;
        for ($attempt = 0; $attempt < 40; $attempt++) {
            $probe = @stream_socket_client('tcp://' . $address, timeout: 0.1);
            if (is_resource($probe)) { fclose($probe); $ready = true; break; }
            if (!proc_get_status($server)['running']) break;
            usleep(50000);
        }
        if (!$ready) throw new RuntimeException('Endpoint fixture did not listen');
        $call = static function (string $raw, array $auth, bool $https = true) use ($address): array {
            $headers = ['Content-Type: application/json', 'Connection: close',
                'X-8W-Timestamp: ' . $auth['HTTP_X_8W_TIMESTAMP'], 'X-8W-Nonce: ' . $auth['HTTP_X_8W_NONCE'],
                'X-8W-Signature: ' . $auth['HTTP_X_8W_SIGNATURE']];
            if ($https) $headers[] = 'X-Forwarded-Proto: https';
            $response = file_get_contents('http://' . $address . MP_EIA_PATH, false, stream_context_create(['http' => [
                'method' => 'POST', 'header' => $headers, 'content' => $raw,
                'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 3,
            ]]));
            $status = (int)explode(' ', $http_response_header[0] ?? '')[1];
            $headers = strtolower(implode("\n", $http_response_header));
            eia_check(str_contains($headers, 'content-type: application/json') && str_contains($headers, 'cache-control: no-store, private'),
                'HTTP ' . $status . ' is JSON and private no-store');
            return [$status, json_decode($response, true, 8, JSON_THROW_ON_ERROR)];
        };
        $headers = $sign($body, null, time());
        eia_check($call($body, $headers) === [503, ['ok' => false]], 'actual route without dedicated config is unavailable before DB');
        $writeConfig = static function (array $activation) use ($root, $dbConfig): void {
            file_put_contents($root . '/config/config.php', '<?php return ' . var_export($GLOBALS['CONFIG'] + [
                'db' => $dbConfig, 'employee_invitation_authority' => $activation,
            ], true) . ';');
        };
        $writeConfig(['enabled' => false] + $config);
        eia_check($call($body, $headers) === [503, ['ok' => false]], 'actual route remains unavailable with a disabled dedicated key');
        $writeConfig($config);
        eia_check($call($body, $headers, false) === [400, ['ok' => false]], 'actual route refuses plaintext without a redirect');
        [$status, $proof] = $call($body, $headers);
        $digest = hash('sha256', $body);
        $expected = hash_hmac('sha256', "id-employee-invitation-authority-v1\nALLOW\n{$headers['HTTP_X_8W_NONCE']}\n$digest\n{$proof['checked_at']}\n1", $key);
        eia_check($status === 200 && array_keys($proof) === ['ok', 'checked_at', 'lifecycle_epoch', 'signature']
            && $proof['ok'] === true && $proof['lifecycle_epoch'] === 1 && abs(time() - $proof['checked_at']) <= 15
            && hash_equals($expected, $proof['signature']), 'actual route returns only a fresh bound signature and epoch');
        eia_check($call($body, $headers) === [401, ['ok' => false]], 'actual route refuses replay');
        $wrongSubject = str_replace('t12u7', 't12u8', $body);
        eia_check($call($wrongSubject, $sign($wrongSubject, null, time())) === [403, ['ok' => false]], 'actual route returns generic refusal for another subject');
    } finally {
        proc_terminate($server);
        fclose($pipes[1]); fclose($pipes[2]);
        proc_close($server);
    }
}

$root = sys_get_temp_dir() . '/mp-employee-invite-' . bin2hex(random_bytes(8));
$files = ['bootstrap.php', 'tenancy.php', 'managed_customer.php', 'managed_customer_identity.php',
    'managed_customer_identity_v2.php', 'suite_managed_provider.php', 'suite_customer_metadata.php',
    'suite_revocation.php', 'private_file_cache.php', 'employee_invitation_authority.php'];
mkdir($root . '/lib', 0700, true);
mkdir($root . '/config', 0700);
register_shutdown_function(static function () use ($root, $files): void {
    foreach ($files as $file) @unlink($root . '/lib/' . $file);
    @unlink($root . '/public/api/svc/employee_invitation_authority.php');
    @rmdir($root . '/public/api/svc'); @rmdir($root . '/public/api'); @rmdir($root . '/public');
    @unlink($root . '/config/config.php');
    @rmdir($root . '/config'); @rmdir($root . '/lib'); @rmdir($root);
});
foreach ($files as $file) {
    if (!copy(__DIR__ . '/../lib/' . $file, $root . '/lib/' . $file)) throw new RuntimeException('Fixture copy failed');
}
file_put_contents($root . '/config/config.php', "<?php return ['tenancy'=>['mode'=>'pool'], 'coastmark_billing_export'=>['tenant_id'=>1,'suite_tenant_id'=>12]];");
require $root . '/lib/employee_invitation_authority.php';

$config = ['enabled' => true, 'hmac_secret' => str_repeat('01', 32)];
$key = mp_eia_key($config);
foreach ([null, [], ['enabled' => 1] + $config, ['enabled' => false] + $config,
    ['hmac_secret' => ''] + $config, ['hmac_secret' => str_repeat('0', 64)] + $config,
    ['hmac_secret' => str_repeat('AF', 32)] + $config] as $disabled) {
    eia_check(eia_status(fn() => mp_eia_key($disabled)) === 503, 'disabled or invalid dedicated config');
}

$facts = ['contract' => 'id-employee-invitation-authority-v1', 'subject' => 't12u7', 'session_version' => '4.2',
    'provider_suite_tenant_id' => 12, 'customer_id' => '00000000-0000-4000-8000-000000000001',
    'identity_tenant_slug' => 'fixture-client', 'access_reference' => '1234567890abcdef1234567890abcdef',
    'access_generation' => 5];
$body = json_encode($facts, JSON_THROW_ON_ERROR);
$now = 1793910000;
$server = ['REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/api/svc/employee_invitation_authority.php',
    'HTTPS' => 'on', 'CONTENT_TYPE' => 'application/json', 'HTTP_X_8W_TIMESTAMP' => (string)$now,
    'HTTP_X_8W_NONCE' => str_repeat('a', 32),
    'HTTP_X_8W_SIGNATURE' => '78c9a12b70cb30bcf6cb60cc1ff896a96abdd85e9fb6f863ad5c3dc91aef26b8'];
// Fixed cross-language vector produced independently with Python's hashlib/hmac.
$digest = '20b07a099062911bde04fad0bcd013dc78911b943c207310ec25de1c014353a0';
eia_check(mp_eia_request($key, $body, $server, $now) === [$facts, str_repeat('a', 32), $digest], 'independent request HMAC vector');
eia_check(hash_hmac('sha256', "id-employee-invitation-authority-v1\nALLOW\n{$server['HTTP_X_8W_NONCE']}\n$digest\n$now\n4", $key)
    === 'e04d2f8390fc78860b4c694538979d57dc6c198167874130b97fa5ef7f5f5ba3', 'independent positive reply HMAC vector');
$idBody = '{"contract":"id-employee-invitation-authority-v1","subject":"t17u42","session_version":"4.8","provider_suite_tenant_id":17,"customer_id":"12345678-1234-4567-8123-123456789012","identity_tenant_slug":"example-client","access_reference":"1234567890abcdef1234567890abcdef","access_generation":9}';
$idServer = ['HTTP_X_8W_TIMESTAMP' => '1793909000', 'HTTP_X_8W_NONCE' => '00112233445566778899aabbccddeeff',
    'HTTP_X_8W_SIGNATURE' => 'c3734d94cb469ef134391d135163b6cb265951528a98fe5afe6d3164495b67df'] + $server;
$idKey = mp_eia_key(['hmac_secret' => str_repeat('ab', 32)] + $config);
[$idFacts, $idNonce, $idDigest] = mp_eia_request($idKey, $idBody, $idServer, 1793909000);
eia_check($idFacts['subject'] === 't17u42' && $idDigest === '64431313b9fa1737038819234debd9105176fc8e1ae4e2f3f3c59ca8d3163a27'
    && hash_hmac('sha256', "id-employee-invitation-authority-v1\nALLOW\n$idNonce\n$idDigest\n1793909001\n3", $idKey)
    === '355b853334e34db202a6d269a7111e9dbbd2194d523c530904cfd4c1141c709e', 'ID shared request and positive reply fixture');

$sign = static function (string $raw, ?string $nonce = null, ?int $timestamp = null) use ($server, $key): array {
    $headers = $server;
    $headers['HTTP_X_8W_NONCE'] = $nonce ?? bin2hex(random_bytes(16));
    $headers['HTTP_X_8W_TIMESTAMP'] = (string)($timestamp ?? $headers['HTTP_X_8W_TIMESTAMP']);
    $headers['HTTP_X_8W_SIGNATURE'] = hash_hmac('sha256', implode("\n", ['id-employee-invitation-authority-v1', 'POST',
        '/api/svc/employee_invitation_authority.php', $headers['HTTP_X_8W_TIMESTAMP'], $headers['HTTP_X_8W_NONCE'], hash('sha256', $raw)]), $key);
    return $headers;
};
$singleAlias = str_replace('"subject":', '"\u0073ubject":', $body);
[$aliasFacts, , $aliasDigest] = mp_eia_request($key, $singleAlias, $sign($singleAlias), $now);
eia_check($aliasFacts === $facts && $aliasDigest === hash('sha256', $singleAlias), 'single escaped name parses and binds its exact signed bytes');
foreach (['{"subject":"t12u7",' . substr($body, 1), '{"\u0073ubject":"t12u7",' . substr($body, 1),
    substr($body, 0, -1) . ',"role":"tech"}', '[1]', '{',
    json_encode(array_replace($facts, ['subject' => 't12u4294967296'])),
    json_encode(array_replace($facts, ['session_version' => '4.18446744073709551616'])),
    json_encode(array_replace($facts, ['provider_suite_tenant_id' => '12'])),
    json_encode(array_replace($facts, ['access_generation' => 2147483648])),
    json_encode(array_replace($facts, ['access_generation' => '5']))] as $badBody) {
    eia_check(eia_status(fn() => mp_eia_request($key, $badBody, $sign($badBody), $now)) === 400, 'malformed, duplicate or out-of-range signed body');
}
foreach ([['REQUEST_METHOD', 'GET', 405], ['REQUEST_URI', MP_EIA_PATH . '?customer=1', 400],
    ['HTTPS', 'off', 400], ['CONTENT_TYPE', 'text/plain', 415], ['HTTP_X_8W_NONCE', str_repeat('A', 32), 401],
    ['HTTP_X_8W_NONCE', str_repeat('a', 32) . ', ' . str_repeat('a', 32), 401],
    ['HTTP_X_8W_SIGNATURE', str_repeat('b', 64), 401], ['HTTP_X_8W_TIMESTAMP', (string)($now - 61), 401]] as [$field, $value, $expected]) {
    eia_check(eia_status(fn() => mp_eia_request($key, $body, [$field => $value] + $server, $now)) === $expected, 'invalid ' . $field);
}
eia_check(eia_status(fn() => mp_eia_request($key, $body . ' ', $server, $now)) === 401, 'request MAC binds exact body bytes');
eia_check(eia_status(fn() => mp_eia_request($key, str_repeat('x', MP_EIA_MAX_BODY + 1), $server, $now)) === 413, 'request size cap');
eia_check(eia_status(fn() => mp_eia_request($key, $body, $server, $now + 61)) === 401, 'valid MAC with stale timestamp fails');
eia_check(eia_status(fn() => mp_eia_request(str_repeat('b', 32), $body, $server, $now)) === 401, 'another service key cannot sign');

$mysql = getenv('MP_EIA_MYSQL') === 'YES';
$options = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC];
if ($mysql) {
    $host = (string)getenv('MILEPOST_TEST_DB_HOST');
    $port = (int)(getenv('MILEPOST_TEST_DB_PORT') ?: 3306);
    $user = (string)getenv('MILEPOST_TEST_DB_USER');
    $password = (string)getenv('MILEPOST_TEST_DB_PASS');
    $base = (string)getenv('MILEPOST_TEST_DB_NAME');
    if ($host === '' || $user === '' || getenv('MILEPOST_TEST_DB_ALLOW_DROP') !== 'YES'
        || preg_match('/\A[a-zA-Z0-9_]*test[a-zA-Z0-9_]*\z/i', $base) !== 1 || strlen($base) > 35) {
        throw new RuntimeException('Explicit disposable MySQL test database environment required');
    }
    $schema = $base . '_eia_' . bin2hex(random_bytes(6));
    $dsn = "mysql:host=$host;port=$port;charset=utf8mb4";
    $options[PDO::ATTR_EMULATE_PREPARES] = false;
    $admin = new PDO($dsn, $user, $password, $options);
    $admin->exec("CREATE DATABASE `$schema` CHARACTER SET utf8mb4 COLLATE utf8mb4_bin");
    register_shutdown_function(static function () use ($admin, $schema): void { $admin->exec("DROP DATABASE `$schema`"); });
    $pdo = new PDO($dsn . ';dbname=' . $schema, $user, $password, $options);
    $writer = new PDO($dsn . ';dbname=' . $schema, $user, $password, $options);
    $pdo->exec('SET SESSION innodb_lock_wait_timeout=1');
} else {
    $pdo = new PDO('sqlite::memory:', null, null, $options);
}

$outbox = 'tenant_id INTEGER NOT NULL,suite_customer_id CHAR(36) NOT NULL,event_id CHAR(36) NOT NULL,
    source_version INTEGER NOT NULL,status VARCHAR(8) NOT NULL,payload_json TEXT NOT NULL,admission VARCHAR(8) NULL,
    delivered_at DATETIME NULL,dead_lettered_at DATETIME NULL, PRIMARY KEY(tenant_id,suite_customer_id,source_version)';
foreach (['CREATE TABLE tenants (id INTEGER PRIMARY KEY,slug VARCHAR(63),status VARCHAR(16))',
    'CREATE TABLE clients (id INTEGER PRIMARY KEY,tenant_id INTEGER,name VARCHAR(128),suite_customer_id CHAR(36),suite_customer_version INTEGER)',
    'CREATE TABLE managed_customer_identity_bindings (tenant_id INTEGER,suite_customer_id CHAR(36),identity_tenant_slug VARCHAR(63),
        weekly_report_email VARCHAR(128),owner_invite_email VARCHAR(128),owner_role VARCHAR(32),created_at DATETIME,
        PRIMARY KEY(tenant_id,suite_customer_id))',
    "CREATE TABLE managed_customer_outbox ($outbox)", "CREATE TABLE managed_customer_identity_outbox ($outbox)",
    'CREATE TABLE customer_subject_access (reference CHAR(32) PRIMARY KEY,tenant_id INTEGER,client_id INTEGER,customer_id CHAR(36),
        issuer_subject VARCHAR(128),identity_tenant_slug VARCHAR(63),identity_role VARCHAR(32),customer_role VARCHAR(32),generation INTEGER,status VARCHAR(8))',
    'CREATE TABLE service_nonces (nonce VARCHAR(36) PRIMARY KEY,seen_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP)'] as $sql) {
    $pdo->exec($sql . ($mysql ? ' ENGINE=InnoDB' : ''));
}
$customerId = $facts['customer_id'];
$slug = $facts['identity_tenant_slug'];
$reference = $facts['access_reference'];
$pdo->exec("INSERT INTO tenants VALUES(1,'8west','active'),(2,'outside-msp','active')");
$pdo->prepare("INSERT INTO clients VALUES(101,1,'Fixture',?,1),(201,2,'Other',?,1)")->execute([$customerId, $customerId]);
$pdo->prepare("INSERT INTO managed_customer_identity_bindings VALUES(1,?,?,'reports@example.invalid',NULL,'client_owner',CURRENT_TIMESTAMP)")->execute([$customerId, $slug]);
$pdo->prepare("INSERT INTO customer_subject_access VALUES(?,1,101,?,'t12u7','8west','tech','client_admin',5,'active')")->execute([$reference, $customerId]);

$addEvent = static function (int $version, string $name, string $status, bool $delivered, ?string $admission = null) use ($pdo, $customerId, $slug): void {
    $event = mp_managed_customer_payload('8west', $customerId, $version, $name, $status,
        sprintf('00000001-0000-4000-8000-%012d', $version), 1793909000 + $version, $admission);
    $mirror = mp_managed_customer_identity_payload_from_v1($event, $slug, 'reports@example.invalid', null);
    $base = [$customerId, $event['event_id'], $version, $status];
    $receipt = $delivered ? '2026-11-05 12:00:00' : null;
    $pdo->prepare('INSERT INTO managed_customer_outbox VALUES(1,?,?,?,?,?,?,?,NULL)')->execute([...$base, json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), $admission, $receipt]);
    $pdo->prepare('INSERT INTO managed_customer_identity_outbox VALUES(1,?,?,?,?,?,?,?,NULL)')->execute([...$base, mp_managed_customer_identity_payload_json($mirror), $admission, $receipt]);
    $pdo->prepare('UPDATE clients SET name=?,suite_customer_version=? WHERE id=101')->execute([$name, $version]);
};
$verify = static function (array $overrides = [], ?string $nonce = null) use ($pdo, $key, $facts, $now, $sign): array {
    $raw = json_encode(array_replace($facts, $overrides), JSON_THROW_ON_ERROR);
    [$parsed, $requestNonce, $digest] = mp_eia_request($key, $raw, $sign($raw, $nonce), $now);
    return mp_eia_verify($pdo, $key, $parsed, $requestNonce, $digest);
};

$addEvent(1, 'Fixture', 'active', true);
$reply = $verify([], $server['HTTP_X_8W_NONCE']);
eia_check(array_keys($reply) === ['ok', 'checked_at', 'lifecycle_epoch', 'signature'] && $reply['ok'] === true
    && $reply['lifecycle_epoch'] === 1 && abs(time() - $reply['checked_at']) <= 15
    && hash_equals(hash_hmac('sha256', "id-employee-invitation-authority-v1\nALLOW\n{$server['HTTP_X_8W_NONCE']}\n$digest\n{$reply['checked_at']}\n1", $key), $reply['signature']), 'live proof binds nonce, body, time and epoch');
eia_check($pdo->query('SELECT nonce FROM service_nonces')->fetchColumn() === 'eia:' . $server['HTTP_X_8W_NONCE'], 'dedicated nonce namespace fits existing column');
if ($mysql) {
    eia_http_test($root, ['host' => $host, 'port' => $port, 'name' => $schema, 'user' => $user,
        'pass' => $password, 'charset' => 'utf8mb4'], $config, $body, $sign, $key);
}
foreach ([['subject' => 't12u8'], ['subject' => 't2u7'], ['provider_suite_tenant_id' => 1], ['identity_tenant_slug' => 'other-client'],
    ['access_reference' => str_repeat('c', 32)], ['access_generation' => 4], ['customer_id' => '00000000-0000-4000-8000-000000000002']] as $override) {
    eia_check(eia_status(fn() => $verify($override)) === 403, 'exact target, subject or generation mismatch');
}
foreach ([['identity_role', 'admin', 'tech'], ['identity_role', 'msp_tech', 'tech'], ['identity_tenant_slug', 'outside-msp', '8west'],
    ['customer_role', 'client_viewer', 'client_admin'], ['status', 'revoked', 'active'], ['client_id', '201', '101']] as [$column, $bad, $good]) {
    $update = $pdo->prepare("UPDATE customer_subject_access SET $column=? WHERE reference=?");
    $update->execute([$bad, $reference]);
    eia_check(eia_status($verify) === 403, 'current grant refuses ' . $column . '=' . $bad);
    $update->execute([$good, $reference]);
}
$pdo->exec("UPDATE customer_subject_access SET customer_role='client_owner'");
eia_check($verify()['lifecycle_epoch'] === 1, 'effective client_owner and client_admin are equivalent');
$pdo->exec("UPDATE customer_subject_access SET generation=6,status='revoked'");
eia_check(eia_status($verify) === 403, 'revoke defeats prior generation');
$pdo->exec("UPDATE customer_subject_access SET generation=7,status='active'");
eia_check(eia_status($verify) === 403 && $verify(['access_generation' => 7])['lifecycle_epoch'] === 1, 'regrant only admits the new generation');
$current = ['access_generation' => 7];
$addEvent(2, 'Renamed', 'active', false);
eia_check($verify($current)['lifecycle_epoch'] === 1, 'active rename does not change epoch or need delivery');
$addEvent(3, 'Renamed', 'inactive', true);
eia_check(eia_status(fn() => $verify($current)) === 403, 'inactive customer refuses');
$addEvent(4, 'Renamed', 'active', false, 'restored');
eia_check(eia_status(fn() => $verify($current)) === 503, 'restore without exact ID acknowledgment is unavailable');
$pdo->exec('UPDATE managed_customer_identity_outbox SET delivered_at=CURRENT_TIMESTAMP WHERE source_version=4');
eia_check($verify($current)['lifecycle_epoch'] === 4, 'admitted restored spell has new epoch after ID delivery');
$addEvent(5, 'Renamed again', 'active', false);
eia_check($verify($current)['lifecycle_epoch'] === 4, 'rename after restore preserves new epoch');
$addEvent(6, 'Renamed again', 'inactive', true);
$addEvent(7, 'Renamed again', 'active', true);
eia_check($verify($current)['lifecycle_epoch'] === 7, 'legacy unmarked restore still changes the epoch');

foreach (["UPDATE managed_customer_outbox SET delivered_at=NULL WHERE source_version=1",
    "UPDATE managed_customer_identity_outbox SET delivered_at=NULL WHERE source_version=1",
    "UPDATE managed_customer_identity_outbox SET payload_json='{}' WHERE source_version=2",
    "UPDATE managed_customer_outbox SET event_id='00000001-0000-4000-8000-000000000001',
        payload_json=REPLACE(payload_json,'00000001-0000-4000-8000-000000000002','00000001-0000-4000-8000-000000000001') WHERE source_version=2",
    "UPDATE managed_customer_identity_outbox SET admission=NULL WHERE source_version=4",
    "UPDATE managed_customer_identity_outbox SET dead_lettered_at=CURRENT_TIMESTAMP WHERE source_version=7",
    'DELETE FROM managed_customer_identity_outbox WHERE source_version=2',
    'DELETE FROM managed_customer_outbox WHERE source_version=3',
    'DELETE FROM managed_customer_outbox WHERE source_version=1',
    'DELETE FROM managed_customer_identity_bindings', 'UPDATE clients SET suite_customer_version=8 WHERE id=101'] as $corruption) {
    // Fixture mutation is reversible and visible to the production read on its own connection.
    $pdo->exec($corruption);
    eia_check(eia_status(fn() => $verify($current)) === 503, 'incomplete, conflicting or unacknowledged evidence is unavailable');
    // Restore by replaying the known synthetic history. These fixture tables have no domain writers.
    $pdo->exec('DELETE FROM managed_customer_outbox');
    $pdo->exec('DELETE FROM managed_customer_identity_outbox');
    $pdo->exec('DELETE FROM managed_customer_identity_bindings');
    $pdo->prepare("INSERT INTO managed_customer_identity_bindings VALUES(1,?,?,'reports@example.invalid',NULL,'client_owner',CURRENT_TIMESTAMP)")->execute([$customerId, $slug]);
    $addEvent(1, 'Fixture', 'active', true);
    $addEvent(2, 'Renamed', 'active', true);
    $addEvent(3, 'Renamed', 'inactive', true);
    $addEvent(4, 'Renamed', 'active', true, 'restored');
    $addEvent(5, 'Renamed again', 'active', true);
    $addEvent(6, 'Renamed again', 'inactive', true);
    $addEvent(7, 'Renamed again', 'active', true);
}
$addEvent(8, 'Renamed again', 'active', true, 'restored');
eia_check(eia_status(fn() => $verify($current)) === 503, 'a restore marker on an active-to-active event is invalid');
$pdo->exec('DELETE FROM managed_customer_outbox WHERE source_version=8');
$pdo->exec('DELETE FROM managed_customer_identity_outbox WHERE source_version=8');
$pdo->beginTransaction();
for ($version = 8; $version <= 1025; $version++) $addEvent($version, 'Renamed again', 'active', true);
$pdo->commit();
eia_check(eia_status(fn() => $verify($current)) === 503, 'complete canonical lineage above the contract limit is unavailable');
$pdo->exec('DELETE FROM managed_customer_outbox WHERE source_version>=8');
$pdo->exec('DELETE FROM managed_customer_identity_outbox WHERE source_version>=8');
$pdo->exec('UPDATE clients SET suite_customer_version=7 WHERE id=101');

if ($mysql) {
    $used = bin2hex(random_bytes(16));
    $verify($current, $used);
    eia_check(eia_status(fn() => $verify($current, $used)) === 401, 'duplicate nonce rejected by MySQL unique key');
    $writer->beginTransaction();
    try {
        $writer->query('SELECT id FROM tenants WHERE id=1 FOR UPDATE')->fetch();
        $writer->exec("UPDATE customer_subject_access SET generation=8,status='revoked'");
        $waitingNonce = bin2hex(random_bytes(16));
        try { $verify($current, $waitingNonce); throw new RuntimeException('Expected provider lock contention'); }
        catch (PDOException $error) { eia_check((int)$error->errorInfo[1] === 1205, 'verifier waits on uncommitted provider-first revoke'); }
        $writer->commit();
    } finally { if ($writer->inTransaction()) $writer->rollBack(); }
    eia_check(eia_status(fn() => $verify($current, $waitingNonce)) === 401, 'authority rollback does not reopen nonce');
    eia_check(eia_status(fn() => $verify($current)) === 403, 'committed prior revoke wins against the next check');

    $writer->exec("UPDATE customer_subject_access SET generation=9,status='active'");
    $current = ['access_generation' => 9];
    $writer->beginTransaction();
    try {
        $writer->query('SELECT generation FROM customer_subject_access FOR UPDATE')->fetch();
        try { $verify($current); throw new RuntimeException('Expected exact grant lock contention'); }
        catch (PDOException $error) { eia_check((int)$error->errorInfo[1] === 1205, 'verifier also takes the exact grant row lock'); }
        $writer->rollBack();
    } finally { if ($writer->inTransaction()) $writer->rollBack(); }
    $first = $verify($current);
    $writer->exec("UPDATE customer_subject_access SET generation=10,status='revoked'");
    eia_check($first['ok'] === true && eia_status(fn() => $verify($current)) === 403, 'positive check can precede a later revocation');
}

$pdo->exec('DROP TABLE service_nonces');
eia_check(eia_status(fn() => $verify($current)) === 503, 'nonce storage outage does not allow an authority proof');
echo 'Employee invitation authority ', $mysql ? 'MySQL' : 'SQLite', " checks passed.\n";
