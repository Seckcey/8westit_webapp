'use strict';

/**
 * RETIRED QUEUED TERMINAL GUARD (test-only).
 *
 * Runs in CI via `node --test "tests/repo/*.test.js"`. The Phase 5.2 "live background terminal"
 * (portal/public/terminal_action.php + portal/lib/terminal_panel.php, behind terminal.enabled) was a
 * compatibility side door: admin-only, but it queued raw PowerShell/cmd jobs on any agent in the
 * tenant without agent.php's platform check, and nothing posted to it. It was deleted on 2026-11-15
 * (docs/TERMINAL_USER_SHELL_DESIGN.md §1). This guard keeps it gone:
 *
 *   1. the endpoint, its library and its PHP test do not exist, and nothing in the portal names them;
 *   2. the sample config carries no terminal.enabled switch for it;
 *   3. the device Console keeps one canonical queued-command form (agent.php queue_job) with
 *      signed-in operator provenance.
 *
 * The interactive terminal (terminal.php / terminal_open.php) is covered by realtime_terminal.test.js.
 */

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');

const { REPO_ROOT } = require('./_helpers');

function read(rel) { return fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8'); }
function readN(rel) { return read(rel).replace(/\r\n/g, '\n'); }

const AGENT = readN('portal/public/agent.php');
const WS = readN('portal/lib/agent_workspace.php');
const SAMPLE = readN('portal/config/config.sample.php');

test('the queued terminal endpoint, its library and its test are gone', () => {
  for (const rel of ['portal/public/terminal_action.php', 'portal/lib/terminal_panel.php', 'portal/tests/terminal_test.php']) {
    assert.ok(!fs.existsSync(path.join(REPO_ROOT, rel)), `${rel} must stay deleted`);
  }
});

test('nothing in the portal names the retired endpoint or its helpers', () => {
  const files = execFileSync('git', ['ls-files', '-z', 'portal'], { cwd: REPO_ROOT, encoding: 'utf8' })
    .split('\0').filter((f) => /\.(php|js|mjs)$/.test(f));
  const offenders = [];
  for (const rel of files) {
    if (!fs.existsSync(path.join(REPO_ROOT, rel))) continue;
    const src = read(rel);
    if (/terminal_action\.php|terminal_panel\.php|mp_terminal_enqueue|terminal_enabled\(/.test(src)) offenders.push(rel);
  }
  assert.deepEqual(offenders, [], 'no portal file may reference the retired queued terminal');
});

test('the sample config has no terminal.enabled switch', () => {
  assert.doesNotMatch(SAMPLE, /'terminal' => \[\s*'enabled'/, 'the retired switch must not come back');
});

test('Console keeps one canonical queued-command form and the compatibility terminal stays unmounted', () => {
  assert.doesNotMatch(AGENT, /\$render_terminal|render_terminal_panel|terminal_action\.php/,
    'the device page must not mount or submit through the duplicate queued terminal');
  assert.doesNotMatch(WS, /\$C\['terminal'\]/, 'the workspace must not mount the compatibility panel');
  assert.match(WS, /\$C\['runcmd'\]\(\)/, 'Console keeps the canonical command form');
  assert.match(WS, /\$C\['recent'\]\(\)/, 'Console keeps command results');
  assert.match(AGENT, /name="action" value="queue_job"/, 'the form keeps its existing POST handler');
  assert.match(AGENT, /'execution'=>\['kind'=>'operator','subject_id'=>\(int\)\$user\['id'\]\]/,
    'manual commands retain signed-in operator provenance');
  assert.match(AGENT, /catch \(MpManualCommandRefused \$error\)/, 'canonical admission refusals remain visible');
  assert.match(AGENT, /<option value="restart">Restart this computer<\/option>/, 'Restart remains available');
  assert.match(AGENT, /\$render_runcmd\(\);/, 'the classic fallback keeps the same form');
  assert.match(AGENT, /repair_reconciliation\.php/, 'historical closeout remains available');
  assert.doesNotMatch(WS, /termOwns|term-card/, 'the retired panel must not suppress shared job restoration');
  // the third argument is "reveal": false means the page is never scrolled to the panel on arrival
  assert.match(WS, /if \(j\.running\) watch\(j\.id, jobTitle\(j\), false, 'loading'\)/,
    'the shared output panel resumes a running command without moving the page');
  assert.match(AGENT, /\$WS_TAB_ALLOW = \['overview','actions','console','software','scripts','timeline','performance','details'\]/,
    'the tab allowlist must stay byte-identical (no new terminal tab)');
});
