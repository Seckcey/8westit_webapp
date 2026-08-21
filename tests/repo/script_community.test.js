'use strict';

/** Dark community-script foundation guard. No route or production action is exercised here. */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');

const rel = {
  lib: 'portal/lib/script_community.php',
  pure: 'portal/tests/script_community_test.php',
  migration: 'portal/db/migrations/2026-08-21_script_community_foundation.sql',
  db: 'tools/deploy/tests/script_community_foundation_migration_db_test.php',
  doc: 'docs/SCRIPT_COMMUNITY_FOUNDATION.md',
};

function read(file) { return fs.readFileSync(path.join(REPO_ROOT, file), 'utf8').replace(/\r\n/g, '\n'); }
function stripComments(source) {
  return source.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|\s)\/\/[^\n]*/g, '$1');
}

test('every dark-foundation artifact exists and the pure proof passes', (t) => {
  for (const file of Object.values(rel)) assert.ok(fs.existsSync(path.join(REPO_ROOT, file)), `${file} must exist`);
  try {
    const out = execFileSync('php', [rel.pure], { cwd: REPO_ROOT, encoding: 'utf8' });
    assert.match(out, /(?:ALL \d+ (?:ASSERTIONS|CHECKS) PASSED|\d+ passed, 0 failed)/, out);
  } catch (error) {
    if (error && error.code === 'ENOENT' && process.env.GITHUB_ACTIONS !== 'true') {
      t.skip('php CLI is unavailable locally');
      return;
    }
    assert.fail(`community pure proof failed:\n${(error.stdout || '') + (error.stderr || '')}`);
  }
});

test('the community library is deterministic and database-free', () => {
  const code = stripComments(read(rel.lib));
  for (const forbidden of [
    /\bPDO\b/, /\bdb\s*\(/, /\btenant_(?:query|prepare|require)\s*\(/,
    /\b(?:SELECT|INSERT|UPDATE|DELETE)\s+(?:FROM|INTO|script_community)/i,
    /\b(?:curl_|file_put_contents|fopen|mail|exec|shell_exec|proc_open)\s*\(/i,
  ]) assert.doesNotMatch(code, forbidden, `dark contract library must remain pure (${forbidden})`);
  for (const surface of ['script_schedules', 'automations', 'jobs', 'is_enabled', 'script_run_on_agent',
    'schedule_save', 'automation_save', 'queue_job']) {
    assert.ok(!code.includes(surface), `dark contract library must not reach ${surface}`);
  }
  assert.match(code, /community_[^'"\n]*[0-9a-f]/i, 'the reserved opaque community-key contract must exist');
  assert.match(code, /262144/, 'shared script bodies must have an explicit byte bound');
});

test('the migration creates frozen publications and separate withdrawals without data DML', () => {
  const sql = stripComments(read(rel.migration));
  assert.doesNotMatch(sql, /^\s*(?:INSERT|UPDATE|DELETE|REPLACE|TRUNCATE)\b/im,
    'the foundation migration must not publish, withdraw, import, or backfill data');
  assert.match(sql, /CREATE TABLE(?: IF NOT EXISTS)? script_community_publications\s*\(/i);
  assert.match(sql, /CREATE TABLE(?: IF NOT EXISTS)? script_community_withdrawals\s*\(/i);
  for (const field of ['publisher_tenant_id', 'source_script_id', 'source_script_version', 'catalog_key',
    'catalog_revision', 'name', 'description', 'language', 'platform', 'risk_level', 'review_required',
    'body', 'published_by', 'published_at']) {
    assert.match(sql, new RegExp(`\\b${field}\\b`, 'i'), `publication snapshot must include ${field}`);
  }
  assert.match(sql, /UNIQUE KEY[\s\S]{0,200}\(publisher_tenant_id\s*,\s*source_script_id\s*,\s*source_script_version\)/i,
    'one exact source version must map to one immutable publication');
  assert.match(sql, /FOREIGN KEY\s*\(publisher_tenant_id\)\s*REFERENCES tenants\s*\(id\)/i,
    'publisher attribution must be tenant-backed');
  assert.match(sql, /PRIMARY KEY\s*\(publication_id\)/i, 'withdrawal must be terminal: one row per publication');
});

test('scripts provenance permits only absent, built-in, or exact community tuples', () => {
  const sql = stripComments(read(rel.migration));
  assert.match(sql, /ALTER TABLE scripts/i);
  assert.match(sql, /DROP CHECK ck_scripts_catalog_provenance/i);
  assert.match(sql, /ADD COLUMN community_publication_id\s+BIGINT UNSIGNED/i);
  assert.match(sql, /ADD COLUMN community_publisher_tenant_id\s+INT UNSIGNED/i);
  assert.match(sql,
    /FOREIGN KEY\s*\(community_publication_id\s*,\s*catalog_key\s*,\s*catalog_revision\s*,\s*community_publisher_tenant_id\)/i,
    'community provenance must point to one exact frozen publication');
  assert.match(sql, /CHAR_LENGTH\(catalog_key\)\s*=\s*42/i,
    'the CHECK must pin the exact community-key length');
  assert.match(sql, /LEFT\(catalog_key\s*,\s*10\)\s*=\s*'community_'/i,
    'the CHECK must reserve the community_ namespace');
  assert.match(sql, /SUBSTRING\(catalog_key\s*,\s*11\)\s+NOT REGEXP\s+'\[\^0-9a-f\]'/i,
    'the CHECK must require a lowercase hexadecimal community-key suffix');
  assert.match(sql, /tenant_id\s*<>\s*community_publisher_tenant_id/i,
    'a community import must belong to a different tenant than its publisher');
  assert.match(sql, /ADD CONSTRAINT ck_scripts_catalog_provenance CHECK/i,
    'the old provenance CHECK must be replaced by the combined contract');
});

test('ordinary execution surfaces never read shared publication rows', () => {
  const executionFiles = [
    'portal/lib/scripts.php',
    'portal/lib/automation.php',
    'portal/cron/script_dispatch.php',
    'portal/cron/automation_run.php',
    'portal/public/api/jobs.php',
  ];
  for (const file of executionFiles) {
    assert.doesNotMatch(read(file), /script_community_(?:publications|withdrawals)/,
      `${file} must execute only tenant-owned script copies`);
  }
});

test('approval and self-healing fail closed on forged community provenance', () => {
  const approval = stripComments(read('portal/lib/automation_approval.php'));
  const catalog = stripComments(read('portal/lib/script_catalog.php'));
  for (const field of ['community_publication_id', 'community_publisher_tenant_id']) {
    assert.match(approval, new RegExp(`\\b${field}\\b`), `approval fingerprint must bind ${field}`);
    assert.match(catalog, new RegExp(`\\b${field}\\b`), `self-healing resolver must inspect ${field}`);
  }
  assert.match(approval, /community_contract/, 'community fingerprints need a distinct contract marker');
});

test('CI runs both pure and MySQL proofs exactly once', () => {
  const ci = read('.github/workflows/ci.yml');
  for (const command of [
    'php portal/tests/script_community_test.php',
    'php tools/deploy/tests/script_community_foundation_migration_db_test.php',
  ]) {
    assert.equal(ci.split('\n').filter((line) => line.trim() === command).length, 1,
      `${command} must run exactly once`);
  }
});

test('the handoff is honest about the dark, unapplied boundary', () => {
  const doc = read(rel.doc).toLowerCase();
  for (const phrase of ['implemented in source only', 'no page', 'no data insert, update, delete, or backfill',
    'never silently delete or rewrite', 'three separate database-only',
    'they build or stream no portal bytes', 'one later portal deploy']) {
    assert.ok(doc.includes(phrase), `community foundation doc must state: ${phrase}`);
  }
  assert.ok(!/\b\d{1,3}(?:\.\d{1,3}){3}\b/.test(doc), 'the doc must contain no infrastructure address');
});
