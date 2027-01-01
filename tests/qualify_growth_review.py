"""P13: use the same owned growth fixture, no real cron or source writes."""
import copy
import subprocess


def qualify_review(cfg, call, sql, source_dump, work, now, mariadb, env):
    before=source_dump()
    initial=call("review_status")
    assert set(initial)==set(cfg["instances"])
    assert all(r["review_report"] is None and r["last_success_at"] is None for r in initial.values())
    plan=copy.deepcopy(cfg)
    plan["instances"]["alpha"]["review_days"]=30
    plan["instances"]["alpha"]["cadence"]={
        "refresh":{"anchor_epoch":now-600,"interval_seconds":600},
        "review":{"anchor_epoch":now-600,"interval_seconds":600},
    }
    # The first explicit run publishes only independent review state.
    refreshed=call("status","alpha")["alpha"]
    result=call("review",custom=plan)
    assert all(r["review"]=="success" and r["last_success_at"] for r in result.values()),result
    good=result["alpha"]
    report=good["review_report"]
    assert report["days"]==30 and not report["launch_authorized"]
    assert good["review_window_matches_config"] and good["configured_review_days"]==30
    assert call("review_status","alpha")["alpha"]["review_window_matches_config"] is False
    invalid_days=copy.deepcopy(plan);invalid_days["instances"]["alpha"]["review_days"]="bad"
    invalid_status=call("review_status","alpha",custom=invalid_days)["alpha"]
    assert invalid_status["review_config_error"]["code"]=="purchase_invalid_window" and invalid_status["review_report"]==report
    assert result["third"]["review_report"]["trend"]["positive_events"]=="unchanged"
    assert good["cadence"]["actual_job_verified"] is False
    assert good["cadence"]["observed_attempt_since_latest_slot"]
    assert good["cadence"]["next_planned_at"]>good["cadence"]["latest_planned_at"]
    assert call("status","alpha")["alpha"]["source_cutoff"]==refreshed["source_cutoff"]
    live=call("decision_intelligence","alpha",options=('--query={"days":30,"limit":1}',))["alpha"]
    assert report["signal_counts"]==live["decision"]["signal_counts"]
    assert report["retention_counts"]==live["decision"]["retention_counts"]
    assert report["population"]==live["decision"]["population"]
    for k in ("current","previous"):
        w=report["periods"][k];p=live["periods"][0][k]
        assert w["positive_events"]==p["total"]["positive_events"]
        assert w["purchased_volume_bytes"]==p["total"]["units"]["purchased_volume_bytes"]
        assert w["financial_coverage_complete"]==p["retained_financial_date_coverage_complete"]
    if not all(report["periods"][k]["financial_coverage_complete"] for k in ("current","previous")):
        assert report["trend"]["positive_events"] is None
        assert report["trend"]["retained_positive_service_net_toman"] is None
    if any(report["periods"][k]["exact_comparable_finite_bytes"] is None for k in ("current","previous")):
        assert report["trend"]["purchased_volume_bytes"] is None
    assert "page" not in report and "rows" not in report
    broken=copy.deepcopy(plan);broken["instances"]["alpha"]["native_root"]=str(work/"missing-review")
    partial=call("review",custom=broken,ok=False)
    assert partial["alpha"]["review"]=="failed" and partial["beta"]["review"]=="success"
    assert partial["alpha"]["review_error"]["source_error"]["code"]=="native_source_unavailable"
    assert partial["alpha"]["review_report"]==report
    assert partial["alpha"]["last_success_at"]==good["last_success_at"]
    assert partial["alpha"]["freshness"]=="last_good_after_failed"
    # Interrupted attempt preserves the exact last good report after restart.
    sql("UPDATE growth_review_state SET attempt_status='running',attempt_finished=NULL WHERE instance_key='alpha'","growth_fixture")
    interrupted=call("review_status","alpha",custom=plan)["alpha"]
    assert interrupted["last_attempt"]=="interrupted" and interrupted["review_report"]==report
    # Malformed optional cadence is visible, not a usage restriction.
    invalid=copy.deepcopy(plan);invalid["instances"]["alpha"]["cadence"]["review"]["interval_seconds"]=0
    assert call("review","alpha",custom=invalid)["alpha"]["cadence"]["error"]=="cadence_invalid_plan"
    future=copy.deepcopy(plan);future["instances"]["alpha"]["cadence"]["review"]["anchor_epoch"]=now+100000
    future_state=call("review_status","alpha",custom=future)["alpha"]["cadence"]
    assert future_state["latest_planned_at"] is None and future_state["next_planned_at"]==now+100000
    repoint=copy.deepcopy(plan);repoint["instances"]["alpha"]["source"]=cfg["instances"]["beta"]["source"]
    moved=call("review_status","alpha",custom=repoint)["alpha"]
    assert moved["review_report"] is None and moved["previous_source_result_retained"]
    # Hold the review lock through a private fixture connection. Refresh
    # remains independent. No equivalent second analytical state machine.
    lock="CONCAT('ach-growth-review:',SHA2(CONCAT(DATABASE(),':','alpha'),256))"
    proc=subprocess.Popen(mariadb+["--skip-column-names","--unbuffered","growth_fixture"],
                          env=env,stdin=subprocess.PIPE,stdout=subprocess.PIPE,stderr=subprocess.PIPE,text=True)
    try:
        proc.stdin.write("SELECT GET_LOCK("+lock+",0);\n");proc.stdin.flush()
        assert proc.stdout.readline().strip()=="1"
        assert call("review","alpha",custom=plan,ok=False)["alpha"]["review"]=="busy"
        assert call("refresh","alpha",custom=plan)["alpha"]["refresh"]=="success"
    finally:
        # Explicitly release before closing; disconnect during SELECT SLEEP
        # can retain a server-side statement and lock until it completes.
        proc.stdin.write("SELECT RELEASE_LOCK("+lock+");\n");proc.stdin.flush()
        assert proc.stdout.readline().strip()=="1"
        proc.stdin.close()
        proc.wait(timeout=10)
        assert proc.returncode==0
    assert sql("SELECT IS_FREE_LOCK("+lock+")","growth_fixture").strip()=="1"
    assert call("review","alpha",custom=plan)["alpha"]["review"]=="success"
    assert source_dump()==before,"review modified Native sources"
    print("PASS independent aggregate review, qualified source parity, planned cadence, partial failure, busy/interrupted recovery and no source mutation")
