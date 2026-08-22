<?php
/**
 * Pure remote-endpoint readiness contract plus narrowly scoped receipt readers.
 *
 * The agent reports bounded local facts. The portal, not the agent, decides whether an
 * operator may test, launch, or reveal a credential. No raw probe output or secret is
 * accepted by this contract.
 */
declare(strict_types=1);

require_once __DIR__ . '/capabilities.php';

const MP_REMOTE_SCHEMA = 'milepost.remote_endpoint.v1';
const MP_REMOTE_PROVIDER = 'rustdesk';
const MP_REMOTE_MAC_CAPABILITY = 'macos_rustdesk_remote_in';
const MP_REMOTE_RECEIPT_ACTION = 'remote_verification_receipt';
const MP_REMOTE_REPORT_MAX_BYTES = 2048;
const MP_REMOTE_STATUS_MAX_BYTES = 4000;
const MP_REMOTE_RECEIPT_TTL_SECONDS = 86400;
const MP_REMOTE_WINDOWS_READINESS_CONTRACT = 'windows_private_relay_v3';

/** @return array<string, array<string, array<int, string>>> */
function mp_remote_report_enums(): array
{
    return [
        'artifact' => [
            'installed' => ['present', 'missing', 'unknown'],
            'architecture' => ['arm64', 'x86_64', 'unknown'],
            'version' => ['match', 'mismatch', 'unknown'],
            'bundle_id' => ['match', 'mismatch', 'unknown'],
            'team_id' => ['match', 'mismatch', 'unknown'],
            'signature' => ['valid', 'invalid', 'unknown'],
            'gatekeeper' => ['accepted', 'rejected', 'unknown'],
        ],
        'runtime' => [
            'machine_service' => ['running', 'not_running', 'unknown'],
            'session_kind' => ['console_user', 'no_console_user', 'unknown'],
            'session_server' => ['running', 'not_running', 'not_applicable', 'unknown'],
        ],
        'configuration' => [
            'serving_context' => ['console_user', 'none', 'unknown'],
            'relay' => ['match', 'mismatch', 'missing', 'unknown'],
            'stop_service' => ['clear', 'set', 'unknown'],
            'credential' => ['configured_unbound', 'verified_generation', 'missing', 'unknown'],
        ],
        'identity' => [
            'device_id' => ['present', 'missing', 'invalid', 'not_applicable', 'unknown'],
        ],
        'network' => [
            'rendezvous' => ['reachable', 'unreachable', 'unknown'],
            'relay' => ['reachable', 'unreachable', 'unknown'],
        ],
    ];
}

/** @param array<int, string> $expected */
function mp_remote_exact_keys(array $value, array $expected): bool
{
    if (array_is_list($value)) return false;
    $actual = array_keys($value);
    sort($actual, SORT_STRING);
    sort($expected, SORT_STRING);
    return $actual === $expected;
}

/** Strict UTC timestamp parser for the two storage formats this contract owns. */
function mp_remote_time_parse($value): ?int
{
    if (!is_string($value) || $value !== trim($value)) return null;
    $tz = new DateTimeZone('UTC');
    $formats = [
        'Y-m-d\TH:i:s\Z' => 'Y-m-d\TH:i:s\Z',
        'Y-m-d H:i:s' => 'Y-m-d H:i:s',
    ];
    foreach ($formats as $format => $roundTrip) {
        $dt = DateTimeImmutable::createFromFormat('!' . $format, $value, $tz);
        $errors = DateTimeImmutable::getLastErrors();
        $clean = $errors === false
            || ((int)($errors['warning_count'] ?? 0) === 0 && (int)($errors['error_count'] ?? 0) === 0);
        if ($dt instanceof DateTimeImmutable && $clean && $dt->format($roundTrip) === $value) {
            return $dt->getTimestamp();
        }
    }
    return null;
}

/** Agent/server report timestamps are narrower than database timestamps: UTC RFC3339 seconds only. */
function mp_remote_rfc3339_parse($value): ?int
{
    if (!is_string($value) || preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $value) !== 1) {
        return null;
    }
    $dt = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $value, new DateTimeZone('UTC'));
    $errors = DateTimeImmutable::getLastErrors();
    $clean = $errors === false
        || ((int)($errors['warning_count'] ?? 0) === 0 && (int)($errors['error_count'] ?? 0) === 0);
    return $dt instanceof DateTimeImmutable && $clean && $dt->format('Y-m-d\TH:i:s\Z') === $value
        ? $dt->getTimestamp() : null;
}

/**
 * Validate and canonicalize the agent-owned portion of rustdesk_status.remote.
 *
 * @param mixed $value
 * @return array<string, mixed>|null
 */
function mp_remote_agent_report_parse($value): ?array
{
    if (!is_array($value) || array_is_list($value)) return null;
    $rawJson = json_encode($value, JSON_UNESCAPED_SLASHES);
    if (!is_string($rawJson) || strlen($rawJson) > MP_REMOTE_REPORT_MAX_BYTES) return null;

    $enums = mp_remote_report_enums();
    $topKeys = ['schema', 'provider', 'observed_at', 'generation', 'artifact', 'runtime',
        'configuration', 'identity', 'network'];
    if (!mp_remote_exact_keys($value, $topKeys)) return null;
    if (($value['schema'] ?? null) !== MP_REMOTE_SCHEMA || ($value['provider'] ?? null) !== MP_REMOTE_PROVIDER) {
        return null;
    }
    if (!is_string($value['observed_at']) || mp_remote_rfc3339_parse($value['observed_at']) === null
        || preg_match('/^[0-9a-f]{32}$/D', is_string($value['generation']) ? $value['generation'] : '') !== 1) {
        return null;
    }

    $clean = [
        'schema' => MP_REMOTE_SCHEMA,
        'provider' => MP_REMOTE_PROVIDER,
        'observed_at' => $value['observed_at'],
        'generation' => $value['generation'],
    ];
    foreach ($enums as $section => $fields) {
        $rawSection = $value[$section] ?? null;
        $expectedFields = array_keys($fields);
        if ($section === 'identity' && is_array($rawSection)
            && array_key_exists('device_id_binding', $rawSection)) {
            $expectedFields[] = 'device_id_binding';
        }
        if (!is_array($rawSection) || !mp_remote_exact_keys($rawSection, $expectedFields)) return null;
        $cleanSection = [];
        foreach ($fields as $field => $allowed) {
            $raw = $rawSection[$field] ?? null;
            if (!is_string($raw) || !in_array($raw, $allowed, true)) return null;
            $cleanSection[$field] = $raw;
        }
        if ($section === 'identity') {
            $binding = $value['identity']['device_id_binding'] ?? null;
            // The binding is the sole non-enum local fact. The agent omits it when no valid serving
            // ID was observed; a present ID must always carry the exact 64-hex digest.
            if (($cleanSection['device_id'] ?? '') === 'present') {
                if (!is_string($binding) || preg_match('/^[0-9a-f]{64}$/D', $binding) !== 1) return null;
                $cleanSection['device_id_binding'] = $binding;
            } elseif ($binding !== null) {
                return null;
            }
        }
        $clean[$section] = $cleanSection;
    }

    $canonical = json_encode($clean, JSON_UNESCAPED_SLASHES);
    return is_string($canonical) && strlen($canonical) <= MP_REMOTE_REPORT_MAX_BYTES ? $clean : null;
}

/**
 * Sanitize one untrusted nested report and inject server receipt/ID binding facts.
 * The RustDesk ID must be from the same heartbeat as the report.
 *
 * @param mixed $value
 * @return array<string, mixed>|null
 */
function mp_remote_report_sanitize($value, string $rustdeskId, ?int $receivedAt = null): ?array
{
    $id = trim($rustdeskId);
    if ($id === '' || mb_strlen($id) > 32 || preg_match('/[\x00-\x1f\x7f]/', $id) === 1) return null;
    $clean = mp_remote_agent_report_parse($value);
    if ($clean === null) return null;
    $receivedAt = $receivedAt ?? time();
    if ($receivedAt < 0) return null;
    $clean['received_at'] = gmdate('Y-m-d\TH:i:s\Z', $receivedAt);
    $clean['device_id_binding'] = hash('sha256', $id);
    $canonical = json_encode($clean, JSON_UNESCAPED_SLASHES);
    return is_string($canonical) && strlen($canonical) <= MP_REMOTE_REPORT_MAX_BYTES ? $clean : null;
}

/**
 * Canonicalize a present rustdesk_status heartbeat root.
 *
 * A malformed root still returns a bounded legacy-shaped object without `remote`, so writing it
 * immediately invalidates any older ready generation. Callers distinguish an absent key and keep
 * the stored value for legacy agents by not calling this function.
 *
 * @param mixed $value
 */
function mp_remote_status_sanitize(
    $value,
    string $rustdeskId,
    ?int $receivedAt = null,
    bool $currentHeartbeatCredentialPresent = false
): string
{
    $status = is_array($value) && !array_is_list($value) ? $value : [];
    $receivedAt = $receivedAt ?? time();
    $currentId = trim($rustdeskId);
    $currentIdValid = $currentId !== '' && mb_strlen($currentId) <= 32
        && preg_match('/[\x00-\x1f\x7f]/', $currentId) !== 1;
    $string = static function ($candidate, int $max): string {
        return is_scalar($candidate) ? mb_substr(trim((string)$candidate), 0, $max) : '';
    };
    $warnings = [];
    if (isset($status['config_warnings']) && is_array($status['config_warnings'])) {
        foreach (array_slice($status['config_warnings'], 0, 10) as $warning) {
            if (is_string($warning) && trim($warning) !== '') {
                $warnings[] = mb_substr(trim($warning), 0, 200);
            }
        }
    }
    $clean = [
        'installed' => !empty($status['installed']),
        'exe_path' => $string($status['exe_path'] ?? '', 260),
        'service' => $string($status['service'] ?? '', 32),
        'readiness_contract' => $string($status['readiness_contract'] ?? '', 64),
        'provision_status' => $string($status['provision_status'] ?? '', 32),
        'provision_detail' => $string($status['provision_detail'] ?? '', 300),
        'provision_at' => $string($status['provision_at'] ?? '', 40),
        'update_status' => $string($status['update_status'] ?? '', 32),
        'update_detail' => $string($status['update_detail'] ?? '', 300),
        'update_at' => $string($status['update_at'] ?? '', 40),
        'config_warnings' => $warnings,
        // Server-owned facts: these bind the Windows status and ID to this exact heartbeat.
        // An older stored ID therefore cannot remain launchable after the endpoint stops
        // reporting it, and an old healthy status cannot ride newer generic heartbeats forever.
        'status_received_at' => gmdate('Y-m-d\TH:i:s\Z', $receivedAt),
        'id_present' => $currentIdValid,
        'device_id_binding' => $currentIdValid ? hash('sha256', $currentId) : '',
        // Server-owned receipt only. Never copy the password or an agent-supplied ready flag.
        // The caller derives this boolean from the sanitized password in this exact heartbeat.
        'credential_present_current_heartbeat' => $currentHeartbeatCredentialPresent,
    ];
    if (array_key_exists('remote', $status)) {
        $remote = mp_remote_report_sanitize($status['remote'], $rustdeskId, $receivedAt);
        if ($remote !== null) $clean['remote'] = $remote;
    }

    $flags = JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE;
    $encoded = json_encode($clean, $flags);
    if (is_string($encoded) && strlen($encoded) <= MP_REMOTE_STATUS_MAX_BYTES) return $encoded;

    // The legacy root is independently bounded. If the nested contract tips the whole status over
    // the existing storage limit, omit it and close access rather than preserving an old report.
    unset($clean['remote']);
    $encoded = json_encode($clean, $flags);
    if (is_string($encoded) && strlen($encoded) <= MP_REMOTE_STATUS_MAX_BYTES) return $encoded;

    // Defensive fail-closed fallback; all copied fields above are bounded, so this is unreachable
    // unless the runtime JSON encoder itself fails.
    return '{"installed":false,"exe_path":"","service":"","readiness_contract":"","provision_status":"",'
        . '"provision_detail":"","provision_at":"","update_status":"",'
        . '"update_detail":"","update_at":"","config_warnings":[],'
        . '"status_received_at":"","id_present":false,"device_id_binding":"",'
        . '"credential_present_current_heartbeat":false}';
}

/** @param mixed $value @return array<string, mixed>|null */
function mp_remote_stored_report_parse($value): ?array
{
    if (!is_array($value) || array_is_list($value)) return null;
    $expected = ['schema', 'provider', 'observed_at', 'generation', 'artifact', 'runtime',
        'configuration', 'identity', 'network', 'received_at', 'device_id_binding'];
    if (!mp_remote_exact_keys($value, $expected)) return null;
    $agentPart = $value;
    unset($agentPart['received_at'], $agentPart['device_id_binding']);
    $clean = mp_remote_agent_report_parse($agentPart);
    if ($clean === null
        || !is_string($value['received_at']) || mp_remote_rfc3339_parse($value['received_at']) === null
        || !is_string($value['device_id_binding'])
        || preg_match('/^[0-9a-f]{64}$/D', $value['device_id_binding']) !== 1) {
        return null;
    }
    $clean['received_at'] = $value['received_at'];
    $clean['device_id_binding'] = $value['device_id_binding'];
    $canonical = json_encode($clean, JSON_UNESCAPED_SLASHES);
    return is_string($canonical) && strlen($canonical) <= MP_REMOTE_REPORT_MAX_BYTES ? $clean : null;
}

/**
 * Derive the receipt generation from both the agent's opaque generation and the server-bound ID.
 * An untrusted agent may replay its own generation string; it cannot carry a successful receipt
 * across a RustDesk ID change because the server binding changes the authorization generation.
 */
function mp_remote_authorization_generation(array $storedRemote): string
{
    $agentGeneration = $storedRemote['generation'] ?? null;
    $serverBinding = $storedRemote['device_id_binding'] ?? null;
    if (!is_string($agentGeneration) || preg_match('/^[0-9a-f]{32}$/D', $agentGeneration) !== 1
        || !is_string($serverBinding) || preg_match('/^[0-9a-f]{64}$/D', $serverBinding) !== 1) {
        return '';
    }
    return substr(hash('sha256', "milepost.remote.authorization.v1\0"
        . $agentGeneration . "\0" . $serverBinding), 0, 32);
}

function mp_remote_heartbeat_ttl(array $agent): int
{
    $heartbeat = (int)($agent['heartbeat_secs'] ?? 60);
    $heartbeat = max(30, $heartbeat > 0 ? $heartbeat : 60);
    return max(90, min(900, (int)ceil($heartbeat * 2.5)));
}

function mp_remote_agent_online(array $agent, int $now): bool
{
    $seen = mp_remote_time_parse($agent['last_seen_at'] ?? null);
    return $seen !== null && $seen <= $now + 300 && ($now - $seen) <= mp_remote_heartbeat_ttl($agent);
}

function mp_remote_credential_present(array $agent): bool
{
    if (array_key_exists('rustdesk_credential_present', $agent)) {
        $value = $agent['rustdesk_credential_present'];
        if ($value === true || $value === 1 || $value === '1') return true;
        if ($value === false || $value === 0 || $value === '0' || $value === null) return false;
        return false;
    }
    return is_string($agent['rustdesk_pass'] ?? null) && trim((string)$agent['rustdesk_pass']) !== '';
}

/** M1 authorization requires the stable Mac build that first implements the signed fact schema. */
function mp_remote_mac_version_supported(array $agent): bool
{
    $version = is_string($agent['agent_version'] ?? null) ? trim((string)$agent['agent_version']) : '';
    $registry = mp_capabilities_registry();
    $minimum = $registry[MP_REMOTE_MAC_CAPABILITY]['min_version'] ?? null;
    return is_string($minimum) && preg_match('/^\d+\.\d+\.\d+$/D', $minimum) === 1
        && preg_match('/^\d+\.\d+\.\d+$/D', $version) === 1
        && version_compare($version, $minimum, '>=');
}

/** Windows v3 readiness is valid only on the agent version that owns its relay config safely. */
function mp_remote_windows_version_supported(array $agent): bool
{
    $version = is_string($agent['agent_version'] ?? null)
        ? trim((string)$agent['agent_version']) : '';
    $requirement = mp_job_requirements()['rustdesk_refresh'] ?? null;
    $minimum = is_array($requirement)
        ? trim((string)($requirement['min_agent_version'] ?? '')) : '';
    return preg_match('/^\d+(\.\d+){1,3}$/D', $minimum) === 1
        && preg_match('/^\d+(\.\d+){1,3}$/D', $version) === 1
        && version_compare($version, $minimum, '>=');
}

/**
 * Extract only fixed, secret-free agent outcome tokens that mean RustDesk liveness is
 * active or unknowable. Never return or render arbitrary provision_detail text.
 */
function mp_remote_windows_session_deferred_outcome($detail): string
{
    if (!is_string($detail) || strlen($detail) > 300
        || preg_match('/(?:^|\s)outcome=([a-z0-9_]{1,80})(?=\s|$)/D', $detail, $match) !== 1) {
        return '';
    }
    $outcome = (string)$match[1];
    $allowed = [
        'active_or_unknown_session_deferred_installer',
        'active_session_deferred_before_config_change',
        'active_session_deferred_before_stopped_mutation',
        'active_session_deferred_before_pending_restart',
        'device_id_missing_active_session_deferred',
    ];
    return in_array($outcome, $allowed, true) ? $outcome : '';
}

/** @return array<string, string> */
function mp_remote_reason_texts(): array
{
    return [
        'unknown_platform' => 'The device platform cannot be verified.',
        'unsupported_platform' => 'Remote access is not supported on this device platform.',
        'remote_capability_missing' => 'This agent build does not advertise the required remote-access capability.',
        'agent_version_unsupported' => 'This Mac needs a supported Milepost agent build for Remote In.',
        'windows_agent_version_unsupported' => 'This Windows computer needs the current supported Milepost agent build before Remote In can be verified.',
        'agent_offline' => 'The device is not currently online.',
        'device_id_missing' => 'The remote-access device ID has not been reported.',
        'portal_credential_missing' => 'The unattended credential has not been recorded in Milepost.',
        'remote_status_missing' => 'Milepost has not received a current RustDesk status report from this computer.',
        'remote_status_malformed' => 'The current RustDesk status report was rejected. Wait for a fresh check-in.',
        'remote_status_stale' => 'The RustDesk status report is outside the current heartbeat window. Wait for the next check-in.',
        'remote_status_from_future' => 'The RustDesk status report time is invalid. Wait for a corrected check-in.',
        'device_id_not_current' => 'The saved RustDesk ID was not confirmed by the same current status report. Wait for the endpoint to report its current ID.',
        'remote_credential_not_current' => 'The endpoint did not confirm its unattended credential in this same heartbeat. Remote In stays off until verified setup reports it again.',
        'remote_service_not_running' => 'The RustDesk Windows service is not running. Milepost will retry setup; an administrator can also use the repair action.',
        'remote_readiness_contract_missing' => 'This computer has not reported the new verified private-relay readiness contract. Update or repair the Milepost agent before connecting.',
        'remote_provisioning_failed' => 'RustDesk setup failed. An administrator should use Repair remote-access credentials after the endpoint is online.',
        'remote_provisioning_degraded' => 'RustDesk setup is degraded and scheduled to retry. Remote In stays off until the endpoint reports verified ready.',
        'remote_provisioning_repair_required' => 'RustDesk found an uncertain setup state that automatic retry cannot safely change. An administrator must use Repair remote access.',
        'remote_provisioning_not_ready' => 'RustDesk setup has not reached verified ready yet. Wait for the next retry or use the administrator repair action.',
        'remote_session_may_be_active' => 'RustDesk may have a live or unknown control session, so Milepost will not interrupt it. Close any RustDesk Connection Manager or control-panel windows (or reboot), then retry Repair remote access.',
        'remote_report_missing' => 'No current remote-readiness report is available.',
        'remote_report_malformed' => 'The remote-readiness report was rejected.',
        'remote_report_stale' => 'The remote-readiness report is stale.',
        'remote_report_from_future' => 'The remote-readiness report time is invalid.',
        'device_id_binding_mismatch' => 'The reported remote identity does not match this device.',
        'artifact_missing' => 'RustDesk is not installed.',
        'artifact_architecture_unknown' => 'The installed RustDesk architecture is not verified.',
        'artifact_version_mismatch' => 'The installed RustDesk version does not match the approved version.',
        'artifact_bundle_mismatch' => 'The RustDesk bundle identity is not verified.',
        'artifact_team_mismatch' => 'The RustDesk vendor identity is not verified.',
        'artifact_signature_invalid' => 'The RustDesk signature is not valid.',
        'artifact_gatekeeper_rejected' => 'macOS has not accepted the RustDesk application.',
        'machine_service_not_running' => 'The RustDesk machine service is not running.',
        'console_session_missing' => 'No supported console-user session is active.',
        'session_server_not_running' => 'The RustDesk user-session server is not running.',
        'serving_context_mismatch' => 'RustDesk is not running in the supported user context.',
        'relay_configuration_mismatch' => 'The configured RustDesk relay does not match Milepost policy.',
        'stop_service_set' => 'RustDesk is configured to stop its background service.',
        'local_credential_not_ready' => 'The Mac has not confirmed a configured unattended credential.',
        'reported_device_id_missing' => 'The serving RustDesk process did not report a valid device ID.',
        'rendezvous_unreachable' => 'The RustDesk rendezvous service is unreachable.',
        'relay_unreachable' => 'The RustDesk relay service is unreachable.',
        'verification_receipt_missing' => 'A successful operator verification is required.',
        'verification_receipt_malformed' => 'The latest operator verification receipt is invalid.',
        'verification_receipt_tenant_mismatch' => 'The latest verification receipt belongs to another tenant.',
        'verification_receipt_agent_mismatch' => 'The latest verification receipt belongs to another device.',
        'verification_receipt_generation_mismatch' => 'The endpoint changed after its latest operator verification.',
        'verification_receipt_stale' => 'The latest operator verification has expired.',
        'last_session_failed' => 'The latest operator verification failed.',
    ];
}

function mp_remote_reason_text(string $code): string
{
    return mp_remote_reason_texts()[$code] ?? 'Remote access is not ready.';
}

/** @param array<int, string> $reasons */
function mp_remote_decision_result(
    string $state,
    bool $endpointLaunchable,
    bool $testLaunchAllowed,
    bool $launchAllowed,
    bool $credentialAllowed,
    bool $credentialEntryAllowed,
    array $reasons,
    string $generation
): array {
    return [
        'state' => $state,
        'endpoint_launchable' => $endpointLaunchable,
        'test_launch_allowed' => $testLaunchAllowed,
        'launch_allowed' => $launchAllowed,
        'credential_allowed' => $credentialAllowed,
        'credential_entry_allowed' => $credentialEntryAllowed,
        'reason_codes' => array_values(array_unique($reasons)),
        'generation' => $generation,
    ];
}

function mp_remote_receipt_action(): string
{
    return MP_REMOTE_RECEIPT_ACTION;
}

function mp_remote_receipt_detail(string $generation, string $outcome): ?string
{
    if (preg_match('/^[0-9a-f]{32}$/D', $generation) !== 1
        || !in_array($outcome, ['success', 'failed'], true)) return null;
    return 'provider=rustdesk mode=unattended_user generation=' . $generation
        . ' outcome=' . $outcome . ' source=operator';
}

/**
 * Strictly parse one audit_log row. No detail outside the fixed receipt grammar survives.
 *
 * @return array<string, mixed>
 */
function mp_remote_receipt_parse(array $row, int $tenantId, int $agentId): array
{
    $bad = static fn(string $reason): array => ['valid' => false, 'reason' => $reason];
    if ((int)($row['tenant_id'] ?? 0) !== $tenantId) return $bad('verification_receipt_tenant_mismatch');
    if ((int)($row['agent_id'] ?? 0) !== $agentId) return $bad('verification_receipt_agent_mismatch');
    if ((int)($row['user_id'] ?? 0) <= 0 || ($row['action'] ?? null) !== MP_REMOTE_RECEIPT_ACTION) {
        return $bad('verification_receipt_malformed');
    }
    $detail = $row['detail'] ?? null;
    if (!is_string($detail)
        || preg_match('/^provider=rustdesk mode=unattended_user generation=([0-9a-f]{32}) outcome=(success|failed) source=operator$/D',
            $detail, $match) !== 1) {
        return $bad('verification_receipt_malformed');
    }
    $created = mp_remote_time_parse($row['created_at'] ?? null);
    if ($created === null) return $bad('verification_receipt_malformed');
    return [
        'valid' => true,
        'reason' => '',
        'tenant_id' => $tenantId,
        'agent_id' => $agentId,
        'generation' => $match[1],
        'outcome' => $match[2],
        'created_at' => gmdate('Y-m-d\TH:i:s\Z', $created),
        'created_at_unix' => $created,
        'provider' => MP_REMOTE_PROVIDER,
        'mode' => 'unattended_user',
        'source' => 'operator',
    ];
}

/**
 * Read the latest receipt action for each requested device inside one explicit tenant boundary.
 * Invalid latest rows are returned raw so the pure decision rejects them instead of falling back
 * to an older success.
 *
 * @param array<int, int|string> $agentIds
 * @return array<int, array<string, mixed>>
 */
function mp_remote_latest_receipts(PDO $pdo, int $tenantId, array $agentIds): array
{
    if ($tenantId <= 0) return [];
    $ids = [];
    foreach ($agentIds as $candidate) {
        if ((!is_int($candidate) && !(is_string($candidate) && ctype_digit($candidate)))
            || (int)$candidate <= 0) continue;
        $ids[(int)$candidate] = (int)$candidate;
        if (count($ids) >= 250) break;
    }
    $ids = array_values($ids);
    if ($ids === []) return [];
    $marks = implode(',', array_fill(0, count($ids), '?'));
    try {
        $sql = "SELECT a.id,a.tenant_id,a.user_id,a.agent_id,a.action,a.detail,a.created_at
                  FROM audit_log a
                  JOIN (
                        SELECT agent_id,MAX(id) AS latest_id
                          FROM audit_log
                         WHERE tenant_id=? AND action=? AND agent_id IN ($marks)
                         GROUP BY agent_id
                       ) latest ON latest.latest_id=a.id AND latest.agent_id=a.agent_id
                 WHERE a.tenant_id=? AND a.action=?";
        $st = $pdo->prepare($sql);
        $st->execute(array_merge([$tenantId, MP_REMOTE_RECEIPT_ACTION], $ids,
            [$tenantId, MP_REMOTE_RECEIPT_ACTION]));
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int)($row['agent_id'] ?? 0);
            if ($id > 0 && in_array($id, $ids, true)) $out[$id] = $row;
        }
        return $out;
    } catch (Throwable $e) {
        return [];
    }
}

function mp_remote_latest_receipt(PDO $pdo, int $tenantId, int $agentId): ?array
{
    $rows = mp_remote_latest_receipts($pdo, $tenantId, [$agentId]);
    return $rows[$agentId] ?? null;
}

/**
 * Central launch/credential authorization decision. Pure: all state and the latest receipt are supplied.
 *
 * @return array{state:string,endpoint_launchable:bool,test_launch_allowed:bool,launch_allowed:bool,
 *     credential_allowed:bool,credential_entry_allowed:bool,reason_codes:array<int,string>,generation:string}
 */
function mp_remote_access_decision(
    array $agent,
    ?array $latestReceipt = null,
    ?bool $online = null,
    ?int $now = null
): array {
    $now = $now ?? time();
    $platform = mp_agent_platform($agent);
    if ($platform === 'unknown') {
        return mp_remote_decision_result('blocked', false, false, false, false, false,
            ['unknown_platform'], '');
    }
    if ($platform === 'linux') {
        return mp_remote_decision_result('blocked', false, false, false, false, false,
            ['unsupported_platform'], '');
    }

    $isOnline = $online ?? mp_remote_agent_online($agent, $now);
    $id = is_string($agent['rustdesk_id'] ?? null) ? trim((string)$agent['rustdesk_id']) : '';
    $credentialPresent = mp_remote_credential_present($agent);

    if ($platform === 'windows') {
        $reasons = [];
        if (!mp_remote_windows_version_supported($agent)) {
            $reasons[] = 'windows_agent_version_unsupported';
        }
        if (!$isOnline) $reasons[] = 'agent_offline';
        if ($id === '') $reasons[] = 'device_id_missing';

        $status = $agent['rustdesk_status_json'] ?? null;
        $statusMalformed = false;
        if (is_string($status)) {
            if (trim($status) === '') {
                $status = null;
            } else {
                $status = json_decode($status, true);
                if (!is_array($status) || array_is_list($status)) $statusMalformed = true;
            }
        } elseif ($status !== null && (!is_array($status) || array_is_list($status))) {
            $statusMalformed = true;
        }

        if ($statusMalformed) {
            $reasons[] = 'remote_status_malformed';
        } elseif ($status === null) {
            $reasons[] = 'remote_status_missing';
        } else {
            $received = mp_remote_time_parse($status['status_received_at'] ?? null);
            if ($received === null) {
                $reasons[] = 'remote_status_stale';
            } elseif ($received > $now + 300) {
                $reasons[] = 'remote_status_from_future';
            } elseif (($now - $received) > mp_remote_heartbeat_ttl($agent)) {
                $reasons[] = 'remote_status_stale';
            }

            $expectedBinding = $id === '' ? '' : hash('sha256', $id);
            $reportedBinding = $status['device_id_binding'] ?? null;
            if (($status['id_present'] ?? null) !== true
                || $expectedBinding === '' || !is_string($reportedBinding)
                || preg_match('/^[0-9a-f]{64}$/D', $reportedBinding) !== 1
                || !hash_equals($expectedBinding, $reportedBinding)) {
                $reasons[] = 'device_id_not_current';
            }

            if (($status['credential_present_current_heartbeat'] ?? null) !== true) {
                $reasons[] = 'remote_credential_not_current';
            }

            if (($status['service'] ?? null) !== 'running') {
                $reasons[] = 'remote_service_not_running';
            }
            if (($status['readiness_contract'] ?? null) !== MP_REMOTE_WINDOWS_READINESS_CONTRACT) {
                $reasons[] = 'remote_readiness_contract_missing';
            }
            $provision = $status['provision_status'] ?? null;
            if (mp_remote_windows_session_deferred_outcome(
                $status['provision_detail'] ?? null) !== '') {
                $reasons[] = 'remote_session_may_be_active';
            }
            if ($provision === 'failed') {
                $reasons[] = 'remote_provisioning_failed';
            } elseif ($provision === 'degraded') {
                $reasons[] = 'remote_provisioning_degraded';
            } elseif ($provision === 'repair_required') {
                $reasons[] = 'remote_provisioning_repair_required';
            } elseif ($provision !== 'ok') {
                $reasons[] = 'remote_provisioning_not_ready';
            }
        }
        if (!$credentialPresent) $reasons[] = 'portal_credential_missing';
        $ready = $reasons === [];
        return mp_remote_decision_result($ready ? 'ready' : 'blocked', $ready, $ready, $ready,
            $ready, false, $reasons, '');
    }

    $reasons = [];
    if (!mp_agent_supports_capability($agent, MP_REMOTE_MAC_CAPABILITY)) $reasons[] = 'remote_capability_missing';
    if (!mp_remote_mac_version_supported($agent)) $reasons[] = 'agent_version_unsupported';
    if (!$isOnline) $reasons[] = 'agent_offline';
    if ($id === '') $reasons[] = 'device_id_missing';

    $stored = $agent['rustdesk_status_json'] ?? null;
    $storedMalformed = false;
    if (is_string($stored)) {
        if (trim($stored) === '') {
            $stored = null;
        } else {
            $decoded = json_decode($stored, true);
            if (!is_array($decoded)) $storedMalformed = true;
            $stored = $decoded;
        }
    }
    $generation = '';
    $remote = null;
    if ($storedMalformed) {
        $reasons[] = 'remote_report_malformed';
    } elseif ($stored === null) {
        $reasons[] = 'remote_report_missing';
    } elseif (!is_array($stored) || array_is_list($stored)) {
        $reasons[] = 'remote_report_malformed';
    } elseif (!array_key_exists('remote', $stored)) {
        $reasons[] = 'remote_report_missing';
    } else {
        $rawRemote = $stored['remote'];
        $remote = mp_remote_stored_report_parse($rawRemote);
        if ($remote === null) {
            $reasons[] = 'remote_report_malformed';
        } else {
            $generation = mp_remote_authorization_generation($remote);
            if ($generation === '') $reasons[] = 'remote_report_malformed';
        }
    }

    if ($remote !== null) {
        $ttl = mp_remote_heartbeat_ttl($agent);
        $observed = mp_remote_time_parse($remote['observed_at']);
        $received = mp_remote_time_parse($remote['received_at']);
        if ($observed === null || $received === null) {
            $reasons[] = 'remote_report_malformed';
        } elseif ($observed > $now + 300 || $received > $now + 300) {
            $reasons[] = 'remote_report_from_future';
        } elseif (($now - $observed) > $ttl || ($now - $received) > $ttl) {
            $reasons[] = 'remote_report_stale';
        }

        $expectedBinding = $id === '' ? '' : hash('sha256', $id);
        $agentBinding = (string)($remote['identity']['device_id_binding'] ?? '');
        $serverBinding = (string)($remote['device_id_binding'] ?? '');
        $reportedIdPresent = ($remote['identity']['device_id'] ?? '') === 'present';
        if ($expectedBinding === '' || !hash_equals($expectedBinding, $serverBinding)
            || ($reportedIdPresent && !hash_equals($expectedBinding, $agentBinding))) {
            $reasons[] = 'device_id_binding_mismatch';
        }

        $facts = [
            'artifact_missing' => ($remote['artifact']['installed'] ?? '') === 'present',
            'artifact_architecture_unknown' => in_array($remote['artifact']['architecture'] ?? '', ['arm64', 'x86_64'], true),
            'artifact_version_mismatch' => ($remote['artifact']['version'] ?? '') === 'match',
            'artifact_bundle_mismatch' => ($remote['artifact']['bundle_id'] ?? '') === 'match',
            'artifact_team_mismatch' => ($remote['artifact']['team_id'] ?? '') === 'match',
            'artifact_signature_invalid' => ($remote['artifact']['signature'] ?? '') === 'valid',
            'artifact_gatekeeper_rejected' => ($remote['artifact']['gatekeeper'] ?? '') === 'accepted',
            'machine_service_not_running' => ($remote['runtime']['machine_service'] ?? '') === 'running',
            'console_session_missing' => ($remote['runtime']['session_kind'] ?? '') === 'console_user',
            'session_server_not_running' => ($remote['runtime']['session_server'] ?? '') === 'running',
            'serving_context_mismatch' => ($remote['configuration']['serving_context'] ?? '') === 'console_user',
            'relay_configuration_mismatch' => ($remote['configuration']['relay'] ?? '') === 'match',
            'stop_service_set' => ($remote['configuration']['stop_service'] ?? '') === 'clear',
            'local_credential_not_ready' => in_array($remote['configuration']['credential'] ?? '',
                ['configured_unbound', 'verified_generation'], true),
            'reported_device_id_missing' => ($remote['identity']['device_id'] ?? '') === 'present',
            'rendezvous_unreachable' => ($remote['network']['rendezvous'] ?? '') === 'reachable',
            'relay_unreachable' => ($remote['network']['relay'] ?? '') === 'reachable',
        ];
        foreach ($facts as $reason => $passes) if (!$passes) $reasons[] = $reason;
    }

    $localReasons = array_values(array_unique($reasons));
    if (!$credentialPresent) {
        $reasons[] = 'portal_credential_missing';
        $entryAllowed = $localReasons === [];
        return mp_remote_decision_result('blocked', false, false, false, false, $entryAllowed,
            $reasons, $generation);
    }
    if ($localReasons !== []) {
        return mp_remote_decision_result('blocked', false, false, false, false, false,
            $localReasons, $generation);
    }

    $receiptReason = 'verification_receipt_missing';
    $entryAllowed = false;
    if ($latestReceipt !== null) {
        $parsed = mp_remote_receipt_parse($latestReceipt, (int)($agent['tenant_id'] ?? 0), (int)($agent['id'] ?? 0));
        if (empty($parsed['valid'])) {
            $receiptReason = (string)($parsed['reason'] ?? 'verification_receipt_malformed');
        } elseif (!hash_equals($generation, (string)$parsed['generation'])) {
            $receiptReason = 'verification_receipt_generation_mismatch';
        } elseif ((int)$parsed['created_at_unix'] > $now + 300
            || ($now - (int)$parsed['created_at_unix']) > MP_REMOTE_RECEIPT_TTL_SECONDS) {
            $receiptReason = 'verification_receipt_stale';
        } elseif (($parsed['outcome'] ?? '') === 'failed') {
            $receiptReason = 'last_session_failed';
            $entryAllowed = true;
        } elseif (($parsed['outcome'] ?? '') === 'success') {
            return mp_remote_decision_result('ready', true, true, true, true, false, [], $generation);
        } else {
            $receiptReason = 'verification_receipt_malformed';
        }
    }
    // Credential disclosure is limited to the explicit controlled-test response while verification
    // is pending. Normal launch remains withheld until a matching success receipt exists.
    return mp_remote_decision_result('verification_required', true, true, false, true, $entryAllowed,
        [$receiptReason], $generation);
}
