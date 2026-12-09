<?php
/** Closed Linux/macOS operations. No Windows or customer-facing execution inheritance. */
declare(strict_types=1);
require_once __DIR__ . '/capabilities.php';

// Exact wire bytes produced by mp_native_payload_normalize() for the unattended Mac check.
const MP_NATIVE_MAC_SERVICES_PAYLOAD = '{"schema":"milepost.native_job.v1","operation":"services","args":{},"timeout_seconds":30}';
const MP_NATIVE_MAC_SERVICES_CLAIM_SECONDS = 300;
const MP_NATIVE_MAC_SERVICES_RESULT_SECONDS = 180;

function mp_native_is_job(string $type): bool
{
    return in_array($type, ['linux_operation', 'macos_operation'], true);
}

function mp_native_operations(): array
{
    return [
        'diagnostics' => ['label' => 'System diagnostics', 'permission' => 'read', 'timeout' => 60],
        'services' => ['label' => 'Inspect services', 'permission' => 'read', 'timeout' => 30],
        'logs' => ['label' => 'Collect recent logs', 'permission' => 'read', 'timeout' => 60],
        'processes' => ['label' => 'Inspect processes', 'permission' => 'read', 'timeout' => 30],
        'package_scan' => ['label' => 'Check available updates', 'permission' => 'read', 'timeout' => 120],
        'command' => ['label' => 'Run an unprivileged shell script', 'permission' => 'command', 'timeout' => 300],
        'service_control' => ['label' => 'Control an approved service', 'permission' => 'privileged', 'timeout' => 60],
        'package_install' => ['label' => 'Install approved updates', 'permission' => 'privileged', 'timeout' => 900],
        'reboot' => ['label' => 'Schedule a restart', 'permission' => 'privileged', 'timeout' => 60],
        'agent_update' => ['label' => 'Upgrade Milepost agent', 'permission' => 'update', 'timeout' => 900],
    ];
}

function mp_native_keys(array $value, array $keys): void
{
    if (array_diff(array_keys($value), $keys)) throw new InvalidArgumentException('Unexpected operation field.');
}

function mp_native_int(mixed $value, int $min, int $max): int
{
    if (!is_int($value) || $value < $min || $value > $max) throw new InvalidArgumentException('Operation number is out of range.');
    return $value;
}

function mp_native_text(mixed $value, int $max, string $pattern = ''): string
{
    if (!is_string($value) || $value === '' || strlen($value) > $max || str_contains($value, "\0")
        || !mb_check_encoding($value, 'UTF-8') || ($pattern !== '' && preg_match($pattern, $value) !== 1)) {
        throw new InvalidArgumentException('Operation text is invalid.');
    }
    return $value;
}

function mp_native_list(mixed $value, int $max, string $pattern, int $width = 128): array
{
    if (!is_array($value) || !array_is_list($value) || count($value) > $max) throw new InvalidArgumentException('Operation list is invalid.');
    return array_values(array_unique(array_map(static fn($v) => mp_native_text($v, $width, $pattern), $value)));
}

/** Canonical payload; strict types and unknown-field refusal at both mint and claim. */
function mp_native_payload_normalize(array $payload, string $platform): array
{
    if (!in_array($platform, ['linux', 'macos'], true)) throw new InvalidArgumentException('Unsupported native platform.');
    mp_native_keys($payload, ['schema', 'operation', 'args', 'timeout_seconds']);
    if (($payload['schema'] ?? null) !== 'milepost.native_job.v1') throw new InvalidArgumentException('Unsupported operation schema.');
    $operation = $payload['operation'] ?? null;
    $meta = is_string($operation) ? (mp_native_operations()[$operation] ?? null) : null;
    if ($meta === null) throw new InvalidArgumentException('Unsupported native operation.');
    $args = $payload['args'] ?? [];
    if (!is_array($args) || ($args !== [] && array_is_list($args))) throw new InvalidArgumentException('Operation arguments must be an object.');
    $timeout = mp_native_int($payload['timeout_seconds'] ?? $meta['timeout'], 1, $meta['timeout']);
    $out = [];
    $servicePattern = '/^[A-Za-z0-9][A-Za-z0-9_.@-]{0,127}$/D';
    $packagePattern = '/^[a-z0-9][a-z0-9+.-]{0,127}(?::(?:amd64|arm64|all))?$/D';
    switch ($operation) {
        case 'diagnostics':
            mp_native_keys($args, ['sections']);
            if (isset($args['sections'])) $out['sections'] = mp_native_list($args['sections'], 4, '/^(system|network|storage|security)$/D');
            break;
        case 'services':
            mp_native_keys($args, ['names']);
            if (isset($args['names'])) $out['names'] = mp_native_list($args['names'], 32, $servicePattern);
            break;
        case 'processes':
            mp_native_keys($args, ['limit', 'sort']);
            $out['limit'] = mp_native_int($args['limit'] ?? 100, 1, 200);
            if (isset($args['sort'])) $out['sort'] = mp_native_text($args['sort'], 8, '/^(cpu|memory)$/D');
            break;
        case 'logs':
            mp_native_keys($args, $platform === 'linux' ? ['unit', 'priority', 'since_minutes', 'lines'] : ['source', 'lookback_minutes', 'lines']);
            $out['lines'] = mp_native_int($args['lines'] ?? 100, 1, 500);
            if ($platform === 'linux') {
                if (isset($args['unit'])) $out['unit'] = mp_native_text($args['unit'], 128, $servicePattern);
                if (isset($args['priority'])) $out['priority'] = mp_native_int($args['priority'], 0, 7);
                $out['since_minutes'] = mp_native_int($args['since_minutes'] ?? 60, 1, 1440);
            } else {
                $out['source'] = mp_native_text($args['source'] ?? 'system', 16, '/^(system|install|application)$/D');
                $out['lookback_minutes'] = mp_native_int($args['lookback_minutes'] ?? 60, 1, 1440);
            }
            break;
        case 'package_scan':
            mp_native_keys($args, $platform === 'linux' ? ['names'] : []);
            if (isset($args['names'])) $out['names'] = mp_native_list($args['names'], 128, $packagePattern);
            break;
        case 'command':
            mp_native_keys($args, ['script']);
            $out['script'] = mp_native_text($args['script'] ?? null, 32768);
            break;
        case 'service_control':
            mp_native_keys($args, ['name', 'action']);
            $out['name'] = mp_native_text($args['name'] ?? null, 128, $servicePattern);
            $out['action'] = mp_native_text($args['action'] ?? null, 8, '/^(start|stop|restart)$/D');
            break;
        case 'package_install':
            if ($platform === 'linux') {
                mp_native_keys($args, ['packages']);
                $out['packages'] = mp_native_list($args['packages'] ?? null, 32, $packagePattern);
                if ($out['packages'] === []) throw new InvalidArgumentException('Choose at least one approved package.');
            } else {
                mp_native_keys($args, ['kind', 'label', 'restart']);
                if (($args['kind'] ?? 'softwareupdate') !== 'softwareupdate' || ($args['restart'] ?? 'never') !== 'never') {
                    throw new InvalidArgumentException('Mac updates cannot request an automatic restart.');
                }
                $out = ['kind' => 'softwareupdate', 'label' => mp_native_text($args['label'] ?? null, 256, '/^[A-Za-z0-9][A-Za-z0-9 ._()+,-]{0,255}$/D'), 'restart' => 'never'];
            }
            break;
        case 'reboot':
            mp_native_keys($args, ['delay_seconds']);
            $out['delay_seconds'] = mp_native_int($args['delay_seconds'] ?? 60, 60, 300);
            break;
        case 'agent_update':
            mp_native_keys($args, []);
            break;
    }
    return ['schema' => 'milepost.native_job.v1', 'operation' => $operation, 'args' => $out === [] ? (object)[] : $out, 'timeout_seconds' => $timeout];
}

/** The release enables only explicit tenant/customer pairs. No tenant-wide wildcard. */
function mp_native_scope_allowed(array $agent, array $config): bool
{
    $tenant = (int)($agent['tenant_id'] ?? 0);
    $client = (int)($agent['client_id'] ?? 0);
    if ($tenant < 1 || $client < 1 || !in_array(mp_agent_platform($agent), ['linux', 'macos'], true)) return false;
    foreach (($config['pilot_customers'] ?? []) as $scope) {
        if (is_array($scope) && ($scope['tenant_id'] ?? null) === $tenant && ($scope['client_id'] ?? null) === $client) return true;
    }
    return false;
}

function mp_native_operation_decision(array $agent, string $operation, string $role, array $config): array
{
    $meta = mp_native_operations()[$operation] ?? null;
    if (!$meta || !in_array($role, ['admin', 'tech'], true)) return ['ok' => false, 'reason' => 'Permission required.'];
    if (!mp_native_scope_allowed($agent, $config)) return ['ok' => false, 'reason' => 'Remote checks and actions are not enabled for this client. Contact your Milepost administrator.'];
    $platform = mp_agent_platform($agent);
    $job = mp_agent_job_decision($agent, $platform . '_operation');
    if (!$job['ok']) return ['ok' => false, 'reason' => 'This device needs a newer Milepost agent before it can run checks and actions.'];
    if ($meta['permission'] !== 'read' && $role !== 'admin') return ['ok' => false, 'reason' => 'An administrator must authorize this operation.'];
    if ($meta['permission'] !== 'read' && !mp_agent_supports_capability($agent, 'native_' . $meta['permission'] . '_' . $platform)) {
        return ['ok' => false, 'reason' => 'This action is not set up on the device. A local administrator must enable the required Milepost component.'];
    }
    return ['ok' => true, 'reason' => ''];
}
