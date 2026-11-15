/* The history on a computer's Activity tab: the same rows on Windows, Mac and Linux (P16 slice 4).
 *
 * It reads agent_timeline.php, whose output is pinned byte for byte, and draws its events newest first under
 * a heading for each day, each at the time it happened on the reader's own clock, with a filter by kind and
 * "Show earlier". Any rewording happens here. Built with createElement and textContent only.
 *
 * What the page says on [data-timeline]:
 *   data-timeline="<computer id>"
 *   data-tl-auto       read the history at once (the Mac and Linux page, where Activity is a page of its
 *                      own). Without it, the history is read when the Activity tab first opens: the Windows
 *                      page sets data-tl-wanted, or sends "mp:activity-open" once this script is running.
 *   data-tl-platform="macos|linux" and data-tl-jobs='{"<job id>":[title, result link, operation]}': the
 *                      Mac and Linux page names its recent checks and actions, which the history knows only
 *                      by their job type, and links each one to the result that page prints.
 * "View result" on the Windows page sends "mp:activity-result" with {job, title}, and the page opens that
 * job's result in its Run tab.
 */
(function () {
  'use strict';
  function el(tag, cls, txt) { var n = document.createElement(tag); if (cls) n.className = cls;
    if (txt !== undefined && txt !== null) n.textContent = txt; return n; }

  /* ── The words for a row and the clock it is told on. The Windows page's own script uses them too, for its
     Run tab and its times (window.mpComputerActivity, set below), so this file loads before that script. ── */
  var SEV = { critical: 'tag-sev-critical', warning: 'tag-sev-warning', ok: 'tag-done', info: 'tag-sev-info' };
  // Plain words for what the activity feed sends as keys. Display only: the feed itself is unchanged.
  var TL_STATUS = { done: 'Finished', error: 'Failed', expired: 'Expired', queued: 'Waiting', running: 'Running',
                    open: 'Open', acked: 'Being reviewed', resolved: 'Resolved', ran: 'Ran' };
  // A job type the feed sends with no label, in the words Recent commands uses (mp_job_type_label(), render.php).
  var TL_JOB = { script: 'Saved script', agent_update: 'Milepost agent update', winget_upgrade: 'App upgrades',
                 patch_install: 'Install updates', patch_scan: 'Windows Update scan' };
  // The feed's own fixed sentences, one by one. Nothing else is reworded: a quick action, a script or
  // an automation keeps the name a person gave it, whatever words it contains.
  var TL_TITLE = { 'Device enrolled': 'Computer enrolled', 'Device archived': 'Computer archived' };
  var TL_DETAIL = { 'Automated self-heal script ran on this device.': 'Automated self-heal script ran on this computer.',
                    'Current endpoint generation passed.': 'This computer passed verification as it is set up now.',
                    'Remote In remains withheld.': 'Remote access stays off.' };
  // A check or action on a Mac or Linux computer that is older than the ones its page names.
  var TL_NATIVE_JOB = { macos: 'Mac action', linux: 'Linux action' };
  /* A check or action the Mac and Linux page names, by its job id: [title, result link, operation]. */
  function tlNativeJob(native, ev) {
    var key = String(ev.job_id || '');
    return key !== '' && Object.prototype.hasOwnProperty.call(native.jobs, key) ? native.jobs[key] : null;
  }
  /* The Mac and Linux page's names, from its data-tl-platform and data-tl-jobs. Only an entry that is
     [title, a link to a result on this page, operation] is kept; on any other page, nothing. */
  function tlNativeNames(platform, given) {
    if (platform !== 'macos' && platform !== 'linux') return null;
    var parsed = {}, jobs = {};
    try { parsed = JSON.parse(given || '{}') || {}; } catch (e) { parsed = {}; }
    Object.keys(parsed).forEach(function (key) {
      var job = parsed[key];
      if (/^[0-9]+$/.test(key) && Array.isArray(job) && typeof job[0] === 'string' && typeof job[2] === 'string'
          && typeof job[1] === 'string' && /^native_device\.php\?id=[0-9]+&tab=activity&job=[0-9]+#result-[0-9]+$/.test(job[1])) jobs[key] = job;
    });
    return { platform: platform, jobs: jobs };
  }
  /* What a row says. `native` is the Mac and Linux page's names (above), or nothing on the Windows page. */
  function tlPlain(ev, native) {
    var title = ev.title || '', detail = ev.detail || '';
    if (ev.type === 'alert') return { title: 'Alert', detail: detail };          // the reading itself says what it was about
    if (native && ev.source === 'jobs') {
      // the history names a Mac or Linux check by its job type; the page knows what it was
      var known = tlNativeJob(native, ev);
      if (known) title = known[0];
      else if (title === native.platform + '_operation') title = TL_NATIVE_JOB[native.platform];
    }
    if (ev.type === 'command') {
      // a command with no label in the feed arrives as its job type key
      if (/^[a-z0-9_]+$/.test(title)) title = TL_JOB[title] || (title.charAt(0).toUpperCase() + title.slice(1).replace(/_/g, ' '));
    }
    if (ev.source === 'jobs') {
      var code = / · exit (-?[0-9]+)$/.exec(detail);
      detail = !code ? '' : (code[1] === '0' ? 'Completed without an error.' : 'Ended with error code ' + code[1] + '.');
    }
    if (ev.source === 'audit' && Object.prototype.hasOwnProperty.call(TL_TITLE, title)) title = TL_TITLE[title];
    if ((ev.source === 'audit' || ev.source === 'automation') && Object.prototype.hasOwnProperty.call(TL_DETAIL, detail)) detail = TL_DETAIL[detail];
    return { title: title, detail: detail };
  }
  function tlRow(rawEvent) {
    var plain = tlPlain(rawEvent, NATIVE), ev = {};
    for (var key in rawEvent) ev[key] = rawEvent[key];
    ev.title = plain.title; ev.detail = plain.detail;
    var li = el('li', 'ws-tl-item tl-row');
    // the time it happened, on the person's own clock; the full date and time, with the zone, are in the title
    var at = ev.epoch ? new Date(ev.epoch * 1000) : null;
    var clock = at ? tlClockPrefs() : null;
    var when = el('time', 'tl-time', at ? tlClock(tlParts(at, clock), clock) : (ev.ts || ''));
    if (at) { when.dateTime = at.toISOString(); when.title = tlFull(at, clock); }
    li.appendChild(when);
    var body = el('div', 'ws-tl-body');
    var line = el('div', 'ws-tl-title');
    line.appendChild(el('span', 'ws-tl-name', ev.title || ''));
    // the tag says the state, in words; an event with no state of its own has no tag
    if (ev.status && TL_STATUS[ev.status]) line.appendChild(el('span', 'tag ' + (SEV[ev.severity] || 'tag-sev-info'), TL_STATUS[ev.status]));
    body.appendChild(line);
    if (ev.detail) body.appendChild(el('div', 'ws-tl-detail muted small', ev.detail));
    // A job's result: on the Windows page it opens in the Run tab's result panel. On the Mac and Linux page it
    // is a link to the result that page prints, for the checks and actions it names; an older one has none.
    var result = null;
    if (ev.job_id && NATIVE) {
      var known = tlNativeJob(NATIVE, ev);
      if (known) { result = el('a', 'ws-tl-link', 'View result'); result.href = known[1]; }
    } else if (ev.job_id) {
      result = el('button', 'ws-tl-link', 'View result'); result.type = 'button';
      (function (button, jid, ttl) {
        button.addEventListener('click', function () {
          document.dispatchEvent(new CustomEvent('mp:activity-result', { detail: { job: jid, title: ttl } }));
        });
      })(result, ev.job_id, ev.title);
    }
    if (ev.actor || result) {
      var meta = el('div', 'ws-tl-meta muted small');
      if (ev.actor) meta.appendChild(el('span', 'tl-actor', ev.actor));
      if (result) meta.appendChild(result);
      body.appendChild(meta);
    }
    li.appendChild(body);
    return li;
  }
  /* How this person reads a clock: their time zone and 12 or 24 hours, from their 8 West ID preferences,
     which the layout puts on <html> (data-time-zone, data-time-format). The same rules Audit trail uses,
     so the two pages show one clock time for one moment. A zone the browser does not know is not used:
     the browser's own zone is, so a time is always shown. Read each time the list is drawn. */
  function tlClockPrefs() {
    var prefs = document.documentElement.dataset, lang = document.documentElement.lang || undefined, zone;
    var named = prefs.timeZone || '';
    if (/^[A-Za-z0-9_+\/-]{1,64}$/.test(named) && named !== 'system') {
      try { new Intl.DateTimeFormat('en-US', { timeZone: named }); zone = named; } catch (e) { zone = undefined; }
    }
    try { new Intl.DateTimeFormat(lang); } catch (e) { lang = undefined; }
    var format = prefs.timeFormat || 'locale';
    return { zone: zone, lang: lang, h24: format === '24h' || (format === 'locale' && lang === 'en-GB') };
  }
  /* The calendar date and the hour and minute of a moment, in that zone. */
  function tlParts(at, clock) {
    var out = {};
    new Intl.DateTimeFormat('en-US', { timeZone: clock.zone, year: 'numeric', month: 'numeric', day: 'numeric',
                                      hour: 'numeric', minute: 'numeric', hourCycle: 'h23' })
      .formatToParts(at).forEach(function (part) { if (part.type !== 'literal') out[part.type] = parseInt(part.value, 10); });
    return out;
  }
  /* "2:41 pm", or "14:41" for a person who reads 24 hours. */
  function tlClock(parts, clock) {
    var minute = (parts.minute < 10 ? '0' : '') + parts.minute;
    if (clock.h24) return (parts.hour < 10 ? '0' : '') + parts.hour + ':' + minute;
    return (parts.hour % 12 || 12) + ':' + minute + (parts.hour < 12 ? ' am' : ' pm');
  }
  /* The whole date and time, with the name of the zone it is told in. */
  function tlFull(at, clock) {
    return new Intl.DateTimeFormat(clock.lang, { timeZone: clock.zone, weekday: 'long', year: 'numeric', month: 'long', day: 'numeric',
                                                 hour: 'numeric', minute: '2-digit', hour12: !clock.h24, timeZoneName: 'short' }).format(at);
  }
  /* The heading of a day: "Today", "Yesterday, Sunday, Nov 8", "Friday, Nov 6" (with the year when it is not
     this one). A day is a day on that person's calendar, in their zone. */
  function tlDay(at, now, clock) {
    var then = tlParts(at, clock), today = tlParts(now, clock);
    var gone = Math.round((Date.UTC(today.year, today.month - 1, today.day) - Date.UTC(then.year, then.month - 1, then.day)) / 86400000);
    if (gone === 0) return 'Today';
    var options = { timeZone: clock.zone, weekday: 'long', month: 'short', day: 'numeric' };
    if (then.year !== today.year) options.year = 'numeric';
    var name = new Intl.DateTimeFormat(clock.lang, options).format(at);
    return gone === 1 ? 'Yesterday, ' + name : name;
  }
  /* Which filter an event belongs to. Read from what the feed already sends: its source, its type, its icon
     and, for a command, the feed's own fixed name for an update job. On the Mac and Linux page, a check or
     action it names belongs where its operation does. */
  var TL_UPDATE_JOBS = { 'Windows Update scan': 1, 'Install updates': 1, 'Roll back updates': 1, 'App-update scan': 1,
                         'Upgrade apps': 1, 'RustDesk client update': 1, agent_update: 1, winget_upgrade: 1 };
  var TL_NATIVE_UPDATES = { package_scan: 1, package_install: 1, agent_update: 1 };
  var TL_KIND_WORDS = { alerts: 'alerts', run: 'commands or tools', updates: 'updates', remote: 'remote access activity', changes: 'changes' };
  function tlKind(ev, native) {
    if (ev.source === 'alerts') return 'alerts';
    if (ev.icon === 'remote') return 'remote';
    if (ev.icon === 'update') return 'updates';
    var known = native && ev.source === 'jobs' ? tlNativeJob(native, ev) : null;
    if (known) return Object.prototype.hasOwnProperty.call(TL_NATIVE_UPDATES, known[2]) ? 'updates' : 'run';
    if (ev.source === 'jobs') return (ev.type === 'command' && Object.prototype.hasOwnProperty.call(TL_UPDATE_JOBS, ev.title || '')) ? 'updates' : 'run';
    if (ev.source === 'automation' || ev.type === 'audit:tool_action_denied') return 'run';
    return 'changes';
  }
  /* Draw what has been read, newest first, under a heading for each day, leaving out what the filter hides. */
  function timelineDraw() {
    if (!tlList) return;
    tlList.textContent = '';
    var now = new Date(), lastDay = null, shown = 0, clock = tlClockPrefs();
    tlEvents.forEach(function (ev) {
      if (tlKindShown !== 'all' && tlKind(ev, NATIVE) !== tlKindShown) return;
      var at = ev.epoch ? new Date(ev.epoch * 1000) : null;
      var day = at ? tlDay(at, now, clock) : 'Earlier';
      if (day !== lastDay) {
        var head = el('li', 'ws-tl-day');
        head.appendChild(el('h5', null, day));
        tlList.appendChild(head);
        lastDay = day;
      }
      tlList.appendChild(tlRow(ev));
      shown++;
    });
    if (tlMore) tlMore.hidden = !tlHasMore;
    if (!tlStatus) return;
    if (shown) tlStatus.textContent = '';
    else if (!tlEvents.length) tlStatus.textContent = 'Nothing has happened on this computer yet. Checks, updates, alerts and anything your team runs will appear here.';
    else tlStatus.textContent = 'No ' + TL_KIND_WORDS[tlKindShown] + ' in the history read so far.' + (tlHasMore ? ' Show earlier to look further back.' : '');
  }
  function timelineLoad(reset) {
    if (tlLoading) return;
    tlLoading = true;
    if (tlStatus) tlStatus.textContent = 'Loading…';
    var url = 'agent_timeline.php?id=' + AGENT + (!reset && tlNext ? '&before=' + encodeURIComponent(tlNext) : '');
    fetch(url, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        tlLoading = false;
        if (!d || !d.ok) { if (tlStatus) tlStatus.textContent = 'Could not load activity.'; return; }
        if (reset) tlEvents = [];
        (d.events || []).forEach(function (ev) { tlEvents.push(ev); });
        tlNext = d.next_before || null;
        tlHasMore = Boolean(d.has_more);
        timelineDraw();
        tlFollow();
      })
      .catch(function () { tlLoading = false; if (tlStatus) tlStatus.textContent = 'Could not load activity.'; });
  }

  /* A check or action that is still waiting or running: its row follows it until it ends, as the Mac and
     Linux page's list of requests always did. Only jobs already asked for are read (agent_jobs.php, a GET):
     reading never sends anything to the computer. Each turn reads the newest three that wait, one after
     another, so a computer that is off with a long queue is not read all at once. A few seconds apart,
     slower over time, never while the page is out of sight, and not past 60 turns until Refresh. */
  var TL_JOB_SEV = { error: 'critical', expired: 'critical', done: 'ok', queued: 'info', running: 'info' };   // the feed's own (MP_EVENT_JOB_SEV)
  var TL_FOLLOW_EACH_TURN = 3;
  var tlFollowing = false, tlFollowReads = 0, tlUnreadable = {};   // jobs the server no longer lets this person read
  function tlWaiting() {
    return tlEvents.filter(function (ev) {
      return ev.source === 'jobs' && ev.job_id && (ev.status === 'queued' || ev.status === 'running') && !tlUnreadable[ev.job_id];
    });
  }
  function tlFollow() {
    if (tlFollowing || !tlWaiting().length || tlFollowReads >= 60) return;
    tlFollowing = true;
    setTimeout(tlFollowRead, tlFollowReads ? Math.min(3000 + tlFollowReads * 500, 10000) : 1500);
  }
  /* Refresh starts the count again: what waits then is followed as if the page had just opened. */
  function tlFollowAgain() { tlFollowReads = 0; }
  function tlFollowRead() {
    tlFollowing = false;
    if (document.hidden) { tlFollowing = true; setTimeout(tlFollowRead, 10000); return; }
    var waiting = tlWaiting().sort(function (a, b) { return (b.epoch || 0) - (a.epoch || 0); }).slice(0, TL_FOLLOW_EACH_TURN);
    if (!waiting.length) return;
    tlFollowReads++;
    var changed = false;
    waiting.reduce(function (before, ev) {
      return before.then(function () { return tlFollowJob(ev); }).then(function (moved) { if (moved) changed = true; });
    }, Promise.resolve()).then(function () {
      if (changed) timelineDraw();
      tlFollow();
    });
  }
  /* One read of one job; true when it has moved on, with the words the history would send for it now. */
  function tlFollowJob(ev) {
    return fetch('agent_jobs.php?id=' + AGENT + '&job=' + encodeURIComponent(ev.job_id), { headers: { 'Accept': 'application/json' }, credentials: 'same-origin', cache: 'no-store' })
      .then(function (r) {
        // signed out, no longer allowed, or gone: stop reading it (Refresh shows what is true now)
        if (r.status === 401 || r.status === 403 || r.status === 404) tlUnreadable[ev.job_id] = true;
        return r.ok ? r.json() : null;
      })
      .then(function (d) {
        var job = d && d.ok && d.job && Number(d.job.id) === Number(ev.job_id) ? d.job : null;
        if (!job || typeof job.status !== 'string' || job.status === ev.status) return false;
        var exit = job.exit_code === null || job.exit_code === undefined ? null : Number(job.exit_code);
        ev.status = job.status;
        ev.severity = TL_JOB_SEV[job.status] || 'info';
        ev.detail = job.status.charAt(0).toUpperCase() + job.status.slice(1) + (exit !== null && !isNaN(exit) ? ' · exit ' + exit : '');
        return true;
      })
      .catch(function () { return false; });   // keep the last known state; a failed read is not an ending
  }

  window.mpComputerActivity = { clockPrefs: tlClockPrefs, parts: tlParts, clock: tlClock, full: tlFull, plain: tlPlain };

  /* ── Timeline (read-only; cursor pagination). ── */
  var tlBox = document.querySelector('[data-timeline]');
  if (!tlBox) return;
  var AGENT = Number(tlBox.getAttribute('data-timeline'));
  var tlList = tlBox.querySelector('[data-tl-list]');
  var tlStatus = tlBox.querySelector('[data-tl-status]');
  var tlMore = tlBox.querySelector('[data-tl-more]');
  var tlRefreshBtn = document.querySelector('[data-tl-refresh]');
  var tlFilters = tlBox.querySelectorAll('[data-tl-filter]');
  var tlNext = null, tlLoading = false, tlInited = false;
  var tlEvents = [], tlKindShown = 'all', tlHasMore = false;   // everything read so far, and what is shown of it
  // The Mac and Linux page's own names and result links for its recent checks and actions (tlNativeNames()).
  var NATIVE = tlNativeNames(tlBox.getAttribute('data-tl-platform') || '', tlBox.getAttribute('data-tl-jobs'));
  for (var tf = 0; tf < tlFilters.length; tf++) {
    tlFilters[tf].addEventListener('click', function (ev) {
      tlKindShown = ev.currentTarget.getAttribute('data-tl-filter');
      for (var i = 0; i < tlFilters.length; i++) {
        var on = tlFilters[i] === ev.currentTarget;
        tlFilters[i].classList.toggle('active', on);
        tlFilters[i].setAttribute('aria-pressed', on ? 'true' : 'false');
      }
      timelineDraw();
    });
  }
  function timelineStart() { if (tlInited) return; tlInited = true; timelineLoad(true); }
  document.addEventListener('mp:activity-open', timelineStart);
  if (tlBox.hasAttribute('data-tl-auto') || tlBox.hasAttribute('data-tl-wanted')) timelineStart();
  // An alert that was just resolved leaves the open alerts block; read the history again so it shows there as resolved.
  document.addEventListener('mp:open-alerts-changed', function () { if (tlInited) timelineLoad(true); });
  if (tlMore) tlMore.addEventListener('click', function () { timelineLoad(false); });
  if (tlRefreshBtn) tlRefreshBtn.addEventListener('click', function () { tlFollowAgain(); tlNext = null; timelineLoad(true); });
})();
