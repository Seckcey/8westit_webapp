const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const lib = path.join(__dirname, '../../portal/lib');
const read = file => fs.readFileSync(path.join(lib, file), 'utf8');
const oldState = /['"]closed_no_action['"]/;
const newState = /['"]closed_self_recovered['"]/;

test('terminal-state lists include both no-charge dispositions', () => {
  const missing = [];
  for (const file of fs.readdirSync(lib, { recursive: true })) {
    if (!file.endsWith('.php')) continue;
    const source = read(file);
    if (!oldState.test(source)) continue;
    for (const match of source.matchAll(/\[([^\[\]]*)\]|\b(?:IN|array)\s*\(([^()]*)\)/gi)) {
      const list = match[1] ?? match[2];
      if (!oldState.test(list) || newState.test(list)) continue;
      const prefix = source.slice(0, match.index);
      const fn = [...prefix.matchAll(/\bfunction\s+(\w+)\s*\(/g)].at(-1)?.[1];
      // The read-only check receipt is action-specific. Its seen outbox and repeat counter also belong solely to that check.
      if (file === 'westy_workflow.php' && fn === 'westy_workflow_receipt_valid' &&
          /'close_no_action'\s*=>\s*$/.test(prefix) && list.trim() === "'closed_no_action'") continue;
      if ((file === 'westy_workflow.php' && fn === 'westy_workflow_seen_outbox') ||
          (file === 'westy_case_verdict.php' && fn === 'westy_case_close_no_action')) continue;
      missing.push(`${file}:${prefix.split('\n').length}`);
    }
  }
  assert.deepEqual(missing, []);
});

test('self-recovery is limited to four monitoring rules and cannot issue device work', () => {
  const source = read('westy_self_recovery.php');
  const rules = source.match(/const\s+WESTY_SELF_RECOVERY_RULES\s*=\s*\[([^\]]*)\]/)[1];
  assert.deepEqual(rules.split(',').map(v => v.trim()), ["'cpu'", "'mem'", "'baseline:cpu'", "'baseline:mem'"]);
  assert.doesNotMatch(source, /INSERT\s+(?:IGNORE\s+)?INTO\s+`?jobs\b|westy_diag_probe_add|is_enabled|innerHTML/i);
});

test('workflow transport posts only to the fixed Safeharbor receiver', () => {
  const send = read('westy_workflow.php').match(/function westy_workflow_send\(string \$body\): array\s*\{([\s\S]*?)\n\}/)[1];
  assert.deepEqual([...send.matchAll(/curl_init\(([^)]*)\)/g)].map(m => m[1]), ["'https://safeharbor.8westit.com/api/svc/westy_workflow.php'"]);
  assert.doesNotMatch(send, /CURLOPT_URL\b/);
  assert.match(send, /CURLOPT_POST\s*=>\s*true/);
  assert.match(send, /CURLOPT_FOLLOWLOCATION\s*=>\s*false/);
});

test('isolated workflow and diagnostic fixtures stage self-recovery alongside their production copies', () => {
  const fixtures = path.join(lib, '../tests');
  const checked = [];
  for (const name of fs.readdirSync(fixtures).filter(name => name !== 'config.php' && /\.(php|mjs)$/.test(name))) {
    const source = fs.readFileSync(path.join(fixtures, name), 'utf8');
    const copies = new Set();
    const addList = list => {
      for (const file of list.matchAll(/['"](\w+)(?:\.php)?['"]/g)) copies.add(file[1]);
    };
    for (const file of source.matchAll(/\bcopy\(\s*__DIR__\s*\.\s*['"]\/\.\.\/lib\/(\w+)\.php['"]/g)) copies.add(file[1]);
    // Read the input list of a real copy loop. Stub writers and cleanup lists do not stage a library.
    for (const loop of source.matchAll(/foreach\s*\(\s*(\[[^\]]*\]|\$\w+)\s+as\s+\$\w+\s*\)\s*(\{[^}]*\}|[^;{]+;)/g)) {
      if (!/\bcopy\(\s*__DIR__\s*\.\s*['"]\/\.\.\/lib\//.test(loop[2])) continue;
      const list = loop[1].startsWith('$')
        ? source.match(new RegExp('\\' + loop[1] + '\\s*=\\s*\\[([^;]*)\\];'))?.[1]
        : loop[1];
      if (list) addList(list);
    }
    for (const loop of source.matchAll(/for\s*\(const \w+ of \[([^\]]*)\]\)\s*\{([^}]*)\}/g)) {
      if (/readFile\(path\.join\(PORTAL,\s*'lib',/.test(loop[2])) addList(loop[1]);
    }
    if (!copies.has('westy_workflow') && !copies.has('westy_diag_driver')) continue;
    checked.push(name);
    for (const file of ['westy_self_recovery', 'terminal_grant']) assert.ok(copies.has(file), name + ' must copy ' + file);
  }
  // Exercise direct copies, named PHP lists, inline PHP lists, and the JS hub directory.
  for (const name of ['westy_case_log_fixture.php', 'westy_case_setup_test.php', 'westy_s11_test.php',
    'westy_workflow_browser_test.mjs', 'westy_workflow_driver_test.php', 'westy_workflow_queue_test.php',
    'westy_workflow_start_lock_mysql_test.php', 'westy_workflow_test.php']) assert.ok(checked.includes(name), name);
  // This is the shared MySQL bootstrap for the queue, endpoint and repair suites.
  assert.match(fs.readFileSync(path.join(fixtures, 'repair_execution_mysql_test.php'), 'utf8'),
    /glob\(__DIR__\.'\/\.\.\/lib\/\*\.php'\) as \$file\) copy\(\$file,/);
});

test('both audit actions used for self-recovery have staff-readable labels', () => {
  const labels = read('audit_trail.php');
  for (const action of ['westy_self_recovery', 'westy_session_closed']) {
    assert.match(labels, new RegExp(`'${action}'\\s*=>\\s*'[A-Z][^']+ [^']+'`));
  }
});

test('a handed-off close is bound to its own state and precedes optional take-back', () => {
  const workflow = read('westy_workflow.php');
  const payload = workflow.split('function westy_workflow_payload(')[1].split('\nfunction ')[0];
  assert.match(payload, /'needs_human'\s*=>\s*WESTY_HANDOFF_RECOVERY_METHOD/);
  const driver = read('westy_workflow_continuation.php').split('function westy_continuation_step_scoped(')[1].split('\nfunction ')[0];
  const hook = driver.indexOf('westy_handoff_recovery_step(');
  assert.ok(hook > driver.indexOf('if($candidates)return'));
  assert.ok(hook < driver.indexOf('if($allowTakeback)'));
});

test('after-handoff send and failure handlers keep the ticket with its technician', () => {
  const delivery = read('westy_workflow.php').split('function westy_workflow_deliver(')[1].split('\nfunction ')[0];
  const branches = [...delivery.matchAll(/(?:if|elseif)\s*\(\$afterHandoff\b[^\n]*\)\s*\{([\s\S]*?)\n        \}/g)];
  assert.ok(branches.length >= 2);
  for (const [, branch] of branches) assert.doesNotMatch(branch, /'escalate'|westy_self_recovery_review\(/);
  const recovery = read('westy_self_recovery.php');
  for (const name of ['can_send', 'delivery_failure', 'clear', 'settle']) {
    const body = recovery.split('function westy_handoff_recovery_' + name + '(')[1].split('\nfunction ')[0];
    assert.doesNotMatch(body, /'escalate'|westy_self_recovery_review\(/);
  }
  assert.match(read('audit_trail.php'), /'westy_handoff_recovery'\s*=>\s*'[A-Z][^']+ [^']+'/);
});
