"""P11 correctness oracles inside the existing isolated P8/P10 fixture."""
from qualify_growth_purchased import DAY, GIB


def qualify_decision_remediation(decision, row, get, query, detail, user, pay, operation, sql, db, now, terms):
    def q(uid, **kw):
        return dict(customer_id=uid, days=30, end_exclusive=now+1) | kw

    def history(uid, **kw):
        return row(decision(q(uid, **kw)))

    # Recreated account: the previous row is genuinely removed, while its
    # immutable native purchases and ledger evidence survive under the UID.
    uid=876500020
    old=user(uid,400)
    operation(uid,old,80101,300,8000,volume=10)
    operation(uid,old,80102,250,9000,volume=10)
    sql(f"DELETE FROM users WHERE id={old}",db)
    cid=user(uid,200)
    assert cid!=old
    # Also cover an operation dated within the current window that still
    # belongs to the previous row, and an older legacy UID-only invoice.
    operation(uid,old,80103,10,7000,volume=20)
    pay(uid,250,6000,volume=7,days=31)
    before=history(uid)
    assert before["customer_id"]==uid and before["customer"]["customer_id"]==uid
    assert before["customer"]["retained_positive_service_net_toman"]==30000,before
    assert before["observed_customer_value_toman"]==0 and before["observed_history"]["subscription_events"]==0,before
    assert before["retained_history_review"] and before["signals"]==["evidence_review"],before
    assert before["retained_owner_evidence"]["different_native_owner"]["retained_net_toman"]==24000
    assert before["unallocated_retained_evidence"]["legacy_before_registration"]["retained_net_toman"]==6000
    assert before["periods"]["current"]["retained_positive_service_net_toman"]==0
    assert before["periods"]["current"]["excluded"]["different_native_owner"]==1
    assert before["periods"]["current"]["financial_coverage_complete"]
    assert decision(q(uid,signals=["winback_review","loyalty_review"],priority=["loyalty_review","winback_review"]))["decision"]["matched"]==0
    pop=decision(q(uid))["decision"]["population"]
    assert pop["known_paid_history_accounts"]==0 and pop["paid_without_valid_local_order_accounts"]==0,pop
    # Do not inherit a false first-buy certainty either. Real clean first-buy
    # and recent abandoned purchase evidence remain independently visible.
    fresh_uid=876500021;fresh=user(fresh_uid,10)
    clean=history(fresh_uid)
    assert "first_buy_review" in clean["signals"] and not clean["retained_history_review"],clean
    pay(fresh_uid,1,80,state="expired")
    friction=history(fresh_uid)
    assert "abandoned_first_buy_review" in friction["signals"] and "first_buy_review" in friction["signals"],friction
    pay(fresh_uid,1,90,state="paid")
    completed=history(fresh_uid)
    assert completed["observed_customer_value_toman"]==90 and not completed["retained_history_review"],completed
    assert "winback_review" in completed["signals"] and "payment_service_review" not in completed["signals"],completed
    assert not {"first_buy_review","abandoned_first_buy_review"} & set(completed["signals"])
    # New owner has exactly one older purchase. Old owner value cannot
    # win the last-history tie-break against a different genuine account.
    operation(uid,cid,80104,100,100,volume=10)
    rival_uid=876500022;rival=user(rival_uid,400)
    operation(rival_uid,rival,80105,100,200,volume=10)
    actual=history(uid)
    assert actual["observed_customer_value_toman"]==100,actual
    assert actual["observed_history"]["by_owner"]["current"]==dict(positive_events=1,retained_net_toman=100,subscription_events=1)
    assert "winback_review" in actual["signals"] and "loyalty_review" not in actual["signals"],actual
    assert actual["observed_history"]["last_subscription"]["net_toman"]==100
    pop=decision(q(uid))["decision"]["population"]
    assert pop["known_paid_history_accounts"]==1 and pop["known_native_paid_history_accounts"]==1 and pop["paid_without_valid_local_order_accounts"]==1
    filters=dict(min_spend_toman=100,max_spend_toman=200,min_subscription_count=1,max_subscription_count=1)
    selection=dict(days=30,end_exclusive=now+1,priority=["winback_review"],signals=["winback_review"],filters=filters,limit=100)
    r=decision(selection)["decision"];ids=[x["customer_id"] for x in r["page"]["rows"]]
    assert ids.index(rival_uid)<ids.index(uid),r
    for subject in (rival_uid,uid):
        page=decision(selection|dict(limit=1,offset=ids.index(subject)))["decision"]
        assert page["matched"]==r["matched"] and [x["customer_id"] for x in page["page"]["rows"]]==[subject]
    assert decision(q(uid,filters=dict(min_spend_toman=1000)))["decision"]["matched"]==0
    # P8/P10 keep all retained UID-associated amounts and owner evidence.
    original=detail(uid,limit=100)
    assert original["customer"]["retained_positive_service_net_toman"]==30100
    assert sum(x["net_toman"] for x in original["page"]["rows"])==30100
    p10=get(query(uid,limit=100))
    assert p10["periods"][0]["current"]["total"]["retained_positive_service_net_toman"]==7000
    assert any(x["owner_status"]=="different_native_owner" for x in p10["page"]["rows"])
    assert p10["periods"][0]["current"]["retained_financial_date_coverage_complete"]
    # A registration-compatible legacy invoice is useful commercial proxy,
    # explicitly distinct from native row ownership, not silently discarded.
    pay(uid,12,70,volume=5,days=31)
    mixed=history(uid)
    assert mixed["observed_customer_value_toman"]==170 and mixed["observed_history"]["by_owner"]["legacy_uid_only"]["retained_net_toman"]==70
    assert mixed["observed_history"]["by_owner"]["current"]["retained_net_toman"]==100
    assert "loyalty_review" in mixed["signals"] and mixed["periods"]["current"]["retained_positive_service_net_toman"]==70
    assert decision(q(uid))["decision"]["population"]["legacy_proxy_paid_history_accounts"]==1

    # Two closed historical windows: prior and return events for both.
    h_uid=876500023;hid=user(h_uid,400)
    operation(h_uid,hid,80111,140,100,volume=10)
    operation(h_uid,hid,80112,110,120,volume=12)
    operation(h_uid,hid,80113,75,150,volume=15)
    end=now-60*DAY+1
    hq=q(h_uid,end_exclusive=end,terms=terms)
    def historical():
        d=decision(hq);return row(d),d["decision"]["backtest"]["retrospective_windows"]
    initial,base=historical()
    for name,amount,volume in (("previous",120,12),("current",150,15)):
        assert initial["periods"][name]["retained_positive_service_net_toman"]==amount
        assert initial["periods"][name]["exact_comparable_finite_bytes"]==volume*GIB
        assert base[name]["prior_recent"]["accounts"]==1 and base[name]["prior_recent"]["observed_next_subscription"]==1 and base[name]["prior_recent"]["observed_return_rate"]==1
    # At/after end and unrelated broad P8 payment marker cannot retroactively
    # alter a completed historical window. Later valid sale must not change
    # the historical last-subscription affordability reference either.
    later=operation(h_uid,hid,80114,60,500,valid=False)
    sql(f"UPDATE pays SET request_date={end} WHERE id={later}",db)
    pay(h_uid,15,90,state="paid")
    pay(h_uid,80,90,state="paid",kind="INCREASE_WALLET")
    operation(h_uid,hid,80115,5,3000,volume=30)
    after,back=historical()
    assert after["retained_history_review"] and "evidence_review" in after["signals"]
    assert after["periods"]==initial["periods"] and back==base,(after,back)
    assert after["offer_comparison"]==initial["offer_comparison"],after
    assert after["observed_history"]["last_subscription"]["net_toman"]==3000
    assert after["periods"]["current"]["last_subscription_before_end"]["net_toman"]==150
    # Within-window add-on uncertainty affects finance/units, not the
    # retrospective subscription endpoint. Subsequent subscription
    # uncertainty changes only the endpoint whose history includes it.
    operation(h_uid,hid,80116,105,100,kind="ADD_VOLUME",volume=10,days=0,valid=False)
    addon,ab=historical()
    assert not addon["periods"]["previous"]["financial_coverage_complete"] and addon["periods"]["previous"]["exact_comparable_finite_bytes"] is None
    assert addon["periods"]["current"]==initial["periods"]["current"] and ab==base
    operation(h_uid,hid,80117,80,100,valid=False)
    relevant,rb=historical()
    assert relevant["periods"]["current"]["uncertainty"]=={"unknown_native_sale":1},relevant
    assert not relevant["periods"]["current"]["financial_coverage_complete"] and relevant["periods"]["current"]["exact_comparable_finite_bytes"] is None
    assert rb["previous"]==base["previous"]
    assert rb["current"]["prior_subscription_history_review"]==1 and rb["current"]["prior_recent"]["accounts"]==0 and rb["current"]["prior_recent"]["observed_return_rate"] is None
    # Legacy paid contributes known net within its own historical window.
    # Undated paid is still a positive event but not a dated observation.
    pay(h_uid,77,99,state="paid")
    completed,_=historical()
    assert completed["periods"]["current"]["uncertainty"]=={"unknown_native_sale":1}
    assert completed["periods"]["current"]["retained_positive_service_net_toman"]==249
    pay(h_uid,1,99,state="paid",stamp=0)
    undated,ub=historical()
    for name in ("previous","current"):
        assert undated["periods"][name]["uncertainty"]["undated"]==1
        assert not undated["periods"][name]["financial_coverage_complete"] and ub[name]["prior_subscription_history_review"]==1
        assert ub[name]["prior_recent"]["observed_return_rate"] is None
    # Unknown-date positive retained evidence is visible even when no
    # prior subscription could be dated, not classified as definite first-buy.
    u_uid=876500024;u=user(u_uid,400)
    pay(u_uid,1,33,volume=1,days=31,stamp=0)
    un=history(u_uid)
    assert un["unallocated_retained_evidence"]["undated"]["retained_net_toman"]==33
    assert un["observed_customer_value_toman"]==0 and "first_buy_review" not in un["signals"]
    for name in ("previous","current"):
        assert un["periods"][name]["uncertainty"]["undated"]==1
        assert decision(q(u_uid))["decision"]["backtest"]["retrospective_windows"][name]["prior_subscription_history_review"]==1

    # Explicit observed-date filters can recover known dated evidence
    # without pretending that the entire chronological history is known.
    pay(u_uid,10,44,state="paid",volume=1,days=31)
    known=detail(u_uid)["customer"]
    assert known["observed_last_paid_days"]>=10 and known["last_paid_days"] is None
    assert decision(q(u_uid,filters=dict(min_observed_last_paid_days=10,max_observed_last_paid_days=11,history_review=True)))["decision"]["matched"]==1
    assert decision(q(u_uid,filters=dict(min_last_paid_days=10,max_last_paid_days=11)))["decision"]["matched"]==0

    # Native claim provenance is the service-operation binding, independent
    # of whether the inviter owner was ever resolved. Preserve award states.
    inviter_uid=876500025;old_inviter=user(inviter_uid,500)
    sql(f"DELETE FROM users WHERE id={old_inviter}",db)
    inviter=user(inviter_uid,400);assert inviter!=old_inviter
    buyer_uid=876500026;buyer=user(buyer_uid,400)
    claims=[]
    for i,(owner,state) in enumerate(((inviter,"NOT_ATTEMPTED"),(old_inviter,"NEEDS_REVIEW"),(None,"NEEDS_REVIEW"),(None,"DISABLED")),1):
        op=80120+i
        pid=operation(buyer_uid,buyer,op,5+i,100,volume=10)
        claims.append(f"({pid},{buyer_uid},{inviter_uid},{0 if state=='DISABLED' else 10},'{state}',{op},{'NULL' if owner is None else owner},{'NOW(6)' if state=='NOT_ATTEMPTED' else 'NULL'})")
    legacy=pay(buyer_uid,15,100)
    claims.append(f"({legacy},{buyer_uid},{inviter_uid},10,'CONFIRMED',NULL,NULL,NULL)")
    sql("INSERT INTO referral_awards(pay_row_id,buyer_userid,inviter_userid,amount_toman,state,service_operation_id,inviter_user_row_id,next_attempt_at) VALUES"+",".join(claims),db)
    inv=history(inviter_uid)
    assert inv["referral_reward_evidence"]=={
        "inviter_native_row_match_NOT_ATTEMPTED":1,
        "inviter_native_owner_mismatch_NEEDS_REVIEW":1,
        "inviter_native_owner_unresolved_NEEDS_REVIEW":1,
        "inviter_native_owner_unresolved_DISABLED":1,
        "inviter_legacy_uid_only_CONFIRMED":1},inv
    assert {"evidence_review","referral_reward_review"}<=set(inv["signals"])
    b=history(buyer_uid)
    assert b["referral_reward_evidence"]=={"buyer_native_row_match_NOT_ATTEMPTED":1,"buyer_native_row_match_NEEDS_REVIEW":2,
        "buyer_native_row_match_DISABLED":1,"buyer_legacy_uid_only_CONFIRMED":1},b
    assert "referral_reward_review" in b["signals"]
    assert b["acquisition_attribution"] is None and not b["launch_authorized"]
    print("PASS P11 reviewer remediation: recreated owner and legacy attribution, scoped historical uncertainty and backtest, qualified ranking/filters, first-buy/friction, native referral identity provenance",flush=True)

def qualify_decision_page_parity(decision, collect, now, subjects):
    """Scope expensive page reads before aggregation without changing the
    global ranking, coverage, exact customer profiles or selection membership."""
    q=dict(days=30,end_exclusive=now+1,priority=["evidence_review","support_review","winback_review"])
    max_int=2**63-1
    full=decision(q|dict(limit=max_int))
    ranked=full["decision"];rows=ranked["page"]["rows"];n=len(rows)
    assert n==ranked["matched"]==full["inventory"]["users"] and n>5,ranked
    assert ranked["page"]["returned"]==n and ranked["page"]["next_offset"] is None
    stable=("population","signal_counts","backtest","matched","auxiliary_evidence","rank_basis","limitations")
    def check_common(actual,expected):
        for k in stable:assert actual[k]==expected[k],k
    # Internal row identity is not the public UID, and deterministic tie
    # ordering must survive both ordinary and deep pages.
    keys=[(r["rank"],-r["periods"]["current"]["retained_positive_service_net_toman"],
           -r["periods"]["previous"]["retained_positive_service_net_toman"],
           -r["observed_customer_value_toman"],r["customer_id"] if r["customer_id"] is not None else max_int) for r in rows]
    assert keys==sorted(keys),keys
    assert len({r["customer_id"] for r in rows if r["customer_id"] is not None})==sum(r["customer_id"] is not None for r in rows)
    for offset,limit in ((0,2),(n//2,3),(n-1,2),(n,2),(max_int,2),(1,max_int)):
        page=decision(q|dict(offset=offset,limit=limit))["decision"]
        check_common(page,ranked)
        expected=rows[offset:offset+limit]
        assert page["page"]==dict(offset=offset,limit=limit,returned=len(expected),
            next_offset=offset+len(expected) if offset+len(expected)<n else None,rows=expected), (offset,limit)
    summary=decision(q|dict(view="summary"))
    check_common(summary["decision"],ranked)
    assert summary["decision"]["page"] is None
    for field in ("native","schema","source_id"):
        assert summary["source"][field]==full["source"][field],field
    by_uid={r["customer_id"]:r for r in rows if r["customer_id"] is not None}
    # Independently scoped exact reports on current native owners, recreated
    # owners, undated/unknown evidence, referrals and support/active orders.
    for uid in subjects:
        exact=decision(q|dict(customer_id=uid))["decision"]
        assert exact["page"]["rows"]==[by_uid[uid]],uid
    filtered_query=q|dict(filters={"history_review":True},signals=["evidence_review"])
    expected=[r for r in rows if r["retained_history_review"] and "evidence_review" in r["signals"]]
    assert expected
    filtered=decision(filtered_query|dict(limit=max_int))["decision"]
    assert filtered["page"]["rows"]==expected and filtered["matched"]==len(expected)
    check_common(decision(filtered_query|dict(view="summary"))["decision"],filtered)
    empty=decision(q|dict(signals=[]))["decision"]
    assert empty["matched"]==0 and empty["page"]["rows"]==[] and empty["page"]["next_offset"] is None
    # The real selection owner always collects the entire matched set using
    # summary mode, not a ranked page. Re-resolve the exact returned handle.
    for recipe,want in ((q,rows),(filtered_query,expected)):
        selected=collect(recipe)
        ids=sorted(r["customer_id"] for r in want if r["customer_id"] is not None)
        unknown=len(want)-len(ids)
        assert selected["ids"]==ids and selected["summary"]["customer_count"]==len(ids)
        assert selected["summary"]["unknown_identity_count"]==unknown
        assert selected["handle"]["selection"]==dict(kind="decision_intelligence",query=recipe)
        assert selected["summary"]["membership_sha256"]==selected["handle"]["membership_sha256"]
    print("DECISION_SCOPED_PAGE_PARITY_PASS full ranking, exact profile rows, deep/empty/large pages, summary, filters, source and selection membership",flush=True)
