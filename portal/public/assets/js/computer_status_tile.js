/**
 * The status tile on the computer page: what was run on this computer and how it is going. It floats at the
 * foot of the window, raised above the page, and its bar folds it to one line when the person wants it out
 * of the way. Used by the Windows page's result panel (lib/agent_workspace.php).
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

  window.mpStatusTile = { create: create, moreWords: moreWords };
})();
