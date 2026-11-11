/* Local presentation only. Setup credentials never leave this origin. */
(function () {
  'use strict';
  var tabs = Array.from(document.querySelectorAll('[data-setup-target]'));
  var panels = Array.from(document.querySelectorAll('[data-setup-panel]'));
  var qr = document.querySelector('[data-qr-text]');
  tabs.forEach(function (tab) {
    tab.addEventListener('click', function () {
      var target = tab.getAttribute('data-setup-target');
      tabs.forEach(function (item) {
        var selected = item === tab;
        item.classList.toggle('is-selected', selected);
        item.setAttribute('aria-pressed', selected ? 'true' : 'false');
      });
      panels.forEach(function (panel) {
        var shown = panel.getAttribute('data-setup-panel') === target;
        panel.hidden = !shown;
        // The link's code is drawn once. It sits in whichever panel shares the link.
        if (shown && qr && target !== 'this' && qr.parentNode !== panel) panel.appendChild(qr);
      });
      var download = document.querySelector('[data-setup-download]');
      if (download) download.hidden = target !== 'this';
    });
  });
  if (qr && window.QRCode) new QRCode(qr, { text: qr.getAttribute('data-qr-text'), width: 160, height: 160 });
})();
