// Commands typed in the endpoint terminal do not pass through mp_job_insert().
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const sources = new Map();
function collect(dir) {
  for (const entry of fs.readdirSync(path.join(REPO_ROOT, 'portal', dir), { withFileTypes: true })) {
    const name = dir ? dir + '/' + entry.name : entry.name;
    if (name === 'tests' || entry.name === 'config.php' || entry.name.startsWith('.env')) continue;
    if (entry.isDirectory()) collect(name);
    else if (entry.isFile() && entry.name.endsWith('.php')) {
      const source = fs.readFileSync(path.join(REPO_ROOT, 'portal', name), 'utf8');
      sources.set(name, source.replace(/\r\n/g, '\n').replace(/\/\*[\s\S]*?\*\/|^\s*\/\/.*$/gm, ''));
    }
  }
}
collect('');
function owners(pattern) {
  return [...sources].filter(([, source]) => pattern.test(source)).map(([file]) => file).sort();
}
function definition(file, name) {
  const source = sources.get('lib/' + file + '.php') || '';
  const match = source.match(new RegExp('^function ' + name + '\\s*\\([\\s\\S]*?^}', 'm'));
  assert.ok(match, 'expected ' + name + ' in ' + file);
  return match[0];
}

test('the allow index migration is online and the locking reader does not force an index', () => {
  const file = path.join(REPO_ROOT, 'portal/db/migrations/westy_2026-12-09_recipe_allow_audit_index.sql');
  const sql = fs.readFileSync(file, 'utf8').replace(/^\s*--[^\n]*/gm, '').trim().replace(/\s+/g, ' ');
  assert.equal(sql, 'ALTER TABLE audit_log ADD INDEX idx_audit_tenant_action_id (tenant_id, action, id), ALGORITHM=INPLACE, LOCK=NONE;');
  const reader = definition('westy_recipe_allow', 'westy_recipe_allow_decision');
  assert.match(reader, /FOR SHARE/);
  assert.doesNotMatch(reader, /(?:FORCE|USE|IGNORE)\s+INDEX/i);
});

test('client_recipe_allow has exactly one writer file', () => {
  const action = /['"]client_recipe_allow['"]/;
  assert.deepEqual(owners(action), ['lib/audit_trail.php', 'lib/client_autonomy.php', 'lib/westy_recipe_allow.php']);
  assert.doesNotMatch(sources.get('lib/audit_trail.php').replace(/^\s*'client_recipe_allow'\s*=>\s*'[^']+',\s*$/m, ''), action);
  for (const name of ['client_autonomy_recipe_allow', 'client_autonomy_recipe_stop']) {
    assert.match(definition('client_autonomy', name), /mp_audit_write\s*\([^;]*['"]client_recipe_allow['"]/);
  }
  const reader = definition('westy_recipe_allow', 'westy_recipe_allow_decision');
  assert.match(definition('westy_recipe_allow', 'westy_recipe_allowed'), /return westy_recipe_allow_decision\(\$pdo, \$clientId, \$catalogKey\)\['state'\] === 'allowed'/);
  assert.match(reader, /SELECT\b[^;]*['"]client_recipe_allow['"]/i);
  assert.doesNotMatch(sources.get('lib/westy_recipe_allow.php').replace(reader, ''), action);
  assert.doesNotMatch(reader, /\bmp_audit_write\s*\(|\b(?:INSERT\s+INTO|UPDATE|DELETE\s+FROM)\s+audit_log\b/i);
});
test('only the Autonomy page calls client_autonomy_recipe_allow', () => {
  assert.deepEqual(owners(/\bclient_autonomy_recipe_allow\s*\(/), ['lib/client_autonomy.php', 'public/client_autonomy.php']);
});
test('only the explicit Turn on action calls the client switch writer', () => {
  assert.deepEqual(owners(/(?<!function )\bclient_autonomy_westy_on\s*\(/), ['public/client_autonomy.php']);
  const page = sources.get('public/client_autonomy.php');
  assert.equal((page.match(/\bclient_autonomy_westy_on\s*\(/g) || []).length, 1);
  const action = page.match(/\bcase\s+['"]westy_on['"]\s*:([\s\S]*?)(?=\bcase\s+['"]|\bdefault\s*:)/);
  assert.ok(action);
  assert.match(action[1], /\bclient_autonomy_westy_on\s*\(/);
});
test('person_act is set only at the three human entry points', () => {
  const setters = owners(/['"]person_act['"]\s*=>|\[['"]person_act['"]\]\s*=(?!=)/);
  assert.deepEqual(setters.filter(f => f !== 'lib/job_dispatch.php' && f !== 'lib/jobs.php'),
    ['lib/script_run_admission.php', 'lib/scripts.php', 'public/agent.php']);
  for (const file of ['lib/job_dispatch.php', 'lib/jobs.php']) {
    assert.doesNotMatch(sources.get(file), /['"]person_act['"]\s*(?:=>|\]\s*=)\s*(?:\[|array\s*\()/);
  }
});
test("the marker's callers are pinned", () => {
  for (const [name, def, caller] of [
    ['script_run_on_agent', 'lib/scripts.php', 'public/agent.php'],
    ['script_run_create', 'lib/script_run_create.php', 'public/api/script_runs.php'],
    ['script_run_prepare', 'lib/script_run_create.php', 'public/script_run_new.php'],
  ]) {
    assert.deepEqual(owners(new RegExp('(?<!function )\\b' + name + '\\s*\\(')), [caller], name);
    assert.ok(sources.get(def).includes('function ' + name + '('));
  }
  assert.deepEqual(owners(/INSERT\s+INTO\s+script_runs\b/i), ['lib/script_run_create.php']);
});
test('the mint guard sits inside mp_job_insert before the insert', () => {
  const jobs = sources.get('lib/jobs.php');
  assert.match(jobs.split(/^(?:final class|function) /m)[0], /^require_once\s+__DIR__\s*\.\s*'\/westy_recipe_allow\.php';\s*$/m);
  const mint = definition('jobs', 'mp_job_insert_scoped');
  const lock = mint.indexOf('FOR UPDATE', mint.indexOf('FROM agents'));
  const call = mint.search(/^\s*westy_recipe_allow_guard\(\$pdo,\s*\$agentId,\s*\$payload,\s*\$opts\);/m);
  assert.match(mint.slice(0, lock), /FROM tenants[^;]*FOR UPDATE/);
  assert.ok(lock >= 0 && call > lock && call < mint.indexOf('INSERT INTO jobs'), 'guard every payload under the agent lock');
  const between = mint.slice(lock, call).split('\n').slice(1).join('\n');
  assert.equal((between.match(/{/g) || []).length, (between.match(/}/g) || []).length, 'guard is at transaction scope');
  assert.match(mint.slice(call), /catch\s*\(Throwable\s+(\$\w+)\)\s*\{[^{}]*throw\s+\1;/);
});
test('changing the temp pin requires a refusing mint and delivery guard', () => {
  const original = '0476e4d4d39b82d8da31a511476cc0e30e46d121638d2dbaae15089b86f9066f';
  const current = sources.get('lib/script_catalog_pins.php').match(/'maint_clear_temp'\s*=>\s*'([0-9a-f]{64})'/);
  assert.ok(current, 'current temp pin');
  if (current[1] === original) return;
  assert.match(definition('westy_recipe_allow', 'westy_recipe_allow_guard'), /throw\s+new WestyRecipeNotAllowed/);
  assert.match(definition('westy_recipe_allow', 'westy_recipe_allow_key_for_payload'), /hash_equals\(/);
  assert.match(definition('westy_recipe_allow', 'westy_recipe_allow_delivery_ok'), /return false;/);
});
test('dispatch forwards execution and person_act on all three branches', () => {
  const dispatch = definition('job_dispatch', 'mp_job_dispatch_rt');
  assert.match(dispatch, /\$authority = array_intersect_key\(\$opts, \['execution'=>true, 'person_act'=>true\]\);/);
  const calls = [...dispatch.matchAll(/\bmp_job_insert\(\s*\$pdo\s*,\s*\$agentId\s*,\s*\$createdBy\s*,\s*\$type\s*,\s*\$payload\s*,\s*([\s\S]*?)\);/g)];
  assert.equal(calls.length, 3);
  for (const [index, call] of calls.entries()) {
    const expression = call[1].trim();
    if (expression === '$opts') continue;
    let options = expression;
    if (/^\$\w+$/.test(expression)) {
      const before = dispatch.slice(0, call.index);
      const assignment = [...before.matchAll(new RegExp('\\' + expression + '\\s*=(?!=)', 'g'))].at(-1);
      assert.ok(assignment, 'options initialized for mint ' + (index + 1));
      options = before.slice(assignment.index);
    }
    if (/^\$authority\b|^\$mintOpts\s*=\s*\$authority\b/.test(options.trim())) continue;
    for (const field of ['execution', 'person_act']) {
      assert.ok(options.includes("$opts['" + field + "']") || options.includes('...$opts'),
        'mint ' + (index + 1) + ' forwards ' + field);
    }
  }
});
test('the payload key is found only by mp_approval_body_hash', () => {
  const matcher = definition('westy_recipe_allow', 'westy_recipe_allow_key_for_payload');
  assert.match(matcher, /mp_approval_body_hash\(\$payload\)/);
  assert.match(matcher, /hash_equals\(/);
  const lazy = "if (!function_exists('mp_approval_body_hash')) require_once __DIR__.'/automation_approval.php';";
  assert.ok(matcher.includes(lazy), 'use the loaded approval helper or require the real implementation');
  assert.doesNotMatch(matcher.replace(lazy, ''), /require|function_exists|\bis_file\s*\(/);
  assert.doesNotMatch(matcher, /\bhash\(/);
  assert.doesNotMatch(definition('westy_recipe_allow', 'westy_recipe_allow_guard'), /\[['"]catalog_key['"]\]/);
});
test('delivery recheck is in check_authority', () => {
  const authority = definition('repair_execution', 'repair_execution_check_authority');
  const call = authority.indexOf('westy_recipe_allow_delivery_ok(');
  assert.ok(call >= 0 && call < authority.indexOf('return true'), 'check allow before a receipt grants delivery');
});
test('the newest allow record is locked and judged before filtering its actor', () => {
  const reader = definition('westy_recipe_allow', 'westy_recipe_allow_decision');
  assert.match(reader, /ORDER BY (?:\w+\.)?id DESC\s+LIMIT 1/i);
  assert.match(reader, /FOR SHARE/i);
  const where = reader.match(/\bWHERE\b([\s\S]*?)ORDER BY/i);
  assert.ok(where, 'tenant and detail prefix lookup');
  assert.match(where[1], /tenant_id/);
  assert.doesNotMatch(where[1], /\b(user_id|actor_type|ai_staff_id)\b/);
});

test('allow and cancellation scope every client read to the tenant', () => {
  for (const [module, name] of [
    ['westy_recipe_allow', 'westy_recipe_allow_decision'],
    ['westy_recipe_allow', 'westy_recipe_allow_client'],
    ['westy_recipe_allow', 'westy_recipe_person_act'],
    ['westy_recipe_allow', 'westy_recipe_allow_cancel_queued'],
    ['script_runs', 'script_run_admin_body'],
  ]) {
    const source = definition(module, name);
    assert.match(source, /\btenant_id\b/i);
    assert.match(source, /\btenant_require\(/);
    assert.doesNotMatch(source, /tenant_prepare\s*\([^;]*\bFROM agents\b(?:(?!\bJOIN\b)[^;])*;/i);
  }
});
