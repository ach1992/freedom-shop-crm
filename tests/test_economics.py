"""Explicit scenario arithmetic and typed input; no real price or cost facts."""
import copy
import json
import math
import random
import subprocess
import unittest
from pathlib import Path
from fractions import Fraction

ROOT=Path(__file__).resolve().parents[1]
ARM=dict(conversion_bps=1000,payable_toman=1000,refund_toman=100,provisioning_toman=100,
         traffic_toman=200,payment_fees_toman=30,support_toman=40,other_toman=30,
         per_assigned_toman=2,new_cash_toman=None,wallet_debit_toman=1000)


def example_model():
    ordinary=copy.deepcopy(ARM)
    offer=dict(ordinary,conversion_bps=2000,payable_toman=800,refund_toman=50,
               per_assigned_toman=3,new_cash_toman=200,wallet_debit_toman=600)
    return dict(id="synthetic",instance="alpha",proposal_id=None,route="standard",plan_id=7,
                catalogue_price_toman=1000,quote_observed_at=1796754000,observation_days=14,offer_discount_cap_toman=1000,hypothetical_population=1000,treatment_basis_points=6000,
                fixed_incremental_toman=120,capacity_conversions=100,target_half_width_bps=200,
                evidence_ref="private-synthetic-reference",ordinary=ordinary,offer=offer)


def boundary_model(n, margin, ordinary_margin, ordinary_bps, ordinary_contact, contact, fixed):
    m=example_model()
    m.update(hypothetical_population=n,treatment_basis_points=10000,fixed_incremental_toman=fixed)
    for arm,v,bps,c in (("ordinary",ordinary_margin,ordinary_bps,ordinary_contact),
                       ("offer",margin,10000,contact)):
        m[arm].update(payable_toman=max(v,0) if v is not None else None,refund_toman=0,
                      provisioning_toman=max(-v,0) if v is not None else 0,
                      traffic_toman=0,payment_fees_toman=0,support_toman=0,other_toman=0,
                      conversion_bps=bps,per_assigned_toman=c,new_cash_toman=None,wallet_debit_toman=None)
    return m


# All fixture values are synthetic; use the full accepted native integer
# domain without changing the production model or imposing a new limit.
def capacity_projection_models():
    limit=2**63-1
    cases=[
        ("a",limit,10000,10000,10000,limit-1),
        ("b",2**53+1,10000,10000,10000,2**53),
        ("c",2**53,10000,10000,10000,2**53+1),
        ("equal",limit,10000,10000,10000,limit),
        ("fractional",3,10000,5000,3333,1),
        ("fractional-surplus",3,10000,5000,3333,2),
        ("integral-rate",2**53+2,10000,5000,2500,2**52+1),
        ("small-cell-exact",100,5000,9000,9000,45),
        ("small-cell-below",98,5000,9000,9000,45),
        ("unknown-offer",100,5000,None,5000,0),
        ("unknown-ordinary",100,5000,5000,None,0),
        ("unknown-capacity",100,5000,5000,5000,None),
        ("empty",limit,0,10000,10000,0),
        ("no-population",None,5000,5000,5000,1),
        ("no-split",100,None,5000,5000,1),
        ("zero-rate",limit,10000,0,10000,limit),
        ("large-fractional",limit,10000,9999,1,limit),
        ("signed-min",limit,10000,10000,0,0),
    ]
    models=[]
    for key,n,split,bp1,bp0,cap in cases:
        m=example_model()
        m.update(id="synthetic-capacity-"+key,hypothetical_population=n,treatment_basis_points=split,
                 capacity_conversions=cap)
        m["ordinary"].update(conversion_bps=bp0,new_cash_toman=1,wallet_debit_toman=10000)
        m["offer"].update(conversion_bps=bp1,new_cash_toman=1,wallet_debit_toman=10000)
        models.append(m)
    # An exactly integral projection from a fractional conversion count:
    # multiplying an already-rounded count would lose native integer precision.
    m=example_model()
    m.update(id="synthetic-capacity-funding",hypothetical_population=2**53+1,treatment_basis_points=10000,
             capacity_conversions=0)
    m["offer"].update(conversion_bps=1,new_cash_toman=10000,wallet_debit_toman=0)
    models.append(m)
    return models


def assert_scaled_projection(actual,scaled,field):
    """Independent integer numerator oracle; presentation only rounds at end."""
    if scaled is None:
        assert actual is None,(field,actual,scaled)
        return
    whole,remainder=divmod(scaled,10000)
    if remainder==0 and -2**63<=whole<=2**63-1:
        assert type(actual) is int and actual==whole,(field,actual,whole)
    else:
        expected=float(Fraction(scaled,10000))
        assert actual==expected,(field,actual,expected,scaled)
    assert (actual>0)-(actual<0)==(scaled>0)-(scaled<0),(field,actual,scaled)


def assert_projection_model(m,r):
    n=m["hypothetical_population"]
    split=m["treatment_basis_points"]
    nt=None if n is None or split is None else (n*split+5000)//10000
    nc=None if nt is None else n-nt
    assert (r["treatment"],r["control"])==(nt,nc),(m["id"],nt,nc)
    a,b=m["ordinary"],m["offer"]
    p0,p1=a["conversion_bps"],b["conversion_bps"]
    def mul(*v):
        return None if None in v else math.prod(v)
    def sub(x,y):
        return None if x is None or y is None else x-y
    def check(actual,scaled,field):
        assert_scaled_projection(actual,scaled,(m["id"],field))
    t,c,base=mul(nt,p1),mul(nc,p0),mul(nt,p0)
    for field,scaled in (("expected_treatment_conversions",t),("expected_control_conversions",c),
                         ("expected_ordinary_conversions_on_same_treatment_population",base),
                         ("expected_incremental_conversions",sub(t,base))):
        check(r[field],scaled,field)
    check(r["capacity"]["headroom_conversions"],sub(mul(m["capacity_conversions"],10000),t),"headroom")
    for arm,pop,rate,assumptions in (("treatment",nt,p1,b),("control",nc,p0,a)):
        for funding in ("new_cash_toman","wallet_debit_toman"):
            field=arm+"_"+funding
            check(r["funding_estimates"][field],mul(pop,rate,assumptions[funding]),field)
    for field,scaled in (("expected_treatment_successes",t),("expected_control_successes",c)):
        check(r["precision"][field],scaled,field)
    cell=None
    if nt is not None and nc is not None and nt>0 and nc>0 and p0 is not None and p1 is not None:
        cell=min(nt*p1,nt*(10000-p1),nc*p0,nc*(10000-p0))<50000
    assert r["precision"]["small_expected_cells"] is cell,(m["id"],cell,r["precision"])
    # All contribution paths use original integer assumptions too, including
    # intermediate per-assigned fields and signed native MIN.
    def per_assigned(arm):
        margin=sub(sub(arm["payable_toman"],arm["refund_toman"]),
                   sum(arm[k] for k in ("provisioning_toman","traffic_toman","payment_fees_toman","support_toman","other_toman")))
        return sub(mul(margin,arm["conversion_bps"]),mul(arm["per_assigned_toman"],10000))
    r0,r1=per_assigned(a),per_assigned(b)
    check(r["ordinary"]["expected_contribution_per_assigned_toman"],r0,"ordinary per assigned")
    check(r["offer"]["expected_contribution_per_assigned_toman"],r1,"offer per assigned")
    o=sub(mul(nt,r1),mul(m["fixed_incremental_toman"],10000))
    counter=mul(nt,r0)
    for field,scaled in (("expected_offer_contribution_toman",o),
                         ("expected_ordinary_contribution_on_same_treatment_population_toman",counter),
                         ("expected_control_contribution_toman",mul(nc,r0)),
                         ("expected_incremental_contribution_toman",sub(o,counter))):
        check(r[field],scaled,field)


class EconomicTests(unittest.TestCase):
    def php(self, code, value):
        p=subprocess.run(["php","-r",'require "src/economics.php";'+code],cwd=ROOT,
                         input=json.dumps(value),capture_output=True,text=True,timeout=15)
        self.assertEqual(p.returncode,0,p.stderr)
        return json.loads(p.stdout)

    def model(self,m):
        return self.php("""
$c=["instances"=>["alpha"=>[]]];
$m=growthEconomicValidate($c,json_decode(stream_get_contents(STDIN)))[0];
$catalogue=growthEconomicCatalogue([["id"=>7,"server_id"=>2,"catid"=>1,"price"=>1000,"active"=>1]]);
echo growthJson(growthEconomicModel($m,[],$catalogue,true));
""",dict(format_version=1,scenarios=[m]))

    def test_explicit_reward_cost_and_legacy_digest(self):
        m=example_model()
        original=self.model(m)
        null=copy.deepcopy(m);null["offer"]["service_reward_toman"]=None
        self.assertEqual(self.model(null),original)
        self.assertIsNone(original["offer"]["expected_service_reward_per_conversion_toman"])
        self.assertEqual(original["offer"]["service_reward_cost_basis"],"not_separately_stated_in_declared_cost_model")
        m["ordinary"]["service_reward_toman"]=0
        m["offer"]["service_reward_toman"]=25
        r=self.model(m)
        self.assertEqual(r["expected_incremental_contribution_toman"],original["expected_incremental_contribution_toman"]-3000)
        self.assertEqual(r["funding_estimates"]["treatment_service_reward_credit_toman"],3000)
        self.assertEqual(r["funding_estimates"]["control_service_reward_credit_toman"],0)
        self.assertEqual(r["offer"]["expected_total_cost_including_reward_toman"],r["offer"]["expected_direct_cost_per_conversion_toman"]+25)
        self.assertNotEqual(r["scenario_sha256"],original["scenario_sha256"])

    def test_projection_counterfactual(self):
        r=self.model(example_model())
        self.assertEqual((r["population"],r["treatment"],r["control"]),(1000,600,400))
        self.assertEqual(r["population_basis"],"hypothetical")
        self.assertTrue(r["estimate_only"])
        self.assertFalse(r["launch_authorized"])
        self.assertEqual(r["observation_days"],14)
        self.assertEqual(r["offer_discount_cap_toman"],1000)
        self.assertEqual(r["missing_scenario_assumptions"],[])
        self.assertEqual(r["ordinary"]["expected_unit_contribution_toman"],500)
        self.assertEqual(r["offer"]["expected_unit_contribution_toman"],350)
        self.assertAlmostEqual(r["expected_incremental_contribution_toman"],11280)
        self.assertAlmostEqual(r["expected_offer_contribution_toman"],40080)
        self.assertAlmostEqual(r["expected_ordinary_contribution_on_same_treatment_population_toman"],28800)
        self.assertAlmostEqual(r["expected_control_contribution_toman"],19200)
        self.assertEqual(r["expected_incremental_conversions"],60)
        self.assertAlmostEqual(r["break_even"]["conversion_bps"],51.2/350*10000)
        self.assertEqual(r["break_even"]["whole_conversions"],88)
        self.assertEqual(r["capacity"]["headroom_conversions"],-20)
        self.assertEqual(r["funding_estimates"]["treatment_new_cash_toman"],24000)
        self.assertEqual(r["funding_estimates"]["treatment_wallet_debit_toman"],72000)
        self.assertIsNone(r["funding_estimates"]["control_new_cash_toman"])
        self.assertEqual(r["catalogue"]["price_reference_status"],"matches_reference")
        self.assertFalse(r["catalogue"]["quote_eligibility_verified"])
        self.assertNotIn("private-synthetic-reference",json.dumps(r))
        expected=1.959963984540054*math.sqrt(.2*.8/600+.1*.9/400)*10000
        self.assertAlmostEqual(r["precision"]["normal_95_half_width_bps"],expected)
        self.assertEqual(r["precision"]["approx_total_for_target_half_width"],
                         math.ceil(1.959963984540054**2*(.2*.8/.6+.1*.9/.4)/.02**2))

    def test_unknown_zero_and_empty(self):
        m=example_model()
        m["offer"]["traffic_toman"]=None
        m["observation_days"]=None;m["offer_discount_cap_toman"]=None
        r=self.model(m)
        self.assertIsNone(r["offer"]["expected_unit_contribution_toman"])
        self.assertIsNone(r["expected_incremental_contribution_toman"])
        self.assertIsNone(r["break_even"])
        self.assertIn("traffic_toman",r["offer"]["missing_assumptions"])
        self.assertIn("observation_days",r["missing_scenario_assumptions"])
        self.assertIsNone(r["offer_discount_cap_toman"])
        m["offer"]["traffic_toman"]=0
        self.assertEqual(self.model(m)["offer"]["expected_unit_contribution_toman"],550)
        m["treatment_basis_points"]=0
        r=self.model(m)
        self.assertEqual(r["treatment"],0)
        self.assertEqual(r["expected_incremental_contribution_toman"],-120)
        self.assertFalse(r["comparison_available"])
        self.assertIsNone(r["break_even"])
        self.assertIsNone(r["precision"]["normal_95_half_width_bps"])
        m["hypothetical_population"]=None;m["proposal_id"]="not-created"
        r=self.model(m)
        self.assertEqual(r["population_basis"],"proposal_not_found")
        self.assertIsNone(r["population"])
        self.assertIsNone(r["expected_incremental_contribution_toman"])

    def boundary_models(self, cases):
        return self.php("""
$c=["instances"=>["alpha"=>[]]];
$models=growthEconomicValidate($c,(object)["format_version"=>1,"scenarios"=>json_decode(stream_get_contents(STDIN))]);
$catalogue=growthEconomicCatalogue([]);
echo growthJson(array_map(fn($m)=>growthEconomicModel($m,[],$catalogue,true),$models));
""",[dict(boundary_model(*v),id=f"synthetic-{i:05d}") for i,v in enumerate(cases)])

    def test_break_even_exact_boundaries(self):
        max_int=2**63-1
        cases=[
            # Independent review reproductions and just beyond the full boundary.
            (100,100,100,1400,0,0,0),
            (100,14,100,1400,0,0,0),
            (100,14,100,1400,0,0,1),
            (100,100,100,1400,0,0,1),
            # Signed maximum, equality at zero/full, and genuinely infeasible.
            (100,-100,-100,1400,0,0,0),
            (100,-100,-100,1400,0,0,1),
            (100,-100,0,0,0,0,0),
            (100,-100,0,0,0,0,1),
            (100,-100,-100,10000,0,0,0),
            (100,-100,-100,10000,0,0,1),
            # Zero-margin equality, positive and negative thresholds.
            (100,0,100,1400,14,0,0),
            (100,0,100,1400,14,0,1),
            (100,0,100,1400,15,0,0),
            (100,50,0,0,0,0,0),
            (100,50,100,10000,0,0,0),
            (0,100,100,1400,0,0,0),
            (100,None,100,1400,0,0,0),
            (100,100,None,1400,0,0,0),
            (100,100,100,None,0,0,0),
            (100,100,100,1400,None,0,0),
            (100,100,100,1400,0,None,0),
            (100,100,100,1400,0,0,None),
            # Full native integer domain: no arbitrary ceiling and no overflow
            # from wider products, exact full equality and one-toman deviation.
            (max_int,max_int,max_int,10000,max_int,max_int,0),
            (max_int,max_int,max_int,10000,max_int,max_int,1),
            (max_int,-max_int,-max_int,10000,max_int,max_int,1),
            (max_int,max_int,max_int,9999,max_int,max_int,0),
            (max_int,-max_int,-max_int,1,0,0,0),
            (max_int,0,-max_int,10000,0,max_int,0),
            (max_int,0,-max_int,10000,0,max_int,1),
        ]
        results=self.boundary_models(cases)
        self.assertEqual(results[0]["break_even"]["whole_conversions"],14)
        self.assertEqual(results[0]["break_even"]["conversion_bps"],1400)
        self.assertEqual(results[1]["break_even"]["whole_conversions"],100)
        self.assertEqual(results[1]["break_even"]["conversion_bps"],10000)
        self.assertEqual(results[1]["expected_incremental_contribution_toman"],0)
        self.assertEqual(results[2]["expected_incremental_contribution_toman"],-1)
        self.assertEqual(results[22]["expected_incremental_contribution_toman"],0)
        self.assertEqual(results[23]["expected_incremental_contribution_toman"],-1)
        self.assertEqual(results[24]["break_even"]["whole_conversions"],max_int-1)
        self.assert_boundary_oracle(cases,results)
        equal=boundary_model(100,100,100,1400,0,0,0)
        equal["offer"]["conversion_bps"]=1400
        r=self.model(equal)
        self.assertEqual(r["expected_treatment_conversions"],14)
        self.assertEqual(r["expected_ordinary_conversions_on_same_treatment_population"],14)
        self.assertEqual(r["expected_incremental_conversions"],0)
        self.assertEqual(r["expected_incremental_contribution_toman"],0)

    def assert_boundary_oracle(self,cases,results):
        # Python's independent unbounded integer arithmetic evaluates the
        # original scaled inequality, not a floating-point implementation.
        for v,r in zip(cases,results,strict=True):
            n,m,m0,bp,c0,c1,fixed=v
            with self.subTest(case=v):
                actual=r["break_even"]
                if n==0 or None in v:
                    self.assertIsNone(actual)
                    continue
                threshold=n*(bp*m0+10000*(c1-c0))+10000*fixed
                step=10000*m
                if step==0:
                    status="any_rate" if threshold<=0 else "unattainable"
                    count=None
                elif step>0:
                    status="any_rate" if threshold<=0 else "unattainable" if threshold>n*step else "attainable"
                    count=(threshold+step-1)//step if status=="attainable" else None
                else:
                    status="unattainable" if threshold>0 else "any_rate" if threshold<=n*step else "attainable"
                    count=threshold//step if status=="attainable" else None
                self.assertEqual(actual["status"],status)
                self.assertEqual(actual["whole_conversions"],count)
                if count is not None:
                    self.assertEqual(actual["direction"],"at_least" if step>0 else "at_most")
                    self.assertTrue(math.isclose(actual["conversion_bps"],threshold/(n*m),rel_tol=1e-14,abs_tol=1e-12))
                    self.assertGreaterEqual(count*step,threshold)
                    self.assertLess((count-1 if step>0 else count+1)*step,threshold)
                else:
                    self.assertIsNone(actual["direction"])
                    self.assertIsNone(actual["conversion_bps"])
                # Offer assumed 100%; compare exact signed difference, even
                # when large absolute contributions would cancel as floats.
                expected=n*step-threshold
                delta=r["expected_incremental_contribution_toman"]
                self.assertTrue(math.isclose(delta,expected/10000,rel_tol=1e-14,abs_tol=1e-12))
                self.assertEqual((delta>0)-(delta<0),(expected>0)-(expected<0))

    def test_break_even_integer_oracle(self):
        rng=random.Random(18)
        limit=2**63-1
        cases=[]
        for _ in range(180):
            cap=rng.choice([100,100000,limit])
            cases.append((rng.choice([1,100,limit,rng.randint(1,cap)]),
                          rng.randint(-cap,cap),rng.randint(-cap,cap),rng.randint(0,10000),
                          rng.randint(0,cap),rng.randint(0,cap),rng.randint(0,cap)))
        self.assert_boundary_oracle(cases,self.boundary_models(cases))

    def test_exact_product_sum_and_existing_cost_overflow(self):
        rng=random.Random(19)
        limit=2**63-1
        terms=[[[limit,limit,10000],[-limit,limit,10000],[1]],
               [[-limit,limit,10000],[limit,limit,10000],[-1]],
               [[10000],[-1]], [[-10000],[1]], [[1],[-1]]]
        for _ in range(150):
            terms.append([[rng.randint(-limit,limit) for _ in range(rng.randint(1,3))]
                          for _ in range(rng.randint(1,5))])
        result=self.php("echo growthJson(array_map('growthEconomicProductSum',json_decode(stream_get_contents(STDIN),true)));",terms)
        self.assertEqual(result,[str(sum(math.prod(t) for t in row)) for row in terms])
        m=boundary_model(100,100,100,1400,0,0,0)
        m["offer"]["provisioning_toman"]=limit
        m["offer"]["traffic_toman"]=1
        r=self.php("""
$c=["instances"=>["alpha"=>[]]];
$m=growthEconomicValidate($c,json_decode(stream_get_contents(STDIN)))[0];
try {growthEconomicModel($m,[],growthEconomicCatalogue([]),true);echo growthJson(null);}
catch (RuntimeException $e) {echo growthJson($e->getMessage());}
""",dict(format_version=1,scenarios=[m]))
        self.assertEqual(r,"aggregate_integer_overflow")

    def test_projection_capacity_funding_and_precision_oracle(self):
        models=capacity_projection_models()
        rng=random.Random(20261208)
        limit=2**63-1
        for i in range(240):
            n=rng.choice([0,1,2**53-1,2**53,2**53+1,limit,rng.randint(0,limit),None])
            m=example_model()
            m.update(id=f"synthetic-projection-{i:05d}",hypothetical_population=n,
                     treatment_basis_points=rng.choice([0,1,5000,9999,10000,rng.randint(0,10000),None]),
                     capacity_conversions=rng.choice([0,limit,rng.randint(0,limit),None]),
                     fixed_incremental_toman=rng.choice([0,limit,rng.randint(0,limit),None]))
            for arm in ("ordinary","offer"):
                margin=rng.randint(-limit,limit)
                m[arm].update(payable_toman=max(margin,0),refund_toman=0,
                              provisioning_toman=max(-margin,0),traffic_toman=0,payment_fees_toman=0,
                              support_toman=0,other_toman=0,per_assigned_toman=rng.choice([0,limit,rng.randint(0,limit),None]),
                              conversion_bps=rng.choice([0,1,5000,9999,10000,rng.randint(0,10000),None]),
                              new_cash_toman=rng.choice([0,1,10000,limit,rng.randint(0,limit),None]),
                              wallet_debit_toman=rng.choice([0,1,10000,limit,rng.randint(0,limit),None]))
            models.append(m)
        results=self.php("""
$c=["instances"=>["alpha"=>[]]];
$models=growthEconomicValidate($c,(object)["format_version"=>1,"scenarios"=>json_decode(stream_get_contents(STDIN))]);
echo growthJson(array_map(fn($m)=>growthEconomicModel($m,[],growthEconomicCatalogue([]),true),$models));
""",models)
        by_id={r["id"]:r for r in results}
        self.assertEqual(len(by_id),len(models))
        for m in models:
            with self.subTest(model=m["id"]):
                assert_projection_model(m,by_id[m["id"]])

    def test_scaled_estimate_native_integer_boundaries(self):
        limit=2**63-1
        terms=[None,[[0]],[[limit,10000]],[[limit,10000],[10000]],
               [[-limit,10000],[-10000]], [[-limit,10000],[-20000]],
               [[limit,10000],[-1]], [[-limit,10000],[1]], [[-1]],[[1]],
               [[2**53+1,10000]],[[2**53+1,10000],[1]],[[limit,limit,9999]]]
        values=self.php("echo growthJson(array_map('growthEconomicEstimate',json_decode(stream_get_contents(STDIN),true)));",terms)
        for t,v in zip(terms,values,strict=True):
            assert_scaled_projection(v,None if t is None else sum(math.prod(f) for f in t),t)

    def test_heterogeneous_rate_break_even_exact_boundary(self):
        rng=random.Random(51);cases=[]
        for _ in range(250):
            t=rng.randint(-10**18,10**18);m=rng.randint(-10**15,10**15)
            cases.append((t,m))
        cases.extend([(0,0),(1,0),(-1,0),(10000,1),(1,1),(10001,1),(-9999,-1),(-10000,-1)])
        out=self.php("""
        $cases=json_decode(stream_get_contents(STDIN),true);
        echo growthJson(array_map(static fn($c)=>growthEconomicExpectedRateBreakEven([[$c[0]]],[[$c[1]]]),$cases));
        """,cases)
        for (t,m),r in zip(cases,out,strict=True):
            if t<=0 and t-10000*m<=0:
                self.assertEqual(r["status"],"any_rate")
            elif t>0 and t-10000*m>0:
                self.assertEqual(r["status"],"unattainable")
            else:
                self.assertEqual(r["status"],"attainable")
                b=r["feasible_integer_bps"];self.assertLessEqual(t-b*m,0)
                if m>0:
                    self.assertEqual(r["direction"],"at_least")
                    self.assertGreater(t-(b-1)*m,0)
                else:
                    self.assertEqual(r["direction"],"at_most")
                    self.assertGreater(t-(b+1)*m,0)

    def test_invalid_shapes_and_extreme_domains(self):
        m=example_model()
        variants=[]
        for key,val in (("treatment_basis_points",10001),("fixed_incremental_toman",-1),
                        ("hypothetical_population","1000"),("route",""),("target_half_width_bps",0),
                        ("unknown_field",0),("proposal_id","p"),("observation_days",0),("quote_observed_at",-1),("offer_discount_cap_toman",-1)):
            variants.append(dict(m,**{key:val}))
        for key,val in (("conversion_bps",False),("refund_toman",1001),("traffic_toman",1.5),
                        ("misspelled_cost",0)):
            variants.append(dict(m,ordinary=dict(m["ordinary"],**{key:val})))
        variants.append(dict(m,ordinary=[]))
        result=self.php("""
$c=["instances"=>["alpha"=>[]]];$out=[];
foreach(json_decode(stream_get_contents(STDIN)) as $m) {
 try{growthEconomicValidate($c,(object)["format_version"=>1,"scenarios"=>[$m]]);$out[]=false;}
 catch(RuntimeException $e){$out[]=true;}
}
echo growthJson($out);
""",variants)
        self.assertTrue(all(result))
        max_int=2**63-1
        m["hypothetical_population"]=max_int;m["treatment_basis_points"]=10000
        r=self.model(m)
        self.assertEqual(r["treatment"],max_int)
        self.assertEqual(r["control"],0)
        self.assertFalse(r["comparison_available"])
        m["treatment_basis_points"]=5000;m["hypothetical_population"]=1000
        m["offer"]["conversion_bps"]=10000
        r=self.model(m)
        self.assertIsNone(r["precision"]["normal_95_half_width_bps"])
        self.assertIsNone(r["precision"]["approx_total_for_target_half_width"])

if __name__=="__main__":
    unittest.main()
