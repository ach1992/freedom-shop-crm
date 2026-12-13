"""Extend the existing disposable native fixture, never a live source."""
import copy
import json
import hashlib
import subprocess
import tempfile
from pathlib import Path
import time
from planning_fixture import policy_command
from native_fixture import retained_attempt, temporary_paid_checkout


def planning_shape_cases(policy):
    """Exercise JSON shapes through both public entry points, not a PHP-array surrogate."""
    for field, code in (("reservations", "planning_invalid_reservations"),
                        ("test_accounts", "planning_invalid_identity_list")):
        for value in (False, True, {}, {"0": 3005}, 0, "", "[]"):
            bad = copy.deepcopy(policy)
            bad[field] = value
            yield bad, code
    for arm in ("treatment", "control"):
        for value in ({}, {"0": 3005}, False, None):
            bad = copy.deepcopy(policy)
            bad["reservations"][0][arm] = value
            yield bad, "planning_invalid_identity_list"
    for record in ([], False, None):
        bad = copy.deepcopy(policy)
        bad["reservations"] = [record]
        yield bad, "planning_invalid_reservation"
    bad = copy.deepcopy(policy)
    bad["proposals"] = {}
    yield bad, "planning_invalid_proposals"
    bad = copy.deepcopy(policy)
    bad["proposals"][0]["behaviors"] = {"0": "other_repeat"}
    yield bad, "planning_invalid_behaviors"


def qualify_allocation(cfg, policy):
    root = Path(__file__).resolve().parents[1]
    with tempfile.TemporaryDirectory(prefix="ach-allocation-fixture-") as tmp:
        d = Path(tmp)
        config, spec, output = (d / name for name in ("config.json","spec.json","preview.json"))
        cfg = copy.deepcopy(cfg)
        request = {"format_version":1,"splits":[
            {"proposal_id":p["id"],"seed":"synthetic-allocation","treatment_basis_points":7000}
            for p in policy["proposals"]]}
        def run(custom=cfg, current_policy=policy, request=request, dest=output, code=None):
            config.write_text(json.dumps(custom)); config.chmod(0o600)
            policy_command(config,"import",current_policy)
            spec.write_text(json.dumps(request)); spec.chmod(0o600)
            p = subprocess.run(["php",str(root/"scripts/prepare_allocation.php"),str(config),str(spec),str(dest)],
                               text=True,capture_output=True,timeout=120)
            assert "fixture-only" not in p.stdout+p.stderr
            result=json.loads(p.stdout)
            if code:
                assert p.returncode==1 and result["ok"] is False and result["error"]["code"]==code, result
                return result
            assert p.returncode==0 and result["ok"] is True, (p.stderr,result)
            assert dest.stat().st_mode & 0o777 == 0o600
            assert result["manifest_sha256"]==hashlib.sha256(dest.read_bytes()).hexdigest()
            assert not result["launch_authorized"]
            assert '"arms"' not in p.stdout and '"seed"' not in p.stdout
            return result, json.loads(dest.read_bytes())
        report, manifest = run()
        assert not manifest["launch_authorized"] and len(manifest["sources"])==3
        by_id={p["proposal_id"]:p for p in manifest["proposals"]}
        main=by_id["alpha-all"]
        assert set(main["arms"]["treatment"]+main["arms"]["control"])=={3007,3008,3010,3011,3013,3016}, main
        assert len(main["arms"]["treatment"])==4 and len(main["arms"]["control"])==2
        assert all(not p["arms"]["treatment"] and not p["arms"]["control"] and not p["comparison_available"]
                   for k,p in by_id.items() if k!="alpha-all")
        assert not set(main["arms"]["treatment"]) & set(main["arms"]["control"])
        _, second = run(dest=d/"repeat.json")
        assert [p["allocation_sha256"] for p in manifest["proposals"]]==[p["allocation_sha256"] for p in second["proposals"]]
        original=output.read_bytes()
        run(code="allocation_output_not_created")
        assert output.read_bytes()==original
        unknown=copy.deepcopy(policy);unknown["test_accounts"]=None
        run(current_policy=unknown,dest=d/"unknown.json",code="allocation_protection_evidence_incomplete")
        assert not (d/"unknown.json").exists()
        unavailable=copy.deepcopy(cfg);unavailable["instances"]["third"]["source"]["password"]="synthetic-wrong"
        run(custom=unavailable,dest=d/"broken.json",code="allocation_source_evidence_incomplete")
        assert not (d/"broken.json").exists()
        invalid=copy.deepcopy(request);invalid["splits"][0]["treatment_basis_points"]=False
        run(request=invalid,dest=d/"invalid.json",code="allocation_invalid_split")
        assert not (d/"invalid.json").exists()
        print("PASS exact private allocation: native checked core and immutable protection, split/seed/strata, empty comparison, deterministic arms, complete evidence, exclusive mode 0600, aggregate-only stdout")


def qualify_planning(cfg, call, sql, user, pay, order, source_dump, policy_op, config_path):
    now = int(time.time())
    # Additional tables are used by planning, not required by P1 refresh.
    for db in ("sample_alpha_db", "sample_beta_db", "third_bot"):
        for table in ("discounts","customer_segments"):
            sql(f"GRANT SELECT ON {db}.{table} TO '{db}_reader'@'localhost'")

    def candidate(db, uid, loyal=False):
        user(db, uid, 400)
        for days in ([320, 270, 230, 190, 150] if loyal else [245, 150]):
            pay(db, uid, days, 100, "RENEW_ACCOUNT" if days == 150 else "BUY_SUB")

    for uid in range(3001, 3017):
        candidate("sample_alpha_db", uid, loyal=uid == 3001)
    candidate("sample_beta_db", 3002)
    user("sample_beta_db", 3003, 300, "marketing_consent=0,marketing_revision=1,marketing_changed_at=UTC_TIMESTAMP(6)")
    user("sample_beta_db", 3012, 300)
    order("sample_beta_db", 3012)
    # Merely registered on the other brand is not a conflict.
    user("sample_beta_db", 3013, 300)
    order("sample_alpha_db", 3007)
    sql(f"UPDATE orders_list SET status=0,expire_date={now-86400} WHERE userid=3007", "sample_alpha_db")
    pay("sample_alpha_db", 3008, 7, 100, "RENEW_ACCOUNT", "expired")
    def literal(value):
        return "CONVERT(0x"+json.dumps(value,separators=(",",":")).encode().hex()+" USING utf8mb4)"
    def group(db,id_,definition):
        sql(f"INSERT INTO customer_segments(id,title,definition,revision) VALUES({id_},'fixture group',{literal(definition)},REPEAT('a',32))",db)
    def offer(db,id_,groups,active=True):
        cfg_=literal(dict(routes=["standard"],stack=False,segments=groups))
        sql(f"INSERT INTO discounts(id,hash_id,type,amount,expire_date,expire_count,rule_mode,rule_config,starts_at,is_active) "
            f"VALUES({id_},'synthetic-{id_}','percent',20,{now+86400},1,'coupon',{cfg_},0,{int(active)})",db)
    group("sample_alpha_db",31,dict(kind="all",conditions=[dict(kind="users",ids=[3009]),dict(kind="everyone")]))
    group("sample_alpha_db",32,dict(kind="users",ids=[3009]))
    group("sample_alpha_db",33,dict(kind="users",ids=[3011,3013]))
    group("sample_alpha_db",34,dict(kind="everyone"))
    offer("sample_alpha_db",31,[31,32])  # OR of groups with the same exact individual bound.
    offer("sample_alpha_db",32,[33])     # A cohort is not an individual offer.
    offer("sample_alpha_db",33,[31,34])  # An unbounded OR must not be narrowed to the singleton.
    group("sample_beta_db",31,dict(kind="users",ids=[3016]))
    offer("sample_beta_db",31,[31],active=False)
    # Published Native still supports mandatory Wallet predicates; these
    # are not the retired campaign/coupon authoring contract.
    def wallet_offer(db,id_,mode,config,classification="all",uid=None):
        target="NULL" if uid is None else str(uid)
        sql(f"INSERT INTO discounts(id,hash_id,type,amount,expire_date,expire_count,rule_mode,rule_config,"
            f"starts_at,is_active,audience_type,audience_user_id) VALUES({id_},'wallet-fixture-{id_}',"
            f"'amount',20,0,-1,'{mode}',{literal(config)},0,0,'{classification}',{target})",db)
    wallet_offer("sample_alpha_db",41,"gift",dict(audience=dict(kind="users",ids=[3011])))
    wallet_offer("sample_alpha_db",42,"topup",dict(segments=[33,34],audience=dict(kind="users",ids=[3013,3016])),
                 "user",3013)
    wallet_offer("sample_alpha_db",43,"gift",dict(segments=[31,34],audience=dict(kind="everyone")))
    wallet_offer("sample_alpha_db",44,"topup",dict(segments=[99]),"user",3013)
    wallet_offer("sample_alpha_db",45,"gift",dict(segments=[33]),"user",3016)
    wallet_offer("sample_alpha_db",46,"topup",dict(segments=[33]),"invalid")
    wallet_offer("sample_beta_db",41,"topup",dict(audience=dict(kind="users",ids=[3016])))
    order("sample_alpha_db", 3010)
    sql("UPDATE orders_list SET status=0 WHERE userid=3010", "sample_alpha_db")
    # Test both direct and pay-bound create-effect ownership. A cancelled
    # effect is not a pending entitlement; an unattached active effect is.
    def effect(db, uid, actor, pay_row="NULL", state="dispatching", ordinal=1):
        sql("INSERT INTO service_effects(pay_row_id,actor_userid,ordinal,operation_id,"
            "target_server_id,target_key,endpoint_sha256,plan_id,remote_username,"
            "requested_expire,requested_bytes,request_sha256,state)"
            f" VALUES({pay_row},{actor},{ordinal},MD5('effect-{uid}-{ordinal}'),2,'synthetic',"
            f"SHA2('endpoint',256),7,'synthetic-{uid}-{ordinal}',{now+86400},1024,SHA2('request',256),'{state}')", db)
    effect("sample_alpha_db", 3014, "3014")
    pay("sample_beta_db", 3015, 250, 100)
    # No current users row in the peer; legacy pay ownership still matters.
    payid = sql("SELECT id FROM pays WHERE user_id=3015", "sample_beta_db").strip()
    effect("sample_beta_db", 3015, "NULL", pay_row=payid)
    effect("sample_alpha_db", 3016, "3016", state="cancelled")
    # Isolated input must not require native group IDs or particular brands.
    policy = dict(format_version=1, reservations=[
        dict(campaign_id="synthetic-old", instance="beta", measurement_end=now+86400,
             treatment=[3005], control=[3004])
    ], test_accounts=[3006], proposals=[
        dict(id="alpha-all", instance="alpha", behaviors=["long_loyal", "other_repeat"],
             min_elapsed_days_exclusive=91, max_elapsed_days_inclusive=180),
        dict(id="alpha-loyal", instance="alpha", behaviors=["long_loyal"],
             min_elapsed_days_exclusive=91, max_elapsed_days_inclusive=180),
        dict(id="beta-all", instance="beta", behaviors=["other_repeat"],
             min_elapsed_days_exclusive=91, max_elapsed_days_inclusive=180),
    ])
    initial=policy_op("status")["planning_policy"]
    assert not initial["reservations_provided"] and not initial["test_accounts_provided"]
    # Fresh schema has no imported policy, yet profile-only planning works.
    assert call("planning","alpha",raw=True)["instances"]["alpha"]["proposals"]==[]
    policy_op("import",policy)
    call("refresh")
    stored = call("lifecycle")
    before = source_dump()
    snapshot = sql("SELECT instance_key,attempt_status,good_cutoff,SHA2(good_result,256) FROM growth_instance_state ORDER BY instance_key", "growth_fixture")
    result = call("planning", raw=True)
    assert result["ok"], result
    assert result["planning_policy"]["reserved_distinct_ids"] == 2
    for key, value in result["instances"].items():
        profiles = value["profiles"]
        assert sum(x["users"] for x in profiles) == value["inventory"]["users"]
        cohorts = {}
        for p in profiles:
            c = cohorts.setdefault(p["cohort"], dict(users=0, history_spend_toman=0, spend90_toman=0))
            for metric in c:
                c[metric] += p[metric]
        assert cohorts == {k: {m: v[m] for m in ("users", "history_spend_toman", "spend90_toman")}
                           for k, v in stored[key]["lifecycle"]["cohorts"].items()}, (key, cohorts)
    alpha = {p["proposal"]["id"]: p for p in result["instances"]["alpha"]["proposals"]}
    beta = result["instances"]["beta"]["proposals"][0]
    h = alpha["alpha-all"]
    assert h["matched_profile"] == 16, h
    assert h["screened_base"] == 15, h
    assert h["advisory_counts"]["recent_failed"]==1 and h["advisory_counts"]["stored_expired_order"]==1 and h["advisory_counts"]["inactive_future_order"]==1,h
    assert h["dispositions"] == dict(reserved_treatment=1, reserved_control=1, isolated_test=1,
        existing_personal_promotion=1, unattached_create_review=1, local_core=11), h
    assert h["local_core"] == 11 and h["other_instance_review"] == 3, h
    assert h["other_instance_flags"]["beta"] == {"suppressed": 1, "locally_valid_order": 1, "unattached_create": 1}, h
    assert h["other_instance_registered"] == 4 and h["prospective_overlap"] == 2, h
    assert h["other_instance_unknown"] == 0 and h["conflict_coverage_complete"], h
    assert h["core_with_complete_configured_checks"] == 6, h
    assert alpha["alpha-loyal"]["prospective_overlap"] == 1 and alpha["alpha-loyal"]["core_with_complete_configured_checks"] == 0
    assert beta["local_core"] == 1 and beta["prospective_overlap"] == 1 and beta["core_with_complete_configured_checks"] == 0, beta
    # The historical expired renewal belongs in the prospective core.
    # A genuinely current unresolved draft must still be classified by
    # the existing lifecycle owner, not confused with the past failure.
    sql(f"UPDATE pays SET state='pending_payment',draft_expires_at={now+86400} WHERE user_id=3008 AND state='expired'","sample_alpha_db")
    pending=call("planning","alpha",raw=True)["instances"]["alpha"]["proposals"][0]
    assert pending["matched_profile"]==15 and pending["core_with_complete_configured_checks"]==5,pending
    sql("UPDATE pays SET state='expired',draft_expires_at=NULL WHERE user_id=3008 AND state='pending_payment'","sample_alpha_db")
    assert call("planning","alpha",raw=True)["instances"]["alpha"]["proposals"][0]==h
    # Reuse the already-qualified proposal; a retained expired hosted claim
    # is current unresolved funding, while a closed attempt is historical.
    local_pay=int(sql("SELECT id FROM pays WHERE user_id=3008 AND state='expired'","sample_alpha_db"))
    def next_id(db,table):
        return int(sql(f"SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA='{db}' AND TABLE_NAME='{table}'"))
    local_next=next_id("sample_alpha_db","payment_attempts")
    aid=retained_attempt(lambda stmt:sql(stmt,"sample_alpha_db"),local_pay,"nowpayments","review",now,
        provider_status="partially_paid",pinned=True)
    try:
        current=call("planning","alpha",raw=True)["instances"]["alpha"]["proposals"][0]
        assert current["matched_profile"]==15 and current["core_with_complete_configured_checks"]==5,current
        sql(f"UPDATE payment_attempts SET stage='expired' WHERE id={aid}","sample_alpha_db")
        assert call("planning","alpha",raw=True)["instances"]["alpha"]["proposals"][0]==h
    finally:
        sql(f"DELETE FROM payment_attempts WHERE id={aid}; ALTER TABLE payment_attempts AUTO_INCREMENT={local_next}","sample_alpha_db")
    # A different brand has only retained registration until a submitted
    # receipt on a superseded invoice becomes current peer evidence.
    peer_pay_next=next_id("sample_beta_db","pays");peer_attempt_next=next_id("sample_beta_db","payment_attempts")
    pay("sample_beta_db",3013,7,100,"RENEW_ACCOUNT","service_superseded",suffix="-review")
    peer_pay=int(sql("SELECT id FROM pays WHERE user_id=3013 AND state='service_superseded'","sample_beta_db"))
    aid=retained_attempt(lambda stmt:sql(stmt,"sample_beta_db"),peer_pay,"bank_transfer","review",now,pinned=True)
    try:
        current=call("planning","alpha",raw=True)["instances"]["alpha"]["proposals"][0]
        assert current["matched_profile"]==16 and current["core_with_complete_configured_checks"]==5,current
        assert current["other_instance_flags"]["beta"]["pending_payment"]==1,current
        sql(f"UPDATE payment_attempts SET stage='cancelled' WHERE id={aid}","sample_beta_db")
        assert call("planning","alpha",raw=True)["instances"]["alpha"]["proposals"][0]==h
    finally:
        sql(f"DELETE FROM payment_attempts WHERE id={aid}; DELETE FROM pays WHERE id={peer_pay}; "
            f"ALTER TABLE payment_attempts AUTO_INCREMENT={peer_attempt_next}; ALTER TABLE pays AUTO_INCREMENT={peer_pay_next}","sample_beta_db")
    assert source_dump()==before
    print("PASS reviewer remediation: current expired hosted and superseded peer claims in shared proposal screening, closed attempts restored historical behavior",flush=True)
    # A recovered original invoice is not a current draft just because its
    # pinned draft deadline survives. Use old request dates so approved
    # recent-payment advisory policy is not conflated with this test.
    for database,uid in (("sample_alpha_db",3008),("sample_beta_db",3013)):
        for stage in ("cancelled","funded"):
            with temporary_paid_checkout(lambda stmt:sql(stmt,database),uid,now-60*86400,now,stage=stage):
                current=call("planning","alpha",raw=True)["instances"]["alpha"]["proposals"][0]
                if stage=="cancelled":
                    assert current==h,(database,stage,current)
                elif database=="sample_alpha_db":
                    assert current["matched_profile"]==15 and current["core_with_complete_configured_checks"]==5,current
                else:
                    assert current["matched_profile"]==16 and current["core_with_complete_configured_checks"]==5,current
                    flags=current["other_instance_flags"]["beta"]
                    assert flags["nonterminal_service"]==1 and "open_draft" not in flags and "pending_payment" not in flags,flags
            assert call("planning","alpha",raw=True)["instances"]["alpha"]["proposals"][0]==h
    assert source_dump()==before
    print("PASS R2-01 local and peer Planning: recovered paid checkout is resolved, funded nonterminal service remains independent",flush=True)
    # A stored peer order is not a current entitlement after local status
    # becomes inactive. No provider inspection or artificial date fence.
    sql("UPDATE orders_list SET status=0 WHERE userid=3012","sample_beta_db")
    expired_peer=call("planning","alpha",raw=True)["instances"]["alpha"]["proposals"][0]
    assert expired_peer["core_with_complete_configured_checks"]==7,expired_peer
    assert expired_peer["other_instance_advisory_flags"]["beta"]["stored_order_without_local_validity"]==1
    assert "locally_valid_order" not in expired_peer["other_instance_flags"]["beta"]
    sql("UPDATE orders_list SET status=1 WHERE userid=3012","sample_beta_db")
    assert call("planning","alpha",raw=True)["instances"]["alpha"]["proposals"][0]==h
    # One undated positive historical purchase does not erase the observed
    # dated purchase history or exclude this customer's matched proposal.
    original_stamp=int(sql("SELECT request_date FROM pays WHERE user_id=3008 AND state='expired'","sample_alpha_db"))
    sql("UPDATE pays SET state='paid',request_date=0 WHERE user_id=3008 AND state='expired'","sample_alpha_db")
    undated=call("planning","alpha",raw=True)["instances"]["alpha"]["proposals"][0]
    assert undated["core_with_complete_configured_checks"]==6 and undated["advisory_counts"]["unknown_event_dates"]==1,undated
    sql(f"UPDATE pays SET state='expired',request_date={original_stamp} WHERE user_id=3008 AND request_date=0","sample_alpha_db")
    assert call("planning","alpha",raw=True)["instances"]["alpha"]["proposals"][0]==h
    # Output contains no contact IDs, even with the exact private inputs.
    def no_customer_ids(value):
        if isinstance(value, dict):
            for k, v in value.items():
                assert k not in {"uid", "userid", "treatment", "control", "test_accounts", "reservations"}
                no_customer_ids(v)
        elif isinstance(value, list):
            for v in value:
                no_customer_ids(v)
    no_customer_ids(result)
    selected = call("planning", "alpha", raw=True)
    assert set(selected["instances"]) == {"alpha"} and set(selected["source_checks"]) == set(cfg["instances"])
    assert selected["instances"]["alpha"]["proposals"] == result["instances"]["alpha"]["proposals"]
    evidence=result["instances"]["alpha"]["personal_offer_evidence"]
    assert evidence==dict(individual_rules=1,individual_accounts=1,unresolved_rules=0,complete=True),evidence
    # The same projection owns peer checks, including explicit IDs with
    # no current local account. Missing group evidence remains unknown.
    sql("UPDATE discounts SET is_active=1 WHERE id=31","sample_beta_db")
    peer=call("planning","alpha",raw=True)["instances"]["alpha"]["proposals"][0]
    assert peer["other_instance_flags"]["beta"]["personal_promo"]==1,peer
    assert peer["core_with_complete_configured_checks"]==5,peer
    sql("UPDATE discounts SET is_active=0 WHERE id=31","sample_beta_db")
    sql("UPDATE discounts SET is_active=1 WHERE id IN (41,42,43,45)","sample_alpha_db")
    wallet=call("planning","alpha",raw=True)
    evidence=wallet["instances"]["alpha"]["personal_offer_evidence"]
    assert evidence==dict(individual_rules=3,individual_accounts=3,unresolved_rules=0,complete=True),evidence
    proposal=wallet["instances"]["alpha"]["proposals"][0]
    assert proposal["dispositions"]["existing_personal_promotion"]==3,proposal
    assert proposal["core_with_complete_configured_checks"]==4,proposal
    sql("UPDATE discounts SET is_active=1 WHERE id=41","sample_beta_db")
    peer=call("planning","alpha",raw=True)["instances"]["alpha"]["proposals"][0]
    assert peer["other_instance_flags"]["beta"]["personal_promo"]==1,peer
    assert peer["core_with_complete_configured_checks"]==3,peer
    sql("UPDATE discounts SET is_active=1 WHERE id IN (44,46)","sample_alpha_db")
    unknown=call("planning","alpha",ok=False,raw=True)["instances"]["alpha"]
    assert unknown["personal_offer_evidence"]["unresolved_rules"]==2,unknown["personal_offer_evidence"]
    assert unknown["proposals"][0]["core_with_complete_configured_checks"] is None
    sql("UPDATE discounts SET is_active=0 WHERE id BETWEEN 41 AND 46","sample_alpha_db")
    sql("UPDATE discounts SET is_active=0 WHERE id=41","sample_beta_db")
    print("PASS Native Wallet individual-offer projection: retained inline and mandatory UID, named OR, disjoint/dynamic scopes, peer and unknown group/category")
    sql("UPDATE customer_segments SET archived_at=NOW(6) WHERE id=31","sample_alpha_db")
    partial=call("planning","alpha",ok=False,raw=True)
    evidence=partial["instances"]["alpha"]["personal_offer_evidence"]
    assert not evidence["complete"] and evidence["unresolved_rules"]==2,evidence
    assert partial["instances"]["alpha"]["proposals"][0]["core_with_complete_configured_checks"] is None
    sql("UPDATE customer_segments SET archived_at=NULL WHERE id=31","sample_alpha_db")
    # Restore the exact fixture inputs; ordinary reporting is still read-only.
    assert call("planning","alpha",raw=True)["instances"]["alpha"]["proposals"]==selected["instances"]["alpha"]["proposals"]
    baseline=policy_op("status")["planning_policy"]
    # Import validates malformed shape/overlap before mutation. The
    # previous policy remains valid for every analytical consumer.
    for malformed, code in planning_shape_cases(policy):
        policy_op("import",malformed,code=code)
        assert policy_op("status")["planning_policy"]==baseline
    invalid=copy.deepcopy(policy)
    invalid["reservations"][0]["control"].append(3005)
    policy_op("import",invalid,code="planning_reservation_arm_overlap")
    invalid=copy.deepcopy(policy)
    invalid["proposals"][0]["min_elapsed_days_exclusive"]="91"
    policy_op("import",invalid,code="planning_invalid_elapsed_days")
    # Exercise a failure after a new reservation is written in the same
    # transaction: neither the new row nor replacement active set persists.
    changed=copy.deepcopy(policy)
    changed["reservations"][0]["control"]=[9999]
    changed["reservations"].insert(0,dict(campaign_id="new-before-failure",instance="alpha",
                                        treatment=[9901],control=[9902]))
    policy_op("import",changed,code="planning_immutable_reservation_mismatch")
    assert policy_op("status")["planning_policy"]==baseline
    assert sql("SELECT COUNT(*) FROM growth_campaign_reservation","growth_fixture").strip()=="1"
    assert sql("SELECT COUNT(*) FROM growth_campaign_arm","growth_fixture").strip()=="2"
    # Export is private, exclusive and round-trips through the same typed
    # import. No raw IDs appear in the aggregate command response.
    with tempfile.TemporaryDirectory(prefix="crm-policy-export-test-") as tmp:
        output=Path(tmp)/"policy.json"
        policy_op("export",output=output)
        assert output.stat().st_mode & 0o777==0o600
        saved=output.read_bytes()
        policy_op("export",output=output,code="planning_output_not_created")
        assert output.read_bytes()==saved
        assert policy_op("import",json.loads(saved))["planning_policy"]==baseline
    # A concurrent committed operator import must not alter an already
    # opened read snapshot; a new read observes the new complete policy.
    snapcode=r"""
require "src/planning.php";mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$c=growthConfig($argv[1]);$r=growthConnect($c["analytics"]);
$r->query("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
$r->begin_transaction(MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
$first=growthJson(growthPlanningReadDocument($r));
$p=json_decode(stream_get_contents(STDIN),false,512,JSON_THROW_ON_ERROR);
growthPlanningImport($c,$p);
if(growthJson(growthPlanningReadDocument($r))!==$first)exit(2);
$r->commit();$r->close();
if(growthJson(growthPlanningLoad($c))===$first)exit(3);
"""
    concurrent=copy.deepcopy(policy);concurrent["test_accounts"]=[3006,9903]
    p=subprocess.run(["php","-r",snapcode,str(config_path)],cwd=Path(__file__).resolve().parents[1],
                     text=True,input=json.dumps(concurrent),capture_output=True,timeout=30)
    assert p.returncode==0,(p.returncode,p.stderr)
    assert policy_op("status")["planning_policy"]["test_distinct_ids"]==2
    policy_op("import",policy)
    # Null/omission and known-empty remain distinct; archive preserves
    # immutable arms even when a record is explicitly not protected.
    bare=dict(format_version=1)
    policy_op("import",bare)
    assert sql("SELECT COUNT(*) FROM growth_campaign_reservation WHERE is_protected=1","growth_fixture").strip()=="1"
    assert sql("SELECT COUNT(*) FROM growth_planning_test_account","growth_fixture").strip()=="1"
    profile_only=call("planning","alpha",raw=True)
    assert profile_only["ok"] and profile_only["instances"]["alpha"]["proposals"]==[]
    assert profile_only["instances"]["alpha"]["profiles"]==result["instances"]["alpha"]["profiles"]
    for variant in (None,[]):
        changed=copy.deepcopy(policy)
        changed["reservations"]=variant;changed["test_accounts"]=variant
        policy_op("import",changed)
        current=call("planning","alpha",raw=True)
        assert current["planning_policy"]["reservations_provided"]==(variant is not None)
        assert current["planning_policy"]["test_accounts_provided"]==(variant is not None)
        assert all(p["conflict_coverage_complete"]==(variant is not None)
                   and (p["core_with_complete_configured_checks"] is None)==(variant is None)
                   for p in current["instances"]["alpha"]["proposals"])
        assert sql("SELECT COUNT(*) FROM growth_campaign_arm","growth_fixture").strip()=="2"
    policy_op("import",policy)
    assert policy_op("status")["planning_policy"]==baseline
    broken = copy.deepcopy(cfg)
    broken["instances"]["third"]["source"]["password"] = "synthetic-wrong"
    partial = call("planning", "alpha", ok=False, custom=broken, raw=True)
    assert partial["source_checks"]["third"]["error"]["stage"] == "source_connect"
    assert all(p["other_instance_unknown"] == p["local_core"] and p["core_with_complete_configured_checks"] is None
               for p in partial["instances"]["alpha"]["proposals"])
    # No inline legacy policy is accepted, even if it contains a valid policy.
    inline=copy.deepcopy(cfg);inline["planning"]=policy
    assert call("planning",ok=False,custom=inline,raw=True)["error"]["code"]=="config_contains_planning_data"
    # Direct database corruption is diagnosed rather than misreported as
    # verified empty; unrelated cached reads do not load planning policy.
    sql("UPDATE growth_planning_proposal SET behaviors='{}' WHERE proposal_id='alpha-all'","growth_fixture")
    assert call("planning","alpha",ok=False,raw=True)["error"]["code"]=="planning_invalid_behaviors"
    for command in ("status","lifecycle","segments"):
        assert call(command,raw=True)["ok"]
    policy_op("import",policy)
    qualify_allocation(cfg, policy)
    policy_op("import",policy)
    assert policy_op("status")["planning_policy"]==baseline
    assert source_dump() == before, "planning modified source data"
    assert sql("SELECT instance_key,attempt_status,good_cutoff,SHA2(good_result,256) FROM growth_instance_state ORDER BY instance_key", "growth_fixture") == snapshot, "planning modified analytical state"
    # Refresh has its normal independent write to the fixture analytics
    # state; check it after the no-write assertion above.
    assert call("refresh", "alpha")["alpha"]["refresh"] == "success"
    assert source_dump() == before
    print("PASS relational planning storage: fresh schema, import/export, immutable arms, transaction rollback and snapshot consistency, explicit coverage, no inline config fallback")
    print("PASS planning: inventory/cohort/financial parity, known historical dispositions, fixed-arm protection, cross-instance facts and overlap, incomplete inputs, selected instance, malformed JSON shapes, explicit empty vs unknown, non-planning independence, unchanged source and analytics state")

    return policy
