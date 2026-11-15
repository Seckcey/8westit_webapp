'use strict';
// security.php audits every refused POST ("security_action_denied", reason=csrf) just before it calls
// csrf_check(), with its own copy of csrf_check()'s refusal (security.php cannot ask csrf_check() first:
// that one exits). This pins the two together so they cannot drift apart: the copy reads the same two
// values, tests the same condition, and runs it over the same cases (a token that is not one string, a
// session that was never issued a token, an empty or wrong token), so every POST that csrf_check()
// refuses is audited first, and none that it lets through is.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');

const ROOT = path.resolve(__dirname, '..', '..');
const read = (p) => fs.readFileSync(path.join(ROOT, p), 'utf8').replace(/\r\n/g, '\n');
const AUTH = read('portal/lib/auth.php');
const PAGE = read('portal/public/security.php');

/** csrf_check()'s body, from its opening brace to the closing brace at the start of a line. */
function csrfCheckBody() {
  const start = AUTH.indexOf('function csrf_check(): void\n{');
  assert.ok(start >= 0, 'auth.php defines csrf_check(): void');
  const end = AUTH.indexOf('\n}\n', start);
  return AUTH.slice(start, end);
}

/** security.php's POST block: from `if ($method === 'POST') {` with the session start to its csrf_check(). */
function pagePostBlock() {
  const start = PAGE.indexOf("if ($method === 'POST') {\n    // Refuse forged POSTs");
  assert.ok(start >= 0, 'security.php has its POST refusal block');
  const end = PAGE.indexOf('csrf_check();', start);
  assert.ok(end > start, 'the block ends in csrf_check()');
  return PAGE.slice(start, end + 'csrf_check();'.length);
}

/** The condition of the first `if (...)` at or after `from`, by matching parentheses. */
function ifCondition(src, from = 0) {
  const at = src.indexOf('if (', from);
  assert.ok(at >= 0, 'an if condition');
  let depth = 0;
  for (let i = at + 3; i < src.length; i++) {
    if (src[i] === '(') depth++;
    else if (src[i] === ')' && --depth === 0) return src.slice(at + 4, i);
  }
  throw new Error('unbalanced if condition');
}

const AUTH_BODY = csrfCheckBody();
const PAGE_BLOCK = pagePostBlock();
const AUTH_COND = ifCondition(AUTH_BODY);
const PAGE_COND = ifCondition(PAGE_BLOCK, PAGE_BLOCK.indexOf('$issuedCsrf = '));

test('both read the same two values, after the session is started', () => {
  assert.match(AUTH_BODY, /session_start_secure\(\);\n\s+\$sent = \$_POST\['csrf'\] \?\? '';\n\s+\$expected = \$_SESSION\['csrf'\] \?\? '';/);
  assert.match(PAGE_BLOCK, /session_start_secure\(\);\n\s+\$sentCsrf = \$_POST\['csrf'\] \?\? '';\n\s+\$issuedCsrf = \$_SESSION\['csrf'\] \?\? '';/);
});

test("security.php's audit condition is csrf_check()'s refusal, word for word", () => {
  const renamed = PAGE_COND.replace(/\$sentCsrf\b/g, '$sent').replace(/\$issuedCsrf\b/g, '$expected');
  assert.equal(renamed, AUTH_COND);
  // the refusal includes a session that was never issued a token ('' equals '')
  assert.match(AUTH_COND, /\$expected === ''/);
});

test('the audit row is reason=csrf, written inside that condition and before csrf_check()', () => {
  const afterCond = PAGE_BLOCK.slice(PAGE_BLOCK.indexOf(PAGE_COND) + PAGE_COND.length);
  assert.match(afterCond, /^\) \{\n\s+mp_security_page_audit\(\$tenantId, \$uid, 'security_action_denied', 'reason=csrf'\);\n\s+\}\n\s+csrf_check\(\);$/);
});

test('run over the same cases, the audit fires exactly when csrf_check() refuses', () => {
  const php = `
    function refuse_auth($sent, $expected): bool { return ${AUTH_COND}; }
    function audit_page($sentCsrf, $issuedCsrf): bool { return ${PAGE_COND}; }
    $missing = new stdClass();
    $values = ['missing' => $missing, 'empty' => '', 'token' => 'tok-1', 'other' => 'tok-2', 'array' => ['tok-1'], 'number' => 1];
    $out = [];
    foreach ($values as $sk => $sent) foreach ($values as $ek => $expected) {
        $post = $sent === $missing ? [] : ['csrf' => $sent];
        $session = $expected === $missing ? [] : ['csrf' => $expected];
        $s = $post['csrf'] ?? ''; $e = $session['csrf'] ?? '';
        $out["$sk/$ek"] = [refuse_auth($s, $e), audit_page($s, $e)];
    }
    echo json_encode($out);`;
  const cases = JSON.parse(execFileSync(process.env.MP_PHP_BINARY || 'php', ['-r', php], { encoding: 'utf8' }));
  for (const [name, [refused, audited]] of Object.entries(cases)) assert.equal(audited, refused, name);
  // the cases that matter most, spelled out
  assert.deepEqual(cases['missing/missing'], [true, true], 'a fresh session and no token: refused and audited');
  assert.deepEqual(cases['empty/empty'], [true, true], 'an empty token into a session never issued one: refused and audited');
  assert.deepEqual(cases['empty/token'], [true, true]);
  assert.deepEqual(cases['other/token'], [true, true]);
  assert.deepEqual(cases['array/token'], [true, true], 'csrf[]=x: refused and audited, never a 500');
  assert.deepEqual(cases['token/missing'], [true, true]);
  assert.deepEqual(cases['token/token'], [false, false], 'the right token: let through, not audited');
});
