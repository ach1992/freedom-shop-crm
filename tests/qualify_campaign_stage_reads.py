"""Actual linked-stage source/detail parity, using the owned Native fixture."""
import copy
import json
import os
import pathlib
import shutil
import subprocess
import time
import uuid

from qualify_growth_api import fpm, configure_principal
from qualify_campaign_operations import READ_TOKEN, SECOND_ACTOR_TOKEN
from qualify_growth_api import TOKEN

ROOT = pathlib.Path(__file__).resolve().parents[1]


def qualify_stage_reads(work, env, payload, source_digest, peer_digest, crm_digest, native_result):
    app = work / "stage-read-api"
    app.mkdir()
    for name in ("api.php","owner.php"):
        shutil.copy2(ROOT / name, app / name)
    shutil.copytree(ROOT / "src", app / "src")
    shutil.copytree(ROOT / "scripts", app / "scripts")
    (app / "config").mkdir(mode=0o700)
    cfg = copy.deepcopy(payload["crm"])
    configure_principal(cfg, READ_TOKEN, "observer", ("read",), {"fixture": {}})
    configure_principal(cfg, TOKEN, "operator", ("read", "coordinate"),
                        {"fixture": {"actor": 9002, "primary": 9001}})
    configure_principal(cfg, SECOND_ACTOR_TOKEN, "second", ("read", "coordinate"),
                        {"fixture": {"actor": 9001, "primary": 9001}})

    runtime=os.environ.get("CRM_BROWSER_RUNTIME")
    if runtime:
        password_hash=subprocess.check_output(["php","-r","echo password_hash($argv[1],PASSWORD_DEFAULT);","synthetic-owner-password"],text=True)
        cfg["owner_web"]=dict(username="fixture-owner",password_hash=password_hash,
            capabilities=["read","maintain","coordinate"],instances={"fixture":{"actor":9002,"primary":9001}},
            public_url="https://fixture.local/owner.php")
    config = app / "config/config.json"
    config.write_text(json.dumps(cfg))
    config.chmod(0o600)
    if runtime:
        init=r"require $argv[1].'/src/runtime_gate.php'; growthGateMaintenance($argv[1],['kind'=>'fixture_init'],fn()=>true);"
        subprocess.run(["php","-r",init,str(app)],env=env,check=True,capture_output=True)
    supported = (pathlib.Path(payload["native"]) / "src/Broadcast/CampaignStages.php").is_file()
    if supported:
        p = subprocess.run(["php", str(ROOT / "tests/fixtures/native_operation_outcomes.php")],
            input=json.dumps(dict(payload, kind="campaign_stages", segment=native_result["segment"])),
            text=True, capture_output=True, env=env, timeout=60)
        assert p.returncode == 0, (p.stdout, p.stderr)
        ids = json.loads(p.stdout)
    else:
        ids = {"campaign": native_result["campaign"]}
    before = (source_digest(), peer_digest(), crm_digest())
    with fpm(work, env, app, [i["native_root"] for i in cfg["instances"].values()]) as request:
        def read(q):
            http = request("campaign_operations", "fixture", method="POST", auth=READ_TOKEN, body=q)
            p = subprocess.run(["php", str(app / "scripts/growth.php"), str(config),
                                "campaign_operations", "fixture"], input=json.dumps(q),
                               text=True, capture_output=True, env=dict(env, GROWTH_API_TOKEN=READ_TOKEN), timeout=60)
            assert p.returncode == 0, (p.stdout, p.stderr)
            assert http["ok"], http
            field = q["operation"]
            assert json.loads(p.stdout)[field] == http[field], http
            return http
        features = request("campaign_operations", "fixture", method="POST", auth=READ_TOKEN,
                           body={"operation": "capabilities", "source": True})
        assert features["ok"] and features["source_features"]["campaign_stages"] == ("supported" if supported else "unsupported"), features
        detail = read(dict(operation="detail", mode="campaign", id=ids["campaign"]))["detail"]
        projection = detail["campaign_stages"]
        if supported:
            assert projection["support"] == "supported", projection
            first, second = projection["items"]
            assert first["stage"]["key"] == ids["first_key"]
            assert first["rule"]["id"] == ids["first_rule"]
            assert first["occurrences"][0]["id"] == ids["occurrence"]
            assert second["stage"]["key"] == ids["second_key"] and not second["occurrences"]
            assert second["stage"]["conditions"]["conditions"][0]["stage"] == ids["first_key"]
            for mode, key in (("broadcast", "first_rule"), ("dispatch", "occurrence")):
                record = read(dict(operation="detail", mode=mode, id=ids[key]))["detail"]
                assert record["campaign_stage"]["campaign_id"] == ids["campaign"], record
                assert record["campaign_stage"]["stage_key"] == ids["first_key"], record
                listed = read(dict(operation="list", mode=mode, after=ids[key]-1))["list"]
                assert listed["campaign_stage_support"] == "supported"
                item = next(x for x in listed["items"] if int(x["id"]) == ids[key])
                assert item["campaign_stage"]["campaign_id"] == ids["campaign"], item
                assert item["campaign_stage"]["stage_key"] == ids["first_key"], item
            report = read(dict(operation="report", kind="rule", id=ids["first_rule"]))["report"]
            assert report["current"]["campaign_stage"]["campaign_id"] == ids["campaign"]
            assert report["occurrences"][0]["id"] == ids["occurrence"]
        else:
            assert projection == {"support": "unsupported", "items": None}, projection
        denied = request("campaign_operations", "peer", method="POST", auth=READ_TOKEN, status=403,
                         body=dict(operation="detail", mode="campaign", id=ids["campaign"]))
        assert denied["error"]["code"] == "instance_not_authorized"
    assert (source_digest(), peer_digest(), crm_digest()) == before
    print("CAMPAIGN_STAGE_READS_PASS", "linked stage identity, occurrence, prerequisite, observer parity and no writes" if supported else "older source explicit unsupported and no writes", flush=True)
    with fpm(work, env, app, [i["native_root"] for i in cfg["instances"].values()]) as request:
        def call(q, auth=TOKEN, status=200):
            return request("campaign_operations", "fixture", method="POST", auth=auth, status=status, body=q)
        def ok(r):
            assert r["ok"], r
            return r
        def prepare(mode, **fields):
            return ok(call(dict(operation="prepare", mode=mode, **fields)))
        def preview(draft, action, **fields):
            q=dict(operation="preview", operation_id=uuid.uuid4().hex, action=action, draft=draft, **fields)
            before=(source_digest(),peer_digest(),crm_digest())
            p=ok(call(q))["preview"]
            assert p["approval"] and before==(source_digest(),peer_digest(),crm_digest()),p
            return q,p
        def execute(q,p):
            result=ok(call(dict(q,operation="execute",approval=p["approval"])))
            assert result["state"]=="native_committed",result
            after=(source_digest(),peer_digest(),crm_digest())
            again=ok(call(dict(q,operation="execute",approval=p["approval"])))
            assert again["receipt"]==result["receipt"] and (source_digest(),peer_digest(),crm_digest())==after
            return result["receipt"]
        def transition(rule,verb):
            q=dict(operation="transition",action="preview",mode="broadcast",id=rule,
                   transition=verb,operation_id=uuid.uuid4().hex)
            p=ok(call(q))["preview"]
            result=ok(call(dict(q,action="execute",approval=p["approval"])))
            assert result["receipt"]["native_commit_acknowledged"],result
        def qualify_operations_browser():
            if not runtime:
                return
            from qualify_owner_browser import owner_browser_bridge,run_browser_fixture
            source_before=(source_digest(),peer_digest())
            with owner_browser_bridge(work,env,app) as base:
                output=run_browser_fixture(runtime,"owner_operations_browser.cjs",base)
            result=json.loads(next(line.removeprefix("OWNER_OPERATIONS_BROWSER_RESULT ")
                for line in output.splitlines() if line.startswith("OWNER_OPERATIONS_BROWSER_RESULT ")))
            p=request("operations","fixture",method="GET",auth=TOKEN,
                extra_query={"query":json.dumps({"action":"plan_inspect","plan_id":result["planId"]})})
            assert p["ok"] and p["plan"]["state"]=="completed" and p["plan"]["completed_steps"]==2,p
            steps=p["plan"]["steps"]
            assert [s["operation_id"] for s in steps]==[result["a"],result["b"]]
            assert steps[1]["intent"]["request"]["record"]["proposal_id"]==result["proposal"]
            assert all(s["intent"]["executed_by"]["transport"]=="web" and len(s["intent"]["attempts"])==1 for s in steps),steps
            assert source_before==(source_digest(),peer_digest())
        peer_before=peer_digest()
        if runtime:
            from qualify_owner_browser import owner_browser_bridge,run_browser_fixture
            source_before=source_digest()
            with owner_browser_bridge(work,env,app) as base:
                run_browser_fixture(runtime,"owner_stage_browser.cjs",base,json.dumps(dict(ids=ids,supported=supported)))
            assert source_digest()==source_before and peer_digest()==peer_before
        if not supported:
            draft=prepare("campaign")["draft"]
            assert "stages" not in draft
            failed=call(dict(operation="prepare",mode="campaign",id=ids["campaign"],copy=True))
            assert not failed["ok"] and failed["error"]["code"]=="operation_copy_unavailable",failed
            assert (source_digest(),peer_digest(),crm_digest())==before
            print("CAMPAIGN_STAGE_AUTHORING_OLD_PASS explicit unsupported with no writes",flush=True)
            qualify_operations_browser()
            return
        assert call(dict(operation="prepare",mode="campaign",id=ids["campaign"],copy=True),auth=READ_TOKEN,status=403)["error"]["code"]=="capability_not_authorized"
        parent=ids["campaign"]
        source=prepare("campaign",id=parent,copy=True)
        copied=source["draft"]
        assert copied["id"] is None and copied["revision"] is None and copied["remaining"]==8,copied
        assert copied["stages"][0]["key"]!=ids["first_key"]
        assert copied["stages"][1]["conditions"]["conditions"][0]["stage"]==copied["stages"][0]["key"]
        # Terminal first stage must survive JSON/CRM canonicalization.
        edit=prepare("campaign",id=parent,stage_only=True)["draft"]
        edit["stages"][1]["message"]["title"]="Revised reminder"
        q,p=preview(edit,"apply")
        assert p["facts"]["campaign_stages"]["items"][0]["terminal"]
        assert p["facts"]["campaign_stages"]["items"][1]["observed_deliverable"] is None
        assert execute(q,p)["id"]==parent
        updated=ok(call(dict(operation="detail",mode="campaign",id=parent)))["detail"]["campaign_stages"]["items"]
        assert updated[0]["occurrences"][0]["id"]==ids["occurrence"] and updated[0]["stage"]["revision"]==edit["stages"][0]["revision"]
        assert updated[1]["stage"]["message"]["title"]=="Revised reminder"
        assert updated[1]["stage"]["revision"]!=edit["stages"][1]["revision"]
        before=(source_digest(),peer_digest(),crm_digest())
        stale=call(dict(operation="preview",operation_id=uuid.uuid4().hex,action="save",draft=copied,copy_source=source["copy_source"]))
        assert not stale["ok"] and stale["error"]["code"]=="operation_copy_source_changed",stale
        assert (source_digest(),peer_digest(),crm_digest())==before
        second_rule=updated[1]["rule"]["id"]
        for verb,state in (("pause","paused"),("resume","active"),("pause","paused"),("reapprove","active")):
            transition(second_rule,verb)
            observed=ok(call(dict(operation="detail",mode="broadcast",id=second_rule)))["detail"]
            assert observed["state"]==state,observed
        # A partial copy explicitly retains unresolved original dependency.
        source=prepare("campaign",id=parent,copy=True,stage_keys=[ids["second_key"]])
        d=source["draft"];assert len(d["stages"])==1
        assert d["stages"][0]["conditions"]["conditions"][0]["stage"]==ids["first_key"]
        assert d["copy_stage_selection"]=={"included":1,"omitted":1}
        d["start"]=0;d["end"]=None;d["relative_duration"]=600
        q,p=preview(d,"save",copy_source=source["copy_source"])
        assert p["facts"]["draft_only"] and p["facts"]["business_validation_pending"]
        assert p["facts"]["copy_review"]["unresolved_prerequisites"]==[{"stage_key":d["stages"][0]["key"],"prerequisite_key":ids["first_key"]}]
        saved=execute(q,p)
        assert saved["kind"]=="draft"
        readback=ok(call(dict(operation="prepare",saved_key=saved["working_key"])))
        assert readback["draft"]["id"] is None and readback["draft"]["stages"][0]["key"]==d["stages"][0]["key"]
        assert not call(dict(operation="prepare",saved_key=saved["working_key"]),auth=SECOND_ACTOR_TOKEN)["ok"]
        saved_args=dict(saved_key=saved["working_key"],saved_revision=saved["revision"])
        blocked=call(dict(operation="preview",operation_id=uuid.uuid4().hex,action="activate",draft=readback["draft"],**saved_args))
        assert not blocked["ok"] and blocked["error"]["code"]=="campaign_stage_dependency_unresolved",blocked
        # Resolve the authored prerequisite, then approve a distinct activation.
        draft=readback["draft"];draft["stages"][0]["conditions"]=None
        q,p=preview(draft,"activate",**saved_args)
        committed=execute(q,p);assert committed["kind"]=="promotion" and committed["id"]!=parent
        actual=ok(call(dict(operation="detail",mode="campaign",id=committed["id"])))["detail"]["campaign_stages"]["items"]
        assert len(actual)==1 and actual[0]["stage"]["key"]==draft["stages"][0]["key"] and not actual[0]["occurrences"]
        # A normal new campaign can author stages without copying.
        d=prepare("campaign")["draft"]
        d.update(title="New CRM stage campaign",type="percent",amount=6,start=0,end=None,relative_duration=600,remaining=9)
        d["config"]["segments"]=[native_result["segment"]]
        message=prepare("broadcast")["draft"]
        message.update(title="New authored stage",group="campaign")
        message["content"].update(type="text",text="New authored stage",text_html="New authored stage")
        d["stages"]=[dict(key=uuid.uuid4().hex,revision=None,message=message,
            timing=dict(anchor="end",value=-30,grace_seconds=300),conditions=None)]
        q,p=preview(d,"activate")
        created=execute(q,p)
        actual=ok(call(dict(operation="detail",mode="campaign",id=created["id"])))["detail"]["campaign_stages"]["items"]
        assert actual[0]["stage"]["key"]==d["stages"][0]["key"] and not actual[0]["occurrences"]
        # Standalone copies are draft-only and retain no occurrence identity.
        for mode,identity in (("broadcast",native_result["automation"]),("dispatch",native_result["broadcast"])):
            source=prepare(mode,id=identity,copy=True);draft=source["draft"]
            assert draft["mode"]=="broadcast" and draft["id"] is None and draft["revision"] is None
            q,p=preview(draft,"save",copy_source=source["copy_source"])
            assert execute(q,p)["kind"]=="draft"
        assert peer_digest()==peer_before
        print("CAMPAIGN_STAGE_AUTHORING_PASS actual stage-only edit, terminal identity, copy provenance and stale source, omitted dependency, draft receipt replay, distinct activation and stage lifecycle",flush=True)
        qualify_operations_browser()
