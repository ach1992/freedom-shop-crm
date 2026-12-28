<?php
declare(strict_types=1);

// Native lifecycle commands use Native owners, not SQL writes to Native
// tables. These older owners lack operation-bound durable receipts. An
// acknowledged commit is recorded; uncertainty is observed but never replayed
// or called a proven commit solely because the current state resembles it.
const GROWTH_TRANSITION_ACTIONS=[
    'segment'=>['archive','restore'],'campaign'=>['enable','pause','end','archive'],
    'gift'=>['enable','pause','end','archive'],'topup'=>['enable','pause','end','archive'],
    'reward'=>['enable','pause','end','archive'],
    'broadcast'=>['pause','resume','reapprove','end','archive'],'dispatch'=>['cancel'],'draft'=>['discard'],
    'trial'=>['pause','resume','regrant']
];
function growthTransitionFacts(mysqli $db,array $ctx,array $q,int $now,bool $locked=false): array {
    $id=$q['id']??null;$mode=$q['mode'];$action=$q['transition'];$suffix=$locked?' FOR UPDATE':'';
    $actor=$ctx['actor']['actor'];$primary=$ctx['actor']['primary'];$dependencies=null;$definition=null;$purpose=null;$nativeExpected=null;
    growthNativeRequireReward($db,$mode);
    $facts=null;$allowed=[];
    if ($mode==='trial') {
        if ($locked) achbotTrialOfferGuardLocked($db);
        $facts=growthTrialGet($db,$id,$locked);
        $nativeExpected=$facts['revision'];
        $allowed=[$facts['status']==='open'?'pause':'resume','regrant'];
        if ($action==='resume') {
            $group=achbotSegmentRead($db,$facts['group_id'],$now,$locked);
            if (!$group) throw new DomainException('trial_offer_group_unavailable');
            $definition=$group['definition'];
            $dependencies=['revision'=>$group['revision'],'groups'=>$group['dependencies']??[]];
        }
    } elseif ($mode==='segment') {
        $r=achbotSegmentAdminRecord($db,$id,$now,$locked);
        if ($r!==null) {
            $facts=['id'=>$id,'title'=>$r['title'],'revision'=>$r['revision'],'state'=>$r['archived']?'archived':'active'];
            $allowed=$r['archived']?['restore']:['archive'];$nativeExpected=$r['revision'];
            if ($action==='archive') $dependencies=achbotPromotionSegmentDependencies($db,$id,$now);
        }
    } elseif ($mode==='draft') {
        $r=achbotPromotionDraftRead($db,$actor,$primary,$q['saved_key'],$locked);
        if ($r!==null) {
            $facts=['saved_key'=>$q['saved_key'],'revision'=>$r['revision'],'state'=>$r['state'],'draft_mode'=>$r['mode']];
            $allowed=$r['state']==='open'?['discard']:[];$nativeExpected=$r['revision'];
        }
    } elseif ($mode==='dispatch') {
        $r=achbotProviderRow($db,'SELECT * FROM send_list WHERE id=?'.$suffix,'i',[$id]);
        if ($r!==null) {
            $facts=['id'=>$id,'title'=>$r['title'],'state'=>(int)$r['state']]+growthOpBroadcastEvidence($r);
            $facts['revision']=hash('sha256',growthJson($facts));$allowed=in_array((int)$r['state'],[1,2],true)?['cancel']:[];
        }
    } elseif ($mode==='broadcast') {
        // Linked automation owners lock the parent before its stage rule.
        $parent=null;$prior=null;
        if ($locked) {
            $prior=achbotProviderRow($db,'SELECT * FROM broadcast_automations WHERE id=?','i',[$id]);
            if (($prior['campaign_id']??null)!==null)
                $parent=achbotPromotionAdminRule($db,(int)$prior['campaign_id'],'campaign',true);
        }
        $r=achbotProviderRow($db,'SELECT * FROM broadcast_automations WHERE id=?'.$suffix,'i',[$id]);
        if ($r!==null) {
            if ($locked&&($r['campaign_id']??null)!==($prior['campaign_id']??null))
                throw new DomainException('automation_state_stale');
            $linked=($r['campaign_id']??null)!==null;
            if ($linked&&!$locked) $parent=achbotPromotionAdminRule($db,(int)$r['campaign_id'],'campaign');

            $job=achbotProviderRow($db,'SELECT * FROM send_list WHERE id=?'.$suffix,'i',[(int)$r['template_job_id']]);
            $facts=['id'=>$id,'state'=>$r['state'],'revision'=>hash('sha256',$r['revision']),
                'schedule'=>achbotAutomationRuleConfig($r),'template_id'=>(int)$r['template_job_id'],
                'template'=>$job===null?null:growthOpBroadcastEvidence($job)]+growthOpStageRuleBinding($r);
            if ($linked) $facts['parent_revision']=$parent===null?null:achbotPromotionRuleRevision($parent);
            $nativeExpected=$r['revision'];
            $allowed=match($r['state']) {'active'=>['pause','end'],'paused'=>['resume','end'],
                'review'=>['end'],'finished','ended'=>['archive'],default=>[]};
            if (in_array($r['state'],['paused','review'],true)&&function_exists('achbotAutomationReapproveLocked')&&
                function_exists('achbotAutomationReviewFacts')) $allowed[]='reapprove';
            if (in_array($action,['resume','reapprove'],true)&&in_array($action,$allowed,true)&&$job!==null) {
                $snapshot=achbotBroadcastDraftSnapshot($job);
                if ($action==='reapprove'||$linked) {
                    // The Native review owner knows linked stage dependency,
                    // parent, schedule and source identity. Do not flatten a
                    // symbolic prerequisite into an ordinary audience query.
                    $review=achbotAutomationReviewFacts($db,$actor,$primary,$id,$now,$locked);
                    if ($action==='reapprove') $nativeExpected=$review['token'];
                    elseif ($snapshot===null||$review['snapshot']!==$snapshot)
                        $allowed=array_values(array_diff($allowed,['resume']));
                    $dependencies=['native_review_token'=>$review['token'],
                        'stage_references'=>$review['snapshot']['stage_references']??null,
                        'observed_deliverable'=>$linked?null:($review['count']??null)];
                    if (!$linked) {$definition=$review['snapshot']['definition'];$purpose=$job['delivery_purpose'];}
                } else {
                    $current=$snapshot===null?null:achbotBroadcastSnapshot($db,achbotBroadcastSnapshotGroup($snapshot),$now,$locked);
                    if ($snapshot===null||$current!==$snapshot) $allowed=array_values(array_diff($allowed,['resume']));
                    else {$definition=$snapshot['definition'];$purpose=$job['delivery_purpose'];}
                }
            }
        }
    } else {
        $r=achbotPromotionAdminRule($db,$id,$mode,$locked);
        if ($r!==null) {
            $status=achbotPromotionAdminStatus($r,$now);
            $facts=['id'=>$id,'title'=>$r['title'],'state'=>$status,'revision'=>achbotPromotionRuleRevision($r)];
            $allowed=match($status) {'draft','paused'=>['enable','end'],'active','scheduled'=>['pause','end'],
                'ended'=>['archive'],default=>[]};
            $nativeExpected=substr($facts['revision'],0,24);
            if ($action==='enable'&&in_array('enable',$allowed,true)) {
                $preview=achbotPromotionAdminPreview($db,$r,$now);
                $nativeExpected=$preview['token']??null;
                if ($nativeExpected===null) $allowed=array_values(array_diff($allowed,['enable']));
                else {
                    $aud=achbotPromotionAudienceDefinition($db,$r,$preview['config'],$now);
                    $definition=$aud['definition']??null;
                    $dependencies=['groups'=>$preview['groups'],'targets'=>$preview['targets']];
                    $facts['terms']=$preview['terms'];
                }
            }
        }
    }
    return ['current'=>$facts,'allowed'=>$allowed,'native_expected'=>$nativeExpected,'dependencies'=>$dependencies,
        'definition'=>$definition,'purpose'=>$purpose];
}
function growthTransitionPreview(mysqli $db,array $ctx,array $q,int $owner,int $now,array $policy,bool $locked=false): array {
    if (achbotPromotionDraftActor($db,$ctx['actor']['actor'],$ctx['actor']['primary'],$locked)!==$owner)
        throw new DomainException('operation_actor_changed');
    $f=growthTransitionFacts($db,$ctx,$q,$now,$locked);
    if ($f['current']===null) throw new DomainException('operation_target_missing');
    if (!in_array($q['transition'],$f['allowed'],true)) throw new DomainException('transition_unavailable');
    $scope=$f['definition']===null?null:growthCampaignScopeEvidence($db,$f['definition'],$now,$policy,$f['purpose']);
    // Bind stable business identity and revision. Moving counts and Native
    // remaining quota are observations, not a second scheduling contract.
    $facts=array_diff_key($f['current'],['terms'=>true]);
    $approval=hash('sha256',growthJson(growthOpCanonical([$ctx['instance'],$ctx['source_id'],$ctx['actor'],$owner,
        growthCrmDigest($q),$facts,$f['native_expected'],$f['dependencies']===null?null:array_diff_key($f['dependencies'],['observed_deliverable'=>true]),$policy['summary']['sha256'],
        growthNativeIncludedFiles()])));
    if ($q['mode']==='trial' && $q['transition']==='resume' && !$locked)
        $f['current']['audience']=achbotTrialOfferAudiencePreview($db,$q['id'],$now,$f['native_expected']);
    return ['approval'=>$approval,'before'=>$f['current'],'transition'=>$q['transition'],'dependencies'=>$f['dependencies'],
        'scope'=>$scope,'launch_authorized'=>false,'native_expected'=>$f['native_expected'],
        'commit_evidence'=>'acknowledged_transaction_only','automatic_retry'=>false];
}
function growthTransitionApply(mysqli $db,array $ctx,array $q,array $p,int $now): void {
    $actor=$ctx['actor']['actor'];$primary=$ctx['actor']['primary'];$id=$q['id']??null;
    $expected=$p['native_expected'];$action=$q['transition'];
    switch ($q['mode']) {
        case 'trial':
            achbotTrialOfferTransitionLocked($db,$actor,$primary,$id,$expected,$action,$now);
            break;
        case 'segment':
            if ($action==='restore') achbotSegmentRestoreLocked($db,$actor,$primary,$id,$expected,$now);
            else {
                $r=achbotSegmentRead($db,$id,$now,true);
                if ($r===null||!hash_equals($r['revision'],$expected)) throw new DomainException('operation_preview_stale');
                achbotSegmentWriteLocked($db,$actor,$primary,$id,$expected,$r['title'],achbotSegmentSourceDefinition($r),$now,true);
            }
            break;
        case 'broadcast':
            if ($action==='reapprove') achbotAutomationReapproveLocked($db,$actor,$primary,$id,$expected,$now);
            else achbotAutomationStateLocked($db,$actor,$primary,$id,$expected,$action,$now);
            break;
        case 'dispatch': if (!achbotBroadcastCancelLocked($db,$actor,$primary,$id)) throw new DomainException('transition_unavailable');break;
        case 'draft': achbotPromotionDraftDiscardLocked($db,$actor,$primary,$q['saved_key'],$expected);break;
        default: achbotPromotionAdminStateLocked($db,$actor,$primary,$id,$action,$expected,$now);
    }
}
function growthTransitionReconcile(mysqli $crm,mysqli $db,array $ctx,array $row,int $now): array {
    $preview=json_decode($row['preview_evidence'],true,512,JSON_THROW_ON_ERROR);
    $receipt=$row['result']===null?null:json_decode($row['result'],true,512,JSON_THROW_ON_ERROR);
    $q=$preview['target'];
    $result=['ok'=>$receipt!==null,'operation_id'=>$row['operation_id'],
        'state'=>$receipt===null?'unconfirmed':'native_committed','receipt'=>$receipt,
        'retry_available'=>false,'pre_admission'=>$preview,'first_readback'=>$row['first_readback']===null?null:json_decode($row['first_readback'],true,512,JSON_THROW_ON_ERROR)];
    if ($receipt===null) $result['error']=['stage'=>'operation_reconcile','code'=>'native_transition_receipt_unconfirmed'];
    try {
        $read=growthOpTx($db,fn()=>growthTransitionFacts($db,$ctx,$q,$now));
        $result['readback']=['observed_at'=>$now,'present'=>$read['current']!==null,'current'=>$read['current'],'available_transitions'=>$read['allowed']];
        if ($receipt!==null&&$result['first_readback']===null) {
            growthPlanningExecute($crm,'UPDATE growth_operation SET first_readback=? WHERE operation_id=? AND first_readback IS NULL',
                'ss',[growthJson($result['readback']),$row['operation_id']]);
            $result['first_readback']=$result['readback'];
        }
    } catch (Throwable $e) {$result['ok']=false;$result['readback_error']=growthOpError($e,'operation_readback');}
    return $result;
}
function growthTransitionRun(mysqli $crm,mysqli $db,array $ctx,array $q,int $owner,int $now): array {
    $id=$q['operation_id'];$digest=growthCrmDigest($q);$execute=$q['action']==='execute';
    return growthOpLease($crm,$id,function()use($crm,$db,$ctx,$q,$owner,$now,$id,$digest,$execute) {
        $row=growthOpRecord($crm,$id);
        if ($row===null) {
            growthPlanCheckNewOperation($crm,$ctx,$id);
            if ($execute) throw new RuntimeException('operation_intent_unconfirmed');
        }
        $prepared=$row!==null&&growthIntentPending($row);
        if ($row!==null) {
            growthOpRecordOwner($row,$ctx,$owner);
            growthIntentRequireContext($ctx,$row,$execute);
            if ($row['domain']!=='native'||$row['result_kind']!=='transition'||
                !hash_equals($row['request_sha256'],$digest)||($execute&&!hash_equals($row['approval_sha256'],$q['approval'])))
                throw new DomainException('operation_identity_conflict');
            if (!$prepared) {
                if (!$execute) throw new DomainException('operation_identity_conflict');
                return growthTransitionReconcile($crm,$db,$ctx,$row,$now);
            }
        }
        $policy=growthPlanningPolicy($ctx);
        $p=growthOpTx($db,fn()=>growthTransitionPreview($db,$ctx,$q,$owner,$now,$policy));
        if (!$execute) {unset($p['native_expected']);return ['ok'=>true,'preview'=>$p];}
        if (!hash_equals($p['approval'],$q['approval'])) throw new DomainException('operation_preview_stale');
        $target=array_intersect_key($q,array_flip(['mode','id','saved_key','transition']));
        $evidence=['target'=>$target,'before'=>$p['before'],'dependencies'=>$p['dependencies'],'scope'=>$p['scope'],
            'observed_at'=>$now,'commit_evidence'=>'acknowledged_transaction_only'];
        $s=growthStatement($crm,"UPDATE growth_operation SET preview_evidence=?,intent_state='admitted'
            WHERE operation_id=? AND result IS NULL AND intent_state='ready'",'ss',[growthJson($evidence),$id]);
        try {if ($s->affected_rows!==1) throw new RuntimeException('operation_intent_unconfirmed');} finally {$s->close();}
        try {
            growthOpTx($db,function()use($db,$ctx,$q,$owner,$now,$policy) {
                $fresh=growthTransitionPreview($db,$ctx,$q,$owner,$now,$policy,true);
                if (!hash_equals($fresh['approval'],$q['approval'])) throw new DomainException('operation_preview_stale');
                growthTransitionApply($db,$ctx,$q,$fresh,$now);
            },false);
            $receipt=['kind'=>'transition','target'=>$target,'native_commit_acknowledged'=>true];
            growthPlanningExecute($crm,'UPDATE growth_operation SET result=?,completed_at=UTC_TIMESTAMP(6) WHERE operation_id=? AND result IS NULL',
                'ss',[growthJson($receipt),$id]);
        } catch(Throwable $e) {
            // A missing Native receipt cannot prove a particular action,
            // even if its requested state is now observed.
            $r=growthTransitionReconcile($crm,$db,$ctx,growthOpRecord($crm,$id),$now);
            $r['attempt_error']=growthOpError($e,'operation_native_transition');return $r;
        }
        return growthTransitionReconcile($crm,$db,$ctx,growthOpRecord($crm,$id),$now);
    });
}
