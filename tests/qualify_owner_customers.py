"""Customer presentation qualification using actual authenticated FPM reads."""
import copy
from html import unescape
from html.parser import HTMLParser
from urllib.parse import parse_qs, urlsplit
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
    qualify_customer_continuation(web,cookie,token,cfg,save,populated)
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
        if section in ("orders","payments","operations"):
            assert a["native_evidence_support"]==b["native_evidence_support"]
            if a["native_evidence_support"]=="supported":
                assert "Original Native evidence is evaluated separately" in got
                if populated and section=="orders": assert "Consent: Disabled" in got
                if populated and section=="payments": assert "Verified payment: Unknown" in got
            else:
                assert a["native_evidence_support"]=="unsupported"
                assert "does not provide the newer evidence contract" in got
        assert result["peer_identity"]["coverage_complete"] is False
        if populated:
            assert a["customer"]["retained_positive_service_net_toman"]==373456
            if section=="profile":
                assert all(k in got for k in ("Active paid orders","Active trial orders","Active orders of unknown type"))
            if section=="history":
                assert a["page"]["rows"][0]["net_toman"]==123456 and a["page"]["next_offset"]==1
                assert "123,456" in got and "Next page" in got
            if section=="orders":
                assert "Subscription type" in got and "Likely paid (stored amount only)" in got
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



class Navigation(HTMLParser):
    """Extract actual server-rendered links and pagination form fields."""
    def __init__(self, html):
        super().__init__(convert_charrefs=True)
        self.links=[];self.forms=[];self.form=None;self.button=None
        self.feed(html)
    def handle_starttag(self, tag, attrs):
        a=dict(attrs)
        if tag=="a" and "href" in a:self.links.append(a["href"])
        elif tag=="form":
            self.form={"action":a.get("action",""),"method":a.get("method","get"),"fields":[],"buttons":[]}
            self.forms.append(self.form)
        elif tag=="input" and self.form is not None and a.get("type")=="hidden" and "name" in a:
            self.form["fields"].append((a["name"],a.get("value","")))
        elif tag=="button" and self.form is not None:self.button=""
    def handle_data(self,data):
        if self.button is not None:self.button+=data
    def handle_endtag(self,tag):
        if tag=="button" and self.button is not None:
            if self.form is not None:self.form["buttons"].append(self.button.strip())
            self.button=None
        elif tag=="form":self.form=None

def route_fields(href):
    return {key:values[0] for key,values in parse_qs(urlsplit(href).query).items()}

def link(body,**wanted):
    urls=[href for href in Navigation(body).links if all(route_fields(href).get(k)==v for k,v in wanted.items())]
    assert urls, wanted
    return urls[0]

def page_form(body,command,label):
    forms=[f for f in Navigation(body).forms if f["method"]=="post" and
           dict(f["fields"]).get("command")==command and any(b.startswith(label) for b in f["buttons"])]
    assert forms,(command,label)
    return forms[0]

def qualify_customer_continuation(web,cookie,token,cfg,save,populated):
    """Exercise the actual generated URLs and POST pagination, no JS, using
    the same FPM ingress as Owner qualification (explicit Nginx for F1)."""
    from fixture_http import transport
    route=dict(view="customers",command="customers")
    base=dict(web_action="run_workspace",form_complete="1",csrf=token,instance="fixture")
    def search(**fields):
        return web(route,dict(base,**fields),cookie)[1]
    def get(href,session=cookie):
        # These are the literal rendered URLs; never put a replacement query
        # into the request or raise the ingress request-header size.
        return web(href,cookie=session)[1]
    def next_page(body,command,label="Next page"):
        f=page_form(body,command,label)
        return web(f["action"],f["fields"],cookie)[1]
    def profile_link(body):
        data=read_result(body);row=data["instances"]["fixture"]["page"]["rows"][0]
        href=link(body,command="customer",customer_id=str(row["customer_id"]),instance="fixture",section="profile")
        fields=route_fields(href)
        assert re.fullmatch(r"[a-f0-9]{64}",fields["return_context"]),fields
        assert "return_customer_query" not in fields and "customer_query" not in fields
        return href,fields["return_context"]
    def returned(body,context,expected):
        back=link(body,view="customers",command="customers",return_context=context)
        data=read_result(get(back))
        assert data["ok"] and data["query"]==expected and set(data["instances"])=={"fixture"},data
        return back
    # Ordinary searches and their exact nonzero offset remain independent.
    short=search(**{"ws[filters][min_spend_toman]":"0","ws[limit]":"1"})
    short=next_page(short,"customers")
    short_query=read_result(short)["query"]
    assert short_query["offset"]==1 and short_query["filters"]["min_spend_toman"]==0
    short_profile,short_context=profile_link(short)

    # A supported large list deliberately exceeds the old Nginx request-line
    # envelope. Include exact actual cohorts to return matching records.
    baseline=read_result(search(**{"ws[limit]":"50"}))
    actual={x["cohort"] for x in baseline["instances"]["fixture"]["page"]["rows"]}
    values=sorted(actual|{f"future_exact_cohort_{i:03d}_abcdefghijklmnopqrstuv" for i in range(251)}|{"fixture_سلام"})
    fields={"ws[filters][cohorts][lines]":"\n".join(values),"ws[sort]":'"spend"',
            "ws[direction]":'"desc"',"ws[limit]":"1"}
    large=search(**fields);data=read_result(large);large_query=data["query"]
    assert data["ok"] and large_query["filters"]["cohorts"]==values
    assert large_query["sort"]=="spend" and large_query["direction"]=="desc" and large_query["offset"]==0
    query_bytes=len(json.dumps(large_query,ensure_ascii=False).encode())
    assert query_bytes>9308,query_bytes
    profile,context=profile_link(large)
    assert context!=short_context
    # Same exact submission is deduplicated, not a new tab-global value.
    assert profile_link(search(**fields))[1]==context
    profile_body=get(profile)
    profile_result=read_result(profile_body)
    assert profile_result["ok"] and profile_result["instances"]["fixture"]["found"]
    # Open another page of the large list without replacing the first context.
    second=next_page(large,"customers")
    second_query=read_result(second)["query"]
    assert second_query==dict(large_query,offset=1)
    second_profile,second_context=profile_link(second)
    assert len({context,short_context,second_context})==3
    # Revisit the first profile after creating another context. Propagate the
    # actual generated short reference through ordinary evidence tabs.
    for section in ("orders","payments","wallet","history"):
        href=link(profile_body,command="customer",section=section,return_context=context)
        profile_body=get(href)
        result=read_result(profile_body)
        assert result["ok"] and result["query"]["section"]==section
    if populated:
        # The spend-descending populated fixture puts 1001 first. The
        # existing exact section page-size route allows a one-row page.
        assert profile_result["query"]["customer_id"]==1001,profile_result
        history=link(profile_body,command="customer",section="history",return_context=context)
        # Generated section links include the default limit; replace just
        # that scalar selection, not the context or originating request.
        history=re.sub(r"([?&]customer_limit=)[^&]+",r"\g<1>1",history)
        if "customer_limit=" not in history:history+="&customer_limit=1"
        page=get(history);r=read_result(page)
        assert r["query"]["limit"]==1 and r["instances"]["fixture"]["page"]["next_offset"]==1
        page=next_page(page,"customer")
        r=read_result(page)
        assert r["query"]["offset"]==1 and r["query"]["section"]=="history"
        assert r["instances"]["fixture"]["page"]["rows"][0]["net_toman"]==250000
        profile_body=next_page(page,"customer","Previous page")
        assert read_result(profile_body)["query"]["offset"]==0
    back=returned(profile_body,context,large_query)
    returned(get(second_profile),second_context,second_query)
    returned(get(short_profile),short_context,short_query)

    # The token does not grant authority, even to its original session.
    saved=copy.deepcopy(cfg)
    try:
        cfg["owner_web"]["instances"]={"peer":{"actor":9002,"primary":9001}}
        save(cfg)
        denied=get(back)
        assert "instance_not_authorized" in denied and '<summary>Response JSON</summary>' not in denied
        assert "instance_not_authorized" in get(profile)
    finally:
        cfg.clear();cfg.update(saved);save(cfg)
    returned(get(profile),context,large_query)

    # Different login session cannot restore the originating context. A
    # direct profile URL is still addressable after independent authentication.
    headers,login=web(route)
    other=headers["Set-Cookie"].split(";",1)[0]
    csrf=re.search(r'name="csrf" value="([a-f0-9]{64})"',login).group(1)
    headers,_=web(route,dict(web_action="login",csrf=csrf,username="fixture-owner",
                            password="synthetic-owner-password"),other,status=303)
    other=headers["Set-Cookie"].split(";",1)[0]
    assert other!=cookie
    missing=get(back,other)
    assert "owner_continuation_unavailable" in missing and "Apply filters again" in missing
    assert '<summary>Response JSON</summary>' not in missing
    assert read_result(get(profile,other))["instances"]["fixture"]["found"]
    print("OWNER_READ_CONTINUATION_PASS "+json.dumps(dict(transport=transport(),filter_entries=len(values),
        query_bytes=query_bytes,profile_url_bytes=len(profile.encode()),independent_contexts=3,
        list_offset=second_query["offset"],section_pagination=populated,scope_revoked=True,session_isolation=True)),flush=True)



def qualify_customer_browser(work,env,app,populated=False):
    runtime=os.environ.get("CRM_BROWSER_RUNTIME")
    if not runtime:return
    from qualify_owner_browser import owner_browser_bridge,run_browser_fixture
    with owner_browser_bridge(work,env,app) as base:
        run_browser_fixture(runtime,"owner_customers_browser.cjs",base,"populated" if populated else "ordinary")
