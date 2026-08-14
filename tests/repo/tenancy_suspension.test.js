'use strict';
/**
 * Tenant suspension/close source contract.
 *
 * Executable row-level effects and rollback are covered by portal/tests/tenancy_db_test.php. This
 * guard pins the production seams and, critically, the common tenant-first lock order shared by
 * enrollment and lifecycle transitions.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const readN = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const SEAM = readN('portal/lib/tenancy.php');
const LIFECYCLE = SEAM.slice(
  SEAM.indexOf('function mp_tenant_lifecycle_atomic'),
  SEAM.indexOf('function mp_tenant_preflight_owner_tables')
);

test('login refuses a non-active tenant', () => {
  const auth = readN('portal/lib/auth.php');
  assert.match(auth, /!== 'active'/, 'auth must check registry lifecycle status');
  assert.match(auth, /tenant_not_active/, 'auth must retain the internal refusal reason');
});

test('enrollment candidate gate refuses a non-active tenant', () => {
  const gate = SEAM.slice(SEAM.indexOf('function mp_enroll_tenant_gate'), SEAM.indexOf('function mp_agent_tenant_gate'));
  assert.match(gate, /!== 'active'/, 'candidate discovery must reject non-active tenants cheaply');
  assert.match(gate, /'tenant_not_active'/, 'candidate discovery must classify the refusal');
});

test('cron only fans out to active tenants', () => {
  const start = SEAM.indexOf('function mp_active_tenants');
  const fn = SEAM.slice(start, SEAM.indexOf('function mp_run_active_tenants', start));
  assert.match(fn, /status = 'active'/, 'cron fan-out must select active tenants only');
});

test('svc writes and heartbeat refuse non-active pool tenants', () => {
  const svcStart = SEAM.indexOf('function mp_svc_tenant_gate');
  const gate = SEAM.slice(svcStart, SEAM.indexOf('function mp_agent_tenant_lineage', svcStart));
  assert.match(gate, /\$mode === 'pool' && \$tenantStatus !== 'active'/,
    'pool svc writes must refuse a non-active or absent lifecycle status');
  assert.match(gate, /'tenant_not_active'/);
  for (const rel of [
    'portal/public/api/svc/job_result.php',
    'portal/public/api/svc/job_requeue.php',
    'portal/public/api/svc/metrics_snapshot.php',
  ]) {
    assert.match(readN(rel), /t\.status AS tenant_status/,
      `${rel} must fetch lifecycle status in its authoritative row lookup`);
  }

  const hb = readN('portal/public/api/heartbeat.php');
  const gateAt = hb.indexOf("tenant_mode() === 'pool'");
  const bindAt = hb.indexOf('tenant_bind(tenant_of_agent(');
  assert.ok(gateAt >= 0 && bindAt > gateAt, 'heartbeat refusal must happen before tenant binding');
  assert.match(hb.slice(gateAt, bindAt), /json_err\('Not accepted', 403\)/,
    'heartbeat response must remain generic');
  assert.match(hb, /agent_tenant_deny/);
  assert.match(hb, /tenant_not_active/);
});

test('late job results remain recordable after lifecycle expiration', () => {
  const jobs = readN('portal/public/api/jobs.php');
  assert.match(jobs, /status IN \("running","expired"\)/,
    'a device may report the real outcome of work that was already running at suspension');
  assert.match(LIFECYCLE, /j\.status IN \('queued','running'\)/,
    'suspend/close must expire both queued and running jobs');
});

test('the reclaim destination has two exact, code-owned identity markers', () => {
  assert.match(SEAM, /const MP_HOUSE_RECLAIM_CLIENT_NAME = '8 West Reclaimed Devices';/);
  assert.match(SEAM, /const MP_HOUSE_RECLAIM_CLIENT_NOTE = 'SYSTEM RESERVED: tenant lifecycle reclaim destination; do not rename or delete\.';/);
  const nameGuard = SEAM.slice(
    SEAM.indexOf('function mp_house_reclaim_client_name_reserved'),
    SEAM.indexOf('function mp_active_tenant_write')
  );
  assert.match(nameGuard, /strcasecmp\(MP_HOUSE_RECLAIM_CLIENT_NAME, \$name\) === 0/,
    'manual protection must match the case-insensitive client-name collation');
  assert.match(nameGuard, /function mp_house_reclaim_client_row_reserved[\s\S]*mp_house_reclaim_client_name_reserved/,
    'any house row claiming a case variant of the reserved name must be protected');
  const helper = SEAM.slice(
    SEAM.indexOf('function mp_house_reclaim_client(PDO'),
    SEAM.indexOf('function mp_tenant_lifecycle_atomic')
  );
  assert.match(helper, /WHERE tenant_id = \? AND name = \? FOR UPDATE/,
    'the reserved row must be found under a lock');
  assert.match(helper, /hash_equals\(MP_HOUSE_RECLAIM_CLIENT_NOTE/,
    'a same-name row with the wrong marker must be treated as a collision');
  assert.match(helper, /reserved house client name is already in ordinary use/);
  assert.match(helper, /INSERT INTO clients \(tenant_id, name, notes\) VALUES \(\?,\?,\?\)/,
    'the exact row is created inside the lifecycle transaction on first use');
});

test('lifecycle is one tenant-first transaction with audit before commit', () => {
  const begin = LIFECYCLE.indexOf('beginTransaction()');
  const tenantLock = LIFECYCLE.indexOf('WHERE id IN (?, ?) ORDER BY id FOR UPDATE');
  const reclaimClient = LIFECYCLE.indexOf('mp_house_reclaim_client($pdo)');
  const agentLock = LIFECYCLE.indexOf('ORDER BY a.id FOR UPDATE');
  const statusWrite = LIFECYCLE.indexOf('UPDATE tenants SET status = ? WHERE id = ? AND status = ?');
  const audit = LIFECYCLE.indexOf('$writeAudit($tenant, $action, $counts, $pdo)');
  const commit = LIFECYCLE.indexOf('$pdo->commit()');
  assert.ok(begin >= 0 && tenantLock > begin && reclaimClient > tenantLock && agentLock > reclaimClient,
    'lifecycle must lock house+target tenants first, then reserved client, then endpoint set');
  assert.ok(statusWrite > agentLock && audit > statusWrite && commit > audit,
    'status and audit must be in the same transaction, with audit written before commit');
  assert.match(LIFECYCLE, /ORDER BY id FOR UPDATE/,
    'concurrent lifecycle calls must take registry locks in deterministic id order');
  assert.match(LIFECYCLE, /catch \(Throwable \$e\)[\s\S]*inTransaction\(\)[\s\S]*rollBack\(\)/,
    'any failure, including audit failure, must roll the transaction back');
  assert.match(LIFECYCLE, /tenant lifecycle requires a standalone transaction/,
    'lifecycle must never accidentally commit a caller-owned transaction');
});

test('suspend/close effects are complete and reactivation cannot restore them implicitly', () => {
  assert.match(LIFECYCLE, /if \(\$action !== 'reactivate'\)/,
    'all reclaim/cancellation effects must be excluded from reactivation');
  assert.match(LIFECYCLE, /UPDATE enrollment_keys k[\s\S]*SET k\.is_active = 0[\s\S]*k\.is_active = 1/,
    'active enrollment keys must be disabled');
  assert.match(LIFECYCLE, /UPDATE alert_deliveries[\s\S]*SET status = 'skipped'[\s\S]*status = 'pending'/,
    'pending alert deliveries must be terminalized');
  assert.match(LIFECYCLE, /UPDATE svc_outbox[\s\S]*SET attempts = max_attempts[\s\S]*delivered_at IS NULL AND attempts < max_attempts/,
    'undelivered svc rows must be dead-lettered');
  assert.match(LIFECYCLE, /UPDATE tool_invocations ti[\s\S]*ti\.status IN \('pending','approved','dispatched'\)/,
    'active tool invocations must expire');
  assert.match(LIFECYCLE, /UPDATE patch_rollout_targets pt[\s\S]*pt\.state IN \('pending','installing','installed'\)/,
    'nonterminal patch targets must fail');
  assert.match(LIFECYCLE, /UPDATE patch_rollouts[\s\S]*status IN \('running','paused'\)/,
    'active patch rollouts must halt');
  assert.match(LIFECYCLE, /UPDATE patch_rollout_schedules SET is_enabled=0[\s\S]*is_enabled=1/,
    'recurring patch plans must turn off');
  assert.match(LIFECYCLE, /UPDATE jobs j[\s\S]*j\.status IN \('queued','running'\)/,
    'queued and running jobs must expire');
  assert.match(LIFECYCLE, /origin_tenant_id = IF\(a\.reclaimed_at IS NULL, a\.tenant_id, a\.origin_tenant_id\)/,
    'first owner provenance must never be overwritten on a later reclaim');
  assert.match(LIFECYCLE, /origin_client_id = IF\(a\.reclaimed_at IS NULL, a\.client_id, a\.origin_client_id\)/);
  assert.match(LIFECYCLE, /origin_client_name = IF\(a\.reclaimed_at IS NULL, c\.name, a\.origin_client_name\)/);
  assert.match(LIFECYCLE, /a\.site = \\'\\'[\s\S]*a\.site_id = NULL, a\.group_id = NULL/,
    'all old hierarchy placement must be cleared');
  for (const key of [
    'agents_reclaimed', 'enrollment_keys_disabled', 'alert_deliveries_skipped',
    'svc_outbox_dead_lettered', 'jobs_expired', 'tool_invocations_expired',
    'patch_targets_failed', 'patch_rollouts_halted', 'patch_schedules_disabled',
  ]) {
    assert.ok(LIFECYCLE.includes(`'${key}'`), `lifecycle result/audit must include ${key}`);
  }
});

test('enrollment takes the same tenant-first lock and rechecks every authority before writes', () => {
  const enroll = readN('portal/public/api/enroll.php');
  const transaction = enroll.slice(enroll.indexOf('$pdo = db();'), enroll.indexOf('$rd = cfg('));
  const begin = transaction.indexOf('beginTransaction()');
  const tenantLock = transaction.indexOf('SELECT status FROM tenants WHERE id = ? FOR UPDATE');
  const activeCheck = transaction.indexOf("fetchColumn() !== 'active'");
  const keyLock = transaction.indexOf('WHERE k.key_value = ? AND c.tenant_id = ? FOR UPDATE');
  const keyActive = transaction.indexOf("['is_active'] ?? 0) !== 1");
  const agentLock = transaction.indexOf('mp_agent_uid_lock($pdo, $uid)');
  const updateAgent = transaction.indexOf('UPDATE agents SET');
  const insertAgent = transaction.indexOf('INSERT INTO agents');
  const keyUse = transaction.indexOf('UPDATE enrollment_keys SET use_count');
  const commit = transaction.indexOf('$pdo->commit()');
  assert.ok(begin >= 0 && tenantLock > begin && activeCheck > tenantLock && keyLock > activeCheck,
    'enrollment must start a transaction, lock tenant first, prove active, then lock key');
  assert.ok(keyActive > keyLock && agentLock > keyActive && updateAgent > agentLock
    && insertAgent > agentLock && keyUse > agentLock && commit > keyUse,
    'key/status/ownership must be rechecked before either agent mutation or key use');
  assert.match(transaction, /mp_enroll_tenant_gate\(\$ek\)/,
    'locked key/client/tenant facts must be gated again inside the transaction');
  assert.match(transaction, /mp_house_reclaim_client_row_reserved/,
    'the lifecycle holding client must never enroll');
  const uidLock = SEAM.slice(
    SEAM.indexOf('function mp_agent_uid_lock'),
    SEAM.indexOf('function mp_house_reclaim_client_name_reserved')
  );
  assert.match(uidLock, /SELECT id, tenant_id FROM agents WHERE agent_uid = \? FOR UPDATE/,
    'the cross-tenant GUID collision check must remain centralized and row-locked');
  assert.match(transaction, /catch \(TenantLifecycleInvalid \$e\)[\s\S]*rollBack\(\)[\s\S]*json_err\('Enrollment key not accepted', 403\)/,
    'a lifecycle race must roll back and expose only the generic refusal');
});

test('admin and client surfaces delegate to the protected lifecycle helpers', () => {
  const page = readN('portal/public/tenants.php');
  assert.match(page, /require_admin\(\)/);
  assert.match(page, /tenant_require\(\) !== MP_SINGLE_TENANT_ID/,
    'only the house tenant may operate the tenant registry');
  assert.match(page, /mp_tenant_lifecycle_atomic\(/,
    'suspend/reactivate/close must delegate to the atomic helper');
  assert.doesNotMatch(page, /UPDATE tenants SET status/,
    'the page must not bypass lifecycle locking with a direct status write');
  assert.doesNotMatch(page, /DELETE FROM tenants/,
    'tenant rows and slugs are permanent history');

  const clients = readN('portal/public/clients.php');
  assert.match(clients, /mp_house_reclaim_client_name_reserved\(tenant_require\(\), \$name\)/,
    'manual create must refuse the exact reserved name');
  assert.match(clients, /mp_house_reclaim_client_row_reserved\(\$client\)/,
    'manual delete must refuse the exact reserved row');
  assert.match(clients, /agent_count[\s\S]*key_count[\s\S]*> 0/,
    'client deletion must refuse while any device or enrollment key references it');

  const agent = readN('portal/public/agent.php');
  assert.match(agent, /if \(\$cid === null\)[\s\S]*Every device must belong to a client/,
    'manual device editing must not create a clientless endpoint');
});

test('RT dispatch holds the lifecycle lock through the external push and fallback decision', () => {
  const jobs = readN('portal/lib/jobs.php');
  const effect = jobs.slice(
    jobs.indexOf('function mp_job_active_tenant_effect'),
    jobs.indexOf('function mp_job_demote_to_poll')
  );
  const tenantLock = effect.indexOf('SELECT status FROM tenants WHERE id = ? FOR UPDATE');
  const agentLock = effect.indexOf('AND tenant_id = ? AND is_archived = 0 FOR UPDATE');
  const jobLock = effect.indexOf("status = 'running' FOR UPDATE");
  const invoke = effect.indexOf('$result = $effect($pdo)');
  const commit = effect.indexOf('$pdo->commit()', invoke);
  assert.ok(tenantLock >= 0 && agentLock > tenantLock && jobLock > agentLock
    && invoke > jobLock && commit > invoke,
  'the tenant, endpoint, and running job must remain locked through the external effect');
  const refusalUpdate = effect.indexOf("status='expired'");
  const refusalCommit = effect.indexOf('$pdo->commit()', refusalUpdate);
  const refusalThrow = effect.indexOf('throw new MpJobContractRefused', refusalCommit);
  assert.ok(refusalUpdate > jobLock && refusalCommit > refusalUpdate && refusalThrow > refusalCommit,
    'a platform/capability loss must commit terminal refusal before the typed exception leaves the gate');

  const dispatch = readN('portal/lib/job_dispatch.php');
  const mint = dispatch.indexOf('mp_job_insert($pdo');
  const guardedEffect = dispatch.indexOf('mp_job_active_tenant_effect(');
  const push = dispatch.indexOf('$rtDispatch($agentId');
  const demote = dispatch.indexOf('mp_job_demote_to_poll($transactionPdo');
  assert.ok(mint >= 0 && guardedEffect > mint && push > guardedEffect && demote > push,
    'the RT push and fallback update must both live inside the post-mint lifecycle gate');
});
