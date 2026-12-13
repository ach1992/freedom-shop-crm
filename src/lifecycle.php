<?php
declare(strict_types=1);

// Typed result contract. SQL columns must match this contract even when
// a source is empty; an unavailable result is never synthesized as zero.
const GROWTH_METRICS=[
    'users','history_spend_toman','spend90_toman','paid_history','paid_no_valid',
    'expiring7_no_auto','current_volume90','current_time90','current_wallet_positive',
    'abandoned_new_signup','blocked_paid_no_valid','trial_delivered',
    'trial_marker','signup30','signup30_paid','abandoned30','paid_volume90','paid_time90',
    'buys30','renews30','buy_sales30','renew_sales30','addon_sales30','buy_sales_prev30',
    'renew_sales_prev30','addon_sales_prev30','wallet_positive','expiring7_auto',
    'unresolved_accounts','unknown_event_date_accounts',
    'unknown_registration_accounts','unknown_native_sale_events','unknown_native_sale_accounts'
];

function growthUInt(mixed $v): int {
    if (is_int($v) && $v>=0) return $v;
    if (!is_string($v) || !preg_match('/^(0|[1-9][0-9]*)$/D',$v) || (string)(int)$v!==$v)
        throw new RuntimeException('invalid_integer_fact');
    return (int)$v;
}

function growthAdd(int $a,int $b): int {
    $sum=$a+$b;
    if (!is_int($sum)) throw new RuntimeException('aggregate_integer_overflow');
    return $sum;
}

function growthLifecycle(array $rows,array $inventory): array {
    $total=growthUInt($inventory['users']);
    if ($total!==growthUInt($inventory['distinct_users']))
        throw new RuntimeException('source_duplicate_customer_identity');
    $cohorts=[];$ages=array_fill_keys(['0-2','3-30','31-90','91-180','181-365','366+','unknown'],0);
    $totals=array_fill_keys(GROWTH_METRICS,0);$seen=[];$never=0;
    foreach ($rows as $row) {
        $cohort=$row['cohort'];$age=$row['age'];
        unset($row['cohort'],$row['age']);
        if (!is_string($cohort) || $cohort==='' || isset($seen[$cohort][$age]))
            throw new RuntimeException('invalid_lifecycle_partition');
        $seen[$cohort][$age]=true;
        if (array_diff(GROWTH_METRICS,array_keys($row)) || array_diff(array_keys($row),GROWTH_METRICS))
            throw new RuntimeException('lifecycle_metric_contract_mismatch');
        $metrics=array_map('growthUInt',$row);
        if ($metrics['users']===0 || $metrics['paid_history']>$metrics['users'] ||
            $metrics['paid_no_valid']>$metrics['paid_history'])
            throw new RuntimeException('invalid_lifecycle_counts');
        foreach ($metrics as $name=>$value) {
            $cohorts[$cohort][$name]=growthAdd($cohorts[$cohort][$name]??0,$value);
            $totals[$name]=growthAdd($totals[$name]??0,$value);
        }
        if (str_starts_with($cohort,'never_paid_')) {
            if (!array_key_exists($age,$ages)) throw new RuntimeException('invalid_registration_age');
            $ages[$age]=growthAdd($ages[$age],$metrics['users']);
            $never=growthAdd($never,$metrics['users']);
        } elseif ($age!=='-') throw new RuntimeException('invalid_registration_age');
    }
    if (($totals['users']??0)!==$total || array_sum($ages)!==$never)
        throw new RuntimeException('lifecycle_inventory_mismatch');
    return ['inventory'=>['users'=>$total,'distinct_users'=>$total],'cohorts'=>(object)$cohorts,
        'totals'=>(object)$totals,'never_paid_registration_age'=>(object)$ages,
        'never_paid_users'=>$never];
}
