'use strict';
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const { REPO_ROOT } = require('./_helpers');
const read = (p) => fs.readFileSync(path.join(REPO_ROOT,p),'utf8').replace(/\r\n/g,'\n');

const HB=read('portal/public/api/heartbeat.php');
const POLICY=read('portal/lib/policy.php');
const ALERTS=read('portal/lib/alerts.php');
const WORKFLOW=read('portal/lib/alert_workflow.php');
const DISPATCH=read('portal/cron/alerts_dispatch.php');
const MIG=read('portal/db/migrations/2026-08-22_smarter_alerts_v1.sql');
const AGENT=read('agent/EightWestAgent/MetricsCollector.cs');
const MIGLIB=read('tools/deploy/migration_lib.sh');
const REMOTE=read('tools/deploy/remote_migrate.sh');
const CONFIRM=read('tools/deploy/confirm_migration.sh');
const DEPLOY=read('.github/workflows/deploy-production.yml');
const APPLIER=read('tools/deploy/apply_smarter_alerts_v1_migration.php');
const TENANCY_DB=read('portal/tests/tenancy_db_test.php');

test('enabled-by-default Event Log sensing is bounded and process watching stays explicit',()=>{
  assert.match(POLICY,/function mp_monitor_event_logs_sanitize/);
  assert.match(POLICY,/\$enabled = true;/,'Event Log sensing must default on');
  assert.match(HB,/\$resp\['monitor_event_logs'\] = mp_monitor_event_logs_sanitize/);
  assert.match(HB,/if \(\$processes !== \[\]\) \$resp\['monitor_processes'\]/,'an empty process list must not invent customer processes');
  assert.match(AGENT,/AddProcessSeries\(series\);/);
  assert.match(AGENT,/AddEventLogSeries\(series\);/);
  assert.match(ALERTS,/'proc_running'\s*=> \['op' => 'lt', 'critical' => 1, 'for_min' => 3\]/);
  assert.match(ALERTS,/'eventlog_error_count'\s*=> \['op' => 'gte', 'critical' => 5, 'for_min' => 0\]/);
});

test('workflow is one tenant-owned table shared by all three alert families',()=>{
  assert.match(MIG,/CREATE TABLE IF NOT EXISTS alert_workflows/);
  assert.match(MIG,/PRIMARY KEY \(tenant_id, source_type, source_id\)/);
  assert.match(TENANCY_DB,/CREATE TABLE alert_workflows/,'the real two-tenant fixture must model the current scoped-table world');
  assert.match(WORKFLOW,/MP_ALERT_WORKFLOW_SOURCES = \['endpoint', 'network', 'network_rule'\]/);
  assert.match(WORKFLOW,/alert_workflow_source_exists/);
  assert.match(WORKFLOW,/g\.tenant_id=\?/,'endpoint ownership must derive through the agent');
  assert.match(WORKFLOW,/users WHERE id=\? AND tenant_id=\?/,'assignees must belong to the acting tenant');
});

test('mute never hides or resolves an alert and every outbox checks current mute truth',()=>{
  assert.match(DISPATCH,/!defined\('MP_ALERTS_DISPATCH_SEAM_ONLY'\)/,'the disposable DB harness must retain its injected bootstrap');
  assert.doesNotMatch(WORKFLOW,/UPDATE alerts SET status='resolved'/);
  assert.match(WORKFLOW,/UPDATE alert_deliveries SET status='skipped'/);
  assert.match(WORKFLOW,/UPDATE network_alert_deliveries SET status='skipped'/);
  assert.match(WORKFLOW,/UPDATE network_rule_deliveries SET status='skipped'/);
  assert.match(DISPATCH,/alert_workflow_mute_reason\(\$transactionPdo, \$tenantId, 'endpoint'/);
  assert.match(DISPATCH,/alert_workflow_mute_reason\(\$transactionPdo,\$tenantId,'network'/);
  assert.match(DISPATCH,/alert_workflow_mute_reason\(\$tx,\$tenantId,'network_rule'/);
});

test('the additive workflow migration has a checksum-pinned protected release path',()=>{
  const full=crypto.createHash('sha256').update(MIG).digest('hex');
  const exec=crypto.createHash('sha256').update(MIG.slice(MIG.indexOf('SET NAMES utf8mb4;'))).digest('hex');
  assert.match(MIGLIB,/MPM_ID_SMARTER_ALERTS="smarter_alerts_v1"/);
  assert.ok(MIGLIB.includes(`MPM_FULL_SHA256_SMARTER_ALERTS="${full}"`));
  assert.ok(MIGLIB.includes(`MPM_EXEC_SHA256_SMARTER_ALERTS="${exec}"`));
  assert.ok(APPLIER.includes(`MP_MIG_FULL_SHA256 = '${full}'`));
  assert.ok(APPLIER.includes(`MP_MIG_EXEC_SHA256 = '${exec}'`));
  assert.match(REMOTE,/"\$MPM_ID_SMARTER_ALERTS"\) APPLIER="\$HERE\/apply_smarter_alerts_v1_migration\.php"/);
  assert.match(REMOTE,/find_verified_smarter_alerts_intent\(\)/,'the CREATE/receipt crash gap needs identity-bound pre-DDL evidence');
  assert.match(REMOTE,/SMARTER_ALERTS_RECEIPT="\$\(find_strong_migration_receipt "\$MIG_ID"\)"/,'populated workflow state is trusted only after a strong receipt');
  assert.match(REMOTE,/"\$MIG_ID" == "\$MPM_ID_SMARTER_ALERTS"/,'Smarter Alerts must be admitted to protected intent/apply branches');
  assert.match(REMOTE,/"\$PRE_SCHEMA_OK" == "true" && "\$PRE_ROWS" == "0"/,'unreceipted recovery must be exact and empty');
  assert.match(CONFIRM,/APPLY MILEPOST SMARTER ALERTS V1 MIGRATION/);
  assert.match(CONFIRM,/SYNCED MILEPOST SMARTER ALERTS V1 TOOLS FOR \$\{MP_MIGRATION_TARGET_SHA\}/);
  assert.match(DEPLOY,/^\s+- smarter_alerts_v1$/m);
});
