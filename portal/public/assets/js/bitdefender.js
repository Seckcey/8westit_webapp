(() => {
  'use strict';
  const root = document.querySelector('.bd-workspace');
  if (!root) return;
  const filters = Array.from(root.querySelectorAll('[data-bd-filter]'));
  const packages = Array.from(root.querySelectorAll('[data-bd-modules]'));
  const count = root.querySelector('[data-bd-filter-count]');
  const empty = root.querySelector('[data-bd-no-packages]');
  function filterPackages() {
    const selected = filters.filter(input => input.checked).map(input => input.dataset.bdFilter);
    let visible = 0;
    packages.forEach(pkg => {
      const modules = pkg.dataset.bdModules.split(' ');
      pkg.hidden = !selected.every(module => modules.includes(module));
      if (!pkg.hidden) visible++;
    });
    if (count) count.textContent = `${visible} ${visible === 1 ? 'package' : 'packages'} match`;
    if (empty) empty.hidden = visible !== 0;
  }
  filters.forEach(input => input.addEventListener('change', filterPackages));

  const clientFilters = root.querySelector('[data-bd-client-filters]');
  const clientSearch = root.querySelector('[data-bd-client-search]');
  const clientStatus = root.querySelector('[data-bd-client-status]');
  const clientRows = Array.from(root.querySelectorAll('[data-bd-client-row]'));
  const clientCount = root.querySelector('[data-bd-client-count]');
  const noClients = root.querySelector('[data-bd-no-clients]');
  if (clientFilters && clientSearch && clientStatus) {
    const indexedRows = clientRows.map(row => ({ row, text: [
      row.querySelector('[data-bd-client-name]')?.textContent || '',
      row.querySelector('[data-bd-company-name]')?.textContent || ''
    ].join(' ').toLocaleLowerCase() }));
    function filterClients() {
      const search = clientSearch.value.trim().toLocaleLowerCase();
      const status = clientStatus.value;
      let visible = 0;
      indexedRows.forEach(({ row, text }) => {
        const connected = row.dataset.bdConnection === 'connected';
        row.hidden = !text.includes(search) || (status === 'connected' && !connected)
          || (status === 'needs_setup' && connected);
        if (!row.hidden) visible++;
      });
      if (clientCount) clientCount.textContent = `${visible} of ${clientRows.length} clients shown`;
      if (noClients) noClients.hidden = visible !== 0 || clientRows.length === 0;
    }
    clientSearch.addEventListener('input', filterClients);
    clientStatus.addEventListener('change', filterClients);
    clientFilters.hidden = false;
    filterClients();
  }
})();
