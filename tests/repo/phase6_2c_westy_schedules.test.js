'use strict';

/**
 * PHASE 6.2c — WESTY SCHEDULE DRAFTS GUARD (test-only).
 *
 * Pins the r1 stage of docs/PHASE_6_2C_WESTY_DRAFTS_AUTOMATION.md — Westy drafts scheduled tasks,
 * humans approve — without a server, provider, database, or browser:
 *
 *   1. kind="schedule" rides the SAME proposal pipeline: schema, grounding, server-side normalize,
 *      existence re-checks — never a parallel path;
 *   2. grounding is seeded from the REAL script library (names AND ids), not imagination;
 *   3. the apply endpoint saves schedules through the SAME schedule_save() the Scheduled tasks tile
 *      uses — and can NEVER enable anything (schedule_set_enabled is unreachable from Westy paths);
 *   4. the born-OFF truth is visible on the card ("Saves turned OFF"), and a global schedule keeps
 *      the fleet-wide red confirm;
 *   5. 6.2b doctrine is intact: the strict policy validator still gates policy_doc, and
 *      patch_settings can never appear in the drafting layer.
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const ROOT = path.join(__dirname, '..', '..');
const read = (rel) => fs.readFileSync(path.join(ROOT, rel), 'utf8');

const CHAT = read('portal/public/api/assistant_chat.php');
const APPLY = read('portal/public/api/assistant_apply.php');
const LIB = read('portal/lib/westy.php');
const JS = read('portal/public/assets/js/westy.js');
const SCRIPTS = read('portal/lib/scripts.php');

test('kind="schedule" rides the same pipeline: schema, normalizer dispatch, existence re-checks', () => {
  assert.match(LIB, /'enum' => \['policy_doc', 'schedule', 'automation', 'alert_rule'\]/, 'the schema kind enum includes schedule (r2 added automation, r3 added alert_rule)');
  assert.match(LIB, /function westy_proposal_normalize_schedule\(/, 'the schedule normalizer exists');
  assert.match(LIB, /function westy_proposal_resolve_script\(/, 'script existence is a DB resolve step');
  assert.match(LIB, /if \(\$kind === 'schedule'\)\s+return westy_proposal_normalize_schedule\(\$raw\);/,
    'the dispatcher routes schedule to its own normalizer');
  assert.match(CHAT, /westy_proposal_resolve_script\(/, 'the chat endpoint re-checks the script before display');
  assert.ok(CHAT.includes("$proposalOut['schedule']") && CHAT.includes("$p['schedule']"),
    'the chat endpoint passes the normalized schedule payload to the card');
});

test('grounding is seeded from the REAL script library — never imagination', () => {
  assert.match(LIB, /SCHEDULE DRAFTING \(Phase 6\.2c\)/, 'the schedule drafting block exists');
  assert.match(LIB, /REAL script library/, 'the prompt names the real library');
  assert.match(LIB, /SAVES TURNED OFF/, 'the prompt speaks the born-OFF truth');
  assert.match(LIB, /EXACTLY ONE entry/, 'the prompt pins the single-scope rule');
  assert.match(CHAT, /FROM scripts WHERE tenant_id IS NULL OR tenant_id = \? ORDER BY name/,
    'the library comes from the DB, capped, read-only, and tenant-bounded (T-7 catalogue read: NULL = ships with the product)');
});

test('the schedule normalizer mirrors schedule_save() input rules exactly', () => {
  for (const needle of [
    "'interval', 'daily', 'weekly'",        // recurrence allowlist
    "'global', 'site', 'group', 'device'",  // scope allowlist (shared helper)
    'exactly one place',                    // single-scope rule
    '1 to 43200',                           // interval bounds
    '0 = Sunday to 6 = Saturday',           // dow bounds
  ]) {
    assert.ok(LIB.includes(needle), `normalizer pins: ${needle}`);
  }
  assert.match(SCRIPTS, /function schedule_save\(/, 'the shared writer exists (the page path)');
});

test('the apply endpoint saves through the SHARED writer and can NEVER enable', () => {
  assert.match(APPLY, /\$p\['kind'\] \?\? ''\) === 'schedule'/, 'kind dispatch exists');
  assert.match(APPLY, /schedule_save\(/, 'schedules save through the SAME writer the tile uses');
  assert.match(APPLY, /westy_proposal_resolve_script\(/, 'script existence re-checked on apply (untrusted input)');
  assert.match(APPLY, /via=westy/, 'every save is audited via=westy');
  assert.ok(APPLY.includes("audit($uid, null, 'schedule_save'"), 'the schedule save itself is audited');
  assert.match(APPLY, /saved turned OFF/, 'the confirmation speaks the born-OFF truth');
  assert.match(APPLY, /confirm_global/, 'a global schedule keeps the fleet-wide confirm');
  assert.doesNotMatch(APPLY, /schedule_set_enabled/, 'Westy can NEVER touch the gated enable toggle');
  assert.doesNotMatch(APPLY, /is_enabled'\s*=>\s*1/, 'no force-on anywhere in the Westy apply path');
  assert.ok(
    APPLY.indexOf('westy_proposal_normalize(') < APPLY.indexOf('schedule_save('),
    're-validation runs BEFORE the schedule write');
});

test('the plan card shows the schedule in words, the born-OFF line, and no fake draft button', () => {
  assert.match(JS, /Scheduled task: /, 'the card names the schedule kind');
  assert.ok(JS.includes("'Runs: ' + prop.script_label"), 'the card names the real script');
  assert.match(JS, /Saves turned OFF — nothing runs until you approve it and turn it on\./,
    'the born-OFF line is always visible');
  assert.match(JS, /\(isSchedule \|\| isAutomation \|\| isAlertRule\) \? 'draft' : 'activate'/, 'schedules (and r2 fixes, r3 rules) always save in the single-button mode');
  assert.match(JS, /if \(!isSchedule && !isAutomation && !isAlertRule\) row\.appendChild\(draft\)/,
    'no "Save as draft" button on schedules (or r2 fixes, r3 rules) — a saved-OFF row IS the draft');
  assert.match(JS, /This affects EVERY device/, 'the fleet-wide red confirm survives');
});

test('6.2b doctrine is intact', () => {
  assert.match(LIB, /policy_validate_doc\(\$doc\)/, 'the strict validator still gates policy_doc');
  assert.ok(!LIB.includes('patch_settings'), 'patch_settings can never appear in the drafting layer');
  assert.ok(!/'recurrence'\s*=>\s*\[[^\]]*'enum'/.test(LIB),
    'recurrence must not carry an enum — Anthropic rejects enums on union types (field-found 2026-07-31)');
  assert.doesNotMatch(CHAT, /INSERT INTO(?!.*audit_log)/is, 'the chat endpoint stays read-only');
  const fetches = [...JS.matchAll(/fetch\(\s*['"]([^'"]+)['"]/g)].map((m) => m[1]).sort();
  assert.deepEqual(fetches, ['api/assistant_apply.php', 'api/assistant_chat.php'],
    'the bubble JS still calls exactly the two endpoints');
});

test('the hermetic suite covers schedules and stays CI-wired', () => {
  const suite = read('portal/tests/westy_drafts_test.php');
  assert.match(suite, /valid_schedule/, 'the schedule fixture exists');
  assert.match(suite, /exactly one place/, 'the single-scope rule is unit-tested');
  assert.match(suite, /SCHEDULE DRAFTING/, 'the grounding block is unit-tested');
  const ci = read('.github/workflows/ci.yml');
  assert.match(ci, /php portal\/tests\/westy_drafts_test\.php/, 'the suite runs in CI');
});
