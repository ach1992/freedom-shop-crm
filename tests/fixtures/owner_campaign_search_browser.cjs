const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const [modulePath,base,fixtureJson]=process.argv.slice(2);
const {chromium}=require(modulePath);
const cases=JSON.parse(fixtureJson);

(async()=>{
  const browser=await chromium.launch({headless:true});
  try {
    let count=0;
    const statusObservations=new Map();
    for (const javascriptEnabled of [true,false]) {
      const context=await browser.newContext({ignoreHTTPSErrors:true,javascriptEnabled,viewport:{width:1280,height:900}});
      try {
        const page=await context.newPage();
        page.setDefaultTimeout(15000);
        const route=base+'?view=campaigns&instance=fixture&command=campaign_operations';
        await page.goto(route);
        await page.getByLabel('Username').fill('fixture-owner');
        await page.getByLabel('Password').fill('synthetic-owner-password');
        await page.getByRole('button',{name:'Sign in',exact:true}).click();
        await page.waitForURL(url=>url.searchParams.get('view')==='campaigns'&&url.searchParams.get('command')==='campaign_operations'&&url.searchParams.get('instance')==='fixture');
        await page.locator('form[data-campaign-library]').waitFor();
        const library=page.locator('form[data-campaign-library]');
        const plain=library.locator('textarea[name="ws[search][_text]"]');
        const exact=library.locator('textarea[name="ws[search][_exact_json]"]');
        const view=library.getByRole('button',{name:'View records',exact:true});
        const raw=()=>page.locator('details').filter({has:page.locator('summary').filter({hasText:/^Response JSON$/})}).last().locator('pre').first();
        async function assertResult(entry) {
          const actual=JSON.parse(await page.locator('details.advanced-request textarea[name=body]').inputValue());
          assert.deepEqual(actual,entry.query);
          const response=JSON.parse(await raw().textContent());
          assert.equal(response.ok,true,JSON.stringify(response));
          // The list is read-only, but Native derives campaign status from
          // the current clock. Keep all other values and ordering exact.
          // Any observed status change must match a second actual Native
          // API observation, verified by the Python fixture after this run.
          if(entry.query.mode==='campaign') {
            const stable=list=>({...list,items:list.items.map(({status,...row})=>row)});
            assert.deepEqual(stable(response.list),stable(entry.expected));
            response.list.items.forEach((item,index)=>{
              const expected=entry.expected.items[index];
              assert.equal(typeof item.status,typeof expected.status);
              assert.equal(typeof item.status,'string');
              if(item.status!==expected.status) {
                const observation={case:cases.indexOf(entry),id:item.id,status:item.status};
                statusObservations.set(JSON.stringify(observation),observation);
              }
            });
          } else {
            assert.deepEqual(response.list,entry.expected);
          }
          const value=entry.query.search;
          if(value===''||/[\x00-\x1f\x7f]/.test(value)) {
            assert.equal(await plain.count(),0);
            assert.equal(JSON.parse(await exact.inputValue()),value);
          } else {
            assert.equal(await exact.count(),0);
            assert.equal(await plain.inputValue(),value);
          }
          assert.equal(await library.locator('select[name="ws[mode]"]').inputValue(),JSON.stringify(entry.query.mode));
          if('archived' in entry.query) assert.equal(await library.locator('select[name="ws[archived]"]').inputValue(),JSON.stringify(entry.query.archived));
          if('draft_mode' in entry.query) assert.equal(await library.locator('select[name="ws[draft_mode]"]').inputValue(),JSON.stringify(entry.query.draft_mode));
          assert.equal(new URL(page.url()).searchParams.has('search'),false);
          count++;
        }
        // Import an exact accepted request using the existing CSRF/session
        // and browser POST. The test supplies only the initial request;
        // all subsequent navigation and edits use the actual rendered form.
        async function load(entry) {
          await page.goto(route);
          const token=await library.locator('input[name=csrf]').inputValue();
          await Promise.all([page.waitForNavigation(),page.evaluate(({route,token,query})=>{
            const form=document.createElement('form');
            form.method='POST';form.action=route;
            for (const [name,value] of Object.entries({csrf:token,web_action:'run_request',command:'campaign_operations',method:'POST',instance:'fixture',body:JSON.stringify(query)})) {
              const field=document.createElement('input');field.type='hidden';field.name=name;field.value=value;form.append(field);
            }
            document.body.append(form);form.submit();
          },{route,token,query:entry.query})]);
          await assertResult(entry);
        }
        for(const [i,entry] of cases.entries()) {
          await load(entry);
          if(entry.identity!==undefined) {
            const row=page.locator('.campaign-records tbody tr').filter({has:page.locator('small.reference').filter({hasText:new RegExp('^'+entry.identity+'$')})});
            await row.getByRole('button',{name:'Inspect',exact:true}).click();
            await page.getByRole('button',{name:'← Campaign library',exact:true}).click();
            await assertResult(entry);
          }
          // No alteration of the displayed filters.
          await view.click();
          await assertResult(entry);
          if(javascriptEnabled&&[0,1].includes(i)&&process.env.CRM_BROWSER_EVIDENCE_DIR) {
            const dir=process.env.CRM_BROWSER_EVIDENCE_DIR;
            fs.mkdirSync(dir,{recursive:true,mode:0o700});
            await page.screenshot({path:path.join(dir,i===0?'campaign-search-ordinary.jpg':'campaign-search-exact.jpg'),type:'jpeg',quality:65});
          }
        }
        // Intentional ordinary LF edit, followed by an intentional exact
        // CRLF edit. Neither requires JavaScript from the application.
        await load(cases[0]);
        await plain.fill(cases[1].query.search);
        await view.click();
        await assertResult(cases[1]);
        await exact.fill(JSON.stringify(cases[3].query.search));
        await view.click();
        await assertResult(cases[3]);
        // The applicable draft filter survives mode switches, while
        // unrelated archive controls are ignored even without JavaScript.
        await load(cases[1]);
        const draft=cases.find(c=>c.query.mode==='drafts');
        await library.locator('select[name="ws[mode]"]').selectOption('"drafts"');
        await library.locator('select[name="ws[draft_mode]"]').selectOption('"segment"');
        await exact.fill(JSON.stringify(draft.query.search));
        await view.click();
        await assertResult(draft);
      } finally {await context.close();}
    }
    console.log('OWNER_CAMPAIGN_EXACT_SEARCH_BROWSER '+JSON.stringify({checks:count,javascript:[true,false],nativeCases:cases.length,statusObservations:[...statusObservations.values()]}));
  } finally {await browser.close();}
})().catch(error=>{console.error(error);process.exitCode=1});
