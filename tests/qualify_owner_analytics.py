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
    print("OWNER_ANALYTICS_NATIVE_PASS 12 dataset/mode reads, continuation, drift, comparison and three evidence workspaces",flush=True)
