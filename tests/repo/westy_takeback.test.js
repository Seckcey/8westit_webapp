'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const root = path.resolve(__dirname, '../../portal');
const takeback = fs.readFileSync(path.join(root, 'lib/westy_takeback.php'), 'utf8');
const continuation = fs.readFileSync(path.join(root, 'lib/westy_workflow_continuation.php'), 'utf8');
const phpSources = [];
for (const dir of ['lib', 'cron', 'public']) {
  for (const file of fs.readdirSync(path.join(root, dir), {recursive: true})) {
    if (!file.endsWith('.php') || path.basename(file) === 'config.php') continue;
    const relative = path.posix.join(dir, file.replaceAll('\\', '/'));
    phpSources.push([relative, fs.readFileSync(path.join(root, dir, file), 'utf8')]);
  }
}

test('only the take-back library builds a take-back action', () => {
  const builds = /['"]action['"]\s*(?:=>|\]\s*=)\s*['"]takeback['"]/;
  const builders = phpSources.filter(([, src]) => builds.test(src)).map(([file]) => file);
  assert.deepEqual(builders, ['lib/westy_takeback.php']);
});

test('take-back only obtains a grant; the existing activation owns the automatic queue', () => {
  assert.doesNotMatch(takeback, /\b(?:mp_job_insert|repair_execution_reserve|automation_dispatch_candidate|westy_diag_session_create|westy_queue_start)\s*\(|\bINSERT\s+INTO\s+jobs\b/i);
  const activate = continuation.split('function westy_continuation_activate(')[1].split('\nfunction ')[0];
  assert.match(activate, /INSERT INTO westy_automatic_queue_origins/);
  assert.match(takeback, /function westy_takeback_step\(/);
});

test('the take-back switch has one configuration reader', () => {
  const users = phpSources.filter(([, src]) => /['"]takeback_enabled['"]/.test(src)).map(([file]) => file);
  assert.deepEqual(users, ['lib/westy_takeback.php']);
  const functions = takeback.split(/\nfunction /);
  const readers = functions.filter(body => /\bcfg\s*\(/.test(body) && body.includes('takeback_enabled'));
  assert.equal(readers.length, 1);
  assert.match(readers[0], /^westy_takeback_enabled\(/);
});
