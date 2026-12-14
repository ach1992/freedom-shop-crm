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
function growthOwnerWorkspaceForm(array $config,array $principal,array $route,string $csrf,?array $request,array $submitted): string {
    $command=growthOwnerWorkspaceCommand($route);
    [$descriptor,$schema,$method,$route,$variants]=growthOwnerWorkspaceSchema($route,$command);
    $route['command']=$command;
    $html='<div class="panel"><div class="panel-heading"><div><h2>'.growthOwnerEscape(growthOwnerWorkspaces()[$route['view']][2][$command]).'</h2><p class="muted">'.growthOwnerEscape($descriptor['description']).'</p></div></div>';
    if (isset($descriptor['operations'])) {
        $html.='<form class="filters" method="get" action="owner.php">'.growthOwnerHidden(array_diff_key($route,array_flip(['subaction','variant']))).
            '<label>Operation'.growthOwnerSelect('subaction',array_keys($descriptor['operations']),$route['subaction']).'</label><button class="secondary">Open form</button></form>';
    }
    if ($variants!==null) {
        $html.='<form class="filters" method="get" action="owner.php">'.growthOwnerHidden(array_diff_key($route,['variant'=>true])).
            '<label>Request type'.growthOwnerVariantSelect($variants,$route['variant']??'0').'</label><button class="secondary">Choose type</button></form>';
    }
    if ($schema!==null&&!growthOwnerFormIsObject($schema)) {
        return $html.'<p>Use the complete advanced contract for this request shape.</p>'.
            growthOwnerLink('Open capability',array_replace($route,['view'=>'catalog'])).'</div>';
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
    $html.=growthOwnerPostStart($route,$csrf,'run_workspace').'<div class="field-grid">'.
        (isset($descriptor['parameters']['instance'])?'<label class="field"><span>Instance</span>'.growthOwnerInstanceSelect($config,$principal,$instance??($requiresInstance?array_key_first($principal['instances']):null),!$requiresInstance).'</label>':'');
    foreach (['days','campaign'] as $field) {
        if (!isset($descriptor['parameters'][$field])) continue;
        $parameter=$descriptor['parameters'][$field];
        $html.='<label class="field"><span>'.growthOwnerEscape(growthOwnerLabel($field)).(($parameter['required']??false)?' *':'').'</span><input name="'.$field.'" value="'.
            growthOwnerEscape($submitted[$field]??$request['params'][$field]??'').'"'.(($parameter['required']??false)?' required':'').'>';
        if (isset($parameter['description'])) $html.='<small class="help">'.growthOwnerEscape($parameter['description']).'</small>';
        $html.='</label>';
    }
    $html.='</div>';
    if ($schema!==null) $html.=growthOwnerFormFields($schema,'ws',$values);
    $read=$method==='GET'||in_array($command,['analytics','commercial_quote','audience_preview'],true);
    if ($command==='campaign_operations') $html.='<p class="muted">Read and preview actions use the current Native contract. A mutation preview prepares a durable intent; exact approved execution can commit effects.</p>';
    $label=$read?'View results':match($command) {'refresh'=>'Refresh snapshots','review'=>'Run review',default=>'Submit request'};
    $html.=growthOwnerHidden(['form_complete'=>'1']).'<div class="form-footer"><button>'.growthOwnerEscape($label).'</button></div></form>';
    $advanced=$request??['command'=>$command,'method'=>$method,'instance'=>$instance,'params'=>[],'body'=>null];
    $html.='<details class="advanced-request"><summary>Advanced request</summary>'.
        '<p class="muted">Use the exact API contract, including JSON for complex or explicit empty/null values. This uses the same Owner session.</p>'.
        growthOwnerConsoleForm($config,$principal,array_replace($route,['view'=>'catalog']),$csrf,$advanced,$schema).'</details></div>';
    return $html;
}
function growthOwnerWorkspace(array $config,array $principal,array $route,string $csrf,?array $request,?array $outcome,array $submitted): string {
    [$title,$description,$commands]=growthOwnerWorkspaces()[$route['view']];
    $command=growthOwnerWorkspaceCommand($route);
    $route['command']=$command;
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
                    '<span>Freshness: '.growthOwnerEscape(growthOwnerLabel((string)($data['freshness']??'unverified'))).'</span>'.
                    '<span>Source cutoff: '.growthOwnerDisplayValue($data['source_cutoff']??null,'source_cutoff').'</span>'.
                    '<span>Last successful refresh: '.growthOwnerDisplayValue($data['last_success_at']??null,'last_success_at').'</span>';
                if (isset($data['lifecycle'])) {
                    $l=(array)$data['lifecycle'];$totals=(array)($l['totals']??[]);
                    $html.='<div class="overview-metrics">';
                    foreach (['users'=>'Accounts','paid_history'=>'Paid history','buy_sales30'=>'Buy net (30 days, Toman)',
                        'renew_sales30'=>'Renewal net (30 days, Toman)','addon_sales30'=>'Add-on net (30 days, Toman)',
                        'paid_no_valid'=>'Paid, no valid local subscription'] as $metric=>$label)
                        $html.='<div><small>'.growthOwnerEscape($label).'</small><strong>'.growthOwnerDisplayValue($totals[$metric]??null).'</strong></div>';
                    $html.='</div>';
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
    return $html.growthOwnerWorkspaceForm($config,$principal,$route,$csrf,$request,$submitted).
        growthOwnerWorkspaceResult($route,$csrf,$request,$outcome);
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
    $next=$page['next_offset']??null;
    if ($request!==null&&is_int($next)&&$next>=0) {
        $method=$request['method'];
        $raw=$method==='GET'?($request['params']['query']??'{}'):($request['body']??'{}');
        try {
            $q=growthOwnerConsoleObject($raw);$q->offset=$next;
            if ($digest!==null&&in_array($request['command'],['analytics','commercial_quote'],true)) $q->expected_result_sha256=$digest;
            $fields=['command'=>$request['command'],'method'=>$method,'instance'=>$instance??$request['instance'],
                $method==='GET'?'query':'body'=>growthJson($q)];
            foreach (['days','campaign'] as $key) if (isset($request['params'][$key])) $fields[$key]=$request['params'][$key];
            $html.=growthOwnerPostStart($route,$csrf,'run_request').growthOwnerHidden($fields).
                '<div class="form-footer"><button class="secondary">Next page'.($instance===null?'':' &middot; '.growthOwnerEscape($instance)).'</button></div></form>';
        } catch (Throwable) {
            // The exact raw response and manual offset remain available.
        }
    }
    return $html;
}
function growthOwnerWorkspaceResult(array $route,string $csrf,?array $request,?array $result): string {
    if ($result===null) return '';
    $html='<section class="result-panel"><div class="panel-heading"><h2>Results</h2></div>'.
        growthOwnerNotice(($result['ok']??false)?'Request processed. Inspect the returned evidence and state.':growthOwnerError($result),!($result['ok']??false));
    $command=$request['command']??$result['command']??null;
    $rest=$result;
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
                    foreach (['profile',...GROWTH_CUSTOMER_SECTIONS] as $section)
                        $html.=growthOwnerLink(growthOwnerLabel($section),['view'=>'customers','command'=>'customer','instance'=>(string)$instance,'customer_id'=>(string)$id,'section'=>$section]);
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
