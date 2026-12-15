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
    const themeToggle = document.querySelector('[data-theme-toggle]');
    const themeChoices = [...document.querySelectorAll('[data-theme-choice]')];
    const preference = matchMedia('(prefers-color-scheme: dark)');
    const resolvedTheme = () => root.dataset.theme || (preference.matches ? 'dark' : 'light');
    const syncTheme = () => {
      const active = resolvedTheme();
      const label = active === 'dark' ? 'Switch to light appearance' : 'Switch to dark appearance';
      if (themeToggle) {
        themeToggle.setAttribute('aria-label', label);
        themeToggle.title = label;
        for (const icon of themeToggle.querySelectorAll('[data-theme-icon]')) icon.hidden = icon.dataset.themeIcon !== active;
      }
      for (const choice of themeChoices) choice.checked = choice.value === (root.dataset.theme || 'system');
    };
    const choose = value => {
      applyTheme(value);
      write('freedom-crm-theme', value);
      syncTheme();
    };
    if (themeToggle) {
      themeToggle.closest('[data-theme-controls]').hidden = false;
      themeToggle.addEventListener('click', () => choose(resolvedTheme() === 'dark' ? 'light' : 'dark'));
    }
    for (const choice of themeChoices) choice.addEventListener('change', () => { if (choice.checked) choose(choice.value); });
    for (const group of document.querySelectorAll('[data-theme-choices]')) group.hidden = false;
    preference.addEventListener('change', syncTheme);
    window.addEventListener('pageshow', () => { applyTheme(read('freedom-crm-theme')); syncTheme(); });
    window.addEventListener('storage', event => {
      if (event.key === 'freedom-crm-theme') { applyTheme(event.newValue); syncTheme(); }
    });
    syncTheme();
    // The native disclosure works without JS; this makes its existing
    // result-to-configuration link a direct edit affordance as well.
    for (const link of document.querySelectorAll('a.analytics-adjust')) {
      link.addEventListener('click', () => {
        const config = document.getElementById('analytics-config');
        if (config) config.open = true;
      });
    }
    for (const link of document.querySelectorAll('a[data-open-report]')) {
      link.addEventListener('click', () => {
        const target = document.getElementById(link.hash.slice(1));
        if (target?.tagName === 'DETAILS') target.open = true;
      });
    }
    const updateRefresh = document.querySelector('[data-update-refresh]');
    if (updateRefresh) {
      // Navigate with GET (never replay an update POST). The existing
      // authenticated Settings route also performs actual HTTP readback.
      const refresh = () => {
        if (document.visibilityState !== 'visible' || document.querySelector('main details[open]') ||
            document.activeElement?.closest('main') && document.activeElement !== document.querySelector('main')) {
          setTimeout(refresh, 2000);
          return;
        }
        window.location.replace(updateRefresh.href);
      };
      setTimeout(refresh, 2000);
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
        const key = fragment.content.querySelector('[data-stage-key],[data-generated-reference]');
        if (key) key.value = Array.from(crypto.getRandomValues(new Uint8Array(16)), x => x.toString(16).padStart(2, '0')).join('');
        items.append(fragment.content);
        if (items.lastElementChild?.matches('details.stage-editor')) items.lastElementChild.open = true;
        repeat.dataset.next = String(next + 1);
        const last = items.lastElementChild;
        (last?.querySelector('textarea[name$="[title][_text]"]') || last?.querySelector('select,input,textarea,button'))?.focus();
      } else if (remove) {
        const repeat = remove.closest('[data-repeat]');
        remove.closest('[data-repeat-row]')?.remove();
        repeat.querySelector(':scope > [data-repeat-add]')?.focus();
      }
    });
    document.addEventListener('input', event => {
      const title = event.target.closest?.('textarea[name$="[title][_text]"]');
      const stage = title?.closest('.stage-editor');
      if (stage) stage.querySelector('[data-stage-title]').textContent = title.value.trim() || 'New or untitled stage';
    });
    // Friendly common choices progressively enhance the existing exact
    // one-value-per-line input. No customer state is stored in the browser.
    for (const filter of document.querySelectorAll('[data-list-filter]')) {
      const picker = filter.querySelector('[data-list-picker]');
      const select = filter.querySelector('[data-list-choice]');
      const editor = filter.querySelector('[data-list-editor]');
      const values = filter.querySelector('[data-list-values]');
      const empty = filter.querySelector('[data-list-empty]');
      const options = [...select.options];
      const custom = options.findIndex(option => option.dataset.listMode === 'custom');
      const sync = () => {
        const match = options.findIndex(option => !option.dataset.listMode && option.value === values.value);
        select.selectedIndex = empty.checked ? custom : values.value === '' ? 0 : match < 0 ? custom : match;
        editor.hidden = select.selectedIndex !== custom;
      };
      picker.hidden = false;
      sync();
      select.addEventListener('change', () => {
        if (select.selectedIndex === custom) {
          editor.hidden = false;
          values.focus();
        } else {
          values.value = select.value;
          empty.checked = false;
          editor.hidden = true;
        }
      });
      window.addEventListener('pageshow', sync);
    }
    for (const form of document.querySelectorAll('[data-campaign-library]')) {
      const mode = form.querySelector('[data-campaign-mode]');
      const archive = form.querySelector('[data-campaign-archive]');
      const draft = form.querySelector('[data-campaign-draft]');
      const sync = () => {
        const drafts = mode.value === '"drafts"';
        archive.hidden = drafts;
        archive.querySelector('select').disabled = drafts;
        draft.hidden = !drafts;
        draft.querySelector('select').disabled = !drafts;
      };
      mode.addEventListener('change', sync);
      window.addEventListener('pageshow', sync);
      sync();
    }
    for (const form of document.querySelectorAll('[data-report-form]')) {
      const state = document.querySelector('[data-report-state]');
      const message = form.querySelector('[data-report-change]');
      const start = form.elements.namedItem('ws[start]'), end = form.elements.namedItem('ws[end_exclusive]');
      const horizon = form.elements.namedItem('days') || form.elements.namedItem('ws[days]');
      const original = () => JSON.stringify([...new FormData(form)]);
      let baseline = original();
      const sync = () => {
        const dirty = original() !== baseline;
        if (state) state.hidden = !dirty;
        message.hidden = !dirty;
      };
      for (const group of form.querySelectorAll('[data-report-presets]')) group.hidden = false;
      form.addEventListener('click', event => {
        const button = event.target.closest('[data-report-start], [data-report-horizon]');
        if (button && start && end && button.dataset.reportStart) {
          start.value = button.dataset.reportStart;
          end.value = button.dataset.reportEnd;
          // An explicit date preset starts a new observation, not a
          // continuation of the previously pinned result.
          for (const name of ['ws[offset]', 'ws[expected_result_sha256]']) {
            const field = form.elements.namedItem(name);
            if (field) field.value = '';
          }
        } else if (button && horizon && button.dataset.reportHorizon) {
          horizon.value = button.dataset.reportHorizon;
        }
        queueMicrotask(sync);
      });
      form.addEventListener('input', () => queueMicrotask(sync));
      form.addEventListener('change', () => queueMicrotask(sync));
      form.addEventListener('submit', () => {
        if (state) state.hidden = false;
      });
      // A restored page can retain unsent browser form values. Compare
      // them to this response, rather than silently adopting a new baseline.
      window.addEventListener('pageshow', sync);
    }
    for (const form of document.querySelectorAll('[data-pending-form]')) {
      const status = form.querySelector('[data-pending-status]');
      form.addEventListener('submit', () => {
        form.setAttribute('aria-busy', 'true');
        status.hidden = false;
      });
      window.addEventListener('pageshow', () => {
        form.removeAttribute('aria-busy');
        status.hidden = true;
      });
    }
    for (const response of document.querySelectorAll('[data-copy-response]')) {
      const button = response.querySelector('[data-copy-json]');
      const output = response.querySelector('section > details:last-child > pre');
      const status = response.querySelector('[data-copy-status]');
      if (!button || !output || !status || !navigator.clipboard?.writeText) continue;
      button.hidden = false;
      button.addEventListener('click', async () => {
        try {
          await navigator.clipboard.writeText(output.textContent);
          status.textContent = 'Response copied.';
        } catch (_) {
          status.textContent = 'Copy unavailable. Select the JSON and copy manually.';
        }
      });
    }
    const toggle = document.querySelector('[data-nav-toggle]');
    const nav = document.getElementById('owner-navigation');
    const overlay = document.querySelector('[data-nav-overlay]');
    const main = document.getElementById('main-content');
    if (!toggle || !nav) return;
    root.classList.add('js-shell');
    toggle.hidden = false;
    const narrow = matchMedia('(max-width: 920px)');
    const show = expanded => {
      root.classList.toggle('nav-collapsed', !narrow.matches && !expanded);
      root.classList.toggle('nav-open', narrow.matches && expanded);
      toggle.setAttribute('aria-expanded', String(expanded));
      nav.hidden = narrow.matches && !expanded;
      overlay.hidden = !narrow.matches || !expanded;
      main.inert = narrow.matches && expanded;
    };
    const restore = () => {
      if (narrow.matches && nav.contains(document.activeElement)) toggle.focus();
      show(narrow.matches ? false : read('freedom-crm-nav') !== 'collapsed');
    };
    const dismiss = () => { show(false); toggle.focus(); };
    restore();
    toggle.addEventListener('click', () => {
      const expand = toggle.getAttribute('aria-expanded') !== 'true';
      show(expand);
      if (!narrow.matches) write('freedom-crm-nav', expand ? 'expanded' : 'collapsed');
    });
    overlay.addEventListener('click', dismiss);
    document.addEventListener('keydown', event => {
      if (event.key !== 'Escape') return;
      if (narrow.matches && !nav.hidden) dismiss();
    });
    narrow.addEventListener('change', restore);
  });
})();
