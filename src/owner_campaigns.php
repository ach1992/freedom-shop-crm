<?php
declare(strict_types=1);

// Presentation of registered Native records and CRM measurement evidence.
// Never infer a delivery, eligibility, price or outcome from a rule state.
function growthOwnerCampaignModes(): array {
    $modes=[];
    foreach (growthApiOperationSchemas()['list']['oneOf'] as $branch)
        foreach ($branch['properties']->mode['enum'] as $mode) $modes[]=$mode;
    return $modes;
}
function growthOwnerCampaignModeLabel(string $mode,bool $plural=false): string {
    return match($mode) {
        'trial'=>$plural?'Trial offers':'Trial offer',
        'campaign'=>$plural?'Campaigns':'Campaign',
        'coupon'=>$plural?'Coupons':'Coupon',
        'gift'=>$plural?'Wallet gifts':'Wallet gift',
        'topup'=>$plural?'Top-up rewards':'Top-up reward',
        'reward'=>$plural?'Service rewards':'Service reward',
        'segment'=>$plural?'Audience groups':'Audience group',
        'broadcast'=>$plural?'Broadcast rules':'Broadcast rule',
        'dispatch'=>$plural?'Dispatches':'Dispatch',
        'drafts'=>'Working drafts',
        default=>growthOwnerLabel($mode)
    };
}
function growthOwnerCampaignLibraryBranch(string $mode): array {
    foreach (growthApiOperationSchemas()['list']['oneOf'] as $branch)
        if (in_array($mode,$branch['properties']->mode['enum'],true)) {
            // Presentation metadata only. Keep Native's registered search
            // schema unchanged; reuse the shared lossless string control.
            $branch['properties']->search+=['owner_exact_text'=>true,'owner_empty_text_omits'=>true];
            return $branch;
        }
    throw new RuntimeException('operation_mode_invalid');
}
function growthOwnerCampaignVariant(array $q): ?string {
    $schema=growthApiOperationSchemas()[$q['operation']??'']??null;
    if (!isset($schema['oneOf'])) return null;
    $index=growthOwnerFormUnionIndex($schema,(object)$q);
    return $index===null?null:(string)$index;
}
function growthOwnerCampaignLibraryRequest(array $post): array {
    $values=$post['ws']??null;
    if (!is_array($values)||!is_string($values['mode']??null))
        throw new RuntimeException('owner_request_parameter_invalid');
    $mode=json_decode($values['mode'],false,512,JSON_THROW_ON_ERROR);
    if (!is_string($mode)) throw new RuntimeException('operation_mode_invalid');
    $branch=growthOwnerCampaignLibraryBranch($mode);
    // Only the explicitly labelled type-specific controls apply. The same
    // registered schema and dispatcher still own typed input and validation.
    $post['ws']=array_intersect_key($values,(array)$branch['properties']);
    $post['ws']['operation']=growthJson('list');
    return growthOwnerFormRequest('campaign_operations','POST',$branch,$post,'ws');
}
function growthOwnerCampaignCanCoordinate(array $principal,string $instance): bool {
    return in_array('coordinate',$principal['capabilities']??[],true)&&!empty($principal['instances'][$instance]);
}
function growthOwnerCampaignContext(?array $request,?array $result,array $submitted): ?array {
    // POST body continuation: list search/cursor never travels in a URL.
    // Only a registered list request can become a return target. A later
    // submission still passes through current authentication/authorization.
    try {
        if (isset($result['list'])&&($request['command']??null)==='campaign_operations'&&
            is_string($request['instance']??null)&&is_string($request['body']??null)) {
            $q=growthOperationInput($request['body']);
            if ($q['operation']==='list') return ['instance'=>$request['instance'],'query'=>$q];
        }
        if (!is_string($submitted['campaign_return']??null)) return null;
        $context=growthOwnerConsoleObject($submitted['campaign_return']);
        if (!is_string($context->instance??null)||!($context->query??null) instanceof stdClass) return null;
        $q=growthOperationInput(growthJson($context->query));
        if ($q['operation']!=='list') return null;
        return ['instance'=>$context->instance,'query'=>$q];
    } catch (Throwable) {return null;}
}
function growthOwnerCampaignReturnFields(?array $context): array {
    return $context===null?[]:['campaign_return'=>growthJson($context)];
}
function growthOwnerCampaignCall(string $csrf,string $instance,array $q,string $label,?array $context=null,bool $primary=false): string {
    $route=['view'=>'campaigns','command'=>'campaign_operations','subaction'=>$q['operation'],'instance'=>$instance];
    $variant=growthOwnerCampaignVariant($q);
    if ($variant!==null) $route['variant']=$variant;
    return growthOwnerPostStart($route,$csrf,'run_request').
        growthOwnerHidden(['command'=>'campaign_operations','method'=>'POST','instance'=>$instance,'body'=>growthJson((object)$q)]+growthOwnerCampaignReturnFields($context)).
        '<button'.($primary?'':' class="secondary"').'>'.growthOwnerEscape($label).'</button></form>';
}
function growthOwnerCampaignBack(string $csrf,?string $instance,?array $context): string {
    if ($context!==null)
        return '<div class="campaign-back">'.growthOwnerCampaignCall($csrf,$context['instance'],$context['query'],'← Campaign library').'</div>';
    return '<p class="campaign-back">'.growthOwnerLink('← Campaign library',['view'=>'campaigns','command'=>'campaign_operations']+
        ($instance!==null?['instance'=>$instance]:[])).'</p>';
}
function growthOwnerCampaignAdvanced(array $config,array $principal,array $route,string $csrf,?array $request,?array $result): string {
    $command=growthOwnerWorkspaceCommand($route);
    $descriptor=growthApiCommands()[$command];
    $request??=['command'=>$command,'method'=>$descriptor['method'],'instance'=>$route['instance']??null,'params'=>[],'body'=>null];
    return ($result!==null?growthOwnerDetails('Response JSON',$result):'').
        '<details class="advanced-request"><summary>Advanced request</summary><p class="muted">Exact registered request, using the same Owner session and dispatcher.</p>'.
        ($command==='campaign_operations'?'<p>'.growthOwnerLink('Native operation tools',['view'=>'catalog','command'=>$command]).'</p>':'').
        growthOwnerConsoleForm($config,$principal,['view'=>'catalog','command'=>$command],$csrf,$request,$descriptor['parameters']['query']['json_schema']??null).'</details>';
}
function growthOwnerCampaignLibraryFilters(array $config,array $principal,array $route,string $csrf,?array $request,array $submitted): string {
    $q=[];
    if (is_string($request['body']??null)) try {$q=(array)growthOwnerConsoleObject($request['body']);}catch(Throwable){}
    $values=($submitted['library_filters']??null)==='1'&&is_array($submitted['ws']??null)?$submitted['ws']:null;
    $mode=$q['mode']??'campaign';
    if ($values!==null&&is_string($values['mode']??null)) {
        try {$mode=json_decode($values['mode'],false,512,JSON_THROW_ON_ERROR);}catch(Throwable){}
    }
    if (!is_string($mode)||!in_array($mode,growthOwnerCampaignModes(),true)) $mode='campaign';
    $instance=$submitted['instance']??$request['instance']??$route['instance']??array_key_first($principal['instances']);
    $html='<div class="campaign-library-controls">'.
        str_replace('<form ','<form data-campaign-library data-pending-form ',growthOwnerPostStart(['view'=>'campaigns','command'=>'campaign_operations','subaction'=>'list'],$csrf,'run_workspace')).
        '<div class="campaign-filter-grid"><label>Instance'.growthOwnerInstanceSelect($config,$principal,is_string($instance)?$instance:null,false,'Library instance').'</label>'.
        '<label>Record type<select name="ws[mode]" data-campaign-mode>';
    foreach (growthOwnerCampaignModes() as $choice)
        $html.='<option value="'.growthOwnerEscape(growthJson($choice)).'"'.($mode===$choice?' selected':'').'>'.growthOwnerEscape(growthOwnerCampaignModeLabel($choice,true)).'</option>';
    $searchSchema=growthOwnerCampaignLibraryBranch($mode)['properties']->search;
    // Successful submissions re-render the accepted exact value; retain raw
    // edits only for repair if reconstruction failed before dispatch.
    if (is_string($q['search']??null)) $search=growthOwnerFormValue($searchSchema,$q['search']);
    elseif ($request===null&&is_array($values['search']??null)) $search=$values['search'];
    else $search=['_text'=>''];
    $archive=$values['archived']??(array_key_exists('archived',$q)?growthJson($q['archived']):'');
    $draftMode=$values['draft_mode']??(isset($q['draft_mode'])?growthJson($q['draft_mode']):'');
    $html.='</select></label>'.growthOwnerExactTextField('ws[search]','Search by title or reference',$search,'field campaign-search',true).
        '<label data-campaign-archive>Archive scope (stored records)<select name="ws[archived]">';
    foreach ([''=>'Current and archived','false'=>'Current','true'=>'Archived'] as $value=>$label)
        $html.='<option value="'.$value.'"'.($archive===$value?' selected':'').'>'.$label.'</option>';
    $html.='</select></label><label data-campaign-draft>Draft type (working drafts)<select name="ws[draft_mode]"><option value="">All draft types</option>';
    foreach (growthOwnerCampaignLibraryBranch('drafts')['properties']->draft_mode['enum'] as $choice) {
        $value=growthJson($choice);
        $html.='<option value="'.growthOwnerEscape($value).'"'.($draftMode===$value?' selected':'').'>'.growthOwnerEscape(growthOwnerCampaignModeLabel($choice)).'</option>';
    }
    return $html.'</select></label></div>'.growthOwnerHidden(['library_filters'=>'1','form_complete'=>'1']).
        '<div class="form-footer"><button>View records</button><a class="button-link secondary-link" href="'.growthOwnerEscape(growthOwnerHref(['view'=>'campaigns','command'=>'campaign_operations']+ (is_string($instance)?['instance'=>$instance]:[]))).'">Clear</a>'.
        '<span data-pending-status role="status" class="muted" hidden>Loading Native records…</span></div>'.
        '<noscript><p class="help">Archive scope applies to stored records; draft type applies only to working drafts.</p></noscript></form></div>';
}
function growthOwnerCampaignState(string $mode,array $row): string {
    $state=$row['status']??$row['state']??null;
    if ($mode==='dispatch'&&in_array((string)$state,['1','2','3','4'],true))
        $state=match((string)$state){'1'=>'queued','2'=>'sending','3'=>'finished','4'=>'cancelled'};
    elseif ($mode==='segment'&&array_key_exists('archived_at',$row)) $state=$row['archived_at']===null?'not_archived':'archived';
    elseif ($mode==='segment'&&isset($row['archived'])) $state=$row['archived']?'archived':'not_archived';
    elseif ($mode==='drafts'&&$state===null) $state='draft';
    if (!is_scalar($state)) return growthOwnerDisplayValue(null);
    $state=(string)$state;
    $tone=match($state){'active','not_archived'=>'success','scheduled','queued','sending','open','draft'=>'active',
        'paused','unknown','error'=>'attention',default=>'neutral'};
    return '<span class="state-pill '.$tone.'">'.growthOwnerEscape(growthOwnerLabel($state)).'</span>';
}
function growthOwnerCampaignTime(mixed $value): string {
    if ($value===null) return growthOwnerDisplayValue(null);
    if (is_int($value)&&$value>0) return growthOwnerDisplayValue($value,'source_cutoff');
    return growthOwnerDisplayValue($value);
}
function growthOwnerCampaignFacts(array $row,array $fields): string {
    $html='<dl class="facts campaign-facts">';
    foreach ($fields as $key=>$label) {
        $value=$row[$key]??null;
        $shown=in_array($key,['as_of','start','end','end_exclusive','admission_end_exclusive','observation_end_exclusive','next_due_at','occurrence_at','observed_at','observed'],true)?growthOwnerCampaignTime($value):
            (is_array($value)||is_object($value)?growthOwnerFacts($value):growthOwnerDisplayValue($value,$key));
        $html.='<dt>'.growthOwnerEscape($label).'</dt><dd>'.$shown.'</dd>';
    }
    return $html.'</dl>';
}
function growthOwnerCampaignNumber(string $label,mixed $value,string $description,?string $icon=null): string {
    return growthOwnerMetricCard($label,$icon,growthOwnerFormatNumber(is_int($value)||is_string($value)?$value:null),null,$description);
}
function growthOwnerCampaignExtra(string $label,array $row,array $shown=[]): string {
    $extra=array_diff_key($row,array_flip($shown));
    return $extra?'<details class="campaign-evidence"><summary>'.growthOwnerEscape($label).'</summary>'.growthOwnerReadable($extra).'</details>':'';
}
function growthOwnerCampaignList(string $csrf,string $instance,array $q,array $list,bool $coordinate): string {
    $mode=$list['mode']??null;
    if (!is_string($mode)||!is_array($list['items']??null)) return '<p class="muted">No Native record page was returned.</p>';
    $context=['instance'=>$instance,'query'=>$q];
    $html='<div class="panel-heading campaign-list-heading"><div><h2>'.growthOwnerEscape(growthOwnerCampaignModeLabel($mode,true)).'</h2><p class="muted">Source: '.growthOwnerEscape($instance).' · '.count($list['items']).' returned on this page</p></div>';
    $prepareModes=array_diff(growthApiOperationSchemas()['prepare']['properties']->mode['enum'],['dispatch']);
    if ($coordinate&&in_array($mode,$prepareModes,true))
        $html.=growthOwnerCampaignCall($csrf,$instance,['operation'=>'prepare','mode'=>$mode],'New working definition',$context,true);
    $html.='</div>';
    $dated=false;foreach ($list['items'] as $item) {
        $row=(array)$item;if (isset($row['occurrence_at'])||isset($row['updated_at'])||isset($row['archived_at'])) {$dated=true;break;}
    }
    if (!$list['items']) $html.='<p class="muted">No matching Native records in this scope.</p>';
    else {
        $html.='<div class="table-wrap campaign-table" tabindex="0" role="region" aria-label="Native campaign records"><table class="campaign-records"><thead><tr><th scope="col">Title / reference</th><th scope="col">Native state</th><th scope="col">Type</th>'.($dated?'<th scope="col">Recorded date</th>':'').'<th scope="col">Actions</th></tr></thead><tbody>';
        foreach ($list['items'] as $item) {
            $row=(array)$item;$id=$row['id']??null;$key=$row['draft_key']??null;
            $type=$mode==='drafts'?($row['mode']??'drafts'):$mode;
            $linked=(array)($row['campaign_stage']??[]);
            $typeLabel=$linked?($mode==='dispatch'?'Stage occurrence':'Campaign stage'):growthOwnerCampaignModeLabel((string)$type);
            if ($mode==='trial') $typeLabel='Round '.($row['current_round']??'—').' · Group #'.($row['group_id']??'—').' · '.
                growthOwnerFormatNumber($row['volume_bytes']??null).' bytes · '.growthOwnerFormatNumber($row['duration_seconds']??null).' s';
            $date=$row['occurrence_at']??$row['updated_at']??$row['archived_at']??null;
            $html.='<tr><th scope="row"><strong>'.growthOwnerEscape($row['title']??'Untitled').'</strong><small class="reference">'.growthOwnerEscape($id??$key??'Unknown').'</small>'.
                (isset($row['code'])&&$row['code']!==''?'<small class="muted">'.growthOwnerEscape($row['code']).'</small>':'').'</th><td>'.
                growthOwnerCampaignState($mode,$row) .'</td><td>'.growthOwnerEscape($typeLabel).
                ($linked?'<small class="muted">Campaign #'.growthOwnerEscape($linked['campaign_id']).'</small>':'').'</td>'.
                ($dated?'<td>'.growthOwnerCampaignTime($date).'</td>':'').'<td><div class="actions">';
            if ($mode==='drafts'&&is_string($key)&&$coordinate)
                $html.=growthOwnerCampaignCall($csrf,$instance,['operation'=>'prepare','saved_key'=>$key],'Resume draft',$context);
            elseif ($mode!=='drafts'&&$id!==null) {
                try {
                    $target=growthUInt($id);
                    $html.=growthOwnerCampaignCall($csrf,$instance,['operation'=>'detail','mode'=>$mode,'id'=>$target],'Inspect',$context);
                    if ($mode==='trial'&&isset($row['current_round']))
                        $html.=growthOwnerCampaignCall($csrf,$instance,['operation'=>'report','kind'=>'trial','id'=>$target,'round'=>(int)$row['current_round']],'Report',$context);
                    if ($linked)
                        $html.=growthOwnerCampaignCall($csrf,$instance,['operation'=>'detail','mode'=>'campaign','id'=>$linked['campaign_id']],'View campaign',$context);
                    elseif ($coordinate&&in_array($mode,$prepareModes,true))
                        $html.=growthOwnerCampaignCall($csrf,$instance,['operation'=>'prepare','mode'=>$mode,'id'=>$target],'Prepare edit',$context);
                } catch (Throwable) { /* Exact evidence retains identity. */ }
            }
            $html.='</div>'.growthOwnerCampaignExtra('Record evidence',$row,['title','id','draft_key','code','status','mode','state','updated_at','archived_at','occurrence_at']).'</td></tr>';
        }
        $html.='</tbody></table></div>';
    }
    $q['operation']='list';$q['mode']=$mode;
    $html.='<div class="form-footer">';
    if (is_int($list['page']??null)&&is_int($list['pages']??null)) {
        $page=$list['page'];$pages=$list['pages'];
        $html.='<span class="muted">Page '.$page.' of '.$pages.'</span>';
        if ($page>1) $html.=growthOwnerCampaignCall($csrf,$instance,array_replace($q,['page'=>$page-1]),'Previous page');
        if ($page<$pages) $html.=growthOwnerCampaignCall($csrf,$instance,array_replace($q,['page'=>$page+1]),'Next page');
    } else {
        foreach (['next_cursor'=>'cursor','next_after'=>'after'] as $next=>$field)
            if (isset($list[$next])) $html.=growthOwnerCampaignCall($csrf,$instance,array_replace($q,[$field=>$list[$next]]),'Next page');
        if (isset($q['after'])||isset($q['cursor'])) $html.=growthOwnerCampaignCall($csrf,$instance,array_diff_key($q,['after'=>true,'cursor'=>true]),'First page');
    }
    return $html.'</div>';
}
function growthOwnerCampaignDelivery(array $outcome): string {
    $counts=(array)($outcome['counts']??[]);
    $html='<div class="overview-kpis campaign-kpis">'.
        growthOwnerCampaignNumber('Frozen recipients',$outcome['total']??null,'Actual frozen denominator, if retained','customers').
        growthOwnerCampaignNumber('Acknowledged',$counts['acknowledged']??null,'Accepted-message evidence, not read receipts','campaigns').
        growthOwnerCampaignNumber('Unknown delivery',$counts['unknown']??null,'Unresolved delivery evidence','history').'</div>'.
        '<div class="campaign-split"><section class="campaign-panel"><h2>Delivery state counts</h2><p class="muted">One dispatch. Counts are not a customer conversion funnel.</p><ul class="coverage-list">';
    foreach ($counts as $key=>$value)
        $html.='<li><span>'.growthOwnerEscape(growthOwnerLabel((string)$key)).'</span><strong>'.growthOwnerDisplayValue($value).'</strong></li>';
    return $html.'</ul></section><section class="campaign-panel"><h2>Evidence scope</h2><p>Delivery acknowledgement is not a read receipt or proof of consent. Historical accepted-message evidence can exist without a known frozen denominator.</p>'.
        growthOwnerCampaignExtra('Additional delivery evidence',$outcome,['total','counts']).'</section></div>';
}
// Display the exact authored predicate tree; no client-side audience
// evaluator or inferred matches. Unfamiliar Native fields stay readable.
function growthOwnerCampaignDefinition(mixed $definition): string {
    $node=(array)$definition;
    $kind=$node['kind']??null;
    if (!is_string($kind)) return growthOwnerDisplayValue($definition);
    $label=match($kind) {
        'all'=>'All conditions','any'=>'Any condition','users'=>'Customer IDs',
        'segment_ref'=>'Any referenced group',default=>growthOwnerLabel($kind)
    };
    $html='<div class="audience-node"><strong>'.growthOwnerEscape($label).'</strong>'.
        (($node['negated']??false)===true?'<small class="state-pill neutral">Negated · unknown remains unknown</small>':'');
    if (in_array($kind,['all','any'],true)&&is_array($node['conditions']??null)) {
        $html.='<ol class="audience-conditions">';
        foreach ($node['conditions'] as $condition) $html.='<li>'.growthOwnerCampaignDefinition($condition).'</li>';
        $html.='</ol>';
    }
    $fields=array_diff_key($node,['kind'=>true,'negated'=>true]+(in_array($kind,['all','any'],true)?['conditions'=>true]:[]));
    if ($fields) $html.=growthOwnerCampaignFacts($fields,array_combine(array_keys($fields),array_map('growthOwnerLabel',array_keys($fields))));
    return $html.'</div>';
}
function growthOwnerCampaignCommercialConditions(array $config): string {
    $html='';
    foreach (['subject_conditions'=>'Target subscription conditions','transaction_conditions'=>'Transaction conditions'] as $field=>$label) {
        if (!array_key_exists($field,$config)) continue;
        $html.='<h3>'.growthOwnerEscape($label).'</h3>'.growthOwnerCampaignDefinition($config[$field]);
    }
    return $html===''?'':'<p class="muted">Customer groups are separate from these Native eligibility conditions. A local quote may leave conditions unknown.</p>'.$html;
}
function growthOwnerCampaignSourceContracts(array $source): string {
    $html='<details class="campaign-evidence"><summary>Installed Native authoring support</summary>'.
        '<p class="muted">Registered source vocabulary only. It does not establish payment availability, entitlement or eligibility.</p>';
    foreach (['commercial_conditions'=>'Target subscription and transaction conditions','lifecycle_conditions'=>'Verified customer lifecycle conditions','payment_choices'=>'Explicit payment choices','service_rewards'=>'Service rewards','benefit_patterns'=>'Benefit patterns'] as $field=>$label) {
        $facts=(array)($source[$field]??[]);
        $html.='<h3>'.growthOwnerEscape($label).'</h3><p>'.growthOwnerDisplayValue($facts['support']??null).'</p>';
        if ($field!=='payment_choices'||($facts['support']??null)!=='supported') continue;
        $html.='<div class="table-wrap campaign-table" tabindex="0" role="region" aria-label="Registered payment choices"><table><thead><tr><th scope="col">Method key</th><th scope="col">Network key</th><th scope="col">Top-up registry</th></tr></thead><tbody>';
        $topup=array_map(static fn($v)=>growthJson($v),$facts['topup']??[]);
        foreach ($facts['service']??[] as $item) {
            $r=(array)$item;
            $network=($r['network_known']??null)===true?($r['network']??'Not applicable'):'Unknown';
            $html.='<tr><th scope="row">'.growthOwnerDisplayValue($r['method']??null).'</th><td>'.
                growthOwnerDisplayValue($network).'</td><td>'.(in_array(growthJson($item),$topup,true)?'Yes':'No').'</td></tr>';
        }
        $html.='</tbody></table></div>';
    }
    return $html.growthOwnerDetails('Exact source vocabulary',$source).'</details>';
}
function growthOwnerCampaignStages(string $csrf,string $instance,array $projection,?array $context,bool $coordinate=false): string {
    $html='<section class="campaign-panel"><h2>Campaign stages</h2>';
    if (($projection['support']??null)!=='supported')
        return $html.'<p class="muted">'.growthOwnerEscape(($projection['support']??null)==='unsupported'?
            'Linked stages are not supported by this Native source.':'Linked stage evidence is unavailable.').'</p></section>';
    if (!$projection['items']) return $html.'<p class="muted">No linked stages are stored.</p></section>';
    $html.='<p class="muted">Stored stage rules and actual dispatches. A finished rule does not establish delivery.</p><ol class="timeline">';
    foreach ($projection['items'] as $item) {
        $item=(array)$item;$stage=(array)$item['stage'];$rule=(array)$item['rule'];
        $message=(array)$stage['message'];$timing=(array)$stage['timing'];
        $html.='<li><div class="panel-heading"><h3>'.growthOwnerEscape($message['title']).'</h3>'.
            growthOwnerCampaignState('broadcast',$rule).'</div>'.
            growthOwnerCampaignFacts(['purpose'=>$message['purpose'],'group'=>$message['group'],
                'anchor'=>$timing['anchor'],'offset'=>$timing['value'],'grace'=>$timing['grace_seconds'],
                'next_due_at'=>$rule['next_due_at'],'reason'=>$rule['reason']],
                ['purpose'=>'Purpose','group'=>'Authored group','anchor'=>'Schedule anchor',
                'offset'=>$timing['anchor']==='absolute'?'Absolute time (Unix seconds)':'Offset (seconds)',
                'grace'=>'Grace (seconds)','next_due_at'=>'Next due time','reason'=>'Native reason']);
        if ($stage['conditions']!==null)
            $html.='<details><summary>Prerequisites</summary>'.growthOwnerCampaignDefinition($stage['conditions']).'</details>';
        $html.='<div class="actions">'.growthOwnerCampaignCall($csrf,$instance,
            ['operation'=>'detail','mode'=>'broadcast','id'=>$rule['id']],'View stage',$context).
            growthOwnerCampaignCall($csrf,$instance,['operation'=>'report','kind'=>'rule','id'=>$rule['id']],'Stage report',$context);
        if ($coordinate) {
            $verbs=match($rule['state']??null) {
                'active'=>['pause','end'],'paused'=>['resume','reapprove','end'],'review'=>['reapprove','end'],
                'finished','ended'=>['archive'],default=>[]
            };
            foreach ($verbs as $verb) $html.=growthOwnerCampaignCall($csrf,$instance,
                ['operation'=>'transition','mode'=>'broadcast','id'=>$rule['id'],'transition'=>$verb,
                    'action'=>'preview','operation_id'=>bin2hex(random_bytes(16))],'Review '.growthOwnerLabel($verb),$context);
        }
        $html.='</div>';
        if (!$item['occurrences']) $html.='<p class="muted">No stored dispatch occurrence.</p>';
        foreach ($item['occurrences'] as $occ) {
            $occ=(array)$occ;
            $html.='<div class="actions"><span>Dispatch #'.growthOwnerEscape($occ['id']).' · '.growthOwnerCampaignTime($occ['occurrence_at']).'</span>'.
                growthOwnerCampaignState('dispatch',$occ).
                ($occ['history_compacted']?'<span class="muted">History compacted</span>':'').
                growthOwnerCampaignCall($csrf,$instance,['operation'=>'detail','mode'=>'dispatch','id'=>$occ['id']],'View occurrence',$context).'</div>';
        }
        $html.='</li>';
    }
    return $html.'</ol></section>';
}
function growthOwnerCampaignDetail(string $csrf,string $instance,array $q,array $detail,bool $coordinate,?array $context): string {
    $mode=(string)($q['mode']??$detail['mode']??'record');$id=$q['id']??null;
    if ($mode==='trial') return growthOwnerTrialDetail($csrf,$instance,(int)$id,$detail,$coordinate,$context);
    $title=$detail['title']??((array)($detail['template_detail']??[]))['title']??growthOwnerCampaignModeLabel($mode).' #'.$id;
    $html='<div class="page-heading campaign-detail-heading"><div><h1>'.growthOwnerEscape($title).'</h1><p class="muted">'.growthOwnerEscape($instance).' · '.growthOwnerEscape(growthOwnerCampaignModeLabel($mode)).' · #'.growthOwnerEscape($id).'</p></div><div class="actions">'.
        growthOwnerCampaignState($mode,$detail);
    $linked=(array)($detail['campaign_stage']??[]);
    if ($linked)
        $html.=growthOwnerCampaignCall($csrf,$instance,['operation'=>'detail','mode'=>'campaign','id'=>$linked['campaign_id']],'View parent campaign',$context);
    elseif ($coordinate&&$mode!=='dispatch'&&in_array($mode,growthApiOperationSchemas()['prepare']['properties']->mode['enum'],true))
        $html.=growthOwnerCampaignCall($csrf,$instance,['operation'=>'prepare','mode'=>$mode,'id'=>$id],'Prepare edit',$context,true);
    if ($coordinate&&($detail['copy_support']??null)==='supported')
        $html.=growthOwnerCampaignCall($csrf,$instance,['operation'=>'prepare','mode'=>$mode,'id'=>$id,'copy'=>true],'Copy as draft',$context);
    if ($coordinate&&$mode==='campaign'&&(((array)($detail['campaign_stages']??[]))['support']??null)==='supported'&&
        empty($detail['archived'])&&empty($detail['ended_at']))
        $html.=growthOwnerCampaignCall($csrf,$instance,['operation'=>'prepare','mode'=>'campaign','id'=>$id,'stage_only'=>true],'Edit stages',$context);
    $html.='</div></div>';
    $promotion=in_array($mode,['campaign','coupon','gift','topup','reward'],true);
    $config=(array)($detail['config']??[]);
    if ($promotion) {
        $effect=match($detail['type']??null) {
            'percent'=>isset($detail['amount'])?growthOwnerFormatNumber($detail['amount']).'%':growthOwnerDisplayValue(null),
            'amount'=>isset($detail['amount'])?growthOwnerFormatNumber($detail['amount']).' Toman':growthOwnerDisplayValue(null),
            default=>growthOwnerDisplayValue($detail['amount']??null)
        };
        $groups=$config['segments']??null;
        $html.='<div class="overview-kpis campaign-kpis">'.
            growthOwnerMetricCard('Stored effect','wallet',$effect,null,'Native rule terms, not a checkout quote').
            growthOwnerCampaignNumber('Named groups',is_array($groups)?count($groups):null,'Configured group references, not audience size','customers').
            growthOwnerMetricCard('Remaining capacity','history',($detail['remaining']??null)===-1?'Unlimited':growthOwnerFormatNumber($detail['remaining']??null),null,'Native recorded capacity').
            growthOwnerMetricCard('End of schedule','history',array_key_exists('end',$detail)&&$detail['end']===null?'No stored end':growthOwnerCampaignTime($detail['end']??null),null,'Stored schedule; activation is separate').'</div>';
    }
    if ($mode==='dispatch'&&isset($detail['outcome'])) $html.=growthOwnerCampaignDelivery((array)$detail['outcome']);
    $html.='<div class="campaign-split"><section class="campaign-panel"><h2>'.($promotion?'Commercial terms':($mode==='segment'?'Audience definition':'Native record context')).'</h2>';
    if ($promotion) {
        $html.=growthOwnerCampaignFacts($detail,['type'=>'Effect type','min'=>'Stored minimum (Toman)','cap'=>'Stored cap (Toman)','limit'=>'Stored per-account limit','priority'=>'Priority','revision'=>'Native revision']).
            '<dl class="facts campaign-facts"><dt>Start (UTC)</dt><dd>'.growthOwnerCampaignTime($detail['start']??null).'</dd><dt>End (UTC)</dt><dd>'.growthOwnerCampaignTime($detail['end']??null).'</dd></dl>'.
            growthOwnerCampaignFacts($config,['routes'=>'Routes','segments'=>'Named group IDs','stack'=>'Stacking']).
            growthOwnerCampaignCommercialConditions($config).
            growthOwnerCampaignExtra('Additional Native terms',$config,['routes','segments','stack','subject_conditions','transaction_conditions']);
    } elseif ($mode==='segment') {
        $html.=growthOwnerCampaignFacts($detail,['archived'=>'Archived']).
            (isset($detail['definition'])?growthOwnerCampaignDefinition($detail['definition']).growthOwnerDetails('Exact audience definition',$detail['definition']):'<p class="muted">No definition returned.</p>');
    } else {
        // Automation purpose belongs to the returned message template;
        // an actual dispatch has its own direct Native purpose. Never infer
        // either from schedule, tracking or state.
        $facts=$detail;
        if ($mode==='broadcast') $facts['purpose']=((array)($detail['template_detail']??[]))['purpose']??null;
        $html.=growthOwnerCampaignFacts($facts,['purpose'=>'Delivery purpose','template_id'=>'Template ID','automation_id'=>'Automation ID','occurrence_at'=>'Actual occurrence','next_due_at'=>'Next due time','reason'=>'Native reason','skipped_occurrences'=>'Skipped occurrences','revision'=>'Revision']).
            (isset($detail['schedule'])?'<h3>Native schedule</h3>'.growthOwnerReadable($detail['schedule']):'');
        $content=(array)($detail['content']??((array)($detail['template_detail']??[]))['content']??[]);
        if (isset($content['text'])&&is_string($content['text']))
            $html.='<h3>Stored message text</h3><pre class="campaign-message">'.growthOwnerEscape($content['text']).'</pre>';
    }
    $html.='</section><section class="campaign-panel"><h2>Related evidence</h2><p class="muted">Read actual Native evidence. A rule state is not a dispatch or an experiment result.</p><div class="campaign-related">';
    $kind=$promotion?'promotion':($mode==='broadcast'?'rule':($mode==='dispatch'?'dispatch':null));
    if ($kind!==null) $html.=growthOwnerCampaignCall($csrf,$instance,['operation'=>'report','kind'=>$kind,'id'=>$id],'View Native report',$context);
    foreach (['audience_preview'=>'Audience preview','commercial_quote'=>'Commercial quote','measurements'=>'Registered measurements'] as $command=>$label)
        $html.='<a class="task-link" href="'.growthOwnerEscape(growthOwnerHref(['view'=>'campaigns','command'=>$command,'instance'=>$instance])).'">'.growthOwnerIcon('arrow-right').growthOwnerEscape($label).'</a>';
    $html.='</div><p class="chart-note muted">Related tools require their actual definition or binding; they do not automatically associate this record with a measurement.</p></section></div>';
    if ($mode==='campaign'&&isset($detail['campaign_stages']))
        $html.=growthOwnerCampaignStages($csrf,$instance,(array)$detail['campaign_stages'],$context,$coordinate);
    return $html;
}
/** Shared summary for both immediate preview and retained operation.
 * All figures come from the Native plan or explicit CRM draft review. */
function growthOwnerCampaignIntentReview(array $intent): ?string {
    $preview=(array)($intent['preview']??[]);$facts=(array)($preview['facts']??[]);
    if (!empty($facts['draft_only'])) {
        $review=(array)($facts['copy_review']??[]);$selection=(array)($facts['copy_stage_selection']??[]);
        $html='<div class="campaign-panel"><h3>Independent working draft</h3><p>This review saves the authored definition only. No campaign, recipient admission, or delivery is activated. Business validation remains pending.</p>';
        if ($selection) $html.=growthOwnerCampaignFacts($selection,['included'=>'Copied stages retained','omitted'=>'Source stages omitted']);
        foreach (['quota_unknown'=>'Original quota is unknown. Set the intended quota before activation.',
            'schedule_unknown'=>'Original schedule is unknown. Review the intended schedule before activation.',
            'schedule_in_past'=>'The retained schedule contains a past time. Review timing before activation.'] as $key=>$message)
            if (!empty($review[$key])) $html.='<p class="notice">'.growthOwnerEscape($message).'</p>';
        if (($review['prerequisite_review_status']??null)==='unavailable') $html.='<p class="notice">Some symbolic prerequisites could not be inspected. Native validation is still required.</p>';
        if (!empty($review['unresolved_prerequisites']))
            $html.='<h4>Unresolved stage references</h4><p>Resolve missing or later prerequisites before activation. Saving the draft is still possible.</p>'.growthOwnerReadable($review['unresolved_prerequisites']);
        return $html.'</div>';
    }
    if (($preview['result_kind']??null)==='trial'||(((array)($preview['definition']??[]))['mode']??null)==='trial')
        return '<section class="campaign-panel"><h3>Trial offer review</h3><p>Applying stores paused terms. No service is issued.</p>'.growthOwnerReadable($facts).'</section>';
    $conditions=growthOwnerCampaignCommercialConditions((array)(((array)($facts['terms']??[]))['config']??[]));
    if ($conditions!=='') $conditions='<div class="campaign-panel"><h3>Reviewed eligibility conditions</h3>'.
        $conditions.'<details><summary>Native review evidence</summary>'.growthOwnerReadable($facts).'</details></div>';
    foreach ($facts['trial_destinations']??[] as $destination) {
        $d=(array)$destination;
        $sources=array_map(static fn($x)=>$x==='benefit'?'Campaign benefit':'Message '.((int)$x+1),$d['sources']);
        $conditions.='<section class="campaign-panel"><h3>Offer #'.growthOwnerEscape($d['offer_id']).' · '.
            (isset($d['round'])?'Round '.growthOwnerEscape($d['round']):'Unpinned').'</h3>'.
            growthOwnerCampaignState('trial',$d).'<p>'.growthOwnerEscape(implode(' / ',$sources)).'</p>';
        if (isset($d['audience'])) $conditions.=growthOwnerCampaignFacts((array)$d['audience'],[
            'eligible'=>'Eligible','overlap'=>'Overlapping','winner'=>'Winning offer','unknown'=>'Unknown','plan_available'=>'Plan available']).
            '<p class="muted">Simulated within the defined audience, before consent and stage conditions. Confirmation rechecks eligibility.</p>';
        else $conditions.='<p class="notice">No round-specific preview. Select a current destination to pin the button.</p>';
        $conditions.='</section>';
    }
    if (!isset($facts['campaign_stages'])) return $conditions===''?null:$conditions;
    $plan=(array)$facts['campaign_stages'];
    $html='<div class="campaign-panel"><h3>Reviewed campaign stages</h3><p class="muted">These are Native plan observations, not frozen recipients or proof of dispatch.</p><ol class="timeline">';
    foreach ($plan['items']??[] as $item) {
        $row=(array)$item;
        $html.='<li><div class="panel-heading"><h4>'.growthOwnerEscape($row['title']).'</h4><small>'.(!empty($row['terminal'])?'Terminal · retained':'Proposed').'</small></div>'.
            growthOwnerCampaignFacts(['purpose'=>$row['purpose'],'group'=>$row['group'],
                'deliverable'=>$row['observed_deliverable']],
                ['purpose'=>'Purpose','group'=>'Authored group','deliverable'=>'Observed deliverable']).
            '<p>Estimated start: '.growthOwnerCampaignTime($row['estimated_start_at']).'</p>'.
            (isset($row['conditions'])?'<details><summary>Prerequisites</summary>'.growthOwnerCampaignDefinition($row['conditions']).'</details>':'').'</li>';
    }
    $html.='</ol>';
    if (!empty($plan['removals'])) $html.='<h4>Pending rules to end</h4>'.growthOwnerReadable($plan['removals']);
    return $conditions.$html.'</div>';
}
function growthOwnerPreparedDraft(array $config,array $principal,string $csrf,string $instance,array $result,?array $context=null): string {
    $draft=$result['draft']??null;
    if (!$draft instanceof stdClass) $draft=json_decode(growthJson($draft),false,512,JSON_THROW_ON_ERROR);
    if (!$draft instanceof stdClass) return '';
    $route=['view'=>'campaigns','command'=>'campaign_operations','subaction'=>'preview','instance'=>$instance];
    $q=(object)['operation'=>'preview','operation_id'=>bin2hex(random_bytes(16)),'draft'=>$draft,'action'=>'save'];
    foreach (['saved_key','saved_revision','copy_source'] as $key) if (isset($result[$key])) $q->$key=$result[$key];
    $request=growthOwnerConsoleRequest(['command'=>'campaign_operations','method'=>'POST','instance'=>$instance,'body'=>$q]);
    return '<div class="prepared-draft"><h1>Review a working definition</h1><p class="muted">Edit the actual Native draft. Save, apply and activate are distinct reviewed actions; preparing an operation does not execute it.</p>'.
        (isset($result['source_contracts'])?growthOwnerCampaignSourceContracts((array)$result['source_contracts']):'').
        growthOwnerWorkspaceForm($config,$principal,$route,$csrf,$request,[],false,growthOwnerCampaignReturnFields($context),$result).'</div>';
}
function growthOwnerCampaignAudience(array $scope): string {
    $groups=['observed_members'=>'Matched accounts','observed_deliverable'=>'Observed deliverable','unknown_membership'=>'Unknown membership'];
    $html='<div class="overview-kpis campaign-kpis">';
    foreach ($groups as $key=>$label) {
        $row=(array)($scope[$key]??[]);
        $html.=growthOwnerCampaignNumber($label,$row['count']??null,match($key) {
            'observed_members'=>'Known matching source rows','observed_deliverable'=>'Native preference / moderation observation',
            default=>'Separate from known matches'
        },'customers');
    }
    $html.='</div><div class="campaign-split"><section class="campaign-panel"><h2>Protected overlap and test evidence</h2>'.
        '<p class="muted">Overlapping groups, not automatic exclusions. Unknown policy coverage is not zero.</p>'.
        '<div class="table-wrap campaign-table" tabindex="0" role="region" aria-label="Audience overlap"><table><thead><tr><th scope="col">Population</th><th scope="col">Protected treatment</th><th scope="col">Protected control</th><th scope="col">Test accounts</th></tr></thead><tbody>';
    foreach ($groups as $key=>$label) {
        $row=(array)($scope[$key]??[]);
        $html.='<tr><th scope="row">'.$label.'</th>';
        foreach (['protected_treatment','protected_control','test_accounts'] as $field) $html.='<td>'.growthOwnerFormatNumber($row[$field]??null).'</td>';
        $html.='</tr>';
    }
    return $html.'</tbody></table></div></section><section class="campaign-panel"><h2>Observation</h2>'.
        growthOwnerCampaignFacts($scope,['purpose'=>'Purpose','as_of'=>'Source observation','membership_frozen'=>'Membership frozen','launch_authorized'=>'Launch authorized']).
        growthOwnerCampaignExtra('Group dependencies and scope evidence',$scope,['purpose','as_of','membership_frozen','launch_authorized',...array_keys($groups)]).
        '<p class="chart-note muted">Preview does not save a group, allocate arms, activate a rule or send messages.</p></section></div>';
}
// A successful selection result is an exact source-bound input, not a
// permission grant or send list. Import it through the existing no-effect
// request import path; a subsequent explicit run performs normal validation.
function growthOwnerSelectionReuse(array $result,string $csrf): string {
    $handle=(array)($result['selection']??[]);
    if ($csrf===''||($result['ok']??false)!==true||!is_string($handle['instance']??null)||
        !isset($handle['source_id'],$handle['selection'],$handle['membership_sha256'])) return '';
    $html='<section class="campaign-panel"><h3>Reuse selection</h3><p class="muted">Import the exact source-bound handle into a new read request. No report runs until you submit it; changed membership is revalidated.</p><div class="actions">';
    foreach (['commercial_quote'=>'Use selection in quote','audience_preview'=>'Use selection in audience preview'] as $command=>$label) {
        foreach (growthApiCommercialSchemas()[$command]['oneOf'] as $index=>$schema)
            if (isset(((array)$schema['properties'])['selection'])) {
                $instance=$handle['instance'];
                $route=['view'=>'campaigns','command'=>$command,'variant'=>(string)$index,'instance'=>$instance];
                $import=growthJson(['command'=>$command,'method'=>'GET','instance'=>$instance,'query'=>['selection'=>$handle]]);
                $html.=growthOwnerPostStart($route,$csrf,'import_request').growthOwnerHidden(['import'=>$import]).
                    '<button class="secondary">'.growthOwnerEscape($label).'</button></form>';
                break;
            }
    }
    return $html.'</div></section>';
}
function growthOwnerQuoteSensitivity(array $e): string {
    $boundary=(array)($e['break_even']??[]);
    $bps=$boundary['feasible_integer_bps']??null;
    $direction=match($boundary['direction']??null) {
        'at_least'=>'At least','at_most'=>'At most',default=>null
    };
    // The fractional crossing is approximate. Only the model's feasible
    // whole basis point has the promised direction at the boundary.
    $threshold=match($boundary['status']??null) {
        'any_rate'=>'Any rate from 0% to 100%',
        'unattainable'=>'Unattainable from 0% to 100%',
        'attainable'=>is_int($bps)&&$direction!==null?
            $direction.' '.number_format($bps/100,2,'.','').'% ('.growthOwnerFormatNumber($bps).' bps)':'Not available',
        default=>'Not available'
    };
    $html='<h3>Break-even against ordinary terms</h3><p><strong>'.$threshold.'</strong> · Offer conversion needed to match or exceed ordinary contribution.</p>';
    if (($e['whole_scope_quote_coverage']??null)!==true)
        $html.='<p class="coverage-warning">Incomplete quote coverage. Estimates apply only to paired requests.</p>';
    $rows=(array)($e['sensitivity']??[]);
    if (!$rows) return $html.'<p class="muted">No sensitivity scenarios supplied.</p>';
    $html.='<h3>Offer sensitivity</h3><p class="muted">Positive differences favor the offer under these assumptions. Negative headroom exceeds modeled capacity. No capacity is reserved.</p>'.
        '<div class="table-wrap campaign-table comparison-values" tabindex="0" role="region" aria-label="Offer sensitivity"><table><thead><tr>';
    $html.='<th scope="col">Assumed rate</th>';
    foreach (['Expected conversions','Contribution (Toman)','Vs ordinary (Toman)','Vs no action (Toman)','Headroom (conversions)'] as $label)
        $html.='<th scope="col" class="numeric-heading">'.$label.'</th>';
    $html.='</tr></thead><tbody>';
    foreach ($rows as $row) {
        $r=(array)$row;$rate=$r['offer_conversion_bps']??null;
        $html.='<tr><th scope="row">'.(is_int($rate)?number_format($rate/100,2,'.','').'%':'Not available').'</th>'.
            '<td>'.growthOwnerDecisionNumber($r['expected_conversions']??null).'</td>'.
            '<td>'.growthOwnerDecisionNumber($r['expected_contribution_toman']??null).'</td>';
        foreach (['incremental_contribution_toman','incremental_vs_no_action_toman','capacity_headroom_conversions'] as $key)
            $html.='<td>'.growthOwnerDecisionNumber($r[$key]??null,true).'</td>';
        $html.='</tr>';
    }
    return $html.'</tbody></table></div>';
}

function growthOwnerCampaignQuote(array $route,string $csrf,?array $request,array $result): string {
    $quote=(array)($result['quote']??[]);$ordinary=(array)($quote['ordinary_prices']??[]);$prospective=(array)($quote['prospective_prices']??[]);
    $comparison=(array)($quote['price_comparison']??[]);$paired=$quote['comparable_requests']??null;
    $html='<div class="overview-kpis campaign-kpis">';
    if ($prospective) {
        $html.=growthOwnerCampaignNumber('Ordinary paired total',$paired>0?($comparison['paired_ordinary_total_toman']??null):null,'Toman · same comparable requests','wallet').
            growthOwnerCampaignNumber('Prospective paired total',$paired>0?($comparison['paired_prospective_total_toman']??null):null,'Toman · same comparable requests','wallet').
            growthOwnerCampaignNumber('Comparable requests',$paired,'Known prices in both scenarios','analytics');
    } else {
        $html.=growthOwnerCampaignNumber('Known quoted total',($ordinary['known_price_requests']??0)>0?($ordinary['sum_toman']??null):null,'Toman · known ordinary requests only','wallet').
            growthOwnerCampaignNumber('Known prices',$ordinary['known_price_requests']??null,'Quoted requests, not purchases','analytics').
            growthOwnerCampaignNumber('Unknown prices',$ordinary['unknown_price_requests']??null,'Not treated as zero','history');
    }
    $html.='</div><div class="campaign-split"><section class="campaign-panel"><h2>Quote coverage</h2>';
    foreach (['Ordinary'=>$ordinary,'Prospective'=>$prospective] as $label=>$prices) if ($prices) {
        $html.='<h3>'.$label.'</h3>'.growthOwnerCampaignFacts($prices,['known_price_requests'=>'Known prices','unknown_price_requests'=>'Unknown prices','min_toman'=>'Minimum (Toman)','max_toman'=>'Maximum (Toman)']).
            growthOwnerCampaignExtra('Qualification reasons and price evidence',$prices,['known_price_requests','unknown_price_requests','min_toman','max_toman']);
    }
    $html.='</section><section class="campaign-panel"><h2>Interpretation</h2><p>Native prices are conditional local observations, not admission or reserved capacity. Quotes do not establish realized revenue or profit.</p>'.
        growthOwnerCampaignFacts($quote,['comparable_requests'=>'Comparable requests','incremental_saving_toman'=>'Paired difference (Toman)']).
        growthOwnerCampaignExtra('Allowance, audience, preflight and economic evidence',$quote,['ordinary_prices','prospective_prices','comparable_requests','incremental_saving_toman','page','ordinary_units','prospective_units','reward_evidence','preflight','economic_comparison']).'</section></div>';
    // Read typed JSON objects at each keyed level, leaving exact records intact.
    if (isset($quote['preflight'])) {
        $p=(array)$quote['preflight'];
        $exposure=(array)($p['deliverable_reward_exposure']??[]);
        $statuses=(array)($p['deliverable_quote_statuses']??[]);
        $reasons=(array)($p['deliverable_quote_reasons']??[]);
        $html.='<section class="campaign-panel"><h2>Audience and operational preflight</h2>'.
            growthOwnerCampaignAudience((array)$p['scope']).
            '<h3>Deliverable quote and reward coverage</h3><p class="muted">Observed delivery preferences are not launch clearance. Quote maximums are not earned credits.</p>';
        foreach (['ordinary'=>'Ordinary','prospective'=>'Prospective'] as $key=>$label) {
            if (!isset($exposure[$key])) continue;
            $html.='<h4>'.$label.'</h4>'.growthOwnerCampaignFacts((array)$exposure[$key],
                ['maximum_total_toman'=>'Known maximum total (Toman)','known_requests'=>'Known reward requests','unknown_requests'=>'Unknown requests','conditional_requests'=>'Conditional requests']).
                growthOwnerDetails('Quote statuses and reasons',['statuses'=>$statuses[$key]??[],
                    'reasons'=>$reasons[$key]??[]]);
        }
        $html.=growthOwnerDetails('Overlapping operational markers',$p['operational_markers']??[]).'</section>';
    }
    if (isset($quote['economic_comparison'])) {
        $e=(array)$quote['economic_comparison'];
        $html.='<section class="campaign-panel quote-economics"><h2>Economic alternatives</h2>'.
            '<p class="muted">Explicit assumptions over paired known quotes. Estimated contribution, not realized profit. Unknown prices or costs are not zero.</p>'.
            growthOwnerCampaignFacts($e,['population'=>'Population basis','scope_requests'=>'Requests in scope','paired_requests'=>'Paired known requests',
                'unpaired_requests'=>'Unpaired requests','observation_days'=>'Observation days','fixed_incremental_toman'=>'Fixed incremental cost (Toman)','launch_authorized'=>'Launch authorized']).
            '<div class="table-wrap" tabindex="0" role="region" aria-label="Economic alternatives"><table><thead><tr><th scope="col">Alternative</th><th scope="col">Expected contribution (Toman)</th><th scope="col">Assumed reward per conversion (Toman)</th><th scope="col">Reward cost basis</th></tr></thead><tbody>';
        foreach (['ordinary_without_proposed_offer'=>'Ordinary','proposed_offer'=>'Proposed offer','no_action_under_ordinary_terms'=>'No action'] as $key=>$label) {
            $arm=(array)($e[$key]??[]);
            $html.='<tr><th scope="row">'.$label.'</th>';
            foreach (['expected_contribution_toman','expected_service_reward_per_conversion_toman'] as $f)
                $html.='<td>'.growthOwnerDecisionNumber($arm[$f]??null).'</td>';
            $basis=$arm['service_reward_cost_basis']??null;
            $html.='<td>'.growthOwnerDisplayValue(is_string($basis)?growthOwnerLabel($basis):null).'</td></tr>';
        }
        $offer=(array)($e['proposed_offer']??[]);
        $html.='</tbody></table></div>'.growthOwnerCampaignFacts($offer,
            ['incremental_contribution_toman'=>'Estimated difference vs ordinary (Toman)','incremental_vs_no_action_toman'=>'Estimated difference vs no action (Toman)',
            'expected_service_reward_credit_toman'=>'Estimated Wallet reward credits (Toman)']).
            growthOwnerQuoteSensitivity($e).
            growthOwnerDetails('Break-even, sensitivity and assumptions',$quote['economic_comparison']).'</section>';
    }
    if (isset($quote['reward_evidence'])) {
        $rewards=(array)$quote['reward_evidence'];
        $html.='<section class="campaign-panel"><h2>Service reward exposure</h2><p class="muted">Native maximum under quoted terms; not earned, credited or deducted from the payable price. Source: '.growthOwnerDisplayValue($rewards['support']??null).'</p>';
        foreach (['ordinary'=>'Ordinary','prospective'=>'Prospective'] as $key=>$label) if (isset($rewards[$key])) {
            $html.='<h3>'.$label.'</h3>'.growthOwnerCampaignFacts((array)$rewards[$key],
                ['maximum_total_toman'=>'Maximum quoted reward (Toman)','known_requests'=>'Known requests','none_requests'=>'Known no reward','unknown_requests'=>'Unknown requests','conditional_requests'=>'Of unknown: conditional']);
        }
        if (isset($rewards['comparison'])) $html.=growthOwnerCampaignFacts((array)$rewards['comparison'],
            ['comparable_requests'=>'Comparable reward requests','unknown_comparison'=>'Unknown comparison','incremental_maximum_reward_toman'=>'Paired maximum difference (Toman)']);
        $html.='</section>';
    }
    if (isset($quote['ordinary_units'])||isset($quote['prospective_units'])) {
        $html.='<section class="campaign-panel"><h2>Quoted allowance</h2><p class="muted">Totals cover only qualified finite requests. Unlimited and unknown requests are separate; scenarios are not an allocation of capacity.</p><div class="table-wrap campaign-table" tabindex="0" role="region" aria-label="Quoted allowance"><table><thead><tr><th scope="col">Scenario / unit</th><th scope="col">Finite requests</th><th scope="col">Purchased</th><th scope="col">Effective</th><th scope="col">Bonus</th><th scope="col">Unlimited</th><th scope="col">Unknown</th></tr></thead><tbody>';
        foreach (['ordinary_units'=>'Ordinary','prospective_units'=>'Prospective'] as $key=>$label) {
            foreach ((array)($quote[$key]??[]) as $unit=>$entry) {
                $r=(array)$entry;$finite=$r['known_finite_requests']??null;
                $html.='<tr><th scope="row">'.$label.' · '.growthOwnerEscape(match($unit){'duration_seconds'=>'Seconds','volume_bytes'=>'Bytes',default=>growthOwnerLabel($unit)}).'</th><td>'.growthOwnerFormatNumber($finite).'</td>';
                foreach (['purchased_total','effective_total','bonus_total'] as $field) $html.='<td>'.growthOwnerFormatNumber($finite>0?($r[$field]??null):null).'</td>';
                foreach (['unlimited_requests','unknown_requests'] as $field) $html.='<td>'.growthOwnerFormatNumber($r[$field]??null).'</td>';
                $html.='</tr>';
            }
        }
        $html.='</tbody></table></div></section>';
    }
    if (is_array(((array)($quote['page']??[]))['rows']??null)) {
        $page=(array)$quote['page'];
        $dimensions=(array)($quote['distribution_dimensions']??[]);
        $html.='<section class="campaign-panel"><h2>'.($dimensions?'Quote distribution':'Quote records').'</h2>'.growthOwnerCampaignQuoteRows($page,$dimensions).growthOwnerWorkspacePagination($route,$csrf,$request,$page,$result['instance']??null,$quote['result_sha256']??null).'</section>';
    }
    return $html;
}
function growthOwnerCampaignQuoteRows(array $page,array $dimensions=[]): string {
    $html='<p class="muted">Returned '.growthOwnerEscape($page['returned']??count($page['rows'])).($dimensions?' groups':' requests').
        (isset($page['total'])?' of '.growthOwnerEscape($page['total']):'').'</p>';
    // The selected dimensions are ordered by the registered request, not
    // arbitrary scalar discovery in a nested object. Preserve nulls, arrays,
    // booleans, exact record evidence and the original page/digest contract.
    if ($dimensions||($page['rows']&&array_key_exists('dimensions',(array)$page['rows'][0]))) {
        if (!$dimensions) $dimensions=array_keys((array)((array)$page['rows'][0])['dimensions']);
        $columns=[];
        foreach ($dimensions as $key) $columns[$key]=growthOwnerDataLabel($key);
        $columns['requests']='Requests';
        $rows=[];
        foreach ($page['rows'] as $entry) {
            $r=(array)$entry;$row=(array)($r['dimensions']??[]);
            $rows[]=$row+['requests'=>$r['requests']??null];
        }
        return $html.'<p class="muted">Request frequency by selected dimensions; groups are not unique customers. Unknown values are not zero.</p><p class="muted">Grouped by: '.growthOwnerEscape(implode(', ',array_values(array_diff_key($columns,['requests'=>true])))).'</p>'.
            growthOwnerAnalyticsRecordTable($rows,$columns,'No quote groups in this scope.',$page['rows']);
    }
    if (!$page['rows']) return $html.'<p class="muted">No quote records in this scope.</p>';
    $html.='<div class="table-wrap campaign-table" tabindex="0" role="region" aria-label="Native quote records"><table><thead><tr><th scope="col">Customer</th><th scope="col">Route</th><th scope="col">Ordinary price (Toman)</th><th scope="col">Prospective price (Toman)</th><th scope="col">Evidence</th></tr></thead><tbody>';
    foreach ($page['rows'] as $entry) {
        $r=(array)$entry;$a=(array)($r['ordinary']??[]);$b=(array)($r['prospective']??[]);
        $html.='<tr><th scope="row">'.growthOwnerDisplayValue($r['customer_id']??null).'</th><td>'.growthOwnerDisplayValue($r['route']??null).'</td>';
        foreach ([$a,$b] as $q) {
            $html.='<td>'.growthOwnerFormatNumber($q['final_price_toman']??null).
                '<small class="source-age">'.growthOwnerDisplayValue($q['status']??null).'</small>';
            if (isset($q['conditional_price_toman'])&&($q['final_price_toman']??null)===null)
                $html.='<small class="source-age">Conditional candidate: '.growthOwnerFormatNumber($q['conditional_price_toman']).' Toman (not final)</small>';
            if (isset($q['reward_qualification'])) {
                $maximum=growthCommercialRewardMaximum($q);
                $html.='<small class="source-age">Maximum reward: '.growthOwnerFormatNumber($maximum).' Toman · '.growthOwnerDisplayValue($q['reward_qualification']).' · not credited</small>';
            }
            if (isset($q['order_id'])) $html.='<small class="source-age">Order #'.growthOwnerDisplayValue($q['order_id']).'</small>';
            $offer=(array)($q['offer']??[]);
            if (isset($offer['id'])) $html.='<small class="source-age">Add-on offer #'.growthOwnerDisplayValue($offer['id']).'</small>';
            $payment=(array)($q['payment']??[]);$selected=(array)($payment['selected']??[]);
            if ($selected) {
                $network=($selected['network_known']??null)===true?($selected['network']??'Not applicable'):'Unknown';
                $html.='<small class="source-age">Payment: '.growthOwnerDisplayValue($selected['method']??null).
                    ' / '.growthOwnerDisplayValue($network).' / '.growthOwnerDisplayValue($payment['selected_availability']??null).'</small>';
            }
            $html.='</td>';
        }
        $html.='<td>'.growthOwnerDetails('Exact quote',$r).'</td></tr>';
    }
    return $html.'</tbody></table></div>';
}
function growthOwnerCampaignReadCall(string $csrf,string $instance,string $command,string $campaign,?int $days=null): string {
    $route=['view'=>'campaigns','command'=>$command,'instance'=>$instance];
    return growthOwnerPostStart($route,$csrf,'run_request').growthOwnerHidden(['command'=>$command,'method'=>'GET','instance'=>$instance,'campaign'=>$campaign]).'<label class="field"><span>Observation days</span><input name="days" inputmode="numeric" required'.($days!==null?' placeholder="'.growthOwnerEscape((string)$days).'"':'').'></label><button class="secondary">'.growthOwnerEscape(growthOwnerWorkspaces()['campaigns'][2][$command]).'</button></form>';
}
function growthOwnerCampaignRate(mixed $value): string {
    return (is_float($value)||is_int($value))&&is_finite((float)$value)?growthOwnerEscape(number_format((float)$value*100,2)).'%':growthOwnerDisplayValue(null);
}
function growthOwnerCampaignArmComparison(array $row,array $out): string {
    $comparison=(array)($row['comparison']??$row['primary']??[]);
    $context=(array)($row['measurement']??$row['context']??[]);
    $endpoint=$out['primary_endpoint']??$comparison['primary_endpoint']??$context['primary_endpoint']??null;
    $field=match($endpoint){'unique_positive_completed_buy'=>'unique_positive_buy','unique_positive_completed_buy_or_renew'=>'unique_positive_completed',default=>null};
    $arms=(array)($comparison['arms']??$out['arms']??[]);
    $html='<div class="campaign-split"><section class="campaign-panel"><h2>Fixed-arm comparison</h2><p class="muted">'.growthOwnerEscape(match($endpoint){
        'unique_positive_completed_buy'=>'Accounts with positive completed purchase',
        'unique_positive_completed_buy_or_renew'=>'Accounts with positive completed purchase or renewal',
        default=>'Registered primary endpoint'
    }).' · original assigned accounts</p><div class="table-wrap campaign-table" tabindex="0" role="region" aria-label="Fixed-arm endpoint"><table><thead><tr><th scope="col">Arm</th><th scope="col">Assigned</th><th scope="col">Observed endpoint</th><th scope="col">Rate</th></tr></thead><tbody>';
    foreach (['treatment','control'] as $arm) {
        $a=(array)($arms[$arm]??[]);$k=$a['observed_primary']??($field!==null?($a[$field]??null):null);
        $html.='<tr><th scope="row">'.ucfirst($arm).'</th><td>'.growthOwnerFormatNumber($a['assigned']??$row['assigned'][$arm]??null).'</td><td>'.
            growthOwnerFormatNumber($k).'</td><td>'.growthOwnerCampaignRate($a['rate']??null).'</td></tr>';
    }
    $html.='</tbody></table></div><div class="metric-chart">';
    foreach (['treatment','control'] as $arm) {
        $rate=((array)($arms[$arm]??[]))['rate']??null;
        if ((!is_int($rate)&&!is_float($rate))||!is_finite((float)$rate)||$rate<0||$rate>1) continue;
        $html.='<div class="metric-row"><span>'.ucfirst($arm).'</span><svg viewBox="0 0 100 8" preserveAspectRatio="none" aria-hidden="true" focusable="false"><rect class="bar-track" width="100" height="8" rx="1"/><rect class="bar-fill" width="'.growthOwnerEscape(sprintf('%.6F',(float)$rate*100)).'" height="8" rx="1"/></svg><strong>'.growthOwnerCampaignRate($rate).'</strong></div>';
    }
    $delta=$comparison['observed_difference_pp']??$out['incremental_rate_pp']??null;
    $html.='</div><p class="chart-note muted">Rate scale: 0–100%. An unavailable rate is not plotted as zero.</p></section><section class="campaign-panel"><h2>Evidence and interpretation</h2>'.
        growthOwnerCampaignFacts(['observed_difference_pp'=>$delta,'status'=>$out['status']??$row['status']??null,'window'=>$out['window_days']??$row['observation_days']??null,
            'start'=>$out['start']??$context['start']??null,'admission_end_exclusive'=>$out['admission_end_exclusive']??null,'observation_end_exclusive'=>$out['observation_end_exclusive']??null,
            'observed'=>$out['observed_at']??$row['observed_at']??null,'admission'=>$out['admission_window_elapsed']??$comparison['admission_window_mature']??null],
            ['observed_difference_pp'=>'Observed difference (percentage points)','status'=>'Observation status','window'=>'Observation days','start'=>'Registered start (UTC)','admission_end_exclusive'=>'Admission end (exclusive)','observation_end_exclusive'=>'Observation end (exclusive)','observed'=>'Observed at','admission'=>'Admission window elapsed']).
        '<p class="chart-note muted">Original arms are not automatically causal proof. Compare like endpoints and windows; exposure and long-horizon retained value are separate evidence.</p>'.
        growthOwnerCampaignExtra('Intervals and comparison evidence',$comparison,['arms','observed_difference_pp','primary_endpoint']).'</section></div>';
    if (isset($out['service_reward_support'])) {
        $html.='<section class="campaign-panel"><h2>Verified service reward credits</h2><p class="muted">Native support: '.growthOwnerDisplayValue($out['service_reward_support']).'. Admitted checkout purchases and renewals; current retained Wallet evidence, not profit or causal impact. Follow-up includes only original primary converters.</p>'.
            '<div class="table-wrap" tabindex="0" role="region" aria-label="Fixed-arm reward credits"><table><thead><tr><th scope="col">Arm / window</th><th scope="col">Known credits (Toman)</th><th scope="col">Known operations</th><th scope="col">Unknown operations</th></tr></thead><tbody>';
        foreach (['treatment','control'] as $arm) {
            $source=(array)($out['arms'][$arm]??[]);
            foreach (['Admission'=>$source,'Follow-up'=>(array)($source['post_admission_followup']??[])] as $window=>$part) {
                $credit=(array)($part['reward_credits']??[]);
                $html.='<tr><th scope="row">'.ucfirst($arm).' / '.$window.'</th>';
                foreach (['known_total_toman','known_records','unknown_records'] as $key) $html.='<td>'.growthOwnerFormatNumber($credit[$key]??null).'</td>';
                $html.='</tr>';
            }
        }
        $html.='</tbody></table></div><p class="chart-note muted">Unknown operations are excluded from the known subtotal; they are not zero rewards.</p></section>';
    }
    return $html;
}
function growthOwnerCampaignLongValue(array $value): string {
    $html='<section class="campaign-panel"><h2>Longer-horizon retained value</h2><p class="muted">Separate observation window · '.growthOwnerCampaignTime($value['window_start']??null).' to '.growthOwnerCampaignTime($value['window_end_exclusive']??null).' (exclusive). Retained positive service net is not profit or causal incremental revenue.</p>'.
        '<div class="table-wrap campaign-table" tabindex="0" role="region" aria-label="Longer-horizon retained value"><table><thead><tr><th scope="col">Arm</th><th scope="col">Original assigned</th><th scope="col">Missing current accounts</th><th scope="col">Coverage review accounts</th><th scope="col">Retained positive net (Toman)</th><th scope="col">Net per assigned (Toman)</th></tr></thead><tbody>';
    foreach (['treatment','control'] as $arm) {
        $r=(array)(((array)($value['arms']??[]))[$arm]??[]);
        $html.='<tr><th scope="row">'.ucfirst($arm).'</th>';
        foreach (['assigned','missing_current_accounts','coverage_review_accounts','retained_positive_service_net_toman','retained_net_per_assigned_toman'] as $key) $html.='<td>'.growthOwnerDisplayValue($r[$key]??null).'</td>';
        $html.='</tr>';
    }
    return $html.'</tbody></table></div>'.growthOwnerCampaignFacts($value,['source_cutoff'=>'Source cutoff','window_elapsed'=>'Observation window elapsed']).'</section>';
}
function growthOwnerCampaignJourney(array $journey): string {
    $aggregate=(array)($journey['aggregate']??[]);
    $html='<div class="overview-kpis campaign-kpis">'.
        growthOwnerCampaignNumber('Registered occurrences',$aggregate['registered_occurrences']??null,'Explicitly registered original and supplemental records','campaigns').
        growthOwnerCampaignNumber('Reported occurrences',$aggregate['reported_occurrences']??null,'Actual source evidence','history').
        growthOwnerCampaignNumber('Measurable occurrences',$aggregate['measurable_occurrences']??null,'Attribution windows available','analytics').'</div>'.
        '<section class="campaign-panel"><h2>Actual registered occurrences</h2><p class="muted">Source cutoff: '.growthOwnerCampaignTime($journey['source_cutoff']??null).' · '.(($journey['complete']??false)?'Complete reported scope':'Partial or unavailable evidence').'</p>';
    if (empty($journey['occurrences'])) $html.='<p class="muted">No occurrence evidence returned.</p>';
    else {
        $html.='<div class="table-wrap campaign-table" tabindex="0" role="region" aria-label="Registered campaign occurrences"><table><thead><tr><th scope="col">Role / dispatch ID</th><th scope="col">Occurrence (UTC)</th><th scope="col">State</th><th scope="col">Frozen</th><th scope="col">ACK</th><th scope="col">Unknown delivery</th></tr></thead><tbody>';
        foreach ($journey['occurrences'] as $item) {
            $o=(array)$item;$b=(array)($o['broadcast']??[]);$c=(array)($b['counts']??[]);
            $html.='<tr><th scope="row">'.growthOwnerEscape(growthOwnerLabel((string)($o['role']??'occurrence'))).'<small class="reference">'.growthOwnerEscape($o['broadcast_id']??'Unknown').'</small></th><td>'.
                growthOwnerCampaignTime($o['occurrence_at']??null).'</td><td>'.growthOwnerDisplayValue($o['job_status']??$o['status']??null).'</td><td>'.
                growthOwnerFormatNumber($b['total']??null).'</td><td>'.growthOwnerFormatNumber($c['acknowledged']??null).'</td><td>'.growthOwnerFormatNumber($c['unknown']??null).'</td></tr>';
        }
        $html.='</tbody></table></div>';
    }
    return $html.'<p class="chart-note muted">Per-send totals are not unique people. Acknowledgement is not reading; attribution is not fixed-arm impact.</p>'.
        growthOwnerCampaignExtra('Aggregate and coverage evidence',$aggregate,['registered_occurrences','reported_occurrences','measurable_occurrences']).'</section>';
}
// Compare returned observations without pooling independent assignments.
function growthOwnerCampaignComparisonOverview(array $rows,string $command): string {
    $journey=$command==='campaign_journey';
    $html='<section class="campaign-panel"><h2>'.($journey?'Journey overview':'Observation overview').'</h2><p class="muted">Each row is one registered campaign and source. Assigned arms and observation windows are independent. Unknown values are not zero.</p>'.
        '<div class="table-wrap campaign-table" tabindex="0" role="region" aria-label="Campaign observation summary"><table><thead><tr><th scope="col">Campaign / source</th><th scope="col">Observation scope</th>'.
        ($journey?'<th scope="col">Registered occurrences</th><th scope="col">Reported occurrences</th><th scope="col">Measurable occurrences</th>':'<th scope="col">Treatment · observed / assigned</th><th scope="col">Control · observed / assigned</th><th scope="col">Difference (pp)</th>').
        '<th scope="col">Evidence</th></tr></thead><tbody>';
    foreach (array_values($rows) as $i=>$item) {
        $r=(array)$item;$o=(array)($r['outcome']??[]);$m=(array)($r['measurement']??$r['context']??[]);
        $comparison=(array)($r['comparison']??$r['primary']??[]);
        $endpoint=$o['primary_endpoint']??$comparison['primary_endpoint']??$m['primary_endpoint']??null;
        $field=match($endpoint){'unique_positive_completed_buy'=>'unique_positive_buy','unique_positive_completed_buy_or_renew'=>'unique_positive_completed',default=>null};
        $html.='<tr><th scope="row">'.growthOwnerEscape($r['campaign_id']??'Unknown').'<small class="reference">'.growthOwnerEscape($r['instance']??'Unknown source').'</small></th><td>'.
            ($endpoint===null?growthOwnerDisplayValue(null):growthOwnerEscape(growthOwnerDataLabel($endpoint))).'<small class="source-age">Start: '.growthOwnerCampaignTime($o['start']??$m['start']??null).'</small>'.
            '<small class="source-age">Observation days: '.growthOwnerFormatNumber($o['window_days']??$r['observation_days']??null).' · Admission days: '.growthOwnerFormatNumber($m['admission_days']??null).'</small>'.
            '<small class="source-age">'.growthOwnerDisplayValue($o['status']??$r['status']??$r['measurement_status']??null,'status').'</small></td>';
        if ($journey) {
            $j=(array)($o['journey']??[]);$a=(array)($j['aggregate']??[]);
            foreach (['registered_occurrences','reported_occurrences','measurable_occurrences'] as $key) $html.='<td>'.growthOwnerFormatNumber($a[$key]??null).'</td>';
        } else {
            $arms=(array)($comparison['arms']??$o['arms']??[]);
            foreach (['treatment','control'] as $arm) {
                $a=(array)($arms[$arm]??[]);$k=$a['observed_primary']??($field!==null?($a[$field]??null):null);
                $html.='<td><strong>'.growthOwnerCampaignRate($a['rate']??null).'</strong><small class="source-age">'.
                    growthOwnerFormatNumber($k).' / '.growthOwnerFormatNumber($a['assigned']??$r['assigned'][$arm]??null).'</small></td>';
            }
            $html.='<td>'.growthOwnerDisplayValue($comparison['observed_difference_pp']??$o['incremental_rate_pp']??null,'observed_difference_pp').'</td>';
        }
        $html.='<td>'.(isset($r['error'])||isset($r['comparison_error'])||isset($r['journey_error'])||isset($r['long_value_error'])?'<small class="muted">Report error</small>':'').
            (empty($comparison['warnings'])?'':'<small class="source-age">Review comparison warnings</small>').
            '<a href="#campaign-observation-'.$i.'" data-open-report>Inspect evidence</a></td></tr>';
    }
    return $html.'</tbody></table></div><p class="muted">Compare only like endpoints, source scope and windows. These observations do not establish causality or a combined campaign result.</p></section>';
}
function growthOwnerCampaignMeasurements(string $csrf,string $command,array $result): string {
    $rows=$result['campaigns']??[];
    $html='<p class="muted">'.(($result['complete']??false)?'Returned registry/report scope is complete.':'Some registered evidence is incomplete or unavailable.').' Independent source observations; do not pool campaigns.</p>';
    $html.=growthOwnerTrialComparison($csrf,$result);
    if (!$rows) return $html.'<p class="muted">No registered campaigns or reserved arms in this scope.</p>';
    if ($command==='measurements') {
        $html.='<div class="table-wrap campaign-table" tabindex="0" role="region" aria-label="Registered measurements"><table><thead><tr><th scope="col">Campaign / source</th><th scope="col">Start (UTC)</th><th scope="col">Endpoint</th><th scope="col">Binding / status</th><th scope="col">Assigned arms</th><th scope="col">Evidence</th></tr></thead><tbody>';
        foreach ($rows as $item) {
            $r=(array)$item;$m=(array)($r['measurement']??[]);$a=(array)($r['assigned']??[]);
            $html.='<tr><th scope="row">'.growthOwnerEscape($r['campaign_id']??'Unknown').'<small class="reference">'.growthOwnerEscape($r['instance']??'Unknown').'</small></th><td>'.growthOwnerCampaignTime($m['start']??null).
                '</td><td>'.growthOwnerDisplayValue($m['primary_endpoint']??null).'</td><td>'.growthOwnerDisplayValue($m['binding']??null).'<small class="source-age">'.growthOwnerDisplayValue($r['measurement_status']??null).
                '</small></td><td>T: '.growthOwnerFormatNumber($a['treatment']??null).' · C: '.growthOwnerFormatNumber($a['control']??null).'</td><td>';
            if (isset($r['instance'],$r['campaign_id'])&&is_string($r['instance'])&&is_string($r['campaign_id']))
                $html.=growthOwnerCampaignReadCall($csrf,$r['instance'],'outcomes',$r['campaign_id'],is_int($m['admission_days']??null)?$m['admission_days']:null);
            $html.='</td></tr>';
        }
        return $html.'</tbody></table></div><p class="chart-note muted">Measurement registration is an explicit CRM registry operation, separate from Native campaign activation.</p>'.
            '<p>'.growthOwnerLink('Open registry tools',['view'=>'campaigns','command'=>'campaign_operations','subaction'=>'registry']).'</p>';
    }
    $html.=growthOwnerCampaignComparisonOverview($rows,$command);
    $multiple=count($rows)>1;
    foreach (array_values($rows) as $i=>$item) {
        $r=(array)$item;$out=(array)($r['outcome']??[]);$m=(array)($r['measurement']??$r['context']??[]);
        $id='campaign-observation-'.$i;
        $html.=$multiple?'<details class="campaign-report" id="'.$id.'"><summary>'.growthOwnerEscape($r['campaign_id']??'Registered campaign').' · '.growthOwnerEscape($r['instance']??'Unknown source').'</summary>':'<article class="campaign-report" id="'.$id.'">';
        $html.='<div class="panel-heading"><div><h2>'.growthOwnerEscape($r['campaign_id']??'Registered campaign').'</h2><p class="muted">'.growthOwnerEscape($r['instance']??'Unknown source').' · '.growthOwnerEscape(growthOwnerLabel((string)($r['measurement_status']??'unknown'))).'</p></div></div>';
        if (isset($r['error'])) $html.=growthOwnerNotice(growthOwnerError($r),true);
        if ($command==='campaign_journey') {
            $j=(array)($out['journey']??[]);
            $html.=$j?growthOwnerCampaignJourney($j):'<p class="muted">No registered occurrence report returned for this binding.</p>';
        } elseif ($out||isset($r['primary'])) $html.=growthOwnerCampaignArmComparison($r,$out);
        else $html.='<p class="muted">No fixed-arm outcome was returned.</p>';
        $native=(array)($out['native']??[]);
        $window=(array)($native['reward_claim_window']??[]);
        if ($window) {
            $html.='<section class="campaign-panel"><h2>Native service reward evidence</h2><p class="muted">Claims reserved in the admission window; current verified ledger state, not historical credit-time or fixed-arm conversion evidence.</p>'.
                growthOwnerCampaignFacts($window,['start'=>'Claim window start','end_exclusive'=>'Claim window end (exclusive)','observed'=>'Observed']);
            if (isset($window['promotion'])) $html.=growthOwnerCampaignFacts((array)$window['promotion'],[
                'bonus'=>'Credited (Toman)','pending'=>'Earned, awaiting credit (Toman)','promised'=>'Reserved, not earned (Toman)',
                'completed'=>'Full success','partial'=>'Verified partial success','released'=>'Released claims','unknown'=>'Unknown evidence',
                'net'=>'Retained net debit (Toman)','unique'=>'Distinct credited accounts']);
            else $html.='<p class="muted">The claim observation window has not started.</p>';
            $html.='</section>';
        }
        $long=(array)($r['long_value']??$out['long_horizon']??[]);
        if ($long) $html.=growthOwnerCampaignLongValue($long);
        $html.=growthOwnerCampaignFacts($m,['binding'=>'Measurement binding','start'=>'Registered start','admission_days'=>'Admission days','rule_id'=>'Native rule ID','broadcast_id'=>'Original dispatch ID']).
            growthOwnerDetails('Additional exact measurement evidence',array_diff_key($r,['campaign_id'=>true,'instance'=>true,'measurement_status'=>true])).($multiple?'</details>':'</article>');
    }
    return $html;
}
function growthOwnerCampaignReport(string $csrf,string $instance,array $q,array $report,?array $context): string {
    $kind=$q['kind']??null;
    $html='<section class="campaign-panel"><h2>Native '.growthOwnerEscape(growthOwnerLabel((string)$kind)).' report</h2><p class="muted">Source: '.growthOwnerEscape($instance).' · ID '.growthOwnerEscape($q['id']??'Unknown').'</p></section>';
    if ($kind==='trial') return $html.growthOwnerTrialReport($csrf,$instance,$q,$report,$context);
    if ($kind==='dispatch') {
        if (isset($report['outcome'])) $html.=growthOwnerCampaignDelivery((array)$report['outcome']);
        $html.='<section class="campaign-panel"><h2>Attribution evidence</h2><p class="muted">'.(($report['measurable']??false)?'Native tracking windows are available.':'Not measurable under the retained tracking windows.').'</p>'.
            growthOwnerCampaignFacts($report,['measurable'=>'Measurable','evidence_complete'=>'Evidence complete','tracked_ack'=>'Tracked ACK','unique_entry'=>'Distinct entries']).
            growthOwnerCampaignExtra('Exact attribution and conversion evidence',$report,['outcome','measurable','evidence_complete','tracked_ack','unique_entry']).'</section>';
    } elseif ($kind==='rule') {
        $html.='<section class="campaign-panel"><h2>Observed dispatch occurrences</h2><div class="table-wrap campaign-table" tabindex="0" role="region" aria-label="Native rule occurrences"><table><thead><tr><th scope="col">Dispatch</th><th scope="col">Occurrence (UTC)</th><th scope="col">State</th><th scope="col">Frozen recipients</th><th scope="col">ACK</th><th scope="col">Action</th></tr></thead><tbody>';
        foreach ($report['occurrences']??[] as $item) {
            $r=(array)$item;$o=(array)($r['outcome']??[]);$c=(array)($o['counts']??[]);
            $html.='<tr><th scope="row">'.growthOwnerDisplayValue($r['id']??null).'</th><td>'.growthOwnerCampaignTime($r['occurrence_at']??null).'</td><td>'.growthOwnerCampaignState('dispatch',$r).'</td><td>'.
                growthOwnerFormatNumber($o['total']??null).'</td><td>'.growthOwnerFormatNumber($c['acknowledged']??null).'</td><td>'.
                (isset($r['id'])?growthOwnerCampaignCall($csrf,$instance,['operation'=>'report','kind'=>'dispatch','id'=>growthUInt($r['id'])],'Inspect dispatch report',$context):'').'</td></tr>';
        }
        $html.='</tbody></table></div>';
        if (empty($report['occurrences'])) $html.='<p class="muted">No occurrences returned on this page.</p>';
        if (isset($report['next_after'])) $html.=growthOwnerCampaignCall($csrf,$instance,array_replace($q,['after'=>$report['next_after']]),'Next page',$context);
        if (isset($q['after'])) $html.=growthOwnerCampaignCall($csrf,$instance,array_diff_key($q,['after'=>true]),'First page',$context);
        $html.=growthOwnerCampaignExtra('Rule and schedule evidence',$report,['occurrences','next_after']).'</section>';
    } elseif ($kind==='promotion') {
        $wallet=array_key_exists('bonus',$report);$reward=array_key_exists('promised',$report);
        $html.='<div class="overview-kpis campaign-kpis">'.
            growthOwnerCampaignNumber('Consumed',$report['consumed']??null,'Recorded redemption state','analytics').
            growthOwnerCampaignNumber($reward?'Credited service reward':($wallet?'Wallet bonus':'Retained net'),$report[$wallet?'bonus':'net']??null,$wallet?'Toman · recorded promotional credit':'Toman · Native retained service facts','wallet').
            growthOwnerCampaignNumber('Unknown evidence',$report['unknown']??null,'Retained exceptions','history').'</div>'.
            '<section class="campaign-panel"><h2>Redemption and financial evidence</h2><p class="muted">Native report counts and amounts. Wallet credit is not service revenue; retained net is not profit.</p>'.
            growthOwnerCampaignFacts($report,$reward?['held'=>'Held','released'=>'Released','funded'=>'Funded','completed'=>'Full success','partial'=>'Verified partial success','net'=>'Retained net debit (Toman)','pending'=>'Earned, awaiting credit (Toman)','promised'=>'Reserved, not yet earned (Toman)','unique'=>'Distinct credited accounts']:
                ($wallet?['held'=>'Held','released'=>'Released','paid_count'=>'Paid count','principal'=>'Principal (Toman)','pending'=>'Pending bonus (Toman)','unique'=>'Recorded distinct accounts']:
                ['held'=>'Held','released'=>'Released','restored'=>'Restored','funded'=>'Funded','completed'=>'Completed','base'=>'Base (Toman)','saving'=>'Saving (Toman)','paid'=>'Paid (Toman)','refunded'=>'Refunded (Toman)','unique'=>'Recorded distinct accounts'])).
            growthOwnerCampaignExtra('Additional Native report evidence',$report).'</section>';
    }
    return $html;
}
function growthOwnerCampaignSummaryKeys(string $command): array {
    return match($command) {
        'commercial_quote'=>['requests','definition','selection','request','scenario','view','group_by','preflight','economics','limit','offset'],
        'audience_preview'=>['definition','selection','purpose'],
        default=>['campaign','days','view']
    };
}
function growthOwnerCampaignWorkspace(array $config,array $principal,array $route,string $csrf,?array $request,?array $result,array $submitted,bool $requestFailed=false): string {
    $command=growthOwnerWorkspaceCommand($route);$context=growthOwnerCampaignContext($request,$result,$submitted);
    $instance=$request['instance']??$route['instance']??null;
    $q=[];
    if ($command==='campaign_operations'&&is_string($request['body']??null)) try {$q=(array)growthOwnerConsoleObject($request['body']);}catch(Throwable){}
    $operation=$q['operation']??$route['subaction']??'list';
    $coordinate=is_string($instance)&&growthOwnerCampaignCanCoordinate($principal,$instance);
    $library=$command==='campaign_operations'&&$operation==='list'&&($request===null||($request['command']??null)===$command);
    $normal=$request===null||($request['command']??null)===$command;
    $heading='<div class="page-heading"><div><h1>Campaigns</h1><p class="muted">Manage Native commercial records and inspect measured results.</p></div>';
    if ($coordinate||($instance===null&&in_array('coordinate',$principal['capabilities']??[],true)))
        $heading.='<a class="button-link" href="'.growthOwnerEscape(growthOwnerHref(['view'=>'campaigns','command'=>'campaign_operations','subaction'=>'prepare']+(is_string($instance)?['instance'=>$instance]:[]))).'">Create draft</a>';
    $heading.='</div>'.growthOwnerWorkspaceTabs($route,'Campaigns',growthOwnerWorkspaces()['campaigns'][2]);
    if ($library) {
        $source=$instance??array_key_first($principal['instances']);
        if (is_string($source)) $heading.='<div class="actions">'.growthOwnerCampaignCall($csrf,$source,['operation'=>'list','mode'=>'trial'],'Trial offers · '.$source).'</div>';
        $html=$heading.'<section class="campaign-panel campaign-library"><h2>Campaign library</h2><p class="muted">Choose a source and record type. Active rules, working drafts and dispatches are separate Native records.</p>'.
            growthOwnerCampaignLibraryFilters($config,$principal,$route,$csrf,$request,$submitted);
        if ($result===null) $html.='<p class="muted">View records to browse the selected source.</p>';
        elseif (isset($result['list'])&&is_string($instance)) $html.=growthOwnerCampaignList($csrf,$instance,$q,(array)$result['list'],$coordinate);
        else $html.=growthOwnerNotice(growthOwnerError($result),true);
        return $html.'</section>'.growthOwnerCampaignAdvanced($config,$principal,$route,$csrf,$request,$result);
    }
    if ($normal&&$command==='campaign_operations'&&($result['ok']??false)&&is_string($instance)) {
        if (isset($result['source_contracts'])&&$operation==='capabilities')
            return $heading.growthOwnerCampaignSourceContracts((array)$result['source_contracts']).
                growthOwnerDetails('Exact capability response',$result);
        if (isset($result['detail']))
            return growthOwnerCampaignBack($csrf,$instance,$context).growthOwnerCampaignDetail($csrf,$instance,$q,(array)$result['detail'],$coordinate,$context).
                growthOwnerCampaignAdvanced($config,$principal,$route,$csrf,$request,$result);
        if (isset($result['draft'])&&$coordinate)
            return growthOwnerCampaignBack($csrf,$instance,$context).growthOwnerPreparedDraft($config,$principal,$csrf,$instance,$result,$context).
                growthOwnerDetails('Response JSON',$result);
        if (isset($result['report']))
            return growthOwnerCampaignBack($csrf,$instance,$context).$heading.
                growthOwnerWorkspaceForm($config,$principal,$route,$csrf,$request,$submitted,true,growthOwnerCampaignReturnFields($context)).
                growthOwnerCampaignReport($csrf,$instance,$q,(array)$result['report'],$context).growthOwnerDetails('Response JSON',$result);
    }
    // Durable operation results and advanced operation shapes retain the
    // existing exact review / recovery path, not an invented campaign state.
    if ($command==='campaign_operations'||!$normal) {
        return ($context!==null?growthOwnerCampaignBack($csrf,is_string($instance)?$instance:null,$context):'').$heading.
            growthOwnerWorkspaceForm($config,$principal,$route,$csrf,$request,$submitted,($result['ok']??false)===true,growthOwnerCampaignReturnFields($context)).
            growthOwnerWorkspaceResult($route,$csrf,$request,$result,$config,$principal);
    }
    $form=growthOwnerWorkspaceForm($config,$principal,$route,$csrf,$request,$submitted,($result['ok']??false)===true);
    if (in_array($command,['commercial_quote','audience_preview'],true)&&is_string($instance))
        $form='<div class="actions">'.growthOwnerCampaignCall($csrf,$instance,['operation'=>'capabilities','source'=>true],'Inspect Native authoring support').'</div>'.$form;
    if ($result===null) return $heading.$form.growthOwnerAppliedQuery($request,growthOwnerCampaignSummaryKeys($command),null,$requestFailed);
    $html=$heading.$form.'<div class="campaign-result">';
    $html.='<p data-report-state class="notice" role="status" hidden>These results belong to the previous request. Edits have not been submitted.</p>';
    if (!($result['ok']??false)) $html.=growthOwnerNotice(isset($result['error'])?growthOwnerError($result):'Some evidence is unavailable.',true);
    $html.='<section class="campaign-panel campaign-result-heading"><h2>'.growthOwnerEscape(growthOwnerWorkspaces()['campaigns'][2][$command]).' evidence</h2>';
    if (is_string($instance)) $html.='<p class="muted">Source: '.growthOwnerEscape($instance).(isset($result['source_cutoff'])?' · Cutoff: '.growthOwnerCampaignTime($result['source_cutoff']):'').'</p>';
    $html.='</section>';
    $html.=growthOwnerAppliedQuery($request,growthOwnerCampaignSummaryKeys($command),$result);
    if ($command==='audience_preview'&&isset($result['scope'])) $html.=growthOwnerCampaignAudience((array)$result['scope']);
    elseif ($command==='commercial_quote'&&isset($result['quote'])) $html.=growthOwnerCampaignQuote($route,$csrf,$request,$result);
    elseif (in_array($command,['measurements','outcomes','campaign_journey','experiment_review'],true)) $html.=growthOwnerCampaignMeasurements($csrf,$command,$result);
    else $html.='<p class="muted">No evidence returned for this request.</p>';
    return $html.growthOwnerSelectionReuse($result,$csrf).growthOwnerDetails('Response JSON',$result).'</div>';
}
