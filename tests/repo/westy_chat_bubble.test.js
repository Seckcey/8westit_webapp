'use strict';

/**
 * PHASE 6 BUILD 6.0c — WESTY CHAT BUBBLE GUARD (test-only).
 *
 * Pins the boundaries the founder set on 2026-07-29, without a server, provider, database, or browser:
 *
 *   1. the endpoint exists and is session-authed, POST-only, CSRF-checked, internal-roles-only, and
 *      gated on the Assistant's version-bound approval BEFORE any provider invocation;
 *   2. Westy advises, never acts on its own: the bubble JS calls ONLY api/assistant_chat.php, —
 *      since 6.2b — api/assistant_apply.php, ONLY from the human's own approval click, and — since
 *      the automatic network map — network_map_edit.php, ONLY from an administrator's own Accept on a
 *      suggested map fix. The usage audit records message lengths. An unmatched how-to can also
 *      contribute one scrubbed, short-lived technician question to Help health;
 *   3. no secrets: nothing in the shipped browser assets mentions API keys, and the endpoint pulls the
 *      provider only through lib/ai.php;
 *   4. the bubble renders from the shared layout_footer (every page) and fails closed when signed out,
 *      for non-internal roles, or when AI is not configured;
 *   5. the hermetic PHP suite exists and is CI-wired; the Assistant page and approvals are untouched.
 */

const test = require('node:test');
const assert = require('node:assert');
const { createHash } = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');

const ROOT = path.join(__dirname, '..', '..');
const read = (rel) => fs.readFileSync(path.join(ROOT, rel), 'utf8');

const EP = read('portal/public/api/assistant_chat.php');
const LIB = read('portal/lib/westy.php');
const JS = read('portal/public/assets/js/westy.js');
const RENDER = read('portal/lib/render.php');
const BOOTSTRAP = read('portal/lib/bootstrap.php');

test('Help searches the current message and keeps the grammar-limited provider schema intact', () => {
  assert.match(EP, /mp_help_westy_matches\(\$user, \$msg, null, \$helpAvailable\)/);
  assert.match(EP, /if \(\$helpAvailable\) mp_help_gap_record\(\$user, \$msg, \$matches\)/);
  const schema = LIB.replace(/\r\n/g, '\n').match(/^function westy_chat_schema\(\): array\n\{[\s\S]*?^\}/m);
  assert.ok(schema, 'find the complete schema function through its closing brace');
  // Source on reviewed M4 (c5358037), with LF line endings on every checkout.
  assert.equal(createHash('sha256').update(schema[0]).digest('hex'),
    '5a800ce359c1297a545df6aee173682a5c1ae470f13b3859802d085c447ab911');
});

test('endpoint discipline: auth, POST-only, CSRF, internal roles, gate before provider', () => {
  assert.match(EP, /current_user\(\)/, 'session auth required');
  assert.match(EP, /POST required/, 'POST only');
  assert.match(EP, /csrf_check\(\)/, 'CSRF checked');
  assert.match(EP, /\['admin', 'tech'\]/, 'internal roles only (future client roles denied)');
  assert.match(EP, /ai_assistant_gate\(/, 'the Assistant approval gate runs here too');
  assert.ok(
    EP.indexOf('ai_assistant_gate(') < EP.indexOf('ai_provider_complete('),
    'the gate must run BEFORE any provider invocation');
});

test('advise-never-act: chat and human-click actions use their existing routes and the usage audit omits chat text', () => {
  const fetches = [...JS.matchAll(/fetch\(\s*['"]([^'"]+)['"]/g)].map((m) => m[1]).sort();
  assert.deepEqual(fetches, ['api/assistant_apply.php', 'api/assistant_chat.php', 'network_map_edit.php'],
    'the bubble JS calls only the chat endpoint, the human-click apply endpoint (6.2b) and the map edit endpoint for an accepted map fix');
  assert.equal([...JS.matchAll(/\bfetch\(/g)].length, 3, 'no other request is ever made');
  const audits = [...EP.matchAll(/audit\(\$uid, null, 'assistant_chat', '([^']*)'/g)].map((m) => m[1]);
  assert.ok(audits.length >= 1, 'chat exchanges are audited');
  for (const d of audits) {
    assert.ok(!d.includes('$msg') && !d.includes('$reply'), 'audit detail must never carry message content');
  }
  assert.doesNotMatch(EP, /INSERT INTO(?!.*audit_log)/is, 'the chat route keeps storage inside the scoped helpers');
});

test('a provider failure records WHY server-side, while the browser keeps the generic sentence', () => {
  // Field lesson 2026-08-07: the provider answered "The compiled grammar is too large" — every chat
  // was failing on it — and this endpoint audited a fixed 'provider call failed', throwing the real
  // sentence away. Diagnosis then needed shell access to the production host.
  assert.match(EP, /\$why = trim\(\(string\)\(\$r\['error'\] \?\? ''\)\);/,
    'the provider error string is captured, not discarded');
  assert.match(EP, /audit\(\$uid, null, 'assistant_chat', 'error: ' \. mb_substr\(/,
    'the audit row carries the real reason, length-bounded');
  assert.doesNotMatch(EP, /audit\(\$uid, null, 'assistant_chat', 'error: provider call failed'\)/,
    'the fixed placeholder detail must not come back');
  // The BROWSER still gets the generic line — provider detail is operator-only.
  assert.match(EP, /json_err\('Westy is unavailable right now — try again in a minute\.', 502\)/,
    'the client-facing sentence is unchanged');
  const errBodies = [...EP.matchAll(/json_err\(([^;]*?), \d{3}\)/g)].map((m) => m[1]);
  for (const b of errBodies) {
    assert.ok(!/\$r\[|\$why/.test(b), `no provider detail may reach the browser: ${b}`);
  }
});

test('no secrets in browser assets; provider only via lib/ai.php', () => {
  for (const asset of [JS, LIB]) {
    assert.doesNotMatch(asset, /sk-[a-zA-Z0-9]/, 'no key material in shipped code');
    assert.doesNotMatch(asset, /api[_-]?key/i, 'no key handling in browser-visible code');
  }
  assert.match(EP, /\$selection = ai_resolve_selection\(\[\]\)[\s\S]*ai_provider_complete\(\$sys, \$userTurn, westy_chat_schema\(\), \$selection\)/,
    'provider reached only through lib/ai.php with one frozen server-side selection');
  assert.match(EP, /westy_chat_system_prompt\(\) \. westy_drafts_grounding\(\$inv\)/, 'the grounded prompt is built from the real inventory');
  assert.doesNotMatch(EP, /curl|file_get_contents\(['"]http/, 'the endpoint never talks to the provider directly');
});

test('the bubble hangs off the shared layout footer and fails closed', () => {
  assert.match(RENDER, /westy_bubble_render\(\)/, 'layout_footer renders the bubble on every page');
  assert.match(LIB, /if \(!is_array\(\$u\)\) return;/, 'signed-out: no bubble');
  assert.match(LIB, /in_array\(\$role, \['admin', 'tech'\], true\)/, 'internal roles only');
  assert.match(LIB, /function_exists\('ai_enabled'\) \|\| !ai_enabled\(\)\) return;/, 'AI not configured: no bubble');
  assert.match(LIB, /require_once \$__mpAi/, 'ai.php is loaded defensively — most pages never pull it in');
});

test('the shared Westy layout is tracked live through a narrowly scoped CSP allowance', () => {
  assert.match(
    LIB,
    /<script src="https:\/\/westy\.8westit\.com\/v1\/westy-layout\.js" defer><\/script>/,
    'Milepost must follow the reviewed suite-wide v1 layout channel'
  );

  const header = BOOTSTRAP.match(/header\("Content-Security-Policy: ([^"]+)"\);/);
  assert.ok(header, 'the real browser CSP header must remain statically inspectable');
  const directives = Object.fromEntries(header[1].split(';').map((part) => {
    const tokens = part.trim().split(/\s+/);
    return [tokens.shift(), tokens];
  }));
  const origin = 'https://westy.8westit.com';

  assert.deepEqual(
    directives['script-src'],
    ["'self'", "'unsafe-inline'", origin],
    'only the shared Westy origin may extend script-src'
  );
  assert.deepEqual(
    directives['style-src'],
    ["'self'", "'unsafe-inline'", origin],
    'the same origin may load the matching layout stylesheet'
  );
  for (const name of ['default-src', 'img-src', 'connect-src', 'frame-ancestors', 'base-uri', 'form-action']) {
    assert.ok(!directives[name].includes(origin), `${name} must not trust the shared asset origin`);
  }
});

test('regression 2026-07-29: no early return before the defensive ai.php load (the invisible-bubble ghost)', () => {
  // Field-found: a stray `if (!function_exists('ai_enabled')) return;` sat BEFORE the defensive load, so
  // on every page that had not already pulled in ai.php (i.e. every page but the Assistant page) the
  // bubble silently never rendered — while automation.php rendered it fine. Pin the exact ghost out.
  assert.ok(
    !LIB.includes("if (!function_exists('ai_enabled')) return;"),
    'the ghost line must never come back: ai_enabled is undefined on most pages until the defensive load');
  assert.ok(
    LIB.indexOf('require_once $__mpAi') < LIB.indexOf("|| !ai_enabled()) return;"),
    'the defensive ai.php load must run BEFORE the AI-configured gate');
});

test('regression 2026-07-29: endpoint requires reach lib/ from TWO levels down (api/)', () => {
  // assistant_chat.php lives at portal/public/api/ — '../lib/' resolves to portal/public/lib (missing),
  // which 500'd the endpoint on first contact. The correct relative root is '../../lib/'.
  for (const lib of ['auth.php', 'ai.php', 'westy.php']) {
    assert.ok(EP.includes(`require_once __DIR__ . '/../../lib/${lib}';`), `endpoint must require ../../lib/${lib}`);
  }
  assert.ok(!EP.includes("require_once __DIR__ . '/../lib/"), 'the one-level-up lib path must never come back');
});

test('Westy has his own face: bubble + panel show the mascot avatar, never a bare letter', () => {
  // Founder directive 2026-07-29: Westy gets his own image instead of the placeholder "W". The avatar
  // is the West-8 highway-shield mascot, generated on-brand (navy/azure/red) and shipped as a site asset.
  assert.match(LIB, /assets\/img\/westy-avatar\.png\?v=<\?= e\(\$ver\) \?>/, 'the bubble markup shows the Westy mascot (cache-busted)');
  assert.ok(
    fs.existsSync(path.join(ROOT, 'portal/public/assets/img/westy-avatar.png')),
    'the avatar asset must ship in portal/public/assets/img/');
  assert.ok(!/>W<\/button>/.test(LIB), 'the bare W placeholder must never come back');
  assert.match(LIB, /aria-label="Ask Westy/, 'the image button keeps an accessible name');
  assert.match(read('portal/public/assets/css/app.css'), /#westy-bubble img/, 'the avatar gets sticker styling, not a text glyph');
});

test('honest errors: a non-JSON error reply reads as "unavailable", never as "offline"', () => {
  // Field-found 2026-07-29: a deliberate 502 (provider hiccup) reached the browser wrapped in a
  // non-JSON error page, r.json() threw, and Westy blamed the user's connection — wrong and scary.
  // The JS must parse-fallback to a null payload so the honest 'unavailable, try again' line shows;
  // 'could not reach Milepost' is reserved for true fetch-level failures (the .catch branch).
  assert.match(JS, /function \(\) \{ return \{ http: r\.status, j: null \}; \}/,
    'a non-JSON reply must degrade to j:null (server answered but unavailable)');
  assert.match(JS, /try again in a minute/, 'the unavailable message survives for error answers');
  assert.match(JS, /\.catch\(function \(\) \{[\s\S]{0,200}could not reach Milepost/,
    'the offline message must live ONLY in the fetch-failure catch');
});

