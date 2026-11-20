'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');

test('each shipped catalog body has exactly one reviewed literal SHA-256', () => {
  const root = path.resolve(__dirname, '../..');
  const source = fs.readFileSync(path.join(root, 'portal/lib/script_catalog_pins.php'), 'utf8');
  const literals = /const MP_SCRIPT_CATALOG_PINS = \[([\s\S]*?)\];/.exec(source);
  assert.ok(literals, 'the reviewed pins must be a literal array');
  const actual = new Map();
  for (const line of literals[1].trim().split(/\r?\n/)) {
    const pair = /^\s*'([a-z0-9_]+)' => '([a-f0-9]{64})',\s*$/.exec(line);
    assert.ok(pair, 'every pin must be a literal key and hash');
    assert.ok(!actual.has(pair[1]), 'duplicate pin for ' + pair[1]);
    actual.set(pair[1], pair[2]);
  }
  // Only the standalone code catalog is loaded. No application configuration or database is involved.
  const program = `require 'portal/lib/script_catalog.php';
    foreach (mp_builtin_script_catalog() as $entry) {
      echo $entry['key'], ' ', hash('sha256', str_replace(["\\r\\n", "\\r"], "\\n", $entry['body'])), PHP_EOL;
    }`;
  const lines = execFileSync('php', ['-r', program], {cwd: root, encoding: 'utf8'}).trim().split(/\r?\n/);
  const expected = new Map(lines.map(line => line.split(' ')));
  assert.equal(expected.size, lines.length, 'catalog keys must be unique');
  assert.deepEqual(actual, expected);
});
