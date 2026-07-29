'use strict';

/**
 * PHASE 6 BUILD 6.0b — CATALOG SIGNAL SOURCES GUARD (test-only).
 *
 * Runs in CI via the existing `node --test "tests/repo/*.test.js"` job. Build 6.0a shipped the
 * MP-ALERT: marker loop (scheduled script prints a marker -> alert opens -> 8.1 carries it to
 * Safeharbor; a clean run resolves and the ticket closes) with ONE signal source (diag_pending_reboot).
 * Build 6.0b extends the SAME marker convention to two more ready-made diagnostics, with honest,
 * documented, fixed v1 thresholds (per-schedule thresholds stay a later slice):
 *
 *   - diag_disk_space       — fires when any FIXED volume over 10 GB total has under 10% free
 *   - diag_eventlog_errors  — fires on any Critical event, or 25+ Error/Critical events in 24h
 *
 * This guard proves, without a database, an agent, or production:
 *   1. both templates print exactly ONE marker line, following the pending-reboot pattern
 *      (human-readable line preserved, marker adjacent, report content unchanged);
 *   2. the thresholds are exactly the documented ones (no silent loosening/tightening);
 *   3. the UI-facing descriptions document the signal behavior honestly (500-char cap enforced by
 *      the catalog's own PHP validation);
 *   4. the 6.0a signal source is untouched and the build doc exists.
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const { REPO_ROOT } = require('./_helpers');

function readN(rel) { return fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n'); }

const CATALOG = readN('portal/lib/script_catalog.php');

function entry(key) {
  const m = CATALOG.match(new RegExp(`'key' => '${key}'[\\s\\S]*?PS,`));
  assert.ok(m, `catalog entry '${key}' must exist`);
  return {
    full: m[0],
    body: m[0].split("'body' =>")[1] || '',
    desc: (m[0].match(/'description' => '((?:[^'\\]|\\.)*)'/) || [])[1] || '',
  };
}

test('disk space: exactly one marker, fired only for fixed >10GB volumes under 10% free', () => {
  const e = entry('diag_disk_space');
  assert.equal((e.body.match(/MP-ALERT:/g) || []).length, 1, 'exactly one marker line in the body');
  assert.match(e.body, /"MP-ALERT: Low disk space — \$\(\$low -join '; '\)"/,
    'the marker message follows the pending-reboot pattern');
  assert.match(e.body, /DriveType -eq 'Fixed'/, 'only fixed volumes can fire (USB/removable never page)');
  assert.match(e.body, /\$_\.Size -gt 10GB/, 'tiny partitions (recovery/EFI) never fire');
  assert.match(e.body, /\$pct -lt 10/, 'the threshold is under 10% free, as documented');
  assert.match(e.body, /"LOW DISK SPACE: /, 'the human-readable finding line is adjacent to the marker');
  assert.match(e.body, /=== Largest top-level folders on C:\\ ===/, 'the original report content is preserved');
  assert.match(e.body, /=== Known space hogs ===/, 'the space-hogs section is preserved');
  assert.match(e.desc, /under 10% free/, 'the description documents the 10% threshold');
  assert.match(e.desc, /MP-ALERT:/, 'the description documents the signal behavior');
});

test('event log: exactly one marker, fired on any Critical or 25+ Error/Critical in 24h', () => {
  const e = entry('diag_eventlog_errors');
  assert.equal((e.body.match(/MP-ALERT:/g) || []).length, 1, 'exactly one marker line in the body');
  assert.match(e.body, /"MP-ALERT: Event log errors — \$crit Critical, \$\(\$ev\.Count\) total in 24h \(top source: \$top\)"/,
    'the marker message carries the critical count, total, and top source');
  assert.match(e.body, /\$crit -ge 1 -or \$ev\.Count -ge 25/,
    'the threshold is any Critical OR 25+ total — ordinary background errors must never page');
  assert.match(e.body, /"SIGNAL THRESHOLD REACHED: /, 'the human-readable finding line is adjacent to the marker');
  assert.match(e.body, /=== By source ===/, 'the original by-source section is preserved');
  assert.match(e.body, /=== 10 most recent ===/, 'the recent-events section is preserved');
  assert.match(e.body, /if \(-not \$ev\) \{ "No Error\/Critical events/, 'a clean 24h stays silent (no marker)');
  assert.match(e.desc, /any Critical event, or 25\+/, 'the description documents the threshold honestly');
  assert.match(e.desc, /MP-ALERT:/, 'the description documents the signal behavior');
});

test('the 6.0a signal source is untouched and the build doc exists', () => {
  const reboot = entry('diag_pending_reboot');
  assert.match(reboot.body, /"MP-ALERT: Reboot pending — \$\(\$reasons -join '; '\)"/,
    'the pending-reboot marker must be unchanged');
  assert.equal((CATALOG.match(/MP-ALERT:/g) || []).length, 6,
    'exactly three entries carry the marker (one body line + one description mention each) — no silent sprawl');
  assert.ok(fs.existsSync(path.join(REPO_ROOT, 'docs/PHASE_6_0B_CATALOG_SIGNAL_SOURCES.md')),
    'the 6.0b build doc must exist');
});
