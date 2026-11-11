/* Keep the current board visible when a refresh cannot return a valid Health board. */
(function () {
  'use strict';
  if (!document.querySelector('.noc-page')) return;
  function showPaused(value) {
    var status = document.getElementById('noc-refresh-status');
    if (status) status.hidden = !value;
  }
  var paused = false, checking = false;
  function idle() {
    if (document.visibilityState !== 'visible') return false;
    // Chart selections remain an investigation even after focus moves away.
    if (document.querySelector('.noc-page [data-range][aria-pressed="true"]:not([data-range="24h"]), .noc-page [data-chart-legend] [aria-pressed="false"]')) return false;
    if (document.querySelector('.noc-page details[open]')) return false;
    if (document.querySelector('.noc-page [data-failed], .noc-page button[disabled], .noc-page select[disabled]')) return false;
    return !(document.activeElement && document.activeElement.closest(
      'a, button, input, select, textarea, summary, [contenteditable="true"], [role="button"]'
    ));
  }
  async function refreshBoard(manual) {
    if (checking || document.querySelector('.noc-page button[disabled], .noc-page select[disabled]')
        || (!manual && (paused || !idle()))) return;
    var startedBoard = document.querySelector('.noc-page');
    var generation = startedBoard.dataset.actionGeneration || '0';
    checking = true;
    var controller = new AbortController();
    var timeout = window.setTimeout(function () { controller.abort(); }, 10000);
    try {
      // A failed/expired-session response must not replace the useful board with an error page.
      var response = await fetch(window.location.href, {
        credentials: 'same-origin', cache: 'no-store', signal: controller.signal,
        headers: { Accept: 'text/html' }
      });
      var target = new URL(response.url);
      if (!response.ok || response.redirected || target.origin !== window.location.origin
          || target.pathname !== window.location.pathname
          || !(response.headers.get('content-type') || '').includes('text/html')) throw new Error('Not a board response');
      var next = new DOMParser().parseFromString(await response.text(), 'text/html');
      var nextBoard = next.querySelector('.noc-page');
      var board = document.querySelector('.noc-page');
      if (!nextBoard || !nextBoard.querySelector('#noc-refresh') || !nextBoard.dataset.csrf
          || !nextBoard.querySelector('[data-metric-history]') || typeof window.mpNocBindActions !== 'function') throw new Error('Health board missing');
      // Even a completed action makes this older snapshot stale. Preserve success and failure UI.
      if (board !== startedBoard || (board.dataset.actionGeneration || '0') !== generation) return;
      // The user may have started work while the request was in flight.
      if (document.querySelector('.noc-page button[disabled], .noc-page select[disabled]') || (!manual && !idle())) return;
      // Apply the checked response itself. Never issue an unchecked second navigation.
      var replacement = document.importNode(nextBoard, true);
      replacement.querySelectorAll('script').forEach(function (script) { script.remove(); });
      // The shared chart owns its own polling and event listeners; keep that live instance.
      var chart = board.querySelector('[data-metric-history]');
      if (!chart) throw new Error('Current chart missing');
      window.mpNocBindActions(replacement, replacement.dataset.csrf);
      replacement.querySelector('[data-metric-history]').replaceWith(chart);
      board.replaceWith(replacement);
      paused = false;
      showPaused(false);
    } catch (e) {
      paused = true; // Back off until the person explicitly presses Refresh.
      showPaused(true);
    } finally {
      window.clearTimeout(timeout);
      checking = false;
    }
  }
  document.addEventListener('click', function (event) {
    if (event.target.closest('#noc-refresh')) refreshBoard(true);
  });
  window.setInterval(function () { refreshBoard(false); }, 60000);
})();
