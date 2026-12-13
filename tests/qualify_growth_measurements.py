"""P5 qualification reusing the existing native pilot fixture and real FPM.
All rows/credentials here are disposable synthetic inputs."""
import copy
import json
from pathlib import Path
import shutil
import subprocess
from planning_fixture import policy_command, private_record_command
from qualify_growth_api import configure_principal, fpm, TOKEN, ROOT

def measurement_command(config, command, document=None, code=None, output=None):
    return private_record_command("campaign_measurements.php", config, command, document, code, output)

def qualify_measurements(work, env, config, generic, measured, native, db, sql, cli, operation):
    # The existing native adapter has a private installation baseInfo.
    # The fixture uses a fixed synthetic db per run, not an inherited secret/env.
    (native/"baseInfo.php").write_text("<?php $dbName="+repr(db)+";$dbUserName='pilot_read';$dbPassword='fixture-only';")
    cfg=json.loads(config.read_text())
    key=generic["instance"]
    binding={k:v for k,v in generic.items() if k not in ("format_version","days","arms","arms_source")}
    binding["scope_server_ids"]=sorted(binding["scope_server_ids"])
    missing="fixture-unregistered"
    empty="fixture-empty"
    # A real independent source schema and native root in the same
    # disposable database fixture. No production identities or credentials.
    peer="independent-registration"
    peer_db="peer_measure_"+db
    sql("CREATE DATABASE "+peer_db+" CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",None)
    subprocess.run(cli+[peer_db],input=(native/"database/current-schema.sql").read_bytes(),
                   env=env,check=True,capture_output=True,timeout=40)
    sql("GRANT SELECT ON "+peer_db+".* TO 'pilot_read'@'localhost'",None)
    peer_root=work/("peer-native-"+db)
    peer_root.mkdir()
    (peer_root/"src").symlink_to(native/"src",target_is_directory=True)
    (peer_root/"baseInfo.php").write_text("<?php $dbName="+repr(peer_db)+";$dbUserName='pilot_read';$dbPassword='fixture-only';")
    cfg["instances"][peer]=copy.deepcopy(cfg["instances"][key])
    cfg["instances"][peer].update(name="Peer synthetic",native_root=str(peer_root))
    cfg["instances"][peer]["source"]["database"]=peer_db
    configure_principal(cfg)
    config.write_text(json.dumps(cfg))
    reservations=[dict(campaign_id=generic["campaign_id"],instance=key,**generic["arms"]),
                  dict(campaign_id=missing,instance=key,treatment=[500001],control=[500002]),
                  dict(campaign_id=empty,instance=peer,treatment=[],control=[])]
    policy=dict(format_version=1,reservations=reservations,test_accounts=[],proposals=[])
    policy_digest=policy_command(config,"import",policy)["planning_policy"]
    dump_args=["mariadb-dump","--no-defaults","--protocol=SOCKET","--socket="+str(work/"mysql.sock"),
               "-uroot","--single-transaction","--skip-dump-date","--skip-comments","--order-by-primary"]
    def source_dump():
        return subprocess.run(dump_args+["--databases",db,peer_db],env=env,check=True,capture_output=True,timeout=30).stdout
    def old_crm_dump():
        return subprocess.run(dump_args+[cfg["analytics"]["database"],"growth_instance_state","growth_planning_state",
            "growth_campaign_reservation","growth_campaign_arm","growth_planning_test_account","growth_planning_proposal",
            "growth_economic_scenario","growth_economic_arm"],env=env,check=True,capture_output=True,timeout=30).stdout
    initial_source=source_dump();initial_crm=old_crm_dump()
    def report(command="outcomes",days=3,instance=None,campaign=None,code=None,custom=None):
        path=config
        if custom is not None:
            path=work/"measurement-drift.json"
            path.write_text(json.dumps(custom));path.chmod(0o600)
        args=["php",str(ROOT/"scripts/growth.php"),str(path),command]
        if command in ("outcomes","experiment_review","campaign_journey"): args.append(str(days))
        if instance is not None: args.append(instance)
        if campaign is not None: args.append(campaign)
        p=subprocess.run(args,capture_output=True,text=True,timeout=45,env=env)
        assert "fixture-only" not in p.stdout+p.stderr,(p.stdout,p.stderr)
        d=json.loads(p.stdout)
        if code is not None: assert not d["ok"] and p.returncode==1,(p.stderr,d)
        else: assert p.returncode==0 and d["ok"],(p.stderr,d)
        return d
    initial=report("measurements")
    assert initial["ok"] and not initial["complete"]
    assert initial["measurement_registry"]["registered_count"]==0
    assert all(r["measurement_status"]=="not_registered" for r in initial["campaigns"])
    unbound=dict(binding,campaign_id=empty,instance=peer,db=peer_db,binding="unbound",scope_server_ids=[],
                 rule_id=None,broadcast_id=None,automation_id=None,template_id=None)
    document=dict(format_version=1,measurements=[binding,unbound])
    registry=measurement_command(config,"import",document)["measurement_registry"]
    assert (registry["registered_count"],registry["unregistered_count"])==(2,1)
    assert policy_command(config,"status")["planning_policy"]==policy_digest
    export=work/"measurement-export.json"
    assert measurement_command(config,"export",output=export)["measurement_registry"]==registry
    assert export.stat().st_mode&0o777==0o600
    saved=json.loads(export.read_text())
    assert all("source_id" in m for m in saved["measurements"])
    assert measurement_command(config,"import",saved)["measurement_registry"]==registry
    measurement_command(config,"export",output=export,code="measurement_output_not_created")
    export.unlink()
    for altered,reason in [
        (dict(binding,scope_server_ids=[1,1]),"measurement_invalid_scope"),
        (dict(binding,admission_days=2**63-1),"measurement_invalid_window"),
        (dict(binding,broadcast_id=binding["template_id"]),"measurement_invalid_binding"),
        (dict(binding,db="wrong"),"measurement_source_mismatch"),
        (dict(binding,campaign_id="absent"),"measurement_reservation_not_found"),
        (dict(binding,instance=peer,db=peer_db),"measurement_reservation_not_found"),
        (dict(binding,source_id="0"*64),"measurement_source_mismatch"),
    ]:
        measurement_command(config,"import",dict(format_version=1,measurements=[unbound,altered]),code=reason)
        assert measurement_command(config,"status")["measurement_registry"]==registry
    measurement_command(config,"import",dict(format_version=1,measurements=[binding,binding]),code="measurement_duplicate_campaign")
    # Show an actual SQL failure after deletion and verify the whole import rolls back.
    sql("CREATE TRIGGER measurement_fixture_fail BEFORE INSERT ON growth_campaign_measurement FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture failure'",cfg["analytics"]["database"])
    try:
        measurement_command(config,"import",document,code="database_error")
        assert measurement_command(config,"status")["measurement_registry"]==registry
    finally:
        sql("DROP TRIGGER measurement_fixture_fail",cfg["analytics"]["database"])
    def projection(result):
        out={k:v for k,v in result.items() if k not in ("observed_at","manifest_sha256")}
        if "long_horizon" in out:
            out["long_horizon"]={k:v for k,v in out["long_horizon"].items() if k not in ("source_cutoff","query_sha256")}
        return out
    actual=report(days=3)
    assert not actual["complete"] and actual["measurement_registry"]==registry
    byid={r["campaign_id"]:r for r in actual["campaigns"]}
    p=byid[binding["campaign_id"]]
    assert p["measurement_status"]=="reported" and p["outcome"]["assignment_sha256"]==measured["assignment_sha256"]
    assert projection(p["outcome"])==projection(measured),(p["outcome"],measured)
    assert byid[missing]["measurement_status"]=="not_registered" and "outcome" not in byid[missing]
    z=byid[empty]["outcome"];assert z["arms"]["treatment"]["assigned"]==0 and z["arms"]["treatment"]["rate"] is None and "native" not in z
    assert len(report("measurements",instance=peer)["campaigns"])==1
    assert report(days=3,instance=key,campaign=binding["campaign_id"])["complete"]
    report(days=0,code="measurement_invalid_days")
    report(days=2**63,code="measurement_invalid_days")
    report(days=3,instance=key,campaign="missing-campaign",code="measurement_campaign_not_found")
    # One changed source identity doesn't suppress successful peers.
    drift=copy.deepcopy(cfg);drift["instances"][key]["source"]["database"]="other_source"
    partial=report(custom=drift,code="measurement_source_mismatch")
    statuses={r["campaign_id"]:r["measurement_status"] for r in partial["campaigns"]}
    assert statuses[binding["campaign_id"]]=="error" and statuses[empty]=="reported"
    # Wrong occurrence identity is a native error, not an observed zero.
    wrong=dict(binding,template_id=binding["template_id"]+1)
    measurement_command(config,"import",dict(format_version=1,measurements=[wrong,unbound]))
    partial=report(code="native_generator_failed")
    p=next(r for r in partial["campaigns"] if r["campaign_id"]==binding["campaign_id"])
    assert p["error"]["native"]["reason"]=="scheduled_occurrence_mismatch" and "outcome" not in p,p
    measurement_command(config,"import",document)
    assert source_dump()==initial_source and old_crm_dump()==initial_crm
    # Explicit future unbound and manual native binding retain their
    # respective meanings; no observation or broadcast is fabricated.
    future=dict(unbound,start=generic["start"]+90*86400)
    measurement_command(config,"import",dict(format_version=1,measurements=[binding,future]))
    future_report=report(instance=peer,campaign=empty)["campaigns"][0]["outcome"]
    assert future_report["status"]=="NOT_STARTED" and future_report["arms"]["treatment"]["rate"] is None
    manual=dict(binding,binding="manual",automation_id=None,template_id=None)
    actor=int(sql("SELECT automation_actor_row_id FROM send_list WHERE id=70",db).strip())
    sql("UPDATE send_list SET automation_id=NULL,occurrence_at=NULL,automation_actor_row_id=NULL WHERE id=70",db)
    try:
        measurement_command(config,"import",dict(format_version=1,measurements=[manual,unbound]))
        manual_report=report(instance=key,campaign=binding["campaign_id"])["campaigns"][0]["outcome"]
        assert manual_report["binding"]=="manual" and manual_report["assignment_sha256"]==measured["assignment_sha256"]
    finally:
        sql("UPDATE send_list SET automation_id="+str(binding["automation_id"])+",occurrence_at="+str(binding["start"])+",automation_actor_row_id="+str(actor)+" WHERE id=70",db)
        measurement_command(config,"import",document)
    # Native history summaries may preserve extra fields; keep only known
    # aggregate fields in HTTP/CLI projection, not arbitrary identities.
    compact=dict(measured["native"]["broadcast"],private_customer_ids=[123456789])
    value=json.dumps(compact,separators=(",",":")).encode().hex()
    sql(f"UPDATE send_list SET history_summary=CONVERT(0x{value} USING utf8mb4) WHERE id=70",db)
    try:
        p=report(instance=key,campaign=binding["campaign_id"])["campaigns"][0]["outcome"]
        assert "private_customer_ids" not in json.dumps(p)
    finally:
        sql("UPDATE send_list SET history_summary=NULL WHERE id=70",db)
    # Test actual FPM with production-like open_basedir and private stdin.
    before_http=source_dump()
    app=work/"measurement-api"
    app.mkdir()
    shutil.copy2(ROOT/"api.php",app/"api.php")
    shutil.copytree(ROOT/"src",app/"src")
    (app/"scripts").mkdir()
    for name in ("read_pilot_outcomes.php","generate_lifecycle_review_sql.php","native_query_bundle.php","intelligence_queries.php","customer_queries.php","read_purchased_volume.php"):
        shutil.copy2(ROOT/"scripts"/name,app/"scripts"/name)
    (app/"config").mkdir(mode=0o700)
    shutil.copy2(config,app/"config/config.json")
    with fpm(work,env,app,[str(native),str(peer_root)]) as request:
        assert request("measurements",auth=None,status=401)["ok"] is False
        assert request("outcomes",extra_query={"days":3},method="POST",status=405)["ok"] is False
        for extra in ({},{"days":0},{"days[]":3},{"days":2**63}):
            assert request("outcomes",extra_query=extra,status=400)["error"]["code"]=="measurement_invalid_days"
        assert request("measurements",extra_query={"campaign[]":"x"},status=400)["ok"] is False
        h=request("measurements")
        assert h==report("measurements")
        h=request("outcomes",key,extra_query={"days":3,"campaign":binding["campaign_id"]})
        c=report(instance=key,campaign=binding["campaign_id"])
        assert h["ok"] and h["complete"] and h["measurement_registry"]==c["measurement_registry"]
        assert projection(h["campaigns"][0]["outcome"])==projection(c["campaigns"][0]["outcome"])
        h=request("experiment_review",key,extra_query={"days":3,"campaign":binding["campaign_id"]})
        c=report("experiment_review",instance=key,campaign=binding["campaign_id"])
        assert h["ok"] and h["complete"] and h["campaigns"][0]["comparison"]==c["campaigns"][0]["comparison"],(h,c)
        assert projection(h["campaigns"][0]["outcome"])==projection(c["campaigns"][0]["outcome"])
        empty_review=report("experiment_review",instance=peer,campaign=empty)["campaigns"][0]
        e=empty_review["comparison"]
        assert e["difference_interval_95_pp"] is None and "treatment_empty_arm" in e["warnings"]
        empty_value=empty_review["outcome"]["long_horizon"]
        assert all(a["assigned"]==0 and a["retained_net_per_assigned_toman"] is None for a in empty_value["arms"].values())
        assert all(v is None for v in empty_value["difference"].values())
        # A source mismatch still leaves the successful peer report intact.
        partial=report("experiment_review",custom=drift,code="measurement_source_mismatch")
        statuses={r["campaign_id"]:r["measurement_status"] for r in partial["campaigns"]}
        assert statuses[binding["campaign_id"]]=="error" and statuses[empty]=="reported" and not partial["complete"]
        assert request("experiment_review",status=400)["error"]["code"]=="measurement_invalid_days"
        assert request("experiment_review",extra_query={"days":3},method="POST",status=405)["ok"] is False
        assert request("experiment_review",auth=None,status=401)["ok"] is False
        print("PASS P6 experiment review uses P5 exact outcomes, Wilson/Newcombe and authenticated CLI/API parity")
    with fpm(work,env,app,[str(native),str(peer_root)],disabled="proc_open") as request:
        assert request("measurements")["ok"]
        assert request("outcomes",extra_query={"days":3},status=503)["error"]["code"]=="native_generator_process_unavailable"
        assert request("experiment_review",extra_query={"days":3},status=503)["error"]["code"]=="native_generator_process_unavailable"
    assert source_dump()==before_http and old_crm_dump()==initial_crm
    # Release active protection: the stored binding and immutable arms survive.
    policy_command(config,"import",dict(policy,reservations=[]))
    archived=report(days=3,instance=key,campaign=binding["campaign_id"])["campaigns"][0]
    assert not archived["protected"] and archived["outcome"]["assignment_sha256"]==measured["assignment_sha256"]
    from qualify_growth_journeys import qualify_journeys
    qualify_journeys(work,env,config,app,native,peer_root,db,peer_db,sql,report,projection,
                     measurement_command,saved,binding,source_dump,old_crm_dump,operation)
    if db=="sample_alpha_db":
        from qualify_growth_long_value import qualify_long_value
        qualify_long_value(work,env,config,app,native,peer_root,peer,peer_db,sql,report,projection,measurement_command,saved,source_dump)
    shutil.rmtree(app)
    # Explicit empty registry removes only bindings, not reservations.
    measurement_command(config,"import",dict(format_version=1,measurements=[]))
    last=report("measurements")
    assert last["measurement_registry"]["reservation_count"]==(6 if db=="sample_alpha_db" else 3) and last["measurement_registry"]["registered_count"]==0
    assert all(not r["protected"] for r in last["campaigns"])
    # Restore the single-instance fixture configuration for existing tests.
    cfg["instances"].pop(peer)
    config.write_text(json.dumps(cfg))
    print("P5_NATIVE_PASS",db,"registry, rollback, exact/archived/empty, partial failures, privacy, FPM/CLI")
