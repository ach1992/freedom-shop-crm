<?php
declare(strict_types=1);

// Exact preview, not a launch list. Use the existing shared conflict screen;
// no separate business rules, database writes, or public ID response.
function growthAllocationSpec(mixed $spec,array $policy): array {
    if (!$spec instanceof stdClass || ($spec->format_version??null)!==1 ||
        !is_array($spec->splits??null) || !array_is_list($spec->splits) || !$spec->splits)
        throw new RuntimeException('allocation_invalid_spec');
    $known=[];
    foreach ($policy['proposals'] as $proposals)
        foreach ($proposals as $proposal) $known[$proposal['id']]=true;
    $splits=[];
    foreach ($spec->splits as $split) {
        if (!$split instanceof stdClass || !is_string($split->proposal_id??null) ||
            !isset($known[$split->proposal_id]) || isset($splits[$split->proposal_id]) ||
            !is_string($split->seed??null) || $split->seed==='' ||
            !is_int($split->treatment_basis_points??null) ||
            $split->treatment_basis_points<0 || $split->treatment_basis_points>10000)
            throw new RuntimeException('allocation_invalid_split');
        $splits[$split->proposal_id]=['seed'=>$split->seed,'treatment_basis_points'=>$split->treatment_basis_points];
    }
    ksort($splits,SORT_STRING);
    return $splits;
}

function growthAllocationSplit(array $ids,string $proposal,string $seed,int $bps): array {
    $strata=[];
    foreach ($ids as $id=>$stratum) {
        if (!is_int($id)||$id<=0||!is_string($stratum)||$stratum==='')
            throw new RuntimeException('allocation_invalid_candidate');
        $strata[$stratum][]=$id;
    }
    ksort($strata,SORT_STRING);
    // Round the whole proposed population once, then apportion the
    // treatment count across strata by largest remainder. Use integer
    // arithmetic without multiplying the total population by the ratio.
    $target=growthTreatmentCount(count($ids),$bps);
    $parts=[];$left=$target;
    foreach ($strata as $key=>$members) {
        [$n,$rem]=growthTreatmentQuota(count($members),$bps);
        $parts[$key]=['treatment'=>$n,'remainder'=>$rem,
            'tie'=>hash_hmac('sha256',growthJson([$proposal,'quota',$key]),$seed)];$left-=$n;
    }
    $rank=array_keys($parts);
    usort($rank,static fn($a,$b)=>($parts[$b]['remainder']<=>$parts[$a]['remainder'])?:
        (strcmp($parts[$a]['tie'],$parts[$b]['tie'])?:strcmp($a,$b)));
    for ($i=0;$i<$left;$i++) $parts[$rank[$i]]['treatment']++;
    $t=[];$c=[];$summary=[];
    foreach ($strata as $key=>$members) {
        $scores=[];
        foreach ($members as $id)
            $scores[$id]=hash_hmac('sha256',growthJson([$proposal,$key,$id]),$seed);
        usort($members,static fn($a,$b)=>strcmp($scores[$a],$scores[$b])?:($a<=>$b));
        $n=$parts[$key]['treatment'];
        foreach ($members as $i=>$id) {if ($i<$n) $t[]=$id;else $c[]=$id;}
        $summary[]=['stratum'=>$key,'candidates'=>count($members),'treatment'=>$n,'control'=>count($members)-$n];
    }
    sort($t,SORT_NUMERIC);sort($c,SORT_NUMERIC);
    if (count($t)!==$target || count($t)+count($c)!==count($ids))
        throw new RuntimeException('allocation_count_mismatch');
    return ['arms'=>['treatment'=>$t,'control'=>$c],'strata'=>$summary,
        'comparison_available'=>count($t)>0&&count($c)>0];
}

function growthPrepareAllocation(array $config,mixed $spec): array {
    $policy=growthPlanningPolicy($config);
    $splits=growthAllocationSpec($spec,$policy);
    $cleared=[];
    $planning=growthPlanningRun($config,null,$cleared,$policy);
    if (!$planning['ok']) throw new RuntimeException('allocation_source_evidence_incomplete');
    $manifest=['format_version'=>1,'kind'=>'allocation_preview','launch_authorized'=>false,
        'planning_policy_sha256'=>$planning['planning_policy']['sha256'],'sources'=>[],
        'proposals'=>[]];
    $seen=[];$summaries=[];
    foreach ($planning['instances'] as $key=>$source) {
        $manifest['sources'][$key]=['source_cutoff'=>$source['source_cutoff'],
            'source_id'=>growthSourceId($config['instances'][$key]),
            'native_sha256'=>$source['source']['native']['sha256'],
            'schema_sha256'=>$source['source']['schema']['sha256'],'query_sha256'=>$source['source']['query_sha256']];
        foreach ($source['proposals'] as $report) {
            $id=$report['proposal']['id'];
            if (!isset($splits[$id])) continue;
            if (!$report['conflict_coverage_complete']||!isset($cleared[$id])||
                count($cleared[$id])!==$report['core_with_complete_configured_checks'])
                throw new RuntimeException('allocation_protection_evidence_incomplete');
            foreach ($cleared[$id] as $uid=>$_) {
                if (isset($seen[$uid])||isset($policy['reserved'][$uid])||isset($policy['tests'][$uid]))
                    throw new RuntimeException('allocation_identity_conflict');
                $seen[$uid]=true;
            }
            $split=$splits[$id];
            $result=growthAllocationSplit($cleared[$id],(string)$id,$split['seed'],$split['treatment_basis_points']);
            $entry=['proposal_id'=>$id,'instance'=>(string)$key,'proposal'=>$report['proposal'],
                'split'=>$split,'strata'=>$result['strata'],'arms'=>$result['arms'],
                'comparison_available'=>$result['comparison_available']];
            $entry['allocation_sha256']=hash('sha256',growthJson($entry));
            $manifest['proposals'][]=$entry;
            $summaries[]=['proposal_id'=>$id,'instance'=>(string)$key,'candidates'=>count($cleared[$id]),
                'treatment'=>count($result['arms']['treatment']),'control'=>count($result['arms']['control']),
                'comparison_available'=>$result['comparison_available'],'allocation_sha256'=>$entry['allocation_sha256']];
        }
    }
    if (count($summaries)!==count($splits)) throw new RuntimeException('allocation_missing_proposal');
    return ['manifest'=>$manifest,'summary'=>['format_version'=>1,'ok'=>true,'command'=>'allocation_preview',
        'launch_authorized'=>false,'planning_policy_sha256'=>$manifest['planning_policy_sha256'],
        'manifest_sha256'=>hash('sha256',growthJson($manifest)."\n"),'proposals'=>$summaries,
        'limitations'=>$planning['limitations']]];
}

function growthWritePrivateManifest(string $path,array $manifest): void {
    growthWritePrivateJson($path,$manifest,'allocation');
}
