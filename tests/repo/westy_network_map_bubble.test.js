'use strict';
/**
 * Runs the real portal/public/assets/js/westy.js against a tiny fake DOM (no browser, no network) and
 * drives chat turns whose replies carry a drawing of the saved network map and a suggested map fix.
 *
 * Proves:
 *   - the bubble draws every icon, dash pattern and key that network_map_types.php defines, exactly
 *     as given, and refuses a path, dash, class name or icon that is not plain definition data;
 *   - every string goes in through textContent (the fake DOM throws on innerHTML and friends), and
 *     no attribute ever carries a device name;
 *   - the legend is text, one entry per item sent, each sample drawn with its own dash pattern;
 *   - Accept posts the fix only to network_map_edit.php, with the page's CSRF token, the server's
 *     client and map version, and source=westy; Dismiss sends nothing anywhere;
 *   - a card with an action, key or id the server would never send is not shown at all.
 */
const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const ROOT = path.join(__dirname, '..', '..');
const read = (rel) => fs.readFileSync(path.join(ROOT, rel), 'utf8').replace(/\r\n/g, '\n');
const JS = read('portal/public/assets/js/westy.js');
const TYPES = read('portal/lib/network_map_types.php');

// ── The one shared definition, read from its PHP source so this test can never drift from it. ──
function constBlock(name) {
  const start = TYPES.indexOf('const ' + name + ' = [');
  assert.ok(start >= 0, name + ' is defined');
  return TYPES.slice(start, TYPES.indexOf('\n];', start));
}
const pick = (name, field) => {
  const out = {};
  for (const m of constBlock(name).matchAll(new RegExp("'([a-z_]+)'\\s*=>\\s*\\[[^\\]]*?'" + field + "' => (null|'[^']*')", 'g'))) {
    out[m[1]] = m[2] === 'null' ? null : m[2].slice(1, -1);
  }
  return out;
};
const ICONS = pick('MP_NETWORK_MAP_NODE_TYPES', 'icon');
const CLASS_DASH = pick('MP_NETWORK_MAP_LINK_CLASSES', 'dash');
const STATE_DASH = pick('MP_NETWORK_MAP_LINK_STATES', 'dash');
const STATE_MARKS = pick('MP_NETWORK_MAP_LINK_STATES', 'marker');
const GLYPHS = Object.fromEntries(Object.entries(pick('MP_NETWORK_MAP_MEDIA', 'glyph')).filter(([, g]) => g !== null));
const BADGES = pick('MP_NETWORK_MAP_MARKERS', 'badge');
const LABELS = Object.assign({}, pick('MP_NETWORK_MAP_NODE_TYPES', 'label'), pick('MP_NETWORK_MAP_LINK_CLASSES', 'label'));

test('the definition was really read, so nothing below passes by having nothing to check', () => {
  assert.ok(Object.keys(ICONS).length >= 9 && Object.values(ICONS).every((i) => typeof i === 'string' && i.length > 10));
  assert.deepEqual(Object.keys(CLASS_DASH).sort(), ['confirmed', 'inferred', 'manual', 'reported']);
  // A missing link has its own pattern; a stale one keeps its class's pattern and is marked in words.
  assert.ok(STATE_DASH.present === null && STATE_DASH.stale === null && typeof STATE_DASH.missing === 'string');
  assert.deepEqual(STATE_MARKS, { stale: 'stale' });
  assert.ok(typeof GLYPHS.wireless === 'string' && GLYPHS.wireless.length > 10 && !('wired' in GLYPHS));
  assert.deepEqual(Object.keys(BADGES).sort(), ['new', 'not_seen']);
});

// ── A fake DOM just big enough for westy.js. It refuses every markup sink. ──
class FakeNode {
  constructor(tag, ns) {
    this.tagName = tag; this.ns = ns || null; this.attrs = {}; this.children = []; this.parent = null;
    this.text = ''; this.listeners = {}; this.hidden = false; this.disabled = false; this.className = ''; this.value = '';
  }
  setAttribute(k, v) { this.attrs[k] = String(v); }
  getAttribute(k) { return Object.prototype.hasOwnProperty.call(this.attrs, k) ? this.attrs[k] : null; }
  appendChild(c) { if (c.parent) c.remove(); c.parent = this; this.children.push(c); return c; }
  remove() { if (this.parent) { this.parent.children = this.parent.children.filter((x) => x !== this); this.parent = null; } }
  addEventListener(type, fn) { (this.listeners[type] = this.listeners[type] || []).push(fn); }
  fire(type) { for (const fn of this.listeners[type] || []) fn({ preventDefault() {}, target: this }); }
  set textContent(v) { this.text = String(v); this.children = []; }
  get textContent() { return this.text + this.children.map((c) => c.textContent).join(''); }
  set innerHTML(v) { throw new Error('innerHTML was used'); }
  set outerHTML(v) { throw new Error('outerHTML was used'); }
  insertAdjacentHTML() { throw new Error('insertAdjacentHTML was used'); }
  focus() {}
  get scrollHeight() { return 0; }
  all() { return this.children.flatMap((c) => [c, ...c.all()]); }
}

function boot() {
  const els = {};
  for (const id of ['westy-root', 'westy-bubble', 'westy-panel', 'westy-close', 'westy-log', 'westy-form', 'westy-input', 'westy-send']) els[id] = new FakeNode('div');
  els['westy-root'].setAttribute('data-csrf', 'csrf-from-root');
  els['westy-root'].setAttribute('data-uid', '3');
  els['westy-panel'].hidden = true;
  const bound = new FakeNode('section');
  bound.setAttribute('data-westy-client-id', '30');
  const requests = [];
  const replies = [];
  const store = {};
  const document = {
    getElementById: (id) => els[id] || null,
    querySelector: (sel) => (sel === '[data-westy-client-id]' ? bound : null),
    createElement: (tag) => new FakeNode(tag),
    createElementNS: (ns, tag) => new FakeNode(tag, ns),
    createTextNode: (t) => { const n = new FakeNode('#text'); n.text = String(t); return n; },
    addEventListener: () => {},
    write: () => { throw new Error('document.write was used'); },
  };
  const fetch = (url, opts) => {
    requests.push({ url, opts, body: new URLSearchParams(opts.body) });
    const r = replies.shift() || { status: 500, body: null };
    return Promise.resolve({ status: r.status, json: () => (r.body === null ? Promise.reject(new Error('not json')) : Promise.resolve(r.body)) });
  };
  const sessionStorage = { getItem: (k) => store[k] || null, setItem: (k, v) => { store[k] = String(v); }, removeItem: (k) => { delete store[k]; } };
  vm.runInContext(JS, vm.createContext({ document, fetch, URLSearchParams, setTimeout, sessionStorage }));
  const log = els['westy-log'];
  const settle = async () => { for (let i = 0; i < 8; i++) await new Promise((r) => setImmediate(r)); };
  const ask = async (message, reply) => {
    replies.push({ status: 200, body: reply });
    els['westy-input'].value = message;
    els['westy-form'].fire('submit');
    await settle();
  };
  return { els, log, requests, replies, ask, settle };
}

test('Related guides renders only valid guide and page links with literal titles', async () => {
  const { ask, log } = boot();
  await ask('First', { ok: true, reply: 'Ordinary reply.', help_sources: [] });
  assert.equal(log.children.at(-1).textContent, 'Ordinary reply.');

  const valid = ['help.php#mp-approvals', 'help.php#' + 'a'.repeat(64), 'westy.php#westy-runbooks'];
  const invalid = ['//other.invalid/help.php#x', 'javascript:void(0)', 'help.php#Upper', 'help.php#a/b',
    'help.php#' + 'a'.repeat(65), 'help.php#valid\n', 'westy.php#other', 'westy.php#westy-runbooks\n',
    'westy.php?next=1#westy-runbooks', '//other.invalid/westy.php#westy-runbooks', null];
  const sources = [...valid, ...invalid].map((href, i) => ({ href, title: '<b>Guide ' + i + '</b>' }));
  await ask('Second', { ok: true, reply: 'Answer.', help_sources: sources });
  const msg = log.children.at(-1);
  assert.ok(msg.textContent.startsWith('Answer.Related guides'));
  assert.deepEqual(msg.all().filter((el) => el.tagName === 'a').map((el) => el.getAttribute('href')), valid);
  const items = msg.all().filter((el) => el.tagName === 'li');
  assert.deepEqual(items.map((el) => el.textContent), sources.map((source) => source.title));
  assert.ok(items.slice(valid.length).every((el) => el.children.length === 0));

  const unifiGuide = { href: 'help.php#mp-unifi-sites', title: 'Map UniFi sites' };
  const validPageSources = [
    { ...unifiGuide, page: { href: 'unifi_account.php', title: '<b>UniFi account sites</b>' } },
    { href: 'help.php#mp-alert-emails', title: 'Choose who gets alert emails',
      page: { href: 'msp_settings.php#alert-emails', title: 'Alert emails' } },
  ];
  const invalidPageHrefs = ['//x.invalid/a.php', 'javascript:void(0)', 'a.php?x=1', '../a.php',
    'A.php', 'a.php\n', 'https://x/a.php'];
  const invalidPages = invalidPageHrefs.map((href) => ({ href, title: 'Invalid destination' }));
  invalidPages.push({ href: 'unifi_account.php', title: 42 });
  const pageSources = [
    ...validPageSources,
    ...invalidPages.map((page) => ({ ...unifiGuide, page })),
    { ...unifiGuide, href: '//x.invalid/help.php#guide', page: validPageSources[0].page },
  ];

  await ask('Open a setup page', { ok: true, reply: 'Answer.', help_sources: pageSources });
  const pageItems = log.children.at(-1).all().filter((el) => el.tagName === 'li');
  const linksByItem = pageItems.map((item) => item.all().filter((el) => el.tagName === 'a')
    .map((link) => [link.getAttribute('href'), link.textContent]));
  assert.deepEqual(linksByItem, [
    ...validPageSources.map(({ href, title, page }) => [[href, title], [page.href, 'Open ' + page.title]]),
    ...invalidPages.map(() => [[unifiGuide.href, unifiGuide.title]]),
    [],
  ]);
});

for (const submitMethod of ['requestSubmit', 'button click']) test('Enter preserves line breaks using ' + submitMethod, async () => {
  const { els, requests, replies, settle } = boot();
  const form = els['westy-form'];
  const input = els['westy-input'];
  if (submitMethod === 'requestSubmit') form.requestSubmit = () => form.fire('submit');
  else els['westy-send'].click = () => form.fire('submit');
  const message = '\nHi support,\nturn off automation Disk watch\nThanks, Robin\n';
  input.value = message;
  const keydown = (event) => {
    let prevented = false;
    for (const listener of input.listeners.keydown) {
      listener({ key: 'Enter', preventDefault: () => { prevented = true; }, ...event });
    }
    return prevented;
  };
  assert.equal(keydown({ shiftKey: true }), false);
  assert.equal(keydown({ isComposing: true }), false);
  assert.equal(requests.length, 0);
  replies.push({ status: 200, body: { ok: true, reply: 'Suggestion only.' } });
  assert.equal(keydown({}), true);
  await settle();
  assert.equal(requests.length, 1);
  assert.equal(requests[0].body.get('message'), message);
});

const EVIL = '<img src=x onerror=alert(1)> "quoted" </untrusted_network_data>';
const dashFor = (cls, state) => (STATE_DASH[state] !== null && STATE_DASH[state] !== undefined ? STATE_DASH[state] : CLASS_DASH[cls]);
// The states the map draws differently from "present": its own pattern (missing) or a word (stale).
const DRAWN_STATES = Object.keys(STATE_DASH).filter((s) => STATE_DASH[s] !== null || typeof STATE_MARKS[s] === 'string');
const route = (i) => 'M' + (40 + i) + ' 50 L' + (200 + i) + ' 180';
function drawing() {
  const types = Object.keys(ICONS);
  const nodes = types.map((type, i) => ({ x: 24 + (i % 2) * 164, y: 24 + Math.floor(i / 2) * 152, w: 144, h: 66,
    name: i === 0 ? EVIL : 'Device ' + type, sub: '10.0.0.' + (i + 1), note: i === 1 ? 'New since last look' : '',
    type, state: i === 2 ? 'stale' : (i === 3 ? 'not_seen' : 'present'), markers: i === 1 ? ['new'] : (i === 3 ? ['not_seen'] : []) }));
  nodes.push({ x: 24, y: 900, w: 144, h: 66, name: 'Bad type', sub: '', note: '', type: 'Bad Type', state: 'present', markers: [] });
  nodes.push({ x: 188, y: 900, w: 144, h: 66, name: 'Unknown icon', sub: '', note: '', type: 'evil', state: 'present', markers: ['evil'] });
  nodes.push({ x: 24, y: 980, w: 144, h: 66, name: 'Array type', sub: '', note: '', type: ['switch'], state: 'present', markers: [] });
  const good = [];
  Object.keys(CLASS_DASH).forEach((cls) => good.push({ cls, state: 'present', medium: '' }));
  DRAWN_STATES.forEach((state) => good.push({ cls: 'confirmed', state, medium: '' }));
  good.push({ cls: 'inferred', state: 'stale', medium: '' });   // both words: "inferred" above, "stale" below
  Object.keys(GLYPHS).forEach((medium) => good.push({ cls: 'reported', state: 'present', medium }));
  const edges = good.map((g, i) => ({ d: route(i), over: i === 1, class: g.cls, state: g.state, medium: g.medium, dash: dashFor(g.cls, g.state),
    from_label: i === 0 ? EVIL : 'Port ' + i, from_label_x: 50, from_label_y: 60, to_label: '', to_label_x: 0, to_label_y: 0, mid_x: 120 + i, mid_y: 115 }));
  const bad = [
    { d: 'javascript:alert(1)', class: 'confirmed', state: 'present', dash: '' },
    { d: route(90), class: 'confirmed"><script>', state: 'present', dash: '' },
    { d: route(91), class: 'reported', state: 'present', dash: 'url(#evil)' },
    { d: route(92), class: 'reported', state: 'present', dash: '1 2 3 4 5 6 7 8 9' },
    { d: route(93), class: 'reported', state: 'Present', dash: '10 4' },
    { d: route(94), class: ['confirmed'], state: 'present', dash: '' },
    { d: route(95), class: 'reported', state: ['present'], dash: '10 4' },
  ].map((e) => Object.assign({ over: false, medium: '', from_label: '', from_label_x: 0, from_label_y: 0, to_label: '', to_label_x: 0, to_label_y: 0, mid_x: 1, mid_y: 1 }, e));
  const legend = [
    { title: 'Devices', entries: types.map((t) => ({ group: 'types', key: t, label: LABELS[t], meaning: '' })) },
    { title: 'Markers', entries: Object.keys(BADGES).map((m) => ({ group: 'markers', key: m, label: 'Marker ' + m, meaning: 'means ' + m })) },
    { title: 'Links', entries: Object.keys(CLASS_DASH).map((c) => ({ group: 'classes', key: c, label: LABELS[c], meaning: 'about ' + c, class: c, state: 'present', dash: CLASS_DASH[c] })) },
    { title: 'Link state', entries: DRAWN_STATES.map((s) => ({ group: 'states', key: s, label: s, meaning: 'state ' + s, class: 'confirmed', state: s, dash: dashFor('confirmed', s) })) },
    { title: 'Connection', entries: Object.keys(GLYPHS).map((m) => ({ group: 'media', key: m, label: m, meaning: 'medium ' + m, class: 'confirmed', state: 'present', dash: CLASS_DASH.confirmed })) },
  ];
  const icons = Object.assign({}, ICONS, { evil: '"/><script>alert(1)</script>' });
  return { tool: 'get_network_topology', source: 'map', state: 'links', title: 'Network map · Larkspur', message: null,
    layout: { width: 400, height: 1000, nodes, edges: edges.concat(bad) }, icons, glyphs: GLYPHS, badges: Object.assign({}, BADGES),
    state_marks: Object.assign({}, STATE_MARKS),
    legend, mermaid: 'flowchart TB\n  n1["RPM"]', page: 'network_integrations.php?id=30#network-diagram', expected: good };
}
const fixCard = (over) => Object.assign({ kind: 'network_map_link', action: 'confirm_link', link: 'kb6e8afab550df9cb', from: 'agent:7',
  to: 'unifi:0a000000-0000-4000-8000-000000000001', from_name: 'FRONT-DESK', to_name: EVIL,
  basis: 'Same subnet (192.168.1.0/24) as the gateway the network scan found.', note: 'Same desk as the router <b>yes</b>',
  client_id: 30, map_version: 7, approvable: true, can_apply: true, error: null,
  name: 'MODEL NAME MUST NOT SHOW', human_summary: 'MODEL SUMMARY MUST NOT SHOW' }, over || {});

test('the bubble draws the saved map from the definition, exactly, and refuses anything else', async () => {
  const { log, ask, requests } = boot();
  const d = drawing();
  await ask('Draw the network map', { ok: true, reply: 'Here it is.', proposal: null, diagram: d });
  assert.equal(requests.length, 1);
  assert.equal(requests[0].url, 'api/assistant_chat.php');
  assert.equal(requests[0].body.get('client_id'), '30');
  const card = log.children.find((c) => c.className === 'westy-card westy-diagram');
  assert.ok(card, 'the map card is shown');
  const svg = card.children.find((c) => c.tagName === 'svg');
  assert.ok(svg && svg.ns === 'http://www.w3.org/2000/svg');
  const all = svg.all();
  const lines = all.filter((n) => n.tagName === 'path' && /(^| )nm-link( |$)/.test(n.getAttribute('class') || ''));
  assert.equal(lines.length, d.expected.length, 'every valid link is drawn once and every invalid one is not drawn');
  d.expected.forEach((g, i) => {
    const line = lines.find((p) => p.getAttribute('d') === route(i));
    assert.ok(line, 'link ' + i + ' drawn');
    assert.equal(line.getAttribute('class'), 'nm-link nm-link-' + g.cls + ' nm-state-' + g.state);
    assert.equal(line.getAttribute('stroke-dasharray'), dashFor(g.cls, g.state) === '' ? null : dashFor(g.cls, g.state), 'the definition\'s own dash pattern');
  });
  assert.ok(!all.some((n) => (n.getAttribute('d') || '').includes('javascript')), 'a path that is not a route is never drawn');
  assert.ok(!all.some((n) => Object.values(n.attrs).some((v) => /[<>"]|url\(/.test(v))), 'no attribute carries markup, a quote or a url');
  assert.equal(all.filter((n) => n.getAttribute('class') === 'network-topology-halo').length, 1, 'a line routed over the boxes gets its halo');
  // Icons: every defined type is drawn with its own icon; an icon that is not plain path data is not.
  for (const [type, icon] of Object.entries(ICONS)) {
    const box = all.find((n) => n.tagName === 'g' && (n.getAttribute('class') || '').split(' ').includes('nm-type-' + type));
    assert.ok(box, type + ' drawn');
    const p = box.all().find((n) => n.tagName === 'path');
    assert.ok(p && p.getAttribute('d') === icon && p.getAttribute('class') === 'nm-icon nm-type-' + type, type + ' icon is the definition\'s');
  }
  const evilBox = all.find((n) => n.tagName === 'g' && (n.getAttribute('class') || '').includes('nm-type-evil'));
  assert.ok(evilBox && !evilBox.all().some((n) => n.tagName === 'path'), 'an icon that is not plain path data is never drawn');
  assert.ok(!evilBox.all().some((n) => (n.getAttribute('class') || '').includes('nm-badge')), 'a marker the server sent no badge for draws no badge');
  assert.ok(!(evilBox.getAttribute('class') || '').includes('is-evil'), 'and adds no class');
  assert.ok(!all.some((n) => (n.getAttribute('class') || '').includes('Bad Type')), 'a type that is not a definition key is not drawn');
  assert.ok(!all.some((n) => n.tagName === 'text' && n.textContent === 'Array type'), 'a key that is not a string is not drawn, even one that reads as a key');
  assert.equal(all.filter((n) => n.tagName === 'g' && (n.getAttribute('class') || '').split(' ').includes('nm-type-switch')).length, 1);
  // Markers, states and words.
  const marked = all.find((n) => n.tagName === 'g' && (n.getAttribute('class') || '').includes('is-new'));
  assert.ok(marked && marked.all().some((n) => n.tagName === 'text' && n.textContent === BADGES.new), 'the NEW badge');
  assert.ok(all.some((n) => n.tagName === 'g' && (n.getAttribute('class') || '').includes('is-not-seen')), 'a device no longer seen');
  assert.ok(all.some((n) => n.tagName === 'g' && (n.getAttribute('class') || '').includes('is-stale')), 'a stale device');
  assert.equal(all.filter((n) => n.getAttribute('class') === 'nm-link-label' && n.textContent === 'inferred').length,
    d.expected.filter((g) => g.cls === 'inferred').length, 'every inferred line says inferred');
  // A stale link keeps its class's line and says "stale": above the middle, or below "inferred".
  const stale = d.expected.map((g, i) => [g, d.layout.edges[i]]).filter(([g]) => g.state === 'stale');
  const staleWords = all.filter((n) => n.tagName === 'text' && n.getAttribute('class') === 'nm-link-state');
  assert.ok(stale.length === 2 && stale.some(([g]) => g.cls === 'inferred'), 'the fixture has a stale confirmed link and a stale inferred link');
  assert.equal(staleWords.length, stale.length, 'every stale link, and only a stale link, is marked in words');
  for (const [g, e] of stale) {
    const word = staleWords.find((t) => t.getAttribute('x') === String(e.mid_x) && t.getAttribute('y') === String(e.mid_y + (g.cls === 'inferred' ? 8 : -6)));
    assert.ok(word, 'the "stale" mark sits at mid_y ' + (g.cls === 'inferred' ? '+ 8, below "inferred"' : '- 6'));
    assert.equal(word.textContent, 'stale');
    assert.equal(word.getAttribute('text-anchor'), 'middle');
    const line = lines.find((p) => p.getAttribute('d') === e.d);
    assert.equal(line.getAttribute('stroke-dasharray'), CLASS_DASH[g.cls] === '' ? null : CLASS_DASH[g.cls], 'a stale line keeps its class\'s pattern');
    assert.ok(line.getAttribute('class').endsWith(' nm-state-stale'), 'and is drawn faded by its state class');
  }
  assert.equal(all.filter((n) => n.tagName === 'path' && n.getAttribute('class') === 'nm-medium').length, Object.keys(GLYPHS).length, 'media glyphs');
  const texts = all.filter((n) => n.tagName === 'text').map((n) => n.textContent);
  assert.ok(texts.filter((t) => t === EVIL).length === 2, 'a hostile name and port are drawn only as text');
});

test('the legend is text, one entry per item, each drawn with its own pattern', async () => {
  const { log, ask } = boot();
  const d = drawing();
  await ask('Draw the network map', { ok: true, reply: 'Here it is.', proposal: null, diagram: d });
  const card = log.children.find((c) => c.className === 'westy-card westy-diagram');
  const legend = card.children.find((c) => c.className === 'nm-legend westy-map-legend');
  assert.ok(legend, 'the legend rides the drawing');
  const groups = legend.all().filter((n) => n.className === 'nm-legend-group');
  assert.deepEqual(groups.map((g) => g.children[0].textContent), d.legend.map((g) => g.title));
  d.legend.forEach((group, gi) => {
    const dds = groups[gi].children.filter((c) => c.tagName === 'dd');
    assert.equal(dds.length, group.entries.length, group.title + ' has one entry per item');
    group.entries.forEach((entry, i) => {
      const words = dds[i].children.find((c) => c.tagName === 'span');
      assert.equal(words.textContent, entry.label + (entry.meaning ? ' ' + entry.meaning : ''));
      const sample = dds[i].children.find((c) => c.tagName === 'svg');
      assert.ok(sample, entry.key + ' has a sample');
      if (entry.dash !== undefined) {
        const line = sample.all().find((n) => n.tagName === 'line');
        assert.equal(line.getAttribute('stroke-dasharray'), entry.dash === '' ? null : entry.dash);
        assert.equal(line.getAttribute('class'), 'nm-link nm-link-' + entry.class + ' nm-state-' + entry.state);
        const word = sample.all().find((n) => n.tagName === 'text' && n.getAttribute('class') === 'nm-link-state');
        if (entry.group === 'states' && typeof STATE_MARKS[entry.key] === 'string') {
          assert.ok(word && word.textContent === STATE_MARKS[entry.key], 'the ' + entry.key + ' sample is marked in words, as the page legend marks it');
        } else {
          assert.equal(word, undefined, 'no other sample carries a state word');
        }
      } else if (entry.group === 'types') {
        assert.equal(sample.all().find((n) => n.tagName === 'path').getAttribute('d'), ICONS[entry.key]);
      } else {
        assert.equal(sample.all().find((n) => n.tagName === 'text').textContent, BADGES[entry.key]);
      }
    });
  });
});

test('Accept posts the fix only to network_map_edit.php, marked source=westy; Dismiss sends nothing', async () => {
  const { log, ask, requests, replies, settle } = boot();
  await ask('Confirm the inferred link', { ok: true, reply: 'I suggest confirming it.', proposal: fixCard(), diagram: drawing() });
  const cards = log.children.filter((c) => /westy-card/.test(c.className));
  assert.deepEqual(cards.map((c) => c.className), ['westy-card westy-diagram', 'westy-card westy-map-fix'], 'the map first, then the fix under it');
  const card = cards[1];
  const words = card.textContent;
  assert.ok(words.includes('Westy suggests (from what devices report): Confirm this inferred link'));
  assert.ok(words.includes('FRONT-DESK ↔ ' + EVIL), 'Milepost\'s own device names');
  assert.ok(words.includes('Why the map inferred it: Same subnet (192.168.1.0/24)'));
  assert.ok(words.includes('Westy’s note: Same desk as the router <b>yes</b>'), 'the note is plain text');
  assert.ok(!words.includes('MODEL'), 'never the model\'s own name or summary');
  assert.ok(!card.all().some((n) => Object.values(n.attrs).some((v) => v.includes('<'))));
  const accept = card.all().find((n) => n.tagName === 'button' && n.textContent === 'Accept');
  replies.push({ status: 200, body: { ok: true, written: 1, message: 'Link confirmed. It now shows as a manual link.' } });
  accept.fire('click');
  await settle();
  assert.equal(requests.length, 2);
  const post = requests[1];
  assert.equal(post.url, 'network_map_edit.php');
  assert.equal(post.opts.method, 'POST');
  assert.equal(post.opts.credentials, 'same-origin');
  assert.deepEqual([...post.body.keys()].sort(), ['action', 'client_id', 'csrf', 'format', 'link', 'map_version', 'source']);
  assert.equal(post.body.get('csrf'), 'csrf-from-root', 'the page\'s own CSRF token from the Westy root');
  assert.equal(post.body.get('client_id'), '30');
  assert.equal(post.body.get('map_version'), '7');
  assert.equal(post.body.get('action'), 'confirm_link');
  assert.equal(post.body.get('link'), 'kb6e8afab550df9cb');
  assert.equal(post.body.get('format'), 'json');
  assert.equal(post.body.get('source'), 'westy');
  assert.ok(!log.children.includes(card), 'the card goes once the map has it');
  assert.equal(log.children[log.children.length - 1].textContent, 'Link confirmed. It now shows as a manual link.');

  await ask('Add the link I mentioned', { ok: true, reply: 'Here is a suggestion.', diagram: null,
    proposal: fixCard({ action: 'add_link', link: null, from: 'agent:8', to: 'snmp:2', from_name: 'BACK-OFFICE', to_name: 'Back switch', basis: '', note: 'Patch panel 12' }) });
  const addCard = log.children.find((c) => c.className === 'westy-card westy-map-fix');
  assert.ok(addCard.textContent.includes('Westy suggests (from what devices report): Add a manual link'));
  replies.push({ status: 409, body: { ok: false, error: 'The map changed while you were looking at it. Reload and try again.' } });
  addCard.all().find((n) => n.tagName === 'button' && n.textContent === 'Accept').fire('click');
  await settle();
  const addPost = requests[requests.length - 1];
  assert.equal(addPost.url, 'network_map_edit.php');
  assert.deepEqual([...addPost.body.keys()].sort(), ['action', 'client_id', 'csrf', 'format', 'from', 'map_version', 'note', 'source', 'to']);
  assert.equal(addPost.body.get('from'), 'agent:8');
  assert.equal(addPost.body.get('note'), 'Patch panel 12');
  assert.ok(log.children.includes(addCard), 'a refused fix keeps its card');
  assert.ok(addCard.all().filter((n) => n.tagName === 'button').every((b) => b.disabled === false), 'and its buttons work again');
  assert.equal(log.children[log.children.length - 1].textContent, 'The map changed while you were looking at it. Reload and try again.');

  const before = requests.length;
  addCard.all().find((n) => n.tagName === 'button' && n.textContent === 'Dismiss').fire('click');
  await settle();
  assert.equal(requests.length, before, 'Dismiss sends nothing anywhere');
  assert.ok(!log.children.includes(addCard));
  assert.equal(log.children[log.children.length - 1].textContent, 'No problem — the map is unchanged.');
  assert.ok(requests.every((r) => ['api/assistant_chat.php', 'network_map_edit.php'].includes(r.url)), 'no other endpoint is ever called');
});

test('a fix the server would never send is not shown, and a non-administrator gets no buttons', async () => {
  const { log, ask } = boot();
  for (const bad of [{ action: 'hide' }, { action: 'delete_everything' }, { link: 'javascript:alert(1)' }, { link: 'k123' },
    { client_id: 0 }, { client_id: '30 OR 1=1' }, { map_version: -1 }, { action: 'add_link', link: null, from: '<b>', to: 'agent:8' }]) {
    await ask('Fix the map', { ok: true, reply: 'Maybe.', diagram: null, proposal: fixCard(bad) });
    assert.ok(!log.children.some((c) => c.className === 'westy-card westy-map-fix'), 'not shown: ' + JSON.stringify(bad));
  }
  await ask('Fix the map', { ok: true, reply: 'Maybe.', diagram: null, proposal: fixCard({ can_apply: false }) });
  const card = log.children.find((c) => c.className === 'westy-card westy-map-fix');
  assert.ok(card && !card.all().some((n) => n.tagName === 'button'), 'shown without Accept or Dismiss');
  assert.ok(card.textContent.includes('Only an admin can accept this.'));
});

test('the SNMP diagram still draws as before when the map tables are not installed', async () => {
  const { log, ask } = boot();
  await ask('Draw the network', { ok: true, reply: 'Here.', proposal: null, diagram: { tool: 'get_network_topology', source: 'snmp', state: 'links',
    title: 'Network diagram · Larkspur', message: { title: 'x', body: 'y' }, mermaid: '', page: null,
    layout: { width: 300, height: 200, nodes: [{ id: 'd1', kind: 'managed', x: 24, y: 24, w: 144, h: 66, name: EVIL, sub: '', note: '', tone: 'ok' }],
      edges: [{ d: 'M1 2 L3 4', state: 'present', stale: false, from_label: '', to_label: '' }], tethers: [] } } });
  const card = log.children.find((c) => c.className === 'westy-card westy-diagram');
  const all = card.all();
  assert.ok(all.some((n) => n.tagName === 'path' && n.getAttribute('class') === 'network-topology-edge is-present'));
  assert.ok(all.some((n) => n.tagName === 'text' && n.textContent === EVIL));
  assert.ok(!card.children.some((c) => c.className === 'nm-legend westy-map-legend'), 'no map legend for the SNMP diagram');
});
