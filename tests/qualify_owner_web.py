"""Exercise the actual optional Owner entry point on the owned FPM fixture."""
import copy
import json
import re
import subprocess
import uuid
from urllib.parse import urlencode


def qualify_owner_web(work,env,app,config,cfg,operation,prepare,inspect,source_digest,peer_digest,sql,crm):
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
        p=subprocess.run(["cgi-fcgi","-bind","-connect",str(work/"api.sock")],env=args,input=payload,
                         capture_output=True,check=True,timeout=90)
        raw=p.stdout.decode().replace("\r\n","\n")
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
        # Guided preparation keeps the exact invalid form on error, then
        # corrects it without changing the stable plan reference.
        guided=dict(view="catalog",command="operations",subaction="plan_prepare")
        gid=uuid.uuid4().hex
        guided_form={"web_action":"run_guided","csrf":token,"instance":"fixture","method":"POST",
                     "typed[action]":'"plan_prepare"',"typed[plan_id]":gid,"typed[title]":"Guided retained title","typed[steps]":"[invalid"}
        _,body=web(guided,guided_form,cookie)
        assert "invalid_json" in body and gid in body and "Guided retained title" in body and "[invalid" in body,body[-3000:]
        guided_form["typed[steps]"]=json.dumps([dict(operation_id=uuid.uuid4().hex,request=None,missing_input="Decide")])
        _,body=web(guided,guided_form,cookie)
        assert "Open plan" in body and operation(dict(action="plan_inspect",plan_id=gid))["ok"],body[-3000:]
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
        print("OWNER_WEB_PASS actual FPM session, HTTPS, CSRF, deep link, current authority, scoped search, exact execution/replay, import, durable console, plan filtering/supply/continue, retained guided input",flush=True)
    finally:
        cfg.clear();cfg.update(original);save(cfg)
