const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const [modulePath,base,mode]=process.argv.slice(2);
const {chromium}=require(modulePath);
(async()=>{
  const browser=await chromium.launch({headless:true});
  try{
    const context=await browser.newContext({ignoreHTTPSErrors:true,colorScheme:'light',viewport:{width:1440,height:900}});
    const page=await context.newPage();
    page.setDefaultTimeout(15000);
    const errors=[];page.on('pageerror',e=>errors.push(e.message));
    const explorer=base+'?view=customers&command=customers';
    const exactProfile=base+'?view=customers&command=customer&instance=fixture&customer_id=1001&section=profile';
    await page.goto(explorer);
    await page.getByLabel('Username').fill('fixture-owner');
    await page.getByLabel('Password').fill('synthetic-owner-password');
    await page.getByRole('button',{name:'Sign in'}).click();
    await page.waitForURL(explorer);
    // Select actual response JSON by its direct summary, not a generic row.
    const read=async()=>JSON.parse(await page.locator('details').filter({has:page.locator('summary').filter({hasText:/^Response JSON$/})}).locator('pre').first().textContent());
    const check=async(label,width)=>{
      await page.setViewportSize({width,height:900});
      const layout=await page.evaluate(()=>{
        const root=document.documentElement;
        const ids=[...document.querySelectorAll('[id]')].map(x=>x.id);
        const controls=[...document.querySelectorAll('input:not([type=hidden]),select,textarea')];
        return {width:root.clientWidth,scroll:root.scrollWidth,duplicates:ids.filter((x,i)=>ids.indexOf(x)!==i),
          unlabelled:controls.filter(x=>!x.labels?.length&&!x.getAttribute('aria-label')).map(x=>x.name),
          tableRegions:[...document.querySelectorAll('.customer-table')].map(x=>({label:x.getAttribute('aria-label'),tabIndex:x.tabIndex}))};
      });
      assert.equal(layout.width,layout.scroll,JSON.stringify({label,...layout}));
      assert.deepEqual(layout.duplicates,[]);
      assert.deepEqual(layout.unlabelled,[]);
      assert.ok(layout.tableRegions.every(x=>x.label&&x.tabIndex===0));
      console.log('CUSTOMER_BROWSER_LAYOUT '+JSON.stringify({label,...layout}));
      const dir=process.env.CRM_BROWSER_EVIDENCE_DIR;
      if(dir){fs.mkdirSync(dir,{recursive:true,mode:0o700});await page.screenshot({path:path.join(dir,label+'.jpg'),type:'jpeg',quality:65});}
    };
    await page.getByRole('heading',{name:'Customer records',exact:true}).waitFor();
    assert.equal(await page.locator('summary').filter({hasText:/^Response JSON$/}).count(),0);
    await check('customers-initial-desktop',1440);
    await page.setViewportSize({width:390,height:900});
    const resultOrder=async(hasResults)=>{
      const order=await page.evaluate(()=>{
        const f=document.querySelector('#customer-filters'), r=document.querySelector('#customer-results');
        return {before:!!(r.compareDocumentPosition(f)&Node.DOCUMENT_POSITION_FOLLOWING),visual:r.getBoundingClientRect().top<f.getBoundingClientRect().top};
      });
      assert.deepEqual(order,{before:hasResults,visual:hasResults});
    };
    await resultOrder(false);
    const form=page.locator('.customer-filters form');
    await form.getByLabel('Instance scope',{exact:true}).selectOption('fixture');
    await form.getByLabel('Records per source').fill('1');
    await form.getByLabel('Min spend (Toman)',{exact:true}).fill('0');
    await form.getByRole('button',{name:'Apply filters'}).click();
    await page.locator('.customer-results tbody tr').first().waitFor();
    let result=await read();
    assert.equal(result.query.filters.min_spend_toman,0);
    assert.equal(result.query.limit,1);
    assert.deepEqual(Object.keys(result.instances),['fixture']);
    await check('customers-list-desktop',1440);
    await check('customers-list-mobile',390);
    await resultOrder(true);
    await page.getByRole('link',{name:'Edit filters',exact:true}).click();
    assert.equal(new URL(page.url()).hash,'#customer-filters');
    await page.getByRole('link',{name:'View records',exact:true}).click();
    assert.equal(new URL(page.url()).hash,'#customer-results');
    await page.getByRole('button',{name:'Next page · fixture',exact:true}).click();
    await page.locator('.customer-results tbody tr').first().waitFor();
    result=await read();
    assert.equal(result.query.offset,1);
    await resultOrder(true);
    const originalQuery=result.query;
    const id=result.instances.fixture.page.rows[0].customer_id;
    await page.locator('.customer-results tbody tr').first().getByRole('link').click();
    await page.getByRole('heading',{name:'Customer #'+id,exact:true}).waitFor();
    assert.equal(await page.locator('.result-panel').count(),0);
    await check('customer-profile-mobile',390);
    await page.locator('.customer-section-tabs').getByRole('link',{name:'Wallet',exact:true}).click();
    await page.getByRole('heading',{name:'Wallet entries',exact:true}).waitFor();
    await page.getByRole('link',{name:'← Back to customers',exact:true}).click();
    await page.locator('.customer-results tbody tr').first().waitFor();
    assert.deepEqual((await read()).query,originalQuery);
    await resultOrder(true);
    await check('customer-return-mobile',390);
    assert.equal(await page.locator('.customer-filters input[name="ws[filters][min_spend_toman]"]').inputValue(),'0');
    // A common choice and custom multi-valued input must serialize the
    // original list shape rather than a restricted enumerated contract.
    const cohort=page.locator('[data-list-filter]').first();
    await cohort.locator('[data-list-choice]').selectOption('current_paid_history');
    assert.equal(await cohort.locator('[data-list-values]').inputValue(),'current_paid_history');
    await cohort.locator('[data-list-choice]').selectOption({label:'Multiple / exact values'});
    await cohort.locator('[data-list-values]').fill('current_paid_history\nfixture_future_value');
    await page.getByRole('button',{name:'Apply filters',exact:true}).click();
    await page.locator('summary').filter({hasText:/^Response JSON$/}).waitFor();
    result=await read();
    assert.deepEqual(result.query.filters.cohorts,['current_paid_history','fixture_future_value']);
    assert.equal(result.query.offset,0);
    await page.locator('.customer-lookup input[name=customer_id]').fill('1001');
    await page.locator('.customer-lookup').getByRole('button',{name:'Open profile'}).click();
    await page.getByRole('heading',{name:'Customer #1001',exact:true}).waitFor();
    assert.ok((await read()).instances.fixture.found);
    if(mode==='populated') assert.equal((await read()).instances.fixture.customer.retained_positive_service_net_toman,373456);
    await page.getByRole('button',{name:'Switch to dark appearance'}).click();
    await check('customer-profile-dark',1440);
    await check('customer-profile-mobile-dark',390);
    assert.ok(await page.locator('.customer-section-tabs').evaluate(el=>el.getBoundingClientRect().bottom<=innerHeight));
    const sections=[
      ['History','Retained service history'],['Orders','Local subscription orders'],['Payments','Payment records'],
      ['Operations','Native service operations'],['Campaigns','Retained campaign delivery'],['Attributions','Retained attributions'],
      ['Wallet','Wallet entries'],['Promotions','Promotion redemptions']];
    for(const [section,heading] of sections){
      await page.locator('.customer-section-tabs').getByRole('link',{name:section,exact:true}).click();
      await page.getByRole('heading',{name:heading,exact:true}).waitFor();
      const data=await read();
      assert.equal(data.query.section,section.toLowerCase());
      assert.equal(data.query.customer_id,1001);
      assert.ok(data.instances.fixture.found);
      if(data.instances.fixture.page?.rows.length) assert.equal(await page.locator('.customer-history-table tbody tr').count(),data.instances.fixture.page.rows.length);
      if(mode==='populated'&&section==='History') {
        assert.equal(data.instances.fixture.page.rows.length,2);
        assert.match(await page.locator('.customer-history-table').innerText(),/123,456/);
      }
      if(mode==='populated'&&section==='Orders') assert.match(await page.locator('.customer-history-table').innerText(),/Valid locally/);
      await check('customer-'+section.toLowerCase()+'-mobile',390);
      await check('customer-'+section.toLowerCase()+'-desktop',1440);
    }
    await page.goto(exactProfile);
    await page.getByRole('heading',{name:'Customer #1001',exact:true}).waitFor();
    assert.equal(await page.locator('[data-theme-select], .theme-options').count(),0);
    await page.goto(base+'?view=settings&section=appearance');
    await page.getByRole('radio',{name:'System',exact:true}).check();
    await page.goto(exactProfile);
    await page.emulateMedia({colorScheme:'dark'});
    await check('customer-profile-system-narrow',320);
    await page.goto(exactProfile.replace('1001','9223372036854775807'));
    await page.getByRole('heading',{name:'Customer not found',exact:true}).waitFor();
    await check('customer-not-found-mobile',390);
    await page.goto(exactProfile.replace('instance=fixture','instance=peer'));
    assert.match(await page.locator('main').innerText(),/instance_not_authorized/);
    assert.equal(await page.locator('.customer-kpis').count(),0);
    await check('customer-denied-mobile',390);
    assert.deepEqual(errors,[]);
    console.log('OWNER_CUSTOMER_BROWSER_PASS exact lookup, scoped filters, continuation, all sections, appearance and recovery');
  }finally{await browser.close();}
})().catch(error=>{console.error(error);process.exitCode=1});
