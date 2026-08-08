'use strict';

/**
 * PHASE 6.2c r3 — WESTY ALERT-RULE DRAFTS GUARD (test-only).
 *
 * Pins the r3 stage of docs/PHASE_6_2C_WESTY_DRAFTS_AUTOMATION.md — Westy drafts alert rules
 * (thresholds), humans approve — without a server, provider, database, or browser:
 *
 *   1. kind="alert_rule" rides the SAME proposal pipeline (schema → normalize → existence re-checks
 *      → the human's click on api/assistant_apply.php) — never a parallel path;
 *   2. the metric vocabulary is REAL: the schema/normalizer allowlist mirrors the bare keys of
 *      alert_default_thresholds() (minus 'offline'), so Westy can never invent a metric — and the
 *      same allowlist is the anti-smuggling gate (operational keys are not metric keys);
 *   3. the apply endpoint saves through the SAME writer the Alerts page uses — alert_rule_save() in
 *      lib/alerts.php, extracted VERBATIM from rule_save (one behavior, two front doors), creating
 *      thresholds-only policy docs so operational keys can never ride a rule save;
 *   4. the card speaks the alert-rule truths: it only ALERTS (never repairs), and it starts watching
 *      on save — exactly like a hand-saved rule; a global rule keeps the fleet-wide red confirm;
 *   5. 6.2b/6.2c doctrine is intact: the strict validator still gates policy_doc, patch_settings can
 *      never appear in the drafting layer, no union-typed schema node carries an enum, and the
 *      gated enable toggles stay unreachable from every Westy path.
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
const ALERTSLIB = read('portal/lib/alerts.php');
const ACTION = read('portal/public/alerts_action.php');
const JS = read('portal/public/assets/js/westy.js');

/** Parse a PHP "return ['a', 'b', …];" single-quoted list literal. */
function phpList(src, fnName) {
  const m = src.match(new RegExp('function ' + fnName + '\\(\\): array\\s*\\{[^}]*return \\[([^\\]]*)\\];', 's'));
  assert.ok(m, `${fnName} exists with a return-list`);
  return m[1].split(',').map((s) => s.trim().replace(/^'(.*)'$/, '$1')).filter(Boolean);
}

test('kind="alert_rule" rides the same pipeline', () => {
  assert.match(LIB, /'enum' => \['policy_doc', 'schedule', 'automation', 'alert_rule'\]/, 'the kind enum gains alert_rule');
  assert.match(LIB, /function westy_proposal_normalize_alert_rule\(/, 'the alert-rule normalizer exists');
  assert.match(LIB, /if \(\$kind === 'alert_rule'\) return westy_proposal_normalize_alert_rule\(\$raw\);/,
    'the dispatcher routes alert_rule to its own normalizer');
  assert.match(LIB, /function westy_alert_rule_metric_keys\(/, 'the shared metric allowlist exists');
  assert.ok(CHAT.includes("$p['kind'] === 'alert_rule'") && CHAT.includes("$proposalOut['alert_rule']"),
    'the chat endpoint passes the normalized thresholds to the card');
  assert.match(CHAT, /the shared\s*\n?\s*writer re-cleans server-side on apply|writer re-cleans server-side on apply/,
    'the chat endpoint stays read-only — the writer runs on apply only');
});

test('the metric vocabulary is REAL and pinned to alert_default_thresholds()', () => {
  const westyKeys = phpList(LIB, 'westy_alert_rule_metric_keys');
  // The bare keys of alert_default_thresholds(), minus the swept 'offline' pseudo-metric.
  const defM = ALERTSLIB.match(/function alert_default_thresholds\(\): array\s*\{([\s\S]*?)\n\}/);
  assert.ok(defM, 'alert_default_thresholds exists');
  const defKeys = [...defM[1].matchAll(/^\s*'([a-z_0-9]+)'\s*=>\s*\[/gm)].map((m) => m[1])
    .filter((k) => k !== 'offline');
  assert.deepEqual(westyKeys, defKeys,
    'the Westy allowlist mirrors alert_default_thresholds() bare keys minus offline — no drift, no invention');
  // 2026-08-07 grammar budget: the schema no longer mirrors one node per metric — repeating a 5-field
  // nullable object 12 times measured 4957 bytes and the provider REFUSED the whole schema, breaking
  // every chat. thresholds is now ONE row shape whose grammar cost is independent of the allowlist
  // length, so the allowlist is enforced where it always actually mattered: server-side, in the
  // normalizer, which refuses an unknown metric outright (asserted in the next test).
  assert.match(LIB, /'thresholds'\s+=> \['type' => \['array', 'null'\], 'items' => \$thrRow\]/,
    'thresholds is a list of rows, not one schema node per metric');
  assert.match(LIB, /'metric'\s+=> \['type' => 'string'\]/, 'each row names its own metric');
  assert.doesNotMatch(LIB, /\$thrProps/,
    'the per-metric schema mirror must not return — growing the allowlist would re-break every chat');
  // The allowlist must still reach the model, or Westy cannot know which metrics are real.
  for (const k of westyKeys) {
    assert.ok(LIB.includes(k), `the drafting layer still names the real metric ${k}`);
  }
});

test('the normalizer mirrors the writer cleaning rules; unknown keys are refused, never dropped', () => {
  for (const needle of [
    "'gt', 'lt', 'gte', 'lte', 'eq'",          // op allowlist
    'real metrics only',                        // unknown metric refused
    'neither a warning nor a critical',         // drop-empty-lines doctrine comment
    'sets no thresholds',                       // empty result refused
    'exactly one place',                        // single-scope rule
    'anti-smuggling gate',                      // operational keys named as refused
  ]) {
    assert.ok(LIB.includes(needle), `normalizer pins: ${needle}`);
  }
  assert.match(LIB, /!in_array\(\$k, \$allowed, true\)/, 'the allowlist check runs before any entry is kept');
});

test('grounding teaches the r3 vocabulary and the alert-rule truths', () => {
  assert.match(LIB, /ALERT RULE DRAFTING \(Phase 6\.2c r3\)/, 'the r3 drafting block exists');
  assert.match(LIB, /it never repairs anything/, 'the only-alerts truth is in the prompt');
  assert.match(LIB, /STARTS WATCHING as soon as it is saved/, 'the starts-watching truth is in the prompt');
  assert.match(LIB, /Never invent metrics or lines/, 'invention is forbidden for r3 too');
  assert.match(LIB, /Alerts page under Alert rules/, 'the prompt names the real management surface');
});

test('the apply endpoint saves through the SHARED writer — thresholds only, audited, global-confirmed', () => {
  assert.match(APPLY, /\$p\['kind'\] \?\? ''\) === 'alert_rule'/, 'kind dispatch exists');
  assert.match(APPLY, /alert_rule_save\(/, 'rules save through the SAME writer the Alerts page uses');
  assert.ok(APPLY.includes("audit($uid, null, 'alert_rule_save'"), 'the rule save itself is audited');
  assert.match(APPLY, /via=westy/, 'every save carries the Westy marker');
  assert.match(APPLY, /it only alerts, it never repairs anything/, 'the confirmation speaks the only-alerts truth');
  assert.match(APPLY, /Alerts page under Alert rules/, 'the confirmation names the exact management spot');
  assert.match(APPLY, /confirm_global/, 'a global rule keeps the fleet-wide confirm');
  assert.ok(
    APPLY.indexOf('westy_proposal_normalize(') < APPLY.indexOf('alert_rule_save('),
    're-validation runs BEFORE the rule write');
  // The Westy call passes ONLY name/scope/thresholds — never a doc, never operational keys.
  const call = APPLY.match(/alert_rule_save\(\[([\s\S]*?)\], \$uid\)/);
  assert.ok(call, 'the apply call shape is inspectable');
  assert.ok(call[1].includes("'thresholds'") && !call[1].includes("'doc'") && !call[1].includes('is_enabled'),
    'the Westy save carries thresholds + scope + name only (no doc, no force-on)');
  assert.doesNotMatch(APPLY, /schedule_set_enabled|automation_set_enabled/,
    'the gated enable toggles stay unreachable from every Westy path');
});

test('one writer: alerts_action.php rule_save delegates to the SAME alert_rule_save()', () => {
  assert.match(ALERTSLIB, /function alert_rule_save\(array \$in, int \$uid\): array/, 'the shared writer lives in lib/alerts.php');
  assert.match(ACTION, /\$r = alert_rule_save\(\$in, \$uid\);/, 'the page delegates to the shared writer');
  assert.doesNotMatch(ACTION, /INSERT INTO policies/, 'the page no longer writes policies inline');
  assert.doesNotMatch(ACTION, /INSERT INTO policy_assignments/, 'the page no longer writes assignments inline');
  // The writer preserves the original page behavior: key-shape regex, thresholds-only create,
  // operational-key-preserving edit.
  assert.match(ALERTSLIB, /\[a-z\]\[a-z0-9_\]\{0,39\}/, 'the metric-key shape regex survives in the writer');
  assert.match(ALERTSLIB, /json_encode\(\['thresholds' => \$clean\]/, 'a create carries ONLY the thresholds key');
  assert.match(ALERTSLIB, /\$decoded\['thresholds'\] = \$clean;/, 'an edit preserves operational keys (read-modify-write)');
  assert.match(ALERTSLIB, /Behavior contract \(preserved exactly from the original Alerts-page rule_save\)/,
    'the behavior-preservation contract is documented');
});

test('the plan card narrates the lines in words and speaks the alert-rule truths', () => {
  assert.match(JS, /Alert rule: /, 'the card names the alert-rule kind');
  assert.match(JS, /It only alerts — it never repairs anything\./, 'the only-alerts line is visible');
  assert.match(JS, /It starts watching as soon as you save it/, 'the starts-watching line is visible');
  assert.match(JS, /warn ' \+ opWord/, 'the warn line renders in words');
  assert.match(JS, /must hold /, 'the hold time renders in words');
  assert.match(JS, /pj\.thresholds = prop\.alert_rule\.thresholds/, 'the thresholds payload rides the apply POST');
  assert.match(JS, /\(isSchedule \|\| isAutomation \|\| isAlertRule\) \? 'draft' : 'activate'/,
    'alert rules save in the same single-button mode as schedules and fixes');
  assert.match(JS, /if \(!isSchedule && !isAutomation && !isAlertRule\) row\.appendChild\(draft\)/,
    'alert rules get one save button + Discard (a rule saves exactly as the page saves it)');
  assert.match(JS, /This affects EVERY device/, 'the fleet-wide red confirm survives');
});

test('6.2b/6.2c doctrine is intact', () => {
  assert.match(LIB, /policy_validate_doc\(\$doc\)/, 'the strict validator still gates policy_doc');
  assert.ok(!LIB.includes('patch_settings'), 'patch_settings can never appear in the drafting layer');
  // No union-typed schema node carries an enum (the 2026-07-31 Anthropic rule; the full schema walk
  // is unit-tested in the hermetic PHP suite) — pin the r3 fields directly.
  assert.ok(!/'thresholds'\s*=>\s*\[[^\]]*'enum'/.test(LIB), 'the thresholds field must not carry an enum');
  assert.ok(!/'op'\s*=>\s*\[[^\]]*'enum'/.test(LIB), 'op must not carry an enum (union type — Anthropic rejects it)');
  assert.doesNotMatch(CHAT, /INSERT INTO(?!.*audit_log)/is, 'the chat endpoint stays read-only');
  const fetches = [...JS.matchAll(/fetch\(\s*['"]([^'"]+)['"]/g)].map((m) => m[1]).sort();
  assert.deepEqual(fetches, ['api/assistant_apply.php', 'api/assistant_chat.php'],
    'the bubble JS still calls exactly the two endpoints');
});

test('the hermetic suite covers alert rules and stays CI-wired', () => {
  const suite = read('portal/tests/westy_drafts_test.php');
  assert.match(suite, /valid_alert_rule/, 'the alert-rule fixture exists');
  assert.match(suite, /ALERT RULE DRAFTING/, 'the grounding block is unit-tested');
  assert.match(suite, /invented metric key is refused/, 'the allowlist refusal is unit-tested');
  assert.match(suite, /anti-smuggling gate/, 'the operational-key refusal is unit-tested');
  assert.match(suite, /metric allowlist mirrors alert_default_thresholds/, 'the vocabulary parity is unit-tested');
  const ci = read('.github/workflows/ci.yml');
  assert.match(ci, /php portal\/tests\/westy_drafts_test\.php/, 'the suite runs in CI');
});
