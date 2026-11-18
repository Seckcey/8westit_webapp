'use strict';

/**
 * Phase 7.3 SNMP availability-alert boundary guard. Static files only: no database, network,
 * endpoint directive, agent work, notification send, migration apply, or deployment.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const stripComments = (src) => src
  .replace(/\/\*[\s\S]*?\*\//g, '')
  .replace(/^\s*\/\/.*$/gm, '');

const MIGRATION = read('portal/db/migrations/2026-08-14_phase7_3_snmp_network_alerts.sql');
const RUNTIME = read('portal/lib/snmp_network_alerts.php');
const HEALTH = read('portal/lib/snmp_health_monitoring.php');
const POLLING = read('portal/lib/snmp_polling.php');
const DISPATCH = read('portal/cron/alerts_dispatch.php');
const ACTION = read('portal/public/alerts_action.php');
const ALERTS_DATA = read('portal/public/alerts_data.php');
const NETWORK_PAGE = read('portal/public/network_integrations.php');
const PRESENTATION = read('portal/lib/snmp_client_presentation.php');
const TENANCY = read('portal/lib/tenancy.php');
const CONFIG = read('portal/config/config.sample.php');
const AUTOMATION_RUN = read('portal/cron/automation_run.php');
const SERVICE_NOTIFY = read('portal/lib/svc_notify.php');

const tables = ['network_alert_policies', 'network_alerts', 'network_alert_deliveries'];

test('availability-alert migration is empty, directly tenant-owned, and off by construction', () => {
  const created = [...MIGRATION.matchAll(/CREATE TABLE IF NOT EXISTS\s+([a-z_]+)/gi)].map((m) => m[1]);
  const executable = stripComments(MIGRATION);
  assert.deepStrictEqual(created, tables);
  assert.doesNotMatch(executable, /(?:^|;)\s*(?:INSERT|REPLACE|UPDATE|DELETE)\b/i);
  assert.doesNotMatch(executable, /\bCREATE\s+(?:TRIGGER|EVENT|PROCEDURE|FUNCTION)\b/i);

  for (const name of tables) {
    const start = MIGRATION.indexOf(`CREATE TABLE IF NOT EXISTS ${name}`);
    assert.notStrictEqual(start, -1, `${name} exists`);
    const block = MIGRATION.slice(start, MIGRATION.indexOf(';', start));
    assert.match(block, /\btenant_id\s+INT UNSIGNED NOT NULL\b/, `${name} has direct tenant ownership`);
    assert.match(block, new RegExp(`CONSTRAINT\\s+fk_[a-z_]+_tenant\\s+FOREIGN KEY \\(tenant_id\\)\\s+REFERENCES tenants\\(id\\)`, 'i'), `${name} has a direct tenant FK`);
    assert.match(block, /DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin/i, `${name} uses the closed-world collation`);
  }

  assert.match(MIGRATION, /network_alert_policies[\s\S]*is_enabled\s+TINYINT\(1\) NOT NULL DEFAULT 0/i);
  assert.match(MIGRATION, /network_alert_policies[\s\S]*notifications_enabled\s+TINYINT\(1\) NOT NULL DEFAULT 0/i);
  assert.match(MIGRATION, /notification_snapshot_enabled\s+TINYINT\(1\) NOT NULL DEFAULT 0/i);
  assert.match(MIGRATION, /FOREIGN KEY \(tenant_id, device_id, policy_id\)[\s\S]*REFERENCES network_alert_policies\(tenant_id, device_id, id\)/i);
  assert.match(MIGRATION, /UNIQUE KEY uq_netalert_active \(tenant_id, device_id, active_rule_key\)/i);
  assert.match(MIGRATION, /UNIQUE KEY uq_netalertdelivery_event_target[\s\S]*\(tenant_id, network_alert_id, event, channel, target\)/i);
  assert.doesNotMatch(executable, /\b(?:jobs|automation_runs|automations|svc_outbox|service_tickets)\b/i);
});

test('opening requires every exact gate and follows the serialized health transaction', () => {
  const configStart = CONFIG.indexOf("'network_snmp' => [");
  const configBlock = CONFIG.slice(configStart, CONFIG.indexOf('],', configStart) + 2);
  assert.notStrictEqual(configStart, -1);
  assert.match(configBlock, /'alerts_enabled'\s*=>\s*true/);
  assert.match(RUNTIME, /\(\$networkSettings\['alerts_enabled'\] \?\? false\) === true/);
  assert.match(RUNTIME, /\(\$alertSettings\['enabled'\] \?\? false\) === true/);
  assert.match(RUNTIME, /if \(!\$pdo->inTransaction\(\)\)[\s\S]*network alert transition requires the health transaction/);
  assert.match(RUNTIME, /if \(!\$allowOpenAndNotify \|\| \(int\)\$policy\['is_enabled'\] !== 1\) return 'disabled'/);

  const ingestStart = HEALTH.indexOf('function snmp_health_ingest_report(');
  const tenantRegistryLock = HEALTH.indexOf('mp_active_tenant_write(', ingestStart);
  const agentContext = HEALTH.indexOf('snmp_collector_agent_context(', ingestStart);
  const stateWrite = HEALTH.indexOf('INSERT INTO network_device_poll_state');
  const transition = HEALTH.indexOf('snmp_network_alert_transition(', stateWrite);
  const terminalReplay = HEALTH.indexOf("return['status'=>'already_reported'", ingestStart);
  const runFinish = HEALTH.indexOf('$finish=', transition);
  const commit = HEALTH.indexOf('$pdo->commit()', runFinish);
  assert.ok(ingestStart >= 0 && tenantRegistryLock > ingestStart && tenantRegistryLock < agentContext,
    'the tenant registry lock precedes agent/profile/device context and preserves lifecycle lock order');
  assert.ok(terminalReplay > agentContext && terminalReplay < transition,
    'an identical terminal replay exits before any availability-alert transition');
  assert.ok(stateWrite >= 0 && stateWrite < transition, 'the persisted health state precedes the alert edge');
  assert.ok(transition < runFinish && runFinish < commit, 'the alert edge and poll completion share one transaction');
  assert.match(RUNTIME,
    /\$updatedRows === 0[\s\S]*SELECT na\.id FROM network_alerts na[\s\S]*na\.tenant_id=\? AND na\.id=\?[\s\S]*FOR UPDATE[\s\S]*network alert update lost ownership/,
    'a MySQL no-op update succeeds only after the active incident ownership fence is rechecked');
});

test('notification snapshot and existing dispatcher remain independently default-off', () => {
  const snapshotGate = RUNTIME.indexOf('if ((int)$snapshot !== 1) return;');
  const outboxInsert = RUNTIME.indexOf('INSERT INTO network_alert_deliveries');
  assert.ok(snapshotGate >= 0 && snapshotGate < outboxInsert, 'no delivery row is created when notifications were off');
  assert.match(RUNTIME, /snmp_network_alert_enqueue\(\$pdo, \$tenantId, \$alertId, 'open'\)/);
  assert.match(RUNTIME, /snmp_network_alert_enqueue\([\s\S]*'resolve'/);
  assert.match(DISPATCH, /require_once __DIR__ \. '\/\.\.\/lib\/snmp_network_alerts\.php'/);
  assert.match(DISPATCH, /\$networkSchemaAvailable = snmp_network_alerts_schema_available\(\$pdo\)/);
  assert.match(DISPATCH, /\$networkAlertsOn = \$networkSchemaAvailable && snmp_network_alerts_enabled\(\)/);
  assert.match(DISPATCH, /mp_network_alert_dispatch_candidate\(/);
  assert.match(DISPATCH, /snmp_network_alert_email_render\(/);

  const alertCronNames = fs.readdirSync(path.join(REPO_ROOT, 'portal/cron'))
    .filter((name) => /(?:snmp|network).*alert/i.test(name));
  assert.deepStrictEqual(alertCronNames, [], 'availability alerts reuse alerts_dispatch.php; they add no cron file');
});

test('network incidents can be acknowledged but only observations can resolve them', () => {
  assert.match(ALERTS_DATA, /'ack_action'\s*=>\s*'network_ack'/);
  assert.match(ALERTS_DATA, /'can_resolve'\s*=>\s*false/);
  assert.match(ACTION, /if \(\$action === 'network_ack'\)[\s\S]*snmp_network_alert_ack\(\$id, \$uid\)/);
  assert.match(RUNTIME, /function snmp_network_alert_ack[\s\S]*mp_active_tenant_write\(/);
  assert.doesNotMatch(ACTION, /\$action === 'network_resolve'/);
});

test('network alert rows stay in the tenancy closed world and lifecycle lock', () => {
  const scopedStart = TENANCY.indexOf('function tenant_scoped_tables');
  const scoped = TENANCY.slice(scopedStart, TENANCY.indexOf('];', scopedStart));
  for (const name of tables) assert.match(scoped, new RegExp(`'${name}'`), `${name} is tenant scoped`);
  assert.match(RUNTIME, /function snmp_network_alert_transition[\s\S]*tenant_require\(\)/);
  assert.match(DISPATCH, /function mp_network_alert_dispatch_candidate[\s\S]*mp_active_tenant_write\(/);
  assert.match(TENANCY, /UPDATE network_alert_policies[\s\S]*SET is_enabled = 0, notifications_enabled = 0/);
  assert.match(TENANCY, /UPDATE network_alert_deliveries[\s\S]*SET status = 'skipped'/);
});

test('admin retirement is one-way, tenant/client/device locked, and terminalizes alert work', () => {
  const admin = NETWORK_PAGE.indexOf('require_admin(');
  const post = NETWORK_PAGE.indexOf("REQUEST_METHOD']??'')==='POST'");
  const csrf = NETWORK_PAGE.indexOf('csrf_check()', post);
  const handler = NETWORK_PAGE.indexOf("$action==='retire_device'", csrf);
  const call = NETWORK_PAGE.indexOf('snmp_network_device_retire(db(),tenant_require(),$clientId,$deviceId)', handler);
  assert.ok(admin >= 0 && admin < post && post < csrf && csrf < handler && handler < call,
    'only an authenticated administrator with a valid CSRF token reaches exact-device retirement');

  const retireStart = RUNTIME.indexOf('function snmp_network_device_retire(');
  const retireEnd = RUNTIME.indexOf('/** Count unacknowledged network incidents', retireStart);
  assert.ok(retireStart >= 0 && retireEnd > retireStart);
  const retire = RUNTIME.slice(retireStart, retireEnd);
  assert.match(retire, /\$tenantId !== tenant_require\(\)/);
  assert.match(retire, /mp_active_tenant_write\(/);
  assert.match(RUNTIME,
    /function snmp_network_alerts_lifecycle_schema_present[\s\S]*mp_lifecycle_optional_tables_present\(/,
    'retirement uses a strict absent-vs-partial-or-error lifecycle probe');
  assert.match(retire, /snmp_network_alerts_lifecycle_schema_present\(\$transactionPdo\)/,
    'retirement cannot silently skip a live incident when alert metadata is unreadable');
  assert.match(retire, /WHERE d\.tenant_id=\? AND d\.client_id=\? AND d\.id=\? FOR UPDATE/,
    'the exact tenant/client/device owner row is locked first');
  assert.match(retire, /network_alert_policies p[\s\S]*p\.tenant_id=\? AND p\.device_id=\? FOR UPDATE/);
  assert.match(retire, /network_alerts na[\s\S]*na\.tenant_id=\? AND na\.device_id=\?[\s\S]*FOR UPDATE/);

  const skipPending = retire.indexOf('snmp_network_alert_skip_device_pending(');
  const resolve = retire.indexOf("na.resolution_reason='retired'");
  const disable = retire.indexOf('SET p.is_enabled=0,p.notifications_enabled=0');
  const retireDevice = retire.indexOf("SET d.device_status='retired'");
  assert.ok(skipPending >= 0 && skipPending < resolve && resolve < disable && disable < retireDevice,
    'pending delivery skip, terminal alert reason, policy disable, and device retirement are serialized');
  assert.match(retire, /snmp_network_alert_enqueue\([\s\S]*'resolve',[\s\S]*\$reason/,
    'retirement records only a suppressed recovery delivery');
  assert.match(POLLING,
    /device_status=IF\(network_devices\.device_status='retired','retired',VALUES\(device_status\)\)/,
    'a later discovery refresh cannot resurrect a retired device');

  assert.ok(PRESENTATION.includes("<?php if(($device['device_status']??'')!=='retired'&&$csrf!==''):?>"),
    'the retirement control is hidden for retired devices and without a CSRF token');
  assert.match(PRESENTATION, /name="action" value="retire_device"[\s\S]*name="device_id" value="<\?= \$deviceId \?>"/,
    'the one-way retirement control posts only the exact rendered device id');
  assert.doesNotMatch(NETWORK_PAGE + '\n' + PRESENTATION + '\n' + retire, /(?:unretire|restore|reactivate|activate|enable)_device/i,
    'there is no unretire or device-activation action');

  const retireExecution = stripComments(retire + '\n' + NETWORK_PAGE.slice(handler, call + 90));
  for (const forbidden of [
    /\bmp_job_insert\s*\(|\bjobs\b/i,
    /\b(?:automation_runs|automations|svc_outbox|service_tickets|safeharbor)\b/i,
    /\b(?:snmpget|snmpwalk|fsockopen|stream_socket_client|UdpClient)\b/i,
    /Messenger\.Get\s*\(|GetRequestMessage|SetRequestMessage|snmp_collector_(?:claim|health)/i,
  ]) assert.doesNotMatch(retireExecution, forbidden, `retirement must not match ${forbidden}`);
});

test('either alert kill switch sweeps network deliveries before endpoint work or return', () => {
  const gate = DISPATCH.indexOf('$alertsOn = alerts_enabled();');
  const globalOff = DISPATCH.indexOf('if (!$alertsOn)', gate);
  const globalOffEnd = DISPATCH.indexOf('\n}', globalOff) + 2;
  const database = DISPATCH.indexOf('$pdo = db();', globalOffEnd);
  const fanout = DISPATCH.indexOf('mp_run_active_tenants(', database);
  assert.ok(gate >= 0 && globalOff > gate && globalOffEnd > globalOff && database > globalOffEnd && fanout > database);
  assert.doesNotMatch(DISPATCH.slice(globalOff, globalOffEnd), /\b(?:exit|return)\b/,
    'the global off notice cannot bypass database access and active-tenant cleanup');

  const tenantOff = DISPATCH.indexOf('if (!$alertsOn)', fanout);
  const disabledSweep = DISPATCH.indexOf('mp_network_alert_dispatch_disabled_sweep(', fanout);
  const tenantReturn = DISPATCH.indexOf('return;', tenantOff);
  const endpointWork = DISPATCH.indexOf('alerts_sweep_offline(', fanout);
  assert.ok(disabledSweep > fanout && tenantOff > disabledSweep && tenantReturn > tenantOff,
    'each active tenant sweeps pending network deliveries before its alerts-off return');
  assert.ok(endpointWork > disabledSweep,
    'the independent SNMP kill switch is applied before endpoint work can fail');
});

test('availability evaluation and delivery create no endpoint work, automation, SNMP I/O, or directive', () => {
  const networkHelpersStart = DISPATCH.indexOf('function mp_network_alert_dispatch_candidate');
  const networkHelpersEnd = DISPATCH.indexOf("if (defined('MP_ALERTS_DISPATCH_SEAM_ONLY')", networkHelpersStart);
  const networkDispatchStart = DISPATCH.indexOf('2b) Drain the separate SNMP network-device delivery outbox');
  const networkDispatchEnd = DISPATCH.indexOf('if ($tenantFailures > 0)', networkDispatchStart);
  const networkAckStart = ACTION.indexOf("if ($action === 'network_ack')");
  const networkAckEnd = ACTION.indexOf("if ($action === 'resolve')", networkAckStart);
  assert.ok(networkHelpersStart >= 0 && networkHelpersEnd > networkHelpersStart);
  assert.ok(networkDispatchStart >= 0 && networkDispatchEnd > networkDispatchStart);
  assert.ok(networkAckStart >= 0 && networkAckEnd > networkAckStart);
  const networkExecution = stripComments([
    RUNTIME,
    HEALTH,
    ACTION.slice(networkAckStart, networkAckEnd),
    DISPATCH.slice(networkHelpersStart, networkHelpersEnd),
    DISPATCH.slice(networkDispatchStart, networkDispatchEnd),
  ].join('\n'));

  for (const forbidden of [
    /\bmp_job_insert\s*\(/i,
    /\b(?:INSERT|UPDATE|DELETE)\s+(?:INTO\s+|FROM\s+)?jobs\b/i,
    /\b(?:automation_runs|automation_approval_decisions|automations)\b/i,
    /\b(?:svc_notify_alert_event|svc_outbox|service_tickets|safeharbor)\b/i,
    /\b(?:snmpget|snmpwalk|snmp2_|snmp3_|fsockopen|stream_socket_client|UdpClient)\b/i,
    /\bnew\s+Socket\b|Messenger\.Get\s*\(|GetRequestMessage|SetRequestMessage/i,
  ]) assert.doesNotMatch(networkExecution, forbidden, `network alert execution must not match ${forbidden}`);

  const agentAndDirectiveSurfaces = [
    'portal/lib/snmp_collector_contract.php',
    'portal/lib/snmp_health_assignment.php',
    'portal/public/api/snmp_collector.php',
    'portal/public/api/snmp_report.php',
    'portal/public/api/heartbeat.php',
    'agent/EightWestAgent/Worker.cs',
    'agent/EightWestAgent/SnmpCollector.cs',
  ].map(read).join('\n');
  assert.doesNotMatch(agentAndDirectiveSurfaces, /\bnetwork_alert(?:s)?\b/i,
    'no collector response, heartbeat directive, or agent operation gains a network-alert command');
  assert.doesNotMatch(AUTOMATION_RUN, /\bnetwork_alert(?:s)?\b/i,
    'the automation engine does not consume network-device availability incidents');
});

test('only an admitted svc delivery can freeze a network ticket', () => {
  const fn = (src, name) => {
    const start = src.indexOf('function ' + name + '(');
    const end = src.indexOf('\n}', start);
    assert.ok(start >= 0 && end > start, name);
    return stripComments(src.slice(start, end));
  };
  const rules = read('portal/lib/snmp_network_rules.php');
  for (const [src, name] of [[RUNTIME, 'snmp_network_alert_transition'], [rules, 'snmp_network_rules_evaluate_device'],
    [rules, 'snmp_network_rule_resolve_locked']]) {
    assert.doesNotMatch(fn(src, name), /\b(?:svc\w*|mp_network_dispatch_ticket|snmp_network_ticket_enabled)\b/i);
  }
  const snmpModules = fs.readdirSync(path.join(REPO_ROOT, 'portal/lib')).filter(f => /^snmp_.*\.php$/.test(f));
  for (const file of snmpModules) {
    assert.doesNotMatch(stripComments(read('portal/lib/' + file)), /\b(?:svc_outbox|svc_notify_\w+|svc_dispatch_due|svc_post|svc_build_network_payload|mp_network_dispatch_ticket)\b/i, file);
  }
  const writer = fn(DISPATCH, 'mp_network_dispatch_ticket');
  assert.match(writer, /INSERT INTO svc_outbox \(tenant_id,source,alert_id,event,/);
  assert.match(writer, /\$source = \$rules \? 'network_rule_alert' : 'network_alert'/);
  assert.doesNotMatch(writer, /\b(?:FROM|JOIN)\s+alerts\b|\bsvc_post\b/i);
  assert.match(writer, /!\$pdo->inTransaction\(\) \|\| \$tenantId !== tenant_require\(\)\)\s*throw new TenantLifecycleInvalid/,
    'the writer runs only inside the bound tenant transaction');
  for (const table of ['network_alert_deliveries', 'network_rule_deliveries']) {
    assert.match(writer, new RegExp(`UPDATE ${table} SET status=\\?,sent_at=\\?,attempts=attempts\\+\\?,last_error=\\?\\s+`
      + `WHERE tenant_id=\\? AND id=\\? AND status='pending'`), `${table} is settled only while pending`);
  }
  assert.match(writer, /\$settle->rowCount\(\) !== 1\) throw new RuntimeException/,
    'a delivery that was not settled rolls the frozen event back');
  assert.match(writer, /snmp_network_ticket_enabled\(\$pdo\)\) return \$finish\('skipped'[\s\S]*\$json === false\) return \$finish\('failed'[\s\S]*INSERT INTO svc_outbox[\s\S]*return \$finish\('sent'\);/,
    'disabled or unbuildable tickets settle without an event, and "sent" follows the insert');
  assert.equal((writer.match(/\bINSERT\b/gi) || []).length, 1);
  assert.equal((DISPATCH.match(/\bmp_network_dispatch_ticket\(/g) || []).length, 3);
  for (const dir of ['portal/lib','portal/cron','portal/public']) {
    for (const file of fs.readdirSync(path.join(REPO_ROOT,dir), {recursive:true})) {
      if (!file.endsWith('.php') || path.basename(file) === 'config.php') continue;
      const relative = path.join(dir,file).split(path.sep).join('/');
      if (relative === 'portal/cron/alerts_dispatch.php') continue;
      assert.doesNotMatch(stripComments(read(relative)), /\bmp_network_dispatch_ticket\s*\(|\bINSERT\s+INTO\s+svc_outbox\s*\([^)]*\bsource\b/i, relative);
    }
  }
  for (const name of ['mp_network_alert_dispatch_candidate', 'mp_network_rule_dispatch_candidate']) {
    const body = fn(DISPATCH, name);
    // Lock, re-read the row, ask admission for this channel, hold or skip, honour a mute, and only
    // then hand a `svc` row to the writer. Nothing is rendered or sent for that row.
    assert.match(body, /mp_active_tenant_write\([\s\S]*FOR UPDATE[\s\S]*\$candidate=\$current\+\$candidate;[\s\S]*snmp_network_delivery_admitted\([\s\S]*?\(string\)\$candidate\['channel'\]\);[\s\S]*return 'held'[\s\S]*return 'skipped'[\s\S]*alert_workflow_mute_reason\([\s\S]*if\(\$candidate\['channel'\]==='svc'\)return mp_network_dispatch_ticket\(/);
    const ticket = body.indexOf('mp_network_dispatch_ticket(');
    assert.doesNotMatch(body.slice(0, ticket), /email_render\(|\$webhookSender\(|\$mailSender\(/, name);
    assert.doesNotMatch(body, /\bINSERT\b/i, `${name} writes a ticket only through the writer`);
  }
  assert.match(fn(SERVICE_NOTIFY, 'svc_dispatch_due'), /\$source === 'alert' &&[^\n]*alert_ignore_reason\(/);
  const reset = read('portal/cron/westy_reset_handoffs.php');
  assert.match(reset,/svc_require_endpoint_reset_rows\([^;]+;\s*\$r=westy_reset_apply\(/);
  assert.match(reset,/svc_require_endpoint_reset_rows\([^;]+;\s*\$m=westy_reset_plan\(/);
});

test('Westy reads endpoint incidents and builds claims only in the alert namespace', () => {
  const intake = read('portal/lib/westy_automatic_queue.php');
  const workflow = read('portal/lib/westy_workflow.php');
  assert.match(intake, /FROM alerts al JOIN agents a ON a\.id=al\.agent_id/);
  assert.match(intake, /!westy_automatic_rule_supported\(\(string\)\$context\['alert'\]\['rule_key'\]\)/);
  assert.match(workflow, /function westy_workflow_alert\([\s\S]*?FROM alerts al JOIN agents ag ON ag\.id=al\.agent_id/);
  assert.match(workflow, /function westy_workflow_payload\([\s\S]*?'alert_key' => 'alert:' \. \(int\)\$w\['alert_id'\]/);
  assert.doesNotMatch(intake + workflow + read('portal/lib/westy_routes.php'),
    /netalert:|netrule:|snmp_availability|snmp_rule:|\b(?:FROM|JOIN)\s+network_(?:rule_)?alerts\b/i);
});
