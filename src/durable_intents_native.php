<?php
declare(strict_types=1);

// Invoked only inside the existing authenticated Native child; all domain
// previews, commits, transactions and receipts remain in their current owners.
function growthIntentDigest(array $request): string {
    return $request['operation']==='preview'?growthOpRequestDigest($request):growthCrmDigest($request);
}
function growthIntentRevision(array $row,?string $approval): string {
    return hash('sha256',growthJson([$row['operation_id'],$row['source_id'],$row['instance_key'],
        (int)$row['actor_id'],(int)$row['actor_row_id'],$row['request_sha256'],$approval]));
}
function growthIntentDescription(array $request): array {
    if ($request['operation']==='preview') {
        $mode=growthOpMode($request['draft']['mode']??null);
        $action=$request['action'];
        $kind=$action==='save'?'draft':match($mode) {
            'segment'=>'segment','broadcast'=>($request['draft']['schedule']??null)===null?'dispatch':'rule',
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
function growthIntentActor(array $ctx): string {
    return growthJson(['principal'=>$ctx['principal']['name']??null,'transport'=>$ctx['principal']['transport']??null,
        'native_actor'=>$ctx['actor']['actor'],'native_primary'=>$ctx['actor']['primary']]);
}
function growthIntentState(mysqli $crm,array $row,bool $observeLease=true): string {
    if ($row['result']!==null) return $row['domain']==='crm'?'crm_committed':'native_committed';
    if (!growthIntentExplicit($row)) return 'uncertain';
    if ($row['intent_state']!=='admitted') return $row['intent_state'];
    if ($observeLease) {
        $s=growthStatement($crm,'SELECT IS_USED_LOCK(?) AS holder','s',['crm_op:'.$row['operation_id']]);
        try {$holder=$s->get_result()->fetch_assoc()['holder'];} finally {$s->close();}
        if ($holder!==null) return 'running';
    }
    return 'uncertain';
}
function growthIntentView(mysqli $crm,array $row,bool $observeLease=true): array {
    $decode=static fn($v)=>$v===null?null:json_decode($v,false,512,JSON_THROW_ON_ERROR);
    $state=growthIntentState($crm,$row,$observeLease);
    $actions=match($state) {
        'prepared','review_required','failed'=>['preview','cancel'],
        'ready'=>['preview','execute','cancel'],
        'uncertain'=>['reconcile'],
        'native_committed'=>['reconcile'],
        default=>[]
    };
    if ($state==='uncertain'&&$row['domain']==='native'&&$row['result_kind']!=='transition'&&
        $row['operation_action']!=='save'&&$row['request_payload']!==null&&growthIntentExplicit($row))
        $actions[]='retry';
    return ['operation_id'=>$row['operation_id'],'plan_id'=>growthPlanStepOwner($crm,$row['operation_id']),'instance'=>$row['instance_key'],'source_id'=>$row['source_id'],
        'state'=>$state,'revision'=>$row['intent_revision']??null,'approval'=>$row['approval_sha256'],
        'domain'=>$row['domain'],'mode'=>$row['mode'],'operation_action'=>$row['operation_action'],
        'request_sha256'=>$row['request_sha256'],'request'=>$decode($row['intent_payload']??null),
        'preview'=>$decode($row['intent_preview']??null),'last_error'=>$decode($row['intent_error']??null),
        'prepared_by'=>$decode($row['prepared_by']??null),'executed_by'=>$decode($row['executed_by']??null),
        'created_at'=>$row['created_at'],'updated_at'=>$row['intent_updated_at']??$row['completed_at']??$row['created_at'],
        'completed_at'=>$row['completed_at'],'receipt'=>$decode($row['result']),'first_readback'=>$decode($row['first_readback']),
        'attempt_evidence'=>$decode($row['preview_evidence']),'attempts'=>growthIntentAttempts($crm,$row['operation_id']),'available_actions'=>$actions,
        'launch_authorized'=>false];
}
function growthIntentAttempts(mysqli $crm,string $id): array {
    $s=growthStatement($crm,'SELECT attempt_id,action,intent_revision,approval_sha256,actor,started_at,finished_at,outcome
        FROM growth_operation_attempt WHERE operation_id=? ORDER BY attempt_id','s',[$id]);
    try {$rows=$s->get_result()->fetch_all(MYSQLI_ASSOC);} finally {$s->close();}
    foreach ($rows as &$row) {
        $row['actor']=json_decode($row['actor'],false,512,JSON_THROW_ON_ERROR);
        $row['outcome']=$row['outcome']===null?null:json_decode($row['outcome'],false,512,JSON_THROW_ON_ERROR);
    }
    unset($row);
    return $rows;
}
function growthIntentAttemptStart(mysqli $crm,array $ctx,array $row,string $action): string {
    growthStatement($crm,'INSERT INTO growth_operation_attempt(operation_id,action,intent_revision,approval_sha256,actor)
        VALUES(?,?,?,?,?)','sssss',[$row['operation_id'],$action,$row['intent_revision'],$row['approval_sha256'],growthIntentActor($ctx)])->close();
    return (string)$crm->insert_id;
}
function growthIntentAttemptFinish(mysqli $crm,string $attempt,array $row,array $result): void {
    $outcome=['ok'=>$result['ok'],'state'=>growthIntentState($crm,$row,false),
        'error'=>$result['error']??$result['attempt_error']??$result['readback_error']??null,
        'receipt_present'=>$row['result']!==null];
    growthStatement($crm,'UPDATE growth_operation_attempt SET finished_at=UTC_TIMESTAMP(6),outcome=? WHERE attempt_id=? AND finished_at IS NULL',
        'ss',[growthJson($outcome),$attempt])->close();
}
function growthIntentRow(mysqli $crm,array $ctx,string $id,int $owner): array {
    $row=growthOpRecord($crm,$id);
    if ($row===null) throw new DomainException('operation_not_found');
    growthOpRecordOwner($row,$ctx,$owner);
    return $row;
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
            growthOpWorking($ctx,$request,$owner),$owner,$now,growthPlanningPolicy($ctx)))],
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
    growthStatement($crm,'UPDATE growth_operation SET intent_state=?,intent_revision=?,approval_sha256=?,intent_preview=?,
        intent_error=?,intent_updated_at=UTC_TIMESTAMP(6) WHERE operation_id=?','ssssss',[
        $approval===null?'prepared':'ready',growthIntentRevision($row,$approval),$approval,
        $preview===null?null:growthJson($preview),$error===null?null:growthJson($error),$row['operation_id']])->close();
    return growthIntentView($crm,growthIntentRow($crm,$ctx,$row['operation_id'],$owner),false);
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
    // Do not load large intent/receipt payloads for an inbox list.
    $s=growthStatement($crm,'SELECT operation_id,instance_key,source_id,actor_id,actor_row_id,domain,mode,operation_action,
        result_kind,intent_state,intent_revision,created_at,intent_updated_at,completed_at,
        result IS NOT NULL AS committed FROM growth_operation WHERE '.$where.' ORDER BY created_at DESC,operation_id DESC LIMIT ?',
        $types.'i',[...$params,$take]);
    try {$rows=$s->get_result()->fetch_all(MYSQLI_ASSOC);} finally {$s->close();}
    $more=count($rows)>$limit;if ($more) array_pop($rows);
    $items=[];
    foreach ($rows as $r) {
        $r['result']=$r['committed']?'{}':null;
        $items[]=array_intersect_key($r,array_flip(['operation_id','mode','operation_action','domain','intent_revision','created_at',
            'intent_updated_at','completed_at']))+['state'=>growthIntentState($crm,$r),'instance'=>$r['instance_key']];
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
    $approval=$preview['approval']??null;
    $actor=json_decode(growthIntentActor($ctx),true,512,JSON_THROW_ON_ERROR);
    if ($preview!==null) $actor['entry']='campaign_operations';
    growthStatement($crm,'INSERT INTO growth_operation(operation_id,instance_key,source_id,actor_id,actor_row_id,
        domain,record_key,mode,operation_action,result_kind,request_sha256,preview_evidence,intent_state,intent_revision,
        intent_payload,prepared_by,intent_updated_at,approval_sha256,intent_preview)
        VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP(6),?,?)',
        'sssiisssssssssssss',[$id,$ctx['instance'],$ctx['source_id'],$ctx['actor']['actor'],$owner,$domain,$recordKey,
        $mode,$action,$kind,$digest,'{}',$approval===null?'prepared':'ready',growthIntentRevision($identity,$approval),
        $q['request_json'],growthJson($actor),$approval,$preview===null?null:growthJson($preview)])->close();
    return growthIntentRow($crm,$ctx,$id,$owner);
}
function growthIntentDispatch(mysqli $crm,mysqli $db,array $ctx,array $q,int $owner,int $now): array {
    if (str_starts_with($q['action'],'plan_')) return growthPlanDispatch($crm,$db,$ctx,$q,$owner,$now);
    if ($q['action']==='list') return growthIntentList($crm,$ctx,$q,$owner);
    $id=$q['operation_id'];$ctx['_durable_intent']=$id;
    if ($q['action']==='inspect') return ['ok'=>true,'intent'=>growthIntentView($crm,growthIntentRow($crm,$ctx,$id,$owner))];
    return growthOpLease($crm,$id,function()use($crm,$db,$ctx,$q,$id,$owner,$now) {
        if ($q['action']==='prepare') {
            $request=$q['request'];$digest=growthIntentDigest($request);
            $row=growthOpRecord($crm,$id);
            if ($row!==null) {
                growthOpRecordOwner($row,$ctx,$owner);
                if (!growthIntentExplicit($row)||!hash_equals($row['request_sha256'],$digest))
                    throw new DomainException('operation_identity_conflict');
                return ['ok'=>true,'intent'=>growthIntentView($crm,$row,false)];
            }
            $row=growthIntentInsert($crm,$ctx,$q,$owner);
            return ['ok'=>true,'intent'=>growthIntentPreview($crm,$db,$ctx,$row,$owner,$now)];
        }
        $row=growthIntentRow($crm,$ctx,$id,$owner);
        if ($q['action']==='reconcile') {
            if (growthIntentPending($row)) return ['ok'=>true,'intent'=>growthIntentView($crm,$row,false)];
            $attempt=growthIntentAttemptStart($crm,$ctx,$row,'reconcile');
            try {$result=growthOpRecoverOrRetry($crm,$db,$ctx,['operation'=>'recover','operation_id'=>$id],$owner,$now);}
            catch (Throwable $e) {$result=['ok'=>false,'error'=>growthOpError($e,'intent_reconcile')];}
            $latest=growthIntentRow($crm,$ctx,$id,$owner);
            growthIntentAttemptFinish($crm,$attempt,$latest,$result);
            return ['ok'=>$result['ok'],'intent'=>growthIntentView($crm,$latest,false),'outcome'=>$result];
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
            return ['ok'=>true,'intent'=>growthIntentView($crm,growthIntentRow($crm,$ctx,$id,$owner),false)];
        }
        if (!is_string($row['approval_sha256'])||!hash_equals($row['approval_sha256'],$q['approval']))
            throw new DomainException('intent_approval_conflict');
        if ($row['intent_state']==='cancelled') throw new DomainException('intent_cancelled');
        if ($row['result']!==null) {
            // A duplicate execute acknowledges the existing receipt, never
            // repeats a committed mutation or changes executor evidence.
            return ['ok'=>true,'intent'=>growthIntentView($crm,$row,false)];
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
        return ['ok'=>$result['ok'],'intent'=>growthIntentView($crm,$latest,false),'outcome'=>$result];
    });
}
