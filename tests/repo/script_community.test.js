'use strict';

/** Dark community-script runtime guard. No route or production action is exercised here. */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');

const rel = {
  lib: 'portal/lib/script_community.php',
  store: 'portal/lib/script_community_store.php',
  reviewIntent: 'portal/lib/script_community_review_token.php',
  pure: 'portal/tests/script_community_test.php',
  reviewIntentProof: 'portal/tests/script_community_review_token_test.php',
  runtimeDb: 'portal/tests/script_community_runtime_db_test.php',
  migration: 'portal/db/migrations/2026-08-21_script_community_foundation.sql',
  db: 'tools/deploy/tests/script_community_foundation_migration_db_test.php',
  doc: 'docs/SCRIPT_COMMUNITY_FOUNDATION.md',
};

const communityApis = [
  'mp_community_publish',
  'mp_community_withdraw',
  'mp_community_browse',
  'mp_community_detail',
  'mp_community_mine',
  'mp_community_mine_detail',
  'mp_community_import',
  'mp_community_upgrade',
];

const communityReviewTokenApis = [
  'mp_community_review_token_issue',
  'mp_community_review_token_consume',
];

function read(file) { return fs.readFileSync(path.join(REPO_ROOT, file), 'utf8').replace(/\r\n/g, '\n'); }
function stripComments(source) {
  return source.replace(/\/\*[\s\S]*?\*\//g, '').replace(/(^|\s)\/\/[^\n]*/g, '$1');
}
function communityTableWrites(source) {
  const normalized = stripComments(source).replace(/`/g, '');
  const matches = normalized.match(
    /(?:^|['"])\s*(?:INSERT|REPLACE|UPDATE|DELETE|TRUNCATE|LOAD)\b[^;]{0,1000}\bscript_community_(?:publications|withdrawals)\b/gim
  ) || [];
  return matches.map((statement) => statement.replace(/^['"]\s*/, ''));
}

test('every dark-runtime artifact exists and the pure proof passes', (t) => {
  for (const file of Object.values(rel)) assert.ok(fs.existsSync(path.join(REPO_ROOT, file)), `${file} must exist`);
  for (const proof of [rel.pure, rel.reviewIntentProof]) {
    try {
      const out = execFileSync('php', [proof], { cwd: REPO_ROOT, encoding: 'utf8' });
      assert.match(out, /(?:ALL \d+ (?:ASSERTIONS|CHECKS) PASSED|\d+ passed, 0 failed)/, out);
    } catch (error) {
      if (error && error.code === 'ENOENT' && process.env.GITHUB_ACTIONS !== 'true') {
        t.skip('php CLI is unavailable locally');
        return;
      }
      assert.fail(`${proof} failed:\n${(error.stdout || '') + (error.stderr || '')}`);
    }
  }
});

test('the closed community store is the only application writer to immutable shared records', () => {
  const store = stripComments(read(rel.store));
  for (const fn of communityApis) {
    assert.match(store, new RegExp(`function\\s+${fn}\\s*\\(`), `store must expose ${fn}`);
  }
  const exposedApis = [...store.matchAll(/^function\s+(mp_community_(?!store_)[a-z0-9_]+)\s*\(/gim)]
    .map((match) => match[1]);
  assert.deepEqual(exposedApis.sort(), [...communityApis].sort(),
    'the dark store must expose exactly the eight reviewed APIs');
  assert.match(store, /INSERT\s+INTO\s+script_community_publications\b/i,
    'publication must append one frozen record');
  assert.match(store, /INSERT\s+INTO\s+script_community_withdrawals\b/i,
    'withdrawal must append one terminal record');
  const storeWrites = communityTableWrites(store);
  assert.equal(storeWrites.length, 2, 'the store must contain exactly the two append-only shared-table writes');
  for (const statement of storeWrites) {
    assert.match(statement, /^INSERT\b/i, 'shared records may only be created with plain INSERT');
    assert.doesNotMatch(statement, /\bIGNORE\b|\bON\s+DUPLICATE\s+KEY\s+UPDATE\b/i,
      'shared-record INSERTs must not ignore or rewrite conflicts');
  }

  const applicationPhp = execFileSync('git', ['ls-files', 'portal'], {
    cwd: REPO_ROOT,
    encoding: 'utf8',
  }).split(/\r?\n/).filter((file) => file.endsWith('.php')
    && file !== rel.store
    && !file.startsWith('portal/tests/')
    && !file.startsWith('portal/db/'));
  for (const file of applicationPhp) {
    assert.deepEqual(communityTableWrites(read(file)), [], `${file} must not bypass the closed community store`);
  }
});

test('the shared-table writer guard catches MySQL rewrite and deletion variants', () => {
  const forbidden = [
    'INSERT IGNORE INTO script_community_publications (id) VALUES (1)',
    'REPLACE INTO `script_community_withdrawals` (publication_id) VALUES (1)',
    'UPDATE LOW_PRIORITY `script_community_publications` SET name="changed"',
    'DELETE p FROM `script_community_publications` p WHERE p.id=1',
    'DELETE LOW_PRIORITY QUICK IGNORE w FROM script_community_withdrawals w WHERE w.publication_id=1',
    'TRUNCATE TABLE `script_community_publications`',
    'LOAD DATA INFILE "fixture" INTO TABLE script_community_withdrawals',
  ];
  for (const sql of forbidden) {
    assert.equal(communityTableWrites(sql).length, 1, `guard must catch: ${sql}`);
  }
  assert.deepEqual(
    communityTableWrites('SELECT * FROM `script_community_publications` WHERE id=?'),
    [],
    'read-only access must not be classified as a write'
  );
});

test('community APIs derive tenant context and remain unreachable from application entrypoints and libraries', () => {
  const store = stripComments(read(rel.store));
  for (const fn of communityApis) {
    const signature = store.match(new RegExp(`function\\s+${fn}\\s*\\(([^)]*)\\)`, 's'));
    assert.ok(signature, `store must define ${fn}`);
    assert.doesNotMatch(signature[1], /tenant/i, `${fn} must not accept caller-supplied tenant identity`);
  }
  assert.match(store, /\btenant_require\s*\(/, 'store mutations must derive the bound tenant server-side');
  assert.match(store, /\bmp_audit_write\s*\(/, 'store mutations must write through the transactional audit seam');
  for (const surface of ['script_schedules', 'automations', 'jobs', 'script_run_on_agent',
    'schedule_save', 'automation_save', 'queue_job']) {
    assert.ok(!store.includes(surface), `dark runtime store must not reach ${surface}`);
  }

  const applicationPhp = execFileSync('git', ['ls-files', 'portal'], {
    cwd: REPO_ROOT,
    encoding: 'utf8',
  }).split(/\r?\n/).filter((file) => file.endsWith('.php')
    && file !== rel.store
    && !file.startsWith('portal/tests/')
    && !file.startsWith('portal/db/'));
  for (const file of applicationPhp) {
    const code = stripComments(read(file));
    assert.doesNotMatch(code, /script_community_store\.php|\bmp_community_(?:publish|withdraw|browse|detail|mine|mine_detail|import|upgrade)\s*\(/,
      `${file} must not expose or invoke the dark community runtime`);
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

test('review tokens expose only the reviewed session-array boundary and remain side-effect free', () => {
  const code = stripComments(read(rel.reviewIntent));
  const compact = code.replace(/\s+/g, ' ');
  assert.match(compact,
    /function mp_community_review_token_issue\s*\(\s*array\s*&\$session,\s*int\s*\$tenantId,\s*int\s*\$userId,\s*string\s*\$action,\s*array\s*\$evidence,\s*int\s*\$now\s*\)\s*:\s*array/,
    'issue must accept only the supplied session, server-derived authority, exact evidence, and time');
  assert.match(compact,
    /function mp_community_review_token_consume\s*\(\s*array\s*&\$session,\s*string\s*\$opaqueToken,\s*int\s*\$tenantId,\s*int\s*\$userId,\s*string\s*\$action,\s*int\s*\$now\s*\)\s*:\s*array/,
    'consume must accept only the supplied session, opaque token, server-derived authority, action, and time');
  for (const api of communityReviewTokenApis) {
    assert.equal((code.match(new RegExp(`function\\s+${api}\\s*\\(`, 'g')) || []).length, 1,
      `review-token library must define ${api} exactly once`);
  }
  const dependencies = [...code.matchAll(/\b(?:require_once|require|include_once|include)\b[^;]*;/g)]
    .map((match) => match[0].replace(/\s+/g, ' ').trim());
  assert.deepEqual(dependencies, ["require_once __DIR__ . '/script_community.php';"],
    'the review-token library may depend only on the database-free community contract');
  for (const forbidden of [
    /\$_(?:GET|POST|REQUEST|COOKIE|FILES|SERVER|ENV|SESSION)\b/,
    /\b(?:session_start|session_write_close|setcookie|header|filter_input)\s*\(/i,
    /\bPDO\b/, /\b(?:audit|mp_audit(?:_write)?)\s*\(/, /\bdb\s*\(/,
    /\btenant_(?:query|prepare|require)\s*\(/,
    /\b(?:SELECT|INSERT|UPDATE|DELETE|REPLACE|TRUNCATE)\b/i,
    /\bmp_community_(?:publish|withdraw|browse|detail|mine|mine_detail|import|upgrade)\s*\(/,
    /\b(?:curl_|file_put_contents|fopen|mail|exec|shell_exec|proc_open)\s*\(/i,
  ]) assert.doesNotMatch(code, forbidden, `dark review-token library must remain isolated (${forbidden})`);
  for (const surface of ['script_schedules', 'automations', 'jobs', 'is_enabled', 'script_run_on_agent',
    'schedule_save', 'automation_save', 'queue_job']) {
    assert.ok(!code.includes(surface), `dark review-token library must not reach ${surface}`);
  }
});

test('review-token APIs remain unreachable from every application entrypoint and library', () => {
  const applicationPhp = execFileSync('git', ['ls-files', 'portal'], {
    cwd: REPO_ROOT,
    encoding: 'utf8',
  }).split(/\r?\n/).filter((file) => file.endsWith('.php')
    && file !== rel.reviewIntent
    && !file.startsWith('portal/tests/')
    && !file.startsWith('portal/db/'));
  for (const file of applicationPhp) {
    const code = stripComments(read(file));
    assert.doesNotMatch(code,
      /script_community_review_token\.php|\bmp_community_review_token_[a-z_]+\s*\(/,
      `${file} must not expose or invoke the dark review-token boundary`);
  }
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

test('CI runs the pure, audit, schema, and runtime proofs exactly once', () => {
  const ci = read('.github/workflows/ci.yml');
  for (const command of [
    'php portal/tests/script_community_test.php',
    'php portal/tests/script_community_review_token_test.php',
    'php portal/tests/audit_write_test.php',
    'php tools/deploy/tests/script_community_foundation_migration_db_test.php',
    'php portal/tests/script_community_runtime_db_test.php',
  ]) {
    assert.equal(ci.split('\n').filter((line) => line.trim() === command).length, 1,
      `${command} must run exactly once`);
  }
});

test('the handoff is honest about the dark, unapplied boundary', () => {
  const doc = read(rel.doc).toLowerCase();
  for (const phrase of ['implemented in source only', 'no page', 'no data insert, update, delete, or backfill',
    'publisher history', 'withdrawn publications', 'never silently delete or rewrite',
    'dark review-token boundary', 'reads no request global', 'post-only', 'session-lock/concurrency',
    'no schema has been applied', 'no portal bytes have been deployed', 'no page, route, controller, api, cron',
    'three separate database-only', 'they build or stream no portal bytes', 'one later portal deploy']) {
    assert.ok(doc.includes(phrase), `community foundation doc must state: ${phrase}`);
  }
  assert.ok(!/\b\d{1,3}(?:\.\d{1,3}){3}\b/.test(doc), 'the doc must contain no infrastructure address');
});
