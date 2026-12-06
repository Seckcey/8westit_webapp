'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const portal = path.resolve(__dirname, '../../portal');
for (const file of ['lib/westy_eval_export.php', 'cron/westy_eval_export.php']) {
  test(file + ' has a read-only CLI surface', () => {
    const source = fs.readFileSync(path.join(portal, file), 'utf8');
    assert.doesNotMatch(source, /\b(?:INSERT|UPDATE|DELETE|REPLACE|FOR\s+UPDATE|mp_audit_write|mp_active_tenant_write)\b|\baudit\s*\(/i);
    assert.doesNotMatch(source, /\$_(?:GET|POST)\b|\bgetenv\s*\(/);
  });
}
