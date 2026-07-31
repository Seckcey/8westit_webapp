'use strict';

/**
 * PHASE 6.2c r2 — WESTY AUTOMATIC-FIX DRAFTS GUARD (test-only).
 *
 * Pins the r2 stage of docs/PHASE_6_2C_WESTY_DRAFTS_AUTOMATION.md — Westy drafts alert-triggered
 * fixes, humans approve — without a server, provider, database, or browser:
 *
 *   1. kind="automation" rides the SAME proposal pipeline (schema → normalize → existence +
 *      PREREQUISITE re-checks → human's click on api/assistant_apply.php) — never a parallel path;
 *   2. the normalizer mirrors automation_save()'s own input rules exactly, with sensible defaults
 *      preloaded (cooldown 60, cap 10) so the human just clicks through;
 *   3. prerequisite honesty (spec §3.9): the card narrates the chain (script approved? master
 *      switch on?) and can never pretend to be one click from live — but saving (born OFF) is
 *      always allowed because Phase 4A.2 makes saves harmless;
 *   4. the apply endpoint saves through the SAME automation_save() the tile uses and can NEVER
 *      enable anything (automation_set_enabled is unreachable from any Westy path);
 *   5. provider-compat: NO union-typed schema node carries an enum (field-found 2026-07-31).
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
const AUTOLIB = read('portal/lib/automation.php');

test('kind="automation" rides the same pipeline', () => {
  assert.match(LIB, /'enum' => \['policy_doc', 'schedule', 'automation', 'alert_rule'\]/, 'the kind enum gains automation (r3 later added alert_rule)');
  assert.match(LIB, /function westy_proposal_normalize_automation\(/, 'the automation normalizer exists');
  assert.match(LIB, /if \(\$kind === 'automation'\) return westy_proposal_normalize_automation\(\$raw\);/,
    'the dispatcher routes automation to its own normalizer');
  assert.match(LIB, /function westy_proposal_fix_prereqs\(/, 'the prerequisite resolver exists');
  assert.match(CHAT, /westy_proposal_fix_prereqs\(/, 'the chat endpoint checks the chain before display');
  assert.ok(CHAT.includes("$proposalOut['ready']") && CHAT.includes("$proposalOut['missing']"),
    'ready/missing ride the card payload');
});

test('the normalizer mirrors automation_save() with preloaded defaults', () => {
  for (const needle of [
    "'any', 'warning', 'critical'",   // severity allowlist
    '60',                             // cooldown default
    '10',                             // daily cap default
    'EXACTLY ONE entry',              // grounding: single-scope rule
    'exactly one place',              // normalizer: single-scope error
  ]) {
    assert.ok(LIB.includes(needle), `pins: ${needle}`);
  }
  assert.match(LIB, /A blank trigger would fire on EVERY alert|blank trigger|fire on EVERY alert/i,
    'a blank trigger is refused by design');
  assert.match(AUTOLIB, /function automation_save\(/, 'the shared writer exists (the page path)');
  assert.match(AUTOLIB, /saved_is_enabled_value/, 'the writer itself carries the born-OFF doctrine (4A.2)');
});

test('prerequisite honesty: script approval + master switch, fails closed, never bypassed', () => {
  assert.match(LIB, /automation_approval_state\('script', \$scriptId\)/, 'script approval is checked at its current revision');
  assert.match(LIB, /automation_enabled\(\)/, 'the master switch is checked');
  assert.match(LIB, /not approved at its current version/, 'the missing piece names the page action in words');
  assert.match(LIB, /The approval status cannot be checked right now/, 'unavailable approval storage fails CLOSED and truthful');
  assert.match(LIB, /automatic-fixes master switch is off/, 'the master gate is narrated in words');
});

test('the apply endpoint saves through the SHARED writer and can NEVER enable', () => {
  assert.match(APPLY, /\$p\['kind'\] \?\? ''\) === 'automation'/, 'kind dispatch exists');
  assert.match(APPLY, /automation_save\(/, 'fixes save through the SAME writer the tile uses');
  assert.match(APPLY, /westy_proposal_fix_prereqs\(/, 'the chain is re-reported on save (untrusted input)');
  assert.ok(APPLY.includes("audit($uid, null, 'automation_save'"), 'the fix save is audited');
  assert.match(APPLY, /via=westy/, 'every save carries the Westy marker');
  assert.match(APPLY, /saved turned OFF/, 'the confirmation speaks the born-OFF truth');
  assert.match(APPLY, /Alert-triggered fixes/, 'the confirmation names the exact tile to turn it on');
  assert.match(APPLY, /confirm_global/, 'a global fix keeps the fleet-wide confirm');
  assert.doesNotMatch(APPLY, /automation_set_enabled/, 'Westy can NEVER touch the gated enable toggle');
  assert.doesNotMatch(APPLY, /is_enabled'\s*=>\s*1/, 'no force-on anywhere in the Westy apply path');
  assert.ok(
    APPLY.indexOf('westy_proposal_normalize(') < APPLY.indexOf('automation_save('),
    're-validation runs BEFORE the fix write');
});

test('the plan card narrates the trigger, the chain, and the honest button label', () => {
  assert.match(JS, /Automatic fix: /, 'the card names the automation kind');
  assert.match(JS, /When: an alert matching /, 'the trigger is shown in words');
  assert.match(JS, /Before it can run:/, 'missing prerequisites get their own list');
  assert.match(JS, /Saves turned OFF — nothing runs until you approve it and turn it on\./, 'born-OFF line visible');
  assert.match(JS, /prop\.ready === false\) approve\.textContent = 'Save as draft'/,
    'an unready fix is honestly labeled "Save as draft", never "Approve & save"');
  assert.match(JS, /if \(!isSchedule && !isAutomation && !isAlertRule\) row\.appendChild\(draft\)/,
    'fixes get one save button + Discard (a saved-OFF fix IS the draft)');
  assert.match(JS, /pj\.match_rule = prop\.automation\.match_rule/, 'the automation payload rides the apply POST');
});

test('provider-compat + doctrine: no union-typed enums; patch_settings absent; two endpoints only', () => {
  assert.ok(!/'match_severity'\s*=>\s*\[[^\]]*'enum'/.test(LIB), 'match_severity must not carry an enum (Anthropic rule)');
  assert.ok(!LIB.includes('patch_settings'), 'patch_settings can never appear in the drafting layer');
  assert.match(LIB, /policy_validate_doc\(\$doc\)/, 'the strict validator still gates policy_doc');
  assert.doesNotMatch(CHAT, /INSERT INTO(?!.*audit_log)/is, 'the chat endpoint stays read-only');
  const fetches = [...JS.matchAll(/fetch\(\s*['"]([^'"]+)['"]/g)].map((m) => m[1]).sort();
  assert.deepEqual(fetches, ['api/assistant_apply.php', 'api/assistant_chat.php'],
    'the bubble JS still calls exactly the two endpoints');
});

test('the hermetic suite covers automations and stays CI-wired', () => {
  const suite = read('portal/tests/westy_drafts_test.php');
  assert.match(suite, /valid_automation/, 'the automation fixture exists');
  assert.match(suite, /defaults preload/, 'the preloaded defaults are unit-tested');
  assert.match(suite, /BLANK trigger is refused/, 'the blank-trigger refusal is unit-tested');
  assert.match(suite, /AUTOMATION DRAFTING/, 'the grounding block is unit-tested');
  const ci = read('.github/workflows/ci.yml');
  assert.match(ci, /php portal\/tests\/westy_drafts_test\.php/, 'the suite runs in CI');
});
