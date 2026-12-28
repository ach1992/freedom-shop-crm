"""Run against an explicitly supplied matching AChBot source archive on Dev.

Reuse AChBot's owned, socket-only MariaDB fixture and canonical schema. All
identities and ledger facts below are synthetic; the adapter runs as SELECT-only
with a synthetic baseInfo, never with production configuration or credentials.
Usage: python3 tests/qualify_native_pilot_outcomes.py <source.zip> [--reward-measurement-only]
"""
import hashlib
import json
import os
import shutil
from pathlib import Path
import subprocess
import sys
import tempfile
import time
import zipfile
from planning_fixture import policy_command
from qualify_growth_measurements import qualify_measurements
from qualify_growth_api import ROOT, TOKEN, configure_principal, fpm

ADAPTER = Path(__file__).resolve().parents[1] / "scripts/read_pilot_outcomes.php"


def literal(value):
    return "CONVERT(0x" + json.dumps(value,separators=(",",":")).encode().hex() + " USING utf8mb4)"


def qualify_ordinary_reports(work,env,native,db,crm_db,sql,crm_sql,start,operation):
    """Reuse the pilot ledger fixture for independent, never-registered records.

    Native remains the report oracle, with independent expected values from
    the seeded ledger and delivery journal. No second production calculator.
    The Native connection has SELECT only, even for the full CRM principal.
    """
    prefix="Ordinary fixture"
    coupon_ids=list(range(800,823))
    dispatch_ids=list(range(801,824))
    rule_id=800
    ids=[801,802,803,804]
    definition=dict(kind="users",ids=ids)
    snapshot=literal(dict(kind="segment",id=800,definition=definition))
    buttons=literal([[dict(kind="buy",text="Buy")]])
    sql(f"INSERT INTO customer_segments(id,title,definition,revision) VALUES(800,'{prefix}',{literal(definition)},REPEAT('a',32))")
    sql("INSERT INTO discounts(id,hash_id,title,type,amount,expire_date,expire_count,rule_mode) VALUES"+
        ",".join(f"({i},'ordinary_{i}','{prefix} {i}','amount',40,0,-1,'coupon')" for i in coupon_ids))
    sql(f"INSERT INTO send_list(id,type,state,title,target_group,audience_snapshot,delivery_purpose) VALUES(800,'text',5,'{prefix}','seg_800',{snapshot},'marketing')")
    sql("INSERT INTO broadcast_automations(id,template_job_id,actor,actor_row_id,revision,approval_token,mode,start_at,period_seconds,grace_seconds,cooldown_seconds,state) "
        f"VALUES({rule_id},800,9001,9001,REPEAT('a',32),REPEAT('b',24),'schedule',{start},3600,900,0,'ended')")
    sql("INSERT INTO send_list(id,type,state,title,target_group,audience_snapshot,audience_frozen_at,confirmed_by,delivery_purpose,automation_id,occurrence_at,automation_actor_row_id,tracking_seconds,attribution_seconds,button_definition) VALUES"+
        ",".join(f"({i},'text',3,'{prefix} {i}','seg_800',{snapshot},FROM_UNIXTIME({start+n*3600}),9001,'marketing',{rule_id},{start+n*3600},9001,259200,1209600,{buttons})" for n,i in enumerate(dispatch_ids)))
    for n,i in enumerate(dispatch_ids):
        at=start+n*3600
        recipients=[(801,"acknowledged"),(802,"acknowledged"),(803,"rejected"),(804,"unknown")] if n==0 else [(801,"acknowledged")]
        sql("INSERT INTO broadcast_recipients(broadcast_id,user_row_id,userid,delivery_state,attempted_at,resolved_at,error_code) VALUES"+
            ",".join(f"({i},{u},{u},'{state}',FROM_UNIXTIME({at}),FROM_UNIXTIME({at}),{403 if state=='rejected' else 'NULL'})" for u,state in recipients))
        for u,state in recipients:
            if state=="acknowledged":
                touch,message,until=(str(at),"1",str(at+1209600)) if n==0 else ("NULL","NULL","NULL")
                sql("INSERT INTO broadcast_ad_entries(broadcast_id,user_row_id,userid,token_sha256,ack_at,track_until,last_touch_at,last_message_id,touch_until) "
                    f"VALUES({i},{u},{u},SHA2('ordinary-{i}-{u}',256),{at},{at+259200},{touch},{message},{until})")
    # Same existing service-operation fixture constructor as the registered
    # pilot, with retained coupon quote facts and one deliberately invalid
    # checksum to distinguish unknown evidence from a real zero.
    policy=dict(discounts=[dict(id=800,base=140,saving=40,terms=dict(mode="coupon"))])
    operations=[(800001,801,0,"completed",1),(800002,801,100,"cancelled",1),
                (800003,802,25,"completed",4),(800004,802,0,"completed",1)]
    for op,uid,refund,stage,quantity in operations:
        operation(op,uid,1,"BUY",743,100,refund,stage,quantity=quantity,policy=policy)
        restored=stage=="cancelled"
        sql("INSERT INTO discount_redemptions(discount_id,service_operation_id,userid,state,held_at,consumed_at,restored_at,terminal_reason) "
            f"VALUES(800,{op},{uid},'{ 'restored' if restored else 'consumed'}',FROM_UNIXTIME({start}),FROM_UNIXTIME({start}),"+
            (f"FROM_UNIXTIME({start+1}),'fixture_refund')" if restored else "NULL,NULL)"))
        sql("INSERT INTO broadcast_ad_attributions(service_operation_id,broadcast_id,user_row_id,touch_at,touch_message_id,admitted_at) "
            f"VALUES({op},801,{uid},{start},1,{start+1})")
    sql("UPDATE service_operations SET quote_sha256=REPEAT('0',64) WHERE id=800004")
    # Legacy ACK exists without a frozen denominator or attribution windows.
    sql("INSERT INTO send_list(id,type,state,title) VALUES(824,'text',3,'Legacy ordinary fixture')")
    sql("INSERT INTO bc_messages(broadcast_id,userid,message_id) VALUES(824,801,1)")
    assert crm_sql("SELECT COUNT(*) FROM growth_campaign_measurement").strip()=="0"
    assert crm_sql("SELECT COUNT(*) FROM growth_campaign_journey").strip()=="0"
    # Registry setup now records trusted-local import receipts. No Native
    # coordinated operation has been registered; the complete database dump
    # below still proves the read-only calls change neither journal nor data.
    assert crm_sql("SELECT COUNT(*) FROM growth_operation WHERE actor_id IS NOT NULL").strip()=="0"
    app=work/"ordinary-api";app.mkdir()
    shutil.copy2(ROOT/"api.php",app/"api.php")
    for folder in ("src","scripts"): shutil.copytree(ROOT/folder,app/folder)
    (app/"config").mkdir(mode=0o700)
    connection=dict(host="localhost",database=db,user="pilot_read",password="fixture-only",socket=str(work/"mysql.sock"))
    cfg=dict(analytics=dict(connection,database=crm_db,user="pilot_crm"),instances={
        "ordinary":dict(name="Ordinary",native_root=str(native),source=connection)})
    observer="ordinary-fixture-observer"
    configure_principal(cfg,TOKEN,"operator",("read","maintain","coordinate"),{"ordinary":{"actor":9001,"primary":9001}})
    configure_principal(cfg,observer,"observer",("read",))
    config=app/"config/config.json";config.write_text(json.dumps(cfg));config.chmod(0o600)
    def dump():
        return subprocess.check_output(["mariadb-dump","--no-defaults","--protocol=SOCKET","--socket="+str(work/"mysql.sock"),
            "-uroot","--single-transaction","--skip-dump-date","--skip-comments","--order-by-primary","--databases",db,crm_db],env=env,timeout=30)
    def native_report(kind,id_):
        php="""require 'src/Finance/PromotionReports.php';require 'src/Broadcast/AdvertisingReports.php';require 'baseInfo.php';
        $db=new mysqli('localhost',$dbUserName,$dbPassword,$dbName,0,$argv[1]);
        echo json_encode($argv[2]==='promotion'?achbotPromotionReport($db,(int)$argv[3]):achbotAdReport($db,(int)$argv[3]),JSON_THROW_ON_ERROR);"""
        return json.loads(subprocess.run(["php","-r",php,str(work/"mysql.sock"),kind,str(id_)],cwd=native,env=env,
            capture_output=True,check=True,text=True,timeout=30).stdout)
    def cli(q,token,instance=True):
        args=["php",str(app/"scripts/growth.php"),str(config),"campaign_operations"]
        if instance: args.append("ordinary")
        p=subprocess.run(args,input=json.dumps(q),env=dict(env,GROWTH_API_TOKEN=token),
                         capture_output=True,text=True,timeout=30)
        result=json.loads(p.stdout)
        assert p.returncode==(0 if result["ok"] else 1),(result,p.stderr)
        return result
    expected_counts=dict(pending=0,sending=0,deferred=0,acknowledged=2,rejected=1,unknown=1,skipped=0,cancelled=0)
    expected_delivery=dict(total=4,counts=expected_counts)
    before=dump()
    with fpm(work,env,app,[str(native)]) as request:
        def read(q,token):
            actual=request("campaign_operations","ordinary",method="POST",auth=token,body=q)
            assert actual["ok"],actual
            assert cli(q,token)==actual,(q,actual)
            return actual
        def report(kind,id_,token):
            actual=read(dict(operation="report",kind=kind,id=id_),token)["report"]
            assert actual==native_report(kind,id_),(kind,id_,actual)
            return actual
        def detail(id_,token):
            return read(dict(operation="detail",mode="dispatch",id=id_),token)["detail"]
        for token in (TOKEN,observer):
            caps=request("capabilities",auth=token)["commands"]["campaign_operations"]
            assert caps["parameters"]["instance"]["required"] and caps["requires_native_process"]
            assert caps["requires_native_process_except"]==["capabilities"]
            assert request("openapi",auth=token)["x-ach-crm-commands"]["campaign_operations"]==caps
            assert request("campaign_operations",method="POST",auth=token,body={"operation":"capabilities"},status=400)["error"]["code"]=="operation_instance_required"
            assert cli({"operation":"capabilities"},token,False)["error"]["code"]=="operation_instance_required"
            a=report("dispatch",801,token)
            assert a["outcome"]==expected_delivery and a["evidence_complete"] and a["tracked_ack"]==2,a
            c=a["conversion"]
            assert tuple(c[k] for k in ("admitted","unknown","funded","completed","paid","refunded","net","unique_funded","unique_completed"))==(4,1,3,2,300,125,175,2,2),c
            assert a["funded_rate"] is None
            d=detail(801,token)
            assert d["outcome"]==expected_delivery and d["frozen_recipients"]["count"]==4 and not d["history_compacted"],d
            p=report("promotion",800,token)
            assert tuple(p[k] for k in ("consumed","restored","unknown","funded","completed","paid","refunded","net","base","saving","unique"))==(3,1,1,3,2,300,125,175,420,120,2),p
            assert p["audience_unknown"]==4,p
            zero=report("promotion",801,token)
            assert all(zero[k]==0 for k in ("unknown","funded","completed","paid","refunded","net"))
            zero=report("dispatch",802,token)
            assert zero["measurable"] and zero["evidence_complete"] and zero["conversion"]["admitted"]==0 and zero["conversion"]["unknown"]==0
            legacy=report("dispatch",824,token)
            assert legacy["outcome"]["total"] is None and legacy["outcome"]["counts"]["acknowledged"]==1 and legacy["conversion"] is None
            assert detail(824,token)["frozen_recipients"] is None
            missing=request("campaign_operations","ordinary",method="POST",auth=token,body=dict(operation="report",kind="dispatch",id=999999))
            assert not missing["ok"] and not cli(dict(operation="report",kind="dispatch",id=999999),token)["ok"]
            # Exact populated continuation pages, not merely an empty page
            # after a single item. Follow the advertised continuation values.
            seen=[];after=None;pages=0
            while True:
                q=dict(operation="report",kind="rule",id=rule_id)
                if after is not None:q["after"]=after
                page=read(q,token)["report"];pages+=1
                for row in page["occurrences"]:
                    ident=int(row["id"]);seen.append(ident)
                    assert row["outcome"]==(expected_delivery if ident==801 else dict(total=1,counts=dict(expected_counts,acknowledged=1,rejected=0,unknown=0)))
                after=page["next_after"]
                if after is None:break
                assert after==seen[-1] and pages<len(dispatch_ids)
            assert pages>=2 and seen==dispatch_ids,seen
            seen=[];after=None;pages=0
            while True:
                q=dict(operation="list",mode="dispatch",search=prefix)
                if after is not None:q["after"]=after
                page=read(q,token)["list"];pages+=1
                seen.extend(int(r["id"]) for r in page["items"])
                after=page["next_after"]
                if after is None:break
                assert after==seen[-1] and pages<len(dispatch_ids)+1
            assert pages>=2 and seen==dispatch_ids+[824],seen
            seen=[];n=1
            while True:
                page=read(dict(operation="list",mode="coupon",search=prefix,page=n),token)["list"]
                assert page["page"]==n
                seen.extend(int(r["id"]) for r in page["items"])
                if n==page["pages"]:break
                n+=1
            assert n>=2 and seen==coupon_ids[::-1],seen
        assert dump()==before
        # Apply the same retained aggregate representation already exercised
        # by the pilot fixture. Report must keep counts and financial facts,
        # while no longer claiming to know the frozen identities.
        original=native_report("dispatch",801)
        sql("UPDATE send_list SET history_summary="+literal(original["outcome"])+" WHERE id=801")
        sql("DELETE FROM broadcast_recipients WHERE broadcast_id=801")
        compacted=dump()
        for token in (TOKEN,observer):
            assert report("dispatch",801,token)==original
            d=detail(801,token)
            assert d["history_compacted"] and d["frozen_recipients"] is None and d["outcome"]==expected_delivery
            row=read(dict(operation="report",kind="rule",id=rule_id),token)["report"]["occurrences"][0]
            assert row["history_compacted"] and row["outcome"]==expected_delivery
        assert dump()==compacted
    with fpm(work,env,app,[str(native)],disabled="proc_open") as request:
        assert request("capabilities")["ok"]
        assert request("campaign_operations","ordinary",method="POST",body=dict(operation="capabilities"))["ok"]
        unavailable=request("campaign_operations","ordinary",method="POST",body=dict(operation="report",kind="dispatch",id=801))
        assert not unavailable["ok"] and unavailable["error"]["code"]=="native_generator_process_unavailable",unavailable
    assert dump()==compacted
    shutil.rmtree(app)
    print("PASS ordinary never-registered Native reports via full/read-only FPM and CLI: exact ACK/rejection/unknown, funded/completed/refund/net, measured zero vs missing/compacted, populated list and rule continuation, subprocess contract, unchanged source and CRM",flush=True)


def run(archive, reward_measurement_only=False):
    with tempfile.TemporaryDirectory(prefix="ach-pilot-native-") as tmp:
        root=Path(tmp)
        with zipfile.ZipFile(archive) as z:
            names=z.namelist()
            assert all(not Path(n).is_absolute() and ".." not in Path(n).parts for n in names)
            z.extractall(root)
        source=root if (root/"src").is_dir() else root/Path(names[0]).parts[0]
        assert (source/"src").is_dir() and (source/"tools/database_fixture.py").is_file()
        hashes="".join(f"{hashlib.sha256(p.read_bytes()).hexdigest()}  {p.relative_to(source).as_posix()}\n"
                       for p in sorted((source/"src").rglob("*.php")))
        print("NATIVE_SOURCE_TREE",hashlib.sha256(hashes.encode()).hexdigest())
        sys.path.insert(0,str(source/"tools"))
        from database_fixture import owned_database, sql_command
        for f in ("src/Finance/PromotionReports.php","src/Broadcast/AdvertisingReports.php",
                  "src/Finance/ServiceConversionFacts.php","src/Broadcast/Storage.php",
                  "src/Broadcast/Attribution.php","src/Finance/PromotionAdministration.php"):
            print("NATIVE_SOURCE",f,hashlib.sha256((source/f).read_bytes()).hexdigest())
        with owned_database(databases=()) as (work,env):
            cli=["mariadb","--no-defaults","--protocol=SOCKET","--socket="+str(work/"mysql.sock"),"-uroot"]
            schema=(source/"database/current-schema.sql").read_bytes()
            start=int(time.time())-4*86400
            sql_command(work,env,"CREATE USER 'pilot_read'@'localhost' IDENTIFIED BY 'fixture-only'")
            assert not (source/"baseInfo.php").exists(), "unexpected installation config"
            (source/"baseInfo.php").write_text(
                "<?php $dbName=getenv('PILOT_FIXTURE_DB');$dbUserName='pilot_read';$dbPassword='fixture-only';")
            sql_command(work,env,"CREATE USER 'pilot_crm'@'localhost' IDENTIFIED BY 'fixture-only'")
            reward_supported=(source/"src/Finance/ServiceRewards.php").is_file()
            if reward_measurement_only and not reward_supported:
                raise ValueError("reward measurement requires a reward-capable Native source")
            databases=(["reward_measurement_fixture"] if reward_supported else [])
            if not reward_measurement_only:databases.extend(["sample_alpha_db","sample_beta_db","synthetic_new_bot"])
            for db in databases:
                (source/"baseInfo.php").write_text("<?php $dbName="+repr(db)+";$dbUserName='pilot_read';$dbPassword='fixture-only';")
                crm_db="growth_measure_"+db
                sql_command(work,env,"CREATE DATABASE "+crm_db+" CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")
                subprocess.run(cli+[crm_db],input=(ADAPTER.parents[1]/"database/schema.sql").read_bytes(),env=env,check=True,capture_output=True,timeout=30)
                sql_command(work,env,"GRANT SELECT,INSERT,UPDATE,DELETE ON "+crm_db+".* TO 'pilot_crm'@'localhost'")
                sql_command(work,env,"CREATE DATABASE "+db+" CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")
                subprocess.run(cli+[db],input=schema,env=env,check=True,capture_output=True,timeout=40)
                sql_command(work,env,"GRANT SELECT ON "+db+".* TO 'pilot_read'@'localhost'")
                def sql(q):return sql_command(work,env,q,db)
                if db=="reward_measurement_fixture":
                    from qualify_growth_reward_measurement import qualify_reward_measurement
                    qualify_reward_measurement(work,env,source,db,crm_db,sql,start,literal)
                    continue
                treatment=[101,102,103,104,105,106]; control=[201,202]
                definition=dict(kind="all",conditions=[dict(kind="users",ids=treatment)])
                snapshot=literal(dict(kind="segment",id=5,definition=definition))
                rule_config=dict(routes=["standard","custom"]+([] if db=="sample_beta_db" else ["renew"]),
                    stack=False,scope=dict(servers=[701,743 if db=="sample_beta_db" else 719]),
                    segments=[5],audience=dict(kind="users",ids=treatment))
                config=literal(rule_config)
                sql("INSERT INTO customer_segments(id,title,definition,revision) VALUES (5,'fixture',"+
                    literal(definition)+",REPEAT('a',32))")
                sql("INSERT INTO discounts(id,hash_id,type,amount,expire_date,expire_count,rule_mode,rule_config,starts_at,ends_at) "
                    f"VALUES (12,'fixture','percent',40,0,6,'campaign',{config},{start},{start+3*86400})")
                sql(f"INSERT INTO send_list(id,type,state,target_group,audience_snapshot,delivery_purpose) VALUES (56,'text',5,'seg_5',{snapshot},'marketing')")
                sql("INSERT INTO broadcast_automations(id,template_job_id,actor,actor_row_id,revision,approval_token,mode,start_at,period_seconds,grace_seconds,cooldown_seconds,state) "
                    f"VALUES(1,56,9001,9001,REPEAT('a',32),REPEAT('b',24),'schedule',{start},0,900,0,'finished')")
                buttons=literal([[dict(kind="buy",text="Buy")]])
                sql("INSERT INTO send_list(id,type,state,target_group,audience_snapshot,audience_frozen_at,confirmed_by,delivery_purpose,automation_id,occurrence_at,automation_actor_row_id,tracking_seconds,attribution_seconds,button_definition) "
                    f"VALUES(70,'text',3,'seg_5',{snapshot},FROM_UNIXTIME({start}),9001,'marketing',1,{start},9001,259200,1209600,{buttons})")
                for uid in (101,102):
                    sql("INSERT INTO broadcast_recipients(broadcast_id,user_row_id,userid,delivery_state,attempted_at,resolved_at) "
                        f"VALUES(70,{uid},{uid},'acknowledged',FROM_UNIXTIME({start}),FROM_UNIXTIME({start}))")
                    sql("INSERT INTO broadcast_ad_entries(broadcast_id,user_row_id,userid,token_sha256,ack_at,track_until) "
                        f"VALUES(70,{uid},{uid},SHA2('fixture-{uid}',256),{start},{start+259200})")
                sql("INSERT INTO broadcast_recipients(broadcast_id,user_row_id,userid,delivery_state,attempted_at,resolved_at,error_code) "
                    f"VALUES(70,103,103,'rejected',FROM_UNIXTIME({start}),FROM_UNIXTIME({start}),403)")
                def operation(id_,uid,offset,kind,server,price=100,refund=0,stage="completed",command="checkout",quantity=1,policy=None):
                    request=dict(price=price,kind=kind,quantity=quantity,server_id=server,order_id=0 if kind=="BUY" else 1)
                    if policy is not None:
                        request.update(policy=policy,variant="standard")
                    payload=literal(dict(request=request))
                    debit="NULL";credit="NULL";resolution=""
                    if price and stage!="awaiting_funds":
                        debit=str(id_*2)
                        sql("INSERT INTO wallet_entries(id,source_kind,source_ref,leg,user_row_id,userid,delta_toman,balance_before,balance_after,actor_userid,created_at) "
                            f"VALUES({debit},'service_debit','{id_}',0,{uid},{uid},-{price},1000,{1000-price},0,NOW(6))")
                    if refund:
                        credit=str(id_*2+1)
                        sql("INSERT INTO wallet_entries(id,source_kind,source_ref,leg,user_row_id,userid,delta_toman,balance_before,balance_after,actor_userid,created_at) "
                            f"VALUES({credit},'service_refund','{id_}',0,{uid},{uid},{refund},{1000-price},{1000-price+refund},9001,NOW(6))")
                        resolution=f",'refunded',9001,NOW(6),{credit},1"
                    else: resolution=",NULL,NULL,NULL,NULL,0"
                    sql("INSERT INTO service_operations(id,command_kind,command_ref,user_row_id,userid,kind,quote_payload,quote_sha256,price_toman,stage,debit_entry_id,created_at,updated_at,resolution_kind,resolved_by,resolved_at,refund_entry_id,cancelled_count) "
                        f"VALUES({id_},'{command}','fixture-{id_}',{uid},{uid},'{kind}',{payload},SHA2({payload},256),{price},'{stage}',{debit},FROM_UNIXTIME({start+offset}),NOW(6){resolution})")
                for args in [(40,101,0,"RENEW",743),(30,101,1,"BUY",743),
                             (20,102,1,"BUY",719),(10,102,2,"RENEW",743),
                             (5,103,1,"RENEW",743),(6,104,1,"BUY",743,100,100),
                             (7,105,1,"BUY",701,0),(8,106,1,"BUY",701,100,0,"awaiting_funds"),
                             (9,106,2,"RENEW",743,100,0,"completed","automatic_renewal"),
                             (11,106,2,"ADD_VOLUME",743),(12,106,-1,"BUY",743),
                             (13,106,3*86400,"BUY",743),(14,201,0,"BUY",701)]:
                    operation(*args)
                manifest=dict(db=db,start=start,days=3,arms=dict(treatment=treatment,control=control),
                    primary_endpoint=("unique_positive_completed_buy" if db=="sample_beta_db" else "unique_positive_completed_buy_or_renew"),
                    scope_server_ids=[701,743 if db=="sample_beta_db" else 719],
                              rule_id=12,broadcast_id=70,automation_id=1,template_id=56)
                def call(expected_error=None,manifest=manifest,config_mode=False):
                    e=dict(env,ACH_PILOT_MANIFEST=json.dumps(manifest),PILOT_FIXTURE_DB=db)
                    args=["php","-d","mysqli.default_socket="+("/nonexistent-fixture-default.sock" if config_mode else str(work/"mysql.sock")),str(ADAPTER)]
                    if config_mode:
                        private=work/"measure-fixture.json"
                        private.write_text(json.dumps(manifest));private.chmod(0o600)
                        config_path=work/"measure-config.json"
                        connection=dict(host="localhost",database=db,user="pilot_read",password="fixture-only",
                                        socket=str(work/"mysql.sock"))
                        config=dict(analytics=dict(connection,database=crm_db,user="pilot_crm"),instances={
                            manifest["instance"]:dict(name="Fixture",native_root=str(source),source=connection)})
                        config_path.write_text(json.dumps(config));config_path.chmod(0o600)
                        args.extend([str(private),str(config_path)])
                        del e["ACH_PILOT_MANIFEST"]
                    p=subprocess.run(args,env=e,cwd=work if config_mode else source,capture_output=True,text=True,timeout=30)
                    assert "fixture-only" not in p.stdout+p.stderr
                    if expected_error:
                        assert p.returncode==1 and expected_error in p.stderr,(p.returncode,p.stderr)
                        return
                    assert p.returncode==0,(p.returncode,p.stderr)
                    return json.loads(p.stdout)
                # Existing legacy endpoint and exact generic mode use the
                # same native source facts and configured identity.
                generic=dict(manifest,format_version=1,campaign_id="fixture-campaign",
                             instance="custom-registration",primary_endpoint=(
                                 "unique_positive_completed_buy" if db=="sample_beta_db" else
                                 "unique_positive_completed_buy_or_renew"),
                             scope_server_ids=[701,743 if db=="sample_beta_db" else 719],
                             binding="scheduled",admission_days=3)
                active=manifest if db in ("sample_alpha_db","sample_beta_db") else generic
                a=call(manifest=active,config_mode=db=="synthetic_new_bot"); t=a["arms"]["treatment"]
                assert (t["assigned"],t["admitted"],t["funded"],t["completed"])==(6,8,7,7),t
                assert (t["paid"],t["refunded"],t["net"])==(600,100,500),t
                assert t["unique_positive_completed"]==3 and t["scope_unique_positive_completed"]==1,t
                assert a["native"]["frozen_count"]==3 and a["native"]["recipient_identity_complete"]
                assert a["native"]["broadcast"]["counts"]["acknowledged"]==2
                assert a["advertising"]["evidence_complete"] and a["advertising"]["tracked_ack"]==2
                if db=="sample_beta_db":
                    assert (t["unique_positive_buy"],t["unique_repeat_after_buy"])==(2,1)
                    assert abs(t["rate"]-2/6)<1e-9
                else: assert abs(t["rate"]-3/6)<1e-9
                if db in ("sample_alpha_db","sample_beta_db"):
                    future=dict(db=db,start=int(time.time())+3600,days=3,arms=manifest["arms"],
                                primary_endpoint=manifest["primary_endpoint"],scope_server_ids=manifest["scope_server_ids"])
                    assert call(manifest=future)["arms"]["treatment"]["rate"] is None
                    call("broadcast_not_admitted",dict(manifest,broadcast_id=56))
                    call("scheduled_occurrence_mismatch",dict(manifest,template_id=57))
                # Exact configured connection/native selection, no brand or
                # native default-socket dependency in generic mode.
                g=call(manifest=generic,config_mode=True)
                assert g["source_id"] and g["arms"]["treatment"]["rate"]==t["rate"]
                support="supported" if (source/"src/Finance/ServiceRewards.php").is_file() else "unsupported"
                assert g["service_reward_support"]==support,g
                for arm in g["arms"].values():
                    for part in (arm,arm["post_admission_followup"]):
                        c=part["reward_credits"]
                        assert c["known_records"]+c["unknown_records"]==part["admitted"],c
                        assert (c["known_total_toman"] is None)==(c["known_records"]==0),c
                        if support=="unsupported":assert c["known_records"]==0,c

                for metric in ("assigned","admitted","paid","refunded","net","scope_unique_positive_completed"):
                    assert g["arms"]["treatment"][metric]==t[metric]
                if db=="synthetic_new_bot":
                    # The actual retained button, never current campaign config,
                    # determines which independent Native observation is shown.
                    sql("""INSERT INTO trial_offers(id,name,group_id,plan_id,server_id,volume_bytes,
                            duration_seconds,eligibility,priority,status,revision)
                        VALUES(1,'Synthetic',5,7,2,100,86400,'both',0,'paused',REPEAT('a',32));
                        INSERT INTO trial_offer_rounds(offer_id,round_no,created_by) VALUES(1,1,9001);
                        INSERT INTO trial_interactions(update_id,user_row_id,offer_id,round_no,broadcast_id)
                        VALUES(1001,101,1,1,70),(1002,101,1,1,70),(1003,102,1,1,71)""")
                    trial=dict(kind="trial",text="Trial",offer_id=1,offer_round=1)
                    sql(f"UPDATE send_list SET button_definition={literal([[trial,trial]])} WHERE id=70")
                    observed=call(manifest=generic,config_mode=True)
                    assert observed["assignment_sha256"]==g["assignment_sha256"]
                    assert observed["native"]["trial_offers"]==[dict(kind="pinned",offer_id=1,round=1,
                        status="reported",dispatch=dict(eligible_entries=2,unique_entrants=1,
                            claims=0,provisioned=0,paid_customers=0,paid_amount=0))],observed["native"]
                    sql(f"UPDATE send_list SET button_definition={buttons} WHERE id=70")
                    print("PASS scoped trial observation, repeated CTA and immutable original assignment")
                call("wrong_installation",dict(generic,db="wrong_schema"),config_mode=True)
                call("scheduled_occurrence_mismatch",dict(generic,template_id=57),config_mode=True)
                # Simulate the approved group-only mapping without rewriting
                # any original assignments, broadcasts, ledger or quote facts.
                canonical=dict(rule_config);del canonical["audience"]
                sql(f"UPDATE discounts SET rule_config={literal(canonical)} WHERE id=12")
                migrated=call(manifest=generic,config_mode=True)
                assert migrated["arms"]==g["arms"] and migrated["assignment_sha256"]==g["assignment_sha256"]
                assert migrated["native"]["audience_evidence"]["frozen_snapshot_verified"]
                assert not migrated["native"]["audience_evidence"]["historical_inline_verified"]
                # Current group revision/membership and archival are not
                # evidence of the original frozen audience.
                changed=dict(kind="users",ids=[101,102,103,104,105,201])
                sql(f"UPDATE customer_segments SET definition={literal(changed)},revision=REPEAT('b',32),archived_at=NOW(6) WHERE id=5")
                assert call(manifest=generic,config_mode=True)["arms"]==g["arms"]
                sql("DELETE FROM customer_segments WHERE id=5")
                assert call(manifest=generic,config_mode=True)["assignment_sha256"]==g["assignment_sha256"]
                sql("INSERT INTO customer_segments(id,title,definition,revision) VALUES (5,'fixture',"+
                    literal(definition)+",REPEAT('a',32))")
                wrong=literal(dict(kind="segment",id=5,definition=changed))
                sql(f"UPDATE send_list SET audience_snapshot={wrong} WHERE id=70")
                call("snapshot_treatment_mismatch",generic,config_mode=True)
                sql(f"UPDATE send_list SET audience_snapshot={snapshot} WHERE id=70")
                sql(f"UPDATE discounts SET rule_config={literal(dict(canonical,segments=[6]))} WHERE id=12")
                call("rule_broadcast_segment_mismatch",generic,config_mode=True)
                sql(f"UPDATE discounts SET rule_config={literal(canonical)} WHERE id=12")
                g=migrated
                print("PASS canonical group-only measurement, immutable arms and snapshot, changed/archived/missing current group, wrong scope/identity")
                digest=g["assignment_sha256"]
                # Create genuine post-admission operations in the fixture.
                operation(15,101,3*86400,"RENEW",743)
                operation(16,102,3*86400+1,"BUY",719)
                operation(17,103,3*86400+2,"RENEW",743)
                later=call(manifest=dict(generic,days=7),config_mode=True)
                assert later["assignment_sha256"]==digest
                lt=later["arms"]["treatment"]
                assert lt["admitted"]==t["admitted"] and lt["net"]==t["net"]
                f=lt["post_admission_followup"]
                expected=2 if db=="sample_beta_db" else 3
                assert f["observed"] and f["primary_converters"]==expected and f["unique_repeat"]==expected,f
                assert f["rate_among_primary"]==1 and f["unknown"]==0
                # Refer to immutable arms without a second raw-ID copy.
                arms_file=work/"measure-arms.json"
                arms_file.write_text(json.dumps({"arms":generic["arms"]}));arms_file.chmod(0o600)
                ref=dict(generic);del ref["arms"]
                ref["arms_source"]=dict(path=arms_file.name,sha256=hashlib.sha256(arms_file.read_bytes()).hexdigest(),selector=["arms"])
                assert call(manifest=ref,config_mode=True)["assignment_sha256"]==digest
                # The same exact assigned IDs are read from the CRM
                # reservation; a later release does not change the arms.
                policy=dict(format_version=1,reservations=[dict(campaign_id=generic["campaign_id"],
                    instance=generic["instance"],**generic["arms"])],test_accounts=[],proposals=[])
                config_path=work/"measure-config.json"
                summary=policy_command(config_path,"import",policy)["planning_policy"]
                dbref=dict(ref,arms_source={"reservation_id":generic["campaign_id"]})
                measured=call(manifest=dbref,config_mode=True)
                assert measured["assignment_sha256"]==digest
                for arm in ("treatment","control"):
                    assert {k:v for k,v in measured["arms"][arm].items() if k!="post_admission_followup"}=={k:v for k,v in g["arms"][arm].items() if k!="post_admission_followup"}
                assert policy_command(config_path,"status")["planning_policy"]==summary
                qualify_measurements(work,env,config_path,generic,measured,source,db,
                    lambda query,database:sql_command(work,env,query,database),cli,operation)
                policy_command(config_path,"import",dict(policy,reservations=[]))
                assert call(manifest=dbref,config_mode=True)["assignment_sha256"]==digest
                call("invalid_reservation_source",dict(dbref,arms_source={"reservation_id":"wrong"}),config_mode=True)
                call("measurement_reservation_not_found",dict(dbref,campaign_id="missing",arms_source={"reservation_id":"missing"}),config_mode=True)
                # A real native query across more than one identity batch.
                # Fixed assigned identities with no matching admissions
                # remain in the denominator.
                large=dict(generic,binding="unbound",rule_id=None,broadcast_id=None,
                           automation_id=None,template_id=None,
                           arms={"treatment":[101,*range(10000,10601)],"control":[201]})
                operation(18,10600,1,"BUY",743)
                l=call(manifest=large,config_mode=True)["arms"]["treatment"]
                assert l["assigned"]==602 and l["unique_positive_completed"]==2,l
                assert l["admitted"]==3 and l["unknown"]==0,l
                # Replay the source-owned aggregate representation in the
                # disposable DB; no live history mutation or cleanup is run.
                summary=literal(a["native"]["broadcast"])
                sql(f"UPDATE send_list SET history_summary={summary} WHERE id=70; DELETE FROM broadcast_recipients WHERE broadcast_id=70")
                n=call(manifest=active,config_mode=db=="synthetic_new_bot")["native"]
                assert n["frozen_count"]==3 and n["retained_recipient_count"]==0 and not n["recipient_identity_complete"]
                sql(f"INSERT INTO discount_redemptions(discount_id,service_operation_id,userid,state,held_at) VALUES(12,14,201,'held',FROM_UNIXTIME({start}))")
                call("redemption_outside_treatment",active,config_mode=db=="synthetic_new_bot")
                print("NATIVE_PASS",db,"legacy (where applicable), generic configured endpoint/scope/ledger/fixed admission/post-window repeat/ACK/attribution/compacted history/immutable arms/read-only")
                if db=="sample_alpha_db":
                    qualify_ordinary_reports(work,env,source,db,crm_db,sql,
                        lambda q:sql_command(work,env,q,crm_db),start,operation)
        if not reward_measurement_only:
            print("NATIVE_FIXTURE_PASS: two standalone fixture schemas plus arbitrary configured instance; isolated private socket and SELECT-only user")


if __name__=="__main__":
    if len(sys.argv) not in (2,3) or len(sys.argv)==3 and sys.argv[2]!="--reward-measurement-only":raise SystemExit(__doc__)
    run(Path(sys.argv[1]).resolve(),len(sys.argv)==3)
