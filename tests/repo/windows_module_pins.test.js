'use strict';
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const agent = path.resolve(__dirname, '../../agent');
const read = file => fs.readFileSync(path.join(agent, file), 'utf8');

for (const [prefix, manifest] of [['Execution', 'EndpointRuntime'], ['ComputerUse', 'CuaRuntime']]) {
  test(prefix + ' compiled module identity agrees with the release manifest', () => {
    const runtime = JSON.parse(read(manifest + '/runtime.json'));
    const source = read('EndpointRuntime/ModulePins.cs');
    for (const [suffix, field] of [['Version', 'release'], ['Filename', 'filename'], ['Sha256', 'sha256'], ['Size', 'size']]) {
      const literal = typeof runtime[field] === 'number' ? String(runtime[field]) : JSON.stringify(runtime[field]);
      assert.ok(source.includes(prefix + suffix + ' = ' + literal + ';'), field);
    }
    if (runtime.provider_id) assert.ok(source.includes('ExecutionBuildIdentity = ' + JSON.stringify(runtime.provider_id) + ';'));
    const module = prefix === 'Execution' ? ['execution', 'Runtime'] : ['computer_use', 'Cua'];
    assert.ok(source.replace(/\s+/g, ' ').includes('ModulePin ' + prefix + ' = new ModulePin("' + module[0] +
      '", ' + prefix + 'Version, ' + prefix + 'Filename, "' + module[1] + '", ' + prefix + 'Size, ' + prefix + 'Sha256)'));
  });
}

test('a failed first heartbeat cannot start the module fetcher', () => {
  assert.match(read('EightWestAgent/Worker.cs'), /var pending = RunCoreHeartbeatPhase\(\);\s*QueueRustDeskProvisioningIfDue\(\);\s*if \(_coreHealthy\) _modules\?\.CoreHealthy/);
});

test('module HTTPS permits exactly TLS 1.2 and 1.3', () => {
  const assignment = read('EightWestAgent/ModuleTransfer.cs').match(/SslProtocols\s*=\s*([^}\n]+(?:\n\s*\|[^}\n]+)?)/);
  assert.ok(assignment);
  assert.deepEqual(assignment[1].trim().split(/\s*\|\s*/).map(name => name.split('.').pop()).sort(), ['Tls12', 'Tls13']);
});

test('module rejection stays within the service process', () => {
  for (const file of ['EndpointRuntime/ModuleStore.cs', 'EightWestAgent/ModuleFetcher.cs', 'WestyDesktop/CompanionContext.cs'])
    assert.ok(!/ListenForRejection|ReportExecutionRejection|ExecutionModule\.Recheck/.test(read(file)), file);
  assert.ok(read('EightWestAgent/Worker.cs').includes('_endpointTerminal.RejectedImage = _modules.BadImage'));
});
