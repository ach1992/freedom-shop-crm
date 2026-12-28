"""Qualify typed plan bindings through actual API/CLI and Native receipts.

All records, data and dispatch admissions live in the owned disposable
coordination database. No provider or delivery execution takes place.
"""
import copy
import json
import time
import uuid
from native_fixture import optional_insert_fields

CRM="growth_coord_fixture"

def qualify_plan_bindings(sql,operation,cli,native,source_digest,peer_digest,native_slice):
    def ok(result):
        assert result["ok"],result
        return result
    def oid():return uuid.uuid4().hex
    def check_equal(actual,expected):assert actual==expected,(actual,expected)
    def draft(mode,**changes):
        d=ok(native(dict(operation="prepare",mode=mode)))["draft"]
        d.update(changes)
        return d
    def preview(d,action="activate",**fields):
        return dict(operation="preview",action=action,operation_id=oid(),draft=d,**fields)
    def registry(kind,record_id,record):
        return dict(operation="registry",action="preview",kind=kind,operation_id=oid(),
                    record_id=record_id,change="upsert",record=record)
    def step(q,*bindings,depends=()):
        # Each binding references an earlier stable operation, not its
        # actual ID (which is only learned from the retained receipt).
        deps=list(dict.fromkeys([*(x["operation_id"] for x in depends),*(src["operation_id"] for src,_ in bindings)]))
        return dict(operation_id=q["operation_id"],request=q,depends_on=deps,
                    bindings=[{"from":src["operation_id"],"target":target} for src,target in bindings])
    def execute(i,via_cli=False,ok_expected=True):
        q=dict(action="execute",operation_id=i["operation_id"],revision=i["revision"],approval=i["approval"])
        r=(cli if via_cli else operation)(q)
        assert r["ok"]==ok_expected,r
        return r["intent"] if ok_expected else r
    def inspect_step(plan,q):
        return next(x for x in plan["steps"] if x["operation_id"]==q["operation_id"])
    def intent(plan,q):
        i=inspect_step(plan,q)["intent"]
        assert i is not None,(q,inspect_step(plan,q))
        return i
    def receipt(q):
        return ok(operation(dict(action="inspect",operation_id=q["operation_id"])))["intent"]["receipt"]
    def start_plan(title,steps):
        q=dict(action="plan_prepare",plan_id=oid(),title=title,steps=steps)
        before=(source_digest(),peer_digest())
        count=sql("SELECT COUNT(*) FROM growth_operation",CRM)
        p=ok(operation(q))["plan"]
        assert p["completed_steps"]==0 and all(s["intent"] is None for s in p["steps"])
        assert (source_digest(),peer_digest())==before
        assert sql("SELECT COUNT(*) FROM growth_operation",CRM)==count
        return p
    def observe(p):
        return ok(operation(dict(action="plan_inspect",plan_id=p["plan_id"])))["plan"]
    def advance(p,via_cli=False):
        before=(source_digest(),peer_digest())
        q=dict(action="plan_continue",plan_id=p["plan_id"],revision=p["revision"])
        result=ok((cli if via_cli else operation)(q))["plan"]
        assert (source_digest(),peer_digest())==before
        return result
    def corrupt_receipt(producer,expression,check):
        # Synthetic journal integrity fault; retain and restore exact
        # original receipt, without changing any Native business data.
        key=producer["operation_id"]
        raw=sql(f"SELECT HEX(result) FROM growth_operation WHERE operation_id='{key}'",CRM).strip()
        assert raw and all(c in "0123456789ABCDEFabcdef" for c in raw),raw
        sql(f"UPDATE growth_operation SET result={expression} WHERE operation_id='{key}'",CRM)
        try:check()
        finally:sql(f"UPDATE growth_operation SET result=UNHEX('{raw}') WHERE operation_id='{key}'",CRM)
    def denied_binding(p,q,code):
        before=(source_digest(),peer_digest())
        item=inspect_step(observe(p),q)
        assert item["state"]=="review_required" and item["error"]["code"]==code,item
        i=item["intent"];assert i is not None and "execute" not in i["available_actions"],item
        direct=ok(operation(dict(action="inspect",operation_id=q["operation_id"])))["intent"]
        assert direct["dependency_error"]["code"]==code and "execute" not in direct["available_actions"],direct
        r=execute(direct,ok_expected=False)
        assert r["error"]["code"]==code,r
        assert (source_digest(),peer_digest())==before

    now=int(time.time());peer_before=peer_digest()
    uc,uv=optional_insert_fields(sql,"users",refcode="'0'")
    # Independent fresh fixture cohort, with known exact manual arms and
    # a separate eligible allocation pair.
    for uid in (74001,74002,74003,74004):
        sql(f"INSERT INTO users(userid,name,username,date,first_start,marketing_consent,marketing_revision,marketing_changed_at{uc}) "
            f"VALUES ({uid},'Fixture plan binding','fixture','{now-1600*86400}','sent',1,1,UTC_TIMESTAMP(6){uv})")
        if uid>=74003:
            sql(f"INSERT INTO pays(hash_id,user_id,type,plan_id,server_id,price,request_date,state) "
                f"VALUES ('plan-binding-{uid}',{uid},'BUY_SUB',7,2,100,{now-1555*86400},'approved')")
    prop=registry("proposal","plan-binding-proposal",dict(behaviors=["single"],min_elapsed_days_exclusive=1554,max_elapsed_days_inclusive=1556))
    alloc=dict(operation="allocation",action="preview",operation_id=oid(),proposal_id=None,
               campaign_id="plan-binding-allocation",seed="synthetic-binding",treatment_basis_points=5000,
               measurement_end=now+86400)
    econ=registry("economics","plan-binding-economics",dict(route="standard",proposal_id=None))
    unbound=registry("measurement",None,dict(start=now-60,admission_days=1,
        primary_endpoint="unique_positive_completed_buy",scope_server_ids=None,binding="unbound"))
    reserve=registry("reservation","plan-binding-manual",dict(treatment=[74001],control=[74002],measurement_end=now+86400))
    seg=draft("segment",title="Fixture binding scope",definition={"kind":"users","ids":[74001]})
    save=preview(copy.deepcopy(seg),"save")
    apply=preview(dict(seg,title="Fixture binding applied scope"),"apply",saved_key=None,saved_revision=None)
    campaign=draft("campaign",title="Fixture binding campaign",amount=15,type="percent",start=now-60,end=now+86400,schedule_changed=True)
    campaign["config"]["segments"]=[None]
    promotion=preview(campaign)
    b=draft("broadcast",title="Fixture binding dispatch",group=None,tracking=3600,attribution=7200)
    b["content"].update(type="text",text="Synthetic fixture offer",text_html="Synthetic fixture offer")
    dispatch=preview(copy.deepcopy(b))
    m=registry("measurement",None,dict(start=now-60,admission_days=1,
        primary_endpoint="unique_positive_completed_buy",scope_server_ids=None,binding="manual",rule_id=None,broadcast_id=None))
    j=registry("journey",None,dict(original_broadcast_id=None,rule_id=None,occurrences=[]))
    p=start_plan("Fixture receipt binding end-to-end",[
        step(prop),step(alloc,(prop,"proposal_id")),step(econ,(prop,"record.proposal_id")),
        step(unbound,(alloc,"record_id")),step(reserve),step(save),
        step(apply,(save,"saved_key"),(save,"saved_revision")),
        step(promotion,(apply,"draft.config.segments.0")),
        step(dispatch,(apply,"draft.group")),
        step(m,(reserve,"record_id"),(promotion,"record.rule_id"),(dispatch,"record.broadcast_id")),
        step(j,(reserve,"record_id"),(promotion,"record.rule_id"),(dispatch,"record.original_broadcast_id"),depends=(m,)),
    ])
    p=advance(p,True)
    for q in (prop,reserve):
        assert intent(p,q)["state"]=="ready",inspect_step(p,q)
        execute(intent(p,q))
    # The two independent CRM writes changed actual planning evidence.
    # The existing approval must not silently cover the older Native preview.
    old=intent(p,save)
    before=(source_digest(),peer_digest())
    stale=execute(old,ok_expected=False)
    assert stale["intent"]["state"]=="review_required" and stale["intent"]["last_error"]["code"]=="operation_preview_stale",stale
    assert (source_digest(),peer_digest())==before
    fresh=ok(operation(dict(action="preview",operation_id=old["operation_id"],revision=old["revision"])))["intent"]
    assert fresh["state"]=="ready" and fresh["approval"]!=old["approval"] and fresh["request"]==old["request"],fresh
    execute(fresh,via_cli=True)
    p=advance(p)
    assert intent(p,alloc)["request"]["proposal_id"]==prop["record_id"]
    assert intent(p,econ)["request"]["record"]["proposal_id"]==prop["record_id"]
    sr=receipt(save)
    assert intent(p,apply)["request"]["saved_key"]==sr["working_key"]
    assert intent(p,apply)["request"]["saved_revision"]==sr["revision"]
    corrupt_receipt(prop,"JSON_SET(result,'$.record_id','fixture-wrong-record')",
                    lambda:denied_binding(p,alloc,"plan_reference_type_mismatch"))
    corrupt_receipt(save,"JSON_SET(result,'$.revision',REPEAT('f',32))",
                    lambda:denied_binding(p,apply,"plan_reference_type_mismatch"))
    p=advance(p)
    for q in (alloc,econ):
        committed=execute(intent(p,q),via_cli=q is alloc)
        assert committed["state"]=="crm_committed",committed
    # Re-review the exact saved-draft intent after actual arm allocation.
    old=intent(p,apply)
    fresh=ok(operation(dict(action="preview",operation_id=old["operation_id"],revision=old["revision"])))["intent"]
    assert fresh["state"]=="ready" and fresh["request"]==old["request"],fresh
    assert execute(fresh)["state"]=="native_committed"
    assert receipt(alloc)["record"]["assigned"]=={"treatment":1,"control":1},receipt(alloc)
    sid=receipt(apply)["id"]
    p=advance(p,True)
    assert intent(p,promotion)["request"]["draft"]["config"]["segments"]==[sid]
    assert intent(p,dispatch)["request"]["draft"]["group"]=="seg_"+str(sid)
    assert intent(p,unbound)["request"]["record_id"]==alloc["campaign_id"]
    # Preparing campaign and broadcast together must produce the same
    # approval and Native source identity as independently previewing the
    # exact resolved requests. Prior steps may load more Native owners.
    before=source_digest(),peer_digest()
    for q in (promotion,dispatch):
        planned=intent(p,q)
        single=ok(native(planned["request"]))["preview"]
        fields=("native_token","native_sha256","policy_sha256","approval")
        assert {k:planned["preview"][k] for k in fields}=={k:single[k] for k in fields},(q["operation_id"],fields)
    assert (source_digest(),peer_digest())==before
    print("PASS mixed-plan and standalone Native preview identity parity",flush=True)
    for q in (promotion,dispatch,unbound):
        i=intent(p,q);assert i["state"]=="ready",i
        execute(i,via_cli=q is dispatch)
    pr,dr=receipt(promotion),receipt(dispatch)
    p=advance(p)
    mi=intent(p,m)
    assert mi["state"]=="ready",mi
    assert mi["request"]["record_id"]==reserve["record_id"] and mi["request"]["record"]["rule_id"]==pr["id"]
    assert mi["request"]["record"]["broadcast_id"]==dr["id"]
    # Independent committed results remain visible on the same plan.
    corrupt_receipt(promotion,"JSON_SET(result,'$.revision',REPEAT('f',32))",
                    lambda:denied_binding(p,m,"plan_reference_type_mismatch"))
    execute(mi)
    p=advance(p,True)
    ji=intent(p,j);assert ji["state"]=="ready",ji
    assert ji["request"]["record"]["original_broadcast_id"]==dr["id"] and ji["request"]["record"]["rule_id"]==pr["id"]
    execute(ji,via_cli=True)
    p=observe(p);assert p["state"]=="completed" and p["completed_steps"]==p["total_steps"],p
    def retained_after_mismatch():
        q=observe(p);item=inspect_step(q,m)
        assert q["state"]=="completed" and item["state"]=="crm_committed" and item["intent"]["receipt"]==receipt(m),item
        assert item["error"]["code"]=="plan_reference_type_mismatch",item
    corrupt_receipt(promotion,"JSON_SET(result,'$.revision',REPEAT('f',32))",retained_after_mismatch)
    assert advance(observe(p))==observe(p)
    # Distinguish a scheduled Native rule from a campaign promotion, even
    # if their numeric IDs happen to collide. Independent valid branch
    # materializes and executes while a wrong binding remains review-required.
    scheduled=copy.deepcopy(b);scheduled["title"]="Fixture binding scheduled rule";scheduled["group"]="seg_"+str(sid)
    scheduled["schedule"]={"mode":"schedule","start_at":now+3600,"period_seconds":0,"grace_seconds":600,"cooldown_seconds":0}
    rule=preview(scheduled)
    pause=dict(operation="transition",action="preview",mode="broadcast",transition="pause",operation_id=oid(),id=None)
    wrong=registry("measurement",reserve["record_id"],dict(m["record"],broadcast_id=dr["id"]))
    p2=start_plan("Fixture incompatible receipt type",[
        step(rule),step(pause,(rule,"id")),step(wrong,(rule,"record.rule_id"))])
    p2=advance(p2);execute(intent(p2,rule));p2=advance(p2,True)
    wrong_step=inspect_step(p2,wrong)
    assert wrong_step["state"]=="review_required" and wrong_step["error"]["code"]=="plan_reference_type_mismatch" and wrong_step["intent"] is None,wrong_step
    assert intent(p2,pause)["request"]["id"]==receipt(rule)["id"]
    execute(intent(p2,pause))
    p2=observe(p2)
    assert p2["state"]=="in_progress" and p2["completed_steps"]==2 and inspect_step(p2,wrong)["state"]=="review_required",p2
    assert peer_digest()==peer_before
    print("PLAN_RECEIPT_BINDINGS_PASS actual proposal/allocation/economics/reservation, draft save/apply, segment/promotion/dispatch, manual measurement/journey, scheduled rule/pause, identity faults, retained commits and independent branch",flush=True)
    # Exercise every advertised Native transition using actual producer
    # receipts, not merely the structural schema. Each mode has an
    # independent plan and an ordinary exact-reviewed execution sequence.
    covered={}
    def lifecycle(mode,producer,verbs,verify):
        bindings=[];previous=producer
        for verb in verbs:
            target="saved_key" if mode=="draft" else "id"
            request=dict(operation="transition",action="preview",mode=mode,transition=verb,operation_id=oid())
            request[target]=None
            bindings.append((request,step(request,(producer,target),depends=(previous,))))
            previous=request
        plan=start_plan("Fixture lifecycle "+mode,[step(producer),*(x[1] for x in bindings)])
        plan=advance(plan)
        initial=execute(intent(plan,producer),via_cli=True)
        for index,(request,_) in enumerate(bindings):
            plan=advance(plan,index%2==0)
            i=intent(plan,request);assert i["state"]=="ready",i
            target="saved_key" if mode=="draft" else "id"
            value=initial["receipt"]["working_key" if mode=="draft" else "id"]
            assert i["request"][target]==value,i
            result=execute(i,via_cli=index%2==1)
            assert result["state"]=="native_committed" and result["receipt"]["kind"]=="transition",result
            assert result["receipt"]["target"]==dict(mode=mode,transition=request["transition"],**{target:value}),result
            assert result["receipt"]["native_commit_acknowledged"] is True
            verify(value,request["transition"])
            after=(source_digest(),peer_digest())
            again=execute(i,via_cli=True)
            assert again["receipt"]==result["receipt"] and len(again["attempts"])==1
            assert (source_digest(),peer_digest())==after
            covered.setdefault(mode,set()).add(request["transition"])
        plan=observe(plan)
        assert plan["state"]=="completed" and plan["completed_steps"]==len(verbs)+1,plan

    def check_promotion(value,verb):
        data=sql(f"SELECT is_active,ended_at IS NOT NULL,archived_at IS NOT NULL FROM discounts WHERE id={value}").strip().split()
        expected={"pause":["0","0","0"],"enable":["1","0","0"],"end":["0","1","0"],"archive":["0","1","1"]}
        assert data==expected[verb],(verb,data)
    source=ok(native(dict(operation="capabilities",source=True)))["source_features"]
    modes=["campaign","gift","topup"]
    if source["service_rewards"]=="supported":
        modes.append("reward")
    else:
        assert source["service_rewards"]=="unsupported",source
        before=(source_digest(),peer_digest())
        denied=native(dict(operation="transition",action="preview",mode="reward",transition="pause",id=1,operation_id=oid()))
        assert not denied["ok"] and denied["error"]["code"]=="service_rewards_unsupported",denied
        assert (source_digest(),peer_digest())==before
    for mode in modes:
        d=draft(mode,title="Fixture lifecycle "+mode,amount=100 if mode=="gift" else 10,
                type="amount" if mode=="gift" else "percent",start=now-60,end=now+86400,schedule_changed=True)
        if d["config"]==[]:d["config"]={}
        d["config"]["segments"]=[sid]
        if mode=="gift":d["code"]="PLAN_FIXTURE_LIFECYCLE_GIFT"
        lifecycle(mode,preview(d),("pause","enable","end","archive"),check_promotion)
    sql("""INSERT INTO server_plans(id,catid,server_id,title,duration_seconds,volume_bytes,
           price,descr,active,date,provider_group_ids)
           VALUES (77003,1,2,'Plan trial',86400,1073741824,0,'fixture',1,'fixture','[1]')""")
    trial=draft("trial",title="Fixture lifecycle trial")
    trial["terms"].update(name=trial["title"],group_id=sid,server_id=2,plan_id=77003,
                          volume_bytes=104857600,duration_seconds=86400)
    lifecycle("trial",preview(trial,"apply"),("resume","pause","regrant"),
        lambda value,verb:check_equal(sql(f"SELECT CONCAT(status,':',current_round) FROM trial_offers WHERE id={value}").strip(),
                    {"resume":"open:1","pause":"paused:1","regrant":"paused:2"}[verb]))
    lifecycle("segment",preview(draft("segment",title="Fixture lifecycle independent segment",
        definition={"kind":"users","ids":[74002]}),"apply"),("archive","restore"),
        lambda value,verb:check_equal(sql(f"SELECT archived_at IS NOT NULL FROM customer_segments WHERE id={value}").strip(),
                                     "1" if verb=="archive" else "0"))
    d=copy.deepcopy(scheduled);d["title"]="Fixture lifecycle schedule"
    lifecycle("broadcast",preview(d),("pause","reapprove","pause","resume","end","archive"),
        lambda value,verb:check_equal(sql(f"SELECT state FROM broadcast_automations WHERE id={value}").strip(),
                    {"pause":"paused","resume":"active","reapprove":"active","end":"ended","archive":"archived"}[verb]))
    d=copy.deepcopy(b);d.update(title="Fixture lifecycle dispatch",group="seg_"+str(sid))
    lifecycle("dispatch",preview(d),("cancel",),
        lambda value,verb:check_equal(sql(f"SELECT state FROM send_list WHERE id={value}").strip(),"4"))
    lifecycle("draft",preview(draft("segment",title="Fixture lifecycle saved draft",
        definition={"kind":"users","ids":[74002]}),"save"),("discard",),
        lambda value,verb:check_equal(sql(f"SELECT COUNT(*) FROM promotion_admin_drafts WHERE draft_key='{value}'").strip(),"0"))
    actual=ok(native(dict(operation="capabilities")))["contract"]["native_transitions"]
    assert "reward" in actual,actual
    assert covered=={k:set(v) for k,v in actual.items() if k!="reward" or source["service_rewards"]=="supported"},(covered,actual)
    print("NATIVE_TRANSITION_LIFECYCLE_PASS "+json.dumps({k:sorted(v) for k,v in covered.items()},sort_keys=True),flush=True)

    # Registry lifecycle uses the same durable journal. Remove only test
    # records created above; release does not delete immutable arms.
    before=(source_digest(),peer_digest())
    def registry_change(kind,record_id,change):
        q=dict(operation="registry",action="preview",kind=kind,record_id=record_id,change=change,operation_id=oid())
        i=ok(operation(dict(action="prepare",request=q)))["intent"]
        assert i["state"]=="ready",i
        result=execute(i,via_cli=True)
        assert result["state"]=="crm_committed" and result["receipt"]["change"]==change,result
        assert result["receipt"]["record_id"]==record_id and result["receipt"]["kind"]==kind
        rows=ok(native(dict(operation="registry",action="list",kind=kind,record_id=record_id)))["items"]
        if change=="remove":assert not rows,rows
        else:assert len(rows)==1 and rows[0]["protected"] is False,rows
        return result
    for kind,record in (("journey",reserve["record_id"]),("measurement",reserve["record_id"]),
                        ("economics",econ["record_id"]),("proposal",prop["record_id"])):
        registry_change(kind,record,"remove")
    key=reserve["record_id"]
    arms=sql("SELECT arm,user_id FROM growth_campaign_arm JOIN growth_campaign_reservation USING(campaign_key) WHERE campaign_id='"+key+"' ORDER BY arm,user_id",CRM)
    registry_change("reservation",key,"release")
    assert arms==sql("SELECT arm,user_id FROM growth_campaign_arm JOIN growth_campaign_reservation USING(campaign_key) WHERE campaign_id='"+key+"' ORDER BY arm,user_id",CRM)
    assert before==(source_digest(),peer_digest())
    assert observe(p)["state"]=="completed" and receipt(m)["record"]["rule_id"]==pr["id"]
    print("CRM_REGISTRY_LIFECYCLE_PASS all remove/release forms, immutable arms and original completed receipt retained",flush=True)

    # A confirmed rule receipt is not an actual scheduled dispatch.
    # Reserve known intent while the occurrence identity is unavailable,
    # and supply the exact Native report evidence only after admission.
    for uid in (74005,74006):
        sql(f"INSERT INTO users(userid,name,username,date,first_start,marketing_consent,marketing_revision,marketing_changed_at{uc}) "
            f"VALUES ({uid},'Fixture scheduled binding','fixture','{now-1600*86400}','sent',1,1,UTC_TIMESTAMP(6){uv})")
    start=int(time.time())+120
    scope=preview(draft("segment",title="Fixture scheduled treatment",
                        definition={"kind":"users","ids":[74005]}),"apply")
    reserve2=registry("reservation","plan-binding-scheduled",dict(treatment=[74005],control=[74006],measurement_end=start+86400))
    promo=draft("campaign",title="Fixture scheduled promotion",amount=15,type="percent",
                start=start,end=start+86400,schedule_changed=True)
    promo["config"]["segments"]=[None]
    discount=preview(promo)
    scheduled_copy=copy.deepcopy(b)
    scheduled_copy.update(title="Fixture actual scheduled occurrence",group=None,
        schedule={"mode":"schedule","start_at":start,"period_seconds":0,"grace_seconds":600,"cooldown_seconds":0})
    schedule=preview(scheduled_copy)
    msid,jsid=oid(),oid()
    plan=start_plan("Fixture observed scheduled occurrence",[
        step(reserve2),step(scope,depends=(reserve2,)),
        step(discount,(scope,"draft.config.segments.0")),
        step(schedule,(scope,"draft.group")),
        dict(operation_id=msid,request=None,missing_input="Observe actual scheduled dispatch and template identities",
             depends_on=[reserve2["operation_id"],discount["operation_id"],schedule["operation_id"]]),
        dict(operation_id=jsid,request=None,missing_input="Observe original admitted dispatch",
             depends_on=[reserve2["operation_id"],discount["operation_id"],msid])
    ])
    for q in (reserve2,scope,discount,schedule):
        plan=advance(plan,True)
        i=intent(plan,q);assert i["state"]=="ready",i
        execute(i)
    plan=advance(plan)
    assert plan["completed_steps"]==4
    assert all(x["state"]=="input_required" and x["intent"] is None for x in plan["steps"][-2:])
    rule_receipt=receipt(schedule)
    rule_id=rule_receipt["id"]
    campaign_receipt=receipt(discount)
    before_report=(source_digest(),peer_digest())
    report=ok(native(dict(operation="report",kind="rule",id=rule_id)))["report"]
    assert report["current"]["state"]=="active" and not report["occurrences"],report
    assert (source_digest(),peer_digest())==before_report
    template=report["current"]["template_id"]
    # Run the released Native scheduler on the disposable database only.
    # A full qualification can contain other due rules, so observe the
    # actual target after each completed slice, never guess its new ID.
    due_count=int(sql(f"SELECT COUNT(*) FROM broadcast_automations WHERE state='active' AND next_due<={start}").strip())
    assert due_count>=1
    for _ in range(due_count):
        r=native_slice(start)
        report=ok(native(dict(operation="report",kind="rule",id=rule_id)))["report"]
        if report["occurrences"]:break
        assert r["first"],r
    assert report["current"]["state"]=="finished" and len(report["occurrences"])==1,report
    actual=report["occurrences"][0]
    dispatch_id=int(actual["id"])
    assert int(actual["occurrence_at"])==start and dispatch_id!=template and actual["outcome"]["total"]==1,actual
    after=(source_digest(),peer_digest())
    assert advance(observe(plan))["completed_steps"]==4
    assert (source_digest(),peer_digest())==after
    # Distinct ID spaces and wrong template/slot are rejected by the
    # existing registry/report owner, not by an invented scheduler.
    record=dict(start=start,admission_days=1,primary_endpoint="unique_positive_completed_buy",
                scope_server_ids=None,binding="scheduled",rule_id=campaign_receipt["id"],
                broadcast_id=dispatch_id,automation_id=rule_id,template_id=template)
    for changes in ({"broadcast_id":template},{"template_id":dispatch_id},{"start":start+1}):
        bad=registry("measurement",reserve2["record_id"],dict(record,**changes))
        r=operation(dict(action="prepare",request=bad))
        assert not r["ok"] or (r["intent"]["state"] in ("prepared","review_required") and
            r["intent"]["approval"] is None and r["intent"]["last_error"] is not None),r
        assert not sql("SELECT m.campaign_key FROM growth_campaign_measurement m JOIN growth_campaign_reservation r USING(campaign_key) "
                       "WHERE r.campaign_id='plan-binding-scheduled'",CRM).strip()
        assert (source_digest(),peer_digest())==after
    measurement=registry("measurement",None,dict(record,rule_id=None,automation_id=None))
    measurement["operation_id"]=msid
    supplied=dict(action="plan_supply",plan_id=plan["plan_id"],revision=plan["revision"],operation_id=msid,
        request=measurement,bindings=[{"from":reserve2["operation_id"],"target":"record_id"},
                                     {"from":discount["operation_id"],"target":"record.rule_id"},
                                     {"from":schedule["operation_id"],"target":"record.automation_id"}])
    plan=ok(cli(supplied))["plan"];plan=advance(plan)
    i=intent(plan,measurement)
    assert i["state"]=="ready" and i["request"]["record"]==record,i
    mresult=execute(i,True)
    assert mresult["receipt"]["record"]["broadcast_id"]==dispatch_id
    # Journey uses the actual observed dispatch, never the rule ID or
    # the template. Existing source binding revalidates the original.
    journey=registry("journey",None,dict(original_broadcast_id=dispatch_id,rule_id=None,occurrences=[]))
    journey["operation_id"]=jsid
    plan=observe(plan)
    plan=ok(operation(dict(action="plan_supply",plan_id=plan["plan_id"],revision=plan["revision"],
        operation_id=jsid,request=journey,bindings=[{"from":reserve2["operation_id"],"target":"record_id"},
        {"from":discount["operation_id"],"target":"record.rule_id"}])))["plan"]
    plan=advance(plan)
    jresult=execute(intent(plan,journey))
    assert jresult["receipt"]["record"]["original_broadcast_id"]==dispatch_id
    assert observe(plan)["state"]=="completed"
    assert (source_digest(),peer_digest())==after
    print("SCHEDULED_PLAN_OCCURRENCE_PASS actual Native scheduled admission, explicit missing inputs, report identity, wrong template/time denial, typed commercial/automation binding, committed measurement and journey",flush=True)
    return dict(measurement=mresult["receipt"]["record"],journey=jresult["receipt"]["record"])
