const assert = require('node:assert/strict');
const [modulePath,base,fixtureJson] = process.argv.slice(2);
const { chromium } = require(modulePath);
const fixture=JSON.parse(fixtureJson);
const path=require('node:path');
(async()=>{
  const browser=await chromium.launch({headless:true});
  try {
    const context=await browser.newContext({ignoreHTTPSErrors:true,viewport:{width:1280,height:900}});
    const page=await context.newPage();
    page.setDefaultTimeout(20000);
    const errors=[];
    page.on('pageerror',e=>errors.push(e.message));
    const route=base+'?view=campaigns&instance=fixture&command=campaign_operations&subaction=detail';
    await page.goto(route);
    await page.getByLabel('Username').fill('fixture-owner');
    await page.getByLabel('Password').fill('synthetic-owner-password');
    await page.getByRole('button',{name:'Sign in',exact:true}).click();
    await page.waitForURL(route);
    async function detail(){
      await page.goto(route);
      await page.locator('select[name="ws[mode]"]').selectOption('"campaign"');
      await page.locator('input[name="ws[id]"]').fill(String(fixture.ids.campaign));
      await page.getByRole('button',{name:'Inspect record',exact:true}).click();
      await page.getByRole('heading',{name:'Campaign stages',exact:true}).waitFor();
    }
    async function layout(label,width){
      await page.setViewportSize({width,height:900});
      const geometry=await page.evaluate(()=>({width:innerWidth,scroll:document.documentElement.scrollWidth}));
      assert.ok(geometry.scroll<=geometry.width+1,JSON.stringify({label,...geometry}));
      if(process.env.CRM_BROWSER_EVIDENCE_DIR) await page.screenshot({path:path.join(process.env.CRM_BROWSER_EVIDENCE_DIR,label+'.jpg'),fullPage:true,type:'jpeg',quality:85});
    }
    await detail();
    if(!fixture.supported){
      assert.equal(await page.getByRole('button',{name:'Copy as draft',exact:true}).count(),0);
      assert.equal(await page.getByRole('button',{name:'Edit stages',exact:true}).count(),0);
      assert.match(await page.locator('main').innerText(),/not supported by this Native source/);
      console.log('OWNER_STAGE_OLD_BROWSER_PASS explicit unsupported and no authoring controls');
      return;
    }
    await layout('stage-detail-desktop',1280);
    await page.getByRole('button',{name:'Edit stages',exact:true}).click();
    await page.getByRole('heading',{name:'Review a working definition',exact:true}).waitFor();
    let editor=page.locator('.prepared-draft form[method="post"]').first();
    const prefix='ws[draft][edits][stages]';
    const list=()=>editor.locator('[data-schema-path="'+prefix+'"] > [data-repeat]');
    const rows=()=>list().locator(':scope > [data-repeat-items] > [data-repeat-row]');
    const stored=JSON.parse(await editor.locator('input[name="ws[draft][_native_base]"]').inputValue());
    assert.equal(stored.stage_only,true);
    assert.equal(await rows().count(),2);
    assert.match(await rows().first().locator('summary').first().innerText(),/Terminal · Finished/);
    assert.match(await rows().nth(1).locator('summary').first().innerText(),/Existing · /);
    assert.equal(await editor.locator('[name="ws[draft][edits][amount]"]').count(),0);
    await list().getByRole('button',{name:'Add stage',exact:true}).click();
    await list().getByRole('button',{name:'Add stage',exact:true}).click();
    assert.equal(await rows().count(),4);
    assert.match(await rows().nth(2).locator('summary').first().innerText(),/New stage/);
    const keys=await rows().locator('[data-stage-key]').evaluateAll(xs=>xs.map(x=>x.value));
    assert.equal(new Set(keys).size,4);
    assert.ok(keys.every(k=>/^[a-f0-9]{32}$/.test(k)));
    // Newly authored message text is literal. The exact Native identities
    // and saved formatted/terminal stages are not reconstructed or lost.
    await rows().nth(2).locator('textarea[name$="[title][_text]"]').fill('New authored stage');
    await rows().nth(2).locator('textarea[name$="[content][_plain]"]').fill('Literal <test> & message\nسلام');
    await rows().nth(3).getByRole('button',{name:'Remove stage',exact:true}).click();
    await layout('stage-editor-mobile',390);
    await layout('stage-editor-narrow',320);
    await editor.locator('select[name="ws[action]"]').selectOption('"apply"');
    await editor.getByRole('button',{name:'Prepare review',exact:true}).click();
    let raw=await page.locator('.result-panel > details').last().locator('pre').textContent();
    let result=JSON.parse(raw);
    assert.equal(result.ok,true,JSON.stringify(result));
    assert.equal(result.intent.state,'ready',JSON.stringify(result.intent.last_error));
    const draft=result.intent.request.draft;
    assert.equal(draft.stages.length,3);
    assert.deepEqual(draft.stages.slice(0,2),stored.stages);
    assert.equal(draft.stages[2].key,keys[2]);
    assert.equal(draft.stages[2].message.content.text_html,'Literal &lt;test&gt; &amp; message\nسلام');
    await detail();
    await page.getByRole('button',{name:'Copy as draft',exact:true}).click();
    await page.getByRole('heading',{name:'Review a working definition',exact:true}).waitFor();
    editor=page.locator('.prepared-draft form[method="post"]').first();
    const copy=JSON.parse(await editor.locator('input[name="ws[draft][_native_base]"]').inputValue());
    assert.equal(copy.id,null);
    assert.equal(copy.stages.length,2);
    // Navigation commits before the complete HTML is parsed. The second
    // stage element can exist before its summary arrives in the document.
    // Verify the direct status of each authored row, not nested summaries.
    await page.waitForLoadState('load');
    assert.equal(await rows().count(),2);
    assert.deepEqual(await rows().locator(':scope > summary > small').allTextContents(),['New stage','New stage']);
    const copiedKeys=copy.stages.map(s=>s.key);
    assert.equal(new Set(copiedKeys).size,2);
    assert.ok(copiedKeys.every(k=>/^[a-f0-9]{32}$/.test(k)&&!keys.includes(k)));
    assert.ok(copy.stages.every(s=>s.revision===null));
    assert.deepEqual(await rows().locator('[data-stage-key]').evaluateAll(xs=>xs.map(x=>x.value)),copiedKeys);
    for(let i=0;i<2;i++){
      assert.deepEqual(copy.stages[i].message,stored.stages[i].message);
      assert.deepEqual(copy.stages[i].timing,stored.stages[i].timing);
      assert.equal(await rows().nth(i).locator(':scope > summary > strong').textContent(),copy.stages[i].message.title);
    }
    assert.equal(copy.stages[0].conditions,null);
    const expectedConditions=structuredClone(stored.stages[1].conditions);
    expectedConditions.conditions[0].stage=copiedKeys[0];
    assert.deepEqual(copy.stages[1].conditions,expectedConditions);
    const provenance=JSON.parse(await editor.locator('input[name="ws[copy_source][_exact_json]"]').inputValue());
    assert.equal(provenance.id,fixture.ids.campaign);
    assert.deepEqual(provenance.stage_map,stored.stages.map((s,i)=>({source:s.key,target:copiedKeys[i]})));
    await rows().first().locator('summary').first().click();
    await rows().first().getByRole('button',{name:'Remove stage',exact:true}).click();
    await layout('stage-copy-desktop',1280);
    await editor.getByRole('button',{name:'Prepare review',exact:true}).click();
    raw=await page.locator('.result-panel > details').last().locator('pre').textContent();
    result=JSON.parse(raw);
    assert.equal(result.ok,true,JSON.stringify(result));
    assert.equal(result.intent.state,'ready',JSON.stringify(result.intent.last_error));
    assert.equal(result.intent.request.action,'save');
    assert.deepEqual(result.intent.request.draft.stages,[copy.stages[1]]);
    assert.deepEqual(result.intent.request.copy_source,provenance);
    assert.equal(result.intent.preview.facts.draft_only,true);
    assert.equal(result.intent.preview.facts.business_validation_pending,true);
    assert.equal(result.intent.preview.facts.copy_review.unresolved_prerequisites.length,1);
    await page.getByRole('heading',{name:'Unresolved stage references',exact:true}).waitFor();
    assert.deepEqual(errors,[]);
    console.log('OWNER_STAGE_BROWSER_PASS actual stage-only form, unique new identities, escaped literal text, retained stages, copy draft provenance and omission; responsive layouts');
  } finally {await browser.close();}
})().catch(error=>{console.error(error);process.exitCode=1;});
