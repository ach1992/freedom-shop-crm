<?php
declare(strict_types=1);

// A persisted aggregate projection of the existing P10/P11 snapshot.
// Do not persist the ranked customer page, raw IDs or a second ledger.
function growthReviewDirection(int|string|null $current,int|string|null $previous): ?string {
    if ($current===null||$previous===null) return null;
    return match(growthDecisionCompareExact($current,$previous)<=>0) {-1=>'decrease',0=>'unchanged',1=>'increase'};
}

function growthReviewWindow(array $window): array {
    $total=$window['total'];$units=$total['units']['purchased_volume_bytes'];
    return ['start'=>$window['start'],'end_exclusive'=>$window['end_exclusive'],
        'financial_coverage_complete'=>$window['retained_financial_date_coverage_complete'],
        'uncertainty'=>$window['uncertainty'],
        'positive_events'=>$total['positive_events'],
        'retained_positive_service_net_toman'=>$total['retained_positive_service_net_toman'],
        'purchased_volume_bytes'=>$units,
        'exact_comparable_finite_bytes'=>$units['unlimited_events']===0?$units['exact_finite_total']:null];
}

function growthReviewDays(array $instance): int {
    $days=array_key_exists('review_days',$instance)?$instance['review_days']:90;
    // Use the existing observation-window validator, not a new policy cap.
    $q=growthPurchaseInput((object)['days'=>[$days]],null);
    return $q['days'][0];
}

function growthReviewExtract(array $config,string $key,array $instance,string &$stage): array {
    $stage='review_config';
    $query=(object)['days'=>growthReviewDays($instance),'view'=>'summary'];
    $stage='review_source';
    $read=growthDecisionRun($config,$key,$query);
    $i=((array)$read['instances'])[$key];
    if (!$read['ok']) throw new GrowthReviewFailure($i['error']??['code'=>'decision_report_unavailable']);
    $stage='review_projection';
    $period=$i['periods'][0];
    $current=growthReviewWindow($period['current']);
    $previous=growthReviewWindow($period['previous']);
    $complete=$current['financial_coverage_complete']&&$previous['financial_coverage_complete'];
    $trend=[];
    foreach (['positive_events','retained_positive_service_net_toman'] as $name)
        $trend[$name]=$complete?growthReviewDirection($current[$name],$previous[$name]):null;
    $trend['purchased_volume_bytes']=growthReviewDirection($current['exact_comparable_finite_bytes'],$previous['exact_comparable_finite_bytes']);
    $d=$i['decision'];
    return ['format_version'=>GROWTH_FORMAT,'source_cutoff'=>$i['source_cutoff'],'source'=>$i['source'],
        'review'=>['days'=>$period['days'],'inventory'=>$i['inventory'],'coverage'=>$i['coverage'],
            'population'=>$d['population'],'signal_counts'=>$d['signal_counts'],
            'retention_counts'=>$d['retention_counts'],'auxiliary_evidence'=>$d['auxiliary_evidence'],
            'planning_policy'=>$read['planning_policy'],'planning_policy_error'=>$read['planning_policy_error'],
            'periods'=>['current'=>$current,'previous'=>$previous],'trend'=>$trend,
            'launch_authorized'=>false,'limitations'=>array_merge($read['limitations'],$d['limitations'],
                ['retained_aggregate_trends_not_causal_or_profit','unknown_or_unlimited_volume_not_comparable'])]];
}
