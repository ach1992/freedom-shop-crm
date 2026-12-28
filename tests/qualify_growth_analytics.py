"""Exercise semantic analytics against real Native retained purchase relations."""
from collections import Counter, defaultdict
from native_fixture import optional_insert_fields, retained_attempt, retained_settled_attempt
from datetime import datetime
import json
import math
import statistics
from pathlib import Path
import subprocess
import time
from zoneinfo import ZoneInfo
from qualify_growth_api import configure_principal, fpm

DAY=86400
GIB=1073741824

def cold_start_consumer(request, auth, intents):
    """Protocol-only consumer: user intents specify time, dimensions and metrics.
    No schema imports, source credentials, SQL, or private runtime access."""
    before=len(request.metrics)
    def call(command, query=None, instance=None):
        extra={"query":json.dumps(query)} if query is not None else None
        response=request(command,instance,auth=auth,extra_query=extra)
        assert response["ok"],response
        return response
    initial=call("capabilities",{"index":True})
    assert initial["access"]["capabilities"]==["read"]
    assert len(initial["instances"])==1
    instance=next(iter(initial["instances"]))
    focus=initial["discovery"]["command"]
    name=focus["command"]
    assert initial["commands"][name]["method"]=="GET"
    menu=call("capabilities",focus)["commands"][name]
    results=[]
    for intent in intents:
        # The requested dimensions/metrics determine the compatible dataset.
        # Prefer the grain with no extra sequence semantics when both qualify.
        dims=set(intent["group_by"])|set(intent.get("filters",{}))
        metrics=set(intent["metrics"])
        compatible=[k for k,d in menu["datasets"].items() if dims<=set(d["dimensions"]) and metrics<=set(d["metrics"])]
        assert compatible, intent
        dataset=compatible[0]
        selector=dict(menu["discovery"]["focus"],dataset=dataset,mode="aggregate",metrics=intent["metrics"])
        desc=call("capabilities",selector)["commands"][name]
        forms=desc["parameters"]["query"]["json_schema"]["oneOf"]
        assert len(forms)==1
        fields=forms[0]["properties"]
        assert dims<=set(fields["filters"]["properties"])
        assert metrics<=set(fields["metrics"]["items"]["enum"])
        assert set(desc["datasets"][dataset]["metrics"])==metrics
        assert desc["result_contract"]["location"]=="instances[instance].analytics"
        coverage_fields=desc["result_contract"]["coverage"]["fields"]
        q=dict(desc["examples"][dataset]["query"],timezone="UTC",**{k:v for k,v in intent.items() if k!="timezone"})
        if "timezone" in intent:q["timezone"]=intent["timezone"]
        # A deliberately small first page tests continuation, not a server cap.
        q["limit"]=2
        first=call(name,q,instance)["instances"][instance]["analytics"]
        coverage=first["coverage"]
        assert set(coverage)=={k for k,v in coverage_fields.items() if dataset in v.get("returned_for",v["datasets"])}
        for key,value in coverage.items():
            spec=coverage_fields[key]
            assert spec["description"]
            assert (value is None and spec.get("nullable") is True or
                    type(value) is {"integer":int,"boolean":bool}[spec["type"]]),(key,value,spec)
            if dataset not in spec["datasets"]:assert value==0,(key,value)
        rows=list(first["page"]["rows"])
        offset=first["page"]["next_offset"]
        while offset is not None:
            page=call(name,dict(q,offset=offset),instance)["instances"][instance]["analytics"]
            assert page["result_sha256"]==first["result_sha256"],"unstable result"
            rows.extend(page["page"]["rows"]);offset=page["page"]["next_offset"]
        assert len(rows)==first["page"]["total"]
        results.append((rows,first["coverage"]))
    discovery=[m for m in request.metrics[before:] if m["command"]=="capabilities"]
    print("PASS semantic cold-start protocol: "+json.dumps({
        "questions":len(intents),"calls":len(request.metrics)-before,
        "discovery_bytes":[m["response_bytes"] for m in discovery],
        "private_source_access":False}),flush=True)
    return results


def qualify_analytics(invoke, detail, user, pay, operation, sql, writer, custom, dumps, now,
                      db, peer, empty, work, env, native, app=None, active=None, scale=False):
    seq_uid=876509001;tie_uid=876509002
    seq_owner=user(seq_uid,400);user(tie_uid,400)
    expected=[(now-160*DAY,7,2,100),(now-100*DAY,8,2,200),
              (now-70*DAY,9,2,300),(now-25*DAY,10,12,400)]
    for stamp,plan,server,amount in expected:
        pay(seq_uid,0,amount,plan,server,stamp=stamp,volume=2,days=31,state="paid" if plan==8 else "approved")
    pay(seq_uid,60,35,9,2,kind="INCREASE_VOLUME_1",volume=1)
    for age,plan,amount in ((90,7,100),(60,8,200),(60,9,210),(30,10,300)):
        pay(tie_uid,age,amount,plan,2)
    # A future historical terminal invoice is a positive but future-dated
    # observation; a future ledger-invalid modern completion is uncertainty.
    # Neither may enter the requested historical window.
    pay(seq_uid,0,100,state="paid",stamp=now+100000)
    operation(seq_uid,seq_owner,990001,-2,101,valid=False)
    # Synthetic retained operational evidence, independent from qualified
    # sale truth. Use actual Native schema and exact linked record IDs.
    attempt_pay=pay(seq_uid,4,100,state="pending")
    pc,pv=optional_insert_fields(lambda q:sql(q,db),"payment_attempts",order_hash=f"(SELECT hash_id FROM pays WHERE id={attempt_pay})")
    sql(f"INSERT INTO payment_attempts(pay_row_id,provider,quote_amount,quote_currency,stage,created_at{pc}) VALUES({attempt_pay},'bank_transfer',100,'IRT','review',FROM_UNIXTIME({now-4*DAY}){pv})",db)
    sql(f"INSERT INTO discounts(id,hash_id,type,amount,expire_date,expire_count) VALUES(99001,'semantic-fixture','percent',10,{now+DAY},10)",db)
    sql(f"INSERT INTO discount_redemptions(discount_id,service_operation_id,userid,state,held_at,consumed_at) VALUES(99001,704,876500006,'consumed',FROM_UNIXTIME({now-5*DAY}),FROM_UNIXTIME({now-4*DAY}))",db)
    # Independent retained-payment matrix, including the cancelled service
    # whose original external financial claim remains open after supersession.
    cases=[
        ("expired","nowpayments","review","partially_paid",True,"financial_review",True),
        ("service_superseded","nowpayments","review","confirmed",True,"financial_review",True),
        ("service_superseded","bank_transfer","review",None,True,"financial_review",True),
        ("have_sent","bank_transfer","review",None,True,"financial_review",True),
        ("send","bank_transfer","pending",None,False,"waiting_recorded",True),
        ("pending","nowpayments","creating",None,False,"processing",True),
        ("expired","nowpayments","checking",None,False,"processing",True),
        ("service_superseded","nowpayments","fulfilling",None,False,"processing",True),
        ("expired","nowpayments","expired",None,True,"closed",False),
        ("service_superseded","bank_transfer","cancelled",None,True,"closed",False),
        ("declined","bank_transfer","done",None,True,"closed",False),
        ("expired_pending","bank_transfer","failed",None,False,"closed",False),
        ("paid","bank_transfer","review",None,False,"recorded_payment",False),
        ("mismatched_plan","bank_transfer","expired",None,False,"closed",False),
        ("fixture_unknown","bank_transfer","UNSUPPORTED",None,False,"unknown",False),
        ("pending_payment","bank_transfer","pending",None,False,"waiting_recorded",True),
    ]
    payment_ids={};payment_cases={}
    for i,(state,provider,stage,status,pinned,observation,unresolved) in enumerate(cases):
        uid=876509100+i;owner=user(uid,400)
        if i==2:
            pid=operation(uid,owner,990010,2,100,stage="cancelled")
            sql(f"UPDATE pays SET state='{state}',draft_expires_at={now-1} WHERE id={pid}",db)
        else:pid=pay(uid,2,100,state=state)
        aid=retained_attempt(lambda stmt:sql(stmt,db),pid,provider,stage,now,provider_status=status,pinned=pinned)
        payment_ids[pid]=aid
        payment_cases[pid]=dict(uid=uid,stage=state if state!="fixture_unknown" else "other",
            attempt_stage=stage if stage!="UNSUPPORTED" else "other",observation=observation,unresolved=unresolved,
            service_stage="cancelled" if i==2 else None, historical_paid=int(state=="paid"))
    # R2-01: the same recorded financial state has three distinct service
    # outcomes. A still-future original draft deadline is not an open draft.
    settled_cases={}
    for i,(stage,funding,sales) in enumerate((("completed","funded",1),
            ("cancelled","request_invalidated",0),("funded","funded",0))):
        uid=876509130+i;owner=user(uid,400);op=990020+i
        pid=operation(uid,owner,op,2,100,stage=stage)
        aid,credit=retained_settled_attempt(lambda stmt:sql(stmt,db),pid,op,now,funding)
        payment_ids[pid]=aid
        payment_cases[pid]=dict(uid=uid,stage="paid",attempt_stage="done",observation="recorded_payment",
            unresolved=False,service_stage=stage,historical_paid=0)
        settled_cases[pid]=(uid,op,stage,funding,sales)
    uid=876509139;user(uid,400)
    pid=pay(uid,2,100,state="paid")
    aid=retained_attempt(lambda stmt:sql(stmt,db),pid,"bank_transfer","done",now,pinned=True)
    sql(f"UPDATE pays SET draft_expires_at={now+86400} WHERE id={pid}",db)
    payment_cases[pid]=dict(uid=uid,stage="paid",attempt_stage="done",observation="recorded_payment",
        unresolved=False,service_stage=None,historical_paid=1)
    settled_cases[pid]=(uid,None,None,None,1)
    # Compare actual Native receipt scope independently from the CRM mapping.
    native_claim_query=subprocess.run(["php","-r","require 'src/Finance/GatewayClient.php';echo achbotGatewayAttentionReceiptScope();"],
        cwd=native,env=env,check=True,text=True,capture_output=True,timeout=10).stdout
    observed_claims={int(x) for x in sql("SELECT p.id FROM pays p JOIN payment_attempts a ON a.pay_row_id=p.id WHERE ("+
        native_claim_query+") AND p.id IN ("+",".join(map(str,payment_cases))+")",db).splitlines()}
    assert observed_claims=={pid for pid,c in payment_cases.items() if c["observation"]=="financial_review"}
    refusal_uid=876509150;refusal_owner=user(refusal_uid,400)
    operation(refusal_uid,refusal_owner,990011,3,100,kind="RENEW",source="automatic_renewal_refusal",stage="cancelled")
    sql("UPDATE service_operations SET failure_code='wallet_balance_insufficient' WHERE id=990011",db)
    # Original receipt proof, not a fake pin or current provider label.
    # These are retained synthetic facts; no real payment or provider I/O.
    native_lifecycle=(native/"src/Finance/CommercialConditions.php").exists()
    proof_cases={}
    if native_lifecycle:
        for provider,currency,quote_amount,known in (("nextpay","toman",100,1),("nowpayments","usd",1,0)):
            uid=seq_uid
            pid=pay(uid,4,100,kind="INCREASE_WALLET",state="paid")
            ref=f"fixture-original-{pid}"
            sql(f"UPDATE pays SET payid='{ref}',local_transition_known=1,local_expired_at_us={(now-3*DAY)*1000000} WHERE id={pid}",db)
            sql(f"""INSERT INTO payment_attempts(pay_row_id,provider,provider_reference,quote_amount,quote_currency,checkout_url,stage,
                wallet_invoice_sha256,invoice_expires_at,issued_at_us,local_verified_at_us,created_at)
                VALUES({pid},'{provider}','{ref}',{quote_amount},'{currency}','https://fixture.invalid/{ref}','done','',{now-3*DAY},
                {(now-4*DAY)*1000000},{(now-2*DAY)*1000000},FROM_UNIXTIME({now-4*DAY}))""",db)
            # Ledger DATETIMEs are UTC even on hosts using local system time.
            sql(f"""SET SESSION time_zone='+00:00';
                INSERT INTO wallet_entries(source_kind,source_ref,leg,user_row_id,userid,delta_toman,balance_before,balance_after,actor_userid,created_at)
                VALUES('payment_credit','{pid}',0,{seq_owner},{uid},100,1000,1100,9001,FROM_UNIXTIME({now-DAY}))""",db)
            pin=subprocess.run(["php","-r", "require 'src/Finance/PaymentCredit.php';$db=new mysqli('localhost','customer_fixture_reader','fixture-only','customer_fixture',0,$argv[1]);$id=(int)$argv[2];$p=achbotProviderRow($db,'SELECT * FROM pays WHERE id=?','i',[$id]);$a=achbotProviderRow($db,'SELECT * FROM payment_attempts WHERE pay_row_id=?','i',[$id]);echo achbotCreditInvoiceFingerprint($p,$a);",str(work/"mysql.sock"),str(pid)],cwd=native,env=env,check=True,text=True,capture_output=True,timeout=10).stdout
            assert len(pin)==64 and all(c in "0123456789abcdef" for c in pin),pin
            sql(f"""UPDATE payment_attempts a JOIN wallet_entries w ON w.source_kind='payment_credit' AND w.source_ref=CAST(a.pay_row_id AS CHAR)
                SET a.wallet_invoice_sha256='{pin}',a.wallet_credit_entry_id=w.id,a.wallet_credit_basis='manual',a.wallet_funding_result='wallet_only' WHERE a.pay_row_id={pid}""",db)
            proof_cases[pid]=(provider,known)
    snapshot=dumps()
    def q(dataset="purchase_events",mode="aggregate",**kw):
        return dict(dataset=dataset,mode=mode,start=now+1-180*DAY,end_exclusive=now+1,**kw)
    def get(query,key="main",config=writer,ok=True,raw=False):
        result=invoke("analytics",key,query,config=config,ok=ok,raw=raw)
        return result if raw or key is None or not ok else result["analytics"]
    # Each grain is counted against independent retained Native rows; a
    # recorded done/completed/consumed state never becomes a paid event.
    oracle={
        "checkout_intents":("pays","id","request_date","(type IN ('BUY_SUB','RENEW_ACCOUNT') OR type LIKE 'INCREASE!_VOLUME!_%' ESCAPE '!' OR type LIKE 'INCREASE!_DAY!_%' ESCAPE '!')"),
        "payment_attempts":("payment_attempts","id","FLOOR(UNIX_TIMESTAMP(created_at))","1"),
        "service_operations":("service_operations","id","FLOOR(UNIX_TIMESTAMP(created_at))","command_kind IN ('checkout','automatic_renewal','automatic_renewal_refusal')"),
        "promotion_redemptions":("discount_redemptions","id","FLOOR(UNIX_TIMESTAMP(held_at))","1")
    }
    for dataset,(table,key,stamp,predicate) in oracle.items():
        rows_query=q(dataset,"rows",fields=["event_id","stage","customer_id"],limit=5,page_bytes=350)
        first=get(rows_query);seen=list(first["page"]["rows"]);offset=first["page"]["next_offset"]
        while offset is not None:
            page=get(dict(rows_query,offset=offset,expected_result_sha256=first["result_sha256"]))
            seen.extend(page["page"]["rows"]);offset=page["page"]["next_offset"]
        expected_ids=[int(v) for v in sql(f"SELECT {key} FROM {table} WHERE ({predicate}) AND {stamp}>={rows_query['start']} AND {stamp}<{rows_query['end_exclusive']} ORDER BY {key}",db).splitlines()]
        assert [r["event_id"] for r in seen]==expected_ids,(dataset,seen,expected_ids)
        assert first["page"]["total"]==len(expected_ids)
        aggregate=get(q(dataset,group_by=["stage"],metrics=["records"],limit=100))
        assert {r["dimensions"]["stage"]:r["metrics"]["records"] for r in aggregate["page"]["rows"]}==dict(Counter(r["stage"] for r in seen))
        assert aggregate["coverage"]["historical_event_population_complete"] is None
        assert aggregate["coverage"]["retained_records_in_window"]==len(expected_ids)
        # The shared P8 empty source is deliberately populated by the scale
        # fixture before this suite. Check actual independent source count.
        expected_other=int(sql(f"SELECT COUNT(*) FROM {table} WHERE ({predicate}) AND {stamp}>={rows_query['start']} AND {stamp}<{rows_query['end_exclusive']}",empty))
        other_result=get(q(dataset),key="empty")
        assert other_result["page"]["rows"][0]["metrics"]=={"records":expected_other}
        absent=get(q(dataset,filters={"customer_id":[seq_uid+50000]}),key="empty")
        assert absent["page"]["rows"][0]["metrics"]=={"records":0}
    attempts=get(q("payment_attempts","rows",filters={"pay_row_id":[attempt_pay]},fields=["stage","pending_payment","wallet_credit_reference","linked_operation","invoice_stage","linked_service_stage","funding_result"]))
    assert attempts["page"]["rows"]==[dict(stage="review",pending_payment=1,wallet_credit_reference=0,linked_operation=0,invoice_stage="pending",linked_service_stage=None,funding_result=None)]
    invoice=get(q("checkout_intents","rows",filters={"event_id":[attempt_pay]},fields=["stage","linked_payment_stage","linked_service_stage","operation_uid_matches"]))
    assert invoice["page"]["rows"]==[dict(stage="pending",linked_payment_stage="review",linked_service_stage=None,operation_uid_matches=None)]
    service=get(q("service_operations","rows",filters={"event_id":[704]},fields=["stage","invoice_stage","resolution_kind"]))
    assert service["page"]["rows"][0]["stage"]=="awaiting_funds"
    # Shared proof fields and version metadata, including a real pin,
    # explicit NULL for contradictory ledger evidence, and creation-window
    # continuation semantics. Customer 360 and Analytics use the same owner.
    support="supported" if native_lifecycle else "unsupported"
    fields=["event_id","native_evidence_support","native_current_completed","native_current_partial_retained",
        "native_event_completed","native_event_completed_at","native_retained_toman","native_refunded_toman"]
    proof_query=q("service_operations","rows",filters={"event_id":[701,702,703]},fields=fields,limit=1)
    first=get(proof_query);assert first["native_evidence_support"]==support,first
    rows=list(first["page"]["rows"]);offset=first["page"]["next_offset"]
    while offset is not None:
        page=get(dict(proof_query,offset=offset,expected_result_sha256=first["result_sha256"]))
        rows.extend(page["page"]["rows"]);offset=page["page"]["next_offset"]
    observed={r["event_id"]:r for r in rows}
    customer={r["operation_id"]:r for r in detail(876500007,"operations")["page"]["rows"]}
    assert set(observed)=={701,702,703},observed
    for op,row in observed.items():
        assert all(row[k]==customer[op][k] for k in fields[1:]),(row,customer[op])
    aggregate=get(q("service_operations",group_by=["native_current_completed"],filters={"event_id":[701,702,703]}))
    counts={r["dimensions"]["native_current_completed"]:r["metrics"]["records"] for r in aggregate["page"]["rows"]}
    assert counts==dict(Counter(r["native_current_completed"] for r in rows)),counts
    unknown=get(q("service_operations",filters={"event_id":[701,702,703],"native_current_completed":[None]}))
    assert unknown["page"]["rows"][0]["metrics"]["records"]==counts.get(None,0),unknown
    empty_result=get(q("service_operations","rows",fields=["native_evidence_support"],filters={"customer_id":[seq_uid+50000]}),key="empty")
    assert empty_result["native_evidence_support"]==support and empty_result["page"]["total"]==0,empty_result
    payment_fields=["pay_row_id","native_evidence_support","native_payment_method","native_payment_network","native_payment_network_known",
        "native_event_verified","native_event_verified_at","native_event_credited","native_event_credited_at","native_event_expired","native_event_expired_at"]
    unproved=get(q("payment_attempts","rows",filters={"pay_row_id":[attempt_pay]},fields=payment_fields))
    assert unproved["native_evidence_support"]==support and unproved["page"]["rows"][0]["native_event_credited"] is None,unproved
    for pid,(provider,known) in proof_cases.items():
        row=get(q("payment_attempts","rows",filters={"pay_row_id":[pid]},fields=payment_fields))["page"]["rows"][0]
        expected_proof=dict(pay_row_id=pid,native_evidence_support="supported",native_payment_method=provider,native_payment_network=None,
            native_payment_network_known=known,native_event_verified=1,native_event_verified_at=now-2*DAY,
            native_event_credited=1,native_event_credited_at=now-DAY,native_event_expired=1,native_event_expired_at=now-3*DAY)
        assert row==expected_proof,(row,expected_proof)
        peer=next(r for r in detail(seq_uid,"payments",limit=100)["page"]["rows"] if r["pay_row_id"]==pid)
        assert all(row[k]==peer[k] for k in payment_fields),(row,peer)
    assert dumps()==snapshot
    print("PASS N2 shared payment/service proof: original receipt pin and ledger, late credit, known/unknown network, original clocks, NULL filters, grouping, exact pages, version support, customer parity and no writes",flush=True)
    promotion=get(q("promotion_redemptions","rows",filters={"rule_id":[99001]},fields=["source_kind","stage","operation_id","consumed_at"]))
    assert promotion["page"]["rows"]==[dict(source_kind="service",stage="consumed",operation_id=704,consumed_at=now-4*DAY)]
    ids=list(payment_cases)
    matrix_query=q("checkout_intents","rows",filters={"event_id":ids},
        fields=["event_id","stage","linked_payment_stage","linked_service_stage","payment_observation","pending_payment","open_draft","historical_paid_marker"],limit=3,page_bytes=500)
    first=get(matrix_query);rows=list(first["page"]["rows"]);offset=first["page"]["next_offset"]
    while offset is not None:
        page=get(dict(matrix_query,offset=offset,expected_result_sha256=first["result_sha256"]))
        rows.extend(page["page"]["rows"]);offset=page["page"]["next_offset"]
    assert len(rows)==len(payment_cases)
    for row in rows:
        pid=row["event_id"];c=payment_cases[pid]
        assert row==dict(event_id=pid,stage=c["stage"],linked_payment_stage=c["attempt_stage"],
            linked_service_stage=c["service_stage"],payment_observation=c["observation"],
            pending_payment=int(c["unresolved"]),open_draft=0,historical_paid_marker=c["historical_paid"]),(row,c)
        customer=detail(c["uid"],section="payments",limit=10)
        profile=customer["customer"]
        assert profile["unresolved_markers"]==int(c["unresolved"])+int(c["service_stage"]=="funded"),(c,profile)
        evidence=next(r for r in customer["page"]["rows"] if r["pay_row_id"]==pid)
        assert evidence["invoice_state"]==c["stage"] and evidence["attempt_stage"]==c["attempt_stage"] and evidence["payment_observation"]==c["observation"],evidence
    # Financial observation must never override Native's purchase predicate.
    for pid,(uid,op,stage,funding,sales) in settled_cases.items():
        row=get(q("payment_attempts","rows",filters={"pay_row_id":[pid]},
            fields=["payment_observation","pending_payment","wallet_credit_reference","funding_result","linked_service_stage"]))["page"]["rows"][0]
        assert row==dict(payment_observation="recorded_payment",pending_payment=0,
            wallet_credit_reference=int(op is not None),funding_result=funding,linked_service_stage=stage),row
        purchase=get(q(filters={"customer_id":[uid]}))["page"]["rows"][0]["metrics"]
        assert purchase==dict(positive_events=sales,net_toman=100*sales),(stage,purchase)
        profile=detail(uid)["customer"]
        assert profile["positive_events"]==sales and profile["retained_positive_service_net_toman"]==100*sales,profile
        if op is not None:
            service=get(q("service_operations","rows",filters={"event_id":[op]},
                fields=["stage","nonterminal_service","invoice_stage"]))["page"]["rows"][0]
            assert service==dict(stage=stage,nonterminal_service=int(stage=="funded"),invoice_stage="paid"),service
    print("PASS R2-01 linked paid/done completed, recovered/cancelled, funded/nonterminal and legacy paid: no stale open draft; independent sale truth",flush=True)
    attempted=get(q("payment_attempts",group_by=["invoice_stage","payment_observation","pending_payment"],filters={"pay_row_id":ids},limit=100))
    observed={tuple(r["dimensions"].values()):r["metrics"]["records"] for r in attempted["page"]["rows"]}
    expected_counts=Counter((c["stage"],c["observation"],int(c["unresolved"])) for c in payment_cases.values())
    assert observed==dict(expected_counts),(observed,expected_counts)
    for state in ("have_sent","send","pending_payment","mismatched_plan","other"):
        filtered=get(q("checkout_intents",filters={"event_id":ids,"stage":[state]}))
        assert filtered["page"]["rows"][0]["metrics"]["records"]==sum(c["stage"]==state for c in payment_cases.values())
    refusal=get(q("service_operations","rows",filters={"source_kind":["automatic_renewal_refusal"],"customer_id":[refusal_uid]},
        fields=["event_id","route","source_kind","stage","refusal_observation","debit_reference","refund_reference","nonterminal_service"]))
    assert refusal["page"]["rows"]==[dict(event_id=990011,route="auto",source_kind="automatic_renewal_refusal",stage="cancelled",
        refusal_observation="retained_insufficient_funds_refusal",debit_reference=0,refund_reference=0,nonterminal_service=0)],refusal
    friction=get(q("service_operations",group_by=["route","refusal_observation"],filters={"customer_id":[refusal_uid]}))
    assert friction["page"]["rows"]==[dict(dimensions=dict(route="auto",refusal_observation="retained_insufficient_funds_refusal"),metrics=dict(records=1))]
    assert get(q(filters={"customer_id":[refusal_uid]}))["page"]["rows"][0]["metrics"]==dict(positive_events=0,net_toman=0)
    assert detail(refusal_uid)["customer"]["positive_events"]==0
    print("PASS retained operational semantic datasets: source row identity, stage counts, pages, known references, empty source",flush=True)
    print("PASS reviewer remediation: Native receipt scope parity, current/closed/unknown payment states, customer profile and drill-down, refusal observation without sale",flush=True)
    metrics=["positive_events","net_toman","distinct_known_accounts","retained_units","purchased_volume_bytes"]
    total=get(q(metrics=metrics))
    p10_portfolio=invoke("purchased_volume","main",dict(days=[180],end_exclusive=now+1),config=writer)
    old=p10_portfolio["periods"][0]["current"]
    assert total["coverage"]["future_uncertainty"]==p10_portfolio["coverage"]["future_uncertainty"]>0
    assert total["coverage"]["financial_date_coverage_complete"]==old["retained_financial_date_coverage_complete"]
    def parity(row,group):
        m=row["metrics"]
        assert m["positive_events"]==group["positive_events"],row
        assert m["net_toman"]==group["retained_positive_service_net_toman"],row
        assert m["distinct_known_accounts"]==dict(observed=group["distinct_known_accounts"],exact=group["exact_retained_account_count"])
        assert m["retained_units"]==dict(known=group["known_retained_units"],unknown_quantity_events=group["unknown_retained_quantity_events"])
        assert m["purchased_volume_bytes"]==group["units"]["purchased_volume_bytes"]
    parity(total["page"]["rows"][0],old["total"])
    assert total["execution"]["source_projection"]=="windowed_detail"
    assert total["execution"]["detail_facts_materialized"]==total["coverage"]["positive_events_in_window"]
    core=get(q(metrics=["positive_events","net_toman","distinct_known_accounts"]))
    assert core["execution"]==dict(source_projection="core_only",detail_facts_materialized=0)
    assert core["coverage"]==total["coverage"]
    assert core["page"]["rows"][0]["metrics"]=={k:total["page"]["rows"][0]["metrics"][k] for k in core["page"]["rows"][0]["metrics"]}
    # Selected detail fields must retain exact P10 quote/quantity evidence,
    # even when the source omits heavy data for other accounts/dates.
    fields=["customer_id","source_kind","event_id","request_at","net_toman","quote_evidence",
            "quantity_evidence","promotion_split_evidence","aggregation_quantity","units"]
    detail_query=q(mode="rows",fields=fields,filters={"customer_id":[seq_uid]},limit=100)
    detailed=get(detail_query)
    p10=invoke("purchased_volume","main",dict(customer_id=seq_uid,days=[180],end_exclusive=now+1,limit=100),config=writer)
    expected_rows=[{k:(seq_uid if k=="customer_id" else r[k]) for k in fields}
                   for r in p10["page"]["rows"] if r["request_at"] is not None and detail_query["start"]<=r["request_at"]<detail_query["end_exclusive"]]
    assert detailed["page"]["rows"]==expected_rows
    assert detailed["execution"]["detail_facts_materialized"]==len(expected_rows)
    assert detailed["coverage"]==total["coverage"]
    no_match=get(dict(detail_query,filters={"customer_id":[seq_uid+50000],"quote_evidence":["legacy_invoice"]}))
    assert no_match["page"]["rows"]==[] and no_match["execution"]["detail_facts_materialized"]==0
    assert no_match["coverage"]==total["coverage"]

    groups=get(q(group_by=["route"],metrics=metrics))
    for row in groups["page"]["rows"]:parity(row,old["routes"][row["dimensions"]["route"]])
    assert sum(r["metrics"]["net_toman"] for r in groups["page"]["rows"])==total["page"]["rows"][0]["metrics"]["net_toman"]
    assert not total["coverage"]["financial_date_coverage_complete"]
    assert total["coverage"]["undated_positive_events"]>0 and total["coverage"]["future_positive_events"]>0
    # Compare calendar grouping with an independent projection of P8 detail.
    calendar=q(group_by=["iso_weekday","hour"],timezone="Asia/Tehran",filters={"customer_id":[seq_uid]})
    history=detail(seq_uid,limit=100)["page"]["rows"]
    reference=defaultdict(lambda:[0,0])
    for r in history:
        ts=r["request_at"]
        if ts is None or not calendar["start"]<=ts<calendar["end_exclusive"]:continue
        d=datetime.fromtimestamp(ts,ZoneInfo("Asia/Tehran"))
        m=reference[(d.isoweekday(),d.hour)];m[0]+=1;m[1]+=r["net_toman"]
    c=get(calendar)
    assert {tuple(r["dimensions"].values()):[r["metrics"]["positive_events"],r["metrics"]["net_toman"]]
            for r in c["page"]["rows"]}==dict(reference)
    if c["page"]["total"]>1:
        page=get(dict(calendar,limit=1,offset=1))
        assert page["page"]["rows"]==c["page"]["rows"][1:2] and page["result_sha256"]==c["result_sha256"]
    # One consistent source scan, independent comparable coverage and
    # exact union of plan drivers; validate against existing single-window
    # queries and P8 current profile classification, not guessed cohorts.
    compare=q(group_by=["plan_id"],filters={"customer_id":[seq_uid]},
              metrics=["positive_events","net_toman","distinct_known_accounts","retained_units","purchased_volume_bytes"])
    compare["start"]=now+1-90*DAY
    compare["compare_to"]=dict(start=now+1-180*DAY,end_exclusive=compare["start"],rank_by="net_toman")
    cur_q={k:v for k,v in compare.items() if k!="compare_to"}
    prev_q=dict(cur_q,start=compare["compare_to"]["start"],end_exclusive=compare["compare_to"]["end_exclusive"])
    cur=get(cur_q);prev=get(prev_q);drivers=get(compare)
    assert drivers["coverage"]==cur["coverage"] and drivers["comparison"]["previous_coverage"]==prev["coverage"]
    a={r["dimensions"]["plan_id"]:r["metrics"] for r in cur["page"]["rows"]}
    b={r["dimensions"]["plan_id"]:r["metrics"] for r in prev["page"]["rows"]}
    seen=[]
    for r in drivers["page"]["rows"]:
        key=r["dimensions"]["plan_id"];seen.append(key)
        for metric in ("positive_events","net_toman"):
            assert r["metrics"][metric]==a.get(key,{}).get(metric,0)
            assert r["previous_metrics"][metric]==b.get(key,{}).get(metric,0)
            assert r["change"][metric]["absolute"]==r["metrics"][metric]-r["previous_metrics"][metric]
        for metric,component in (("distinct_known_accounts","observed"),("retained_units","known"),("purchased_volume_bytes","finite_total")):
            change=r["change"][metric][component]
            assert int(change["absolute"])==int(r["metrics"][metric][component])-int(r["previous_metrics"][metric][component])
            if metric=="distinct_known_accounts": assert "contribution_to_total_change" not in change
        if key in a: assert r["metrics"]==a[key]
        if key in b: assert r["previous_metrics"]==b[key]
    assert set(seen)==set(a)|set(b)
    assert drivers["comparison"]["additive_totals"]["net_toman"]["absolute"]==sum(r["change"]["net_toman"]["absolute"] for r in drivers["page"]["rows"])
    assert drivers["execution"]["detail_facts_materialized"]<=cur["execution"]["detail_facts_materialized"]+prev["execution"]["detail_facts_materialized"]
    first_driver=get(dict(compare,limit=1))
    assert first_driver["result_sha256"]==drivers["result_sha256"]
    assert get(dict(compare,limit=1,offset=1,expected_result_sha256=drivers["result_sha256"]))["page"]["rows"]==drivers["page"]["rows"][1:2]
    # Reverse the same equal elapsed windows for these existing fixtures:
    # total purchases decline while plan 8 retains an unchanged count.
    # This previously failed the actual child/parent page SHA-256 check.
    declining=dict(compare, start=prev_q["start"], end_exclusive=prev_q["end_exclusive"],
        compare_to=dict(start=cur_q["start"],end_exclusive=cur_q["end_exclusive"],rank_by="net_toman"),
        filters={"customer_id":[seq_uid,tie_uid]},metrics=["positive_events","net_toman"])
    decline=get(declining)
    assert decline["comparison"]["additive_totals"]["positive_events"]["absolute"]<0,decline
    unchanged=next(row for row in decline["page"]["rows"] if row["dimensions"]["plan_id"]==8)
    assert unchanged["change"]["positive_events"]["absolute"]==0,unchanged
    assert unchanged["change"]["positive_events"]["contribution_to_total_change"]==0,unchanged
    recovered=[];offset=0
    while offset is not None:
        p=get(dict(declining,offset=offset,limit=1,expected_result_sha256=decline["result_sha256"]))["page"]
        recovered.extend(p["rows"]);offset=p["next_offset"]
    assert recovered==decline["page"]["rows"]
    print("PASS declining total with unchanged group: canonical zero, verified CLI page identity and continuation",flush=True)
    grouped=get(q(group_by=["current_cohort","current_subscription_behavior"],filters={"customer_id":[seq_uid]}))
    assert grouped["page"]["total"]==1,grouped
    assert all(v is not None for v in grouped["page"]["rows"][0]["dimensions"].values())
    print("PASS comparable driver windows, exact rank/change/coverage, one projected source scan, current profile dimensions and page identity",flush=True)

    # Filter later events only; their valid predecessor may precede the
    # requested interval or be a different plan/route.
    seq=q("purchase_sequences","rows",sequence_basis="subscription",
          fields=["customer_id","previous_plan_id","plan_id","previous_server_id","server_id","gap_seconds","net_toman","previous_net_toman","previous_account_attribution"],
          filters={"customer_id":[seq_uid]})
    seq["start"]=now-120*DAY
    result=get(seq)
    expected_pairs=[(a[1],b[1],a[2],b[2],b[0]-a[0],b[3],a[3]) for a,b in zip(expected,expected[1:])]
    got=[(r["previous_plan_id"],r["plan_id"],r["previous_server_id"],r["server_id"],r["gap_seconds"],r["net_toman"],r["previous_net_toman"])
         for r in reversed(result["page"]["rows"])]
    assert got==expected_pairs,(got,expected_pairs)
    assert all(r["previous_account_attribution"]=="compatible_legacy_uid" for r in result["page"]["rows"])
    assert result["execution"]["detail_facts_materialized"]==0
    enriched=get(dict(seq,fields=seq["fields"]+["units","quote_evidence"]))
    assert [dict((k,r[k]) for k in seq["fields"]) for r in enriched["page"]["rows"]]==result["page"]["rows"]
    assert enriched["coverage"]==result["coverage"]
    assert all(r["quote_evidence"]=="legacy_invoice" for r in enriched["page"]["rows"])

    stat=q("purchase_sequences",sequence_basis="subscription",filters={"customer_id":[seq_uid]},
           metrics=["positive_events","mean_gap_seconds","gap_net_pearson"])
    stat["start"]=seq["start"];m=get(stat)["page"]["rows"][0]["metrics"]
    assert m["positive_events"]==3 and math.isclose(m["mean_gap_seconds"],statistics.mean(p[4] for p in expected_pairs))
    assert math.isclose(m["gap_net_pearson"],statistics.correlation([p[4] for p in expected_pairs],[p[5] for p in expected_pairs]))
    transitions=q("purchase_sequences",sequence_basis="subscription",group_by=["previous_plan_id","plan_id"],
                  filters={"customer_id":[seq_uid]})
    transitions["start"]=seq["start"]
    assert {tuple(r["dimensions"].values()):r["metrics"]["positive_events"] for r in get(transitions)["page"]["rows"]}=={
        (a[1],b[1]):1 for a,b in zip(expected,expected[1:])}
    tied=get(dict(seq,filters={"customer_id":[tie_uid]}))
    assert tied["matched_observations"]==0 and tied["coverage"]["sequence_ambiguous_timestamp_events"]>=3
    series=q(group_by=["customer_id","month"],timezone="UTC",filters={"customer_id":[seq_uid],
                "account_attribution":["compatible_legacy_uid"],"route":["buy","renew","auto"]})
    buckets=defaultdict(int)
    for ts,_,_,amount in expected:buckets[datetime.fromtimestamp(ts,ZoneInfo("UTC")).strftime("%Y-%m")]+=amount
    assert {r["dimensions"]["month"]:r["metrics"]["net_toman"] for r in get(series)["page"]["rows"]}==dict(buckets)
    peer_result=get(q(),key="peer")
    assert peer_result["page"]["rows"][0]["metrics"]["positive_events"]==0
    all_=get(q(),key=None,raw=True)
    assert set(all_["instances"])=={"main","peer","empty"} and len({v["source"]["source_id"] for v in all_["instances"].values()})==3
    assert not get(dict(calendar,end_exclusive=now+100000),ok=False,raw=True)["ok"]
    assert not get(dict(calendar,sql="synthetic rejected field"),ok=False,raw=True)["ok"]
    if app is not None:
        configure_principal(active,"semantic-read-only-fixture","semantic-observer",("read",),{"main":{}})
        (app/"config"/"config.json").write_text(json.dumps(active))
        with fpm(work,env,app,[str(native)]) as request:
            for query,expected_result in ((calendar,c),(seq,result),(stat,get(stat))):
                h=request("analytics","main",extra_query={"query":json.dumps(query)})
                assert h["ok"]
                v=h["instances"]["main"]["analytics"]
                for key in ("coverage","page","result_sha256"):assert v[key]==expected_result[key],(key,v,expected_result)
            observed=request("analytics",auth="semantic-read-only-fixture",extra_query={"query":json.dumps(calendar)})
            assert observed["ok"] and set(observed["instances"])=={"main"}
            assert request("analytics","peer",auth="semantic-read-only-fixture",extra_query={"query":json.dumps(calendar)},status=403)["error"]["code"]=="instance_not_authorized"
            assert request("analytics","main",auth=None,status=401)["ok"] is False
            # POST is only a second wire representation of the same read.
            body=request("analytics","main",method="POST",auth="semantic-read-only-fixture",body=calendar)
            assert body["ok"] and body["instances"]["main"]["analytics"]["page"]==c["page"]
            assert body["instances"]["main"]["analytics"]["result_sha256"]==c["result_sha256"]
            assert request("analytics","peer",method="POST",auth="semantic-read-only-fixture",body=calendar,status=403)["error"]["code"]=="instance_not_authorized"
            assert request("analytics","main",method="POST",body=calendar,auth=None,status=401)["ok"] is False
            assert request("analytics","main",method="POST",status=400)["ok"] is False
            assert request("analytics","main",method="POST",body=calendar,extra_query={"query":json.dumps(calendar)},status=400)["error"]["code"]=="analytics_ambiguous_query"
            # Large explicit filters need not be encoded in a URL or echoed
            # in every response. All filter values still participate.
            big=dict(calendar,filters={"customer_id":[seq_uid,*range(800000000,800004000)]},query_echo="compact")
            assert len(json.dumps(big).encode())>32768
            compact=request("analytics","main",method="POST",auth="semantic-read-only-fixture",body=big)
            assert compact["ok"] and compact["filter_counts"]=={"customer_id":4001}
            assert "filters" not in compact["query"]
            assert compact["instances"]["main"]["analytics"]["page"]["rows"]==c["page"]["rows"]
            full_echo=get(dict(big,query_echo="full"),raw=True)
            assert full_echo["query_sha256"]==compact["query_sha256"]
            assert full_echo["instances"]["main"]["analytics"]["result_sha256"]==compact["instances"]["main"]["analytics"]["result_sha256"]
            assert len(json.dumps(compact))<len(json.dumps(full_echo))
            cli=subprocess.run(["php",str(Path(__file__).resolve().parents[1]/"scripts/growth.php"),
                str(app/"config"/"config.json"),"analytics","main","--query=-"],
                input=json.dumps(big),text=True,env=dict(env,GROWTH_API_TOKEN="semantic-read-only-fixture"),
                capture_output=True,check=True,timeout=150)
            stdin_result=json.loads(cli.stdout)
            assert stdin_result["query_sha256"]==compact["query_sha256"]
            assert stdin_result["instances"]["main"]["analytics"]["page"]==compact["instances"]["main"]["analytics"]["page"]
            # Byte-budgeted continuation must return every group exactly
            # once, including rows too large for a tiny requested budget.
            seen=[];offset=0
            while offset is not None:
                h=request("analytics","main",method="POST",auth="semantic-read-only-fixture",
                    body=dict(calendar,offset=offset,page_bytes=150,expected_result_sha256=c["result_sha256"]))
                assert h["ok"],h
                p=h["instances"]["main"]["analytics"]["page"]
                assert p["returned"]==len(p["rows"]) and p["offset"]==len(seen)
                seen.extend(p["rows"]);offset=p["next_offset"]
            assert seen==c["page"]["rows"]
            drift=request("analytics","main",method="POST",auth="semantic-read-only-fixture",
                body=dict(calendar,expected_result_sha256="0"*64))
            assert not drift["ok"] and drift["instances"]["main"]["analytics"]["page"] is None
            assert drift["instances"]["main"]["error"]["code"]=="analytics_result_changed"
            print("PASS byte-budgeted continuity, compact large-body query, read-only POST and drift diagnostics",flush=True)
            assert request("analytics","main",extra_query={"query":json.dumps(dict(calendar,sql="rejected"))},status=400)["ok"] is False
            assert request("analytics","main",status=400)["ok"] is False
            caps=request("capabilities",extra_query={"query":json.dumps({"command":"analytics"})})
            assert set(caps["commands"]["analytics"]["datasets"])=={"purchase_events","purchase_sequences",*oracle}
            assert request("openapi")["x-ach-crm-commands"]["analytics"]==caps["commands"]["analytics"]
            payment_query=q("payment_attempts",group_by=["stage","route"],metrics=["records"])
            operational=request("analytics","main",method="POST",auth="semantic-read-only-fixture",body=payment_query)
            assert operational["ok"],operational
            assert operational["instances"]["main"]["analytics"]["page"]==get(payment_query)["page"]
            stages=caps["commands"]["analytics"]["datasets"]["checkout_intents"]["dimensions"]["stage"]["enum"]
            assert {"have_sent","send","pending_payment","mismatched_plan","other"}<=set(stages)
            assert "purchased_volume_bytes.finite_total" in caps["commands"]["analytics"]["result_contract"]["comparison_components"]
            compare_http=request("analytics","main",method="POST",auth="semantic-read-only-fixture",body=compare)
            assert compare_http["ok"] and compare_http["instances"]["main"]["analytics"]["page"]==drivers["page"]
            declining_http=request("analytics","main",method="POST",auth="semantic-read-only-fixture",body=declining)
            assert declining_http["ok"],declining_http
            observed=declining_http["instances"]["main"]["analytics"]
            assert observed["page"]==decline["page"] and observed["result_sha256"]==decline["result_sha256"]
            continuation=request("analytics","main",method="POST",auth="semantic-read-only-fixture",
                body=dict(declining,limit=1,offset=1,expected_result_sha256=decline["result_sha256"]))
            assert continuation["ok"] and continuation["instances"]["main"]["analytics"]["page"]["rows"]==decline["page"]["rows"][1:2]
            print("PASS declining total comparison: authenticated FPM POST, CLI parity and continuation",flush=True)


            intents=[
                {k:v for k,v in calendar.items() if k not in ("dataset","mode")} | {"metrics":["positive_events","net_toman"]},
                {k:v for k,v in transitions.items() if k not in ("dataset","mode","sequence_basis")} | {"metrics":["positive_events","net_toman"],"sequence_basis":"subscription"},
                {k:v for k,v in stat.items() if k not in ("dataset","mode","sequence_basis")} | {"group_by":[],"sequence_basis":"subscription"},
                {k:v for k,v in series.items() if k not in ("dataset","mode")} | {"metrics":["positive_events","net_toman"]}
            ]
            # The plan-transition dimensions and gap metrics uniquely select
            # the sequence dataset; ordinary calendar and periods use events.
            cold=cold_start_consumer(request,"semantic-read-only-fixture",intents)
            assert cold[0][0]==c["page"]["rows"] and cold[0][1]==c["coverage"]
            assert cold[1][0]==get(transitions)["page"]["rows"]
            assert cold[2][0]==get(stat)["page"]["rows"]
            assert cold[3][0]==get(series)["page"]["rows"]
            for bad in ({"command":"analytics","dataset":"purchase_events","mode":"rows","metrics":["net_toman"]},
                        {"command":"analytics","dataset":"unknown"}):
                assert request("capabilities",extra_query={"query":json.dumps(bad)},status=400)["ok"] is False

        with fpm(work,env,app,[str(native)],disabled="proc_open") as request:
            assert request("analytics","main",extra_query={"query":json.dumps(calendar)},status=503)["error"]["code"]=="native_generator_process_unavailable"
    assert dumps()==snapshot
    print("PASS semantic analytics: real purchase/unit parity, calendar and filters, observed plan sequences and gap statistics, customer periods, CLI/FPM scope and read-only evidence",flush=True)
    # Existing fixture deliberately removes a source grant for one instance.
    sql(f"REVOKE SELECT ON {db}.wallet_entries FROM '{db}_reader'@'localhost'")
    try:
        r=get(q(),key=None,config=custom,ok=False,raw=True)
        assert not r["ok"] and r["instances"]["main"]["error"]["code"]=="database_error"
        assert r["instances"]["peer"]["analytics"]["page"]["rows"][0]["metrics"]["positive_events"]==0
    finally:sql(f"GRANT SELECT ON {db}.wallet_entries TO '{db}_reader'@'localhost'")
    if scale:
        # Reuse the existing 40k accounts and 20k sales. Add a second
        # retained purchase for each paying account after their prior checks.
        sql(f"INSERT INTO pays(hash_id,user_id,type,plan_id,server_id,price,request_date,state,volume,day) SELECT CONCAT('semantic-scale-',seq),900000000+seq,'BUY_SUB',8,2,200,{now}-30*86400,'approved',2,31 FROM seq_1_to_20000",empty)
        before=dumps()
        for name,query,count in (
            ("calendar",q(group_by=["iso_weekday","hour"],metrics=metrics),40000),
            ("customer-month",q(group_by=["customer_id","month"],limit=25),40000),
            ("sequence",q("purchase_sequences",sequence_basis="subscription",group_by=["previous_plan_id","plan_id"],metrics=["positive_events","net_toman","mean_gap_seconds"]),20000),
            ("event-page",q(mode="rows",fields=["customer_id","request_at","net_toman"],limit=25,offset=39975),40000)):
            t=time.monotonic();r=get(query,key="empty")
            elapsed=time.monotonic()-t
            assert r["matched_observations"]==count,(name,r)
            if name!="calendar":assert r["execution"]["detail_facts_materialized"]==0
            else:assert r["execution"]["detail_facts_materialized"]==40000
            if name=="sequence":
                assert r["page"]["rows"]==[dict(dimensions=dict(previous_plan_id=7,plan_id=8),metrics=dict(positive_events=20000,net_toman=4000000,mean_gap_seconds=70*DAY))]
            print(f"PASS semantic scale {name}: {r['coverage']['positive_events_scanned']} facts / {r['page']['total']} results, {elapsed:.3f}s, child peak {r['peak_child_memory_bytes']} bytes, returned {len(json.dumps(r))} bytes, details {r['execution']['detail_facts_materialized']}",flush=True)
        # Reconcile a high-cardinality result end to end. The large local
        # oracle is not a recommended HTTP/model payload; the transport
        # consumer gets a sequence of caller-budgeted contiguous pages.
        large=q(group_by=["customer_id","month"],limit=50000)
        t=time.monotonic();oracle=get(large,key="empty");baseline=time.monotonic()-t
        expected=oracle["page"]["rows"];digest=oracle["result_sha256"]
        assert len(expected)==40000
        seen=[];offset=0;pages=0;max_rows_bytes=0;t=time.monotonic()
        while offset is not None:
            result=get(dict(large,offset=offset,page_bytes=524288,expected_result_sha256=digest,
                            query_echo="compact"),key="empty")
            page=result["page"];pages+=1
            assert page["offset"]==len(seen) and page["returned"]==len(page["rows"])
            assert page["total"]==len(expected) and result["result_sha256"]==digest
            assert page["rows_json_bytes"]<=524288 and not page["row_exceeds_byte_budget"]
            max_rows_bytes=max(max_rows_bytes,page["rows_json_bytes"])
            seen.extend(page["rows"]);offset=page["next_offset"]
        assert pages>1 and seen==expected
        print(f"PASS full large-result reconstruction: {len(seen)} rows, {pages} pages, largest rows array {max_rows_bytes} bytes; local oracle {baseline:.3f}s / {oracle['page']['rows_json_bytes']} row bytes, paged {time.monotonic()-t:.3f}s",flush=True)
        assert dumps()==before
