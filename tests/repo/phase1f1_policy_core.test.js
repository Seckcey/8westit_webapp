'use strict';
/**
 * Phase 1F.1 — Policy inheritance core: repository guard.
 *
 * Locks the load-bearing properties of the shared policy-inheritance mechanism:
 *   1. the hermetic PHP behavioural suite passes (and cleans up after itself);
 *   2. the PURE resolver core exists and effective_policy_for_agent() routes through it;
 *   3. server-only keys (`thresholds`, `patch_settings`) stay excluded from BOTH the agent
 *      payload (api/svc/agent_policy.php) and the policy etag (lib/policy.php) — this contract
 *      previously had NO test protection at all;
 *   4. the scope chain is built ONLY from the device's own row (cross-client inheritance is
 *      structurally impossible);
 *   5. the admin effective-policy preview is admin-only, GET-only, and READ-ONLY: no form, no
 *      POST handling, no fetch/XHR, no JS at all, no INSERT/UPDATE/DELETE, no secret material.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');

const { REPO_ROOT } = require('./_helpers');
const IN_CI = process.env.GITHUB_ACTIONS === 'true';

function read(rel) { return fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8'); }
function readN(rel) { return read(rel).replace(/\r\n/g, '\n'); }

const POLICY = readN('portal/lib/policy.php');
const SVC = readN('portal/public/api/svc/agent_policy.php');
const PREVIEW = readN('portal/public/policy_preview.php');

const PHP_TEST_REL = 'portal/tests/policy_test.php';

function runPhp(t) {
  let stdout;
  try {
    stdout = execFileSync('php', [PHP_TEST_REL], { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') {
      if (IN_CI) assert.fail('php is unavailable in CI — the Phase 1F.1 behavioural test must not skip');
      t.skip('php CLI not available locally');
      return { skipped: true };
    }
    assert.fail(`PHP policy test failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  const m = stdout.match(/^MP_TEMP_ROOT=(.+)$/m);
  return { skipped: false, stdout, tempRoot: m ? m[1].trim() : null };
}
function outsideRepo(p) {
  const norm = (s) => s.replace(/\\/g, '/').toLowerCase();
  return !norm(p).startsWith(norm(REPO_ROOT) + '/');
}

/* ── 1. Hermetic behavioural proof ──────────────────────────────────────────────────────── */

test('the Phase 1F.1 PHP policy test passes and is hermetic (fixture outside the checkout)', (t) => {
  assert.ok(fs.existsSync(path.join(REPO_ROOT, PHP_TEST_REL)), `${PHP_TEST_REL} must exist`);
  const r = runPhp(t);
  if (r.skipped) return;
  assert.match(r.stdout, /PHASE 1F\.1 POLICY TESTS PASSED/, r.stdout);
  assert.ok(r.tempRoot && outsideRepo(r.tempRoot), `the fixture must live outside the checkout: ${r.tempRoot}`);
  assert.match(r.tempRoot, /[\\/]mp-p1f1-[0-9a-f]+$/i, `the fixture must use the mp-p1f1- prefix: ${r.tempRoot}`);
  assert.ok(!fs.existsSync(r.tempRoot), 'the test must remove its temporary fixture on exit');
});

/* ── 2. The pure resolver core is the single shared mechanism ───────────────────────────── */

test('the pure resolver core exists and the DB wrapper routes through it', () => {
  for (const fn of ['function policy_scope_chain(', 'function policy_resolve(',
                    'function policy_resolve_with_provenance(', 'function policy_load_assignments(',
                    'function policy_merge(', 'function policy_defaults(', 'function policy_etag(']) {
    assert.ok(POLICY.includes(fn), `lib/policy.php must define ${fn})`);
  }
  assert.match(POLICY, /\$eff = policy_resolve\(\$scopes, \$byScope\);/,
    'effective_policy_for_agent() must resolve through the shared pure core (one engine, not several)');
  assert.match(POLICY, /\$scopes = policy_scope_chain\(\$chain\);/,
    'the scope chain must come from the single policy_scope_chain() builder');
});

test('deny stays a fail-closed union in the merge', () => {
  assert.match(POLICY, /\$base\['deny'\] = array_values\(array_unique\(array_merge\(/,
    'policy_merge must UNION deny (an inherited deny can never be removed by a descendant)');
});

/* ── 3. Server-only exclusion — agent payload AND etag ──────────────────────────────────── */

test('agent payload strips the server-only keys', () => {
  assert.match(SVC, /unset\(\$effective\['thresholds'\], \$effective\['patch_settings'\]\);/,
    'api/svc/agent_policy.php must strip thresholds + patch_settings from the agent payload');
  assert.match(SVC, /require_service\(\);/, 'the endpoint must stay service-signed');
  assert.match(SVC, /!== 'GET'\) json_err\('GET required', 405\)/, 'the endpoint must stay GET-only');
});

test('the policy etag excludes the server-only keys (no fleet refetch on alert/patch edits)', () => {
  assert.match(POLICY, /unset\(\$forEtag\['thresholds'\], \$forEtag\['patch_settings'\]\);/,
    'lib/policy.php must exclude thresholds + patch_settings from the etag');
});

/* ── 4. Cross-client isolation is structural ────────────────────────────────────────────── */

test('the scope chain is built only from the device\'s own hierarchy row', () => {
  assert.match(POLICY, /SELECT id, client_id, site_id, group_id FROM agents WHERE id = \?/,
    'policy_agent_chain must read only the device\'s own row');
  assert.ok(!/JOIN\s+agents/i.test(POLICY.replace(/policy_assignments pa\s+JOIN policies p/i, '')),
    'no query may join across agents (cross-device/cross-client reads are out)');
});

/* ── 5. The effective-policy preview is admin-only, GET-only, and inert ─────────────────── */

test('policy_preview.php is admin-only and read-only', () => {
  assert.match(PREVIEW, /require_admin\(\);/, 'the preview must be admin-only');
  assert.match(PREVIEW, /enforce_https\(\);/, 'the preview must enforce HTTPS');
  const httpsAt = PREVIEW.indexOf('enforce_https()');
  const adminAt = PREVIEW.indexOf('require_admin()');
  assert.ok(httpsAt >= 0 && adminAt > httpsAt, 'gate order: enforce_https before require_admin');
  // No <script> at all ⇒ no client-side network calls of any kind; the PDO ->fetch() reads are fine.
  for (const banned of ['<form', '$_POST', 'csrf_check', 'XMLHttpRequest', 'WebSocket',
                        '<script', 'innerHTML', 'INSERT ', 'UPDATE ', 'DELETE ', 'REPLACE ']) {
    assert.ok(!PREVIEW.includes(banned), `the preview must not contain ${JSON.stringify(banned)} — it is read-only`);
  }
  assert.ok(!/\b(app_secret|service_secret|api_key|password_hash)\b/.test(PREVIEW),
    'the preview must not touch secret material');
});
