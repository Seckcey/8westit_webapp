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
    assert.doesNotMatch(planner + cron, /['"]running['"]|UPDATE\s+patch_rollouts|patch_rollout_schedules|mp_job_insert\(|ai_staff_complete\(|ai_spend_ledger/i);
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
