const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const [modulePath,base,id] = process.argv.slice(2);
const { chromium } = require(modulePath);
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
          overflow:[...document.querySelectorAll('main,main *')].filter(e=>e.getBoundingClientRect().right>root.clientWidth+1&&!e.closest('.table-wrap')).slice(0,8).map(e=>({tag:e.tagName,cls:e.className,right:e.getBoundingClientRect().right}))};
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
    await page.getByLabel('Status').selectOption('crm_committed');
    await page.getByRole('button',{name:'Filter'}).click();
    await page.getByRole('table').waitFor();
    assert.equal(await page.locator('tbody tr').count(),1);
    await checkLayout('inbox-desktop',1280);
    await checkLayout('inbox-mobile',390);
    await page.getByRole('link',{name:'Open',exact:true}).click();
    await page.getByRole('link',{name:'Back to records'}).click();
    assert.equal(await page.getByLabel('Search by title or reference').inputValue(),id);
    assert.equal(await page.getByLabel('Status').inputValue(),'crm_committed');
    await page.getByRole('link',{name:'Capability Catalog',exact:true}).click();
    await page.getByRole('link',{name:'operations',exact:true}).click();
    await page.locator('select[name=subaction]').selectOption('plan_prepare');
    await page.getByRole('button',{name:'Open form'}).click();
    await page.getByRole('heading',{name:'Guided request'}).waitFor();
    await checkLayout('catalog-desktop',1280);
    await checkLayout('catalog-mobile',390);
    await page.getByRole('link',{name:'API Console',exact:true}).click();
    await checkLayout('console-desktop',1280);
    await checkLayout('console-mobile',390);
    await page.getByRole('link',{name:'Settings',exact:true}).click();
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
