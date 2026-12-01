'use strict';
const { test } = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const read = file => fs.readFileSync(path.join(__dirname, '../..', file), 'utf8').replace(/\r\n/g, '\n');

test('the planner can insert a draft and never starts work on a computer', () => {
    const planner = read('portal/lib/patch_planner.php');
    const cron = read('portal/cron/patch_planner.php');
    assert.match(planner, /INSERT INTO patch_rollouts\b[\s\S]*?'draft'/);
    const coverageRead = /SELECT 1 FROM patch_rollout_schedules WHERE tenant_id=\? AND is_enabled=1\s+AND \(scope_type='global' OR \(scope_type='client' AND scope_id=\?\)\) LIMIT 1/;
    let remaining = planner;
    for (const allowed of [
        coverageRead,
        /SELECT is_default FROM patch_rollout_schedules WHERE tenant_id=\? LIMIT 0/,
        /SELECT 1 FROM patch_rollout_schedules s\s+LEFT JOIN sites/,
        /INSERT INTO patch_rollout_schedules\s+\(tenant_id,name,scope_type,scope_id,window_id,ring_order,recurrence,dow,dom,at_time,advance_after_min,max_failure_pct,\s*is_enabled,enabled_at,is_default,created_by\)/,
    ]) {
        assert.match(remaining, allowed);
        remaining = remaining.replace(allowed, '');
    }
    assert.doesNotMatch(remaining + cron, /['"]running['"]|UPDATE\s+patch_rollouts|patch_rollout_schedules|mp_job_insert\(|ai_staff_complete\(|ai_spend_ledger/i);
    const actions = read('portal/public/patches_action.php');
    assert.ok(actions.indexOf("!== 'admin'") >= 0 && actions.indexOf("!== 'admin'") < actions.indexOf("if ($action === 'rollout_status')"));
});

test('the daily cron reaches the locked role check before a draft can be inserted', () => {
    const cron = read('portal/cron/patch_planner.php');
    const planner = read('portal/lib/patch_planner.php');
    assert.match(cron, /mp_run_active_tenants\([\s\S]*?diag_lock\([\s\S]*?patch_planner_run\(/);
    assert.match(planner, /function patch_planner_run\([\s\S]*?patch_planner_due\([\s\S]*?patch_planner_draft\(/);
    const start = planner.indexOf('function patch_planner_draft(');
    const draft = planner.slice(start);
    assert.ok(start >= 0);
    assert.match(draft, /mp_active_tenant_write\([\s\S]*?ai_staff_member\(\$pdo, 'patch_planner', true\)[\s\S]*?\['status'\] !== 'active'[\s\S]*?return [^;]+;[\s\S]*?INSERT INTO patch_rollouts/);
});

test('the daily tenant lock covers standard schedules before monthly plans', () => {
    const cron = read('portal/cron/patch_planner.php');
    assert.match(cron, /diag_lock\([\s\S]*patch_default_schedules_ensure\(\$pdo, \$now\)[\s\S]*catch \(Throwable[^)]*\)[\s\S]*patch_planner_run\(\$pdo, \$now\)[\s\S]*diag_unlock\(/);
    const planner = read('portal/lib/patch_planner.php');
    assert.match(planner, /function patch_default_schedules_ensure\([\s\S]*?mp_active_tenant_write\([\s\S]*?client_autonomy_locked_row\([\s\S]*?INSERT INTO patch_rollout_schedules/);
});

test('the standard schedule marker is additive and deletion is refused on the server', () => {
    const sql = read('portal/db/migrations/2026-12-01_patch_schedule_is_default.sql');
    assert.match(sql, /ALTER TABLE patch_rollout_schedules\s+ADD COLUMN is_default TINYINT\(1\) NOT NULL DEFAULT 0, ALGORITHM=INSTANT;/);
    assert.match(sql, /SIGNAL SQLSTATE '45000'/);
    const create = (source, table) => source.match(new RegExp('CREATE TABLE IF NOT EXISTS ' + table + ' \\([\\s\\S]*?\\) ENGINE=InnoDB[^;]*;'))?.[0];
    const schema = read('portal/db/schema.sql');
    const schedules = create(schema, 'patch_rollout_schedules');
    assert.ok(schedules, 'fresh schema includes the recurring table');
    const marker = /^  is_default\s+TINYINT\(1\) NOT NULL DEFAULT 0,\n/m;
    assert.match(schedules, marker);
    assert.equal(schedules.replace(marker, ''), create(read('portal/db/migrations/2026-08-12_phase3_recurring_patch_plans.sql'), 'patch_rollout_schedules'));
    assert.equal(create(schema, 'maintenance_windows'), create(read('portal/db/migrations/2026-07-01_phase2_maint_webhook.sql'), 'maintenance_windows'));
    const action = read('portal/public/patches_action.php');
    assert.match(action, /schedule_delete'[\s\S]*SELECT is_default FROM patch_rollout_schedules WHERE id=\? AND tenant_id=\? FOR UPDATE[\s\S]*Turn the standard schedule off instead\.', 409/);
    assert.match(read('portal/public/patches_data.php'), /'is_default'\s*=>\s*\(int\)\$schedule\['is_default'\]/);
    const ui = read('portal/public/patches.php');
    assert.match(ui, /if \(s\.is_default\).*'Standard'/);
    assert.match(ui, /if \(!s\.is_default\).*btn\('Delete'[^\n]+schedule_delete/);
});
