'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const root = path.resolve(__dirname, '../..');
const read = p => fs.readFileSync(path.join(root, p), 'utf8').replace(/\r\n/g, '\n');
const body = (source, start, end) => source.slice(source.indexOf(start), source.indexOf(end, source.indexOf(start)));
const sha = text => crypto.createHash('sha256').update(text).digest('hex');
const phpFiles = dir => fs.readdirSync(path.join(root, dir), { withFileTypes: true }).flatMap(entry =>
  entry.isDirectory() ? phpFiles(dir + '/' + entry.name) : entry.name.endsWith('.php') ? [dir + '/' + entry.name] : []);

test('S1 T20/T21 both delivery seams invoke the transactional stop fence', () => {
  const repair = body(read('portal/lib/repair_execution.php'), 'function repair_execution_session_authorized(', 'function repair_execution_origin_authorized(');
  assert.match(repair, /westy_stop_fence\(\$pdo,\$s\)/);
  assert.ok(repair.indexOf('FROM users') < repair.indexOf('westy_stop_fence('));
  const native = read('portal/lib/endpoint_terminal_alert.php').split('function endpoint_terminal_alert_reserve(')[1];
  assert.ok(native.indexOf('$probe=$q->fetch') < native.indexOf('westy_stop_fence('));
  assert.ok(native.indexOf('westy_stop_fence(') < native.indexOf("if(($probe['terminal_review_json']??null)===null)return false"));
  const fence = body(read('portal/lib/westy_stop.php'), 'function westy_stop_fence(', 'function westy_stop_native_marked(');
  for (const evidence of ['inTransaction()', 'westy_queue_item_for_session(', 'westy_alert_queues', "'running'", "'active'", 'westy_automatic_intake', 'catch(Throwable $e)', 'westy_stop_retryable_database_error($e)']) assert.ok(fence.includes(evidence), evidence);
  assert.doesNotMatch(fence, /westy_queue_session_can_dispatch/);
  assert.equal((read('portal/lib/westy_autonomy.php').match(/\$base='run'/g) || []).length, 1);
  const terminal = read('portal/lib/endpoint_terminal.php');
  const claim = body(terminal, 'function endpoint_terminal_claim(', 'function endpoint_terminal_start(');
  assert.ok(claim.indexOf('endpoint_terminal_authority(') < claim.indexOf('desktop_transient_take('));
  const delivery = read('portal/lib/endpoint_terminal_delivery.php');
  for (const start of ['function endpoint_terminal_delivery_allocate(', 'function endpoint_terminal_delivery_retained(']) {
    const part = delivery.slice(delivery.indexOf(start));
    assert.ok(part.indexOf('endpoint_terminal_authority(') < part.indexOf('endpoint_terminal_delivery_payload('));
  }
});

test('S1 Stop commits first, then cancels every item with a separate agent-first transaction', () => {
  const queue = body(read('portal/lib/westy_alert_queue.php'), 'function westy_queue_control(', 'function westy_queue_session_can_dispatch(');
  assert.match(queue, /westy_queue_event\([\s\S]*?\}\);\s+if\(\$action==='stop'\)[\s\S]*westy_stop_cancel_queue/);
  const stop = read('portal/lib/westy_stop.php');
  const cancel = body(stop, 'function westy_stop_cancel(', 'function westy_stop_cancel_queue(');
  assert.ok(cancel.indexOf('FROM agents') < cancel.indexOf('FROM jobs'));
  assert.match(cancel, /endpoint_shell_terminate\(/);
  assert.match(cancel, /\$native\['state'\]==='running'\?'unknown':'cancelled'/);
  assert.match(stop, /foreach\(\$items as \$item\)/);
  assert.match(stop, /running_uncancellable/);
  assert.equal((stop.match(/'westy_stop_cancelled'/g) || []).length, 1);
  for (const file of ['endpoint_terminal.php', 'endpoint_shell.php']) assert.match(read('portal/lib/' + file), /westy_stop_native_marked\(/);
});

test('S1 T11/T16 seeded ask never promotes and only the authenticated settings POST accepts a sponsor', () => {
  const level = body(read('portal/lib/westy_capability_policy.php'), 'function westy_policy_user_level(', 'function westy_intake_state(');
  assert.doesNotMatch(level, /audit_log|westy_permission_set|\?'auto'/);
  assert.match(level, /return \$raw;/);
  const sponsor = read('portal/lib/westy_sponsor.php');
  assert.match(sponsor, /function westy_sponsor_settings_post\(PDO \$pdo\):void/);
  for (const check of ["['REQUEST_METHOD']", "!=='POST'", 'current_user()', 'csrf_check()', "role='admin'", 'is_active=1', 'mp_active_tenant_write(', "'westy_sponsor_accepted'", 'lastInsertId()']) assert.ok(sponsor.includes(check), check);
  const page = read('portal/public/westy_settings.php');
  assert.ok(page.indexOf("diag_lock(db(),'queue')") < page.indexOf('westy_sponsor_settings_post('));
  assert.match(page, /e\(\$sponsor\['accepted_at'\]\)/);
  for (const dir of ['portal/lib', 'portal/cron', 'portal/public']) {
    for (const p of phpFiles(dir)) {
      if (p !== 'portal/lib/westy_sponsor.php') assert.doesNotMatch(read(p), /(?:INSERT\s+INTO|UPDATE)\s+westy_tenant_sponsors/i, p);
      if (!['portal/lib/westy_sponsor.php', 'portal/public/westy_settings.php'].includes(p)) assert.doesNotMatch(read(p), /westy_sponsor_settings_post\s*\(/, p);
    }
  }
  const migration = read('portal/db/migrations/2026-11-17_westy_tenant_sponsors.sql');
  assert.doesNotMatch(migration, /\b(?:INSERT|UPDATE|REPLACE|ADD COLUMN IF NOT EXISTS)\b/i);
  assert.equal((migration.match(/CONSTRAINT fk_westy_tenant_sponsors_/g) || []).length, 4);
  assert.doesNotMatch(migration, /REFERENCES\s+audit_log|FOREIGN KEY\s*\(audit_id\)/i);
  assert.match(migration, /KEY ix_westy_tenant_sponsors_audit_id \(audit_id\)/);
  for (const file of ['portal/lib/tenancy.php', 'portal/tests/tenancy_db_test.php']) assert.ok(read(file).includes('westy_tenant_sponsors'));
});

test('S1 decisions and policy hashes share the effective level and sponsor identity', () => {
  for (const file of ['endpoint_terminal_alert.php', 'westy_alert_queue.php', 'westy_repair.php', 'repair_execution.php', 'westy_diag_driver.php']) {
    assert.match(read('portal/lib/' + file), file === 'westy_repair.php' ? /westy_autonomy_effective\(/ : /westy_autonomy_level\(/, file);
    assert.doesNotMatch(read('portal/lib/' + file), /westy_diag_fresh_level\(/, file);
  }
  for (const file of ['endpoint_terminal_alert.php', 'westy_alert_queue.php']) assert.match(read('portal/lib/' + file), /'sponsor'=>westy_sponsor_active\(/);
  const queue = read('portal/lib/westy_automatic_queue.php');
  assert.match(queue, /\$mode=\$sponsor\?'sponsored':'propose'/);
  assert.match(queue, /westy_queue_event\(\$pdo,\$queue,'automatic_started',\$mode,\$uid\)/);
  assert.doesNotMatch(queue, /westy_policy_user_level/);
  for (const name of ['westy_s1_test', 'westy_s1_mysql_test']) assert.ok(read('.github/workflows/ci.yml').includes(name));
});

test('S1 T22 retains both prior catalogs and pins the reviewed diagnostic additions', () => {
  const ai = read('portal/lib/ai.php');
  assert.equal(sha(body(ai, 'function ai_assistant_material()', 'function ai_assistant_fingerprint(')), '4e923b9a831a54623bf3eeb7f10b4e0ca8423080d0d0bed5d88cdbb8f605273c');
  const workflow = read('portal/lib/westy_workflow_policy.php');
  const checks = body(workflow, 'function westy_workflow_checks()', '/** Even YOLO');
  const prompt = workflow.slice(workflow.indexOf('const WESTY_WORKFLOW_PROMPT'));
  const prior = checks.slice(0, checks.indexOf("        'event_log_errors'")) + checks.slice(checks.lastIndexOf('    ];'));
  assert.equal(sha(prior + prompt), '2660c3bfaa819a4df1ed8897f2bc5ace095340b23f502e362cc8768c031fd789');
  const s11 = checks.slice(0, checks.indexOf("        'pending_restart'")) + checks.slice(checks.lastIndexOf('    ];'));
  assert.equal(sha(s11 + prompt), '814388813fad51f3baad48bc746968cada40f7fb73e34e03f24ff785cf9b637d');
  assert.equal(sha(checks + prompt), 'ff455c527fd1fa7fdf95f18749491f03ae5c79e8f65c546b6c70fc861214e110');
});
