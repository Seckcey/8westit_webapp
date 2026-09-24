'use strict';
/**
 * Phase 7 / T-SR — permanent source connection for the nine inheriting-table regressions.
 *
 * The disposable HTTP drills prove whole-page behavior, and tenancy_db_test.php executes the
 * two-tenant red/green SQL semantics. Neither alone proves the production seam still carries that
 * SQL: the historical scripts do not run in CI, and the MySQL fixture copies only selected libs.
 * This automatically discovered guard pins each production seam to its matching executed evidence.
 */
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const read = (rel) => fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const between = (source, start, end) => {
  const a = source.indexOf(start);
  assert.ok(a >= 0, `missing source anchor: ${start}`);
  const b = source.indexOf(end, a + start.length);
  assert.ok(b > a, `missing source end anchor after: ${start}`);
  return source.slice(a, b);
};
const withoutComments = (source) => source
  .replace(/\/\*[\s\S]*?\*\//g, '')
  .replace(/^\s*(?:\/\/|#).*$/gm, '');

const ALERTS = read('portal/lib/alerts.php');
const AUTOMATION_PAGE = read('portal/public/automation.php');
const POLICY_ADMIN = read('portal/lib/policy_admin.php');
const POLICY = read('portal/lib/policy.php');
const POLICIES_PAGE = read('portal/public/policies.php');
const LAN_DEPLOY = read('portal/lib/lan_deploy.php');
const NETWORK = read('portal/public/network.php');
const AGENT = read('portal/public/agent.php');
const ENROLL_KEYS = read('portal/public/enroll-keys.php');
const DEPLOY_PAGE = read('portal/public/deploy.php');
const DB = read('portal/tests/tenancy_db_test.php');
const TENANCY = read('portal/lib/tenancy.php');
const PREFLIGHT_LIB = read('portal/lib/tenancy_readiness.php');
const PREFLIGHT_CLI = read('portal/cron/tenancy_pool_preflight.php');
const CURRENT_DRILL = read('docs/PHASE_7_TSR_DRILL_PROBES_CURRENT.sh');
const HISTORICAL_R2 = read('docs/PHASE_7_TSR_DRILL_PROBES_ROUND2.sh');

test('R1-01: alert ack and resolve stay tied to the alert agent tenant', () => {
  const ack = between(ALERTS, 'function alert_ack(', 'function alert_manual_resolve(');
  const resolve = between(ALERTS, 'function alert_manual_resolve(', 'function maintenance_active_for_agent(');
  for (const [name, block] of [['ack', ack], ['resolve', resolve]]) {
    assert.match(block, /EXISTS \(SELECT 1 FROM agents g WHERE g\.id = alerts\.agent_id AND g\.tenant_id = \?\)/,
      `${name} must derive alert ownership through agents.tenant_id`);
    assert.match(block, /tenant_require\(\)/, `${name} must bind the acting tenant`);
  }
  assert.match(ack, /\$st->execute\(\[gmdate\('Y-m-d H:i:s'\), \$userId, \$alertId, tenant_require\(\)\]\);/,
    'ack must bind date/user/alert/acting-tenant in placeholder order');
  assert.match(ack, /return \$st->rowCount\(\) > 0;/, 'ack must report a zero-row ownership refusal');
  assert.match(resolve, /\$tid\s*=\s*tenant_require\(\);/);
  assert.match(resolve, /\$st->execute\(\[gmdate\('Y-m-d H:i:s'\), \$alertId, \$tid\]\);/,
    'resolve must bind date/alert/acting-tenant in placeholder order');
  const resolveWrite = resolve.indexOf("$st->execute([gmdate('Y-m-d H:i:s'), $alertId, $tid]);");
  const resolveRefusal = resolve.indexOf('if ($st->rowCount() === 0) return false;');
  const stateReset = resolve.indexOf('UPDATE alert_state SET');
  assert.ok(resolveWrite >= 0 && resolveRefusal > resolveWrite && stateReset > resolveRefusal,
    'a zero-row resolve must return before the dependent alert_state mutation');
  assert.match(DB, /pre-fix ack shape leaked/);
  assert.match(DB, /cross-tenant alert resolve transitions ZERO rows/);
  assert.match(DB, /owning tenant.*resolve lands unchanged/);
});

test('R1-02: automation scope picker has four source-pinned tenant boundaries', () => {
  const picker = between(AUTOMATION_PAGE, '$agSt = db()->prepare(', '$DOW = [');
  assert.match(picker, /FROM agents WHERE is_archived=0 AND tenant_id=\?/);
  assert.match(picker, /FROM clients WHERE tenant_id = \?/);
  assert.match(picker, /FROM sites s JOIN clients c ON c\.id = s\.client_id AND c\.tenant_id = \?/);
  assert.match(picker, /FROM device_groups g JOIN clients c ON c\.id = g\.client_id AND c\.tenant_id = \?/);
  assert.match(picker, /\$agSt->execute\(\[tenant_require\(\)\]\);/,
    'the agent predicate must receive the acting tenant');
  assert.match(picker, /'clients'\s*=>\s*tenant_query\(db\(\), 'SELECT id, name FROM clients WHERE tenant_id = \? ORDER BY name', \[tenant_require\(\)\]\)->fetchAll\(\)/);
  assert.match(picker, /'sites'\s*=>\s*tenant_query\(db\(\), 'SELECT s\.id, s\.name FROM sites s JOIN clients c ON c\.id = s\.client_id AND c\.tenant_id = \? ORDER BY s\.name', \[tenant_require\(\)\]\)->fetchAll\(\)/);
  assert.match(picker, /'groups'\s*=>\s*tenant_query\(db\(\), 'SELECT g\.id, g\.name FROM device_groups g JOIN clients c ON c\.id = g\.client_id AND c\.tenant_id = \? ORDER BY g\.name', \[tenant_require\(\)\]\)->fetchAll\(\)/);
  assert.match(DB, /scope-picker tree is tenant-bounded \(sites\/groups\/agents\)/);
  assert.match(DB, /pre-fix picker read leaked every tenant/);
});

test('R2-F1: every policy fan-out branch and the etag write carry tenant_id', () => {
  const fanout = between(POLICY_ADMIN, 'function policy_agents_for_scope(', 'function policy_refresh_scope_etags(');
  assert.match(fanout, /\$tid = tenant_require\(\);/);
  for (const [scope, start, end, query, bind] of [
    ['global', "case 'global':", "case 'client':", /is_archived = 0 AND tenant_id = \?/, /\$stmt->execute\(\[\$tid\]\);/],
    ['client', "case 'client':", "case 'site':", /client_id = \? AND tenant_id = \?/, /\$stmt->execute\(\[\(int\)\$scopeId, \$tid\]\);/],
    ['site', "case 'site':", "case 'group':", /site_id = \? AND tenant_id = \?/, /\$stmt->execute\(\[\(int\)\$scopeId, \$tid\]\);/],
    ['group', "case 'group':", "case 'device':", /group_id = \? AND tenant_id = \?/, /\$stmt->execute\(\[\(int\)\$scopeId, \$tid\]\);/],
    ['device', "case 'device':", 'default:', /id = \? AND tenant_id = \?/, /\$stmt->execute\(\[\(int\)\$scopeId, \$tid\]\);/],
  ]) {
    const branch = between(fanout, start, end);
    assert.match(branch, query, `${scope} fan-out must carry tenant_id`);
    assert.match(branch, bind, `${scope} fan-out must bind its scope and acting tenant in order`);
  }
  assert.match(fanout, /catch \(TenantScopeMissing\|TenantNotScoped \$e\) \{\s*throw \$e;/,
    'scope failures must not be swallowed as an empty fleet');
  const write = between(POLICY, 'function refresh_agent_policy_etag(', '\n}');
  assert.match(write, /UPDATE agents SET policy_etag = \? WHERE id = \? AND tenant_id = \?/);
  assert.match(write, /->execute\(\[\$etag, \$agentId, tenant_require\(\)\]\);/,
    'etag writes must bind etag/agent/acting-tenant in order');
  assert.match(write, /catch \(TenantScopeMissing\|TenantNotScoped \$e\) \{ throw \$e; \}/,
    'etag scope failures must not be treated as a missing optional column');
  assert.match(DB, /the global policy fan-out returns ONLY the acting tenant/);
  assert.match(DB, /'client' => \['client_id', 21, 11\][\s\S]*'device' => \['id', 201, 101\]/,
    'the executed suite must cover all four targeted fan-out branches as well as global');
  assert.match(DB, /T-SR r2 F1: the \$scope fan-out keeps own scope working and rejects a real foreign scope/);
  assert.match(DB, /pre-fix global fan-out reached every tenant/);
});

test('R2-F2: group deletion resolves members and both deletes inside one tenant', () => {
  const block = between(POLICIES_PAGE, "if ($action === 'group_delete')", "if ($action === 'member_set')");
  assert.match(block, /policy_agents_for_scope\('group', \$id\)/);
  assert.match(block, /DELETE FROM policy_assignments[^\n]*tenant_id = \?/);
  assert.match(block, /DELETE g FROM device_groups g JOIN clients c ON c\.id = g\.client_id AND c\.tenant_id = \? WHERE g\.id = \?/);
  assert.match(block, /foreach \(\$members as \$aid\) refresh_agent_policy_etag\(\$aid\)/);
  const members = block.indexOf("policy_agents_for_scope('group', $id)");
  const assignmentDelete = block.indexOf('DELETE FROM policy_assignments');
  const assignmentBind = block.indexOf('->execute([$id, tenant_require()]);', assignmentDelete);
  const groupDelete = block.indexOf('DELETE g FROM device_groups');
  const groupBind = block.indexOf('->execute([tenant_require(), $id]);', groupDelete);
  const refresh = block.indexOf('foreach ($members as $aid) refresh_agent_policy_etag($aid)');
  assert.ok(members >= 0 && assignmentDelete > members && assignmentBind > assignmentDelete
      && groupDelete > assignmentBind && groupBind > groupDelete && refresh > groupBind,
    'member capture, scoped assignment delete, scoped group delete, and etag refresh must stay ordered and exactly bound');
  assert.match(DB, /pre-fix foreign group lookup reached tenant 1 agent 101/);
  assert.match(DB, /foreign group resolves no members and survives tenant 2 deletion/);
  assert.match(DB, /owned disposable group still deletes/);
});

test('R2-F3: alert-rule scope ownership is static and complete for all four target types', () => {
  const block = between(ALERTS, 'function alert_rule_save(', '// Thresholds');
  assert.match(block, /\$scopeTid = tenant_require\(\);/);
  const branches = [
    ['client', between(block, "if ($scopeType === 'client') {", "} elseif ($scopeType === 'site') {"),
      /SELECT id FROM clients WHERE id=\? AND tenant_id=\?/, /\$chk->execute\(\[\$scopeId, \$scopeTid\]\);/],
    ['site', between(block, "} elseif ($scopeType === 'site') {", "} elseif ($scopeType === 'group') {"),
      /SELECT s\.id FROM sites s JOIN clients c ON c\.id = s\.client_id AND c\.tenant_id = \? WHERE s\.id = \?/, /\$chk->execute\(\[\$scopeTid, \$scopeId\]\);/],
    ['group', between(block, "} elseif ($scopeType === 'group') {", '} else {   // device'),
      /SELECT g\.id FROM device_groups g JOIN clients c ON c\.id = g\.client_id AND c\.tenant_id = \? WHERE g\.id = \?/, /\$chk->execute\(\[\$scopeTid, \$scopeId\]\);/],
    ['device', between(block, '} else {   // device', "if (!$chk->fetch())"),
      /SELECT id FROM agents WHERE id=\? AND tenant_id=\?/, /\$chk->execute\(\[\$scopeId, \$scopeTid\]\);/],
  ];
  for (const [scope, branch, query, bind] of branches) {
    assert.match(branch, query, `${scope} ownership must use its static tenant-scoped SQL`);
    assert.match(branch, bind, `${scope} ownership must bind scope and tenant in placeholder order`);
  }
  assert.match(block, /if \(!\$chk->fetch\(\)\) return \$fail\('scope target not found', 404\);/,
    'a missing or foreign scope must stop before policy persistence');
  const codeOnly = withoutComments(block);
  assert.doesNotMatch(codeOnly, /FROM\s+\$tbl|SELECT id FROM \$tbl/);
  assert.match(DB, /every foreign client\/site\/group\/device scope is absent/);
  assert.match(DB, /every owned client\/site\/group\/device scope still resolves/);
  assert.match(DB, /all four pre-fix existence-only lookups reveal foreign ids/);
});

test('R2-F4: deploy credential creation proves client ownership before INSERT', () => {
  const block = between(LAN_DEPLOY, 'function ld_cred_add(', 'function ld_cred_delete(');
  const ownership = block.indexOf('SELECT id FROM clients WHERE id = ? AND tenant_id = ?');
  const insert = block.indexOf('INSERT INTO lan_deploy_creds');
  const bind = block.indexOf('$own->execute([$clientId, tenant_require()]);');
  const refusal = block.indexOf('if (!$own->fetch())');
  const refusalThrow = block.indexOf("throw new InvalidArgumentException('client, label, username, and password are all required');", refusal);
  assert.ok(ownership >= 0 && bind > ownership && refusal > bind && refusalThrow > refusal && insert > refusalThrow,
    'the exactly bound ownership check must throw before credential INSERT');
  assert.match(DB, /pre-fix raw INSERT plants under a foreign client/);
  assert.match(DB, /owned client still accepts a deploy credential/);
});

test('R2-F5: push-deploy rejects the posted client before any dependent read', () => {
  const block = between(NETWORK, 'function lan_deploy_queue(', '// PRG:');
  const ownership = block.indexOf('SELECT id FROM clients WHERE id = ? AND tenant_id = ?');
  const subnet = block.indexOf("$s24 =");
  const nodeRead = block.indexOf('FROM lan_nodes');
  const keyRead = block.indexOf('FROM enrollment_keys');
  const credRead = block.indexOf('FROM lan_deploy_creds');
  const senderRead = block.indexOf('$sender = lan_wol_sender_for(');
  const bind = block.indexOf('$co->execute([$clientId, tenant_require()]);');
  const refusal = block.indexOf("if (!$co->fetch()) return ['err', 'Pick a valid client.'];");
  assert.ok(ownership >= 0 && bind > ownership && refusal > bind && subnet > refusal
      && nodeRead > refusal && keyRead > refusal && credRead > refusal && senderRead > refusal,
    'the exactly bound client-ownership refusal must precede subnet, node, key, credential, and WOL-sender processing');
  assert.match(block, /if \(!\$co->fetch\(\)\) return \['err', 'Pick a valid client\.'\]/);
  assert.match(DB, /a foreign posted client refuses while the own client advances/);
  assert.match(DB, /pre-fix id-only client lookup accepts the foreign client/);
  assert.match(CURRENT_DRILL, /T-SR-R2-F5: push-deploy posted client/);
  assert.match(CURRENT_DRILL, /foreign client stops at the ownership gate/);
  assert.match(CURRENT_DRILL, /owned client advances to subnet validation/);
  assert.match(HISTORICAL_R2, /F5: cred_delete/,
    'the historical script stays honest; the current runner, not rewritten history, closes true F5');
});

test('R2-F6: device reassignment proves posted-client ownership before the device write', () => {
  const block = between(AGENT, "elseif ($action === 'update_agent')", "elseif ($action === 'update_agent_version')");
  const ownership = block.indexOf('SELECT id FROM clients WHERE id = ? AND tenant_id = ?');
  const update = block.indexOf('mp_native_save_metadata(db(), $id, $name, $cid)');
  const ownershipBind = block.indexOf('$co->execute([$cid, tenant_require()]);');
  const refusal = block.indexOf('if (!$co->fetch())');
  const refusalExit = block.indexOf("header('Location: agent.php?id=' . $id); exit;", refusal);
  assert.ok(ownership >= 0 && ownershipBind > ownership && refusal > ownershipBind
      && refusalExit > refusal && update > refusalExit,
    'the exactly bound posted-client refusal must exit before the transactional metadata helper');
  const helper=between(read('portal/lib/native_management.php'),'function mp_native_save_metadata','function mp_native_job_visibility_sql');
  assert.match(helper,/SELECT id FROM clients WHERE tenant_id=\? AND id=\? FOR UPDATE[\s\S]*?\$owner->execute\(\[\$tenantId, \$clientId\]\)[\s\S]*?if \(!\$owner->fetchColumn\(\)\) throw[\s\S]*?UPDATE agents SET display_name=\?, client_id=\? WHERE id=\? AND tenant_id=\?[\s\S]*?->execute\(\[\$name, \$clientId, \$agentId, \$tenantId\]\)/,
    'the helper must repeat client ownership under locks before the tenant-bound write');
  assert.match(block, /if \(!\$co->fetch\(\)\)[\s\S]*?Unknown client/);
  assert.match(DB, /old tenant-predicated write still creates split lineage/);
  assert.match(DB, /guarded foreign reassignment leaves client lineage intact/);
  assert.match(DB, /owned same-client edit still succeeds/);
});

test('R2-F7: both key-list pages keep orphan secrets house-only with a positive control', () => {
  const houseOnly = /WHERE \(c\.tenant_id = \? OR \(k\.client_id IS NULL AND \? = \?\)\)[\s\S]*?\[tenant_require\(\), tenant_require\(\), MP_SINGLE_TENANT_ID\]/;
  assert.match(ENROLL_KEYS, houseOnly);
  assert.match(DEPLOY_PAGE, houseOnly);
  assert.match(ENROLL_KEYS, /UPDATE enrollment_keys k LEFT JOIN clients c ON c\.id = k\.client_id SET k\.is_active = 0 WHERE k\.id = \? AND \(c\.tenant_id = \? OR k\.client_id IS NULL\)'\)\s*->execute\(\[\$kid, tenant_require\(\)\]\);/,
    'the containment path must keep its exact orphan-capable deactivation bind');
  assert.match(DB, /non-house tenant sees its OWN key only — never the orphan secret/);
  assert.match(DB, /HOUSE tenant still sees the orphan secret for containment/);
  assert.match(DB, /HOUSE tenant can deactivate the orphan for containment/);
  assert.match(DB, /pre-fix disjunct showed a non-house tenant the orphan key/);
  assert.match(CURRENT_DRILL, /house tenant can still see the orphan for containment/);
  assert.match(CURRENT_DRILL, /house tenant can deactivate the orphan \(containment intact\)/);
});

test('the living runner stays loopback-only and preserves all nine non-vacuous controls', () => {
  assert.ok(CURRENT_DRILL.includes('^http://(127\\.0\\.0\\.1|localhost):([1-9][0-9]{0,4})$'),
    'the base URL must be a fully anchored loopback authority without userinfo, path, or query');
  assert.ok(CURRENT_DRILL.includes('10#$B_PORT > 65535'), 'the loopback port must also be range checked');
  assert.doesNotMatch(CURRENT_DRILL, /http:\/\/127\.0\.0\.1:\*\|http:\/\/localhost:\*/,
    'the old prefix-only URL check admits a remote host through URL userinfo');
  assert.ok(CURRENT_DRILL.indexOf('need_count "alert lineage"')
      < CURRENT_DRILL.indexOf('bash "$HERE/PHASE_7_TSR_DRILL_PROBES_ROUND1.sh"'),
    'round-1 probes must run only after their foreign and owned fixtures are proven present');
  const round1 = CURRENT_DRILL.indexOf('bash "$HERE/PHASE_7_TSR_DRILL_PROBES_ROUND1.sh"');
  assert.ok(CURRENT_DRILL.indexOf('"$loginCode" == "302"') < round1
      && CURRENT_DRILL.indexOf('${#CSRF} -eq 64') < round1
      && CURRENT_DRILL.indexOf('portalSeed=$(curl -fsS -b "$C" "$B/automation.php")') < round1
      && CURRENT_DRILL.indexOf("'T2-Client' 'T2-Site' 'T2-Group' 'T2 Desktop One'") < round1
      && CURRENT_DRILL.indexOf("'T1-Client' 'T1-Site' 'T1-Group' 'T1 Desktop One'") < round1,
    'the authenticated loopback portal must match the disposable seed before round-1 mutates it');
  assert.ok(CURRENT_DRILL.includes('"$before" == "1" && "$after" == "1"'),
    'F2 must require the foreign group to exist before and after the refusal');
  assert.match(CURRENT_DRILL, /for spec in "client:21" "site:2" "group:2" "device:201"/,
    'F3 must exercise a real same-tenant control for every scope type');
  assert.match(CURRENT_DRILL, /INSERT INTO enrollment_keys \(id, client_id, label, key_value, is_active, bundle_rustdesk\) VALUES \(99, NULL, 'orphan-drill-current'/);
  assert.match(CURRENT_DRILL, /trap cleanup_current_fixtures EXIT/);
  for (const id of ['F1', 'F2', 'F3', 'F4', 'F5', 'F6', 'F7']) {
    assert.equal((CURRENT_DRILL.match(new RegExp(`T-SR-R2-${id}:`, 'g')) || []).length, 1,
      `the living runner must retain exactly one correctly numbered ${id} section`);
  }
});

test('the activation preflight is CLI-only, bounded, and read-only', () => {
  assert.match(PREFLIGHT_CLI, /PHP_SAPI !== 'cli'/);
  assert.match(PREFLIGHT_CLI, /--stage=house-only/);
  assert.match(PREFLIGHT_CLI, /preflight_unavailable/);
  const cliCode = withoutComments(PREFLIGHT_CLI);
  const outputOps = [...cliCode.matchAll(/\b(echo|print|printf|fprintf|fwrite|var_dump|print_r)\b/g)]
    .map((m) => m[1]);
  assert.deepStrictEqual(outputOps, ['fwrite', 'echo'],
    'the CLI may emit only its fixed usage line and bounded JSON receipt');
  assert.match(cliCode, /fwrite\(STDERR, "usage: php cron\/tenancy_pool_preflight\.php --stage=house-only --expect-mode=single\|pool \| --stage=rollback-eligibility\\n"\);/);
  assert.match(cliCode, /echo json_encode\(\$receipt, JSON_UNESCAPED_SLASHES\) \. PHP_EOL;/);
  assert.doesNotMatch(cliCode, /\$e\s*->|getMessage\(|errorInfo|key_value/,
    'no exception, driver, or secret-bearing value may enter either permitted output sink');
  const code = withoutComments(PREFLIGHT_LIB + '\n' + PREFLIGHT_CLI);
  assert.doesNotMatch(code, /\b(?:INSERT|UPDATE|DELETE|ALTER|CREATE|DROP|REPLACE|TRUNCATE)\b/i,
    'preflight code must contain SELECT-only database access');
  const globalAudit = withoutComments(between(
    TENANCY, 'function mp_tenant_preflight_global_counts(', 'function mp_tenant_registry_exists('
  ));
  assert.doesNotMatch(globalAudit, /\b(?:INSERT|UPDATE|DELETE|ALTER|CREATE|DROP|REPLACE|TRUNCATE)\b/i,
    'the seam-owned cross-tenant activation audit must also remain SELECT-only');
  assert.match(globalAudit, /LEFT JOIN clients c ON c\.id = a\.client_id/);
  assert.match(globalAudit, /FROM enrollment_keys k/);
  assert.doesNotMatch(code, /\$_(?:GET|POST|REQUEST|COOKIE|FILES)/,
    'no web/request input may reach the owner-run preflight');
  assert.match(DB, /mp_pool_preflight_snapshot\(\$pdo\)/,
    'the MySQL suite must execute the real preflight SELECTs, not only copied decision data');
  assert.match(DB, /mp_pool_house_snapshot\(\$pdo\)/,
    'the MySQL suite must execute the mode-independent rollback snapshot');
  assert.match(DB, /mode-independent house proof is safe GO and closes its transaction/);
  assert.match(DB, /house-stamped device with non-house reclaim history is NO-GO/,
    'rollback eligibility must execute the irreversible device-provenance refusal');
  assert.match(PREFLIGHT_LIB, /SELECT COUNT\(\*\) FROM audit_log WHERE action = 'tenant_create'/,
    'rollback eligibility must read the append-only tenant-admission marker');
  assert.match(PREFLIGHT_LIB, /'no_prior_tenant_admission'\s*=>\s*\(\$snapshot\['tenant_admission_events'\]/,
    'the durable marker count must feed the fail-closed decision check');
  assert.match(DB, /historical tenant admission remains NO-GO after current rows are house-only/,
    'the MySQL suite must execute the irreversible tenant-admission refusal');
  assert.match(DB, /\$admissionSnapshot\['tenant_admission_events'\]\s*===\s*1/);
  assert.match(DB, /=== \['no_prior_tenant_admission'\]/);
  assert.match(DB, /empty house-only schema is GO before activation/);
  assert.match(DB, /populated two-tenant schema is NO-GO for the house-only stage/);
});
