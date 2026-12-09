const test = require('node:test');
const assert = require('node:assert/strict');
const { createHash } = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const read = file => fs.readFileSync(path.join(REPO_ROOT, file), 'utf8').replace(/\r\n/g, '\n');
const catalog = read('portal/lib/script_catalog.php');
const pins = read('portal/lib/script_catalog_pins.php');
function body(key) {
  if (key === 'fix_compact_os') return require('./repair_compact_os_catalog')[key];
  const entry = catalog.split("'key' => '" + key + "'")[1]?.split(/'key'\s*=>/)[0];
  const match = entry?.match(/'body'\s*=>\s*<<<'PS'\n([\s\S]*?)\nPS,/);
  assert.ok(match, 'catalog nowdoc for ' + key);
  return match[1];
}
function pin(key) {
  const match = pins.match(new RegExp("'" + key + "'\\s*=>\\s*'([0-9a-f]{64})'"));
  assert.ok(match, 'literal pin for ' + key);
  return match[1];
}

test('temp body deletes only by handle', () => {
  const script = body('maint_clear_temp');
  assert.ok(!/Remove-Item|-Recurse\b|\[(?:System\.)?IO\.File\]::Delete|\$env:TEMP\b|GetTempPath/i.test(script),
    'the cleanup must use file handles and literal roots');
  for (const name of ['SystemRoot', 'WindowsTemp', 'UsersRoot', 'ProfileTempTail']) {
    assert.match(script, new RegExp('^\\s*\\$' + name + '\\s*=\\s*[\'"]', 'im'));
  }
  assert.match(script, /SystemDrive/i);
  assert.match(script, /NtSetInformationFile/i);
  assert.match(script, /Open-Entry[^\r\n]+(?:\s0\b|-share\s+0\b)/i);
  const prestate = script.indexOf('MP-PRESTATE-V1');
  const deletion = script.search(/^\s*(?:[^#\n=]+=\s*)?Remove-Unit\b/im);
  assert.ok(prestate >= 0 && deletion > prestate, 'emit prestate before deleting a unit');
});
test('allow-recipe bodies are ASCII and pinned', () => {
  for (const key of ['maint_clear_temp', 'fix_compact_os']) {
    const script = body(key);
    assert.doesNotMatch(script, /[^\t\n\x20-\x7e]/);
    assert.equal(createHash('sha256').update(script).digest('hex'), pin(key), key);
  }
});
test('recycle bodies and pins are untouched', () => {
  const hashes = {
    d: 'eeb8b6ddccbaf5d1f4d772c5b7cfd5cbf720a55defd031a481eb275bb017815f',
    e: '1c4e589d170f8ea0d640e8483ae5c2f5adb8cbadcb1ef85241f1ba7528b6ed80',
    f: '1ccd7257244f7551f9e048773c6f9a63136d009631a41e05d8f81709b1873d28',
    g: '47b89b69a1b9b644cc457587a09e60495ef9b9ab56662c91a3bc863e784b582e',
    h: '7628202c5de498616810585df4cb564b384b8c685300fe337fe3ba6df8cb9bb8',
  };
  for (const [drive, hash] of Object.entries(hashes)) assert.equal(pin('maint_recycle_cleanup_' + drive), hash);
});
test('stale temp cleanup claims are gone', () => {
  for (const file of ['portal/lib/westy_repair.php', 'portal/lib/westy_capability_policy.php',
    'docs/WESTY_HARDWARE_OUTCOMES.md', 'docs/SELF_HEALING_V2_SLICE1.md', 'docs/westy-capability-policy.md']) {
    assert.ok(!/Old recursive\/profile cleanup cannot|Windows ?Temp-only|older than 24 hours directly inside|remains the bounded Windows system-temp preview/i.test(read(file)), file);
  }
});

test('temp cleanup history scopes its evidence to the tenant', () => {
  const code = read('portal/lib/repair_recipes.php').match(/^function westy_temp_cleanup_tried\([\s\S]*?^}/m)?.[0];
  assert.ok(code && /\btenant_id\b/i.test(code) && /\btenant_require\(/.test(code));
  assert.doesNotMatch(code, /tenant_prepare\s*\([^;]*\bFROM agents\b(?:(?!\bJOIN\b)[^;])*;/i);
});
