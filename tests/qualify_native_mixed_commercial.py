"""Mixed-version N2 consumer qualification on two actual isolated Native schemas.

Usage: python3 tests/qualify_native_mixed_commercial.py /path/to/older /path/to/newer
Both source checkouts must be clean. Only disposable archive installations,
private MariaDB sockets and synthetic data are used.
"""
import io
import json
from pathlib import Path
import shutil
import subprocess
import sys
import time
import zipfile

from native_fixture import optional_insert_fields
from qualify_growth_api import configure_principal, fpm, TOKEN

ROOT=Path(__file__).resolve().parents[1]
UID=876540001
PRIVATE="MIXED_N2_PRIVATE_FIXTURE"


def qualify(older,newer):
    roots={"older":Path(older).resolve(),"newer":Path(newer).resolve()}
    assert roots["older"]!=roots["newer"]
    for root in roots.values():
        assert not subprocess.check_output(["git","-C",str(root),"status","--porcelain"],text=True)
        print("MIXED_NATIVE_SOURCE",root,subprocess.check_output(
            ["git","-C",str(root),"rev-parse","HEAD","HEAD^{tree}"],text=True).strip().replace("\n"," "),flush=True)
    sys.path.insert(0,str(roots["newer"]/"tools"))
    from database_fixture import owned_database, sql_command
    with owned_database(databases=()) as (work,env):
        socket=str(work/"mysql.sock")
        mysql=["mariadb","--no-defaults","--protocol=SOCKET","--socket="+socket,"-uroot"]
        def sql(query,db=None): return sql_command(work,env,query,db)
        def connection(db,user):
            return dict(host="localhost",database=db,user=user,password="fixture-only",socket=socket)
        def database(name,schema):
            sql(f"CREATE DATABASE {name} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")
            subprocess.run(mysql+[name],input=schema.read_bytes(),env=env,check=True,capture_output=True,timeout=45)
        def install(key,root,db,user):
            installed=work/key;installed.mkdir()
            archive=subprocess.check_output(["git","-C",str(root),"archive","--format=zip","HEAD"],env=env,timeout=60)
            with zipfile.ZipFile(io.BytesIO(archive)) as z:
                assert all(not Path(n).is_absolute() and ".." not in Path(n).parts for n in z.namelist())
                z.extractall(installed)
            (installed/"baseInfo.php").write_text(f"<?php $dbName='{db}';$dbUserName='{user}';$dbPassword='fixture-only';$admin=9001;")
            return installed
        database("mixed_crm",ROOT/"database/schema.sql")
        sql("CREATE USER 'mixed_crm'@'localhost' IDENTIFIED BY 'fixture-only'; GRANT SELECT,INSERT,UPDATE,DELETE ON mixed_crm.* TO 'mixed_crm'@'localhost'")
        cfg=dict(analytics=connection("mixed_crm","mixed_crm"),instances={})
        now=int(time.time())-3600
        since=(now-3600)*1000000+123456
        for key,root in roots.items():
            db="mixed_"+key;user=db+"_reader"
            database(db,root/"database/current-schema.sql")
            # Deliberately different internal row identities, same numeric customer ID.
            owner=17 if key=="older" else 71
            support=key=="newer"
            sql(f"CREATE USER '{user}'@'localhost' IDENTIFIED BY 'fixture-only'; GRANT SELECT ON {db}.* TO '{user}'@'localhost'")
            def fixture(q): return sql(q,db)
            uc,uv=optional_insert_fields(fixture,"users",refcode="'0'")
            oc,ov=optional_insert_fields(fixture,"orders_list",transid="'fixture'",
                auto_renew_since_us=str(since),auto_renew_start_known="1")
            fixture(f"INSERT INTO users(id,userid,name,username,wallet,date,first_start{uc}) VALUES({owner},{UID},'{PRIVATE}','{PRIVATE}',50000,'{now-100000}','sent'{uv})")
            states=dict(sellState="on",walletState="on",remark="digits",agencyState="on",agencyPlanDiscount="off",
                plandelkhahState="on",gbPrice=11,dayPrice=21,individualExistence="on",renewAccountState="on",
                increaseTimeState="on",increaseVolumeState="on",renewAutoState="on",cartToCartState="on")
            fixture(f"""INSERT INTO setting(type,value) VALUES ('BOT_STATES','{json.dumps(states)}');
                INSERT INTO server_info(id,title,ucount,remark,flag,active,state) VALUES (2,'Fixture server','100','fixture','',1,1);
                INSERT INTO server_categories(id,title,active) VALUES (1,'Fixture category',1);
                INSERT INTO server_config(id,panel_url,type,username,password,provider_connection_id,provider_instance_key,provider_version,provider_enabled)
                    VALUES (2,'https://fixture.invalid','pasarguard','fixture','fixture-key',2,REPEAT('a',32),'5.5.1',1);
                INSERT INTO server_plans(id,catid,server_id,title,duration_seconds,volume_bytes,price,descr,active,date,provider_group_ids)
                    VALUES (7,1,2,'fixture',2592000,2147483648,100,'fixture',1,'1700000000','[1]');
                INSERT INTO orders_list(id,userid,token,fileid,server_id,remark,expire_date,link,amount,status,date,autoRenew{oc})
                    VALUES(41,{UID},'{PRIVATE}',7,2,'{PRIVATE}',{now+86400},'[]',100,1,'{now}','on'{ov});
                INSERT INTO pays(id,hash_id,user_id,type,price,request_date,state,payid) VALUES(51,'fixture-invoice',{UID},'INCREASE_WALLET',100,{now},'pending','fixture-reference');""")
            pc,pv=optional_insert_fields(fixture,"payment_attempts",order_hash="'fixture-invoice'")
            fixture(f"""INSERT INTO payment_attempts(id,pay_row_id,provider,provider_reference,quote_amount,quote_currency,checkout_url,stage,created_at{pc})
                VALUES(61,51,'nextpay','fixture-reference',100,'toman','https://fixture.invalid/receipt','pending',FROM_UNIXTIME({now}){pv})""")
            if support:
                # A genuine Native-pinned receipt and matching credit only in
                # the newer installation, with the same public invoice ID.
                fixture(f"UPDATE pays SET local_transition_known=1,local_expired_at_us={(now-60)*1000000+123456} WHERE id=51")
                fixture(f"UPDATE payment_attempts SET wallet_invoice_sha256='',issued_at_us={(now-120)*1000000+123456},local_verified_at_us={now*1000000+123456},invoice_expires_at={now-60} WHERE id=61")
                pin=subprocess.run(["php","-r","require 'src/Finance/PaymentCredit.php';$db=new mysqli('localhost',$argv[2],'fixture-only',$argv[3],0,$argv[1]);$p=achbotProviderRow($db,'SELECT * FROM pays WHERE id=51','',[]);$a=achbotProviderRow($db,'SELECT * FROM payment_attempts WHERE id=61','',[]);echo achbotCreditInvoiceFingerprint($p,$a);",
                    socket,user,db],cwd=root,env=env,check=True,text=True,capture_output=True,timeout=20).stdout
                assert len(pin)==64 and all(c in "0123456789abcdef" for c in pin),pin
                fixture(f"""INSERT INTO wallet_entries(id,source_kind,source_ref,leg,user_row_id,userid,delta_toman,balance_before,balance_after,actor_userid,created_at)
                    VALUES(82,'payment_credit','51',0,{owner},{UID},100,1000,1100,9001,FROM_UNIXTIME({now+1}));
                    UPDATE payment_attempts SET stage='done',wallet_invoice_sha256='{pin}',wallet_credit_entry_id=82,wallet_credit_basis='manual',wallet_funding_result='wallet_only' WHERE id=61;
                    UPDATE pays SET state='paid' WHERE id=51;""")
            # A fully funded Native original (not an inferred invoice success).
            req=dict(kind="RENEW",variant="managed",plan_id=7,price=100,quantity=1,server_id=2,
                order_id=41,days=30,volume=2,remark=PRIVATE)
            target=dict(provider="pasarguard",physical="pg:"+PRIVATE,panel_id=2,account=dict(remark=PRIVATE,uuid=PRIVATE))
            subject=dict(version=1,userid=UID,order_id=41,observed_at_us=now*1000000-123456,admitted_at_us=now*1000000,
                observation=dict(verified=True,status="limited",expire=None,quota=1000,used=1000,remaining=0),
                consent=dict(status=1,autoRenew="on",auto_renew_since_us=since,auto_renew_start_known=1)) if support else None
            quote=subprocess.run(["php","-r","require 'src/Services/Funding.php';$v=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);if ($v['subject']!==null) {require_once 'src/Services/SubjectFacts.php';$v['request']['policy']['subject_evidence']=$v['subject']+['target_sha256'=>achbotServiceSubjectTargetDigest($v['target'])];}echo achbotServiceJson(['request'=>achbotServiceQuoteRequest($v['request']),'target'=>$v['target']]);"],
                cwd=root,env=env,input=json.dumps(dict(request=req,target=target,subject=subject)),text=True,check=True,capture_output=True,timeout=20).stdout
            fixture(f"""INSERT INTO wallet_entries(id,source_kind,source_ref,leg,user_row_id,userid,delta_toman,balance_before,balance_after,actor_userid,created_at)
                VALUES(81,'service_debit','71',0,{owner},{UID},-100,1000,900,0,FROM_UNIXTIME({now}));
                INSERT INTO service_operations(id,command_kind,command_ref,user_row_id,userid,kind,quote_payload,quote_sha256,
                    price_toman,stage,debit_entry_id,reserved_count,cancelled_count,created_at,updated_at)
                    VALUES(71,'automatic_renewal','mixed-fixture',{owner},{UID},'RENEW','{quote}',SHA2('{quote}',256),
                    100,'completed',81,0,0,FROM_UNIXTIME({now}),FROM_UNIXTIME({now}));""")
            if support:
                fixture(f"UPDATE service_operations SET successful_at_us={now*1000000+654321} WHERE id=71")
            installed=install(key,root,db,user)
            cfg["instances"][key]=dict(name=key,native_root=str(installed),source=connection(db,user))
        configure_principal(cfg)
        limited="fixture-mixed-older-only"
        configure_principal(cfg,limited,"older-only",("read",),{"older":{}})
        app=work/"app";app.mkdir()
        shutil.copy2(ROOT/"api.php",app/"api.php")
        shutil.copytree(ROOT/"src",app/"src")
        shutil.copytree(ROOT/"scripts",app/"scripts")
        (app/"config").mkdir(mode=0o700)
        config=app/"config/config.json";config.write_text(json.dumps(cfg));config.chmod(0o600)
        def cli(command,key,q):
            args=["php",str(app/"scripts/growth.php"),str(config),command]+([key] if key else [])
            if command!="campaign_operations": args+=["--query="+json.dumps(q,separators=(",",":"))]
            p=subprocess.run(args,input=json.dumps(q) if command=="campaign_operations" else None,
                env=dict(env,GROWTH_API_TOKEN=TOKEN),capture_output=True,text=True,timeout=120)
            r=json.loads(p.stdout);assert p.returncode==(0 if r["ok"] else 1),(r,p.stderr)
            assert PRIVATE not in p.stdout and "fixture-only" not in p.stdout
            return r
        def snapshot():
            return subprocess.check_output(["mariadb-dump","--no-defaults","--protocol=SOCKET","--socket="+socket,
                "-uroot","--single-transaction","--skip-dump-date","--skip-comments","--order-by-primary","--databases",
                "mixed_older","mixed_newer","mixed_crm"],env=env,timeout=45)
        before=snapshot()
        with fpm(work,env,app,[i["native_root"] for i in cfg["instances"].values()]) as request:
            roots_seen={};source_seen={}
            # Same FPM worker repeatedly alternates versions; compare actual CLI.
            for key in ("newer","older","newer"):
                expected="supported" if key=="newer" else "unsupported"
                q=dict(operation="capabilities",source=True)
                caps=request("campaign_operations",key,method="POST",body=q)
                assert caps["ok"],caps
                assert caps["source_contracts"]==cli("campaign_operations",key,q)["source_contracts"],caps
                assert all(caps["source_contracts"][domain]["support"]==expected for domain in
                    ("commercial_conditions","payment_choices","lifecycle_conditions")),caps
                for section in ("orders","payments","operations"):
                    q=dict(customer_id=UID,section=section)
                    detail=request("customer",key,extra_query={"query":json.dumps(q)})
                    assert detail["ok"] and PRIVATE not in json.dumps(detail),detail
                    result=detail["instances"][key]
                    assert result["page"]==cli("customer",key,q)["instances"][key]["page"]
                    assert result["native_evidence_support"]==expected,result
                    assert len(result["page"]["rows"])==1,result
                    row=result["page"]["rows"][0]
                    if section=="orders":
                        assert row["order_id"]==41 and row["native_auto_renew"]==(1 if key=="newer" else None),row
                        assert row["native_consent_since_us"]==(since if key=="newer" else None),row
                        native=result["source"]["native"]["sha256"];source=result["source"]["source_id"]
                        assert roots_seen.setdefault(key,native)==native and source_seen.setdefault(key,source)==source,result
                    elif section=="payments":
                        assert row["pay_row_id"]==51 and row["native_event_credited"]==(1 if key=="newer" else None),row
                        assert row["native_event_expired"]==(1 if key=="newer" else None),row
                        assert row["native_event_credited_at"]==(now+1 if key=="newer" else None),row
                        assert row["native_payment_network_known"]==(1 if key=="newer" else None),row
                    else:
                        assert row["operation_id"]==71 and row["native_current_completed"]==(1 if key=="newer" else None),row
                        assert row["native_successful_at_us"]==(now*1000000+654321 if key=="newer" else None),row
                        assert row["native_subject_time_unlimited"]==(1 if key=="newer" else None),row
                        assert row["native_subject_remaining_seconds"] is None,row
                        assert row["native_subject_remaining_bytes"]==(0 if key=="newer" else None),row
                        assert row["native_subject_ended"]==(1 if key=="newer" else None),row
                    other="older" if key=="newer" else "newer"
                    assert detail["peer_identity"]["coverage_complete"] and detail["peer_identity"]["instances"][other]["customer_id"]==UID,detail
                quote={"requests":[{"route":"standard","plan_id":7,"customer_id":UID}],"view":"rows"}
                ordinary=request("commercial_quote",key,method="POST",body=quote)
                assert ordinary["ok"],ordinary
                assert ordinary["quote"]["page"]["rows"][0]["ordinary"]["final_price_toman"]==100,ordinary
                assert cli("commercial_quote",key,quote)["quote"]["page"]["rows"][0]["ordinary"]==ordinary["quote"]["page"]["rows"][0]["ordinary"],ordinary
                quote["requests"][0]["payment"]={"method":"wallet","network":None}
                selected=request("commercial_quote",key,method="POST",body=quote)
                assert selected["ok"]==(key=="newer"),selected
                selected_cli=cli("commercial_quote",key,quote)
                assert selected_cli["ok"]==selected["ok"],selected_cli
                if key=="newer":
                    assert selected["quote"]["page"]["rows"][0]["ordinary"]["payment"]["selected"]["network_known"] is True,selected
                    assert selected_cli["quote"]["page"]["rows"][0]["ordinary"]==selected["quote"]["page"]["rows"][0]["ordinary"],selected
            assert len(set(roots_seen.values()))==len(set(source_seen.values()))==2
            # One request reads both versions with identical row IDs. The
            # support marker survives even when no records match.
            for dataset,fields in (("payment_attempts",["native_event_credited"]),
                ("service_operations",["native_current_completed","native_successful_at_us","native_subject_time_unlimited","native_subject_remaining_bytes"])):
                q=dict(dataset=dataset,mode="rows",start=now-1,end_exclusive=now+1,
                    fields=["event_id","native_evidence_support",*fields],limit=1)
                a=request("analytics",method="POST",body=q);b=cli("analytics",None,q)
                assert a["ok"] and b["ok"] and set(a["instances"])=={"older","newer"},a
                for key in roots:
                    x=a["instances"][key]["analytics"];y=b["instances"][key]["analytics"]
                    assert x["page"]==y["page"] and x["result_sha256"]==y["result_sha256"],(x,y)
                    assert x["native_evidence_support"]==("supported" if key=="newer" else "unsupported"),x
                    assert x["page"]["total"]==1,x
                    r=x["page"]["rows"][0]
                    if dataset=="service_operations":
                        assert r["native_current_completed"]==(1 if key=="newer" else None),r
                        assert r["native_successful_at_us"]==(now*1000000+654321 if key=="newer" else None),r
                        assert r["native_subject_time_unlimited"]==(1 if key=="newer" else None),r
                        assert r["native_subject_remaining_bytes"]==(0 if key=="newer" else None),r
                    else: assert r["native_event_credited"]==(1 if key=="newer" else None),r
                aggregate=dict(dataset=dataset,mode="aggregate",start=now-1,end_exclusive=now+1,
                    group_by=[fields[0]],metrics=["records"])
                totals=request("analytics",method="POST",body=aggregate)
                assert totals["ok"],totals
                for key in roots:
                    assert totals["instances"][key]["analytics"]["page"]["rows"]==[
                        {"dimensions":{fields[0]:1 if key=="newer" else None},"metrics":{"records":1}}],totals
                empty=request("analytics",method="POST",body=dict(q,filters={"customer_id":[UID+1]}))
                assert empty["ok"] and all(empty["instances"][k]["analytics"]["page"]["total"]==0 and
                    empty["instances"][k]["analytics"]["native_evidence_support"]==("supported" if k=="newer" else "unsupported") for k in roots),empty
                restricted=request("analytics",method="POST",auth=limited,body=q)
                assert restricted["ok"] and set(restricted["instances"])=={"older"},restricted
                assert request("analytics","newer",method="POST",auth=limited,body=q,status=403)["error"]["code"]=="instance_not_authorized"
        assert snapshot()==before,"mixed Native reads modified source or CRM state"
    print("MIXED_N2_COMMERCIAL_PASS distinct exact Native identities, one FPM worker, CLI parity, independent consent/receipt/service proof, selected quote support, aggregate source isolation, empty coverage, authorization, no writes",flush=True)


if __name__=="__main__":
    qualify(*sys.argv[1:])
