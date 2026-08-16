'use strict';

/** Read-only repository guard for the client-facing SNMP interface snapshot surface. */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const config = read('portal/config/config.sample.php');
const presentation = read('portal/lib/snmp_client_presentation.php');
const page = read('portal/public/network_integrations.php');
const networkAlerts = read('portal/lib/snmp_network_alerts.php');
const interfaces = read('portal/lib/snmp_interfaces.php');
const interfaceHistory = read('portal/lib/snmp_interface_history.php');
const interfaceHistoryData = read('portal/public/snmp_interface_history_data.php');
const appJs = read('portal/public/assets/js/app.js');
const collectorContract = read('portal/lib/snmp_collector_contract.php');
const healthAssignment = read('portal/lib/snmp_health_assignment.php');
const pilot = read('portal/lib/snmp_health_pilot.php');
const rollup = read('portal/cron/snmp_health_rollup.php');
const css = read('portal/public/assets/css/app.css');
const render = read('portal/lib/render.php');
const tenancy = read('portal/lib/tenancy.php');
const design = read('docs/PHASE_7_3_SNMP_FOUNDATION.md');
const roadmap = read('docs/MILEPOST_PRODUCT_ROADMAP.md');
const controlPlane = read('docs/contracts/CONTROL_PLANE_API_V1.md');
const interfaceMigration = read('portal/db/migrations/2026-08-14_phase7_3_snmp_interfaces.sql');
const interfaceHistoryMigration = read('portal/db/migrations/2026-08-16_phase7_3_snmp_interface_history.sql');
const interfaceCollector = read('agent/EightWestAgent/SnmpInterfacePolling.cs');

test('interface collection is an exact default-off gate with no activation UI', () => {
  const start = config.indexOf("'network_snmp' => [");
  const block = config.slice(start, config.indexOf('],', start) + 2);
  assert.match(block, /'interfaces_enabled'\s*=>\s*false/);
  assert.doesNotMatch(page + presentation, /action[^\n]*(?:enable|activate)[^\n]*interface/i);
  assert.doesNotMatch(presentation, /name=["']interfaces_enabled["']/i);
  assert.doesNotMatch(presentation, /(?:button|input|select)[^>]*(?:poll|collect)[^>]*interface/i);
});

test('page makes one helper-owned tenant/client snapshot read and embeds no interface SQL', () => {
  assert.match(page, /require_once __DIR__ \. '\/\.\.\/lib\/snmp_interfaces\.php';/);
  assert.strictEqual((page.match(/snmp_interface_client_snapshot\(/g) || []).length, 1);
  assert.match(page, /snmp_interface_client_snapshot\(db\(\),tenant_require\(\),\$clientId\)/);
  assert.match(page, /'interface_runtime_device_ids'\]=snmp_interface_client_runtime_device_ids\(/,
    'presentation readiness must be derived for exact in-pilot devices');
  assert.match(presentation, /isset\(\$interfaceRuntimeDeviceIds\[\$deviceId\]\)/,
    'a client-global runtime bit must never label an out-of-pilot device as collecting');
  assert.match(page, /'schema_available'=>false,'devices'=>\[\]/);
  assert.doesNotMatch(page, /\b(?:FROM|JOIN|UPDATE|INTO)\s+network_interface_(?:runs|interfaces)\b/i);
});

test('latest interface disclosure and lazy history stay nested under the exact saved device and never total ports', () => {
  const articleStart = presentation.indexOf('<article class="network-device-row"');
  const interfaceRender = presentation.indexOf('render_snmp_client_interfaces(', articleStart);
  const articleEnd = presentation.indexOf('</article>', articleStart);
  assert.ok(articleStart >= 0 && interfaceRender > articleStart && articleEnd > interfaceRender);
  assert.match(presentation, /Latest saved snapshot/);
  assert.match(presentation, /latest retained interface state is read-only history/i);
  assert.match(presentation, /Missing from latest snapshot/);
  for (const label of ['Learning', 'Current', 'Reset detected', 'Unavailable']) {
    assert.ok(presentation.includes(label), `rate state ${label} is visible`);
  }
  assert.doesNotMatch(presentation, /<canvas|Total traffic|aggregate traffic|sum(?:med)? traffic/i);
  assert.match(presentation, /Exact saved interface only\. Ports are never combined\./);
  assert.match(presentation, /foreach\(\['6h','24h','7d','30d','90d'\]as\$range\)/);
  assert.match(css, /\.network-interface-details,\.network-lldp-details\{grid-column:1\/-1/,
    'device-level disclosure must span the two-column saved-device layout');
  assert.doesNotMatch(render, /MP_ASSET_VER',\s*'20260814b'/,
    'the interface CSS change must advance the cache-busting asset version');
});

test('unapplied schema, no snapshot, failed attempt, and absent retained rows remain distinct', () => {
  assert.match(presentation, /protected interface database update is not installed/);
  assert.match(presentation, /No interface snapshot has been saved for this device/);
  assert.match(presentation, /latest interface check did not complete/);
  assert.match(presentation, /No retained per-interface values are available/);
  assert.match(presentation, /Latest interface attempt finished/);
  assert.doesNotMatch(presentation, /observed_at.*\?\?.*finished_at/);
});

test('current rates require exact per-interface discontinuity evidence end to end', () => {
  assert.match(interfaceCollector,
    /IfCounterDiscontinuityTimeOid\s*=\s*"1\.3\.6\.1\.2\.1\.31\.1\.1\.1\.19"/);
  assert.match(interfaceCollector, /\["counter_discontinuity_ticks"\]/);
  for (const oid of [
    '1.3.6.1.2.1.2.2.1.13', '1.3.6.1.2.1.2.2.1.14',
    '1.3.6.1.2.1.2.2.1.19', '1.3.6.1.2.1.2.2.1.20',
  ]) assert.ok(interfaceCollector.includes(oid), `fixed reliability OID ${oid} is collected`);
  assert.match(interfaceCollector, /milepost-snmp-interface-report-v2/);
  assert.match(interfaces,
    /\$priorDiscontinuity[\s\S]*!==\$counterDiscontinuityTicks[\s\S]*'state'=>'reset'/,
    'a changed IF-MIB discontinuity value must suppress the delta as reset evidence');
  assert.match(interfaces, /!is_int\(\$discontinuity\)/,
    'the untrusted report accepts only an exact JSON integer or null for the uint32 evidence');
  assert.match(interfaceMigration, /counter_discontinuity_ticks\s+BIGINT UNSIGNED NULL/);
  assert.match(interfaceMigration,
    /rate_state = 'current'[\s\S]*counter_discontinuity_ticks IS NOT NULL[\s\S]*in_bps IS NOT NULL/);
  assert.match(design, /RFC 2863[\s\S]*ifCounterDiscontinuityTime/);
  assert.match(controlPlane,
    /ifCounterDiscontinuityTime[\s\S]*cannot produce a current rate/);
  assert.match(controlPlane,
    /Counter32 `ifInDiscards`[\s\S]*Counter32 regression is unavailable rather than a guessed wrap/);
  assert.match(controlPlane,
    /`interface_poll` carries one exact saved non-retired device[\s\S]*256-interface and 60-second limits/);
});

test('all four interface snapshot and history tables are in the direct-tenant closed world', () => {
  const start = tenancy.indexOf('function tenant_scoped_tables');
  const block = tenancy.slice(start, tenancy.indexOf('];', start));
  assert.match(block, /'network_interface_runs'/);
  assert.match(block, /'network_interfaces'/);
  assert.match(block, /'network_interface_metric_samples'/);
  assert.match(block, /'network_interface_metric_rollups'/);
  assert.match(tenancy, /function mp_network_interface_lifecycle_tables_present[\s\S]*network_interface_runs[\s\S]*network_interfaces/);
});

test('interface history is immutable, bounded, exact-scoped, and presentation-only', () => {
  assert.match(interfaceHistory, /function snmp_interface_history_source\(string \$range\)/);
  for (const range of ['6h', '24h', '7d', '30d', '90d']) {
    assert.match(interfaceHistory, new RegExp(`'${range}'\\s*=>`), `range ${range} is server-owned`);
  }
  assert.match(interfaceHistory,
    /SELECT i\.if_name,i\.if_alias,i\.if_descr FROM network_interfaces i[\s\S]*d\.tenant_id=\? AND d\.client_id=\?/,
    'chart reads re-prove exact tenant/client/device ownership');
  assert.match(interfaceHistory, /LIMIT 2048/);
  assert.match(interfaceHistory, /LIMIT 5000/,
    'each raw or rollup series has a hard row ceiling');
  assert.match(interfaceHistoryData, /require_admin\(\)/);
  assert.match(interfaceHistoryData, /\(\$_SERVER\['REQUEST_METHOD'\]\?\?''\)!=='GET'/);
  assert.match(interfaceHistoryData, /client_dashboard_find_client\(db\(\),\$clientId\)===null/);
  assert.match(appJs, /fetch\('snmp_interface_history_data\.php\?' \+ query\.toString\(\)/);
  assert.match(appJs, /document\.createElementNS\(ns, name\)/);
  assert.match(appJs, /while \(node\.firstChild\) node\.removeChild\(node\.firstChild\)/,
    'history SVG is constructed from fixed DOM nodes rather than server markup');
  assert.match(interfaceHistoryMigration,
    /UNIQUE KEY uq_netifmetricsample_run_interface[\s\S]*tenant_id, device_id, interface_run_id, if_index/);
  assert.doesNotMatch(interfaceHistoryMigration,
    /^\s*(?:INSERT|UPDATE|DELETE|REPLACE|ALTER|DROP|TRUNCATE)\b/im,
    'the protected schema is inert and additive');
});

test('one-way device retirement cancels interface work before the device becomes retired', () => {
  const start = networkAlerts.indexOf('function snmp_network_device_retire(');
  const end = networkAlerts.indexOf('/** Count unacknowledged network incidents', start);
  assert.ok(start >= 0 && end > start);
  const retirement = networkAlerts.slice(start, end);
  const cancel = retirement.indexOf('snmp_interface_cancel_device_runs(');
  const retire = retirement.indexOf("SET d.device_status='retired'");
  assert.ok(cancel >= 0 && retire > cancel,
    'running exact-device interface work must be terminal before the device status changes');
  assert.match(retirement, /snmp_interfaces\.php/,
    'retirement loads the additive interface lifecycle helper when its code is present');
  assert.match(interfaces,
    /function snmp_interface_cancel_device_runs[\s\S]*snmp_interface_lifecycle_schema_present\(\$pdo\)/,
    'retirement distinguishes a genuinely absent interface schema from partial or unreadable lifecycle state');
  assert.doesNotMatch(page + '\n' + presentation + '\n' + retirement,
    /(?:unretire|restore|reactivate|activate|enable)_device/i,
    'the surface has no device resurrection or activation action');
});

test('every running-interface cancellation seam invalidates retained traffic rates first', () => {
  for (const [name, source, startNeedle, endNeedle] of [
    ['materialization replacement', interfaces, 'function snmp_interface_materialize_assignment(', 'function snmp_interface_uint64('],
    ['renew stop', interfaces, 'function snmp_interface_renew(', 'function snmp_interface_release('],
    ['interface release', interfaces, 'function snmp_interface_release(', 'function snmp_interface_cancel_device_runs('],
    ['device retirement', interfaces, 'function snmp_interface_cancel_device_runs(', 'function snmp_interface_prune_runs('],
    ['stale maintenance', interfaces, 'function snmp_interface_close_stale_runs(', 'function snmp_interface_prune_runs('],
  ]) {
    const start = source.indexOf(startNeedle);
    const end = endNeedle === '' ? source.length : source.indexOf(endNeedle, start);
    assert.ok(start >= 0 && end > start, `${name} seam exists`);
    const block = source.slice(start, end);
    const quiet = block.indexOf("rate_state='unavailable'");
    const cancel = block.indexOf("run_status='cancelled'");
    assert.ok(quiet >= 0 && cancel > quiet, `${name} quiets retained rates before cancelling running work`);
  }
  assert.match(rollup, /\$staleInterfacesClosed=\$interfaceReady\?snmp_interface_close_stale_runs\(\$pdo,\$tenantId\):0/,
    'the real maintenance cron uses the atomic captured-batch stale-run helper');
  const interfaceClaim = interfaces.slice(
    interfaces.indexOf('function snmp_interface_claim('),
    interfaces.indexOf('function snmp_interface_materialize_assignment('));
  assert.match(interfaceClaim, /snmp_collector_reclaim_profile_work\(\$pdo,\$tenantId,\$profileId,\$clock\)/,
    'an interface takeover closes every stranded shared-profile operation under its profile lock');
  const reclaim = collectorContract.slice(
    collectorContract.indexOf('function snmp_collector_reclaim_profile_work('),
    collectorContract.indexOf('/** All five tables are required'));
  assert.ok(reclaim.indexOf('$quiet=') >= 0
    && reclaim.indexOf('$cancelInterfaces=') > reclaim.indexOf('$quiet='),
  'shared-profile reclaim invalidates interface rates before cancelling interface work');
  assert.match(reclaim, /UPDATE network_scan_runs[\s\S]*UPDATE network_poll_runs[\s\S]*UPDATE network_interface_runs/,
    'shared-profile reclaim terminalizes discovery, health, then interface families under one profile lock');
  assert.match(collectorContract,
    /function snmp_collector_claim[\s\S]*snmp_collector_reclaim_profile_work\(\$pdo,\$tenantId,\(int\)\$profile\['id'\],\$clock\)/,
    'discovery takeover uses the shared reclaim seam');
  assert.match(healthAssignment,
    /function snmp_health_claim[\s\S]*snmp_collector_reclaim_profile_work\(\$pdo,\$tenantId,\$profileId,\$clock\)/,
    'health takeover uses the shared reclaim seam');
  const genericRelease = collectorContract.slice(collectorContract.indexOf('function snmp_collector_release('));
  assert.ok(genericRelease.indexOf('$quietInterfaces=') >= 0
    && genericRelease.indexOf('$cancelInterfaces=') > genericRelease.indexOf('$quietInterfaces='),
  'generic release invalidates interface rates before its interface-run cancellation');
  const pilotStop = pilot.slice(pilot.indexOf('function snmp_health_pilot_db_stop('));
  assert.ok(pilotStop.indexOf('$quietInterfaces=') >= 0
    && pilotStop.indexOf('$cancelInterfaces=') > pilotStop.indexOf('$quietInterfaces='),
  'pilot stop invalidates interface rates before its interface-run cancellation');
  assert.match(tenancy,
    /UPDATE network_interfaces i[\s\S]*rate_state = 'unavailable'[\s\S]*UPDATE network_interface_runs[\s\S]*run_status = 'cancelled'/,
    'tenant suspension invalidates rates before terminalizing interface work');
});

test('pilot stop serializes tenant and exact profiles before cancelling shared-lease work', () => {
  const start = pilot.indexOf('function snmp_health_pilot_db_stop(');
  const block = pilot.slice(start);
  const tenantLock = block.indexOf('SELECT status FROM tenants WHERE id=? FOR UPDATE');
  const profileLock = block.indexOf('ORDER BY id FOR UPDATE');
  const healthCancel = block.indexOf('UPDATE network_poll_runs');
  const interfaceCancel = block.indexOf('UPDATE network_interface_runs');
  const leaseClear = block.indexOf('UPDATE network_scan_profiles SET is_enabled=0');
  assert.ok(start >= 0 && tenantLock >= 0 && profileLock > tenantLock && healthCancel > profileLock
    && interfaceCancel > healthCancel && leaseClear > interfaceCancel,
  'tenant-first/profile-locked stop must drain all run families before shared lease authority');
  assert.match(block, /\$lockedProfileIds!==\$profileIds[\s\S]*pilot stop profile fence refused/,
    'stop refuses partial profile ownership before any cancellation');
});

test('design and roadmap record the default-off accepted interface-history release', () => {
  assert.match(design, /network_snmp\.interfaces_enabled` gate with no activation control/i);
  assert.match(design, /Rates are stored and shown per direction and per interface only/i);
  assert.match(design, /never summed because physical ports, VLANs, bonds, tunnels/i);
  assert.match(design, /protected interface migrations and initial 1\.19\.0 runtime shipped with `interfaces_enabled=false`/i);
  assert.match(design, /Agent 1\.20\.0[\s\S]*superseded it only on the exact RPM collector/i);
  assert.match(design, /Agent 1\.21\.0[\s\S]*superseded 1\.20\.0 on that same exact collector/i);
  assert.match(roadmap, /Agent 1\.21\.0 is signed,[\s\S]*immutable-published with[\s\S]*`fleet_wide=false`[\s\S]*installed only on RPM-DC1/i);
  assert.match(roadmap, /history canary[\s\S]*72 exact[\s\S]*interface samples[\s\S]*every SNMP gate[\s\S]*off\/quiet state/i);
  assert.match(roadmap, /LLDP boundary remains default-off[\s\S]*There is no activation UI/i);
  assert.match(design, /Agent 1\.21\.0[\s\S]*ifInDiscards[\s\S]*milepost-snmp-interface-report-v2/);
  assert.match(design, /2\/90\/730 days/);
  assert.match(roadmap,
    /Agent 1\.21\.0 adds fixed per-interface error\/discard counters[\s\S]*bounded hour\/day rollups[\s\S]*lazy per-interface charts/i);
});
