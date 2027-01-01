<?php
declare(strict_types=1);

require_once __DIR__.'/customers.php';
require_once __DIR__.'/purchased_volume.php';

// These are review suggestions, not customer eligibility rules. Ordering is
// an operator-adjustable presentation preference, not a prediction or gate.
const GROWTH_DECISION_SIGNALS=['evidence_review','payment_service_review','renewal_review',
    'support_review','referral_reward_review','purchased_allowance_evidence_review','abandoned_first_buy_review','winback_review','purchased_allowance_expansion_review',
    'volume_addon_review','time_addon_review','retained_value_decline_review','first_buy_review',
    'loyalty_review','retention_at_risk','retention_overdue','retention_long_overdue','regular_repeat_review',
    'first_renewal_review','repeat_abandoned_review','no_specific_action'];
const GROWTH_DECISION_CONTEXT=['acquisition','economics','campaigns','plan_options'];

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
    if (in_array('plan_options',$context,true)&&($p['customer_id']===null||$view!=='ranked'))
        throw new RuntimeException('decision_plan_requires_ranked_customer');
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
// Use a bounded, order-independent sample. Several checkouts on one UTC
// date are a single buying occasion. Keep the most recent timestamp.
function growthDecisionOccasion(array &$sample,int $ts,?int $duration=null): void {
    if ($ts>($sample['last']??0)) {
        $sample['last']=$ts;
        $sample['duration']=$duration;
    } elseif ($ts===$sample['last']&&$duration>($sample['duration']??0)) $sample['duration']=$duration;
    $days=&$sample['days'];
    $day=intdiv($ts,86400);
    $days[$day]=max($ts,$days[$day]??0);
    if (count($days)>7) unset($days[min(array_keys($days))]);
}

function growthDecisionMedian(array $values): int {
    sort($values,SORT_NUMERIC);
    $mid=intdiv(count($values),2);
    return count($values)%2?$values[$mid]:intdiv($values[$mid-1]+$values[$mid],2);
}

function growthDecisionCadence(array $sample,int $cutoff,bool $review): array {
    $times=array_values($sample['days']??[]);
    sort($times,SORT_NUMERIC);
    $gaps=[];
    for ($i=1;$i<count($times);++$i) $gaps[]=$times[$i]-$times[$i-1];
    $typical=$deviation=$expected=$late=$threshold=null;
    $status=match(true) {
        $review=>'history_uncertain',
        !$times=>'no_subscription_history',
        count($gaps)<2=>'insufficient_history',
        default=>'regular'
    };
    if ($status==='regular') {
        $typical=growthDecisionMedian($gaps);
        $deviation=growthDecisionMedian(array_map(static fn($gap)=>abs($gap-$typical),$gaps));
        if ($typical<86400||2*$deviation>$typical) $status='irregular';
        else {
            // A switch to a longer prepaid term is not a missed purchase.
            // The original single-unit term is only a lower bound for
            // timing guidance, never evidence that service is active.
            $expected=growthAdd(end($times),max($typical,$sample['duration']??0));
            $late=max(0,$cutoff-$expected);
            // Allow for normal variation and whole-day reporting noise.
            $threshold=max(86400,(int)ceil($typical*0.30),2*$deviation);
        }
    }
    $delayed=$late!==null&&$late>=$threshold;
    return ['cadence'=>$status,'sample_occasions'=>count($times),'median_gap_seconds'=>$typical,
        'last_recorded_term_seconds'=>$sample['duration']??null,
        'median_absolute_deviation_seconds'=>$deviation,'expected_purchase_at'=>$expected,
        'delay_days'=>$late===null?null:intdiv($late,86400),'tolerance_seconds'=>$threshold,
        'timing_band'=>$expected===null?'timing_unknown':($delayed?($late>=$typical?'timing_long_overdue':'timing_overdue'):'timing_within_tolerance')];
}

// Current account evidence only. No inference about usage, delivery,
// entitlement or causality. This must never gate checkout or send a message.
function growthDecisionRetention(array $p,array $s,array $history,int $cutoff,bool $review,
    bool $comparable,array $current,array $previous,?bool $reserved,?bool $test): array {
    $timing=growthDecisionCadence($s['occasions']??[],$cutoff,$review||$p['registered_at']===null);
    $status=$timing['cadence'];
    $delayed=in_array($timing['timing_band'],['timing_overdue','timing_long_overdue'],true);
    $last=$history['last_subscription'];
    $active=$p['valid_paid_orders']>0;
    $expiring=$active&&$p['paid_expiring7_orders']===$p['valid_paid_orders'];
    $auto=$p['paid_expiring7_auto_orders']>0;
    $trialOnly=!$active&&$p['valid_trial_orders']>0&&$p['valid_unknown_orders']===0;
    $prior=$previous['retained_positive_service_net_toman'];
    $delta=$comparable?$current['retained_positive_service_net_toman']-$prior:null;
    // A prepaid cycle can span an entire reporting window. A historical
    // comparison or a skipped window is not a current drop in ticket size.
    $live=$current['end_exclusive']===$cutoff+1;
    $declining=$live&&$delta!==null&&$delta<0&&$current['subscription_events']>0&&$previous['subscription_events']>0&&
        $current['mean_retained_net_per_subscription_event_toman']<$previous['mean_retained_net_per_subscription_event_toman'];
    $risk=match(true) {
        $status==='history_uncertain'||$p['unresolved_markers']>0||$p['valid_unknown_orders']>0=>'review_evidence',
        $trialOnly=>'active_trial',
        !$timing['sample_occasions']=>'unassessed',
        $active&&!$expiring=>'covered',
        $auto=>'check_auto_renewal',
        $expiring&&($declining||$delayed)=>'at_risk',
        $expiring=>'renewal_due',
        $timing['timing_band']==='timing_long_overdue'=>'long_overdue',
        $delayed=>'overdue',
        $timing['expected_purchase_at']===null=>'unassessed',
        default=>'within_tolerance'
    };
    $reasons=[$status];
    if ($active) $reasons[]=$expiring?'all_paid_orders_expire_within_week':'active_paid_coverage';
    if (!$p['valid_local_orders']) $reasons[]='no_valid_local_order';
    if ($p['valid_trial_orders']) $reasons[]='active_trial';
    if ($p['valid_unknown_orders']) $reasons[]='unknown_order_coverage';
    if ($p['valid_paid_proxy_orders']) $reasons[]='legacy_amount_proxy';
    if ($timing['expected_purchase_at']!==null&&$timing['last_recorded_term_seconds']>$timing['median_gap_seconds'])
        $reasons[]='longer_recorded_term';
    if ($auto) $reasons[]='automatic_renewal_enabled';
    if ($delayed) $reasons[]='personal_interval_exceeded';
    if ($declining) $reasons[]='net_and_mean_subscription_value_declined';
    if ($p['unresolved_markers']>0) $reasons[]='unresolved_operation';
    $blocked=$p['blocked']||$p['banned']||!$p['marketing_enabled']||$p['staff']||$p['agent']||$reserved===true||$test===true;
    $action=match(true) {
        $risk==='review_evidence'=>'resolve_evidence_first',
        $blocked=>'no_outreach',
        $risk==='check_auto_renewal'=>'verify_automatic_renewal',
        in_array($risk,['renewal_due','at_risk'],true)=>'review_renewal_reminder',
        $risk==='long_overdue'=>'review_winback_offer',
        $risk==='overdue'=>'review_return_reminder',
        default=>'monitor'
    };
    $matched=[];
    if ($live&&$last&&$last['server_id']&&$last['plan_id']) {
        foreach ($s['latest_addons']??[] as $route=>$addon)
            if ($addon['at']>$last['request_at']&&$addon['pair']===[$last['server_id'],$last['plan_id']])
                $matched[$route]=true;
    }
    $plan=match(true) {
        !$last||$trialOnly||$risk==='review_evidence'||!$current['financial_coverage_complete']=>null,
        isset($matched['volume'],$matched['time'])=>'compare_duration_and_allowance',
        isset($matched['volume'])=>'compare_more_volume',
        isset($matched['time'])=>'compare_longer_term',
        $declining=>'compare_lower_cost',
        default=>'compare_last_plan'
    };
    return $timing+['risk'=>$risk,'reasons'=>$reasons,'action'=>$action,'contact_authorized'=>false,
        'net_change_toman'=>$delta,'net_change_percent'=>$delta!==null&&$prior>0?round(100*$delta/$prior,2):null,
        'legacy_proxy'=>($history['by_owner']['legacy_uid_only']['subscription_events']??0)>0,
        'loyalty'=>match(true) {
            $risk==='review_evidence'=>'unknown',!$timing['sample_occasions']=>'no_observed_subscription',
            $timing['sample_occasions']===1=>'one_occasion',$status==='regular'=>'regular_repeat',default=>'repeat'
        },
        'plan_review'=>$plan,'last_plan_id'=>$last['plan_id']??null,'last_server_id'=>$last['server_id']??null];
}

function growthDecisionHealth(array $p,array $s,array $windows,array $options,?int $uid,array $policy,int $cutoff,array $aux=[]): array {
    $review=growthDecisionHistoryReview($p,$s);
    $history=growthDecisionHistory($s);
    $current=growthDecisionWindow($s['current']??[],$windows['current'],$p['identity_known']);
    $previous=growthDecisionWindow($s['previous']??[],$windows['previous'],$p['identity_known']);
    $mature=$p['registered_at']!==null&&$p['registered_at']<=$previous['start'];
    $sameComparable=$current['financial_coverage_complete']&&$previous['financial_coverage_complete']&&$mature;
    $signals=[];
    if ($review||$p['valid_unknown_orders']>0||$p['registered_at']===null||array_sum(array_filter($aux['referrals']??[],static fn($k)=>str_contains($k,'_native_owner_unresolved_')||str_contains($k,'_native_owner_mismatch_'),ARRAY_FILTER_USE_KEY))>0) $signals[]='evidence_review';
    if ($p['unresolved_markers']>0) $signals[]='payment_service_review';
    if (($aux['support']['waiting_staff']??0)>0||($aux['support']['waiting_customer']??0)>0) $signals[]='support_review';
    if (array_sum(array_filter($aux['referrals']??[],static fn($k)=>str_ends_with($k,'_NEEDS_REVIEW'),ARRAY_FILTER_USE_KEY))>0) $signals[]='referral_reward_review';
    if ($p['paid_expiring7_orders']>0) $signals[]='renewal_review';
    if (!$history['positive_events']&&!$p['valid_local_orders']&&!$review&&($p['abandoned30']||$p['cohort']==='never_paid_legacy_failed30'))
        $signals[]='abandoned_first_buy_review';
    if ($history['positive_events']>0&&$p['valid_local_orders']===0) $signals[]='winback_review';
    $cv=$current['exact_comparable_finite_bytes'];$pv=$previous['exact_comparable_finite_bytes'];
    if (!$current['purchased_volume_bytes']['retained_unit_evidence_complete']||!$previous['purchased_volume_bytes']['retained_unit_evidence_complete'])
        $signals[]='purchased_allowance_evidence_review';
    // A numeric comparison is over purchased allowance only, never usage.
    if ($p['valid_paid_orders']>0&&$sameComparable&&$cv!==null&&$pv!==null&&growthDecisionCompareExact($cv,$pv)>0)
        $signals[]='purchased_allowance_expansion_review';
    if ($p['valid_paid_orders']>0&&$current['volume_addon_events']>0) $signals[]='volume_addon_review';
    if ($p['valid_paid_orders']>0&&$current['time_addon_events']>0) $signals[]='time_addon_review';
    if ($p['valid_paid_orders']>0&&$sameComparable&&$current['retained_positive_service_net_toman']<$previous['retained_positive_service_net_toman'])
        $signals[]='retained_value_decline_review';
    if (!$history['positive_events']&&!$p['valid_local_orders']&&!$review) $signals[]='first_buy_review';
    if ($history['subscription_events']>1) $signals[]='loyalty_review';
    $reserved=$uid!==null&&($policy['summary']['reservations_provided']??false)?isset($policy['reserved'][$uid]):null;
    $test=$uid!==null&&($policy['summary']['test_accounts_provided']??false)?isset($policy['tests'][$uid]):null;
    $retention=growthDecisionRetention($p,$s,$history,$cutoff,$review,$sameComparable,$current,$previous,$reserved,$test);
    if (in_array($retention['risk'],['at_risk','overdue','long_overdue'],true))
        $signals[]='retention_'.$retention['risk'];
    if ($retention['loyalty']==='regular_repeat') $signals[]='regular_repeat_review';
    if ($retention['risk']!=='review_evidence') {
        if ($history['subscription_events']===1&&in_array($retention['risk'],['at_risk','renewal_due'],true))
            $signals[]='first_renewal_review';
        // The 30-day abandonment flag carries no event timestamp. Do not
        // assume it happened after a purchase inside the same window.
        if ($p['abandoned30']&&$history['subscription_events']>0&&$history['last_paid_at']<$cutoff-30*86400)
            $signals[]='repeat_abandoned_review';
    }
    if (!$signals) $signals[]='no_specific_action';
    // Keep multiple reasons, rank the first observed reason in the chosen
    // ordering. No score is interpreted as churn probability or uplift.
    $ordered=array_values(array_intersect($options['priority'],$signals));
    return ['customer_id'=>$p['customer_id'],'rank'=>array_search($ordered[0],$options['priority'],true)+1,
        'retention'=>$retention,'signals'=>$ordered,'primary_signal'=>$ordered[0],'customer'=>$p,'periods'=>['current'=>$current,'previous'=>$previous],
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
// Compare like-for-like stored offers only. The Native quote remains
// authoritative for current eligibility, capacity and customer pricing.
function growthDecisionPlanChoice(array $rows,array $retention): ?array {
    $base=null;$choices=[];
    foreach ($rows as $r) {
        if ($r['server_id']!==$retention['last_server_id']||$r['raw_active_flag']!==1||
            $r['server_active_flag']!==1||$r['category_active_flag']!==1||
            !($r['stored_catalogue_price_toman']>0&&$r['stored_volume_bytes']>0&&$r['stored_duration_seconds']>0)) continue;
        $item=array_intersect_key($r,array_flip(['plan_id','server_id','category_id','stored_catalogue_price_toman',
            'stored_volume_bytes','stored_duration_seconds']));
        if ($r['plan_id']===$retention['last_plan_id']) $base=$item;
        $choices[]=$item;
    }
    if ($base===null) return null;
    $best=null;$key=null;
    foreach ($choices as $item) {
        if ($item['category_id']!==$base['category_id']) continue;
        $volume=$item['stored_volume_bytes']<=>$base['stored_volume_bytes'];
        $term=$item['stored_duration_seconds']<=>$base['stored_duration_seconds'];
        $price=$item['stored_catalogue_price_toman'];
        $match=match($retention['plan_review']) {
            'compare_more_volume'=>$volume>0&&$term>=0,
            'compare_longer_term'=>$term>0&&$volume>=0,
            'compare_duration_and_allowance'=>$volume>0&&$term>0,
            'compare_lower_cost'=>$price<$base['stored_catalogue_price_toman']&&$term>=0,
            'compare_last_plan'=>$item===$base,
            default=>false
        };
        $order=[$price,-$item['stored_volume_bytes'],-$item['stored_duration_seconds'],$item['plan_id']];
        if ($match&&($key===null||$order<$key)) {$best=$item;$key=$order;}
    }
    return ['reference'=>$base,'candidate'=>$best,'reason'=>$retention['plan_review']];
}

function growthDecisionPlanContext(array $config,string $instance,array $results): array {
    $h=$results[$instance]['decision']['page']['rows'][0]['retention']??null;
    $out=['ok'=>!isset($results[$instance]['error']),'instance'=>$instance,'comparison'=>null,
        'basis'=>'current_stored_catalogue_requires_native_quote','launch_authorized'=>false];
    if (!$h||!$h['plan_review']||!$h['last_server_id']||!$h['last_plan_id']) return $out;
    $catalogue=growthCatalogueRun($config,$instance,(object)['server_id'=>$h['last_server_id'],'active'=>true,'limit'=>PHP_INT_MAX]);
    $source=((array)$catalogue['instances'])[$instance]??null;
    if (!$source||isset($source['error'])||$source['source_id']!==$results[$instance]['source']['source_id'])
        throw new RuntimeException('decision_catalogue_unavailable');
    $out['source_cutoff']=$source['source_cutoff'];
    $out['comparison']=growthDecisionPlanChoice($source['page']['rows'],$h);
    return $out;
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
                'plan_options'=>growthDecisionPlanContext($config,$selected,$results),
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
