<?php
declare(strict_types=1);

require_once __DIR__.'/native_source.php';
require_once __DIR__.'/crm_records.php';
require_once __DIR__.'/native_transitions.php';
require_once __DIR__.'/owner_session.php';

// The same capability decision is used by HTTP, CLI and the Native
// process. Ordinary reads never acquire a mutation actor or a journal lease.
function growthOperationAuthorization(): array {
    $rules=[];
    foreach (['capabilities','detail','report','select'] as $name) $rules[$name]=['default'=>'read'];
    foreach (['prepare','preview','execute','recover','retry','history','transition','allocation'] as $name)
        $rules[$name]=['default'=>'coordinate'];
    $rules['list']=['default'=>'read','field'=>'mode','overrides'=>['drafts'=>'coordinate']];
    $rules['registry']=['default'=>'coordinate','field'=>'action','overrides'=>['list'=>'read']];
    return $rules;
}
function growthOperationCapability(array $q): string {
    $rule=growthOperationAuthorization()[$q['operation']]??throw new RuntimeException('operation_unknown');
    return $rule['overrides'][$q[$rule['field']??'']??'']??$rule['default'];
}

function growthOperationInput(mixed $raw): array {
    if (!is_string($raw)) throw new RuntimeException('operation_input_required');
    $object=json_decode($raw,false,512,JSON_THROW_ON_ERROR);
    if (!$object instanceof stdClass) throw new RuntimeException('operation_input_invalid');
    $q=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    $fields=match($q['operation']??null) {
        'prepare'=>['mode','id','saved_key','stage_only','copy','stage_keys'],
        'list'=>['mode','page','after','search','archived','draft_mode','cursor'],
        'preview'=>['operation_id','draft','action','saved_key','saved_revision','sample','copy_source'],
        'execute'=>['operation_id','draft','action','saved_key','saved_revision','sample','approval','copy_source'],
        'recover','retry'=>['operation_id'],
        'capabilities'=>['source'],
        'select'=>['selection'],
        'transition'=>['action','mode','transition','id','saved_key','operation_id','approval'],
        'registry'=>['action','kind','record_id','change','record','operation_id','approval','after_record_id','limit'],
        'allocation'=>['action','operation_id','approval','proposal_id','campaign_id','seed','treatment_basis_points','measurement_end'],
        'history'=>['after_operation_id','limit','state'],
        'detail'=>['mode','id'],
        'report'=>['kind','id','round','days','since','until','route','server','plan','audience','after'],
        default=>throw new RuntimeException('operation_unknown')
    };
    if (array_diff(array_keys($q),['operation',...$fields]))
        throw new RuntimeException('operation_unknown_field');
    if (in_array($q['operation'],['preview','execute','recover','retry'],true) &&
        (!is_string($q['operation_id']??null)||!preg_match('/^[a-f0-9]{32}$/D',$q['operation_id'])))
        throw new RuntimeException('operation_id_invalid');
    if (in_array($q['operation'],['preview','execute'],true) &&
        (!(($object->draft??null) instanceof stdClass) || !in_array($q['action']??null,['save','apply','activate'],true)))
        throw new RuntimeException('operation_definition_invalid');
    if ($q['operation']==='prepare') {
        foreach (['copy','stage_only'] as $flag)
            if (isset($q[$flag])&&!is_bool($q[$flag])) throw new RuntimeException('operation_prepare_invalid');
        if (!empty($q['copy'])&&(!in_array($q['mode']??null,['campaign','broadcast','dispatch'],true)||!isset($q['id'])||
            isset($q['saved_key'])||!empty($q['stage_only']))) throw new RuntimeException('operation_prepare_invalid');
        if (!empty($q['stage_only'])&&(($q['mode']??null)!=='campaign'||!isset($q['id'])||isset($q['saved_key'])))
            throw new RuntimeException('operation_prepare_invalid');
        if (array_key_exists('stage_keys',$q)) {
            if (empty($q['copy'])||($q['mode']??null)!=='campaign'||!is_array($q['stage_keys'])||
                !array_is_list($q['stage_keys'])||!is_array($object->stage_keys??null))
                throw new RuntimeException('operation_prepare_invalid');
            foreach ($q['stage_keys'] as $key)
                if (!is_string($key)||!preg_match('/^[a-f0-9]{32}$/D',$key)) throw new RuntimeException('campaign_stage_identity');
            if (count(array_unique($q['stage_keys']))!==count($q['stage_keys'])) throw new RuntimeException('campaign_stage_duplicate');
        }
    }
    if ($q['operation']==='capabilities'&&isset($q['source'])&&!is_bool($q['source']))
        throw new RuntimeException('operation_capability_invalid');
    if (isset($q['copy_source'])) {
        $copy=$q['copy_source'];
        if (!($object->copy_source instanceof stdClass)||!is_array($copy)||
            array_diff(array_keys($copy),['mode','id','fingerprint','stage_map'])||count($copy)!==4||
            !in_array($copy['mode'],['campaign','broadcast','dispatch'],true)||!is_int($copy['id'])||$copy['id']<1||
            !is_string($copy['fingerprint'])||!preg_match('/^[a-f0-9]{64}$/D',$copy['fingerprint'])||
            !is_array($copy['stage_map'])||!array_is_list($copy['stage_map'])||!is_array($object->copy_source->stage_map??null)||
            ($copy['mode']!=='campaign'&&$copy['stage_map'])) throw new RuntimeException('operation_copy_source_invalid');
        $sources=[];$targets=[];
        foreach ($copy['stage_map'] as $pair) {
            if (!is_array($pair)||count($pair)!==2||!is_string($pair['source']??null)||!is_string($pair['target']??null)||
                !preg_match('/^[a-f0-9]{32}$/D',$pair['source'])||!preg_match('/^[a-f0-9]{32}$/D',$pair['target'])||
                isset($sources[$pair['source']])||isset($targets[$pair['target']]))
                throw new RuntimeException('operation_copy_source_invalid');
            $sources[$pair['source']]=true;$targets[$pair['target']]=true;
        }
    }
    if ($q['operation']==='select' && !(($object->selection??null) instanceof stdClass)) throw new RuntimeException('selection_invalid');
    if ($q['operation']==='transition') {
        $mode=$q['mode']??null;$action=$q['action']??null;
        if (!is_string($mode)||!isset(GROWTH_TRANSITION_ACTIONS[$mode])||
            !in_array($q['transition']??null,GROWTH_TRANSITION_ACTIONS[$mode],true)||
            !in_array($action,['preview','execute'],true)||
            ($mode==='draft'?(!isset($q['saved_key'])||isset($q['id'])):(!isset($q['id'])||isset($q['saved_key'])))||
            !is_string($q['operation_id']??null)||!preg_match('/^[a-f0-9]{32}$/D',$q['operation_id']))
            throw new RuntimeException('transition_invalid_request');
        if ($action==='execute'&&(!is_string($q['approval']??null)||!preg_match('/^[a-f0-9]{64}$/D',$q['approval'])))
            throw new RuntimeException('operation_approval_required');
        if ($action==='preview'&&array_key_exists('approval',$q)) throw new RuntimeException('transition_invalid_request');
    }
    if (in_array($q['operation'],['registry','allocation'],true)) {
        $action=$q['action']??null;$registry=$q['operation']==='registry';
        if (!in_array($action,$registry?['list','preview','execute']:['preview','execute'],true))
            throw new RuntimeException('registry_invalid_action');
        if ($registry&&!in_array($q['kind']??null,GROWTH_REGISTRY_KINDS,true))
            throw new RuntimeException('registry_invalid_kind');
        $nonempty=static fn($v)=>is_string($v)&&trim($v)!=='';
        if ($action==='list') {
            if (array_diff(array_keys($q),['operation','action','kind','record_id','after_record_id','limit'])||
                (isset($q['record_id'])&&!$nonempty($q['record_id']))||
                (isset($q['after_record_id'])&&!$nonempty($q['after_record_id']))||
                (isset($q['limit'])&&(!is_int($q['limit'])||$q['limit']<1)))
                throw new RuntimeException('registry_invalid_list');
        } else {
            if (!is_string($q['operation_id']??null)||!preg_match('/^[a-f0-9]{32}$/D',$q['operation_id']))
                throw new RuntimeException('operation_id_invalid');
            if ($action==='execute'&&(!is_string($q['approval']??null)||!preg_match('/^[a-f0-9]{64}$/D',$q['approval'])))
                throw new RuntimeException('operation_approval_required');
            if ($action==='preview'&&array_key_exists('approval',$q)) throw new RuntimeException('registry_invalid_action');
            if ($registry) {
                if (isset($q['after_record_id'])||isset($q['limit'])||!$nonempty($q['record_id']??null)||
                    !in_array($q['change']??null,$q['kind']==='reservation'?['upsert','release']:['upsert','remove'],true)||
                    ($q['change']==='upsert'?!(($object->record??null) instanceof stdClass):array_key_exists('record',$q)))
                    throw new RuntimeException('registry_invalid_record');
            } elseif (!$nonempty($q['proposal_id']??null)||!$nonempty($q['campaign_id']??null)||
                !$nonempty($q['seed']??null)||!is_int($q['treatment_basis_points']??null)||
                $q['treatment_basis_points']<0||$q['treatment_basis_points']>10000||
                (isset($q['measurement_end'])&&(!is_int($q['measurement_end'])||$q['measurement_end']<1)))
                throw new RuntimeException('allocation_invalid_spec');
        }
    }
    if (isset($q['sample']) && !(($object->sample??null) instanceof stdClass))
        throw new RuntimeException('operation_sample_invalid');
    if (isset($q['cursor'])) {
        $cursor=$q['cursor'];
        if (!is_array($cursor)||count($cursor)!==2||
            !is_string($cursor['draft_key']??null)||!preg_match('/^[a-f0-9]{32}$/D',$cursor['draft_key'])||
            !is_string($cursor['updated_at']??null)||!preg_match('/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]{1,6})?$/D',$cursor['updated_at']))
            throw new RuntimeException('operation_cursor_invalid');
    }
    if ($q['operation']==='execute' && (!is_string($q['approval']??null)||!preg_match('/^[a-f0-9]{64}$/D',$q['approval'])))
        throw new RuntimeException('operation_approval_required');
    foreach (['saved_key','saved_revision'] as $key)
        if (isset($q[$key]) && (!is_string($q[$key])||!preg_match('/^[a-f0-9]{32}$/D',$q[$key])))
            throw new RuntimeException('operation_saved_identity_invalid');
    if (in_array($q['operation'],['preview','execute'],true) &&
        (isset($q['saved_key'])!==isset($q['saved_revision'])))
        throw new RuntimeException('operation_saved_identity_invalid');
    foreach (['id','round','days','page','since','until','server','plan','after'] as $key)
        if (isset($q[$key])&&(!is_int($q[$key])||$q[$key]<($key==='after'?0:1)))
            throw new RuntimeException('operation_numeric_field_invalid');
    if ($q['operation']==='history') {
        if (isset($q['after_operation_id'])&&(!is_string($q['after_operation_id'])||!preg_match('/^[a-f0-9]{32}$/D',$q['after_operation_id'])))
            throw new RuntimeException('operation_cursor_invalid');
        if (isset($q['limit'])&&(!is_int($q['limit'])||$q['limit']<1)) throw new RuntimeException('operation_page_invalid');
        if (isset($q['state'])&&!in_array($q['state'],['all','unconfirmed','completed'],true))
            throw new RuntimeException('operation_state_invalid');
    }
    if ($q['operation']==='list') {
        $mode=$q['mode']??null;
        $fields=match($mode) {
            'trial'=>['search'],'drafts'=>['draft_mode','cursor','search'],
            'campaign','coupon','gift','topup','reward'=>['page','search','archived'],
            'segment','broadcast','dispatch'=>['after','search','archived'],
            default=>throw new RuntimeException('operation_mode_invalid')
        };
        if (array_diff(array_keys($q),['operation','mode',...$fields]))
            throw new RuntimeException('operation_list_filter_invalid');
        if (isset($q['draft_mode'])&&!in_array($q['draft_mode'],['segment','campaign','coupon','gift','topup','reward','trial','broadcast'],true))
            throw new RuntimeException('operation_mode_invalid');
    }
    if ($q['operation']==='report') {
        if (!isset($q['id'])) throw new RuntimeException('operation_report_id_required');
        $fields=match($q['kind']??null) {
            'trial'=>isset($q['round'])?['round','days']:throw new RuntimeException('trial_round_required'),
            'promotion'=>['since','until','route','server','plan','audience'],
            'rule'=>['after'],'dispatch'=>[],
            default=>throw new RuntimeException('operation_report_kind_invalid')
        };
        if (array_diff(array_keys($q),['operation','kind','id',...$fields]))
            throw new RuntimeException('operation_report_filter_invalid');
        if ((isset($q['route'])&&!is_string($q['route']))||
            (isset($q['audience'])&&!is_string($q['audience'])&&(!is_int($q['audience'])||$q['audience']<1)))
            throw new RuntimeException('operation_report_filter_invalid');
    }
    if ($q['operation']==='detail'&&(!isset($q['id'])||
        !in_array($q['mode']??null,['segment','campaign','coupon','gift','topup','reward','trial','broadcast','dispatch'],true)))
        throw new RuntimeException('operation_detail_invalid');
    if (isset($q['archived'])&&!is_bool($q['archived']))
        throw new RuntimeException('operation_archived_invalid');
    if (isset($q['search'])&&!is_string($q['search']))
        throw new RuntimeException('operation_search_invalid');
    return $q;
}

function growthOperationRun(array $config,?string $selected,array $q,?array $actor,bool $durable=false,?string $requestJson=null): array {
    $command=$durable?'operations':'campaign_operations';
    $stage='operation_input';
    try {
        if (!$durable&&$q['operation']==='capabilities'&&empty($q['source']))
            return ['format_version'=>GROWTH_FORMAT,'command'=>'campaign_operations','instance'=>$selected,'ok'=>true,
                'contract'=>growthApiOperations(),'access'=>growthApiAccess($config)];
        $instance=$config['instances'][$selected];
        growthValidateInstance($selected,$instance,$config['analytics']);
        $stage='operation_native';
        // Never send the API credential or other principals' mappings to the native child.
        $nativeOnly=!$durable&&in_array($q['operation'],['capabilities','list','detail','report'],true)&&growthOperationCapability($q)==='read';
        $result=growthNativeInvoke('native_campaign_operations.php',$instance['native_root'],time(),
            privateInput:['instance'=>$selected,'registration'=>$instance,'analytics'=>$nativeOnly?null:$config['analytics'],
                'instances'=>($durable?in_array($q['action'],['prepare','preview','execute','retry','plan_continue'],true):
                    (in_array($q['operation'],['select','registry','allocation','retry'],true)||($q['draft']['definition']['kind']??null)==='crm_selection'))?
                    $config['instances']:array_map(static fn($i)=>['name'=>$i['name']??''],$config['instances']),
                '_authorized_instances'=>$config['_authorized_instances']??null,'actor'=>$actor,'query'=>$q,
                'durable'=>$durable,'request_json'=>$requestJson,'principal'=>['name'=>$config['_principal_name']??null,'transport'=>$config['_principal_transport']??(PHP_SAPI==='cli'?'cli':'api')]],preserveResultObjects:true);
        if (!is_bool($result['ok']??null)) throw new RuntimeException('operation_result_invalid');
        if (!$durable&&$q['operation']==='capabilities'&&$result['ok'])
            $result+=['contract'=>growthApiOperations(),'access'=>growthApiAccess($config)];
        // An optional installation-owned URL supplies a stable handoff without
        // trusting a request Host or making web setup an API prerequisite.
        // A scoped persisted intent can require recovery even when ok is false.
        // Never construct a reference from an unverified caller-supplied ID.
        if ($durable) {
            try {
                $id=$result['intent']->operation_id??null;
                $plan=$result['plan']->plan_id??null;
                if ($id!==null||$plan!==null) {
                    $url=growthOwnerPublicReference($config,$selected,$plan??$id,$plan!==null);
                    if ($url!==null) $result['web_url']=$url;
                }
            } catch (Throwable $e) { /* Optional Owner configuration cannot disable CLI/API. */ }
        }
        return ['format_version'=>GROWTH_FORMAT,'command'=>$command,'instance'=>$selected,'source_id'=>growthSourceId($instance)]+$result;
    } catch (Throwable $e) {
        return ['format_version'=>GROWTH_FORMAT,'command'=>$command,'instance'=>$selected,
            'ok'=>false,'error'=>growthError($e,$stage)];
    }
}
