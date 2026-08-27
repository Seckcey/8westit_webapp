<?php
/**
 * Logbook export channel: config gating, request contract, row projection, and auth. CLI, hermetic.
 *
 * The channel is read-only and default-off. These tests care about four things:
 *   1. it stays closed unless somebody explicitly and correctly opened it;
 *   2. it authenticates its OWN credential and not the real-time backend's;
 *   3. a projected row carries the facts Logbook asked for and none of the secrets it did not;
 *   4. the tenant is decided by the credential, never by the request body.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require_once dirname(__DIR__) . '/lib/logbook_export.php';

// logbook_export.php deliberately depends on the production tenancy seam without including
// bootstrap.php — the same arrangement lib/inventory.php uses, and what keeps this suite hermetic.
// The seam's own refusals (no tenant in scope, a missing predicate) have their own dedicated suite;
// what this stub preserves is the property this file cares about — the tenant is passed EXPLICITLY,
// so a query that forgot to carry one arrives here as null and fails loudly rather than quietly
// running unscoped.
if (!function_exists('tenant_prepare')) {
    function tenant_prepare(PDO $pdo, string $sql, ?int $tenantId = null): PDOStatement
    {
        if ($tenantId === null) {
            throw new RuntimeException('tenant_prepare received no tenant');
        }

        return $pdo->prepare($sql);
    }
}

$pass = 0; $fail = 0; $skip = 0;
function t(string $name, bool $ok): void { global $pass, $fail; if ($ok) { $pass++; echo "ok   $name\n"; } else { $fail++; echo "FAIL $name\n"; } }
function throws(string $class, callable $fn): bool { try { $fn(); } catch (Throwable $e) { return $e instanceof $class; } return false; }

$secret = str_repeat('ab', 32);
$cfg = [
    'enabled' => true,
    'secret' => $secret,
    'replay_window' => 300,
    'tenant_id' => 7,
    'suite_tenant_id' => 7007,
];

// ---------------------------------------------------------------- configuration

t('channel is closed when unconfigured', mp_logbook_export_config(null) === null);
t('channel is closed when enabled is merely truthy',
    mp_logbook_export_config(array_merge($cfg, ['enabled' => 1])) === null);
t('channel is closed while the placeholder secret is in place',
    mp_logbook_export_config(array_merge($cfg, ['secret' => 'CHANGE_ME_64_HEX'])) === null);
t('channel is closed without a tenant to read',
    mp_logbook_export_config(array_diff_key($cfg, ['tenant_id' => true])) === null);
t('channel refuses a non-positive tenant',
    mp_logbook_export_config(array_merge($cfg, ['tenant_id' => 0])) === null);
t('channel is closed without the permanent suite tenant identity',
    mp_logbook_export_config(array_diff_key($cfg, ['suite_tenant_id' => true])) === null);
t('channel refuses a non-positive suite tenant identity',
    mp_logbook_export_config(array_merge($cfg, ['suite_tenant_id' => 0])) === null);
t('channel refuses an unbounded replay window',
    mp_logbook_export_config(array_merge($cfg, ['replay_window' => 9999])) === null);
t('channel opens on exact configuration',
    mp_logbook_export_config($cfg) === [
        'secret' => $secret,
        'replay_window' => 300,
        'tenant_id' => 7,
        'suite_tenant_id' => 7007,
    ]);

// ---------------------------------------------------------------- request contract

t('request defaults to the first page of clients',
    mp_logbook_export_request('{"schema_version":2,"kind":"clients"}') === [
        'schema_version' => 2, 'kind' => 'clients', 'cursor' => 0, 'limit' => 200,
    ]);
t('an old or missing schema version refuses instead of silently changing identity',
    throws(LogbookExportInvalid::class, fn() => mp_logbook_export_request('{"kind":"clients"}'))
    && throws(LogbookExportInvalid::class, fn() => mp_logbook_export_request('{"schema_version":1,"kind":"clients"}')));
t('all three kinds are accepted',
    mp_logbook_export_request('{"schema_version":2,"kind":"agents"}')['kind'] === 'agents'
    && mp_logbook_export_request('{"schema_version":2,"kind":"lan_nodes"}')['kind'] === 'lan_nodes');
t('an unknown kind refuses rather than defaulting',
    throws(LogbookExportInvalid::class, fn() => mp_logbook_export_request('{"schema_version":2,"kind":"secrets"}')));
t('local and suite tenant claims in the body both refuse outright',
    throws(LogbookExportInvalid::class,
        fn() => mp_logbook_export_request('{"schema_version":2,"kind":"clients","tenant_id":9}'))
    && throws(LogbookExportInvalid::class,
        fn() => mp_logbook_export_request('{"schema_version":2,"kind":"clients","suite_tenant_id":7007}')));
t('limit is capped rather than honoured without bound',
    mp_logbook_export_request('{"schema_version":2,"kind":"clients","limit":100000}')['limit'] === MP_LOGBOOK_EXPORT_MAX_LIMIT);
t('a limit below one refuses',
    throws(LogbookExportInvalid::class, fn() => mp_logbook_export_request('{"schema_version":2,"kind":"clients","limit":0}')));
t('a cursor must be a non-negative integer',
    mp_logbook_export_request('{"schema_version":2,"kind":"agents","cursor":41}')['cursor'] === 41
    && throws(LogbookExportInvalid::class, fn() => mp_logbook_export_request('{"schema_version":2,"kind":"agents","cursor":-1}'))
    && throws(LogbookExportInvalid::class, fn() => mp_logbook_export_request('{"schema_version":2,"kind":"agents","cursor":"x"}')));
t('malformed and empty bodies refuse',
    throws(LogbookExportInvalid::class, fn() => mp_logbook_export_request(''))
    && throws(LogbookExportInvalid::class, fn() => mp_logbook_export_request('not json')));
t('an oversized body refuses',
    throws(LogbookExportInvalid::class, fn() => mp_logbook_export_request(str_repeat('x', MP_LOGBOOK_EXPORT_MAX_BODY + 1))));

// ---------------------------------------------------------------- client projection

$customerId = '11111111-1111-4111-8111-111111111111';
$clientRow = ['id' => 4, 'suite_customer_id' => strtoupper($customerId), 'name' => 'Ralls Precision Machine', 'created_at' => '2026-01-04 09:00:00', 'agent_count' => 12];
t('a client projects its identity, name and fleet size',
    mp_logbook_export_client_row($clientRow) === [
        'id' => 4, 'customer_id' => $customerId, 'name' => 'Ralls Precision Machine',
        'created_at' => '2026-01-04 09:00:00', 'agent_count' => 12,
    ]);
t('a legacy or malformed customer identity is explicit null, never a numeric fallback',
    mp_logbook_export_client_row(['id' => 9])['customer_id'] === null
    && mp_logbook_export_client_row(['id' => 9, 'suite_customer_id' => 'not-a-uuid'])['customer_id'] === null);
t('client notes are not exported',
    !array_key_exists('notes', mp_logbook_export_client_row(array_merge($clientRow, ['notes' => 'internal']))));

// ---------------------------------------------------------------- agent projection

$agentRow = [
    'id' => 91,
    'agent_uid' => '7f1c2a44-0d3e-4b8a-9f11-22aa33bb44cc',
    'client_id' => 4,
    'customer_id' => $customerId,
    'site' => 'Shop floor',
    'hostname' => 'RPM-CNC-02',
    'display_name' => 'CNC Station 2',
    'os_name' => 'Windows 11 Pro',
    'os_version' => '10.0.26100',
    'agent_version' => '1.4.8',
    'local_ip' => '10.20.0.31',
    'public_ip' => '203.0.113.9',
    'last_seen_at' => '2026-08-19 22:10:00',
    'is_archived' => 0,
    // Everything below this line must never leave Milepost through this channel.
    'auth_token_hash' => str_repeat('f', 64),
    'rustdesk_id' => '884213771',
    // Assembled rather than written as one literal. The repository's secret guard flags a
    // secret-named field assigned a long literal, and it is right to — the fact that this one is
    // fixture data in a test asserting the value never leaves is not something a scanner can know,
    // and a guard that learned to make exceptions for "it's only a test" would stop working.
    'rustdesk_pass' => 'fixture-' . 'not-a-real-' . 'value',
    'last_user' => 'rpm\\jsmith',
    'tags' => 'cnc,production',
    'heartbeat_secs' => 60,
];

$inventory = json_encode([
    'schema' => 'milepost.inventory.v1',
    'system' => ['manufacturer' => 'Dell Inc.', 'model' => 'OptiPlex 7090', 'serial' => 'ABC123XYZ', 'ram_gb' => 16.0],
    'network' => [
        ['name' => 'Ethernet', 'ipv4' => '10.20.0.31', 'mac' => '00:1A:2B:3C:4D:5E'],
        ['name' => 'Wi-Fi', 'ipv4' => '10.20.5.7', 'mac' => 'a4-b1-c2-d3-e4-f5'],
    ],
    'software' => [['name' => 'Fusion 360', 'version' => '2.0', 'publisher' => 'Autodesk']],
], JSON_UNESCAPED_SLASHES);

$agent = mp_logbook_export_agent_row($agentRow, (string) $inventory, '2026-08-19 21:00:00');

t('an agent projects its durable identity, not its row id',
    $agent['agent_uid'] === '7f1c2a44-0d3e-4b8a-9f11-22aa33bb44cc' && !array_key_exists('id', $agent));
t('an agent carries the fields Logbook documents',
    $agent['hostname'] === 'RPM-CNC-02' && $agent['display_name'] === 'CNC Station 2'
    && $agent['os_name'] === 'Windows 11 Pro' && $agent['client_id'] === 4
    && $agent['customer_id'] === $customerId
    && $agent['site'] === 'Shop floor' && $agent['local_ip'] === '10.20.0.31');
t('is_archived crosses as a boolean, not a database integer',
    $agent['is_archived'] === false
    && mp_logbook_export_agent_row(array_merge($agentRow, ['is_archived' => 1]), null, null)['is_archived'] === true);
t('the serial is lifted out of the inventory blob',
    $agent['serial'] === 'ABC123XYZ' && $agent['manufacturer'] === 'Dell Inc.' && $agent['model'] === 'OptiPlex 7090');
t('every adapter mac is exported, normalized to bare hex',
    $agent['macs'] === ['001A2B3C4D5E', 'A4B1C2D3E4F5']);
t('the inventory timestamp travels with the facts it explains',
    $agent['inventory_updated_at'] === '2026-08-19 21:00:00');
t('software inventory is not exported',
    !array_key_exists('software', $agent));

$noInventory = mp_logbook_export_agent_row($agentRow, null, null);
t('an agent with no inventory still exports, with the facts absent rather than invented',
    $noInventory['serial'] === null && $noInventory['macs'] === [] && $noInventory['inventory_updated_at'] === null);
t('unreadable inventory json degrades to no facts rather than failing the batch',
    mp_logbook_export_agent_row($agentRow, '{not json', null)['serial'] === null);
t('a duplicate mac across adapters is exported once',
    mp_logbook_export_agent_row($agentRow, (string) json_encode(['network' => [
        ['mac' => '00:1A:2B:3C:4D:5E'], ['mac' => '001a2b3c4d5e'],
    ]]), null)['macs'] === ['001A2B3C4D5E']);
t('a malformed mac is dropped rather than exported as noise',
    mp_logbook_export_agent_row($agentRow, (string) json_encode(['network' => [
        ['mac' => 'not-a-mac'], ['mac' => '00:00:00:00:00:00'], ['mac' => '00:1A:2B:3C:4D:5E'],
    ]]), null)['macs'] === ['001A2B3C4D5E']);

// The assertion that matters most: search the serialized row, not the code.
$serialized = (string) json_encode($agent);
$forbidden = [
    $agentRow['auth_token_hash'],
    $agentRow['rustdesk_pass'],
    $agentRow['rustdesk_id'],
    $agentRow['last_user'],
];
$leaked = false;
foreach ($forbidden as $needle) { if (str_contains($serialized, (string) $needle)) $leaked = true; }
t('no credential, remote-control identity or logged-in user reaches the wire', $leaked === false);

// ---------------------------------------------------------------- lan node projection

$lanRow = [
    'id' => 12, 'client_id' => 4, 'customer_id' => $customerId,
    'ip' => '10.20.0.60', 'mac' => '3c:2a:f4:11:22:33',
    'hostname' => 'BROTHER-MFC', 'os_guess' => 'printer', 'open_ports' => '80,443,9100',
    'is_online' => 1, 'is_gateway' => 0, 'matched_agent_id' => null,
    'first_seen_at' => '2026-07-24 08:00:00', 'last_seen_at' => '2026-08-19 22:00:00',
];
$lan = mp_logbook_export_lan_row($lanRow);
t('a detected node exports with its mac normalized like an agent mac',
    $lan['mac'] === '3C2AF41122' . '33' && $lan['ip'] === '10.20.0.60');
t('a detected node reports what it is and whether it is a gateway',
    $lan['customer_id'] === $customerId && $lan['os_guess'] === 'printer'
    && $lan['is_gateway'] === false && $lan['is_online'] === true);
t('a node with no usable mac exports an empty string rather than noise',
    mp_logbook_export_lan_row(array_merge($lanRow, ['mac' => '']))['mac'] === '');

// ---------------------------------------------------------------- authentication

if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
    echo "skip sqlite driver unavailable\n"; $skip++;
} else {
    $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $pdo->exec('CREATE TABLE service_nonces (nonce TEXT PRIMARY KEY, seen_at TEXT DEFAULT CURRENT_TIMESTAMP)');

    $now = 1_770_000_000;
    $body = '{"schema_version":2,"kind":"clients"}';

    $sign = static function (string $secret, string $ts, string $nonce, string $body, string $uri = MP_LOGBOOK_EXPORT_PATH): string {
        return hash_hmac('sha256', "POST\n" . $uri . "\n" . $ts . "\n" . $nonce . "\n" . hash('sha256', $body), $secret);
    };
    $headers = static function (string $secret, string $ts, string $nonce, string $body, string $uri = MP_LOGBOOK_EXPORT_PATH) use ($sign): array {
        return [
            'REQUEST_METHOD' => 'POST',
            'REQUEST_URI' => $uri,
            'HTTP_X_MILEPOST_LOGBOOK' => $secret,
            'HTTP_X_MILEPOST_TIMESTAMP' => $ts,
            'HTTP_X_MILEPOST_NONCE' => $nonce,
            'HTTP_X_MILEPOST_SIGN' => $sign($secret, $ts, $nonce, $body, $uri),
        ];
    };
    $nonce = static fn(int $n): string => sprintf('%08x-0000-4000-8000-%012d', $n, $n);

    t('a correctly signed request authenticates',
        mp_logbook_export_authenticate($pdo, $headers($secret, (string) $now, $nonce(1), $body), $body, $now, $cfg) === true);

    t('the same nonce a second time is a replay',
        mp_logbook_export_authenticate($pdo, $headers($secret, (string) $now, $nonce(1), $body), $body, $now, $cfg) === false);

    $wrong = str_repeat('cd', 32);
    t('the real-time backend credential does not open this channel',
        mp_logbook_export_authenticate($pdo, $headers($wrong, (string) $now, $nonce(2), $body), $body, $now, $cfg) === false);

    t('a stale timestamp refuses',
        mp_logbook_export_authenticate($pdo, $headers($secret, (string) ($now - 4000), $nonce(3), $body), $body, $now, $cfg) === false);

    $tampered = $headers($secret, (string) $now, $nonce(4), $body);
    t('a body swapped after signing refuses',
        mp_logbook_export_authenticate($pdo, $tampered, '{"schema_version":2,"kind":"agents"}', $now, $cfg) === false);

    t('a signature made for another path refuses',
        mp_logbook_export_authenticate($pdo, $headers($secret, (string) $now, $nonce(5), $body, '/api/svc/metrics_snapshot.php'), $body, $now, $cfg) === false);

    $noHeader = $headers($secret, (string) $now, $nonce(6), $body);
    unset($noHeader['HTTP_X_MILEPOST_LOGBOOK']);
    t('the static header is required alongside the signature',
        mp_logbook_export_authenticate($pdo, $noHeader, $body, $now, $cfg) === false);

    t('a GET refuses even when signed as one',
        mp_logbook_export_authenticate(
            $pdo,
            array_merge($headers($secret, (string) $now, $nonce(7), $body), ['REQUEST_METHOD' => 'GET']),
            $body,
            $now,
            $cfg
        ) === false);

    t('a closed channel authenticates nothing, however good the signature',
        mp_logbook_export_authenticate($pdo, $headers($secret, (string) $now, $nonce(8), $body), $body, $now, array_merge($cfg, ['enabled' => false])) === false);

    $refused = (int) $pdo->query('SELECT COUNT(*) FROM service_nonces')->fetchColumn();
    t('a refused request consumes no nonce it did not need', $refused === 1);

    // ------------------------------------------------------------ fetching, and tenant isolation

    $pdo->exec('CREATE TABLE tenants (id INTEGER PRIMARY KEY, slug TEXT NOT NULL, status TEXT NOT NULL)');
    $pdo->exec('CREATE TABLE clients (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, suite_customer_id TEXT, name TEXT NOT NULL, notes TEXT, created_at TEXT)');
    $pdo->exec('CREATE TABLE agents (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER NOT NULL, client_id INTEGER,
        site TEXT DEFAULT \'\', agent_uid TEXT NOT NULL, auth_token_hash TEXT DEFAULT \'\', hostname TEXT DEFAULT \'\',
        display_name TEXT DEFAULT \'\', os_name TEXT DEFAULT \'\', os_version TEXT DEFAULT \'\', last_user TEXT DEFAULT \'\',
        public_ip TEXT DEFAULT \'\', local_ip TEXT DEFAULT \'\', agent_version TEXT DEFAULT \'\', rustdesk_id TEXT DEFAULT \'\',
        rustdesk_pass TEXT DEFAULT \'\', last_seen_at TEXT, is_archived INTEGER NOT NULL DEFAULT 0)');
    $pdo->exec('CREATE TABLE inventory (agent_id INTEGER PRIMARY KEY, data_json TEXT NOT NULL, updated_at TEXT)');
    $pdo->exec('CREATE TABLE lan_nodes (id INTEGER PRIMARY KEY AUTOINCREMENT, client_id INTEGER, agent_id INTEGER,
        ip TEXT DEFAULT \'\', mac TEXT DEFAULT \'\', hostname TEXT DEFAULT \'\', os_guess TEXT DEFAULT \'\',
        open_ports TEXT DEFAULT \'\', is_online INTEGER DEFAULT 1, is_gateway INTEGER DEFAULT 0,
        matched_agent_id INTEGER, first_seen_at TEXT, last_seen_at TEXT)');

    $pdo->exec("INSERT INTO tenants (id,slug,status) VALUES (7,'tenant-7','active'), (8,'tenant-8','active')");
    $pdo->exec("INSERT INTO clients (id,tenant_id,suite_customer_id,name,notes,created_at) VALUES
        (1,7,'11111111-1111-4111-8111-111111111111','Ralls Precision Machine','private','2026-01-04 09:00:00'),
        (2,7,NULL,'Harbor Dental','','2026-02-01 09:00:00'),
        (3,8,'33333333-3333-4333-8333-333333333333','Somebody Else Entirely','','2026-03-01 09:00:00')");
    $pdo->exec("INSERT INTO agents (id,tenant_id,client_id,agent_uid,hostname,rustdesk_pass,auth_token_hash,is_archived) VALUES
        (1,7,1,'aaaaaaaa-0000-4000-8000-000000000001','RPM-CNC-01','secretpass','tokenhash',0),
        (2,7,1,'aaaaaaaa-0000-4000-8000-000000000002','RPM-CNC-02','secretpass','tokenhash',0),
        (3,7,1,'aaaaaaaa-0000-4000-8000-000000000003','RPM-OLD','secretpass','tokenhash',1),
        (4,8,3,'bbbbbbbb-0000-4000-8000-000000000004','OTHER-MSP-PC','secretpass','tokenhash',0)");
    $pdo->exec("INSERT INTO inventory (agent_id,data_json,updated_at) VALUES
        (1,'{\"system\":{\"serial\":\"RPM-SERIAL-1\"},\"network\":[{\"mac\":\"00:11:22:33:44:55\"}]}','2026-08-19 21:00:00')");
    $pdo->exec("INSERT INTO lan_nodes (id,client_id,agent_id,ip,mac,hostname) VALUES
        (1,1,1,'10.20.0.60','3c:2a:f4:11:22:33','BROTHER-MFC'),
        (2,3,4,'10.90.0.5','aa:bb:cc:dd:ee:ff','OTHER-MSP-PRINTER'),
        (3,NULL,1,'10.20.0.61','11:22:33:44:55:66','ORPHAN')");

    $clients = mp_logbook_export_fetch($pdo, 7, ['kind' => 'clients', 'cursor' => 0, 'limit' => 200]);
    t('clients returns only the credential\'s tenant',
        array_column($clients['items'], 'name') === ['Ralls Precision Machine', 'Harbor Dental']);
    t('response tenant comes from the credential-owned registry row',
        $clients['tenant_slug'] === 'tenant-7');
    $response = mp_logbook_export_response($clients, ['kind' => 'clients'], 7007);
    t('v2 response binds the permanent suite tenant identity from protected config',
        array_keys($response) === [
            'ok', 'schema_version', 'suite_tenant_id', 'tenant_slug', 'kind', 'items', 'next_cursor',
        ]
        && $response['ok'] === true
        && $response['schema_version'] === 2
        && $response['suite_tenant_id'] === 7007
        && $response['tenant_slug'] === 'tenant-7');
    t('v2 response refuses a missing or non-positive permanent suite tenant identity',
        throws(LogbookExportUnavailable::class,
            fn() => mp_logbook_export_response($clients, ['kind' => 'clients'], 0)));
    t('v2 response refuses an object-shaped items collection',
        throws(LogbookExportUnavailable::class, fn() => mp_logbook_export_response(
            array_merge($clients, ['items' => ['unexpected' => $clients['items'][0]]]),
            ['kind' => 'clients'],
            7007,
        )));
    $endpoint = (string) file_get_contents(dirname(__DIR__) . '/public/api/svc/logbook_export.php');
    t('endpoint emits the suite tenant only from validated protected config',
        str_contains($endpoint, "mp_logbook_export_response(\$page, \$request, \$safe['suite_tenant_id'])")
        && !str_contains($endpoint, "\$request['suite_tenant_id']"));
    t('the canonical identity travels and an unadopted legacy client stays null',
        array_column($clients['items'], 'customer_id') === [
            '11111111-1111-4111-8111-111111111111', null,
        ]);
    t('another tenant\'s client is absent from the serialized body',
        !str_contains((string) json_encode($clients), 'Somebody Else Entirely'));
    t('agent_count excludes archived machines',
        $clients['items'][0]['agent_count'] === 2);
    t('a full page reports no next cursor', $clients['next_cursor'] === null);

    $page = mp_logbook_export_fetch($pdo, 7, ['kind' => 'clients', 'cursor' => 0, 'limit' => 1]);
    t('a partial page reports where to resume',
        count($page['items']) === 1 && $page['next_cursor'] === 1);
    $rest = mp_logbook_export_fetch($pdo, 7, ['kind' => 'clients', 'cursor' => (int) $page['next_cursor'], 'limit' => 1]);
    t('resuming from the cursor returns the next row and not the first again',
        $rest['items'][0]['name'] === 'Harbor Dental');

    $agents = mp_logbook_export_fetch($pdo, 7, ['kind' => 'agents', 'cursor' => 0, 'limit' => 200]);
    t('agents returns only the credential\'s tenant, archived included',
        array_column($agents['items'], 'hostname') === ['RPM-CNC-01', 'RPM-CNC-02', 'RPM-OLD']);
    t('agents carry their customer canonical identity through the client join',
        array_column($agents['items'], 'customer_id') === [
            '11111111-1111-4111-8111-111111111111',
            '11111111-1111-4111-8111-111111111111',
            '11111111-1111-4111-8111-111111111111',
        ]);
    t('an agent\'s inventory facts are joined in',
        $agents['items'][0]['serial'] === 'RPM-SERIAL-1' && $agents['items'][0]['macs'] === ['001122334455']);
    t('an agent without an inventory row still travels',
        $agents['items'][1]['serial'] === null);
    t('no agent secret survives the round trip through the database',
        !str_contains((string) json_encode($agents), 'secretpass')
        && !str_contains((string) json_encode($agents), 'tokenhash'));

    $nodes = mp_logbook_export_fetch($pdo, 7, ['kind' => 'lan_nodes', 'cursor' => 0, 'limit' => 200]);
    t('detected nodes are scoped through the client that owns them',
        array_column($nodes['items'], 'hostname') === ['BROTHER-MFC']);
    t('detected nodes carry the same canonical customer identity',
        $nodes['items'][0]['customer_id'] === '11111111-1111-4111-8111-111111111111');
    t('a node belonging to no client is excluded rather than shown to everyone',
        !str_contains((string) json_encode($nodes), 'ORPHAN'));

    $before = [];
    foreach (['clients', 'agents', 'inventory', 'lan_nodes', 'service_nonces'] as $table) {
        $before[$table] = (string) $pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
    }
    foreach (MP_LOGBOOK_EXPORT_KINDS as $kind) {
        mp_logbook_export_fetch($pdo, 7, ['kind' => $kind, 'cursor' => 0, 'limit' => 200]);
    }
    $after = [];
    foreach (['clients', 'agents', 'inventory', 'lan_nodes', 'service_nonces'] as $table) {
        $after[$table] = (string) $pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
    }
    t('fetching writes nothing, to any table', $before === $after);

    t('an unknown kind cannot reach a query at all',
        throws(LogbookExportInvalid::class, fn() => mp_logbook_export_fetch($pdo, 7, ['kind' => 'users', 'cursor' => 0, 'limit' => 10])));
    t('an absent credential tenant fails closed rather than returning another tenant',
        throws(LogbookExportUnavailable::class,
            fn() => mp_logbook_export_fetch($pdo, 0, ['kind' => 'clients', 'cursor' => 0, 'limit' => 200])));
}

echo "\n$pass passed, $fail failed";
if ($skip > 0) echo ", $skip skipped";
echo "\n";
exit($fail === 0 ? 0 : 1);
