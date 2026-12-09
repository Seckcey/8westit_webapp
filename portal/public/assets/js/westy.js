/* Milepost — Phase 6 build 6.0c + 6.2b + 6.2c: Westy chat bubble with policy & schedule drafts.
 * Advise-only on the chat call; the ONLY network calls this file makes are
 * POST api/assistant_chat.php (advice + an optional draft), POST api/assistant_apply.php
 * (the human's OWN approval click) and POST network_map_edit.php (an administrator's OWN
 * Accept on a network map fix Westy suggested). No secrets. The only thing stored is the SAME
 * bounded {q,a} history already sent back as context, mirrored to per-tab sessionStorage so the
 * chat survives navigation (see the persistence block below); approvable draft and map-fix cards
 * are never stored. Westy never acts on its own: a draft is saved ONLY when the human clicks
 * Approve & save / Save as draft, a map fix ONLY when an administrator clicks Accept, and the
 * server re-validates everything. */
(function () {
  'use strict';
  var root = document.getElementById('westy-root');
  if (!root) return;
  var bubble = document.getElementById('westy-bubble');
  var panel = document.getElementById('westy-panel');
  var closeBtn = document.getElementById('westy-close');
  var log = document.getElementById('westy-log');
  var form = document.getElementById('westy-form');
  var input = document.getElementById('westy-input');
  var sendBtn = document.getElementById('westy-send');
  var history = [];   // [{q,a}] — capped at 6; mirrored to sessionStorage so it survives navigation
  var busy = false;

  /* ── per-tab transcript persistence ───────────────────────────────────────────
   * The bubble re-renders from layout_footer on EVERY page, so following any link used to wipe the
   * conversation mid-troubleshoot. We mirror ONLY the bounded {q,a} pairs that are already sent back
   * to the server as context — nothing new is retained that the page didn't already hold.
   *   • sessionStorage, never localStorage: the transcript dies with the tab rather than outliving
   *     the shift on a shared technician workstation.
   *   • keyed by user id: a second sign-in on the same tab cannot inherit the previous operator's chat.
   *   • draft/proposal CARDS are deliberately NOT restored — an approvable plan that survived a
   *     navigation invites approving something stale, which is a far worse failure than losing the
   *     card. Re-ask and Westy re-drafts it against current data.
   * The server still records message LENGTHS only, never content. */
  var STORE = 'mp.westy.' + (root.getAttribute('data-uid') || '0');

  function save() {
    try { sessionStorage.setItem(STORE, JSON.stringify({ open: !panel.hidden, h: history.slice(-6) })); }
    catch (e) {}      // private mode / quota / disabled storage → chat simply behaves as before
  }

  function addHelpSources(message, sources) {
    if (!Array.isArray(sources) || !sources.length) return;
    var list = document.createElement('ul');
    sources.forEach(function (source) {
      if (!source || typeof source.title !== 'string') return;
      var item = document.createElement('li');
      if (typeof source.href === 'string' && (source.href === 'westy.php#westy-runbooks' ||
          /^help\.php#[a-z][a-z0-9-]{0,63}$/.test(source.href))) {
        var link = document.createElement('a');
        link.className = 'westy-card-link';
        link.setAttribute('href', source.href);
        link.textContent = source.title;
        item.appendChild(link);
        var page = source.page;
        if (page && typeof page.title === 'string' && typeof page.href === 'string' &&
            /^[a-z][a-z0-9_-]*\.php(#[a-z][a-z0-9-]{0,63})?$/.test(page.href)) {
          var pageLink = document.createElement('a');
          pageLink.className = 'westy-card-link';
          pageLink.setAttribute('href', page.href);
          pageLink.textContent = 'Open ' + page.title;
          item.appendChild(document.createElement('br'));
          item.appendChild(pageLink);
        }
      } else {
        item.textContent = source.title;
      }
      list.appendChild(item);
    });
    if (!list.children.length) return;
    var guides = cardLine('westy-help-sources small muted', 'Related guides');
    guides.appendChild(list);
    message.appendChild(guides);
  }

  function addMsg(who, text, saved, sources) {
    var div = document.createElement('div');
    div.className = 'westy-msg westy-' + who + (saved ? ' westy-saved' : '');
    div.textContent = text;
    addHelpSources(div, sources);
    log.appendChild(div);
    log.scrollTop = log.scrollHeight;
  }

  function setOpen(open) {
    panel.hidden = !open;
    bubble.setAttribute('aria-expanded', open ? 'true' : 'false');
    if (open && !log.children.length) {
      addMsg('westy', "Hi! I'm Westy. Ask me how to use Milepost — or tell me what to watch, and I'll draft the settings for you to approve.");
    }
    // preventScroll: restoring an open panel on page load must never move the page (the panel is
    // position:fixed, but a focus() without this hint can still yank the document on some browsers).
    if (open) { try { input.focus({ preventScroll: true }); } catch (e) { input.focus(); } }
    save();
  }

  bubble.addEventListener('click', function () { setOpen(panel.hidden); });
  closeBtn.addEventListener('click', function () { setOpen(false); });

  /* Rebuild the visible transcript from the stored pairs, then reopen if it was open. Runs before
   * any greeting so a restored chat never gets a duplicate "Hi! I'm Westy". */
  (function restore() {
    var raw = null;
    try { raw = sessionStorage.getItem(STORE); } catch (e) { return; }
    if (!raw) return;
    var st = null;
    try { st = JSON.parse(raw); } catch (e) { return; }
    if (!st || !Array.isArray(st.h)) return;
    history = st.h.filter(function (p) { return p && typeof p.q === 'string' && typeof p.a === 'string'; }).slice(-6);
    for (var i = 0; i < history.length; i++) { addMsg('me', history[i].q); addMsg('westy', history[i].a); }
    if (st.open) setOpen(true);
  })();

  /* Signing out must not leave a transcript for the next person at this machine. Capture phase so it
   * still runs when the click is on a child of the link, and it fires before the navigation. */
  document.addEventListener('click', function (ev) {
    var t = ev.target;
    if (t && t.closest && t.closest('a[href*="logout.php"]')) {
      try { sessionStorage.removeItem(STORE); } catch (e) {}
    }
  }, true);

  /* ── 6.2b plan card ───────────────────────────────────────────────────────── */

  function cardLine(cls, text) {
    var d = document.createElement('div');
    d.className = cls;
    d.textContent = text;
    return d;
  }

  /* ── Network map card (get_network_topology) ─────────────────────────────────────
   * Milepost computes the layout, the line patterns, the icons and the legend; this only draws them.
   * Every string goes in through textContent; every number, path, icon drawing, dash pattern and
   * class name is checked first; every element is made with createElementNS or createElement. So
   * device-reported names never become markup. */
  var SVG_NS = 'http://www.w3.org/2000/svg';
  var PATH_RE = /^M-?[0-9.]+ -?[0-9.]+ (?:L|Q-?[0-9.]+ -?[0-9.]+ )-?[0-9.]+ -?[0-9.]+$/;
  // An icon or glyph drawing from network_map_types.php: SVG path commands and numbers, nothing else.
  var ICON_RE = /^[MmLlHhVvCcSsQqTtAaZz0-9 .,\-]{1,400}$/;
  // A dash pattern from network_map_link_dash(): empty (a solid line) or up to eight small numbers.
  var DASH_RE = /^(?:[0-9]{1,2}(?:\.[0-9])?(?: [0-9]{1,2}(?:\.[0-9])?){0,7})?$/;
  // A key from the map's one definition (device type, link class, state, medium, marker, legend group).
  var KEY_RE = /^[a-z][a-z_]{0,23}$/;
  function num(v) { return typeof v === 'number' && isFinite(v) ? String(v) : null; }
  function own(obj, key) {
    return obj && typeof obj === 'object' && Object.prototype.hasOwnProperty.call(obj, key) && typeof obj[key] === 'string' ? obj[key] : null;
  }
  function isKey(v) { return typeof v === 'string' && KEY_RE.test(v); }
  function svgEl(name, attrs) {
    var el = document.createElementNS(SVG_NS, name);
    for (var k in attrs) {
      if (!Object.prototype.hasOwnProperty.call(attrs, k)) continue;
      if (attrs[k] === null || attrs[k] === undefined) return null;
      el.setAttribute(k, attrs[k]);
    }
    return el;
  }
  function drawDiagram(layout, title) {
    var w = num(layout.width), h = num(layout.height);
    if (!w || !h || !Array.isArray(layout.nodes)) return null;
    var svg = svgEl('svg', { viewBox: '0 0 ' + w + ' ' + h, role: 'img', 'class': 'network-topology-svg westy-diagram-svg' });
    var t = document.createElementNS(SVG_NS, 'title');
    t.textContent = title;
    svg.appendChild(t);
    function lines(items, cls) {
      (Array.isArray(items) ? items : []).forEach(function (it) {
        if (!it || typeof it.d !== 'string' || !PATH_RE.test(it.d)) return;
        var c = cls + (it.state === 'missing' ? ' is-missing' : (cls === 'network-topology-edge' ? ' is-present' : ''))
          + (it.stale === true ? ' is-stale' : '');
        var p = svgEl('path', { d: it.d, 'class': c });
        if (p) svg.appendChild(p);
      });
    }
    lines(layout.tethers, 'network-topology-tether');
    lines(layout.edges, 'network-topology-edge');
    layout.nodes.forEach(function (n) {
      if (!n) return;
      var tone = n.kind === 'unmanaged' ? 'unmanaged' : (/^(ok|warn|muted)$/.test(n.tone) ? n.tone : 'ok');
      var g = svgEl('g', { 'class': 'network-topology-node is-' + tone });
      var box = svgEl('rect', { x: num(n.x), y: num(n.y), width: num(n.w), height: num(n.h), rx: '10', 'class': 'network-topology-node-box' });
      if (!g || !box) return;
      g.appendChild(box);
      [['name', 22, 'network-topology-node-name'], ['sub', 39, 'network-topology-node-sub'], ['note', 55, 'network-topology-node-note']].forEach(function (row) {
        if (typeof n[row[0]] !== 'string' || n[row[0]] === '' || typeof n.x !== 'number' || typeof n.y !== 'number') return;
        var tx = svgEl('text', { x: num(n.x + 12), y: num(n.y + row[1]), 'class': row[2] });
        if (!tx) return;
        tx.textContent = n[row[0]];
        g.appendChild(tx);
      });
      svg.appendChild(g);
    });
    (Array.isArray(layout.edges) ? layout.edges : []).forEach(function (e) {
      [['from_label', 'from_label_x', 'from_label_y'], ['to_label', 'to_label_x', 'to_label_y']].forEach(function (k) {
        if (!e || typeof e[k[0]] !== 'string' || e[k[0]] === '') return;
        var tx = svgEl('text', { x: num(e[k[1]]), y: num(e[k[2]]), 'text-anchor': 'middle', 'class': 'network-topology-port' });
        if (!tx) return;
        tx.textContent = e[k[0]];
        svg.appendChild(tx);
      });
    });
    return svg;
  }
  // One icon or glyph from the definition, drawn in its own 16-unit box, or null if the drawing is not plain path data.
  function iconEl(pathData, x, y, size, cls) {
    if (typeof pathData !== 'string' || !ICON_RE.test(pathData)) return null;
    var box = svgEl('svg', { x: num(x), y: num(y), width: String(size), height: String(size), viewBox: '0 0 16 16', 'aria-hidden': 'true' });
    var p = svgEl('path', { d: pathData, 'class': cls });
    if (!box || !p) return null;
    box.appendChild(p);
    return box;
  }
  // A link's line: its class and state as class names and its dash pattern, each checked, or null.
  function linkAttrs(it, geometry) {
    if (!it || !isKey(it['class']) || !isKey(it.state) || typeof it.dash !== 'string' || !DASH_RE.test(it.dash)) return null;
    geometry['class'] = 'nm-link nm-link-' + it['class'] + ' nm-state-' + it.state;
    if (it.dash !== '') geometry['stroke-dasharray'] = it.dash;
    return geometry;
  }
  // The saved map, drawn as the page draws its narrow view: lines, device boxes with icons and badges, then marks.
  function drawMapDiagram(d, title) {
    var layout = d.layout;
    var w = num(layout.width), h = num(layout.height);
    if (!w || !h || !Array.isArray(layout.nodes)) return null;
    var svg = svgEl('svg', { viewBox: '0 0 ' + w + ' ' + h, role: 'img', 'class': 'network-topology-svg nm-svg westy-diagram-svg' });
    var t = document.createElementNS(SVG_NS, 'title');
    t.textContent = title;
    svg.appendChild(t);
    var edges = Array.isArray(layout.edges) ? layout.edges : [];
    function lines(over) {
      edges.forEach(function (e) {
        if (!e || (e.over === true) !== over || typeof e.d !== 'string' || !PATH_RE.test(e.d)) return;
        var attrs = linkAttrs(e, { d: e.d });
        if (!attrs) return;
        if (over) { var halo = svgEl('path', { d: e.d, 'class': 'network-topology-halo' }); if (halo) svg.appendChild(halo); }
        var p = svgEl('path', attrs);
        if (p) svg.appendChild(p);
      });
    }
    lines(false);
    layout.nodes.forEach(function (n) {
      if (!n || !isKey(n.type) || !isKey(n.state)) return;
      if (num(n.x) === null || num(n.y) === null || num(n.w) === null || num(n.h) === null) return;
      var markers = (Array.isArray(n.markers) ? n.markers : []).filter(function (m) {
        return isKey(m) && own(d.badges, m) !== null;
      });
      var cls = 'nm-node nm-type-' + n.type + (n.state === 'stale' ? ' is-stale' : '');
      markers.forEach(function (m) { cls += ' is-' + m.replace(/_/g, '-'); });
      var g = svgEl('g', { 'class': cls });
      var box = svgEl('rect', { x: num(n.x), y: num(n.y), width: num(n.w), height: num(n.h), rx: '10', 'class': 'nm-node-box' });
      if (!g || !box) return;
      g.appendChild(box);
      var icon = iconEl(own(d.icons, n.type), n.x + 10, n.y + 9, 16, 'nm-icon nm-type-' + n.type);
      if (icon) g.appendChild(icon);
      [['name', 32, 22, 'network-topology-node-name'], ['sub', 12, 40, 'network-topology-node-sub'], ['note', 12, 56, 'network-topology-node-note']].forEach(function (row) {
        if (typeof n[row[0]] !== 'string' || n[row[0]] === '') return;
        var tx = svgEl('text', { x: num(n.x + row[1]), y: num(n.y + row[2]), 'class': row[3] });
        if (!tx) return;
        tx.textContent = n[row[0]];
        g.appendChild(tx);
      });
      markers.forEach(function (m) {
        var badge = svgEl('rect', { x: num(n.x + n.w - 46), y: num(n.y - 8), width: '40', height: '16', rx: '4', 'class': 'nm-badge nm-marker-' + m });
        var label = svgEl('text', { x: num(n.x + n.w - 26), y: num(n.y + 4), 'text-anchor': 'middle', 'class': 'nm-badge-text' });
        if (!badge || !label) return;
        label.textContent = own(d.badges, m);
        g.appendChild(badge);
        g.appendChild(label);
      });
      svg.appendChild(g);
    });
    lines(true);
    edges.forEach(function (e) {
      if (!e || typeof e.d !== 'string' || !PATH_RE.test(e.d) || !linkAttrs(e, {})) return;
      [['from_label', 'from_label_x', 'from_label_y'], ['to_label', 'to_label_x', 'to_label_y']].forEach(function (k) {
        if (typeof e[k[0]] !== 'string' || e[k[0]] === '') return;
        var tx = svgEl('text', { x: num(e[k[1]]), y: num(e[k[2]]), 'text-anchor': 'middle', 'class': 'network-topology-port' });
        if (!tx) return;
        tx.textContent = e[k[0]];
        svg.appendChild(tx);
      });
      if (num(e.mid_x) === null || num(e.mid_y) === null) return;
      if (e['class'] === 'inferred') {
        var word = svgEl('text', { x: num(e.mid_x), y: num(e.mid_y - 6), 'text-anchor': 'middle', 'class': 'nm-link-label' });
        if (word) { word.textContent = 'inferred'; svg.appendChild(word); }
      }
      // A stale link keeps its class's line, drawn faded, and is marked in words ("stale"), below
      // "inferred" when the link has both, exactly as the page marks it.
      var mark = own(d.state_marks, e.state);
      if (mark !== null) {
        var stateWord = svgEl('text', { x: num(e.mid_x), y: num(e.mid_y + (e['class'] === 'inferred' ? 8 : -6)), 'text-anchor': 'middle', 'class': 'nm-link-state' });
        if (stateWord) { stateWord.textContent = mark; svg.appendChild(stateWord); }
      }
      if (isKey(e.medium)) {
        var glyph = iconEl(own(d.glyphs, e.medium), e.mid_x - 7, e.mid_y - 7, 14, 'nm-medium');
        if (glyph) svg.appendChild(glyph);
      }
    });
    return svg;
  }
  // One legend sample, drawn exactly as the map draws that entry.
  function legendSample(d, en) {
    if (en.group === 'types') {
      var iconBox = svgEl('svg', { viewBox: '0 0 18 18', width: '18', height: '18', 'class': 'nm-legend-sample is-icon', 'aria-hidden': 'true' });
      var icon = iconEl(own(d.icons, en.key), 1, 1, 16, 'nm-icon nm-type-' + en.key);
      if (!iconBox || !icon) return null;
      iconBox.appendChild(icon);
      return iconBox;
    }
    if (en.group === 'markers') {
      var badge = own(d.badges, en.key);
      var markBox = svgEl('svg', { viewBox: '0 0 40 18', width: '40', height: '18', 'class': 'nm-legend-sample is-marker', 'aria-hidden': 'true' });
      var rect = svgEl('rect', { x: '1', y: '1', width: '38', height: '16', rx: '4', 'class': 'nm-node-box nm-marker-' + en.key });
      var text = svgEl('text', { x: '20', y: '12.5', 'text-anchor': 'middle', 'class': 'nm-badge-text' });
      if (badge === null || !markBox || !rect || !text) return null;
      text.textContent = badge;
      markBox.appendChild(rect);
      markBox.appendChild(text);
      return markBox;
    }
    var attrs = linkAttrs(en, { x1: '2', y1: '9', x2: '38', y2: '9' });
    var lineBox = svgEl('svg', { viewBox: '0 0 40 18', width: '40', height: '18', 'class': 'nm-legend-sample is-line', 'aria-hidden': 'true' });
    var line = attrs ? svgEl('line', attrs) : null;
    if (!lineBox || !line) return null;
    lineBox.appendChild(line);
    if (en.group === 'media') {
      var glyph = iconEl(own(d.glyphs, en.key), 13, 1, 14, 'nm-medium');
      if (glyph) lineBox.appendChild(glyph);
    }
    var stateMark = en.group === 'states' ? own(d.state_marks, en.key) : null;
    if (stateMark !== null) {
      var markText = svgEl('text', { x: '20', y: '7', 'text-anchor': 'middle', 'class': 'nm-link-state' });
      if (markText) { markText.textContent = stateMark; lineBox.appendChild(markText); }
    }
    return lineBox;
  }
  // The legend for only what this map draws: a sample of each entry, then its name and meaning as text.
  function drawLegend(d) {
    if (!Array.isArray(d.legend) || !d.legend.length) return null;
    var wrap = document.createElement('div');
    wrap.className = 'nm-legend westy-map-legend';
    wrap.appendChild(cardLine('nm-legend-title', 'Legend'));
    var list = document.createElement('dl');
    list.className = 'nm-legend-list is-shown';
    d.legend.forEach(function (group) {
      if (!group || typeof group.title !== 'string' || !Array.isArray(group.entries)) return;
      var box = document.createElement('div');
      box.className = 'nm-legend-group';
      var dt = document.createElement('dt');
      dt.textContent = group.title;
      box.appendChild(dt);
      group.entries.forEach(function (en) {
        if (!en || !isKey(en.group) || !isKey(en.key) || typeof en.label !== 'string') return;
        var dd = document.createElement('dd');
        var sample = legendSample(d, en);
        if (sample) dd.appendChild(sample);
        var words = document.createElement('span');
        var name = document.createElement('strong');
        name.textContent = en.label;
        words.appendChild(name);
        if (typeof en.meaning === 'string' && en.meaning !== '') words.appendChild(document.createTextNode(' ' + en.meaning));
        dd.appendChild(words);
        box.appendChild(dd);
      });
      list.appendChild(box);
    });
    wrap.appendChild(list);
    return wrap;
  }
  function addDiagramCard(d) {
    var card = document.createElement('div');
    card.className = 'westy-card westy-diagram';
    var title = typeof d.title === 'string' ? d.title : 'Network diagram';
    card.appendChild(cardLine('westy-card-summary', title));
    if (d.state !== 'links' && d.message && typeof d.message.body === 'string') {
      card.appendChild(cardLine('westy-card-note', d.message.body));
    }
    var isMap = d.source === 'map';
    if (d.layout) {
      var svg = isMap ? drawMapDiagram(d, title) : drawDiagram(d.layout, title);
      if (svg) card.appendChild(svg);
    }
    if (isMap) {
      var legend = drawLegend(d);
      if (legend) card.appendChild(legend);
    }
    if (typeof d.mermaid === 'string' && d.mermaid !== '') {
      var det = document.createElement('details');
      det.className = 'westy-card-details';
      var sum = document.createElement('summary');
      sum.textContent = 'Diagram as Mermaid text';
      var pre = document.createElement('pre');
      pre.textContent = d.mermaid;
      det.appendChild(sum);
      det.appendChild(pre);
      card.appendChild(det);
    }
    if (typeof d.page === 'string' && /^network_integrations\.php\?id=[1-9][0-9]{0,9}#network-diagram$/.test(d.page)) {
      var a = document.createElement('a');
      a.href = d.page;
      a.className = 'westy-card-link';
      a.textContent = 'Open the full diagram';
      card.appendChild(a);
    }
    log.appendChild(card);
    log.scrollTop = log.scrollHeight;
  }

  /* ── Network map fix (proposal kind network_map_link) ──────────────────────────
   * Westy suggests; an administrator decides. The card shows Milepost's own device names and the
   * map's own reason, and Westy's note as plain text. Accept posts the fix to network_map_edit.php,
   * the same endpoint, checks and audit as the map's own buttons, marked source=westy. Dismiss sends
   * nothing anywhere. */
  var MAP_FIX_WORDS = {
    confirm_link: 'Confirm this inferred link',
    reject_link: 'Reject this inferred link',
    add_link: 'Add a manual link'
  };
  var MAP_ID_RE = /^[1-9][0-9]{0,9}$/;
  var MAP_LINK_RE = /^[km][0-9a-f]{16}$/;
  var MAP_NODE_RE = /^[a-z]{1,8}:[0-9a-z:._\-]{1,90}$/;

  function applyMapFix(card, prop, buttons) {
    for (var i = 0; i < buttons.length; i++) buttons[i].disabled = true;
    var body = new URLSearchParams();
    body.set('csrf', root.getAttribute('data-csrf') || '');
    body.set('client_id', String(prop.client_id));
    body.set('map_version', String(prop.map_version));
    body.set('action', prop.action);
    if (prop.action === 'add_link') {
      body.set('from', prop.from);
      body.set('to', prop.to);
      body.set('note', typeof prop.note === 'string' ? prop.note : '');
    } else {
      body.set('link', prop.link);
    }
    body.set('format', 'json');
    body.set('source', 'westy');
    fetch('network_map_edit.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded', 'Accept': 'application/json' },
      body: body.toString(),
      credentials: 'same-origin'
    }).then(function (r) {
      return r.json().then(function (j) { return { http: r.status, j: j }; },
        function () { return { http: r.status, j: null }; });
    }).then(function (res) {
      if (res.http === 200 && res.j && res.j.ok === true) {
        card.remove();
        addMsg('westy', typeof res.j.message === 'string' && res.j.message !== '' ? res.j.message : 'Saved on the map.');
        return;
      }
      for (var k = 0; k < buttons.length; k++) buttons[k].disabled = false;
      addMsg('westy', (res.j && typeof res.j.error === 'string') ? res.j.error : 'That did not save — try again in a minute.');
    }).catch(function () {
      for (var k = 0; k < buttons.length; k++) buttons[k].disabled = false;
      addMsg('westy', 'Westy could not reach Milepost — check your connection and try again.');
    });
  }

  function addMapFixCard(prop) {
    var words = Object.prototype.hasOwnProperty.call(MAP_FIX_WORDS, prop.action) ? MAP_FIX_WORDS[prop.action] : null;
    if (!words || !MAP_ID_RE.test(String(prop.client_id)) || !MAP_ID_RE.test(String(prop.map_version))) return;
    var isAdd = prop.action === 'add_link';
    if (isAdd ? !(MAP_NODE_RE.test(String(prop.from || '')) && MAP_NODE_RE.test(String(prop.to || ''))) : !MAP_LINK_RE.test(String(prop.link || ''))) return;
    var card = document.createElement('div');
    card.className = 'westy-card westy-map-fix';
    card.appendChild(cardLine('westy-card-summary', 'Westy suggests (from what devices report): ' + words));
    card.appendChild(cardLine('westy-card-name',
      (typeof prop.from_name === 'string' && prop.from_name ? prop.from_name : 'A device') + ' ↔ '
      + (typeof prop.to_name === 'string' && prop.to_name ? prop.to_name : 'a device')));
    if (typeof prop.basis === 'string' && prop.basis !== '') card.appendChild(cardLine('westy-card-scopes', 'Why the map inferred it: ' + prop.basis));
    if (typeof prop.note === 'string' && prop.note !== '') card.appendChild(cardLine('westy-card-scopes', 'Westy’s note: ' + prop.note));
    card.appendChild(cardLine('westy-card-note', isAdd
      ? 'Nothing changes until you accept. The link is drawn as added by a person, and Milepost never uses it for alerts or actions.'
      : 'Nothing changes until you accept. It changes only this map, never a device, job or alert.'));
    log.appendChild(card);
    if (prop.can_apply !== true) {
      card.appendChild(cardLine('westy-card-note', 'Only an admin can accept this.'));
      log.scrollTop = log.scrollHeight;
      return;
    }
    var row = document.createElement('div');
    row.className = 'westy-card-actions';
    var accept = document.createElement('button');
    accept.type = 'button';
    accept.className = 'btn-sm btn-primary';
    accept.textContent = 'Accept';
    var dismiss = document.createElement('button');
    dismiss.type = 'button';
    dismiss.className = 'btn-sm';
    dismiss.textContent = 'Dismiss';
    accept.addEventListener('click', function () { applyMapFix(card, prop, [accept, dismiss]); });
    dismiss.addEventListener('click', function () { card.remove(); addMsg('westy', 'No problem — the map is unchanged.'); });
    row.appendChild(accept);
    row.appendChild(dismiss);
    card.appendChild(row);
    log.scrollTop = log.scrollHeight;
  }

  function applyProposal(card, prop, mode, buttons) {
    for (var i = 0; i < buttons.length; i++) buttons[i].disabled = true;
    var body = new URLSearchParams();
    body.set('csrf', root.getAttribute('data-csrf') || '');
    body.set('mode', mode);
    var pj = {
      kind: prop.kind, name: prop.name, description: prop.description,
      human_summary: prop.human_summary,
      scopes: (prop.scopes || []).map(function (s) { return { type: s.type, id: s.id }; })
    };
    if (prop.kind === 'schedule' && prop.schedule) {
      pj.script_id = prop.schedule.script_id;
      pj.recurrence = prop.schedule.recurrence;
      pj.interval_min = prop.schedule.interval_min;
      pj.at_time = prop.schedule.at_time;
      pj.dow = prop.schedule.dow;
    } else if (prop.kind === 'automation' && prop.automation) {
      pj.script_id = prop.automation.script_id;
      pj.match_rule = prop.automation.match_rule;
      pj.match_severity = prop.automation.match_severity;
      pj.cooldown_min = prop.automation.cooldown_min;
      pj.max_per_day = prop.automation.max_per_day;
    } else if (prop.kind === 'alert_rule' && prop.alert_rule) {
      pj.thresholds = prop.alert_rule.thresholds;
    } else {
      pj.doc = prop.doc;
    }
    body.set('proposal', JSON.stringify(pj));
    if (prop.__globalConfirmed) body.set('confirm_global', '1');
    fetch('api/assistant_apply.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: body.toString(),
      credentials: 'same-origin'
    }).then(function (r) {
      return r.json().then(function (j) { return { http: r.status, j: j }; },
        function () { return { http: r.status, j: null }; });
    }).then(function (res) {
      if (res.http === 200 && res.j && res.j.ok) {
        card.remove();
        addMsg('westy', res.j.message || 'Saved.');
      } else {
        for (var i = 0; i < buttons.length; i++) buttons[i].disabled = false;
        addMsg('westy', (res.j && res.j.error) ? res.j.error : 'That did not save — try again in a minute.');
      }
    }).catch(function () {
      for (var i = 0; i < buttons.length; i++) buttons[i].disabled = false;
      addMsg('westy', 'Westy could not reach Milepost — check your connection and try again.');
    });
  }

  function addProposalCard(prop) {
    var isSchedule = prop.kind === 'schedule';
    var isAutomation = prop.kind === 'automation';
    var isAlertRule = prop.kind === 'alert_rule';
    var card = document.createElement('div');
    card.className = 'westy-card';

    card.appendChild(cardLine('westy-card-summary', prop.human_summary || ''));
    card.appendChild(cardLine('westy-card-name',
      (isSchedule ? 'Scheduled task: ' : isAutomation ? 'Alert-triggered fix: ' : isAlertRule ? 'Alert rule: ' : 'Policy: ') + (prop.name || '')));
    if ((isSchedule || isAutomation) && prop.script_label) {
      card.appendChild(cardLine('westy-card-scopes', 'Runs: ' + prop.script_label));
      if (prop.approval_label) card.appendChild(cardLine('westy-card-scopes', prop.approval_label));
    }
    if (isAutomation && prop.automation) {
      var when = 'When: an alert matching "' + (prop.automation.match_rule || '') + '" fires'
        + (prop.automation.match_severity && prop.automation.match_severity !== 'any'
           ? ' (' + prop.automation.match_severity + ' only)' : '')
        + ' — at most ' + (prop.automation.max_per_day || 0) + '×/day, '
        + (prop.automation.cooldown_min || 0) + '-minute cooldown';
      card.appendChild(cardLine('westy-card-scopes', when));
    }
    if (isAlertRule && prop.alert_rule && prop.alert_rule.thresholds) {
      // The thresholds in words (Phase 6.2c r3): which metric, the warn/page lines, the hold time.
      var thrLabels = {
        cpu: 'CPU', mem: 'Memory', disk_pct: 'Disk full', disk_free_gb: 'Disk free',
        disk_health: 'Disk health', svc_running: 'Service running',
        av_rtp_enabled: 'AV real-time protection', av_signature_age_days: 'AV signature age',
        custom_print_jobs_stuck: 'Print jobs stuck', custom_restart_overdue_days: 'Restart overdue',
        custom_component_cleanup_due: 'System drive cleanup due', custom_compact_os_due: 'Windows system compression due'
      };
      var thrUnits = { cpu: '%', mem: '%', disk_pct: '%', disk_free_gb: ' GB', av_signature_age_days: ' days', custom_print_jobs_stuck: ' jobs', custom_restart_overdue_days: ' days' };
      var opWord = function (op) { return ({ lt: 'below', lte: 'at most', gte: 'at least', eq: 'at' })[op] || 'over'; };
      var thresholdUnit = function (key, value) { return key === 'custom_print_jobs_stuck' && Number(value) === 1 ? ' job' : key === 'custom_restart_overdue_days' && Number(value) === 1 ? ' day' : (thrUnits[key] || ''); };
      var tks = Object.keys(prop.alert_rule.thresholds);
      for (var ti = 0; ti < tks.length; ti++) {
        var tk = tks[ti], tv = prop.alert_rule.thresholds[tk] || {}, parts = [];
        if (tv.warning !== null && tv.warning !== undefined) parts.push('warn ' + opWord(tv.op) + ' ' + tv.warning + thresholdUnit(tk, tv.warning));
        if (tv.critical !== null && tv.critical !== undefined) parts.push('page ' + opWord(tv.op) + ' ' + tv.critical + thresholdUnit(tk, tv.critical));
        var tLine = (thrLabels[tk] || tk) + ': ' + parts.join(', ');
        if (tv.for_min) tLine += ' — must hold ' + tv.for_min + ' minutes';
        card.appendChild(cardLine('westy-card-scopes', tLine));
      }
    }

    var labels = (prop.scopes || []).map(function (s) {
      return s.label || (s.type === 'global' ? 'Every device' : s.type + ' ' + s.id);
    });
    card.appendChild(cardLine('westy-card-scopes', 'Applies to: ' + labels.join(', ')));
    if (isSchedule || isAutomation) {
      // The born-OFF truth, always visible (Phase 4A.2 — a save never activates).
      card.appendChild(cardLine('westy-card-note', 'Saves turned OFF — nothing runs until you approve it and turn it on.'));
    }
    if (isAlertRule) {
      // The alert-rule truths (Phase 6.2c r3): it only ALERTS, and saving starts it watching —
      // exactly like a rule saved by hand on the Alerts page (nothing executes, ever).
      card.appendChild(cardLine('westy-card-note', 'It only alerts — it never repairs anything.'));
      card.appendChild(cardLine('westy-card-note', 'It starts watching as soon as you save it — turn it off or tune it anytime in Alerts → Alert rules.'));
    }
    if (isAutomation && prop.missing && prop.missing.length) {
      // Prerequisite honesty (spec §3.9): the chain this fix still needs, in plain words.
      card.appendChild(cardLine('westy-card-note', 'Before it can run:'));
      for (var mi = 0; mi < prop.missing.length; mi++) {
        card.appendChild(cardLine('westy-card-note westy-card-missing', '• ' + prop.missing[mi]));
      }
    }

    var det = document.createElement('details');
    det.className = 'westy-card-details';
    var detSum = document.createElement('summary');
    detSum.textContent = 'The exact settings (for the curious)';
    det.appendChild(detSum);
    var pre = document.createElement('pre');
    pre.textContent = JSON.stringify(isSchedule ? prop.schedule : isAutomation ? prop.automation : isAlertRule ? (prop.alert_rule ? prop.alert_rule.thresholds : {}) : prop.doc, null, 2);
    det.appendChild(pre);
    card.appendChild(det);

    log.appendChild(card);
    log.scrollTop = log.scrollHeight;

    if (prop.can_apply === false) {
      card.appendChild(cardLine('westy-card-note', 'Only an admin can save this — your admin can approve it right here in the chat.'));
      return;
    }
    if (!prop.approvable) {
      card.className += ' westy-card-blocked';
      card.appendChild(cardLine('westy-card-note', "Westy couldn't build that safely" + (prop.error ? ': ' + prop.error : '.')));
      return;
    }

    var hasGlobal = (prop.scopes || []).some(function (s) { return s.type === 'global'; });
    var row = document.createElement('div');
    row.className = 'westy-card-actions';
    var approve = document.createElement('button');
    approve.type = 'button';
    approve.className = 'btn-sm btn-primary';
    approve.textContent = 'Approve & save';
    var draft = document.createElement('button');
    draft.type = 'button';
    draft.className = 'btn-sm';
    draft.textContent = 'Save as draft';
    var discard = document.createElement('button');
    discard.type = 'button';
    discard.className = 'btn-sm';
    discard.textContent = 'Discard';
    var buttons = [approve, draft, discard];

    if (hasGlobal) {
      // Fleet-wide honesty: a red warning + an explicit checkbox before Approve can be clicked.
      card.appendChild(cardLine('westy-card-global', 'This affects EVERY device.'));
      var gl = document.createElement('label');
      gl.className = 'westy-card-global-check';
      var cb = document.createElement('input');
      cb.type = 'checkbox';
      gl.appendChild(cb);
      gl.appendChild(document.createTextNode(' I understand — apply to every device'));
      card.appendChild(gl);
      approve.disabled = true;
      cb.addEventListener('change', function () { prop.__globalConfirmed = cb.checked; approve.disabled = !cb.checked; });
    }

    approve.addEventListener('click', function () { applyProposal(card, prop, (isSchedule || isAutomation || isAlertRule) ? 'draft' : 'activate', buttons); });
    draft.addEventListener('click', function () { applyProposal(card, prop, 'draft', buttons); });
    discard.addEventListener('click', function () { card.remove(); addMsg('westy', 'No problem — nothing was saved.'); });
    // A saved-OFF schedule/fix IS the draft (Phase 4A.2) — a separate "Save as draft" button would
    // promise a distinction that doesn't exist. And when a fix's prerequisite chain is incomplete,
    // the one save button is honestly labeled "Save as draft" instead of "Approve & save" (spec §3.9:
    // it can be saved, but it must never pretend it's one click from live). An alert rule likewise
    // gets one save button: it saves exactly the way the Alerts page saves it, so there is no
    // separate draft state to offer.
    if (isAutomation && prop.ready === false) approve.textContent = 'Save as draft';
    row.appendChild(approve);
    if (!isSchedule && !isAutomation && !isAlertRule) row.appendChild(draft);
    row.appendChild(discard);
    card.appendChild(row);
    log.scrollTop = log.scrollHeight;
  }

  /* ── chat send (with ONE quiet retry on a provider hiccup) ────────────────── */

  input.addEventListener('keydown', function (ev) {
    if (ev.key === 'Enter' && !ev.shiftKey && !ev.isComposing) {
      ev.preventDefault();
      form.requestSubmit ? form.requestSubmit() : sendBtn.click();
    }
  });

  form.addEventListener('submit', function (ev) {
    ev.preventDefault();
    if (busy) return;
    var typedMessage = input.value;
    var msg = typedMessage.trim();
    if (!msg) return;
    busy = true;
    sendBtn.disabled = true;
    addMsg('me', msg);
    input.value = '';
    var thinking = document.createElement('div');
    thinking.className = 'westy-msg westy-westy westy-thinking';
    thinking.textContent = 'Westy is thinking…';
    log.appendChild(thinking);
    log.scrollTop = log.scrollHeight;

    var body = new URLSearchParams();
    body.set('csrf', root.getAttribute('data-csrf') || '');
    body.set('message', typedMessage);
    body.set('history', JSON.stringify(history.slice(-6)));
    // A client page binds the chat to its client, so Westy's read-only network tool reads only that
    // client. The server re-resolves it inside the signed-in workspace; it never trusts this alone.
    var boundClient = document.querySelector('[data-westy-client-id]');
    var boundId = boundClient ? boundClient.getAttribute('data-westy-client-id') || '' : '';
    if (/^[1-9][0-9]{0,9}$/.test(boundId)) body.set('client_id', boundId);

    var attempts = 0;
    function retryAfterUncertainReply() {
      // The first request may have committed before its response was lost.
      body.set('settings_suggest_only', '1');
      setTimeout(attempt, 1200);
    }
    function finish() { busy = false; sendBtn.disabled = false; input.focus(); }
    function attempt() {
      attempts++;
      fetch('api/assistant_chat.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: body.toString(),
        credentials: 'same-origin'
      }).then(function (r) {
        // A deliberate error answer (e.g. a 502 when the provider hiccups) is JSON, but an edge/proxy
        // error page is not — a non-JSON reply means "answered but unavailable", NEVER "you are offline".
        return r.json().then(function (j) { return { http: r.status, j: j }; },
          function () { return { http: r.status, j: null }; });
      }).then(function (res) {
        if (res.http === 200 && res.j && res.j.ok && res.j.reply) {
          thinking.remove();
          addMsg('westy', res.j.reply, res.j.settings_saved === true, res.j.help_sources);
          history.push({ q: msg, a: res.j.reply });
          if (history.length > 6) history = history.slice(-6);
          save();   // mirror to the per-tab store so the next page keeps this exchange
          // The map comes first, so a suggested map fix sits right under the map it changes.
          if (res.j.diagram) addDiagramCard(res.j.diagram);
          if (res.j.proposal && res.j.proposal.kind === 'network_map_link') addMapFixCard(res.j.proposal);
          else if (res.j.proposal) addProposalCard(res.j.proposal);
          finish();
          return;
        }
        // One quiet retry on a provider hiccup BEFORE ever showing an error (field lesson 2026-07-29:
        // a single dropped provider call read as "not connected" and cost an evening of doubt).
        if ((res.http === 502 || res.j === null) && attempts < 2) {
          thinking.textContent = 'Westy hit a hiccup — trying once more…';
          if (res.j === null) retryAfterUncertainReply();
          else setTimeout(attempt, 1200);
          return;
        }
        thinking.remove();
        addMsg('westy', (res.j && res.j.error) ? res.j.error : 'Westy is unavailable right now — try again in a minute.');
        finish();
      }).catch(function () {
        if (attempts < 2) { retryAfterUncertainReply(); return; }
        thinking.remove();
        addMsg('westy', 'Westy could not reach Milepost — check your connection and try again.');
        finish();
      });
    }
    attempt();
  });
})();
