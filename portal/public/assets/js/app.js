/* 8 West IT RMM — dashboard interactivity (vanilla JS, no build step). */
(function () {
  'use strict';

  // Mobile navigation: hamburger toggle. Keyboard-operable (it is a real <button>, so Enter
  // and Space come free), closes on Escape / link click, and resets when the viewport grows
  // back to desktop. Null-safe: pages that render no topbar (login.php, setup.php) simply
  // skip the whole block. No innerHTML, no inline handlers, no server data touches the DOM.
  var navToggle = document.getElementById('nav-toggle');
  var topnav = document.getElementById('topnav');
  if (navToggle && topnav) {
    var mqNav = window.matchMedia('(max-width: 780px)');

    function isNavOpen() { return navToggle.getAttribute('aria-expanded') === 'true'; }

    function closeNav(refocus) {
      navToggle.setAttribute('aria-expanded', 'false');
      navToggle.setAttribute('aria-label', 'Open menu');
      topnav.classList.remove('is-open');
      // Escape must not strand focus inside a menu that is now hidden.
      if (refocus) navToggle.focus();
    }

    function openNav() {
      navToggle.setAttribute('aria-expanded', 'true');
      navToggle.setAttribute('aria-label', 'Close menu');
      topnav.classList.add('is-open');
    }

    navToggle.addEventListener('click', function () {
      if (isNavOpen()) closeNav(false);
      else openNav();
    });

    topnav.addEventListener('click', function (ev) {
      var t = ev.target;
      // Guard: a click target is not guaranteed to be an Element with .closest().
      if (t && typeof t.closest === 'function' && t.closest('a')) closeNav(false);
    });

    document.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape' && isNavOpen()) closeNav(true);
    });

    // Back at desktop the nav is always visible and the toggle is hidden, so the open state
    // must be cleared — otherwise aria-expanded stays "true" on a control nobody can see.
    function syncToViewport() { if (!mqNav.matches && isNavOpen()) closeNav(false); }
    if (mqNav.addEventListener) mqNav.addEventListener('change', syncToViewport);
    else if (mqNav.addListener) mqNav.addListener(syncToViewport); // Safari < 14
  }

  // Appearance: authenticated pages are governed by 8 West ID. Public setup/login
  // pages may use the last central value cached for pre-paint fallback.
  var root = document.documentElement;
  var centralPreferences = root.getAttribute('data-preferences-source') === '8west-id';
  function curTheme() {
    if (centralPreferences) return root.getAttribute('data-theme') || 'system';
    try { return localStorage.getItem('mp-theme') || 'system'; } catch (e) { return 'system'; }
  }
  function applyTheme(t) {
    root.setAttribute('data-theme', t);
    var btns = document.querySelectorAll('[data-theme-set]');
    for (var i = 0; i < btns.length; i++) {
      btns[i].classList.toggle('active', btns[i].getAttribute('data-theme-set') === t);
    }
  }
  applyTheme(curTheme());
  document.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-theme-set]');
    if (!b) return;
    if (centralPreferences) {
      window.location.href = 'https://id.8westit.com/settings.php';
      return;
    }
    var t = b.getAttribute('data-theme-set');
    try { localStorage.setItem('mp-theme', t); } catch (e) {}
    applyTheme(t);
  });
  if (window.matchMedia) {
    window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', function () {
      if (curTheme() === 'system') applyTheme('system'); // re-evaluate the media query
    });
  }

  // Copy-to-clipboard buttons.
  document.addEventListener('click', function (ev) {
    var btn = ev.target.closest('[data-copy]');
    if (!btn) return;
    var el = document.getElementById(btn.getAttribute('data-copy'));
    if (!el) return;
    var copyText = el.textContent.trim();
    var copy = navigator.clipboard && navigator.clipboard.writeText
      ? navigator.clipboard.writeText(copyText) : Promise.reject(new Error('Clipboard unavailable'));
    copy.then(function () {
      var t = btn.textContent; btn.textContent = 'Copied';
      setTimeout(function () { btn.textContent = t; }, 1200);
    }).catch(function () {
      // Keep the exact value available when browser clipboard permission is denied.
      for (var ancestor = el.parentElement; ancestor; ancestor = ancestor.parentElement) {
        if (ancestor.tagName === 'DETAILS') ancestor.open = true;
      }
      el.scrollIntoView({ block: 'center', behavior: 'instant' });
      var selection = window.getSelection();
      if (selection) {
        var range = document.createRange(); range.selectNodeContents(el);
        selection.removeAllRanges(); selection.addRange(range);
      }
      var old = btn.textContent; btn.textContent = 'Select & copy';
      setTimeout(function () { btn.textContent = old; }, 2500);
    });
  });

  // Contextual help opens only the existing authorized Westy bubble, with no new permission.
  document.addEventListener('click', function (ev) {
    var trigger = ev.target.closest('[data-mp-ask-westy]');
    if (!trigger) return;
    var bubble = document.getElementById('westy-bubble');
    var panel = document.getElementById('westy-panel');
    if (!bubble || !panel) return;
    if (panel.hidden) bubble.click();
    var field = panel.querySelector('textarea, input:not([type="hidden"])');
    if (field) field.focus();
  });

  // Show/hide the command textarea when "Restart" is chosen.
  var jobType = document.getElementById('job_type');
  var payloadWrap = document.getElementById('payload_wrap');
  if (jobType && payloadWrap) {
    var sync = function () { payloadWrap.style.display = jobType.value === 'restart' ? 'none' : ''; };
    jobType.addEventListener('change', sync); sync();
  }

  // Live status refresh on the dashboard (works across client/site folders).
  if (document.querySelector('.agents-grid')) {
    setInterval(function () {
      fetch('status.php', { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (d) {
          if (!d.ok) return;
          d.agents.forEach(function (a) {
            var link = document.querySelector('.agents-grid a[href="agent.php?id=' + a.id + '"]');
            if (!link) return;
            var tr = link.closest('tr');
            var dot = tr.querySelector('.dot');
            if (dot) dot.className = 'dot ' + (a.online ? 'dot-on' : 'dot-off');
            var ls = tr.querySelector('.cell-lastseen');
            if (ls) ls.textContent = a.last_seen;
          });
        }).catch(function () {});
    }, 20000);
  }

  // Live job status on the agent detail page. Reconciles rows IN PLACE from agent_jobs.php (status,
  // exit code, and output cell) and prepends genuinely new rows — replacing the old full-page
  // location.reload() on job-finish. The reload used to reset the Technician Workspace tab state and
  // blank the job/output panel; in-place updates avoid both, and the flicker, in classic mode too.
  var jobsTable = document.querySelector('.jobs-table');
  if (jobsTable) {
    var jobsAgentId = jobsTable.getAttribute('data-agent');
    var jobsBody = jobsTable.querySelector('tbody');
    // Plain-language labels (display only — data attributes, classes, and payloads keep raw values).
    // Mirrors mp_job_type_label()/mp_job_status_label() in portal/lib/render.php: change both together.
    var JOB_LABELS = { patch_scan: 'Windows Update scan', patch_install: 'Install updates',
      winget_upgrade: 'App upgrades', winget_install: 'Install app', winget_scan: 'App inventory scan',
      rustdesk_refresh: 'Remote-access repair', agent_update: 'Milepost agent update',
      powershell: 'PowerShell command', cmd: 'Command Prompt command', restart: 'Restart computer',
      message: 'Message to user', script: 'Saved script' };
    var STATUS_LABELS = { queued: 'Queued', running: 'Running', done: 'Done', error: 'Failed', expired: 'Expired' };
    var jobLabel = function (t) {
      if (JOB_LABELS[t]) return JOB_LABELS[t];
      return String(t || '').replace(/_/g, ' ');
    };
    var statusLabel = function (s) { return STATUS_LABELS[s] || String(s || ''); };
    // Exit-code cell mirrors agent.php's server render: — / green ✓ tag / ✗ N. Idempotent so the
    // 6s reconcile never churns an already-correct cell.
    var buildExitCell = function (td, code) {
      if (code === null || code === undefined) {
        if (td.firstElementChild || td.textContent !== '—') td.textContent = '—';
        return;
      }
      if (Number(code) === 0) {
        var have = td.firstElementChild;
        if (have && have.className === 'tag tag-done') return;
        td.textContent = '';
        var s = document.createElement('span'); s.className = 'tag tag-done'; s.textContent = '✓';
        td.appendChild(s);
      } else {
        var want = '✗ ' + String(Number(code));
        if (td.firstElementChild || td.textContent !== want) td.textContent = want;
      }
    };
    // Reconcile an output cell WITHOUT churning it: never touch it while its <details> is open
    // (a rebuild would collapse it and destroy any selection), leave it alone when the text is
    // unchanged, and never downgrade already-rendered full output to the poll's shorter/truncated
    // preview (agent_jobs.php caps output at 2000 chars; agent.php renders the full stored output).
    // Compare on CRLF/CR→LF-normalized text: the browser normalizes a server-rendered <pre>'s
    // textContent to LF, so a CRLF-heavy Windows full output just over the cap would otherwise look
    // "shorter" than the raw 2000-char preview and get replaced by it on the first poll tick. The
    // >= 2000 floor is the clean guard for that boundary (existing text already at/above the preview
    // cap can never be improved by a preview). Only genuinely new/longer output (re)builds a
    // collapsed <details>. `output` may be '' (→ em dash).
    var buildOutputCell = function (td, output) {
      var next = (output || '').replace(/\r\n?/g, '\n');
      var det = td.querySelector('details');
      if (det && det.open) return;                     // never disturb an open <details>
      var pre = td.querySelector('pre.out');
      if (!next) {                                      // no output → em-dash placeholder (no <details>)
        if (!pre && td.textContent === '—') return;    // already correct → leave alone
        td.textContent = '—'; return;
      }
      if (pre) {
        var have = pre.textContent.replace(/\r\n?/g, '\n');
        if (have === next) return;                     // unchanged → keep DOM (and any selection) intact
        if (have.length >= 2000) return;               // already at/above the 2000-char preview cap → never downgrade
        if (have.length >= next.length) return;        // don't replace full output with a shorter preview
      }
      td.textContent = '';
      var d2 = document.createElement('details');
      var sum = document.createElement('summary'); sum.textContent = 'view';
      var p2 = document.createElement('pre'); p2.className = 'out'; p2.textContent = next;
      d2.appendChild(sum); d2.appendChild(p2); td.appendChild(d2);
    };
    var makeJobRow = function (j) {
      var tr = document.createElement('tr'); tr.setAttribute('data-job', j.id);
      var cells = [String(j.id), jobLabel(j.job_type), null, null, null, null];
      for (var c = 0; c < 6; c++) { var td = document.createElement('td');
        if (c === 2) { var tag = document.createElement('span'); tag.className = 'tag tag-' + j.status;
          tag.textContent = statusLabel(j.status); td.appendChild(tag); }
        else if (c === 3) { buildExitCell(td, j.exit_code); }
        else if (c === 4) { td.className = 'muted';
          td.textContent = j.created_at ? humanAge(Math.floor(Date.now() / 1000) -
            Math.floor(Date.parse(j.created_at.replace(' ', 'T') + 'Z') / 1000)) : ''; }
        else if (c === 5) { buildOutputCell(td, j.output); }
        else { td.textContent = cells[c]; }
        tr.appendChild(td);
      }
      return tr;
    };
    var reconcileJobs = function () {
      fetch('agent_jobs.php?id=' + jobsAgentId, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
        .then(function (r) { return r.json(); })
        .then(function (d) {
          if (!d.ok || !d.jobs) return;
          for (var i = d.jobs.length - 1; i >= 0; i--) {   // oldest-first so prepends end newest-on-top
            var j = d.jobs[i];
            var tr = jobsTable.querySelector('tr[data-job="' + j.id + '"]');
            if (!tr) { if (jobsBody) jobsBody.insertBefore(makeJobRow(j), jobsBody.firstChild); continue; }
            var tag = tr.querySelector('.tag');
            if (tag) { tag.className = 'tag tag-' + j.status; tag.textContent = statusLabel(j.status); }
            if (tr.children[3]) buildExitCell(tr.children[3], j.exit_code);
            if (tr.children[5]) buildOutputCell(tr.children[5], j.output);
          }
        }).catch(function () {});
    };
    reconcileJobs();
    setInterval(reconcileJobs, 6000);
  }

  // Live metrics poller on the agent detail page (updates the Live card tiles in place).
  function fmtPct(v) { return String(Math.round(v * 10) / 10); }
  function humanUptime(secs) {
    var s = Math.max(0, Math.floor(secs));
    var d = Math.floor(s / 86400);
    var h = Math.floor((s % 86400) / 3600);
    var m = Math.floor((s % 3600) / 60);
    if (d > 0) return d + 'd ' + h + 'h';
    if (h > 0) return h + 'h ' + m + 'm';
    if (m > 0) return m + 'm';
    return '<1m';
  }
  function humanAge(s) { // mirrors $fmtAge() in agent.php
    s = Math.max(0, Math.floor(s));
    if (s < 60) return s + 's ago';
    if (s < 3600) return Math.floor(s / 60) + 'm ago';
    if (s < 86400) return Math.floor(s / 3600) + 'h ago';
    return Math.floor(s / 86400) + 'd ago';
  }
  function renderLive(box, d) {
    // The tile grid is always present; just toggle the "no metrics yet" hint so a fresh
    // agent's card becomes live in place (no reload) once data starts flowing.
    var hint = box.querySelector('[data-live-empty]');
    if (hint) hint.hidden = (d.source !== 'none');
    ['cpu', 'mem', 'disk_c'].forEach(function (key) {
      var v = d[key];
      var has = (v !== null && v !== undefined);
      var span = box.querySelector('[data-metric="' + key + '"]');
      var unit = box.querySelector('[data-unit="' + key + '"]');
      var bar = box.querySelector('[data-bar="' + key + '"]');
      if (span) span.textContent = has ? fmtPct(v) : '—';
      if (unit) unit.hidden = !has; // keep the "%" in sync with the value (no "— %" drift)
      if (bar) bar.style.width = (has ? Math.max(0, Math.min(100, v)) : 0) + '%';
    });
    var u = box.querySelector('[data-metric="uptime"]');
    if (u) u.textContent = (d.uptime_secs === null || d.uptime_secs === undefined) ? '—' : humanUptime(d.uptime_secs);
    var us = box.querySelector('[data-metric="user"]');
    if (us) us.textContent = d.logged_user ? d.logged_user : '—';
    var dot = box.querySelector('[data-live-dot]');
    if (dot) dot.className = 'dot ' + (d.online ? 'dot-on' : 'dot-off');
    var f = box.querySelector('[data-live-fresh]');
    if (f) {
      var hb = parseInt(box.getAttribute('data-heartbeat'), 10) || 60;
      var stale = false;
      if (d.source === 'realtime') f.textContent = 'live';
      else if (d.source === 'snapshot' && d.sampled_age_secs != null) {
        f.textContent = 'Updated ' + humanAge(d.sampled_age_secs);
        stale = d.sampled_age_secs > Math.max(60, hb) * 2.5;
      } else f.textContent = '—';
      f.classList.toggle('mp-stale', stale);
    }
  }
  var liveBox = document.querySelector('[data-agent-live]');
  if (liveBox) {
    var liveId = liveBox.getAttribute('data-agent-live');
    var pull = function () {
      fetch('agent_live.php?id=' + liveId, { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (d) { if (!d.ok) return; renderLive(liveBox, d); })
        .catch(function () {});
    };
    pull();
    setInterval(pull, 7000);
  }

  // Performance history chart on the agent detail page (dependency-free SVG line chart).
  // Reads metrics_history.php: a dynamic % family (CPU/Memory + every disk volume) is charted,
  // and the non-% gauges (network / SMART health / temperature) show as a latest-value readout.
  var chartCard = document.querySelector('[data-metric-history]');
  if (chartCard) {
    var histId    = chartCard.getAttribute('data-metric-history');
    // Optional source override (same response shape): the NOC page points this at its
    // fleet-average endpoint so the identical chart/legend/empty handling is reused.
    var histSrc   = chartCard.getAttribute('data-metric-history-src') || '';
    var canvas    = chartCard.querySelector('[data-chart-canvas]');
    var legendEl  = chartCard.querySelector('[data-chart-legend]');
    var extrasEl  = chartCard.querySelector('[data-chart-extras]');
    var emptyEl   = chartCard.querySelector('[data-chart-empty]');
    var rangeBtns = chartCard.querySelectorAll('.mp-range button');
    var curRange  = '24h';
    var reqSeq    = 0; // drop out-of-order responses when the range is switched quickly
    var DISK_PALETTE = ['var(--green)', 'var(--blue-light)', 'var(--red)', 'var(--slate)', 'var(--amber)'];

    var pad2 = function (n) { return (n < 10 ? '0' : '') + n; };
    function timeLabel(ts, range) {
      var d = new Date(ts * 1000);
      if (range === '7d') return (d.getMonth() + 1) + '/' + d.getDate();
      return pad2(d.getHours()) + ':' + pad2(d.getMinutes());
    }
    // Stable color per series: CPU/Memory fixed (match the live tiles), disks cycle a palette.
    function colorize(pct) {
      var di = 0;
      return (pct || []).map(function (s) {
        var c = s.key === 'cpu' ? 'var(--blue)'
              : s.key === 'mem' ? 'var(--amber)'
              : DISK_PALETTE[(di++) % DISK_PALETTE.length];
        return { s: s, color: c };
      });
    }
    function hasPct(series) { return series.some(function (it) { return it.s.points && it.s.points.length; }); }

    function buildSvg(d, series) {
      var W = 720, H = 220, padL = 30, padR = 10, padT = 10, padB = 22;
      var plotW = W - padL - padR, plotH = H - padT - padB;
      var from = d.from, now = Math.floor(Date.now() / 1000);
      var span = Math.max(1, now - from);
      function x(ts) { return padL + ((ts - from) / span) * plotW; }
      function y(v) { return padT + (1 - Math.max(0, Math.min(100, v)) / 100) * plotH; }
      var p = ['<svg viewBox="0 0 ' + W + ' ' + H + '" role="img" aria-label="Performance history">'];
      [0, 25, 50, 75, 100].forEach(function (g) {
        var yy = y(g).toFixed(1);
        p.push('<line class="mp-grid" x1="' + padL + '" y1="' + yy + '" x2="' + (W - padR) + '" y2="' + yy + '"/>');
        p.push('<text class="mp-axis" x="' + (padL - 4) + '" y="' + (y(g) + 3).toFixed(1) + '" text-anchor="end">' + g + '</text>');
      });
      var ticks = 4;
      for (var i = 0; i <= ticks; i++) {
        var ts = from + (span * i / ticks), xx = x(ts).toFixed(1);
        var anchor = i === 0 ? 'start' : (i === ticks ? 'end' : 'middle');
        p.push('<text class="mp-axis" x="' + xx + '" y="' + (H - 6) + '" text-anchor="' + anchor + '">' + timeLabel(ts, d.range) + '</text>');
      }
      // Colors come from a fixed client-side palette (never server strings) so this innerHTML is safe.
      series.forEach(function (it) {
        var pts = it.s.points || [];
        if (!pts.length) return;
        if (pts.length === 1) {
          // A lone sample renders invisibly as a polyline — draw a dot so it is visible.
          p.push('<circle cx="' + x(pts[0][0]).toFixed(1) + '" cy="' + y(pts[0][1]).toFixed(1) + '" r="2.6" fill="' + it.color + '"/>');
          return;
        }
        var line = pts.map(function (pt) { return x(pt[0]).toFixed(1) + ',' + y(pt[1]).toFixed(1); }).join(' ');
        p.push('<polyline class="mp-line" style="stroke:' + it.color + '" points="' + line + '"/>');
      });
      p.push('</svg>');
      return p.join('');
    }

    // Legend + extras are built as DOM nodes (textContent) so server-derived labels/instances can
    // never inject markup, even though the portal already sanitizes metric keys/instances on ingest.
    function renderLegend(series) {
      legendEl.textContent = '';
      series.forEach(function (it) {
        var pts = it.s.points || [];
        var last = pts.length ? pts[pts.length - 1][1] : null;
        var span = document.createElement('span'); span.className = 'mp-leg';
        var dot = document.createElement('span'); dot.className = 'dot'; dot.style.background = it.color;
        var b = document.createElement('b'); b.textContent = (last === null ? '—' : fmtPct(last) + '%');
        span.appendChild(dot);
        span.appendChild(document.createTextNode(' ' + it.s.label + ' '));
        span.appendChild(b);
        legendEl.appendChild(span);
      });
    }
    function fmtRate(kbps) {
      if (kbps >= 1000) return (kbps / 1000).toFixed(1) + ' Mbps';
      return Math.round(kbps) + ' kbps';
    }
    function fmtGb(g) { return (g >= 100 ? Math.round(g) : Math.round(g * 10) / 10) + ' GB'; }
    function chip(label, value) {
      var el = document.createElement('span'); el.className = 'mp-extra';
      var k = document.createElement('span'); k.className = 'mp-extra-k'; k.textContent = label;
      var b = document.createElement('b'); b.textContent = value;
      el.appendChild(k); el.appendChild(b); return el;
    }
    function renderExtras(latest) {
      if (!extrasEl) return;
      extrasEl.textContent = '';
      if (!latest || !latest.length) { extrasEl.hidden = true; return; }
      var by = {};
      latest.forEach(function (l) { (by[l.key] = by[l.key] || []).push(l); });
      var chips = [];
      if (by.net_down_kbps || by.net_up_kbps) {
        var down = by.net_down_kbps ? by.net_down_kbps[0].value : 0;
        var up = by.net_up_kbps ? by.net_up_kbps[0].value : 0;
        chips.push(chip('Network', '↓ ' + fmtRate(down) + '   ↑ ' + fmtRate(up)));
      }
      (by.disk_free_gb || []).forEach(function (d) {
        chips.push(chip('Disk ' + d.instance + ' free', fmtGb(d.value)));
      });
      (by.disk_health || []).forEach(function (h) {
        var multi = (by.disk_health || []).length > 1;
        chips.push(chip('Disk health' + (multi ? ' ' + h.instance : ''), h.value >= 1 ? 'OK' : 'At risk'));
      });
      (by.temp_c || []).forEach(function (t) {
        var multi = (by.temp_c || []).length > 1;
        chips.push(chip('Temp' + (multi ? ' ' + t.instance : ''), Math.round(t.value) + '°C'));
      });
      if (!chips.length) { extrasEl.hidden = true; return; }
      chips.forEach(function (c) { extrasEl.appendChild(c); });
      extrasEl.hidden = false;
    }

    function loadChart() {
      var myReq = ++reqSeq;
      fetch((histSrc !== '' ? histSrc + '?range=' + curRange
                            : 'metrics_history.php?id=' + histId + '&range=' + curRange),
            { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (d) {
          if (myReq !== reqSeq || !d || !d.ok) return; // ignore stale/out-of-order responses
          var series = colorize(d.pct);
          var anyPct = hasPct(series);
          var anyLatest = d.latest && d.latest.length;
          if (!anyPct && !anyLatest) {
            canvas.innerHTML = ''; legendEl.textContent = '';
            if (extrasEl) { extrasEl.hidden = true; extrasEl.textContent = ''; }
            if (emptyEl) emptyEl.hidden = false;
            return;
          }
          if (emptyEl) emptyEl.hidden = true;
          renderLegend(series);
          canvas.innerHTML = anyPct ? buildSvg(d, series) : '';
          renderExtras(d.latest);
        }).catch(function () {});
    }
    for (var bi = 0; bi < rangeBtns.length; bi++) {
      rangeBtns[bi].addEventListener('click', function (ev) {
        var b = ev.currentTarget;
        curRange = b.getAttribute('data-range');
        for (var j = 0; j < rangeBtns.length; j++) {
          var on = rangeBtns[j] === b;
          rangeBtns[j].classList.toggle('active', on);
          rangeBtns[j].setAttribute('aria-pressed', on ? 'true' : 'false');
        }
        loadChart();
      });
    }
    loadChart();
    setInterval(loadChart, 60000);
  }

  // ── Phase 5.3 UI redesign — shared clarity helpers ──────────────────────────────────────────
  // Toast confirmation: one reusable element, text set via textContent only. Pages call
  // window.mpToast('Saved') after a successful action instead of relying on silent re-renders.
  var toastEl = null, toastTimer = null;
  window.mpToast = function (msg) {
    if (!toastEl) {
      toastEl = document.createElement('div');
      toastEl.className = 'mp-toast';
      toastEl.setAttribute('role', 'status');
      document.body.appendChild(toastEl);
    }
    toastEl.textContent = String(msg || '');
    toastEl.classList.add('show');
    if (toastTimer) clearTimeout(toastTimer);
    toastTimer = setTimeout(function () { toastEl.classList.remove('show'); }, 2600);
  };

  // Masked secrets: <span class="mp-secret" data-hidden="1"><code id="x" data-secret="...">••••</code>
  // <button data-reveal="x">Reveal</button></span>. The real value lives in data-secret and is only
  // put on screen after an explicit click; clicking again re-masks. textContent only — never HTML.
  document.addEventListener('click', function (ev) {
    var btn = ev.target && ev.target.closest ? ev.target.closest('[data-reveal]') : null;
    if (!btn) return;
    var code = document.getElementById(btn.getAttribute('data-reveal'));
    if (!code) return;
    var wrap = code.closest('.mp-secret');
    var hidden = wrap && wrap.getAttribute('data-hidden') === '1';
    if (hidden) {
      code.textContent = code.getAttribute('data-secret') || '';
      if (wrap) wrap.setAttribute('data-hidden', '0');
      btn.textContent = 'Hide';
    } else {
      code.textContent = '••••••••';
      if (wrap) wrap.setAttribute('data-hidden', '1');
      btn.textContent = 'Reveal';
    }
  });

  // ── Phase 5.4: global command palette (Ctrl/Cmd-K) ─────────────────────────────────────────
  // Keyboard-first jump to any page or device. Data comes from palette_data.php (session-authed,
  // labels only) fetched lazily on first open and cached for the page's lifetime. All rows are
  // built with createElement/textContent — server strings never reach innerHTML.
  var palEl = null, palInput = null, palList = null, palData = null, palSel = 0, palItems = [];

  function palBuild() {
    palEl = document.createElement('div');
    palEl.className = 'mp-palette';
    palEl.setAttribute('role', 'dialog');
    palEl.setAttribute('aria-label', 'Command palette');
    var box = document.createElement('div');
    box.className = 'mp-palette-box';
    palInput = document.createElement('input');
    palInput.type = 'search';
    palInput.placeholder = 'Jump to a page or computer…';
    palInput.setAttribute('aria-label', 'Search pages and computers');
    palList = document.createElement('ul');
    palList.className = 'mp-palette-list';
    box.appendChild(palInput);
    box.appendChild(palList);
    palEl.appendChild(box);
    document.body.appendChild(palEl);
    palEl.addEventListener('mousedown', function (ev) { if (ev.target === palEl) palClose(); });
    palInput.addEventListener('input', palRender);
    palInput.addEventListener('keydown', function (ev) {
      if (ev.key === 'ArrowDown') { ev.preventDefault(); palMove(1); }
      else if (ev.key === 'ArrowUp') { ev.preventDefault(); palMove(-1); }
      else if (ev.key === 'Enter') { ev.preventDefault(); palGo(); }
      else if (ev.key === 'Escape') { palClose(); }
    });
  }

  function palOpen() {
    if (!palEl) palBuild();
    palEl.classList.add('open');
    palInput.value = '';
    palSel = 0;
    if (palData) { palRender(); }
    else {
      fetch('palette_data.php', { credentials: 'same-origin' })
        .then(function (r) { return r.json(); })
        .then(function (d) { if (d && d.ok) { palData = d; palRender(); } })
        .catch(function () {});
    }
    palInput.focus();
  }
  function palClose() { if (palEl) palEl.classList.remove('open'); }

  function palRender() {
    if (!palData) return;
    var q = (palInput.value || '').toLowerCase().trim();
    palItems = [];
    var i;
    for (i = 0; i < palData.pages.length; i++) {
      var p = palData.pages[i];
      if (q === '' || p.label.toLowerCase().indexOf(q) !== -1) {
        palItems.push({ kind: 'Page', label: p.label, sub: '', href: p.href });
      }
    }
    for (i = 0; i < palData.devices.length && palItems.length < 12; i++) {
      var dv = palData.devices[i];
      var hay = (dv.label + ' ' + (dv.client || '')).toLowerCase();
      if (q !== '' && hay.indexOf(q) !== -1) {
        palItems.push({ kind: 'Device', label: dv.label, sub: dv.client || '', href: 'agent.php?id=' + dv.id });
      }
    }
    palItems = palItems.slice(0, 12);
    if (palSel >= palItems.length) palSel = Math.max(0, palItems.length - 1);
    palList.textContent = '';
    for (i = 0; i < palItems.length; i++) {
      (function (it, idx) {
        var li = document.createElement('li');
        li.className = idx === palSel ? 'active' : '';
        var kind = document.createElement('span'); kind.className = 'mp-pal-kind'; kind.textContent = it.kind;
        var lbl = document.createElement('span'); lbl.textContent = it.label;
        li.appendChild(kind); li.appendChild(lbl);
        if (it.sub) { var sub = document.createElement('span'); sub.className = 'mp-pal-sub'; sub.textContent = it.sub; li.appendChild(sub); }
        li.addEventListener('mousedown', function (ev) { ev.preventDefault(); palSel = idx; palGo(); });
        palList.appendChild(li);
      })(palItems[i], i);
    }
  }
  function palMove(delta) {
    if (!palItems.length) return;
    palSel = (palSel + delta + palItems.length) % palItems.length;
    palRender();
  }
  function palGo() {
    var it = palItems[palSel];
    if (it) window.location.href = it.href;
  }

  document.addEventListener('keydown', function (ev) {
    if ((ev.ctrlKey || ev.metaKey) && (ev.key === 'k' || ev.key === 'K')) {
      ev.preventDefault();
      if (palEl && palEl.classList.contains('open')) palClose(); else palOpen();
    }
  });

  // Local-time display: any <span data-utc="YYYY-MM-DD HH:MM[:SS]"> gets its text replaced with the
  // viewer's local date/time (title keeps the original UTC for reference). Display only — every
  // stored/submitted value stays UTC per the DB convention.
  var utcEls = document.querySelectorAll('[data-utc]');
  for (var ui = 0; ui < utcEls.length; ui++) {
    (function (el) {
      var raw = el.getAttribute('data-utc');
      if (!raw) return;
      var ms = Date.parse(raw.replace(' ', 'T') + (raw.length <= 16 ? ':00' : '') + 'Z');
      if (isNaN(ms)) return;
      var d = new Date(ms);
      el.title = raw + ' UTC';
      el.textContent = d.toLocaleString(undefined, { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
    })(utcEls[ui]);
  }

  // ── UX sweep #2: resizable desktop sidebar ─────────────────────────────────────────────────
  // Drag the sidebar's right edge to resize (persisted as mp-sidebar-w); double-click resets.
  // The handle is display:none at <=780px, so the mobile hamburger layout is untouched. Null-safe:
  // pages without a topbar (login.php, setup.php) never create the handle. No innerHTML anywhere.
  var mpSidebar = document.querySelector('header.topbar');
  if (mpSidebar) {
    var SIDE_KEY = 'mp-sidebar-w', SIDE_MIN = 180, SIDE_MAX = 420, SIDE_DEF = 246;
    var sideRoot = document.documentElement;
    var sideCur = SIDE_DEF;
    function sideApply(w) {
      if (w === null) sideRoot.style.removeProperty('--mp-sidebar-w');
      else sideRoot.style.setProperty('--mp-sidebar-w', w + 'px');
    }
    function sideSet(w, persist) {
      sideCur = Math.max(SIDE_MIN, Math.min(SIDE_MAX, Math.round(w)));
      sideApply(sideCur);
      if (persist) { try { localStorage.setItem(SIDE_KEY, String(sideCur)); } catch (e) {} }
    }
    try {
      var sideStored = parseInt(localStorage.getItem(SIDE_KEY), 10);
      if (!isNaN(sideStored)) sideSet(sideStored, false);
    } catch (e) {}
    var sideHandle = document.createElement('div');
    sideHandle.className = 'mp-side-resize';
    sideHandle.setAttribute('role', 'separator');
    sideHandle.setAttribute('aria-orientation', 'vertical');
    sideHandle.setAttribute('aria-label', 'Resize sidebar');
    sideHandle.setAttribute('tabindex', '0');
    sideHandle.title = 'Drag to resize the sidebar · double-click to reset';
    document.body.appendChild(sideHandle);
    var sideDragging = false;
    sideHandle.addEventListener('pointerdown', function (ev) {
      sideDragging = true;
      if (sideHandle.setPointerCapture) sideHandle.setPointerCapture(ev.pointerId);
      document.body.classList.add('mp-side-dragging');
      ev.preventDefault();
    });
    sideHandle.addEventListener('pointermove', function (ev) {
      if (sideDragging) sideSet(ev.clientX, false);
    });
    function sideDragEnd() {
      if (!sideDragging) return;
      sideDragging = false;
      document.body.classList.remove('mp-side-dragging');
      try { localStorage.setItem(SIDE_KEY, String(sideCur)); } catch (e) {}
    }
    sideHandle.addEventListener('pointerup', sideDragEnd);
    sideHandle.addEventListener('pointercancel', sideDragEnd);
    sideHandle.addEventListener('dblclick', function () {
      sideCur = SIDE_DEF;
      try { localStorage.removeItem(SIDE_KEY); } catch (e) {}
      sideApply(null);
    });
    sideHandle.addEventListener('keydown', function (ev) {
      if (ev.key === 'ArrowLeft') { ev.preventDefault(); sideSet(sideCur - 16, true); }
      else if (ev.key === 'ArrowRight') { ev.preventDefault(); sideSet(sideCur + 16, true); }
      else if (ev.key === 'Home') { ev.preventDefault(); sideCur = SIDE_DEF; try { localStorage.removeItem(SIDE_KEY); } catch (e) {} sideApply(null); }
    });
  }

  // ── UX sweep #3: script-library view menu (list / details / grid) ──────────────────────────
  // A [data-viewmenu] button strip drives the data-view attribute on every [data-viewtarget]
  // container on the page; the chosen view persists as mp-lib-view (shared across library pages).
  var viewMenu = document.querySelector('[data-viewmenu]');
  if (viewMenu) {
    var VIEW_KEY = 'mp-lib-view', VIEWS = ['list', 'details', 'grid'];
    function applyView(v) {
      var targets = document.querySelectorAll('[data-viewtarget]');
      for (var i = 0; i < targets.length; i++) targets[i].setAttribute('data-view', v);
      var btns = viewMenu.querySelectorAll('[data-view-set]');
      for (var j = 0; j < btns.length; j++) {
        var on = btns[j].getAttribute('data-view-set') === v;
        btns[j].classList.toggle('is-on', on);
        btns[j].setAttribute('aria-pressed', on ? 'true' : 'false');
      }
    }
    viewMenu.addEventListener('click', function (ev) {
      var b = ev.target && ev.target.closest ? ev.target.closest('[data-view-set]') : null;
      if (!b) return;
      var v = b.getAttribute('data-view-set');
      try { localStorage.setItem(VIEW_KEY, v); } catch (e) {}
      applyView(v);
    });
    var savedView = 'details';
    try { var vv = localStorage.getItem(VIEW_KEY); if (VIEWS.indexOf(vv) >= 0) savedView = vv; } catch (e) {}
    applyView(savedView);
  }

  // Sortable table headers (details view): click/Enter on a th sorts tbody rows by that column.
  // Numeric-aware; a cell can carry data-sortval (e.g. a UTC datetime) to sort by instead of its
  // display text. Pure DOM reordering of existing rows — nothing is rebuilt, no innerHTML.
  var sortTables = document.querySelectorAll('table[data-sortable]');
  for (var sti = 0; sti < sortTables.length; sti++) {
    (function (tbl) {
      var ths = tbl.querySelectorAll('thead th');
      var cellKey = function (tr, idx) {
        var td = tr.children[idx];
        if (!td) return '';
        return (td.getAttribute('data-sortval') || td.textContent).trim();
      };
      for (var i = 0; i < ths.length; i++) {
        (function (th, idx) {
          if (!th.textContent.trim()) return;   // empty header (actions column) stays unsortable
          th.classList.add('mp-sortable');
          th.setAttribute('tabindex', '0');
          th.setAttribute('role', 'button');
          th.title = 'Sort by ' + th.textContent.trim();
          var doSort = function () {
            var body = tbl.querySelector('tbody');
            if (!body) return;
            var dir = th.getAttribute('data-sort') === 'asc' ? 'desc' : 'asc';
            for (var k = 0; k < ths.length; k++) ths[k].removeAttribute('data-sort');
            th.setAttribute('data-sort', dir);
            var rows = [].slice.call(body.children);
            rows.sort(function (a, b) {
              var ta = cellKey(a, idx), tb = cellKey(b, idx);
              var na = parseFloat(ta.replace(/[^0-9.\-]/g, '')), nb = parseFloat(tb.replace(/[^0-9.\-]/g, ''));
              var c;
              if (!isNaN(na) && !isNaN(nb) && /^[^A-Za-z]*$/.test(ta) && /^[^A-Za-z]*$/.test(tb)) c = na - nb;
              else c = ta.localeCompare(tb, undefined, { sensitivity: 'base', numeric: true });
              return dir === 'asc' ? c : -c;
            });
            for (var m = 0; m < rows.length; m++) body.appendChild(rows[m]);
          };
          th.addEventListener('click', doSort);
          th.addEventListener('keydown', function (ev) {
            if (ev.key === 'Enter' || ev.key === ' ') { ev.preventDefault(); doSort(); }
          });
        })(ths[i], i);
      }
    })(sortTables[sti]);
  }
})();

/* Exact-interface SNMP history. Data stays tenant/client/device/interface scoped server-side;
   this presentation layer only draws returned rate points and never combines ports. */
(function () {
  var triggers = document.querySelectorAll('[data-snmp-interface-history]');
  if (!triggers.length) return;
  var ns = 'http://www.w3.org/2000/svg';
  var chartKeys = {
    traffic: ['in_bps', 'out_bps'],
    reliability: ['in_errors_per_sec', 'out_errors_per_sec', 'in_discards_per_sec', 'out_discards_per_sec']
  };

  function svgNode(name, attrs) {
    var node = document.createElementNS(ns, name);
    Object.keys(attrs || {}).forEach(function (key) { node.setAttribute(key, String(attrs[key])); });
    return node;
  }

  function clear(node) { while (node.firstChild) node.removeChild(node.firstChild); }

  function draw(svg, payload, kind) {
    clear(svg); svg.setAttribute('viewBox', '0 0 720 220');
    var keys = chartKeys[kind], all = [], series = payload.series || {};
    keys.forEach(function (key) {
      var points = Array.isArray(series[key]) ? series[key] : [];
      points.forEach(function (point) {
        var stamp = String(point.at || '').replace(' ', 'T') + 'Z';
        var at = Date.parse(stamp), value = Number(point.value);
        if (isFinite(at) && isFinite(value) && value >= 0) all.push({ key: key, at: at, value: value });
      });
    });
    if (!all.length) {
      var empty = svgNode('text', { x: 360, y: 112, 'text-anchor': 'middle', class: 'network-interface-chart-empty' });
      empty.textContent = 'No current-rate samples in this range'; svg.appendChild(empty); return 0;
    }
    var minAt = Math.min.apply(null, all.map(function (p) { return p.at; }));
    var maxAt = Math.max.apply(null, all.map(function (p) { return p.at; }));
    var maxValue = Math.max.apply(null, all.map(function (p) { return p.value; }));
    if (maxAt === minAt) maxAt = minAt + 1;
    if (maxValue <= 0) maxValue = 1;
    svg.appendChild(svgNode('line', { x1: 48, y1: 190, x2: 706, y2: 190, class: 'network-interface-chart-axis' }));
    svg.appendChild(svgNode('line', { x1: 48, y1: 18, x2: 48, y2: 190, class: 'network-interface-chart-axis' }));
    var maxLabel = svgNode('text', { x: 44, y: 20, 'text-anchor': 'end', class: 'network-interface-chart-label' });
    maxLabel.textContent = maxValue.toLocaleString(undefined, { maximumFractionDigits: 2 }); svg.appendChild(maxLabel);
    keys.forEach(function (key) {
      var points = all.filter(function (p) { return p.key === key; }).sort(function (a, b) { return a.at - b.at; });
      if (!points.length) return;
      var coords = points.map(function (point) {
        var x = 48 + ((point.at - minAt) / (maxAt - minAt)) * 658;
        var y = 190 - (point.value / maxValue) * 162;
        return x.toFixed(2) + ',' + y.toFixed(2);
      }).join(' ');
      svg.appendChild(svgNode('polyline', { points: coords, class: 'network-interface-chart-line is-' + key.replace(/_/g, '-') }));
    });
    return all.length;
  }

  function setRange(panel, range) {
    var buttons = panel.querySelectorAll('[data-history-range]');
    for (var i = 0; i < buttons.length; i++) {
      var active = buttons[i].getAttribute('data-history-range') === range;
      buttons[i].classList.toggle('is-on', active);
      buttons[i].setAttribute('aria-pressed', active ? 'true' : 'false');
    }
  }

  function load(panel, range) {
    var state = panel._snmpHistory;
    if (!state) return;
    state.sequence = (state.sequence || 0) + 1;
    var sequence = state.sequence, status = panel.querySelector('[data-history-status]');
    setRange(panel, range); state.range = range; status.textContent = 'Loading saved interface history…';
    var query = new URLSearchParams({ client_id: state.clientId, device_id: state.deviceId, if_index: state.ifIndex, range: range });
    fetch('snmp_interface_history_data.php?' + query.toString(), { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
      .then(function (response) { if (!response.ok) throw new Error('request failed'); return response.json(); })
      .then(function (payload) {
        if (sequence !== state.sequence || !payload || payload.ok !== true) return;
        var traffic = draw(panel.querySelector('[data-history-chart="traffic"]'), payload, 'traffic');
        var reliability = draw(panel.querySelector('[data-history-chart="reliability"]'), payload, 'reliability');
        var tier = payload.source === 'raw' ? 'raw samples' : String(payload.bucket_kind || 'saved') + ' averages';
        status.textContent = (traffic + reliability) + ' rate points shown from ' + tier + '. Reset, unavailable, and learning samples are intentionally omitted.';
      })
      .catch(function () { if (sequence === state.sequence) status.textContent = 'Interface history could not be loaded.'; });
  }

  for (var i = 0; i < triggers.length; i++) triggers[i].addEventListener('click', function () {
    var panel = document.getElementById(this.getAttribute('data-panel-id'));
    if (!panel) return;
    panel.hidden = false;
    panel._snmpHistory = {
      clientId: this.getAttribute('data-client-id'), deviceId: this.getAttribute('data-device-id'),
      ifIndex: this.getAttribute('data-if-index'), name: this.getAttribute('data-interface-name'), sequence: 0
    };
    var title = panel.querySelector('[data-history-title]');
    if (title) title.textContent = panel._snmpHistory.name + ' history';
    load(panel, '24h'); panel.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  });

  var panels = document.querySelectorAll('.network-interface-history-panel');
  for (var p = 0; p < panels.length; p++) panels[p].addEventListener('click', function (event) {
    var button = event.target && event.target.closest ? event.target.closest('[data-history-range]') : null;
    if (button && this.contains(button)) load(this, button.getAttribute('data-history-range'));
  });
})();

/* 8 West IT 365 app drawer — open/close for the Office-style waffle in the topbar.
   Ported from 8 West ID's dropdown behaviour: click toggles, an outside click or Escape closes,
   and aria-expanded always tracks the panel so screen readers are never told the wrong state.
   Presentation only — every tile is a plain link rendered server-side. */
(function () {
  var root = document.querySelector('[data-app-drawer]');
  if (!root) return;
  var button = root.querySelector('[data-app-drawer-button]');
  var panel = root.querySelector('[data-app-drawer-panel]');
  if (!button || !panel) return;

  function close() {
    if (panel.hidden) return;
    panel.hidden = true;
    button.setAttribute('aria-expanded', 'false');
  }

  button.addEventListener('click', function (event) {
    event.stopPropagation();
    var open = panel.hidden;
    panel.hidden = !open;
    button.setAttribute('aria-expanded', String(open));
  });

  document.addEventListener('click', function (event) {
    if (!root.contains(event.target)) close();
  });

  document.addEventListener('keydown', function (event) {
    if (event.key === 'Escape') { close(); button.focus(); }
  });
})();
