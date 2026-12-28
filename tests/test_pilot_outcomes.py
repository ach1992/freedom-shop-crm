"""Dev-only contract tests of the actual adapter with synthetic native dependencies.

These deliberately stub the native database/reporting boundary; they do not
qualify deployed MariaDB, native ledger validation or real Telegram delivery.
No live installation, network, credentials or customer records are used.
Run: python3 -m unittest discover -s tests -p test_pilot_outcomes.py -v
"""
import json
import hashlib
import os
from pathlib import Path
import subprocess
import tempfile
import time
import unittest

ADAPTER = Path(__file__).resolve().parents[1] / "scripts/read_pilot_outcomes.php"
PHP = r"""<?php
const MYSQLI_REPORT_ERROR=1, MYSQLI_REPORT_STRICT=2, MYSQLI_ASSOC=1;
const MYSQLI_TRANS_START_READ_ONLY=4, MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT=8;
function mysqli_report($mode){}
class mysqli {
    function __construct($host,$user,$password,$name){}
    function set_charset($charset){}
    function query($q){
        if(!str_starts_with($q,'SET SESSION max_statement_time=') &&
           $q!=='SET TRANSACTION ISOLATION LEVEL REPEATABLE READ')
            throw new RuntimeException('fixture_unexpected_query');
        return true;
    }
    function begin_transaction($mode){
        if($mode!==(MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT))
            throw new RuntimeException('fixture_not_read_only');
        return true;
    }
    function commit(){return true;}
    function rollback(){return true;}
}
class FixtureResult {
    function __construct(private array $rows){}
    function fetch_all($mode){return $this->rows;}
}
class FixtureStatement {
    function __construct(private array $rows){}
    function get_result(){return new FixtureResult($this->rows);}
    function close(){}
}
function fixture(){return json_decode(getenv('ACH_PILOT_FIXTURE'),true,512,JSON_THROW_ON_ERROR);}
function achbotPromotionAdminRule($db,$id,$mode){
    $r=fixture()['rule'];return $id===$r['id']&&$mode==='campaign'?$r:null;
}
function achbotProviderRow($db,$sql,$types='',$params=[]){
    $f=fixture();
    if(str_contains($sql,'UTC_TIMESTAMP(6)'))return ['cutoff'=>time()*1000000];
    if(str_contains($sql,'FROM send_list'))$r=$f['job'];
    elseif(str_contains($sql,'FROM broadcast_automations'))$r=$f['automation'];
    else throw new RuntimeException('fixture_unexpected_row');
    return $params[0]===$r['id']?$r:null;
}
function achbotProviderStatement($db,$sql,$types,$params){
    $f=fixture();
    if(str_contains($sql,'FROM broadcast_recipients')){
        if($params!==[$f['job']['id']])throw new RuntimeException('fixture_recipient_id');
        $rows=array_map(fn($uid)=>['userid'=>$uid],$f['recipients']);
    }elseif(str_contains($sql,'FROM discount_redemptions')){
        if($params!==[$f['rule']['id']])throw new RuntimeException('fixture_redemption_id');
        $rows=array_map(fn($uid)=>['userid'=>$uid,'n'=>1],$f['redeemers']);
    }elseif(str_contains($sql,'FROM service_operations o')){
        if(!str_contains($sql,"o.command_kind='checkout' AND o.kind IN ('BUY','RENEW')")||
           !str_contains($sql,'o.created_at>=FROM_UNIXTIME(?) AND o.created_at<FROM_UNIXTIME(?) ORDER BY o.created_at,o.id'))
            throw new RuntimeException('fixture_window_route_or_order');
        $start=$params[count($params)-2];$end=$params[count($params)-1];
        $ids=array_slice($params,0,-2);
        $rows=array_values(array_filter($f['operations'],fn($r)=>in_array($r['userid'],$ids,true)&&
            $r['command_kind']==='checkout'&&in_array($r['kind'],['BUY','RENEW'],true)&&
            $r['created_at']>=$start&&$r['created_at']<$end));
        usort($rows,fn($a,$b)=>[$a['created_at'],$a['id']]<=>[$b['created_at'],$b['id']]);
        foreach($rows as &$r)$r['pilot_admitted_epoch']=$r['created_at'];unset($r);
    }else throw new RuntimeException('fixture_unexpected_statement');
    return new FixtureStatement($rows);
}
function achbotBroadcastDraftSnapshot($j){return json_decode($j['audience_snapshot'],true,512,JSON_THROW_ON_ERROR);}
function achbotBroadcastOutcomeCounts($db,$id){return fixture()['outcome'];}
function achbotPromotionAdminStatus($r,$now){return 'active';}
function achbotPromotionReportSnapshot($db,$id,...$args){
    $f=fixture();return count($args)===6&&isset($f['matched_report'])?$f['matched_report']:
        ($f['promotion_report']??['held'=>0,'consumed'=>1,'audience_unknown'=>0]);
}
function achbotAdReport($db,$id){return ['measurable'=>true];}
function achbotServiceConversionColumns(){return 'o.*';}
function achbotServiceConversionJoins(){return ' ';}
function achbotServiceConversionRetainedPage($db,$rows){return $rows;}
function achbotServiceConversionQuote($row){return [];}
function achbotServiceConversionFacts($row,$quote){
    if($row['facts']===null)throw new DomainException('fixture_unknown');
    return $row['facts'];
}
"""


def operation(id_, uid, start, offset, kind, server, paid=100, refund=0,
              funded=1, completed=1, command="checkout", unknown=False):
    return dict(id=id_, userid=uid, created_at=start+offset, kind=kind,
                target_server_id=server, command_kind=command,
                facts=None if unknown else dict(funded=funded, completed=completed,
                    paid=paid, refunded=refund, net=paid-refund))


class PilotTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory(prefix="ach-pilot-contract-")
        self.addCleanup(self.tmp.cleanup)
        root = Path(self.tmp.name)
        for f in ("src/Finance/PromotionReports.php", "src/Broadcast/AdvertisingReports.php"):
            p = root / f
            p.parent.mkdir(parents=True, exist_ok=True)
            p.write_text(PHP if f.endswith("PromotionReports.php") else "<?php\n")
        (root / "baseInfo.php").write_text(
            "<?php $dbName=fixture()['db'];$dbUserName='fixture';$dbPassword='';")
        self.start = int(time.time())-4*86400
        self.manifest = dict(db="sample_beta_db", start=self.start, days=3,
            primary_endpoint="unique_positive_completed_buy", scope_server_ids=[801,843],
            arms={"treatment":[101,102,103,104,105,106],"control":[201,202]},
            rule_id=12, broadcast_id=70, automation_id=1, template_id=56)
        ids = self.manifest["arms"]["treatment"]
        config = dict(segments=[5], audience=dict(kind="users",ids=list(ids)))
        snapshot = dict(kind="segment",id=5,definition=dict(kind="all",
            conditions=[dict(kind="users",ids=list(ids))]))
        self.fixture = dict(db="sample_beta_db",
            rule=dict(id=12,rule_mode="campaign",starts_at=self.start,rule_config=json.dumps(config)),
            job=dict(id=70,state=3,delivery_purpose="marketing",audience_frozen_at="fixture",
                     automation_id=1,occurrence_at=self.start,audience_snapshot=json.dumps(snapshot)),
            automation=dict(id=1,template_job_id=56,mode="schedule",
                            start_at=self.start,period_seconds=0),
            recipients=[101,102,103],redeemers=[101],
            outcome=dict(total=3,counts=dict(acknowledged=2,rejected=1)),
            operations=[])

    def call(self, error=None, manifest_file=False):
        env = dict(PATH=os.environ["PATH"],
                   ACH_PILOT_MANIFEST=json.dumps(self.manifest),
                   ACH_PILOT_FIXTURE=json.dumps(self.fixture))
        args=["php","-n",str(ADAPTER)]
        if manifest_file:
            path=Path(self.tmp.name)/"manifest.json"
            path.write_text(json.dumps(self.manifest))
            path.chmod(0o600)
            args.append(str(path))
            del env["ACH_PILOT_MANIFEST"]
        result = subprocess.run(args,cwd=self.tmp.name,
            env=env,capture_output=True,text=True,timeout=10)
        if error:
            self.assertEqual(result.returncode,1,result.stderr+result.stdout)
            self.assertIn(error,result.stderr)
            self.assertEqual(result.stdout,"")
            return None
        self.assertEqual(result.returncode,0,result.stderr)
        return json.loads(result.stdout)

    def test_prestart_null(self):
        self.manifest.update(start=int(time.time())+3600)
        for key in ("rule_id","broadcast_id","automation_id","template_id"):
            del self.manifest[key]
        a=self.call()
        self.assertEqual(a["status"],"NOT_STARTED")
        self.assertIsNone(a["incremental_rate_pp"])
        self.assertIsNone(a["arms"]["treatment"]["rate"])

    def test_primary_scope_chronology_and_finance(self):
        s=self.start
        self.fixture["operations"]=[
            operation(40,101,s,0,"RENEW",843), # before first buy, not repeat
            operation(30,101,s,1,"BUY",843),
            operation(20,102,s,1,"BUY",819), # organic other service in Beta
            operation(10,102,s,2,"RENEW",843),
            operation(5,103,s,1,"RENEW",843), # renew only
            operation(6,104,s,1,"BUY",843,100,100), # fully refunded
            operation(7,105,s,1,"BUY",801,0), # zero-price
            operation(8,106,s,1,"BUY",801,0,funded=0,completed=0),
            operation(9,106,s,2,"RENEW",843,command="automatic_renewal"),
            operation(11,106,s,2,"ADD_VOLUME",843),
            operation(12,106,s,-1,"BUY",843),
            operation(13,106,s,3*86400,"BUY",843),
            operation(14,201,s,0,"BUY",801),
        ]
        a=self.call();t=a["arms"]["treatment"];c=a["arms"]["control"]
        self.assertEqual((t["assigned"],t["admitted"],t["funded"],t["completed"]),(6,8,7,7))
        self.assertEqual((t["unique_positive_buy"],t["unique_repeat_after_buy"]),(2,1))
        self.assertEqual((t["unique_positive_completed"],t["scope_unique_positive_completed"]),(3,1))
        self.assertEqual((t["paid"],t["refunded"],t["net"]),(600,100,500))
        self.assertAlmostEqual(t["rate"],2/6)
        self.assertAlmostEqual(c["rate"],1/2)
        self.assertAlmostEqual(a["incremental_rate_pp"],100*(2/6-1/2))
        # The same native facts in Alpha preserve BUY + manual RENEW and the independently selected renewal scope.
        self.manifest["db"]=self.fixture["db"]="sample_alpha_db"
        self.manifest.update(primary_endpoint="unique_positive_completed_buy_or_renew",scope_server_ids=[801,819])
        a=self.call();t=a["arms"]["treatment"]
        self.assertEqual(t["unique_positive_completed"],3)
        self.assertEqual(t["scope_unique_positive_completed"],1)
        self.assertAlmostEqual(t["rate"],3/6)
        self.assertNotIn("unique_positive_buy",t)

    def test_unknown_not_zero(self):
        self.fixture["operations"]=[operation(1,101,self.start,0,"BUY",843,unknown=True)]
        a=self.call()
        self.assertEqual(a["arms"]["treatment"]["unknown"],1)
        self.assertIsNone(a["arms"]["treatment"]["rate"])
        self.assertIsNone(a["incremental_rate_pp"])

    def test_compacted_history(self):
        self.fixture["recipients"]=[101]
        n=self.call()["native"]
        self.assertEqual((n["frozen_count"],n["retained_recipient_count"]),(3,1))
        self.assertFalse(n["recipient_identity_complete"])
        self.fixture["recipients"]=[101,102,103]
        self.assertTrue(self.call()["native"]["recipient_identity_complete"])

    def test_wrong_same_slot_automation(self):
        self.fixture["job"]["automation_id"]=2
        self.fixture["recipients"]=[]
        self.fixture["outcome"]["total"]=0
        self.call("scheduled_occurrence_mismatch")

    def test_wrong_template(self):
        self.manifest["template_id"]=57
        self.call("scheduled_occurrence_mismatch")

    def test_draft_and_unfrozen(self):
        self.fixture["job"]["state"]=5
        self.call("broadcast_not_admitted")
        self.fixture["job"]["state"]=3
        self.fixture["job"]["audience_frozen_at"]=None
        self.call("broadcast_not_admitted")

    def test_wrong_occurrence_time(self):
        self.fixture["job"]["occurrence_at"]+=1
        self.call("scheduled_occurrence_mismatch")

    def test_wrong_rule_binding(self):
        cfg=json.loads(self.fixture["rule"]["rule_config"])
        cfg["segments"]=[6]
        self.fixture["rule"]["rule_config"]=json.dumps(cfg)
        self.call("rule_broadcast_segment_mismatch")
        cfg["segments"]=[5]
        cfg["audience"]["ids"][0]=201
        self.fixture["rule"]["rule_config"]=json.dumps(cfg)
        self.call("rule_treatment_mismatch")

    def test_wrong_snapshot_allocation(self):
        snap=json.loads(self.fixture["job"]["audience_snapshot"])
        snap["definition"]["conditions"][0]["ids"][0]=201
        self.fixture["job"]["audience_snapshot"]=json.dumps(snap)
        self.call("snapshot_treatment_mismatch")

    def test_group_only_uses_frozen_exact_ids(self):
        self.generic()
        # Compare the same closed observation window even across a clock tick.
        self.manifest["days"]=3
        before=self.call()
        config=json.loads(self.fixture["rule"]["rule_config"])
        del config["audience"]
        self.fixture["rule"]["rule_config"]=json.dumps(config)
        after=self.call()
        self.assertEqual(after["assignment_sha256"],before["assignment_sha256"])
        self.assertEqual(after["arms"],before["arms"])
        self.assertTrue(after["native"]["audience_evidence"]["frozen_snapshot_verified"])
        self.assertFalse(after["native"]["audience_evidence"]["historical_inline_verified"])
        snap=json.loads(self.fixture["job"]["audience_snapshot"])
        snap["definition"]={"kind":"any","conditions":[{"kind":"users","ids":[101,102,103]},
            {"kind":"users","ids":[104,105,106]}]}
        self.fixture["job"]["audience_snapshot"]=json.dumps(snap)
        self.call()
        snap["definition"]["conditions"][1]["ids"][-1]=201
        self.fixture["job"]["audience_snapshot"]=json.dumps(snap)
        self.call("snapshot_treatment_mismatch")
        snap["definition"]={"kind":"everyone"}
        self.fixture["job"]["audience_snapshot"]=json.dumps(snap)
        self.call("snapshot_treatment_mismatch")

    def test_attribution_quality_partition(self):
        self.fixture["redeemers"]=[101,102,103,104]
        self.fixture["promotion_report"]={"held":1,"consumed":2,"audience_unknown":1}
        self.fixture["matched_report"]={"held":0,"consumed":1,"audience_unknown":0}
        a=self.call()["native"]["audience_evidence"]
        self.assertEqual((a["matched_group_redemptions"],a["unknown_redemptions"],a["mismatched_group_redemptions"]),(1,2,1))
        self.fixture["matched_report"]["consumed"]=3
        self.call("promotion_attribution_evidence_mismatch")

    def test_control_recipient_and_redemption(self):
        self.fixture["recipients"]=[101,201]
        self.call("recipient_outside_treatment")
        self.fixture["recipients"]=[101,102,103]
        self.fixture["redeemers"]=[201]
        self.call("redemption_outside_treatment")

    def test_duplicate_and_invalid_denominator(self):
        self.fixture["recipients"]=[101,101]
        self.call("duplicate_frozen_recipient")
        self.fixture["recipients"]=[101,102,103]
        self.fixture["outcome"]["total"]=2
        self.call("frozen_denominator_mismatch")

    def test_missing_pair_and_manual_alpha(self):
        del self.manifest["template_id"]
        self.call("scheduled_ids_required_as_pair")
        del self.manifest["automation_id"]
        self.call("scheduled_identity_required")
        self.manifest["db"]=self.fixture["db"]="sample_alpha_db"
        self.manifest.update(primary_endpoint="unique_positive_completed_buy_or_renew",scope_server_ids=[801,819])
        self.call("scheduled_identity_required")
        self.fixture["job"].update(automation_id=None,occurrence_at=None)
        self.assertEqual(self.call()["native"]["frozen_count"],3)

    def generic(self, endpoint="unique_positive_completed_buy_or_renew"):
        self.manifest.update(format_version=1,campaign_id="synthetic-campaign",
            instance="custom",db="custom_db",primary_endpoint=endpoint,
            scope_server_ids=[843],binding="scheduled",admission_days=3,days=7)
        self.fixture["db"]="custom_db"

    def test_trial_dispatch_scope_and_distinct_aggregates(self):
        self.generic()
        root=Path(self.tmp.name)
        (root/"src/Broadcast/Buttons.php").write_text(
            "<?php function achbotBroadcastButtonRows($job){return json_decode($job['button_definition'],true);}")
        (root/"src/Purchase").mkdir()
        (root/"src/Purchase/TrialOfferReports.php").write_text("""<?php
function achbotTrialOfferReport($db,$id,$round){
    if ($round===3) throw new RuntimeException("sensitive");
    return ['offer_id'=>$id,'round'=>$round,'dispatches'=>[($round===1?70:71)=>[
        'clicks'=>3,'customers'=>2,'claims'=>1,'provisioned'=>1,'paid_customers'=>1,
        'paid_amount'=>75,'private'=>'sensitive']]];
}
""")
        public=dict(kind="trial",text="Trial")
        unpinned=dict(public,offer_id=15)
        first=dict(unpinned,offer_round=1)
        self.fixture["job"].update(type="text",button_definition=json.dumps(
            [[public,unpinned,first,first,dict(first,offer_round=2),dict(first,offer_round=3)]]))
        result=self.call()
        self.assertNotIn("sensitive",json.dumps(result))
        offers=result["native"]["trial_offers"]
        self.assertEqual([a["status"] for a in offers],["unscoped","unscoped","reported","no_evidence","unavailable"])
        self.assertIsNone(offers[1]["round"])
        self.assertEqual(offers[2]["dispatch"]["eligible_entries"],3)
        self.assertIsNone(offers[3]["dispatch"])
        self.assertEqual(result["arms"]["treatment"]["assigned"],6)
        program="""require 'src/trial_measurement.php';
        $out=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
        $out['native']['trial_offers']=growthTrialMeasurementProject($out['native']['trial_offers']);
        $out['source_id']='a';$a=['outcome'=>$out];
        $out['source_id']='b';$b=['outcome'=>$out];
        $out['native']['trial_offers'][2]['dispatch']['claims']=2;$conflict=['outcome'=>$out];
        echo json_encode([growthTrialComparison([$a,$a,$b]),growthTrialComparison([$a,$b,$conflict])]);"""
        output=subprocess.run(["php","-r",program],cwd=ADAPTER.parents[1],input=json.dumps(result),
            capture_output=True,text=True,check=True,timeout=10)
        self.assertEqual(output.stderr,"")
        same,conflict=json.loads(output.stdout)
        self.assertEqual(same["reported_destinations"],2)
        self.assertEqual(same["observed_events"],dict(eligible_entries=6,claims=2,provisioned=2))
        self.assertEqual(conflict["conflicting_snapshots"],1)
        self.assertEqual(conflict["observed_events"]["claims"],1)
        self.assertFalse(same["complete"])

    def test_generic_windows_and_endpoints(self):
        self.generic("unique_positive_completed_buy")
        s=self.start
        self.fixture["operations"]=[
            operation(1,101,s,0,"BUY",843),
            operation(2,102,s,1,"RENEW",843),
            operation(3,103,s,2,"BUY",801),
            operation(4,101,s,3*86400,"RENEW",843),
            operation(5,102,s,3*86400,"BUY",843),
            operation(6,103,s,3*86400+1,"BUY",843),
            operation(7,104,s,3*86400+1,"BUY",843),
            operation(8,201,s,0,"BUY",843),
        ]
        a=self.call(manifest_file=True)
        t=a["arms"]["treatment"]
        self.assertEqual(a["admission_end_exclusive"],s+3*86400)
        self.assertEqual(t["admitted"],3)
        self.assertEqual(t["unique_positive_buy"],2)
        self.assertEqual(t["scope_unique_positive_completed"],1)
        self.assertAlmostEqual(t["rate"],2/6)
        f=t["post_admission_followup"]
        self.assertEqual((f["primary_converters"],f["unique_repeat"],f["admitted"]),(2,2,2))
        self.assertEqual(f["rate_among_primary"],1)
        digest=a["assignment_sha256"]
        self.manifest["days"]=3
        b=self.call()
        self.assertEqual(b["assignment_sha256"],digest)
        self.assertEqual(b["arms"]["treatment"]["rate"],t["rate"])
        self.assertFalse(b["arms"]["treatment"]["post_admission_followup"]["observed"])
        self.manifest.update(days=7,primary_endpoint="unique_positive_completed_buy_or_renew")
        t=self.call()["arms"]["treatment"]
        self.assertEqual(t["unique_positive_completed"],3)
        self.assertEqual(t["scope_unique_positive_completed"],2)
        self.assertEqual(t["post_admission_followup"]["unique_repeat"],3)

    def test_generic_private_reference_and_malformed(self):
        self.generic()
        arms=self.manifest.pop("arms")
        file=Path(self.tmp.name)/"arms.json"
        file.write_text(json.dumps({"proposals":[{"arms":arms}]}))
        self.manifest["arms_source"]=dict(path="arms.json",sha256=hashlib.sha256(file.read_bytes()).hexdigest(),
                                          selector=["proposals",0,"arms"])
        a=self.call(manifest_file=True)
        self.assertEqual(a["arms"]["treatment"]["assigned"],6)
        self.manifest["arms_source"]["selector"]=["proposals","0","arms"]
        self.call("arm_source_selector_missing",manifest_file=True)
        self.manifest["arms_source"]["selector"]=["proposals",0,"arms"]
        file.write_text("{}")
        self.call("arm_source_digest_mismatch",manifest_file=True)
        del self.manifest["arms_source"]
        self.manifest["arms"]={"control":[],"treatment":arms["treatment"]}
        a=self.call()
        self.assertIsNone(a["incremental_rate_pp"])
        for bad in ({}, {"0":101}, False):
            self.manifest["arms"]["control"]=bad
            self.call("invalid_arm")
        self.manifest["arms"]=arms
        self.manifest["scope_server_ids"]={}
        self.call("invalid_scope_servers")

    def test_generic_manual_unbound_and_unknown_followup(self):
        self.generic()
        self.manifest["binding"]="unbound"
        self.call("native_binding_mismatch")
        for key in ("rule_id","broadcast_id","automation_id","template_id"):
            del self.manifest[key]
        self.fixture["operations"]=[
            operation(1,101,self.start,0,"BUY",843),
            operation(2,101,self.start,3*86400,"RENEW",843,unknown=True)]
        a=self.call()
        self.assertEqual(a["binding"],"unbound")
        self.assertNotIn("native",a)
        self.assertIsNotNone(a["arms"]["treatment"]["rate"])
        self.assertEqual(a["arms"]["treatment"]["post_admission_followup"]["unknown"],1)
        self.assertIsNone(a["arms"]["treatment"]["post_admission_followup"]["rate_among_primary"])
        self.manifest.update(binding="manual",rule_id=12,broadcast_id=70)
        self.fixture["job"].update(automation_id=None,occurrence_at=None)
        self.assertEqual(self.call()["binding"],"manual")
        self.manifest["binding"]="scheduled"
        self.call("native_binding_mismatch")

    def test_standalone_explicit_scope_not_installation_name(self):
        self.manifest["db"] = self.fixture["db"] = "arbitrary_example_db"
        self.assertEqual(self.call()["primary_endpoint"], "unique_positive_completed_buy")
        self.manifest["primary_endpoint"] = "invalid"
        self.call("invalid_primary_endpoint")
        self.manifest["primary_endpoint"] = "unique_positive_completed_buy_or_renew"
        del self.manifest["scope_server_ids"]
        self.call("invalid_scope_servers")
        self.manifest["scope_server_ids"] = None
        self.assertEqual(self.call()["native"]["frozen_count"], 3)

    def test_cross_database_and_overlap(self):
        self.fixture["db"]="sample_alpha_db"
        self.call("wrong_installation")
        self.fixture["db"]="sample_beta_db"
        self.manifest["arms"]["control"].append(101)
        self.call("invalid_or_overlapping_identity")


if __name__ == "__main__":
    unittest.main()
