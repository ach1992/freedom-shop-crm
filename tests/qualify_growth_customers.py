"""P8 real native MariaDB/FPM customer drill-down and Explorer qualification.
All identities, costs, invoices and service evidence below are synthetic.
"""
import copy
import hashlib
import json
from pathlib import Path
import shutil
import subprocess
import time
from native_fixture import optional_insert_fields

ROOT=Path(__file__).resolve().parents[1]
PRIVATE="P8_PRIVATE_FIXTURE_DO_NOT_RETURN"


def qualify_customers(cfg, call, sql, cli, env, native, tables, work, *, api=False, scale=False):
    custom=copy.deepcopy(cfg);custom["instances"]={}
    db="customer_fixture";peer="customer_peer";empty="customer_empty"
    schema=(native/"database/current-schema.sql").read_bytes()
    for key,name in (("main",db),("peer",peer),("empty",empty)):
        sql("CREATE DATABASE "+name+" CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")
        subprocess.run(cli+[name],input=schema,env=env,check=True,capture_output=True,timeout=45)
        sql(f"CREATE USER '{name}_reader'@'localhost' IDENTIFIED BY 'fixture-only'")
        for t in tables:sql(f"GRANT SELECT ON {name}.{t} TO '{name}_reader'@'localhost'")
        i=copy.deepcopy(cfg["instances"]["alpha"])
        i.update(name=key,source=dict(i["source"],database=name,user=name+"_reader"))
        custom["instances"][key]=i
    now=int(time.time())-3600
    uc,uv=optional_insert_fields(lambda q:sql(q,db),"users",refcode="'0'")
    oc,ov=optional_insert_fields(lambda q:sql(q,db),"orders_list",transid=f"'{PRIVATE}'")
    def user(uid,age,database=db,extra=""):
        date=str(now-age*86400) if age is not None else "unknown"
        sql(f"INSERT INTO users(userid,name,username,date,phone{uc}) VALUES({uid},'{PRIVATE}','{PRIVATE}','{date}','00000000000'{uv})",database)
        if extra:sql(f"UPDATE users SET {extra} WHERE userid={uid}",database)
        return int(sql(f"SELECT id FROM users WHERE userid={uid}",database))
    def pay(uid,age,amount,plan=7,server=2,kind="BUY_SUB",state="approved",volume=0,days=0,stamp=None):
        ts=now-age*86400 if stamp is None else stamp
        # Unique synthetic invoice key. No production identifiers.
        n=int(sql("SELECT COALESCE(MAX(id),0)+1 FROM pays",db))
        sql(f"INSERT INTO pays(id,hash_id,user_id,type,plan_id,server_id,price,request_date,state,volume,day,payid,description) VALUES({n},'p8-{n}',{uid},'{kind}',{plan},{server},{amount},{ts},'{state}',{volume},{days},'{PRIVATE}','{PRIVATE}')",db)
        return n
    def order(uid,plan,expiry,server=2):
        sql(f"INSERT INTO orders_list(userid,token,fileid,server_id,remark,expire_date,link,amount,status,date{oc}) VALUES({uid},'{PRIVATE}',{plan},{server},'{PRIVATE}',{expiry},'{PRIVATE}',100,1,'{now}'{ov})",db)
    def operation(uid,owner,op,age,price,plan=8,volume=30,days=91,refund=0,valid=True,stage="completed",kind="BUY",source="checkout",quantity=1,cancelled=0,policy=None,subject=None,order_id=1):
        # Use the real pure native quote builder, not a shortened JSON shape.
        # The target is synthetic but structurally follows the native adapter.
        request=dict(kind=kind,variant="standard" if kind=="BUY" else "managed",plan_id=plan,price=price,quantity=quantity,server_id=2,order_id=0 if kind=="BUY" else order_id,days=days,volume=volume,remark=PRIVATE)
        if policy is not None:request["policy"]=policy
        target=dict(provider="pasarguard",endpoint=hashlib.sha256(b"synthetic-endpoint").hexdigest(),physical="pg:"+PRIVATE,panel_id=2)
        if kind=="BUY":target["groups"]=[1]
        else:target["account"]=dict(remark=PRIVATE,uuid=PRIVATE,native=dict(id=1))
        # Seal an actual Native subject observation using the Native target
        # digest owner. No current provider call or inference from a plan.
        quote=subprocess.run(["php","-r", "require 'src/Services/Funding.php';$v=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);if ($v['subject']!==null) {require_once 'src/Services/SubjectFacts.php';$v['request']['policy']['subject_evidence']=$v['subject']+['target_sha256'=>achbotServiceSubjectTargetDigest($v['target'])];}echo achbotServiceJson(['request'=>achbotServiceQuoteRequest($v['request']),'target'=>$v['target']]);"],cwd=native,input=json.dumps(dict(request=request,target=target,subject=subject)),text=True,capture_output=True,check=True,timeout=10).stdout
        # Independent fixture tables have independent ID domains. Allocate
        # against their actual contents, including previously generated rows.
        payid=int(sql("SELECT COALESCE(MAX(id),0)+1 FROM pays",db))
        debit=int(sql("SELECT COALESCE(MAX(id),0)+1 FROM wallet_entries",db));credit=debit+1
        funded=stage!="awaiting_funds" and (stage!="cancelled" or refund>0)
        reserved=quantity if funded and kind=="BUY" else 0
        if funded and price:
            delta=-price if valid else -price+1
            sql(f"INSERT INTO wallet_entries(id,source_kind,source_ref,leg,user_row_id,userid,delta_toman,balance_before,balance_after,actor_userid,created_at) VALUES({debit},'service_debit','{op}',0,{owner},{uid},{delta},1000000,{1000000+delta},0,NOW(6))",db)
        if refund:
            sql(f"INSERT INTO wallet_entries(id,source_kind,source_ref,leg,user_row_id,userid,delta_toman,balance_before,balance_after,actor_userid,created_at) VALUES({credit},'service_refund','{op}',0,{owner},{uid},{refund},900000,{900000+refund},9001,NOW(6))",db)
        resolution="'refunded',9001,NOW(6)" if refund else "NULL,NULL,NULL"
        ref=str(payid) if source=="checkout" else f"fixture-auto-{op}"
        sql(f"INSERT INTO service_operations(id,command_kind,command_ref,user_row_id,userid,kind,quote_payload,quote_sha256,price_toman,stage,debit_entry_id,refund_entry_id,reserved_count,cancelled_count,created_at,updated_at,resolution_kind,resolved_by,resolved_at) VALUES({op},'{source}','{ref}',{owner},{uid},'{kind}','{quote}',SHA2('{quote}',256),{price},'{stage}',{debit if funded and price else 'NULL'},{credit if refund else 'NULL'},{reserved},{cancelled},FROM_UNIXTIME({now-age*86400}),NOW(6),{resolution})",db)
        if source=="checkout":
            ptype={"BUY":"BUY_SUB","RENEW":"RENEW_ACCOUNT","ADD_VOLUME":"INCREASE_VOLUME_1","ADD_TIME":"INCREASE_DAY_1"}[kind]
            sql(f"INSERT INTO pays(id,hash_id,user_id,type,plan_id,server_id,price,request_date,state,checkout_operation_id,payid,agent_count) VALUES({payid},'p8-op-{op}',{uid},'{ptype}',{plan},2,{price},{now-age*86400},'{ 'paid_with_wallet' if stage=='completed' else 'pending'}',{op},'{PRIVATE}',{quantity})",db)
        return payid

    sql("INSERT INTO server_info(id,title,ucount,remark,flag) VALUES(2,'Synthetic Plus','100','x','x'),(12,'Synthetic Lite','100','x','x')",db)
    sql("INSERT INTO server_plans(id,catid,server_id,title,duration_seconds,volume_bytes,price,descr,active,date) VALUES"
        "(7,1,2,'20 GiB current',2678400,21474836480,320000,'x',1,'x'),"
        "(8,1,2,'30 GiB quarterly',7862400,32212254720,550000,'x',1,'x'),"
        "(9,1,2,'10 GiB current',2678400,10737418240,185000,'x',1,'x'),"
        "(10,1,12,'10 GiB Lite',2678400,10737418240,120000,'x',1,'x')",db)
    # Two synthetic customers reproduce the previously observed return-case
    # shape and economics, including a legacy catalogue gap. No real UID.
    a,b=876500001,876500002
    sql("ALTER TABLE users AUTO_INCREMENT=70",peer)
    aid=user(a,350);bid=user(b,400);peer_a=user(a,100,peer)
    assert peer_a!=aid
    for i,(age,amount,plan,server) in enumerate(((320,75000,9,2),(316,150000,7,2),(260,350000,56,9),(254,680000,56,9),(232,380000,65,10),(199,185000,65,10),(96,120000,10,12))):pay(a,age,amount,plan,server)
    for n,amount in enumerate((25000,25000,120000,120000,120000,45000,25000,45000,18000)):
        pay(a,315-n,amount,kind="INCREASE_VOLUME_1",volume=1)
    for age,amount,plan,kind in ((350,55000,7,"BUY_SUB"),(337,75000,8,"BUY_SUB"),(315,75000,9,"BUY_SUB"),(293,75000,9,"RENEW_ACCOUNT"),(196,190000,7,"BUY_SUB"),(166,320000,7,"RENEW_ACCOUNT")):
        pay(b,age,amount,plan,kind=kind)
    # Additional independent cohorts and evidence coverage.
    cid=user(876500003,30);did=user(876500004,180,extra="step='Bot_Blocked'");eid=user(876500005,None);fid=user(876500006,100)
    gid=user(876500007,200);hid=user(876500008,50,extra="marketing_consent=0,marketing_revision=1,marketing_changed_at=UTC_TIMESTAMP(6)");iid=user(876500009,300)
    pay(876500004,130,150,plan=9);pay(876500005,1,100,stamp=0);pay(876500006,5,80,state="paid")
    op_partial=operation(876500007,gid,701,10,100,volume="b:12345",days="s:3600",quantity=4,cancelled=1,refund=25)
    operation(876500007,gid,702,9,100,refund=100,cancelled=1,stage="cancelled")
    operation(876500007,gid,703,8,100,valid=False)
    op_wait=operation(876500006,fid,704,1,100,stage="awaiting_funds")
    # Same pay state in a modern bound operation must not bypass Native
    # service completion. The actual nonterminal operation remains review.
    sql(f"UPDATE pays SET state='paid' WHERE id={op_wait}",db)
    # Actual auto-renew route, no invoice. Future and undated legacy events
    # have explicit coverage limitations; future rows are not in the totals.
    native_lifecycle=(native/"src/Finance/CommercialConditions.php").exists()
    admitted=now-12*86400
    subject=dict(version=1,userid=876500009,order_id=1,
        observed_at_us=admitted*1000000-123456,admitted_at_us=admitted*1000000,
        observation=dict(verified=True,status="active",expire=admitted+7200,quota=1000,used=333,remaining=667),
        cycle=dict(start=admitted-1800,end=admitted+7200),
        consent=dict(status=1,autoRenew="on",auto_renew_since_us=(admitted-86400)*1000000,auto_renew_start_known=1))
    operation(876500009,iid,705,12,200,kind="RENEW",source="automatic_renewal",plan=7,volume=0,days=31,
        subject=subject if native_lifecycle else None)
    pay(876500009,-1,999);pay(876500009,60,50,kind="RENEW_ACCOUNT")
    pc,pv=optional_insert_fields(lambda q:sql(q,db),"payment_attempts",order_hash=f"(SELECT hash_id FROM pays WHERE id={op_wait})")
    sql(f"INSERT INTO payment_attempts(pay_row_id,provider,quote_amount,quote_currency,stage,provider_reference,checkout_url,service_operation_id{pc}) VALUES({op_wait},'bank_transfer',100,'IRT','review','{PRIVATE}','{PRIVATE}',704{pv})",db)
    def invoke(command,key=None,query=None,ok=True,config=custom,raw=False):
        opts=[] if query is None else ["--query="+json.dumps(query,separators=(",",":"))]
        obj=call(command,key,ok=ok,custom=config,raw=True,options=opts)
        assert PRIVATE not in json.dumps(obj) and '00000000000' not in json.dumps(obj),obj
        assert '"uid"' not in json.dumps(obj) and '"userid"' not in json.dumps(obj),obj
        return obj if raw or key is None else obj["instances"][key]
    def detail(customer_id,section="history",**opts):return invoke("customer","main",dict(customer_id=customer_id,section=section,**opts))
    # Lapsed selection before return and shared aggregate reconciliation.
    p=invoke("customers","main",dict(filters=dict(cohorts=["paid_lapsed_92_180"],behaviors=["long_loyal"],min_last_paid_days=92,max_last_paid_days=180),sort="spend",direction="desc",limit=1))
    assert p["matched"]==2 and [x["customer_id"] for x in p["page"]["rows"]]==[a] and p["page"]["next_offset"]==1,p
    p2=invoke("customers","main",dict(filters=dict(cohorts=["paid_lapsed_92_180"],behaviors=["long_loyal"],min_last_paid_days=92,max_last_paid_days=180),sort="spend",direction="desc",limit=1,offset=1))
    assert [x["customer_id"] for x in p2["page"]["rows"]]==[b] and p2["page"]["next_offset"] is None,p2
    # Same numeric customer identity across source scopes, irrespective of
    # their physical row identities; obsolete field must never be reinterpreted.
    assert aid!=a and bid!=b
    assert invoke("customer","main",dict(customer_id=aid))["found"] is False
    assert not invoke("customer","main",dict(id=aid),ok=False,raw=True)["ok"]
    assert detail(a,"profile")["customer"]["customer_id"]==a
    for id,paid,count,renew,volume,gap in ((a,2483000,7,0,9,96),(b,790000,4,2,0,166)):
        d=detail(id,limit=100);c=d["customer"];h=d["page"]["rows"]
        assert (c["retained_positive_service_net_toman"],c["buy_count"],c["renew_count"],c["volume_count"],c["last_paid_days"])==(paid,count,renew,volume,gap),c
        assert sum(x["net_toman"] for x in h)==paid and len(h)==count+renew+volume,h
        assert c["valid_local_orders"]==0 and c["subscription_behavior"]=="long_loyal"
    old=detail(a,limit=100)["page"]["rows"]
    legacy=[x for x in old if x["server_id"] in (9,10)]
    assert len(legacy)==4 and all(x["current_plan_title"] is None and x["recorded_volume_bytes"] is None and x["recorded_duration_seconds"] is None for x in legacy),legacy
    assert all(x["recorded_volume_bytes"]==1073741824 for x in old if x["route"]=="volume")
    assert all(x["legacy_invoice_quantity"]==1 and x["quoted_quantity"] is None and x["cancelled_count"] is None and x["retained_quantity"] is None and x["quantity_evidence"]=="legacy_invoice_only" for x in old)
    # A current catalogue match is useful context, not proof of old paid units.
    assert any(x["current_catalogue_volume_bytes"]==10737418240 and x["recorded_volume_bytes"] is None for x in old if x["route"]=="buy")
    # Return transactions and actual campaign journal evidence.
    operation(a,aid,801,0,192000,plan=7,volume=20,days=31)
    operation(b,bid,802,0,330000,plan=8,volume=30,days=91)
    order(a,7,now+31*86400);order(b,8,now+91*86400)
    # A second retained advertising entry can remain even when its recipient
    # detail is absent. Do not synthesize a recipient state or count it twice.
    sql("INSERT INTO send_list(id,type,state,delivery_purpose,tracking_seconds,attribution_seconds,text) VALUES(81,'text',3,'marketing',259200,1209600,'"+PRIVATE+"'),(82,'text',3,'marketing',259200,1209600,'"+PRIVATE+"')",db)
    sql(f"INSERT INTO broadcast_recipients(broadcast_id,user_row_id,userid,delivery_state,attempted_at,resolved_at) VALUES(81,{aid},{a},'acknowledged',NOW(6),NOW(6)),(81,{bid},{b},'acknowledged',NOW(6),NOW(6))",db)
    for broadcast,owner,uid,op in ((81,aid,a,801),(82,bid,b,802)):
        token=hashlib.sha256(f"synthetic-{broadcast}-{owner}".encode()).hexdigest()
        sql(f"INSERT INTO broadcast_ad_entries(broadcast_id,user_row_id,userid,token_sha256,ack_at,track_until,last_touch_at,last_message_id,touch_until) VALUES({broadcast},{owner},{uid},'{token}',{now-200},{now+259000},{now-100},1,{now+1209500})",db)
        sql(f"INSERT INTO broadcast_ad_attributions(service_operation_id,broadcast_id,user_row_id,touch_at,touch_message_id,admitted_at) VALUES({op},{broadcast},{owner},{now-100},1,{now})",db)
    for id,expected,vol,days in ((a,2675000,20,31),(b,1120000,30,91)):
        d=detail(id);c=d["customer"];h=d["page"]["rows"][0]
        assert c["retained_positive_service_net_toman"]==expected and c["valid_local_orders"]==1,c
        assert h["source_kind"]=="checkout" and h["recorded_volume_bytes"]==vol*1073741824 and h["recorded_duration_seconds"]==days*86400,h
        assert h["current_owner_matches"]==1 and h["refund_toman"]==0
        assert h["quote_evidence"]=="digest_and_binding_match" and (h["quoted_quantity"],h["cancelled_count"],h["retained_quantity"])==(1,0,1)
        assert detail(id,"orders")["page"]["rows"][0]["locally_valid"]==1
    ca=detail(a,"campaigns")["page"]["rows"]
    cb=detail(b,"campaigns")["page"]["rows"]
    assert ca[0]["broadcast_id"]==81 and ca[0]["last_touch_at"]==now-100 and ca[0]["retained_attributed_operation_count"]==1
    assert [x["broadcast_id"] for x in cb]==[82,81] and cb[0]["delivery_state"] is None and cb[0]["ack_at"]==now-200,cb
    assert detail(b,"attributions")["page"]["rows"][0]["operation_id"]==802
    p=detail(876500007,limit=100);assert p["customer"]["retained_positive_service_net_toman"]==75 and p["customer"]["unknown_native_sales"]==1,p
    h=p["page"]["rows"];assert len(h)==1 and h[0]["gross_toman"]==100 and h[0]["refund_toman"]==25 and h[0]["net_toman"]==75,h
    assert h[0]["recorded_volume_bytes"]==12345 and h[0]["recorded_duration_seconds"]==3600,h
    assert (h[0]["quoted_quantity"],h[0]["cancelled_count"],h[0]["retained_quantity"])==(4,1,3) and h[0]["quantity_evidence"]=="native_quote_and_cancellation" and h[0]["legacy_invoice_quantity"] is None,h
    # Independent native purchase-count oracle for the bulk partial refund.
    stamp=now-10*86400
    native_count=subprocess.run(["php","-r","require 'src/Finance/ServiceHistory.php';$db=new mysqli('localhost','customer_fixture_reader','fixture-only','customer_fixture',0,$argv[1]);echo achbotServicePurchaseCount($db,(int)$argv[2],(int)$argv[2]);",str(work/"mysql.sock"),str(stamp)],cwd=native,env=env,text=True,capture_output=True,check=True,timeout=10).stdout
    assert int(native_count)==h[0]["retained_quantity"]==3,native_count

    support="supported" if native_lifecycle else "unsupported"
    ops=detail(876500007,"operations")["page"]["rows"]
    assert len(ops)==3 and ops[0]["debit_evidence"]=="unverified_debit" and ops[1]["refund_delta_toman"]==100,ops
    evidence={x["operation_id"]:x for x in ops}
    assert all(x["native_evidence_support"]==support for x in ops),ops
    assert evidence[703]["native_current_completed"] is None and evidence[703]["native_retained_toman"] is None,evidence[703]
    if native_lifecycle:
        assert evidence[701]["native_current_completed"]==0 and evidence[701]["native_current_partial_retained"]==1,evidence[701]
        assert (evidence[701]["native_funded_toman"],evidence[701]["native_refunded_toman"],evidence[701]["native_retained_toman"])==(100,25,75),evidence[701]
        assert evidence[701]["native_event_refunded"]==1 and evidence[701]["native_event_refunded_at"] is not None,evidence[701]
        assert evidence[701]["native_successful_at_us"] is None,evidence[701]
        assert evidence[702]["native_current_refunded"]==1 and evidence[702]["native_retained_toman"]==0,evidence[702]
    else:
        assert all(x["native_current_completed"] is None and x["native_retained_toman"] is None for x in ops),ops
    # Current consent and a retained original service clock are distinct.
    consent=detail(a,"orders")["page"]["rows"][0]
    assert consent["native_evidence_support"]==support,consent
    if native_lifecycle:
        assert consent["native_auto_renew"]==0 and consent["native_consent_since_us"] is None,consent
    else: assert consent["native_auto_renew"] is None,consent
    auto=detail(876500009,"operations")["page"]["rows"][0]
    assert auto["native_evidence_support"]==support,auto
    if native_lifecycle:
        assert auto["native_current_completed"]==1 and auto["native_event_completed"]==1,auto
        assert auto["native_event_completed_at"] is None and auto["native_successful_at_us"] is None,auto
        expected_subject=dict(native_order_id=1,native_subject_observed_at_us=subject["observed_at_us"],
            native_subject_admitted_at_us=subject["admitted_at_us"],native_subject_ended=0,
            native_subject_time_unlimited=0,native_subject_volume_unlimited=0,
            native_subject_remaining_seconds=7200,native_subject_remaining_bytes=667,
            native_subject_time_ratio_remaining=7200,native_subject_time_ratio_total=9000,
            native_subject_volume_ratio_remaining=667,native_subject_volume_ratio_total=1000,
            native_subject_auto_renew=1,native_subject_consent_since_us=subject["consent"]["auto_renew_since_us"],
            native_subject_consent_start_known=1)
        assert all(auto[k]==v for k,v in expected_subject.items()),(auto,expected_subject)
        print("PASS N2 sealed original subject: exact reference, original clocks, time and byte boundaries, ratio and consent; no live observation inferred",flush=True)
    else: assert auto["native_current_completed"] is None,auto
    print("PASS N2 retained service proof: partial, refund, corrupt ledger, missing success clock and version-aware consent",flush=True)
    assert detail(876500007,"wallet")["page"]["returned"]==5
    assert detail(876500007,"promotions")["page"]["rows"]==[]
    f=detail(876500006,"payments")["page"]["rows"];assert any(x["attempt_stage"]=="review" and x["service_operation_reference_present"]==1 for x in f),f
    paid=detail(876500006)
    assert paid["customer"]["retained_positive_service_net_toman"]==80 and paid["customer"]["unresolved_markers"]>0,paid
    assert paid["page"]["returned"]==1 and paid["page"]["next_offset"] is None and paid["page"]["rows"][0]["source_kind"]=="legacy"
    # Historical top-ups are not service sales or unresolved solely due to
    # missing modern bindings. A real pending operation is still visible.
    topup=pay(876500003,2,50,kind="INCREASE_WALLET",state="paid")
    sql(f"UPDATE pays SET draft_expires_at={now+86400} WHERE id={topup}",db)
    topup_profile=detail(876500003)["customer"]
    assert topup_profile["positive_events"]==0 and topup_profile["unresolved_markers"]==0,topup_profile
    sql(f"DELETE FROM pays WHERE id={topup}",db)
    assert detail(876500005)["customer"]["unknown_event_dates"]==1 and detail(876500005)["page"]["rows"][0]["request_at"] is None
    assert detail(876500003)["customer"]["positive_events"]==0 and detail(876500003)["page"]["rows"]==[]
    assert detail(876500004)["customer"]["cohort"]=="not_marketing_reachable"
    assert detail(876500008)["customer"]["marketing_preference"]=="off"
    auto_history=detail(876500009)["page"]["rows"]
    assert [x["route"] for x in auto_history]==["auto","renew"]
    # A verified native zero and a missing legacy field are distinct facts.
    assert auto_history[0]["recorded_volume_bytes"]==0 and auto_history[1]["recorded_volume_bytes"] is None
    # Bad quote integrity must not make the purchased units or quantity known,
    # nor change the retained ledger-backed net sale definition.
    sql("UPDATE service_operations SET quote_sha256=REPEAT('0',64) WHERE id=701",db)
    corrupt=detail(876500007)["page"]["rows"][0]
    def assert_unknown_binding(row):
        assert row["quote_evidence"]=="unverified_quote" and row["recorded_volume_bytes"] is None and row["recorded_duration_seconds"] is None and row["quoted_quantity"] is None and row["retained_quantity"] is None and row["cancelled_count"]==1,row
        assert (row["gross_toman"],row["refund_toman"],row["net_toman"])==(100,25,75),row
        assert not any(k.startswith("_quote") or k.startswith("_volume") or k.startswith("_day") for k in row),row
    assert_unknown_binding(corrupt)
    original=sql("SELECT quote_payload FROM service_operations WHERE id=701",db).strip()
    good=json.loads(original)
    def replace_quote(payload):
        literal="CONVERT(X'"+payload.encode().hex()+"' USING utf8mb4)"
        sql(f"UPDATE service_operations SET quote_payload={literal},quote_sha256=SHA2({literal},256) WHERE id=701",db)
    # Correctly hashed structural/type mismatches remain valid storage and
    # positive ledger-backed sales, but fail the native strict read contract.
    missing=copy.deepcopy(good);del missing["target"]
    invalid=[missing,dict(good,target="not-an-array")]
    for key,value in (("order_id","0"),("server_id","2"),("price","100"),("kind","RENEW")):
        bad=copy.deepcopy(good);bad["request"][key]=value;invalid.append(bad)
    for bad in invalid:
        replace_quote(json.dumps(bad,separators=(",",":")))
        assert sql("SELECT quote_sha256=SHA2(quote_payload,256) FROM service_operations WHERE id=701",db).strip()=="1"
        assert_unknown_binding(detail(876500007)["page"]["rows"][0])
    # PHP uses the last duplicate JSON key; generated SQL identity may coerce
    # it. This preserves the native PHP read-side result rather than SQL type.
    replace_quote(original.replace('"server_id":2','"server_id":2,"server_id":"2"',1))
    assert_unknown_binding(detail(876500007)["page"]["rows"][0])
    replace_quote(original)
    sql("UPDATE service_operations SET cancelled_count=5 WHERE id=701",db)
    inconsistent=detail(876500007)["page"]["rows"][0]
    assert inconsistent["quoted_quantity"]==4 and inconsistent["cancelled_count"]==5 and inconsistent["retained_quantity"] is None and inconsistent["quantity_evidence"]=="inconsistent_cancellation" and inconsistent["net_toman"]==75,inconsistent
    sql("UPDATE service_operations SET cancelled_count=1 WHERE id=701",db)
    assert detail(876500007)["page"]["rows"][0]["retained_quantity"]==3
    print("PASS P8 native quote binding, correctly hashed malformed bindings, private evidence, bulk cancellation and native purchase-count oracle",flush=True)
    # Profile history matches the existing lifecycle rollup and exact
    # shared behavior (not a second financial interpretation).
    before=invoke("customers","main",dict(limit=100));rows=before["page"]["rows"]
    assert before["matched"]==9 and len(rows)==9,before
    refreshed=call("refresh","main",custom=custom)["main"]
    assert refreshed["refresh"]=="success"
    life=call("lifecycle","main",custom=custom)["main"]["lifecycle"]
    assert sum(x["retained_positive_service_net_toman"] for x in rows)==life["totals"]["history_spend_toman"],(rows,life)
    for cohort,counts in life["cohorts"].items():
        assert sum(x["cohort"]==cohort for x in rows)==counts["users"]
    # Ties, offsets and combined filters are deterministic within a snapshot.
    z=invoke("customers","main",dict(filters=dict(min_subscription_count=1,locally_valid=True),sort="subscription_count",direction="desc",limit=1))
    assert z["matched"]==2 and z["page"]["next_offset"]==1,z
    z=detail(a,limit=2,offset=2);assert z["page"]["returned"]==2 and z["page"]["next_offset"]==4,z
    assert detail(a,limit=2,offset=1000)["page"]["next_offset"] is None
    assert invoke("customers","main",dict(filters=dict(cohorts=[])))["matched"]==0
    assert invoke("customers","empty")["page"]["rows"]==[]
    assert invoke("customer","empty",dict(customer_id=1))["found"] is False
    cross=invoke("customer","main",dict(customer_id=a,section="profile"),raw=True)["peer_identity"]
    assert cross["coverage_complete"] and cross["instances"]["peer"]["customer_id"]==a and cross["instances"]["empty"]["status"]=="not_found",cross
    bad=copy.deepcopy(custom);bad["instances"]["peer"]["source"]["database"]="p8_missing_fixture"
    cross=invoke("customer","main",dict(customer_id=a,section="profile"),config=bad,raw=True)["peer_identity"]
    assert not cross["coverage_complete"] and cross["instances"]["peer"]["status"]=="unavailable",cross
    partial=invoke("customers",config=bad,ok=False,raw=True)
    assert partial["instances"]["main"]["matched"]==9 and "error" in partial["instances"]["peer"]
    # Lack of optional detail-table permission fails explicitly; profile and
    # other sections continue through their own qualified query set.
    sql(f"REVOKE SELECT ON {db}.server_info FROM '{db}_reader'@'localhost'")
    failed=invoke("customer","main",dict(customer_id=a,section="history"),ok=False)
    assert failed["error"]["stage"]=="customer_history",failed
    assert detail(a,"profile")["found"]
    sql(f"GRANT SELECT ON {db}.server_info TO '{db}_reader'@'localhost'")
    for q in (dict(limit=0),dict(filters=dict(min_spend_toman=10,max_spend_toman=5)),dict(sort="unknown"),dict(filters=dict(locally_valid=1)),dict(filters=dict(unrecognized=1))):
        assert not invoke("customers","main",q,ok=False,raw=True)["ok"]
    assert not invoke("customer",query=dict(customer_id=a),ok=False,raw=True)["ok"]
    assert not invoke("customer","main",dict(customer_id="1"),ok=False,raw=True)["ok"]
    print("PASS P8 retained customer cases, legacy gaps, refund/unknown/auto, sections, exact peer match, filters, pagination, lifecycle reconciliation and error isolation",flush=True)

    def source_dump():
        return subprocess.check_output(["mariadb-dump","--no-defaults","--protocol=SOCKET","--socket="+str(work/"mysql.sock"),"-uroot","--single-transaction","--skip-dump-date","--skip-comments","--order-by-primary","--databases",db,peer,empty],env=env,timeout=45)
    before_dump=source_dump()
    # Existing write-capable source accounts must still perform only read
    # transactions. Use an explicitly synthetic account, never production.
    sql("CREATE USER 'p8_writer'@'localhost' IDENTIFIED BY 'fixture-only'")
    for name in (db,peer,empty):sql(f"GRANT SELECT,INSERT,UPDATE,DELETE ON {name}.* TO 'p8_writer'@'localhost'")
    writer=copy.deepcopy(custom)
    for i in writer["instances"].values():i["source"]["user"]="p8_writer"
    invoke("customers",config=writer)
    for section in ("history","orders","payments","operations","campaigns","attributions","wallet","promotions"):
        assert invoke("customer","main",dict(customer_id=a,section=section),config=writer)["found"]
    assert source_dump()==before_dump
    if api:
        from qualify_growth_api import configure_principal, fpm,TOKEN
        app=work/"customer-api-app";app.mkdir()
        shutil.copy2(ROOT/"api.php",app/"api.php");shutil.copytree(ROOT/"src",app/"src")
        (app/"scripts").mkdir();(app/"config").mkdir(mode=0o700)
        for f in ("generate_lifecycle_review_sql.php","native_query_bundle.php","customer_queries.php","read_purchased_volume.php"):
            shutil.copy2(ROOT/"scripts"/f,app/"scripts"/f)
        active=copy.deepcopy(writer);configure_principal(active)
        (app/"config"/"config.json").write_text(json.dumps(active));(app/"config"/"config.json").chmod(0o600)
        with fpm(work,env,app,[str(native)]) as request:
            q=dict(filters=dict(min_subscription_count=1,locally_valid=True),limit=20)
            http=request("customers","main",extra_query={"query":json.dumps(q)})
            expected=invoke("customers","main",q,config=writer)
            assert http["ok"] and http["instances"]["main"]["page"]==expected["page"]
            for section in ("history","orders","payments","operations","campaigns","attributions","wallet","promotions"):
                q=dict(customer_id=a,section=section)
                got=request("customer","main",extra_query={"query":json.dumps(q)})
                expected=invoke("customer","main",q,config=writer)
                assert got["ok"] and got["instances"]["main"]["page"]==expected["page"],(section,got)
                assert PRIVATE not in json.dumps(got)
            q=dict(customer_id=876500007,section="history")
            got=request("customer","main",extra_query={"query":json.dumps(q)})
            assert got["instances"]["main"]["page"]==invoke("customer","main",q,config=writer)["page"]
            assert got["instances"]["main"]["page"]["rows"][0]["retained_quantity"]==3 and PRIVATE not in json.dumps(got)
            assert request("customer",extra_query={"query":json.dumps(dict(customer_id=a))},status=400)["error"]["code"]=="customer_instance_required"
            assert request("customers","main",extra_query={"query[]":"{}"},status=400)["ok"] is False
            assert request("customers","main",extra_query={"query":"{invalid"},status=400)["ok"] is False
            assert request("customers","main",auth=None,status=401)["ok"] is False
            assert request("customer","main",method="POST",extra_query={"query":json.dumps(dict(customer_id=a))},status=405)["ok"] is False
        with fpm(work,env,app,[str(native)],disabled="proc_open") as request:
            assert request("customers","main",status=503)["error"]["code"]=="native_generator_process_unavailable"
        assert source_dump()==before_dump
        print("PASS P8 authenticated actual FPM/CLI parity, denied auth/method, disabled native compiler and unchanged source data",flush=True)
    unknown_row=user(0,30,empty)
    unknown=invoke("customers","empty",dict(limit=1))["page"]["rows"][0]
    assert unknown["customer_id"] is None and not unknown["identity_known"]
    assert not invoke("customer","empty",dict(customer_id=unknown_row))["found"]
    assert not invoke("customer","empty",dict(customer_id=0),ok=False,raw=True)["ok"]
    sql("DELETE FROM users WHERE userid=0",empty)
    print("PASS canonical customer numeric identity, distinct peer physical rows, unknown and obsolete key rejection",flush=True)
    if scale:
        size=40000
        sql(f"INSERT INTO users(userid,name,username,date{uc}) SELECT 900000000+seq,'synthetic','synthetic',{now}-300*86400{uv} FROM seq_1_to_{size}",empty)
        sql(f"INSERT INTO pays(hash_id,user_id,type,plan_id,server_id,price,request_date,state) SELECT CONCAT('p8-scale-',seq),900000000+seq,'BUY_SUB',7,2,100,{now}-100*86400,'approved' FROM seq_1_to_20000",empty)
        start=time.monotonic()
        got=invoke("customers","empty",dict(filters=dict(min_subscription_count=1),limit=100,offset=19899,sort="spend",direction="desc"))
        assert got["inventory"]["users"]==size and got["matched"]==20000 and got["page"]["returned"]==100 and got["page"]["next_offset"]==19999,got
        print(f"PASS P8 representative scale: {size} accounts, 20000 sales, page and exact count in {time.monotonic()-start:.2f}s (not production load proof)",flush=True)

    from qualify_growth_purchased import qualify_purchased
    qualify_purchased(custom,writer,invoke,detail,user,pay,operation,sql,env,native,work,db,peer,empty,now,source_dump,api=api,scale=scale)
    # Run after aggregate and scale oracles so additional trial evidence cannot
    # change their independent customer populations or historical totals.
    qualify_trial_customers(invoke, sql, user, peer, now)
    # A linked Native bulk purchase may allocate zero to an individual
    # order. A renewal can also replace a trial without rewriting amount.
    uid=876589001
    owner=user(uid,400)
    operation(uid,owner,98701,20,1,plan=7,quantity=2)
    sql(f"""INSERT INTO service_effects(id,source_kind,source_ref,actor_userid,ordinal,operation_id,
            effect_kind,target_server_id,target_key,endpoint_sha256,plan_id,remote_username,
            requested_expire,requested_bytes,request_sha256,state,order_id)
            VALUES(98701,'service_operation','98701',{uid},2,LPAD('98701',32,'0'),'create',2,'pg:{PRIVATE}',
            REPEAT('b',64),7,'fixture98701',{now+86400},100,REPEAT('c',64),'local_recorded',98701);
            INSERT INTO orders_list(id,userid,token,fileid,server_id,remark,expire_date,link,amount,status,date,provider_effect_id)
            VALUES(98701,{uid},'',7,2,'fixture98701',{now+86400},'',0,1,'0',98701)""",db)
    def check(kind,paid):
        result=detail(uid,"orders")
        assert result["page"]["rows"][0]["coverage_type"]==kind,result
        assert result["customer"]["valid_paid_orders"]==paid,result
    check("paid_purchase",1)
    sql("UPDATE service_effects SET target_key='wrong' WHERE id=98701",db)
    check("unknown",0)
    assert not invoke("decision_intelligence","main",dict(customer_id=uid))["decision"]["signal_counts"]["renewal_review"]
    sql(f"UPDATE service_effects SET target_key='pg:{PRIVATE}' WHERE id=98701",db)
    sql("UPDATE service_effects SET actor_userid=1 WHERE id=98701",db)
    check("unknown",0)
    sql(f"""UPDATE service_effects SET source_kind='free_trial',source_ref='trial:{uid}',ordinal=1,
           actor_userid={uid} WHERE id=98701;
           INSERT INTO payment_delivery_intents(ordinal,effect_id,order_id,user_id,source_digest,
           sealed_payload,payload_sha256,state,part_count)
           VALUES(1,98701,98701,{uid},REPEAT('e',64),'fixture',REPEAT('c',64),'acknowledged',1)""",db)
    check("public_trial",0)
    sql("UPDATE orders_list SET amount=100,provider_effect_id=NULL WHERE id=98701",db)
    check("unknown",0)  # Missing forward link must not promote trial to a paid proxy.
    sql("UPDATE orders_list SET amount=0,provider_effect_id=98701 WHERE id=98701",db)
    operation(uid,owner,98702,10,100,kind="RENEW",order_id=98702)
    check("public_trial",0)
    operation(uid,owner,98703,8,100,kind="RENEW",order_id=98701)
    check("paid_renewal",1)
    sql("UPDATE service_operations SET quote_sha256=REPEAT('a',64) WHERE id=98703",db)
    check("unknown",0)
    operation(uid,owner,98704,7,100,kind="RENEW",order_id=98701,valid=False)
    check("unknown",0)
    operation(uid,owner,98705,5,100,kind="RENEW",source="automatic_renewal",order_id=98701)
    check("paid_renewal",1)
    operation(uid,owner,98706,3,100,kind="RENEW",order_id=98701,refund=100)
    check("unknown",0)
    # Legacy creation links must be verifiable even on a changed catalogue.
    old=pay(uid,30,75,plan=7)
    sql(f"""INSERT INTO service_effects(id,pay_row_id,ordinal,operation_id,effect_kind,target_server_id,
        target_key,endpoint_sha256,plan_id,remote_username,requested_expire,requested_bytes,
        request_sha256,state,order_id,provider_operation_marker)
        VALUES(98709,{old},1,LPAD('98709',32,'0'),'create',2,'fixture',REPEAT('b',64),7,
        'fixture98709',{now+86400},100,REPEAT('c',64),'local_recorded',98709,CONCAT('achbot:v1:',LPAD('98709',32,'0')));
        INSERT INTO orders_list(id,userid,token,fileid,server_id,remark,expire_date,link,amount,status,date,provider_effect_id)
        VALUES(98709,{uid},'',8,2,'fixture98709',{now+86400},'',75,1,'0',98709)""",db)
    check("legacy_paid_purchase",1)
    sql("UPDATE service_effects SET provider_operation_marker=NULL WHERE id=98709",db)
    check("unknown",0)
    sql("""UPDATE service_effects SET source_kind='legacy_migration',effect_kind='adopt',order_id=NULL,
           pay_row_id=NULL,provider_state='linked',provider_remote_user_id=72,provider_remote_created_at='fixture',
           provider_reference_id=id WHERE id=98709;
           UPDATE orders_list SET provider_remote_user_id=72,provider_remote_created_at='fixture' WHERE id=98709""",db)
    check("unknown",0)
    sql("""UPDATE service_effects SET plan_id=0,provider_operation_marker=CONCAT('achbot:adopt:',operation_id)
           WHERE id=98709""",db)
    def migrated(refs):
        snap=json.dumps(dict(identity_mode="historical_cutover",migration=dict(version=1,references=[
            dict(order_id=oid,owner_id=owner_id,plan_id=7) for oid,owner_id in refs])),separators=(",",":"))
        sql(f"UPDATE service_effects SET provider_snapshot='{snap}',request_sha256=SHA2('{snap}',256) WHERE id=98709",db)
    for refs in ([(98709,1)],[(98708,uid),(98709,1)]):
        migrated(refs)
        check("unknown",0)
        assert not invoke("decision_intelligence","main",dict(customer_id=uid))["decision"]["signal_counts"]["renewal_review"]
    migrated([(98708,1),(98709,uid)])
    check("legacy_amount_proxy",1)
    sql("UPDATE orders_list SET provider_remote_user_id=73 WHERE id=98709",db)
    check("unknown",0)
    if scale:
        sql(f"""INSERT INTO orders_list(id,userid,token,fileid,server_id,remark,expire_date,link,amount,status,date)
            SELECT seq,900000000+seq,'',7,2,'fixture',{now+3*86400},'',0,1,'0' FROM seq_1_to_20000;
            INSERT INTO pays(hash_id,user_id,type,order_id,price,request_date,state)
            SELECT CONCAT('coverage-',seq),900000000+seq,'RENEW_ACCOUNT',seq,50,{now}-86400,'approved'
            FROM seq_1_to_10000""",empty)
        start=time.monotonic()
        d=invoke("decision_intelligence","empty",dict(days=90,view="summary"))["decision"]
        p=d["population"]
        assert (p["valid_paid_accounts"],p["valid_unknown_accounts"],p["valid_trial_accounts"])==(10000,10000,0),p
        assert d["signal_counts"]["renewal_review"]==10000
        print(f"PASS coverage scale: 40k accounts, 20k orders, 10k renewals in {time.monotonic()-start:.2f}s",flush=True)
    print("PASS exact Native order, zero allocation, owner mismatch, checkout/auto renewal and net proof",flush=True)



def qualify_trial_customers(invoke, sql, user, peer, now):
    """Distinguish public receipts from group claims on the same source."""
    public, group, pending, replaced = range(876581001, 876581005)
    sql("""INSERT INTO trial_offers(id,name,group_id,plan_id,server_id,volume_bytes,
           duration_seconds,eligibility,priority,status,revision)
           VALUES(91,'Trial cohort',1,7,2,100,86400,'both',0,'paused',REPEAT('a',32));
           INSERT INTO trial_offer_rounds(offer_id,round_no,created_by) VALUES(91,1,9001)""", peer)
    for key, uid in enumerate((public, group, pending, replaced), start=91):
        owner = user(uid, 30, peer)
        kind, ref = "free_trial", f"trial:{uid}"
        if uid != public:
            kind, ref = "free_trial_offer", f"trial_offer:{uid}:{key}"
            # A historic claim for a different physical owner must not transfer.
            physical = owner if uid != replaced else owner + 10000
            sql(f"""INSERT INTO trial_claims(id,offer_id,round_no,user_row_id,userid,snapshot)
                    VALUES({key},91,1,{physical},{uid},'{{"offer_id":91,"round":1}}')""", peer)
        state = "pending" if uid == pending else "acknowledged"
        sql(f"""INSERT INTO service_effects(id,source_kind,source_ref,actor_userid,ordinal,operation_id,
                reserved_count,effect_kind,target_server_id,target_key,endpoint_sha256,plan_id,
                remote_username,requested_expire,requested_bytes,request_sha256,state,provider_state)
                VALUES({key},'{kind}','{ref}',{uid},1,LPAD('{key}',32,'0'),1,'create',2,'fixture',
                REPEAT('b',64),7,'fixture{key}',{now+86400},100,REPEAT('c',64),'local_recorded','linked');
                INSERT INTO orders_list(id,userid,token,fileid,server_id,remark,expire_date,link,amount,status,date,provider_effect_id)
                VALUES({key},{uid},'',7,2,'fixture{key}',{now+86400},'',0,1,'0',{key});
                UPDATE service_effects SET order_id={key} WHERE id={key};
                INSERT INTO payment_delivery_intents(ordinal,effect_id,order_id,user_id,source_digest,
                sealed_payload,payload_sha256,state,part_count)
                VALUES(1,{key},{key},{uid},REPEAT('e',64),'fixture',REPEAT('c',64),'{state}',1)""", peer)
    expected = {"trial_delivered": {public}, "trial_offer_delivered": {group},
                "any_trial_delivered": {public, group}}
    for uid in (public, group, pending, replaced):
        row = invoke("customer", "peer", dict(customer_id=uid, section="profile"))["customer"]
        assert all(row[flag] is (uid in ids) for flag, ids in expected.items()), row
        trial = uid in (public, group)
        assert (row["valid_local_orders"], row["valid_trial_orders"], row["valid_paid_orders"],
                row["valid_unknown_orders"]) == (1, int(trial), 0, int(not trial)), row
        record = invoke("customer", "peer", dict(customer_id=uid, section="orders"))["page"]["rows"][0]
        assert record["coverage_type"] == {public:"public_trial",group:"group_trial"}.get(uid,"unknown")
        d = invoke("decision_intelligence", "peer", dict(customer_id=uid, days=30))["decision"]
        assert d["retention_counts"] == {("active_trial" if trial else "review_evidence"):1}, d
        assert d["signal_counts"]["renewal_review"] == 0
    for flag, ids in expected.items():
        found = invoke("customers", "peer", dict(filters={flag: True}))
        assert found["matched"] == len(ids) and {r["customer_id"] for r in found["page"]["rows"]} == ids, found
        assert all(r[flag] is True for r in found["page"]["rows"])
    only_group = invoke("customers", "peer", dict(filters=dict(any_trial_delivered=True, trial_delivered=False)))
    assert [r["customer_id"] for r in only_group["page"]["rows"]] == [group]
    print("PASS public vs group trial delivery, pending and replaced account exclusions, Explorer filter parity", flush=True)
