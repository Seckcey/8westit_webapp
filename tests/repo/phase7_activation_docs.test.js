'use strict';
/** Phase 7 pool-activation authority guard: current docs must agree on the two-stage boundary. */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const RUNBOOK = read('docs/PHASE_7_POOL_ACTIVATION_READINESS.md');
const NEXT = read('NEXT.md');
const CLAUDE = read('CLAUDE.md');
const ROADMAP = read('docs/MILEPOST_PRODUCT_ROADMAP.md');
const T0 = read('docs/PHASE_7_T0_TENANCY_DECISIONS.md');
const T6 = read('docs/PHASE_7_T6_TENANT_LIFECYCLE.md');
const SAMPLE = read('portal/config/config.sample.php');
const SIGNING = read('docs/security/AUTHENTICODE_WIDER_ROLLOUT_GATE.md');
const README = read('README.md');
const DEPLOYMENT = read('DEPLOYMENT.md');
const SIGNING_README = read('agent/signing/README.md');

test('the activation runbook separates house-only activation from first-client admission', () => {
  assert.match(RUNBOOK, /Status: non-activating engineering slice/);
  assert.match(RUNBOOK, /Stage A — house-only pool activation/);
  assert.match(RUNBOOK, /Stage B — first-client onboarding/);
  assert.match(RUNBOOK, /First-client\s+onboarding is NO-GO/);
  assert.match(RUNBOOK, /From the moment its one-shot admission gate is opened, rollback to\s+`single` is forbidden/);
  assert.match(RUNBOOK, /tenancy\.admission\.enabled/);
  assert.match(RUNBOOK, /tenant_admission_events/);
  assert.match(RUNBOOK, /MP_LOCK_FILE/);
  assert.match(RUNBOOK, /MP_RELOAD_CMD/);
  assert.match(RUNBOOK, /T-2 and T-6 appliers' read-only `introspect` commands/);
});

test('current authority records both Stage-B blockers and the irreversible mode boundary', () => {
  for (const [name, doc] of [['NEXT.md', NEXT], ['CLAUDE.md', CLAUDE], ['roadmap', ROADMAP]]) {
    assert.match(doc, /Stage B[\s\S]{0,400}NO-GO/i, `${name} must state the Stage-B NO-GO`);
    assert.match(doc, /reclaim[\s\S]{0,300}(RESTRICT|close-with-RESTRICT)/i,
      `${name} must record the unresolved lifecycle ruling`);
    assert.match(doc, /per-tenant cron[\s\S]{0,180}(isolation|fault|starv)/i,
      `${name} must record the cron availability blocker`);
    assert.match(doc, /(non-house|second tenant)[\s\S]{0,240}(single)[\s\S]{0,120}(forbidden|refus)/i,
      `${name} must prohibit rollback to single after non-house ownership exists`);
    assert.match(doc, /admission[\s\S]{0,180}(single)[\s\S]{0,120}(forbidden|refus)/i,
      `${name} must prohibit rollback to single once the admission gate opens`);
  }
});

test('the old pre-Phase-7 hard rules and queue claims cannot return', () => {
  assert.doesNotMatch(CLAUDE, /\*\*Single-tenant portal:\*\*/);
  assert.doesNotMatch(CLAUDE, /does \*\*not\*\* authorize building\s+tenancy now/);
  assert.match(CLAUDE, /\*\*Tenancy boundary:\*\*/);
  assert.doesNotMatch(NEXT, /The rollout plan has eight slices; two are finished/);
  assert.doesNotMatch(NEXT, /Nothing below is blocked on engineering/);
  assert.doesNotMatch(NEXT, /Open for the founder before a second real MSP/);
  assert.doesNotMatch(ROADMAP, /\| 6, 7, 8, 9 \|[^\n]*Predominantly UNBUILT/);
  assert.match(ROADMAP, /Last revised: 2026-08-10/);
});

test('T-0 and T-6 tell the truth about reclaim versus the implemented lifecycle', () => {
  assert.match(T0, /### 10\.3 Devices with no customer/);
  assert.match(T0, /ruling is still authoritative but is not\s*(?:>\s*)?implemented/i);
  assert.match(T0, /reserved\s+8 West house client/);
  assert.match(T6, /implemented the bounded lifecycle UI/i);
  assert.match(T6, /did \*\*not\*\* implement the founder-approved T-0/i);
  assert.match(T6, /closes with RESTRICT/i);
});

test('operator-facing config and status docs point to the guarded activation contract', () => {
  assert.match(SAMPLE, /only accepted values are the EXACT strings/);
  assert.match(SAMPLE, /single.*refuses once the registry contains/s);
  for (const [name, doc] of [
    ['config sample', SAMPLE], ['NEXT.md', NEXT], ['CLAUDE.md', CLAUDE],
    ['roadmap', ROADMAP], ['README.md', README], ['DEPLOYMENT.md', DEPLOYMENT],
  ]) {
    assert.match(doc, /PHASE_7_POOL_ACTIVATION_READINESS\.md/,
      `${name} must link the activation authority`);
  }
});

test('current signing docs agree that rollout is approved one named client at a time', () => {
  for (const [name, doc] of [
    ['signing gate', SIGNING], ['README.md', README], ['DEPLOYMENT.md', DEPLOYMENT],
    ['signing README', SIGNING_README], ['CLAUDE.md', CLAUDE], ['roadmap', ROADMAP],
  ]) {
    assert.match(doc, /OPEN[\s\S]{0,180}client-by-client/i,
      `${name} must carry the current client-by-client gate`);
    assert.match(doc, /Frankie[\s\S]{0,180}(explicit|separate|each|named).*approv/i,
      `${name} must retain Frankie as the per-client approver`);
  }
});
