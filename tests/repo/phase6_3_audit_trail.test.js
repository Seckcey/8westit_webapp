'use strict';
/**
 * Phase 6.3 slice — audit-trail review guard.
 *
 * Runs the hermetic filter/normalize suite (portal/tests/audit_trail_test.php — pure, DB-FREE) in
 * CI, and statically pins the slice's safety posture: the lib is pure and fail-closed, both pages
 * are ADMIN-ONLY and READ-ONLY (review changes nothing — no delete, no redaction, no retention
 * control), the SQL filters are bound (never concatenated values), the export is fputcsv-only with
 * no-store and the honest-empty comment row, and the honest-ambiguity language survives.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { REPO_ROOT, screens } = require('./_helpers');

const IN_CI = process.env.GITHUB_ACTIONS === 'true';
const readN = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');

const LIB = readN('portal/lib/audit_trail.php');
const PAGE = readN('portal/public/audit_trail.php');
const EXPORT = readN('portal/public/audit_export.php');
const RENDER = readN('portal/lib/render.php');

test('the hermetic audit-trail suite passes', (t) => {
  let stdout;
  try {
    stdout = execFileSync('php', ['portal/tests/audit_trail_test.php'], { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') {
      if (IN_CI) assert.fail('php is unavailable in CI — the audit-trail test must not skip');
      t.skip('php CLI not available locally');
      return;
    }
    assert.fail(`PHP audit-trail test failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.match(stdout, /PHASE 6\.3 AUDIT TRAIL TESTS PASSED/, stdout);
});

test('lib/audit_trail.php is pure and fail-closed, and both pages fold through it', () => {
  assert.ok(!/\bdb\(\)|\bcfg\(\)|require(_once)? /.test(LIB.replace(/\/\*[\s\S]*?\*\//g, '')),
    'the audit lib must stay pure so the hermetic suite proves it');
  assert.ok(LIB.includes('function mp_audit_filters(array $q): array'), 'the filter contract must exist');
  assert.ok(LIB.includes('function mp_audit_normalize(array $rows, array $usersById, array $agentsById, array $staffById = []): array'),
    'the normalize contract must exist');
  assert.match(LIB, /FAIL-CLOSED FILTERS/, 'the fail-closed filter rule must stay documented');
  for (const src of [PAGE, EXPORT]) {
    assert.match(src, /mp_audit_filters\(\$_GET\)/, 'pages must sanitize via the pure lib, never ad hoc');
    assert.match(src, /mp_audit_normalize\(/, 'pages must label via the pure lib');
  }
});

test('both surfaces are ADMIN-ONLY (they expose usernames and source IPs)', () => {
  for (const [name, src] of [['audit_trail.php', PAGE], ['audit_export.php', EXPORT]]) {
    assert.match(src, /require_admin\(\)/, `${name} must be admin-only`);
    assert.match(src, /enforce_https\(\)/, `${name} must enforce https`);
  }
  const trail = screens().byFile['audit_trail.php'];
  assert.deepEqual([trail.place, trail.offered], ['admin', ['house', 'admin']], 'the admin nav must link the page, for administrators only');
});

test('REVIEW CHANGES NOTHING: no write, delete, redaction, or retention surface', () => {
  for (const [name, src] of [['audit_trail.php', PAGE], ['audit_export.php', EXPORT], ['lib/audit_trail.php', LIB]]) {
    for (const forbidden of [
      /REQUEST_METHOD[^\n]*POST/, /csrf_check\(/,
      /INSERT\s+INTO/i, /UPDATE\s+[a-z_]+\s+SET/i, /DELETE\s+FROM/i, /REPLACE\s+INTO/i, /TRUNCATE/i,
      /mp_job_insert\(/, /mp_job_dispatch_rt\(/, /rt_dispatch/, /audit\(\$/,
    ]) {
      assert.doesNotMatch(src, forbidden, `${name} must not match ${forbidden} — review only`);
    }
  }
  // The page's only form is a GET filter form — a POST form would be a write affordance.
  assert.ok(!/<form(?![^>]*method="get")/i.test(PAGE), 'any form must be an explicit GET filter form');
});

test('SQL filters are BOUND parameters; values never enter the SQL text', () => {
  for (const src of [PAGE, EXPORT]) {
    assert.match(src, /AND action = \?/, 'action must be a bound placeholder');
    assert.match(src, /AND user_id = \?/, 'user_id must be a bound placeholder');
    assert.match(src, /AND agent_id = \?/, 'agent_id must be a bound placeholder');
    assert.ok(!/\$where\s*\.=\s*[^?]*\$f\[/.test(src), 'a filter VALUE must never be concatenated into SQL text');
    assert.match(src, /LIMIT " \. MP_AUDIT_(PAGE|EXPORT)_LIMIT/, 'the row cap must be the lib constant, not an input');
  }
});

test('the page number never reaches the SQL text: the offset is worked out from the page limit', () => {
  assert.match(LIB, /function mp_audit_page\(array \$q\): int/);
  assert.match(LIB, /return preg_match\('\/\^\[1-9\]\[0-9\]\{0,5\}\$\/D', \$p\) === 1 \? \(int\)\$p : 1;/, 'a plain positive whole number, or page 1');
  assert.match(LIB, /\$offset\s+= \(\$page - 1\) \* \$perPage;/);
  assert.ok(PAGE.includes('$window = mp_audit_page_window(mp_audit_page($_GET), $total);'), 'held inside what exists');
  assert.ok(PAGE.includes('LIMIT " . MP_AUDIT_PAGE_LIMIT . " OFFSET " . (int)$window[\'offset\']'), 'an integer the page computed');
  assert.doesNotMatch(PAGE, /\$_GET\[/, 'the page reads the address only through the pure lib');
  assert.doesNotMatch(PAGE, /\$_(POST|REQUEST|COOKIE)\b/);
  assert.doesNotMatch(EXPORT, /OFFSET|mp_audit_page/, 'the export has no pages');
  // the count is still said, with the range when there is more than one page
  assert.ok(PAGE.includes("Showing <?= $first === 1 && $last === $total ? number_format($shown) : number_format($first) . ' to ' . number_format($last) ?> of <?= number_format($total) ?> matching event"));
});

test('plain words never replace what is stored: the code, detail, UTC time and IP stay in every row and in the CSV', () => {
  assert.match(LIB, /const MP_AUDIT_ACTION_LABELS = \[/);
  assert.ok(LIB.includes('return $label !== \'\' ? $label : $code;'), 'a code with no words is shown as the code');
  assert.ok(PAGE.includes('<div><?= e(mp_audit_action_label($ev[\'action\'], $ev[\'detail\'])) ?></div>'));
  for (const kept of [
    '<dt>Recorded as</dt><dd><code><?= e($ev[\'action\']) ?></code></dd>',
    '<dt>Recorded detail</dt><dd><?= e($ev[\'detail\'] !== \'\' ? $ev[\'detail\'] : \'None\') ?></dd>',
    '<dt>IP address</dt><dd><?= e($ev[\'ip\'] !== \'\' ? $ev[\'ip\'] : \'None\') ?></dd>',
  ]) assert.ok(PAGE.includes(kept), kept);
  // the CSV is the stored values, exactly as before
  assert.ok(EXPORT.includes("mp_csv_export_row($out, ['when_utc', 'user', 'computer', 'action', 'detail', 'ip']);"));
  assert.ok(EXPORT.includes("mp_csv_export_row($out, [$ev['ts'], $ev['user'], $ev['agent'], $ev['action'], $ev['detail'], $ev['ip']]);"));
  assert.doesNotMatch(EXPORT, /mp_audit_action_label|mp_audit_when|full_name/);
  // every value on the page goes through e(); nothing is echoed raw
  for (const echo of PAGE.match(/<\?=[\s\S]*?\?>/g) || []) {
    assert.match(echo, /^<\?= (e\(|\(int\)|\$d === \$f\['days'\] \?|\$f\['(user_id|agent_id|action)'\] === |\$first === 1|number_format\(|\$total === 1 \?|\$window\['newer'\] > 1 \?)/, echo);
  }
});

test('the export is fputcsv-only, no-store, and honest-empty', () => {
  assert.match(EXPORT, /Content-Disposition: attachment/, 'the export must download, not render');
  assert.match(EXPORT, /Cache-Control: no-store/, 'an audit export must never come from a shared cache');
  assert.ok(!/\becho\b|\bprint\b/.test(EXPORT.replace(/\/\*[\s\S]*?\*\//g, '')), 'output must be fputcsv-only');
  assert.match(EXPORT, /an empty export proves nothing/i, 'the honest-empty comment row must survive');
  assert.match(EXPORT, /row cap reached/i, 'the truncation honesty row must survive');
});

test('honest-ambiguity language survives on the page', () => {
  assert.match(PAGE, /cannot tell/i, 'the empty-state ambiguity must be stated');
  assert.match(PAGE, /never proof\s+that nothing occurred/i, 'an empty list must never read as "nothing happened"');
  assert.match(PAGE, /changes nothing/i, 'the review-only promise must be stated');
  assert.match(PAGE, /Showing .* of .* matching/s, 'the shown-vs-total honesty count must exist');
});
