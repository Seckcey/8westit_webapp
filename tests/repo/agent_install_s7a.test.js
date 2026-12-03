'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { REPO_ROOT } = require('./_helpers');

const read = file => fs.readFileSync(path.join(REPO_ROOT, file), 'utf8');

test('Windows setup accepts share links and has no raw-key or MSI patch path', () => {
  for (const file of ['portal/public/download.php', 'portal/public/deploy.php']) {
    assert.doesNotMatch(read(file), /substr_replace|enroll_placeholder|\$_GET\s*\[\s*['"](?:k|key)['"]\s*\]|download\.php\?k=/, file);
  }
  assert.doesNotMatch(read('portal/lib/computer_setup.php'), /key_value/, 'resuming a setup link never reads its credential');
});

test('the install cleanup report uses read-only SQL', () => {
  const source = read('portal/cron/install_cleanup_report.php');
  const literals = source.matchAll(/^\s*\/\/[^\n]*|\/\*[\s\S]*?\*\/|("(?:\\.|[^"\\])*"|'(?:\\.|[^'\\])*')/gm);
  for (const [, literal] of literals) {
    if (literal && /(?:^['"]|;)\s*(?:SELECT|WITH|INSERT|UPDATE|DELETE|REPLACE|ALTER|SET)\b/i.test(literal)) {
      assert.doesNotMatch(literal, /\b(?:INSERT|UPDATE|DELETE|REPLACE|ALTER)\b|\bSET\s/i, 'the cleanup report must only read data');
    }
  }
});

// Follow local path, byte-buffer and handle assignments, including aliases. The SNMP config
// editor legitimately uses substr_replace on PHP source, and unrelated streams use fwrite.
function writesMsi(source) {
  if (!/\b(?:substr_replace|fwrite|file_put_contents)\s*\(/i.test(source)) return false;
  const variables = new Set();
  const refersToMsi = expression => /\.msi\b/i.test(expression)
    || (expression.match(/\$\w+/g) || []).some(name => variables.has(name));
  const assignments = [...source.matchAll(/(\$\w+)\s*=(?![=>])\s*([^;]+);/g)];
  let previous;
  do {
    previous = variables.size;
    for (const [, name, expression] of assignments) {
      if (refersToMsi(expression)) variables.add(name);
    }
  } while (variables.size !== previous);
  for (const [, argument] of source.matchAll(/\b(?:substr_replace|fwrite|file_put_contents)\s*\(\s*([^,;]+)/gi)) {
    if (refersToMsi(argument)) return true;
  }
  return false;
}

test('portal code never patches an MSI buffer or writes to an MSI file', () => {
  assert.ok(writesMsi("$p = '/x.msi'; $bytes = file_get_contents($p); substr_replace($bytes, $k, 0);"));
  assert.ok(writesMsi("$path = $dir . '/x.msi'; $h = fopen($path, 'wb'); fwrite($h, $bytes);"));
  assert.equal(writesMsi("$h = fopen('php://output', 'wb'); fwrite($h, fread($msi, 4096));"), false);
  const files = execFileSync('git', ['ls-files', '-co', '--exclude-standard', '-z', '--', 'portal/'],
    { cwd: REPO_ROOT, encoding: 'utf8' });
  for (const file of files.split('\0')) {
    if (!file || file.includes('/tests/') || file === 'portal/config/config.php' || path.basename(file).startsWith('.env')) continue;
    const source = read(file);
    if (!source.includes('\0')) assert.equal(writesMsi(source), false, file);
  }
});

test('the live Windows routes stay available until their S7b removal conditions are met', () => {
  assert.match(read('portal/public/deploy.php'), /&f=cmd/,
    'S7b-1 B1 keeps the .cmd until round B is published and installed, the fleet is on core, help is updated and 14 days of downloads are reviewed');
  const update = read('portal/lib/update.php');
  assert.match(update, /\$layout\s*=\s*version_compare\(\$current,\s*MP_WP_CLIENT_VERSION,\s*'>='\)\s*\?\s*'modular'\s*:\s*'embedded'/,
    'S7b-1 B2 keeps modular media until B1 is done and no Windows computer is below N');
  for (const directive of [update, read('portal/lib/windows_package.php')]) {
    assert.match(directive, /'authenticode'\s*=>\s*\[[^;]*?'allowed_thumbprints'\s*=>/,
      'S7b-3 B7 keeps thumbprints in update directives until the fleet is on N+2');
  }
  assert.match(read('portal/resources/immutable_installer_bootstrap.ps1'), /ENROLLKEY=/,
    'S7b-1 B3 keeps ENROLLKEY in the bootstrap until the .cmd is removed in B1');
});

test('Windows setup responses match the starting release and omit raw credentials', (t) => {
  try { execFileSync('php', ['-v'], { stdio: 'ignore' }); } catch {
    if (process.env.GITHUB_ACTIONS === 'true') assert.fail('php is unavailable in CI: the Windows setup response test must not skip');
    t.skip('php CLI not available locally');
    return;
  }
  execFileSync('php', ['portal/tests/install_cleanup_delivery_test.php'], { cwd: REPO_ROOT, stdio: 'pipe' });
});
