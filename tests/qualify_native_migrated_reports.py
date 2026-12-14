"""Qualify CRM reports on a restored, migrated Native historical fixture.

Use the selected Native source's own historical writer, restore and migration
tools, not a second codec or migration implementation. No live credentials,
databases, provider calls or Telegram delivery are involved.
"""
import hashlib
import json
from pathlib import Path
import shutil
import subprocess
import sys
import tarfile
import time

from planning_fixture import policy_command
from qualify_growth_api import ROOT, TOKEN, configure_principal, fpm
from qualify_growth_measurements import measurement_command
from qualify_native_pilot_outcomes import literal


def run(native):
    sys.path.insert(0, str(native/"tools"))
    import database_fixture as owned
    import test_message_storage_migration as history
    from message_281_schema_plan import statements as message_ddl
    from payment_281_schema_plan import statements as payment_ddl
    from legacy_281_schema_plan import statements as retire_legacy

    assert not subprocess.check_output(["git","-C",str(native),"status","--porcelain"]).strip()
    import tempfile
    with tempfile.TemporaryDirectory(prefix="crm-migrated-reports-") as tmp:
        tmp=Path(tmp)
        def archive(revision,name):
            dest=tmp/name; dest.mkdir()
            path=tmp/(name+".tar")
            subprocess.run(["git","-C",str(native),"archive","--output="+str(path),revision],check=True)
            with tarfile.open(path) as tar:
                tar.extractall(dest,filter="data")
            path.unlink()
            return dest
        old=archive(history.BASE,"predecessor")
        current=archive("HEAD","current")
        seed=owned.historical_seed((old/"tools/database_fixture.py").read_text())
        with owned.owned_database(old/"database/current-schema.sql",seed_sql=seed) as (work,env):
            original,db=owned.NAMES
            driver=work/"native-history.php";driver.write_text(history.PHP)
            start=int(time.time())-4*86400
            subprocess.run(["php",str(driver),str(old),str(work/"mysql.sock"),original,"seed","4","6"],
                env=env,check=True,capture_output=True,timeout=120)
            def sql(q,name=original):
                return owned.sql_command(work,env,q,name).strip()
            # Seed the synthetic admission in a closed reporting window,
            # in the same SQL session timezone used by the CRM reader.
            sql(f"UPDATE service_operations SET created_at=FROM_UNIXTIME({start+60}) WHERE id BETWEEN 1 AND 5")
            row=int(sql("SELECT id FROM users WHERE userid=1001"))
            definition=dict(kind="users",ids=[1001])
            rule=881; coupon=882
            # Separate synthetic ledger facts supplement the historical
            # Native-written delivery intents. Keep nonzero refund/price
            # evidence in the same restored dataset, with no fake delivery.
            sql(f"INSERT INTO discounts(id,hash_id,title,type,amount,expire_date,expire_count,rule_mode) VALUES({coupon},'migration_coupon','Fixture coupon','amount',40,0,-1,'coupon')")
            for op,refund,stage,quantity in ((880001,25,"completed",4),(880002,100,"cancelled",1)):
                req=dict(price=100,kind="BUY",quantity=quantity,server_id=3,order_id=0)
                if op==880001:
                    req.update(variant="standard",policy=dict(discounts=[dict(id=coupon,base=140,saving=40,terms=dict(mode="coupon"))]))
                quote=literal(dict(request=req))
                for leg,entry,delta,before,after in (("debit",op*2,-100,1000,900),("refund",op*2+1,refund,900,900+refund)):
                    sql(f"INSERT INTO wallet_entries(id,source_kind,source_ref,leg,user_row_id,userid,delta_toman,balance_before,balance_after,actor_userid,created_at) VALUES({entry},'service_{leg}','{op}',0,{row},1001,{delta},{before},{after},9001,FROM_UNIXTIME({start+60}))")
                sql(f"INSERT INTO service_operations(id,command_kind,command_ref,user_row_id,userid,kind,quote_payload,quote_sha256,price_toman,stage,debit_entry_id,created_at,updated_at,resolution_kind,resolved_by,resolved_at,refund_entry_id,cancelled_count) VALUES({op},'checkout','migration-finance-{op}',{row},1001,'BUY',{quote},SHA2({quote},256),100,'{stage}',{op*2},FROM_UNIXTIME({start+60}),FROM_UNIXTIME({start+60}),'refunded',9001,FROM_UNIXTIME({start+60}),{op*2+1},1)")
            sql(f"INSERT INTO discount_redemptions(discount_id,service_operation_id,userid,state,held_at,consumed_at) VALUES({coupon},880001,1001,'consumed',FROM_UNIXTIME({start+60}),FROM_UNIXTIME({start+60}))")
            for broadcast,ops in [(880,(1,2,880001)),(881,(3,4,5,880002))]:
                snapshot=literal(dict(kind="segment",id=broadcast,definition=definition))
                sql(f"INSERT INTO customer_segments(id,title,definition,revision) VALUES({broadcast},'Migration fixture',{literal(definition)},REPEAT('a',32))")
                sql(f"INSERT INTO send_list(id,type,state,title,target_group,audience_snapshot,audience_frozen_at,confirmed_by,delivery_purpose,tracking_seconds,attribution_seconds,button_definition) VALUES({broadcast},'text',3,'Migration fixture','seg_{broadcast}',{snapshot},FROM_UNIXTIME({start}),9001,'marketing',259200,1209600,{literal([[dict(kind='buy',text='Buy')]])})")
                sql(f"INSERT INTO broadcast_recipients(broadcast_id,user_row_id,userid,delivery_state,attempted_at,resolved_at) VALUES({broadcast},{row},1001,'acknowledged',FROM_UNIXTIME({start}),FROM_UNIXTIME({start}))")
                sql(f"INSERT INTO broadcast_ad_entries(broadcast_id,user_row_id,userid,token_sha256,ack_at,track_until,last_touch_at,last_message_id,touch_until) VALUES({broadcast},{row},1001,SHA2('migration-{broadcast}',256),{start},{start+259200},{start},1,{start+1209600})")
                for op in ops:
                    sql(f"INSERT INTO broadcast_ad_attributions(service_operation_id,broadcast_id,user_row_id,touch_at,touch_message_id,admitted_at) SELECT id,{broadcast},user_row_id,{start},1,{start+60} FROM service_operations WHERE id={op}")
            rule_config=dict(routes=["renew"],stack=False,scope=dict(servers=[3]),segments=[rule])
            sql(f"INSERT INTO discounts(id,hash_id,type,amount,expire_date,expire_count,rule_mode,rule_config,starts_at,ends_at) VALUES({rule},'migration_fixture','percent',40,0,6,'campaign',{literal(rule_config)},{start},{start+3*86400})")

            history.restore_database(work,env,db,history.dump_database(work,env,original))
            crm_db="growth_history_fixture"
            owned.sql_command(work,env,"CREATE USER 'pilot_read'@'localhost' IDENTIFIED BY 'fixture-only'")
            owned.sql_command(work,env,"CREATE USER 'pilot_crm'@'localhost' IDENTIFIED BY 'fixture-only'")
            owned.sql_command(work,env,f"CREATE DATABASE {crm_db} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")
            history.restore_database(work,env,crm_db,(ROOT/"database/schema.sql").read_bytes())
            owned.sql_command(work,env,f"GRANT SELECT ON {db}.* TO 'pilot_read'@'localhost'")
            owned.sql_command(work,env,f"GRANT SELECT,INSERT,UPDATE,DELETE ON {crm_db}.* TO 'pilot_crm'@'localhost'")
            app=work/"history-app";app.mkdir()
            shutil.copy2(ROOT/"api.php",app/"api.php")
            for folder in ("src","scripts"):
                shutil.copytree(ROOT/folder,app/folder)
            (app/"config").mkdir(mode=0o700)
            config=app/"config/config.json"
            connection=dict(host="localhost",database=db,user="pilot_read",password="fixture-only",socket=str(work/"mysql.sock"))
            cfg=dict(analytics=dict(connection,database=crm_db,user="pilot_crm"),instances={
                "history":dict(name="Historical fixture",native_root=str(old),source=connection)})
            observer="migration-fixture-observer"
            configure_principal(cfg,TOKEN,"operator",("read","maintain","coordinate"),{"history":{"actor":9001,"primary":9001}})
            configure_principal(cfg,observer,"observer",("read",))
            for source in (old,current):
                assert not (source/"baseInfo.php").exists()
                # Native's existing synthetic fixture installation context.
                (source/"baseInfo.php").write_text("<?php $dbName="+repr(db)+";$dbUserName='pilot_read';$dbPassword='fixture-only';$telegramWebhookSecret="+repr(history.FIXTURE_KEY)+";")
                (source/"baseInfo.php").chmod(0o600)
            def use(source):
                cfg["instances"]["history"]["native_root"]=str(source)
                config.write_text(json.dumps(cfg));config.chmod(0o600)
            use(old)
            cid="restored-migration"
            policy_command(config,"import",dict(format_version=1,reservations=[
                dict(campaign_id=cid,instance="history",treatment=[1001],control=[9002])],test_accounts=[],proposals=[]))
            measurement_command(config,"import",dict(format_version=1,measurements=[
                dict(campaign_id=cid,instance="history",db=db,start=start,primary_endpoint="unique_positive_completed_buy_or_renew",
                     scope_server_ids=[3],binding="manual",admission_days=3,rule_id=rule,broadcast_id=881,automation_id=None,template_id=None)]))
            def dump():
                return tuple(history.dump_database(work,env,name) for name in (db,crm_db))
            def cli(args,token=TOKEN,body=None):
                p=subprocess.run(["php",str(app/"scripts/growth.php"),str(config),*args],
                    input=None if body is None else json.dumps(body),env=dict(env,GROWTH_API_TOKEN=token),
                    capture_output=True,text=True,timeout=45)
                assert p.returncode==0,p.stdout
                result=json.loads(p.stdout);assert result["ok"],result
                return result
            def native_report(source,kind,id_):
                php="""require 'src/Finance/PromotionReports.php';require 'src/Broadcast/AdvertisingReports.php';require 'baseInfo.php';
                $db=new mysqli('localhost',$dbUserName,$dbPassword,$dbName,0,$argv[1]);
                echo json_encode($argv[2]==='promotion'?achbotPromotionReport($db,(int)$argv[3]):achbotAdReport($db,(int)$argv[3]),JSON_THROW_ON_ERROR);"""
                p=subprocess.run(["php","-r",php,str(work/"mysql.sock"),kind,str(id_)],cwd=source,
                    env=env,capture_output=True,check=True,text=True,timeout=30)
                return json.loads(p.stdout)
            def reports(source):
                use(source)
                before=dump()
                expected={(kind,i):native_report(source,kind,i) for kind,i in (("dispatch",880),("dispatch",881),("promotion",coupon))}
                for i,facts in ((880,(3,0,3,3,2,1,100,25,75)),(881,(4,0,4,3,3,1,100,100,0))):
                    c=expected["dispatch",i]["conversion"]
                    assert tuple(c[k] for k in ("admitted","unknown","funded","completed","recorded","acknowledged","paid","refunded","net"))==facts,c
                p=expected["promotion",coupon]
                assert tuple(p[k] for k in ("consumed","unknown","funded","completed","paid","refunded","net"))==(1,0,1,1,100,25,75),p
                with fpm(work,env,app,[str(source)]) as request:
                    for token in (TOKEN,observer):
                        for kind,i in expected:
                            q=dict(operation="report",kind=kind,id=i)
                            http=request("campaign_operations","history",method="POST",auth=token,body=q)
                            assert http["ok"] and http["report"]==expected[kind,i],http
                            assert cli(["campaign_operations","history"],token,q)==http
                        def projection(report):
                            assert report["ok"] and report["complete"],report
                            campaign=report["campaigns"][0]
                            outcome=campaign["outcome"]
                            return {k:outcome[k] for k in ("assignment_sha256","arms","native","advertising")}
                        result=projection(request("outcomes","history",auth=token,extra_query=dict(days=3,campaign=cid)))
                        assert result==projection(cli(["outcomes","3","history",cid],token))
                        assert result["advertising"]["conversion"]==expected["dispatch",881]["conversion"]
                        t=result["arms"]["treatment"]
                        assert tuple(t[k] for k in ("assigned","admitted","unknown","funded","completed","paid","refunded","net"))==(1,7,0,7,6,200,125,75),t
                assert dump()==before,"report changed database state"
                return expected,result
            baseline=reports(old)
            def migrate(tool,mode,*args):
                command,child_env=history.migration_command(work,env,db,mode,*args)
                command[1]=str(native/"tools"/tool)
                p=subprocess.run(command,env=child_env,capture_output=True,text=True,timeout=60)
                assert p.returncode==0,(tool,mode,p.stdout)
                return json.loads(p.stdout)
            tools=("message_storage_migrate.php","payment_storage_migrate.php","order_receipt_281_migrate.php")
            plans={tool:migrate(tool,"preview")["plan_sha256"] for tool in tools}
            def ddl(statements):
                for statement in statements:
                    subprocess.run(["mariadb","--no-defaults","--socket="+str(work/"mysql.sock"),"-uroot",db],
                        input=statement,env=env,text=True,capture_output=True,check=True,timeout=30)
            ddl(retire_legacy()[:1])
            ddl(message_ddl())
            assert migrate(tools[0],"apply",plans[tools[0]])["status"]=="PASS"
            assert migrate(tools[1],"apply",plans[tools[1]])["status"]=="PASS"
            ddl(payment_ddl())
            migrate(tools[2],"apply",plans[tools[2]])
            ddl(retire_legacy())
            def assert_schema(name,schema):
                owned.sql_command(work,env,f"CREATE DATABASE {name} CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")
                history.restore_database(work,env,name,schema)
                tables=sql("SHOW TABLES",db).splitlines()
                assert tables==sql("SHOW TABLES",name).splitlines()
                for table in tables:
                    assert owned.normalized_create_table(sql("SHOW CREATE TABLE "+table,db))==owned.normalized_create_table(sql("SHOW CREATE TABLE "+table,name)),(name,table)

            # The historical storage plans stop at the pre-adjacent schema.
            # If this selected Native release declares another migration,
            # qualify its real predecessor and use its own fixture helper.
            transition_file=current/"update/transition.json"
            transition=json.loads(transition_file.read_text()) if transition_file.is_file() else {}
            if transition.get("migration") is not None:
                predecessor=transition["predecessor"]
                predecessor_schema=subprocess.check_output(["git","-C",str(native),"show",predecessor+":database/current-schema.sql"])
                assert hashlib.sha256(predecessor_schema).hexdigest()==transition["predecessor_schema_sha256"]
                assert_schema("growth_adjacent_predecessor_fixture",predecessor_schema)
                # The Native helper checks before/after, original financial
                # bytes, unknown historic clocks and new award baselines.
                owned.apply_current_adjacent_migration(work,env,db)
                print("PASS Native adjacent migration and preserved historical evidence",predecessor,flush=True)
            # Actual current canonical schema, not merely report-compatible DDL.
            assert_schema("growth_current_fixture",(current/"database/current-schema.sql").read_bytes())
            converted=history.dump_database(work,env,db)
            history.restore_database(work,env,db,converted)
            assert reports(current)==baseline,"historical report parity"
            print("PASS restored predecessor/current canonical schema, original delivery/ACK, registered and ordinary Native report parity, full/read-only API and CLI, immutable source and CRM")
            print("NATIVE_MIGRATED_REPORTS_PASS",history.BASE,subprocess.check_output(["git","-C",str(native),"rev-parse","HEAD"],text=True).strip())


if __name__=="__main__":
    run(Path(sys.argv[1]).resolve())
