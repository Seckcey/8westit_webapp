'use strict';

/**
 * Smarter Alerts custom-metrics repository guard.
 *
 * Pins the marker boundary, scheduled-job attribution, both post-result hooks, reuse of the existing
 * metric/alert engine, tenant-scoped discovery in the rule editor, and CI/documentation wiring.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

function read(rel) { return fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n'); }

const LIB = read('portal/lib/script_metric.php');
const POLL = read('portal/public/api/jobs.php');
const RT = read('portal/public/api/svc/job_result.php');
const DATA = read('portal/public/alerts_data.php');
const PAGE = read('portal/public/alerts.php');
const ALERTS = read('portal/lib/alerts.php');
const CI = read('.github/workflows/ci.yml');
const SUITE = read('portal/tests/script_metric_test.php');

test('the marker is strict, reserved, numeric, and bounded', () => {
  assert.match(LIB, /function script_metric_eval\(string \$output\): array/);
  assert.match(LIB, /\^MP-METRIC:/, 'the whole-line parser must anchor the marker');
  assert.match(LIB, /custom_\[a-z0-9\]/, 'keys must use the reserved custom namespace');
  assert.match(LIB, /MP_SCRIPT_METRIC_MAX_SAMPLES = 16/);
  assert.match(LIB, /MP_SCRIPT_METRIC_ABS_MAX = 1000000000000\.0/);
  assert.match(LIB, /is_finite\(\$value\)/);
  assert.doesNotMatch(LIB, /instance[^\n]*\$m\[/i, 'v1 must not accept user-supplied instance labels');
});

test('only successful attributed scheduled jobs can store samples', () => {
  assert.match(LIB, /\$status !== 'done'/, 'anything other than done must be inert');
  assert.match(LIB, /script_dispatch_links WHERE job_id=\? AND agent_id=\?/,
    'the authenticated agent must agree with the dispatch attribution');
  assert.match(LIB, /INSERT INTO agent_metric_samples/);
  assert.match(LIB, /ON DUPLICATE KEY UPDATE value=VALUES\(value\)/, 'same-second retries must be safe');
  assert.match(LIB, /alerts_evaluate\(\$pdo, \$agentId, \$samples, \$sampledAt\)/,
    'custom samples must reuse the existing threshold state machine');
  assert.doesNotMatch(LIB, /INSERT INTO alerts/i, 'this slice must not create a parallel alert writer');
});

test('Only Spooler, Windows and C: are assigned instances and device output cannot specify one', () => {
  assert.match(LIB, /const MP_SCRIPT_METRIC_INSTANCES = \['custom_print_jobs_stuck' => 'Spooler', 'custom_restart_overdue_days' => 'Windows', 'custom_component_cleanup_due' => 'C:', 'custom_compact_os_due' => 'C:'\];/);
  const evaluator = LIB.split('function script_metric_eval(')[1].split('\n}')[0];
  assert.ok(evaluator.includes(String.raw`/^MP-METRIC:\s*(custom_[a-z0-9][a-z0-9_]{0,32})\s*=\s*(-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?)$/`));
  assert.match(evaluator, /\$samples = \[\];\s*foreach \(\$values as \$key => \$value\) \$samples\[\] = \[\$key, MP_SCRIPT_METRIC_INSTANCES\[\$key\] \?\? '', \$value\];\s*return \$samples;\s*$/);
  assert.equal((evaluator.match(/\breturn\b/g) || []).length, 2);
});

test('both result paths invoke the guarded custom-metric hook after their durable write', () => {
  for (const [label, src, write] of [
    ['poll', POLL, 'UPDATE jobs SET status=?, exit_code=?, output=?, finished_at=NOW()'],
    ['realtime', RT, 'UPDATE jobs'],
  ]) {
    const writeAt = src.indexOf(write);
    const hookAt = src.indexOf('script_metric_handle_completion(');
    assert.ok(writeAt >= 0 && hookAt > writeAt, `${label}: hook must follow job result persistence`);
    assert.match(src, /is_file\(\$metricLib\)/, `${label}: optional library load must be guarded`);
    assert.match(src, /metric evaluation must never break the (job )?result write/,
      `${label}: metric failures must not reject a durable result`);
  }
});

test('the rule editor offers the built-in print rule and discovers other custom keys within its tenant', () => {
  assert.match(DATA, /\$customMetricKeys = \['custom_print_jobs_stuck'=>true,'custom_restart_overdue_days'=>true,'custom_component_cleanup_due'=>true,'custom_compact_os_due'=>true\]/);
  assert.match(DATA, /FROM agents a JOIN agent_metric_samples s ON s\.agent_id = a\.id/);
  assert.match(DATA, /WHERE a\.tenant_id = \?/);
  assert.match(DATA, /LEFT\(s\.metric_key, 7\) = 'custom_'/);
  assert.match(DATA, /LIMIT 100/, 'the catalog query must stay bounded');
  assert.match(DATA, /TenantScopeMissing\|TenantNotScoped/, 'tenancy refusals must remain loud');
  assert.match(DATA, /foreach \(\$rules as \$rule\)/,
    'an authored custom rule must remain editable after raw history retention expires');
  assert.match(ALERTS, /'Custom: ' \./, 'custom keys need a readable alert label');
  assert.match(PAGE, /MP-METRIC: custom_backup_age_hours=2/, 'the UI must show the exact first-slice format');
});

test('the rule editor describes both print rule identities and preserves an authored exact override', () => {
  const vm = require('node:vm');
  const key = 'custom_print_jobs_stuck';
  const exact = key + ':Spooler';
  const context = {data: {metrics: [{key, label: 'Print jobs stuck', unit: 'jobs'}]}};
  const names = PAGE.slice(PAGE.indexOf('  function metricByKey('), PAGE.indexOf('  function renderRules('));
  const form = PAGE.slice(PAGE.indexOf('  function buildMetricRows('), PAGE.indexOf('  function openEditor('));
  vm.runInNewContext(names + form, context);
  const rule = {op: 'gte', critical: 1, for_min: 10};
  assert.equal(context.ruleSentences({[key]: rule})[0], 'Critical when Print jobs stuck stays at or above 1 job for 10 minutes');
  assert.match(context.ruleSentences({[exact]: rule})[0], /Print jobs stuck \(Spooler\)/);
  const formRows = [];
  context.$ = () => ({appendChild: row => formRows.push(row.dataset.key)});
  context.el = () => ({dataset: {}, appendChild() {}});
  context.OPS = {gte: '≥'};
  context.buildMetricRows({[exact]: rule});
  assert.deepEqual(formRows, [key, exact]);
  formRows.length = 0;
  context.buildMetricRows({});
  assert.deepEqual(formRows, [key]);
  const restart = 'custom_restart_overdue_days';
  context.data.metrics = [{key: restart, label: 'Restart overdue', unit: 'days'}];
  assert.match(context.ruleSentences({[restart + ':Windows']: {op:'gte', warning:7}})[0], /Restart overdue \(Windows\).*7 days/);
  formRows.length = 0;
  context.buildMetricRows({[restart + ':Windows']: rule});
  assert.deepEqual(formRows, [restart, restart + ':Windows']);
  const cleanup = 'custom_component_cleanup_due';
  const drive = cleanup + ':C:';
  context.data.metrics = [{key: cleanup, label: 'System drive cleanup due', unit: ''}];
  assert.equal(context.metricByKey(drive).label, 'System drive cleanup due (C:)');
  assert.equal(context.ruleSentences({[drive]: {op:'gte', critical:1}})[0], 'Critical when System drive cleanup due (C:) is at or above 1');
  formRows.length = 0;
  context.buildMetricRows({[drive]: rule});
  assert.deepEqual(formRows, [cleanup, drive]);
});

