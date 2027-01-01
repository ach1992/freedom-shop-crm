"""Analytics presentation parity over actual authenticated Native/CRM reads."""
import json
import time
from qualify_owner_customers import read_result


def qualify_analytics_views(web,cookie,token,api):
    route=dict(view="analytics",command="analytics")
    base=dict(csrf=token,instance="fixture",method="GET",web_action="run_request")
    def read(command,q=None,**params):
        fields=dict(base,command=command,**params)
        if q is not None:
            fields["query"]=json.dumps(q)
        body=web(dict(route,command=command),fields,cookie)[1]
        return read_result(body),body
    def observed(q):
        got,body=read("analytics",q)
        assert got["ok"],got
        expected=api("analytics","fixture",extra_query={"query":json.dumps(q)})
        assert expected["ok"],expected
        a=got["instances"]["fixture"]["analytics"]
        b=expected["instances"]["fixture"]["analytics"]
        for k in ("page","coverage","matched_observations","result_sha256","comparison"):
            assert a.get(k)==b.get(k),(q,k,a.get(k),b.get(k))
        assert "Report results" in body and 'class="result-panel"' not in body
        return a,body
    initial=web(route,cookie=cookie)[1]
    assert "No report has been run yet" in initial and '<summary>Response JSON</summary>' not in initial
    end=int(time.time())-1
    start=end-60*86400
    common=dict(start=start,end_exclusive=end,timezone="UTC")
    imported_query=dict(common,dataset="purchase_events",mode="aggregate",group_by=["day"],metrics=["net_toman"])
    imported=dict(command="analytics",method="GET",instance="fixture",query=imported_query)
    configured=web(route,dict(csrf=token,web_action="import_request",**{"import":json.dumps(imported)}),cookie)[1]
    assert "Configured request · not run" in configured and "Applied request · edit request" not in configured
    assert '<summary>Response JSON</summary>' not in configured and "No report has been run yet" in configured
    assert "Source instance: fixture" in configured and "Dataset: purchase_events" in configured
    _,executed=observed(imported_query)
    assert "Applied request · edit request" in executed and "Configured request · not run" not in executed
    failed=web(route,dict(base,command="analytics",query=json.dumps(dict(imported_query,end_exclusive=start))),cookie)[1]
    assert "Request not completed · no result" in failed and "No report was returned for this request" in failed
    assert '<summary>Response JSON</summary>' not in failed
    for dataset in ("purchase_events","purchase_sequences","checkout_intents","payment_attempts","service_operations","promotion_redemptions"):
        for mode in ("aggregate","rows"):
            observed(dict(common,dataset=dataset,mode=mode))
    q=dict(common,dataset="purchase_events",mode="aggregate",group_by=["day"],metrics=["net_toman","positive_events"],limit=1)
    a,body=observed(q)
    assert a["page"]["next_offset"] is not None and "Next page" in body
    a2,_=observed(dict(q,offset=a["page"]["next_offset"],expected_result_sha256=a["result_sha256"]))
    assert a2["result_sha256"]==a["result_sha256"] and a2["page"]["rows"]!=a["page"]["rows"]
    drift,body=read("analytics",dict(q,expected_result_sha256="0"*64))
    assert not drift["ok"] and "analytics_result_changed" in body and "Restart report" in body
    assert "Requested scope · incomplete or failed result" in body
    assert "Report results</h3>" not in body
    comparison=dict(common,dataset="purchase_events",mode="aggregate",group_by=["route"],
        metrics=["net_toman"],compare_to=dict(start=start-60*86400,end_exclusive=start))
    a,body=observed(comparison)
    assert a["comparison"] and "Comparison window" in body
    for command,heading in (("intelligence","Registration cohorts"),("purchased_volume","Exact allowance by window"),("catalogue","Stored Native plans")):
        got,body=read(command)
        assert got["ok"],got
        assert heading in body and 'class="result-panel"' not in body,(command,body[-1800:])
        expected=api(command,"fixture")
        assert expected["ok"],expected
        a=got["instances"]["fixture"];b=expected["instances"]["fixture"]
        if command=="catalogue":
            assert a["page"]==b["page"]
        elif command=="intelligence":
            assert a["intelligence"]==b["intelligence"]
        else:
            # Source cutoffs differ by seconds; verify exact returned evidence
            # under the same explicit observation end below.
            q=dict(days=[30],end_exclusive=end)
            got,body=read(command,q)
            expected=api(command,"fixture",extra_query={"query":json.dumps(q)})
            assert got["ok"] and expected["ok"],(got,expected)
            assert got["instances"]["fixture"]["periods"]==expected["instances"]["fixture"]["periods"]
    # Expected values are independent of the response: the fixture seeds
    # one retained purchase 40 days ago (250000) and a repeat 12 days
    # ago (123456). Exercise the same typed form as the actual Owner.
    guided=dict(csrf=token,instance="fixture",web_action="run_workspace",form_complete="1")
    for days,net,count in ((7,0,0),(30,123456,1),(60,373456,2)):
        body=web(dict(route,command="purchased_volume"),dict(guided,**{
            "ws[days][lines]":str(days),"ws[end_exclusive]":str(end)}),cookie)[1]
        got=read_result(body)
        assert got["ok"],got
        periods=got["instances"]["fixture"]["periods"]
        expected=api("purchased_volume","fixture",extra_query={"query":json.dumps(dict(days=[days],end_exclusive=end))})
        assert periods==expected["instances"]["fixture"]["periods"],got
        assert len(periods)==1 and periods[0]["days"]==days,periods
        p=periods[0]; w=p["current"]; total=w["total"]
        assert w["start"]==end-days*86400 and w["end_exclusive"]==end,w
        assert p["previous"]["end_exclusive"]==w["start"],p
        assert (total["retained_positive_service_net_toman"],total["positive_events"])==(net,count),total
        assert f'{days} days · Current</h3>' in body
        assert f'Retained service net (Toman)</span><strong>{net:,}</strong>' in body
        assert f'Positive events</span><strong>{count}</strong>' in body
    monthly=None
    for days,mature,repeat,net in ((7,1,0,250000),(30,1,1,373456),(90,0,0,0)):
        body=web(dict(route,command="intelligence"),dict(guided,days=str(days)),cookie)[1]
        got=read_result(body)
        expected=api("intelligence","fixture",extra_query={"days":str(days)})
        assert got["ok"] and got["cohort_days"]==[days],got
        data=got["instances"]["fixture"]["intelligence"]
        assert data==expected["instances"]["fixture"]["intelligence"],data
        windows=[w for row in data["first_buy_cohorts"] for w in row["windows"]]
        assert windows and all(w["days"]==days for w in windows),windows
        assert tuple(sum(w[k] for w in windows) for k in (
            "mature_buyers","observed_repeat_subscription","retained_positive_service_net_toman"))==(mature,repeat,net),windows
        if not mature: assert all(w["observed_repeat_rate"] is None for w in windows),windows
        if monthly is None:monthly=data["monthly_sales"]
        else:assert data["monthly_sales"]==monthly,data
        assert f'Applied follow-up: {days} days' in body and 'All retained months, independent of cohort follow-up days' in body
        assert f'{repeat} of {mature} mature eligible accounts' in body
        section=body.split('First observed BUY cohorts</h3>',1)[1].split('</section>',1)[0]
        assert "Repeat subscription rate by cohort month (%)" in section
        if mature:
            assert f"{100*repeat}% ({repeat} of 1)" in section and "Rates and exact counts" in section
        else:
            assert "No mature rate available" in section and "Rates and exact counts" not in section
    print("OWNER_ANALYTICS_WINDOW_PASS typed Owner form, independent expected window totals and maturity, exact API parity, visible applied horizons",flush=True)
    print("OWNER_ANALYTICS_NATIVE_PASS 12 dataset/mode reads, continuation, drift, comparison and three evidence workspaces",flush=True)


def qualify_decision_workspaces(web,cookie,token,api):
    end=int(time.time())-1
    route=dict(view="opportunities",command="decision_intelligence")
    guided=dict(csrf=token,instance="fixture",web_action="run_workspace",form_complete="1")
    for days,net in ((7,0),(30,123456),(60,373456)):
        query=dict(days=days,end_exclusive=end,view="ranked")
        body=web(route,dict(guided,**{"ws[days]":str(days),"ws[end_exclusive]":str(end),"ws[view]":'"ranked"'}),cookie)[1]
        got=read_result(body)
        expected=api("decision_intelligence","fixture",extra_query={"query":json.dumps(query)})
        assert got["ok"] and expected["ok"],(got,expected)
        assert got["query"]==expected["query"]
        source=got["instances"]["fixture"];data=source["decision"]
        assert data["population"]==expected["instances"]["fixture"]["decision"]["population"]
        assert data["population"]["current_observed_net_toman"]==net,data["population"]
        assert source["periods"][0]["current"]["start"]==end-days*86400
        assert "<details><summary>Retention · " in body and "Estimated next purchase" in body and "Suggested review" in body
        assert sum(data["retention_counts"].values())==data["population"]["current_accounts"]
        assert "Applied observation scope" in body and "Previous:" in body
        assert "Applied request" in body and f"Days: {days}</li>" in body and "View: ranked</li>" in body
        assert f'Current observed net (Toman)</h2>' in body and f'class="overview-number">{net:,}</strong>' in body
    for command,heading in (("planning","Registered proposals and conflicts"),("opportunities","Review by task")):
        body=web(dict(route,command=command),guided,cookie)[1]
        result=read_result(body);expected=api(command,"fixture")
        assert result["ok"] and expected["ok"],(command,result,expected)
        source=result["instances"]["fixture"];other=expected["instances"]["fixture"]
        for key in ("inventory","profiles","proposals"):
            assert source[key]==other[key],(command,key,source[key],other[key])
        assert heading in body and "Source cutoff" in body
        if command=="opportunities":
            assert source["opportunity_signals"]==other["opportunity_signals"]
            assert '>Winback review</button>' in body
            assert 'not the exact membership of the discovery count' in body
    print("OWNER_DECISION_WORKSPACES_PASS known independent time-window net, applied boundaries, typed API parity, planning and grouped task reviews",flush=True)


def qualify_visual_reports(work,env,app,web,cookie,token,api,sql,cfg,save):
    """Known independent Native observations on both sides of date boundaries.
    Use the authenticated actual UI, not a replacement renderer or fake API.
    Restore fixture data and authorization before the ordinary regression."""
    import copy
    import os
    import re
    from html import unescape
    from qualify_growth_api import configure_principal,TOKEN
    from qualify_owner_browser import owner_browser_bridge,run_browser_fixture
    main=cfg["instances"]["fixture"]["source"]["database"]
    peer=cfg["instances"]["peer"]["source"]["database"]
    end=int(time.time())//86400*86400
    stamp=end-3*86400+3600
    keys=("owner-visual-main-addon","owner-visual-peer-buy")
    # Add exactly one known distinct route in the existing main source and
    # a peer observation with the SAME customer ID; do not deduplicate.
    def seed(schema,key,kind,value):
        duration=7 if kind=="BUY_SUB" else 0
        sql(f"INSERT INTO pays(hash_id,user_id,type,plan_id,server_id,price,request_date,state,volume,day,payid,description) VALUES('{key}',1001,'{kind}',7,2,{value},{stamp},'approved',3,{duration},'fixture','fixture')",schema)
    expanded=copy.deepcopy(cfg)
    expanded["owner_web"]["instances"]["peer"]={}
    configure_principal(expanded,TOKEN,"preparer",("read","maintain","coordinate"),expanded["owner_web"]["instances"])
    q=dict(dataset="purchase_events",mode="aggregate",start=end-30*86400,end_exclusive=end,timezone="UTC",group_by=["day"],metrics=["net_toman","positive_events"],limit=30)
    route=dict(view="analytics",command="analytics")
    form=dict(csrf=token,command="analytics",method="GET",web_action="run_request")
    def read(query,instance=None):
        fields=dict(form,query=json.dumps(query))
        if instance:fields["instance"]=instance
        body=web(route,fields,cookie)[1]
        got=read_result(body)
        expected=api("analytics",instance,extra_query={"query":json.dumps(query)})
        assert got["ok"] and expected["ok"],(got,expected)
        for name,source in got["instances"].items():
            a=source["analytics"];b=expected["instances"][name]["analytics"]
            assert a["page"]==b["page"] and a["result_sha256"]==b["result_sha256"],(name,a,b)
            assert a.get("comparison")==b.get("comparison"),(name,a,b)
        return got,body
    try:
        seed(main,keys[0],"INCREASE_VOLUME_1",76544)
        seed(peer,keys[1],"BUY_SUB",51000)
        save(expanded)
        got,body=read(q)
        assert set(got["instances"])=={"fixture","peer"},got
        sums={k:sum(r["metrics"]["net_toman"] for r in v["analytics"]["page"]["rows"]) for k,v in got["instances"].items()}
        assert sums=={"fixture":200000,"peer":51000},sums
        assert "Retained service net by source (Toman)" in body and "51,000" in body and "76,544" in body
        routes=dict(q,group_by=["route"])
        got,body=read(routes,"fixture")
        values={r["dimensions"]["route"]:r["metrics"]["net_toman"] for r in got["instances"]["fixture"]["analytics"]["page"]["rows"]}
        assert values=={"buy":123456,"volume":76544},values
        assert 'class="chart-donut"' in body and "61.7%" in body and "38.3%" in body,body[-2500:]
        got,body=read(dict(routes,limit=1),"fixture")
        assert 'class="chart-donut"' not in body and "Returned page only" in body
        grouped=dict(q,group_by=["day","route"])
        got,body=read(grouped,"fixture")
        assert 'class="analytics-point chart-series-0"' in body and 'class="analytics-point chart-series-1"' in body
        prev=dict(q,start=end-60*86400,end_exclusive=end-30*86400)
        got,body=read(dict(q,compare_to=dict(start=prev["start"],end_exclusive=prev["end_exclusive"])),"fixture")
        assert "Actual calendar dates in each window" in body and 'class="analytics-point chart-series-1"' in body
        compare=dict(routes,metrics=["net_toman","positive_events","distinct_known_accounts"],limit=1,
            compare_to=dict(start=prev["start"],end_exclusive=prev["end_exclusive"]))
        for offset,share in enumerate(("+253.09%","-153.09%")):
            request=dict(compare,offset=offset)
            got,body=read(request,"fixture")
            data=got["instances"]["fixture"]["analytics"]
            assert data["page"]["total"]==2 and data["page"]["returned"]==1
            assert data["comparison"]["additive_totals"]["net_toman"]==dict(current=200000,previous=250000,absolute=-50000,relative=-0.2)
            assert all(v in body for v in ("-50,000","-20%","250,000 → 100,000","+250,000","-300,000",share,
                "Distinct known accounts · Observed","Distinct known accounts · Exact","Not additive","Exact record")),body[-1800:]
        print("OWNER_SALES_EFFECTS_PASS identical full-scope breakdown across two pages, signed shares",flush=True)
        # Exact GET route uses the same authorized Native dispatcher. Only
        # explicit trend requests execute the extra analytical read.
        initial=web(dict(view="overview"),cookie=cookie)[1]
        assert "Load trend" in initial and "<summary>Trend request and response</summary>" not in initial
        overview=web(dict(view="overview",trend_days="30"),cookie=cookie)[1]
        m=re.search(r'<summary>Trend request and response</summary><pre>(.*?)</pre>',overview,re.S)
        assert m,overview[-2500:]
        receipt=json.loads(unescape(m.group(1)))
        assert receipt["request"]==q,receipt
        for name,source in receipt["response"]["instances"].items():
            assert sum(r["metrics"]["net_toman"] for r in source["analytics"]["page"]["rows"])==sums[name]
        assert "Retained service net by source (Toman)" in overview
        # Independent known legacy invoice units: the peer has a recorded
        # 3 GiB and 7 days, the main source has 3 GiB plus unknown history.
        # Compare actual authenticated HTML and API at the same pinned end.
        for instance,partial in (("fixture",True),("peer",False)):
            query=dict(days=[30],end_exclusive=end)
            fields=dict(form,command="purchased_volume",instance=instance,query=json.dumps(query))
            body=web(dict(route,command="purchased_volume"),fields,cookie)[1]
            got=read_result(body)
            expected=api("purchased_volume",instance,extra_query={"query":json.dumps(query)})
            assert got["ok"] and expected["ok"],(got,expected)
            periods=got["instances"][instance]["periods"]
            assert periods==expected["instances"][instance]["periods"]
            units=periods[0]["current"]["total"]["units"]
            v=units["purchased_volume_bytes"]
            assert v["finite_total"]==3*1073741824 and v["exact_finite_total"]==(None if partial else 3*1073741824),v
            assert "3,221,225,472" in body and ("3.00 GiB (partial subtotal)" if partial else "3.00 GiB") in body
            if not partial:
                d=units["purchased_duration_seconds"]
                assert d["exact_finite_total"]==7*86400 and "7.00 days" in body and "604,800" in body,d
            assert "Approximate GiB axis; exact chart values in bytes" in body
        print("OWNER_ALLOWANCE_UNITS_PASS exact API parity, known GiB/days, partial finite subtotal and preserved unknown evidence",flush=True)
        if os.environ.get("CRM_BROWSER_RUNTIME"):
            with owner_browser_bridge(work,env,app) as base:
                from qualify_owner_campaigns import decision_quote
                run_browser_fixture(os.environ["CRM_BROWSER_RUNTIME"],"owner_visual_charts_browser.cjs",base,
                    json.dumps(dict(compare=compare,quote=decision_quote())))
        qualify_small_allowance_axes(work,env,app,web,cookie,token,api,sql,expanded,end)
        print("OWNER_VISUAL_REPORTS_PASS actual two-source daily observations, exact known net, route shares, paging suppression, grouped time series, comparison and explicit Overview GET",flush=True)
    finally:
        save(cfg)
        sql(f"DELETE FROM pays WHERE hash_id='{keys[0]}'",main)
        sql(f"DELETE FROM pays WHERE hash_id='{keys[1]}'",peer)
    # Auto-increment metadata may advance on disposable inserts. The
    # source data is restored; caller establishes its ordinary read digest
    # after this isolated seeded qualification.
    assert sql(f"SELECT COUNT(*) FROM pays WHERE hash_id='{keys[0]}'",main).strip()=="0"
    assert sql(f"SELECT COUNT(*) FROM pays WHERE hash_id='{keys[1]}'",peer).strip()=="0"

def qualify_small_allowance_axes(work,env,app,web,cookie,token,api,sql,cfg,end):
    """Isolate a small, exact-unit retained Native sale in the peer fixture.

    Use Native's real quote/unit builder and the retained checkout/ledger
    contract. Add the observation only after ordinary visual assertions;
    never rewrite another retained record to obtain a smaller chart scale.
    """
    import os
    import subprocess
    from qualify_owner_browser import owner_browser_bridge,run_browser_fixture
    instance="peer"
    schema=cfg["instances"][instance]["source"]["database"]
    native=cfg["instances"][instance]["native_root"]
    uid=1001
    owner=int(sql(f"SELECT id FROM users WHERE userid={uid}",schema))
    pid,op,debit=(int(sql(f"SELECT COALESCE(MAX(id),0)+1 FROM {table}",schema))
                  for table in ("pays","service_operations","wallet_entries"))
    key="owner-small-allowance-axis"
    assert sql(f"SELECT COUNT(*) FROM pays WHERE hash_id='{key}'",schema).strip()=="0"
    quote=subprocess.run(["php","-r",r"""
        require 'src/Services/Funding.php';
        $volume=achbotUnitEncode(achbotPlanUnitInput('4 MiB','volume'),'volume');
        $days=achbotUnitEncode(337,'days');
        $q=achbotServiceQuoteRequest(['kind'=>'BUY','variant'=>'standard','plan_id'=>7,
            'price'=>100,'quantity'=>1,'server_id'=>2,'order_id'=>0,'days'=>$days,'volume'=>$volume,'remark'=>'fixture']);
        if (!achbotQuoteUnitValid($q,$q['volume'],'volume')||!achbotQuoteUnitValid($q,$q['days'],'days'))
            throw new RuntimeException('fixture exact units');
        echo achbotServiceJson(['request'=>$q,'target'=>['provider'=>'pasarguard','endpoint'=>str_repeat('a',64),
            'physical'=>'pg:fixture','panel_id'=>2,'groups'=>[1]]]);
        """],cwd=native,env=env,text=True,capture_output=True,check=True,timeout=10).stdout
    assert (json.loads(quote)["request"]["volume"],json.loads(quote)["request"]["days"])==("b:4194304","s:337")
    literal="CONVERT(UNHEX('"+quote.encode().hex()+"') USING utf8mb4)"
    stamp=end-3600
    query=dict(customer_id=uid,days=[1],end_exclusive=end)
    try:
        sql(f"""INSERT INTO wallet_entries(id,source_kind,source_ref,leg,user_row_id,userid,delta_toman,balance_before,balance_after,actor_userid,created_at)
            VALUES({debit},'service_debit','{op}',0,{owner},{uid},-100,1000,900,0,FROM_UNIXTIME({stamp}));
            INSERT INTO service_operations(id,command_kind,command_ref,user_row_id,userid,kind,quote_payload,quote_sha256,price_toman,stage,debit_entry_id,reserved_count,cancelled_count,created_at,updated_at)
            VALUES({op},'checkout','{pid}',{owner},{uid},'BUY',{literal},SHA2({literal},256),100,'completed',{debit},1,0,FROM_UNIXTIME({stamp}),NOW(6));
            INSERT INTO pays(id,hash_id,user_id,type,plan_id,server_id,price,request_date,state,checkout_operation_id,agent_count)
            VALUES({pid},'{key}',{uid},'BUY_SUB',7,2,100,{stamp},'paid_with_wallet',{op},1);""",schema)
        route=dict(view="analytics",command="purchased_volume")
        body=web(route,dict(csrf=token,command="purchased_volume",method="GET",web_action="run_request",
                           instance=instance,query=json.dumps(query)),cookie)[1]
        got=read_result(body)
        expected=api("purchased_volume",instance,extra_query={"query":json.dumps(query)})
        assert got["ok"] and expected["ok"],(got,expected)
        source=got["instances"][instance]
        assert source["periods"]==expected["instances"][instance]["periods"]
        period=source["periods"][0]
        assert period["days"]==1 and period["current"]["end_exclusive"]==end
        current=period["current"]["total"]
        assert current["positive_events"]==1 and current["retained_positive_service_net_toman"]==100,current
        assert period["previous"]["total"]["positive_events"]==0
        for metric,raw in (("purchased_volume_bytes",4194304),("purchased_duration_seconds",337)):
            assert current["units"][metric]["exact_finite_total"]==raw,current["units"][metric]
            assert period["previous"]["total"]["units"][metric]["exact_finite_total"]==0
        assert "&lt;0.01 GiB" in body and "&lt;0.01 days" in body
        assert "4,194,304" in body
        if os.environ.get("CRM_BROWSER_RUNTIME"):
            with owner_browser_bridge(work,env,app) as base:
                run_browser_fixture(os.environ["CRM_BROWSER_RUNTIME"],"owner_visual_charts_browser.cjs",base,json.dumps(query),"small-allowance")
        print("OWNER_SMALL_ALLOWANCE_AXES_PASS Native exact 4 MiB and 337 seconds, one retained sale, applied window, zero previous period, API and HTML parity",flush=True)
    finally:
        sql(f"DELETE FROM pays WHERE id={pid} AND hash_id='{key}'; "
            f"DELETE FROM service_operations WHERE id={op} AND command_kind='checkout' AND command_ref='{pid}'; "
            f"DELETE FROM wallet_entries WHERE id={debit} AND source_kind='service_debit' AND source_ref='{op}'",schema)
    assert sql(f"SELECT COUNT(*) FROM pays WHERE hash_id='{key}'",schema).strip()=="0"


def qualify_analytics_exact_filters(work,env,app,api,web,cookie,token,sql):
    """Full authenticated browser round trips and real source-digest drift.

    All requests and the temporary changed observation use only the isolated
    fixture. No input normalization or alternative serializer is used.
    """
    import os
    from qualify_owner_browser import owner_browser_bridge,run_browser_fixture
    end=int(time.time())-1
    common=dict(mode="aggregate",start=end-60*86400,end_exclusive=end,
                timezone="UTC",query_echo="full",limit=1)

    def observed(q):
        result=api("analytics","fixture",extra_query={"query":json.dumps(q)})
        assert result["ok"],result
        return result

    days_query=dict(common,dataset="purchase_events",group_by=["day"],
                    metrics=["net_toman","positive_events"],limit=50)
    initial=observed(days_query)
    days=[r["dimensions"]["day"] for r in initial["instances"]["fixture"]["analytics"]["page"]["rows"]]
    assert len(days)>=2,days
    cases=[]

    def case(dataset,field,values,representation,offset=0):
        group="day" if dataset=="purchase_events" else "provider"
        metrics=["net_toman","positive_events"] if dataset=="purchase_events" else ["records"]
        q=dict(common,dataset=dataset,group_by=[group],metrics=metrics,offset=offset)
        if values is not None:
            q["filters"]={field:values}
        before=observed(q)
        data=before["instances"]["fixture"]["analytics"]
        q["expected_result_sha256"]=data["result_sha256"]
        cases.append(dict(query=q,field=field,representation=representation,
                          query_sha256=before["query_sha256"],result_sha256=data["result_sha256"],
                          page=data["page"],matched=data["matched_observations"]))

    case("purchase_events","day",list(reversed(days)),"lines",offset=1)
    case("purchase_events","day",["2026-12-01\u0000"],"json")
    case("payment_attempts","provider",["synthetic\u0000provider"],"json")
    case("payment_attempts","provider",["</textarea> &amp;","null"," سلام 日本 🙂","\t","\ufffd"],"lines")
    case("payment_attempts","provider",["","\r","\n","\r\n","\u0000","\ufffd",
         "".join(chr(i) for i in range(32))+"\x7f","سلام 日本 🙂","\u2028\u2029"],"json")
    case("payment_attempts","provider",[""],"json")
    case("payment_attempts","provider",[],"lines")
    case("payment_attempts","provider",None,"omitted")
    case("purchase_events","current_cohort",[None,"null","","\u0000","سلام"],"json")
    case("purchase_events","customer_id",[None,1001],"json")
    with owner_browser_bridge(work,env,app) as base:
        run_browser_fixture(os.environ["CRM_BROWSER_RUNTIME"],"owner_analytics_filters_browser.cjs",
                            base,json.dumps(cases))
    # A real, changed retained fact in the disposable source must still
    # invalidate the original digest. Restore the exact original row
    # before any other read/regression qualification.
    changed_query=dict(days_query,expected_result_sha256=initial["instances"]["fixture"]["analytics"]["result_sha256"])
    route=dict(view="analytics",command="analytics")
    fields=dict(csrf=token,instance="fixture",method="GET",command="analytics",
                web_action="run_request",query=json.dumps(changed_query))
    original=int(sql("SELECT price FROM pays WHERE hash_id='owner-customer-history-1'").strip())
    try:
        sql("UPDATE pays SET price=%d WHERE hash_id='owner-customer-history-1'" % (original+1))
        drift=read_result(web(route,fields,cookie)[1])
        source=drift["instances"]["fixture"]
        assert not drift["ok"] and source["error"]["code"]=="analytics_result_changed",drift
        assert source["analytics"]["page"] is None,source
        assert source["analytics"]["result_sha256"]!=changed_query["expected_result_sha256"],source
    finally:
        sql("UPDATE pays SET price=%d WHERE hash_id='owner-customer-history-1'" % original)
    restored=read_result(web(route,fields,cookie)[1])
    assert restored["ok"] and restored["instances"]["fixture"]["analytics"]["page"]==initial["instances"]["fixture"]["analytics"]["page"],restored
    print("OWNER_ANALYTICS_SOURCE_DRIFT_PASS changed actual retained fixture observation rejected; restored exact result accepted",flush=True)
