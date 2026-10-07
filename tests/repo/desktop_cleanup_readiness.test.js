'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const {execFileSync} = require('node:child_process');
const {REPO_ROOT} = require('./_helpers');
const read = p => fs.readFileSync(`${REPO_ROOT}/${p}`, 'utf8');
test('real PHP receipt validator rejects stale, malformed and failed local evidence', () => {
  assert.match(execFileSync('php', ['portal/tests/desktop_cleanup_readiness_test.php'], {cwd:REPO_ROOT,encoding:'utf8'}), /PASS \d+ desktop cleanup/);
});
test('fixed runner exercises failure, recovery, overlap and safe local rotation', {skip:process.platform==='win32'?'Linux flock/filesystem runner; runs in required repository CI':false}, () => {
  execFileSync('python3',['-B','tools/deploy/desktop-cleanup/test_cleanup.py'],{cwd:REPO_ROOT,stdio:'pipe'});
});
test('all desktop HTTP admission paths gate cleanup while Stop bypasses volatile pruning', () => {
  for (const name of ['desktop_pair','desktop_native']) {
    const source=read(`portal/public/api/${name}.php`);
    assert.ok(source.indexOf('desktop_http_cleanup_gate(')<source.indexOf(`${name==='desktop_pair'?'desktop_pair':'desktop_native_dispatch'}(db()`));
  }
  const source=read('portal/public/api/svc/desktop_sessions.php');
  assert.match(source,/if\(!in_array\(\$action,\['stop','state','result','shell_result','shell_cancel','shell_preferences','terminal_result','terminal_cancel','terminal_preferences','control_result','control_cancel'\],true\)\)desktop_transient_prune\(\)/);
  assert.ok(source.indexOf('desktop_http_cleanup_gate(')<source.indexOf('desktop_service_dispatch('));
  assert.match(read('portal/public/api/desktop_native.php'),/\$request\['data'\]\['observation'\]=null/);
});
test('service setup has fixed user, bounded execution, independent timers and no external notification', () => {
  const dir='tools/deploy/desktop-cleanup/';
  const unit=read(dir+'8west-desktop-cleanup@.service');
  assert.match(unit,/User=www-data/);assert.match(unit,/TimeoutStartSec=45s/);
  assert.doesNotMatch(unit,/Requires=.*mount|RequiresMountsFor|OnFailure=|Restart=/);
  for(const job of ['milepost','safeharbor'])assert.match(read(dir+`8west-desktop-cleanup-${job}.timer`),new RegExp(`Unit=8west-desktop-cleanup@${job}.service`));
  assert.match(read(dir+'westy-transient.mount.in'),/noswap,size=16M,mode=0700,uid=33,gid=33/);
  assert.doesNotMatch(read(dir+'cleanup.py'),/import (requests|boto3)|smtp|https:\/\//);
});
