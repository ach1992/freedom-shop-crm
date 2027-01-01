"""P10 native purchase evidence, explicit costs and same-source read-only oracle.
Reuse the existing P8 disposable fixture, native builder, source accounts and FPM.
"""
import copy
import json
import shutil
import subprocess
import time
from native_fixture import optional_insert_fields
from qualify_growth_api import configure_principal, fpm,TOKEN,ROOT

GIB=1073741824
DAY=86400

def qualify_purchased(custom,writer,invoke,detail,user,pay,operation,sql,env,native,work,db,peer,empty,now,source_dump,*,api=False,scale=False):
    uid=876500010;customer=user(uid,400)
    oc,ov=optional_insert_fields(lambda q:sql(q,db),"orders_list",transid="'fixture'")
    def fact(id_,base_v,base_d,v,d,mode,route="standard"):
        return dict(id=id_,base=100,saving=0,terms=dict(mode=mode,config=dict(volume=dict(kind="fixed",value=v-base_v))),
            route=route,segments=[],base_volume=base_v,base_days=base_d,volume=v,days=d)
    campaign=fact(901,20,31,30,38,"campaign")
    coupon=fact(902,20,31,25,31,"coupon")
    policy=dict(campaign=campaign,discounts=[coupon])
    operation(uid,customer,80001,5,100,volume=35,days=38,quantity=4,cancelled=1,refund=25,policy=policy)
    cross=fact(903,0,7,5,7,"campaign",route="day")
    cross_policy=dict(campaign=cross,addon_scope=dict(provider="pasarguard",native_entitlement=dict(observed_at=now,expire=now+90*DAY,quota=GIB)))
    operation(uid,customer,80002,10,100,volume=5,days=7,kind="ADD_TIME",policy=cross_policy)
    operation(uid,customer,80003,15,120,volume=12,days=0,kind="ADD_VOLUME")
    operation(uid,customer,80004,20,200,volume=0,days=31,kind="RENEW",source="automatic_renewal")
    operation(uid,customer,80005,30,80,volume="b:12345",days="s:3600",kind="RENEW")
    operation(uid,customer,80006,6,100,refund=100,stage="cancelled",cancelled=1)
    operation(uid,customer,80007,8,0,volume=1,days=1)
    legacy_custom=pay(uid,12,70,volume=7,days=14)
    legacy_standard=pay(uid,13,60)
    legacy_addon=pay(uid,14,30,kind="INCREASE_VOLUME_1",volume=3)
    legacy_auto=pay(uid,16,90,kind="RENEW_ACCOUNT")
    sql(f"UPDATE pays SET description='automatic_renewal' WHERE id={legacy_auto}",db)
    legacy_bulk=pay(uid,17,40,volume=4,days=14)
    sql(f"UPDATE pays SET agent_count=3 WHERE id={legacy_bulk}",db)
    # Scope includes original retained sale identity even if the current
    # users table no longer has that account.
    orphan=pay(876599999,11,45,volume=2,days=31)
    def query(id_=uid,**kw):
        q=dict(days=[30],end_exclusive=now+1,**kw)
        if id_ is not None:q["customer_id"]=id_
        return q
    def get(q=None,key="main",ok=True,config=custom):
        return invoke("purchased_volume",key,query() if q is None else q,ok=ok,config=config)
    def current(x):return x["periods"][0]["current"]
    def prev(x):return x["periods"][0]["previous"]
    def byop(x,id_):return next(r for r in x["page"]["rows"] if r["operation_id"]==id_)
    def bypay(x,id_):return next(r for r in x["page"]["rows"] if r["pay_row_id"]==id_)
    def unit(x,key):return x["units"][key]
    x=get();assert x["found"] and x["identity_known"],x
    w=current(x);t=w["total"];before=prev(x)
    # Native count and P8 retained positive revenue are independent oracles.
    expected_net=75+100+120+200+70+60+30+90+40
    assert t["positive_events"]==9 and t["retained_positive_service_net_toman"]==expected_net,(t,x)
    history=detail(uid,limit=100)["page"]["rows"]
    assert sum(r["net_toman"] for r in history if r["request_at"] is not None and w["start"]<=r["request_at"]<w["end_exclusive"])==expected_net
    assert before["total"]["positive_events"]==1 and before["total"]["retained_positive_service_net_toman"]==80,before
    assert unit(before["total"],"purchased_volume_bytes")["finite_total"]==12345
    assert unit(before["total"],"purchased_duration_seconds")["finite_total"]==3600
    assert unit(t,"purchased_volume_bytes")["finite_total"]==(60+12+7+3)*GIB
    assert unit(t,"effective_volume_bytes")["finite_total"]==(105+5+12)*GIB
    assert unit(t,"bonus_volume_bytes")["finite_total"]==50*GIB
    assert unit(t,"purchased_volume_bytes")["unlimited_events"]==1
    assert unit(t,"purchased_volume_bytes")["unknown_events"]==3
    assert unit(t,"purchased_volume_bytes")["finite_quantity_unknown_events"]==0
    assert unit(t,"purchased_volume_bytes")["nonapplicable_events"]==1
    assert unit(t,"purchased_volume_bytes")["exact_finite_total"] is None
    assert unit(t,"purchased_duration_seconds")["finite_total"]==(93+7+31+14)*DAY
    assert unit(t,"effective_duration_seconds")["finite_total"]==(114+7+31)*DAY
    assert unit(t,"bonus_duration_seconds")["finite_total"]==21*DAY
    assert t["exact_retained_account_count"]==1 and t["observed_net_per_known_paying_account_toman"]==expected_net
    assert w["retained_financial_date_coverage_complete"] and w["economics"]["direct_cost_toman"] is None
    assert sum(g["positive_events"] for g in w["routes"].values())==9
    assert sum(g["retained_positive_service_net_toman"] for g in w["routes"].values())==expected_net
    r=byop(x,80001)
    assert r["promotion_split_evidence"]=="native_original_and_effective" and r["retained_quantity"]==3 and r["quoted_quantity"]==4
    assert (r["gross_toman"],r["refund_toman"],r["net_toman"])==(100,25,75)
    assert unit(r,"purchased_volume_bytes")["retained_total"]==60*GIB
    assert unit(r,"effective_volume_bytes")["retained_total"]==105*GIB
    assert unit(r,"bonus_volume_bytes")["retained_total"]==45*GIB
    assert unit(byop(x,80002),"purchased_volume_bytes")["state"]=="nonapplicable"
    assert unit(byop(x,80002),"bonus_volume_bytes")["retained_total"]==5*GIB
    assert unit(byop(x,80004),"purchased_volume_bytes")["state"]=="unlimited"
    assert unit(bypay(x,legacy_standard),"purchased_volume_bytes")["state"]=="unknown"
    assert unit(bypay(x,legacy_standard),"effective_volume_bytes")["state"]=="unknown"
    assert bypay(x,legacy_auto)["route"]=="auto"
    assert bypay(x,legacy_bulk)["legacy_invoice_quantity"]==3 and unit(bypay(x,legacy_bulk),"purchased_volume_bytes")["retained_total"] is None
    # Verify actual original-unit helper on the immutable stacked and
    # cross-addon quotes, not a second implementation in the assertion.
    for op,v,d in ((80001,20,31),(80002,0,7),(80003,12,0),(80004,0,31)):
        raw=sql(f"SELECT quote_payload FROM service_operations WHERE id={op}",db).strip()
        original=json.loads(subprocess.run(["php","-r","require 'src/Finance/PromotionRules.php';$q=json_decode(stream_get_contents(STDIN),true);echo json_encode(achbotPromotionOriginalQuoteUnits($q['request']));"],cwd=native,input=raw,text=True,capture_output=True,check=True,timeout=10).stdout)
        assert original==dict(days=d,volume=v),original
    assert all(r["operation_id"] not in (80006,80007) for r in x["page"]["rows"])
    assert get(query(limit=2,offset=2))["page"]["next_offset"]==4
    assert get(query(limit=2,offset=1000))["page"]["next_offset"] is None
    assert not get(query(999999))["found"]
    assert not get(query(customer))["found"] # physical row ID is not a UID
    assert not invoke("purchased_volume","main",dict(id=customer),ok=False,raw=True)["ok"]
    portfolio=get(query(None));total=current(portfolio)["total"]
    assert portfolio["page"] is None and total["missing_current_owner_events"]>=1
    assert total["retained_positive_service_net_toman"]>=expected_net+45
    assert current(get(query(None),key="peer"))["total"]["positive_events"]==0
    assert current(get(query(None),key="empty"))["total"]["positive_events"]==0
    all_=invoke("purchased_volume",None,query(None),raw=True)
    assert len(all_["instances"])==3 and len({i["source"]["source_id"] for i in all_["instances"].values()})==3
    # Scope and evidence are explicit: no hidden conversion from actual
    # traffic or external wallet/receipt settlement.
    def e(value,kind="actual"):return dict(value=value,kind=kind,evidence_ref="synthetic evidence")
    costs=[dict(start=w["start"],end_exclusive=w["end_exclusive"],entries={
        "provisioning_toman":e(10),"traffic_toman":e(20,"estimate"),"payment_fees_toman":e(5),"support_toman":e(15),"other_toman":e(0),
        "acquisition_toman":e(10),"acquired_accounts":e(2),"capacity_positive_service_events":e(12)})]
    cost_query=query(costs=costs)
    econ=current(get(cost_query))["economics"]
    assert econ["direct_cost_toman"]==50 and econ["retained_contribution_before_acquisition_toman"]==expected_net-50
    assert econ["retained_contribution_after_acquisition_toman"]==expected_net-60 and econ["cac_toman"]==5
    assert econ["capacity_headroom_positive_service_events"]==3 and econ["contribution_basis"]=="includes_estimate"
    assert prev(get(cost_query))["economics"]["direct_cost_toman"] is None
    # P11 reuses the exact P10 sale/allowance evidence and P8 customer identity.
    def decision(q=None,key="main",config=custom,ok=True,raw=False):
        return invoke("decision_intelligence",key,dict(customer_id=uid,days=30,end_exclusive=now+1) if q is None else q,
                      config=config,ok=ok,raw=raw)
    def row(r):return r["decision"]["page"]["rows"][0]
    dq=dict(customer_id=uid,days=30,end_exclusive=now+1,costs=costs)
    d=decision(dq);r=row(d)
    assert r["customer_id"]==uid and r["periods"]["current"]["retained_positive_service_net_toman"]==expected_net,r
    assert r["periods"]["current"]["purchased_volume_bytes"]==unit(t,"purchased_volume_bytes")
    assert r["periods"]["current"]["exact_comparable_finite_bytes"] is None
    assert "winback_review" in r["signals"] and r["actual_usage"] is None and not r["launch_authorized"]
    assert current(d)["economics"]==econ and "page" not in d
    assert r["forecast_ltv_toman"] is None and r["churn_confirmed"] is None
    # A clean active account with two mature windows, support metadata and
    # native referral state; compare against literal independently known totals.
    active_uid=876500011;active_id=user(active_uid,400)
    operation(active_uid,active_id,80011,40,100,volume=10,days=31)
    active_pay=operation(active_uid,active_id,80012,5,200,volume=20,days=31)
    sql(f"INSERT INTO orders_list(userid,token,fileid,server_id,remark,expire_date,link,amount,status,date{oc}) VALUES({active_uid},'fixture',7,2,'fixture',{now+20*DAY},'fixture',100,1,'{now}'{ov})",db)
    sql(f"INSERT INTO chats(user_id,create_date,title,category,state,rate) VALUES({active_uid},{now},'P8_PRIVATE_FIXTURE_DO_NOT_RETURN','P8_PRIVATE_FIXTURE_DO_NOT_RETURN',0,0)",db)
    sql(f"INSERT INTO referral_awards(pay_row_id,buyer_userid,inviter_userid,amount_toman,state) VALUES({active_pay},{active_uid},{uid},10,'NEEDS_REVIEW')",db)
    sql(f"GRANT SELECT ON {db}.chats TO '{db}_reader'@'localhost'")
    def term(amount,volume):return dict(payable_toman=amount,duration_days=30,volume_state="finite",purchased_volume_bytes=volume*GIB,evidence_ref="synthetic terms",observed_at=now)
    terms=dict(ordinary=term(300,30),offer=term(180,30))
    aq=dict(customer_id=active_uid,days=30,end_exclusive=now+1,terms=terms,priority=["purchased_allowance_expansion_review"])
    r=row(decision(aq));c=r["periods"]["current"];b=r["periods"]["previous"]
    assert c["exact_comparable_finite_bytes"]==20*GIB and b["exact_comparable_finite_bytes"]==10*GIB,r
    assert c["retained_positive_service_net_toman"]==200 and b["retained_positive_service_net_toman"]==100,r
    assert r["primary_signal"]=="purchased_allowance_expansion_review" and r["rank"]==1,r
    assert r["support_ticket_evidence"]=={"waiting_staff":1} and "support_review" in r["signals"],r
    assert r["referral_reward_evidence"]=={"buyer_legacy_uid_only_NEEDS_REVIEW":1} and "referral_reward_review" in r["signals"],r
    comp=r["offer_comparison"]
    assert comp["offer"]["full_substitution_payable_minus_historical_net_toman"]==-20 and comp["offer"]["payable_to_mean_retained_subscription_event_ratio"]==0.9,comp
    assert comp["offer"]["finite_allowance_difference_bytes"]==10*GIB and comp["offer_minus_ordinary_payable_toman"]==-120,comp
    assert comp["no_offer"]["future_net_toman"] is None and comp["incremental_contribution_toman"] is None
    modeled=copy.deepcopy(aq)
    for arm,rate,contact in (("ordinary",2000,5),("offer",7000,10)):
        modeled["terms"][arm].update(observation_days=30,economics=dict(conversion_bps=rate,refund_toman=0,
            provisioning_toman=20,traffic_toman=30,payment_fees_toman=10,support_toman=20,other_toman=20,per_assigned_toman=contact))
    expected=row(decision(modeled))["offer_comparison"]
    assert expected["ordinary"]["conditional_economics"]["expected_contribution_per_assigned_toman"]==35,expected
    assert expected["offer"]["conditional_economics"]["expected_contribution_per_assigned_toman"]==46,expected
    assert expected["incremental_contribution_toman"]==11,expected
    modeled["terms"]["offer"]["observation_days"]=90
    assert row(decision(modeled))["offer_comparison"]["incremental_contribution_toman"] is None
    modeled["terms"]["offer"]["observation_days"]=30
    del modeled["terms"]["offer"]["economics"]["traffic_toman"]
    assert row(decision(modeled))["offer_comparison"]["incremental_contribution_toman"] is None
    bt=decision(aq)["decision"]["backtest"]["retrospective_windows"]
    assert bt["current"]["prior_recent"]["accounts"]==1 and bt["current"]["prior_recent"]["observed_next_subscription"]==1,bt
    # Missing optional evidence is not fabricated as zero and never prevents
    # independent health analysis. It also does not change customer eligibility.
    sql(f"REVOKE SELECT ON {db}.chats FROM '{db}_reader'@'localhost'")
    try:
        missing=decision(aq)
        assert missing["decision"]["auxiliary_evidence"]["support"]["status"]=="unavailable" and row(missing)["support_ticket_evidence"] is None
    finally:sql(f"GRANT SELECT ON {db}.chats TO '{db}_reader'@'localhost'")
    quiet_uid=876500012;quiet_id=user(quiet_uid,400)
    operation(quiet_uid,quiet_id,80013,100,100,volume=10,days=91)
    sql(f"INSERT INTO orders_list(userid,token,fileid,server_id,remark,expire_date,link,amount,status,date{oc}) VALUES({quiet_uid},'fixture',7,2,'fixture',{now+20*DAY},'fixture',100,1,'{now}'{ov})",db)
    quiet=row(decision(dict(customer_id=quiet_uid,days=30,end_exclusive=now+1)))
    assert quiet["signals"]==["no_specific_action"] and "no_offer_or_action" in quiet["alternatives"],quiet
    portfolio_q=dict(days=30,end_exclusive=now+1,signals=["purchased_allowance_expansion_review"],limit=1)
    report=decision(portfolio_q)["decision"]
    assert report["matched"]>=1 and report["page"]["returned"]==1 and report["signal_counts"]["purchased_allowance_expansion_review"]==report["matched"],report
    assert decision(dict(customer_id=999999,days=30))["decision"]["found"] is False
    assert decision(dict(days=30,signals=[]))["decision"]["matched"]==0
    assert not decision(dict(customer_id=active_uid,days=30,priority=["not_a_signal"]),ok=False,raw=True)["ok"]
    assert not decision(dict(customer_id=active_uid,days=30),key=None,ok=False,raw=True)["ok"]
    print("PASS P11 comparable windows, purchase and economic parity, ranked signals, retrospective return, offer/no-offer and optional evidence",flush=True)
    # Independent reviewer remediation: recreated internal identity, scoped
    # historical uncertainty and native referral provenance. P8/P10 remain
    # their original UID-associated and portfolio evidence owners.
    from qualify_growth_decision import qualify_decision_remediation,qualify_decision_page_parity
    qualify_decision_remediation(decision,row,get,query,detail,user,pay,operation,sql,db,now,terms)
    def collect_selection(q):
        code=r"""
        require 'src/application.php';
        require_once 'src/selection.php';
        $input=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
        $cfg=$input['config'];$i=$cfg['instances']['main'];
        $ctx=array_replace($cfg,['instance'=>'main','registration'=>$i,'source_id'=>growthSourceId($i)]);
        $r=growthSelectionRead($ctx,['kind'=>'decision_intelligence','query'=>$input['query']]);
        // The public handle crosses JSON transport before reuse.
        $handle=json_decode(growthJson($r['handle']),true,512,JSON_THROW_ON_ERROR);
        $resolved=growthSelectionResolve($ctx,$handle);
        if ($resolved['ids']!==$r['ids']||growthJson($resolved['handle'])!==growthJson($r['handle']))
            throw new RuntimeException('selection_roundtrip_mismatch');
        echo growthJson($r);
        """
        result=subprocess.run(["php","-r",code],cwd=ROOT,env=env,
            input=json.dumps(dict(config=custom,query=q)),text=True,capture_output=True,check=True,timeout=150)
        return json.loads(result.stdout)
    # A retained buyer paid every 20 days. A newer add-on is not a new
    # subscription. History can arrive out of order or twice on one day.
    test_uid=876500077
    user(test_uid,400)
    for age in [47,67,27,47]:
        pay(test_uid,age,100,days=20,volume=10)
    pay(test_uid,1,30,kind="INCREASE_VOLUME_1",volume=3)
    def retention():
        return row(decision(dict(customer_id=test_uid,days=30)))["retention"]
    risk=retention()
    assert risk["legacy_proxy"] and risk["sample_occasions"]==3 and risk["median_gap_seconds"]==20*DAY,risk
    assert risk["expected_purchase_at"]==now-7*DAY and risk["risk"]=="overdue",risk
    assert risk["plan_review"]=="compare_more_volume" and not risk["contact_authorized"]
    sql("INSERT INTO server_categories(id,title,active) VALUES(1,'Fixture',1)",db)
    sql("UPDATE server_info SET active=1 WHERE id=2",db)
    plan_query=dict(customer_id=test_uid,days=30,context=["plan_options"])
    options=decision(plan_query,raw=True)["context"]["plan_options"]
    assert options["comparison"]["candidate"]["plan_id"]==8 and not options["launch_authorized"],options
    sql("UPDATE server_categories SET active=0 WHERE id=1",db)
    assert decision(plan_query,raw=True)["context"]["plan_options"]["comparison"] is None
    sql("DELETE FROM server_categories WHERE id=1",db)
    sql("UPDATE server_info SET active=0 WHERE id=2",db)
    pay(test_uid,0,20,plan=10,server=12,kind="INCREASE_DAY_1",days=2)
    assert retention()["plan_review"]=="compare_more_volume"
    newer=pay(test_uid,0,20,plan=10,server=12,kind="INCREASE_VOLUME_1",volume=2)
    assert retention()["plan_review"]=="compare_last_plan"
    sql(f"DELETE FROM pays WHERE id={newer}",db)
    assert not decision(dict(context=["plan_options"]),raw=True,ok=False)["ok"]
    query_risk=dict(signals=["retention_overdue"],days=30)
    assert test_uid in collect_selection(query_risk)["ids"]
    sql(f"INSERT INTO orders_list(userid,token,fileid,server_id,remark,expire_date,link,amount,status,date{oc}) VALUES({test_uid},'fixture',7,2,'fixture',{now+3*DAY},'fixture',100,1,'{now}'{ov})",db)
    assert retention()["risk"]=="at_risk",retention()
    assert test_uid not in collect_selection(query_risk)["ids"]
    # Same subscription history throughout. Change only the current order
    # and its provenance, never the trial flag or current plan.
    oid=int(sql(f"SELECT id FROM orders_list WHERE userid={test_uid}",db))
    sql(f"UPDATE orders_list SET amount=0 WHERE id={oid}",db)
    assert retention()["risk"]=="review_evidence"
    sql(f"""INSERT INTO service_effects(id,source_kind,source_ref,actor_userid,ordinal,operation_id,
          effect_kind,target_server_id,target_key,endpoint_sha256,plan_id,remote_username,
          requested_expire,requested_bytes,request_sha256,state,order_id)
          VALUES(99001,'free_trial','trial:{test_uid}',{test_uid},1,LPAD('99001',32,'0'),'create',2,'fixture',
          REPEAT('b',64),7,'fixture99001',{now+DAY},100,REPEAT('c',64),'local_recorded',{oid});
          UPDATE orders_list SET provider_effect_id=99001,autoRenew='on' WHERE id={oid};
          INSERT INTO payment_delivery_intents(ordinal,effect_id,order_id,user_id,source_digest,
          sealed_payload,payload_sha256,state,part_count)
          VALUES(1,99001,{oid},{test_uid},REPEAT('e',64),'fixture',REPEAT('c',64),'acknowledged',1)""",db)
    sim=row(decision(dict(customer_id=test_uid,days=30)))
    assert sim["retention"]["risk"]=="active_trial" and sim["retention"]["plan_review"] is None,sim
    assert not set(sim["signals"]) & {"renewal_review","first_renewal_review","winback_review",
        "retention_at_risk","retention_overdue","time_addon_review","volume_addon_review"},sim
    risk_query=dict(signals=["retention_at_risk"],days=30)
    assert test_uid not in collect_selection(risk_query)["ids"]
    sql(f"""INSERT INTO orders_list(userid,token,fileid,server_id,remark,expire_date,link,amount,status,date{oc})
        VALUES({test_uid},'fixture',7,2,'paid',{now+2*DAY},'',100,1,'{now}'{ov});
        UPDATE orders_list SET expire_date={now+40*DAY} WHERE id={oid}""",db)
    assert retention()["risk"]=="at_risk" and test_uid in collect_selection(risk_query)["ids"]
    sql(f"UPDATE orders_list SET expire_date={now+DAY} WHERE id={oid}",db)
    assert retention()["risk"]=="at_risk"  # Trial auto-renew is irrelevant.
    sql(f"UPDATE orders_list SET expire_date=0 WHERE userid={test_uid} AND id<>{oid}",db)
    assert retention()["risk"]=="covered"
    sql(f"DELETE FROM orders_list WHERE userid={test_uid} AND id<>{oid}; UPDATE orders_list SET status=0 WHERE id={oid}",db)
    assert retention()["risk"]=="overdue"
    sql(f"UPDATE orders_list SET status=1,autoRenew='off' WHERE id={oid}",db)
    renewal=pay(test_uid,1,50,kind="RENEW_ACCOUNT")
    sql(f"UPDATE pays SET order_id={oid} WHERE id={renewal}",db)
    assert detail(test_uid,"orders")["page"]["rows"][0]["coverage_type"]=="legacy_paid_renewal"
    sql(f"""DELETE FROM pays WHERE id={renewal}; DELETE FROM payment_delivery_intents WHERE effect_id=99001;
        UPDATE orders_list SET provider_effect_id=NULL,amount=100 WHERE id={oid};
        DELETE FROM service_effects WHERE id=99001""",db)
    print("PASS trial-only with prior purchases, unknown free orders, mixed expiries, selection and legacy conversion",flush=True)
    sql(f"UPDATE orders_list SET expire_date={now+100*DAY} WHERE userid={test_uid}",db)
    assert retention()["risk"]=="covered",retention()
    sql(f"DELETE FROM orders_list WHERE userid={test_uid}",db)
    pay(test_uid,1,100,volume=10,days=20)
    assert retention()["plan_review"]=="compare_last_plan"
    assert retention()["risk"]=="within_tolerance"
    report=decision(dict(customer_id=test_uid,days=5,end_exclusive=now+1))["decision"]
    assert report["retention_counts"]=={"within_tolerance":1}
    before=report["backtest"]["retrospective_windows"]["current"]
    assert before["timing_within_tolerance"]["observed_next_subscription"]==1,before
    sql(f"DELETE FROM pays WHERE user_id={test_uid}",db)
    sql(f"DELETE FROM users WHERE userid={test_uid}",db)
    user(test_uid,400)
    for age in [115,235,355]:
        pay(test_uid,age,100,days=120,volume=10)
    sql(f"INSERT INTO orders_list(userid,token,fileid,server_id,remark,expire_date,link,amount,status,date{oc}) VALUES({test_uid},'fixture',7,2,'fixture',{now+5*DAY},'fixture',100,1,'{now}'{ov})",db)
    long_query=dict(customer_id=test_uid,days=90)
    prepaid=row(decision(long_query))["retention"]
    assert prepaid["risk"]=="renewal_due" and prepaid["plan_review"]=="compare_last_plan" and prepaid["net_change_toman"]==-100,prepaid
    # Moving from 30-day renewals to 120 days must not look overdue.
    sql(f"DELETE FROM pays WHERE user_id={test_uid} AND request_date<{now-120*DAY}",db)
    for age in (145,175):
        pay(test_uid,age,100,days=30,volume=10)
    switched=row(decision(long_query))["retention"]
    assert switched["risk"]=="renewal_due" and switched["expected_purchase_at"]==now+5*DAY,switched
    sql(f"UPDATE orders_list SET expire_date={now-DAY} WHERE userid={test_uid}",db)
    sql(f"UPDATE pays SET request_date=request_date-6*86400 WHERE user_id={test_uid}",db)
    assert row(decision(long_query))["retention"]["risk"]=="within_tolerance"
    sql(f"UPDATE pays SET request_date=request_date-9*86400 WHERE user_id={test_uid}",db)
    delayed=row(decision(long_query))
    assert "retention_overdue" in delayed["signals"] and "retention_long_overdue" not in delayed["signals"]
    sql(f"UPDATE pays SET request_date=request_date+15*86400 WHERE user_id={test_uid}",db)
    sql(f"UPDATE orders_list SET expire_date={now+5*DAY},autoRenew='on' WHERE userid={test_uid}",db)
    assert row(decision(long_query))["retention"]["risk"]=="check_auto_renewal"
    sql(f"UPDATE orders_list SET autoRenew='off' WHERE userid={test_uid}",db)
    sql(f"DELETE FROM pays WHERE user_id={test_uid} AND request_date<{now-120*DAY}",db)
    assert "first_renewal_review" in row(decision(long_query))["signals"]
    expired=pay(test_uid,3,75,state="expired")
    assert "repeat_abandoned_review" not in row(decision(long_query))["signals"]
    sql(f"UPDATE pays SET payid=NULL,checkout_draft_context=JSON_OBJECT('version',1) WHERE id={expired}",db)
    assert "repeat_abandoned_review" in row(decision(long_query))["signals"]
    pay(test_uid,2,60,days=30,volume=10)
    recovery=row(decision(long_query))
    assert "repeat_abandoned_review" not in recovery["signals"]
    assert recovery["retention"]["risk"]=="at_risk" and recovery["retention"]["plan_review"]=="compare_lower_cost",recovery["retention"]
    assert row(decision(dict(long_query,end_exclusive=now)))["retention"]["risk"]=="renewal_due"
    sql(f"DELETE FROM orders_list WHERE userid={test_uid}",db)
    sql(f"DELETE FROM pays WHERE user_id={test_uid}",db)
    sql(f"DELETE FROM users WHERE userid={test_uid}",db)
    print("PASS retention: selection, delayed repeat, add-on, renewal risk, coverage and recovery",flush=True)
    qualify_decision_page_parity(decision,collect_selection,now,
        [uid,active_uid,quiet_uid,876500020,876500023,876500024,876500025,876500026])
    # Correctly hashed but inconsistent promotion facts don't erase sale or
    # effective quote. Digest-invalid quote independently loses unit evidence.
    raw=sql("SELECT quote_payload FROM service_operations WHERE id=80001",db).strip()
    q=json.loads(raw);q["request"]["policy"]["campaign"]["base_volume"]=19
    def replace_quote(text):
        lit="CONVERT(X'"+text.encode().hex()+"' USING utf8mb4)"
        sql(f"UPDATE service_operations SET quote_payload={lit},quote_sha256=SHA2({lit},256) WHERE id=80001",db)
    replace_quote(json.dumps(q,separators=(",",":")))
    bad=byop(get(),80001)
    assert bad["promotion_split_evidence"]=="unverified_promotion" and bad["net_toman"]==75
    assert unit(bad,"purchased_volume_bytes")["state"]=="unknown" and unit(bad,"effective_volume_bytes")["retained_total"]==105*GIB
    replace_quote(raw);sql("UPDATE service_operations SET quote_sha256=REPEAT('0',64) WHERE id=80001",db)
    bad=byop(get(),80001)
    assert bad["promotion_split_evidence"]=="unverified_quote" and bad["net_toman"]==75
    assert unit(bad,"effective_volume_bytes")["state"]=="unknown"
    replace_quote(raw)
    # Current and previous half-open boundary, dated/undated legacy paid
    # and unknown modern ledger facts have distinct semantics.
    operation(uid,customer,90001,9,100,valid=False)
    pay(uid,9,100,state="paid")
    pay(uid,1,13,stamp=0,volume=1,days=1)
    pay(uid,1,14,stamp=now+100000,volume=1,days=1)
    pay(uid,1,15,stamp=now+1,volume=1,days=1)
    x=get(cost_query);w=current(x);t=w["total"]
    assert t["retained_positive_service_net_toman"]==expected_net+100
    assert w["uncertainty"]==dict(unknown_native_sale=1)
    assert x["coverage"]["undated_positive_events"]==1 and x["coverage"]["future_positive_events"]==1
    assert not w["retained_financial_date_coverage_complete"]
    assert w["economics"]["capacity_headroom_positive_service_events"] is None
    assert not w["economics"]["financial_coverage_complete"] and t["exact_retained_account_count"] is None
    assert any(r["date_status"]=="undated" for r in x["page"]["rows"]) and any(r["date_status"]=="future" for r in x["page"]["rows"])
    assert not invoke("purchased_volume",None,query(),ok=False,raw=True)["ok"]
    assert not get(dict(days=[30],end_exclusive=now+100000,customer_id=uid),ok=False).get("found",False)
    # No report mutation even with the fixture write-capable account.
    def dumps():
        return source_dump(),subprocess.check_output(["mariadb-dump","--no-defaults","--protocol=SOCKET","--socket="+str(work/"mysql.sock"),"-uroot","--single-transaction","--skip-dump-date","--skip-comments","--order-by-primary",custom["analytics"]["database"]],env=env,timeout=45)
    snapshot=dumps()
    x=get(cost_query,config=writer)
    dx=decision(dq,config=writer)
    unknown=row(dx)
    assert unknown["retained_history_review"] and unknown["periods"]["current"]["financial_coverage_complete"] is False
    assert unknown["primary_signal"]=="evidence_review"
    ranked_query=dict(days=30,end_exclusive=now+1,limit=3,offset=2)
    ranked=decision(ranked_query,config=writer)["decision"]
    assert ranked["page"]["returned"]==3
    assert dumps()==snapshot
    if api:
        app=work/"purchased-api-app";app.mkdir()
        shutil.copy2(ROOT/"api.php",app/"api.php");shutil.copytree(ROOT/"src",app/"src")
        (app/"scripts").mkdir();(app/"config").mkdir(mode=0o700)
        for name in ("generate_lifecycle_review_sql.php","native_query_bundle.php","customer_queries.php","read_purchased_volume.php"):
            shutil.copy2(ROOT/"scripts"/name,app/"scripts"/name)
        active=copy.deepcopy(writer);configure_principal(active)
        (app/"config"/"config.json").write_text(json.dumps(active));(app/"config"/"config.json").chmod(0o600)
        with fpm(work,env,app,[str(native)]) as request:
            h=request("purchased_volume","main",extra_query={"query":json.dumps(cost_query)})
            assert h["ok"] and h["instances"]["main"]["periods"]==x["periods"] and h["instances"]["main"]["page"]==x["page"]
            assert "P8_PRIVATE_FIXTURE" not in json.dumps(h)
            dh=request("decision_intelligence","main",extra_query={"query":json.dumps(dq)})
            assert dh["ok"] and dh["instances"]["main"]["decision"]==dx["decision"],dh
            ranked_http=request("decision_intelligence","main",extra_query={"query":json.dumps(ranked_query)})
            assert ranked_http["ok"] and ranked_http["instances"]["main"]["decision"]==ranked,ranked_http
            assert request("decision_intelligence","main",auth=None,status=401)["ok"] is False
            assert request("decision_intelligence","main",method="POST",status=405)["ok"] is False
            assert request("decision_intelligence","main",extra_query={"query":json.dumps({"priority":["invalid"]})},status=400)["ok"] is False
            assert request("purchased_volume","main",auth=None,status=401)["ok"] is False
            assert request("purchased_volume","main",method="POST",status=405)["ok"] is False
            assert request("purchased_volume",extra_query={"query":json.dumps(query())},status=400)["error"]["code"]=="purchase_instance_required"
            assert request("purchased_volume","main",extra_query={"query[]":"{}"},status=400)["ok"] is False
        with fpm(work,env,app,[str(native)],disabled="proc_open") as request:
            assert request("purchased_volume","main",status=503)["error"]["code"]=="native_generator_process_unavailable"
        assert dumps()==snapshot
    sql(f"REVOKE SELECT ON {db}.wallet_entries FROM '{db}_reader'@'localhost'")
    try:
        partial=invoke("purchased_volume",None,query(None),ok=False,raw=True)
        assert partial["instances"]["main"]["error"]["code"]=="database_error"
        assert current(partial["instances"]["peer"])["total"]["positive_events"]==0
        partial=decision(dict(days=30),key=None,ok=False,raw=True)
        assert partial["instances"]["main"]["error"]["code"]=="database_error"
        assert partial["instances"]["peer"]["decision"]["population"]["current_accounts"]==1
    finally:sql(f"GRANT SELECT ON {db}.wallet_entries TO '{db}_reader'@'localhost'")
    if scale:
        # Reuse the existing P8 scale records, not another fixture DB.
        sql("UPDATE pays SET volume=1,day=31 WHERE hash_id LIKE 'p8-scale-%'",empty)
        start=time.monotonic();large=get(dict(days=[180],end_exclusive=now+1),key="empty")
        g=current(large)["total"]
        assert g["positive_events"]==20000 and g["distinct_known_accounts"]==20000
        assert unit(g,"purchased_volume_bytes")["finite_total"]==20000*GIB
        assert unit(g,"purchased_volume_bytes")["exact_finite_total"]==20000*GIB
        started=time.monotonic()
        health=decision(dict(days=180,end_exclusive=now+1,limit=25),key="empty")["decision"]
        ranked_seconds=time.monotonic()-started
        started=time.monotonic()
        summary=decision(dict(days=180,end_exclusive=now+1,view="summary"),key="empty")["decision"]
        summary_seconds=time.monotonic()-started
        assert summary["page"] is None
        for field in ("population","signal_counts","retention_counts","matched","backtest"):
            assert health[field]==summary[field],field
        assert len(json.dumps(summary))<len(json.dumps(health))
        print(f"PASS summary parity: ranked {len(json.dumps(health))} bytes/{ranked_seconds:.3f}s; summary {len(json.dumps(summary))} bytes/{summary_seconds:.3f}s",flush=True)
        assert health["population"]["current_accounts"]==40000 and health["population"]["current_observed_paying_accounts"]==20000,health
        assert health["page"]["returned"]==25 and health["page"]["next_offset"]==25
        print("PASS P11 scale: 40,000 current accounts, 20,000 retained sales and ranked page",flush=True)
        print(f"PASS P10 scale: 40,000 accounts / 20,000 retained sales, exact units and distinct count in {time.monotonic()-start:.3f}s",flush=True)
    print("PASS P10 native original/effective/stacked/cross-addon/fractional/unlimited, retained quantity/refunds, legacy and missing evidence, exact windows/economics, CLI/FPM/read-only and partial source",flush=True)
    from qualify_growth_analytics import qualify_analytics
    qualify_analytics(invoke,detail,user,pay,operation,sql,writer,custom,dumps,now,db,peer,empty,work,env,native,
                      app=app if api else None,active=active if api else None,scale=scale)
