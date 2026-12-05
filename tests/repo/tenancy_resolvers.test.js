'use strict';
/**
 * Phase 7 / T-3 — the resolver registry guard (test-only).
 *
 * Design: docs/PHASE_7_T1_TENANT_BINDING_DESIGN.md §5; decisions: docs/PHASE_7_T0_TENANCY_DECISIONS.md.
 *
 * WHAT THIS PROTECTS. Login, session rehydrate and password reset must read the tenant-scoped
 * `users` table BEFORE any tenant is known — resolving the tenant is the very thing they compute, so
 * they cannot go through the seam. That makes the resolvers the one legitimate hole in the closed
 * world, and the T-1 design is explicit about the failure mode: "if it is allowed to expand casually
 * it becomes the bypass everyone uses." So this guard pins the hole to its exact shape:
 *
 *   - the REGISTRY is pinned VERBATIM (names and SQL). Adding a resolver, or widening one, fails the
 *     build until this file is deliberately edited in the same reviewed diff;
 *   - every registered statement resolves exactly ONE credential placeholder against `users` only,
 *     with no LIMIT (a resolver must hard-error on two rows, never "take the first" — LIMIT 1 is how
 *     one MSP's technician would quietly sign in as another's);
 *   - the CALL SITES are pinned to an exact allowlist of files, and every call names its resolver as
 *     a quoted literal from the registry — no variable resolver names, so the set of reachable
 *     resolvers is readable from the source;
 *   - the tenant REGISTRY READER (tenant_registry_lookup) matches on the SLUG, never on ids —
 *     Milepost tenants.id and 8 West ID's tenant ids are independent sequences that happen to agree
 *     at 1 today (the T-2 migration header: "DO NOT match on ids. The slug is the contract.");
 *   - the SSO tenant gate in auth.php keeps its fail-closed refusal vocabulary, so an unknown or
 *     mismatched tenant claim can never quietly become an admission to tenant 1.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const readN = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');

const SEAM_FILE = 'portal/lib/tenancy.php';
const AUTH_FILE = 'portal/lib/auth.php';
const SEAM = readN(SEAM_FILE);
const AUTH = readN(AUTH_FILE);

/** Same scan roots as the other two tenancy guards — one world, not three. */
const SCAN_ROOTS = ['portal/lib', 'portal/public', 'portal/cron'];

/**
 * THE PINNED REGISTRY. This is the complete set of pre-tenant reads the codebase is allowed to
 * hold. Changing tenancy.php's tenant_resolvers() without changing this constant — in the same
 * reviewed diff, with the reasoning in the PR — is a build failure, in both directions.
 *
 * T-4 (2026-08-09, founder-approved) added the two enrollment resolvers: the credential an
 * installer presents (key value, or the key id recovered from a Phase 1D verified token) resolves
 * key -> client -> tenant in one pinned statement, so an enrolling device's tenant derives from
 * the key's customer and never from the request.
 */
const EXPECTED_RESOLVERS = {
  login_email: "SELECT * FROM users WHERE email = ? AND email <> '' AND is_active = 1",
  user_id: 'SELECT * FROM users WHERE id = ? AND is_active = 1',
  suite_subject: 'SELECT * FROM users WHERE suite_subject = ?',
  enrollment_key: 'SELECT k.*, c.name AS client_name, c.tenant_id AS client_tenant_id, t.status AS tenant_status FROM enrollment_keys k LEFT JOIN clients c ON c.id = k.client_id LEFT JOIN tenants t ON t.id = c.tenant_id WHERE k.key_value = ? AND k.is_active = 1',
  enrollment_key_id: 'SELECT k.*, c.name AS client_name, c.tenant_id AS client_tenant_id, t.status AS tenant_status FROM enrollment_keys k LEFT JOIN clients c ON c.id = k.client_id LEFT JOIN tenants t ON t.id = c.tenant_id WHERE k.id = ?',
  desktop_native_capability: 'SELECT * FROM desktop_interactive_sessions WHERE native_capability_hash = ? AND expires_at > UTC_TIMESTAMP() AND state NOT IN (\'revoked\',\'expired\')',
};

/**
 * The complete table world each resolver may touch. A resolver that reaches any OTHER table —
 * or a registry edit that widens one — fails the build until this map is deliberately updated.
 */
const EXPECTED_TABLES = {
  login_email: ['users'],
  user_id: ['users'],
  suite_subject: ['users'],
  enrollment_key: ['clients', 'enrollment_keys', 'tenants'],
  enrollment_key_id: ['clients', 'enrollment_keys', 'tenants'],
  desktop_native_capability: ['desktop_interactive_sessions'],
};

/** Files allowed to CALL tenant_resolve_by(). The definition site is separate and always allowed. */
const RESOLVER_CALLERS = new Set([
  'portal/lib/desktop_native.php',
  'portal/lib/auth.php',
  // Network status rehydrates the existing session's active user without renewing that session.
  'portal/lib/lan_install_page.php',
  'portal/public/password_reset.php',
  'portal/public/api/enroll.php',
  'portal/public/download.php',
  'portal/public/mac-install.php',
  'portal/public/linux-install.php',
  // Public customer installer tokens must resolve their key before a tenant is known.
  'portal/lib/customer_portal.php',
  // Read-only customer setup verification; only the existing verified-ticket key-id resolver.
  'portal/lib/installer_enrollment.php',
  'portal/lib/installer_funnel.php',
  'portal/lib/enroll_exchange.php',
  'portal/public/installer_manifest.php',
  // Audited original-suite-bearer callback: resolve one subject before its tenant is known.
  'portal/lib/westy_feedback.php',
]);

/** Files allowed to call tenant_registry_lookup() (the tenants-table reader). */
const REGISTRY_CALLERS = new Set([
  'portal/lib/auth.php',
  'portal/lib/tenant_branding_service.php',
]);

/**
 * Parse the registry out of the seam source, so this guard checks what actually runs.
 *
 * AN UNPARSEABLE ENTRY IS A BUILD FAILURE, NOT AN INVISIBLE ONE. The regex reads single-line
 * quoted-string entries — the only shape the registry uses — so a resolver added as a heredoc,
 * nowdoc, concatenation, or multiline string would parse to NOTHING, and the verbatim pin would
 * stay green while a brand-new resolver shipped unreviewed (found by the T-3 adversarial review,
 * proven by injecting a NOWDOC entry). Counting the `=>` arrows in the return array closes that:
 * every entry must parse, or the guard refuses to run at all.
 */
function resolversFromSeam() {
  const i = SEAM.indexOf('function tenant_resolvers');
  assert.ok(i >= 0, `${SEAM_FILE} must define tenant_resolvers()`);
  const open = SEAM.indexOf('return [', i);
  const close = SEAM.indexOf('];', open);
  assert.ok(open >= 0 && close > open, 'tenant_resolvers() must hold a literal return [...] array');
  const body = SEAM.slice(open, close);
  const out = {};
  for (const m of body.matchAll(/'([a-z_]+)'\s*=>\s*(['"])(.+)\2,/g)) out[m[1]] = m[3];
  const arrows = (body.match(/=>/g) || []).length;
  assert.equal(Object.keys(out).length, arrows,
    `the registry holds ${arrows} entries but only ${Object.keys(out).length} parsed. Every entry `
    + 'must be a single-line quoted-string mapping — a heredoc/multiline/concatenated entry would '
    + 'be invisible to the verbatim pin below, which is exactly the casual-expansion bypass this '
    + 'guard exists to block.');
  return out;
}

function phpFilesUnder(rel) {
  const out = [];
  const walk = (dir) => {
    for (const entry of fs.readdirSync(path.join(REPO_ROOT, dir), { withFileTypes: true })) {
      const next = `${dir}/${entry.name}`;
      if (entry.isDirectory()) walk(next);
      else if (entry.name.endsWith('.php')) out.push(next);
    }
  };
  walk(rel);
  return out;
}

const stripComments = (t) => t.replace(/\/\*[\s\S]*?\*\//g, '').replace(/\/\/[^\n]*/g, '');

/* ── 1) The registry is exactly what this file says it is. ─────────────────────────────────────── */

test('the resolver registry is pinned verbatim — names and SQL', () => {
  assert.deepEqual(resolversFromSeam(), EXPECTED_RESOLVERS,
    'tenant_resolvers() in ' + SEAM_FILE + ' no longer matches the pinned registry. The resolvers '
    + 'are the one legitimate hole in the closed world; growing or widening them is a deliberate, '
    + 'reviewed act — update EXPECTED_RESOLVERS in the same diff and say why in the PR.');
});

test('every registered statement is a single-credential read of exactly its pinned tables, with no take-first', () => {
  const registry = resolversFromSeam();
  assert.deepEqual(Object.keys(EXPECTED_TABLES).sort(), Object.keys(registry).sort(),
    'every resolver must have a pinned table world in EXPECTED_TABLES — no unlisted resolver');
  for (const [name, sql] of Object.entries(registry)) {
    assert.equal((sql.match(/\?/g) || []).length, 1,
      `resolver '${name}' must take exactly ONE credential placeholder — a second parameter is how `
      + 'a narrow lookup becomes a general query');
    const tables = [...new Set([...sql.matchAll(/\b(?:FROM|JOIN|INTO|UPDATE)\s+`?([A-Za-z_][A-Za-z0-9_]*)`?/gi)]
      .map((m) => m[1].toLowerCase()))].sort();
    assert.deepEqual(tables, EXPECTED_TABLES[name],
      `resolver '${name}' must touch exactly its pinned tables (found: ${tables.join(', ') || 'none'})`);
    assert.ok(/^SELECT\b/i.test(sql), `resolver '${name}' must be a SELECT — resolvers never write`);
    assert.ok(!/\bLIMIT\b/i.test(sql),
      `resolver '${name}' must not carry a LIMIT: two matches is a HARD ERROR (mp_resolve_login_row), `
      + 'never "take the first" — taking the first is how one MSP\'s technician signs in as another\'s');
    assert.ok(!sql.includes(';'), `resolver '${name}' must be a single statement`);
  }
});

test('tenant_resolve_by() enforces the single-row rule and refuses unknown resolvers', () => {
  const i = SEAM.indexOf('function tenant_resolve_by');
  assert.ok(i >= 0, `${SEAM_FILE} must define tenant_resolve_by()`);
  const next = SEAM.indexOf('\nfunction ', i + 1);
  const fn = stripComments(next < 0 ? SEAM.slice(i) : SEAM.slice(i, next));
  assert.match(fn, /mp_resolve_login_row\s*\(/,
    'the single-row rule must run through mp_resolve_login_row() — the belt that still holds if a '
    + 'UNIQUE index is ever dropped by a future migration');
  assert.match(fn, /throw new TenantResolverInvalid/,
    'an unregistered resolver name must throw, never fall through to a default statement');
  assert.match(fn, /fetchAll\s*\(\s*\)/,
    'the resolver must fetch ALL rows so a multi-match is visible — fetch() would silently take the first');
});

/* ── 2) The call sites: a pinned allowlist, literal names only. ────────────────────────────────── */

test('customer installer resolver sites remain exact and downstream of verified tickets', () => {
  for (const file of ['portal/lib/installer_enrollment.php', 'portal/public/installer_manifest.php']) {
    const code = stripComments(readN(file));
    const calls = [...code.matchAll(/tenant_resolve_by\s*\(\s*([^),]*)/g)].map(m => m[1].trim());
    assert.deepEqual(calls, ["'enrollment_key_id'"], `${file}: exactly one literal key-id resolver`);
  }
  const endpoint = stripComments(readN('portal/public/installer_enrollment.php'));
  assert.ok(endpoint.indexOf('id_verify_install_ticket(') < endpoint.indexOf('mp_ie_check('));
  assert.match(endpoint, /if\(\$keyId===null\)throw new CustomerPortalRefused/);
  const manifest = stripComments(readN('portal/public/installer_manifest.php'));
  assert.ok(manifest.indexOf('id_verify_install_ticket(') < manifest.indexOf('tenant_resolve_by('));
  assert.match(manifest, /if \(\$rowId === null\) \{ \$fail\(/);
  const callers = [];
  for (const root of SCAN_ROOTS) for (const file of phpFilesUnder(root)) {
    if (file !== 'portal/lib/installer_enrollment.php' && /mp_ie_check\s*\(/.test(stripComments(readN(file)))) callers.push(file);
  }
  assert.deepEqual(callers, ['portal/public/installer_enrollment.php']);
});

test('native desktop discovery is one capability digest and verifies pairing before binding', () => {
  const code = stripComments(readN('portal/lib/desktop_native.php'));
  const calls = [...code.matchAll(/tenant_resolve_by\s*\(\s*([^),]*)/g)].map(m => m[1].trim());
  assert.deepEqual(calls, ["'desktop_native_capability'"]);
  assert.match(code, /tenant_resolve_by\('desktop_native_capability',hash\('sha256',\$capability\),\$pdo\)/);
  assert.match(code, /hash_equals\(\$row\['session_id'\],\$pairing\)/);
  assert.ok(code.indexOf("hash_equals($row['session_id'],$pairing)") < code.indexOf('tenant_bind('));
});

test('feedback scope resolves one verified bearer subject and preserves current authority without provisioning', () => {
  const code = stripComments(readN('portal/lib/westy_feedback.php'));
  const calls = [...code.matchAll(/tenant_resolve_by\s*\(\s*([^),]*)/g)].map(m => m[1].trim());
  assert.deepEqual(calls, ["'suite_subject'"], 'only this one audited pre-tenant subject lookup is admitted');
  const start = code.indexOf('function mp_feedback_scope_actor(');
  const end = code.indexOf('\nfunction ', start + 1);
  assert.ok(start >= 0 && end > start);
  const scope = code.slice(start, end);
  assert.ok(scope.indexOf('suite_jwt_verify_configured(') < scope.indexOf('tenant_resolve_by('));
  assert.match(scope, /tenant_resolve_by\('suite_subject',\$claims\['sub'\],\$pdo\)/);
  assert.match(scope, /\(int\)\$user\['is_active'\]!==1/);
  assert.match(scope, /\$user\['role'\]!==\$role/);
  assert.match(scope, /suite_sso_local_role\(\$claims\['8west:role'\]/);
  assert.match(scope, /auth_tenant_row\(\$tenantId,\$pdo\)/);
  assert.match(scope, /\$tenant\['slug'\]!==\$claims\['8west:tenant'\]/);
  for (const helper of ['auth_tenant_access_decision', 'suite_sso_session_version_claim', 'suite_revocation_decision', 'suite_mfa_policy_evaluate']) {
    assert.ok(scope.includes(`${helper}(`), `${helper} remains part of existing authority admission`);
  }
  assert.doesNotMatch(scope, /suite_sso_attempt|session_start_secure|INSERT\s+INTO|UPDATE\s+users|\$_SESSION\s*(?:=|\[[^\]]+\]\s*=)/,
    'the callback reads current authority; it cannot provision accounts or fabricate a PHP session');
});

test('tenant_resolve_by is called only from the allowlisted files, with literal registry names', () => {
  const offenders = [];
  const badNames = [];
  for (const root of SCAN_ROOTS) {
    for (const rel of phpFilesUnder(root)) {
      if (rel === SEAM_FILE) continue;   // the definition site
      const code = stripComments(readN(rel));
      const calls = [...code.matchAll(/tenant_resolve_by\s*\(\s*([^),]*)/g)];
      if (rel === 'portal/lib/lan_install_page.php') {
        assert.deepEqual(calls.map(call => call[1].trim()), ["'user_id'"]);
        assert.match(code, /\$uid = li_positive_id\(\$_SESSION\['uid'\] \?\? null\)/);
        assert.match(code, /tenant_resolve_by\('user_id', \$uid\)/);
      }
      if (calls.length === 0) continue;
      if (!RESOLVER_CALLERS.has(rel)) offenders.push(`${rel} (${calls.length} call(s))`);
      for (const c of calls) {
        const arg = c[1].trim();
        const lit = /^'([a-z_]+)'$/.exec(arg);
        if (!lit || !(lit[1] in EXPECTED_RESOLVERS)) badNames.push(`${rel}: tenant_resolve_by(${arg}`);
      }
    }
  }
  assert.deepEqual(offenders, [],
    'tenant_resolve_by() is being called outside the allowlist. The resolvers exist for login, '
    + 'session rehydrate and password reset — the flows that must find a user before a tenant is '
    + 'known. Anything else has a tenant and belongs behind the seam:\n  ' + offenders.join('\n  '));
  assert.deepEqual(badNames, [],
    'every tenant_resolve_by() call must name its resolver as a single-quoted literal from the '
    + 'registry — a variable name makes the set of reachable resolvers unreadable from the source:\n  '
    + badNames.join('\n  '));
});

test('the tenants-registry reader matches on the slug, never on ids, and only allowed files call it', () => {
  const i = SEAM.indexOf('function tenant_registry_lookup');
  assert.ok(i >= 0, `${SEAM_FILE} must define tenant_registry_lookup()`);
  const next = SEAM.indexOf('\nfunction ', i + 1);
  const fn = stripComments(next < 0 ? SEAM.slice(i) : SEAM.slice(i, next));
  assert.match(fn, /WHERE slug = \?/,
    'the lookup must match tenants.slug — the ratified join key (CLAIMS_CONTRACT_V1 §2)');
  assert.ok(!/WHERE\s+id\b/i.test(fn),
    'the lookup must NEVER match on id: Milepost tenants.id and 8 West ID tenant ids are independent '
    + 'sequences that happen to agree at 1 today (T-2 migration header: "DO NOT match on ids")');

  const offenders = [];
  for (const root of SCAN_ROOTS) {
    for (const rel of phpFilesUnder(root)) {
      if (rel === SEAM_FILE) continue;
      if (!/tenant_registry_lookup\s*\(/.test(stripComments(readN(rel)))) continue;
      if (!REGISTRY_CALLERS.has(rel)) offenders.push(rel);
    }
  }
  assert.deepEqual(offenders, [],
    'tenant_registry_lookup() is being called outside the allowlist — the token-claim resolution in '
    + 'auth.php is its one job:\n  ' + offenders.join('\n  '));
});

/* ── 3) The SSO tenant gate keeps its fail-closed vocabulary. ──────────────────────────────────── */

// Comments are stripped before every auth.php assertion below: an anchor satisfied by a docblock
// sentence would let the enforcing CODE be deleted while the guard stayed green.
const AUTH_CODE = stripComments(AUTH);

test('auth.php resolves the 8west:tenant claim and refuses every unresolvable shape', () => {
  assert.ok(AUTH_CODE.includes("'8west:tenant'"),
    'suite_sso_attempt() must read the 8west:tenant claim — the slug is how a token names its MSP');
  for (const reason of ['tenant_claim_invalid', 'tenant_claim_missing', 'tenant_registry_missing',
                        'tenant_unknown', 'tenant_not_active', 'tenant_mismatch', 'tenant_schema_missing']) {
    assert.ok(AUTH_CODE.includes(`suite_sso_refuse('${reason}'`),
      `auth.php must keep the audited '${reason}' refusal — removing one collapses a distinct `
      + 'failure into a silent admission or an unexplainable deny');
  }
  assert.ok(!/8west:tenant[^\n]*\btenants\.id\b/.test(AUTH_CODE),
    'the claim must never be joined against a tenant id');
});

test('the tenant-mismatch refusal fires BEFORE the subject backfill can write', () => {
  // Order in the source is load-bearing: the mismatch check must sit between the subject resolver
  // and the first UPDATE, or a mis-issued token binds/edits another tenant's account before being
  // turned away.
  const resolveIdx = AUTH_CODE.indexOf("tenant_resolve_by('suite_subject'");
  const mismatchIdx = AUTH_CODE.indexOf("suite_sso_refuse('tenant_mismatch'");
  const backfillIdx = AUTH_CODE.indexOf('UPDATE users SET suite_subject');
  assert.ok(resolveIdx >= 0 && mismatchIdx >= 0 && backfillIdx >= 0,
    'expected the subject resolver, the tenant_mismatch refusal, and the subject backfill in auth.php');
  assert.ok(resolveIdx < mismatchIdx && mismatchIdx < backfillIdx,
    'the tenant_mismatch refusal must run after the subject lookup and before the backfill UPDATE');
});

test('the SSO provisioning INSERT stamps the resolved tenant', () => {
  const m = /INSERT INTO users \(([^)]*)\)/.exec(AUTH_CODE);
  assert.ok(m, 'auth.php must hold the SSO provisioning INSERT');
  const cols = m[1].split(',').map((c) => c.trim());
  assert.ok(cols.includes('tenant_id'),
    'the provisioning INSERT decides which MSP a new technician belongs to — it must name tenant_id '
    + 'explicitly, never lean on the column DEFAULT (which files everyone under 8 West)');
  assert.ok(cols.includes('suite_subject'),
    'the provisioning INSERT must still write the immutable subject at creation');
});

/* ── 4) T-4: enrollment derives, gates, and stamps the tenant. ─────────────────────────────────── */

const ENROLL_CODE = stripComments(readN('portal/public/api/enroll.php'));
const KEYS_PAGE = stripComments(readN('portal/public/enroll-keys.php'));

test('enroll.php resolves the key, runs the tenant gate, and refuses before any write', () => {
  assert.ok(ENROLL_CODE.includes("tenant_resolve_by('enrollment_key'"),
    'enrollment must resolve the presented key through the registered resolver');
  const gateIdx = ENROLL_CODE.indexOf('mp_enroll_tenant_gate(');
  assert.ok(gateIdx >= 0, 'enrollment must run the pure tenant gate — a key with no customer, an '
    + 'unresolvable tenant, or a non-active tenant refuses (a device is never tenant-less)');
  const mismatchIdx = ENROLL_CODE.indexOf('tenant_mismatch');
  const firstWrite = ENROLL_CODE.search(/UPDATE agents SET auth_token_hash|INSERT INTO agents/);
  assert.ok(mismatchIdx >= 0, 'the cross-tenant re-enroll refusal (tenant_mismatch) must exist — '
    + 'a key must never re-attach another tenant\'s device');
  assert.ok(firstWrite >= 0 && gateIdx < firstWrite && mismatchIdx < firstWrite,
    'both refusals must run BEFORE the first agents write — refusing after the write is not refusing');
});

test('the enrolling device is stamped and the writes run under the resolved tenant', () => {
  const m = /INSERT INTO agents \(([^)]*)\)/.exec(ENROLL_CODE);
  assert.ok(m, 'enroll.php must hold the agents INSERT');
  const cols = m[1].split(',').map((c) => c.trim());
  assert.ok(cols.includes('tenant_id') && cols.includes('client_id'),
    'the agents INSERT decides which MSP owns the machine — tenant_id must be named explicitly '
    + '(never the column DEFAULT), beside the key\'s client_id');
  assert.ok(/tenant_scope\s*\(\s*\$tenantId/.test(ENROLL_CODE),
    'the enrollment writes must run inside tenant_scope($tenantId, …), so audit() stamps the rows '
    + 'and the unbind is structural');
});

test('the tenant gate exists in the seam with its full refusal vocabulary', () => {
  const i = SEAM.indexOf('function mp_enroll_tenant_gate');
  assert.ok(i >= 0, `${SEAM_FILE} must define mp_enroll_tenant_gate()`);
  const next = SEAM.indexOf('\nfunction ', i + 1);
  const fn = stripComments(next < 0 ? SEAM.slice(i) : SEAM.slice(i, next));
  for (const reason of ['bad_key', 'key_without_client', 'tenant_unresolved', 'tenant_not_active']) {
    assert.ok(fn.includes(`'${reason}'`),
      `the gate must keep the '${reason}' refusal — each names a distinct failure in the audit log`);
  }
  assert.match(fn, /!== 'active'/, 'only an ACTIVE tenant may enroll new devices (the T-3 door, applied to the fleet)');
});

test('enrollment keys can no longer be minted without a client', () => {
  assert.ok(KEYS_PAGE.includes('every enrollment key must belong to one'),
    'enroll-keys.php must refuse creating a client-less key — the key\'s client is where an '
    + 'enrolling device gets its owner and tenant');
  assert.ok(!KEYS_PAGE.includes('Any / unassigned'),
    'the "Any / unassigned" option must stay gone — offering it recreates the orphan-key path');
});
