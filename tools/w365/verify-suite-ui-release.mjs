import { execFileSync } from 'node:child_process';
import { createHash } from 'node:crypto';
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath } from 'node:url';

const scriptPath = fs.realpathSync.native(fileURLToPath(import.meta.url));
const lockFile = 'tools/w365/w365.lock.json';
const vendorDir = 'portal/public/assets/w365';
const manifestFile = 'w365-manifest.json';
const commitFormat = /^[a-f0-9]{40}$/i;
const hashFormat = /^[a-f0-9]{64}$/i;
const sha256 = bytes => createHash('sha256').update(bytes).digest('hex');
const isObject = value => value !== null && typeof value === 'object' && !Array.isArray(value);
const matches = (value, format) => typeof value === 'string' && format.test(value);

function checkLock(lock) {
  if (!isObject(lock)) return ['lock must be a JSON object'];
  const problems = [];
  if (lock.package !== 'w365') problems.push('lock.package must be w365');
  if (!matches(lock.repo, /^[a-z0-9][a-z0-9-]*\/[\w-][\w.-]*$/i)) problems.push('lock.repo must be owner/repository');
  if (!matches(lock.tag, /^v\d+\.\d+\.\d+$/)) problems.push('lock.tag must be vX.Y.Z');
  if (!matches(lock.commit, commitFormat)) problems.push('lock.commit must be a 40-digit hex SHA');
  if (!isObject(lock.asset)) {
    problems.push('lock.asset must be an object');
  } else {
    if (typeof lock.tag !== 'string' || lock.asset.name !== `w365-${lock.tag}.zip`) {
      problems.push('lock.asset.name must be w365-<tag>.zip');
    }
    if (!Number.isSafeInteger(lock.asset.bytes) || lock.asset.bytes <= 0) problems.push('lock.asset.bytes must be a positive integer');
    if (!matches(lock.asset.sha256, hashFormat)) problems.push('lock.asset.sha256 must be a 64-digit hex hash');
  }
  if (!matches(lock.manifest_sha256, hashFormat)) problems.push('lock.manifest_sha256 must be a 64-digit hex hash');
  if (lock.dest !== vendorDir) problems.push(`lock.dest must be ${vendorDir}`);
  return problems;
}

function checkVendoredFiles(base, lock, problems) {
  const manifestPath = path.join(base, manifestFile);
  if (!fs.lstatSync(base).isDirectory() || !fs.lstatSync(manifestPath).isFile()) {
    problems.push('vendored manifest must be a regular file in the package directory');
    return;
  }
  const bytes = fs.readFileSync(manifestPath);
  if (sha256(bytes) !== lock.manifest_sha256.toLowerCase()) {
    problems.push('vendored manifest SHA-256 mismatch');
    return;
  }
  const manifest = JSON.parse(bytes);
  if (manifest?.version !== lock.tag.slice(1)) problems.push('vendored manifest version differs from lock.tag');
  if (!isObject(manifest?.files)) {
    problems.push('vendored manifest.files must be an object');
    return;
  }

  // Open only regular files found under the package, using paths from the directory walk.
  const missing = new Set(Object.keys(manifest.files));
  function visit(dir, prefix) {
    for (const entry of fs.readdirSync(dir, { withFileTypes: true })) {
      const name = prefix + entry.name;
      const file = path.join(dir, entry.name);
      if (entry.isDirectory()) {
        visit(file, name + '/');
      } else if (name !== manifestFile) {
        if (!missing.delete(name)) {
          problems.push(`unexpected file: ${name}`);
        } else if (!entry.isFile()) {
          problems.push(`payload is not a regular file: ${name}`);
        } else {
          const expected = manifest.files[name]?.sha256;
          if (!matches(expected, hashFormat) || sha256(fs.readFileSync(file)) !== expected.toLowerCase()) {
            problems.push(`payload SHA-256 mismatch: ${name}`);
          }
        }
      }
    }
  }
  visit(base, '');
  for (const name of missing) problems.push(`missing payload: ${name}`);
}

function inspectLocal(repoRoot) {
  let lock;
  try {
    lock = JSON.parse(fs.readFileSync(path.join(repoRoot, lockFile)));
  } catch {
    return { problems: [`cannot read or parse ${lockFile}`] };
  }
  const problems = checkLock(lock);
  if (!problems.length) {
    try {
      checkVendoredFiles(path.join(repoRoot, lock.dest), lock, problems);
    } catch (error) {
      problems.push(`cannot verify vendored release: ${error.message}`);
    }
  }
  return { lock, problems };
}

export function verifyLocal({ repoRoot }) {
  return inspectLocal(repoRoot).problems;
}

function resolveTag(lock, gh) {
  const git = `repos/${lock.repo}/git`;
  function target(endpoint) {
    const response = gh(['api', endpoint]);
    try {
      return JSON.parse(response)?.object;
    } catch {
      throw new Error('gh tag lookup returned invalid JSON');
    }
  }
  let object = target(`${git}/ref/tags/${lock.tag}`);
  const seen = new Set();
  while (object?.type === 'tag' && matches(object.sha, commitFormat)) {
    if (seen.has(object.sha)) throw new Error('cycle in annotated release tag');
    seen.add(object.sha);
    object = target(`${git}/tags/${object.sha}`);
  }
  if (object?.type !== 'commit' || !matches(object.sha, commitFormat)) {
    throw new Error('release tag does not resolve to a commit');
  }
  return object.sha.toLowerCase();
}

function readArchivedManifest(run, archive) {
  let unzipMissing;
  try {
    return run('unzip', ['-p', archive, manifestFile]);
  } catch (error) {
    unzipMissing = error.code === 'ENOENT';
  }
  try {
    return run('tar', ['-xOf', archive, manifestFile]);
  } catch (error) {
    if (unzipMissing && error.code === 'ENOENT') throw new Error('missing tool: unzip or tar');
    throw new Error(`cannot read archived manifest ${manifestFile} with unzip or tar`);
  }
}

function checkRemoteRelease(lock, run, dir) {
  function gh(args) {
    try {
      return run('gh', args);
    } catch (error) {
      const step = args[0] === 'api' ? 'tag lookup' : 'release download';
      if (error.code === 'ENOENT') throw new Error(`missing tool: gh (${step})`);
      const status = Number.isInteger(error.status) ? ` (exit ${error.status})` : '';
      throw new Error(`gh ${step} failed${status}`);
    }
  }

  const commit = resolveTag(lock, gh);
  if (commit !== lock.commit.toLowerCase()) {
    throw new Error(`release tag ${lock.tag} commit mismatch: expected ${lock.commit}, found ${commit}`);
  }
  const archive = path.join(dir, lock.asset.name);
  if (fs.lstatSync(archive, { throwIfNoEntry: false })) throw new Error('release asset already exists in work directory');
  gh(['release', 'download', lock.tag, '--repo', lock.repo, '--pattern', lock.asset.name, '--dir', dir]);
  const file = fs.lstatSync(archive);
  if (!file.isFile()) throw new Error('downloaded release asset must be a regular file');
  if (file.size !== lock.asset.bytes) {
    throw new Error(`release asset size mismatch: expected ${lock.asset.bytes} bytes, found ${file.size}`);
  }
  if (sha256(fs.readFileSync(archive)) !== lock.asset.sha256.toLowerCase()) {
    throw new Error('release asset SHA-256 mismatch');
  }
  if (sha256(readArchivedManifest(run, archive)) !== lock.manifest_sha256.toLowerCase()) {
    throw new Error('archived manifest SHA-256 mismatch');
  }
}

// run(command, args) follows execFileSync: return stdout bytes, or throw on failure.
// A supplied workDir is caller-owned. Otherwise this call creates and cleans up its own.
export function verifyRemote({ repoRoot, run, workDir }) {
  const { lock, problems } = inspectLocal(repoRoot);
  if (problems.length) return problems;
  let scratch;
  try {
    const parent = workDir ?? os.tmpdir();
    const relative = path.relative(fs.realpathSync(repoRoot), fs.realpathSync(parent));
    if (relative !== '..' && !relative.startsWith('..' + path.sep) && !path.isAbsolute(relative)) {
      throw new Error('work directory must be outside the repository');
    }
    if (workDir === undefined) scratch = fs.mkdtempSync(path.join(parent, 'w365-release-'));
    checkRemoteRelease(lock, run, scratch ?? path.resolve(parent));
  } catch (error) {
    problems.push(error.message);
  } finally {
    if (scratch) {
      try {
        fs.rmSync(scratch, { recursive: true, force: true });
      } catch (error) {
        problems.push(`cannot remove temporary work directory: ${error.message}`);
      }
    }
  }
  return problems;
}

function runCommand(command, args) {
  // Git for Windows can put GNU tar ahead of the system tar that reads zip files.
  if (command === 'tar' && process.platform === 'win32' && process.env.SystemRoot) {
    const windowsTar = path.join(process.env.SystemRoot, 'System32', 'tar.exe');
    if (fs.existsSync(windowsTar)) command = windowsTar;
  }
  return execFileSync(command, args, { stdio: ['ignore', 'pipe', 'pipe'], windowsHide: true });
}

function main(args) {
  if (args.length > 1 || (args.length === 1 && args[0] !== '--remote')) {
    console.error('Usage: node tools/w365/verify-suite-ui-release.mjs [--remote]');
    return 2;
  }
  const repoRoot = path.resolve(path.dirname(scriptPath), '..', '..');
  const remote = args.length === 1;
  const problems = remote ? verifyRemote({ repoRoot, run: runCommand }) : verifyLocal({ repoRoot });
  if (problems.length) {
    for (const problem of problems) console.error(problem.replace(/[\r\n]+/g, ' '));
    return problems.some(problem => problem.startsWith('missing tool:')) ? 2 : 1;
  }
  console.log(remote
    ? 'Verified the w365 release tag, zip, manifest and all vendored payloads.'
    : 'Verified the w365 manifest and all vendored payloads against the lock.');
  return 0;
}

const entryPath = process.argv[1];
if (entryPath && fs.existsSync(entryPath) && fs.realpathSync.native(entryPath) === scriptPath) {
  process.exitCode = main(process.argv.slice(2));
}
