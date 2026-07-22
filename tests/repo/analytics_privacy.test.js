'use strict';

const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');

const { REPO_ROOT } = require('./_helpers');

function read(rel) {
  return fs.readFileSync(path.join(REPO_ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
}

const ANALYTICS = read('portal/public/assets/js/analytics.js');
const RENDER = read('portal/lib/render.php');
const LOGIN = read('portal/public/login.php');

test('Milepost loads the reviewed tracker on authenticated and login HTML', () => {
  assert.match(RENDER, /assets\/js\/analytics\.js\?v=<\?= MP_ASSET_VER \?>/);
  assert.match(LOGIN, /<script src="assets\/js\/analytics\.js"><\/script>/);
});

test('Milepost analytics sends only fixed sanitized pageview labels', () => {
  assert.match(ANALYTICS, /6ae66788-b69e-408d-962b-83c1b072eb6d/);
  assert.match(ANALYTICS, /data-auto-track", "false"/);
  assert.match(ANALYTICS, /milepostAnalyticsBeforeSend/);
  assert.match(ANALYTICS, /payload\.name \|\| payload\.data \|\| payload\.referrer/);

  for (const safePath of [
    '/dashboard', '/login', '/work-queue', '/noc', '/alerts', '/updates',
    '/clients', '/client', '/device', '/device/jobs', '/device/live',
    '/device/timeline', '/remote', '/deploy', '/automation', '/assistant',
    '/users', '/policies', '/audit', '/other'
  ]) {
    assert.ok(ANALYTICS.includes(`"${safePath}"`), `missing safe path: ${safePath}`);
  }
});

test('Milepost analytics cannot read identifiers, form data, or operational payloads', () => {
  for (const forbidden of [
    'umami.identify',
    'document.referrer',
    'window.location.search',
    'window.location.hash',
    'FormData',
    '.value',
    'client_id',
    'agent_id',
    'job_id',
    'alert_id',
    'rustdesk_id',
    'username',
    'email',
    'serial_number',
    'ip_address',
    'querySelector("input',
    'querySelector("form'
  ]) {
    assert.ok(!ANALYTICS.includes(forbidden), `forbidden analytics token: ${forbidden}`);
  }
});
