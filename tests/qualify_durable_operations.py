"""Durable typed intent and migration qualification in the owned Native fixture."""
import copy
import json
import pathlib
import shutil
import subprocess
import uuid
import time
from concurrent.futures import ThreadPoolExecutor
from qualify_growth_api import fpm, configure_principal, TOKEN
from native_fixture import optional_insert_fields

ROOT=pathlib.Path(__file__).resolve().parents[1]
CRM="growth_coord_fixture"
BASE="25d5c60fae2dbd9436538eaeaec999db1f16a380"
SECOND="fixture-handoff-client"
DENIED="fixture-different-actor"
READ="fixture-durable-reader"

def qualify_migration(work,env,payload,sql,source_digest,peer_digest):
    # Exact historical source schema, not a reconstruction from new DDL.
    before=source_digest(),peer_digest()
    historical=subprocess.check_output(["git","show",BASE+":database/schema.sql"],cwd=ROOT)
    cli=["mariadb","--no-defaults","--protocol=SOCKET","--socket="+str(work/"mysql.sock"),"-uroot"]
    sql("CREATE DATABASE durable_predecessor CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; "
        "CREATE DATABASE durable_fresh CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; "
        "GRANT ALL ON durable_predecessor.* TO 'coord_fixture'@'localhost'; "
        "GRANT ALL ON durable_fresh.* TO 'coord_fixture'@'localhost'",CRM)
    subprocess.run(cli+["durable_predecessor"],input=historical,env=env,check=True,capture_output=True)
    subprocess.run(cli+["durable_fresh"],input=(ROOT/"database/schema.sql").read_bytes(),env=env,check=True,capture_output=True)
    # Retain a completed and a historically unresolved row with original data.
    for idx,complete in enumerate((True,False),1):
        oid=str(idx)*32
        result="'{\"kind\":\"segment\",\"id\":7}'" if complete else "NULL"
        finished="UTC_TIMESTAMP(6)" if complete else "NULL"
        sql(f"""INSERT INTO growth_operation(operation_id,instance_key,source_id,actor_id,actor_row_id,
            mode,operation_action,result_kind,request_sha256,approval_sha256,preview_evidence,request_payload,result,completed_at)
            VALUES('{oid}','fixture',REPEAT('a',64),9002,1,'segment','apply','segment',REPEAT('b',64),REPEAT('c',64),
            '{{"observed_at":123}}','{{"operation":"execute"}}',{result},{finished})""","durable_predecessor")
    # sql_command uses --skip-column-names in some Native revisions; use explicit
    # stable fields instead of relying on client header configuration.
    old_columns="operation_id,instance_key,source_id,actor_id,actor_row_id,domain,mode,operation_action,result_kind,request_sha256,approval_sha256,preview_evidence,request_payload,result,created_at,completed_at"
    retained=sql(f"SELECT {old_columns} FROM growth_operation ORDER BY operation_id","durable_predecessor")
    cfg=copy.deepcopy(payload["crm"])
    runtime=work/"migration-runtime";runtime.mkdir()
    shutil.copytree(ROOT/"src",runtime/"src")
    (runtime/"scripts").mkdir();shutil.copy2(ROOT/"scripts/migrate.php",runtime/"scripts/migrate.php")
    (runtime/"config").mkdir(mode=0o700)
    config=runtime/"config/config.json"
    def command(schema,action,ok=True):
        cfg["analytics"]["database"]=schema
        config.write_text(json.dumps(cfg));config.chmod(0o600)
        p=subprocess.run(["php",str(runtime/"scripts/migrate.php"),str(config),action],env=env,capture_output=True,text=True,timeout=45)
        result=json.loads(p.stdout)
        assert (p.returncode==0)==ok and result["ok"]==ok,(result,p.stderr)
        return result
    initial=command("durable_predecessor","status")["migrations"]["0001_durable_intent"]
    assert initial["state"]=="pending" and initial["pending_attempt_table"]
    # Simulate interrupted additive DDL before the ledger marks completion.
    sql("ALTER TABLE growth_operation MODIFY approval_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL; "
        "ALTER TABLE growth_operation ADD COLUMN intent_state ENUM('prepared','ready','admitted','review_required','failed','cancelled') NULL","durable_predecessor")
    partial=command("durable_predecessor","status")["migrations"]["0001_durable_intent"]
    assert len(partial["pending_columns"])==len(initial["pending_columns"])-2
    plan_schema=(ROOT/"database/schema.sql").read_text()
    plan_parent=plan_schema.split("CREATE TABLE IF NOT EXISTS growth_operation_plan (",1)[1].split(") ENGINE=InnoDB;",1)[0]
    sql("CREATE TABLE IF NOT EXISTS growth_operation_plan ("+plan_parent+") ENGINE=InnoDB;","durable_predecessor")
    pending_plan=command("durable_predecessor","status")["migrations"]["0002_durable_plan"]
    assert pending_plan["pending_tables"]==["growth_operation_plan_step"],pending_plan
    sql("ALTER TABLE growth_operation MODIFY actor_id BIGINT NULL","durable_predecessor")
    pending_local=command("durable_predecessor","status")["migrations"]["0003_local_intent"]
    assert pending_local["pending_columns"]==["actor_row_id"],pending_local
    applied=command("durable_predecessor","apply")
    assert applied["migrations"]["0001_durable_intent"]["state"]=="applied",applied
    assert applied["migrations"]["0002_durable_plan"]["state"]=="applied",applied
    assert applied["migrations"]["0003_local_intent"]["state"]=="applied",applied
    assert applied["migrations"]["0004_reward_cost"]["state"]=="applied",applied
    # Exact immutable 0001 digest verified against the previous implementation.
    assert applied['migrations']['0001_durable_intent']['sha256']=='51244feb8bb02068a234090f67ca1fc076dc9bcaaa131efacb144b6f3f480cea'

    assert command("durable_predecessor","apply")==applied
    assert retained==sql(f"SELECT {old_columns} FROM growth_operation ORDER BY operation_id","durable_predecessor")
    assert sql("SELECT COUNT(*) FROM growth_operation WHERE intent_state IS NULL","durable_predecessor").strip()=="2"
    fresh=command("durable_fresh","apply")["migrations"]["0001_durable_intent"]
    assert fresh["state"]=="applied" and fresh["sha256"]==applied["migrations"]["0001_durable_intent"]["sha256"]
    # Compare actual canonical DDL including JSON checks, key ordering and FK.
    for table in ("growth_operation","growth_operation_attempt","growth_schema_migration","growth_operation_plan","growth_operation_plan_step","growth_economic_arm"):
        a=sql("SHOW CREATE TABLE "+table,"durable_predecessor")
        b=sql("SHOW CREATE TABLE "+table,"durable_fresh")
        assert a==b,(table,a,b)
    assert not command(payload["source"]["database"],"apply",False)["ok"]
    if (ROOT/"scripts/update.php").exists():
        from qualify_update_adoption import qualify_update_adoption
        qualify_update_adoption(work,env,cfg,payload,sql)
    assert before==(source_digest(),peer_digest())
    print("DURABLE_MIGRATION_PASS exact predecessor rows, partial DDL, repeated apply, fresh parity, CRM-only source isolation",flush=True)

def qualify_gate(app,env,request,config):
    # The actual shared entrypoint lease is inherited by Native children.
    # All synthetic processes and markers live in the disposable app.
    code=r"""
    require $argv[1].'/src/runtime_gate.php';
    $identity=['kind'=>'fixture_maintenance','target'=>'synthetic'];
    try {growthGateMaintenance($argv[1],$identity,function()use($argv) {
        if ($argv[2]==='fail') throw new RuntimeException('fixture_gate_failure');
        echo 'MAINTENANCE_EXECUTED'.PHP_EOL;
    });}
    catch(Throwable $e) {echo $e->getMessage().PHP_EOL;exit(1);}
    """
    def maintenance(mode="ok"):
        return subprocess.run(["php","-r",code,str(app),mode],env=env,capture_output=True,text=True,timeout=30)
    # Already initialized before the FPM test starts.
    hold=r"""
    require $argv[1].'/src/runtime_gate.php';
    growthGateAdmit($argv[1]);
    $lease=$GLOBALS['growth_runtime_lease'];
    $child='require $argv[1]."/src/runtime_gate.php"; growthGateAdmit($argv[1]); echo "READY\n"; fflush(STDOUT); fgets(STDIN);';
    $proc=proc_open([PHP_BINARY,'-r',$child,$argv[1]],[0=>['pipe','r'],1=>['pipe','w'],2=>['file','/dev/null','a'],3=>$lease],
        $pipes,null,['GROWTH_ACTIVATION_FD'=>'3']);
    if (trim(fgets($pipes[1]))!=='READY') exit(4);
    fclose($lease);unset($GLOBALS['growth_runtime_lease']);
    echo 'CHILD_HOLDS_LEASE'.PHP_EOL;fflush(STDOUT);
    fgets(STDIN);
    fwrite($pipes[0],"release\n");fclose($pipes[0]);fclose($pipes[1]);
    exit(proc_close($proc));
    """
    holding=subprocess.Popen(["php","-r",hold,str(app)],env=env,stdin=subprocess.PIPE,stdout=subprocess.PIPE,text=True)
    worker=None
    try:
        assert holding.stdout.readline().strip()=="CHILD_HOLDS_LEASE"
        worker=subprocess.Popen(["php","-r",code,str(app),"ok"],env=env,stdout=subprocess.PIPE,text=True)
        marker=app/"config/.crm-runtime/activation.pending"
        for _ in range(100):
            if marker.exists():break
            time.sleep(.02)
        else:raise AssertionError("maintenance marker missing")
        assert worker.poll() is None
        denied=request("status","fixture",auth=TOKEN,status=503)
        assert denied["error"]["code"]=="runtime_maintenance_in_progress",denied
        # Replaceable implementation files must not even be parsed while
        # the stable admission wrapper is rejecting a new request.
        bodies=[app/"src/entry/api.php",app/"src/entry/planning_policy.php"]
        originals=[path.read_bytes() for path in bodies]
        try:
            for path in bodies:path.write_text("<?php syntax error !!")
            assert request("status","fixture",auth=TOKEN,status=503)["error"]["code"]=="runtime_maintenance_in_progress"
            blocked=subprocess.run(["php",str(app/"scripts/planning_policy.php"),str(config),"status"],
                                   env=env,capture_output=True,text=True,timeout=15)
            assert blocked.returncode==1 and json.loads(blocked.stdout)["error"]["code"]=="runtime_maintenance_in_progress",blocked.stderr
        finally:
            for path,original in zip(bodies,originals):path.write_bytes(original)
        p=subprocess.run(["php",str(app/"scripts/planning_policy.php"),str(config),"status"],env=env,
                         capture_output=True,text=True,timeout=15)
        assert p.returncode!=0 and json.loads(p.stdout)["error"]["code"]=="runtime_maintenance_in_progress"
        assert worker.poll() is None
        holding.stdin.write("release\n");holding.stdin.flush()
        assert holding.wait(timeout=10)==0
        assert worker.wait(timeout=10)==0 and "MAINTENANCE_EXECUTED" in worker.stdout.read()
        assert not marker.exists()
        assert request("status","fixture",auth=TOKEN)["ok"]
        failure=maintenance("fail")
        assert failure.returncode==1 and marker.exists()
        assert request("status","fixture",auth=TOKEN,status=503)["error"]["code"]=="runtime_maintenance_in_progress"
        assert maintenance().returncode==0 and not marker.exists()
        assert request("status","fixture",auth=TOKEN)["ok"]
    finally:
        if holding.poll() is None:
            try:holding.stdin.write("release\n");holding.stdin.flush();holding.wait(timeout=5)
            except Exception:holding.kill();holding.wait()
        if worker is not None and worker.poll() is None:worker.terminate();worker.wait(timeout=10)
    print("CRM_RUNTIME_GATE_PASS actual child-held lease, FPM and local writer admission, exclusive drain, retained failure and recovery",flush=True)

def qualify_durable(work,env,payload,sql,source_digest,peer_digest,native_result,source_rows_digest):
    qualify_migration(work,env,payload,sql,source_digest,peer_digest)
    app=work/"durable-app";app.mkdir()
    shutil.copy2(ROOT/"api.php",app/"api.php")
    shutil.copy2(ROOT/"owner.php",app/"owner.php")
    shutil.copytree(ROOT/"src",app/"src");shutil.copytree(ROOT/"scripts",app/"scripts")
    (app/"config").mkdir(mode=0o700)
    cfg=copy.deepcopy(payload["crm"])
    bindings={"fixture":{"actor":9002,"primary":9001},"peer":{"actor":9002,"primary":9001}}
    configure_principal(cfg,TOKEN,"preparer",("read","maintain","coordinate"),bindings)
    configure_principal(cfg,SECOND,"executor",("read","coordinate"),{"fixture":bindings["fixture"]})
    configure_principal(cfg,DENIED,"different",("read","coordinate"),{"fixture":{"actor":9001,"primary":9001}})
    configure_principal(cfg,READ,"observer",("read",),{"fixture":{}})
    config=app/"config/config.json";config.write_text(json.dumps(cfg));config.chmod(0o600)
    # Private bodies cannot be directly invoked instead of the stable
    # entrypoint; the same check precedes dispatch and database loading.
    for body in (app/"src/entry").glob("*.php"):
        direct=subprocess.run(["php",str(body)],env=env,capture_output=True,timeout=15)
        assert direct.returncode==1 and not direct.stdout and not direct.stderr,body
    init=r"require $argv[1].'/src/runtime_gate.php'; growthGateMaintenance($argv[1],['kind'=>'fixture_init'],fn()=>true);"
    subprocess.run(["php","-r",init,str(app)],env=env,check=True,capture_output=True)
    def ok(r):assert r["ok"],r;return r
    def cli(q,token=SECOND,instance="fixture"):
        p=subprocess.run(["php",str(app/"scripts/growth.php"),str(config),"operations",instance],input=json.dumps(q),
            text=True,capture_output=True,env=dict(env,GROWTH_API_TOKEN=token),timeout=90)
        r=json.loads(p.stdout)
        assert (p.returncode==0)==r["ok"],(r,p.stderr)
        assert TOKEN not in p.stdout and SECOND not in p.stdout
        return r
    with fpm(work,env,app,[i["native_root"] for i in cfg["instances"].values()]) as request:
        qualify_gate(app,env,request,config)
        def native(q,token=TOKEN):
            return request("campaign_operations","fixture",method="POST",auth=token,body=q)
        def operation(q,token=TOKEN,instance="fixture",status=200,method=None):
            m=method or ("GET" if q["action"] in ("inspect","list","plan_inspect","plan_list") else "POST")
            return request("operations",instance,method=m,auth=token,status=status,
                extra_query={"query":json.dumps(q)} if m=="GET" else None,body=q if m=="POST" else None)
        def prepare(q):
            return ok(operation({"action":"prepare","request":q}))["intent"]
        def execute_fields(intent,action="execute"):
            return dict(action=action,operation_id=intent["operation_id"],revision=intent["revision"],approval=intent["approval"])
        def inspect(intent):
            return ok(operation(dict(action="inspect",operation_id=intent["operation_id"])))["intent"]
        def segment(title):
            draft=ok(native(dict(operation="prepare",mode="segment")))["draft"]
            draft.update(title=title,definition={"kind":"users","ids":[1001]})
            return dict(operation="preview",action="apply",operation_id=uuid.uuid4().hex,draft=draft)
        caps=ok(request("capabilities",auth=TOKEN,extra_query={"query":json.dumps({"command":"operations"})}))["commands"]["operations"]
        assert caps["operation_methods"]["inspect"]=="GET" and caps["operation_methods"]["execute"]=="POST"
        before=source_digest(),peer_digest()
        q=segment("Fixture بازگشت ۱۴۰۵ 🎁")
        i=prepare(q);assert i["state"]=="ready" and i["request"]==q and i["receipt"] is None,i
        assert before==(source_digest(),peer_digest())
        assert i==prepare(q)==inspect(i)
        for filters in ({}, {"search":"بازگشت"}, {"search":"fixture"}, {"search":i["operation_id"]}):
            items=ok(operation(dict(action="list",**filters)))["items"]
            assert any(row["operation_id"]==i["operation_id"] and row["title"]==q["draft"]["title"]
                       for row in items),items
        assert i==ok(cli(dict(action="inspect",operation_id=i["operation_id"])))["intent"]
        conflict=copy.deepcopy(q);conflict["draft"]["title"]="Different"
        assert not operation(dict(action="prepare",request=conflict))["ok"]
        assert not operation(dict(action="inspect",operation_id=i["operation_id"]),token=DENIED)["ok"]
        assert operation(dict(action="inspect",operation_id=i["operation_id"]),token=READ,status=403)["error"]["code"]=="capability_not_authorized"
        assert not operation(dict(action="inspect",operation_id=i["operation_id"]),instance="peer")["ok"]
        execute=execute_fields(i)
        assert not operation(dict(execute,revision="0"*64))["ok"]
        assert not operation(dict(execute,approval="0"*64))["ok"]
        assert operation(execute,method="GET",status=405)["error"]["code"]=="method_not_allowed"
        assert not native(dict(q,operation="execute",approval=i["approval"]))["ok"]
        assert before==(source_digest(),peer_digest())
        # Two independent clients sharing actual Native actor: one commit.
        with ThreadPoolExecutor(max_workers=2) as pool:
            results=list(pool.map(lambda _:cli(execute),range(2)))
        assert any(r["ok"] for r in results),results
        final=inspect(i);assert final["state"]=="native_committed" and final["receipt"]["id"],final
        assert final["prepared_by"]["principal"]=="preparer" and final["executed_by"]["principal"]=="executor"
        assert final["executed_by"]["transport"]=="cli" and len(final["attempts"])==1,final
        after=source_digest()
        assert ok(operation(execute))["intent"]["receipt"]==final["receipt"] and source_digest()==after
        # Lost CRM receipt acknowledgement with an actual Native durable receipt.
        sql(f"UPDATE growth_operation SET result=NULL,completed_at=NULL WHERE operation_id='{i['operation_id']}'",CRM)
        assert inspect(i)["state"]=="uncertain"
        assert not operation(execute)["ok"]
        recovered=ok(operation(dict(action="reconcile",operation_id=i["operation_id"])))["intent"]
        assert recovered["receipt"]==final["receipt"] and source_digest()==after
        # Explicit cancellation cannot become executable through either path.
        c=prepare(segment("Fixture cancelled segment"))
        cancelled=ok(operation(dict(action="cancel",operation_id=c["operation_id"],revision=c["revision"])))["intent"]
        assert cancelled["state"]=="cancelled"
        assert not operation(execute_fields(c))["ok"] and source_digest()==after
        # CRM-owned record writes and receipt are atomic with the same journal row.
        reg=dict(operation="registry",action="preview",kind="proposal",record_id="durable-proposal",
                 operation_id=uuid.uuid4().hex,change="upsert",
                 record=dict(behaviors=["single"],min_elapsed_days_exclusive=776,max_elapsed_days_inclusive=778))
        ri=prepare(reg);assert ri["state"]=="ready",ri
        assert not sql("SELECT proposal_id FROM growth_planning_proposal WHERE proposal_id='durable-proposal'",CRM).strip()
        done=ok(operation(execute_fields(ri)))["intent"];assert done["state"]=="crm_committed",done
        assert sql("SELECT proposal_id FROM growth_planning_proposal WHERE proposal_id='durable-proposal'",CRM).strip()=="durable-proposal"
        # A failed local journal receipt must roll back the domain record too.
        broken=copy.deepcopy(reg);broken.update(record_id="durable-rollback",operation_id=uuid.uuid4().hex)
        # A separate rollback proposal must not overlap the allocation fixture.
        broken["record"].update(min_elapsed_days_exclusive=800,max_elapsed_days_inclusive=801)
        bi=prepare(broken)
        sql("CREATE TRIGGER fixture_durable_receipt_fail BEFORE UPDATE ON growth_operation FOR EACH ROW "
            "SET NEW.result=IF(NEW.result IS NOT NULL AND OLD.result IS NULL,'fixture_invalid_json',NEW.result)",CRM)
        try:
            fail=operation(execute_fields(bi))
            assert not fail["ok"] and fail["intent"]["state"]=="failed",fail
            assert not sql("SELECT proposal_id FROM growth_planning_proposal WHERE proposal_id='durable-rollback'",CRM).strip()
        finally:sql("DROP TRIGGER fixture_durable_receipt_fail",CRM)
        refreshed=ok(operation(dict(action="preview",operation_id=bi["operation_id"],revision=bi["revision"])))["intent"]
        assert refreshed["state"]=="ready"
        assert ok(operation(execute_fields(refreshed)))["intent"]["state"]=="crm_committed"
        # Real typed allocation uses the existing source-owned selection and
        # immutable reservation writer, never a second assignment engine.
        now=int(time.time())
        uc,uv=optional_insert_fields(sql,"users",refcode="'0'")
        for uid in (73001,73002):
            sql(f"INSERT INTO users(userid,name,username,date,first_start,marketing_consent,marketing_revision,marketing_changed_at{uc}) "
                f"VALUES ({uid},'Fixture durable','fixture','{now-900*86400}','sent',1,1,UTC_TIMESTAMP(6){uv})")
            sql(f"INSERT INTO pays(hash_id,user_id,type,plan_id,server_id,price,request_date,state) "
                f"VALUES ('durable-alloc-{uid}',{uid},'BUY_SUB',7,2,100,{now-777*86400},'approved')")
        alloc=dict(operation="allocation",action="preview",operation_id=uuid.uuid4().hex,
            proposal_id="durable-proposal",campaign_id="durable-allocation",seed="synthetic",
            treatment_basis_points=5000,measurement_end=now+86400)
        sources=source_digest(),peer_digest()
        ai=prepare(alloc);assert ai["state"]=="ready",ai
        assert ai["preview"]["after"]["allocation"]["candidates"]==2,ai
        assert not sql("SELECT campaign_id FROM growth_campaign_reservation WHERE campaign_id='durable-allocation'",CRM).strip()
        a=ok(operation(execute_fields(ai)))["intent"]
        assert a["state"]=="crm_committed" and a["receipt"]["record"]["assigned"]=={"treatment":1,"control":1},a
        assert sources==(source_digest(),peer_digest())
        # Save is a Native draft, not launch; an uncertain discarded save
        # must not be recreated by retry.
        save=segment("Fixture durable save");save["action"]="save"
        si=prepare(save);sr=ok(operation(execute_fields(si)))["intent"]
        assert sr["receipt"]["kind"]=="draft",sr
        assert "retry" not in sr["available_actions"]
        # Native receipt failure after the journal admission is uncertain;
        # only an explicit retry of the exact original authorized intent may
        # use the existing receipt-first Native execution path.
        rr=prepare(segment("Fixture durable retry"))
        before_retry=source_rows_digest()
        sql("CREATE TRIGGER fixture_durable_native_fail BEFORE UPDATE ON promotion_admin_drafts FOR EACH ROW "
            "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture_native_rollback'")
        try:
            failed_retry=operation(execute_fields(rr))
            assert not failed_retry["ok"] and failed_retry["intent"]["state"]=="uncertain",failed_retry
            assert "retry" in failed_retry["intent"]["available_actions"],failed_retry
            # The fixture itself changes trigger DDL; rolled-back inserts may
            # advance AUTO_INCREMENT. Require identical full source row data.
            assert source_rows_digest()==before_retry
        finally:sql("DROP TRIGGER fixture_durable_native_fail")
        read=operation(dict(action="reconcile",operation_id=rr["operation_id"]))
        assert not read["ok"] and read["intent"]["state"]=="uncertain"
        recovered=ok(cli(execute_fields(rr,"retry")))["intent"]
        assert recovered["state"]=="native_committed" and len(recovered["attempts"])==3,recovered
        assert recovered["executed_by"]["principal"]=="preparer"
        # Stale actual target after prepare: no silent change or replay.
        existing=ok(native(dict(operation="prepare",mode="segment",id=final["receipt"]["id"])))["draft"]
        existing["title"]="Fixture stale edit"
        stale=prepare(dict(operation="preview",action="apply",operation_id=uuid.uuid4().hex,draft=existing))
        # Use a different valid intent to change the same Native target.
        newer=copy.deepcopy(existing);newer["title"]="Fixture current edit"
        current=prepare(dict(operation="preview",action="apply",operation_id=uuid.uuid4().hex,draft=newer))
        ok(operation(execute_fields(current)))
        changed=source_digest()
        failed=operation(execute_fields(stale));assert not failed["ok"],failed
        assert failed["intent"]["state"] in ("review_required","failed") and changed==source_digest()
        # Native transition has no inferred receipt when commit is unconfirmed.
        t=prepare(dict(operation="transition",action="preview",operation_id=uuid.uuid4().hex,
            mode="segment",transition="archive",id=final["receipt"]["id"]))
        assert t["state"]=="ready",t
        tr=ok(operation(execute_fields(t)))["intent"];assert tr["state"]=="native_committed",tr
        sql(f"UPDATE growth_operation SET result=NULL,completed_at=NULL WHERE operation_id='{t['operation_id']}'",CRM)
        unknown=operation(dict(action="reconcile",operation_id=t["operation_id"]))
        assert not unknown["ok"] and unknown["intent"]["state"]=="uncertain" and "retry" not in unknown["intent"]["available_actions"],unknown
        assert not operation(execute_fields(t,"retry"))["ok"]
        # A plan is a durable typed dependency graph, not a second
        # executor. Reserve stable IDs before effects and continue via the
        # same journal under a different principal with the same Native actor.
        p1=segment("Fixture plan source segment")
        p2=dict(operation="transition",action="preview",operation_id=uuid.uuid4().hex,
                mode="segment",transition="archive",id=None)
        p3=uuid.uuid4().hex
        p4=dict(operation="registry",action="preview",kind="proposal",record_id="plan-independent",
                operation_id=uuid.uuid4().hex,change="upsert",
                record=dict(behaviors=["single"],min_elapsed_days_exclusive=1200,max_elapsed_days_inclusive=1201))
        first_id,second_id,independent_id=p1["operation_id"],p2["operation_id"],p4["operation_id"]
        plan_req=dict(action="plan_prepare",plan_id=uuid.uuid4().hex,title="Fixture dependent plan آزمایشی",steps=[
            dict(operation_id=first_id,request=p1),
            dict(operation_id=second_id,request=p2,depends_on=[first_id],bindings=[dict(from_=first_id,target="id")]),
            dict(operation_id=p3,request=None,depends_on=[second_id],missing_input="Select final CRM proposal"),
            dict(operation_id=independent_id,request=p4)])
        plan_req["steps"][1]["bindings"][0]["from"]=plan_req["steps"][1]["bindings"][0].pop("from_")
        plan_id=plan_req["plan_id"]
        def pinspect():return ok(operation(dict(action="plan_inspect",plan_id=plan_id)))["plan"]
        def pcontinue(revision,via_cli=False):
            q=dict(action="plan_continue",plan_id=plan_id,revision=revision)
            return ok(cli(q) if via_cli else operation(q))["plan"]
        def states(plan):return {step["operation_id"]:step["state"] for step in plan["steps"]}
        def pintent(plan,oid):return next(step["intent"] for step in plan["steps"] if step["operation_id"]==oid)
        unchanged=source_digest(),peer_digest()
        journal_count=sql("SELECT COUNT(*) FROM growth_operation",CRM)
        plan=ok(operation(plan_req))["plan"]
        assert plan["total_steps"]==4 and plan["completed_steps"]==0
        assert states(plan)=={first_id:"available",second_id:"dependency_pending",p3:"input_required",independent_id:"available"},plan
        assert unchanged==(source_digest(),peer_digest()) and sql("SELECT COUNT(*) FROM growth_operation",CRM)==journal_count
        assert ok(cli(dict(action="plan_inspect",plan_id=plan_id)))["plan"]==plan
        assert ok(operation(plan_req))["plan"]==plan
        assert not operation(dict(plan_req,title="different"))["ok"]
        assert not operation(dict(action="plan_inspect",plan_id=plan_id),token=DENIED)["ok"]
        assert not operation(dict(action="plan_inspect",plan_id=plan_id),instance="peer")["ok"]
        assert not operation(dict(action="prepare",request=p1))["ok"]
        assert not operation(dict(action="plan_continue",plan_id=plan_id,revision="0"*64))["ok"]
        # A future step cannot be bypassed through the historical direct
        # execution path even with an otherwise valid preview approval.
        old_preview=ok(native(p1))["preview"]
        assert not native(dict(p1,operation="execute",approval=old_preview["approval"]))["ok"]
        assert unchanged==(source_digest(),peer_digest()) and sql("SELECT COUNT(*) FROM growth_operation",CRM)==journal_count
        assert operation(dict(action="plan_inspect",plan_id=plan_id),method="POST",status=405)["error"]["code"]=="method_not_allowed"
        plan=pcontinue(plan["revision"],True)
        assert states(plan)=={first_id:"ready",second_id:"dependency_pending",p3:"input_required",independent_id:"ready"},plan
        assert unchanged==(source_digest(),peer_digest())
        first=ok(cli(execute_fields(pintent(plan,first_id))))["intent"]
        assert first["state"]=="native_committed"
        plan=pcontinue(plan["revision"])
        assert plan["completed_steps"]==1 and states(plan)[second_id]=="ready"
        second_step=pintent(plan,second_id)
        assert second_step["request"]["id"]==first["receipt"]["id"],second_step
        # Materialized dependent cannot execute while its upstream receipt
        # is lost; actual Native reconciliation restores the proof.
        sql(f"UPDATE growth_operation SET result=NULL,completed_at=NULL WHERE operation_id='{first_id}'",CRM)
        unchanged2=source_digest()
        assert states(pinspect())[second_id]=="dependency_pending"
        assert not operation(execute_fields(second_step))["ok"]
        assert source_digest()==unchanged2
        assert ok(operation(dict(action="reconcile",operation_id=first_id)))["intent"]["receipt"]==first["receipt"]
        assert ok(operation(execute_fields(second_step)))["intent"]["state"]=="native_committed"
        plan=pinspect();assert plan["completed_steps"]==2 and states(plan)[p3]=="input_required"
        supplied=dict(operation="registry",action="preview",kind="proposal",record_id="plan-supplied",
            operation_id=p3,change="upsert",record=dict(behaviors=["single"],min_elapsed_days_exclusive=1300,max_elapsed_days_inclusive=1301))
        supply=dict(action="plan_supply",plan_id=plan_id,revision=plan["revision"],operation_id=p3,request=supplied)
        assert not operation(dict(supply,revision="0"*64))["ok"]
        current=ok(operation(supply))["plan"]
        assert current["revision"]!=plan["revision"] and states(current)[p3]=="available"
        assert ok(cli(supply))["plan"]==current
        assert ok(operation(plan_req))["plan"]==current
        current=pcontinue(current["revision"])
        assert states(current)[p3]=="ready" and states(current)[independent_id]=="ready"
        for oid in (p3,independent_id):
            assert ok(cli(execute_fields(pintent(current,oid))))["intent"]["state"]=="crm_committed"
        current=pinspect();assert current["state"]=="completed" and current["completed_steps"]==4,current
        no_effect=(source_digest(),peer_digest(),sql("SELECT * FROM growth_operation ORDER BY operation_id",CRM))
        assert pcontinue(current["revision"])==current
        assert no_effect==(source_digest(),peer_digest(),sql("SELECT * FROM growth_operation ORDER BY operation_id",CRM))
        plans=ok(operation(dict(action="plan_list",limit=1)))["items"]
        assert any(row["plan_id"]==plan_id for row in plans)
        completed=ok(operation(dict(action="plan_list",state="completed",search="آزمایشی")))["items"]
        assert any(row["plan_id"]==plan_id and row["state"]=="completed" and row["completed_steps"]==row["total_steps"] for row in completed),completed
        assert not ok(operation(dict(action="plan_list",state="in_progress",search=plan_id)))["items"]
        assert not operation(dict(action="plan_list",state="invalid"))["ok"]
        assert not ok(operation(dict(action="plan_list"),instance="peer"))["items"]
        print("DURABLE_PLAN_PASS reserved identities, no-effect preparation, typed receipt resolution, missing input, independent branches, same-actor FPM/CLI handoff, lost receipt blocking/reconciliation and completed replay",flush=True)
        from qualify_plan_bindings import qualify_plan_bindings
        def native_slice(due):
            proc=subprocess.run(["php",str(ROOT/"tests/fixtures/native_operation_outcomes.php")],
                input=json.dumps(dict(payload,kind="schedule",due=due)),text=True,capture_output=True,env=env,timeout=30)
            assert proc.returncode==0,(proc.stdout,proc.stderr)
            return json.loads(proc.stdout)
        scheduled=qualify_plan_bindings(sql,operation,cli,native,source_digest,peer_digest,native_slice)

        # Distinct Native actors can work on shared domain objects where
        # Native permits, but cannot inherit another actor's journal,
        # receipt, saved revision or approval. An independently supplied
        # unapplied request can be reviewed afresh under the real executor.
        original_request=segment("Fixture explicitly handed-off segment")
        original_intent=prepare(original_request)
        before_handoff=(source_digest(),peer_digest())
        assert original_intent["state"]=="ready" and original_intent["receipt"] is None
        for q in (dict(action="inspect",operation_id=original_intent["operation_id"]),
                  execute_fields(original_intent),dict(action="preview",operation_id=original_intent["operation_id"],revision=original_intent["revision"])):
            assert not operation(q,token=DENIED)["ok"]
        # Old actor explicitly cancels a known unapplied operation before
        # the new actor imports the independently provided typed input.
        assert ok(operation(dict(action="cancel",operation_id=original_intent["operation_id"],
                                 revision=original_intent["revision"])))["intent"]["state"]=="cancelled"
        imported=dict(copy.deepcopy(original_request),operation_id=uuid.uuid4().hex)
        handoff=ok(operation(dict(action="prepare",request=imported),token=DENIED))["intent"]
        assert handoff["state"]=="ready" and handoff["approval"]!=original_intent["approval"]
        assert handoff["prepared_by"]["native_actor"]==9001 and handoff["request"]==imported
        assert (source_digest(),peer_digest())==before_handoff
        assert not operation(execute_fields(handoff))["ok"]
        done=ok(cli(execute_fields(handoff),token=DENIED))["intent"]
        assert done["state"]=="native_committed" and done["executed_by"]["native_actor"]==9001
        assert inspect(original_intent)["state"]=="cancelled" and inspect(original_intent)["receipt"] is None
        assert not operation(dict(action="inspect",operation_id=handoff["operation_id"]))["ok"]
        assert sql("SELECT COUNT(*) FROM customer_segments WHERE title='Fixture explicitly handed-off segment'").strip()=="1"
        # The other actual Native actor may freshly prepare a shared
        # persisted object, without access to the actor-private receipt.
        target=done["receipt"]["id"]
        shared=ok(native(dict(operation="prepare",mode="segment",id=target)))["draft"]
        shared["title"]="Fixture independently reviewed shared segment"
        edit=prepare(dict(operation="preview",action="apply",operation_id=uuid.uuid4().hex,draft=shared))
        assert edit["state"]=="ready"
        assert ok(operation(execute_fields(edit)))["intent"]["receipt"]["id"]==target
        # A saved Native draft is a different, actor-private object.
        save_request=segment("Fixture private cross-actor draft");save_request["action"]="save"
        saved=ok(operation(execute_fields(prepare(save_request))))["intent"]
        key=saved["receipt"]["working_key"]
        assert not native(dict(operation="prepare",saved_key=key),DENIED)["ok"]
        private=dict(copy.deepcopy(save_request),operation_id=uuid.uuid4().hex,action="apply",
                     saved_key=key,saved_revision=saved["receipt"]["revision"])
        before_private=(source_digest(),peer_digest())
        attempt=operation(dict(action="prepare",request=private),token=DENIED)
        assert not attempt["ok"] or (attempt["intent"]["state"] in ("prepared","review_required") and
            attempt["intent"]["approval"] is None and attempt["intent"]["last_error"] is not None),attempt
        assert (source_digest(),peer_digest())==before_private
        assert not operation(dict(action="inspect",operation_id=saved["operation_id"]),token=DENIED)["ok"]
        print("DISTINCT_ACTOR_REVIEW_PASS explicit unapplied cancellation and fresh authorized input, actor-specific approval/receipt, shared-object Native edit, actor-private draft denial",flush=True)
        # An existing client still supplies the exact reviewed full payload
        # and receives the original receipt shape, but no new direct effect
        # bypasses the durable lifecycle. A newer client can inspect/reconcile.
        legacy=segment("Fixture compatible direct segment")
        preview=ok(native(legacy))["preview"]
        approved=dict(legacy,operation="execute",approval=preview["approval"])
        initial_count=sql("SELECT COUNT(*) FROM growth_operation",CRM)
        before_direct=source_digest()
        denied=native(dict(approved,approval="0"*64))
        assert denied["error"]["code"]=="operation_preview_stale",denied
        assert source_digest()==before_direct and sql("SELECT COUNT(*) FROM growth_operation",CRM)==initial_count
        direct=ok(native(approved));oid=legacy["operation_id"]
        saved_intent=inspect(dict(operation_id=oid))
        assert saved_intent["request"]==legacy and saved_intent["state"]=="native_committed",saved_intent
        assert saved_intent["prepared_by"]["entry"]=="campaign_operations" and saved_intent["executed_by"]["principal"]=="preparer"
        assert saved_intent["receipt"]==direct["receipt"] and len(saved_intent["attempts"])==1
        assert saved_intent["attempts"][0]["approval_sha256"]==preview["approval"]
        assert ok(native(approved,SECOND))["receipt"]==direct["receipt"]
        assert inspect(dict(operation_id=oid))==saved_intent
        drift=copy.deepcopy(approved);drift["draft"]["title"]="Conflicting exact ID"
        assert not native(drift)["ok"]
        sql(f"UPDATE growth_operation SET result=NULL,completed_at=NULL WHERE operation_id='{oid}'",CRM)
        source_after_direct=source_digest()
        assert ok(cli(dict(action="reconcile",operation_id=oid)))["intent"]["receipt"]==direct["receipt"]
        assert source_digest()==source_after_direct
        # A CRM write's approved preparation survives atomic receipt rollback.
        legacy_record=dict(operation="registry",action="preview",kind="proposal",
            record_id="compatible-rollback",operation_id=uuid.uuid4().hex,change="upsert",
            record=dict(behaviors=["single"],min_elapsed_days_exclusive=1400,max_elapsed_days_inclusive=1401))
        reviewed=ok(native(legacy_record))["preview"]["approval"]
        approved_record=dict(legacy_record,action="execute",approval=reviewed)
        record_id=legacy_record["operation_id"]
        sql("CREATE TRIGGER fixture_compatible_receipt_fail BEFORE UPDATE ON growth_operation FOR EACH ROW "
            "SET NEW.result=IF(NEW.result IS NOT NULL AND OLD.result IS NULL,'fixture_invalid_json',NEW.result)",CRM)
        try:
            assert not native(approved_record)["ok"]
            failed=inspect(dict(operation_id=record_id))
            assert failed["state"]=="failed" and failed["request"]==legacy_record,failed
            assert not sql("SELECT proposal_id FROM growth_planning_proposal WHERE proposal_id='compatible-rollback'",CRM).strip()
        finally:sql("DROP TRIGGER fixture_compatible_receipt_fail",CRM)
        resumed=ok(native(approved_record,SECOND))
        assert resumed["state"]=="crm_committed" and sql("SELECT proposal_id FROM growth_planning_proposal WHERE proposal_id='compatible-rollback'",CRM).strip()=="compatible-rollback"
        assert ok(native(dict(operation="recover",operation_id=record_id)))==resumed
        final_record=inspect(dict(operation_id=record_id))
        assert len(final_record["attempts"])==2 and final_record["receipt"]==resumed["receipt"]
        assert final_record["executed_by"]["principal"]=="executor"
        print("COMPATIBLE_OPERATION_PASS existing full-payload execution shares durable journal, exact approval, no double authorization, cross-client inspection/reconciliation, atomic rollback and continuation",flush=True)
        # Installation-local replacements use the same journal without
        # fabricating a Native actor or exposing a private document to API.
        def local_call(q):
            p=subprocess.run(["php",str(app/"scripts/maintenance.php"),str(config)],
                input=json.dumps(q),text=True,capture_output=True,env=env,timeout=60)
            r=json.loads(p.stdout)
            assert (p.returncode==0)==r["ok"],(r,p.stderr)
            return r
        def local_prepare(kind,doc,oid=None):
            return ok(local_call(dict(action="prepare",kind=kind,document=doc,operation_id=oid or uuid.uuid4().hex)))["intent"]
        def local_inspect(oid):
            return ok(local_call(dict(action="inspect",operation_id=oid)))["intent"]
        def local_execute(intent):
            return local_call(execute_fields(intent))
        before_local=(source_digest(),peer_digest())
        doc=dict(format_version=1,reservations=[dict(campaign_id="local-fixture",instance="fixture",treatment=[1001],control=[1003])],test_accounts=[],proposals=[])
        prepared=local_prepare("planning",doc)
        lid=prepared["operation_id"]
        assert prepared["state"]=="ready" and prepared["authority"]=="trusted_local" and prepared["instance"] is None,prepared
        assert prepared["request"]["document"]==doc and not prepared["attempts"]
        assert not sql("SELECT campaign_id FROM growth_campaign_reservation WHERE campaign_id='local-fixture'",CRM).strip()
        assert not operation(dict(action="inspect",operation_id=lid))["ok"]
        assert local_prepare("planning",doc,lid)==prepared
        committed=ok(local_execute(prepared))["intent"]
        assert committed["state"]=="crm_committed" and committed["receipt"]["registry"]=="planning",committed
        assert ok(local_execute(prepared))["intent"]==committed and len(committed["attempts"])==1
        assert sql(f"SELECT COUNT(*) FROM growth_operation WHERE operation_id='{lid}' AND actor_id IS NULL AND actor_row_id IS NULL",CRM).strip()=="1"
        drift=copy.deepcopy(doc);drift["test_accounts"]=[1005]
        assert not local_call(dict(action="prepare",kind="planning",document=drift,operation_id=lid))["ok"]
        path=work/"local-policy.json";path.write_text(json.dumps(drift));path.chmod(0o600)
        old_id=uuid.uuid4().hex
        args=["php",str(app/"scripts/planning_policy.php"),str(config),"import",str(path),"--operation-id="+old_id]
        p=subprocess.run(args,text=True,capture_output=True,env=env,timeout=60,check=True)
        summary=json.loads(p.stdout)
        assert summary["operation_id"]==old_id and summary["ok"],summary
        assert "reservations" not in summary and "request" not in summary
        assert json.loads(subprocess.check_output(args,text=True,env=env,timeout=60))==summary
        assert len(local_inspect(old_id)["attempts"])==1
        # Immutable arms are checked at preparation as well as execution.
        bad=copy.deepcopy(doc);bad["reservations"][0]["treatment"]=[1002]
        invalid=local_prepare("planning",bad)
        assert invalid["state"]=="prepared" and invalid["last_error"]["code"]=="planning_immutable_reservation_mismatch",invalid
        m=dict(format_version=1,measurements=[dict(campaign_id="local-fixture",instance="fixture",db=cfg["instances"]["fixture"]["source"]["database"],
            start=int(time.time())-86400,admission_days=1,primary_endpoint="unique_positive_completed_buy",scope_server_ids=None,binding="manual",
            rule_id=native_result["campaign"],broadcast_id=native_result["broadcast"])])
        measurement=local_prepare("measurement",m)
        assert ok(local_execute(measurement))["intent"]["state"]=="crm_committed"
        j=dict(format_version=1,journeys=[dict(campaign_id="local-fixture",instance="fixture",original_broadcast_id=native_result["broadcast"],rule_id=native_result["campaign"],occurrences=[])])
        journey=local_prepare("journey",j)
        assert ok(local_execute(journey))["intent"]["state"]=="crm_committed"
        econ=json.loads((ROOT/"config/economics.example.json").read_text())
        econ["scenarios"][0].update(instance="fixture",id="local-economic")
        ep=local_prepare("economics",econ)
        newer=copy.deepcopy(econ);newer["scenarios"][0]["id"]="local-economic-newer"
        assert ok(local_execute(local_prepare("economics",newer)))["intent"]["state"]=="crm_committed"
        assert not local_execute(ep)["ok"]
        stale=local_inspect(ep["operation_id"])
        assert stale["state"]=="review_required" and stale["last_error"]["code"]=="operation_preview_stale",stale
        revised=ok(local_call(dict(action="preview",operation_id=stale["operation_id"],revision=stale["revision"])))["intent"]
        sql("CREATE TRIGGER fixture_local_receipt_fail BEFORE UPDATE ON growth_operation FOR EACH ROW "
            "SET NEW.result=IF(NEW.result IS NOT NULL AND OLD.result IS NULL,'fixture_invalid_json',NEW.result)",CRM)
        try:
            assert not local_execute(revised)["ok"]
            assert local_inspect(revised["operation_id"])["state"]=="failed"
            assert sql("SELECT scenario_id FROM growth_economic_scenario",CRM).strip()=="local-economic-newer"
        finally:sql("DROP TRIGGER fixture_local_receipt_fail",CRM)
        retry=local_inspect(revised["operation_id"])
        retry=ok(local_call(dict(action="preview",operation_id=retry["operation_id"],revision=retry["revision"])))["intent"]
        assert ok(local_execute(retry))["intent"]["state"]=="crm_committed"
        interrupted=local_prepare("economics",newer);iid=interrupted["operation_id"]
        sql(f"UPDATE growth_operation SET intent_state='admitted' WHERE operation_id='{iid}'",CRM)
        reconciled=ok(local_call(dict(action="reconcile",operation_id=iid)))["intent"]
        assert reconciled["state"]=="failed" and reconciled["last_error"]["code"]=="local_import_not_committed"
        cancelled=ok(local_call(dict(action="cancel",operation_id=iid,revision=reconciled["revision"])))["intent"]
        assert cancelled["state"]=="cancelled"
        lp=ok(local_call(dict(action="list",limit=2)))
        assert len(lp["items"])==2 and lp["next_after_operation_id"]
        lp2=ok(local_call(dict(action="list",limit=2,after_operation_id=lp["next_after_operation_id"])))
        assert not {x["operation_id"] for x in lp["items"]}&{x["operation_id"] for x in lp2["items"]}
        assert before_local==(source_digest(),peer_digest())
        print("LOCAL_IMPORT_PASS four registry owners, exact replay, trusted-local identity, no API access, read-only preview, immutable arms, stale revision, atomic rollback, reconcile, cancel and pagination",flush=True)
        # The trend browser requires two actual dated service purchases.
        # The focused Owner fixture already supplies these; durable allocation
        # evidence is historical and not guaranteed to fall in the trend window.
        # Seed the owned fixture only here, after the operation assertions and
        # before the Owner read-only digest, with the shared fixture owner.
        from qualify_owner_customers import seed_customer_browser_history
        from qualify_owner_campaigns import seed_campaign_measurement
        seed_customer_browser_history(sql)
        # Bind the same real initial dispatch and immutable arms as the
        # focused browser fixture; preserve all other durable registrations.
        seed_campaign_measurement(app,env,cfg,native_result,sql)
        from qualify_owner_web import qualify_owner_web
        qualify_owner_web(work,env,app,config,cfg,operation,prepare,inspect,source_digest,peer_digest,sql,CRM,request,scheduled)
        page=ok(operation(dict(action="list",limit=2)));assert len(page["items"])==2 and page["next_after_operation_id"]
        second=ok(operation(dict(action="list",limit=2,after_operation_id=page["next_after_operation_id"])))
        assert not {i["operation_id"] for i in page["items"]}&{i["operation_id"] for i in second["items"]}
        assert before[1]==peer_digest()
        print("DURABLE_OPERATION_PASS actual FPM/CLI handoff, prepare no source effects, exact revision, concurrent replay, scoped identity, cancel, CRM atomic receipt, stale intent, Native uncertainty, pagination",flush=True)
