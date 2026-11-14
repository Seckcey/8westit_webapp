/* One in-page question before an action that deletes, turns on or changes something, in place of the
   browser's own confirm box (audit B, P11). Loaded in <head> without defer by layout_header(), so the
   listener exists before any form below it: a form marked data-confirm cannot be sent without the
   question.

   Markup, on a <form> or on the submit button that sends it:
     data-confirm="Delete this schedule?"     the question (the dialog's heading)
     data-confirm-body="..."                   optional: one sentence on what happens
     data-confirm-ok="Delete schedule"         optional: the verb on the yes button (default "Continue")
     data-confirm-danger                       optional: red yes button; opens on Cancel; Enter is never a yes
   Script: window.mpConfirm({title, body, ok, danger}) resolves true only on the dialog's own yes button.
   With field: {label, value} it also asks for one line of text and resolves to what was typed (a string,
   possibly empty) on a yes, or false on anything else.

   Text only (textContent). It only asks: the server decides who may do what. The computer pages keep
   their own dialog (computer_confirm.js, data-cp-confirm), which also takes a tool's parameters. */
(function () {
  'use strict';
  var dialog = null, titleEl = null, bodyEl = null, okButton = null, cancelButton = null;
  var fieldLabel = null, fieldText = null, fieldInput = null;
  var settle = null, opener = null, asking = null;

  /* The in-page dialog needs <dialog> and form.requestSubmit(): a form sent after a yes must carry the
     button that was pressed (its name and value), and form.submit() drops it. A browser with <dialog> but
     no requestSubmit (Safari 15.4 to 15.6) is asked in its own confirm box instead, inside the submit
     event, which keeps the pressed button. */
  function supported() {
    return typeof window.HTMLDialogElement === 'function'
      && typeof document.createElement('dialog').showModal === 'function'
      && typeof HTMLFormElement === 'function' && typeof HTMLFormElement.prototype.requestSubmit === 'function';
  }
  /* A click on the dimmed page, outside the dialog's own box (a click on its padding is not one). */
  function outside(ev) {
    if (ev.target !== dialog) return false;
    var r = dialog.getBoundingClientRect();
    return ev.clientX < r.left || ev.clientX > r.right || ev.clientY < r.top || ev.clientY > r.bottom;
  }
  function plain(q) {
    var text = String(q.title || 'Continue?'), more = String(q.body || '');
    return more ? text + '\n\n' + more : text;
  }
  function el(tag, cls, text) {
    var node = document.createElement(tag);
    if (cls) node.className = cls;
    if (text) node.textContent = text;
    return node;
  }
  function build() {
    if (dialog) return;
    dialog = el('dialog', 'mp-confirm');
    dialog.id = 'mp-confirm';
    dialog.setAttribute('aria-labelledby', 'mp-confirm-title');
    dialog.setAttribute('aria-describedby', 'mp-confirm-body');
    titleEl = el('h2'); titleEl.id = 'mp-confirm-title';
    bodyEl = el('p', 'mp-confirm-body'); bodyEl.id = 'mp-confirm-body';
    fieldLabel = el('label', 'mp-confirm-field');
    fieldText = el('span');
    fieldInput = el('input'); fieldInput.type = 'text'; fieldInput.id = 'mp-confirm-input'; fieldInput.autocomplete = 'off';
    fieldLabel.appendChild(fieldText); fieldLabel.appendChild(fieldInput);
    var actions = el('div', 'mp-confirm-actions');
    cancelButton = el('button', 'btn-ghost', 'Cancel'); cancelButton.type = 'button';
    okButton = el('button', 'btn-primary'); okButton.type = 'button';
    actions.appendChild(cancelButton); actions.appendChild(okButton);
    dialog.appendChild(titleEl); dialog.appendChild(bodyEl); dialog.appendChild(fieldLabel); dialog.appendChild(actions);
    document.body.appendChild(dialog);
    okButton.addEventListener('click', function () { finish(yes()); });
    // Enter in the text field is a yes, as in any form, except for what cannot be undone.
    fieldInput.addEventListener('keydown', function (ev) {
      if (ev.key !== 'Enter') return;
      ev.preventDefault();
      if (asking && !asking.danger) finish(yes());
    });
    cancelButton.addEventListener('click', function () { finish(false); });
    dialog.addEventListener('cancel', function (ev) { ev.preventDefault(); finish(false); });       // Escape
    dialog.addEventListener('click', function (ev) { if (outside(ev)) finish(false); });            // the dimmed page
  }
  /* What a yes carries: the text typed when the question has a field, else true. */
  function yes() { return asking && asking.field ? String(fieldInput.value) : true; }
  function finish(answer) {
    var done = settle; settle = null; asking = null;
    if (dialog && dialog.open) dialog.close();
    if (opener && opener.isConnected && typeof opener.focus === 'function') opener.focus();
    opener = null;
    if (done) done(answer);
  }
  /* Ask. A browser without <dialog> gets its own confirm box, so the question is never skipped. */
  function ask(question) {
    var q = question || {};
    var field = q.field && typeof q.field === 'object' ? q.field : null;
    if (!supported() || !document.body) {
      if (!field) return Promise.resolve(window.confirm(plain(q)));
      var typed = window.prompt(plain(q) + (field.label ? '\n\n' + String(field.label) : ''), String(field.value || ''));
      return Promise.resolve(typed === null ? false : String(typed));
    }
    build();
    if (settle) finish(false);                       // a second question replaces an unanswered one
    var more = String(q.body || '');
    titleEl.textContent = String(q.title || 'Continue?');
    bodyEl.textContent = more; bodyEl.hidden = more === '';
    fieldLabel.hidden = !field;
    fieldText.textContent = field ? String(field.label || '') : '';
    fieldInput.value = field ? String(field.value || '') : '';
    okButton.textContent = String(q.ok || 'Continue');
    okButton.className = q.danger ? 'btn-danger' : 'btn-primary';
    opener = q.opener || document.activeElement;
    asking = { danger: Boolean(q.danger), field: Boolean(field) };
    return new Promise(function (resolve) {
      settle = resolve;
      dialog.showModal();
      // A question with a field starts in it; what cannot be undone starts on Cancel, so Enter or Space
      // alone is never a yes; anything else starts on its own button.
      if (field) { fieldInput.focus(); fieldInput.select(); }
      else (q.danger ? cancelButton : okButton).focus();
    });
  }
  window.mpConfirm = ask;

  /* A form, or the button that sends it, marked data-confirm is held until the answer is yes. It is then
     sent as it was, with the same button, so the request is the one the form always made. */
  var answered = new WeakSet();
  document.addEventListener('submit', function (ev) {
    var form = ev.target;
    if (!(form instanceof HTMLFormElement)) return;
    var button = ev.submitter || null;
    var marked = button && button.hasAttribute('data-confirm') ? button
      : (form.hasAttribute('data-confirm') ? form : null);
    if (!marked) return;
    if (answered.has(form)) { answered.delete(form); return; }
    var question = {
      title: marked.getAttribute('data-confirm'),
      body: marked.getAttribute('data-confirm-body'),
      ok: marked.getAttribute('data-confirm-ok'),
      danger: marked.hasAttribute('data-confirm-danger'),
      opener: button || form.querySelector('button, [type=submit]')
    };
    // Without <dialog> the browser's box answers at once, inside this event: a yes lets this very
    // submission go on (a form cannot be sent again while its submit event is still being handled).
    if (!supported()) {
      if (!window.confirm(plain(question))) { ev.preventDefault(); ev.stopImmediatePropagation(); }
      return;
    }
    ev.preventDefault();
    ev.stopImmediatePropagation();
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
