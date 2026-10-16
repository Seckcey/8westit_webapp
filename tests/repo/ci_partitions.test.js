'use strict';

// Scheduling-only coverage receipt for the original 1829790 CI command bodies.
// Existing test files and assertions remain unchanged. These hashes pin complete
// sequences, including archive inputs, exported environment, loops and cleanup.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const crypto = require('node:crypto');
const vm = require('node:vm');
const { execFileSync } = require('node:child_process');
const ROOT = path.resolve(__dirname, '../..');
const workflow = fs.readFileSync(path.join(ROOT, '.github/workflows/ci.yml'), 'utf8').replace(/\r\n/g, '\n');
const GROUPS = ['foundation', 'customer', 'desktop', 'operations'];
const HASHES = [
  '09027a848e242fbe0d20de86f0db56e4f0fc77b1c8fcc73788baf009a193f216',
  '14b39feefd643887f72281294f5afc8ed5229983c5bdd97ae01ac43d6821f1ad',
  'a444f046ae8e39ba178bf2a90994a7f0efff336e1583d1bee6443c3412b108cf',
  '8b9ebf8707c0160750da5cb8c1140378f1c3fd0bd31b2659a1084af6e115a12e',
  'a0a6f4eeef52abfd0fbf6f3676d9e2d503e8e4da3b9aee6641fc6dcef1a8ecf0',
];
const hash = text => crypto.createHash('sha256').update(text.trimEnd()).digest('hex');
const job = (text, id) => text.match(new RegExp('^  ' + id + ':\\n[\\s\\S]*?(?=^  [a-z][a-z0-9-]*:|(?![\\s\\S]))', 'm'))?.[0] || '';
const step = (text, name) => text.split('      - name: ' + name + '\n')[1]?.split(/(?=^      - name: )/m)[0] || '';

function verifyDatabaseCoverage(text) {
  const db = job(text, 'portal-db-tenancy');
  assert.match(db, /fail-fast: false\n      max-parallel: 4\n      matrix:\n        group: \[foundation, customer, desktop, operations\]/);
  assert.match(db, /MILEPOST_DB_GROUP: \$\{\{ matrix.group \}\}/);
  assert.match(db, /case "\$MILEPOST_DB_GROUP" in foundation\|customer\|desktop\|operations\) ;; \*\) exit 1 ;; esac/);
  const body = step(db, 'Run the two-tenant executed isolation suite (PHP + MySQL 8.0.46)').split('        run: |\n')[1].trimEnd();
  const sections = [...body.matchAll(/^          if \[ "\$MILEPOST_DB_GROUP" = (foundation|customer|desktop|operations) \]; then\n([\s\S]*?)^          fi$/gm)];
  assert.deepEqual(sections.map(m => m[1]), GROUPS);
  const linux = '          php portal/tests/linux_inventory_db_test.php';
  assert.deepEqual([...sections.map(m => hash(m[2])), hash(linux)], HASHES);
  // No uncovered or duplicate command is permitted between the pinned sections.
  assert.equal(body, '          set -euo pipefail\n' + sections.map(m => m[0]).join('\n') +
    '\n          if [ "$MILEPOST_DB_GROUP" != foundation ]; then exit 0; fi\n' + linux);
  for (const [name, expected] of [
    ['Test automatic customer signup with restricted database account', '89299442208391634578983ff2e4acd24c231edac195ce6b87fc149fc1c1c470'],
    ['Run real MySQL customer mobile isolation checks', '23e038a630a2df6b5e7492bac35bd039c068f9555e2a9ffa544c4a013a9df8d2'],
  ]) {
    const run = step(db, name).split('        run: |\n')[1];
    const prefix = '          if [ "$MILEPOST_DB_GROUP" != foundation ]; then exit 0; fi\n';
    assert.ok(run.startsWith(prefix), name);
    assert.equal(hash(run.slice(prefix.length)), expected, name);
  }
  // Each expanded group has its own hosted runner and digest-pinned service.
  assert.equal((text.match(/^    services:$/gm) || []).length, 1);
  assert.match(db, /runs-on: ubuntu-24.04/);
  assert.match(db, /image: mirror\.gcr\.io\/library\/mysql:8\.0\.46@sha256:7dcddc01f13bab2f15cde676d44d01f61fc9f99fe7785e86196dfc07d358ae2b/);
  assert.equal((db.match(/^          MILEPOST_TEST_DB_NAME: milepost_t7_test$/gm) || []).length, 1);
  // Linux consumes tenancy's fixture; the archive/export and tmpfs loops are indivisible.
  assert.match(sections[0][2], /php portal\/tests\/tenancy_db_test.php/);
  assert.ok(body.endsWith(linux));
}

test('all original database commands and stateful sequences execute in exactly one isolated matrix group', () => {
  verifyDatabaseCoverage(workflow);
});

test('partition coverage refuses omissions, duplication, changed fixtures and unknown or incomplete groups', () => {
  for (const mutation of [
    w => w.replace('group: [foundation, customer, desktop, operations]', 'group: [foundation, customer, desktop]'),
    w => w.replace('group: [foundation, customer, desktop, operations]', 'group: [foundation, customer, desktop, desktop]'),
    w => w.replace('php portal/tests/tenancy_db_test.php', 'echo omitted'),
    w => w.replace('php portal/tests/tenancy_db_test.php', 'php portal/tests/tenancy_db_test.php\n          php portal/tests/tenancy_db_test.php'),
    w => w.replace('"$MILEPOST_DB_GROUP" = customer', '"$MILEPOST_DB_GROUP" = foundation'),
    w => w.replace('export MILEPOST_TEST_ACCESS_LEGACY_PORTAL=', 'MILEPOST_TEST_ACCESS_LEGACY_PORTAL='),
    w => w.replace('noswap,mode=0700,size=16m', 'mode=0700,size=16m'),
    w => w.replace('foundation|customer|desktop|operations) ;; *) exit 1', 'foundation|customer|desktop|operations) ;; *) exit 0'),
  ]) assert.throws(() => verifyDatabaseCoverage(mutation(workflow)));
});

test('repository file sharding uses all three native Node partitions, with full local fallback', () => {
  const guards = job(workflow, 'repo-guards');
  assert.match(guards, /fail-fast: false\n      max-parallel: 3\n      matrix:\n        shard: \[1, 2, 3\]/);
  assert.match(guards, /REPO_SHARD: \$\{\{ matrix.shard \}\}/);
  assert.match(guards, /if \[ -z "\$\{REPO_SHARD:-\}" \]; then\n            node --test "tests\/repo\/\*\.test\.js"\n          else\n            case "\$REPO_SHARD" in 1\|2\|3\) ;; \*\) exit 1 ;; esac\n            node --test --test-shard="\$REPO_SHARD\/3" "tests\/repo\/\*\.test\.js"\n          fi/);
  assert.doesNotMatch(guards, /NODE_OPTIONS|test-name-pattern|test-skip-pattern/);
  assert.equal((guards.match(/needs.scope.outputs.mac == 'true' && matrix.shard == 1/g) || []).length, 2);
  assert.equal(fs.readdirSync(path.join(ROOT, 'tests/repo')).filter(f => f.endsWith('.test.js')).sort()[0], 'agent_mac.test.js');

  // Exercise the actual runner's sharding, without executing the application suites twice.
  const directory = fs.mkdtempSync(path.join(os.tmpdir(), 'mp-ci-shard-'));
  try {
    const files = fs.readdirSync(path.join(ROOT, 'tests/repo')).filter(f => f.endsWith('.test.js')).sort();
    for (const file of files) fs.writeFileSync(path.join(directory, file), `require('node:test')('partition:${file}', () => {});\n`);
    const seen = [];
    for (const shard of [1, 2, 3]) {
      const env = { ...process.env };
      delete env.NODE_TEST_CONTEXT;
      const output = execFileSync(process.execPath, ['--test', `--test-shard=${shard}/3`, '--test-reporter=tap', '*.test.js'], { cwd: directory, encoding: 'utf8', env });
      const assigned = [...output.matchAll(/# Subtest: partition:([^\r\n]+)/g)].map(m => m[1]);
      assert.ok(assigned.length > 0);
      if (shard === 1) assert.ok(assigned.includes('agent_mac.test.js'));
      seen.push(...assigned);
    }
    assert.deepEqual(seen.sort(), files.sort(), 'every file runs once, including uneven partition sizes');
  } finally {
    fs.rmSync(directory, { recursive: true, force: true });
  }
});

test('stable aggregate checks fail closed for every selected failure, cancellation, skip or missing result', () => {
  const sha = 'a'.repeat(40);
  for (const [id, name, partition] of [
    ['repo-guards-status', 'Repository guards', 'repo-guards'],
    ['portal-db-tenancy-status', 'Two-tenant DB isolation suite', 'portal-db-tenancy'],
  ]) {
    const block = job(workflow, id);
    assert.match(block, new RegExp('    name: ' + name + '\n'));
    assert.match(block, /if: \$\{\{ always\(\) \}\}/);
    assert.match(block, /permissions: \{\}/);
    assert.match(block, new RegExp('needs: \\[scope, ' + partition + '\\]'));
    const script = block.match(/node <<'NODE'\n([\s\S]*?)^          NODE/m)[1].replace(/^          /gm, '');
    function run(portal, result, mutate = () => {}) {
      const plan = { version: 1, sha, portal, windows: true, mac: true, linux: true, realtime: true, deploy: true };
      const needs = { scope: { result: 'success', outputs: { plan: JSON.stringify(plan) } }, [partition]: { result } };
      mutate(needs);
      return vm.runInNewContext(script, { process: { env: { CI_NEEDS: JSON.stringify(needs), GITHUB_SHA: sha } } });
    }
    assert.doesNotThrow(() => run(true, 'success'));
    for (const portal of [true, false]) {
      for (const result of ['failure', 'cancelled', undefined, 'neutral', 'timed_out']) assert.throws(() => run(portal, result));
      for (const result of ['failure', 'cancelled', 'skipped', undefined]) assert.throws(() => run(portal, 'success', n => { n.scope.result = result; }));
      assert.throws(() => run(portal, 'success', n => { delete n[partition]; }));
      assert.throws(() => run(portal, 'success', n => { n.extra = { result: 'success' }; }));
      assert.throws(() => run(portal, 'success', n => { n.scope.outputs.plan = '{}'; }));
      assert.throws(() => run(portal, 'success', n => { n.scope.outputs.plan = n.scope.outputs.plan.replace(sha, 'b'.repeat(40)); }));
    }
    assert.throws(() => run(true, 'skipped'));
    if (partition === 'portal-db-tenancy') assert.doesNotThrow(() => run(false, 'skipped'));
    else assert.throws(() => run(false, 'skipped'));
  }
});
