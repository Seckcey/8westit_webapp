<?php
declare(strict_types=1);
require_once __DIR__ . '/../lib/central_devices.php';
function cd_check(bool $ok, string $name): void { if (!$ok) throw new RuntimeException($name); echo "PASS $name\n"; }
function cd_refuses(callable $fn, int $code): bool { try { $fn(); } catch (CentralDevicesRefused $e) { return $e->status === $code; } return false; }
$now = time(); $secret = str_repeat('a', 64);
$b = ['account_ref' => '11111111-1111-4111-8111-111111111111', 'owner_sub' => 't17u42', 'id_tenant_id' => '17', 'provider_tenant_id' => 1,
    'customer_id' => 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa', 'binding_version' => 1, 'client_id' => 1];
$token = central_devices_token($b, 'device', 12, $secret, $now);
cd_check(central_devices_token_id($token, $b, 'device', $secret, $now) === 12, 'signed device reference');
foreach (['account_ref', 'owner_sub', 'id_tenant_id', 'provider_tenant_id', 'customer_id', 'binding_version', 'client_id'] as $key) {
    $other = $b; $other[$key] = is_int($b[$key]) ? $b[$key] + 1 : $b[$key] . 'x';
    cd_check(cd_refuses(fn() => central_devices_token_id($token, $other, 'device', $secret, $now), 400), 'reference binds ' . $key);
}
cd_check(cd_refuses(fn() => central_devices_token_id($token, $b, 'cursor', $secret, $now), 400), 'cursor cannot use device reference');
cd_check(cd_refuses(fn() => central_devices_token_id($token, $b, 'device', $secret, $now + 901), 400), 'expired reference');
cd_check(cd_refuses(fn() => central_devices_config([]), 503), 'disabled by default');
cd_check(cd_refuses(fn() => central_devices_config(['enabled' => true, 'tenant_id' => 1, 'secret' => str_repeat('0', 64)]), 503), 'placeholder secret');
$row = ['id' => 12, 'display_name' => 'Test', 'hostname' => 'hidden', 'os_name' => 'Windows 11', 'last_seen_at' => gmdate('Y-m-d H:i:s', $now - 600), 'auth_token_hash' => 'SECRET', 'rustdesk_pass' => 'SECRET'];
$projection = central_devices_projection($row, $b, $secret, $now);
cd_check($projection['connection'] === 'offline' && $projection['protection']['state'] === 'unavailable', 'stale observation cannot be protected');
cd_check(!str_contains(json_encode($projection), 'SECRET'), 'projection excludes secrets');
$row['last_seen_at'] = gmdate('Y-m-d H:i:s', $now + 100);
cd_check(central_devices_projection($row, $b, $secret, $now)['connection'] === 'unknown', 'future observation unknown');
echo "Central device unit contract passed\n";
