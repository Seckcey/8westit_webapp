'use strict';

/**
 * Private runtime isolation renderer — adversarial offline tests (T-20261013-05).
 *
 * Pure Node: no PHP, shell, service, network or privileged operation. Candidates render only into the OS
 * temporary directory, and the repository tree is hashed before and after to prove it is never written.
 * Passing here proves the renderer's input contract, not deployed isolation: every runtime fact stays open.
 */

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const crypto = require('node:crypto');
const { execFileSync } = require('node:child_process');
const { pathToFileURL } = require('node:url');

const { REPO_ROOT } = require('./_helpers');

const TOOL_DIR = path.join(REPO_ROOT, 'tools', 'deploy', 'runtime-isolation');
const RENDERER = path.join(TOOL_DIR, 'render.mjs');
const load = () => import(pathToFileURL(RENDERER).href);

const CRON_SCRIPTS = fs.readdirSync(path.join(REPO_ROOT, 'portal', 'cron')).filter((f) => f.endsWith('.php')).sort();
const ROOT_CONTROLLERS = ['snmp_health_pilot.php'].filter((s) => CRON_SCRIPTS.includes(s));
const OPERATOR_CLI = ['managed_customer_operator.php', 'snmp_pilot_provision.php', 'suite_integration_inspect.php', 'tenancy_pool_preflight.php']
  .filter((s) => CRON_SCRIPTS.includes(s));

function sampleInput() {
  const unrouted = new Set([...ROOT_CONTROLLERS, ...OPERATOR_CLI]);
  return {
    schema: 'eightwest-runtime-isolation-input-v1',
    app: 'milepost',
    identity: { user: 'eightwest-milepost', group: 'eightwest-milepost', uid: 1601, gid: 1601, supplementaryGroups: [] },
    frontend: { user: 'www-data', group: 'www-data', uid: 33, gid: 33, supplementaryGroups: [], phpModule: 'absent' },
    deployOwner: { user: 'mpdeploy', uid: 1001 },
    code: { owner: 'mpdeploy', group: 'eightwest-milepost', dirMode: '0750', fileMode: '0640' },
    paths: {
      appRoot: '/srv/8west/apps/milepost/current',
      documentRoot: '/srv/8west/apps/milepost/current/public',
      deployState: '/srv/8west/apps/milepost/deploy-state',
      state: '/var/lib/8west-php/milepost',
      sessions: '/var/lib/8west-php/milepost/sessions',
      tmp: '/var/lib/8west-php/milepost/tmp',
      cache: '/var/cache/8west/milepost',
    },
    fpm: { listen: '/run/8west-php-milepost/fpm.sock', listenOwner: 'root', listenGroup: 'www-data', listenMode: '0660', maxChildren: 4 },
    siblings: [
      { app: 'safeharbor', user: 'eightwest-safeharbor', group: 'eightwest-safeharbor', uid: 1602, gid: 1602, listen: '/run/8west-php-safeharbor/fpm.sock', listenGroup: 'www-data', listenMode: '0660', evidence: 'declared' },
      { app: 'id', user: 'eightwest-id', group: 'eightwest-id', uid: 1603, gid: 1603, listen: '/run/8west-php-id/fpm.sock', listenGroup: 'www-data', listenMode: '0660', evidence: 'declared' },
      { app: 'website', user: 'eightwest-website', group: 'eightwest-website', uid: 1604, gid: 1604, listen: '/run/8west-php-website/fpm.sock', listenGroup: 'www-data', listenMode: '0660', evidence: 'unverified' },
    ],
    handlers: [
      { serverName: 'support.8westit.com', port: 80, documentRoot: '/srv/8west/apps/milepost/current/public', php: 'fpm' },
      { serverName: 'support.8westit.com', port: 443, documentRoot: '/srv/8west/apps/milepost/current/public', php: 'fpm' },
    ],
    cron: CRON_SCRIPTS.filter((s) => !unrouted.has(s)).map((script) => ({ script, schedule: '* * * * *', user: 'eightwest-milepost', args: [] })),
    unroutedCron: [
      ...ROOT_CONTROLLERS.map((script) => ({ script, reason: 'root-controller' })),
      ...OPERATOR_CLI.map((script) => ({ script, reason: 'manual-operator' })),
    ],
    configReads: [
      { id: 'app-config', status: 'declared', path: '/srv/8west/apps/milepost/current/config/config.php', owner: 'mpdeploy', group: 'eightwest-milepost', mode: '0640' },
      { id: 'suite-jwks-cache', status: 'held', note: 'issuer JWKS cache location belongs to the held cache change' },
      { id: 'suite-revocation-cache', status: 'held' },
    ],
    observed: [],
  };
}

const mutate = (fn) => { const input = sampleInput(); fn(input); return input; };

async function refusal(input, code, options) {
  const { renderArtifacts, RenderError } = await load();
  let caught = null;
  try { renderArtifacts(input, options); } catch (e) { caught = e; }
  assert.ok(caught instanceof RenderError, `expected a RenderError with ${code}, got ${caught && caught.stack}`);
  assert.ok(caught.errors.some((e) => e.startsWith(`${code}:`)), `expected ${code} in:\n${caught.errors.join('\n')}`);
  return caught.errors;
}

const tmp = (prefix) => fs.mkdtempSync(path.join(os.tmpdir(), `mp-runtime-isolation-${prefix}-`));
function trySymlink(target, link, type) {
  try { fs.symlinkSync(target, link, type); return true; } catch (e) { if (['EPERM', 'EACCES', 'ENOSYS'].includes(e.code)) return false; throw e; }
}
function treeDigest(root) {
  const hash = crypto.createHash('sha256');
  const walk = (dir) => {
    for (const entry of fs.readdirSync(dir, { withFileTypes: true }).sort((a, b) => (a.name < b.name ? -1 : 1))) {
      const full = path.join(dir, entry.name);
      hash.update(`${path.relative(root, full)}\0`);
      if (entry.isDirectory()) walk(full);
      else hash.update(fs.readFileSync(full));
    }
  };
  walk(root);
  return hash.digest('hex');
}

test('the reviewed sample renders a complete candidate that is never certified', async () => {
  const { renderArtifacts, PROFILE } = await load();
  const { artifacts, facts } = renderArtifacts(sampleInput());
  assert.deepEqual(Object.keys(artifacts).sort(), [
    'apache-milepost.conf', 'cron-milepost.env', 'facts.json', 'manifest.json', 'pool-milepost.conf', 'provision-private-dirs-milepost.sh',
  ]);
  const report = JSON.parse(artifacts['facts.json']);
  assert.equal(report.certified, false);
  assert.equal(report.status, 'offline-candidate-not-installed');
  const ids = new Set(facts.map((f) => f.id));
  for (const [id] of PROFILE.staticFacts) assert.ok(ids.has(id), `per-app compatibility fact ${id} must stay open`);
  for (const id of ['sibling.website.unverified', 'config.suite-jwks-cache.held', 'config.suite-revocation-cache.held', 'observed.unmeasured', 'fpm.raw-fastcgi-proof', 'session.migration']) {
    assert.ok(ids.has(id), `missing unmet fact ${id}`);
  }
  for (const script of [...ROOT_CONTROLLERS, ...OPERATOR_CLI]) assert.ok(ids.has(`cron.${script}.unrouted`), `${script} must be listed as unrouted`);

  const pool = artifacts['pool-milepost.conf'];
  assert.match(pool, /^user = eightwest-milepost$/m);
  assert.match(pool, /^group = eightwest-milepost$/m);
  assert.match(pool, /^listen = \/run\/8west-php-milepost\/fpm\.sock$/m);
  assert.match(pool, /^listen\.owner = root$/m);
  assert.match(pool, /^listen\.group = www-data$/m);
  assert.match(pool, /^listen\.mode = 0660$/m);
  assert.match(pool, /^php_admin_value\[session\.save_path\] = \/var\/lib\/8west-php\/milepost\/sessions$/m);
  assert.match(pool, /^php_admin_value\[upload_tmp_dir\] = \/var\/lib\/8west-php\/milepost\/tmp$/m);
  assert.doesNotMatch(pool, /listen\.acl_/);
  assert.doesNotMatch(pool, /^listen\s*=\s*(?:[0-9[]|localhost)/m);

  const apache = artifacts['apache-milepost.conf'];
  assert.match(apache, /SetHandler "proxy:unix:\/run\/8west-php-milepost\/fpm\.sock\|fcgi:\/\/milepost-fpm\/"/);
  assert.match(apache, /<Directory "\/srv\/8west\/apps\/milepost\/current">\n {4}Require all denied/);
  assert.match(apache, /ProxyFCGISetEnvIf "true" !PHP_ADMIN_VALUE/);
  assert.doesNotMatch(apache, /php_(?:admin_)?(?:value|flag)\b|LoadModule\s+php/);

  const cronLines = artifacts['cron-milepost.env'].split('\n').filter((l) => /^[0-9*]/.test(l));
  assert.equal(cronLines.length, sampleInput().cron.length);
  for (const line of cronLines) assert.match(line, / eightwest-milepost \/usr\/bin\/php \/srv\/8west\/apps\/milepost\/current\/cron\/[a-z0-9_]+\.php$/);
  assert.doesNotMatch(artifacts['cron-milepost.env'], / www-data /);

  const manifest = JSON.parse(artifacts['manifest.json']);
  for (const [name, entry] of Object.entries(manifest)) {
    assert.equal(entry.sha256, crypto.createHash('sha256').update(artifacts[name], 'utf8').digest('hex'), name);
  }
  assert.ok(!('manifest.json' in manifest));
});

test('R2 cold facts stay open and the pool states FPM process control truthfully', async () => {
  const { renderArtifacts } = await load();
  const { artifacts, facts } = renderArtifacts(sampleInput());
  const byId = new Map(facts.map((f) => [f.id, f.detail]));
  for (const id of ['cold.first-transition', 'cold.fpm-process-control', 'cold.accepted-source-inverse',
    'milepost.cold-receiver', 'milepost.cold-metadata-contract']) {
    assert.ok(byId.has(id), `missing open R2 fact ${id}`);
  }
  // The selected R2 contract replaces the universal-zero/120-second first-transition assumptions; it is not claimed.
  assert.match(byId.get('cold.first-transition'), /two planned same-parent pidfd USR1/);
  assert.match(byId.get('cold.first-transition'), /7200-second operation/);
  assert.match(byId.get('cold.first-transition'), /nothing here proves/);
  assert.doesNotMatch(JSON.stringify(facts), /zero-work (?:proven|established)|120-second (?:drain|bound) (?:is|proves)/);
  const report = JSON.parse(artifacts['facts.json']);
  assert.equal(report.certified, false);
  const pool = artifacts['pool-milepost.conf'];
  const global = pool.slice(pool.indexOf('[global]'), pool.indexOf('[milepost]'));
  assert.match(global, /^process_control_timeout = 0$/m, 'explicit 0 in the master [global] section');
  assert.match(global, /^; WARNING: 0 is explicit and is NOT protection\./m);
  assert.match(global, /escalates to terminating them immediately/);
  assert.equal((pool.match(/process_control_timeout/g) || []).length, 1);
  assert.match(pool, /^pm = ondemand$/m);
  assert.match(pool, /^pm\.process_idle_timeout = 20s$/m);
});

// The R2 cold-window adapter phases (tools/deploy/remote_apply.sh cold-*) and their metadata contract are
// exercised by fixed harness scenarios. They need Linux permission bits, GNU stat/install and PHP for the
// release metadata validator, so they run on the Linux CI runner and are an explicit skip elsewhere.
// The harness stands in for the carrier with a private MP_COLD_TEST_ROOT, which the adapter (correctly) refuses for
// EUID 0. Identity-aware lanes: as an ordinary user they run as that user; in the documented ROOT lane the same four
// synthetic stand-ins run NONROOT as `nobody` through util-linux setpriv (a missing setpriv, identity or readable
// checkout FAILS here, never skips), and one more root-only scenario proves real root still refuses the test root.
// Neither lane proves installed root ownership, ACLs, FPM or the 7200-second operation.
const COLD_SCENARIOS = ['cold_adapter_full_cycle', 'cold_adapter_inverse_restores_exact',
  'cold_adapter_inverse_preserves_changed_created_leaf', 'cold_adapter_refusals'];
const HARNESS = path.join(REPO_ROOT, 'tools/deploy/tests/run_scenarios.sh');
const SETPRIV = '/usr/bin/setpriv';
const NOBODY = 65534;
const rootLane = process.platform === 'linux' && process.getuid() === 0;
const asNobody = [`--reuid=${NOBODY}`, `--regid=${NOBODY}`, '--clear-groups', '--'];
function runScenario(scenario, { nonroot }) {
  const env = nonroot ? { ...process.env, TMPDIR: '/tmp', HOME: '/nonexistent' } : process.env;
  const [program, args] = nonroot ? [SETPRIV, [...asNobody, 'bash', HARNESS, scenario]] : ['bash', [HARNESS, scenario]];
  try {
    return execFileSync(program, args, { cwd: REPO_ROOT, encoding: 'utf8', timeout: 120000, env });
  } catch (e) {
    return assert.fail(`scenario ${scenario} failed (exit ${e.status}):\n${e.stdout || ''}\n${e.stderr || ''}`);
  }
}
for (const scenario of COLD_SCENARIOS) {
  test(`cold window adapter: ${scenario}`, { skip: process.platform !== 'linux' && 'Linux only: cold adapter metadata cannot be proven on this host' }, (t) => {
    if (rootLane) {
      assert.ok(fs.existsSync(SETPRIV), 'root lane: util-linux setpriv is required to run the nonroot stand-in; a missing one is not a pass');
      for (const probe of [['id', '-un'], ['id', '-gn'], ['test', '-r', HARNESS]]) {
        assert.doesNotThrow(() => execFileSync(SETPRIV, [...asNobody, ...probe], { stdio: 'ignore' }),
          `root lane: the nonroot identity ${NOBODY} must resolve and read the checkout (${probe.join(' ')})`);
      }
      t.diagnostic(`root lane: running the synthetic nonroot carrier stand-in as uid ${NOBODY} via setpriv`);
    }
    const out = runScenario(scenario, { nonroot: rootLane });
    assert.match(out, new RegExp(`^SCENARIO ${scenario}: PASS$`, 'm'), 'a skip-as-pass line is not a pass here');
  });
}
test('cold window adapter: real root never honors the harness test root (root lane)', { skip: !rootLane && 'root lane only: this proves the EUID 0 refusal; it is run by the documented root invocation' }, () => {
  const out = runScenario('cold_adapter_root_refuses_test_root', { nonroot: false });
  assert.match(out, /^SCENARIO cold_adapter_root_refuses_test_root: PASS$/m);
});

test('rendering is deterministic and independent of input ordering', async () => {
  const { renderArtifacts } = await load();
  const first = renderArtifacts(sampleInput()).artifacts;
  const second = renderArtifacts(sampleInput()).artifacts;
  assert.deepEqual(second, first);

  const permuted = sampleInput();
  for (const key of ['siblings', 'handlers', 'cron', 'unroutedCron', 'configReads']) permuted[key].reverse();
  const reordered = Object.fromEntries(Object.entries(permuted).reverse().map(([k, v]) => [k, v && typeof v === 'object' && !Array.isArray(v) ? Object.fromEntries(Object.entries(v).reverse()) : v]));
  assert.deepEqual(renderArtifacts(reordered).artifacts, first);

  const changed = renderArtifacts(mutate((i) => { i.fpm.maxChildren = 5; })).artifacts;
  assert.notEqual(JSON.parse(changed['facts.json']).inputSha256, JSON.parse(first['facts.json']).inputSha256);
  for (const text of Object.values(first)) assert.doesNotMatch(text, /\r/);
});

test('malicious paths are refused: traversal, unsafe shapes, broad roots, shared temp and code overlap', async () => {
  const cases = [
    ['path.traversal', (i) => { i.paths.sessions = '/var/lib/8west-php/milepost/../safeharbor/sessions'; }],
    ['path.traversal', (i) => { i.paths.tmp = '/var/lib/8west-php/milepost/./tmp'; }],
    ['path.unsafe', (i) => { i.paths.tmp = 'var/lib/8west-php/milepost/tmp'; }],
    ['path.unsafe', (i) => { i.paths.tmp = '/var/lib/8west-php/milepost/tmp/'; }],
    ['path.unsafe', (i) => { i.paths.tmp = '/var/lib/8west-php//milepost/tmp'; }],
    ['path.unsafe', (i) => { i.paths.tmp = "/var/lib/8west-php/milepost/t'mp"; }],
    ['path.unsafe', (i) => { i.paths.tmp = '/var/lib/8west-php/milepost/tmp\nExecStart=/bin/sh'; }],
    ['path.unsafe', (i) => { i.paths.tmp = '/var/lib/8west-php/milepost/$(id)'; }],
    ['path.type', (i) => { i.paths.tmp = ['/var/lib/8west-php/milepost/tmp']; }],
    ['path.broad', (i) => { i.paths.state = '/var/lib'; }],
    ['path.broad', (i) => { i.paths.cache = '/var/cache/8west'; }],
    ['path.broad', (i) => { i.paths.sessions = '/tmp'; }],
    ['path.broad', (i) => { i.paths.appRoot = '/srv/8west'; }],
    ['path.broad', (i) => { i.paths.deployState = '/'; }],
    ['path.private-prefix', (i) => { i.paths.sessions = '/var/lib/php/sessions'; }],
    ['path.private-prefix', (i) => { i.paths.sessions = '/var/lib/8west-php/safeharbor/sessions'; }],
    ['path.private-prefix', (i) => { i.paths.cache = '/var/cache/8west/shared'; }],
    ['path.shared-tmp', (i) => { i.paths.tmp = '/tmp/milepost'; }],
    ['path.private-inside-code', (i) => { i.paths.tmp = '/srv/8west/apps/milepost/current/tmp'; }],
    ['path.duplicate', (i) => { i.paths.tmp = i.paths.sessions; }],
    ['path.private-tree', (i) => { i.paths.tmp = '/var/lib/8west-php/milepost/php/tmp'; }],
    ['paths.app-root', (i) => { i.paths.appRoot = '/srv/8west/apps/milepost/releases/1'; i.paths.documentRoot = '/srv/8west/apps/milepost/releases/1/public'; }],
    ['paths.document-root', (i) => { i.paths.documentRoot = '/srv/8west/apps/milepost/current'; }],
    ['paths.state-inside-code', (i) => { i.paths.deployState = '/srv/8west/apps/milepost/current/deploy-state'; }],
  ];
  for (const [code, fn] of cases) await refusal(mutate(fn), code);
});

test('UID and GID inputs are type-, range- and uniqueness-checked', async () => {
  const cases = [
    ['identity.id-type', (i) => { i.identity.uid = '1601'; }],
    ['identity.id-type', (i) => { i.identity.uid = true; }],
    ['identity.id-type', (i) => { i.identity.gid = 1601.5; }],
    ['identity.id-type', (i) => { i.identity.gid = null; }],
    ['identity.root', (i) => { i.identity.uid = 0; }],
    ['identity.root', (i) => { i.identity.gid = 0; }],
    ['identity.nobody', (i) => { i.identity.uid = 65534; }],
    ['identity.id-range', (i) => { i.identity.uid = -1; }],
    ['identity.id-range', (i) => { i.identity.uid = 70000; }],
    ['identity.id-range', (i) => { i.identity.uid = 33; }],
    ['identity.name', (i) => { i.identity.user = 'www-data'; }],
    ['identity.name', (i) => { i.identity.group = 'eightwest-milepost-shared'; }],
    ['identity.name', (i) => { i.identity.user = 'Eightwest-Milepost'; }],
    ['identity.supplementary-group', (i) => { i.identity.supplementaryGroups = ['www-data']; }],
    ['identity.supplementary-group', (i) => { i.identity.supplementaryGroups = ['eightwest-safeharbor']; }],
    ['code.runtime-owned', (i) => { i.deployOwner.uid = 1601; }],
    ['schema.unknown-key', (i) => { i.identity.home = '/home/eightwest-milepost'; }],
    ['schema.missing-key', (i) => { delete i.identity.gid; }],
  ];
  for (const [code, fn] of cases) await refusal(mutate(fn), code);
});

test('socket inputs cannot expose the FPM master to siblings, workers or every local user', async () => {
  const cases = [
    ['fpm.tcp-listener', (i) => { i.fpm.listen = '127.0.0.1:9000'; }],
    ['fpm.tcp-listener', (i) => { i.fpm.listen = '[::1]:9000'; }],
    ['fpm.tcp-listener', (i) => { i.fpm.listen = 9000; }],
    ['fpm.socket-path', (i) => { i.fpm.listen = '/run/php/php8.3-fpm.sock'; }],
    ['fpm.socket-path', (i) => { i.fpm.listen = '/run/8west-php-safeharbor/fpm.sock'; }],
    ['fpm.socket-owner', (i) => { i.fpm.listenOwner = 'eightwest-milepost'; }],
    ['fpm.socket-app-group', (i) => { i.fpm.listenGroup = 'eightwest-milepost'; }],
    ['fpm.socket-sibling-group', (i) => { i.fpm.listenGroup = 'eightwest-safeharbor'; }],
    ['fpm.socket-group', (i) => { i.fpm.listenGroup = 'adm'; }],
    ['fpm.socket-world', (i) => { i.fpm.listenMode = '0666'; }],
    ['fpm.socket-world', (i) => { i.fpm.listenMode = '0777'; }],
    ['fpm.socket-mode', (i) => { i.fpm.listenMode = '0600'; }],
    ['mode.format', (i) => { i.fpm.listenMode = 660; }],
    ['fpm.acl-override', (i) => { i.fpm.listenAclUsers = 'www-data,eightwest-safeharbor'; }],
    ['fpm.max-children', (i) => { i.fpm.maxChildren = 0; }],
  ];
  for (const [code, fn] of cases) await refusal(mutate(fn), code);
});

test('same-UID, sibling and frontend exposure fail the boundary', async () => {
  const cases = [
    ['identity.shared-uid', (i) => { i.frontend.uid = 1601; }],
    ['identity.shared-uid', (i) => { i.frontend.user = 'eightwest-milepost'; }],
    ['identity.shared-gid', (i) => { i.frontend.gid = 1601; }],
    ['identity.shared-uid', (i) => { i.siblings[0].uid = 1601; }],
    ['identity.shared-gid', (i) => { i.siblings[1].gid = 1601; }],
    ['sibling.frontend-uid', (i) => { i.siblings[0].uid = 33; i.siblings[0].user = 'www-data'; }],
    ['sibling.shared-socket', (i) => { i.siblings[0].listen = '/run/8west-php-milepost/fpm.sock'; }],
    ['sibling.socket-reachable', (i) => { i.siblings[0].listenGroup = 'eightwest-milepost'; }],
    ['sibling.socket-reachable', (i) => { i.siblings[2].listenMode = '0666'; }],
    ['sibling.self', (i) => { i.siblings[0].app = 'milepost'; }],
    ['sibling.duplicate', (i) => { i.siblings[1].app = 'safeharbor'; }],
    ['frontend.app-group-member', (i) => { i.frontend.supplementaryGroups = ['eightwest-milepost']; }],
    ['frontend.app-group-member', (i) => { i.frontend.supplementaryGroups = ['eightwest-id']; }],
    ['frontend.mod-php', (i) => { i.frontend.phpModule = 'loaded'; }],
    ['handler.mod-php', (i) => { i.handlers[0].php = 'mod_php'; }],
    ['handler.cross-root', (i) => { i.handlers.push({ serverName: 'safeharbor.8westit.com', port: 443, documentRoot: '/srv/8west/apps/safeharbor/current/public', php: 'fpm' }); }],
  ];
  for (const [code, fn] of cases) await refusal(mutate(fn), code);

  const { renderArtifacts } = await load();
  const unverified = renderArtifacts(mutate((i) => { i.frontend.phpModule = 'unverified'; }));
  assert.ok(unverified.facts.some((f) => f.id === 'frontend.php-module-unverified'));
  const lonely = renderArtifacts(mutate((i) => { i.siblings = []; }));
  assert.ok(lonely.facts.some((f) => f.id === 'siblings.none-declared'));
  const offGroup = renderArtifacts(mutate((i) => { i.siblings[1].listenGroup = 'eightwest-id'; }));
  assert.ok(offGroup.facts.some((f) => f.id === 'sibling.id.socket-group'));
});

test('ownership and mode invariants keep code read-only and config app-only', async () => {
  const cfg = (patch) => (i) => { Object.assign(i.configReads[0], patch); };
  const cases = [
    ['code.runtime-owned', (i) => { i.code.owner = 'eightwest-milepost'; }],
    ['code.owner', (i) => { i.code.owner = 'ubuntu'; }],
    ['code.frontend-group', (i) => { i.code.group = 'www-data'; }],
    ['code.group', (i) => { i.code.group = 'mpdeploy'; }],
    ['code.writable', (i) => { i.code.dirMode = '0770'; }],
    ['code.writable', (i) => { i.code.fileMode = '0660'; }],
    ['code.writable', (i) => { i.code.fileMode = '0666'; }],
    ['code.world-access', (i) => { i.code.dirMode = '0755'; }],
    ['code.world-access', (i) => { i.code.fileMode = '0644'; }],
    ['code.mode', (i) => { i.code.dirMode = '2750'; }],
    ['mode.format', (i) => { i.code.fileMode = 'rw-r-----'; }],
    ['config.runtime-writable', cfg({ owner: 'eightwest-milepost' })],
    ['config.owner', cfg({ owner: 'ubuntu' })],
    ['config.frontend-readable', cfg({ group: 'www-data' })],
    ['config.group', cfg({ group: 'mpdeploy' })],
    ['config.world-readable', cfg({ mode: '0644' })],
    ['config.writable', cfg({ mode: '0660' })],
    ['config.mode', cfg({ mode: '0600' })],
    ['config.path', cfg({ path: '/srv/8west/apps/milepost/current/config/other.php' })],
    ['config.public', (i) => { i.configReads.push({ id: 'public-config', status: 'declared', path: '/srv/8west/apps/milepost/current/public/config.php', owner: 'mpdeploy', group: 'eightwest-milepost', mode: '0640' }); }],
  ];
  for (const [code, fn] of cases) await refusal(mutate(fn), code);

  const { renderArtifacts } = await load();
  const script = renderArtifacts(sampleInput()).artifacts['provision-private-dirs-milepost.sh'];
  assert.match(script, /^ensure_private_tree '\/var\/lib\/8west-php\/milepost' 'sessions' 'tmp'$/m, 'the state tree and its children must be provisioned private');
  assert.match(script, /^ensure_private_tree '\/var\/cache\/8west\/milepost'$/m, 'the cache tree must be provisioned private');
  assert.doesNotMatch(script, /ensure_private_dir/);
  assert.match(script, /install -d -o "\$APP_UID" -g "\$APP_GID" -m 0700/);
  assert.match(script, /"\$APP_UID:\$APP_GID:700:directory"/);
  assert.match(script, /verify_config '\/srv\/8west\/apps\/milepost\/current\/config\/config\.php' 1001 1601 640/);
  assert.match(script, /"\$DEPLOY_UID:\$APP_GID:750:directory"/);
  const tree = codeTreeFunction(script);
  assert.match(tree, /code_hit "[^"]+" ! -uid "\$DEPLOY_UID"$/m, 'every descendant owner is checked');
  assert.match(tree, /code_hit "[^"]+" ! -gid "\$APP_GID"$/m, 'every descendant group is checked');
  assert.match(tree, /code_hit "[^"]+" -type d ! -perm 750$/m, 'every descendant directory mode is exact');
  assert.match(tree, /code_hit "[^"]+" -type f ! -perm 640$/m, 'every file mode is exact');
  assert.match(tree, /-type l -o ! \\\( -type d -o -type f \\\)/, 'symlinks and special files are refused');
  assert.match(tree, /^ {4}printf 'UNVERIFIED extended ACLs/m, 'ACLs are reported as uninspected, never passed');
});

/** The rendered helper functions that verify_code_tree needs, so Linux fixtures run the shipped bytes. */
function codeTreeFunction(script) {
  return ['fail', 'meta', 'code_hit', 'verify_code_tree'].map((name) => {
    const m = new RegExp(`^${name}\\(\\) \\{(?:.*\\}$|[\\s\\S]*?^\\}$)`, 'm').exec(script);
    assert.ok(m, `rendered provisioning script defines ${name}()`);
    return m[0];
  }).join('\n');
}

test('Linux fixtures: verify_code_tree checks every descendant owner, group, type and mode', async (t) => {
  if (process.platform !== 'linux') {
    t.skip('Linux only: POSIX owner/group/mode fixtures cannot run here, so nothing about tree metadata is proven on this host');
    return;
  }
  const { renderArtifacts } = await load();
  const functions = codeTreeFunction(renderArtifacts(sampleInput()).artifacts['provision-private-dirs-milepost.sh']);
  const uid = process.getuid();
  const gid = process.getgid();
  const otherGid = process.getgroups().find((g) => g !== gid);
  const root = uid === 0;

  const build = () => {
    const base = tmp('tree');
    const app = path.join(base, 'current');
    for (const d of ['', 'public', 'portal', 'portal/lib', 'portal/lib/deep']) {
      fs.mkdirSync(path.join(app, d), { recursive: true });
      fs.chmodSync(path.join(app, d), 0o750);
    }
    for (const f of ['public/index.php', 'portal/lib/a.php', 'portal/lib/deep/b.php']) {
      fs.writeFileSync(path.join(app, f), '<?php\n');
      fs.chmodSync(path.join(app, f), 0o640);
    }
    return { base, app };
  };
  const run = (app) => {
    const harness = [
      'set -euo pipefail', 'export LC_ALL=C',
      `readonly APP_ROOT='${app}'`, `readonly DEPLOY_UID=${uid}`, `readonly APP_GID=${gid}`, 'readonly APP_UID=1601',
      'failures=0', functions, 'verify_code_tree', 'printf "FAILURES %d\\n" "$failures"',
    ].join('\n');
    return execFileSync('bash', ['-c', harness], { encoding: 'utf8' });
  };
  const expectMismatch = async (label, mutateTree, rel, why) => {
    const { base, app } = build();
    try {
      mutateTree(app);
      const out = run(app);
      assert.doesNotMatch(out, /^FAILURES 0$/m, `${label} must not pass:\n${out}`);
      const hit = out.split('\n').find((l) => l.startsWith('MISMATCH ') && l.includes(path.join(app, rel)) && l.includes(why));
      assert.ok(hit, `${label}: expected a mismatch at ${rel} containing "${why}" in:\n${out}`);
    } finally {
      fs.rmSync(base, { recursive: true, force: true });
    }
  };

  const clean = build();
  try {
    const out = run(clean.app);
    assert.match(out, /^FAILURES 0$/m, `a compliant fixture tree must pass:\n${out}`);
    assert.match(out, /^UNVERIFIED extended ACLs under /m);
  } finally {
    fs.rmSync(clean.base, { recursive: true, force: true });
  }

  const dirMode = 'is a directory whose mode is not exactly 750';
  const fileMode = 'is a file whose mode is not exactly 640';
  await expectMismatch('world-traversable descendant directory', (a) => fs.chmodSync(path.join(a, 'portal/lib/deep'), 0o755), 'portal/lib/deep', dirMode);
  await expectMismatch('group-writable descendant directory', (a) => fs.chmodSync(path.join(a, 'public'), 0o770), 'public', dirMode);
  await expectMismatch('owner-only descendant directory', (a) => fs.chmodSync(path.join(a, 'portal/lib'), 0o700), 'portal/lib', dirMode);
  await expectMismatch('setgid descendant directory', (a) => fs.chmodSync(path.join(a, 'portal'), 0o2750), 'portal', dirMode);
  await expectMismatch('world-readable deep file', (a) => fs.chmodSync(path.join(a, 'portal/lib/deep/b.php'), 0o644), 'portal/lib/deep/b.php', fileMode);
  await expectMismatch('group-writable file', (a) => fs.chmodSync(path.join(a, 'portal/lib/a.php'), 0o660), 'portal/lib/a.php', fileMode);
  await expectMismatch('executable file', (a) => fs.chmodSync(path.join(a, 'public/index.php'), 0o750), 'public/index.php', fileMode);
  await expectMismatch('descendant symlink', (a) => fs.symlinkSync('/etc/passwd', path.join(a, 'portal/lib/deep/link.php')), 'portal/lib/deep/link.php', 'is a symlink or not a regular file');
  await expectMismatch('descendant FIFO', (a) => execFileSync('mkfifo', ['-m', '0640', path.join(a, 'portal/lib/pipe')]), 'portal/lib/pipe', 'is a symlink or not a regular file');

  if (otherGid === undefined) {
    t.diagnostic('no supplementary group is available, so the foreign-group descendant fixtures did not run');
  } else {
    await expectMismatch('foreign-group 0640 descendant file', (a) => fs.chownSync(path.join(a, 'portal/lib/deep/b.php'), uid, otherGid), 'portal/lib/deep/b.php', 'is not grouped to the app gid');
    await expectMismatch('foreign-group descendant directory', (a) => fs.chownSync(path.join(a, 'portal/lib/deep'), uid, otherGid), 'portal/lib/deep', 'is not grouped to the app gid');
  }
  if (!root) {
    t.diagnostic('not running as root, so the foreign-owner and sibling-owned descendant fixtures did not run');
  } else {
    await expectMismatch('runtime-owned descendant file', (a) => fs.chownSync(path.join(a, 'portal/lib/a.php'), 1601, gid), 'portal/lib/a.php', 'is not owned by the deploy uid');
    await expectMismatch('sibling-owned and sibling-grouped 0640 file', (a) => fs.chownSync(path.join(a, 'public/index.php'), 1602, 1602), 'public/index.php', 'is not owned by the deploy uid');
    await expectMismatch('sibling-grouped 0640 file', (a) => fs.chownSync(path.join(a, 'public/index.php'), uid, 1602), 'public/index.php', 'is not grouped to the app gid');
    await expectMismatch('foreign-owned descendant directory', (a) => fs.chownSync(path.join(a, 'portal'), 1602, gid), 'portal', 'is not owned by the deploy uid');
  }
});

/** The rendered private-tree functions, so the Linux race fixtures run the shipped bytes. */
function privateTreeFunctions(script) {
  return ['fail', 'meta', 'protected_chain', 'ensure_private_tree'].map((name) => {
    const m = new RegExp(`^${name}\\(\\) \\{(?:.*\\}$|[\\s\\S]*?^\\}$)`, 'm').exec(script);
    assert.ok(m, `rendered provisioning script defines ${name}()`);
    return m[0];
  }).join('\n');
}

/** A directory whose whole ancestor chain is root-owned without group/other write, as protected_chain requires. */
function protectedFixtureParent() {
  for (const candidate of ['/run', '/var/lib']) {
    let ok = true;
    for (let d = candidate; ; d = path.dirname(d)) {
      let st;
      try { st = fs.lstatSync(d); } catch { ok = false; break; }
      if (!st.isDirectory() || st.uid !== 0 || (st.mode & 0o022)) { ok = false; break; }
      if (d === '/') break;
    }
    if (ok) return candidate;
  }
  return null;
}

test('Linux fixtures: private trees are created root-only, never inside an app-writable directory, under a symlink swap', async (t) => {
  if (process.platform !== 'linux' || process.getuid() !== 0) {
    t.skip('Linux root only: the race fixtures need real ownership changes, so nothing about the private-directory race is proven on this host');
    return;
  }
  const SETPRIV = '/usr/bin/setpriv';
  const parent = protectedFixtureParent();
  assert.ok(fs.existsSync(SETPRIV), 'util-linux setpriv is required to act as the app UID; a missing attacker is not a pass');
  assert.ok(parent, 'a root-owned, non-writable fixture parent (/run or /var/lib) is required');
  const { renderArtifacts } = await load();
  const functions = privateTreeFunctions(renderArtifacts(sampleInput()).artifacts['provision-private-dirs-milepost.sh']);
  const APP = 1601;
  const appMeta = `${APP}:${APP}:700:directory`;
  const meta = (p) => {
    const s = fs.lstatSync(p);
    return `${s.uid}:${s.gid}:${(s.mode & 0o7777).toString(8)}:${s.isSymbolicLink() ? 'symlink' : s.isDirectory() ? 'directory' : 'other'}`;
  };
  const asApp = (...argv) => execFileSync(SETPRIV, [`--reuid=${APP}`, `--regid=${APP}`, '--clear-groups', '--', ...argv]);
  const q = (s) => `'${s}'`;
  const fixtures = [];
  const fixture = () => {
    const base = fs.mkdtempSync(path.join(parent, 'mp-private-tree-'));
    fixtures.push(base);
    fs.chmodSync(base, 0o755); // the attacker can traverse to every target; refusals are not ENOENT/EACCES on the way
    const anc = path.join(base, 'anc');
    const sentinel = path.join(base, 'sentinel');
    for (const d of [anc, sentinel]) { fs.mkdirSync(d); fs.chmodSync(d, 0o755); }
    return { base, anc, top: path.join(anc, 'app'), sentinel, log: path.join(base, 'attack.log') };
  };
  const appOwnedTop = (f) => { fs.mkdirSync(f.top); fs.chownSync(f.top, APP, APP); fs.chmodSync(f.top, 0o700); };
  // The attacker runs as the app UID immediately before every install call, i.e. after the absence check:
  // it tries to replace each target with a symlink to a root-owned sentinel directory.
  const run = (f, mode, targets, call) => {
    fs.writeFileSync(f.log, '');
    const harness = [
      'set -euo pipefail', 'export LC_ALL=C',
      `readonly APP_UID=${APP} APP_GID=${APP}`, `mode=${mode}`, 'failures=0', functions,
      `readonly SENTINEL=${q(f.sentinel)} ATTACK_LOG=${q(f.log)}`,
      `ATTACK_TARGETS=(${targets.map(q).join(' ')})`,
      '/usr/bin/install() {',
      '    local t',
      '    printf \'INSTALL %s\\n\' "${*: -1}" >>"$ATTACK_LOG"',
      '    for t in ${ATTACK_TARGETS[@]+"${ATTACK_TARGETS[@]}"}; do',
      `        if ${SETPRIV} --reuid="$APP_UID" --regid="$APP_GID" --clear-groups -- /usr/bin/ln -s -T -- "$SENTINEL" "$t" 2>/dev/null; then`,
      '            printf \'PLANTED %s\\n\' "$t" >>"$ATTACK_LOG"',
      '        else',
      '            printf \'BLOCKED %s\\n\' "$t" >>"$ATTACK_LOG"',
      '        fi',
      '    done',
      '    command /usr/bin/install "$@"',
      '}',
      call,
      'printf "FAILURES %d\\n" "$failures"',
    ].join('\n');
    const out = execFileSync('bash', ['-c', harness], { encoding: 'utf8' });
    return { out, log: fs.readFileSync(f.log, 'utf8') };
  };
  const count = (text, re) => (text.match(re) || []).length;

  try {
    // Control: a naive check-then-install under an app-owned directory gives the attacker a real window, and
    // the hook really intercepts /usr/bin/install. Without this, the cases below could pass vacuously.
    {
      const f = fixture();
      appOwnedTop(f);
      const ctl = path.join(f.top, 'ctl');
      const { log } = run(f, 'apply', [ctl], [
        'naive_create() { [[ -e "$1" ]] || /usr/bin/install -d -o "$APP_UID" -g "$APP_GID" -m 0700 -- "$1"; }',
        `naive_create ${q(ctl)} || printf 'NAIVE_STATUS %d\\n' "$?"`,
      ].join('\n'));
      assert.match(log, /^INSTALL /m, `the install hook must intercept /usr/bin/install:\n${log}`);
      assert.ok(log.includes(`PLANTED ${ctl}`), `the attacker must be able to swap a path inside an app-owned directory:\n${log}`);
      t.diagnostic(`naive control: the root-owned sentinel is ${meta(f.sentinel)} after install -d met the swapped symlink (0:0:755 means this install did not follow it)`);
    }

    // A fresh state tree: the top is root-only while sessions/ and tmp/ are created, so every swap is blocked.
    {
      const f = fixture();
      const targets = [f.top, path.join(f.top, 'sessions'), path.join(f.top, 'tmp')];
      const { out, log } = run(f, 'apply', targets, `ensure_private_tree ${q(f.top)} 'sessions' 'tmp'`);
      assert.match(out, /^FAILURES 0$/m, out);
      assert.doesNotMatch(log, /^PLANTED /m, `no swap may succeed while the tree is created:\n${log}`);
      assert.equal(count(log, /^INSTALL /gm), 4, log);
      assert.equal(count(log, /^BLOCKED /gm), 12, log);
      for (const p of targets) assert.equal(meta(p), appMeta, p);
      assert.equal(meta(f.sentinel), '0:0:755:directory');
    }

    // A childless tree (the cache) is created root-only and handed over.
    {
      const f = fixture();
      const { out, log } = run(f, 'apply', [f.top], `ensure_private_tree ${q(f.top)}`);
      assert.match(out, /^FAILURES 0$/m, out);
      assert.doesNotMatch(log, /^PLANTED /m, log);
      assert.equal(count(log, /^INSTALL /gm), 2, log);
      assert.equal(meta(f.top), appMeta);
    }

    // Verify mode creates nothing.
    {
      const f = fixture();
      const { out, log } = run(f, 'verify', [], `ensure_private_tree ${q(f.top)} 'sessions' 'tmp'`);
      assert.match(out, /^FAILURES 3$/m, out);
      assert.equal(log, '');
      assert.equal(fs.existsSync(f.top), false);
    }

    // An existing app-owned top: --apply-missing refuses the absent children instead of racing the app UID.
    {
      const f = fixture();
      appOwnedTop(f);
      const sessions = path.join(f.top, 'sessions');
      const first = run(f, 'apply', [sessions], `ensure_private_tree ${q(f.top)} 'sessions' 'tmp'`);
      assert.match(first.out, /^FAILURES 2$/m, first.out);
      assert.equal(count(first.out, /refuses to create inside an app-writable directory/g), 2, first.out);
      assert.equal(first.log, '', 'no install may run inside an app-writable directory');
      assert.equal(fs.existsSync(sessions), false);
      asApp('/usr/bin/ln', '-s', '-T', '--', f.sentinel, sessions); // the app UID really can plant here
      const second = run(f, 'apply', [], `ensure_private_tree ${q(f.top)} 'sessions' 'tmp'`);
      assert.ok(second.out.includes(`MISMATCH ${sessions} is a symlink`), second.out);
      assert.equal(second.log, '');
      assert.equal(meta(f.sentinel), '0:0:755:directory');
    }

    // An app-writable, sticky-world-writable or symlinked ancestor refuses before anything is created.
    for (const [label, prepare, why] of [
      ['app-owned ancestor', (f) => fs.chownSync(f.anc, APP, APP), 'is not root-owned without group or other write'],
      ['sticky world-writable ancestor', (f) => fs.chmodSync(f.anc, 0o1777), 'is not root-owned without group or other write'],
      ['group-writable ancestor', (f) => fs.chmodSync(f.base, 0o775), 'is not root-owned without group or other write'],
    ]) {
      const f = fixture();
      prepare(f);
      const { out, log } = run(f, 'apply', [f.top], `ensure_private_tree ${q(f.top)} 'sessions' 'tmp'`);
      assert.match(out, /^FAILURES 1$/m, `${label}:\n${out}`);
      assert.ok(out.includes(why), `${label}:\n${out}`);
      assert.equal(log, '', `${label}: nothing may be created`);
      assert.equal(fs.existsSync(f.top), false, label);
    }
    {
      const f = fixture();
      const linked = path.join(f.base, 'anc-link');
      fs.symlinkSync(f.anc, linked);
      const { out, log } = run(f, 'apply', [], `ensure_private_tree ${q(path.join(linked, 'app'))} 'sessions'`);
      assert.ok(out.includes(`ancestor ${linked} is not a physical directory`), out);
      assert.equal(log, '');
    }
  } finally {
    for (const base of fixtures) fs.rmSync(base, { recursive: true, force: true });
  }
});

test('symlinks are refused in observed target paths and in local renderer inputs', async (t) => {
  const observedCases = [
    (i) => { i.observed = [{ path: '/srv/8west', type: 'symlink' }]; },
    (i) => { i.observed = [{ path: '/var/lib/8west-php/milepost/sessions', type: 'symlink' }]; },
    (i) => { i.observed = [{ path: '/var/cache/8west', type: 'symlink' }]; },
    (i) => { i.observed = [{ path: '/srv/8west/apps/milepost/current/config', type: 'symlink' }]; },
  ];
  for (const fn of observedCases) await refusal(mutate(fn), 'path.symlink');
  await refusal(mutate((i) => { i.observed = [{ path: '/var/lib/8west-php/milepost/tmp', type: 'file', uid: 0, gid: 0, mode: '0644' }]; }), 'path.type');
  await refusal(mutate((i) => { i.observed = [{ path: '/srv/8west/apps/milepost/current', type: 'directory', uid: 1001, gid: 1601, mode: '0775' }]; }), 'code.writable-observed');
  await refusal(mutate((i) => { i.observed = [{ path: '/srv/x', type: 'directory' }, { path: '/srv/x', type: 'directory' }]; }), 'observed.duplicate');

  const { renderArtifacts, readInput, RenderError, TEMPLATE_DIR } = await load();
  const shared = renderArtifacts(mutate((i) => { i.observed = [{ path: '/var/lib/8west-php/milepost/sessions', type: 'directory', uid: 33, gid: 33, mode: '1733' }]; }));
  assert.ok(shared.facts.some((f) => f.id === 'observed.sessions.mismatch'), 'an existing shared session dir is never adopted');

  const dir = tmp('symlink');
  try {
    const real = path.join(dir, 'input.json');
    fs.writeFileSync(real, JSON.stringify(sampleInput()));
    if (!trySymlink(real, path.join(dir, 'link.json'), 'file')) { t.diagnostic('symlink creation is not permitted here; local symlink cases skipped'); return; }
    assert.throws(() => readInput(path.join(dir, 'link.json')), (e) => e instanceof RenderError && e.errors[0].startsWith('input.symlink:'));

    assert.ok(trySymlink(TEMPLATE_DIR, path.join(dir, 'templates'), 'dir'));
    await refusal(sampleInput(), 'template.dir', { templateDir: path.join(dir, 'templates') });

    const fakeRoot = path.join(dir, 'source');
    fs.mkdirSync(path.join(fakeRoot, 'portal', 'cron'), { recursive: true });
    for (const s of CRON_SCRIPTS.slice(1)) fs.writeFileSync(path.join(fakeRoot, 'portal', 'cron', s), '<?php\n');
    fs.writeFileSync(path.join(dir, 'outside.php'), '<?php\n');
    assert.ok(trySymlink(path.join(dir, 'outside.php'), path.join(fakeRoot, 'portal', 'cron', CRON_SCRIPTS[0]), 'file'));
    await refusal(sampleInput(), 'source.symlink', { sourceRoot: fakeRoot });

    const linkedCron = path.join(dir, 'linked-source');
    fs.mkdirSync(path.join(linkedCron, 'portal'), { recursive: true });
    assert.ok(trySymlink(path.join(REPO_ROOT, 'portal', 'cron'), path.join(linkedCron, 'portal', 'cron'), 'dir'));
    await refusal(sampleInput(), 'source.cron-dir', { sourceRoot: linkedCron });
  } finally {
    fs.rmSync(dir, { recursive: true, force: true });
  }
});

test('handler, cron and config omissions are refused rather than silently certified', async () => {
  const cases = [
    ['handler.omission', (i) => { i.handlers = i.handlers.filter((h) => h.port !== 443); }],
    ['schema.size', (i) => { i.handlers = []; }],
    ['handler.duplicate', (i) => { i.handlers.push({ ...i.handlers[0] }); }],
    ['handler.source-exposure', (i) => { i.handlers[1].php = 'none'; }],
    ['handler.port', (i) => { i.handlers[0].port = 8080; }],
    ['cron.omission', (i) => { i.cron = i.cron.slice(1); }],
    ['cron.omission', (i) => { i.unroutedCron = []; }],
    ['cron.unknown-script', (i) => { i.cron.push({ script: 'not_in_repo.php', schedule: '* * * * *', user: 'eightwest-milepost', args: [] }); }],
    ['cron.script', (i) => { i.cron[0].script = '../lib/bootstrap.php'; }],
    ['cron.frontend-user', (i) => { i.cron[0].user = 'www-data'; }],
    ['cron.user', (i) => { i.cron[0].user = 'root'; }],
    ['cron.schedule', (i) => { i.cron[0].schedule = '* * * *'; }],
    ['cron.schedule', (i) => { i.cron[0].schedule = '@reboot'; }],
    ['cron.args', (i) => { i.cron[0].args = ['; id']; }],
    ['cron.duplicate', (i) => { i.cron.push({ ...i.cron[0] }); }],
    ['cron.conflict', (i) => { i.unroutedCron.push({ script: i.cron[0].script, reason: 'unverified' }); }],
    ['schema.enum', (i) => { i.unroutedCron[0].reason = 'trusted'; }],
    ['config.omission', (i) => { i.configReads = i.configReads.filter((c) => c.id !== 'app-config'); }],
    ['config.omission', (i) => { i.configReads = i.configReads.filter((c) => c.id !== 'suite-jwks-cache'); }],
    ['config.omission', (i) => { i.configReads[0] = { id: 'app-config', status: 'unverified' }; }],
    ['config.duplicate', (i) => { i.configReads.push({ id: 'suite-revocation-cache', status: 'unverified' }); }],
  ];
  for (const [code, fn] of cases) await refusal(mutate(fn), code);

  const { renderArtifacts } = await load();
  const extra = renderArtifacts(mutate((i) => {
    i.handlers.push({ serverName: 'status.8westit.com', port: 443, documentRoot: '/srv/8west/www/status', php: 'unknown' });
    i.handlers.push({ serverName: 'downloads.8westit.com', port: 443, documentRoot: '/srv/8west/www/downloads', php: 'none' });
  }));
  assert.ok(extra.facts.some((f) => f.id === 'handler.status.8westit.com:443.unverified'));
  assert.match(extra.artifacts['apache-milepost.conf'], /<Directory "\/srv\/8west\/www\/downloads">\n {4}<FilesMatch[^\n]+\n {8}SetHandler None\n {8}Require all denied/);
  assert.match(extra.artifacts['apache-milepost.conf'], /status\.8westit\.com:443 .* UNVERIFIED/);
});

test('closed schema: unknown, missing and duplicate keys and wrong versions are refused', async () => {
  await refusal(mutate((i) => { i.extra = true; }), 'schema.unknown-key');
  await refusal(mutate((i) => { i.paths.uploads = '/srv/8west/apps/milepost/uploads'; }), 'schema.unknown-key');
  await refusal(mutate((i) => { delete i.configReads; }), 'schema.missing-key');
  await refusal(mutate((i) => { i.schema = 'eightwest-runtime-isolation-input-v0'; }), 'schema.version');
  await refusal(mutate((i) => { i.app = 'safeharbor'; }), 'schema.app');
  await refusal(mutate((i) => { i.handlers[0].php = 'cgi'; }), 'schema.enum');
  await refusal(JSON.parse('{"__proto__": {"polluted": true}}'), 'schema.unknown-key');
  assert.equal({}.polluted, undefined);

  const { readInput, RenderError } = await load();
  const dir = tmp('dup');
  try {
    const text = JSON.stringify(sampleInput()).replace('"maxChildren":4', '"maxChildren":4,"maxChildren":32');
    fs.writeFileSync(path.join(dir, 'dup.json'), text);
    assert.throws(() => readInput(path.join(dir, 'dup.json')), (e) => e instanceof RenderError && e.errors[0].startsWith('schema.duplicate-key:'));
    fs.writeFileSync(path.join(dir, 'bad.json'), '{"schema": ');
    assert.throws(() => readInput(path.join(dir, 'bad.json')), (e) => e instanceof RenderError && e.errors[0].startsWith('schema.json:'));
  } finally {
    fs.rmSync(dir, { recursive: true, force: true });
  }
});

test('immutable source: rendering writes only a NEW directory outside the repository', async () => {
  const { renderToDirectory, RenderError } = await load();
  const before = treeDigest(TOOL_DIR);
  const dir = tmp('out');
  try {
    const out = path.join(dir, 'candidate');
    const result = renderToDirectory(sampleInput(), out);
    assert.deepEqual(fs.readdirSync(out).sort(), Object.keys(result.artifacts).sort());
    for (const [name, text] of Object.entries(result.artifacts)) assert.equal(fs.readFileSync(path.join(out, name), 'utf8'), text);
    const original = fs.readFileSync(path.join(out, 'pool-milepost.conf'));
    assert.throws(() => renderToDirectory(sampleInput(), out), (e) => e instanceof RenderError && e.errors[0].startsWith('output.exists:'));
    assert.deepEqual(fs.readFileSync(path.join(out, 'pool-milepost.conf')), original);

    const inside = path.join(TOOL_DIR, 'rendered-candidate');
    assert.throws(() => renderToDirectory(sampleInput(), inside), (e) => e instanceof RenderError && e.errors[0].startsWith('output.inside-source:'));
    assert.equal(fs.existsSync(inside), false);
    assert.throws(() => renderToDirectory(sampleInput(), path.join(dir, 'missing', 'candidate')));
  } finally {
    fs.rmSync(dir, { recursive: true, force: true });
  }
  assert.equal(treeDigest(TOOL_DIR), before, 'renderer and templates must be byte-identical after rendering');
});

test('the renderer and templates never execute provisioning, services, permission changes or deployment', async () => {
  const { renderArtifacts, FORBIDDEN_PROVISION_TOKENS } = await load();
  const source = fs.readFileSync(RENDERER, 'utf8');
  assert.doesNotMatch(source, /['"](?:node:)?child_process['"]|\b(?:execFile|execFileSync|execSync|spawn|spawnSync|fork)\(/);
  assert.doesNotMatch(source, /\.(?:chmod|chown|lchown|fchmod|fchown|symlink|rm|rmdir|unlink|rename|truncate)(?:Sync)?\(/);
  assert.doesNotMatch(source, /fetch\(|require\(['"]node:(?:http|https|net|dgram)/);

  const script = renderArtifacts(sampleInput()).artifacts['provision-private-dirs-milepost.sh'];
  const code = script.split('\n').filter((l) => !/^\s*#/.test(l)).join('\n');
  assert.doesNotMatch(code, FORBIDDEN_PROVISION_TOKENS);
  assert.match(script, /^mode=verify$/m, 'the default mode only verifies');
  const installs = script.split('\n').filter((l) => !/^\s*#/.test(l) && /\binstall -d\b/.test(l));
  assert.equal(installs.length, 4, 'root ancestor, root-only tree top, child and top hand-over are the only creators');
  const tree = privateTreeFunctions(script).split('\n');
  const rootTop = tree.findIndex((l) => /install -d -o root -g root -m 0700 -- "\$top"$/.test(l));
  const child = tree.findIndex((l) => /install -d -o "\$APP_UID" -g "\$APP_GID" -m 0700 -- "\$p"$/.test(l));
  const handOver = tree.findIndex((l) => /install -d -o "\$APP_UID" -g "\$APP_GID" -m 0700 -- "\$top"$/.test(l));
  assert.ok(rootTop > 0 && child > rootTop && handOver > child, 'the top is root-only while its children are created, and is handed over last');
  assert.match(script, /--apply-missing refuses to create inside an app-writable directory/);
  assert.doesNotMatch(script, /protected_parent|^# OPEN:/m, 'the old app-owned-parent acceptance and its OPEN note are gone');
  assert.match(script, /existing paths are never adopted/);
  assert.match(script, /RESULT refused: identity mismatches=%d; nothing was created/);

  for (const file of fs.readdirSync(path.join(TOOL_DIR, 'templates'))) {
    const text = fs.readFileSync(path.join(TOOL_DIR, 'templates', file), 'utf8');
    assert.doesNotMatch(text, /listen\.acl_|php_value|LoadModule/, file);
    const nonComment = text.split('\n').filter((l) => !/^\s*[#;]/.test(l)).join('\n');
    assert.doesNotMatch(nonComment, /\b(?:systemctl|a2enmod|a2dismod|apache2ctl|chown|chmod|setfacl|useradd|usermod|groupadd)\b/, file);
  }
});

test('CLI: --check writes nothing, refusals exit 2 with every reason, usage errors exit 64', () => {
  const dir = tmp('cli');
  try {
    const good = path.join(dir, 'good.json');
    fs.writeFileSync(good, JSON.stringify(sampleInput(), null, 2));
    const out = JSON.parse(execFileSync(process.execPath, [RENDERER, '--input', good, '--check'], { encoding: 'utf8' }));
    assert.equal(out.certified, false);
    assert.equal(out.output, null);
    assert.deepEqual(fs.readdirSync(dir), ['good.json']);

    const bad = path.join(dir, 'bad.json');
    fs.writeFileSync(bad, JSON.stringify(mutate((i) => { i.frontend.phpModule = 'loaded'; i.fpm.listenMode = '0666'; })));
    let status = null; let stderr = '';
    try { execFileSync(process.execPath, [RENDERER, '--input', bad, '--check'], { encoding: 'utf8', stdio: 'pipe' }); } catch (e) { status = e.status; stderr = e.stderr; }
    assert.equal(status, 2);
    const refused = JSON.parse(stderr);
    assert.ok(refused.errors.some((e) => e.startsWith('frontend.mod-php:')));
    assert.ok(refused.errors.some((e) => e.startsWith('fpm.socket-world:')));

    status = null;
    try { execFileSync(process.execPath, [RENDERER, '--input', good], { stdio: 'pipe' }); } catch (e) { status = e.status; }
    assert.equal(status, 64);
  } finally {
    fs.rmSync(dir, { recursive: true, force: true });
  }
});
