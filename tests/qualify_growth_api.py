"""Exercise real PHP-FPM/FastCGI using the existing owned MariaDB fixture.

Called by qualify_growth_refresh.py --api; no listening TCP port, real
production config, global PHP changes, or public web directory.
"""
from contextlib import contextmanager
import copy
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess
import time
from urllib.parse import urlencode
from planning_fixture import policy_command
from test_economics import capacity_projection_models, assert_projection_model

ROOT=Path(__file__).resolve().parents[1]
TOKEN="synthetic-api-token-only"


def configure_principal(config, token=TOKEN, name="fixture-client", capabilities=("read","maintain"), bindings=None):
    config.setdefault("api_principals", {})[name]=dict(
        token_sha256=hashlib.sha256(token.encode()).hexdigest(),
        capabilities=list(capabilities),
        instances={key:{} for key in config["instances"]} if bindings is None else bindings)



@contextmanager
def fpm(work, env, app, native_roots, disabled="", opcache=False):
    executable=shutil.which("php-fpm"+subprocess.check_output(
        ["php","-r",'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;'],text=True)) or shutil.which("php-fpm")
    if not executable or not shutil.which("cgi-fcgi"):
        raise RuntimeError("API qualification requires existing PHP-FPM and cgi-fcgi")
    socket=work/"api.sock"
    sessions=work/"owner-sessions";sessions.mkdir(mode=0o700,exist_ok=True)
    config=work/"fpm.conf"
    config.write_text(f"""[global]
error_log = {work}/fpm.log
pid = {work}/fpm.pid
daemonize = no
[fixture]
listen = {socket}
pm = static
pm.max_children = 1
php_admin_value[open_basedir] = {app}:{":".join(native_roots)}:/tmp/
php_admin_value[disable_functions] = {disabled}
php_admin_flag[display_errors] = off
php_admin_value[session.save_path] = {sessions}
""")
    if opcache:
        with config.open("a") as f:f.write("php_admin_value[opcache.enable] = 1\nphp_admin_value[opcache.validate_timestamps] = 0\nphp_admin_value[opcache.file_update_protection] = 0\n")
    proc=subprocess.Popen([executable,"-F","-y",str(config)],env=env,
                          stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
    try:
        for _ in range(100):
            if proc.poll() is not None:
                raise RuntimeError("Isolated PHP-FPM exited: "+(work/"fpm.log").read_text()[-2000:])
            if socket.exists():
                break
            time.sleep(.05)
        else:
            raise RuntimeError("Isolated PHP-FPM not ready")
        def call(command=None, instance=None, method="GET", auth=TOKEN,
                 status=200, extra_query=None, body=None, entrypoint="api.php"):
            query={}
            if command is not None: query["command"]=command
            if instance is not None: query["instance"]=instance
            if extra_query: query.update(extra_query)
            args=dict(env,SCRIPT_FILENAME=str(app/entrypoint),SCRIPT_NAME="/"+entrypoint,
                      DOCUMENT_ROOT=str(app),REQUEST_METHOD=method,QUERY_STRING=urlencode(query),
                      REQUEST_URI="/"+entrypoint+("?" + urlencode(query) if query else ""),SERVER_PROTOCOL="HTTP/1.1",
                      SERVER_NAME="fixture.local",SERVER_PORT="443",HTTPS="on",
                      REMOTE_ADDR="127.0.0.1",CONTENT_LENGTH="0")
            payload=b'' if body is None else json.dumps(body).encode()
            args['CONTENT_LENGTH']=str(len(payload))
            if body is not None: args['CONTENT_TYPE']='application/json'
            if auth is not None: args["HTTP_AUTHORIZATION"]="Bearer "+auth
            started=time.monotonic()
            p=subprocess.run(["cgi-fcgi","-bind","-connect",str(socket)],env=args,
                             input=payload,capture_output=True,check=True,timeout=150)
            raw=p.stdout.decode()
            headers,body=raw.replace("\r\n","\n").split("\n\n",1)
            pairs=dict(line.split(": ",1) for line in headers.splitlines() if ": " in line)
            assert int(pairs.get("Status","200").split()[0])==status,(headers,body)
            assert pairs.get("Content-Type")=="application/json; charset=utf-8",headers
            assert pairs.get("Cache-Control")=="private, no-store",headers
            assert TOKEN not in raw and "fixture-only" not in raw,raw
            call.metrics.append(dict(command=command,request_bytes=len(payload)+len(args["QUERY_STRING"].encode()),
                                     response_bytes=len(body.encode()),seconds=time.monotonic()-started))
            return json.loads(body)
        def resources():
            # Only the owned fixture PIDs. CPU includes waited children;
            # high-water RSS is process lifetime, not a per-request peak.
            def snapshot(pid):
                try:
                    directory=Path("/proc")/str(pid)
                    status=(directory/"status").read_text().splitlines()
                    hwm=int(next(x.split()[1] for x in status if x.startswith("VmHWM:")))
                    fields=(directory/"stat").read_text().rsplit(")",1)[1].split()
                    cpu=sum(int(fields[i]) for i in (11,12,13,14))/os.sysconf("SC_CLK_TCK")
                    return dict(cpu_seconds=round(cpu,3),rss_high_water_kib=hwm)
                except (OSError,ValueError,StopIteration,IndexError):
                    return None
            try:
                worker=int((Path("/proc")/str(proc.pid)/"task"/str(proc.pid)/"children").read_text().split()[0])
            except (OSError,ValueError,IndexError):worker=None
            try:database=int((work/"mysql.pid").read_text())
            except (OSError,ValueError):database=None
            return dict(fpm_worker=snapshot(worker) if worker else None,
                        mariadb=snapshot(database) if database else None)
        call.metrics=[]
        call.resources=resources
        yield call
    finally:
        if proc.poll() is None: proc.terminate()
        try: proc.wait(timeout=8)
        except subprocess.TimeoutExpired: proc.kill();proc.wait(timeout=5)


def qualify_api(work, env, cfg, cli, source_dump, policy, sql):
    app=work/"api-app"
    app.mkdir()
    for name in ("api.php","openapi.php"):
        shutil.copy2(ROOT/name,app/name)
    shutil.copytree(ROOT/"src",app/"src")
    (app/"scripts").mkdir()
    for name in ("generate_lifecycle_review_sql.php","generate_native_segment_preview.php","native_query_bundle.php","planning_queries.php","intelligence_queries.php","customer_queries.php","read_purchased_volume.php"):
        shutil.copy2(ROOT/"scripts"/name,app/"scripts"/name)
    (app/"config").mkdir(mode=0o700)
    config=app/"config"/"config.json"
    active=copy.deepcopy(cfg)
    for instance in active["instances"].values():
        instance.pop("fresh_for_seconds",None)  # CLI suite tests time-dependent staleness separately.
    configure_principal(active)
    observer="fixture-narrow-observer"
    configure_principal(active,observer,"observer",("read",),{"alpha":{}})

    def write(value):
        config.write_text(json.dumps(value))
        config.chmod(0o600)

    def stable(result):
        # Time-dependent presentation fields are not part of snapshot parity.
        return {k:{f:v for f,v in i.items() if f!="age_seconds"}
                for k,i in result.items()}

    # The native fixture resides outside the disposable app directory on
    # Dev; production has both native roots inside the site's open_basedir.
    native_roots=sorted({i["native_root"] for i in cfg["instances"].values()})
    before=source_dump()
    with fpm(work,env,app,native_roots) as request:
        write(cfg)
        assert request(status=503)["error"]["code"]=="api_not_configured"
        legacy=copy.deepcopy(cfg)
        legacy["api_token_sha256"]=hashlib.sha256(TOKEN.encode()).hexdigest()
        write(legacy)
        assert request(status=503)["error"]["code"]=="api_not_configured"
        # One-time cutover reuses the same digest, without adding coordination.
        write(active)
        assert request("campaign_operations","alpha",method="POST",
                       body={"operation":"prepare","mode":"segment"},status=403)["error"]["code"]=="capability_not_authorized"
        assert request(auth=None,status=401)["error"]["code"]=="authentication_required"
        assert request(auth="wrong",status=401)["error"]["code"]=="authentication_required"
        assert request("refresh",auth="wrong",method="POST",status=401)["ok"] is False
        assert request("refresh",status=405)["error"]["code"]=="method_not_allowed"
        assert request("status",method="POST",status=405)["ok"] is False
        assert request("unknown",status=400)["error"]["code"]=="unknown_command"
        assert request("status","unknown",status=400)["error"]["code"]=="unknown_instance"
        assert request(extra_query={"command[]":"status"},status=400)["ok"] is False
        assert request(extra_query={"instance[]":"alpha"},status=400)["ok"] is False
        capabilities=request("capabilities")
        assert capabilities["ok"] and capabilities["customer_identity"]["field"]=="customer_id"
        index=request("capabilities",extra_query={"query":json.dumps({"index":True})})
        focused=request("capabilities",extra_query={"query":json.dumps({"command":"campaign_operations","operation":"report"})})
        assert set(index["commands"])==set(capabilities["commands"])
        assert focused["commands"]["campaign_operations"]["operations"]=={"report":capabilities["commands"]["campaign_operations"]["operations"]["report"]}
        assert len(json.dumps(index))<len(json.dumps(capabilities))
        assert len(json.dumps(focused))<len(json.dumps(capabilities))
        assert request("capabilities",extra_query={"query":json.dumps({"command":"unknown"})},status=400)["ok"] is False
        assert set(request("status",auth=observer)["instances"])=={"alpha"}
        assert request("status","beta",auth=observer,status=403)["error"]["code"]=="instance_not_authorized"
        assert request("refresh",method="POST",auth=observer,status=403)["error"]["code"]=="capability_not_authorized"
        spec=request("openapi")
        assert spec["openapi"]=="3.0.3" and set(spec["paths"]["/api.php"])=={"get","post"}
        assert spec["x-ach-crm-commands"]==capabilities["commands"]
        assert request("capabilities",method="POST",status=405)["ok"] is False
        assert request("openapi",auth=None,status=401)["ok"] is False
        # Both URLs use the same dispatcher and private authentication.
        document=lambda **kw: request(entrypoint="openapi.php",**kw)
        assert document()==spec
        assert document(auth=observer)==spec
        assert document(auth=None,status=401)["error"]["code"]=="authentication_required"
        assert document(auth="wrong",status=401)["error"]["code"]=="authentication_required"
        assert document(method="POST",status=405)["error"]["code"]=="method_not_allowed"
        # The dedicated document URL cannot become a different command.
        assert document(command="status",instance="beta",auth=observer)==spec
        assert document(command="refresh",method="POST",status=405)["error"]["code"]=="method_not_allowed"
        assert document(extra_query={"command[]":"refresh"})==spec
        print("PASS dedicated authenticated OpenAPI document endpoint parity and fixed dispatch")
        catalogue=request("catalogue","alpha",extra_query={"query":json.dumps({"plan_id":7,"limit":1})})
        assert catalogue["ok"], catalogue
        assert catalogue["instances"]["alpha"]["page"]["rows"][0]["plan_id"]==7
        assert request("catalogue","alpha",extra_query={"query":json.dumps({"plan_id":"7"})},status=400)["ok"] is False
        print("PASS authenticated OpenAPI/capabilities and typed stored catalogue")
        for command in ("status","lifecycle","segments"):
            http=request(command)
            assert http["ok"]
            assert stable(http["instances"])==stable(cli(command,custom=active)),command
            single=request(command,"beta")
            assert set(single["instances"])=={"beta"}
            assert stable(single["instances"])==stable(cli(command,"beta",custom=active))
        # Planning is a live read-only projection, so source cutoff/query
        # digests can change between processes. Compare the stable facts.
        plan=request("planning","alpha")
        narrow_plan=request("planning","alpha",auth=observer)
        assert narrow_plan["ok"] and set(narrow_plan["instances"])=={"alpha"}
        assert narrow_plan["instances"]["alpha"]["profiles"]==plan["instances"]["alpha"]["profiles"]
        cli_plan=cli("planning","alpha",custom=active,raw=True)
        assert plan["ok"] and cli_plan["ok"] and plan["planning_policy"]==cli_plan["planning_policy"]
        for field in ("profiles","inventory","proposals"):
            assert plan["instances"]["alpha"][field]==cli_plan["instances"]["alpha"][field],field
        assert request("planning","alpha",method="POST",status=405)["ok"] is False
        opportunity=request("opportunities","alpha")
        cli_opportunity=cli("opportunities","alpha",custom=active,raw=True)
        assert opportunity["ok"] and cli_opportunity["ok"]
        assert opportunity["economic_scenarios"]==cli_opportunity["economic_scenarios"]
        assert opportunity["planning_policy"]==cli_opportunity["planning_policy"]
        for field in ("inventory","profiles","proposals","opportunity_signals","catalogue","economic_scenarios"):
            assert opportunity["instances"]["alpha"][field]==cli_opportunity["instances"]["alpha"][field],field
        boundary_models={m["id"]:m for m in opportunity["instances"]["alpha"]["economic_scenarios"]}
        for name,count,bps in (("synthetic-break-even-a",14,1400),("synthetic-break-even-b",100,10000)):
            exact=boundary_models[name]
            assert exact["break_even"]==dict(status="attainable",direction="at_least",
                                             conversion_bps=bps,whole_conversions=count),exact
            assert exact["expected_incremental_contribution_toman"]==0
        print("PASS authenticated HTTP exact break-even boundary parity")
        for model in capacity_projection_models():
            assert_projection_model(model,boundary_models[model["id"]])
        print("PASS authenticated HTTP exact projection and capacity parity")
        assert "private-synthetic-reference" not in json.dumps(opportunity)
        assert not request("opportunities","alpha",method="POST",status=405)["ok"]
        assert not request("opportunities","alpha",auth=None,status=401)["ok"]
        intelligence=request("intelligence","alpha")
        cli_intelligence=cli("intelligence","alpha",custom=active,raw=True)
        assert intelligence["ok"] and cli_intelligence["ok"]
        assert intelligence["instances"]["alpha"]["intelligence"]==cli_intelligence["instances"]["alpha"]["intelligence"]
        assert intelligence["instances"]["alpha"]["inventory"]==cli_intelligence["instances"]["alpha"]["inventory"]
        assert not request("intelligence","alpha",method="POST",status=405)["ok"]
        assert not request("intelligence","alpha",auth=None,status=401)["ok"]
        print("PASS actual FPM intelligence parity and read-only method/auth contract")

        for protection in (None, []):
            variant=copy.deepcopy(policy)
            variant["reservations"]=protection;variant["test_accounts"]=protection
            policy_command(config,"import",variant)
            http=request("planning","alpha")
            cli_result=cli("planning","alpha",custom=active,raw=True)
            assert http["ok"] and cli_result["ok"]
            assert http["planning_policy"]==cli_result["planning_policy"]
            assert http["instances"]["alpha"]["proposals"]==cli_result["instances"]["alpha"]["proposals"]
            assert all(p["conflict_coverage_complete"]==(protection is not None) and
                       (p["core_with_complete_configured_checks"] is None)==(protection is None)
                       for p in http["instances"]["alpha"]["proposals"])
        policy_command(config,"import",policy)
        sql("UPDATE growth_planning_proposal SET behaviors='{}' WHERE proposal_id='alpha-all'","growth_fixture")
        invalid_http=request("planning","alpha")
        invalid_cli=cli("planning","alpha",custom=active,ok=False,raw=True)
        assert invalid_http==invalid_cli and invalid_http["error"]["code"]=="planning_invalid_behaviors"
        capabilities=request("capabilities")
        assert capabilities["ok"] and capabilities["customer_identity"]["field"]=="customer_id"
        spec=request("openapi")
        assert spec["openapi"]=="3.0.3" and set(spec["paths"]["/api.php"])=={"get","post"}
        assert spec["x-ach-crm-commands"]==capabilities["commands"]
        assert request("capabilities",method="POST",status=405)["ok"] is False
        assert request("openapi",auth=None,status=401)["ok"] is False
        catalogue=request("catalogue","alpha",extra_query={"query":json.dumps({"plan_id":7,"limit":1})})
        assert catalogue["ok"], catalogue
        assert catalogue["instances"]["alpha"]["page"]["rows"][0]["plan_id"]==7
        assert request("catalogue","alpha",extra_query={"query":json.dumps({"plan_id":"7"})},status=400)["ok"] is False
        print("PASS authenticated OpenAPI/capabilities and typed stored catalogue")
        for command in ("status","lifecycle","segments"):
            assert request(command)["ok"]
        assert request("refresh","alpha",method="POST")["instances"]["alpha"]["refresh"]=="success"
        policy_command(config,"import",policy)
        write(active)
        assert request()["command"]=="status"
        # Actual FPM -> PHP CLI child and native query execution.
        first=request("refresh",method="POST")
        assert first["ok"] and all(i["refresh"]=="success" for i in first["instances"].values()),first
        assert request("refresh","third",method="POST")["ok"]
        last=request("lifecycle","alpha")["instances"]["alpha"]
        bad=copy.deepcopy(active)
        bad["instances"]["alpha"]["native_root"]=str(work/"missing")
        write(bad)
        partial=request("refresh",method="POST")
        assert not partial["ok"] and partial["instances"]["alpha"]["refresh"]=="failed"
        assert partial["instances"]["beta"]["refresh"]=="success"
        retained=request("lifecycle","alpha")["instances"]["alpha"]
        assert retained["source_cutoff"]==last["source_cutoff"] and retained["lifecycle"]==last["lifecycle"]
        assert retained["freshness"]=="last_good_after_failed"
        write(active)
        assert request("refresh","alpha",method="POST")["ok"]
        assert request("review",status=405)["error"]["code"]=="method_not_allowed"
        assert request("review_status",method="POST",status=405)["error"]["code"]=="method_not_allowed"
        assert request("review","alpha",method="POST",auth=None,status=401)["ok"] is False
        assert request("review","alpha",method="POST")["instances"]["alpha"]["review"]=="success"
        assert stable(request("review_status")["instances"])==stable(cli("review_status",custom=active))
        previous_review=stable(request("review_status")["instances"])
        previous=stable(request("status")["instances"])
    with fpm(work,env,app,native_roots,disabled="proc_open") as request:
        assert stable(request("status")["instances"])==previous
        assert request("planning",status=503)["error"]["code"]=="native_generator_process_unavailable"
        assert request("opportunities",status=503)["error"]["code"]=="native_generator_process_unavailable"
        assert request("intelligence",status=503)["error"]["code"]=="native_generator_process_unavailable"
        assert stable(request("review_status")["instances"])==previous_review
        assert request("review",method="POST",status=503)["error"]["code"]=="native_generator_process_unavailable"
        failed=request("refresh",method="POST",status=503)
        assert failed["error"]["code"]=="native_generator_process_unavailable",failed
        assert stable(request("status")["instances"])==previous
    assert source_dump()==before, "HTTP refresh modified source schema/data"
    print("PASS actual PHP-FPM/FastCGI, auth, methods, JSON parity, multi-instance refresh, partial/last-good, open_basedir and disabled-proc_open fallback, unchanged source data")
