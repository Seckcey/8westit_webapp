const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { execFileSync } = require('node:child_process');
const read = path => fs.readFileSync(path, 'utf8').replace(/\r\n/g, '\n');
const serviceCatalog = require('./repair_service_catalog');
const dataDriveCatalog = require('./repair_data_drive_catalog');
const cleanupCatalog = require('./repair_component_cleanup_catalog');
const updateCatalog = require('./repair_update_service_catalog');
const restartCatalog = require('./repair_restart_catalog');

test('R1/R2 every parameterless recipe passes its prefix checks or matches its reviewed body pin', () => {
  const registry = read('portal/lib/repair_recipes.php').split('function westy_repair_recipe(')[0];
  const keys = [...new Set(Array.from(registry.matchAll(/'catalog_key'\s*=>\s*'(\w+)'/g), match => match[1]))];
  const services = serviceCatalog();
  const drives = dataDriveCatalog();
  const updates = updateCatalog();
  assert.match(registry, /foreach \(MP_UPDATE_SERVICES as \$name=>\$entry\)/);
  keys.push(...Object.keys(updates).map(name => 'fix_update_service_' + name.toLowerCase()));
  const restart = restartCatalog();
  const cleanup = cleanupCatalog();
  const compact = require('./repair_compact_os_catalog');
  assert.match(registry, /foreach \(MP_RESTART_SERVICES as \$name=>\$entry\)/);
  keys.push(...services.map(entry => entry.key));
  assert.match(registry, /foreach \(MP_DATA_DRIVE_LETTERS as \$letter\)/);
  keys.push(...drives.map(entry => entry.key));
  assert.deepEqual(keys.sort(), ['fix_compact_os', 'fix_component_cleanup_low_disk', 'fix_restart_audiosrv', 'fix_restart_overdue', 'fix_restart_spooler', 'fix_restart_wsearch', 'fix_update_service_bits', 'fix_update_service_wuauserv', 'maint_clear_print_queue', 'maint_clear_temp',
    'maint_cpu_helper_baseline', 'maint_cpu_helper_restart', 'maint_memory_helper_baseline', 'maint_memory_helper_restart', 'maint_recycle_cleanup_d', 'maint_recycle_cleanup_e', 'maint_recycle_cleanup_f', 'maint_recycle_cleanup_g', 'maint_recycle_cleanup_h', 'sec_defender_update_sigs']);
  const catalog = read('portal/lib/script_catalog.php');
  const cases = [];
  for (const key of keys) {
    const sourceKey = key.replace(/^(maint_(?:memory|cpu)_helper)_baseline$/, '$1_restart');
    const entry = catalog.split("'key' => '" + sourceKey + "'")[1]?.split("\n        ],")[0];
    const service = services.find(service => service.key === key);
    const drive = drives.find(entry => entry.key === key);
    const update = Object.entries(updates).find(([name]) => key === 'fix_update_service_' + name.toLowerCase());
    const body = update?.[1].fix ?? service?.body ?? drive?.body ?? restart[key] ?? cleanup[key] ?? compact[key] ?? /'body' => <<<'PS'\n([\s\S]+?)\nPS,/.exec(entry)?.[1];
    assert.ok(body, key);
    cases.push({label: key, body, expected: true});
    if (update) {
      for (const [before, after] of [['Set-Service -Name ' + update[0], 'Set-Service -Name Spooler'],
        ["'MP-PRESTATE-V1", "Start-Service -Name " + update[0] + "\n'MP-PRESTATE-V1"], [' -StartupType Disabled', ' -StartupType Automatic']]) {
        const changed = body.replace(before, after);
        assert.notEqual(changed, body);
        cases.push({label: key + ' / ' + before, body: changed, expected: false});
      }
    }
    if (sourceKey === 'maint_memory_helper_restart') {
      // These edits exercise the complete-body pin. The Windows fixture runs the actual actions.
      for (const [label, candidate] of [
        ['early stop', body.replace("'MP-PRESTATE-V1", "Stop-Process -Id 1\n'MP-PRESTATE-V1")],
        ['different service', body.replace("Name='WSearch'; PassThru", "Name='Spooler'; PassThru")],
        ['different process', body.replace('Stop-Process -InputObject $live', 'Stop-Process -Id 1')],
        ['comment only', body + '\n# reviewed-body pin fixture'],
      ]) {
        assert.notEqual(candidate, body, 'expected a changed body for ' + label);
        cases.push({label: key + ' / hash pin rejects edit: ' + label, body: candidate, expected: false});
      }
    }
    if (drive) cases.push({label: key + ' / delete immediately before marker',
      body: body.replace("\n'MP-PRESTATE-V1", "\n[IO.File]::Delete('x')\n'MP-PRESTATE-V1"), expected: false});
    if (sourceKey === 'maint_cpu_helper_restart') {
      for (const [original, replacement] of [
        ["'MP-PRESTATE-V1", "Stop-Process -Id 1\n'MP-PRESTATE-V1"],
        ['Restart-Service -Name WSearch', 'Restart-Service -Name Spooler'],
        ['Stop-Process -InputObject $held', 'Stop-Process -Id $targetId'],
        ['$freshShare -lt 25', '$freshShare -lt 24'],
        ['$prestate.total_cpu_pct -ge 75', '$prestate.total_cpu_pct -ge 74'],
        ['$first.Values.Percent -ge $prestate.helper_cpu_pct', '$first.Values.Percent -gt $prestate.helper_cpu_pct'],
        ['$worker.Kill()', '$held.Kill()'],
        ['$worker.WaitForExit(120000)', '$worker.WaitForExit()'],
      ]) {
        const candidate = body.replace(original, replacement);
        assert.notEqual(candidate, body, original);
        cases.push({label: key + ' / ' + replacement, body: candidate, expected: false});
      }
      cases.push({label: key + ' / comment only', body: body + '\n# changed', expected: false});
    }
    // Exercised by the same parser as the catalog, with only the planted statement changed.
    for (const plant of ['Remove-Item x', 'Out-File x', 'Get-Date > x', 'Get-Process', '& $service',
      'iex "x"', 'whoami.exe', '[IO.File]::Delete("x")', '$env:Path = "x"', '$service.Status = "x"']) {
      cases.push({label: key + ' / ' + plant, body: plant + '\n' + body, expected: false});
    }
    cases.push({label: key + ' / parameter', body: 'param([string]$name)\n' + body, expected: false});
    cases.push({label: key + ' / placeholder', body: body + '\n"{{name}}"', expected: false});
    cases.push({label: key + ' / indirection', body: body + '\n$args[0]', expected: false});
    if (service) {
      cases.push({label: key + ' / successful unreadable exit', body: body.replace('  exit 1\n}', '  exit 0\n}'), expected: false});
      cases.push({label: key + ' / different first read', body: body.replace(/Get-Service -Name (Audiosrv|WSearch)/, 'Get-Service -Name Spooler'), expected: false});
      const other = services.find(entry => entry.key !== key);
      cases.push({label: key + ' / swapped missing-service label',
        body: body.replace(service.label + ' is not installed', other.label + ' is not installed'), expected: false});
    }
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
