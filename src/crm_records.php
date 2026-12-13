<?php
declare(strict_types=1);

require_once __DIR__.'/allocation.php';
require_once __DIR__.'/campaign_journey.php';

// One-record operations share the existing CLI store validators and writers.
// The local record and its durable receipt commit in the same transaction.
const GROWTH_REGISTRY_KINDS=['proposal','reservation','economics','measurement','journey'];
function growthRegistryRows(mysqli $db,array $ctx,string $kind): array {
    $rows=match($kind) {
        'proposal'=>array_map(fn($p)=>(array)$p,growthProposalRead($db)),
        'economics'=>growthEconomicRead($db,$ctx),
        'reservation'=>growthMeasurementRead($db),
        'measurement'=>growthMeasurementDocument(growthMeasurementRead($db))['measurements'],
        'journey'=>array_values(growthJourneyRead($db)),
        default=>throw new RuntimeException('registry_invalid_kind')
    };
    return $rows;
}
function growthRegistryId(string $kind,array $row): string {
    return $row[in_array($kind,['proposal','economics'],true)?'id':'campaign_id'];
}
function growthRegistryFind(array $rows,string $kind,string $id): ?array {
    foreach ($rows as $row) if (growthRegistryId($kind,$row)===$id) return $row;
    return null;
}
function growthRegistryList(mysqli $db,array $ctx,array $q): array {
    return growthOpTx($db,function()use($db,$ctx,$q) {
        $items=[];$after=$q['after_record_id']??null;$limit=$q['limit']??20;
        foreach (growthRegistryRows($db,$ctx,$q['kind']) as $row) {
            $id=growthRegistryId($q['kind'],$row);
            if ($row['instance']!==$ctx['instance']||($after!==null&&strcmp($id,$after)<=0)||
                (isset($q['record_id'])&&$q['record_id']!==$id)) continue;
            $items[$id]=$row;
        }
        ksort($items,SORT_STRING);$more=count($items)>$limit;
        $items=array_slice(array_values($items),0,$limit);
        return ['ok'=>true,'items'=>$items,'next_after_record_id'=>$more?growthRegistryId($q['kind'],end($items)):null];
    });
}
function growthCrmDigest(array $q): string {
    return hash('sha256',growthJson(growthOpCanonical(array_diff_key($q,['action'=>true,'approval'=>true]))));
}
// A registered measurement or a prior approved CRM reservation supplies
// source identity. Legacy unbound reservations are explicitly unknown.
function growthRegistryReservationSource(mysqli $db,array $ctx,string $id): bool {
    $stmt=growthStatement($db,"SELECT DISTINCT source_id FROM growth_operation
        WHERE domain='crm' AND mode='reservation' AND record_key=? AND instance_key=? AND operation_action='upsert' AND result IS NOT NULL",
        'ss',[hash('sha256',$id),$ctx['instance']]);
    try {$sources=array_column($stmt->get_result()->fetch_all(MYSQLI_ASSOC),'source_id');} finally {$stmt->close();}
    $stmt=growthStatement($db,'SELECT m.source_id FROM growth_campaign_measurement m JOIN growth_campaign_reservation r USING(campaign_key) WHERE m.campaign_key=? AND r.instance_key=?','ss',[hash('sha256',$id),$ctx['instance']]);
    try {$bound=$stmt->get_result()->fetch_assoc();if ($bound!==null) $sources[]=$bound['source_id'];} finally {$stmt->close();}
    foreach ($sources as $source) if ($source!==$ctx['source_id']) throw new DomainException('selection_source_changed');
    return (bool)$sources;
}
function growthRegistryReservationSummary(array $r): array {
    return ['campaign_id'=>$r['campaign_id'],'instance'=>$r['instance'],'measurement_end'=>$r['measurement_end']??null,
        'assigned'=>['treatment'=>count($r['treatment']),'control'=>count($r['control'])],
        'assignment_sha256'=>hash('sha256',growthJson([$r['treatment'],$r['control']])),'protected'=>true];
}
function growthRegistryNormalize(mysqli $db,array $ctx,array $q,?array $old,?array $allocation): array {
    $kind=$q['kind'];$id=$q['record_id'];$instance=$ctx['instance'];$change=$q['change'];
    if ($old!==null&&$old['instance']!==$instance) throw new DomainException('registry_instance_conflict');
    if ($old!==null&&in_array($kind,['reservation','measurement','journey'],true)) growthRegistryReservationSource($db,$ctx,$id);
    if ($change==='release') {
        if ($old===null) throw new DomainException('registry_record_missing');
        return ['record'=>null,'summary'=>array_replace($old,['protected'=>false])];
    }
    if ($change==='remove') {
        if ($old===null) throw new DomainException('registry_record_missing');
        return ['record'=>null,'summary'=>null];
    }
    $r=$q['record'];$identity=in_array($kind,['proposal','economics'],true)?'id':'campaign_id';
    if ((isset($r[$identity])&&$r[$identity]!==$id)||(isset($r['instance'])&&$r['instance']!==$instance))
        throw new RuntimeException('registry_record_identity_conflict');
    $r[$identity]=$id;$r['instance']=$instance;
    if ($kind==='proposal') {
        if (array_diff(array_keys($r),['id','instance','behaviors','min_elapsed_days_exclusive','max_elapsed_days_inclusive']))
            throw new RuntimeException('registry_invalid_record');
        $doc=(object)['format_version'=>1,'proposals'=>[(object)$r]];
        $p=growthValidatePlanningPolicy($ctx,$doc)['proposals'][$instance][0];
        $r=['id'=>$id,'instance'=>$instance]+$p;
    } elseif ($kind==='economics') {
        foreach (['ordinary','offer'] as $arm) if (isset($r[$arm])&&is_array($r[$arm])) $r[$arm]=(object)$r[$arm];
        $r=growthEconomicValidate($ctx,(object)['format_version'=>1,'scenarios'=>[(object)$r]])[0];
    } elseif ($kind==='reservation') {
        if (array_diff(array_keys($r),['campaign_id','instance','measurement_end','treatment','control']))
            throw new RuntimeException('registry_invalid_record');
        if ($allocation!==null) $r+=$allocation['arms'];
        foreach (['treatment','control'] as $arm) {
            $v=$r[$arm]??null;
            if (is_array($v)&&!array_is_list($v)) $v=growthSelectionResolve($ctx,$v)['ids'];
            $r[$arm]=array_keys(growthPlanningIds($v));sort($r[$arm],SORT_NUMERIC);
        }
        growthValidatePlanningPolicy($ctx,(object)['format_version'=>1,'reservations'=>[(object)$r]]);
        $prior=growthReservationRecord($db,$id);
        if ($prior!==null&&($prior['instance']!==$instance||$prior['arms']!==['treatment'=>$r['treatment'],'control'=>$r['control']]))
            throw new RuntimeException('planning_immutable_reservation_mismatch');
        return ['record'=>$r,'summary'=>growthRegistryReservationSummary($r)];
    } else {
        $row=growthRegistryFind(growthMeasurementRead($db),'reservation',$id);
        if ($row===null||$row['instance']!==$instance) throw new RuntimeException('measurement_reservation_not_found');
        growthRegistryReservationSource($db,$ctx,$id);
        if ($kind==='measurement') {
            $r['db']??=$ctx['registration']['source']['database'];$r['source_id']??=$ctx['source_id'];
            $r=growthMeasurementNormalize($ctx,(object)$r);
            // Verify actual Native references with the existing reporting owner.
            $row['measurement']=$r;
            if ($r['binding']!=='unbound') growthMeasurementOutcome($ctx,$row,1,$ctx['registration']);
        } else {
            if (isset($r['occurrences'])&&is_array($r['occurrences']))
                $r['occurrences']=array_map(fn($o)=>is_array($o)?(object)$o:$o,$r['occurrences']);
            $r=growthJourneyBind($ctx,growthJourneyValidate((object)$r),$row);
            $report=growthMeasurementOutcome($ctx,$row,1,$ctx['registration'],true,['registered'=>true,'occurrences'=>$r['occurrences']]);
            if (!($report['journey']['ok']??false)) throw new RuntimeException('registry_journey_evidence_unavailable');
        }
    }
    return ['record'=>$r,'summary'=>$r];
}
function growthRegistryWriteLocked(mysqli $db,array $q,?array $r): void {
    $id=$q['record_id'];$key=hash('sha256',$id);$change=$q['change'];
    if ($q['kind']==='reservation') {
        if ($change==='release') growthPlanningExecute($db,'UPDATE growth_campaign_reservation SET is_protected=0 WHERE campaign_key=?','s',[$key]);
        else growthReservationWriteLocked($db,(object)$r);
        return;
    }
    [$table,$column]=match($q['kind']) {
        'proposal'=>['growth_planning_proposal','proposal_key'],
        'economics'=>['growth_economic_scenario','scenario_key'],
        'measurement'=>['growth_campaign_measurement','campaign_key'],
        'journey'=>['growth_campaign_journey','campaign_key']
    };
    if ($q['kind']==='economics') growthPlanningExecute($db,'DELETE FROM growth_economic_arm WHERE scenario_key=?','s',[$key]);
    growthPlanningExecute($db,"DELETE FROM $table WHERE $column=?",'s',[$key]);
    if ($change==='remove') return;
    match($q['kind']) {
        'proposal'=>growthProposalWriteLocked($db,(object)$r),
        'economics'=>growthEconomicWriteLocked($db,$r),
        'measurement'=>growthMeasurementWriteLocked($db,$r),
        'journey'=>growthJourneyWriteLocked($db,$r)
    };
}
function growthCrmAllocation(array $ctx,array $q): array {
    $spec=(object)['format_version'=>1,'splits'=>[(object)['proposal_id'=>$q['proposal_id'],'seed'=>$q['seed'],
        'treatment_basis_points'=>$q['treatment_basis_points']]]];
    $internal=$ctx;unset($internal['_authorized_instances']);
    $a=growthPrepareAllocation($internal,$spec);$entry=$a['manifest']['proposals'][0];
    if ($entry['instance']!==$ctx['instance']) throw new DomainException('registry_instance_conflict');
    $sources=array_map(fn($s)=>array_intersect_key($s,array_flip(['source_id','native_sha256','schema_sha256'])),$a['manifest']['sources']);
    return ['arms'=>$entry['arms'],'policy_sha256'=>$a['manifest']['planning_policy_sha256'],
        'allocation_sha256'=>$entry['allocation_sha256'],'sources'=>$sources,
        'summary'=>$a['summary']['proposals'][0]];
}
function growthCrmRecordResult(array $row): array {
    if ($row['domain']!=='crm'||$row['result']===null) throw new DomainException('operation_identity_conflict');
    return ['ok'=>true,'state'=>'crm_committed','operation_id'=>$row['operation_id'],
        'receipt'=>json_decode($row['result'],true,512,JSON_THROW_ON_ERROR),'retry_available'=>false];
}
function growthCrmRecordRun(mysqli $crm,mysqli $source,array $ctx,array $original,int $owner): array {
    if ($original['action']==='list') return growthRegistryList($crm,$ctx,$original);
    $id=$original['operation_id'];$digest=growthCrmDigest($original);$execute=$original['action']==='execute';
    return growthOpLease($crm,$id,function()use($crm,$source,$ctx,$original,$owner,$id,$digest,$execute) {
        $previous=growthOpRecord($crm,$id);
        if ($previous===null) growthPlanCheckNewOperation($crm,$ctx,$id);
        $prepared=$previous!==null&&growthIntentPending($previous);
        if ($previous!==null) {
            growthOpRecordOwner($previous,$ctx,$owner);
            growthIntentRequireContext($ctx,$previous,$execute);
            if ($previous['domain']!=='crm'||!hash_equals($previous['request_sha256'],$digest)||
                ($execute&&!hash_equals($previous['approval_sha256'],$original['approval']))) throw new DomainException('operation_identity_conflict');
            if (!$prepared) {
                if (!$execute) throw new DomainException('operation_identity_conflict');
                return growthCrmRecordResult($previous);
            }
        }
        $allocation=null;$q=$original;
        if ($original['operation']==='allocation') {
            $allocation=growthCrmAllocation($ctx,$original);
            $q['kind']='reservation';$q['change']='upsert';$q['record_id']=$original['campaign_id'];
            $q['record']=['measurement_end'=>$original['measurement_end']??null];
        }
        return growthOpTx($crm,function()use($crm,$source,$ctx,$q,$allocation,$original,$owner,$id,$digest,$execute,$prepared) {
            if ($execute) growthOne($crm,'SELECT id FROM growth_planning_state WHERE id=1 FOR UPDATE');
            $old=growthRegistryFind(growthRegistryRows($crm,$ctx,$q['kind']),$q['kind'],$q['record_id']);
            if ($allocation!==null) {
                if ($old!==null) throw new RuntimeException('allocation_reservation_exists');
                $policy=growthValidatePlanningPolicy($ctx,growthPlanningReadDocument($crm));
                if (!hash_equals($allocation['policy_sha256'],$policy['summary']['sha256'])) throw new DomainException('operation_preview_stale');
            }
            $normalized=growthRegistryNormalize($crm,$ctx,$q,$old,$allocation);
            $stable=$allocation===null?null:array_diff_key($allocation,['summary'=>true,'arms'=>true]);
            $approval=hash('sha256',growthJson(growthOpCanonical([$ctx['instance'],$ctx['source_id'],$ctx['actor'],$owner,$digest,$old,$normalized['record'],$stable])));
            $receipt=['kind'=>$q['kind'],'record_id'=>$q['record_id'],'change'=>$q['change'],'record'=>$normalized['summary'],
                'allocation'=>$allocation===null?null:$allocation['summary'],'source_id'=>$ctx['source_id'],'launch_authorized'=>false];
            if (!$execute) return ['ok'=>true,'preview'=>['approval'=>$approval,'before'=>$old,'after'=>$receipt]];
            if (!hash_equals($approval,$original['approval'])) throw new DomainException('operation_preview_stale');
            // Re-observe current Native authority after potentially long live
            // validation. CRM commits are independent of Native transactions.
            if (growthOpTx($source,fn()=>achbotPromotionDraftActor($source,$ctx['actor']['actor'],$ctx['actor']['primary'],false))!==$owner)
                throw new DomainException('operation_actor_changed');
            growthRegistryWriteLocked($crm,$q,$normalized['record']);
            $readback=growthRegistryFind(growthRegistryRows($crm,$ctx,$q['kind']),$q['kind'],$q['record_id']);
            if ($q['change']==='remove') {
                if ($readback!==null) throw new RuntimeException('registry_readback_mismatch');
            } elseif ($q['kind']==='reservation') {
                if ($readback===null||$readback['protected']!==($q['change']==='upsert'))
                    throw new RuntimeException('registry_readback_mismatch');
                if ($q['change']==='upsert') {
                    $arms=growthReservationRecord($crm,$q['record_id']);
                    if ($arms['arms']!==['treatment'=>$normalized['record']['treatment'],'control'=>$normalized['record']['control']]||
                        $readback['measurement_end']!==($normalized['record']['measurement_end']??null))
                        throw new RuntimeException('registry_readback_mismatch');
                }
            } elseif (growthOpCanonical($readback)!==growthOpCanonical($normalized['record']))
                throw new RuntimeException('registry_readback_mismatch');
            if ($prepared) {
                $s=growthStatement($crm,"UPDATE growth_operation SET preview_evidence=?,result=?,completed_at=UTC_TIMESTAMP(6),intent_state='admitted'
                    WHERE operation_id=? AND result IS NULL AND intent_state='ready'",'sss',[
                    growthJson(['before_sha256'=>hash('sha256',growthJson($old)),'allocation'=>$stable]),growthJson($receipt),$id]);
                try {if ($s->affected_rows!==1) throw new RuntimeException('operation_intent_unconfirmed');} finally {$s->close();}
            } else growthPlanningExecute($crm,'INSERT INTO growth_operation(operation_id,instance_key,source_id,actor_id,actor_row_id,
                domain,record_key,mode,operation_action,result_kind,request_sha256,approval_sha256,preview_evidence,result,completed_at)
                VALUES(?,?,?,?,?,\'crm\',?,?,?,?,?,?,?,?,UTC_TIMESTAMP(6))','sssiissssssss',
                [$id,$ctx['instance'],$ctx['source_id'],$ctx['actor']['actor'],$owner,hash('sha256',$q['record_id']),$q['kind'],$q['change'],$q['kind'],
                    $digest,$approval,growthJson(['before_sha256'=>hash('sha256',growthJson($old)),'allocation'=>$stable]),growthJson($receipt)]);
            return ['ok'=>true,'state'=>'crm_committed','operation_id'=>$id,'receipt'=>$receipt,'retry_available'=>false];
        },!$execute);
    });
}
