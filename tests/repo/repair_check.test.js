const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { execFileSync } = require('node:child_process');

test('the scheduled print check reads one CIM class and emits one bounded metric', () => {
  const source = fs.readFileSync('portal/lib/script_catalog.php', 'utf8').replace(/\r\n/g, '\n');
  const entry = source.split("'key' => 'diag_print_jobs_stuck'")[1].split('\n        ],')[0];
  const body = /'body' => <<<'PS'\n([\s\S]+?)\nPS,/.exec(entry)[1];
  const cases = [{label: 'catalog check', body, expected: true}];
  for (const line of ['Remove-PrintJob -Id 1', 'Out-File x', 'Get-Date > x', 'Get-Date 2>&1',
    'Invoke-Expression "Get-Date"', '& Get-Date', '. Get-Date', 'param($job)', '$args', '$input',
    '# {{instance}}', '$count = 9999', '"MP-METRIC: custom_print_jobs_stuck=1"', 'Get-Date',
    '[IO.File]::WriteAllText("x","x")', 'Get-CimInstance Win32_PrintJob', '#requires -RunAsAdministrator']) {
    cases.push({label: line, body: line + '\n' + body, expected: false});
  }
  for (const [from, to] of [
    ['custom_print_jobs_stuck={0}', 'custom_x={0}'], ['[Math]::Min($count, 9999)', '$count'],
    ['9999)', '10000)'], ['Min($count', 'Max($count'], ['-Property', '-OutVariable'],
    ['TimeSubmitted,StatusMask', '*'], ['$count += 1', '$count += 1\n    $count'],
    ['$count += 1', '$count += 1\n    \'MP-METRIC: custom_print_jobs_stuck=1\''],
    ['-band 1121', '-band 1'], ['AddMinutes(-15)', 'AddMinutes(-1)'], ['$mask = $job.StatusMask', '$mask = $job.JobStatus'],
    ['throw \'Print job status is unavailable.\'', 'Get-Date'],
  ]) {
    assert.ok(body.includes(from), from);
    cases.push({label: to, body: body.replace(from, to), expected: false});
  }
  const windows = process.platform === 'win32';
  const result = execFileSync(windows ? 'powershell.exe' : 'pwsh',
    ['-NoProfile', '-NonInteractive', ...(windows ? ['-ExecutionPolicy', 'RemoteSigned'] : []),
      '-File', 'tests/repo/repair_check_guard.ps1'],
    {input: JSON.stringify(cases), encoding: 'utf8'});
  assert.equal(result.trim(), 'Checked ' + cases.length + ' bodies');
  const fixture = execFileSync(windows ? 'powershell.exe' : 'pwsh',
    ['-NoProfile', '-NonInteractive', ...(windows ? ['-ExecutionPolicy', 'RemoteSigned'] : []),
      '-File', 'portal/tests/repair_print_check_test.ps1'], {encoding: 'utf8'});
  assert.equal(fixture.trim(), 'PASS scheduled print check fixtures');
});
