<?php
/** Hermetic M1 remote-readiness contract tests. */
declare(strict_types=1);

require_once __DIR__ . '/../lib/remote_readiness.php';

$passes = 0;
$fails = 0;
function rr_check(bool $condition, string $name): void
{
    global $passes, $fails;
    if ($condition) { $passes++; echo "ok   - $name\n"; }
    else { $fails++; echo "FAIL - $name\n"; }
}

function rr_report(int $observedAt, string $deviceId = '123456789'): array
{
    return [
        'schema' => MP_REMOTE_SCHEMA,
        'provider' => MP_REMOTE_PROVIDER,
        'observed_at' => gmdate('Y-m-d\TH:i:s\Z', $observedAt),
        'generation' => str_repeat('a', 32),
        'artifact' => [
            'installed' => 'present', 'architecture' => 'arm64', 'version' => 'match',
            'bundle_id' => 'match', 'team_id' => 'match', 'signature' => 'valid',
            'gatekeeper' => 'accepted',
        ],
        'runtime' => [
            'machine_service' => 'running', 'session_kind' => 'console_user',
            'session_server' => 'running',
        ],
        'configuration' => [
            'serving_context' => 'console_user', 'relay' => 'match', 'stop_service' => 'clear',
            'credential' => 'configured_unbound',
        ],
        'identity' => [
            'device_id' => 'present', 'device_id_binding' => hash('sha256', $deviceId),
        ],
        'network' => ['rendezvous' => 'reachable', 'relay' => 'reachable'],
    ];
}

function rr_mac(int $now, array $remote, bool $credential = true): array
{
    return [
        'id' => 41,
        'tenant_id' => 7,
        'os_name' => 'macOS 15.6',
        'agent_version' => '0.3.0',
        'capabilities_json' => '["heartbeat_presence","inventory","macos_rustdesk_remote_in"]',
        'last_seen_at' => gmdate('Y-m-d H:i:s', $now - 5),
        'heartbeat_secs' => 60,
        'rustdesk_id' => '123456789',
        'rustdesk_credential_present' => $credential,
        'rustdesk_status_json' => json_encode(['remote' => $remote], JSON_UNESCAPED_SLASHES),
    ];
}

function rr_windows(
    int $now,
    string $deviceId = '55',
    string $service = 'running',
    string $provision = 'ok',
    bool $credential = true,
    ?int $statusReceivedAt = null,
    ?string $statusDeviceId = null,
    string $readinessContract = MP_REMOTE_WINDOWS_READINESS_CONTRACT,
    bool $currentHeartbeatCredential = true,
    string $agentVersion = '1.21.3',
    string $provisionDetail = ''
): array {
    $status = mp_remote_status_sanitize([
        'installed' => true,
        'service' => $service,
        'readiness_contract' => $readinessContract,
        'provision_status' => $provision,
        'provision_detail' => $provisionDetail,
    ], $statusDeviceId ?? $deviceId, $statusReceivedAt ?? ($now - 5), $currentHeartbeatCredential);
    return [
        'id' => 5,
        'tenant_id' => 7,
        'os_name' => 'Microsoft Windows 11 Pro',
        'agent_version' => $agentVersion,
        'capabilities_json' => '["rustdesk_remote_in"]',
        'last_seen_at' => gmdate('Y-m-d H:i:s', $now - 5),
        'heartbeat_secs' => 60,
        'rustdesk_id' => $deviceId,
        'rustdesk_credential_present' => $credential,
        'rustdesk_status_json' => $status,
    ];
}

function rr_receipt(int $createdAt, string $generation, string $outcome = 'success'): array
{
    return [
        'id' => 900,
        'tenant_id' => 7,
        'user_id' => 3,
        'agent_id' => 41,
        'action' => mp_remote_receipt_action(),
        'detail' => mp_remote_receipt_detail($generation, $outcome),
        'created_at' => gmdate('Y-m-d H:i:s', $createdAt),
    ];
}

$now = strtotime('2026-08-14T12:00:00Z');
$id = '123456789';
$raw = rr_report($now - 10, $id);
$stored = mp_remote_report_sanitize($raw, $id, $now - 5);
rr_check(is_array($stored), 'A1 valid v1 report sanitizes');
rr_check(($stored['received_at'] ?? '') === '2026-08-14T11:59:55Z'
    && ($stored['device_id_binding'] ?? '') === hash('sha256', $id),
    'A2 server receipt time and same-heartbeat ID binding are injected');
rr_check(strlen((string)json_encode($stored, JSON_UNESCAPED_SLASHES)) <= MP_REMOTE_REPORT_MAX_BYTES,
    'A3 canonical nested report remains inside 2 KiB');
rr_check(!str_contains((string)json_encode($stored), 'password-value')
    && !array_key_exists('ready', $stored), 'A4 report carries no secret or self-authorizing ready flag');

$malformed = [];
$x = $raw; $x['schema'] = 'other'; $malformed['wrong schema'] = $x;
$x = $raw; $x['provider'] = 'other'; $malformed['wrong provider'] = $x;
$x = $raw; $x['observed_at'] = 'yesterday'; $malformed['bad observed_at'] = $x;
$x = $raw; $x['observed_at'] = '2026-08-14 11:59:50'; $malformed['non-RFC3339 observed_at'] = $x;
$x = $raw; $x['generation'] = strtoupper(str_repeat('a', 32)); $malformed['non-lower generation'] = $x;
$x = $raw; $x['artifact']['installed'] = true; $malformed['non-string enum'] = $x;
$x = $raw; $x['artifact']['installed'] = 'yes'; $malformed['unknown enum'] = $x;
$x = $raw; unset($x['network']['relay']); $malformed['missing fact'] = $x;
$x = $raw; $x['network']['detail'] = 'raw error'; $malformed['extra raw fact'] = $x;
$x = $raw; $x['identity']['device_id_binding'] = str_repeat('g', 64); $malformed['bad agent binding'] = $x;
$x = $raw; unset($x['identity']['device_id_binding']); $malformed['present ID missing agent binding'] = $x;
$x = $raw; $x['identity']['device_id'] = 'missing'; $malformed['non-present ID carrying binding'] = $x;
$x = $raw; $x['extra'] = str_repeat('x', 2500); $malformed['oversized report'] = $x;
foreach ($malformed as $name => $candidate) {
    rr_check(mp_remote_report_sanitize($candidate, $id, $now) === null, "A malformed: $name");
}
rr_check(mp_remote_report_sanitize($raw, '', $now) === null
    && mp_remote_report_sanitize($raw, "bad\nid", $now) === null,
    'A5 missing/control-character top-level IDs cannot bind readiness');

foreach (['null' => null, 'string' => 'malformed', 'list' => [$raw]] as $name => $root) {
    $rootJson = mp_remote_status_sanitize($root, $id, $now);
    $rootDecoded = json_decode($rootJson, true);
    rr_check(is_array($rootDecoded) && !array_key_exists('remote', $rootDecoded)
        && strlen($rootJson) <= MP_REMOTE_STATUS_MAX_BYTES,
        "A6 present malformed $name status root stores a bounded non-ready canonical root");
}
$badNestedRoot = json_decode(mp_remote_status_sanitize(['installed' => true, 'remote' => null], $id, $now), true);
rr_check(is_array($badNestedRoot) && ($badNestedRoot['installed'] ?? false) === true
    && !array_key_exists('remote', $badNestedRoot),
    'A7 malformed present nested report preserves legacy inventory but closes readiness');
$windowsRoot = json_decode(mp_remote_status_sanitize([
    'installed' => true, 'service' => 'running',
    'readiness_contract' => MP_REMOTE_WINDOWS_READINESS_CONTRACT, 'provision_status' => 'ok',
    // An endpoint-supplied copy of the server field must not be able to authorize itself.
    'credential_present_current_heartbeat' => false,
], $id, $now - 5, true), true);
rr_check(($windowsRoot['status_received_at'] ?? '') === '2026-08-14T11:59:55Z'
    && ($windowsRoot['id_present'] ?? null) === true
    && ($windowsRoot['device_id_binding'] ?? '') === hash('sha256', $id)
    && ($windowsRoot['credential_present_current_heartbeat'] ?? null) === true,
    'A7b Windows status carries server receipt time, ID binding, and credential proof for the same heartbeat');
$spoofedCredentialReceipt = json_decode(mp_remote_status_sanitize([
    'credential_present_current_heartbeat' => true,
], $id, $now - 5, false), true);
rr_check(($spoofedCredentialReceipt['credential_present_current_heartbeat'] ?? null) === false,
    'A7c an endpoint-supplied credential-ready flag cannot override the server-owned receipt');

$mac = rr_mac($now, $stored);
$authorizationGeneration = mp_remote_authorization_generation($stored ?? []);
rr_check(preg_match('/^[0-9a-f]{32}$/D', $authorizationGeneration) === 1
    && $authorizationGeneration !== str_repeat('a', 32),
    'A8 receipt generation is server-derived rather than trusting the agent string directly');
$pending = mp_remote_access_decision($mac, null, null, $now);
rr_check($pending['state'] === 'verification_required'
    && $pending['endpoint_launchable'] && $pending['test_launch_allowed']
    && !$pending['launch_allowed'] && $pending['credential_allowed']
    && !$pending['credential_entry_allowed']
    && $pending['reason_codes'] === ['verification_receipt_missing'],
    'B1 locally ready Mac permits only a controlled test until an operator receipt exists');

$success = rr_receipt($now - 2, $authorizationGeneration);
$ready = mp_remote_access_decision($mac, $success, null, $now);
rr_check($ready['state'] === 'ready' && $ready['launch_allowed'] && $ready['credential_allowed']
    && $ready['reason_codes'] === [], 'B2 matching latest success promotes normal launch');
$failed = rr_receipt($now - 2, $authorizationGeneration, 'failed');
$retry = mp_remote_access_decision($mac, $failed, null, $now);
rr_check($retry['state'] === 'verification_required' && !$retry['launch_allowed']
    && $retry['credential_allowed'] && $retry['credential_entry_allowed']
    && $retry['reason_codes'] === ['last_session_failed'],
    'B3 latest failed test with current facts permits admin-gated correction and retest only');

$noPortalCredential = rr_mac($now, $stored, false);
$capture = mp_remote_access_decision($noPortalCredential, null, null, $now);
rr_check($capture['state'] === 'blocked' && !$capture['endpoint_launchable']
    && $capture['credential_entry_allowed']
    && $capture['reason_codes'] === ['portal_credential_missing'],
    'B4 local configured credential plus absent portal copy opens only manual capture');
$wrongTypeCredential = $noPortalCredential;
$wrongTypeCredential['rustdesk_credential_present'] = 1;
rr_check(mp_remote_access_decision($wrongTypeCredential, null, null, $now)['credential_allowed'],
    'B5 integer SQL truth is normalized as credential present');
$stringSqlCredential = $noPortalCredential;
$stringSqlCredential['rustdesk_credential_present'] = '1';
$inventedCredential = $noPortalCredential;
$inventedCredential['rustdesk_credential_present'] = 'yes';
rr_check(mp_remote_access_decision($stringSqlCredential, null, null, $now)['credential_allowed']
    && mp_remote_access_decision($inventedCredential, null, null, $now)['credential_entry_allowed'],
    'B5b string SQL truth is accepted while invented truthy values fail closed as absent');
$passFallback = $mac;
unset($passFallback['rustdesk_credential_present']);
$passFallback['rustdesk_pass'] = 'fixture-only';
rr_check(mp_remote_access_decision($passFallback, null, null, $now)['credential_allowed'],
    'B6 detail rows may derive credential presence from a nonempty stored value');

$factFailures = [
    ['artifact', 'installed', 'missing', 'artifact_missing'],
    ['artifact', 'architecture', 'unknown', 'artifact_architecture_unknown'],
    ['artifact', 'version', 'mismatch', 'artifact_version_mismatch'],
    ['artifact', 'bundle_id', 'mismatch', 'artifact_bundle_mismatch'],
    ['artifact', 'team_id', 'mismatch', 'artifact_team_mismatch'],
    ['artifact', 'signature', 'invalid', 'artifact_signature_invalid'],
    ['artifact', 'gatekeeper', 'rejected', 'artifact_gatekeeper_rejected'],
    ['runtime', 'machine_service', 'not_running', 'machine_service_not_running'],
    ['runtime', 'session_kind', 'no_console_user', 'console_session_missing'],
    ['runtime', 'session_server', 'not_running', 'session_server_not_running'],
    ['configuration', 'serving_context', 'none', 'serving_context_mismatch'],
    ['configuration', 'relay', 'mismatch', 'relay_configuration_mismatch'],
    ['configuration', 'stop_service', 'set', 'stop_service_set'],
    ['configuration', 'credential', 'missing', 'local_credential_not_ready'],
    ['identity', 'device_id', 'invalid', 'reported_device_id_missing'],
    ['network', 'rendezvous', 'unreachable', 'rendezvous_unreachable'],
    ['network', 'relay', 'unreachable', 'relay_unreachable'],
];
foreach ($factFailures as [$section, $field, $value, $reason]) {
    $candidate = $raw;
    $candidate[$section][$field] = $value;
    if ($section === 'identity' && $field === 'device_id' && $value !== 'present') {
        unset($candidate['identity']['device_id_binding']);
    }
    $candidateStored = mp_remote_report_sanitize($candidate, $id, $now - 5);
    $decision = mp_remote_access_decision(rr_mac($now, $candidateStored ?? []), null, null, $now);
    rr_check($decision['state'] === 'blocked'
        && in_array($reason, $decision['reason_codes'], true)
        && !$decision['credential_entry_allowed'], "C fact closes: $reason");
}

$noCap = $mac; $noCap['capabilities_json'] = '["heartbeat_presence","inventory","rustdesk_remote_in"]';
rr_check(in_array('remote_capability_missing', mp_remote_access_decision($noCap, null, null, $now)['reason_codes'], true),
    'D1 forged Windows RustDesk capability cannot grant Mac access');
$versionFailures = ['older' => '0.2.9', 'missing' => '', 'malformed' => 'v0.3.0'];
foreach ($versionFailures as $name => $version) {
    $candidate = $mac;
    $candidate['agent_version'] = $version;
    rr_check(in_array('agent_version_unsupported',
        mp_remote_access_decision($candidate, null, null, $now)['reason_codes'], true),
        "D1 version closes: $name");
}
$futureVersion = $mac; $futureVersion['agent_version'] = '0.3.1';
rr_check(!in_array('agent_version_unsupported',
    mp_remote_access_decision($futureVersion, null, null, $now)['reason_codes'], true),
    'D1b a later stable Mac agent satisfies the M1 floor');
$offline = $mac; $offline['last_seen_at'] = gmdate('Y-m-d H:i:s', $now - 1000);
rr_check(in_array('agent_offline', mp_remote_access_decision($offline, null, null, $now)['reason_codes'], true),
    'D2 offline Mac is blocked');
$missingId = $mac; $missingId['rustdesk_id'] = '';
rr_check(in_array('device_id_missing', mp_remote_access_decision($missingId, null, null, $now)['reason_codes'], true),
    'D3 missing current ID is blocked');
$changedId = $mac; $changedId['rustdesk_id'] = '987654321';
rr_check(in_array('device_id_binding_mismatch', mp_remote_access_decision($changedId, null, null, $now)['reason_codes'], true),
    'D4 a top-level ID change immediately invalidates both stored bindings');
$newId = '987654321';
$sameAgentGeneration = rr_report($now - 10, $newId);
$newIdStored = mp_remote_report_sanitize($sameAgentGeneration, $newId, $now - 5);
$newIdMac = rr_mac($now, $newIdStored ?? []);
$newIdMac['rustdesk_id'] = $newId;
$newIdDecision = mp_remote_access_decision($newIdMac, $success, null, $now);
rr_check($newIdDecision['state'] === 'verification_required'
    && $newIdDecision['reason_codes'] === ['verification_receipt_generation_mismatch']
    && mp_remote_authorization_generation($newIdStored ?? []) !== $authorizationGeneration,
    'D4b an internally consistent new ID cannot reuse a receipt by repeating the agent generation');
$badAgentBinding = $stored; $badAgentBinding['identity']['device_id_binding'] = hash('sha256', 'other');
rr_check(in_array('device_id_binding_mismatch', mp_remote_access_decision(rr_mac($now, $badAgentBinding), null, null, $now)['reason_codes'], true),
    'D5 a fresh server binding cannot mask a mismatched agent observation binding');

$staleObserved = mp_remote_report_sanitize(rr_report($now - 1000, $id), $id, $now - 5);
rr_check(in_array('remote_report_stale', mp_remote_access_decision(rr_mac($now, $staleObserved ?? []), null, null, $now)['reason_codes'], true),
    'D6 stale observed_at is blocked');
$staleReceipt = mp_remote_report_sanitize(rr_report($now - 10, $id), $id, $now - 1000);
rr_check(in_array('remote_report_stale', mp_remote_access_decision(rr_mac($now, $staleReceipt ?? []), null, null, $now)['reason_codes'], true),
    'D7 stale server received_at is blocked');
$future = mp_remote_report_sanitize(rr_report($now + 600, $id), $id, $now);
rr_check(in_array('remote_report_from_future', mp_remote_access_decision(rr_mac($now, $future ?? []), null, null, $now)['reason_codes'], true),
    'D8 future endpoint time is blocked');
$badStatus = $mac; $badStatus['rustdesk_status_json'] = '{';
rr_check(in_array('remote_report_malformed', mp_remote_access_decision($badStatus, null, null, $now)['reason_codes'], true),
    'D9 malformed stored JSON is blocked');
$noRemote = $mac; $noRemote['rustdesk_status_json'] = '{"installed":true}';
rr_check(in_array('remote_report_missing', mp_remote_access_decision($noRemote, null, null, $now)['reason_codes'], true),
    'D10 a reported legacy root without remote closes prior readiness');
$badStoredRemote = $stored; $badStoredRemote['network']['relay'] = ['raw'];
rr_check(in_array('remote_report_malformed', mp_remote_access_decision(rr_mac($now, $badStoredRemote), null, null, $now)['reason_codes'], true),
    'D11 nested stored type corruption is blocked');

$generationMismatch = rr_receipt($now - 2, str_repeat('b', 32));
rr_check(mp_remote_access_decision($mac, $generationMismatch, null, $now)['reason_codes']
    === ['verification_receipt_generation_mismatch'], 'E1 old-generation success cannot promote launch');
$oldReceipt = rr_receipt($now - MP_REMOTE_RECEIPT_TTL_SECONDS - 1, $authorizationGeneration);
rr_check(mp_remote_access_decision($mac, $oldReceipt, null, $now)['reason_codes']
    === ['verification_receipt_stale'], 'E2 expired success cannot promote launch');
$foreignTenant = $success; $foreignTenant['tenant_id'] = 8;
rr_check(mp_remote_access_decision($mac, $foreignTenant, null, $now)['reason_codes']
    === ['verification_receipt_tenant_mismatch'], 'E3 cross-tenant receipt is rejected');
$foreignAgent = $success; $foreignAgent['agent_id'] = 42;
rr_check(mp_remote_access_decision($mac, $foreignAgent, null, $now)['reason_codes']
    === ['verification_receipt_agent_mismatch'], 'E4 cross-agent receipt is rejected');
$badRows = [];
$x = $success; $x['user_id'] = 0; $badRows['missing operator'] = $x;
$x = $success; $x['action'] = 'remote_open'; $badRows['wrong action'] = $x;
$x = $success; $x['detail'] .= ' raw=secret'; $badRows['extra detail'] = $x;
$x = $success; $x['detail'] = str_replace('source=operator', 'source=agent', $x['detail']); $badRows['wrong source'] = $x;
$x = $success; $x['created_at'] = 'not-time'; $badRows['bad time'] = $x;
foreach ($badRows as $name => $row) {
    rr_check(mp_remote_access_decision($mac, $row, null, $now)['reason_codes']
        === ['verification_receipt_malformed'], "E malformed receipt: $name");
}
rr_check(mp_remote_receipt_detail(str_repeat('a', 32), 'success')
    === 'provider=rustdesk mode=unattended_user generation=' . str_repeat('a', 32) . ' outcome=success source=operator'
    && mp_remote_receipt_detail('BAD', 'success') === null
    && mp_remote_receipt_detail(str_repeat('a', 32), 'maybe') === null,
    'E5 receipt formatter emits only the fixed safe grammar');

$linux = $mac; $linux['os_name'] = 'Ubuntu Linux 26.04';
rr_check(mp_remote_access_decision($linux, null, true, $now)['reason_codes'] === ['unsupported_platform'],
    'F1 Linux is denied regardless of forged Mac facts');
$unknown = $mac; $unknown['os_name'] = 'FreeBSD';
rr_check(mp_remote_access_decision($unknown, null, true, $now)['reason_codes'] === ['unknown_platform'],
    'F2 unknown platform is quarantined');
$windows = rr_windows($now);
$windowsReady = mp_remote_access_decision($windows, null, null, $now);
rr_check($windowsReady['state'] === 'ready' && $windowsReady['launch_allowed']
    && $windowsReady['credential_allowed'] && $windowsReady['reason_codes'] === [],
    'F3 Windows requires and accepts current ID, running service, ready provisioning, and credential');
$windowsNoCredential = rr_windows($now, credential: false);
rr_check(mp_remote_access_decision($windowsNoCredential, null, null, $now)['reason_codes']
    === ['portal_credential_missing'],
    'F3b Windows with no portal credential cannot reach the handoff');
$windowsHistoricalCredentialOnly = rr_windows($now, currentHeartbeatCredential: false);
$historicalCredentialDecision = mp_remote_access_decision(
    $windowsHistoricalCredentialOnly, null, null, $now);
rr_check($historicalCredentialDecision['state'] === 'blocked'
    && $historicalCredentialDecision['reason_codes'] === ['remote_credential_not_current'],
    'F3c a historical stored password cannot replace same-heartbeat verified credential proof');
$legacyWindows = mp_remote_access_decision(
    rr_windows($now, readinessContract: 'windows_private_relay_v2', agentVersion: '1.21.2'),
    null, null, $now);
rr_check($legacyWindows['state'] === 'blocked'
    && in_array('remote_readiness_contract_missing', $legacyWindows['reason_codes'], true)
    && in_array('windows_agent_version_unsupported', $legacyWindows['reason_codes'], true),
    'F3d superseded 1.21.2/v2 provisioning ok cannot impersonate the 1.21.3/v3 private-relay contract');
$oldVersionV3 = mp_remote_access_decision(
    rr_windows($now, agentVersion: '1.21.2'), null, null, $now);
rr_check($oldVersionV3['state'] === 'blocked'
    && $oldVersionV3['reason_codes'] === ['windows_agent_version_unsupported']
    && str_contains(mp_remote_reason_text('windows_agent_version_unsupported'), 'Windows'),
    'F3e a synthetic 1.21.2 heartbeat cannot impersonate v3 readiness or expose the handoff');
$windows['last_seen_at'] = gmdate('Y-m-d H:i:s', $now - 1000);
rr_check(in_array('agent_offline', mp_remote_access_decision($windows, null, null, $now)['reason_codes'], true),
    'F4 offline Windows is blocked even when its last status was healthy');
$missingWindowsId = rr_windows($now, '');
rr_check(in_array('device_id_missing',
    mp_remote_access_decision($missingWindowsId, null, null, $now)['reason_codes'], true),
    'F5 Windows without a same-heartbeat ID remains unavailable');
foreach (['stopped', 'not-installed', ''] as $service) {
    $serviceDecision = mp_remote_access_decision(rr_windows($now, service: $service), null, null, $now);
    rr_check($serviceDecision['state'] === 'blocked'
        && in_array('remote_service_not_running', $serviceDecision['reason_codes'], true),
        'F6 Windows service state is not launchable: ' . ($service === '' ? 'missing' : $service));
}
$degradedWindows = mp_remote_access_decision(rr_windows($now, provision: 'degraded'), null, null, $now);
rr_check($degradedWindows['state'] === 'blocked'
    && in_array('remote_provisioning_degraded', $degradedWindows['reason_codes'], true)
    && str_contains(mp_remote_reason_text('remote_provisioning_degraded'), 'scheduled to retry'),
    'F7 retryable degraded provisioning is a visible, actionable failure');
$failedWindows = mp_remote_access_decision(rr_windows($now, provision: 'failed'), null, null, $now);
rr_check(in_array('remote_provisioning_failed', $failedWindows['reason_codes'], true),
    'F8 failed Windows provisioning is blocked');
$repairRequiredWindows = mp_remote_access_decision(
    rr_windows($now, provision: 'repair_required'), null, null, $now);
rr_check(in_array('remote_provisioning_repair_required', $repairRequiredWindows['reason_codes'], true)
    && str_contains(mp_remote_reason_text('remote_provisioning_repair_required'), 'administrator must use Repair remote access'),
    'F8b repair_required is an explicit blocked state with administrator repair guidance');
$sessionDeferredWindows = mp_remote_access_decision(rr_windows(
    $now,
    provision: 'degraded',
    provisionDetail: 'outcome=active_session_deferred_before_stopped_mutation arbitrary=DO_NOT_RENDER'
), null, null, $now);
$inventedDeferredWindows = mp_remote_access_decision(rr_windows(
    $now,
    provision: 'degraded',
    provisionDetail: 'outcome=invented_session_token arbitrary=DO_NOT_RENDER'
), null, null, $now);
rr_check(in_array('remote_session_may_be_active', $sessionDeferredWindows['reason_codes'], true)
    && !in_array('remote_session_may_be_active', $inventedDeferredWindows['reason_codes'], true)
    && str_contains(mp_remote_reason_text('remote_session_may_be_active'), 'will not interrupt')
    && str_contains(mp_remote_reason_text('remote_session_may_be_active'), 'Connection Manager')
    && !str_contains(mp_remote_reason_text('remote_session_may_be_active'), 'DO_NOT_RENDER'),
    'F8c only allowlisted session-deferred outcomes surface fixed close-or-reboot Repair guidance');
$pendingWindows = mp_remote_access_decision(rr_windows($now, provision: 'applying'), null, null, $now);
rr_check(in_array('remote_provisioning_not_ready', $pendingWindows['reason_codes'], true),
    'F9 in-progress Windows provisioning is not prematurely ready');
$staleWindows = mp_remote_access_decision(
    rr_windows($now, statusReceivedAt: $now - 1000), null, null, $now);
rr_check(in_array('remote_status_stale', $staleWindows['reason_codes'], true),
    'F10 an old healthy Windows status cannot ride a fresh generic heartbeat');
$changedWindowsId = mp_remote_access_decision(
    rr_windows($now, deviceId: '66', statusDeviceId: '55'), null, null, $now);
rr_check(in_array('device_id_not_current', $changedWindowsId['reason_codes'], true),
    'F11 a stale stored Windows ID is blocked unless the same current status confirms it');
$idAbsentWindows = rr_windows($now);
$idAbsentStatus = json_decode((string)$idAbsentWindows['rustdesk_status_json'], true);
$idAbsentStatus['id_present'] = false;
// Preserve a matching hash to prove the explicit current-heartbeat fact is independently required.
$idAbsentStatus['device_id_binding'] = hash('sha256', '55');
$idAbsentWindows['rustdesk_status_json'] = json_encode($idAbsentStatus, JSON_UNESCAPED_SLASHES);
$idAbsentDecision = mp_remote_access_decision($idAbsentWindows, null, null, $now);
rr_check($idAbsentDecision['state'] === 'blocked'
    && in_array('device_id_not_current', $idAbsentDecision['reason_codes'], true)
    && in_array('remote_service_not_running', $idAbsentDecision['reason_codes'], true) === false
    && in_array('remote_provisioning_not_ready', $idAbsentDecision['reason_codes'], true) === false,
    'F11b status id_present=false blocks a stale DB ID even when service=running and provisioning=ok');
$missingWindowsStatus = rr_windows($now);
$missingWindowsStatus['rustdesk_status_json'] = null;
rr_check(in_array('remote_status_missing',
    mp_remote_access_decision($missingWindowsStatus, null, null, $now)['reason_codes'], true),
    'F12 an online Windows device with a stored ID but no current status is blocked');

$decisionBlob = json_encode(mp_remote_access_decision($mac, $success, null, $now), JSON_UNESCAPED_SLASHES);
rr_check(is_string($decisionBlob) && !str_contains($decisionBlob, 'fixture-only')
    && !str_contains($decisionBlob, $id) && !str_contains($decisionBlob, 'raw error'),
    'G1 decision output contains no credential, device ID, or raw probe text');
rr_check(mp_remote_reason_text('invented') === 'Remote access is not ready.'
    && !str_contains(implode(' ', mp_remote_reason_texts()), 'fixture-only'),
    'G2 reason text is fixed and unknown codes fail closed');

$heartbeat = file_get_contents(__DIR__ . '/../public/api/heartbeat.php') ?: '';
$enroll = file_get_contents(__DIR__ . '/../public/api/enroll.php') ?: '';
$helper = file_get_contents(__DIR__ . '/../lib/remote_readiness.php') ?: '';
rr_check(str_contains($heartbeat, "array_key_exists('rustdesk_status', \$in)")
    && str_contains($heartbeat, "mp_remote_status_sanitize(")
    && str_contains($heartbeat, "\$rdPass !== ''")
    && str_contains($helper, "unset(\$clean['remote'])"),
    'G3 heartbeat binds current credential proof while preserving only absent legacy status and closing malformed reports');
rr_check(str_contains($heartbeat, "if (mp_agent_platform(\$agent) === 'macos') \$rdPass = '';")
    && str_contains($heartbeat, 'Windows keeps its legacy path'),
    'G3b untrusted Mac heartbeats cannot overwrite the portal-administered credential');
rr_check(str_contains($heartbeat, "'provider=rustdesk change=device_id'")
    && !str_contains($heartbeat, 'old=') && !str_contains($heartbeat, 'new='),
    'G4 RustDesk identity-change audit uses fixed hash-free detail and never concatenates IDs');
rr_check(str_contains($enroll, 'capabilities_json=NULL, rustdesk_status_json=NULL'),
    'G5 reattachment clears both old capabilities and old remote generation');
rr_check(substr_count($helper, 'tenant_id=?') >= 2 && str_contains($helper, 'MAX(id) AS latest_id')
    && str_contains($helper, 'LIMIT') === false,
    'G6 batch receipt reader scopes both query layers to one tenant and chooses latest IDs');

echo "\n" . ($fails === 0 ? "REMOTE READINESS TESTS PASSED" : "REMOTE READINESS TESTS FAILED")
    . " ($passes pass, $fails fail)\n";
exit($fails === 0 ? 0 : 1);
