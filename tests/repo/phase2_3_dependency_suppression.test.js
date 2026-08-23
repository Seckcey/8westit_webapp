'use strict';
/**
 * Phase 2.3 slice 3 — dependency-aware notification suppression guard.
 *
 * Runs the hermetic suite (portal/tests/alert_dependency_test.php — pure, DB-free) in CI, and
 * statically pins the slice's safety posture:
 *   - the decision lib is PURE and fails toward DELIVERY (a broken config can only ever mean too
 *     many notifications, never too few);
 *   - suppression is RECORDED, never silent: alert_enqueue writes status='skipped' + the reason
 *     instead of dropping the rows;
 *   - alerts themselves are untouched — the suppression seam exists only at the enqueue and the
 *     reminder skip; alert_insert/alert_resolve carry no suppression parameter;
 *   - `alert_dependency` is a SERVER-ONLY policy key: authorable on the admin Policies page but
 *     stripped from the agent payload and excluded from the policy etag (lockstep pinned in
 *     phase1f1_policy_core.test.js);
 *   - absent policy key = byte-identical behaviour (the DB glue fail-closes to no-suppression).
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');

const IN_CI = process.env.GITHUB_ACTIONS === 'true';
const readN = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');

const DLIB = readN('portal/lib/alert_dependency.php');
const ALERTS = readN('portal/lib/alerts.php');
const CRON = readN('portal/cron/alerts_dispatch.php');
const ADMIN = readN('portal/lib/policy_admin.php');

test('the hermetic dependency-suppression suite passes', (t) => {
  let stdout;
  try {
    stdout = execFileSync('php', ['portal/tests/alert_dependency_test.php'], { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') {
      if (IN_CI) assert.fail('php is unavailable in CI — the dependency-suppression test must not skip');
      t.skip('php CLI not available locally');
      return;
    }
    assert.fail(`PHP dependency-suppression test failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.match(stdout, /PHASE 2\.3\.3 DEPENDENCY-SUPPRESSION TESTS PASSED/, stdout);
});

test('the decision lib is pure and single-hop', () => {
  const code = DLIB.replace(/\/\*[\s\S]*?\*\//g, '');
  assert.ok(!/\bdb\(\)|\bcfg\(\)|require(_once)? /.test(code), 'lib/alert_dependency.php must stay pure');
  for (const forbidden of [/INSERT\s/i, /UPDATE\s/i, /DELETE\s/i, /SELECT\s/i, /PDO/, /alert_enqueue\(/]) {
    assert.doesNotMatch(code, forbidden, `the decision lib must not ${forbidden} — decisions only`);
  }
  for (const fn of ['function mp_alert_dependency_gateway(array $effectiveDoc): ?int',
                    'function mp_alert_dependency_decide(int $agentId, ?int $agentClientId, ?int $gatewayId,']) {
    assert.ok(DLIB.includes(fn), `must define ${fn}`);
  }
});

test('the DB glue fails toward DELIVERY on every error', () => {
  const start = ALERTS.indexOf('function alert_dependency_suppression(');
  assert.ok(start >= 0, 'alert_dependency_suppression() must exist in lib/alerts.php');
  const body = ALERTS.slice(start, ALERTS.indexOf('function ', start + 10));
  // The memo key is (effective tenant, agent) since Phase 7 Slice B — $ck, not $agentId. The
  // property pinned here is unchanged: any Throwable resolves to NO suppression.
  assert.match(body, /catch \(Throwable \$e\) \{\s*\n\s*return \$cache\[\$ck\] = \$no;/,
    'any Throwable must resolve to NO suppression (fail toward delivery, never toward silence)');
  assert.match(body, /mp_alert_dependency_decide\(/, 'the glue must route through the pure decision');
  assert.match(body, /rule_key='offline' AND status IN\('open','acked'\)/,
    "gateway-down evidence must be the gateway's ACTIVE offline alert (or its offline window)");
});

test('suppression is recorded as skipped rows, never a silent drop', () => {
  const start = ALERTS.indexOf('function alert_enqueue(');
  const body = ALERTS.slice(start, ALERTS.indexOf('function ', start + 10));
  assert.match(body, /\$status = \$suppressReason !== null \? 'skipped' : 'pending';/,
    'alert_enqueue must write the SAME rows with status=skipped when suppressing');
  assert.match(body, /\$err\s+= \$suppressReason !== null \? mb_substr\(\$suppressReason, 0, 255\) : '';/,
    'the suppression reason must be recorded on each skipped row');
});

test('the suppression seam exists ONLY at notification time (alerts stay truthful)', () => {
  // alert_insert and alert_resolve must not grow a suppression parameter — the alert lifecycle
  // (open/escalate/resolve, the board, MTTA math) is never suppressed, only its notifications.
  assert.match(ALERTS, /function alert_insert\(PDO \$pdo, int \$agentId, string \$ruleKey, string \$mk, string \$inst, string \$sev,\n\s*string \$op, \?float \$thr, \?float \$val, string \$msg, string \$now\): int/,
    'alert_insert must keep its suppression-free signature');
  assert.match(ALERTS, /function alert_resolve\(PDO \$pdo, int \$alertId, \?float \$val, string \$now\): void/,
    'alert_resolve must keep its suppression-free signature');
  // Every engine enqueue site must consult the dependency seam.
  const enqueueSites = (ALERTS.match(/alert_enqueue\(\$pdo, [^;]*alert_dependency_reason\(\$pdo, [^)]*\)\);/g) || []).length;
  assert.ok(enqueueSites >= 5,
    `the open/escalate/resolve + offline open/resolve enqueue sites must consult alert_dependency_reason() (found ${enqueueSites})`);
  // The reminder chain skips (no reminder while suppressed) — symmetric with maintenance.
  assert.match(CRON, /if \(alert_dependency_reason\(\$pdo, \(int\)\$al\['agent_id'\]\) !== null\) continue;/,
    'the reminder loop must skip dependency-suppressed devices');
});

test('alert_dependency is authorable-but-server-only, with strict validation', () => {
  assert.match(ADMIN, /'monitor_services', 'monitor_processes', 'monitor_event_logs', 'alert_dependency', 'sensor_av_posture', 'sensor_rw_canary', 'sensor_usb_storage'\]/,
    'the authorable-key list must include Smarter Alerts directives, alert_dependency, and the later sensor keys');
  assert.match(ADMIN, /case 'alert_dependency':/, 'policy_validate_doc must own an alert_dependency case');
  assert.match(ADMIN, /only gateway_device/, 'unknown subkeys must be refused');
  // The server-only etag exclusion is pinned in phase1f1_policy_core.test.js. The former agent
  // payload endpoint (api/svc/agent_policy.php) was retired 2026-08-09, so alert_dependency
  // structurally cannot reach an agent: heartbeat.php hands out only specific sanitized
  // directive keys, never the full effective doc.
});
