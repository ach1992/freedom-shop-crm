"""P7 independent all-assigned retained-value oracle in a disposable peer schema."""
import json
import subprocess
import time
from native_fixture import optional_insert_fields
from qualify_growth_api import fpm
from planning_fixture import policy_command
from pathlib import Path

def qualify_long_value(work,env,config,app,native,peer_root,peer,peer_db,sql,report,projection,measurement_command,saved,source_dump):
    cfg=json.loads(config.read_text())
    start=int(time.time())-400*86400
    t=[810024101+i for i in range(5)]
    c=[810024201+i for i in range(3)]
    scale_t=list(range(810025001,810025503));scale_c=[810025601]
    owner={}
    def source(q): return sql(q,peer_db)
    uc,uv=optional_insert_fields(source,"users",refcode="'0'")
    def users(ids):
        for offset in range(0,len(ids),100):
            values=[]
            for uid in ids[offset:offset+100]:
                row=len(owner)+1000;owner[uid]=row
                values.append(f"({row},{uid},'PRIVATE_P7_OWNER','fixture','{start-86400}'{uv})")
            source(f"INSERT INTO users(id,userid,name,username,date{uc}) VALUES"+",".join(values))
    users(t+c+scale_t+scale_c)
    index=94000
    def legacy(uid,day,route,amount,marker="",state="approved",date=None):
        nonlocal index
        index+=1
        stamp=start+day*86400 if date is None else date
        kind=dict(buy="BUY_SUB",renew="RENEW_ACCOUNT",volume="INCREASE_VOLUME_1",time="INCREASE_DAY_1",topup="INCREASE_WALLET")[route]
        source(f"INSERT INTO pays(id,hash_id,user_id,type,plan_id,server_id,price,request_date,state,description) VALUES({index},'p7-{index}',{uid},'{kind}',7,2,{amount},{stamp},'{state}','{marker}')")
    def native_sale(uid,day,kind,price,refund=0,auto=False,invalid=False):
        nonlocal index
        index+=1;op=index;pay=op+10000;row=owner[uid];stamp=start+day*86400
        debit=op*3;credit=debit+1;amount=price-1 if invalid else price
        quote=json.dumps(dict(request=dict(kind=kind,plan_id=7,price=price,quantity=1,server_id=2,order_id=0 if kind=="BUY" else 1)),separators=(",",":"))
        source("INSERT INTO wallet_entries(id,source_kind,source_ref,leg,user_row_id,userid,delta_toman,balance_before,balance_after,actor_userid,created_at)"
               f" VALUES({debit},'service_debit','{op}',0,{row},{uid},-{amount},1000,{1000-amount},0,NOW(6))")
        if refund:
            source("INSERT INTO wallet_entries(id,source_kind,source_ref,leg,user_row_id,userid,delta_toman,balance_before,balance_after,actor_userid,created_at)"
                   f" VALUES({credit},'service_refund','{op}',0,{row},{uid},{refund},{1000-amount},{1000-amount+refund},9001,NOW(6))")
        payload="CONVERT(0x"+quote.encode().hex()+" USING utf8mb4)"
        resolution=f"'refunded',9001,NOW(6),{credit},{int(refund==price)}" if refund else "NULL,NULL,NULL,NULL,0"
        command="automatic_renewal" if auto else "checkout"
        ref=f"p7-auto-{op}" if auto else str(pay)
        source("INSERT INTO service_operations(id,command_kind,command_ref,user_row_id,userid,kind,quote_payload,quote_sha256,price_toman,stage,debit_entry_id,created_at,updated_at,resolution_kind,resolved_by,resolved_at,refund_entry_id,cancelled_count)"
               f" VALUES({op},'{command}','{ref}',{row},{uid},'{kind}',{payload},SHA2({payload},256),{price},'completed',{debit},FROM_UNIXTIME({stamp}),NOW(6),{resolution})")
        if not auto:
            typ=dict(BUY="BUY_SUB",RENEW="RENEW_ACCOUNT",ADD_VOLUME="INCREASE_VOLUME_1",ADD_TIME="INCREASE_DAY_1")[kind]
            source(f"INSERT INTO pays(id,hash_id,user_id,type,plan_id,server_id,price,request_date,state,checkout_operation_id) VALUES({pay},'p7-native-{op}',{uid},'{typ}',7,2,{price},{stamp},'paid_with_wallet',{op})")
    native_sale(t[0],0,"BUY",100)
    native_sale(t[0],20,"RENEW",300,100)
    native_sale(t[0],90,"RENEW",150,auto=True)
    legacy(t[0],179,"volume",40)
    legacy(t[0],180,"time",30)
    legacy(t[0],250,"renew",50,"autoRenew_with_wallet")
    legacy(t[0],300,"renew",60,"automatic_renewal")
    native_sale(t[0],330,"BUY",200,200)
    native_sale(t[1],30,"BUY",120)
    legacy(t[1],90,"renew",110)
    legacy(t[2],180,"buy",200)
    native_sale(t[2],181,"ADD_VOLUME",100,30)
    legacy(t[3],1,"buy",60)
    legacy(t[3],1,"renew",40)
    legacy(t[4],-1,"buy",999)
    legacy(t[4],365,"buy",999)
    legacy(t[4],30,"topup",999)
    native_sale(c[0],1,"BUY",100)
    legacy(c[0],365,"renew",100)
    legacy(c[1],50,"volume",90)
    legacy(c[2],300,"buy",80)
    legacy(scale_t[0],2,"buy",60)
    legacy(scale_t[-1],3,"renew",70)
    legacy(scale_c[0],4,"buy",50)
    campaign="fixture-longitudinal"
    scale="fixture-longitudinal-scale"
    policy=dict(format_version=1,reservations=[
        dict(campaign_id=campaign,instance=peer,treatment=t,control=c),
        dict(campaign_id=scale,instance=peer,treatment=scale_t,control=scale_c)],test_accounts=[],proposals=[])
    policy_command(config,"import",policy)
    def binding(cid,at=start):
        return dict(campaign_id=cid,instance=peer,db=peer_db,start=at,admission_days=14,
            primary_endpoint="unique_positive_completed_buy_or_renew",scope_server_ids=None,binding="unbound",
            rule_id=None,broadcast_id=None,automation_id=None,template_id=None)
    def import_bindings(at=start):
        measurement_command(config,"import",dict(format_version=1,measurements=saved["measurements"]+[binding(campaign,at),binding(scale)]))
    import_bindings()
    dump_args=["mariadb-dump","--no-defaults","--protocol=SOCKET","--socket="+str(work/"mysql.sock"),
               "-uroot","--single-transaction","--skip-dump-date","--skip-comments","--order-by-primary"]
    def dumps():
        return (source_dump(),subprocess.run(dump_args+[cfg["analytics"]["database"]],env=env,capture_output=True,check=True,timeout=30).stdout)
    before=dumps()
    def result(days=365,cid=campaign):
        x=report("experiment_review",days=days,instance=peer,campaign=cid)
        assert x["complete"],x
        row=x["campaigns"][0]
        assert "long_horizon" in row["outcome"],row
        assert not any(str(uid) in json.dumps(x) for uid in t+c+scale_t+scale_c)
        assert "PRIVATE_P7_OWNER" not in json.dumps(x)
        return row
    def check(rows,days,expected_t,expected_c):
        v=rows["outcome"]["long_horizon"]
        assert v["window_elapsed"] and v["observed"] and v["window_end_exclusive"]==start+days*86400,v
        keys=["retained_positive_service_net_toman","positive_service_operations","observed_service_owners","observed_subscription_owners","observed_repeat_subscription_owners"]
        for arm,expected,n in (("treatment",expected_t,5),("control",expected_c,3)):
            a=v["arms"][arm]
            assert [a[k] for k in keys]==expected,(days,arm,a)
            assert a["assigned"]==a["current_accounts"]==n and a["coverage_review_accounts"]==0,a
            assert a["retained_net_per_assigned_toman"]==expected[0]/n
            assert a["observed_subscription_rate"]==expected[3]/n
            assert a["observed_repeat_subscription_rate"]==expected[4]/n
            assert sum(z["operations"] for z in a["routes"].values())==expected[1]
            assert sum(z["retained_positive_net_toman"] for z in a["routes"].values())==expected[0]
        assert v["difference"]["retained_net_per_assigned_toman"]==expected_t[0]/5-expected_c[0]/3
        return v
    a90=result(90);check(a90,90,[520,5,3,3,1],[190,2,2,1,0])
    a180=result(180);check(a180,180,[820,8,3,3,2],[190,2,2,1,0])
    a365=result();value=check(a365,365,[1230,13,4,4,2],[270,3,3,2,0])
    assert value["arms"]["treatment"]["routes"]=={
        "buy":dict(operations=4,distinct_owners=4,retained_positive_net_toman=480),
        "renew":dict(operations=3,distinct_owners=3,retained_positive_net_toman=350),
        "auto":dict(operations=3,distinct_owners=1,retained_positive_net_toman=260),
        "volume":dict(operations=2,distinct_owners=2,retained_positive_net_toman=110),
        "time":dict(operations=1,distinct_owners=1,retained_positive_net_toman=30)},value
    assert abs(value["difference"]["observed_subscription_rate_pp"]-100*(4/5-2/3))<1e-9
    assert abs(value["difference"]["observed_repeat_subscription_rate_pp"]-40)<1e-9
    intervals=value["rate_intervals"]["endpoints"]
    assert intervals["subscription"]["difference_interval_95_pp"]["lower_pp"]<0
    assert intervals["subscription"]["difference_interval_95_pp"]["upper_pp"]>value["difference"]["observed_subscription_rate_pp"]
    assert intervals["repeat_subscription"]["treatment_wilson_95"]["lower"]<.4<intervals["repeat_subscription"]["treatment_wilson_95"]["upper"]
    ordinary=report("outcomes",days=365,instance=peer,campaign=campaign)["campaigns"][0]["outcome"]
    assert "long_horizon" not in ordinary
    p=a365["outcome"];assert projection({k:v for k,v in p.items() if k!="long_horizon"})==projection(ordinary)
    assert p["arms"]["treatment"]["unique_positive_completed"]==p["arms"]["control"]["unique_positive_completed"]==1
    assert p["arms"]["treatment"]["post_admission_followup"]["unique_repeat"]==1
    assert a365["comparison"]["arms"]["treatment"]["observed_primary"]==1
    assert a90["outcome"]["assignment_sha256"]==a180["outcome"]["assignment_sha256"]==p["assignment_sha256"]
    at366=result(366)["outcome"]["long_horizon"]
    assert at366["arms"]["treatment"]["retained_positive_service_net_toman"]==2229
    assert at366["arms"]["control"]["retained_positive_service_net_toman"]==370
    partial=result(450)["outcome"]["long_horizon"]
    assert partial["observed"] and not partial["window_elapsed"] and all(v is None for v in partial["difference"].values())
    assert all(v is None for e in partial["rate_intervals"]["endpoints"].values() for v in e.values())
    large=result(365,scale)["outcome"]["long_horizon"]
    assert large["arms"]["treatment"]["assigned"]==large["arms"]["treatment"]["current_accounts"]==502
    assert large["arms"]["treatment"]["observed_service_owners"]==2 and large["arms"]["treatment"]["retained_positive_service_net_toman"]==130,large
    assert large["arms"]["control"]["retained_positive_service_net_toman"]==50
    with fpm(work,env,app,[str(native),str(peer_root)]) as request:
        h=request("experiment_review",peer,extra_query={"days":365,"campaign":campaign})
        assert h["ok"] and h["complete"],h
        assert projection(h["campaigns"][0]["outcome"])==projection(a365["outcome"])
        learning=request("experiment_review",peer,extra_query={"days":365,"campaign":campaign,"query":json.dumps({"view":"learning"})})
        assert learning["ok"] and learning["view"]=="learning",learning
        evidence=learning["campaigns"][0]
        assert evidence["assignment_sha256"]==p["assignment_sha256"] and evidence["assigned"]=={"treatment":5,"control":3}
        assert evidence["primary"]["arms"]["treatment"]["observed_primary"]==1 and evidence["primary"]["admission_window_mature"]
        assert evidence["primary"]["difference_interval_95_pp"]==a365["comparison"]["difference_interval_95_pp"]
        assert evidence["long_value"]["difference"]==value["difference"]
        assert evidence["long_value"]["rate_intervals"]==value["rate_intervals"] and evidence["exposure"] is None
        assert evidence["journey_status"]=="unbound" and not learning["complete"]
        assert not any(str(uid) in json.dumps(learning) for uid in t+c+scale_t+scale_c)
        assert request("experiment_review",peer,extra_query={"days":365,"query":json.dumps({"view":"unknown"})},status=400)["error"]["code"]=="experiment_invalid_view"
        print("PASS compact immutable-arm historical learning, mature primary and long-value parity, unbound exposure uncertainty and focused read contract",flush=True)
        assert request("experiment_review",peer,extra_query={"days":365,"campaign":campaign},auth=None,status=401)["ok"] is False
        assert request("experiment_review",peer,extra_query={"days":365,"campaign":campaign},method="POST",status=405)["ok"] is False
        # Fault only the disposable compiler in this temporary FPM app.
        compiler=app/"scripts/intelligence_queries.php";original=compiler.read_text()
        try:
            compiler.write_text(original.replace("function growthCampaignValueQuery(string $events,array $uncertain,int $now): string {","function growthCampaignValueQuery(string $events,array $uncertain,int $now): string {throw new RuntimeException('fixture_long_value_failure');"))
            h=request("experiment_review",peer,extra_query={"days":365,"campaign":campaign})
            assert not h["ok"] and not h["complete"] and h["campaigns"][0]["comparison"]==a365["comparison"],h
            assert h["campaigns"][0]["outcome"]["long_horizon_error"]["code"]=="native_generator_failed"
            assert request("outcomes",peer,extra_query={"days":365,"campaign":campaign})["ok"]
        finally:compiler.write_text(original)
    assert dumps()==before
    # A missing current owner does not remove its immutable assignment.
    source(f"DELETE FROM users WHERE userid={t[4]}")
    legacy(t[1],100,"buy",100,state="paid")
    legacy(t[2],100,"buy",99,date=0)
    legacy(t[2],500,"buy",99)
    native_sale(t[3],100,"RENEW",100,auto=True,invalid=True)
    before=dumps()
    unknown=result()["outcome"]["long_horizon"]
    u=unknown["arms"]["treatment"]
    assert u["assigned"]==5 and u["current_accounts"]==4 and u["missing_current_accounts"]==1
    assert u["coverage_review_accounts"]==3 and u["invalid_date_events"]==2 and u["unknown_sale_events"]==1,u
    assert u["retained_positive_service_net_toman"]==1330 and u["retained_net_per_assigned_toman"] is None
    assert u["observed_subscription_rate"] is None and all(v is None for v in unknown["difference"].values())
    assert all(e["treatment_wilson_95"] is None and e["difference_interval_95_pp"] is None for e in unknown["rate_intervals"]["endpoints"].values())
    assert dumps()==before
    import_bindings(int(time.time())+86400)
    before=dumps()
    future=result()["outcome"]["long_horizon"]
    assert not future["observed"] and not future["window_elapsed"] and future["arms"]["treatment"]["positive_service_operations"]==0
    assert future["arms"]["treatment"]["retained_net_per_assigned_toman"] is None
    assert dumps()==before
    import_bindings()
    policy_command(config,"import",dict(policy,reservations=[]))
    before=dumps()
    archived=result()
    assert not archived["protected"] and archived["outcome"]["assignment_sha256"]==p["assignment_sha256"]
    assert dumps()==before
    print("P7_LONG_VALUE_NATIVE_PASS: 90/180/365/366 exact all-assigned retained net, repeat, distinct route owners, refund/legacy/native auto, no-converters, half-open, multi-batch, open/future/unknown/archived, primary parity, authenticated FPM and isolated failure, no source/CRM writes")
