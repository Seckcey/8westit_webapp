'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');

const read = (name) => fs.readFileSync(path.join(REPO_ROOT, name), 'utf8');
const bash = ['C:\\Program Files\\Git\\bin\\bash.exe', 'bash'].find((candidate) =>
  spawnSync(candidate, ['-c', 'exit 0'], { encoding: 'utf8' }).status === 0);
const shellPath = (value) => value.replaceAll('\\', '/').replace(/^([A-Za-z]):\//, (_, drive) => `/${drive.toLowerCase()}/`);
const retired = ['public/mc-tunnel-kit/README.md', 'public/mc-tunnel-kit/mc-db-tunnel.service'];

function checked(command, args, cwd) {
  const result = spawnSync(command, args, { cwd, encoding: 'utf8' });
  assert.equal(result.status, 0, `${command}: ${result.stdout || ''}${result.stderr || ''}`);
  return result.stdout.trim();
}

test('operations references cannot be served from the portal source tree', () => {
  assert.equal(fs.existsSync(path.join(REPO_ROOT, 'portal/public/mc-tunnel-kit')), false);
  const walk = (dir) => {
    for (const item of fs.readdirSync(dir, { withFileTypes: true })) {
      const file = path.join(dir, item.name);
      if (item.isDirectory()) walk(file);
      else assert.equal(item.name.toLowerCase().endsWith('.service'), false, file);
    }
  };
  walk(path.join(REPO_ROOT, 'portal/public'));
  assert.ok(read('ops/mc-tunnel-kit/README.md').includes('inactive example'));
});

test('inactive tunnel example requires known host identity and a loopback listener', () => {
  const unit = read('ops/mc-tunnel-kit/mc-db-tunnel.service');
  assert.match(unit, /StrictHostKeyChecking=yes/);
  assert.match(unit, /-L 127\.0\.0\.1:13306:127\.0\.0\.1:3306/);
  assert.doesNotMatch(unit, /StrictHostKeyChecking=(?:accept-new|no)|-L (?:0\.0\.0\.0|\[?::)/);
});

test('emergency block is limited to the retired operations namespace', () => {
  const config = read('ops/mc-tunnel-kit/deny-public-operations.conf');
  const patterns = [...config.matchAll(/<LocationMatch "([^"]+)">/g)];
  assert.equal(patterns.length, 1);
  const pattern = new RegExp(patterns[0][1]);
  for (const url of ['/mc-tunnel-kit', '/mc-tunnel-kit/', ...retired.map(p => p.slice(6))]) {
    assert.equal(pattern.test(url), true, url);
  }
  for (const url of ['/login.php', '/api/checkin.php', '/installers/latest.msi', '/export.csv', '/mc-tunnel-kitchen', '/assets/README.md']) {
    assert.equal(pattern.test(url), false, url);
  }
  assert.equal((config.match(/Require all denied/g) || []).length, 1);
});

test('release policy refuses public operational artifacts while retaining ordinary files', { skip: !bash }, () => {
  const script = 'source tools/deploy/lib.sh; if mp_ext_is_forbidden "$1"; then printf denied; else printf allowed; fi';
  for (const file of [...retired, 'public/mc-tunnel-kit', 'PUBLIC/MC-TUNNEL-KIT/again.txt', 'public/backup.service', 'public/nested/backup.service']) {
    assert.equal(checked(bash, ['-c', script, 'policy-test', file], REPO_ROOT), 'denied', file);
  }
  for (const file of ['public/login.php', 'public/api/jobs.php', 'public/assets/site.css', 'public/assets/vendor/README.md', 'resources/ordinary.ps1']) {
    assert.equal(checked(bash, ['-c', script, 'policy-test', file], REPO_ROOT), 'allowed', file);
  }
  const baselineScript = 'source tools/deploy/lib.sh; if mp_ext_is_forbidden "$1" baseline; then printf denied; else printf allowed; fi';
  for (const file of ['public/mc-tunnel-kit/private.key', 'public/mc-tunnel-kit/backup.zip', 'public/other.pem', 'lib/binary.dll']) {
    assert.equal(checked(bash, ['-c', baselineScript, 'baseline-policy-test', file], REPO_ROOT), 'denied', file);
  }
});

test('canonical builder removes exposed baseline files and excludes relocated references', { skip: !bash }, (t) => {
  const fixture = fs.mkdtempSync(path.join(os.tmpdir(), 'milepost-ops-containment-'));
  t.after(() => {
    const parent = fs.realpathSync(os.tmpdir());
    const actual = fs.realpathSync(fixture);
    assert.equal(path.dirname(actual).toLowerCase(), parent.toLowerCase());
    assert.ok(path.basename(actual).startsWith('milepost-ops-containment-'));
    fs.rmSync(actual, { recursive: true, force: true });
  });
  const write = (name, value) => {
    const file = path.join(fixture, name);
    fs.mkdirSync(path.dirname(file), { recursive: true });
    fs.writeFileSync(file, value);
  };
  for (const file of ['lib.sh', 'build_release.sh']) write(`tools/deploy/${file}`, read(`tools/deploy/${file}`));
  write('portal/public/index.php', '<?php echo "ordinary route";\n');
  for (const file of retired) write(`portal/${file}`, 'synthetic operations fixture\n');
  const git = (...args) => checked('git', args, fixture);
  git('init', '-q');
  git('config', 'user.name', 'Synthetic containment test');
  git('config', 'user.email', 'containment-test@example.invalid');
  git('config', 'core.autocrlf', 'false');
  git('add', '.');
  git('-c', 'commit.gpgsign=false', 'commit', '-qm', 'synthetic exposed baseline');
  const base = git('rev-parse', 'HEAD');
  for (const file of retired) {
    fs.unlinkSync(path.join(fixture, 'portal', file));
    write(file.replace('public/', 'ops/'), 'synthetic relocated fixture\n');
  }
  git('add', '-A');
  git('-c', 'commit.gpgsign=false', 'commit', '-qm', 'remove exposed fixtures');
  const head = git('rev-parse', 'HEAD');
  const output = shellPath(path.join(fixture, 'candidate'));
  checked(bash, ['tools/deploy/build_release.sh', base, head, output], fixture);
  const deleted = fs.readFileSync(path.join(fixture, 'candidate/manifests/deletions.tsv'), 'utf8').trim().split('\n');
  assert.deepEqual(deleted, [...retired].sort());
  assert.equal(fs.readFileSync(path.join(fixture, 'candidate/manifests/changed.tsv'), 'utf8'), '');
  const baseline = fs.readFileSync(path.join(fixture, 'candidate/manifests/baseline.tsv'), 'utf8');
  for (const file of retired) assert.ok(baseline.includes(`${file}\t`));
  checked(bash, ['-c', 'source tools/deploy/lib.sh; mp_verify_baseline_manifest "$1/manifests/baseline.tsv"; mp_verify_changed_manifest "$1/manifests/changed.tsv" "$1/files"; mp_verify_deletions_manifest "$1/manifests/deletions.tsv"', 'manifest-test', output], fixture);
  fs.mkdirSync(path.join(fixture, 'candidate-extracted'));
  checked(bash, ['-c', 'source tools/deploy/lib.sh; mp_inspect_and_extract_archive "$1/milepost-release.tar.gz" "$1-extracted"', 'receiver-archive-test', output], fixture);
  assert.deepEqual(fs.readdirSync(path.join(fixture, 'candidate/files')), []);
  const archive = checked(bash, ['-c', 'tar -tzf "$1"', 'archive-test', `${output}/milepost-release.tar.gz`], fixture);
  assert.doesNotMatch(archive, /(?:ops\/|files\/public\/mc-tunnel-kit)/);
  write('portal/public/mc-tunnel-kit/again.txt', 'synthetic forbidden reintroduction\n');
  git('add', 'portal/public/mc-tunnel-kit/again.txt');
  git('-c', 'commit.gpgsign=false', 'commit', '-qm', 'synthetic forbidden candidate');
  const bad = spawnSync(bash, ['tools/deploy/build_release.sh', head, git('rev-parse', 'HEAD'), `${output}-denied`], { cwd: fixture, encoding: 'utf8' });
  assert.notEqual(bad.status, 0);
  assert.match(bad.stderr, /forbidden artifact/);
});
