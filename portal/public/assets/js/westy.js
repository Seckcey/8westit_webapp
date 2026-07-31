/* Milepost — Phase 6 build 6.0c + 6.2b + 6.2c: Westy chat bubble with policy & schedule drafts.
 * Advise-only on the chat call; the ONLY network calls this file makes are
 * POST api/assistant_chat.php (advice + an optional draft) and POST api/assistant_apply.php
 * (the human's OWN approval click). No secrets, no storage beyond this page's in-memory
 * history (sent back bounded). Westy never acts on its own: a draft is saved ONLY when the
 * human clicks Approve & save / Save as draft, and the server re-validates everything. */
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
  var history = [];   // [{q,a}] — session-only, capped at 6
  var busy = false;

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
    if (open) input.focus();
  }

  bubble.addEventListener('click', function () { setOpen(panel.hidden); });
  closeBtn.addEventListener('click', function () { setOpen(false); });

  /* ── 6.2b plan card ───────────────────────────────────────────────────────── */

  function cardLine(cls, text) {
    var d = document.createElement('div');
    d.className = cls;
    d.textContent = text;
    return d;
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
    var card = document.createElement('div');
    card.className = 'westy-card';

    card.appendChild(cardLine('westy-card-summary', prop.human_summary || ''));
    card.appendChild(cardLine('westy-card-name',
      (isSchedule ? 'Scheduled task: ' : isAutomation ? 'Automatic fix: ' : 'Policy: ') + (prop.name || '')));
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

    var labels = (prop.scopes || []).map(function (s) {
      return s.label || (s.type === 'global' ? 'Every device' : s.type + ' ' + s.id);
    });
    card.appendChild(cardLine('westy-card-scopes', 'Applies to: ' + labels.join(', ')));
    if (isSchedule || isAutomation) {
      // The born-OFF truth, always visible (Phase 4A.2 — a save never activates).
      card.appendChild(cardLine('westy-card-note', 'Saves turned OFF — nothing runs until you approve it and turn it on.'));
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
    pre.textContent = JSON.stringify(isSchedule ? prop.schedule : isAutomation ? prop.automation : prop.doc, null, 2);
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

    approve.addEventListener('click', function () { applyProposal(card, prop, (isSchedule || isAutomation) ? 'draft' : 'activate', buttons); });
    draft.addEventListener('click', function () { applyProposal(card, prop, 'draft', buttons); });
    discard.addEventListener('click', function () { card.remove(); addMsg('westy', 'No problem — nothing was saved.'); });
    // A saved-OFF schedule/fix IS the draft (Phase 4A.2) — a separate "Save as draft" button would
    // promise a distinction that doesn't exist. And when a fix's prerequisite chain is incomplete,
    // the one save button is honestly labeled "Save as draft" instead of "Approve & save" (spec §3.9:
    // it can be saved, but it must never pretend it's one click from live).
    if (isAutomation && prop.ready === false) approve.textContent = 'Save as draft';
    row.appendChild(approve);
    if (!isSchedule && !isAutomation) row.appendChild(draft);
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
          if (res.j.proposal) addProposalCard(res.j.proposal);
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
