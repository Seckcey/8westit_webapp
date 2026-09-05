/* Local presentation only. Setup credentials never leave this origin. */
(function () {
  'use strict';
  var tabs = Array.from(document.querySelectorAll('[data-setup-target]'));
  var panels = Array.from(document.querySelectorAll('[data-setup-panel]'));
  tabs.forEach(function (tab) {
    tab.addEventListener('click', function () {
      var target = tab.getAttribute('data-setup-target');
      tabs.forEach(function (item) {
        var selected = item === tab;
        item.classList.toggle('is-selected', selected);
        item.setAttribute('aria-pressed', selected ? 'true' : 'false');
      });
      panels.forEach(function (panel) { panel.hidden = panel.getAttribute('data-setup-panel') !== target; });
      var download = document.querySelector('[data-setup-download]');
      if (download) download.hidden = target === 'another';
    });
  });
  var qr = document.querySelector('[data-qr-text]');
  if (qr && window.QRCode) new QRCode(qr, { text: qr.getAttribute('data-qr-text'), width: 160, height: 160 });
  document.querySelectorAll('a[href="#setup-system-change"]').forEach(function (link) {
    link.addEventListener('click', function () {
      var details = document.getElementById('setup-system-change');
      if (details) details.open = true;
    });
  });
})();
