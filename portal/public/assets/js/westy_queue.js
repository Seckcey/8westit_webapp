/* Staff-selected queue. DOM text only: device/model evidence is never HTML. */
(function () {
  'use strict';
  var root = document.getElementById('westy-queue');
  if (!root) return;
  var current = null, sequence = 0, reading = null, writing = null;
  var error = document.getElementById('westy-queue-error');
  function node(tag, text, className) {
    var el = document.createElement(tag); el.textContent = text;
    if (className) el.className = className; return el;
  }
  function button(label, action, id) {
    var b = node('button', label, 'btn-sm btn-ghost'); b.type = 'button';
    b.dataset.command = action; b.dataset.item = id; return b;
  }
  function targetName(item) {
    return (item.client_name || 'Client #' + item.client_id) + ' · ' + item.device_name + ' (device #' + item.agent_id + ')';
  }
  function render(data) {
    var focused = document.activeElement && document.activeElement.closest('button[data-command]');
    var focusCommand = focused && focused.dataset.command, focusItem = focused && focused.dataset.item;
    current = data;
    var q = data.queue, a = data.approval;
    document.getElementById('westy-queue-state').textContent = 'Queue ' + q.status;
    document.getElementById('westy-queue-message').textContent = a && a.status === 'approved' && q.status === 'running' ? 'Approved. Westy will recheck the current conditions before sending this action.' : q.message;
    root.querySelector('[data-command="pause"]').hidden = q.status !== 'running';
    root.querySelector('[data-command="resume"]').hidden = q.status !== 'paused';
    root.querySelector('[data-command="stop"]').hidden = ['running', 'paused'].indexOf(q.status) < 0;
    var list = document.getElementById('westy-queue-items'); list.replaceChildren();
    data.items.forEach(function (item) {
      var li = node('li', '', String(item.id) === String(q.active_item_id) ? 'is-active' : '');
      li.append(node('h4', item.position + '. ' + targetName(item)));
      li.append(node('p', item.alert_message));
      li.append(node('p', item.status.replaceAll('_', ' ') + ' — ' + item.message, 'muted small'));
      var controls = node('div', '', 'westy-queue-controls');
      if (item.session_id) {
        var link = node('a', 'View saved session', 'btn-sm btn-ghost');
        link.href = 'westy_diag.php?session=' + encodeURIComponent(item.session_id); controls.append(link);
      }
      if (item.status === 'deferred' && !item.session_id && ['stopping','stopped'].indexOf(q.status) < 0) controls.append(button('Retry this alert', 'retry', item.id));
      if (['active','pending','deferred'].indexOf(item.status) >= 0) controls.append(button('Skip', 'skip', item.id));
      li.append(controls); list.append(li);
    });
    document.getElementById('westy-queue-approval').hidden = !a;
    if (a) {
      var target = data.items.find(function (i) { return String(i.id) === String(a.item_id); });
      document.getElementById('westy-approval-target').textContent = target ? targetName(target) + ' · Alert ' + target.alert_id + ' · ' + target.alert_message : 'Target unavailable';
      document.getElementById('westy-approval-reason').textContent = a.reason;
      document.getElementById('westy-approval-impact').textContent = a.impact;
      document.getElementById('westy-approval-script').textContent = a.script;
      document.getElementById('westy-approval-expiry').textContent = a.expires_at + ' UTC' + (a.expired ? ' — expired; waiting for a fresh review' : '');
      root.querySelector('[data-command="approve"]').disabled = a.expired || a.status !== 'pending' || q.status !== 'running';
      root.querySelector('[data-command="deny"]').disabled = a.status !== 'pending';
      document.getElementById('westy-approval-title').textContent = a.status === 'approved' ? 'Approved — waiting for revalidation' : 'Review this action';
    }
    if (focusCommand && focusItem) {
      var replacement = Array.from(root.querySelectorAll('button[data-command]')).find(function (b) { return b.dataset.command === focusCommand && b.dataset.item === focusItem; });
      if (replacement) replacement.focus({ preventScroll: true });
    }
  }
  async function request(action, extra) {
    var snapshot = action === 'snapshot';
    var safety = ['pause', 'stop', 'skip', 'deny'].includes(action);
    if (snapshot && (reading || writing)) return;
    if (!snapshot && writing && (!safety || writing.action === action)) return;
    // A safety click must never wait for, or disappear behind, a slow status read.
    // A later control also supersedes a pending approval response in this browser.
    if (!snapshot && reading) { reading.abort(); reading = null; }
    var controller = new AbortController(), id = ++sequence;
    if (snapshot) reading = controller; else writing = { id: id, action: action };
    var timeout = setTimeout(function () { controller.abort(); }, 20000);
    var body = new URLSearchParams(Object.assign({ action: action, queue_id: root.dataset.queue, csrf: root.dataset.csrf }, extra || {}));
    try {
      var response = await fetch('api/assistant_queue.php', { method: 'POST', credentials: 'same-origin', body: body, signal: controller.signal });
      var data = await response.json();
      if (id !== sequence) return;
      if (!response.ok || !data.ok) throw new Error(data.error || 'Westy could not confirm the request.');
      error.hidden = true; render(data);
    } catch (e) {
      if (id !== sequence) return;
      error.textContent = e.name === 'AbortError' ? 'The request timed out. Saved work remains tracked; refresh its status before retrying.' : e.message;
      error.hidden = false;
    } finally {
      clearTimeout(timeout);
      if (reading === controller) reading = null;
      if (writing && writing.id === id) writing = null;
    }
  }
  root.addEventListener('click', function (event) {
    var b = event.target.closest('button[data-command]'); if (!b || !current) return;
    var action = b.dataset.command, extra = {};
    if (action === 'skip-current') { action = 'skip'; extra.item_id = current.queue.active_item_id; }
    if (b.dataset.item) extra.item_id = b.dataset.item;
    if (action === 'approve' || action === 'deny') {
      if (!current.approval) return;
      extra.approval_id = current.approval.id; extra.script_sha256 = current.approval.script_sha256;
    }
    request(action, extra);
  });
  request('snapshot');
  setInterval(function () {
    // Preserve keyboard focus and the exact card currently being reviewed. Server checks expiry.
    if (document.visibilityState === 'visible' && !(window.getSelection() && window.getSelection().type === 'Range')) request('snapshot');
  }, 5000);
}());
