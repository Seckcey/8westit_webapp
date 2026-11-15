/* Endpoint interaction layer. Rendering and permissions remain server-owned. */
(function () {
  'use strict';
  const root = document.querySelector('[data-ep-workspace]');
  if (!root) return;
  const agentId = root.dataset.agentId;
  const openers = new WeakMap();
  function openDialog(id, opener) {
    const dialog = document.getElementById('ep-dialog-' + id);
    if (!dialog || dialog.tagName !== 'DIALOG') return;
    root.querySelectorAll('dialog[open]').forEach(d => d.close());
    root.querySelectorAll('.ep-actions-menu[open]').forEach(d => { d.open = false; });
    // An entry in a head menu is hidden once its menu closes: the menu's own button takes focus first, so
    // the browser hands focus back there when the drawer closes.
    const menu = opener ? opener.closest('[data-ep-menu]') : null;
    if (menu && menu.querySelector('summary')) menu.querySelector('summary').focus();
    if (opener) openers.set(dialog, opener);
    const packageInput = dialog.querySelector('input[name="packages"]');
    if (packageInput && opener && opener.dataset.epPackage) packageInput.value = opener.dataset.epPackage;
    dialog.showModal();
    const focus = dialog.querySelector('input:not([type=hidden]),textarea,select,[data-ep-close]');
    if (focus) focus.focus();
  }
  root.querySelectorAll('[data-ep-open]').forEach(button => button.addEventListener('click', () => openDialog(button.dataset.epOpen, button)));
  root.querySelectorAll('dialog').forEach(dialog => {
    dialog.querySelectorAll('[data-ep-close]').forEach(button => button.addEventListener('click', () => dialog.close()));
    dialog.addEventListener('close', () => {
      const approval = dialog.querySelector('[data-ep-approval]');
      if (approval) { approval.value = ''; approval.dispatchEvent(new Event('input')); }
      const opener = openers.get(dialog);
      // An entry in a head menu that has closed hands focus to the menu's own button.
      const menu = opener && opener.isConnected ? opener.closest('[data-ep-menu]') : null;
      if (opener && opener.isConnected) (menu && !menu.open ? menu.querySelector('summary') : opener).focus();
    });
  });
  // The head's two menus (Run a tool, More actions): one open at a time; a click elsewhere or Escape closes
  // them, and Escape puts focus back on the menu's own button.
  const menus = Array.from(root.querySelectorAll('[data-ep-menu]'));
  const closeOthers = menu => menus.forEach(other => { if (other !== menu) other.open = false; });
  menus.forEach(menu => {
    // At once, on the press that opens a menu (a mouse, Enter or Space); "toggle" also covers any other way.
    const summary = menu.querySelector('summary');
    if (summary) summary.addEventListener('click', () => closeOthers(menu));
    menu.addEventListener('toggle', () => { if (menu.open) closeOthers(menu); });
  });
  document.addEventListener('click', event => {
    if (!(event.target instanceof Element) || !event.target.closest('[data-ep-menu]')) menus.forEach(menu => { menu.open = false; });
  });
  document.addEventListener('keydown', event => {
    if (event.key !== 'Escape') return;
    menus.forEach(menu => { if (menu.open) { menu.open = false; const summary = menu.querySelector('summary'); if (summary) summary.focus(); } });
  });
  // A link to a closed section of this page (the head's Rename, Remove and Revoke access) opens it and puts
  // focus on its first field or button. Only a section marked data-ep-target is opened this way; other
  // places (an alert, a result, the Windows page's own sections) keep their own handling.
  function openTarget() {
    let id = '';
    try { id = decodeURIComponent(window.location.hash.slice(1)); } catch (_) { return; }
    const target = id ? document.getElementById(id) : null;
    if (!target || target.tagName !== 'DETAILS' || !target.hasAttribute('data-ep-target') || !root.contains(target)) return;
    menus.forEach(menu => { menu.open = false; });
    target.open = true;
    const land = () => {
      target.scrollIntoView({ block: 'start' });
      const first = target.querySelector('input:not([type=hidden]), form button');
      if (first) first.focus({ preventScroll: true });
    };
    // While the page loads, the browser still scrolls to the address's place itself, and clears focus when
    // that place cannot take it: land once it has.
    if (document.readyState === 'complete') land();
    else window.addEventListener('load', () => setTimeout(land, 0), { once: true });
  }
  openTarget();
  window.addEventListener('hashchange', openTarget);
  root.querySelectorAll('[data-ep-approval]').forEach(input => {
    const button = input.form.querySelector('[data-ep-approve-button]');
    if (!button) return;
    const sync = () => { button.disabled = input.value !== input.dataset.epApproval; };
    input.addEventListener('input', sync); sync();
  });
  // Asking before a change is assets/js/computer_confirm.js (data-cp-confirm), shared with the Windows page.
  root.querySelectorAll('form[data-ep-operation]').forEach(form => form.addEventListener('submit', event => {
    if (form.dataset.submitting === 'true') { event.preventDefault(); return; }
    if (!form.checkValidity()) return;
    form.dataset.submitting = 'true';
    const button = form.querySelector('button:not([type=button])');
    if (button) { button.disabled = true; button.textContent = 'Sending request…'; }
  }));
  root.querySelectorAll('[data-ep-time]').forEach(time => {
    const date = new Date(time.dateTime);
    if (!Number.isNaN(date.getTime())) {
      const preferences = document.documentElement.dataset;
      const options = {month:'short',day:'numeric',hour:'numeric',minute:'2-digit',timeZoneName:'short'};
      if (preferences.timeZone && preferences.timeZone !== 'system') options.timeZone = preferences.timeZone;
      if (preferences.timeFormat === '24h') options.hour12 = false;
      if (preferences.timeFormat === '12h') options.hour12 = true;
      try { time.textContent = new Intl.DateTimeFormat(document.documentElement.lang || undefined,options).format(date); }
      catch (_) { /* Retain the accurate UTC fallback if a preference is unavailable. */ }
    }
  });
  root.querySelectorAll('[data-ep-filter]').forEach(block => {
    const input = block.querySelector('[data-ep-search]');
    const status = block.querySelector('[data-ep-filter-status]');
    const rows = Array.from(block.querySelectorAll('tbody tr'));
    input.addEventListener('input', () => {
      const value = input.value.trim().toLocaleLowerCase(); let visible = 0;
      rows.forEach(row => { row.hidden = !row.textContent.toLocaleLowerCase().includes(value); if (!row.hidden) visible++; });
      status.textContent = value ? visible + ' of ' + rows.length + ' results' : '';
    });
  });
  if (root.querySelector('[data-ep-advice]')) openDialog('westy');
  // Only poll already-requested jobs. GET retries cannot dispatch, approve or replay an operation.
  // One job can be shown in more than one place (a row, its result, the status tile): each is updated.
  const pending = new Map();
  root.querySelectorAll('[data-ep-job]').forEach(row => pending.set(row.dataset.epJob, (pending.get(row.dataset.epJob) || []).concat(row)));
  // Each read is also told to the page ("mp:job-status"), so the status tile (assets/js/computer_status_tile.js)
  // can follow the same job without a read of its own.
  const tell = detail => { try { root.dispatchEvent(new CustomEvent('mp:job-status', {bubbles:true, detail})); } catch (_) { /* nothing listens */ } };
  const setStatus = (rows, text, className) => rows.forEach(row => {
    const status = row.querySelector('[data-ep-job-status]');
    if (!status) return;
    status.textContent = text;
    if (className !== undefined) status.className = className;
  });
  let attempts = 0;
  const states = {queued:'Waiting for device',running:'In progress',done:'Completed',error:'Failed',failed:'Failed',expired:'Timed out — result unconfirmed',canceled:'Canceled'};
  async function poll() {
    if (!pending.size || attempts >= 60) return;
    if (document.hidden) { setTimeout(poll, 10000); return; }
    attempts++;
    for (const [jobId, rows] of pending) {
      try {
        const response = await fetch('agent_jobs.php?id=' + encodeURIComponent(agentId) + '&job=' + encodeURIComponent(jobId), {headers:{Accept:'application/json'},credentials:'same-origin',cache:'no-store'});
        if (response.status === 401 || response.status === 403 || response.status === 404) { pending.delete(jobId); setStatus(rows, 'Refresh to check access and status'); tell({job:Number(jobId), stopped:'access'}); continue; }
        if (!response.ok) continue;
        const data = await response.json();
        if (!data.ok || !data.job || Number(data.job.id) !== Number(jobId)) continue;
        const job = data.job;
        const failed = ['error','failed'].includes(job.status) || (job.status === 'done' && job.exit_code !== null && Number(job.exit_code) !== 0);
        const label = failed ? 'Failed' : (states[job.status] || 'Result not confirmed');
        const statusClass = 'ep-status' + (failed ? ' ep-status-error' : job.running ? ' ep-status-pending' : '');
        setStatus(rows, label, statusClass);
        tell({job:Number(jobId), status:String(job.status || ''), running:Boolean(job.running), failed});
        const resultSection = document.getElementById('result-' + jobId);
        const resultStatus = resultSection && resultSection.querySelector('.ep-status');
        if (resultStatus) { resultStatus.textContent = label; resultStatus.className = statusClass; }
        if (!job.running) {
          pending.delete(jobId);
          const detail = root.querySelector('[data-ep-pending-result="' + jobId + '"]');
          if (detail) {
            detail.textContent = label + '. ';
            const button = document.createElement('button'); button.type = 'button'; button.className = 'ep-link'; button.textContent = 'View the full result';
            // The current GET already has this job's fragment. An identical anchor only scrolls;
            // explicitly reload the result page so the server renders the newly returned output.
            button.addEventListener('click', () => window.location.reload()); detail.appendChild(button);
          }
        }
      } catch (_) { /* Leave the last known status; never turn a network error into completion. */ }
    }
    if (attempts >= 60) pending.forEach((rows, jobId) => { setStatus(rows, 'Still waiting — refresh to check'); tell({job:Number(jobId), stopped:'late'}); });
    else if (pending.size) setTimeout(poll, Math.min(3000 + attempts * 500, 10000));
  }
  if (pending.size) setTimeout(poll, 1500);
})();
