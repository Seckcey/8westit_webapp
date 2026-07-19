'use strict';
/**
 * Phase 2.2 slice — Microsoft Teams delivery channel guard.
 *
 * Runs the hermetic payload suite (portal/tests/webhook_payload_test.php — pure, DB-FREE) in CI,
 * and statically pins: the sender's 'teams' case flows through the PURE payload builder (no
 * inline JSON assembly), the enqueue allowlist accepts 'teams' with the same https-only rule,
 * the payload lib stays pure, and the sample config documents the channel commented-out.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');

const IN_CI = process.env.GITHUB_ACTIONS === 'true';
const readN = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');

const PAYLOADS = readN('portal/lib/webhook_payloads.php');
const SENDER = readN('portal/lib/webhook.php');
const ALERTS = readN('portal/lib/alerts.php');
const SAMPLE = readN('portal/config/config.sample.php');

test('the hermetic webhook-payload suite passes', (t) => {
  let stdout;
  try {
    stdout = execFileSync('php', ['portal/tests/webhook_payload_test.php'], { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') {
      if (IN_CI) assert.fail('php is unavailable in CI — the payload test must not skip');
      t.skip('php CLI not available locally');
      return;
    }
    assert.fail(`PHP payload test failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.match(stdout, /PHASE 2\.2 WEBHOOK-PAYLOAD TESTS PASSED/, stdout);
});

test('the payload lib is pure and json_encode-only (injection-safe by construction)', () => {
  const code = PAYLOADS.replace(/\/\*[\s\S]*?\*\//g, '');
  assert.ok(!/\bdb\(\)|\bcfg\(\)|require(_once)? |curl_/.test(code), 'the payload lib must stay pure (no bootstrap/db/network)');
  assert.ok(PAYLOADS.includes('function mp_teams_webhook_payload(string $subject, string $body): string'), 'builder present');
  assert.match(code, /json_encode\(/, 'payloads must be built by json_encode, never string concatenation');
});

test('the sender wires teams through the pure builder; the enqueue allowlist accepts it', () => {
  assert.match(SENDER, /case 'teams':/, "webhook_send must handle the 'teams' type");
  assert.match(SENDER, /mp_teams_webhook_payload\(\$subject, \$body\)/, 'the teams case must use the tested builder');
  assert.match(SENDER, /require_once __DIR__ \. '\/webhook_payloads\.php'/, 'the sender must require the payload lib');
  assert.match(ALERTS, /\['slack', 'discord', 'teams', 'generic'\]/, "webhook_target_string must accept 'teams' (https-only rule unchanged)");
});

test('the sample config documents the teams channel commented-out', () => {
  const line = SAMPLE.split('\n').find((l) => l.includes("'teams'"));
  assert.ok(line, 'the sample must show a teams webhook example');
  assert.ok(/^\s*\/\//.test(line), 'the teams example must be commented out');
});
