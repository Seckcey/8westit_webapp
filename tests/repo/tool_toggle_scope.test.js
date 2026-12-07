'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { REPO_ROOT } = require('./_helpers');

test('the toggle checks catalogue ownership before writing the switch', () => {
  const source = fs.readFileSync(path.join(REPO_ROOT, 'portal/public/tools_action.php'), 'utf8');
  const branch = source.split("if ($action === 'toggle') {")[1];
  assert.ok(branch, 'missing toggle branch');
  const decision = branch.indexOf('tool_toggle_allowed(');
  const write = branch.indexOf('tool_set_enabled(');
  assert.ok(decision >= 0 && write > decision, 'check the catalogue row before updating it');
});
