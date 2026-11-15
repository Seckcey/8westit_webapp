'use strict';

/**
 * Device scan for more VLANs guard. Files only. Every range of a consent-admitted scan is checked
 * at claim AND renewal (fail closed); health renewals never run that check; the cross-client and
 * UniFi reads are plain, tenant- and client-scoped reads; UniFi only suggests networks; and the typed
 * permission is never cut short to fit.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const contract = read('portal/lib/snmp_collector_contract.php');
const lib = read('portal/lib/snmp_device_scan.php');
const page = read('portal/public/network_device_scan.php');
const fn = (src, name) => {
  const start = src.indexOf(`function ${name}(`);
  assert.ok(start >= 0, name);
  const next = src.indexOf('\nfunction ', start + 10);
  return src.slice(start, next < 0 ? undefined : next);
};

test('the claim checks every range and the 10-minute gap, only for restricted (consent) scans', () => {
  const claim = fn(contract, 'snmp_collector_claim');
  assert.match(claim, /if \(\$scope\['restricted'\] && !snmp_discovery_profile_ranges_admitted\(\$pdo,\$tenantId,\$clientId,\$authenticatedAgentId,\s*\(int\)\$profile\['id'\],\$cidrs,\$collectorIps,\$clock\)\) continue;/);
  assert.doesNotMatch(claim, /snmp_discovery_ranges_allowed\(/);
  const restricted = claim.slice(claim.indexOf("if ($scope['restricted']) {"), claim.indexOf('/* Lock all of this agent'));
  assert.match(restricted, /snmp_discovery_collector_started_recently\(\$pdo,\$tenantId,\$authenticatedAgentId,\$clock\)/);
});

test('a scan renewal re-checks its ranges inside the non-health, restricted branch only', () => {
  const renew = fn(contract, 'snmp_collector_renew');
  const nonHealth = renew.slice(renew.indexOf('if (!$isHealth) {'), renew.indexOf('$update = tenant_prepare('));
  assert.match(nonHealth, /if \(\$scope\['restricted'\]\) \{[\s\S]*snmp_discovery_profile_ranges_admitted\([\s\S]*return \['status' => 'superseded'\];/);
  assert.strictEqual((renew.match(/snmp_discovery_profile_ranges_admitted\(/g) || []).length, 1, 'only the scan branch checks ranges');
  assert.doesNotMatch(renew, /snmp_discovery_collector_started_recently\(/, 'the gap never stops a scan that is already running');
});

test('cross-client, client and UniFi evidence reads are plain reads scoped to the tenant (and client)', () => {
  for (const name of ['snmp_discovery_other_client_ranges', 'snmp_discovery_client_consented_ranges', 'snmp_discovery_unifi_networks',
    'snmp_discovery_client_computer_addresses']) {
    const body = fn(contract, name);
    assert.doesNotMatch(body, /FOR UPDATE|FOR SHARE/, `${name} must not lock other rows`);
  }
  assert.match(fn(contract, 'snmp_discovery_unifi_networks'), /WHERE u\.tenant_id=\? AND u\.client_id=\? AND u\.is_enabled=1 AND u\.unifi_site_id IS NOT NULL/);
  assert.match(fn(contract, 'snmp_discovery_unifi_networks'), /MP_SNMP_DISCOVERY_UNIFI_FRESH_SEC/);
  assert.match(contract, /const MP_SNMP_DISCOVERY_UNIFI_FRESH_SEC = 86400;/);
  assert.match(fn(contract, 'snmp_discovery_client_computer_addresses'), /a\.tenant_id=\? AND a\.client_id=\? AND a\.id<>\? AND a\.is_archived=0\s+AND a\.reclaimed_at IS NULL/);
  assert.match(fn(contract, 'snmp_discovery_other_client_ranges'), /p\.tenant_id=\? AND p\.client_id<>\? AND p\.is_enabled=1/);
});

test('a typed range counts only with ROUTED in its own consent, and only near the collector', () => {
  const rule = fn(contract, 'snmp_discovery_range_rule');
  assert.match(rule, /if \(!snmp_discovery_cidr_near\(\$cidr, \$collectorIps\)\) return null;/);
  assert.match(rule, /return \$routed \? 'typed' : null;/);
  const check = fn(contract, 'snmp_discovery_profile_ranges_check');
  assert.match(check, /snmp_discovery_confirm_marks_routed\(\$confirm, \$cidr\)/);
});

test('the typed permission is refused, never cut short, when it does not fit', () => {
  const plan = fn(lib, 'device_scan_plan');
  assert.match(plan, /if\(strlen\(\$phrase\)>MP_SNMP_DISCOVERY_CONSENT_CONFIRM_MAX\)\$out\['errors'\]\[\]='Too many networks for one permission\. Remove one\.';/);
  assert.doesNotMatch(lib, /substr\(\$phrase|mb_substr\(\$phrase|mb_strimwidth/);
  assert.match(fn(lib, 'device_scan_turn_on'), /hash_equals\(\$phrase,\$confirm\)/);
});

test('checking networks saves nothing, and UniFi names and every checked network reach the page only through e()', () => {
  const check = page.slice(page.indexOf("if($action==='check'){"), page.indexOf('}else{', page.indexOf("if($action==='check'){")));
  assert.match(check, /device_scan_plan\(db\(\),tenant_require\(\),\$clientId,\$_POST\)/);
  assert.doesNotMatch(check, /device_scan_turn_(on|off)\(|header\(/);
  assert.match(page, /<\?= e\(\(\$net\['name'\]!==''\?\$net\['name'\]:'Unnamed network'\)/);
  assert.match(page, /<li><\?= e\(\$problem\) \?><\/li>/);
  assert.match(page, /<code><\?= e\(\$plan\['phrase'\]\) \?><\/code>/);
  assert.match(page, /The computer sends the SNMPv3 login name to every address in these networks\./);
  assert.doesNotMatch(page, /\$_POST\['extra'\]|\$_POST\['ranges'\]/, 'typed input is shown only as the checked, canonical ranges');
});
