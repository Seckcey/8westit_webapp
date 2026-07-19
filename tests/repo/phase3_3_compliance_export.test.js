'use strict';
/**
 * Phase 3.3 slice — patch-compliance CSV export guard.
 *
 * Pins the export's posture: standard session auth contract, read-only, aggregates only (it may
 * consume ONLY patch_compliance_report() — never device rows, KB lists, or payload columns),
 * fputcsv-only emission (hostile client/site names can never break row structure), an attachment
 * disposition with no-store, and the honest-empty comment row.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const readN = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const stripPhp = (s) => s.replace(/\/\*[\s\S]*?\*\//g, '').replace(/\/\/[^\n]*/g, '');

const RAW = readN('portal/public/patches_export.php');
const SRC = stripPhp(RAW);
const PAGE = readN('portal/public/patches.php');
const DOC = readN('docs/contracts/CONTROL_PLANE_API_V1.md');

test('the export follows the session auth contract and is read-only aggregates', () => {
  assert.match(SRC, /if \(!current_user\(\)\) json_err\('Unauthorized', 401\)/, 'session-JSON 401 contract');
  assert.ok(!/csrf_check\(/.test(SRC), 'a read endpoint needs no CSRF');
  assert.match(SRC, /patch_compliance_report\(\)/, 'the ONLY data source is the aggregate report');
  for (const forbidden of [/INSERT\s+INTO/i, /UPDATE\s+[a-z_]+\s+SET/i, /DELETE\s+FROM/i,
                           /->query\(/, /->prepare\(/, /hostname/i, /kb_list/i, /payload/i]) {
    assert.doesNotMatch(SRC, forbidden, `the export must not ${forbidden} — aggregates via the report helper only`);
  }
});

test('emission is fputcsv-only with a safe download disposition', () => {
  assert.match(SRC, /header\('Content-Type: text\/csv; charset=utf-8'\)/, 'CSV content type');
  assert.match(SRC, /Content-Disposition: attachment/, 'attachment disposition');
  assert.match(SRC, /Cache-Control: no-store/, 'no-store (the report is operational data)');
  const bodyAfterHeaders = SRC.slice(SRC.indexOf('php://output'));
  assert.ok(!/\becho\b|\bprint\b|implode\(','/.test(bodyAfterHeaders), 'rows must be emitted by fputcsv only — never hand-joined');
  assert.match(SRC, /no data: no devices enrolled/, 'the honest-empty comment row must exist');
});

test('the Updates page links the export and the contract inventories it', () => {
  assert.match(PAGE, /href="patches_export\.php"/, 'the Updates page must link the export');
  assert.match(DOC, /\| `patches_export\.php` \| session-json-read \|/, 'the API contract must inventory the endpoint');
});
