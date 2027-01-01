<?php
declare(strict_types=1);

require_once __DIR__.'/economics.php';

// Stable roadmap signal keys; these are overlapping discovery counts,
// never inferred contact eligibility or independently allocated groups.
const GROWTH_OPPORTUNITIES=[
    'A1_repeat_lapsed_38_91','A2_long_loyal_92_180','A2_long_loyal_181_365',
    'A2_other_repeat_92_180','A2_other_repeat_181_365','A3_clustered_repeat_92_365',
    'A3_single_181_365','A3_prior_subscription_over_365','A4_recent_no_valid','A4_paid_unknown_recency',
    'B1_never_paid_0_2','B1_never_paid_3_30','B2_abandoned_first_buy30','B2_legacy_failed_buy30',
    'B3_never_paid_31_90','B3_never_paid_91_180','B4_never_paid_181_365','B4_never_paid_over_365',
    'B_never_paid_registration_unknown','B5_verified_trial','B5_trial_marker_without_verified_delivery',
    'C1_current_expiring7_no_auto','C1_current_expiring7_auto','C2_current_repeat_subscription',
    'D1_current_paid_volume90','D1_current_paid_time90','D2_current_wallet_positive',
    'E_signup30','E_signup30_known_positive_history','review_staff_or_agent','review_not_marketing_reachable',
    'review_payment_or_service','review_unknown_native_sale','review_unknown_duration'
];
function growthOpportunityInitial(array $policy): array {
    return array_fill_keys(GROWTH_OPPORTUNITIES,['accounts'=>0,
        'known_reserved'=>$policy['summary']['reservations_provided']?0:null,
        'known_test'=>$policy['summary']['test_accounts_provided']?0:null]);
}
function growthOpportunityAdd(array &$signals,array $r,int $id,string $recency,string $behavior,array $policy): void {
    $c=$r['cohort'];$keys=[];
    if ($c==='repeat_lapsed_38_91') $keys[]='A1_repeat_lapsed_38_91';
    if ($r['winback_base']&&in_array($recency,['92-180','181-365'],true)) {
        if (in_array($behavior,['long_loyal','other_repeat'],true)) $keys[]='A2_'.$behavior.'_'.str_replace('-','_',$recency);
        if ($behavior==='clustered_repeat') $keys[]='A3_clustered_repeat_92_365';
        if ($behavior==='single'&&$recency==='181-365') $keys[]='A3_single_181_365';
    }
    if ($r['winback_base']&&in_array($recency,['366-730','731+'],true)) $keys[]='A3_prior_subscription_over_365';
    if ($c==='paid_recent_no_valid') $keys[]='A4_recent_no_valid';
    if ($c==='paid_unknown_recency') $keys[]='A4_paid_unknown_recency';
    if (str_starts_with($c,'never_paid_')) {
        $keys[]=match($r['registration_age']) {
            '0-2'=>'B1_never_paid_0_2','3-30'=>'B1_never_paid_3_30','31-90'=>'B3_never_paid_31_90',
            '91-180'=>'B3_never_paid_91_180','181-365'=>'B4_never_paid_181_365','366+'=>'B4_never_paid_over_365',
            'unknown'=>'B_never_paid_registration_unknown',default=>throw new RuntimeException('opportunity_invalid_registration_age')
        };
        if ($c==='never_paid_abandoned30') $keys[]='B2_abandoned_first_buy30';
        if ($c==='never_paid_legacy_failed30') $keys[]='B2_legacy_failed_buy30';
        if ($r['trial_delivered']) $keys[]='B5_verified_trial';
        elseif ($r['trial_marker']) $keys[]='B5_trial_marker_without_verified_delivery';
    }
    if (in_array($c,['current_paid_history','current_no_paid_history'],true)) {
        if ($r['expiring7']>$r['expiring7_auto']) $keys[]='C1_current_expiring7_no_auto';
        if ($r['expiring7_auto']>0) $keys[]='C1_current_expiring7_auto';
        if ($r['paid_orders']>0&&in_array($behavior,['long_loyal','clustered_repeat','other_repeat'],true)) $keys[]='C2_current_repeat_subscription';
        if ($c==='current_paid_history'&&$r['paid_orders']>0&&$r['volumes90']>0) $keys[]='D1_current_paid_volume90';
        if ($c==='current_paid_history'&&$r['paid_orders']>0&&$r['times90']>0) $keys[]='D1_current_paid_time90';
        if ($r['wallet_positive']) $keys[]='D2_current_wallet_positive';
    }
    if ($r['signup30']) {
        $keys[]='E_signup30';
        if ($r['positive_events']>0) $keys[]='E_signup30_known_positive_history';
    }
    if (in_array($c,['staff_or_agent','not_marketing_reachable','review_payment_or_service'],true))
        $keys[]=$c==='review_payment_or_service'?$c:'review_'.$c;
    if ($r['unknown_native_sales']) $keys[]='review_unknown_native_sale';
    if ($r['unknown_duration']) $keys[]='review_unknown_duration';
    foreach ($keys as $k) {
        if (!isset($signals[$k])) throw new RuntimeException('opportunity_unknown_signal');
        $s=&$signals[$k];$s['accounts']++;
        if ($s['known_reserved']!==null&&isset($policy['reserved'][$id])) $s['known_reserved']++;
        if ($s['known_test']!==null&&isset($policy['tests'][$id])) $s['known_test']++;
        unset($s);
    }
}
function growthOpportunitiesRun(array $config,?string $selected): array {
    // Same repeatable CRM snapshot, not separately loaded revisions.
    $db=growthConnect($config['analytics']);
    try {
        $db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $db->begin_transaction(MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
        $policy=growthValidatePlanningPolicy($config,growthPlanningReadDocument($db));
        $models=growthEconomicRead($db,$config);
        $db->commit();
    } finally {$db->close();}
    $unused=null;
    return growthPlanningRun($config,$selected,$unused,$policy,$models);
}
