<?php
declare(strict_types=1);

// The workspace is a presentation of the shared registered command contract.
// It does not own authorization, Native predicates, financial logic or effects.
function growthOwnerWorkspaces(): array {
    return [
        'overview'=>['Overview','Workspace health and retained source evidence.',[
            'lifecycle'=>'Business overview','status'=>'Instance status','segments'=>'Audience counts',
            'review_status'=>'Review status','refresh'=>'Refresh snapshots','review'=>'Run review']],
        'customers'=>['Customers','Find and inspect source-scoped customer records.',[
            'customers'=>'Customer explorer','customer'=>'Customer 360']],
        'campaigns'=>['Campaigns','Native campaign, audience, quote and measurement workflows.',[
            'campaign_operations'=>'Campaign library','audience_preview'=>'Audience preview',
            'commercial_quote'=>'Commercial quote','measurements'=>'Measurements','outcomes'=>'Outcomes',
            'campaign_journey'=>'Journey','experiment_review'=>'Experiment review']],
        'analytics'=>['Analytics','Explore actual retained source facts with explicit observation windows.',[
            'analytics'=>'Report builder','intelligence'=>'Customer intelligence','purchased_volume'=>'Purchased allowance',
            'catalogue'=>'Native catalogue']],
        'opportunities'=>['Opportunities','Review advisory signals, planning and economic evidence.',[
            'opportunities'=>'Opportunities','decision_intelligence'=>'Decision intelligence','planning'=>'Planning']],
    ];
}
function growthOwnerWorkspaceCommand(array $route): string {
    $commands=growthOwnerWorkspaces()[$route['view']][2]??[];
    $command=$route['command']??array_key_first($commands);
    if (!isset($commands[$command])||!isset(growthApiCommands()[$command]))
        throw new RuntimeException('unknown_command');
    return $command;
}
function growthOwnerWorkspaceSchema(array $route,string $command): array {
    $descriptor=growthApiCommands()[$command];
    $schema=$descriptor['parameters']['query']['json_schema']??null;
    $method=$descriptor['method'];
    if (isset($descriptor['operations'])) {
        $subaction=$route['subaction']??(isset($descriptor['operations']['list'])?'list':array_key_first($descriptor['operations']));
        if (!isset($descriptor['operations'][$subaction])) throw new RuntimeException('owner_request_schema_unavailable');
        $schema=$descriptor['operations'][$subaction];
        $method=$descriptor['operation_methods'][$subaction]??$method;
        $route['subaction']=$subaction;
    }
    $variants=$schema['oneOf']??null;
    if ($variants!==null) {
        $variant=$route['variant']??'0';
        if (!ctype_digit($variant)||!isset($variants[(int)$variant])) throw new RuntimeException('owner_request_schema_unavailable');
        $schema=$variants[(int)$variant];
    }
    return [$descriptor,$schema,$method,$route,$variants];
}
function growthOwnerWorkspaceRequest(array $route,array $post): array {
    $command=growthOwnerWorkspaceCommand($route);
    if ($route['view']==='campaigns'&&$command==='campaign_operations'&&($route['subaction']??'list')==='list'&&($post['library_filters']??null)==='1')
        return growthOwnerCampaignLibraryRequest($post);
    [$descriptor,$schema,$method]=growthOwnerWorkspaceSchema($route,$command);
    return growthOwnerFormRequest($command,$method,$schema,$post,'ws');
}
function growthOwnerWorkspaceForm(array $config,array $principal,array $route,string $csrf,?array $request,array $submitted,bool $collapsed=false,array $extraFields=[],array $presentation=[]): string {
    $command=growthOwnerWorkspaceCommand($route);
    [$descriptor,$schema,$method,$route,$variants]=growthOwnerWorkspaceSchema($route,$command);
    $route['command']=$command;
    $prepared=false;
    if ($command==='campaign_operations'&&($route['subaction']??null)==='preview') {
        if (is_array($submitted['ws']['draft']??null)&&is_string($submitted['ws']['draft']['_native_base']??null))
            $prepared=true;
        elseif (is_string($request['body']??null)) {
            try {
                $candidate=growthOwnerConsoleObject($request['body']);
                $prepared=($candidate->operation??null)==='preview'&&($candidate->draft??null) instanceof stdClass&&
                    property_exists($candidate->draft,'id')&&property_exists($candidate->draft,'mode')&&property_exists($candidate->draft,'revision');
            } catch (Throwable) { /* Keep the ordinary exact repair form. */ }
        }
    }
    $title=growthOwnerWorkspaces()[$route['view']][2][$command];
    if ($command==='campaign_operations') $title=match($route['subaction']??'') {
        'prepare'=>'Load working definition','detail'=>'Inspect Native record','preview'=>'Prepare reviewed operation',
        'report'=>'Native report',default=>$title
    };
    $html='<details class="workspace-request panel"'.($collapsed?'':' open').'><summary>'.
        '<span>'.growthOwnerEscape($title).'</span><small>'.($collapsed?'Change request':'Configure request').'</small></summary>'.
        '<p class="muted">'.growthOwnerEscape($prepared?'Edit the loaded Native definition and prepare its exact reviewed operation.':$descriptor['description']).'</p>';
    if (isset($descriptor['operations'])&&!$prepared) {
        $html.='<form class="filters" method="get" action="owner.php">'.growthOwnerHidden(array_diff_key($route,array_flip(['subaction','variant']))).
            '<label>Operation'.growthOwnerSelect('subaction',array_keys($descriptor['operations']),$route['subaction']).'</label><button class="secondary">Open form</button></form>';
    }
    if ($variants!==null) {
        $html.='<form class="filters" method="get" action="owner.php">'.growthOwnerHidden(array_diff_key($route,['variant'=>true])).
            '<label>Request type'.growthOwnerVariantSelect($variants,$route['variant']??'0').'</label><button class="secondary">Choose type</button></form>';
    }
    if ($schema!==null&&!growthOwnerFormIsObject($schema)) {
        return $html.'<p>Use the complete advanced contract for this request shape.</p>'.
            growthOwnerLink('Open capability',array_replace($route,['view'=>'catalog'])).'</details>';
    }
    $values=$submitted['ws']??null;
    if (!is_array($values)) {
        $values=[];
        if (($request['command']??null)===$command&&$schema!==null) {
            $raw=$request['body']??$request['params']['query']??null;
            if (is_string($raw)) {
                try {$values=growthOwnerFormValue($schema,json_decode($raw,false,512,JSON_THROW_ON_ERROR));}
                catch (Throwable) {$values=[];}
            }
        } elseif ($command==='customer'&&isset($route['customer_id'])) $values=['customer_id'=>$route['customer_id'],'section'=>growthJson($route['section']??'profile')];
    }
    if (!is_array($values)) {
        $html.='<p class="notice">The exact request cannot be represented by the selected guided shape. Use Advanced request below.</p>';
        $values=[];
    }
    if (!$submitted&&$request===null&&$schema!==null) $values=growthOwnerFormInitialValues($schema)+$values;
    $instance=$submitted['instance']??$request['instance']??$route['instance']??null;
    if (!is_string($instance)) $instance=null;
    $requiresInstance=$descriptor['parameters']['instance']['required']??false;
    $form=growthOwnerPostStart($route,$csrf,'run_workspace');
    $report=$route['view']==='opportunities'||($route['view']==='campaigns'&&$command!=='campaign_operations');
    $html.=($report?str_replace('<form ','<form data-report-form data-pending-form ',$form):$form).growthOwnerHidden($extraFields);
    $displaySchema=$schema;
    $bound=$prepared&&$instance!==null&&isset($principal['instances'][$instance])&&is_array($values['draft']??null);
    if ($bound) {
        $html.='<div class="draft-scope"><div><small>Source instance</small><strong>'.growthOwnerEscape($config['instances'][$instance]['name']??$instance).'</strong></div>'.
            '<div><small>Working operation reference</small><span class="reference">'.growthOwnerEscape($values['operation_id']??'Not supplied').'</span></div></div>'.
            growthOwnerHidden(['instance'=>$instance]);
        $fields=(array)$schema['properties'];
        $trialChoices=array_intersect_key($presentation??[],array_flip(['trial_offers','trial_groups','trial_plans']));
        if ($trialChoices) $values['draft']['_trial_choices']=growthJson((object)$trialChoices);
        if (isset($values['draft']['_native_base'])&&is_string($values['draft']['_native_base'])&&
            (json_decode($values['draft']['_native_base'])->mode??null)==='trial') {
            $fields['action']['enum']=['save','apply'];
            unset($fields['sample']);
        }
        if (isset($presentation['stage_template'])) $values['draft']['_stage_template']=growthJson($presentation['stage_template']);
        if (isset($presentation['stage_observations'])) $values['draft']['_stage_observations']=growthJson($presentation['stage_observations']);
        // The copy fingerprint and key map travel unchanged through the
        // ordinary durable preview form, never a separate execution path.
        if (isset($presentation['copy_source'])) $values['copy_source']=['_exact_json'=>growthJson($presentation['copy_source'])];
        if (isset($values['copy_source']['_exact_json'])) {
            $html.=growthOwnerHidden(['ws[copy_source][_exact_json]'=>$values['copy_source']['_exact_json']]);
            unset($fields['copy_source']);
            $fields['action']['enum']=['save'];
            $values['action']=growthJson('save');
            $html.='<p class="muted">Copy as draft: save this independent definition before a separate activation. Remove unwanted stages here and resolve any missing prerequisites.</p>';
        }

        foreach (['operation','operation_id','saved_key','saved_revision'] as $key) {
            if (is_string($values[$key]??null)) {
                $html.=growthOwnerHidden(['ws['.$key.']'=>$values[$key]]);
                unset($fields[$key]);
            }
        }
        foreach (['saved_key','saved_revision','copy_source'] as $optional)
            if (!isset($values[$optional])) unset($fields[$optional]);
        $displaySchema=$schema;
        $displaySchema['properties']=(object)$fields;
        $displaySchema['required']=array_values(array_intersect($schema['required']??[],array_keys($fields)));
        // Review action follows the actual grouped definition in one form.
        if (isset($fields['action'])) {
            $actionField=$fields['action'];unset($fields['action']);
            $displaySchema['properties']=(object)($fields+['action'=>$actionField]);
        }
    }
    $html.='<div class="field-grid">'.
        (!$bound&&isset($descriptor['parameters']['instance'])?'<label class="field"><span>Instance</span>'.growthOwnerInstanceSelect($config,$principal,$instance??($requiresInstance?array_key_first($principal['instances']):null),!$requiresInstance).'</label>':'');
    foreach (['days','campaign'] as $field) {
        if (!isset($descriptor['parameters'][$field])) continue;
        $parameter=$descriptor['parameters'][$field];
        $html.='<label class="field"><span>'.growthOwnerEscape(growthOwnerLabel($field)).(($parameter['required']??false)?' *':'').'</span><input name="'.$field.'" value="'.
            growthOwnerEscape($submitted[$field]??$request['params'][$field]??'').'"'.(($parameter['required']??false)?' required':'').'>';
        if (isset($parameter['description'])) $html.='<small class="help">'.growthOwnerEscape($parameter['description']).'</small>';
        $html.='</label>';
    }
    $html.='</div>';
    if ($route['view']==='campaigns'&&in_array($command,['outcomes','experiment_review','campaign_journey'],true)) $html.='<p class="help">Observation days are measured from the registered campaign start, not the last N days. An open observation window can return unchanged rates.</p>';
    if ($command==='decision_intelligence'&&$displaySchema!==null) {
        $primary=['customer_id','days','view'];
        $html.=growthOwnerFormSection($displaySchema,$primary,$values).
            '<div class="report-presets" data-report-presets hidden>';
        foreach ([7,30,90] as $days) $html.='<button type="button" class="secondary" data-report-horizon="'.$days.'">'.$days.' days</button>';
        $html.='</div><p class="help">Compare current and equally long previous elapsed windows. Blank days use the API default (90); blank end uses the source cutoff. Current account status is independent of this window.</p>';
        $groups=['Review signals'=>['signals'],'Customer filters'=>['filters'],'Offer assumptions and costs'=>['terms','costs'],
            'Context and campaign evidence'=>['context','campaign'],'Advanced time, ranking and paging'=>['end_exclusive','priority','limit','offset']];
        $covered=$primary;
        foreach ($groups as $label=>$keys) {
            $covered=array_merge($covered,$keys);
            $active=array_intersect_key($values,array_fill_keys($keys,true));
            $html.='<details class="analytics-options"'.(growthOwnerFormHasInput($active)?' open':'').'><summary>'.growthOwnerEscape($label).'</summary>'.
                ($label==='Review signals'?'<p class="help">Retention at risk covers expiring accounts. Overdue and long overdue cover customers without a valid local order. Select any combination to review.</p>':'').
                growthOwnerFormSection($displaySchema,$keys,$values).'</details>';
        }
        $html.=growthOwnerFormSection($displaySchema,array_diff(array_keys((array)$displaySchema['properties']),$covered),$values);
    } elseif ($command==='commercial_quote'&&$displaySchema!==null) {
        $fields=(array)$displaySchema['properties'];
        foreach (['requests'=>'Customer requests','definition'=>'Audience definition','selection'=>'Exact selection handle','request'=>'Quote template','view'=>'Result view','group_by'=>'Distribution dimensions','scenario'=>'Prospective scenario'] as $key=>$label)
            if (isset($fields[$key])) $fields[$key]=['owner_label'=>$label]+$fields[$key];
        $displaySchema['properties']=(object)$fields;
        $primary=['requests','definition','selection','request'];
        $html.='<h3>1. Define the quote</h3>'.growthOwnerFormSection($displaySchema,$primary,$values).
            '<h3>2. Choose the result</h3>'.growthOwnerFormSection($displaySchema,['view'],$values).
            '<details class="analytics-options"'.(growthOwnerFormHasInput($values['group_by']??null)?' open':'').'><summary>Distribution dimensions (for distribution view)</summary>'.
            growthOwnerFormSection($displaySchema,['group_by'],$values).'</details>';
        $groups=['Prospective scenario'=>['scenario'],'Audience and operational preflight'=>['preflight'],
            'Economic assumptions'=>['economics'],'Advanced paging and diagnostics'=>['limit','offset','page_bytes','expected_result_sha256','include_native_files']];
        $covered=[...$primary,'view','group_by'];
        foreach ($groups as $label=>$keys) {
            $available=array_intersect_key($fields,array_fill_keys($keys,true));
            if (!$available) continue;
            $covered=array_merge($covered,$keys);
            $active=array_intersect_key($values,$available);
            $html.='<details class="analytics-options"'.(growthOwnerFormHasInput($active)?' open':'').'><summary>'.growthOwnerEscape($label).'</summary>'.
                growthOwnerFormSection($displaySchema,$keys,$values).'</details>';
        }
        $html.=growthOwnerFormSection($displaySchema,array_diff(array_keys($fields),$covered),$values);
    } elseif ($displaySchema!==null) $html.=growthOwnerFormFields($displaySchema,'ws',$values);
    $read=$method==='GET'||in_array($command,['analytics','commercial_quote','audience_preview'],true);
    if ($command==='campaign_operations') $html.='<p class="muted">'.($bound?'Preview does not apply changes. Open the retained operation to review and execute; load another working definition for a different source or a new intent.':'Read and preview actions use the current Native contract. A mutation preview prepares a durable intent; exact approved execution can commit effects.').'</p>';
    $label=$read?'View results':match($command) {
        'refresh'=>'Refresh snapshots','review'=>'Run review',
        'campaign_operations'=>match($route['subaction']??'') {
            'list'=>'View records','prepare'=>'Load working definition','detail'=>'Inspect record',
            'report'=>'View report','preview'=>'Prepare review',default=>'Submit request'},
        default=>'Submit request'
    };
    $html.=growthOwnerHidden(['form_complete'=>'1']).($report?'<p data-report-change role="status" class="muted" hidden>Settings changed. View results to apply them.</p>':'').'<div class="form-footer"><button>'.growthOwnerEscape($label).'</button>'.($report?'<span data-pending-status role="status" class="muted" hidden>Loading source evidence…</span>':'').'</div></form>';
    $advanced=$request??['command'=>$command,'method'=>$method,'instance'=>$instance,'params'=>[],'body'=>null];
    $html.='<details class="advanced-request"><summary>Advanced request</summary>'.
        '<p class="muted">Use the exact API contract, including JSON for complex or explicit empty/null values. This uses the same Owner session.</p>'.
        growthOwnerConsoleForm($config,$principal,array_replace($route,['view'=>'catalog']),$csrf,$advanced,$schema).'</details></details>';
    return $html;
}
function growthOwnerWorkspaceTabs(array $route,string $title,array $commands): string {
    $command=growthOwnerWorkspaceCommand($route);
    $html='<div class="workspace-tabs" aria-label="'.growthOwnerEscape($title).' tools">';
    foreach ($commands as $key=>$label) {
        if (!isset(growthApiCommands()[$key])) continue;
        $target=['view'=>$route['view'],'command'=>$key];
        if (isset($route['instance'])) $target['instance']=$route['instance'];
        $html.='<a'.($key===$command?' aria-current="page"':'').' href="'.growthOwnerEscape(growthOwnerHref($target)).'">'.growthOwnerEscape($label).'</a>';
    }
    $html.='</div>';
    return $html;
}
function growthOwnerWorkspace(array $config,array $principal,array $route,string $csrf,?array $request,?array $outcome,array $submitted,bool $requestFailed=false): string {
    [$title,$description,$commands]=growthOwnerWorkspaces()[$route['view']];
    $command=growthOwnerWorkspaceCommand($route);
    $route['command']=$command;
    if (is_string($request['instance']??null)&&isset($principal['instances'][$request['instance']])) $route['instance']=$request['instance'];
    if ($route['view']==='overview') return growthOwnerOverview($config,$principal,$route,$csrf,$request,$outcome,$submitted);
    if ($route['view']==='customers') return growthOwnerCustomers($config,$principal,$route,$csrf,$request,$outcome,$submitted);
    if ($route['view']==='campaigns') return growthOwnerCampaignWorkspace($config,$principal,$route,$csrf,$request,$outcome,$submitted,$requestFailed);
    if ($route['view']==='analytics') return growthOwnerAnalyticsWorkspace($config,$principal,$route,$csrf,$request,$outcome,$submitted,$requestFailed);
    $html='<div class="page-heading"><div><h1>'.growthOwnerEscape($title).'</h1><p class="muted">'.growthOwnerEscape($description).'</p></div></div>'.
        growthOwnerWorkspaceTabs($route,$title,$commands);
    $success=($outcome['ok']??false)===true;
    return $html.growthOwnerWorkspaceForm($config,$principal,$route,$csrf,$request,$submitted,$success).
        ($outcome===null&&$command==='decision_intelligence'?growthOwnerAppliedQuery($request,growthOwnerDecisionSummaryKeys(),null,$requestFailed):'').
        growthOwnerWorkspaceResult($route,$csrf,$request,$outcome,$config,$principal);
}
function growthOwnerDecisionSummaryKeys(): array {
    return ['customer_id','days','view','signals','filters','context','campaign','end_exclusive','priority','limit','offset','terms','costs'];
}
// Render a compact, lossless summary of selected query inputs. Keep the
// original request available in the existing editable/advanced forms.
function growthOwnerAppliedQuery(?array $request,array $keys,?array $result,bool $requestFailed=false): string {
    if ($request===null) return '';
    // Imported configuration is not an observation. A failed or partial
    // response identifies the attempted scope, never successful evidence.
    $label=$result===null?($requestFailed?'Request not completed · no result':'Configured request · not run'):
        (!(($result['ok']??false)===true)?'Requested scope · incomplete or failed result':
            (($result['complete']??true)===false?'Applied request · incomplete evidence':'Applied request'));
    $q=growthOwnerAnalyticsQuery($request);
    // Observation reports may combine registered transport parameters
    // with a typed JSON query (e.g. experiment_review learning view).
    // Only include transport fields registered for this command.
    $descriptor=growthApiCommands()[$request['command']??'']??[];
    $values=$q===null?[]:get_object_vars($q);
    foreach (['days','campaign'] as $field)
        if (isset($descriptor['parameters'][$field])&&array_key_exists($field,$request['params']??[]))
            $values[$field]=$request['params'][$field];
    $q=(object)$values;
    $parts=[];
    if (isset($descriptor['parameters']['instance'])&&array_key_exists('instance',$request))
        $parts[]='Source instance: '.($request['instance']??'All authorized instances');
    foreach ($keys as $key) {
        if (!is_object($q)||!property_exists($q,$key)) continue;
        $value=$q->$key;
        if ($key==='filters'&&is_object($value)) {
            if (!get_object_vars($value)) $parts[]='Filters: explicit empty object';
            foreach (get_object_vars($value) as $field=>$v)
                $parts[]=growthOwnerDataLabel($field).': '.growthOwnerQueryValue($v,$field,true);
        } else $parts[]=growthOwnerDataLabel($key).': '.growthOwnerQueryValue($value,$key);
    }
    return $parts?'<div class="applied-query"><span class="muted">'.growthOwnerEscape($label).' · edit request for exact inputs</span><ul>'.
        implode('',array_map(static fn($part)=>'<li>'.growthOwnerEscape($part).'</li>',$parts)).'</ul></div>':'';
}
function growthOwnerQueryValue(mixed $value,string $key='',bool $filter=false): string {
    if ($value===null) return 'Explicit null';
    if (is_bool($value)) return $value?'Yes':'No';
    if (is_int($value)&&$value>0&&in_array($key,['start','end_exclusive'],true)) return gmdate('Y-m-d H:i:s',$value).' UTC';
    if ($key==='compare_to'&&is_object($value)&&isset($value->start,$value->end_exclusive))
        return growthOwnerQueryValue($value->start,'start').' to '.growthOwnerQueryValue($value->end_exclusive,'end_exclusive').' (exclusive)';
    if ($key==='scenario'&&is_object($value)&&is_string($value->mode??null)) return growthOwnerLabel($value->mode);
    if (is_array($value)&&array_is_list($value)) {
        if (!$value) return 'Empty list';
        // Enumerated report dimensions and selected signals remain readable.
        // Arbitrary input populations use their exact count; the existing
        // editor/advanced JSON retains all entries without a usage limit.
        if ($key==='requests'||($filter&&count($value)>1)||array_filter($value,static fn($v)=>is_array($v)||is_object($v)))
            return count($value).(count($value)===1?' entry':' entries');
        $labels=in_array($key,['group_by','metrics','fields','signals','priority','context'],true);
        return implode(', ',array_map(static fn($v)=>$labels&&is_string($v)?growthOwnerDataLabel($v):growthOwnerQueryValue($v),$value));
    }
    if (is_object($value)) return get_object_vars($value)?'Specified':'Explicit empty object';
    if ($value==='') return 'Explicit empty string';
    return is_scalar($value)?(string)$value:growthJson($value);
}
// Preserve canonical integers. Decimal estimates and ratios are rounded only here.
function growthOwnerDecisionNumber(mixed $value,bool $signed=false,bool $ratio=false): string {
    if (!is_numeric($value)||!is_finite((float)$value)) return growthOwnerFormatNumber(null);
    $sign=$signed&&$value>0?'+':'';
    if (!$ratio&&!is_float($value)) return $sign.growthOwnerFormatNumber($value);
    $n=(float)$value*($ratio?100:1);
    if ($n!=0&&abs($n)<0.005) $text=sprintf('%.3g',$n);
    else $text=rtrim(rtrim(number_format($n,2,'.',','),'0'),'.');
    return $sign.growthOwnerEscape($text).($ratio?'%':'');
}
function growthOwnerDisplayValue(mixed $value,string $key=''): string {
    if ($value===null) return '<span class="unknown">Unknown / not available</span>';
    if (is_bool($value)) return $value?'Yes':'No';
    if (is_scalar($value)) {
        $text=(string)$value;
        // Source-defined timestamp fields are shown with their exact epoch in a
        // tooltip; non-time numeric identities and quantities remain unmodified.
        if (is_int($value)&&$value>0&&in_array($key,['source_cutoff','last_success_at','registered_at','last_paid_at','request_at','created_at','updated_at','completed_at','occurred_at'],true))
            return '<time title="'.growthOwnerEscape($text).'">'.growthOwnerEscape(gmdate('Y-m-d H:i:s',$value).' UTC').'</time>';
        if ($key==='observed_difference_pp'&&(is_int($value)||is_float($value))&&is_finite((float)$value))
            return '<span class="value" title="'.growthOwnerEscape(growthJson($value)).'">'.growthOwnerEscape(sprintf('%+.2f',(float)$value)).' pp</span>';
        if (in_array($value,['WINDOW_ELAPSED_CURRENT_STATE','WINDOW_OPEN','NOT_STARTED'],true))
            return '<span class="value" title="'.growthOwnerEscape($text).'">'.growthOwnerEscape(growthOwnerLabel($text)).'</span>';
        return '<span class="value">'.growthOwnerEscape($text).'</span>';
    }
    return growthOwnerReadable($value);
}
function growthOwnerReadable(mixed $value): string {
    if ($value===null||is_scalar($value)) return growthOwnerDisplayValue($value);
    $list=is_array($value)&&array_is_list($value);
    $items=(array)$value;
    if (!$items) return '<span class="muted">None</span>';
    if ($list) {
        if (is_array($items[0])||is_object($items[0])) {
            $keys=[];
            foreach ($items as $row) {
                if (!is_array($row)&&!is_object($row)) continue;
                foreach ((array)$row as $key=>$entry)
                    if (is_scalar($entry)||$entry===null) $keys[(string)$key]=true;
            }
            $columns=array_slice(array_keys($keys),0,6);
            if ($columns) {
                $html='<div class="table-wrap"><table><thead><tr>';
                foreach ($columns as $column) $html.='<th scope="col">'.growthOwnerEscape(growthOwnerLabel($column)).'</th>';
                $html.='<th scope="col">Details</th></tr></thead><tbody>';
                foreach ($items as $row) {
                    $html.='<tr>';
                    foreach ($columns as $column) $html.='<td>'.growthOwnerDisplayValue(((array)$row)[$column]??null,$column).'</td>';
                    $html.='<td><details><summary>View record</summary>'.growthOwnerFacts($row).'</details></td></tr>';
                }
                return $html.'</tbody></table></div>';
            }
        }
        $html='<ul class="value-list">';
        foreach ($items as $item) $html.='<li>'.growthOwnerDisplayValue($item).'</li>';
        return $html.'</ul>';
    }
    $html='<dl class="facts readable-facts">';
    foreach ($items as $key=>$item) {
        $html.='<dt>'.growthOwnerEscape(growthOwnerLabel((string)$key)).'</dt><dd>';
        if (is_array($item)||is_object($item)) {
            $html.='<details><summary>'.(count((array)$item)?count((array)$item).' fields / items':'None').'</summary>'.growthOwnerReadable($item).'</details>';
        } else $html.=growthOwnerDisplayValue($item,(string)$key);
        $html.='</dd>';
    }
    return $html.'</dl>';
}
function growthOwnerWorkspacePage(array $route,string $csrf,?array $request,mixed $page,?string $instance,?string $digest=null): string {
    $page=(array)$page;
    if (!is_array($page['rows']??null)) return '';
    $html='<p class="muted">Returned '.growthOwnerEscape($page['returned']??count($page['rows'])).
        (isset($page['total'])?' of '.growthOwnerEscape($page['total']):'').'</p>';
    if (!$page['rows']) $html.='<p class="muted">No records returned in this scope.</p>';
    else $html.=(($request['command']??null)==='analytics'?growthOwnerAnalyticsTable($page['rows']):null)??growthOwnerReadable($page['rows']);
    return $html.growthOwnerWorkspacePagination($route,$csrf,$request,$page,$instance,$digest);
}
function growthOwnerWorkspacePagination(array $route,string $csrf,?array $request,array $page,?string $instance,?string $digest=null): string {
    $html='';
    $next=$page['next_offset']??null;$offset=$page['offset']??null;
    if ($request!==null&&(is_int($next)&&$next>=0||is_int($offset)&&$offset>0)) {
        $method=$request['method'];
        $raw=$method==='GET'?($request['params']['query']??'{}'):($request['body']??'{}');
        try {
            $q=growthOwnerConsoleObject($raw);
            if ($digest!==null&&in_array($request['command'],['analytics','commercial_quote'],true)) $q->expected_result_sha256=$digest;
            $fields=['command'=>$request['command'],'method'=>$method,'instance'=>$instance??$request['instance']];
            foreach (['days','campaign'] as $key) if (isset($request['params'][$key])) $fields[$key]=$request['params'][$key];
            $targets=[];
            if (is_int($offset)&&$offset>0) {
                $limit=$page['limit']??null;
                if (in_array($request['command'],['customers','customer','catalogue','purchased_volume','decision_intelligence'],true)&&is_int($limit)&&$limit>0)
                    $targets[]=['Previous page',max(0,$offset-$limit)];
                else $targets[]=['First page',0];
            }
            if (is_int($next)&&$next>=0) $targets[]=['Next page',$next];
            $html.='<div class="form-footer">';
            foreach ($targets as [$label,$position]) {
                $q->offset=$position;
                $fields[$method==='GET'?'query':'body']=growthJson($q);
                $html.=growthOwnerPostStart($route,$csrf,'run_request').growthOwnerHidden($fields).
                    '<button class="secondary">'.growthOwnerEscape($label).($instance===null?'':' &middot; '.growthOwnerEscape($instance)).'</button></form>';
            }
            $html.='</div>';
        } catch (Throwable) {
            // The exact raw response and manual offset remain available.
        }
    }
    return $html;
}
/** Presentation of the existing planning signal vocabulary. These counts
 * overlap; a signal never constitutes a recommendation or authorization. */
function growthOwnerOpportunitySignals(string $instance,array $signals,string $csrf=''): string {
    $labels=[
        'A1_repeat_lapsed_38_91'=>'Repeat subscribers lapsed 38–91 days',
        'B2_abandoned_first_buy30'=>'Abandoned first purchase · 30 days',
        'C1_current_expiring7_no_auto'=>'Expiring in 7 days · without auto-renew',
        'C1_current_expiring7_auto'=>'Expiring in 7 days · with auto-renew',
        'review_payment_or_service'=>'Payment or service needs review',
        'review_unknown_native_sale'=>'Uncertain Native sale evidence',
        'review_unknown_duration'=>'Uncertain subscription duration'
    ];
    $html='<div class="overview-kpis campaign-kpis">';
    foreach (['A1_repeat_lapsed_38_91','C1_current_expiring7_no_auto','B2_abandoned_first_buy30','review_payment_or_service'] as $key)
        $html.=growthOwnerCampaignNumber($labels[$key],((array)($signals[$key]??[]))['accounts']??null,'Observed signal accounts; overlaps possible');
    $html.='</div><section class="campaign-panel"><h2>Opportunity signals</h2><p class="muted">Discovery counts, not selected audiences. Reservations and test accounts are known overlaps, not exclusions. No combined unique total or projected value is inferred.</p>'.
        '<div class="table-wrap" role="region" aria-label="Source-scoped opportunity signals" tabindex="0"><table><thead><tr><th scope="col">Signal</th><th scope="col">Accounts</th><th scope="col">Known reserved</th><th scope="col">Known test</th><th scope="col">Next step</th></tr></thead><tbody>';
    $route=['view'=>'opportunities','command'=>'decision_intelligence','instance'=>$instance];
    foreach ($signals as $key=>$entry) {
        $r=(array)$entry;
        $label=$labels[$key]??growthOwnerLabel(preg_replace('/^[A-E][0-9]?_/','',(string)$key));
        $html.='<tr><th scope="row">'.growthOwnerEscape($label).'</th>';
        foreach (['accounts','known_reserved','known_test'] as $field)
            $html.='<td>'.growthOwnerFormatNumber($r[$field]??null).'</td>';
        $related=match($key) {
            'A1_repeat_lapsed_38_91','A2_long_loyal_92_180','A2_long_loyal_181_365','A2_other_repeat_92_180','A2_other_repeat_181_365',
            'A3_clustered_repeat_92_365','A3_single_181_365','A3_prior_subscription_over_365','A4_recent_no_valid'=>'winback_review',
            'B2_abandoned_first_buy30','B2_legacy_failed_buy30'=>'abandoned_first_buy_review',
            'C1_current_expiring7_no_auto','C1_current_expiring7_auto'=>'renewal_review',
            'C2_current_repeat_subscription'=>'loyalty_review','D1_current_paid_volume90'=>'volume_addon_review',
            'D1_current_paid_time90'=>'time_addon_review','review_payment_or_service'=>'payment_service_review',
            'A4_paid_unknown_recency','review_unknown_native_sale','review_unknown_duration'=>'evidence_review',
            default=>null
        };
        $html.='<td>';
        if ($related!==null&&$csrf!=='') {
            $html.=str_replace('<form ','<form data-pending-form ',growthOwnerPostStart($route,$csrf,'run_request')).
                growthOwnerHidden(['command'=>'decision_intelligence','method'=>'GET','instance'=>$instance,'query'=>growthJson(['signals'=>[$related]])]).
                '<button class="secondary">'.growthOwnerEscape(growthOwnerLabel($related)).'</button>'.
                '<small class="muted" data-pending-status role="status" hidden>Loading review evidence…</small></form>';
        } else $html.=growthOwnerEscape($related===null?'General evidence review':growthOwnerLabel($related));
        $html.='</td></tr>';
    }
    $html.='</tbody></table></div><p class="muted">Review by task: each action uses its own verified decision predicate, not the exact membership of the discovery count.</p>'.
        '<p>'.growthOwnerLink('Explore decision evidence',$route).
        ' · '.growthOwnerLink('Inspect customers',['view'=>'customers','instance'=>$instance]).
        ' · '.growthOwnerLink('Evaluate a commercial quote',['view'=>'campaigns','command'=>'commercial_quote','instance'=>$instance]).
        ' · '.growthOwnerLink('Preview an explicit audience',['view'=>'campaigns','command'=>'audience_preview','instance'=>$instance]).'</p></section>';
    return $html;
}
function growthOwnerRetention(array $r): string {
    if (!$r) return '';
    $label=static fn(string $key)=>growthOwnerEscape(growthOwnerLabel((string)($r[$key]??'unknown')));
    $days=static fn($seconds)=>$seconds===null?'Unknown':growthOwnerEscape(round($seconds/86400,1)).' days';
    return '<details><summary>Retention · '.$label('risk').'</summary>'.
        '<p>Reasons: '.growthOwnerEscape(implode(' · ',array_map('growthOwnerLabel',$r['reasons']))).'</p>'.
        '<p>Estimated next purchase: '.growthOwnerCampaignTime($r['expected_purchase_at']).
        '<br>Typical interval: '.$days($r['median_gap_seconds']).' · Tolerance: '.$days($r['tolerance_seconds']).
        '<br>Days past estimate: '.growthOwnerDisplayValue($r['delay_days']).
        '<br>Purchase dates sampled: '.growthOwnerDisplayValue($r['sample_occasions']).
        ($r['legacy_proxy']?'<br>Subscription history includes legacy UID evidence':'').
        '<br>Loyalty: '.$label('loyalty').'<br>Net change (Toman): '.growthOwnerDisplayValue($r['net_change_toman']).
        '<br>Suggested review: '.$label('action').($r['plan_review']?'<br>Plan: '.$label('plan_review'):'').
        '</p><small class="muted">Based on purchases and local orders. No contact clearance.</small></details>';
}

/** Use the existing ranked decision response; never score or select a
 * population in the presentation layer. */
function growthOwnerDecisionPage(array $page,string $instance): string {
    $html='<p class="muted">Returned '.growthOwnerEscape($page['returned']??count($page['rows'])).' accounts. Advisory priority, not a probability or clearance.</p>'.
        '<div class="table-wrap" tabindex="0" role="region" aria-label="Ranked decision evidence"><table><thead><tr><th scope="col">Customer</th><th scope="col">Primary review</th><th scope="col">Related evidence</th><th scope="col">Current / previous net (Toman)</th><th scope="col">Protection / test</th><th scope="col">Record</th></tr></thead><tbody>';
    foreach ($page['rows'] as $entry) {
        $r=(array)$entry;$id=$r['customer_id']??null;$contact=(array)($r['contact_context']??[]);
        $current=(array)($r['periods']['current']??[]);$previous=(array)($r['periods']['previous']??[]);
        $html.='<tr><th scope="row">'.(is_int($id)&&$id>0?growthOwnerLink('#'.$id,growthOwnerCustomerTarget($instance,$id,'profile',[])):growthOwnerDisplayValue($id)).'</th>'.
            '<td>'.growthOwnerEscape(growthOwnerLabel((string)($r['primary_signal']??'unknown'))).growthOwnerRetention((array)($r['retention']??[])).'</td>'.
            '<td>'.growthOwnerEscape(implode(' · ',array_map('growthOwnerLabel',$r['signals']??[]))).'</td>'.
            '<td>Current: '.growthOwnerAnalyticsExact($current['retained_positive_service_net_toman']??null).'<br>Previous: '.growthOwnerAnalyticsExact($previous['retained_positive_service_net_toman']??null).'<br><small class="muted">'.(($current['financial_coverage_complete']??null)===true&&($previous['financial_coverage_complete']??null)===true?'Financial coverage complete':'Coverage incomplete or unknown').'</small></td>'.
            '<td>Protected: '.growthOwnerDisplayValue($contact['known_protected_experiment']??null).'<br>Test: '.growthOwnerDisplayValue($contact['known_test_account']??null).'</td>'.
            '<td>'.growthOwnerDetails('Exact evidence',$r).'</td></tr>';
    }
    return $html.'</tbody></table></div>';
}
function growthOwnerDecisionSummary(array $source,array $data): string {
    $population=(array)($data['population']??[]);
    $period=(array)($source['periods'][0]??[]);
    $html='<section class="campaign-panel"><h3>Applied observation scope</h3><p class="muted">Source cutoff: '.growthOwnerCampaignTime($source['source_cutoff']??null).'</p>';
    if ($period) $html.='<p>Current: '.growthOwnerEscape(growthOwnerAnalyticsWindow((array)($period['current']??[]))).
        '<br>Previous: '.growthOwnerEscape(growthOwnerAnalyticsWindow((array)($period['previous']??[]))).'</p>';
    $html.='<p class="muted">Population and signal counts describe the inspected source/customer scope before selected ranking filters; matched accounts are after those filters. No score implies contact clearance or confirmed churn.</p><div class="overview-kpis campaign-kpis">';
    foreach (['current_accounts'=>'Current accounts','matched'=>'Matched accounts','history_review_accounts'=>'History needs review','current_observed_net_toman'=>'Current observed net (Toman)'] as $key=>$label)
        $html.=growthOwnerCampaignNumber($label,$key==='matched'?($data['matched']??null):($population[$key]??null),$key==='current_observed_net_toman'?'Retained observations, not a complete lifetime total':'Accounts');
    $html.='</div><p class="muted">Current-window accounts requiring financial evidence review: '.growthOwnerAnalyticsExact($population['current_financial_review_accounts']??null).'.</p>';
    $points=[];foreach ((array)($data['signal_counts']??[]) as $label=>$value) $points[]=[growthOwnerLabel($label),$value];
    $html.=growthOwnerAnalyticsBars('Observed review signals',$points,'Counts can overlap; do not sum them as unique accounts.');
    if (($data['matched']??null)===0) $html.='<p class="notice">No accounts match this review request.</p>';
    if (array_key_exists('page',$data)&&$data['page']===null) $html.='<p class="muted">Summary view: ranked account rows were not requested.</p>';
    return $html.'</section>';
}
function growthOwnerPlanningSummary(array $source,string $instance): string {
    $html='<section class="campaign-panel"><h3>Source inventory and profiles</h3><p class="muted">Source cutoff: '.growthOwnerCampaignTime($source['source_cutoff']??null).' · Independent source snapshots, not a combined identity count.</p>';
    $inventory=(array)($source['inventory']??[]);
    $html.='<div class="overview-kpis campaign-kpis">'.growthOwnerCampaignNumber('Accounts',$inventory['users']??null,'Current source inventory').
        growthOwnerCampaignNumber('Distinct source user IDs',$inventory['distinct_users']??null,'Within this source only').'</div>';
    $html.=growthOwnerAnalyticsRecordTable((array)($source['profiles']??[]),[
        'cohort'=>'Cohort','paid_recency'=>'Paid recency','subscription_behavior'=>'Behavior','users'=>'Accounts',
        'spend90_toman'=>'Observed 90-day spend (Toman)','median_last_subscription_toman'=>'Median last subscription (Toman)'],'No profiles returned.');
    $html.='</section><section class="campaign-panel"><h3>Registered proposals and conflicts</h3><p class="muted">Advisory review only. Peer checks and conflict coverage do not authorize contact, provider eligibility or execution.</p>';
    $proposals=[];
    foreach ((array)($source['proposals']??[]) as $entry) {
        $r=(array)$entry;$r['proposal_id']=$r['proposal']['id']??null;$proposals[]=$r;
    }
    $html.=growthOwnerAnalyticsRecordTable($proposals,['proposal_id'=>'Proposal','matched_profile'=>'Matched profile','screened_base'=>'Screened base',
        'local_core'=>'Local core','other_instance_review'=>'Peer review','other_instance_unknown'=>'Peer unknown',
        'prospective_overlap'=>'Overlap','conflict_coverage_complete'=>'Complete conflict checks',
        'core_with_complete_configured_checks'=>'Core with complete checks'],'No registered proposals in this source.');
    return $html.'<p>'.growthOwnerLink('Review accounts',['view'=>'opportunities','command'=>'decision_intelligence','instance'=>$instance]).' · '.
        growthOwnerLink('Preview an explicit audience',['view'=>'campaigns','command'=>'audience_preview','instance'=>$instance]).'</p></section>';
}
function growthOwnerEconomicScenarios(array $models): string {
    $html='<section class="campaign-panel"><h2>Registered economic alternatives</h2><p class="muted">Explicit assumptions; not profit, verified eligibility or authorization. If no separate reward cost is stated, contributions reflect only declared costs.</p>';
    if (!$models) return $html.'<p>No registered scenarios in this source.</p></section>';
    $html.='<div class="table-wrap" tabindex="0" role="region" aria-label="Registered economic alternatives"><table><thead><tr><th scope="col">Scenario</th><th scope="col">Population basis</th><th scope="col">Expected ordinary contribution (Toman)</th><th scope="col">Expected offer contribution (Toman)</th><th scope="col">Incremental contribution (Toman)</th><th scope="col">Expected treatment reward (Toman)</th><th scope="col">Assumptions</th></tr></thead><tbody>';
    foreach ($models as $entry) {
        $r=(array)$entry;
        $html.='<tr><th scope="row">'.growthOwnerDisplayValue($r['id']??null).'</th>';
        foreach (['population_basis','expected_ordinary_contribution_on_same_treatment_population_toman','expected_offer_contribution_toman','expected_incremental_contribution_toman'] as $key)
            $html.='<td>'.growthOwnerDisplayValue($r[$key]??null).'</td>';
        $funding=(array)($r['funding_estimates']??[]);
        $html.='<td>'.growthOwnerDisplayValue($funding['treatment_service_reward_credit_toman']??null).'</td><td>'.growthOwnerDetails('Exact scenario',$r).'</td></tr>';
    }
    return $html.'</tbody></table></div></section>';
}
function growthOwnerWorkspaceResult(array $route,string $csrf,?array $request,?array $result,array $config=[],array $principal=[]): string {
    if ($result===null) return '';
    $html='<section class="result-panel"><div class="panel-heading"><h2>Results</h2></div>'.
        growthOwnerNotice(($result['ok']??false)?'Request processed. Inspect the returned evidence and state.':growthOwnerError($result),!($result['ok']??false));
    $command=$request['command']??$result['command']??null;
    if ($route['view']==='opportunities') {
        $html.='<p data-report-state class="notice" role="status" hidden>These results belong to the previous request. Edits have not been submitted.</p>';
        if ($command==='decision_intelligence')
            $html.=growthOwnerAppliedQuery($request,growthOwnerDecisionSummaryKeys(),$result);
    }
    $rest=$result;
    $instance=$result['instance']??null;
    if (isset($result['instances'])) {
        foreach ((array)$result['instances'] as $instance=>$record) {
            $row=(array)$record;
            $html.='<div class="result-instance"><h3>'.growthOwnerEscape($row['name']??$instance).' <small class="muted">'.growthOwnerEscape($instance).'</small></h3>';
            if (isset($row['error'])&&$row['error']!==null) $html.=growthOwnerNotice(growthOwnerError($row),true);
            if ($command==='planning'&&isset($row['profiles'])) {
                $html.=growthOwnerPlanningSummary($row,(string)$instance).growthOwnerCampaignExtra('Exact planning and coverage evidence',$row).'</div>';
                continue;
            }
            if ($command==='opportunities'&&isset($row['opportunity_signals'])) {
                $html.='<p class="muted">Source cutoff: '.growthOwnerCampaignTime($row['source_cutoff']??null).'</p>'.growthOwnerOpportunitySignals((string)$instance,(array)$row['opportunity_signals'],$csrf);
                $html.=growthOwnerEconomicScenarios((array)($row['economic_scenarios']??[]));
                unset($row['economic_scenarios']);
                unset($row['opportunity_signals']);
                $html.=growthOwnerCampaignExtra('Planning, economics and coverage evidence',$row).'</div>';
                continue;
            }
            $pageOwner=match($command) {'analytics'=>'analytics','decision_intelligence'=>'decision',default=>null};
            if ($pageOwner!==null&&isset($row[$pageOwner])) {
                $data=(array)$row[$pageOwner];
                if ($command==='decision_intelligence') $html.=growthOwnerDecisionSummary($row,$data);
                if (isset($data['page'])) {
                    $html.=$command==='decision_intelligence'&&is_array($data['page']['rows']??null)?
                        growthOwnerDecisionPage($data['page'],(string)$instance).growthOwnerWorkspacePagination($route,$csrf,$request,$data['page'],(string)$instance):
                        growthOwnerWorkspacePage($route,$csrf,$request,$data['page'],(string)$instance,$data['result_sha256']??null);
                    unset($data['page']);
                }
                $html.=$command==='decision_intelligence'?growthOwnerCampaignExtra('Decision evidence and assumptions',$data):growthOwnerReadable($data);
                unset($row[$pageOwner]);
            } elseif (isset($row['page'])) {
                $html.=growthOwnerWorkspacePage($route,$csrf,$request,$row['page'],(string)$instance);
                unset($row['page']);
            }
            $html.=($command==='decision_intelligence'?growthOwnerCampaignExtra('Source evidence',$row):growthOwnerReadable($row)).'</div>';
        }
        unset($rest['instances']);
    }
    if (isset($result['quote'])) {
        $quote=(array)$result['quote'];
        if (isset($quote['page'])) {
            $html.=growthOwnerWorkspacePage($route,$csrf,$request,$quote['page'],$result['instance']??null,$quote['result_sha256']??null);
            unset($quote['page']);
        }
        $html.='<h3>Quote evidence</h3>'.growthOwnerReadable($quote);
        unset($rest['quote']);
    }
    $instance=$result['instance']??null;
    if (is_string($instance)) {
        $intent=(array)($result['intent']??[]);
        $plan=(array)($result['plan']??[]);
        $id=$intent['operation_id']??$result['operation_id']??null;
        if (is_string($id)) $html.='<p>'.growthOwnerLink('Open operation',growthOwnerRef($instance,$id)).'</p>';
        if ($intent&&($summary=growthOwnerCampaignIntentReview($intent))!==null) {
            $html.=$summary;
            unset($rest['intent']);
            $html.=growthOwnerDetails('Retained operation evidence',$intent);
        }
        if (isset($plan['plan_id'])) $html.='<p>'.growthOwnerLink('Open plan',growthOwnerRef($instance,$plan['plan_id'],true)).'</p>';
    }
    $html.=$route['view']==='opportunities'?growthOwnerCampaignExtra('Request, policy and limitations',$rest):growthOwnerReadable($rest);
    return $html.growthOwnerSelectionReuse($result,$csrf).growthOwnerDetails('Response JSON',$result).'</section>';
}
