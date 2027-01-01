"""API-only operator workflow on the existing disposable coordination database.
Only setup, independent oracles and fault injection use fixture SQL.
"""
import json
import time
from native_fixture import optional_insert_fields
import uuid

CRM="growth_coord_fixture"

def qualify_ai_workflow(http,request,sql,source_digest,policy_state,policy_before):
    def ok(r):
        assert r["ok"],r
        return r
    first_metric=len(request.metrics)
    resources_before=request.resources()
    # Start with only the documented API entry point and the single synthetic
    # principal Token. The subsequent workflow follows the discovered contract.
    caps=ok(request("capabilities"))
    spec=request("openapi")
    assert spec["x-ach-crm-commands"]==caps["commands"]
    assert caps["customer_identity"]["field"]=="customer_id"
    instance=next(iter(caps["instances"]))
    commands=caps["commands"]
    contract=ok(http({"operation":"capabilities"},instance=instance))["contract"]
    assert contract==commands["campaign_operations"]
    assert contract["path"]=="/api.php" and contract["method"]=="POST"
    assert contract["segment_selection_definition"]["properties"]["kind"]["enum"]==["crm_selection"]
    assert "draft.definition" in contract["workflow"]["select"]
    def read(name,query=None,**extra):
        c=commands[name]
        assert c["method"]=="GET" and c["path"]=="/api.php"
        if query is not None:
            assert "query" in c["parameters"]
            extra["query"]=json.dumps(query)
        return ok(request(name,instance,method=c["method"],extra_query=extra))
    def call(operation,**kw):
        assert operation in contract["operations"]
        return ok(http(dict(operation=operation,**kw),instance=instance))
    def approved(q):
        before=source_digest()
        journal=sql("SELECT COUNT(*) FROM growth_operation",CRM)
        p=ok(http(q))["preview"]
        assert source_digest()==before and sql("SELECT COUNT(*) FROM growth_operation",CRM)==journal
        assert p["approval"]
        assert not http(dict(q,action="execute",approval="0"*64))["ok"]
        return dict(q,action="execute",approval=p["approval"]),p
    def registry(kind,record_id,record=None,change="upsert",commit=True):
        q=dict(operation="registry",action="preview",kind=kind,record_id=record_id,
               operation_id=uuid.uuid4().hex,change=change)
        if record is not None:q["record"]=record
        q,p=approved(q)
        if not commit:return q,p
        r=ok(http(q))
        assert r["state"]=="crm_committed",r
        assert ok(http(q))==r and call("recover",operation_id=q["operation_id"])==r
        return r
    def native(mode,action="apply",**fields):
        d=call("prepare",mode=mode)["draft"]
        d.update(fields)
        q=dict(operation="preview",operation_id=uuid.uuid4().hex,draft=d,action=action)
        p=ok(http(q))["preview"]
        assert not p["launch_authorized"]
        r=ok(http(dict(q,operation="execute",approval=p["approval"])))
        assert r["state"]=="native_committed",r
        return r["receipt"],p
    def transition(mode,verb,**fields):
        q,p=approved(dict(operation="transition",action="preview",mode=mode,transition=verb,
                          operation_id=uuid.uuid4().hex,**fields))
        r=ok(http(q))
        assert r["receipt"]["native_commit_acknowledged"] and not r["retry_available"],r
        again=ok(http(q))
        assert again["receipt"]==r["receipt"] and again["first_readback"]==r["first_readback"]
        return q,r

    now=int(time.time())
    uc,uv=optional_insert_fields(sql,"users",refcode="'0'")
    for uid in range(72001,72005):
        sql(f"INSERT INTO users(userid,name,username,date,first_start,marketing_consent,marketing_revision,marketing_changed_at{uc}) VALUES ({uid},'Fixture API','fixture','{now-400*86400}','sent',1,1,UTC_TIMESTAMP(6){uv})")
        sql(f"INSERT INTO pays(hash_id,user_id,type,plan_id,server_id,price,request_date,state) VALUES ('api-allocation-{uid}',{uid},'BUY_SUB',7,2,100,{now-100*86400},'approved')")
    # Business inputs are fixture assumptions. Customer/plan identifiers,
    # evidence, Native starts and operation receipts are discovered via API.
    f=dict(behaviors=["single"],min_last_paid_days=90,max_last_paid_days=110)
    first=read("customers",dict(filters=f,limit=2))["instances"][instance]["page"]
    assert first["next_offset"]==2
    second=read("customers",dict(filters=f,limit=2,offset=first["next_offset"]))["instances"][instance]["page"]
    ids=[row["customer_id"] for row in first["rows"]+second["rows"]]
    assert set(ids)==set(range(72001,72005)),ids
    uid=ids[0]
    detail=read("customer",dict(customer_id=uid,section="history",limit=1))["instances"][instance]
    assert detail["customer"]["customer_id"]==uid and detail["page"]["rows"][0]["net_toman"]==100,detail
    assert int(sql(f"SELECT id FROM users WHERE userid={uid}"))!=uid
    cat=read("catalogue",dict(active=True))["instances"][instance]["page"]["rows"]
    plan=next(x for x in cat if x["plan_id"]==detail["customer"]["last_plan_id"])
    assert plan["stored_duration_seconds"]==2592000 and plan["stored_volume_bytes"]==2147483648,plan
    assert read("purchased_volume",dict(customer_id=uid,days=[180],limit=1))["instances"][instance]["periods"][0]["current"]["total"]["retained_positive_service_net_toman"]==100
    term=dict(payable_toman=100,evidence_ref="synthetic ordinary terms",economics={})
    terms=dict(ordinary=term,offer=dict(term,payable_toman=85))
    dq=dict(customer_id=uid,days=180,end_exclusive=detail["source_cutoff"]+1,terms=terms,filters={})
    ranked=read("decision_intelligence",dq)["instances"][instance]["decision"]
    summary=read("decision_intelligence",dict(dq,view="summary"))["instances"][instance]["decision"]
    assert summary["page"] is None and summary["offer_comparison"]==ranked["page"]["rows"][0]["offer_comparison"]
    assert summary["offer_comparison"]["offer_minus_ordinary_payable_toman"]==-15
    # Empty JSON objects and nested economic assumptions survive selection
    # transport; a fresh round-trip of this returned handle is valid.
    term_selection=call("select",selection=dict(kind="decision_intelligence",query=dq))
    assert term_selection["summary"]["customer_count"]==1
    assert term_selection["selection"]["selection"]["query"]==dq,term_selection
    d=call("prepare",mode="segment")["draft"]
    d.update(title="Fixture API term selection",definition=dict(kind="crm_selection",selection=term_selection["selection"]))
    selection_preview=call("preview",action="apply",operation_id=uuid.uuid4().hex,draft=d)["preview"]
    assert selection_preview["scope"]["uid_upper_bound"]["count"]==1
    assert selection_preview["definition"]["definition"]["selection"]==term_selection["selection"]
    print("PASS discovered API-only customer/catalogue/allowance evidence, compact exact offer comparison and typed selection round-trip",flush=True)
    def select_arm(arm):
        return call("select",selection=dict(kind="decision_intelligence",query=dict(filters=f),
            split=dict(seed="fixture",arm=arm,treatment_basis_points=5000)))
    split={arm:select_arm(arm) for arm in ("treatment","control")}
    evidence=split["treatment"]["summary"]["evidence"]["split"]
    assert evidence["assigned"]=={"treatment":2,"control":2} and not evidence["conflict_screened"],evidence
    for k in ("pool_sha256","assignment_sha256"):
        assert evidence[k]==split["control"]["summary"]["evidence"]["split"][k]
    arms={arm:result["selection"] for arm,result in split.items()}
    assert arms["treatment"]==select_arm("treatment")["selection"]
    assert arms["treatment"]["membership_sha256"]!=arms["control"]["membership_sha256"]
    # Use the actual registry preview without committing a reservation.
    registry("reservation","fixture-decision-arms",arms,commit=False)
    print("PASS deterministic decision selection arms and reservation preview",flush=True)
    # Real query-membership drift between an authentic approval and execute.
    # Setup changes an ordinary retained sale date, not the selection digest.
    recipe=dict(kind="customers",query=dict(filters=f))
    original=call("select",selection=recipe)
    assert original["summary"]["customer_count"]==4
    q={"selection":original["selection"],"request":{"route":"standard","plan_id":plan["plan_id"]}}
    commercial=ok(request("commercial_quote",instance,method="POST",body=q))
    assert commercial["quote"]["native_summary"]["count"]==4,commercial
    assert ok(request("audience_preview",instance,method="POST",body={"selection":original["selection"]}))["scope"]["observed_members"]["count"]==4
    draft=call("prepare",mode="segment")["draft"]
    draft.update(title="Fixture API selection lifecycle",
                 definition=dict(kind="crm_selection",selection=original["selection"]))
    intent=dict(operation="preview",action="apply",operation_id=uuid.uuid4().hex,draft=draft)
    approval=ok(http(intent))["preview"]["approval"]
    assert approval
    sql("UPDATE pays SET request_date=%d WHERE hash_id='api-allocation-%d'"%(now-120*86400,uid))
    try:
        for arm in arms.values():
            stale=request("audience_preview",instance,method="POST",body={"selection":arm})
            assert not stale["ok"] and stale["error"]["code"]=="selection_membership_changed",stale
        changed=call("select",selection=recipe)
        assert changed["summary"]["customer_count"]==3
        assert changed["selection"]["membership_sha256"]!=original["selection"]["membership_sha256"]
        for command,body in (("commercial_quote",q),("audience_preview",{"selection":original["selection"]})):
            stale_quote=request(command,instance,method="POST",body=body)
            assert not stale_quote["ok"] and stale_quote["error"]["code"]=="selection_membership_changed",stale_quote
        before=source_digest()
        journal=sql("SELECT COUNT(*) FROM growth_operation",CRM)
        denied=http(dict(intent,operation="execute",approval=approval))
        assert not denied["ok"] and denied["error"]["code"]=="selection_membership_changed",denied
        assert source_digest()==before and sql("SELECT COUNT(*) FROM growth_operation",CRM)==journal
        receipt,preview=native("segment",title="Fixture API refreshed selection",
                               definition=dict(kind="crm_selection",selection=changed["selection"]))
        assert preview["scope"]["uid_upper_bound"]["count"]==3
        persisted=call("prepare",mode="segment",id=receipt["id"])["draft"]["definition"]
        assert persisted["kind"]=="users" and set(persisted["ids"])==set(ids)-{uid},persisted
    finally:
        sql("UPDATE pays SET request_date=%d WHERE hash_id='api-allocation-%d'"%(now-100*86400,uid))
    print("PASS authentic query selection: approved preview, actual membership drift, rejected old execution without writes, fresh approved exact Native segment",flush=True)
    # Human approval in the fixture is explicit; preview is not permission.
    proposal="fixture-api-proposal";campaign="fixture-api-pilot"
    record=dict(behaviors=["single"],min_elapsed_days_exclusive=90,max_elapsed_days_inclusive=110)
    source_before=source_digest()
    registry("proposal",proposal,record)
    assert source_digest()==source_before
    stale,_=registry("proposal",proposal,dict(record,max_elapsed_days_inclusive=111),commit=False)
    registry("proposal",proposal,dict(record,max_elapsed_days_inclusive=112))
    assert not http(stale)["ok"]
    registry("proposal",proposal,record)
    # A failed durable local receipt must roll back the record too.
    failed,_=registry("proposal","fixture-rollback",record,commit=False)
    sql("CREATE TRIGGER fixture_registry_fail BEFORE INSERT ON growth_operation FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture rollback'",CRM)
    try:
        assert not http(failed)["ok"]
        assert not call("registry",action="list",kind="proposal",record_id="fixture-rollback")["items"]
    finally:sql("DROP TRIGGER fixture_registry_fail",CRM)
    registry("economics","fixture-api-economics",dict(proposal_id=proposal,route="standard",plan_id=plan["plan_id"],
        catalogue_price_toman=100,treatment_basis_points=5000,ordinary={"payable_toman":100,"conversion_bps":100},
        offer={"payable_toman":85,"conversion_bps":200},evidence_ref="synthetic fixture"))
    alloc,p=approved(dict(operation="allocation",action="preview",operation_id=uuid.uuid4().hex,
                         proposal_id=proposal,campaign_id=campaign,seed="fixture-approved",
                         treatment_basis_points=5000,measurement_end=now+86400))
    assert p["after"]["allocation"]["candidates"]==4,p
    preflight=read("commercial_quote",dict(q,preflight={"purpose":"marketing","context":{
        "proposal_id":proposal,"allocation":{"seed":"fixture-approved","treatment_basis_points":5000}}}))["quote"]["preflight"]["context"]
    assert preflight["complete"] and preflight["proposal"]["matched_complete_screen"]==4,preflight
    assert preflight["proposal"]["allocation"]["arms"]=={a:{"assigned":2,"matched":2,"deliverable":2} for a in ("treatment","control")},preflight
    assert not preflight["launch_authorized"] and source_digest()==source_before,preflight
    r=ok(http(alloc))
    assert r["state"]=="crm_committed" and r["receipt"]["record"]["assigned"]=={"treatment":2,"control":2},r
    assert ok(http(alloc))==r
    assert call("recover",operation_id=alloc["operation_id"])==r
    assert source_digest()==source_before
    arms=call("registry",action="list",kind="reservation",record_id=campaign)["items"]
    assert arms[0]["assigned"]=={"treatment":2,"control":2} and "treatment" not in arms[0],arms
    selected=call("select",selection={"kind":"reservation","campaign_id":campaign,"arm":"treatment"})
    assert selected["summary"]["customer_count"]==2 and selected["summary"]["evidence"]["reservation_source_verified"]
    assert "customer_ids" not in selected["selection"]["selection"]
    # Also exercise query-based selection, source binding and compact response.
    customers=call("select",selection={"kind":"customers","query":{}})
    assert customers["summary"]["customer_count"]>=4 and "ids" not in customers
    decision=call("select",selection={"kind":"decision_intelligence","query":{"days":180,"filters":{}}})
    assert decision["summary"]["customer_count"]==customers["summary"]["customer_count"],decision

    r,p=native("segment",title="Fixture API exact assigned group",
               definition={"kind":"crm_selection","selection":selected["selection"]})
    sid=r["id"]
    assert p["scope"]["uid_upper_bound"]["count"]==2,p
    start=int(time.time())
    d=call("prepare",mode="campaign")["draft"]
    d.update(title="Fixture API pilot rule",amount=15,start=start,schedule_changed=True,end=start+86400)
    if d["config"]==[]:d["config"]={}
    d["config"]["segments"]=[sid]
    q=dict(operation="preview",operation_id=uuid.uuid4().hex,draft=d,action="activate")
    p=ok(http(q))["preview"]
    rid=ok(http(dict(q,operation="execute",approval=p["approval"])))["receipt"]["id"]
    # No routine SQL to recover campaign terms or bind the measurement.
    start=call("prepare",mode="campaign",id=rid)["draft"]["start"]
    assert isinstance(start,int) and start==int(sql(f"SELECT starts_at FROM discounts WHERE id={rid}"))
    def dispatch(title):
        d=call("prepare",mode="broadcast")["draft"]
        d.update(title=title,group=f"seg_{sid}",tracking=3600,attribution=7200,
                 buttons=[[{"kind":"buy","text":"View offer"}]])
        d["content"].update(type="text",text=title,text_html=title)
        q=dict(operation="preview",operation_id=uuid.uuid4().hex,draft=d,action="activate")
        p=ok(http(q))["preview"]
        return ok(http(dict(q,operation="execute",approval=p["approval"])))["receipt"]["id"]
    bid=dispatch("Fixture API original")
    follow=dispatch("Fixture API followup")
    registry("measurement",campaign,dict(start=start,admission_days=1,scope_server_ids=None,binding="manual",
        primary_endpoint="unique_positive_completed_buy_or_renew",rule_id=rid,broadcast_id=bid))
    registry("journey",campaign,dict(original_broadcast_id=bid,rule_id=rid,occurrences=[
        dict(broadcast_id=follow,role="follow_up",segment_id=sid)]))
    report=read("campaign_journey",days=1,campaign=campaign)
    assert report["campaigns"][0]["outcome"]["journey"]["registered"],report
    assert report["campaigns"][0]["outcome"]["arms"]["treatment"]["assigned"]==2,report
    for name in ("outcomes","experiment_review"):
        result=read(name,days=1,campaign=campaign)
        assert result["campaigns"][0]["outcome"]["arms"]["control"]["assigned"]==2,result
    # Native lifecycle and uncertainty: an observed target state is not a
    # durable receipt for an unknown transition.
    tq,tr=transition("campaign","pause",id=rid)
    assert tr["readback"]["current"]["state"]=="paused",tr
    _,tr=transition("campaign","enable",id=rid)
    assert tr["readback"]["current"]["state"]=="active",tr
    _,tr=transition("campaign","end",id=rid)
    assert tr["readback"]["current"]["state"]=="ended",tr
    transition("campaign","archive",id=rid)
    q,tr=transition("dispatch","cancel",id=follow)
    assert tr["readback"]["current"]["state"]==4,tr
    sql("UPDATE growth_operation SET result=NULL,completed_at=NULL WHERE operation_id='%s'"%q["operation_id"],CRM)
    before=source_digest()
    pending=call("history",state="unconfirmed")["items"]
    recovered_id=next(x["operation_id"] for x in pending if x["target"]==dict(mode="dispatch",id=follow,transition="cancel"))
    assert recovered_id==q["operation_id"]
    for op in ("recover","retry"):
        unknown=http(dict(operation=op,operation_id=recovered_id))
        assert not unknown["ok"] and unknown["state"]=="unconfirmed" and not unknown["retry_available"],unknown
        assert unknown["readback"]["current"]["state"]==4
    assert source_digest()==before
    saved,_=native("segment",action="save",title="Fixture discard draft",definition={"kind":"users","ids":[72001]})
    _,tr=transition("draft","discard",saved_key=saved["working_key"])
    assert not tr["readback"]["present"]
    transition("segment","archive",id=sid);transition("segment","restore",id=sid)
    # Future-only automation transitions must not admit another dispatch.
    d=call("prepare",mode="broadcast")["draft"]
    d.update(title="Fixture API schedule lifecycle",group=f"seg_{sid}",tracking=3600,attribution=7200,
             buttons=[[{"kind":"buy","text":"View offer"}]],
             schedule={"mode":"schedule","start_at":int(time.time())+600,"period_seconds":0,
                       "grace_seconds":120,"cooldown_seconds":0})
    d["content"].update(type="text",text="Fixture schedule",text_html="Fixture schedule")
    q=dict(operation="preview",operation_id=uuid.uuid4().hex,draft=d,action="activate")
    p=ok(http(q))["preview"]
    aid=ok(http(dict(q,operation="execute",approval=p["approval"])))["receipt"]["id"]
    for action,state in (("pause","paused"),("resume","active"),("end","ended"),("archive","archived")):
        _,r=transition("broadcast",action,id=aid)
        assert r["readback"]["current"]["state"]==state,r
        assert sql(f"SELECT COUNT(*) FROM send_list WHERE automation_id={aid}").strip()=="0"
    # Campaign and Wallet transitions share the Native promotion owner.
    for mode in ("gift","topup"):
        d=call("prepare",mode=mode)["draft"]
        d.update(title="Fixture API lifecycle "+mode,amount=100,type="amount")
        if mode=="gift":d["code"]="FIXTURE_API_LIFECYCLE_GIFT"
        if d["config"]==[]:d["config"]={}
        d["config"]["segments"]=[sid]
        q=dict(operation="preview",operation_id=uuid.uuid4().hex,draft=d,action="activate")
        p=ok(http(q))["preview"]
        rid2=ok(http(dict(q,operation="execute",approval=p["approval"])))["receipt"]["id"]
        for action,state in (("pause","paused"),("enable","active"),("end","ended"),("archive","archived")):
            _,r=transition(mode,action,id=rid2)
            assert r["readback"]["current"]["state"]==state,r
    print("PASS future-only automation and Native wallet lifecycle transitions without dispatch",flush=True)
    history=call("history",limit=2)
    assert len(history["items"])==2 and history["next_after_operation_id"]
    next_page=call("history",limit=2,after_operation_id=history["next_after_operation_id"])
    assert not {x["operation_id"] for x in history["items"]}&{x["operation_id"] for x in next_page["items"]}
    assert "request_payload" not in str(history)
    registry("reservation",campaign,change="release")
    # Original policy arms remain byte-for-byte unchanged.
    for table,old in zip(("growth_campaign_reservation","growth_campaign_arm","growth_planning_test_account"),policy_before):
        current=sql("SELECT * FROM "+table+(" ORDER BY 1" if table=="growth_planning_test_account" else " WHERE campaign_key=SHA2('existing-pilot',256) ORDER BY 1,2"),CRM)
        assert current==old,(table,current,old)
    print("PASS API-only identity selection, proposal/economics, exact allocation, Native pilot, registered measurement/journey, lifecycle and durable recovery",flush=True)
    metrics=request.metrics[first_metric:]
    print("API_CONSUMER_METRICS "+json.dumps(dict(calls=len(metrics),
        request_bytes=sum(x["request_bytes"] for x in metrics),response_bytes=sum(x["response_bytes"] for x in metrics),
        wall_seconds=round(sum(x["seconds"] for x in metrics),3),max_response_bytes=max(x["response_bytes"] for x in metrics),
        fixture_process_resources_before=resources_before,fixture_process_resources_after=request.resources(),
        discovery=[dict(command=x["command"],response_bytes=x["response_bytes"],seconds=round(x["seconds"],3)) for x in metrics[:3]])),flush=True)
