"""Actual adoption from exact managed bytes on a disposable CRM schema."""
import copy
import hashlib
import json
from pathlib import Path
import subprocess
import sys
import zipfile

ROOT=Path(__file__).resolve().parents[1]
sys.path.insert(0,str(ROOT/"scripts"))
from build_release import build

def qualify_update_adoption(work,env,cfg,payload,sql):
    assets=work/"adoption-assets";m=build("v0.1.0","HEAD",assets)
    app=work/"adoption-runtime";app.mkdir()
    with zipfile.ZipFile(assets/m["archive"]["name"]) as z:
        assert all(not Path(n).is_absolute() and ".." not in Path(n).parts for n in z.namelist())
        z.extractall(app)
    # An exact committed archive is essential to prove the adopted bytes.
    assert (app/"scripts/update.php").is_file(),"commit candidate before adoption qualification"
    conf=app/"config/config.json"
    config=copy.deepcopy(payload["crm"]);config["analytics"]["database"]="durable_fresh"
    conf.write_text(json.dumps(config));conf.chmod(0o600)
    original=conf.read_bytes()
    unmanaged=app/"config/private-synthetic.json";unmanaged.write_text('{"fixture":true}');unmanaged.chmod(0o600)
    manifest=assets/"freedom-shop-crm-v0.1.0.manifest.json"
    sha=hashlib.sha256(manifest.read_bytes()).hexdigest()
    def command(*args,ok=True):
        result=subprocess.run(["php",str(app/"scripts/update.php"),str(conf),*args],env=env,text=True,capture_output=True,timeout=40)
        r=json.loads(result.stdout)
        assert (result.returncode==0)==ok and r["ok"]==ok,(r,result.stderr)
        assert "fixture-only" not in result.stdout
        return r
    assert command("status")["installed"]["state"]=="unadopted"
    assert not (app/"config/.crm-runtime").exists()
    assert command("adopt",str(manifest),"0"*64,ok=False)["error"]["code"]=="release_manifest_digest_mismatch"
    assert not (app/"config/.crm-runtime").exists()
    adopted=command("adopt",str(manifest),sha)["installed"]
    assert adopted["verified"] and adopted["provenance"]=="manual" and adopted["version"] is None,adopted
    assert adopted["commit"]==m["commit"]
    assert command("status")["installed"]==adopted
    assert command("adopt",str(manifest),sha)["installed"]==adopted
    gate=app/"config/.crm-runtime"
    assert (gate/"installed.json").stat().st_mode&0o777==0o600
    assert not (gate/"activation.pending").exists()
    # Reformatting the manifest gives a distinct adoption identity. A
    # rejected identity has no effect on the running admission gate.
    reformatted=assets/"other-manifest.json";reformatted.write_text(json.dumps(m))
    new_sha=hashlib.sha256(reformatted.read_bytes()).hexdigest()
    assert command("adopt",str(reformatted),new_sha,ok=False)["error"]["code"]=="update_installation_already_adopted"
    assert not (gate/"activation.pending").exists()
    managed=app/"LICENSE";old=managed.read_bytes();managed.write_bytes(old+b"changed")
    drift=command("status")["installed"]
    assert not drift["verified"] and drift["files"]["mismatched"]==["LICENSE"],drift
    managed.write_bytes(old)
    assert command("status")["installed"]==adopted
    changed=copy.deepcopy(config);changed["analytics"]["database"]="durable_predecessor"
    conf.write_text(json.dumps(changed))
    wrong=command("status")["installed"]
    assert not wrong["verified"] and wrong["error"]["code"]=="update_installed_database_changed"
    conf.write_bytes(original)
    assert command("status")["installed"]==adopted and unmanaged.read_text()=='{"fixture":true}'
    assert sql("SELECT COUNT(*) FROM growth_operation","durable_predecessor").strip()=="2"
    print("UPDATE_ADOPTION_PASS exact managed archive, manual provenance, private identity, schema, same adoption replay, drift, changed database, preserved private files",flush=True)
