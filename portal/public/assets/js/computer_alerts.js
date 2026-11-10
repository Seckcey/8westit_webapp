/* Open alerts on this computer.
 *
 * The block at the top of the Activity panel on the computer page (agent.php) and of the Activity tab on
 * the Mac and Linux page (native_device.php). It closes an alert where the fix happens.
 *
 * - Reads alerts_data.php?status=active, the list the Alerts page reads, and keeps this computer's rows.
 * - "I'm on it" and "Mark resolved" post to alerts_action.php with the same fields the Alerts page sends.
 *   No new endpoint, and nothing here decides who may press them: the server does, as it does there.
 * - Everything on screen is built with createElement and textContent; nothing from the server is HTML.
 * - With no open alert the block is not shown at all.
 */
(function () {
  'use strict';
  var box = document.querySelector('[data-open-alerts]');
  if (!box) return;
  var agentId = Number(box.getAttribute('data-agent-id'));
  var csrf = box.getAttribute('data-csrf') || '';
  var list = box.querySelector('[data-oa-list]');
  var problem = box.querySelector('[data-oa-problem]');
  var loading = false, wantedAgain = false, targetShown = false;

  function el(tag, cls, text) {
    var node = document.createElement(tag);
    if (cls) node.className = cls;
    if (text !== undefined && text !== null) node.textContent = text;
    return node;
  }
  function toast(message) {
    if (typeof window.mpToast === 'function') window.mpToast(message);
  }
  var SEVERITY = { critical: ['tag-sev-critical', 'Urgent'], warning: ['tag-sev-warning', 'Can wait'], info: ['tag-sev-info', 'For information'] };

  /** "Opened today, 9:12 am" or "Opened Nov 6, 2:40 pm", in the reader's own time zone. */
  function opened(alert) {
    var at = alert.opened_at ? new Date(String(alert.opened_at).replace(' ', 'T') + 'Z') : null;
    if (!at || isNaN(at.getTime())) return 'Opened: time unavailable';
    var time = at.toLocaleTimeString(undefined, { hour: 'numeric', minute: '2-digit' }).toLowerCase();
    var now = new Date();
    if (at.toDateString() === now.toDateString()) return 'Opened today, ' + time;
    var day = at.toLocaleDateString(undefined, at.getFullYear() === now.getFullYear() ? { month: 'short', day: 'numeric' } : { month: 'short', day: 'numeric', year: 'numeric' });
    return 'Opened ' + day + ', ' + time;
  }

  /** "Open, nobody assigned", "Open, assigned to Maya Reyes", "Being reviewed by Maya Reyes". */
  function stateLine(alert, users) {
    var owner = '';
    for (var i = 0; i < users.length; i++) if (Number(users[i].id) === Number(alert.assigned_user_id || 0)) owner = String(users[i].name || '');
    var line;
    if (alert.status === 'acked') line = alert.acked_by ? 'Being reviewed by ' + alert.acked_by : 'Being reviewed';
    else line = owner !== '' ? 'Open, assigned to ' + owner : 'Open, nobody assigned';
    if (alert.is_ignored) line += '. Ignored on Needs attention';
    if (alert.is_muted) line += '. Notifications muted';
    return line;
  }

  function post(params) {
    params.csrf = csrf;
    return fetch('alerts_action.php', {
      method: 'POST', credentials: 'same-origin',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: new URLSearchParams(params)
    }).then(function (r) { return r.json(); }).catch(function () { return { ok: false }; });
  }

  function act(button, params, done, failed) {
    var row = button.closest('.oa-row');
    var buttons = row ? row.querySelectorAll('button') : [button];
    [].forEach.call(buttons, function (b) { b.disabled = true; });
    post(params).then(function (result) {
      if (result && result.ok) { toast(done); load(true); return; }
      [].forEach.call(buttons, function (b) { b.disabled = false; });
      toast(failed);
    });
  }

  function row(alert, users, first) {
    var sev = SEVERITY[alert.severity] || ['tag-sev-info', 'For information'];
    var item = el('li', 'oa-row');
    item.id = 'alert-' + Number(alert.id);
    item.appendChild(el('span', 'tag ' + sev[0] + ' oa-severity', sev[1]));
    var copy = el('div', 'oa-copy');
    var head = el('div', 'oa-head');
    head.appendChild(el('span', 'oa-title', alert.display_title || alert.message || 'A monitoring rule needs review'));
    head.appendChild(el('span', 'oa-when', opened(alert)));
    copy.appendChild(head);
    if (alert.display_summary) copy.appendChild(el('p', 'oa-summary', alert.display_summary));
    var technical = el('details', 'oa-technical');
    technical.appendChild(el('summary', null, 'Technical details'));
    technical.appendChild(el('p', null, alert.technical_detail || alert.message || 'No original reading available.'));
    copy.appendChild(technical);
    var foot = el('div', 'oa-foot');
    foot.appendChild(el('span', 'oa-state', stateLine(alert, users)));
    var actions = el('span', 'oa-actions');
    var westy = el('a', 'btn-sm btn-ghost', 'Troubleshoot with Westy');
    westy.href = 'westy_diag.php?alert_id=' + Number(alert.id);
    actions.appendChild(westy);
    if (alert.status === 'open') {
      var mine = el('button', 'btn-sm btn-ghost', "I'm on it");
      mine.type = 'button';
      mine.addEventListener('click', function () { act(mine, { action: alert.ack_action || 'ack', id: alert.id }, "Marked: you're on it", 'That did not save. Try again.'); });
      actions.appendChild(mine);
    }
    if (alert.can_resolve && (alert.status === 'open' || alert.status === 'acked')) {
      var resolve = el('button', first ? 'btn-sm btn-primary' : 'btn-sm btn-ghost', 'Mark resolved');
      resolve.type = 'button';
      resolve.addEventListener('click', function () {
        act(resolve, { action: 'resolve', id: alert.id }, 'Marked resolved', 'That did not save. Try again.');
      });
      actions.appendChild(resolve);
    }
    foot.appendChild(actions);
    copy.appendChild(foot);
    item.appendChild(copy);
    return item;
  }

  /** The row a link pointed at (#alert-<id>) is brought into view and outlined for two seconds, once. */
  function showTarget() {
    if (targetShown) return;
    var match = /^#alert-([0-9]+)$/.exec(window.location.hash || '');
    var target = match ? document.getElementById('alert-' + match[1]) : null;
    if (!target || !box.contains(target)) return;
    targetShown = true;
    target.scrollIntoView({ block: 'center' });
    target.classList.add('is-target');
    window.setTimeout(function () { target.classList.remove('is-target'); }, 2000);
  }

  function render(data) {
    var users = Array.isArray(data.workflow_users) ? data.workflow_users : [];
    var mine = (data.alerts || []).filter(function (a) {
      return Number(a.agent_id) === agentId && (a.status === 'open' || a.status === 'acked');
    });
    list.textContent = '';
    var first = true;
    mine.forEach(function (alert) {
      var resolvable = alert.can_resolve && first;   // one filled button: Mark resolved on the first alert that can be resolved
      list.appendChild(row(alert, users, resolvable));
      if (resolvable) first = false;
    });
    if (problem) problem.hidden = true;
    box.setAttribute('data-oa-count', String(mine.length));
    box.hidden = mine.length === 0;
    if (mine.length) showTarget();
  }

  function load(afterAction) {
    if (loading) { wantedAgain = true; return; }
    loading = true;
    fetch('alerts_data.php?status=active', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (r) { if (!r.ok) throw new Error('alerts ' + r.status); return r.json(); })
      .then(function (data) {
        if (!data || data.ok !== true || !Array.isArray(data.alerts)) throw new Error('alerts unavailable');
        render(data);
        // A resolved alert leaves this block; the history under it is read again so it shows there as resolved.
        if (afterAction) document.dispatchEvent(new CustomEvent('mp:open-alerts-changed'));
      })
      .catch(function () {
        // What is on screen may be out of date; say so instead of showing nothing.
        if (problem) { problem.hidden = false; box.hidden = false; }
      })
      .then(function () {
        loading = false;
        if (wantedAgain) { wantedAgain = false; load(false); }
      });
  }

  // The computer page opens its Activity panel without a page load: it asks for the block the first time
  // that panel is shown. The Mac and Linux page renders the tab on the server, so the block loads at once.
  var started = false;
  function start() { if (started) return; started = true; load(false); }
  document.addEventListener('mp:activity-open', start);
  if (box.hasAttribute('data-oa-auto') || box.hasAttribute('data-oa-wanted')) start();
  document.addEventListener('click', function (ev) {
    if (started && ev.target instanceof Element && ev.target.closest('[data-tl-refresh]')) load(false);
  });
})();
