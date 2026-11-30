const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const crypto = require('node:crypto');
const path = require('node:path');

function catalogBody() {
  const lib = path.join(__dirname, '../../portal/lib');
  const source = fs.readFileSync(path.join(lib, 'script_catalog.php'), 'utf8').replaceAll('\r\n', '\n');
  const names = /const MP_EVENTLOG_SERVICES = \[([^\]]+)\]/.exec(source);
  assert.ok(names, 'fixed event-log service list');
  const services = [...names[1].matchAll(/'(\w+)'/g)].map(m => m[1]);
  assert.deepEqual(services, ['Spooler', 'Audiosrv', 'WSearch']);
  const template = /<<<'EVENTLOG_PS'\n([\s\S]+?)\nEVENTLOG_PS;/.exec(source);
  assert.ok(template, 'reviewed PowerShell body');
  const body = template[1].replace('__SERVICES__', services.map(n => "'" + n + "'").join(','));
  const digest = crypto.createHash('sha256').update(body).digest('hex');
  assert.ok(fs.readFileSync(path.join(lib, 'script_catalog_pins.php'), 'utf8')
    .includes("'diag_eventlog_system_services' => '" + digest + "'"), 'catalog body pin');
  return body;
}

if (process.argv.includes('--body')) {
  process.stdout.write(catalogBody());
} else {
  test('the event-log check reads bounded local facts and emits no event text', () => {
    const body = catalogBody();
    const commands = [...new Set(body.replaceAll('MP-CHECK-V1 ', '').match(/\b[A-Za-z]+-[A-Za-z]+\b/g))].sort();
    assert.deepEqual(commands, ['ConvertTo-Json', 'Get-CimInstance', 'Get-Date', 'Get-Service', 'Get-WinEvent']);
    assert.doesNotMatch(body, /\.Message\b|\.FormatDescription\(|\.ToXml\(|-ComputerName\b/i);
    assert.match(body, /Get-WinEvent .*?-MaxEvents 501/);
  });
}
