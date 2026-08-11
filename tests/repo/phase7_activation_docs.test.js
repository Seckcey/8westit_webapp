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

test('the activation runbook records completed Stage A and keeps Stage B controlled', () => {
  assert.match(RUNBOOK, /Stage A is complete and production runs\s+`tenancy\.mode = 'pool'`/);
  assert.match(RUNBOOK, /Stage A — house-only pool activation \(complete\)/);
  assert.match(RUNBOOK, /Stage B — controlled first-client admission/);
  assert.match(RUNBOOK, /lifecycle release is deployed at `55d6575987c6e36871aa7e82bc0709cee709331f`/i);
  assert.match(RUNBOOK, /post-deploy audit `31460737023`/i);
  assert.match(RUNBOOK, /From the moment (?:its one-shot admission gate|that gate) is opened,\s+rollback to `single` is forbidden/);
  assert.match(RUNBOOK, /tenancy\.admission\.enabled/);
  assert.match(RUNBOOK, /tenant_admission_events/);
  assert.match(RUNBOOK, /automatic[ -]provisioning receiver[\s\S]{0,220}DEFAULT-OFF/i);
  assert.match(RUNBOOK, /fact-derived onboarding implemented/i);
  assert.match(RUNBOOK, /no mutable wizard-state/i);
  assert.match(RUNBOOK, /MP_LOCK_FILE/);
  assert.match(RUNBOOK, /MP_RELOAD_CMD/);
  assert.match(RUNBOOK, /T-2 and T-6 appliers' read-only `introspect` commands/);
});

test('current authority records the live pool and lifecycle, remaining Stage-B gate, and irreversible boundary', () => {
  for (const [name, doc] of [['NEXT.md', NEXT], ['CLAUDE.md', CLAUDE], ['roadmap', ROADMAP]]) {
    assert.match(doc, /(Stage A[^\n]{0,120}(complete|live)|POOL LIVE)/i,
      `${name} must record completed house-only pool activation`);
    assert.match(doc, /55d6575987c6e36871aa7e82bc0709cee709331f/,
      `${name} must record the current lifecycle production SHA`);
    assert.match(doc, /31460685148[\s\S]{0,220}31460737023/,
      `${name} must record protected lifecycle deploy and post-audit evidence`);
    assert.match(doc, /(2d6a5f7[\s\S]{0,300}(cron|metrics|containment)|(cron|metrics|containment)[\s\S]{0,300}2d6a5f7)/i,
      `${name} must record the deployed cron and metrics containment release`);
    assert.match(doc, /(Stage B|named MSP)[\s\S]{0,420}(exact|specifically|named)[- ]?(slug|client|MSP)/i,
      `${name} must keep first-client admission exact and separately approved`);
    assert.match(doc, /(non-house|second tenant)[\s\S]{0,240}(single)[\s\S]{0,120}(forbidden|refus)/i,
      `${name} must prohibit rollback to single after non-house ownership exists`);
    assert.match(doc, /admission[\s\S]{0,180}(single)[\s\S]{0,120}(forbidden|refus)/i,
      `${name} must prohibit rollback to single once the admission gate opens`);
    assert.match(doc, /automatic[ -]provisioning[\s\S]{0,420}default-off/i,
      `${name} must keep the provisioning receiver default-off pending its own release`);
    assert.match(doc, /(?:receipt-bound|fact-derived)[\s\S]{0,220}(?:first-login|checklist)/i,
      `${name} must record the implemented fact-derived first-login checklist`);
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
  assert.match(T0, /ruling is now implemented by the current\s*(?:>\s*)?lifecycle slice/i);
  assert.match(T0, /8 West Reclaimed Devices/);
  assert.match(T6, /founder-approved endpoint-reclaim\s+contract completed/i);
  assert.match(T6, /one transaction/i);
  assert.match(T6, /preserves the first `origin_tenant_id`/i);
  assert.match(T6, /Reactivation is deliberately status-only/i);
  assert.match(T6, /dead-lettered service-outbox rows/i);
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
