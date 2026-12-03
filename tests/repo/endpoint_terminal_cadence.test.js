'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

const read = (file) => fs.readFileSync(path.join(REPO_ROOT, file), 'utf8');

test('SYSTEM presence covers three idle intervals and five seconds of request latency', () => {
  const agent = read('agent/EightWestAgent/EndpointTerminalCadence.cs');
  const portal = read('portal/lib/endpoint_terminal.php');
  const idle = agent.match(/\bconst\s+int\s+IdleMilliseconds\s*=\s*(\d+)\s*;/);
  const window = portal.match(/\bconst\s+ENDPOINT_TERMINAL_SYSTEM_PRESENCE_SECONDS\s*=\s*(\d+)\s*;/);
  assert.ok(idle && window, 'both production timing constants must be readable');
  assert.ok(3 * Number(idle[1]) + 5000 <= Number(window[1]) * 1000,
    `idle interval ${idle[1]} ms is too long for a ${window[1]} s presence window`);
});

test('terminal presence readers take their SQL window from the shared rule', () => {
  for (const name of ['endpoint_terminal', 'endpoint_terminal_alert', 'endpoint_terminal_service']) {
    const statements = read(`portal/lib/${name}.php`).split(';')
      .filter(sql => /\b(?:FROM|JOIN)\s+`?endpoint_shell_presence\b/i.test(sql));
    assert.ok(statements.length, `expected a presence reader in ${name}.php`);
    for (const sql of statements) {
      assert.doesNotMatch(sql, /\bINTERVAL\s+['"]?\d+['"]?\s+SECOND\b/i,
        `presence query in ${name}.php has a literal interval`);
    }
  }
});
