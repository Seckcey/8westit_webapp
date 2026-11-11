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

  // The list of computers: one protection state at a time, and a search by computer or client. The
  // rows are all on the page, so without this script nothing is hidden and nothing is lost.
  const computerTools = root.querySelector('[data-bd-computer-tools]');
  const stateButtons = Array.from(root.querySelectorAll('[data-bd-state-filter]'));
  const computerRows = Array.from(root.querySelectorAll('[data-bd-computer-row]'));
  if (computerTools && stateButtons.length && computerRows.length) {
    const computerSearch = root.querySelector('[data-bd-computer-search]');
    const computerCount = root.querySelector('[data-bd-computer-count]');
    const noComputers = root.querySelector('[data-bd-no-computers]');
    const indexed = computerRows.map(row => ({ row, text: (row.dataset.bdSearch || '').toLocaleLowerCase() }));
    let shown = (stateButtons.find(button => button.classList.contains('is-on')) || stateButtons[0]).dataset.bdStateFilter;
    function filterComputers() {
      const search = computerSearch ? computerSearch.value.trim().toLocaleLowerCase() : '';
      let visible = 0;
      indexed.forEach(({ row, text }) => {
        row.hidden = (shown !== 'all' && row.dataset.bdState !== shown) || !text.includes(search);
        if (!row.hidden) visible++;
      });
      stateButtons.forEach(button => {
        const on = button.dataset.bdStateFilter === shown;
        button.classList.toggle('is-on', on);
        button.setAttribute('aria-pressed', on ? 'true' : 'false');
      });
      if (computerCount) computerCount.textContent = `${visible} of ${computerRows.length} ${computerRows.length === 1 ? 'computer' : 'computers'} shown`;
      if (noComputers) noComputers.hidden = visible !== 0;
    }
    function show(state) {
      if (!stateButtons.some(button => button.dataset.bdStateFilter === state)) return;
      shown = state;
      filterComputers();
    }
    stateButtons.forEach(button => button.addEventListener('click', () => show(button.dataset.bdStateFilter)));
    if (computerSearch) computerSearch.addEventListener('input', filterComputers);
    // A count is a way in: choosing a tile shows that state's computers.
    root.querySelectorAll('[data-bd-state-tile]').forEach(tile => {
      const state = tile.dataset.bdStateTile;
      if (!stateButtons.some(button => button.dataset.bdStateFilter === state)) return;
      tile.setAttribute('role', 'button');
      tile.tabIndex = 0;
      tile.classList.add('is-link');
      const open = () => { show(state); computerTools.scrollIntoView({ block: 'nearest' }); };
      tile.addEventListener('click', open);
      tile.addEventListener('keydown', event => {
        if (event.key === 'Enter' || event.key === ' ') { event.preventDefault(); open(); }
      });
    });
    computerTools.hidden = false;
    filterComputers();
  }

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
