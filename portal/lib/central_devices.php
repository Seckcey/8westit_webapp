<?php
/** Dedicated consumer read channel. No provider or domain write dependencies. */
declare(strict_types=1);

const CENTRAL_DEVICES_PATH = '/api/svc/central_devices.php';
final class CentralDevicesRefused extends RuntimeException
{
    public function __construct(public readonly int $status) { parent::__construct('Central device request refused'); }
}

function central_devices_config(mixed $raw): array
{
    if (!is_array($raw) || ($raw['enabled'] ?? false) !== true
        || !is_string($raw['secret'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $raw['secret'])
        || $raw['secret'] === str_repeat('0', 64)
        || !is_int($raw['tenant_id'] ?? null) || $raw['tenant_id'] < 1) throw new CentralDevicesRefused(503);
    return ['secret' => $raw['secret'], 'tenant_id' => $raw['tenant_id']];
}

function central_devices_uuid(mixed $v): bool
{
    return is_string($v) && preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $v) === 1;
}

function central_devices_auth(PDO $pdo, array $config, string $body, array $server, int $now): void
{
    $ts = $server['HTTP_X_CENTRAL_TIMESTAMP'] ?? '';
    $nonce = $server['HTTP_X_CENTRAL_NONCE'] ?? '';
    $sig = $server['HTTP_X_CENTRAL_SIGNATURE'] ?? '';
    if (($server['REQUEST_METHOD'] ?? '') !== 'POST' || ($server['REQUEST_URI'] ?? '') !== CENTRAL_DEVICES_PATH
        || strlen($body) > 4096 || !is_string($ts) || !preg_match('/^[0-9]{10}$/D', $ts)
        || abs($now - (int)$ts) > 60 || !is_string($nonce) || !preg_match('/^[a-f0-9]{32}$/D', $nonce)
        || !is_string($sig) || !preg_match('/^[a-f0-9]{64}$/D', $sig)) throw new CentralDevicesRefused(401);
    $base = 'POST' . "\n" . CENTRAL_DEVICES_PATH . "\n" . $ts . "\n" . $nonce . "\n" . hash('sha256', $body);
    if (!hash_equals(hash_hmac('sha256', $base, $config['secret']), $sig)) throw new CentralDevicesRefused(401);
    try {
        $st = $pdo->prepare('INSERT INTO service_nonces (nonce) VALUES (?)');
        $st->execute([$nonce]);
    } catch (PDOException $e) {
        if ($e->getCode() === '23000') throw new CentralDevicesRefused(401);
        throw $e;
    }
}

function central_devices_request(string $body): array
{
    try { $r = json_decode($body, true, 8, JSON_THROW_ON_ERROR); }
    catch (JsonException) { throw new CentralDevicesRefused(400); }
    if (!is_array($r)) throw new CentralDevicesRefused(400);
    $keys = array_keys($r); sort($keys);
    if ($keys !== ['account_ref', 'binding_version', 'cursor', 'device_ref', 'id_tenant_id', 'owner_sub']
        || !central_devices_uuid($r['account_ref']) || !is_string($r['owner_sub'])
        || !preg_match('/^[A-Za-z0-9:_-]{1,64}$/D', $r['owner_sub'])
        || !is_string($r['id_tenant_id']) || !preg_match('/^[1-9][0-9]{0,18}$/D', $r['id_tenant_id'])
        || !is_int($r['binding_version']) || $r['binding_version'] < 1
        || ($r['cursor'] !== null && (!is_string($r['cursor']) || strlen($r['cursor']) > 512))
        || ($r['device_ref'] !== null && (!is_string($r['device_ref']) || strlen($r['device_ref']) > 512))
        || ($r['cursor'] !== null && $r['device_ref'] !== null)) throw new CentralDevicesRefused(400);
    return $r;
}

function central_devices_binding(PDO $pdo, array $config, array $r): array
{
    $st = tenant_prepare($pdo, 'SELECT b.account_ref, b.owner_sub, b.id_tenant_id, b.tenant_id,
        b.client_id, b.customer_id, b.binding_version
        FROM central_device_accounts b
        JOIN clients c ON c.id = b.client_id AND c.tenant_id = :client_tenant
        JOIN tenants t ON t.id = b.tenant_id
        WHERE b.tenant_id = :tenant AND b.account_ref = :account AND b.enabled = 1
        AND c.suite_customer_id = b.customer_id AND t.status = :status');
    $st->execute(['tenant' => $config['tenant_id'], 'client_tenant' => $config['tenant_id'],
        'account' => $r['account_ref'], 'status' => 'active']);
    $b = $st->fetch(PDO::FETCH_ASSOC);
    if (!is_array($b) || !hash_equals($r['owner_sub'], (string)$b['owner_sub'])
        || $r['id_tenant_id'] !== (string)$b['id_tenant_id']
        || $r['binding_version'] !== (int)$b['binding_version'] || !central_devices_uuid($b['customer_id'])) {
        throw new CentralDevicesRefused(403);
    }
    return ['account_ref' => $b['account_ref'], 'owner_sub' => $b['owner_sub'], 'id_tenant_id' => (string)$b['id_tenant_id'],
        'provider_tenant_id' => (int)$b['tenant_id'], 'customer_id' => $b['customer_id'],
        'binding_version' => (int)$b['binding_version'], 'client_id' => (int)$b['client_id']];
}

function central_devices_token(array $b, string $kind, int $id, string $secret, int $now): string
{
    $data = $id . ':' . ($now + 900);
    return $data . ':' . hash_hmac('sha256', $kind . ':' . json_encode($b, JSON_THROW_ON_ERROR) . ':' . $data, $secret);
}

function central_devices_token_id(string $token, array $b, string $kind, string $secret, int $now): int
{
    if (!preg_match('/^([1-9][0-9]{0,9}):([0-9]{10}):([a-f0-9]{64})$/D', $token, $m)
        || (int)$m[2] < $now || (int)$m[2] > $now + 900
        || !hash_equals(central_devices_token($b, $kind, (int)$m[1], $secret, (int)$m[2] - 900), $token)) {
        throw new CentralDevicesRefused(400);
    }
    return (int)$m[1];
}

function central_devices_projection(array $row, array $b, string $secret, int $now): array
{
    $seen = is_string($row['last_seen_at'] ?? null) ? strtotime($row['last_seen_at'] . ' UTC') : false;
    if ($seen === false || $seen > $now + 5) $seen = null;
    $os = mb_substr((string)$row['os_name'], 0, 128);
    return [
        'device_ref' => central_devices_token($b, 'device', (int)$row['id'], $secret, $now),
        'label' => mb_substr(trim((string)$row['display_name']) ?: (trim((string)$row['hostname']) ?: 'Computer'), 0, 128),
        'os' => $os ?: 'Operating system unavailable',
        'connection' => $seen === null ? 'unknown' : ($now - $seen <= 300 ? 'online' : 'offline'),
        'last_observed_at' => $seen === null ? null : gmdate('Y-m-d\TH:i:s\Z', $seen),
        'capability' => str_contains(strtolower($os), 'windows 11') ? 'status_reporting' : 'unverified',
        // Historical install receipts are NOT current license/protection facts.
        // The Gateway adapter currently needs a provider request, outside this route.
        'protection' => ['state' => 'unavailable', 'observed_at' => null],
    ];
}

function central_devices_read(PDO $pdo, array $config, array $r, int $now, ?callable $protection = null): array
{
    $b = central_devices_binding($pdo, $config, $r);
    $after = $r['cursor'] === null ? 0 : central_devices_token_id($r['cursor'], $b, 'cursor', $config['secret'], $now);
    $device = $r['device_ref'] === null ? 0 : central_devices_token_id($r['device_ref'], $b, 'device', $config['secret'], $now);
    $st = tenant_prepare($pdo, 'SELECT a.id, a.display_name, a.hostname, a.os_name, a.last_seen_at
        FROM agents a JOIN clients c ON c.id = a.client_id AND c.tenant_id = :client_tenant
        WHERE a.tenant_id = :tenant AND a.client_id = :client AND c.suite_customer_id = :customer
        AND a.is_archived = 0 AND a.id > :after_id AND (:all_devices = 1 OR a.id = :device)
        ORDER BY a.id LIMIT 21');
    $st->execute(['tenant' => $b['provider_tenant_id'], 'client_tenant' => $b['provider_tenant_id'],
        'client' => $b['client_id'], 'customer' => $b['customer_id'], 'after_id' => $after,
        'all_devices' => $device === 0 ? 1 : 0, 'device' => $device]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if ($device !== 0 && !$rows) throw new CentralDevicesRefused(404);
    $hasMore = count($rows) > 20; $rows = array_slice($rows, 0, 20);
    $items = array_map(fn(array $row): array => central_devices_projection($row, $b, $config['secret'], $now), $rows);
    if ($protection !== null) {
        $facts = $protection($pdo, $b, $rows, $now);
        foreach ($rows as $i => $row) if (isset($facts[(int)$row['id']])) $items[$i]['protection']=$facts[(int)$row['id']];
    }
    // Fresh autocommit reads: no repeatable-read snapshot can mask reassignment.
    foreach ($rows as $row) {
        $check = tenant_prepare($pdo, 'SELECT a.id FROM agents a
            JOIN clients c ON c.id = a.client_id AND c.tenant_id = :client_tenant
            WHERE a.tenant_id = :tenant AND a.client_id = :client AND a.id = :device
            AND a.is_archived = 0 AND c.suite_customer_id = :customer');
        $check->execute(['tenant' => $b['provider_tenant_id'], 'client_tenant' => $b['provider_tenant_id'],
            'client' => $b['client_id'], 'device' => $row['id'], 'customer' => $b['customer_id']]);
        if (!$check->fetchColumn()) throw new CentralDevicesRefused(403);
    }
    if ($b !== central_devices_binding($pdo, $config, $r)) throw new CentralDevicesRefused(403);
    $cursor = $hasMore ? central_devices_token($b, 'cursor', (int)end($rows)['id'], $config['secret'], $now) : null;
    unset($b['client_id']);
    return ['contract' => 'central.devices.read.v1', 'binding' => $b, 'observed_at' => gmdate('Y-m-d\TH:i:s\Z', $now),
        'items' => $items, 'next_cursor' => $cursor];
}
