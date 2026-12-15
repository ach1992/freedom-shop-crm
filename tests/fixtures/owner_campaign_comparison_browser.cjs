const assert=require('node:assert/strict');
const path=require('node:path');
const [modulePath,base,raw]=process.argv.slice(2);
const {chromium}=require(modulePath);
const fixture=JSON.parse(raw);
const format=n=>n===null||n===undefined?'Not available':Number(n).toLocaleString('en-US');
const rate=n=>n===null||n===undefined?'Unknown / not available':(100*n).toLocaleString('en-US',{minimumFractionDigits:2,maximumFractionDigits:2})+'%';
const label={
  unique_positive_completed_buy:'Accounts with positive completed purchase',
  unique_positive_completed_buy_or_renew:'Accounts with positive completed purchase or renewal'
};
(async()=>{
  const browser=await chromium.launch({headless:true});
  try{
    const context=await browser.newContext({ignoreHTTPSErrors:true,viewport:{width:1024,height:900}});
    const page=await context.newPage();
    page.setDefaultTimeout(20000);
    const errors=[];
    page.on('pageerror',e=>errors.push(e.message));
    const command=fixture.command||'experiment_review';
    const route=base+'?view=campaigns&command='+command;
    await page.goto(route);
    await page.getByLabel('Username').fill('fixture-owner');
    await page.getByLabel('Password').fill('synthetic-owner-password');
    await page.getByRole('button',{name:'Sign in',exact:true}).click();
    const form=page.locator('form[data-report-form]');
    await form.locator('select[name="instance"]').selectOption(fixture.instance||'');
    await form.locator('input[name="days"]').fill(fixture.days);
    if(fixture.learning||fixture.mode==='empty')await form.locator('select[name="ws[view]"]').selectOption('"learning"');
    await form.getByRole('button',{name:'View results',exact:true}).click();
    await page.waitForLoadState('load');
    const result=JSON.parse(await page.locator('.campaign-result > details').filter({has:page.locator('summary',{hasText:/^Response JSON$/})}).locator('pre').textContent());
    if(fixture.mode==='empty'){
      assert.equal(result.ok,true);
      assert.deepEqual(result.campaigns,[]);
      assert.match(await page.locator('.campaign-result').innerText(),/No registered campaigns or reserved arms in this scope/);
      assert.equal(await page.getByRole('region',{name:'Campaign observation summary'}).count(),0);
      console.log('OWNER_CAMPAIGN_EMPTY_BROWSER_PASS actual empty source registry');
      return;
    }
    assert.equal(result.ok,fixture.ok);
    assert.equal(result.complete,fixture.complete);
    assert.equal(result.campaigns.length,fixture.rows.length);
    const table=page.getByRole('region',{name:'Campaign observation summary'});
    await table.waitFor();
    const rows=table.locator('tbody tr');
    assert.equal(await rows.count(),fixture.rows.length);
    assert.equal(await table.locator('tfoot').count(),0);
    const actualById=new Map(result.campaigns.map(r=>[r.campaign_id,r]));
    for(let i=0;i<fixture.rows.length;i++){
      const expected=fixture.rows[i],row=rows.nth(i),actual=actualById.get(expected.campaign);
      assert.ok(actual);
      assert.equal(actual.instance,expected.instance);
      assert.match(await row.locator('th').innerText(),new RegExp(expected.campaign));
      assert.equal(await row.locator('th small').textContent(),expected.instance);
      const cells=row.locator('td');
      if(command==='campaign_journey'){
        const a=actual.outcome?.journey?.aggregate||{};
        assert.deepEqual(['registered_occurrences','reported_occurrences','measurable_occurrences'].map(k=>a[k]??null),expected.counts);
        for(let j=0;j<3;j++)assert.equal(await cells.nth(j+1).innerText(),format(expected.counts[j]));
      }else{
        const o=actual.outcome||{},m=actual.measurement||actual.context||{},c=actual.comparison||actual.primary||{};
        const ep=o.primary_endpoint||c.primary_endpoint||m.primary_endpoint||null;
        assert.equal(ep,expected.endpoint);
        assert.equal(o.start??m.start??null,expected.start);
        assert.equal(o.window_days??actual.observation_days??null,expected.days);
        assert.equal(m.admission_days??null,expected.admission);
        assert.equal(actual.measurement_status,expected.status);
        if(ep)assert.match(await cells.first().innerText(),new RegExp(label[ep]));
        if(expected.start!==null)assert.equal(await cells.first().locator('time').getAttribute('title'),String(expected.start));
        assert.match(await cells.first().innerText(),new RegExp('Observation days: '+format(expected.days)+' · Admission days: '+format(expected.admission)));
        const field=ep==='unique_positive_completed_buy'?'unique_positive_buy':ep==='unique_positive_completed_buy_or_renew'?'unique_positive_completed':null;
        const arms=c.arms||o.arms||{};
        for(const [j,arm] of ['treatment','control'].entries()){
          const a=arms[arm]||{},e=expected.arms[arm];
          assert.deepEqual({assigned:a.assigned??actual.assigned[arm]??null,observed:a.observed_primary??a[field]??null,rate:a.rate??null},e);
          assert.equal(await cells.nth(j+1).locator('strong').innerText(),rate(e.rate));
          assert.equal(await cells.nth(j+1).locator('small').innerText(),format(e.observed)+' / '+format(e.assigned));
        }
        assert.equal(c.observed_difference_pp??o.incremental_rate_pp??null,expected.delta);
        if(expected.delta===null)assert.match(await cells.nth(3).innerText(),/Unknown|Not available/);
        else {
          const delta=cells.nth(3).locator('span[title]');
          assert.equal(JSON.parse(await delta.getAttribute('title')),expected.delta);
          const shown=await delta.innerText();
          assert.match(shown,/^[+-]\d+\.\d{2} pp$/);
          assert.ok(Math.abs(Number(shown.slice(0,-3))-expected.delta)<=0.0050000001,shown);
        }
        assert.deepEqual(c.warnings||[],expected.warnings);
        if(expected.error)assert.match(await cells.last().innerText(),/Report error/);
      }
      const inspect=row.getByRole('link',{name:'Inspect evidence',exact:true});
      const id=(await inspect.getAttribute('href')).slice(1);
      const detail=page.locator('#'+id);
      assert.equal(await detail.evaluate(e=>e.open),false);
      await inspect.focus();await page.keyboard.press('Enter');
      await detail.locator(':scope > .panel-heading h2').waitFor();
      assert.equal(await detail.evaluate(e=>e.open),true);
      const exact=detail.locator('details').filter({has:page.locator('summary',{hasText:/^Additional exact measurement evidence$/})});
      const evidence=JSON.parse(await exact.locator('pre').textContent());
      const {campaign_id,instance,measurement_status,...rest}=actual;
      assert.deepEqual(evidence,rest);
      await detail.locator(':scope > summary').focus();await page.keyboard.press('Enter');
      assert.equal(await detail.evaluate(e=>e.open),false);
    }
    const summary=page.locator('.campaign-result .applied-query');
    assert.match(await summary.innerText(),/Days: 3/);
    if(fixture.learning)assert.match(await summary.innerText(),/View: learning/);
    assert.match(await summary.innerText(),/incomplete|failed/);
    const applied=await summary.innerText();
    await page.locator('details.workspace-request > summary').click();
    // Failed/partial reports keep the editor open; open explicitly if needed.
    if(!await form.isVisible())await page.locator('details.workspace-request > summary').click();
    await form.locator('input[name="days"]').fill('4');
    await page.locator('[data-report-state]').waitFor({state:'visible'});
    assert.equal(await summary.innerText(),applied);
    await form.locator('input[name="days"]').fill('3');
    await page.locator('[data-report-state]').waitFor({state:'hidden'});
    await page.locator('details.workspace-request > summary').click();
    for(const width of [768,1024]){
      await page.setViewportSize({width,height:900});
      const layout=await page.evaluate(()=>{
        const root=document.documentElement,ids=[...document.querySelectorAll('[id]')].map(e=>e.id);
        const fields=[...document.querySelectorAll('main input:not([type=hidden]),main select,main textarea')];
        return {width:root.clientWidth,scroll:root.scrollWidth,duplicateIds:ids.filter((x,i)=>ids.indexOf(x)!==i),
          unlabelled:fields.filter(e=>!e.labels?.length&&!e.getAttribute('aria-label')).map(e=>e.name)};
      });
      assert.equal(layout.width,layout.scroll,JSON.stringify(layout));
      assert.deepEqual(layout.duplicateIds,[]);
      assert.deepEqual(layout.unlabelled,[]);
      const dir=process.env.CRM_BROWSER_EVIDENCE_DIR;
      if(dir)await page.screenshot({path:path.join(dir,'campaign-comparison-'+command+'-'+(fixture.learning?'learning':'detail')+'-'+width+'.jpg'),type:'jpeg',quality:80});
      console.log('OWNER_CAMPAIGN_TABLET_LAYOUT '+JSON.stringify({command,learning:fixture.learning,...layout}));
    }
    assert.deepEqual(errors,[]);
    console.log('OWNER_CAMPAIGN_COMPARISON_BROWSER_PASS '+JSON.stringify({command,learning:fixture.learning,rows:fixture.rows.length,keyboard:true,apiParity:true}));
  }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
