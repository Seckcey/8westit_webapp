'use strict';
// Storage parity and the settlement boundary: no new admission or operator route.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');
const read = rel => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const migration = read('portal/db/migrations/2026-11-15_multi_computer_script_runs.sql');
const schema = read('portal/db/schema.sql');
const doc = read('docs/MULTI_COMPUTER_SCRIPTS_DESIGN.md');
const lib = read('portal/lib/script_runs.php');
const create = (sql, table) => sql.match(new RegExp(`CREATE TABLE IF NOT EXISTS ${table} \\([\\s\\S]*?\\) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;`))?.[0];

test('design, shipped migration and fresh run table definitions agree', () => {
  assert.equal(doc.match(/```sql\n([\s\S]*?)\n```/)[1] + '\n', migration);
  for (const table of ['script_runs', 'script_run_targets']) {
    assert.ok(create(migration, table), `missing ${table}`);
    assert.equal(create(schema, table), create(migration, table));
  }
  for (const [table, file] of [['tenants', '2026-08-10_phase7_t2_tenancy.sql'], ['scripts', '2026-07-03_phase4_scripts.sql']]) {
    assert.equal(create(schema, table), create(read(`portal/db/migrations/${file}`), table), `${table} prerequisites are historical definitions`);
  }
});

test('jobs additions use explicit separate online algorithms and retain rollback evidence', () => {
  const statements = [...migration.matchAll(/ALTER TABLE jobs\b[\s\S]*?;/g)].map(m => m[0]);
  assert.equal(statements.length, 4); // column; both indexes; each partial-index recovery branch
  assert.match(statements[0], /ADD COLUMN script_run_id INT UNSIGNED NULL, ALGORITHM=INSTANT;/);
  for (const statement of statements.slice(1)) {
    assert.match(statement, /ALGORITHM=INPLACE, LOCK=NONE;/);
    assert.doesNotMatch(statement, /ADD COLUMN|FOREIGN KEY/);
  }
  assert.match(migration, /Down\/rollback: retain/);
  assert.doesNotMatch(migration, /DROP TABLE|DROP COLUMN|foreign_key_checks\s*=\s*0/i);
  assert.match(migration, /DECLARE EXIT HANDLER FOR SQLEXCEPTION[\s\S]*?lock_wait_timeout = prior_lock_wait;[\s\S]*?RESIGNAL/);
  assert.match(schema, /UNIQUE KEY uq_jobs_script_run_agent \(script_run_id, agent_id\)/);
  assert.match(schema, /KEY idx_jobs_script_run_status \(script_run_id, status, picked_at, id\)/);
});

test('foundation stays inert; creation and reads are confined to the reviewed run surfaces', () => {
  const sources = [];
  const walk = dir => {
    for (const entry of fs.readdirSync(path.join(REPO_ROOT, dir), { withFileTypes: true })) {
      const rel = `${dir}/${entry.name}`;
      if (entry.isDirectory()) walk(rel);
      else if (entry.name.endsWith('.php')) sources.push(rel);
    }
  };
  for (const dir of ['portal/lib', 'portal/public', 'portal/cron']) walk(dir);
  for (const file of sources) {
    if (['portal/lib/script_runs.php', 'portal/lib/script_run_lifecycle.php', 'portal/lib/script_run_admission.php', 'portal/lib/script_run_controls.php',
      'portal/lib/script_run_create.php', 'portal/lib/script_run_view.php', 'portal/public/script_runs.php',
      'portal/lib/tenancy.php', 'portal/cron/script_run_reconcile.php'].includes(file)) continue;
    const source = read(file);
    assert.doesNotMatch(source, /\b(?:FROM|JOIN|INTO|UPDATE)\s+`?script_run(?:s|_targets)\b/i, file);
    if (!['portal/public/api/jobs.php', 'portal/public/api/heartbeat.php', 'portal/public/script_run.php'].includes(file))
      assert.doesNotMatch(source, /\bscript_runs_(?:enabled|storage_available)\s*\(/, file);
  }
  assert.doesNotMatch(lib.replace(/\/\*[\s\S]*?\*\//g, ''), /\b(?:require|include)(?:_once)?(?:\s+|\()[^;]*;/);
  assert.doesNotMatch(lib, /\b(?:INSERT|UPDATE|DELETE|ALTER|CREATE)\s+(?:INTO|FROM|TABLE)?\s*(?:jobs|script_run_targets|script_runs)\b/i);
  assert.doesNotMatch(lib, /new PDO|\bmp_job_insert\s*\(/);
  const lifecycle = read('portal/lib/script_run_lifecycle.php');
  assert.doesNotMatch(lifecycle, /\bmp_job_insert\s*\(|INSERT INTO (?:jobs|script_runs|script_run_targets)\b/i);
  assert.equal(fs.existsSync(path.join(REPO_ROOT, 'portal/cron/script_runs.php')), false);
  for (const file of ['portal/public/script_run_new.php', 'portal/public/api/script_runs.php'])
    assert.match(read(file), /script_run_web_user\(\)/, file);
  assert.doesNotMatch(read('portal/lib/script_run_create.php'), /\bmp_job_insert\s*\(|INSERT INTO jobs\b/i);
});

test('tenant vocabulary and explicit PHP/MySQL CI commands include the foundation', () => {
  const tenancy = read('portal/lib/tenancy.php');
  const tables = tenancy.slice(tenancy.indexOf('function tenant_scoped_tables')).split('];')[0];
  for (const table of ['script_runs', 'script_run_targets']) assert.ok(tables.includes(`'${table}'`));
  const ci = read('.github/workflows/ci.yml');
  assert.match(ci.slice(ci.indexOf('\n  php:'), ci.indexOf('\n  mysql:')), /php portal\/tests\/script_runs_test\.php/);
  assert.match(ci.slice(ci.indexOf('\n  mysql:')), /php portal\/tests\/script_runs_mysql_test\.php/);
});
