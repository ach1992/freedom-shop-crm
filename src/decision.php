<?php
declare(strict_types=1);

require_once __DIR__.'/customers.php';
require_once __DIR__.'/purchased_volume.php';

// These are review suggestions, not customer eligibility rules. Ordering is
// an operator-adjustable presentation preference, not a prediction or gate.
const GROWTH_DECISION_SIGNALS=['evidence_review','payment_service_review','renewal_review',
    'support_review','referral_reward_review','purchased_allowance_evidence_review','abandoned_first_buy_review','winback_review','purchased_allowance_expansion_review',
    'volume_addon_review','time_addon_review','retained_value_decline_review','first_buy_review',
    'loyalty_review','no_specific_action'];
const GROWTH_DECISION_CONTEXT=['acquisition','economics','campaigns'];

function growthDecisionTerms(mixed $raw): array {
    growthEconomicShape($raw,['payable_toman','duration_days','volume_state','purchased_volume_bytes','evidence_ref','observed_at','economics','observation_days','plan_id','server_id']);
    $state=$raw->volume_state??'unknown';
    if (!in_array($state,['finite','unlimited','nonapplicable','unknown'],true))
        throw new RuntimeException('decision_invalid_volume_state');
    $bytes=growthEconomicNumber($raw->purchased_volume_bytes??null,1);
    if (($state==='finite')!==($bytes!==null)) throw new RuntimeException('decision_invalid_volume_state');
    $pay=growthEconomicNumber($raw->payable_toman??null);
    $economic=null;
    if (property_exists($raw,'economics')) {
        growthEconomicShape($raw->economics,array_values(array_diff(GROWTH_ECONOMIC_ARM_FIELDS,['payable_toman'])));
        $economic=growthEconomicArmInput((object)(get_object_vars($raw->economics)+['payable_toman'=>$pay]));
    }
    return ['payable_toman'=>$pay,
        'plan_id'=>growthEconomicNumber($raw->plan_id??null,1),'server_id'=>growthEconomicNumber($raw->server_id??null,1),
        'observation_days'=>growthEconomicNumber($raw->observation_days??null,1),
        'economics'=>$economic,
        'duration_days'=>growthEconomicNumber($raw->duration_days??null,1,intdiv(PHP_INT_MAX,86400)),
        'volume_state'=>$state,'purchased_volume_bytes'=>$bytes,
        'evidence_ref'=>growthEconomicString($raw->evidence_ref??null),
        'observed_at'=>growthEconomicNumber($raw->observed_at??null,1)];
}

function growthDecisionList(mixed $value,array $allowed,string $code): array {
    if (!is_array($value)||!array_is_list($value)) throw new RuntimeException($code);
    $out=[];
    foreach ($value as $v) {
        if (!is_string($v)||!in_array($v,$allowed,true)||in_array($v,$out,true))
            throw new RuntimeException($code);
        $out[]=$v;
    }
    return $out;
}
function growthDecisionInput(mixed $raw,?string $selected): array {
    if ($raw===null) $raw=new stdClass();
    if (is_string($raw)) {
        try {$raw=json_decode($raw,false,512,JSON_THROW_ON_ERROR);}
        catch (JsonException) {throw new RuntimeException('decision_invalid_query');}
    }
    growthEconomicShape($raw,['customer_id','days','end_exclusive','costs','filters','signals','priority','limit','offset','terms','context','campaign','view']);
    $p=growthPurchaseInput((object)['customer_id'=>$raw->customer_id??null,'days'=>[$raw->days??90],
        'end_exclusive'=>$raw->end_exclusive??null,'costs'=>$raw->costs??[]],$selected);
    $explorer=growthCustomerInput('customers',(object)['filters'=>$raw->filters??new stdClass(),
        'limit'=>$raw->limit??50,'offset'=>$raw->offset??0]);
    $signals=property_exists($raw,'signals')?growthDecisionList($raw->signals,GROWTH_DECISION_SIGNALS,'decision_invalid_signals'):null;
    $priority=growthDecisionList($raw->priority??GROWTH_DECISION_SIGNALS,GROWTH_DECISION_SIGNALS,'decision_invalid_priority');
    $priority=[...$priority,...array_diff(GROWTH_DECISION_SIGNALS,$priority)];
    $context=growthDecisionList($raw->context??[],GROWTH_DECISION_CONTEXT,'decision_invalid_context');
    $campaign=growthEconomicString($raw->campaign??null,true);
    if ($campaign!==null&&!in_array('campaigns',$context,true)) throw new RuntimeException('decision_campaign_requires_context');
    $view=$raw->view??'ranked';
    if (!in_array($view,['ranked','summary'],true)) throw new RuntimeException('decision_invalid_view');
    $terms=null;
    if (property_exists($raw,'terms')) {
        if ($p['customer_id']===null) throw new RuntimeException('decision_terms_require_customer');
        growthEconomicShape($raw->terms,['ordinary','offer']);
        $terms=['ordinary'=>growthDecisionTerms($raw->terms->ordinary??null),
            'offer'=>growthDecisionTerms($raw->terms->offer??null)];
    }
    // The underlying purchase reader handles exact-scope and cost validation.
    // Its history page is not part of this result; Customer 360 remains owner.
    $p['limit']=1;
    return ['purchase'=>$p,'decision'=>['filters'=>$explorer['filters'],'signals'=>$signals,'priority'=>$priority,
        'limit'=>$explorer['limit'],'offset'=>$explorer['offset'],'terms'=>$terms,'view'=>$view],'context'=>$context,'campaign'=>$campaign];
}
function growthDecisionHistoryReview(array $p,array $s): bool {
    // Current health can use the broader UID-associated P8 friction
    // overlays. They never decide coverage of a historical P11 window.
    return !$p['identity_known']||$p['unknown_native_sales']>0||
        $p['unknown_event_dates']>0||!empty($s['review_reasons']);
}
function growthDecisionHistory(array $s): array {
    return ($s['history']??[])+['positive_events'=>0,'retained_net_toman'=>0,'subscription_events'=>0,
        'by_owner'=>[],'last_paid_at'=>null,'retained_net90_toman'=>0,'first_subscription_at'=>null,
        'last_subscription'=>null,'volume_events'=>0,'time_events'=>0];
}
function growthDecisionWindow(array $s,array $w,bool $identityKnown): array {
    $complete=$identityKnown&&empty($s['uncertainty']);
    $g=growthPurchaseFinishGroup($s['group']??growthPurchaseEmptyGroup(['purchased_volume_bytes']),$complete);
    $u=$g['units']['purchased_volume_bytes'];
    $subs=$s['subscriptions']??0;
    return ['start'=>$w['start'],'end_exclusive'=>$w['end_exclusive'],
        'positive_events'=>$g['positive_events'],'retained_positive_service_net_toman'=>$g['retained_positive_service_net_toman'],
        'financial_coverage_complete'=>$complete,'uncertainty'=>(object)($s['uncertainty']??[]),
        'excluded'=>(object)($s['excluded']??[]),'purchased_volume_bytes'=>$u,
        'exact_comparable_finite_bytes'=>$u['unlimited_events']===0?$u['exact_finite_total']:null,
        'subscription_events'=>$subs,'subscription_net_toman'=>$s['subscription_net']??0,
        'mean_retained_net_per_subscription_event_toman'=>$subs?($s['subscription_net']??0)/$subs:null,
        'subscription_history_complete_through_end'=>$identityKnown&&($s['subscription_uncertainty']??0)===0,
        'last_subscription_before_end'=>$s['last_subscription']??null,
        'volume_addon_events'=>$s['volume']??0,'time_addon_events'=>$s['time']??0,
        'legacy_uid_only_events'=>$g['legacy_uid_only_events']];
}
// Cohorts remain the explicitly UID-associated native P8 context. P11
// financial/behavioral filters use the same qualified facts as ranking.
function growthDecisionMatches(array $h,array $filters,int $cutoff): bool {
    if (isset($filters['history_review'])&&$filters['history_review']!==$h['retained_history_review']) return false;
    unset($filters['history_review']);
    $p=$h['customer'];$o=$h['observed_history'];$last=$o['last_subscription'];
    $p['retained_positive_service_net_toman']=$o['retained_net_toman'];
    $p['retained_positive_service_net90_toman']=$o['retained_net90_toman'];
    $p['subscription_count']=$o['subscription_events'];
    $p['subscription_behavior']=growthPlanningBehavior($o['subscription_events'],$o['first_subscription_at']??0,$last['request_at']??0);
    $p['paid_recency']=growthPlanningRecency(['positive_events'=>$o['positive_events'],'last_paid'=>$o['last_paid_at']??0,
        'unknown_event_dates'=>(int)$h['retained_history_review']],$cutoff);
    if ($o['positive_events']===0&&$h['retained_history_review']) $p['paid_recency']='unknown';
    $p['observed_paid_recency']=growthPlanningObservedRecency(['positive_events'=>$o['positive_events'],'last_paid'=>$o['last_paid_at']??0],$cutoff);
    $p['observed_last_paid_days']=$o['last_paid_at']!==null?intdiv($cutoff-$o['last_paid_at'],86400):null;
    $p['last_paid_days']=!$h['retained_history_review']?$p['observed_last_paid_days']:null;
    $p['last_plan_id']=$last['plan_id']??null;$p['last_server_id']=$last['server_id']??null;
    $p['volume_count']=$o['volume_events'];$p['time_count']=$o['time_events'];
    return growthCustomerMatches($p,$filters);
}
function growthDecisionCompareExact(int|string $a,int|string $b): int {
    $a=(string)$a;$b=(string)$b;return strlen($a)<=>strlen($b)?:strcmp($a,$b);
}
function growthDecisionHealth(array $p,array $s,array $windows,array $options,?int $uid,array $policy,array $aux=[]): array {
    $review=growthDecisionHistoryReview($p,$s);
    $history=growthDecisionHistory($s);
    $current=growthDecisionWindow($s['current']??[],$windows['current'],$p['identity_known']);
    $previous=growthDecisionWindow($s['previous']??[],$windows['previous'],$p['identity_known']);
    $mature=$p['registered_at']!==null&&$p['registered_at']<=$previous['start'];
    $sameComparable=$current['financial_coverage_complete']&&$previous['financial_coverage_complete']&&$mature;
    $signals=[];
    if ($review||$p['registered_at']===null||array_sum(array_filter($aux['referrals']??[],static fn($k)=>str_contains($k,'_native_owner_unresolved_')||str_contains($k,'_native_owner_mismatch_'),ARRAY_FILTER_USE_KEY))>0) $signals[]='evidence_review';
    if ($p['unresolved_markers']>0) $signals[]='payment_service_review';
    if (($aux['support']['waiting_staff']??0)>0||($aux['support']['waiting_customer']??0)>0) $signals[]='support_review';
    if (array_sum(array_filter($aux['referrals']??[],static fn($k)=>str_ends_with($k,'_NEEDS_REVIEW'),ARRAY_FILTER_USE_KEY))>0) $signals[]='referral_reward_review';
    if ($p['valid_local_orders']>0&&$p['expiring7_orders']>0) $signals[]='renewal_review';
    if (!$history['positive_events']&&!$p['valid_local_orders']&&!$review&&($p['abandoned30']||$p['cohort']==='never_paid_legacy_failed30'))
        $signals[]='abandoned_first_buy_review';
    if ($history['positive_events']>0&&$p['valid_local_orders']===0) $signals[]='winback_review';
    $cv=$current['exact_comparable_finite_bytes'];$pv=$previous['exact_comparable_finite_bytes'];
    if (!$current['purchased_volume_bytes']['retained_unit_evidence_complete']||!$previous['purchased_volume_bytes']['retained_unit_evidence_complete'])
        $signals[]='purchased_allowance_evidence_review';
    // A numeric comparison is over purchased allowance only, never usage.
    if ($p['valid_local_orders']>0&&$sameComparable&&$cv!==null&&$pv!==null&&growthDecisionCompareExact($cv,$pv)>0)
        $signals[]='purchased_allowance_expansion_review';
    if ($p['valid_local_orders']>0&&$current['volume_addon_events']>0) $signals[]='volume_addon_review';
    if ($p['valid_local_orders']>0&&$current['time_addon_events']>0) $signals[]='time_addon_review';
    if ($p['valid_local_orders']>0&&$sameComparable&&$current['retained_positive_service_net_toman']<$previous['retained_positive_service_net_toman'])
        $signals[]='retained_value_decline_review';
    if (!$history['positive_events']&&!$p['valid_local_orders']&&!$review) $signals[]='first_buy_review';
    if ($history['subscription_events']>1) $signals[]='loyalty_review';
    if (!$signals) $signals[]='no_specific_action';
    // Keep multiple reasons, rank the first observed reason in the chosen
    // ordering. No score is interpreted as churn probability or uplift.
    $ordered=array_values(array_intersect($options['priority'],$signals));
    $reserved=$uid!==null&&($policy['summary']['reservations_provided']??false)?isset($policy['reserved'][$uid]):null;
    $test=$uid!==null&&($policy['summary']['test_accounts_provided']??false)?isset($policy['tests'][$uid]):null;
    return ['customer_id'=>$p['customer_id'],'rank'=>array_search($ordered[0],$options['priority'],true)+1,
        'signals'=>$ordered,'primary_signal'=>$ordered[0],'customer'=>$p,'periods'=>['current'=>$current,'previous'=>$previous],
        'full_comparable_registration_windows'=>$mature,'retained_history_review'=>$review,
        'observed_customer_value_toman'=>$history['retained_net_toman'],'observed_history'=>$history,
        'observed_value_basis'=>'dated_native_owner_match_and_registration_compatible_legacy_uid_proxy',
        'retained_owner_evidence'=>(object)($s['owner_evidence']??[]),
        'unallocated_retained_evidence'=>(object)($s['unallocated_evidence']??[]),
        'history_review_reasons'=>(object)($s['review_reasons']??[]),
        'forecast_ltv_toman'=>null,
        'contact_context'=>['known_protected_experiment'=>$reserved,'known_test_account'=>$test,
            'marketing_preference'=>$p['marketing_preference'],'not_clearance'=>true],
        'alternatives'=>['review_existing_evidence','ordinary_terms','compare_proposed_terms','no_offer_or_action'],
        'churn_confirmed'=>null,'actual_usage'=>null,'support_ticket_evidence'=>isset($aux['support'])?(object)$aux['support']:null,'referral_reward_evidence'=>isset($aux['referrals'])?(object)$aux['referrals']:null,'acquisition_attribution'=>null,
        'launch_authorized'=>false];
}
function growthDecisionCompare(array $h,array $terms,int $cutoff): array {
    $current=$h['periods']['current'];
    $span=$current['end_exclusive']-$current['start'];
    $full=$h['customer']['registered_at']!==null&&$h['customer']['registered_at']<=$current['start'];
    $out=[];$last=$current['last_subscription_before_end']['net_toman']??null;
    foreach ($terms as $name=>$t) {
        if ($t['observed_at']!==null&&$t['observed_at']>$cutoff) throw new RuntimeException('decision_future_terms');
        $fraction=$t['duration_days']===null?null:$t['duration_days']*86400/$span;
        $net=$fraction!==null&&$full&&$current['financial_coverage_complete']?
            $fraction*$current['retained_positive_service_net_toman']:null;
        $bytes=$fraction!==null&&$full&&$current['exact_comparable_finite_bytes']!==null?
            $fraction*(float)$current['exact_comparable_finite_bytes']:null;
        $mean=$current['financial_coverage_complete']?$current['mean_retained_net_per_subscription_event_toman']:null;
        $pay=$t['payable_toman'];
        $out[$name]=['terms'=>$t,'conditional_economics'=>$t['economics']===null?null:growthEconomicArm($t['economics']),'known_historical_net_equivalent_toman'=>$net,
            'historical_purchased_allowance_equivalent_bytes'=>$bytes,
            'payable_to_mean_retained_subscription_event_ratio'=>$pay!==null&&$mean>0?$pay/$mean:null,
            'payable_to_last_retained_subscription_event_ratio'=>$pay!==null&&$current['subscription_history_complete_through_end']&&
                $last>0?$pay/$last:null,
            'full_substitution_payable_minus_historical_net_toman'=>$pay!==null&&$net!==null?$pay-$net:null,
            'finite_allowance_difference_bytes'=>$bytes!==null&&$t['volume_state']==='finite'?$t['purchased_volume_bytes']-$bytes:null,
            'payable_per_duration_day_toman'=>$pay!==null&&$t['duration_days']!==null?$pay/$t['duration_days']:null,
            'payable_per_included_gib_toman'=>$pay!==null&&$t['volume_state']==='finite'?$pay*1073741824/$t['purchased_volume_bytes']:null];
    }
    $a=$out['ordinary']['terms'];$b=$out['offer']['terms'];
    // Prospective per-assigned contribution uses the existing P4 exact
    // arithmetic and independently supplied rates/costs. Only a common
    // stated observation horizon supports an incremental comparison.
    $incremental=null;
    if ($a['economics']!==null&&$b['economics']!==null&&$a['observation_days']!==null&&$a['observation_days']===$b['observation_days']) {
        $ao=$out['ordinary']['conditional_economics'];$bo=$out['offer']['conditional_economics'];
        $old=growthEconomicContributionTerms(-1,$ao['expected_unit_contribution_toman'],$a['economics']['conversion_bps'],$a['economics']['per_assigned_toman']);
        $new=growthEconomicContributionTerms(1,$bo['expected_unit_contribution_toman'],$b['economics']['conversion_bps'],$b['economics']['per_assigned_toman']);
        if ($old!==null&&$new!==null) $incremental=growthEconomicEstimate([...$old,...$new]);
    }
    return $out+['offer_minus_ordinary_payable_toman'=>$a['payable_toman']!==null&&$b['payable_toman']!==null?
        $b['payable_toman']-$a['payable_toman']:null,
        'no_offer'=>['observed_reference'=>$current,'future_net_toman'=>null],
        'basis'=>'explicit_unverified_terms_and_linear_historical_full_substitution_scenario',
        'incremental_contribution_toman'=>$incremental,'incremental_contribution_basis'=>'conditional_offer_minus_ordinary_per_assigned_common_observation_horizon','launch_authorized'=>false,
        'limitations'=>['not_native_payable_or_eligibility_verification','historical_net_not_single_payment_or_cash',
            'duration_normalization_not_forecast','no_measured_usage','displacement_not_incremental_profit','prospective_assumptions_not_observed_causal_effect']];
}
function growthDecisionRun(array $config,?string $selected,mixed $raw,?array &$selection=null): array {
    $q=growthDecisionInput($raw,$selected);$options=$q['purchase'];$options['decision']=$q['decision'];
    if ($selection!==null) $options['decision']['collect_selection']=true;
    $policyError=null;
    try {$policy=growthPlanningPolicy($config);}
    catch(Throwable $e) {$policy=[];$policyError=growthError($e,'decision_planning_policy');}
    // Private UID-keyed sets cross only the existing local stdin transport.
    // Never expose them or the transport input in the API result.
    $options['decision_policy']=['summary'=>$policy['summary']??null,'reserved'=>$policy['reserved']??[],'tests'=>$policy['tests']??[]];
    $results=[];$ok=true;
    foreach (growthVisibleInstances($config) as $key=>$i) {
        $key=(string)$key;if ($selected!==null&&$selected!==$key) continue;
        $base=['instance'=>$key,'name'=>is_array($i)&&is_string($i['name']??null)?$i['name']:$key];
        try {
            growthValidateInstance($key,$i,$config['analytics']);
            $result=growthPurchaseChild($i,$options);
            if (isset($result['error'])) $ok=false;
            elseif (!is_array($result['decision']??null)||($options['customer_id']!==null&&$result['decision']['found']!==$result['found']))
                throw new RuntimeException('decision_report_contract_mismatch');
            if ($selection!==null&&!isset($result['error'])) {
                $selection[$key]=$result['decision']['selection'];
                unset($result['decision']['selection']);
            }
            unset($result['page']);
            $results[$key]=$base+$result;
        } catch(Throwable $e) {$ok=false;$results[$key]=$base+['error'=>growthError($e,'decision_source')];}
    }
    $context=[];
    foreach ($q['context'] as $which) {
        try {
            $r=match($which) {
                'acquisition'=>growthIntelligenceRun($config,$selected,$options['days']),
                'economics'=>growthOpportunitiesRun($config,$selected),
                'campaigns'=>growthExperimentRun($config,$selected,$options['days'][0],$q['campaign'],true)
            };
            $context[$which]=$r;if (!$r['ok']) $ok=false;
        } catch(Throwable $e) {$ok=false;$context[$which]=['ok'=>false,'error'=>growthError($e,'decision_'.$which)];}
    }
    return ['format_version'=>GROWTH_FORMAT,'command'=>'decision_intelligence','ok'=>$ok,'query'=>$q,
        'instances'=>(object)$results,'planning_policy'=>growthPublicPolicySummary($config,$policy['summary']??null),'planning_policy_error'=>$policyError,
        'context'=>(object)$context,'launch_authorized'=>false,
        'limitations'=>['advisory_rank_not_contact_eligibility','observed_local_status_not_confirmed_churn',
            'purchased_allowance_not_traffic','retained_history_not_complete_lifetime','no_future_ltv_or_causal_lift',
            'separate_context_snapshots_not_atomic','campaign_protection_context_not_full_clearance',
            'no_new_customer_or_campaign_mutation']];
}
