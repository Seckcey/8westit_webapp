'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const { spawnSync } = require('node:child_process');
const { createHash } = require('node:crypto');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const lockFile = 'tools/w365/w365.lock.json';
const vendorDir = 'portal/public/assets/w365';
const manifestFile = 'w365-manifest.json';
const verifier = () => import('../../tools/w365/verify-suite-ui-release.mjs');
const readLock = root => JSON.parse(fs.readFileSync(path.join(root, lockFile)));
const writeJson = (file, value) => fs.writeFileSync(file, JSON.stringify(value));

function tempDir(t) {
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'w365-provenance-'));
  t.after(() => fs.rmSync(dir, { recursive: true, force: true }));
  return dir;
}

function copyRelease(t) {
  const root = tempDir(t);
  fs.mkdirSync(path.dirname(path.join(root, lockFile)), { recursive: true });
  fs.copyFileSync(path.join(REPO_ROOT, lockFile), path.join(root, lockFile));
  fs.cpSync(path.join(REPO_ROOT, vendorDir), path.join(root, vendorDir), { recursive: true });
  return root;
}

test('the documented current release agrees with the provenance lock', () => {
  const lock = readLock(REPO_ROOT);
  const doc = fs.readFileSync(path.join(REPO_ROOT, 'docs/SHARED_SUITE_UI.md'), 'utf8');
  const release = doc.split(/^## Current package release\r?$/m)[1]?.split(/^## /m)[0];
  assert.ok(release, 'Current package release section');
  assert.equal(release.match(/published `([^`]+)` release/)?.[1], lock.tag);
  assert.equal(release.match(/reviewed source\s+`([^`]+)`/)?.[1], lock.commit);
  const asset = release.match(/`([^`]+\.zip)` is ([\d,]+) bytes, SHA-256\s+`([^`]+)`/);
  assert.ok(asset, 'asset name, byte count and SHA-256');
  assert.equal(asset[1], lock.asset.name);
  assert.equal(Number(asset[2].replaceAll(',', '')), lock.asset.bytes);
  assert.equal(asset[3], lock.asset.sha256);
  assert.equal(release.match(/manifest SHA-256 is\s+`([^`]+)`/)?.[1], lock.manifest_sha256);
});

test('the real lock verifies locally and names the upstream used by the sync script', async () => {
  const { verifyLocal } = await verifier();
  const script = fs.readFileSync(path.join(REPO_ROOT, 'tools/w365/sync-suite-ui.sh'), 'utf8');
  assert.equal(readLock(REPO_ROOT).repo, script.match(/^REPO="([^"]+)"/m)?.[1]);
  assert.deepEqual(verifyLocal({ repoRoot: REPO_ROOT }), []);
});

for (const [change, edit, expected] of [
  ['an edited payload', dir => fs.appendFileSync(path.join(dir, 'w365.css'), '\r\n'), /payload.*SHA-256.*w365\.css/i],
  ['a missing payload', dir => fs.unlinkSync(path.join(dir, 'w365.css')), /missing.*w365\.css/i],
  ['an extra nested file', dir => fs.writeFileSync(path.join(dir, 'marks/extra'), ''), /unexpected.*marks\/extra/i],
  ['a changed manifest', dir => fs.appendFileSync(path.join(dir, manifestFile), '\r\n'), /manifest.*SHA-256/i],
]) {
  test('local verification reports ' + change, async t => {
    const { verifyLocal } = await verifier();
    const repoRoot = copyRelease(t);
    edit(path.join(repoRoot, vendorDir));
    assert.match(verifyLocal({ repoRoot }).join('\n'), expected);
  });
}

for (const [field, edit] of [
  ['package', lock => { lock.package = 'other'; }],
  ['repo', lock => { lock.repo = ''; }],
  ['tag', lock => { lock.tag = 'invalid'; }],
  ['commit', lock => { lock.commit = 'abc'; }],
  ['asset.name', lock => { lock.asset.name = 'different.zip'; }],
  ['asset.bytes', lock => { lock.asset.bytes = 0; }],
  ['asset.sha256', lock => { lock.asset.sha256 = 'bad'; }],
  ['manifest_sha256', lock => { lock.manifest_sha256 = 'bad'; }],
  ['dest', lock => { lock.dest = '.'; }],
]) {
  test('local verification names an invalid lock field ' + field, async t => {
    const { verifyLocal } = await verifier();
    const repoRoot = copyRelease(t);
    const lock = readLock(repoRoot);
    edit(lock);
    writeJson(path.join(repoRoot, lockFile), lock);
    const problems = verifyLocal({ repoRoot });
    assert.ok(problems.some(problem => problem.includes(field)), problems.join('\n'));
  });
}

test('local verification reports a well-formed but incorrect manifest hash in the lock', async t => {
  const { verifyLocal } = await verifier();
  const repoRoot = copyRelease(t);
  const lock = readLock(repoRoot);
  lock.manifest_sha256 = '0'.repeat(64);
  writeJson(path.join(repoRoot, lockFile), lock);
  assert.match(verifyLocal({ repoRoot }).join('\n'), /manifest.*SHA-256/i);
});

test('local verification reports a non-string tag without coercing it', async t => {
  const { verifyLocal } = await verifier();
  const repoRoot = copyRelease(t);
  const lock = readLock(repoRoot);
  lock.tag = { toString: null };
  writeJson(path.join(repoRoot, lockFile), lock);
  assert.match(verifyLocal({ repoRoot }).join('\n'), /lock\.tag/);
});

test('local verification requires the manifest version to match the lock tag', async t => {
  const { verifyLocal } = await verifier();
  const repoRoot = copyRelease(t);
  const lock = readLock(repoRoot);
  lock.tag += '9';
  lock.asset.name = 'w365-' + lock.tag + '.zip';
  writeJson(path.join(repoRoot, lockFile), lock);
  assert.match(verifyLocal({ repoRoot }).join('\n'), /manifest.*version/i);
});

// Only the command boundary is faked. The verifier reads and hashes actual files.
function remoteFixture(t) {
  const repoRoot = copyRelease(t);
  const workDir = tempDir(t);
  const lock = readLock(repoRoot);
  const upstream = {
    ref: { type: 'commit', sha: lock.commit },
    tags: new Map(),
    asset: Buffer.from([0x50, 0x4b, 0x00, 0xff, 0x80]),
    manifest: fs.readFileSync(path.join(repoRoot, vendorDir, manifestFile)),
  };
  lock.asset.bytes = upstream.asset.length;
  lock.asset.sha256 = createHash('sha256').update(upstream.asset).digest('hex');
  writeJson(path.join(repoRoot, lockFile), lock);

  const git = `repos/${lock.repo}/git`;
  function run(command, args) {
    if (command === 'gh' && args[0] === 'api') {
      const endpoint = args[1];
      if (endpoint === `${git}/ref/tags/${lock.tag}`) return JSON.stringify({ object: upstream.ref });
      const sha = endpoint.slice((git + '/tags/').length);
      if (endpoint === `${git}/tags/${sha}` && upstream.tags.has(sha)) {
        return JSON.stringify({ object: upstream.tags.get(sha) });
      }
    }
    const archive = path.join(workDir, lock.asset.name);
    if (command === 'gh' && args[0] === 'release') {
      assert.deepEqual(args.slice(0, 3), ['release', 'download', lock.tag]);
      assert.equal(args[args.indexOf('--repo') + 1], lock.repo);
      assert.equal(args[args.indexOf('--pattern') + 1], lock.asset.name);
      assert.equal(args[args.indexOf('--dir') + 1], workDir);
      fs.writeFileSync(archive, upstream.asset);
      return Buffer.alloc(0);
    }
    if (command === 'unzip' || command === 'tar') {
      const flag = command === 'unzip' ? '-p' : '-xOf';
      assert.deepEqual(args, [flag, archive, 'w365/' + manifestFile]);
      return upstream.manifest;
    }
    assert.fail('unexpected command or endpoint: ' + [command, ...args].join(' '));
  }
  return { repoRoot, workDir, run, upstream, lock };
}

test('remote verification accepts the reviewed tag, zip and archived manifest', async t => {
  const { verifyRemote } = await verifier();
  assert.deepEqual(verifyRemote(remoteFixture(t)), []);
});

test('remote verification follows annotated tags through to the commit', async t => {
  const { verifyRemote } = await verifier();
  const fixture = remoteFixture(t);
  const outer = { type: 'tag', sha: 'a'.repeat(40) };
  const inner = { type: 'tag', sha: 'b'.repeat(40) };
  fixture.upstream.tags.set(outer.sha, inner);
  fixture.upstream.tags.set(inner.sha, fixture.upstream.ref);
  fixture.upstream.ref = outer;
  assert.deepEqual(verifyRemote(fixture), []);
});

for (const [change, edit, expected] of [
  ['a moved tag', s => { s.ref.sha = '0'.repeat(40); }, /tag.*commit/i],
  ['a different asset size', s => { s.asset = s.asset.subarray(1); }, /asset.*(size|bytes)/i],
  ['a different asset hash', s => { s.asset[0] ^= 1; }, /asset.*SHA-256/i],
  ['a different archived manifest', s => { s.manifest = Buffer.concat([s.manifest, Buffer.from('\r\n')]); }, /archived manifest.*SHA-256/i],
]) {
  test('remote verification reports ' + change, async t => {
    const { verifyRemote } = await verifier();
    const fixture = remoteFixture(t);
    edit(fixture.upstream);
    assert.match(verifyRemote(fixture).join('\n'), expected);
  });
}

test('remote verification reports a failed gh lookup', async t => {
  const { verifyRemote } = await verifier();
  const fixture = remoteFixture(t);
  fixture.run = () => { throw Object.assign(new Error('lookup failed'), { status: 1 }); };
  assert.match(verifyRemote(fixture).join('\n'), /tag.*gh|gh.*tag/i);
});

function missingTool() {
  return Object.assign(new Error('command unavailable'), { code: 'ENOENT' });
}

test('remote verification falls back to tar when unzip is unavailable', async t => {
  const { verifyRemote } = await verifier();
  const fixture = remoteFixture(t);
  function run(command, args) {
    if (command === 'unzip') throw missingTool();
    return fixture.run(command, args);
  }
  assert.deepEqual(verifyRemote({ ...fixture, run }), []);
});

test('remote verification identifies missing archive readers', async t => {
  const { verifyRemote } = await verifier();
  const fixture = remoteFixture(t);
  function run(command, args) {
    if (command === 'unzip' || command === 'tar') throw missingTool();
    return fixture.run(command, args);
  }
  assert.match(verifyRemote({ ...fixture, run }).join('\n'), /missing tool.*unzip.*tar/i);
});

test('a local failure stops remote verification before the first command', async t => {
  const { verifyRemote } = await verifier();
  const fixture = remoteFixture(t);
  fs.unlinkSync(path.join(fixture.repoRoot, vendorDir, 'w365.css'));
  let calls = 0;
  const problems = verifyRemote({ ...fixture, run: () => { calls++; } });
  assert.match(problems.join('\n'), /missing.*w365\.css/i);
  assert.equal(calls, 0);
});

test('remote verification keeps downloads outside the repository', async t => {
  const { verifyRemote } = await verifier();
  const fixture = remoteFixture(t);
  const problems = verifyRemote({ ...fixture, workDir: fixture.repoRoot });
  assert.match(problems.join('\n'), /work.*outside.*repo/i);
  assert.equal(fs.existsSync(path.join(fixture.repoRoot, fixture.lock.asset.name)), false);
});

test('a missing gh executable is a named problem', async t => {
  const { verifyRemote } = await verifier();
  const fixture = remoteFixture(t);
  const run = () => { throw missingTool(); };
  assert.match(verifyRemote({ ...fixture, run }).join('\n'), /^missing tool: gh/i);
});

test('a failed download cleans up its private temporary directory', async t => {
  const { verifyRemote } = await verifier();
  const fixture = remoteFixture(t);
  let dir;
  function run(command, args) {
    if (command === 'gh' && args[0] === 'release') {
      dir = args[args.indexOf('--dir') + 1];
      fs.writeFileSync(path.join(dir, fixture.lock.asset.name), 'partial');
      throw new Error('download failed');
    }
    return fixture.run(command, args);
  }
  const problems = verifyRemote({ repoRoot: fixture.repoRoot, run });
  assert.match(problems.join('\n'), /gh release download failed/i);
  assert.ok(dir);
  assert.equal(fs.existsSync(dir), false);
});

const cliFile = 'tools/w365/verify-suite-ui-release.mjs';
function cli(root, ...args) {
  const result = spawnSync(process.execPath, [path.join(root, cliFile), ...args], { encoding: 'utf8' });
  assert.ifError(result.error);
  return result;
}

test('the local CLI prints one success line', () => {
  const result = cli(REPO_ROOT);
  assert.equal(result.status, 0, result.stderr);
  assert.equal(result.stderr, '');
  assert.match(result.stdout.trim(), /^[^\r\n]*w365[^\r\n]*$/i);
});

test('the CLI exits 1 and prints each lock problem on its own line', t => {
  const root = copyRelease(t);
  fs.copyFileSync(path.join(REPO_ROOT, cliFile), path.join(root, cliFile));
  const lock = readLock(root);
  lock.commit = '';
  lock.dest = '';
  writeJson(path.join(root, lockFile), lock);
  const result = cli(root);
  assert.equal(result.status, 1);
  const lines = result.stderr.trim().split(/\r?\n/);
  assert.equal(lines.length, 2);
  assert.ok(lines.some(line => line.includes('commit')));
  assert.ok(lines.some(line => line.includes('dest')));
});

test('the CLI exits 2 on bad usage', () => {
  const result = cli(REPO_ROOT, '--unknown');
  assert.equal(result.status, 2);
  assert.match(result.stderr, /usage/i);
});
