(() => {
  'use strict';
  document.querySelectorAll('[data-provider-directory]').forEach(directory => {
    const search = directory.querySelector('[data-provider-search]');
    const filter = directory.querySelector('[data-provider-filter]');
    if (!search || !filter) return;
    const rows = Array.from(directory.querySelectorAll('[data-provider-row]'));
    const update = () => {
      const query = search.value.trim().toLocaleLowerCase();
      let visible = 0;
      rows.forEach(row => {
        row.hidden = !row.dataset.providerSearchText.toLocaleLowerCase().includes(query)
          || (filter.value !== 'all' && filter.value !== row.dataset.providerState);
        if (!row.hidden) visible++;
      });
      directory.querySelector('[data-provider-count]').textContent = `${visible} of ${rows.length} saved sites shown`;
      directory.querySelector('[data-provider-empty]').hidden = visible !== 0;
    };
    search.addEventListener('input', update);
    filter.addEventListener('change', update);
    directory.querySelector('[data-provider-reset]').addEventListener('click', () => {
      search.value = ''; filter.value = 'all'; update(); search.focus();
    });
    directory.querySelector('[data-provider-filters]').hidden = false;
    update();
  });

  // Progressive enhancement only: validation, confirmations, CSRF and POST handling stay native.
  const pending = new Map();
  document.querySelectorAll('[data-provider-forms] form[method="post"]').forEach(form => {
    form.addEventListener('submit', event => {
      if (event.defaultPrevented) return; // A cancelled inline confirmation must remain usable.
      if (pending.has(form)) { event.preventDefault(); return; }
      const button = event.submitter;
      const text = button?.textContent;
      const notice = document.createElement('p');
      notice.className = 'provider-pending';
      notice.setAttribute('role', 'status');
      notice.textContent = 'Waiting for the server. This action has not been confirmed yet.';
      form.append(notice);
      form.setAttribute('aria-busy', 'true');
      if (button) { button.setAttribute('aria-disabled', 'true'); button.textContent = 'Please wait…'; }
      pending.set(form, {button, text, notice});
    });
  });
  window.addEventListener('pageshow', () => {
    pending.forEach(({button, text, notice}, form) => {
      form.removeAttribute('aria-busy'); notice.remove();
      if (button) { button.removeAttribute('aria-disabled'); button.textContent = text; }
    });
    pending.clear();
  });
})();
