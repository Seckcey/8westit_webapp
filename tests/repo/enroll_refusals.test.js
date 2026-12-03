'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');
const read = file => fs.readFileSync(path.join(REPO_ROOT, file), 'utf8').replace(/\r\n/g, '\n');
const ddl = 'portal/db/migrations/2026-12-02_enroll_refusals.sql';
const columns = [
  'agent_uid', 'reason', 'hostname', 'os_name', 'agent_version', 'last_ip', 'first_seen_at',
  'last_seen_at', 'refusal_count', 'last_audited_at', 'burst_started_at', 'burst_count',
  'parked_at', 'park_window_started_at', 'park_window_count', 'park_disabled',
];

test('fresh and upgraded databases get the same platform refusal table and manual down operation', () => {
  const up = read(ddl).replace(/^--.*$/gm, '').trim();
  assert.ok(read('portal/db/schema.sql').includes(up));
  assert.match(up, /^CREATE TABLE IF NOT EXISTS enroll_refusals \(/);
  assert.deepEqual([...up.matchAll(/^  (\w+)\s+(?:CHAR|VARCHAR|DATETIME|BIGINT|INT|TINYINT)\b/gm)].map(m => m[1]), columns);
  assert.doesNotMatch(up, /FOREIGN KEY|tenant_id|\bDROP\b/i);
  assert.match(up, /PRIMARY KEY \(agent_uid\)/);
  assert.match(up, /KEY \w+ \(last_ip, burst_started_at\)/);
  assert.match(up, /KEY \w+ \(last_seen_at\)/);
  assert.match(read(ddl), /^-- DROP TABLE IF EXISTS enroll_refusals;$/m);
  const words = read('tests/repo/westy_s3_registry.test.js')
    .split('const MYSQL_RESERVED = new Set((')[1].split(".split(' ')")[0];
  const reserved = new Set([...words.matchAll(/'([^']*)'/g)].map(m => m[1]).join('').split(' '));
  assert.ok(reserved.size > 250 && reserved.has('SYSTEM'));
  for (const name of [...columns, 'enroll_refusals', ...[...up.matchAll(/^  KEY (\w+)/gm)].map(m => m[1])]) {
    assert.ok(!reserved.has(name.toUpperCase()), name);
  }
});

test('ordinary refusals and successful enrollment are the only owners of refusal storage', () => {
  const code = read('portal/public/api/enroll.php').replace(/\/\*[\s\S]*?\*\/|^\s*\/\/.*$/gm, '');
  const ordinary = code.indexOf('if ($rotation === null)');
  const lookup = code.indexOf("$ek = tenant_resolve_by('enrollment_key'");
  const handler = code.slice(ordinary, lookup);
  assert.ok(ordinary >= 0 && lookup > ordinary);
  assert.match(handler, /\$refuse = static function[\s\S]+mp_enroll_record_refusal\(/);
  assert.doesNotMatch(code.slice(0, ordinary), /mp_enroll_record_refusal\(/);
  assert.ok(code.indexOf('$refuse(') > lookup, 'the address limit and park decision need a refused key');
  assert.match(code.slice(code.indexOf('if (!$pdo->commit())')), /if \(\$rotation === null\) \{[\s\S]*?mp_enroll_clear_refusal\(\$pdo, \$uid\)/);
  assert.match(code, /'rejected bad key host=' \. \$hostname, 'Enrollment key not recognized'/);
  assert.match(code, /'rejected expired key host=' \. \$hostname, 'Enrollment key has expired'/);
  assert.ok(code.includes("'rejected ' . $gate['reason'] . ' key#' . (int)$ek['id'] . ' host=' . $hostname"));
  assert.doesNotMatch(handler + read('portal/lib/enroll_refusals.php'), /error_log\(|random_bytes\(|(?:FROM|JOIN|UPDATE|INTO)\s+agents\b/i);
  const contract = read('docs/contracts/CONTROL_PLANE_API_V1.md').split('\n').find(line => line.startsWith('| `api/enroll.php`'));
  assert.match(contract, /public-special[^\n]*enroll_refusals/);
  assert.match(contract, /three-day wait/);
  assert.match(contract, /`410` with `Retry-After: 259200`/);
});

test('ordinary refusals return a wait only with committed bookkeeping and public key-error wording', () => {
  const lib = read('portal/lib/enroll_refusals.php');
  const endpoint = read('portal/public/api/enroll.php');
  assert.match(endpoint, /'public_key_refusal' => in_array\(\$message, \['Enrollment key not recognized', 'Enrollment key has expired'\], true\)/);
  assert.match(endpoint, /if \(\$status === 200\) json_out\(\['ok' => true, 'token' => '', 'heartbeat_secs' => MP_ENROLL_WAIT_SECS\]\);/);
  assert.match(endpoint, /if \(\$status === 410\) header\('Retry-After: ' \. MP_ENROLL_WAIT_SECS\);/);
  assert.match(lib, /const MP_ENROLL_WAIT_SECS = 259200;/);
  assert.match(lib, /if \(\$previous === false\) \{\s*\$prune = \$pdo->prepare\('DELETE FROM enroll_refusals WHERE last_seen_at < \? ORDER BY last_seen_at LIMIT 100'\);\s*\$prune->execute\(\[gmdate\('Y-m-d H:i:s', \$now - 90 \* 86400\)\]\)/);
  assert.match(lib, /if \(!\$pdo->commit\(\)\) throw[^;]+;\s*return \$status;\s*\} catch \(Throwable \$e\) \{\s*if \(\$pdo->inTransaction\(\)\) \$pdo->rollBack\(\);\s*throw \$e;/);
  assert.match(endpoint, /if \(!\$limited\) \$legacyRefuse\(\$reason, \$detail, \$message\);/);
});

test('new refusal UIDs have a bounded capacity probe and parked audits carry the refusal prefix', () => {
  const lib = read('portal/lib/enroll_refusals.php');
  assert.match(lib, /MP_ENROLL_REFUSAL_MAX_ROWS = 20000;/);
  assert.match(lib, /SELECT 1 FROM enroll_refusals LIMIT 1 OFFSET \?/);
  assert.doesNotMatch(lib, /COUNT\s*\(\s*\*\s*\)\s+FROM enroll_refusals/i);
  assert.ok(lib.includes("'rejected parked host=' . $request['hostname']"));
});
