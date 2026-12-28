<?php
declare(strict_types=1);

if (!array_key_exists('growth_runtime_lease',$GLOBALS)) {http_response_code(404);exit(1);}
// Isolated Native process: credentials and the typed request arrive only
// via stdin from the trusted CRM application. No Telegram/provider calls.
require_once dirname(__DIR__).'/application.php';
require_once dirname(__DIR__).'/campaign_scope_native.php';
require_once dirname(__DIR__).'/selection.php';
require_once dirname(__DIR__,2).'/scripts/native_query_bundle.php';
require_once dirname(__DIR__).'/operation_journal.php';
require_once dirname(__DIR__).'/durable_intents_native.php';
require_once dirname(__DIR__).'/durable_plans_native.php';
require_once dirname(__DIR__).'/operation_compatibility.php';
require_once dirname(__DIR__).'/native_campaign_drafts.php';
require_once dirname(__DIR__).'/native_trials.php';
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);

function growthOpError(Throwable $e,string $stage): array {
    $error=growthError($e,$stage);
    if (($e instanceof DomainException||$e instanceof InvalidArgumentException) &&
        preg_match('/^[a-z][a-z0-9_]*$/D',$e->getMessage()))
        $error['code']=$e->getMessage();
    return $error;
}

function growthOpCanonical(mixed $v): mixed {
    if (!is_array($v)) return $v;
    if (!array_is_list($v)) ksort($v,SORT_STRING);
    foreach ($v as &$part) $part=growthOpCanonical($part);
    unset($part);
    return $v;
}

function growthOpMode(mixed $mode): string {
    if (!in_array($mode,['segment','campaign','coupon','gift','topup','reward','trial','broadcast'],true))
        throw new RuntimeException('operation_mode_invalid');
    return $mode;
}

/** Deterministic Native key and revision bind one explicit operator intent.
 * A later edit of a saved draft gets a new operation ID and a new revision. */
function growthOpRequestDigest(array $q): string {
    return hash('sha256',growthJson(growthOpCanonical(array_diff_key($q,['operation'=>true,'approval'=>true]))));
}
function growthOpWorking(mysqli $db,array $ctx,array $q,int $owner): array {
    $draft=growthOpCanonical($q['draft']);$publicDraft=$draft;$selection=null;
    if (($draft['definition']['kind']??null)==='crm_selection') {
        if (($draft['mode']??null)!=='segment'||array_diff(array_keys($draft['definition']),['kind','selection'])||
            !is_array($draft['definition']['selection']??null)) throw new RuntimeException('selection_invalid_definition');
        $resolved=growthSelectionResolve($ctx,$draft['definition']['selection']);
        $draft['definition']=['kind'=>'users','ids'=>$resolved['ids']];
        $publicDraft['definition']['selection']=$resolved['handle'];
        $selection=$resolved['summary'];
    }
    growthNativeRequireReward($db,(string)($draft['mode']??''));
    [$mode,$id]=achbotPromotionDraftIdentity($draft);
    $action=$q['action'];
    $nativeAction=$action==='save'?(in_array($mode,['segment','trial'],true)||$id!==null?'apply':'activate'):$action;
    if ($mode==='broadcast'&&$nativeAction!==($id===null?'activate':'apply'))
        throw new RuntimeException('operation_broadcast_action_invalid');
    $key=$q['saved_key']??substr(hash('sha256',growthJson(['crm-native',$ctx['source_id'],$ctx['instance'],$ctx['actor']['actor'],$owner,$q['operation_id']])),0,32);
    $revision=substr(hash('sha256',growthJson([$key,$q['operation_id'],$action,$q['saved_revision']??null,$draft])),0,32);
    $working=['working_key'=>$key,'working_revision'=>$revision,'saved_revision'=>$q['saved_revision']??null,
        'draft'=>$draft,'baseline'=>achbotPromotionWorkingHash($draft)];
    $kind=$action==='save'?'draft':match($mode) {
        'trial'=>'trial','segment'=>'segment',
        'broadcast'=>($draft['schedule']??null)===null?'dispatch':'rule',
        default=>'promotion'
    };
    $sample=growthOpCanonical($q['sample']??null);
    return ['working'=>$working,'mode'=>$mode,'action'=>$action,'native_action'=>$nativeAction,'kind'=>$kind,'sample'=>$sample,
        'public_draft'=>$publicDraft,'selection'=>$selection,'copy_source'=>$q['copy_source']??null,'request_sha256'=>growthOpRequestDigest($q)];
}

/** Wallet gifts and recharge benefits are separate Native monetary operations.
 * Service pricing is handled only by commercial_quote. */
function growthOpWalletSample(mysqli $db,array $spec,?array $candidate,?array $terms,int $now): ?array {
    $q=$spec['sample'];
    if ($q===null) return null;
    if ($candidate===null || $terms===null) throw new RuntimeException('operation_sample_mode_invalid');
    $mode=$spec['mode'];
    $context=['basis'=>'operator_supplied_base','actual_checkout_verified'=>false,'eligibility_verified'=>false];
    if (in_array($mode,['gift','topup'],true)) {
        if (array_keys($q)!==['principal']||!is_int($q['principal'])||
            ($mode==='gift'?$q['principal']!==0:$q['principal']<=0))
            throw new RuntimeException('operation_sample_invalid');
        require_once getcwd().'/src/Finance/WalletPromotions.php';
        return $context+['principal_toman'=>$q['principal'],'bonus_toman'=>achbotWalletPromotionAmount($terms,$q['principal'])];
    }
    // Service quotes are now exclusively Native commercial observations.
    // A user-supplied monetary base is no longer a supported sample.
    throw new RuntimeException('operation_sample_use_commercial_quote');
}

function growthOpPreview(mysqli $db,array $ctx,array $spec,int $owner,int $now,array $policy): array {
    $actor=$ctx['actor']['actor'];$primary=$ctx['actor']['primary'];$w=$spec['working'];
    if (achbotPromotionDraftActor($db,$actor,$primary,false)!==$owner)
        throw new DomainException('operation_actor_changed');
    [$w,$draftOnly]=growthOpValidatedWorking($db,$ctx,$spec,$now);
    if ($spec['mode']==='trial') {
        [$token,$group]=growthTrialProof($db,$spec,$now,false);
        $scope=growthCampaignScopeEvidence($db,$group['definition'],$now,$policy,null);
        $detail=['terms'=>$w['draft']['terms'],'saved_status'=>'paused','group_revision'=>$group['revision']];
        $sample=null;
    } elseif ($draftOnly) {
        if ($spec['sample']!==null) throw new RuntimeException('operation_sample_mode_invalid');
        $token=growthOpCopySaveToken($w,$owner);$scope=null;$sample=null;
        $detail=['draft_only'=>true,'business_validation_pending'=>true,'copy_source'=>$spec['copy_source'],
            'copy_review'=>growthOpCopyDraftReview($w['draft'],$now),
            'copy_stage_selection'=>$w['draft']['copy_stage_selection']??null];
    } elseif ($spec['mode']==='broadcast') {
        $facts=growthCampaignBroadcastPreview($db,$actor,$primary,$w,$now,$policy);
        if ($spec['sample']!==null) throw new RuntimeException('operation_sample_mode_invalid');
        $token=$facts['token'];$scope=$facts['scope'];$detail=['scheduled'=>$facts['scheduled']];
        $sample=null;
        $definition=$facts['audience_definition'];
    } else {
        $facts=achbotPromotionWorkingFacts($db,$actor,$primary,$w,$spec['native_action'],$now);
        $token=$facts['token'];
        $definition=$spec['mode']==='segment'?$w['draft']['definition']:
            (achbotPromotionAudienceDefinition($db,$facts['candidate'],$facts['config'],$now,false,true)['definition']??null);
        $scope=$definition===null||!empty($w['draft']['stage_only'])?null:growthCampaignScopeEvidence($db,$definition,$now,$policy,null);
        if ($scope!==null && $facts['count']!==$scope['observed_members']['count'])
            throw new RuntimeException('operation_scope_mismatch');
        $terms=$facts['candidate']===null?null:achbotPromotionTerms($facts['candidate'],$now);
        $sample=growthOpWalletSample($db,$spec,$facts['candidate'],$terms,$now);
        $detail=['native_count'=>$facts['count'],'count_available'=>$facts['count_available'],
            'terms'=>$terms,'wallet_benefit_preview'=>$sample,
            'groups'=>array_map(static fn($r)=>array_intersect_key($r,array_flip(['id','title','revision','available'])),$facts['groups']),
            'targets'=>$facts['targets'],'remaining'=>$facts['display_remaining'],'dependencies'=>$facts['dependencies']];
        if (array_key_exists('stage_plan',$facts)&&$facts['stage_plan']!==null)
            $detail['campaign_stages']=growthOpStagePreview($facts['stage_plan']);
    }
    if ($spec['mode']==='campaign' && isset($w['draft']['stages']))
        $spec['public_draft']['stages']=$w['draft']['stages'];
    if (isset($definition) && in_array($spec['mode'],['campaign','broadcast'],true)) {
        $destinations=growthTrialDestinations($db,$w['draft'],$definition,$now,$facts['stage_plan']['items']??[]);
        if ($destinations) $detail['trial_destinations']=$destinations;
    }
    $fingerprint=hash('sha256',growthJson(growthNativeIncludedFiles()));
    // Counts may naturally change before admission. Bind the definition,
    // group revisions, actor, exact operation and current CRM policy, not
    // a fabricated membership freeze or a moving observation timestamp.
    $approval=$token===null?null:hash('sha256',growthJson([$ctx['instance'],$ctx['source_id'],$ctx['actor'],$owner,
        $spec['request_sha256'],$token,$policy['summary']['sha256'],$fingerprint,$sample]));
    return ['approval'=>$approval,'native_token'=>$token,'working_key'=>$w['working_key'],
        'working_revision'=>$w['working_revision'],'native_action'=>$spec['native_action'],'result_kind'=>$spec['kind'],
        'native_sha256'=>$fingerprint,'policy_sha256'=>$policy['summary']['sha256'],
        'definition'=>$spec['public_draft'],'selection'=>$spec['selection'],'scope'=>$scope,'facts'=>$detail,'launch_authorized'=>false,
        'membership_frozen'=>false,'future_crm_policy_enforced_by_native_scheduler'=>false];
}

function growthOpRecordOwner(array $row,array $ctx,int $owner): void {
    if ($row['instance_key']!==$ctx['instance']||$row['source_id']!==$ctx['source_id']||
        (int)$row['actor_id']!==$ctx['actor']['actor']||(int)$row['actor_row_id']!==$owner)
        throw new DomainException('operation_identity_conflict');
}

/** A readback of the Native durable receipt is independent of the write
 * response. Never treat missing data as a successful send or replay an
 * already completed operation, including after a CRM response loss. */
function growthOpReceipt(mysqli $db,array $ctx,array $row): ?array {
    $r=achbotPromotionDraftRead($db,$ctx['actor']['actor'],$ctx['actor']['primary'],$row['working_key']);
    if ($r===null) return null;
    if ($r['revision']!==$row['working_revision']||$r['mode']!==$row['mode']) return null;
    if ($row['operation_action']==='save') {
        if ($r['state']!=='open') return null;
        return ['kind'=>'draft','working_key'=>$row['working_key'],'revision'=>$row['working_revision']];
    }
    if ($r['state']!=='applied'||$r['completion_action']!==$row['native_action']||
        !is_string($r['completion_token'])||!hash_equals($r['completion_token'],$row['native_token'])||
        (int)$r['result_id']<=0) return null;
    return ['kind'=>$row['result_kind'],'id'=>(int)$r['result_id'],'revision'=>$row['working_revision']];
}

function growthOpBroadcastEvidence(array $job): array {
    $snapshot=achbotBroadcastDraftSnapshot($job);
    $keys=['title','type','text','text_html','file_id','chat_id','message_id','copy_origin',
        'button_definition','delivery_purpose','tracking_seconds','attribution_seconds'];
    return ['audience_sha256'=>$snapshot===null?null:hash('sha256',growthJson(growthOpCanonical($snapshot))),
        'content_sha256'=>hash('sha256',growthJson(growthOpCanonical(array_intersect_key($job,array_flip($keys)))))];
}

/** Frozen recipients are Native's original admitted rows, not a new
 * audience evaluation. The digest uses the same row/UID order as preview.
 * Compacted or otherwise absent identity evidence remains unknown. */
function growthOpFrozenEvidence(mysqli $db,array $job,array $outcome): ?array {
    if ($job['audience_frozen_at']===null || $job['history_summary']!==null || $outcome['total']===null)
        return null;
    $after=0;$count=0;$hash=hash_init('sha256');
    do {
        $rows=achbotBroadcastQuery($db,'SELECT user_row_id,userid FROM broadcast_recipients
            WHERE broadcast_id=? AND user_row_id>? ORDER BY user_row_id LIMIT 1000',[(int)$job['id'],$after])->fetch_all(MYSQLI_ASSOC);
        foreach ($rows as $r) {
            $after=(int)$r['user_row_id'];++$count;
            hash_update($hash,growthJson([$after,(int)$r['userid']])."\n");
        }
    } while (count($rows)===1000);
    if ($count!==$outcome['total']) throw new RuntimeException('operation_frozen_evidence_mismatch');
    return ['count'=>$count,'sha256'=>hash_final($hash)];
}

function growthOpReadback(mysqli $db,array $ctx,array $receipt,string $mode,int $now): array {
    if ($receipt['kind']==='draft') {
        $r=achbotPromotionDraftRead($db,$ctx['actor']['actor'],$ctx['actor']['primary'],$receipt['working_key']);
        return ['present'=>$r!==null,'current_revision'=>$r['revision']??null,'state'=>$r['state']??null];
    }
    $id=$receipt['id'];
    if ($receipt['kind']==='trial') return ['present'=>true,'current'=>growthTrialGet($db,$id)];
    if ($receipt['kind']==='segment') {
        $r=achbotSegmentAdminRecord($db,$id,$now);
        return ['present'=>$r!==null,'current'=>$r===null?null:array_diff_key($r,['definition'=>true])+
            ['definition_sha256'=>hash('sha256',growthJson(growthOpCanonical($r['definition'])))]];
    }
    if ($receipt['kind']==='promotion') {
        $r=achbotPromotionAdminRule($db,$id,$mode);
        return ['present'=>$r!==null,'current'=>$r===null?null:[
            'id'=>$id,'revision'=>achbotPromotionRuleRevision($r),'status'=>achbotPromotionAdminStatus($r,$now),
            'title'=>$r['title'],'mode'=>$mode,
            'terms_sha256'=>hash('sha256',growthJson(growthOpCanonical(achbotPromotionTerms($r,$now))))]];
    }
    if ($receipt['kind']==='dispatch') {
        $r=achbotProviderRow($db,'SELECT * FROM send_list WHERE id=?','i',[$id]);
        if ($r===null) return ['present'=>false,'current'=>null];
        $outcome=achbotBroadcastOutcomeCounts($db,$id);
        return ['present'=>true,'current'=>['id'=>$id,'state'=>(int)$r['state'],'purpose'=>$r['delivery_purpose'],
            'title'=>$r['title'],'frozen_at'=>$r['audience_frozen_at'],'outcome'=>$outcome,
            'frozen_recipients'=>growthOpFrozenEvidence($db,$r,$outcome)]+growthOpBroadcastEvidence($r)];
    }
    $r=achbotProviderRow($db,'SELECT * FROM broadcast_automations WHERE id=?','i',[$id]);
    if ($r===null) return ['present'=>false,'current'=>null];
    $job=achbotProviderRow($db,'SELECT * FROM send_list WHERE id=?','i',[(int)$r['template_job_id']]);
    return ['present'=>true,'current'=>growthOpRuleState($r,$job)];
}

function growthOpRuleState(array $r,?array $job): array {
    return [
        'id'=>(int)$r['id'],'revision'=>hash('sha256',$r['revision']),'state'=>$r['state'],
        'template_id'=>(int)$r['template_job_id'],'schedule'=>achbotAutomationRuleConfig($r),
        'next_due_at'=>$r['next_due']===null?null:(int)$r['next_due'],
        'reason'=>$r['reason'],'skipped_occurrences'=>(int)$r['skipped_occurrences'],
        'native_updated_at'=>$r['updated_at'],
        'template'=>$job===null?null:growthOpBroadcastEvidence($job)]
        +growthOpStageRuleBinding($r);
}

// Keep just the operator-visible target metadata, not content, membership
// or the complete approved request. This survives receipt reconciliation.
function growthOpIntentTarget(array $draft): array {
    return array_intersect_key($draft,array_flip(['id','title','group']));
}
function growthOpUnconfirmed(array $row,array $error): array {
    return ['ok'=>false,'operation_id'=>$row['operation_id'],'state'=>'unconfirmed',
        'retry_available'=>$row['request_payload']!==null&&$row['operation_action']!=='save',
        'working_key'=>$row['working_key'],'working_revision'=>$row['working_revision'],
        'pre_admission'=>json_decode($row['preview_evidence'],true,512,JSON_THROW_ON_ERROR),'error'=>$error];
}

function growthOpReconcile(mysqli $crm,mysqli $db,array $ctx,array $row,int $now): array {
    $receipt=$row['result']===null?growthOpTx($db,fn()=>growthOpReceipt($db,$ctx,$row)):
        json_decode($row['result'],true,512,JSON_THROW_ON_ERROR);
    if ($receipt===null) return growthOpUnconfirmed($row,['stage'=>'operation_reconcile','code'=>'native_receipt_unconfirmed']);
    // Persist the proof before retrieving potentially unavailable live detail.
    if ($row['result']===null) {
        growthStatement($crm,'UPDATE growth_operation SET result=?,completed_at=UTC_TIMESTAMP(6),request_payload=NULL WHERE operation_id=? AND result IS NULL',
            'ss',[growthJson($receipt),$row['operation_id']])->close();
    }
    $result=['ok'=>true,'operation_id'=>$row['operation_id'],'state'=>'native_committed','receipt'=>$receipt,
        'pre_admission'=>json_decode($row['preview_evidence'],true,512,JSON_THROW_ON_ERROR),
        'first_readback'=>$row['first_readback']===null?null:json_decode($row['first_readback'],true,512,JSON_THROW_ON_ERROR)];
    try {
        $result['readback']=growthOpTx($db,fn()=>growthOpReadback($db,$ctx,$receipt,$row['mode'],$now));
        if (!$result['readback']['present']) {
            $result['ok']=false;$result['readback_error']=['stage'=>'operation_readback','code'=>'operation_target_missing'];
        } elseif ($result['first_readback']===null) {
            $first=['observed_at'=>$now,'evidence'=>$result['readback']];
            growthStatement($crm,'UPDATE growth_operation SET first_readback=? WHERE operation_id=? AND first_readback IS NULL',
                'ss',[growthJson($first),$row['operation_id']])->close();
            $result['first_readback']=$first;
        }
    } catch (Throwable $e) {$result['ok']=false;$result['readback_error']=growthOpError($e,'operation_readback');}
    return $result;
}

function growthOpApply(mysqli $db,array $ctx,array $spec,string $token,int $owner,int $now): void {
    $actor=$ctx['actor']['actor'];$primary=$ctx['actor']['primary'];$w=$spec['working'];
    $lease=null;
    if ($spec['action']!=='save' && $w['draft']['id']===null && in_array($spec['mode'],['coupon','gift'],true)) {
        $lease=achbotDiscountCodeLease($db,$w['draft']['code']);
        if ((int)achbotProviderRow($db,'SELECT GET_LOCK(?,0) AS acquired','s',[$lease])['acquired']!==1)
            throw new DomainException('discount_code_busy');
    }
    try {
        growthOpTx($db,function()use($db,$ctx,$actor,$primary,$w,$spec,$token,$owner,$now) {
            if (achbotPromotionDraftActor($db,$actor,$primary,true)!==$owner)
                throw new DomainException('operation_actor_changed');
            [$w,$draftOnly]=growthOpValidatedWorking($db,$ctx,$spec,$now,true);
            if ($spec['mode']==='trial') {
                [$proof]=growthTrialProof($db,$spec,$now,true);
                if (!hash_equals($proof,$token)) throw new DomainException('promotion_preview_stale');
                achbotPromotionWorkingSaveLocked($db,$actor,$primary,$w);
                if ($spec['action']==='apply') {
                    $d=$w['draft'];
                    $offer=achbotTrialOfferWriteLocked($db,$actor,$primary,$d['id'],$d['revision'],$d['terms'],$now);
                    achbotPromotionDraftCompleteLocked($db,$w['working_key'],$w['working_revision'],'apply',$proof,(int)$offer['id']);
                }
                return;
            }
            if ($draftOnly) {
                if (!hash_equals(growthOpCopySaveToken($w,$owner),$token)) throw new DomainException('promotion_preview_stale');
                achbotPromotionWorkingSaveLocked($db,$actor,$primary,$w);
                return;
            }
            if ($spec['mode']==='broadcast') {
                if ($spec['action']==='save') {
                    $f=achbotBroadcastWorkingFacts($db,$actor,$primary,$w,$now,true);
                    if (!hash_equals($f['token'],$token)) throw new DomainException('broadcast_preview_stale');
                    achbotPromotionWorkingSaveLocked($db,$actor,$primary,$w);
                } else achbotBroadcastWorkingConfirmLocked($db,$actor,$primary,$w,$token,$now);
                return;
            }
            // Native explicit save and final application share the source
            // transaction; a failed apply cannot leave a partial draft.
            achbotPromotionWorkingSaveLocked($db,$actor,$primary,$w);
            if ($spec['action']==='save') {
                $facts=achbotPromotionDraftFacts($db,['state'=>'open','draft_key'=>$w['working_key'],
                    'revision'=>$w['working_revision'],'draft'=>$w['draft']],$actor,$spec['native_action'],$now,true);
                if (!hash_equals($facts['token']??'',$token)) throw new DomainException('promotion_preview_stale');
            } else achbotPromotionDraftApplyLocked($db,$actor,$primary,$w['working_key'],$spec['native_action'],$token,$now);
        },false);
    } finally {if ($lease!==null) achbotProviderRow($db,'SELECT RELEASE_LOCK(?) AS released','s',[$lease]);}
}

function growthOpExecute(mysqli $crm,mysqli $db,array $ctx,array $q,int $owner,int $now): array {
    $id=$q['operation_id'];
    // Per-intent serialization survives parallel API/CLI calls without
    // holding a cross-database transaction or a global scheduler lock.
    return growthOpLease($crm,$id,function()use($crm,$db,$ctx,$q,$owner,$now,$id) {
        $row=growthOpRecord($crm,$id);
        if ($row===null) throw new RuntimeException('operation_intent_unconfirmed');
        $prepared=growthIntentPending($row);
        growthOpRecordOwner($row,$ctx,$owner);
        growthIntentRequireContext($ctx,$row,true);
        if ($row['domain']!=='native'||$row['result_kind']==='transition'||!hash_equals($row['request_sha256'],growthOpRequestDigest($q))||
            !hash_equals($row['approval_sha256'],$q['approval']))
            throw new DomainException('operation_identity_conflict');
        if (!$prepared) {
            $reconciled=growthOpReconcile($crm,$db,$ctx,$row,$now);
            if ($reconciled['state']==='native_committed') return $reconciled;
            // An unconfirmed saved draft may have been discarded.
            if ($row['operation_action']==='save') return $reconciled;
        }
        $spec=growthOpWorking($db,$ctx,$q,$owner);
        $policy=growthPlanningPolicy($ctx);
        $preview=growthOpTx($db,fn()=>growthOpPreview($db,$ctx,$spec,$owner,$now,$policy));
        if ($preview['approval']===null||!hash_equals($preview['approval'],$q['approval']))
            throw new DomainException('operation_preview_stale');
        // The current admission attempt can observe different membership or
        // preferences without changing the approved Native definition. Record
        // that observation durably under the same lease before source apply.
        // Receipt reconciliation above always precedes any evidence refresh.
        $attempt=$prepared?1:1+(int)(json_decode($row['preview_evidence'],true,512,JSON_THROW_ON_ERROR)['attempt_number']??1);
        $evidence=growthJson(array_intersect_key($preview,array_flip(['native_sha256','policy_sha256','scope']))+[
            'sample_sha256'=>$spec['sample']===null?null:hash('sha256',growthJson($preview['facts']['wallet_benefit_preview'])),
            'target'=>growthOpIntentTarget($spec['public_draft']),
            'attempt_number'=>$attempt,'observed_at'=>$now]);
        if ($prepared) {
            $w=$spec['working'];
            $s=growthStatement($crm,"UPDATE growth_operation SET working_key=?,working_revision=?,native_action=?,result_kind=?,native_token=?,
                preview_evidence=?,request_payload=?,intent_state='admitted' WHERE operation_id=? AND result IS NULL AND intent_state='ready'",
                'ssssssss',[$w['working_key'],$w['working_revision'],$spec['native_action'],$spec['kind'],$preview['native_token'],
                    $evidence,growthJson($q),$id]);
            try {if ($s->affected_rows!==1) throw new RuntimeException('operation_intent_unconfirmed');} finally {$s->close();}
        } else {
            $s=growthStatement($crm,'UPDATE growth_operation SET preview_evidence=?,request_payload=? WHERE operation_id=? AND result IS NULL',
                'sss',[$evidence,growthJson($q),$id]);
            try {
                if ($s->affected_rows!==1) throw new RuntimeException('operation_intent_unconfirmed');
            } finally {$s->close();}
        }
        // Reconciliation must use the persisted current attempt, not the
        // previously loaded row from an unsuccessful attempt.
        $row=growthOpRecord($crm,$id);
        if ($row===null || $row['result']!==null) throw new RuntimeException('operation_intent_unconfirmed');
        try {growthOpApply($db,$ctx,$spec,$preview['native_token'],$owner,$now);}
        catch (Throwable $e) {
            // Commit acknowledgement can be lost. Prefer a positive receipt
            // over the exception; if unavailable leave the intent recoverable.
            try {
                $r=growthOpReconcile($crm,$db,$ctx,$row,$now);
                if ($r['state']==='native_committed') return $r;
            } catch (Throwable) {}
            return growthOpUnconfirmed($row,growthOpError($e,'operation_native_apply'));
        }
        return growthOpReconcile($crm,$db,$ctx,$row,$now);
    });
}

function growthOpHistory(mysqli $crm,array $ctx,array $q,int $owner): array {
    $limit=$q['limit']??20;$take=$limit===PHP_INT_MAX?$limit:$limit+1;
    $params=[$ctx['instance'],$ctx['source_id'],$ctx['actor']['actor'],$owner];$types='ssii';
    $where='instance_key=? AND source_id=? AND actor_id=? AND actor_row_id=?';
    if (($q['state']??'all')!=='all') $where.=$q['state']==='completed'?' AND result IS NOT NULL':" AND result IS NULL AND (intent_state IS NULL OR intent_state='admitted')";
    if (isset($q['after_operation_id'])) {
        $cursor=growthOpRecord($crm,$q['after_operation_id']);
        if ($cursor===null) throw new DomainException('operation_cursor_invalid');
        growthOpRecordOwner($cursor,$ctx,$owner);
        $where.=' AND (created_at<? OR (created_at=? AND operation_id<?))';
        $types.='sss';array_push($params,$cursor['created_at'],$cursor['created_at'],$cursor['operation_id']);
    }
    $stmt=growthStatement($crm,'SELECT operation_id,domain,mode,operation_action,result_kind,request_sha256,created_at,completed_at,result,
        working_key,working_revision,JSON_EXTRACT(preview_evidence,\'$.target\') AS target,
        request_payload IS NOT NULL AS retry_retained,intent_state,
        JSON_UNQUOTE(JSON_EXTRACT(prepared_by,\'$.entry\')) AS intent_entry FROM growth_operation WHERE '.$where.' ORDER BY created_at DESC,operation_id DESC LIMIT ?',
        $types.'i',[...$params,$take]);
    try {$rows=$stmt->get_result()->fetch_all(MYSQLI_ASSOC);} finally {$stmt->close();}
    $more=count($rows)>$limit;if ($more) array_pop($rows);
    $items=[];
    foreach ($rows as $r) {
        $receipt=$r['result']===null?null:json_decode($r['result'],true,512,JSON_THROW_ON_ERROR);
        $items[]=array_diff_key($r,['result'=>true,'retry_retained'=>true,'target'=>true,'intent_state'=>true,'intent_entry'=>true])+[
            'target'=>$r['target']===null?null:json_decode($r['target'],true,512,JSON_THROW_ON_ERROR),
            'state'=>$receipt===null?($r['intent_state']===null||$r['intent_state']==='admitted'?'unconfirmed':$r['intent_state']):($r['domain']==='crm'?'crm_committed':'native_committed'),'receipt'=>$receipt,
            'retry_available'=>$receipt===null&&($r['intent_state']===null||$r['intent_entry']==='campaign_operations')&&(bool)$r['retry_retained']&&$r['operation_action']!=='save'];
    }
    return ['ok'=>true,'items'=>$items,'next_after_operation_id'=>$more?end($items)['operation_id']:null];
}
function growthOpRecoverOrRetry(mysqli $crm,mysqli $db,array $ctx,array $q,int $owner,int $now): array {
    $id=$q['operation_id'];$row=growthOpRecord($crm,$id);
    if ($row===null) throw new DomainException('operation_not_found');
    growthOpRecordOwner($row,$ctx,$owner);
    growthIntentRequireContext($ctx,$row,false);
    if (growthIntentPending($row)) throw new DomainException('intent_not_admitted');
    if ($row['domain']==='crm') return growthCrmRecordResult($row);
    if ($row['result_kind']==='transition') return growthOpLease($crm,$id,fn()=>growthTransitionReconcile($crm,$db,$ctx,growthOpRecord($crm,$id),$now));
    if ($q['operation']==='retry'&&$row['result']===null&&$row['operation_action']!=='save'&&$row['request_payload']!==null) {
        // Reuse the exact already approved intent. The normal execute path
        // reconciles receipt first and revalidates the original approval.
        $original=json_decode($row['request_payload'],true,512,JSON_THROW_ON_ERROR);
        if (($original['operation_id']??null)!==$id||($original['operation']??null)!=='execute')
            throw new RuntimeException('operation_intent_unconfirmed');
        return growthOpExecute($crm,$db,$ctx,$original,$owner,$now);
    }
    return growthOpLease($crm,$id,function()use($crm,$db,$ctx,$id,$owner,$now) {
        $row=growthOpRecord($crm,$id);
        if ($row===null) throw new DomainException('operation_not_found');
        growthOpRecordOwner($row,$ctx,$owner);
        return growthOpReconcile($crm,$db,$ctx,$row,$now);
    });
}

// A linked stage is not an independently authored advertising rule.
// Keep stored parent identity separate from observed occurrence evidence.
function growthOpStageRuleBinding(array $row): array {
    if (($row['campaign_id']??null)===null) return [];
    return ['campaign_stage'=>[
        'campaign_id'=>(int)$row['campaign_id'],
        'stage_key'=>$row['campaign_stage_key'],
        'position'=>(int)$row['campaign_stage_position']]];
}

function growthOpStageReadSupport(mysqli $db): string {
    $rows=achbotBroadcastQuery($db,"SELECT COLUMN_NAME FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='broadcast_automations'
        AND COLUMN_NAME IN ('campaign_id','campaign_stage_key','campaign_stage_position')")->fetch_all(MYSQLI_ASSOC);
    $owner=function_exists('achbotCampaignStageRecords');
    if (!$owner && !$rows) return 'unsupported';
    return $owner && count($rows)===3?'supported':'unavailable';
}

/** Source-owned vocabulary only. Do not query payment configuration,
 * provider endpoints, or infer current availability from registered keys. */
function growthOpCommercialSourceContracts(mysqli $db): array {
    $conditions=function_exists('achbotCommercialConditionKinds');
    $payment=function_exists('achbotPromotionPaymentChoices');
    $lifecycle=function_exists('achbotAudienceLifecycleStatuses')&&function_exists('achbotAudienceLifecycleRoutes');
    $domains=[];$events=[];
    if ($conditions) foreach (['subject','transaction','topup'] as $domain)
        $domains[$domain]=achbotCommercialConditionKinds($domain);
    if ($lifecycle) foreach (['service_lifecycle','payment_lifecycle'] as $kind)
        $events[$kind]=['current'=>achbotAudienceLifecycleStatuses($kind,'current'),
            'event'=>achbotAudienceLifecycleStatuses($kind,'event'),'routes'=>array_keys(achbotAudienceLifecycleRoutes($kind))];
    $patterns=function_exists('achbotBenefitPatternMetrics');
    $reward=growthNativeRewardSupport($db);
    $metrics=[];
    if ($patterns) foreach (['campaign','coupon','topup','reward'] as $mode)
        if ($mode!=='reward'||$reward==='supported') $metrics[$mode]=achbotBenefitPatternMetrics($mode);
    return ['basis'=>'installed_native_authoring_vocabulary','availability'=>'not_evaluated',
        'service_rewards'=>['support'=>$reward],
        'benefit_patterns'=>['support'=>$patterns?'supported':'unsupported','metrics'=>$patterns?$metrics:null],
        'commercial_conditions'=>['support'=>$conditions?'supported':'unsupported','domains'=>$conditions?$domains:null],
        'payment_choices'=>['support'=>$payment?'supported':'unsupported',
            'service'=>$payment?array_values(achbotPromotionPaymentChoices(false)):null,
            'topup'=>$payment?array_values(achbotPromotionPaymentChoices(true)):null],
        'lifecycle_conditions'=>['support'=>$lifecycle?'supported':'unsupported','kinds'=>$lifecycle?$events:null],
        'activity'=>['measures'=>function_exists('achbotAudienceActivityMeasures')?achbotAudienceActivityMeasures():null,
            'verified_service_metrics'=>function_exists('achbotServiceSuccessMetrics')?array_keys(achbotServiceSuccessMetrics()):null]];
}

function growthOpSourceFeatures(mysqli $db): array {
    $stages=growthOpStageReadSupport($db);
    return ['trial_offers'=>growthTrialSupport($db),'service_rewards'=>growthNativeRewardSupport($db),'campaign_stages'=>$stages,
        'campaign_copy'=>$stages==='supported'&&function_exists('achbotCampaignCopyDraft')&&function_exists('achbotCampaignCopyFingerprint')?'supported':($stages==='unsupported'?'unsupported':'unavailable'),
        'broadcast_copy'=>function_exists('achbotBroadcastCopyDraft')&&function_exists('achbotBroadcastCopyFingerprint')?'supported':'unsupported'];
}

function growthOpCampaignStages(mysqli $db,int $id): array {
    $support=growthOpStageReadSupport($db);
    if ($support!=='supported') return ['support'=>$support,'items'=>null];
    $records=achbotCampaignStageRecords($db,$id);
    $occurrences=[];
    if ($records) {
        $rows=achbotBroadcastQuery($db,'SELECT s.id,s.automation_id,s.occurrence_at,s.state,
            s.history_summary IS NOT NULL AS history_compacted FROM send_list s
            JOIN broadcast_automations a ON a.id=s.automation_id WHERE a.campaign_id=?
            AND s.state IN (1,2,3,4) AND NOT '.achbotBroadcastDiscardedDraftSql('s.').
            ' ORDER BY s.id',[$id])->fetch_all(MYSQLI_ASSOC);
        foreach ($rows as $row) {
            $occurrences[(int)$row['automation_id']][]=['id'=>(int)$row['id'],
                'state'=>(int)$row['state'],'occurrence_at'=>$row['occurrence_at']===null?null:(int)$row['occurrence_at'],
                'history_compacted'=>(bool)$row['history_compacted']];
        }
    }
    $items=[];
    foreach ($records as $record) {
        $rule=$record['rule'];
        $items[]=['stage'=>$record['stage'],'rule'=>growthOpRuleState($rule,$record['job']),
            'occurrences'=>$occurrences[(int)$rule['id']]??[]];
    }
    return ['support'=>$support,'items'=>$items];
}

function growthOpList(mysqli $db,array $ctx,array $q,int $now): array {
    $mode=$q['mode']??null;
    if ($mode==='trial') {
        $items=array_map('growthTrialRow',achbotTrialOfferList($db));
        $search=trim($q['search']??'');
        if ($search!=='') $items=array_values(array_filter($items,static fn($r)=>mb_stripos($r['name'],$search)!==false||(string)$r['id']===$search));
        return ['mode'=>'trial','items'=>$items];
    }
    if ($mode==='drafts') {
        $draftMode=isset($q['draft_mode'])?growthOpMode($q['draft_mode']):null;
        if ($draftMode!==null) growthNativeRequireReward($db,$draftMode);
        $rows=achbotPromotionDraftList($db,$ctx['actor']['actor'],$ctx['actor']['primary'],
            $q['cursor']??null,$draftMode,$q['search']??null);
        $more=count($rows)>20;if ($more) array_pop($rows);
        return ['mode'=>$mode,'items'=>$rows,'next_cursor'=>$more?array_intersect_key(end($rows),array_flip(['draft_key','updated_at'])):null];
    }
    if ($mode!=='dispatch') $mode=growthOpMode($mode);
    growthNativeRequireReward($db,$mode);
    if (in_array($mode,['campaign','coupon','gift','topup','reward'],true)) {
        [$rows,$page,$pages]=achbotPromotionRulePage($db,$mode,$q['page']??1,$q['search']??null,$q['archived']??null);
        return ['mode'=>$mode,'page'=>$page,'pages'=>$pages,'items'=>array_map(static fn($r)=>[
            'id'=>(int)$r['id'],'title'=>$r['title'],'code'=>in_array($mode,['coupon','gift'],true)?$r['hash_id']:null,
            'revision'=>achbotPromotionRuleRevision($r),'status'=>achbotPromotionAdminStatus($r,$now)],$rows)];
    }
    $after=$q['after']??0;$archived=$q['archived']??null;
    $stageSupport=in_array($mode,['broadcast','dispatch'],true)?growthOpStageReadSupport($db):null;
    $stageColumns=$stageSupport==='supported'?',a.campaign_id,a.campaign_stage_key,a.campaign_stage_position':'';
    // Native has presentation-only keyset browsers for groups/schedules;
    // this narrow projection only retrieves identities, not eligibility.
    if ($mode==='segment') {
        [$filter,$params]=achbotBroadcastListFilter($q['search']??'','title','id');
        $rows=achbotBroadcastQuery($db,'SELECT id,title,archived_at FROM customer_segments WHERE id>?'.
            ($archived===null?'':' AND archived_at IS '.($archived?'NOT ':'').'NULL').$filter.' ORDER BY id LIMIT 21',[$after,...$params])->fetch_all(MYSQLI_ASSOC);
    } elseif ($mode==='dispatch') {
        [$filter,$params]=achbotBroadcastListFilter($q['search']??'','s.title','s.id');
        $rows=achbotBroadcastQuery($db,'SELECT s.id,s.state,s.title,s.delivery_purpose,s.automation_id,s.occurrence_at'.$stageColumns.' FROM send_list s'.
            ($stageColumns===''?'':' LEFT JOIN broadcast_automations a ON a.id=s.automation_id').
            ' WHERE s.id>? AND s.state IN '.($archived===null?'(1,2,3,4)':($archived?'(3,4)':'(1,2)')).' AND NOT '.achbotBroadcastDiscardedDraftSql('s.').
            $filter.' ORDER BY s.id LIMIT 21',[$after,...$params])->fetch_all(MYSQLI_ASSOC);
    } else {
        [$filter,$params]=achbotBroadcastListFilter($q['search']??'','s.title','a.id');
        $rows=achbotBroadcastQuery($db,'SELECT a.id,a.state,s.title,s.delivery_purpose'.$stageColumns.' FROM broadcast_automations a
            JOIN send_list s ON s.id=a.template_job_id WHERE a.id>?'.($archived===null?'':' AND a.state'.($archived?"='archived'":"<>'archived'")).
            $filter.' ORDER BY a.id LIMIT 21',[$after,...$params])->fetch_all(MYSQLI_ASSOC);
    }
    $more=count($rows)>20;if ($more) array_pop($rows);
    if ($stageColumns!=='') foreach ($rows as &$row) {
        $row=growthOpStageRuleBinding($row)+array_diff_key($row,array_flip(['campaign_id','campaign_stage_key','campaign_stage_position']));
    }
    unset($row);
    return ['mode'=>$mode,'items'=>$rows,'next_after'=>$more?(int)end($rows)['id']:null]
        +($stageSupport===null?[]:['campaign_stage_support'=>$stageSupport]);
}

function growthOpBroadcastDetail(array $job): array {
    $snapshot=achbotBroadcastDraftSnapshot($job);
    $linked=($snapshot['kind']??null)==='campaign_stage';
    // Native deliberately rejects standalone group extraction for linked
    // stages. Read their authored source without re-resolving recipients.
    $binding=$linked?['campaign_stage'=>[
        'campaign_id'=>$snapshot['campaign_id'],'stage_key'=>$snapshot['stage_key'],
        'authored_group'=>$snapshot['source']['group']]]:[];
    return ['id'=>(int)$job['id'],'title'=>$job['title'],'state'=>(int)$job['state'],
        'purpose'=>$job['delivery_purpose'],'audience'=>$snapshot,
        'group'=>$linked?$snapshot['source']['group']:($snapshot===null?($job['target_group']??null):achbotBroadcastSnapshotGroup($snapshot)),
        'automation_id'=>$job['automation_id']===null?null:(int)$job['automation_id'],
        'occurrence_at'=>$job['occurrence_at']===null?null:(int)$job['occurrence_at'],
        'tracking_seconds'=>$job['tracking_seconds'],'attribution_seconds'=>$job['attribution_seconds'],
        'frozen_at'=>$job['audience_frozen_at'],'history_compacted'=>$job['history_summary']!==null,
        'content'=>array_intersect_key($job,array_flip(['type','text','text_html','file_id','chat_id','message_id','copy_origin'])),
        'buttons'=>achbotBroadcastButtonDefinition($job['button_definition']??null),
        'attribution_windows'=>achbotAdDispatchWindows($job)]
        +$binding+growthOpBroadcastEvidence($job);
}

function growthOpPreparedResult(mysqli $db,array $result): array {
    $draft=$result['draft'];
    if (($draft['mode']??null)==='campaign'&&array_key_exists('stages',$draft)&&function_exists('achbotCampaignStageNew')) {
        $result['stage_template']=achbotCampaignStageNew();
        // An advisory observation of the exact loaded revision, not a new
        // permission or validation rule. Native still validates at preview/apply.
        if (isset($draft['id'])&&$draft['stages']&&growthOpStageReadSupport($db)==='supported') {
            $revisions=array_column($draft['stages'],'revision','key');
            $observations=[];
            foreach (achbotBroadcastQuery($db,'SELECT campaign_stage_key,revision,state FROM broadcast_automations WHERE campaign_id=?',[(int)$draft['id']])->fetch_all(MYSQLI_ASSOC) as $row) {
                $key=$row['campaign_stage_key'];
                if (isset($revisions[$key])&&$revisions[$key]===$row['revision'])
                    $observations[$key]=['revision'=>$row['revision'],'state'=>$row['state']];
            }
            $result['stage_observations']=(object)$observations;
        }
    }
    return ['ok'=>true]+$result+growthTrialChoices($db,$draft)+['source_contracts'=>growthOpCommercialSourceContracts($db)];
}

function growthOpDetail(mysqli $db,array $ctx,array $q,int $now): array {
    $id=$q['id'];$mode=$q['mode'];
    if ($mode==='trial') {
        $offer=growthTrialGet($db,$id);
        return ['mode'=>'trial','offer'=>$offer,'audience'=>achbotTrialOfferAudiencePreview($db,$id,$now,$offer['revision'])];
    }
    growthNativeRequireReward($db,$mode);
    if ($mode==='segment') {
        $r=achbotSegmentAdminRecord($db,$id,$now);
        if ($r===null) throw new DomainException('operation_target_missing');
        return ['mode'=>$mode]+$r;
    }
    if ($mode==='dispatch') {
        $r=achbotProviderRow($db,'SELECT * FROM send_list WHERE id=? AND state IN (1,2,3,4) AND NOT '.achbotBroadcastDiscardedDraftSql(),'i',[$id]);
        if ($r===null) throw new DomainException('operation_target_missing');
        $outcome=achbotBroadcastOutcomeCounts($db,$id);
        return ['mode'=>$mode]+growthOpBroadcastDetail($r)+['outcome'=>$outcome,
            'frozen_recipients'=>growthOpFrozenEvidence($db,$r,$outcome),'copy_support'=>(achbotBroadcastDraftSnapshot($r)['kind']??null)==='campaign_stage'?'unsupported':growthOpSourceFeatures($db)['broadcast_copy']];
    }
    if ($mode==='broadcast') {
        $r=achbotProviderRow($db,'SELECT * FROM broadcast_automations WHERE id=?','i',[$id]);
        if ($r===null) throw new DomainException('operation_target_missing');
        $job=achbotProviderRow($db,'SELECT * FROM send_list WHERE id=?','i',[(int)$r['template_job_id']]);
        return ['mode'=>$mode]+growthOpRuleState($r,$job)+['template_detail'=>$job===null?null:growthOpBroadcastDetail($job),
            'copy_support'=>$job===null?'unavailable':(($r['campaign_id']??null)!==null?'unsupported':growthOpSourceFeatures($db)['broadcast_copy'])];
    }
    $r=achbotPromotionAdminRule($db,$id,$mode);
    if ($r===null) throw new DomainException('operation_target_missing');
    return ['status'=>achbotPromotionAdminStatus($r,$now),'archived'=>$r['archived_at']!==null,
        'ended_at'=>$r['ended_at'],'enabled_at'=>$r['enabled_at']]+achbotPromotionAdminDraft($r,$mode,$now,true)
        +($mode==='campaign'?['campaign_stages'=>growthOpCampaignStages($db,$id),'copy_support'=>growthOpSourceFeatures($db)['campaign_copy']]:[]);
}

function growthOpReport(mysqli $db,array $ctx,array $q,int $now): array {
    $id=$q['id'];$kind=$q['kind'];
    return match($kind) {
        'trial'=>growthTrialReport($db,$q),
        'promotion'=>achbotPromotionReport($db,$id,$q['since']??null,$q['until']??null,$q['route']??null,
            $q['server']??null,$q['plan']??null,$q['audience']??null),
        'dispatch'=>achbotAdReport($db,$id),
        'rule'=>growthOpTx($db,function()use($db,$ctx,$id,$now,$q){
            $state=growthOpReadback($db,$ctx,['kind'=>'rule','id'=>$id],'broadcast',$now);
            if (!$state['present']) throw new DomainException('operation_target_missing');
            $rows=achbotBroadcastQuery($db,'SELECT id,occurrence_at,state,delivery_purpose,type,button_definition,tracking_seconds,attribution_seconds,audience_frozen_at,history_summary IS NOT NULL AS history_compacted FROM send_list WHERE automation_id=? AND id>? AND state IN (1,2,3,4) AND NOT '.achbotBroadcastDiscardedDraftSql().' ORDER BY id LIMIT 21',
                [$id,$q['after']??0])->fetch_all(MYSQLI_ASSOC);
            $more=count($rows)>20;if ($more) array_pop($rows);
            foreach ($rows as &$r) {
                $r['outcome']=achbotBroadcastOutcomeCounts($db,(int)$r['id']);
                $r['attribution_windows']=achbotAdDispatchWindows($r);
                $r['history_compacted']=(bool)$r['history_compacted'];
                unset($r['button_definition'],$r['type']);
            }
            unset($r);
            return $state+['occurrences'=>$rows,'next_after'=>$more?(int)end($rows)['id']:null];
        }),
        default=>throw new RuntimeException('operation_report_kind_invalid')
    };
}

$stage='operation_source';$db=null;$crm=null;
try {
    $ctx=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
    $ctx['source_id']=growthSourceId($ctx['registration']);
    require_once getcwd().'/src/Finance/PromotionDrafts.php';
    require_once getcwd().'/src/Finance/Discounts.php';
    require_once getcwd().'/src/Finance/PromotionReports.php';
    require_once getcwd().'/src/Broadcast/WorkingDraft.php';
    require_once getcwd().'/src/Broadcast/Content.php';
    require_once getcwd().'/src/Broadcast/AdvertisingReports.php';
    // Native campaigns can lazy-load their linked-stage owner while a
    // plan prepares several intents in one process. Load that same owner
    // for standalone operations too, so the existing source fingerprint
    // does not depend on which earlier plan step ran in this process.
    // Older compatible sources do not contain this optional owner.
    $stageOwner=getcwd().'/src/Broadcast/CampaignStages.php';
    if (is_file($stageOwner)) require_once $stageOwner;
    foreach (['TrialOffers','TrialOfferPreview','TrialOfferReports'] as $file) {
        $path=getcwd().'/src/Purchase/'.$file.'.php';
        if (is_file($path)) require_once $path;
    }
    $q=$ctx['query'];
    // Like the registered pilot reader, establish the source installation
    // context for Native-owned retained delivery evidence. Keep the configured
    // CRM source connection authoritative; no private values cross the result.
    if (!($ctx['durable']??false)&&$q['operation']==='report' && in_array($q['kind'],['promotion','dispatch'],true) &&
        is_file(getcwd().'/baseInfo.php')) require getcwd().'/baseInfo.php';
    $db=growthConnect($ctx['registration']['source']);

    if (($q['mode']??$q['kind']??$q['draft']['mode']??null)==='trial' && growthTrialSupport($db)!=='supported')
        throw new DomainException('trial_offers_unavailable');
    $now=time();$actor=null;$primary=null;$owner=null;
    if (($ctx['durable']??false)||growthOperationCapability($q)==='coordinate') {
        $stage='operation_authority';
        $actor=$ctx['actor']['actor'];$primary=$ctx['actor']['primary'];
        $owner=growthOpTx($db,fn()=>achbotPromotionDraftActor($db,$actor,$primary,false));
    }
    $stage='operation_'.(($ctx['durable']??false)?'intent_'.$q['action']:$q['operation']);
    $result=($ctx['durable']??false)?growthIntentDispatch($crm=growthConnect($ctx['analytics']),$db,$ctx,$q,$owner,$now):match($q['operation']) {
        'prepare'=>growthOpTx($db,function()use($db,$actor,$primary,$q,$now) {
            if (isset($q['saved_key'])) {
                $row=achbotPromotionDraftRead($db,$actor,$primary,$q['saved_key']);
                if ($row===null||$row['state']!=='open') throw new DomainException('promotion_draft_missing');
                return growthOpPreparedResult($db,['draft'=>$row['draft'],'saved_key'=>$row['draft_key'],'saved_revision'=>$row['revision']]);
            }
            if (!empty($q['copy'])) return growthOpPreparedResult($db,growthOpPrepareCopy($db,$q['mode'],$q['id'],$now,$q['stage_keys']??null));
            return growthOpPreparedResult($db,['draft'=>growthOpPrepare($db,growthOpMode($q['mode']??null),$q['id']??null,$now,$q['stage_only']??false)]);
        }),
        'list'=>['ok'=>true,'list'=>growthOpTx($db,fn()=>growthOpList($db,$ctx,$q,$now))],
        'capabilities'=>['ok'=>true,'source_features'=>growthOpTx($db,fn()=>growthOpSourceFeatures($db)),
            'source_contracts'=>growthOpCommercialSourceContracts($db)],
        'detail'=>['ok'=>true,'detail'=>growthOpTx($db,fn()=>growthOpDetail($db,$ctx,$q,$now))],
        'report'=>['ok'=>true,'report'=>growthOpReport($db,$ctx,$q,$now)],
        'preview'=>['ok'=>true,'preview'=>growthOpTx($db,fn()=>growthOpPreview($db,$ctx,growthOpWorking($db,$ctx,$q,$owner),$owner,$now,growthPlanningPolicy($ctx)))],
        'execute'=>growthCompatibilityRun($crm=growthConnect($ctx['analytics']),$db,$ctx,$q,$owner,$now),
        'select'=>(function()use($ctx,$q){
            $r=growthSelectionRead($ctx,$q['selection']);return ['ok'=>true,'selection'=>$r['handle'],'summary'=>$r['summary']];
        })(),
        'transition'=>growthCompatibilityRun($crm=growthConnect($ctx['analytics']),$db,$ctx,$q,$owner,$now),
        'registry'=>($q['action']==='list')?growthRegistryList($crm=growthConnect($ctx['analytics']),$ctx,$q):
            growthCompatibilityRun($crm=growthConnect($ctx['analytics']),$db,$ctx,$q,$owner,$now),
        'allocation'=>growthCompatibilityRun($crm=growthConnect($ctx['analytics']),$db,$ctx,$q,$owner,$now),
        'history'=>growthOpHistory($crm=growthConnect($ctx['analytics']),$ctx,$q,$owner),
        'recover','retry'=>growthCompatibilityRun($crm=growthConnect($ctx['analytics']),$db,$ctx,$q,$owner,$now),
        default=>throw new RuntimeException('operation_unknown')
    };
} catch (Throwable $e) {$result=['ok'=>false,'error'=>growthOpError($e,$stage)];}
finally {if ($crm!==null) $crm->close();if ($db!==null) $db->close();}
echo growthJson($result).PHP_EOL;
