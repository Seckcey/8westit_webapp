'use strict';
/**
 * Phase 6.2a/6.2b — Vulnerability / USB visibility evidence surface guard (test-only).
 *
 * Statically pins the slice's safety posture per the Task 3 and Task 5 briefs:
 *  - lib/vuln.php is a closed world: no network (curl, file_get_contents(...http...), fsockopen)
 *    and no process execution (exec/shell_exec/proc_open) anywhere in the file;
 *  - the verbatim evidence label appears, so every finding stays "evidence for review", never a
 *    pass/fail scan verdict;
 *  - the curated catalog fails closed: the verified-gate check is present in code, and every
 *    catalog entry literal in the source ships `'verified' => false` (flipping one to true is a
 *    visible, deliberate diff, never a silent default);
 *  - config.sample.php documents the `vuln` block DEFAULT-OFF;
 *  - agent/EightWestAgent/UsbStorage.cs (Phase 6.2b) is sensing-only: no process control, no
 *    firewall/registry API, no write-mode file APIs — mirrors the 6.1b RwCanary/AvPosture doctrine;
 *  - lib/alerts.php gains the usb_storage_present metric label but NO default alert rule without a
 *    deliberate, separately-reviewed move.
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
const USB_STORAGE = readN('agent/EightWestAgent/UsbStorage.cs');
const USB_STORAGE_CODE = stripPhpComments(USB_STORAGE);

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

test('agent/EightWestAgent/UsbStorage.cs is sensing-only: no process control, no firewall/registry API, no write-mode file APIs', () => {
  // SENSING ONLY (mirrors the 6.1b RwCanary/AvPosture doctrine): no process control, no firewall
  // API, no registry, no write-mode file APIs. Pinned on CODE (comments narrate the doctrine).
  for (const forbidden of [/Process\.Start/, /\bKill\(/, /INetFw/, /netsh/i, /Registry/, /advapi/i]) {
    assert.doesNotMatch(USB_STORAGE_CODE, forbidden,
      `UsbStorage.cs code must not match ${forbidden} — SENSING ONLY`);
  }
  // No write-mode file APIs — this module only enumerates/reads device info, it never writes.
  for (const forbidden of [/\bFileStream\b/, /\bStreamWriter\b/, /File\.Write/, /File\.Create/,
    /File\.Delete/, /File\.AppendAllText/, /File\.WriteAllText/, /File\.WriteAllBytes/]) {
    assert.doesNotMatch(USB_STORAGE_CODE, forbidden,
      `UsbStorage.cs code must not match ${forbidden} — sensing-only, no write-mode file APIs`);
  }
});

test('lib/alerts.php gains a metric label for usb_storage_present but NO default alert rule (6.2b)', () => {
  assert.match(ALERTS, /'usb_storage_present'\s*=>\s*'USB storage devices'/,
    'lib/alerts.php must carry the usb_storage_present metric label — same treatment as every other sensed metric');
  const thrFnMatch = ALERTS.match(/function alert_default_thresholds\(\): array\s*\{([\s\S]*?)\n\}/);
  assert.ok(thrFnMatch, 'alert_default_thresholds() must exist');
  assert.doesNotMatch(thrFnMatch[1], /usb_storage_present/,
    'alert_default_thresholds() must not contain a usb_storage_present default rule — a rule for it is a deliberate, separately-reviewed move, not a silent default');
});

/**
 * INCIDENT GUARD (2026-08-06). `lib/vuln.php` shipped `cfg()['vuln']['enabled'] ?? false`. Milepost's
 * cfg() is `cfg(string $key, $default = null)` — a FLAT top-level lookup that REQUIRES a key — so the
 * zero-argument call threw ArgumentCountError. `??` cannot rescue it: the error is raised evaluating
 * the call, before the coalesce runs. That is a fatal 500 on every device page that renders the
 * section, and it reached production because the hermetic suite shimmed `function cfg(): array` with
 * NO parameters — a shim laxer than the real function, which tests nothing.
 *
 * Two rules, pinned here so neither half can regress:
 *   1. no PHP source under portal/ may call cfg() with zero arguments;
 *   2. any cfg() shim in portal/tests/ must declare at least one parameter.
 */
/**
 * ORPHAN GUARD (2026-08-06). portal/tests/vuln_test.php shipped with the 6.2 slice but was listed in
 * neither ci.yml nor any repo guard's execFileSync — so its checks (including the fail-closed catalog
 * and the cfg()-arity render gate) never ran in CI. A suite nothing executes protects nothing, and
 * the gap is invisible: the file exists, passes locally, and looks covered.
 */
test('portal/tests/vuln_test.php is actually executed by CI (not an orphan suite)', () => {
  const ci = readN('.github/workflows/ci.yml');
  assert.match(ci, /php\s+portal\/tests\/vuln_test\.php/,
    'ci.yml must run portal/tests/vuln_test.php — a suite CI never invokes cannot fail, so it guards nothing');
});

test('cfg() is never called with zero arguments, and test shims mirror its real arity', () => {
  const phpFiles = [];
  const walk = (dir) => {
    for (const entry of fs.readdirSync(path.join(REPO_ROOT, dir), { withFileTypes: true })) {
      const rel = `${dir}/${entry.name}`;
      if (entry.isDirectory()) walk(rel);
      else if (entry.name.endsWith('.php')) phpFiles.push(rel);
    }
  };
  walk('portal');
  assert.ok(phpFiles.length > 50, `coverage self-test: expected to scan many PHP files, scanned ${phpFiles.length}`);

  const offenders = [];
  const laxShims = [];
  for (const rel of phpFiles) {
    const src = stripPhpComments(readN(rel));
    // A call, not a declaration: cfg() not preceded by "function ".
    for (const m of src.matchAll(/(function\s+)?\bcfg\s*\(\s*\)/g)) {
      if (!m[1]) offenders.push(`${rel} (cfg() with no argument)`);
    }
    if (rel.startsWith('portal/tests/')) {
      for (const m of src.matchAll(/function\s+cfg\s*\(([^)]*)\)/g)) {
        if (m[1].trim() === '') laxShims.push(`${rel} (cfg shim declares no parameter)`);
      }
    }
  }
  assert.deepEqual(offenders, [],
    'cfg() requires a key — a zero-argument call is a fatal ArgumentCountError that ?? cannot rescue');
  assert.deepEqual(laxShims, [],
    'a cfg() test shim must mirror bootstrap.php arity (at least one parameter), or it hides real fatals');
});
