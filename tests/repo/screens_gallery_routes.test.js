'use strict';
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { pathToFileURL } = require('node:url');
const { REPO_ROOT } = require('./_helpers');
const contracts = import(pathToFileURL(path.join(REPO_ROOT, 'portal/tests/screens_gallery_route_contracts.mjs')));

function response(status, body, headers = {}) {
  return { status: () => status, headers: () => headers, text: async () => body,
    json: async () => typeof body === 'string' ? JSON.parse(body) : body };
}
async function check(screen, result, options = {}, page = {}) {
  return (await contracts).galleryRouteContracts(page, {screen, state:'default', role:'admin', response:result, ...options});
}
const jsonHeaders = {'content-type':'application/json; charset=utf-8', 'cache-control':'no-store'};

test('gallery accepts only the exact map-action method refusal', async () => {
  for (const role of ['admin', 'tech']) {
    assert.equal((await check('network_map_edit.php', response(405, 'POST required.', {allow:'POST'}), {role})).status, 405);
  }
  for (const result of [response(500, 'POST required.', {allow:'POST'}), response(405, 'PHP error', {allow:'POST'}), response(405, 'POST required.', {allow:'GET'})]) {
    await assert.rejects(check('network_map_edit.php', result));
  }
});

test('gallery topology needs the requested client and a real model, or the exact technician refusal', async () => {
  const valid = {ok:true, client:{id:30}, topology:{state:'ready'}, map:{state:'ready'}};
  assert.equal(await check('network_topology.php', response(200, valid, jsonHeaders)), null);
  assert.equal((await check('network_topology.php', response(403, {ok:false,error:'Forbidden'}, jsonHeaders), {role:'tech'})).status, 403);
  for (const result of [response(404, {ok:false,error:'Not found'}, jsonHeaders), response(200, {...valid,client:{id:10}}, jsonHeaders), response(200, {...valid,topology:null}, jsonHeaders)]) {
    await assert.rejects(check('network_topology.php', result));
  }
});

test('gallery setup-status refusals cannot hide a server error or a leaked link', async () => {
  for (const role of ['admin','tech']) {
    assert.equal((await check('setup_status.php', response(404, {ok:false,error:'Not found'}, jsonHeaders), {role})).status, 404);
  }
  for (const result of [response(500, {ok:false,error:'Not found'}, jsonHeaders), response(404, {ok:false,error:'Not found',client:'private'}, jsonHeaders), response(200, {checked_in:false}, jsonHeaders)]) {
    await assert.rejects(check('setup_status.php', result));
  }
});

test('gallery requires both real setup-status answers with no extra information', async () => {
  for (const [state, checked_in] of [['waiting',false],['first-computer',true]]) {
    assert.equal(await check('setup_status.php', response(200, {checked_in}, jsonHeaders), {state}), null);
    await assert.rejects(check('setup_status.php', response(401, {checked_in}, jsonHeaders), {state}));
    await assert.rejects(check('setup_status.php', response(200, {checked_in:!checked_in}, jsonHeaders), {state}));
    await assert.rejects(check('setup_status.php', response(200, {checked_in,token:'private'}, jsonHeaders), {state}));
  }
});

test('gallery finished setup must show the disabled setup page with no creation form', async () => {
  const page = formCount => ({locator: selector => ({
    textContent: async () => selector === 'h1' ? 'Setup is finished.' : 'Go to sign in.',
    count: async () => formCount,
  })});
  const opts = {state:'already-finished',role:null};
  assert.equal((await check('setup.php', response(403, ''), opts, page(0))).status, 403);
  await assert.rejects(check('setup.php', response(200, ''), opts, page(0)));
  await assert.rejects(check('setup.php', response(403, ''), opts, page(1)));
  assert.equal(await check('unrelated.php', response(403, 'Forbidden')), null, 'no blanket acceptance of other refusals');
});

test('gallery keeps affected screenshots and fails unexpected renders after writing evidence', () => {
  const source = fs.readFileSync(path.join(REPO_ROOT, 'portal/tests/screens_gallery.mjs'), 'utf8');
  const skipped = source.slice(source.indexOf('const SKIP ='), source.indexOf('const NEEDS ='));
  for (const route of ['network_map_edit.php','network_topology.php','setup.php','setup_status.php','install_report.php']) assert.ok(!skipped.includes(route), route);
  assert.ok(/'installer_stage\.php':\s*'[^']+'/.test(skipped), 'the POST-only installer stage endpoint needs a gallery skip reason');
  assert.match(source, /state: 'add-client-more-options', query: 'add=1&onboarding=1', sso: 'house-admin'/);
  assert.match(source, /'network_topology\.php': \[\{ state: 'default', query: 'id=30' \}\]/);
  assert.match(source, /entry\.expected_refusal = await galleryRouteContracts/);
  assert.match(source, /s\.script_run_contract_error \|\| s\.route_contract_error \|\| \(!s\.ok && !s\.limitation\)/);
  assert.ok(source.indexOf("await writeFile(path.join(OUT, 'manifest.json')") < source.indexOf('if (failures.length) throw'));
});
