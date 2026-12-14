"""Positive fixed-arm reward measurement inside the owned pilot fixture.

All amounts, identities, original operations and retained journals here are
synthetic. Use the released Native evaluator for sealed reward/attribution
facts and its independent read-only report as the oracle. No live checkout,
provider, Telegram, settlement transport or parallel reward calculator.
"""
import hashlib
import json
import shutil
import subprocess

from planning_fixture import policy_command
from qualify_growth_api import ROOT, configure_principal, fpm
from qualify_growth_measurements import measurement_command


def qualify_reward_measurement(work, env, native, db, crm_db, sql, start, literal):
    day = 86400
    boundary = start + day
    end = start + 3 * day
    arms = {"treatment": [1101, 1102, 1103, 1104, 1105],
            "control": [1201, 1202, 1203]}
    users = arms["treatment"] + arms["control"] + [1301]
    socket = str(work / "mysql.sock")
    assert db == "reward_measurement_fixture" and (work / "mysql.sock").exists()
    sql("INSERT INTO users(id,userid,name,username,date,wallet,first_start) VALUES " +
        ",".join(f"({uid},{uid},'Fixture','fixture','{start-day}',1000,'sent')" for uid in users))
    sql("INSERT INTO server_categories(id,title,active) VALUES(1,'Fixture',1)")
    sql("INSERT INTO server_info(id,title,ucount,remark,flag,active,state) VALUES(2,'Fixture','100','fixture','',1,1)")
    sql("INSERT INTO server_plans(id,catid,server_id,title,duration_seconds,volume_bytes,price,descr,active,date,provider_group_ids) VALUES "
        f"(7,1,2,'Fixture',2592000,2147483648,100,'fixture',1,'{start-day}','[1]'),"
        f"(8,1,2,'Fixture low price',2592000,2147483648,30,'fixture',1,'{start-day}','[1]')")
    for rule, group, ids, amount, begins in (
        (910, 91, arms["treatment"], 11, start),
        (911, 92, arms["control"] + [1301], 7, start-day),
    ):
        definition = dict(kind="users", ids=ids)
        sql(f"INSERT INTO customer_segments(id,title,definition,revision) VALUES({group},'Reward fixture',{literal(definition)},REPEAT('a',32))")
        terms = dict(routes=["standard", "renew"], stack=True, segments=[group], scope=dict(plans=[7,8]))
        sql("INSERT INTO discounts(id,hash_id,title,type,amount,min_price,expire_date,expire_count,can_use,rule_mode,rule_config,starts_at,ends_at) "
            f"VALUES({rule},'fixture_reward_{rule}','Reward fixture','amount',{amount},50,0,-1,-1,'reward',{literal(terms)},{begins},{start+4*day})")
    snapshot = literal(dict(kind="segment", id=91, definition=dict(kind="users", ids=arms["treatment"])))
    buttons = literal([[dict(kind="buy", text="Buy")]])
    sql("INSERT INTO send_list(id,type,state,title,target_group,audience_snapshot,audience_frozen_at,confirmed_by,delivery_purpose,tracking_seconds,attribution_seconds,button_definition) "
        f"VALUES(91,'text',3,'Reward fixture','seg_91',{snapshot},FROM_UNIXTIME({start}),9001,'marketing',259200,1209600,{buttons})")
    for uid in arms["treatment"][:2]:
        sql("INSERT INTO broadcast_recipients(broadcast_id,user_row_id,userid,delivery_state,attempted_at,resolved_at) "
            f"VALUES(91,{uid},{uid},'acknowledged',FROM_UNIXTIME({start}),FROM_UNIXTIME({start}))")
        sql("INSERT INTO broadcast_ad_entries(broadcast_id,user_row_id,userid,token_sha256,ack_at,track_until) "
            f"VALUES(91,{uid},{uid},SHA2('reward-fixture-{uid}',256),{start},{start+259200})")

    # The source owns both evaluation and the captured matched group.
    # Roll back evaluator locks; seed only the independent retained test facts.
    seal = r"""
    mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
    require 'src/Services/Funding.php';require 'src/Finance/ServiceRewards.php';
    $v=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
    $db=new mysqli('localhost','root','',$argv[2],0,$argv[1]);
    $db->begin_transaction();
    try {
        $q=achbotServiceQuoteRequest($v['request']);
        $rule=achbotPromotionAdminRule($db,$v['rule'],'reward');
        $plan=achbotProviderRow($db,'SELECT * FROM server_plans WHERE id=?','i',[$q['plan_id']]);
        $reason=null;$attribution=null;
        $fact=achbotPromotionEvaluateLocked($db,$rule,$v['uid'],achbotServiceRewardBase($q),$plan,$v['at'],false,$reason,$attribution,true);
        if ($fact!==null) {
            if (!is_array($attribution)) throw new RuntimeException('fixture_attribution_missing');
            $q['policy']['service_reward']=$fact;$q['policy']['promotion_audience']=[$attribution];
        }
        if (achbotServiceRewardQuoteFact($q,$v['uid'],false)!==$fact) throw new RuntimeException('fixture_quote_binding');
        echo json_encode(['quote'=>['request'=>$q,'target'=>$v['target']],'reward'=>$fact['reward']??null,'reason'=>$reason],JSON_THROW_ON_ERROR);
    } finally {$db->rollback();}
    """
    # Each tuple is an independent expected retained observation:
    # user, operation creation offset, route, state, claim offset.
    # A late hold crosses the admission boundary; a late credit still
    # belongs to the original admission. Exact end boundaries are excluded.
    cases = [
        (1101, 0, "BUY", "credited", 0),
        (1101, day-1, "BUY", "credited", day),
        (1102, 1, "BUY", "pending", 1),
        (1103, 2, "BUY", "none", 2),
        (1104, 3, "RENEW", "unknown", 3),
        (1101, day, "RENEW", "credited", day),
        (1102, day+1, "BUY", "pending", day+1),
        (1104, day+2, "RENEW", "unknown", day+2),
        (1105, day+3, "BUY", "credited", day+3),  # no primary conversion
        (1101, 3*day, "BUY", "credited", 3*day),  # observation end
        (1201, 0, "BUY", "credited", 0),
        (1202, 1, "BUY", "none", 1),
        (1201, day, "RENEW", "credited", day),
        (1202, day+1, "BUY", "none", day+1),
        (1203, day+2, "BUY", "credited", day+2),  # no primary conversion
        (1301, 1, "BUY", "credited", 1),         # outside both arms
        (1201, -1, "BUY", "credited", -1),      # before admission
    ]
    for i, (uid, offset, kind, state, held) in enumerate(cases, 1):
        op = 91000+i
        rule, amount = (910,11) if uid in arms["treatment"] else (911,7)
        price = 30 if state == "none" else 100
        at, held_at = start+offset, start+held
        success = max(at, held_at)+1
        request = dict(kind=kind,variant="standard" if kind=="BUY" else "managed",
                       price=price,server_id=2,plan_id=8 if price==30 else 7,
                       order_id=0 if kind=="BUY" else uid,quantity=1,days=30,volume=2,
                       remark=f"fixture-{op}")
        target = dict(provider="pasarguard",physical=f"fixture-{uid}",panel_id=2,
                      account=dict(remark=request["remark"],uuid=f"fixture-{uid}"))
        p = subprocess.run(["php","-r",seal,socket,db],cwd=native,env=env,text=True,
                           input=json.dumps(dict(request=request,target=target,rule=rule,uid=uid,at=at)),
                           capture_output=True,timeout=25)
        assert p.returncode==0,p.stderr
        v=json.loads(p.stdout)
        assert v["reward"]==(None if state=="none" else amount),(i,v)
        quote=literal(v["quote"])
        debit, credit = op*2, op*2+1
        sql("INSERT INTO wallet_entries(id,source_kind,source_ref,leg,user_row_id,userid,delta_toman,balance_before,balance_after,actor_userid,created_at) "
            f"VALUES({debit},'service_debit','{op}',0,{uid},{uid},-{price},1000,{1000-price},0,FROM_UNIXTIME({at}))")
        sql("INSERT INTO service_operations(id,command_kind,command_ref,user_row_id,userid,kind,quote_payload,quote_sha256,"
            "price_toman,stage,debit_entry_id,reserved_count,successful_at_us,created_at,updated_at) "
            f"VALUES({op},'checkout','reward-fixture-{op}',{uid},{uid},'{kind}',{quote},SHA2({quote},256),"
            f"{price},'completed',{debit},{int(kind=='BUY')},{success*1000000},FROM_UNIXTIME({at}),FROM_UNIXTIME({success}))")
        if state=="none":continue
        # Independent retained journal, including one deliberate amount
        # mismatch per window. Never assume a promise is a Wallet credit.
        claim=92000+i
        if state=="pending":
            tail="'held',NULL,NULL"
        else:
            credit_at = boundary+10 if i==1 else success+1
            delta = amount-1 if state=="unknown" else amount
            sql("INSERT INTO wallet_entries(id,source_kind,source_ref,leg,user_row_id,userid,delta_toman,balance_before,balance_after,actor_userid,created_at) "
                f"VALUES({credit},'wallet_service_reward','{claim}',0,{uid},{uid},{delta},{1000-price},{1000-price+delta},0,FROM_UNIXTIME({credit_at}))")
            tail=f"'consumed',FROM_UNIXTIME({credit_at}),{credit}"
        sql("INSERT INTO discount_redemptions(id,discount_id,service_operation_id,userid,service_reward_toman,held_at,state,consumed_at,wallet_entry_id) "
            f"VALUES({claim},{rule},{op},{uid},{amount},FROM_UNIXTIME({held_at}),{tail})")

    connection=dict(host="localhost",database=db,user="pilot_read",password="fixture-only",socket=socket)
    instance="reward-fixture"
    campaign="reward-fixed-arms"
    app=work/"reward-measurement-api";app.mkdir()
    shutil.copy2(ROOT/"api.php",app/"api.php")
    for folder in ("src","scripts"):shutil.copytree(ROOT/folder,app/folder)
    (app/"config").mkdir(mode=0o700)
    config=app/"config/config.json"
    cfg=dict(analytics=dict(connection,database=crm_db,user="pilot_crm"),
             instances={instance:dict(name="Reward fixture",native_root=str(native),source=connection)})
    configure_principal(cfg,capabilities=("read",))
    config.write_text(json.dumps(cfg));config.chmod(0o600)
    policy=dict(format_version=1,reservations=[dict(campaign_id=campaign,instance=instance,**arms)],test_accounts=[],proposals=[])
    policy_command(config,"import",policy)
    binding=dict(campaign_id=campaign,instance=instance,db=db,start=start,admission_days=1,
                 primary_endpoint="unique_positive_completed_buy_or_renew",scope_server_ids=[2],
                 binding="manual",rule_id=910,broadcast_id=91,automation_id=None,template_id=None)
    document=dict(format_version=1,measurements=[binding])
    measurement_command(config,"import",document)
    digest=hashlib.sha256(json.dumps([instance,db,campaign,arms],separators=(",",":")).encode()).hexdigest()
    dump_args=["mariadb-dump","--no-defaults","--protocol=SOCKET","--socket="+socket,"-uroot",
               "--single-transaction","--skip-dump-date","--skip-comments","--order-by-primary"]
    def dump(*databases):
        return subprocess.check_output(dump_args+["--databases",*databases],env=env,timeout=30)
    source_before=dump(db)
    def native_report(rule, since, until):
        php=r"""
        require 'src/Services/Funding.php';require 'src/Finance/PromotionReports.php';
        $db=new mysqli('localhost','pilot_read','fixture-only',$argv[2],0,$argv[1]);
        echo json_encode(achbotPromotionReport($db,(int)$argv[3],$argv[4]==='all'?null:(int)$argv[4],
            $argv[5]==='all'?null:(int)$argv[5]),JSON_THROW_ON_ERROR);
        """
        return json.loads(subprocess.check_output(["php","-r",php,socket,db,str(rule),str(since),str(until)],
                                                  cwd=native,env=env,text=True,timeout=30))
    oracle=native_report(910,start,boundary)
    assert {k:oracle[k] for k in ("held","consumed","bonus","pending","unknown")}==dict(held=1,consumed=2,bonus=11,pending=11,unknown=1),oracle
    full=native_report(910,"all","all")
    assert {k:full[k] for k in ("held","consumed","bonus","pending","unknown")}==dict(held=2,consumed=7,bonus=55,pending=22,unknown=2),full
    def report_cli():
        p=subprocess.run(["php",str(ROOT/"scripts/growth.php"),str(config),"outcomes","3",instance,campaign],
                         env=env,text=True,capture_output=True,timeout=45)
        assert p.returncode==0,p.stderr
        return json.loads(p.stdout)
    def normalized(x):
        return {k:v for k,v in x.items() if k not in ("observed_at","manifest_sha256")}
    def assert_credits(scope,total,known,unknown):
        assert scope["reward_credits"]==dict(known_total_toman=total,known_records=known,unknown_records=unknown),scope
        assert scope["admitted"]==known+unknown
    def verify(raw,buy_only):
        assert raw["ok"] and raw["complete"],raw
        o=raw["campaigns"][0]["outcome"]
        assert o["binding"]=="manual" and o["assignment_sha256"]==digest
        assert o["service_reward_support"]=="supported" and o["service_reward_basis"]=="admitted_checkout_buy_or_renew_current_ledger_state"
        assert o["primary_endpoint"]==("unique_positive_completed_buy" if buy_only else binding["primary_endpoint"])
        assert o["admission_end_exclusive"]==boundary and o["observation_end_exclusive"]==end
        n=o["native"]
        assert n["rule_id"]==910 and n["rule_mode"]=="reward" and n["broadcast_id"]==91
        assert n["frozen_count"]==2 and n["recipient_identity_complete"]
        assert n["audience_evidence"]["frozen_snapshot_verified"] and n["audience_evidence"]["matched_group_redemptions"]==9,n
        window=n["reward_claim_window"]
        assert (window["start"],window["end_exclusive"],window["observed"],window["basis"])==(start,boundary,True,"native_claim_held_at_current_ledger_state")
        # Exact public report projection, not just a handpicked bonus value.
        keys=("held","consumed","released","unknown","funded","completed","partial","net","bonus","pending","promised","unique","audience_unknown")
        assert window["promotion"]=={k:oracle[k] for k in keys},window
        assert all(full[k]==v for k,v in n["promotion"].items()),n
        t,c=o["arms"]["treatment"],o["arms"]["control"]
        assert (t["assigned"],c["assigned"])==(5,3)
        assert (t["unique_positive_completed"],c["unique_positive_completed"])==(4,2)
        assert t["rate"]==(3/5 if buy_only else 4/5) and c["rate"]==2/3
        assert_credits(t,22,4,1);assert_credits(c,7,2,0)
        tf,cf=t["post_admission_followup"],c["post_admission_followup"]
        assert_credits(tf,11,2,0 if buy_only else 1);assert_credits(cf,7,2,0)
        assert tf["primary_converters"]==(3 if buy_only else 4)
        assert tf["unique_repeat"]==(2 if buy_only else 3)
        assert cf["primary_converters"]==cf["unique_repeat"]==2
        assert tf["window_start"]==cf["window_start"]==boundary and tf["window_end_exclusive"]==cf["window_end_exclusive"]==end
        return o
    with fpm(work,env,app,[str(native)]) as request:
        for buy_only in (False,True):
            if buy_only:
                measurement_command(config,"import",dict(format_version=1,measurements=[dict(binding,primary_endpoint="unique_positive_completed_buy")]))
            before=dump(db,crm_db)
            cli_result=verify(report_cli(),buy_only)
            api_result=verify(request("outcomes",instance,extra_query={"days":3,"campaign":campaign}),buy_only)
            assert normalized(cli_result)==normalized(api_result),(cli_result,api_result)
            assert dump(db,crm_db)==before
    assert dump(db)==source_before
    shutil.rmtree(app)
    print("N3_R01_REWARD_MEASUREMENT_PASS",json.dumps(dict(
        treatment_admission=[22,4,1],control_admission=[7,2,0],
        treatment_followup=[11,2,1],buy_only_followup=[11,2,0],control_followup=[7,2,0],
        native_claim_window=dict(bonus=11,pending=11,unknown=1),assignment_sha256=digest)),flush=True)
