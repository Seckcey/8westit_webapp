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
})();
