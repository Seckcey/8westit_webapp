'use strict';
/** Phase 6.1d — default-off, read-only Security Gateway consumer guard. */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');

const IN_CI = process.env.GITHUB_ACTIONS === 'true';
const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const LIB = read('portal/lib/security_gateway.php');
const PAGE = read('portal/public/security.php');
const CONFIG = read('portal/config/config.sample.php');
const RENDER = read('portal/lib/render.php');
const DOC = read('docs/PHASE_6_1D_BITDEFENDER_SECURITY_GATEWAY_READER.md');

test('the hermetic Security Gateway reader suite passes', (t) => {
  let stdout;
  try {
    stdout = execFileSync('php', ['portal/tests/security_gateway_test.php'], {
      cwd: REPO_ROOT, encoding: 'utf8',
    });
  } catch (e) {
    if (e && e.code === 'ENOENT') {
      if (IN_CI) assert.fail('php is unavailable in CI — the Security Gateway test must not skip');
      t.skip('php CLI not available locally');
      return;
    }
    assert.fail(`PHP Security Gateway test failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.match(stdout, /SECURITY GATEWAY TESTS PASSED/, stdout);
});

test('the release gate is literal-true, default-off, allowlisted, and separately keyed', () => {
  assert.match(CONFIG, /'security_gateway'\s*=>\s*\[\s*\n\s*'enabled'\s*=>\s*false,/);
  assert.match(CONFIG, /'tenant_slugs'\s*=>\s*\[\]/);
  assert.match(CONFIG, /'hmac_secret'\s*=>\s*''/);
  assert.match(LIB, /\(\$raw\['enabled'\]\s*\?\?\s*null\)\s*===\s*true/);
  assert.match(LIB, /in_array\(\$tenant,\s*\$config\['tenant_slugs'\]\s*\?\?\s*\[\],\s*true\)/);
  assert.match(RENDER, /in_array\(\(string\)\(\$u\['role'\]\s*\?\?\s*''\),\s*\['admin', 'tech'\],\s*true\)/);
  assert.match(RENDER, /\(\$mpSecurity\['enabled'\]\s*\?\?\s*null\)\s*===\s*true/);
});

test('Milepost uses only the closed signed read routes and never calls GravityZone', () => {
  assert.match(LIB, /\['summary', 'endpoints', 'incidents'\]/);
  assert.match(LIB, /X-8West-Key-Id:/);
  assert.match(LIB, /X-8West-Timestamp:/);
  assert.match(LIB, /X-8West-Nonce:/);
  assert.match(LIB, /X-8West-Signature:/);
  assert.doesNotMatch(LIB + PAGE, /cloud\.gravityzone|BITDEFENDER_API_KEY|getEndpointsList|getLicenseInfo|api_key/i);
  assert.doesNotMatch(LIB + PAGE, /\/provider-account|\/sync\b|\/events\b/);
});

test('the browser surface is read-only and contains no endpoint or provider action', () => {
  const forbidden = [
    /REQUEST_METHOD[^\n]*POST/, /csrf_check\(/, /<form/i,
    /INSERT\s+INTO/i, /UPDATE\s+[a-z_]+\s+SET/i, /DELETE\s+FROM/i, /REPLACE\s+INTO/i,
    /mp_job_insert\(/, /script_run_on_agent\(/, /rt_dispatch/, /audit\(/,
    /quarantine[^\n]*(button|action)/i, /isolate[^\n]*(button|action)/i,
  ];
  for (const pattern of forbidden) assert.doesNotMatch(PAGE, pattern, `security.php matched ${pattern}`);
  assert.match(PAGE, /mp_security_gateway_read_summary\(/);
  assert.match(PAGE, /mp_security_gateway_read_endpoints\(/);
  assert.doesNotMatch(PAGE, /external_company_id|external_id/);
});

test('strict transport and truthful state distinctions remain pinned', () => {
  assert.match(LIB, /strtolower\(\(string\)\(\$parts\['scheme'\]/);
  assert.match(LIB, /!== 'https'/);
  assert.match(LIB, /CURLOPT_FOLLOWLOCATION\s*=>\s*false/);
  assert.match(LIB, /CURLOPT_SSL_VERIFYPEER\s*=>\s*true/);
  assert.match(LIB, /MP_SECURITY_GATEWAY_MAX_RESPONSE_BYTES/);
  for (const state of ['complete', 'unavailable', 'stale', 'never_synced']) {
    assert.match(LIB, new RegExp(`'${state}'`));
  }
  assert.match(PAGE, /Test data only/);
  assert.match(PAGE, /does not claim every protection module is enabled/);
  assert.match(DOC, /does not prove every endpoint is monitored/);
});

test('provider identifiers are removed before presentation and mappings are never guessed', () => {
  assert.match(LIB, /Deliberately omit provider external IDs and company IDs/);
  assert.doesNotMatch(PAGE, /external_company_id|external_id/);
  assert.match(DOC, /does not guess by hostname or FQDN/);
});
