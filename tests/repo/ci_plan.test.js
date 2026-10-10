'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const { SCOPES, classify, parsePaths, makePlan, selected } = require('../../tools/ci/plan');
const HEAD = 'a'.repeat(40), BASE = 'b'.repeat(40);
const all = plan => assert.ok(SCOPES.every(k => plan[k] === true));
const only = (files, scopes) => {
  const plan = classify(files, HEAD);
  assert.deepEqual(SCOPES.filter(k => plan[k]), scopes);
};
test('documentation and release evidence run static checks without native or migration work', () => {
  only(['docs/MILEPOST_PRODUCT_ROADMAP.md', 'README.md', 'NEXT.md', 'DEPLOYMENT.md', 'CLAUDE.md', 'agent/signing/README.md', 'tests/repo/production_evidence.json'], []);
});

test('known private signing and fixed PHP controllers retain their affected proofs', () => {
  only(['.github/workflows/sign-private-acceptance.yml'], ['windows']);
  only(['agent/signing/private-acceptance-allowlist.json'], ['windows']);
  only(['agent/signing/Test-PrivateAcceptanceCandidate.ps1'], ['windows']);
  for (const file of [
    '.github/workflows/deploy-manual-admin-backend.yml',
    '.github/workflows/deploy-launch-freshness-backend.yml',
    'tests/repo/westy_12613_backend_deployment.test.js',
    'tests/repo/manual_admin_backend_deploy.test.js',
    'tests/repo/launch_freshness_backend_deploy.test.js',
  ]) only([file], ['portal', 'deploy']);
  only(['.github/workflows/deploy-manual-admin-backend.yml', 'agent/WestyDesktop/Program.cs'], ['portal', 'windows', 'deploy']);
  // New controllers and unreviewed test dependencies must never inherit this exception.
  all(classify(['.github/workflows/deploy-new-backend.yml']));
  all(classify(['.github/workflows/deploy-westy-12614-backend.yml']));
  all(classify(['tests/repo/new_backend_deploy.test.js']));
});
test('ordinary UI and server changes retain portal checks', () => {
  only(['portal/public/home.php', 'portal/public/assets/css/app.css'], ['portal']);
  only(['portal/lib/tenancy.php', 'portal/cron/alerts.php'], ['portal']);
});
test('each native agent and realtime have separate scopes', () => {
  only(['agent/EightWestAgent/Worker.cs'], ['windows']);
  only(['agent-mac/main.go'], ['mac']);
  only(['agent-linux/main.go'], ['linux']);
  only(['realtime/backend/src/server.js'], ['realtime']);
});

test('catalog recipes retain the actual Windows cleanup boundary proof', () => {
  for (const file of ['portal/lib/script_catalog.php', 'portal/tests/system_temp_recipe_test.ps1', 'portal/lib/customer_device_recipes.php', 'portal/tests/customer_health_wire_test.ps1']) {
    only([file], ['portal', 'windows']);
  }
});
test('installer/bootstrap/API changes retain all native compatibility proofs', () => {
  for (const file of ['portal/lib/immutable_installer.php', 'portal/resources/immutable_installer_bootstrap.ps1', 'portal/tests/ImmutableInstallerBootstrap.Tests.ps1', 'portal/public/api/heartbeat.php', 'portal/public/mac-install.php', 'portal/public/linux-install.php', 'portal/lib/capabilities.php']) {
    only([file], ['portal', 'windows', 'mac', 'linux']);
  }
});
test('deployment and SQL changes retain every simulated deployment and database proof', () => {
  for (const file of ['tools/deploy/lib.sh', 'tools/deploy/tests/run_scenarios.sh', 'portal/db/migrations/example.sql']) only([file], ['portal', 'deploy']);
});
test('shared workflows, scripts, test code and dependency manifests force full validation', () => {
  for (const file of ['.github/workflows/ci.yml', 'tools/ci/plan.js', 'tests/repo/_helpers.js', 'scripts/new-tool.sh', 'portal/config/config.sample.php', 'realtime/deploy/docker-compose.snippet.yml', 'agent-mac/go.mod', 'realtime/backend/package-lock.json', '.gitattributes', 'unknown/new.file']) all(classify([file]));
});
test('NUL-delimited deleted and renamed paths preserve both scopes without a 300-file limit', () => {
  only(parsePaths('agent-mac/old.go\0agent-linux/new.go\0'), ['mac', 'linux']);
  only(parsePaths('agent/removed.cs\0'), ['windows']);
  all(classify([...Array(350).fill('docs/a.md'), 'unknown/deleted.file']));
  assert.throws(() => parsePaths('truncated'));
  for (const file of ['docs/../agent/main.go', '\\agent\\main.go', 'docs/a\nb.md', '/docs/x.md', '']) all(classify([file]));
});
function run(options = {}) {
  const calls = [];
  const env = { GITHUB_ACTIONS: 'true', GITHUB_SHA: HEAD, GITHUB_EVENT_NAME: 'push', GITHUB_REF: 'refs/heads/main', ...options.env };
  const plan = makePlan(env, () => {
    if (options.eventError) throw new Error('bad event');
    return options.event || { before: 'c'.repeat(40), pull_request: { base: { sha: BASE } } };
  }, args => {
    calls.push(args);
    if (options.gitError || (args[0] === 'merge-base' && options.nonAncestor)) return { ok: false };
    return { ok: true, out: args[0] === 'diff' ? (options.diff ?? 'docs/a.md\0') : BASE };
  }, () => {
    if (options.apiError) throw new Error('unavailable');
    return options.runs ?? [{ head_sha: BASE, event: 'push', head_branch: 'main', status: 'completed', conclusion: 'success' }];
  });
  return { plan, calls };
}
test('push compares against a successful ancestor, never just the preceding unverified push', () => {
  const { plan, calls } = run();
  assert.equal(plan.base, BASE);
  assert.deepEqual(calls.at(-1), ['diff', '--no-renames', '--name-only', '-z', BASE, HEAD]);
  all(run({ diff: '.github/workflows/ci.yml\0' }).plan);
});
test('PR selection uses the actual merge-ref base without consulting action history', () => {
  const { plan } = run({ env: { GITHUB_EVENT_NAME: 'pull_request' }, apiError: true, diff: 'agent-linux/main.go\0' });
  assert.equal(plan.base, BASE);
  assert.equal(plan.linux, true);
  assert.equal(plan.windows, false);
});
test('a newer failed, cancelled or pending run revokes older success for the same commit', () => {
  const prior = { head_sha: BASE, event: 'push', head_branch: 'main', status: 'completed', conclusion: 'success' };
  for (const conclusion of ['failure', 'cancelled', null]) {
    const newer = { ...prior, conclusion, status: conclusion === null ? 'in_progress' : 'completed' };
    all(run({ runs: [newer, prior] }).plan);
    const older = { ...prior, head_sha: 'd'.repeat(40) };
    assert.equal(run({ runs: [newer, prior, older] }).plan.base, older.head_sha);
  }
});
test('manual, unavailable, malformed, nonancestor, failed or cancelled history run everything', () => {
  for (const options of [
    { env: { GITHUB_EVENT_NAME: 'workflow_dispatch' } }, { env: { GITHUB_ACTIONS: 'false' } },
    { apiError: true }, { eventError: true }, { gitError: true }, { nonAncestor: true }, { runs: [] },
    { runs: [{ head_sha: BASE, event: 'push', head_branch: 'main', status: 'completed', conclusion: 'failure' }] },
    { runs: [{ head_sha: BASE, event: 'push', head_branch: 'main', status: 'completed', conclusion: 'cancelled' }] },
    { env: { GITHUB_SHA: 'bad' } }, { diff: 'unterminated' },
    { env: { GITHUB_EVENT_NAME: 'pull_request' }, event: { pull_request: { base: { sha: '0'.repeat(40) } } } },
  ]) all(run(options).plan);
});
test('only a valid plan bound to this exact CI commit may omit a scenario', () => {
  const env = { GITHUB_ACTIONS: 'true', GITHUB_SHA: HEAD, MILEPOST_CI_PLAN: JSON.stringify(classify(['docs/a.md'], HEAD)) };
  assert.equal(selected('deploy', env), false);
  for (const change of [{ GITHUB_ACTIONS: 'false' }, { GITHUB_SHA: BASE }, { MILEPOST_CI_PLAN: '{}' }, { MILEPOST_CI_PLAN: 'bad' }]) assert.equal(selected('deploy', { ...env, ...change }), true);
  assert.throws(() => selected('unexpected', env));
});
