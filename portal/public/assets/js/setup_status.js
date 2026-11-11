/* Step 3 of Add a computer: "Keep checking for me".
 *
 * This file asks one address one yes-or-no question and reads one boolean back. It never sees, sends
 * or stores a setup link, a key or an install command: those stay in the page and in setup.js, which
 * makes no request at all. */
(function () {
  'use strict';
  // "Keep checking for me" on step 3. The person starts it and can stop it; it stops by itself after a
  // fixed number of looks. Each look asks setup_status.php one yes-or-no question (has the first
  // computer of this link checked in?) and gets back nothing else. The page is never reloaded: the only
  // things a look can change are the words of one status line and, once, the waiting block. Focus is
  // left where it is, with one exception: when the computer arrives and the person's focus is inside
  // the block that gives way, it goes to the one button, so it is not dropped to the top of the page.
  var check = document.querySelector('[data-setup-check]');
  var line = check && check.querySelector('[data-setup-check-line]');
  var toggle = check && check.querySelector('[data-setup-check-toggle]');
  if (check && line && toggle && typeof window.fetch === 'function') {
    var url = check.getAttribute('data-setup-check-url');
    var show = check.getAttribute('data-setup-check-show');
    var every = Math.max(5, parseInt(check.getAttribute('data-setup-check-every'), 10) || 10);
    var most = Math.max(1, parseInt(check.getAttribute('data-setup-check-times'), 10) || 30);
    var minutes = Math.max(1, Math.round(most * every / 60));
    var forAbout = minutes + ' minute' + (minutes === 1 ? '' : 's');
    var timer = null, left = 0, asking = false, arrived = false;
    // The line is announced only when its words change, so a look that finds nothing new says nothing.
    var say = function (words) { if (line.textContent !== words) line.textContent = words; };
    var stop = function (words) {
      if (timer !== null) window.clearInterval(timer);
      timer = null; left = 0;
      toggle.textContent = 'Keep checking for me';
      say(words);
    };
    var onArrived = function () {
      stop('A computer has checked in. Milepost has stopped checking.');
      arrived = true;
      toggle.textContent = 'Show the computer';
      var held = document.activeElement, losing = false;
      Array.prototype.forEach.call(document.querySelectorAll('[data-setup-before-arrival]'), function (old) {
        if (held && old.contains(held)) losing = true;
        old.hidden = true;
      });
      var block = document.querySelector('[data-setup-arrived]');
      if (block) block.hidden = false;
      // A hidden element cannot keep focus: the browser would drop it to the top of the page. It goes
      // to the button beside the news, which is now "Show the computer". Focus anywhere else stays put.
      if (losing) toggle.focus();
    };
    var look = function () {
      if (asking || timer === null) return;
      asking = true;
      window.fetch(url, { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } })
        .then(function (response) {
          if (!response.ok) throw new Error('status ' + response.status);
          return response.json();
        })
        .then(function (answer) {
          asking = false;
          if (timer === null) return;                 // stopped while the answer was on its way
          if (answer && answer.checked_in === true) { onArrived(); return; }
          left -= 1;
          if (left <= 0) stop('Stopped checking after ' + forAbout + '. No computer has checked in yet.');
        })
        .catch(function () {
          asking = false;
          if (timer !== null) stop('Milepost could not check just now, so it stopped checking. No computer has been seen yet.');
        });
    };
    toggle.hidden = false;
    toggle.addEventListener('click', function () {
      if (arrived) {
        // The person asks for the list: the one reload on this screen, and only when they choose it.
        // (An address that differs from this one only after the # would scroll and not load, so that case reloads.)
        var target = document.createElement('a');
        target.href = show || window.location.href;
        if (target.href.split('#')[0] === window.location.href.split('#')[0]) window.location.reload();
        else window.location.href = target.href;
        return;
      }
      if (timer !== null) { stop('Stopped checking.'); return; }
      left = most;
      toggle.textContent = 'Stop checking';
      say('Checking every ' + every + ' seconds, for up to ' + forAbout + '.');
      timer = window.setInterval(look, every * 1000);
      look();
    });
  }
})();
