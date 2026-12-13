"""Semantic query, aggregation and observed sequence invariants without DB I/O."""
from collections import Counter
from datetime import datetime, timezone
import hashlib
import json
import math
from pathlib import Path
import statistics
import subprocess
import unittest
from zoneinfo import ZoneInfo

ROOT = Path(__file__).resolve().parents[1]
DAY = 86400
BASE = 1796000000
PURCHASE_DATASETS={"purchase_events","purchase_sequences"}
OPERATIONAL_DATASETS={"checkout_intents","payment_attempts","service_operations","promotion_redemptions"}

def php(code, value):
    return json.loads(subprocess.run(
        ["php", "-r", "require 'src/application.php';require 'src/analytics_native.php';"+code],
        cwd=ROOT, input=json.dumps(value), text=True, capture_output=True,
        check=True, timeout=20).stdout)

def run(q, facts=(), uncertainty=(), cutoff=BASE+400*DAY):
    return php("""
        $v=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
        try {
            $q=growthAnalyticsInput(json_encode((object)$v['query'],JSON_THROW_ON_ERROR));$s=growthAnalyticsInit($q);
            foreach ($v['facts'] as $r) {
                if ($s['operational']) {growthAnalyticsObserveOperational($s,$r,$v['cutoff']);continue;}
                $ts=$r['ts'];$f=['request_at'=>$ts,'date_status'=>$ts===null?'undated':($ts>$v['cutoff']?'future':'dated'),
                    'event_id'=>$r['id'],'source_kind'=>$r['source']??'checkout','route'=>$r['route']??'buy',
                    'owner_status'=>$r['owner']??'current','plan_id'=>$r['plan']??null,'server_id'=>$r['server']??null,
                    'net_toman'=>$r['net'],'gross_toman'=>null,'refund_toman'=>null,
                    'aggregation_quantity'=>array_key_exists('quantity',$r)?$r['quantity']:1,'quote_evidence'=>'fixture','quantity_evidence'=>'fixture',
                    'promotion_split_evidence'=>'fixture','units'=>['purchased_volume_bytes'=>growthPurchaseUnit(
                        isset($r['bytes'])?'finite':'unknown',$r['bytes']??null,array_key_exists('quantity',$r)?$r['quantity']:1)]];
                growthAnalyticsObserve($s,['registered_at'=>$r['registered']??1],$f,$r['customer'],$v['cutoff']);
            }
            foreach ($v['uncertainty'] as $r) growthAnalyticsUncertainty($s,$r,$v['cutoff']);
            echo growthJson(['ok'=>true,'result'=>growthAnalyticsFinish($s)]);
        } catch(Throwable $e) {echo growthJson(['ok'=>false,'error'=>$e->getMessage()]);}
    """, dict(query=q, facts=facts, uncertainty=uncertainty, cutoff=cutoff))

def query(dataset="purchase_events", mode="aggregate", **kwargs):
    return dict(dataset=dataset, mode=mode, start=BASE, end_exclusive=BASE+100*DAY, **kwargs)

def fact(id_, ts, net, customer=1, **kw):
    return dict(id=id_, ts=ts, net=net, customer=customer, **kw)

class AnalyticsTests(unittest.TestCase):
    def test_schema_and_validation(self):
        c=php("echo growthJson(growthApiCommands()['analytics']);", {})
        self.assertEqual(c['authorization'],'read')
        self.assertEqual(set(c['datasets']),PURCHASE_DATASETS|OPERATIONAL_DATASETS)
        for mode in ('aggregate','rows'):
            for dataset in c['datasets']:
                self.assertTrue(run(query(dataset,mode))['ok'])
        base=query()
        for patch in [
            {'dataset':'raw_sql'},{'sql':'SELECT 1'},{'mode':'rows','metrics':['net_toman']},
            {'group_by':['unknown']},{'group_by':['hour','hour']},{'metrics':[]},
            {'metrics':['mean_gap_seconds']},{'timezone':'not-a-timezone'},{'timezone':None},
            {'start':0},{'end_exclusive':BASE},{'limit':0},{'limit':True},
            {'filters':{'customer_id':['1']}},{'filters':{'hour':[24]}},
            {'ranges':{'hour':{'min':3,'max':2}}},{'ranges':{'hour':{'min':-1}}},
            {'ranges':{'hour':{}}},{'sequence_basis':'subscription'},
            {'page_bytes':0},{'page_bytes':True},{'page_bytes':1.5},
            {'expected_result_sha256':'invalid'},{'query_echo':'invalid'},
        ]:
            with self.subTest(patch=patch):
                self.assertFalse(run(dict(base,**patch))['ok'])
    def test_progressive_discovery(self):
        def discover(focus):
            return php("""
                $f=json_decode(stream_get_contents(STDIN),false,512,JSON_THROW_ON_ERROR);
                try {
                    $c=growthApiCapabilities(['instances'=>[]],$f);
                    $a=$c['commands']['analytics']??[];
                    foreach ($a['examples']??[] as $example)
                        growthAnalyticsInput(growthJson($example['query']));
                    echo growthJson(['ok'=>true,'result'=>$c]);
                } catch (Throwable $e) {echo growthJson(['ok'=>false,'error'=>$e->getMessage()]);}
            """,focus)
        full=discover({"command":"analytics"})["result"]["commands"]["analytics"]
        index=discover({"command":"analytics","index":True})["result"]["commands"]["analytics"]
        self.assertNotIn("json_schema",index["parameters"]["query"])
        self.assertEqual(set(index["datasets"]),set(full["datasets"]))
        self.assertLess(len(json.dumps(index)),len(json.dumps(full)))
        for dataset,definitions in full["datasets"].items():
            for mode in ("aggregate","rows"):
                focus={"command":"analytics","dataset":dataset,"mode":mode}
                cmd=discover(focus)["result"]["commands"]["analytics"]
                self.assertEqual(set(cmd["datasets"]),{dataset})
                forms=cmd["parameters"]["query"]["json_schema"]["oneOf"]
                self.assertEqual(len(forms),1)
                self.assertEqual(forms[0]["properties"]["dataset"]["enum"],[dataset])
                self.assertEqual(forms[0]["properties"]["mode"]["enum"],[mode])
                self.assertIn("result_fragment",cmd["examples"][dataset])
                self.assertLess(len(json.dumps(cmd)),len(json.dumps(full)))
            metric="net_toman" if dataset in PURCHASE_DATASETS else "records"
            f={"command":"analytics","dataset":dataset,"mode":"aggregate","metrics":[metric]}
            cmd=discover(f)["result"]["commands"]["analytics"]
            self.assertEqual(set(cmd["datasets"][dataset]["metrics"]),{metric})
            self.assertEqual(set(cmd["result_contract"]["metric_outputs"]),{metric})
            self.assertEqual(set(cmd["parameters"]["query"]["json_schema"]["oneOf"][0]["properties"]["metrics"]["items"]["enum"]),set(definitions["metrics"]))
            self.assertNotIn("unit_metric_output",cmd["result_contract"])
        for bad in ({"command":"analytics","mode":"rows"},
                    {"command":"analytics","index":True,"dataset":"purchase_events"},
                    {"command":"analytics","dataset":"purchase_events","metrics":["unknown"]},
                    {"command":"analytics","dataset":"purchase_events","mode":"rows","metrics":["net_toman"]},
                    {"command":"customer","dataset":"purchase_events"}):
            self.assertFalse(discover(bad)["ok"],bad)

    def test_coverage_discovery_matches_results(self):
        full=php("echo growthJson(growthApiCommands()['analytics']['result_contract']['coverage']);", {})
        api=php("echo growthJson(growthApiOpenApi()['x-ach-crm-commands']['analytics']['result_contract']['coverage']);", {})
        self.assertEqual(full,api)
        for dataset in ("purchase_events","purchase_sequences"):
            for mode in ("aggregate","rows"):
                with self.subTest(dataset=dataset,mode=mode):
                    focus={"command":"analytics","dataset":dataset,"mode":mode}
                    contract=php("""
                        $f=json_decode(stream_get_contents(STDIN),false,512,JSON_THROW_ON_ERROR);
                        echo growthJson(growthApiCapabilities(['instances'=>[]],$f)['commands']['analytics']['result_contract']['coverage']);
                    """,focus)
                    self.assertEqual(contract,full)
                    fields=contract["fields"]
                    result=run(query(dataset,mode))["result"]["coverage"]
                    self.assertEqual(set(result),{k for k,v in fields.items() if dataset in v.get("returned_for",v["datasets"])})
                    for name,value in result.items():
                        spec=fields[name]
                        self.assertTrue(spec["description"])
                        if value is None:
                            self.assertTrue(spec["nullable"])
                        else:
                            self.assertIs(type(value),{"integer":int,"boolean":bool}[spec["type"]])
                            if spec["type"]=="integer":
                                self.assertGreaterEqual(value,spec["minimum"])
                        if dataset not in spec["datasets"]:
                            self.assertEqual(value,0)
                    self.assertIn("future_uncertainty",fields)
                    self.assertEqual(fields["sequence_population_complete"]["datasets"],["purchase_sequences"])
                    self.assertTrue(fields["sequence_population_complete"]["nullable"])
                    for field in ("sequence_ineligible_owner_or_date","sequence_outside_basis",
                                  "sequence_ambiguous_timestamp_events","sequence_no_observed_predecessor"):
                        self.assertEqual(fields[field]["datasets"],["purchase_sequences"])
                        self.assertEqual(set(fields[field]["returned_for"]),{"purchase_events","purchase_sequences"})

    def test_operational_records_share_paging_and_typed_coverage(self):
        q=query("payment_attempts",group_by=["stage"],metrics=["records","distinct_known_accounts"])
        def attempt(id_,ts,uid,stage="done"):
            return dict(event_id=id_,request_at=ts,customer_id=uid,route="wallet_topup",
                stage=stage,provider="bank_transfer",pay_row_id=id_,operation_id=None,plan_id=None,
                server_id=None,current_uid_present=int(uid is not None),pending_payment=int(stage=="pending"),
                wallet_credit_reference=0,linked_operation=0,invoice_stage="pending",linked_service_stage=None,
                operation_uid_matches=None,funding_result=None,record_updated_at=ts,
                payment_observation='waiting_recorded' if stage=='pending' else 'closed')
        f=[attempt(1,BASE+1,7),attempt(2,BASE+2,7,"pending"),attempt(3,BASE+3,None),
           attempt(4,0,7),attempt(5,BASE+200*DAY,7)]
        r=run(q,f,cutoff=BASE+110*DAY)["result"]
        self.assertEqual(r["coverage"],dict(retained_records_scanned=5,retained_records_in_window=3,
            undated_records=1,future_records=1,record_date_coverage_complete=False,historical_event_population_complete=None))
        self.assertEqual(r["matched_observations"],3)
        self.assertEqual(r["page"]["rows"],[
            dict(dimensions=dict(stage="done"),metrics=dict(records=2,distinct_known_accounts=dict(observed=1,exact=None))),
            dict(dimensions=dict(stage="pending"),metrics=dict(records=1,distinct_known_accounts=dict(observed=1,exact=None)))])
        for i in range(2):
            page=run(dict(q,limit=1,offset=i,expected_result_sha256=r["result_sha256"]),f,cutoff=BASE+110*DAY)["result"]
            self.assertEqual(page["page"]["rows"],[r["page"]["rows"][i]])
            self.assertEqual(page["result_sha256"],r["result_sha256"])
        x=run(query("payment_attempts","rows",fields=["event_id","customer_id","linked_operation"],
                    filters={"customer_id":[None]}),f,cutoff=BASE+110*DAY)["result"]
        self.assertEqual(x["page"]["rows"],[dict(event_id=3,customer_id=None,linked_operation=0)])
        self.assertFalse(run(dict(q,metrics=["net_toman"]),f)["ok"])
        self.assertFalse(run(dict(q,filters={"stage":["fabricated"]}),f)["ok"])
        self.assertIsNone(run(dict(q,expected_result_sha256="0"*64),f,cutoff=BASE+110*DAY)["result"]["page"])
        for dataset in OPERATIONAL_DATASETS:
            result=run(query(dataset))["result"]
            self.assertEqual(result["page"]["rows"],[dict(dimensions={},metrics=dict(records=0))])
            self.assertTrue(result["coverage"]["record_date_coverage_complete"])
            self.assertIsNone(result["coverage"]["historical_event_population_complete"])

    def test_comparable_driver_windows_rank_totals_unknown_and_pages(self):
        facts=[fact(1,BASE-50,100,plan=7),fact(2,BASE-40,80,plan=8),
            fact(3,BASE+10,300,plan=7),fact(4,BASE+20,20,plan=9),
            fact(5,BASE-500,900,plan=10)]
        q=dict(dataset="purchase_events",mode="aggregate",start=BASE,end_exclusive=BASE+100,
            compare_to=dict(start=BASE-100,end_exclusive=BASE,rank_by="net_toman"),
            group_by=["plan_id"],metrics=["positive_events","net_toman","distinct_known_accounts"])
        result=run(q,facts,[dict(reason="unknown_native_sale",ts=BASE-30)])["result"]
        self.assertEqual(result["comparison"]["additive_totals"]["net_toman"],
            dict(current=320,previous=180,absolute=140,relative=140/180))
        self.assertTrue(result["coverage"]["financial_date_coverage_complete"])
        self.assertFalse(result["comparison"]["previous_coverage"]["financial_date_coverage_complete"])
        self.assertTrue(result["comparison"]["equal_elapsed_duration"])
        self.assertFalse(result["comparison"]["overlapping_windows"])
        rows=result["page"]["rows"]
        self.assertEqual([r["dimensions"]["plan_id"] for r in rows],[7,8,9])
        self.assertEqual([r["change"]["net_toman"]["absolute"] for r in rows],[200,-80,20])
        self.assertIsNone(rows[2]["change"]["net_toman"]["relative"])
        self.assertEqual(rows[0]["change"]["distinct_known_accounts"],{"observed":{"absolute":0,"relative":0.0},"exact":{"absolute":None,"relative":None}})
        self.assertNotIn("distinct_known_accounts",result["comparison"]["additive_totals"])
        for i,row in enumerate(rows):
            page=run(dict(q,limit=1,offset=i,expected_result_sha256=result["result_sha256"]),
                     facts,[dict(reason="unknown_native_sale",ts=BASE-30)])["result"]
            self.assertEqual(page["page"]["rows"],[row])
        a=run(dict(q,compare_to=dict(start=BASE,end_exclusive=BASE+100)),facts)["result"]
        self.assertTrue(a["comparison"]["overlapping_windows"])
        self.assertIsNone(a["page"]["rows"][0]["change"]["net_toman"]["contribution_to_total_change"])
        self.assertFalse(run(dict(q,compare_to=dict(start=BASE-100,end_exclusive=BASE,rank_by="distinct_known_accounts")),facts)["ok"])
        ranked=run(dict(q,compare_to=dict(start=BASE-100,end_exclusive=BASE,rank_by="distinct_known_accounts.observed")),facts)["result"]
        self.assertEqual([r["dimensions"]["plan_id"] for r in ranked["page"]["rows"]],[8,9,7])
        self.assertEqual(ranked["page"]["rows"][0]["change"]["distinct_known_accounts"]["observed"],{"absolute":-1,"relative":-1})
        self.assertFalse(run(dict(q,compare_to=dict(start=BASE-100,end_exclusive=BASE,rank_by="retained_units.known")),facts)["ok"])

    def test_declining_totals_preserve_zero_change_page_identity(self):
        # A zero group delta divided by a negative total delta used to
        # serialize as -0. Associative child decoding turns -0 into 0,
        # so the parent must see identical canonical bytes and digest.
        facts=[fact(1,BASE-50,100,plan=7,bytes=10),
               fact(2,BASE-40,300,plan=8,bytes=30),
               fact(3,BASE-30,100,plan=8,bytes=10),
               fact(4,BASE+10,100,plan=7,bytes=10),
               fact(5,BASE+20,100,plan=8,bytes=10)]
        q=dict(dataset="purchase_events",mode="aggregate",start=BASE,end_exclusive=BASE+100,
            compare_to=dict(start=BASE-100,end_exclusive=BASE,rank_by="net_toman"),
            group_by=["plan_id"],metrics=["positive_events","net_toman","retained_units","purchased_volume_bytes"])
        result=run(q,facts)["result"]
        unchanged=next(r for r in result["page"]["rows"] if r["dimensions"]["plan_id"]==7)
        for metric in ("positive_events","net_toman"):
            self.assertLess(result["comparison"]["additive_totals"][metric]["absolute"],0)
            self.assertEqual(unchanged["change"][metric]["contribution_to_total_change"],0)
        self.assertEqual(unchanged["change"]["retained_units"]["known"]["contribution_to_total_change"],0)
        self.assertEqual(unchanged["change"]["purchased_volume_bytes"]["finite_total"]["contribution_to_total_change"],0)
        def verify(page):
            actual=php("""
                $p=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
                foreach ($p['rows'] as &$row) {
                    $row['dimensions']=(object)$row['dimensions'];
                    $row['change']=(object)$row['change'];
                }
                unset($row);
                $encoded=growthJson($p['rows']);
                echo growthJson(['bytes'=>strlen($encoded),'sha256'=>hash('sha256',$encoded)]);
            """,page)
            self.assertEqual(actual["bytes"],page["rows_json_bytes"])
            self.assertEqual(actual["sha256"],page["rows_sha256"])
        verify(result["page"])
        for offset,row in enumerate(result["page"]["rows"]):
            page=run(dict(q,limit=1,offset=offset,expected_result_sha256=result["result_sha256"]),facts)["result"]["page"]
            self.assertEqual(page["rows"],[row]);verify(page)
        # The scalar component's internal sentinel must not use a
        # deprecated null array offset on PHP 8.5.
        registry=php("""
            set_error_handler(static function($level,$message){throw new RuntimeException($message);},E_DEPRECATED);
            echo growthJson(growthAnalyticsComparisonComponents(['positive_events','mean_gap_seconds']));
        """,{})
        self.assertIsNone(registry["positive_events"]["component"])
        self.assertIsNone(registry["mean_gap_seconds"]["component"])

    def test_component_comparisons_preserve_exact_wide_and_partial_values(self):
        wide=9223372036854775807
        f=[fact(1,BASE-50,100,7,plan=1,bytes=1),
           fact(2,BASE+10,100,7,plan=1,bytes=wide,quantity=3),
           fact(3,BASE+20,100,7,plan=2,bytes=wide,quantity=3),
           fact(4,BASE+30,100,8,plan=2,bytes=1),
           fact(5,BASE-40,100,9,plan=3,bytes=wide,quantity=3),
           fact(6,BASE+40,100,7,plan=4,quantity=None)]
        q=dict(dataset="purchase_events",mode="aggregate",start=BASE,end_exclusive=BASE+100,
            compare_to=dict(start=BASE-100,end_exclusive=BASE,rank_by="purchased_volume_bytes.finite_total"),
            group_by=["plan_id"],metrics=["distinct_known_accounts","retained_units","purchased_volume_bytes"])
        r=run(q,f)["result"]
        rows=r["page"]["rows"]
        # Wide deltas separated by one integer must never tie by float rounding.
        self.assertEqual([x["dimensions"]["plan_id"] for x in rows],[2,3,1,4])
        v="purchased_volume_bytes"
        self.assertEqual([int(x["change"][v]["finite_total"]["absolute"]) for x in rows],[wide*3+1,-wide*3,wide*3-1,0])
        totals=r["comparison"]["additive_totals"]
        self.assertEqual(int(totals[v]["finite_total"]["absolute"]),wide*3)
        self.assertIsNone(totals[v]["exact_finite_total"]["absolute"])
        self.assertIsNone(rows[-1]["change"][v]["exact_finite_total"]["absolute"])
        self.assertIsNone(rows[0]["change"][v]["finite_total"]["relative"])
        self.assertEqual(rows[-1]["change"]["retained_units"]["unknown_quantity_events"]["absolute"],1)
        self.assertNotIn("distinct_known_accounts",totals)
        self.assertEqual(sum(x["change"]["distinct_known_accounts"]["observed"]["absolute"] for x in rows),2)
        for i,row in enumerate(rows):
            page=run(dict(q,limit=1,offset=i,expected_result_sha256=r["result_sha256"]),f)["result"]
            self.assertEqual(page["page"]["rows"],[row])
        rank_exact=run(dict(q,compare_to=dict(q["compare_to"],rank_by=v+".exact_finite_total")),f)["result"]
        self.assertEqual(rank_exact["page"]["rows"][-1]["dimensions"]["plan_id"],4)
        self.assertIsNone(rank_exact["page"]["rows"][-1]["change"][v]["exact_finite_total"]["absolute"])
        self.assertIsNone(rank_exact["page"]["rows"][-1]["change"][v]["exact_finite_total"]["contribution_to_total_change"])
        # Non-additive counts for overlapping account groups are not a total.
        union=run(dict(q,group_by=[],compare_to=dict(q["compare_to"],rank_by="distinct_known_accounts.observed")),f)["result"]
        self.assertEqual(union["page"]["rows"][0]["change"]["distinct_known_accounts"]["observed"]["absolute"],0)

    def test_sequence_statistical_change_is_not_additive(self):
        f=[fact(1,BASE-80,10),fact(2,BASE-60,20),fact(3,BASE-30,40),
           fact(4,BASE+10,80),fact(5,BASE+60,100)]
        q=dict(dataset="purchase_sequences",mode="aggregate",start=BASE,end_exclusive=BASE+100,
            compare_to=dict(start=BASE-100,end_exclusive=BASE,rank_by="mean_gap_seconds"),
            metrics=["mean_gap_seconds","gap_net_pearson"])
        r=run(q,list(reversed(f)))["result"];row=r["page"]["rows"][0]
        self.assertEqual(row["change"]["mean_gap_seconds"]["absolute"],20)
        self.assertEqual(row["change"]["mean_gap_seconds"]["relative"],0.8)
        self.assertIsNone(row["change"]["gap_net_pearson"]["relative"])
        self.assertNotIn("contribution_to_total_change",row["change"]["mean_gap_seconds"])
        self.assertEqual(r["comparison"]["additive_totals"],{})

    def test_future_uncertainty_preserves_historical_coverage_and_digest(self):
        for dataset in ("purchase_events","purchase_sequences"):
            for reason in ("unknown_native_sale",):
                with self.subTest(dataset=dataset,reason=reason):
                    q=dict(dataset=dataset,mode="aggregate",start=100,end_exclusive=200)
                    f=[fact(1,150,60),fact(2,120,40)]
                    a=run(q,f,[dict(reason=reason,ts=250)],cutoff=300)["result"]
                    b=run(q,f,[dict(reason=reason,ts=350)],cutoff=300)["result"]
                    self.assertEqual(a["coverage"]["future_uncertainty"],0)
                    self.assertEqual(b["coverage"]["future_uncertainty"],1)
                    self.assertEqual(dict(a["coverage"],future_uncertainty=1),b["coverage"])
                    self.assertTrue(b["coverage"]["financial_date_coverage_complete"])
                    self.assertEqual(b["coverage"]["uncertain_sales_before_end"],0)
                    self.assertEqual(a["page"],b["page"])
                    self.assertNotEqual(a["result_sha256"],b["result_sha256"])
                    c=run(q,f,[dict(reason=reason,ts=150)],cutoff=300)["result"]
                    self.assertFalse(c["coverage"]["financial_date_coverage_complete"])
                    self.assertEqual(c["coverage"][reason+"_in_window"],1)
                    self.assertEqual(c["coverage"]["uncertain_sales_before_end"],1)
                    self.assertEqual(c["coverage"]["future_uncertainty"],0)

    def test_metric_selection_has_no_unrequested_state_or_cap(self):
        f=[fact(i,BASE+i,100,i,plan=7,bytes=100) for i in range(1,5)]
        full=run(query(metrics=["positive_events","net_toman","retained_units","distinct_known_accounts","purchased_volume_bytes"]),f)["result"]
        expected=full["page"]["rows"][0]["metrics"]
        for metric,value in expected.items():
            a=run(query(metrics=[metric],limit=9223372036854775807),f)["result"]
            self.assertEqual(a["page"]["rows"][0]["metrics"],{metric:value})
        q=query(metrics=["net_toman"],filters={"customer_id":list(range(1,2001))},limit=1000000)
        self.assertEqual(run(q,f)["result"]["matched_observations"],4)
        # No group-owner set or quantity/unit state for a scalar metric.
        state=php("""
            $q=growthAnalyticsInput(stream_get_contents(STDIN));$s=growthAnalyticsInit($q);
            echo growthJson($s['group_template']);
        """,query(metrics=["net_toman"]))
        self.assertEqual(state,{"retained_positive_service_net_toman":0,"units":[]})
    def test_time_filter_and_paging(self):
        start=int(datetime(2026,1,1,tzinfo=timezone.utc).timestamp())
        f=[fact(1,start+23*3600,90,2,plan=7,bytes=100),
           fact(2,start,10,1,plan=7,bytes=20),fact(3,start-1,99,1),
           fact(4,start+DAY,800,1)]
        q=dict(dataset='purchase_events',mode='aggregate',start=start,end_exclusive=start+DAY,
               timezone='Asia/Tehran',group_by=['day','iso_weekday','hour'],
               metrics=['positive_events','net_toman','purchased_volume_bytes','distinct_known_accounts'])
        full=run(q,f)['result']
        expected={}
        for x in f[:2]:
            t=datetime.fromtimestamp(x['ts'],ZoneInfo('Asia/Tehran'))
            expected[(t.strftime('%Y-%m-%d'),t.isoweekday(),t.hour)]=x['net']
        rows=full['page']['rows']
        self.assertEqual({tuple(r['dimensions'].values()):r['metrics']['net_toman'] for r in rows},expected)
        self.assertEqual(sum(r['metrics']['purchased_volume_bytes']['exact_finite_total'] for r in rows),120)
        for r in rows:self.assertEqual(r['metrics']['distinct_known_accounts']['exact'],1)
        pages=[run(dict(q,limit=1,offset=i),f)['result'] for i in range(2)]
        self.assertEqual(pages[0]['page']['next_offset'],1)
        self.assertIsNone(pages[1]['page']['next_offset'])
        self.assertEqual([r['page']['rows'][0] for r in pages],rows)
        self.assertTrue(all(x['result_sha256']==full['result_sha256'] for x in pages))
        self.assertNotEqual(run(q,[dict(f[0],net=91),*f[1:]])['result']['result_sha256'],full['result_sha256'])
        self.assertEqual(run(dict(q,filters={'plan_id':[7]},ranges={'net_toman':{'min':50}}),f)['result']['matched_observations'],1)
    def test_byte_pages_and_guarded_continuation(self):
        facts=[fact(i,BASE+i,10**(i%6),i,plan=i) for i in range(1,13)]
        for mode in ('rows','aggregate'):
            q=query(mode=mode,**({'fields':['customer_id','net_toman','plan_id']} if mode=='rows'
                                 else {'group_by':['plan_id'],'metrics':['positive_events','net_toman']}))
            full=run(q,facts)['result']
            expected=full['page']['rows'];digest=full['result_sha256']
            for budget in (1,70,150,500):
                seen=[];offset=0
                while offset is not None:
                    result=run(dict(q,offset=offset,page_bytes=budget,limit=10,
                                    expected_result_sha256=digest,query_echo='compact'),facts)['result']
                    page=result['page'];self.assertIsNotNone(page)
                    self.assertEqual(result['result_sha256'],digest)
                    self.assertEqual(page['offset'],len(seen))
                    self.assertEqual(page['returned'],len(page['rows']))
                    raw=json.dumps(page['rows'],ensure_ascii=False,separators=(',',':')).encode()
                    self.assertEqual(page['rows_json_bytes'],len(raw))
                    self.assertEqual(page['rows_sha256'],hashlib.sha256(raw).hexdigest())
                    self.assertEqual(page['row_exceeds_byte_budget'],len(raw)>budget)
                    if len(raw)>budget:self.assertEqual(page['returned'],1)
                    seen.extend(page['rows']);offset=page['next_offset']
                    if offset is not None:self.assertEqual(offset,len(seen))
                self.assertEqual(seen,expected)
            drift=run(dict(q,expected_result_sha256=digest),[dict(facts[0],net=999),*facts[1:]])['result']
            self.assertNotEqual(drift['result_sha256'],digest)
            self.assertIsNone(drift['page'])
            beyond=run(dict(q,offset=999,page_bytes=2,expected_result_sha256=digest),facts)['result']['page']
            self.assertEqual(beyond['rows'],[]);self.assertIsNone(beyond['next_offset'])
            self.assertEqual(beyond['rows_json_bytes'],2)
    def test_uncertainty_and_empty(self):
        f=[fact(1,BASE,60,plan=None),fact(2,None,20),fact(3,BASE+401*DAY,10)]
        u=[dict(reason='unknown_native_sale',ts=BASE)]
        q=query(metrics=['positive_events','net_toman','distinct_known_accounts','purchased_volume_bytes'])
        a=run(q,f,u)['result'];m=a['page']['rows'][0]['metrics']
        self.assertEqual(m['net_toman'],60);self.assertEqual(m['positive_events'],1)
        self.assertIsNone(m['distinct_known_accounts']['exact'])
        self.assertIsNone(m['purchased_volume_bytes']['exact_finite_total'])
        self.assertFalse(a['coverage']['financial_date_coverage_complete'])
        self.assertEqual(a['coverage']['undated_positive_events'],1)
        self.assertEqual(a['coverage']['future_positive_events'],1)
        self.assertEqual(a['coverage']['unknown_native_sale_in_window'],1)
        empty=run(q,[])['result']['page']['rows'][0]
        self.assertEqual(empty['dimensions'],{});self.assertEqual(empty['metrics']['positive_events'],0)
        self.assertEqual(empty['metrics']['distinct_known_accounts']['exact'],0)
        self.assertEqual(run(query(group_by=['plan_id']),[])['result']['page']['rows'],[])
        self.assertEqual(run(query(filters={'plan_id':[None]}),f)['result']['matched_observations'],1)
    def test_sequences_and_pair_filters(self):
        # Ordered by customer and descending date (the exact native contract).
        f=[fact(1,BASE+70*DAY,300,1,plan=9),fact(2,BASE+40*DAY,200,1,plan=8),
           fact(3,BASE+30*DAY,40,1,route='volume',plan=8),fact(4,BASE+20*DAY,100,1,plan=7),
           fact(5,BASE-10*DAY,70,1,plan=6),
           fact(6,BASE+70*DAY,200,2,plan=8),fact(7,BASE+40*DAY,150,2,plan=7),
           fact(8,BASE+40*DAY,160,2,plan=9),fact(9,BASE+5*DAY,100,2,plan=6),
           fact(10,BASE+60*DAY,500,3,plan=8,owner='different_native_owner'),
           fact(11,BASE+5*DAY,100,3,plan=7)]
        q=query('purchase_sequences','rows',sequence_basis='subscription',
                fields=['customer_id','plan_id','previous_plan_id','gap_seconds','net_toman','previous_net_toman'])
        a=run(q,f)['result'];rows=a['page']['rows']
        self.assertEqual([(r['previous_plan_id'],r['plan_id'],r['gap_seconds'],r['net_toman']) for r in rows],
                         [(8,9,30*DAY,300),(7,8,20*DAY,200),(6,7,30*DAY,100)])
        self.assertEqual(a['coverage']['sequence_ambiguous_timestamp_events'],3)
        self.assertEqual(a['coverage']['sequence_ineligible_owner_or_date'],1)
        self.assertEqual(a['coverage']['sequence_outside_basis'],1)
        self.assertEqual(a['coverage']['sequence_no_observed_predecessor'],2)
        grouped=run(query('purchase_sequences',sequence_basis='subscription',
                          group_by=['previous_plan_id','plan_id']),f)['result']
        self.assertEqual(sum(x['metrics']['positive_events'] for x in grouped['page']['rows']),3)
        stat=run(query('purchase_sequences',sequence_basis='subscription',
                       metrics=['positive_events','mean_gap_seconds','gap_net_pearson']),f)['result']['page']['rows'][0]['metrics']
        self.assertEqual(stat['positive_events'],3)
        self.assertAlmostEqual(stat['mean_gap_seconds'],statistics.mean(r['gap_seconds'] for r in rows))
        self.assertAlmostEqual(stat['gap_net_pearson'],statistics.correlation([r['gap_seconds'] for r in rows],[r['net_toman'] for r in rows]))
        self.assertEqual(run(dict(q,filters={'plan_id':[7]}),f)['result']['page']['rows'][0]['previous_plan_id'],6)
        self.assertEqual(run(dict(q,limit=1,offset=1),f)['result']['result_sha256'],a['result_sha256'])
        one=run(query('purchase_sequences',metrics=['gap_net_pearson'],filters={'customer_id':[3]}),f)['result']
        self.assertIsNone(one['page']['rows'][0]['metrics']['gap_net_pearson'])
    def test_customer_period_series_baseline(self):
        start=int(datetime(2025,1,1,tzinfo=timezone.utc).timestamp())
        end=int(datetime(2025,5,1,tzinfo=timezone.utc).timestamp())
        f=[fact(m,int(datetime(2025,m,15,tzinfo=timezone.utc).timestamp()),m*100,1,plan=7) for m in (4,3,2,1)]
        f.insert(1,fact(9,f[0]['ts']-1,999,1,owner='different_native_owner'))
        q=dict(dataset='purchase_events',mode='aggregate',start=start,end_exclusive=end,
               group_by=['customer_id','month'],filters={'account_attribution':['current_native']})
        a=run(q,f)['result'];series=[r['metrics']['net_toman'] for r in a['page']['rows']]
        self.assertEqual(series,[100,200,300,400])
        # Demonstrate reproducible input for an explicitly labeled baseline;
        # this synthetic holdout does not establish live model accuracy.
        self.assertEqual(abs(series[-1]-statistics.mean(series[1:3])),150)

if __name__ == '__main__':unittest.main()
