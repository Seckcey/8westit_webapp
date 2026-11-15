/**
 * The status tile on the computer page: what was run on this computer and how it is going. It floats at the
 * foot of the window, raised above the page, and its bar folds it to one line when the person wants it out
 * of the way. Used by the Windows page's result panel (lib/agent_workspace.php), and by the Mac and Linux
 * page's tile (lib/native_workspace.php), which this file wires by itself (follow(), below).
 *
 * window.mpStatusTile.create(card) wires a tile already in the page:
 *   [data-tile-fold]   the button in the bar that folds and opens the tile (aria-expanded, aria-controls)
 *   [data-tile-body]   what folding hides
 *   [data-tile-more]   "· 1 more running", filled by more()
 *   data-tile-live     the id of a polite live region outside the tile, written only when the state changes
 *   data-tile-key      where the person's choice is kept in this browser (the key names the signed-in person;
 *                      empty when the page knows no one, and then nothing is kept)
 * and returns { show(state, words, title), more(running, waiting), reset() }.
 *
 * - A tile that was never folded starts open. Folding and opening are kept per person (localStorage; a
 *   browser that refuses storage simply starts open each time).
 * - A result that fails or runs late opens the tile again, so a failure never hides in the slim bar. That
 *   opening is not kept as the person's choice: the next result that is not a failure puts the tile back as
 *   the person had it. A finished result leaves the tile as the person left it.
 * - The live region speaks when the title or the state changes, never on a poll that changed nothing.
 * - Text only: nothing here writes markup.
 */
(function () {
  'use strict';
  // The page's states (agent_workspace.php's RESULT keys) and how the tile looks for each: its colour, and
  // whether its dot shows that something is still going on.
  var TONE = { done: 'done', error: 'failed', expired: 'failed', late: 'late' };   // any other state: info
  var BUSY = { sending: true, loading: true, queued: true, running: true };
  var OPEN_AGAIN = { failed: true, late: true };

  function stored(key) { try { return window.localStorage.getItem(key); } catch (e) { return null; } }
  function keep(key, value) { try { window.localStorage.setItem(key, value); } catch (e) {} }

  /* "1 more running", "2 more waiting", "1 more running, 2 waiting". */
  function moreWords(running, waiting) {
    var parts = [];
    if (running > 0) parts.push(running + ' more running');
    if (waiting > 0) parts.push(waiting + (running > 0 ? ' waiting' : ' more waiting'));
    return parts.join(', ');
  }

  function create(card) {
    if (!card) return null;
    var fold = card.querySelector('[data-tile-fold]');
    var body = card.querySelector('[data-tile-body]');
    var moreLine = card.querySelector('[data-tile-more]');
    var live = document.getElementById(card.getAttribute('data-tile-live') || '');
    var key = card.getAttribute('data-tile-key') || '';
    var said = '';   // the title and state the tile last spoke, so a poll that changed nothing says nothing
    var autoOpened = false;   // a failure or a late result opened the tile the person had folded

    function setFolded(folded) {
      card.classList.toggle('is-folded', folded);
      if (fold) fold.setAttribute('aria-expanded', folded ? 'false' : 'true');
      if (body) body.hidden = folded;
    }
    setFolded(key !== '' && stored(key) === '1');
    if (fold) fold.addEventListener('click', function () {
      var folded = !card.classList.contains('is-folded');
      autoOpened = false;   // the person's own choice from here
      setFolded(folded);
      if (key) keep(key, folded ? '1' : '0');
    });

    // The space the floating tile takes at the foot of the window: computer.css keeps that much clear when
    // the page scrolls a focused control into view, so the tile never covers it.
    if (window.ResizeObserver) {
      new window.ResizeObserver(function () {
        document.documentElement.style.setProperty('--cp-tile-h', card.offsetHeight + 'px');
      }).observe(card);
    }

    return {
      // `state` is one of the page's state keys; `words` is what the bar says for it ("Failed (exit code 3)").
      show: function (state, words, title) {
        var tone = TONE[state] || 'info';
        card.setAttribute('data-tile-tone', tone);
        card.classList.toggle('is-busy', BUSY[state] === true);
        // The failure that opened the folded tile has passed: back to the person's choice (kept, or folded
        // as they left it when nothing can be kept).
        if (autoOpened && OPEN_AGAIN[tone] !== true) {
          autoOpened = false;
          var kept = key !== '' ? stored(key) : null;
          setFolded(kept === null ? true : kept === '1');
        }
        var now = (title || 'Result') + ': ' + (words || '');
        if (now === said) return;
        said = now;
        if (OPEN_AGAIN[tone] === true && card.classList.contains('is-folded')) { setFolded(false); autoOpened = true; }
        if (live) live.textContent = now;
      },
      // The other jobs on this computer that are still waiting or running.
      more: function (running, waiting) {
        if (!moreLine) return;
        var words = moreWords(running, waiting), text = words ? '· ' + words : '';
        if (moreLine.textContent !== text) moreLine.textContent = text;
        moreLine.hidden = !words;
      },
      // The tile was closed: the next result it shows is spoken again, even when it says the same.
      reset: function () { said = ''; if (live) live.textContent = ''; }
    };
  }

  // What the Mac and Linux tile says for a state, and the colour of its tag: the Windows page's words (its RESULT,
  // in agent_workspace.php), so the tile says the same on every computer. A guard compares the two.
  var WORDS = { queued: ['Waiting', 'tag-sev-info'], running: ['Running', 'tag-sev-info'], done: ['Finished', 'tag-done'],
                error: ['Failed', 'tag-sev-critical'], expired: ['Did not finish in time', 'tag-sev-critical'],
                late: ['Still running', 'tag-sev-warning'], canceled: ['Canceled', ''] };
  /* A state and its words from what endpoint.js read: { job, status, running, failed }, or { job, stopped } when it
     stopped following the job (its access changed, or it ran out of reads). A job that stopped in a state this
     does not know is "Result not confirmed", as endpoint.js says it, never "Finished"; like late, it opens the
     tile again. */
  function stateOf(read) {
    if (read.stopped === 'access') return ['late', 'Refresh to check'];
    if (read.stopped) return ['late', WORDS.late[0]];
    var state = read.failed ? 'error'
      : read.status === 'expired' ? 'expired'
      : (read.status === 'canceled' || read.status === 'cancelled') ? 'canceled'
      : read.running ? (read.status === 'queued' ? 'queued' : 'running')
      : (read.status === 'done' || read.status === 'succeeded') ? 'done'
      : null;
    return state === null ? ['late', 'Result not confirmed'] : [state, WORDS[state][0]];
  }

  /* The Mac and Linux page. The server draws the tile, hidden, for the newest check or action still waiting or
     running. It marks that one job with data-ep-job, so assets/js/endpoint.js reads it as it reads the page's own
     rows and tells each read ("mp:job-status"); this shows the tile and follows along, with no read of its own.
     The others still waiting or running are counted by the server as the page loads ([data-tile-other], with
     their state then) and are never read for the tile. When a row the tab already shows reports one of them
     finished, the count follows that. */
  function follow(card) {
    var tile = create(card);
    if (!tile) return;
    var name = card.querySelector('[data-tile-name]'), tag = card.querySelector('[data-tile-state]');
    var title = name ? name.textContent : '', job = card.getAttribute('data-tile-job') || '';
    var others = {};   // job id: 'queued' or 'running', for "· 1 more running"
    Array.prototype.forEach.call(card.querySelectorAll('[data-tile-other]'), function (marker) {
      var id = marker.getAttribute('data-tile-other') || '';
      if (id !== '' && id !== job) others[id] = marker.getAttribute('data-tile-state-at-load') === 'queued' ? 'queued' : 'running';
    });
    function paint(state, words) {
      if (tag) { tag.textContent = words; tag.className = 'tag' + (WORDS[state][1] ? ' ' + WORDS[state][1] : ''); }
      tile.show(state, words, title);
    }
    function count() {
      var running = 0, waiting = 0;
      Object.keys(others).forEach(function (id) { if (others[id] === 'running') running++; else waiting++; });
      tile.more(running, waiting);
    }
    var first = card.getAttribute('data-tile-status') === 'queued' ? 'queued' : 'running';
    card.hidden = false;
    paint(first, WORDS[first][0]);
    count();
    document.addEventListener('mp:job-status', function (ev) {
      if (card.hidden) return;   // closed: it says nothing more
      var read = ev.detail || {}, id = String(read.job);
      if (id === job) { var now = stateOf(read); paint(now[0], now[1]); return; }
      if (!Object.prototype.hasOwnProperty.call(others, id)) return;
      if (read.running && !read.stopped) others[id] = read.status === 'queued' ? 'queued' : 'running';
      else delete others[id];
      count();
    });
    var close = card.querySelector('[data-tile-close]');
    if (close) close.addEventListener('click', function () { card.hidden = true; tile.reset(); });
  }
  Array.prototype.forEach.call(document.querySelectorAll('[data-tile-native]'), follow);

  window.mpStatusTile = { create: create, moreWords: moreWords, words: WORDS, stateOf: stateOf };
})();
