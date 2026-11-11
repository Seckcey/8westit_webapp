/* Refresh the server-rendered board without interrupting a control, disclosure or pending action. */
(function () {
  'use strict';
  if (!document.querySelector('.noc-page')) return;
  var refresh = document.getElementById('noc-refresh');
  if (refresh) refresh.addEventListener('click', function () { window.location.reload(); });
  window.setInterval(function () {
    if (document.visibilityState !== 'visible') return;
    // A chart investigation is ongoing even after focus moves away. Keep its local selections.
    if (document.querySelector('.noc-page [data-range][aria-pressed="true"]:not([data-range="24h"]), .noc-page [data-chart-legend] [aria-pressed="false"]')) return;
    if (document.querySelector('.noc-page details[open]')) return;
    if (document.querySelector('.noc-page button[disabled], .noc-page select[disabled]')) return;
    if (document.activeElement && document.activeElement.closest(
      'a, button, input, select, textarea, summary, [contenteditable="true"], [role="button"]'
    )) return;
    window.location.reload();
  }, 60000);
})();
