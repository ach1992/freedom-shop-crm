<?php
declare(strict_types=1);

// Shared schema-driven Owner form presentation and exact request encoding.
// No Native or CRM business rules are evaluated in this layer.
function growthOwnerFormIsObject(array $schema): bool {
    return isset($schema['properties'])&&!isset($schema['oneOf'])&&!isset($schema['anyOf'])&&!isset($schema['allOf'])&&
        !($schema['nullable']??false);
}
function growthOwnerFormIsList(array $schema): bool {
    return ($schema['type']??null)==='array'&&isset($schema['items']['type'])&&
        in_array($schema['items']['type'],['string','integer','number','boolean'],true)&&
        !($schema['items']['nullable']??false)&&!($schema['nullable']??false);
}
function growthOwnerFormPresentationSchema(array $schema): array {
    if ($schema!==growthApiAudienceDefinition()) return $schema;
    $v=growthApiAudienceVocabulary();
    $id=growthApiInteger(1);$num=growthApiInteger();
    $kind=static fn(string $name,array $fields=[],array $required=[]): array=>growthApiObject(
        ['kind'=>growthApiEnum([$name]),'negated'=>['type'=>'boolean','enum'=>[true],'description'=>'Omit for ordinary matching; Yes negates TRUE/FALSE while retaining UNKNOWN.']]+$fields,['kind',...$required])+['title'=>match($name) {
            'everyone'=>'Everyone','users'=>'Customer IDs','segment_ref'=>'Saved groups',default=>growthOwnerLabel($name)
        }];
    $scope=growthApiObject(['servers'=>growthApiList($id),'plans'=>growthApiList($id),'categories'=>growthApiList($id)])+
        ['description'=>$v['scope']['meaning']];
    $period=['oneOf'=>[
        growthApiObject(['kind'=>growthApiEnum(['rolling']),'seconds'=>$id],['kind','seconds']),
        growthApiObject(['kind'=>growthApiEnum(['absolute']),'from'=>$id,'to'=>$id],['kind','from','to'])
    ],'description'=>$v['period']['meaning']];
    // Present the documented Native vocabulary; actual semantics, ranges,
    // cross-field constraints, scope and UNKNOWN remain Native-owned.
    $comparison=['operator'=>growthApiEnum([...$v['operators'],'between']),'value'=>$num,'upper'=>$num];
    $leaves=[
        $kind('everyone'),
        $kind('users',['ids'=>growthApiList($id)],['ids']),
        $kind('segment_ref',['segments'=>growthApiList($id)],['segments']),
        $kind('agent',['value'=>['type'=>'boolean']],['value']),
        $kind('registered',['operator'=>growthApiEnum($v['operators']),'days'=>$num],['operator','days']),
        $kind('history',['metric'=>growthApiEnum($v['metrics']),'operator'=>growthApiEnum($v['operators']),
            'count'=>$num,'days'=>$num],['metric','operator','count']),
        $kind('wallet',['operator'=>growthApiEnum($v['operators']),'amount'=>$num],['operator','amount']),
        $kind('net_spend',['operator'=>growthApiEnum($v['operators']),'amount'=>$num,'days'=>$num],['operator','amount']),
        $kind('referred',['referrer'=>$id]),
        $kind('trial_received'),
        $kind('abandoned_buy',['days'=>$num]),
        $kind('subscription',['status'=>growthApiEnum($v['subscription_status']),'days'=>$id,
            'scope'=>$scope],['status']),
        $kind('activity',['metrics'=>growthApiList(growthApiEnum($v['metrics']))+['minItems'=>1],
            'measure'=>growthApiEnum($v['activity_measures'])]+$comparison+['period'=>$period,'scope'=>$scope],
            ['metrics','measure','operator','value'])+['description'=>$v['units']],
        $kind('subscription_count',['status'=>growthApiEnum($v['subscription_count_status'])]+$comparison+['days'=>$id,'scope'=>$scope],
            ['status','operator','value']),
        $kind('promotion_use',['rules'=>growthApiList($id),'status'=>growthApiEnum($v['promotion_status'])]+$comparison+['period'=>$period],
            ['rules','status','operator','value']),
        $kind('broadcast_delivery',['broadcasts'=>growthApiList($id)]+$comparison+['period'=>$period],
            ['broadcasts','operator','value'])
    ];
    $exact=$schema+['title'=>'Complete Native audience (JSON)'];
    // An ordinary group edits any number of direct conditions. Arbitrary
    // nested or future Native shapes retain their exact JSON path, not a
    // new nesting/condition limit in the underlying contract.
    $group=growthApiObject(['kind'=>growthApiEnum(['all','any']),
        'negated'=>['type'=>'boolean','enum'=>[true]],
        'conditions'=>growthApiList(['oneOf'=>[...$leaves,$exact]])+['minItems'=>1]],['kind','conditions'])+
        ['title'=>'Combine conditions (ALL / ANY)','description'=>$v['composition']];
    return ['oneOf'=>[...$leaves,$group,$exact],'description'=>$schema['description']];
}
function growthOwnerFormUnion(array $schema): bool {
    if (!isset($schema['oneOf'])||!is_array($schema['oneOf'])) return false;
    $structured=false;
    foreach ($schema['oneOf'] as $branch) {
        if (($branch['type']??null)!=='object') return false;
        if (growthOwnerFormIsObject($branch)) $structured=true;
    }
    return $structured;
}
function growthOwnerFormRepeater(array $schema): bool {
    return ($schema['type']??null)==='array'&&isset($schema['items'])&&
        (growthOwnerFormIsObject($schema['items'])||growthOwnerFormUnion($schema['items']))&&
        !($schema['nullable']??false);
}
function growthOwnerFormItemSchema(array $schema): array {
    return growthApiObject(['value'=>$schema],['value']);
}
function growthOwnerFormUnionIndex(array $schema,mixed $value): ?int {
    if (!is_object($value)&&!is_array($value)) return null;
    $fields=(array)$value;$fallback=null;
    foreach ($schema['oneOf'] as $index=>$branch) {
        if (!growthOwnerFormIsObject($branch)) {$fallback=$index;continue;}
        $properties=(array)$branch['properties'];
        if (array_diff_key($fields,$properties)||array_diff($branch['required']??[],array_keys($fields))) continue;
        foreach ($fields as $key=>$part) {
            if (isset($properties[$key]['enum'])&&!in_array($part,$properties[$key]['enum'],true)) continue 2;
        }
        return $index;
    }
    return $fallback;
}
function growthOwnerFormChoiceFields(array $schema,string $name,array $value,bool $required): string {
    $selected=is_string($value['variant']??null)?$value['variant']:'';
    $html='<div class="field-grid" data-union><label class="field wide"><span>Type'.($required?' *':'').'</span>'.
        '<select name="'.growthOwnerEscape($name).'[variant]" data-union-select'.($required?' required':'').'><option value="">Choose type</option>';
    foreach ($schema['oneOf'] as $i=>$branch)
        $html.='<option value="'.$i.'"'.((string)$i===$selected?' selected':'').'>'.growthOwnerEscape(growthOwnerVariantLabel($branch,$i)).'</option>';
    $html.='</select></label>';
    foreach ($schema['oneOf'] as $i=>$branch) {
        $active=(string)$i===$selected;
        $prefix=$name.'[choices]['.$i.']';
        $current=$value['choices'][$i]??null;
        $html.='<fieldset class="variant-fields wide" data-union-branch="'.$i.'"'.($active?'':' hidden disabled').'>';
        if (growthOwnerFormIsObject($branch))
            $html.=growthOwnerFormFields($branch,$prefix,is_array($current)?$current:growthOwnerFormInitialValues($branch),true);
        else
            $html.='<label class="field"><span>Definition JSON</span><textarea name="'.growthOwnerEscape($prefix).'" rows="5" required>'.growthOwnerEscape(is_string($current)?$current:'').'</textarea></label>';
        $html.='</fieldset>';
    }
    return $html.'</div>';
}
function growthOwnerFormRepeatItem(array $schema,string $prefix,array $value=[]): string {
    return '<div class="repeat-item" data-repeat-row>'.growthOwnerFormFields(growthOwnerFormItemSchema($schema),$prefix,$value,true).
        '<button class="secondary" type="button" data-repeat-remove>Remove item</button></div>';
}
function growthOwnerFormRepeatFields(array $schema,string $name,array $value,bool $required): string {
    $items=$value['items']??[];
    if (!is_array($items)) $items=[];
    if (!$items&&$required&&!array_key_exists('items',$value)) $items=[[]];
    $items=array_values($items);
    $token='__item_'.bin2hex(random_bytes(6)).'__';
    $html='<div data-repeat data-next="'.count($items).'" data-token="'.$token.'"><div data-repeat-items>';
    foreach ($items as $i=>$item) $html.=growthOwnerFormRepeatItem($schema['items'],$name.'[items]['.$i.']',is_array($item)?$item:[]);
    $html.='</div>';
    $html.=$required?growthOwnerHidden([$name.'[_form_include]'=>'1']):
        '<label class="choice"><input type="checkbox" name="'.growthOwnerEscape($name).'[_form_include]" value="1"'.
        (($value['_form_include']??null)==='1'?' checked':'').'><span>Include this list even if empty</span></label>';
    return $html.'<template data-repeat-template>'.growthOwnerFormRepeatItem($schema['items'],$name.'[items]['.$token.']').
        '</template><button class="secondary" type="button" data-repeat-add>Add item</button></div>';
}
function growthOwnerFormNativeDraft(array $schema): bool {
    static $native=null;
    $native??=growthApiOperationSchemas()['preview']['properties']->draft;
    return $schema===$native;
}
function growthOwnerDraftPresentationSchema(stdClass $draft): array {
    $fields=[];
    foreach (get_object_vars($draft) as $key=>$value) {
        // Existing identities and retained terms are not ordinary authoring
        // controls; the full exact request remains available in Advanced.
        if (!preg_match('/^[a-z][a-z0-9_]*$/D',$key)||in_array($key,['id','mode','revision','original_remaining','audience_type','audience_user_id','target_type','target_id'],true)) continue;
        if ($key==='definition') $fields[$key]=growthApiAudienceDefinition();
        elseif (is_bool($value)) $fields[$key]=['type'=>'boolean'];
        elseif (is_int($value)) $fields[$key]=['type'=>'integer'];
        elseif (is_string($value)) $fields[$key]=['type'=>'string','owner_exact_text'=>true];
        else $fields[$key]=['type'=>'object','nullable'=>true,'description'=>'Exact Native value in JSON. Preserve the returned structure and explicit null values.'];
    }
    return growthApiObject($fields,array_keys($fields));
}
function growthOwnerDraftFields(string $name,array $value): string {
    $base=$value['_native_base']??null;
    if (!is_string($base)) return '';
    try {$draft=growthOwnerConsoleObject($base);}catch(Throwable) {return '';}
    $schema=growthOwnerDraftPresentationSchema($draft);
    $edits=is_array($value['edits']??null)?$value['edits']:growthOwnerFormValue($schema,$draft);
    if (!is_array($edits)) {
        $edits=[];
        foreach ((array)$schema['properties'] as $key=>$field)
            $edits[$key]=growthOwnerFormValue($field,$draft->$key);
    }
    $html='<div class="draft-editor"><div class="draft-identity"><strong>'.growthOwnerEscape(growthOwnerLabel((string)($draft->mode??'Native draft'))).'</strong>'.
        '<span>'.growthOwnerEscape(isset($draft->id)?'Native ID '.$draft->id:'New working definition').'</span></div>'.
        growthOwnerHidden([$name.'[_native_base]'=>$base]).
        '<p class="muted">Edit the working definition returned by Native. Preview prepares a durable operation, without applying it.</p>'.
        growthOwnerFormFields($schema,$name.'[edits]',$edits).
        growthOwnerDetails('Original Native definition and identity',$draft).'</div>';
    return $html;
}
function growthOwnerDraftRead(array $value): stdClass {
    if (!is_string($value['_native_base']??null)||!is_array($value['edits']??null))
        throw new RuntimeException('owner_request_parameter_invalid');
    $draft=growthOwnerConsoleObject($value['_native_base']);
    $changes=growthOwnerFormRead(growthOwnerDraftPresentationSchema($draft),$value['edits']);
    foreach (get_object_vars($changes) as $key=>$part) $draft->$key=$part;
    return $draft;
}
function growthOwnerFormValue(array $schema,mixed $value): mixed {
    if (growthOwnerFormNativeDraft($schema)&&$value instanceof stdClass&&property_exists($value,'id')&&property_exists($value,'mode')&&property_exists($value,'revision')) {
        $fields=growthOwnerDraftPresentationSchema($value);
        $edits=[];
        foreach ((array)$fields['properties'] as $key=>$field) $edits[$key]=growthOwnerFormValue($field,$value->$key);
        return ['_native_base'=>growthJson($value),'edits'=>$edits];
    }
    if ($schema['owner_exact_text']??false) return ['_text'=>(string)$value];
    $schema=growthOwnerFormPresentationSchema($schema);
    if (growthOwnerFormUnion($schema)) {
        $i=growthOwnerFormUnionIndex($schema,$value);
        if ($i===null) return growthJson($value);
        return ['variant'=>(string)$i,'choices'=>[$i=>growthOwnerFormValue($schema['oneOf'][$i],$value)]];
    }
    if (growthOwnerFormRepeater($schema)&&is_array($value))
        return ['_form_include'=>'1','items'=>array_map(static fn($item)=>['value'=>growthOwnerFormValue($schema['items'],$item)],$value)];
    if (growthOwnerFormIsObject($schema)) {
        if (!is_array($value)&&!is_object($value)) return growthJson($value);
        if (array_diff_key((array)$value,(array)$schema['properties'])) return growthJson($value);
        $out=['_form_include'=>'1'];
        foreach ((array)$schema['properties'] as $key=>$child)
            if (array_key_exists($key,(array)$value)) $out[$key]=growthOwnerFormValue($child,((array)$value)[$key]);
        return $out;
    }
    if (growthOwnerFormIsList($schema)&&!isset($schema['items']['enum'])&&is_array($value)) {
        foreach ($value as $item)
            if (is_string($item)&&($item===''||str_contains($item,"\n")||str_contains($item,"\r"))) return growthJson($value);
        return ['_form_include'=>'1','lines'=>implode("\n",array_map(static fn($x)=>is_string($x)?$x:growthJson($x),$value))];
    }
    if (growthOwnerFormIsList($schema)&&isset($schema['items']['enum'])&&is_array($value)) {
        $encoded=array_map('growthJson',$value);
        if (count(array_unique($encoded))!==count($encoded)||array_diff($encoded,array_map('growthJson',$schema['items']['enum'])))
            return ['_exact_json'=>growthJson($value)];
        return $encoded+['_form_include'=>'1'];
    }
    if (($schema['type']??null)==='string'&&!isset($schema['enum'])&&$value==='') return ['_exact_json'=>'""'];
    if (isset($schema['enum'])||($schema['type']??null)==='boolean'||($schema['nullable']??false)||isset($schema['oneOf'])||isset($schema['anyOf'])||$value===null||
        !is_scalar($value)) return growthJson($value);
    return (string)$value;
}
function growthOwnerFormInitialValues(array $schema): array {
    $p=(array)($schema['properties']??[]);
    $operation=$p['operation']['enum']??[];
    $action=$p['action']['enum']??[];
    $values=[];
    if (isset($p['operation_id'])&&in_array('operation_id',$schema['required']??[],true)&&
        ($operation===['preview']||($operation&&$action===['preview']))) $values['operation_id']=bin2hex(random_bytes(16));
    if (isset($p['plan_id'])&&$action===['plan_prepare']) $values['plan_id']=bin2hex(random_bytes(16));
    return $values;
}
function growthOwnerFormFields(array $schema,string $prefix,array $values=[],bool $requiredParent=true): string {
    $html='<div class="field-grid">';
    foreach ((array)($schema['properties']??[]) as $key=>$field) {
        $required=in_array($key,$schema['required']??[],true)&&$requiredParent;
        $name=$prefix.'['.$key.']';
        $value=$values[$key]??null;
        $label=growthOwnerLabel((string)$key);
        $path=' data-schema-path="'.growthOwnerEscape($name).'"';
        if (growthOwnerFormNativeDraft($field)&&is_array($value)&&isset($value['_native_base'])) {
            $html.='<div class="field wide"'.$path.'>'.growthOwnerDraftFields($name,$value).'</div>';
            continue;
        }
        if (($field['owner_exact_text']??false)&&is_array($value)&&array_key_exists('_text',$value)) {
            $html.='<label class="field"'.$path.'><span>'.growthOwnerEscape($label).'</span><input name="'.growthOwnerEscape($name).'[_text]" value="'.growthOwnerEscape($value['_text']).'"></label>';
            continue;
        }
        if (is_array($value)&&isset($value['_exact_json'])) {
            $html.='<label class="field wide"'.$path.'><span>'.growthOwnerEscape($label).' (exact JSON)</span><textarea name="'.growthOwnerEscape($name).'[_exact_json]" rows="2" required>'.growthOwnerEscape($value['_exact_json']).'</textarea></label>';
            continue;
        }
        $field=growthOwnerFormPresentationSchema($field);
        $structured=growthOwnerFormIsObject($field)||growthOwnerFormUnion($field)||growthOwnerFormRepeater($field);
        if (($structured||growthOwnerFormIsList($field))&&is_string($value)) {
            $html.='<label class="field wide"'.$path.'><span>'.growthOwnerEscape($label).($required?' *':'').'</span>'.
                '<textarea name="'.growthOwnerEscape($name).'" rows="5"'.($required?' required':'').'>'.growthOwnerEscape($value).'</textarea>'.
                '<small class="help">Exact JSON input retained for repair.</small></label>';
            continue;
        }
        if (growthOwnerFormUnion($field)||growthOwnerFormRepeater($field)) {
            $children=is_array($value)?$value:[];
            $html.='<details class="field-group wide"'.$path.($required||growthOwnerFormHasInput(array_diff_key($children,['_form_include'=>true]))?' open':'').'><summary>'.
                growthOwnerEscape($label).($required?' *':'').'</summary>'.
                (growthOwnerFormUnion($field)?growthOwnerFormChoiceFields($field,$name,$children,$required):
                    growthOwnerFormRepeatFields($field,$name,$children,$required)).
                (isset($field['description'])?'<small class="help">'.growthOwnerEscape($field['description']).'</small>':'').'</details>';
            continue;
        }
        if (growthOwnerFormIsObject($field)) {
            $children=is_array($value)?$value:[];
            $html.='<details class="field-group wide"'.$path.($required||growthOwnerFormHasInput(array_diff_key($children,['_form_include'=>true]))?' open':'').'><summary>'.
                growthOwnerEscape($label).($required?' *':'').'</summary>'.
                growthOwnerFormFields($field,$name,$children,$required).
                ($required?growthOwnerHidden([$name.'[_form_include]'=>'1']):
                    '<label class="choice"><input type="checkbox" name="'.growthOwnerEscape($name).'[_form_include]" value="1"'.
                    (($children['_form_include']??null)==='1'?' checked':'').'><span>Include this object even if empty</span></label>').'</details>';
            continue;
        }
        $type=$field['type']??'object';
        $description=$field['description']??null;
        $escaped=growthOwnerEscape($name);
        if (growthOwnerFormIsList($field)&&isset($field['items']['enum'])) {
            $html.='<fieldset class="choice-field wide"'.$path.'><legend>'.growthOwnerEscape($label).($required?' *':'').'</legend><div class="choice-grid">';
            $selected=is_array($value)?array_values(array_diff_key($value,['_form_include'=>true])):[];
            $options=[];
            foreach ($field['items']['enum'] as $option) $options[growthJson($option)]=$option;
            // Preserve authored order for ordered arrays such as report metrics.
            $ordered=[];
            foreach ($selected as $encoded) if (is_string($encoded)&&array_key_exists($encoded,$options)) $ordered[$encoded]=$options[$encoded];
            foreach ($ordered+$options as $encoded=>$option) {
                $encoded=(string)$encoded;
                $html.='<label class="choice"><input type="checkbox" name="'.$escaped.'[]" value="'.growthOwnerEscape($encoded).'"'.
                    (in_array($encoded,$selected,true)?' checked':'').'><span>'.growthOwnerEscape(is_string($option)?growthOwnerLabel($option):$encoded).'</span></label>';
            }
            $html.='</div>'.
                ($required?growthOwnerHidden([$name.'[_form_include]'=>'1']):
                '<label class="choice explicit-value"><input type="checkbox" name="'.$escaped.'[_form_include]" value="1"'.
                (is_array($value)&&($value['_form_include']??null)==='1'?' checked':'').'><span>Include an empty selection</span></label>').
                (is_string($description)?'<small class="help">'.growthOwnerEscape($description).'</small>':'').'</fieldset>';
            continue;
        }
        $isList=growthOwnerFormIsList($field);
        $isComplex=!isset($field['enum'])&&!$isList&&(!in_array($type,['string','number','integer','boolean'],true)||($field['nullable']??false)||isset($field['oneOf'])||isset($field['anyOf']));
        $html.='<label class="field'.($isList||$isComplex?' wide':'').'"'.$path.'><span>'.growthOwnerEscape($label).($required?' *':'').'</span>';
        $lines=$isList&&is_array($value)&&is_string($value['lines']??null)?$value['lines']:null;
        $value=is_string($value)?$value:null;
        if (isset($field['enum'])||$type==='boolean'&&!$isComplex) {
            $options=$field['enum']??[true,false];
            if ($value===null&&$required&&count($options)===1) $value=growthJson($options[0]);
            $html.='<select name="'.$escaped.'"'.($required?' required':'').'><option value="">'.($required?'Choose':'Not supplied').'</option>';
            if ($value!==null&&$value!==''&&!in_array($value,array_map('growthJson',$options),true))
                $html.='<option value="'.growthOwnerEscape($value).'" selected>Invalid value: '.growthOwnerEscape($value).'</option>';
            foreach ($options as $option) {
                $encoded=growthJson($option);
                $html.='<option value="'.growthOwnerEscape($encoded).'"'.($encoded===$value?' selected':'').'>'.growthOwnerEscape(is_bool($option)?($option?'Yes':'No'):(is_string($option)?growthOwnerLabel($option):$encoded)).'</option>';
            }
            $html.='</select>';
        } elseif ($isList||$isComplex) {
            $lineMode=$isList&&($lines!==null||$value===null);
            $html.='<textarea name="'.$escaped.($lineMode?'[lines]':'').'" rows="3"'.(($required&&(!$lineMode||($field['minItems']??0)>0))?' required':'').'>'.growthOwnerEscape($lineMode?($lines??''):($value??'')).'</textarea>'.
                '<small class="help">'.($lineMode?'One value per line.':'Structured JSON; use explicit null where supported.').'</small>';
        } else {
            $isTime=$type==='integer'&&in_array($key,['start','end_exclusive'],true);
            $html.='<input name="'.$escaped.'" type="'.($type==='string'||$isTime||($value!==null&&$value!==''&&!is_numeric($value))?'text':'number').'"'.
                ($type==='number'?' step="any"':'').($required?' required':'').
                (isset($field['default'])&&is_scalar($field['default'])?' placeholder="'.growthOwnerEscape(is_bool($field['default'])?($field['default']?'true':'false'):$field['default']).'"':'').
                ' value="'.growthOwnerEscape($value??'').'">'.
                ($isTime?'<small class="help">Unix seconds or UTC date/time (YYYY-MM-DD HH:MM:SS).</small>':'');
        }
        if (is_string($description)) $html.='<small class="help">'.growthOwnerEscape($description).'</small>';
        $html.='</label>';
        if ($isList&&!isset($field['items']['enum'])&&$lineMode)
            $html.=$required?growthOwnerHidden([$name.'[_form_include]'=>'1']):
                '<label class="choice wide explicit-value"><input type="checkbox" name="'.$escaped.'[_form_include]" value="1"'.
                (is_array($values[$key]??null)&&($values[$key]['_form_include']??null)==='1'?' checked':'').'><span>Include an empty list</span></label>';
    }
    return $html.'</div>';
}
function growthOwnerFormScalar(array $schema,string $value,string $key): mixed {
    if (isset($schema['enum'])||($schema['nullable']??false)||isset($schema['oneOf'])||isset($schema['anyOf'])) return json_decode($value,false,512,JSON_THROW_ON_ERROR);
    $type=$schema['type']??'object';
    if ($type==='string') return $value;
    if ($type==='integer'&&in_array($key,['start','end_exclusive'],true)&&preg_match('/^\d{4}-\d{2}-\d{2}(?:[ T]\d{2}:\d{2}(?::\d{2})?)?$/D',$value)) {
        $text=str_replace('T',' ',$value);
        $format=match(strlen($text)) {10=>'Y-m-d',16=>'Y-m-d H:i',19=>'Y-m-d H:i:s',default=>null};
        $date=$format===null?false:DateTimeImmutable::createFromFormat('!'.$format,$text,new DateTimeZone('UTC'));
        if ($date===false||$date->format($format)!==$text) throw new RuntimeException('owner_request_invalid_datetime');
        return $date->getTimestamp();
    }
    return json_decode($value,false,512,JSON_THROW_ON_ERROR);
}
function growthOwnerFormHasInput(mixed $value): bool {
    if (is_string($value)) return $value!=='';
    if (is_array($value)) {
        foreach ($value as $child) if (growthOwnerFormHasInput($child)) return true;
    }
    return false;
}
function growthOwnerFormRead(array $schema,array $values): stdClass {
    $out=new stdClass();
    $properties=(array)($schema['properties']??[]);
    unset($values['_form_include']);
    if (array_diff_key($values,$properties)) throw new RuntimeException('owner_request_parameter_invalid');
    foreach ($properties as $key=>$original) {
        $field=growthOwnerFormPresentationSchema($original);
        $required=in_array($key,$schema['required']??[],true);
        $value=$values[$key]??null;
        if (is_array($value)&&array_key_exists('_exact_json',$value)) {
            if (!is_string($value['_exact_json'])) throw new RuntimeException('owner_request_parameter_invalid');
            $out->$key=json_decode($value['_exact_json'],false,512,JSON_THROW_ON_ERROR);
            continue;
        }
        if (($original['owner_exact_text']??false)&&is_array($value)&&is_string($value['_text']??null)) {
            $out->$key=$value['_text'];continue;
        }
        if (growthOwnerFormNativeDraft($original)&&is_array($value)&&isset($value['_native_base'])) {
            $out->$key=growthOwnerDraftRead($value);continue;
        }
        if (!growthOwnerFormHasInput($value)) {
            if ($required) throw new RuntimeException('owner_request_field_required');
            continue;
        }
        // Exact JSON composite inputs are also accepted. This is important for
        // repair and for schemas that cannot represent every explicit value.
        if (is_string($value)&&(growthOwnerFormIsObject($field)||growthOwnerFormUnion($field)||
            growthOwnerFormRepeater($field)||growthOwnerFormIsList($field))) {
            $out->$key=json_decode($value,false,512,JSON_THROW_ON_ERROR);
            continue;
        }
        if (growthOwnerFormUnion($field)) {
            $i=$value['variant']??null;
            if (!is_array($value)||!is_string($i)||!ctype_digit($i)||!isset($field['oneOf'][(int)$i]))
                throw new RuntimeException('owner_request_field_required');
            $branch=$field['oneOf'][(int)$i];$data=$value['choices'][(int)$i]??null;
            if (growthOwnerFormIsObject($branch)) {
                if (!is_array($data)) throw new RuntimeException('owner_request_parameter_invalid');
                $out->$key=growthOwnerFormRead($branch,$data);
            } else {
                if (!is_string($data)||$data==='') throw new RuntimeException('owner_request_field_required');
                $out->$key=json_decode($data,false,512,JSON_THROW_ON_ERROR);
            }
        } elseif (growthOwnerFormRepeater($field)) {
            if (!is_array($value)||isset($value['items'])&&!is_array($value['items'])) throw new RuntimeException('owner_request_parameter_invalid');
            $items=[];
            foreach ($value['items']??[] as $item) {
                if (!is_array($item)) throw new RuntimeException('owner_request_parameter_invalid');
                $items[]=growthOwnerFormRead(growthOwnerFormItemSchema($field['items']),$item)->value;
            }
            $out->$key=$items;
        } elseif (growthOwnerFormIsObject($field)) {
            if (!is_array($value)) throw new RuntimeException('owner_request_parameter_invalid');
            $child=growthOwnerFormRead($field,$value);
            if (get_object_vars($child)||$required||($value['_form_include']??null)==='1') $out->$key=$child;
        } elseif (growthOwnerFormIsList($field)&&isset($field['items']['enum'])) {
            if (!is_array($value)) throw new RuntimeException('owner_request_parameter_invalid');
            unset($value['_form_include']);
            if (!array_is_list($value)) throw new RuntimeException('owner_request_parameter_invalid');
            $out->$key=array_map(static function($item) {
                if (!is_string($item)) throw new RuntimeException('owner_request_parameter_invalid');
                return json_decode($item,false,512,JSON_THROW_ON_ERROR);
            },$value);
        } elseif (growthOwnerFormIsList($field)) {
            if (!is_array($value)||!is_string($value['lines']??null)) throw new RuntimeException('owner_request_parameter_invalid');
            $items=array_values(array_filter(preg_split('/\r\n|\r|\n/',$value['lines']),static fn($line)=>$line!==''));
            $out->$key=array_map(static fn($line)=>growthOwnerFormScalar($field['items'],$line,''),$items);
        } elseif (is_string($value)) $out->$key=growthOwnerFormScalar($field,$value,(string)$key);
        else throw new RuntimeException('owner_request_parameter_invalid');
    }
    return $out;
}
function growthOwnerFormRequest(string $command,string $method,?array $schema,array $post,string $prefix): array {
    if (($post['form_complete']??null)!=='1') throw new RuntimeException('owner_request_incomplete');
    $input=array_intersect_key($post,array_flip(['instance','days','campaign']));
    $input['command']=$command;$input['method']=$method;
    if ($schema!==null) {
        $values=$post[$prefix]??[];
        if (!is_array($values)||!growthOwnerFormIsObject($schema)) throw new RuntimeException('owner_request_schema_unavailable');
        $input[$method==='GET'?'query':'body']=growthOwnerFormRead($schema,$values);
    }
    return growthOwnerConsoleRequest($input);
}
