<?php
declare(strict_types=1);
require_once __DIR__.'/owner_trials.php';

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
/** Shared presentation only. Exact JSON remains available for arbitrary
 * nesting, future source vocabulary and unsupported guided shapes. */
function growthOwnerConditionLeaf(string $name,array $fields=[],array $required=[]): array {
    return growthApiObject(['kind'=>growthApiEnum([$name]),
        'negated'=>['type'=>'boolean','enum'=>[true],'description'=>'Omit for ordinary matching; Yes negates TRUE/FALSE while retaining UNKNOWN.']]+$fields,
        ['kind',...$required])+['title'=>match($name) {
            'everyone'=>'Everyone','users'=>'Customer IDs','segment_ref'=>'Saved groups',default=>growthOwnerLabel($name)
        }];
}
function growthOwnerConditionUnion(array $leaves,array $exact,string $description): array {
    $group=growthApiObject(['kind'=>growthApiEnum(['all','any']),
        'negated'=>['type'=>'boolean','enum'=>[true]],
        'conditions'=>growthApiList(['oneOf'=>[...$leaves,$exact]])+['minItems'=>1]],['kind','conditions'])+
        ['title'=>'Combine conditions (ALL / ANY)','description'=>growthApiAudienceVocabulary()['composition']];
    return ['oneOf'=>[...$leaves,$group,$exact],'owner_choice_label'=>'Condition type','description'=>$description];
}
function growthOwnerCommercialConditionSchema(string $domain): array {
    $leaves=[growthOwnerConditionLeaf('everyone')];
    $comparison=['operator'=>growthApiEnum(['at_least','at_most','exactly','between']),'value'=>growthApiInteger(),'upper'=>growthApiInteger()];
    $bool=['type'=>'boolean'];$true=$bool+['enum'=>[true]];
    foreach (growthApiCommercialConditionVocabulary()[$domain] as $name=>$type) {
        $unit=match($type) {'seconds'=>'Seconds','bytes'=>'Bytes','percent'=>'Percent','toman'=>'Toman','number'=>'Quantity',default=>null};
        if ($unit!==null) {
            $fields=$comparison;
            $fields['value']['owner_label']='Value ('.$unit.')';$fields['upper']['owner_label']='Upper ('.$unit.', for between)';
            $leaf=growthOwnerConditionLeaf($name,$fields,['operator','value']);
        } elseif ($type==='bool') $leaf=growthOwnerConditionLeaf($name,['value'=>$bool],['value']);
        elseif ($type==='instant') $leaf=growthOwnerConditionLeaf($name,['value'=>growthApiInteger(1)+['owner_label'=>'UTC epoch seconds']],['value']);
        elseif (in_array($type,['methods','networks'],true)) $leaf=growthOwnerConditionLeaf($name,['value'=>growthApiList(['type'=>'string'])+[
            'owner_label'=>$type==='methods'?'Registered method keys':'Registered network keys',
            'description'=>'One exact Native registry key per line. Inspect installed source capabilities; these are not availability assertions.']],['value']);
        else {
            $value=['type'=>'object','description'=>'Exact Native activity leaf, including its verified metrics, measure, comparison and optional payment/calendar evidence.'];
            $fields=['value'=>$value];$required=['value'];
            if ($name==='subject_activity') {
                $fields+=['identity'=>growthApiEnum(['reference','physical']),
                    'continuous'=>$true,'reset_on_end'=>$true,
                    'admission'=>['type'=>'object','description'=>'Exact historical subject-condition tree, without recursive subject-history predicates.']];
                $required[]='identity';
            }
            $leaf=growthOwnerConditionLeaf($name,$fields,$required);
        }
        $leaves[]=$leaf;
    }
    $description=match($domain) {
        'subject'=>'Target subscription only, not another order belonging to the customer. Missing live or historical proof stays unknown.',
        default=>'Proposed transaction only. Native compares original purchased units and selected payment evidence, not customer membership.'
    };
    return growthOwnerConditionUnion($leaves,['type'=>'object','title'=>'Complete Native conditions (JSON)'],$description);
}
/** Presentation of the released pattern shape; Native validates and selects
 * the actual threshold, cadence, history, scope and effects. */
function growthOwnerBenefitPatternSchema(string $mode): array {
    $num=growthApiInteger();$positive=growthApiInteger(1);
    $exact=['type'=>'object','title'=>'Exact Native definition (JSON)'];
    $money=growthApiObject(['type'=>growthApiEnum(['amount','percent']),'amount'=>$positive,'cap'=>$num],['type','amount']);
    $effects=['money'=>$money];
    if (!in_array($mode,['reward','topup'],true)) $effects+=['days'=>$exact,'volume'=>$exact];
    $tier=growthApiObject(['threshold'=>$num,'effects'=>growthApiObject($effects)],['threshold','effects']);
    $cadence=growthApiObject(['kind'=>growthApiEnum(['once','every','milestones']),
        'interval'=>$positive,'cycle'=>growthApiObject(['anchor'=>$positive,'seconds'=>$positive],['anchor','seconds'])],['kind']);
    $pattern=growthApiObject(['kind'=>growthApiEnum(['tiers']),
        'metric'=>growthApiEnum($mode==='topup'?['price','history']:['price','quantity','days','volume','history']),
        'tiers'=>growthApiList($tier)+['minItems'=>1],'maximum'=>$num,
        'history'=>$exact+['description'=>'Exact Native verified history basis (without comparison); not an audience filter.'],
        'candidate'=>['type'=>'boolean','enum'=>[true]],'cadence'=>$cadence],['kind','metric','tiers']);
    return ['oneOf'=>[$pattern+['title'=>'Threshold tiers and cadence'],$exact],
        'owner_choice_label'=>'Benefit pattern definition','description'=>'Native selects the highest qualifying tier; effects are not accumulated. History and cadence require supporting source evidence.'];
}
function growthOwnerPromotionConfigSchema(string $mode): array {
    $service=in_array($mode,['campaign','coupon','reward'],true);
    $id=growthApiInteger(1);$text=['type'=>'string','owner_exact_text'=>true];
    $exact=['type'=>'object','description'=>'Exact Native value in JSON.'];
    $fields=['segments'=>growthApiList($id)+['owner_label'=>'Customer group IDs']];
    $required=[];
    if ($service) {
        $fields=['routes'=>growthApiList(growthApiEnum(['standard','custom','renew','auto_renew','day','volume'])),
            'stack'=>['type'=>'boolean']]+$fields+[
            'scope'=>growthApiObject(['servers'=>growthApiList($id),'plans'=>growthApiList($id),'categories'=>growthApiList($id)]),
            'subject_conditions'=>['type'=>'object','owner_commercial_domain'=>'subject','owner_label'=>'Target subscription conditions'],
            'transaction_conditions'=>['type'=>'object','owner_commercial_domain'=>'transaction','owner_label'=>'Transaction conditions'],
            'subject_limit'=>growthApiInteger(),'public_title'=>$text,'public_description'=>$text,
            'benefit_pattern'=>growthOwnerBenefitPatternSchema($mode)];
        if ($mode==='reward') $fields['reward_delivery']=growthApiEnum(['per_item'])+['description'=>'Omit for full successful operation; per item permits Native-verified partial completion.'];
        else $fields+=['volume'=>$exact,'days'=>$exact];
        $required=['routes','stack'];
        if ($mode==='campaign') {
            $fields['trial']=$exact+['owner_label'=>'Trial benefit','owner_trial_benefit'=>true];
            $fields['authoring']=$exact+['owner_advanced_field'=>true];
        }
        else $fields['campaign_id']=$id;
    } else {
        $fields+=['audience'=>['type'=>'object','nullable'=>true,'owner_retained'=>true],'campaign_id'=>$id];
        if ($mode==='topup') $fields+=['transaction_conditions'=>['type'=>'object','owner_commercial_domain'=>'topup','owner_label'=>'Transaction conditions'],'benefit_pattern'=>growthOwnerBenefitPatternSchema($mode)];
    }
    return ['oneOf'=>[growthApiObject($fields,$required)+['title'=>'Customer groups, subscription & transaction terms'],
        ['type'=>'object','title'=>'Complete Native configuration (JSON)']],
        'owner_exact_nonobject'=>true,'owner_label'=>'Commercial configuration','owner_choice_label'=>'Definition format',
        'description'=>'Customer membership and target subscription/transaction conditions are separate. Newer fields require a supporting installed Native source. Inspect its capabilities before authoring. Exact JSON preserves any other fields.'];
}
function growthOwnerFormPresentationSchema(array $schema): array {
    if (isset($schema['owner_commercial_domain'])) return growthOwnerCommercialConditionSchema($schema['owner_commercial_domain']);
    $stage=($schema['owner_stage_conditions']??false)===true;
    if (!$stage&&$schema!==growthApiAudienceDefinition()) return $schema;
    $v=growthApiAudienceVocabulary();
    $id=growthApiInteger(1);$num=growthApiInteger();
    $kind=static fn(string $name,array $fields=[],array $required=[]): array=>growthOwnerConditionLeaf($name,$fields,$required);
    $scope=growthApiObject(['servers'=>growthApiList($id),'plans'=>growthApiList($id),'categories'=>growthApiList($id)])+
        ['description'=>$v['scope']['meaning']];
    $period=['oneOf'=>[
        growthApiObject(['kind'=>growthApiEnum(['rolling']),'seconds'=>$id],['kind','seconds']),
        growthApiObject(['kind'=>growthApiEnum(['absolute']),'from'=>$id,'to'=>$id],['kind','from','to'])
    ],'description'=>$v['period']['meaning']];
    $paymentScope=growthApiObject(['methods'=>growthApiList(['type'=>'string']),'networks'=>growthApiList(['type'=>'string'])]);
    $activityPayment=$paymentScope;$activityPayment['properties']=(object)((array)$paymentScope['properties']+['origins'=>growthApiList(['type'=>'string'])]);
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
        $kind('trial_received')+['description'=>'Acknowledged public trial delivery only.'],
        $kind('trial_offer_received',['offer_id'=>$id,'round'=>$id])+['description'=>'Acknowledged group trial delivery. Choose an offer before specifying a round. Combine with public trial using ANY for either source.'],
        $kind('trial_claimed',['offer_id'=>$id,'round'=>$id],['offer_id','round'])+['description'=>'Includes claims awaiting service. Negate to exclude everyone who claimed that round.'],
        $kind('abandoned_buy',['days'=>$num]),
        $kind('subscription',['status'=>growthApiEnum($v['subscription_status']),'days'=>$id,
            'scope'=>$scope],['status']),
        $kind('activity',['metrics'=>growthApiList(growthApiEnum($v['activity_metrics']))+['minItems'=>1],
            'measure'=>growthApiEnum($v['activity_measures'])]+$comparison+['period'=>$period,'scope'=>$scope,
                'payment'=>$activityPayment,'calendar'=>['type'=>'object','description'=>'Exact Native calendar filter (verified events only).'],
                'max_gap_seconds'=>$id,'break_metrics'=>growthApiList(['type'=>'string'])],
            ['metrics','measure','operator','value'])+['description'=>$v['units']],
        $kind('subscription_count',['status'=>growthApiEnum($v['subscription_count_status'])]+$comparison+['days'=>$id,'scope'=>$scope],
            ['status','operator','value']),
        $kind('promotion_use',['rules'=>growthApiList($id),'status'=>growthApiEnum($v['promotion_status'])]+$comparison+['period'=>$period],
            ['rules','status','operator','value']),
        $kind('broadcast_delivery',['broadcasts'=>growthApiList($id)]+$comparison+['period'=>$period],
            ['broadcasts','operator','value'])
    ];
    foreach ($v['lifecycle'] as $name=>$vocabulary) foreach (['current','event'] as $basis) {
        $fields=['basis'=>growthApiEnum([$basis]),'status'=>growthApiEnum($vocabulary[$basis])]+$comparison+
            ['scope'=>$scope,'routes'=>growthApiList(growthApiEnum($vocabulary['routes']))];
        if ($basis==='event') $fields['period']=$period;
        if ($name==='payment_lifecycle') $fields['payment']=$paymentScope;
        $leaf=$kind($name,$fields,['basis','status','operator','value']);
        $leaf['title']=growthOwnerLabel($name).' / '.($basis==='event'?'Verified event':'Current state');
        $leaves[]=$leaf;
    }
    if ($stage) {
        $reference=['type'=>'string','owner_label'=>'Earlier stage key'];
        $leaves[]=$kind('stage_ack',['stage'=>$reference],['stage'])+['description'=>'Positive Native delivery acknowledgment for an earlier stage.'];
        $leaves[]=$kind('stage_no_success',['stage'=>$reference,'metrics'=>growthApiList(growthApiEnum(['buy','renew','volume','time']))],['stage','metrics']);
        $leaves[]=$kind('campaign_unused');
        $leaves[]=$kind('campaign_eligible');
    }
    $exact=array_diff_key($schema,['owner_stage_conditions'=>true])+['title'=>$stage?'Exact conditions (JSON)':'Complete Native audience (JSON)'];
    return growthOwnerConditionUnion($leaves,$exact,$schema['description']);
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
    if ($value===null) foreach ($schema['oneOf'] as $i=>$branch) if ($branch['nullable']??false) return $i;
    if (!is_object($value)&&!is_array($value)) return null;
    $fields=(array)$value;$fallback=null;
    foreach ($schema['oneOf'] as $index=>$branch) {
        if (!growthOwnerFormIsObject($branch)) {$fallback=$index;continue;}
        if (($schema['owner_exact_nonobject']??false)&&is_array($value)&&array_is_list($value)) continue;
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
    $original=$schema;unset($original['owner_label']);
    $commercial=$original==growthApiCommercialRequest()||$original==growthApiCommercialRequest(true);
    $label=growthOwnerEscape($commercial?'Commercial route':($schema['owner_choice_label']??'Definition type'));
    $html='<div class="field-grid" data-union><label class="field wide"><span>'.$label.($required?' *':'').'</span>'.
        '<select name="'.growthOwnerEscape($name).'[variant]" data-union-select'.($required?' required':'').'><option value="">'.($commercial?'Choose route':'Choose definition').'</option>';
    foreach ($schema['oneOf'] as $i=>$branch)
        $html.='<option value="'.$i.'"'.((string)$i===$selected?' selected':'').'>'.growthOwnerEscape(growthOwnerVariantLabel($branch,$i)).'</option>';
    $html.='</select></label>';
    foreach ($schema['oneOf'] as $i=>$branch) {
        $active=(string)$i===$selected;
        $prefix=$name.'[choices]['.$i.']';
        $current=$value['choices'][$i]??null;
        $html.='<fieldset class="variant-fields wide" data-union-branch="'.$i.'"'.($active?'':' hidden disabled').'>';
        if (growthOwnerFormIsObject($branch)) {
            $values=is_array($current)?$current:growthOwnerFormInitialValues($branch);
            if ($commercial) {
                $fields=(array)$branch['properties'];
                $requiredFields=array_intersect_key($fields,array_fill_keys($branch['required']??[],true));
                $optionalFields=array_diff_key($fields,$requiredFields);
                $html.=growthOwnerFormFields(array_replace($branch,['properties'=>(object)$requiredFields]),$prefix,$values,true);
                if ($optionalFields) {
                    $html.='<details class="field-group wide"'.(growthOwnerFormHasInput(array_intersect_key($values,$optionalFields))?' open':'').'><summary>Optional commercial inputs</summary>'.
                        growthOwnerFormFields(array_replace($branch,['properties'=>(object)$optionalFields,'required'=>[]]),$prefix,$values,true).'</details>';
                }
            } else $html.=growthOwnerFormFields($branch,$prefix,$values,true);
        }
        else
            $html.='<label class="field"><span>Definition JSON</span><textarea name="'.growthOwnerEscape($prefix).'" rows="5" required>'.growthOwnerEscape(is_string($current)?$current:(($branch['nullable']??false)?'null':'')).'</textarea></label>';
        $html.='</fieldset>';
    }
    return $html.'</div>';
}
function growthOwnerFormRepeatItem(array $schema,string $prefix,array $value=[]): string {
    if (($schema['owner_campaign_stage']??false)&&is_array($value['value']??null)) {
        $v=$value['value'];
        $title=$v['message']['title']['_text']??null;
        if (!is_string($title)||$title==='') $title='New or untitled stage';
        $revision=$v['revision']['_exact_json']??'null';
        $existing=$revision!=='null';
        $observation=is_string($v['key']??null)?($schema['owner_stage_observations'][$v['key']]??null):null;
        $state=$existing&&is_array($observation)&&growthJson($observation['revision']??null)===$revision&&is_string($observation['state']??null)
            ?$observation['state']:null;
        $terminal=in_array($state,['finished','ended','archived'],true);
        $label=!$existing?'New stage':($state===null?'Existing stage · state unknown':
            ($terminal?'Terminal · ':'Existing · ').growthOwnerLabel($state));
        $help=$terminal?'Keep this terminal definition unchanged. Its historical evidence remains retained. Copy as draft to edit an independent definition.':
            'Keep terminal stage definitions unchanged. Native checks the current stage state when you prepare the review.';
        return '<details class="repeat-item stage-editor" data-repeat-row><summary><strong data-stage-title>'.
            growthOwnerEscape($title).'</strong><small class="muted">'.growthOwnerEscape($label).'</small></summary>'.
            ($existing?'<p class="help">'.($state!==null?'State observed when loaded. ':'').$help.'</p>':'').
            growthOwnerFormFields($schema,$prefix.'[value]',is_array($v)?$v:[],true).
            '<button class="secondary" type="button" data-repeat-remove>Remove stage</button></details>';
    }
    $plan=($schema['owner_plan_step']??false)===true;
    $quote=$schema==growthApiCommercialRequest();
    $item=growthOwnerFormItemSchema($schema);
    if ($quote) $item['properties']->value+=['owner_label'=>'Customer quote request'];
    return '<div class="repeat-item" data-repeat-row>'.($plan?'<h3>Plan step</h3>':'').growthOwnerFormFields($item,$prefix,$value,true).
        '<button class="secondary" type="button" data-repeat-remove>'.($plan?'Remove step':'Remove item').'</button></div>';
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
    $stage=($schema['items']['owner_campaign_stage']??false)===true;
    if ($stage&&!isset($schema['owner_item_template']))
        return $html.'<small class="help">Load a working definition to add a stage, or use the exact request.</small></div>';
    $new=isset($schema['owner_item_template'])?['value'=>growthOwnerFormValue($schema['items'],$schema['owner_item_template'])]:[];
    return $html.'<template data-repeat-template>'.growthOwnerFormRepeatItem($schema['items'],$name.'[items]['.$token.']',$new).
        '</template><button class="secondary" type="button" data-repeat-add>'.($stage?'Add stage':(!empty($schema['items']['owner_plan_step'])?'Add step':'Add item')).'</button></div>';
}
function growthOwnerFormNativeDraft(array $schema): bool {
    static $native=null;
    $native??=growthApiOperationSchemas()['preview']['properties']->draft;
    return $schema===$native;
}
// This is a presentation adapter for the released promotion draft shape,
// not a quota calculator or a schedule validator. Native owns both.
function growthOwnerDraftPromotion(stdClass $draft): bool {
    return in_array($draft->mode??null,['campaign','coupon','gift','topup','reward'],true)
        &&(is_int($draft->original_remaining??null)||(property_exists($draft,'original_remaining')&&$draft->original_remaining===null))&&is_bool($draft->remaining_changed??null)
        &&is_bool($draft->schedule_changed??null);
}
function growthOwnerDraftField(mixed $value): array {
    if (is_bool($value)) return ['type'=>'boolean'];
    if (is_int($value)) return ['type'=>'integer'];
    if (is_string($value)) return ['type'=>'string','owner_exact_text'=>true];
    return ['type'=>'object','nullable'=>true,'description'=>'Exact Native value in JSON. Preserve the returned structure and explicit null values.'];
}
/** Reuse the common field and repeater owners; only the Native stage
 * message and immutable identities need presentation metadata. */
function growthOwnerStageSchema(?stdClass $template=null,array $observations=[]): array {
    $retained=['type'=>'object','nullable'=>true,'owner_retained'=>true];
    $nullable=['type'=>'integer','nullable'=>true,'owner_nullable_number'=>true];
    $message=growthApiObject([
        'mode'=>$retained,'id'=>$retained,'revision'=>$retained,
        'title'=>['type'=>'string','owner_exact_text'=>true],
        'group'=>['type'=>'string','owner_label'=>'Audience group','description'=>'campaign uses the parent audience; other values use Native group references.'],
        'purpose'=>growthApiEnum(['marketing','service']),
        'content'=>['type'=>'object','owner_stage_content'=>true,'owner_label'=>'Message content'],
        'buttons'=>['type'=>'object','nullable'=>true,'owner_advanced_field'=>true,'description'=>'Exact Native button definitions; null retains the default.'],
        'schedule'=>$retained,
        'tracking'=>$nullable+['owner_label'=>'Tracking seconds','owner_advanced_field'=>true],
        'attribution'=>$nullable+['owner_label'=>'Attribution seconds','owner_advanced_field'=>true]
    ],['mode','id','revision','title','group','purpose','content','buttons','schedule','tracking','attribution']);
    $item=growthApiObject([
        'key'=>['type'=>'string','owner_stage_key'=>true,'owner_label'=>'Stage key (reference for prerequisites)'],
        'revision'=>$retained,'message'=>$message+['owner_label'=>'Message & audience','owner_flat'=>true],
        'timing'=>growthApiObject(['anchor'=>growthApiEnum(['absolute','start','end']),
            'value'=>['type'=>'integer','owner_label'=>'Time or signed offset (seconds)'],
            'grace_seconds'=>['type'=>'integer','owner_label'=>'Grace period (seconds)']],['anchor','value','grace_seconds'])+['owner_label'=>'Timing','owner_flat'=>true],
        'conditions'=>['type'=>'object','nullable'=>true,'owner_stage_conditions'=>true,
            'description'=>'Use null for no additional condition. Stage references must refer to an earlier retained stage.']
    ],['key','revision','message','timing','conditions'])+['owner_campaign_stage'=>true,'owner_stage_observations'=>$observations];
    $result=growthApiList($item)+['owner_label'=>'Ordered stages','description'=>'One Native rule per stage. Finished, ended or archived stages are terminal: their retained definitions must stay unchanged. Removing a pending stage ends its rule; historical evidence remains retained. Use Copy as draft to edit an independent copy. Review unresolved prerequisites before activation.'];
    if ($template!==null) $result['owner_item_template']=$template;
    return $result;
}
function growthOwnerDraftPresentationSchema(stdClass $draft,?stdClass $stageTemplate=null,array $stageObservations=[]): array {
    $fields=[];$schedule=[];$promotion=growthOwnerDraftPromotion($draft);
    if (($draft->mode??null)==='trial') return growthApiObject(['terms'=>growthOwnerTrialTerms()],['terms']);
    if (!empty($draft->stage_only)) return growthApiObject(['stages'=>growthOwnerStageSchema($stageTemplate,$stageObservations)],['stages']);
    $relative=$promotion&&isset($draft->relative_duration);
    foreach (get_object_vars($draft) as $key=>$value) {
        // Existing identities and retained terms are not ordinary authoring
        // controls; the full exact request remains available in Advanced.
        if (!preg_match('/^[a-z][a-z0-9_]*$/D',$key)||in_array($key,['id','mode','revision','original_remaining','audience_type','audience_user_id','target_type','target_id','copy_new','copy_stage_selection','stage_only'],true)) continue;
        if ($promotion&&in_array($key,['remaining_changed','schedule_changed'],true)) continue;
        if ($promotion&&in_array($key,['start','end','relative_duration'],true)) {
            if ($relative&&in_array($key,['end','relative_duration'],true)) continue;
            $schedule[$key]=growthOwnerDraftField($value);
            $schedule[$key]['owner_label']=match($key) {
                'start'=>'Start (UTC)','end'=>'End (UTC seconds or null)',default=>'Relative duration (seconds)'
            };
            // Keep the exact nullable integer shape when a schedule has no
            // end or uses a relative duration. Native validates combinations.
            if ($key==='end') $schedule[$key]=['type'=>'integer','nullable'=>true]+$schedule[$key];
            continue;
        }
        $fields[$key]=match($key) {'definition'=>growthApiAudienceDefinition(),'stages'=>growthOwnerStageSchema($stageTemplate,$stageObservations),
            'config'=>$promotion?growthOwnerPromotionConfigSchema($draft->mode):growthOwnerDraftField($value),
            default=>growthOwnerDraftField($value)};
        if ($promotion&&$key==='remaining') {
            if ($value===null) $fields[$key]=['type'=>'integer','nullable'=>true];
            $fields[$key]['owner_label']='Remaining capacity';
            $fields[$key]['description']=(isset($draft->id)?'Original observed capacity: ':'Loaded default capacity: ') .($draft->original_remaining??'Unknown').'. '.
                ($draft->remaining_changed?'Loaded draft requests replacement.':'Loaded draft retains current capacity.').
                ' Editing the count requests replacement; returning to the original count retains current capacity. -1 means unlimited.';
        }
    }
    if ($promotion) {
        if ($relative) {
            // Native's end editor chooses absolute/no end OR relative
            // duration. Do not expose two competing effective end values.
            $schedule['end_rule']=['oneOf'=>[
                growthApiObject(['kind'=>growthApiEnum(['relative']),
                    'relative_duration'=>['type'=>'integer','owner_label'=>'Duration (seconds)']],
                    ['kind','relative_duration'])+['title'=>'Relative duration'],
                growthApiObject(['kind'=>growthApiEnum(['absolute']),
                    'end'=>['type'=>'integer','nullable'=>true,'owner_label'=>'End (UTC seconds or null)']],
                    ['kind','end'])+['title'=>'Absolute end / no end']
            ],'owner_label'=>'End policy'];
        }
        $required=array_keys($schedule);
        $schedule['replace_unchanged']=['type'=>'boolean','enum'=>[true],
            'owner_label'=>'Explicitly replace even if dates are unchanged',
            'description'=>'Optional. Changing schedule values already requests replacement.'];
        $fields['schedule_edit']=growthApiObject($schedule,$required)+[
            'owner_label'=>'Schedule',
            'description'=>($draft->schedule_changed?'Loaded draft already requests schedule replacement.':'Loaded schedule is retained unless edited.').
                ' Changes request explicit replacement. Unchanged dates preserve the loaded intent. Reload the live definition to discard a previously staged replacement.'];
    }
    return growthApiObject($fields,array_keys($fields));
}
function growthOwnerDraftFormValues(stdClass $draft,array $schema): array {
    $projected=new stdClass();
    foreach ((array)$schema['properties'] as $key=>$field) {
        if ($key==='schedule_edit'&&growthOwnerDraftPromotion($draft)) {
            $projected->$key=(object)array_intersect_key(get_object_vars($draft),array_flip(['start','end','relative_duration']));
            if (isset($draft->relative_duration)) {
                unset($projected->$key->end,$projected->$key->relative_duration);
                $projected->$key->end_rule=(object)['kind'=>'relative','relative_duration'=>$draft->relative_duration];
            }
        } elseif ($key==='terms'&&($draft->mode??null)==='trial') {
            $projected->terms=(object)array_replace(['status'=>'paused','starts_at'=>null,'ends_at'=>null],(array)$draft->terms);
            foreach (['server_id','plan_id','group_id','duration_seconds','volume_bytes'] as $id)
                if (!isset($projected->terms->$id)) unset($projected->terms->$id);
        } else $projected->$key=$draft->$key;
    }
    return growthOwnerFormValue($schema,$projected);
}
function growthOwnerDraftFields(string $name,array $value): string {
    $base=$value['_native_base']??null;
    if (!is_string($base)) return '';
    try {$draft=growthOwnerConsoleObject($base);}catch(Throwable) {return '';}
    $template=null;
    if (is_string($value['_stage_template']??null)) try {$template=growthOwnerConsoleObject($value['_stage_template']);}catch(Throwable) {}
    $observations=[];
    if (is_string($value['_stage_observations']??null)) {
        try {$observations=json_decode($value['_stage_observations'],true,512,JSON_THROW_ON_ERROR);}
        catch(Throwable) {}
        if (!is_array($observations)) $observations=[];
    }
    $schema=growthOwnerDraftPresentationSchema($draft,$template,$observations);
    $edits=is_array($value['edits']??null)?$value['edits']:growthOwnerDraftFormValues($draft,$schema);
    $html='<div class="draft-editor"><div class="draft-identity"><strong>'.growthOwnerEscape(growthOwnerLabel((string)($draft->mode??'Native draft'))).'</strong>'.
        '<span>'.growthOwnerEscape(isset($draft->id)?'Native ID '.$draft->id:'New working definition').'</span></div>'.
        growthOwnerHidden([$name.'[_native_base]'=>$base]+($template===null?[]:[$name.'[_stage_template]'=>growthJson($template)])+
            ($observations?[$name.'[_stage_observations]'=>growthJson($observations)]:[])).
        '<p class="muted">Edit the working definition returned by Native. Preview prepares a durable operation, without applying it.</p>'.
        growthOwnerTrialChoices($name,$value).
        (($draft->mode??null)==='trial'?'<p class="notice">Apply stores this offer paused. Review and open it separately. Saving a working definition does not publish it.</p>':'').
        growthOwnerDraftGroupedFields($schema,$name.'[edits]',$edits).
        growthOwnerDetails('Original Native definition and identity',$draft).'</div>';
    return $html;
}
// Presentation groups partition actual returned fields. Unknown future
// Native fields remain in the terms group, not omitted or reconstructed.
function growthOwnerDraftGroupedFields(array $schema,string $prefix,array $edits): string {
    $groups=['Basics'=>[],'Audience & terms'=>[],'Schedule & content'=>[],'Campaign stages'=>[]];
    foreach ((array)$schema['properties'] as $key=>$field) {
        $group=match($key) {
            'title','code'=>'Basics',
            'stages'=>'Campaign stages',
            'schedule_edit','schedule','start','end','relative_duration','content','buttons','tracking_seconds','attribution_seconds'=>'Schedule & content',
            default=>'Audience & terms'
        };
        $groups[$group][$key]=$field;
    }
    $html='';
    foreach ($groups as $title=>$fields) {
        if (!$fields) continue;
        $part=growthApiObject($fields,array_values(array_intersect($schema['required']??[],array_keys($fields))));
        $html.='<fieldset class="draft-group"><legend>'.growthOwnerEscape($title).'</legend>'.growthOwnerFormFields($part,$prefix,$edits).'</fieldset>';
    }
    return $html;
}
function growthOwnerDraftRead(array $value): stdClass {
    if (!is_string($value['_native_base']??null)||!is_array($value['edits']??null))
        throw new RuntimeException('owner_request_parameter_invalid');
    $draft=growthOwnerConsoleObject($value['_native_base']);
    $changes=growthOwnerFormRead(growthOwnerDraftPresentationSchema($draft),$value['edits']);
    if (growthOwnerDraftPromotion($draft)&&empty($draft->stage_only)) {
        // Match the Native editor's edit-intent semantics. Do not recalculate
        // live remaining capacity or replace the original observation.
        if ($changes->remaining!==$draft->remaining)
            $draft->remaining_changed=$changes->remaining!==$draft->original_remaining;
        $schedule=$changes->schedule_edit;
        if (!$schedule instanceof stdClass) throw new RuntimeException('owner_request_parameter_invalid');
        $replace=($schedule->replace_unchanged??false)===true;
        if (isset($draft->relative_duration)) {
            $rule=$schedule->end_rule??null;
            if (!$rule instanceof stdClass) throw new RuntimeException('owner_request_parameter_invalid');
            if (($rule->kind??null)==='relative'&&property_exists($rule,'relative_duration')) {
                if ($rule->relative_duration!==$draft->relative_duration) {
                    $draft->relative_duration=$rule->relative_duration;
                    $draft->end=null;$replace=true;
                }
            } elseif (($rule->kind??null)==='absolute'&&property_exists($rule,'end')) {
                unset($draft->relative_duration);
                $draft->end=$rule->end;$replace=true;
            } else throw new RuntimeException('owner_request_parameter_invalid');
        }
        foreach (['start','end','relative_duration'] as $key) {
            if (!property_exists($schedule,$key)) continue;
            if (!property_exists($draft,$key)||$schedule->$key!==$draft->$key) $replace=true;
            $draft->$key=$schedule->$key;
        }
        if ($replace) $draft->schedule_changed=true;
        unset($changes->schedule_edit);
    }
    foreach (get_object_vars($changes) as $key=>$part) $draft->$key=$part;
    if (($draft->mode??null)==='trial') {
        $draft->title=$draft->terms->name;
        $draft->field=null;
    }
    return $draft;
}
/** Literal text escaping is the Native incomingHtml(text, []) contract;
 * retained formatted/captured messages continue through exact JSON. */
function growthOwnerStagePlainContent(string $text): array {
    return ['type'=>'text','text'=>$text,'text_html'=>htmlspecialchars($text,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'),
        'chat_id'=>null,'message_id'=>null,'file_id'=>null,'copy_origin'=>null];
}
function growthOwnerFormValue(array $schema,mixed $value): mixed {
    if ($schema['owner_retained']??false) return ['_exact_json'=>growthJson($value)];
    if ($schema==growthApiSelectionHandleSchema()) return growthJson($value);
    if (($schema['owner_nullable_number']??false)&&($value===null||is_int($value))) return ['_nullable_number'=>$value===null?'':(string)$value];
    if ($schema['owner_stage_content']??false) {
        $c=(array)$value;$text=$c['text']??null;
        $plain=is_string($text)&&!preg_match('/[\x00-\x08\x0b-\x1f\x7f]/',$text)&&
            (($c['type']??null)==='draft'||$c==growthOwnerStagePlainContent($text));
        return $plain?['_content_base'=>growthJson($value),'_plain'=>$text]:['_exact_json'=>growthJson($value)];
    }
    if (growthOwnerFormNativeDraft($schema)&&$value instanceof stdClass&&property_exists($value,'id')&&property_exists($value,'mode')&&property_exists($value,'revision')) {
        $fields=growthOwnerDraftPresentationSchema($value);
        return ['_native_base'=>growthJson($value),'edits'=>growthOwnerDraftFormValues($value,$fields)];
    }
    if ($schema['owner_exact_text']??false) {
        // HTML parsing/form submission normalizes CR, LF and NUL. An exact
        // JSON string escapes these characters before the HTML boundary.
        // Ordinary text remains easy to edit; exact mode retains all bytes.
        return (($schema['owner_empty_text_omits']??false)&&$value==='')||preg_match('/[\x00-\x1f\x7f]/',(string)$value)
            ?['_exact_json'=>growthJson($value)]:['_text'=>(string)$value];
    }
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
        // Line mode cannot encode an empty item or embedded line breaks.
        // HTML parsing also replaces literal NUL with U+FFFD. Keep the
        // established exact JSON list path for those supported values.
        foreach ($value as $item)
            if (is_string($item)&&($item===''||preg_match('/[\x00\r\n]/',$item))) return growthJson($value);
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
// Share the exact-string control across Native draft and task-specific
// forms. A one-row textarea accepts intentional LF edits without the
// newline stripping of a single-line input; escaped JSON is lossless.
function growthOwnerExactTextField(string $name,string $label,array $value,string $class='field',bool $compact=false): string {
    $escaped=growthOwnerEscape($name);
    $path=' data-schema-path="'.$escaped.'"';
    if (isset($value['_exact_json'])) {
        return '<label class="'.growthOwnerEscape($class.($compact?'':' wide')).'"'.$path.'><span>'.
            growthOwnerEscape($label).' (exact JSON)</span><textarea name="'.$escaped.'[_exact_json]" rows="2" required>'.
            growthOwnerEscape($value['_exact_json']).'</textarea>'.
            '<small class="help">JSON string: keep quotes and escape exact line breaks or control characters. Empty string: &quot;&quot;.</small></label>';
    }
    return '<label class="'.growthOwnerEscape($class).'"'.$path.'><span>'.growthOwnerEscape($label).'</span>'.
        '<textarea class="plain-text" name="'.$escaped.'[_text]" rows="1"'.($compact?' title="Plain text uses LF line breaks; exact JSON is available in Advanced request."':'').'>'. "\n".
        growthOwnerEscape($value['_text']??'').'</textarea>'.
        ($compact?'':'<small class="help">Plain text uses LF line breaks. For exact CR/CRLF or control characters, use Advanced JSON.</small>').'</label>';
}
function growthOwnerFormSection(array $schema,array $keys,array $values): string {
    $fields=array_intersect_key((array)$schema['properties'],array_fill_keys($keys,true));
    if (!$fields) return '';
    // Preserve registry field ordering and the original required semantics.
    return growthOwnerFormFields(array_replace($schema,['properties'=>(object)$fields,
        'required'=>array_values(array_intersect($schema['required']??[],array_keys($fields)))]),'ws',$values);
}
function growthOwnerFormFields(array $schema,string $prefix,array $values=[],bool $requiredParent=true): string {
    $html='<div class="field-grid">';
    foreach ((array)($schema['properties']??[]) as $key=>$field) {
        $required=in_array($key,$schema['required']??[],true)&&$requiredParent;
        $name=$prefix.'['.$key.']';
        $value=$values[$key]??null;
        $label=$field['owner_label']??growthOwnerLabel((string)$key);
        $path=' data-schema-path="'.growthOwnerEscape($name).'"';
        // The returned handle is a single exact value, not four independent
        // human decisions. Older structured submissions remain accepted.
        $original=$field;unset($original['owner_label']);
        if ($original==growthApiSelectionHandleSchema()&&(!is_array($value)||isset($value['_exact_json']))) {
            $json=is_array($value)?$value['_exact_json']:$value;
            $html.='<label class="field wide"'.$path.'><span>Exact selection handle'.($required?' *':'').'</span>'.
                '<textarea name="'.growthOwnerEscape($name).'" rows="4"'.($required?' required':'').'>'.growthOwnerEscape($json??'').'</textarea>'.
                '<small class="help">Paste or reuse the entire returned selection handle. The source and membership digest are revalidated when the request runs.</small></label>';
            continue;
        }
        if (growthOwnerFormNativeDraft($field)&&is_array($value)&&isset($value['_native_base'])) {
            $html.='<div class="field wide"'.$path.'>'.growthOwnerDraftFields($name,$value).'</div>';
            continue;
        }
        if (!empty($field['owner_trial_benefit'])) {
            $html.='<div class="field wide" data-trial-benefit><details><summary>Trial benefit JSON</summary><textarea rows="2" aria-label="Trial benefit JSON" name="'.growthOwnerEscape($name).'">'.growthOwnerEscape($value??'').'</textarea></details></div>';
            continue;
        }
        if (($field['owner_advanced_field']??false)) {
            $part=$field;unset($part['owner_advanced_field']);
            $html.='<details class="field-group wide"><summary>'.growthOwnerEscape($label).'</summary>'.
                growthOwnerFormFields(growthApiObject([$key=>$part],$required?[$key]:[]),$prefix,[$key=>$value],$requiredParent).'</details>';
            continue;
        }
        if (($field['owner_nullable_number']??false)&&is_array($value)&&is_string($value['_nullable_number']??null)) {
            $html.='<label class="field"'.$path.'><span>'.growthOwnerEscape($label).'</span><input type="number" name="'.growthOwnerEscape($name).'[_nullable_number]" value="'.growthOwnerEscape($value['_nullable_number']).'"><small class="help">Empty means not configured.</small></label>';
            continue;
        }
        if (($field['owner_retained']??false)&&is_array($value)&&is_string($value['_exact_json']??null)) {
            $html.=growthOwnerHidden([$name.'[_exact_json]'=>$value['_exact_json']]);continue;
        }
        if ($field['owner_stage_key']??false) {
            $html.='<details class="field-group wide"'.$path.'><summary>Stage reference</summary><label class="field wide"><span>'.growthOwnerEscape($label).'</span><input name="'.growthOwnerEscape($name).'" readonly data-stage-key value="'.growthOwnerEscape($value??'').'"></label></details>';
            continue;
        }
        if (($field['owner_stage_content']??false)&&is_array($value)&&isset($value['_content_base'])) {
            $html.='<label class="field wide"'.$path.'><span>Message text</span><textarea name="'.growthOwnerEscape($name).'[_plain]" rows="4">'."\n".growthOwnerEscape($value['_plain']??'').'</textarea><small class="help">Literal text; use Advanced request to author exact Native formatting and captured content.</small></label>'.
                growthOwnerHidden([$name.'[_content_base]'=>$value['_content_base']]);
            continue;
        }
        if (($field['owner_exact_text']??false)&&is_array($value)&&
            (isset($value['_exact_json'])||array_key_exists('_text',$value))) {
            $html.=growthOwnerExactTextField($name,$label,$value);
            continue;
        }
        if (is_array($value)&&isset($value['_exact_json'])) {
            $html.='<label class="field wide"'.$path.'><span>'.growthOwnerEscape($label).' (exact JSON)</span><textarea name="'.growthOwnerEscape($name).'[_exact_json]" rows="2" required>'.growthOwnerEscape($value['_exact_json']).'</textarea>'.
                '</label>';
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
            if ($field['owner_flat']??false) {
                $html.='<fieldset class="draft-group wide"><legend>'.growthOwnerEscape($label).'</legend>'.growthOwnerFormFields($field,$name,$children,$required).growthOwnerHidden([$name.'[_form_include]'=>'1']).'</fieldset>';
                continue;
            }
            $html.='<details class="field-group wide"'.$path.($required||growthOwnerFormHasInput(array_diff_key($children,['_form_include'=>true]))?' open':'').'><summary>'.
                growthOwnerEscape($label).($required?' *':'').'</summary>'.
                (is_string($field['description']??null)?'<p class="help">'.growthOwnerEscape($field['description']).'</p>':'').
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
            $html.='<select name="'.$escaped.'"'.($required?' required':'').'><option value="">'.($required?'Choose':growthOwnerEscape($field['owner_omit_label']??'Not supplied')).'</option>';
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
                ($type==='number'?' step="any"':'').($required?' required':'').(!empty($field['owner_generated_reference'])?' data-generated-reference':'').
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
        if (($original['owner_nullable_number']??false)&&is_array($value)&&is_string($value['_nullable_number']??null)) {
            $out->$key=$value['_nullable_number']===''?null:json_decode($value['_nullable_number'],false,512,JSON_THROW_ON_ERROR);
            continue;
        }
        if (($original['owner_stage_content']??false)&&is_array($value)&&is_string($value['_content_base']??null)&&is_string($value['_plain']??null)) {
            $base=growthOwnerConsoleObject($value['_content_base']);
            $text=str_replace(["\r\n","\r"],"\n",$value['_plain']);
            $out->$key=$text===($base->text??null)?$base:(object)growthOwnerStagePlainContent($text);
            continue;
        }
        if (is_array($value)&&array_key_exists('_exact_json',$value)) {
            if (!is_string($value['_exact_json'])) throw new RuntimeException('owner_request_parameter_invalid');
            $decoded=json_decode($value['_exact_json'],false,512,JSON_THROW_ON_ERROR);
            if (($original['owner_exact_text']??false)&&!is_string($decoded))
                throw new RuntimeException('owner_request_parameter_invalid');
            $out->$key=$decoded;
            continue;
        }
        if (($original['owner_exact_text']??false)&&is_array($value)&&is_string($value['_text']??null)) {
            // Native form submission encodes textarea line endings as CRLF.
            // Plain text explicitly uses LF; exact JSON is never normalized.
            // An optional blank filter means no filter; an explicitly
            // supplied empty string retains the exact JSON representation.
            if (!$required&&($original['owner_empty_text_omits']??false)&&$value['_text']==='') continue;
            $out->$key=str_replace(["\r\n","\r"],"\n",$value['_text']);continue;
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
