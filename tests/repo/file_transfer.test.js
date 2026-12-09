'use strict';

const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const { REPO_ROOT } = require('./_helpers');
const read = rel => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');

test('the file-transfer migration appends exactly two ordinals and preserves the fresh table', () => {
  const previous = read('portal/db/migrations/2026-12-04_lan_install_v2.sql');
  const migration = read('portal/db/migrations/2026-12-10_file_transfers.sql');
  const types = sql => [...sql.match(/MODIFY COLUMN job_type ENUM\(([^)]+)\)\s+NOT NULL DEFAULT 'powershell'/i)[1].matchAll(/'([^']+)'/g)].map(m => m[1]);
  assert.deepEqual(types(migration), [...types(previous), 'file_push', 'file_pull']);
  const table = migration.match(/CREATE TABLE IF NOT EXISTS file_transfers \([\s\S]+?ENGINE=InnoDB[^;]*;/)[0];
  assert.ok(read('portal/db/schema.sql').includes(table));
  const statements = migration.replace(/^--[^\n]*$/gm, '').split(';').map(s => s.trim()).filter(Boolean);
  assert.equal(statements.length, 4);
  assert.deepEqual(statements.slice(0, 2), ['SET NAMES utf8mb4', "SET time_zone = '+00:00'"]);
  assert.match(statements[2], /^ALTER TABLE jobs\s+MODIFY COLUMN job_type ENUM\((?:'[\w]+'[\s,]*)+\)\s+NOT NULL DEFAULT 'powershell',\s+ALGORITHM=INSTANT$/);
  assert.equal(statements[3] + ';', table);
  assert.match(read('portal/lib/tenancy.php'), /'file_transfers',/);
});

test('transfer creation belongs only to the transfer library and its canonical polling mint', () => {
  const lib = read('portal/lib/file_transfer.php');
  assert.match(lib, /mp_job_insert\(/);
  assert.doesNotMatch(lib, /\bINSERT\s+INTO\s+jobs\b/i);
  assert.match(read('portal/lib/jobs.php'), /FtJobMint::allows\(/);
  const allowed = new Set(['lib/file_transfer.php', 'lib/jobs.php', 'lib/capabilities.php',
    'lib/job_rt_claim.php', 'lib/realtime.php', 'lib/endpoint_shell_alert.php', 'public/api/jobs.php', 'public/api/svc/job_requeue.php']);
  function walk(dir) {
    for (const item of fs.readdirSync(path.join(REPO_ROOT, 'portal', dir), {withFileTypes: true})) {
      const rel = dir + '/' + item.name;
      if (item.isDirectory()) walk(rel);
      else if (item.name.endsWith('.php') && item.name !== 'config.php' && rel !== 'lib/file_transfer.php') {
        const source = read('portal/' + rel);
        assert.doesNotMatch(source, /\bFtJobMint::insert\s*\(|\bft_(begin_push|request_pull|complete_push|create)\s*\(/, rel);
        if (!allowed.has(rel)) assert.doesNotMatch(source, /\bfile_(push|pull)\b|\bFtJobMint::/, rel);
      }
    }
  }
  for (const dir of ['lib', 'public', 'cron']) walk(dir);
  assert.match(read('portal/lib/job_rt_claim.php'), /file_push[\s\S]{0,220}polling_required/);
  assert.match(read('portal/lib/realtime.php'), /file_push','file_pull'[\s\S]{0,70}'delivered'=>false/);
  assert.match(read('portal/lib/endpoint_shell_alert.php'), /\$viaRealtime[\s\S]{0,180}file_pull[\s\S]{0,130}polling_result_required/);
  const poll = read('portal/public/api/jobs.php');
  const writer = poll.slice(poll.indexOf('endpoint_shell_background_result('), poll.indexOf('$ok=$stmt->execute'));
  assert.match(writer, /in_array\(\$jobType,\['file_push','file_pull'\],true\)[\s\S]{0,100}throw new DesktopRefused/);
});

test('agent routes authenticate, bind tenancy and leave SQL and byte handling to the reviewed library', () => {
  for (const name of ['content', 'upload']) {
    const route = read('portal/public/api/file_transfer_' + name + '.php');
    assert.match(route, /require_agent\(\)/);
    assert.match(route, /tenant_bind\(tenant_of_agent\(/);
    assert.match(route, /ft_hold\(/);
    assert.doesNotMatch(route, /->(?:exec|query|prepare)\s*\(|\b(?:audit|error_log|file_put_contents)\s*\(/);
  }
  const lib = read('portal/lib/file_transfer.php');
  assert.doesNotMatch(lib, /->(?:query|exec)\s*\(/);
  const audit = lib.slice(lib.indexOf('function ft_audit(')).split(/\n\}/)[0];
  assert.match(audit, /mp_audit_write\(/);
  assert.doesNotMatch(audit, /php:\/\/input|\$chunk|\$output|file_get_contents/);
  assert.match(lib, /ft_parse_result\(/);
  assert.match(read('portal/cron/script_run_reconcile.php'), /ft_sweep\(/);
  for (const file of ['file_transfer_test', 'file_transfer_migration_mysql_test', 'file_transfer_mysql_test']) {
    assert.match(read('.github/workflows/ci.yml'), new RegExp('php portal/tests/' + file + '\\.php'));
  }
});
