"""P9 live multi-occurrence oracle, using the existing disposable native pilot DB."""
import copy
import hashlib
import json
import subprocess
import time
from native_fixture import optional_insert_fields
from planning_fixture import private_record_command, policy_command
from qualify_growth_api import fpm, ROOT

def journey_command(config, command, document=None, code=None, output=None):
    return private_record_command("campaign_journeys.php",config,command,document,code,output)

def literal(value):
    return "CONVERT(0x"+json.dumps(value,separators=(",",":")).encode().hex()+" USING utf8mb4)"

def qualify_journeys(work,env,config,app,native,peer_root,db,peer_db,sql,report,projection,
                     measurement_command,saved,binding,source_dump,old_crm_dump,operation):
    cfg=json.loads(config.read_text());key=binding["instance"];cid=binding["campaign_id"]
    crm=cfg["analytics"]["database"];start=binding["start"]
    def source(q): return sql(q,db)
    def crm_query(q): return sql(q,crm)
    args=["mariadb-dump","--no-defaults","--protocol=SOCKET","--socket="+str(work/"mysql.sock"),
          "-uroot","--single-transaction","--skip-dump-date","--skip-comments","--order-by-primary",crm]
    def dumps():
        return (source_dump(),subprocess.run(args,env=env,capture_output=True,check=True,timeout=30).stdout)
    def summary(): return journey_command(config,"status")["journey_registry"]
    def fetch(ok=True,**kw):
        return report("campaign_journey",days=3,instance=key,campaign=cid,code=None if ok else "expected_error",**kw)
    def row(ok=True): return fetch(ok)["campaigns"][0]
    def journey(ok=True): return row(ok)["outcome"]["journey"]
    def occurrences(j): return {o["broadcast_id"]:o for o in j["occurrences"]}
    # Existing P7 registry can operate before the additive CRM-only upgrade.
    # Apply only the new table to the simulated installed schema, twice.
    before_old=old_crm_dump();before_measurement=measurement_command(config,"status")["measurement_registry"]
    crm_query("DROP TABLE growth_campaign_journey")
    assert report(instance=key,campaign=cid)["ok"]
    migration=(ROOT/"database/schema.sql").read_text().split("CREATE TABLE IF NOT EXISTS growth_campaign_journey",1)[1]
    for _ in range(2): crm_query("CREATE TABLE IF NOT EXISTS growth_campaign_journey"+migration)
    assert old_crm_dump()==before_old and measurement_command(config,"status")["measurement_registry"]==before_measurement
    assert summary()["registered_campaigns"]==0
    j=journey()
    assert not j["registered"] and not j["complete"] and len(j["occurrences"])==1
    assert j["aggregate"]["unique_accounts"]["ack"]["exact"] is None

    buttons=literal([[dict(kind="buy",text="PRIVATE_P9_COPY")]])
    def job(id_,segment,ids,at,*,automation=None,template=None,tracked=True):
        definition=dict(kind="all",conditions=[dict(kind="users",ids=ids)])
        snapshot=literal(dict(kind="segment",id=segment,definition=definition))
        source(f"INSERT INTO customer_segments(id,title,definition,revision) VALUES({segment},'PRIVATE_P9_SEGMENT',{literal(definition)},REPEAT('a',32))")
        if automation is not None:
            source(f"INSERT INTO send_list(id,type,state,target_group,audience_snapshot,delivery_purpose) VALUES({template},'text',5,'seg_{segment}',{snapshot},'marketing')")
            source("INSERT INTO broadcast_automations(id,template_job_id,actor,actor_row_id,revision,approval_token,mode,start_at,period_seconds,grace_seconds,cooldown_seconds,state) "
                f"VALUES({automation},{template},9001,9001,REPEAT('a',32),REPEAT('b',24),'schedule',{at},0,900,0,'finished')")
        auto=str(automation) if automation is not None else "NULL"
        occ=str(at) if automation is not None else "NULL"
        actor="9001" if automation is not None else "NULL"
        track,attribute=("259200","1209600") if tracked else ("NULL","NULL")
        source("INSERT INTO send_list(id,type,state,target_group,audience_snapshot,audience_frozen_at,confirmed_by,delivery_purpose,automation_id,occurrence_at,automation_actor_row_id,tracking_seconds,attribution_seconds,button_definition,text) "
               f"VALUES({id_},'text',3,'seg_{segment}',{snapshot},FROM_UNIXTIME({at}),9001,'marketing',{auto},{occ},{actor},{track},{attribute},{buttons},'PRIVATE_P9_BODY')")
        return dict(broadcast_id=id_,role="reminder" if automation else "follow_up",automation_id=automation,template_id=template,
                    occurrence_at=at if automation else None,segment_id=segment,audience_sha256=hashlib.sha256(",".join(map(str,sorted(ids))).encode()).hexdigest())
    def recipient(id_,uid,at,state="acknowledged",tracked=True,touched=True):
        code="403" if state=="rejected" else "NULL"
        source("INSERT INTO broadcast_recipients(broadcast_id,user_row_id,userid,delivery_state,attempted_at,resolved_at,error_code) "
               f"VALUES({id_},{uid},{uid},'{state}',FROM_UNIXTIME({at}),FROM_UNIXTIME({at}),{code})")
        if state=="acknowledged" and tracked:
            touch,message,until=(str(at),"1",str(at+1209600)) if touched else ("NULL","NULL","NULL")
            source("INSERT INTO broadcast_ad_entries(broadcast_id,user_row_id,userid,token_sha256,ack_at,track_until,last_touch_at,last_message_id,touch_until) "
                   f"VALUES({id_},{uid},{uid},SHA2('PRIVATE_P9_{id_}_{uid}',256),{at},{at+259200},{touch},{message},{until})")
    def attribution(op,id_,uid,touch,admitted):
        source("INSERT INTO broadcast_ad_attributions(service_operation_id,broadcast_id,user_row_id,touch_at,touch_message_id,admitted_at) "
               f"VALUES({op},{id_},{uid},{touch},1,{admitted})")
    source(f"UPDATE broadcast_ad_entries SET last_touch_at={start},last_message_id=1,touch_until={start+1209600} WHERE broadcast_id=70")
    attribution(30,70,101,start,start+1);attribution(20,70,102,start,start+1)
    r_at=start+2*86400;f_at=start+3*86400
    reminder=job(71,6,[101,102,104],r_at,automation=2,template=57)
    for uid in (101,102): recipient(71,uid,r_at)
    recipient(71,104,r_at,state="rejected")
    follow=job(72,7,[105],f_at);recipient(72,105,f_at)
    noattr=job(73,8,[106],f_at+1);recipient(73,106,f_at+1,touched=False)
    operation(71,101,3*86400+2,"BUY",743,100,25,quantity=4)
    operation(72,105,3*86400+5,"BUY",743,100,100,stage="cancelled")
    operation(73,105,3*86400+6,"BUY",743,100,0,stage="awaiting_funds")
    attribution(71,71,101,r_at,f_at+2);attribution(15,71,101,r_at,f_at);attribution(16,71,102,r_at,f_at+1)
    attribution(72,72,105,f_at,f_at+5);attribution(73,72,105,f_at,f_at+6)
    source(f"INSERT INTO pays(id,hash_id,user_id,type,plan_id,server_id,price,request_date,state,checkout_operation_id) VALUES(99073,'PRIVATE_P9_ORDER',105,'BUY_SUB',7,743,100,{f_at+6},'pending',73)")
    pc,pv=optional_insert_fields(source,"payment_attempts",order_hash="'PRIVATE_P9_ORDER'",local_amount_toman="100")
    source(f"INSERT INTO payment_attempts(pay_row_id,provider,quote_amount,quote_currency,stage,service_operation_id{pc}) "
           f"VALUES(99073,'fixture',100,'IRT','pending',73{pv})")
    record=dict(campaign_id=cid,instance=key,original_broadcast_id=70,rule_id=binding["rule_id"],occurrences=[reminder,follow,noattr])
    document=dict(format_version=1,journeys=[record])
    stored=journey_command(config,"import",document)["journey_registry"]
    assert stored["registered_campaigns"]==1 and stored["supplemental_occurrences"]==3 and stored["stale_bindings"]==0
    assert measurement_command(config,"status")["measurement_registry"]==before_measurement
    export=work/"journey-export.json"
    assert journey_command(config,"export",output=export)["journey_registry"]==stored
    assert export.stat().st_mode&0o777==0o600
    exact=json.loads(export.read_text());export.unlink()
    assert journey_command(config,"import",exact)["journey_registry"]==stored
    for bad,code in [(dict(record,rule_id=999),"journey_measurement_binding_mismatch"),
                     (dict(record,instance=peer_root.name),"journey_measurement_binding_mismatch"),
                     (dict(record,occurrences=[reminder,reminder]),"journey_duplicate_occurrence")]:
        journey_command(config,"import",dict(format_version=1,journeys=[bad]),code=code)
        assert summary()==stored
    crm_query("CREATE TRIGGER fixture_journey_fail BEFORE INSERT ON growth_campaign_journey FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture failure'")
    try:
        journey_command(config,"import",document,code="database_error")
        assert summary()==stored
    finally: crm_query("DROP TRIGGER fixture_journey_fail")
    before=dumps()
    j=journey();assert j["ok"] and j["complete"],j
    assert j["source_cutoff"]>0
    a=j["aggregate"];o=occurrences(j)
    assert list(o)==[70,71,72,73],o
    assert a["known_frozen_per_send_total"]==8 and a["known_delivery_state_counts"]["acknowledged"]==6,a
    expected=dict(frozen=6,ack=4,tracked=4,entry=3,funded=3,completed=2,positive=2)
    assert a["unique_accounts"]=={k:dict(known=v,exact=v) for k,v in expected.items()},a
    c=a["known_attributed_conversion"]
    assert tuple(c[k] for k in ("admitted","unknown","funded","completed","paid","refunded","net","positive_completed_operations","positive_completed_net"))==(7,0,6,5,600,125,475,5,475),c
    assert o[71]["audience_digest_verified"] and o[71]["automation"]["state"]=="finished"
    assert o[71]["retained_rejection_codes"]=={"403":1}
    assert o[72]["conversion"]["admitted"]==2 and o[72]["conversion"]["positive_completed_operations"]==0
    assert o[72]["payment_attempts"]["linked_attempts"]==1 and o[72]["payment_attempts"]["stages"]=={"pending":1}
    assert o[73]["conversion"]["admitted"]==0 and o[73]["tracking"]["unique_entry"]==0
    assert "PRIVATE_P9" not in json.dumps(j)
    assert all(x not in json.dumps(j) for x in ('"userid"','"user_row_id"','"quote_payload"','"token_sha256"','"operation_id"','"order_hash"'))
    # Independent native report for each send. P9 positive-completion metrics
    # are additive projections of native facts; original experiment is untouched.
    for id_ in o:
        php="""require 'src/Broadcast/AdvertisingReports.php';require 'baseInfo.php';
        $db=new mysqli('localhost',$dbUserName,$dbPassword,$dbName,0,$argv[1]);
        echo json_encode(achbotAdReport($db,(int)$argv[2]),JSON_THROW_ON_ERROR);"""
        native_report=json.loads(subprocess.run(["php","-r",php,str(work/"mysql.sock"),str(id_)],cwd=native,env=env,
            capture_output=True,check=True,text=True,timeout=15).stdout)
        assert native_report["outcome"]==o[id_]["broadcast"]
        assert native_report["tracked_ack"]==o[id_]["tracking"]["tracked_ack"]
        assert native_report["unique_entry"]==o[id_]["tracking"]["unique_entry"]
        for metric,value in native_report["conversion"].items():
            equivalent={"unique_funded":"unique_funded_accounts","unique_completed":"unique_completed_accounts"}.get(metric,metric)
            assert o[id_]["conversion"][equivalent]==value,(id_,metric,o[id_],native_report)
    primary=report("experiment_review",days=3,instance=key,campaign=cid)["campaigns"][0]
    joined=row()
    assert joined["outcome"]["assignment_sha256"]==primary["outcome"]["assignment_sha256"]
    assert projection({k:v for k,v in joined["outcome"].items() if k!="journey"})==projection(primary["outcome"])
    assert joined["comparison"]==primary["comparison"]
    def comparable(x):
        j=copy.deepcopy(x);j.pop("source_cutoff",None);return j
    with fpm(work,env,app,[str(native),str(peer_root)]) as request:
        x=request("campaign_journey",key,extra_query={"days":3,"campaign":cid})
        assert x["ok"] and x["complete"]
        assert comparable(x["campaigns"][0]["outcome"]["journey"])==comparable(journey())
        learning=request("experiment_review",key,extra_query={"days":3,"campaign":cid,"query":json.dumps({"view":"learning"})})
        assert learning["ok"] and learning["complete"],learning
        evidence=learning["campaigns"][0]
        assert evidence["assignment_sha256"]==primary["outcome"]["assignment_sha256"]
        assert evidence["primary"]["difference_interval_95_pp"]==primary["comparison"]["difference_interval_95_pp"]
        assert evidence["exposure"]["journey"]["aggregate"]==x["campaigns"][0]["outcome"]["journey"]["aggregate"],evidence
        decision=request("decision_intelligence",key,extra_query={"query":json.dumps(dict(days=3,limit=2,context=["campaigns"],campaign=cid))})
        assert decision["ok"] and not decision["launch_authorized"],decision
        measured=decision["context"]["campaigns"]["campaigns"][0]
        assert measured["outcome"]["assignment_sha256"]==primary["outcome"]["assignment_sha256"]
        assert comparable(measured["outcome"]["journey"])==comparable(journey())
        assert measured["comparison"]==primary["comparison"]
        assert request("campaign_journey",key,auth=None,status=401)["ok"] is False
        assert request("campaign_journey",key,extra_query={"days":3},method="POST",status=405)["ok"] is False
        assert request("campaign_journey",key,status=400)["error"]["code"]=="measurement_invalid_days"
        assert request("campaign_journey",key,extra_query={"days":3,"campaign[]":"x"},status=400)["ok"] is False
    with fpm(work,env,app,[str(native),str(peer_root)],disabled="proc_open") as request:
        assert request("campaign_journey",key,extra_query={"days":3},status=503)["error"]["code"]=="native_generator_process_unavailable"
    assert dumps()==before

    # A malformed native attribution and mismatched retained attempt owner
    # stay explicit; neither becomes verified purchase/payment evidence.
    source(f"UPDATE broadcast_ad_attributions SET admitted_at={r_at+1209600} WHERE service_operation_id=71")
    invalid=journey()
    assert not invalid["complete"] and occurrences(invalid)[71]["conversion"]["unknown"]==1
    assert invalid["aggregate"]["known_attributed_conversion"]["positive_completed_net"]==400
    assert invalid["aggregate"]["unique_accounts"]["positive"]["exact"] is None
    source(f"UPDATE broadcast_ad_attributions SET admitted_at={f_at+2} WHERE service_operation_id=71")
    source("UPDATE pays SET user_id=106 WHERE id=99073")
    invalid=journey()
    assert not invalid["complete"] and occurrences(invalid)[72]["payment_attempts"]["unknown_owner_links"]==1
    assert occurrences(invalid)[72]["payment_attempts"]["linked_attempts"]==0
    source("UPDATE pays SET user_id=105 WHERE id=99073")
    # A retained control-account recipient in a registered occurrence is
    # a scope mismatch, not a valid exposure or an altered assigned arm.
    recipient(73,201,f_at+1,state="rejected")
    invalid=journey(False)
    assert occurrences(invalid)[73]["error"]["code"]=="journey_recipient_identity_mismatch"
    source("DELETE FROM broadcast_recipients WHERE broadcast_id=73 AND userid=201")
    assert journey()["complete"]

    # Archived counts cannot exceed the exact declared audience, even
    # when the recipient journal is unavailable. A retained entry must
    # also match both the recipient UID and native owner row.
    oversized=copy.deepcopy(o[73]["broadcast"]);oversized["total"]=2
    oversized["counts"]["acknowledged"]=2
    source("UPDATE send_list SET history_summary="+literal(oversized)+" WHERE id=73")
    invalid=journey(False)
    assert occurrences(invalid)[73]["error"]["code"]=="journey_frozen_denominator_mismatch"
    assert occurrences(invalid)[71]["status"]=="reported"
    source("UPDATE send_list SET history_summary=NULL WHERE id=73")
    source("UPDATE broadcast_ad_entries SET user_row_id=10106 WHERE broadcast_id=73 AND userid=106")
    invalid=journey(False)
    assert occurrences(invalid)[73]["error"]["code"]=="journey_entry_identity_mismatch"
    source("UPDATE broadcast_ad_entries SET user_row_id=106 WHERE broadcast_id=73 AND userid=106")
    assert journey()["complete"]

    # A compaction summary keeps exact per-send counts, not invented identity.
    source("UPDATE send_list SET history_summary="+literal(dict(o[71]["broadcast"],private_customer_ids=[123456789]))+" WHERE id=71")
    source("DELETE FROM broadcast_recipients WHERE broadcast_id=71")
    compact=journey()
    assert compact["ok"] and not compact["complete"]
    assert occurrences(compact)[71]["broadcast"]==o[71]["broadcast"]
    assert compact["aggregate"]["known_frozen_per_send_total"]==8
    assert compact["aggregate"]["unique_accounts"]["frozen"]==dict(known=5,exact=None)
    assert compact["aggregate"]["unique_accounts"]["ack"]==dict(known=4,exact=4)
    assert "private_customer_ids" not in json.dumps(compact)
    # Compact delivery rows do not make repeated UID entry identities valid.
    source("INSERT INTO broadcast_ad_entries(broadcast_id,user_row_id,userid,token_sha256,ack_at,track_until) "
           f"VALUES(71,10101,101,SHA2('PRIVATE_P9_DUP_UID',256),{r_at},{r_at+259200})")
    invalid=journey(False)
    assert occurrences(invalid)[71]["error"]["code"]=="journey_entry_identity_mismatch"
    source("DELETE FROM broadcast_ad_entries WHERE broadcast_id=71 AND user_row_id=10101")
    # Native tracked-row compaction preserves count but not cross-send identity.
    source("DELETE FROM broadcast_ad_entries WHERE broadcast_id=73")
    source("UPDATE send_list SET history_summary="+literal(o[73]["broadcast"])+",ad_compacted_ack=1 WHERE id=73")
    compact=journey()
    assert occurrences(compact)[73]["tracking"]["count_complete"] and not occurrences(compact)[73]["tracking"]["identity_complete"]
    assert compact["aggregate"]["unique_accounts"]["tracked"]==dict(known=3,exact=None)
    # Independently registered untracked occurrence has unknown attribution,
    # not an invented conversion count or a new fixed-arm denominator.
    untracked=job(74,9,[103],f_at+2,tracked=False)
    recipient(74,103,f_at+2,tracked=False)
    journey_command(config,"import",dict(format_version=1,journeys=[dict(record,occurrences=[reminder,follow,noattr,untracked])]))
    j=journey()
    assert occurrences(j)[74]["conversion"] is None and j["aggregate"]["unique_accounts"]["entry"]["exact"] is None
    # Wrong actual ID, digest and original registry revision must fail
    # explicitly while retaining the original fixed report and valid sends.
    wrong=dict(reminder,audience_sha256="0"*64)
    missing=dict(broadcast_id=999,role="other")
    journey_command(config,"import",dict(format_version=1,journeys=[dict(record,occurrences=[wrong,follow,missing])]))
    j=journey(False);o=occurrences(j)
    assert not j["ok"] and o[71]["error"]["code"]=="journey_audience_digest_mismatch"
    assert o[999]["error"]["code"]=="journey_occurrence_not_admitted" and o[72]["status"]=="reported"
    assert j["aggregate"]["unique_accounts"]["frozen"]["exact"] is None
    journey_command(config,"import",exact)
    changed=copy.deepcopy(saved)
    next(m for m in changed["measurements"] if m["campaign_id"]==cid)["admission_days"]+=1
    measurement_command(config,"import",changed)
    assert summary()["stale_bindings"]==1
    stale=row(False)
    assert stale["journey_error"]["code"]=="journey_measurement_binding_mismatch" and "arms" in stale["outcome"] and "journey" not in stale["outcome"]
    measurement_command(config,"import",saved)
    assert summary()==stored
    # More than one native conversion page, without repeating source facts.
    # This case deliberately creates many operations for the same retained UID
    # to exercise distinct owners independently of operation count.
    if db=="sample_alpha_db":
        op_ids=list(range(100000,100550));stamp=f_at+20
        quote=literal(dict(request=dict(price=100,kind="BUY",quantity=1,server_id=743,order_id=0)))
        for offset in range(0,len(op_ids),100):
            batch=op_ids[offset:offset+100]
            source("INSERT INTO wallet_entries(id,source_kind,source_ref,leg,user_row_id,userid,delta_toman,balance_before,balance_after,actor_userid,created_at) VALUES"+
                ",".join(f"({op*2},'service_debit','{op}',0,101,101,-100,1000,900,0,NOW(6))" for op in batch))
            source("INSERT INTO service_operations(id,command_kind,command_ref,user_row_id,userid,kind,quote_payload,quote_sha256,price_toman,stage,debit_entry_id,created_at,updated_at) VALUES"+
                ",".join(f"({op},'checkout','p9-scale-{op}',101,101,'BUY',{quote},SHA2({quote},256),100,'completed',{op*2},FROM_UNIXTIME({stamp}),NOW(6))" for op in batch))
            source("INSERT INTO broadcast_ad_attributions(service_operation_id,broadcast_id,user_row_id,touch_at,touch_message_id,admitted_at) VALUES"+
                ",".join(f"({op},71,101,{r_at},1,{stamp})" for op in batch))
        before=dumps();t=time.monotonic();j=journey()
        assert occurrences(j)[71]["conversion"]["admitted"]==553
        assert occurrences(j)[71]["conversion"]["unique_positive_completed_accounts"]==2
        assert j["aggregate"]["known_attributed_conversion"]["positive_completed_net"]==55475
        assert j["aggregate"]["unique_accounts"]["positive"]["known"]==2
        assert dumps()==before
        print(f"PASS P9 native keyset scale: 557 attributed operations, 550 additional same-account operations, {time.monotonic()-t:.3f}s",flush=True)
    if db=="sample_alpha_db":
        qualify_journey_scale(work,env,config,peer_db,sql,report,measurement_command,saved,exact,source_dump)
    journey_command(config,"import",dict(format_version=1,journeys=[]))
    assert summary()["registered_campaigns"]==0
    print("PASS P9 additive migration, typed registry/import rollback, exact multi-send timeline and union, native attribution/payment/refund oracle, compaction, stale/missing binding, FPM/CLI and read-only invariants",db,flush=True)

def qualify_journey_scale(work,env,config,peer_db,sql,report,measurement_command,saved,existing,source_dump):
    """Independent instance with colliding native IDs and 2,000 per-send rows."""
    cfg=json.loads(config.read_text());peer=next(k for k,v in cfg["instances"].items() if v["source"]["database"]==peer_db)
    crm=cfg["analytics"]["database"];cid="fixture-journey-scale";start=int(time.time())-4*86400
    treated=list(range(910000001,910001201));control=[910002001]
    owners={uid:i+20000 for i,uid in enumerate(treated+control)}
    def source(q): return sql(q,peer_db)
    uc,uv=optional_insert_fields(source,"users",refcode="'0'")
    def batch(values):
        for i in range(0,len(values),200): yield values[i:i+200]
    for ids in batch(treated+control):
        source(f"INSERT INTO users(id,userid,name,username,date{uc}) VALUES"+
            ",".join(f"({owners[uid]},{uid},'PRIVATE_P9_SCALE','fixture','{start-86400}'{uv})" for uid in ids))
    buttons=literal([[dict(kind="buy",text="Buy")]])
    def send(actual,template,automation,segment,definition_ids,frozen,at):
        definition=dict(kind="all",conditions=[dict(kind="users",ids=definition_ids)])
        snapshot=literal(dict(kind="segment",id=segment,definition=definition))
        source(f"INSERT INTO customer_segments(id,title,definition,revision) VALUES({segment},'scale',{literal(definition)},REPEAT('a',32))")
        source(f"INSERT INTO send_list(id,type,state,target_group,audience_snapshot,delivery_purpose) VALUES({template},'text',5,'seg_{segment}',{snapshot},'marketing')")
        source("INSERT INTO broadcast_automations(id,template_job_id,actor,actor_row_id,revision,approval_token,mode,start_at,period_seconds,grace_seconds,cooldown_seconds,state) "
               f"VALUES({automation},{template},9001,9001,REPEAT('a',32),REPEAT('b',24),'schedule',{at},0,900,0,'finished')")
        source("INSERT INTO send_list(id,type,state,target_group,audience_snapshot,audience_frozen_at,confirmed_by,delivery_purpose,automation_id,occurrence_at,automation_actor_row_id,tracking_seconds,attribution_seconds,button_definition) "
               f"VALUES({actual},'text',3,'seg_{segment}',{snapshot},FROM_UNIXTIME({at}),9001,'marketing',{automation},{at},9001,259200,1209600,{buttons})")
        for ids in batch(frozen):
            source("INSERT INTO broadcast_recipients(broadcast_id,user_row_id,userid,delivery_state,attempted_at,resolved_at) VALUES"+
                ",".join(f"({actual},{owners[uid]},{uid},'acknowledged',FROM_UNIXTIME({at}),FROM_UNIXTIME({at}))" for uid in ids))
            source("INSERT INTO broadcast_ad_entries(broadcast_id,user_row_id,userid,token_sha256,ack_at,track_until) VALUES"+
                ",".join(f"({actual},{owners[uid]},{uid},SHA2('p9scale-{actual}-{uid}',256),{at},{at+259200})" for uid in ids))
    send(70,56,1,5,treated,treated[:1000],start)
    send(71,57,2,6,treated[200:],treated[200:],start+86400)
    rule=literal(dict(routes=["standard","custom","renew"],stack=False,scope=dict(servers=[2]),segments=[5],audience=dict(kind="users",ids=treated)))
    source("INSERT INTO discounts(id,hash_id,type,amount,expire_date,expire_count,rule_mode,rule_config,starts_at,ends_at) "
           f"VALUES(12,'p9scale','percent',40,0,1200,'campaign',{rule},{start},{start+14*86400})")
    policy_command(config,"import",dict(format_version=1,reservations=[dict(campaign_id=cid,instance=peer,treatment=treated,control=control)],test_accounts=[],proposals=[]))
    m=dict(campaign_id=cid,instance=peer,db=peer_db,start=start,admission_days=14,primary_endpoint="unique_positive_completed_buy_or_renew",
        scope_server_ids=[2],binding="scheduled",rule_id=12,broadcast_id=70,automation_id=1,template_id=56)
    measurement_command(config,"import",dict(format_version=1,measurements=saved["measurements"]+[m]))
    occurrence=dict(broadcast_id=71,role="reminder",automation_id=2,template_id=57,occurrence_at=start+86400,segment_id=6,
        audience_sha256=hashlib.sha256(",".join(map(str,treated[200:])).encode()).hexdigest())
    j=dict(campaign_id=cid,instance=peer,rule_id=12,original_broadcast_id=70,occurrences=[occurrence])
    journey_command(config,"import",dict(format_version=1,journeys=existing["journeys"]+[j]))
    before=source_dump();t=time.monotonic()
    result=report("campaign_journey",days=3,instance=peer,campaign=cid)
    elapsed=time.monotonic()-t
    r=result["campaigns"][0];a=r["outcome"]["journey"]["aggregate"]
    assert result["complete"] and a["registered_scope_complete"]
    assert a["known_frozen_per_send_total"]==2000 and a["known_delivery_state_counts"]["acknowledged"]==2000
    assert a["unique_accounts"]["frozen"]==a["unique_accounts"]["ack"]==a["unique_accounts"]["tracked"]==dict(known=1200,exact=1200)
    assert a["unique_accounts"]["entry"]==dict(known=0,exact=0) and a["known_attributed_conversion"]["admitted"]==0
    assert r["outcome"]["arms"]["treatment"]["assigned"]==1200
    all_=report("campaign_journey",days=3)
    scoped=[x for x in all_["campaigns"] if x.get("outcome",{}).get("journey")]
    assert len(scoped)==2 and len({x["outcome"]["source_id"] for x in scoped})==2
    assert source_dump()==before
    measurement_command(config,"import",saved)
    policy_command(config,"import",dict(format_version=1,reservations=[],test_accounts=[],proposals=[]))
    print(f"PASS P9 independent instance/overlap scale: 2,000 per-send recipients / 1,200 distinct accounts / {elapsed:.3f}s",flush=True)
