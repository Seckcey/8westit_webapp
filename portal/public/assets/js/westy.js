/* Milepost — Phase 6 build 6.0c + 6.2b + 6.2c: Westy chat bubble with policy & schedule drafts.
 * Advise-only on the chat call; the ONLY network calls this file makes are
 * POST api/assistant_chat.php (advice + an optional draft) and POST api/assistant_apply.php
 * (the human's OWN approval click). No secrets. The only thing stored is the SAME bounded
 * {q,a} history already sent back as context, mirrored to per-tab sessionStorage so the chat
 * survives navigation (see the persistence block below); approvable draft cards are never
 * stored. Westy never acts on its own: a draft is saved ONLY when the human clicks
 * Approve & save / Save as draft, and the server re-validates everything. */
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

  function addMsg(who, text) {
    var div = document.createElement('div');
    div.className = 'westy-msg westy-' + who;
    div.textContent = text;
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

  /* ── Network diagram card (get_network_topology) ─────────────────────────────────
   * Milepost computes the layout; this only draws its primitives. Every string goes in through
   * textContent and every number and path is checked, so device-reported names never become markup. */
  var SVG_NS = 'http://www.w3.org/2000/svg';
  var PATH_RE = /^M-?[0-9.]+ -?[0-9.]+ (?:L|Q-?[0-9.]+ -?[0-9.]+ )-?[0-9.]+ -?[0-9.]+$/;
  function num(v) { return typeof v === 'number' && isFinite(v) ? String(v) : null; }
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
  function addDiagramCard(d) {
    var card = document.createElement('div');
    card.className = 'westy-card westy-diagram';
    var title = typeof d.title === 'string' ? d.title : 'Network diagram';
    card.appendChild(cardLine('westy-card-summary', title));
    if (d.state !== 'links' && d.message && typeof d.message.body === 'string') {
      card.appendChild(cardLine('westy-card-note', d.message.body));
    }
    if (d.layout) {
      var svg = drawDiagram(d.layout, title);
      if (svg) card.appendChild(svg);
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
        av_rtp_enabled: 'AV real-time protection', av_signature_age_days: 'AV signature age'
      };
      var thrUnits = { cpu: '%', mem: '%', disk_pct: '%', disk_free_gb: ' GB', av_signature_age_days: ' days' };
      var opWord = function (op) { return (op === 'lt' || op === 'lte') ? 'below' : 'over'; };
      var tks = Object.keys(prop.alert_rule.thresholds);
      for (var ti = 0; ti < tks.length; ti++) {
        var tk = tks[ti], tv = prop.alert_rule.thresholds[tk] || {}, parts = [];
        if (tv.warning !== null && tv.warning !== undefined) parts.push('warn ' + opWord(tv.op) + ' ' + tv.warning + (thrUnits[tk] || ''));
        if (tv.critical !== null && tv.critical !== undefined) parts.push('page ' + opWord(tv.op) + ' ' + tv.critical + (thrUnits[tk] || ''));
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

  form.addEventListener('submit', function (ev) {
    ev.preventDefault();
    if (busy) return;
    var msg = input.value.trim();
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
    body.set('message', msg);
    body.set('history', JSON.stringify(history.slice(-6)));
    // A client page binds the chat to its client, so Westy's read-only network tool reads only that
    // client. The server re-resolves it inside the signed-in workspace; it never trusts this alone.
    var boundClient = document.querySelector('[data-westy-client-id]');
    var boundId = boundClient ? boundClient.getAttribute('data-westy-client-id') || '' : '';
    if (/^[1-9][0-9]{0,9}$/.test(boundId)) body.set('client_id', boundId);

    var attempts = 0;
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
          addMsg('westy', res.j.reply);
          history.push({ q: msg, a: res.j.reply });
          if (history.length > 6) history = history.slice(-6);
          save();   // mirror to the per-tab store so the next page keeps this exchange
          if (res.j.proposal) addProposalCard(res.j.proposal);
          if (res.j.diagram) addDiagramCard(res.j.diagram);
          finish();
          return;
        }
        // One quiet retry on a provider hiccup BEFORE ever showing an error (field lesson 2026-07-29:
        // a single dropped provider call read as "not connected" and cost an evening of doubt).
        if ((res.http === 502 || res.j === null) && attempts < 2) {
          thinking.textContent = 'Westy hit a hiccup — trying once more…';
          setTimeout(attempt, 1200);
          return;
        }
        thinking.remove();
        addMsg('westy', (res.j && res.j.error) ? res.j.error : 'Westy is unavailable right now — try again in a minute.');
        finish();
      }).catch(function () {
        if (attempts < 2) { setTimeout(attempt, 1200); return; }
        thinking.remove();
        addMsg('westy', 'Westy could not reach Milepost — check your connection and try again.');
        finish();
      });
    }
    attempt();
  });
})();
