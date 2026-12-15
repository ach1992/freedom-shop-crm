const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const [modulePath,base,fixtureJson]=process.argv.slice(2);
const {chromium}=require(modulePath);
const cases=JSON.parse(fixtureJson);

(async()=>{
  const browser=await chromium.launch({headless:true});
  try {
    let checks=0;
    for(const javascriptEnabled of [true,false]) {
      const context=await browser.newContext({ignoreHTTPSErrors:true,javascriptEnabled,viewport:{width:1440,height:900}});
      try {
        const page=await context.newPage();
        page.setDefaultTimeout(15000);
        const route=base+'?view=analytics&command=analytics&instance=fixture';
        await page.goto(route);
        await page.getByLabel('Username').fill('fixture-owner');
        await page.getByLabel('Password').fill('synthetic-owner-password');
        await page.getByRole('button',{name:'Sign in',exact:true}).click();
        const report=page.locator('.analytics-config form[data-report-form]');
        const raw=()=>page.locator('details').filter({has:page.locator('summary').filter({hasText:/^Response JSON$/})}).last().locator('pre').first();
        await report.waitFor();
        async function verify(entry) {
          const query=JSON.parse(await page.locator('details.advanced-request textarea[name=query]').inputValue());
          assert.deepEqual(query,entry.query,'exact originating query');
          const response=JSON.parse(await raw().textContent());
          assert.equal(response.ok,true,JSON.stringify(response));
          assert.equal(response.query_sha256,entry.query_sha256);
          const data=response.instances.fixture.analytics;
          assert.equal(data.result_sha256,entry.result_sha256);
          assert.deepEqual(data.page,entry.page);
          assert.equal(data.matched_observations,entry.matched);
          const name='ws[filters]['+entry.field+']';
          const ordinary=report.locator('textarea[name="'+name+'[lines]"]');
          const exact=report.locator('textarea[name="'+name+'"],textarea[name="'+name+'[_exact_json]"]');
          if(entry.representation==='json') {
            assert.equal(await ordinary.count(),0);
            assert.deepEqual(JSON.parse(await exact.inputValue()),entry.query.filters[entry.field]);
          } else {
            assert.equal(await exact.count(),0);
            assert.equal(await ordinary.inputValue(),(entry.query.filters?.[entry.field]||[]).join('\n'));
            assert.equal(await report.locator('input[name="'+name+'[_form_include]"]').isChecked(),entry.representation==='lines');
          }
          checks++;
        }
        for(const [i,entry] of cases.entries()) {
          await page.goto(route);
          const csrf=await report.locator('input[name=csrf]').inputValue();
          // Only the initial import uses an exact request. The second
          // navigation is a real browser submit of the displayed shared form,
          // through the actual authenticated PHP-FPM workspace handler.
          await Promise.all([page.waitForNavigation(),page.evaluate(({route,csrf,query})=>{
            const form=document.createElement('form');
            form.method='POST';form.action=route;
            for(const [name,value] of Object.entries({csrf,web_action:'run_request',command:'analytics',method:'GET',instance:'fixture',query:JSON.stringify(query)})) {
              const input=document.createElement('input');
              input.type='hidden';input.name=name;input.value=value;form.append(input);
            }
            document.body.append(form);form.submit();
          },{route,csrf,query:entry.query})]);
          await verify(entry);
          await page.locator('#analytics-config > summary').click();
          await report.getByRole('button',{name:'Run report',exact:true}).click();
          await verify(entry);
          if(javascriptEnabled&&[0,2].includes(i)&&process.env.CRM_BROWSER_EVIDENCE_DIR) {
            const dir=process.env.CRM_BROWSER_EVIDENCE_DIR;
            fs.mkdirSync(dir,{recursive:true,mode:0o700});
            await page.locator('#analytics-config > summary').click();
            const filters=report.locator('details').filter({has:page.locator('summary').filter({hasText:/^Filters & comparison$/})}).first();
            // Show the actual retained filter editor in the evidence.
            await filters.evaluate(e=>e.open=true);
            const field=report.locator('textarea[name="ws[filters]['+entry.field+']"],textarea[name="ws[filters]['+entry.field+'][lines]"]');
            await field.scrollIntoViewIfNeeded();
            await page.screenshot({path:path.join(dir,i===0?'analytics-filter-ordinary.jpg':'analytics-filter-exact.jpg'),type:'jpeg',quality:65});
          }
        }
      } finally {await context.close();}
    }
    console.log('OWNER_ANALYTICS_EXACT_FILTERS_PASS '+JSON.stringify({checks,cases:cases.length,javascript:[true,false],actualSource:true}));
  } finally {await browser.close();}
})().catch(error=>{console.error(error);process.exitCode=1});
