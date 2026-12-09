'use strict';

/**
 * PHASE 6.4 — REAL-TIME TERMINAL: PORTAL UI + GRANT MINTING GUARD (test-only).
 *
 * Runs automatically in CI via `node --test "tests/repo/*.test.js"`. Pins the portal slice of
 * docs/PHASE_6_4_REALTIME_TERMINAL.md without a database, network, backend, or browser:
 *
 *   1. the hermetic PHP grant test passes (known vectors, expiry, tamper) and is hermetic;
 *   2. the grant/ticket construction in lib/terminal_grant.php is the spec-§3 pinned one
 *      (digest-rooted grant the agent can verify, service_secret-rooted ticket the backend
 *      verifies, TTLs, payload shapes, key separation);
 *   3. terminal_open.php gates in the right order (auth → admin/tech → POST → CSRF → action →
 *      realtime-on → ownership via the seam → 'terminal' capability → RT-online BEFORE minting →
 *      audit → mint → backend /svc-term-open), audits the open/close pair, and can never log content;
 *   4. terminal.php is session-authed, internal-roles-only, tenant-scoped through the seam,
 *      capability-filtered, RT-presence-honest, escaped, states sessions are not recorded, wires
 *      the vendored version-pinned xterm assets, and widens CSP connect-src ONLY to the wss origin;
 *   5. assets/js/terminal.js speaks exactly the wire contract: fetch only terminal_open.php, WSS
 *      with subprotocol milepost.v1, term_hello first (ticket never in the URL), PROTOCOL §3
 *      envelope, base64 byte payloads, resize/idle/lifetime handling, honest close reasons
 *      (incl. 4401/4404/4409), unload close, and NOTHING persisted or logged;
 *   6. the 'terminal' capability is registered (Windows, min 1.24.0) and the vendored xterm files
 *      exist with provenance + checksums.
 *
 * DELIBERATELY NO strict change-set scope test: Phase 6.4 lands portal+backend+agent slices on one
 * integration branch, so an "exactly these files" assertion would fail on sibling slices' work.
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');

const { REPO_ROOT, screens } = require('./_helpers');

const IN_CI = process.env.GITHUB_ACTIONS === 'true';

function read(rel) { return fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8'); }
function readN(rel) { return read(rel).replace(/\r\n/g, '\n'); }
function stripPhpComments(src) {
  return src.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|\s)\/\/[^\n]*/g, '$1').replace(/(^|\s)#[^\n]*/g, '$1');
}
function phpFunction(src, name) {
  const i = src.indexOf(`function ${name}(`);
  assert.ok(i >= 0, `function ${name}() must exist`);
  const end = src.indexOf('\n}\n', i);
  assert.ok(end >= 0, `function ${name}() must terminate`);
  return src.slice(i, end + 3);
}

const LIB = readN('portal/lib/terminal_grant.php');
const ENDPOINT = readN('portal/public/terminal_open.php');
const PAGE = readN('portal/public/terminal.php');
const JS = readN('portal/public/assets/js/terminal.js');
const RENDER = readN('portal/lib/render.php');
const CAPS = readN('portal/lib/capabilities.php');
const SAMPLE = readN('portal/config/config.sample.php');

const PHP_TEST_REL = 'portal/tests/terminal_grant_test.php';

function runPhp(t) {
  let stdout;
  try {
    stdout = execFileSync('php', [PHP_TEST_REL], { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') {
      if (IN_CI) assert.fail('php is unavailable in CI — the Phase 6.4 grant test must not skip');
      t.skip('php CLI not available locally');
      return { skipped: true };
    }
    assert.fail(`PHP terminal grant test failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  const m = stdout.match(/^MP_TEMP_ROOT=(.+)$/m);
  return { skipped: false, stdout, tempRoot: m ? m[1].trim() : null };
}
function outsideRepo(p) {
  const norm = (s) => s.replace(/\\/g, '/').toLowerCase();
  return !norm(p).startsWith(norm(REPO_ROOT) + '/');
}

/* ── 1. Hermetic behavioural proof. ──────────────────────────────────────────────────────────── */

test('the Phase 6.4 PHP grant test passes and is hermetic (fixture outside the checkout)', (t) => {
  assert.ok(fs.existsSync(path.join(REPO_ROOT, PHP_TEST_REL)), `${PHP_TEST_REL} must exist`);
  const r = runPhp(t);
  if (r.skipped) return;
  assert.match(r.stdout, /PHASE 6\.4 TERMINAL GRANT TESTS PASSED/, r.stdout);
  assert.ok(r.tempRoot && outsideRepo(r.tempRoot), `the fixture must live outside the checkout: ${r.tempRoot}`);
  assert.match(r.tempRoot, /[\\/]mp-p64-[0-9a-f]+$/i, `the fixture must use the mp-p64- prefix: ${r.tempRoot}`);
  assert.ok(!fs.existsSync(r.tempRoot), 'the test must remove its temporary fixture on exit');
});

test('the Phase 6.4 PHP test pins the cross-stack known vectors (Node reference constants)', () => {
  const SRC = readN(PHP_TEST_REL);
  assert.match(SRC, /Node crypto implementation/, 'must document the independent reference implementation');
  assert.match(SRC, /aef582bd2948de897ba8e222f7aa347acc66529a4c2d1cf7ec7b5fb7ec3ba252/,
    'the derived-key vector is pinned');
  assert.match(SRC, /d024f9bcb85a62a2827ca2fc697dbbbddb96d9763b668d31dbf9e0b24fb4bff7/, 'the grant token vector is pinned');
  assert.match(SRC, /mjGkSWtqfGQMwVjwqLTs5rWNj1rcMSRtGuZGHGR4f_0/, 'the ticket token vector is pinned');
  assert.match(SRC, /exclusive boundary/, 'expiry is pinned as an exclusive boundary');
});

/* ── 2. The pinned grant/ticket construction (spec §3). ──────────────────────────────────────── */

test('the derived key is HMAC(service_secret, milepost-terminal-v1), raw 32 bytes', () => {
  const fn = phpFunction(LIB, 'mp_term_derive_key');
  assert.match(fn, /hash_hmac\('sha256', MP_TERM_KEY_CONTEXT, \$serviceSecret, true\)/,
    'raw-output HMAC with the service_secret as key and the context as message');
  assert.match(LIB, /const MP_TERM_KEY_CONTEXT\s*=\s*'milepost-terminal-v1';/, 'the context string is pinned');
  assert.match(fn, /if \(\$serviceSecret === ''\) return '';/, 'an empty secret derives nothing');
});

test('token envelope, TTLs, and payload shapes are the spec-§3 pins', () => {
  assert.match(LIB, /const MP_TERM_GRANT_TTL\s*=\s*120;/, 'grant exp ≤ 120 s');
  assert.match(LIB, /const MP_TERM_TICKET_TTL\s*=\s*60;/, 'ticket exp ≤ 60 s');
  const sign = phpFunction(LIB, 'mp_term_sign');
  assert.match(sign, /JSON_UNESCAPED_SLASHES/, 'payload JSON is unescaped-slashes');
  assert.match(sign, /hash_hmac\('sha256', \$json, \$derivedKey, true\)/, 'HMAC over the exact payload bytes');
  assert.match(sign, /mp_term_b64url_encode\(\$json\) \. '\.' \. mp_term_b64url_encode\(\$sig\)/,
    'b64url(json).b64url(sig) envelope (install-ticket shape)');
  const open = phpFunction(LIB, 'mp_term_open');
  assert.match(open, /hash_equals\(\$expect, \$sig\)/, 'constant-time compare');
  assert.match(open, /strlen\(\$sig\) !== 32/, 'raw 32-byte signature required');
  const grant = phpFunction(LIB, 'mp_term_mint_grant');
  // The grant is the digest-rooted dot format: v1.<agent>.<user>.<tenant>.<snonce>.<exp>.<hex sig>
  // — rooted in the agent's token digest (agents.auth_token_hash), never service_secret, so the
  // AGENT can verify it before any ConPTY work.
  assert.match(grant, /'v1\.' \. \$agentId \. '\.' \. \$userId \. '\.' \. \$tenantId \. '\.' \. \$snonce/,
    'grant payload is the pinned dot format');
  assert.match(grant, /hash_hmac\('sha256', \$payload, \$key\)/, 'grant sig is lowercase-hex HMAC over the ASCII payload');
  const gkey = phpFunction(LIB, 'mp_term_grant_key');
  assert.match(gkey, /hash_hmac\('sha256', MP_TERM_GRANT_KEY_CONTEXT, hex2bin\(\$tokenDigestHex\), true\)/,
    'grant key is HMAC(token digest, milepost-terminal-grant-v1)');
  assert.match(LIB, /const MP_TERM_GRANT_KEY_CONTEXT\s*=\s*'milepost-terminal-grant-v1';/, 'the grant context string is pinned');
  const ticket = phpFunction(LIB, 'mp_term_mint_ticket');
  for (const k of ["'v'", "'purpose'", "'agent_id'", "'tenant_id'", "'snonce'", "'iat'", "'exp'"]) {
    assert.ok(ticket.includes(k), `ticket payload carries ${k}`);
  }
  assert.ok(!ticket.includes("'user_id'"), 'the browser ticket never carries user_id (the grant binds the user)');
});

test('ticket verification is fail-closed: exact keys, purpose, lifetime cap, exclusive exp, skew-bounded iat', () => {
  const fn = phpFunction(LIB, 'mp_term_verify_payload');
  assert.match(fn, /mp_term_keys_exact\(\$d, array_merge\(\['v', 'purpose'\], \$idKeys, \['snonce', 'iat', 'exp'\]\)\)/,
    'exact key set — no missing or extra fields');
  assert.match(fn, /\$d\['purpose'\] !== \$purpose/, 'purpose separation (grant ≠ ticket)');
  assert.match(fn, /\$life <= 0 \|\| \$life > \$maxTtl/, 'lifetime must be positive and within the cap');
  assert.match(fn, /\$now >= \$d\['exp'\]/, 'exp is an exclusive boundary');
  assert.match(fn, /\$d\['iat'\] > \$now \+ MP_TERM_CLOCK_SKEW/, 'future-issued beyond skew rejected');
  assert.match(fn, /\{22\}\$\/D', \$d\['snonce'\]/, 'snonce is exactly 22 URL-safe chars');
});

test('grant verification is fail-closed: 7 dot parts, shape checks, exp window, constant-time HMAC', () => {
  const fn = phpFunction(LIB, 'mp_term_verify_grant');
  assert.match(fn, /count\(\$parts\) !== 7 \|\| \$parts\[0\] !== 'v1'/, 'exactly 7 dot parts, version 1');
  assert.match(fn, /\^\[0-9\]\{1,18\}\$\/D', \$n\)/, 'positive-decimal ids/exp');
  assert.match(fn, /\{22\}\$\/D', \$snonce\)/, 'snonce is exactly 22 URL-safe chars');
  assert.match(fn, /\^\[a-f0-9\]\{64\}\$\/D', \$sig\)/, 'signature is 64 lowercase hex');
  assert.match(fn, /\$expN <= \$now/, 'exp is an exclusive boundary');
  assert.match(fn, /MP_TERM_GRANT_MAX_FUTURE/, 'absurd-future window enforced');
  assert.match(fn, /hash_equals\(hash_hmac\('sha256', \$payload, \$key\), \$sig\)/,
    'constant-time HMAC compare over the exact payload');
});

/* ── 3. Endpoint gate order + the no-content invariant. ─────────────────────────────────────── */

test('terminal_open.php gates in the correct order, and audits before minting (spec §3)', () => {
  assert.match(ENDPOINT, /require_once __DIR__ \. '\/\.\.\/lib\/auth\.php'/, 'must require auth.php');
  const CODE = stripPhpComments(ENDPOINT);
  // The pre-branch gates run for BOTH actions, in this order.
  const preOrder = ['enforce_https', 'current_user', "['admin', 'tech']", 'POST required', 'csrf_check', "=== 'close'"];
  let last = -1;
  for (const tok of preOrder) {
    const at = CODE.indexOf(tok);
    assert.ok(at > last, `gate/step "${tok}" must appear in order (after the previous step)`);
    last = at;
  }
  // The open branch (after the action discriminator) gates: realtime on → ownership → capability →
  // RT-online → audit → mint → backend open → failure closes the audit pair → response.
  const openCode = CODE.slice(CODE.indexOf("!== 'open'"));
  const order = [
    'mp_term_mode_roles()',
    'mp_term_role_may_open($role, $mode)',
    'rt_enabled()',
    'mp_term_open_find_agent($tenantId, $agentId)',
    'mp_term_confirm_matches($agent,',
    "mp_agent_supports_capability($agent, 'terminal')",
    'rt_agent_online($agentId, $tenantId)',
    "'terminal_open'",
    'mp_term_mint_grant',
    "rt_call('POST', '/svc-term-open'",
    "'terminal_close'",
    'json_out',
  ];
  last = -1;
  for (const tok of order) {
    // A v3 signing failure also closes the audit pair before dispatch.
    const at = openCode.indexOf(tok, tok === "'terminal_close'" ? last + 1 : 0);
    assert.ok(at > last, `open-branch gate/step "${tok}" must appear in order (after the previous step)`);
    last = at;
  }
  assert.match(ENDPOINT, /json_err\('Unauthorized', 401\)/, '401 without a session');
  assert.match(ENDPOINT, /\['admin', 'tech'\], true\)\) json_err\([^)]*403\)/, 'admin/tech only → 403');
  assert.match(ENDPOINT, /json_err\('POST required', 405\)/, 'non-POST → 405');
  // Frank, 2026-11-15: only admins open the admin (SYSTEM) shell — decided here, not by the button.
  assert.match(ENDPOINT, /if \(!mp_term_role_may_open\(\$role, \$mode\)\) \{\s*json_err\([^)]*403\);/,
    'a role that may not open the requested mode → 403');
  assert.match(ENDPOINT, /\$mode = mp_term_post_string\(\$_POST, 'mode'\);\s*if \(\$mode === null \|\| !array_key_exists\(\$mode, mp_term_mode_roles\(\)\)\) json_err\([^)]*400\)/,
    'a non-string, unknown or missing mode → 400');
  assert.match(ENDPOINT, /\$confirm = mp_term_post_string\(\$_POST, 'confirm'\);\s*if \(\$confirm === null \|\| !mp_term_confirm_matches\(\$agent, \$confirm\)\) \{\s*json_err\([^)]*400\);/,
    'the typed confirmation is a string and is checked on the server');
  assert.doesNotMatch(stripPhpComments(ENDPOINT), /\(string\)\(\$_POST\[|\(int\)\(\$_POST\[/,
    'no POST field is cast blindly (an array must be a 400, not "Array" or 1)');
  // A close needs a role that may open a shell, and a terminal_open row of this person's on this computer.
  assert.match(ENDPOINT, /if \(\$action === 'close'\) \{[\s\S]{0,400}if \(mp_term_allowed_modes\(\$role\) === \[\]\) json_err\('Forbidden', 403\);/,
    'a role that may open no shell cannot record a close');
  assert.match(ENDPOINT, /FROM audit_log WHERE tenant_id = \? AND user_id = \? AND agent_id = \? AND action = 'terminal_open'\s+AND created_at >= \? AND detail LIKE \?/,
    'a close is only for THE session this person opened (matched by its reference), tenant-scoped');
  assert.match(ENDPOINT, /if \(\$ref === null \|\| !mp_term_session_ref_ok\(\$ref\)\) json_err\([^)]*400\);/,
    'the session reference is 16 hex characters or the close is a 400 (so the LIKE has no wildcard of its own)');
  assert.match(JS, /action: 'close', ref: S\.ref,/, 'the client names its own session when it records the close');
  const roles = phpFunction(LIB, 'mp_term_mode_roles');
  assert.match(roles, /'system' => \['admin'\],/, 'the SYSTEM shell is admin-only');
  assert.doesNotMatch(roles, /'tech'/, 'no technician can open a shell until the user shell ships');
  assert.match(ENDPOINT, /!rt_enabled\(\)\) json_err\([^)]*503\)/, 'realtime off → 503');
  assert.match(ENDPOINT, /json_err\('Not found', 404\)/, 'missing/unowned agent → 404');
  assert.match(ENDPOINT, /too old for the terminal \(needs agent 1\.24\.0/, 'capability refusal names 1.24.0');
  assert.match(ENDPOINT,
    /tenant_prepare\(\s*db\(\),\s*'SELECT a\.\* FROM agents a JOIN clients c ON c\.id = a\.client_id AND c\.tenant_id = \?/,
    'device boundary: OWNERSHIP via the tenancy seam');
  // §6: the offline answer comes before any mint call in the open flow.
  const offlineAt = stripPhpComments(ENDPOINT).indexOf('rt_agent_online($agentId, $tenantId)');
  const mintAt = stripPhpComments(ENDPOINT).indexOf('mp_term_mint_grant');
  assert.ok(offlineAt >= 0 && mintAt > offlineAt, '"agent offline" is answered BEFORE any ticket is minted');
  assert.ok(!/require_login\s*\(/.test(ENDPOINT), 'must use current_user(), not require_login()');
});

test('the endpoint hands the grant to the backend on the service-signed channel and closes the audit pair', () => {
  assert.match(ENDPOINT, /rt_call\('POST', '\/svc-term-open', \[/, 'POST /svc-term-open (spec §4)');
  assert.match(ENDPOINT, /'grant'\s+=>\s+\$grant/, 'the grant rides the open call body');
  assert.match(ENDPOINT, /audit\(\$uid, \$agentId, 'terminal_open', mp_term_audit_open_detail\(\$mode, \$cols, \$rows, \$ref\)\)/,
    'open audit uses the no-content helper');
  assert.match(ENDPOINT, /audit\(\$uid, \$agentId, 'terminal_close', mp_term_audit_close_detail\(/,
    'a failed open closes the audit pair with the honest reason');
  assert.match(ENDPOINT, /'ticket'\s+=>\s+\$ticket/, 'the browser receives only the ticket half');
  // Grant v2 + the agent's signed answer (docs/TERMINAL_USER_SHELL_DESIGN.md §5–§6).
  assert.match(ENDPOINT, /\$termKey\s+= mp_term_agent_key\(\$agent\);\s*if \(\$isLinux\)/);
  assert.match(ENDPOINT, /} else \{\s*if \(!mp_agent_supports_capability\(\$agent, 'terminal'\)\) \{[^}]+}\s*\$signedOpen = \$termKey !== '' && mp_agent_supports_capability\(\$agent, 'terminal_v2'\)\s*&& mp_token_rotated\(\$agent\['capabilities_json'\] \?\? null\);/,
    'v2 only with a term_key (terminal.key_secret set) and the stored terminal_v2 capability');
  // The v2 key is the portal-only per-agent term_key, never the token digest the RT backend can derive.
  assert.match(ENDPOINT, /mp_term_verify_ack\(\$termKey, \$snonce, \$mode, \$res\)/, 'the answer is checked under term_key');
  const keyHex = phpFunction(LIB, 'mp_term_key_hex');
  assert.match(keyHex, /hash_hmac\('sha256', MP_TERM_GRANT_V2_KEY_CONTEXT \. \$agentId \. '\|' \. \$tokenDigestHex, \$keySecret\)/,
    'term_key = HMAC(terminal.key_secret, context | agent id | token hash)');
  assert.doesNotMatch(phpFunction(LIB, 'mp_term_grant_key_v2'), /auth_token_hash|tokenDigest/, 'the v2 signing key is not derived from the token');
  const hb = readN('portal/public/api/heartbeat.php');
  assert.match(hb, /\[\$capSet, \$termKeyToSend\] = mp_term_heartbeat_key\(\$capSet, \$in\['terminal_key_id'\] \?\? null,\s*\$rotated \? mp_term_agent_key\(\$agent\) : '', \$heartbeatPlatform\);/,
    'the heartbeat keeps terminal_v2 only for the current key id');
  assert.match(hb, /if \(\$termKeyToSend !== ''\) \$resp\['terminal_key'\] = \$termKeyToSend;/, 'the key rides only the HTTPS heartbeat response, only when needed');
  assert.doesNotMatch(stripPhpComments(hb), /(error_log|audit)\([^;]*(termKey|terminal_key|\$in\b|\$resp\b)/, 'neither the key nor the bodies are logged or audited');
  assert.match(phpFunction(LIB, 'mp_term_heartbeat_key'), /hash_equals\(\$expected, \$reportedId\)/, 'the key id is compared in constant time');
  assert.match(ENDPOINT, /if \(\$mode !== 'system' && !\$signedOpen\) \{\s*json_err\([^)]*409\);/,
    'an older agent can only be asked for the SYSTEM shell');
  assert.match(ENDPOINT, /mp_term_mint_grant_v2\(\$termKey, \$agentId, \$uid, \$tenantId, \$mode, \$role, \$snonce, \$now\)/,
    'the v2 grant binds the mode and the opener role');
  const CODE = stripPhpComments(ENDPOINT);
  const verifyAt = CODE.indexOf('mp_term_verify_ack($termKey, $snonce, $mode, $res)');
  const closeAt = CODE.indexOf("rt_call('POST', '/svc-term-close'");
  const openedAt = CODE.indexOf("'terminal_opened'");
  const outAt = CODE.lastIndexOf('json_out([');
  assert.ok(verifyAt > 0 && closeAt > verifyAt && openedAt > closeAt && outAt > openedAt,
    'the signed answer is checked (and a bad one closed) before terminal_opened and before the ticket goes out');
  assert.match(CODE, /'reason'\s+=>\s+'ack_invalid',[\s\S]{0,200}mp_term_audit_close_detail\(\$mode, 'ack_invalid', 0\)\);[\s\S]{0,400}terminal_close_unconfirmed[\s\S]{0,120}json_err\([^)]*502\);/,
    'a bad answer is closed on the backend, audited, and answered 502 without a ticket');
  assert.match(ENDPOINT, /'idle_secs'\s+=>\s+MP_TERM_IDLE_SECS/, 'the UI mirrors the real idle limit');
  assert.match(ENDPOINT, /'max_age_secs'\s+=>\s+MP_TERM_MAX_AGE_SECS/, 'the UI mirrors the real lifetime cap');
});

test('no terminal content can reach logs, files, or audit detail', () => {
  for (const src of [stripPhpComments(LIB), stripPhpComments(ENDPOINT), stripPhpComments(PAGE)]) {
    for (const sink of [/error_log\s*\(/, /file_put_contents\s*\(/, /\bfwrite\s*\(/, /\bfopen\s*\(/, /syslog\s*\(/]) {
      assert.doesNotMatch(src, sink, `the new code must not write logs/files (${sink})`);
    }
  }
  assert.ok(!/audit\([^)]*\$ticket|audit\([^)]*\$grant/.test(ENDPOINT),
    'the tokens themselves are never audited (only geometry/reason/duration)');
  const openDetail = phpFunction(LIB, 'mp_term_audit_open_detail');
  assert.match(openDetail, /function mp_term_audit_open_detail\(string \$mode, int \$cols, int \$rows, string \$ref\)/,
    'open detail cannot receive content');
  const closeDetail = phpFunction(LIB, 'mp_term_audit_close_detail');
  assert.match(closeDetail, /function mp_term_audit_close_detail\(string \$mode, string \$reason, int \$durationSecs\)/,
    'close detail cannot receive content');
  const openedDetail = phpFunction(LIB, 'mp_term_audit_opened_detail');
  assert.match(openedDetail, /function mp_term_audit_opened_detail\(string \$mode, int \$session, string \$user, bool \$signed\)/,
    'the opened detail takes only the mode, the Windows session, the user name and whether it was signed');
  assert.match(openedDetail, /mp_term_user_name_ok\(\$user\) \? mp_term_b64url_encode\(\$user\) : 'unknown'/,
    'a user name outside the audit charset is never written, and a valid one is base64url (spaces stay unambiguous)');
  assert.match(closeDetail, /in_array\(\$reason, mp_term_close_reasons\(\), true\)/,
    'close reasons normalize against the closed vocabulary');
  const reasons = phpFunction(LIB, 'mp_term_close_reasons');
  for (const r of ['user_close', 'shell_exited', 'socket_lost', 'idle', 'max_age', 'busy', 'unsupported',
    'grant_invalid', 'conpty_failed', 'agent_offline', 'ticket_invalid', 'error']) {
    assert.ok(reasons.includes(`'${r}'`), `close vocabulary covers ${r}`);
  }
});

/* ── 4. Page discipline. ─────────────────────────────────────────────────────────────────────── */

test('terminal.php: auth, internal roles, tenant seam, capability filter, RT presence', () => {
  assert.match(PAGE, /require_login\(\)/, 'session auth required');
  assert.match(PAGE, /in_array\(\$role, \['admin', 'tech'\], true\)/, 'internal roles only');
  assert.match(PAGE, /tenant_prepare\(\$pdo,/, 'device list goes through the tenancy seam');
  assert.match(PAGE, /c\.tenant_id = \?[\s\S]*a\.tenant_id = \?/, 'both agents and clients carry a tenant predicate');
  assert.match(PAGE, /mp_agent_supports_capability\(\$a, 'terminal'\)/,
    'only terminal-capable (agent ≥ 1.24.0, Windows) devices are offered');
  assert.match(PAGE, /rt_presence\(/, 'RT presence is consulted (not just the heartbeat rule)');
  assert.match(PAGE, /\$online && \$wsUrl !== ''\) \? '' : ' disabled'/, 'offline/unconfigured devices are disabled');
});

test('terminal.php: escaping, honesty, vendored xterm, and the CSP wss exception', () => {
  assert.match(PAGE, /Sessions are not recorded/, 'the page states sessions are not recorded (spec §5)');
  assert.match(PAGE, /never\s*\n?\s*written to the database or to logs/, 'the no-content wording is explicit');
  assert.match(PAGE, /15 minutes without typing/, 'the idle limit is stated');
  assert.match(PAGE, /2 hours/, 'the lifetime cap is stated');
  assert.match(PAGE, /e\(\$csrf\)/, 'the CSRF token is escaped into the page');
  assert.match(PAGE, /assets\/vendor\/xterm\/xterm\.js\?v=5\.5\.0/, 'xterm 5.5.0 is the pinned vendor build');
  assert.match(PAGE, /assets\/vendor\/xterm\/xterm-addon-fit\.js\?v=0\.10\.0/, 'fit addon 0.10.0 is pinned');
  assert.match(PAGE, /assets\/vendor\/xterm\/xterm\.css\?v=5\.5\.0/, 'the vendored stylesheet is pinned');
  assert.match(PAGE, /assets\/js\/terminal\.js\?v=<\?= MP_ASSET_VER \?>/, 'the client is the portal asset');
  assert.match(PAGE, /layout_header\('Terminal', \$user, true, false, \$wsOrigin\)/,
    'the ONLY CSP widening is the validated wss origin passed to the layout');
  assert.match(PAGE, /mp_term_ws_origin\(\$wsUrl\)/, 'the origin is derived+validated, never free-form');
  assert.match(RENDER, /string \$extraConnectSrc = ''/, 'layout_header takes the opt-in connect-src');
  assert.match(RENDER, /\^wss:\/\/\[A-Za-z0-9\.\-\]\+\(\?::\[0-9\]\{1,5\}\)\?\$/,
    'the layout validates the extra source to a bare wss origin');
  assert.match(RENDER, /connect-src 'self' " \. \$extraConnectSrc/, 'only connect-src is widened');
  assert.equal(screens().byFile['terminal.php'].lit, 'clients.php', 'nav highlighting maps the computer tools to Clients & computers');
});

/* ── 5. The browser wire contract. ───────────────────────────────────────────────────────────── */

test('the JS fetches only terminal_open.php and opens WSS with the milepost.v1 subprotocol', () => {
  const fetches = [...JS.matchAll(/fetch\(\s*'([^']+)'/g)].map((m) => m[1]);
  assert.deepEqual([...new Set(fetches)], ['terminal_open.php'], 'the client calls only the session endpoint');
  assert.match(JS, /new WebSocket\(openResp\.ws_url, 'milepost\.v1'\)/, 'subprotocol is pinned at the handshake');
  assert.match(JS, /ws_url/, 'the WSS URL comes from the portal response (server-side config), never hardcoded');
  assert.match(JS, /ws\.send\(frame\('term_hello', \{ ticket: openResp\.ticket \}\)\)/,
    'term_hello with the ticket is the first frame — never in the URL');
  const helloAt = JS.indexOf("frame('term_hello'");
  const onopenAt = JS.indexOf('ws.onopen = function');
  assert.ok(onopenAt >= 0 && helloAt > onopenAt, 'term_hello is sent from onopen');
});

test('the JS envelope is PROTOCOL §3 and payloads are base64 bytes', () => {
  assert.match(JS, /JSON\.stringify\(\{ t: t, id: null, ts: Math\.floor\(Date\.now\(\) \/ 1000\), d: d \|\| \{\} \}\)/,
    'fire-and-forget frames carry id:null and a ts');
  assert.match(JS, /btoa\(bin\)/, 'input bytes are base64-encoded');
  assert.match(JS, /atob\(b64\)/, 'output base64 is decoded');
  assert.match(JS, /new TextEncoder\(\)/, 'input is UTF-8 encoded before base64');
  assert.match(JS, /new Uint8Array\(bin\.length\)/, 'output decodes to raw bytes');
  assert.match(JS, /term\.write\(b64ToBytes\(d\.data\)\)/, 'xterm receives raw bytes (split-UTF-8 safe)');
  assert.match(JS, /send\('term_in', \{ sid: S\.sid, data: bytesToB64\(encodeInput\(s\)\) \}\)/,
    'term_in carries the session id + base64 bytes');
  assert.match(JS, /send\('term_resize', \{ sid: S\.sid, cols: term\.cols, rows: term\.rows \}\)/,
    'term_resize follows the fit addon');
  assert.match(JS, /ResizeObserver/, 'resize is observed, not polled');
  assert.match(JS, /d\.sid !== S\.sid/, 'frames for a session this browser does not own are dropped');
});

test('close honesty: real reasons, §7 codes, unload close, no silent reconnect', () => {
  for (const r of ['shell_exited', 'socket_lost', 'idle', 'max_age', 'busy', 'unsupported', 'grant_invalid',
    'conpty_failed', 'agent_offline', 'user_close']) {
    assert.ok(JS.includes(`case '${r}':`), `close reason ${r} has honest wording`);
  }
  for (const code of ['4401', '4404', '4409']) {
    assert.ok(JS.includes(`=== ${code}`), `close code ${code} is mapped`);
  }
  assert.match(JS, /cannot be resumed/, 'a dropped socket says it cannot resume');
  assert.match(JS, /reopen starts a new session/, 'reopen is honest about being a NEW session');
  const jsCode = JS.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|\s)\/\/[^\n]*/g, '$1');
  assert.doesNotMatch(jsCode, /reconnect|setTimeout\([^,]*,\s*\d+[^)]*connect/, 'the client never silently reconnects');
  assert.match(JS, /pagehide/, 'page unload closes explicitly');
  assert.match(JS, /keepalive: !!keepalive/, 'the unload close audit is best-effort keepalive');
  assert.match(JS, /auditClose\('user_close', true\)/, 'unload records the user_close reason');
  assert.match(JS, /action: 'close'/, 'the close audit posts action=close');
});

test('nothing persists and no unsafe DOM sink exists in the client', () => {
  assert.doesNotMatch(JS, /localStorage|sessionStorage|indexedDB|document\.cookie/,
    'no browser-side storage of ticket or output');
  assert.doesNotMatch(JS, /console\.(log|debug|info|warn|error)\(/, 'nothing is logged to the console');
  const assignments = [...JS.matchAll(/\.innerHTML\s*=\s*([^;]+);/g)].map((m) => m[1].trim());
  assert.deepEqual(assignments, [], 'the client never assigns innerHTML (xterm owns its own DOM)');
  for (const sink of [/outerHTML/, /insertAdjacentHTML/, /document\.write/, /\beval\s*\(/, /new Function/]) {
    assert.doesNotMatch(JS, sink, `no unsafe sink (${sink})`);
  }
  assert.match(JS, /setStatus\(txt\) \{ if \(statusEl\) statusEl\.textContent = txt/, 'status text uses textContent');
});

test('idle + lifetime state is visible and mirror-only (the agent enforces)', () => {
  assert.match(JS, /data-idle-secs/, 'the idle limit comes from the server');
  assert.match(JS, /data-max-age-secs/, 'the lifetime cap comes from the server');
  assert.match(JS, /Idle close in /, 'the idle countdown is visible');
  assert.match(JS, /Hard close in /, 'the lifetime countdown is visible');
  assert.match(JS, /S\.lastInput = Date\.now\(\)/, 'input resets the visible idle clock');
});

/* ── 6. Capability registry + vendored assets + config. ─────────────────────────────────────── */

test("the 'terminal' capability is registered Windows-only with the 1.24.0 minimum", () => {
  assert.match(CAPS, /'terminal' => \['label' => 'Interactive terminal \(6\.4\)', 'platforms' => \['windows'\], 'min_version' => '1\.24\.0'\]/,
    'registry row matches spec §7');
  const capsTest = readN('portal/tests/capabilities_test.php');
  assert.match(capsTest, /A5f the Phase 6\.4 terminal row records its 1\.24\.0 minimum/, 'the PHP pin was updated');
});


test('config.sample.php ships the /term browser route beside the agent route', () => {
  assert.match(SAMPLE, /'term_ws_url'\s+=>\s+'wss:\/\/rt\.8westit\.com\/term',/, 'the /term route is pinned');
  const at = SAMPLE.indexOf("'term_ws_url'");
  const doc = SAMPLE.slice(Math.max(0, at - 400), at);
  assert.match(doc, /Phase 6\.4/, 'the key is documented');
  const lib = phpFunction(LIB, 'mp_term_ws_url');
  assert.match(lib, /substr\(\$agent, 0, -6\) \. '\/term'/, 'absent config derives /term from agent_ws_url');
  assert.match(lib, /empty\(\$rt\['enabled'\]\)\) return '';/, 'disabled realtime yields no WS URL');
});
