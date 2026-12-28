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
        if (items.lastElementChild?.matches('.stage-editor'))
          items.lastElementChild.dispatchEvent(new CustomEvent('trialstage',{bubbles:true,detail:add.trialReminder}));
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
    // The actual Native JSON remains the submitted control. The picker only
    // edits a destination when the operator selects it explicitly.
    function enhanceTrials(editor) {
      const catalog = key => editor.querySelector('template[data-trial-catalog="'+key+'"]')?.content.firstElementChild.cloneNode(true);
      const field = (node, key) => node.querySelector('input[name$="['+key+']"]');
      for (const [key, target] of [['trial_groups','group_id'],['trial_plans','plan_id']]) {
        const label = catalog(key), input = field(editor, target);
        if (!label || !input) continue;
        const select = label.querySelector('select');
        input.closest('label').before(label);
        select.value = input.value;
        select.addEventListener('change', () => {
          if (!select.value) return;
          input.value = select.value;
          if (target === 'plan_id') field(editor,'server_id').value = select.selectedOptions[0].dataset.server;
        });
        input.addEventListener('input', () => { select.value = input.value; });
      }
      // Keep the Native integer as the only submitted value. Switching display
      // units cannot round or rewrite it, including on untouched edit forms.
      for (const [key, units] of [['volume_bytes',{MiB:1048576,GiB:1073741824}],['duration_seconds',{hours:3600,days:86400}]]) {
        const input=field(editor,key);
        if (!input) continue;
        const unitLabel=document.createElement('label'), unit=document.createElement('select');
        unitLabel.className='field';unitLabel.textContent=key==='volume_bytes'?'Volume unit':'Duration unit';
        const raw=key==='volume_bytes'?'bytes':'seconds';
        for (const name of [raw,...Object.keys(units)]) unit.add(new Option(name,name));
        unitLabel.append(unit);
        const row=input.closest('label'), label=row.querySelector('span');
        const output=document.createElement('small');output.className='help';row.append(output);
        const value=document.createElement('input');value.type='number';value.step='any';
        input.after(value);row.after(unitLabel);
        const show=()=>{
          const scale=units[unit.value];
          value.hidden=!scale;value.disabled=!scale;value.required=!!scale;
          input.type=scale?'hidden':'number';
          label.textContent=(key==='volume_bytes'?'Volume':'Duration')+' ('+unit.value+') *';
          if (scale) value.value=input.value?String(Number(input.value)/scale):'';
          output.textContent=scale&&input.value?input.value+' '+raw:'';
          value.setCustomValidity('');
        };
        value.addEventListener('input',()=>{
          const result=Number(value.value)*units[unit.value];
          const ok=Number.isSafeInteger(result)&&result>0;
          value.setCustomValidity(ok||!value.value?'':'Enter an amount that converts to whole '+raw+', or use '+raw+' directly.');
          input.value=ok?String(result):'';
          output.textContent=ok?input.value+' '+raw:'';
        });
        unit.addEventListener('change',show);show();
      }
      if (!catalog('trial_offers')) return;
      const benefit = editor.querySelector('[data-trial-benefit] textarea');
      const buttonText = '🎁 دریافت تست رایگان';
      const read = input => JSON.parse(input.value || 'null', (key,value) => {
        if (typeof value === 'number' && !Number.isSafeInteger(value)) throw new Error('Use exact JSON for non-integer or large numeric values.');
        return value;
      });
      const target = select => {
        const option = select.selectedOptions[0];
        if (!option?.value) return null;
        const id = Number(option.value), round = Number(option.dataset.round);
        if (!Number.isSafeInteger(id) || !Number.isSafeInteger(round)) throw new Error('Use exact JSON for this ID.');
        return {offer_id:id,round};
      };
      const cta = (value, text=buttonText) => value.offer_id ?
        {kind:'trial',text,offer_id:value.offer_id,offer_round:value.round} : {kind:'trial',text};
      const description = (id, round) => !id ? 'Public trial' : 'Offer #'+id+' · '+(round ? 'round '+round : 'historical unpinned destination');
      // A freshly authored reminder has no persisted baseline for the adapter
      // to compare. Retarget only generated exclusions tied to this exact pin.
      const followDestination=(stage, previous, next)=>{
        if (!stage || !previous.offer_id || !previous.offer_round || !next.offer_id) return;
        const conditions=stage.querySelector('[data-schema-path$="[conditions]"]');
        if (!conditions) return;
        function updateNode(node) {
          if (node?.kind==='trial_claimed' && node.follow_button===true &&
              node.offer_id===previous.offer_id && node.round===previous.offer_round) {
            node.offer_id=next.offer_id;
            node.round=next.round;
            return true;
          }
          let changed=false;
          if (Array.isArray(node?.conditions)) for (const child of node.conditions)
            if (updateNode(child)) changed=true;
          return changed;
        }
        const edits=[];
        for (const json of conditions.querySelectorAll('[data-union-branch] > label > textarea')) {
          if (json.matches(':disabled') || !json.value.includes('follow_button')) continue;
          const node=read(json);
          if (updateNode(node)) edits.push([json,JSON.stringify(node)]);
        }
        for (const [json, text] of edits) json.value=text;
      };
      function picker(input, isBenefit) {
        const box = document.createElement('fieldset');
        box.className='draft-group wide';
        const legend=document.createElement('legend'), label=catalog('trial_offers'), select=label.querySelector('select');
        select.dataset.trialDestination=isBenefit?'benefit':'button';
        legend.textContent=isBenefit?'Trial benefit':'Trial button';
        const status=document.createElement('p');
        status.className='help';
        status.setAttribute('role','status');
        box.append(legend,label,status);
        const update = () => {
          box.querySelectorAll('button').forEach(button=>button.remove());
          const run = (title, fn) => {
            const button=document.createElement('button');
            button.type='button';button.className='secondary';button.textContent=title;
            button.addEventListener('click', () => {
              try {
                const value=target(select);
                if (!value && !isBenefit) throw new Error('Choose a destination first.');
                fn(value);
                input.dispatchEvent(new Event('input',{bubbles:true}));
              } catch (error) { status.textContent=error.message; }
            });
            box.append(button);
          };
          try {
            const data=read(input);
            if (isBenefit) {
              status.textContent=(data?description(data.offer_id,data.round):'No trial benefit')+'. New stages inherit the selected destination. Existing buttons stay unchanged.';
              const current=Array.from(select.options).find(o=>o.value===String(data?.offer_id)&&o.dataset.round===String(data?.round));
              select.value=current?.value||'';
              if (data&&!current) status.textContent+=' Reselect a current destination before activation.';
              return;
            }
            const rows=data??[];
            const named=[];
            if (!Array.isArray(rows)||rows.some(row=>!Array.isArray(row))) throw new Error('Edit the exact button rows below.');
            rows.forEach((row,i)=>row.forEach((b,j)=>{
              if (b?.kind!=='trial') return;
              named.push(description(b.offer_id,b.offer_round));
              run('Replace button '+(i+1)+' · '+(j+1), value=>{
                followDestination(input.closest('.stage-editor'),b,value);
                const next={...b};delete next.offer_id;delete next.offer_round;
                row[j]={...next,...cta(value,b.text)};
                input.value=JSON.stringify(rows);
              });
            }));
            status.textContent=named.length?named.join(' / '):'No trial button. Adding a custom layout replaces the implicit default.';
            run('Add trial button',value=>{input.value=JSON.stringify([...rows,[cta(value)]]);});
          } catch (_) {status.textContent='Use exact JSON to repair this definition.';}
        };
        if (isBenefit) {
          select.options[0].textContent='No trial benefit';
          select.addEventListener('change',()=>{
            try {input.value=select.value?JSON.stringify(target(select)):'';input.dispatchEvent(new Event('input',{bubbles:true}));}
            catch (error) {status.textContent=error.message;}
          });
        }
        input.addEventListener('input',update);
        const advanced=input.closest('details.field-group');
        if (advanced?.querySelector(':scope > summary')?.textContent.startsWith('Buttons')) advanced.before(box);
        else input.closest('label,details').before(box);
        update();
      }
      if (benefit) picker(benefit,true);
      const activeBenefit=()=>benefit && !benefit.matches(':disabled') ? read(benefit) : null;
      const enhanceStage = (stage, fresh=false, reminder=null) => {
        const input=stage.querySelector('textarea[name$="[buttons]"]');
        if (!input) return;
        if (fresh) {
          try {
            const value=reminder?.target||activeBenefit();
            if (value) input.value=JSON.stringify([[cta(value)]]);
          } catch (_) { /* The exact benefit remains editable. */ }
        }
        picker(input,false);
        if (reminder) {
          const section=stage.querySelector('[data-schema-path$="[conditions]"]');
          const select=section.querySelector('[data-union-select]');
          select.selectedIndex=select.options.length-1;
          select.dispatchEvent(new Event('change',{bubbles:true}));
          const json=section.querySelector('[data-union-branch]:not([disabled]) > label > textarea');
          json.value=JSON.stringify({kind:'all',conditions:[{kind:'stage_ack',stage:reminder.key},
            {kind:'trial_claimed',offer_id:reminder.target.offer_id,round:reminder.target.round,negated:true,follow_button:true}]});
          stage.querySelector('select[name$="[purpose]"]').value='"marketing"';
          const note=document.createElement('p');note.className='notice';
          note.textContent='Reminder requires acknowledged delivery of the earlier stage and excludes claims for this round. Set a later time and enter the reminder text.';
          stage.querySelector('summary').after(note);
        }
        const stageKey=stage.querySelector('[data-stage-key]');
        if (!stageKey) return;
        const actions=document.createElement('div');actions.className='actions';
        stageKey.closest('details').before(actions);
        const refresh=()=>{
          actions.replaceChildren();
          if (!stage.isConnected) return;
          try {
            const pinned=new Map();
            for (const b of (read(input)||[]).flat()) {
              if (b.kind==='trial'&&b.offer_id&&b.offer_round) pinned.set(b.offer_id+':'+b.offer_round,b);
            }
            const configured=activeBenefit();
            if (configured && !(read(input)||[]).flat().some(b=>b?.kind==='trial'&&
                (b.offer_id??0)===configured.offer_id&&(b.offer_round??0)===configured.round)) {
              const warning=document.createElement('p');
              warning.className='notice';warning.setAttribute('role','status');
              warning.textContent='This stage has no button matching the trial benefit. Review the delivered destination separately.';
              actions.append(warning);
            }
            for (const b of pinned.values()) {
              const add=stage.closest('[data-repeat]').querySelector(':scope > [data-repeat-add]');
              if (!add) continue;
              const button=document.createElement('button');button.className='secondary';button.type='button';
              button.textContent='Add reminder · '+description(b.offer_id,b.offer_round);
              button.addEventListener('click',()=>{
                add.trialReminder={target:{offer_id:b.offer_id,round:b.offer_round},key:stageKey.value};
                add.click();delete add.trialReminder;
              });
              actions.append(button);
            }
          } catch (_) { /* Invalid JSON has no inferred destination. */ }
        };
        input.addEventListener('input',refresh);
        stage.addEventListener('trialrefresh',refresh);
        refresh();
      };
      const refreshStages=()=>editor.querySelectorAll('.stage-editor').forEach(stage=>stage.dispatchEvent(new Event('trialrefresh')));
      benefit?.addEventListener('input',refreshStages);
      editor.addEventListener('change',event=>{if (event.target.matches('[data-union-select]')) refreshStages();});
      for (const stage of editor.querySelectorAll('.stage-editor')) enhanceStage(stage);
      for (const input of editor.querySelectorAll('textarea[name$="[buttons]"]')) if (!input.closest('.stage-editor')) picker(input,false);
      editor.addEventListener('trialstage', event=>enhanceStage(event.target,true,event.detail));
    }
    document.querySelectorAll('.draft-editor').forEach(enhanceTrials);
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
        archive.hidden = drafts || mode.value === '"trial"';
        archive.querySelector('select').disabled = archive.hidden;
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
