/* Presentation preferences only; no application credentials or records. */
(() => {
  const root = document.documentElement;
  const read = key => { try { return localStorage.getItem(key); } catch (_) { return null; } };
  const write = (key, value) => { try { localStorage.setItem(key, value); } catch (_) {} };
  const applyTheme = value => {
    if (value === 'light' || value === 'dark') root.dataset.theme = value;
    else delete root.dataset.theme;
  };
  const saved = read('freedom-crm-theme');
  applyTheme(saved);
  document.addEventListener('DOMContentLoaded', () => {
    const theme = document.querySelector('[data-theme-select]');
    if (theme) {
      theme.closest('label').hidden = false;
      theme.value = saved === 'light' || saved === 'dark' ? saved : 'system';
      theme.addEventListener('change', () => {
        applyTheme(theme.value);
        write('freedom-crm-theme', theme.value);
      });
    }
    document.addEventListener('change', event => {
      const select = event.target.closest?.('[data-union-select]');
      if (!select) return;
      const union = select.closest('[data-union]');
      for (const branch of union.querySelectorAll(':scope > [data-union-branch]')) {
        const active = branch.dataset.unionBranch === select.value;
        branch.hidden = !active;
        branch.disabled = !active;
      }
    });
    document.addEventListener('click', event => {
      const add = event.target.closest?.('[data-repeat-add]');
      const remove = event.target.closest?.('[data-repeat-remove]');
      if (add) {
        const repeat = add.closest('[data-repeat]');
        const items = repeat.querySelector(':scope > [data-repeat-items]');
        const source = repeat.querySelector(':scope > [data-repeat-template]');
        const next = Number(repeat.dataset.next);
        const fragment = document.createElement('template');
        fragment.innerHTML = source.innerHTML.replaceAll(repeat.dataset.token, String(next));
        items.append(fragment.content);
        repeat.dataset.next = String(next + 1);
        items.lastElementChild?.querySelector('select,input,textarea,button')?.focus();
      } else if (remove) {
        const repeat = remove.closest('[data-repeat]');
        remove.closest('[data-repeat-row]')?.remove();
        repeat.querySelector(':scope > [data-repeat-add]')?.focus();
      }
    });
    const toggle = document.querySelector('[data-nav-toggle]');
    const nav = document.getElementById('owner-navigation');
    if (!toggle || !nav) return;
    toggle.hidden = false;
    const narrow = matchMedia('(max-width: 800px)');
    const show = expanded => {
      root.classList.toggle('nav-collapsed', !expanded);
      toggle.setAttribute('aria-expanded', String(expanded));
      if (narrow.matches) nav.hidden = !expanded;
      else nav.hidden = false;
    };
    const restore = () => show(narrow.matches ? false : read('freedom-crm-nav') !== 'collapsed');
    restore();
    toggle.addEventListener('click', () => {
      const expand = toggle.getAttribute('aria-expanded') !== 'true';
      show(expand);
      if (!narrow.matches) write('freedom-crm-nav', expand ? 'expanded' : 'collapsed');
    });
    narrow.addEventListener('change', restore);
  });
})();
