'use strict';

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const ROOT = path.resolve(__dirname, '..', '..');
const read = (rel) => fs.readFileSync(path.join(ROOT, rel), 'utf8');

const WORKER = read('agent/EightWestAgent/Worker.cs');
const STATE = read('agent/EightWestAgent/AgentState.cs');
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
