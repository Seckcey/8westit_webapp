/* Milepost — Phase 6.3: Westy Remote Diagnostics session driver (spec docs/PHASE_6_3_WESTY_DIAGNOSTICS.md §4).
 *
 * The ONLY network call this file makes is POST api/assistant_diag.php (actions start / poll /
 * approve / deny / abort). Nothing is stored in the browser: the session lives server-side in
 * westy_diag_sessions / westy_diag_probes, so a refresh RESUMES by polling ?session=NNN rather
 * than reconstructing from local state — an approval card that survived in browser storage could
 * be approved against a stale script, which is exactly the failure spec §4 step 4 rules out.
 *
 * The per-action approval card shows the EXACT script body (textContent, never innerHTML — a
 * script must render as text, never as markup) and posts the script's sha256 back; the server
 * re-validates the hash, so a script mutated after display cannot be approved. Westy never acts
 * from this file on its own: approve/deny/abort fire only from the human's own click, and the
 * approve click passes through the existing browser-confirm pattern (spec §0). */
(function () {
  'use strict';
  var root = document.getElementById('westy-diag');
  if (!root) return;

  var startCard = document.getElementById('wd-start-card');
  var startForm = document.getElementById('wd-start-form');
  var agentSel = document.getElementById('wd-agent');
  var problemIn = document.getElementById('wd-problem');
  var startBtn = document.getElementById('wd-start');
  var sessionCard = document.getElementById('wd-session-card');
  var statusTag = document.getElementById('wd-status');
  var agentLine = document.getElementById('wd-agent-line');
  var feed = document.getElementById('wd-feed');
  var approvalSlot = document.getElementById('wd-approval');
  var reportSlot = document.getElementById('wd-report');
  var abortBtn = document.getElementById('wd-abort');
  var resumeIn = document.getElementById('wd-resume');
  var levelSel = document.getElementById('wd-level');
  var yoloBanner = document.getElementById('wd-yolo-banner');
  var startErr = document.getElementById('wd-start-err');

  var sessionId = parseInt(root.getAttribute('data-session') || '0', 10) || 0;
  var timer = null;
  var stopped = false;   // terminal status reached, or the server said stop — polling halts

  var STATUS_LABEL = {
    active: 'working', awaiting_approval: 'needs your approval',
    done: 'done', aborted: 'aborted', error: 'error'
  };
  var STATUS_CLASS = {
    active: 'tag-running', awaiting_approval: 'tag-queued',
    done: 'tag-done', aborted: 'tag-error', error: 'tag-error'
  };
  var CLASS_LABEL = { read_only: 'read-only', mutating: 'changes the device', unknown: 'unverified — treated as mutating' };
  var DECISION_LABEL = { auto: 'ran automatically', approved: 'you approved', denied: 'you denied', pending: 'waiting on you' };

  function el(tag, cls, text) {
    var d = document.createElement(tag);
    if (cls) d.className = cls;
    if (text !== undefined && text !== null) d.textContent = text;
    return d;
  }

  /* One POST helper. A deliberate error answer is JSON; an edge/proxy error page is not — a
   * non-JSON reply means "answered but unavailable", NEVER "you are offline" (field lesson
   * 2026-07-29, same contract as westy.js). */
  function post(action, params) {
    var body = new URLSearchParams();
    body.set('csrf', root.getAttribute('data-csrf') || '');
    body.set('action', action);
    Object.keys(params || {}).forEach(function (k) { body.set(k, String(params[k])); });
    return fetch('api/assistant_diag.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: body.toString(),
      credentials: 'same-origin'
    }).then(function (r) {
      return r.json().then(function (j) { return { http: r.status, j: j }; },
        function () { return { http: r.status, j: null }; });
    });
  }

  function showError(msg, slot) {
    var target = slot || approvalSlot;
    target.innerHTML = '';
    target.appendChild(el('div', 'alert', msg));
  }

  function renderProbe(p) {
    var turn = el('div', 'wd-turn');
    turn.appendChild(el('div', 'wd-hypothesis',
      'Probe ' + (p.seq || '?') + ' — Westy’s hypothesis: ' + (p.hypothesis || '')));
    if (p.explanation) turn.appendChild(el('div', 'muted small', p.explanation));
    if (p.script) {
      var det = el('details', 'wd-script');
      det.appendChild(el('summary', null, 'The exact probe script'));
      var pre = el('pre', 'mp-code');
      pre.appendChild(el('code', null, p.script));
      det.appendChild(pre);
      turn.appendChild(det);
    }
    var tags = el('div', 'wd-tags');
    if (p.class) {
      var cls = el('span', 'tag ' + (p.class === 'read_only' ? 'tag-done' : 'tag-sev-warning'),
        CLASS_LABEL[p.class] || p.class);
      tags.appendChild(cls);
    }
    if (p.decision) tags.appendChild(el('span', 'tag', DECISION_LABEL[p.decision] || p.decision));
    turn.appendChild(tags);
    if (p.result_excerpt) {
      turn.appendChild(el('div', 'wd-result-label muted small', 'Result (excerpt):'));
      turn.appendChild(el('pre', 'mp-code wd-result', p.result_excerpt));
    }
    return turn;
  }

  /* The per-action approval card (spec §4): exact script body, approve/deny. Approve carries the
   * displayed script's sha256 — the server refuses if the stored script differs. */
  function renderApproval(pend) {
    approvalSlot.innerHTML = '';
    var card = el('div', 'card danger wd-approval-card');
    card.appendChild(el('h3', null,
      pend.class === 'unknown'
        ? 'Westy wants to run a script it could not prove is read-only'
        : 'Westy wants to run a script that CHANGES this device'));
    card.appendChild(el('p', 'muted small',
      'Read the exact script. Approving runs it once, as you, and the run appears in the device’s job history.'));
    if (pend.hypothesis) card.appendChild(el('p', null, 'Why: ' + pend.hypothesis));
    var pre = el('pre', 'mp-code');
    pre.appendChild(el('code', null, pend.script || ''));
    card.appendChild(pre);

    var row = el('div', 'westy-card-actions');
    var approve = el('button', 'btn-sm btn-primary', 'Approve and run');
    approve.type = 'button';
    var deny = el('button', 'btn-sm', 'Deny');
    deny.type = 'button';
    var buttons = [approve, deny];
    function disable(b) { for (var i = 0; i < buttons.length; i++) buttons[i].disabled = b; }

    approve.addEventListener('click', function () {
      if (!window.confirm('Run this exact script on the device? It may change system state.')) return;
      disable(true);
      post('approve', {
        session_id: sessionId, probe_id: pend.probe_id, script_sha256: pend.script_sha256
      }).then(function (res) {
        if (res.http === 200 && res.j && res.j.ok) { render(res.j); pollSoon(0); }
        else { disable(false); showError((res.j && res.j.error) ? res.j.error : 'The approval did not stick — try again.'); }
      }).catch(function () {
        disable(false);
        showError('Westy could not reach Milepost — check your connection and try again.');
      });
    });
    deny.addEventListener('click', function () {
      disable(true);
      post('deny', { session_id: sessionId, probe_id: pend.probe_id }).then(function (res) {
        if (res.http === 200 && res.j && res.j.ok) { render(res.j); pollSoon(0); }
        else { disable(false); showError((res.j && res.j.error) ? res.j.error : 'The denial did not stick — try again.'); }
      }).catch(function () {
        disable(false);
        showError('Westy could not reach Milepost — check your connection and try again.');
      });
    });
    row.appendChild(approve);
    row.appendChild(deny);
    card.appendChild(row);
    approvalSlot.appendChild(card);
  }

  function renderReport(text) {
    reportSlot.innerHTML = '';
    var card = el('div', 'card wd-report-card');
    card.appendChild(el('h3', null, 'Westy’s report'));
    card.appendChild(el('div', 'wd-report-body', text));
    card.appendChild(el('p', 'muted small',
      'Any fix stays in your hands: run it from the script library, a schedule, or an update push — Westy only recommends.'));
    reportSlot.appendChild(card);
  }

  function render(j) {
    if (j.status) {
      statusTag.textContent = STATUS_LABEL[j.status] || j.status;
      statusTag.className = 'tag ' + (STATUS_CLASS[j.status] || '');
    }
    if (j.agent && j.agent.name) agentLine.textContent = 'Diagnosing: ' + j.agent.name;
    if (j.permission) {
      yoloBanner.hidden = j.permission !== 'yolo';
      if (levelSel && levelSel.value !== j.permission) levelSel.value = j.permission;
    }
    feed.innerHTML = '';
    var probes = Array.isArray(j.probes) ? j.probes : [];
    for (var i = 0; i < probes.length; i++) feed.appendChild(renderProbe(probes[i]));
    if (!probes.length && j.status === 'active') {
      feed.appendChild(el('p', 'muted small', 'Westy is forming its first hypothesis…'));
    }
    if (j.pending) renderApproval(j.pending); else approvalSlot.innerHTML = '';
    if (j.report) renderReport(j.report); else reportSlot.innerHTML = '';
    var terminal = (j.status === 'done' || j.status === 'aborted' || j.status === 'error');
    abortBtn.hidden = terminal;
    if (j.status === 'aborted') {
      feed.appendChild(el('p', 'muted small',
        'Session aborted. Probes already running on the device finished and were ignored.'));
    }
    if (j.status === 'error' && j.error) showError(j.error);
    if (terminal) stopped = true;
  }

  function pollSoon(ms) {
    if (stopped || !sessionId) return;
    if (timer) clearTimeout(timer);
    timer = setTimeout(poll, ms === undefined ? 2500 : ms);
  }

  function poll() {
    if (stopped || !sessionId) return;
    post('poll', { session_id: sessionId }).then(function (res) {
      if (res.http === 200 && res.j && res.j.ok) {
        render(res.j);
        pollSoon();
        return;
      }
      /* A refused poll (403 stale assistant approval, 404 unknown session, a 429 breather) is a
       * stop, not a retry loop — the reason is shown and a refresh resumes from server state. */
      stopped = true;
      showError((res.j && res.j.error) ? res.j.error : 'Westy is unavailable right now — try refreshing to resume the session.');
    }).catch(function () {
      stopped = true;
      showError('Westy could not reach Milepost — check your connection, then refresh to resume the session.');
    });
  }

  function enterSession(id) {
    sessionId = id;
    stopped = false;
    startCard.hidden = true;
    sessionCard.hidden = false;
    if (resumeIn) resumeIn.value = String(id);
    try {
      if (window.history && history.replaceState) {
        history.replaceState(null, '', 'westy_diag.php?session=' + id);
      }
    } catch (e) {}
  }

  startForm.addEventListener('submit', function (ev) {
    ev.preventDefault();
    var agentId = parseInt(agentSel.value || '0', 10) || 0;
    var problem = (problemIn.value || '').trim();
    if (!agentId || !problem) return;
    startBtn.disabled = true;
    post('start', { agent_id: agentId, problem: problem }).then(function (res) {
      if (res.http === 200 && res.j && res.j.ok && res.j.session_id) {
        enterSession(parseInt(res.j.session_id, 10));
        render(res.j);
        pollSoon();
        return;
      }
      startBtn.disabled = false;
      showError((res.j && res.j.error) ? res.j.error : 'Westy is unavailable right now — try again in a minute.', startErr);
    }).catch(function () {
      startBtn.disabled = false;
      showError('Westy could not reach Milepost — check your connection and try again.', startErr);
    });
  });

  abortBtn.addEventListener('click', function () {
    if (!sessionId) return;
    if (!window.confirm('Abort this diagnostic session? A probe already running on the device will finish but its result will be ignored.')) return;
    abortBtn.disabled = true;
    post('abort', { session_id: sessionId }).then(function (res) {
      abortBtn.disabled = false;
      if (res.http === 200 && res.j && res.j.ok) { stopped = true; render(res.j); }
      else showError((res.j && res.j.error) ? res.j.error : 'The abort did not stick — try again.');
    }).catch(function () {
      abortBtn.disabled = false;
      showError('Westy could not reach Milepost — check your connection and try again.');
    });
  });

  /* Resume: the page renders with data-session when reloaded mid-session (or after the inline
   * permission flip's POST-redirect). The server holds all state; we just re-attach the poll. */
  if (sessionId > 0) {
    sessionCard.hidden = false;
    startCard.hidden = true;
    pollSoon(0);
  }
})();
