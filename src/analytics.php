<?php
declare(strict_types=1);
require_once __DIR__.'/operational_facts.php';
require_once __DIR__.'/api_contract.php';

// The semantic catalogue describes normalized evidence, never database
// identifiers or expressions supplied by a client.
function growthAnalyticsDatasets(): array {
    $id=['type'=>'integer','format'=>'int64','minimum'=>1,'nullable'=>true];
    $num=['type'=>'integer','format'=>'int64','minimum'=>0];
    $str=['type'=>'string'];
    $dims=[
        'customer_id'=>$id,'event_id'=>growthApiInteger(1),
        'request_at'=>growthApiInteger(1),
        'source_kind'=>growthApiEnum(['legacy','checkout','automatic_renewal']),
        'route'=>growthApiEnum(GROWTH_PURCHASE_ROUTES),
        'plan_id'=>$id,'server_id'=>$id,
        'owner_status'=>growthApiEnum(['missing','legacy_uid_only','current','different_native_owner']),
        'account_attribution'=>growthApiEnum(['current_native','compatible_legacy_uid','different_native_owner','unknown_identity','legacy_registration_unknown','legacy_before_registration','native_before_registration'])+['description'=>'P11 current-account attribution. Compatible legacy UID is not sealed native row ownership.'],
        'year'=>$str+['description'=>'Local Gregorian year.'],'month'=>$str+['description'=>'Local Gregorian YYYY-MM.'],'iso_week'=>$str+['description'=>'Local ISO week year and week (YYYY-Www).'],'day'=>$str+['description'=>'Local Gregorian YYYY-MM-DD.'],
        'iso_weekday'=>['type'=>'integer','minimum'=>1,'maximum'=>7,'description'=>'ISO weekday: Monday=1, Sunday=7.'],
        'hour'=>['type'=>'integer','minimum'=>0,'maximum'=>23,'description'=>'Local wall-clock hour of day; DST repeated hours share a bucket.'],
        'net_toman'=>$num,
    ];
    foreach (growthAnalyticsProfileFields() as $field=>$owner)
        $dims[$field]=$str+['nullable'=>true,'description'=>'Current P8 profile '.$owner.' at the source cutoff for a compatible current account. Null for unavailable or incompatible owner. Not historical cohort membership.'];
    $dims+=['quote_evidence'=>$str,'quantity_evidence'=>$str,'promotion_split_evidence'=>$str];
    $fields=$dims+['gross_toman'=>$num+['nullable'=>true],
        'refund_toman'=>$num+['nullable'=>true],
        'aggregation_quantity'=>$num+['nullable'=>true],
        'units'=>['type'=>'object','description'=>'Existing purchased_volume per-event unit evidence.']];
    $metrics=[
        'positive_events'=>'Observed retained positive service events, not units or attempts.',
        'net_toman'=>'Observed retained positive service net in Toman, after recorded refunds.',
        'distinct_known_accounts'=>'Observed distinct numeric customer IDs and exact count when coverage permits.',
        'retained_units'=>'Known retained units and count of events with unknown quantity.'
    ];
    $bases=['purchased'=>'Original retained purchased allowance before promotional benefits; legacy units may be recorded invoice proxies.',
        'effective'=>'Recorded effective allowance including benefits, where the retained quote and quantity support it.',
        'bonus'=>'Additional allowance above the original amount, where retained promotion evidence supports the split.'];
    foreach (GROWTH_PURCHASE_DIMENSIONS as $unit) {
        $basis=explode('_',$unit,2)[0];
        $metrics[$unit]=$bases[$basis].' '.(str_ends_with($unit,'_bytes')?'Bytes.':'Seconds.').' Not actual consumption.';
    }
    $sequence=[
        'previous_plan_id'=>$id,'previous_server_id'=>$id,
        'previous_request_at'=>growthApiInteger(1),'previous_route'=>growthApiEnum(GROWTH_PURCHASE_ROUTES),
        'previous_source_kind'=>$dims['source_kind'],'previous_event_id'=>$dims['event_id'],
        'previous_account_attribution'=>$dims['account_attribution'],'previous_net_toman'=>$num,
        'gap_seconds'=>growthApiInteger(1)
    ];
    $calendar=array_intersect_key($dims,array_flip(['year','month','iso_week','day','iso_weekday','hour']));
    return [
        'purchase_events'=>['source'=>'retained_purchases','grain'=>'One retained positive service sale; source_kind and event_id together identify the retained event within its instance.',
            'dimensions'=>$dims,'fields'=>$fields,'metrics'=>$metrics],
        'purchase_sequences'=>['source'=>'retained_purchases','grain'=>'One pair of consecutive observed eligible retained positive purchases on a current account; later event supplies financial/unit metrics. Not proof of actual entitlement migration.',
            'dimensions'=>$dims+$sequence,'fields'=>$fields+$sequence,'metrics'=>$metrics+[
                'mean_gap_seconds'=>'Mean elapsed seconds over matched observed pairs.',
                'gap_net_pearson'=>'Pearson correlation of elapsed seconds and later event net; null for insufficient pairs or constant variables.'
            ]]
    ]+growthOperationalAnalyticsDatasets($calendar);
}

/** Dataset-level vocabulary describes the actual native retained grain.
 * A reference or recorded stage is not a successful service sale. */
function growthOperationalAnalyticsDatasets(array $calendar): array {
    $id=growthApiInteger(1)+['nullable'=>true];
    $flag=['type'=>'integer','minimum'=>0,'maximum'=>1];
    $base=['customer_id'=>$id,'event_id'=>growthApiInteger(1),'request_at'=>growthApiInteger(1)]+$calendar;
    $route=growthApiEnum(GROWTH_OPERATIONAL_ROUTES);
    $nullableFlag=$flag+['nullable'=>true];
    $linkedPayment=growthApiEnum([...GROWTH_OPERATIONAL_PAYMENT_STAGES,'other'])+['nullable'=>true,'description'=>'Current stage of the directly linked retained payment attempt; null if no retained link.'];
    $linkedService=growthApiEnum([...GROWTH_OPERATIONAL_SERVICE_STAGES,'other'])+['nullable'=>true,'description'=>'Current stage of the directly linked retained service operation; null if no retained link.'];
    $invoiceStage=growthApiEnum([...GROWTH_OPERATIONAL_INVOICE_STATES,'other'])+['nullable'=>true];
    $paymentObservation=growthApiEnum(GROWTH_OPERATIONAL_PAYMENT_OBSERVATIONS)+['description'=>'Native admitted financial claim versus retained active attempt, recorded payment, closed or unknown evidence; waiting_recorded is not verified live payment availability.'];
    $uidMatch=$nullableFlag+['description'=>'Linked operation numeric UID agrees with invoice UID; null if no retained operation. Not proof of original owner or valid settlement.'];
    $current=$flag+['description'=>'A currently registered numeric UID exists; not proof of original row ownership.'];
    $link=$flag+['description'=>'A retained reference exists; not validation of the linked operation or ledger.'];
    $metrics=['records'=>'Number of matching retained records of this dataset grain, not successful sales or historical transitions.',
        'distinct_known_accounts'=>'Distinct observed numeric customer IDs. Exact only for retained window records with usable identities and dates.'];
    $defs=[
        'checkout_intents'=>['grain'=>'One retained service-related invoice/request row (including historical paid invoices). Not all checkout starts; window uses pays.request_date, status is current retained state.',
            'dimensions'=>['route'=>$route,'stage'=>growthApiEnum([...GROWTH_OPERATIONAL_INVOICE_STATES,'other']),
                'plan_id'=>$id,'server_id'=>$id,'operation_id'=>$id,'current_uid_present'=>$current,
                'open_draft'=>$flag,'failed_invoice_marker'=>$flag,'historical_paid_marker'=>$flag,'linked_operation'=>$link,
                'payment_attempt_id'=>$id,'linked_payment_stage'=>$linkedPayment,'payment_observation'=>$paymentObservation,'pending_payment'=>$flag,'linked_service_stage'=>$linkedService,'operation_uid_matches'=>$uidMatch]],
        'payment_attempts'=>['grain'=>'One retained Native payment attempt with its invoice. Window uses attempt created_at; stage and reference markers reflect the current retained row, not an event timeline.',
            'dimensions'=>['route'=>$route,'stage'=>growthApiEnum([...GROWTH_OPERATIONAL_PAYMENT_STAGES,'other']),
                'provider'=>['type'=>'string','description'=>'Native credit-method registry key, otherwise other.'],
                'pay_row_id'=>$id,'operation_id'=>$id,'plan_id'=>$id,'server_id'=>$id,'current_uid_present'=>$current,
                'pending_payment'=>$flag,'payment_observation'=>$paymentObservation,'wallet_credit_reference'=>$link,'linked_operation'=>$link,
                'invoice_stage'=>$invoiceStage,'linked_service_stage'=>$linkedService,'operation_uid_matches'=>$uidMatch,
                'funding_result'=>growthApiEnum([...GROWTH_OPERATIONAL_FUNDING_RESULTS,'other'])+['nullable'=>true,'description'=>'Recorded funding result; not independently verified wallet credit.'],
                'record_updated_at'=>$id+['description'=>'Last recorded update, not completion time.']]],
        'service_operations'=>['grain'=>'One retained checkout, automatic-renewal or automatic-renewal refusal service operation. Window uses operation created_at; stage and reference markers are not qualified sale/ledger evidence.',
            'dimensions'=>['route'=>$route,'source_kind'=>growthApiEnum(['checkout','automatic_renewal','automatic_renewal_refusal']),
                'stage'=>growthApiEnum([...GROWTH_OPERATIONAL_SERVICE_STAGES,'other']),
                'pay_row_id'=>$id,'plan_id'=>$id+['description'=>'Linked invoice plan, null when not retained/applicable.'],
                'server_id'=>$id,'current_owner_matches'=>$flag,'nonterminal_service'=>$flag,
                'debit_reference'=>$link,'refund_reference'=>$link,'failure_marker'=>$flag,
                'refusal_observation'=>growthApiEnum(['not_refusal','retained_insufficient_funds_refusal','refusal_evidence_unknown'])+['description'=>'Retained Native cancelled renewal refusal markers, not an admitted/funded sale or independently validated quote.'],
                'invoice_stage'=>$invoiceStage,'attempt_count'=>growthApiInteger(),'record_updated_at'=>$id+['description'=>'Last recorded update, not completion time.'],
                'resolved_at'=>$id,'resolution_kind'=>growthApiEnum(['closed','refunded','other'])+['nullable'=>true]]],
        'promotion_redemptions'=>['grain'=>'One retained Native discount redemption (including held, consumed, released, restored). Window uses held_at; terminal timestamps are retained evidence, not a paid service or causal effect.',
            'dimensions'=>['rule_id'=>$id,'operation_id'=>$id,'pay_row_id'=>$id,
                'source_kind'=>growthApiEnum(['service','wallet','gift']),
                'stage'=>growthApiEnum(['held','consumed','released','restored','other']),
                'consumed_at'=>$id,'released_at'=>$id,'restored_at'=>$id,'current_uid_present'=>$current]]
    ];
    $defs['payment_attempts']['dimensions']+=growthOperationalEvidenceFields('payments');
    $defs['service_operations']['dimensions']+=growthOperationalEvidenceFields('operations');
    foreach ($defs as &$d) {
        $d['source']='retained_operational_records';
        $d['dimensions']=$base+$d['dimensions'];
        $d['fields']=$d['dimensions'];
        $d['metrics']=$metrics;
    }
    unset($d);
    $defs['service_operations']['metrics']['native_reward_credits']='Verified credited Wallet reward total over known retained operations, plus known/unknown record counts. Null total when no known evidence.';
    return $defs;
}

function growthAnalyticsProfileFields(): array {
    return ['current_cohort'=>'cohort','current_subscription_behavior'=>'subscription_behavior',
        'current_paid_recency'=>'paid_recency','current_observed_paid_recency'=>'observed_paid_recency'];
}
/** A comparable component is not necessarily additive. This registry
 * maps the ordinary metric outputs, not a new source or accumulator.
 * Rank selectors use the same metric/component paths advertised here. */
function growthAnalyticsComparisonComponents(array $metrics): array {
    $out=[];
    $additive=['positive_events','net_toman','records'];
    foreach ($metrics as $metric) {
        if (in_array($metric,$additive,true))
            $fields=[''=>true];
        elseif ($metric==='distinct_known_accounts') $fields=['observed'=>false,'exact'=>false];
        elseif ($metric==='native_reward_credits') $fields=['known_total_toman'=>true,'known_records'=>true,'unknown_records'=>true];
        elseif ($metric==='retained_units') $fields=['known'=>true,'unknown_quantity_events'=>true];
        elseif (in_array($metric,GROWTH_PURCHASE_DIMENSIONS,true))
            $fields=array_fill_keys(['finite_total','exact_finite_total','finite_events','unknown_events',
                'unlimited_events','nonapplicable_events','none_events','finite_quantity_unknown_events','finite_matched_net_toman'],true);
        elseif (in_array($metric,['mean_gap_seconds','gap_net_pearson'],true)) $fields=[''=>false];
        else continue;
        foreach ($fields as $field=>$sum) {
            $field=$field===''?null:$field;
            $path=$metric.($field===null?'':'.'.$field);
            $out[$path]=['metric'=>$metric,'component'=>$field,'additive'=>$sum,
                'type'=>in_array($metric,['mean_gap_seconds','gap_net_pearson'],true)?'number':'exact_integer',
                'relative'=>$metric!=='gap_net_pearson'];
        }
    }
    return $out;
}
function growthAnalyticsDefaultMetrics(array $d): array {
    return $d['source']==='retained_operational_records'?['records']:['positive_events','net_toman'];
}
function growthAnalyticsDefaultFields(string $name,array $d): array {
    return $d['source']==='retained_operational_records'?
        array_values(array_intersect(['customer_id','event_id','request_at','route','source_kind','stage','rule_id','provider','pay_row_id','operation_id','plan_id','server_id'],array_keys($d['fields']))):
        ['customer_id','source_kind','event_id','request_at','route','server_id','plan_id','net_toman',...($name==='purchase_sequences'?['previous_plan_id','gap_seconds']:[])];
}

function growthAnalyticsSchema(?string $dataset=null,?string $mode=null): array {
    $forms=[];
    foreach (growthAnalyticsDatasets() as $name=>$d) {
        if ($dataset!==null&&$dataset!==$name) continue;
        $filters=[];$ranges=[];
        foreach ($d['dimensions'] as $k=>$s) {
            $filters[$k]=growthApiList($s);
            if ($s['type']==='integer')
                $ranges[$k]=growthApiObject(['min'=>array_replace($s,['nullable'=>false]),'max'=>array_replace($s,['nullable'=>false])])+['minProperties'=>1];
        }
        $base=['dataset'=>growthApiEnum([$name]),'start'=>growthApiInteger(1),'end_exclusive'=>growthApiInteger(1),
            'timezone'=>['type'=>'string','default'=>'UTC','description'=>'IANA timezone for calendar dimensions, e.g. Asia/Tehran.'],
            'filters'=>growthApiObject($filters),'ranges'=>growthApiObject($ranges),
            'limit'=>growthApiInteger(1)+['default'=>50],'offset'=>growthApiInteger()+['default'=>0],
            'page_bytes'=>growthApiInteger(1)+['description'=>'Optional caller-selected budget for serialized page.rows only, not the whole response. A single larger row is returned with an explicit over-budget indicator.'],
            'expected_result_sha256'=>['type'=>'string','pattern'=>'^[a-f0-9]{64}$','description'=>'Optional digest of the previously observed full semantic result. Return a diagnosed drift without rows if it differs. Use the digest from the same instance.'],
            'query_echo'=>growthApiEnum(['full','compact'])+['default'=>'full','description'=>'Compact echo omits filter values, retains counts and query identity; filters are still applied in full.']];
        if ($name==='purchase_sequences') $base['sequence_basis']=growthApiEnum(['all_service','subscription'])+['default'=>'all_service'];
        $required=['dataset','mode','start','end_exclusive'];
        if ($mode===null||$mode==='aggregate') $forms[]=growthApiObject($base+['mode'=>growthApiEnum(['aggregate']),
            'group_by'=>growthApiList(growthApiEnum(array_keys($d['dimensions'])))+['uniqueItems'=>true,'default'=>[]],
            'metrics'=>growthApiList(growthApiEnum(array_keys($d['metrics'])))+['minItems'=>1,'uniqueItems'=>true,'default'=>growthAnalyticsDefaultMetrics($d)],
            'compare_to'=>growthApiObject(['start'=>growthApiInteger(1),'end_exclusive'=>growthApiInteger(1),
                'rank_by'=>growthApiEnum(array_keys(growthAnalyticsComparisonComponents(array_keys($d['metrics']))))],['start','end_exclusive'])+[
                'description'=>'Optional second explicit half-open window in the same source snapshot, identical filters and dimensions. Rank by absolute change in a requested comparable metric/component path; unknown deltas sort last, otherwise canonical grouping order. Unequal or overlapping windows are identified.']],$required);
        if ($mode===null||$mode==='rows') $forms[]=growthApiObject($base+['mode'=>growthApiEnum(['rows']),
            'fields'=>growthApiList(growthApiEnum(array_keys($d['fields'])))+['minItems'=>1,'uniqueItems'=>true,'default'=>growthAnalyticsDefaultFields($name,$d)]],$required);
    }
    return ['oneOf'=>$forms,'description'=>'Explicit half-open epoch window [start,end_exclusive). Dimension filters are exact-value OR within a dimension, AND across dimensions. Ranges are inclusive. Sequence filters apply after observed pair construction. A result digest covers the entire projected result and evidence across pages; re-read if it changes.'];
}

function growthAnalyticsCoverageContract(): array {
    $datasets=['purchase_events','purchase_sequences'];
    $common=['datasets'=>$datasets];
    $operational=['datasets'=>array_keys(growthOperationalAnalyticsDatasets([]))];
    $sequence=['datasets'=>['purchase_sequences'],'returned_for'=>$datasets];
    $count=growthApiInteger();
    $fields=[
        'positive_events_scanned'=>$count+['description'=>'All retained positive service events scanned, including undated and future events.']+$common,
        'uncertain_records_scanned'=>$count+['description'=>'All unresolved potential sales from the shared purchase uncertainty relation, including undated and future records.']+$common,
        'positive_events_in_window'=>$count+['description'=>'Dated retained positive events inside the observation window, before filters or sequence exclusions.']+$common,
        'undated_positive_events'=>$count+['description'=>'Retained positive events without a usable date.']+$common,
        'future_positive_events'=>$count+['description'=>'Retained positive events dated after the source cutoff. Not included in historical observations.']+$common,
        'unknown_native_sale_in_window'=>$count+['description'=>'Unresolved Native potential sales dated inside the observation window.']+$common,
        'undated_uncertainty'=>$count+['description'=>'Unresolved potential sales without a usable date.']+$common,
        'future_uncertainty'=>$count+['description'=>'Unresolved potential sales dated after the source cutoff, counted separately as in P10; neither historical observations nor a historical completeness failure.']+$common,
        'uncertain_sales_before_end'=>$count+['description'=>'Dated unresolved potential sales before the exclusive window end and no later than the source cutoff; includes earlier history before the window start.']+$common,
        'sequence_ineligible_owner_or_date'=>$count+['description'=>'In-window events of the selected basis excluded for current-account identity or registration/date eligibility.']+$sequence,
        'sequence_outside_basis'=>$count+['description'=>'In-window events excluded by the selected sequence basis (all_service or subscription), before account eligibility.']+$sequence,
        'sequence_ambiguous_timestamp_events'=>$count+['description'=>'In-window eligible later events excluded because their timestamp bucket or the preceding eligible bucket has more than one event.']+$sequence,
        'sequence_no_observed_predecessor'=>$count+['description'=>'In-window events at the earliest observed eligible timestamp of their account, with no earlier eligible observation.']+$sequence,
        'financial_date_coverage_complete'=>['type'=>'boolean','description'=>'False when undated positive or uncertain records or unresolved potential sales inside the observation window exist. True does not establish unretained history.']+$common,
        'sequence_population_complete'=>['type'=>'boolean','nullable'=>true,'datasets'=>['purchase_sequences'],
            'description'=>'Always null for this observed-pair dataset: true complete historical sequence population is not established.'],
        'retained_records_scanned'=>$count+['description'=>'All retained records of the dataset grain scanned before filters.']+$operational,
        'retained_records_in_window'=>$count+['description'=>'Retained records with a usable creation/held date inside the requested window.']+$operational,
        'undated_records'=>$count+['description'=>'Retained records without a usable window date.']+$operational,
        'future_records'=>$count+['description'=>'Records with a window date later than the source cutoff, excluded from historical observations.']+$operational,
        'record_date_coverage_complete'=>['type'=>'boolean','description'=>'True when no scanned record has an unusable creation/held date. Does not establish complete historical events.']+$operational,
        'historical_event_population_complete'=>['type'=>'boolean','nullable'=>true,'description'=>'Always null; retained records cannot establish unretained history or all actual transitions.']+$operational
    ];
    return ['scope'=>'Source-wide retained evidence before query filters. Windowed counters use the requested half-open observation window; sequence exclusions use the selected basis. Not filtered population completeness.',
        'applicability'=>'datasets lists applicable datasets; returned_for, when present, lists response datasets instead. Inapplicable returned sequence counters are zero, not evidence of no exclusions.',
        'fields'=>$fields];
}

function growthAnalyticsResultContract(): array {
    $uint=growthApiInteger();$nullable=$uint+['nullable'=>true];
    $wide=['oneOf'=>[$uint,['type'=>'string','pattern'=>'^[0-9]+$']]];
    $unitFields=['finite_total'=>$wide,'exact_finite_total'=>['oneOf'=>[$nullable,['type'=>'string','pattern'=>'^[0-9]+$']]],
        'finite_events'=>$uint,'unknown_events'=>$uint,'unlimited_events'=>$uint,'nonapplicable_events'=>$uint,
        'none_events'=>$uint,'finite_quantity_unknown_events'=>$uint,'finite_matched_net_toman'=>$uint,
        'retained_unit_evidence_complete'=>['type'=>'boolean']];
    $outputs=['records'=>$uint,'positive_events'=>$uint,'net_toman'=>$uint,
        'distinct_known_accounts'=>growthApiObject(['observed'=>$uint,'exact'=>$nullable]),
        'retained_units'=>growthApiObject(['known'=>$uint,'unknown_quantity_events'=>$uint]),
        'mean_gap_seconds'=>['type'=>'number','nullable'=>true],
        'gap_net_pearson'=>['type'=>'number','minimum'=>-1,'maximum'=>1,'nullable'=>true]];
    // A shared output schema for the six unit metrics prevents redundant
    // definitions; each metric names its unit in the canonical registry.
    $unitMetricNames=GROWTH_PURCHASE_DIMENSIONS;
    return [
        'location'=>'instances[instance].analytics',
        'read'=>'Check HTTP status, top-level ok and individual instance errors. Each successful instance supplies source_cutoff, native/schema/query identity and its independent analytics result.',
        'comparison'=>'With compare_to in aggregate mode, each unioned group has metrics (current), previous_metrics and change for comparable scalar/component values in the same nested shape. Absolute delta is an exact signed integer or canonical decimal string for wide integers; statistical deltas and ratios are numerical estimates. Unknown inputs yield null, not zero. Relative change = delta/previous, null for zero or unknown denominator; correlation has absolute change only. contribution_to_total_change is present only for additive components, null for unknown or zero total change; negative or >1 values can be valid. additive_totals mirrors only additive components. Distinct accounts, means and correlations are never summed across groups. Known finite totals/counts are observed, not complete historical populations; exact components stay null when coverage is incomplete. Rank by a selected comparable component path, null deltas last and canonical dimension-key ties. One source snapshot, not causal attribution.',
        'grain'=>'Aggregate page.rows contain dimensions and metrics; row mode returns only selected fields. matched_observations counts matching records, events or observed pairs, page.total counts groups or projected rows.',
        'coverage'=>growthAnalyticsCoverageContract(),
        'units'=>'Toman, bytes and seconds by field name. Wide finite-unit totals may be canonical decimal strings. Per-event units include state, per_unit and retained_total. Unknown is null, not zero. Unlimited is not a finite amount.',
        'paging'=>'Use next_offset until null; check returned against the actual row count, total against accumulated rows, and result_sha256 across pages. The digest excludes pagination, echo and continuity controls. Pass expected_result_sha256 on continuation for server-side drift detection; a mismatch returns ok=false, analytics_result_changed and no page for that instance. Restart or explicitly separate observations; no frozen snapshot is promised.',
        'page_budget'=>'Optional page_bytes budgets the UTF-8 serialized rows array, including brackets and commas, not the query echo, provenance, envelope or transport framing. The next page starts at the first unsent row. A single larger row is returned alone with row_exceeds_byte_budget=true; reduce selected fields if necessary. No imposed page-size ceiling.',
        'page_integrity'=>'page.rows_json_bytes and rows_sha256 identify the canonical CRM JSON encoding of the returned rows array (UTF-8, compact, unescaped Unicode/slashes, Native PHP number encoding). Do not compare a digest of pretty-printed or differently normalized JSON. Page delivery completeness and financial/date coverage are independent.',
        'query_identity'=>'query_sha256 identifies the canonical normalized semantic query. query_echo=compact intentionally omits filter values from query, not from evaluation; filter_counts reports their cardinality. Large filters may be sent as a POST JSON body using the same read capability.',
        'transport'=>'Use GET with an encoded query for small requests, or POST command=analytics with the identical query object as the body. Check HTTP status, transport projection, JSON ok and per-instance errors; never infer completeness from status alone. Prefer server-side aggregation and only necessary detail projections.',
        'execution'=>'source_projection and detail_facts_materialized describe execution work, not missing evidence. Core-only queries do not need retained quote materialization.',
        'native_evidence'=>'When a native_ proof dimension is selected, grouped or filtered in payment_attempts or service_operations, native_evidence_support describes the installed proof contract. Tri-state flags are 1/0/null; support does not imply a known row. Event clocks are independently qualified, not inferred from updates. The observation window still selects retained records by original creation date, not event date. Current and historical facts must not be conflated. No provider calls.',
        'interpretation'=>'Distinct account counts are not additive across groups or bots. Operational rows use retained record creation/held dates and current stages; linkage/reference markers are not ledger or completed-sale evidence. Purchase pairs are observed retained events, not confirmed migrations or causal effects. Current refund evidence is not historical-as-of data; forecasts require a separate model and holdout.',
        'metric_outputs'=>$outputs,
        'comparison_components'=>growthAnalyticsComparisonComponents([...array_keys($outputs),...$unitMetricNames]),
        'unit_metric_names'=>$unitMetricNames,'unit_metric_output'=>growthApiObject($unitFields),
        'row_unit_output'=>growthApiObject(array_fill_keys(GROWTH_PURCHASE_DIMENSIONS,growthApiObject([
            'state'=>growthApiEnum(['finite','unknown','unlimited','nonapplicable','none']),
            'per_unit'=>$nullable,'retained_total'=>['oneOf'=>[$nullable,['type'=>'string','pattern'=>'^[0-9]+$']]]
        ])))
    ];
}
function growthAnalyticsDiscovery(?string $dataset=null,?string $mode=null,bool $index=false,?array $metricFocus=null): array {
    $sets=growthAnalyticsDatasets();
    if ($dataset!==null) $sets=[$dataset=>$sets[$dataset]];
    $result=growthAnalyticsResultContract();
    $metrics=[];$examples=[];
    foreach ($sets as $name=>$d) {
        $seq=$name==='purchase_sequences';
        $operational=$d['source']==='retained_operational_records';
        $selected=$metricFocus??array_keys($d['metrics']);
        $metrics+=array_fill_keys($selected,true);
        $query=['dataset'=>$name,'mode'=>$mode??'aggregate','start'=>1791000000,'end_exclusive'=>1796000000,'timezone'=>'Asia/Tehran'];
        if ($operational) {
            if ($query['mode']==='rows') {
                $query['fields']=['customer_id','event_id','request_at','stage'];
                $sample=['customer_id'=>123,'event_id'=>7,'request_at'=>1793000000,'stage'=>$d['dimensions']['stage']['enum'][0]];
            } else {
                $query['group_by']=['stage'];$query['metrics']=$metricFocus??growthAnalyticsDefaultMetrics($d);
                $sample=['dimensions'=>['stage'=>$d['dimensions']['stage']['enum'][0]],
                    'metrics'=>array_intersect_key(['records'=>3,'distinct_known_accounts'=>['observed'=>3,'exact'=>null]],array_fill_keys($query['metrics'],true))];
            }
        } elseif ($query['mode']==='rows') {
            $query['fields']=$seq?['customer_id','previous_plan_id','plan_id','gap_seconds','net_toman']:['customer_id','request_at','plan_id','net_toman'];
            $sample=$seq?['customer_id'=>123,'previous_plan_id'=>7,'plan_id'=>8,'gap_seconds'=>2592000,'net_toman'=>150000]:
                ['customer_id'=>123,'request_at'=>1793000000,'plan_id'=>8,'net_toman'=>150000];
        } else {
            $query['group_by']=$seq?['previous_plan_id','plan_id']:['iso_weekday','hour'];
            $query['metrics']=$metricFocus??($seq?['positive_events','mean_gap_seconds','gap_net_pearson']:['positive_events','net_toman']);
            $values=['positive_events'=>3,'net_toman'=>450000,'distinct_known_accounts'=>['observed'=>3,'exact'=>null],
                'retained_units'=>['known'=>3,'unknown_quantity_events'=>0],
                'mean_gap_seconds'=>2592000,'gap_net_pearson'=>0.4]+array_fill_keys(GROWTH_PURCHASE_DIMENSIONS,[
                    'finite_total'=>0,'exact_finite_total'=>null,'finite_events'=>0,'unknown_events'=>3,
                    'unlimited_events'=>0,'nonapplicable_events'=>0,'none_events'=>0,'finite_quantity_unknown_events'=>0,
                    'finite_matched_net_toman'=>0,'retained_unit_evidence_complete'=>false]);
            $sample=['dimensions'=>$seq?['previous_plan_id'=>7,'plan_id'=>8]:['iso_weekday'=>1,'hour'=>12],
                'metrics'=>array_intersect_key($values,array_fill_keys($query['metrics'],true))];
        }
        if ($seq) $query['sequence_basis']='subscription';
        $examples[$name]=['query'=>$query,'note'=>'Synthetic example, not live data. Replace epochs with the intended window; end_exclusive must not exceed live source cutoff + 1.'];
        if (!$index) $examples[$name]['result_fragment']=['coverage'=>$operational?['record_date_coverage_complete'=>false,'historical_event_population_complete'=>null]:
                ['financial_date_coverage_complete'=>false]+($seq?['sequence_population_complete'=>null]:[]),
            'page'=>['rows'=>[$sample]]];
        if ($index) $sets[$name]=['grain'=>$d['grain'],'dimensions'=>array_keys($d['dimensions']),
            'metrics'=>array_keys($d['metrics']),'fields'=>array_keys($d['fields'])];
        else {
            if ($metricFocus!==null) $sets[$name]['metrics']=array_intersect_key($d['metrics'],array_fill_keys($selected,true));
            if ($mode==='aggregate') unset($sets[$name]['fields']);
            if ($mode==='rows') unset($sets[$name]['metrics']);
        }
    }
    $result['metric_outputs']=array_intersect_key($result['metric_outputs'],$metrics);
    $result['comparison_components']=growthAnalyticsComparisonComponents(array_keys($metrics));
    $result['unit_metric_names']=array_values(array_intersect($result['unit_metric_names'],array_keys($metrics)));
    if (!$result['unit_metric_names']) unset($result['unit_metric_names'],$result['unit_metric_output']);
    if ($index) {
        unset($result['coverage']['fields']);
        $result['coverage']['discovery']='Complete field definitions are available in focused or full analytics discovery.';
    }
    if ($index||$mode==='rows') unset($result['metric_outputs'],$result['unit_metric_names'],$result['unit_metric_output'],$result['comparison_components']);
    if ($index||$mode==='aggregate') unset($result['row_unit_output']);
    return ['datasets'=>$sets,'result_contract'=>$result,'examples'=>$examples,
        'discovery'=>['index'=>['command'=>'analytics','index'=>true],
            'focus'=>['command'=>'analytics','dataset'=>array_key_first($sets),'mode'=>$mode??'aggregate'],
            'instructions'=>'GET /api.php command=capabilities with JSON discovery focus in query; then GET command=analytics, instance and JSON query (or POST the identical query as a JSON body). Dataset/mode focus returns the exact schema. Optional metrics list projects only metric descriptions and output types, not the accepted query schema.']];
}

function growthAnalyticsNames(mixed $v,array $allowed,bool $empty=false): array {
    if (!is_array($v)||!array_is_list($v)||(!$empty&&!$v)) throw new RuntimeException('analytics_invalid_fields');
    foreach ($v as $k) if (!is_string($k)||!array_key_exists($k,$allowed)) throw new RuntimeException('analytics_unknown_field');
    if (count(array_unique($v))!==count($v)) throw new RuntimeException('analytics_duplicate_field');
    return $v;
}
function growthAnalyticsValue(mixed $v,array $s): bool {
    if ($v===null) return $s['nullable']??false;
    if ($s['type']==='integer')
        return is_int($v)&&$v>=($s['minimum']??PHP_INT_MIN)&&$v<=($s['maximum']??PHP_INT_MAX);
    return is_string($v)&&(!isset($s['enum'])||in_array($v,$s['enum'],true));
}
function growthAnalyticsInput(mixed $raw): array {
    if (is_string($raw)) {
        try {$raw=json_decode($raw,false,512,JSON_THROW_ON_ERROR);}
        catch (JsonException) {throw new RuntimeException('analytics_invalid_query');}
    }
    if (!$raw instanceof stdClass) throw new RuntimeException('analytics_invalid_query');
    $q=get_object_vars($raw);$sets=growthAnalyticsDatasets();
    $name=$q['dataset']??null;$mode=$q['mode']??null;
    if (!is_string($name)||!isset($sets[$name])||!in_array($mode,['aggregate','rows'],true))
        throw new RuntimeException('analytics_invalid_dataset_or_mode');
    $d=$sets[$name];$seq=$name==='purchase_sequences';
    $allowed=['dataset','mode','start','end_exclusive','timezone','filters','ranges','limit','offset','page_bytes','expected_result_sha256','query_echo',
        ...($seq?['sequence_basis']:[]),...($mode==='aggregate'?['group_by','metrics','compare_to']:['fields'])];
    if (array_diff(array_keys($q),$allowed)) throw new RuntimeException('analytics_unknown_query_field');
    if (in_array(null,$q,true)) throw new RuntimeException('analytics_invalid_query');
    $start=$q['start']??null;$end=$q['end_exclusive']??null;
    if (!is_int($start)||!is_int($end)||$start<1||$end<=$start) throw new RuntimeException('analytics_invalid_window');
    $zone=$q['timezone']??'UTC';
    if (!is_string($zone)||!in_array($zone,DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC),true))
        throw new RuntimeException('analytics_invalid_timezone');
    $limit=$q['limit']??50;$offset=$q['offset']??0;
    if (!is_int($limit)||$limit<1||!is_int($offset)||$offset<0) throw new RuntimeException('analytics_invalid_page');
    if (isset($q['page_bytes'])&&(!is_int($q['page_bytes'])||$q['page_bytes']<1)) throw new RuntimeException('analytics_invalid_page_bytes');
    if (isset($q['expected_result_sha256'])&&(!is_string($q['expected_result_sha256'])||
        !preg_match('/^[a-f0-9]{64}$/D',$q['expected_result_sha256']))) throw new RuntimeException('analytics_invalid_expected_result');
    if (isset($q['query_echo'])&&!in_array($q['query_echo'],['full','compact'],true)) throw new RuntimeException('analytics_invalid_query_echo');
    $filters=$q['filters']??new stdClass();$ranges=$q['ranges']??new stdClass();
    if (!$filters instanceof stdClass||!$ranges instanceof stdClass) throw new RuntimeException('analytics_invalid_filters');
    $f=get_object_vars($filters);$r=get_object_vars($ranges);
    foreach ($f as $k=>$values) {
        if (!isset($d['dimensions'][$k])||!is_array($values)||!array_is_list($values)) throw new RuntimeException('analytics_invalid_filter');
        $unique=[];foreach ($values as $v) {
            if (!growthAnalyticsValue($v,$d['dimensions'][$k])) throw new RuntimeException('analytics_invalid_filter_value');
            $unique[growthJson($v)]=$v;
        }
        ksort($unique,SORT_STRING);$f[$k]=array_values($unique);
    }
    foreach ($r as $k=>$bounds) {
        $s=$d['dimensions'][$k]??[];
        if (($s['type']??null)!=='integer'||!$bounds instanceof stdClass) throw new RuntimeException('analytics_invalid_range');
        $v=get_object_vars($bounds);
        if (!$v||array_diff(array_keys($v),['min','max'])) throw new RuntimeException('analytics_invalid_range');
        foreach ($v as $value) if (!growthAnalyticsValue($value,array_replace($s,['nullable'=>false]))) throw new RuntimeException('analytics_invalid_range');
        if (isset($v['min'],$v['max'])&&$v['min']>$v['max']) throw new RuntimeException('analytics_invalid_range');
        ksort($v);$r[$k]=$v;
    }
    ksort($f);ksort($r);
    $out=['dataset'=>$name,'mode'=>$mode,'start'=>$start,'end_exclusive'=>$end,'timezone'=>$zone,
        'filters'=>$f,'ranges'=>$r,'limit'=>$limit,'offset'=>$offset]+
        array_intersect_key($q,array_flip(['page_bytes','expected_result_sha256','query_echo']));
    if ($seq) {
        $basis=$q['sequence_basis']??'all_service';
        if (!in_array($basis,['all_service','subscription'],true)) throw new RuntimeException('analytics_invalid_sequence_basis');
        $out['sequence_basis']=$basis;
    }
    if ($mode==='aggregate') {
        $out['group_by']=growthAnalyticsNames($q['group_by']??[],$d['dimensions'],true);
        $out['metrics']=growthAnalyticsNames($q['metrics']??growthAnalyticsDefaultMetrics($d),$d['metrics']);
        if (isset($q['compare_to'])) {
            $c=$q['compare_to'];
            if (!$c instanceof stdClass||array_diff(array_keys(get_object_vars($c)),['start','end_exclusive','rank_by'])||
                !is_int($c->start??null)||!is_int($c->end_exclusive??null)||$c->start<1||$c->end_exclusive<=$c->start||
                (property_exists($c,'rank_by')&&(!is_string($c->rank_by)||
                    !isset(growthAnalyticsComparisonComponents($out['metrics'])[$c->rank_by]))))
                throw new RuntimeException('analytics_invalid_comparison');
            $out['compare_to']=['start'=>$c->start,'end_exclusive'=>$c->end_exclusive,'rank_by'=>$c->rank_by??null];
        }
    } else $out['fields']=growthAnalyticsNames($q['fields']??growthAnalyticsDefaultFields($name,$d),$d['fields']);
    return $out;
}

// A continuation, transport budget or echo choice must never change the
// logical result identity. Preserve the established canonical key order.
function growthAnalyticsSemantics(array $q): array {
    return array_diff_key($q,array_flip(['limit','offset','page_bytes','expected_result_sha256','query_echo']));
}

function growthAnalyticsQueryEcho(array $q): array {
    $echo=array_replace($q,['filters'=>(object)$q['filters'],'ranges'=>(object)$q['ranges']]);
    if (($q['query_echo']??'full')!=='compact') return ['query'=>$echo];
    unset($echo['filters']);
    return ['query'=>$echo,'filter_counts'=>(object)array_map('count',$q['filters'])];
}

// Only enrich facts whose selected output/filter actually uses the
// retained quote or quantity evidence. The source still reports every
// retained sale for source-wide coverage and sequence predecessor logic.
function growthAnalyticsProjection(array $q): array {
    $fields=array_merge($q['fields']??[],$q['group_by']??[],array_keys($q['filters']),array_keys($q['ranges']));
    $details=(bool)array_intersect($fields,['quote_evidence','quantity_evidence','promotion_split_evidence','aggregation_quantity','units'])||
        (bool)array_intersect($q['metrics']??[],['retained_units',...GROWTH_PURCHASE_DIMENSIONS]);
    $ids=$q['filters']['customer_id']??[];
    // A single positive equality is a safe inexpensive source projection.
    // Larger or nullable sets still work using the ordinary semantic filter.
    $id=count($ids)===1&&is_int($ids[0])?$ids[0]:null;
    return ['details'=>$details,'start'=>$q['start'],'end_exclusive'=>$q['end_exclusive'],'customer_id'=>$id]+
        (isset($q['compare_to'])?['compare_to'=>array_intersect_key($q['compare_to'],array_flip(['start','end_exclusive']))]:[]);
}
function growthAnalyticsProjectionInput(mixed $p): array {
    if (!is_array($p)||array_diff(['details','start','end_exclusive','customer_id'],array_keys($p))||
        array_diff(array_keys($p),['details','start','end_exclusive','customer_id','compare_to'])||
        !is_bool($p['details'])||!is_int($p['start'])||!is_int($p['end_exclusive'])||
        $p['start']<1||$p['end_exclusive']<=$p['start']||
        $p['customer_id']!==null&&(!is_int($p['customer_id'])||$p['customer_id']<1))
        throw new RuntimeException('analytics_projection_invalid');
    if (isset($p['compare_to'])) {
        $c=$p['compare_to'];
        if (!is_array($c)||array_keys($c)!==['start','end_exclusive']||!is_int($c['start'])||!is_int($c['end_exclusive'])||
            $c['start']<1||$c['end_exclusive']<=$c['start'])
            throw new RuntimeException('analytics_projection_invalid');
    }
    return $p;
}

function growthAnalyticsRun(array $config,?string $selected,mixed $raw): array {
    $q=growthAnalyticsInput($raw);$dataset=growthAnalyticsDatasets()[$q['dataset']];$results=[];$ok=true;
    foreach (growthVisibleInstances($config) as $key=>$i) {
        $key=(string)$key;if ($selected!==null&&$key!==$selected) continue;
        $base=['instance'=>$key,'name'=>is_array($i)&&is_string($i['name']??null)?$i['name']:$key];
        try {
            growthValidateInstance($key,$i,$config['analytics']);
            // Same retained fact compiler, isolated read-only source snapshot,
            // schema identity and child result verification as purchased_volume.
            $r=match($dataset['source']) {
                'retained_purchases','retained_operational_records'=>growthPurchaseChild($i,['customer_id'=>null,'days'=>[],'end_exclusive'=>max($q['end_exclusive'],$q['compare_to']['end_exclusive']??0),
                    'limit'=>1,'offset'=>0,'costs'=>[],'analytics'=>$q]),
                default=>throw new RuntimeException('analytics_source_unsupported')
            };
            if (isset($r['error'])) {$ok=false;$results[$key]=$base+$r;continue;}
            if (!is_array($r['analytics']??null)) throw new RuntimeException('analytics_result_invalid');
            // The child decoder uses associative arrays; restore the public
            // dimension map (including the empty ungrouped object).
            $analytics=&$r['analytics'];
            if (isset($analytics['comparison'])) $analytics['comparison']['additive_totals']=(object)$analytics['comparison']['additive_totals'];
            if ($analytics['page']===null) {
                if (!isset($q['expected_result_sha256'])||$analytics['result_sha256']===$q['expected_result_sha256'])
                    throw new RuntimeException('analytics_result_invalid');
                $ok=false;$results[$key]=$base+array_intersect_key($r,array_flip(['source_cutoff','source','analytics']))+
                    ['error'=>['stage'=>'analytics_continuation','code'=>'analytics_result_changed',
                        'expected_result_sha256'=>$q['expected_result_sha256'],'observed_result_sha256'=>$analytics['result_sha256']]];
                unset($analytics);continue;
            }
            if ($q['mode']==='aggregate') foreach ($analytics['page']['rows'] as &$row) {
                $row['dimensions']=(object)$row['dimensions'];
                if (isset($row['change'])) $row['change']=(object)$row['change'];
            }
            unset($row);
            $page=$analytics['page'];$encoded=growthJson($page['rows']);
            if (count($page['rows'])!==$page['returned']||strlen($encoded)!==$page['rows_json_bytes']||
                !hash_equals($page['rows_sha256'],hash('sha256',$encoded))) throw new RuntimeException('analytics_page_identity_mismatch');
            unset($analytics);
            $results[$key]=$base+array_intersect_key($r,array_flip(['source_cutoff','source','analytics']));
        } catch (Throwable $e) {$ok=false;$results[$key]=$base+['error'=>growthError($e,'analytics_source')];}
    }
    return ['format_version'=>GROWTH_FORMAT,'command'=>'analytics','ok'=>$ok,'query_sha256'=>hash('sha256',growthJson(growthAnalyticsSemantics($q))),
        'instances'=>(object)$results]+growthAnalyticsQueryEcho($q)+[
        'limitations'=>['retained_positive_service_sales_and_current_refunds_not_historical_asof',
            'independent_instance_snapshots_not_deduplicated_people','current_profile_dimensions_not_historical_membership','purchased_allowance_not_actual_traffic',
            'observed_purchase_sequences_not_proof_of_service_migration_or_causality',
            'retained_operational_record_stages_not_complete_transition_history','result_digest_detects_projected_result_drift_not_a_frozen_snapshot','sparse_observed_groups_not_implicit_zero_buckets']];
}
