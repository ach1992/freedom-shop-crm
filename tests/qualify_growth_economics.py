"""Exercise the economics workflow exclusively in the owned disposable fixture."""
import copy
import json
import subprocess
import tempfile
from pathlib import Path

from planning_fixture import economic_command
from test_economics import example_model, boundary_model, capacity_projection_models, assert_projection_model

ROOT=Path(__file__).resolve().parents[1]


def qualify_economics(cfg, call, sql, source_dump, policy_op, policy, config):
    before=source_dump()
    analytics=sql("SELECT * FROM growth_instance_state ORDER BY instance_key","growth_fixture")
    policy_hash=policy_op("status")["planning_policy"]
    initial=economic_command(config,"status")["economic_scenarios"]
    assert initial["scenario_count"]==0
    plan=call("planning",raw=True)
    empty=call("opportunities",raw=True)
    assert empty["economic_scenarios"]==initial and empty["planning_policy"]==plan["planning_policy"]
    life=call("lifecycle")
    for key,i in empty["instances"].items():
        assert not i["economic_scenarios"]
        assert i["inventory"]==plan["instances"][key]["inventory"]
        assert i["profiles"]==plan["instances"][key]["profiles"]
        assert i["proposals"]==plan["instances"][key]["proposals"]
        signals=i["opportunity_signals"]
        ages=life[key]["lifecycle"]["never_paid_registration_age"]
        pairs={"B1_never_paid_0_2":"0-2","B1_never_paid_3_30":"3-30",
               "B3_never_paid_31_90":"31-90","B3_never_paid_91_180":"91-180",
               "B4_never_paid_181_365":"181-365","B4_never_paid_over_365":"366+",
               "B_never_paid_registration_unknown":"unknown"}
        assert all(signals[k]["accounts"]==ages[a] for k,a in pairs.items()),(key,signals,ages)
        for signal,metric in (("D1_current_paid_volume90","current_volume90"),
                ("D1_current_paid_time90","current_time90"),("E_signup30","signup30"),
                ("E_signup30_known_positive_history","signup30_paid"),
                ("review_unknown_native_sale","unknown_native_sale_accounts")):
            assert signals[signal]["accounts"]==life[key]["lifecycle"]["totals"][metric],(key,signal)
        assert all(0<=v["known_reserved"]<=v["accounts"] and 0<=v["known_test"]<=v["accounts"] for v in signals.values())
    h=empty["instances"]["alpha"]["opportunity_signals"]
    assert h["A2_long_loyal_92_180"]["accounts"]==1
    assert h["A2_other_repeat_92_180"]["accounts"]==15
    assert h["A2_other_repeat_92_180"]["known_reserved"]==2
    assert h["A2_other_repeat_92_180"]["known_test"]==1
    assert h["B5_trial_marker_without_verified_delivery"]["accounts"]>=1
    assert h["C1_current_expiring7_no_auto"]["accounts"]>=1
    assert h["review_payment_or_service"]["accounts"]==0,h

    m=example_model()
    m.update(id="synthetic-core",proposal_id="alpha-all",hypothetical_population=None,catalogue_price_toman=100)
    unknown=copy.deepcopy(m)
    unknown.update(id="synthetic-third",instance="third",proposal_id=None,hypothetical_population=1000,plan_id=987,catalogue_price_toman=None)
    unknown["offer"]["traffic_toman"]=None
    missing=copy.deepcopy(m)
    missing.update(id="synthetic-missing-proposal",proposal_id="not-configured")
    boundary_a=dict(boundary_model(100,100,100,1400,0,0,0),id="synthetic-break-even-a")
    boundary_a["offer"]["conversion_bps"]=1400
    boundary_b=dict(boundary_model(100,14,100,1400,0,0,0),id="synthetic-break-even-b")
    projection_models=capacity_projection_models()
    reward=copy.deepcopy(m);reward["id"]="synthetic-reward-cost"
    reward["ordinary"]["service_reward_toman"]=0;reward["offer"]["service_reward_toman"]=100
    doc=dict(format_version=1,scenarios=[m,unknown,missing,boundary_a,boundary_b,reward,*projection_models])
    saved=economic_command(config,"import",doc)["economic_scenarios"]
    assert saved["scenario_count"]==len(doc["scenarios"])
    live=call("opportunities",raw=True)
    assert live["economic_scenarios"]==saved
    # P11 composes already qualified economic and acquisition owners without
    # copying forecasts into customer facts or changing either registry.
    review=call("decision_intelligence","alpha",raw=True,options=["--query="+json.dumps(dict(days=30,limit=3,context=["economics","acquisition"]))])
    assert review["context"]["economics"]["economic_scenarios"]==saved
    assert review["context"]["economics"]["instances"]["alpha"]["economic_scenarios"]==live["instances"]["alpha"]["economic_scenarios"]
    assert review["context"]["acquisition"]["cohort_days"]==[30]
    assert review["instances"]["alpha"]["decision"]["population"]["current_accounts"]==empty["instances"]["alpha"]["inventory"]["users"]
    assert not review["launch_authorized"] and review["planning_policy"]==policy_hash
    hs={x["id"]:x for x in live["instances"]["alpha"]["economic_scenarios"]}
    for name,count,bps in (("synthetic-break-even-a",14,1400),("synthetic-break-even-b",100,10000)):
        exact=hs[name]
        assert exact["break_even"]==dict(status="attainable",direction="at_least",
                                         conversion_bps=bps,whole_conversions=count),exact
        assert exact["expected_incremental_contribution_toman"]==0
        assert exact["expected_treatment_conversions"]==count
    print("PASS persisted exact break-even boundaries and zero incremental contribution")
    for model in projection_models:
        assert_projection_model(model,hs[model["id"]])
    print("PASS persisted exact capacity, funding, conversion and precision projections")
    r=hs["synthetic-core"]
    assert r["population_basis"]=="configured_proposal_core" and r["population"]==6 and (r["treatment"],r["control"])==(4,2),r
    assert r["catalogue"]["price_reference_status"]=="matches_reference"
    assert r["catalogue"]["observed"]["stored_catalogue_price_toman"]==100
    assert r["expected_incremental_contribution_toman"]==4*19-120
    rr=hs["synthetic-reward-cost"]
    assert rr["ordinary"]["expected_service_reward_per_conversion_toman"]==0,rr
    assert rr["offer"]["expected_service_reward_per_conversion_toman"]==100,rr
    assert rr["expected_incremental_contribution_toman"]==r["expected_incremental_contribution_toman"]-80,rr
    assert rr["funding_estimates"]["treatment_service_reward_credit_toman"]==80,rr
    assert r["offer"]["service_reward_cost_basis"]=="not_separately_stated_in_declared_cost_model",r
    assert r["estimate_only"] and not r["launch_authorized"]
    assert hs["synthetic-missing-proposal"]["population_basis"]=="proposal_not_found"
    u=live["instances"]["third"]["economic_scenarios"][0]
    assert u["population_basis"]=="hypothetical" and u["population"]==1000
    assert u["catalogue"]["price_reference_status"]=="plan_not_found" and u["offer"]["expected_unit_contribution_toman"] is None
    assert u["expected_incremental_contribution_toman"] is None
    assert "private-synthetic-reference" not in json.dumps(live)
    assert '"arms"' not in json.dumps(live)
    # Unknown protection remains distinct from verified empty.
    policy_op("import",dict(policy,reservations=None,test_accounts=None))
    partial=call("opportunities","alpha",raw=True)["instances"]["alpha"]
    assert all(v["known_reserved"] is None and v["known_test"] is None for v in partial["opportunity_signals"].values())
    assert next(x for x in partial["economic_scenarios"] if x["id"]=="synthetic-core")["population_basis"]=="proposal_evidence_incomplete"
    policy_op("import",policy)
    broken=copy.deepcopy(cfg);broken["instances"]["third"]["source"]["password"]="synthetic-wrong"
    partial=call("opportunities","alpha",custom=broken,raw=True,ok=False)
    assert partial["source_checks"]["third"]["error"]["stage"]=="source_connect"
    assert next(x for x in partial["instances"]["alpha"]["economic_scenarios"] if x["id"]=="synthetic-core")["population"] is None

    # Current catalogue changes are observations, not changes to the quote.
    sql("UPDATE server_plans SET price=101 WHERE id=7","sample_alpha_db")
    changed=call("opportunities","alpha")["alpha"]
    model=next(x for x in changed["economic_scenarios"] if x["id"]=="synthetic-core")
    assert model["catalogue"]["price_reference_status"]=="changed"
    assert model["scenario_sha256"]==r["scenario_sha256"]
    assert model["offer"]["assumptions"]==r["offer"]["assumptions"]
    sql("UPDATE server_plans SET price=100 WHERE id=7","sample_alpha_db")

    config.write_text(json.dumps(cfg))
    with tempfile.TemporaryDirectory(prefix="crm-economics-export-") as tmp:
        output=Path(tmp)/"model.json"
        economic_command(config,"export",output=output)
        original=output.read_bytes()
        assert output.stat().st_mode&0o777==0o600
        economic_command(config,"export",output=output,code="economic_output_not_created")
        assert output.read_bytes()==original
        assert economic_command(config,"import",json.loads(original))["economic_scenarios"]==saved
    bad=copy.deepcopy(doc);bad["scenarios"][1]["offer"]["refund_toman"]=999999
    economic_command(config,"import",bad,code="economic_refund_exceeds_payable")
    assert economic_command(config,"status")["economic_scenarios"]==saved
    # Induce a real storage failure on the second fixture model using the
    # intrinsic MariaDB TEXT byte capacity, after a first valid insertion.
    oversized=dict(m,id="zz-synthetic-storage-failure",evidence_ref="x"*70000)
    economic_command(config,"import",dict(format_version=1,scenarios=[m,oversized]),code="database_error")
    assert economic_command(config,"status")["economic_scenarios"]==saved
    snap=r"""
require "src/planning.php";mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$c=growthConfig($argv[1]);$r=growthConnect($c["analytics"]);
$r->query("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
$r->begin_transaction(MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
$p=growthJson(growthPlanningReadDocument($r));$m=growthJson(growthEconomicRead($r,$c));
growthEconomicImport($c,json_decode(stream_get_contents(STDIN),false,512,JSON_THROW_ON_ERROR));
if(growthJson(growthPlanningReadDocument($r))!==$p||growthJson(growthEconomicRead($r,$c))!==$m)exit(2);
$r->commit();$r->close();
if(growthJson(growthEconomicLoad($c))===$m)exit(3);
"""
    p=subprocess.run(["php","-r",snap,str(config)],cwd=ROOT,text=True,capture_output=True,
                     input=json.dumps(dict(format_version=1,scenarios=[m])),timeout=30)
    assert p.returncode==0,(p.returncode,p.stderr)
    assert economic_command(config,"import",doc)["economic_scenarios"]==saved
    # Simulate inconsistent identity in the disposable model, then restore
    # via the normal private import path. Other commands must still work.
    sql("UPDATE growth_economic_scenario SET scenario_id='synthetic-corrupt' WHERE scenario_id='synthetic-core'","growth_fixture")
    assert call("opportunities",ok=False,raw=True)["error"]["code"]=="economic_store_incomplete"
    assert call("planning",raw=True)["ok"]
    for command in ("status","lifecycle","segments"):assert call(command,raw=True)["ok"]
    economic_command(config,"import",doc)
    assert economic_command(config,"status")["economic_scenarios"]==saved
    assert policy_op("status")["planning_policy"]==policy_hash
    assert sql("SELECT * FROM growth_instance_state ORDER BY instance_key","growth_fixture")==analytics
    assert source_dump()==before
    print("PASS portfolio opportunity counts, native lifecycle/proposal parity, exact model sizing, quote drift, unknown/empty, private scenarios, rollback, consistent snapshot, isolated failures, no source or state writes")
    return doc
