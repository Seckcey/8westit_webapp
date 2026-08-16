'use strict';

/** Static safety boundary for the default-off, exact-interface SNMP rule family. */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const stripComments = (src) => src
  .replace(/\/\*[\s\S]*?\*\//g, '')
  .replace(/^\s*\/\/.*$/gm, '');

const migration = read('portal/db/migrations/2026-08-16_phase7_3_snmp_network_rules.sql');
const rules = read('portal/lib/snmp_network_rules.php');
const interfaces = read('portal/lib/snmp_interfaces.php');
const networkAlerts = read('portal/lib/snmp_network_alerts.php');
const dispatch = read('portal/cron/alerts_dispatch.php');
const config = read('portal/config/config.sample.php');
const page = read('portal/public/network_integrations.php');
const presentation = read('portal/lib/snmp_client_presentation.php');
const alertsData = read('portal/public/alerts_data.php');
const alertsPage = read('portal/public/alerts.php');
const alertsAction = read('portal/public/alerts_action.php');
const noc = read('portal/public/noc.php');
const tenancy = read('portal/lib/tenancy.php');
const ci = read('.github/workflows/ci.yml');
const design = read('docs/PHASE_7_3_SNMP_FOUNDATION.md');

const tables = [
  'network_rule_policies', 'network_rule_states',
  'network_rule_alerts', 'network_rule_deliveries',
];

test('typed-rule migration is additive, directly tenant-owned, and inert', () => {
  const created = [...migration.matchAll(/CREATE TABLE IF NOT EXISTS\s+([a-z_]+)/gi)].map((m) => m[1]);
  const executable = stripComments(migration);
  assert.deepStrictEqual(created, tables);
  assert.doesNotMatch(executable, /(?:^|;)\s*(?:INSERT|REPLACE|UPDATE|DELETE|ALTER|DROP|TRUNCATE)\b/im);
  assert.doesNotMatch(executable, /\bCREATE\s+(?:TRIGGER|EVENT|PROCEDURE|FUNCTION)\b/i);
  for (const name of tables) {
    const start = migration.indexOf(`CREATE TABLE IF NOT EXISTS ${name}`);
    const block = migration.slice(start, migration.indexOf(';', start));
    assert.ok(start >= 0, `${name} exists`);
    assert.match(block, /tenant_id\s+INT UNSIGNED NOT NULL/i, `${name} directly owns tenant_id`);
    assert.match(block, /FOREIGN KEY \(tenant_id\)\s+REFERENCES tenants\(id\)/i,
      `${name} has a direct tenant FK`);
    assert.doesNotMatch(block, /\bagent_id\b/i, `${name} is not disguised as an endpoint alert`);
  }
  assert.match(migration, /network_rule_policies[\s\S]*is_enabled\s+TINYINT\(1\) NOT NULL DEFAULT 0/i);
  assert.match(migration, /network_rule_policies[\s\S]*notifications_enabled\s+TINYINT\(1\) NOT NULL DEFAULT 0/i);
  assert.match(migration, /notification_snapshot_enabled\s+TINYINT\(1\) NOT NULL DEFAULT 0/i);
  assert.match(migration, /UNIQUE KEY uq_netrulepolicy_exact\s*\(tenant_id, device_id, if_index, rule_kind, direction\)/i);
  assert.match(migration, /UNIQUE KEY uq_netrulealert_active\s*\(tenant_id, active_policy_id\)/i);
  assert.match(migration, /UNIQUE KEY uq_netruledelivery_event_target[\s\S]*network_rule_alert_id, event, channel, target/i);
});

test('new incidents require both exact global gates and one exact enabled policy', () => {
  const start = config.indexOf("'network_snmp' => [");
  const block = config.slice(start, config.indexOf('],', start) + 2);
  assert.match(block, /'rules_enabled'\s*=>\s*false/);
  assert.match(rules, /\(\$networkSettings\['rules_enabled'\]\?\?false\)===true/);
  assert.match(rules, /\(\$alertSettings\['enabled'\]\?\?false\)===true/);
  assert.match(rules, /if\(!\$allowOpen\|\|\(int\)\$next\['breach_streak'\]<\(int\)\$policy\['sustain_count'\]\)continue/);
  assert.match(rules, /\$measurement=\(int\)\$policy\['is_enabled'\]===1/);
  assert.doesNotMatch(page + presentation, /name=["']rules_enabled["']/i);
  assert.doesNotMatch(page + presentation, /action[^\n]*(?:enable|activate)[^\n]*(?:network[_ -]?rule|rule engine)/i);
});

test('policy authoring requires the exact latest complete saved interface', () => {
  assert.match(page, /require_admin\(\$returnTo\)/);
  assert.ok(page.indexOf('csrf_check()') < page.indexOf("$action==='save_network_rule'"));
  assert.match(rules,
    /JOIN network_interface_runs r[\s\S]*r\.id=i\.last_interface_run_id[\s\S]*r\.run_status=\\'completed\\'[\s\S]*NOT EXISTS\(SELECT 1 FROM network_interface_runs newer/);
  assert.match(rules, /d\.tenant_id=\? AND d\.client_id=\? AND d\.id=\?[\s\S]*d\.device_status<>\\'retired\\'/);
  assert.match(rules, /SELECT id FROM users WHERE tenant_id=\? AND id=\? FOR UPDATE/);
  assert.match(presentation, /\$deviceSnapshot\['run_status'\][\s\S]*!==\s*'completed'/);
  assert.match(presentation, /\$interface\['last_interface_run_id'\][\s\S]*!==\$snapshotRunId/);
  assert.match(presentation, /A current saved interface snapshot is required before a policy can be authored/);
});

test('evaluation shares the fenced interface-report transaction and terminal replay boundary', () => {
  const ingest = interfaces.indexOf('function snmp_interface_ingest_report(');
  const tenantLock = interfaces.indexOf('snmp_interface_active_agent_context(', ingest);
  const replay = interfaces.indexOf("return['status'=>'already_reported'", tenantLock);
  const sample = interfaces.indexOf('snmp_interface_metric_sample_insert(', replay);
  const missing = interfaces.indexOf('$missing->execute(', sample);
  const evaluate = interfaces.indexOf('snmp_network_rules_evaluate_device(', missing);
  const finish = interfaces.indexOf("run_status='completed'", evaluate);
  const commit = interfaces.indexOf('$pdo->commit()', finish);
  assert.ok(ingest >= 0 && tenantLock > ingest && replay > tenantLock && sample > replay
    && missing > sample && evaluate > missing && finish > evaluate && commit > finish);
  const contextStart = interfaces.indexOf('function snmp_interface_active_agent_context(');
  const contextEnd = interfaces.indexOf('/** @return list<array<string,mixed>> */', contextStart);
  const context = interfaces.slice(contextStart, contextEnd);
  assert.ok(context.indexOf('mp_active_tenant_write(') < context.indexOf('FROM agents'),
    'tenant registry lock precedes the agent lock');
  const failed = interfaces.indexOf("if($report['status']==='failed')", ingest);
  const unknown = interfaces.indexOf('snmp_network_rules_mark_device_unknown(', failed);
  const failedFinish = interfaces.indexOf("run_status='failed'", unknown);
  assert.ok(failed >= 0 && unknown > failed && failedFinish > unknown,
    'failed attempts break rule continuity before their run is terminal');
});

test('only consecutive valid evidence opens or clears a typed incident', () => {
  assert.match(rules, /\$previousCompletedId=is_array\(\$previous\)[\s\S]*run_status'\]===\'completed\'/);
  assert.match(rules, /last_interface_run_id'\]===\$previousCompletedId\?\$priorState:null/);
  assert.match(rules, /rate_state'\]\?\?''\)!=='current'/);
  assert.match(rules, /reliability_state'\]\?\?''\)!=='current'/);
  assert.match(rules, /if\(\$state==='unknown'[\s\S]*breach_streak'=>0,'clear_streak'=>0/);
  assert.match(rules, /if\(\$state==='hold'\)return\['state'=>'hold','breach_streak'=>0,'clear_streak'=>0/);
  assert.match(rules, /clear_streak'\]>=\(int\)\$policy\['clear_count'\][\s\S]*'recovered'/);
  assert.match(rules, /'recovered',\$allowOpen\?null:'Stopped because SNMP network rules are disabled'/);
  assert.match(rules, /function snmp_network_rules_mark_device_unknown[\s\S]*condition_state=\\'unknown\\'[\s\S]*breach_streak=0/);
});

test('dispatcher sweeps a disabled rule outbox before endpoint work and uses no new cron', () => {
  const fanout = dispatch.indexOf('mp_run_active_tenants(');
  const sweep = dispatch.indexOf('mp_network_rule_dispatch_disabled_sweep(', fanout);
  const endpoint = dispatch.indexOf('alerts_sweep_offline(', fanout);
  const drain = dispatch.indexOf('Drain typed exact-interface rule deliveries', endpoint);
  assert.ok(fanout >= 0 && sweep > fanout && endpoint > sweep && drain > endpoint);
  assert.match(dispatch, /\$networkRuleSchemaAvailable = snmp_network_rules_lifecycle_schema_present\(\$pdo\)/);
  assert.match(dispatch, /\$networkRulesOn = \$networkRuleSchemaAvailable && snmp_network_rules_enabled\(\)/);
  assert.match(dispatch, /function mp_network_rule_dispatch_candidate[\s\S]*mp_active_tenant_write\(/);
  assert.match(dispatch, /JOIN network_rule_alerts ra ON ra\.tenant_id=rd\.tenant_id/);
  const extraCron = fs.readdirSync(path.join(REPO_ROOT, 'portal/cron'))
    .filter((name) => /network.*rule|rule.*network/i.test(name));
  assert.deepStrictEqual(extraCron, []);
});

test('typed incidents have their own resource/action and can be acked but not manually resolved', () => {
  assert.match(alertsData, /'resource_kind'=>'network_interface'/);
  assert.match(alertsData, /'ack_action'=>'network_rule_ack','can_resolve'=>false/);
  assert.match(alertsPage, /network-rules-unavailable/);
  assert.match(alertsPage, /data\.network_rules_ready !== false/);
  assert.match(noc, /'resource_kind'=>'network_interface'[\s\S]*'ack_action'=>'network_rule_ack'/);
  assert.match(alertsAction, /if\(\$action==='network_rule_ack'\)[\s\S]*snmp_network_rule_alert_ack\(\$id,\$uid\)/);
  assert.match(rules, /function snmp_network_rule_alert_ack[\s\S]*mp_active_tenant_write\(/);
  assert.doesNotMatch(alertsAction, /network_rule_(?:resolve|delete)/);
});

test('retirement and tenant shutdown terminalize the complete rule family', () => {
  for (const name of tables) assert.match(tenancy, new RegExp(`'${name}'`));
  assert.match(tenancy, /function mp_network_rule_lifecycle_tables_present[\s\S]*mp_lifecycle_optional_tables_present/);
  assert.match(tenancy, /UPDATE network_rule_deliveries[\s\S]*status = 'skipped'/);
  assert.match(tenancy, /UPDATE network_rule_alerts[\s\S]*status='resolved'[\s\S]*resolution_reason='policy_disabled'/);
  assert.match(tenancy, /UPDATE network_rule_states[\s\S]*condition_state='unknown'/);
  assert.match(tenancy, /UPDATE network_rule_policies[\s\S]*is_enabled=0[\s\S]*notifications_enabled=0/);
  const retirement = networkAlerts.slice(
    networkAlerts.indexOf('function snmp_network_device_retire('),
    networkAlerts.indexOf('/** Count unacknowledged network incidents'));
  const ruleStop = retirement.indexOf('snmp_network_rules_retire_device(');
  const retireDevice = retirement.indexOf("SET d.device_status='retired'");
  assert.ok(ruleStop >= 0 && retireDevice > ruleStop);
  assert.match(rules, /function snmp_network_rules_retire_device[\s\S]*UPDATE network_rule_deliveries d JOIN network_rule_alerts a[\s\S]*UPDATE network_rule_policies SET is_enabled=0,notifications_enabled=0/);
});

test('rule execution creates no SNMP, endpoint, automation, job, or ticket side effect', () => {
  const execution = stripComments([rules, interfaces, dispatch.slice(
    dispatch.indexOf('function mp_network_rule_dispatch_candidate'),
    dispatch.indexOf("if (defined('MP_ALERTS_DISPATCH_SEAM_ONLY')"))].join('\n'));
  for (const forbidden of [
    /\bmp_job_insert\s*\(|\b(?:INSERT|UPDATE|DELETE)\s+(?:INTO\s+|FROM\s+)?jobs\b/i,
    /\b(?:automation_runs|automations|svc_outbox|service_tickets|safeharbor)\b/i,
    /\b(?:snmpget|snmpwalk|fsockopen|stream_socket_client|UdpClient)\b/i,
    /Messenger\.Get\s*\(|GetRequestMessage|SetRequestMessage/i,
  ]) assert.doesNotMatch(execution, forbidden, `rule execution must not match ${forbidden}`);
});

test('CI and the design record preserve release and acceptance gates', () => {
  assert.match(ci, /php portal\/tests\/snmp_network_rules_test\.php/);
  assert.match(ci, /php tools\/deploy\/tests\/snmp_network_rules_verifier_test\.php/);
  assert.match(ci, /php tools\/deploy\/tests\/snmp_network_rules_migration_db_test\.php/);
  assert.match(ci, /php portal\/tests\/snmp_interfaces_db_test\.php/);
  assert.match(design, /Source-ready next slice \(not deployed, migrated, or production-accepted\)/);
  assert.match(design, /network_snmp\.rules_enabled/);
  assert.match(design, /Learning, reset, unavailable, missing,[\s\S]*never open or clear an incident/);
  assert.match(design, /green Linux, Windows, and MySQL CI[\s\S]*protected-audit and apply[\s\S]*signed-in[\s\S]*before any rule policy is enabled/);
});
