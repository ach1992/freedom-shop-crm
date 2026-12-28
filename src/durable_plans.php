<?php
declare(strict_types=1);

/** Plan definitions contain existing typed previews, not instructions to
 * execute arbitrary code. A binding fills only a typed, explicit null slot
 * from the confirmed receipt of an earlier step in this same plan. */
function growthPlanCanonical(mixed $v): mixed {
    if ($v instanceof stdClass) {
        $fields=get_object_vars($v);ksort($fields,SORT_STRING);
        foreach ($fields as &$field) $field=growthPlanCanonical($field);
        return (object)$fields;
    }
    return is_array($v)?array_map('growthPlanCanonical',$v):$v;
}
function growthPlanDigest(stdClass $definition): string {
    return hash('sha256',growthJson(growthPlanCanonical($definition)));
}
function growthPlanFields(stdClass $v,array $allowed): void {
    if (array_diff(array_keys(get_object_vars($v)),$allowed))
        throw new RuntimeException('plan_unknown_field');
}
/** Closed typed binding vocabulary, with the ordinary operation validators
 * still responsible for all domain rules after resolution. */
function growthPlanBindingKind(stdClass $request,string $target): string {
    $operation=$request->operation??null;$mode=$request->mode??null;
    if ($operation==='transition') {
        if ($target==='saved_key'&&$mode==='draft') return 'draft_key';
        if ($target==='id'&&is_string($mode)&&isset(GROWTH_TRANSITION_ACTIONS[$mode]))
            return $mode==='broadcast'?'rule_id':$mode.'_id';
    }
    if ($operation==='preview') {
        if ($target==='saved_key') return 'draft_key';
        if ($target==='saved_revision') return 'draft_revision';
        $mode=$request->draft->mode??null;
        if ($mode==='trial'&&$target==='draft.terms.group_id') return 'segment_id';
        if ($mode==='broadcast'&&$target==='draft.group') return 'segment_group';
        if (in_array($mode,['campaign','coupon','gift','topup','reward'],true)&&
            preg_match('/^draft\.config\.segments\.(0|[1-9][0-9]*)$/D',$target)) return 'segment_id';
    }
    if ($operation==='allocation'&&$target==='proposal_id') return 'proposal_record_id';
    if ($operation==='registry'&&in_array($request->kind??null,['measurement','journey'],true)) {
        if ($target==='record_id') return 'reservation_record_id';
        // Measurement/journey rule_id is the commercial promotion rule,
        // NOT the broadcast automation. These Native ID spaces overlap.
        if ($target==='record.rule_id') return 'commercial_rule_id';
        if ($request->kind==='measurement'&&$target==='record.broadcast_id') return 'dispatch_id';
        if ($request->kind==='journey'&&$target==='record.original_broadcast_id') return 'dispatch_id';
        if ($request->kind==='measurement'&&$target==='record.automation_id') return 'rule_id';
    }
    if ($operation==='registry'&&($request->kind??null)==='economics'&&$target==='record.proposal_id')
        return 'proposal_record_id';
    throw new RuntimeException('plan_reference_target_invalid');
}
function growthPlanFill(mixed &$node,array $parts,mixed $value): void {
    if (!$parts) {
        if ($node!==null) throw new RuntimeException('plan_reference_requires_null');
        $node=$value;return;
    }
    $key=array_shift($parts);
    if ($node instanceof stdClass&&property_exists($node,$key)) {
        growthPlanFill($node->$key,$parts,$value);return;
    }
    if (is_array($node)&&ctype_digit($key)&&array_key_exists((int)$key,$node)) {
        growthPlanFill($node[(int)$key],$parts,$value);return;
    }
    throw new RuntimeException('plan_reference_slot_missing');
}
function growthPlanBindingSample(string $kind): mixed {
    return match($kind) {
        'draft_key','draft_revision'=>str_repeat('a',32),
        'segment_group'=>'seg_1','proposal_record_id','reservation_record_id'=>'example',
        default=>1
    };
}
function growthPlanRequest(stdClass $step,?callable $resolve=null): array {
    if (!(($step->request??null) instanceof stdClass)) throw new RuntimeException('plan_input_required');
    $copy=json_decode(growthJson($step->request),false,512,JSON_THROW_ON_ERROR);
    foreach ($step->bindings??[] as $binding) {
        $kind=growthPlanBindingKind($copy,$binding->target);
        growthPlanFill($copy,explode('.',$binding->target),
            $resolve===null?growthPlanBindingSample($kind):$resolve($binding->from,$kind));
    }
    $q=growthIntentInput(growthJson((object)['action'=>'prepare','request'=>$copy]));
    if ($q['operation_id']!==$step->operation_id) throw new RuntimeException('plan_step_identity_conflict');
    return $q;
}
function growthPlanStepValidate(stdClass $step,array $earlier): void {
    growthPlanFields($step,['operation_id','request','depends_on','bindings','missing_input']);
    if (!growthIntentId($step->operation_id??null)||isset($earlier[$step->operation_id]))
        throw new RuntimeException('plan_step_identity_invalid');
    $deps=$step->depends_on??[];
    if (!is_array($deps)) throw new RuntimeException('plan_dependencies_invalid');
    $seen=[];
    foreach ($deps as $dep) {
        if (!growthIntentId($dep)||!isset($earlier[$dep])||isset($seen[$dep]))
            throw new RuntimeException('plan_dependencies_invalid');
        $seen[$dep]=true;
    }
    $bindings=$step->bindings??[];
    if (!is_array($bindings)) throw new RuntimeException('plan_bindings_invalid');
    $targets=[];
    foreach ($bindings as $b) {
        if (!$b instanceof stdClass) throw new RuntimeException('plan_binding_invalid');
        growthPlanFields($b,['from','target']);
        if (!growthIntentId($b->from??null)||!isset($seen[$b->from])||
            !is_string($b->target??null)||isset($targets[$b->target]))
            throw new RuntimeException('plan_binding_invalid');
        $targets[$b->target]=true;
    }
    if (!property_exists($step,'request')) throw new RuntimeException('plan_request_slot_required');
    if ($step->request===null) {
        if ($bindings||!is_string($step->missing_input??null)||trim($step->missing_input)==='')
            throw new RuntimeException('plan_missing_input_required');
    } else {
        if (isset($step->missing_input)) throw new RuntimeException('plan_missing_input_conflict');
        growthPlanRequest($step);
    }
}
function growthPlanDefinition(stdClass $q): stdClass {
    if (!is_string($q->title??null)||trim($q->title)===''||
        !is_array($q->steps??null)||!$q->steps) throw new RuntimeException('plan_definition_invalid');
    $seen=[];
    foreach ($q->steps as $step) {
        if (!$step instanceof stdClass) throw new RuntimeException('plan_step_invalid');
        growthPlanStepValidate($step,$seen);$seen[$step->operation_id]=true;
    }
    return growthPlanCanonical((object)['title'=>$q->title,'steps'=>$q->steps]);
}
function growthPlanStates(): array {return ['in_progress','completed'];}
function growthPlanInput(stdClass $q): array {
    $action=$q->action;
    $fields=match($action) {
        'plan_prepare'=>['plan_id','title','steps'],
        'plan_inspect'=>['plan_id'],
        'plan_continue'=>['plan_id','revision'],
        'plan_supply'=>['plan_id','revision','operation_id','request','bindings'],
        'plan_list'=>['after_plan_id','limit','search','state'],
        default=>throw new RuntimeException('intent_action_unknown')
    };
    growthPlanFields($q,['action',...$fields]);
    if ($action==='plan_list') {
        if (isset($q->after_plan_id)&&!growthIntentId($q->after_plan_id)) throw new RuntimeException('plan_cursor_invalid');
        if (isset($q->limit)&&(!is_int($q->limit)||$q->limit<1)) throw new RuntimeException('operation_page_invalid');
        if (isset($q->search)&&(!is_string($q->search)||trim($q->search)==='')) throw new RuntimeException('plan_filter_invalid');
        if (property_exists($q,'state')&&!in_array($q->state,growthPlanStates(),true)) throw new RuntimeException('plan_filter_invalid');
        return (array)$q;
    }
    if (!growthIntentId($q->plan_id??null)) throw new RuntimeException('plan_id_invalid');
    if ($action==='plan_prepare')
        return ['action'=>$action,'plan_id'=>$q->plan_id,'definition_json'=>growthJson(growthPlanDefinition($q))];
    if (in_array($action,['plan_continue','plan_supply'],true)&&
        (!is_string($q->revision??null)||!preg_match('/^[a-f0-9]{64}$/D',$q->revision)))
        throw new RuntimeException('plan_revision_invalid');
    if ($action==='plan_supply') {
        if (!growthIntentId($q->operation_id??null)||!(($q->request??null) instanceof stdClass)||
            !is_array($q->bindings??[])) throw new RuntimeException('plan_supply_invalid');
        return ['action'=>$action,'plan_id'=>$q->plan_id,'revision'=>$q->revision,'operation_id'=>$q->operation_id,
            'supply_json'=>growthJson((object)['request'=>$q->request,'bindings'=>$q->bindings??[]])];
    }
    return (array)$q;
}
