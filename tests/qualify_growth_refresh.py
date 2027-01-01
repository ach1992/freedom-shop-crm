"""Disposable real-MariaDB qualification with the AChBot-owned fixture.
Usage: python3 tests/qualify_growth_refresh.py /path/to/compatible/native/source
Only the private fixture socket is used. No production config/data is loaded.
"""
import copy
import json
import os
from pathlib import Path
from planning_fixture import policy_command, economic_command
import subprocess
import re
import sys
import time
from native_fixture import optional_insert_fields

ROOT = Path(__file__).resolve().parents[1]
SOURCE_TABLES = ("discount_redemptions", "orders_list", "payment_attempts", "payment_delivery_intents",
                 "payment_followup_intents", "payment_transactions", "pays", "referral_awards",
                 "server_plans", "service_effects", "service_mutations", "service_operations",
                 "users", "wallet_entries")
CUSTOMER_TABLES = ("trial_claims", "server_info", "server_categories", "broadcast_recipients", "broadcast_ad_entries", "broadcast_ad_attributions", "send_list")


def qualify(native, scale=False, api=False, intelligence_only=False, customers_only=False):
    sys.path.insert(0, str(native / "tools"))
    from database_fixture import owned_database, sql_command

    with owned_database(databases=()) as (work, env):
        def sql(query, db=None):
            return sql_command(work, env, query, db)

        cli = ["mariadb", "--no-defaults", "--protocol=SOCKET",
               "--socket=" + str(work / "mysql.sock"), "-uroot", "--batch"]
        schema = (native / "database/current-schema.sql").read_bytes()
        now = int(time.time())
        dbs = ("sample_alpha_db", "sample_beta_db", "third_bot")
        sql("CREATE DATABASE growth_fixture CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")
        subprocess.run(cli + ["growth_fixture"], input=(ROOT / "database/schema.sql").read_bytes(),
                       env=env, check=True, capture_output=True, timeout=10)
        sql("CREATE USER 'growth_writer'@'localhost' IDENTIFIED BY 'fixture-only'; "
            "GRANT SELECT,INSERT,UPDATE ON growth_fixture.growth_instance_state TO 'growth_writer'@'localhost'")
        sql("GRANT SELECT,INSERT,UPDATE ON growth_fixture.growth_review_state TO 'growth_writer'@'localhost'")
        for table in ("growth_operation","growth_operation_attempt"):
            sql(f"GRANT SELECT,INSERT,UPDATE ON growth_fixture.{table} TO 'growth_writer'@'localhost'")
        sql("GRANT SELECT ON growth_fixture.growth_operation_plan_step TO 'growth_writer'@'localhost'")

        for table in ("growth_planning_state","growth_campaign_reservation","growth_campaign_arm",
                      "growth_planning_test_account","growth_planning_proposal"):
            sql(f"GRANT SELECT,INSERT,UPDATE,DELETE ON growth_fixture.{table} TO 'growth_writer'@'localhost'")
        for table in ("growth_economic_scenario","growth_economic_arm","growth_campaign_measurement","growth_campaign_journey"):
            sql(f"GRANT SELECT,INSERT,DELETE ON growth_fixture.{table} TO 'growth_writer'@'localhost'")


        def connection(db, user):
            return dict(host="localhost", database=db, user=user, password="fixture-only",
                        socket=str(work / "mysql.sock"))

        def instance(db, name):
            return dict(name=name, native_root=str(native), source=connection(db, db+"_reader"))

        cfg = dict(analytics=connection("growth_fixture", "growth_writer"),
                   instances=dict(alpha=instance("sample_alpha_db","Alpha"), beta=instance("sample_beta_db","Beta")))
        config = work / "growth.json"
        config.write_text(json.dumps(cfg))
        config.chmod(0o600)

        def policy_op(command, document=None, code=None, output=None):
            config.write_text(json.dumps(cfg))
            return policy_command(config,command,document,code,output)

        def call(command, key=None, ok=True, custom=None, raw=False, options=()):
            config.write_text(json.dumps(cfg if custom is None else custom))
            p = subprocess.run(["php", str(ROOT/"scripts/growth.php"), str(config), command]+([key] if key else [])+list(options),
                               env=env, capture_output=True, text=True, timeout=150)
            try:
                obj = json.loads(p.stdout)
            except json.JSONDecodeError:
                raise AssertionError((p.returncode,p.stdout,p.stderr))
            assert (p.returncode==0) == ok and obj["ok"] == ok, (p.returncode,obj,p.stderr)
            assert "fixture-only" not in p.stdout and "fixture-only" not in p.stderr
            return obj if raw else obj["instances"]

        if customers_only:
            from qualify_growth_customers import qualify_customers
            qualify_customers(cfg,call,sql,cli,env,native,SOURCE_TABLES+CUSTOMER_TABLES,work,api=api,scale=scale)
            print("GROWTH_CUSTOMERS_NATIVE_PASS")
            return

        if intelligence_only:
            from qualify_growth_intelligence import qualify_intelligence
            qualify_intelligence(cfg,call,sql,cli,env,native,SOURCE_TABLES,api=api)
            print("GROWTH_INTELLIGENCE_NATIVE_PASS")
            return

        for db in dbs:
            sql("CREATE DATABASE " + db + " CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")
            subprocess.run(cli + [db], input=schema, env=env, check=True, capture_output=True, timeout=45)
            sql(f"CREATE USER '{db}_reader'@'localhost' IDENTIFIED BY 'fixture-only'")
            for table in SOURCE_TABLES + CUSTOMER_TABLES:
                sql(f"GRANT SELECT ON {db}.{table} TO '{db}_reader'@'localhost'")

        uc,uv=optional_insert_fields(lambda q:sql(q,"sample_alpha_db"),"users",refcode="'0'")
        oc,ov=optional_insert_fields(lambda q:sql(q,"sample_alpha_db"),"orders_list",transid="'synthetic'")

        def user(db, uid, days, extra=""):
            date = str(now - days * 86400) if days is not None else "unknown"
            sql(f"INSERT INTO users(userid,name,username,date{uc}) "
                f"VALUES({uid},'synthetic','synthetic','{date}'{uv})", db)
            if extra:
                sql(f"UPDATE users SET {extra} WHERE userid={uid}", db)

        def pay(db, uid, days, amount, kind="BUY_SUB", state="approved", context="NULL", suffix=""):
            sql("INSERT INTO pays(hash_id,user_id,type,plan_id,server_id,price,request_date,state,checkout_draft_context)"
                f" VALUES('synthetic-{uid}-{days}-{kind}{suffix}',{uid},'{kind}',7,2,{amount},"
                f"{now-days*86400},'{state}',{context})", db)

        def order(db, uid):
            sql(f"INSERT INTO orders_list(userid,token,fileid,server_id,remark,expire_date,link,amount,status,date{oc}) "
                f"VALUES({uid},'synthetic',7,2,'synthetic',{now+3*86400},'',100,1,'synthetic'{ov})", db)

        for db in ("sample_alpha_db", "sample_beta_db"):
            sql("INSERT INTO server_plans(id,catid,server_id,title,duration_seconds,volume_bytes,price,descr,active,date)"
                " VALUES(7,1,2,'synthetic',2678400,1024,100,'synthetic',1,'synthetic')", db)
        user("sample_alpha_db",101,5,"wallet=50")
        user("sample_alpha_db",102,10)
        pay("sample_alpha_db",102,4,100,state="expired",context="""'{"version":1}'""")
        user("sample_alpha_db",103,100,"wallet=40")
        order("sample_alpha_db",103)
        pay("sample_alpha_db",103,20,100)
        pay("sample_alpha_db",103,15,20,"INCREASE_VOLUME_1")
        pay("sample_alpha_db",103,10,10,"INCREASE_DAY_1")
        user("sample_alpha_db",104,110)
        pay("sample_alpha_db",104,80,100)
        pay("sample_alpha_db",104,50,100,"RENEW_ACCOUNT")
        user("sample_alpha_db",105,250)
        pay("sample_alpha_db",105,200,200)
        user("sample_alpha_db",106,90,"step='Bot_Blocked'")
        pay("sample_alpha_db",106,50,100)
        user("sample_alpha_db",107,50,"is_agent=1")
        user("sample_alpha_db",108,20)
        pay("sample_alpha_db",108,5,100,state="paid")
        user("sample_alpha_db",109,100,"freetrial='used'")
        user("sample_alpha_db",110,None)
        user("sample_alpha_db",111,3)
        order("sample_alpha_db",111)
        # Modern ledger-backed checkout with partial refund, plus a fully
        # refunded checkout and invalid debit reference: only retained positive
        # validated service sales belong in the lifecycle spend.
        user("sample_alpha_db",112,90)
        rowid = int(sql("SELECT id FROM users WHERE userid=112", "sample_alpha_db"))
        payload = """'{"request":{"kind":"BUY","plan_id":7,"price":100,"quantity":1,"server_id":2,"order_id":0}}'"""
        for op, debit, refund, amount, valid in ((901,1802,1803,25,True),(902,1804,1805,100,True),(903,1806,0,0,False)):
            pay_id = 5000 + op
            if valid:
                sql("INSERT INTO wallet_entries(id,source_kind,source_ref,leg,user_row_id,userid,delta_toman,balance_before,balance_after,actor_userid,created_at)"
                    f" VALUES({debit},'service_debit','{op}',0,{rowid},112,-100,1000,900,0,NOW(6)),"
                    f"({refund},'service_refund','{op}',0,{rowid},112,{amount},900,{900+amount},9001,NOW(6))", "sample_alpha_db")
            else:
                sql("INSERT INTO wallet_entries(id,source_kind,source_ref,leg,user_row_id,userid,delta_toman,balance_before,balance_after,actor_userid,created_at)"
                    f" VALUES({debit},'service_debit','{op}',0,{rowid},112,-99,1000,901,0,NOW(6))", "sample_alpha_db")
            resolution = "'refunded',9001,NOW(6),1" if valid else "NULL,NULL,NULL,0"
            sql("INSERT INTO service_operations(id,command_kind,command_ref,user_row_id,userid,kind,quote_payload,quote_sha256,"
                "price_toman,stage,debit_entry_id,refund_entry_id,created_at,updated_at,resolution_kind,resolved_by,resolved_at,cancelled_count)"
                f" VALUES({op},'checkout','{pay_id}',{rowid},112,'BUY',{payload},SHA2({payload},256),"
                f"100,'completed',{debit},{refund if valid else 'NULL'},FROM_UNIXTIME({now-6*86400}),NOW(6),{resolution})", "sample_alpha_db")
            sql("INSERT INTO pays(id,hash_id,user_id,type,plan_id,server_id,price,request_date,state,checkout_operation_id)"
                f" VALUES({pay_id},'modern-{op}',112,'BUY_SUB',7,2,100,{now-6*86400},'paid_with_wallet',{op})", "sample_alpha_db")
        user("sample_beta_db",101,12)
        user("sample_beta_db",201,200)
        order("sample_beta_db",201)
        pay("sample_beta_db",201,8,250)
        user("sample_beta_db",202,400,"wallet=25")
        user("sample_beta_db",203,20)
        pay("sample_beta_db",203,5,100,state="declined")
        user("sample_beta_db",204,14,"marketing_consent=0,marketing_revision=1,marketing_changed_at=UTC_TIMESTAMP(6)")

        initial=call("status")
        assert all(x["freshness"]=="unavailable" for x in initial.values())
        bad=copy.deepcopy(cfg);bad["instances"]["alpha"]["native_root"]=str(work/"missing")
        absent=call("refresh","alpha",ok=False,custom=bad)["alpha"]
        assert absent["freshness"]=="unavailable" and absent["source_cutoff"] is None
        first=call("refresh")
        assert all(x["refresh"]=="success" for x in first.values()),first
        assert all(set(x["source"]["schema"]["tables"])==set(SOURCE_TABLES) for x in first.values()),first
        snapshots=call("lifecycle")
        segments=call("segments")
        # Simulate a last-good aggregate produced before the semantic
        # change. Keep its evidence and label it, then refresh atomically.
        assert snapshots["alpha"]["snapshot_semantics_current"] is True
        sql("UPDATE growth_instance_state SET good_result=JSON_SET(good_result,'$.snapshot_semantics','native_completed_legacy_sales_v2') WHERE instance_key='alpha'","growth_fixture")
        retained=call("lifecycle","alpha")["alpha"]
        assert retained["freshness"]=="last_good_previous_semantics" and not retained["snapshot_semantics_current"]
        assert retained["lifecycle"]==snapshots["alpha"]["lifecycle"]
        sql("UPDATE growth_instance_state SET good_result=JSON_REMOVE(good_result,'$.snapshot_semantics') WHERE instance_key='alpha'","growth_fixture")
        old=call("lifecycle","alpha")["alpha"]
        assert old["freshness"]=="last_good_previous_semantics" and old["snapshot_semantics_current"] is False
        assert old["lifecycle"]==snapshots["alpha"]["lifecycle"]
        call("refresh","alpha")
        snapshots=call("lifecycle")
        assert snapshots["alpha"]["snapshot_semantics_current"] is True

        alpha=snapshots["alpha"]["lifecycle"]
        beta=snapshots["beta"]["lifecycle"]
        assert (alpha["inventory"]["users"],beta["inventory"]["users"])==(12,5),(alpha,beta)
        assert alpha["cohorts"]["never_paid_abandoned30"]["users"]==1
        assert alpha["cohorts"]["current_paid_history"]["history_spend_toman"]==130
        assert alpha["cohorts"]["paid_recent_no_valid"]["history_spend_toman"]==175
        assert alpha["cohorts"]["paid_recent_no_valid"]["unknown_native_sale_events"]==1
        assert alpha["totals"]["unknown_native_sale_accounts"]==1
        assert alpha["cohorts"]["repeat_lapsed_38_91"]["history_spend_toman"]==200
        assert alpha["cohorts"]["paid_recent_no_valid"]["paid_history"]==2
        assert alpha["never_paid_registration_age"]["unknown"]==1
        assert alpha["cohorts"]["not_marketing_reachable"]["blocked_paid_no_valid"]==1
        assert beta["cohorts"]["never_paid_legacy_failed30"]["users"]==1
        assert beta["never_paid_registration_age"]["366+"]==1
        assert segments["alpha"]["segments"]["active_paid"]=={"matched":1,"permitted_by_local_flags":1}
        assert set(segments["alpha"]["segments"])=={
            "new_never_paid_3_30","abandoned_first_buy_30","repeat_lapsed_38_91_proxy",
            "older_paid_lapsed_over91","active_paid","expiring_7","active_volume_buyers_90",
            "active_time_buyers_90","verified_trial_no_purchase"}
        assert segments["alpha"]["segments"]["new_never_paid_3_30"]=={"matched":2,"permitted_by_local_flags":2}
        assert segments["alpha"]["segments"]["abandoned_first_buy_30"]=={"matched":1,"permitted_by_local_flags":1}
        assert segments["alpha"]["segments"]["repeat_lapsed_38_91_proxy"]=={"matched":1,"permitted_by_local_flags":1}
        assert segments["beta"]["segments"]["new_never_paid_3_30"]=={"matched":3,"permitted_by_local_flags":2}

        # Compare the shared runner to each legacy, independently executable
        # generator at precisely the published cutoff, without editing the
        # old scripts or substituting fixture semantics.
        for key,db in (("alpha","sample_alpha_db"),("beta","sample_beta_db")):
            cutoff=snapshots[key]["source_cutoff"]
            e=dict(env,ACH_ANALYTICS_ASOF=str(cutoff))
            for generator in ("generate_lifecycle_review_sql.php","generate_native_segment_preview.php"):
                q=subprocess.run(["php",str(ROOT/"scripts"/generator)],cwd=native,env=e,check=True,capture_output=True).stdout
                result=subprocess.run(cli+[db],input=q,env=env,check=True,capture_output=True).stdout.decode().splitlines()
                if generator.startswith("generate_lifecycle"):
                    columns=result[0].split("\t")
                    for line in result[1:]:
                        record=dict(zip(columns,line.split("\t")))
                        cohort=record.pop("cohort")
                        assert all(snapshots[key]["lifecycle"]["cohorts"][cohort][k]==int(v)
                                   for k,v in record.items()),(key,record)
                else:
                    for line in result:
                        if line.startswith("segment\t"):continue
                        name,matched,local=line.split("\t")
                        assert segments[key]["segments"][name]=={"matched":int(matched),"permitted_by_local_flags":0 if local=="NULL" else int(local)}
        print("PASS lifecycle inventory, age, legacy/ledger/refund and native segment parity for Alpha/Beta")

        # Commercial signals require a commercial order even with retained
        # spend. This source has no grant on group trial claims.
        sql("REVOKE SELECT ON sample_alpha_db.trial_claims FROM 'sample_alpha_db_reader'@'localhost'")
        for table in ("discounts","customer_segments"):
            sql(f"GRANT SELECT ON sample_alpha_db.{table} TO 'sample_alpha_db_reader'@'localhost'")
        def opportunities():
            single=dict(cfg,instances=dict(alpha=cfg["instances"]["alpha"]))
            return call("opportunities","alpha",custom=single)["alpha"]["opportunity_signals"]
        paid=opportunities()
        sql("UPDATE orders_list SET amount=0 WHERE userid=103","sample_alpha_db")
        unproven=opportunities()
        for key in ("C1_current_expiring7_no_auto","D1_current_paid_volume90","D1_current_paid_time90"):
            assert paid[key]["accounts"]==unproven[key]["accounts"]+1,key
        call("refresh","alpha")
        observed=call("lifecycle","alpha")["alpha"]["lifecycle"]["totals"]
        for key in ("expiring7_no_auto","current_volume90","current_time90"):
            assert observed[key]+1==alpha["totals"][key],key
        assert observed["paid_no_valid"]==alpha["totals"]["paid_no_valid"]
        sql("UPDATE orders_list SET amount=100 WHERE userid=103","sample_alpha_db")
        call("refresh","alpha")
        sql("GRANT SELECT ON sample_alpha_db.trial_claims TO 'sample_alpha_db_reader'@'localhost'")
        for table in ("discounts","customer_segments"):
            sql(f"REVOKE SELECT ON sample_alpha_db.{table} FROM 'sample_alpha_db_reader'@'localhost'")
        print("PASS pre-coverage snapshot freshness and paid expiry/add-on signals without trial grants",flush=True)

        # Adding a third source needs only a config record. Empty is measured,
        # not treated as a failed extraction or unavailable snapshot.
        cfg["instances"]["third"]=instance("third_bot","Third")
        assert call("status","third")["third"]["last_attempt"]=="not_refreshed"
        call("refresh","third")
        empty=call("lifecycle","third")["third"]["lifecycle"]
        assert empty["inventory"]["users"]==0 and empty["cohorts"]=={}
        assert empty["totals"].keys()==alpha["totals"].keys() and not any(empty["totals"].values())
        assert all(v=={"matched":0,"permitted_by_local_flags":0} for v in call("segments","third")["third"]["segments"].values())
        user("third_bot",101,12)
        call("refresh","third")
        assert call("lifecycle","third")["third"]["lifecycle"]["inventory"]["users"]==1
        assert call("lifecycle","alpha")["alpha"]["lifecycle"]==alpha
        # Old installation settings must neither override the release nor block upgrades.
        cfg["instances"]["third"]["qualified_native_sha256"]="obsolete"
        assert call("refresh","third")["third"]["source"]["native_reference"]=="release_reference_unavailable"
        # For a Stable source, exercise the actual packaged code against the
        # cached snapshot and a changed reference in the isolated package.
        tag=subprocess.run(["git","describe","--tags","--exact-match","--match","v[0-9]*"],
                           cwd=native,capture_output=True,text=True)
        if tag.returncode==0 and re.fullmatch(r"v[0-9]+\.[0-9]+\.[0-9]+",tag.stdout.strip()):
            import zipfile
            sys.path.insert(0,str(ROOT/"scripts"))
            from build_release import build
            assets=work/"ref-assets"
            manifest=build("v0.1.0","HEAD",assets,native=native)
            app=work/"ref-app"
            with zipfile.ZipFile(assets/manifest["archive"]["name"]) as archive:
                archive.extractall(app)
            ref=app/"src/native_reference.json"
            evidence=json.loads(ref.read_bytes())
            assert manifest["qualified_native_commits"]==[evidence["commit"]]
            assert evidence["digests"]["lifecycle"]==first["alpha"]["source"]["native"]["sha256"]
            def reference():
                raw=subprocess.check_output(["php",str(app/"scripts/growth.php"),str(config),"status","third"],env=env)
                return json.loads(raw)["instances"]["third"]["source"]["native_reference"]
            assert reference()=="matches_release_reference"
            evidence["digests"]["lifecycle"]="0"*64
            ref.write_text(json.dumps(evidence))
            assert reference()=="changed_from_release_reference"
            ref.write_text("{")
            assert reference()=="release_reference_unavailable"
            ref.unlink()
            assert reference()=="release_reference_unavailable"
            print("RELEASE_REFERENCE_PASS cached snapshot, stale setting, match, drift, malformed and missing evidence")
        cfg["instances"]["third"].pop("qualified_native_sha256")
        print("PASS configuration-only third instance, empty source, repeated refresh and isolation")

        # The shared account is a supported deployment option, not a
        # relaxation of the analytical read-only source behavior. All databases
        # below are disposable synthetic fixture schemas.
        sql("CREATE USER 'crm_shared'@'localhost' IDENTIFIED BY 'fixture-only'; "
            "GRANT ALL PRIVILEGES ON growth_fixture.* TO 'crm_shared'@'localhost'")
        for db in dbs:
            sql(f"GRANT SELECT,INSERT,UPDATE,DELETE ON {db}.* TO 'crm_shared'@'localhost'")
        shared=copy.deepcopy(cfg)
        shared["analytics"]=connection("growth_fixture","crm_shared")
        for i in shared["instances"].values():
            i["source"]["user"]="crm_shared"
        # Show the account really is writable in an ordinary transaction;
        # roll back the synthetic row change before testing refresh.
        client=cli[:-2]+["-ucrm_shared","-pfixture-only","sample_alpha_db"]
        changed=subprocess.run(client+["-e","START TRANSACTION; UPDATE users SET wallet=51 WHERE userid=101; "
                         "SELECT wallet FROM users WHERE userid=101; ROLLBACK;"],
                         env=env,check=True,capture_output=True,text=True)
        assert changed.stdout.splitlines()[-1]=="51",changed.stdout
        assert sql("SELECT wallet FROM users WHERE userid=101","sample_alpha_db").strip()=="50"
        # Compare every source table's synthetic contents and schema, before
        # and after real all-instance refresh and result readback.
        def source_dump():
            return subprocess.run(["mariadb-dump","--no-defaults","--protocol=SOCKET",
                "--socket="+str(work/"mysql.sock"),"-uroot","--single-transaction","--skip-dump-date",
                "--skip-comments","--order-by-primary","--databases",*dbs],
                env=env,check=True,capture_output=True,timeout=30).stdout
        before_shared=source_dump()
        shared_result=call("refresh",custom=shared)
        assert all(x["refresh"]=="success" for x in shared_result.values()),shared_result
        assert {k:call("lifecycle",k,custom=shared)[k]["lifecycle"]["inventory"]["users"]
                for k in shared["instances"]}=={"alpha":12,"beta":5,"third":1}
        assert call("lifecycle","alpha",custom=shared)["alpha"]["lifecycle"]==alpha
        assert call("lifecycle","beta",custom=shared)["beta"]["lifecycle"]==beta
        assert call("segments","alpha",custom=shared)["alpha"]["segments"]==segments["alpha"]["segments"]
        assert source_dump()==before_shared, "shared-account refresh modified source schema/data"
        # Never repurpose the independently owned analytics schema as a bot
        # source even when using a common login.
        bad=copy.deepcopy(shared)
        bad["instances"]["alpha"]["source"]=shared["analytics"]
        assert call("refresh","alpha",ok=False,custom=bad)["alpha"]["error"]["code"]=="analytics_source_schema_not_distinct"
        assert source_dump()==before_shared
        print("PASS shared write-capable account, independent schemas, unchanged source contents, same-schema rejection")

        # A malformed registration must not stop other instances from
        # independently refreshing; the previous stored result is preserved.
        bad=copy.deepcopy(cfg);del bad["instances"]["third"]["source"]["user"]
        partial=call("refresh",ok=False,custom=bad)
        assert partial["third"]["error"]["stage"]=="instance_config" and partial["alpha"]["refresh"]=="success"
        assert call("lifecycle","third")["third"]["lifecycle"]["inventory"]["users"]==1
        before=call("lifecycle","alpha")["alpha"]
        bad=copy.deepcopy(cfg);bad["instances"]["alpha"]["native_root"]=str(work/"missing")
        failed=call("refresh",ok=False,custom=bad)
        assert failed["alpha"]["last_attempt"]=="failed" and failed["beta"]["refresh"]=="success"
        assert failed["alpha"]["refresh_error"]["code"]=="native_source_unavailable"
        last=call("lifecycle","alpha")["alpha"]
        assert last["source_cutoff"]==before["source_cutoff"] and last["lifecycle"]==before["lifecycle"]
        assert last["freshness"]=="last_good_after_failed"
        bad=copy.deepcopy(cfg);bad["instances"]["alpha"]["source"]["password"]="wrong"
        failed=call("refresh","alpha",ok=False,custom=bad)["alpha"]
        assert failed["refresh_error"]["stage"]=="source_connect" and failed["source_cutoff"]==before["source_cutoff"]
        # Incompatible schema: damage only the owned synthetic third DB.
        third=call("lifecycle","third")["third"]
        sql("ALTER TABLE users CHANGE wallet wallet_incompatible INT NOT NULL DEFAULT 0","third_bot")
        failed=call("refresh","third",ok=False)["third"]
        assert failed["refresh_error"]["stage"]=="lifecycle" and failed["source_cutoff"]==third["source_cutoff"],failed
        sql("ALTER TABLE users CHANGE wallet_incompatible wallet INT NOT NULL DEFAULT 0","third_bot")
        call("refresh","third")
        # A rejected publication must keep the last good payload and
        # record failure rather than leave partial new analytical state.
        before_publish=call("lifecycle","third")["third"]
        trigger = ("DELIMITER //\nCREATE TRIGGER reject_publish BEFORE UPDATE ON growth_instance_state FOR EACH ROW "
                   "BEGIN IF NEW.attempt_status='success' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='synthetic publication failure'; END IF; END//\nDELIMITER ;\n")
        subprocess.run(cli+["growth_fixture"],input=trigger.encode(),env=env,check=True,capture_output=True)
        failed=call("refresh","third",ok=False)["third"]
        assert failed["refresh_error"]["stage"]=="publish_result" and failed["last_attempt"]=="failed",failed
        retained=call("lifecycle","third")["third"]
        assert retained["source_cutoff"]==before_publish["source_cutoff"] and retained["lifecycle"]==before_publish["lifecycle"]
        sql("DROP TRIGGER reject_publish","growth_fixture")
        call("refresh","third")
        # Concurrent refresh of the same key must not overwrite an active
        # attempt or the last good payload. This lock is fixture-owned.
        lock_expr="CONCAT('ach-growth:',SHA2(CONCAT(DATABASE(),':','alpha'),256))"
        lock_proc=subprocess.Popen(cli+["growth_fixture","-e",f"SELECT GET_LOCK({lock_expr},0); SELECT SLEEP(4)"],
                                   env=env,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
        try:
            for _ in range(50):
                if sql(f"SELECT IS_FREE_LOCK({lock_expr})","growth_fixture").strip()=="0": break
                time.sleep(.05)
            else: raise AssertionError("fixture lock not acquired")
            busy=call("refresh","alpha",ok=False)["alpha"]
            assert busy["refresh"]=="busy" and busy["source_cutoff"]==before["source_cutoff"],busy
        finally:
            try: lock_proc.wait(timeout=8)
            except subprocess.TimeoutExpired:
                lock_proc.terminate()
                lock_proc.wait(timeout=5)
        for _ in range(50):
            if sql(f"SELECT IS_FREE_LOCK({lock_expr})","growth_fixture").strip()=="1": break
            time.sleep(.05)
        else: raise AssertionError("fixture lock not released")
        # Identity mismatch must not display the old source as this instance.
        bad=copy.deepcopy(cfg);bad["instances"]["alpha"]["source"]=cfg["instances"]["third"]["source"]
        status=call("status","alpha",custom=bad)["alpha"]
        assert status["source_cutoff"] is None and status["previous_source_result_retained"]
        # Interrupted attempt retains old result; stale age is explicit.
        sql("UPDATE growth_instance_state SET attempt_status='running',attempt_finished=NULL WHERE instance_key='alpha'","growth_fixture")
        status=call("status","alpha")["alpha"]
        assert status["last_attempt"]=="interrupted" and status["freshness"]=="last_good_after_interrupted"
        call("refresh","alpha")
        sql("UPDATE growth_instance_state SET good_result=JSON_SET(good_result,'$.source_cutoff',good_cutoff-10),good_cutoff=good_cutoff-10 WHERE instance_key='alpha'","growth_fixture")
        cfg["instances"]["alpha"]["fresh_for_seconds"]=1
        assert call("status","alpha")["alpha"]["freshness"]=="stale"
        call("refresh","alpha")
        # Analytics outage must not report successful refresh or a zero result.
        bad=copy.deepcopy(cfg);bad["analytics"]["password"]="wrong"
        assert call("refresh",ok=False,custom=bad)["alpha"]["freshness"]=="unverified"
        # SELECT-only source credentials reject writes and cannot access other
        # instances or analytics state. Writer cannot access source tables.
        for user_,db,q in (("sample_alpha_db_reader","sample_alpha_db","UPDATE users SET wallet=0"),
                           ("sample_alpha_db_reader","sample_beta_db","SELECT COUNT(*) FROM users"),
                           ("growth_writer","sample_alpha_db","SELECT COUNT(*) FROM users")):
            p=subprocess.run(cli[:-2]+["-u"+user_,"-pfixture-only",db,"-e",q],env=env,capture_output=True)
            assert p.returncode!=0
        assert sql("SELECT COUNT(*) FROM users WHERE userid=101 AND wallet=50","sample_alpha_db").strip()=="1"
        print("PASS partial source/DB/schema failure, last-good, interrupted recovery, freshness and grants")
        print("NATIVE_SERVER",first["alpha"]["source"]["server_version"])
        print("NATIVE_FINGERPRINT",first["alpha"]["source"]["native"]["sha256"])
        print("REFERENCED_TABLES",",".join(first["alpha"]["source"]["schema"]["tables"]))
        from qualify_growth_planning import qualify_planning
        policy=qualify_planning(cfg,call,sql,user,pay,order,source_dump,policy_op,config)
        from qualify_growth_economics import qualify_economics
        economics=qualify_economics(cfg,call,sql,source_dump,policy_op,policy,config)
        # Backup and recovery use only the independently owned analytical
        # schema. No source database is copied or modified.
        archived=copy.deepcopy(policy)
        archived["reservations"].append(dict(campaign_id="historical-fixture",instance="alpha",
                                             treatment=[987654],control=[987655]))
        policy_op("import",archived)
        policy_op("import",policy)
        before_policy=policy_op("status")["planning_policy"]
        before_economics=economic_command(config,"status")["economic_scenarios"]
        assert sql("SELECT COUNT(*) FROM growth_campaign_reservation WHERE is_protected=0","growth_fixture").strip()=="1"
        from qualify_growth_measurements import measurement_command
        binding=dict(campaign_id="historical-fixture",instance="alpha",db=cfg["instances"]["alpha"]["source"]["database"],
                     start=now-86400,admission_days=14,primary_endpoint="unique_positive_completed_buy_or_renew",
                     scope_server_ids=None,binding="manual",rule_id=901,broadcast_id=902)
        before_measurements=measurement_command(config,"import",dict(format_version=1,measurements=[binding]))["measurement_registry"]
        assert before_measurements["registered_count"]==1
        from qualify_growth_journeys import journey_command
        before_journeys=journey_command(config,"import",dict(format_version=1,journeys=[
            dict(campaign_id="historical-fixture",instance="alpha",original_broadcast_id=902,rule_id=901,
                 occurrences=[dict(broadcast_id=903,role="reminder")])]))["journey_registry"]
        assert before_journeys["supplemental_occurrences"]==1
        from qualify_growth_review import qualify_review
        qualify_review(cfg,call,sql,source_dump,work,now,cli,env)
        before_review=call("review_status","alpha")["alpha"]
        before_restore=call("lifecycle","alpha")["alpha"]
        dump=subprocess.run(["mariadb-dump","--no-defaults","--protocol=SOCKET","--socket="+str(work/"mysql.sock"),
                             "-uroot","--single-transaction","growth_fixture"],env=env,check=True,capture_output=True,timeout=30).stdout
        sql("CREATE DATABASE growth_restore CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci")
        subprocess.run(cli+["growth_restore"],input=dump,env=env,check=True,capture_output=True,timeout=30)
        sql("CREATE USER 'restore_writer'@'localhost' IDENTIFIED BY 'fixture-only'; "
            "GRANT SELECT,INSERT,UPDATE ON growth_restore.growth_instance_state TO 'restore_writer'@'localhost'")
        sql("GRANT SELECT,INSERT,UPDATE ON growth_restore.growth_review_state TO 'restore_writer'@'localhost'")
        for table in ("growth_planning_state","growth_campaign_reservation","growth_campaign_arm",
                      "growth_planning_test_account","growth_planning_proposal","growth_economic_scenario","growth_economic_arm","growth_campaign_measurement","growth_campaign_journey"):
            sql(f"GRANT SELECT ON growth_restore.{table} TO 'restore_writer'@'localhost'")
        restored=copy.deepcopy(cfg);restored["analytics"]=connection("growth_restore","restore_writer")
        config.write_text(json.dumps(restored))
        assert policy_command(config,"status")["planning_policy"]==before_policy
        assert economic_command(config,"status")["economic_scenarios"]==before_economics
        assert measurement_command(config,"status")["measurement_registry"]==before_measurements
        assert journey_command(config,"status")["journey_registry"]==before_journeys
        for table in ("growth_campaign_reservation","growth_campaign_arm","growth_planning_state",
                      "growth_planning_test_account","growth_planning_proposal","growth_economic_scenario","growth_economic_arm","growth_campaign_measurement","growth_campaign_journey"):
            query="SELECT * FROM "+table+" ORDER BY "+("1" if table=="growth_planning_test_account" else "1,2")
            assert sql(query,"growth_restore")==sql(query,"growth_fixture"),table
        after_restore=call("lifecycle","alpha",custom=restored)["alpha"]
        assert before_restore["source_cutoff"]==after_restore["source_cutoff"] and before_restore["lifecycle"]==after_restore["lifecycle"]
        after_review=call("review_status","alpha",custom=restored)["alpha"]
        assert after_review["review_report"]==before_review["review_report"]
        assert after_review["last_success_at"]==before_review["last_success_at"]
        call("review","alpha",custom=restored)
        call("refresh","alpha",custom=restored)
        print("PASS analytics-only backup and restore including current policy, archived arms, economics, measurements, journey registry, readback and refresh")
        if api:
            from qualify_growth_api import qualify_api
            qualify_api(work,env,cfg,call,source_dump,policy,sql)
        if scale:
            sql("INSERT INTO server_plans(id,catid,server_id,title,duration_seconds,volume_bytes,price,descr,active,date)"
                " VALUES(7,1,2,'synthetic',2678400,1024,100,'synthetic',1,'synthetic')", "third_bot")
            sql(f"INSERT INTO users(userid,name,username,date,step{uc}) "
                f"SELECT 100000+seq,'synthetic','synthetic',{now}-(seq%500)*86400,"
                f"IF(seq%7=0,'Bot_Blocked','none'){uv} FROM seq_1_to_40000","third_bot")
            sql("INSERT INTO pays(hash_id,user_id,type,plan_id,server_id,price,request_date,state) "
                f"SELECT CONCAT('scale-',seq),100000+seq,'BUY_SUB',7,2,100,{now}-(seq%400)*86400,"
                "'approved' FROM seq_1_to_20000","third_bot")
            started=time.monotonic()
            call("refresh","third")
            elapsed=time.monotonic()-started
            size=call("lifecycle","third")["third"]["lifecycle"]["inventory"]["users"]
            assert size==40001
            print(f"PASS synthetic scale: {size} accounts, 20000 retained legacy sales, refresh {elapsed:.2f}s (not production load proof)")
            started=time.monotonic()
            scale_policy=copy.deepcopy(policy)
            scale_policy["proposals"].append(dict(id="third-scale",instance="third",behaviors=["single"],
                min_elapsed_days_exclusive=350,max_elapsed_days_inclusive=365))
            policy_op("import",scale_policy)
            plan=call("planning","third")["third"]
            proposal=plan["proposals"][0]
            assert proposal["local_core"]>500 and proposal["core_with_complete_configured_checks"]==proposal["local_core"],proposal
            assert plan["inventory"]["users"]==size and sum(p["users"] for p in plan["profiles"])==size
            print(f"PASS planning synthetic scale: {size} accounts, {time.monotonic()-started:.2f}s (not production load proof)")
            # Exercise the exact private export against the same large
            # native profile and peer batches, not just a pure split.
            scale_spec=work/"scale-allocation-request.json"
            scale_output=work/"scale-allocation-preview.json"
            scale_spec.write_text(json.dumps({"format_version":1,"splits":[{
                "proposal_id":"third-scale","seed":"synthetic-scale","treatment_basis_points":7000}]}))
            scale_spec.chmod(0o600)
            config.write_text(json.dumps(cfg))
            started=time.monotonic()
            result=subprocess.run(["php",str(ROOT/"scripts/prepare_allocation.php"),
                str(config),str(scale_spec),str(scale_output)],env=env,text=True,capture_output=True,timeout=120)
            assert result.returncode==0,result.stderr+result.stdout
            summary=json.loads(result.stdout)
            draft=json.loads(scale_output.read_bytes())["proposals"][0]
            t=draft["arms"]["treatment"];c=draft["arms"]["control"]
            assert len(t)+len(c)==proposal["core_with_complete_configured_checks"] and not set(t)&set(c)
            assert len(set(t+c))==len(t)+len(c) and len(t)>0 and len(c)>0
            assert summary["proposals"][0]["candidates"]==len(t)+len(c)
            assert scale_output.stat().st_mode&0o777==0o600 and '"arms"' not in result.stdout
            print(f"PASS allocation synthetic scale: {len(t)+len(c)} exact candidates, {time.monotonic()-started:.2f}s (not production load proof)")
            m=copy.deepcopy(economics["scenarios"][0])
            m.update(id="synthetic-scale-economics",instance="third",proposal_id="third-scale",
                     treatment_basis_points=7000,catalogue_price_toman=100)
            economic_command(config,"import",dict(format_version=1,scenarios=[m]))
            started=time.monotonic()
            opportunity=call("opportunities","third")["third"]
            e=opportunity["economic_scenarios"][0]
            assert opportunity["inventory"]["users"]==size
            assert (e["population"],e["treatment"],e["control"])==(len(t)+len(c),len(t),len(c))
            assert e["catalogue"]["price_reference_status"]=="matches_reference"
            print(f"PASS opportunity/economics synthetic scale: {size} accounts and {e['population']} exact proposal candidates, {time.monotonic()-started:.2f}s (not production load proof)")
            started=time.monotonic()
            intelligence=call("intelligence","third",options=["--days=7,30,90,180,365,720"])["third"]
            assert intelligence["inventory"]["users"]==size
            assert intelligence["intelligence"]["data_quality"]["inventory_accounts"]==size
            assert all([w["days"] for w in r["windows"]]==[7,30,90,180,365,720] for r in intelligence["intelligence"]["registration_cohorts"])
            print(f"PASS intelligence synthetic scale: {size} accounts, 6 selected horizons, {time.monotonic()-started:.2f}s (not production load proof)")
        from qualify_growth_intelligence import qualify_intelligence
        qualify_intelligence(cfg,call,sql,cli,env,native,SOURCE_TABLES,api=api)
        from qualify_growth_customers import qualify_customers
        qualify_customers(cfg,call,sql,cli,env,native,SOURCE_TABLES+CUSTOMER_TABLES,work,api=api,scale=scale)
        print("GROWTH_NATIVE_PASS",native, "three independent source schemas, private analytics state")


if __name__=="__main__":
    if len(sys.argv)<2 or set(sys.argv[2:])-{"--scale","--api","--intelligence-only","--customers-only"}:raise SystemExit(__doc__)
    if "--scale" in sys.argv[2:] and "--intelligence-only" in sys.argv[2:]:raise SystemExit("Use --scale with the full suite.")
    if "--customers-only" in sys.argv[2:] and "--intelligence-only" in sys.argv[2:]:raise SystemExit("Select one focused suite.")
    qualify(Path(sys.argv[1]).resolve(),customers_only="--customers-only" in sys.argv[2:],scale="--scale" in sys.argv[2:],api="--api" in sys.argv[2:],intelligence_only="--intelligence-only" in sys.argv[2:])
