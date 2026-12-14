const assert = require('node:assert/strict');
const [modulePath,base,fixtureJson] = process.argv.slice(2);
const { chromium } = require(modulePath);
const fixture=JSON.parse(fixtureJson);

(async () => {
  const browser=await chromium.launch({headless:true});
  try {
    const context=await browser.newContext({ignoreHTTPSErrors:true,viewport:{width:1280,height:900}});
    const page=await context.newPage();
    page.setDefaultTimeout(15000);
    const errors=[];
    page.on('pageerror', e=>errors.push(e.message));
    const route=base+'?view=campaigns&instance=fixture&command=campaign_operations&subaction=prepare';
    await page.goto(route);
    await page.getByLabel('Username').fill('fixture-owner');
    await page.getByLabel('Password').fill('synthetic-owner-password');
    await page.getByRole('button',{name:'Sign in',exact:true}).click();
    await page.waitForURL(route);
    const prefix='ws[draft][edits]';
    const results=[];
    let editor;
    const field=name=>editor.locator('[name="'+prefix+name+'"]');
    async function load(draft) {
      await page.goto(route);
      await page.locator('select[name="ws[mode]"]').selectOption(JSON.stringify(draft.mode));
      await page.locator('input[name="ws[id]"]').fill(String(draft.id));
      await page.getByRole('button',{name:'Load working definition',exact:true}).click();
      await page.getByRole('heading',{name:'Review a working definition',exact:true}).waitFor();
      editor=page.locator('.prepared-draft form[method="post"]').first();
      const loaded=JSON.parse(await editor.locator('input[name="ws[draft][_native_base]"]').inputValue());
      assert.deepEqual(loaded,draft);
      await editor.locator('select[name="ws[action]"]').selectOption('"apply"');
      return loaded;
    }
    async function preview(caseName,draft,remaining=null) {
      // Submit the actual HTML form, including browser newline encoding.
      await editor.getByRole('button',{name:'Prepare review',exact:true}).click();
      const raw=await page.locator('.result-panel > details').last().locator('pre').textContent();
      const result=JSON.parse(raw),intent=result.intent;
      assert.equal(result.ok,true,JSON.stringify(result));
      assert.equal(intent.state,'ready',JSON.stringify(intent.last_error));
      assert.deepEqual(intent.request.draft,draft,caseName);
      assert.equal(intent.preview.facts.remaining,remaining,caseName);
      assert.equal(intent.receipt,null);
      results.push({case:caseName,id:intent.operation_id,draft,remaining});
    }
    for (const [index,original] of fixture.segments.entries()) {
      await load(original);
      const exact=field('[title][_exact_json]');
      assert.equal(JSON.parse(await exact.inputValue()),original.title);
      await field('[definition][choices][1][ids][lines]').fill('1001\n1002');
      const edited={...original,definition:{kind:'users',ids:[1001,1002]}};
      await preview('unchanged-line-ending-'+index,edited);
    }
    await load(fixture.segments[0]);
    const editedTitle='Edited\r\nUnicode \u0633\u0644\u0627\u0645\rnext\nlast \u{1F642}';
    await field('[title][_exact_json]').fill(JSON.stringify(editedTitle));
    await preview('intentional-exact-edit',{...fixture.segments[0],title:editedTitle});

    const campaign=fixture.campaign;
    await load(campaign);
    assert.equal(await field('[code][_text]').inputValue(),'');
    const plainTitle='New ordinary title\n\u0633\u0644\u0627\u0645';
    await field('[title][_text]').fill(plainTitle);
    await preview('plain-multiline-empty-code',{...campaign,title:plainTitle},campaign.remaining);

    if (fixture.conditional_campaign) {
      const original=fixture.conditional_campaign;
      await load(original);
      const config='[config][choices][0]';
      assert.equal(await field('[config][variant]').inputValue(),'0');
      const subject=config+'[subject_conditions]';
      const transaction=config+'[transaction_conditions]';
      await field(subject+'[variant]').selectOption({label:'Subject continuous'});
      const subjectIndex=await field(subject+'[variant]').inputValue();
      await field(subject+'[choices]['+subjectIndex+'][operator]').selectOption('"at_least"');
      await field(subject+'[choices]['+subjectIndex+'][value]').fill('7200');
      await field(transaction+'[variant]').selectOption({label:'Transaction method'});
      const transactionIndex=await field(transaction+'[variant]').inputValue();
      await field(transaction+'[choices]['+transactionIndex+'][value][lines]').fill('manual_usdt');
      // These actual Native-guided branches add substantial content to the
      // existing editor. Verify the active controls at desktop and narrow
      // widths, not just the previously exercised generic campaign form.
      const evidenceDir=process.env.CRM_BROWSER_EVIDENCE_DIR;
      if (evidenceDir) require('node:fs').mkdirSync(evidenceDir,{recursive:true,mode:0o700});
      for (const width of [1280,390,320]) {
        await page.setViewportSize({width,height:900});
        for (const [label,control] of [['subscription',field(subject+'[variant]')],['transaction',field(transaction+'[variant]')]]) {
          await control.scrollIntoViewIfNeeded();
          const layout=await control.evaluate(el=>{
            const root=document.documentElement,rect=el.getBoundingClientRect();
            return {width:root.clientWidth,scroll:root.scrollWidth,left:rect.left,right:rect.right,
              label:el.labels?.length>0||!!el.getAttribute('aria-label')};
          });
          assert.equal(layout.width,layout.scroll,JSON.stringify({label,...layout}));
          assert.ok(layout.label&&layout.left>=0&&layout.right<=layout.width+1,JSON.stringify({label,...layout}));
          console.log('COMMERCIAL_EDITOR_LAYOUT '+JSON.stringify({condition:label,...layout}));
          if (evidenceDir&&width!==320) await page.screenshot({
            path:require('node:path').join(evidenceDir,'commercial-'+label+'-'+width+'.jpg'),type:'jpeg',quality:80});
        }
      }
      await page.setViewportSize({width:1280,height:900});
      await preview('native-commercial-guided-edit',{
        ...original,config:{...original.config,
          subject_conditions:{kind:'subject_continuous',operator:'at_least',value:7200},
          transaction_conditions:{kind:'transaction_method',value:['manual_usdt']}}
      },original.remaining);
    }

    const coupon=fixture.coupon;
    await load(coupon);
    assert.equal(await field('[remaining_changed]').count(),0);
    assert.equal(await field('[schedule_changed]').count(),0);
    await field('[remaining]').fill('10');
    await preview('quota-change',{...coupon,remaining:10,remaining_changed:true},10);

    await load(coupon);
    await field('[title][_text]').fill('Unrelated title edit');
    await preview('quota-unrelated',{...coupon,title:'Unrelated title edit'},20);

    await load(coupon);
    await field('[remaining]').fill('10');
    await field('[remaining]').fill('20');
    await preview('quota-revert',coupon,20);

    await load(coupon);
    const end=coupon.end+3600;
    await field('[schedule_edit][end]').fill(String(end));
    await preview('schedule-edit',{...coupon,end,schedule_changed:true},20);

    await load(coupon);
    await field('[schedule_edit][replace_unchanged]').selectOption('true');
    await preview('schedule-explicit-unchanged',{...coupon,schedule_changed:true},20);
    assert.deepEqual(errors,[]);
    console.log('DRAFT_BROWSER_RESULTS '+JSON.stringify(results));
  } finally { await browser.close(); }
})().catch(error=>{console.error(error);process.exitCode=1});
