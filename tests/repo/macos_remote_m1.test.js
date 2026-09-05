'use strict';

/** M1 portal integration guard: one readiness verdict, receipt-bound launch, and secret-free GETs. */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const REMOTE = read('portal/public/remote.php');
const READINESS = read('portal/lib/remote_readiness.php');
const CI = read('.github/workflows/ci.yml');
const RENDER = read('portal/lib/render.php');
const AGENT = read('portal/public/agent.php');
const STATUS = read('portal/public/status.php');
const INDEX = read('portal/public/computers.php');
const CLIENT = read('portal/public/client.php');
const WORK_QUEUE = read('portal/public/work_queue.php');
const CLIENT_LIB = read('portal/lib/client_dashboard.php');
const EVENTS = read('portal/lib/activity_events.php');
const HEARTBEAT = read('portal/public/api/heartbeat.php');
const M1_DOC = read('docs/MACOS_REMOTE_READINESS_M1.md');
const MAC_README = read('agent-mac/README.md');
const MAC_RUSTDESK = read('agent-mac/rustdesk.go');
const MAC_UNINSTALL = read('agent-mac/uninstall.sh');

test('Mac GET is secret-free while Windows direct handoff honors central current readiness', () => {
  const post = REMOTE.indexOf("if ($method === 'POST')");
  const get = REMOTE.indexOf('// Resolve GET from a fresh tenant-owned row.');
  const macGet = REMOTE.indexOf('// macOS GET emits no endpoint secret.');
  assert.ok(post > 0 && get > post && macGet > get, 'POST, Windows GET, and Mac GET boundaries must remain obvious');
  const getBlock = REMOTE.slice(macGet);
  for (const secretSurface of ["['rustdesk_id']", "['rustdesk_pass']", 'rustdesk://', 'mp_remote_page_render_handoff(']) {
    assert.ok(!getBlock.includes(secretSurface), `Mac GET renderer must not contain ${secretSurface}`);
  }
  const calls = [...REMOTE.matchAll(/mp_remote_page_render_handoff\(/g)].map((m) => m.index);
  assert.equal(calls.length, 4, 'one definition, two Mac POST calls, and one Windows GET call expected');
  assert.ok(calls.slice(1, 3).every((offset) => offset > post && offset < get),
    'both Mac credential/URI responses must be reached only inside the POST boundary');
  assert.ok(calls[3] > get && calls[3] < macGet && /if \(\$remotePlatform === 'windows'\)/.test(REMOTE.slice(get, macGet)),
    'the only direct GET handoff must remain inside the explicit Windows branch');
  const windowsGet = REMOTE.slice(get, macGet);
  assert.match(windowsGet, /mp_remote_page_find_agent\(\$pdo, \$tenantId, \$id, true\)[\s\S]*mp_remote_access_decision\([\s\S]*empty\(\$lockedDecision\['launch_allowed'\]\) \|\| empty\(\$lockedDecision\['credential_allowed'\]\)/,
    'Windows GET must re-fetch and decide from a tenant-owned locked row immediately before disclosure');
  assert.match(windowsGet, /audit\([\s\S]*remote_open[\s\S]*\$pdo->commit\(\)[\s\S]*mp_remote_page_render_handoff\(\$user, \$lockedAgent, \$lockedDecision/,
    'the locked Windows snapshot must be the exact row audited and handed off');
  assert.match(windowsGet, /empty\(\$decision\['launch_allowed'\]\) \|\| empty\(\$decision\['credential_allowed'\]\)/,
    'Windows GET must block before handoff unless the central verdict permits launch and credential');
  assert.match(windowsGet, /Milepost withheld the launch and stored credential/);
  assert.match(windowsGet, /mp_remote_reason_text\(\(string\)\$reasonCode\)/,
    'blocked Windows GET must render actionable fixed reason text');
  assert.match(REMOTE, /\$authorized = \$verificationTest[\s\S]*test_launch_allowed[\s\S]*launch_allowed[\s\S]*credential_allowed/,
    'the credential renderer itself must fail closed if a caller bypasses the route branch');
});

test('Windows readiness requires same-heartbeat ID presence, freshness, running service, and ready provisioning', () => {
  assert.match(READINESS, /'status_received_at' => gmdate\(/,
    'heartbeat sanitization must stamp status receipt time server-side');
  assert.match(READINESS, /'id_present' => \$currentIdValid/,
    'heartbeat sanitization must derive current ID presence from this heartbeat, not stored DB state');
  assert.match(READINESS, /'device_id_binding' => \$currentIdValid \? hash\('sha256', \$currentId\) : ''/,
    'heartbeat sanitization must bind the current ID without storing a second raw copy');
  assert.match(READINESS, /\(\$status\['id_present'\] \?\? null\) !== true[\s\S]*hash_equals\(\$expectedBinding, \$reportedBinding\)/,
    'id_present=false must close stale stored-ID launch even if a matching hash is present');
  assert.match(READINESS, /\(\$status\['service'\] \?\? null\) !== 'running'/);
  assert.match(READINESS, /MP_REMOTE_WINDOWS_READINESS_CONTRACT = 'windows_private_relay_v3'[\s\S]*\$status\['readiness_contract'\]/,
    'legacy provisioning ok must not impersonate the new relay/service/credential/ID proof contract');
  assert.match(READINESS, /function mp_remote_windows_version_supported[\s\S]*mp_job_requirements\(\)\['rustdesk_refresh'\][\s\S]*min_agent_version/,
    'Windows readiness derives the fixed-agent floor from the shared repair-job contract');
  assert.match(READINESS, /!mp_remote_windows_version_supported\(\$agent\)[\s\S]*windows_agent_version_unsupported/,
    'a v3-shaped status from an older Windows agent remains blocked');
  assert.match(READINESS, /\$provision !== 'ok'/);
  assert.match(READINESS, /function mp_remote_windows_session_deferred_outcome[\s\S]*active_session_deferred_before_stopped_mutation/,
    'only fixed session-deferred outcome tokens can influence Windows readiness copy');
  assert.match(READINESS, /remote_session_may_be_active'[\s\S]*Connection Manager[\s\S]*retry Repair/,
    'the block tells an administrator how to release the conservative liveness gate');
  assert.match(READINESS, /\(\$now - \$received\) > mp_remote_heartbeat_ttl\(\$agent\)/,
    'a formerly healthy status must expire inside the endpoint heartbeat window');
});

test('viewer guidance explains private relay setup without reading or embedding its protected key', () => {
  assert.match(REMOTE, /manually installed RustDesk viewer uses RustDesk’s public network by default/);
  assert.match(REMOTE, /protected[\s\S]*viewer profile \(ID server, relay server, and public key\)/);
  assert.doesNotMatch(REMOTE, /relay_key|cfg\(['"]rustdesk['"]/,
    'the handoff may name the protected profile but must not read or render its key');
});

test('credential and test responses are private, non-cacheable, and no-referrer', () => {
  assert.match(RENDER, /Cache-Control: no-store, private, max-age=0/);
  assert.match(RENDER, /Referrer-Policy: no-referrer/);
  assert.match(RENDER, /Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline';[\s\S]*connect-src 'none'/,
    'secret-bearing responses must replace the normal Westy-authorizing CSP with a self-only policy');
  assert.match(RENDER, /function layout_footer\(bool \$sensitiveResponse = false\)[\s\S]*if \(!\$sensitiveResponse\)[\s\S]*westy_bubble_render/,
    'the sensitive footer must suppress Westy and its cross-origin layout script');
  assert.match(REMOTE, /layout_header\([\s\S]*?\$user,[\s\S]*?true,[\s\S]*?true[\s\S]*?\);/,
    'secret-bearing renderer must opt into sensitive response headers');
  assert.match(REMOTE, /mp_remote_page_render_handoff[\s\S]*?layout_footer\(true\);/,
    'the only secret-bearing renderer must explicitly select the minimal sensitive footer');
  const macGet = REMOTE.slice(REMOTE.indexOf('// macOS GET emits no endpoint secret.'));
  assert.match(macGet, /layout_header\([\s\S]*?\$user,[\s\S]*?true,[\s\S]*?true[\s\S]*?\);/,
    'the Mac setup GET must use sensitive headers before an administrator can type a credential');
  assert.match(macGet, /layout_footer\(true\);/,
    'the Mac setup GET must suppress Westy and other nonessential scripts around credential inputs');
});

test('every POST re-locks ownership and recomputes current readiness plus receipt', () => {
  const postBlock = REMOTE.slice(
    REMOTE.indexOf("if ($method === 'POST')"),
    REMOTE.indexOf('// Resolve GET from a fresh tenant-owned row.')
  );
  assert.match(postBlock, /beginTransaction\(\)/);
  assert.match(postBlock, /mp_remote_page_find_agent\(\$pdo, \$tenantId, \$id, true\)/);
  assert.match(postBlock, /mp_remote_latest_receipt\(\$pdo, \$tenantId, \$id\)/);
  assert.match(postBlock, /mp_remote_access_decision\(\$agent, \$receipt, agent_is_online\(\$agent\)\)/);
  assert.match(REMOTE, /FROM agents a JOIN clients c ON c\.id = a\.client_id AND c\.tenant_id = \?[\s\S]*a\.is_archived = 0 AND a\.tenant_id = \?/,
    'lookup must bind client ownership, agent tenant, and archive state');
});

test('manual credential capture and failed-test recovery are admin-only and never leak the secret', () => {
  const start = REMOTE.indexOf("if ($action === 'record_credential')");
  const end = REMOTE.indexOf("if ($action === 'test_launch')", start);
  const block = REMOTE.slice(start, end);
  assert.match(block, /\$role !== 'admin'/);
  assert.match(block, /credential_entry_allowed/);
  assert.match(block, /rustdesk_pass IS NULL OR rustdesk_pass = ''/);
  assert.match(block, /remote_credential_recorded/);
  assert.match(block, /mp_remote_page_can_replace_credential\(\$agent, \$decision\)/);
  assert.match(block, /remote_credential_replaced/);
  assert.match(REMOTE, /state'\] \?\? ''\) === 'verification_required'[\s\S]*last_session_failed[\s\S]*endpoint_launchable[\s\S]*credential_allowed/,
    'replacement requires the exact failed-session signal and locally launchable endpoint facts');
  assert.doesNotMatch(block, /audit\([^;]*\$password|header\([^;]*\$password/,
    'password must not enter audit detail or redirect');
  assert.match(block, /unset\(\$_POST\['password'\]\)/);
});

test('verification receipts require the current generation and a recent matching controlled test', () => {
  const start = REMOTE.indexOf("if ($action === 'record_verification')");
  const end = REMOTE.indexOf("if ($action === 'launch')", start);
  const block = REMOTE.slice(start, end);
  assert.match(block, /\$role !== 'admin'/);
  assert.match(block, /hash_equals\(\(string\)\(\$decision\['generation'\]/);
  assert.match(block, /action = 'remote_test_launch'/);
  assert.match(block, /test\.tenant_id = \? AND test\.agent_id = \? AND test\.user_id = \?/);
  assert.match(block, /INTERVAL 15 MINUTE/);
  assert.match(block, /test\.id > COALESCE\([\s\S]*remote_credential_recorded[\s\S]*remote_credential_replaced[\s\S]*remote_verification_receipt/,
    'a credential change or prior result invalidates earlier test launches');
  assert.match(block, /mp_remote_receipt_detail\(\$generation, \$outcome\)/);
  assert.match(block, /mp_remote_receipt_action\(\)/);
});

test('all list/detail surfaces attach tenant-scoped receipts and use the central verdict', () => {
  for (const [name, source] of [['dashboard', INDEX], ['client', CLIENT]]) {
    assert.match(source, /mp_remote_latest_receipts\(db\(\), tenant_require\(\),/,
      `${name} must batch read receipts in the current tenant`);
    assert.match(source, /_remote_receipt/, `${name} must attach each receipt to its exact row`);
  }
  assert.doesNotMatch(WORK_QUEUE, /render_agent_operator_action|href="remote\.php/,
    'Needs attention reviews the issue; it must not launch a remote session');
  assert.match(AGENT, /mp_remote_latest_receipt\(db\(\), tenant_require\(\), \$id\)/);
  assert.match(AGENT, /mp_remote_access_decision\(\$agent, \$remoteReceipt, \$online\)/);
  assert.match(AGENT, /empty\(\$remoteDecision\['launch_allowed'\]\)[\s\S]*reported; withheld until current readiness passes/,
    'detail must not expose a Mac or stale Windows endpoint ID before normal launch is authorized');
  assert.match(RENDER, /mp_remote_access_decision\(\$agent, \$receipt, \$online\)/);
  assert.match(STATUS, /mp_remote_access_decision\(\$r, \$remoteReceipts\[\$id\] \?\? null, \$isOnline\)/);
  assert.match(STATUS, /'can_remote'=> !empty\(\$remote\['launch_allowed'\]\)/);
});

test('limited client/status reads derive credential presence without selecting or emitting its value', () => {
  for (const [name, source] of [['client', CLIENT_LIB], ['status', STATUS]]) {
    assert.match(source, /\bagent_version\b/,
      `${name} must select the Mac agent version required by the central authorization floor`);
    assert.match(source, /CASE WHEN rustdesk_pass IS NOT NULL AND rustdesk_pass <> '' THEN 1 ELSE 0 END[\s\S]*AS rustdesk_credential_present/,
      `${name} must derive only credential presence`);
    assert.doesNotMatch(source, /['"]rustdesk_pass['"]\s*=>|\['rustdesk_pass'\]/,
      `${name} must never serialize or render the credential`);
  }
});

test('remote audit events use fixed safe formatting and never emit receipt detail verbatim', () => {
  for (const action of ['remote_open', 'remote_test_launch', 'remote_credential_recorded', 'remote_credential_replaced', 'remote_verification_receipt']) {
    assert.ok(EVENTS.includes(`'${action}'`), `timeline keep-list must include ${action}`);
  }
  assert.match(EVENTS, /outcome=\(success\|failed\)/);
  assert.doesNotMatch(EVENTS, /'detail'\s*=>\s*\$raw\b/);
  assert.doesNotMatch(REMOTE, /audit\([^;]*(?:rustdesk_pass|\$password|\$rustDeskId|rd=)/,
    'no remote audit call may carry an ID or password');
});

test('M1 preserves SNMP authorization paths and does not broaden Linux execution', () => {
  assert.match(HEARTBEAT,
    /\$healthAgent\s*=\s*\$agent;[\s\S]*?\$healthAgent\['agent_version'\]\s*=\s*\$ver;[\s\S]*?\$healthAgent\[\$capabilityStorageKey\]\s*=\s*\$capJson;/,
    'the exact-device pilot decision must use this heartbeat version and explicit capability report');
  assert.match(HEARTBEAT,
    /if\s*\(\s*snmp_health_pilot_agent_exact\(\$healthAgent\)\s*\)[\s\S]*?snmp_health_pilot_window_load\(\$healthClock,\s*false\)[\s\S]*?snmp_health_pilot_window_allows_agent\([\s\S]*?\$healthWindow[\s\S]*?\$heartbeatTenantId[\s\S]*?\$healthClientId[\s\S]*?\(int\)\$agent\['id'\][\s\S]*?\$healthClock[\s\S]*?snmp_health_runtime_ready\(null,\s*db\(\),\s*\$healthWindow,\s*\$healthClock\);/,
    'the heartbeat must retain the bounded exact-agent SNMP health pilot and its active window checks');
  assert.match(HEARTBEAT,
    /if\s*\(\$healthDirective[\s\S]*?\|\|\s*snmp_polling_runtime_ready\(\)[\s\S]*?\|\|\s*snmp_credential_test_pending_for_agent\(db\(\),\s*\(int\)\$agent\['id'\],\s*\$heartbeatTenantId\)[\s\S]*?\$resp\['snmp_collector'\]\s*=\s*\['enabled' => true\];/,
    'the health pilot, normal polling, and one-target credential test must retain one collector directive');
  assert.match(RENDER, /mp_agent_platform\(\$agent\) === 'macos'/,
    'the setup affordance must be Mac-specific; Linux/unknown remain detail-only');
});

test('M1 documentation preserves the no-license pilot, Apple-evidence, and RustDesk provenance boundaries', () => {
  assert.match(M1_DOC, /Not merged, deployed, or\s+accepted for customer use\./,
    'the development-only status must remain explicit');
  assert.match(M1_DOC, /adds no Jamf account, license, API client, credential, Apple\s+enrollment, database migration, or Linux capability/,
    'M1 must not silently acquire a Jamf, DB, Apple enrollment, or Linux dependency');
  assert.match(M1_DOC, /without making Jamf a runtime dependency/);
  assert.match(M1_DOC, /does not claim to inspect RustDesk's Screen Recording, Accessibility, or Input Monitoring grants/);
  assert.match(M1_DOC, /controlled real remote\s+session and an explicit operator result/,
    'Apple permission evidence must come from the controlled session rather than daemon self-inspection');
  assert.match(M1_DOC, /legacy plaintext-at-rest storage and remains a production security debt/);
  assert.match(M1_DOC, /RustDesk 1\.4\.8 is an AGPLv3 third-party work[\s\S]*license\/notice and corresponding-source review/);

  for (const url of [
    'https://github.com/rustdesk/rustdesk/blob/1.4.8/src/platform/privileges_scripts/daemon.plist',
    'https://github.com/rustdesk/rustdesk/blob/1.4.8/src/platform/privileges_scripts/agent.plist',
    'https://github.com/rustdesk/rustdesk/blob/1.4.8/LICENCE',
  ]) {
    assert.ok(MAC_RUSTDESK.includes(url) || MAC_README.includes(url) || M1_DOC.includes(url),
      `the exact reviewed RustDesk provenance must remain auditable: ${url}`);
  }

  assert.match(MAC_README, /Aqua-only/);
  assert.doesNotMatch(MAC_README, /LoginWindow\/Aqua/,
    'M1 must not advertise an unmodeled LoginWindow endpoint');
  assert.match(MAC_RUSTDESK,
    /rustDeskAgentPath\s*=\s*"\/Library\/Application Support\/8WestIT\/AgentRuntime\/com\.carriez\.RustDesk_server\.plist"/,
    'the explicitly bootstrapped user service definition must live outside the auto-load LaunchAgents directory');
  assert.match(MAC_RUSTDESK,
    /const vendorGlobalAgent = "\/Library\/LaunchAgents\/com\.carriez\.RustDesk_server\.plist"[\s\S]*rdGlobalAgentConflictAt\(ctx, vendorGlobalAgent\)/,
    'a generic vendor LaunchAgent must be detected as an unowned conflict');
  assert.match(MAC_RUSTDESK,
    /global RustDesk LaunchAgent conflict requires manual cleanup and reboot/,
    'the conflict must require explicit operator cleanup and reboot');
  assert.doesNotMatch(MAC_RUSTDESK,
    /rdRemoveLegacyGlobalAgentDefinition|os\.Remove\(vendorGlobalAgent\)/,
    'Milepost must never infer ownership and delete the generic vendor LaunchAgent');
  assert.doesNotMatch(MAC_UNINSTALL, /rm -f "\$RD_VENDOR_GLOBAL_AGENT"/,
    'uninstall must refuse the unowned vendor LaunchAgent rather than delete it');
  assert.match(MAC_README,
    /`\/Library\/Application Support\/8WestIT\/AgentRuntime\/com\.carriez\.RustDesk_server\.plist`/,
    'operator documentation must show the protected explicit-bootstrap server plist');
  assert.match(MAC_RUSTDESK, /LimitLoadToSessionType[\s\S]*<string>Aqua<\/string>/);
  assert.doesNotMatch(MAC_RUSTDESK, /<string>LoginWindow<\/string>/,
    'the embedded M1 LaunchAgent must remain Aqua-only');
});

test('CI pins Go and cross-builds both supported Darwin architectures', () => {
  assert.match(CI, /actions\/setup-go@[0-9a-f]{40}\s+# v7\.0\.0/);
  assert.match(CI, /go-version:\s*'1\.26\.5'/);
  assert.match(CI, /cache-dependency-path: agent-mac\/go\.mod/);
  assert.match(CI, /go vet \.\/\.\.\./);
  assert.match(read('tests/repo/agent_mac.test.js'), /runGo\(\['test', '-count=1', '-timeout=120s', '\.\/\.\.\.'\]\)/);
  assert.match(CI, /GOOS=darwin GOARCH=arm64 go build/);
  assert.match(CI, /GOOS=darwin GOARCH=amd64 go build/);
  assert.match(CI, /php portal\/tests\/remote_readiness_db_test\.php/,
    'CI must execute the destructive-gated route state machine against throwaway MySQL');
  assert.match(CI, /mp_mac_installer_script\([\s\S]*bash -n "\$rendered_mac_installer"/,
    'CI must render and syntax-check the exact hosted Mac installer');
  assert.match(CI, /--shell=bash[\s\S]*"\$rendered_mac_installer"/,
    'CI must run pinned ShellCheck over the exact rendered installer');
});
