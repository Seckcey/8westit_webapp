'use strict';

/** Static safety boundary for the default-off exact-device LLDP topology slice. */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

function read(rel) { return fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n'); }

const LIB = read('portal/lib/snmp_lldp_topology.php');
const API = read('portal/public/api/snmp_collector.php');
const REPORT = read('portal/public/api/snmp_report.php');
const AGENT = read('agent/EightWestAgent/SnmpLldpPolling.cs');
const COLLECTOR = read('agent/EightWestAgent/SnmpCollector.cs');
const MIGRATION = read('portal/db/migrations/2026-08-15_phase7_3_snmp_lldp_topology.sql');
const TENANCY = read('portal/lib/tenancy.php');
const RECLAIM = read('portal/lib/snmp_collector_contract.php');
const PILOT = read('portal/lib/snmp_health_pilot.php');
const RETIRE = read('portal/lib/snmp_network_alerts.php');
const ROLLUP = read('portal/cron/snmp_health_rollup.php');
const PAGE = read('portal/public/network_integrations.php');
const PRESENT = read('portal/lib/snmp_client_presentation.php');
const CI = read('.github/workflows/ci.yml');

test('LLDP is a separate exact-version capability and exact default-off gate', () => {
  assert.match(LIB, /MP_SNMP_LLDP_REPORT_KIND = 'milepost-snmp-lldp-report-v1'/);
  assert.match(LIB, /MP_SNMP_LLDP_CAPABILITY = 'snmp_lldp_topology'/);
  assert.match(LIB, /MP_SNMP_LLDP_AGENT_VERSION = '1\.21\.0'/);
  assert.match(LIB, /MP_SNMP_LLDP_INTERVAL_SEC = 3600/);
  assert.match(LIB, /\['lldp_topology_enabled'\] \?\? false\) === true/);
  assert.match(read('portal/config/config.sample.php'), /'lldp_topology_enabled'\s*=>\s*false/);
});

test('assignment priority is credential test, health, interface, LLDP, then discovery', () => {
  const claim = API.slice(API.indexOf('$claim=snmp_credential_test_claim'), API.indexOf('$bearer=bearer_token'));
  const order = ['snmp_credential_test_claim', 'snmp_health_claim', 'snmp_interface_claim',
    'snmp_lldp_claim', 'snmp_collector_claim'];
  let prior = -1;
  for (const marker of order) {
    const at = claim.indexOf(marker);
    assert.ok(at > prior, `${marker} must follow the preceding operation`);
    prior = at;
  }
  assert.match(API, /'operation'\]='lldp_poll'/);
  assert.match(API, /'max_neighbors'=>MP_SNMP_LLDP_MAX_NEIGHBORS,'deadline_sec'=>60/);
  assert.match(REPORT, /MP_SNMP_LLDP_REPORT_KIND[\s\S]*snmp_lldp_ingest_report/);
});

test('collector allows only fixed IEEE LLDP-MIB objects over SNMPv3', () => {
  for (const oid of [
    '1.0.8802.1.1.2.1.2.1.0', '1.0.8802.1.1.2.1.3.1.0', '1.0.8802.1.1.2.1.3.2.0',
    '1.0.8802.1.1.2.1.3.7.1.2', '1.0.8802.1.1.2.1.3.7.1.3', '1.0.8802.1.1.2.1.3.7.1.4',
    '1.0.8802.1.1.2.1.4.1.1.4', '1.0.8802.1.1.2.1.4.1.1.5',
    '1.0.8802.1.1.2.1.4.1.1.6', '1.0.8802.1.1.2.1.4.1.1.7',
    '1.0.8802.1.1.2.1.4.1.1.8', '1.0.8802.1.1.2.1.4.1.1.9',
    '1.0.8802.1.1.2.1.4.1.1.10', '1.0.8802.1.1.2.1.4.1.1.11',
    '1.0.8802.1.1.2.1.4.1.1.12',
  ]) assert.ok(AGENT.includes(`"${oid}"`), `missing fixed LLDP OID ${oid}`);
  assert.match(AGENT, /credential\.Protocol != "v3"/);
  assert.doesNotMatch(AGENT, /BulkWalk|SetMessage|WalkMode/);
  assert.doesNotMatch(LIB, /caller[_ -]?(?:oid|mib)|management_address|cdp/i);
});

test('collector walk and report transport are bounded and coherently fenced', () => {
  assert.match(AGENT, /LldpMaxNeighbors = 256/);
  assert.match(AGENT, /LldpMaxLocalPorts = 1024/);
  assert.match(AGENT, /LldpBulkMaxRepetitions = 16/);
  assert.match(AGENT, /LldpPageCeiling = 64/);
  assert.match(AGENT, /LldpFenceCoherent\(uptimeBefore, uptimeAfter, changeBefore, changeAfter\)/);
  assert.match(AGENT, /variable\.Id\.CompareTo\(previous\) <= 0/);
  assert.match(AGENT, /!IsOidWithinRoot\(rootOid, variable\.Id\.ToString\(\)\)/);
  assert.match(COLLECTOR, /TryPostBounded\(/,
    'the original poll budget must fence the in-flight report transport');
});

test('portal accepts only complete canonical snapshots and exact terminal replay', () => {
  assert.match(LIB, /function snmp_lldp_report_sanitize/);
  assert.match(LIB, /MP_SNMP_LLDP_MAX_NEIGHBORS/);
  assert.match(LIB, /function snmp_lldp_neighbor_key/);
  assert.match(LIB, /json_encode\(\$identity, JSON_UNESCAPED_SLASHES\)[\s\S]*hash\('sha256', \$json\)/);
  assert.match(LIB, /return \['status' => 'already_reported'/);
  assert.match(LIB, /terminal LLDP report does not match stored result/);
  assert.match(LIB, /is_present=0,[\s\S]*missing_since=COALESCE\(missing_since,\?\)/);
});

test('topology resolution is exact, same-client, subtype-aware, and never port-number inferred', () => {
  const snapshot = LIB.slice(LIB.indexOf('function snmp_lldp_client_snapshot'));
  assert.match(snapshot, /d\.client_id=\?/);
  assert.match(snapshot, /count\(\$remoteIds\) === 1/);
  assert.match(snapshot, /count\(\$matches\) === 1/);
  assert.match(snapshot, /\$subtype === 3/);
  assert.match(snapshot, /\$subtype === 1 \|\| \$subtype === 5/);
  const resolution = snapshot.slice(snapshot.indexOf('$interfaceMatches'), snapshot.indexOf("['neighbors'][]"));
  assert.doesNotMatch(resolution, /local_port_num[^\n]*(?:if_index|match)/i,
    'LLDP local port numbers must never be equated with IF-MIB ifIndex');
});

test('schema is inert, directly tenant-owned, and keeps latest topology separate from run evidence', () => {
  const executable = MIGRATION.slice(MIGRATION.indexOf('SET NAMES utf8mb4;'));
  assert.equal((executable.match(/CREATE TABLE IF NOT EXISTS/g) || []).length, 2);
  assert.doesNotMatch(executable, /^\s*(?:INSERT|UPDATE|DELETE|ALTER|DROP|TRUNCATE)\b/im);
  assert.match(MIGRATION, /CREATE TABLE IF NOT EXISTS network_lldp_runs/);
  assert.match(MIGRATION, /CREATE TABLE IF NOT EXISTS network_lldp_neighbors/);
  assert.match(MIGRATION, /neighbor_count BETWEEN 0 AND 256/);
  assert.match(MIGRATION, /UNIQUE KEY uq_netlldprun_generation \(tenant_id, profile_id, lease_generation\)/);
  assert.match(MIGRATION, /FOREIGN KEY \(tenant_id, device_id, last_lldp_run_id\)/);
  assert.doesNotMatch(executable, /\b(?:is_enabled|polling_enabled|schedule)\b/i);
});

test('every shared-lease lifecycle terminalizes LLDP before authority is cleared', () => {
  assert.match(RECLAIM, /UPDATE network_lldp_runs[\s\S]*run_status='cancelled'/);
  assert.match(RECLAIM, /lldp_runs_cancelled/);
  assert.match(PILOT, /no_lldp_work/);
  assert.match(PILOT, /UPDATE network_lldp_runs[\s\S]*finished_at=GREATEST\(started_at,NOW\(\)\)/);
  assert.match(RETIRE, /snmp_lldp_cancel_device_runs\([\s\S]*device_status='retired'/);
  assert.match(TENANCY, /network_lldp_runs_cancelled/);
  assert.match(ROLLUP, /snmp_lldp_close_stale_runs/);
  assert.match(ROLLUP, /snmp_lldp_prune_runs/);
});

test('both LLDP tables are in the direct-tenant closed world', () => {
  assert.match(TENANCY, /'network_lldp_neighbors'/);
  assert.match(TENANCY, /'network_lldp_runs'/);
});

test('presentation is read-only, per-device, and truthfully distinguishes unresolved neighbors', () => {
  assert.match(PAGE, /snmp_lldp_client_snapshot\(db\(\),tenant_require\(\),\$clientId\)/);
  assert.match(PAGE, /snmp_lldp_client_runtime_device_ids/);
  assert.match(PRESENT, /class="network-lldp-details"/);
  assert.match(PRESENT, />Unresolved</);
  assert.match(PRESENT, /Resolved LLDP links/);
  assert.doesNotMatch(PRESENT, /force-directed|canvas|d3\./i);
  assert.doesNotMatch(PAGE, /\b(?:INSERT|UPDATE|DELETE)\s+(?:INTO\s+)?network_lldp/i);
});

test('CI executes LLDP pure, runtime DB, verifier, migration DB, and Windows harness coverage', () => {
  for (const command of [
    'php portal/tests/snmp_lldp_topology_test.php',
    'php portal/tests/snmp_lldp_topology_db_test.php',
    'php tools/deploy/tests/snmp_lldp_topology_verifier_test.php',
    'php tools/deploy/tests/snmp_lldp_topology_migration_db_test.php',
  ]) assert.ok(CI.includes(command), `CI is missing ${command}`);
  assert.match(CI, /ALL 919 ASSERTIONS PASSED/);
});
