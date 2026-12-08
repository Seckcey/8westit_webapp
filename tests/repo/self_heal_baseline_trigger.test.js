const {test} = require('node:test');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');

test('both enforced CHECK replacements admit exactly the versioned empty-instance forms', () => {
    const php = readFileSync('portal/lib/self_healing.php', 'utf8');
    const sql = readFileSync('portal/db/migrations/2026-12-07_self_heal_baseline_trigger.sql', 'utf8')
        .replace(/^--.*$/gm, '');
    const forms = php.match(/const MP_SELF_HEAL_EMPTY_INSTANCE_FORMS = \[([\s\S]*?)\n\];/)[1];
    const pairs = [...forms.matchAll(/\['([^']+)',\s*'([^']+)',\s*([23])\]/g)];
    assert.deepEqual(pairs.map(([,r,m,v]) => [r,m,Number(v)]), [
        ['mem','mem',2], ['cpu','cpu',2], ['baseline:mem','mem',3], ['baseline:cpu','cpu',3],
        ['win_patch_install_failed','win_patch_install_failed',3],
    ]);
    const alters = [...sql.matchAll(/ALTER TABLE (\w+)\s+DROP CHECK (\w+),\s+ADD CONSTRAINT (\w+) CHECK \(([\s\S]*?)ALGORITHM=COPY;/g)];
    assert.deepEqual(alters.map(a => a.slice(1,4)), [
        ['automation_run_outcomes','ck_autorunoutcome_snapshot_v2','ck_autorunoutcome_snapshot_v3'],
        ['automation_v2_policies','ck_autov2policy_trigger_v2','ck_autov2policy_trigger_v3'],
    ]);
    for (const [, table,,, clause] of alters) {
        const col = table === 'automation_run_outcomes' ? 'trigger' : 'match';
        const pair = new RegExp("CAST\\("+col+"_rule_key AS BINARY\\) = '([^']+)' AND CAST\\("+col+"_metric_key AS BINARY\\) = '([^']+)'", 'g');
        assert.deepEqual([...clause.matchAll(pair)].map(m => m.slice(1)), pairs.map(m => m.slice(1,3)));
    }
    assert.doesNotMatch(sql, /IF NOT EXISTS|INSERT INTO|UPDATE |DELETE FROM/i);
});
