'use strict';
/**
 * The status tile on the computer page (Frank, 2026-11-15: "it blends in with the other tiles when scrolling
 * … Can we make it more visible and collapsable?"). The tile is the Windows page's result panel; its folding,
 * its look per state, the words it says once per state and "· 1 more running" live in
 * portal/public/assets/js/computer_status_tile.js, which these tests run against a small stand-in for the
 * page. The look itself, both themes and both widths, is proved in portal/tests/computer_run_browser_test.mjs.
 */
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const root = path.resolve(__dirname, '..', '..');
const read = (rel) => fs.readFileSync(path.join(root, rel), 'utf8').replace(/\r\n/g, '\n');
const tileJs = read('portal/public/assets/js/computer_status_tile.js');
const workspace = read('portal/lib/agent_workspace.php');
const computerCss = read('portal/public/assets/css/computer.css');

const KEY = 'mp.computerTile.folded.7';

/** The module, run against a stand-in tile. `stored` is what this browser kept; `refuse` makes storage throw. */
function tileWith({ stored = null, refuse = false } = {}) {
  const classes = new Set();
  const attrs = { 'data-tile-key': KEY, 'data-tile-live': 'qa-out-live' };
  const fold = { attrs: {}, on: {}, setAttribute(k, v) { this.attrs[k] = String(v); }, addEventListener(type, fn) { this.on[type] = fn; }, click() { this.on.click(); } };
  const body = { hidden: false };
  const more = { textContent: '', hidden: true };
  const live = { textContent: '' };
  const card = {
    offsetHeight: 57,
    classList: { toggle: (name, on) => { if (on) classes.add(name); else classes.delete(name); }, contains: (name) => classes.has(name) },
    getAttribute: (name) => (Object.prototype.hasOwnProperty.call(attrs, name) ? attrs[name] : null),
    setAttribute: (name, value) => { attrs[name] = String(value); },
    querySelector: (sel) => ({ '[data-tile-fold]': fold, '[data-tile-body]': body, '[data-tile-more]': more })[sel] || null,
  };
  const kept = new Map(stored === null ? [] : [[KEY, stored]]);
  const localStorage = {
    getItem(k) { if (refuse) throw new Error('storage refused'); return kept.has(k) ? kept.get(k) : null; },
    setItem(k, v) { if (refuse) throw new Error('storage refused'); kept.set(k, String(v)); },
  };
  const window = { localStorage };
  const document = { getElementById: (id) => (id === 'qa-out-live' ? live : null), documentElement: { style: { setProperty() {} } } };
  new Function('window', 'document', tileJs)(window, document);
  const tile = window.mpStatusTile.create(card);
  return { tile, api: window.mpStatusTile, classes, attrs, fold, body, more, live, kept, folded: () => classes.has('is-folded') };
}

test('the tile starts open until its person folds it, and keeps that choice per person', () => {
  const fresh = tileWith();
  assert.equal(fresh.folded(), false, 'never folded: open');
  assert.equal(fresh.fold.attrs['aria-expanded'], 'true');
  assert.equal(fresh.body.hidden, false);
  fresh.fold.click();
  assert.equal(fresh.folded(), true);
  assert.equal(fresh.fold.attrs['aria-expanded'], 'false', 'the button says it is folded');
  assert.equal(fresh.body.hidden, true, 'and what it folds is hidden');
  assert.equal(fresh.kept.get(KEY), '1', 'the choice is kept');
  fresh.fold.click();
  assert.equal(fresh.folded(), false);
  assert.equal(fresh.kept.get(KEY), '0');

  const again = tileWith({ stored: '1' });
  assert.equal(again.folded(), true, 'the next page starts the way it was left');
  assert.equal(again.fold.attrs['aria-expanded'], 'false');
  assert.equal(tileWith({ stored: '0' }).folded(), false);
  assert.equal(tileWith({ stored: 'nonsense' }).folded(), false, 'anything else is open');

  const refused = tileWith({ refuse: true });
  assert.equal(refused.folded(), false, 'a browser that refuses storage starts open');
  assert.doesNotThrow(() => refused.fold.click(), 'and folding still works there');
  assert.equal(refused.folded(), true);

  // the key names the signed-in person, so two people on one browser keep their own choice
  assert.ok(workspace.includes("$tileKey  = 'mp.computerTile.folded.' . (is_array($tileUser) ? (int)($tileUser['id'] ?? 0) : 0); ?>"));
  assert.ok(workspace.includes('data-tile-key="<?= e($tileKey) ?>"'));
});

test('a failure or a late result opens the tile again; a finished one leaves it as it was', () => {
  const t = tileWith({ stored: '1' });
  t.tile.show('running', 'Running', 'Install updates');
  assert.equal(t.folded(), true, 'running: still folded');
  assert.equal(t.attrs['data-tile-tone'], 'info');
  assert.equal(t.classes.has('is-busy'), true, 'its dot shows something is going on');
  t.tile.show('done', 'Finished', 'Install updates');
  assert.equal(t.folded(), true, 'finished: as the person left it');
  assert.equal(t.attrs['data-tile-tone'], 'done');
  assert.equal(t.classes.has('is-busy'), false);
  t.tile.show('error', 'Failed (exit code 1)', 'Install updates');
  assert.equal(t.folded(), false, 'failed: open again');
  assert.equal(t.fold.attrs['aria-expanded'], 'true');
  assert.equal(t.body.hidden, false);
  assert.equal(t.attrs['data-tile-tone'], 'failed');
  assert.equal(t.kept.get(KEY), '1', 'opening again is not kept as the person\'s choice');

  for (const [state, tone] of [['late', 'late'], ['expired', 'failed']]) {
    const f = tileWith({ stored: '1' });
    f.tile.show('running', 'Running', 'Disk space');
    f.tile.show(state, 'words', 'Disk space');
    assert.equal(f.folded(), false, state + ' opens the tile');
    assert.equal(f.attrs['data-tile-tone'], tone);
  }
  // a poll that says the same failure again does not undo the person folding it after they have seen it
  const seen = tileWith();
  seen.tile.show('error', 'Failed', 'Disk space');
  seen.fold.click();
  seen.tile.show('error', 'Failed', 'Disk space');
  assert.equal(seen.folded(), true);
  for (const state of ['sending', 'loading', 'queued', 'running']) {
    const b = tileWith();
    b.tile.show(state, 'x', 'y');
    assert.equal(b.classes.has('is-busy'), true, state + ' is busy');
    assert.equal(b.attrs['data-tile-tone'], 'info');
  }
});

test('the tile speaks when the state changes, not on every poll', () => {
  const t = tileWith();
  t.tile.show('loading', 'Loading', 'Install updates');
  assert.equal(t.live.textContent, 'Install updates: Loading');
  t.tile.show('running', 'Running', 'Install updates');
  assert.equal(t.live.textContent, 'Install updates: Running');
  t.live.textContent = 'unchanged';
  for (let i = 0; i < 5; i++) t.tile.show('running', 'Running', 'Install updates');
  assert.equal(t.live.textContent, 'unchanged', 'polls that changed nothing say nothing');
  t.tile.show('done', 'Finished', 'Install updates');
  assert.equal(t.live.textContent, 'Install updates: Finished');
  t.tile.reset();
  assert.equal(t.live.textContent, '', 'closing clears it');
  t.tile.show('done', 'Finished', 'Install updates');
  assert.equal(t.live.textContent, 'Install updates: Finished', 'the next result is said again, even when it is the same');
  // the region is outside the panel (in the page before it speaks) and polite; the panel's own lines are not a live region
  assert.ok(workspace.includes('<p class="sr-only" id="qa-out-live" aria-live="polite"></p>'));
  assert.ok(workspace.indexOf('id="qa-out-live"') > workspace.indexOf('</section>', workspace.indexOf('id="qa-output-card"')), 'outside the panel');
  assert.ok(workspace.includes('<p class="qa-state"><span id="qa-out-when"></span></p>'), 'the line under the bar is not a status region any more');
});

test('"· 1 more running": the other jobs still waiting or running', () => {
  const t = tileWith();
  const cases = [[1, 0, '· 1 more running'], [3, 0, '· 3 more running'], [0, 2, '· 2 more waiting'], [1, 2, '· 1 more running, 2 waiting']];
  for (const [running, waiting, text] of cases) {
    t.tile.more(running, waiting);
    assert.equal(t.more.textContent, text);
    assert.equal(t.more.hidden, false);
  }
  t.tile.more(0, 0);
  assert.equal(t.more.textContent, '');
  assert.equal(t.more.hidden, true, 'nothing else: nothing said');
  // the page counts the other rows of Recent commands, which app.js keeps current; the shown job is left out
  const count = workspace.slice(workspace.indexOf('  function countOthers() {'), workspace.indexOf('  if (tile && jobRows && window.MutationObserver) {'));
  assert.ok(count.includes("if (Number(rows[r].getAttribute('data-job')) === shownJob) continue;"));
  assert.ok(count.includes("state.classList.contains('tag-running')") && count.includes("state.classList.contains('tag-queued')"));
  assert.ok(!/fetch\(/.test(count), 'no read of its own');
  assert.ok(workspace.includes('function watch(jobId, title, reveal, first) { activeJob = jobId; shownJob = Number(jobId);'));
  assert.ok(workspace.includes("shownJob = null; btn.disabled = true; showResult(a.display_name, 'sending', 'Sending…', null); revealOutput();"));
});

test('the markup: a bar with a fold button, its state in words beside a dot, and a body it folds', () => {
  const panel = workspace.slice(workspace.indexOf('<section class="card qa-panel cp-tile" id="qa-output-card"'), workspace.indexOf('</section>', workspace.indexOf('id="qa-output-card"')));
  assert.ok(panel.includes('<h3 class="cp-tile-title"><button type="button" class="cp-tile-fold" id="qa-panel-fold" aria-expanded="true" aria-controls="qa-out-body" data-tile-fold>'), 'a real button, named by the bar, with aria-expanded');
  assert.ok(panel.includes('<span class="cp-tile-dot" aria-hidden="true"></span><span class="cp-tile-name" id="qa-out-title">Result</span><span class="tag tag-sev-info" id="qa-out-tag"></span>'), 'the dot is not the only sign: the state is said in words beside it');
  assert.ok(panel.includes('<div class="cp-tile-body" id="qa-out-body" data-tile-body>'));
  assert.ok(panel.includes('id="qa-panel-copy">Copy</button>') && panel.includes('id="qa-panel-hide">Close</button>'));
  assert.ok(workspace.includes("if (tile) { tile.show(RESULT[state] ? state : 'running', outTag.textContent, outTitle.textContent); countOthers(); }"));
  assert.ok(workspace.includes('activeJob = null; if (tile) tile.reset(); dock(); });'));
  // loaded before the page's script, which wires the panel as the page loads
  const tag = workspace.indexOf('<script src="assets/js/computer_status_tile.js?v=<?= MP_ASSET_VER ?>-st1"></script>');
  assert.ok(tag > 0 && tag < workspace.indexOf('/* Phase 5 Tier B'), 'not deferred, before the inline script');
  // text only
  assert.ok(!/innerHTML|insertAdjacentHTML|outerHTML/.test(tileJs));
});

test('the look: raised above the cards, out of the way, still when motion is reduced', () => {
  assert.match(computerCss, /\.card\.cp-tile\{padding:0;overflow:hidden;border:1px solid var\(--line-strong\);border-top:4px solid var\(--cp-tile-tone\)\}/, 'an edge in the colour of its state');
  for (const [tone, token] of [['done', '--mp-good-ink'], ['failed', '--mp-urgent'], ['late', '--mp-caution-ink']]) {
    assert.ok(computerCss.includes('.cp-tile[data-tile-tone=' + tone + ']{--cp-tile-tone:var(' + token + ')}'), tone);
  }
  assert.match(computerCss, /\.cp-tile \.cp-tile-bar\{display:flex;[^}]*background:var\(--surface-3\)\}/, 'a bar of its own');
  assert.match(computerCss, /\.run-layout>\.qa-panel:not\(\[hidden\]\)\{position:sticky;bottom:12px;z-index:2;box-shadow:var\(--cp-tile-lift\),var\(--shadow-pop\)\}/, 'a shadow above it while it floats');
  assert.ok(computerCss.includes('html[data-theme="dark"] .cp-tile{--cp-tile-lift:') && computerCss.includes('@media (prefers-color-scheme:dark){html[data-theme="system"] .cp-tile{--cp-tile-lift:'), 'and in dark');
  assert.ok(computerCss.includes('body:has(#westy-root) .run-layout:not(.is-docked)>.qa-panel:not([hidden]){margin-right:76px}'), 'it ends short of Westy\'s button');
  assert.ok(computerCss.includes('html:has(.run-layout:not(.is-docked)>.qa-panel:not([hidden])){scroll-padding-bottom:calc(var(--cp-tile-h,0px) + 24px)}'), 'focus is never scrolled under it');
  assert.match(computerCss, /@media \(prefers-reduced-motion:reduce\)\{[^}]*\}\.cp-tile\.is-busy \.cp-tile-dot::after\{animation:none\}\}/, 'the dot does not pulse when motion is reduced');
  assert.ok(computerCss.includes('.cp-tile.is-folded .qa-panel-buttons #qa-panel-copy{display:none}'), 'folded: Copy goes, Close stays');
});
