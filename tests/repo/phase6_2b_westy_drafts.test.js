'use strict';

/**
 * PHASE 6.2b — WESTY DRAFTS GUARD (test-only).
 *
 * Pins the founder directive of 2026-07-30 — "Westy writes the machine documents, humans approve" —
 * without a server, provider, database, or browser:
 *
 *   1. the chat endpoint stays READ-ONLY: it validates a proposal (strict validator + scope
 *      existence) but NEVER writes; the ONLY writer is the human's explicit click on
 *      api/assistant_apply.php;
 *   2. the apply endpoint re-validates EVERYTHING (second independent pass) and reuses the SAME
 *      shared writers the Policies page uses — one behavior, two front doors, no parallel path;
 *   3. the doc schema mirrors exactly the authorable policy keys — Westy structurally cannot emit a
 *      key the strict validator would refuse (thresholds/patch_settings can never ride a draft);
 *   4. grounding is seeded from the REAL inventory + authorable keys; invention is forbidden;
 *   5. the plan card shows the plain-words summary prominent, JSON collapsed, explicit buttons, and
 *      a fleet-wide red confirm for global scope; one quiet retry survives a provider hiccup.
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
const ADMIN = read('portal/lib/policy_admin.php');
const PAGE = read('portal/public/policies.php');
const JS = read('portal/public/assets/js/westy.js');

test('Westy never writes from the chat endpoint: advice + validation stay read-only', () => {
  assert.doesNotMatch(CHAT, /INSERT INTO(?!.*audit_log)/is, 'no writes besides the audit row');
  assert.doesNotMatch(CHAT, /policy_admin_create|policy_admin_assign/, 'the chat endpoint never calls the writers');
  assert.match(CHAT, /westy_proposal_normalize\(/, 'proposals are validated server-side before display');
  assert.match(CHAT, /westy_proposal_resolve_scopes\(/, 'scope existence is re-checked against the DB');
  assert.match(CHAT, /'can_apply'\s*=> \(\$role === 'admin'\)/, 'only an admin role is told it can save');
});

test('the apply endpoint is the only writer — admin-only, CSRF, second validation pass, shared writers', () => {
  assert.match(APPLY, /current_user\(\)/, 'session auth required');
  assert.match(APPLY, /POST required/, 'POST only');
  assert.match(APPLY, /csrf_check\(\)/, 'CSRF checked');
  assert.match(APPLY, /\$user\['role'\] \?\? ''\) !== 'admin'/, 'admin-only (mirrors policies.php)');
  assert.match(APPLY, /westy_proposal_normalize\(/, 'the proposal is re-validated, never trusted');
  assert.match(APPLY, /westy_proposal_resolve_scopes\(/, 'scopes re-checked against the DB');
  assert.match(APPLY, /confirm_global/, 'a global scope needs the explicit fleet-wide confirm');
  assert.match(APPLY, /policy_admin_create\(/, 'policy saved through the SHARED writer');
  assert.match(APPLY, /policy_admin_assign\(/, 'assignments saved through the SHARED writer');
  assert.match(APPLY, /via=westy/, 'every save is audited with the Westy marker');
  assert.ok(
    APPLY.indexOf('westy_proposal_normalize(') < APPLY.indexOf('policy_admin_create('),
    're-validation runs BEFORE any write');
  assert.doesNotMatch(APPLY, /ai_provider_complete/, 'no provider is invoked on the apply path');
});

test('one write path: the Policies page delegates to the same shared writers', () => {
  assert.match(ADMIN, /function policy_admin_create\(/, 'shared create exists');
  assert.match(ADMIN, /function policy_admin_assign\(/, 'shared assign exists');
  assert.doesNotMatch(PAGE, /INSERT INTO policies \(/, 'the page no longer INSERTs policies directly');
  assert.doesNotMatch(PAGE, /INSERT INTO policy_assignments/, 'the page no longer INSERTs assignments directly');
  assert.match(PAGE, /policy_admin_create\(/, 'the page uses the shared create');
  assert.match(PAGE, /policy_admin_assign\(/, 'the page uses the shared assign');
});

test('the strict validator is THE single final gate, on both passes', () => {
  assert.match(LIB, /policy_validate_doc\(\$doc\)/, 'the normalizer runs the strict validator');
  assert.match(LIB, /THE single final gate/, 'the gate is named as the single one');
  assert.match(APPLY, /Second independent validation pass/, 'the apply endpoint re-runs it');
});

test('the drafting layer names exactly the authorable keys; server-only keys can never ride a draft', () => {
  // 2026-08-07 grammar budget: doc moved from a closed schema object to a decoded JSON string, so the
  // authorable vocabulary now lives in the GROUNDING PROMPT rather than in schema properties. It must
  // still be named in full — Westy cannot propose a setting it was never told about — and the strict
  // validator (asserted above) is what actually refuses anything else.
  for (const k of ['metrics_interval_s', 'allow_remote', 'allowed_tools', 'deny', 'auto_approve_tiers',
                   'max_blast_radius', 'monitor_services', 'alert_dependency', 'sensor_av_posture',
                   'sensor_rw_canary', 'sensor_usb_storage']) {
    assert.ok(LIB.includes(k), `the drafting layer names the authorable key ${k}`);
  }
  assert.ok(!LIB.includes('patch_settings'), 'patch_settings can never appear in the drafting layer');
  assert.match(LIB, /'enum' => \['global', 'site', 'group', 'device'\]/, 'scope types are the v1 allowlist');
});

test('the reply schema stays under the provider grammar cliff that broke every chat on 2026-08-07', () => {
  // Anthropic compiles this schema into a decoding grammar and REFUSES it outright above a size limit
  // ("The compiled grammar is too large"), which fails EVERY chat before the question is read — not
  // just drafting. Production measured the cliff between 2185 bytes (accepted) and 2663 (refused).
  // These pin the two shapes that were shrunk to fit, so neither can quietly grow back.
  assert.match(LIB, /'doc'\s+=> \['type' => \['string', 'null'\]\]/,
    'doc is a decoded JSON string, not a mirrored object tree whose cost grows with the policy surface');
  assert.match(LIB, /'thresholds'\s+=> \['type' => \['array', 'null'\], 'items' => \$thrRow\]/,
    'thresholds is one repeated row shape, not one schema node per metric');
  assert.doesNotMatch(LIB, /foreach \(westy_alert_rule_metric_keys\(\) as \$mk\) \$thrProps/,
    'the per-metric schema mirror must not come back — it alone measured 4957 bytes and failed');
  assert.match(LIB, /KEEP THIS SCHEMA SMALL/, 'the constraint is stated where the next editor will read it');
});

test('grounding is seeded from the REAL inventory + authorable keys — never imagination', () => {
  assert.match(LIB, /REAL inventory/, 'the grounding block names the real inventory');
  assert.match(LIB, /never invent settings, ids, or names/, 'invention is forbidden in the prompt');
  assert.match(CHAT, /westy_drafts_grounding\(\$inv\)/, 'the endpoint appends the grounding at call time');
  // T-7 (pre-flight finding #4): the grounding reads are TENANT-BOUNDED — the model narrates
  // whatever these return, so an unbounded read here is a leak no page ever renders. The pins
  // below assert the predicate, not just the table.
  assert.match(CHAT, /FROM agents WHERE is_archived = 0 AND tenant_id = \?/,
    'devices come from the real, non-archived, tenant-bounded fleet');
  assert.match(CHAT, /FROM sites s JOIN clients c ON c\.id = s\.client_id AND c\.tenant_id = \?/,
    'sites come from the DB, tenant-bounded through their client');
  assert.match(CHAT, /FROM device_groups g JOIN clients c ON c\.id = g\.client_id AND c\.tenant_id = \?/,
    'groups come from the DB, tenant-bounded through their client');
});

test('plan card: plain words prominent, JSON collapsed, explicit buttons, fleet-wide red confirm', () => {
  assert.match(JS, /human_summary/, 'the card renders the plain-words summary');
  assert.match(JS, /The exact settings \(for the curious\)/, 'JSON sits behind collapsed details');
  assert.match(JS, /Approve & save/, 'the approval button is explicit');
  assert.match(JS, /Save as draft/, 'draft mode exists');
  assert.match(JS, /Discard/, 'discard exists');
  assert.match(JS, /This affects EVERY device/, 'global scope shows the red warning');
  assert.match(JS, /confirm_global/, 'the global confirm rides the apply POST');
  assert.match(JS, /Westy couldn't build that safely/, 'validator refusals render as not-approvable');
  assert.match(JS, /Only an admin can save this/, 'tech users get the honest admin line');
});

test('one quiet retry on a provider hiccup; the honest-error doctrine is preserved', () => {
  assert.match(JS, /trying once more/, 'the retry is visible but quiet');
  assert.match(JS, /try again in a minute/, 'the unavailable line survives');
  assert.match(JS, /could not reach Milepost/, 'the offline line survives for true fetch failures');
});

test('no secrets; the bubble JS calls only the two endpoints', () => {
  const fetches = [...JS.matchAll(/fetch\(\s*['"]([^'"]+)['"]/g)].map((m) => m[1]).sort();
  assert.deepEqual(fetches, ['api/assistant_apply.php', 'api/assistant_chat.php'],
    'the bubble JS calls exactly the chat endpoint and the human-click apply endpoint');
  assert.doesNotMatch(JS, /sk-[a-zA-Z0-9]/, 'no key material in shipped code');
  assert.doesNotMatch(JS, /api[_-]?key/i, 'no key handling in browser-visible code');
});

test('the hermetic suite exists and is CI-wired', () => {
  const suite = read('portal/tests/westy_drafts_test.php');
  assert.match(suite, /HERMETIC/, 'suite is hermetic');
  assert.match(suite, /the grounding names EXACTLY the authorable policy keys/, 'suite pins the allowlist mirror');
  assert.match(suite, /a doc JSON STRING decodes and lands identically to the object form/,
    'suite proves the decoded-string path carries the same rules as the object path');
  assert.match(suite, /a threshold LIST folds to the metric-keyed map/,
    'suite proves the row-list path folds into the map the writer expects');
  const ci = read('.github/workflows/ci.yml');
  assert.match(ci, /php portal\/tests\/westy_drafts_test\.php/, 'the suite runs in CI');
});
