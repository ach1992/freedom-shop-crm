const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const [modulePath,base,id,cohortFacts] = process.argv.slice(2);
const { chromium } = require(modulePath);
// Independently calculate maturity and repeats at the *applied* source
// cutoff, from fixture rows rather than the returned cohort aggregates.
function expectedFirstBuy(facts,cutoff,days) {
  const result=new Map(), seconds=days*86400, eligible=[];
  for(const account of facts){
    const reg=/^[1-9][0-9]*$/.test(account.registered)?Number(account.registered):0;
    if(account.staff||reg===0||reg>cutoff||account.unknown.some(t=>t<=cutoff))continue;
    const events=account.events.slice().sort((a,b)=>a[0]-b[0]);
    if(events.some(e=>e[0]<=0||e[0]>cutoff))continue;
    const first=events.find(e=>e[1]==='buy');
    if(!first||first[0]<reg||events[0][0]<first[0])continue;
    const month=new Date(first[0]*1000).toISOString().slice(0,7);
    const c=result.get(month)||{buyers:0,mature:0,repeats:0,net:0};
    ++c.buyers;
    if(cutoff-first[0]>=seconds){
      ++c.mature;
      if(events.some(e=>['buy','renew','auto'].includes(e[1])&&e[0]>first[0]&&e[0]-first[0]<seconds))++c.repeats;
      c.net+=events.filter(e=>e[0]>=first[0]&&e[0]-first[0]<seconds).reduce((sum,e)=>sum+e[2],0);
      eligible.push(account.id);
    }
    result.set(month,c);
  }
  return {months:Object.fromEntries([...result].sort()),eligible};
}
(async () => {
  const browser = await chromium.launch({headless:true});
  try {
    const context = await browser.newContext({ignoreHTTPSErrors:true,viewport:{width:1280,height:900}});
    const page = await context.newPage();
    page.setDefaultTimeout(15000);
    const errors=[];
    page.on('pageerror', e => errors.push(e.message));
    const detail = base+'?view=operation&instance=fixture&operation_id='+id;
    await page.goto(detail);
    await page.getByLabel('Username').fill('fixture-owner');
    await page.getByLabel('Password').fill('synthetic-owner-password');
    await page.getByRole('button',{name:'Sign in'}).click();
    await page.waitForURL(detail);
    await page.getByRole('heading',{name:'Requested change'}).waitFor();
    assert.equal(await page.getByRole('textbox',{name:'Reference',exact:true}).inputValue(),id);
    const checkLayout = async (label,width) => {
      await page.setViewportSize({width,height:900});
      const evidence=await page.evaluate(() => {
        const root=document.documentElement;
        const ids=[...document.querySelectorAll('[id]')].map(x=>x.id);
        const fields=[...document.querySelectorAll('input:not([type=hidden]),select,textarea')];
        return {width:root.clientWidth,scroll:root.scrollWidth,duplicateIds:ids.filter((x,i)=>ids.indexOf(x)!==i),
          unlabelled:fields.filter(e=>!e.labels?.length&&!e.getAttribute('aria-label')).map(e=>e.name),
          overflow:[...document.querySelectorAll('main,main *')].filter(e=>e.getBoundingClientRect().right>root.clientWidth+1&&!e.closest('.table-wrap,.analytics-line-scroll')).slice(0,8).map(e=>({tag:e.tagName,cls:e.className,right:e.getBoundingClientRect().right}))};
      });
      assert.equal(evidence.scroll,evidence.width,JSON.stringify({label,...evidence}));
      assert.deepEqual(evidence.duplicateIds,[]);
      assert.deepEqual(evidence.unlabelled,[]);
      console.log('BROWSER_LAYOUT '+JSON.stringify({label,...evidence}));
      const dir=process.env.CRM_BROWSER_EVIDENCE_DIR;
      if(dir) {
        fs.mkdirSync(dir,{recursive:true,mode:0o700});
        await page.screenshot({path:path.join(dir,label+'.jpg'),type:'jpeg',quality:65});
      }
      return evidence;
    };
    await checkLayout('operation-desktop',1280);
    await checkLayout('operation-mobile',390);
    await checkLayout('operation-narrow',320);
    await page.setViewportSize({width:1280,height:900});
    await page.getByRole('button',{name:'Execute reviewed operation'}).click();
    await page.getByText('CRM committed',{exact:true}).first().waitFor();
    await page.goto(detail);
    assert.equal(await page.getByRole('button',{name:'Execute reviewed operation'}).count(),0);
    await page.getByRole('heading',{name:'Attempt history'}).waitFor();
    await page.getByRole('link',{name:'Operations Inbox',exact:true}).click();
    await page.getByLabel('Search by title or reference').fill(id);
    await page.getByLabel('Status',{exact:true}).selectOption('crm_committed');
    await page.getByRole('button',{name:'Filter'}).click();
    await page.getByRole('table').waitFor();
    assert.equal(await page.locator('tbody tr').count(),1);
    await checkLayout('inbox-desktop',1280);
    await checkLayout('inbox-mobile',390);
    await page.getByRole('link',{name:'Open',exact:true}).click();
    await page.getByRole('link',{name:'Back to records'}).click();
    assert.equal(await page.getByLabel('Search by title or reference').inputValue(),id);
    assert.equal(await page.getByLabel('Status',{exact:true}).inputValue(),'crm_committed');
    await page.getByRole('link',{name:'Open history',exact:true}).click();
    await page.getByLabel('Search by title or reference').fill(id);
    await page.getByRole('button',{name:'Filter',exact:true}).click();
    await page.getByRole('link',{name:'Open',exact:true}).click();
    // The primary navigation is intentionally closed after mobile navigation.
    await page.getByRole('button',{name:'Toggle sidebar',exact:true}).click();
    assert.equal(await page.getByRole('navigation',{name:'Primary'}).getByRole('link',{name:'History',exact:true}).getAttribute('aria-current'),'page');
    await page.keyboard.press('Escape');
    await page.getByRole('link',{name:'Back to history',exact:true}).click();
    assert.equal(await page.getByLabel('Search by title or reference').inputValue(),id);

    const navLink = async name => {
      const link=page.getByRole('navigation',{name:'Primary'}).getByRole('link',{name,exact:true});
      if (!await link.isVisible()) await page.getByRole('button',{name:'Toggle sidebar',exact:true}).click();
      await link.click();
    };
    await navLink('Capability Catalog');
    await page.getByRole('link',{name:'operations',exact:true}).click();
    await page.locator('select[name=subaction]').selectOption('plan_prepare');
    await page.getByRole('button',{name:'Open form'}).click();
    await page.getByRole('heading',{name:'Guided request'}).waitFor();
    await checkLayout('catalog-desktop',1280);
    await checkLayout('catalog-mobile',390);
    await navLink('API Console');
    await checkLayout('console-desktop',1280);
    await checkLayout('console-mobile',390);
    const consoleForm=page.locator('form').filter({has:page.getByRole('button',{name:'Run request',exact:true})});
    await consoleForm.locator('select[name=command]').selectOption('capabilities');
    await consoleForm.getByRole('button',{name:'Run request',exact:true}).click();
    const consoleResponse=page.locator('#console-response');
    const responseJson=consoleResponse.locator('section > details:last-child > pre');
    await responseJson.waitFor();
    assert.ok(JSON.parse(await responseJson.textContent()).ok);
    await page.getByRole('link',{name:'View response',exact:true}).click();
    assert.equal(new URL(page.url()).hash,'#console-response');
    assert.ok(await consoleResponse.evaluate(el=>el.querySelector('[data-copy-json]').compareDocumentPosition(el.querySelector('pre')) & Node.DOCUMENT_POSITION_FOLLOWING));
    await context.grantPermissions(['clipboard-read','clipboard-write']);
    await consoleResponse.getByRole('button',{name:'Copy JSON',exact:true}).click();
    await consoleResponse.getByText('Response copied.',{exact:true}).waitFor();
    assert.equal(await page.evaluate(()=>navigator.clipboard.readText()),await responseJson.textContent());
    await page.evaluate(()=>Object.defineProperty(navigator.clipboard,'writeText',{value:()=>Promise.reject(new Error('fixture denial')),configurable:true}));
    await consoleResponse.getByRole('button',{name:'Copy JSON',exact:true}).click();
    await consoleResponse.getByText('Copy unavailable. Select the JSON and copy manually.',{exact:true}).waitFor();
    await checkLayout('console-result-narrow',320);
    await consoleResponse.getByRole('link',{name:'Clear response',exact:true}).click();
    await consoleResponse.getByText('No request result in this view.',{exact:true}).waitFor();
    await page.setViewportSize({width:390,height:900});
    await navLink('Settings');
    await page.getByRole('heading',{name:'Owner account',exact:true}).waitFor();
    await page.getByRole('region',{name:'Authorized instances'}).waitFor();
    assert.deepEqual((await checkLayout('settings-account-mobile',390)).overflow,[]);
    assert.deepEqual((await checkLayout('settings-account-desktop',1280)).overflow,[]);
    const settingsTab = name => page.getByRole('navigation',{name:'Settings sections'}).getByRole('link',{name,exact:true}).click();
    await settingsTab('Appearance');
    await page.getByRole('radio',{name:'Dark',exact:true}).check();
    assert.equal(await page.locator('html').getAttribute('data-theme'),'dark');
    await page.reload();
    assert.equal(await page.getByRole('radio',{name:'Dark',exact:true}).isChecked(),true);
    assert.deepEqual((await checkLayout('settings-appearance-dark',1280)).overflow,[]);
    await page.getByRole('button',{name:'Switch to light appearance'}).click();
    assert.equal(await page.getByRole('radio',{name:'Light',exact:true}).isChecked(),true);
    await page.getByRole('radio',{name:'System',exact:true}).check();
    assert.equal(await page.locator('html').getAttribute('data-theme'),null);
    assert.deepEqual((await checkLayout('settings-appearance-narrow',320)).overflow,[]);
    await settingsTab('Updates');
    await page.getByRole('heading',{name:'Updates',exact:true}).waitFor();
    await page.getByRole('button',{name:'Check for updates',exact:true}).waitFor();
    await page.getByText('No verified installed identity.',{exact:false}).first().waitFor();
    assert.deepEqual((await checkLayout('settings-updates-unadopted-mobile',390)).overflow,[]);
    await page.goto(base+'?view=settings');
    await page.getByRole('heading',{name:'Updates',exact:true}).waitFor();
    assert.equal(await page.getByRole('link',{name:'Updates',exact:true}).getAttribute('aria-current'),'page');
    await page.setViewportSize({width:1280,height:900});
    // A viewport change dispatches the media-query event asynchronously.
    // Wait for the real desktop navigation state before invoking navLink;
    // otherwise a visibility read can race restore() and toggle it closed.
    await page.getByRole('navigation',{name:'Primary'}).waitFor({state:'visible'});
    await page.waitForFunction(() => document.querySelector('[data-nav-toggle]').getAttribute('aria-expanded')==='true');
    await navLink('Overview');
    await page.getByRole('heading',{name:'Overview',exact:true}).waitFor();
    await page.getByRole('heading',{name:'Retained service net by route',exact:true}).waitFor();
    assert.equal(await page.locator('.overview-kpi').count(),4);
    assert.equal(await page.locator('.result-panel').count(),0);
    assert.ok(await page.locator('.overview-number').first().innerText()!=='Not available');
    await checkLayout('workspace-overview-desktop',1440);
    const toggle=page.getByRole('button',{name:'Toggle sidebar'});
    await toggle.click();
    assert.equal(await toggle.getAttribute('aria-expanded'),'false');
    await page.reload();
    assert.equal(await toggle.getAttribute('aria-expanded'),'false');
    await toggle.click();
    const chooseTheme=async value=>{
      assert.equal(await page.locator('[data-theme-select], .theme-options').count(),0);
      if (value === 'system') {
        const before=page.url();
        await page.goto(base+'?view=settings&section=appearance');
        await page.getByRole('radio',{name:'System',exact:true}).check();
        await page.goto(before);
      } else {
        const active=await page.locator('html').evaluate(el=>el.dataset.theme||(matchMedia('(prefers-color-scheme: dark)').matches?'dark':'light'));
        if (active!==value) await page.getByRole('button',{name:'Switch to '+value+' appearance'}).click();
      }
    };
    await page.getByRole('button',{name:'Switch to dark appearance'}).focus();
    await page.keyboard.press('Enter');
    assert.equal(await page.locator('html').getAttribute('data-theme'),'dark');
    await page.reload();
    assert.equal(await page.locator('html').getAttribute('data-theme'),'dark');
    await checkLayout('workspace-overview-dark',1440);
    await page.getByRole('button',{name:'Switch to light appearance'}).click();
    assert.equal(await page.locator('html').getAttribute('data-theme'),'light');
    await checkLayout('workspace-overview-mobile',390);
    await toggle.click();
    assert.equal(await toggle.getAttribute('aria-expanded'),'true');
    assert.equal(await page.locator('main').evaluate(el=>el.inert),true);
    await page.keyboard.press('Escape');
    assert.equal(await toggle.getAttribute('aria-expanded'),'false');
    assert.equal(await page.locator('main').evaluate(el=>el.inert),false);
    assert.equal(await toggle.evaluate(el=>el===document.activeElement),true);
    await chooseTheme('system');
    assert.equal(await page.locator('html').getAttribute('data-theme'),null);
    await page.emulateMedia({colorScheme:'dark'});
    await page.getByRole('button',{name:'Switch to light appearance'}).waitFor();
    await checkLayout('workspace-overview-system-dark',390);
    await page.emulateMedia({colorScheme:'light'});
    await page.getByRole('button',{name:'Switch to dark appearance'}).waitFor();
    await checkLayout('workspace-overview-narrow',320);
    await page.setViewportSize({width:1440,height:900});
    await page.getByLabel('Instance scope',{exact:true}).selectOption('fixture');
    await page.getByRole('button',{name:'Apply scope'}).click();
    await page.waitForURL(/instance=fixture/);
    assert.equal(await page.getByLabel('Instance scope',{exact:true}).inputValue(),'fixture');
    const overviewTab=async name=>page.locator('.workspace-tabs').getByRole('link',{name,exact:true}).click();
    for (const [name,heading,label] of [
      ['Instance status','Instance snapshot status','status'],
      ['Audience counts','Native audience counts','audience'],
      ['Review status','Review publication status','review'],
      ['Refresh snapshots','Current retained status','refresh'],
      ['Run review','Current retained status','run-review']
    ]) {
      await overviewTab(name);
      await page.getByRole('heading',{name:heading,exact:true}).waitFor();
      await checkLayout('overview-'+label+'-desktop',1440);
      await checkLayout('overview-'+label+'-mobile',390);
      const health=await page.locator('.overview-health-table').evaluateAll(regions=>regions.map(region=>({
        localScroll:region.scrollWidth>region.clientWidth,
        states:[...region.querySelectorAll('.state-pill')].map(state=>({
          singleLine:getComputedStyle(state).whiteSpace==='nowrap',
          fits:state.scrollWidth<=state.clientWidth+1
        }))
      })));
      assert.ok(health.length>0 && health.every(row=>row.localScroll && row.states.every(state=>state.singleLine && state.fits)),JSON.stringify(health));
      await page.setViewportSize({width:1440,height:900});
    }
    await chooseTheme('light');
    await navLink('Customers');
    await page.locator('input[name="ws[limit]"]').fill('1');
    await page.getByRole('button',{name:'Apply filters',exact:true}).click();
    await page.locator('.customer-results tbody tr').first().waitFor();
    const customer=page.locator('.result-instance tbody tr').first().getByRole('link');
    const firstId=await customer.textContent();
    await checkLayout('workspace-customers-desktop',1280);
    await page.getByRole('button',{name:'Next page · fixture',exact:true}).click();
    await page.locator('.customer-results tbody tr').first().waitFor();
    assert.notEqual(await page.locator('.result-instance tbody tr').first().getByRole('link').textContent(),firstId);
    const selectedId=await page.locator('.result-instance tbody tr').first().getByRole('link').textContent();
    await page.locator('.result-instance tbody tr').first().getByRole('link').click();
    await page.getByRole('heading',{name:'Customer #'+selectedId,exact:true}).waitFor();
    await checkLayout('workspace-customer-profile-mobile',390);
    await navLink('Analytics');
    await checkLayout('workspace-analytics-mobile',390);
    await page.setViewportSize({width:1280,height:900});
    await checkLayout('workspace-analytics-desktop',1280);
    const report=page.locator('.analytics-config form[data-report-form]');
    await report.locator('select[name="instance"]').selectOption('fixture');
    const day=new Date(Date.now()-60*86400000).toISOString().slice(0,10);
    await report.locator('input[name="ws[start]"]').fill(day);
    await page.getByRole('button',{name:'Run report',exact:true}).click();
    await page.locator('.analytics-result .analytics-line').first().waitFor();
    assert.ok(await page.locator('.analytics-result .analytics-table tbody tr').count()>=2);
    assert.equal(await page.locator('#analytics-config').evaluate(e=>e.open),false);
    assert.equal(await page.locator('.analytics-layout.has-results').count(),1);
    await checkLayout('workspace-analytics-report-desktop',1440);
    await checkLayout('workspace-analytics-report-mobile',390);
    await checkLayout('workspace-analytics-report-narrow',320);
    // The chart has its own keyboard-focusable scroll region; do not
    // shrink labels below a readable physical size on a narrow viewport.
    const trend=page.locator('.analytics-line-scroll').first();
    const geometry=await trend.evaluate(e=>{
      const label=e.querySelector('.analytics-axis-label');
      return {width:e.clientWidth,scroll:e.scrollWidth,font:parseFloat(getComputedStyle(label).fontSize)*label.getScreenCTM().a,
        pageWidth:document.documentElement.clientWidth,pageScroll:document.documentElement.scrollWidth};
    });
    assert.ok(geometry.scroll>geometry.width&&geometry.font>=12,JSON.stringify(geometry));
    assert.equal(geometry.pageWidth,geometry.pageScroll);
    await trend.focus();
    await page.keyboard.press('End');
    await trend.evaluate(e=>{e.scrollLeft=e.scrollWidth;});
    assert.ok(await trend.evaluate(e=>e.scrollLeft>0));
    if(process.env.CRM_BROWSER_EVIDENCE_DIR) await page.screenshot({path:path.join(process.env.CRM_BROWSER_EVIDENCE_DIR,'analytics-chart-narrow-end.jpg'),type:'jpeg',quality:65});
    assert.equal(await report.locator('input[name="ws[start]"]').inputValue(),day);
    await page.getByRole('link',{name:'Adjust request',exact:true}).click();
    assert.ok(page.url().endsWith('#analytics-config'));
    assert.equal(await page.locator('.analytics-line-scroll').first().getAttribute('tabindex'),'0');
    await page.setViewportSize({width:1440,height:900});
    await chooseTheme('dark');
    await checkLayout('workspace-analytics-report-dark',1440);
    await chooseTheme('light');
    await report.locator('summary').filter({hasText:'Advanced paging & query echo'}).click();
    await report.locator('input[name="ws[limit]"]').fill('1');
    await page.getByRole('button',{name:'Run report',exact:true}).click();
    await page.getByRole('button',{name:'Next page · fixture',exact:true}).click();
    await page.getByRole('button',{name:'First page · fixture',exact:true}).waitFor();
    assert.equal(await report.locator('input[name="ws[start]"]').inputValue(),day);
    await page.getByRole('link',{name:'Adjust request',exact:true}).click();
    await report.getByRole('button',{name:'30 days',exact:true}).click();
    assert.equal(await page.locator('[data-report-state]').isVisible(),true);
    await report.getByRole('button',{name:'Run report',exact:true}).click();
    const visibleReport=page.locator('.analytics-result .analytics-table:visible').last();
    await visibleReport.waitFor();
    assert.equal(await page.locator('[data-report-state]').isVisible(),false);
    assert.match(await visibleReport.innerText(),/123,456/);
    assert.doesNotMatch(await visibleReport.innerText(),/250,000/);
    await page.getByRole('link',{name:'Adjust request',exact:true}).click();
    await page.locator('.analytics-shape select[name="variant"]').selectOption('1');
    await page.getByRole('button',{name:'Configure',exact:true}).click();
    await report.locator('input[name="ws[start]"]').fill(day);
    await page.getByRole('button',{name:'Run report',exact:true}).click();
    await page.getByText('Exact values · Projected records',{exact:false}).waitFor();
    assert.equal(await page.locator('.analytics-result .analytics-chart').count(),0);
    await checkLayout('workspace-analytics-rows-desktop',1440);
    for(const [tab,heading,label,button] of [
      ['Customer intelligence','Registration cohorts','intelligence','Run report'],
      ['Purchased allowance','Exact allowance by window','allowance','Run report'],
      ['Native catalogue','Stored Native plans','catalogue','View catalogue']
    ]) {
      await page.locator('.workspace-tabs').getByRole('link',{name:tab,exact:true}).click();
      await page.locator('.analytics-config form').filter({has:page.getByRole('button',{name:button,exact:true})}).locator('select[name="instance"]').selectOption('fixture');
      await page.getByRole('button',{name:button,exact:true}).click();
      await page.getByRole('heading',{name:heading,exact:true}).waitFor();
      if(label==='intelligence') {
        const guided=page.locator('[data-report-form]');
        for(const days of [7,30,90]){
          await page.getByRole('link',{name:'Adjust request',exact:true}).click();
          await guided.getByRole('button',{name:days+' days',exact:true}).click();
          await page.locator('[data-report-state]').waitFor({state:'visible'});
          await guided.getByRole('button',{name:'Run report',exact:true}).click();
          await page.getByText('Applied follow-up: '+days+' days',{exact:true}).first().waitFor();
          assert.equal(await page.locator('[data-report-state]').isVisible(),false);
          const cards=page.locator('.analytics-result .overview-kpi').filter({has:page.getByRole('heading',{name:days+'-day observed rate',exact:true})});
          const receipt=JSON.parse(await page.locator('.analytics-results details:has(> summary:text-is("Response JSON")) > pre').textContent());
          assert.equal(receipt.ok,true);
          assert.deepEqual(receipt.cohort_days,[days]);
          assert.deepEqual(Object.keys(receipt.instances),['fixture']);
          const source=receipt.instances.fixture;
          const expected=expectedFirstBuy(JSON.parse(cohortFacts),source.source_cutoff,days);
          const actual={};
          for(const row of source.intelligence.first_buy_cohorts){
            assert.equal(row.windows.length,1);
            const w=row.windows[0];
            assert.equal(w.days,days);
            assert.equal(w.observed_repeat_rate,w.mature_buyers?w.observed_repeat_subscription/w.mature_buyers:null);
            actual[row.month_utc]={buyers:row.observed_first_buy_accounts,mature:w.mature_buyers,repeats:w.observed_repeat_subscription,net:w.retained_positive_service_net_toman};
          }
          console.log('OWNER_COHORT_ORACLE '+JSON.stringify({days,cutoff:source.source_cutoff,expected,actual}));
          assert.deepEqual(actual,expected.months);
          assert.equal(source.intelligence.data_quality.eligible_observed_first_buy_accounts,
            Object.values(expected.months).reduce((n,c)=>n+c.buyers,0));
          const mature=expected.eligible.length,repeats=Object.values(expected.months).reduce((n,c)=>n+c.repeats,0);
          const rate=mature?(Math.round(1000*repeats/mature)/10).toFixed(1)+'%':'Not available';
          assert.equal(await cards.last().locator('.overview-number').innerText(),rate);
          assert.equal(await cards.last().locator('small').innerText(),
            repeats.toLocaleString('en-US')+' of '+mature.toLocaleString('en-US')+' mature eligible accounts');
          if(!mature)assert.match(await cards.last().innerText(),/No mature eligible accounts; not a zero rate/);
        }
      }
      if(label==='allowance') {
        await page.locator('summary').filter({hasText:'Show exact allowance table'}).first().click();
        const region=page.locator('.analytics-result .analytics-table').first();
        assert.equal(await region.getAttribute('tabindex'),'0');
        await region.getByRole('cell',{name:'Purchased volume bytes',exact:true}).first().waitFor();
      }
      await checkLayout('workspace-analytics-'+label+'-desktop',1440);
      await checkLayout('workspace-analytics-'+label+'-mobile',390);
      await page.setViewportSize({width:1440,height:900});
    }
    await navLink('Opportunities');
    await page.getByRole('link',{name:'Decision intelligence',exact:true}).click();
    const decision=page.locator('[data-report-form]');
    assert.ok(await decision.locator('input:not([type=hidden]):visible,select:visible,textarea:visible').count()<12);
    await decision.locator('select[name="instance"]').selectOption('fixture');
    await decision.getByRole('button',{name:'30 days',exact:true}).click();
    await decision.getByRole('button',{name:'View results',exact:true}).click();
    await page.getByRole('heading',{name:'Applied observation scope',exact:true}).waitFor();
    const retention=page.locator('details > summary').filter({hasText:'Retention · '}).first();
    await retention.click();
    assert.ok(await retention.locator('..').getByText(/Estimated next purchase/).isVisible());
    await checkLayout('decision-evidence-desktop',1440);
    await checkLayout('decision-evidence-narrow',320);
    await page.locator('details.workspace-request > summary').click();
    await decision.getByRole('button',{name:'7 days',exact:true}).click();
    await page.locator('[data-report-state]').waitFor({state:'visible'});
    await decision.getByRole('button',{name:'View results',exact:true}).click();
    await page.getByRole('heading',{name:'Applied observation scope',exact:true}).waitFor();
    assert.equal(await page.locator('[data-report-state]').isVisible(),false);
    await page.setViewportSize({width:1440,height:900});
    await navLink('Campaigns');
    await checkLayout('workspace-campaigns-desktop',1280);
    await page.locator('select[name="ws[mode]"]').selectOption('"segment"');
    await page.locator('.campaign-library textarea[name="ws[search][_text]"]').fill('CRM fixture');
    await page.locator('.campaign-library select[name="ws[archived]"]').selectOption('false');
    await page.getByRole('button',{name:'View records',exact:true}).click();
    await page.locator('.campaign-records tbody tr').first().waitFor();
    assert.equal(await page.locator('select[name="ws[mode]"]').count(),1);
    await checkLayout('workspace-campaign-list-desktop',1280);
    await page.getByRole('button',{name:'Inspect',exact:true}).first().click();
    await page.getByRole('heading',{name:'Audience definition',exact:true}).waitFor();
    assert.match(await page.locator('.audience-node').first().innerText(),/All conditions/);
    await checkLayout('workspace-campaign-detail-desktop',1280);
    await checkLayout('workspace-campaign-detail-mobile',390);
    await page.getByRole('button',{name:'← Campaign library',exact:true}).click();
    assert.equal(await page.locator('select[name="ws[mode]"]').inputValue(),'"segment"');
    assert.equal(await page.locator('.campaign-library textarea[name="ws[search][_text]"]').inputValue(),'CRM fixture');
    assert.equal(await page.locator('.campaign-library select[name="ws[archived]"]').inputValue(),'false');
    await checkLayout('workspace-campaign-list-mobile',390);
    await page.setViewportSize({width:1280,height:900});
    await page.getByRole('button',{name:'Inspect',exact:true}).first().click();
    await page.getByRole('heading',{name:'Audience definition',exact:true}).waitFor();
    await page.getByRole('button',{name:'Prepare edit',exact:true}).click();
    await page.getByRole('heading',{name:'Review a working definition',exact:true}).waitFor();
    const editor=page.locator('.prepared-draft');
    assert.equal(await editor.locator('form').first().locator('select[name="instance"]').count(),0);
    assert.equal(await editor.locator('form').first().locator('input[name="instance"]').inputValue(),'fixture');
    assert.equal(await editor.locator('form').first().locator('select[name="ws[operation]"]').count(),0);
    await page.locator('textarea[name="ws[draft][edits][title][_text]"]').fill('Owner fixture staged edit');
    await checkLayout('workspace-native-draft-desktop',1280);
    await checkLayout('workspace-native-draft-mobile',390);
    await page.setViewportSize({width:1280,height:900});
    await page.getByRole('button',{name:'Prepare review',exact:true}).click();
    await page.getByRole('link',{name:'Open operation',exact:true}).waitFor();
    await page.getByRole('link',{name:'Open operation',exact:true}).click();
    await page.getByRole('heading',{name:'Requested change',exact:true}).waitFor();
    await page.getByRole('button',{name:'Execute reviewed operation',exact:true}).waitFor();
    // The prepared edit is not executed; the existing review page is authoritative.
    await navLink('Campaigns');
    await page.getByRole('link',{name:'Commercial quote',exact:true}).click();
    const repeat=page.locator('[data-schema-path="ws[requests]"]');
    await repeat.locator('[data-repeat-add]').click();
    assert.equal(await repeat.locator('[data-repeat-row]').count(),2);
    await repeat.locator('[data-repeat-row]').last().locator('[data-repeat-remove]').click();
    assert.equal(await repeat.locator('[data-repeat-row]').count(),1);
    await page.locator('select[name="ws[requests][items][0][value][variant]"]').selectOption('0');
    await page.locator('input[name="ws[requests][items][0][value][choices][0][customer_id]"]').fill('1001');
    await page.locator('input[name="ws[requests][items][0][value][choices][0][plan_id]"]').fill('7');
    await page.locator('select[name="ws[view]"]').selectOption('"summary"');
    await page.getByRole('button',{name:'View results',exact:true}).click();
    await page.getByRole('heading',{name:'Quote coverage',exact:true}).waitFor();
    assert.equal(await page.locator('.campaign-result .overview-kpi').count(),3);
    await checkLayout('workspace-quote-desktop',1280);
    await page.getByRole('link',{name:'Audience preview',exact:true}).click();
    const groupSelect=page.locator('select[name="ws[definition][variant]"]');
    await groupSelect.selectOption({label:'Combine conditions (ALL / ANY)'});
    const groupVariant=await groupSelect.inputValue();
    const groupPrefix='ws[definition][choices]['+groupVariant+']';
    await page.locator('select[name="'+groupPrefix+'[kind]"]').selectOption('"all"');
    const conditions=page.locator('[data-schema-path="'+groupPrefix+'[conditions]"]');
    await conditions.locator('[data-repeat-add]').click();
    assert.equal(await conditions.locator('[data-repeat-row]').count(),2);
    const firstCondition=groupPrefix+'[conditions][items][0][value]';
    const secondCondition=groupPrefix+'[conditions][items][1][value]';
    await page.locator('select[name="'+firstCondition+'[variant]"]').selectOption({label:'Customer IDs'});
    await page.locator('textarea[name="'+firstCondition+'[choices][1][ids][lines]"]').fill('1001\n1002');
    const rich=page.locator('select[name="'+secondCondition+'[variant]"]');
    await rich.selectOption({label:'Activity'});
    const rp=secondCondition+'[choices]['+await rich.inputValue()+']';
    await page.locator('[data-schema-path="'+rp+'[metrics]"]').getByRole('checkbox',{name:'Buy',exact:true}).check();
    await page.locator('select[name="'+rp+'[measure]"]').selectOption('"count"');
    await page.locator('select[name="'+rp+'[operator]"]').selectOption('"at_least"');
    await page.locator('input[name="'+rp+'[value]"]').fill('0');
    await checkLayout('workspace-audience-builder-desktop',1280);
    await page.locator('select[name="ws[purpose]"]').selectOption('"marketing"');
    await page.getByRole('button',{name:'View results',exact:true}).click();
    await page.getByRole('heading',{name:'Protected overlap and test evidence',exact:true}).waitFor();
    assert.equal(await page.locator('.campaign-result .overview-kpi').count(),3);
    await checkLayout('workspace-audience-mobile',390);
    await page.setViewportSize({width:1280,height:900});
    await page.getByRole('link',{name:'Measurements',exact:true}).click();
    await page.getByRole('button',{name:'View results',exact:true}).click();
    await page.getByRole('region',{name:'Registered measurements'}).waitFor();
    assert.match(await page.getByRole('region',{name:'Registered measurements'}).innerText(),/existing-pilot/);
    await checkLayout('workspace-measurements-desktop',1280);
    const measurement=page.getByRole('region',{name:'Registered measurements'}).getByRole('row').filter({hasText:'existing-pilot'});
    await measurement.getByLabel('Observation days',{exact:true}).fill('1');
    await measurement.getByRole('button',{name:'Outcomes',exact:true}).click();
    await page.getByRole('heading',{name:'Fixed-arm comparison',exact:true}).waitFor();
    const arms=page.getByRole('region',{name:'Fixed-arm endpoint'});
    assert.match(await arms.innerText(),/Treatment/);
    assert.match(await arms.innerText(),/Control/);
    await checkLayout('workspace-outcomes-desktop',1280);
    await chooseTheme('dark');
    await checkLayout('workspace-outcomes-mobile-dark',390);
    await chooseTheme('light');
    await page.getByRole('link',{name:'Journey',exact:true}).click();
    await page.locator('.workspace-request input[name=days]').first().fill('1');
    await page.locator('.workspace-request input[name=campaign]').first().fill('existing-pilot');
    await page.getByRole('button',{name:'View results',exact:true}).click();
    await page.getByRole('region',{name:'Registered campaign occurrences'}).waitFor();
    await checkLayout('workspace-journey-mobile',390);
    await page.setViewportSize({width:1280,height:900});
    await page.getByRole('link',{name:'Experiment review',exact:true}).click();
    await page.locator('.workspace-request input[name=days]').first().fill('1');
    await page.locator('.workspace-request input[name=campaign]').first().fill('existing-pilot');
    await page.getByRole('button',{name:'View results',exact:true}).click();
    await page.getByRole('heading',{name:'Longer-horizon retained value',exact:true}).waitFor();
    assert.deepEqual((await checkLayout('workspace-experiment-desktop',1280)).overflow,[]);
    const exactMeasurement=page.locator('summary').filter({hasText:'Additional exact measurement evidence'});
    await exactMeasurement.click();
    await exactMeasurement.scrollIntoViewIfNeeded();
    assert.deepEqual((await checkLayout('workspace-experiment-exact-desktop',1280)).overflow,[]);
    assert.deepEqual((await checkLayout('workspace-experiment-exact-narrow',320)).overflow,[]);
    await navLink('Opportunities');
    await checkLayout('workspace-opportunities-mobile',390);
    await navLink('Settings');
    await checkLayout('settings-mobile',390);
    await page.keyboard.press('Tab');
    const first=await page.evaluate(()=>document.activeElement?.textContent?.trim());
    assert.equal(first,'Skip to content');
    await page.keyboard.press('Enter');
    assert.equal(await page.evaluate(()=>document.activeElement?.id),'main-content');
    assert.deepEqual(errors,[]);
    await page.getByRole('button',{name:'Sign out'}).click();
    await page.getByRole('button',{name:'Sign in'}).waitFor();
  } finally {await browser.close();}
})().catch(error=>{console.error(error);process.exitCode=1});
