<?php
declare(strict_types=1);
/* Staff notice for customer protection requests: the optional recipient setting, the one message per
   request (client and computer named, nothing secret), a send that fails or throws never escaping, and
   the staff list of open requests. SQLite fixture, synthetic data only; the real request paths call
   the notice through their MySQL suites (customer_portal_mysql_test.php and
   customer_benefit_employee_attribution_mysql_test.php). */
define('MP_BOOTSTRAP_THROW_ON_MISSING_CONFIG', true);
try { require_once __DIR__ . '/../lib/tenancy.php'; } catch (RuntimeException $e) {
    if ($e->getMessage() !== 'configuration unavailable') throw $e;
}
$SECRETS = ['bridge' => str_repeat('ab', 32), 'gateway' => str_repeat('g', 40), 'portal' => str_repeat('e', 64)];
$CONFIG = ['tenancy' => ['mode' => 'pool'], 'base_url' => 'https://support.example.invalid',
    'customer_portal' => ['enabled' => true, 'secret' => $SECRETS['portal']],
    'customer_protection' => ['enabled' => true, 'bridge_key' => $SECRETS['bridge'],
        'gateway' => ['origin' => 'https://gateway.example.invalid', 'key_id' => 'milepost-customer-allocations', 'secret' => $SECRETS['gateway']]]];
if (!defined('MP_SQL_NOT_AN_ALIAS')) {
    preg_match('/^const MP_SQL_NOT_AN_ALIAS = \[(.*?)\];/ms', (string)file_get_contents(__DIR__ . '/../lib/tenancy.php'), $match);
    preg_match_all("/'([A-Z_]+)'/", $match[1], $words); define('MP_SQL_NOT_AN_ALIAS', $words[1]);
}
require_once __DIR__ . '/../lib/customer_benefit_request_notify.php';

$checks = 0;
function notify_check(bool $ok, string $name): void { global $checks; if (!$ok) throw new RuntimeException('FAIL ' . $name); $checks++; }

// 1. The optional setting: one plain address, or no email at all.
$recipient = static function (mixed $value): ?string {
    global $CONFIG;
    $saved = $CONFIG;
    if ($value === '__unset__') unset($CONFIG['customer_protection']['request_notify_email']);
    else $CONFIG['customer_protection']['request_notify_email'] = $value;
    try { return mp_cbrn_recipient(); } finally { $CONFIG = $saved; }
};
notify_check($recipient('__unset__') === null, 'no setting means no email');
foreach (['empty' => '', 'blank' => '   ', 'not an address' => 'staff', 'two addresses' => 'a@example.invalid,b@example.invalid',
    'a header injection' => "staff@example.invalid\r\nBcc: other@example.invalid", 'a display name' => 'Staff <staff@example.invalid>',
    'a list' => ['staff@example.invalid'], 'a number' => 42, 'true' => true] as $name => $value) {
    notify_check($recipient($value) === null, 'the setting ignores ' . $name);
}
notify_check($recipient(' staff@example.invalid ') === 'staff@example.invalid', 'one plain address is used, trimmed');
$CONFIG['customer_protection']['request_notify_email'] = 'staff@example.invalid';

// 2. Fixture: two tenants, synthetic clients and computers, one request each.
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
foreach ([
    'CREATE TABLE tenants (id INTEGER PRIMARY KEY, slug TEXT, status TEXT)',
    'CREATE TABLE clients (id INTEGER PRIMARY KEY, tenant_id INTEGER, suite_customer_id TEXT, name TEXT)',
    'CREATE TABLE agents (id INTEGER PRIMARY KEY, tenant_id INTEGER, client_id INTEGER, is_archived INTEGER, hostname TEXT, display_name TEXT)',
    'CREATE TABLE customer_benefit_owner_requests (id INTEGER PRIMARY KEY AUTOINCREMENT, tenant_id INTEGER, client_id INTEGER, customer_id TEXT, agent_id INTEGER, identity_tenant TEXT, member_subject TEXT, member_session_version TEXT, member_role TEXT, computer TEXT, same_as_binding_id TEXT, candidates_sha256 TEXT, reference TEXT, request_hash TEXT, created_at TEXT, superseded_at TEXT)',
    'CREATE TABLE customer_benefit_protection_intents (intent_id TEXT PRIMARY KEY, tenant_id INTEGER, owner_request_id INTEGER)',
] as $ddl) $pdo->exec($ddl);
$uuid = '01234567-89ab-4def-8123-456789abcdef';
$pdo->exec("INSERT INTO tenants VALUES (7,'8west','active'),(8,'other','active')");
$pdo->exec("INSERT INTO clients VALUES (21,7,'$uuid','Example Household'),(22,7,NULL,'Second <Client>'),(31,8,NULL,'Other Tenant Client')");
$pdo->exec("INSERT INTO agents VALUES (11,7,21,0,'PC-A','Kitchen PC'),(12,7,21,0,'PC-B',''),(13,7,22,0,'PC-C',''),(14,7,21,1,'PC-OLD',''),(15,7,21,0,'PC-D',''),(41,8,31,0,'OTHER-PC','')");
$request = static function (int $tenant, int $client, int $agent, string $role = 'client_owner', string $computer = 'new_computer', ?string $superseded = null) use ($pdo, $uuid): string {
    $reference = bin2hex(random_bytes(16));
    $pdo->prepare('INSERT INTO customer_benefit_owner_requests (tenant_id, client_id, customer_id, agent_id, identity_tenant, member_subject,
        member_session_version, member_role, computer, same_as_binding_id, candidates_sha256, reference, request_hash, created_at, superseded_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')->execute([$tenant, $client, $uuid, $agent, 'client-example', 't5u1', '1.1', $role, $computer,
        $computer === 'same_computer' ? str_repeat('b', 32) : null, str_repeat('c', 64), $reference, hash('sha256', $reference), '2026-11-01 12:00:00', $superseded]);
    return $reference;
};
$refA = $request(7, 21, 11);
$refB = $request(7, 21, 12, 'client_admin', 'same_computer');
$refC = $request(7, 22, 13);
$refOld = $request(7, 21, 15, 'client_owner', 'new_computer', '2026-11-01 12:30:00');
$refInstalled = $request(7, 21, 15);
$pdo->prepare('INSERT INTO customer_benefit_protection_intents VALUES (?,?,?)')
    ->execute([str_repeat('d', 32), 7, (int)$pdo->query("SELECT id FROM customer_benefit_owner_requests WHERE reference = '$refInstalled'")->fetchColumn()]);
$refArchived = $request(7, 21, 14);
$refOther = $request(8, 31, 41);

// 3. One message per call, to the one configured address, naming the client and the computer.
$sent = [];
$send = static function (array $to, string $subject, string $body, ?string &$err = null) use (&$sent): bool {
    $sent[] = ['to' => $to, 'subject' => $subject, 'body' => $body];
    return true;
};
notify_check(mp_cbrn_notify($pdo, 7, $refA, 'owner', $send) === true && count($sent) === 1, 'one request sends one message');
$mail = $sent[0];
notify_check($mail['to'] === ['staff@example.invalid'], 'the message goes only to the configured address');
notify_check(str_contains($mail['subject'], 'Example Household') && str_contains($mail['subject'], 'Kitchen PC'),
    'the subject names the client and the computer');
notify_check(str_contains($mail['body'], 'Client: Example Household') && str_contains($mail['body'], 'Computer: Kitchen PC')
    && str_contains($mail['body'], 'https://support.example.invalid/bitdefender.php?tab=computers&client_id=21&agent_id=11#client-installation')
    && str_contains($mail['body'], 'https://support.example.invalid/bitdefender.php?tab=deployments&client_id=0'),
    'the body names the client and computer and links to the staff review and the open list');
$everything = $mail['subject'] . "\n" . $mail['body'];
foreach (['the request reference' => $refA, 'the request key hash' => hash('sha256', $refA), 'the member subject' => 't5u1', 'the session version' => '1.1',
    'the customer ID' => $uuid, 'the identity tenant' => 'client-example', 'the portal secret' => $SECRETS['portal'],
    'the bridge key' => $SECRETS['bridge'], 'the Gateway secret' => $SECRETS['gateway']] as $name => $secret) {
    notify_check(!str_contains($everything, $secret), 'the message never carries ' . $name);
}
$sent = [];
mp_cbrn_notify($pdo, 7, $refB, 'employee', $send);
notify_check(count($sent) === 1 && str_contains($sent[0]['subject'], 'PC-B') && str_contains($sent[0]['body'], 'Computer: PC-B')
    && str_contains($sent[0]['body'], 'employee') && str_contains($sent[0]['body'], 'same computer as an earlier record'),
    'a computer without a display name uses its hostname; the employee kind and the statement are named');

// 4. No address, unknown request or another tenant: no email. A failed or throwing send never escapes.
$sent = [];
notify_check(mp_cbrn_notify($pdo, 7, $refOther, 'owner', $send) === false && $sent === [], 'another tenant\'s reference sends nothing');
notify_check(mp_cbrn_notify($pdo, 7, str_repeat('0', 32), 'owner', $send) === false && $sent === [], 'an unknown reference sends nothing');
notify_check(mp_cbrn_notify($pdo, 7, $refA, 'unknown-kind', $send) === false && $sent === [], 'an unknown kind sends nothing');
unset($CONFIG['customer_protection']['request_notify_email']);
notify_check(mp_cbrn_notify($pdo, 7, $refA, 'owner', $send) === false && $sent === [], 'no configured address sends nothing');
$CONFIG['customer_protection']['request_notify_email'] = 'staff@example.invalid';
$failing = static function (array $to, string $subject, string $body, ?string &$err = null): bool { $err = 'synthetic outage'; return false; };
$throwing = static function (array $to, string $subject, string $body, ?string &$err = null): bool { throw new RuntimeException('synthetic transport failure'); };
$logs = ini_set('error_log', '/dev/null');
notify_check(mp_cbrn_notify($pdo, 7, $refA, 'owner', $failing) === false, 'a failed send returns false and does not throw');
notify_check(mp_cbrn_notify($pdo, 7, $refA, 'owner', $throwing) === false, 'a throwing send returns false and does not throw');
$broken = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
notify_check(mp_cbrn_notify($broken, 7, $refA, 'owner', $send) === false && $sent === [], 'a failed lookup returns false and does not throw');
ini_set('error_log', (string)$logs);
$pdo->exec("UPDATE clients SET name = 'Line' || char(13) || char(10) || 'Bcc: x@example.invalid' WHERE id = 22");
$sent = [];
mp_cbrn_notify($pdo, 7, $refC, 'owner', $send);
notify_check(count($sent) === 1 && preg_match('/[\x00-\x1f\x7f]/', $sent[0]['subject']) !== 1, 'control characters never reach the subject');
$pdo->exec("UPDATE clients SET name = 'Second <Client>' WHERE id = 22");

// 5. The staff list: current requests with no intent yet, in this tenant only, optionally one client.
tenant_bind(7);
$open = mp_cbrn_open_requests($pdo);
$agents = array_map(static fn(array $r): int => (int)$r['agent_id'], $open);
sort($agents);
notify_check($agents === [11, 12, 13], 'open requests are current, not installed, on live computers of this tenant');
$first = array_values(array_filter($open, static fn(array $r): bool => (int)$r['agent_id'] === 11))[0];
notify_check($first['client_name'] === 'Example Household' && $first['computer_name'] === 'Kitchen PC' && (int)$first['client_id'] === 21
    && $first['member_role'] === 'client_owner' && $first['computer'] === 'new_computer' && $first['created_at'] === '2026-11-01 12:00:00'
    && !array_key_exists('reference', $first) && !array_key_exists('member_subject', $first) && !array_key_exists('request_hash', $first),
    'an open request row carries names and facts for staff, never the reference or the member subject');
$agents = array_map(static fn(array $r): int => (int)$r['agent_id'], mp_cbrn_open_requests($pdo, 22));
notify_check($agents === [13], 'the list narrows to the selected client');
ob_start();
mp_cbrn_render_open($open);
$html = (string)ob_get_clean();
notify_check(str_contains($html, 'Second &lt;Client&gt;') && !str_contains($html, 'Second <Client>')
    && str_contains($html, 'bitdefender.php?tab=computers&amp;client_id=21&amp;agent_id=11#client-installation'),
    'the list escapes names and links each request to its computer review');
ob_start();
mp_cbrn_render_open([]);
notify_check(str_contains((string)ob_get_clean(), 'No customer is waiting'), 'an empty list says no one is waiting');
tenant_unbind();

echo "CUSTOMER BENEFIT REQUEST NOTIFY TESTS PASSED ($checks checks)\n";
