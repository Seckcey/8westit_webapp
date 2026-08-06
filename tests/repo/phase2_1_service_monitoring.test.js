'use strict';
/**
 * Phase 2.1 slice — Windows-service monitoring guard.
 *
 * The whole feature is policy-driven and rides EXISTING channels: an admin-authored
 * `monitor_services` policy key → heartbeat directive → agent samples `svc_running` (1/0) per
 * service through the normal metrics series pipeline → the standard alert engine (default rule:
 * critical after 3 stopped minutes). No schema change, no new endpoint, no new transport.
 *
 * This guard statically pins the chain end-to-end and its safety posture: fail-closed parsing on
 * BOTH sides, charset parity between the portal ingest / serve-side sanitize / agent sanitize
 * (so name → instance survives the round trip), the best-effort heartbeat block (policy failure
 * must never fail a heartbeat), and the bounded watch list. The behavioural halves are proven by
 * the policy-admin hermetic suite (run by the 1F.2 guard) and the agent assertion harness (run
 * by CI's agent job; the count pin moved 125 → 135 with this slice).
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const readN = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');

const SW = readN('agent/EightWestAgent/ServiceWatch.cs');
const MC = readN('agent/EightWestAgent/MetricsCollector.cs');
const WK = readN('agent/EightWestAgent/Worker.cs');
const HB = readN('portal/public/api/heartbeat.php');
const POLICY = readN('portal/lib/policy.php');
const PADMIN = readN('portal/lib/policy_admin.php');
const ALERTS = readN('portal/lib/alerts.php');
const INGEST = readN('portal/public/api/svc/metrics_snapshot.php');
const HARNESS = readN('agent/EightWestAgent.Tests/Program.cs');
const CI = readN('.github/workflows/ci.yml');

test('the agent side is fail-closed, bounded, and wired through the volatile swap', () => {
  assert.match(SW, /public const int MaxServices = 32;/, 'the watch-list cap is load-bearing');
  assert.match(SW, /if \(!\(directive is IEnumerable seq\) \|\| directive is string\) return outList;/,
    'a non-list directive must parse to empty (fail closed)');
  assert.match(MC, /private volatile List<string> _watchedServices/, 'the list swap must be volatile (heartbeat thread writes, RT thread reads)');
  assert.match(MC, /AddServiceSeries\(series\);/, 'Sample() must emit the service series');
  assert.match(MC, /"svc_running", name, running/, 'the metric key must be svc_running with the name as instance');
  assert.match(MC, /catch \{ \/\* missing\/inaccessible service => 0/, 'a missing watched service must report 0, not vanish');
  assert.match(WK, /ServiceWatch\.ParseNames\(\s*resp\.ContainsKey\("monitor_services"\)/, 'the heartbeat must parse via ServiceWatch');
  assert.match(WK, /_metrics\?\.SetWatchedServices\(_watchedServices\);/, 'each heartbeat must re-apply the list (absent => empty => stops within one beat)');
});

test('the heartbeat directive is policy-driven, best-effort, and omitted when empty', () => {
  assert.match(HB, /require_once __DIR__ \. '\/\.\.\/\.\.\/lib\/policy\.php'/, 'heartbeat must load the policy core');
  assert.match(HB, /effective_policy_for_agent\(\(int\)\$agent\['id'\]\)/, 'the directive must come from the EFFECTIVE (inherited) policy');
  assert.match(HB, /mp_monitor_services_sanitize\(\$eff\['monitor_services'\] \?\? null\)/, 'the serve side must sanitize through the shared pure fn');
  assert.match(HB, /if \(\$svcs !== \[\]\) \$resp\['monitor_services'\] = \$svcs;/, 'an empty list must OMIT the key (old-agent + no-policy parity)');
  const block = HB.slice(HB.indexOf('Service-monitoring directive'), HB.indexOf('json_out($resp)'));
  assert.match(block, /catch \(Throwable \$e\)/, 'policy resolution must be best-effort — a failure never fails the heartbeat');
});

test('charset parity: ingest, serve-side sanitize, and agent sanitize accept the SAME instance alphabet', () => {
  // portal ingest strips to [A-Za-z0-9 :._-]; the serve-side sanitize and the agent must mirror it,
  // or a watched name would silently mismatch its stored instance.
  assert.match(INGEST, /\[\^A-Za-z0-9 :\._\\-\]/, 'the ingest charset anchor moved — re-verify parity');
  assert.match(POLICY, /\[\^A-Za-z0-9 :\._\\-\]/, 'mp_monitor_services_sanitize must strip to the ingest charset');
  assert.match(SW, /char\.IsLetterOrDigit\(ch\) \|\| ch == ' ' \|\| ch == ':' \|\| ch == '\.' \|\| ch == '_' \|\| ch == '-'/,
    'ServiceWatch.SanitizeName must accept exactly the ingest charset');
});

test('authoring is strict, the allowlist is lockstep, and the alert defaults are sane', () => {
  assert.match(PADMIN, /'monitor_services'[,\]]/, 'the authorable-keys list must include monitor_services');
  assert.match(PADMIN, /case 'monitor_services':/, 'the validator must have the strict case');
  assert.match(PADMIN, /at most 32 services/, 'the authoring cap must match the serve/agent caps');
  assert.match(ALERTS, /'svc_running'\s*=> \['op' => 'lt', 'critical' => 1, 'for_min' => 3\]/,
    'the default rule must be critical-after-3-minutes-stopped (policy can override)');
  assert.match(ALERTS, /'svc_running' => 'Service'/, 'the alert label must be human ("Service <name>")');
});

test('the CI harness pin moved with the new assertions (no silent coverage loss)', () => {
  assert.match(CI, /ALL 461 ASSERTIONS PASSED/, 'ci.yml must pin the live count (287 -> 323 i2 -> 328 drill-2 -> 335 take-three -> 342 take-four -> 354 take-five -> 360 take-six -> 391 6.1b b2 -> 413 6.1b b4 -> 422 6.1b b4.1 -> 429 6.1b b4.2 -> 442 F6 -> 461 6.2b, moved deliberately)');
  assert.match(HARNESS, /ServiceWatch\.ParseNames/, 'the harness must exercise ServiceWatch');
  assert.match(HARNESS, /capped at MaxServices \(32\)/, 'the harness must prove the cap');
});
