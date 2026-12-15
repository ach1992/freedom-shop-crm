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
    print("OWNER_ANALYTICS_WINDOW_PASS typed Owner form, independent expected window totals and maturity, exact API parity, visible applied horizons",flush=True)
    print("OWNER_ANALYTICS_NATIVE_PASS 12 dataset/mode reads, continuation, drift, comparison and three evidence workspaces",flush=True)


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
