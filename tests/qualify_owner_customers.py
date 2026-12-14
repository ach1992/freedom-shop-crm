"""Customer presentation qualification using actual authenticated FPM reads."""
import copy
from html import unescape
import json
import re
import os
import time
from native_fixture import optional_insert_fields


def seed_customer_browser_history(sql):
    """Populate only the fresh disposable coordination fixture, before the
    read-only qualification digest. Use supported retained legacy evidence."""
    now=int(time.time())-3600
    for index,age,amount in ((1,40,250000),(2,12,123456)):
        sql(f"INSERT INTO pays(hash_id,user_id,type,plan_id,server_id,price,request_date,state,volume,day,payid,description) VALUES('owner-customer-history-{index}',1001,'BUY_SUB',7,2,{amount},{now-age*86400},'approved',0,0,'fixture','fixture')")
    oc,ov=optional_insert_fields(sql,"orders_list",transid="'fixture'")
    sql(f"INSERT INTO orders_list(userid,token,fileid,server_id,remark,expire_date,link,amount,status,date{oc}) VALUES(1001,'owner-customer-order',7,2,'fixture',{now+20*86400},'fixture',123456,1,'{now}'{ov})")
    print("OWNER_CUSTOMER_POPULATED_FIXTURE two retained purchases and one local order",flush=True)


def read_result(body):
    m=re.search(r'<summary>Response JSON</summary><pre>(.*?)</pre>',body,re.S)
    assert m,body[-2500:]
    return json.loads(unescape(m.group(1)))


def qualify_customer_views(web,cookie,token,api_request,cfg,save,populated=False):
    route=dict(view="customers",command="customers")
    base=dict(web_action="run_workspace",form_complete="1",csrf=token,instance="fixture")
    def run(fields,route=route):
        body=web(route,dict(base,**fields),cookie)[1]
        return read_result(body),body
    def api(command,query):
        return api_request(command,"fixture",auth="fixture-durable-reader",extra_query={"query":json.dumps(query)})
    def same_profile(a,b):
        # Each request gets a new live cutoff. Compare every stable retained
        # field; completed-day values may differ only when the cutoff changes.
        ages={"last_paid_days","observed_last_paid_days","registration_days"}
        assert {k:v for k,v in a.items() if k not in ages}=={k:v for k,v in b.items() if k not in ages},(a,b)
        for key in ages:
            if a.get(key) is None or b.get(key) is None:assert a.get(key)==b.get(key),(key,a,b)
            else:assert abs(a[key]-b[key])<=1,(key,a,b)
    # Empty initial state does not invent data or automatically scan all sources.
    initial=web(route,cookie=cookie)[1]
    assert "Apply filters to load a customer list" in initial and '<summary>Response JSON</summary>' not in initial
    observed,body=run({"ws[filters][min_spend_toman]":"0","ws[limit]":"1"})
    expected=api("customers",{"filters":{"min_spend_toman":0},"limit":1})
    assert observed["ok"] and expected["ok"]
    a=observed["instances"]["fixture"];b=expected["instances"]["fixture"]
    assert a["matched"]==b["matched"] and observed["query"]==expected["query"]
    assert a["page"]["rows"] and a["page"]["next_offset"]==b["page"]["next_offset"]
    same_profile(a["page"]["rows"][0],b["page"]["rows"][0])
    assert "Retained service net (Toman)" in body and "Next page" in body
    assert "customer_id=" in body and 'class="result-panel"' not in body
    # Exact list values, including a future/unknown label, still use the
    # registered filter contract. An explicitly empty list is not All.
    cohort=a["page"]["rows"][0]["cohort"]
    multi={"filters":{"cohorts":[cohort,"fixture_future_value"]},"limit":1}
    got,body=run({"ws[filters][cohorts][lines]":cohort+"\nfixture_future_value","ws[limit]":"1"})
    assert got["ok"] and got["query"]==api("customers",multi)["query"]
    assert "fixture_future_value" in body
    empty,body=run({"ws[filters][cohorts][lines]":"","ws[filters][cohorts][_form_include]":"1"})
    assert empty["ok"] and empty["query"]["filters"]["cohorts"]==[]
    assert empty["instances"]["fixture"]["matched"]==0 and "No matching customer records" in body
    invalid=web(route,dict(base,**{"ws[limit]":"broken"}),cookie)[1]
    assert "invalid_json" in invalid and 'value="broken"' in invalid
    # Restore the exact list query from a profile return, observing a fresh
    # source snapshot with the requested paging and filters.
    returned=read_result(web(dict(route,instance="fixture",customer_query=json.dumps({"filters":{"min_spend_toman":0},"limit":1,"offset":1})),cookie=cookie)[1])
    assert returned["ok"] and returned["query"]["offset"]==1
    assert returned["query"]["filters"]["min_spend_toman"]==0
    profile_route=dict(view="customers",command="customer",instance="fixture",customer_id="1001")
    # Preserve the previously available typed lookup entry as well.
    profile,body=run({"ws[customer_id]":"1001","ws[section]":'"profile"'},dict(view="customers",command="customer"))
    assert profile["ok"] and profile["instances"]["fixture"]["found"] and "Customer #1001" in body
    headings={"profile":"Customer context","history":"Retained service history","orders":"Local subscription orders",
        "payments":"Payment records","operations":"Native service operations","campaigns":"Retained campaign delivery",
        "attributions":"Retained attributions","wallet":"Wallet entries","promotions":"Promotion redemptions"}
    for section,heading in headings.items():
        got=web(dict(profile_route,section=section,customer_limit="1"),cookie=cookie)[1]
        result=read_result(got);expected=api("customer",{"customer_id":1001,"section":section,"limit":1})
        assert result["ok"] and expected["ok"] and result["query"]==expected["query"],(section,result,expected)
        a=result["instances"]["fixture"];b=expected["instances"]["fixture"]
        assert a["found"] and b["found"]
        same_profile(a["customer"],b["customer"])
        assert a.get("page")==b.get("page"),(section,a.get("page"),b.get("page"))
        assert heading in got and 'class="result-panel"' not in got
        assert result["peer_identity"]["coverage_complete"] is False
        if populated:
            assert a["customer"]["retained_positive_service_net_toman"]==373456
            if section=="history":
                assert a["page"]["rows"][0]["net_toman"]==123456 and a["page"]["next_offset"]==1
                assert "123,456" in got and "Next page" in got
            if section=="orders":
                assert a["page"]["rows"][0]["locally_valid"]==1 and "Valid locally" in got
            if section=="payments":
                assert a["page"]["rows"][0]["requested_toman"]==123456 and "123,456" in got
    missing=web(dict(profile_route,customer_id="9223372036854775807",section="profile"),cookie=cookie)[1]
    assert read_result(missing)["instances"]["fixture"]["found"] is False and "Customer not found" in missing
    denied=web(dict(profile_route,instance="peer",section="profile"),cookie=cookie)[1]
    assert "instance_not_authorized" in denied and 'class="overview-kpis customer-kpis"' not in denied, denied[-3500:]
    # The current Owner scope is checked on each request, including cross-
    # instance lists and direct profile navigation.
    saved=copy.deepcopy(cfg)
    try:
        cfg["owner_web"]["instances"]["peer"]={"actor":9002,"primary":9001}
        save(cfg)
        all_sources=read_result(web(route,dict(base,instance="",**{"ws[limit]":"1"}),cookie)[1])
        assert all_sources["ok"] and set(all_sources["instances"])=={"fixture","peer"}
        peer=read_result(web(dict(profile_route,section="profile"),cookie=cookie)[1])["peer_identity"]
        assert set(peer["instances"])=={"peer"} and peer["coverage_complete"] is True
        cfg["instances"]["peer"]["source"]["database"]="unavailable_synthetic_source"
        save(cfg)
        partial_body=web(route,dict(base,instance="",**{"ws[limit]":"1"}),cookie)[1]
        partial=read_result(partial_body)
        assert not partial["ok"] and set(partial["instances"])=={"fixture","peer"}
        assert partial["instances"]["fixture"]["page"]["rows"] and "error" in partial["instances"]["peer"]
        assert "Some sources could not return customer records" in partial_body
        assert "Matched accounts" in partial_body
    finally:
        cfg.clear();cfg.update(saved);save(cfg)
    print("OWNER_CUSTOMERS_PASS actual scoped FPM/API parity, nine views, filter/offset restoration, empty/unknown/partial evidence and authorization",flush=True)


def qualify_customer_browser(work,env,app,populated=False):
    runtime=os.environ.get("CRM_BROWSER_RUNTIME")
    if not runtime:return
    from qualify_owner_browser import owner_browser_bridge,run_browser_fixture
    with owner_browser_bridge(work,env,app) as base:
        run_browser_fixture(runtime,"owner_customers_browser.cjs",base,"populated" if populated else "ordinary")
