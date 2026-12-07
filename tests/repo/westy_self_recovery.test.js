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
