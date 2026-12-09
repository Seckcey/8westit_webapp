// S11 guard: the diagnose-only ceiling has one owner, can only lower, and is driven by route data.
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.resolve(__dirname, '../..');
const library = path.join(root, 'portal/lib');
// Git stores LF. A Windows checkout may hand back CRLF, and the pins below are written for LF.
const read = file => fs.readFileSync(path.join(library, file), 'utf8').replace(/\r\n/g, '\n');
const between = (text, from, to) => {
    const start = text.indexOf(from);
    const end = text.indexOf(to, start + from.length);
    assert.ok(start >= 0 && end > start, `${from} .. ${to}`);
    return text.slice(start, end);
};

test('the effective level owns the single diagnose-only ceiling', () => {
    const autonomy = read('westy_autonomy.php');
    const effective = between(autonomy, 'function westy_autonomy_effective(', '\n}\n');
    // Read-only work is never limited or looked up; every other class is. The only value is Ask first.
    assert.match(effective, /if\(\$class!=='C0'\)\{\s*try\{\$diagnoseOnly=westy_autonomy_session_diagnose_only\(\$pdo,\$session\);\}/);
    // An unreadable alert link is held to diagnosis; only a retryable database error escapes.
    assert.match(effective, /catch\(Throwable \$e\)\{if\(westy_stop_retryable_database_error\(\$e\)\)throw \$e;\$diagnoseOnly=true;\}\s*if\(\$diagnoseOnly\)\$result\['limits'\]\['route'\]='propose';/);
    assert.match(effective, /\$result\['level'\]=westy_autonomy_min\(\$result\['limits'\]\);/);
    assert.deepEqual(autonomy.match(/\['limits'\]\['route'\]\s*=[^=][^;]*;/g), ["['limits']['route']='propose';"]);
    const owners = fs.readdirSync(library).filter(file => file.endsWith('.php') && file !== 'config.php')
        .filter(file => /\['limits'\]\['route'\]\s*=[^=]/.test(read(file)));
    assert.deepEqual(owners, ['westy_autonomy.php']);
});

test('the session lookup trusts server rows only', () => {
    const autonomy = read('westy_autonomy.php');
    const lookup = between(autonomy, 'function westy_autonomy_session_diagnose_only(', '\n}\n');
    // The caller's array supplies the session id and nothing else: no rule, alert or workflow key.
    assert.deepEqual([...new Set(lookup.match(/\$session\[[^\]]*\]/g))], ["$session['id']"]);
    assert.match(lookup, /\$item=westy_queue_item_for_session\(\$pdo,\$sid\);/);
    assert.match(lookup, /\$workflow=westy_workflow_for_session\(\$pdo,\$sid\);/);
    // An unqueued session inside a transaction gets a current read of its own workflow row.
    assert.match(lookup, /if\(\$workflow===null&&\$item===null&&\$pdo->inTransaction\(\)[^{]*\{[\s\S]*FROM westy_alert_workflows WHERE tenant_id=\? AND session_id=\?'\.\$lock/);
    assert.match(lookup, /JOIN agents a ON a\.id=al\.agent_id\s+WHERE a\.tenant_id=\? AND a\.id=\? AND al\.id=\?/);
    // A missing rule is an error, never "not diagnose-only".
    assert.match(lookup, /if\(!is_string\(\$rule\)\|\|\$rule===''\)throw new RuntimeException\(/);
});

test('no caller re-decides the route', () => {
    for (const entry of ['westy_adaptive.php', 'automation_dispatch.php', 'westy_repair.php', 'westy_alert_queue.php',
        'endpoint_terminal_alert.php', 'ai_staff.php', 'repair_execution.php', 'repair_recipes.php']) {
        assert.doesNotMatch(read(entry), /westy_route_(?:mode|diagnose_only)\(|westy_autonomy_session_diagnose_only\(/, entry);
    }
    // The driver only tells the model what the ceiling will enforce. It grants nothing.
    const driver = read('westy_diag_driver.php');
    assert.equal((driver.match(/westy_autonomy_session_diagnose_only\(/g) || []).length, 1);
    assert.match(driver, /if\(westy_autonomy_session_diagnose_only\(\$pdo,\$session\)\)\{\s*require_once __DIR__\.'\/westy_routes\.php';\s*\$instructions\[\]=WESTY_DIAGNOSE_ONLY_INSTRUCTION;/);
    assert.doesNotMatch(read('ai.php'), /WESTY_DIAGNOSE_ONLY_INSTRUCTION|westy_routes/);
});

test('the route table is data: anchored entries, two modes, and intake reads nothing else', () => {
    const routes = read('westy_routes.php');
    const table = between(routes, 'const WESTY_ALERT_ROUTES = [', '];');
    const entries = table.split('\n').slice(1).map(line => line.trim()).filter(Boolean);
    assert.equal(entries.length, 15);
    // Exact entry and closed patterns: a generic pattern could otherwise admit custom keys without naming them.
    assert.deepEqual(entries.filter(entry => entry.includes('custom_')), [
        "['key' => 'custom_restart_overdue_days:Windows', 'mode' => 'standard'],",
        "['key' => 'custom_component_cleanup_due:C:', 'mode' => 'standard'],",
        "['key' => 'custom_print_jobs_stuck:Spooler', 'mode' => 'standard'],",
    ]);
    assert.deepEqual(entries.filter(entry => entry.startsWith("['pattern'")), [
        "['pattern' => '/^(disk_pct|disk_free_gb):[A-Za-z]:$/D', 'mode' => 'standard'],",
        "['pattern' => '/^(svc_running|proc_running):[A-Za-z0-9_.-]{1,128}$/D', 'mode' => 'standard'],",
        "['pattern' => '/^eventlog_error_count:[A-Za-z0-9 ._-]{1,64}$/D', 'mode' => 'diagnose_only'],",
    ]);
    for (const entry of entries) {
        assert.match(entry, /^\['(?:key' => '[^']+'|pattern' => '\/\^[^']+\$\/D'), 'mode' => '(?:standard|diagnose_only)'\],$/, entry);
    }
    assert.deepEqual(entries.filter(entry => entry.includes("'diagnose_only'")), [
        "['key' => 'agent_update_stalled', 'mode' => 'diagnose_only'],",
        "['key' => 'win_patch_install_failed', 'mode' => 'diagnose_only'],",
        "['pattern' => '/^eventlog_error_count:[A-Za-z0-9 ._-]{1,64}$/D', 'mode' => 'diagnose_only'],",
        "['key' => 'script_signal', 'mode' => 'diagnose_only'],",
        "['key' => 'native_failed_services', 'mode' => 'diagnose_only'],",
    ]);
    for (const metric of ['cpu','mem']) {
        assert.ok(entries.includes("['key' => 'baseline:" + metric + "', 'mode' => 'standard'],"));
    }
    assert.doesNotMatch(table, /baseline:disk|offline|win_updates_critical_pending_days|win_reboot_pending_days|snmp|netalert|netrule/);
    const intake = read('westy_automatic_queue.php');
    assert.match(between(intake, 'function westy_automatic_rule_supported(', '\n}\n'),
        /require_once __DIR__\.'\/westy_routes\.php';\s*return westy_route_mode\(\$rule,\$platform\)!==null;/);
});
