"""Actual linked-stage source/detail parity, using the owned Native fixture."""
import copy
import json
import pathlib
import shutil
import subprocess

from qualify_growth_api import fpm, configure_principal
from qualify_campaign_operations import READ_TOKEN

ROOT = pathlib.Path(__file__).resolve().parents[1]


def qualify_stage_reads(work, env, payload, source_digest, peer_digest, crm_digest, native_result):
    app = work / "stage-read-api"
    app.mkdir()
    shutil.copy2(ROOT / "api.php", app / "api.php")
    shutil.copytree(ROOT / "src", app / "src")
    shutil.copytree(ROOT / "scripts", app / "scripts")
    (app / "config").mkdir(mode=0o700)
    cfg = copy.deepcopy(payload["crm"])
    configure_principal(cfg, READ_TOKEN, "observer", ("read",), {"fixture": {}})
    config = app / "config/config.json"
    config.write_text(json.dumps(cfg))
    config.chmod(0o600)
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
