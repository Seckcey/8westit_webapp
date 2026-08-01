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
  assert.match(CAPS, /'action_host_isolate' => \['label' => 'Governed host isolation \(6\.1c\)', 'platforms' => \['windows'\], 'min_version' => '1\.11\.0'\]/,
    'the capability registry row must record 1.11.0 (the i2 build that ships it — moved from null deliberately in the i2 PR)');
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
    // i3 drill repair: the jobs.job_type ENUM widen names both isolation job types (the dispatch-side
    // gap drill 2 evidenced) — registry/dispatch parity DDL, never a firing path.
    'portal/db/migrations/2026-08-01_phase6_1c_jobs_enum.sql',
    'portal/lib/isolation.php',
    'portal/lib/tools.php',
    'portal/lib/capabilities.php',
    'portal/public/agent.php',
    'portal/tests/isolation_test.php',
    // The hermetic capability suite names action_host_isolate to PIN its registry minimum (A9) —
    // visibility only, it cannot fire anything.
    'portal/tests/capabilities_test.php',
    // The protected-migration machinery names the action ids to CHECK the seeded rows (audit text,
    // applier verification, hermetic scenario stubs + fixtures) — never to fire them. Server-side,
    // CLI-only, invoked solely by the pinned protected-migration path.
    'tools/deploy/apply_phase6_1c_migration.php',
    'tools/deploy/apply_phase6_1c_jobs_enum_migration.php',
    'tools/deploy/remote_migrate.sh',
    'tools/deploy/tests/isolation_migration_fixture_tests.php',
    'tools/deploy/tests/jobs_enum_migration_fixture_tests.php',
    'tools/deploy/tests/run_migration_scenarios.sh',
    'tests/repo/phase6_1c_isolation.test.js',
    'tests/repo/phase6_1c_jobs_enum.test.js',
    'tests/repo/phase6_r3_capabilities.test.js',
    // i2 agent side: the Worker job branch, the firewall manager, and the harness legitimately
    // name the job types (handling them / pinning the boundaries) — never firing them.
    'agent/EightWestAgent/Worker.cs',
    'agent/EightWestAgent/IsolationManager.cs',
    'agent/EightWestAgent.Tests/Program.cs',
    'docs/PHASE_6_1C_GOVERNED_HOST_ISOLATION.md',
    'docs/PHASE_6_1C_IMPLEMENTATION_SPEC.md',
    'docs/PHASE_6_1C_I3_DRILL_RUNBOOK.md',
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

test('i2 AGENT: firewall access is confined to IsolationManager.cs — no shelling, nowhere else', () => {
  // The design §9 hard boundary, pinned statically exactly as 6.1a's were (spec §3.4):
  // the native firewall API name may appear ONLY inside IsolationManager.cs, and the firewall
  // CLI may appear NOWHERE in agent code — containment logic never leaves the guard's reach.
  const AGENT = readN('agent/EightWestAgent/IsolationManager.cs');
  const out = execSync('git grep -l -E "INetFwPolicy2|FwPolicy2|HNetCfg" -- "agent/" || true', { cwd: REPO_ROOT, encoding: 'utf8' });
  const apiFiles = out.split('\n').map((s) => s.trim()).filter(Boolean);
  assert.deepEqual(apiFiles, ['agent/EightWestAgent/IsolationManager.cs'],
    `the firewall COM API is referenced outside IsolationManager.cs: ${apiFiles.join(', ')}`);
  const sh = execSync('git grep -l -i -E "netsh|advfirewall" -- "agent/" || true', { cwd: REPO_ROOT, encoding: 'utf8' });
  const shFiles = sh.split('\n').map((s) => s.trim()).filter(Boolean);
  assert.deepEqual(shFiles, [], `the firewall CLI must appear NOWHERE in agent code: ${shFiles.join(', ')}`);
  // The manager itself must never spawn a process (no shell, ever) — comments stripped, the
  // doctrine narration lives in comments and may say "no process spawning" freely.
  const CODE = AGENT.replace(/\/\/[^\n]*/g, '').replace(/\/\*[\s\S]*?\*\//g, '');
  for (const forbidden of [/Process\.Start/, /ProcessStartInfo/, /cmd\.exe/, /powershell/i]) {
    assert.doesNotMatch(CODE, forbidden, `IsolationManager.cs code must not match ${forbidden} — native API only, no shell`);
  }
  // The ruled constants and the owned group are pinned where a drift would fail loudly.
  assert.match(AGENT, /public const string RuleGroup = "Milepost Isolation";/, 'the agent owns exactly the one named group');
  assert.match(AGENT, /public const int DeadManWindowMinutes = 15;/, 'D1: the ruled 15-minute dead-man window');
  assert.match(AGENT, /public const int ReResolveMinutes = 5;/, 'D4: the ruled 5-minute re-resolve cadence');
  for (const sig of ['public static List<RuleSpec> BuildRuleSet(', 'public static bool DeadManDue(',
    'public static bool AllowlistChanged(', 'public static bool SelfCheckPassed(',
    'public static string ParseReason(', 'public static bool Apply(', 'public static bool Remove(',
    'public static bool Reconcile(', 'public static bool GroupPresent(',
    'public static IpSanitizeResult SanitizeIpTokens(', 'public static bool AddressSetMatches(',
    'public static List<string> ParseWfasAddressSet(']) {
    assert.ok(AGENT.includes(sig), `IsolationManager missing seam: ${sig}`);
  }
  // i3 drill-2 repairs (2026-08-01): every rule address must be one WFAS accepts, and a refusal
  // must name the rule + the unwrapped HRESULT — never "target of an invocation" again.
  assert.match(AGENT, /SanitizeIpTokens\(ips\)\.Kept/, 'endpoint pins route through the sanitizer');
  assert.match(AGENT, /SanitizeIpTokens\(dnsResolvers\)\.Kept/, 'the resolver inventory routes through the sanitizer');
  assert.match(AGENT, /b\[0\] == 0xFE && \(b\[1\] & 0xC0\) == 0xC0/, 'the fec0::/10 site-local drop exists (drill-2 root cause)');
  assert.match(AGENT, /sanitized=/, 'the success receipt reports dropped tokens by name');
  assert.match(AGENT, /rex\.InnerException != null \? rex\.InnerException\.Message/, 'late-bound COM refusals unwrap to the real HRESULT detail');
  // i3 take-three repairs (2026-08-01): verify compares CANONICAL sets (WFAS may re-render the
  // string) and a verify refusal names the rule, the check, and live-vs-want in the receipt.
  assert.match(AGENT, /AddressSetMatches\(live, spec\.RemoteAddresses\)/, 'verify + reconcile compare canonical address sets, never raw strings');
  assert.match(AGENT, /Verify\(object policy, List<RuleSpec> specs, out string detail\)/, 'verify reports the first failing check');
  assert.match(AGENT, /address mismatch: live=\[/, 'a verify refusal shows live-vs-want addresses in the receipt');
});

test('i2 AGENT: the Worker wires the governed path and nothing autonomous exists', () => {
  const WORKER = readN('agent/EightWestAgent/Worker.cs');
  const HARNESS = readN('agent/EightWestAgent.Tests/Program.cs');
  const STATE = readN('agent/EightWestAgent/AgentState.cs');
  const CSPROJ = readN('agent/EightWestAgent/EightWestAgent.csproj');
  // The job branch: both dedicated types, MarkJobSeen BEFORE execution (idempotency is
  // load-bearing), background thread, the Worker handles them (never the generic shell runner).
  assert.match(WORKER, /if \(type == "host_isolate" \|\| type == "host_isolate_lift"\)/, 'the dedicated job branch must exist');
  const branchAt = WORKER.indexOf('if (type == "host_isolate" || type == "host_isolate_lift")');
  assert.ok(WORKER.indexOf('if (id != 0) _state.MarkJobSeen(id);', branchAt) < WORKER.indexOf('RunHostIsolate(ipayload)', branchAt) + 200
    && WORKER.indexOf('MarkJobSeen', branchAt) < WORKER.indexOf('RunHostIsolate(ipayload)'),
    'MarkJobSeen must precede execution in the isolation branch (a twice-applied isolation is a no-op)');
  assert.match(WORKER, /itype == "host_isolate" \? RunHostIsolate\(ipayload\) : RunHostIsolateLift\(ipayload\)/,
    'the branch dispatches to the two dedicated handlers');
  // Heartbeat: measured state always sent; the event only when pending (spec §3.3).
  assert.match(WORKER, /\["isolated"\] = _state\.Isolated \? 1 : 0,/, 'the heartbeat carries the measured isolated boolean');
  assert.match(WORKER, /body\["isolation_event"\] = _state\.IsolationEvent;/, 'the event rides the heartbeat only when pending');
  // Capability 13 ships the action; the build that ships it is 1.11.0.
  assert.match(WORKER, /"action_host_isolate",/, 'the advertised set carries the i2 capability');
  assert.ok(WORKER.indexOf('"action_host_isolate",') > WORKER.indexOf('"sensor_av_posture",'),
    'the capability appends after the existing set (additive, ordered)');
  assert.match(CSPROJ, /<Version>1\.11\.3<\/Version>/, 'the i3 take-four repair build is 1.11.3 (moved 1.11.2 -> 1.11.3 deliberately; the registry minimum stays 1.11.0 — the capability shipped there)');
  // The ONLY agent-initiated firewall change is the dead-man self-lift: the maintenance path
  // sets the two ruled event kinds, and IsolationManager.Remove appears ONLY in lift contexts.
  assert.match(WORKER, /_state\.IsolationEvent = "self_lift_deadman";/, 'the dead-man self-lift event kind');
  assert.match(WORKER, /_state\.IsolationEvent = "lift_external";/, 'the external-removal (break-glass/tamper) event kind');
  const removals = WORKER.match(/IsolationManager\.Remove\(out receipt\)/g) || [];
  assert.equal(removals.length, 2, 'Remove is called exactly twice in the Worker: the governed lift job + the dead-man');
  assert.match(WORKER, /IsolationManager\.DeadManDue\(/, 'the dead-man routes through the pure predicate');
  assert.match(WORKER, /IsolationManager\.GroupPresent\(\)/, 'the external-removal watch exists');
  assert.match(WORKER, /IsolationManager\.Reconcile\(ManagementPlaneEndpoints\(\), out note\)/, 'the D4 re-resolve runs on cadence');
  // State survives reboot (spec §3.1); the harness pins the pure seams at the moved count.
  assert.match(STATE, /public bool Isolated \{ get; set; \} = false;/, 'the isolated flag persists in AgentState');
  assert.match(STATE, /public string IsolationEvent \{ get; set; \} = "";/, 'the pending event persists (survives a crash before the next heartbeat)');
  assert.match(HARNESS, /caps\.Length == 13/, 'the harness pins the 13-key advertised set');
  assert.match(HARNESS, /IsolationManager\.BuildRuleSet\(/, 'the harness exercises the rule-set builder');
  assert.match(HARNESS, /IsolationManager\.DeadManDue\(/, 'the harness exercises the dead-man boundary');
  assert.match(HARNESS, /IsolationManager\.AllowlistChanged\(/, 'the harness exercises the re-resolve differ');
  assert.match(HARNESS, /IsolationManager\.SanitizeIpTokens\(/, 'the harness exercises the i3 IP sanitizer (drill-2 repair)');
  assert.match(HARNESS, /IsolationManager\.AddressSetMatches\(/, 'the harness exercises the canonical comparator (take-three repair)');
  assert.match(HARNESS, /IsolationManager\.ParseWfasAddressSet\(/, 'the harness exercises the WFAS read-back parser (take-four repair)');
  assert.match(HARNESS, /255\.255\.255\.255/, 'the harness pins the dotquad-mask dialect WFAS actually returns');
});
