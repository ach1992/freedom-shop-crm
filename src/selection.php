<?php
declare(strict_types=1);

require_once __DIR__.'/allocation.php';

// The exact set is derived from existing query/registry owners. Return only
// the source-bound recipe and digest to the model, not thousands of IDs.
function growthSelectionRead(array $ctx,array $selection): array {
    $kind=$selection['kind']??null;$instance=$ctx['instance'];$i=$ctx['registration'];$ids=[];$unknown=0;$evidence=null;
    $fields=match($kind) {
        'customer_ids'=>['customer_ids'],
        'customers'=>['query'],
        'decision_intelligence'=>['query','split'],
        'reservation'=>['campaign_id','arm'],
        default=>throw new RuntimeException('selection_invalid_kind')
    };
    if (array_diff(array_keys($selection),['kind',...$fields]))
        throw new RuntimeException('selection_invalid_field');
    $split=null;
    if (array_key_exists('split',$selection)) {
        $v=$selection['split'];
        if (!is_array($v)||array_diff(array_keys($v),['seed','arm','treatment_basis_points'])||
            !is_string($v['seed']??null)||$v['seed']===''||!in_array($v['arm']??null,['treatment','control'],true)||
            !is_int($v['treatment_basis_points']??null)||$v['treatment_basis_points']<0||$v['treatment_basis_points']>10000)
            throw new RuntimeException('selection_invalid_split');
        $split=['seed'=>$v['seed'],'treatment_basis_points'=>$v['treatment_basis_points'],'arm'=>$v['arm']];
    }
    if ($kind==='customer_ids') {
        $ids=array_keys(growthPlanningIds($selection['customer_ids']??null));
        $recipe=['kind'=>$kind,'customer_ids'=>$ids];
    } elseif ($kind==='reservation') {
        $campaign=$selection['campaign_id']??null;$arm=$selection['arm']??null;
        if (!is_string($campaign)||$campaign===''||!in_array($arm,['treatment','control'],true))
            throw new RuntimeException('selection_invalid_reservation');
        $db=growthConnect($ctx['analytics']);
        try {
            $db->begin_transaction(MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
            $r=growthReservationRecord($db,$campaign);
            if ($r===null||$r['instance']!==$instance) throw new RuntimeException('selection_reservation_not_found');
            $evidence=['reservation_source_verified'=>growthRegistryReservationSource($db,$ctx,$campaign)];
            $ids=$r['arms'][$arm];$db->commit();
        } finally {$db->close();}
        $recipe=['kind'=>$kind,'campaign_id'=>$campaign,'arm'=>$arm];
    } else {
        $query=$selection['query']??[];
        if (!is_array($query)||($query&&array_is_list($query)))
            throw new RuntimeException('selection_invalid_query');
        if (array_key_exists('limit',$query)||array_key_exists('offset',$query))
            throw new RuntimeException('selection_query_page_not_applicable');
        // JSON object shape must survive the trusted associative child transport.
        if (isset($query['filters'])&&is_array($query['filters'])) $query['filters']=(object)$query['filters'];
        if (isset($query['terms'])&&is_array($query['terms'])) {
            foreach (['ordinary','offer'] as $arm) if (isset($query['terms'][$arm])&&is_array($query['terms'][$arm])) {
                if (isset($query['terms'][$arm]['economics'])&&is_array($query['terms'][$arm]['economics']))
                    $query['terms'][$arm]['economics']=(object)$query['terms'][$arm]['economics'];
                $query['terms'][$arm]=(object)$query['terms'][$arm];
            }
            $query['terms']=(object)$query['terms'];
        }
        if (isset($query['costs'])&&is_array($query['costs'])) foreach ($query['costs'] as &$cost) {
            if (is_array($cost)) {if (isset($cost['entries'])&&is_array($cost['entries'])) $cost['entries']=(object)$cost['entries'];$cost=(object)$cost;}
        }
        unset($cost);
        $recipe=['kind'=>$kind,'query'=>(object)$query];
        $collected=['ids'=>[],'unknown'=>0];
        if ($kind==='customers') {
            $stage='selection_source';
            $options=growthCustomerInput('customers',growthJson((object)$query));
            $read=growthCustomerSource($i,$stage,'customers',$options,$collected)['result'];
        } else {
            // Summary avoids ranking/sorting or emitting a page merely to
            // select every account matching the existing advisory filters.
            $query['view']='summary';
            $collectedByInstance=[];
            $r=growthDecisionRun($ctx,$instance,growthJson((object)$query),$collectedByInstance);
            if (!$r['ok']||!isset($collectedByInstance[$instance]))
                throw new RuntimeException('selection_source_unavailable');
            $read=((array)$r['instances'])[$instance];
            $collected=$collectedByInstance[$instance];
        }
        $ids=$collected['ids'];$unknown=$collected['unknown'];
        $evidence=['source_cutoff'=>$read['source_cutoff'],'native_sha256'=>$read['source']['native']['sha256'],
            'schema_sha256'=>$read['source']['schema']['sha256']];
    }
    $ids=array_keys(growthPlanningIds($ids));sort($ids,SORT_NUMERIC);
    if ($kind==='customer_ids') $recipe['customer_ids']=$ids;
    $digest=hash('sha256',growthJson([$instance,$ctx['source_id'],$ids,$unknown]));
    if ($split!==null) {
        // One stratum over the exact reviewed population. Selection is
        // advisory and does not imply planning clearance or a reservation.
        $pool=$digest;
        $assignment=growthAllocationSplit(array_fill_keys($ids,'decision'),$ctx['source_id'],$split['seed'],$split['treatment_basis_points']);
        $recipe['split']=$split;
        $ids=$assignment['arms'][$split['arm']];
        $evidence['split']=['arm'=>$split['arm'],'pool_sha256'=>$pool,
            'assigned'=>array_map('count',$assignment['arms']),'comparison_available'=>$assignment['comparison_available'],
            'assignment_sha256'=>hash('sha256',growthJson($assignment['arms'])),'conflict_screened'=>false];
        // Invalidate both handles even if only the other arm changed.
        $digest=hash('sha256',growthJson([$pool,$split,$ids]));
    }
    return ['ids'=>$ids,'handle'=>['instance'=>$instance,'source_id'=>$ctx['source_id'],'selection'=>$recipe,
        'membership_sha256'=>$digest],
        'summary'=>['customer_count'=>count($ids),'unknown_identity_count'=>$unknown,'evidence'=>$evidence,
            'membership_sha256'=>$digest,'launch_authorized'=>false]];
}
function growthSelectionResolve(array $ctx,array $handle): array {
    if (array_diff(array_keys($handle),['instance','source_id','selection','membership_sha256'])||
        ($handle['instance']??null)!==$ctx['instance']||($handle['source_id']??null)!==$ctx['source_id']||
        !is_array($handle['selection']??null)||!is_string($handle['membership_sha256']??null))
        throw new RuntimeException('selection_source_changed');
    $r=growthSelectionRead($ctx,$handle['selection']);
    if (!hash_equals($r['handle']['membership_sha256'],$handle['membership_sha256']))
        throw new RuntimeException('selection_membership_changed');
    return $r;
}
