/*
 * Network map layout: drag a device (or select it and use the arrow keys), then "Save layout".
 * Progressive enhancement only: every other map adjustment is a plain form. No library, no markup
 * from strings: the script moves existing SVG elements and writes status text with textContent.
 * Positions go to the form's own action (network_map_edit.php) with the page's CSRF token, and the
 * server validates every key and coordinate again.
 */
(function () {
  'use strict';
  var svg = document.querySelector('svg.nm-svg[data-nm-editable="1"]');
  var form = document.querySelector('form[data-nm-layout-form]');
  if (!svg || !form || typeof svg.getScreenCTM !== 'function') return;
  var status = form.querySelector('[data-nm-layout-status]');
  var field = form.querySelector('input[name="positions"]');
  var MAX = 4000;
  var moved = {};
  var drag = null;
  var suppressClick = false;

  function say(text) { if (status) status.textContent = text; }
  function clamp(v) { return Math.max(0, Math.min(MAX, Math.round(v))); }
  function place(node, x, y) {
    var startX = Number(node.getAttribute('data-nm-x')) || 0;
    var startY = Number(node.getAttribute('data-nm-y')) || 0;
    x = clamp(x); y = clamp(y);
    node.setAttribute('transform', 'translate(' + (x - startX) + ' ' + (y - startY) + ')');
    moved[node.getAttribute('data-nm-key')] = [x, y];
    form.hidden = false;
    say('Save the layout to keep it. Links are redrawn when it is saved.');
  }
  function current(node) {
    var key = node.getAttribute('data-nm-key');
    if (moved[key]) return moved[key];
    return [Number(node.getAttribute('data-nm-x')) || 0, Number(node.getAttribute('data-nm-y')) || 0];
  }
  function point(event) {
    var matrix = svg.getScreenCTM();
    if (!matrix) return null;
    var p = svg.createSVGPoint();
    p.x = event.clientX; p.y = event.clientY;
    return p.matrixTransform(matrix.inverse());
  }

  Array.prototype.forEach.call(svg.querySelectorAll('a[data-nm-key]'), function (node) {
    node.addEventListener('pointerdown', function (event) {
      if (event.button !== 0) return;
      var p = point(event);
      if (!p) return;
      var at = current(node);
      drag = { node: node, dx: p.x - at[0], dy: p.y - at[1], startX: p.x, startY: p.y, moved: false };
      node.setPointerCapture(event.pointerId);
    });
    node.addEventListener('pointermove', function (event) {
      if (!drag || drag.node !== node) return;
      var p = point(event);
      if (!p) return;
      if (!drag.moved && Math.abs(p.x - drag.startX) + Math.abs(p.y - drag.startY) < 4) return;
      drag.moved = true;
      place(node, p.x - drag.dx, p.y - drag.dy);
    });
    node.addEventListener('pointerup', function () {
      if (drag && drag.node === node && drag.moved) suppressClick = true;
      drag = null;
    });
    node.addEventListener('click', function (event) {
      if (suppressClick) { event.preventDefault(); suppressClick = false; }
    });
    node.addEventListener('keydown', function (event) {
      var step = event.shiftKey ? 40 : 10;
      var delta = { ArrowLeft: [-step, 0], ArrowRight: [step, 0], ArrowUp: [0, -step], ArrowDown: [0, step] }[event.key];
      if (!delta) return;
      event.preventDefault();
      var at = current(node);
      place(node, at[0] + delta[0], at[1] + delta[1]);
    });
  });

  form.addEventListener('submit', function (event) {
    event.preventDefault();
    var keys = Object.keys(moved);
    if (!keys.length) { say('Move a device first.'); return; }
    field.value = JSON.stringify(moved);
    var button = form.querySelector('button[type="submit"]');
    if (button) button.disabled = true;
    say('Saving…');
    fetch(form.getAttribute('action'), {
      method: 'POST',
      credentials: 'same-origin',
      headers: { 'Accept': 'application/json' },
      body: new URLSearchParams(new FormData(form))
    }).then(function (response) {
      return response.json().catch(function () { return { ok: false, error: 'The layout could not be saved.' }; });
    }).then(function (result) {
      if (result && result.ok === true) { window.location.reload(); return; }
      if (button) button.disabled = false;
      say(result && typeof result.error === 'string' ? result.error : 'The layout could not be saved.');
    }).catch(function () {
      if (button) button.disabled = false;
      say('The layout could not be saved. Check the connection and try again.');
    });
  });
}());
