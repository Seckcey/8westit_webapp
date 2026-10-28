'use strict';

/** macOS 0.6.0 release bundle and combined-publication guards. */
const test = require('node:test');
const assert = require('node:assert');
const crypto = require('node:crypto');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawnSync } = require('node:child_process');

const { REPO_ROOT } = require('./_helpers');
const TOOLS = path.join(REPO_ROOT, 'tools', 'mac-release');
const COMMIT = '1234567890abcdef1234567890abcdef12345678';
const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const sha256 = (file) => crypto.createHash('sha256').update(fs.readFileSync(file)).digest('hex');
const commandAvailable = (command, args = ['--version']) => spawnSync(command, args, { encoding: 'utf8' }).status === 0;
const haveMacTools = process.platform !== 'win32'
  && commandAvailable('bash', ['--version'])
  && commandAvailable('go', ['version'])
  && commandAvailable('php', ['--version']);

function run(command, args, options = {}) {
  return spawnSync(command, args, { encoding: 'utf8', ...options });
}

test('root-owned 0600 canonical lock allows root flock and refuses an ordinary open', {
  skip: process.platform === 'win32' || !commandAvailable('bash', ['--version']),
}, (t) => {
  const uid = process.getuid();
  if (uid !== 0 && run('sudo', ['-n', 'true']).status !== 0) return t.skip('root fixture capability unavailable');
  if (uid === 0 && !commandAvailable('setpriv', ['--version'])) return t.skip('setpriv unavailable');
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'milepost-root-lock-'));
  fs.chmodSync(root, 0o755);
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const lock = path.join(root, 'canonical.lock');
  const rootRun = args => uid === 0 ? run('bash', args) : run('sudo', ['-n', 'bash', ...args]);
  let result = rootRun(['-c', 'printf fixture-lock > "$1"; chmod 0600 "$1"', 'root-fixture', lock]);
  assert.equal(result.status, 0, result.stderr);
  const before = fs.statSync(lock);
  assert.equal(before.uid, 0);
  assert.equal(before.mode & 0o777, 0o600);
  result = rootRun(['-c', 'exec 9< "$1"; flock -n 9', 'root-reader', lock]);
  assert.equal(result.status, 0, result.stderr);
  const args = ['-c', 'exec 9< "$1"; flock -n 9', 'ordinary-reader', lock];
  result = uid === 0
    ? run('setpriv', ['--reuid', '65534', '--regid', '65534', '--clear-groups', 'bash', ...args])
    : run('bash', args);
  assert.notEqual(result.status, 0, 'an ordinary user must not open the root-only lock');
  const after = fs.statSync(lock);
  for (const key of ['dev', 'ino', 'uid', 'gid', 'mode', 'size', 'nlink']) assert.equal(after[key], before[key]);
});

function lockIdentity(file) {
  const stat = fs.statSync(file);
  return { dev: stat.dev, ino: stat.ino, mode: stat.mode, uid: stat.uid,
    gid: stat.gid, nlink: stat.nlink, bytes: stat.size, sha256: sha256(file) };
}

function exerciseLockFailures(root, lock, args, backup, portal) {
  const identity = lockIdentity(lock);
  const config = fs.readFileSync(path.join(portal, 'config/config.php'));
  const unchanged = () => {
    assert.deepEqual(lockIdentity(lock), identity, 'the canonical lock object and bytes must persist');
    assert.deepEqual(fs.readFileSync(path.join(portal, 'config/config.php')), config);
    assert.deepEqual(fs.readdirSync(backup), [], 'lock failure must precede recovery copies');
    assert.equal(fs.existsSync(path.join(portal, 'installers')), false, 'lock failure must precede live artifact copies');
  };
  let result = run('bash', ['-c',
    'exec 9< "$1"; flock -n 9 || exit 90; shift; bash "$@"',
    'held-lock', lock, ...args]);
  assert.notEqual(result.status, 0);
  assert.match(result.stderr, /another production operation is active/);
  unchanged();

  const install = run('bash', ['-c', 'command -v install']).stdout.trim();
  const shim = path.join(root, 'fault-tools');
  fs.mkdirSync(shim);
  for (const fault of ['nonzero', 'crash']) {
    const script = [
      '#!/bin/bash', 'set -eu', 'exec 9< "$NATIVE_TEST_LOCK"',
      'if flock -n 9; then',
      '  flock -u 9; exec 9<&-; exec "$NATIVE_TEST_REAL_INSTALL" "$@"', 'fi',
      'echo LOCK_HELD_AT_FAILURE >&2',
      fault === 'crash' ? 'kill -KILL "$NATIVE_TEST_PUBLISHER"' : 'exit 73',
      'exit 73', '',
    ].join('\n');
    fs.writeFileSync(path.join(shim, 'install'), script, { mode: 0o755 });
    result = run('bash', ['-c',
      'export NATIVE_TEST_PUBLISHER=$$; exec bash "$@"', 'fault-publisher', ...args], {
      env: { ...process.env, PATH: shim + ':' + process.env.PATH,
        NATIVE_TEST_LOCK: lock, NATIVE_TEST_REAL_INSTALL: install },
    });
    if (fault === 'crash') assert.equal(result.signal, 'SIGKILL', result.stderr);
    else assert.equal(result.status, 73, result.stderr);
    assert.match(result.stderr, /LOCK_HELD_AT_FAILURE/);
    assert.equal(run('bash', ['-c', 'exec 9< "$1"; flock -w 2 9', 'released-lock', lock]).status, 0);
    unchanged();
  }
}


function makeConfig(root, state = true) {
  const file = path.join(root, `config-${String(state)}-${crypto.randomBytes(4).toString('hex')}.php`);
  const mac = state === null ? '' : `
  'mac_agent' => [
    'enabled' => ${state ? 'true' : 'false'},
    'sha256_amd64' => '${'a'.repeat(64)}',
    'sha256_arm64' => '${'b'.repeat(64)}',
    'future_key' => 'preserve-me',
  ],`;
  fs.writeFileSync(file, `<?php
return [
  'db' => ['host' => 'private-db', 'pass' => 'fixture'],
  'feature_that_must_survive' => ['enabled' => true, 'limit' => 17],${mac}
];
`);
  return file;
}

function buildMachO(root, arch) {
  const module = fs.mkdtempSync(path.join(os.tmpdir(), `milepost-mac-source-${arch}-`));
  try {
    fs.writeFileSync(path.join(module, 'go.mod'), 'module github.com/8westventures/milepost-agent-mac\n\ngo 1.21\n');
    fs.writeFileSync(path.join(module, 'main.go'), 'package main\nfunc main() {}\n');
    const output = path.join(root, `built-${arch}-${crypto.randomBytes(3).toString('hex')}`);
    const result = run('go', ['build', '-trimpath', '-o', output, '.'], {
      cwd: module,
      env: { ...process.env, CGO_ENABLED: '0', GOOS: 'darwin', GOARCH: arch },
    });
    assert.equal(result.status, 0, result.stdout + result.stderr);
    return output;
  } finally {
    fs.rmSync(module, { recursive: true, force: true });
  }
}

function makeManifest(bundle, artifacts) {
  const manifest = {
    kind: 'milepost-mac-agent-release',
    schemaVersion: '1.0.0',
    sourceCommit: COMMIT,
    agentVersion: '0.6.0',
    artifacts: artifacts.map(({ arch, file, cpu = arch === 'amd64' ? 'x86_64' : 'arm64' }) => ({
      architecture: arch,
      file: `milepost-agent-${arch}`,
      format: 'mach-o-64',
      cpu,
      sha256: sha256(file),
      bytes: fs.statSync(file).size,
    })),
  };
  fs.writeFileSync(path.join(bundle, 'mac-agent-release.json'), `${JSON.stringify(manifest, null, 2)}\n`);
}

function makeBundle(t, options = {}) {
  const bundle = fs.mkdtempSync(path.join(os.tmpdir(), 'milepost-mac-release-'));
  t.after(() => fs.rmSync(bundle, { recursive: true, force: true }));
  const amdBuild = buildMachO(bundle, options.amd64BuildArch || 'amd64');
  const armBuild = buildMachO(bundle, options.arm64BuildArch || 'arm64');
  const amd64 = path.join(bundle, 'milepost-agent-amd64');
  const arm64 = path.join(bundle, 'milepost-agent-arm64');
  fs.renameSync(amdBuild, amd64);
  fs.renameSync(armBuild, arm64);
  makeManifest(bundle, [
    { arch: 'amd64', file: amd64 },
    { arch: 'arm64', file: arm64, cpu: options.arm64CPU || 'arm64' },
  ]);
  return bundle;
}

test('release tooling is source-bound and publishes both raw binaries before the atomic pin update', () => {
  for (const file of ['release.php', 'build-release.sh', 'validate-bundle.sh', 'prepare-stage.sh',
    'validate-stage.sh', 'publish-stage.sh', 'apple-sign-notarize.sh', 'verify-apple-bundle.sh']) {
    assert.ok(fs.existsSync(path.join(TOOLS, file)), `${file} must exist`);
  }
  const build = read('tools/mac-release/build-release.sh');
  assert.match(build, /git rev-parse HEAD[\s\S]*SOURCE_COMMIT/);
  assert.match(build, /RELEASE_PATHS=\(agent-mac tools\/mac-release tools\/native-release portal\/lib\/native_update\.php\)/);
  assert.match(build, /git status --porcelain=v1 --untracked-files=all -- "\$\{RELEASE_PATHS\[@\]\}"/);
  assert.match(build, /GOOS=darwin GOARCH="\$arch"/);
  assert.match(build, /-buildvcs=true/);
  assert.match(build, /vcs\.revision=[^\n]*SOURCE_COMMIT/);
  assert.match(build, /vcs\.modified=false/);
  assert.match(build, /agentVersion = "0\\\.6\\\.0"/);

  const signing = read('tools/mac-release/apple-sign-notarize.sh');
  assert.match(signing, /repository stores no Apple credentials/);
  assert.match(signing, /unsupported unless the operator supplies[\s\S]*real Developer ID Application identity[\s\S]*existing notarytool keychain profile/);
  assert.match(signing, /Apple signing is unsupported without operator-supplied credentials; none are stored in this repository/);

  const validate = read('tools/mac-release/validate-bundle.sh');
  assert.doesNotMatch(validate, /(?:chmod \+x|\.\/milepost-agent|"\$binary"\s*$)/m,
    'bundle validation must never execute a candidate Mach-O binary');
  assert.match(validate, /od -An -tx1 -N8/);
  assert.doesNotMatch(validate, /go version -m|command in go/,
    'production bundle and stage validation must not require a Go compiler');

  const publish = read('tools/mac-release/publish-stage.sh');
  assert.match(publish, /DEPLOYED_SHA_FILE[\s\S]*SOURCE_COMMIT/);
  const binaryMove = publish.indexOf('milepost-agent-amd64"');
  const activationComment = publish.indexOf('Atomic config rename is deliberately last');
  const configMove = publish.indexOf('"$tmp_config" "$live_config"');
  assert.ok(binaryMove >= 0 && activationComment > binaryMove && configMove > activationComment,
    'both binaries must be placed before the config atomically publishes their pins');
  assert.match(publish, /validate-stage\.sh[\s\S]*flock -n 8/);
});

test('hosted 0.6.0 installer preserves enrolled identity and has rollback gates', () => {
  const installer = read('portal/lib/mac_installer.php');
  assert.match(installer, /EXPECTED_VERSION="0\.6\.0"/);
  assert.match(installer, /HAD_CONFIG=0[\s\S]*old-config/);
  assert.match(installer, /STATE_SHA=[\s\S]*state\.json/);
  assert.match(installer, /if \[ "\$HAD_CONFIG" != 1 \]; then[\s\S]*config\.json/);
  assert.match(installer, /rollback_install\(\)[\s\S]*old-bin[\s\S]*old-plist[\s\S]*old-config/);
  assert.match(installer, /_milepostjobs[\s\S]*UserShell \/usr\/bin\/false/);
  assert.match(installer, /operations-policy\.json[\s\S]*allow_reboot/);
  assert.match(installer, /"service_labels":\[\],"allow_reboot":true/);
  assert.match(installer, /update-public-key/);
  assert.match(installer, /milepost-agent-watchdog/);
  assert.match(installer, /com\.8westit\.agent-update-watchdog/);
  assert.match(installer, /launchctl print "system\/\$\{WATCHDOG_LABEL\}"/);
});

test('config renderer preserves an already-enabled Mac block and every unrelated value', (t) => {
  if (!commandAvailable('php', ['--version'])) return t.skip('PHP CLI unavailable');
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'milepost-mac-config-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const bundle = path.join(root, 'bundle');
  fs.mkdirSync(bundle);
  const payloadA = path.join(bundle, 'milepost-agent-amd64');
  const payloadB = path.join(bundle, 'milepost-agent-arm64');
  fs.writeFileSync(payloadA, 'amd64 fixture');
  fs.writeFileSync(payloadB, 'arm64 fixture');
  makeManifest(bundle, [{ arch: 'amd64', file: payloadA }, { arch: 'arm64', file: payloadB }]);
  const base = makeConfig(root, true);
  const staged = path.join(root, 'staged.php');
  let result = run('php', [path.join(TOOLS, 'release.php'), 'render-config', bundle, COMMIT, base, staged]);
  assert.equal(result.status, 0, result.stdout + result.stderr);
  result = run('php', [path.join(TOOLS, 'release.php'), 'check-config', bundle, COMMIT, base, staged, '-']);
  assert.equal(result.status, 0, result.stdout + result.stderr);
  assert.doesNotMatch(result.stdout + result.stderr, /fixture/);

  const probe = run('php', ['-r', '$b=include $argv[1];$s=include $argv[2];$m=$s["mac_agent"];unset($b["mac_agent"],$s["mac_agent"]);echo json_encode(["same"=>$b===$s,"mac"=>$m]);', base, staged]);
  assert.equal(probe.status, 0, probe.stdout + probe.stderr);
  const observed = JSON.parse(probe.stdout);
  assert.equal(observed.same, true);
  assert.equal(observed.mac.enabled, true);
  assert.equal(observed.mac.future_key, 'preserve-me');
  assert.equal(observed.mac.sha256_amd64, sha256(payloadA));
  assert.equal(observed.mac.sha256_arm64, sha256(payloadB));

  for (const state of [null, false]) {
    const unsafe = makeConfig(root, state);
    const out = path.join(root, `refused-${String(state)}.php`);
    result = run('php', [path.join(TOOLS, 'release.php'), 'render-config', bundle, COMMIT, unsafe, out]);
    assert.notEqual(result.status, 0, 'publication tooling must not independently enable Mac delivery');
    assert.equal(fs.existsSync(out), false);
  }
});

test('bundle validator accepts both real Mach-O targets and rejects corruption or wrong architecture',
  { skip: !haveMacTools && 'Linux bash/Go/PHP tools unavailable' }, (t) => {
    const bundle = makeBundle(t);
    const validator = path.join(TOOLS, 'validate-bundle.sh');
    let result = run('bash', [validator, bundle, COMMIT]);
    assert.equal(result.status, 0, result.stdout + result.stderr);

    fs.appendFileSync(path.join(bundle, 'milepost-agent-amd64'), 'corrupt');
    result = run('bash', [validator, bundle, COMMIT]);
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /size mismatch|SHA-256 mismatch/);

    const wrongArch = makeBundle(t, { arm64BuildArch: 'amd64' });
    result = run('bash', [validator, wrongArch, COMMIT]);
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /expected 64-bit Mach-O architecture/);
  });

test('publisher keeps Mac enabled, writes service-readable binaries, and refuses a stale config before mutation',
  { skip: !haveMacTools && 'Linux bash/Go/PHP tools unavailable' }, (t) => {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'milepost-mac-publish-'));
    t.after(() => fs.rmSync(root, { recursive: true, force: true }));
    const bundle = makeBundle(t);
    const portal = path.join(root, 'portal');
    const backup = path.join(root, 'backups');
    const stage = path.join(root, 'stage');
    const shaFile = path.join(root, 'current-sha');
    const operationLock = path.join(root, 'production-operation.lock');
    fs.writeFileSync(operationLock, 'fixture-lock\n', { mode: 0o600 });
    const originalLock = lockIdentity(operationLock);
    fs.mkdirSync(path.join(portal, 'config'), { recursive: true });
    fs.mkdirSync(backup);
    const config = makeConfig(path.join(portal, 'config'), true);
    fs.renameSync(config, path.join(portal, 'config', 'config.php'));
    fs.writeFileSync(shaFile, `${COMMIT}\n`);

    let result = run('bash', [path.join(TOOLS, 'prepare-stage.sh'), bundle,
      path.join(portal, 'config', 'config.php'), COMMIT, stage]);
    assert.equal(result.status, 0, result.stdout + result.stderr);
    fs.writeFileSync(shaFile, `${'0'.repeat(40)}\n`);
    result = run('bash', [path.join(TOOLS, 'publish-stage.sh'), stage, portal, backup, shaFile, COMMIT, operationLock]);
    assert.notEqual(result.status, 0, 'publication must require the exact deployed combined source commit');
    assert.equal(fs.existsSync(path.join(portal, 'installers')), false,
      'source revision refusal must happen before placing either binary');
    fs.writeFileSync(shaFile, `${COMMIT}\n`);
    exerciseLockFailures(root, operationLock,
      [path.join(TOOLS, 'publish-stage.sh'), stage, portal, backup, shaFile, COMMIT, operationLock], backup, portal);
    result = run('bash', [path.join(TOOLS, 'publish-stage.sh'), stage, portal, backup, shaFile, COMMIT, operationLock]);
    assert.equal(result.status, 0, result.stdout + result.stderr);
    assert.deepEqual(lockIdentity(operationLock), originalLock);

    for (const dir of [path.join(portal, 'installers'), path.join(portal, 'installers', 'mac')]) {
      assert.equal(fs.statSync(dir).mode & 0o777, 0o755);
    }
    for (const arch of ['amd64', 'arm64']) {
      assert.equal(fs.statSync(path.join(portal, 'installers', 'mac', `milepost-agent-${arch}`)).mode & 0o777, 0o644);
    }
    const probe = run('php', ['-r', '$c=include $argv[1];echo json_encode($c);', path.join(portal, 'config', 'config.php')]);
    assert.equal(probe.status, 0, probe.stdout + probe.stderr);
    const published = JSON.parse(probe.stdout);
    assert.equal(published.mac_agent.enabled, true);
    assert.equal(published.mac_agent.future_key, 'preserve-me');
    assert.equal(published.db.pass, 'fixture');
    const backupName = fs.readdirSync(backup).find((name) => name.startsWith('mac-agent-'));
    assert.ok(backupName, 'publication must retain private rollback material');
    assert.ok(fs.existsSync(path.join(backup, backupName, 'publish-receipt')));

    const stalePortal = path.join(root, 'stale-portal');
    const staleStage = path.join(root, 'stale-stage');
    fs.mkdirSync(path.join(stalePortal, 'config'), { recursive: true });
    const staleGenerated = makeConfig(path.join(stalePortal, 'config'), true);
    const staleConfig = path.join(stalePortal, 'config', 'config.php');
    fs.renameSync(staleGenerated, staleConfig);
    result = run('bash', [path.join(TOOLS, 'prepare-stage.sh'), bundle, staleConfig, COMMIT, staleStage]);
    assert.equal(result.status, 0, result.stdout + result.stderr);
    fs.appendFileSync(staleConfig, '\n// coordinated config change after staging\n');
    const staleBytes = fs.readFileSync(staleConfig);
    result = run('bash', [path.join(TOOLS, 'publish-stage.sh'), staleStage, stalePortal, backup,
      shaFile, COMMIT, operationLock]);
    assert.notEqual(result.status, 0);
    assert.deepEqual(fs.readFileSync(staleConfig), staleBytes);
    assert.equal(fs.existsSync(path.join(stalePortal, 'installers')), false,
      'stale config refusal must happen before placing either binary');
  });

/* ── Optional Westy Companion zip: same commit, exact identity, published before its pin. ───────────── */
function addCompanion(bundle, options = {}) {
  const zip = path.join(bundle, 'westy-companion.zip');
  fs.writeFileSync(zip, Buffer.concat([Buffer.from(options.magic || 'PK\x03\x04', 'binary'), crypto.randomBytes(64)]));
  const manifest = {
    kind: 'westy-companion-mac-release',
    schemaVersion: '1.0.0',
    sourceCommit: options.commit || COMMIT,
    companionVersion: '0.1.0',
    bundleIdentifier: 'com.8westit.westy-companion',
    teamIdentifier: 'ABCDE12345',
    file: 'westy-companion.zip',
    sha256: sha256(zip),
    bytes: fs.statSync(zip).size,
  };
  fs.writeFileSync(path.join(bundle, 'westy-companion-release.json'), `${JSON.stringify(manifest, null, 2)}\n`);
  return manifest;
}

test('config renderer pins a bundled companion and leaves the pin alone for agent-only releases', (t) => {
  if (!commandAvailable('php', ['--version'])) return t.skip('PHP CLI unavailable');
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'milepost-mac-companion-config-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const bundle = path.join(root, 'bundle');
  fs.mkdirSync(bundle);
  for (const arch of ['amd64', 'arm64']) fs.writeFileSync(path.join(bundle, `milepost-agent-${arch}`), `${arch} fixture`);
  makeManifest(bundle, ['amd64', 'arm64'].map((arch) => ({ arch, file: path.join(bundle, `milepost-agent-${arch}`) })));
  const base = makeConfig(root, true);
  const pinOf = (file) => {
    const probe = run('php', ['-r', '$c=include $argv[1];echo json_encode($c["mac_agent"]["companion_sha256"]??null);', file]);
    assert.equal(probe.status, 0, probe.stdout + probe.stderr);
    return JSON.parse(probe.stdout);
  };
  const agentOnly = path.join(root, 'agent-only.php');
  let result = run('php', [path.join(TOOLS, 'release.php'), 'render-config', bundle, COMMIT, base, agentOnly]);
  assert.equal(result.status, 0, result.stdout + result.stderr);
  assert.equal(pinOf(agentOnly), null, 'an agent-only release never invents or clears a companion pin');

  const companion = addCompanion(bundle);
  const staged = path.join(root, 'with-companion.php');
  result = run('php', [path.join(TOOLS, 'release.php'), 'render-config', bundle, COMMIT, base, staged]);
  assert.equal(result.status, 0, result.stdout + result.stderr);
  assert.equal(pinOf(staged), companion.sha256);
  result = run('php', [path.join(TOOLS, 'release.php'), 'check-config', bundle, COMMIT, base, staged, '-']);
  assert.equal(result.status, 0, result.stdout + result.stderr);
  result = run('php', [path.join(TOOLS, 'release.php'), 'check-config', bundle, COMMIT, base, agentOnly, '-']);
  assert.notEqual(result.status, 0, 'a staged config that omits the bundled companion pin is refused');

  fs.writeFileSync(path.join(bundle, 'westy-companion-release.json'), JSON.stringify({ ...companion, teamIdentifier: 'ad-hoc' }));
  const adHoc = path.join(root, 'ad-hoc.php');
  result = run('php', [path.join(TOOLS, 'release.php'), 'render-config', bundle, COMMIT, base, adHoc]);
  assert.equal(result.status, 0, result.stdout + result.stderr);
  assert.equal(pinOf(adHoc), companion.sha256, 'an ad-hoc signed companion is pinned like a notarized one');

  for (const [field, value] of [['sourceCommit', 'f'.repeat(40)], ['companionVersion', '0.2.0'],
    ['bundleIdentifier', 'com.example.other'], ['teamIdentifier', 'bad'], ['extra', true]]) {
    const changed = { ...companion, [field]: value };
    fs.writeFileSync(path.join(bundle, 'westy-companion-release.json'), JSON.stringify(changed));
    const out = path.join(root, `refused-${field}.php`);
    result = run('php', [path.join(TOOLS, 'release.php'), 'render-config', bundle, COMMIT, base, out]);
    assert.notEqual(result.status, 0, `companion manifest with a changed ${field} is refused`);
    assert.equal(fs.existsSync(out), false);
  }
});

test('bundle validator proves the companion zip and refuses a half or altered companion',
  { skip: !haveMacTools && 'Linux bash/Go/PHP tools unavailable' }, (t) => {
    const validator = path.join(TOOLS, 'validate-bundle.sh');
    const good = makeBundle(t);
    addCompanion(good);
    let result = run('bash', [validator, good, COMMIT]);
    assert.equal(result.status, 0, result.stdout + result.stderr);

    const corrupt = makeBundle(t);
    addCompanion(corrupt);
    fs.appendFileSync(path.join(corrupt, 'westy-companion.zip'), 'x');
    result = run('bash', [validator, corrupt, COMMIT]);
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /companion zip size mismatch|companion zip SHA-256 mismatch/);

    const notZip = makeBundle(t);
    addCompanion(notZip, { magic: 'MZ\x00\x00' });
    result = run('bash', [validator, notZip, COMMIT]);
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /companion file is not a zip archive/);

    const manifestOnly = makeBundle(t);
    addCompanion(manifestOnly);
    fs.rmSync(path.join(manifestOnly, 'westy-companion.zip'));
    result = run('bash', [validator, manifestOnly, COMMIT]);
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /companion zip is missing or unsafe/);

    const zipOnly = makeBundle(t);
    addCompanion(zipOnly);
    fs.rmSync(path.join(zipOnly, 'westy-companion-release.json'));
    result = run('bash', [validator, zipOnly, COMMIT]);
    assert.notEqual(result.status, 0);
    assert.match(result.stderr, /unexpected top-level entries/);
  });

test('publisher places the companion zip before the config that pins it',
  { skip: !haveMacTools && 'Linux bash/Go/PHP tools unavailable' }, (t) => {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'milepost-mac-companion-publish-'));
    t.after(() => fs.rmSync(root, { recursive: true, force: true }));
    const bundle = makeBundle(t);
    const companion = addCompanion(bundle);
    const portal = path.join(root, 'portal');
    const backup = path.join(root, 'backups');
    const stage = path.join(root, 'stage');
    const shaFile = path.join(root, 'current-sha');
    fs.mkdirSync(path.join(portal, 'config'), { recursive: true });
    fs.mkdirSync(backup);
    fs.writeFileSync(path.join(root, 'production-operation.lock'), 'fixture-lock\n', { mode: 0o600 });
    fs.renameSync(makeConfig(path.join(portal, 'config'), true), path.join(portal, 'config', 'config.php'));
    fs.writeFileSync(shaFile, `${COMMIT}\n`);
    let result = run('bash', [path.join(TOOLS, 'prepare-stage.sh'), bundle, path.join(portal, 'config', 'config.php'), COMMIT, stage]);
    assert.equal(result.status, 0, result.stdout + result.stderr);
    assert.match(fs.readFileSync(path.join(stage, 'stage-metadata'), 'utf8'), /^companion_manifest_sha256=[0-9a-f]{64}$/m);
    result = run('bash', [path.join(TOOLS, 'publish-stage.sh'), stage, portal, backup, shaFile, COMMIT,
      path.join(root, 'production-operation.lock')]);
    assert.equal(result.status, 0, result.stdout + result.stderr);
    const live = path.join(portal, 'installers', 'mac', 'westy-companion.zip');
    assert.equal(sha256(live), companion.sha256);
    assert.equal(fs.statSync(live).mode & 0o777, 0o644);
    const probe = run('php', ['-r', '$c=include $argv[1];echo json_encode($c["mac_agent"]);', path.join(portal, 'config', 'config.php')]);
    assert.equal(probe.status, 0, probe.stdout + probe.stderr);
    const mac = JSON.parse(probe.stdout);
    assert.equal(mac.companion_sha256, companion.sha256);
    assert.equal(mac.future_key, 'preserve-me');
    const backupName = fs.readdirSync(backup).find((name) => name.startsWith('mac-agent-'));
    const receipt = fs.readFileSync(path.join(backup, backupName, 'publish-receipt'), 'utf8');
    assert.match(receipt, new RegExp(`^companion_sha256=${companion.sha256}$`, 'm'));
    assert.ok(fs.existsSync(path.join(backup, backupName, 'westy-companion-release.json')));
    const publish = read('tools/mac-release/publish-stage.sh');
    const companionMove = publish.indexOf('mv -fT -- "$tmp_companion" "$live_companion"');
    const configMove = publish.indexOf('"$tmp_config" "$live_config"');
    assert.ok(companionMove > 0 && configMove > companionMove, 'the companion zip exists before its pin is published');
  });

test('config renderer copies the live file and changes only the pin values', (t) => {
  if (!commandAvailable('php', ['--version'])) return t.skip('PHP CLI unavailable');
  const root = fs.mkdtempSync(path.join(os.tmpdir(), 'milepost-mac-config-text-'));
  t.after(() => fs.rmSync(root, { recursive: true, force: true }));
  const bundle = path.join(root, 'bundle');
  fs.mkdirSync(bundle);
  for (const arch of ['amd64', 'arm64']) fs.writeFileSync(path.join(bundle, `milepost-agent-${arch}`), `${arch} fixture`);
  makeManifest(bundle, ['amd64', 'arm64'].map((arch) => ({ arch, file: path.join(bundle, `milepost-agent-${arch}`) })));
  const activation = path.join(root, 'activation.php');
  fs.writeFileSync(activation, "<?php\nreturn ['westy' => ['key' => 'before']];\n");
  const oldA = 'a'.repeat(64);
  const oldB = 'b'.repeat(64);
  const text = `<?php
// The live config pulls part of its settings from another file; that must stay a require.
$activation = require ${JSON.stringify(activation)};
return [
  'db' => ['host' => 'private-db', 'pass' => 'fixture'],
  'westy' => $activation['westy'],
  'mac_agent' => [
    'enabled' => true,
    'sha256_amd64' => '${oldA}', // set by the release tools
    'sha256_arm64' => '${oldB}',
  ],
];
`;
  const base = path.join(root, 'live-config.php');
  fs.writeFileSync(base, text);
  const staged = path.join(root, 'staged.php');
  let result = run('php', [path.join(TOOLS, 'release.php'), 'render-config', bundle, COMMIT, base, staged]);
  assert.equal(result.status, 0, result.stdout + result.stderr);
  const amd = sha256(path.join(bundle, 'milepost-agent-amd64'));
  const arm = sha256(path.join(bundle, 'milepost-agent-arm64'));
  assert.equal(fs.readFileSync(staged, 'utf8'), text.replace(oldA, amd).replace(oldB, arm),
    'only the two pin values may change');
  result = run('php', [path.join(TOOLS, 'release.php'), 'check-config', bundle, COMMIT, base, staged, '-']);
  assert.equal(result.status, 0, result.stdout + result.stderr);

  fs.writeFileSync(activation, "<?php\nreturn ['westy' => ['key' => 'after']];\n");
  const probe = run('php', ['-r', '$c=include $argv[1];echo $c["westy"]["key"];', staged]);
  assert.equal(probe.stdout, 'after', 'the staged config still reads the activation file instead of a frozen copy');
});
