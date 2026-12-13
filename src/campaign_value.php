<?php
declare(strict_types=1);

require_once __DIR__.'/runtime.php';
require_once __DIR__.'/lifecycle.php';
require_once __DIR__.'/native_source.php';

const GROWTH_VALUE_ROUTES=['buy','renew','auto','volume','time'];
const GROWTH_VALUE_COUNTS=['assigned','current_accounts','missing_current_accounts','coverage_review_accounts',
    'invalid_date_events','unknown_sale_events','observed_service_owners',
    'observed_subscription_owners','observed_repeat_subscription_owners','positive_service_operations','retained_positive_service_net_toman'];
const GROWTH_VALUE_RATES=['retained_net_per_assigned_toman','observed_subscription_rate','observed_repeat_subscription_rate'];
const GROWTH_VALUE_DIFFERENCES=['retained_net_per_assigned_toman','observed_subscription_rate_pp','observed_repeat_subscription_rate_pp'];

function growthCampaignValueInitial(int $assigned): array {
    $r=array_fill_keys(GROWTH_VALUE_COUNTS,0);
    $r['assigned']=$assigned;
    $r['routes']=array_fill_keys(GROWTH_VALUE_ROUTES,['operations'=>0,'distinct_owners'=>0,'retained_positive_net_toman'=>0]);
    return $r;
}
function growthCampaignValueAdd(array &$out,array $row,int $start,int $end): void {
    $fields=['current_rows','invalid_date_events','unknown_sale_events','first_sub','last_sub'];
    foreach (GROWTH_VALUE_ROUTES as $route) array_push($fields,$route.'_ops',$route.'_net');
    unset($row['uid']);
    if (array_diff($fields,array_keys($row))||array_diff(array_keys($row),$fields))
        throw new RuntimeException('campaign_value_row_contract_mismatch');
    $r=array_map('growthUInt',$row);
    if ($r['current_rows']>1) throw new RuntimeException('source_duplicate_customer_identity');
    ++$out[$r['current_rows']?'current_accounts':'missing_current_accounts'];
    $review=!$r['current_rows'];
    foreach (['invalid_date_events','unknown_sale_events'] as $key) {
        $out[$key]=growthAdd($out[$key],$r[$key]);$review=$review||$r[$key]>0;
    }
    if ($review) ++$out['coverage_review_accounts'];
    $ops=0;$net=0;$subs=0;
    foreach (GROWTH_VALUE_ROUTES as $route) {
        $n=$r[$route.'_ops'];$amount=$r[$route.'_net'];
        if (($n===0)!==($amount===0)||($end<=$start&&$n>0))
            throw new RuntimeException('campaign_value_invalid_fact');
        $a=&$out['routes'][$route];
        $a['operations']=growthAdd($a['operations'],$n);
        $a['retained_positive_net_toman']=growthAdd($a['retained_positive_net_toman'],$amount);
        if ($n) ++$a['distinct_owners'];
        unset($a);
        $ops=growthAdd($ops,$n);$net=growthAdd($net,$amount);
        if (in_array($route,['buy','renew','auto'],true)) $subs=growthAdd($subs,$n);
    }
    if (($subs===0)!==($r['first_sub']===0)||($subs===0)!==($r['last_sub']===0)||
        ($subs>0&&($r['first_sub']<$start||$r['last_sub']>=$end||$r['last_sub']<$r['first_sub']))||
        ($subs===1&&$r['first_sub']!==$r['last_sub']))
        throw new RuntimeException('campaign_value_invalid_fact');
    if ($ops) ++$out['observed_service_owners'];
    if ($subs) ++$out['observed_subscription_owners'];
    if ($subs>1&&$r['last_sub']>$r['first_sub']) ++$out['observed_repeat_subscription_owners'];
    $out['positive_service_operations']=growthAdd($out['positive_service_operations'],$ops);
    $out['retained_positive_service_net_toman']=growthAdd($out['retained_positive_service_net_toman'],$net);
}
function growthCampaignValueFinish(array $r,bool $observed): array {
    $n=$r['assigned'];
    if ($r['current_accounts']+$r['missing_current_accounts']!==$n||$r['coverage_review_accounts']>$n||
        $r['observed_repeat_subscription_owners']>$r['observed_subscription_owners']||
        $r['observed_subscription_owners']>$r['observed_service_owners']||$r['observed_service_owners']>$n)
        throw new RuntimeException('campaign_value_inventory_mismatch');
    $known=$observed&&$n>0&&$r['coverage_review_accounts']===0;
    return $r+['retained_net_per_assigned_toman'=>$known?$r['retained_positive_service_net_toman']/$n:null,
        'observed_subscription_rate'=>$known?$r['observed_subscription_owners']/$n:null,
        'observed_repeat_subscription_rate'=>$known?$r['observed_repeat_subscription_owners']/$n:null];
}

// Called inside the existing native outcome adapter's read-only transaction.
// The registry/immutable arms and original 14d report are not recomputed.
function growthCampaignLongHorizon(mysqli $db,string $root,array $arms,int $start,int $observationEnd,int $days,int $cutoff): array {
    $db->query("SET SESSION optimizer_switch='derived_merge=off,split_materialized=off'");
    $end=min($observationEnd,$cutoff);$observed=$end>$start;
    $elapsed=$end===$start+$days*86400;
    $bundle=growthBundle('generate_lifecycle_review_sql.php',$root,$cutoff,'campaign_value');
    $queries=$bundle['queries'];
    if (array_keys($queries)!==['campaign_value']||substr_count($queries['campaign_value'],'/*ASSIGNED_ROWS*/')!==1)
        throw new RuntimeException('campaign_value_query_contract_mismatch');
    $native=growthNativeIdentity([$bundle],$root);$schema=growthSchemaIdentity($db,$queries);
    $out=[];
    foreach ($arms as $name=>$ids) {
        $r=growthCampaignValueInitial(count($ids));
        foreach (array_chunk($ids,500) as $batch) {
            $rows=implode(' UNION ALL ',array_fill(0,count($batch),'SELECT CAST(? AS UNSIGNED) uid'));
            $sql=str_replace('/*ASSIGNED_ROWS*/',$rows,$queries['campaign_value']);
            $stmt=growthStatement($db,$sql,str_repeat('i',count($batch)+2),[...$batch,$start,$end]);
            $remaining=array_fill_keys($batch,true);
            try {
                $result=$stmt->get_result();
                while ($row=$result->fetch_assoc()) {
                    $uid=growthUInt($row['uid']??null);
                    if (!isset($remaining[$uid])) throw new RuntimeException('campaign_value_assignment_mismatch');
                    unset($remaining[$uid]);
                    growthCampaignValueAdd($r,$row,$start,$end);
                }
                $result->free();
            } finally {$stmt->close();}
            if ($remaining) throw new RuntimeException('campaign_value_assignment_mismatch');
        }
        $out[$name]=growthCampaignValueFinish($r,$observed);
    }
    if ($native!==growthNativeIdentity([$bundle],$root)||$schema!==growthSchemaIdentity($db,$queries))
        throw new RuntimeException('campaign_value_source_changed');
    $t=$out['treatment'];$c=$out['control'];
    $delta=static fn(string $k,int $factor=1)=>$elapsed&&$t[$k]!==null&&$c[$k]!==null?$factor*($t[$k]-$c[$k]):null;
    return ['window_start'=>$start,'window_end_exclusive'=>$end,'source_cutoff'=>$cutoff,'observed'=>$observed,
        'window_elapsed'=>$elapsed,'native_sha256'=>$native['sha256'],'schema_sha256'=>$schema['sha256'],
        'query_sha256'=>hash('sha256',growthJson($queries)),'arms'=>$out,
        'difference'=>['retained_net_per_assigned_toman'=>$delta('retained_net_per_assigned_toman'),
            'observed_subscription_rate_pp'=>$delta('observed_subscription_rate',100),
            'observed_repeat_subscription_rate_pp'=>$delta('observed_repeat_subscription_rate',100)],
        'limitations'=>['retained_history_not_complete_lifetime','current_account_presence_not_identity_history',
            'missing_accounts_and_uncertain_finance_suppress_comparable_rates','current_refunds_not_historical_asof',
            'strictly_ordered_subscription_repeat_not_actual_service_usage','later_campaign_exposure_not_measured',
            'all_recognized_service_routes_not_cash_or_profit','open_window_difference_not_reported','no_causal_or_launch_claim']];
}
