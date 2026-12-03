'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const crypto = require('node:crypto');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const lib = 'portal/lib/enroll_credential.php';
const report = 'portal/cron/enroll_credential_report.php';
const enroll = 'portal/public/api/enroll.php';
const heartbeat = 'portal/public/api/heartbeat.php';
const exchange = 'portal/public/api/enroll_exchange.php';
const funnel = 'portal/lib/installer_funnel.php';
const read = file => fs.readFileSync(path.join(REPO_ROOT, file), 'utf8').replace(/\r\n/g, '\n');
const code = file => read(file).replace(/\/\*[\s\S]*?\*\/|^\s*\/\/[^\n]*/gm, '');
const columns = [
  'enroll_key_id INT UNSIGNED NULL',
  'enroll_cred_kind VARCHAR(8) CHARACTER SET ascii NULL',
  'enroll_cred_fp CHAR(32) CHARACTER SET ascii NULL',
  'enroll_cred_auth_hash CHAR(64) CHARACTER SET ascii NULL',
  'enroll_cred_at DATETIME NULL',
  'enroll_cred_offered_at DATETIME NULL',
];
function productionPhp() {
  return ['portal/lib', 'portal/public', 'portal/cron'].flatMap(dir =>
    fs.readdirSync(path.join(REPO_ROOT, dir), { recursive: true })
      .filter(file => file.endsWith('.php')).map(file => dir + '/' + file.replaceAll('\\', '/')));
}
function section(source, start, end) {
  const from = source.indexOf(start);
  const to = source.indexOf(end, from + start.length);
  assert.ok(from >= 0 && to > from, start);
  return source.slice(from, to);
}

test('S5b row 16 the MSI differs from e359ee6c only in its version and has only the two S5 intake rows', () => {
  const wxs = read('agent/installer/Product.wxs');
  const version = '<?define AgentVersion = "1.29.1.0" ?>';
  assert.ok(wxs.includes(version));
  const baseline = wxs.replace(version, '<?define AgentVersion = "1.29.0.0" ?>');
  assert.equal(crypto.createHash('sha256').update(baseline).digest('hex'),
    '8ad133a8e489af2cb5ec5d8026eb2c0cbcb33beba86c6c84ea6797e9301f1141');
  assert.deepEqual([...wxs.matchAll(/<RegistryValue\b[^>]*\bName="(EnrollToken|InstallSource)"[^>]*\bValue="([^"]+)"/g)]
    .map(m => m.slice(1)), [['EnrollToken', '[ENROLLTOKEN]'], ['InstallSource', '[OriginalDatabase]']]);
  assert.doesNotMatch(wxs, /(?:Name|Id)="[^"]*(?:Previous|Pending)/i);
  assert.match(read('agent/EightWestAgent/EightWestAgent.csproj'), /<Version>1\.29\.1<\/Version>/);
});

test('S5b row 16 credential and funnel writes use only the four existing registry values', () => {
  const names = new Set();
  for (const name of ['InstallIntake', 'EnrollCredential', 'EnrollKeyGuard', 'InstallFunnel']) {
    let source = code('agent/EightWestAgent/' + name + '.cs');
    if (name === 'InstallIntake') {
      const adapter = /public void Write\(string name, object value\)\s*=>\s*key\.SetValue\(name, value, value is int \? RegistryValueKind\.DWord : RegistryValueKind\.String\);/;
      assert.match(source, adapter);
      source = source.replace(adapter, '');
    }
    for (const match of source.matchAll(/\.(?:Write|SetValue)\(\s*([^,]+),/g)) {
      let arg = match[1];
      if (arg === 'EnrollKeyGuard.ValueName' || (name === 'EnrollKeyGuard' && arg === 'ValueName')) arg = '"EnrollKey"';
      assert.match(arg, /^"(?:EnrollKey|InstallReported|InstallSource|EnrollToken)"$/, name);
      names.add(arg);
    }
  }
  assert.equal(names.size, 4);
});

test('S5b row 14 only the main heartbeat uses enroll_refresh and the credential helper cannot log', () => {
  const worker = read('agent/EightWestAgent/Worker.cs');
  const beat = section(worker, 'private int Heartbeat()', '\n        private ');
  assert.match(beat, /"enroll_refresh"/);
  assert.doesNotMatch(worker.replace(beat, ''), /enroll_refresh/);
  assert.doesNotMatch(read('agent/EightWestAgent/EnrollCredential.cs'), /\b(?:Log|RuntimeDiagnostics)\./);
});

test('S5b row 17 older agents still exercise the field-free heartbeat and Windows predecessor and updater paths', () => {
  const legacy = read('portal/tests/enroll_credential_http_cases.php');
  assert.match(legacy, /foreach \(\['1\.24\.0', '1\.28\.0', '1\.29\.0'\]/);
  assert.match(legacy, /!array_key_exists\('enroll_refresh', json_decode\(\$baseline\[1\]/);
  const windows = read('.github/workflows/windows-agent.yml');
  assert.match(windows, /name: Signed 1\.28\.0 to core/);
  assert.match(windows, /Invoke-UpdaterProductTest\.ps1/);
  assert.match(read('agent/installer/tests/Invoke-CoreUpgradeScenario.ps1'), /Compare-CoreMsi\.ps1/);
});

test('S5b 12.5 migration and agents schema agree on all six nullable columns and manual down', () => {
  assert.equal(columns.length, 6);
  const migration = read('portal/db/migrations/2026-12-03_agent_enroll_credential.sql');
  const up = migration.replace(/--[^\n]*/g, '').trim().replace(/\s+/g, ' ');
  assert.equal(up, 'ALTER TABLE agents ' + columns.map(col => 'ADD COLUMN ' + col).join(', ') + ';');
  const down = migration.split('-- down')[1].split('\n').slice(1).join(' ').replace(/--/g, '').trim().replace(/\s+/g, ' ');
  assert.equal(down, 'ALTER TABLE agents ' + columns.map(col => 'DROP COLUMN ' + col.split(' ')[0]).join(', ') + ';');
  const agents = section(read('portal/db/schema.sql'), 'CREATE TABLE IF NOT EXISTS agents (', ') ENGINE=');
  const declarations = [...agents.matchAll(/^\s*(enroll_(?:key|cred)_\w+\s+[^,\n]+),/gm)].map(m => m[1].replace(/\s+/g, ' '));
  assert.deepEqual(declarations, columns);
});

test('S5b row 6 sends the offer only in authenticated heartbeat JSON and audits only the integer link id', () => {
  const helper = code(lib);
  const beat = code(heartbeat);
  const block = section(beat, "if (array_key_exists('enroll_refresh', $in))", '$upd = agent_update_resolve_current(');
  assert.ok(beat.indexOf("!== 'POST'") >= 0 && beat.indexOf("!== 'POST'") < beat.indexOf('$agent = require_agent()'));
  assert.ok(beat.indexOf('$agent = require_agent()') >= 0 && beat.indexOf('$agent = require_agent()') < beat.indexOf(block));
  assert.match(block, /try\s*\{[\s\S]*mp_ec_offer\([\s\S]*\$resp\['enroll_refresh'\]\s*=\s*\['token'\s*=>\s*\$\w+\['token'\]\];[\s\S]*catch\s*\(Throwable\)/);
  assert.match(helper, /\$keyId\s*=\s*\(int\)\s*\(\$agent\['enroll_key_id'\]\s*\?\?\s*0\)/);
  assert.match(helper, /mp_audit_write\(\$pdo,\s*\$tenantId,\s*null,\s*\$agentId,\s*'enroll_credential_offered',\s*'key='\s*\.\s*\$keyId,\s*null,\s*true\)/);
  assert.equal((helper.match(/\bmp_audit_write\s*\(/g) || []).length, 1);
  const recordBlock = section(code(enroll), "require_once __DIR__ . '/../../lib/enroll_credential.php'", '$rd = cfg(');
  const sendHeaders = 'foreach (id_no_store_headers() as $header) header($header);';
  for (const body of [helper, block.replace(sendHeaders, ''), recordBlock]) {
    assert.doesNotMatch(body, /\b(?:header|setcookie|error_log|syslog|audit|printf?|var_dump|file_put_contents|http_build_query|(?:raw)?urlencode)\s*\(|\becho\b|\$_(?:GET|REQUEST|COOKIE)|https?:\/\/|[?&]\w+=/i);
  }
  assert.doesNotMatch(helper, /hash_hmac|mp_et_subkey|\$_(?:POST|SERVER)|php:\/\/input/);
});

test('S5b 12.4 only a heartbeat carrying a code sends the no-store headers', () => {
  const beat = code(heartbeat);
  const block = section(beat, "if (array_key_exists('enroll_refresh', $in))", '$upd = agent_update_resolve_current(');
  assert.match(block, /if \(\$offer\['token'\] !== null\) \{\s*foreach \(id_no_store_headers\(\) as \$header\) header\(\$header\);\s*\$resp\['enroll_refresh'\] = \['token' => \$offer\['token'\]\];\s*\}/);
  assert.equal((block.match(/\bheader\s*\(/gi) || []).length, 1);
  assert.equal((block.match(/\bid_no_store_headers\s*\(/gi) || []).length, 1);
  const headers = section(code('portal/lib/installer_delivery.php'), 'function id_no_store_headers()', 'function id_portal_url_is_cmd_safe(');
  assert.match(headers, /'Cache-Control: no-store, private'/);
  assert.match(headers, /'Pragma: no-cache'/);
  const bootstrap = code('portal/lib/bootstrap.php');
  const security = section(bootstrap, 'function security_headers()', 'function mp_audit_has_tenant_column(');
  const json = section(bootstrap, 'function json_out(', 'function json_err(');
  for (const rest of [beat.replace(block, ''), security, json]) {
    assert.doesNotMatch(rest, /\bid_no_store_headers\s*\(|\bheader_remove\s*\(|\b(?:Cache-Control|Pragma):/i);
  }
});

test('S5b row 8 keeps the record after commit and restricts every production caller', () => {
  const allowed = new Map([[enroll, ['record', 'fingerprint']], [heartbeat, ['offer']], [report, ['cutoff', 'fingerprint']]]);
  const seen = new Set();
  for (const file of productionPhp()) {
    if (file === lib) continue;
    const names = [...code(file).matchAll(/\bmp_ec_(\w+)\s*\(/g)].map(m => m[1]);
    if (!names.length) continue;
    assert.ok(allowed.has(file), file);
    assert.deepEqual([...new Set(names)].sort(), [...allowed.get(file)].sort(), file);
    seen.add(file);
  }
  assert.deepEqual([...seen].sort(), [...allowed.keys()].sort());
  const handler = code(enroll);
  assert.ok(handler.indexOf('$pdo->commit()') >= 0 && handler.indexOf('mp_ec_record(') > handler.indexOf('$pdo->commit()'));
  assert.equal((handler.match(/\bmp_ec_record\(/g) || []).length, 1);
  const source = code(lib);
  assert.deepEqual([...source.matchAll(/^function mp_ec_(\w+)\(/gm)].map(m => m[1]).sort(),
    ['cutoff', 'fingerprint', 'link_ok', 'offer', 'record', 'state']);
  assert.doesNotMatch(source, /\b(?:INSERT|DELETE)\b|enroll\.php|mp_et_verify\(/i);
  for (const update of source.matchAll(/\bUPDATE\s+agents\s+SET\b([\s\S]*?)\bWHERE\b/gi)) {
    assert.doesNotMatch(update[1], /\b(?:client_id|tenant_id|auth_token_hash)\s*=/i);
  }
});

test('S5b row 10 gives only enroll.php the exchange rotation decision', () => {
  assert.doesNotMatch(read(exchange), /\$rotation\b/);
  assert.match(code(exchange), /mp_et_attempt\([^;]*trim\(\(string\)\(\$input\['agent_uid'\]\s*\?\?\s*''\)\)\)/);
  const writes = [];
  for (const file of productionPhp()) {
    const source = code(file).replace(/function\s+mp_if_exchange_rotation\s*\([^)]*\)/g, '');
    for (const call of source.matchAll(/\bmp_if_exchange_rotation\s*\(\s*(?!\s*\))([^)]*)\)/g)) writes.push([file, call[1]]);
  }
  assert.deepEqual(writes, [[enroll, '$rotation !== null']]);
  assert.match(code(enroll), /if \(defined\('MP_ENROLL_EXCHANGE_INPUT'\)\) mp_if_exchange_rotation\(\$rotation !== null\);/);
  assert.match(code(funnel), /if \(mp_if_exchange_rotation\(\) === true\) return;/);
  assert.match(code(funnel), /function mp_if_exchange_after_response\(array \$matchedRow, \?string \$dl\): void/);
});

test('S5b report is CLI only and contains no write statement or offer call', () => {
  const source = read(report);
  assert.match(source, /PHP_SAPI !== 'cli'\) \{ http_response_code\(404\); exit; \}/);
  assert.doesNotMatch(source, /\b(?:INSERT|UPDATE|DELETE)\b|\bmp_(?:audit_write|ec_record|ec_offer)\s*\(/i);
});

test('S5b 12.5 claim statement and locked computer read carry the sign-in binding', () => {
  const source = code(lib);
  const recordFn = section(source, 'function mp_ec_record(', 'function mp_ec_state(');
  assert.match(recordFn, /UPDATE\s+agents\s+SET\s+enroll_key_id\s*=\s*\?,\s*enroll_cred_kind\s*=\s*\?,\s*enroll_cred_fp\s*=\s*\?,\s*enroll_cred_auth_hash\s*=\s*\?,\s*enroll_cred_at\s*=\s*UTC_TIMESTAMP\(\),\s*enroll_cred_offered_at\s*=\s*NULL\s+WHERE\s+id\s*=\s*\?\s+AND\s+tenant_id\s*=\s*\?\s+AND\s+auth_token_hash\s*=\s*\?/);
  assert.match(recordFn, /\$stmt->execute\(\[\$keyId,\s*\$kind,\s*\$fp,\s*\$tokenHash,\s*\$agentId,\s*tenant_require\(\),\s*\$tokenHash\]\)/);
  const offerFn = source.slice(source.indexOf('function mp_ec_offer('));
  assert.match(offerFn, /SELECT\s+id,\s*tenant_id,\s*client_id,\s*auth_token_hash,\s*enroll_key_id,\s*enroll_cred_kind,\s*enroll_cred_fp,\s*enroll_cred_auth_hash,\s*enroll_cred_at\s+FROM\s+agents\s+WHERE\s+id\s*=\s*\?\s+AND\s+tenant_id\s*=\s*\?\s+AND\s+is_archived\s*=\s*0\s+AND\s+auth_token_hash\s*=\s*\?\s+FOR\s+UPDATE/);
  assert.match(offerFn, /UPDATE\s+agents\s+SET\s+enroll_cred_offered_at\s*=\s*UTC_TIMESTAMP\(\)\s+WHERE\s+id\s*=\s*\?\s+AND\s+tenant_id\s*=\s*\?\s+AND\s+is_archived\s*=\s*0\s+AND\s+auth_token_hash\s*=\s*\?\s+AND\s+client_id\s*=\s*\?\s+AND\s+enroll_key_id\s*=\s*\?\s+AND\s+enroll_cred_kind\s*=\s*'token'\s+AND\s+enroll_cred_fp\s*=\s*\?\s+AND\s+enroll_cred_auth_hash\s*=\s*\?\s+AND\s+enroll_cred_at\s*<\s*\?/);
  assert.match(offerFn, /\$claim->execute\(\[\$agentId,\s*\$tenantId,\s*\$tokenHash,\s*\$link\['client_id'\],\s*\$keyId,\s*\$locked\['enroll_cred_fp'\],\s*\$tokenHash,\s*\$cutoff\]\)/);
  for (const update of offerFn.matchAll(/\bUPDATE\s+agents\s+SET\b([\s\S]*?)\bWHERE\b/gi)) {
    assert.doesNotMatch(update[1], /\benroll_cred_auth_hash\s*=/i);
  }
});

test('S5b 12.5 report and offer never print or return either sign-in hash', () => {
  const offerFn = code(lib).slice(code(lib).indexOf('function mp_ec_offer('));
  for (const ret of offerFn.matchAll(/\breturn\b([^;]*);/g)) {
    assert.doesNotMatch(ret[1], /auth_token_hash|enroll_cred_auth_hash|\$tokenHash|\$bound|\$auth\b|\$locked|\$agent/);
  }
  const beatBlock = section(code(heartbeat), "if (array_key_exists('enroll_refresh', $in))", '$upd = agent_update_resolve_current(');
  assert.doesNotMatch(beatBlock, /auth_token_hash|enroll_cred_auth_hash|enroll_cred_fp/);
  const reportCode = code(report);
  const stateFn = section(reportCode, 'function credential_report_state(', 'function credential_report_text(');
  for (const ret of stateFn.matchAll(/\breturn\b([^;]*);/g)) {
    assert.doesNotMatch(ret[1], /auth_token_hash|enroll_cred_auth_hash|enroll_cred_fp|\$bound|\$auth\b|\$token\b/);
  }
  const reportBody = reportCode.slice(reportCode.indexOf('function credential_report_text('));
  const strippedSelect = reportBody
    .replace(/COLUMN_NAME\s+IN\s*\(\s*'enroll_cred_kind',\s*'enroll_cred_auth_hash'\s*\)/, '')
    .replace(/,\s*auth_token_hash,\s*enroll_key_id,\s*enroll_cred_kind,\s*enroll_cred_fp,\s*enroll_cred_auth_hash,\s*enroll_cred_at/, '');
  assert.doesNotMatch(strippedSelect, /auth_token_hash|enroll_cred_auth_hash|enroll_cred_fp/);
  for (const call of reportBody.matchAll(/\bcredential_report_line\s*\(([\s\S]*?)\);/g)) {
    assert.doesNotMatch(call[1], /auth_token_hash|enroll_cred_auth_hash|enroll_cred_fp|\$row\s*(?:,|\]|\))|\$link\s*(?:,|\]|\))/);
  }
});
