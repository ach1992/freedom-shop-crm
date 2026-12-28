<?php
declare(strict_types=1);

// Invoked only inside the existing authenticated Native child; all domain
// previews, commits, transactions and receipts remain in their current owners.
function growthIntentDigest(array $request): string {
    return $request['operation']==='preview'?growthOpRequestDigest($request):growthCrmDigest($request);
}
function growthIntentDescription(array $request): array {
    if ($request['operation']==='preview') {
        $mode=growthOpMode($request['draft']['mode']??null);
        $action=$request['action'];
        $kind=$action==='save'?'draft':match($mode) {
            'trial'=>'trial','segment'=>'segment','broadcast'=>($request['draft']['schedule']??null)===null?'dispatch':'rule',
            default=>'promotion'
        };
        return ['native',$mode,$action,$kind,null];
    }
    if ($request['operation']==='transition') return ['native',$request['mode'],'transition','transition',null];
    $mode=$request['operation']==='allocation'?'reservation':$request['kind'];
    $action=$request['operation']==='allocation'?'upsert':$request['change'];
    $record=$request['operation']==='allocation'?$request['campaign_id']:$request['record_id'];
    return ['crm',$mode,$action,$mode,hash('sha256',$record)];
}
function growthIntentRow(mysqli $crm,array $ctx,string $id,int $owner): array {
    $row=growthOpRecord($crm,$id);
    if ($row===null) throw new DomainException('operation_not_found');
    growthOpRecordOwner($row,$ctx,$owner);
    return $row;
}
/** Available actions reflect the same receipt admission check used by
 * execution. This observation is advisory; admission rechecks it. */
function growthIntentScopedView(mysqli $crm,array $ctx,array $row,int $owner,bool $observeLease=true): array {
    $intent=growthIntentView($crm,$row,$observeLease);
    if ($intent['plan_id']!==null&&array_intersect($intent['available_actions'],['execute','retry'])) {
        try {growthPlanCheckExecution($crm,$ctx,$row,$owner);}
        catch(Throwable $e) {
            return growthPlanDependencyView($intent,growthOpError($e,'plan_resolution'));
        }
    }
    return $intent;
}
function growthIntentStoredRequest(array $row): array {
    if ($row['intent_payload']===null) throw new DomainException('intent_request_unavailable');
    // The original typed JSON shape is retained, including empty objects.
    $request=growthOperationInput($row['intent_payload']);
    if (!growthIntentIsPreview($request)||$request['operation_id']!==$row['operation_id']||
        !hash_equals($row['request_sha256'],growthIntentDigest($request)))
        throw new RuntimeException('intent_identity_unconfirmed');
    return $request;
}
function growthIntentCall(mysqli $crm,mysqli $db,array $ctx,array $request,int $owner,int $now,bool $execute,?string $approval=null): array {
    if ($execute) {
        if ($request['operation']==='preview') $request['operation']='execute';
        else $request['action']='execute';
        $request['approval']=$approval;
    }
    return match($request['operation']) {
        'preview'=>['ok'=>true,'preview'=>growthOpTx($db,fn()=>growthOpPreview($db,$ctx,
            growthOpWorking($db,$ctx,$request,$owner),$owner,$now,growthPlanningPolicy($ctx)))],
        'execute'=>growthOpExecute($crm,$db,$ctx,$request,$owner,$now),
        'transition'=>growthTransitionRun($crm,$db,$ctx,$request,$owner,$now),
        'registry','allocation'=>growthCrmRecordRun($crm,$db,$ctx,$request,$owner),
        default=>throw new RuntimeException('intent_request_invalid')
    };
}
function growthIntentPreview(mysqli $crm,mysqli $db,array $ctx,array $row,int $owner,int $now): array {
    $request=growthIntentStoredRequest($row);
    $approval=null;$preview=null;$error=null;
    try {
        $result=growthIntentCall($crm,$db,$ctx,$request,$owner,$now,false);
        $preview=$result['preview']??null;$approval=$preview['approval']??null;
        if (!$result['ok']||!is_string($approval)||!preg_match('/^[a-f0-9]{64}$/D',$approval)) {
            $approval=null;$error=$result['error']??['stage'=>'intent_preview','code'=>'intent_preview_unavailable'];
        }
    } catch (Throwable $e) {$error=growthOpError($e,'intent_preview');}
    return growthIntentStorePreview($crm,$ctx,$row,$owner,$preview,$approval,$error);
}
function growthIntentStorePreview(mysqli $crm,array $ctx,array $row,int $owner,?array $preview,?string $approval,?array $error): array {
    growthJournalWritePreview($crm,$row,$preview,$approval,$error);
    return growthIntentScopedView($crm,$ctx,growthIntentRow($crm,$ctx,$row['operation_id'],$owner),$owner,false);
}
function growthIntentList(mysqli $crm,array $ctx,array $q,int $owner): array {
    $limit=$q['limit']??20;$take=$limit===PHP_INT_MAX?$limit:$limit+1;
    $where='instance_key=? AND source_id=? AND actor_id=? AND actor_row_id=?';
    $types='ssii';$params=[$ctx['instance'],$ctx['source_id'],$ctx['actor']['actor'],$owner];
    if (isset($q['after_operation_id'])) {
        $cursor=growthIntentRow($crm,$ctx,$q['after_operation_id'],$owner);
        $where.=' AND (created_at<? OR (created_at=? AND operation_id<?))';
        $types.='sss';array_push($params,$cursor['created_at'],$cursor['created_at'],$cursor['operation_id']);
    }
    $title="COALESCE(NULLIF(JSON_UNQUOTE(JSON_EXTRACT(intent_payload,'$.draft.title')),'null'),
        NULLIF(JSON_UNQUOTE(JSON_EXTRACT(intent_payload,'$.record_id')),'null'),
        NULLIF(JSON_UNQUOTE(JSON_EXTRACT(intent_payload,'$.proposal_id')),'null'),CONVERT(CONCAT(mode,' ',operation_action) USING utf8mb4))";
    if (isset($q['search'])) {
        $where.=" AND (LOCATE(BINARY ?,operation_id)>0 OR LOCATE(?,LOWER(".$title."))>0)";
        $types.='ss';array_push($params,$q['search'],strtolower($q['search']));
    }
    if (isset($q['mode'])) {$where.=' AND mode=?';$types.='s';$params[]=$q['mode'];}
    if (!empty($q['states'])) {
        $state="CASE WHEN result IS NOT NULL THEN IF(domain='crm','crm_committed','native_committed')
            WHEN intent_state IS NULL THEN 'uncertain'
            WHEN intent_state='admitted' THEN IF(IS_USED_LOCK(CONCAT('crm_op:',operation_id)) IS NULL,'uncertain','running')
            ELSE intent_state END";
        $where.=' AND ('.$state.') IN ('.implode(',',array_fill(0,count($q['states']),'?')).')';
        $types.=str_repeat('s',count($q['states']));array_push($params,...$q['states']);
    }
    // Do not load large intent/receipt payloads for an inbox list.
    $s=growthStatement($crm,'SELECT operation_id,instance_key,source_id,actor_id,actor_row_id,domain,mode,operation_action,
        result_kind,intent_state,intent_revision,created_at,intent_updated_at,completed_at,
        result IS NOT NULL AS committed,'.$title.' AS title FROM growth_operation WHERE '.$where.' ORDER BY created_at DESC,operation_id DESC LIMIT ?',
        $types.'i',[...$params,$take]);
    try {$rows=$s->get_result()->fetch_all(MYSQLI_ASSOC);} finally {$s->close();}
    $more=count($rows)>$limit;if ($more) array_pop($rows);
    $items=[];
    foreach ($rows as $r) {
        $r['result']=$r['committed']?'{}':null;
        $items[]=array_intersect_key($r,array_flip(['operation_id','mode','operation_action','domain','intent_revision','created_at',
            'intent_updated_at','completed_at','title']))+['state'=>growthIntentState($crm,$r),'instance'=>$r['instance_key']];
    }
    return ['ok'=>true,'items'=>$items,'next_after_operation_id'=>$more?end($items)['operation_id']:null];
}
/** Caller holds the operation lease. The direct compatibility adapter
 * supplies a freshly validated exact approval; explicit prepare persists
 * first and computes its preview afterwards. Both use one journal row. */
function growthIntentInsert(mysqli $crm,array $ctx,array $q,int $owner,?array $preview=null): array {
    $id=$q['operation_id'];$request=$q['request'];$digest=growthIntentDigest($request);
    growthPlanCheckNewOperation($crm,$ctx,$id);
    [$domain,$mode,$action,$kind,$recordKey]=growthIntentDescription($request);
    $identity=['operation_id'=>$id,'instance_key'=>$ctx['instance'],'source_id'=>$ctx['source_id'],
        'actor_id'=>$ctx['actor']['actor'],'actor_row_id'=>$owner,'request_sha256'=>$digest];
    $actor=json_decode(growthIntentActor($ctx),true,512,JSON_THROW_ON_ERROR);
    if ($preview!==null) $actor['entry']='campaign_operations';
    growthJournalInsert($crm,$identity,[$domain,$mode,$action,$kind,$recordKey],$q['request_json'],$actor,$preview);
    return growthIntentRow($crm,$ctx,$id,$owner);
}
function growthIntentDispatch(mysqli $crm,mysqli $db,array $ctx,array $q,int $owner,int $now): array {
    if (str_starts_with($q['action'],'plan_')) return growthPlanDispatch($crm,$db,$ctx,$q,$owner,$now);
    if ($q['action']==='list') return growthIntentList($crm,$ctx,$q,$owner);
    $id=$q['operation_id'];$ctx['_durable_intent']=$id;
    if ($q['action']==='inspect') return ['ok'=>true,'intent'=>growthIntentScopedView($crm,$ctx,growthIntentRow($crm,$ctx,$id,$owner),$owner)];
    return growthOpLease($crm,$id,function()use($crm,$db,$ctx,$q,$id,$owner,$now) {
        if ($q['action']==='prepare') {
            $request=$q['request'];$digest=growthIntentDigest($request);
            $row=growthOpRecord($crm,$id);
            if ($row!==null) {
                growthOpRecordOwner($row,$ctx,$owner);
                if (!growthIntentExplicit($row)||!hash_equals($row['request_sha256'],$digest))
                    throw new DomainException('operation_identity_conflict');
                return ['ok'=>true,'intent'=>growthIntentScopedView($crm,$ctx,$row,$owner,false)];
            }
            $row=growthIntentInsert($crm,$ctx,$q,$owner);
            return ['ok'=>true,'intent'=>growthIntentPreview($crm,$db,$ctx,$row,$owner,$now)];
        }
        $row=growthIntentRow($crm,$ctx,$id,$owner);
        if ($q['action']==='reconcile') {
            if (growthIntentPending($row)) return ['ok'=>true,'intent'=>growthIntentScopedView($crm,$ctx,$row,$owner,false)];
            $attempt=growthIntentAttemptStart($crm,$ctx,$row,'reconcile');
            try {$result=growthOpRecoverOrRetry($crm,$db,$ctx,['operation'=>'recover','operation_id'=>$id],$owner,$now);}
            catch (Throwable $e) {$result=['ok'=>false,'error'=>growthOpError($e,'intent_reconcile')];}
            $latest=growthIntentRow($crm,$ctx,$id,$owner);
            growthIntentAttemptFinish($crm,$attempt,$latest,$result);
            return ['ok'=>$result['ok'],'intent'=>growthIntentScopedView($crm,$ctx,$latest,$owner,false),'outcome'=>$result];
        }
        if (!growthIntentExplicit($row)||!hash_equals($row['intent_revision'],$q['revision']))
            throw new DomainException('intent_revision_conflict');
        if ($q['action']==='preview') {
            if (!growthIntentPending($row)||$row['intent_state']==='cancelled') throw new DomainException('intent_not_editable');
            return ['ok'=>true,'intent'=>growthIntentPreview($crm,$db,$ctx,$row,$owner,$now)];
        }
        if ($q['action']==='cancel') {
            if (!growthIntentPending($row)) throw new DomainException('intent_already_admitted');
            if ($row['intent_state']!=='cancelled')
                growthStatement($crm,'UPDATE growth_operation SET intent_state=\'cancelled\',intent_updated_at=UTC_TIMESTAMP(6) WHERE operation_id=?','s',[$id])->close();
            return ['ok'=>true,'intent'=>growthIntentScopedView($crm,$ctx,growthIntentRow($crm,$ctx,$id,$owner),$owner,false)];
        }
        if (!is_string($row['approval_sha256'])||!hash_equals($row['approval_sha256'],$q['approval']))
            throw new DomainException('intent_approval_conflict');
        if ($row['intent_state']==='cancelled') throw new DomainException('intent_cancelled');
        if ($row['result']!==null) {
            // A duplicate execute acknowledges the existing receipt, never
            // repeats a committed mutation or changes executor evidence.
            return ['ok'=>true,'intent'=>growthIntentScopedView($crm,$ctx,$row,$owner,false)];
        }
        if ($q['action']==='execute'&&$row['intent_state']!=='ready')
            throw new DomainException($row['intent_state']==='admitted'?'intent_reconcile_required':'intent_preview_required');
        if ($q['action']==='retry'&&($row['intent_state']!=='admitted'||$row['domain']!=='native'||
            $row['result_kind']==='transition'||$row['operation_action']==='save'||$row['request_payload']===null))
            throw new DomainException('intent_retry_unavailable');
        growthPlanCheckExecution($crm,$ctx,$row,$owner);
        $attempt=growthIntentAttemptStart($crm,$ctx,$row,$q['action']);
        if ($q['action']==='execute') growthStatement($crm,'UPDATE growth_operation SET executed_by=?,intent_updated_at=UTC_TIMESTAMP(6) WHERE operation_id=?',
            'ss',[growthIntentActor($ctx),$id])->close();
        try {
            $result=$q['action']==='retry'?growthOpRecoverOrRetry($crm,$db,$ctx,['operation'=>'retry','operation_id'=>$id],$owner,$now):
                growthIntentCall($crm,$db,$ctx,growthIntentStoredRequest($row),$owner,$now,true,$q['approval']);
        } catch (Throwable $e) {$result=['ok'=>false,'error'=>growthOpError($e,'intent_execute')];}
        $latest=growthIntentRow($crm,$ctx,$id,$owner);
        $error=$result['ok']?null:($result['error']??$result['attempt_error']??$result['readback_error']??['stage'=>'intent_execute','code'=>'intent_outcome_unconfirmed']);
        // Before admission, a failed preview/transaction cannot have changed
        // a Native effect. After admission never assert failure or reopen it.
        $state=$latest['intent_state'];
        if (!$result['ok']&&growthIntentPending($latest))
            $state=in_array($error['code']??null,['operation_preview_stale','operation_target_changed','operation_actor_changed'],true)?'review_required':'failed';
        growthStatement($crm,'UPDATE growth_operation SET intent_state=?,intent_error=?,intent_updated_at=UTC_TIMESTAMP(6) WHERE operation_id=?',
            'sss',[$state,$error===null?null:growthJson($error),$id])->close();
        $latest=growthIntentRow($crm,$ctx,$id,$owner);
        growthIntentAttemptFinish($crm,$attempt,$latest,$result);
        return ['ok'=>$result['ok'],'intent'=>growthIntentScopedView($crm,$ctx,$latest,$owner,false),'outcome'=>$result];
    });
}
