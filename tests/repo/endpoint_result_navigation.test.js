'use strict';
const {test} = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

test('a completed native check refreshes its existing GET result without redispatching', async () => {
  const scheduled = [];
  const requests = [];
  let reloads = 0;
  let control;
  const rowStatus = {};
  const resultStatus = {};
  const detail = {appendChild: element => { control = element; }};
  const row = {dataset:{epJob:'6756'}, querySelector: selector => selector === '[data-ep-job-status]' ? rowStatus : null};
  const root = {
    dataset:{agentId:'17'},
    querySelectorAll: selector => selector === '[data-ep-job]' ? [row] : [],
    querySelector: selector => selector === '[data-ep-pending-result="6756"]' ? detail : null,
  };
  const document = {
    hidden:false,
    querySelector: () => root,
    getElementById: id => id === 'result-6756' ? {querySelector: () => resultStatus} : null,
    createElement: tag => ({tag, listeners:{}, addEventListener(name, listener) { this.listeners[name] = listener; }}),
    addEventListener: () => {},   // the head menus' click-elsewhere and Escape (none on this stub page)
  };
  const script = fs.readFileSync(path.join(__dirname, '../../portal/public/assets/js/endpoint.js'), 'utf8');
  vm.runInNewContext(script, {
    document,
    window:{location:{hash:'', reload: () => { reloads++; }}, addEventListener: () => {}},
    setTimeout: callback => scheduled.push(callback),
    fetch: async (url, options) => {
      requests.push({url, options});
      return {status:200, ok:true, json:async () => ({ok:true, job:{id:6756,status:'done',exit_code:0,running:false}})};
    },
  });
  assert.equal(scheduled.length, 1);
  await scheduled.shift()();
  assert.equal(rowStatus.textContent, 'Completed');
  assert.equal(resultStatus.textContent, 'Completed');
  assert.equal(control.tag, 'button');
  assert.equal(control.type, 'button');
  assert.equal(control.textContent, 'View the full result');
  assert.equal(reloads, 0, 'completion does not force an unexpected navigation');
  control.listeners.click();
  assert.equal(reloads, 1, 'opening the result fetches fresh server-rendered output');
  assert.equal(requests.length, 1);
  assert.equal(requests[0].url, 'agent_jobs.php?id=17&job=6756');
  assert.equal(requests[0].options.method || 'GET', 'GET');
  assert.equal(scheduled.length, 0, 'terminal jobs stop polling');
});
