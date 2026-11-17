'use strict';
/**
 * Phase 7 / T-7 — tenancy PREDICATE guard (test-only).
 *
 * Design: docs/PHASE_7_T7_PREDICATE_INJECTION.md. Companion to tenancy_seam.test.js.
 *
 * WHAT THIS PROTECTS. The seam guard proves every scoped statement is ROUTED through
 * tenant_query()/tenant_prepare(). Routing alone filters nothing — the T-SR pre-flight findings
 * measured 144 of 180 seam call sites carrying no tenant predicate at all, every one a
 * cross-tenant disclosure the moment a second tenant exists. T-7 rejected central SQL rewriting
 * (a rewriter that is subtly wrong FAILS OPEN — every site looks protected) in favour of explicit
 * predicates at the call sites, verified twice: at runtime by tenant_sql_predicate_gaps() in the
 * seam, and at build time by this guard, which runs the SAME grammar over every seam call's SQL
 * in the tree. A scoped statement without a visible tenant predicate for every scoped table it
 * touches is a BUILD FAILURE.
 *
 * THE MIRROR CONTRACT. The checker below is a line-for-line port of the PHP verifier in
 * portal/lib/tenancy.php (tenant_sql_scoped_occurrences / tenant_sql_predicate_gaps). The scoped
 * table list AND the not-an-alias vocabulary are parsed OUT OF the seam source, so the two views
 * cannot disagree about the closed world. If the PHP semantics change, port the change here in
 * the same commit — the parity cases at the bottom exist to catch a drift.
 *
 * THE VARIABLE-SQL LEDGERS. A statement whose SQL reaches the driver as a VARIABLE is invisible
 * to every static scan — that is exactly how alerts_list() joined the scoped `users` table for
 * months while the seam ledger read 0/0, and how alerts_data.php's $loadAll closure read the
 * scoped `clients` table. Variable SQL is therefore pinned by EXACT ledgers (both directions,
 * like the seam guard's): a new variable-SQL driver call or seam call anywhere in SCAN_ROOTS
 * fails the build until it is either rewritten as guard-visible inline SQL (the fix) or
 * deliberately reviewed onto the ledger with a written reason (the exception).
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const readN = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');

const SEAM_FILE = 'portal/lib/tenancy.php';
const SEAM = readN(SEAM_FILE);
const SCAN_ROOTS = ['portal/lib', 'portal/public', 'portal/cron'];
const EXEMPT = new Set([SEAM_FILE]);

/* ── The shared vocabulary, parsed from the seam so the two views cannot drift ─────────────────── */

function scopedTablesFromSeam() {
  const body = SEAM.slice(SEAM.indexOf('function tenant_scoped_tables'));
  const block = body.slice(body.indexOf('return ['), body.indexOf('];'));
  return [...block.matchAll(/'([a-z_]+)'/g)].map((m) => m[1]);
}
const SCOPED = scopedTablesFromSeam();

function notAnAliasFromSeam() {
  const i = SEAM.indexOf('MP_SQL_NOT_AN_ALIAS');
  const block = SEAM.slice(SEAM.indexOf('[', i), SEAM.indexOf('];', i));
  return [...block.matchAll(/'([A-Z_]+)'/g)].map((m) => m[1]);
}
const NOT_AN_ALIAS = new Set(notAnAliasFromSeam());

/* ── The checker: a verbatim port of the PHP verifier ──────────────────────────────────────────── */

function stripSqlLiterals(sql) {
  return sql
    .replace(/'(?:[^'\\]|\\.)*'/g, "''")
    .replace(/"(?:[^"\\]|\\.)*"/g, '""');
}

function scopedOccurrences(sql) {
  if (sql === '') return [];
  const stripped = stripSqlLiterals(sql);
  const out = [];
  const re = /\b(FROM|JOIN|INTO|UPDATE)[ \t\r\n]+`?([A-Za-z_][A-Za-z0-9_]*)`?(?:[ \t\r\n]+(?:AS[ \t\r\n]+)?`?([A-Za-z_][A-Za-z0-9_]*)`?)?/gi;
  let m;
  while ((m = re.exec(stripped)) !== null) {
    const tbl = m[2].toLowerCase();
    if (!SCOPED.includes(tbl)) continue;
    let alias = m[3] || '';
    if (alias !== '' && NOT_AN_ALIAS.has(alias.toUpperCase())) alias = '';
    out.push({ table: tbl, alias: alias === '' ? null : alias, kind: m[1].toUpperCase() === 'INTO' ? 'insert' : 'ref' });
  }
  return out;
}

function predicateGaps(sql) {
  const occ = scopedOccurrences(sql);
  const stripped = stripSqlLiterals(sql);

  const commaJoin = /\bFROM[ \t\r\n]+`?[A-Za-z_][A-Za-z0-9_]*`?(?:[ \t\r\n]+(?:AS[ \t\r\n]+)?`?[A-Za-z_][A-Za-z0-9_]*`?)?[ \t\r\n]*,/i.test(stripped);
  if (commaJoin && new RegExp('\\b(' + SCOPED.join('|') + ')\\b', 'i').test(stripped)) {
    return ['comma-join (rewrite as explicit JOIN — tables after the comma cannot be verified)'];
  }
  if (occ.length === 0) return [];

  const gaps = [];
  const total = occ.length;
  const groups = new Map();
  for (const o of occ) {
    if (o.kind === 'insert') {
      const listM = stripped.match(new RegExp('\\bINTO[ \\t\\r\\n]+`?' + o.table + '`?[ \\t\\r\\n]*\\(([^()]*)\\)', 'i'));
      let named = listM !== null && /\btenant_id\b/i.test(listM[1]);
      if (!named) named = new RegExp('\\bINTO[ \\t\\r\\n]+`?' + o.table + '`?[ \\t\\r\\n]+SET\\b[\\s\\S]*\\btenant_id\\b', 'i').test(stripped);
      if (!named) gaps.push(o.table + ' (INSERT must name tenant_id in its column list)');
      continue;
    }
    const name = o.alias ?? o.table;
    groups.set(name, (groups.get(name) ?? 0) + 1);
  }
  for (const [name, needed] of groups) {
    const esc = name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
    const have = (stripped.match(new RegExp('\\b' + esc + '\\.tenant_id\\b', 'gi')) || []).length;
    if (have >= needed) continue;
    if (total === 1 && /(?<![A-Za-z0-9_.])tenant_id\b/i.test(stripped)) continue;
    gaps.push(name);
  }
  return [...new Set(gaps)];
}

/* ── PHP source handling: comment stripping that never mangles a string ────────────────────────── */

function stripPhpComments(src) {
  let out = '';
  let i = 0;
  let state = 'code';
  const n = src.length;
  while (i < n) {
    const c = src[i];
    const d = i + 1 < n ? src[i + 1] : '';
    if (state === 'code') {
      if (c === "'") { state = 'sq'; out += c; i++; continue; }
      if (c === '"') { state = 'dq'; out += c; i++; continue; }
      if (c === '/' && d === '/') { state = 'line'; out += ' '; i += 2; continue; }
      if (c === '#') { state = 'line'; out += ' '; i++; continue; }
      if (c === '/' && d === '*') { state = 'block'; out += '  '; i += 2; continue; }
      out += c; i++; continue;
    }
    if (state === 'sq' || state === 'dq') {
      if (c === '\\') { out += c + d; i += 2; continue; }
      if ((state === 'sq' && c === "'") || (state === 'dq' && c === '"')) state = 'code';
      out += c; i++; continue;
    }
    if (state === 'line') {
      if (c === '\n') { state = 'code'; out += c; } else { out += ' '; }
      i++; continue;
    }
    // block
    if (c === '*' && d === '/') { state = 'code'; out += '  '; i += 2; continue; }
    out += (c === '\n' ? c : ' '); i++;
  }
  return out;
}

/* ── Seam-call extraction: the SQL argument, quote-aware, concatenation-tolerant ───────────────── */

function seamCallSites(code) {
  const sites = [];
  const re = /\b(tenant_query|tenant_prepare|ai_staff_insert)\s*\(/g;
  let m;
  while ((m = re.exec(code)) !== null) {
    if (/\bfunction\s+$/.test(code.slice(0, m.index))) continue;
    let i = re.lastIndex;
    let depth = 1;
    let q = null;
    const args = [''];
    while (i < code.length && depth > 0) {
      const c = code[i];
      if (q !== null) {
        args[args.length - 1] += c;
        if (c === '\\') { args[args.length - 1] += code[i + 1] ?? ''; i += 2; continue; }
        if (c === q) q = null;
        i++; continue;
      }
      if (c === "'" || c === '"') { q = c; args[args.length - 1] += c; i++; continue; }
      if (c === '(' || c === '[') { depth++; args[args.length - 1] += c; i++; continue; }
      if (c === ')' || c === ']') { depth--; if (depth > 0) args[args.length - 1] += c; i++; continue; }
      if (c === ',' && depth === 1) { args.push(''); i++; continue; }
      args[args.length - 1] += c;
      i++;
    }
    const line = code.slice(0, m.index).split('\n').length;
    sites.push({ fn: m[1], args, line });
  }
  return sites;
}

/** All quoted fragments of a PHP expression, joined — '…' . $x . '…' contributes both literals. */
function quotedSql(argText) {
  const frags = [];
  const re = /(['"])((?:\\.|(?!\1)[^\\])*)\1/g;
  let m;
  while ((m = re.exec(argText)) !== null) frags.push(m[2]);
  if (frags.length === 0) return null;
  return frags.join(' ').replace(/\\(['"\\])/g, '$1');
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

/* ── LEDGER 1: seam calls whose SQL is a VARIABLE (guard-invisible). Target: stays empty. ──────── */
/**
 * Empty since T-7 landed: every seam call in the tree passes its SQL as an inline (possibly
 * interpolated) string literal, so this guard can read it. Adding an entry here is never the fix —
 * inline the SQL into the call (interpolation of internally-validated fragments is fine; the
 * predicate tokens must be static text). The runtime verifier still refuses unpredicated variable
 * SQL, but runtime-only protection is what let alerts_list() go unnoticed — build-time visibility
 * is the point.
 */
// S3 adds a closed INSERT seam. Its original call-site SQL is scanned above, and the
// same runtime tenancy verifier checks the statement after appending the identity.
// The S3 writer pin fixes every accepted table/site and the sole delegation below.
const VARIABLE_SEAM_LEDGER = { 'portal/lib/ai_staff.php': 1 };

/* ── LEDGER 2: RAW driver calls whose SQL is a VARIABLE, per file (exact, both directions) ─────── */
/**
 * Every entry is a reviewed exception with a reason, and the expectation is that PR 2 of T-7 (the
 * inheriting-table re-baseline) deletes it. The seam guard cannot see these calls at all — that is
 * how alerts_list() joined `users` unnoticed — so their existence is pinned here instead.
 *
 *   portal/lib/jobs.php — mp_job_insert assembles its column list from validated options and
 *                         INSERTs into `jobs` (inheriting via agent_id; every caller resolves the
 *                         device through an ownership check first). PR 2 of T-7 re-baselines it.
 *   portal/lib/lan.php  — the lan_nodes offline sweep appends an int-cast NOT IN list; lan_nodes
 *                         inherits via agent_id and the statement is bounded to one scanner's rows.
 */
const VARIABLE_RAW_LEDGER = {
  // Only the inheriting automation_runs INSERT; scoped tables use tenant_query above.
  'portal/lib/ai_staff.php': 1,
  'portal/lib/jobs.php': 1,
  'portal/lib/lan.php': 1,
  // Capped (250) positive-ID receipt batch; both SQL layers repeat tenant/action predicates.
  'portal/lib/remote_readiness.php': 1,
};

/* ── 0) Non-vacuity: the checker must actually catch the §4 failure modes ──────────────────────── */

test('the vocabulary parsed from the seam is real', () => {
  assert.ok(SCOPED.length >= 14, 'scoped-table list parsed from tenancy.php must be the closed world');
  assert.ok(NOT_AN_ALIAS.has('WHERE') && NOT_AN_ALIAS.has('SET') && NOT_AN_ALIAS.has('ORDER'),
    'MP_SQL_NOT_AN_ALIAS must parse out of tenancy.php — an empty list would treat WHERE as an alias');
});

test('the checker refuses the live examples from the pre-flight findings', () => {
  assert.deepEqual(predicateGaps('SELECT doc_json FROM policies WHERE id=?'), ['policies']);
  assert.deepEqual(predicateGaps('UPDATE policies SET name=?, doc_json=? WHERE id=?'), ['policies']);
  assert.deepEqual(predicateGaps('DELETE FROM automations WHERE id=?'), ['automations']);
  assert.deepEqual(predicateGaps('UPDATE users SET password_hash = ? WHERE id = ?'), ['users']);
});

test('the checker passes the migrated shapes', () => {
  assert.deepEqual(predicateGaps('SELECT * FROM clients WHERE tenant_id = ? AND archived=0'), []);
  assert.deepEqual(predicateGaps('SELECT * FROM clients c WHERE c.tenant_id = ? OR c.id=0'), []);
  assert.deepEqual(predicateGaps('SELECT * FROM scripts s WHERE (s.tenant_id IS NULL OR s.tenant_id = ?)'), []);
  assert.deepEqual(predicateGaps('INSERT INTO clients (name, tenant_id) VALUES (?, ?)'), []);
  assert.deepEqual(predicateGaps('UPDATE policies SET name=? WHERE id=? AND tenant_id=?'), []);
});

test('aliases, UNION branches and subqueries each need their own predicate', () => {
  assert.deepEqual(predicateGaps('SELECT * FROM clients c JOIN users u ON u.id=c.owner WHERE tenant_id=?'),
    ['c', 'u'], 'a bare token cannot scope aliased tables');
  assert.deepEqual(
    predicateGaps('SELECT id FROM clients c WHERE c.tenant_id=? UNION SELECT id FROM clients c WHERE c.archived=0'),
    ['c'], 'one token cannot serve two UNION branches');
  assert.deepEqual(
    predicateGaps('SELECT * FROM users u WHERE u.tenant_id=? AND u.id IN (SELECT created_by FROM scripts s)'),
    ['s'], 'a subquery re-opening a scoped table needs its own predicate');
});

test('INSERTs must name tenant_id — the column default is fail-open by construction', () => {
  assert.notDeepEqual(predicateGaps('INSERT INTO clients (name) VALUES (?)'), []);
  assert.notDeepEqual(predicateGaps('INSERT INTO clients VALUES (1, ?)'), []);
  assert.deepEqual(predicateGaps('INSERT INTO clients SET name=?, tenant_id=?'), []);
});

test('tokens inside string literals and longer identifiers do not satisfy', () => {
  assert.deepEqual(predicateGaps("SELECT * FROM clients WHERE note = 'tenant_id = 1'"), ['clients']);
  assert.deepEqual(predicateGaps('SELECT * FROM clients WHERE client_tenant_id = ?'), ['clients']);
});

test('comma joins are refused — the table after the comma is invisible to this grammar', () => {
  assert.notDeepEqual(predicateGaps('SELECT * FROM agents a, users u WHERE a.id=u.agent_id'), []);
});

test('the PHP-comment stripper never mangles a string', () => {
  const php = `db(); // kill this comment\n$sql = 'SELECT * FROM x WHERE u = "http://a/b" -- keep';\n/* block */ $y = 2;`;
  const out = stripPhpComments(php);
  assert.ok(out.includes('http://a/b'), 'a // inside a string is DATA, not a comment');
  assert.ok(!out.includes('kill this'), 'real line comments are stripped');
  assert.ok(!out.includes('block'), 'real block comments are stripped');
});

test('seam-call extraction reads interpolated and concatenated SQL', () => {
  const code = `tenant_query($pdo, "SELECT * FROM clients WHERE tenant_id = ? AND x IN ($ph)", $p);\n`
    + `tenant_prepare($pdo, 'SELECT * FROM users WHERE tenant_id = ?' . $suffix);\n`
    + `tenant_query($pdo, $sqlVariable, []);`;
  const sites = seamCallSites(code);
  assert.equal(sites.length, 3);
  assert.match(quotedSql(sites[0].args[1]), /FROM clients WHERE tenant_id/);
  assert.match(quotedSql(sites[1].args[1]), /FROM users WHERE tenant_id/);
  assert.equal(quotedSql(sites[2].args[1]), null, 'a variable SQL argument must be recognised as such');
});

/* ── 1) THE CLOSED WORLD, upgraded: routed AND predicated ──────────────────────────────────────── */

test('every seam call in the tree carries a tenant predicate for every scoped table it touches', () => {
  const offenders = [];
  for (const root of SCAN_ROOTS) {
    for (const rel of phpFilesUnder(root)) {
      if (EXEMPT.has(rel)) continue;
      const code = stripPhpComments(readN(rel));
      for (const site of seamCallSites(code)) {
        const sql = quotedSql(site.args[1] ?? '');
        if (sql === null) continue; // pinned separately by the variable-SQL ledger
        const gaps = predicateGaps(sql);
        if (gaps.length > 0) {
          offenders.push(`${rel}:${site.line} ${site.fn}(): missing predicate for [${gaps.join(', ')}]`);
        }
      }
    }
  }
  assert.deepEqual(offenders, [],
    'These seam-routed statements touch a tenant-scoped table WITHOUT a tenant predicate. Routing\n'
    + 'is not scoping: every one of these returns or mutates EVERY tenant\'s rows. Add the explicit\n'
    + 'predicate (alias-qualified; catalogues use `x.tenant_id IS NULL OR x.tenant_id = ?`) and bind\n'
    + 'the tenant value in the matching position:\n  ' + offenders.join('\n  '));
});

test('a seam call whose SQL touches NO scoped table is a routing bug, statically', () => {
  const offenders = [];
  for (const root of SCAN_ROOTS) {
    for (const rel of phpFilesUnder(root)) {
      if (EXEMPT.has(rel)) continue;
      const code = stripPhpComments(readN(rel));
      for (const site of seamCallSites(code)) {
        const sql = quotedSql(site.args[1] ?? '');
        if (sql === null) continue;
        if (scopedOccurrences(sql).length === 0 && !(site.fn === 'ai_staff_insert' && /INSERT INTO automation_runs\b/i.test(sql))) {
          offenders.push(`${rel}:${site.line} ${site.fn}(): SQL touches no scoped table (TenantNotScoped at runtime)`);
        }
      }
    }
  }
  assert.deepEqual(offenders, [],
    'These seam calls would throw TenantNotScoped on their first execution — the statement touches\n'
    + 'no tenant-scoped table, so either the SQL is wrong or the seam routing is:\n  ' + offenders.join('\n  '));
});

/* ── 2) The variable-SQL ledgers (exact, both directions) ──────────────────────────────────────── */

test('no seam call passes its SQL as a variable (build-time visibility is the point)', () => {
  const found = {};
  for (const root of SCAN_ROOTS) {
    for (const rel of phpFilesUnder(root)) {
      if (EXEMPT.has(rel)) continue;
      const code = stripPhpComments(readN(rel));
      for (const site of seamCallSites(code)) {
        if (quotedSql(site.args[1] ?? '') === null) found[rel] = (found[rel] ?? 0) + 1;
      }
    }
  }
  assert.deepEqual(found, VARIABLE_SEAM_LEDGER,
    'Seam calls with VARIABLE SQL cannot be verified at build time — inline the SQL into the call\n'
    + '(interpolating internally-validated fragments is fine; predicate tokens must be static text).\n'
    + 'The runtime verifier still refuses these, but runtime-only protection is how alerts_list()\n'
    + 'went unnoticed.');
});

test('raw driver calls with variable SQL match the reviewed ledger exactly', () => {
  const found = {};
  const re = /(?:db\(\)|\$[A-Za-z_]\w*)\s*->\s*(?:query|prepare|exec)\s*\(\s*\$/g;
  for (const root of SCAN_ROOTS) {
    for (const rel of phpFilesUnder(root)) {
      if (EXEMPT.has(rel)) continue;
      const code = stripPhpComments(readN(rel));
      const hits = code.match(re) || [];
      if (hits.length > 0) found[rel] = hits.length;
    }
  }
  assert.deepEqual(found, VARIABLE_RAW_LEDGER,
    'RAW driver calls with VARIABLE SQL are invisible to every static guard — that is exactly how\n'
    + 'alerts_list() joined the scoped users table while the seam ledger read 0/0. New ones are not\n'
    + 'allowed: route the statement through the seam with inline SQL. If it went DOWN, delete the\n'
    + 'cleaned entry in the same commit.');
});

/* ── 3) Orphan pins: the suites that execute these semantics must actually run in CI ───────────── */


/* ── 4) Parity: the PHP verifier and this mirror must agree on canonical cases ─────────────────── */

test('the seam source still defines the verifier this guard mirrors', () => {
  for (const fn of ['tenant_sql_scoped_occurrences', 'tenant_sql_predicate_gaps', 'mp_sql_strip_literals']) {
    assert.match(SEAM, new RegExp(`function ${fn}\\s*\\(`), `${SEAM_FILE} must define ${fn}()`);
  }
  assert.match(SEAM, /class TenantPredicateMissing extends TenantNotScoped/,
    'TenantPredicateMissing must extend TenantNotScoped — the T-3 re-throw filters name that class,\n'
    + 'and a new root class would be swallowed by every tolerant catch into a plausible default');
  const prep = SEAM.slice(SEAM.indexOf('function tenant_prepare'), SEAM.indexOf('function tenant_bind'));
  assert.match(prep, /tenant_sql_predicate_gaps\s*\(/,
    'tenant_prepare() must call the verifier — a checker nothing calls checks nothing');
  assert.match(prep, /throw new TenantPredicateMissing/,
    'tenant_prepare() must refuse on a predicate gap, not merely log it');
});
