const test = require('node:test');
const assert = require('node:assert/strict');
const { createHash } = require('node:crypto');
const fs = require('node:fs');
const path = require('node:path');
const catalog = require('./repair_data_drive_catalog.js');

const read = file => fs.readFileSync(path.join(__dirname, '../..', file), 'utf8');
const native = () => read('agent/EightWestAgent/RecycleCleanup.cs');

test('only the five reviewed drive bodies map to their compiled letters', () => {
  const pins = read('portal/lib/script_catalog_pins.php');
  const compiled = [...native().matchAll(/\[\s*"([0-9a-f]{64})"\s*\]\s*=\s*'([A-Z])'/g)]
    .map(([, hash, letter]) => [letter, hash]).sort();
  const pinned = [...pins.matchAll(/'maint_recycle_cleanup_([a-z])'\s*=>\s*'([0-9a-f]{64})'/g)]
    .map(([, letter, hash]) => [letter.toUpperCase(), hash]).sort();
  const expected = catalog().map(({ letter, body }) => [letter, createHash('sha256').update(body, 'utf8').digest('hex')]);
  assert.deepEqual(pinned, expected);
  assert.deepEqual(compiled, expected);
});

test('native cleanup uses only the six reviewed NT file calls', () => {
  const code = native();
  assert.doesNotMatch(code, /Process\s*\.\s*Start|powershell|Add-Type|Reflection\s*\.\s*Emit/i);
  const imports = [...code.matchAll(/\[DllImport\(\s*"([^"]+)"([^\]]*)\)\]\s*private static extern int (\w+)\(/g)];
  assert.equal(imports.length, (code.match(/\bDllImport\b/g) || []).length);
  for (const [, library, options] of imports) {
    assert.equal(library, 'ntdll.dll');
    assert.doesNotMatch(options, /EntryPoint/);
  }
  assert.deepEqual(imports.map(match => match[3]).sort(), [
    'NtOpenFile', 'NtQueryDirectoryFile', 'NtQueryInformationFile',
    'NtQueryVolumeInformationFile', 'NtReadFile', 'NtSetInformationFile',
  ]);
});

test('the powershell job checks the built-in before calling the existing script runner', () => {
  const code = read('agent/EightWestAgent/JobRunner.cs');
  assert.ok(code.includes('Execute(type, payload, RecycleCleanup.Run, RunPowerShell)'), 'public runner delegates');
  const arm = /case "powershell":([\s\S]*?)case "cmd":/.exec(code)[1];
  assert.match(arm, /if \(RecycleCleanup\.TryMatch\(payload, out (?:var|char) letter\)\)\s*return runCleanup\(letter\);\s*return runPowerShell\(payload\);/);
});
