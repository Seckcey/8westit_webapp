'use strict';

/**
 * MULTI-PROVIDER AI ASSISTANT GUARD (test-only).
 *
 * Runs in CI via the existing `node --test "tests/repo/*.test.js"` job. Proves, without a network or a
 * real API key:
 *   1. the hermetic PHP test passes (catalog / selection validation / body builders / parsers / no-leak);
 *   2. lib/ai.php dispatches all three providers (anthropic + openai + xai) behind ai_provider_complete;
 *   3. the request selection is validated SERVER-SIDE (ai_resolve_selection) — the endpoint never trusts
 *      the browser's provider/model/effort blindly;
 *   4. request-body correctness: Anthropic sends no temperature/top_p/top_k; OpenAI uses
 *      max_completion_tokens while xAI uses max_tokens;
 *   5. API keys are never rendered into the assistant page (only the non-secret catalog is), and keys are
 *      read only server-side;
 *   6. the increment doc is honest about the DEFAULT-OFF gate and that nothing auto-runs.
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');

const { REPO_ROOT } = require('./_helpers');
const IN_CI = process.env.GITHUB_ACTIONS === 'true';

const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8');
const readN = (rel) => read(rel).replace(/\r\n/g, '\n');
const stripPhp = (s) => s.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|\s)\/\/[^\n]*/g, '$1');

const LIB = readN('portal/lib/ai.php');
const PAGE = readN('portal/public/automation_assistant.php');
const ENDPOINT = readN('portal/public/assistant_action.php');
const PHP_TEST = 'portal/tests/ai_multiprovider_test.php';
const DOC = 'docs/AI_ASSISTANT_MULTIPROVIDER.md';

/* ── 1. Hermetic PHP proof. ───────────────────────────────────────────────────────────────────────── */
test('the multi-provider PHP test passes', (t) => {
  assert.ok(fs.existsSync(path.join(REPO_ROOT, PHP_TEST)), `${PHP_TEST} must exist`);
  let out;
  try {
    out = execFileSync('php', [PHP_TEST], { cwd: REPO_ROOT, encoding: 'utf8', env: { ...process.env } });
  } catch (e) {
    if (e && e.code === 'ENOENT') {
      if (IN_CI) assert.fail('php is unavailable in CI — the multi-provider test must not skip');
      t.skip('php CLI not available locally');
      return;
    }
    assert.fail(`multi-provider PHP test failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.match(out, /ALL \d+ ASSERTIONS PASSED/, out);
});

/* ── 2. Three-provider dispatch. ──────────────────────────────────────────────────────────────────── */
test('ai_provider_complete dispatches anthropic, openai, and xai', () => {
  const code = stripPhp(LIB);
  assert.match(code, /function ai_provider_complete\(/, 'the dispatch seam must exist');
  for (const fn of ['ai_anthropic_complete', 'ai_openai_style_complete']) {
    assert.ok(code.includes(fn + '('), `${fn} must be called from the dispatch`);
  }
  for (const p of ["'anthropic'", "'openai'", "'xai'"]) {
    assert.ok(code.includes(p), `the dispatch must handle ${p}`);
  }
  assert.match(code, /function ai_provider_catalog\(/, 'the catalog function must exist');
});

/* ── 3. Server-side selection validation. ─────────────────────────────────────────────────────────── */
test('the request selection is validated server-side', () => {
  assert.match(stripPhp(LIB), /function ai_resolve_selection\(/, 'ai_resolve_selection must exist in the lib');
  assert.ok(stripPhp(ENDPOINT).includes('ai_resolve_selection('),
    'the endpoint must resolve/validate the selection server-side, not trust the browser');
  // The generate/analyze path threads provider/model/effort into the request.
  for (const f of ['provider', 'model', 'effort']) {
    assert.ok(new RegExp(`'${f}'\\s*=>\\s*\\(string\\)\\(\\$_POST\\['${f}'\\]`).test(ENDPOINT),
      `the endpoint must read POST '${f}'`);
  }
});

/* ── 4. Request-body correctness. ─────────────────────────────────────────────────────────────────── */
test('Anthropic body carries no sampling params; OpenAI vs xAI token field differs', () => {
  const code = stripPhp(LIB);
  const ab = code.slice(code.indexOf('function ai_anthropic_body'), code.indexOf('function ai_parse_anthropic'));
  for (const bad of ['temperature', 'top_p', 'top_k']) {
    assert.ok(!ab.includes(bad), `the Anthropic body must not send ${bad} (400 on Opus)`);
  }
  const ob = code.slice(code.indexOf('function ai_openai_body'), code.indexOf('function ai_parse_openai'));
  assert.ok(ob.includes('max_completion_tokens') && ob.includes('max_tokens'),
    'the OpenAI/xAI body builder must use max_completion_tokens (openai) and max_tokens (xai)');
  assert.ok(ob.includes('reasoning_effort'), 'the OpenAI/xAI body must set reasoning_effort when present');
  assert.ok(ob.includes("'json_schema'"), 'the OpenAI/xAI body must request a json_schema response format');
});

/* ── 5. Keys never reach the browser. ─────────────────────────────────────────────────────────────── */
test('the assistant page renders the catalog but never an API key', () => {
  // The only server data the page json_encodes for the picker is the non-secret catalog + default provider.
  assert.match(PAGE, /json_encode\(\$aiCatalog\)/, 'the page must ship the non-secret catalog');
  // The page must never READ or ECHO a key: no ai_provider_key() call, no ['api_key'] access, no key in a
  // json_encode/echo. (A prose mention of "ai.api_key" in the not-set-up help text is fine — that is not a key.)
  assert.ok(!PAGE.includes('ai_provider_key('), 'the page must not read a provider key');
  assert.ok(!/\[['"]api_key['"]\]/.test(PAGE), 'the page must not access an api_key array element');
  assert.ok(!/json_encode\([^)]*api_key/i.test(PAGE), 'the page must not json_encode anything containing a key');
  // Keys are read only via the server-side helper.
  assert.match(stripPhp(LIB), /function ai_provider_key\(/, 'keys must be read through the server-side helper');
  // The catalog builder must not carry api_key into its output rows.
  const code = stripPhp(LIB);
  const start = code.indexOf('function ai_provider_catalog(');
  const end = code.indexOf('\nfunction ', start + 1);
  assert.ok(start >= 0 && end > start, 'locate the actual public catalog function');
  const cat = code.slice(start, end);
  assert.ok(!cat.includes('api_key'), 'the catalog must not include api_key');
});

/* ── 6. Doc honesty. ──────────────────────────────────────────────────────────────────────────────── */
test('the increment doc is honest about the gate and that nothing auto-runs', () => {
  assert.ok(fs.existsSync(path.join(REPO_ROOT, DOC)), `${DOC} must exist`);
  const doc = readN(DOC).toLowerCase();
  for (const phrase of ['default-off', 'nothing auto-runs', 'server-side only', 'ai_review_status']) {
    assert.ok(doc.includes(phrase), `the doc must state "${phrase}"`);
  }
  assert.ok(!/[0-9a-f]{64}/.test(doc), 'the doc must contain no secret-shaped strings');
});
