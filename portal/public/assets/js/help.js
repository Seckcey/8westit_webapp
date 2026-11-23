(() => {
  'use strict';
  const help = document.querySelector('.mp-help');
  const token = help?.querySelector('.mp-help-search input[name="csrf"]');
  if (!token) return;

  for (const group of help.querySelectorAll('.mp-help-vote')) {
    const article = group.closest('article').id;
    const buttons = group.querySelectorAll('button[data-helpful]');
    const status = group.querySelector('[role="status"]');
    for (const button of buttons) {
      button.addEventListener('click', async () => {
        const helpful = button.getAttribute('aria-pressed') === 'true' ? '' : button.dataset.helpful;
        for (const choice of buttons) choice.disabled = true;
        status.textContent = '';
        try {
          const response = await fetch('api/help_vote.php', {
            method: 'POST',
            credentials: 'same-origin',
            body: new URLSearchParams({csrf: token.value, article, helpful}),
          });
          if (response.status === 401 || response.status === 403) {
            status.textContent = 'Reload the page and try again.';
            return;
          }
          if (!response.ok) throw new Error();
          const saved = await response.json();
          const expected = helpful === '' ? null : helpful === '1';
          if (saved.ok !== true || saved.article !== article || saved.helpful !== expected) throw new Error();
          for (const choice of buttons) choice.setAttribute('aria-pressed', String(choice.dataset.helpful === helpful));
          status.textContent = 'Saved';
        } catch {
          status.textContent = 'Could not save. Try again.';
        } finally {
          for (const choice of buttons) choice.disabled = false;
        }
      });
    }
  }
})();
