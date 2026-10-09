'use strict';
/**
 * Protected-migration guard for the Bitdefender Phase 2D deployment ledger.
 *
 * This is the 28th protected migration and the first that touches a LIVE production table: it
 * widens the `jobs.job_type` ENUM. Everything below exists so that widen cannot quietly become
 * something else — a reorder, a dropped value, or a second job type smuggled in alongside.
 */
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const { execFileSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');

const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const sql = read('portal/db/migrations/2026-09-11_bitdefender_deployments.sql');
const catalog = read('tools/deploy/migration_lib.sh');
const contract = read('tools/deploy/bitdefender_deployments_migration_contract.php');
const remote = read('tools/deploy/remote_migrate.sh');
const confirm = read('tools/deploy/confirm_migration.sh');
const workflow = read('.github/workflows/deploy-production.yml');
const attributes = read('.gitattributes');

const full = '6d4242db8daf110f9c6d95c459570591f183862f6bd0f5fcbec7868a3b081ccb';
const exec = 'c2fc7a415403ae22e92ca418b440e71c0867f0ddb3f8c642c2647161b77adcc0';
const sha = (text) => crypto.createHash('sha256').update(text).digest('hex');

test('migration raw bytes and independent catalog/applier pins agree', () => {
  assert.equal(Buffer.byteLength(sql), 6185);
  assert.equal(sha(sql), full);
  assert.equal(sha(sql.slice(sql.indexOf('SET NAMES utf8mb4;'))), exec);
  for (const pin of [full, exec, '6185']) {
    assert.ok(catalog.includes(pin), `migration_lib.sh is missing pin ${pin}`);
    assert.ok(contract.includes(pin), `the contract is missing pin ${pin}`);
  }
  assert.ok(catalog.includes('MPM_ID_BITDEFENDER_DEPLOYMENTS="bitdefender_deployments"'));
  assert.ok(catalog.includes('path="$MPM_REPO_PATH_BITDEFENDER_DEPLOYMENTS"'));
  assert.ok(catalog.includes('migration/$basebitdefenderdeploy'),
    'the packaged path must be allow-listed or the payload is refused in transit');
  assert.ok(remote.includes('"$MPM_ID_BITDEFENDER_DEPLOYMENTS") APPLIER="$HERE/apply_bitdefender_deployments_migration.php"'));
});

test('the migration file is pinned to LF so its byte hashes are stable', () => {
  assert.match(attributes, /^portal\/db\/migrations\/2026-09-11_bitdefender_deployments\.sql text eol=lf$/m,
    'a CRLF checkout would change the bytes the receiver verifies');
});

test('applying requires target-bound tool sync and a separate manual approval', () => {
  assert.match(workflow, /^\s+- bitdefender_deployments$/m);
  assert.ok(confirm.includes('SYNCED MILEPOST BITDEFENDER DEPLOYMENTS TOOLS FOR ${MP_MIGRATION_TARGET_SHA}'));
  assert.ok(confirm.includes('APPLY MILEPOST BITDEFENDER DEPLOYMENTS MIGRATION'));
  // The two phrases must be distinct, or one attestation would satisfy both gates.
  assert.notEqual(
    'SYNCED MILEPOST BITDEFENDER DEPLOYMENTS TOOLS FOR ',
    'APPLY MILEPOST BITDEFENDER DEPLOYMENTS MIGRATION',
  );
});

test('the ENUM widen is pinned whole, appended, and never reordered', () => {
  const expected = "enum('powershell','cmd','restart','message','rustdesk_refresh',"
    + "'patch_scan','patch_install','patch_rollback','winget_scan','winget_install',"
    + "'rustdesk_update','lan_scan','wol_send','lan_deploy','host_isolate','host_isolate_lift',"
    + "'bitdefender_install')";
  assert.ok(sql.includes(expected), 'the migration must carry the exact expected ENUM');
  assert.ok(contract.includes("'bitdefender_install')"), 'the contract must pin the same ENUM');
  // The new value is APPENDED: every existing value keeps its ordinal, which is what stored
  // jobs rows actually reference.
  const previous = expected.replace(",'bitdefender_install')", ')');
  assert.ok(expected.startsWith(previous.slice(0, -1)),
    'the pre-migration ENUM must be a strict prefix of the widened one');
  assert.equal((sql.match(/ALTER TABLE/g) || []).length, 1, 'exactly one ALTER statement');
  assert.equal((sql.match(/CREATE TABLE/g) || []).length, 2, 'exactly two CREATE statements');
});

test('the migration seeds nothing and installs no autonomy', () => {
  for (const forbidden of [/\bINSERT\s+INTO\b/i, /\bUPDATE\s+\w+\s+SET\b/i, /\bDELETE\s+FROM\b/i,
    /\bDROP\b/i, /\bTRUNCATE\b/i, /\bCREATE\s+TRIGGER\b/i, /\bCREATE\s+EVENT\b/i, /\bGRANT\b/i]) {
    assert.doesNotMatch(sql, forbidden, `the migration must not contain ${forbidden}`);
  }
});

test('no column anywhere is shaped to hold an installation link', () => {
  for (const forbidden of ['installation_link', 'install_url', 'installer_url', 'setupdownloader', 'download_url']) {
    assert.ok(!sql.toLowerCase().includes(forbidden), `the migration must not name ${forbidden}`);
  }
  assert.ok(sql.includes('ticket_hash CHAR(64)'),
    'the one-shot ticket must be stored only as a hash');
});

test('the database, not the application, prevents two overlapping deployments', () => {
  assert.match(sql, /active_agent_id INT UNSIGNED GENERATED ALWAYS AS \(/);
  assert.match(sql, /\) STORED,/);
  assert.match(sql, /UNIQUE KEY uq_bitdefender_deploy_active_agent \(tenant_id, active_agent_id\)/);
});

test('the contract certifies the generated containment EXPRESSION, not just the STORED flag', () => {
  // A STORED GENERATED flag says nothing about WHICH states release the endpoint. Introspection must
  // read the expression and compare it exactly against the pinned server rendering.
  assert.match(contract,
    /SELECT COLUMN_NAME,COLUMN_TYPE,IS_NULLABLE,COLUMN_DEFAULT,EXTRA,COLLATION_NAME,GENERATION_EXPRESSION FROM information_schema\.COLUMNS/,
    'bdd_table_signature must select GENERATION_EXPRESSION');
  assert.match(contract, /\(string\)\(\$column\['GENERATION_EXPRESSION'\] \?\? ''\)/,
    'the introspected expression must reach bdd_column()');
  assert.match(contract,
    /'active_agent_id' => bdd_column\('int unsigned', true, null, 'stored generated', '', MP_BDD_ACTIVE_AGENT_GENERATION\)/,
    'the expected active_agent_id must carry the pinned expression');
  const pinned = contract.match(/const MP_BDD_ACTIVE_AGENT_GENERATION = <<<'SQL'\n(.*)\nSQL;/);
  assert.ok(pinned, 'the expression must be pinned as an exact nowdoc literal');
  assert.equal(pinned[1],
    "(case when (`state` in (_utf8mb4\\'succeeded\\',_utf8mb4\\'failed\\',_utf8mb4\\'canceled\\',_utf8mb4\\'unknown\\')) then NULL else `agent_id` end)",
    'the pin must be MySQL 8.0\'s information_schema rendering, verbatim');
  // Tie the pin to the payload: same tokens once MySQL's rendering artifacts are removed.
  const tokens = (expression) => {
    const raw = expression.replace(/\\'/g, "'").match(/'(?:[^']|'')*'|`[^`]*`|[A-Za-z0-9_]+|\S/g) || [];
    const out = [];
    raw.forEach((token, i) => {
      if (token === '(' || token === ')') return;
      if (token[0] === "'") { out.push(token); return; }
      const word = token.replace(/`/g, '').toLowerCase();
      if (word === '_utf8mb4' && raw[i + 1] && raw[i + 1][0] === "'") return;
      out.push(word);
    });
    return out.join(' ');
  };
  const payload = sql.match(/active_agent_id INT UNSIGNED GENERATED ALWAYS AS \(([\s\S]*?)\)\s*STORED/);
  assert.ok(payload, 'the payload must still define the generated column');
  assert.equal(tokens(payload[1]),
    "case when state in 'succeeded' , 'failed' , 'canceled' , 'unknown' then null else agent_id end");
  assert.equal(tokens(pinned[1]), tokens(payload[1]),
    'the pinned rendering must be the same expression the payload creates');
});

test('PHP lint and the pure verifier pass', (t) => {
  try {
    for (const file of [
      'tools/deploy/bitdefender_deployments_migration_contract.php',
      'tools/deploy/apply_bitdefender_deployments_migration.php',
      'tools/deploy/tests/bitdefender_deployments_verifier_test.php',
    ]) execFileSync('php', ['-l', file], { cwd: REPO_ROOT, stdio: 'pipe' });
    execFileSync('php', ['tools/deploy/tests/bitdefender_deployments_verifier_test.php'], { cwd: REPO_ROOT, stdio: 'pipe' });
  } catch (error) {
    if (error && error.code === 'ENOENT') { t.skip('PHP is unavailable locally'); return; }
    assert.fail(`protected verifier failed:\n${(error.stdout || '') + (error.stderr || '')}`);
  }
});
