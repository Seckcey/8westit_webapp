'use strict';

/**
 * Phase 7.3 SNMP foundation repository guard. Files only: no DB, network, or runtime action.
 * It pins the deliberate boundary that this slice is inert control-plane groundwork, not a
 * collector hidden behind a nominally disabled switch.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const migration = read('portal/db/migrations/2026-08-13_phase7_3_snmp_foundation.sql');
const helper = read('portal/lib/snmp_foundation.php');
const collector = read('portal/lib/snmp_collector_contract.php');
const config = read('portal/config/config.sample.php');
const capabilities = read('portal/lib/capabilities.php');
const tenancy = read('portal/lib/tenancy.php');
const worker = read('agent/EightWestAgent/Worker.cs');
const agentProject = read('agent/EightWestAgent/EightWestAgent.csproj');
const workflow = read('.github/workflows/ci.yml');
const design = read('docs/PHASE_7_3_SNMP_FOUNDATION.md');

const tables = [
  'network_credentials',
  'network_scan_profiles',
  'network_collectors',
  'network_scan_runs',
  'network_devices',
  'network_device_addresses',
];

test('migration is additive, empty, directly tenant-owned, and default-disabled', () => {
  const created = [...migration.matchAll(/CREATE TABLE IF NOT EXISTS\s+([a-z_]+)/gi)].map((m) => m[1]);
  const executable = migration.replace(/\/\*[\s\S]*?\*\//g, '');
  assert.deepStrictEqual(created, tables);
  assert.doesNotMatch(executable, /(?:^|;)\s*(?:INSERT|REPLACE|UPDATE|DELETE)\b/i);

  for (const name of tables) {
    const start = migration.indexOf(`CREATE TABLE IF NOT EXISTS ${name}`);
    assert.notStrictEqual(start, -1, `${name} exists`);
    const end = migration.indexOf(';', start);
    const block = migration.slice(start, end);
    assert.match(block, /\btenant_id\s+INT UNSIGNED NOT NULL\b/, `${name} has direct required tenant ownership`);
    assert.match(block, new RegExp(`CONSTRAINT\\s+fk_[a-z_]+_tenant\\s+FOREIGN KEY \\(tenant_id\\) REFERENCES tenants\\(id\\)`, 'i'), `${name} tenant FK`);
    assert.match(block, /DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin/i, `${name} binary UTF-8 collation`);
  }

  assert.match(migration, /network_credentials[\s\S]*?is_active\s+TINYINT\(1\) NOT NULL DEFAULT 0/i);
  assert.match(migration, /network_scan_profiles[\s\S]*?is_enabled\s+TINYINT\(1\) NOT NULL DEFAULT 0/i);
  assert.match(migration, /network_collectors[\s\S]*?is_enabled\s+TINYINT\(1\) NOT NULL DEFAULT 0/i);
  assert.match(migration, /lease_token_hash\s+CHAR\(64\)[\s\S]*?ascii_bin\s+NULL/i);
  assert.match(migration, /lease_generation\s+BIGINT UNSIGNED NOT NULL DEFAULT 0/i);
  assert.match(migration, /CONSTRAINT ck_netprof_lease_state CHECK/i);
  assert.match(migration, /protocol_version\s+ENUM\('v3','v2c'\)/i);
  assert.doesNotMatch(migration, /\b(?:network_interfaces|network_neighbors|network_metrics|network_alerts|network_traps)\b/i);
});

test('configuration has three strict gates and no credential value', () => {
  const start = config.indexOf("'network_snmp' => [");
  assert.notStrictEqual(start, -1);
  const block = config.slice(start, config.indexOf('],', start) + 2);
  assert.match(block, /'discovery_enabled'\s*=>\s*false/);
  assert.match(block, /'polling_enabled'\s*=>\s*false/);
  assert.match(block, /'allow_v2c'\s*=>\s*false/);
  assert.match(block, /'max_profile_hosts'\s*=>\s*4096/);
  assert.match(block, /'collector_lease_sec'\s*=>\s*180/);
  assert.match(block, /'collector_stale_after_sec'\s*=>\s*180/);
  assert.doesNotMatch(block, /(?:community|auth_secret|privacy_secret)\s*=>/i);
});

test('collector contract is server-only, authenticated-agent-derived, and lease fenced', () => {
  assert.match(collector, /function snmp_collector_claim\(\s*PDO \$pdo,\s*int \$authenticatedAgentId/);
  assert.match(collector, /function snmp_collector_renew\(/);
  assert.match(collector, /function snmp_collector_release\(/);
  assert.match(collector, /hash\('sha256', \$token\)/);
  assert.match(collector, /FOR UPDATE/);
  assert.match(collector, /lease_generation/);
  assert.match(collector, /MP_SNMP_COLLECTOR_CAPABILITY/);
  assert.doesNotMatch(collector, /\b(?:snmpget|snmpwalk|snmp2_|snmp3_|fsockopen|stream_socket_client|curl_exec|UdpClient|new\s+Socket)\b/i);
  assert.doesNotMatch(collector, /secret_enc\s*(?:=>|,)/i);
  assert.doesNotMatch(collector, /api\//i);
});

test('foundation helper is pure and enforces closed security vocabulary', () => {
  assert.match(helper, /\['v3','v2c'\]/);
  assert.match(helper, /\['auth_priv','auth_no_priv'\]/);
  assert.match(helper, /\['sha256','sha1'\]/);
  assert.match(helper, /\$privacy\s*!==\s*'aes128'/);
  assert.match(helper, /\$privacy\s*!==\s*'none'/);
  assert.match(helper, /aes-256-gcm/i);
  assert.match(helper, /milepost:snmp:v1\|tenant=/);
  assert.match(helper, /FILTER_FLAG_IPV4/);
  assert.doesNotMatch(helper, /\b(?:snmpget|snmpwalk|snmp2_|snmp3_|fsockopen|stream_socket_client|curl_exec|UdpClient|new\s+Socket)\b/i);
  assert.doesNotMatch(helper, /\b(?:db|tenant_query|tenant_prepare)\s*\(/);
});

test('capability is registered but no shipped agent advertises or depends on SNMP', () => {
  assert.match(capabilities, /'snmp_collector'\s*=>[\s\S]*?'min_version'\s*=>\s*null/);
  const start = worker.indexOf('AdvertisedCapabilities');
  const advertised = worker.slice(start, worker.indexOf('};', start));
  assert.doesNotMatch(advertised, /snmp_collector/i);
  assert.doesNotMatch(agentProject, /snmp/i);
});

test('new resource family is inside the tenancy closed world', () => {
  const start = tenancy.indexOf('function tenant_scoped_tables');
  const block = tenancy.slice(start, tenancy.indexOf('];', start));
  for (const name of tables) assert.match(block, new RegExp(`'${name}'`), `${name} is tenant scoped`);
});

test('CI executes both pure contract tests and the repository guard', () => {
  assert.match(workflow, /php portal\/tests\/snmp_foundation_test\.php/);
  assert.match(workflow, /php portal\/tests\/snmp_collector_contract_test\.php/);
  assert.match(workflow, /php tools\/deploy\/tests\/snmp_foundation_migration_db_test\.php/);
  assert.match(workflow, /php portal\/tests\/snmp_collector_contract_db_test\.php/);
  assert.match(workflow, /node --test "tests\/repo\/\*\.test\.js"/);
});

test('design record states the inert boundary and future release gates', () => {
  assert.match(design, /server-only collector assignment\/lease contract implemented/i);
  assert.match(design, /No endpoint, migration application, feature activation/i);
  assert.match(design, /checksum-pinned protected migration catalog entry\/applier/i);
  assert.match(design, /two-tenant tests with overlapping CIDRs, forged tokens/i);
});
