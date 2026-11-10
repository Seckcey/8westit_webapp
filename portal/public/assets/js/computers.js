/* All computers (computers.php): filter, sort, group and live status for the one computer list.
   Vanilla JS, no build step. Rows are server-rendered; this only hides, reorders and relabels them.
   Text reaches the page through textContent only. The only requests are reads: status.php every 20
   seconds, and this page itself when a Mac's row button has to be asked of the server. */
(function () {
  'use strict';
  var root = document.querySelector('[data-computer-list]');
  var table = document.getElementById('cl-table');
  var body = document.getElementById('cl-body');
  if (!root || !table || !body) return;

  var rows = [].slice.call(body.querySelectorAll('tr[data-cl-row]'));
  var toolbar = root.querySelector('[data-cl-toolbar]');
  var search = document.getElementById('cl-search');
  var clientSel = document.getElementById('cl-client');
  var groupBtn = document.getElementById('cl-group');
  var shown = document.getElementById('cl-shown');
  var nomatch = document.getElementById('cl-nomatch');
  var clearBtn = document.getElementById('cl-clear');
  var sortSel = document.getElementById('cl-sort');
  var segs = [].slice.call(root.querySelectorAll('[data-cl-filter]'));
  var sorts = [].slice.call(table.querySelectorAll('[data-cl-sort]'));
  var columns = table.querySelectorAll('thead th').length;

  var KINDS = ['all', 'online', 'offline', 'attention'];
  // The first click on a column sorts it the way people read it: names A to Z, the rest "most first".
  var NATURAL = { name: 'ascending', client: 'ascending', user: 'ascending', system: 'ascending',
                  status: 'descending', needs: 'descending', seen: 'descending' };
  var GROUP_KEY = 'mp-cl-group';
  var state = { k: 'all', q: '', c: '', s: 'name', d: 'asc', g: false };
  var collator;
  try { collator = new Intl.Collator(undefined, { numeric: true, sensitivity: 'base' }); } catch (e) { collator = null; }

  function text(a, b) { a = a || ''; b = b || ''; return collator ? collator.compare(a, b) : (a < b ? -1 : (a > b ? 1 : 0)); }
  function num(row, key) { return parseInt(row.getAttribute('data-' + key), 10) || 0; }
  function str(row, key) { return row.getAttribute('data-' + key) || ''; }
  // "HARBOR\dana.w" reads as "dana.w" (mirrors mp_computer_list_person() in lib/computer_list.php).
  function person(user) { var at = user.lastIndexOf('\\'); return at !== -1 && at < user.length - 1 ? user.slice(at + 1) : user; }
  // A sign-in name may wrap after a dot, underscore, hyphen, backslash or @ and nowhere else inside a
  // word (mirrors mp_computer_list_breakable() in lib/computer_list.php). Text nodes and <wbr> only.
  function setBreakable(cell, text) {
    cell.textContent = '';
    var start = 0;
    for (var i = 0; i < text.length - 1; i++) {
      if ('._-\\@'.indexOf(text.charAt(i)) === -1 || /\s/.test(text.charAt(i + 1))) continue;
      cell.appendChild(document.createTextNode(text.slice(start, i + 1)));
      cell.appendChild(document.createElement('wbr'));
      start = i + 1;
    }
    cell.appendChild(document.createTextNode(text.slice(start)));
  }
  // Rows with nothing to compare (no person, no system, no client) go last in the natural order.
  function textLast(a, b) { if (!a !== !b) return a ? -1 : 1; return text(a, b); }

  function compare(a, b) {
    var c;
    switch (state.s) {
      case 'status': c = num(b, 'online') - num(a, 'online'); break;
      case 'needs':  c = num(b, 'needs') - num(a, 'needs'); break;
      case 'seen':   c = num(b, 'seen') - num(a, 'seen'); break;
      case 'client': c = textLast(num(a, 'client') ? str(a, 'client-name') : '', num(b, 'client') ? str(b, 'client-name') : ''); break;
      case 'user':   c = textLast(person(str(a, 'user')), person(str(b, 'user'))); break;
      case 'system': c = textLast(str(a, 'system'), str(b, 'system')); break;
      default:       c = text(str(a, 'name'), str(b, 'name'));
    }
    if (state.d === 'desc') c = -c;
    return c || text(str(a, 'name'), str(b, 'name')) || (num(a, 'id') - num(b, 'id'));
  }

  /* ── What matches ── */
  function haystack(row) { return str(row, 'search') + ' ' + str(row, 'user').toLowerCase(); }
  function matchesText(row, terms) {
    if (!terms.length) return true;
    var hay = haystack(row);
    for (var i = 0; i < terms.length; i++) if (hay.indexOf(terms[i]) === -1) return false;
    return true;
  }
  function matchesKind(row, kind) {
    if (kind === 'online') return str(row, 'online') === '1';
    if (kind === 'offline') return str(row, 'online') !== '1';
    if (kind === 'attention') return str(row, 'attn') === '1';
    return true;
  }
  function matchesClient(row) { return state.c === '' || str(row, 'client') === state.c; }

  /* ── Filter: hide rows, recount the segments, say how many are shown ── */
  function apply() {
    var terms = state.q.toLowerCase().split(/\s+/).filter(function (t) { return t !== ''; });
    var counts = { all: 0, online: 0, offline: 0, attention: 0 };
    var visible = 0;
    rows.forEach(function (row) {
      var inScope = matchesText(row, terms) && matchesClient(row);
      if (inScope) KINDS.forEach(function (k) { if (matchesKind(row, k)) counts[k]++; });
      var show = inScope && matchesKind(row, state.k);
      row.hidden = !show;
      if (show) visible++;
    });
    KINDS.forEach(function (k) {
      var n = root.querySelector('[data-cl-count="' + k + '"]');
      if (n) n.textContent = String(counts[k]);
    });
    [].forEach.call(table.querySelectorAll('tbody.cl-group-body'), function (group) {
      var all = group.querySelectorAll('tr[data-cl-row]'), on = 0, any = false;
      [].forEach.call(all, function (row) { if (str(row, 'online') === '1') on++; if (!row.hidden) any = true; });
      group.hidden = !any;
      var meta = group.querySelector('.cl-group-meta');
      if (meta) meta.textContent = on + ' of ' + all.length + ' online';
    });
    var filtered = terms.length > 0 || state.c !== '' || state.k !== 'all';
    if (shown) shown.textContent = filtered && visible > 0 ? (visible + ' of ' + rows.length + ' shown') : '';
    if (nomatch) nomatch.hidden = visible > 0;
    table.hidden = visible === 0;
    writeHash();
  }

  /* ── Order and grouping: move the existing rows; nothing is rebuilt ── */
  function layout() {
    rows.sort(compare);
    [].forEach.call(table.querySelectorAll('tbody.cl-group-body'), function (group) {
      [].forEach.call(group.querySelectorAll('tr[data-cl-row]'), function (row) { body.appendChild(row); });
      group.parentNode.removeChild(group);
    });
    table.classList.toggle('is-grouped', state.g);
    if (!state.g) {
      body.hidden = false;
      rows.forEach(function (row) { body.appendChild(row); });
      return;
    }
    var order = [], groups = {};
    rows.forEach(function (row) {
      var key = str(row, 'client');
      if (!groups[key]) { groups[key] = { name: str(row, 'client-name'), linked: key !== '0', rows: [] }; order.push(key); }
      groups[key].rows.push(row);
    });
    order.sort(function (a, b) {
      if (groups[a].linked !== groups[b].linked) return groups[a].linked ? -1 : 1;   // unlinked computers last
      return text(groups[a].name, groups[b].name);
    });
    order.forEach(function (key) {
      var group = document.createElement('tbody');
      group.className = 'cl-group-body';
      var headRow = document.createElement('tr');
      headRow.className = 'cl-group-head';
      var th = document.createElement('th');
      th.colSpan = columns;
      th.scope = 'rowgroup';
      var name = document.createElement('span');
      name.className = 'cl-group-name';
      name.textContent = groups[key].name;
      var meta = document.createElement('span');
      meta.className = 'cl-group-meta';
      th.appendChild(name); th.appendChild(meta);
      headRow.appendChild(th); group.appendChild(headRow);
      groups[key].rows.forEach(function (row) { group.appendChild(row); });
      table.appendChild(group);
    });
    body.hidden = true;
  }

  /* ── Controls reflect the state ── */
  function paint() {
    segs.forEach(function (b) {
      var on = b.getAttribute('data-cl-filter') === state.k;
      b.classList.toggle('is-on', on);
      b.setAttribute('aria-pressed', on ? 'true' : 'false');
    });
    sorts.forEach(function (b) {
      var th = b.parentNode, key = b.getAttribute('data-cl-sort');
      if (key !== state.s) { th.removeAttribute('aria-sort'); return; }
      var natural = NATURAL[key] || 'ascending';
      th.setAttribute('aria-sort', state.d === 'asc' ? natural : (natural === 'ascending' ? 'descending' : 'ascending'));
    });
    if (groupBtn) groupBtn.setAttribute('aria-pressed', state.g ? 'true' : 'false');
    if (sortSel) {
      var want = state.s + (state.d === 'desc' ? '.desc' : '');
      sortSel.value = sortSel.querySelector('option[value="' + want + '"]') ? want : state.s;
    }
    if (search && search.value !== state.q) search.value = state.q;
    if (clientSel && clientSel.value !== state.c) clientSel.value = state.c;
  }

  /* ── The filter lives in the URL hash (#k=offline&q=dana&c=12&s=seen), so a reload, a bookmark or a
        link from another page restores it. Values only ever land in input.value and comparisons. ── */
  function writeHash() {
    var parts = [];
    if (state.k !== 'all') parts.push('k=' + encodeURIComponent(state.k));
    if (state.q.trim() !== '') parts.push('q=' + encodeURIComponent(state.q.trim()));
    if (state.c !== '') parts.push('c=' + encodeURIComponent(state.c));
    if (state.s !== 'name' || state.d !== 'asc') parts.push('s=' + state.s + (state.d === 'desc' ? '.desc' : ''));
    try {
      window.history.replaceState(null, '', window.location.pathname + window.location.search + (parts.length ? '#' + parts.join('&') : ''));
    } catch (e) {}
  }
  function readHash() {
    var next = { k: 'all', q: '', c: '', s: 'name', d: 'asc' };
    window.location.hash.replace(/^#/, '').split('&').forEach(function (pair) {
      var at = pair.indexOf('=');
      if (at < 1) return;
      var key = pair.slice(0, at), value = '';
      try { value = decodeURIComponent(pair.slice(at + 1)); } catch (e) { return; }
      if (key === 'k' && KINDS.indexOf(value) !== -1) next.k = value;
      else if (key === 'q') next.q = value.slice(0, 120);
      else if (key === 'c' && /^[0-9]{1,10}$/.test(value)) next.c = value;
      else if (key === 's') {
        var bits = value.split('.');
        if (NATURAL[bits[0]]) { next.s = bits[0]; next.d = bits[1] === 'desc' ? 'desc' : 'asc'; }
      }
    });
    // A client that is not in the list (renamed link, another workspace's id) simply selects nothing.
    if (next.c !== '' && clientSel && !clientSel.querySelector('option[value="' + next.c + '"]')) next.c = '';
    state.k = next.k; state.q = next.q; state.c = next.c; state.s = next.s; state.d = next.d;
  }

  /* ── Wiring ── */
  segs.forEach(function (b) {
    b.addEventListener('click', function () { state.k = b.getAttribute('data-cl-filter') || 'all'; paint(); apply(); });
  });
  sorts.forEach(function (b) {
    b.addEventListener('click', function () {
      var key = b.getAttribute('data-cl-sort');
      if (state.s === key) state.d = state.d === 'asc' ? 'desc' : 'asc';
      else { state.s = key; state.d = 'asc'; }
      paint(); layout(); apply();
    });
  });
  // Phones have no column heads to press, so the same sort is offered as a labelled select there.
  if (sortSel) sortSel.addEventListener('change', function () {
    var bits = sortSel.value.split('.');
    if (!NATURAL[bits[0]]) return;
    state.s = bits[0]; state.d = bits[1] === 'desc' ? 'desc' : 'asc';
    paint(); layout(); apply();
  });
  if (search) {
    search.addEventListener('input', function () { state.q = search.value; apply(); });
    search.addEventListener('keydown', function (ev) {
      if (ev.key === 'Escape' && search.value !== '') { ev.preventDefault(); search.value = ''; state.q = ''; apply(); }
    });
  }
  if (clientSel) clientSel.addEventListener('change', function () { state.c = clientSel.value; apply(); });
  if (groupBtn) groupBtn.addEventListener('click', function () {
    state.g = !state.g;
    try { window.localStorage.setItem(GROUP_KEY, state.g ? '1' : '0'); } catch (e) {}
    paint(); layout(); apply();
  });
  if (clearBtn) clearBtn.addEventListener('click', function () {
    state.k = 'all'; state.q = ''; state.c = '';
    paint(); apply();
    if (search) search.focus();
  });
  // "/" jumps to the filter field, as in most lists people search all day.
  document.addEventListener('keydown', function (ev) {
    if (ev.key !== '/' || ev.ctrlKey || ev.metaKey || ev.altKey || !search) return;
    var el = document.activeElement, tag = el && el.tagName;
    if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || (el && el.isContentEditable)) return;
    ev.preventDefault(); search.focus(); search.select();
  });
  window.addEventListener('hashchange', function () { readHash(); paint(); layout(); apply(); });

  /* ── Exact local time behind "5m ago" ── */
  function stampTitles() {
    rows.forEach(function (row) {
      var cell = row.querySelector('.cell-lastseen'), ts = num(row, 'seen');
      if (!cell || !ts) return;
      try { cell.title = 'Last seen ' + new Date(ts * 1000).toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' }); } catch (e) {}
    });
  }

  /* ── Live status. This page reads status.php itself every 20 seconds and updates everything the answer
        carries: status, last seen, signed-in person, the row button and every count. app.js stands down
        for a table marked data-status-poll="page"; a browser still holding an older app.js simply polls
        as well, so the list never depends on which app.js is cached. ── */
  var POLL_MS = 20000;
  var freshLine = document.getElementById('cl-fresh');
  var staleLine = document.getElementById('cl-stale');
  var failures = 0, polling = false, lastPollAt = Date.now();

  function link(className, href, text, title) {
    var a = document.createElement('a');
    a.className = className;
    a.href = href;
    if (title) a.title = title;
    a.textContent = text;
    return a;
  }
  function setAction(row, node) {
    var cell = row.querySelector('.cl-c-action');
    if (!cell) return;
    cell.textContent = '';
    cell.appendChild(node);
  }

  /* What the server would show for a Mac's row. The status answer cannot say: a Mac that cannot be
     connected to unattended can still be "Connect" (with the person there, while it is online), "Set up"
     or "View details", and only the server's remote-access decision knows which. So a Mac row is marked
     whenever its connection verdict or its online status changes, and this reads the page once and
     rebuilds each marked row's link from the fresh one; nothing else is copied.
     One read at a time. A row the fresh page cannot settle (the computer was removed, its cell has no
     link) is left as it is and not asked about again until its status next changes; if the page itself
     cannot be read, the rows are tried once more on the next status read and then left alone. */
  var refreshing = false, markSeq = 0;
  function markForServer(row) {
    row.setAttribute('data-action-pending', String(++markSeq));
    row.removeAttribute('data-action-tries');
  }
  function refreshActions() {
    if (refreshing) return;
    var asked = rows.filter(function (row) { return row.hasAttribute('data-action-pending'); })
      .map(function (row) { return { row: row, mark: row.getAttribute('data-action-pending') }; });
    if (!asked.length) return;
    refreshing = true;
    fetch('computers.php', { credentials: 'same-origin', headers: { 'Accept': 'text/html' } })
      .then(function (r) { if (!r.ok) throw new Error('page ' + r.status); return r.text(); })
      .then(function (html) {
        var doc = new DOMParser().parseFromString(html, 'text/html');
        asked.forEach(function (item) {
          var row = item.row;
          if (row.getAttribute('data-action-pending') !== item.mark) return;   // changed again meanwhile: the next read asks
          row.removeAttribute('data-action-pending');
          row.removeAttribute('data-action-tries');
          var fresh = doc.querySelector('tr[data-cl-row][data-id="' + num(row, 'id') + '"]');
          var a = fresh ? fresh.querySelector('.cl-c-action a') : null;
          var href = a ? (a.getAttribute('href') || '') : '';
          if (!a || !/^(remote|agent)\.php\?id=[0-9]+$/.test(href)) return;
          setAction(row, link(a.className, href, a.textContent, a.getAttribute('title') || ''));
          row.setAttribute('data-remote', fresh.getAttribute('data-remote') === '1' ? '1' : '0');
        });
      })
      .catch(function () {
        asked.forEach(function (item) {
          var row = item.row;
          if (row.getAttribute('data-action-pending') !== item.mark) return;
          var tries = num(row, 'action-tries') + 1;
          if (tries >= 2) { row.removeAttribute('data-action-pending'); row.removeAttribute('data-action-tries'); }
          else row.setAttribute('data-action-tries', String(tries));
        });
      })
      .then(function () { refreshing = false; });
  }

  function applyStatus(list) {
    var byId = {};
    rows.forEach(function (row) { byId[str(row, 'id')] = row; });
    var changed = false;
    list.forEach(function (a) {
      var row = byId[String(a.id)];
      if (!row) return;
      var on = !!a.online;
      var onlineChanged = (str(row, 'online') === '1') !== on;
      if (onlineChanged) {
        row.setAttribute('data-online', on ? '1' : '0');
        row.classList.toggle('is-online', on);
        var dot = row.querySelector('.dot');
        if (dot) dot.className = 'dot ' + (on ? 'dot-on' : 'dot-off');
        var label = row.querySelector('[data-cl-status-text]');
        if (label) label.textContent = on ? 'Online' : 'Offline';
        if (on) row.setAttribute('data-seen', String(Math.floor(Date.now() / 1000)));
        changed = true;
      }
      var seen = row.querySelector('.cell-lastseen');
      if (seen && typeof a.last_seen === 'string' && seen.textContent !== a.last_seen) seen.textContent = a.last_seen;
      var user = (typeof a.user === 'string' && a.user !== '—') ? a.user : '';
      if (user !== str(row, 'user')) {
        row.setAttribute('data-user', user);
        [].forEach.call(row.querySelectorAll('[data-cl-user]'), function (cell) {
          var shown = person(user);
          if (cell.tagName === 'TD') {
            if (shown !== '') setBreakable(cell, shown); else cell.textContent = '—';
            if (shown !== user) cell.title = user; else cell.removeAttribute('title');
          } else { cell.textContent = shown; cell.hidden = user === ''; }
        });
        changed = true;
      }
      var can = !!a.can_remote;
      var remoteChanged = (str(row, 'remote') === '1') !== can;
      var id = num(row, 'id');
      if (remoteChanged) row.setAttribute('data-remote', can ? '1' : '0');
      if (can) {
        if (remoteChanged) {
          row.removeAttribute('data-action-pending');
          row.removeAttribute('data-action-tries');
          setAction(row, link('btn-sm btn-primary', 'remote.php?id=' + id, 'Connect', "Connect to this computer's screen."));
        }
      } else if (str(row, 'platform') === 'macos') {
        // "Connect with the person there" depends on the Mac being online, and the verdict stays "no"
        // either way, so going online or offline is asked of the server just like a changed verdict.
        if (remoteChanged || onlineChanged) markForServer(row);
      } else if (remoteChanged) {
          setAction(row, link('btn-sm btn-ghost', 'agent.php?id=' + id, 'View details', ''));
      }
    });
    refreshActions();
    if (!changed) return;
    var online = 0;
    rows.forEach(function (row) { if (str(row, 'online') === '1') online++; });
    var totalOn = root.querySelector('[data-cl-total="online"]'), totalOff = root.querySelector('[data-cl-total="offline"]');
    if (totalOn) totalOn.textContent = String(online);
    if (totalOff) totalOff.textContent = String(rows.length - online);
    stampTitles();
    apply();   // refilter and recount; the order is left alone so rows do not jump under the pointer
  }

  /* Two failed reads in a row and the page says so; the next good read takes the line away. */
  function setStale(on) {
    if (staleLine) staleLine.hidden = !on;
    if (freshLine) freshLine.hidden = on;
  }
  function poll() {
    if (polling) return;
    polling = true;
    lastPollAt = Date.now();
    fetch('status.php', { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
      .then(function (r) { if (!r.ok) throw new Error('status ' + r.status); return r.json(); })
      .then(function (d) {
        if (!d || d.ok !== true || !Array.isArray(d.agents)) throw new Error('unexpected answer');
        failures = 0;
        setStale(false);
        applyStatus(d.agents);
      })
      .catch(function () { failures++; if (failures >= 2) setStale(true); })
      .then(function () { polling = false; });
  }
  if (rows.length) {
    setStale(false);
    window.setInterval(function () { if (document.visibilityState === 'visible') poll(); }, POLL_MS);
    // A tab that was in the background reads again as soon as it is looked at.
    document.addEventListener('visibilitychange', function () {
      if (document.visibilityState === 'visible' && Date.now() - lastPollAt >= POLL_MS) poll();
    });
  }

  /* ── Start ── */
  try { state.g = window.localStorage.getItem(GROUP_KEY) === '1'; } catch (e) {}
  readHash();
  if (toolbar) toolbar.hidden = false;
  stampTitles();
  paint();
  if (state.g || state.s !== 'name' || state.d !== 'asc') layout();
  apply();
})();
