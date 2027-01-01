"""Exact arithmetic, scope and evidence contracts; no production data."""
import copy
import json
import subprocess
import unittest
from pathlib import Path
ROOT=Path(__file__).resolve().parents[1]

def php(code,value=None):
    return json.loads(subprocess.run(["php","-r","require 'src/purchased_volume.php';"+code],cwd=ROOT,
        input=json.dumps(value),text=True,capture_output=True,check=True,timeout=10).stdout)

class PurchasedVolumeTests(unittest.TestCase):
    def validate(self,q,selected="alpha"):
        return php("""$v=json_decode(stream_get_contents(STDIN));try{echo growthJson(['ok'=>true,'query'=>growthPurchaseInput($v->q,$v->selected)]);}
        catch(Throwable $e){echo growthJson(['ok'=>false,'error'=>growthError($e,'fixture')]);}""",dict(q=q,selected=selected))
    def test_personal_cadence_boundaries(self):
        result=php("""require_once 'src/decision.php';
            $days=[];
            foreach ([50,80,30,60,70,40,10,20,40] as $n) growthDecisionOccasion($days,$n*86400);
            echo growthJson([growthDecisionCadence($days,93*86400-1,false),
                growthDecisionCadence($days,93*86400,false),growthDecisionCadence($days,100*86400,false),
                growthDecisionCadence($days,100*86400,true),growthDecisionCadence(['days'=>[1,90000]],100000,false),
                growthDecisionCadence(['days'=>[1,86401,900001]],1000000,false),growthDecisionCadence([],1000000,false)]);""")
        self.assertEqual(result[0]["sample_occasions"],7)
        self.assertEqual(result[0]["expected_purchase_at"],90*86400)
        self.assertEqual([r["timing_band"] for r in result[:3]],["timing_within_tolerance","timing_overdue","timing_long_overdue"])
        self.assertEqual([r["cadence"] for r in result[3:]],["history_uncertain","insufficient_history","irregular","no_subscription_history"])
        self.assertTrue(all(r["expected_purchase_at"] is None for r in result[3:]))

    def test_exact_window_and_scope(self):
        end=1796850000;start=end-30*86400
        cost=dict(start=start,end_exclusive=end,entries=dict(provisioning_toman=dict(value=0,kind="actual",evidence_ref="fixture")))
        q=dict(days=[30,90,30],end_exclusive=end,customer_id=1,costs=[cost])
        self.assertEqual(self.validate(q)["query"]["days"],[30,90])
        self.assertFalse(self.validate(q,None)["ok"])
        self.assertFalse(self.validate(dict(days=[30],costs=[cost]))["ok"])
        for invalid in (dict(days=["30"]),dict(days=[0]),dict(days=[]),dict(days=[2**63-1]),dict(limit=1),dict(customer_id="1"),dict(id=1),dict(end_exclusive=-1),
                        dict(q,costs=[dict(cost,start=start+1)]),dict(q,costs=[cost,cost]),dict(q,costs=[dict(cost,entries=dict(unknown=dict(value=0)))])):
            self.assertFalse(self.validate(invalid)["ok"],invalid)
        for field,value in (("kind","guess"),("value",-1),("value","0"),("evidence_ref","")):
            bad=copy.deepcopy(q);bad["costs"][0]["entries"]["provisioning_toman"][field]=value
            self.assertFalse(self.validate(bad)["ok"],bad)
        self.assertTrue(self.validate({},None)["ok"])
    def test_exact_wide_volume_arithmetic(self):
        max_=2**63-1
        for a,b in [(0,3),(1,1),(2**60,8),(max_,max_),(max_,4)]:
            x=php("""$v=json_decode(stream_get_contents(STDIN),true);$n=growthPurchaseMultiply($v[0],$v[1]);
            echo growthJson(['product'=>$n,'sum'=>growthPurchaseAddExact($n,$n)]);""",[a,b])
            self.assertEqual(int(x["product"]),a*b)
            self.assertEqual(int(x["sum"]),2*a*b)
        self.assertEqual(php("echo growthJson(growthPurchaseAddExact('99999999999999999999999999','1'));"),"100000000000000000000000000")
    def test_economics_unknown_and_sourced_zero(self):
        g=dict(retained_positive_service_net_toman=1000,distinct_known_accounts=2,unknown_account_identity_events=0,positive_events=4)
        def entry(v,kind="actual"):return dict(value=v,kind=kind,evidence_ref="synthetic")
        entries={k:entry(v) for k,v in (("provisioning_toman",100),("traffic_toman",0),("payment_fees_toman",20),("support_toman",30),("other_toman",10),("acquisition_toman",40),("acquired_accounts",2),("capacity_positive_service_events",8))}
        entries["traffic_toman"]["kind"]="estimate"
        def project(e,complete=True):
            return php("""$v=json_decode(stream_get_contents(STDIN),true);echo growthJson(growthPurchaseEconomic($v['group'],$v['entries'],$v['complete']));""",dict(group=g,entries=e,complete=complete))
        x=project(entries)
        self.assertEqual(x["direct_cost_toman"],160)
        self.assertIsNone(x["service_reward_toman"])
        with_reward=project(dict(entries,service_reward_toman=entry(75)))
        self.assertEqual(with_reward["direct_cost_toman"],235)
        self.assertEqual(with_reward["retained_contribution_after_acquisition_toman"],725)
        self.assertEqual(with_reward["service_reward_toman"],75)
        self.assertEqual(with_reward["direct_cost_excluding_separate_reward_toman"],160)

        self.assertEqual(x["retained_contribution_after_acquisition_toman"],800)
        self.assertEqual(x["cac_toman"],20)
        self.assertEqual(x["capacity_headroom_positive_service_events"],4)
        self.assertEqual(x["contribution_basis"],"includes_estimate")
        self.assertIsNone(project({})["direct_cost_toman"])
        self.assertIsNone(project({})["retained_contribution_after_acquisition_toman"])
        self.assertIsNone(project(entries,False)["capacity_headroom_positive_service_events"])
        wide={k:entry(2**63-1) for k in ("provisioning_toman","traffic_toman","payment_fees_toman","support_toman","other_toman","acquisition_toman")}
        x=project(wide)
        self.assertEqual(int(x["direct_cost_toman"]),5*(2**63-1))
        self.assertEqual(int(x["retained_contribution_after_acquisition_toman"]),1000-6*(2**63-1))
        del wide["other_toman"]
        self.assertIsNone(project(wide)["direct_cost_toman"])
        self.assertIsNone(php("$v=json_decode(stream_get_contents(STDIN),true);echo growthJson(growthEconomicCostTotal($v));", {k:v["value"] for k,v in wide.items()}))

if __name__=="__main__":unittest.main()
