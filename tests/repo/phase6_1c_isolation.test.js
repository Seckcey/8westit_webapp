'use strict';

/**
 * PHASE 6.1c — GOVERNED HOST ISOLATION (portal chain, i1) GUARD (test-only).
 *
 * Runs automatically in CI via the existing `node --test "tests/repo/*.test.js"` job. It proves,
 * without a database, a network, or production:
 *
 *   1. the migration ships agents.isolated (measured state, D5) + the two governed actions seeded
 *      DISABLED (is_enabled=0 at birth), destructive-tier, requires_approval, EMPTY payload_tmpl
 *      (dedicated agent job types — never shell templates), and the seed's UPDATE clause can never
 *      flip a founder's toggle;
 *   2. tool_invoke carries the capability gate (capability_missing) and routes the offline guard
 *      through the pure decision with the audible queued_offline_lift carve-out note;
 *   3. the heartbeat writes isolated CASE-guarded (old agents can't disturb it) and records
 *      agent-reported events;
 *   4. the capability registry row exists; badges are measured-state-only; the probe cron is
 *      CLI-only, 42S22-tolerant, and RT-probes at the ruled window;
 *   5. THE NO-AUTONOMY PIN: the host_isolate action namespace appears ONLY in whitelisted files —
 *      any future PR wiring an alert rule, automation, schedule, or sensor to fire isolation
 *      FAILS THIS BUILD;
 *   6. the hermetic PHP suite exists and is wired into CI.
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { execSync } = require('node:child_process');

const { REPO_ROOT } = require('./_helpers');

function readN(rel) { return fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n'); }

const MIG = readN('portal/db/migrations/2026-07-31_phase6_1c_isolation.sql');
const LIB = readN('portal/lib/isolation.php');
const TOOLS = readN('portal/lib/tools.php');
const CAPS = readN('portal/lib/capabilities.php');
const HEARTBEAT = readN('portal/public/api/heartbeat.php');
const AGENT_PAGE = readN('portal/public/agent.php');
const DASHBOARD = readN('portal/public/index.php');
const CRON = readN('portal/cron/isolation_watch.php');
const SUITE = readN('portal/tests/isolation_test.php');
const CI = readN('.github/workflows/ci.yml');

test('migration: measured column + both actions seeded DISABLED, destructive, approval-gated', () => {
  assert.match(MIG, /ADD COLUMN isolated TINYINT\(1\) NOT NULL DEFAULT 0/, 'agents.isolated must be additive with a truthful default');
  for (const id of ['host_isolate', 'host_isolate_lift']) {
    const row = MIG.match(new RegExp("\\('" + id + "'[\\s\\S]*?'destructive', 1, 1, 0\\)"));
    assert.ok(row, `seed row for ${id} must end destructive / blast 1 / requires_approval=1 / is_enabled=0`);
    assert.ok(MIG.includes(`'${id}', ''`), `${id} payload_tmpl must be EMPTY (dedicated job type, no shell template)`);
  }
  assert.equal((MIG.match(/"maxLength":200/g) || []).length, 2, 'both reason params bounded at 200 (D2)');
  const upd = MIG.slice(MIG.lastIndexOf('ON DUPLICATE KEY UPDATE'));
  assert.ok(!/is_enabled/.test(upd), 'the seed UPDATE clause must NEVER touch is_enabled (a re-run cannot flip the founder\'s toggle)');
  assert.match(MIG, /42S22|either order/i, 'the runbook must record deploy-order tolerance');
});

test('the pure library carries the ruled decisions', () => {
  assert.match(LIB, /function mp_isolation_required_capability\(string \$jobType\): \?string/, 'capability map must exist');
  assert.match(LIB, /function mp_isolation_offline_decision\(string \$actionId, string \$tier, bool \$online\): array/, 'the offline decision must be pure');
  assert.match(LIB, /'queued_offline_lift'/, 'the carve-out note string must exist');
  assert.match(LIB, /function mp_isolation_silent_secs\(\): int\s*\{\s*return 900;/, 'the ruled 900s window must be the constant');
  assert.match(LIB, /self_lift_deadman/, 'dead-man self-lift event kind must exist');
  assert.match(LIB, /lift_external/, 'external-removal event kind must exist');
  assert.match(LIB, /function mp_isolation_badge\(\$isolatedRaw, \?array \$invocation\): \?array/, 'the badge fold must be pure');
  assert.ok(!/require_once/.test(LIB), 'the library must stay pure (no requires — callers wire alert/audit functions)');
  assert.ok(!/tool_invoke\s*\(/.test(LIB), 'the library must NEVER be able to fire an action');
});

test('tool_invoke: capability gate + carve-out routing + audible audit note', () => {
  assert.match(TOOLS, /require_once __DIR__ . '\/isolation\.php';/, 'tools must load the isolation library');
  assert.match(TOOLS, /\$reqCap = mp_isolation_required_capability\(\$jobType\);/, 'the capability gate must consult the map');
  assert.match(TOOLS, /'capability_missing'/, 'the refusal must be audited as capability_missing');
  const gateAt = TOOLS.indexOf('mp_isolation_required_capability($jobType)');
  const invAt = TOOLS.indexOf('INSERT INTO tool_invocations');
  assert.ok(gateAt > 0 && invAt > gateAt, 'the gate must run BEFORE the invocation ledger row (denied runs leave no partial row)');
  assert.match(TOOLS, /\$od = mp_isolation_offline_decision\(\$actionId, \$tier, \$online\);/, 'the offline guard must route through the pure decision');
  assert.match(TOOLS, /note=\$offlineNote|\$offlineNote !== ''/, 'the audit line must carry the carve-out note');
});

test('heartbeat: measured state CASE-guarded + agent-reported events recorded', () => {
  assert.match(HEARTBEAT, /isolated\s+= CASE WHEN \? IS NOT NULL THEN \? ELSE isolated\s+END/, 'isolated must write CASE-guarded (unreported never disturbs the stored value)');
  assert.match(HEARTBEAT, /mp_isolation_sanitize_state\(\$in\['isolated'\] \?\? null\)/, 'the state must be sanitized closed-world');
  assert.match(HEARTBEAT, /mp_isolation_sanitize_event\(\$in\['isolation_event'\] \?\? null\)/, 'the event must be sanitized closed-world');
  assert.match(HEARTBEAT, /isolation_record_event\(db\(\), \(int\)\$agent\['id'\], \$isoEvent/, 'events must be recorded after the write');
  assert.match(HEARTBEAT, /best-effort/i, 'event recording must never fail a heartbeat');
  const fb = HEARTBEAT.split('42S22')[1] || '';
  assert.ok(!/isolated/.test(fb.split('UPDATE agents')[1] || ''), 'the pre-migration fallback must NOT reference the new column');
});

test('registry, badges, and the probe cron are honest and measured', () => {
  assert.match(CAPS, /'action_host_isolate' => \['label' => 'Governed host isolation \(6\.1c\)', 'platforms' => \['windows'\], 'min_version' => null\]/,
    'the capability registry row must exist with no invented minimum');
  assert.match(AGENT_PAGE, /mp_isolation_badge\(\$agent\['isolated'\], \$isoInv\)/, 'the device page badge must come from the pure fold');
  assert.match(AGENT_PAGE, /\$agent\['isolated'\] \?\? 0/, 'the device page must tolerate the pre-migration column');
  assert.match(DASHBOARD, /\$r\['isolated'\] \?\? 0/, 'the dashboard tag must tolerate the pre-migration column');
  assert.match(CRON, /PHP_SAPI !== 'cli'/, 'the probe cron must be CLI-only');
  assert.match(CRON, /42S22/, 'the probe cron must tolerate the pre-migration column');
  assert.match(CRON, /rt_agent_online\(\$aid\)/, 'the probe must actively contact the device (D5)');
  assert.match(CRON, /'isolated_device_silent'/, 'the probe alert rule key must exist');
  assert.match(CRON, /maintenance_active_for_agent/, 'maintenance windows must suppress the probe');
  assert.match(CRON, /\*\/5 \* \* \* \*/, 'the cron docblock must carry the every-5-minutes schedule');
});

test('THE NO-AUTONOMY PIN: the host_isolate namespace is confined to whitelisted files', () => {
  // The action ids are the firing pins of isolation. Any appearance outside this list — an alert
  // rule, an automation, a scheduler, a sensor hook — is a build failure, not a doc promise.
  const ALLOWED = new Set([
    'portal/db/migrations/2026-07-31_phase6_1c_isolation.sql',
    'portal/lib/isolation.php',
    'portal/lib/tools.php',
    'portal/lib/capabilities.php',
    'portal/public/agent.php',
    'portal/tests/isolation_test.php',
    // The protected-migration machinery names the action ids to CHECK the seeded rows (audit text,
    // applier verification, hermetic scenario stubs + fixtures) — never to fire them. Server-side,
    // CLI-only, invoked solely by the pinned protected-migration path.
    'tools/deploy/apply_phase6_1c_migration.php',
    'tools/deploy/remote_migrate.sh',
    'tools/deploy/tests/isolation_migration_fixture_tests.php',
    'tools/deploy/tests/run_migration_scenarios.sh',
    'tests/repo/phase6_1c_isolation.test.js',
    'tests/repo/phase6_r3_capabilities.test.js',
    'docs/PHASE_6_1C_GOVERNED_HOST_ISOLATION.md',
    'docs/PHASE_6_1C_IMPLEMENTATION_SPEC.md',
    'docs/PHASE_6_KICKOFF.md',
  ]);
  const out = execSync('git grep -l -E "host_isolate" -- .', { cwd: REPO_ROOT, encoding: 'utf8' });
  const files = out.split('\n').map((s) => s.trim()).filter(Boolean);
  assert.ok(files.length > 0, 'the pin found nothing — enumeration is broken, failing rather than passing vacuously');
  for (const f of files) {
    assert.ok(ALLOWED.has(f), `host_isolate appears in NON-WHITELISTED file: ${f} — wire it through the governed gate or update this guard deliberately`);
  }
  // And the inverse: the places autonomy WOULD live must be clean.
  for (const f of ['portal/lib/alerts.php', 'portal/lib/automation.php', 'portal/cron/alerts_dispatch.php']) {
    const p = path.join(REPO_ROOT, f);
    if (fs.existsSync(p)) assert.ok(!/host_isolate/.test(readN(f)), `${f} must never reference the isolation actions`);
  }
});

test('the hermetic suite exists and is wired into CI', () => {
  assert.match(SUITE, /PHP_SAPI !== 'cli'/, 'the suite must be CLI-only');
  assert.match(SUITE, /queued_offline_lift/, 'the suite must pin the carve-out row of the decision table');
  assert.match(SUITE, /capability/ , 'the suite must exercise the capability map');
  assert.match(CI, /php portal\/tests\/isolation_test\.php/, 'CI must run the hermetic suite');
});
