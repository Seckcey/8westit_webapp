'use strict';
/* Network scanning beside health: the gentle limits a scan claim sets must reach the agent, and the
   controller's own discovery config write must compare against the snapshot taken under the lock. */
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const read = (rel) => fs.readFileSync(path.join(__dirname, '..', '..', rel), 'utf8');

test('the collector API sends a discovery lease the claim\'s own limits', () => {
  const api = read('portal/public/api/snmp_collector.php');
  const branch = api.slice(api.indexOf("$lease['operation']='discovery';"), api.indexOf("json_out(['ok'=>true,'status'=>'assigned'"));
  assert.match(branch, /\$lease\['limits'\]=snmp_polling_discovery_api_limits\(\$claim\['lease'\]\);/);
  assert.doesNotMatch(branch, /'max_concurrency'=>32/);
  const polling = read('portal/lib/snmp_polling.php');
  assert.match(polling, /return is_array\(\$claimed\)\?array_replace\(\$defaults,\$claimed\):\$defaults;/);
});

test('the discovery steps write config against the locked snapshot, and report compensation', () => {
  const cron = read('portal/cron/snmp_health_pilot.php');
  assert.match(cron, /snmp_health_pilot_config_write_discovery\(\$from,\$to,\$operationToken,\$cas\?\$lockedConfigSnapshot:null\)/);
  assert.match(cron, /catch\(SnmpDiscoveryStepFailed\$e\)\{\$receipt\['compensation'\]=\$e->compensation;throw\$e;\}/);
  const lib = read('portal/lib/snmp_discovery_controller.php');
  assert.match(lib, /\(\$io\['write_config'\]\)\(false,true,true\)/);
  assert.match(lib, /if\(!\$configOff\)\$out\['admission'\]='KEPT_WITH_OPT_IN_RUN_DISABLE_DISCOVERY';/);
});
