const assert=require('node:assert/strict');
const fs=require('node:fs'), path=require('node:path');
const [runtime,base,query,mode]=process.argv.slice(2);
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
    if(mode==='small-allowance'){
      const requested=JSON.parse(query);
      await page.goto(base+'?view=analytics&command=purchased_volume');
      const form=page.locator('.analytics-config form').filter({has:page.getByRole('button',{name:'Run report',exact:true})});
      await form.locator('select[name="instance"]').selectOption('peer');
      await form.locator('[name="ws[customer_id]"]').fill(String(requested.customer_id));
      await form.locator('[name="ws[days][lines]"]').fill(String(requested.days[0]));
      await form.locator('[name="ws[end_exclusive]"]').fill(String(requested.end_exclusive));
      await form.getByRole('button',{name:'Run report',exact:true}).click();
      await page.getByRole('heading',{name:'Exact allowance by window',exact:true}).waitFor();
      const receipt=JSON.parse(await page.locator('.analytics-results details:has(> summary:text-is("Response JSON")) > pre').textContent());
      assert.equal(receipt.ok,true);
      assert.deepEqual(Object.keys(receipt.instances),['peer']);
      for(const field of ['customer_id','days','end_exclusive'])assert.deepEqual(receipt.query[field],requested[field]);
      const period=receipt.instances.peer.periods[0];
      assert.equal(period.current.total.positive_events,1);
      assert.equal(period.current.total.retained_positive_service_net_toman,100);
      assert.equal(period.previous.total.positive_events,0);
      for(const [metric,heading,raw,formatted,unit,labels] of [
        ['purchased_volume_bytes','Purchased volume bytes',4194304,'4,194,304','GiB',['0','0.00195','0.00391']],
        ['purchased_duration_seconds','Purchased duration seconds',337,'337','days',['0','0.00195','0.0039']]
      ]){
        assert.equal(period.current.total.units[metric].exact_finite_total,raw);
        assert.equal(period.previous.total.units[metric].exact_finite_total,0);
        const chart=page.locator('.analytics-columns').filter({has:page.getByRole('heading',{name:heading+' · known finite subtotal ('+unit+')',exact:true})});
        const axes=chart.locator('svg text.analytics-axis-label[x="84"]');
        assert.deepEqual(await axes.allTextContents(),labels);
        assert.equal(await chart.locator('.chart-column').count(),1);
        assert.equal(await chart.locator('.chart-column').getAttribute('height'),'126.000');
        assert.equal(await chart.locator('.chart-column-zero').count(),1);
        await chart.getByText('Exact column values',{exact:true}).click();
        const rawTable=chart.locator('.chart-exact-table');
        assert.equal(await rawTable.locator('tbody td').first().innerText(),formatted);
        assert.equal(await rawTable.locator('tbody td').nth(1).innerText(),'0');
        await chart.getByText('Exact column values',{exact:true}).click();
        for(const width of [1440,320]){
          await page.setViewportSize({width,height:900});
          const geometry=await page.evaluate(()=>({width:document.documentElement.clientWidth,scroll:document.documentElement.scrollWidth}));
          assert.equal(geometry.width,geometry.scroll);
          assert.equal(await axes.evaluateAll(nodes=>nodes.every(n=>n.getBBox().x>=0)),true);
          if(process.env.CRM_BROWSER_EVIDENCE_DIR){
            fs.mkdirSync(process.env.CRM_BROWSER_EVIDENCE_DIR,{recursive:true,mode:0o700});
            await chart.scrollIntoViewIfNeeded();
            await chart.screenshot({path:path.join(process.env.CRM_BROWSER_EVIDENCE_DIR,'small-'+metric+'-'+width+'.jpg'),type:'jpeg',quality:80});
          }
        }
        await page.setViewportSize({width:1440,height:900});
      }
      assert.deepEqual(errors,[]);
      console.log('OWNER_SMALL_ALLOWANCE_AXIS_BROWSER_PASS exact nonzero ticks, positive geometry, zero previous values, raw table and responsive rendering');
      return;
    }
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
    await page.setViewportSize({width:1440,height:900});
    for(const [instance,partial] of [['fixture',true],['peer',false]]){
      await page.goto(base+'?view=analytics&command=purchased_volume');
      const form=page.locator('.analytics-config form').filter({has:page.getByRole('button',{name:'Run report',exact:true})});
      await form.locator('select[name="instance"]').selectOption(instance);
      await form.getByRole('button',{name:'Run report',exact:true}).click();
      await page.getByRole('heading',{name:'Exact allowance by window',exact:true}).waitFor();
      const receipt=JSON.parse(await page.locator('.analytics-results details:has(> summary:text-is("Response JSON")) > pre').textContent());
      assert.equal(receipt.ok,true);
      assert.deepEqual(Object.keys(receipt.instances),[instance]);
      const units=receipt.instances[instance].periods.find(p=>p.days===30).current.total.units;
      assert.equal(units.purchased_volume_bytes.finite_total,3221225472);
      assert.equal(units.purchased_volume_bytes.exact_finite_total,partial?null:3221225472);
      await page.locator('summary').filter({hasText:'Show exact allowance table'}).first().click();
      const table=page.locator('.analytics-result .analytics-table').first();
      const row=metric=>table.getByRole('row').filter({has:page.getByRole('cell',{name:'30',exact:true})})
        .filter({has:page.getByRole('cell',{name:'current',exact:true})})
        .filter({has:page.getByRole('cell',{name:metric,exact:true})});
      const vol=row('Purchased volume bytes');
      assert.equal(await vol.locator('td').nth(3).innerText(),partial?'3.00 GiB (partial subtotal)':'3.00 GiB');
      assert.equal(await vol.locator('td').nth(5).innerText(),'3,221,225,472');
      if(!partial){
        assert.equal(units.purchased_duration_seconds.exact_finite_total,604800);
        const duration=row('Purchased duration seconds');
        assert.equal(await duration.locator('td').nth(3).innerText(),'7.00 days');
        assert.equal(await duration.locator('td').nth(4).innerText(),'604,800');
      }
      assert.match(await row('Effective volume bytes').locator('td').nth(3).innerText(),/Unknown \/ not available/);
      const allowanceChart=page.locator('.analytics-columns').filter({has:page.getByRole('heading',{name:'Purchased volume bytes · known finite subtotal (GiB)',exact:true})});
      await allowanceChart.getByText('Exact column values',{exact:true}).click();
      assert.match(await allowanceChart.locator('.chart-exact-table').innerText(),/3,221,225,472/);
      await allowanceChart.getByText('Exact column values',{exact:true}).click();
      for(const width of [1440,320]){
        await page.setViewportSize({width,height:900});
        const g=await page.evaluate(()=>({width:document.documentElement.clientWidth,scroll:document.documentElement.scrollWidth}));
        assert.equal(g.width,g.scroll);
        if(process.env.CRM_BROWSER_EVIDENCE_DIR){
          await table.scrollIntoViewIfNeeded();
          await page.screenshot({path:path.join(process.env.CRM_BROWSER_EVIDENCE_DIR,'allowance-'+instance+'-'+width+'.jpg'),type:'jpeg',quality:70});
        }
      }
      await page.setViewportSize({width:1440,height:900});
    }
    const requests=JSON.parse(query);
    const report=async(view,command,fields)=>{
      const url=base+'?view='+view+'&command='+command;
      await page.goto(url);
      // Submit the same authenticated Owner request as the parity fixture.
      await Promise.all([page.waitForNavigation(),page.evaluate(({command,fields})=>{
        const form=document.createElement('form');
        form.method='post';
        const csrf=document.querySelector('input[name=csrf]').value;
        for(const [name,value] of Object.entries({csrf,web_action:'run_request',instance:'fixture',method:'GET',command,...fields})){
          const input=document.createElement('input');
          input.type='hidden';input.name=name;input.value=value;form.append(input);
        }
        document.body.append(form);form.submit();
      },{command,fields})]);
    };
    const inspect=async(label,panel,region)=>{
      for(const [width,theme] of [[1440,'light'],[768,'dark'],[320,'light'],[390,'dark']]){
        await page.setViewportSize({width,height:900});
        const toggle=page.getByRole('button',{name:'Switch to '+theme+' appearance'});
        if(await toggle.count())await toggle.first().click();
        assert.equal(await page.evaluate(()=>document.documentElement.dataset.theme||
          (matchMedia('(prefers-color-scheme: dark)').matches?'dark':'light')),theme);
        if(label==='sales'){
          const totals=panel.getByRole('region',{name:'Totals across all matching groups'});
          assert.equal(await totals.getByRole('table').count(),1);
          assert.ok(await totals.evaluate(el=>el.scrollWidth<=el.clientWidth));
        }
        await region.focus();
        assert.ok(await region.evaluate(el=>el===document.activeElement&&el.tabIndex===0));
        if(await region.evaluate(el=>el.scrollWidth>el.clientWidth)){
          await region.evaluate(el=>el.scrollLeft=0);
          await page.keyboard.press('ArrowRight');
          await page.waitForFunction(el=>el.scrollLeft>0,await region.elementHandle(),{timeout:2000});
          await region.evaluate(el=>el.scrollLeft=0);
        }
        assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=document.documentElement.clientWidth));
        if(process.env.CRM_BROWSER_EVIDENCE_DIR){
          await panel.screenshot({path:path.join(process.env.CRM_BROWSER_EVIDENCE_DIR,label+'-'+width+'.jpg'),type:'jpeg',quality:80});
        }
      }
      await page.setViewportSize({width:1440,height:900});
    };
    await report('analytics','analytics',{query:JSON.stringify(requests.compare)});
    const comparison=page.locator('.analytics-comparison');
    assert.match(await comparison.innerText(),/250,000 → 100,000/);
    const groups=page.getByRole('region',{name:'Changes by returned group'});
    assert.match(await groups.innerText(),/\+253\.09%/);
    await inspect('sales',comparison,groups);
    await report('analytics','intelligence',{days:'30'});
    const cohort=page.locator('.analytics-line').filter({hasText:'Repeat subscription rate by cohort month'});
    assert.deepEqual(await cohort.locator('svg text[x="84"]').allTextContents(),['0%','50%','100%']);
    const disclosure=cohort.locator('summary').first();
    await disclosure.focus();await page.keyboard.press('Enter');
    const counts=cohort.locator('.chart-exact-table');
    assert.match(await counts.innerText(),/100% \(1 of 1\)/);
    await inspect('repeat',cohort,counts);
    await report('campaigns','commercial_quote',{query:JSON.stringify(requests.quote)});
    const preflight=page.locator('.campaign-panel').filter({has:page.getByRole('heading',{name:'Audience and operational preflight'})});
    assert.match(await preflight.innerText(),/Observed deliverable/);
    assert.match(await preflight.innerText(),/Launch authorized\s+No/);
    const markers=preflight.getByText('Overlapping operational markers',{exact:true});
    await markers.focus();await page.keyboard.press('Enter');
    assert.ok(await preflight.getByText(/has_unresolved/).first().isVisible());
    await inspect('preflight',preflight,preflight.getByRole('region',{name:'Audience overlap'}));
    const sensitivity=page.getByRole('region',{name:'Offer sensitivity'});
    assert.match(await sensitivity.innerText(),/75\.00%/);
    await inspect('offer',sensitivity.locator('..'),sensitivity);
    console.log('OWNER_DECISION_BROWSER_PASS authenticated sales, cohort and scenario evidence at 1440/768/320/390, keyboard and page width');
    assert.deepEqual(errors,[]);
    console.log('OWNER_ALLOWANCE_UNIT_BROWSER_PASS actual partial and known quantities, converted axes and exact tables, independent byte/second values, narrow and desktop');
    console.log('OWNER_VISUAL_CHART_BROWSER_PASS actual multi-source chart, independent values, applied UTC dates, missing observations, narrow and dark layout');
  } finally {await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
