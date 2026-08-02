'use strict';
/**
 * Phase 6.1b — ransomware canary + write-velocity guard (test-only), b1 portal chain.
 *
 * Runs the hermetic pure suite (portal/tests/rw_canary_test.php — DB-free) in CI, and statically
 * pins the slice's safety posture per docs/PHASE_6_1B_RANSOMWARE_CANARY_DESIGN.md (D1–D5 ruled
 * by the founder 2026-08-02, all recommendations adopted):
 *  - DEFAULT-OFF by omission: the heartbeat emits the directive only when the effective policy
 *    enables it; absent policy = byte-identical agent behavior (the 2.1 doctrine);
 *  - authoring STRICT / serve TOLERANT lockstep across policy_admin.php + policy.php;
 *  - the ruled default rules exactly: the trip is the platform's ONE zero-sustain rule
 *    (gte 1, for_min 0) and velocity is critical-ONLY (gte 200 for 2 min — no warning tier);
 *  - the trip latch handshake: heartbeat rides alert_canary_trip_open() into the directive so a
 *    mid-incident re-plant can never mask an incident (D4);
 *  - SENSING ONLY, closed world: the rw_* surface exists ONLY in the allowlisted portal files —
 *    any future PR that wires a response action (tools/automation/cron) to these metrics fails
 *    here on the spot;
 *  - no agent code ships in b1 (the b2 PR moves that pin deliberately), and the portal NEVER
 *    stores a canary map — no schema, no new tables, no file paths.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');

const IN_CI = process.env.GITHUB_ACTIONS === 'true';
const readN = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');

const POLICY = readN('portal/lib/policy.php');
const PADMIN = readN('portal/lib/policy_admin.php');
const HB = readN('portal/public/api/heartbeat.php');
const ALERTS = readN('portal/lib/alerts.php');
const CAPS = readN('portal/lib/capabilities.php');
const CI = readN('.github/workflows/ci.yml');
const DESIGN = readN('docs/PHASE_6_1B_RANSOMWARE_CANARY_DESIGN.md');

test('the hermetic 6.1b suite passes', (t) => {
  let stdout;
  try {
    stdout = execFileSync('php', ['portal/tests/rw_canary_test.php'], { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') {
      if (IN_CI) assert.fail('php is unavailable in CI — the 6.1b test must not skip');
      t.skip('php CLI not available locally');
      return;
    }
    assert.fail(`PHP 6.1b test failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.match(stdout, /PHASE 6\.1B RW CANARY TESTS PASSED/, stdout);
});

test('DEFAULT-OFF by omission: the serve side tolerates and omits; authoring stays strict', () => {
  assert.match(POLICY, /function mp_sensor_rw_canary_sanitize\(\$value\): array/,
    'the tolerant serve-side sanitizer must exist beside mp_sensor_av_posture_sanitize()');
  assert.ok(POLICY.split('if (!is_array($value) || empty($value[\'enabled\'])) return [];').length >= 3,
    'the rw sanitizer opens with the same absent/malformed/disabled => [] refusal as the av one');
  assert.match(POLICY, /max\(1, min\(60, \$iv\)\)/,
    'the serve side clamps the canary interval to 1–60 (the trip promise: inside one interval)');
  assert.match(PADMIN, /'sensor_av_posture', 'sensor_rw_canary'\]/,
    'the authorable-keys list must append sensor_rw_canary (lockstep with the validator)');
  assert.match(PADMIN, /case 'sensor_rw_canary':/, 'the validator must own the sensor_rw_canary case');
  assert.match(PADMIN, /sensor_rw_canary does not accept '/, 'unknown sub-keys are refused by name (strict)');
  assert.match(HB, /\$rwc = mp_sensor_rw_canary_sanitize\(\$eff\['sensor_rw_canary'\] \?\? null\);/,
    'the heartbeat resolves the directive from the effective policy');
  assert.match(HB, /if \(\$rwc !== \[\]\) \{/,
    'the heartbeat emits the key ONLY when enabled — absent policy is byte-identical behavior');
});

test('the ruled default rules ship exactly (D2/D4): one zero-sustain trip, critical-only velocity', () => {
  assert.match(ALERTS, /'rw_canary_tripped'\s+=> \['op' => 'gte', 'critical' => 1, 'for_min' => 0\]/,
    'the canary trip is critical the moment a 1 arrives (the platform\'s one zero-sustain rule)');
  assert.match(ALERTS, /'rw_write_velocity'\s+=> \['op' => 'gte', 'critical' => 200, 'for_min' => 2\]/,
    'velocity is critical at >=200 writes/min sustained 2 minutes (D2: tune DOWN from field data, never up)');
  assert.doesNotMatch(ALERTS, /'rw_write_velocity'\s+=> \[[^\]]*'warning'/,
    'velocity must NEVER gain a warning tier (a noisy gauge never occupies the warning band)');
  for (const label of ["'rw_canary_tripped' => 'Ransomware canary'",
    "'rw_write_velocity' => 'File-write velocity'"]) {
    assert.ok(ALERTS.includes(label), `alert label missing: ${label}`);
  }
  assert.match(ALERTS, /'rw_write_velocity' => ' writes\/min'/, 'velocity renders in writes/min');
  assert.match(CAPS, /'sensor_rw_canary' => \['label' => 'Ransomware canary sensor \(6\.1b\)', 'platforms' => \['windows'\], 'min_version' => null\]/,
    'the capability row ships Windows-only with NO minimum until the b2 agent records one');
});

test('the trip latch handshake (D4): the heartbeat rides trip_open so re-plant waits for resolution', () => {
  assert.match(ALERTS, /function alert_canary_trip_open\(PDO \$pdo, int \$agentId\): bool/,
    'alerts.php must own the trip-open probe');
  assert.match(ALERTS, /metric_key='rw_canary_tripped'\s*\n?\s*AND status IN\('open','acked'\)/,
    'the probe asks for unresolved (open/acked) canary-trip alerts only');
  assert.match(HB, /\$rwc\['trip_open'\] = alert_canary_trip_open\(db\(\), \(int\)\$agent\['id'\]\);/,
    'the heartbeat rides trip_open into the directive (how the agent learns the human resolved)');
});

test('SENSING ONLY, closed world: the rw_* surface exists only in the allowlisted portal files', () => {
  // The pin that matters most (the 6.1c doctrine): any future PR that wires a response action —
  // tools, automation, schedules, cron — to these metrics must fail here, visibly, on the spot.
  const ALLOW = new Set([
    'portal/lib/policy.php', 'portal/lib/policy_admin.php', 'portal/lib/alerts.php',
    'portal/lib/capabilities.php', 'portal/public/api/heartbeat.php', 'portal/public/policies.php',
    'portal/tests/rw_canary_test.php',
    'portal/tests/policy_admin_test.php',   // the D-section lockstep sample (authoring, not response wiring)
    'portal/lib/westy.php',                 // the 6.2c alert-rule metric vocabulary (drafts born OFF — alerting, not response wiring)
    'portal/tests/westy_drafts_test.php',   // the 6.2c vocabulary pin (moved deliberately with this slice)
  ]);
  const hits = [];
  const walk = (dir) => {
    for (const e of fs.readdirSync(path.join(REPO_ROOT, dir), { withFileTypes: true })) {
      const rel = `${dir}/${e.name}`;
      if (e.isDirectory()) { walk(rel); continue; }
      if (!/\.(php|js)$/.test(e.name)) continue;
      const body = fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8');
      if (/rw_canary|rw_write_velocity/.test(body)) hits.push(rel);
    }
  };
  walk('portal');
  const outside = hits.filter((h) => !ALLOW.has(h));
  assert.deepEqual(outside, [],
    `rw_* may appear ONLY in the allowlisted files — response wiring is forbidden (found: ${outside.join(', ')})`);
  // And the portal never stores a canary map: no schema for it, no path-shaped canary storage.
  assert.ok(!fs.readdirSync(path.join(REPO_ROOT, 'portal/db/migrations')).some((f) => /canary|6_?1b/i.test(f)),
    'b1 ships NO schema — the canary map lives only on the endpoint, never in the portal');
});

test('no agent code ships in b1 (the b2 PR moves this pin deliberately)', () => {
  for (const rel of ['agent/EightWestAgent', 'agent-mac']) {
    const walk = (dir) => {
      for (const e of fs.readdirSync(path.join(REPO_ROOT, dir), { withFileTypes: true })) {
        const p = `${dir}/${e.name}`;
        if (e.isDirectory()) { if (!/bin|obj|dist/.test(e.name)) walk(p); continue; }
        if (!/\.(cs|go|csproj)$/.test(e.name)) continue;
        assert.ok(!/rw_canary|sensor_rw_canary/.test(fs.readFileSync(path.join(REPO_ROOT, p), 'utf8')),
          `${p} must not reference the 6.1b sensor yet — the agent ships in b2, signed and dogfooded`);
      }
    };
    walk(rel);
  }
});

test('CI runs the hermetic suite and the ruled design doc ships', () => {
  assert.match(CI, /php portal\/tests\/rw_canary_test\.php/, 'ci.yml must run the 6.1b hermetic suite');
  for (const phrase of [/SENSING ONLY/i, /never leaves the endpoint/i, /No warning tier/i]) {
    assert.match(DESIGN, phrase, `design doctrine missing: ${phrase}`);
  }
});
