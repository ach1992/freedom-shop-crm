"""Optional real Chromium qualification over an isolated loopback HTTPS
fixture. Uses the same actual PHP-FPM and MariaDB as qualify_owner_web.
No production config, browser dependency in product or public listener."""
import os
import json
import uuid
import time
from contextlib import contextmanager
import pathlib
import ssl
import subprocess
from fixture_http import fixture_request
import threading
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from urllib.parse import urlsplit

ROOT=pathlib.Path(__file__).resolve().parents[1]


@contextmanager
def owner_browser_bridge(work,env,app):
    key=work/"owner-browser.key"
    cert=work/"owner-browser.crt"
    subprocess.run(["openssl","req","-x509","-newkey","rsa:2048","-nodes",
                    "-keyout",str(key),"-out",str(cert),"-days","1",
                    "-subj","/CN=localhost","-addext","subjectAltName=DNS:localhost,IP:127.0.0.1"],
                   stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL,check=True,timeout=15)
    key.chmod(0o600)
    class Handler(BaseHTTPRequestHandler):
        def log_message(self,*args):
            pass
        def request_owner(self):
            uri=urlsplit(self.path)
            if uri.path!="/owner.php":
                self.send_error(404)
                return
            body=self.rfile.read(int(self.headers.get("Content-Length","0"))) if self.command=="POST" else b""
            args=dict(env,SCRIPT_FILENAME=str(app/"owner.php"),SCRIPT_NAME="/owner.php",
                      DOCUMENT_ROOT=str(app),REQUEST_METHOD=self.command,QUERY_STRING=uri.query,
                      REQUEST_URI=self.path,SERVER_PROTOCOL="HTTP/1.1",
                      SERVER_NAME="localhost",SERVER_PORT=str(self.server.server_port),
                      HTTPS="on",REMOTE_ADDR="127.0.0.1",CONTENT_LENGTH=str(len(body)),
                      CONTENT_TYPE=self.headers.get("Content-Type","application/x-www-form-urlencoded"))
            if self.headers.get("Cookie"):
                args["HTTP_COOKIE"]=self.headers["Cookie"]
            raw=fixture_request(work/"api.sock",args,body,timeout=90)
            if b"\r\n\r\n" in raw:
                head,payload=raw.split(b"\r\n\r\n",1)
            else:
                head,payload=raw.split(b"\n\n",1)
            pairs=[line.decode().split(": ",1) for line in head.splitlines()]
            code=next((int(v.split()[0]) for k,v in pairs if k.lower()=="status"),200)
            self.send_response(code)
            for k,v in pairs:
                if k.lower() not in ("status","content-length","connection","transfer-encoding"):
                    self.send_header(k,v)
            self.send_header("Content-Length",str(len(payload)))
            self.end_headers()
            self.wfile.write(payload)
        do_GET=request_owner
        do_POST=request_owner
    server=ThreadingHTTPServer(("127.0.0.1",0),Handler)
    tls=ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
    tls.load_cert_chain(cert,key)
    server.socket=tls.wrap_socket(server.socket,server_side=True)
    thread=threading.Thread(target=server.serve_forever,daemon=True)
    thread.start()
    try:
        yield f"https://127.0.0.1:{server.server_port}/owner.php"
    finally:
        server.shutdown()
        server.server_close()
        thread.join(timeout=5)


def run_browser_fixture(runtime,filename,base,*args):
    runtime=pathlib.Path(runtime).resolve()
    child_env=dict(os.environ,PLAYWRIGHT_BROWSERS_PATH=str(runtime/"browsers"))
    command=[str(runtime/"node/bin/node"),str(ROOT/"tests/fixtures"/filename),
             str(runtime/"node_modules/playwright"),base,*args]
    result=subprocess.run(command,env=child_env,text=True,capture_output=True,timeout=90)
    print(result.stdout,end="",flush=True)
    if result.returncode:
        raise RuntimeError(result.stderr[-5000:])
    return result.stdout


def owner_cohort_fixture_facts(sql):
    """Independent oracle inputs from the owned fixture's raw source rows.

    No CRM report, compiled journey query, rendered values, or cohort
    accumulator is used. The small fixture includes legacy terminal sales
    and original Native checkout/renewal receipts. Validate the latter
    against their own debit/refund identities before treating them as sales.
    Pass only the dated observations and account facts needed for the
    browser's independent horizon calculation.
    """
    from collections import defaultdict
    def rows(table,columns):
        return [json.loads(line) for line in sql(f"SELECT JSON_ARRAY({columns}) FROM {table}").splitlines()]
    users={uid:(str(reg),admin,agent) for uid,reg,admin,agent in rows("users","userid,date,isAdmin,is_agent")}
    operations={r[0]:r for r in rows("service_operations",
        "id,userid,user_row_id,CAST(command_kind AS CHAR),CAST(command_ref AS CHAR),kind,stage,price_toman,debit_entry_id,refund_entry_id,FLOOR(UNIX_TIMESTAMP(created_at))")}
    ledger={r[0]:r[1:] for r in rows("wallet_entries",
        "id,userid,user_row_id,CAST(source_kind AS CHAR),CAST(source_ref AS CHAR),leg,delta_toman")}
    paid_states={"paid","approved","auto_cart_approved","paid_with_wallet"}
    events=defaultdict(list);unknown=defaultdict(list)
    def route(kind):
        kind=(kind or "").upper()
        return {"BUY_SUB":"buy","RENEW_ACCOUNT":"renew"}.get(kind,
            "volume" if kind.startswith("INCREASE_VOLUME_") else "time" if kind.startswith("INCREASE_DAY_") else None)
    def record(uid,at,kind,amount):
        if amount>0:events[uid].append([int(at or 0),kind,int(amount)])
    def bound(op,at,kind):
        oid,uid,row,command,ref,_,_,price,debit,refund,_=op
        expected=(uid,row,"service_debit",str(oid),0,-price)
        debit_ok=(price==0 and debit is None) or tuple(ledger.get(debit,()))==expected
        refunded=ledger.get(refund)
        refund_ok=refund is None or (refunded is not None and
            tuple(refunded[:5])==(uid,row,"service_refund",str(oid),0) and 0<refunded[5]<=price)
        if not (debit_ok and refund_ok):
            unknown[uid].append(int(at or 0))
            return
        record(uid,at,kind,price-(refunded[5] if refund is not None else 0))
    for pid,uid,typ,amount,at,state,link in rows("pays","id,user_id,type,price,request_date,state,checkout_operation_id"):
        kind=route(typ)
        if kind is None or state.lower() not in paid_states:continue
        if link is None:
            record(uid,at,kind,amount)
            continue
        op=operations.get(link)
        if op is not None and (op[1],op[3],op[4],op[5],op[6])==(
            uid,"checkout",str(pid),{"buy":"BUY","renew":"RENEW","volume":"ADD_VOLUME","time":"ADD_TIME"}[kind],"completed"):
            bound(op,at,kind)
    for op in operations.values():
        if (op[3],op[5],op[6])==("automatic_renewal","RENEW","completed"):
            bound(op,op[10],"auto")
    # Accounts without any positive sale cannot enter a first-BUY cohort.
    # Do not include the unrelated large no-purchase scale fixture in argv.
    return [{"id":uid,"registered":reg,"staff":bool(admin or agent==1),
             "events":events[uid],"unknown":unknown[uid]}
            for uid,(reg,admin,agent) in sorted(users.items()) if uid in events]


def qualify_owner_browser(work,env,app,operation,prepare,inspect,proposal,sql):
    runtime=os.environ.get("CRM_BROWSER_RUNTIME")
    if not runtime:
        return
    with owner_browser_bridge(work,env,app) as base:
        intent=prepare(proposal())
        run_browser_fixture(runtime,"owner_browser.cjs",base,intent["operation_id"],json.dumps(owner_cohort_fixture_facts(sql),separators=(",",":")))
        state=inspect(intent)
        assert state["state"]=="crm_committed" and state["executed_by"]["transport"]=="web",state
        assert len(state["attempts"])==1,state
        print("OWNER_BROWSER_PASS actual Chromium HTTPS, keyboard navigation, scoped records, responsive reflow, exact commit and reload",flush=True)


def qualify_owner_draft_browser(work,env,app,operation,prepare,inspect,api_request,sql,source_digest,peer_digest):
    """Reviewer F1/F2: real Native definitions, browser form submission,
    durable readback and unchanged source throughout previews."""
    runtime=os.environ.get("CRM_BROWSER_RUNTIME")
    if not runtime:
        return

    def native_prepare(mode,identity=None):
        body=dict(operation="prepare",mode=mode)
        if identity is not None: body["id"]=identity
        result=api_request("campaign_operations","fixture",method="POST",body=body)
        assert result["ok"],result
        return result["draft"]

    def execution(intent):
        return dict(action="execute",operation_id=intent["operation_id"],
                    revision=intent["revision"],approval=intent["approval"])

    def create(mode,**changes):
        draft=native_prepare(mode)
        draft.update(changes)
        action="apply" if mode in ("segment","trial") else "activate"
        intent=prepare(dict(operation="preview",operation_id=uuid.uuid4().hex,action=action,draft=draft))
        assert intent["state"]=="ready",intent
        result=operation(execution(intent))
        assert result["ok"] and result["intent"]["state"]=="native_committed",result
        return native_prepare(mode,result["intent"]["receipt"]["id"])

    peer_before=peer_digest()
    # Use the actual Native writer, not fabricated HTML or a mock draft.
    segments=[]
    for title in ("Summer\ncampaign \u0633\u0644\u0627\u0645","Summer\rcampaign \u65e5\u672c",
                  "Summer\r\ncampaign \U0001f642"):
        segment=create("segment",title=title,definition={"kind":"users","ids":[1001]})
        assert segment["title"]==title,segment
        segments.append(segment)
    now=int(time.time())
    coupon=create("coupon",title="Owner quota fixture",code="OWNER_BROWSER_QUOTA",
                  type="percent",amount=10,remaining=20,start=now-60,end=now+86400,
                  schedule_changed=True)
    assert coupon["remaining"]==coupon["original_remaining"]==20 and not coupon["remaining_changed"],coupon
    assert not coupon["schedule_changed"],coupon
    campaign=create("campaign",title="Owner exact empty fixture",type="percent",amount=5,
                    config={"routes":["standard"],"stack":False,"segments":[segments[0]["id"]]},
                    remaining=20)
    assert campaign["code"]=="",campaign
    source=api_request("campaign_operations","fixture",method="POST",body={"operation":"capabilities","source":True})
    assert source["ok"],source
    trial_case=None
    if source["source_features"].get("trial_offers")=="supported":
        sql("""INSERT INTO server_plans(id,catid,server_id,title,duration_seconds,volume_bytes,
            price,descr,active,date,provider_group_ids)
            VALUES (77002,1,2,'Owner browser plan',86400,1073741824,0,'fixture',1,'fixture','[1]')""")
        terms=dict(name="Owner browser trial",group_id=segments[0]["id"],plan_id=77002,server_id=2,
                   volume_bytes=524288000,duration_seconds=43200,eligibility="both",priority=1,
                   status="paused",starts_at=None,ends_at=None)
        offer=create("trial",title=terms["name"],terms=terms)
        terms["name"]="Replacement destination"
        replacement=create("trial",title=terms["name"],terms=terms)
        trial_case=dict(offer=offer["id"],replacement=replacement["id"],group=terms["group_id"],plan=terms["plan_id"])
    conditional_campaign=None
    if source["source_contracts"]["commercial_conditions"]["support"]=="supported":
        conditional_campaign=create("campaign",title="Owner exact commercial fixture",type="percent",amount=5,
            config={"routes":["renew"],"stack":False,"segments":[segments[0]["id"]],
                    "subject_conditions":{"kind":"subject_auto_renew","value":True},
                    "transaction_conditions":{"kind":"transaction_method","value":["wallet"]}},remaining=20)
    # Exercise exact literal searches on actual Native promotion and
    # broadcast-library records, not just an isolated form serializer.
    search_campaigns=[]
    for title in ("Search LF\ncampaign سلام","Search CR\rcampaign 日本","Search CRLF\r\ncampaign 🙂"):
        record=create("campaign",title=title,type="percent",amount=5,
                      config={"routes":["standard"],"stack":False,"segments":[segments[0]["id"]]},
                      remaining=20)
        assert record["title"]==title,record
        search_campaigns.append(record)
    # Exercise a real clock boundary independently of the duration of
    # earlier qualification suites. Capture a scheduled Native campaign
    # and then read it again through the actual browser after activation.
    boundary_start=int(time.time())+15
    boundary=create("campaign",title="Search scheduled boundary fixture",type="percent",amount=5,
                    config={"routes":["standard"],"stack":False,"segments":[segments[0]["id"]]},
                    start=boundary_start,end=boundary_start+86400,schedule_changed=True,remaining=20)
    boundary_query=dict(operation="list",mode="campaign",search=boundary["title"],archived=False)
    boundary_response=api_request("campaign_operations","fixture",method="POST",body=boundary_query)
    assert boundary_response["ok"],boundary_response
    boundary_row=next(row for row in boundary_response["list"]["items"] if row["id"]==boundary["id"])
    assert boundary_row["status"]=="scheduled",boundary_row
    search_cases=[]
    for record in [campaign,*search_campaigns,*segments]:
        q=dict(operation="list",mode=record["mode"],search=record["title"],archived=False)
        result=api_request("campaign_operations","fixture",method="POST",body=q)
        assert result["ok"] and record["id"] in [r["id"] for r in result["list"]["items"]],(q,result)
        search_cases.append(dict(query=q,expected=result["list"],identity=record["id"]))
    for q in (dict(operation="list",mode="campaign",search="",archived=False),
              dict(operation="list",mode="drafts",search="Search\r\nسلام",draft_mode="segment"),
              dict(operation="list",mode="campaign",search="Missing\x00\t\x7f",archived=True)):
        result=api_request("campaign_operations","fixture",method="POST",body=q)
        assert result["ok"],result
        search_cases.append(dict(query=q,expected=result["list"]))
    search_cases.append(dict(query=boundary_query,expected=boundary_response["list"],identity=boundary["id"]))
    # The source clock, not a mutated or fabricated expected row, establishes
    # the active state. Earlier API checks use the same physical record.
    time.sleep(max(0,boundary_start-time.time()+0.1))
    before=(source_digest(),peer_digest())
    assert before[1]==peer_before
    with owner_browser_bridge(work,env,app) as base:
        search_stdout=run_browser_fixture(runtime,"owner_campaign_search_browser.cjs",base,json.dumps(search_cases))
        search_result=json.loads(next(line.removeprefix("OWNER_CAMPAIGN_EXACT_SEARCH_BROWSER ")
            for line in search_stdout.splitlines() if line.startswith("OWNER_CAMPAIGN_EXACT_SEARCH_BROWSER ")))
        observations=search_result.pop("statusObservations")
        assert any(o["case"]==len(search_cases)-1 and o["id"]==boundary["id"] and o["status"]=="active"
                   for o in observations),observations
        # A scheduled promotion can cross its start boundary during the
        # complete browser suite. Confirm every changed status independently
        # against the same actual Native request; never ignore status or
        # relax exact identity, query, pagination and other field checks.
        current={}
        for observed in observations:
            idx=observed["case"]
            entry=search_cases[idx]
            assert entry["query"]["mode"]=="campaign",observed
            if idx not in current:
                response=api_request("campaign_operations","fixture",method="POST",body=entry["query"])
                assert response["ok"],response
                current[idx]=response["list"]
            previous=next(row for row in entry["expected"]["items"] if row["id"]==observed["id"])
            actual=next(row for row in current[idx]["items"] if row["id"]==observed["id"])
            assert actual==dict(previous,status=observed["status"]),(observed,previous,actual)
        assert before==(source_digest(),peer_digest())
        print("OWNER_CAMPAIGN_EXACT_SEARCH_PASS "+json.dumps(dict(search_result,verified_status_changes=len(observations))),flush=True)
        if trial_case:
            run_browser_fixture(runtime,"owner_trial_browser.cjs",base,json.dumps(trial_case))
            assert before==(source_digest(),peer_digest())
        stdout=run_browser_fixture(runtime,"owner_draft_browser.cjs",base,
            json.dumps(dict(segments=segments,coupon=coupon,campaign=campaign,conditional_campaign=conditional_campaign)))
    observed=json.loads(next(line.removeprefix("DRAFT_BROWSER_RESULTS ")
        for line in stdout.splitlines() if line.startswith("DRAFT_BROWSER_RESULTS ")))
    assert before==(source_digest(),peer_digest())
    # Inspect persisted intents through the independent existing API path.
    for entry in observed:
        intent=inspect(dict(operation_id=entry["id"]))
        assert intent["state"]=="ready" and intent["receipt"] is None and not intent["attempts"],intent
        assert intent["request"]["draft"]==entry["draft"] and intent["prepared_by"]["transport"]=="web",intent
        assert intent["preview"]["facts"]["remaining"]==entry["remaining"],intent
    replacement=inspect(dict(operation_id=next(entry["id"] for entry in observed if entry["case"]=="quota-change")))
    # Existing actor/role enforcement must also apply to the newly authored
    # promotion intent, before any Native effect.
    from qualify_durable_operations import READ,DENIED
    denied=operation(execution(replacement),token=READ,status=403)
    assert denied["error"]["code"]=="capability_not_authorized",denied
    assert not operation(execution(replacement),token=DENIED)["ok"]
    assert before==(source_digest(),peer_digest())
    # Fixture-only concurrent consumption simulation: expire_count is not
    # part of the editable revision. Native must reject stale replacement,
    # yet retaining capacity should observe the new live value.
    sql(f"UPDATE discounts SET expire_count=19 WHERE id={coupon['id']}")
    drift=(source_digest(),peer_digest())
    stale=operation(execution(replacement))
    assert not stale["ok"] and stale["intent"]["last_error"]["code"]=="promotion_capacity_changed",stale
    assert drift==(source_digest(),peer_digest())
    retained=inspect(dict(operation_id=next(entry["id"] for entry in observed if entry["case"]=="quota-unrelated")))
    refreshed=operation(dict(action="preview",operation_id=retained["operation_id"],revision=retained["revision"]))
    assert refreshed["ok"] and refreshed["intent"]["state"]=="ready",refreshed
    assert refreshed["intent"]["preview"]["facts"]["remaining"]==19,refreshed
    assert drift==(source_digest(),peer_digest())
    print("OWNER_DRAFT_BROWSER_PASS exact LF/CR/CRLF, Unicode, empty string, unchanged fields and intentional edits; real promotion quota, schedule, stale capacity, actor authorization and no Native preview effects",flush=True)


def qualify_update_browser(work,env,app,operation_id):
    runtime=os.environ.get("CRM_BROWSER_RUNTIME")
    if not runtime:
        return False
    with owner_browser_bridge(work,env,app) as base:
        run_browser_fixture(runtime,"update_browser.cjs",base,operation_id)
    return True


def qualify_focused_owner_browsers(work,env,payload,sql,source_digest,peer_digest,native_result,campaign_comparison_only=False):
    """Run focused Owner web and browser suites on a fresh Native fixture, without
    repeating unrelated durable-operation and migration qualification."""
    import copy
    import shutil
    from qualify_growth_api import fpm,configure_principal,TOKEN
    from qualify_durable_operations import READ,DENIED
    if not os.environ.get("CRM_BROWSER_RUNTIME"):
        raise RuntimeError("Focused Owner browser qualification requires CRM_BROWSER_RUNTIME")
    app=work/"focused-owner-app";app.mkdir()
    for name in ("api.php","owner.php"):
        shutil.copy2(ROOT/name,app/name)
    for name in ("src","scripts"):
        shutil.copytree(ROOT/name,app/name)
    (app/"config").mkdir(mode=0o700)
    cfg=copy.deepcopy(payload["crm"])
    binding={"fixture":{"actor":9002,"primary":9001}}
    configure_principal(cfg,TOKEN,"preparer",("read","maintain","coordinate"),binding)
    configure_principal(cfg,DENIED,"different",("read","coordinate"),{"fixture":{"actor":9001,"primary":9001}})
    configure_principal(cfg,READ,"observer",("read",),{"fixture":{}})
    password_hash=subprocess.check_output(["php","-r","echo password_hash($argv[1],PASSWORD_DEFAULT);","synthetic-owner-password"],text=True)
    cfg["owner_web"]=dict(username="fixture-owner",password_hash=password_hash,
        capabilities=["read","maintain","coordinate"],instances=binding,public_url="https://fixture.local/owner.php")
    config=app/"config/config.json";config.write_text(json.dumps(cfg));config.chmod(0o600)
    init=r"require $argv[1].'/src/runtime_gate.php'; growthGateMaintenance($argv[1],['kind'=>'fixture_init'],fn()=>true);"
    subprocess.run(["php","-r",init,str(app)],env=env,check=True,capture_output=True)
    from qualify_owner_campaigns import seed_campaign_measurement,qualify_campaign_views
    seed_campaign_measurement(app,env,cfg,native_result,sql)
    def ok(r):
        assert r["ok"],r
        return r
    with fpm(work,env,app,[i["native_root"] for i in cfg["instances"].values()]) as request:
        def operation(q,token=TOKEN,instance="fixture",status=200,method=None):
            m=method or ("GET" if q["action"] in ("inspect","list","plan_inspect","plan_list") else "POST")
            return request("operations",instance,method=m,auth=token,status=status,
                extra_query={"query":json.dumps(q)} if m=="GET" else None,body=q if m=="POST" else None)
        def prepare(q):
            return ok(operation(dict(action="prepare",request=q)))["intent"]
        def inspect(intent):
            return ok(operation(dict(action="inspect",operation_id=intent["operation_id"])))["intent"]
        def proposal():
            return dict(operation="registry",action="preview",kind="proposal",
                record_id="owner-fixture-"+uuid.uuid4().hex,operation_id=uuid.uuid4().hex,change="upsert",
                record=dict(behaviors=["single"],min_elapsed_days_exclusive=1700,max_elapsed_days_inclusive=1701))
        from qualify_owner_customers import seed_customer_browser_history
        seed_customer_browser_history(sql)
        if campaign_comparison_only:
            from qualify_owner_campaigns import qualify_campaign_comparisons
            qualify_campaign_comparisons(work,env,app,cfg,request,source_digest,peer_digest)
            return
        before=(source_digest(),peer_digest())
        for cmd in ("refresh","review"):
            assert ok(request(cmd,"fixture",method="POST"))["instances"]["fixture"][cmd]=="success"
        from qualify_owner_web import owner_fixture_web
        from qualify_owner_customers import qualify_customer_views,qualify_customer_browser
        web=owner_fixture_web(work,env,app)
        import re
        route=dict(view="customers")
        headers,body=web(route)
        cookie=headers["Set-Cookie"].split(";",1)[0]
        csrf=lambda body:re.search(r'name="csrf" value="([a-f0-9]{64})"',body).group(1)
        headers,_=web(route,dict(web_action="login",csrf=csrf(body),username="fixture-owner",password="synthetic-owner-password"),cookie,status=303)
        cookie=headers["Set-Cookie"].split(";",1)[0]
        token=csrf(web(route,cookie=cookie)[1])
        qualify_customer_views(web,cookie,token,request,cfg,lambda value:config.write_text(json.dumps(value)),populated=True)
        qualify_campaign_views(web,cookie,token,request,native_result)
        from qualify_owner_analytics import qualify_analytics_views,qualify_analytics_exact_filters,qualify_visual_reports,qualify_decision_workspaces
        qualify_analytics_views(web,cookie,token,request)
        qualify_decision_workspaces(web,cookie,token,request)
        qualify_analytics_exact_filters(work,env,app,request,web,cookie,token,sql)
        qualify_owner_browser(work,env,app,operation,prepare,inspect,proposal,sql)
        qualify_customer_browser(work,env,app,populated=True)
        assert before==(source_digest(),peer_digest())
        qualify_visual_reports(work,env,app,web,cookie,token,request,sql,cfg,lambda value:config.write_text(json.dumps(value)))
        qualify_owner_draft_browser(work,env,app,operation,prepare,inspect,request,sql,source_digest,peer_digest)
        from qualify_owner_campaigns import qualify_campaign_comparisons
        qualify_campaign_comparisons(work,env,app,cfg,request,source_digest,peer_digest)
        print("FOCUSED_OWNER_BROWSERS_PASS actual Native, MariaDB, FPM and Chromium",flush=True)
