'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const portal = path.resolve(__dirname, '../../portal');
test('every synthetic evaluation record has an object-shaped prestate', () => {
  const sample = JSON.parse(fs.readFileSync(path.join(portal, 'tests/fixtures/westy_eval_sample.json'), 'utf8'));
  for (const {record} of sample.cases) {
    assert.ok(record.prestate !== null && typeof record.prestate === 'object' && !Array.isArray(record.prestate), record.case);
  }
  assert.ok(sample.cases.some(({record}) => Object.keys(record.prestate).length === 0));
});

for (const file of ['lib/westy_eval_export.php', 'cron/westy_eval_export.php']) {
  test(file + ' has a read-only CLI surface', () => {
    const source = fs.readFileSync(path.join(portal, file), 'utf8');
    assert.doesNotMatch(source, /\b(?:INSERT|UPDATE|DELETE|REPLACE|FOR\s+UPDATE|mp_audit_write|mp_active_tenant_write)\b|\baudit\s*\(/i);
    assert.doesNotMatch(source, /\$_(?:GET|POST)\b|\bgetenv\s*\(/);
  });
}
