'use strict';
/**
 * Phase 6.2a — Vulnerability / USB visibility evidence surface guard (test-only).
 *
 * Statically pins the slice's safety posture per the Task 3 brief:
 *  - lib/vuln.php is a closed world: no network (curl, file_get_contents(...http...), fsockopen)
 *    and no process execution (exec/shell_exec/proc_open) anywhere in the file;
 *  - the verbatim evidence label appears, so every finding stays "evidence for review", never a
 *    pass/fail scan verdict;
 *  - the curated catalog fails closed: the verified-gate check is present in code, and every
 *    catalog entry literal in the source ships `'verified' => false` (flipping one to true is a
 *    visible, deliberate diff, never a silent default);
 *  - config.sample.php documents the `vuln` block DEFAULT-OFF;
 *  - lib/alerts.php gains no default alert rule for usb_storage_present without a deliberate,
 *    separately-reviewed move.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const readN = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');

/** Strip PHP // and /* *\/ comments (mirrors the pattern used by the 6.1a guard). */
const stripPhpComments = (src) => src.replace(/\/\/[^\n]*/g, '').replace(/\/\*[\s\S]*?\*\//g, '');

const VULN = readN('portal/lib/vuln.php');
const VULN_CODE = stripPhpComments(VULN);
const CONFIG_SAMPLE = readN('portal/config/config.sample.php');
const ALERTS = readN('portal/lib/alerts.php');

test('lib/vuln.php is a closed world: no network, no exec', () => {
  for (const forbidden of [
    /\bcurl_init\b/,
    /\bcurl_exec\b/,
    /file_get_contents\s*\(\s*['"]https?:/,
    /\bfsockopen\s*\(/,
    /\bexec\s*\(/,
    /\bshell_exec\s*\(/,
    /\bproc_open\s*\(/,
    /\bpopen\s*\(/,
    /\bpassthru\s*\(/,
    /\bsystem\s*\(/,
  ]) {
    assert.doesNotMatch(VULN_CODE, forbidden,
      `lib/vuln.php must not match ${forbidden} — this slice is a closed world (no network, no exec)`);
  }
});

test('every finding carries the fixed evidence label, verbatim', () => {
  assert.match(VULN, /function vuln_evidence_label\(\): string/,
    'vuln_evidence_label() must exist as the single source of the label string');
  assert.match(VULN, /return 'Evidence for review — not a scan result';/,
    'the evidence label string must match exactly, including the em dash');
});

test('the curated catalog fails closed: the verified gate exists and every entry ships verified => false', () => {
  assert.match(VULN_CODE,
    /verified.*!==\s*true|\(\$entry\[.verified.\]\s*\?\?\s*false\)\s*!==\s*true|\(\$catalogEntry\[.verified.\]\s*\?\?\s*false\)\s*!==\s*true/,
    'vuln_curated_findings() must gate on verified strictly !== true (fail closed)');

  const catalogFnMatch = VULN.match(/function vuln_curated_catalog\(\): array\s*\{([\s\S]*?)\n\}/);
  assert.ok(catalogFnMatch, 'vuln_curated_catalog() must exist');
  const catalogBody = catalogFnMatch[1];

  // Every catalog entry array literal must carry 'verified' => false. Count entries by their
  // 'match_names' key (one per catalog row) and confirm each one is followed by 'verified' => false
  // before the next entry (or the end of the catalog body).
  const entryStarts = [...catalogBody.matchAll(/\[\s*\n\s*'match_names'/g)].map((m) => m.index);
  assert.ok(entryStarts.length >= 1, 'the curated catalog must contain at least one entry');

  for (let i = 0; i < entryStarts.length; i++) {
    const start = entryStarts[i];
    const end = i + 1 < entryStarts.length ? entryStarts[i + 1] : catalogBody.length;
    const entrySrc = catalogBody.slice(start, end);
    assert.match(entrySrc, /'verified'\s*=>\s*false\s*,/,
      `catalog entry starting at offset ${start} must ship 'verified' => false — a flip to true must be a visible, deliberate diff`);
  }

  // Belt-and-suspenders: no catalog entry may ship 'verified' => true anywhere in the whole function.
  assert.doesNotMatch(catalogBody, /'verified'\s*=>\s*true/,
    'no curated catalog entry may ship verified => true — that is a deliberate, separately-reviewed move');
});

test('config.sample.php documents the vuln block, default off', () => {
  assert.match(CONFIG_SAMPLE, /'vuln'\s*=>\s*\[\s*\n\s*'enabled'\s*=>\s*false,\s*\n\s*\],/,
    "config.sample.php must document the 'vuln' block with 'enabled' => false");
});

test('lib/alerts.php gains no default alert rule for usb_storage_present', () => {
  assert.doesNotMatch(ALERTS, /usb_storage_present/,
    'lib/alerts.php must not contain a usb_storage_present default rule — a rule for it is a deliberate, separately-reviewed move, not a silent default');
});
