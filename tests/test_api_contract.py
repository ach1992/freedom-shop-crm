"""Structural discovery parity with the real PHP input owner, without a DB."""
import json
from pathlib import Path
import subprocess
import unittest

ROOT=Path(__file__).resolve().parents[1]
OID="a"*32
APPROVAL="b"*64


class OperationContractTests(unittest.TestCase):
    def test_action_dependent_forms(self):
        php=r"""
        require 'src/application.php';
        $in=json_decode(stream_get_contents(STDIN),false,512,JSON_THROW_ON_ERROR);
        $results=[];
        foreach ($in as $q) {
            try {growthOperationInput(json_encode($q,JSON_THROW_ON_ERROR));$results[]=true;}
            catch(Throwable $e) {$results[]=$e->getMessage();}
        }
        echo growthJson(['operations'=>growthApiOperationSchemas(),'intents'=>growthApiIntentSchemas(),
            'transitions'=>GROWTH_TRANSITION_ACTIONS,'kinds'=>GROWTH_REGISTRY_KINDS,
            'analytics'=>growthApiCommands()['analytics'],
            'commercial'=>array_intersect_key(growthApiCommands(),array_flip(['commercial_quote','audience_preview'])),
            'post_commands'=>growthApiOpenApi()['paths']['/api.php']['post']['parameters'][0]['schema']['enum'],
            'openapi'=>growthApiOpenApi()['paths']['/api.php']['post']['requestBody']['content']['application/json']['schema']['oneOf'],
            'results'=>$results]);
        """
        def invoke(requests):
            return json.loads(subprocess.run(["php","-r",php],cwd=ROOT,input=json.dumps(requests),
                text=True,capture_output=True,check=True).stdout)
        contract=invoke([])
        cases=[]
        def case(q,valid):
            cases.append((q,valid))
        def forms(q):
            # Inspect only the advertised structural choices, not Native
            # business rules or an alternative runtime validation engine.
            return [s for s in contract["operations"][q["operation"]]["oneOf"]
                    if set(s["required"])<=q.keys()<=s["properties"].keys()
                    and all("enum" not in p or q[k] in p["enum"]
                            for k,p in s["properties"].items() if k in q)
                    and ("record" not in q or isinstance(q["record"],dict))]
        def complete(q):
            case(q,True)
            selected=forms(q)
            self.assertEqual(len(selected),1,q)
            for field in selected[0]["required"]:
                if field=="operation":continue
                case({k:v for k,v in q.items() if k!=field},False)
        for action in ("preview","execute"):
            extra={"approval":APPROVAL} if action=="execute" else {}
            for mode,verbs in contract["transitions"].items():
                target={"saved_key":OID} if mode=="draft" else {"id":1}
                for verb in verbs:
                    q=dict(operation="transition",action=action,mode=mode,transition=verb,
                           operation_id=OID,**target,**extra)
                    complete(q)
                    case(dict(q,**({"id":1} if mode=="draft" else {"saved_key":OID})),False)
                    case(dict(q,transition="unsupported"),False)
                    if action=="preview":case(dict(q,approval=APPROVAL),False)
            for kind in contract["kinds"]:
                for change in ("upsert","release" if kind=="reservation" else "remove"):
                    q=dict(operation="registry",action=action,kind=kind,change=change,
                           operation_id=OID,record_id="record",**extra)
                    if change=="upsert":q["record"]={}
                    complete(q)
                    case(dict(q,limit=1),False)
                    if change=="upsert":case(dict(q,record=[]),False)
                    else:
                        case(dict(q,record={}),False)
                        case(dict(q,change="remove" if change=="release" else "release"),False)
                    if action=="preview":case(dict(q,approval=APPROVAL),False)
            q=dict(operation="allocation",action=action,operation_id=OID,proposal_id="p",campaign_id="c",
                   seed="seed",treatment_basis_points=5000,**extra)
            complete(q)
            case(dict(q,measurement_end=123),True)
            if action=="preview":case(dict(q,approval=APPROVAL),False)
        for kind in contract["kinds"]:
            q=dict(operation="registry",action="list",kind=kind)
            complete(q)
            case(dict(q,record_id="record",after_record_id="other",limit=1),True)
            case(dict(q,operation_id=OID),False)
        result=invoke([q for q,_ in cases])
        self.assertEqual(result["operations"],contract["operations"])
        self.assertEqual(result["openapi"],[*contract["operations"].values(),*[contract["intents"][a] for a in ("prepare","preview","execute","cancel","reconcile","retry","plan_prepare","plan_continue","plan_supply")],contract["analytics"]["parameters"]["query"]["json_schema"],*[contract["commercial"][k]["parameters"]["query"]["json_schema"] for k in ("commercial_quote","audience_preview")]])
        self.assertIn("analytics",result["post_commands"])
        self.assertEqual(result["analytics"]["authorization"],"read")
        self.assertEqual(result["analytics"]["alternate_methods"],["POST"])
        self.assertEqual(len(result["results"]),len(cases))
        for (q,valid),actual in zip(cases,result["results"]):
            with self.subTest(q=q):
                self.assertEqual(len(forms(q)),int(valid),q)
                self.assertEqual(actual is True,valid,(q,actual))

    def test_owner_settings_actual_state_and_safe_notes(self):
        php=r"""
        require 'src/owner_web.php';
        $principal=['name'=>'Owner <fixture>','capabilities'=>['read','coordinate'],
            'instances'=>['fixture'=>['actor'=>9002,'primary'=>9001],'observer'=>[]]];
        $config=['instances'=>['fixture'=>['name'=>'Fixture <source>'],'observer'=>['name'=>'Read source'],
            'denied'=>['name'=>'Unauthorized source','source'=>['password'=>'do-not-expose']]]];
        $route=['view'=>'settings','section'=>'updates'];$csrf=str_repeat('a',64);
        $installed=['state'=>'verified','version'=>'v0.2.0','verified'=>true,'provenance'=>'official',
            'files'=>['verified'=>true],'schema'=>[]];
        $available=['version'=>'v0.2.1','release_id'=>7,'selection_sha256'=>str_repeat('b',64),
            'published_at'=>'2026-12-14T00:00:00Z','notes'=>"## Highlights\n\n- [Guide](https://example.com/a?b=1&c=2)\n- [Bad](javascript:alert(1))\n- [User info](https://name@example.com)\n<script>alert(1)</script>\n[Broken](https://example.com\\x)"];
        $outcome=['available'=>$available];
        $view=['phase'=>'awaiting_web','version'=>'v0.2.1','running'=>true,'id'=>str_repeat('c',32),
            'error'=>null,'maintenance_pending'=>false,'cli_verified'=>['at'=>'fixture'],'web_verified'=>null];
        echo growthJson([
            'access'=>growthOwnerSettingsAccess($config,$principal),
            'appearance'=>growthOwnerSettingsAppearance(),
            'available'=>growthOwnerUpdateSummary($installed,$outcome,true,$route,$csrf),
            'readonly'=>growthOwnerUpdateSummary($installed,$outcome,false,$route,$csrf),
            'unchecked'=>growthOwnerUpdateSummary($installed,null,true,$route,$csrf),
            'no_newer'=>growthOwnerUpdateSummary($installed,['available'=>null],true,$route,$csrf),
            'unadopted'=>growthOwnerUpdateSummary(['state'=>'unadopted','version'=>null,'verified'=>false],$outcome,true,$route,$csrf),
            'unverified'=>growthOwnerUpdateSummary(array_replace($installed,['state'=>'unverified','verified'=>false,'error'=>['code'=>'update_installed_files_changed']]),$outcome,true,$route,$csrf),
            'active'=>growthOwnerUpdateActivity('/unused',[],['phase'=>'awaiting_web'],$view,true,$route,$csrf),
            'recovery'=>growthOwnerUpdateProgress(array_replace($view,['phase'=>'rolling_back'])),
            'discarded'=>growthOwnerUpdatePhaseLabel('rolled_back',['recovery'=>'discarded_unapplied']),
            'complete'=>growthOwnerUpdateProgress(array_replace($view,['phase'=>'complete','running'=>false,'web_verified'=>['at'=>'fixture']])),
            'notes'=>$available['notes']
        ]);
        """
        import html
        from html.parser import HTMLParser
        actual=json.loads(subprocess.run(["php","-r",php],cwd=ROOT,capture_output=True,text=True,check=True).stdout)
        self.assertIn("Owner &lt;fixture&gt;",actual["access"])
        self.assertIn("Fixture &lt;source&gt;",actual["access"])
        self.assertNotIn("Unauthorized source",actual["access"])
        self.assertNotIn("do-not-expose",actual["access"])
        self.assertIn('data-theme-choices',actual["appearance"])
        self.assertEqual(actual["appearance"].count('data-theme-choice value='),3)
        self.assertIn("Update to v0.2.1",actual["available"])
        self.assertIn('name="release_id" value="7"',actual["available"])
        self.assertIn('name="selection_sha256" value="'+"b"*64+'"',actual["available"])
        self.assertIn('name="csrf" value="'+"a"*64+'"',actual["available"])
        for state in ("readonly","unadopted","unverified","unchecked","no_newer"):
            self.assertNotIn('value="start_update"',actual[state],state)
        self.assertIn("Check for updates",actual["unchecked"])
        self.assertIn("Not checked",actual["unchecked"])
        self.assertIn("No newer release",actual["no_newer"])
        self.assertIn("No verified installed identity",actual["unadopted"])
        self.assertIn("update_installed_files_changed",actual["unverified"])
        class Links(HTMLParser):
            def __init__(self):
                super().__init__(); self.links=[]; self.tags=[]
            def handle_starttag(self,tag,attrs):
                self.tags.append(tag)
                if tag=="a": self.links.append(dict(attrs).get("href"))
        parsed=Links();parsed.feed(actual["available"])
        self.assertEqual(parsed.links,["https://example.com/a?b=1&c=2"])
        self.assertNotIn("script",parsed.tags)
        self.assertIn(html.escape(actual["notes"],quote=False).replace("&#x27;","&#039;"),actual["available"])
        self.assertIn('aria-current="step"',actual["active"])
        self.assertIn("CLI runtime verified.",actual["active"])
        self.assertNotIn("HTTP serving runtime verified.",actual["active"])
        self.assertNotIn("Continue update",actual["active"])
        self.assertNotIn("Update verified",actual["active"])
        self.assertEqual(actual["recovery"],"")
        self.assertEqual(actual["discarded"],"Unapplied update discarded")
        self.assertEqual(actual["complete"].count('class="done"'),5)
        self.assertNotIn('aria-current="step"',actual["complete"])

    def test_owner_campaign_exact_search_and_purpose(self):
        php=r"""
        require 'src/owner_web.php';
        $checks=0;
        $verify=static function(bool $ok,string $label)use(&$checks) {
            if (!$ok) throw new RuntimeException($label);
            ++$checks;
        };
        $in=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
        foreach (growthOwnerCampaignModes() as $mode) {
            $schema=growthOwnerCampaignLibraryBranch($mode)['properties']->search;
            $base=['operation'=>'list','mode'=>$mode];
            if ($mode==='drafts') $base['draft_mode']='segment';
            elseif ($mode!=='trial') $base['archived']=false;
            $post=['instance'=>'fixture','form_complete'=>'1','ws'=>['mode'=>growthJson($mode),
                'archived'=>'false','draft_mode'=>'"segment"']];
            foreach ($in as $text) {
                $post['ws']['search']=growthOwnerFormValue($schema,$text);
                $r=growthOwnerCampaignLibraryRequest($post);
                $q=growthOperationInput($r['body']);
                $verify($q==($base+['search'=>$text]),'exact search '.$mode);
            }
            $post['ws']['search']=['_text'=>''];
            $verify(growthOperationInput(growthOwnerCampaignLibraryRequest($post)['body'])==$base,'blank filter');
            $post['ws']['search']=['_text'=>"New\r\nsearch"];
            $verify(growthOperationInput(growthOwnerCampaignLibraryRequest($post)['body'])==($base+['search'=>"New\nsearch"]),'plain LF intent');
        }
        foreach ([
            ['broadcast',['template_detail'=>['purpose'=>'service']],'service'],
            ['broadcast',['purpose'=>'marketing','template_detail'=>['purpose'=>'service']],'service'],
            ['broadcast',['purpose'=>'marketing','template_detail'=>null],null],
            ['broadcast',['template_detail'=>['title'=>'Marketing notice']],null],
            ['dispatch',['purpose'=>'marketing','template_detail'=>['purpose'=>'service']],'marketing'],
            ['dispatch',['template_detail'=>['purpose'=>'marketing']],null]
        ] as [$mode,$detail,$expected]) {
            $original=$detail;
            $html=growthOwnerCampaignDetail(str_repeat('a',64),'fixture',['mode'=>$mode,'id'=>1],$detail,false,null);
            $verify(str_contains($html,'<dt>Delivery purpose</dt><dd>'.growthOwnerDisplayValue($expected).'</dd>'),'purpose mapping');
            $verify($detail===$original,'exact source unchanged');
        }
        echo growthJson(['checks'=>$checks,'modes'=>growthOwnerCampaignModes()]);
        """
        values=["ordinary سلام","Summer\ncampaign سلام","Summer\rcampaign 日本","Summer\r\ncampaign 🙂",
                "leading \x00 and \t control", "\x7f", ""]
        result=json.loads(subprocess.run(["php","-r",php],cwd=ROOT,input=json.dumps(values),
            text=True,capture_output=True,check=True).stdout)
        self.assertIn("reward",result["modes"])
        self.assertIn("trial",result["modes"])
        self.assertEqual(result["checks"],len(result["modes"])*(len(values)+2)+12)

    def test_owner_evidence_first_presentation(self):
        php=r"""
        require 'src/owner_web.php';
        $h=(object)['instance'=>'fixture','source_id'=>str_repeat('a',64),
            'selection'=>(object)['kind'=>'customer_ids','customer_ids'=>[1001]],
            'membership_sha256'=>str_repeat('b',64)];
        $schema=growthApiObject(['selection'=>growthApiSelectionHandleSchema()],['selection']);
        $q=(object)['selection'=>$h];
        $values=growthOwnerFormValue($schema,$q);
        $round=growthOwnerFormRead($schema,$values);
        $old=growthOwnerFormRead($schema,['selection'=>[
            'instance'=>'fixture','source_id'=>str_repeat('a',64),
            'selection'=>growthJson($h->selection),'membership_sha256'=>str_repeat('b',64)]]);
        $rows=[['dimensions'=>['ordinary_final_price_toman'=>120000,'offer_outcome'=>null],'requests'=>2]];
        $quote=growthOwnerCampaignQuoteRows(['rows'=>$rows,'returned'=>1,'total'=>1],['offer_outcome','ordinary_final_price_toman']);
        $empty=growthOwnerCampaignQuoteRows(['rows'=>[],'returned'=>0,'total'=>0],['offer_outcome']);
        $chart=growthOwnerChartTrend('Sparse','day',[
            ['label'=>'A','points'=>[['2026-01-01',5]]],['label'=>'B','points'=>[['2026-01-01',7]]]],'UTC','test');
        $percent=growthOwnerChartColumns('Percent',['Rate'],[['A',[15]],['B',[20]]],'test',1,null,true);
        echo growthJson(['round'=>growthJson($round)===growthJson($q),'old'=>growthJson($old)===growthJson($q),
            'form'=>growthOwnerFormFields($schema,'ws',$values),'reuse'=>growthOwnerSelectionReuse(['ok'=>true,'selection'=>$h],'csrf'),
            'quote'=>$quote,'empty'=>$empty,'chart'=>$chart,'percent'=>$percent,
            'applied'=>growthOwnerAppliedQuery(['command'=>'decision_intelligence','params'=>['query'=>growthJson(['days'=>30,'signals'=>['renewal_review'],'filters'=>(object)['locally_valid'=>false,'day'=>range(1,256),'empty'=>[]],'selection'=>$h])]],['days','signals','filters','selection'],['ok'=>true]),
            'observation'=>growthOwnerAppliedQuery(['command'=>'experiment_review','instance'=>'fixture','params'=>['campaign'=>'fixture-campaign','days'=>'7','query'=>'{"view":"learning"}']],['campaign','days','view'],['ok'=>true]),
            'configured'=>growthOwnerAppliedQuery(['command'=>'experiment_review','params'=>['campaign'=>'fixture-campaign','days'=>'7']],['campaign','days'],null),
            'failed'=>growthOwnerAppliedQuery(['command'=>'experiment_review','params'=>['campaign'=>'fixture-campaign','days'=>'7']],['campaign','days'],null,true),
            'partial'=>growthOwnerAppliedQuery(['command'=>'experiment_review','params'=>['campaign'=>'fixture-campaign','days'=>'7']],['campaign','days'],['ok'=>false,'complete'=>false]),
            'incomplete'=>growthOwnerAppliedQuery(['command'=>'experiment_review','params'=>['campaign'=>'fixture-campaign','days'=>'7']],['campaign','days'],['ok'=>true,'complete'=>false]),
            'nav'=>[growthOwnerNavActive(['view'=>'operation','return_view'=>'history']),
                growthOwnerNavActive(['view'=>'plan','return_view'=>'history']),growthOwnerNavActive(['view'=>'operation'])]]);
        """
        r=json.loads(subprocess.run(["php","-r",php],cwd=ROOT,text=True,capture_output=True,check=True).stdout)
        self.assertTrue(r["round"])
        self.assertTrue(r["old"])
        self.assertIn('name="ws[selection]"',r["form"])
        self.assertIn("Use selection in quote",r["reuse"])
        self.assertIn("Use selection in audience preview",r["reuse"])
        self.assertIn('value="import_request"',r["reuse"])
        self.assertLess(r["quote"].index("Prospective offer outcome</th>"),r["quote"].index("Ordinary final price (Toman)</th>"))
        self.assertIn("120,000",r["quote"])
        self.assertIn("Unknown / not available",r["quote"])
        self.assertIn("Exact record",r["quote"])
        self.assertIn("Grouped by: Prospective offer outcome",r["empty"])
        self.assertIn("No quote groups",r["empty"])
        self.assertIn('<circle class="analytics-point chart-series-0"',r["chart"])
        self.assertIn('<rect class="analytics-point chart-series-1"',r["chart"])
        self.assertIn(">100</text>",r["percent"])
        self.assertEqual(r["nav"],["history","history","inbox"])
        self.assertIn("Days: 30",r["applied"])
        self.assertIn("Signals: Renewal review",r["applied"])
        self.assertIn("Locally valid: No",r["applied"])
        self.assertIn("Day: 256 entries",r["applied"])
        self.assertIn("Empty: Empty list",r["applied"])
        self.assertIn("Selection: Specified",r["applied"])
        self.assertNotIn("a"*64,r["applied"])
        self.assertIn("Campaign: fixture-campaign",r["observation"])
        self.assertIn("Days: 7",r["observation"])
        self.assertIn("View: learning",r["observation"])
        self.assertIn("Source instance: fixture",r["observation"])
        self.assertIn("Configured request · not run",r["configured"])
        self.assertNotIn("Applied request",r["configured"])
        self.assertIn("Request not completed · no result",r["failed"])
        self.assertIn("Requested scope · incomplete or failed result",r["partial"])
        self.assertIn("Applied request · incomplete evidence",r["incomplete"])

    def test_owner_analytics_contract_and_evidence(self):
        php=r"""
        require 'src/owner_web.php';
        $checks=0;
        $verify=static function(bool $ok,string $label)use(&$checks) {
            if (!$ok) throw new RuntimeException($label);
            ++$checks;
        };
        foreach (growthAnalyticsSchema()['oneOf'] as $i=>$schema) {
            $q=growthOwnerAnalyticsDefaultQuery($schema,null);
            $verify(growthOwnerAnalyticsVariant($q->dataset,$q->mode)===(string)$i,'variant');
            $round=growthOwnerFormRead($schema,growthOwnerFormValue($schema,$q));
            $verify(growthAnalyticsInput($q)===growthAnalyticsInput($round),'default round trip '.$i);
        }
        foreach (growthOwnerAnalyticsPresets() as $key=>$t) {
            $schema=growthAnalyticsSchema()['oneOf'][(int)growthOwnerAnalyticsVariant($t[1],'aggregate')];
            $q=growthOwnerAnalyticsDefaultQuery($schema,$key);
            $verify($q->group_by===$t[2]&&$q->metrics===$t[3],'preset '.$key);
        }
        $line=growthOwnerAnalyticsLine('Observed','day',[['2026-01-01',0],['2026-01-02',12],['2026-01-04',5]],'UTC','test');
        $verify(substr_count($line,'class="analytics-point"')===3&&substr_count($line,'class="analytics-series"')===1,'sparse line');
        $unknown=growthOwnerAnalyticsLine('Unknown','day',[['2026-01-01',null],['2026-01-02',12]],'UTC','test');
        $verify(substr_count($unknown,'class="analytics-point"')===1&&!str_contains($unknown,'class="analytics-series"')&&str_contains($unknown,'Unknown / not available'),'no unknown interpolation');
        $verify(growthOwnerAnalyticsBars('Known zero',[['x',0],['y',0]],'test')==='','no decorative all-zero bars');
        $verify(growthOwnerAnalyticsAxisLabel(250000.0)==='250K'&&growthOwnerAnalyticsAxisLabel(1250000.0)==='1.25M','readable axis labels');
        foreach ([1,1797206400,1797206401,PHP_INT_MAX] as $epoch) {
            $date=growthOwnerAnalyticsDateInput($epoch);
            $verify(growthOwnerFormScalar(['type'=>'integer'],$date,'start')===$epoch,'exact editable UTC date');
        }
        $verify(growthOwnerAnalyticsBars('Unknown',[['x',12,null]],'test',true)==='','unknown comparison');
        $bars=growthOwnerAnalyticsBars('Comparison',[['<tag>',0,'9223372036854775808']],'test',true);
        $verify(str_contains($bars,'&lt;tag&gt;')&&!str_contains($bars,'<tag>')&&str_contains($bars,'9,223,372,036,854,775,808'),'wide exact and escaping');
        $verify(growthOwnerAnalyticsMetricProjection('distinct_known_accounts',['observed'=>0,'exact'=>null])===0,'observed zero');
        $verify(growthOwnerAnalyticsMetricProjection('gap_net_pearson',-0.2)===null,'no invalid scalar chart');
        $verify(growthOwnerAnalyticsFiniteSubtotal(['finite_events'=>1,'finite_quantity_unknown_events'=>1,'finite_total'=>0])===null,'unknown finite quantity is not zero');
        $verify(growthOwnerAnalyticsFiniteSubtotal(['finite_events'=>2,'finite_quantity_unknown_events'=>1,'finite_total'=>42])===42,'known partial subtotal');
        $verify(growthOwnerAnalyticsQuantityReadable('purchased_volume_bytes',1610612736)==='1.50 GiB','fractional GiB');
        $verify(growthOwnerAnalyticsQuantityReadable('effective_duration_seconds',129600)==='1.50 days','fractional days');
        $verify(growthOwnerAnalyticsQuantityReadable('bonus_volume_bytes',1)==='<0.01 GiB','positive small not rounded to zero');
        $verify(growthOwnerAnalyticsQuantityReadable('stored_duration_seconds',0)==='0.00 days','known zero');
        $verify(growthOwnerAnalyticsQuantityReadable('stored_volume_bytes',null)===null,'unknown stored quantity');
        $verify(growthOwnerAnalyticsAllowanceReadable('purchased_volume_bytes',['finite_events'=>1,'finite_quantity_unknown_events'=>1,'finite_total'=>0])===null,'all finite quantity unknown');
        $verify(growthOwnerAnalyticsAllowanceReadable('purchased_volume_bytes',['finite_events'=>1,'finite_total'=>3221225472,'unknown_events'=>1,'exact_finite_total'=>null])==='3.00 GiB (partial subtotal)','partial readable subtotal');
        $verify(growthOwnerAnalyticsAllowanceReadable('effective_volume_bytes',['finite_events'=>0,'finite_total'=>0,'unlimited_events'=>1,'exact_finite_total'=>0])==='0.00 GiB','only finite subtotal; unlimited remains a separate count');
        $verify(growthOwnerAnalyticsAllowanceReadable('bonus_duration_seconds',['finite_events'=>0,'finite_total'=>0,'nonapplicable_events'=>1,'exact_finite_total'=>0])==='0.00 days','nonapplicable finite subtotal separate');
        $quantityChart=growthOwnerAnalyticsAllowanceCharts(['purchased_volume_bytes'=>[30=>['current'=>1610612736,'previous'=>null]]]);
        $verify(str_contains($quantityChart,'(GiB)')&&str_contains($quantityChart,'Current window (bytes)')&&str_contains($quantityChart,'1,610,612,736')&&str_contains($quantityChart,'Unknown / not available'),'converted chart axes exact raw values');
        $cat=growthOwnerAnalyticsCatalogueUnits([['stored_volume_bytes'=>1610612736,'stored_duration_seconds'=>129600]])[0];
        $verify($cat['volume_gib']==='1.50 GiB'&&$cat['duration_days']==='1.50 days'&&$cat['stored_volume_bytes']===1610612736,'same conversion, exact catalogue preserved');
        $multi=growthOwnerChartTrend('Two sources','day',[
            ['label'=>'A','points'=>[['2026-01-01',0],['2026-01-02',12],['2026-01-04',5]]],
            ['label'=>'B','points'=>[['2026-01-01',-7],['2026-01-02',null],['2026-01-03',5]]]
        ],'UTC','Separate sources');
        $verify(substr_count($multi,'class="analytics-point')===5&&substr_count($multi,'class="analytics-series')===1&&str_contains($multi,'−7')&&str_contains($multi,'Exact trend values'),'signed and sparse multisource trend');
        $columns=growthOwnerChartColumns('Columns',['Current','Previous'],[['A',[12,-5]],['B',[0,null]]],'test');
        $verify(substr_count($columns,'class="chart-column ')===2&&substr_count($columns,'class="chart-column-zero')===1&&str_contains($columns,'Unknown / not available'),'signed grouped columns and unknown');
        $donut=growthOwnerChartComposition('Shares',[['a',3],['b',1]],'test');
        $verify(str_contains($donut,'75.0%')&&str_contains($donut,'25.0%')&&substr_count($donut,'class="chart-donut-part')===2,'exclusive shares');
        $verify(str_contains(growthOwnerChartComposition('Shares',[['a',3],['b',1]],'test',true),'class="chart-stack"'),'rectangular shares');
        $verify(growthOwnerChartComposition('Invalid',[['a',1],['b',null]],'test')===''&&growthOwnerChartComposition('Invalid',[['a',1],['a',2]],'test')===''&&growthOwnerChartComposition('Zero',[['a',0],['b',0]],'test')==='','invalid compositions omitted');
        $page=['offset'=>0,'next_offset'=>null,'returned'=>2,'total'=>2,'rows'=>[[],[]]];
        $d=['dataset'=>'purchase_events','page'=>$page,'coverage'=>['financial_date_coverage_complete'=>true]];
        $verify(growthOwnerAnalyticsCompositionAllowed($d,['route'=>'buy'],'net_toman'),'exclusive route net');
        $verify(!growthOwnerAnalyticsCompositionAllowed($d,['route'=>'buy'],'distinct_known_accounts'),'overlap not a composition');
        $d['page']['next_offset']=2;
        $verify(!growthOwnerAnalyticsCompositionAllowed($d,['route'=>'buy'],'net_toman'),'paged composition prohibited');
        $d['page']=$page;$d['coverage']['financial_date_coverage_complete']=false;
        $verify(!growthOwnerAnalyticsCompositionAllowed($d,['route'=>'buy'],'net_toman'),'unknown coverage composition prohibited');
        $window=['start'=>1767225600,'end_exclusive'=>1767398400];
        $prior=['start'=>1767052800,'end_exclusive'=>1767225600];
        $actualRows=[['dimensions'=>['day'=>'2025-12-31'],'metrics'=>['net_toman'=>0],'previous_metrics'=>['net_toman'=>7]],
            ['dimensions'=>['day'=>'2026-01-01'],'metrics'=>['net_toman'=>12],'previous_metrics'=>['net_toman'=>0]]];
        $series=growthOwnerAnalyticsSeries($actualRows,['window'=>$window,'timezone'=>'UTC','comparison'=>['previous_window'=>$prior,'overlapping_windows'=>false]],'net_toman','day');
        $verify(count($series)===2&&$series[0]['points']===[['2025-12-31',7]]&&$series[1]['points']===[['2026-01-01',12]],'comparison no invented outside-window zeros');
        $verify(str_contains(growthOwnerAnalyticsCoverage(['financial_date_coverage_complete'=>false],'purchase_events'),'incomplete'),'coverage');
        $r=['command'=>'analytics','method'=>'GET','instance'=>'fixture','params'=>['query'=>'{"dataset":"purchase_events","mode":"rows","start":1,"end_exclusive":2,"offset":1,"expected_result_sha256":"old"}']];
        $html=growthOwnerAnalyticsRestart(['view'=>'analytics','command'=>'analytics'],'csrf',$r,'fixture');
        $verify(!str_contains($html,'expected_result_sha256')&&!str_contains($html,'&quot;offset&quot;')&&str_contains($html,'Restart report'),'restart without stale continuation');
        echo growthJson(['checks'=>$checks]);
        """
        result=json.loads(subprocess.run(["php","-r",php],cwd=ROOT,text=True,capture_output=True,check=True).stdout)
        self.assertGreaterEqual(result["checks"],36)

    def test_shared_chart_small_axis_ticks(self):
        php=r"""
        require 'src/owner_web.php';
        $checks=0;
        $verify=static function(bool $ok,string $label)use(&$checks) {
            if (!$ok) throw new RuntimeException($label);
            ++$checks;
        };
        $axis=static function(string $html): array {
            preg_match_all('~<text class="analytics-axis-label"[^>]*x="84"[^>]*>([^<]*)</text>~',$html,$m);
            return $m[1];
        };
        // Exercise both raw unit conversions around the former 0.001/0.005
        // formatting boundaries, including a one-unit observation.
        $cases=[
            'purchased_volume_bytes'=>[1,1073741,1073742,4194304,5368709,5368710,10737418,107374182,1610612736],
            'purchased_duration_seconds'=>[1,86,87,337,431,432,433,864,8640,129600]
        ];
        foreach ($cases as $metric=>$values) foreach ($values as $raw) {
            $chart=growthOwnerAnalyticsAllowanceCharts([$metric=>[30=>['current'=>$raw,'previous'=>0]]]);
            $labels=$axis($chart);
            $verify(count($labels)===3&&count(array_unique($labels))===3&&$labels[0]==='0'&&
                (float)$labels[1]>0&&(float)$labels[2]>(float)$labels[1],$metric.' distinct positive ticks '.$raw);
            $verify(str_contains($chart,'<td>'.growthOwnerFormatNumber($raw).'</td>')&&
                substr_count($chart,'class="chart-column ')===1&&str_contains($chart,'height="126.000"'),$metric.' exact raw table and geometry '.$raw);
        }
        $volume=growthOwnerAnalyticsAllowanceCharts(['purchased_volume_bytes'=>[30=>['current'=>4194304,'previous'=>0]]]);
        $verify($axis($volume)===['0','0.00195','0.00391'],'4 MiB converted axis');
        $duration=growthOwnerAnalyticsAllowanceCharts(['purchased_duration_seconds'=>[30=>['current'=>337,'previous'=>0]]]);
        $verify($axis($duration)===['0','0.00195','0.0039'],'337 seconds converted axis');
        foreach (['purchased_volume_bytes'=>1610612736,'purchased_duration_seconds'=>129600] as $metric=>$raw) {
            $chart=growthOwnerAnalyticsAllowanceCharts([$metric=>[30=>['current'=>$raw,'previous'=>0]]]);
            $verify($axis($chart)===['0','0.75','1.5'],'ordinary fractional quantity '.$metric);
        }
        $zero=growthOwnerChartColumns('Zero',['Current','Previous'],[['A',[0,0]]],'test');
        $verify($axis($zero)===['0','0.5','1']&&!str_contains($zero,'class="chart-column ')&&
            substr_count($zero,'class="chart-column-zero ')===2,'known zero remains a zero marker');
        $signed=['−0.004','0','0.0005','0.005'];
        $columns=growthOwnerChartColumns('Signed',['Current','Previous'],[['A',[-0.004,0.005]]],'test');
        $line=growthOwnerChartTrend('Signed','day',[['label'=>'A','points'=>[['2026-01-01',-0.004],['2026-01-02',0.005]]]],'UTC','test');
        $verify($axis($columns)===$signed&&$axis($line)===$signed,'shared signed column and trend ticks');
        $verify(str_contains($line,'Exact trend values')&&substr_count($line,'class="analytics-point"')===2,'trend evidence retained');
        $verify(growthOwnerAnalyticsAxisLabel(1/1073741824)==='9.31e-10'&&
            growthOwnerAnalyticsAxisLabel(-250000.0)==='−250K'&&growthOwnerAnalyticsAxisLabel(1250000.0)==='1.25M','compact tiny and ordinary signed labels');
        echo growthJson(['checks'=>$checks]);
        """
        result=json.loads(subprocess.run(["php","-r",php],cwd=ROOT,text=True,capture_output=True,check=True).stdout)
        self.assertEqual(result["checks"],46)

    def test_owner_comparison_evidence(self):
        php=r"""
        require 'src/owner_web.php';
        $coverage=['financial_date_coverage_complete'=>true];
        $comparison=['previous_coverage'=>$coverage,'equal_elapsed_duration'=>true,'overlapping_windows'=>false];
        $totals=['net_toman'=>['previous'=>'9223372036854775808','current'=>'18446744073709551617'],
            'positive_events'=>['previous'=>1,'current'=>2]];
        $wide=growthOwnerSalesDrivers($totals,$coverage,$comparison);
        $blocked=[];
        foreach ([['equal_elapsed_duration'=>false],['overlapping_windows'=>true],['previous_coverage'=>[]]] as $change)
            $blocked[]=growthOwnerSalesDrivers($totals,$coverage,$change+$comparison);
        $blocked[]=growthOwnerSalesDrivers($totals,[],$comparison);
        foreach (['current','previous'] as $side) {
            $zero=$totals;$zero['positive_events'][$side]=0;
            $blocked[]=growthOwnerSalesDrivers($zero,$coverage,$comparison);
        }
        $metrics=['net_toman'=>0,'retained_units'=>['known'=>3,'unknown_quantity_events'=>2],
            'gap_net_pearson'=>-0.25,'distinct_known_accounts'=>['observed'=>1,'exact'=>null]];
        $row=['dimensions'=>(object)['route'=>'<bad>'],'metrics'=>$metrics,'previous_metrics'=>$metrics,
            'change'=>(object)['net_toman'=>['absolute'=>0,'relative'=>null,'contribution_to_total_change'=>null],
                'retained_units'=>['known'=>['absolute'=>-2,'relative'=>-0.4,'contribution_to_total_change'=>1.5]],
                'gap_net_pearson'=>['absolute'=>-0.25]]];
        $groups=growthOwnerAnalyticsTable([$row]);
        echo growthJson(compact('wide','blocked','groups'));
        """
        r=json.loads(subprocess.check_output(["php","-r",php],text=True,cwd=ROOT))
        self.assertIn("+9,223,372,036,854,775,808",r["wide"])
        self.assertIn("<strong>+1</strong>",r["wide"])
        for html in r["blocked"]:
            self.assertIn("Breakdown unavailable",html)
            self.assertNotIn("Event count effect",html)
        visible=r["groups"].split("<details",1)[0]
        self.assertEqual(visible.count('class="unknown"'),2)
        for label in ("&lt;bad&gt;","-40%","+150%","Not additive","Not applicable","Unknown quantity events","Exact record"):
            self.assertIn(label,r["groups"])
        self.assertNotIn("<bad>",r["groups"])

    def test_owner_cohort_rate_gaps_and_quote_boundaries(self):
        php=r"""
        require 'src/owner_web.php';
        $rows=[];
        foreach ([1=>0,2=>1,3=>null,4=>1,6=>1] as $month=>$n)
            $rows[]=['month_utc'=>'2026-0'.$month,'registered_accounts'=>3,'windows'=>[
                ['days'=>7,'mature_eligible'=>$n===null?0:3,'observed_positive_buy'=>$n??0,
                 'observed_positive_buy_rate'=>$n===null?null:$n/3]]];
        $html=growthOwnerAnalyticsIntelligence(['registration_cohorts'=>$rows],[7]);
        $chart=explode('</figure>',explode('First purchase rate by cohort month (%)',$html)[1])[0];
        $rates=[];
        foreach ([['attainable','at_least',1235],['attainable','at_most',1234],['any_rate',null,null],
            ['unattainable',null,null],['attainable','at_least',0],['attainable','at_most',10000]] as [$status,$dir,$bps])
            $rates[]=growthOwnerQuoteSensitivity(['break_even'=>['status'=>$status,'direction'=>$dir,
                'feasible_integer_bps'=>$bps,'conversion_bps'=>1234.3],'whole_scope_quote_coverage'=>true]);
        $partial=growthOwnerQuoteSensitivity(['whole_scope_quote_coverage'=>false,'break_even'=>null,'sensitivity'=>[
            ['offer_conversion_bps'=>0,'expected_conversions'=>0,'expected_contribution_toman'=>null,
             'incremental_contribution_toman'=>-3.5,'incremental_vs_no_action_toman'=>6,'capacity_headroom_conversions'=>0]]]);
        echo growthJson(compact('chart','rates','partial'));
        """
        r=json.loads(subprocess.check_output(["php","-r",php],text=True,cwd=ROOT))
        chart=r["chart"]
        self.assertEqual(chart.count('class="analytics-point"'),4)
        self.assertEqual(chart.count('class="analytics-series"'),1)
        for label in (">0%<",">50%<",">100%<","0% (0 of 3)","33.33% (1 of 3)","Not available"):
            self.assertIn(label,chart)
        for text,html in zip(("At least 12.35% (1,235 bps)","At most 12.34% (1,234 bps)","Any rate","Unattainable",
                              "At least 0.00%","At most 100.00%"),r["rates"],strict=True):
            self.assertIn(text,html)
            self.assertIn("No sensitivity scenarios supplied",html)
        for label in ("Incomplete quote coverage","Not available","0.00%","<td>-3.5</td><td>+6</td><td>0</td>"):
            self.assertIn(label,r["partial"])

    def test_owner_analytics_native_evidence_visible(self):
        php=r"""
        require 'src/owner_web.php';
        $verify=static function(bool $ok,string $label) {
            if (!$ok) throw new RuntimeException($label);
        };
        $base=['dataset'=>'payment_attempts','mode'=>'aggregate','window'=>['start'=>1,'end_exclusive'=>10],
            'coverage'=>['retained_records_in_window'=>1,'record_date_coverage_complete'=>true],
            'matched_observations'=>0,'page'=>['rows'=>[['dimensions'=>new stdClass(),'metrics'=>['records'=>0]]],
                'offset'=>0,'returned'=>1,'total'=>1,'next_offset'=>null]];
        $visible=static function(array $data): string {
            $before=$data;
            $html=growthOwnerAnalyticsReport(['view'=>'analytics','command'=>'analytics'],'csrf',null,'fixture',$data);
            if ($before!==$data) throw new RuntimeException('presentation mutated report');
            return preg_replace('~<details\\b[^>]*>.*?</details>~s','',$html);
        };
        $old=$visible($base+['native_evidence_support'=>'unsupported']);
        $new=$visible($base+['native_evidence_support'=>'supported']);
        $unknown=$visible($base+['native_evidence_support'=>null]);
        foreach (['Unsupported'=>$old,'Supported'=>$new,'Unknown'=>$unknown] as $status=>$html) {
            $verify(str_contains($html,'Native evidence: '.$status),'visible '.$status);
            $verify(str_contains($html,'Zero matches do not prove zero occurrences'),'zero caveat');
            $verify(str_contains($html,'Retained records in window before filters: '),'pre-filter coverage');
            $verify(str_contains($html,'Retained records</th>'),'unchanged aggregate');
            $verify(str_contains($html,'Matched observations</span><strong>0</strong>'),'exact zero');
        }
        $verify($old!==$new&&$new!==$unknown,'distinct support states');
        $verify(!str_contains($visible($base),'Native evidence:'),'ordinary result unchanged');
        $empty=$base+['native_evidence_support'=>'supported'];
        $empty['coverage']['retained_records_in_window']=0;
        $verify(str_contains($visible($empty),'No retained records in this window'),'empty source window');
        $rows=$base+['native_evidence_support'=>'supported'];
        $rows['mode']='rows';$rows['matched_observations']=3;
        $rows['page']['rows']=[['native_event_credited'=>1],['native_event_credited'=>0],['native_event_credited'=>null]];
        $rows['page']['returned']=$rows['page']['total']=3;
        $html=$visible($rows);
        $verify(str_contains($html,'Unknown / not available')&&str_contains($html,'>0</span>')&&str_contains($html,'>1</span>'),'positive false unknown');
        $rows['page']['rows']=[];$rows['page']['returned']=$rows['page']['total']=0;$rows['matched_observations']=0;
        $verify(str_contains($visible($rows),'No matching retained observations'),'empty rows');
        $compare=$base+['native_evidence_support'=>'supported','comparison'=>[
            'previous_coverage'=>['retained_records_in_window'=>2,'record_date_coverage_complete'=>true],
            'previous_matched_observations'=>0]];
        $verify(str_contains($visible($compare),'Comparison retained records before filters:'),'previous support context');
        $compare['page']=null;
        $verify(str_contains($visible($compare),'Native evidence: Supported')&&!str_contains($visible($compare),'Report results</h3>'),'drift retains support without page');
        """
        subprocess.run(["php","-r",php],cwd=ROOT,text=True,capture_output=True,check=True)

    def test_owner_exact_primitive_list_representation(self):
        php=r"""
        require 'src/owner_web.php';
        require_once 'src/analytics_native.php';
        $cases=json_decode(stream_get_contents(STDIN),false,512,JSON_THROW_ON_ERROR);
        $checks=0;
        foreach ($cases as $case) {
            $dataset=$case->dataset;$field=$case->field;
            $q=(object)['dataset'=>$dataset,'mode'=>'aggregate','start'=>1,'end_exclusive'=>1000,
                'group_by'=>[$field],'filters'=>(object)[$field=>$case->values]];
            $schema=growthAnalyticsSchema($dataset,'aggregate')['oneOf'][0];
            $list=$schema['properties']->filters['properties']->$field;
            $value=growthOwnerFormValue($list,$case->values);
            if ($case->representation==='lines'&&(!is_array($value)||!isset($value['lines'])))
                throw new RuntimeException('ordinary line editing lost: '.$field);
            if ($case->representation==='json'&&!is_string($value)&&!isset($value['_exact_json']))
                throw new RuntimeException('exact list fallback missing: '.$field);
            $html=growthOwnerFormFields(growthApiObject(['filter'=>$list]),'ws',['filter'=>$value]);
            if (str_contains($html,"\0")) throw new RuntimeException('literal NUL crossed HTML boundary');
            $round=growthOwnerFormRead($schema,growthOwnerFormValue($schema,$q));
            if ($round->filters->$field!==$case->values) throw new RuntimeException('list order/value changed');
            $a=growthAnalyticsInput($q);$b=growthAnalyticsInput($round);
            if ($a!==$b) throw new RuntimeException('query identity changed');
            $state=growthAnalyticsInit($a);$original=growthAnalyticsFinish($state);
            $state=growthAnalyticsInit($b+['expected_result_sha256'=>$original['result_sha256']]);
            $same=growthAnalyticsFinish($state);
            if ($same['page']===null||$same['result_sha256']!==$original['result_sha256'])
                throw new RuntimeException('unchanged observation drifted');
            ++$checks;
        }
        // A genuine additional matching observation must still invalidate
        // continuation. Exercise the actual accumulator, not a forged digest.
        $q=growthAnalyticsInput((object)['dataset'=>'payment_attempts','mode'=>'aggregate',
            'start'=>1,'end_exclusive'=>1000,'filters'=>(object)['provider'=>["fixture\0provider"]],
            'group_by'=>['provider'],'metrics'=>['records']]);
        $empty=growthAnalyticsInit($q);$prior=growthAnalyticsFinish($empty);
        $new=growthAnalyticsInit($q+['expected_result_sha256'=>$prior['result_sha256']]);
        growthAnalyticsEmit($new,['provider'=>"fixture\0provider",'request_at'=>5],null);
        $after=growthAnalyticsFinish($new);
        if ($after['page']!==null||$after['result_sha256']===$prior['result_sha256']||$after['matched_observations']!==1)
            throw new RuntimeException('real observation drift not detected');
        echo growthJson(['checks'=>$checks,'drift'=>true]);
        """
        cases=[
            dict(dataset="purchase_events",field="day",values=["2026-12-01","2026-12-02"],representation="lines"),
            dict(dataset="purchase_events",field="day",values=["2026-12-01\x00"],representation="json"),
            dict(dataset="payment_attempts",field="provider",values=["synthetic\x00provider"],representation="json"),
            dict(dataset="payment_attempts",field="provider",values=["</textarea> &amp;","null"," سلام 日本 🙂","\t"],representation="lines"),
            dict(dataset="payment_attempts",field="provider",values=["","\r","\n","\r\n","\x00","\x01\x7f","سلام"],representation="json"),
            dict(dataset="purchase_events",field="day",values=[],representation="lines"),
            dict(dataset="purchase_events",field="current_cohort",values=[None,"null","","\x00","سلام"],representation="json"),
            dict(dataset="purchase_events",field="customer_id",values=[None,1001],representation="json"),
        ]
        proc=subprocess.run(["php","-r",php],cwd=ROOT,input=json.dumps(cases),
            text=True,capture_output=True)
        self.assertEqual(proc.returncode,0,proc.stderr)
        self.assertEqual(json.loads(proc.stdout),{"checks":len(cases),"drift":True})

    def test_owner_catalog_covers_registered_shapes(self):
        # Discover routes from the authoritative registry, not a copied
        # command list. This is rendering/field coverage, not effect execution.
        php=r"""
        require 'src/owner_web.php';
        $config=['instances'=>['alpha'=>['name'=>'Fixture Alpha'],'peer'=>['name'=>'Other Fixture']]];
        $principal=['name'=>'fixture','capabilities'=>['read','maintain','coordinate'],
            'instances'=>['alpha'=>['actor'=>1,'primary'=>1]]];
        $commands=growthApiCommands();
        $routes=0;$guided=0;$advanced=0;$errors=[];
        $csrf=str_repeat('a',64);
        foreach($commands as $name=>$descriptor) {
            $base=['view'=>'catalog','command'=>$name];
            $cases=[[$base,null]];
            if(isset($descriptor['operations'])) {
                foreach($descriptor['operations'] as $op=>$schema) {
                    $route=$base+['subaction'=>$op];
                    if(isset($schema['oneOf']))
                        foreach($schema['oneOf'] as $index=>$shape)
                            $cases[]=[$route+['variant'=>(string)$index],$shape];
                    else $cases[]=[$route,$schema];
                }
            } else {
                $schema=$descriptor['parameters']['query']['json_schema']??null;
                if(isset($schema['oneOf']))
                    foreach($schema['oneOf'] as $index=>$shape)
                        $cases[]=[$base+['variant'=>(string)$index],$shape];
                elseif($schema!==null) $cases[0]=[$base,$schema];
            }
            foreach($cases as [$route,$expected]) {
                $routes++;
                $html=growthOwnerCatalog($config,$principal,$route,$csrf,null);
                if(!str_contains($html,'Run request')||
                    str_contains($html,'<option value="peer"'))
                    $errors[]=[$route,'console_or_scope'];
                $actual=growthOwnerGuidedSchema($route);
                if(isset($expected['properties'])&&$actual!==$expected)
                    $errors[]=[$route,'schema_mismatch'];
                if($actual===null) {$advanced++;continue;}
                $guided++;
                $label=$route['command']==='operations'&&($route['subaction']??'')==='plan_prepare'?'Prepare plan':'Run guided request';
                if(!str_contains($html,'<button>'.$label.'</button>')||!str_contains($html,'name="web_action" value="run_guided"'))
                    $errors[]=[$route,'guided_form_missing'];
                foreach((array)$actual['properties'] as $key=>$field)
                    if(!str_contains($html,'data-schema-path="typed['.growthOwnerEscape($key).']"'))
                        $errors[]=[$route,'field_missing',$key];
            }
        }
        echo growthJson(['commands'=>count($commands),'routes'=>$routes,
            'guided'=>$guided,'advanced'=>$advanced,'errors'=>$errors]);
        """
        r=json.loads(subprocess.run(["php","-r",php],cwd=ROOT,text=True,
            capture_output=True,check=True).stdout)
        self.assertEqual(r["errors"],[],r)
        self.assertGreaterEqual(r["routes"],r["commands"])
        self.assertGreater(r["guided"],0)
        self.assertEqual(r["routes"],r["guided"]+r["advanced"])
        print("OWNER_CATALOG_STRUCTURE_PASS",json.dumps(r),flush=True)

    def test_owner_opportunity_scope_and_advanced_tools(self):
        php=r"""
        require 'src/owner_web.php';
        $config=['instances'=>['alpha'=>['name'=>'Alpha'],'peer'=>['name'=>'Private peer']]];
        $principal=['name'=>'fixture','capabilities'=>['read'],'instances'=>['alpha'=>[]]];
        $csrf=str_repeat('a',64);
        $catalog=growthOwnerCatalog($config,$principal,['view'=>'catalog','command'=>'campaign_operations','kind'=>'read'],$csrf,null);
        $console=growthOwnerConsolePage($config,$principal,['view'=>'console'],$csrf,null,['ok'=>true,'status'=>'synthetic']);
        $signals=growthOwnerOpportunitySignals('alpha',['A1_repeat_lapsed_38_91'=>['accounts'=>12,'known_reserved'=>2,'known_test'=>null]]);
        echo growthJson([$catalog,$console,$signals]);
        """
        p=subprocess.run(["php","-r",php],cwd=ROOT,text=True,capture_output=True,check=True)
        catalog,console,signals=json.loads(p.stdout)
        self.assertIn("Inspect installed Native support",catalog)
        self.assertIn("Required capability",catalog)
        self.assertNotIn('<option value="peer"',catalog)
        self.assertIn("Console response",console)
        self.assertIn("Clear response",console)
        self.assertIn("Response JSON",console)
        self.assertLess(console.index("Copy JSON"),console.index("Response JSON"))
        self.assertLess(console.index("Clear response"),console.index("Response JSON"))
        self.assertIn('href="#console-response"',console)
        self.assertIn("Discovery counts",signals)
        self.assertIn("Not available",signals)
        self.assertIn("instance=alpha",signals)

    def test_owner_guided_exact_native_draft_round_trip(self):
        php=r"""
        require 'src/owner_web.php';
        $schema=growthApiOperationSchemas()['preview'];
        $native=(object)['id'=>null,'mode'=>'segment','revision'=>null,'title'=>'',
            'definition'=>(object)['kind'=>'all','conditions'=>[(object)['kind'=>'everyone']]]];
        $q=(object)['operation'=>'preview','operation_id'=>str_repeat('a',32),'draft'=>$native,'action'=>'save'];
        $values=growthOwnerFormValue($schema,$q);
        $encoded=growthOwnerFormRead($schema,$values);
        $groupSchema=growthApiObject(['definition'=>growthApiAudienceDefinition()],['definition']);
        $group=(object)['definition'=>(object)['kind'=>'all','conditions'=>[
            (object)['kind'=>'users','ids'=>[1001,1002]],
            (object)['kind'=>'activity','metrics'=>['buy'],'measure'=>'count','operator'=>'between','value'=>0,'upper'=>2,
                'period'=>(object)['kind'=>'rolling','seconds'=>86400]],
            (object)['kind'=>'any','negated'=>true,'conditions'=>[(object)['kind'=>'everyone']]],
        ]]];
        $groupValues=growthOwnerFormValue($groupSchema,$group);
        $groupRound=growthOwnerFormRead($groupSchema,$groupValues);
        $values['draft']['edits']['title']['_text']='Synthetic edit';
        $changed=growthOwnerFormRead($schema,$values);
        $exactSchema=growthApiObject([
            'text'=>['type'=>'string'],'list'=>growthApiList(growthApiEnum(['a','b'])),
            'optional'=>growthApiObject(['items'=>growthApiList(['type'=>'string'])]),
            'false_value'=>['type'=>'boolean'],'zero'=>growthApiInteger(),
            'empty_object'=>growthApiObject([])]);
        $exact=(object)['text'=>'','list'=>['b','a','b'],'optional'=>(object)['items'=>["line
line",""]],
            'false_value'=>false,'zero'=>0,'empty_object'=>(object)[]];
        $form=growthOwnerFormValue($exactSchema,$exact);
        $round=growthOwnerFormRead($exactSchema,$form);
        echo growthJson(['original'=>$q,'encoded'=>$encoded,'changed'=>$changed,'exact'=>$exact,'round'=>$round,
            'html'=>growthOwnerFormFields($schema,'ws',$values),
            'group'=>$group,'group_round'=>$groupRound,'group_html'=>growthOwnerFormFields($groupSchema,'ws',$groupValues)]);
        """
        r=json.loads(subprocess.run(["php","-r",php],cwd=ROOT,text=True,
            capture_output=True,check=True).stdout)
        self.assertEqual(r["original"],r["encoded"])
        expected=json.loads(json.dumps(r["original"]))
        expected["draft"]["title"]="Synthetic edit"
        self.assertEqual(expected,r["changed"])
        self.assertEqual(r["exact"],r["round"])
        self.assertEqual(r["group"],r["group_round"])
        self.assertIn("Combine conditions (ALL / ANY)",r["group_html"])
        self.assertIn("Complete Native audience (JSON)",r["group_html"])
        self.assertIn('name="ws[draft][edits][title][_text]"',r["html"])
        self.assertIn("Original Native definition and identity",r["html"])

    def test_native_commercial_condition_and_payment_forms(self):
        php=r"""
        require 'src/owner_web.php';
        $config=(object)['routes'=>['renew'],'stack'=>false,'segments'=>[7],
            'subject_conditions'=>(object)['kind'=>'all','conditions'=>[
                (object)['kind'=>'subject_auto_renew','value'=>false],
                (object)['kind'=>'subject_remaining_time','operator'=>'between','value'=>0,'upper'=>7200],
                (object)['kind'=>'any','conditions'=>[(object)['kind'=>'subject_ended','value'=>true]]]
            ]],
            'transaction_conditions'=>(object)['kind'=>'transaction_network','value'=>['TRC20'],'negated'=>true],
            'subject_limit'=>0,'public_title'=>"Example\r\nexact"];
        $schema=growthApiObject(['config'=>growthOwnerPromotionConfigSchema('campaign')],['config']);
        $q=(object)['config'=>$config];
        $form=growthOwnerFormValue($schema,$q);
        $round=growthOwnerFormRead($schema,$form);
        $html=growthOwnerFormFields($schema,'ws',$form);
        $future=clone $config;$future->native_future_field=(object)['a'=>false,'b'=>null];
        $futureQ=(object)['config'=>$future];
        $futureRound=growthOwnerFormRead($schema,growthOwnerFormValue($schema,$futureQ));
        $paySchema=growthApiObject(['payment'=>growthApiPaymentChoice()]);
        $payment=(object)['payment'=>(object)['method'=>'wallet','network'=>null]];
        $payRound=growthOwnerFormRead($paySchema,growthOwnerFormValue($paySchema,$payment));
        $audSchema=growthApiObject(['definition'=>growthApiAudienceDefinition()],['definition']);
        $aud=(object)['definition'=>(object)['kind'=>'payment_lifecycle','basis'=>'event',
            'status'=>'credited','operator'=>'at_least','value'=>1,
            'period'=>(object)['kind'=>'rolling','seconds'=>86400]]];
        $audRound=growthOwnerFormRead($audSchema,growthOwnerFormValue($audSchema,$aud));
        $distribution=growthCommercialDistributionValues(['ordinary'=>[
            'order_id'=>8,'offer'=>['id'=>9],'final_price_toman'=>null,'conditional_price_toman'=>40,
            'payment'=>['selected'=>['method'=>'nowpayments','network'=>null,'network_known'=>false]]
        ]],['ordinary_order_id','ordinary_offer_id','ordinary_final_price_toman','ordinary_conditional_price_toman','ordinary_payment_network_known','ordinary_payment_network']);
        echo growthJson(['q'=>$q,'round'=>$round,'html'=>$html,'future'=>$futureQ,'future_round'=>$futureRound,
            'payment'=>$payment,'pay_round'=>$payRound,'aud'=>$aud,'aud_round'=>$audRound,'distribution'=>$distribution]);
        """
        r=json.loads(subprocess.run(["php","-r",php],cwd=ROOT,text=True,
            capture_output=True,check=True).stdout)
        self.assertEqual(r["q"],r["round"])
        self.assertEqual(r["future"],r["future_round"])
        self.assertEqual(r["payment"],r["pay_round"])
        self.assertEqual(r["aud"],r["aud_round"])
        self.assertIn("Target subscription conditions",r["html"])
        self.assertIn("Transaction conditions",r["html"])
        self.assertEqual(r["distribution"],dict(ordinary_order_id=8,ordinary_offer_id=9,
            ordinary_final_price_toman=None,ordinary_conditional_price_toman=40,
            ordinary_payment_network_known=False,ordinary_payment_network=None))

    def test_owner_draft_edit_intents_and_exact_text(self):
        php=r"""
        require 'src/owner_web.php';
        $schema=growthApiOperationSchemas()['preview']['properties']->draft;
        $base=(object)['mode'=>'coupon','id'=>12,'revision'=>str_repeat('a',64),
            'title'=>"Summer\r\ncampaign \u{0633}\u{0644}\u{0627}\u{0645}",'code'=>'EXACT',
            'config'=>(object)[],'type'=>'percent','amount'=>10,'remaining'=>20,'original_remaining'=>20,
            'remaining_changed'=>false,'start'=>1700000000,'end'=>null,'schedule_changed'=>false];
        $form=growthOwnerFormValue($schema,$base);
        $unchanged=growthOwnerDraftRead($form);
        $html=growthOwnerDraftFields('draft',$form);
        $quota=$form;$quota['edits']['remaining']='10';
        $changed=growthOwnerDraftRead($quota);
        $quota['edits']['remaining']='20';
        $reverted=growthOwnerDraftRead($quota);
        $saved=growthOwnerFormValue($schema,$changed);
        $savedRetained=growthOwnerDraftRead($saved);
        $saved['edits']['remaining']='20';
        $savedReverted=growthOwnerDraftRead($saved);
        $schedule=$form;$schedule['edits']['schedule_edit']['end']='1700003600';
        $time=growthOwnerDraftRead($schedule);
        $explicit=$form;$explicit['edits']['schedule_edit']['replace_unchanged']='true';
        $sameTime=growthOwnerDraftRead($explicit);
        $relative=clone $base;$relative->id=null;$relative->revision=null;
        $relative->start=0;$relative->relative_duration=3600;$relative->schedule_changed=true;
        $relativeForm=growthOwnerFormValue($schema,$relative);
        $relativeRound=growthOwnerDraftRead($relativeForm);
        $relativeForm['edits']['schedule_edit']['end_rule']['choices'][0]['relative_duration']='7200';
        $relativeEdited=growthOwnerDraftRead($relativeForm);
        $relativeForm['edits']['schedule_edit']['end_rule']=['variant'=>'1','choices'=>[1=>['kind'=>'"absolute"','end'=>'1700003600']]];
        $absoluteEdited=growthOwnerDraftRead($relativeForm);
        $text=$form;$text['edits']['title']['_exact_json']=growthJson("Edited\rline\nnext\r\n");
        $exact=growthOwnerDraftRead($text);
        $plain=clone $base;$plain->title='Plain';$plain->code='';
        $plainForm=growthOwnerFormValue($schema,$plain);
        $plainForm['edits']['title']['_text']="New\r\nordinary";
        $plainEdited=growthOwnerDraftRead($plainForm);
        echo growthJson(compact('base','unchanged','html','changed','reverted','savedRetained',
            'savedReverted','time','sameTime','relative','relativeRound','relativeEdited','absoluteEdited','exact','plainEdited'));
        """
        r=json.loads(subprocess.run(["php","-r",php],cwd=ROOT,text=True,
            capture_output=True,check=True).stdout)
        base=r["base"]
        self.assertEqual(r["unchanged"],base)
        self.assertEqual(r["changed"],dict(base,remaining=10,remaining_changed=True))
        self.assertEqual(r["savedRetained"],r["changed"])
        self.assertEqual(r["reverted"],base)
        self.assertEqual(r["savedReverted"],base)
        self.assertEqual(r["time"],dict(base,end=1700003600,schedule_changed=True))
        self.assertEqual(r["sameTime"],dict(base,schedule_changed=True))
        self.assertEqual(r["relativeRound"],r["relative"])
        self.assertEqual(r["relativeEdited"],dict(r["relative"],relative_duration=7200))
        absolute=dict(r["relative"],end=1700003600)
        del absolute["relative_duration"]
        self.assertEqual(r["absoluteEdited"],absolute)
        self.assertEqual(r["exact"],dict(base,title="Edited\rline\nnext\r\n"))
        self.assertEqual(r["plainEdited"],dict(base,title="New\nordinary",code=""))
        self.assertIn('name="draft[edits][title][_exact_json]"',r["html"])
        self.assertNotIn('name="draft[edits][remaining_changed]"',r["html"])
        self.assertNotIn('name="draft[edits][schedule_changed]"',r["html"])

    def test_owner_read_continuation_is_immutable_and_scoped(self):
        php=r"""
        require 'src/owner_web.php';
        $session=['owner_proof'=>'fixture','csrf'=>str_repeat('a',64)];
        $request=growthOwnerConsoleRequest(['command'=>'customers','instance'=>'fixture','query'=>(object)[
            'filters'=>(object)['cohorts'=>['future_سلام'],'marketing_enabled'=>false,'min_spend_toman'=>0],
            'sort'=>'spend','direction'=>'desc','offset'=>1]]);
        $first=growthOwnerRememberReadContext($session,'customers','customers',$request);
        $same=growthOwnerRememberReadContext($session,'customers','customers',$request);
        $other=growthOwnerRememberReadContext($session,'another_workspace','customers',$request);
        $restored=growthOwnerRestoreReadContext($session,'customers','customers',$first);
        $failures=[];
        foreach ([[$session,'another_workspace','customers',$first],
                   [$session,'customers','customer',$first],
                   [['owner_proof'=>'fixture','csrf'=>str_repeat('b',64)],'customers','customers',$first],
                   [$session,'customers','customers','invalid']] as [$scope,$view,$command,$id]) {
            try {growthOwnerRestoreReadContext($scope,$view,$command,$id);$failures[]=false;}
            catch(RuntimeException $e) {$failures[]=$e->getMessage();}
        }
        $mutation=growthOwnerConsoleRequest(['command'=>'operations','method'=>'POST','instance'=>'fixture',
            'body'=>(object)['action'=>'prepare']]);
        echo growthJson(['same'=>$same===$first,'other'=>$other!==$first,'size'=>count($session['read_contexts']),
            'request'=>$request,'restored'=>$restored,'failures'=>$failures,
            'mutation_eligible'=>growthOwnerReadContextEligible('operations',$mutation)]);
        """
        r=json.loads(subprocess.run(["php","-r",php],cwd=ROOT,text=True,
            capture_output=True,check=True).stdout)
        self.assertTrue(r["same"])
        self.assertTrue(r["other"])
        self.assertEqual(r["size"],2)
        self.assertEqual(r["request"],r["restored"])
        self.assertEqual(r["failures"],["owner_continuation_unavailable"]*4)
        self.assertFalse(r["mutation_eligible"])

    def test_owner_response_preserves_typed_json(self):
        # The Owner presentation layer must preserve actual JSON objects
        # and lists, including empty dimension maps and technical evidence.
        php=r"""
        require 'src/owner_web.php';
        $config=['instances'=>['fixture'=>['name'=>'Fixture']]];
        $principal=['name'=>'fixture','capabilities'=>['read'],'instances'=>['fixture'=>[]]];
        $route=['view'=>'catalog','command'=>'openapi'];
        $post=['web_action'=>'run_request','command'=>'openapi','method'=>'GET'];
        [,$owner]=growthOwnerWebAction($config,$principal,$route,$post);
        $api=growthDispatchRequest($config,$principal,'openapi',null,'GET')['body'];
        $row=['dimensions'=>(object)[],'metrics'=>['count'=>0],'flags'=>[]];
        $result=['ok'=>true,'instance'=>'fixture','intent'=>(object)[
            'operation_id'=>str_repeat('a',32),'request'=>(object)['record'=>(object)[]]],
            'page'=>['rows'=>[$row],'rows_sha256'=>hash('sha256',growthJson([$row]))]];
        $error=['ok'=>false,'intent'=>(object)['last_error'=>(object)['code'=>'test_error','stage'=>'test']]];
        echo growthJson(['owner'=>$owner,'api'=>$api,'result'=>$result,
            'html'=>growthOwnerResult($result),'error'=>growthOwnerError($error)]);
        """
        from html import unescape
        import re,hashlib
        r=json.loads(subprocess.run(["php","-r",php],cwd=ROOT,text=True,
            capture_output=True,check=True).stdout)
        self.assertEqual(r["owner"],r["api"])
        text=re.search(r'<summary>Response JSON</summary><pre>(.*?)</pre>',r["html"],re.S)
        self.assertIsNotNone(text)
        displayed=json.loads(unescape(text.group(1)))
        self.assertEqual(displayed,r["result"])
        self.assertEqual(displayed["page"]["rows"][0]["dimensions"],{})
        self.assertEqual(displayed["page"]["rows"][0]["flags"],[])
        self.assertEqual(displayed["page"]["rows_sha256"],hashlib.sha256(json.dumps(displayed["page"]["rows"],separators=(",",":")).encode()).hexdigest())
        self.assertIn("Open operation",r["html"])
        self.assertEqual(r["error"],"test_error (test)")

    def test_owner_overview_exact_partial_and_unknown(self):
        php=r"""
        require 'src/owner_web.php';
        $row=['snapshot_semantics_current'=>true,'freshness'=>'stale',
            'name'=>'<script>unsafe</script>','source_cutoff'=>1700000000,
            'lifecycle'=>(object)['totals'=>(object)['users'=>PHP_INT_MAX,'paid_history'=>0,
                'buy_sales30'=>PHP_INT_MAX,'renew_sales30'=>1,'addon_sales30'=>0]]];
        $other=$row;
        $old=array_replace($row,['snapshot_semantics_current'=>false,'freshness'=>'last_good_previous_semantics']);
        $missing=['snapshot_semantics_current'=>null,'freshness'=>'unavailable'];
        $rows=['one'=>$row,'two'=>$other,'old'=>$old,'missing'=>$missing];
        $out=['ok'=>false,'instances'=>(object)$rows];
        echo growthJson([
            'exact'=>growthOwnerOverviewAggregate($rows,fn($r)=>growthOwnerOverviewMetric($r,['users'])),
            'net'=>growthOwnerOverviewMetric($row,['buy_sales30','renew_sales30','addon_sales30']),
            'zero'=>growthOwnerOverviewAggregate($rows,fn($r)=>growthOwnerOverviewMetric($r,['paid_history'])),
            'unknown'=>growthOwnerOverviewAggregate($rows,fn($r)=>growthOwnerOverviewMetric($r,['paid_no_valid'])),
            'empty'=>growthOwnerOverviewAggregate([],fn($r)=>0),
            'html'=>growthOwnerOverviewBusiness($out,null,null,4,null),
            'bar'=>growthOwnerOverviewBar(0,0),
            'no_bar'=>growthOwnerOverviewBar(null,0),
            'review'=>growthOwnerOverviewReview(['one'=>['review_report'=>['periods'=>['current'=>['financial_coverage_complete'=>false]]]]])
        ]);
        """
        r=json.loads(subprocess.run(["php","-r",php],cwd=ROOT,text=True,capture_output=True,check=True).stdout)
        self.assertEqual(r["exact"],["18446744073709551614",2])
        self.assertEqual(r["net"],"9223372036854775808")
        self.assertEqual(r["zero"],[0,2])
        self.assertEqual(r["unknown"],[None,0])
        self.assertEqual(r["empty"],[None,0])
        self.assertIn("Known subtotal",r["html"])
        self.assertIn("18,446,744,073,709,551,614",r["html"])
        self.assertIn("Not available",r["html"])
        self.assertIn("Previous / unverified definition",r["html"])
        self.assertIn("Stale",r["html"])
        self.assertIn("&lt;script&gt;unsafe&lt;/script&gt;",r["html"])
        self.assertNotIn("<script>unsafe</script>",r["html"])
        self.assertIn('width="0.000000"',r["bar"])
        self.assertNotIn("<svg",r["no_bar"])
        self.assertIn("Incomplete",r["review"])
        self.assertIn("Unknown",r["review"])

    def test_typed_plan_contract(self):
        php=r"""
        require 'src/application.php';
        $in=json_decode(stream_get_contents(STDIN),false,512,JSON_THROW_ON_ERROR);
        $results=[];
        foreach ($in as $q) {
            try {$r=growthIntentInput(growthJson($q));$results[]=['method'=>growthIntentMethod($r),'request'=>$r];}
            catch(Throwable $e) {$results[]=['error'=>$e->getMessage()];}
        }
        echo growthJson($results);
        """
        a,b,c=("a"*32,"b"*32,"c"*32)
        request=dict(operation="preview",operation_id=a,action="apply",draft={"mode":"segment"})
        dependent=dict(operation="transition",operation_id=b,action="preview",mode="segment",transition="archive",id=None)
        steps=[dict(operation_id=a,request=request),dict(operation_id=b,request=dependent,depends_on=[a],
                bindings=[{"from":a,"target":"id"}]),dict(operation_id=c,request=None,missing_input="Choose terms")]
        plan=dict(action="plan_prepare",plan_id="d"*32,title="Example",steps=steps)
        import copy
        cases=[plan,dict(action="plan_inspect",plan_id=plan["plan_id"]),dict(action="plan_list"),
            dict(action="plan_continue",plan_id=plan["plan_id"],revision=APPROVAL)]
        for mutate in (
            lambda q:q["steps"][1]["bindings"][0].update(target="operation_id"),
            lambda q:q["steps"][1]["bindings"][0].update(from_="e"*32),
            lambda q:q["steps"][1].update(depends_on=[c]),
            lambda q:q["steps"][1]["request"].update(id=5),
            lambda q:q["steps"][1]["request"].update(operation_id=a),
            lambda q:q["steps"][2].pop("missing_input"),
            lambda q:q["steps"][0]["request"].update(operation="execute",approval=APPROVAL),
            lambda q:q["steps"][0].update(operation_id=b)):
            invalid=copy.deepcopy(plan);mutate(invalid);cases.append(invalid)
        result=json.loads(subprocess.run(["php","-r",php],cwd=ROOT,input=json.dumps(cases),
            text=True,capture_output=True,check=True).stdout)
        self.assertEqual([r["method"] for r in result[:4]],["POST","GET","GET","POST"])
        self.assertTrue(all("error" in r for r in result[4:]),result)

    def test_shared_dispatch_transport_and_scope(self):
        php=r"""
        require 'src/dispatch.php';
        $config=['instances'=>['alpha'=>['name'=>'Alpha'],'beta'=>['name'=>'Beta']]];
        $reader=['name'=>'reader','capabilities'=>['read'],'instances'=>['alpha'=>[]]];
        $actor=['name'=>'actor','capabilities'=>['read','coordinate'],
            'instances'=>['alpha'=>['actor'=>1,'primary'=>1]]];
        $call=static function(?array $p,$command,$instance,$method,$params=[],$body=null,$transport='api')use($config) {
            try {return growthDispatchRequest($config,$p,$command,$instance,$method,$params,$body,$transport);}
            catch (GrowthDispatchFailure $e) {return ['status'=>$e->status,'code'=>$e->getMessage(),'allow'=>$e->allow];}
        };
        $q=['query'=>'{"index":true}'];
        echo growthJson([
            'api'=>$call($reader,'capabilities',null,'GET',$q),
            'cli'=>$call($reader,'capabilities',null,null,$q,null,'cli'),
            'web'=>$call($reader,'capabilities',null,'GET',$q,null,'web'),
            'local'=>$call(null,'capabilities',null,null,$q,null,'cli'),
            'unauth_api'=>$call(null,'capabilities',null,'GET',$q),
            'unauth_web'=>$call(null,'capabilities',null,'GET',$q,null,'web'),
            'unauth_cli_coordinate'=>$call(null,'operations','alpha',null,[],'{"action":"list"}','cli'),
            'forbidden_instance'=>$call($reader,'status','beta','GET'),
            'forbidden_maintain'=>$call($reader,'refresh','alpha','POST'),
            'forbidden_coordinate'=>$call($reader,'operations','alpha','GET',['query'=>'{"action":"list"}']),
            'bad_method'=>$call($reader,'status','alpha','POST'),
            'bad_intent_method'=>$call($actor,'operations','alpha','POST',[],'{"action":"list"}'),
            'ambiguous_intent'=>$call($actor,'operations','alpha','POST',['query'=>'{}'],'{"action":"list"}'),
            'invalid_cli_intent'=>$call($actor,'operations','alpha',null,[],'{}','cli'),
            'ambiguous_analytics'=>$call($reader,'analytics','alpha','POST',['query'=>'{}'],'{}'),
            'operation_discovery_api'=>$call($reader,'campaign_operations','alpha','POST',[],'{"operation":"capabilities"}'),
            'operation_discovery_cli'=>$call($reader,'campaign_operations','alpha',null,[],'{"operation":"capabilities"}','cli'),
            'openapi'=>$call($reader,'openapi',null,'GET')
        ]);
        """
        result=json.loads(subprocess.run(["php","-r",php],cwd=ROOT,text=True,
            capture_output=True,check=True).stdout)
        self.assertEqual(result["api"],result["cli"])
        self.assertEqual(result["api"],result["web"])
        self.assertEqual(set(result["api"]["body"]["instances"]),{"alpha"})
        self.assertEqual(set(result["local"]["body"]["instances"]),{"alpha","beta"})
        self.assertEqual(result["operation_discovery_api"],result["operation_discovery_cli"])
        self.assertEqual(result["openapi"]["body"]["document"]["openapi"],"3.0.3")
        for key,code,status in [
            ("unauth_api","authentication_required",401),
            ("unauth_web","authentication_required",401),
            ("unauth_cli_coordinate","authentication_required",401),
            ("forbidden_instance","instance_not_authorized",403),
            ("forbidden_maintain","capability_not_authorized",403),
            ("forbidden_coordinate","capability_not_authorized",403),
            ("bad_method","method_not_allowed",405),
            ("bad_intent_method","method_not_allowed",405),
            ("ambiguous_intent","intent_ambiguous_query",400),
            ("ambiguous_analytics","analytics_ambiguous_query",400)
        ]:
            self.assertEqual((result[key]["code"],result[key]["status"]),(code,status),key)
        self.assertEqual(result["bad_method"]["allow"],["GET"])
        self.assertEqual(result["bad_intent_method"]["allow"],["GET"])
        self.assertEqual(result["invalid_cli_intent"]["body"]["error"]["code"],"intent_action_unknown")


if __name__=="__main__":
    unittest.main()
