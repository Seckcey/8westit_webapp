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
      if (opener && opener.isConnected) opener.focus();
    });
  });
  root.querySelectorAll('[data-ep-approval]').forEach(input => {
    const button = input.form.querySelector('[data-ep-approve-button]');
    if (!button) return;
    const sync = () => { button.disabled = input.value !== input.dataset.epApproval; };
    input.addEventListener('input', sync); sync();
  });
  root.querySelectorAll('[data-ep-confirm]').forEach(form => form.addEventListener('submit', event => {
    if (!window.confirm(form.dataset.epConfirm)) event.preventDefault();
  }));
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
  const pending = new Map();
  root.querySelectorAll('[data-ep-job]').forEach(row => pending.set(row.dataset.epJob, row));
  let attempts = 0;
  const states = {queued:'Waiting for device',running:'In progress',done:'Completed',error:'Failed',failed:'Failed',expired:'Timed out — result unconfirmed',canceled:'Canceled'};
  async function poll() {
    if (!pending.size || attempts >= 60) return;
    if (document.hidden) { setTimeout(poll, 10000); return; }
    attempts++;
    for (const [jobId, row] of pending) {
      try {
        const response = await fetch('agent_jobs.php?id=' + encodeURIComponent(agentId) + '&job=' + encodeURIComponent(jobId), {headers:{Accept:'application/json'},credentials:'same-origin',cache:'no-store'});
        if (response.status === 401 || response.status === 403 || response.status === 404) { pending.delete(jobId); row.querySelector('[data-ep-job-status]').textContent = 'Refresh to check access and status'; continue; }
        if (!response.ok) continue;
        const data = await response.json();
        if (!data.ok || !data.job || Number(data.job.id) !== Number(jobId)) continue;
        const job = data.job;
        const failed = ['error','failed'].includes(job.status) || (job.status === 'done' && job.exit_code !== null && Number(job.exit_code) !== 0);
        const label = failed ? 'Failed' : (states[job.status] || 'Result not confirmed');
        const status = row.querySelector('[data-ep-job-status]');
        status.textContent = label;
        status.className = 'ep-status' + (failed ? ' ep-status-error' : job.running ? ' ep-status-pending' : '');
        const resultSection = document.getElementById('result-' + jobId);
        const resultStatus = resultSection && resultSection.querySelector('.ep-status');
        if (resultStatus) { resultStatus.textContent = label; resultStatus.className = status.className; }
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
    if (attempts >= 60) pending.forEach(row => { row.querySelector('[data-ep-job-status]').textContent = 'Still waiting — refresh to check'; });
    else if (pending.size) setTimeout(poll, Math.min(3000 + attempts * 500, 10000));
  }
  if (pending.size) setTimeout(poll, 1500);
})();
