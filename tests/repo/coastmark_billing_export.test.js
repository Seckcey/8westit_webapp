'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const os = require('node:os');
const { REPO_ROOT } = require('./_helpers');

test('Coastmark current-count export passes executable auth and disposable-database isolation cases', () => {
  const result = execFileSync('php', ['portal/tests/coastmark_billing_export_test.php'], {
    cwd: REPO_ROOT, encoding: 'utf8', timeout: 30000,
  });
  assert.match(result, /\d+ passed, 0 failed/);
});

test('billing export remains a dedicated default-off read with no endpoint actions', () => {
  const read = (p) => fs.readFileSync(path.join(REPO_ROOT, p), 'utf8');
  const endpoint = read('portal/public/api/svc/coastmark_billing_snapshot.php');
  assert.ok(endpoint.indexOf("if ($safe === null)") < endpoint.indexOf("fopen('php://input'"));
  assert.match(endpoint, /mp_coastmark_billing_authenticate\(/);
  assert.match(endpoint, /tenant_mode\(\) !== 'pool'/);
  assert.match(endpoint, /Cache-Control: no-store/);
  assert.match(endpoint, /mp_coastmark_billing_audit\(db\(\), \$safe\['tenant_id'\]/);
  assert.doesNotMatch(endpoint, /require_service\(|mp_logbook_export_authenticate\(|mp_tenant_provision_authenticate\(/);
  assert.doesNotMatch(endpoint, /INSERT INTO|UPDATE \w+ SET|DELETE FROM|job_dispatch|createScanTask|curl_/);
});

test('the real endpoint boots and refuses disabled or wrong-method requests before any database access', () => {
  const parent = fs.realpathSync(os.tmpdir());
  const fixture = fs.mkdtempSync(path.join(parent, 'mp-coastmark-http-'));
  try {
    for (const directory of ['lib', 'config', 'public/api/svc']) fs.mkdirSync(path.join(fixture, directory), { recursive: true });
    for (const file of ['bootstrap.php', 'tenancy.php', 'coastmark_billing_export.php']) {
      fs.copyFileSync(path.join(REPO_ROOT, 'portal/lib', file), path.join(fixture, 'lib', file));
    }
    const endpoint = path.join(fixture, 'public/api/svc/coastmark_billing_snapshot.php');
    fs.copyFileSync(path.join(REPO_ROOT, 'portal/public/api/svc/coastmark_billing_snapshot.php'), endpoint);
    fs.writeFileSync(path.join(fixture, 'config/config.php'), "<?php return ['force_https'=>false];\n");
    const runner = path.join(fixture, 'run.php');
    fs.writeFileSync(runner, `<?php
$_SERVER['REQUEST_METHOD'] = $argv[1];
register_shutdown_function(static function (): void { echo "\\nSTATUS=" . http_response_code(); });
require $argv[2];
`);
    for (const [method, expected] of [['POST', 503], ['GET', 405]]) {
      const output = execFileSync('php', [runner, method, endpoint], { encoding: 'utf8', timeout: 10000 });
      assert.match(output, new RegExp('STATUS=' + expected + '$'));
      assert.equal(JSON.parse(output.split('\nSTATUS=')[0]).ok, false);
      assert.doesNotMatch(output, /Configuration missing|Fatal error|Warning|SQLSTATE/);
    }
  } finally {
    const resolved = fs.realpathSync(fixture);
    assert.equal(path.dirname(resolved), parent);
    assert.ok(path.basename(resolved).startsWith('mp-coastmark-http-'));
    fs.rmSync(resolved, { recursive: true });
  }
});
