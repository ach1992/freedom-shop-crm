<?php
declare(strict_types=1);

/**
 * Use only the admitted dispatch's retained destination. The current offer,
 * a campaign's default benefit and anonymous historical buttons cannot pin
 * an interaction to a round. Native owns each independent report snapshot.
 */
function growthTrialDispatchEvidence(mysqli $db,array $job): array {
    if (($job['button_definition']??null)===null||($job['type']??null)==='forwardall') return [];
    require_once 'src/Broadcast/Buttons.php';
    $offers=[];
    foreach (achbotBroadcastButtonRows($job) as $buttons) foreach ($buttons as $button) {
        if ($button['kind']!=='trial') continue;
        $id=$button['offer_id']??null;$round=$button['offer_round']??null;
        $key=$id.':'.$round;
        if (isset($offers[$key])) continue;
        $item=['kind'=>$id===null?'public':($round===null?'unpinned':'pinned'),
            'offer_id'=>$id,'round'=>$round,'status'=>'unscoped','dispatch'=>null];
        if ($round!==null) {
            try {
                require_once 'src/Purchase/TrialOfferReports.php';
                $report=achbotTrialOfferReport($db,$id,$round);
                if ($report['offer_id']!==$id||$report['round']!==$round) throw new RuntimeException('trial_identity_mismatch');
                $row=$report['dispatches'][(int)$job['id']]??null;
                $item['status']=$row===null?'no_evidence':'reported';
                if ($row!==null) {
                    $item['dispatch']=['eligible_entries'=>$row['clicks'],'unique_entrants'=>$row['customers'],
                        'claims'=>$row['claims'],'provisioned'=>$row['provisioned'],
                        'paid_customers'=>$row['paid_customers'],'paid_amount'=>$row['paid_amount']];
                }
                unset($report);
            } catch (Throwable $e) {
                // An unavailable secondary observation must not discard ITT.
                $item['status']='unavailable';
            }
        }
        $offers[$key]=$item;
    }
    return array_values($offers);
}

/** The process boundary accepts only identity and non-negative counters. */
function growthTrialMeasurementProject(array $items): array {
    $out=[];
    foreach ($items as $item) {
        $id=$item['offer_id']??null;$round=$item['round']??null;
        $kind=$id===null?'public':($round===null?'unpinned':'pinned');
        $status=$item['status']??null;
        if (($item['kind']??null)!==$kind||($id!==null&&(!is_int($id)||$id<1))||
            ($round!==null&&($id===null||!is_int($round)||$round<1))||
            !in_array($status,$kind==='pinned'?['reported','no_evidence','unavailable']:['unscoped'],true))
            throw new RuntimeException('measurement_invalid_trial_identity');
        $dispatch=null;
        if ($status==='reported') {
            foreach (['eligible_entries','unique_entrants','claims','provisioned','paid_customers','paid_amount'] as $field) {
                $value=$item['dispatch'][$field]??null;
                if (!is_int($value)||$value<0) throw new RuntimeException('measurement_invalid_trial_metric');
                $dispatch[$field]=$value;
            }
        }
        $out[]=['offer_id'=>$id]+compact('kind','round','status','dispatch');
    }
    return $out;
}

/**
 * Compare registered assignments separately. Only event counts from distinct
 * Native dispatch/offer/round identities are additive. One paid operation or
 * one customer can appear in several observational cohorts.
 */
function growthTrialComparison(array $records): ?array {
    $rows=[];$seen=[];$conflicts=[];
    foreach ($records as $record) {
        $out=$record['outcome']??null;$native=$out['native']??null;
        if (empty($native['trial_offers'])) continue;
        $row=array_intersect_key($out,array_flip(['instance','source_id','campaign_id','assignment_sha256',
            'observed_at','start','window_days','admission_days','admission_window_elapsed','primary_endpoint',
            'scope_server_ids','incremental_rate_pp','incremental_completed_net_per_assigned']));
        foreach (['treatment','control'] as $arm)
            $row[$arm]=array_intersect_key($out['arms'][$arm],array_flip(['assigned','unknown','rate','completed_net_per_assigned']));
        $rows[]=$row+['broadcast_id'=>$native['broadcast_id'],'trial_offers'=>$native['trial_offers']];
        foreach ($native['trial_offers'] as $item) {
            $key=implode(':',[$out['source_id'],$native['broadcast_id'],$item['offer_id'],$item['round']]);
            if (isset($seen[$key])&&$seen[$key]!==$item) $conflicts[$key]=true;
            $seen[$key]=$item;
        }
    }
    if (!$rows) return null;
    $totals=['eligible_entries'=>0,'claims'=>0,'provisioned'=>0];$count=0;
    foreach (array_diff_key($seen,$conflicts) as $item) {
        if ($item['status']!=='reported') continue;
        foreach ($totals as $field=>$v) {
            $value=$item['dispatch'][$field];
            if ($value>PHP_INT_MAX-$v) throw new OverflowException('trial_comparison_overflow');
            $totals[$field]+=$value;
        }
        ++$count;
    }
    return ['rows'=>$rows,'distinct_destinations'=>count($seen),'reported_destinations'=>$count,
        'conflicting_snapshots'=>count($conflicts),'complete'=>$count===count($seen),'observed_events'=>$count?$totals:null,
        'limitations'=>['registered_dispatches_only','independent_native_snapshots','eligible_entries_not_all_clicks',
            'dispatch_paid_after_provision_all_time_not_assignment_window','no_cross_cohort_revenue_or_customer_sum',
            'separate_fixed_arm_outcomes_not_causal_proof']];
}
