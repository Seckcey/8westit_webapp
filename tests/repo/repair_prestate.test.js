const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { execFileSync } = require('node:child_process');
const read = path => fs.readFileSync(path, 'utf8').replace(/\r\n/g, '\n');

test('R1/R2 every registered recipe has a read-only prefix and a static parameterless body', () => {
  const registry = read('portal/lib/repair_recipes.php').split('function westy_repair_recipe(')[0];
  const keys = [...new Set(Array.from(registry.matchAll(/'catalog_key'\s*=>\s*'(\w+)'/g), match => match[1]))];
  assert.deepEqual(keys.sort(), ['fix_restart_spooler', 'maint_clear_print_queue', 'maint_clear_temp', 'sec_defender_update_sigs']);
  const catalog = read('portal/lib/script_catalog.php');
  const cases = [];
  for (const key of keys) {
    const entry = catalog.split("'key' => '" + key + "'")[1].split("\n        ],")[0];
    const body = /'body' => <<<'PS'\n([\s\S]+?)\nPS,/.exec(entry)?.[1];
    assert.ok(body, key);
    cases.push({label: key, body, expected: true});
    // Exercised by the same parser as the catalog, with only the planted statement changed.
    for (const plant of ['Remove-Item x', 'Out-File x', 'Get-Date > x', 'Get-Process', '& $service',
      'iex "x"', 'whoami.exe', '[IO.File]::Delete("x")', '$env:Path = "x"', '$service.Status = "x"']) {
      cases.push({label: key + ' / ' + plant, body: plant + '\n' + body, expected: false});
    }
    cases.push({label: key + ' / parameter', body: 'param([string]$name)\n' + body, expected: false});
    cases.push({label: key + ' / placeholder', body: body + '\n"{{name}}"', expected: false});
    cases.push({label: key + ' / indirection', body: body + '\n$args[0]', expected: false});
    if (key === 'maint_clear_print_queue') {
      for (const path of ['$env:TEMP\\other', '$env:SystemRoot\\Windows', '$(Get-Date)\\PRINTERS']) {
        cases.push({label: key + ' / path ' + path, body: body.replace('$env:SystemRoot\\System32\\spool\\PRINTERS', path), expected: false});
      }
    }
  }
  const windows = process.platform === 'win32';
  const result = execFileSync(windows ? 'powershell.exe' : 'pwsh',
    ['-NoProfile', '-NonInteractive', ...(windows ? ['-ExecutionPolicy', 'RemoteSigned'] : []),
      '-File', 'tests/repo/repair_prestate_guard.ps1'],
    {input: JSON.stringify(cases), encoding: 'utf8'});
  assert.equal(result.trim(), 'Checked ' + cases.length + ' bodies');
});
