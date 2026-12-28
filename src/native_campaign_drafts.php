<?php
declare(strict_types=1);

// Native owns authoring, content, validation, stage planning and copies.
// This adapter binds an exact source/actor-owned draft to the common CRM
// approval/receipt lifecycle; no Native state is written during preparation.

function growthOpPrepare(mysqli $db,string $mode,?int $id,int $now,bool $stageOnly=false,bool $locked=false): array {
    growthNativeRequireReward($db,$mode);
    if ($mode==='trial') return growthTrialDraft($db,$id);
    if ($mode==='segment') {
        if ($id===null) return ['mode'=>$mode,'id'=>null,'revision'=>null,'title'=>'','definition'=>['kind'=>'everyone']];
        $row=achbotSegmentRead($db,$id,$now,$locked);
        if ($row===null) throw new DomainException('operation_target_missing');
        return ['mode'=>$mode,'id'=>$row['id'],'revision'=>$row['revision'],'title'=>$row['title'],'definition'=>achbotSegmentSourceDefinition($row)];
    }
    if ($mode==='broadcast') {
        if ($id===null) return achbotBroadcastWorkingDraft();
        $rule=achbotProviderRow($db,'SELECT * FROM broadcast_automations WHERE id=?'.($locked?' FOR UPDATE':''),'i',[$id]);
        if ($rule===null) throw new DomainException('operation_target_missing');
        $job=achbotProviderRow($db,'SELECT * FROM send_list WHERE id=?'.($locked?' FOR UPDATE':''),'i',[(int)$rule['template_job_id']]);
        return achbotBroadcastWorkingDraft($rule,$job);
    }
    $row=$id===null?null:achbotPromotionAdminRule($db,$id,$mode,$locked);
    if ($id!==null && $row===null) throw new DomainException('operation_target_missing');
    $support=$mode==='campaign'?growthOpStageReadSupport($db):null;
    if ($stageOnly && ($support!=='supported'||$row===null))
        throw new DomainException('campaign_stage_unavailable');
    if ($stageOnly && ($row['ended_at']!==null||$row['archived_at']!==null))
        throw new DomainException('promotion_editor_closed');
    $draft=achbotPromotionAdminDraft($row,$mode,$now,$stageOnly);
    if ($support==='supported') $draft['stages']=$id===null?[]:achbotCampaignStageDrafts($db,$id,$locked);
    if ($stageOnly) $draft['stage_only']=true;
    return $draft;
}

/** Read the actual Native authored source, never its recipient history.
 * Campaign fingerprint includes every current stage revision. The broadcast
 * fingerprint also binds the effective template (not only the rule row). */
function growthOpCopySource(mysqli $db,string $mode,int $id,int $now,bool $locked=false): array {
    if ($mode==='campaign') {
        if (growthOpStageReadSupport($db)!=='supported'||!function_exists('achbotCampaignCopyDraft')||
            !function_exists('achbotCampaignCopyFingerprint')) throw new DomainException('operation_copy_unavailable');
        $row=achbotPromotionAdminRule($db,$id,'campaign',$locked);
        if ($row===null) throw new DomainException('operation_target_missing');
        $stages=achbotCampaignStageDrafts($db,$id,$locked);
        $fingerprint=achbotCampaignCopyFingerprint($db,$row,$stages);
        return ['row'=>$row,'stages'=>$stages,'fingerprint'=>hash('sha256',growthJson([$mode,$id,$fingerprint])),
            'base'=>achbotCampaignCopyDraft($db,$row,$now,[])];
    }
    if (!function_exists('achbotBroadcastCopyDraft')||!function_exists('achbotBroadcastCopyFingerprint'))
        throw new DomainException('operation_copy_unavailable');
    $suffix=$locked?' FOR UPDATE':'';$rule=null;
    if ($mode==='broadcast') {
        $rule=achbotProviderRow($db,'SELECT * FROM broadcast_automations WHERE id=?'.$suffix,'i',[$id]);
        if ($rule===null) throw new DomainException('operation_target_missing');
        $job=achbotProviderRow($db,'SELECT * FROM send_list WHERE id=?'.$suffix,'i',[(int)$rule['template_job_id']]);
    } elseif ($mode==='dispatch')
        $job=achbotProviderRow($db,'SELECT * FROM send_list WHERE id=? AND state IN (1,2,3,4) AND NOT '.achbotBroadcastDiscardedDraftSql().$suffix,'i',[$id]);
    else throw new DomainException('operation_copy_unavailable');
    if ($job===null) throw new DomainException('operation_target_missing');
    return ['stages'=>[],'fingerprint'=>hash('sha256',growthJson([$mode,$id,$rule['revision']??null,achbotBroadcastCopyFingerprint($job)])),
        'base'=>achbotBroadcastCopyDraft($job,$rule)];
}
function growthOpPrepareCopy(mysqli $db,string $mode,int $id,int $now,?array $selected): array {
    $source=growthOpCopySource($db,$mode,$id,$now);$stages=$source['stages'];$draft=$source['base'];
    $keys=array_column($stages,'key');
    if ($selected!==null && array_diff($selected,$keys)) throw new DomainException('campaign_stage_stale');
    $map=[];
    if ($mode==='campaign') {
        $chosen=array_values(array_filter($stages,static fn($s)=>$selected===null||in_array($s['key'],$selected,true)));
        // Ask Native to create new stage keys and remap prerequisites once.
        $draft['stages']=achbotCampaignStageCopy($stages,$selected);
        foreach ($chosen as $i=>$s) $map[]=['source'=>$s['key'],'target'=>$draft['stages'][$i]['key']];
        $draft['copy_stage_selection']=['included'=>count($chosen),'omitted'=>count($stages)-count($chosen)];
    }
    return ['draft'=>$draft,'copy_source'=>['mode'=>$mode,'id'=>$id,'fingerprint'=>$source['fingerprint'],'stage_map'=>$map]];
}
function growthOpVerifiedCopy(mysqli $db,array $copy,int $now,bool $locked): array {
    $source=growthOpCopySource($db,$copy['mode'],$copy['id'],$now,$locked);
    if (!hash_equals($source['fingerprint'],$copy['fingerprint'])) throw new DomainException('operation_copy_source_changed');
    $stages=$source['stages'];$keys=array_column($stages,'key');$map=array_column($copy['stage_map'],'target','source');
    if (array_diff(array_keys($map),$keys)||array_intersect(array_values($map),$keys))
        throw new DomainException('operation_copy_source_changed');
    $draft=$source['base'];
    if ($copy['mode']==='campaign') {
        $draft['stages']=[];
        foreach ($stages as $stage) if (isset($map[$stage['key']])) {
            $stage['key']=$map[$stage['key']];$stage['revision']=null;
            $stage['conditions']=achbotCampaignStageRemap($stage['conditions'],$map);
            $draft['stages'][]=$stage;
        }
        $draft['copy_stage_selection']=['included'=>count($map),'omitted'=>count($stages)-count($map)];
    }
    return $draft;
}

/** Preserve verified captured content only from the actual live or actor
 * private saved/copy source. New ordinary text follows the same Native
 * content contract as the pre-existing broadcast editor. */
function growthOpContent(array $message,array $base,bool $draftOnly): void {
    $c=$message['content']??null;$original=$base['content'];
    if (!is_array($c)||array_diff(array_keys($c),array_keys($original))||array_diff(array_keys($original),array_keys($c)))
        throw new RuntimeException('operation_content_fields_invalid');
    if (growthOpCanonical($c)!==growthOpCanonical($original)) {
        $copy=$c['copy_origin']??null;
        if ($copy!==null && $copy!==($original['copy_origin']??null))
            throw new DomainException('operation_copy_source_unverified');
        $native=achbotBroadcastContentFields(['type'=>$c['type'],'text'=>$c['text'],'html'=>$c['text_html'],
            'file'=>$c['file_id'],'chat'=>$c['chat_id'],'message'=>$c['message_id'],
            'copy_origin'=>$c['type']==='forwardall'&&$copy!==null?json_decode($copy,true,32,JSON_THROW_ON_ERROR):null]);
        if (achbotBroadcastIsCopy($c)) throw new DomainException('operation_copy_source_unverified');
        if (growthOpCanonical($native)!==growthOpCanonical($c)) throw new DomainException('operation_content_invalid');
    }
    if (!achbotBroadcastDispatchContentAvailable($c)&&!($draftOnly&&$c['type']==='draft'&&
        growthOpCanonical($c)===growthOpCanonical(achbotBroadcastWorkingDraft()['content'])))
        throw new DomainException('broadcast_content_invalid');
}
function growthOpStageDrafts(array $stages,array $live,array $baseline,bool $draftOnly): array {
    if (!is_array($stages)||!array_is_list($stages)) throw new DomainException('campaign_stage_list');
    $live=array_column($live,null,'key');$baseline=array_column($baseline,null,'key');$seen=[];$out=[];
    foreach ($stages as $stage) {
        if (!is_array($stage)||array_diff(array_keys($stage),['key','revision','message','timing','conditions'])||count($stage)!==5)
            throw new DomainException('campaign_stage_definition');
        $key=achbotCampaignStageKey($stage['key']);
        if (isset($seen[$key])) throw new DomainException('campaign_stage_duplicate');
        $seen[$key]=true;$record=$live[$key]??null;
        if (($record['revision']??null)!==$stage['revision']) throw new DomainException('campaign_stage_stale');
        if (!is_array($stage['message'])||!is_array($stage['timing'])||($stage['conditions']!==null&&!is_array($stage['conditions'])))
            throw new DomainException('campaign_stage_definition');
        $original=$baseline[$key]['message']??$record['message']??achbotBroadcastWorkingDraft();
        $blank=achbotBroadcastWorkingDraft();
        if (array_diff(array_keys($blank),array_keys($stage['message']))||array_diff(array_keys($stage['message']),array_keys($blank))||
            achbotPromotionDraftIdentity($stage['message'])!==['broadcast',null,null]||$stage['message']['schedule']!==null)
            throw new DomainException('campaign_stage_message');
        growthOpContent($stage['message'],$original,$draftOnly);
        if (is_array($stage['conditions']) && function_exists('achbotCampaignTrialRetarget')) {
            $before=achbotCampaignTrialDestinations($baseline[$key]??[]);
            $after=achbotCampaignTrialDestinations($stage);
            if (!isset($baseline[$key]) && count($after)===1)
                achbotCampaignTrialRetarget($stage['conditions'],null,$after[0]);
            elseif (count($before)===1 && count($after)===1 && $before!==$after)
                achbotCampaignTrialRetarget($stage['conditions'],$before[0],$after[0]);
        }
        // Native terminal-stage equality is order-sensitive. Preserve the
        // actual stored definition verbatim when the exact values agree,
        // rather than letting CRM canonical JSON reorder Native structures.
        $out[]=$record!==null&&growthOpCanonical($record)===growthOpCanonical($stage)?$record:$stage;
    }
    return $out;
}

/** Validate draft identity and immutable retained terms. Return Native's
 * actual unchanged stage structure when necessary for terminal equality. */
function growthOpDraft(mysqli $db,array $draft,int $now,?array $saved=null,?array $copy=null,bool $locked=false,bool $draftOnly=false): array {
    growthNativeRequireReward($db,(string)($draft['mode']??''));
    [$mode,$id,$revision]=achbotPromotionDraftIdentity($draft);growthOpMode($mode);
    $stageOnly=($draft['stage_only']??false)===true;
    if (isset($draft['stage_only'])&&!$stageOnly) throw new DomainException('campaign_stage_definition');
    $live=growthOpPrepare($db,$mode,$id,$now,$stageOnly);
    if ($live['revision']!==$revision) throw new DomainException('operation_target_changed');
    $base=$copy??$saved??$live;
    if (achbotPromotionDraftIdentity($base)!==[$mode,$id,$revision])
        throw new DomainException('promotion_draft_stale');
    $isCopy=!empty($base['copy_new']);
    $required=array_diff(array_keys($live),['stages','schedule_start_on_activation']);
    $optional=in_array($mode,['campaign','coupon','gift','topup','reward'],true)?['relative_duration']:['schedule_start_on_activation'];
    if ($mode==='campaign'&&array_key_exists('stages',$live)) $optional[]='stages';
    if ($isCopy) $optional=array_merge($optional,['copy_new','copy_stage_selection','copy_schedule_unknown']);
    $allowed=array_unique(array_merge(array_keys($live),array_keys($base),$optional));
    if (array_diff($required,array_keys($draft))||array_diff(array_keys($draft),$allowed))
        throw new RuntimeException('operation_draft_fields_invalid');
    if (!empty($draft['copy_new'])!==$isCopy) throw new DomainException('operation_copy_source_unverified');
    if ($isCopy&&isset($base['copy_stage_selection'])) {
        $prior=$base['copy_stage_selection'];$keys=array_column($base['stages']??[],'key');
        $included=count(array_intersect($keys,array_column($draft['stages']??[],'key')));
        $draft['copy_stage_selection']=['included'=>$included,'omitted'=>$prior['omitted']+count($keys)-$included];
    }
    if ($mode==='trial') {
        if (!is_array($draft['terms']) || array_diff(array_keys($draft),array_keys($live)))
            throw new DomainException('trial_offer_terms');
        $draft['title']=$draft['terms']['name']??'';
    } elseif ($mode==='broadcast') {
        growthOpContent($draft,$base,$draftOnly);
    } elseif ($mode!=='segment') {
        if (!is_array($draft['config'])||!is_bool($draft['schedule_changed'])||!is_bool($draft['remaining_changed']))
            throw new RuntimeException('operation_promotion_fields_invalid');
        foreach (['audience_type','audience_user_id','target_type','target_id'] as $k)
            if ($draft[$k]!==($isCopy?$base[$k]:$live[$k])) throw new DomainException('operation_retained_terms_changed');
        if (in_array($mode,['gift','topup'],true) &&
            growthOpCanonical($draft['config']['audience']??null)!==growthOpCanonical($live['config']['audience']??null))
            throw new DomainException('operation_retained_terms_changed');
        if ($id!==null && in_array($mode,['coupon','gift'],true) && $draft['code']!==$live['code'])
            throw new DomainException('operation_code_identity_changed');
        if ($id!==null && in_array($mode,['coupon','gift','topup'],true) && !$draft['schedule_changed'] &&
            ($draft['start']!==$live['start']||$draft['end']!==$live['end']||isset($draft['relative_duration'])))
            throw new DomainException('operation_schedule_replacement_required');
        if (array_key_exists('stages',$draft)) {
            if ($mode!=='campaign'||!array_key_exists('stages',$live)) throw new DomainException('campaign_stage_unavailable');
            if (!is_array($draft['stages'])) throw new DomainException('campaign_stage_list');
            $draft['stages']=growthOpStageDrafts($draft['stages'],$live['stages'],$base['stages']??[],$draftOnly);
        }
    }
    return $draft;
}
function growthOpValidatedWorking(mysqli $db,array $ctx,array $spec,int $now,bool $locked=false): array {
    $w=$spec['working'];$saved=null;$copy=null;
    if ($w['saved_revision']!==null) {
        $row=achbotPromotionDraftRead($db,$ctx['actor']['actor'],$ctx['actor']['primary'],$w['working_key'],$locked);
        if (!$row||$row['state']!=='open'||!hash_equals($row['revision'],$w['saved_revision']))
            throw new DomainException('promotion_draft_stale');
        $saved=$row['draft'];
    }
    if ($spec['copy_source']!==null) {
        if ($saved!==null||$spec['action']!=='save') throw new DomainException('operation_copy_requires_draft');
        $copy=growthOpVerifiedCopy($db,$spec['copy_source'],$now,$locked);
    }
    $draftOnly=$spec['action']==='save'&&(!empty($copy['copy_new'])||!empty($saved['copy_new']));
    $w['draft']=growthOpDraft($db,$w['draft'],$now,$saved,$copy,$locked,$draftOnly);
    return [$w,$draftOnly];
}
/** Report symbolic prerequisite ordering only, not audience eligibility.
 * Use Native's reference extractor. An incomplete draft remains saveable;
 * the later Native business preview is still the activation authority. */
function growthOpCopyDraftReview(array $draft,int $now): array {
    $missing=[];$seen=[];$status='available';
    foreach ($draft['stages']??[] as $stage) {
        try {
            foreach (achbotCampaignStageReferences($stage['conditions']) as $reference)
                if (!isset($seen[$reference])) $missing[]=['stage_key'=>$stage['key'],'prerequisite_key'=>$reference];
        } catch (Throwable $e) {$status='unavailable';}
        $seen[$stage['key']]=true;
    }
    $campaign=$draft['mode']==='campaign';
    return ['copy_stage_selection'=>$draft['copy_stage_selection']??null,
        'unresolved_prerequisites'=>$missing,'prerequisite_review_status'=>$status,
        'quota_unknown'=>$campaign&&$draft['remaining']===null,
        'schedule_unknown'=>!empty($draft['copy_schedule_unknown']),
        'schedule_in_past'=>$campaign?
            (($draft['start']??0)>0&&$draft['start']<=$now||isset($draft['end'])&&$draft['end']<=$now):
            (($draft['schedule']['start_at']??0)>0&&$draft['schedule']['start_at']<=$now)];
}
function growthOpCopySaveToken(array $w,int $owner): string {
    return substr(hash('sha256',growthJson(growthOpCanonical(['draft-only',$owner,$w['working_key'],
        $w['working_revision'],$w['saved_revision'],$w['draft']]))),0,24);
}
function growthOpStagePreview(?array $plan): ?array {
    if ($plan===null) return null;
    $items=[];
    foreach ($plan['items'] as $item) {
        $stage=$item['stage'];$config=$item['config'];
        $items[]=['key'=>$stage['key'],'title'=>$stage['message']['title'],'purpose'=>$stage['message']['purpose'],
            'group'=>$stage['message']['group'],'timing'=>$stage['timing'],'estimated_start_at'=>$config['start_at'],
            'conditions'=>$stage['conditions'],'terminal'=>$item['terminal'],'observed_deliverable'=>$item['count'],
            'definition_status'=>$item['count']===null?'not_measured':'observed'];
    }
    return ['items'=>$items,'removals'=>array_values(array_map(static fn($r)=>['key'=>$r['stage']['key'],
        'title'=>$r['stage']['message']['title'],'rule_id'=>(int)$r['rule']['id']],$plan['removals']))];
}
