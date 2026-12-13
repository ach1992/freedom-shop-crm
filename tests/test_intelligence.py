"""Exact boundary and independent score-interval checks."""
import json
import math
import subprocess
import unittest
from pathlib import Path

ROOT=Path(__file__).resolve().parents[1]
def php(code,values):
    p=subprocess.run(["php","-r","require 'src/application.php';"+code],cwd=ROOT,
                     input=json.dumps(values),text=True,capture_output=True,check=True)
    return json.loads(p.stdout)

class IntelligenceTests(unittest.TestCase):
    def test_wilson_zero_one_and_empty(self):
        v=php("$a=json_decode(stream_get_contents(STDIN),true);echo growthJson(array_map(fn($x)=>growthExperimentWilson(...$x),$a));",[[0,0],[1,0],[1,1],[18,1],[100,50]])
        self.assertIsNone(v[0])
        self.assertAlmostEqual(v[1]["lower"],0,places=12)
        self.assertAlmostEqual(v[1]["upper"],.7934506856227626,places=12)
        self.assertAlmostEqual(v[2]["lower"],.20654931437723745,places=12)
        self.assertAlmostEqual(v[2]["upper"],1,places=12)
        self.assertAlmostEqual(v[4]["lower"],.4038315303659956,places=12)
        self.assertAlmostEqual(v[4]["upper"],.5961684696340044,places=12)
    def test_primary_endpoint_and_newcombe(self):
        t=dict(assigned=18,unique_positive_buy=1,unique_positive_completed=2,rate=1/18,unknown=0)
        c=dict(assigned=19,unique_positive_buy=0,unique_positive_completed=3,rate=0,unknown=0)
        r=dict(primary_endpoint="unique_positive_completed_buy",arms=dict(treatment=t,control=c),
               incremental_rate_pp=100/18,status="WINDOW_OPEN",admission_window_elapsed=False,window_days=3,admission_days=14)
        v=php("echo growthJson(growthExperimentComparison(json_decode(stream_get_contents(STDIN),true)));",r)
        self.assertEqual(v["arms"]["treatment"]["observed_primary"],1)
        self.assertEqual(v["arms"]["control"]["observed_primary"],0)
        self.assertIn("observation_window_open",v["warnings"])
        self.assertIn("fixed_admission_not_fully_observed",v["warnings"])
        lo,hi=v["difference_interval_95_pp"]["lower_pp"],v["difference_interval_95_pp"]["upper_pp"]
        self.assertLess(lo,0);self.assertGreater(hi,100/18)
        # independent numeric reference for Newcombe method 10
        def interval(n,k):
            p=k/n;z=1.959963984540054
            a=2*n*p+z*z;b=z*math.sqrt(z*z+4*n*p*(1-p));d=2*(n+z*z)
            return (a-b)/d,(a+b)/d
        l1,u1=interval(18,1);l2,u2=interval(19,0);p=1/18
        self.assertAlmostEqual(lo,100*(p-math.sqrt((p-l1)**2+u2*u2)),places=10)
        self.assertAlmostEqual(hi,100*(p+math.sqrt((u1-p)**2+l2*l2)),places=10)
        t.update(unknown=1,rate=None);r["incremental_rate_pp"]=None
        v=php("echo growthJson(growthExperimentComparison(json_decode(stream_get_contents(STDIN),true)));",r)
        self.assertIsNone(v["arms"]["treatment"]["wilson_95"]);self.assertIsNone(v["difference_interval_95_pp"])
        self.assertIn("treatment_unknown_financial_facts",v["warnings"])
        c.update(assigned=0,rate=None,unique_positive_buy=0,unique_positive_completed=0)
        r.update(status="NOT_STARTED")
        v=php("echo growthJson(growthExperimentComparison(json_decode(stream_get_contents(STDIN),true)));",r)
        self.assertIn("control_empty_arm",v["warnings"]);self.assertIn("observation_not_started",v["warnings"])
    def test_exact_maturity_and_half_open_windows(self):
        reg=1700000000
        base=dict(staff=0,registered=reg,first_service=reg+7*86400,first_buy=reg+7*86400,
                  invalid_dates=0,unknown_sales=0,first_request=reg,first_admission=reg+1,
                  next_sub=reg+37*86400,value30=100,value90=150)
        code="$v=json_decode(stream_get_contents(STDIN),true);$a=growthJourneyInitial();foreach($v[1] as $r) growthJourneyAdd($a,$r,$v[0]);echo growthJson(growthJourneyFinish($a,count($v[1])));"
        early=php(code,[reg+7*86400-1,[base|dict(first_service=0,first_buy=0,next_sub=0,value30=0,value90=0)]])
        self.assertEqual(early["registration_cohorts"][0]["windows"][0]["mature_eligible"],0)
        v=php(code,[reg+97*86400,[base]])
        w=v["registration_cohorts"][0]["windows"]
        self.assertEqual(w[0]["mature_eligible"],1);self.assertEqual(w[0]["observed_positive_buy"],0)
        self.assertEqual(w[1]["observed_positive_buy"],1)
        b=v["first_buy_cohorts"][0]["windows"]
        self.assertEqual(b[0]["mature_buyers"],1);self.assertEqual(b[0]["observed_repeat_subscription"],0)
        self.assertEqual(b[1]["observed_repeat_subscription"],1)
        self.assertEqual(b[0]["retained_positive_service_net_toman"],100)
    def test_long_horizon_descriptive_intervals(self):
        t=dict(assigned=5,coverage_review_accounts=0,observed_subscription_owners=4,
               observed_subscription_rate=4/5,observed_repeat_subscription_owners=2,
               observed_repeat_subscription_rate=2/5)
        c=dict(assigned=3,coverage_review_accounts=0,observed_subscription_owners=2,
               observed_subscription_rate=2/3,observed_repeat_subscription_owners=0,
               observed_repeat_subscription_rate=0)
        value=dict(observed=True,window_elapsed=True,arms=dict(treatment=t,control=c),
                   difference=dict(observed_subscription_rate_pp=100*(4/5-2/3),observed_repeat_subscription_rate_pp=40))
        code="echo growthJson(growthLongHorizonIntervals(json_decode(stream_get_contents(STDIN),true)));"
        v=php(code,value)
        def wilson(n,k):
            p=k/n;z=1.959963984540054
            a=2*n*p+z*z;b=z*math.sqrt(z*z+4*n*p*(1-p));d=2*(n+z*z)
            return max(0,(a-b)/d),min(1,(a+b)/d)
        for key,kt,kc in (("subscription",4,2),("repeat_subscription",2,0)):
            r=v["endpoints"][key];p=kt/5;q=kc/3;lt,ut=wilson(5,kt);lc,uc=wilson(3,kc)
            self.assertAlmostEqual(r["treatment_wilson_95"]["lower"],lt,places=12)
            self.assertAlmostEqual(r["control_wilson_95"]["upper"],uc,places=12)
            self.assertAlmostEqual(r["difference_interval_95_pp"]["lower_pp"],100*max(-1,p-q-math.sqrt((p-lt)**2+(uc-q)**2)),places=10)
            self.assertAlmostEqual(r["difference_interval_95_pp"]["upper_pp"],100*min(1,p-q+math.sqrt((ut-p)**2+(q-lc)**2)),places=10)
        value["window_elapsed"]=False;value["difference"]={k:None for k in value["difference"]}
        self.assertTrue(all(v is None for row in php(code,value)["endpoints"].values() for v in row.values()))
        value["window_elapsed"]=True;t.update(coverage_review_accounts=1,observed_subscription_rate=None,observed_repeat_subscription_rate=None)
        v=php(code,value)
        self.assertTrue(all(row["treatment_wilson_95"] is None and row["difference_interval_95_pp"] is None and row["control_wilson_95"] is not None for row in v["endpoints"].values()))
