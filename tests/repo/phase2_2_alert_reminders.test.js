'use strict';
/**
 * Phase 2.2 slice — unacked-alert reminder chain guard.
 *
 * Runs the hermetic reminder suite (portal/tests/alert_reminder_test.php — pure, DB-FREE) in CI,
 * and statically pins the safety posture: DEFAULT OFF (the cron section is gated on a parsed
 * config that fails closed to null), reminders flow ONLY through the existing alert_enqueue()
 * outbox (no new sender, no new channel, no schema change), acked alerts are excluded by the
 * status='open' predicate, the maintenance-window hold stays symmetric, and the sample config
 * documents the feature commented-out (shipping it off).
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');

const IN_CI = process.env.GITHUB_ACTIONS === 'true';
const readN = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');

const LIB = readN('portal/lib/alert_reminders.php');
const CRON = readN('portal/cron/alerts_dispatch.php');
const SAMPLE = readN('portal/config/config.sample.php');

test('the hermetic reminder suite passes', (t) => {
  let stdout;
  try {
    stdout = execFileSync('php', ['portal/tests/alert_reminder_test.php'], { cwd: REPO_ROOT, encoding: 'utf8' });
    stdout += execFileSync('php', ['portal/tests/feature_customer_scope_test.php'], { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') {
      if (IN_CI) assert.fail('php is unavailable in CI — the reminder test must not skip');
      t.skip('php CLI not available locally');
      return;
    }
    assert.fail(`PHP reminder test failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.match(stdout, /PHASE 2\.2 REMINDER TESTS PASSED/, stdout);
});

test('lib/alert_reminders.php is pure and fails closed to OFF', () => {
  const code = LIB.replace(/\/\*[\s\S]*?\*\//g, '');
  assert.ok(!/\bdb\(\)|\bcfg\(\)|require(_once)? /.test(code), 'the reminder lib must stay pure');
  assert.ok(LIB.includes('function mp_reminder_config(array $alertsCfg): ?array'), 'config parser present');
  assert.ok(LIB.includes('function mp_reminder_due(int $openedTs, ?int $lastReminderTs, array $rcfg, int $nowTs): bool'), 'due-ness present');
  assert.ok(LIB.includes('function mp_reminder_tier_recipients(int $openedTs, int $nowTs, array $rcfg): array'), 'tier-recipient resolution present (v2)');
  assert.match(LIB, /never "spam someone unintended"/, 'the tier fail-closed posture must stay documented');
  assert.match(LIB, /return null;/, 'invalid config must parse to null (OFF), never to a default-on shape');
  for (const forbidden of [/INSERT\s/i, /UPDATE\s/i, /DELETE\s/i, /mail\(|webhook_send|mailer_send/i]) {
    assert.doesNotMatch(LIB, forbidden, `the reminder lib must not ${forbidden} — decisions only`);
  }
});

test('the cron section is default-off, outbox-only, ack-respecting, and maintenance-symmetric', () => {
  assert.match(CRON, /\$rcfg = mp_reminder_config\(/, 'the cron must parse config through the pure lib');
  assert.match(CRON, /if \(\$rcfg !== null && \$reminderClients !== \[\]\) \{/, 'the entire reminder section must require a parsed config and admitted clients');
  assert.match(CRON, /a\.status='open' AND ag\.is_archived=0 AND a\.opened_at <= \?/, "candidates must be open and active — acknowledging or archiving stops reminders");
  assert.match(CRON, /maintenance_active_for_agent\(\(int\)\$al\['agent_id'\], \$nowTs\)/, 'the maintenance hold must stay symmetric with detection');
  assert.match(CRON, /mp_alert_remind_candidate\(\$pdo, tenant_require\(\), \(int\)\$al\['id'\]/,
    'each candidate must recheck due-ness under the transaction lock');
  assert.match(CRON, /alert_enqueue\(\$tx, \$alertId, 'open', mp_reminder_tier_recipients\(/,
    'reminders must flow through the EXISTING outbox enqueue, widening recipients via the tier fn — no new sender');
  assert.match(CRON, /LIMIT 200/, 'the candidate sweep must stay bounded');
  // No new channel/sender/schema anywhere in the slice.
  for (const forbidden of [/CREATE TABLE/i, /ALTER TABLE/i, /new PDO/i]) {
    assert.doesNotMatch(CRON, forbidden, `the cron must not ${forbidden}`);
  }
  // The reminder-derivation predicate (original open enqueue lands at detection time) must survive.
  assert.match(CRON, /d\.created_at > DATE_ADD\(a\.opened_at, INTERVAL 2 MINUTE\)/,
    'the reminder-vs-original derivation window must stay');
});

test('the Alerts page states the escalation state TRUTHFULLY (from the fail-closed parse, read-only)', () => {
  const page = readN('portal/public/alerts.php');
  assert.match(page, /require_once __DIR__ \. '\/\.\.\/lib\/alert_reminders\.php'/, 'the page must use the same parse the cron uses');
  assert.match(page, /mp_reminder_config\(is_array\(\$alertsCfg\) \? \$alertsCfg : \[\]\)/, 'the status line must come from the parse, never a hardcoded claim');
  assert.match(page, /if \(\$rcfg === null\): \?>\s*Follow-up reminders are <b>off<\/b>/, 'the OFF state must be stated honestly in staff-friendly language');
  assert.match(page, /Acknowledging an alert stops its reminders\./, 'the ack semantics must be stated');
});

test('the sample config ships the feature OFF (commented example only)', () => {
  assert.match(SAMPLE, /'escalation' =>/, 'the sample must document the escalation config');
  const line = SAMPLE.split('\n').find((l) => l.includes("'escalation' =>"));
  assert.ok(line && /^\s*\/\//.test(line), 'the escalation example must be COMMENTED OUT — absent = OFF is the shipped default');
  assert.match(SAMPLE, /ABSENT = OFF/i, 'the sample must state that absent means off');
});
