"""End-to-end activation/recovery on exact CRM runtime packages and synthetic
official release identities. No public release is made and no live data used.
"""
import copy
from contextlib import contextmanager
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
from fixture_http import fixture_request
import time
from urllib.parse import urlencode
import zipfile
from qualify_growth_api import configure_principal, fpm, TOKEN
from build_release import migration_manifest
from runtime_package import member_digest

ROOT=Path(__file__).resolve().parents[1]

def sha(data):return hashlib.sha256(data).hexdigest()

def synthetic_release(work,base,version,release_id,changes):
    # The installed base is an actual committed runtime ZIP. Only explicitly
    # fixture-specific bytes differ; the production archive verifier is used.
    files=dict(base)
    for name,data in changes.items():
        if data is None:del files[name]
        else:files[name]=data
    assets=work/("release-"+version);assets.mkdir()
    archive=assets/("freedom-shop-crm-"+version+".zip")
    with zipfile.ZipFile(archive,"w",compression=zipfile.ZIP_DEFLATED) as z:
        for name,data in sorted(files.items()):z.writestr(name,data)
    m=dict(format_version=1,product="freedom-shop-crm",version=version,
           commit=hashlib.sha1(("fixture-commit-"+version).encode()).hexdigest(),
           tree=hashlib.sha1(("fixture-tree-"+version).encode()).hexdigest(),
           archive=dict(name=archive.name,size=archive.stat().st_size,sha256=sha(archive.read_bytes())),
           runtime_sha256=member_digest(files),
           members={name:dict(size=len(data),sha256=sha(data)) for name,data in sorted(files.items())},
           migrations=migration_manifest(files),qualified_native_commits=[])
    raw=(json.dumps(m,sort_keys=True,indent=2)+"\n").encode()
    manifest=assets/("freedom-shop-crm-"+version+".manifest.json");manifest.write_bytes(raw)
    sums=assets/"SHA256SUMS";sums.write_text("".join(sha(p.read_bytes())+"  "+p.name+"\n" for p in (archive,manifest)))
    pin=dict(repository_id=1494598954,release_id=release_id,version=version,commit=m["commit"],tree=m["tree"],
             published_at="2026-01-01T00:00:00Z",
             assets={k:dict(id=release_id*10+i,name=p.name,size=p.stat().st_size,sha256=sha(p.read_bytes()))
                     for i,(k,p) in enumerate((("archive",archive),("manifest",manifest),("sums",sums)),1)})
    return files,m,pin,manifest,archive

def qualify_update_operation(work,env,app,conf,config,base_manifest,base_archive,sql):
    gate=app/"config/.crm-runtime"
    with zipfile.ZipFile(base_archive) as z:
        base={n:z.read(n) for n in z.namelist() if not n.endswith("/")}
    assert member_digest(base)==base_manifest["runtime_sha256"]
    # Real retained historical records, on the already owned disposable CRM.
    sql("INSERT INTO durable_fresh.growth_operation SELECT * FROM durable_predecessor.growth_operation","durable_fresh")
    cols="operation_id,instance_key,source_id,actor_id,actor_row_id,request_sha256,approval_sha256,preview_evidence,request_payload,result,completed_at"
    retained=sql("SELECT "+cols+" FROM growth_operation ORDER BY operation_id","durable_fresh")
    original_config=copy.deepcopy(config)
    unmanaged=app/"config/private-synthetic.json";unmanaged_before=unmanaged.read_bytes()

    def invoke(code,q=None,ok=True,timeout=90):
        prefix="require $argv[1].'/src/update_operation.php';mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);"
        prefix+="$q=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);$root=$argv[1];$configPath=$argv[2];try{"
        suffix="}catch(Throwable $e){echo growthJson(['ok'=>false,'error'=>growthError($e,'fixture')]);exit(1);}"
        p=subprocess.run(["php","-d","opcache.enable_cli=0","-r",prefix+code+suffix,str(app),str(conf)],
                         input=json.dumps(q or {}),env=env,text=True,capture_output=True,timeout=timeout)
        try:r=json.loads(p.stdout)
        except Exception:raise AssertionError((p.returncode,p.stdout,p.stderr))
        assert (p.returncode==0)==ok and r["ok"]==ok,(r,p.stderr)
        return r
    def command(*args,ok=True,process_env=None):
        p=subprocess.run([shutil.which("php"),"-d","opcache.enable_cli=0",str(app/"scripts/update.php"),str(conf),*args],
                         env=env if process_env is None else process_env,text=True,capture_output=True,timeout=90)
        try:r=json.loads(p.stdout)
        except Exception:raise AssertionError((p.returncode,p.stdout,p.stderr))
        assert (p.returncode==0)==ok and r["ok"]==ok,(r,p.stderr)
        return r
    def state():return json.loads((gate/"update.json").read_text())
    def wait_phase(*phases):
        end=time.monotonic()+45
        while time.monotonic()<end:
            op=state()
            if op["phase"] in phases and not op.get("error"):return op
            if op.get("error"):raise AssertionError((op["phase"],op["error"],(gate/("update-"+op["id"])/"worker.log").read_text()[-4000:] if (gate/("update-"+op["id"])/"worker.log").exists() else ""))
            time.sleep(.05)
        raise AssertionError(("worker phase timeout",state()["phase"]))
    begin=" $op=growthUpdateBegin($root,growthConfig($configPath),$q['pin']);echo growthJson(['ok'=>true,'id'=>$op['id']]);"
    stage="""$lock=growthUpdateLock($root);
        try {$op=growthUpdateOperation($root);$dir=growthUpdateOperationDir($root,$op['id']);
            $m=growthUpdateStageOperation($root,$op,$dir,fn($pin,$download)=>[
                'release'=>$q['pin'],'manifest_raw'=>file_get_contents($q['manifest']),'archive'=>$q['archive']]);
            echo growthJson(['ok'=>true,'id'=>$op['id']]);
        } finally {fclose($lock);}"""
    def select(release):
        files,m,pin,manifest,archive=release
        q=dict(pin=pin,manifest=str(manifest),archive=str(archive))
        ident=invoke(begin,q)["id"]
        assert invoke(begin,q)["id"]==ident
        return ident,q
    def staged(q):return invoke(stage,q)["id"]
    @contextmanager
    def native_unavailable():
        # Change only a file in the owned synthetic Native installation,
        # never the trusted dependency checkout or CRM configuration.
        root=Path(original_config["instances"]["fixture"]["native_root"])
        assert root.parent==work and root.name=="native-installation"
        source=root/"src/Customers/Audience.php"
        moved=source.with_suffix(".fixture-unavailable")
        assert source.is_file() and not moved.exists()
        source.rename(moved)
        try:yield
        finally:moved.rename(source)

    changed=base["src/api_contract.php"].replace(b"'version'=>'3.5.0'",b"'version'=>'9.1.0'")
    assert changed!=base["src/api_contract.php"]
    first=synthetic_release(work,base,"v0.3.0",401,{"src/api_contract.php":changed,
        "src/fixture_update_marker.php":b"<?php return 'synthetic target';\n"})
    oid,q=select(first)
    other=copy.deepcopy(q);other["pin"]["assets"]["archive"]["id"]+=100
    assert invoke(begin,other,ok=False)["error"]["code"]=="release_identity_changed"
    corrupt=work/"corrupt-update.zip";corrupt.write_bytes(first[4].read_bytes()+b"corrupt")
    assert invoke(stage,dict(q,archive=str(corrupt)),ok=False)["error"]["code"]=="release_archive_digest_mismatch"
    assert not (gate/"activation.pending").exists()
    assert command("rollback",oid)["operation"]["phase"]=="rolled_back"
    assert state()["recovery"]=="discarded_unapplied"
    assert command("status")["installed"]["version"]=="v0.1.0"
    discarded=oid
    oid,q=select(first);assert oid!=discarded and staged(q)==oid
    # Exercise the attempt state machine with deterministic journal records
    # in this disposable staged operation. The same queue/claim routines
    # are used by the actual detached launcher further below.
    def queue(action,expire=False):
        return invoke("""$lock=growthUpdateLock($root);try{$op=growthUpdateOperation($root);
            $launch=growthUpdateQueueLaunch($root,$op,$q['action']);
            if($q['expire']){$op['launched_at']=gmdate('c',time()-11);growthUpdateSaveOperation($root,$op);}
            echo growthJson(['ok'=>true,'launch'=>$launch]);}finally{fclose($lock);}""",
            dict(action=action,expire=expire))["launch"]
    def unchanged_rejection(action,launch):
        before=(gate/"update.json").read_bytes()
        result=invoke("""$q['action']==='worker'?
            growthUpdateRun($root,$configPath,$q['id'],launch:$q['launch']):
            growthUpdateRollback($root,$configPath,$q['id'],$q['launch']);
            echo growthJson(['ok'=>true]);""",dict(action=action,id=oid,launch=launch),ok=False)
        assert result["error"]["code"]=="update_worker_launch_superseded",result
        assert (gate/"update.json").read_bytes()==before
        assert not (gate/"activation.pending").exists()
        assert command("status")["installed"]["verified"]
        assert (app/"src/api_contract.php").read_bytes()==base["src/api_contract.php"]
        assert retained==sql("SELECT "+cols+" FROM growth_operation ORDER BY operation_id","durable_fresh")
    first_launch=queue("worker",expire=True)
    assert command("status")["operation"]["can_continue"]
    retry=queue("worker")
    assert retry!=first_launch and command("status")["operation"]["starting"]
    unchanged_rejection("worker",first_launch)
    # Claim the current attempt under the real lock, then model an
    # interruption before any activation effects. Explicit continuation
    # is immediately possible; an already claimed attempt cannot replay.
    invoke("""$lock=growthUpdateLock($root);try{$op=growthUpdateOperation($root);
        growthUpdateWorkerStarted($root,$op,'worker',$q['launch']);
        echo growthJson(['ok'=>true]);}finally{fclose($lock);}""",dict(launch=retry))
    assert state()["worker_launch_id"]==retry
    assert command("status")["operation"]["can_continue"]
    unchanged_rejection("worker",retry)
    delayed=queue("worker",expire=True)
    recovery=queue("rollback")
    assert recovery!=delayed and command("status")["operation"]["worker_started_at"] is None
    unchanged_rejection("worker",delayed)
    unchanged_rejection("worker",recovery) # correct identity, wrong action
    # The current recovery attempt alone can finish the unapplied rollback.
    assert command("rollback",oid,recovery)["operation"]["phase"]=="rolled_back"
    assert state()["worker_launch_id"]==recovery and state()["launch_action"]=="rollback"
    assert state()["recovery"]=="discarded_unapplied"
    assert not (gate/"activation.pending").exists()
    assert command("status")["installed"]["version"]=="v0.1.0"
    unchanged_rejection("worker",delayed)
    oid,q=select(first);assert staged(q)==oid
    delayed=queue("worker")
    assert command("rollback",oid)["operation"]["phase"]=="rolled_back"
    assert state()["launch_id"]!=delayed and state()["worker_launch_id"]==state()["launch_id"]
    unchanged_rejection("worker",delayed)
    print("UPDATE_LAUNCH_FENCE_PASS deterministic expired handoff, same-action retry, acknowledged interruption, stale/wrong-action identity, rollback and direct CLI ownership; unchanged journal, runtime and CRM rows",flush=True)
    oid,q=select(first);assert staged(q)==oid
    # Simulate interruption after a compatible code-only partial replacement.
    # Use the actual private snapshot, journal, and drain; only the partial
    # replacement is fixture-controlled.
    partial=r"""
    $lock=growthUpdateLock($root);
    try {
        $op=growthUpdateOperation($root);$dir=growthUpdateOperationDir($root,$op['id']);
        $before=growthUpdateBefore($op);$after=growthUpdateStageOperation($root,$op,$dir);
        $backup=growthUpdateDir($dir,'previous');$stage=$dir.'/stage';
        growthUpdatePreflight($root,$configPath,$op,$dir,$after);
        growthUpdateSnapshotManaged($root,$before,$stage,$backup);
        $op['snapshot_ready']=true;growthUpdateSaveOperation($root,$op,'staged');
        $identity=['kind'=>'update_release','id'=>$op['id'],'target'=>$op['before']['analytics_target']];
        growthGateMaintenance($root,$identity,function()use($root,&$op,$before,$after,$stage,$backup) {
            $op['prepared']=growthUpdatePrepareManaged($root,$before,$after,$stage,$backup);
            growthUpdateSaveOperation($root,$op,'activating');
            foreach (['src/api_contract.php','src/fixture_update_marker.php'] as $name)
                if (!copy($stage.'/'.$name,$root.'/'.$name)) throw new RuntimeException('fixture_copy_failed');
            throw new RuntimeException('fixture_interrupted');
        });
    } finally {fclose($lock);}
    """
    assert invoke(partial,ok=False)["error"]["code"]=="fixture_interrupted"
    assert (gate/"activation.pending").exists()
    assert (app/"src/api_contract.php").read_bytes()==changed
    assert command("rollback",oid)["operation"]["phase"]=="rolled_back"
    assert not (gate/"activation.pending").exists()
    assert (app/"src/api_contract.php").read_bytes()==base["src/api_contract.php"]
    assert not (app/"src/fixture_update_marker.php").exists()
    assert command("status")["installed"]["verified"]
    assert command("status")["installed"]["version"]=="v0.1.0"
    assert retained==sql("SELECT "+cols+" FROM growth_operation ORDER BY operation_id","durable_fresh")
    reversed_id=oid
    oid,q=select(first);assert oid!=reversed_id and staged(q)==oid
    print("UPDATE_ENGINE_COMPATIBLE_RECOVERY_PASS discard unapplied, interrupted code-only reverse, retained rows, new selection",flush=True)
    # Exercise actual host capability and file permissions before activation.
    # A failed launcher must be visible after reload, not just in one response.
    blocked=subprocess.run(["php","-d","disable_functions=proc_open",str(app/"scripts/update.php"),str(conf),"continue",oid],
                           env=env,text=True,capture_output=True,timeout=30)
    assert blocked.returncode==1 and json.loads(blocked.stdout)["error"]["code"]=="update_worker_process_unavailable"
    assert command("status")["operation"]["error"]["code"]=="update_worker_process_unavailable"
    assert not (gate/"activation.pending").exists()
    tools=work/"update-tools";tools.mkdir(mode=0o700)
    for name in ("setsid","mariadb-dump"):
        (tools/name).symlink_to(shutil.which(name))
    assert invoke("""
        putenv('PATH');
        $env=growthUpdateProcessEnvironment();
        $c=['update_executables'=>['setsid'=>$q['detach'],'mariadb-dump'=>$q['backup']]];
        echo growthJson(['ok'=>true,'path'=>$env['PATH'],'detach'=>growthUpdateExecutable($c,'detach'),
            'backup'=>growthUpdateExecutable($c,'backup'),'default_backup'=>growthUpdateExecutable([],'backup')]);
        """,dict(detach=str(tools/"setsid"),backup=str(tools/"mariadb-dump")))["backup"]==str(tools/"mariadb-dump")
    saved=conf.read_bytes()
    broken=copy.deepcopy(config);broken["update_executables"]={"setsid":str(tools/"missing")}
    conf.write_text(json.dumps(broken))
    try:
        assert command("continue",oid,ok=False)["error"]["code"]=="update_detach_tool_unavailable"
        assert state()["error"]["code"]=="update_detach_tool_unavailable"
        assert not (gate/"activation.pending").exists()
    finally:conf.write_bytes(saved)
    bad=copy.deepcopy(config);bad["instances"]["fixture"]["native_root"]=str(work/"missing-update-native")
    saved_config=conf.read_bytes();conf.write_text(json.dumps(bad))
    try:
        assert command("run",oid,ok=False)["error"]["code"]=="native_source_unavailable"
        assert not (gate/"activation.pending").exists()
    finally:conf.write_bytes(saved_config)
    source_dir=app/"src";prior_mode=source_dir.stat().st_mode&0o777
    source_dir.chmod(0o500)
    try:
        assert command("run",oid,ok=False)["error"]["code"]=="update_managed_parent_not_writable"
        assert not (gate/"activation.pending").exists()
        assert command("status")["installed"]["verified"]
        assert (app/"src/api_contract.php").read_bytes()==base["src/api_contract.php"]
    finally:source_dir.chmod(prior_mode)
    assert state()["id"]==oid
    # The preceding failure may leave a successful preflight/snapshot.
    # Establish that exact durable state explicitly and interrupt before
    # mutation. A changed actual source with identical config bytes must
    # not be mistaken for the previous compatible Native.
    preflight=r'''
    $lock=growthUpdateLock($root);
    try {
        $op=growthUpdateOperation($root);$dir=growthUpdateOperationDir($root,$op['id']);
        $before=growthUpdateBefore($op);$after=growthUpdateStageOperation($root,$op,$dir);
        growthUpdatePreflight($root,$configPath,$op,$dir,$after);
        if (!isset($op['snapshot_ready'])) {
            growthUpdateSnapshotManaged($root,$before,$dir.'/stage',growthUpdateDir($dir,'previous'));
            $op['snapshot_ready']=true;growthUpdateSaveOperation($root,$op,'staged');
        }
        echo growthJson(['ok'=>true,'id'=>$op['id']]);
    } finally {fclose($lock);}
    '''
    assert invoke(preflight)["id"]==oid
    checked=state();unchanged=conf.read_bytes()
    assert checked["snapshot_ready"] and checked["preflight_config_sha256"]==sha(unchanged)
    with native_unavailable():
        failure=command("run",oid,ok=False)
        assert failure["error"]["code"]=="native_source_unavailable",failure
        assert state()["id"]==oid and state()["phase"]==checked["phase"]
        assert not (gate/"activation.pending").exists()
        assert command("status")["installed"]["version"]=="v0.1.0"
        assert conf.read_bytes()==unchanged
        assert retained==sql("SELECT "+cols+" FROM growth_operation ORDER BY operation_id","durable_fresh")
    print("UPDATE_NATIVE_PREFLIGHT_DRIFT_BEFORE_PASS cached inspection cannot authorize activation after actual Native source loss; same config, same operation, previous runtime retained",flush=True)
    print("UPDATE_ENGINE_HOST_FAILURE_PASS disabled proc_open, durable launch diagnostic, missing Native source, unwritable destination, no activation or data loss, same operation retry",flush=True)
    # Real detached launcher/worker using the already verified staged assets.
    # This avoids a network fixture override in the actual production CLI.
    saved=conf.read_bytes()
    code_config=copy.deepcopy(config)
    code_config["update_executables"]={"setsid":str(tools/"setsid"),"mariadb-dump":str(tools/"missing")}
    conf.write_text(json.dumps(code_config))
    try:
        command("continue",oid,process_env=dict(env,PATH=""))
        op=wait_phase("complete")
    finally:conf.write_bytes(saved)
    print("UPDATE_TOOL_PATH_PASS absent PATH, custom executable, durable missing tool error, code-only does not require dump",flush=True)
    assert op["id"]==oid and op["cli_verified"]["serving"]["runtime_sha256"]==first[1]["runtime_sha256"]
    assert op["launch_action"]=="worker" and op["worker_launch_id"]==op["launch_id"]
    assert command("status")["installed"]["version"]=="v0.3.0"
    assert command("status")["installed"]["verified"]
    assert command("run",oid)["operation"]["phase"]=="complete"
    assert not (gate/("update-"+oid)/"stage").exists()
    assert not (gate/("update-"+oid)/"recovery").exists()
    assert (app/"src/fixture_update_marker.php").exists()
    assert retained==sql("SELECT "+cols+" FROM growth_operation ORDER BY operation_id","durable_fresh")
    print("UPDATE_ENGINE_CODE_ONLY_PASS skipped release, exact pin, corrupt archive, real detached CLI, persisted identity, no DB dump, replay and retained records",flush=True)

    # Second release adds a real target-version migration (fixture-only).
    schema=first[0]["src/schema_migrations.php"]
    anchor=b"]]];\n}"
    # Only the migration registry's closing array, not a previous ID.
    boundary=schema.index(b"\nfunction growthSchemaAttemptDdl")
    prefix=schema[:boundary];tail=schema[boundary:]
    assert prefix.count(anchor)==1
    schema=prefix.replace(anchor,b"]],\n        '9999_fixture'=>['columns'=>['fixture_marker'=>['VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL','varchar(32)','YES','ascii_bin']]]];\n}")+tail
    ddl=first[0]["database/schema.sql"].replace(b"    KEY growth_operation_history(",b"    fixture_marker VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,\n    KEY growth_operation_history(",1)
    second=synthetic_release(work,first[0],"v0.5.0",402,{"src/schema_migrations.php":schema,"database/schema.sql":ddl,
        "src/fixture_update_marker.php":None,"src/api_contract.php":changed.replace(b"9.1.0",b"9.2.0")})
    # Enable the actual Owner and API for the remaining qualification.
    config=copy.deepcopy(original_config)
    configure_principal(config)
    config["http_api_served"]=True
    password="synthetic-update-owner"
    password_hash=subprocess.check_output(["php","-r","echo password_hash($argv[1],PASSWORD_DEFAULT);",password],text=True)
    config["owner_web"]=dict(username="fixture-owner",password_hash=password_hash,capabilities=["read","maintain"],
        instances={key:{} for key in config["instances"]},public_url="https://fixture.local/owner.php")
    conf.write_text(json.dumps(config));conf.chmod(0o600)
    oid,q=select(second);assert staged(q)==oid
    broken=copy.deepcopy(config);broken["update_executables"]={"mariadb-dump":str(tools/"missing")}
    conf.write_text(json.dumps(broken))
    assert command("run",oid,ok=False)["error"]["code"]=="update_backup_tool_unavailable"
    assert state()["error"]["code"]=="update_backup_tool_unavailable"
    assert not (gate/"activation.pending").exists()
    assert retained==sql("SELECT "+cols+" FROM growth_operation ORDER BY operation_id","durable_fresh")
    config["update_executables"]={name:str(tools/name) for name in ("setsid","mariadb-dump")}
    conf.write_text(json.dumps(config))
    config_bytes=conf.read_bytes()
    print("UPDATE_BACKUP_PREFLIGHT_PASS missing dump rejected before drain; same operation retained",flush=True)
    # Terminate an owned worker after the real snapshot, recovery point and
    # target migration, but before the outer operation marks migration done.
    # The actual resume path must reconcile the target ledger and not roll
    # back an incompatible schema or repeat business effects.
    interrupt=r"""
    $lock=growthUpdateLock($root);$op=growthUpdateOperation($root);$dir=growthUpdateOperationDir($root,$op['id']);
    $before=growthUpdateBefore($op);$after=growthUpdateStageOperation($root,$op,$dir);
    $backup=growthUpdateDir($dir,'previous');$stage=$dir.'/stage';$mp=$dir.'/target.manifest.json';
    growthUpdatePreflight($root,$configPath,$op,$dir,$after);
    growthUpdateSnapshotManaged($root,$before,$stage,$backup);
    $op['snapshot_ready']=true;growthUpdateSaveOperation($root,$op,'staged');
    $identity=['kind'=>'update_release','id'=>$op['id'],'target'=>$op['before']['analytics_target']];
    growthGateMaintenance($root,$identity,function()use($root,$configPath,&$op,$dir,$before,$after,$backup,$stage,$mp) {
        $op['prepared']=growthUpdatePrepareManaged($root,$before,$after,$stage,$backup);
        growthUpdateSaveOperation($root,$op,'prepared');
        $config=growthConfig($configPath);$recovery=growthUpdateDir($dir,'recovery');
        $op['database_backup']=growthUpdateDatabaseBackup($root,$config,$recovery);
        growthUpdateSaveOperation($root,$op,'migrating');
        $r=growthUpdateTargetCall($root,$stage,$configPath,$mp,$after,'migrate');
        growthUpdateApplied($r['schema']);
        echo "MIGRATION_CHILD_DONE\n";fflush(STDOUT);fgets(STDIN);
    });
    """
    def owner(work,form=None,cookie=None,expect=200):
        query="view=settings"
        data=b"" if form is None else urlencode(form).encode()
        args=dict(env,SCRIPT_FILENAME=str(app/"owner.php"),SCRIPT_NAME="/owner.php",DOCUMENT_ROOT=str(app),
                  REQUEST_METHOD="GET" if form is None else "POST",QUERY_STRING=query,
                  REQUEST_URI="/owner.php?"+query,SERVER_PROTOCOL="HTTP/1.1",SERVER_NAME="fixture.local",
                  SERVER_PORT="443",HTTPS="on",REMOTE_ADDR="127.0.0.1",
                  CONTENT_LENGTH=str(len(data)),CONTENT_TYPE="application/x-www-form-urlencoded")
        if cookie:args["HTTP_COOKIE"]=cookie
        head,body=fixture_request(work/"api.sock",args,data,timeout=30).decode().replace("\r\n","\n").split("\n\n",1)
        headers=dict(line.split(": ",1) for line in head.splitlines() if ": " in line)
        assert int(headers.get("Status","200").split()[0])==expect,(head,body[-2000:])
        assert "fixture-only" not in body and "synthetic-api-token-only" not in body
        return headers,body
    def csrf(body):return re.search(r'name="csrf" value="([a-f0-9]{64})"',body).group(1)
    # Keep the same FPM worker alive across the transition with stale
    # timestamp validation disabled (explicit fixture-only settings).
    fwork=work/"update-fpm";fwork.mkdir()
    with fpm(fwork,env,app,[i["native_root"] for i in config["instances"].values()],opcache=True) as request:
        assert request("openapi")["info"]["version"]=="9.1.0"
        h,b=owner(fwork);cookie=h["Set-Cookie"].split(";",1)[0]
        h,_=owner(fwork,dict(web_action="login",csrf=csrf(b),username="fixture-owner",password=password),cookie,303)
        cookie=h["Set-Cookie"].split(";",1)[0]
        _,b=owner(fwork,cookie=cookie);assert "Update" in b and "v0.5.0" in b
        token=csrf(b)
        prefix="require $argv[1].'/src/update_operation.php';mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);$root=$argv[1];$configPath=$argv[2];"
        p=subprocess.Popen(["php","-r",prefix+interrupt,str(app),str(conf)],env=env,stdin=subprocess.PIPE,stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True)
        try:
            line=p.stdout.readline().strip()
            assert line=="MIGRATION_CHILD_DONE",(line,p.stderr.read() if p.poll() is not None else "")
            p.kill();p.wait(timeout=5)
        finally:
            if p.poll() is None:p.kill();p.wait()
        op=state();assert op["phase"]=="migrating" and (gate/"activation.pending").exists()
        assert op["preflight_config_sha256"]==sha(config_bytes)
        migration_backup=op["database_backup"]
        migration_marker=(gate/"activation.pending").read_bytes()
        with native_unavailable():
            failure=command("run",oid,ok=False)
            assert failure["error"]["code"]=="native_source_unavailable",failure
            drift=state()
            assert drift["id"]==oid and drift["phase"]=="migrating" and drift["database_backup"]==migration_backup
            assert (gate/"activation.pending").read_bytes()==migration_marker
            assert (app/"src/api_contract.php").read_bytes()==changed
            assert conf.read_bytes()==config_bytes
            assert retained==sql("SELECT "+cols+" FROM growth_operation ORDER BY operation_id","durable_fresh")
        print("UPDATE_NATIVE_PREFLIGHT_DRIFT_MIGRATION_PASS actual DDL interrupted, cached inspection rejected on Native drift, same private recovery and drain retained",flush=True)
        assert sql("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='durable_fresh' AND TABLE_NAME='growth_operation' AND COLUMN_NAME='fixture_marker'","durable_fresh").strip()=="1"
        assert request("status","fixture",status=503)["error"]["code"]=="runtime_maintenance_in_progress"
        assert command("rollback",oid,ok=False)["error"]["code"]=="update_rollback_compatibility_unconfirmed"
        # Browser session and CSRF survive the maintenance control snapshot.
        _,b=owner(fwork,cookie=cookie);assert "Continue update" in b and "Recover previous runtime" not in b,b[-2000:]
        _,b=owner(fwork,dict(web_action="continue_update",csrf="bad",update_id=oid),cookie,403)
        assert "owner_csrf_invalid" in b
        readonly=copy.deepcopy(config);readonly["owner_web"]["capabilities"]=["read"]
        conf.write_text(json.dumps(readonly))
        _,b=owner(fwork,dict(web_action="continue_update",csrf=token,update_id=oid),cookie,403)
        assert "capability_not_authorized" in b
        assert state()["phase"]=="migrating"
        conf.write_bytes(config_bytes)
        from qualify_owner_browser import qualify_update_browser
        browser_used=qualify_update_browser(fwork,env,app,oid)
        if not browser_used:
            _,b=owner(fwork,dict(web_action="continue_update",csrf=token,update_id=oid),cookie)
        op=wait_phase("awaiting_web","complete")
        assert not (gate/"activation.pending").exists()
        # A real authenticated Owner reload verifies the serving SAPI,
        # then the existing OpenAPI endpoint demonstrates new code bytes.
        deadline=time.monotonic()+10
        while True:
            _,b=owner(fwork,cookie=cookie)
            if "Update verified" in b:break
            assert time.monotonic()<deadline,b[-3000:]
            time.sleep(.05)
        assert request("openapi")["info"]["version"]=="9.2.0"
        assert request("status","fixture")["ok"]
        op=state();assert op["phase"]=="complete" and op["web_verified"]["transport"]=="owner",op["phase"]
        assert op["database_backup"]==migration_backup
        assert op["launch_action"]=="worker" and op["worker_launch_id"]==op["launch_id"]
        if browser_used: print("UPDATE_OWNER_BROWSER_PASS actual Chromium HTTPS, responsive pending recovery, new browser session, confirmed serving readback and no duplicate update",flush=True)
    assert command("status")["installed"]["version"]=="v0.5.0"
    assert command("status")["installed"]["verified"]
    assert not (app/"src/fixture_update_marker.php").exists()
    assert retained==sql("SELECT "+cols+" FROM growth_operation ORDER BY operation_id","durable_fresh")
    assert sql("SELECT COUNT(*) FROM growth_schema_migration WHERE migration_id='9999_fixture' AND completed_at IS NOT NULL","durable_fresh").strip()=="1"
    recovery=gate/("update-"+oid)/"recovery/crm.sql"
    assert recovery.is_file() and sha(recovery.read_bytes())==op["database_backup"]["sha256"]
    assert recovery.stat().st_mode&0o777==0o600
    assert not recovery.with_name("dump-client.cnf").exists()
    sql("CREATE DATABASE updater_restored CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci","durable_fresh")
    cli=["mariadb","--no-defaults","--protocol=SOCKET","--socket="+str(work/"mysql.sock"),"-uroot","updater_restored"]
    subprocess.run(cli,input=recovery.read_bytes(),env=env,check=True,capture_output=True,timeout=30)
    assert sql("SELECT "+cols+" FROM growth_operation ORDER BY operation_id","updater_restored")==retained
    assert sql("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA='updater_restored' AND TABLE_NAME='growth_operation' AND COLUMN_NAME='fixture_marker'","updater_restored").strip()=="0"
    assert conf.read_bytes()==config_bytes and unmanaged.read_bytes()==unmanaged_before
    print("UPDATE_ENGINE_SCHEMA_RECOVERY_PASS actual target DDL, killed parent, retained gate, rejected incompatible rollback, Owner CSRF/session Continue, FPM stale-cache transition, private CRM dump restore, retained business records",flush=True)

    # Exercise actual installation modes in sequence, so completion really
    # unlocks selection of the subsequent release. Reuse the same engine,
    # adopted runtime and historical CRM rows, not a parallel update harness.
    current=second[0]
    owner_config=copy.deepcopy(config["owner_web"])
    principal_config=copy.deepcopy(original_config)
    configure_principal(principal_config,capabilities=("read","maintain","coordinate"),
        bindings={key:{"actor":9002,"primary":9001} for key in principal_config["instances"]})
    principal_config["http_api_served"]=False
    for version,rid,mode in (("v0.6.0",403,"cli"),("v0.7.0",404,"api"),("v0.8.0",405,"owner")):
        if mode=="cli":cfg=copy.deepcopy(principal_config)
        elif mode=="api":
            cfg=copy.deepcopy(principal_config);cfg["http_api_served"]=True
        else:
            cfg=copy.deepcopy(original_config);cfg["owner_web"]=owner_config;cfg["http_api_served"]=False
        conf.write_text(json.dumps(cfg))
        declared=conf.read_bytes()
        release=synthetic_release(work,current,version,rid,{"src/fixture_update_marker.php":("<?php return '"+version+"';\n").encode()})
        oid,q=select(release);assert staged(q)==oid
        op=command("run",oid)["operation"]
        assert op["id"]==oid and op["cli_verified"]["serving"]["runtime_sha256"]==release[1]["runtime_sha256"]
        if mode=="cli":
            assert op["phase"]=="complete" and op["web_verified"] is None,op
            # Real authenticated Native coordination read, not a principal
            # removed or replaced for update completion.
            result=subprocess.run(["php",str(app/"scripts/growth.php"),str(conf),"campaign_operations","fixture"],
                input=json.dumps(dict(operation="list",mode="segment")),env=dict(env,GROWTH_API_TOKEN=TOKEN),
                text=True,capture_output=True,timeout=60)
            data=json.loads(result.stdout)
            assert result.returncode==0 and data["ok"] and "list" in data,(data,result.stderr)
        else:
            assert op["phase"]=="awaiting_web" and op["web_verified"] is None,op
            assert command("status")["operation"]["phase"]=="awaiting_web"
            # A CLI continuation must not fabricate a serving-SAPI receipt.
            assert command("run",oid)["operation"]["phase"]=="awaiting_web"
            fw=work/("update-"+mode+"-fpm");fw.mkdir()
            with fpm(fw,env,app,[i["native_root"] for i in cfg["instances"].values()]) as request:
                if mode=="api":
                    assert request("status","fixture")["ok"]
                else:
                    h,b=owner(fw);cookie=h["Set-Cookie"].split(";",1)[0]
                    h,_=owner(fw,dict(web_action="login",csrf=csrf(b),username="fixture-owner",password=password),cookie,303)
                    cookie=h["Set-Cookie"].split(";",1)[0]
                    _,b=owner(fw,cookie=cookie);assert "Update verified" in b,b[-2000:]
            assert state()["phase"]=="complete" and state()["web_verified"]["transport"]==mode,state()
        assert command("status")["installed"]["version"]==version
        assert command("status")["installed"]["verified"]
        assert command("run",oid)["operation"]["phase"]=="complete"
        assert conf.read_bytes()==declared and unmanaged.read_bytes()==unmanaged_before
        assert retained==sql("SELECT "+cols+" FROM growth_operation ORDER BY operation_id","durable_fresh")
        assert not (gate/"activation.pending").exists()
        current=release[0]
    print("UPDATE_SERVING_MODES_PASS CLI without/with principals, authenticated Native coordination, explicit API-only, Owner-only, combined, actual HTTP readback, same principal/config/records, subsequent release selection",flush=True)
