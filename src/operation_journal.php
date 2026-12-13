<?php
declare(strict_types=1);

// Common CRM-owned journal and transaction primitives, independent of Native.
require_once __DIR__.'/runtime.php';
require_once __DIR__.'/durable_intents.php';

function growthOpTx(mysqli $db,callable $fn,bool $read=true): mixed {
    if ($read) {
        $db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $db->begin_transaction(MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
    } else $db->begin_transaction();
    try {$result=$fn();if (!$db->commit()) throw new RuntimeException('operation_commit_unconfirmed');return $result;}
    catch (Throwable $e) {try {$db->rollback();} catch (Throwable) {}throw $e;}
}

function growthOpRecord(mysqli $crm,string $id,bool $locked=false): ?array {
    $s=growthStatement($crm,'SELECT * FROM growth_operation WHERE operation_id=?'.($locked?' FOR UPDATE':''),'s',[$id]);
    try {return $s->get_result()->fetch_assoc();} finally {$s->close();}
}
function growthOpLease(mysqli $crm,string $id,callable $fn): mixed {
    $lease='crm_op:'.$id;
    $stmt=growthStatement($crm,'SELECT GET_LOCK(?,0) AS acquired','s',[$lease]);
    try {$acquired=$stmt->get_result()->fetch_assoc()['acquired'];} finally {$stmt->close();}
    if ((int)$acquired!==1) throw new DomainException('operation_in_progress');
    try {return $fn();}
    finally {try {growthStatement($crm,'SELECT RELEASE_LOCK(?)','s',[$lease])->close();} catch (Throwable) {}}
}

function growthPlanStepOwner(mysqli $crm,string $id): ?string {
    $s=growthStatement($crm,'SELECT plan_id FROM growth_operation_plan_step WHERE operation_id=?','s',[$id]);
    try {return $s->get_result()->fetch_assoc()['plan_id']??null;} finally {$s->close();}
}
function growthPlanCheckNewOperation(mysqli $crm,array $ctx,string $id): void {
    $plan=growthPlanStepOwner($crm,$id);
    if ($plan!==null&&($ctx['_plan_id']??null)!==$plan) throw new DomainException('operation_reserved_by_plan');
}
function growthIntentRevision(array $row,?string $approval): string {
    return hash('sha256',growthJson([$row['operation_id'],$row['source_id'],$row['instance_key'],
        $row['actor_id']===null?null:(int)$row['actor_id'],$row['actor_row_id']===null?null:(int)$row['actor_row_id'],$row['request_sha256'],$approval]));
}
function growthIntentActor(array $ctx): string {
    if (($ctx['principal']['transport']??null)==='trusted_local') return growthJson(['authority'=>'trusted_local','transport'=>'cli']);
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
function growthJournalWritePreview(mysqli $crm,array $row,?array $preview,?string $approval,?array $error): void {
    growthStatement($crm,'UPDATE growth_operation SET intent_state=?,intent_revision=?,approval_sha256=?,intent_preview=?,
        intent_error=?,intent_updated_at=UTC_TIMESTAMP(6) WHERE operation_id=?','ssssss',[
        $approval===null?'prepared':'ready',growthIntentRevision($row,$approval),$approval,
        $preview===null?null:growthJson($preview),$error===null?null:growthJson($error),$row['operation_id']])->close();
}

/** The caller holds the operation ID lease and has checked current authority. */
function growthJournalInsert(mysqli $crm,array $identity,array $description,string $requestJson,array $actor,?array $preview=null): void {
    [$domain,$mode,$action,$kind,$recordKey]=$description;
    $approval=$preview['approval']??null;
    growthStatement($crm,'INSERT INTO growth_operation(operation_id,instance_key,source_id,actor_id,actor_row_id,
        domain,record_key,mode,operation_action,result_kind,request_sha256,preview_evidence,intent_state,intent_revision,
        intent_payload,prepared_by,intent_updated_at,approval_sha256,intent_preview)
        VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP(6),?,?)',
        'sssiisssssssssssss',[$identity['operation_id'],$identity['instance_key'],$identity['source_id'],$identity['actor_id'],$identity['actor_row_id'],$domain,$recordKey,
        $mode,$action,$kind,$identity['request_sha256'],'{}',$approval===null?'prepared':'ready',growthIntentRevision($identity,$approval),
        $requestJson,growthJson($actor),$approval,$preview===null?null:growthJson($preview)])->close();
}
