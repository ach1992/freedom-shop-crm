"""P12 authenticated coordination acceptance on the existing disposable fixture."""
import copy
import json
import os
import pathlib
import shutil
import subprocess
import time
import uuid
from concurrent.futures import ThreadPoolExecutor

from qualify_growth_api import fpm, TOKEN, configure_principal
from native_fixture import optional_insert_fields, retained_attempt, temporary_paid_checkout

ROOT = pathlib.Path(__file__).resolve().parents[1]
READ_TOKEN = "fixture-read-only"
DENIED_TOKEN = "fixture-native-denied"
SECOND_ACTOR_TOKEN = "fixture-second-authorized-actor"


def qualify_commercial_contracts(request, cli, native, source_digest, peer_digest, journal_digest):
    """Actual Native contract probe, exact quote choices, and read-only parity."""
    before=(source_digest(),peer_digest(),journal_digest())
    q={"operation":"capabilities","source":True}
    result=request("campaign_operations","fixture",method="POST",auth=READ_TOKEN,body=q)
    assert result["ok"],result
    contract=result["source_contracts"]
    assert cli(q,token=READ_TOKEN)["source_contracts"]==contract
    assert contract["availability"]=="not_evaluated",contract
    assert request("campaign_operations","peer",method="POST",auth=READ_TOKEN,body=q,status=403)["error"]["code"]=="instance_not_authorized"
    caps=request("capabilities",auth=READ_TOKEN,extra_query={"query":json.dumps({"command":"commercial_quote"})})
    assert caps["ok"],caps
    base={"route":"standard","plan_id":7,"customer_id":1001}
    def quotes(requests,scenario=None,**extra):
        body=dict(requests=requests,view="rows",**extra)
        if scenario is not None: body["scenario"]=scenario
        result=request("commercial_quote","fixture",method="POST",auth=READ_TOKEN,body=body)
        assert result["ok"],result
        return result["quote"]
    normal=quotes([base])
    assert normal["page"]["rows"][0]["ordinary"]["final_price_toman"]==60,normal
    payment=contract["payment_choices"]
    conditions=contract["commercial_conditions"]
    lifecycle=contract["lifecycle_conditions"]
    if not (native/"src/Finance/CommercialConditions.php").exists():
        assert conditions=={"support":"unsupported","domains":None},conditions
        assert payment=={"support":"unsupported","service":None,"topup":None},payment
        assert lifecycle=={"support":"unsupported","kinds":None},lifecycle
        unavailable=request("commercial_quote","fixture",method="POST",auth=READ_TOKEN,
            body={"requests":[dict(base,payment={"method":"wallet","network":None})],"view":"rows"})
        assert not unavailable["ok"],unavailable
    else:
        assert conditions["support"]==payment["support"]==lifecycle["support"]=="supported",contract
        choices={(x["method"],x["network"]):x for x in payment["service"]}
        for key,known in [(("wallet",None),True),(("nowpayments",None),False),(("manual_usdt","TRC20"),True)]:
            assert choices[key]["network_known"] is known,choices
        assert all(x["method"]!="wallet" for x in payment["topup"]),payment
        wallet={"method":"wallet","network":None}
        hosted={"method":"nowpayments","network":None}
        trx={"method":"manual_usdt","network":"TRC20"}
        scenario={"mode":"campaign","terms":{"title":"Synthetic payment conditions","type":"percent","amount":70,
                  "priority":100,"remaining":100,"limit":1,"config":{"routes":["standard"],"stack":True,
                  "transaction_conditions":{"kind":"transaction_method","value":["wallet"]}}},
                  "prospective_group":{"kind":"users","ids":[1001]}}
        cases=[dict(base,payment=wallet),dict(base,payment=hosted),dict(base,payment=trx),base]
        answer=quotes(cases,scenario)
        rows=answer["page"]["rows"]
        assert rows[0]["prospective"]["final_price_toman"]==30,rows[0]
        assert rows[1]["prospective"]["final_price_toman"]==60,rows[1]
        assert rows[2]["prospective"]["final_price_toman"]==60,rows[2]
        for row,expected in zip(rows[:3],[True,False,True]):
            assert row["ordinary"]["payment"]["selected"]["network_known"] is expected,row
        scenario["terms"]["config"]["transaction_conditions"]={"kind":"transaction_network","value":["TRC20"],"negated":True}
        net=quotes(cases[:3],scenario)["page"]["rows"]
        assert net[0]["prospective"]["final_price_toman"]==30,net[0]
        assert net[2]["prospective"]["final_price_toman"]==60,net[2]
        assert net[1]["prospective"]["final_price_toman"] is None,net[1]
        assert net[1]["prospective"]["conditional_price_toman"] is not None,net[1]
        dimensions=["ordinary_payment_method","ordinary_payment_network","ordinary_payment_network_known","prospective_final_price_toman","prospective_conditional_price_toman"]
        dist=request("commercial_quote","fixture",method="POST",auth=READ_TOKEN,
            body={"requests":cases[:3],"scenario":scenario,"view":"distribution","group_by":dimensions})
        assert dist["ok"],dist
        grouped=dist["quote"]["page"]["rows"]
        assert len(grouped)==3,grouped
        hosted_row=next(r for r in grouped if r["dimensions"]["ordinary_payment_method"]=="nowpayments")
        assert hosted_row["dimensions"]["ordinary_payment_network_known"] is False,hosted_row
        assert hosted_row["dimensions"]["prospective_final_price_toman"] is None,hosted_row
        for kind,basis,status in [("service_lifecycle","current","completed"),("payment_lifecycle","event","credited")]:
            leaf={"kind":kind,"basis":basis,"status":status,"operator":"at_least","value":1}
            for negated in (False,True):
                tree={"kind":"all","conditions":[{"kind":"users","ids":[1001]},dict(leaf,negated=True) if negated else leaf]}
                observed=request("audience_preview","fixture",method="POST",auth=READ_TOKEN,body={"definition":tree})
                assert observed["ok"],observed
    reward_supported=(native/"src/Finance/ServiceRewards.php").is_file()
    expected_support="supported" if reward_supported else "unsupported"
    assert contract["service_rewards"]["support"]==expected_support,contract
    assert normal["reward_evidence"]["support"]==expected_support,normal
    reward_list={"operation":"list","mode":"reward"}
    listed=request("campaign_operations","fixture",method="POST",auth=READ_TOKEN,body=reward_list)
    prepared=cli({"operation":"prepare","mode":"reward"})
    scenario={"mode":"reward","terms":{"title":"Synthetic reward tiers","type":"amount","amount":0,
        "priority":100,"remaining":100,"limit":1,"config":{"routes":["standard"],"stack":True,
        "benefit_pattern":{"kind":"tiers","metric":"price","tiers":[
            {"threshold":0,"effects":{"money":{"type":"amount","amount":3}}},
            {"threshold":60,"effects":{"money":{"type":"amount","amount":12}}}]}}},
        "prospective_group":{"kind":"users","ids":[1001]}}
    query={"requests":[base],"view":"rows","scenario":scenario}
    if reward_supported:
        assert listed["ok"] and prepared["ok"],(listed,prepared)
        assert prepared["draft"]["mode"]=="reward",prepared
        query["requests"]=[dict(base,payment={"method":"wallet","network":None})]
        answer=quotes(query["requests"],scenario)
        row=answer["page"]["rows"][0]
        assert row["ordinary"]["final_price_toman"]==row["prospective"]["final_price_toman"]==60,row
        assert row["prospective"]["reward_qualification"]=="known_under_stated_terms",row
        assert row["prospective"]["reward"]["maximum_reward_toman"]==12,row
        assert row["incremental_maximum_reward_toman"]==12,row
        evidence=answer["reward_evidence"]
        assert evidence["ordinary"]["maximum_total_toman"]==0 and evidence["prospective"]["maximum_total_toman"]==12,evidence
        assert evidence["comparison"]["incremental_maximum_reward_toman"]=="12",evidence
        arm=dict(refund_toman=0,provisioning_toman=0,traffic_toman=0,payment_fees_toman=0,support_toman=0,
                 other_toman=0,conversion_bps=10000,per_assigned_toman=0)
        # Exact field names are shared with the existing scenario contract.
        # Unknown reward cost cannot silently become profit.
        economic=dict(ordinary=arm,offer=arm,no_action=arm,fixed_incremental_toman=0)
        economic_answer=quotes(query["requests"],scenario,economics=economic)["economic_comparison"]
        assert economic_answer["ordinary_without_proposed_offer"]["expected_contribution_toman"]==60,economic_answer
        assert economic_answer["proposed_offer"]["expected_contribution_toman"] is None,economic_answer
        assert economic_answer["proposed_offer"]["service_reward_cost_basis"]=="unknown_expected_credit",economic_answer
        economic["offer"]=dict(arm,service_reward_toman=12)
        economic_answer=quotes(query["requests"],scenario,economics=economic)["economic_comparison"]
        assert economic_answer["proposed_offer"]["expected_contribution_toman"]==48,economic_answer
        assert economic_answer["proposed_offer"]["expected_service_reward_credit_toman"]==12,economic_answer
        assert economic_answer["proposed_offer"]["incremental_contribution_toman"]==-12,economic_answer
        grouped=request(
            "commercial_quote","fixture",method="POST",auth=READ_TOKEN,body=dict(query,view="distribution",group_by=["prospective_maximum_reward_toman"]))
        assert grouped["ok"] and grouped["quote"]["page"]["rows"][0]["dimensions"]["prospective_maximum_reward_toman"]==12,grouped
    else:
        assert not listed["ok"] and listed["error"]["code"]=="service_rewards_unsupported",listed
        assert not prepared["ok"] and prepared["error"]["code"]=="service_rewards_unsupported",prepared
        rejected=request("commercial_quote","fixture",method="POST",auth=READ_TOKEN,body=query)
        assert not rejected["ok"] and rejected["error"]["code"]=="service_rewards_unsupported",rejected
        assert normal["reward_evidence"]["ordinary"]["maximum_total_toman"] is None,normal
    assert (source_digest(),peer_digest(),journal_digest())==before,"commercial contract reads mutated fixture state"
    print("COMMERCIAL_CONTRACTS_PASS "+json.dumps({"conditions":conditions["support"],"payment":payment["support"],"lifecycle":lifecycle["support"]}),flush=True)


def qualify_subject_quotes(request, sql, source_digest, peer_digest, native):
    if not (native/"src/Finance/CommercialConditions.php").exists():
        return
    from provider_storage_fixture import connection, identity
    before=(source_digest(),peer_digest())
    now=int(time.time())
    seq={t:int(sql(f"SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='{t}'")) for t in ("orders_list","service_effects")}
    order_a,order_b=seq["orders_list"],seq["orders_list"]+1
    url="https://fixture.invalid"
    try:
        sql(connection(2,2,url))
        for i,oid in enumerate((order_a,order_b)):
            name=f"n2-subject-{i}"
            consent="'on'" if i==0 else "'off'"
            since=str((now-7200)*1000000+123456) if i==0 else "NULL"
            sql(f"""INSERT INTO orders_list(id,userid,token,fileid,server_id,remark,uuid,expire_date,link,amount,status,date,autoRenew,auto_renew_since_us,auto_renew_start_known)
                VALUES({oid},1001,'synthetic',7,2,'{name}','fixture-uuid-{i}',{now+86400},'[]',100,1,'{now}',{consent},{since},1)""")
            eid=seq["service_effects"]+i
            sql(identity(eid,oid,2,url,700+i,"2026-10-26T05:00:00.123456Z",name,"achbot:v1:"+f"{eid:032x}",
                dict(group_ids=[1],data_limit=2147483648,expire=now+86400,status="active")))
            # Native's administrator-bulk origin binds the recorded actor to
            # this exact order owner for paid-plan eligibility.
            sql(f"UPDATE service_effects SET actor_userid=1001 WHERE id={eid}")
        fixture=(source_digest(),peer_digest())
        scenario={"mode":"campaign","terms":{"title":"Synthetic exact subject","type":"percent","amount":70,
            "priority":100,"remaining":100,"limit":1,"config":{"routes":["renew"],"stack":True,
            "subject_conditions":{"kind":"subject_auto_renew","value":True}}},
            "prospective_group":{"kind":"users","ids":[1001]}}
        cases=[{"route":"renew","order_id":oid,"customer_id":1001,"payment":{"method":"wallet","network":None}} for oid in (order_a,order_b)]
        def quote():
            got=request("commercial_quote","fixture",method="POST",auth=READ_TOKEN,body={"requests":cases,"view":"rows","scenario":scenario})
            assert got["ok"],got
            rows=got["quote"]["page"]["rows"]
            assert all("final_price_toman" in r["ordinary"] and "final_price_toman" in r["prospective"] for r in rows),rows
            return rows
        rows=quote()
        assert rows[0]["prospective"]["final_price_toman"]==30 and rows[1]["prospective"]["final_price_toman"]==rows[1]["ordinary"]["final_price_toman"],rows
        scenario["terms"]["config"]["subject_conditions"]={"kind":"subject_continuous","operator":"at_least","value":3600}
        rows=quote()
        assert rows[0]["prospective"]["final_price_toman"]==30 and rows[1]["prospective"]["final_price_toman"]==rows[1]["ordinary"]["final_price_toman"],rows
        for leaf in ({"kind":"subject_remaining_time","operator":"at_most","value":86400},
                     {"kind":"subject_remaining_volume","operator":"at_least","value":1},
                     {"kind":"subject_before_end","value":True,"negated":True},
                     {"kind":"subject_volume_percent","operator":"at_most","value":25}):
            scenario["terms"]["config"]["subject_conditions"]=leaf
            rows=quote()
            assert all(r["prospective"]["final_price_toman"] is None and r["prospective"]["conditional_price_toman"] is not None for r in rows),rows
        customer=request("customer","fixture",auth=READ_TOKEN,extra_query={"query":json.dumps({"customer_id":1001,"section":"orders","limit":100})})
        assert customer["ok"],customer
        records={r["order_id"]:r for r in customer["instances"]["fixture"]["page"]["rows"]}
        assert records[order_a]["native_auto_renew"]==1 and records[order_b]["native_auto_renew"]==0,records
        assert records[order_a]["native_consent_since_us"]==(now-7200)*1000000+123456 and records[order_a]["native_consent_start_known"]==1,records
        assert (source_digest(),peer_digest())==fixture,"subject quote read mutated source"
        sql(f"UPDATE orders_list SET auto_renew_start_known=0 WHERE id={order_a}")
        scenario["terms"]["config"]["subject_conditions"]={"kind":"subject_continuous","operator":"at_least","value":10800}
        rows=quote()
        assert rows[0]["prospective"]["final_price_toman"] is None and rows[1]["prospective"]["final_price_toman"]==rows[1]["ordinary"]["final_price_toman"],rows
    finally:
        sql(f"DELETE FROM orders_list WHERE id IN ({order_a},{order_b}); DELETE FROM service_effects WHERE id IN ({seq['service_effects']},{seq['service_effects']+1}); UPDATE server_config SET provider_instance_key=REPEAT('a',32),password='fixture-key' WHERE id=2;")
        sql("; ".join(f"ALTER TABLE {table} AUTO_INCREMENT={n}" for table,n in seq.items()))
    assert (source_digest(),peer_digest())==before,"subject fixture cleanup changed unrelated state"
    print("PASS N2 exact order identity: independent consent, exact clock, lower-bound unknown, remaining allowance/percent/before-end unknown without live provider observation, no writes",flush=True)


def qualify_operations(work, env, payload, sql, source_digest, peer_digest, peer_initial, peer_schema, native_result, commercial_contracts_only=False, trial_only=False):
    app = work / "coord-api"
    app.mkdir()
    shutil.copy2(ROOT / "api.php", app / "api.php")
    shutil.copytree(ROOT / "src", app / "src")
    shutil.copytree(ROOT / "scripts", app / "scripts")
    (app / "config").mkdir(mode=0o700)
    cfg = copy.deepcopy(payload["crm"])
    configure_principal(cfg, TOKEN, "operator", ("read","maintain","coordinate"),
                        {"fixture":{"actor":9002,"primary":9001},"peer":{"actor":9002,"primary":9001}})
    configure_principal(cfg, SECOND_ACTOR_TOKEN, "second", ("read","coordinate"),
                        {"fixture":{"actor":9001,"primary":9001}})
    configure_principal(cfg, DENIED_TOKEN, "denied", ("read","coordinate"),
                        {"fixture":{"actor":1001,"primary":9001}})
    configure_principal(cfg, READ_TOKEN, "observer", ("read",), {"fixture":{}})
    config = app / "config/config.json"
    config.write_text(json.dumps(cfg))
    config.chmod(0o600)
    def cli(query, token=TOKEN, instance="fixture"):
        p = subprocess.run(["php", str(app / "scripts/growth.php"), str(config),
                            "campaign_operations", instance],
                           input=json.dumps(query), text=True, capture_output=True,
                           env=dict(env, GROWTH_API_TOKEN=token), timeout=120)
        result = json.loads(p.stdout)
        assert p.returncode == (0 if result["ok"] else 1), (result, p.stderr)
        assert TOKEN not in p.stdout and "fixture-only" not in p.stdout
        return result

    def native_outcome(kind, failed=False, **fields):
        p = subprocess.run(["php", str(ROOT / "tests/fixtures/native_operation_outcomes.php")],
                           input=json.dumps(dict(payload, kind=kind, **fields)), text=True, capture_output=True,
                           env=env, timeout=30)
        if failed:
            assert p.returncode != 0 and "fixture_condition_rollback" in p.stderr, (p.stdout,p.stderr)
            return None
        assert p.returncode == 0, (p.stdout, p.stderr)
        return json.loads(p.stdout)

    def policy_state():
        return tuple(sql("SELECT * FROM "+table+(" ORDER BY 1" if table=="growth_planning_test_account" else " ORDER BY 1,2"), "growth_coord_fixture")
                     for table in ("growth_campaign_reservation", "growth_campaign_arm", "growth_planning_test_account"))

    policy_before = policy_state()
    uc,uv=optional_insert_fields(sql,"users",refcode="'0'")
    oc,ov=optional_insert_fields(sql,"orders_list",transid="'fixture'")
    def ok(result):
        assert result["ok"], result
        return result

    with fpm(work, env, app, [i["native_root"] for i in cfg["instances"].values()]) as request:
        def http(query, auth=TOKEN, status=200, instance="fixture", method="POST"):
            return request("campaign_operations", instance, method=method,
                           auth=auth, status=status, body=query)
        def draft(mode, id=None, **changes):
            query = dict(operation="prepare", mode=mode)
            if id is not None:
                query["id"] = id
            prepared = ok(cli(query))["draft"]
            prepared.update(changes)
            return prepared
        def preview(d, action, saved=None, sample=None):
            query = dict(operation="preview", operation_id=uuid.uuid4().hex,
                         draft=d, action=action)
            if saved:
                query.update(saved_key=saved["working_key"], saved_revision=saved["revision"])
            if sample is not None:
                query["sample"] = sample
            before = source_digest()
            p = ok(http(query))["preview"]
            assert p["approval"] and not p["launch_authorized"] and not p["membership_frozen"], p
            assert ok(cli(query))["preview"]["approval"] == p["approval"]
            assert source_digest() == before, "preview wrote source"
            return dict(query, operation="execute", approval=p["approval"]), p
        def execute(query):
            result = ok(http(query))
            assert result["state"] == "native_committed" and result["readback"]["present"], result
            again = ok(cli(query))
            assert again["receipt"] == result["receipt"], (again, result)
            assert again["first_readback"] == result["first_readback"] and result["first_readback"] is not None
            return result["receipt"]
        def trials():
            before = peer_digest(), policy_state()
            qualify_trials(http, cli, sql, draft, preview, execute, ok, source_digest)
            assert (peer_digest(), policy_state()) == before
        if trial_only:
            trials()
            return
        qualify_commercial_contracts(request,cli,pathlib.Path(payload["native"]),source_digest,peer_digest,
            lambda: (policy_state(),sql("SELECT COUNT(*) FROM growth_operation","growth_coord_fixture")))
        qualify_subject_quotes(request,sql,source_digest,peer_digest,pathlib.Path(payload["native"]))
        if commercial_contracts_only: return
        prepare = {"operation": "prepare", "mode": "segment"}
        before = source_digest()
        assert http(prepare, auth=READ_TOKEN, status=403)["error"]["code"] == "capability_not_authorized"
        assert http(prepare, auth=TOKEN, status=400, instance="unknown")["error"]["code"] == "unknown_instance"
        assert http(prepare, method="GET", status=405)["error"]["code"] == "method_not_allowed"
        assert http(prepare, auth=DENIED_TOKEN)["error"]["code"] == "promotion_admin_unauthorized"
        assert not cli(prepare, token=READ_TOKEN)["ok"]
        assert not http(dict(prepare, actor=9001))["ok"]
        assert source_digest() == before
        # The Native-only phase above created these records through Native
        # owners, without CRM operation receipts or measurement bindings.
        # Discover and inspect them using the very same full principal and a
        # narrowly authorized observer that has no mutation actor at all.
        crm_before=policy_state()
        journal_before=sql("SELECT COUNT(*) FROM growth_operation","growth_coord_fixture")
        for token in (TOKEN, READ_TOKEN, DENIED_TOKEN):
            caps=ok(request("capabilities",auth=token))
            assert caps["commands"]["campaign_operations"]["authorization"] is None
            assert set(caps["instances"])==({"fixture","peer"} if token==TOKEN else {"fixture"})
            assert request("openapi",auth=token)["x-ach-crm-commands"]==caps["commands"]
            assert ok(http(dict(operation="capabilities"),auth=token))["contract"]==caps["commands"]["campaign_operations"]
            for mode,key in (("segment","segment"),("campaign","campaign"),("coupon","coupon"),
                             ("gift","gift"),("topup","topup"),("dispatch","broadcast"),("broadcast","automation"),
                             ("dispatch","occurrence"),("broadcast","service_rule"),("dispatch","service_dispatch")):
                listed=ok(http(dict(operation="list",mode=mode),auth=token))["list"]["items"]
                assert native_result[key] in [int(row["id"]) for row in listed],(mode,listed)
                q=dict(operation="detail",mode=mode,id=native_result[key])
                detail=ok(http(q,auth=token))["detail"]
                assert detail["id"]==native_result[key] and detail["mode"]==mode,detail
                assert ok(cli(q,token=token))["detail"]==detail,(mode,detail)
                if mode in ("gift","topup"):
                    assert detail["archived"] is True
                if key=="service_dispatch":
                    assert detail["attribution_windows"] is None
            for key,kind in (("campaign","promotion"),("coupon","promotion"),("broadcast","dispatch"),
                             ("occurrence","dispatch"),("automation","rule"),("gift","promotion"),
                             ("topup","promotion"),("service_dispatch","dispatch"),("service_rule","rule")):
                q=dict(operation="report",kind=kind,id=native_result[key])
                report=ok(http(q,auth=token))["report"]
                assert ok(cli(q,token=token))["report"]==report
                if kind=="rule":
                    expected=native_result["service_dispatch" if key=="service_rule" else "occurrence"]
                    assert expected in [int(r["id"]) for r in report["occurrences"]]
                    assert ok(http(dict(q,after=expected),auth=token))["report"]["occurrences"]==[]
                    if key=="service_rule":
                        assert report["occurrences"][0]["attribution_windows"] is None
                if kind=="dispatch":
                    assert report["outcome"]["total"]==2
                    if key=="service_dispatch":
                        assert report["conversion"] is None
            assert ok(http(dict(operation="registry",action="list",kind="reservation"),auth=token))["items"]
        assert not http(dict(operation="detail",mode="campaign",id=999999),auth=READ_TOKEN)["ok"]
        assert not http(dict(operation="report",kind="promotion",id=999999),auth=READ_TOKEN)["ok"]
        assert request("refresh",method="POST",auth=READ_TOKEN,status=403)["error"]["code"]=="capability_not_authorized"
        assert request("status","peer",auth=READ_TOKEN,status=403)["error"]["code"]=="instance_not_authorized"
        assert set(ok(request("status",auth=READ_TOKEN))["instances"])=={"fixture"}
        assert http(dict(operation="report",kind="rule",id=native_result["automation"]),auth=READ_TOKEN,instance="peer",status=403)["error"]["code"]=="instance_not_authorized"
        assert http(dict(operation="history"),auth=READ_TOKEN,status=403)["error"]["code"]=="capability_not_authorized"
        assert http(dict(operation="list",mode="drafts"),auth=READ_TOKEN,status=403)["error"]["code"]=="capability_not_authorized"
        assert http(dict(operation="recover",operation_id="a"*32),auth=READ_TOKEN,status=403)["error"]["code"]=="capability_not_authorized"
        assert source_digest()==before and peer_digest()==peer_initial and policy_state()==crm_before
        assert sql("SELECT COUNT(*) FROM growth_operation","growth_coord_fixture")==journal_before
        print("PASS one Token discovery, ordinary Native records, role-independent reporting, read-only CLI parity and no writes",flush=True)
        # Cold-start client: compact discovery and exact selection recipe,
        # no private code, DB access, copied UID lists or full OpenAPI needed.
        start_metric=len(request.metrics)
        def discover(focus):
            return ok(request("capabilities",auth=READ_TOKEN,extra_query={"query":json.dumps(focus)}))
        index=discover({"index":True})
        instance=next(iter(index["instances"]))
        c=discover({"command":"commercial_quote"})["commands"]["commercial_quote"]
        a=discover(c["audience_discovery"])["commands"]["audience_preview"]
        sel=discover({"command":"campaign_operations","operation":"select"})["commands"]["campaign_operations"]
        cat=discover({"command":"catalogue"})["commands"]["catalogue"]
        assert a["conditions"]["rich"]["activity"]["measure"]=="last_age"
        assert c["authorization"]==a["authorization"]=="read"
        assert "POST" in c["alternate_methods"] and "POST" in a["alternate_methods"]
        assert sel["operation_authorization"]["select"]["default"]=="read"
        plan=ok(request("catalogue",instance,auth=READ_TOKEN,method=cat["method"],
                        extra_query={"query":json.dumps({"active":True})}))["instances"][instance]["page"]["rows"][0]
        # Existing immutable arm specified by the fixture's business goal.
        handle=ok(request("campaign_operations",instance,auth=READ_TOKEN,method=sel["method"],
            body={"operation":"select","selection":{"kind":"reservation","campaign_id":"existing-pilot","arm":"treatment"}}))["selection"]
        scope=ok(request("audience_preview",instance,auth=READ_TOKEN,method="POST",body={"selection":handle}))
        assert scope["scope"]["observed_members"]["count"]==2 and scope["scope"]["observed_deliverable"]["count"]==1,scope
        assert scope["selection"]["membership_sha256"]==handle["membership_sha256"]
        scenario=copy.deepcopy(c["scenario_example"])
        scenario["terms"]["amount"]=70
        scenario["terms"]["priority"]=100
        scenario["terms"]["relative_duration"]=7*86400
        query={"selection":handle,"request":{"route":"standard","plan_id":plan["plan_id"]},"scenario":scenario}
        query["preflight"]={"purpose":"marketing"}
        aggregate=ok(request("commercial_quote",instance,auth=READ_TOKEN,method="POST",body=query))
        quote=aggregate["quote"]
        assert quote["native_summary"]["count"]==2 and quote["ordinary_prices"]["sum_toman"]==120,quote
        assert quote["prospective_prices"]["sum_toman"]==60 and quote["incremental_saving_toman"]==60,quote
        assert quote["page"] is None and sum(quote["ordinary_prices"]["reasons"].values())==2
        assert quote["preflight"]["scope"]["observed_members"]==scope["scope"]["observed_members"]
        assert quote["preflight"]["scope"]["observed_deliverable"]==scope["scope"]["observed_deliverable"]
        assert quote["preflight"]["launch_authorized"] is False
        context=quote["preflight"]["context"]
        assert context["immutable_reservation"]["status"]=="reported",context
        assert context["immutable_reservation"]["arms"]["treatment"]==dict(assigned=2,matched=2,deliverable=1),context
        assert context["immutable_reservation"]["arms"]["control"]["matched"]==0,context
        assert set(context["source_checks"])=={"fixture"} and context["configured_sources"]==2,context
        assert context["counts"]["matched"]["members"]==2 and context["counts"]["deliverable"]["members"]==1,context
        assert context["counts"]["matched"]["other_protected_treatment"]==0,context
        assert context["launch_authorized"] is False and "preflight_members" not in aggregate
        assert sum(quote["preflight"]["deliverable_quote_statuses"]["ordinary"].values())==1
        assert sum(quote["preflight"]["deliverable_quote_reasons"]["ordinary"].values())==1
        reward=quote["preflight"]["deliverable_reward_exposure"]["ordinary"]
        assert reward["known_requests"]+reward["unknown_requests"]==1,reward
        prospective_reward=quote["preflight"]["deliverable_reward_exposure"]["prospective"]
        assert prospective_reward["known_requests"]+prospective_reward["unknown_requests"]==1,prospective_reward
        assert sum(quote["preflight"]["deliverable_quote_reasons"]["prospective"].values())==1
        no_scenario=ok(request("commercial_quote",instance,auth=READ_TOKEN,method="POST",
            body={k:v for k,v in query.items() if k!="scenario"}))["quote"]
        assert no_scenario["preflight"]["deliverable_reward_exposure"]["prospective"] is None,no_scenario

        assert quote["price_comparison"]==dict(lower_price=2,equal_price=0,higher_price=0,unknown_comparison=0,
            paired_ordinary_total_toman=120,paired_prospective_total_toman=60),quote
        assert quote["ordinary_units"]["volume_bytes"]["purchased_total"]==4294967296,quote
        assert quote["ordinary_units"]["duration_seconds"]["effective_total"]==5184000,quote

        assert aggregate["selection"]["membership_sha256"]==handle["membership_sha256"]
        m=request.metrics[start_metric:]
        print("COMMERCIAL_COLD_START_METRICS "+json.dumps(dict(calls=len(m),
            discovery_bytes=sum(x["response_bytes"] for x in m if x["command"]=="capabilities"),
            response_bytes=sum(x["response_bytes"] for x in m),seconds=round(sum(x["seconds"] for x in m),3))),flush=True)
        # AI calls are not simultaneous. Relative Native activation clocks
        # change, but an otherwise identical scenario remains comparable.
        time.sleep(1.1)
        detailed=ok(request("commercial_quote",instance,auth=READ_TOKEN,method="POST",
            body=dict(query,view="rows",limit=1,page_bytes=1,expected_result_sha256=quote["result_sha256"])))
        assert detailed["quote"]["page"]["row_exceeds_byte_budget"] and detailed["quote"]["page"]["next_offset"]==1,detailed
        assert detailed["quote"]["result_sha256"]==quote["result_sha256"]
        assert detailed["quote"]["page"]["rows"][0]["preflight"]["deliverable"] is True
        assert detailed["quote"]["page"]["rows"][0]["preflight"]["protected_treatment"] is True

        assert detailed["quote"]["native_summary"]["observed_at"]>quote["native_summary"]["observed_at"]
        assert detailed["quote"]["native_summary"]["scenario_revision"]!=quote["native_summary"]["scenario_revision"]
        assert "files" not in aggregate["native"] and aggregate["native"]["file_count"]>0
        diagnostic=ok(request("commercial_quote",instance,auth=READ_TOKEN,method="POST",body=dict(query,include_native_files=True)))
        assert diagnostic["native"]["sha256"]==aggregate["native"]["sha256"]
        assert diagnostic["quote"]["result_sha256"]==quote["result_sha256"]
        assert diagnostic["quote"]["preflight"]["context"]["evidence_sha256"]==context["evidence_sha256"]
        missing_proposal=ok(request("commercial_quote",instance,auth=READ_TOKEN,method="POST",
            body=dict(query,preflight={"context":{"proposal_id":"not-configured"}})))["quote"]["preflight"]["context"]
        assert not missing_proposal["complete"] and missing_proposal["proposal"]["status"]=="unavailable",missing_proposal
        assert not missing_proposal["launch_authorized"]
        assert len(diagnostic["native"]["files"])==aggregate["native"]["file_count"]
        sql("UPDATE server_plans SET price=101 WHERE id=7")
        try:
            drift=request("commercial_quote",instance,auth=READ_TOKEN,method="POST",
                          body=dict(query,view="rows",expected_result_sha256=quote["result_sha256"]))
            assert not drift["ok"] and drift["error"]["code"]=="commercial_result_changed",drift
            assert drift["quote"]["page"] is None
        finally:
            sql("UPDATE server_plans SET price=100 WHERE id=7")
        # Distinguish a retained terminal failure and a modern/current open
        # draft from historical completed paid, without adding eligibility gates.
        now=int(time.time())
        next_pay=int(sql("SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='pays'").strip())
        next_attempt=int(sql("SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='payment_attempts'").strip())
        sql(f"""INSERT INTO pays(hash_id,user_id,type,price,request_date,state,draft_expires_at) VALUES
            ('preflight-history-failed',1001,'BUY_SUB',100,{now-86400},'declined',0),
            ('preflight-history-paid',1001,'BUY_SUB',100,{now-86400},'paid',{now+600}),
            ('preflight-open-draft',1002,'BUY_SUB',100,{now},'pending',{now+600}),
            ('preflight-financial-review',1001,'BUY_SUB',100,{now-86400},'service_superseded',{now-600}),
            ('preflight-processing',1002,'BUY_SUB',100,{now-86400},'expired',{now-600}),
            ('preflight-unknown',1002,'BUY_SUB',100,{now-86400},'fixture_unknown',0)""")
        pids={name:int(sql(f"SELECT id FROM pays WHERE hash_id='preflight-{name}'")) for name in ("financial-review","processing","unknown")}
        aids=[retained_attempt(sql,pids["financial-review"],"bank_transfer","review",now,pinned=True),
              retained_attempt(sql,pids["processing"],"nowpayments","checking",now),
              retained_attempt(sql,pids["unknown"],"bank_transfer","UNSUPPORTED",now)]
        try:
            evidence=source_digest()
            current=ok(request("commercial_quote",instance,auth=READ_TOKEN,method="POST",
                body=dict(query,view="rows",limit=2)))["quote"]
            rows={r["customer_id"]:r for r in current["page"]["rows"]}
            assert rows[1001]["preflight"]["retained_failed_invoice_marker"]
            assert rows[1001]["preflight"]["financial_review"] and rows[1001]["preflight"]["pending_payment"] and rows[1001]["preflight"]["has_unresolved"],rows[1001]
            assert rows[1002]["preflight"]["payment_processing"] and rows[1002]["preflight"]["payment_observation_unknown"],rows[1002]
            assert current["preflight"]["operational_markers"]["matched"]["financial_review"]>=1
            assert current["preflight"]["operational_markers"]["matched"]["payment_processing"]>=1
            assert rows[1002]["preflight"]["open_draft"]
            assert current["preflight"]["operational_markers"]["matched"]["open_draft"]>=1
            assert current["preflight"]["scope"]["observed_deliverable"]["count"]==1
            assert current["native_summary"]["count"]==2 and current["preflight"]["launch_authorized"] is False
            assert current["result_sha256"]!=quote["result_sha256"]
            # The retained paid marker must not become an open draft.
            assert rows[1001]["preflight"]["open_draft"]==detailed["quote"]["page"]["rows"][0]["preflight"]["open_draft"]
            assert source_digest()==evidence
        finally:
            sql("DELETE FROM payment_attempts WHERE id IN ("+",".join(map(str,aids))+"); "
                "DELETE FROM pays WHERE hash_id IN ('preflight-history-failed','preflight-history-paid','preflight-open-draft','preflight-financial-review','preflight-processing','preflight-unknown'); "
                f"ALTER TABLE payment_attempts AUTO_INCREMENT={next_attempt}; ALTER TABLE pays AUTO_INCREMENT={next_pay}")
        print("PASS reviewer remediation: current financial claim, processing and unknown markers in preflight without a new delivery restriction",flush=True)
        # R2-01: no new draft or unresolved payment after successful credit,
        # regardless of service terminality. The immutable selection and
        # original delivery denominator must be unchanged.
        baseline_rows={r["customer_id"]:r for r in detailed["quote"]["page"]["rows"]}
        for stage in ("cancelled","funded"):
            with temporary_paid_checkout(sql,1001,now-60*86400,now,stage=stage):
                evidence=source_digest()
                result=ok(request("commercial_quote",instance,auth=READ_TOKEN,method="POST",
                    body=dict(query,view="rows",limit=2)))["quote"]
                rows={r["customer_id"]:r for r in result["page"]["rows"]}
                expected=dict(baseline_rows[1001]["preflight"])
                if stage=="funded":
                    expected["nonterminal_service"]=True;expected["has_unresolved"]=True
                assert rows[1001]["preflight"]==expected,(stage,rows[1001]["preflight"],expected)
                assert result["preflight"]["scope"]["observed_deliverable"]==quote["preflight"]["scope"]["observed_deliverable"]
                assert result["preflight"]["context"]["immutable_reservation"]==context["immutable_reservation"]
                assert result["native_summary"]["count"]==quote["native_summary"]["count"]
                assert source_digest()==evidence and policy_state()==crm_before
            assert source_digest()==before
        print("PASS R2-01 preflight: paid recovery vs funded service, immutable arms and delivery denominator unchanged",flush=True)
        print("COMMERCIAL_RESPONSE_METRICS "+json.dumps(dict(summary_bytes=len(json.dumps(aggregate,separators=(",",":"))),
            diagnostic_bytes=len(json.dumps(diagnostic,separators=(",",":"))),
            row_bytes=len(json.dumps(detailed,separators=(",",":"))),native_files=aggregate["native"]["file_count"])),flush=True)
        wrong=copy.deepcopy(handle);wrong["source_id"]="0"*64
        assert request("audience_preview",instance,auth=READ_TOKEN,method="POST",body={"selection":wrong})["error"]["code"]=="selection_source_changed"
        empty=ok(http({"operation":"select","selection":{"kind":"customer_ids","customer_ids":[]}},auth=READ_TOKEN))["selection"]
        no_members=ok(request("commercial_quote",instance,auth=READ_TOKEN,method="POST",
            body={"selection":empty,"request":query["request"]}))
        assert no_members["quote"]["native_summary"]["count"]==0 and no_members["quote"]["ordinary_prices"]["known_price_requests"]==0,no_members
        assert source_digest()==before and peer_digest()==peer_initial and policy_state()==crm_before
        assert sql("SELECT COUNT(*) FROM growth_operation","growth_coord_fixture")==journal_before
        print("PASS cold-start commercial API-only selection, summary, optional diagnostic evidence, byte budget, empty selection and source scope",flush=True)
        # Current Native quote and reusable audience contracts, through the
        # authenticated read-only CRM transport, not a copied pricing engine.
        ref={"kind":"segment_ref","segments":[native_result["segment"]]}
        audience={"kind":"all","conditions":[ref,{"kind":"users","ids":[1002],"negated":True}]}
        observed=ok(request("audience_preview","fixture",method="POST",auth=READ_TOKEN,body={"definition":audience}))
        assert observed["scope"]["observed_members"]["count"]==1,observed
        assert observed["scope"]["group_dependencies"],observed
        base={"route":"standard","plan_id":7}
        q={"definition":ref,"request":base,"view":"rows","limit":1}
        first=ok(request("commercial_quote","fixture",method="POST",auth=READ_TOKEN,body=q))["quote"]
        assert first["native_summary"]["count"]==2,first
        assert first["page"]["rows"][0]["ordinary"]["final_price_toman"]==60,first
        second=ok(request("commercial_quote","fixture",method="POST",auth=READ_TOKEN,
                          body=dict(q,offset=1,expected_result_sha256=first["result_sha256"])))["quote"]
        assert second["page"]["next_offset"] is None and second["page"]["total"]==2,second
        assert second["page"]["rows"][0]["ordinary"]["final_price_toman"]==60,second
        assert first["ordinary_prices"]["sum_toman"]==120,first
        summary=ok(request("commercial_quote","fixture",method="POST",auth=READ_TOKEN,
                           body={"definition":ref,"request":base}))["quote"]
        assert summary["page"] is None and summary["ordinary_prices"]==first["ordinary_prices"],summary
        assert summary["result_sha256"]==first["result_sha256"],summary
        explicit={"requests":[dict(base,customer_id=1001),dict(base,customer_id=1003)],"view":"rows"}
        got=ok(request("commercial_quote","fixture",auth=READ_TOKEN,extra_query={"query":json.dumps(explicit)}))["quote"]
        assert [r["ordinary"]["final_price_toman"] for r in got["page"]["rows"]]==[60,100],got
        scenario={"mode":"campaign","terms":{"title":"Fixture proposal","type":"percent","amount":70,
                  "priority":100,"remaining":100,"limit":1,"config":{"routes":["standard"],"stack":True}},
                  "prospective_group":{"kind":"users","ids":[1001]}}
        simulated=ok(request("commercial_quote","fixture",method="POST",auth=READ_TOKEN,
                             body=dict(explicit,scenario=scenario)))["quote"]
        assert simulated["page"]["rows"][0]["prospective"]["final_price_toman"]==30,simulated
        assert simulated["page"]["rows"][1]["prospective"]["final_price_toman"]==100,simulated
        # Heterogeneous Native prices, no duplicated client-side pricing or
        # mean rounded to an integer. Evaluate all scoped requests server-side.
        def arm(rate):
            return dict(conversion_bps=rate,refund_toman=0,provisioning_toman=10,
                traffic_toman=0,payment_fees_toman=0,support_toman=0,other_toman=0,
                per_assigned_toman=0,new_cash_toman=0)
        economics=dict(ordinary=arm(2000),offer=arm(5000),no_action=arm(1000),fixed_incremental_toman=5,
            capacity_conversions=2,observation_days=7,evidence_ref="synthetic-assumptions",
            offer_conversion_bps=[3000,7500])
        model_query=dict(explicit,scenario=scenario,economics=economics,view="summary")
        modeled=ok(request("commercial_quote","fixture",method="POST",auth=READ_TOKEN,body=model_query))["quote"]
        econ=modeled["economic_comparison"]
        assert modeled["page"] is None and econ["paired_requests"]==2 and econ["unpaired_requests"]==0,econ
        assert econ["ordinary_without_proposed_offer"]["expected_contribution_toman"]==28,econ
        assert econ["proposed_offer"]["expected_contribution_toman"]==50 and econ["proposed_offer"]["incremental_contribution_toman"]==22,econ
        assert econ["break_even"]["feasible_integer_bps"]==3000 and econ["sensitivity"][0]["incremental_contribution_toman"]==0,econ
        assert econ["no_action_under_ordinary_terms"]["expected_contribution_toman"]==14,econ
        assert econ["proposed_offer"]["incremental_vs_no_action_toman"]==36,econ
        assert econ["proposed_offer"]["capacity_headroom_conversions"]==1 and econ["estimate_only"] and not econ["launch_authorized"],econ
        distributed=dict(model_query,view="distribution",group_by=["ordinary_final_price_toman","prospective_final_price_toman"],limit=1)
        first_dist=ok(request("commercial_quote","fixture",method="POST",auth=READ_TOKEN,body=distributed))["quote"]
        assert first_dist["page"]["total"]==2 and first_dist["page"]["next_offset"]==1,first_dist
        next_dist=ok(request("commercial_quote","fixture",method="POST",auth=READ_TOKEN,
            body=dict(distributed,offset=1,expected_result_sha256=first_dist["result_sha256"])))["quote"]
        assert next_dist["page"]["next_offset"] is None
        dist=first_dist["page"]["rows"]+next_dist["page"]["rows"]
        assert { (r["dimensions"]["ordinary_final_price_toman"],r["dimensions"]["prospective_final_price_toman"]):r["requests"] for r in dist}=={(60,30):1,(100,100):1},dist
        assert next_dist["economic_comparison"]==first_dist["economic_comparison"]==econ
        partial=ok(request("commercial_quote","fixture",method="POST",auth=READ_TOKEN,
            body=dict(model_query,requests=[*explicit["requests"],dict(base,customer_id=999999)])))["quote"]["economic_comparison"]
        assert partial["paired_requests"]==2 and partial["unpaired_requests"]==1 and not partial["whole_scope_quote_coverage"],partial
        missing=ok(request("commercial_quote","fixture",method="POST",auth=READ_TOKEN,
            body=dict(model_query,economics=dict(economics,offer=dict(economics["offer"],traffic_toman=None)))))["quote"]["economic_comparison"]
        assert missing["proposed_offer"]["incremental_contribution_toman"] is None and missing["break_even"] is None,missing
        for invalid in (dict(economics,ordinary=dict(economics["ordinary"],payable_toman=1)),dict(economics,population="deliverable")):
            assert not request("commercial_quote","fixture",method="POST",auth=READ_TOKEN,
                body=dict(model_query,economics=invalid),status=400)["ok"]
        print("PASS native heterogeneous quote-to-economics, exact grouped price distribution and continuation, missing assumptions and partial paired coverage",flush=True)
        assert not request("commercial_quote","fixture",method="POST",auth=READ_TOKEN,
                           body=dict(q,expected_result_sha256="0"*64))["ok"]
        assert request("commercial_quote","peer",method="POST",auth=READ_TOKEN,status=403,body=q)["error"]["code"]=="instance_not_authorized"
        p=subprocess.run(["php",str(app/"scripts/growth.php"),str(config),"commercial_quote","fixture","--query=-"],
                         input=json.dumps(explicit),text=True,capture_output=True,
                         env=dict(env,GROWTH_API_TOKEN=READ_TOKEN),timeout=120)
        assert p.returncode==0,(p.stdout,p.stderr)
        assert json.loads(p.stdout)["quote"]["ordinary_prices"]==got["ordinary_prices"]
        assert source_digest()==before and peer_digest()==peer_initial and policy_state()==crm_before
        assert sql("SELECT COUNT(*) FROM growth_operation","growth_coord_fixture")==journal_before
        print("PASS Native audience references/negation, qualified quote, scenario, complete pages, read-only HTTP/CLI and no writes",flush=True)
        contract=ok(http({"operation":"capabilities"}))["contract"]
        assert {"select","allocation","registry","history","retry","transition"}<=set(contract["operations"])
        segment = draft("segment", title="API fixture scope", definition={"kind": "users", "ids": [1001, 1002]})
        query, p = preview(segment, "save")
        assert p["scope"]["uid_upper_bound"]["count"] == 2
        wrong = dict(query, approval="0"*64)
        assert http(wrong)["error"]["code"] == "operation_preview_stale"
        saved = execute(query)
        assert saved["working_key"] in [r["draft_key"] for r in ok(http({"operation":"list","mode":"drafts","draft_mode":"segment"}))["list"]["items"]]
        loaded = ok(http({"operation":"prepare","saved_key":saved["working_key"]}))
        assert loaded["saved_revision"] == saved["revision"] and loaded["draft"] == segment
        segment["title"] = "API fixture exact scope"
        query, p = preview(segment, "apply", saved)
        receipt = execute(query)
        sid = receipt["id"]
        assert sql("SELECT title FROM customer_segments WHERE id=%d" % sid).strip() == segment["title"]
        # Lose only the CRM acknowledgement. Native applied receipt remains.
        sql("UPDATE growth_operation SET result=NULL,completed_at=NULL WHERE operation_id='%s'" % query["operation_id"],
            "growth_coord_fixture")
        recovered = ok(http({"operation":"recover","operation_id":query["operation_id"]}))
        assert recovered["receipt"] == receipt
        assert execute(query) == receipt
        changed = copy.deepcopy(query)
        changed["draft"]["title"] = "unexpected replay"
        assert http(changed)["error"]["code"] == "operation_identity_conflict"
        edited = draft("segment", sid, title="API edited exact scope")
        stale, _ = preview(edited, "apply")
        other = copy.deepcopy(edited)
        other["title"] = "API concurrent exact scope"
        current, _ = preview(other, "apply")
        assert execute(current)["id"] == sid
        assert not http(stale)["ok"]
        print("PASS authenticated CLI/FPM roles, instance scope, no-write preview, explicit save/apply/edit, stale approval and lost CRM acknowledgement recovery")
        assert sid in [r["id"] for r in ok(http({"operation":"list","mode":"segment","search":str(sid)}))["list"]["items"]]
        modes=[("campaign",15),("coupon",10),("gift",100),("topup",20)]
        if (pathlib.Path(payload["native"])/"src/Finance/ServiceRewards.php").is_file(): modes.append(("reward",15))
        for mode, amount in modes:
            d = draft(mode, title="API fixture "+mode, amount=amount,
                      type="amount" if mode == "gift" else "percent")
            if d["config"] == []:
                d["config"] = {}
            d["config"]["segments"] = [sid]
            if mode in ("coupon", "gift"):
                d["code"] = "API_FIXTURE_"+mode.upper()
            sample = {"principal":0 if mode == "gift" else 1000} if mode in ("gift","topup") else None
            q, p = preview(d, "activate", sample=sample)
            assert p["scope"]["uid_upper_bound"]["count"] == 2
            fact = p["facts"]["wallet_benefit_preview"]
            if mode in ("gift","topup"):
                assert not fact["actual_checkout_verified"] and not fact["eligibility_verified"], fact
                assert fact["bonus_toman"] == (100 if mode == "gift" else 200), fact
            else:
                assert fact is None
            r = execute(q)
            rid = r["id"]
            assert sql("SELECT rule_mode FROM discounts WHERE id=%d" % rid).strip() == mode
            assert ok(http({"operation":"list","mode":mode}))["list"]["items"]
            assert ok(http({"operation":"report","kind":"promotion","id":rid}))["report"] == ok(cli({"operation":"report","kind":"promotion","id":rid}))["report"]
            if mode == "reward":
                assert ok(http(dict(operation="detail",mode="reward",id=rid)))["detail"]["mode"]=="reward"
                sql("UPDATE growth_operation SET result=NULL,completed_at=NULL WHERE operation_id='%s'" % q["operation_id"],"growth_coord_fixture")
                assert ok(http(dict(operation="recover",operation_id=q["operation_id"])))["receipt"]==r
                assert execute(q)==r
            if mode == "gift":
                assert native_outcome("gift", code=d["code"])["bonus"] == 100
                rep = ok(http({"operation":"report","kind":"promotion","id":rid}))["report"]
                assert rep["bonus"] == 100 and rep["principal"] == 0 and rep["unique"] == 1 and rep["unknown"] == 0, rep
            d = draft(mode, rid, title="API edited "+mode)
            if mode in ("gift","topup"):
                d["schedule_changed"] = True
                d["start"] += 3600
                d["end"] = d["start"] + 3600
            q, _ = preview(d, "apply")
            assert execute(q)["id"] == rid
        print("PASS Native campaign/coupon/Wallet gift/topup and supported service reward create/edit, shared rule browser, explicit schedule replacement and Native reports")
        d = draft("broadcast", title="API fixture dispatch", group="seg_"+str(sid),
                  tracking=3600, attribution=7200,
                  buttons=[[{"kind":"buy","text":"View offer"}]])
        d["content"].update(type="text", text="API fixture offer", text_html="API fixture offer")
        q, p = preview(d, "activate")
        intent_id = q["operation_id"]
        key = p["working_key"]
        def stored_evidence():
            return json.loads(sql("SELECT preview_evidence FROM growth_operation WHERE operation_id='%s'" % intent_id,
                                  "growth_coord_fixture"))
        def dispatch_count():
            return int(sql("SELECT COUNT(*) FROM send_list WHERE title='API fixture dispatch'"))
        # Fail at the Native receipt write, after materializing admission but
        # before commit, on this owned disposable database only.
        assert p["scope"]["observed_deliverable"]["count"] == 1
        before_count = dispatch_count()
        sql("CREATE TRIGGER fixture_fail_receipt BEFORE UPDATE ON promotion_admin_drafts FOR EACH ROW "
            "SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture_precommit_failure'")
        try:
            failed = http(q)
            assert not failed["ok"] and failed["state"] == "unconfirmed", failed
            assert failed["error"]["stage"] == "operation_native_apply", failed
        finally:
            sql("DROP TRIGGER fixture_fail_receipt")
        assert dispatch_count() == before_count
        assert sql("SELECT COUNT(*) FROM promotion_admin_drafts WHERE draft_key='%s'" % key).strip() == "0"
        assert sql("SELECT COUNT(*) FROM growth_operation WHERE operation_id='%s' AND result IS NULL" % intent_id,
                   "growth_coord_fixture").strip() == "1"
        earlier = stored_evidence()
        assert earlier["scope"]["observed_deliverable"] == p["scope"]["observed_deliverable"]
        unconfirmed = http({"operation":"recover","operation_id":intent_id})
        assert not unconfirmed["ok"] and unconfirmed["state"] == "unconfirmed", unconfirmed
        assert stored_evidence() == earlier
        assert unconfirmed["pre_admission"] == earlier and unconfirmed["working_key"]==key
        assert failed["pre_admission"] == earlier
        # Both foreign principals are valid Native operators. One differs
        # by actor, the other only by registered source/instance (same UID).
        # Test the actual retained, retry-available Intent, not a missing ID.
        before_sources=(source_digest(),peer_digest())
        journal_before=sql("SELECT * FROM growth_operation ORDER BY operation_id","growth_coord_fixture")
        for token,instance in ((SECOND_ACTOR_TOKEN,"fixture"),(TOKEN,"peer")):
            assert ok(http({"operation":"capabilities"},auth=token,instance=instance))["contract"]==contract
            history=ok(http({"operation":"history","state":"unconfirmed"},auth=token,instance=instance))
            assert intent_id not in {x["operation_id"] for x in history["items"]}
            for operation in ("recover","retry","history"):
                body=dict(operation=operation,**({"after_operation_id":intent_id} if operation=="history" else {"operation_id":intent_id}))
                response=http(body,auth=token,instance=instance)
                assert not response["ok"] and response["error"]["code"]=="operation_identity_conflict",response
            response=http(q,auth=token,instance=instance)
            assert not response["ok"] and response["error"]["code"]=="operation_identity_conflict",response
        assert (source_digest(),peer_digest())==before_sources
        assert sql("SELECT * FROM growth_operation ORDER BY operation_id","growth_coord_fixture")==journal_before
        print("PASS pending operation history, cursor, recover, retry and execute isolated across distinct authorized actor and registered source",flush=True)
        # An ordinary consent change leaves the approved definition intact.
        sql("UPDATE users SET marketing_consent=1,marketing_revision=marketing_revision+1,marketing_changed_at=UTC_TIMESTAMP(6) WHERE userid=1002")
        retry_preview = {k:v for k,v in q.items() if k != "approval"}
        retry_preview["operation"] = "preview"
        p = ok(http(retry_preview))["preview"]
        assert p["approval"] == q["approval"] and p["scope"]["observed_deliverable"]["count"] == 2
        # Race two independently authenticated callers on the same Intent.
        with ThreadPoolExecutor(max_workers=2) as pool:
            pending=ok(http({"operation":"history","state":"unconfirmed"}))
            # A new consumer knows the business title/group, not a prior
            # chat or operation ID. Discover the exact pending target.
            target={"id":None,"title":"API fixture dispatch","group":d["group"]}
            entry=next(x for x in pending["items"] if x["target"]==target)
            assert entry["operation_id"]==intent_id and entry["retry_available"] and entry["working_key"]==key,pending
            assert "request_payload" not in json.dumps(pending) and "API fixture offer" not in json.dumps(pending)
            recovered_id=entry["operation_id"]
            assert http({"operation":"recover","operation_id":recovered_id})["pre_admission"]==earlier
            concurrent = list(pool.map(lambda _: cli({"operation":"retry","operation_id":recovered_id}), range(2)))
        assert any(r["ok"] for r in concurrent), concurrent
        assert all(r["ok"] or r["error"]["code"] == "operation_in_progress" for r in concurrent), concurrent
        r = execute(q)
        assert sql("SELECT request_payload IS NULL FROM growth_operation WHERE operation_id='%s'" % intent_id,"growth_coord_fixture").strip()=="1"
        bid = r["id"]
        frozen = ok(http({"operation":"recover","operation_id":q["operation_id"]}))
        latest = stored_evidence()
        for field in ("observed_members","observed_deliverable","uid_upper_bound","unknown_membership"):
            assert latest["scope"][field] == p["scope"][field], ("stale retry evidence",field,earlier,latest,p["scope"])
        assert frozen["pre_admission"] == latest
        assert earlier["attempt_number"] == 1 and latest["attempt_number"] == 2
        assert latest["observed_at"] >= earlier["observed_at"]
        assert latest["scope"]["observed_deliverable"] != earlier["scope"]["observed_deliverable"]
        assert dispatch_count() == before_count + 1
        assert frozen["first_readback"]["evidence"]["current"]["frozen_recipients"] == {
            k:p["scope"]["observed_deliverable"][k] for k in ("count","sha256")
        }, frozen
        # Simulate lost CRM completion and observation after native admission.
        sql("UPDATE growth_operation SET result=NULL,completed_at=NULL,first_readback=NULL WHERE operation_id='%s'" % q["operation_id"],
            "growth_coord_fixture")
        recovered = ok(http({"operation":"recover","operation_id":q["operation_id"]}))
        assert recovered["receipt"] == r and recovered["readback"]["current"]["frozen_recipients"] == frozen["readback"]["current"]["frozen_recipients"]
        assert execute(q) == r
        # Even another ordinary preference change must not rewrite evidence
        # of the already committed Intent or materialize another dispatch.
        sql("UPDATE users SET marketing_consent=0,marketing_revision=marketing_revision+1,marketing_changed_at=UTC_TIMESTAMP(6) WHERE userid=1002")
        assert ok(cli(q))["pre_admission"] == latest
        assert ok(http({"operation":"recover","operation_id":intent_id}))["pre_admission"] == latest
        assert stored_evidence() == latest and dispatch_count() == before_count + 1
        sql("UPDATE users SET marketing_consent=1,marketing_revision=marketing_revision+1,marketing_changed_at=UTC_TIMESTAMP(6) WHERE userid=1002")
        print("PASS pre-commit Native rollback, same-Intent retry evidence refresh, frozen recipient parity and immutable completed evidence")
        assert bid in [r["id"] for r in ok(http({"operation":"list","mode":"dispatch","search":str(bid)}))["list"]["items"]]
        dispatch_query = copy.deepcopy(q)
        assert r["kind"] == "dispatch"
        assert sql("SELECT COUNT(*) FROM send_list WHERE id=%d" % bid).strip() == "1"
        assert ok(http({"operation":"report","kind":"dispatch","id":bid}))["report"]["outcome"]["total"] == p["scope"]["observed_deliverable"]["count"]
        d["schedule"] = {"mode":"schedule","start_at":int(time.time())+600,"period_seconds":0,
                         "grace_seconds":120,"cooldown_seconds":0}
        d["title"] = "API scheduled fixture"
        q, _ = preview(d, "activate")
        r = execute(q)
        assert r["kind"] == "rule"
        aid = r["id"]
        d = draft("broadcast", aid, title="API edited schedule")
        d["schedule"]["start_at"] += 600
        q, _ = preview(d, "apply")
        assert execute(q)["id"] == aid
        status = ok(http({"operation":"report","kind":"rule","id":aid}))["report"]
        assert status["present"] and status["current"]["schedule"] == d["schedule"]
        assert status["current"]["next_due_at"] == d["schedule"]["start_at"]
        actual = native_outcome("schedule", due=d["schedule"]["start_at"])
        assert actual == {"first": True, "repeat": False}, actual
        status = ok(http({"operation":"report","kind":"rule","id":aid}))["report"]
        assert status["current"]["state"] == "finished" and status["current"]["next_due_at"] is None
        assert len(status["occurrences"]) == 1 and status["occurrences"][0]["outcome"]["total"] == p["scope"]["observed_deliverable"]["count"]
        assert ok(http({"operation":"report","kind":"rule","id":aid}))["report"] == ok(cli({"operation":"report","kind":"rule","id":aid}))["report"]
        assert policy_state() == policy_before
        print("PASS authenticated broadcast admission, concurrent/lost-response replay, frozen identity evidence, actual Native scheduled occurrence and report; original CRM policy unchanged")

        # Native condition journeys observe state episodes, not one message
        # per raw event. Only fixture SQL seeds retained business evidence.
        start=d["schedule"]["start_at"]+600
        # Fresh fixture account avoids prior BUY history in the shared fixture.
        sql(f"INSERT INTO users(userid,name,username,date,first_start,marketing_consent,marketing_revision,marketing_changed_at{uc}) VALUES (71001,'Journey','fixture','1700000000','sent',1,1,UTC_TIMESTAMP(6){uv})")
        definition={"kind":"all","conditions":[{"kind":"users","ids":[71001]},
                    {"kind":"history","metric":"buy","operator":"at_least","count":1,"days":1}]}
        cond=draft("segment",title="Fixture recent purchase episode",definition=definition)
        cq,_=preview(cond,"apply");condition_segment=execute(cq)["id"]
        cond=draft("broadcast",title="Fixture condition journey",group="seg_"+str(condition_segment))
        # Reuse the already qualified marketing copy and native content shape.
        cond["content"]=copy.deepcopy(d["content"])
        cond["purpose"]="marketing"
        cond["schedule"]={"mode":"condition","start_at":start,"period_seconds":0,"grace_seconds":0,"cooldown_seconds":0}
        cq,_=preview(cond,"activate")
        cid=execute(cq)["id"]
        def condition_report():
            return ok(http({"operation":"report","kind":"rule","id":cid}))["report"]
        def tick(at):
            assert native_outcome("schedule",due=at)=={"first":True,"repeat":False}
            return condition_report()
        def pay(ref,at,state="approved"):
            sql("INSERT INTO pays(hash_id,user_id,type,price,request_date,state) VALUES ('"+ref+"',71001,'BUY_SUB',100,"+str(at)+",'"+state+"')")
        assert tick(start)["occurrences"]==[]
        pay("fixture-condition-pending",start,"declined")
        assert tick(start+60)["occurrences"]==[]
        pay("fixture-condition-positive",start)
        # Native transaction failure rolls back occurrence, recipients and
        # episode checkpoint together, then an ordinary restart admits once.
        sql("CREATE TRIGGER fixture_condition_rollback BEFORE UPDATE ON broadcast_automations FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture_condition_rollback'")
        try:
            native_outcome("schedule",failed=True,due=start+120)
            failed=condition_report()
            assert failed["current"]["next_due_at"]==start+120 and failed["occurrences"]==[]
        finally:
            sql("DROP TRIGGER fixture_condition_rollback")
        admitted=tick(start+120)
        assert len(admitted["occurrences"])==1
        assert admitted["occurrences"][0]["outcome"]["total"]==1
        pay("fixture-condition-late",start-20)
        assert len(tick(start+300)["occurrences"])==1
        pay("fixture-condition-unknown",0)
        assert len(tick(start+360)["occurrences"])==1
        sql("UPDATE pays SET request_date="+str(start-30)+" WHERE hash_id='fixture-condition-unknown'")
        assert len(tick(start+420)["occurrences"])==1
        later=start+86401
        assert len(tick(later)["occurrences"])==1
        pay("fixture-condition-return",later)
        assert len(tick(later+60)["occurrences"])==2
        # Native definition revisions require a fresh reviewed configuration.
        changed=draft("segment",condition_segment,title="Fixture revised condition")
        changed["definition"]={"kind":"users","ids":[71001]}
        sq,_=preview(changed,"apply");execute(sq)
        current=tick(later+120)
        assert current["current"]["state"]=="review" and current["current"]["reason"]=="definition_changed"
        assert len(current["occurrences"])==2
        assert current==ok(cli({"operation":"report","kind":"rule","id":cid}))["report"]
        assert policy_state()==policy_before
        print("PASS Native condition episode, real retained purchase, negative/unknown history, delayed/reordered evidence, rollback/restart and definition-change review")

        # A separate Native condition can observe retained payment history
        # and a local subscription transition without an event bus.
        start2=later+600
        sql(f"INSERT INTO users(userid,name,username,date,first_start,marketing_consent,marketing_revision,marketing_changed_at{uc}) VALUES (71002,'Journey','fixture','1700000000','sent',1,1,UTC_TIMESTAMP(6){uv})")
        definition={"kind":"all","conditions":[{"kind":"users","ids":[71002]},
                    {"kind":"any","conditions":[{"kind":"history","metric":"topup","operator":"at_least","count":1,"days":1},
                                                {"kind":"subscription","status":"valid"}]}]}
        cq,_=preview(draft("segment",title="Fixture payment or service episode",definition=definition),"apply")
        second_segment=execute(cq)["id"]
        cond=draft("broadcast",title="Fixture payment or service journey",group="seg_"+str(second_segment))
        cond["content"]=copy.deepcopy(d["content"])
        cond["schedule"]={"mode":"condition","start_at":start2,"period_seconds":0,"grace_seconds":0,"cooldown_seconds":0}
        cq,_=preview(cond,"activate")
        cid=execute(cq)["id"]
        assert tick(start2)["occurrences"]==[]
        sql("INSERT INTO pays(hash_id,user_id,type,price,request_date,state) VALUES ('fixture-condition-topup',71002,'INCREASE_WALLET',100,"+str(start2)+",'approved')")
        assert tick(start2+60)["occurrences"][0]["outcome"]["total"]==1
        assert len(tick(start2+86401)["occurrences"])==1
        # Actual stored local entitlement validity (not provider traffic).
        sql(f"INSERT INTO orders_list(userid,token,fileid,server_id,remark,expire_date,link,amount,status,date{oc}) VALUES (71002,'fixture',7,2,'fixture',{start2+172800},'',100,1,'fixture'{ov})")
        assert len(tick(start2+86461)["occurrences"])==2
        assert len(tick(start2+86521)["occurrences"])==2
        assert policy_state()==policy_before
        print("PASS Native retained approved topup and local valid subscription condition episodes, with no duplicate admission")

        # Restore the independent CRM store only, preserving an actual
        # completed Intent and exact receipt, then prove no repeat dispatch.
        original = ok(http({"operation":"recover","operation_id":dispatch_query["operation_id"]}))
        source_before = source_digest()
        sql("CREATE DATABASE growth_coord_restore CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci; "
            "GRANT SELECT,INSERT,UPDATE ON growth_coord_restore.* TO 'coord_fixture'@'localhost'", "growth_coord_fixture")
        args = ["--no-defaults","--protocol=SOCKET","--socket="+str(work/"mysql.sock"),"-uroot"]
        dump = subprocess.check_output(["mariadb-dump",*args,"--single-transaction","growth_coord_fixture"], env=env, timeout=30)
        subprocess.run(["mariadb",*args,"growth_coord_restore"], input=dump, env=env, check=True, capture_output=True, timeout=30)
        restored = copy.deepcopy(cfg)
        restored["analytics"]["database"] = "growth_coord_restore"
        config.write_text(json.dumps(restored))
        try:
            recovered = ok(cli({"operation":"recover","operation_id":dispatch_query["operation_id"]}))
            assert recovered["receipt"] == original["receipt"] and recovered["first_readback"] == original["first_readback"]
            assert recovered["pre_admission"] == original["pre_admission"]
            replay = ok(cli(dispatch_query))
            assert replay["receipt"] == original["receipt"] and replay["pre_admission"] == original["pre_admission"]
            assert source_digest() == source_before
        finally:
            config.write_text(json.dumps(cfg))
        print("PASS actual CRM operation evidence backup/restore and replay without Native write")
        from qualify_ai_workflow import qualify_ai_workflow
        qualify_ai_workflow(http,request,sql,source_digest,policy_state,policy_before)
        assert peer_digest()==peer_initial
        print("PASS second registered Native installation unchanged throughout primary workflows",flush=True)
        qualify_operational_boundaries(http,sql,source_digest,peer_digest,peer_schema)
        qualify_commercial_scale(request,sql,source_digest,peer_digest,policy_state)
        trials()


def qualify_commercial_scale(request,sql,source_digest,peer_digest,policy_state):
    """Representative large commercial read on synthetic unique owners.
    All writes below are fixture setup, never API or real campaign writes."""
    ids=list(range(880001,881025))
    uc,uv=optional_insert_fields(sql,"users",refcode="'0'")
    for i in range(0,len(ids),128):
        rows=",".join(f"({uid},'Fixture scale','fixture',50000,'1700000000','sent',1,1,UTC_TIMESTAMP(6){uv})" for uid in ids[i:i+128])
        sql(f"INSERT INTO users(userid,name,username,wallet,date,first_start,marketing_consent,marketing_revision,marketing_changed_at{uc}) VALUES "+rows)
    before=(source_digest(),peer_digest(),policy_state())
    peaks=[]
    def read(body):
        r=request("commercial_quote","fixture",auth=READ_TOKEN,method="POST",body=body)
        assert r["ok"],r
        peaks.append(r["peak_child_memory_bytes"])
        return r["quote"]
    q={"definition":{"kind":"users","ids":ids},"request":{"route":"standard","plan_id":7},"preflight":{"purpose":"marketing"}}
    start=len(request.metrics)
    aggregate=read(q)
    assert aggregate["native_summary"]["count"]==len(ids),aggregate
    assert aggregate["ordinary_prices"]["known_price_requests"]==len(ids),aggregate
    assert aggregate["preflight"]["scope"]["observed_members"]["count"]==len(ids)
    assert aggregate["preflight"]["scope"]["observed_deliverable"]["count"]==len(ids)
    assert aggregate["preflight"]["operational_markers"]["matched"]["has_unresolved"]==0

    rows=[];offset=0;largest=0
    while offset is not None:
        part=read(dict(q,view="rows",offset=offset,limit=256,page_bytes=524288,
                       expected_result_sha256=aggregate["result_sha256"]))
        page=part["page"]
        assert part["result_sha256"]==aggregate["result_sha256"]
        assert page["offset"]==offset and page["returned"]==len(page["rows"])>0,page
        assert page["rows_json_bytes"]<=524288 or page["row_exceeds_byte_budget"]
        largest=max(largest,page["rows_json_bytes"])
        rows.extend(page["rows"])
        offset=page["next_offset"]
    assert [row["customer_id"] for row in rows]==ids
    assert sum(row["ordinary"]["final_price_toman"] for row in rows)==aggregate["ordinary_prices"]["sum_toman"]
    assert aggregate["ordinary_units"]["volume_bytes"]["effective_total"]==sum(
        int(row["ordinary"]["units"]["volume_bytes"]["effective_total"]) for row in rows)
    assert all(row["preflight"]["deliverable"] for row in rows)

    assert before==(source_digest(),peer_digest(),policy_state())
    m=request.metrics[start:]
    print("COMMERCIAL_SCALE_METRICS "+json.dumps(dict(customers=len(ids),pages=len(m)-1,
        summary_bytes=m[0]["response_bytes"],summary_seconds=round(m[0]["seconds"],3),
        page_seconds=round(sum(x["seconds"] for x in m[1:]),3),largest_rows_array_bytes=largest,
        total_page_response_bytes=sum(x["response_bytes"] for x in m[1:]),
        summary_child_peak_bytes=peaks[0],max_page_child_peak_bytes=max(peaks[1:]))),flush=True)
    print("PASS commercial distinct-customer scale, complete ordered pages and aggregate parity, no writes",flush=True)


def qualify_operational_boundaries(http,sql,source_digest,peer_digest,peer_schema):
    """Positive operations and scoped registry evidence on two real registrations."""
    def ok(result):
        assert result["ok"],result
        return result
    def call(body,token=TOKEN,instance="fixture"):
        return http(body,auth=token,instance=instance)
    def apply(body,token=TOKEN,instance="fixture"):
        p=ok(call(body,token,instance))["preview"]
        assert p["approval"]
        q=dict(body,approval=p["approval"])
        if body["operation"]=="preview":q["operation"]="execute"
        else:q["action"]="execute"
        return q,ok(call(q,token,instance))
    def history(token,instance):
        return {r["operation_id"] for r in ok(call(dict(operation="history",limit=1000),token,instance))["items"]}
    def segment(handle,title,token=TOKEN,instance="fixture"):
        d=ok(call(dict(operation="prepare",mode="segment"),token,instance))["draft"]
        d.update(title=title,definition=dict(kind="crm_selection",selection=handle))
        return dict(operation="preview",action="apply",operation_id=uuid.uuid4().hex,draft=d)

    assert http(dict(operation="prepare",mode="segment"),auth=SECOND_ACTOR_TOKEN,instance="peer",status=403)["error"]["code"]=="instance_not_authorized"
    # Same numeric customer exists in both sources. A handle is not portable
    # merely because its member count and explicit UID recipe are the same.
    recipe=dict(kind="customer_ids",customer_ids=[1001])
    handles={}
    for instance in ("fixture","peer"):
        r=ok(call(dict(operation="select",selection=recipe),instance=instance))
        assert r["summary"]["customer_count"]==1
        handles[instance]=r["selection"]
    assert handles["fixture"]["source_id"]!=handles["peer"]["source_id"]
    assert handles["fixture"]["membership_sha256"]!=handles["peer"]["membership_sha256"]
    before=(source_digest(),peer_digest())
    for source,target in (("fixture","peer"),("peer","fixture")):
        result=call(segment(handles[source],"Fixture foreign handle",instance=target),instance=target)
        assert not result["ok"] and result["error"]["code"]=="selection_source_changed",result
    assert (source_digest(),peer_digest())==before

    # Distinct authorized actors can each create and recover their own Intent.
    # The registry is instance-owned, not actor-private; only operation
    # history/receipt ownership is actor-specific.
    qa,ra=apply(segment(handles["fixture"],"Fixture second actor",SECOND_ACTOR_TOKEN),
                SECOND_ACTOR_TOKEN)
    assert ra["state"]=="native_committed"
    actor_receipt=ra["receipt"]
    assert ok(call(dict(operation="recover",operation_id=qa["operation_id"]),SECOND_ACTOR_TOKEN))["receipt"]==actor_receipt
    assert ok(call(dict(operation="retry",operation_id=qa["operation_id"]),SECOND_ACTOR_TOKEN))["receipt"]==actor_receipt
    assert qa["operation_id"] in history(SECOND_ACTOR_TOKEN,"fixture")
    assert qa["operation_id"] not in history(TOKEN,"fixture")
    for operation in ("recover","retry"):
        denied=call(dict(operation=operation,operation_id=qa["operation_id"]))
        assert not denied["ok"] and denied["error"]["code"]=="operation_identity_conflict",denied
    primary_before=source_digest()
    qp,rp=apply(segment(handles["peer"],"Fixture peer segment",instance="peer"),instance="peer")
    assert rp["state"]=="native_committed" and source_digest()==primary_before
    peer_id=rp["receipt"]["id"]
    assert sql("SELECT title FROM customer_segments WHERE id=%d"%peer_id,peer_schema).strip()=="Fixture peer segment"
    assert ok(call(dict(operation="recover",operation_id=qp["operation_id"]),instance="peer"))["receipt"]==rp["receipt"]
    assert ok(call(dict(operation="retry",operation_id=qp["operation_id"]),instance="peer"))["receipt"]==rp["receipt"]
    assert qp["operation_id"] in history(TOKEN,"peer")
    assert qp["operation_id"] not in history(TOKEN,"fixture")
    for operation in ("recover","retry"):
        denied=call(dict(operation=operation,operation_id=qp["operation_id"]))
        assert not denied["ok"] and denied["error"]["code"]=="operation_identity_conflict",denied

    sources_before=(source_digest(),peer_digest())
    # These scope-only proposals must not overlap the later 777-day durable
    # allocation fixture. Keep the real overlap protection active.
    records={}
    for instance in ("fixture","peer"):
        rid="fixture-boundary-"+instance
        q,r=apply(dict(operation="registry",action="preview",kind="proposal",change="upsert",
                       record_id=rid,operation_id=uuid.uuid4().hex,record={"behaviors":["single"],
                       "min_elapsed_days_exclusive":0,"max_elapsed_days_inclusive":1}),instance=instance)
        assert r["state"]=="crm_committed"
        assert ok(call(dict(operation="recover",operation_id=q["operation_id"]),instance=instance))==r
        records[instance]=(rid,q)
    def list_ids(instance,token=TOKEN):
        return {x["id"] for x in ok(call(dict(operation="registry",action="list",kind="proposal",limit=1000),token,instance))["items"]}
    for instance,foreign in (("fixture","peer"),("peer","fixture")):
        own,q=records[instance]
        other,_=records[foreign]
        assert own in list_ids(instance) and other not in list_ids(instance)
        assert q["operation_id"] in history(TOKEN,instance)
        denied=call(dict(operation="registry",action="preview",kind="proposal",record_id=other,
                         operation_id=uuid.uuid4().hex,change="remove"),instance=instance)
        assert not denied["ok"] and denied["error"]["code"]=="registry_instance_conflict",denied
        denied=call(dict(operation="recover",operation_id=records[foreign][1]["operation_id"]),instance=instance)
        assert not denied["ok"] and denied["error"]["code"]=="operation_identity_conflict",denied
    assert list_ids("fixture",SECOND_ACTOR_TOKEN)==list_ids("fixture")
    assert records["fixture"][1]["operation_id"] not in history(SECOND_ACTOR_TOKEN,"fixture")
    assert (source_digest(),peer_digest())==sources_before
    print("PASS positive distinct actor/source ownership, source-bound selection, scoped registry and same-owner receipt recovery on two registered Native instances",flush=True)


def qualify_trials(http, cli, sql, draft, preview, execute, ok, source_digest):
    """Exercise real Native offer owners through both CRM transports, offline."""
    sql("""INSERT INTO server_plans(id,catid,server_id,title,duration_seconds,volume_bytes,
           price,descr,active,date,provider_group_ids)
           VALUES (77001,1,2,'Trial',86400,1073741824,0,'fixture',1,'fixture','[1]')""")
    caps = ok(http(dict(operation="capabilities", source=True), auth=READ_TOKEN))
    assert caps["source_features"]["trial_offers"] == "supported"
    denied = http(dict(operation="prepare", mode="trial"), auth=READ_TOKEN, status=403)
    assert denied["error"]["code"] == "capability_not_authorized"
    group = draft("segment", title="Trial group", definition=dict(kind="users", ids=[1001, 1002]))
    sid = execute(preview(group, "apply")[0])["id"]
    offer = draft("trial", title="Fixture trial")
    offer["terms"].update(name=offer["title"], group_id=sid, plan_id=77001, server_id=2,
                          volume_bytes=524288000, duration_seconds=43200, eligibility="both",
                          priority=10, status="paused", starts_at=None, ends_at=None)
    saved = execute(preview(offer, "save")[0])
    loaded = ok(http(dict(operation="prepare", saved_key=saved["working_key"])))
    assert loaded["draft"] == offer and loaded["saved_revision"] == saved["revision"]
    query, _ = preview(offer, "apply", saved)
    assert not http(dict(query, approval="0"*64))["ok"]
    receipt = execute(query)
    oid = receipt["id"]
    recover = dict(operation="recover", operation_id=query["operation_id"])
    assert ok(http(recover))["receipt"] == receipt
    assert int(sql("SELECT COUNT(*) FROM trial_offers WHERE name='Fixture trial'")) == 1

    def detail():
        return ok(http(dict(operation="detail", mode="trial", id=oid), auth=READ_TOKEN))["detail"]

    def transition(action):
        q = dict(operation="transition", action="preview", mode="trial", id=oid,
                 transition=action, operation_id=uuid.uuid4().hex)
        before = source_digest()
        approval = ok(http(q))["preview"]["approval"]
        assert source_digest() == before
        q.update(action="execute", approval=approval)
        r = ok(http(q))
        assert r["receipt"]["native_commit_acknowledged"] and not r["retry_available"]
        assert ok(cli(q))["receipt"] == r["receipt"]

    result = detail()
    assert result["offer"]["status"] == "paused" and result["audience"]["plan_available"]
    rows = ok(http(dict(operation="list", mode="trial"), auth=READ_TOKEN))["list"]["items"]
    assert any(r["id"] == oid and r["current_round"] == 1 for r in rows)
    changed = draft("trial", oid)
    changed["terms"]["priority"] += 1
    assert execute(preview(changed, "apply")[0])["id"] == oid
    assert detail()["offer"]["priority"] == 11
    transition("resume")
    transition("pause")
    transition("resume")
    assert detail()["offer"]["current_round"] == 1

    def message(group, **destination):
        button = dict(kind="trial", text="🎁 دریافت تست رایگان", **destination)
        d = draft("broadcast", title="Trial message", group=group, purpose="marketing", buttons=[[button]])
        d["content"].update(type="text", text="Trial message", text_html="Trial message")
        return d

    pin = dict(offer_id=oid, offer_round=1)
    for destination in ({}, dict(offer_id=oid), pin):
        msg = message("seg_"+str(sid), **destination)
        saved = execute(preview(msg, "save")[0])
        resumed = ok(http(dict(operation="prepare", saved_key=saved["working_key"])))["draft"]
        assert resumed["buttons"] == msg["buttons"]
        dispatch = execute(preview(resumed, "activate", saved)[0])
        assert dispatch["kind"] == "dispatch"
        assert json.loads(sql("SELECT button_definition FROM send_list WHERE id=%d" % dispatch["id"])) == msg["buttons"]

    for amount in (0, 15):
        stage = dict(key=uuid.uuid4().hex, revision=None, message=message("campaign", **pin),
                     timing=dict(anchor="end", value=-500, grace_seconds=60), conditions=None)
        exclusion = dict(kind="trial_claimed", offer_id=oid, round=1, negated=True, follow_button=True)
        reminder = dict(key=uuid.uuid4().hex, revision=None, message=message("campaign", **pin),
                        timing=dict(anchor="end", value=-30, grace_seconds=60),
                        conditions=dict(kind="all", conditions=[dict(kind="stage_ack", stage=stage["key"]), exclusion]))
        d = draft("campaign", title="Trial campaign", amount=amount, type="percent", start=0,
                  end=None, relative_duration=600, remaining=9, stages=[stage, reminder])
        d["config"] = dict(d["config"], segments=[sid], trial=dict(offer_id=oid, round=1))
        campaign = execute(preview(d, "activate")[0])
        read = draft("campaign", campaign["id"])
        assert read["config"]["trial"] == d["config"]["trial"]
        assert read["stages"][0]["message"]["buttons"] == stage["message"]["buttons"]
        assert read["stages"][1]["conditions"] == reminder["conditions"]

    # Only the generated exclusion follows the replacement. The identical
    # hand-authored predicate intentionally keeps the original offer and round.
    replacement = copy.deepcopy(offer)
    replacement["title"] = replacement["terms"]["name"] = "Replacement trial"
    other = execute(preview(replacement, "apply")[0])["id"]
    assert other != oid
    authored = copy.deepcopy(d)
    manual = dict(kind="trial_claimed", offer_id=oid, round=1, negated=True)
    authored["stages"][1]["conditions"]["conditions"].append(manual)
    baseline = execute(preview(authored, "save")[0])
    for saved in (None, baseline):
        edited = (copy.deepcopy(authored) if saved is None else
                  ok(http(dict(operation="prepare", saved_key=saved["working_key"])))["draft"])
        edited["stages"][1]["message"]["buttons"][0][0]["offer_id"] = other
        query, p = preview(edited, "activate", saved)
        shown = p["definition"]["stages"][1]["conditions"]
        assert shown == p["facts"]["campaign_stages"]["items"][1]["conditions"], p["facts"]
        assert shown["conditions"] == [dict(kind="stage_ack", stage=stage["key"]),
                                        dict(exclusion, offer_id=other), manual], shown
        if saved:
            stored = draft("campaign", execute(query)["id"])
            assert stored["stages"][1]["conditions"] == shown

    # The benefit reaches both users. Stage 0 reaches one of those users
    # and stage 1 reaches a different group, outside the selected offer.
    scoped = copy.deepcopy(d)
    for index, uid in enumerate((1001, 1003)):
        segment = draft("segment", title=f"Trial stage {index}", definition=dict(kind="users", ids=[uid]))
        group_id = execute(preview(segment, "apply")[0])["id"]
        scoped["stages"][index]["message"]["group"] = f"seg_{group_id}"
        scoped["stages"][index]["conditions"] = None
    scoped_query, p = preview(scoped, "activate")
    destinations = p["facts"]["trial_destinations"]
    for source, count in (("benefit", 2), (0, 1), (1, 0)):
        rows = [r for r in destinations if source in r["sources"]]
        assert len(rows) == 1 and rows[0]["offer_id"] == oid and rows[0]["round"] == 1, rows
        assert rows[0]["status"] == "open" and rows[0]["audience"]["eligible"] == count, rows
    scoped_id = execute(scoped_query)["id"]
    # A terminal stage has no live Native snapshot. Even if the campaign
    # still has an audience, no current eligible count can be inferred.
    rule = ok(http(dict(operation="detail", mode="campaign", id=scoped_id)))["detail"]["campaign_stages"]["items"][0]["rule"]["id"]
    end = dict(operation="transition", action="preview", mode="broadcast", id=rule,
               transition="end", operation_id=uuid.uuid4().hex)
    ok(http(dict(end, action="execute", approval=ok(http(end))["preview"]["approval"])))
    current = draft("campaign", scoped_id)
    current["stages"][1]["message"]["title"] = "Revised live stage"
    _, p = preview(current, "apply")
    assert p["facts"]["campaign_stages"]["items"][0]["terminal"]
    assert all(r.get("audience") is None for r in p["facts"]["trial_destinations"] if 0 in r["sources"])

    stale, _ = preview(d, "activate")
    transition("regrant")
    current = detail()["offer"]
    assert current["current_round"] == 2 and current["status"] == "paused"
    assert not http(stale)["ok"]
    before = source_digest()
    report_query = dict(operation="report", kind="trial", id=oid, round=1, days=5)
    report = ok(http(report_query, auth=READ_TOKEN))["report"]
    assert report == ok(cli(report_query, token=READ_TOKEN))["report"]
    assert report["round"] == 1 and report["total"]["claims"] == report["total"]["paid_amount"] == 0
    assert "5" in report["after_provision"]["windows"]
    assert source_digest() == before
    print("TRIAL_INTEGRATION_PASS offers, draft/receipt replay, scoped CTA, linked reminders, stale approval and reports", flush=True)
