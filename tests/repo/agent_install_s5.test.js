'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '../..');
const read = rel => fs.readFileSync(path.join(root, rel), 'utf8');
const exchange = 'portal/public/api/enroll_exchange.php';
const phpCode = file => read(file).replace(/\/\*[\s\S]*?\*\/|^\s*\/\/.*$/gm, '');

test('S5 core publication is checked before loading the package library on either page', () => {
  for (const page of ['portal/public/download.php', 'portal/public/deploy.php']) {
    const code = phpCode(page);
    const configured = code.indexOf("array_key_exists('core_catalog_sha256',");
    const include = code.indexOf('/windows_package.php');
    assert.ok(configured >= 0 && include > configured && code.indexOf('mp_wp2_load(') > include, page);
  }
  const delivery = phpCode('portal/lib/installer_delivery.php');
  for (const name of ['subkey', 'form_id', 'make', 'verify', 'filename', 'from_authorization', 'redact', 'attempt'])
    assert.match(delivery, new RegExp('function mp_et_' + name + '\\('));
  assert.doesNotMatch(delivery, /tenant_resolve_by\(|function mp_et_exchange_input\(/);
  assert.match(phpCode('portal/lib/enroll_exchange.php'), /tenant_resolve_by\('enrollment_key_id'/);
});

test('S5 row 24: authorization and six download slots precede core catalog and file I/O', () => {
  const code = phpCode('portal/public/download.php');
  const steps = ['id_verify_share_token(', 'id_row_is_valid(', 'mp_cp_enrollment_guard(', 'mp_agent_module_slot(',
    "header('Retry-After: 120')", 'register_shutdown_function($release)', '/windows_package.php',
    'mp_wp2_load(', 'mp_wp2_open_core(', "['handle']", 'fpassthru($handle)'];
  let previous = -1;
  for (const step of steps) {
    const position = code.indexOf(step, previous + 1);
    assert.ok(position > previous, step);
    previous = position;
  }
  assert.match(code, /mp_agent_module_slot\([^;]*,\s*6\)/);
  assert.match(code, /http_response_code\(429\)/);
  assert.match(code, /fclose\(\$handle\)/);
  assert.match(code, /fclose\(\$slot\[1\]\)/);
});

test('S5 row 13: the exchange has only fixed refusal output and never emits a key or input', () => {
  const code = phpCode(exchange);
  assert.doesNotMatch(code, /\b(?:echo|print|printf|print_r|var_dump|json_out|error_log|audit)\b/i);
  for (const [,args] of code.matchAll(/\bjson_err\s*\(([^;]*)\);/g)) {
    assert.match(args, /^(?:'(?:Invalid enrollment (?:key|token)|Enrollment unavailable|POST required)'(?:,\s*\d+)?|\$input\['error'\],\s*\$input\['status'\])$/);
  }
  assert.match(code, /mp_et_exchange_input\(/);
  assert.doesNotMatch(code, /\$_(?:GET|POST|REQUEST|COOKIE)|->(?:prepare|query|exec)\(|mp_cp_enrollment_guard\(/);
});

test('S5 row 16: direct MSI credentials only enter through the POST body or stage Authorization header', () => {
  for (const rel of [exchange, 'portal/public/installer_stage.php', 'portal/lib/installer_delivery.php', 'portal/lib/enroll_exchange.php']) {
    const code = phpCode(rel);
    assert.doesNotMatch(code, /\$_(?:GET|REQUEST|COOKIE)|QUERY_STRING|REQUEST_URI|http_build_query\s*\(|(?:raw)?urlencode\s*\(|Location\s*:/i, rel);
    assert.doesNotMatch(code, /[?&](?:enroll_?token|token|k)=/i, rel);
  }
  for (const rel of ['portal/public/download.php', 'portal/public/deploy.php']) {
    const code = phpCode(rel);
    // The share-link variable is an existing, different credential. Follow S5's minted value and filename.
    const sensitive = new Set(['\\$enroll_?token\\b', 'mp_et_(?:make|filename)\\s*\\(']);
    for (const assignment of code.matchAll(/(\$\w+)\s*=(?![=>])\s*([^;]+);/g)) {
      if (new RegExp([...sensitive].join('|'), 'i').test(assignment[2])) sensitive.add('\\' + assignment[1] + '\\b');
    }
    const token = '(?:' + [...sensitive].join('|') + ')';
    // Inspect each attribute up to its closing quote. Adjacent escaped button text is a separate output.
    const attributes = /\b(?:href|src|action|data-[\w-]+)\s*=\s*(["'])((?:<\?[\s\S]*?\?>|(?!\1)[\s\S])*?)\1/gi;
    for (const [, , value] of code.matchAll(attributes)) assert.doesNotMatch(value, new RegExp(token, 'i'), rel);
    const sink = '(?:[?&][\\w-]+=|(?:href|src|action|data-[\\w-]+|location|\\$\\w*url)\\s*\\.?=|(?:http_build_query|(?:raw)?urlencode)\\s*\\(|Location:)';
    assert.doesNotMatch(code, new RegExp(sink + '[^;\\n]*?' + token, 'i'), rel);
  }
  assert.match(phpCode(exchange), /php:\/\/input[^;]*4097/);
  assert.match(phpCode('portal/public/installer_stage.php'), /mp_et_from_authorization\(\$_SERVER\)/);
  for (const rel of ['agent/EightWestAgent/Worker.cs', 'agent/EightWestAgent/ApiClient.cs']) {
    assert.doesNotMatch(read(rel), /(?:enroll_exchange|installer_stage)\.php[?#]/i, rel);
  }
});

test('S5 row 21: only the exchange endpoint defines the enrollment input constant', () => {
  const definitions = [];
  const files = execFileSync('git', ['ls-files', '-co', '--exclude-standard', '-z', '--', '*.php'], { cwd: root, encoding: 'utf8' });
  for (const rel of files.split('\0').filter(Boolean)) {
    if (rel === 'portal/config/config.php' || !fs.existsSync(path.join(root, rel))) continue;
    const matches = phpCode(rel).match(/\b(?:define\s*\(\s*['"]MP_ENROLL_EXCHANGE_INPUT['"]|const\s+MP_ENROLL_EXCHANGE_INPUT\b)/gi) || [];
    definitions.push(...matches.map(() => rel));
  }
  assert.deepEqual(definitions, [exchange]);
  // The public adapter may delegate only once the canonical endpoint consumes the closed input.
  if (!/\$in\s*=\s*defined\('MP_ENROLL_EXCHANGE_INPUT'\)\s*\?\s*MP_ENROLL_EXCHANGE_INPUT\s*:\s*read_json_body\(\)/.test(phpCode('portal/public/api/enroll.php'))) {
    const adapter = phpCode(exchange);
    assert.doesNotMatch(adapter, /\b(?:require|include)(?:_once)?\b[^;]*['"][^'"]*\/enroll\.php['"]/i);
    assert.match(adapter, /json_err\('Invalid enrollment key',\s*400\);\s*$/);
  }
});
