const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const { createHash } = require('node:crypto');
const { execFileSync } = require('node:child_process');
const catalog = fs.readFileSync('portal/lib/script_catalog.php', 'utf8');

function scriptBody(key) {
  const entry = catalog.split("'key' => '" + key + "'")[1];
  assert.ok(entry, key);
  return /'body' => <<<'PS'\r?\n([\s\S]*?)\r?\nPS,/.exec(entry)[1];
}

test('the three original fixes and the Spooler undo retain their approved Git bytes', () => {
  const pins = {
    fix_restart_spooler: '676757a67e20d523e68cf18235fa24ed6c9b43af52597dbe6566afb8edf1fa5f',
    maint_clear_temp: 'b099fd9a792df9db61c43d0c883aa1f61f449f66845b0c64527cfb0c74be74e0',
    sec_defender_update_sigs: 'cdf9c96508d1d6875c27fed164f7305071dcdb5ddb9000dda6b05dd8bd6d5b52',
    undo_start_spooler: '57af4c7500de3f0af0e95ab1e51a5bd66913451f336c418bc9ac2e1e46a05698',
  };
  for (const [key, digest] of Object.entries(pins)) {
    // Account only for a uniformly CRLF checkout, as produced by Git on Windows.
    const bytes = scriptBody(key);
    const gitBytes = catalog.includes('\r\n') && !/(?<!\r)\n/.test(catalog) ? bytes.replace(/\r\n/g, '\n') : bytes;
    assert.equal(createHash('sha256').update(gitBytes).digest('hex'), digest, key);
  }
});

test('each registered undo has exactly one literal Spooler start and no other mutation', () => {
  const registry = fs.readFileSync('portal/lib/repair_recipes.php', 'utf8')
    .split('function westy_repair_rollbacks()')[1].split('\n}')[0];
  const keys = Array.from(registry.matchAll(/'(\w+)'\s*=>\s*\[\s*'prestate_probe'/g), m => m[1]);
  assert.deepEqual(keys, ['undo_start_spooler']);
  const cases = [];
  for (const key of keys) {
    const body = scriptBody(key);
    const start = 'Start-Service -Name Spooler';
    cases.push({ label: key, body, expected: true });
    const reject = (label, candidate) => cases.push({ label, body: candidate, expected: false });
    for (const plant of ['Stop-Service Spooler', 'Restart-Service Spooler', 'Set-Service Spooler',
      'Remove-Item x', 'iex "x"', '$service.Stop()', 'Get-Service Spooler > x', '& $service',
      start, 'param([string]$name)', 'while ($true) { exit 0 }']) {
      reject(plant, plant + '\n' + body);
    }
    for (const plant of ['', 'Start-Service -Name $service', 'Start-Service -Name BITS',
      'Start-Service -Name Spooler -PassThru']) reject(plant, body.replace(start, plant));
  }
  const windows = process.platform === 'win32';
  const out = execFileSync(windows ? 'powershell.exe' : 'pwsh',
    ['-NoProfile', '-NonInteractive', ...(windows ? ['-ExecutionPolicy', 'RemoteSigned'] : []),
      '-File', 'tests/repo/repair_rollback_guard.ps1'], { input: JSON.stringify(cases), encoding: 'utf8' });
  assert.equal(out.trim(), 'All undo controls passed');
});
