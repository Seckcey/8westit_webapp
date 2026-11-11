<?php
/**
 * RustDesk-reliability portal assertions (CLI only). Run against a LOCAL throwaway
 * MariaDB (never the live DB) with a temp portal/config/config.php pointing at it —
 * see CLAUDE.md "Local test DB". Each endpoint runs in a child process via
 * run_page.php so its exit()/header() calls are contained.
 *
 *   php -d extension=pdo_mysql -d extension=mbstring portal/tests/rustdesk_reliability_test.php
 *
 * Proves (portal side):
 *   - heartbeat: empty rustdesk_pass never clobbers a stored credential; a non-empty
 *     (verified) one updates it; version/status ingest with validation + size cap
 *   - agent.php: repair + controlled-update actions are admin-only, produce the right
 *     jobs (pinned payload, no password anywhere), config-gated
 *   - remote.php: archived/non-ready Windows endpoints get a secret-free block; ready
 *     endpoints get the encoded handoff plus protected private-relay viewer guidance
 *   - api/jobs.php: the new job types round-trip the claim/report cycle
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

require __DIR__ . '/../lib/bootstrap.php';
require_once __DIR__ . '/../lib/jobs.php';

$PASS = 0; $FAIL = 0;
function ok(bool $cond, string $name): void
{
    global $PASS, $FAIL;
    if ($cond) { $PASS++; echo "  ok  $name\n"; }
    else { $FAIL++; echo "FAIL  $name\n"; }
}

/** Run a portal file in a child PHP process; returns [exitCode, stdout]. */
function run_page(string $relTarget, array $env, ?string $stdin = null): array
{
    $phpArgs = getenv('MP_TEST_PHP_ARGS') ?: '';
    $target = realpath(__DIR__ . '/../public/' . $relTarget);
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . $phpArgs . ' '
         . escapeshellarg(__DIR__ . '/run_page.php') . ' '
         . escapeshellarg($target) . ' '
         . escapeshellarg(base64_encode(json_encode($env)));
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) return [-1, ''];
    fwrite($pipes[0], $stdin ?? '');
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $code = proc_close($proc);
    if ($err !== '' && getenv('MP_TEST_VERBOSE')) fwrite(STDERR, $err);
    return [$code, $out . ($err !== '' ? "\n[stderr] $err" : '')];
}

function windows_status_fixture(
    string $deviceId,
    string $service = 'running',
    string $provision = 'ok',
    ?string $bindingId = null,
    ?int $receivedAt = null,
    string $detail = ''
): string {
    $receivedAt = $receivedAt ?? time();
    return (string)json_encode([
        'installed' => $service !== 'not-installed',
        'exe_path' => $service !== 'not-installed' ? 'C:\\Program Files\\RustDesk\\rustdesk.exe' : '',
        'service' => $service,
        'readiness_contract' => MP_REMOTE_WINDOWS_READINESS_CONTRACT,
        'provision_status' => $provision,
        'provision_detail' => $detail,
        'provision_at' => gmdate('Y-m-d\TH:i:s\Z', $receivedAt),
        'update_status' => '',
        'update_detail' => '',
        'update_at' => '',
        'config_warnings' => [],
        'status_received_at' => gmdate('Y-m-d\TH:i:s\Z', $receivedAt),
        'id_present' => true,
        'device_id_binding' => hash('sha256', $bindingId ?? $deviceId),
        'credential_present_current_heartbeat' => true,
    ], JSON_UNESCAPED_SLASHES);
}

$pdo = db();
echo "== Seed ==\n";
$pdo->exec("DELETE FROM jobs"); $pdo->exec("DELETE FROM audit_log");
$pdo->exec("DELETE FROM inventory"); $pdo->exec("DELETE FROM agents"); $pdo->exec("DELETE FROM users");
$pdo->prepare("INSERT INTO users (id, username, password_hash, full_name, role) VALUES (1,'t_admin',?, 'Test Admin','admin'), (2,'t_tech',?, 'Test Tech','tech')")
    ->execute([password_hash('x', PASSWORD_DEFAULT), password_hash('x', PASSWORD_DEFAULT)]);
$mkAgent = $pdo->prepare(
    "INSERT INTO agents (id, agent_uid, auth_token_hash, hostname, agent_version, os_name, capabilities_json,
                         rustdesk_id, rustdesk_pass, rustdesk_status_json, last_seen_at, heartbeat_secs, is_archived)
     VALUES (?,?,?,?,?,?,?,?,?,?,?,60,?)");
$mkAgent->execute([1, 'uid-online-000000000000000000000001', hash('sha256', 'tok1'), 'PC-ONLINE',  '1.21.3', 'Microsoft Windows 11 Pro', '["rustdesk_remote_in"]', '123456789', 'KEEP-ME', windows_status_fixture('123456789'), date('Y-m-d H:i:s'), 0]);
$mkAgent->execute([2, 'uid-archv-000000000000000000000002', hash('sha256', 'tok2'), 'PC-ARCHIVED','1.21.3', 'Microsoft Windows 11 Pro', '["rustdesk_remote_in"]', '999888777', 'OLDPASS', windows_status_fixture('999888777'), date('Y-m-d H:i:s'), 1]);
$mkAgent->execute([3, 'uid-offln-000000000000000000000003', hash('sha256', 'tok3'), 'PC-OFFLINE', '1.6.0', 'Microsoft Windows 11 Pro', '["rustdesk_remote_in"]', '111222333', 'OLDPASS', windows_status_fixture('111222333'), date('Y-m-d H:i:s', time() - 86400), 0]);
$mkAgent->execute([4, 'uid-faild-000000000000000000000004', hash('sha256', 'tok4'), 'PC-FAILED',  '1.21.3', 'Microsoft Windows 11 Pro', '["rustdesk_remote_in"]', '444555666', 'OLDPASS',
    windows_status_fixture('444555666', 'stopped', 'failed', null, null,
        'service not ready: RustDesk service did not reach Running in time'),
    date('Y-m-d H:i:s'), 0]);
$mkAgent->execute([5, 'uid-encod-000000000000000000000005', hash('sha256', 'tok5'), 'PC-ENCODE',  '1.21.3', 'Microsoft Windows 11 Pro', '["rustdesk_remote_in"]', '12 34', 'P', windows_status_fixture('12 34'), date('Y-m-d H:i:s'), 0]);
$mkAgent->execute([6, 'uid-macos-000000000000000000000006', hash('sha256', 'tok6'), 'MAC-CURRENT', '1.21.2', 'macOS 15', '["macos_rustdesk_remote_in"]', 'mac-device', 'P', '{"legacy_marker":"keep"}', date('Y-m-d H:i:s'), 0]);
echo "  seeded 2 users, 6 agents\n";

$ADMIN = ['uid' => 1, 'csrf' => 'testcsrf'];
$TECH  = ['uid' => 2, 'csrf' => 'testcsrf'];
$stored = fn (int $id, string $col) => $pdo->query("SELECT $col FROM agents WHERE id=$id")->fetchColumn();
$storedAgent = fn (int $id) => $pdo->query("SELECT * FROM agents WHERE id=$id")->fetch();

echo "== Heartbeat ingest (verified-only credential path) ==\n";
// 1) A fixed agent that FAILED provisioning sends rustdesk_pass:'' -> stored value kept.
[, $heartbeatOut] = run_page('api/heartbeat.php', ['method' => 'POST', 'auth' => 'tok1'], json_encode([
    'last_user' => 'u', 'local_ip' => '10.0.0.2', 'agent_version' => '1.21.3',
    'rustdesk_id' => '123456789', 'rustdesk_pass' => '',
    'rustdesk_version' => '1.4.8',
    'rustdesk_status' => ['installed' => true, 'service' => 'running', 'provision_status' => 'failed', 'provision_detail' => 'x'],
]));
$heartbeatResp = json_decode($heartbeatOut, true);
$configuredRustDesk = cfg('rustdesk', []);
ok(($heartbeatResp['rustdesk']['relay_host'] ?? null) === ($configuredRustDesk['relay_host'] ?? '')
   && ($heartbeatResp['rustdesk']['relay_key'] ?? null) === ($configuredRustDesk['relay_key'] ?? ''),
    'heartbeat repeats the configured RustDesk relay identity for restart recovery');
ok($stored(1, 'rustdesk_pass') === 'KEEP-ME', 'empty rustdesk_pass NEVER overwrites the stored credential');
ok($stored(1, 'rustdesk_version') === '1.4.8', 'rustdesk_version ingested');
$sj = json_decode((string)$stored(1, 'rustdesk_status_json'), true);
ok(is_array($sj) && ($sj['provision_status'] ?? '') === 'failed'
   && ($sj['device_id_binding'] ?? '') === hash('sha256', '123456789')
   && !empty($sj['status_received_at'])
   && ($sj['credential_present_current_heartbeat'] ?? null) === false,
    'blank current credential keeps history but stores a false same-heartbeat credential receipt');
$historicalOnlyDecision = mp_remote_access_decision((array)$storedAgent(1), null, true);
ok(!$historicalOnlyDecision['launch_allowed']
   && in_array('remote_credential_not_current', $historicalOnlyDecision['reason_codes'], true),
    'historically stored password cannot authorize a heartbeat that sent rustdesk_pass blank');

// 2) After a verified apply the agent sends the exact new password -> stored.
run_page('api/heartbeat.php', ['method' => 'POST', 'auth' => 'tok1'], json_encode([
    'agent_version' => '1.21.3',
    'rustdesk_id' => '123456789',
    'rustdesk_pass' => 'EXAMPLE_VERIFIED_PASSWORD',
    'rustdesk_status' => [
        'service' => 'running',
        'readiness_contract' => MP_REMOTE_WINDOWS_READINESS_CONTRACT,
        'provision_status' => 'ok',
    ],
]));
ok($stored(1, 'rustdesk_pass') === 'EXAMPLE_VERIFIED_PASSWORD', 'verified password stored EXACTLY as reported');
$sj = json_decode((string)$stored(1, 'rustdesk_status_json'), true);
ok(($sj['credential_present_current_heartbeat'] ?? null) === true
   && strpos((string)$stored(1, 'rustdesk_status_json'), 'EXAMPLE_VERIFIED_PASSWORD') === false
   && mp_remote_access_decision((array)$storedAgent(1), null, true)['launch_allowed'],
    'current verified password creates only a boolean status receipt and permits the complete v2 gate');

// A current Windows build that advances last_seen without a status root cannot preserve the ready
// receipt above. The stored credential remains available for recovery, but it is not current proof.
run_page('api/heartbeat.php', ['method' => 'POST', 'auth' => 'tok1'], json_encode([
    'rustdesk_id' => '123456789',
    'rustdesk_pass' => '',
]));
$sj = json_decode((string)$stored(1, 'rustdesk_status_json'), true);
$omittedStatusDecision = mp_remote_access_decision((array)$storedAgent(1), null, true);
ok($stored(1, 'rustdesk_pass') === 'EXAMPLE_VERIFIED_PASSWORD'
   && is_array($sj)
   && ($sj['credential_present_current_heartbeat'] ?? null) === false
   && ($sj['provision_status'] ?? 'X') === ''
   && !$omittedStatusDecision['launch_allowed']
   && in_array('remote_credential_not_current', $omittedStatusDecision['reason_codes'], true),
    'ready Windows v2 heartbeat followed by omitted version/status + blank pass is immediately blocked');

// 3) A present malformed status root replaces stale readiness with a bounded non-ready root.
run_page('api/heartbeat.php', ['method' => 'POST', 'auth' => 'tok1'],
    json_encode(['rustdesk_status' => 'im-a-string-not-an-object']));
$sj = json_decode((string)$stored(1, 'rustdesk_status_json'), true);
ok(is_array($sj) && ($sj['provision_status'] ?? 'X') === '' && !isset($sj['remote']),
    'present non-object rustdesk_status closes stale readiness with a canonical non-ready root');
run_page('api/heartbeat.php', ['method' => 'POST', 'auth' => 'tok1'],
    json_encode(['rustdesk_status' => ['pad' => str_repeat('x', 5000),
                                       'provision_detail' => str_repeat('y', 5000),
                                       'provision_status' => 'ok']]));
$sj = json_decode((string)$stored(1, 'rustdesk_status_json'), true);
ok(!isset($sj['pad']) && strlen((string)($sj['provision_detail'] ?? '')) === 300
   && strlen((string)$stored(1, 'rustdesk_status_json')) < 4000,
    'oversized/unknown-key rustdesk_status is whitelist-capped (junk dropped, fields bounded)');

// 4) The v2 omission rule is scoped: legacy Windows and non-Windows heartbeats keep status.
$legacyStatusBefore = (string)$stored(3, 'rustdesk_status_json');
run_page('api/heartbeat.php', ['method' => 'POST', 'auth' => 'tok3'], json_encode([
    'last_user' => 'legacy', 'agent_version' => '1.6.0',
]));
ok((string)$stored(3, 'rustdesk_status_json') === $legacyStatusBefore,
    'legacy Windows heartbeat with no status preserves its prior inventory');
$macStatusBefore = (string)$stored(6, 'rustdesk_status_json');
run_page('api/heartbeat.php', ['method' => 'POST', 'auth' => 'tok6'], json_encode([
    'last_user' => 'mac-user', 'agent_version' => '1.21.2',
]));
ok((string)$stored(6, 'rustdesk_status_json') === $macStatusBefore,
    'non-Windows heartbeat keeps its existing remote-status workflow unchanged');

// 5) Malicious nested types inside the status blob are scalarized at ingest, so the
//    render side can never hit "Array to string conversion" or print junk.
run_page('api/heartbeat.php', ['method' => 'POST', 'auth' => 'tok1'], json_encode([
    'rustdesk_status' => ['provision_status' => 'ok', 'service' => [],
                          'update_status' => ['a' => 1], 'config_warnings' => [['x'], ['a' => 1], 'real warning']],
]));
$sj = json_decode((string)$stored(1, 'rustdesk_status_json'), true);
ok(($sj['service'] ?? 'X') === '' && ($sj['update_status'] ?? 'X') === ''
   && ($sj['config_warnings'] ?? null) === ['real warning'],
    'non-scalar leaves in rustdesk_status are stripped at ingest (whitelist sanitization)');

echo "== agent.php actions (repair + controlled update) ==\n";
// The heartbeat bodies above intentionally omitted agent_version (testing key-absence),
// which blanks the column (real agents always send it) — restore for the version gate.
$pdo->exec("UPDATE agents SET agent_version='1.21.3' WHERE id=1");
$jobCount = fn (string $t) => (int)$pdo->query("SELECT COUNT(*) FROM jobs WHERE job_type='$t'")->fetchColumn();

// Repair: admin queues a rustdesk_refresh job with an EMPTY payload (password never in transit).
run_page('agent.php', ['method' => 'POST', 'get' => ['id' => 1], 'session' => $ADMIN,
    'post' => ['csrf' => 'testcsrf', 'action' => 'rustdesk_repair']]);
ok($jobCount('rustdesk_refresh') === 1, 'admin repair queues one rustdesk_refresh job');
$j = $pdo->query("SELECT * FROM jobs WHERE job_type='rustdesk_refresh'")->fetch();
ok(($j['payload'] ?? 'X') === '', 'repair job payload is EMPTY — no credential ever traverses the job queue');
run_page('agent.php', ['method' => 'POST', 'get' => ['id' => 1], 'session' => $ADMIN,
    'post' => ['csrf' => 'testcsrf', 'action' => 'rustdesk_repair']]);
ok($jobCount('rustdesk_refresh') === 1,
    'repeated admin repair reuses the queued job instead of racing a second password rotation');
$aud = (int)$pdo->query("SELECT COUNT(*) FROM audit_log WHERE action='rustdesk_repair'")->fetchColumn();
ok($aud === 2
   && (int)$pdo->query("SELECT COUNT(DISTINCT detail) FROM audit_log WHERE action='rustdesk_repair'")->fetchColumn() === 1,
    'initial and deduplicated repair requests audit the same canonical job without sensitive detail');

// Tech is blocked.
run_page('agent.php', ['method' => 'POST', 'get' => ['id' => 1], 'session' => $TECH,
    'post' => ['csrf' => 'testcsrf', 'action' => 'rustdesk_repair']]);
ok($jobCount('rustdesk_refresh') === 1, 'tech repair attempt creates NO job (admin-only)');

// Controlled update: admin + config enabled -> pinned payload.
run_page('agent.php', ['method' => 'POST', 'get' => ['id' => 1], 'session' => $ADMIN,
    'post' => ['csrf' => 'testcsrf', 'action' => 'rustdesk_update']]);
ok($jobCount('rustdesk_update') === 1, 'admin update queues one rustdesk_update job');
$j = $pdo->query("SELECT * FROM jobs WHERE job_type='rustdesk_update'")->fetch();
$pl = json_decode((string)($j['payload'] ?? ''), true) ?: [];
ok(($pl['version'] ?? '') === '1.4.9' && str_starts_with((string)($pl['url'] ?? ''), 'https://')
   && strlen((string)($pl['sha256'] ?? '')) === 64,
    'update payload pins version + https url + SHA-256 from admin config');
ok(stripos((string)$j['payload'], 'pass') === false, 'update payload contains no password material');

// Tech blocked; kill-switch off blocked.
run_page('agent.php', ['method' => 'POST', 'get' => ['id' => 1], 'session' => $TECH,
    'post' => ['csrf' => 'testcsrf', 'action' => 'rustdesk_update']]);
ok($jobCount('rustdesk_update') === 1, 'tech update attempt creates NO job (admin-only)');
run_page('agent.php', ['method' => 'POST', 'get' => ['id' => 1], 'session' => $ADMIN,
    'post' => ['csrf' => 'testcsrf', 'action' => 'rustdesk_update'],
    'env' => ['MP_TEST_RDUPD' => 'off']]);
ok($jobCount('rustdesk_update') === 1, 'update with rustdesk_update.enabled=false creates NO job (kill-switch)');

echo "== Controlled-update 1.6.0 and verified-repair 1.21.3 gates (server-side) ==\n";
require __DIR__ . '/../lib/rustdesk.php';
ok(!rustdesk_agent_supported(null) && !rustdesk_agent_supported(''), 'missing/empty agent version rejected');
ok(!rustdesk_agent_supported('garbage') && !rustdesk_agent_supported('1.6.0-beta') && !rustdesk_agent_supported('v1.6.0'),
    'malformed versions rejected');
ok(!rustdesk_agent_supported('1.5.0'), '1.5.0 rejected');
ok(!rustdesk_agent_supported('1.5.99'), '1.5.99 rejected');
ok(rustdesk_agent_supported('1.6.0'), '1.6.0 accepted');
ok(rustdesk_agent_supported('1.6.1') && rustdesk_agent_supported('1.7.2')
   && rustdesk_agent_supported('1.10.0') && rustdesk_agent_supported('2.0'),
    'newer versions accepted (incl. 1.10.0 > 1.6.0 numerically)');
ok(!rustdesk_readiness_repair_supported(null)
   && !rustdesk_readiness_repair_supported('1.21.2')
   && rustdesk_readiness_repair_supported('1.21.3')
   && rustdesk_readiness_repair_supported('2.0'),
    'verified repair separately requires the 1.21.3 private-relay readiness contract');

echo "== Agent endpoint gates: 1.6.0 update, 1.21.3 verified repair (agent #3) ==\n";
$a3jobs = fn () => (int)$pdo->query("SELECT COUNT(*) FROM jobs WHERE agent_id=3")->fetchColumn();
$setVer = $pdo->prepare("UPDATE agents SET agent_version=? WHERE id=3");
foreach (['', 'garbage', '1.5.0', '1.5.99'] as $badVer) {
    $setVer->execute([$badVer]);
    run_page('agent.php', ['method' => 'POST', 'get' => ['id' => 3], 'session' => $ADMIN,
        'post' => ['csrf' => 'testcsrf', 'action' => 'rustdesk_repair']]);
    run_page('agent.php', ['method' => 'POST', 'get' => ['id' => 3], 'session' => $ADMIN,
        'post' => ['csrf' => 'testcsrf', 'action' => 'rustdesk_update']]);
}
ok($a3jobs() === 0, 'repair AND update refused for missing/malformed/1.5.0/1.5.99 — zero job rows created');
$setVer->execute(['1.21.2']);
run_page('agent.php', ['method' => 'POST', 'get' => ['id' => 3], 'session' => $ADMIN,
    'post' => ['csrf' => 'testcsrf', 'action' => 'rustdesk_repair']]);
ok((int)$pdo->query("SELECT COUNT(*) FROM jobs WHERE agent_id=3 AND job_type='rustdesk_refresh'")->fetchColumn() === 0,
    '1.21.2 repair is refused because it cannot satisfy the v3 readiness contract');
$setVer->execute(['1.6.0']);
run_page('agent.php', ['method' => 'POST', 'get' => ['id' => 3], 'session' => $ADMIN,
    'post' => ['csrf' => 'testcsrf', 'action' => 'rustdesk_update']]);
ok((int)$pdo->query("SELECT COUNT(*) FROM jobs WHERE agent_id=3 AND job_type='rustdesk_update'")->fetchColumn() === 1,
    'legacy 1.6.0 controlled RustDesk update support remains available');
$setVer->execute(['1.21.3']);
run_page('agent.php', ['method' => 'POST', 'get' => ['id' => 3], 'session' => $ADMIN,
    'post' => ['csrf' => 'testcsrf', 'action' => 'rustdesk_repair']]);
run_page('agent.php', ['method' => 'POST', 'get' => ['id' => 3], 'session' => $ADMIN,
    'post' => ['csrf' => 'testcsrf', 'action' => 'rustdesk_update']]);
ok((int)$pdo->query("SELECT COUNT(*) FROM jobs WHERE agent_id=3 AND job_type='rustdesk_refresh'")->fetchColumn() === 1
   && (int)$pdo->query("SELECT COUNT(*) FROM jobs WHERE agent_id=3 AND job_type='rustdesk_update'")->fetchColumn() === 2,
    '1.21.3 is accepted for verified repair and the existing controlled update action');
$setVer->execute(['1.21.2']);
[, $html] = run_page('agent.php', ['method' => 'GET', 'get' => ['id' => 3], 'session' => $ADMIN]);
ok(strpos($html, 'Update the Milepost agent on this computer first') !== false
   && strpos($html, 'Repair remote access') === false,
    '1.21.2 device page explains the 1.21.3 upgrade requirement instead of offering destructive repair');
$setVer->execute(['1.21.3']);
$pdo->exec("DELETE FROM jobs WHERE agent_id=3");
$pdo->exec("UPDATE agents SET capabilities_json='[]' WHERE id=3");
[, $html] = run_page('agent.php', ['method' => 'GET', 'get' => ['id' => 3], 'session' => $ADMIN]);
run_page('agent.php', ['method' => 'POST', 'get' => ['id' => 3], 'session' => $ADMIN,
    'post' => ['csrf' => 'testcsrf', 'action' => 'rustdesk_repair']]);
ok(strpos($html, 'has not reported the remote-access capability') !== false
   && strpos($html, 'Repair remote access') === false
   && $a3jobs() === 0,
    'agent 1.21.3 without the advertised capability gets useful repair guidance and no job');
$pdo->exec("UPDATE agents SET capabilities_json='[\"rustdesk_remote_in\"]' WHERE id=3");

echo "== agent.php render (status visibility + gating) ==\n";
[, $html] = run_page('agent.php', ['method' => 'GET', 'get' => ['id' => 4], 'session' => $ADMIN]);
ok(strpos($html, 'setup failed') !== false || strpos($html, 'credential setup') !== false,
    'failed provisioning is VISIBLE to the administrator on the device page');
ok(strpos($html, 'Repair remote access') !== false, 'admin sees the Repair button');
ok(strpos($html, '>Remote In</a>') === false && strpos($html, "Remote access isn't ready on this computer") !== false
   && strpos($html, 'RustDesk setup failed.') !== false && strpos($html, '>Connect</a>') === false,
    'failed provisioning withholds the Windows Remote In action and explains why under the page head');
[, $html] = run_page('agent.php', ['method' => 'GET', 'get' => ['id' => 4], 'session' => $TECH]);
ok(strpos($html, 'Repair remote access') === false, 'tech does NOT see the Repair button');
[, $html] = run_page('agent.php', ['method' => 'GET', 'get' => ['id' => 1], 'session' => $ADMIN]);
ok(strpos($html, 'Update RustDesk to 1.4.9') !== false,
    'admin sees the pinned update button when version differs from target');

echo "== Visible-by-default outcomes (banners outside Advanced details) ==\n";
// The repair action must live INSIDE the failure banner (before the collapsed details block).
[, $html] = run_page('agent.php', ['method' => 'GET', 'get' => ['id' => 4], 'session' => $ADMIN]);
$btnPos = strpos($html, 'Repair remote access');
$advPos = strpos($html, 'mp-adv');
ok($btnPos !== false && $advPos !== false && $btnPos < $advPos,
    'repair action renders inside the visible failure banner, not only in Advanced details');
ok(strpos($html, 'must be online') !== false,
    'repair copy states the endpoint must be online (next check-in)');
$setAnyStatus = $pdo->prepare("UPDATE agents SET rustdesk_status_json=? WHERE id=?");
$setAnyStatus->execute([windows_status_fixture('444555666', 'not-installed', 'degraded', null, null,
    'optional provisioning failed; bounded retry scheduled'), 4]);
[, $html] = run_page('agent.php', ['method' => 'GET', 'get' => ['id' => 4], 'session' => $ADMIN]);
ok(strpos($html, 'degraded and retrying') !== false
   && strpos($html, 'automatic retry scheduled') !== false
   && strpos($html, 'Repair remote access') !== false
   && strpos($html, '>Remote In</a>') === false,
    'DEGRADED provisioning is a visible retryable failure and never a ready Remote In state');
$pdo->exec("UPDATE agents SET rustdesk_id='' WHERE id=4");
[, $html] = run_page('agent.php', ['method' => 'GET', 'get' => ['id' => 4], 'session' => $ADMIN]);
ok(strpos($html, 'Repair remote access') !== false
   && strpos($html, '<dt>Remote-access ID</dt><dd>not reported</dd>') !== false
   && strpos($html, '<dt>Remote-access ID</dt><dd>reported; withheld') === false,
    'new endpoint with no RustDesk ID says not reported and offers the admin repair action');
$pdo->exec("UPDATE agents SET rustdesk_id='444555666' WHERE id=4");
$setAnyStatus->execute([windows_status_fixture('444555666', 'running', 'repair_required', null, null,
    'configuration mutation could not be proven; repair required'), 4]);
[, $html] = run_page('agent.php', ['method' => 'GET', 'get' => ['id' => 4], 'session' => $ADMIN]);
ok(strpos($html, 'waiting for administrator repair') !== false
   && strpos($html, 'automatic retry cannot safely change this state') !== false
   && strpos($html, 'Repair remote access') !== false
   && strpos($html, 'Repair remote access') < strpos($html, 'mp-adv'),
    'repair_required has explicit copy and a prominent administrator repair action');
$setAnyStatus->execute([windows_status_fixture('444555666', 'stopped', 'failed', null, null,
    'service not ready: RustDesk service did not reach Running in time'), 4]);
// Postponed update -> visible info banner before the details block.
$setStatus = $pdo->prepare("UPDATE agents SET rustdesk_status_json=? WHERE id=5");
$setStatus->execute([json_encode(['provision_status' => 'ok', 'update_status' => 'postponed',
    'update_detail' => 'Update postponed because a remote session is active. Nothing was changed; retry later.'])]);
[, $html] = run_page('agent.php', ['method' => 'GET', 'get' => ['id' => 5], 'session' => $ADMIN]);
$banPos = strpos($html, 'nothing was changed');
ok($banPos !== false && strpos($html, 'postponed</b>') !== false && $banPos < strpos($html, 'mp-adv'),
    'POSTPONED update shows a plain-English banner before Advanced details');
// Failed update -> visible warning banner before the details block.
$setStatus->execute([json_encode(['provision_status' => 'ok', 'update_status' => 'failed',
    'update_detail' => 'expected 1.4.9 but installed version is 1.4.8 (was 1.4.8)'])]);
[, $html] = run_page('agent.php', ['method' => 'GET', 'get' => ['id' => 5], 'session' => $ADMIN]);
$banPos = strpos($html, 'did not complete');
ok($banPos !== false && $banPos < strpos($html, 'mp-adv'),
    'FAILED update shows a warning banner before Advanced details');
// Transient credential states get accurate copy (never the misleading 1.6.0 message).
$setStatus->execute([json_encode(['provision_status' => 'applying'])]);
[, $html] = run_page('agent.php', ['method' => 'GET', 'get' => ['id' => 5], 'session' => $ADMIN]);
ok(strpos($html, 'configuring and verifying') !== false && strpos($html, 'agent 1.6.0+ required') === false,
    "'applying' shows in-progress copy, not the agent-upgrade message");
$setStatus->execute([json_encode(['provision_status' => 'interrupted'])]);
[, $html] = run_page('agent.php', ['method' => 'GET', 'get' => ['id' => 5], 'session' => $ADMIN]);
ok(strpos($html, 'safely retries') !== false && strpos($html, 'agent 1.6.0+ required') === false,
    "'interrupted' shows will-retry copy, not the agent-upgrade message");
$setAnyStatus->execute([windows_status_fixture('123456789'), 1]);
$setAnyStatus->execute([windows_status_fixture('111222333'), 3]);
$setAnyStatus->execute([windows_status_fixture('444555666', 'stopped', 'failed', null, null,
    'service not ready: RustDesk service did not reach Running in time'), 4]);
$setAnyStatus->execute([windows_status_fixture('12 34'), 5]);

echo "== remote.php guard (archived / offline / service / ID / ready handoff) ==\n";
[, $html] = run_page('remote.php', ['method' => 'GET', 'get' => ['id' => 2], 'session' => $ADMIN]);
ok(strpos($html, 'Agent not found.') !== false && strpos($html, '999888777') === false,
    'ARCHIVED endpoint: 404, no Remote Session page, ID not exposed');
[, $html] = run_page('remote.php', ['method' => 'GET', 'get' => ['id' => 3], 'session' => $ADMIN]);
ok(strpos($html, 'device is not currently online') !== false
   && strpos($html, '111222333') === false
   && strpos($html, 'OLDPASS') === false
   && strpos($html, 'rustdesk://') === false,
    'OFFLINE endpoint receives a secret-free blocked page, not a risky launch warning');
[, $html] = run_page('remote.php', ['method' => 'GET', 'get' => ['id' => 4], 'session' => $ADMIN]);
ok(strpos($html, 'RustDesk setup failed') !== false
   && strpos($html, 'RustDesk Windows service is not running') !== false
   && strpos($html, '444555666') === false
   && strpos($html, 'OLDPASS') === false
   && strpos($html, 'rustdesk://') === false,
    'FAILED provisioning and stopped service block the handoff without exposing stored values');
[, $html] = run_page('remote.php', ['method' => 'GET', 'get' => ['id' => 1], 'session' => $ADMIN]);
ok(strpos($html, 'rustdesk://123456789') !== false, 'launch URI built from the device ID');
ok(strpos($html, 'EXAMPLE_VERIFIED_PASSWORD') !== false,
    'ready Windows handoff includes the stored unattended credential');
ok(strpos($html, 'manually installed RustDesk viewer') !== false
   && strpos($html, 'public network by default') !== false
   && strpos($html, 'protected 8 West RustDesk viewer configuration') !== false,
    'ready handoff explains why an unconfigured manual viewer reports private IDs offline');
[, $html] = run_page('remote.php', ['method' => 'GET', 'get' => ['id' => 5], 'session' => $ADMIN]);
ok(strpos($html, 'rustdesk://12%2034') !== false, 'launch URI is rawurlencoded (space -> %20-style escape)');
$setAnyStatus->execute([windows_status_fixture('12 34', 'running', 'ok', 'OLD 12 34'), 5]);
[, $html] = run_page('remote.php', ['method' => 'GET', 'get' => ['id' => 5], 'session' => $ADMIN]);
ok(strpos($html, 'was not confirmed by the same current status report') !== false
   && strpos($html, '12 34') === false
   && strpos($html, '>P</code>') === false
   && strpos($html, 'rustdesk://') === false,
    'stale stored ID is explained but withheld with its credential and launch URI');
$remoteSource = file_get_contents(__DIR__ . '/../public/remote.php') ?: '';
ok(strpos($remoteSource, "cfg('rustdesk'") === false
   && strpos($remoteSource, 'relay_key') === false,
    'viewer guidance never reads or embeds the protected relay key');

echo "== api/jobs.php round-trip for the new job types ==\n";
// A repair can become incompatible after it was queued. Poll claim locks the current agent
// version/capabilities, expires the repair before selecting a payload, and returns no job.
$downgradeJobId = mp_job_insert(
    $pdo, 3, 1, 'rustdesk_refresh', 'DOWNGRADE_PAYLOAD_MUST_NOT_BE_EXPOSED', ['status' => 'queued']
);
$pdo->exec("UPDATE agents SET agent_version='1.21.2' WHERE id=3");
[, $downgradeOut] = run_page('api/jobs.php', ['method' => 'GET', 'auth' => 'tok3']);
$downgradeClaim = json_decode($downgradeOut, true);
$downgradeRow = $pdo->query("SELECT status, output FROM jobs WHERE id=$downgradeJobId")->fetch();
ok(($downgradeClaim['job'] ?? null) === null
   && ($downgradeRow['status'] ?? '') === 'expired'
   && strpos($downgradeOut, 'DOWNGRADE_PAYLOAD_MUST_NOT_BE_EXPOSED') === false,
    'downgrade before poll claim terminalizes RustDesk repair without exposing its payload');

$pdo->exec("DELETE FROM jobs WHERE agent_id=3");
$pdo->exec("UPDATE agents SET agent_version='1.21.3', capabilities_json='[\"rustdesk_remote_in\"]' WHERE id=3");
$capabilityJobId = mp_job_insert(
    $pdo, 3, 1, 'rustdesk_refresh', 'CAPABILITY_PAYLOAD_MUST_NOT_BE_EXPOSED', ['status' => 'queued']
);
$pdo->exec("UPDATE agents SET agent_version='1.21.3', capabilities_json='[]' WHERE id=3");
[, $capabilityOut] = run_page('api/jobs.php', ['method' => 'GET', 'auth' => 'tok3']);
$capabilityClaim = json_decode($capabilityOut, true);
$capabilityStatus = $pdo->query("SELECT status FROM jobs WHERE id=$capabilityJobId")->fetchColumn();
ok(($capabilityClaim['job'] ?? null) === null
   && $capabilityStatus === 'expired'
   && strpos($capabilityOut, 'CAPABILITY_PAYLOAD_MUST_NOT_BE_EXPOSED') === false,
    'cleared capability before poll claim terminalizes RustDesk repair without exposing its payload');
$pdo->exec("DELETE FROM jobs WHERE agent_id=3");
$pdo->exec("UPDATE agents SET capabilities_json='[\"rustdesk_remote_in\"]' WHERE id=3");

[, $out] = run_page('api/jobs.php', ['method' => 'GET', 'auth' => 'tok1']);
$claim = json_decode($out, true);
ok(($claim['job']['job_type'] ?? '') === 'rustdesk_refresh', 'agent claims the rustdesk_refresh job via poll');
$rid = (int)($claim['job']['id'] ?? 0);
[, $badStatusOut] = run_page('api/jobs.php', ['method' => 'POST', 'auth' => 'tok1'], json_encode([
    'job_id' => $rid, 'status' => 'garbage', 'exit_code' => 0, 'output' => 'must not persist',
]));
$badStatus = json_decode($badStatusOut, true);
ok(($badStatus['ok'] ?? true) === false
   && $pdo->query("SELECT status FROM jobs WHERE id=$rid")->fetchColumn() === 'running',
    'poll result endpoint rejects an unknown status without mutating the job');
[, $badExitOut] = run_page('api/jobs.php', ['method' => 'POST', 'auth' => 'tok1'], json_encode([
    'job_id' => $rid, 'status' => 'done', 'exit_code' => 'garbage', 'output' => 'must not persist',
]));
$badExit = json_decode($badExitOut, true);
ok(($badExit['ok'] ?? true) === false
   && $pdo->query("SELECT status FROM jobs WHERE id=$rid")->fetchColumn() === 'running',
    'poll result endpoint rejects a non-integer exit code without inventing done/0');
run_page('api/jobs.php', ['method' => 'POST', 'auth' => 'tok1'], json_encode([
    'job_id' => $rid, 'status' => 'done', 'exit_code' => 0,
    'output' => 'New permanent password applied and verified (applied (daemon ack + config verified)).']));
ok($pdo->query("SELECT status FROM jobs WHERE id=$rid")->fetchColumn() === 'done',
    'rustdesk_refresh result recorded (done)');
[, $out] = run_page('api/jobs.php', ['method' => 'GET', 'auth' => 'tok1']);
$claim = json_decode($out, true);
ok(($claim['job']['job_type'] ?? '') === 'rustdesk_update', 'agent claims the rustdesk_update job via poll');
$uid2 = (int)($claim['job']['id'] ?? 0);
run_page('api/jobs.php', ['method' => 'POST', 'auth' => 'tok1'], json_encode([
    'job_id' => $uid2, 'status' => 'error', 'exit_code' => 1,
    'output' => 'RustDesk update: expected 1.4.9 but installed version is 1.4.8 (was 1.4.8) ...']));
ok($pdo->query("SELECT status FROM jobs WHERE id=$uid2")->fetchColumn() === 'error',
    'failed update reports an actionable error status');

echo "== capability heartbeat absence vs explicit empty ==\n";
ok($stored(1, 'capabilities_json') === '["rustdesk_remote_in"]',
    'heartbeats that omit capabilities preserve the prior advertised set');
run_page('api/heartbeat.php', ['method' => 'POST', 'auth' => 'tok1'], json_encode(['capabilities' => []]));
ok($stored(1, 'capabilities_json') === '[]',
    'an explicit empty capability report clears the prior advertised execution surface');

echo "\n" . ($FAIL === 0 ? "ALL $PASS PORTAL ASSERTIONS PASSED" : "$FAIL FAILED / $PASS passed") . "\n";
exit($FAIL === 0 ? 0 : 1);
