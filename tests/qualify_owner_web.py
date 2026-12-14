"""Exercise the actual optional Owner entry point on the owned FPM fixture."""
import copy
import json
import re
import subprocess
from fixture_http import fixture_request
import uuid
from urllib.parse import urlencode


def qualify_owner_web(work,env,app,config,cfg,operation,prepare,inspect,source_digest,peer_digest,sql,crm,api_request,scheduled):
    original=copy.deepcopy(cfg)
    def save(c):
        config.write_text(json.dumps(c))
    def web(route=None,form=None,cookie=None,https=True,status=200):
        query=urlencode(route or {})
        uri="/owner.php"+("?" + query if query else "")
        payload=b"" if form is None else urlencode(form).encode()
        args=dict(env,SCRIPT_FILENAME=str(app/"owner.php"),SCRIPT_NAME="/owner.php",
                  DOCUMENT_ROOT=str(app),REQUEST_METHOD="GET" if form is None else "POST",
                  QUERY_STRING=query,REQUEST_URI=uri,SERVER_PROTOCOL="HTTP/1.1",
                  SERVER_NAME="fixture.local",SERVER_PORT="443" if https else "80",HTTPS="on" if https else "",
                  REMOTE_ADDR="127.0.0.1",CONTENT_LENGTH=str(len(payload)),CONTENT_TYPE="application/x-www-form-urlencoded")
        if cookie:args["HTTP_COOKIE"]=cookie
        raw=fixture_request(work/"api.sock",args,payload,timeout=90).decode().replace("\r\n","\n")
        head,body=raw.split("\n\n",1)
        headers=dict(line.split(": ",1) for line in head.splitlines() if ": " in line)
        assert int(headers.get("Status","200").split()[0])==status,(headers,body[-1800:])
        assert headers.get("Cache-Control")=="private, no-store",headers
        assert headers.get("Content-Type")=="text/html; charset=utf-8",headers
        assert "fixture-only" not in raw and "synthetic-api-token-only" not in raw
        return headers,body
    def csrf(body):
        return re.search(r'name="csrf" value="([a-f0-9]{64})"',body).group(1)
    def proposal():
        return dict(operation="registry",action="preview",kind="proposal",
                    record_id="owner-fixture-"+uuid.uuid4().hex,operation_id=uuid.uuid4().hex,change="upsert",
                    record=dict(behaviors=["single"],min_elapsed_days_exclusive=1700,max_elapsed_days_inclusive=1701))
    before=(source_digest(),peer_digest())
    try:
        assert "owner_web_not_configured" in web(status=503)[1]
        password="synthetic-owner-password"
        h=subprocess.check_output(["php","-r","echo password_hash($argv[1],PASSWORD_DEFAULT);",password],text=True)
        cfg["owner_web"]=dict(username="fixture-owner",password_hash=h,capabilities=["read","maintain","coordinate"],
                              instances={"fixture":{"actor":9002,"primary":9001}},public_url="https://fixture.local/owner.php")
        save(cfg)
        assert "owner_https_required" in web(https=False,status=503)[1]
        q=proposal()
        intent=prepare(q)
        oid=intent["operation_id"]
        assert intent["state"]=="ready",intent
        route=dict(view="operation",instance="fixture",operation_id=oid)
        headers,body=web(route)
        assert "Sign in" in body and oid in body and "Requested change" not in body
        initial_cookie=headers["Set-Cookie"].split(";",1)[0]
        assert all(x in headers["Set-Cookie"].lower() for x in ("secure","httponly","samesite=lax"))
        login=dict(web_action="login",csrf=csrf(body),username="fixture-owner",password=password)
        assert "owner_csrf_invalid" in web(route,dict(login,csrf="wrong"),initial_cookie,status=403)[1]
        assert "authentication_required" in web(route,dict(login,password="wrong"),initial_cookie,status=401)[1]
        headers,_=web(route,login,initial_cookie,status=303)
        assert headers["Location"]=="owner.php?"+urlencode(route)
        cookie=headers["Set-Cookie"].split(";",1)[0]
        assert cookie!=initial_cookie
        assert "Sign in" in web(route,cookie=initial_cookie)[1]
        _,body=web(route,cookie=cookie)
        assert "Requested change" in body and "Execute reviewed operation" in body and q["record_id"] in body,body[-1800:]
        token=csrf(body)
        assert inspect(intent)["state"]=="ready"
        _,body=web(dict(view="inbox",instance="fixture",search=q["record_id"],state="ready"),cookie=cookie)
        assert q["record_id"] in body,body[-1800:]
        form=dict(web_action="operation_action",action="execute",csrf=token,operation_id=oid,
                  revision=intent["revision"],approval=intent["approval"])
        assert "owner_csrf_invalid" in web(route,dict(form,csrf="wrong"),cookie,status=403)[1]
        assert inspect(intent)["state"]=="ready"
        cfg["owner_web"]["capabilities"]=["read"];save(cfg)
        assert "capability_not_authorized" in web(route,form,cookie)[1]
        assert inspect(intent)["state"]=="ready"
        cfg["owner_web"]["capabilities"]=["read","maintain","coordinate"];save(cfg)
        assert "instance_not_authorized" in web(dict(route,instance="peer"),cookie=cookie)[1]
        _,body=web(route,form,cookie)
        result=inspect(intent)
        assert result["state"]=="crm_committed" and result["executed_by"]["transport"]=="web",result
        assert result["executed_by"]["principal"]=="fixture-owner"
        assert "CRM committed" in body,body[-1800:]
        web(route,form,cookie)
        assert len(inspect(intent)["attempts"])==1
        # Import does not execute and discards external header credentials.
        console=dict(view="console")
        _,body=web(console,dict(web_action="import_request",csrf=token,
              import_= "ignored")|{"import":"curl -H 'Authorization: Bearer synthetic-import-secret' 'https://fixture.local/api.php?command=status&instance=fixture'"},cookie)
        assert "synthetic-import-secret" not in body and "Result" not in body
        _,body=web(console,dict(web_action="run_request",csrf=token,command="status",method="GET",instance="fixture"),cookie)
        assert "Response JSON" in body and "Request processed" in body,body[-1800:]
        q2=proposal()
        _,body=web(console,dict(web_action="run_request",csrf=token,command="campaign_operations",method="POST",
                                 instance="fixture",body=json.dumps(q2)),cookie)
        assert "Open operation" in body,body[-1800:]
        r=operation(dict(action="inspect",operation_id=q2["operation_id"]))
        assert r["ok"] and r["intent"]["state"]=="ready",r
        # Canonical references use the configured HTTPS base, not the
        # request host. Opening them is read-only.
        assert r["web_url"]=="https://fixture.local/owner.php?view=operation&instance=fixture&operation_id="+q2["operation_id"],r
        assert r["web_url"] in web(dict(view="operation",instance="fixture",operation_id=q2["operation_id"]),cookie=cookie)[1].replace("&amp;","&")
        # A stale reviewed intent still has a durable identity. Its failed
        # result must preserve the same authorized Owner recovery reference.
        newer=copy.deepcopy(q2)
        newer["operation_id"]=uuid.uuid4().hex
        newer["record"]["max_elapsed_days_inclusive"]=1702
        current=prepare(newer)
        assert operation(dict(action="execute",operation_id=current["operation_id"],revision=current["revision"],approval=current["approval"]))["ok"]
        old=r["intent"]
        failed=operation(dict(action="execute",operation_id=old["operation_id"],revision=old["revision"],approval=old["approval"]))
        assert not failed["ok"] and failed["intent"]["state"]=="review_required",failed
        assert failed["intent"]["last_error"]["code"]=="operation_preview_stale" and failed["intent"]["receipt"] is None,failed
        assert failed["web_url"]==r["web_url"],failed
        assert inspect(old)==failed["intent"]
        assert "Review required" in web(dict(view="operation",instance="fixture",operation_id=old["operation_id"]),cookie=cookie)[1]
        missing=operation(dict(action="inspect",operation_id=uuid.uuid4().hex))
        assert not missing["ok"] and "web_url" not in missing,missing
        print("OWNER_RECOVERY_REFERENCE_PASS scoped failed intent retains canonical handoff; missing intent has none",flush=True)
        pending=dict(action="plan_prepare",plan_id=uuid.uuid4().hex,title="Owner fixture pending plan",
                     steps=[dict(operation_id=uuid.uuid4().hex,request=None,missing_input="Choose a proposal")])
        plan=operation(pending)
        assert plan["ok"] and plan["plan"]["state"]=="in_progress",plan
        assert plan["web_url"].endswith("plan_id="+pending["plan_id"]),plan
        query=dict(view="inbox",kind="plans",instance="fixture",search="Owner fixture",state="in_progress")
        _,body=web(query,cookie=cookie)
        assert pending["title"] in body and '0 / 1' in body and 'name="mode"' not in body,body[-2500:]
        assert "No matching records" in web(dict(query,state="completed"),cookie=cookie)[1]
        assert "No matching records" in web(dict(view="history",kind="plans",instance="fixture",search="Owner fixture"),cookie=cookie)[1]
        plan_route=dict(view="plan",instance="fixture",plan_id=pending["plan_id"],return_view="inbox",return_kind="plans",return_search="Owner fixture",return_state="in_progress")
        _,body=web(plan_route,cookie=cookie)
        assert "Choose a proposal" in body and "Back to plans" in body and "search=Owner%20fixture" in body
        supplied=proposal();supplied["operation_id"]=pending["steps"][0]["operation_id"]
        _,body=web(plan_route,dict(web_action="plan_action",csrf=token,action="plan_supply",plan_id=pending["plan_id"],revision=plan["plan"]["revision"],operation_id=supplied["operation_id"],request=json.dumps(supplied),bindings="[]"),cookie)
        p=operation(dict(action="plan_inspect",plan_id=pending["plan_id"]))["plan"]
        assert p["steps"][0]["state"]=="available",p
        _,body=web(plan_route,dict(web_action="plan_action",csrf=token,action="plan_continue",plan_id=pending["plan_id"],revision=p["revision"]),cookie)
        p=operation(dict(action="plan_inspect",plan_id=pending["plan_id"]))["plan"]
        assert p["steps"][0]["state"]=="ready" and "Open operation" in body,p
        step=p["steps"][0]["intent"]
        web(dict(view="operation",instance="fixture",operation_id=step["operation_id"]),
            dict(web_action="operation_action",csrf=token,action="execute",operation_id=step["operation_id"],revision=step["revision"],approval=step["approval"]),cookie)
        _,body=web(dict(view="history",kind="plans",instance="fixture",search="Owner fixture"),cookie=cookie)
        assert pending["title"] in body and "1 / 1" in body,body[-2000:]
        # A real dependent Owner operation must present the same available
        # actions as admission. Lose only its upstream CRM receipt in this
        # owned fixture; restore it and execute the originally reviewed step.
        upstream=proposal()
        downstream=dict(operation="registry",action="preview",kind="economics",
                        operation_id=uuid.uuid4().hex,record_id="owner-binding-"+uuid.uuid4().hex,
                        change="upsert",record=dict(route="standard",proposal_id=None))
        deps=dict(action="plan_prepare",plan_id=uuid.uuid4().hex,title="Dependency fixture",
                  steps=[dict(operation_id=upstream["operation_id"],request=upstream),
                         dict(operation_id=downstream["operation_id"],request=downstream,
                              depends_on=[upstream["operation_id"]],bindings=[{"from":upstream["operation_id"],"target":"record.proposal_id"}])])
        p=operation(deps)["plan"]
        p=operation(dict(action="plan_continue",plan_id=p["plan_id"],revision=p["revision"]))["plan"]
        a=p["steps"][0]["intent"]
        assert operation(dict(action="execute",operation_id=a["operation_id"],revision=a["revision"],approval=a["approval"]))["ok"]
        p=operation(dict(action="plan_continue",plan_id=p["plan_id"],revision=p["revision"]))["plan"]
        b=p["steps"][1]["intent"]
        assert b["state"]=="ready" and b["request"]["record"]["proposal_id"]==upstream["record_id"],b
        route_b=dict(view="operation",instance="fixture",operation_id=b["operation_id"])
        execute_b=dict(web_action="operation_action",action="execute",csrf=token,operation_id=b["operation_id"],
                       revision=b["revision"],approval=b["approval"])
        assert "Execute reviewed operation" in web(route_b,cookie=cookie)[1]
        aid=a["operation_id"]
        raw=sql(f"SELECT HEX(result) FROM growth_operation WHERE operation_id='{aid}'",crm).strip()
        sql(f"UPDATE growth_operation SET result=NULL WHERE operation_id='{aid}'",crm)
        try:
            body=web(route_b,cookie=cookie)[1]
            assert 'Plan dependency: plan_dependency_unconfirmed' in body and 'name="action" value="execute"' not in body,body[-3000:]
            assert "plan_dependency_unconfirmed" in web(route_b,execute_b,cookie)[1]
            assert inspect(b)["state"]=="ready" and inspect(b)["receipt"] is None
        finally:sql(f"UPDATE growth_operation SET result=UNHEX('{raw}') WHERE operation_id='{aid}'",crm)
        assert "Execute reviewed operation" in web(route_b,cookie=cookie)[1]
        web(route_b,execute_b,cookie)
        assert inspect(b)["state"]=="crm_committed"
        assert inspect(b)["executed_by"]["transport"]=="web"
        assert operation(dict(action="plan_inspect",plan_id=p["plan_id"]))["plan"]["state"]=="completed"
        print("OWNER_PLAN_DEPENDENCY_PASS actual Owner FPM action parity, missing receipt, preserved intent and same reviewed continuation",flush=True)
        # Guided preparation keeps the exact invalid form on error, then
        # corrects it without changing the stable plan reference.
        guided=dict(view="catalog",command="operations",subaction="plan_prepare")
        gid=uuid.uuid4().hex
        guided_form={"web_action":"run_guided","form_complete":"1","csrf":token,"instance":"fixture","method":"POST",
                     "typed[action]":'"plan_prepare"',"typed[plan_id]":gid,"typed[title]":"Guided retained title","typed[steps]":"[invalid"}
        _,body=web(guided,guided_form,cookie)
        assert "invalid_json" in body and gid in body and "Guided retained title" in body and "[invalid" in body,body[-3000:]
        guided_form["typed[steps]"]=json.dumps([dict(operation_id=uuid.uuid4().hex,request=None,missing_input="Decide")])
        _,body=web(guided,guided_form,cookie)
        assert "Open plan" in body and operation(dict(action="plan_inspect",plan_id=gid))["ok"],body[-3000:]
        def read_result(body):
            from html import unescape
            value=re.search(r'<summary>Response JSON</summary><pre>(.*?)</pre>',body,re.S)
            assert value,body[-2000:]
            return json.loads(unescape(value.group(1)))
        def guided_request(command,subaction,method,fields,variant=None):
            route_g=dict(view="catalog",command=command)
            if subaction is not None:route_g["subaction"]=subaction
            if variant is not None:route_g["variant"]=str(variant)
            form_g={"web_action":"run_guided","form_complete":"1","csrf":token,"instance":"fixture","method":method}
            form_g.update({"typed["+k+"]":v for k,v in fields.items()})
            return read_result(web(route_g,form_g,cookie)[1])
        result=guided_request("capabilities",None,"GET",{"index":"true"},0)
        assert result["ok"] and "operations" in result["commands"],result
        result=guided_request("operations","inspect","GET",{"action":'"inspect"',"operation_id":b["operation_id"]})
        assert result["ok"] and result["intent"]==inspect(b),result
        result=guided_request("campaign_operations","registry","POST",
                              {"operation":'"registry"',"action":'"list"',"kind":'"proposal"',"record_id":upstream["record_id"]},0)
        assert result["ok"] and len(result["items"])==1 and result["items"][0]["id"]==upstream["record_id"],result
        new_guided=proposal()
        result=guided_request("campaign_operations","registry","POST",
                              {"operation":'"registry"',"action":'"preview"',"kind":'"proposal"',"change":'"upsert"',
                               "record_id":new_guided["record_id"],"operation_id":new_guided["operation_id"],
                               "record":json.dumps(new_guided["record"])},1)
        assert result["ok"] and result["intent"]["state"]=="ready" and result["intent"]["request"]==new_guided,result
        assert not sql("SELECT proposal_id FROM growth_planning_proposal WHERE proposal_id='"+new_guided["record_id"]+"'",crm).strip()
        result=guided_request("customers",None,"GET",{"limit":"1","offset":"0","filters":'{}'})
        assert result["ok"],result
        print("OWNER_GUIDED_SUBMISSION_PASS actual schema-driven discovery, typed read, registry list, durable preview and customer query",flush=True)
        from qualify_catalog_submissions import qualify_catalog_submissions
        qualify_catalog_submissions(web,cookie,token,api_request,scheduled,prepare,operation)
        # Real Owner workspace: authorization, nested typed input, exact
        # result projection, customer navigation and semantic report parity.
        overview,overview_html=web(dict(view="overview"),cookie=cookie)
        assert "Overview</h1>" in overview_html and "Source cutoff" in overview_html
        assert "script-src 'nonce-" in overview["Content-Security-Policy"]
        # Verify the dedicated projections against the actual shared dispatcher.
        for cmd in ("lifecycle","segments","status","review_status"):
            route_overview=dict(view="overview",command=cmd,instance="fixture")
            # Match the Owner's authorized source scope. The wider preparer
            # legitimately receives installation-wide planning policy metadata.
            expected=api_request(cmd,"fixture",auth="fixture-durable-reader")
            _,rendered=web(route_overview,cookie=cookie)
            observed=read_result(rendered)
            assert observed["ok"] and expected["ok"],(cmd,observed,expected)
            assert set(observed["instances"])=={"fixture"},observed
            row=observed["instances"]["fixture"]
            compare=expected["instances"]["fixture"]
            for key in ("source_cutoff","last_success_at","snapshot_semantics_current"):
                assert row.get(key)==compare.get(key),(cmd,key,row,compare)
            for key in ("lifecycle","segments","review_report"):
                if key in compare:assert row[key]==compare[key],(cmd,key)
            assert 'class="result-panel"' not in rendered
        assert 'class="overview-kpi"' in overview_html and 'class="overview-bar"' in overview_html
        denied=web(dict(view="overview",instance="peer"),cookie=cookie)[1]
        assert "instance_not_authorized" in denied and 'class="overview-bar"' not in denied
        for cmd,status_key in (("refresh","refresh"),("review","review")):
            route_overview=dict(view="overview",command=cmd,instance="fixture")
            _,rendered=web(route_overview,cookie=cookie)
            assert "Current retained status" in rendered
            form_overview=dict(web_action="run_workspace",csrf=token,instance="fixture",form_complete="1")
            result=read_result(web(route_overview,form_overview,cookie)[1])
            assert result["ok"] and result["instances"]["fixture"][status_key]=="success",result
        # Actual scoped missing-source response; no new snapshot is published
        # by merely opening the Overview. Preserve the existing peer fixture.
        saved_peer=copy.deepcopy(cfg["instances"]["peer"])
        try:
            cfg["owner_web"]["instances"]["peer"]={"actor":9002,"primary":9001}
            cfg["instances"]["peer"]["source"]["database"]="unavailable_synthetic_source"
            save(cfg)
            _,partial=web(dict(view="overview"),cookie=cookie)
            partial_result=read_result(partial)
            assert not partial_result["ok"] and set(partial_result["instances"])=={"fixture","peer"},partial_result
            assert partial_result["instances"]["peer"]["source_cutoff"] is None,partial_result
            assert "Known subtotal" in partial and "1 of 2 sources" in partial and "Unavailable" in partial
        finally:
            cfg["instances"]["peer"]=saved_peer
            del cfg["owner_web"]["instances"]["peer"]
            save(cfg)
        cfg["owner_web"]["capabilities"]=["read"];save(cfg)
        assert "does not have the maintain capability" in web(dict(view="overview",command="refresh"),cookie=cookie)[1]
        cfg["owner_web"]["capabilities"]=["read","maintain","coordinate"];save(cfg)
        print("OWNER_OVERVIEW_PASS scoped retained data parity, explicit maintenance, and authorization",flush=True)
        from html import unescape
        import time
        def workspace_result(route,fields):
            form=[("web_action","run_workspace"),("form_complete","1"),("csrf",token),("instance","fixture"),*fields]
            _,body=web(route,form,cookie)
            match=re.search(r'<summary>Response JSON</summary><pre>(.*?)</pre>',body,re.S)
            assert match,body[-3000:]
            return json.loads(unescape(match.group(1))),body
        customers_route=dict(view="customers",command="customers")
        customer_query={"filters":{"min_spend_toman":0},"limit":1}
        observed,body=workspace_result(customers_route,[("ws[filters][min_spend_toman]","0"),("ws[limit]","1")])
        assert observed["ok"] and observed["instances"]["fixture"]["page"]["rows"],observed
        assert "Retained service net (Toman)" in body and "Next page" in body,body[-3000:]
        assert "customer_id=" in body and "Response JSON" in body
        # A malformed typed input is not discarded or converted to a different
        # value; keep it in the submitted field for repair.
        _,invalid=web(customers_route,dict(web_action="run_workspace",form_complete="1",csrf=token,instance="fixture",
                                           **{"ws[limit]":"broken"}),cookie)
        assert "invalid_json" in invalid and 'value="broken"' in invalid
        profile,body=workspace_result(dict(view="customers",command="customer"),
            [("ws[customer_id]","1001"),("ws[section]",'"profile"')])
        assert profile["ok"] and "customer" in profile["instances"]["fixture"]
        now=int(time.time())
        analytics_query=dict(dataset="purchase_events",mode="aggregate",start=now-30*86400,end_exclusive=now+1,
                             group_by=["route"],metrics=["positive_events","net_toman"])
        expected=api_request("analytics","fixture",method="POST",body=analytics_query)
        assert expected["ok"],expected
        report,body=workspace_result(dict(view="analytics",command="analytics",variant="0"),
            [("ws[dataset]",'"purchase_events"'),("ws[mode]",'"aggregate"'),
             ("ws[start]",str(analytics_query["start"])),("ws[end_exclusive]",str(analytics_query["end_exclusive"])),
             ("ws[group_by][]",'"route"'),("ws[metrics][]",'"positive_events"'),("ws[metrics][]",'"net_toman"')])
        a=report["instances"]["fixture"]["analytics"];b=expected["instances"]["fixture"]["analytics"]
        assert report["ok"] and a["result_sha256"]==b["result_sha256"] and a["page"]==b["page"],report
        library,body=workspace_result(dict(view="campaigns",command="campaign_operations",subaction="list",variant="1"),
            [("ws[operation]",'"list"'),("ws[mode]",'"segment"')])
        assert library["ok"] and library["list"]["items"],library
        assert "Inspect</button>" in body and "Prepare edit</button>" in body and "New working definition</button>" in body
        # Nested Native request forms preserve exact quotes and audience semantics.
        q={"requests":[{"route":"standard","customer_id":1001,"plan_id":7}],"view":"summary"}
        api_quote=api_request("commercial_quote","fixture",method="POST",body=q)
        quote,_=workspace_result(dict(view="campaigns",command="commercial_quote",variant="0"),[
            ("ws[requests][items][0][value][variant]","0"),
            ("ws[requests][items][0][value][choices][0][route]",'"standard"'),
            ("ws[requests][items][0][value][choices][0][customer_id]","1001"),
            ("ws[requests][items][0][value][choices][0][plan_id]","7"),
            ("ws[view]",'"summary"')])
        assert api_quote["ok"] and quote["ok"],(api_quote,quote)
        assert quote["quote"]["result_sha256"]==api_quote["quote"]["result_sha256"],quote
        q={"definition":{"kind":"users","ids":[1001,1002]},"purpose":"marketing"}
        api_audience=api_request("audience_preview","fixture",method="POST",body=q)
        audience,_=workspace_result(dict(view="campaigns",command="audience_preview",variant="0"),[
            ("ws[definition][variant]","1"),("ws[definition][choices][1][kind]",'"users"'),
            ("ws[definition][choices][1][ids][lines]","1001\n1002"),("ws[purpose]",'"marketing"')])
        assert audience["ok"] and api_audience["ok"] and audience["scope"]["observed_members"]==api_audience["scope"]["observed_members"],audience
        # A compound audience uses the same Native predicate tree, not a
        # reconstructed membership list. Discover UI branch identities.
        group={"kind":"all","conditions":[{"kind":"users","ids":[1001,1002]},
            {"kind":"activity","metrics":["buy"],"measure":"count","operator":"at_least","value":0}]}
        group_api=api_request("audience_preview","fixture",method="POST",body={"definition":group,"purpose":"marketing"})
        _,shape=web(dict(view="campaigns",command="audience_preview",variant="0"),cookie=cookie)
        group_variant=re.search(r'<option value="(\d+)"[^>]*>Combine conditions \(ALL / ANY\)</option>',shape).group(1)
        activity_variant=re.search(r'<option value="(\d+)"[^>]*>Activity</option>',shape).group(1)
        gp=f"ws[definition][choices][{group_variant}]"
        c0=gp+"[conditions][items][0][value]"
        c1=gp+"[conditions][items][1][value]"
        grouped,_=workspace_result(dict(view="campaigns",command="audience_preview",variant="0"),[
            ("ws[definition][variant]",group_variant),(gp+"[kind]",'"all"'),
            (c0+"[variant]","1"),(c0+"[choices][1][kind]",'"users"'),
            (c0+"[choices][1][ids][lines]","1001\n1002"),
            (c1+"[variant]",activity_variant),(c1+f"[choices][{activity_variant}][kind]",'"activity"'),
            (c1+f"[choices][{activity_variant}][metrics][]",'"buy"'),
            (c1+f"[choices][{activity_variant}][measure]",'"count"'),
            (c1+f"[choices][{activity_variant}][operator]",'"at_least"'),
            (c1+f"[choices][{activity_variant}][value]","0"),("ws[purpose]",'"marketing"')])
        assert grouped["ok"] and group_api["ok"],(grouped,group_api)
        assert grouped["scope"]["observed_members"]==group_api["scope"]["observed_members"],grouped
        _,incomplete=web(customers_route,dict(web_action="run_workspace",csrf=token,instance="fixture",
                                             **{"ws[limit]":"1"}),cookie)
        assert "owner_request_incomplete" in incomplete
        # Authoring begins from the real Native draft. Keep its identity and
        # exact retained fields; preview prepares an intent without source effects.
        loaded,body=workspace_result(dict(view="campaigns",command="campaign_operations",subaction="prepare"),
            [("ws[operation]",'"prepare"'),("ws[mode]",'"segment"')])
        assert loaded["ok"] and "Review a working definition" in body,body[-3000:]
        assert "ws[draft][edits][title][_text]" in body and "Prepare review" in body
        assert "Source instance" in body and "Working operation reference" in body
        native=loaded["draft"]
        oid=uuid.uuid4().hex
        authored,body=workspace_result(dict(view="campaigns",command="campaign_operations",subaction="preview"),[
            ("ws[operation]",'"preview"'),("ws[operation_id]",oid),("ws[action]",'"save"'),
            ("ws[draft][_native_base]",json.dumps(native)),
            ("ws[draft][edits][title][_text]","Owner synthetic segment"),
            ("ws[draft][edits][definition][variant]","1"),
            ("ws[draft][edits][definition][choices][1][kind]",'"users"'),
            ("ws[draft][edits][definition][choices][1][ids][lines]","1001\n1002")])
        expected_draft=dict(native,title="Owner synthetic segment",definition=dict(kind="users",ids=[1001,1002]))
        assert authored["ok"] and authored["intent"]["state"]=="ready",authored
        assert authored["intent"]["request"]["draft"]==expected_draft and "Open operation" in body,authored
        assert (source_digest(),peer_digest())==before
        # Workspace transport does not confer privileges beyond the same Owner
        # session, even though the UI exposes the complete command catalogue.
        _,denied=web(customers_route,dict(web_action="run_workspace",form_complete="1",csrf=token,instance="peer",
                                          **{"ws[limit]":"1"}),cookie)
        assert "instance_not_authorized" in denied
        print("OWNER_WORKSPACE_PASS real FPM overview, typed filters, customer profile, analytics API parity, Native list, input retention and instance scope",flush=True)
        # Import standalone typed preview and query JSON with explicit
        # context; no persisted operation until the actual Run action.
        new=proposal()
        _,body=web(console,dict(web_action="import_request",csrf=token,instance="fixture",**{"import":json.dumps(new)}),cookie)
        assert new["operation_id"] in body and "Result</h2>" not in body
        assert not operation(dict(action="inspect",operation_id=new["operation_id"]))["ok"]
        _,body=web(console,dict(web_action="import_request",csrf=token,command="capabilities",method="GET",**{"import":'{"index":true}'}),cookie)
        assert 'index' in body and 'Result</h2>' not in body
        _,body=web(console,dict(web_action="import_request",csrf=token,**{"import":"curl -XPOST --header='Authorization: Bearer synthetic-import-secret' --json='"+json.dumps(new)+"' --url=https://fixture.local/api.php?command=campaign_operations&instance=fixture"}),cookie)
        # URL must be quoted in shell-form syntax; unquoted ampersands
        # are not supported in a single CRM request.
        assert "owner_import_unsupported_curl" in body
        _,body=web(console,dict(web_action="import_request",csrf=token,**{"import":"curl -XPOST --header='Authorization: Bearer synthetic-import-secret' --json='"+json.dumps(new)+"' --url='https://fixture.local/api.php?command=campaign_operations&instance=fixture'"}),cookie)
        assert new["operation_id"] in body and "synthetic-import-secret" not in body,body[-2000:]
        assert "Capability Catalog" in web(dict(view="catalog"),cookie=cookie)[1]
        assert "Settings" in web(dict(view="settings"),cookie=cookie)[1]
        assert before==(source_digest(),peer_digest())
        web(dict(view="settings"),dict(web_action="logout",csrf=token),cookie,status=303)
        assert "Sign in" in web(route,cookie=cookie)[1]
        from qualify_owner_browser import qualify_owner_browser
        qualify_owner_browser(work,env,app,operation,prepare,inspect,proposal)
        assert before==(source_digest(),peer_digest())
        from qualify_owner_browser import qualify_owner_draft_browser
        qualify_owner_draft_browser(work,env,app,operation,prepare,inspect,api_request,sql,source_digest,peer_digest)
        print("OWNER_WEB_PASS actual FPM session, HTTPS, CSRF, deep link, current authority, scoped search, exact execution/replay, import, durable console, plan filtering/supply/continue, retained guided input",flush=True)
    finally:
        cfg.clear();cfg.update(original);save(cfg)
