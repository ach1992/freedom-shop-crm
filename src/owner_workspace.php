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
    [$descriptor,$schema,$method]=growthOwnerWorkspaceSchema($route,$command);
    return growthOwnerFormRequest($command,$method,$schema,$post,'ws');
}
function growthOwnerWorkspaceForm(array $config,array $principal,array $route,string $csrf,?array $request,array $submitted,bool $collapsed=false): string {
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
    $html.=growthOwnerPostStart($route,$csrf,'run_workspace');
    $displaySchema=$schema;
    $bound=$prepared&&$instance!==null&&isset($principal['instances'][$instance])&&is_array($values['draft']??null);
    if ($bound) {
        $html.='<div class="draft-scope"><div><small>Source instance</small><strong>'.growthOwnerEscape($config['instances'][$instance]['name']??$instance).'</strong></div>'.
            '<div><small>Working operation reference</small><span class="reference">'.growthOwnerEscape($values['operation_id']??'Not supplied').'</span></div></div>'.
            growthOwnerHidden(['instance'=>$instance]);
        $fields=(array)$schema['properties'];
        foreach (['operation','operation_id','saved_key','saved_revision'] as $key) {
            if (is_string($values[$key]??null)) {
                $html.=growthOwnerHidden(['ws['.$key.']'=>$values[$key]]);
                unset($fields[$key]);
            }
        }
        $displaySchema=$schema;
        $displaySchema['properties']=(object)$fields;
        $displaySchema['required']=array_values(array_intersect($schema['required']??[],array_keys($fields)));
        // Present the intended action before the working definition.
        if (isset($fields['action'])) $displaySchema['properties']=(object)(['action'=>$fields['action']]+$fields);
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
    if ($displaySchema!==null) $html.=growthOwnerFormFields($displaySchema,'ws',$values);
    $read=$method==='GET'||in_array($command,['analytics','commercial_quote','audience_preview'],true);
    if ($command==='campaign_operations') $html.='<p class="muted">'.($bound?'Preview does not apply changes. Open the retained operation to review and execute; load another working definition for a different source or a new intent.':'Read and preview actions use the current Native contract. A mutation preview prepares a durable intent; exact approved execution can commit effects.').'</p>';
    $label=$read?'View results':match($command) {
        'refresh'=>'Refresh snapshots','review'=>'Run review',
        'campaign_operations'=>match($route['subaction']??'') {
            'list'=>'View records','prepare'=>'Load working definition','detail'=>'Inspect record',
            'report'=>'View report','preview'=>'Prepare review',default=>'Submit request'},
        default=>'Submit request'
    };
    $html.=growthOwnerHidden(['form_complete'=>'1']).'<div class="form-footer"><button>'.growthOwnerEscape($label).'</button></div></form>';
    $advanced=$request??['command'=>$command,'method'=>$method,'instance'=>$instance,'params'=>[],'body'=>null];
    $html.='<details class="advanced-request"><summary>Advanced request</summary>'.
        '<p class="muted">Use the exact API contract, including JSON for complex or explicit empty/null values. This uses the same Owner session.</p>'.
        growthOwnerConsoleForm($config,$principal,array_replace($route,['view'=>'catalog']),$csrf,$advanced,$schema).'</details></details>';
    return $html;
}
function growthOwnerWorkspace(array $config,array $principal,array $route,string $csrf,?array $request,?array $outcome,array $submitted): string {
    [$title,$description,$commands]=growthOwnerWorkspaces()[$route['view']];
    $command=growthOwnerWorkspaceCommand($route);
    $route['command']=$command;
    if (is_string($request['instance']??null)&&isset($principal['instances'][$request['instance']])) $route['instance']=$request['instance'];
    $html='<div class="page-heading"><div><h1>'.growthOwnerEscape($title).'</h1><p class="muted">'.growthOwnerEscape($description).'</p></div></div><div class="workspace-tabs" aria-label="'.growthOwnerEscape($title).' tools">';
    foreach ($commands as $key=>$label) {
        if (!isset(growthApiCommands()[$key])) continue;
        $target=['view'=>$route['view'],'command'=>$key];
        if (isset($route['instance'])) $target['instance']=$route['instance'];
        $html.='<a'.($key===$command?' aria-current="page"':'').' href="'.growthOwnerEscape(growthOwnerHref($target)).'">'.growthOwnerEscape($label).'</a>';
    }
    $html.='</div>';
    if ($route['view']==='overview'&&in_array($command,['status','lifecycle'],true)&&$outcome===null&&$request===null&&!$submitted) {
        try {
            $r=growthOwnerConsoleRequest(['command'=>$command,'instance'=>$route['instance']??null]);
            $outcome=growthOwnerConsoleRun($config,$principal,$r)['body'];
            $request=$r;
        } catch (Throwable $e) {
            $html.=growthOwnerNotice(growthError($e,'owner_overview')['code'],true);
        }
    }
    if ($command==='customer'&&isset($route['customer_id'],$route['instance'])&&$outcome===null&&$request===null&&!$submitted) {
        try {
            $id=growthUInt($route['customer_id']);
            $section=$route['section']??'profile';
            $r=growthOwnerConsoleRequest(['command'=>'customer','instance'=>$route['instance'],
                'query'=>(object)['customer_id'=>$id,'section'=>$section]]);
            $outcome=growthOwnerConsoleRun($config,$principal,$r)['body'];$request=$r;
        } catch (Throwable $e) {$html.=growthOwnerNotice(growthError($e,'owner_customer')['code'],true);}
    }
    if ($route['view']==='overview'&&in_array($command,['status','lifecycle'],true)) {
        if (isset($outcome['instances'])) {
            $html.='<div class="quick-grid instance-grid">';
            foreach ((array)$outcome['instances'] as $instance=>$data) {
                $data=(array)$data;
                $html.='<article class="quick-link"><strong>'.growthOwnerEscape($data['name']??$instance).'</strong>'.
                    growthOwnerStateBadge((string)($data['last_attempt']??'unavailable')).
                    '<span>Freshness: '.growthOwnerEscape(growthOwnerLabel((string)($data['freshness']??'unverified'))).(is_int($data['age_seconds']??null)?' &middot; '.growthOwnerEscape($data['age_seconds']).' s source age':'').'</span>'.
                    '<span>Source cutoff: '.growthOwnerDisplayValue($data['source_cutoff']??null,'source_cutoff').'</span>'.
                    '<span>Last successful refresh: '.growthOwnerDisplayValue($data['last_success_at']??null,'last_success_at').'</span>';
                if (isset($data['lifecycle'])) {
                    $l=(array)$data['lifecycle'];$totals=(array)($l['totals']??[]);
                    $html.='<div class="overview-metrics">';
                    foreach (['users'=>'Accounts','paid_history'=>'Paid history','buy_sales30'=>'Retained buy net (30 days, Toman)',
                        'renew_sales30'=>'Retained renewal net (30 days, Toman)','addon_sales30'=>'Retained add-on net (30 days, Toman)',
                        'paid_no_valid'=>'Paid, no valid local subscription'] as $metric=>$label)
                        $html.='<div><small>'.growthOwnerEscape($label).'</small><strong>'.growthOwnerDisplayValue($totals[$metric]??null).'</strong></div>';
                    $html.='</div><small class="muted">Retained dated positive service evidence; not full accounting revenue or profit.</small>';
                }
                $html.='</article>';
            }
            $html.='</div>';
        }
        $html.='<div class="quick-grid">';
        foreach (['customers','campaigns','analytics','opportunities'] as $view) {
            [$name,$summary]=growthOwnerWorkspaces()[$view];
            $html.='<a class="quick-link" href="'.growthOwnerEscape(growthOwnerHref(['view'=>$view])).'"><strong>'.growthOwnerEscape($name).'</strong><span>'.growthOwnerEscape($summary).'</span><span class="quick-arrow">'.growthOwnerIcon('arrow-right').'</span></a>';
        }
        $html.='</div>';
    }
    $success=($outcome['ok']??false)===true;
    return $html.growthOwnerWorkspaceForm($config,$principal,$route,$csrf,$request,$submitted,$success).
        growthOwnerWorkspaceResult($route,$csrf,$request,$outcome,$config,$principal);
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
function growthOwnerAnalyticsTable(array $rows): ?string {
    if (!$rows) return null;
    $dimensions=[];$metrics=[];
    foreach ($rows as $row) {
        $row=(array)$row;
        if (!isset($row['dimensions'],$row['metrics'])) return null;
        foreach ((array)$row['dimensions'] as $key=>$value) $dimensions[$key]=true;
        foreach ((array)$row['metrics'] as $key=>$value) $metrics[$key]=true;
    }
    $html='<div class="table-wrap"><table><thead><tr>';
    foreach (array_keys($dimensions) as $key) $html.='<th scope="col">'.growthOwnerEscape(growthOwnerLabel($key)).'</th>';
    foreach (array_keys($metrics) as $key) $html.='<th scope="col">'.growthOwnerEscape(growthOwnerLabel($key)).'</th>';
    $html.='<th scope="col">Details</th></tr></thead><tbody>';
    foreach ($rows as $row) {
        $row=(array)$row;
        $html.='<tr>';
        foreach (array_keys($dimensions) as $key) $html.='<td>'.growthOwnerDisplayValue(((array)$row['dimensions'])[$key]??null,$key).'</td>';
        foreach (array_keys($metrics) as $key) $html.='<td>'.growthOwnerDisplayValue(((array)$row['metrics'])[$key]??null,$key).'</td>';
        $html.='<td><details><summary>View record</summary>'.growthOwnerFacts($row).'</details></td></tr>';
    }
    $html.='</tbody></table></div>';
    // Compare only one actual scalar non-negative metric in a common unit.
    // Composite, signed and unknown values remain in the exact table.
    if (count($rows)>1&&$dimensions) foreach (array_keys($metrics) as $metric) {
        $points=[];$max=0;
        foreach ($rows as $row) {
            $row=(array)$row;$value=((array)$row['metrics'])[$metric]??null;
            if ((!is_int($value)&&!is_float($value))||$value<0||!is_finite((float)$value)) {$points=[];break;}
            $labels=[];
            foreach ((array)$row['dimensions'] as $key=>$part)
                $labels[]=growthOwnerLabel($key).': '.($part===null?'Unknown':(is_scalar($part)?(string)$part:growthJson($part)));
            $points[]=[implode(' / ',$labels),$value];$max=max($max,$value);
        }
        if (!$points||$max<=0) continue;
        $html.='<details class="chart-panel" open><summary>'.growthOwnerEscape(growthOwnerLabel($metric)).' by returned group</summary>'.
            '<p class="muted">Returned groups on this page only; the table retains exact values and evidence.</p><div class="metric-chart">';
        foreach ($points as [$label,$value]) {
            $width=number_format((float)$value/(float)$max*100,4,'.','');
            $html.='<div class="metric-row"><span>'.growthOwnerEscape($label).'</span>'.
                '<svg aria-hidden="true" viewBox="0 0 100 8" preserveAspectRatio="none"><rect class="bar-track" width="100" height="8" rx="2"/>'.
                '<rect class="bar-fill" width="'.$width.'" height="8" rx="2"/></svg><strong>'.growthOwnerEscape($value).'</strong></div>';
        }
        $html.='</div></details>';
        break;
    }
    return $html;
}
function growthOwnerWorkspacePage(array $route,string $csrf,?array $request,mixed $page,?string $instance,?string $digest=null): string {
    $page=(array)$page;
    if (!is_array($page['rows']??null)) return '';
    $html='<p class="muted">Returned '.growthOwnerEscape($page['returned']??count($page['rows'])).
        (isset($page['total'])?' of '.growthOwnerEscape($page['total']):'').'</p>';
    if (!$page['rows']) $html.='<p class="muted">No records returned in this scope.</p>';
    elseif (($request['command']??null)==='customers'&&$instance!==null) {
        $html.='<div class="table-wrap"><table><thead><tr><th scope="col">Customer</th><th scope="col">Cohort</th><th scope="col">Subscriptions</th><th scope="col">Retained service net (Toman)</th><th scope="col">Last paid days</th><th scope="col">Details</th></tr></thead><tbody>';
        foreach ($page['rows'] as $row) {
            $row=(array)$row;
            $id=$row['customer_id']??null;
            $html.='<tr><td>'.($id!==null?growthOwnerLink((string)$id,['view'=>'customers','command'=>'customer','instance'=>$instance,'customer_id'=>(string)$id]):'<span class="unknown">Unknown</span>').'</td>'.
                '<td>'.growthOwnerDisplayValue($row['cohort']??null).'</td><td>'.growthOwnerDisplayValue($row['subscription_count']??null).'</td><td>'.
                growthOwnerDisplayValue($row['retained_positive_service_net_toman']??null).'</td><td>'.growthOwnerDisplayValue($row['last_paid_days']??null).'</td>'.
                '<td><details><summary>View record</summary>'.growthOwnerFacts($row).'</details></td></tr>';
        }
        $html.='</tbody></table></div>';
    } else $html.=(($request['command']??null)==='analytics'?growthOwnerAnalyticsTable($page['rows']):null)??growthOwnerReadable($page['rows']);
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
function growthOwnerCampaignCall(string $csrf,string $instance,array $q,string $label,?string $variant=null): string {
    $route=['view'=>'campaigns','command'=>'campaign_operations','subaction'=>$q['operation'],'instance'=>$instance];
    if ($variant!==null) $route['variant']=$variant;
    return growthOwnerPostStart($route,$csrf,'run_request').
        growthOwnerHidden(['command'=>'campaign_operations','method'=>'POST','instance'=>$instance,'body'=>growthJson((object)$q)]).
        '<button class="secondary">'.growthOwnerEscape($label).'</button></form>';
}
function growthOwnerCampaignList(string $csrf,string $instance,array $q,array $list,bool $coordinate): string {
    $mode=$list['mode']??null;
    if (!is_string($mode)||!is_array($list['items']??null)) return growthOwnerReadable($list);
    $html='<div class="panel-heading"><h3>'.growthOwnerEscape(growthOwnerLabel($mode)).' records</h3>';
    if ($coordinate&&in_array($mode,['segment','campaign','coupon','gift','topup','broadcast'],true))
        $html.=growthOwnerCampaignCall($csrf,$instance,['operation'=>'prepare','mode'=>$mode],'New working definition');
    $html.='</div>';
    $items=$list['items'];
    if (!$items) $html.='<p class="muted">No matching records in this scope.</p>';
    else {
        $html.='<div class="table-wrap"><table class="campaign-records"><thead><tr><th scope="col">Title / reference</th><th scope="col">Type</th><th scope="col">Status / updated</th><th scope="col">Actions</th></tr></thead><tbody>';
        foreach ($items as $item) {
            $row=(array)$item;
            $id=$row['id']??null;$key=$row['draft_key']??null;
            $type=$mode==='drafts'?($row['mode']??'draft'):$mode;
            $html.='<tr><td><strong>'.growthOwnerEscape($row['title']??'Untitled').'</strong><small class="reference">'.growthOwnerEscape($id??$key??'Unknown').'</small>'.
                (isset($row['code'])?'<small class="muted">'.growthOwnerEscape($row['code']).'</small>':'').'</td>'.
                '<td>'.growthOwnerEscape(growthOwnerLabel((string)$type)).'</td><td>'.
                (isset($row['status'])?growthOwnerStateBadge((string)$row['status']):(array_key_exists('archived_at',$row)&&$row['archived_at']===null?'Not archived':growthOwnerDisplayValue($row['state']??$row['updated_at']??$row['archived_at']??null))).'</td><td><div class="actions">';
            if ($mode==='drafts'&&is_string($key)&&$coordinate)
                $html.=growthOwnerCampaignCall($csrf,$instance,['operation'=>'prepare','saved_key'=>$key],'Resume draft');
            elseif ($mode!=='drafts'&&$id!==null) {
                try {
                    $target=growthUInt($id);
                    $html.=growthOwnerCampaignCall($csrf,$instance,['operation'=>'detail','mode'=>$mode,'id'=>$target],'Inspect');
                    if ($coordinate&&$mode!=='dispatch')
                        $html.=growthOwnerCampaignCall($csrf,$instance,['operation'=>'prepare','mode'=>$mode,'id'=>$target],'Prepare edit');
                } catch (Throwable) { /* Raw record retains the actual identity. */ }
            }
            $html.='</div><details><summary>Record evidence</summary>'.growthOwnerReadable($row).'</details></td></tr>';
        }
        $html.='</tbody></table></div>';
    }
    $variant=match($mode) {'campaign','coupon','gift','topup'=>'0','segment','broadcast','dispatch'=>'1','drafts'=>'2',default=>null};
    // Continuation comes from Native's actual list contract, not a guessed
    // row count or a different actor or instance.
    $q['operation']='list';$q['mode']=$mode;
    $html.='<div class="form-footer">';
    if (is_int($list['page']??null)&&is_int($list['pages']??null)) {
        $page=$list['page'];$pages=$list['pages'];
        $html.='<span class="muted">Page '.growthOwnerEscape($page).' of '.growthOwnerEscape($pages).'</span>';
        if ($page>1) $html.=growthOwnerCampaignCall($csrf,$instance,array_replace($q,['page'=>$page-1]),'Previous page',$variant);
        if ($page<$pages) $html.=growthOwnerCampaignCall($csrf,$instance,array_replace($q,['page'=>$page+1]),'Next page',$variant);
    } elseif (isset($list['next_cursor'])) {
        $html.=growthOwnerCampaignCall($csrf,$instance,array_replace($q,['cursor'=>$list['next_cursor']]),'Next page',$variant);
    } elseif (isset($list['next_after'])) {
        $html.=growthOwnerCampaignCall($csrf,$instance,array_replace($q,['after'=>$list['next_after']]),'Next page',$variant);
    }
    return $html.'</div>';
}
function growthOwnerPreparedDraft(array $config,array $principal,string $csrf,string $instance,array $result): string {
    $draft=$result['draft']??null;
    if (!$draft instanceof stdClass) $draft=json_decode(growthJson($draft),false,512,JSON_THROW_ON_ERROR);
    if (!$draft instanceof stdClass) return '';
    $route=['view'=>'campaigns','command'=>'campaign_operations','subaction'=>'preview','instance'=>$instance];
    $q=(object)['operation'=>'preview','operation_id'=>bin2hex(random_bytes(16)),'draft'=>$draft];
    // Native decides valid actions. A proposed action is not an authorization.
    $q->action='save';
    foreach (['saved_key','saved_revision'] as $key) if (isset($result[$key])) $q->$key=$result[$key];
    $request=growthOwnerConsoleRequest(['command'=>'campaign_operations','method'=>'POST','instance'=>$instance,'body'=>$q]);
    return '<div class="prepared-draft"><h3>Review a working definition</h3><p class="muted">Choose save, apply or activate, then prepare the reviewed operation.</p>'.
        growthOwnerWorkspaceForm($config,$principal,$route,$csrf,$request,[],false).'</div>';
}
function growthOwnerWorkspaceResult(array $route,string $csrf,?array $request,?array $result,array $config=[],array $principal=[]): string {
    if ($result===null) return '';
    $html='<section class="result-panel"><div class="panel-heading"><h2>Results</h2></div>'.
        growthOwnerNotice(($result['ok']??false)?'Request processed. Inspect the returned evidence and state.':growthOwnerError($result),!($result['ok']??false));
    $command=$request['command']??$result['command']??null;
    $rest=$result;
    $instance=$result['instance']??null;
    if ($command==='campaign_operations'&&($result['ok']??false)&&is_string($instance)&&is_string($request['body']??null)) {
        $q=(array)growthOwnerConsoleObject($request['body']);
        $coordinate=in_array('coordinate',$principal['capabilities']??[],true)&&!empty($principal['instances'][$instance]);
        if (isset($result['list'])) {
            $html.=growthOwnerCampaignList($csrf,$instance,$q,(array)$result['list'],$coordinate);
            unset($rest['list']);
        } elseif (isset($result['detail'])) {
            $detail=(array)$result['detail'];
            $html.='<h3>'.growthOwnerEscape($detail['title']??'Native record').'</h3>'.growthOwnerReadable($detail);
            if ($coordinate&&isset($q['id'],$q['mode'])&&$q['mode']!=='dispatch')
                $html.=growthOwnerCampaignCall($csrf,$instance,['operation'=>'prepare','mode'=>$q['mode'],'id'=>$q['id']],'Prepare edit');
            unset($rest['detail']);
        } elseif (isset($result['draft'])&&$coordinate) {
            $html.=growthOwnerPreparedDraft($config,$principal,$csrf,$instance,$result);
            unset($rest['draft']);
        }
    }
    if (isset($result['instances'])) {
        foreach ((array)$result['instances'] as $instance=>$record) {
            $row=(array)$record;
            $html.='<div class="result-instance"><h3>'.growthOwnerEscape($row['name']??$instance).' <small class="muted">'.growthOwnerEscape($instance).'</small></h3>';
            if (isset($row['error'])&&$row['error']!==null) $html.=growthOwnerNotice(growthOwnerError($row),true);
            if ($command==='customer'&&isset($row['customer'])) {
                $customer=(array)$row['customer'];$id=$customer['customer_id']??null;
                if ($id!==null) {
                    $html.='<div class="profile-summary"><h3>Customer '.growthOwnerEscape($id).'</h3><div class="overview-metrics">';
                    foreach (['cohort'=>'Cohort','subscription_count'=>'Subscriptions',
                        'retained_positive_service_net_toman'=>'Retained service net (Toman)','wallet_toman'=>'Wallet (Toman)',
                        'last_paid_days'=>'Last paid days','marketing_preference'=>'Marketing preference'] as $metric=>$label)
                        $html.='<div><small>'.growthOwnerEscape($label).'</small><strong>'.growthOwnerDisplayValue($customer[$metric]??null).'</strong></div>';
                    $html.='</div><div class="workspace-tabs" aria-label="Customer sections">';
                    foreach (['profile',...GROWTH_CUSTOMER_SECTIONS] as $section) {
                        $current='profile';
                        if (is_string($request['params']['query']??null)) $current=(growthOwnerConsoleObject($request['params']['query'])->section??'history');
                        $target=['view'=>'customers','command'=>'customer','instance'=>(string)$instance,'customer_id'=>(string)$id,'section'=>$section];
                        $html.='<a'.($current===$section?' aria-current="page"':'').' href="'.growthOwnerEscape(growthOwnerHref($target)).'">'.growthOwnerEscape(growthOwnerLabel($section)).'</a>';
                    }
                    $html.='</div></div>';
                }
            }
            $pageOwner=match($command) {'analytics'=>'analytics','decision_intelligence'=>'decision',default=>null};
            if ($pageOwner!==null&&isset($row[$pageOwner])) {
                $data=(array)$row[$pageOwner];
                if (isset($data['page'])) {
                    $html.=growthOwnerWorkspacePage($route,$csrf,$request,$data['page'],(string)$instance,$data['result_sha256']??null);
                    unset($data['page']);
                }
                $html.=growthOwnerReadable($data);
                unset($row[$pageOwner]);
            } elseif (isset($row['page'])) {
                $html.=growthOwnerWorkspacePage($route,$csrf,$request,$row['page'],(string)$instance);
                unset($row['page']);
            }
            $html.=growthOwnerReadable($row).'</div>';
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
        if (isset($plan['plan_id'])) $html.='<p>'.growthOwnerLink('Open plan',growthOwnerRef($instance,$plan['plan_id'],true)).'</p>';
    }
    $html.=growthOwnerReadable($rest);
    return $html.growthOwnerDetails('Response JSON',$result).'</section>';
}
