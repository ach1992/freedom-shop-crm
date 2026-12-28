<?php
declare(strict_types=1);

/** CRM plan metadata. The existing operation journal alone owns previews,
 * revisions, effects, attempts and receipts. Continue materializes eligible
 * intents; it never executes them or infers approval. */
function growthPlanRow(mysqli $crm,array $ctx,string $id,int $owner,bool $required=true): ?array {
    $s=growthStatement($crm,'SELECT * FROM growth_operation_plan WHERE plan_id=?','s',[$id]);
    try {$row=$s->get_result()->fetch_assoc();} finally {$s->close();}
    if ($row===null) {
        if ($required) throw new DomainException('plan_not_found');
        return null;
    }
    growthOpRecordOwner($row,$ctx,$owner);return $row;
}
function growthPlanDefinitionFromRow(array $row): stdClass {
    $definition=json_decode($row['definition'],false,512,JSON_THROW_ON_ERROR);
    if (!$definition instanceof stdClass||!hash_equals($row['revision'],growthPlanDigest($definition)))
        throw new RuntimeException('plan_identity_unconfirmed');
    return $definition;
}
function growthPlanReserve(mysqli $crm,array $ctx,array $q,int $owner): array {
    $definition=json_decode($q['definition_json'],false,512,JSON_THROW_ON_ERROR);
    $revision=growthPlanDigest($definition);$id=$q['plan_id'];
    $row=growthPlanRow($crm,$ctx,$id,$owner,false);
    if ($row!==null) {
        // A replay of the original Prepare remains valid after supplying
        // missing inputs, without overwriting the newer definition.
        if (!hash_equals($row['initial_sha256'],$revision)) throw new DomainException('plan_identity_conflict');
        return $row;
    }
    $ids=array_map(static fn($step)=>$step->operation_id,$definition->steps);sort($ids,SORT_STRING);
    $held=[];
    try {
        // Share the same per-operation leases with direct writers so a
        // plan cannot reserve an ID already admitted by another caller.
        foreach ($ids as $stepId) {
            $s=growthStatement($crm,'SELECT GET_LOCK(?,0) AS acquired','s',['crm_op:'.$stepId]);
            try {$acquired=(int)$s->get_result()->fetch_assoc()['acquired'];} finally {$s->close();}
            if ($acquired!==1) throw new DomainException('operation_in_progress');
            $held[]=$stepId;
            if (growthOpRecord($crm,$stepId)!==null||growthPlanStepOwner($crm,$stepId)!==null)
                throw new DomainException('plan_step_identity_conflict');
        }
        growthOpTx($crm,function()use($crm,$ctx,$q,$owner,$id,$revision,$ids) {
            growthStatement($crm,'INSERT INTO growth_operation_plan(plan_id,instance_key,source_id,actor_id,actor_row_id,
                initial_sha256,revision,definition,prepared_by) VALUES(?,?,?,?,?,?,?,?,?)',
                'sssiissss',[$id,$ctx['instance'],$ctx['source_id'],$ctx['actor']['actor'],$owner,
                    $revision,$revision,$q['definition_json'],growthIntentActor($ctx)])->close();
            foreach ($ids as $stepId) growthStatement($crm,'INSERT INTO growth_operation_plan_step(operation_id,plan_id) VALUES(?,?)',
                'ss',[$stepId,$id])->close();
        },false);
    } finally {
        foreach ($held as $stepId) try {growthStatement($crm,'SELECT RELEASE_LOCK(?)','s',['crm_op:'.$stepId])->close();} catch(Throwable) {}
    }
    return growthPlanRow($crm,$ctx,$id,$owner);
}
/** Resolve a reference only from the recorded receipt of the actual
 * producer. A syntactically valid value from the wrong ID space, revision
 * or CRM record is not proof of the intended output. */
function growthPlanReceiptValue(array $row,string $kind,?string $draftMode=null): mixed {
    if ($row['result']===null) throw new DomainException('plan_dependency_unconfirmed');
    $receipt=json_decode($row['result'],true,512,JSON_THROW_ON_ERROR);
    if (in_array($kind,['proposal_record_id','reservation_record_id'],true)) {
        $expected=$kind==='proposal_record_id'?'proposal':'reservation';
        $value=$receipt['record_id']??null;
        if ($row['domain']==='crm'&&$row['mode']===$expected&&$row['result_kind']===$expected&&
            $row['operation_action']==='upsert'&&($receipt['kind']??null)===$expected&&
            ($receipt['change']??null)==='upsert'&&($receipt['source_id']??null)===$row['source_id']&&
            is_string($value)&&$value!==''&&$row['record_key']===hash('sha256',$value)) return $value;
    } elseif ($kind==='draft_key'||$kind==='draft_revision') {
        if ($row['domain']==='native'&&$row['operation_action']==='save'&&$row['result_kind']==='draft'&&
            ($draftMode===null||$row['mode']===$draftMode)&&($receipt['kind']??null)==='draft'&&
            growthIntentId($receipt['working_key']??null)&&growthIntentId($receipt['revision']??null)&&
            $receipt['working_key']===$row['working_key']&&$receipt['revision']===$row['working_revision'])
            return $receipt[$kind==='draft_key'?'working_key':'revision'];
    } else {
        $expected=match($kind) {
            'trial_id'=>['trial','trial'],
            'segment_id','segment_group'=>['segment','segment'],
            'campaign_id','gift_id','topup_id','reward_id'=>[substr($kind,0,-3),'promotion'],
            'commercial_rule_id'=>[['campaign','reward'],'promotion'],
            'dispatch_id'=>['broadcast','dispatch'],'rule_id'=>['broadcast','rule'],
            default=>throw new DomainException('plan_reference_type_invalid')
        };
        $value=$receipt['id']??null;
        if ($row['domain']==='native'&&in_array($row['mode'],(array)$expected[0],true)&&$row['result_kind']===$expected[1]&&
            in_array($row['operation_action'],['apply','activate'],true)&&($receipt['kind']??null)===$expected[1]&&
            growthIntentId($receipt['revision']??null)&&$receipt['revision']===$row['working_revision']&&
            is_int($value)&&$value>0) return $kind==='segment_group'?'seg_'.$value:$value;
    }
    throw new DomainException('plan_reference_type_mismatch');
}
/** Both preview materialization and execution use the same resolver.
 * Native draft keys/revisions must refer to the requested working mode.
 * Actual draft freshness and authority still belong to Native. */
function growthPlanResolveRequest(stdClass $step,array $records): array {
    $mode=($step->request->operation??null)==='preview'?($step->request->draft->mode??null):null;
    return growthPlanRequest($step,fn($from,$kind)=>growthPlanReceiptValue($records[$from],$kind,$mode));
}
/** Present the existing execution admission condition, without replacing
 * a retained intent state/attempt error or concealing a committed receipt. */
function growthPlanDependencyView(array $intent,?array $error): array {
    if ($error!==null&&array_intersect($intent['available_actions'],['execute','retry'])) {
        $intent['dependency_error']=$error;
        $intent['available_actions']=array_values(array_diff($intent['available_actions'],['execute','retry']));
    }
    return $intent;
}
function growthPlanInspect(mysqli $crm,mysqli $db,array $ctx,array $row,int $owner,int $now,bool $materialize=false): array {
    $definition=growthPlanDefinitionFromRow($row);$ctx['_plan_id']=$row['plan_id'];
    $steps=[];$records=[];$completed=0;
    foreach ($definition->steps as $step) {
        $id=$step->operation_id;
        if (growthPlanStepOwner($crm,$id)!==$row['plan_id']) throw new RuntimeException('plan_step_identity_unconfirmed');
        $record=growthOpRecord($crm,$id);
        if ($record!==null) growthOpRecordOwner($record,$ctx,$owner);
        $blocked=[];
        foreach ($step->depends_on??[] as $dep)
            if (($records[$dep]['result']??null)===null) $blocked[]=$dep;
        $state=$step->request===null?'input_required':($blocked?'dependency_pending':'available');
        $error=null;$intent=null;
        if ($step->request!==null&&!$blocked) {
            try {
                $q=growthPlanResolveRequest($step,$records);
                if ($record!==null&&(!growthIntentExplicit($record)||!hash_equals($record['request_sha256'],growthIntentDigest($q['request']))))
                    throw new DomainException('plan_step_identity_conflict');
                if ($record===null&&$materialize) {
                    growthIntentDispatch($crm,$db,$ctx,$q,$owner,$now);
                    $record=growthIntentRow($crm,$ctx,$id,$owner);
                }
            } catch(Throwable $e) {$state='review_required';$error=growthOpError($e,'plan_resolution');}
        }
        if ($record!==null) {
            // Keep the actual retained intent and committed outcome visible
            // even when an earlier binding can no longer be resolved.
            $intent=growthPlanDependencyView(growthIntentView($crm,$record),
                $error??($blocked?['stage'=>'plan_resolution','code'=>'plan_dependency_unconfirmed']:null));
            if ($record['result']!==null) {
                $completed++;
                $state=$intent['state'];
            } elseif ($error===null)
                $state=$blocked?'dependency_pending':$intent['state'];
        }
        $records[$id]=$record;
        $steps[]=['operation_id'=>$id,'state'=>$state,'blocked_by'=>$blocked,'error'=>$error,'intent'=>$intent];
    }
    return ['plan_id'=>$row['plan_id'],'instance'=>$row['instance_key'],'source_id'=>$row['source_id'],
        'revision'=>$row['revision'],'definition'=>$definition,'steps'=>$steps,
        'completed_steps'=>$completed,'total_steps'=>count($steps),'state'=>$completed===count($steps)?'completed':'in_progress',
        'prepared_by'=>json_decode($row['prepared_by'],false,512,JSON_THROW_ON_ERROR),'created_at'=>$row['created_at'],'updated_at'=>$row['updated_at']];
}
/** Re-check confirmed dependencies at admission, not only at preparation.
 * An already committed operation remains replayable through its receipt. */
function growthPlanCheckExecution(mysqli $crm,array $ctx,array $row,int $owner): void {
    $planId=growthPlanStepOwner($crm,$row['operation_id']);
    if ($planId===null) return;
    $definition=growthPlanDefinitionFromRow(growthPlanRow($crm,$ctx,$planId,$owner));
    foreach ($definition->steps as $step) {
        if ($step->operation_id!==$row['operation_id']) continue;
        $records=[];
        foreach ($step->depends_on??[] as $dep) {
            $records[$dep]=growthIntentRow($crm,$ctx,$dep,$owner);
            if ($records[$dep]['result']===null) throw new DomainException('plan_dependency_unconfirmed');
        }
        $request=growthPlanResolveRequest($step,$records);
        if (!hash_equals($row['request_sha256'],growthIntentDigest($request['request'])))
            throw new DomainException('plan_step_identity_conflict');
        return;
    }
    throw new RuntimeException('plan_step_identity_unconfirmed');
}
function growthPlanSupply(mysqli $crm,array $row,array $q): array {
    $definition=growthPlanDefinitionFromRow($row);
    $supply=json_decode($q['supply_json'],false,512,JSON_THROW_ON_ERROR);$earlier=[];$found=false;
    foreach ($definition->steps as $step) {
        if ($step->operation_id!==$q['operation_id']) {$earlier[$step->operation_id]=true;continue;}
        $found=true;
        if ($step->request!==null) {
            $current=(object)['request'=>$step->request,'bindings'=>$step->bindings??[]];
            if (growthPlanDigest($current)===growthPlanDigest($supply)) return $row;
            throw new DomainException('plan_input_already_supplied');
        }
        if (!hash_equals($row['revision'],$q['revision'])) throw new DomainException('plan_revision_conflict');
        $step->request=$supply->request;$step->bindings=$supply->bindings;unset($step->missing_input);
        growthPlanStepValidate($step,$earlier);break;
    }
    if (!$found) throw new DomainException('plan_step_not_found');
    $definition=growthPlanCanonical($definition);
    growthStatement($crm,'UPDATE growth_operation_plan SET revision=?,definition=?,updated_at=UTC_TIMESTAMP(6) WHERE plan_id=?',
        'sss',[growthPlanDigest($definition),growthJson($definition),$row['plan_id']])->close();
    $row['revision']=growthPlanDigest($definition);$row['definition']=growthJson($definition);
    return $row;
}
function growthPlanList(mysqli $crm,array $ctx,array $q,int $owner): array {
    $limit=$q['limit']??20;$take=$limit===PHP_INT_MAX?$limit:$limit+1;
    $where='p.instance_key=? AND p.source_id=? AND p.actor_id=? AND p.actor_row_id=?';
    $types='ssii';$params=[$ctx['instance'],$ctx['source_id'],$ctx['actor']['actor'],$owner];
    if (isset($q['after_plan_id'])) {
        $cursor=growthPlanRow($crm,$ctx,$q['after_plan_id'],$owner);
        $where.=' AND (p.created_at<? OR (p.created_at=? AND p.plan_id<?))';
        $types.='sss';array_push($params,$cursor['created_at'],$cursor['created_at'],$cursor['plan_id']);
    }
    if (isset($q['search'])) {
        $where.=" AND (LOCATE(BINARY ?,p.plan_id)>0 OR LOCATE(?,LOWER(JSON_UNQUOTE(JSON_EXTRACT(p.definition,'$.title'))))>0)";
        $types.='ss';array_push($params,$q['search'],strtolower($q['search']));
    }
    // Summary is based on retained receipts, not the presence of prepared
    // rows. Inspect remains authoritative for each resolved step and input.
    $total="JSON_LENGTH(p.definition,'$.steps')";
    $done="(SELECT COUNT(*) FROM growth_operation_plan_step ps JOIN growth_operation op ON op.operation_id=ps.operation_id
        WHERE ps.plan_id=p.plan_id AND op.result IS NOT NULL AND op.instance_key=p.instance_key
          AND op.source_id=p.source_id AND op.actor_id=p.actor_id AND op.actor_row_id=p.actor_row_id)";
    if (isset($q['state'])) $where.=' AND '.$done.($q['state']==='completed'?'=':'<>').$total;
    $s=growthStatement($crm,"SELECT p.plan_id,p.instance_key AS instance,p.revision,p.created_at,
        GREATEST(p.updated_at,COALESCE((SELECT MAX(COALESCE(o.intent_updated_at,o.completed_at,o.created_at))
          FROM growth_operation_plan_step ps JOIN growth_operation o ON o.operation_id=ps.operation_id
          WHERE ps.plan_id=p.plan_id AND o.instance_key=p.instance_key AND o.source_id=p.source_id
            AND o.actor_id=p.actor_id AND o.actor_row_id=p.actor_row_id),p.updated_at)) AS updated_at,
        JSON_UNQUOTE(JSON_EXTRACT(p.definition,'$.title')) AS title,
        ".$done." AS completed_steps,".$total." AS total_steps FROM growth_operation_plan p WHERE ".$where.
        ' ORDER BY p.created_at DESC,p.plan_id DESC LIMIT ?',$types.'i',[...$params,$take]);
    try {$rows=$s->get_result()->fetch_all(MYSQLI_ASSOC);} finally {$s->close();}
    foreach ($rows as &$r) {
        $r['completed_steps']=(int)$r['completed_steps'];$r['total_steps']=(int)$r['total_steps'];
        $r['state']=$r['completed_steps']===$r['total_steps']?'completed':'in_progress';
    }
    unset($r);
    $more=count($rows)>$limit;if ($more) array_pop($rows);
    return ['ok'=>true,'items'=>$rows,'next_after_plan_id'=>$more?end($rows)['plan_id']:null];
}
function growthPlanDispatch(mysqli $crm,mysqli $db,array $ctx,array $q,int $owner,int $now): array {
    if ($q['action']==='plan_list') return growthPlanList($crm,$ctx,$q,$owner);
    $id=$q['plan_id'];
    if ($q['action']==='plan_inspect') return ['ok'=>true,'plan'=>growthPlanInspect($crm,$db,$ctx,growthPlanRow($crm,$ctx,$id,$owner),$owner,$now)];
    return growthOpLease($crm,'plan:'.$id,function()use($crm,$db,$ctx,$q,$owner,$now,$id) {
        $row=$q['action']==='plan_prepare'?growthPlanReserve($crm,$ctx,$q,$owner):growthPlanRow($crm,$ctx,$id,$owner);
        if ($q['action']==='plan_supply') {
            growthPlanSupply($crm,$row,$q);$row=growthPlanRow($crm,$ctx,$id,$owner);
        }
        if ($q['action']==='plan_continue'&&!hash_equals($row['revision'],$q['revision']))
            throw new DomainException('plan_revision_conflict');
        return ['ok'=>true,'plan'=>growthPlanInspect($crm,$db,$ctx,$row,$owner,$now,$q['action']==='plan_continue')];
    });
}
