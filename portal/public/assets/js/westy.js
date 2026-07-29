/* Milepost — Phase 6 build 6.0c: Westy chat bubble.
 * Advise-only: the ONLY network call this file makes is POST api/assistant_chat.php.
 * No secrets, no actions, no storage beyond this page's in-memory history (sent back bounded). */
(function () {
  'use strict';
  var root = document.getElementById('westy-root');
  if (!root) return;
  var bubble = document.getElementById('westy-bubble');
  var panel = document.getElementById('westy-panel');
  var closeBtn = document.getElementById('westy-close');
  var log = document.getElementById('westy-log');
  var form = document.getElementById('westy-form');
  var input = document.getElementById('westy-input');
  var sendBtn = document.getElementById('westy-send');
  var history = [];   // [{q,a}] — session-only, capped at 6
  var busy = false;

  function addMsg(who, text) {
    var div = document.createElement('div');
    div.className = 'westy-msg westy-' + who;
    div.textContent = text;
    log.appendChild(div);
    log.scrollTop = log.scrollHeight;
  }

  function setOpen(open) {
    panel.hidden = !open;
    bubble.setAttribute('aria-expanded', open ? 'true' : 'false');
    if (open && !log.children.length) {
      addMsg('westy', "Hi! I'm Westy. Ask me how to use Milepost — I explain, I never click anything.");
    }
    if (open) input.focus();
  }

  bubble.addEventListener('click', function () { setOpen(panel.hidden); });
  closeBtn.addEventListener('click', function () { setOpen(false); });

  form.addEventListener('submit', function (ev) {
    ev.preventDefault();
    if (busy) return;
    var msg = input.value.trim();
    if (!msg) return;
    busy = true;
    sendBtn.disabled = true;
    addMsg('me', msg);
    input.value = '';
    var thinking = document.createElement('div');
    thinking.className = 'westy-msg westy-westy westy-thinking';
    thinking.textContent = 'Westy is thinking…';
    log.appendChild(thinking);
    log.scrollTop = log.scrollHeight;

    var body = new URLSearchParams();
    body.set('csrf', root.getAttribute('data-csrf') || '');
    body.set('message', msg);
    body.set('history', JSON.stringify(history.slice(-6)));

    fetch('api/assistant_chat.php', {
      method: 'POST',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
      body: body.toString(),
      credentials: 'same-origin'
    }).then(function (r) {
      // A deliberate error answer (e.g. a 502 when the provider hiccups) is JSON, but an edge/proxy
      // error page is not — a non-JSON reply means "answered but unavailable", NEVER "you are offline".
      return r.json().then(function (j) { return { http: r.status, j: j }; },
        function () { return { http: r.status, j: null }; });
    }).then(function (res) {
      thinking.remove();
      if (res.http === 200 && res.j && res.j.ok && res.j.reply) {
        addMsg('westy', res.j.reply);
        history.push({ q: msg, a: res.j.reply });
        if (history.length > 6) history = history.slice(-6);
      } else {
        addMsg('westy', (res.j && res.j.error) ? res.j.error : 'Westy is unavailable right now — try again in a minute.');
      }
    }).catch(function () {
      thinking.remove();
      addMsg('westy', 'Westy could not reach Milepost — check your connection and try again.');
    }).finally(function () {
      busy = false;
      sendBtn.disabled = false;
      input.focus();
    });
  });
})();
