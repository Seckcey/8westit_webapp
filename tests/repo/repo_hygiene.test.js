'use strict';

/**
 * SECRET-PATTERN AND PROHIBITED-ARTIFACT GUARD — Phase 1A (test-only).
 *
 * The repository is PUBLIC. A leaked secret is a production incident, not a code-review nit.
 *
 * This scans the files CHANGED ON THIS BRANCH (relative to main) for:
 *   - credential-shaped literals (private keys, API keys, long secrets assigned to secret-ish names)
 *   - prohibited artifacts (installers, binaries, signing material, dumps, .env, config.php, archives)
 *
 * It also asserts the standing invariant that the real portal/config/config.php is never tracked.
 *
 * Reads files only. No network, no database, no production system, no Mission Control.
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');

const { REPO_ROOT, changedFiles } = require('./_helpers');

/* --------------------------------------------------------------------------
 * Prohibited artifacts — never commit these to a public repo.
 * ------------------------------------------------------------------------ */
const PROHIBITED_EXT = new Set([
  '.msi', '.exe', '.dll', '.cab',          // installers / binaries
  '.pfx', '.p12', '.snk', '.key', '.pem',  // signing + private key material
  '.zip', '.7z', '.tar', '.gz',            // archives (deploy bundles)
  '.sql.gz', '.dump', '.bak',              // database dumps / backups
  '.log',                                  // logs
]);

const PROHIBITED_NAMES = [
  /(^|\/)config\.php$/,          // the real portal config — secrets
  /(^|\/)\.env$/,                // env files
  /(^|\/)\.env\.[^/]*$/,         // .env.local etc (.env.sample is explicitly allowed below)
  /(^|\/)state\.json$/,          // agent state — holds the bearer token + RustDesk password
];

const NAME_ALLOWLIST = [
  /(^|\/)\.env\.sample$/,        // template only, no values
];

/* --------------------------------------------------------------------------
 * Secret-shaped content.
 *
 * Deliberately value-oriented: naming a config KEY (`service_secret`, `api_key`) in prose or in a
 * sample is fine and necessary. Assigning a long literal VALUE to one is not.
 * ------------------------------------------------------------------------ */
const SECRET_PATTERNS = [
  { name: 'private key block', re: /-----BEGIN (?:[A-Z ]+ )?PRIVATE KEY-----/ },
  { name: 'Anthropic API key', re: /\bsk-ant-[A-Za-z0-9_-]{20,}/ },
  { name: 'OpenAI-style API key', re: /\bsk-[A-Za-z0-9]{32,}/ },
  { name: 'AWS access key id', re: /\bAKIA[0-9A-Z]{16}\b/ },
  { name: 'GitHub token', re: /\bgh[pousr]_[A-Za-z0-9]{20,}/ },
  { name: 'Slack token', re: /\bxox[baprs]-[A-Za-z0-9-]{10,}/ },
  {
    name: 'secret assigned a long literal value',
    re: /\b(?:password|passwd|pwd|secret|api[_-]?key|apikey|auth[_-]?token|access[_-]?token|relay[_-]?key|app[_-]?secret|service[_-]?secret)\b\s*(?:=>|[:=])\s*['"][^'"\s]{12,}['"]/i,
  },
  {
    name: '64-hex secret near a secret keyword',
    re: /\b(?:secret|key|token|hash|password)\b[^\n]{0,40}\b[a-f0-9]{64}\b/i,
  },
];

/** Files whose whole purpose is to describe secret patterns — this test itself. */
const CONTENT_SCAN_SKIP = [/(^|\/)tests\/repo\/repo_hygiene\.test\.js$/];

const TEXT_EXT = new Set([
  '.md', '.js', '.mjs', '.cjs', '.json', '.php', '.sql', '.cs', '.ps1', '.yml', '.yaml',
  '.txt', '.css', '.html', '.xml', '.wxs', '.sample', '.csproj', '.gitignore',
]);

function isText(rel) {
  const ext = path.extname(rel).toLowerCase();
  return TEXT_EXT.has(ext) || !ext;
}

test('no prohibited artifact (installer, binary, key material, dump, .env, config.php) is added on this branch', (t) => {
  const changed = changedFiles();
  if (changed === null) {
    t.skip('git not available — cannot determine the change set');
    return;
  }

  const violations = [];
  for (const rel of changed) {
    if (NAME_ALLOWLIST.some((re) => re.test(rel))) continue;

    const lower = rel.toLowerCase();
    const ext = path.extname(lower);

    if (PROHIBITED_EXT.has(ext)) violations.push(`${rel}  (prohibited extension ${ext})`);
    if (PROHIBITED_NAMES.some((re) => re.test(rel))) violations.push(`${rel}  (prohibited filename)`);
  }

  assert.deepEqual(violations, [], `Prohibited artifact(s) in the change set:\n  ${violations.join('\n  ')}`);
});

test('no secret-shaped literal is introduced in the files changed on this branch', (t) => {
  const changed = changedFiles();
  if (changed === null) {
    t.skip('git not available — cannot determine the change set');
    return;
  }

  const violations = [];

  for (const rel of changed) {
    if (CONTENT_SCAN_SKIP.some((re) => re.test(rel))) continue;
    if (!isText(rel)) continue;

    const abs = path.join(REPO_ROOT, rel);
    if (!fs.existsSync(abs) || !fs.statSync(abs).isFile()) continue;

    const text = fs.readFileSync(abs, 'utf8');
    text.split(/\r?\n/).forEach((line, i) => {
      for (const p of SECRET_PATTERNS) {
        if (p.re.test(line)) {
          violations.push(`${rel}:${i + 1}  [${p.name}]`);
        }
      }
    });
  }

  assert.deepEqual(violations, [], `Possible secret(s) in the change set:\n  ${violations.join('\n  ')}`);
});

test('the real portal/config/config.php is never tracked by git (standing invariant)', (t) => {
  let tracked;
  try {
    tracked = execFileSync('git', ['ls-files', 'portal/config'], {
      cwd: REPO_ROOT,
      encoding: 'utf8',
    });
  } catch (_) {
    t.skip('git not available');
    return;
  }

  const files = tracked.split(/\r?\n/).map((s) => s.trim()).filter(Boolean);

  assert.ok(
    !files.includes('portal/config/config.php'),
    'portal/config/config.php must NEVER be tracked — it holds DB credentials, app_secret, service_secret, ' +
      'the RustDesk relay key, and the AI API key, and this repository is PUBLIC'
  );
  assert.ok(
    files.includes('portal/config/config.sample.php'),
    'the sample config (no values) should remain tracked'
  );
});

test('.gitignore still covers the secret config file', () => {
  const gi = fs.readFileSync(path.join(REPO_ROOT, '.gitignore'), 'utf8');
  assert.ok(
    /portal\/config\/config\.php/.test(gi),
    '.gitignore must keep ignoring portal/config/config.php'
  );
});
