'use strict';
/**
 * Phase 6.1f / Bitdefender 2D — deployment contract guard.
 *
 * This guard exists because the deployment surface is the first Milepost path that downloads and
 * runs third-party software as SYSTEM. Every assertion below is a property that, if it silently
 * stopped holding, would not fail any other test: a generic execution capability quietly
 * satisfying the job, an old agent becoming eligible, a private installer link acquiring a
 * storage location, or a switch drifting on in the sample config.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');

const IN_CI = process.env.GITHUB_ACTIONS === 'true';
const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const CAPS = read('portal/lib/capabilities.php');
const DEPLOY = read('portal/lib/bitdefender_deploy.php');
const GATEWAY = read('portal/lib/security_gateway.php');
const CONFIG = read('portal/config/config.sample.php');

const runPhp = (t, script, expected) => {
  let stdout;
  try {
    stdout = execFileSync('php', [script], { cwd: REPO_ROOT, encoding: 'utf8' });
  } catch (e) {
    if (e && e.code === 'ENOENT') {
      if (IN_CI) assert.fail(`php is unavailable in CI — ${script} must not skip`);
      t.skip('php CLI not available locally');
      return;
    }
    assert.fail(`${script} failed:\n${(e.stdout || '') + (e.stderr || '')}`);
  }
  assert.match(stdout, expected, stdout);
};

test('the hermetic Bitdefender deployment suite passes', (t) => {
  runPhp(t, 'portal/tests/bitdefender_deploy_test.php', /BITDEFENDER PHASE 2D TESTS PASSED/);
});

test('the capability suite still passes with the new job type in the enum', (t) => {
  runPhp(t, 'portal/tests/capabilities_test.php', /PHASE 6 R3 CAPABILITY TESTS PASSED/);
});

test('the install job has its own capability and its own version floor', () => {
  assert.match(CAPS, /'bitdefender_install' => \['label' => '[^']+', 'platforms' => \['windows'\], 'min_version' => '1\.25\.0'\]/);
  assert.match(
    CAPS,
    /'bitdefender_install' => \['platforms' => \['windows'\], 'capability' => 'bitdefender_install', 'min_agent_version' => '1\.25\.0'\]/,
  );
});

test('the install job never rides a generic execution capability', () => {
  // The job requirement line must name its own capability. If someone ever repoints it at
  // powershell_jobs, winget or lan_scan, an already-deployed agent would instantly become
  // eligible without shipping any installer code.
  const requirement = CAPS.match(/'bitdefender_install' => \['platforms'[^\]]+\]/);
  assert.ok(requirement, 'the bitdefender_install job requirement is missing');
  for (const generic of ['powershell_jobs', 'winget_scan', 'action_winget_install', 'lan_scan', 'action_host_isolate']) {
    assert.ok(!requirement[0].includes(generic), `bitdefender_install must not use ${generic}`);
  }
});

test('deployment cannot be expressed as a generic command payload', () => {
  // Nothing in the deployment library may name a shell, an interpreter or an automation surface.
  for (const forbidden of ['powershell', 'cmd.exe', 'Invoke-', 'shell_exec', 'proc_open', 'automation_template']) {
    assert.ok(!DEPLOY.toLowerCase().includes(forbidden.toLowerCase()),
      `the deployment library must not reference ${forbidden}`);
  }
});

test('only provider evidence can close a deployment', () => {
  // succeeded must be reachable from edr_active and from nothing else. An agent-reported state
  // reaching succeeded would mean "the installer exited 0" was accepted as "the endpoint is
  // protected", which is the exact failure this slice is designed to prevent.
  assert.match(DEPLOY, /'edr_active' => \['succeeded'\]/);
  const forward = DEPLOY.slice(DEPLOY.indexOf('$forward = ['), DEPLOY.indexOf('];', DEPLOY.indexOf('$forward = [')));
  const producers = forward.split('\n').filter((line) => line.includes("'succeeded'"));
  assert.equal(producers.length, 1, `succeeded is reachable from more than one state:\n${producers.join('\n')}`);
  assert.ok(producers[0].includes("'edr_active'"), producers[0]);
});

test('the deploy identity is a third, separately keyed, default-off credential', () => {
  assert.match(CONFIG, /'deploy_enabled'\s*=>\s*false/);
  assert.match(CONFIG, /'deploy_key_id'\s*=>\s*''/);
  assert.match(CONFIG, /'deploy_hmac_secret'\s*=>\s*''/);
  // It must be refused when it collides with either existing identity.
  assert.match(GATEWAY, /\$keyId === \$read\['key_id'\]/);
  assert.match(GATEWAY, /\$keyId === \$actionKeyId/);
  assert.match(GATEWAY, /hash_equals\(\$read\['hmac_secret'\], \$secret\)/);
  assert.match(GATEWAY, /hash_equals\(\$actionSecret, \$secret\)/);
});

test('deployment requires an administrator, not a technician', () => {
  assert.match(DEPLOY, /=== 'admin'/);
  assert.ok(!/'tech'/.test(DEPLOY.slice(DEPLOY.indexOf('function bd_deploy_role_allowed'), DEPLOY.indexOf('function bd_deploy_states'))),
    'the role gate must not admit technicians');
});

test('no installer link may be persisted, rendered or logged by the portal', () => {
  // The link exists in exactly one function's return value. Nothing may write it anywhere.
  const linkFn = GATEWAY.slice(GATEWAY.indexOf('function mp_security_gateway_installation_link'));
  for (const sink of ['audit(', '$_SESSION', 'error_log', 'file_put_contents', 'INSERT', 'UPDATE ']) {
    assert.ok(!linkFn.includes(sink), `the installation link function must not reach ${sink}`);
  }
  // And the deployment library, which is what the page and API share, never handles one at all.
  assert.ok(!/installation_link/.test(DEPLOY),
    'the deployment library must never touch an installation link');
});

test('the package catalogue can never carry an installation link', () => {
  assert.match(GATEWAY, /function mp_security_gateway_contains_installation_link/);
  const readPackages = GATEWAY.slice(
    GATEWAY.indexOf('function mp_security_gateway_read_packages'),
    GATEWAY.indexOf('function mp_security_gateway_installation_link'),
  );
  assert.ok(readPackages.includes('mp_security_gateway_contains_installation_link'),
    'the catalogue read must assert no link is present');
});

test('agent-reported outcomes are a closed vocabulary that can never carry free text', () => {
  assert.match(DEPLOY, /function bd_deploy_outcome_code/);
  assert.match(DEPLOY, /in_array\(\$value, bd_deploy_outcome_codes\(\), true\)\s*\n?\s*\?\s*\$value\s*\n?\s*:\s*'unknown_error'/);
});
