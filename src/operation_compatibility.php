<?php
declare(strict_types=1);

/** Compatibility entry point, not a second mutation engine. Old callers
 * submit the full already-reviewed request; keep their response envelope.
 * Historical receipts without a retained intent remain historical. */
function growthCompatibilityOrigin(array $row): bool {
    return growthIntentExplicit($row)&&
        (json_decode($row['prepared_by']??'{}',true,512,JSON_THROW_ON_ERROR)['entry']??null)==='campaign_operations';
}
function growthCompatibilityPreviewRequest(array $ctx,array $q): array {
    $raw=$ctx['request_json']??null;
    if (!is_string($raw)) throw new RuntimeException('operation_input_required');
    $request=json_decode($raw,false,512,JSON_THROW_ON_ERROR);
    if (!$request instanceof stdClass) throw new RuntimeException('operation_input_invalid');
    unset($request->approval);
    if ($q['operation']==='execute') $request->operation='preview';
    else $request->action='preview';
    $prepared=growthIntentInput(growthJson((object)['action'=>'prepare','request'=>$request]));
    if ($prepared['operation_id']!==$q['operation_id']||
        !hash_equals(growthIntentDigest($prepared['request']),
            $q['operation']==='execute'?growthOpRequestDigest($q):growthCrmDigest($q)))
        throw new DomainException('operation_identity_conflict');
    return $prepared;
}
function growthCompatibilityOutcome(array $result): array {
    if (isset($result['outcome'])) return $result['outcome'];
    $intent=$result['intent'];
    return ['ok'=>false,'operation_id'=>$intent['operation_id'],'state'=>$intent['state'],
        'retry_available'=>false,'error'=>$intent['last_error']??['stage'=>'operation_intent','code'=>'intent_not_admitted']];
}
function growthCompatibilityRun(mysqli $crm,mysqli $db,array $ctx,array $q,int $owner,int $now): array {
    $id=$q['operation_id'];
    $isPreview=($q['action']??null)==='preview';
    $recovery=in_array($q['operation'],['recover','retry'],true);
    return growthOpLease($crm,$id,function()use($crm,$db,$ctx,$q,$owner,$now,$id,$isPreview,$recovery) {
        $row=growthOpRecord($crm,$id);
        if ($row!==null) {
            growthOpRecordOwner($row,$ctx,$owner);
            if (growthIntentExplicit($row)&&!growthCompatibilityOrigin($row))
                throw new DomainException('intent_use_operations_command');
        }
        if ($isPreview) {
            // Preserve read-only preview semantics. For a pending compatible
            // row, previews do not replace its stored approved request.
            if ($row!==null&&growthCompatibilityOrigin($row)) $ctx['_durable_intent']=$id;
            return growthIntentCall($crm,$db,$ctx,$q,$owner,$now,false);
        }
        if ($row!==null&&!growthIntentExplicit($row)) {
            // Pre-upgrade rows may lack the exact original input and actor
            // evidence. Preserve their original recovery semantics.
            if ($recovery) return growthOpRecoverOrRetry($crm,$db,$ctx,$q,$owner,$now);
            return match($q['operation']) {
                'execute'=>growthOpExecute($crm,$db,$ctx,$q,$owner,$now),
                'transition'=>growthTransitionRun($crm,$db,$ctx,$q,$owner,$now),
                'registry','allocation'=>growthCrmRecordRun($crm,$db,$ctx,$q,$owner)
            };
        }
        if ($recovery&&$row===null) throw new DomainException('operation_not_found');
        if (!$recovery) {
            $prepared=growthCompatibilityPreviewRequest($ctx,$q);
            if ($row!==null) {
                if (!hash_equals($row['request_sha256'],growthIntentDigest($prepared['request'])))
                    throw new DomainException('operation_identity_conflict');
                if ($row['intent_state']==='cancelled') throw new DomainException('intent_cancelled');
                if ($row['approval_sha256']!==null&&!hash_equals($row['approval_sha256'],$q['approval']))
                    throw new DomainException('operation_identity_conflict');
            } else {
                growthPlanCheckNewOperation($crm,$ctx,$id);
                $preview=growthIntentCall($crm,$db,$ctx,$prepared['request'],$owner,$now,false)['preview'];
                if (!is_string($preview['approval']??null)||!hash_equals($preview['approval'],$q['approval']))
                    throw new DomainException('operation_preview_stale');
                // A stale or malformed direct request still has no journal
                // side effect. The exact approved one persists before effects.
                $row=growthIntentInsert($crm,$ctx,$prepared,$owner,$preview);
            }
        }
        if ($row['result']!==null) {
            // A known CRM receipt is immutable; Native readback may change.
            // Preserve the historical response without a new execution attempt.
            if ($row['domain']==='crm') return growthCrmRecordResult($row);
            $ctx['_durable_intent']=$id;
            return growthOpRecoverOrRetry($crm,$db,$ctx,['operation'=>'recover','operation_id'=>$id],$owner,$now);
        }
        if ($row['intent_state']==='cancelled') throw new DomainException('intent_cancelled');
        if (growthIntentPending($row)) {
            if ($recovery&&$q['operation']==='recover')
                return growthCompatibilityOutcome(['intent'=>growthIntentView($crm,$row,false)]);
            // Resume the exact previous authorization; no silent acceptance
            // of a new approval or a second required human approval.
            $approval=$q['approval']??$row['approval_sha256'];
            if ($row['intent_state']!=='ready') {
                $ctx['_durable_intent']=$id;
                $preview=growthIntentCall($crm,$db,$ctx,growthIntentStoredRequest($row),$owner,$now,false)['preview'];
                if (!is_string($approval)||!is_string($preview['approval']??null)||!hash_equals($approval,$preview['approval']))
                    throw new DomainException('operation_preview_stale');
                growthIntentStorePreview($crm,$ctx,$row,$owner,$preview,$approval,null);
                $row=growthIntentRow($crm,$ctx,$id,$owner);
            }
            return growthCompatibilityOutcome(growthIntentDispatch($crm,$db,$ctx,
                ['action'=>'execute','operation_id'=>$id,'revision'=>$row['intent_revision'],'approval'=>$row['approval_sha256']],$owner,$now));
        }
        $retry=(!$recovery||$q['operation']==='retry')&&$row['domain']==='native'&&$row['result_kind']!=='transition'&&
            $row['operation_action']!=='save'&&$row['request_payload']!==null;
        $intent=['action'=>$retry?'retry':'reconcile','operation_id'=>$id];
        if ($retry) $intent+=['revision'=>$row['intent_revision'],'approval'=>$row['approval_sha256']];
        return growthCompatibilityOutcome(growthIntentDispatch($crm,$db,$ctx,$intent,$owner,$now));
    });
}
