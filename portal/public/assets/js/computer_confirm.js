/* Computer pages (agent.php for Windows, native_device.php for Mac and Linux): ask before a form or a
   tool changes this computer, in the #cp-confirm dialog that lib/computer_confirm.php prints just before
   this script. Loaded without defer, before any form on the page exists, so a form marked
   data-cp-confirm cannot be sent without the question. Text only (textContent). It only asks: the
   server decides who may do what. */
(function () {
  'use strict';
  var dialog = document.getElementById('cp-confirm');
  var title = document.getElementById('cp-confirm-title');
  var body = document.getElementById('cp-confirm-body');
  var okButton = dialog ? dialog.querySelector('[data-cp-confirm-ok]') : null;
  var fieldBox = document.getElementById('cp-confirm-fields');
  var settle = null, opener = null, fieldInputs = null, cautious = false;

  function finish(answer) {
    var done = settle; settle = null;
    if (dialog && dialog.open) dialog.close();
    if (opener && opener.isConnected && typeof opener.focus === 'function') opener.focus();
    opener = null;
    if (done) done(answer);
  }
  /* Ask. Resolves true only when the person presses the dialog's own button. A browser without
     <dialog> gets the browser's confirm box, so the question is never skipped. */
  // A browser with <dialog> but no form.requestSubmit() (Safari 15.4 to 15.6) is asked in its own confirm
  // box too: after a yes in the dialog the form would go by form.submit(), which drops the pressed
  // button's name and value.
  function noDialog() {
    return !dialog || !okButton || typeof dialog.showModal !== 'function'
      || typeof HTMLFormElement.prototype.requestSubmit !== 'function';
  }
  /* A click on the dimmed page, outside the drawer's own box (a click on its padding is not one). */
  function outside(ev) {
    if (ev.target !== dialog) return false;
    var r = dialog.getBoundingClientRect();
    return ev.clientX < r.left || ev.clientX > r.right || ev.clientY < r.top || ev.clientY > r.bottom;
  }
  function plain(question) {
    var text = String(question.title || 'Continue?'), more = String(question.body || '');
    return more ? text + '\n\n' + more : text;
  }
  function ask(question) {
    var text = String(question.title || 'Continue?');
    var more = String(question.body || '');
    var fields = Array.isArray(question.fields) ? question.fields : [];
    if (noDialog()) {
      // No <dialog>: the browser's own boxes ask instead, one line per parameter.
      var yes = window.confirm(plain(question));
      if (!yes || !fields.length) return Promise.resolve(yes);
      var typed = {};
      for (var n = 0; n < fields.length; n++) {
        var value = window.prompt(String(fields[n].label || fields[n].name), '');
        if (value === null) return Promise.resolve(false);
        typed[fields[n].name] = value;
      }
      return Promise.resolve(typed);
    }
    if (settle) finish(false);                       // a second question replaces an unanswered one
    title.textContent = text;
    body.textContent = more; body.hidden = more === '';
    okButton.textContent = String(question.ok || 'Continue');
    okButton.className = question.danger ? 'btn-danger' : 'btn-primary';
    cautious = Boolean(question.danger);             // what cannot be undone is never a yes by the Enter key
    // A tool's parameters, when it has any: one labelled field each, built as text. The answer is then
    // the values typed, in place of a plain yes.
    fieldInputs = null;
    if (fieldBox) {
      fieldBox.textContent = '';
      fieldBox.hidden = fields.length === 0;
      if (fields.length) fieldInputs = {};
      fields.forEach(function (field) {
        var label = document.createElement('label'), input;
        label.appendChild(document.createTextNode(String(field.label || field.name)));
        if (Array.isArray(field.options)) {
          input = document.createElement('select');
          field.options.forEach(function (o) { var op = document.createElement('option'); op.value = String(o); op.textContent = String(o); input.appendChild(op); });
        } else {
          input = document.createElement('input');
          input.type = field.number ? 'number' : 'text';
        }
        input.name = String(field.name);
        label.appendChild(input);
        fieldBox.appendChild(label);
        fieldInputs[field.name] = input;
      });
    }
    opener = question.opener || document.activeElement;
    return new Promise(function (resolve) {
      settle = resolve;
      dialog.showModal();
      // What cannot be undone starts on Cancel; a question with fields starts on its first field;
      // everything else starts on its own button.
      var firstField = fieldInputs ? fieldBox.querySelector('input, select') : null;
      (question.danger ? dialog.querySelector('.ep-drawer-actions [data-cp-confirm-cancel]') : (firstField || okButton)).focus();
    });
  }
  /* What a yes carries: the fields' values when the question had fields, else true. */
  function yesAnswer() {
    if (!fieldInputs) return true;
    var values = {};
    for (var name in fieldInputs) values[name] = fieldInputs[name].value;
    return values;
  }
  window.mpComputerConfirm = ask;

  if (dialog) {
    okButton.addEventListener('click', function () { finish(yesAnswer()); });
    // Enter in a field is a yes, as in any form, except for what cannot be undone: that dialog opens on
    // Cancel, and Enter in one of its fields does nothing. Its own button is the only yes.
    if (fieldBox) fieldBox.addEventListener('keydown', function (ev) {
      if (ev.key !== 'Enter' || !(ev.target instanceof HTMLInputElement)) return;
      ev.preventDefault();
      if (!cautious) finish(yesAnswer());
    });
    [].forEach.call(dialog.querySelectorAll('[data-cp-confirm-cancel]'), function (b) { b.addEventListener('click', function () { finish(false); }); });
    dialog.addEventListener('cancel', function (ev) { ev.preventDefault(); finish(false); });          // Escape
    dialog.addEventListener('click', function (ev) { if (outside(ev)) finish(false); });               // the dimmed page
  }

  /* A form, or the button that sends it, marked data-cp-confirm is held until the answer is yes. It is
     then sent as it was, with the same button, so the request is the one the form always made. */
  var answered = new WeakSet();
  document.addEventListener('submit', function (ev) {
    var form = ev.target;
    if (!(form instanceof HTMLFormElement)) return;
    var button = ev.submitter || null;
    var marked = button && button.hasAttribute('data-cp-confirm') ? button : (form.hasAttribute('data-cp-confirm') ? form : null);
    if (!marked) return;
    if (answered.has(form)) { answered.delete(form); return; }
    var question = { title: marked.getAttribute('data-cp-confirm'), body: marked.getAttribute('data-cp-confirm-body'),
          ok: marked.getAttribute('data-cp-confirm-ok'), danger: marked.hasAttribute('data-cp-confirm-danger'),
          opener: button || form.querySelector('button, [type=submit]') };
    // Without <dialog> the browser's box answers at once, inside this event: a yes lets this very
    // submission go on (a form cannot be sent again while its submit event is still being handled).
    if (noDialog()) {
      if (!window.confirm(plain(question))) { ev.preventDefault(); ev.stopPropagation(); }
      return;
    }
    ev.preventDefault();
    ev.stopPropagation();
    ask(question).then(function (yes) {
      if (!yes) return;
      answered.add(form);
      if (typeof form.requestSubmit === 'function') form.requestSubmit(button || undefined);
      else form.submit();
      // The yes is for this one submission. If the browser stopped it (a required field left empty),
      // no submit event came to use the flag up, so it is cleared here: the next press asks again.
      answered.delete(form);
    });
  }, true);
})();
