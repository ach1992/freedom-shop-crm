"""P6 exact retained-history, friction and coverage oracles on disposable native MariaDB."""
import copy
from datetime import datetime, timezone
import json
from pathlib import Path
import shutil
import subprocess
import time
from native_fixture import optional_insert_fields

def qualify_intelligence(cfg, call, sql, cli, env, native, source_tables, *, api=False):
    db="journey_fixture"
    empty="journey_empty"
    for name in (db,empty):
        sql("CREATE DATABASE "+name+" CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")
        subprocess.run(cli+[name],input=(native/"database/current-schema.sql").read_bytes(),
                       env=env,check=True,capture_output=True,timeout=40)
        sql(f"CREATE USER '{name}_reader'@'localhost' IDENTIFIED BY 'fixture-only'")
        for table in source_tables:
            sql(f"GRANT SELECT ON {name}.{table} TO '{name}_reader'@'localhost'")
    now=int(time.time())
    uc,uv=optional_insert_fields(lambda q:sql(q,db),"users",refcode="'0'")
    # Use exact day offsets relative to the fixture cutoff.
    ids=[812300000+i for i in range(1,13)]
    def user(i,age,extra=""):
        uid=ids[i-1]
        reg=str(now-age*86400) if age is not None else "unknown"
        sql(f"INSERT INTO users(userid,name,username,date{uc}) VALUES({uid},'PRIVATE_FIXTURE_CUSTOMER','synthetic','{reg}'{uv})",db)
        if extra:sql(f"UPDATE users SET {extra} WHERE userid={uid}",db)
        return uid
    for i,age in enumerate([500,120,120,120,120,None,120,120,2,120,120,120],1):
        user(i,age,"is_agent=1" if i==8 else ("step='Bot_Blocked'" if i==2 else ""))
    def pay(i,age,amount=100,kind="BUY_SUB",state="approved",suffix="",literal=None):
        uid=ids[i-1]
        stamp=now-age*86400 if literal is None else literal
        sql(f"INSERT INTO pays(hash_id,user_id,type,plan_id,server_id,price,request_date,state) VALUES('p6-{i}-{age}-{kind}{suffix}',{uid},'{kind}',7,2,{amount},{stamp},'{state}')",db)
    # 1: first positive BUY at +2d, repeat at +10d, add-on at +15d;
    # at exactly +30d from BUY: excluded in 30d value; included in 90d.
    pay(1,498,100);pay(1,490,200,"RENEW_ACCOUNT");pay(1,485,30,"INCREASE_VOLUME_1");pay(1,468,50,"RENEW_ACCOUNT")
    # Exact +90, +123, +180 and +365 boundaries from the first BUY.
    pay(1,408,60,"RENEW_ACCOUNT");pay(1,375,70,"INCREASE_DAY_1");pay(1,318,80,"RENEW_ACCOUNT");pay(1,133,90,"BUY_SUB")
    # 2: BUY at +8d (not 7d); excluded from neither mature history nor
    # customer population merely because current marketing is suppressed.
    pay(2,112,120)
    # 3: retained request but not a confirmed sale.
    pay(3,115,100,state="expired")
    # 4: prior renewal before first observed BUY; incomplete chronology.
    pay(4,115,90,"RENEW_ACCOUNT");pay(4,110,100)
    # 5: historical paid is a completed service sale, not an ambiguity.
    pay(5,115,100,state="paid")
    # 6 unknown registration, 7 invalid event date, 8 staff/agent.
    pay(6,20,100);pay(7,100,200,literal=0);pay(8,100,100)
    # A future BUY cannot become a valid first buy or enter follow-up value.
    # This owner already requires history review for the invalid zero date.
    pay(7,-10,75,suffix="future")
    # 9 recent signup and a buy; never in mature 7/30/90 denominator.
    pay(9,1,100)
    # 10 pre-registration known sale; 11 valid buyer, second event at
    # same timestamp does not prove a strictly later repeat.
    pay(10,125,80);pay(11,115,100);pay(11,115,40,"RENEW_ACCOUNT")
    # 12 native ledger-invalid completion, separately marked unknown.
    rowid=int(sql(f"SELECT id FROM users WHERE userid={ids[11]}",db))
    quote="""'{"request":{"kind":"BUY","plan_id":7,"price":100,"quantity":1,"server_id":2,"order_id":0}}'"""
    op=9211;payid=9212;debit=9213
    sql(f"INSERT INTO wallet_entries(id,source_kind,source_ref,leg,user_row_id,userid,delta_toman,balance_before,balance_after,actor_userid,created_at) VALUES({debit},'service_debit','{op}',0,{rowid},{ids[11]},-99,1000,901,0,NOW(6))",db)
    sql(f"INSERT INTO service_operations(id,command_kind,command_ref,user_row_id,userid,kind,quote_payload,quote_sha256,price_toman,stage,debit_entry_id,created_at,updated_at) VALUES({op},'checkout','{payid}',{rowid},{ids[11]},'BUY',{quote},SHA2({quote},256),100,'completed',{debit},FROM_UNIXTIME({now-110*86400}),NOW(6))",db)
    sql(f"INSERT INTO pays(id,hash_id,user_id,type,plan_id,server_id,price,request_date,state,checkout_operation_id) VALUES({payid},'p6-native-unknown',{ids[11]},'BUY_SUB',7,2,100,{now-110*86400},'paid_with_wallet',{op})",db)
    # Actual retained admission for 3, still awaiting funds, and linked
    # provider attempts at known stages (not a nested success funnel).
    rowid3=int(sql(f"SELECT id FROM users WHERE userid={ids[2]}",db))
    request_id=int(sql("SELECT id FROM pays WHERE hash_id='p6-3-115-BUY_SUB'",db))
    sql(f"INSERT INTO service_operations(id,command_kind,command_ref,user_row_id,userid,kind,quote_payload,quote_sha256,price_toman,stage,failure_code,created_at,updated_at) VALUES(9311,'checkout','{request_id}',{rowid3},{ids[2]},'BUY',{quote},SHA2({quote},256),100,'awaiting_funds','PRIVATE_DIAGNOSTIC_TEXT',FROM_UNIXTIME({now-115*86400}),NOW(6))",db)
    sql(f"UPDATE pays SET checkout_operation_id=9311 WHERE id={request_id}",db)
    # Monthly route regression: two marked legacy auto renewals for one
    # owner, one ordinary renewal, a partially refunded native automatic
    # renewal for another owner, a fully refunded one, and an add-on.
    # Use one known timestamp; staff/unknown registration owners keep the
    # original eligible cohort oracles unchanged. The third automatic
    # renewal belongs to the mature buyer at +8d from first BUY, exercising
    # combined legacy/native value in the same partition and horizon.
    for age,amount,kind,suffix,marker in (
        (1,200,"RENEW_ACCOUNT","legacy-auto-a","autoRenew_with_wallet"),
        (1,150,"RENEW_ACCOUNT","legacy-auto-b","automatic_renewal"),
        (1,300,"RENEW_ACCOUNT","ordinary","ordinary"),
        (1,70,"INCREASE_DAY_1","time-addon","ordinary"),
    ):
        pay(8,age,amount,kind,suffix=suffix)
        sql(f"UPDATE pays SET description='{marker}' WHERE hash_id='p6-8-{age}-{kind}{suffix}'",db)
    renew_quote="""'{"request":{"kind":"RENEW","plan_id":7,"price":400,"quantity":1,"server_id":2,"order_id":1}}'"""
    for op,i,refund,age in ((9321,6,100,1),(9322,8,400,1),(9323,1,100,490)):
        uid=ids[i-1]
        owner=int(sql(f"SELECT id FROM users WHERE userid={uid}",db))
        debit,credit=op+100,op+200
        sql("INSERT INTO wallet_entries(id,source_kind,source_ref,leg,user_row_id,userid,delta_toman,balance_before,balance_after,actor_userid,created_at)"
            f" VALUES({debit},'service_debit','{op}',0,{owner},{uid},-400,1000,600,0,NOW(6)),"
            f"({credit},'service_refund','{op}',0,{owner},{uid},{refund},600,{600+refund},9001,NOW(6))",db)
        sql("INSERT INTO service_operations(id,command_kind,command_ref,user_row_id,userid,kind,quote_payload,quote_sha256,price_toman,stage,debit_entry_id,refund_entry_id,created_at,updated_at,resolution_kind,resolved_by,resolved_at)"
            f" VALUES({op},'automatic_renewal','fixture-auto-{op}',{owner},{uid},'RENEW',{renew_quote},SHA2({renew_quote},256),400,'completed',{debit},{credit},FROM_UNIXTIME({now-age*86400}),NOW(6),'refunded',9001,NOW(6))",db)
    # Service-stage native CHECK uses a PAD SPACE collation. Exercise the
    # accepted noncanonical trailing-space variants, not a relaxed schema.
    owner8=int(sql(f"SELECT id FROM users WHERE userid={ids[7]}",db))
    addon_quote="""'{"request":{"kind":"ADD_TIME","plan_id":7,"price":0,"quantity":1,"server_id":2,"order_id":1}}'"""
    for op,stage in ((9331,"awaiting_funds "),(9332,"cancelled ")):
        sql("INSERT INTO service_operations(id,command_kind,command_ref,user_row_id,userid,kind,quote_payload,quote_sha256,price_toman,stage,created_at,updated_at)"
            f" VALUES({op},'checkout','fixture-stage-{op}',{owner8},{ids[7]},'ADD_TIME',{addon_quote},SHA2({addon_quote},256),0,'{stage}',FROM_UNIXTIME({now-86400}),NOW(6))",db)
    assert sql("SELECT HEX(stage) FROM service_operations WHERE id IN (9331,9332) ORDER BY id",db).split()==["awaiting_funds ".encode().hex().upper(),"cancelled ".encode().hex().upper()]
    # Distinct attempts associated with different original pay rows, same
    # raw unrecognized provider and stage map to one aggregate bucket.
    cases=((1,"bank_transfer","review",5,9311),(2,"PRIVATE_PROVIDER_ONE","x_unknown",1,None),
           (3,"PRIVATE_PROVIDER_TWO","y_unknown",1,None),(4,"bank_transfer","done",1,None),
           (5,"bank_transfer","pending",1,None),(6,"bank_transfer","DONE",1,9311),
           (7,"bank_transfer","pending ",1,None),(8,"bank_transfer","done ",1,None),
           (9,"bank_transfer","PRIVATE_UNKNOWN_STAGE",1,None))
    for n,provider,stage,age,linked in cases:
        uid=ids[2]
        sql(f"INSERT INTO pays(id,hash_id,user_id,type,price,request_date,state) VALUES({9400+n},'p6-attempt-{n}',{uid},'INCREASE_WALLET',100,{now-age*86400},'pending')",db)
        link=str(linked) if linked is not None else "NULL"
        pc,pv=optional_insert_fields(lambda q:sql(q,db),"payment_attempts",order_hash=f"'p6-attempt-{n}'")
        sql(f"INSERT INTO payment_attempts(pay_row_id,provider,quote_amount,quote_currency,stage,created_at,service_operation_id{pc}) VALUES({9400+n},'{provider}',100,'IRT','{stage}',FROM_UNIXTIME({now-age*86400}),{link}{pv})",db)
    # Reference presence is distinct from a canonical successful stage.
    # One known done and one unknown padded-stage attempt carry real
    # fixture ledger references, with the native FK/check constraints intact.
    for n in (4,8):
        credit=9500+n
        sql("INSERT INTO wallet_entries(id,source_kind,source_ref,leg,user_row_id,userid,delta_toman,balance_before,balance_after,actor_userid,created_at)"
            f" VALUES({credit},'payment_credit','{9400+n}',0,{rowid3},{ids[2]},100,0,100,0,NOW(6))",db)
        sql(f"UPDATE payment_attempts SET wallet_credit_entry_id={credit},wallet_invoice_sha256=REPEAT('a',64),wallet_credit_basis='fixture' WHERE pay_row_id={9400+n}",db)
    assert sql("SELECT HEX(stage) FROM payment_attempts WHERE pay_row_id IN (9406,9407,9408) ORDER BY pay_row_id",db).split()==["DONE".encode().hex().upper(),"pending ".encode().hex().upper(),"done ".encode().hex().upper()]
    custom=copy.deepcopy(cfg)
    custom["instances"]={}
    for key,name in (("journey",db),("empty",empty)):
        i=copy.deepcopy(cfg["instances"]["alpha"])
        i.update(name=key)
        i["source"].update(database=name,user=name+"_reader")
        custom["instances"][key]=i
    def dump():
        return subprocess.run(["mariadb-dump","--no-defaults","--protocol=SOCKET",
            "--socket="+str(cli[3].split("=",1)[1]),"-uroot","--single-transaction",
            "--skip-dump-date","--skip-comments","--order-by-primary","--databases",db,empty,cfg["analytics"]["database"]],
            env=env,check=True,capture_output=True,timeout=45).stdout
    before=dump()
    res=call("intelligence",custom=custom,raw=True)
    assert res["ok"] and set(res["instances"])=={"journey","empty"}
    d=res["instances"]["journey"]["intelligence"]
    q=d["data_quality"]
    assert q==dict(inventory_accounts=12,staff_or_agent_accounts=1,customer_accounts=11,
        unknown_registration_accounts=1,registered_accounts=10,history_review_accounts=4,eligible_history_accounts=6,
        invalid_sale_date_accounts=1,unknown_native_sale_accounts=1,
        pre_registration_service_accounts=1,prior_service_without_first_buy_accounts=1,
        eligible_observed_first_buy_accounts=5),q
    def sumwindows(rows,days,keys):
        ws=[w for r in rows for w in r["windows"] if w["days"]==days]
        return {k:sum(w[k] for w in ws) for k in keys}
    signup=d["registration_cohorts"]
    fields=["mature_registered","mature_history_review","mature_eligible","observed_buy_request","observed_checkout_admission","observed_positive_buy"]
    assert sumwindows(signup,7,fields)==dict(zip(fields,[9,4,5,4,1,3])),signup
    assert sumwindows(signup,30,fields)==dict(zip(fields,[9,4,5,5,1,4])),signup
    assert sumwindows(signup,90,fields)==dict(zip(fields,[9,4,5,5,1,4])),signup
    repeat=d["first_buy_cohorts"];fields2=["mature_buyers","observed_repeat_subscription","retained_positive_service_net_toman"]
    assert sumwindows(repeat,30,fields2)==dict(zip(fields2,[4,1,990])),repeat
    assert sumwindows(repeat,90,fields2)==dict(zip(fields2,[4,1,1040])),repeat
    recent=[r for r in signup if any(w["mature_eligible"]==0 for w in r["windows"])]
    assert recent and all(w["observed_positive_buy_rate"] is None for r in recent for w in r["windows"] if not w["mature_eligible"])
    sales=d["monthly_sales"]
    # Explicit independent event oracle (including the original fixture).
    # Do not rederive classification from the SQL under test.
    known=[
        (1,498,"buy",100),(1,490,"renew",200),(1,485,"volume",30),(1,468,"renew",50),
        (1,408,"renew",60),(1,375,"time",70),(1,318,"renew",80),(1,133,"buy",90),
        (2,112,"buy",120),(4,115,"renew",90),(4,110,"buy",100),(5,115,"buy",100),(6,20,"buy",100),
        (7,None,"buy",200),(7,-10,"buy",75),(8,100,"buy",100),(9,1,"buy",100),(10,125,"buy",80),
        (11,115,"buy",100),(11,115,"renew",40),(8,1,"auto",200),(8,1,"auto",150),
        (8,1,"renew",300),(6,1,"auto",300),(8,1,"time",70),(1,490,"auto",300)]
    expected={}
    for i,age,route,amount in known:
        period="unknown_date" if age is None else "future_date" if age<0 else datetime.fromtimestamp(now-age*86400,timezone.utc).strftime("%Y-%m")
        row=expected.setdefault((period,route),[0,set(),0])
        row[0]+=1;row[1].add(i);row[2]+=amount
    assert {(x["period"],x["route"]):(x["operations"],x["distinct_owner_ids"],x["retained_positive_net"]) for x in sales}=={
        k:(n,len(owners),amount) for k,(n,owners,amount) in expected.items()},sales
    assert sum(x["operations"] for x in sales)==26 and sum(x["retained_positive_net"] for x in sales)==3205,sales
    month=datetime.fromtimestamp(now-86400,timezone.utc).strftime("%Y-%m")
    assert expected[(month,"auto")]==[3,{6,8},650]
    stages=d["service_operation_stages"]
    assert sum(x["operations"] for x in stages)==7,stages
    pending=next(x for x in stages if x["stage"]=="awaiting_funds")
    assert pending["failure_code_present"]==1 and pending["age_band"]=="31+" and pending["debit_reference_rows"]==0
    auto={x["age_band"]:x for x in stages if x["origin"]=="automatic_renewal"}
    assert set(auto)=={"0-2","31+"},auto
    for age,n in (("0-2",2),("31+",1)):
        row=auto[age]
        assert row["stage"]=="completed" and row["operations"]==row["current_owner_matches"]==row["debit_reference_rows"]==row["refund_reference_rows"]==n,row
    unknown=next(x for x in stages if x["stage"]=="other")
    assert unknown["origin"]=="checkout" and unknown["kind"]=="ADD_TIME" and unknown["age_band"]=="0-2"
    assert unknown["operations"]==unknown["current_owner_matches"]==2 and unknown["debit_reference_rows"]==unknown["refund_reference_rows"]==unknown["failure_code_present"]==0
    attempts=d["payment_attempt_stages"]
    assert {(x["provider"],x["stage"],x["purpose"],x["age_band"]):(x["attempts"],x["wallet_credit_reference_rows"],x["service_operation_reference_rows"]) for x in attempts}=={
        ("bank_transfer","review","wallet_topup","3-7"):(1,0,1),
        ("bank_transfer","done","wallet_topup","0-2"):(1,1,0),
        ("bank_transfer","pending","wallet_topup","0-2"):(1,0,0),
        ("bank_transfer","other","wallet_topup","0-2"):(4,1,1),
        ("other","other","wallet_topup","0-2"):(2,0,0)},attempts
    assert all("PRIVATE_" not in json.dumps(d) and str(uid) not in json.dumps(d) for uid in ids)
    horizons=[1,90,123,180,365,366,106751991167300]
    requested="365,180,123,90,366,365,1,106751991167300"
    custom_res=call("intelligence",custom=custom,raw=True,options=["--days="+requested])
    assert custom_res["cohort_days"]==horizons,custom_res["cohort_days"]
    extended=custom_res["instances"]["journey"]["intelligence"]
    for key in ("data_quality","monthly_sales","service_operation_stages","payment_attempt_stages"):
        assert extended[key]==d[key],key
    assert all([w["days"] for w in r["windows"]]==horizons for name in ("registration_cohorts","first_buy_cohorts") for r in extended[name])
    for day,expected in ((123,[1,1,740]),(180,[1,1,810]),(365,[1,1,890]),(366,[1,1,980]),(106751991167300,[0,0,0])):
        assert sumwindows(extended["first_buy_cohorts"],day,fields2)==dict(zip(fields2,expected)),(day,extended["first_buy_cohorts"])
    assert sumwindows(extended["registration_cohorts"],365,fields)==dict(zip(fields,[1,0,1,1,0,1]))
    assert sumwindows(extended["first_buy_cohorts"],90,fields2)==sumwindows(repeat,90,fields2)
    for value in ("","0","-1","90,,180","1e2","106751991167301","9223372036854775808"):
        result=call("intelligence",custom=custom,raw=True,ok=False,options=["--days="+value])
        assert result["error"]["code"]=="cohort_invalid_days",(value,result)
    z=res["instances"]["empty"]["intelligence"]
    assert z["data_quality"]["inventory_accounts"]==0 and all(not z[k] for k in ("registration_cohorts","first_buy_cohorts","monthly_sales","payment_attempt_stages","service_operation_stages"))
    bad=copy.deepcopy(custom);bad["instances"]["empty"]["source"]["password"]="wrong"
    partial=call("intelligence",custom=bad,ok=False)
    assert partial["journey"]["intelligence"]==d and "error" in partial["empty"] and "intelligence" not in partial["empty"]
    if api:
        from qualify_growth_api import configure_principal, fpm, ROOT, TOKEN
        work=Path(cfg["analytics"]["socket"]).parent
        app=work/"intelligence-api"
        app.mkdir()
        shutil.copy2(ROOT/"api.php",app/"api.php")
        shutil.copytree(ROOT/"src",app/"src")
        (app/"scripts").mkdir()
        for name in ("generate_lifecycle_review_sql.php","native_query_bundle.php","intelligence_queries.php"):
            shutil.copy2(ROOT/"scripts"/name,app/"scripts"/name)
        (app/"config").mkdir(mode=0o700)
        config=app/"config/config.json"
        active=copy.deepcopy(custom)
        configure_principal(active)
        config.write_text(json.dumps(active));config.chmod(0o600)
        with fpm(work,env,app,[str(native)]) as request:
            h=request("intelligence")
            assert h["ok"] and {k:v["intelligence"] for k,v in h["instances"].items()}=={"journey":d,"empty":z}
            assert request("intelligence","journey")["instances"]["journey"]["intelligence"]==d
            h=request("intelligence","journey",extra_query={"days":requested})
            assert h["cohort_days"]==horizons and h["instances"]["journey"]["intelligence"]==extended
            for value in ("","0","-1","90,,180","1e2","106751991167301"):
                assert request("intelligence",extra_query={"days":value},status=400)["error"]["code"]=="cohort_invalid_days"
            assert request("intelligence",extra_query={"days[]":"90"},status=400)["error"]["code"]=="cohort_invalid_days"
            assert request("intelligence","empty",extra_query={"days":"180,365"})["instances"]["empty"]["intelligence"]==z
            assert request("intelligence",method="POST",status=405)["ok"] is False
            assert request("intelligence",auth=None,status=401)["ok"] is False
            active["instances"]["empty"]["source"]["password"]="wrong"
            config.write_text(json.dumps(active))
            h=request("intelligence")
            assert not h["ok"] and h["instances"]["journey"]["intelligence"]==d and "error" in h["instances"]["empty"]
        shutil.rmtree(app)
        print("PASS P6 exact stage/route fixture authenticated FPM and CLI parity, partial source, method/auth")
    assert dump()==before
    print("PASS P6 exact canonical/case/padded/unknown payment and padded service stages, reference counts; legacy/native automatic renewals, refund exclusion, per-month route distinct owners and count/net conservation")
    print("PASS P7 flexible horizon defaults, exact 123/180/365/366-day net and boundary, maximum safe integer horizon, CLI/FPM parity, invalid input")
    print("PASS P6 native cohort maturity, first-buy/repeat/net/unknown chronology, monthly sales, distinct stage grains, privacy, empty/partial and unchanged source+CRM")
