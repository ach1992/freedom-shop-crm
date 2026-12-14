"""Representative successful submissions for every registered Owner command.

Use the actual discovered contract to select guided forms. Commands without
a guided shape use the existing advanced form. No parallel dispatch engine.
"""
import json
import time
from html import unescape
import re


def qualify_catalog_submissions(web,cookie,csrf,api_request,scheduled,prepare,operation):
    def result(body):
        match=re.search(r'<summary>Response JSON</summary><pre>(.*?)</pre>',body,re.S)
        assert match,body[-1800:]
        return json.loads(unescape(match.group(1)))
    def form(route,fields):
        return result(web(route,dict(web_action="run_request",csrf=csrf,instance="fixture",**fields),cookie)[1])
    index=form(dict(view="catalog",command="capabilities"),
               dict(command="capabilities",method="GET"))
    assert index["ok"],index
    commands=index["commands"];covered={}
    def submit(command,query=None,subaction=None,method=None,**params):
        desc=commands[command]
        method=method or desc.get("operation_methods",{}).get(subaction,desc["method"])
        route=dict(view="catalog",command=command)
        if subaction is not None:route["subaction"]=subaction
        schema=desc.get("operations",{}).get(subaction) if subaction else desc.get("parameters",{}).get("query",{}).get("json_schema")
        q=query if query is not None else {}
        variants=schema.get("oneOf",[schema]) if schema else []
        selected=None
        for i,shape in enumerate(variants):
            fields=shape.get("properties")
            if fields is None or set(q)-fields.keys() or set(shape.get("required",[]))-q.keys():continue
            if any("enum" in fields[k] and v not in fields[k]["enum"] for k,v in q.items()):continue
            selected=(i,fields)
            break
        if selected:
            i,fields=selected
            if "oneOf" in schema:route["variant"]=str(i)
            # Browsers submit blank optional controls as empty strings.
            typed={"typed["+key+"]":"" for key in fields}
            for key,value in q.items():
                f=fields[key]
                typed["typed["+key+"]"]=value if f.get("type")=="string" and not f.get("nullable") and "enum" not in f else json.dumps(value)
            body=web(route,dict(web_action="run_guided",form_complete="1",csrf=csrf,method=method,instance="fixture",**typed,**params),cookie)[1]
            try:r=result(body)
            except AssertionError as exc:raise AssertionError((command,subaction,method,unescape(body[:2500]))) from exc
            mode="guided"
        else:
            fields=dict(command=command,method=method,**params)
            if query is not None:fields["query" if method=="GET" else "body"]=json.dumps(q)
            r=form(route,fields);mode="advanced"
        assert r["ok"],(command,subaction,method,r)
        assert r.get("command")==command,(command,r.get("command"))
        covered.setdefault(command,set()).add(mode)
        return r
    # Restore the previously qualified exact binding after the local
    # replacement-import test (which deliberately removed registrations).
    measurement=scheduled["measurement"];journey=scheduled["journey"]
    import uuid
    for kind,record in (("measurement",measurement),("journey",journey)):
        q=dict(operation="registry",action="preview",kind=kind,record_id=record["campaign_id"],
               operation_id=uuid.uuid4().hex,change="upsert",record=record)
        intent=prepare(q)
        assert intent["state"]=="ready",intent
        r=operation(dict(action="execute",operation_id=intent["operation_id"],revision=intent["revision"],approval=intent["approval"]))
        assert r["ok"] and r["intent"]["state"]=="crm_committed",r
    campaign=measurement["campaign_id"]
    assert submit("capabilities",dict(index=True))["commands"].keys()==commands.keys()
    assert submit("openapi")["document"]["openapi"]=="3.0.3"
    # These two commands are the existing explicit CRM snapshot writers.
    # Submit them once, then inspect the actual stored snapshots.
    assert submit("refresh")["instances"]["fixture"]["refresh"]=="success"
    for command in ("status","lifecycle","segments"):
        r=submit(command)
        assert set(r["instances"])=={"fixture"},r
    assert submit("review")["instances"]["fixture"]["review"]=="success"
    assert submit("review_status")["instances"]["fixture"]["review_report"] is not None
    for command in ("planning","opportunities","intelligence"):
        assert "fixture" in submit(command)["instances"]
    r=submit("catalogue",dict(plan_id=7,limit=1))
    assert r["instances"]["fixture"]["page"]["rows"][0]["plan_id"]==7,r
    for command in ("measurements","outcomes","experiment_review","campaign_journey"):
        params=dict(campaign=campaign)
        if command!="measurements":params["days"]="1"
        r=submit(command,**params)
        assert len(r["campaigns"])==1 and r["campaigns"][0]["campaign_id"]==campaign,r
        if command!="measurements":assert r["campaigns"][0]["measurement_status"]=="reported",r
    assert submit("customers",dict(limit=1))["instances"]["fixture"]["page"]["rows"]
    assert "customer" in submit("customer",dict(customer_id=1001,section="profile"))["instances"]["fixture"]
    assert "periods" in submit("purchased_volume",dict(days=[30]))["instances"]["fixture"]
    assert "decision" in submit("decision_intelligence",dict(days=30,view="summary"))["instances"]["fixture"]
    now=int(time.time())
    analytics=dict(dataset="purchase_events",mode="aggregate",start=now-30*86400,end_exclusive=now+1)
    quote=dict(requests=[dict(route="standard",customer_id=1001,plan_id=7)],view="summary")
    audience=dict(definition=dict(kind="users",ids=[1001]),purpose="marketing")
    for command,query,field in (("analytics",analytics,"instances"),("commercial_quote",quote,"quote"),("audience_preview",audience,"scope")):
        # Separate observations have independent timestamps; compare
        # the source-defined substantive evidence and exact JSON shape.
        api=api_request(command,"fixture",method="POST",body=query)
        assert api["ok"],api
        for method in ("GET","POST"):
            r=submit(command,query,method=method)
            assert field in r,r
            if command=="analytics":
                actual=r["instances"]["fixture"]["analytics"]
                expected=api["instances"]["fixture"]["analytics"]
                assert actual["page"]==expected["page"],(method,actual["page"],expected["page"])
                assert actual["result_sha256"]==expected["result_sha256"]
            elif command=="commercial_quote":
                actual=r["quote"];expected=api["quote"]
                for key in ("result_sha256","ordinary_prices","ordinary_units"):
                    assert actual[key]==expected[key],(method,key,actual[key],expected[key])
            else:
                assert r["scope"]["observed_members"]==api["scope"]["observed_members"]
    assert submit("campaign_operations",dict(operation="list",mode="segment"),subaction="list")["list"]["items"]
    report=submit("campaign_operations",dict(operation="report",kind="rule",id=measurement["automation_id"]),subaction="report")
    assert any(int(o["id"])==measurement["broadcast_id"] for o in report["report"]["occurrences"])
    assert submit("operations",dict(action="list",limit=2),subaction="list")["items"]
    assert set(covered)==set(commands),(set(commands)-set(covered),covered)
    print("OWNER_ALL_COMMANDS_PASS "+json.dumps({k:sorted(v) for k,v in covered.items()},sort_keys=True),flush=True)
