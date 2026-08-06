'use strict';
/**
 * F6 — the self-update must run on BATTERY, and a stalled update must become visible.
 *
 * Found by dogfood 2026-08-05 during the agent 1.13.0 rollout: the one-shot upgrade task was
 * created and started (`Last Result: 0`) and then sat in state `Queued` **forever** on a laptop
 * running on battery. msiexec never ran, no MsiInstaller event was ever logged, and the portal
 * showed "update pending" indefinitely. Cause: `schtasks` command-line flags cannot set the task's
 * power CONDITIONS, and Windows defaults `DisallowStartIfOnBatteries` to true.
 *
 * Most managed endpoints are laptops, so this silently blocked fleet updates in general — not one
 * release. It is the 6.1c **i5** finding ("the updater never surfaces persistent MSI-engine
 * failures") with a specific, very common trigger.
 *
 * This guard pins BOTH halves: the task definition that fixes it, and the telemetry that makes a
 * future stall (from any cause) visible instead of silent.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const readN = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const UPD = readN('agent/EightWestAgent/Updater.cs');
const COLLECTOR = readN('agent/EightWestAgent/MetricsCollector.cs');
const WORKER = readN('agent/EightWestAgent/Worker.cs');
const ALERTS = readN('portal/lib/alerts.php');
const WESTY = readN('portal/lib/westy.php');
const CSPROJ = readN('agent/EightWestAgent/EightWestAgent.csproj');

test('half 1: the upgrade task is built from XML with every deferring condition turned OFF', () => {
  assert.match(UPD, /public static string BuildUpgradeTaskXml\(string cmdPath\)/,
    'the task definition is a pure, harness-tested seam');
  for (const [tag, why] of [
    ['<DisallowStartIfOnBatteries>false</DisallowStartIfOnBatteries>', 'THE F6 defect — the task must start on battery'],
    ['<StopIfGoingOnBatteries>false</StopIfGoingOnBatteries>', 'unplugging mid-install must not abort the upgrade'],
    ['<RunOnlyIfIdle>false</RunOnlyIfIdle>', 'a machine in use must still upgrade'],
    ['<RunOnlyIfNetworkAvailable>false</RunOnlyIfNetworkAvailable>', 'the MSI is already on disk'],
  ]) {
    assert.ok(UPD.includes(tag), `${tag} missing — ${why}`);
  }
  // The anti-brick properties are UNCHANGED: SYSTEM, highest privileges, hosted by the task engine.
  assert.ok(UPD.includes('<UserId>S-1-5-18</UserId>') && UPD.includes('<RunLevel>HighestAvailable</RunLevel>'),
    'the task still runs as LOCAL SYSTEM at highest privileges');
  assert.match(UPD, /schtasks[^\n]*\/xml/, 'creation goes through /xml (flags cannot set the power conditions)');
  // The flag-built form survives ONLY as a fallback, and says so.
  assert.match(UPD, /CANNOT clear the battery condition/,
    'the legacy flag path must be labelled as unable to clear the battery condition');
  assert.match(UPD, /XmlEscape/, 'the command path is escaped into the definition');
});

test('half 2: a launched update that never takes effect becomes VISIBLE', () => {
  assert.match(UPD, /public static int\? UpdateStallState\(string currentVersion, string attemptVersion,/,
    'the stall rule is a pure, harness-tested seam');
  assert.match(UPD, /public static readonly TimeSpan StallGrace = TimeSpan\.FromMinutes\(30\);/,
    'the grace window is explicit and generous');
  assert.match(COLLECTOR, /Add\(series, "agent_update_stalled", "", v\.Value\);/,
    'the gauge rides the ordinary series channel — no new endpoint, no schema change');
  assert.match(COLLECTOR, /if \(v\.HasValue\)/,
    'nothing to report => the sample is OMITTED (honest blank), never a fabricated 0');
  assert.match(COLLECTOR, /public void SetUpdateHealth\(bool autoUpdateEnabled, AgentState state\)/,
    'the collector is fed explicitly');
  assert.match(WORKER, /_metrics\?\.SetUpdateHealth\(_cfg != null && _cfg\.AutoUpdateEnabledFlag, _state\);/,
    'the worker refreshes it every heartbeat, so a stall surfaces without a service restart');
});

test('the portal makes the stall an operator-visible WARNING that auto-resolves', () => {
  assert.match(ALERTS, /'agent_update_stalled' => \['op' => 'gte', 'warning' => 1, 'for_min' => 0\]/,
    'warning at >= 1, no second sustain (the agent already served the 30-minute grace)');
  assert.doesNotMatch(ALERTS, /'agent_update_stalled' => \[[^\]]*'critical'/,
    'a stalled update is an OPERATIONAL failure, never a critical security event');
  assert.match(ALERTS, /'agent_update_stalled' => 'Agent update stalled'/, 'it carries a human label');
  assert.ok(WESTY.includes("'agent_update_stalled'"),
    'the Westy alert-rule vocabulary mirrors alert_default_thresholds() (parity guard forces this)');
});

test('the version pin moved with the release', () => {
  assert.match(CSPROJ, /<Version>1\.15\.0<\/Version>/, 'agent 1.15.0 (moved 1.13.2 -> 1.14.0 with the F6 slice -> 1.15.0 with the 6.2b slice, deliberately)');
});
