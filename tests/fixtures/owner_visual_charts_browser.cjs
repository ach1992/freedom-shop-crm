const assert=require('node:assert/strict');
const fs=require('node:fs'), path=require('node:path');
const [runtime,base,query]=process.argv.slice(2);
const {chromium}=require(runtime);
(async()=>{
  const browser=await chromium.launch({headless:true});
  try {
    const context=await browser.newContext({ignoreHTTPSErrors:true,viewport:{width:1440,height:900}});
    const page=await context.newPage(), errors=[];
    page.on('pageerror',e=>errors.push(e.message));
    await page.goto(base+'?view=overview');
    await page.getByLabel('Username').fill('fixture-owner');
    await page.getByLabel('Password').fill('synthetic-owner-password');
    await page.getByRole('button',{name:'Sign in'}).click();
    await page.getByRole('button',{name:'Load trend',exact:true}).waitFor();
    await page.getByRole('button',{name:'Load trend',exact:true}).click();
    const trend=page.locator('.overview-trend');
    await trend.getByRole('heading',{name:'Retained service net by source (Toman)',exact:true}).waitFor();
    const figure=trend.locator('.analytics-line').first();
    assert.equal(await figure.locator('.analytics-point').count(),3);
    await figure.getByText('Exact trend values',{exact:true}).click();
    const table=figure.locator('.chart-exact-table');
    assert.match(await table.innerText(),/123,456/);
    assert.match(await table.innerText(),/76,544/);
    assert.match(await table.innerText(),/51,000/);
    assert.match(await table.innerText(),/Unknown \/ not available/);
    await figure.getByText('Exact trend values',{exact:true}).click();
    const check=async(label,width)=>{
      await page.setViewportSize({width,height:900});
      const geometry=await page.evaluate(()=>({width:document.documentElement.clientWidth,scroll:document.documentElement.scrollWidth}));
      assert.equal(geometry.width,geometry.scroll,JSON.stringify({label,...geometry}));
      if(process.env.CRM_BROWSER_EVIDENCE_DIR){
        fs.mkdirSync(process.env.CRM_BROWSER_EVIDENCE_DIR,{recursive:true,mode:0o700});
        await figure.scrollIntoViewIfNeeded();
        await page.screenshot({path:path.join(process.env.CRM_BROWSER_EVIDENCE_DIR,label+'.jpg'),type:'jpeg',quality:70});
      }
    };
    await check('overview-visual-multisource-desktop',1440);
    await check('overview-visual-multisource-narrow',320);
    await page.getByRole('button',{name:'Switch to dark appearance'}).click();
    await check('overview-visual-multisource-dark',390);
    await trend.getByLabel('Complete UTC days').selectOption('7');
    await trend.getByRole('button',{name:'Load trend',exact:true}).click();
    await trend.getByRole('heading',{name:'Retained service net by source (Toman)',exact:true}).waitFor();
    assert.equal(await trend.locator('.analytics-point').count(),2);
    const exact=trend.locator('.analytics-line').first();
    await exact.getByText('Exact trend values',{exact:true}).click();
    assert.doesNotMatch(await exact.locator('.chart-exact-table').innerText(),/123,456/);
    assert.deepEqual(errors,[]);
    console.log('OWNER_VISUAL_CHART_BROWSER_PASS actual multi-source chart, independent values, applied UTC dates, missing observations, narrow and dark layout');
  } finally {await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
