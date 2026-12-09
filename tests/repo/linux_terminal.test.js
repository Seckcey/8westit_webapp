'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const read = file => fs.readFileSync(path.join(__dirname, '../..', file), 'utf8').replace(/\r/g, '');

test('Linux terminal has its own platform and version keys and no job type or native operation', () => {
  const caps = read('portal/lib/capabilities.php');
  for (const key of ['linux_realtime_ws', 'linux_terminal', 'linux_terminal_key']) {
    const row = caps.split('\n').find(line => line.trimStart().startsWith("'" + key + "' =>"));
    assert.ok(row && row.includes("'platforms' => ['linux']") && row.includes("'min_version' => '0.3.0'"), key);
  }
  for (const key of ['realtime_ws', 'terminal', 'terminal_v2', 'terminal_v2_capable']) {
    assert.match(caps.split('\n').find(line => line.trimStart().startsWith("'" + key + "'")), /'platforms' => \['windows'\]/);
  }
  const jobs = caps.slice(caps.indexOf('function mp_job_requirements'), caps.indexOf('function mp_agent_job_decision'));
  assert.doesNotMatch(jobs + read('portal/lib/native_contract.php'), /['"][^'"]*terminal[^'"]*['"]/i);
});

test('only the Linux branch calls the v3 minter and a signing refusal ends the request', () => {
  const endpoint = read('portal/public/terminal_open.php').replace(/\/\*[\s\S]*?\*\/|\/\/[^\n]*/g, '');
  assert.match(endpoint, /\$isLinux = mp_agent_platform\(\$agent\) === 'linux';/);
  const mint = endpoint.indexOf('mp_term_mint_grant_v3(');
  const start = endpoint.lastIndexOf('if ($isLinux) {', mint);
  const end = endpoint.indexOf('} else {', mint);
  assert.ok(start > 0 && mint > start && end > mint);
  assert.doesNotMatch(endpoint.slice(start, end), /mp_term_mint_grant(?:_v2)?\(/);
  assert.match(endpoint.slice(mint, end), /if \(\$grant === ''\)[\s\S]*json_err\([^;]+503\);/);
  assert.ok(endpoint.indexOf('mp_term_mint_grant_v2(', end) > end && endpoint.indexOf('mp_term_mint_grant(', end) > end);
  assert.match(endpoint, /if \(\$signedOpen\) \{\s*\$proved = mp_term_verify_ack/);
});

test('the picker asks for the computer name and describes the selected operating system', () => {
  for (const platform of ['linux', 'windows']) {
    let click, dialog;
    const name = 'Device <1>';
    const button = {
      getAttribute: key => ({'data-term-open':'17', 'data-name':name, 'data-platform':platform})[key],
      addEventListener: (_, fn) => { click = fn; },
    };
    const root = { getAttribute: () => null, querySelectorAll: () => [button] };
    const window = { addEventListener() {}, mpConfirm(opts) { dialog = opts; return Promise.resolve(null); } };
    vm.runInNewContext(read('portal/public/assets/js/terminal.js'), {
      document: { getElementById: id => id === 'mp-term' ? root : null }, window,
    });
    click();
    assert.ok(dialog.title.includes(name));
    assert.equal(dialog.field.label, 'Type the computer name to continue');
    if (platform === 'linux') {
      assert.match(dialog.body, /a root shell on this Linux computer/);
      assert.doesNotMatch(dialog.body, /PowerShell|SYSTEM/);
    } else assert.equal(dialog.body, 'This opens PowerShell as SYSTEM. Commands have full control of the computer.');
  }
});

test('a fleet without the Linux transport keeps the existing Windows page messages', () => {
  const picker = read('portal/public/terminal.php');
  assert.match(picker, /if \(\$hasLinuxTransport\):[\s\S]*?Windows or Linux computer[\s\S]*?else:[\s\S]*?Type commands on a Windows computer as they run/);
  assert.match(picker, /if \(\$hasLinuxTransport\):[\s\S]*?supported agent with its terminal available[\s\S]*?else:[\s\S]*?It needs a Windows computer with a current/);
});
