<?php
declare(strict_types=1);

// One command inventory drives HTTP/CLI dispatch and discovery. Input
// validation and native working definitions remain with their domain owners.
function growthApiObject(array $fields,array $required=[]): array {
    $out=['type'=>'object','properties'=>(object)$fields,'additionalProperties'=>false];
    if ($required) $out['required']=$required;
    return $out;
}
function growthApiInteger(int $min=0): array {return ['type'=>'integer','format'=>'int64','minimum'=>$min];}
function growthApiEnum(array $values): array {return ['type'=>'string','enum'=>array_values($values)];}
function growthApiList(array $item): array {return ['type'=>'array','items'=>$item];}
// Native owns the recursive validation and evaluation. Describe its
// current authored form rather than serializing a second condition engine.
function growthApiAudienceDefinition(): array {
    return ['type'=>'object','required'=>['kind'],'description'=>
        'Native authored audience definition. Optional negated=true inverts a condition/group with TRUE/FALSE/UNKNOWN semantics. all/any use conditions, users use ids, segment_ref uses segments (ANY referenced group). Rich leaves: activity (metrics,measure,operator,value, optional upper,period,scope); subscription_count (status,operator,value,optional upper,days,scope); promotion_use (rules,status,operator,value,optional upper,period); broadcast_delivery (broadcasts,operator,value,optional upper,period). Newer sources also support service_lifecycle and payment_lifecycle (basis, status, operator, value, optional upper, routes, scope; period for events; payment scope for payment lifecycle), verified activity metrics, payment scopes and streaks. Probe actual installed support. Native validates all fields. segment_frozen is internal evidence, not an authored definition.',
        'example'=>['kind'=>'all','conditions'=>[['kind'=>'segment_ref','segments'=>[12,34]],['kind'=>'subscription','status'=>'valid','negated'=>true]]]];
}
/** Compact authoring reference for focused discovery. Native remains
 * the validator; these examples and vocabulary document its read contract. */
function growthApiAudienceVocabulary(): array {
    return [
        'composition'=>'all/any: nonempty conditions list; optional negated=true on any authored node. TRUE/FALSE/UNKNOWN; NOT UNKNOWN is UNKNOWN.',
        'simple'=>[
            'everyone'=>['kind'=>'everyone'],
            'users'=>['kind'=>'users','ids'=>[1001,1002]],
            'agent'=>['kind'=>'agent','value'=>false],
            'registered'=>['kind'=>'registered','operator'=>'at_least','days'=>30],
            'history'=>['kind'=>'history','metric'=>'buy','operator'=>'at_least','count'=>1,'days'=>90],
            'wallet'=>['kind'=>'wallet','operator'=>'at_least','amount'=>10000],
            'net_spend'=>['kind'=>'net_spend','operator'=>'at_least','amount'=>100000,'days'=>90],
            'referred'=>['kind'=>'referred'],
            'trial_received'=>['kind'=>'trial_received'],
            'trial_offer_received'=>['kind'=>'trial_offer_received','offer_id'=>1,'round'=>1],
            'trial_claimed'=>['kind'=>'trial_claimed','offer_id'=>1,'round'=>1],
            'abandoned_buy'=>['kind'=>'abandoned_buy','days'=>30],
            'subscription'=>['kind'=>'subscription','status'=>'no_valid'],
            'segment_ref'=>['kind'=>'segment_ref','segments'=>[12]]
        ],
        'rich'=>[
            'activity'=>['kind'=>'activity','metrics'=>['buy','renew'],'measure'=>'last_age','operator'=>'at_least','value'=>7776000],
            'subscription_count'=>['kind'=>'subscription_count','status'=>'valid','operator'=>'at_least','value'=>2],
            'promotion_use'=>['kind'=>'promotion_use','rules'=>[12],'status'=>'consumed','operator'=>'exactly','value'=>0],
            'broadcast_delivery'=>['kind'=>'broadcast_delivery','broadcasts'=>[12],'operator'=>'at_least','value'=>1]
        ],
        'operators'=>['at_least','at_most','exactly'],
        'rich_operators'=>['at_least','at_most','exactly','between (requires upper)'],
        'metrics'=>['buy','renew','volume','time','topup'],
        'activity_metrics'=>['buy','renew','volume','time','topup','success_buy','success_manual_renew','success_auto_renew','success_volume','success_time','credited_topup','credited_payment'],
        'activity_measures'=>['count','quantity','sum','mean','first_age','last_age','first_time','last_time','last_gap','mean_gap','median_gap','streak'],
        'lifecycle'=>growthApiAudienceLifecycleVocabulary(),
        'source_support'=>'Newer Native vocabulary is source dependent. Probe campaign_operations capabilities with source=true. Current states are distinct from verified original events; periods apply only to event lifecycle conditions.',
        'activity_evidence'=>'Verified success and credited-payment metrics are distinct from legacy receipt metrics. Native owns payment scope, calendar, streak, break metrics and maximum gap semantics; do not combine duplicate original or incompatible money bases.',
        'units'=>'Money Toman, simple days elapsed days (omit or zero for all-time history/net_spend/abandoned_buy); activity age/gap seconds, first_time/last_time Unix seconds. Quantity counts BUY units only. Do not mix topup with service money or scope topup by plan/server/category.',
        'period'=>['rolling'=>['kind'=>'rolling','seconds'=>2592000],
            'absolute'=>['kind'=>'absolute','from'=>1790000000,'to'=>1791000000],
            'meaning'=>'Optional for activity/promotion_use/broadcast_delivery; both endpoints inclusive. Omit for all retained history.'],
        'scope'=>['example'=>['servers'=>[2],'plans'=>[7],'categories'=>[1]],
            'meaning'=>'Optional for subscription, subscription_count, activity (except topup). AND across dimensions, OR within each.'],
        'subscription_status'=>['stored','no_stored','valid','no_valid','expired','expired_without_valid','expiring'],
        'subscription_count_status'=>['stored','valid','expired','expiring'],
        'subscription_window'=>'expiring needs positive days; other statuses omit days. Valid means recorded status and local expiry, not provider state.',
        'promotion_status'=>['consumed','ever_consumed','restored'],
        'referral'=>'referred optionally accepts referrer numeric ID.',
        'group_reference'=>'segment_ref matches ANY referenced saved group; missing/archived dependencies are unknown. Discover actual groups via campaign_operations list mode=segment.',
        'examples_are_synthetic'=>true
    ];
}
/** Documented authoring vocabulary, not a local condition evaluator or a
 * claim that every registered source supports these fields. The Native
 * source probe returns the actual installed vocabulary. */
function growthApiCommercialConditionVocabulary(): array {
    $payment=['transaction_price'=>'toman','transaction_method'=>'methods','transaction_network'=>'networks'];
    return [
        'subject'=>['subject_ended'=>'bool','subject_before_end'=>'bool','subject_time_unlimited'=>'bool',
            'subject_volume_unlimited'=>'bool','subject_remaining_time'=>'seconds','subject_remaining_volume'=>'bytes',
            'subject_time_percent'=>'percent','subject_volume_percent'=>'percent','subject_auto_renew'=>'bool',
            'subject_continuous'=>'seconds','subject_consent_anchor'=>'instant','subject_activity'=>'activity','subject_topup_activity'=>'activity'],
        'transaction'=>['transaction_quantity'=>'number','transaction_time'=>'seconds','transaction_volume'=>'bytes']+$payment,
        'topup'=>$payment
    ];
}
function growthApiAudienceLifecycleVocabulary(): array {
    return [
        'service_lifecycle'=>[
            'current'=>['awaiting_funds','funded','prepared','dispatching','applied','completed','cancelled','unresolved','resolved','closed','refunded','partial_retained','failure_recorded'],
            'event'=>['admitted','funded','completed','cancelled','resolved','closed','refunded','partial_retained'],
            'routes'=>['buy','renew','auto_renew','volume','time']],
        'payment_lifecycle'=>[
            'current'=>['awaiting_payment','awaiting_receipt','receipt_review','receipt_uncertain','receipt_invalid','hosted_waiting','hosted_confirming','needs_review','draft_closed','service_superseded','expired','declined','provider_failed_observed','provider_partial_observed','provider_refund_observed','verified','credited'],
            'event'=>['issued','receipt_started','verified','credited','expired','declined'],
            'routes'=>['buy','renew','volume','time','topup']]
    ];
}
function growthApiPaymentChoice(): array {
    return growthApiObject(['method'=>['type'=>'string','description'=>'Exact registered Native method key.'],
        'network'=>['type'=>'string','nullable'=>true,'description'=>'Exact registered network key or JSON null. Null can mean not applicable or unobserved, as determined by Native.']],['method','network'])+
        ['description'=>'Optional explicit payment choice. Discover installed choices with campaign_operations capabilities and source=true. Registered choices do not establish availability. Automatic renewal uses Wallet only.'];
}
function growthApiCommercialRequest(bool $template=false): array {
    $id=growthApiInteger(1);$str=['type'=>'string'];$forms=[];
    foreach (['standard','custom','renew','day','volume','auto_renew'] as $route) {
        $buy=in_array($route,['standard','custom'],true);
        $fields=['route'=>growthApiEnum([$route])];$required=['route'];
        if (!$template) {$fields['customer_id']=$id;$required[]='customer_id';}
        if ($route!=='auto_renew') $fields['coupon_code']=$str;
        $fields['payment']=growthApiPaymentChoice();
        if ($buy) {
            $fields+=['plan_id'=>$id,'server_id'=>$id,'category_id'=>$id,
                'quantity'=>$id,'purchase_mode'=>growthApiEnum(['none','one','much'])];
            $required[]='plan_id';
            if ($route==='custom') {$fields+=['days'=>$id,'volume'=>$id];array_push($required,'days','volume');}
        } else {
            $fields['order_id']=$id;$required[]='order_id';
            if (in_array($route,['day','volume'],true)) {$fields['offer_id']=$id;$required[]='offer_id';}
        }
        $forms[]=growthApiObject($fields,$required);
    }
    return ['oneOf'=>$forms,'description'=>'Exact Native commercial request. Custom days and volume are whole days and GiB; bulk uses standard with quantity. Managed service uses the actual owned order and configured add-on offer. No supplied price or provider evidence.'];
}
function growthApiCommercialSchemas(): array {
    $id=growthApiInteger(1);$num=growthApiInteger();
    $scenario=growthApiObject(['mode'=>growthApiEnum(['campaign','coupon','reward']),
        'rule_id'=>$id,'expected_revision'=>['type'=>'string'],'evaluation_at'=>$id,
        'terms'=>['type'=>'object','description'=>'Native prospective authoring terms: title, config, type, amount, min, cap, start, end, priority, remaining, limit; new coupon code or new-rule relative_duration where supported. Use Native draft/report terms.'],
        'prospective_group'=>growthApiAudienceDefinition()],['mode','terms']);
    $evidence=['include_native_files'=>['type'=>'boolean','default'=>false,'description'=>'Return full Native include manifest for diagnostics. The exact native SHA-256 is always returned.']];
    $arm=[];
    foreach (array_diff(GROWTH_ECONOMIC_ARM_FIELDS,['payable_toman']) as $field) $arm[$field]=$num;
    $arm['conversion_bps']['maximum']=10000;
    $arm['service_reward_toman']=$num+['description'=>'Expected service reward Wallet credit per conversion, explicit assumption; exclude it from other direct costs. Omitted remains unknown if a supported source has possible reward exposure. Quoted maximum is not expected cost.'];
    $economic=growthApiObject(['ordinary'=>growthApiObject($arm),'offer'=>growthApiObject($arm),'no_action'=>growthApiObject($arm),
        'fixed_incremental_toman'=>$num,'capacity_conversions'=>$num,'observation_days'=>$id,
        'evidence_ref'=>['type'=>'string'],'offer_conversion_bps'=>growthApiList($arm['conversion_bps']),
        'population'=>growthApiEnum(['requests','deliverable'])+['default'=>'requests']])+[
        'description'=>'Requires scenario; use paired known Native prices, not supplied prices. Explicit common per-request rate and per-conversion/per-assigned costs; absent assumptions stay unknown. Deliverable requires preflight. Optional no_action assumptions reuse ordinary prices (no new campaign, existing rules unchanged); unknown if absent. Optional sensitivity rates. No revenue forecast or launch authorization.'];
    $controls=$evidence+['scenario'=>$scenario,'view'=>growthApiEnum(['summary','rows','distribution'])+['default'=>'summary'],
        'group_by'=>growthApiList(growthApiEnum(array_keys(growthCommercialDistributionFields())))+[
            'minItems'=>1,'uniqueItems'=>true,'description'=>'Required only for distribution view; page contains dimension tuples and request counts, not quote rows.'],
        'economics'=>$economic,
        'limit'=>$id+['default'=>50],'offset'=>$num+['default'=>0],'page_bytes'=>$id,
        'expected_result_sha256'=>['type'=>'string','pattern'=>'^[a-f0-9]{64}$']];
    $preflight=['preflight'=>growthApiObject(['purpose'=>growthApiEnum(['marketing','service'])+['default'=>'marketing'],
        'context'=>growthApiObject(['proposal_id'=>['type'=>'string'],'campaign_id'=>['type'=>'string'],
            'allocation'=>growthApiObject(['seed'=>['type'=>'string'],'treatment_basis_points'=>growthApiInteger(0)+['maximum'=>10000]],['seed','treatment_basis_points'])])+[
                'description'=>'Optional full shared planning conflict review ({} for peers and overlapping proposals); named proposal and/or immutable campaign; allocation needs proposal_id. Reservation selections imply campaign context. Separate source snapshots; no write or new exclusion.']])+[
        'description'=>'Optional combined audience/deliverability/protection/current operational markers and quote on the same Native snapshot. Rows include individual context; no group creation or launch clearance.']];
    return ['commercial_quote'=>['oneOf'=>[
        growthApiObject(['requests'=>growthApiList(growthApiCommercialRequest())+['minItems'=>1]]+$controls,['requests']),
        growthApiObject(['definition'=>growthApiAudienceDefinition(),'request'=>growthApiCommercialRequest(true)]+$controls+$preflight,['definition','request']),
        growthApiObject(['selection'=>growthApiSelectionHandleSchema(),'request'=>growthApiCommercialRequest(true)]+$controls+$preflight,['selection','request'])
    ],'description'=>'Current Native quotes or optional prospective comparison. Explicit requests preserve order/duplicates; definition or selection plus request evaluates distinct positive matched numeric IDs, reports unknown membership separately. Summary evaluates all requests without downloading rows. Optional pages use caller-selected budget and exact substantive-result continuity; live observations are not frozen.'],
        'audience_preview'=>['oneOf'=>[
            growthApiObject(['definition'=>growthApiAudienceDefinition(),'purpose'=>growthApiEnum(['marketing','service'])+['default'=>'marketing']]+$evidence,['definition']),
            growthApiObject(['selection'=>growthApiSelectionHandleSchema(),'purpose'=>growthApiEnum(['marketing','service'])+['default'=>'marketing']]+$evidence,['selection'])]]];
}
function growthApiQuerySchemas(): array {
    $text=['type'=>'string'];$id=growthApiInteger(1);$number=growthApiInteger();$bool=['type'=>'boolean'];
    $page=['limit'=>$id+['default'=>50],'offset'=>$number+['default'=>0]];
    $filters=[];
    foreach (GROWTH_CUSTOMER_FILTER_LISTS as $field) $filters[$field]=growthApiList($text);
    $filters['cohorts']['description']='Exact cohort names from lifecycle or customer evidence.';
    $filters['behaviors']['description']='Known values: '.implode(', ',GROWTH_BEHAVIORS);
    $filters['paid_recencies']['description']='Known values: no_positive_history, unknown, 0-37, 38-91, 92-180, 181-365, 366-730, 731+.';
    $filters['observed_paid_recencies']['description']='Same bands, based on the latest observed dated positive event even when other retained history is incomplete; not a proven latest event.';
    foreach (GROWTH_CUSTOMER_FILTER_NUMBERS as $field) $filters[$field]=$number;
    foreach (GROWTH_CUSTOMER_FILTER_FLAGS as $field) $filters[$field]=$bool;
    $filters['has_unresolved']['description']='Current unresolved draft/payment/service markers, independent of historical data quality.';
    $filters['history_review']['description']='Retained history quality flag, not an eligibility rule.';
    foreach (['min','max'] as $side) $filters[$side.'_observed_last_paid_days']['description']='Elapsed completed days from latest observed dated positive service event, independent of unrelated incomplete history.';
    $costFields=[];
    foreach (GROWTH_PURCHASE_ECONOMIC_FIELDS as $field)
        $costFields[$field]=growthApiObject(['value'=>$number,'kind'=>growthApiEnum(['actual','estimate']),'evidence_ref'=>$text],['value','kind','evidence_ref']);
    $costFields['service_reward_toman']['description']='Explicit total reward cost for this exact source/window, excluded from other costs; supply actual evidence or estimate, never quote maximum.';
    $costs=growthApiList(growthApiObject(['start'=>['type'=>'integer','format'=>'int64'],'end_exclusive'=>$id,'entries'=>growthApiObject($costFields)],['start','end_exclusive','entries']));
    $arm=[];
    foreach (array_diff(GROWTH_ECONOMIC_ARM_FIELDS,['payable_toman']) as $field) $arm[$field]=$number;
    $arm['conversion_bps']['maximum']=10000;
    $arm['service_reward_toman']['description']='Explicit assumed Wallet reward credit per conversion, excluded from other costs; omitted is not a verified zero.';
    $terms=growthApiObject(['payable_toman'=>$number,'duration_days'=>$id,
        'volume_state'=>growthApiEnum(['finite','unlimited','nonapplicable','unknown']),
        'purchased_volume_bytes'=>$id,'plan_id'=>$id,'server_id'=>$id,'evidence_ref'=>$text,
        'observed_at'=>$id,'observation_days'=>$id,'economics'=>growthApiObject($arm)],['evidence_ref']);
    $base=['customer_id'=>$id,'end_exclusive'=>$id,'costs'=>$costs]+$page;
    $analyticFocus=[];
    foreach (growthAnalyticsDatasets() as $dataset=>$definition) {
        $focus=['command'=>growthApiEnum(['analytics']),'dataset'=>growthApiEnum([$dataset])];
        $analyticFocus[]=growthApiObject($focus+['mode'=>growthApiEnum(['aggregate','rows'])],['command','dataset']);
        $analyticFocus[]=growthApiObject($focus+['mode'=>growthApiEnum(['aggregate']),
            'metrics'=>growthApiList(growthApiEnum(array_keys($definition['metrics'])))+['minItems'=>1,'uniqueItems'=>true]],['command','dataset','metrics']);
    }
    return [
        'capabilities'=>['oneOf'=>[
            growthApiObject(['index'=>['type'=>'boolean','enum'=>[true]]],['index']),
            growthApiObject(['command'=>$text],['command']),
            growthApiObject(['command'=>growthApiEnum(['campaign_operations']),'operation'=>$text],['command','operation']),
            growthApiObject(['command'=>growthApiEnum(['analytics']),'index'=>['type'=>'boolean','enum'=>[true]]],['command','index']),
            ...$analyticFocus
        ],'description'=>'Omit query for the complete contract. index=true yields a compact command index; command and optional campaign operation focus return relevant schemas. For analytics use command=analytics with index=true, or dataset and optional mode and metric-description focus.'],
        'customers'=>growthApiObject(['filters'=>growthApiObject($filters),'sort'=>growthApiEnum(array_keys(GROWTH_CUSTOMER_SORTS))+['default'=>'customer_id'],
            'direction'=>growthApiEnum(['asc','desc'])+['default'=>'asc']]+$page),
        'customer'=>growthApiObject(['customer_id'=>$id,'section'=>growthApiEnum(['profile',...GROWTH_CUSTOMER_SECTIONS])+['default'=>'history']]+$page,['customer_id']),
        'purchased_volume'=>growthApiObject($base+['days'=>growthApiList($id)+['default'=>[30,90,180,365]]])+
            ['description'=>'Exact customer_id or costs require instance; limit/offset only for a customer. Costs require exact end_exclusive and matching period boundaries.'],
        'decision_intelligence'=>growthApiObject($base+['days'=>$id+['default'=>90],'filters'=>growthApiObject($filters),
            'signals'=>growthApiList(growthApiEnum(GROWTH_DECISION_SIGNALS)),'priority'=>growthApiList(growthApiEnum(GROWTH_DECISION_SIGNALS)),
            'terms'=>growthApiObject(['ordinary'=>$terms,'offer'=>$terms],['ordinary','offer']),
            'context'=>growthApiList(growthApiEnum(GROWTH_DECISION_CONTEXT)),'campaign'=>$text,'view'=>growthApiEnum(['ranked','summary'])+['default'=>'ranked']])+
            ['description'=>'Summary omits ranked rows; exact customer terms return decision.offer_comparison. Terms require customer_id; customer_id or costs require instance; campaign requires campaigns context. plan_options requires a ranked exact customer and compares stored plans, subject to a Native quote. Omit unneeded context.'],
        'analytics'=>growthAnalyticsSchema(),
        'catalogue'=>growthApiObject(['plan_id'=>$id,'server_id'=>$id,'category_id'=>$id,'active'=>$bool]+$page),
        ...growthApiCommercialSchemas()
    ];
}
function growthApiCommands(): array {
    static $commands=null;
    if ($commands!==null) return $commands;
    $schemas=growthApiQuerySchemas();
    $commands=[];
    foreach ([
        'capabilities'=>['GET',false,'Discover commands, input schemas and configured instance keys.'],
        'openapi'=>['GET',false,'Machine-readable OpenAPI contract; capability metadata only.'],
        'status'=>['GET',false,'Read cached refresh status, cutoff and errors.'],
        'lifecycle'=>['GET',false,'Read stored lifecycle facts and coverage.'],
        'segments'=>['GET',false,'Read stored Native segment preview counts, not a send list.'],
        'refresh'=>['POST',true,'Rebuild aggregate cache from read-only Native source snapshots.'],
        'planning'=>['GET',true,'Live profile, proposal and configured conflict review.'],
        'opportunities'=>['GET',true,'Live portfolio signals, catalogue summary and economic scenarios.'],
        'measurements'=>['GET',false,'Registered fixed-arm measurement catalogue.'],
        'outcomes'=>['GET',true,'Fixed-arm outcomes; explicit observation days.'],
        'intelligence'=>['GET',true,'Retained cohorts, purchase journey and payment/service stages.'],
        'experiment_review'=>['GET',true,'Fixed-arm comparison and longer retained-value follow-up.'],
        'customers'=>['GET',true,'Live filtered, sorted and paged customer profiles.'],
        'customer'=>['GET',true,'Exact customer profile or retained history section.'],
        'campaign_journey'=>['GET',true,'Registered campaign, original arms and actual supplemental occurrences.'],
        'purchased_volume'=>['GET',true,'Purchased allowance and retained financial facts, not actual traffic.'],
        'decision_intelligence'=>['GET',true,'Advisory ranked health signals, comparable evidence and alternatives.'],
        'review'=>['POST',true,'Publish independent last-good aggregate decision review.'],
        'review_status'=>['GET',false,'Read retained review, planned cadence and attempt state.'],
        'analytics'=>['GET',true,'Composable retained purchase evidence, observed sequences and operational records; discover datasets, dimensions, metrics and typed filters.'],
        'catalogue'=>['GET',false,'Current stored Native plan, category and server facts; not a checkout quote.'],
        'commercial_quote'=>['GET',true,'Read-only Native commercial quote or prospective campaign/coupon/service reward simulation for exact requests or a dynamic audience.'],
        'audience_preview'=>['GET',true,'Read-only Native proposed audience count, unknown membership, deliverability, group revisions and CRM protected-arm overlap; no saved group.']
    ] as $name=>[$method,$native,$description]) {
        $params=['command'=>['required'=>$name!=='status','schema'=>growthApiEnum([$name])]];
        if (!in_array($name,['capabilities','openapi'],true))
            $params['instance']=['required'=>in_array($name,['customer','commercial_quote','audience_preview'],true),'schema'=>['type'=>'string']];
        if (in_array($name,['outcomes','experiment_review','campaign_journey'],true))
            $params['days']=['required'=>true,'schema'=>growthApiInteger(1)];
        if ($name==='intelligence')
            $params['days']=['required'=>false,'schema'=>['type'=>'string'],'description'=>'Comma-separated positive elapsed days.'];
        if (in_array($name,['measurements','outcomes','experiment_review','campaign_journey'],true))
            $params['campaign']=['required'=>false,'schema'=>['type'=>'string']];
        if ($name==='experiment_review')
            $params['query']=['required'=>false,'schema'=>['type'=>'string'],
                'json_schema'=>growthApiObject(['view'=>growthApiEnum(['detail','learning'])+['default'=>'detail']]),
                'description'=>'JSON-encode optional compact historical learning view. Uses the existing journey/measurement owners and immutable arms; no pooled effect.'];
        if (isset($schemas[$name]))
            $params['query']=['required'=>in_array($name,['customer','analytics','commercial_quote','audience_preview'],true),'schema'=>['type'=>'string'],
                'json_schema'=>$schemas[$name],'description'=>$name==='capabilities'?'JSON-serialize then URL-encode the discovery focus.':'JSON-serialize then URL-encode the object; customer_id is the Native Telegram numeric ID.'];
        $locations=match($name) {
            'customers','catalogue'=>'instances[instance].page.rows',
            'customer'=>'instances[instance].customer; optional page.rows and peer_identity',
            'purchased_volume'=>'instances[instance].periods; exact-customer page.rows',
            'analytics'=>'instances[instance].analytics (coverage, matched_observations, result_sha256, page.rows)',
            'commercial_quote'=>'quote (native_summary, ordinary_prices, prospective_prices, audience, preflight, economic_comparison, result_sha256, optional page.rows)',
            'audience_preview'=>'scope (observed_members, observed_deliverable, unknown_membership, group_dependencies, protection counts)',
            'decision_intelligence'=>'instances[instance].decision (population, signal_counts, page.rows[].retention or summary, offer_comparison for exact terms), context.plan_options',
            'experiment_review'=>'campaigns (detail: registered binding, outcome; learning: context, assigned, primary, exposure, long_value, limitations); check complete and each campaign',
            'measurements','outcomes','campaign_journey'=>'campaigns (registered binding, status, outcome); check complete and each campaign',
            default=>null
        };
        $commands[$name]=['method'=>$method,'path'=>'/api.php','authorization'=>in_array($name,['capabilities','openapi'],true)?null:($method==='POST'?'maintain':'read'),
            'requires_native_process'=>$native,'description'=>$description,'parameters'=>$params]+($locations===null?[]:['result_locations'=>$locations]);
    }
    foreach (['analytics','commercial_quote','audience_preview'] as $read)
        $commands[$read]+=['alternate_methods'=>['POST'],
            'post_body'=>'The identical query object, using read authorization. No URL query parameter.'];
    $commands['customer']['native_evidence_contract']=[
        'location'=>'instances[instance].page.rows; instance.native_evidence_support on orders, payments and operations',
        'basis'=>'Native-owned proof of retained records. Tri-state integer flags: 1 true, 0 false, null unknown. Unsupported installed contracts leave fields null. Historic subject observations are not current provider entitlement. No provider calls.',
        'sections'=>array_combine(['orders','payments','operations'],array_map('growthOperationalEvidenceFields',['orders','payments','operations']))];
    $commands['analytics']+=growthAnalyticsDiscovery();
    $commands['commercial_quote']['workflow']=[
        'summary'=>'Prefer view=summary for a complete population aggregate; no result rows need to cross the transport. Use view=rows for an exact individual quote and its price, terms, purchased/effective/bonus units, reasons and payment evidence.',
        'preflight'=>'For definition or selection + request, add preflight={purpose:marketing} to return Native scope, policy overlap, current operational markers (Native financial-review, processing, review, waiting, unknown, draft and service evidence) and the same price/benefit observation. These markers may overlap and are not exclusions or clearance. Use row context for local drill-down. Add context={} for shared peer/proposal review, context.proposal_id and optional allocation for the existing deterministic split, or context.campaign_id for immutable arms. Reservation selections imply their campaign context. For targeted peer drill-down narrow the definition/selection. Check context.complete and separate source cutoffs.',
        'comparison'=>'ordinary_units/prospective_units aggregate exact purchased, effective and bonus totals for known finite observations; unlimited and unknown counts separate. price_comparison counts lower/equal/higher/unknown and paired known totals. These are independent observed requests, not expected conversion/revenue/profit.',
        'distribution'=>'view=distribution with group_by names from distribution_dimensions returns exact request-frequency groups over Native prices, benefits, status, cap and outcome evidence. Same caller-sized pagination and digest; page.total is groups, native_summary.count is requests.',
        'economics'=>'Optional economics with scenario composes Native paired known prices and explicit common conversion/cost/refund/capacity assumptions. Ordinary is without the proposed policy, not necessarily without existing promotions. Unknown quotes and assumptions remain separate. Sensitivity and break-even are conditional estimates on the paired scope; no realized profit or automatic clearance.',
        'rows'=>'view=rows; use page_bytes/limit and next_offset until null. Check result_sha256 and returned row counts; expected_result_sha256 detects substantive drift. Fresh observations have independent timestamps and scenario revisions.',
        'scenario'=>'Use the Native terms and optional prospective_group. Compare ordinary and prospective; no writes, reservation or collective capacity allocation. Known price is not guaranteed admission. New coupon requires terms.code and explicit request coupon_code. Current rule edits use rule_id and expected_revision.',
        'selection'=>'Use returned campaign_operations select handle as selection instead of definition. No saved group or downloaded identities needed. Selection and subsequent Native observation are separate read-only snapshots; inspect selection evidence and unknown_identity_count.',
        'interpretation'=>'qualified = current local price/benefits known; conditional = unresolved condition or future assumption; ineligible = rejected local condition; unavailable = insufficient evidence. conditional_price_toman is not final_price_toman. Compare scenario_counts and reasons, then inspect selected rows. A non-null price is not admission.',
        'evidence'=>'Coupon input is explicit. Prefer JSON POST or CLI stdin when using coupon codes or large definitions. A price unknown is not zero.'];
    $commands['commercial_quote']['distribution_dimensions']=growthCommercialDistributionFields();
    $commands['commercial_quote']['scenario_example']=['mode'=>'campaign','terms'=>['title'=>'Synthetic proposal',
        'type'=>'percent','amount'=>40,'priority'=>10,'remaining'=>100,'limit'=>1,'cap'=>200000,
        'config'=>['routes'=>['standard'],'stack'=>false]],'prospective_group'=>['kind'=>'everyone']];
    $commands['commercial_quote']['terms_reference']=[
        'type'=>'percent or amount (Toman); cap=0 means uncapped; remaining/limit=-1 means unlimited.',
        'schedule'=>'start/end Unix seconds, end may be null. New rule can use relative_duration seconds instead of end.',
        'config'=>'routes (standard,custom,renew,auto_renew,day,volume; coupon excludes auto_renew), stack boolean; optional scope, segments, days, volume, public_title, public_description. Bonus effect: {kind:fixed,value:1} or {kind:ratio,numerator:1,denominator:2}, optional cap. Native validates applicable routes and values.',
        'scope'=>'Same server/plan/category dimensions as audience. Named segments and prospective_group OR-combine.',
        'condition_domains'=>'Customer membership is separate from target subscription and transaction. config.subject_conditions and config.transaction_conditions accept Native condition trees on supporting sources. Use actual target order and proposed transaction, exact seconds/bytes/Toman, original purchased units, ALL/ANY and negated=true; unknown remains unknown. Local quotes do not poll live providers.'];
    $commands['commercial_quote']['condition_vocabulary']=growthApiCommercialConditionVocabulary();
    $commands['commercial_quote']['source_discovery']=['command'=>'campaign_operations','operation'=>'capabilities','source'=>true];
    $commands['commercial_quote']['audience_discovery']=['command'=>'audience_preview'];
    $commands['audience_preview']['conditions']=growthApiAudienceVocabulary();
    $commands['audience_preview']['workflow']=[
        'selection'=>'Pass returned campaign_operations select handle or Native definition, not both. Check selected unknown identities and separate snapshot cutoffs.',
        'interpretation'=>'Observed membership, unknown membership and observed deliverability are distinct. Protected arms and tests are evidence, not automatic exclusion. No launch or group creation.'];
    $commands['audience_preview']['native_condition_reference']='https://github.com/ach1992/freedom-shop/blob/main/docs/SALES-PROMOTIONS.md#build-reusable-audiences';
    $commands['campaign_operations']=growthApiOperations();
    $commands['operations']=growthApiIntents();
    return $commands;
}
function growthApiMethods(array $command): array {
    return [$command['method'],...($command['alternate_methods']??[])];
}
function growthApiSelectionSchema(): array {
    $id=growthApiInteger(1);$query=growthApiQuerySchemas();
    $forms=[growthApiObject(['kind'=>growthApiEnum(['customer_ids']),'customer_ids'=>growthApiList($id)],['kind','customer_ids']),
        growthApiObject(['kind'=>growthApiEnum(['reservation']),'campaign_id'=>['type'=>'string'],
            'arm'=>growthApiEnum(['treatment','control'])],['kind','campaign_id','arm'])];
    foreach (['customers','decision_intelligence'] as $kind) {
        $q=$query[$kind];unset($q['properties']->limit,$q['properties']->offset);
        if ($kind==='decision_intelligence')
            $q['properties']->context=growthApiList(growthApiEnum(array_values(array_diff(GROWTH_DECISION_CONTEXT,['plan_options']))));
        $fields=['kind'=>growthApiEnum([$kind]),'query'=>$q];
        if ($kind==='decision_intelligence')
            $fields['split']=growthApiObject(['seed'=>['type'=>'string','minLength'=>1],
                'arm'=>growthApiEnum(['treatment','control']),'treatment_basis_points'=>growthApiInteger()+['maximum'=>10000]],
                ['seed','arm','treatment_basis_points'])+['description'=>'Optional deterministic arm over the complete matched population. Verify identical pool and assignment digests across arms. No conflict screen, reservation or contact clearance.'];
        $forms[]=growthApiObject($fields,['kind']);
    }
    return ['oneOf'=>$forms,'description'=>'Select the complete matching set, not a page. A changed membership invalidates the source-bound handle.'];
}
function growthApiSelectionHandleSchema(): array {
    $hash=['type'=>'string','pattern'=>'^[a-f0-9]{64}$'];
    return growthApiObject(['instance'=>['type'=>'string'],'source_id'=>$hash,
        'selection'=>['type'=>'object','description'=>'Exact recipe returned by campaign_operations select; preserve unchanged. The select operation schema owns authoring of recipes.'],'membership_sha256'=>$hash],
        ['instance','source_id','selection','membership_sha256'])+
        ['description'=>'Reuse the exact returned selection handle; discover campaign_operations operation=select for the input recipe. Source identity and membership digest are revalidated.'];
}
function growthApiRegistrySchemas(): array {
    $id=growthApiInteger(1);$num=growthApiInteger();$str=['type'=>'string'];
    $nullId=$id+['nullable'=>true];$nullHash=['type'=>'string','pattern'=>'^[a-f0-9]{64}$','nullable'=>true];
    $arms=['oneOf'=>[growthApiList($id),growthApiSelectionHandleSchema()]];
    $economics=['proposal_id'=>$str+['nullable'=>true],'route'=>$str,'evidence_ref'=>$str+['nullable'=>true]];
    foreach (GROWTH_ECONOMIC_FIELDS as $f) {
        $min=in_array($f,['plan_id','quote_observed_at','observation_days','target_half_width_bps'],true)?1:0;
        $economics[$f]=growthApiInteger($min)+['nullable'=>true];
        if (in_array($f,['treatment_basis_points','target_half_width_bps'],true)) $economics[$f]['maximum']=10000;
    }
    $arm=[];foreach (GROWTH_ECONOMIC_ARM_FIELDS as $f) $arm[$f]=$num+['nullable'=>true];
    $arm['conversion_bps']['maximum']=10000;
    $arm['service_reward_toman']['description']='Explicit assumed Wallet reward credit per conversion, excluded from other costs. Omitted: existing declared-cost comparison, reward not separately stated (not a verified zero).';
    $economics['ordinary']=$economics['offer']=growthApiObject($arm);
    $measurement=['db'=>$str,'source_id'=>$nullHash,'start'=>$id,'admission_days'=>$id,
        'primary_endpoint'=>growthApiEnum(['unique_positive_completed_buy','unique_positive_completed_buy_or_renew']),
        'scope_server_ids'=>growthApiList($id)+['nullable'=>true],'binding'=>growthApiEnum(['manual','scheduled','unbound'])];
    foreach (GROWTH_MEASUREMENT_IDS as $f) $measurement[$f]=$nullId;
    return [
        'proposal'=>growthApiObject(['behaviors'=>growthApiList(growthApiEnum(GROWTH_BEHAVIORS))+['nullable'=>true],
            'min_elapsed_days_exclusive'=>$num+['nullable'=>true],'max_elapsed_days_inclusive'=>$num+['nullable'=>true]]),
        'reservation'=>growthApiObject(['treatment'=>$arms,'control'=>$arms,'measurement_end'=>$nullId],['treatment','control']),
        'economics'=>growthApiObject($economics,['route']),
        'measurement'=>growthApiObject($measurement,['start','admission_days','primary_endpoint','scope_server_ids','binding']),
        'journey'=>growthApiObject(['source_id'=>$nullHash,'measurement_sha256'=>$nullHash,'original_broadcast_id'=>$id,'rule_id'=>$id,
            'occurrences'=>growthApiList(growthApiObject(['broadcast_id'=>$id,'role'=>growthApiEnum(['reminder','follow_up','other']),
                'automation_id'=>$nullId,'template_id'=>$nullId,'occurrence_at'=>$nullId,'segment_id'=>$nullId,'audience_sha256'=>$nullHash],['broadcast_id','role']))],
                ['original_broadcast_id','rule_id','occurrences'])
    ];
}
function growthApiOperationSchemas(): array {
    $str=['type'=>'string'];$id=growthApiInteger(1);$num=growthApiInteger();
    $opId=['type'=>'string','pattern'=>'^[a-f0-9]{32}$'];
    $approval=['type'=>'string','pattern'=>'^[a-f0-9]{64}$'];
    $mode=growthApiEnum(['segment','campaign','coupon','gift','topup','reward','broadcast','trial']);
    $intent=['operation_id'=>$opId,'draft'=>['type'=>'object','description'=>'Complete Native definition returned by prepare; retain identity/revision fields.'],
        'action'=>growthApiEnum(['save','apply','activate']),'saved_key'=>$opId,'saved_revision'=>$opId,
        'copy_source'=>growthApiObject(['mode'=>growthApiEnum(['campaign','broadcast','dispatch']),'id'=>$id,
            'fingerprint'=>$approval,'stage_map'=>growthApiList(growthApiObject(['source'=>$opId,'target'=>$opId],['source','target']))],
            ['mode','id','fingerprint','stage_map'])+['description'=>'Exact prepared copy source binding. First operation saves a new working draft only.'],
        'sample'=>growthApiObject(['principal'=>$num],['principal'])+
            ['description'=>'Wallet benefit illustration only: gift principal=0, topup principal>0. For service quotes and simulations use commercial_quote.']];
    $schema=static fn($name,$fields,$required=[])=>growthApiObject(['operation'=>growthApiEnum([$name])]+$fields,['operation',...$required]);
    // Publish disjoint structural forms for action-dependent requests.
    // These describe the existing input validator; domain validation and
    // Native authority remain with their current owners.
    $writes=static function(string $name,array $fields,array $required)use($schema,$approval): array {
        return [
            $schema($name,['action'=>growthApiEnum(['preview'])]+$fields,['action',...$required]),
            $schema($name,['action'=>growthApiEnum(['execute'])]+$fields+['approval'=>$approval],['action',...$required,'approval'])
        ];
    };
    $transition=[];
    $groups=[];
    foreach (GROWTH_TRANSITION_ACTIONS as $targetMode=>$verbs) {
        $target=$targetMode==='draft'?'saved_key':'id';
        $key=$target.':'.implode(',',$verbs);
        if (!isset($groups[$key])) $groups[$key]=['modes'=>[],'verbs'=>$verbs,'target'=>$target];
        $groups[$key]['modes'][]=$targetMode;
    }
    foreach ($groups as $g) {
        $target=$g['target'];
        array_push($transition,...$writes('transition',['mode'=>growthApiEnum($g['modes']),
            'transition'=>growthApiEnum($g['verbs']),'operation_id'=>$opId,
            $target=>$target==='id'?$id:$opId],['mode','transition','operation_id',$target]));
    }
    $kind=growthApiEnum(GROWTH_REGISTRY_KINDS);
    $nonblank=$str+['minLength'=>1,'description'=>'Non-blank identifier.'];
    $registry=[$schema('registry',['action'=>growthApiEnum(['list']),'kind'=>$kind,
        'record_id'=>$nonblank,'after_record_id'=>$nonblank,'limit'=>$id],['action','kind'])];
    foreach (['upsert'=>GROWTH_REGISTRY_KINDS,'release'=>['reservation'],
        'remove'=>array_values(array_diff(GROWTH_REGISTRY_KINDS,['reservation']))] as $change=>$kinds) {
        $fields=['kind'=>growthApiEnum($kinds),'change'=>growthApiEnum([$change]),
            'record_id'=>$nonblank,'operation_id'=>$opId];
        $required=['kind','change','record_id','operation_id'];
        if ($change==='upsert') {
            $fields['record']=['type'=>'object','description'=>'Fields for the selected kind in registry_records. Identity and instance are supplied by record_id and the instance query parameter.'];
            $required[]='record';
        }
        array_push($registry,...$writes('registry',$fields,$required));
    }
    $allocation=$writes('allocation',['operation_id'=>$opId,'proposal_id'=>$nonblank,'campaign_id'=>$nonblank,
        'seed'=>$nonblank,'treatment_basis_points'=>$num+['maximum'=>10000],'measurement_end'=>$id],
        ['operation_id','proposal_id','campaign_id','seed','treatment_basis_points']);
    return [
        'capabilities'=>$schema('capabilities',['source'=>['type'=>'boolean','description'=>'True probes this instance’s actual Native source and storage. Omit for transport discovery only.']]),
        'prepare'=>$schema('prepare',['mode'=>growthApiEnum([...$mode['enum'],'dispatch']),'id'=>$id,'saved_key'=>$opId,
            'stage_only'=>['type'=>'boolean','description'=>'Edit linked stages on a persisted campaign without changing commercial terms.'],
            'copy'=>['type'=>'boolean','description'=>'Prepare new authored draft from a campaign, standalone automation or dispatch; no write.'],
            'stage_keys'=>growthApiList($opId)+['description'=>'Optional original campaign stage keys to include in a copy; omit for all.']])+
            ['description'=>'Supply mode and optional existing Native id, or saved_key for an open saved draft. For copies, preserve returned copy_source and use action=save before any separate activation.'],
        'list'=>['oneOf'=>[
            $schema('list',['mode'=>growthApiEnum(['campaign','coupon','gift','topup','reward']),'page'=>$id,
                'search'=>$str,'archived'=>['type'=>'boolean']],['mode']),
            $schema('list',['mode'=>growthApiEnum(['segment','broadcast','dispatch']),'after'=>$num,
                'search'=>$str,'archived'=>['type'=>'boolean']],['mode']),
            $schema('list',['mode'=>growthApiEnum(['drafts']),'draft_mode'=>$mode,'search'=>$str,
                'cursor'=>growthApiObject(['draft_key'=>$opId,'updated_at'=>$str],['draft_key','updated_at'])],['mode']),
            $schema('list',['mode'=>growthApiEnum(['trial']),'search'=>$str],['mode'])
        ],'description'=>'All current and historical Native records unless archived is explicit; draft listing is actor-private.'],
        'detail'=>$schema('detail',['mode'=>growthApiEnum([...$mode['enum'],'dispatch']),'id'=>$id],['mode','id'])+
            ['description'=>'Inspect persisted Native object, including ended/archived records. No experiment registration or authoring role.'],
        'preview'=>$schema('preview',$intent,['operation_id','draft','action']),
        'execute'=>$schema('execute',$intent+['approval'=>$approval],['operation_id','draft','action','approval']),
        'recover'=>$schema('recover',['operation_id'=>$opId],['operation_id']),
        'report'=>['oneOf'=>[
            $schema('report',['kind'=>growthApiEnum(['promotion']),'id'=>$id,
                'since'=>$id,'until'=>$id,'route'=>$str,'server'=>$id,'plan'=>$id,
                'audience'=>['oneOf'=>[$id,$str]]],['kind','id']),
            $schema('report',['kind'=>growthApiEnum(['dispatch']),'id'=>$id],['kind','id']),
            $schema('report',['kind'=>growthApiEnum(['rule']),'id'=>$id,'after'=>$num],['kind','id']),
            $schema('report',['kind'=>growthApiEnum(['trial']),'id'=>$id,'round'=>$id,'days'=>$id],['kind','id','round'])
        ],'description'=>'Exact Native promotion/Wallet report, individual dispatch attribution or paged scheduled occurrences. Null windows or conversion means not measurable. Do not sum distinct occurrences as unique conversions.'],
        'history'=>$schema('history',['after_operation_id'=>$opId,'limit'=>$id,'state'=>growthApiEnum(['all','unconfirmed','completed'])]),
        'retry'=>$schema('retry',['operation_id'=>$opId],['operation_id']),
        'transition'=>['oneOf'=>$transition,'description'=>'Native mode-specific target and transition; preview then explicitly authorized execute.'],
        'registry'=>['oneOf'=>$registry,'description'=>'List records or preview/execute a single typed registry change.'],
        'allocation'=>['oneOf'=>$allocation,'description'=>'Preview or execute the exact approved allocation.'],
        'select'=>$schema('select',['selection'=>growthApiSelectionSchema()],['selection'])
    ];
}
function growthApiOperations(): array {
    return ['method'=>'POST','path'=>'/api.php','authorization'=>null,'requires_native_process'=>true,
        'description'=>'Instance-scoped Native reads and explicitly authorized CRM coordination using the same Bearer principal. Preview is not Owner authorization. Retain the exact intent; recover before retry after uncertainty.',
        'parameters'=>['command'=>['required'=>true,'schema'=>growthApiEnum(['campaign_operations'])],
            'instance'=>['required'=>true,'schema'=>['type'=>'string']]],
        'operations'=>growthApiOperationSchemas(),'operation_authorization'=>growthOperationAuthorization(),
        'coordinate_requires_current_native_actor'=>true,'requires_native_process_except'=>['capabilities'],'capability_source_probe_requires_native_process'=>true,
        'registry_records'=>growthApiRegistrySchemas(),'selection_handle'=>growthApiSelectionHandleSchema(),
        'segment_selection_definition'=>growthApiObject(['kind'=>growthApiEnum(['crm_selection']),'selection'=>growthApiSelectionHandleSchema()],['kind','selection']),
        'workflow'=>[
            'source_features'=>'Send campaign_operations operation=capabilities with source=true and the selected instance. Actual source support is separate from authorization; source_contracts lists installed condition vocabularies and registered payment choices, not actual method availability. Omit source for transport-only discovery.',
            'campaign_stages'=>'Prepare a supported campaign to load ordered stages (key, revision, message, timing, conditions). A supported campaign prepare also returns stage_template from Native, and stage_observations may describe states of matching loaded revisions for display only. New stages use fresh 32-hex keys and null revision; use Native broadcast message with null schedule. Timing anchor is absolute/start/end; value is Unix seconds or signed offset; grace_seconds is the actual admission window. Stage conditions may reference earlier stage keys; use Native validation. stage_only preserves parent commercial terms.',
            'copy'=>'Prepare with copy=true from campaign, standalone broadcast or dispatch. Optional stage_keys selects original stage keys. Use exact returned copy_source and draft with action=save; incomplete copy is a working draft only, not eligible to apply/activate until Native validation succeeds. Resume the actor-owned saved draft with its key/revision and prepare a separate review.',
            'discover'=>'Use the same Bearer for capabilities, customer, catalogue, decision evidence, Native list/detail/report and authorized coordination. Inspect access.capabilities, access.instances and access.coordinate_instances before acting. For smaller discovery use GET capabilities query={"index":true}, then query={"command":"campaign_operations","operation":"report"}.',
            'select'=>'Send select with customer_ids, customers query, decision_intelligence query or reservation arm. Result selection is the handle; put it in segment draft.definition using segment_selection_definition. Counts/digest are not eligibility.',
            'plan'=>'Registry preview: kind, record_id, change, record (upsert only), fresh operation_id. Use registry_records. Allocation uses approved proposal, campaign_id, seed and treatment_basis_points. Execute by changing action to execute and adding preview.approval after explicit authorization.',
            'author'=>'Prepare returns draft. Preserve its mode/id/revision and all fields; edit only intended Native terms. For new segment apply; new campaign/coupon/gift/topup/reward/broadcast activate; existing edit apply; save stores a working draft only. For saved drafts send saved_key and saved_revision from prepare.',
            'trial'=>'Use mode trial with save or apply. Apply leaves the offer paused. Preview resume separately. Regrant starts a new paused round. Named buttons pin offer_id and offer_round. Campaign config.trial uses offer_id and round. Public buttons omit both fields.',
            'promotion'=>'Use a named segment ID in draft.config.segments. Explicit schedule replacement uses schedule_changed=true, start/end epoch seconds. Preserve retained immutable fields. For service pricing use commercial_quote; sample is only for Wallet gift/recharge benefit arithmetic.',
            'broadcast'=>'Use group=seg_<segment id>, content type=text with text and text_html for text drafts; preserve other content fields. buttons can be [[{"kind":"buy","text":"View offer"}]]. Null schedule is immediate admission; scheduled mode schedule or condition uses start_at, period_seconds, grace_seconds, cooldown_seconds. Native owns eligibility and delivery.',
            'execute'=>'Send preview with draft, action, fresh random 32-hex operation_id. Check preview.scope, facts and approval; after explicit authorization resend unchanged except operation=execute and approval. Receipt id is Native object identity, not delivery. Use prepare(mode,id) to reread actual persisted editable terms.',
            'measure'=>'Only fixed-arm experiments need registry measurement/journey bindings with actual persisted start and immutable reservation. Ordinary Native records are available without any registry binding via list, detail and report. Use reports for actual dispatch/rule/promotion evidence; read campaign_journey/outcomes/experiment_review by campaign and days.',
            'transition'=>'Use the mode-specific transition form: id for a Native object or saved_key for a working draft. Preview with a fresh operation_id and no approval; execute the same intent with action=execute and returned approval after explicit authorization. Use native_transitions for allowed verbs; readback is not proof of an unknown commit.',
            'recover'=>'History items identify target and working identity; use next_after_operation_id for paging. Recover by operation_id; only explicitly retry if retry_available and original intent is authorized. Unconfirmed transition or saved draft must not be blindly replayed. A committed receipt can coexist with readback_error.',
            'paging'=>'List drafts uses cursor/next_cursor; segment, broadcast and dispatch use after/next_after; promotion uses page/pages. Registry list uses after_record_id/next_after_record_id. Null continuation means end. Omit archived to include current and historical records; rule occurrence reports contain actual dispatch IDs.'
        ],'native_transitions'=>GROWTH_TRANSITION_ACTIONS,
        'unsupported_native_dependencies'=>['coupon_toggle_owns_separate_transaction','verified_copy_capture_requires_native_context']];
}
function growthApiIntentSchemas(): array {
    $id=['type'=>'string','pattern'=>'^[a-f0-9]{32}$'];
    $revision=['type'=>'string','pattern'=>'^[a-f0-9]{64}$'];
    $schemas=growthApiOperationSchemas();
    $preview=[$schemas['preview']];
    foreach (['transition','registry','allocation'] as $name) {
        foreach ($schemas[$name]['oneOf'] as $schema)
            if (($schema['properties']->action['enum']??[])===['preview']) $preview[]=$schema;
    }
    $schema=static fn($action,$fields,$required)=>growthApiObject(['action'=>growthApiEnum([$action])]+$fields,['action',...$required]);
    $bindings=growthApiList(growthApiObject(['from'=>$id,'target'=>['type'=>'string',
        'description'=>'Explicit null field in the typed request. Supported targets: transition.id or saved_key (target name id or saved_key), draft.group, draft.terms.group_id, draft.config.segments.N, saved_key/saved_revision, allocation.proposal_id (target proposal_id), and registry record_id (reservation), record.proposal_id (economics), record.rule_id (campaign promotion), record.automation_id (measurement broadcast rule), record.broadcast_id (measurement dispatch), or record.original_broadcast_id (journey dispatch).']],['from','target']));
    $template=['type'=>'object','description'=>'Existing typed mutation preview with matching operation_id. Explicit null slots may be filled only by supported receipt bindings; all other fields use the same preview contract.'];
    $step=growthApiObject(['operation_id'=>$id,'request'=>$template+['nullable'=>true],
        'depends_on'=>growthApiList($id),'bindings'=>$bindings,'missing_input'=>['type'=>'string',
        'description'=>'Required if request is null; explicit unresolved decision.']],['operation_id','request']);
    return [
        'prepare'=>$schema('prepare',['request'=>['oneOf'=>$preview]],['request']),
        'inspect'=>$schema('inspect',['operation_id'=>$id],['operation_id']),
        'list'=>$schema('list',['after_operation_id'=>$id,'limit'=>growthApiInteger(1),'search'=>['type'=>'string'],'mode'=>['type'=>'string'],'states'=>growthApiList(growthApiEnum(growthIntentStates()))],[]),
        'preview'=>$schema('preview',['operation_id'=>$id,'revision'=>$revision],['operation_id','revision']),
        'execute'=>$schema('execute',['operation_id'=>$id,'revision'=>$revision,'approval'=>$revision],['operation_id','revision','approval']),
        'cancel'=>$schema('cancel',['operation_id'=>$id,'revision'=>$revision],['operation_id','revision']),
        'reconcile'=>$schema('reconcile',['operation_id'=>$id],['operation_id']),
        'retry'=>$schema('retry',['operation_id'=>$id,'revision'=>$revision,'approval'=>$revision],['operation_id','revision','approval']),
        'plan_prepare'=>$schema('plan_prepare',['plan_id'=>$id,'title'=>['type'=>'string'],'steps'=>growthApiList($step)+['minItems'=>1]],['plan_id','title','steps']),
        'plan_inspect'=>$schema('plan_inspect',['plan_id'=>$id],['plan_id']),
        'plan_list'=>$schema('plan_list',['after_plan_id'=>$id,'limit'=>growthApiInteger(1),'search'=>['type'=>'string'],'state'=>growthApiEnum(growthPlanStates())],[]),
        'plan_continue'=>$schema('plan_continue',['plan_id'=>$id,'revision'=>$revision],['plan_id','revision']),
        'plan_supply'=>$schema('plan_supply',['plan_id'=>$id,'revision'=>$revision,'operation_id'=>$id,'request'=>$template,'bindings'=>$bindings],
            ['plan_id','revision','operation_id','request'])
    ];
}
function growthApiIntents(): array {
    $schemas=growthApiIntentSchemas();
    return ['method'=>'POST','alternate_methods'=>['GET'],'path'=>'/api.php','authorization'=>'coordinate','requires_native_process'=>true,
        'description'=>'Durable business intent lifecycle. Prepare persists a complete existing typed mutation preview before effects; execute only its exact reviewed revision and approval. Same current Native actor and instance authority as existing coordination.',
        'parameters'=>['command'=>['required'=>true,'schema'=>growthApiEnum(['operations'])],
            'instance'=>['required'=>true,'schema'=>['type'=>'string']],
            'query'=>['required'=>false,'schema'=>['type'=>'string'],'json_schema'=>['oneOf'=>[$schemas['inspect'],$schemas['list'],$schemas['plan_inspect'],$schemas['plan_list']]]]],
        'operations'=>$schemas,'operation_methods'=>array_map(static fn($action)=>growthIntentMethod(['action'=>$action]),
            array_combine(array_keys($schemas),array_keys($schemas))),
        'operation_authorization'=>array_fill_keys(array_keys($schemas),['default'=>'coordinate']),
        'workflow'=>[
            'prepare'=>'Use a fresh 32-hex operation_id inside request. Submit the existing campaign_operations preview, transition preview, registry preview or allocation preview shape. Re-submit same Prepare after lost acknowledgement to recover the same intent.',
            'inspect'=>'GET query={"action":"inspect","operation_id":"..."} is read-only. A prepared or ready state is not authorization or a Native mutation.',
            'execute'=>'POST action=execute, operation_id, revision and approval from the exact ready intent after explicit authorization. No re-entry of the payload. Revalidate current Native facts and actor before effects. A committed receipt is not downstream delivery.',
            'recover'=>'Reconcile a possibly admitted intent before an explicitly authorized retry. Prepared/ready/review_required/failed can re-preview or cancel; admitted cannot cancel. Uncertain transitions and saved drafts are not blindly retried.',
            'history'=>'GET list is instance/actor scoped, keyset paged with next_after_operation_id. Older records remain visible with only actually retained evidence.',
            'plans'=>'Prepare an ordered plan of existing typed mutation previews with unique stable step operation IDs. depends_on references earlier steps; bindings fill explicit null slots from confirmed typed receipts. Null request plus missing_input records a missing decision. plan_supply fills that decision once at the exact plan revision. plan_continue prepares eligible steps but never executes them; use normal operation execute with exact approval. Inspect/list are read-only. Completed steps are not repeated.']
    ];
}
function growthApiAccess(array $config): array {
    return ['mode'=>isset($config['_principal_capabilities'])?'bearer':'trusted_local',
        'capabilities'=>$config['_principal_capabilities']??['read','maintain'],
        'instances'=>array_keys(growthVisibleInstances($config)),
        'coordinate_instances'=>$config['_coordinate_instances']??[],
        'native_authority_checked_on_coordination'=>true];
}
function growthApiCapabilityInput(mixed $raw): ?array {
    if ($raw===null) return null;
    $q=is_string($raw)?json_decode($raw,false,512,JSON_THROW_ON_ERROR):$raw;
    if (!$q instanceof stdClass) throw new RuntimeException('capability_query_invalid');
    $q=get_object_vars($q);
    if ($q===['index'=>true]) return $q;
    if (array_diff(array_keys($q),['command','operation','index','dataset','mode','metrics'])||
        !is_string($q['command']??null)||!isset(growthApiCommands()[$q['command']]))
        throw new RuntimeException('capability_query_invalid');
    if ($q['command']==='analytics') {
        if (array_key_exists('operation',$q)) throw new RuntimeException('capability_query_invalid');
        if (array_key_exists('index',$q)) {
            if ($q['index']!==true||count($q)!==2) throw new RuntimeException('capability_query_invalid');
        } elseif (array_key_exists('dataset',$q)) {
            if (!is_string($q['dataset'])||!isset(growthAnalyticsDatasets()[$q['dataset']])||
                array_key_exists('mode',$q)&&!in_array($q['mode'],['aggregate','rows'],true))
                throw new RuntimeException('capability_query_invalid');
            if (array_key_exists('metrics',$q)) {
                if (($q['mode']??'aggregate')==='rows') throw new RuntimeException('capability_query_invalid');
                growthAnalyticsNames($q['metrics'],growthAnalyticsDatasets()[$q['dataset']]['metrics']);
            }
        } elseif (array_intersect(array_keys($q),['mode','metrics'])) throw new RuntimeException('capability_query_invalid');
        return $q;
    }
    if (array_intersect(array_keys($q),['index','dataset','mode','metrics'])) throw new RuntimeException('capability_query_invalid');
    if (array_key_exists('operation',$q)&&(!in_array($q['command'],['campaign_operations','operations'],true)||
        !is_string($q['operation'])||!isset(growthApiCommands()[$q['command']]['operations'][$q['operation']])))
        throw new RuntimeException('capability_query_invalid');
    return $q;
}
function growthApiCapabilities(array $config,mixed $raw=null): array {
    $focus=growthApiCapabilityInput($raw);$commands=growthApiCommands();
    $instances=[];
    foreach (growthVisibleInstances($config) as $key=>$i) $instances[(string)$key]=['name'=>$i['name']??(string)$key];
    if (($focus['index']??false)===true&&!isset($focus['command'])) {
        $commands=array_map(static fn($c)=>array_intersect_key($c,array_flip(['method','alternate_methods','path','authorization','description','operation_authorization'])), $commands);
    } elseif (isset($focus['command'])) {
        $name=$focus['command'];$commands=[$name=>$commands[$name]];
        if ($name==='analytics'&&(isset($focus['dataset'])||isset($focus['index']))) {
            $c=&$commands[$name];$index=($focus['index']??false)===true;
            $mode=$focus['mode']??(isset($focus['metrics'])?'aggregate':null);
            $c=array_replace($c,growthAnalyticsDiscovery($focus['dataset']??null,$mode,$index,$focus['metrics']??null));
            if ($index) unset($c['parameters']['query']['json_schema']);
            else $c['parameters']['query']['json_schema']=growthAnalyticsSchema($focus['dataset'],$mode);
            unset($c);
        }
        if (isset($focus['operation'])) {
            $op=$focus['operation'];$c=&$commands[$name];
            $c['operations']=[$op=>$c['operations'][$op]];
            $c['operation_authorization']=[$op=>$c['operation_authorization'][$op]];
            if (isset($c['operation_methods'])) $c['operation_methods']=[$op=>$c['operation_methods'][$op]];
            if ($op!=='registry') unset($c['registry_records']);
            if (!in_array($op,['select','prepare','preview','execute','registry'],true))
                unset($c['selection_handle'],$c['segment_selection_definition']);
            if ($op!=='transition') unset($c['native_transitions']);
            unset($c);
        }
    }
    return ['format_version'=>GROWTH_FORMAT,'command'=>'capabilities','ok'=>true,'instances'=>(object)$instances,
        'discovery'=>['start'=>['index'=>true],'command'=>['command'=>'analytics','index'=>true],
            'dataset'=>['command'=>'analytics','dataset'=>'purchase_events','mode'=>'aggregate'],
            'operation'=>['command'=>'campaign_operations','operation'=>'report'],
            'instructions'=>'Use compact index then focused schemas (query={"command":"<name>"}); query is one JSON-serialized object. Do not load full OpenAPI or all capabilities for an individual task.'],
        'customer_identity'=>['field'=>'customer_id','basis'=>'native_telegram_numeric_id','scope'=>'instance','unknown'=>null],
        'commands'=>$commands,'access'=>growthApiAccess($config),'focus'=>$focus,
        'result_contract'=>['transport_success_not_application_success','check_ok_and_individual_instance_errors',
            'check_source_cutoff_freshness_coverage','next_offset_next_after_next_cursor_null_means_end',
            'live_pages_not_frozen_selection','technical_approval_not_owner_authorization','native_committed_not_delivery_ack','crm_committed_not_native_launch',
            'recover_same_operation_id_before_retry','monetary_unit_toman','time_epoch_seconds_unless_named_otherwise',
            'volume_bytes_not_traffic']];
}
function growthApiOpenApi(): array {
    $commands=growthApiCommands();$paths=[];
    foreach (['GET','POST'] as $method) {
        $names=array_keys(array_filter($commands,static fn($c)=>in_array($method,growthApiMethods($c),true)));
        $p=[['name'=>'command','in'=>'query','required'=>$method==='POST','schema'=>growthApiEnum($names)+($method==='GET'?['default'=>'status']:[]),
            'description'=>'Start with GET command=capabilities, query={"index":true}. Fetch the focused command, dataset or operation definition before forming a request.'],
            ['name'=>'instance','in'=>'query','required'=>false,'schema'=>['type'=>'string'],'description'=>'Configured instance key; required by instance-scoped commands.']];
        if ($method==='GET') $p=[...$p,
            ['name'=>'query','in'=>'query','required'=>false,'schema'=>['type'=>'string'],'description'=>'JSON-serialized command-specific object, not nested query parameters. For analytics discover the dataset/mode schema via capabilities.'],
            ['name'=>'days','in'=>'query','required'=>false,'schema'=>['type'=>'string'],'description'=>'Positive observation days, or comma-separated days for intelligence.'],
            ['name'=>'campaign','in'=>'query','required'=>false,'schema'=>['type'=>'string']]];
        $op=['operationId'=>$method==='GET'?'crmRead':'crmOperate','summary'=>$method==='GET'?'Read CRM evidence and discover analytical commands':'Read analytics/commercial evidence by JSON body, refresh/review or explicitly authorized Native coordination',
            'description'=>'Use one configured Bearer principal for all permitted commands. Inspect capabilities for current scope and required capability; coordination additionally checks current Native authority. HTTP 200 may contain ok=false or partial evidence.',
            'parameters'=>$p,'security'=>[['bearerAuth'=>[]]],
            'responses'=>['200'=>['description'=>'JSON result or OpenAPI document; check application ok and completeness.','content'=>['application/json'=>['schema'=>['type'=>'object']]]],
                '400'=>['description'=>'Invalid command or parameters'],'401'=>['description'=>'Authentication required'],
                '403'=>['description'=>'Instance or capability not authorized'],'405'=>['description'=>'Wrong method'],'503'=>['description'=>'Unavailable capability or configuration']]];
        if ($method==='POST') $op['requestBody']=['required'=>false,'description'=>'No body for refresh/review. analytics, commercial_quote and audience_preview accept their query objects and use read authorization. campaign_operations requires an instance and one typed object; only coordination requires a mapped Native actor.',
            'content'=>['application/json'=>['schema'=>['oneOf'=>[...array_values($commands['campaign_operations']['operations']),...array_values(array_filter($commands['operations']['operations'],static fn($action)=>growthIntentMethod(['action'=>$action])==='POST',ARRAY_FILTER_USE_KEY)),...array_map(static fn($name)=>$commands[$name]['parameters']['query']['json_schema'],['analytics','commercial_quote','audience_preview'])]]]]];
        $paths['/api.php'][strtolower($method)]=$op;
    }
    return ['openapi'=>'3.0.3','info'=>['title'=>'AChBot CRM','version'=>'3.6.0','description'=>'Private instance-scoped analytical and explicitly authorized campaign operations.'],
        'servers'=>[['url'=>'.']],'paths'=>$paths,'components'=>['securitySchemes'=>['bearerAuth'=>['type'=>'http','scheme'=>'bearer']]],
        'x-ach-crm-commands'=>$commands];
}
