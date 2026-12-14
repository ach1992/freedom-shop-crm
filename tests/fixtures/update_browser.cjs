const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const [modulePath,base,id] = process.argv.slice(2);
const { chromium } = require(modulePath);
(async () => {
  const browser = await chromium.launch({headless:true});
  const settings=base+'?view=settings';
  const options={ignoreHTTPSErrors:true,viewport:{width:390,height:900}};
  async function signIn(context) {
    const page=await context.newPage();
    page.setDefaultTimeout(15000);
    await page.goto(settings);
    await page.getByLabel('Username').fill('fixture-owner');
    await page.getByLabel('Password').fill('synthetic-update-owner');
    await page.getByRole('button',{name:'Sign in'}).click();
    await page.getByRole('heading',{name:'Updates',exact:true}).waitFor();
    return page;
  }
  async function layout(page,label,width) {
    await page.setViewportSize({width,height:900});
    const evidence=await page.evaluate(()=>{
      const root=document.documentElement;
      const ids=[...document.querySelectorAll('[id]')].map(x=>x.id);
      return {width:root.clientWidth,scroll:root.scrollWidth,duplicateIds:ids.filter((x,i)=>ids.indexOf(x)!==i)};
    });
    assert.equal(evidence.width,evidence.scroll,JSON.stringify(evidence));
    assert.deepEqual(evidence.duplicateIds,[]);
    console.log('UPDATE_BROWSER_LAYOUT '+JSON.stringify({label,...evidence}));
    const dir=process.env.CRM_BROWSER_EVIDENCE_DIR;
    if(dir) {
      fs.mkdirSync(dir,{recursive:true,mode:0o700});
      await page.screenshot({path:path.join(dir,label+'.jpg'),type:'jpeg',quality:65});
    }
  }
  try {
    let context=await browser.newContext(options);
    let page=await signIn(context);
    await page.getByRole('button',{name:'Continue update',exact:true}).waitFor();
    assert.equal(await page.locator('form:has(button:text-is("Continue update")) input[name=update_id]').inputValue(),id);
    assert.equal(await page.getByRole('button',{name:'Recover previous runtime',exact:true}).count(),0);
    await layout(page,'update-maintenance-mobile',390);
    await layout(page,'update-maintenance-narrow',320);
    await page.getByRole('button',{name:'Continue update',exact:true}).click();
    // The worker is detached; losing the entire browser context does not
    // affect the operation or require re-submitting its release.
    await context.close();
    context=await browser.newContext(options);
    page=await signIn(context);
    const deadline=Date.now()+30000;
    while (!(await page.getByText('Update verified',{exact:true}).count())) {
      assert.ok(Date.now()<deadline,'update not verified after browser reopen');
      await page.waitForTimeout(150);
      await page.goto(settings);
    }
    assert.equal(await page.getByRole('button',{name:'Continue update',exact:true}).count(),0);
    await page.getByText('HTTP serving runtime verified.',{exact:true}).waitFor();
    await layout(page,'update-verified-mobile',390);
    await layout(page,'update-verified-desktop',1280);
    await context.close();
  } finally {await browser.close();}
})().catch(error=>{console.error(error);process.exitCode=1});
