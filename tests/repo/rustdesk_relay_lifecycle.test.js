'use strict';

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const ROOT = path.resolve(__dirname, '..', '..');
const read = (rel) => fs.readFileSync(path.join(ROOT, rel), 'utf8');

const WORKER = read('agent/EightWestAgent/Worker.cs');
const STATE = read('agent/EightWestAgent/AgentState.cs');
const MANAGER = read('agent/EightWestAgent/RustDeskManager.cs');
const HEARTBEAT = read('portal/public/api/heartbeat.php');
const HARNESS = read('agent/EightWestAgent.Tests/Program.cs');

test('RustDesk relay identity is durable agent state and older state normalizes safely', () => {
  assert.match(STATE, /public string RustDeskRelayHost \{ get; set; \} = "";/);
  assert.match(STATE, /public string RustDeskRelayKey \{ get; set; \} = "";/);
  assert.match(STATE, /if \(s\.RustDeskRelayHost == null\) s\.RustDeskRelayHost = "";/);
  assert.match(STATE, /if \(s\.RustDeskRelayKey == null\) s\.RustDeskRelayKey = "";/);
  assert.match(HARNESS, /older state without relay fields normalizes safely/);
});

test('ordinary startup restores the manager from durable relay state', () => {
  const stateLoad = WORKER.indexOf('_state = AgentState.Load();');
  const restore = WORKER.indexOf('EnsureRustDeskManager();', stateLoad);
  const enrollmentCheck = WORKER.indexOf('if (!_state.IsEnrolled)', restore);
  assert.ok(stateLoad >= 0 && restore > stateLoad && enrollmentCheck > restore,
    'manager restoration must happen after state load and before enrollment can be skipped');
  assert.match(WORKER, /_state\?\.RustDeskRelayHost \?\? ""/);
  assert.match(WORKER, /_state\?\.RustDeskRelayKey \?\? ""/);
});

test('enrollment and heartbeat persist relay settings before an update can restart the service', () => {
  const enroll = WORKER.slice(WORKER.indexOf('private bool Enroll()'), WORKER.indexOf('private void MainLoop()'));
  assert.match(enroll, /ApplyRustDeskDirective\(resp\);/);

  const heartbeat = WORKER.slice(WORKER.indexOf('private int Heartbeat()'), WORKER.indexOf('private Dictionary<string, object> BuildHeartbeatBody'));
  const relayRefresh = heartbeat.indexOf('ApplyRustDeskDirective(resp);');
  const updateCapture = heartbeat.indexOf('_pendingUpdate =');
  assert.ok(relayRefresh >= 0 && updateCapture > relayRefresh,
    'relay state must be durable before MainLoop receives a self-update directive');
});

test('heartbeat repeats the private relay identity and identical directives remain no-ops', () => {
  assert.match(HEARTBEAT, /\$resp\['rustdesk'\] = \[/);
  assert.match(HEARTBEAT, /'relay_host' => \$rd\['relay_host'\] \?\? ''/);
  assert.match(HEARTBEAT, /'relay_key'\s+=> \$rd\['relay_key'\]\s+\?\? ''/);
  assert.match(HARNESS, /an identical heartbeat is a no-op \(no state churn or service restart\)/);
  assert.match(HARNESS, /a portal relay\/key rotation is detected and persisted/);
  assert.match(WORKER, /_state\.UpdateRustDeskRelay\(priorHost, priorKey\);/,
    'a failed state write rolls memory back so the next heartbeat retries persistence');
});

test('incomplete installs are repaired and stopped services recover without becoming core failures', () => {
  assert.match(MANAGER, /rustdesk_incomplete_install_detected/);
  assert.match(MANAGER, /repair=pinned_trusted_installer/);
  assert.match(MANAGER, /existing_service_recovered_running/);
  assert.match(WORKER, /if \(!rust\.EnsureInstalled\(\)\)/,
    'Worker must call the complete install/service postcondition even when an executable exists');
  assert.match(WORKER, /BackgroundWork\.Start\("RustDeskSetup"/,
    'optional RustDesk work remains outside the core heartbeat thread');
  assert.match(WORKER, /RustDesk remote support is degraded; core Milepost telemetry remains active/);
  assert.match(MANAGER, /DeferInstallerForSession\("before_source_selection", installMode\)/);
  assert.match(MANAGER, /DeferInstallerForSession\("before_installer_launch", "validated_installer"\)/,
    'every fresh/repair installer checks active/unknown sessions before source work and again before launch');
  assert.match(HARNESS, /fresh install defers before source work when a portable RustDesk session is active/);
  assert.match(HARNESS, /fresh install also fails closed before mutation when session state is unknown/);
  assert.match(HARNESS, /session appearing after bundled validation is rechecked immediately before installer launch/);
  assert.match(HARNESS, /downloaded incomplete-install repair rechecks the session after network\/trust work/);
});

test('relay apply succeeds only after authoritative LocalService read-back and Running service', () => {
  assert.match(MANAGER, /AuthoritativeServiceConfigDirectory\(\)/);
  assert.match(MANAGER, /fileChangeRequired = !beforeRead[\s\S]*RelayOwnedConfigMatches\(before, _relayHost, _relayKey\)/,
    'restart eligibility is semantic over Milepost-owned keys, not whole-file byte equality');
  assert.match(MANAGER, /MergeRelayConfigContent\([\s\S]*IsOwnedOptionsAssignment/,
    'managed keys are merged section-aware while unrelated RustDesk bytes remain outside ownership');
  assert.match(MANAGER, /EvaluateRelayPostcondition\(/);
  assert.match(MANAGER, /relay_config_and_service_verified/);
  assert.match(MANAGER, /authoritative_config_reread_failed/);
  assert.match(MANAGER, /relay_key_mismatch/);
  assert.match(MANAGER, /RestartServiceWithStoppedMutation\([\s\S]*SessionActive\(\)[\s\S]*ControlRelayServiceMutationPhase\("stop"/,
    'the final conservative session gate lives inside the stop-first mutation helper');
  assert.match(MANAGER, /try[\s\S]*mutation != null && mutation\(\)[\s\S]*finally[\s\S]*ControlRelayServiceMutationPhase\("start"/,
    'a proven stop brackets the mutation callback and Start remains a finally action');
  assert.match(MANAGER, /MutateAuthoritativeRelayConfigWhileStopped\([\s\S]*TryReadRelayConfig\([\s\S]*MergeRelayConfigContent\([\s\S]*WriteToml\([\s\S]*string\.Equals\(exactReadBack, merged/,
    'authority is re-read, merged, atomically written, and exactly verified while stopped');
  assert.match(MANAGER, /RestoreRelayConfigWhileStopped\(/,
    'failed stopped-phase mutation or Start recovery restores only the stopped snapshot');
  assert.match(MANAGER, /File\.Replace\(tempPath, path, backupPath, true\)/,
    'production config writes use a same-directory atomic replace with backup');
  assert.match(HARNESS, /failed initial start restores the stopped snapshot, retries start once, and keeps restart debt/);
  assert.match(HARNESS, /password\/security mutations do not trigger a session probe, rewrite, restart, or degraded receipt/);
  assert.match(HARNESS, /each auxiliary profile is merged from its own bytes/);
  assert.match(MANAGER, /Milepost\.relay-restart-required/,
    'restart-required state must survive an agent process loss');
  assert.match(HARNESS, /new manager consumes the durable marker and restarts before accepting an already-matching file/);
  assert.match(WORKER, /var relay = rust\.ApplyRelayConfig\(\);/);
  assert.match(WORKER, /relay == null \|\| !relay\.Success/);
});

test('provisioning ok requires local gates plus bounded private-server reachability', () => {
  assert.match(MANAGER, /EvaluateProvisioningReadiness\(/);
  assert.match(MANAGER, /device_id_not_readable/);
  assert.match(MANAGER, /if \(SessionActive\(\)\)/,
    'config and missing-ID recovery restarts retain the active-session gate');
  assert.match(MANAGER, /rustdesk_session_probe_unknown[\s\S]*return true;/,
    'WMI/session probe uncertainty must conservatively defer optional restarts');
  assert.match(MANAGER, /IsActiveOrUnknownSessionCommandLine\(cl\)/);
  assert.match(MANAGER, /string\.IsNullOrWhiteSpace\(commandLine\)[\s\S]*StringComparison\.OrdinalIgnoreCase/,
    'an unreadable process command line is unknown/active and --cm matching is case-insensitive');
  assert.match(HARNESS, /unreadable session command lines fail closed/);
  assert.match(MANAGER, /searcher\.Options\.Timeout = TimeSpan\.FromSeconds\(5\)/,
    'the conservative WMI session probe must also have a finite optional-worker bound');
  assert.match(MANAGER, /recoveryAttempted = true;[\s\S]*RestartService\(60000/,
    'an empty ID gets one bounded restart attempt');
  assert.match(MANAGER, /RendezvousTcpPort = 21116/,
    'the configured hbbs rendezvous and ID endpoint uses the standard TCP listener');
  assert.match(MANAGER, /RelayTcpPort = 21117/,
    'the configured hbbr relay endpoint uses the standard TCP listener');
  assert.match(MANAGER, /EndpointReachabilityTimeoutMs = 4000/);
  assert.match(MANAGER, /ProbeTcpEndpoint\([\s\S]*BeginConnect\([\s\S]*WaitOne\(Math\.Max\(250, timeoutMs\)\)/,
    'DNS/connect work is isolated to the optional pass and has a finite wait bound');
  assert.match(MANAGER, /rendezvous_endpoint_unreachable/);
  assert.match(MANAGER, /relay_endpoint_unreachable/);
  assert.match(HARNESS, /persisted ID stays degraded when the configured hbbs rendezvous endpoint is unreachable/);
  assert.match(HARNESS, /configured hbbr relay is not/);
  assert.match(WORKER, /VerifyProvisioningReadiness\(relay, credentialReady: true\)/);
  assert.match(WORKER, /\["id_present"\] = !string\.IsNullOrWhiteSpace\(snapshot\.DeviceId\)/,
    'heartbeat status publishes only ID presence, not another raw ID copy');
});

test('current ID parsing fails closed on command failure and diagnostic-shaped stdout', () => {
  assert.match(MANAGER, /EvaluateIdCommandOutput\(output, exit, timedOut\)/);
  assert.match(MANAGER, /!timedOut && exitCode == 0 \? ParseIdOutput\(stdout\) : ""/);
  assert.match(MANAGER, /case "failed":/);
  assert.match(HARNESS, /--get-id stdout is usable only after a zero exit without timeout/);
  assert.match(HARNESS, /diagnostic word that looks like a custom ID is never accepted/);
});

test('retryable provisioning failures use canonical degraded status and secret-free receipts', () => {
  assert.match(STATE, /RustDeskProvisionDegradedStatus = "degraded"/);
  assert.match(STATE, /s\.RustDeskProvisionStatus == "failed"[\s\S]*RustDeskProvisionDegradedStatus/);
  assert.doesNotMatch(WORKER, /RustDeskProvisionStatus = "failed"/);
  assert.match(MANAGER, /host_match=/);
  assert.match(MANAGER, /key_match=/);
  const relayReceiptClass = MANAGER.slice(
    MANAGER.indexOf('public sealed class RustDeskRelayApplyResult'),
    MANAGER.indexOf('public sealed class RustDeskProvisioningReadinessResult'));
  const readinessReceiptClass = MANAGER.slice(
    MANAGER.indexOf('public sealed class RustDeskProvisioningReadinessResult'),
    MANAGER.indexOf('public sealed class RustDeskRuntimeSnapshot'));
  assert.doesNotMatch(relayReceiptClass + readinessReceiptClass, /_relayKey|_relayHost|DeviceId\s*\{/,
    'relay/readiness receipts contain booleans only, never raw protected fields');
  assert.match(HARNESS, /never leaks the protected key, password, or device ID/);
});

test('current Windows readiness is periodically revalidated from one cache receipt', () => {
  assert.match(WORKER, /RustDeskRevalidationInterval = TimeSpan\.FromSeconds\(90\)/);
  assert.match(WORKER, /_rustConfigured\s*\? now >= _nextRustDeskRevalidationAtUtc/,
    'success must schedule a later pass instead of suppressing setup for the process lifetime');
  assert.match(WORKER, /ServiceState = "revalidating"[\s\S]*DeviceId = ""|DeviceId = ""[\s\S]*ServiceState = "revalidating"/,
    'due revalidation must expire stale ready evidence before background live work');
  assert.match(WORKER, /BuildRustDeskHeartbeatFields\(rustSnapshot, _rustUpdateBusy\)/,
    'ID, version, and status must derive from one captured snapshot reference');
  assert.equal((WORKER.match(/readiness_contract"] = RustDeskReadinessContract/g) || []).length, 2,
    'normal and update-transition status both emit the readiness contract');
  assert.match(WORKER, /windows_private_relay_v3/,
    'normal and update-transition status identify the new readiness semantics');
  assert.match(WORKER, /ReportableRustDeskProvisionStatus\(bool updateBusy\)[\s\S]*!configuredThisProcess \|\| updateBusy[\s\S]*RustDeskProvisionDegradedStatus/,
    'an old persisted ok token cannot be relabeled as v3 proof before current-process verification');
  assert.match(HARNESS, /persisted pre-v3 ok token is non-launchable/);
  assert.match(WORKER, /ReplaceRustDeskManager[\s\S]*DeviceId = ""[\s\S]*ServiceState = manager == null \? "unavailable" : "revalidating"/,
    'a relay-manager rotation must immediately expire the prior identity receipt');
  assert.match(STATE, /HasVerifiedRustDeskCredential\(\)[\s\S]*RustDeskProvisionStatus != RustDeskProvisionLegacyStatus/,
    'legacy retained credentials are never promoted to verified readiness');
  assert.match(HARNESS, /prior success does not suppress the next due revalidation forever/);
  assert.match(HARNESS, /core heartbeat remains cache-only and responsive while the single optional pass is slow/);
  assert.match(HARNESS, /legacy \+ verified relay\/service\/current ID stays unverified/);
});

test('password mutation requires a durable pre-command crash receipt', () => {
  const intentHelper = WORKER.slice(
    WORKER.indexOf('private bool TryPersistRustDeskPasswordApplyIntent'),
    WORKER.indexOf('private void SaveStateQuiet'));
  assert.equal((intentHelper.match(/_state\.Save\(\);/g) || []).length, 2,
    'the pre-command receipt durably replaces both primary and rolling backup state');
  assert.doesNotMatch(intentHelper, /SaveStateQuiet/,
    'the mutation gate cannot swallow persistence failure');
  assert.match(intentHelper, /_state\.RustDeskPassword = priorPassword;[\s\S]*_state\.RustDeskProvisionAtUtc = priorAt;/,
    'every changed in-memory credential field is restored on save failure');
  assert.match(WORKER, /TryPersistRustDeskPasswordApplyIntent\([\s\S]*explicitRepair: false, out intentFailure/);
  assert.match(WORKER, /Once a command may have reached the daemon[\s\S]*RustDeskPasswordApplied = false;/,
    'an uncertain repair can never keep reporting the prior credential as verified');
  assert.match(STATE, /RustDeskProvisionRepairRequiredStatus = "repair_required"/);
  assert.match(STATE, /legacyMayBeRepair = s\.RustDeskPasswordApplied[\s\S]*!string\.IsNullOrEmpty\(s\.RustDeskPassword\)[\s\S]*IndexOf\("repair"[\s\S]*IndexOf\("daemon ack"/,
    'ambiguous 1.21.1 failure/applying states fail closed instead of reviving an old credential');
  assert.match(HARNESS, /failed explicit Repair with daemon-ack uncertainty upgrades to non-reportable repair-required/);
  assert.match(HARNESS, /applying marker with an applied credential upgrades to explicit repair-required/);
  assert.match(HARNESS, /only a clearly unprovisioned 1\.21\.1 routine apply may auto-retry as degraded/);
  assert.match(STATE, /RustDeskCredentialNeedsExplicitRepair\(\)/,
    'routine setup has an explicit no-rotation sentinel for mutation-uncertain repair');
  assert.match(HARNESS, /routine setup aborts before --password when the durable applying receipt cannot be saved/);
  assert.match(HARNESS, /explicit repair restores every prior in-memory field and never runs --password/);
  assert.match(HARNESS, /rolling backup also carries the applying receipt/);
  assert.match(HARNESS, /periodic setup cannot rotate or promote a daemon-acked-but-unverified repair/);
  assert.match(HARNESS, /timed-out password command remains explicit-repair-only/);
  assert.match(HARNESS, /structured pre-command service failure preserves the prior verified credential proof/);
});
