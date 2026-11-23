'use strict';

const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { REPO_ROOT } = require('./_helpers');

const source = fs.readFileSync(path.join(REPO_ROOT, 'portal/public/assets/js/help.js'), 'utf8');
function controls() {
  const status = { textContent: '' };
  const buttons = ['1', '0'].map((value) => ({
    dataset: { helpful: value },
    'aria-pressed': 'false',
    disabled: false,
    getAttribute(name) { return this[name]; },
    setAttribute(name, next) { this[name] = next; },
    addEventListener(name, handler) { this[name] = handler; },
  }));
  const group = {
    closest: () => ({ id: 'mp-guide' }),
    querySelectorAll: () => buttons,
    querySelector: () => status,
  };
  const help = { querySelector: () => ({ value: 'session-token' }), querySelectorAll: () => [group] };
  let pending;
  const calls = [];
  const fetch = (url, options) => {
    calls.push([url, options]);
    return new Promise((resolve) => { pending = resolve; });
  };
  vm.runInNewContext(source, { document: { querySelector: () => help }, fetch, URLSearchParams });
  return {
    buttons, status, calls,
    respond(code, data) { pending({ status: code, ok: code === 200, json: async () => data }); },
    pressed() { return buttons.map((button) => button['aria-pressed']); },
  };
}

test('Help saves Yes or No and clears the selected vote only after the server confirms it', async () => {
  const view = controls();
  for (const [index, wire, value, pressed] of [
    [0, '1', true, ['true', 'false']], [1, '0', false, ['false', 'true']], [1, '', null, ['false', 'false']],
  ]) {
    const before = view.pressed();
    const done = view.buttons[index].click();
    const [url, request] = view.calls.at(-1);
    assert.equal(url, 'api/help_vote.php');
    assert.equal(request.method, 'POST');
    assert.equal(request.credentials, 'same-origin');
    assert.deepEqual([...request.body], [['csrf', 'session-token'], ['article', 'mp-guide'], ['helpful', wire]]);
    assert.ok(view.buttons.every((button) => button.disabled));
    assert.deepEqual(view.pressed(), before);
    view.respond(200, { ok: true, article: 'mp-guide', helpful: value });
    await done;
    assert.deepEqual(view.pressed(), pressed);
    assert.ok(view.buttons.every((button) => !button.disabled));
    assert.equal(view.status.textContent, 'Saved');
  }
});

test('Help preserves the last confirmed choice on a refusal, server error or mismatched reply', async () => {
  const view = controls();
  view.buttons[0]['aria-pressed'] = 'true';
  for (const [code, reply, message] of [
    [401, null, 'Reload the page and try again.'], [403, null, 'Reload the page and try again.'],
    [503, null, 'Could not save. Try again.'],
    [200, { ok: true, article: 'other', helpful: false }, 'Could not save. Try again.'],
    [200, { ok: true, article: 'mp-guide', helpful: true }, 'Could not save. Try again.'],
  ]) {
    const done = view.buttons[1].click();
    view.respond(code, reply);
    await done;
    assert.deepEqual(view.pressed(), ['true', 'false']);
    assert.equal(view.status.textContent, message);
    assert.ok(view.buttons.every((button) => !button.disabled));
  }
});
