"""Campaign presentation over the actual authenticated Native/CRM fixture."""
import json
import subprocess
import re
import time
from copy import deepcopy
from html import unescape
from qualify_owner_customers import read_result


def seed_campaign_measurement(app,env,cfg,native_result,sql):
    # The fixture's real admitted dispatch and immutable assignment already
    # share an exact audience. Bind the actual rule start, not a guessed date.
    start=int(sql("SELECT starts_at FROM discounts WHERE id=%d"%native_result["campaign"]).strip())
    measurement=dict(campaign_id="existing-pilot",instance="fixture",
        db=cfg["instances"]["fixture"]["source"]["database"],start=start,
        admission_days=1,primary_endpoint="unique_positive_completed_buy_or_renew",
        scope_server_ids=[2],binding="manual",rule_id=native_result["campaign"],
        broadcast_id=native_result["broadcast"])
    journey=dict(campaign_id="existing-pilot",instance="fixture",
        original_broadcast_id=native_result["broadcast"],rule_id=native_result["campaign"],occurrences=[])
    # Add this fixture binding without replacing the other registered
    # measurements/journeys created by the comprehensive durable suite.
    # Reuse the production validators, lock and row writers on the owned DB.
    php="""require $argv[1].'/src/campaign_journey.php';
    $c=json_decode(file_get_contents($argv[1].'/config/config.json'),true,512,JSON_THROW_ON_ERROR);
    $d=json_decode(stream_get_contents(STDIN),false,512,JSON_THROW_ON_ERROR);
    $db=growthConnect($c['analytics']);$db->begin_transaction();
    try {
        growthOne($db,'SELECT id FROM growth_planning_state WHERE id=1 FOR UPDATE');
        $models=growthMeasurementImportModels($c,$d->measurement);
        growthMeasurementImportCheck($db,$models);
        foreach ($models as $m) growthMeasurementWriteLocked($db,$m);
        [$journeys,$measurements]=growthJourneyImportBind($db,$c,growthJourneyImportModels($c,$d->journey));
        foreach ($journeys as $j) growthJourneyWriteLocked($db,$j);
        if (!$db->commit()) throw new RuntimeException('fixture_measurement_commit_unconfirmed');
    } catch (Throwable $e) {$db->rollback();throw $e;}
    finally {$db->close();}"""
    subprocess.run(["php","-r",php,str(app)],env=env,check=True,capture_output=True,
        input=json.dumps(dict(measurement=dict(format_version=1,measurements=[measurement]),
            journey=dict(format_version=1,journeys=[journey]))),text=True)


def decision_quote():
    """Same synthetic economics for the API, authenticated Owner and Chromium."""
    def arm(rate):
        return dict(conversion_bps=rate,refund_toman=0,provisioning_toman=10,
            traffic_toman=0,payment_fees_toman=0,support_toman=0,other_toman=0,
            service_reward_toman=0,per_assigned_toman=0,new_cash_toman=0)
    scenario=dict(mode="campaign",terms=dict(title="Fixture proposal",type="percent",amount=70,
        priority=100,remaining=100,limit=1,config=dict(routes=["standard"],stack=True)),
        prospective_group=dict(kind="users",ids=[1001]))
    return dict(definition=dict(kind="users",ids=[1001,1003]),request=dict(route="standard",plan_id=7),
        preflight=dict(purpose="marketing"),
        view="summary",scenario=scenario,economics=dict(ordinary=arm(2000),offer=arm(5000),no_action=arm(1000),
            fixed_incremental_toman=5,capacity_conversions=1,observation_days=7,
            evidence_ref="synthetic-assumptions",offer_conversion_bps=[0,3000,7500]))


def qualify_campaign_views(web,cookie,token,api,native_result):
    base=dict(csrf=token,instance="fixture",method="POST",web_action="run_request")
    def request(q,subaction=None,extra=None):
        route=dict(view="campaigns",command="campaign_operations",subaction=subaction or q["operation"])
        form=dict(base,command="campaign_operations",body=json.dumps(q),**(extra or {}))
        body=web(route,form,cookie)[1]
        return read_result(body),body
    def read(command,**params):
        body=web(dict(view="campaigns",command=command),
                 dict(csrf=token,web_action="run_request",instance="fixture",method="GET",command=command,**params),cookie)[1]
        return read_result(body),body
    def eq(q,r):
        expected=api("campaign_operations","fixture",method="POST",body=q)
        assert r==expected,(q,r,expected)
    for mode in ("campaign","coupon","gift","topup","segment","broadcast","dispatch","drafts"):
        q=dict(operation="list",mode=mode)
        form={"web_action":"run_workspace","csrf":token,"instance":"fixture","library_filters":"1",
              "form_complete":"1","ws[mode]":json.dumps(mode)}
        body=web(dict(view="campaigns",command="campaign_operations",subaction="list"),form,cookie)[1]
        r=read_result(body)
        assert r["ok"] and r["list"]["mode"]==mode,(mode,r)
        eq(q,r)
        assert 'class="campaign-panel campaign-library"' in body
    for mode,id_key in (("campaign","campaign"),("coupon","coupon"),("gift","gift"),("topup","topup"),
                        ("segment","segment"),("broadcast","automation"),("dispatch","broadcast"),
                        ("broadcast","service_rule"),("dispatch","service_dispatch")):
        q=dict(operation="detail",mode=mode,id=native_result[id_key])
        r,body=request(q)
        assert r["ok"] and "campaign-detail-heading" in body,(q,r)
        eq(q,r)
        if mode in ("broadcast","dispatch"):
            purpose="service" if id_key.startswith("service_") else "marketing"
            authoritative=r["detail"]["template_detail"] if mode=="broadcast" else r["detail"]
            assert authoritative["purpose"]==purpose,(q,r)
            assert f'<dt>Delivery purpose</dt><dd><span class="value">{purpose}</span></dd>' in body,(q,body[-1800:])
    print("OWNER_CAMPAIGN_PURPOSE_PASS actual marketing/service automation and direct dispatch evidence",flush=True)
    for kind,id_key in (("promotion","campaign"),("promotion","gift"),("rule","automation"),("dispatch","broadcast")):
        q=dict(operation="report",kind=kind,id=native_result[id_key])
        r,body=request(q)
        assert r["ok"] and "Native "+kind.capitalize()+" report" in body,(q,r)
        eq(q,r)
    # A long literal search remains in the POST form, never its action URL.
    search="CRM fixture reviewed cohort"
    q=dict(operation="list",mode="segment",search=search,archived=False)
    r,body=request(q)
    assert r["ok"] and r["list"]["items"],r
    assert search in body
    ctx=json.dumps(dict(instance="fixture",query=q))
    r,body=request(dict(operation="detail",mode="segment",id=native_result["segment"]),extra={"campaign_return":ctx})
    assert "← Campaign library" in body
    assert not any("campaign_return=" in unescape(a) for a in re.findall(r'action="([^"]+)"',body))
    r,body=request(q)
    eq(q,r)
    # Verify new result columns against the authoritative Native response.
    dimensions=["offer_outcome","ordinary_final_price_toman","ordinary_unlimited_volume"]
    query=dict(requests=[dict(customer_id=1001,route="standard",plan_id=7)],view="distribution",group_by=dimensions)
    r,body=read("commercial_quote",query=json.dumps(query))
    expected=api("commercial_quote","fixture",extra_query={"query":json.dumps(query)})
    assert r["ok"] and expected["ok"],(r,expected)
    assert r["quote"]["distribution_dimensions"]==dimensions
    assert r["quote"]["page"]["rows"]==expected["quote"]["page"]["rows"]
    assert r["quote"]["page"]["rows_sha256"]==expected["quote"]["page"]["rows_sha256"]
    headers=["Prospective offer outcome","Ordinary final price (Toman)","Ordinary unlimited volume","Requests"]
    assert all(h+"</th>" in body for h in headers),headers
    assert [body.index(h+"</th>") for h in headers]==sorted(body.index(h+"</th>") for h in headers)
    assert "Exact record" in body and "Unknown / not available" in body
    assert "Applied request" in body and "View: distribution</li>" in body and "Requests: 1 entry</li>" in body

    heading="Audience and operational preflight"
    assert heading not in body
    def preflight(q,arms):
        query=json.dumps(q)
        r,body=read("commercial_quote",query=query)
        expected=api("commercial_quote","fixture",extra_query={"query":query})
        assert r["ok"] and expected["ok"],(r,expected)
        p=r["quote"]["preflight"]
        # Independent reads can cross a second. Preserve both exact receipts.
        def comparable(value):
            return dict(value,scope={k:v for k,v in value["scope"].items() if k!="as_of"})
        assert comparable(p)==comparable(expected["quote"]["preflight"])
        assert not p["launch_authorized"] and not p["scope"]["membership_frozen"]
        assert heading in body and "Deliverable quote and reward coverage" in body
        assert "Overlapping operational markers" in body and "Observed delivery preferences are not launch clearance" in body
        evidence=re.findall(r'<summary>Quote statuses and reasons</summary><pre>(.*?)</pre>',body,re.S)
        assert [json.loads(unescape(item)) for item in evidence]==[
            dict(statuses=p["deliverable_quote_statuses"][arm],reasons=p["deliverable_quote_reasons"][arm])
            for arm in arms]
        return r,body,expected
    ordinary=dict(definition=dict(kind="users",ids=[1001,1002]),request=dict(route="standard",plan_id=7),
                  preflight=dict(purpose="marketing"))
    r,body,_=preflight(ordinary,["ordinary"])
    scope=r["quote"]["preflight"]["scope"]
    assert scope["observed_members"]["count"]==2 and scope["observed_deliverable"]["count"]==1,scope
    assert "Economic alternatives</h2>" not in body
    r,body,expected=preflight(decision_quote(),["ordinary","prospective"])
    print("OWNER_QUOTE_PREFLIGHT_PASS optional typed scope, consent, one/two arms and exact status parity",flush=True)
    e=r["quote"]["economic_comparison"]
    assert e==expected["quote"]["economic_comparison"] and not e["launch_authorized"],e
    assert e["paired_requests"]==2 and e["break_even"]["direction"]=="at_least",e
    rate=e["break_even"]["feasible_integer_bps"]
    assert rate==3000 and "At least 30.00% (3,000 bps)" in body
    assert '<td>77.5</td><td>+49.5</td><td>+63.5</td><td>-0.5</td>' in body
    assert '<th scope="row">75.00%</th><td>1.5</td>' in body and '<td>-0.5</td>' in body
    assert "Break-even, sensitivity and assumptions" in body and "No capacity is reserved" in body
    print("OWNER_SENSITIVITY_PASS paired Native quote, threshold, headroom, exact API parity",flush=True)

    # Read-only selection reuse: the import route must not run a report.
    selection=dict(operation="select",selection=dict(kind="customer_ids",customer_ids=[1001]))
    r,body=request(selection)
    assert r["ok"],r
    handle=r["selection"]
    imports=[json.loads(unescape(v)) for v in re.findall(r'name="import" value="([^"]+)"',body)]
    imported=next(v for v in imports if v["command"]=="audience_preview")
    assert imported["query"]["selection"]==handle and imported["instance"]=="fixture"
    route=dict(view="campaigns",command="audience_preview",variant="1",instance="fixture")
    form=web(route,{"csrf":token,"web_action":"import_request","import":json.dumps(imported)},cookie)[1]
    assert '<summary>Response JSON</summary>' not in form
    field=re.search(r'<textarea name="ws\[selection\]"[^>]*>(.*?)</textarea>',form,re.S)
    assert field and json.loads(unescape(field.group(1)))==handle
    form=web(route,{"csrf":token,"web_action":"run_workspace","form_complete":"1","instance":"fixture",
                   "ws[selection]":json.dumps(handle),"ws[purpose]":'"marketing"'},cookie)[1]
    observed=read_result(form)
    expected=api("audience_preview","fixture",extra_query={"query":json.dumps(dict(selection=handle,purpose="marketing"))})
    assert observed["ok"] and expected["ok"]
    # Sequential read-only snapshots may cross a wall-clock second.
    # Compare every semantic scope field, and check cutoff separately.
    left,right=observed["scope"],expected["scope"]
    assert 0 < left["as_of"] <= right["as_of"],(left["as_of"],right["as_of"])
    assert {k:v for k,v in left.items() if k!="as_of"}=={k:v for k,v in right.items() if k!="as_of"},(left,right)
    assert observed["selection"]["membership_sha256"]==handle["membership_sha256"]
    # The same selection can be imported into the quote template, completed
    # in the guided form, and submitted with the original exact handle.
    quote_import=next(v for v in imports if v["command"]=="commercial_quote")
    assert quote_import["query"]["selection"]==handle and quote_import["instance"]=="fixture"
    quote_route=dict(view="campaigns",command="commercial_quote",variant="2",instance="fixture")
    form=web(quote_route,{"csrf":token,"web_action":"import_request","import":json.dumps(quote_import)},cookie)[1]
    assert '<summary>Response JSON</summary>' not in form
    field=re.search(r'<textarea name="ws\[selection\]"[^>]*>(.*?)</textarea>',form,re.S)
    assert field and json.loads(unescape(field.group(1)))==handle
    assert 'name="ws[request][variant]"' in form
    quote_fields={"csrf":token,"web_action":"run_workspace","form_complete":"1","instance":"fixture",
                  "ws[selection]":json.dumps(handle),"ws[request][variant]":"0",
                  "ws[request][choices][0][route]":'"standard"',"ws[request][choices][0][plan_id]":"7",
                  "ws[view]":'"distribution"',"ws[group_by][]":'"offer_outcome"'}
    body=web(quote_route,quote_fields,cookie)[1]
    quoted=read_result(body)
    expected=api("commercial_quote","fixture",extra_query={"query":json.dumps(dict(selection=handle,request=dict(route="standard",plan_id=7),view="distribution",group_by=["offer_outcome"]))})
    assert quoted["ok"] and expected["ok"],(quoted,expected)
    assert quoted["quote"]["page"]["rows"]==expected["quote"]["page"]["rows"]
    assert quoted["quote"]["page"]["rows_sha256"]==expected["quote"]["page"]["rows_sha256"]
    assert quoted["selection"]["membership_sha256"]==handle["membership_sha256"]
    assert "Selection: Specified</li>" in body and "Prospective offer outcome</th>" in body
    stale=dict(handle,membership_sha256="0"*64)
    refused=read_result(web(quote_route,dict(quote_fields,**{"ws[selection]":json.dumps(stale)}),cookie)[1])
    assert not refused["ok"] and refused["error"]["code"]=="selection_membership_changed",refused
    print("OWNER_QUOTE_SELECTION_PRESENTATION_PASS exact group columns, read-only selection imports, both guided consumers and stale digest rejection",flush=True)
    for command,heading in (("measurements","Registered measurements"),("outcomes","Fixed-arm comparison"),
                            ("campaign_journey","Actual registered occurrences"),("experiment_review","Fixed-arm comparison")):
        params={"campaign":"existing-pilot"}
        if command!="measurements": params["days"]="1"
        r,body=read(command,**params)
        assert r["campaigns"] and heading in body,(command,r,body[-1600:])
        assert r["campaigns"][0]["campaign_id"]=="existing-pilot"
        assert "Campaign: existing-pilot</li>" in body
        if command!="measurements": assert "Days: 1</li>" in body
        assert r["campaigns"][0]["measurement_status"]==("registered" if command=="measurements" else "reported"),(command,r)
        if command=="measurements":
            registered=r["campaigns"][0]
        elif command=="experiment_review":
            detail=r["campaigns"][0]["outcome"]
    combined,body=read("experiment_review",days="1",campaign="existing-pilot",query='{"view":"learning"}')
    assert combined["view"]=="learning" and combined["campaigns"][0]["campaign_id"]=="existing-pilot"
    assert "Campaign: existing-pilot</li>" in body and "Days: 1</li>" in body and "View: learning</li>" in body
    # Exercise genuinely different snapshots of an open observation window.
    # The fixture's immutable assignment and Native source have no writers
    # between these reads; the exclusive cutoff alone may advance.
    time.sleep(1.1)
    expected=api("experiment_review","fixture",extra_query={"days":"1","campaign":"existing-pilot","query":'{"view":"learning"}'})
    measurement=registered["measurement"]
    context={k:v for k,v in measurement.items() if k not in ("campaign_id","instance","db")}
    assert context["scope_server_ids"]==[2] and context["admission_days"]==1
    assert context["primary_endpoint"]=="unique_positive_completed_buy_or_renew"
    assert (context["binding"],context["rule_id"],context["broadcast_id"])==("manual",native_result["campaign"],native_result["broadcast"])
    assert registered["assigned"]=={"treatment":2,"control":2}
    assert re.fullmatch(r"[a-f0-9]{64}",detail["assignment_sha256"])
    start=context["start"]
    horizon_end=start+86400
    admission_end=start+context["admission_days"]*86400
    def checked_primary(result):
        assert result["ok"] and result["view"]=="learning" and result["observation_days"]==1,result
        assert len(result["campaigns"])==1,result
        row=result["campaigns"][0]
        assert row["campaign_id"]=="existing-pilot" and row["instance"]=="fixture",row
        assert row["context"]==context and row["assigned"]==registered["assigned"],row
        assert row["protected"]==registered["protected"] and row["measurement_status"]=="reported",row
        assert row["assignment_sha256"]==detail["assignment_sha256"] and row["observation_days"]==1,row
        cutoff=row["observed_at"]
        assert type(cutoff) is int and start<=cutoff<horizon_end and row["status"]=="WINDOW_OPEN",row
        primary=deepcopy(row["primary"])
        for arm in ("treatment","control"):
            assert primary["arms"][arm]["assigned"]==registered["assigned"][arm],(arm,primary)
            follow=primary["arms"][arm]["post_admission_followup"]
            end=min(cutoff,horizon_end)
            assert follow["window_start"]==admission_end and follow["window_end_exclusive"]==end,(arm,cutoff,follow)
            assert follow["observed"] is (end>admission_end),(arm,cutoff,follow)
            # Remove only the independently verified, time-varying boundary;
            # every other primary field (including all monetary/coverage facts)
            # must still agree exactly.
            del follow["window_end_exclusive"]
        return cutoff,primary
    left,left_primary=checked_primary(combined)
    right,right_primary=checked_primary(expected)
    assert left<right,(left,right)
    assert left_primary==right_primary,(left_primary,right_primary)
    assert combined["complete"]==expected["complete"]
    print("OWNER_CAMPAIGN_OPEN_WINDOW_PARITY_PASS",json.dumps(dict(observed_at=[left,right],start=start,
        horizon_end=horizon_end,assignment_sha256=detail["assignment_sha256"])),flush=True)
    print("OWNER_CAMPAIGN_VIEWS_PASS eight Native libraries, nine details, four reports, combined transport/query scope, scoped return, actual fixed-arm and journey evidence",flush=True)


def qualify_campaign_comparisons(work,env,app,cfg,api,source_digest,peer_digest):
    """Actual independent Native observations and browser presentation.

    Add only test-owned CRM bindings after ordinary qualification. Deliberate
    overlap is between campaigns, never within an immutable assignment.
    """
    import copy
    import os
    import time
    from qualify_growth_api import configure_principal
    from qualify_owner_browser import owner_browser_bridge,run_browser_fixture
    runtime=os.environ.get("CRM_BROWSER_RUNTIME")
    if not runtime:
        return
    config=app/"config/config.json"
    original=config.read_bytes()
    expanded=copy.deepcopy(cfg)
    expanded["owner_web"]["instances"]["peer"]={}
    token="synthetic-owner-comparison-read"
    configure_principal(expanded,token,"comparison-fixture-reader",("read",),{"fixture":{},"peer":{}})
    cases=[
        dict(campaign_id="owner-comparison-overlap",instance="fixture",treatment=[1001],control=[1003]),
        dict(campaign_id="owner-comparison-peer",instance="peer",treatment=[1001],control=[]),
        dict(campaign_id="owner-comparison-unregistered",instance="fixture",treatment=[1001,1002],control=[1003]),
        dict(campaign_id="owner-comparison-broken",instance="peer",treatment=[1001],control=[9001]),
    ]
    now=int(time.time())
    measures=[]
    for i,r in enumerate(cases):
        if i==2:
            continue
        m=dict(campaign_id=r["campaign_id"],instance=r["instance"],db=cfg["instances"][r["instance"]]["source"]["database"],
               start=now-(5+i)*86400,admission_days=1+i,primary_endpoint="unique_positive_completed_buy" if i==0 else "unique_positive_completed_buy_or_renew",
               scope_server_ids=[2] if i==0 else None,binding="unbound")
        if i==3:
            m.update(binding="manual",rule_id=987654321,broadcast_id=987654321)
        measures.append(m)
    php=r"""require $argv[1].'/src/measurements.php';require_once $argv[1].'/src/planning.php';
    $c=json_decode(file_get_contents($argv[1].'/config/config.json'),true,512,JSON_THROW_ON_ERROR);
    $d=json_decode(stream_get_contents(STDIN),false,512,JSON_THROW_ON_ERROR);
    $db=growthConnect($c['analytics']);$db->begin_transaction();
    try {
        growthOne($db,'SELECT id FROM growth_planning_state WHERE id=1 FOR UPDATE');
        if ($d->action==='seed') {
            growthValidatePlanningPolicy($c,(object)['format_version'=>1,'reservations'=>$d->cases]);
            foreach ($d->cases as $r) {
                if (growthReservationRecord($db,$r->campaign_id)!==null) throw new RuntimeException('comparison_fixture_collision');
                growthReservationWriteLocked($db,$r);
            }
            $models=growthMeasurementImportModels($c,(object)['format_version'=>1,'measurements'=>$d->measures]);
            growthMeasurementImportCheck($db,$models);
            foreach ($models as $m) growthMeasurementWriteLocked($db,$m);
        } else {
            foreach ($d->cases as $r) {
                $old=growthReservationRecord($db,$r->campaign_id);
                if ($old===null||$old['instance']!==$r->instance||$old['arms']!==['treatment'=>$r->treatment,'control'=>$r->control])
                    throw new RuntimeException('comparison_fixture_identity_changed');
                $key=hash('sha256',$r->campaign_id);
                foreach (['growth_campaign_measurement','growth_campaign_arm','growth_campaign_reservation'] as $table)
                    growthPlanningExecute($db,'DELETE FROM '.$table.' WHERE campaign_key=?','s',[$key]);
            }
        }
        if (!$db->commit()) throw new RuntimeException('comparison_fixture_commit');
    } catch(Throwable $e) {$db->rollback();throw $e;} finally {$db->close();}"""
    def registry(action):
        subprocess.run(["php","-r",php,str(app)],input=json.dumps(dict(action=action,cases=cases,measures=measures)),
                       env=env,text=True,capture_output=True,check=True,timeout=20)
    def read(command="experiment_review",instance=None,days="3",learning=True):
        params={"days":days}
        if learning and command=="experiment_review":
            params["query"]=json.dumps({"view":"learning"})
        return api(command,instance,auth=token,extra_query=params)
    def project(row):
        o=row.get("outcome") or {}
        m=row.get("measurement") or row.get("context") or {}
        c=row.get("comparison") or row.get("primary") or {}
        endpoint=o.get("primary_endpoint") or c.get("primary_endpoint") or m.get("primary_endpoint")
        field={"unique_positive_completed_buy":"unique_positive_buy","unique_positive_completed_buy_or_renew":"unique_positive_completed"}.get(endpoint)
        arms=c.get("arms") or o.get("arms") or {}
        return dict(campaign=row["campaign_id"],instance=row["instance"],endpoint=endpoint,
                    start=o.get("start",m.get("start")),days=o.get("window_days",row.get("observation_days")),
                    admission=m.get("admission_days"),status=row["measurement_status"],
                    arms={arm:dict(assigned=(arms.get(arm) or {}).get("assigned",row["assigned"].get(arm)),
                                   observed=(arms.get(arm) or {}).get("observed_primary",(arms.get(arm) or {}).get(field)),
                                   rate=(arms.get(arm) or {}).get("rate")) for arm in ("treatment","control")},
                    delta=c.get("observed_difference_pp",o.get("incremental_rate_pp")),
                    error=any(row.get(k) is not None for k in ("error","comparison_error","journey_error","long_value_error")),
                    warnings=c.get("warnings",[]))
    before=source_digest(),peer_digest()
    seeded=False
    try:
        config.write_text(json.dumps(expanded))
        empty=read(instance="peer")
        if empty["ok"] and not empty["campaigns"]:
            with owner_browser_bridge(work,env,app) as base:
                run_browser_fixture(runtime,"owner_campaign_comparison_browser.cjs",base,json.dumps(dict(mode="empty",instance="peer",days="3")))
        registry("seed")
        seeded=True
        for command,learning in (("experiment_review",True),("experiment_review",False),("outcomes",False),("campaign_journey",False)):
            observed=read(command=command,learning=learning)
            assert not observed["complete"],observed
            by_id={r["campaign_id"]:r for r in observed["campaigns"]}
            for case in cases:
                row=by_id[case["campaign_id"]]
                assert row["instance"]==case["instance"] and row["assigned"]=={a:len(case[a]) for a in ("treatment","control")},row
            assert by_id[cases[0]["campaign_id"]]["measurement_status"]=="reported",by_id[cases[0]["campaign_id"]]
            assert by_id[cases[1]["campaign_id"]]["measurement_status"]=="reported",by_id[cases[1]["campaign_id"]]
            assert by_id[cases[2]["campaign_id"]]["measurement_status"]=="not_registered"
            assert by_id[cases[3]["campaign_id"]]["measurement_status"]=="error",by_id[cases[3]["campaign_id"]]
            if command=="campaign_journey":
                # Actual journey result has its own separate occurrence grain.
                expected=[]
                for row in observed["campaigns"]:
                    a=((row.get("outcome") or {}).get("journey") or {}).get("aggregate") or {}
                    expected.append(dict(campaign=row["campaign_id"],instance=row["instance"],counts=[a.get(k) for k in ("registered_occurrences","reported_occurrences","measurable_occurrences")]))
            else:
                expected=[project(row) for row in observed["campaigns"]]
                if command=="experiment_review":
                    peer=next(r for r in expected if r["campaign"]==cases[1]["campaign_id"])
                    assert peer["arms"]["control"]["assigned"]==0 and peer["arms"]["control"]["rate"] is None,peer
                    unregistered=next(r for r in expected if r["campaign"]==cases[2]["campaign_id"])
                    assert unregistered["arms"]["treatment"]==dict(assigned=2,observed=None,rate=None),unregistered
            with owner_browser_bridge(work,env,app) as base:
                run_browser_fixture(runtime,"owner_campaign_comparison_browser.cjs",base,json.dumps(dict(mode="comparison",command=command,learning=learning,days="3",rows=expected,ok=observed["ok"],complete=observed["complete"])))
        print("OWNER_CAMPAIGN_COMPARISONS_PASS actual independent source reports, overlapping assignments, differing endpoints/windows, empty and missing arm evidence, keyboard disclosures, tablet and API parity",flush=True)
    finally:
        try:
            if seeded:
                registry("remove")
        finally:
            config.write_bytes(original)
    assert before==(source_digest(),peer_digest()),"comparison reads changed Native source"
