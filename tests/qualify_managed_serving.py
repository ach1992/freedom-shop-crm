"""Isolated Nginx/PHP-FPM qualification of the real managed-byte and gate code.

Synthetic runtime payloads, real stable entrypoints and activation helpers.
No real installation, database, network listener, service reload, or release.
"""
from concurrent.futures import ThreadPoolExecutor
import hashlib
import json
import os
from pathlib import Path
import shutil
import subprocess
import tempfile
import time

ROOT=Path(__file__).resolve().parents[1]

def digest(data):
    return hashlib.sha256(data).hexdigest()

def manifest(files):
    members={name:dict(size=len(data),sha256=digest(data)) for name,data in files.items()}
    return dict(members=members,migrations={},runtime_sha256=digest("".join(
        f"{members[n]['sha256']}  {n}\n" for n in sorted(members)).encode()))

def put(root,files):
    for name,data in files.items():
        p=root/name;p.parent.mkdir(mode=0o700,parents=True,exist_ok=True)
        p.write_bytes(data);p.chmod(0o600)

def qualify(fpm,mode):
    with tempfile.TemporaryDirectory(prefix="crm-serve-") as tmp:
        work=Path(tmp);app=work/"app";app.mkdir(mode=0o700)
        gate=app/"config/.crm-runtime";gate.mkdir(mode=0o700,parents=True)
        stage=gate/"stage";stage.mkdir(mode=0o700)
        backup=gate/"previous";backup.mkdir(mode=0o700)
        wrappers={n:(ROOT/n).read_bytes() for n in ("api.php","owner.php","openapi.php",
                  "scripts/growth.php","src/runtime_gate.php")}
        def files(value):
            body=("<?php if (!array_key_exists('growth_runtime_lease',$GLOBALS)) exit(1);"
                  " $v=require dirname(__DIR__).'/logic.php';"
                  " usleep(30000); echo json_encode(['body'=>'"+value+"','logic'=>$v,"
                  "'serving'=>$GLOBALS['growth_runtime_serving'],'pid'=>getmypid()]);").encode()
            result=dict(wrappers)
            for name in ("api.php","owner.php","growth.php"):result["src/entry/"+name]=body
            result["src/logic.php"]=("<?php return '"+value+"';").encode()
            if value=="old":result["src/obsolete.php"]=b"<?php return 1;"
            else:result["src/new.php"]=b"<?php return 2;"
            return result
        old,new=files("old"),files("new")
        put(app,old);put(stage,new)
        (app/"config/config.json").write_text("private synthetic")
        (app/"src/unmanaged.php").write_text("unmanaged synthetic")
        q=dict(app=str(app),stage=str(stage),backup=str(backup),before=manifest(old),after=manifest(new))
        def maintenance(body,kind="update",**kw):
            code=("require 'src/update_files.php';require 'src/update_state.php';"
                  "$q=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);"
                  "$run=function()use($q){"+body+"};try {growthGateMaintenance($q['app'],"
                  "['kind'=>$q['kind']],$run);}catch(Throwable $e){echo growthJson(['error'=>$e->getMessage()]);}")
            r=subprocess.run(["php","-r",code],cwd=ROOT,input=json.dumps(dict(q,kind=kind,**kw)),
                             text=True,capture_output=True,check=True,timeout=30)
            return json.loads(r.stdout)
        publish="growthUpdatePublishServing($q['app'],$q['before'],$q['after'],$q['generation'])"
        first=maintenance("echo growthJson(growthUpdatePublishServing($q['app'],$q['before'],$q['before'],$q['generation']));",
                          kind="initial",generation="1"*32)
        assert first["runtime_sha256"]==q["before"]["runtime_sha256"],first
        logs=work/"logs";logs.mkdir()
        cache=work/"cache";cache.mkdir()
        sock=work/"fpm.sock";http=work/"http.sock"
        conf=work/"fpm.conf";ng=work/"nginx.conf"
        options="" if mode=="memory" else (
            f"php_admin_value[opcache.file_cache] = {cache}\n"
            f"php_admin_value[opcache.file_cache_only] = {int(mode=='disk')}\n")
        conf.write_text(f"[global]\npid = {work}/fpm.pid\nerror_log = {logs}/fpm.log\ndaemonize = no\n"
                        f"[crm]\nlisten = {sock}\npm = static\npm.max_children = 2\n"
                        "php_admin_value[opcache.enable] = 1\nphp_admin_value[opcache.validate_timestamps] = 0\n"
                        "php_admin_value[opcache.file_update_protection] = 0\n"+options)
        ng.write_text(f"daemon off;\nmaster_process off;\npid {work}/nginx.pid;\nerror_log {logs}/nginx.log;\n"
                      "events {}\nhttp { access_log off; "
                      f"server {{ listen unix:{http}; root {app}; "
                      "location ~ ^/(api|owner|openapi)\\.php$ { "
                      f"fastcgi_pass unix:{sock}; "
                      "fastcgi_param SCRIPT_FILENAME $document_root$fastcgi_script_name; "
                      "fastcgi_param REQUEST_METHOD $request_method; "
                      "fastcgi_param QUERY_STRING $query_string; } location / { return 404; } } }\n")
        procs=[]
        def start(argv,path):
            proc=subprocess.Popen(argv,stdout=subprocess.DEVNULL,stderr=subprocess.DEVNULL)
            procs.append(proc)
            for _ in range(200):
                if proc.poll() is not None:raise RuntimeError(f"fixture process exited: {argv[0]}")
                if path.is_socket():return
                time.sleep(.025)
            raise RuntimeError(f"fixture socket missing: {path}")
        def http_get(path):
            r=subprocess.run(["curl","--silent","--show-error","--max-time","10","--unix-socket",str(http),
                              "--write-out","\n%{http_code}","http://localhost/"+path],
                             text=True,capture_output=True,check=True)
            data,status=r.stdout.rsplit("\n",1)
            return int(status),data
        def cli():
            return subprocess.run(["php",str(app/"scripts/growth.php")],text=True,capture_output=True,timeout=15)
        def verify(value,sha,gen):
            # Concurrent probes use both workers in this exact private pool.
            with ThreadPoolExecutor(max_workers=6) as pool:
                results=list(pool.map(http_get,["api.php","owner.php","openapi.php"]*4))
            pids=set()
            for status,data in results:
                assert status==200,(status,data,mode)
                obj=json.loads(data)
                assert (obj["body"],obj["logic"])==(value,value),obj
                assert obj["serving"]==dict(generation=gen,runtime_sha256=sha),obj
                pids.add(obj["pid"])
            assert len(pids)==2,pids
            c=cli();assert c.returncode==0,c.stderr
            obj=json.loads(c.stdout)
            assert obj["body"]==obj["logic"]==value and obj["serving"]["generation"]==gen,obj
        try:
            start([fpm,"--nodaemonize","--fpm-config",str(conf)],sock)
            start(["nginx","-p",str(work)+"/","-c",str(ng)],http)
            verify("old",q["before"]["runtime_sha256"],"1"*32)
            prepared=maintenance("echo growthJson(growthUpdatePrepareManaged($q['app'],$q['before'],$q['after'],$q['stage'],$q['backup']));")
            assert prepared["after"]==q["after"]["runtime_sha256"],prepared
            interrupted=maintenance("copy($q['stage'].'/src/entry/api.php',$q['app'].'/src/entry/api.php');"
                                    "throw new RuntimeException('fixture_interrupted');")
            assert interrupted==dict(error="fixture_interrupted") and (gate/"activation.pending").exists(),interrupted
            for path in ("api.php","owner.php","openapi.php"):
                status,_=http_get(path);assert status==503,(path,status,mode)
            c=cli();assert c.returncode==1 and json.loads(c.stdout)["error"]["code"]=="runtime_maintenance_in_progress",c
            for path in ("config/config.json","config/.crm-runtime/serving.json","src/entry/api.php"):
                status,_=http_get(path);assert status==404,(path,status)
            transition="growthUpdateTransitionManaged($q['app'],$q['before'],$q['after'],$q['stage'],$q['backup'],$q['prepared']"
            result=maintenance(transition+");echo growthJson("+publish+");",prepared=prepared,generation="2"*32)
            assert result["runtime_sha256"]==q["after"]["runtime_sha256"],result
            assert not (gate/"activation.pending").exists() and not (app/"src/obsolete.php").exists()
            verify("new",q["after"]["runtime_sha256"],"2"*32)
            result=maintenance(transition+",true);echo growthJson(growthUpdatePublishServing($q['app'],$q['after'],$q['before'],$q['generation']));",
                               kind="reverse",prepared=prepared,generation="3"*32)
            assert result["runtime_sha256"]==q["before"]["runtime_sha256"],result
            assert not (app/"src/new.php").exists() and (app/"src/obsolete.php").exists()
            verify("old",q["before"]["runtime_sha256"],"3"*32)
            assert (app/"config/config.json").read_text()=="private synthetic"
            assert (app/"src/unmanaged.php").read_text()=="unmanaged synthetic"
            print(f"MANAGED_SERVING_PASS {mode} timestamps=off, two FPM workers, actual entrypoints, blocked interrupted transition, CLI, private paths, forward/reverse generation",flush=True)
        except BaseException:
            for path in logs.iterdir():
                print(path.name,path.read_text(errors="replace")[-4000:],flush=True)
            raise
        finally:
            for proc in reversed(procs):
                if proc.poll() is None:proc.terminate()
                try:proc.wait(timeout=5)
                except subprocess.TimeoutExpired:proc.kill();proc.wait()

if __name__=="__main__":
    version=subprocess.check_output(["php","-r","echo PHP_MAJOR_VERSION,'.',PHP_MINOR_VERSION;"],text=True)
    fpm=shutil.which("php-fpm"+version) or shutil.which("php-fpm")
    if not fpm or not shutil.which("nginx"):raise SystemExit("PHP-FPM and Nginx are required")
    for mode in ("memory","memory-disk","disk"):qualify(fpm,mode)
    print("MANAGED_SERVING_ALL_PASS",flush=True)
