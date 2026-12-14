"""Actual previously reviewed pre-gate runtime -> target package.
Only disposable CRM data and owned PHP-FPM processes are used."""
import copy
import hashlib
import io
import json
from pathlib import Path
import subprocess
import sys
import zipfile

ROOT=Path(__file__).resolve().parents[1]
sys.path.insert(0,str(ROOT/"scripts"))
from build_release import predecessor
from runtime_package import archive_bundle
from qualify_growth_api import configure_principal, fpm

def qualify_legacy_bootstrap(work,env,payload,sql,baseline,target,archive,manifest):
    app=work/"legacy-bootstrap-runtime";app.mkdir(mode=0o700)
    blob,_=archive_bundle(baseline)
    with zipfile.ZipFile(io.BytesIO(blob)) as z:
        z.extractall(app)
    previous=work/"legacy-predecessor.json"
    old,old_sha=predecessor(baseline,previous)
    assert old["migrations"]=={} and "version" not in old
    assert not (app/"src/runtime_gate.php").exists()
    sql("CREATE DATABASE bootstrap_legacy CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; "
        "GRANT ALL ON bootstrap_legacy.* TO 'coord_fixture'@'localhost'","durable_fresh")
    # Exact old schema, plus rows in both historical completed and unresolved
    # states, copied by the test harness (never an application migration).
    client=["mariadb","--no-defaults","--protocol=SOCKET","--socket="+str(work/"mysql.sock"),"-uroot","bootstrap_legacy"]
    subprocess.run(client,input=(app/"database/schema.sql").read_bytes(),env=env,check=True,capture_output=True)
    cols="operation_id,instance_key,source_id,actor_id,actor_row_id,domain,mode,operation_action,result_kind,request_sha256,approval_sha256,preview_evidence,request_payload,result,created_at,completed_at"
    sql(f"INSERT INTO growth_operation ({cols}) SELECT {cols} FROM durable_predecessor.growth_operation","bootstrap_legacy")
    rows=sql(f"SELECT {cols} FROM growth_operation ORDER BY operation_id","bootstrap_legacy")
    config=copy.deepcopy(payload["crm"]);config["analytics"]["database"]="bootstrap_legacy"
    configure_principal(config)
    conf=app/"config/config.json";conf.write_text(json.dumps(config));conf.chmod(0o600)
    raw=conf.read_bytes()
    private=app/"config/private-fixture.txt";private.write_bytes(b"synthetic unmanaged evidence")
    local=app/"src/operator-note.txt";local.write_text("unmanaged fixture")
    gate=app/"config/.crm-runtime"
    target_sha=hashlib.sha256(manifest.read_bytes()).hexdigest()
    args=["php","-d","opcache.enable_cli=0",str(target/"scripts/bootstrap.php"),str(app),str(conf),
          str(previous),old_sha,str(manifest),target_sha,str(archive)]
    def run(overrides=None,ok=True):
        argv=list(args)
        for idx,val in (overrides or {}).items():argv[idx]=str(val)
        proc=subprocess.run(argv,env=env,text=True,capture_output=True,timeout=100)
        result=json.loads(proc.stdout)
        assert (proc.returncode==0)==ok and result["ok"]==ok,(result,proc.stderr)
        assert "fixture-only" not in proc.stdout
        return result
    # Exercise the actual pre-gate web runtime with warmed opcode cache.
    # Leaving the owned FPM context drains and stops the isolated master;
    # this is the required explicit external host step, not a gate claim.
    fwork=work/"legacy-bootstrap-fpm";fwork.mkdir()
    roots=[i["native_root"] for i in config["instances"].values()]
    with fpm(fwork,env,app,roots,opcache=True) as request:
        old_api=request("openapi")["info"]["version"]
        assert request("status","fixture")["ok"]
    assert not (fwork/"api.sock").exists()
    # Bad predecessor digest, actual old-file drift and unavailable Native
    # source are diagnosed before creating the new gate or touching data.
    assert run({7:"0"*64},ok=False)["error"]["code"]=="release_manifest_digest_mismatch"
    file=app/"LICENSE";original=file.read_bytes();file.write_bytes(original+b"fixture drift")
    assert run(ok=False)["error"]["code"]=="update_predecessor_files_changed"
    file.write_bytes(original)
    broken=copy.deepcopy(config);broken["instances"]["fixture"]["native_root"]=str(work/"missing-native")
    conf.write_text(json.dumps(broken))
    assert run(ok=False)["error"]["code"]=="native_source_unavailable"
    conf.write_bytes(raw)
    assert not gate.exists()
    # Deny only the needed DDL on the disposable CRM account. The backup
    # and exact operation survive the failed migration; restore the test
    # privilege and re-enter without re-dumping the partly changed schema.
    sql("REVOKE ALTER ON bootstrap_legacy.* FROM 'coord_fixture'@'localhost'","bootstrap_legacy")
    failed=run(ok=False)
    assert failed["error"]["code"]=="database_error",failed
    journal=json.loads((gate/"bootstrap.json").read_text())
    assert journal["phase"]=="migrating" and journal["database_backup"],journal["phase"]
    dump=gate/"bootstrap/recovery/crm.sql";dump_sha=hashlib.sha256(dump.read_bytes()).hexdigest()
    assert dump_sha==journal["database_backup"]["sha256"]
    assert (gate/"activation.pending").exists()
    assert file.read_bytes()==original
    sql("GRANT ALTER ON bootstrap_legacy.* TO 'coord_fixture'@'localhost'","bootstrap_legacy")
    adopted=run()
    assert adopted["bootstrap"]["predecessor_commit"]==baseline
    installed=adopted["installed"]
    assert installed["verified"] and installed["provenance"]=="manual" and installed["version"] is None
    assert installed["commit"]==json.loads(manifest.read_text())["commit"]
    assert not (gate/"activation.pending").exists()
    assert not (gate/"bootstrap/stage").exists()
    assert dump_sha==hashlib.sha256(dump.read_bytes()).hexdigest()
    assert conf.read_bytes()==raw and private.read_bytes()==b"synthetic unmanaged evidence"
    assert local.read_text()=="unmanaged fixture"
    assert rows==sql(f"SELECT {cols} FROM growth_operation ORDER BY operation_id","bootstrap_legacy")
    assert sql("SELECT COUNT(*) FROM growth_schema_migration WHERE completed_at IS NOT NULL","bootstrap_legacy").strip()==str(len(json.loads(manifest.read_text())["migrations"]))
    assert run()["installed"]==installed
    cli=subprocess.run(["php",str(app/"scripts/update.php"),str(conf),"status"],env=env,text=True,capture_output=True,check=True)
    assert json.loads(cli.stdout)["installed"]==installed
    # Re-open only the isolated serving process, proving the legacy code
    # was not retained in a timestamp-disabled cache after the transition.
    after_fwork=work/"legacy-bootstrap-fpm-after";after_fwork.mkdir()
    with fpm(after_fwork,env,app,roots,opcache=True) as request:
        assert request("openapi")["info"]["version"]!=old_api
        assert request("status","fixture")["ok"]
    # The recovery point is usable, not merely a recorded digest.
    sql("CREATE DATABASE bootstrap_restore CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci","bootstrap_legacy")
    subprocess.run(client[:-1]+["bootstrap_restore"],input=dump.read_bytes(),env=env,check=True,capture_output=True)
    assert rows==sql(f"SELECT {cols} FROM growth_operation ORDER BY operation_id","bootstrap_restore")
    assert sql("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='bootstrap_restore' AND TABLE_NAME='growth_schema_migration'","bootstrap_restore").strip()=="0"
    print("LEGACY_BOOTSTRAP_PASS exact pre-gate archive and manual identity, actual warmed/drained FPM, predecessor drift/Native mismatch, denied DDL retained backup and resume, verified migration/CLI/new FPM, private/retained rows, real recovery restore",flush=True)
