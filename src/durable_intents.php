<?php
declare(strict_types=1);

/** Transport-independent request contract for durable business intents.
 * Existing Native draft retrieval remains campaign_operations.prepare.
 * The stored request is always a validated, typed preview, never an
 * arbitrary executable instruction. */
function growthIntentInput(mixed $raw): array {
    if (!is_string($raw)) throw new RuntimeException('intent_input_required');
    $object=json_decode($raw,false,512,JSON_THROW_ON_ERROR);
    if (!$object instanceof stdClass) throw new RuntimeException('intent_input_invalid');
    $q=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    $action=$q['action']??null;
    if (is_string($action)&&str_starts_with($action,'plan_')) return growthPlanInput($object);
    $fields=match($action) {
        'prepare'=>['request'],
        'inspect','reconcile'=>['operation_id'],
        'preview','cancel'=>['operation_id','revision'],
        'execute','retry'=>['operation_id','revision','approval'],
        'list'=>['after_operation_id','limit','search','mode','states'],
        default=>throw new RuntimeException('intent_action_unknown')
    };
    if (array_diff(array_keys($q),['action',...$fields])) throw new RuntimeException('intent_unknown_field');
    if ($action==='prepare') {
        if (!(($object->request??null) instanceof stdClass)) throw new RuntimeException('intent_request_required');
        $rawRequest=growthJson($object->request);
        $request=growthOperationInput($rawRequest);
        if (!growthIntentIsPreview($request)) throw new RuntimeException('intent_preview_request_required');
        return ['action'=>'prepare','operation_id'=>$request['operation_id'],'request'=>$request,'request_json'=>$rawRequest];
    }
    if ($action==='list') {
        if (isset($q['after_operation_id'])&&!growthIntentId($q['after_operation_id']))
            throw new RuntimeException('operation_cursor_invalid');
        if (array_key_exists('limit',$q)&&(!is_int($q['limit'])||$q['limit']<1))
            throw new RuntimeException('operation_page_invalid');
        foreach (['search','mode'] as $key)
            if (array_key_exists($key,$q)&&(!is_string($q[$key])||trim($q[$key])===''))
                throw new RuntimeException('operation_filter_invalid');
        if (array_key_exists('states',$q)&&(!is_array($q['states'])||!array_is_list($q['states'])||
            array_filter($q['states'],fn($state)=>!is_string($state)||!in_array($state,growthIntentStates(),true))))
            throw new RuntimeException('operation_filter_invalid');
        return $q;
    }
    if (!growthIntentId($q['operation_id']??null)) throw new RuntimeException('operation_id_invalid');
    foreach (array_intersect($fields,['revision','approval']) as $field)
        if (!is_string($q[$field]??null)||!preg_match('/^[a-f0-9]{64}$/D',$q[$field]))
            throw new RuntimeException('intent_'.$field.'_invalid');
    return $q;
}
function growthIntentStates(): array {
    return ['prepared','ready','running','review_required','failed','uncertain','cancelled','crm_committed','native_committed'];
}
function growthIntentId(mixed $id): bool {
    return is_string($id)&&preg_match('/^[a-f0-9]{32}$/D',$id)===1;
}
function growthIntentIsPreview(array $q): bool {
    return ($q['operation']==='preview'&&!array_key_exists('approval',$q)) ||
        (in_array($q['operation'],['transition','registry','allocation'],true)&&($q['action']??null)==='preview');
}
function growthIntentMethod(array $q): string {
    return in_array($q['action'],['inspect','list','plan_inspect','plan_list'],true)?'GET':'POST';
}
function growthIntentExplicit(array $row): bool {
    return ($row['intent_state']??null)!==null;
}
function growthIntentPending(array $row): bool {
    return growthIntentExplicit($row)&&$row['result']===null&&$row['intent_state']!=='admitted';
}
/** The typed wrapper is the only caller allowed to admit a prepared row.
 * Legacy exact-payload clients remain supported for their own existing IDs. */
function growthIntentRequireContext(array $ctx,array $row,bool $execute): void {
    if (!growthIntentExplicit($row)) return;
    if (($ctx['_durable_intent']??null)!==$row['operation_id'])
        throw new DomainException('intent_use_operations_command');
    if ($row['intent_state']==='cancelled') throw new DomainException('intent_cancelled');
    if (growthIntentPending($row)&&$execute&&$row['intent_state']!=='ready')
        throw new DomainException('intent_preview_required');
}
