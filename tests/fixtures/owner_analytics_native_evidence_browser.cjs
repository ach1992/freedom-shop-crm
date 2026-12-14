const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const [modulePath,base,input]=process.argv.slice(2);
const {chromium}=require(modulePath);
const cases=JSON.parse(input);

(async()=>{
  const browser=await chromium.launch({headless:true});
  try {
    const context=await browser.newContext({ignoreHTTPSErrors:true,viewport:{width:1280,height:900}});
    const page=await context.newPage();
    page.setDefaultTimeout(15000);
    const errors=[];
    page.on('pageerror',e=>errors.push(e.message));
    const route=base+'?view=analytics&command=analytics';
    await page.goto(route);
    await page.getByLabel('Username').fill('fixture-owner');
    await page.getByLabel('Password').fill('synthetic-owner-password');
    await page.getByRole('button',{name:'Sign in',exact:true}).click();
    const evidenceDir=process.env.CRM_BROWSER_EVIDENCE_DIR;
    if(evidenceDir) fs.mkdirSync(evidenceDir,{recursive:true,mode:0o700});
    let checks=0;
    for(const entry of cases) {
      await page.goto(route);
      const csrf=await page.locator('.analytics-config form input[name=csrf]').first().inputValue();
      await Promise.all([page.waitForNavigation(),page.evaluate(({route,csrf,query})=>{
        const form=document.createElement('form');form.method='POST';form.action=route;
        for(const [name,value] of Object.entries({csrf,web_action:'run_request',command:'analytics',method:'GET',instance:'',query:JSON.stringify(query)})){
          const input=document.createElement('input');input.type='hidden';input.name=name;input.value=value;form.append(input);
        }
        document.body.append(form);form.submit();
      },{route,csrf,query:entry.query})]);
      const raw=page.locator('details').filter({has:page.locator('summary').filter({hasText:/^Response JSON$/})}).last().locator('pre').first();
      const result=JSON.parse(await raw.textContent());
      for(const width of [1280,390,320]) {
        await page.setViewportSize({width,height:900});
        const documentWidth=await page.evaluate(()=>[document.documentElement.clientWidth,document.documentElement.scrollWidth]);
        assert.equal(documentWidth[0],documentWidth[1],JSON.stringify({name:entry.name,width,documentWidth}));
        for(const key of ['older','newer']) {
          const expected=entry.data[key],data=result.instances[key].analytics;
          assert.equal(data.result_sha256,expected.result_sha256);
          assert.deepEqual(data.page,expected.page);
          const section=page.locator('section.analytics-result.result-instance').filter({has:page.getByRole('heading',{name:key,exact:true})});
          const support=section.locator('.analytics-native-evidence');
          assert.ok(await support.isVisible(),key+' '+entry.name);
          assert.equal(await support.locator('strong').innerText(),'Native evidence: '+(key==='older'?'Unsupported':'Supported'));
          assert.ok((await support.innerText()).includes('Zero matches do not prove zero occurrences'));
          assert.equal(await support.evaluate(el=>el.closest('details')),null);
          assert.equal(await section.locator('.analytics-report-stats strong').first().innerText(),String(expected.matched_observations));
          if(entry.name==='empty-window') assert.ok((await support.innerText()).includes('No retained records in this window.'));
          if(entry.name==='empty-rows') assert.ok(await section.getByText('No matching retained observations in this page and scope.').isVisible());
          if(entry.name==='comparison') assert.ok(await section.getByText('Same Native proof limitations apply.',{exact:false}).isVisible());
          if(entry.name==='proof-rows'||entry.name==='proof-groups') {
            const table=section.locator('.analytics-table table').last();
            assert.ok(await table.getByText('Unknown / not available',{exact:true}).first().isVisible());
            if(key==='newer') {
              assert.ok(await table.locator('tbody td').filter({hasText:/^0$/}).first().isVisible());
              assert.ok(await table.locator('tbody td').filter({hasText:/^1$/}).first().isVisible());
            }
          }
          if(evidenceDir&&width!==320&&['positive','known-negative','proof-groups','empty-window','comparison'].includes(entry.name)){
            await section.scrollIntoViewIfNeeded();
            await support.scrollIntoViewIfNeeded();
            await page.screenshot({path:path.join(evidenceDir,'native-proof-'+entry.name+'-'+key+'-'+width+'.jpg'),type:'jpeg',quality:80});
          }
          checks++;
        }
      }
    }
    assert.deepEqual(errors,[]);
    console.log('OWNER_NATIVE_EVIDENCE_BROWSER_PASS '+JSON.stringify({checks,cases:cases.length,widths:[1280,390,320],actualSource:true}));
  } finally {await browser.close();}
})().catch(error=>{console.error(error);process.exitCode=1});
