<?php
declare(strict_types=1);

require_once __DIR__.'/dispatch.php';
require_once __DIR__.'/owner_session.php';
require_once __DIR__.'/owner_console.php';
require_once __DIR__.'/owner_continuation.php';
require_once __DIR__.'/update_operation.php';
require_once __DIR__.'/owner_icons.php';
require_once __DIR__.'/owner_forms.php';
require_once __DIR__.'/owner_workspace.php';
require_once __DIR__.'/owner_overview.php';
require_once __DIR__.'/owner_customers.php';
require_once __DIR__.'/owner_campaigns.php';
require_once __DIR__.'/owner_analytics.php';
require_once __DIR__.'/owner_charts.php';
require_once __DIR__.'/owner_operations.php';
require_once __DIR__.'/owner_settings.php';

// Keep the dispatcher's typed JSON objects intact in technical records.
// Only cast individual presentation envelopes when accessing their fields.
function growthOwnerConsoleFormState(array $post): array {
    $out=['params'=>[]];
    foreach (['command','method','instance','body'] as $key) if (is_string($post[$key]??null)) $out[$key]=$post[$key];
    foreach (['days','campaign','query'] as $key) if (is_string($post[$key]??null)) $out['params'][$key]=$post[$key];
    return $out;
}
function growthOwnerEscape(mixed $s): string {return htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function growthOwnerLabel(string $s): string {
    return match($s) {
        'WINDOW_ELAPSED_CURRENT_STATE'=>'Window elapsed; current retained state',
        'WINDOW_OPEN'=>'Observation window open','NOT_STARTED'=>'Not started',
        'crm_committed'=>'CRM committed','native_committed'=>'Native committed','review_required'=>'Review required',
        'input_required'=>'Input required','dependency_pending'=>'Dependency pending','in_progress'=>'In progress',
        'execute'=>'Execute reviewed operation','retry'=>'Retry reviewed operation','preview'=>'Refresh preview',
        'reconcile'=>'Reconcile outcome','cancel'=>'Cancel unapplied operation','plan_continue'=>'Continue plan',
        default=>ucfirst(str_replace('_',' ',$s))
    };
}
// Presentation metadata only. Canonical field names, input units and exact JSON
// remain unchanged. Use a shared label for the same evidence across reports.
function growthOwnerDataLabel(string $key): string {
    return match($key) {
        'net_toman'=>'Retained service net (Toman)',
        'request_at'=>'Request time (UTC)','customer_id'=>'Customer ID',
        'offer_outcome'=>'Prospective offer outcome',
        'incremental_saving_toman'=>'Paired price saving (Toman)',
        'incremental_maximum_reward_toman'=>'Paired maximum reward difference (Toman)',
        'positive_events'=>'Positive events',
        'unique_positive_completed_buy'=>'Accounts with positive completed purchase',
        'unique_positive_completed_buy_or_renew'=>'Accounts with positive completed purchase or renewal',
        default=>preg_match('/^(ordinary|prospective)_(duration_seconds|volume_bytes)_(purchased_total|effective_total|bonus_total)$/D',$key,$m)?
            growthOwnerLabel($m[1].'_'.$m[3].' '.($m[2]==='volume_bytes'?'volume':'duration')).' ('.($m[2]==='volume_bytes'?'bytes':'seconds').')':
            (preg_match('/^(.*)_(toman|bytes|seconds|bps|pp)$/D',$key,$m)?
            growthOwnerLabel($m[1]).' ('.(match($m[2]){'toman'=>'Toman','bps'=>'basis points','pp'=>'percentage points',default=>$m[2]}).')':
            (str_ends_with($key,'_id')?growthOwnerLabel(substr($key,0,-3)).' ID':growthOwnerLabel($key)))
    };
}
function growthOwnerRoute(array $q): array {
    $view=$q['view']??'overview';
    if (!is_string($view)||!in_array($view,[...array_keys(growthOwnerWorkspaces()),'inbox','history','operation','plan','catalog','console','settings'],true))
        $view='overview';
    $out=['view'=>$view];
    foreach (['instance','operation_id','plan_id','customer_id','section','search','mode','state','kind','after_operation_id','after_plan_id','command','subaction','method','variant','return_view','return_search','return_mode','return_state','return_kind','return_after_operation_id','return_after_plan_id'] as $key)
        if (is_string($q[$key]??null)&&$q[$key]!=='') $out[$key]=$q[$key];
    if ($view==='analytics'&&is_string($q['preset']??null)&&isset(growthOwnerAnalyticsPresets()[$q['preset']])) $out['preset']=$q['preset'];
    if ($view==='overview'&&is_string($q['trend_days']??null)&&$q['trend_days']!=='') $out['trend_days']=$q['trend_days'];

    if ($view==='customers'&&is_string($q['customer_limit']??null)&&$q['customer_limit']!=='') $out['customer_limit']=$q['customer_limit'];
    if ($view==='customers'&&isset($q['return_context']))
        $out['return_context']=is_string($q['return_context'])&&preg_match('/^[a-f0-9]{64}$/D',$q['return_context'])?$q['return_context']:'invalid';
    return $out;
}
function growthOwnerHref(array $q=[]): string {
    return 'owner.php'.($q?'?'.http_build_query($q,'','&',PHP_QUERY_RFC3986):'');
}
function growthOwnerRef(string $instance,string $id,bool $plan=false): array {
    return ['view'=>$plan?'plan':'operation','instance'=>$instance,$plan?'plan_id':'operation_id'=>$id];
}
function growthOwnerReturn(array $route,string $instance,bool $plan=false): array {
    $out=['view'=>($route['return_view']??'')==='history'?'history':'inbox','instance'=>$instance];
    foreach (['search','mode','state','kind','after_operation_id','after_plan_id'] as $k)
        if (isset($route['return_'.$k])) $out[$k]=$route['return_'.$k];
    if ($plan) $out['kind']='plans';
    return $out;
}
function growthOwnerWithReturn(array $target,array $source): array {
    foreach (['view','search','mode','state','kind','after_operation_id','after_plan_id'] as $k)
        if (isset($source[$k])) $target['return_'.$k]=$source[$k];
    return $target;
}
function growthOwnerReference(array $config,string $instance,string $id,bool $plan=false): string {
    $url=growthOwnerPublicReference($config,$instance,$id,$plan);
    return '<label class="reference-field">Reference<input readonly value="'.growthOwnerEscape($id).'"></label>'.
        ($url===null?'':'<label class="reference-field">Direct link<input readonly value="'.growthOwnerEscape($url).'"></label>');
}
function growthOwnerHidden(array $fields): string {
    $out='';
    foreach ($fields as $k=>$v) if (is_scalar($v)) $out.='<input type="hidden" name="'.growthOwnerEscape($k).'" value="'.growthOwnerEscape($v).'">';
    return $out;
}
function growthOwnerPostStart(array $route,string $csrf,string $action): string {
    return '<form method="post" action="'.growthOwnerEscape(growthOwnerHref($route)).'">'.growthOwnerHidden(['csrf'=>$csrf,'web_action'=>$action]);
}
function growthOwnerNotice(string $message,bool $error=false): string {
    if ($message==='owner_continuation_unavailable') $message.=' — the previous search context is not available in this login session. Apply filters again or open the customer directly.';
    if ($message==='invalid_json') $message.=' — check the JSON syntax, including quotes, commas and brackets, then import or run the corrected request.';
    if ($message==='owner_request_incomplete') $message.=' — the form was not fully received. Reload and use the advanced JSON request for large definitions.';
    return '<p class="notice'.($error?' error':'').'" role="'.($error?'alert':'status').'">'.growthOwnerEscape($message).'</p>';
}
function growthOwnerJson(mixed $value): string {
    return htmlspecialchars(json_encode($value,JSON_PRETTY_PRINT|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR),
        ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
}
function growthOwnerDetails(string $label,mixed $value,bool $open=false): string {
    return '<details'.($open?' open':'').'><summary>'.growthOwnerEscape($label).'</summary><pre>'.growthOwnerJson($value).'</pre></details>';
}
// Shared exact-number and metric-card presentation primitives.
function growthOwnerFormatNumber(int|string|null $value): string {
    return $value===null?'<span class="unknown">Not available</span>':
        growthOwnerEscape(preg_replace('/\B(?=(\d{3})+(?!\d))/',',',(string)$value));
}
function growthOwnerMetricCard(string $label,?string $icon,string $formatted,?string $caption,string $description,bool $attention=false): string {
    return '<article class="overview-kpi"><div class="overview-kpi-label"><h2>'.growthOwnerEscape($label).'</h2>'.
        ($icon===null?'':growthOwnerIcon($icon)).'</div><strong class="overview-number">'.$formatted.'</strong>'.
        ($caption===null?'':'<small class="'.($attention?'coverage-warning':'muted').'">'.growthOwnerEscape($caption).'</small>').
        '<p class="muted">'.growthOwnerEscape($description).'</p></article>';
}
function growthOwnerFacts(mixed $value): string {
    if ($value===null) return '<span class="muted">Not available</span>';
    if (is_bool($value)) return $value?'Yes':'No';
    if (is_scalar($value)) return '<span class="value">'.growthOwnerEscape($value).'</span>';
    if (is_object($value)&&!get_object_vars($value)) return '<span class="muted">None</span>';
    if (is_array($value)&&array_is_list($value)) {
        if (!$value) return '<span class="muted">None</span>';
        return growthOwnerDetails(count($value).' items',$value);
    }
    $html='<dl class="facts">';
    foreach ((array)$value as $k=>$v) $html.='<dt>'.growthOwnerEscape(growthOwnerLabel((string)$k)).'</dt><dd>'.growthOwnerFacts($v).'</dd>';
    return $html.'</dl>';
}
function growthOwnerError(array $result): string {
    $e=$result['error']??((array)($result['intent']??[]))['last_error']??null;
    if (is_object($e)) $e=(array)$e;
    return is_array($e)?((string)($e['code']??'request_failed')).(isset($e['stage'])?' ('.$e['stage'].')':''):'request_failed';
}
function growthOwnerDispatch(array $config,array $principal,string $instance,array $q): array {
    $m=growthIntentMethod($q);$body=growthJson($q);
    return growthDispatchRequest($config,$principal,'operations',$instance,$m,
        $m==='GET'?['query'=>$body]:[],$m==='POST'?$body:null,'web')['body'];
}
function growthOwnerInstanceSelect(array $config,array $principal,?string $selected,bool $all=false,?string $label=null): string {
    $html='<select name="instance"'.($label===null?'':' aria-label="'.growthOwnerEscape($label).'"').'>';
    if ($all) $html.='<option value="">All authorized instances</option>';
    foreach ($principal['instances'] as $key=>$binding)
        $html.='<option value="'.growthOwnerEscape($key).'"'.($key===$selected?' selected':'').'>'.growthOwnerEscape($config['instances'][$key]['name']??$key).'</option>';
    return $html.'</select>';
}
function growthOwnerSelect(string $name,array $values,string $selected='',?string $empty=null,?string $label=null): string {
    $html='<select name="'.growthOwnerEscape($name).'"'.($label===null?'':' aria-label="'.growthOwnerEscape($label).'"').'>';
    if ($empty!==null) $html.='<option value="">'.growthOwnerEscape($empty).'</option>';
    foreach ($values as $v) $html.='<option value="'.growthOwnerEscape($v).'"'.($v===$selected?' selected':'').'>'.growthOwnerEscape(growthOwnerLabel((string)$v)).'</option>';
    return $html.'</select>';
}
function growthOwnerLink(string $label,array $route): string {
    return '<a href="'.growthOwnerEscape(growthOwnerHref($route)).'">'.growthOwnerEscape($label).'</a>';
}
function growthOwnerConsoleForm(array $config,array $principal,array $route,string $csrf,array $r,?array $schema=null): string {
    $commands=growthApiCommands();$command=$r['command']??'status';$method=$r['method']??'GET';$params=$r['params']??[];
    $html=growthOwnerPostStart($route,$csrf,'run_request').'<div class="filters"><label>Command'.
        growthOwnerSelect('command',array_keys($commands),$command).'</label><label>Method'.
        growthOwnerSelect('method',['GET','POST'],$method).'</label><label>Instance'.
        growthOwnerInstanceSelect($config,$principal,$r['instance']??null,true).'</label>'.
        '<label>Days<input name="days" value="'.growthOwnerEscape($params['days']??'').'"></label>'.
        '<label>Campaign<input name="campaign" value="'.growthOwnerEscape($params['campaign']??'').'"></label></div>';
    $html.='<label>Query JSON<textarea name="query" rows="5">'.growthOwnerEscape($params['query']??'').'</textarea></label>'.
        '<label>Body JSON<textarea name="body" rows="7">'.growthOwnerEscape($r['body']??'').'</textarea></label>'.
        '<p class="muted">Read requests return evidence. A mutation preview prepares a durable operation; an exact approved execution request may commit effects.</p><button>Run request</button></form>';
    if ($schema!==null) $html.=growthOwnerDetails('Actual input schema',$schema);
    return $html;
}
function growthOwnerVariantLabel(array $schema,int $index): string {
    if (is_string($schema['title']??null)) return $schema['title'];
    $fields=(array)($schema['properties']??[]);
    if (isset($fields['requests'],$fields['view'])) return 'Specific customer requests';
    if (isset($fields['definition'],$fields['request'])) return 'Audience definition and quote template';
    if (isset($fields['selection'],$fields['request'])) return 'Reuse an analytical selection and quote template';
    $parts=[];
    foreach ((array)($schema['properties']??[]) as $key=>$property)
        if (count($property['enum']??[])===1) $parts[]=growthOwnerLabel($key).': '.growthOwnerLabel((string)$property['enum'][0]);
    if (!$parts) $parts=array_map('growthOwnerLabel',$schema['required']??[]);
    return $parts?implode(' / ',$parts):'Request shape '.($index+1);
}
function growthOwnerVariantSelect(array $variants,string $selected): string {
    $html='<select name="variant">';
    foreach ($variants as $index=>$schema)
        $html.='<option value="'.$index.'"'.((string)$index===$selected?' selected':'').'>'.growthOwnerEscape(growthOwnerVariantLabel($schema,$index)).'</option>';
    return $html.'</select>';
}
function growthOwnerGuidedSchema(array $route): ?array {
    $command=$route['command']??'';
    if (!isset(growthApiCommands()[$command])) return null;
    $d=growthApiCommands()[$command];$schema=$d['parameters']['query']['json_schema']??null;
    if (isset($d['operations'])) $schema=$d['operations'][$route['subaction']??'']??null;
    if (isset($schema['oneOf'])) {
        $variant=$route['variant']??'0';
        if (!ctype_digit($variant)||!isset($schema['oneOf'][(int)$variant])) return null;
        $schema=$schema['oneOf'][(int)$variant];
    }
    return isset($schema['properties'])?$schema:null;
}
function growthOwnerGuidedForm(array $config,array $principal,array $route,string $csrf,array $r,?array $schema,array $submitted=[]): string {
    if ($schema===null) return '';
    $html='<section><h2>Guided request</h2>';
    if (isset($schema['oneOf'])) {
        $html.='<form class="filters" method="get" action="owner.php">'.growthOwnerHidden(array_diff_key($route,['variant'=>true])).
            '<label>Request shape'.growthOwnerVariantSelect($schema['oneOf'],$route['variant']??'0').'</label><button>Choose shape</button></form>';
    }
    $schema=growthOwnerGuidedSchema($route);
    if ($schema===null) return $html.'<p class="muted">Use the advanced JSON request for this schema.</p></section>';
    $html.=growthOwnerPostStart($route,$csrf,'run_guided').'<div class="filters"><label>Instance'.
        growthOwnerInstanceSelect($config,$principal,$submitted['instance']??$r['instance'],!(($descriptor=growthApiCommands()[$r['command']])['parameters']['instance']['required']??false)).'</label><label>Method'.
        growthOwnerSelect('method',growthApiMethods($descriptor),$submitted['method']??$r['method']).'</label>';
    foreach (['days','campaign'] as $key) if (isset(growthApiCommands()[$r['command']]['parameters'][$key]))
        $html.='<label>'.growthOwnerEscape(growthOwnerLabel($key)).'<input name="'.$key.'" value="'.growthOwnerEscape($submitted[$key]??'').'"></label>';
    $html.='</div>';
    $values=is_array($submitted['typed']??null)?$submitted['typed']:[];
    if (!$submitted) $values=growthOwnerFormInitialValues($schema)+$values;
    $plan=$route['command']==='operations'&&($route['subaction']??'')==='plan_prepare';
    if ($plan) {
        $schema=growthOwnerPlanEditorSchema($schema);
        $steps=$schema['properties']->steps;
        if (!$submitted) $values['steps']=growthOwnerFormValue($steps,[$steps['owner_item_template']]);
        $html.='<p class="notice">Plan preparation stores the ordered requests and references only. Continue prepares eligible steps; execution requires a separate reviewed action.</p>';
    }
    return $html.growthOwnerFormFields($schema,'typed',$values).
        growthOwnerHidden(['form_complete'=>'1']).
        '<p class="muted">The shared domain validators remain authoritative. Use the advanced request for exact arbitrary JSON.</p><button>'.($plan?'Prepare plan':'Run guided request').'</button></form></section>';
}
function growthOwnerGuidedRequest(array $route,array $post): array {
    $schema=growthOwnerGuidedSchema($route);
    if ($schema===null) throw new RuntimeException('owner_request_schema_unavailable');
    $method=$post['method']??'GET';
    if (!is_string($method)) throw new RuntimeException('method_not_allowed');
    return growthOwnerFormRequest($route['command'],$method,$schema,$post,'typed');
}
function growthOwnerCatalog(array $config,array $principal,array $route,string $csrf,?array $request,array $submitted=[]): string {
    $commands=growthApiCommands();$selected=$route['command']??null;$search=strtolower($route['search']??'');
    $filter=$route['kind']??'';
    $html='<h1>Capability Catalog</h1><p class="muted">Discover the installed command contract. Source support and session authorization are separate facts.</p>';
    $html.='<form class="filters" method="get" action="owner.php">'.growthOwnerHidden(['view'=>'catalog']).'<label>Search commands<input name="search" value="'.growthOwnerEscape($route['search']??'').'"></label>'.
        '<label>Required capability'.growthOwnerSelect('kind',['read','maintain','coordinate'],$filter,'All capabilities').'</label><button>Search</button></form>';
    $html.='<div class="campaign-split"><section class="campaign-panel"><h2>Commands</h2><div class="table-wrap" tabindex="0" role="region" aria-label="Registered commands"><table><thead><tr><th scope="col">Command</th><th scope="col">Methods</th><th scope="col">Capability</th></tr></thead>';
    $groups=[];$remaining=$commands;
    foreach (growthOwnerWorkspaces() as [$label,$description,$tasks]) {
        $groups[$label]=array_intersect_key($remaining,$tasks);
        $remaining=array_diff_key($remaining,$tasks);
    }
    if ($remaining) $groups['Operations and system']=$remaining;
    foreach ($groups as $label=>$group) {
        $groupRows='';
        foreach ($group as $name=>$d) {
        $caps=isset($d['authorization'])?[$d['authorization']]:[];
        foreach ($d['operation_authorization']??[] as $rule)
            $caps=array_merge($caps,[$rule['default']],array_values($rule['overrides']??[]));
        $caps=array_values(array_unique($caps));
        if ($search!==''&&!str_contains(strtolower($name.' '.$d['description']),$search)) continue;
        if ($filter!==''&&!in_array($filter,$caps,true)) continue;
        $groupRows.='<tr><th scope="row">'.growthOwnerLink($name,array_filter(['view'=>'catalog','command'=>$name,'search'=>$route['search']??null,'kind'=>$filter?:null,'instance'=>$route['instance']??null],static fn($v)=>$v!==null)).'</th>'.
            '<td>'.growthOwnerEscape(implode(' / ',[$d['method'],...($d['alternate_methods']??[])])).'</td><td>'.growthOwnerEscape($caps?implode(' / ',$caps):'Authenticated').'</td></tr>';
        }
        if ($groupRows!=='') $html.='<tbody><tr class="catalog-group"><th colspan="3" scope="rowgroup">'.growthOwnerEscape($label).'</th></tr>'.$groupRows.'</tbody>';
    }
    $html.='</table></div></section><section class="campaign-panel"><h2>Selected command</h2>';
    if ($selected===null||!isset($commands[$selected])) return $html.'<p class="muted">Choose a command to inspect its exact method, scope, schema and operation requirements.</p></section></div>';
    $d=$commands[$selected];
    $instance=$route['instance']??array_key_first($principal['instances']);
    $html.='<h3>'.growthOwnerEscape($selected).'</h3><p>'.growthOwnerEscape($d['description']).'</p>'.
        growthOwnerCampaignFacts(['method'=>implode(' / ',[$d['method'],...($d['alternate_methods']??[])]),'path'=>$d['path'],'authorization'=>$d['authorization']??'Depends on operation','instance'=>$instance??'All authorized'],
            ['method'=>'Methods','path'=>'Path','authorization'=>'Required capability','instance'=>'Source scope']);
    $html.='<p class="muted">Session capabilities: '.growthOwnerEscape(implode(' / ',$principal['capabilities'])).'. Each request is checked again by the shared dispatcher.</p>';
    if ($instance!==null&&in_array('read',$principal['capabilities'],true)&&isset($principal['instances'][$instance])) {
        $html.=growthOwnerPostStart($route,$csrf,'run_request').growthOwnerHidden(['command'=>'campaign_operations','method'=>'POST','instance'=>$instance,
            'body'=>growthJson(['operation'=>'capabilities','source'=>true])]).'<button class="secondary">Inspect installed Native support</button></form>';
    }
    $schema=$d['parameters']['query']['json_schema']??null;$method=$d['method'];$seed=null;
    if (isset($d['operations'])) {
        $html.='<form class="filters" method="get" action="owner.php">'.growthOwnerHidden(['view'=>'catalog','command'=>$selected]).
            '<label>Operation'.growthOwnerSelect('subaction',array_keys($d['operations']),$route['subaction']??'','Choose operation').'</label><button>Open form</button></form>';
        $op=$route['subaction']??null;
        if (is_string($op)&&isset($d['operations'][$op])) {
            $schema=$d['operations'][$op];$method=$d['operation_methods'][$op]??$method;
            $seed=growthJson((object)[($selected==='operations'?'action':'operation')=>$op]);
            $html.=growthOwnerDetails('Operation authorization',$d['operation_authorization'][$op]??[]);
        }
    }
    $html.='</section></div>';
    $r=['command'=>$selected,'method'=>$method,'instance'=>$instance,'params'=>$method==='GET'&&$seed!==null?['query'=>$seed]:[],'body'=>$method==='POST'?$seed:null];
    return $html.growthOwnerGuidedForm($config,$principal,$route,$csrf,$r,$schema,$submitted).growthOwnerConsoleForm($config,$principal,$route,$csrf,$request??$r,$schema).growthOwnerDetails('Command contract',$d);
}
function growthOwnerConsolePage(array $config,array $principal,array $route,string $csrf,?array $r,?array $outcome): string {
    $html='<div class="page-heading"><div><h1>API Console</h1><p class="muted">Import or enter a CRM request. Imported credentials are discarded; requests use your Owner session and the local dispatcher.</p></div>'.
        ($outcome===null?'':'<a class="button-link secondary-link" href="#console-response">View response</a>').'</div>';
    $html.='<div class="campaign-split"><section class="campaign-panel"><h2>Request</h2>'.
        growthOwnerPostStart($route,$csrf,'import_request').'<label>Paste CRM JSON, URL or cURL<textarea name="import" rows="5" required></textarea></label>'.
        '<details><summary>Context for a JSON body or query</summary><div class="filters"><label>Command'.
        growthOwnerSelect('command',array_keys(growthApiCommands()),'','Detect from JSON').'</label><label>Method'.
        growthOwnerSelect('method',['GET','POST'],'','Detect from command').'</label><label>Instance'.
        growthOwnerInstanceSelect($config,$principal,null,true).'</label></div></details><button class="secondary">Import request</button></form>';
    $html.=growthOwnerConsoleForm($config,$principal,$route,$csrf,$r??['command'=>'status','method'=>'GET','instance'=>null,'params'=>[],'body'=>null]);
    return $html.'</section><section class="campaign-panel" id="console-response" tabindex="-1" aria-labelledby="console-response-heading"><h2 id="console-response-heading">Console response</h2>'.
        ($outcome===null?'<p class="muted">No request result in this view.</p>':'<div data-copy-response><div class="actions console-response-actions"><button hidden class="secondary" type="button" data-copy-json>Copy JSON</button>'.
            '<a class="button-link secondary-link" href="'.growthOwnerEscape(growthOwnerHref(['view'=>'console'])).'">Clear response</a></div>'.
            '<p class="help">You can also select the exact response JSON and copy it manually.</p><p class="help" role="status" data-copy-status></p>'.
            growthOwnerResult($outcome,$csrf).'</div>').'</section></div>';
}
function growthOwnerResult(?array $result,string $csrf=''): string {
    if ($result===null) return '';
    $html='<section><h2>Result</h2>'.growthOwnerNotice(($result['ok']??false)?'Request processed. Inspect the returned state.':growthOwnerError($result),!($result['ok']??false));
    $instance=$result['instance']??null;
    if (is_string($instance)) {
        $intent=(array)($result['intent']??[]);$plan=(array)($result['plan']??[]);
        if (isset($intent['operation_id'])) $html.='<p>'.growthOwnerLink('Open operation',growthOwnerRef($instance,$intent['operation_id'])).'</p>';
        elseif (isset($result['operation_id'])) $html.='<p>'.growthOwnerLink('Open operation',growthOwnerRef($instance,$result['operation_id'])).'</p>';
        if (isset($plan['plan_id'])) $html.='<p>'.growthOwnerLink('Open plan',growthOwnerRef($instance,$plan['plan_id'],true)).'</p>';
    }
    if (isset($result['source_contracts'])) $html.=growthOwnerCampaignSourceContracts((array)$result['source_contracts']);
    return $html.growthOwnerSelectionReuse($result,$csrf).growthOwnerDetails('Response JSON',$result,true).'</section>';
}
function growthOwnerUpdateAction(string $root,array $config,array $principal,array $post,bool $maintenance=false): ?array {
    $action=$post['web_action']??null;
    if ($action==='check_updates'&&!$maintenance) return growthUpdateCheck($root,$config);
    if (!in_array($action,['start_update','continue_update','rollback_update'],true))
        throw new RuntimeException('owner_action_invalid');
    if (!in_array('maintain',$principal['capabilities'],true))
        throw new RuntimeException('capability_not_authorized');
    $configPath=$root.'/config/config.json';
    if ($action==='start_update') {
        if ($maintenance) throw new RuntimeException('runtime_maintenance_in_progress');
        $id=filter_var($post['release_id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($id===false) throw new RuntimeException('release_identity_invalid');
        $pin=growthReleaseResolve($id);
        $sha=$post['selection_sha256']??null;
        if (!is_string($sha)||!hash_equals(hash('sha256',growthJson($pin)),$sha))
            throw new RuntimeException('release_identity_changed');
        $op=growthUpdateBegin($root,$config,$pin);
        growthUpdateLaunch($root,$configPath,$op['id']);
    } else {
        $id=$post['update_id']??null;
        if (!is_string($id)||!preg_match('/^[a-f0-9]{32}$/D',$id))
            throw new RuntimeException('update_operation_id_invalid');
        growthUpdateLaunch($root,$configPath,$id,$action==='rollback_update'?'rollback':'worker');
    }
    return null;
}
function growthOwnerWebRequest(array $route,array $post): ?array {
    return match($post['web_action']??null) {
        'run_workspace'=>growthOwnerWorkspaceRequest($route,$post),
        'run_guided'=>growthOwnerGuidedRequest($route,$post),
        'run_request'=>growthOwnerConsoleRequest($post),
        default=>null
    };
}
function growthOwnerWebAction(array $config,array $principal,array $route,array $post,?array $prepared=null): array {
    $action=$post['web_action']??null;
    if ($action==='operation_action'||$action==='plan_action') {
        $fields=$action==='operation_action'?['action','operation_id','revision','approval']:['action','plan_id','revision','operation_id'];
        $q=array_intersect_key($post,array_flip($fields));
        if (($q['action']??null)==='plan_supply') {
            $q['request']=growthOwnerConsoleObject($post['request']??'');
            $q['bindings']=json_decode($post['bindings']??'[]',false,512,JSON_THROW_ON_ERROR);
        }
        return [null,growthOwnerDispatch($config,$principal,$route['instance']??'',$q)];
    }
    if ($route['view']==='settings'&&in_array($action,['check_updates','start_update','continue_update','rollback_update'],true))
        return [null,growthOwnerUpdateAction(dirname(__DIR__),$config,$principal,$post)];
    if ($action==='import_request') {
        if (!is_string($post['import']??null)) throw new RuntimeException('owner_import_empty');
        return [growthOwnerConsoleImport($post['import'],array_intersect_key($post,array_flip(['command','method','instance']))),null];
    }
    $r=$prepared??growthOwnerWebRequest($route,$post);
    if ($r!==null) return [$r,growthOwnerConsoleRun($config,$principal,$r)['body']];
    throw new RuntimeException('owner_action_invalid');
}
function growthOwnerStateBadge(string $state): string {
    $tone=match($state) {
        'crm_committed','native_committed','completed','success','verified','authorized','complete','rolled_back'=>'success',
        'ready','prepared','in_progress','executing','update_available'=>'active',
        'failed','uncertain','review_required','dependency_pending','input_required','attention_required','unverified','unadopted'=>'attention',
        default=>'neutral'
    };
    return '<span class="state-pill '.$tone.'">'.growthOwnerEscape(growthOwnerLabel($state)).'</span>';
}
function growthOwnerNavGroups(): array {
    return ['Workspace'=>['overview'=>'Overview','customers'=>'Customers','campaigns'=>'Campaigns','analytics'=>'Analytics','opportunities'=>'Opportunities'],
        'Operations'=>['inbox'=>'Operations Inbox','plans'=>'Plans','history'=>'History'],
        'System'=>['catalog'=>'Capability Catalog','console'=>'API Console','settings'=>'Settings']];
}
function growthOwnerNavActive(array $route): string {
    return match($route['view']) {
        'operation'=>($route['return_view']??null)==='history'?'history':'inbox',
        'plan'=>($route['return_view']??null)==='history'?'history':'plans',
        'inbox'=>($route['kind']??'')==='plans'?'plans':'inbox',
        default=>$route['view']
    };
}
function growthOwnerBreadcrumb(array $route): string {
    $active=growthOwnerNavActive($route);
    foreach (growthOwnerNavGroups() as $group=>$links)
        if (isset($links[$active])) return '<div class="breadcrumb"><span>'.growthOwnerEscape($group).' / </span><strong>'.growthOwnerEscape($links[$active]).'</strong></div>';
    return '';
}
function growthOwnerNavigation(array $route): string {
    $active=growthOwnerNavActive($route);
    $html='<nav id="owner-navigation" aria-label="Primary">';
    foreach (growthOwnerNavGroups() as $group=>$links) {
        $html.='<div class="nav-group"><p class="nav-label">'.growthOwnerEscape($group).'</p>';
        foreach ($links as $view=>$label) {
            $target=match($view) {'plans'=>['view'=>'inbox','kind'=>'plans'],'settings'=>['view'=>'settings','section'=>'account'],default=>['view'=>$view]};
            $html.='<a'.($active===$view?' aria-current="page"':'').' href="'.growthOwnerEscape(growthOwnerHref($target)).'" title="'.growthOwnerEscape($label).'">'.growthOwnerIcon($view).'<span>'.growthOwnerEscape($label).'</span></a>';
        }
        $html.='</div>';
    }
    return $html.'</nav>';
}
function growthOwnerRender(string $content,?array $principal,string $csrf,array $route,string $nonce): never {
    $style=file_get_contents(__DIR__.'/owner_web.css');
    $script=file_get_contents(__DIR__.'/owner_web.js');
    $nonce=growthOwnerEscape($nonce);
    echo '<!doctype html><html lang="en" dir="ltr"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Freedom Shop CRM</title><style nonce="'.$nonce.'">'.$style.'</style><script nonce="'.$nonce.'">'.$script.'</script></head><body>';
    if ($principal!==null) {
        echo '<a class="skip-link" href="#main-content">Skip to content</a><div class="shell"><header class="shell-header"><div class="brand"><span class="brand-mark" aria-hidden="true">F</span><div class="brand-text"><strong>Freedom Shop</strong><small>CRM workspace</small></div></div>'.
            '<div class="header-content"><div class="header-start"><button type="button" class="icon-button nav-toggle" aria-label="Toggle sidebar" title="Toggle sidebar" aria-controls="owner-navigation" aria-expanded="true" data-nav-toggle hidden>'.growthOwnerIcon('menu').'</button>'.
            growthOwnerBreadcrumb($route).'</div><div class="account">'.
            '<div class="theme-switch" data-theme-controls hidden><button type="button" class="icon-button" data-theme-toggle aria-label="Switch appearance" title="Switch appearance"><span data-theme-icon="light">'.growthOwnerIcon('moon').'</span><span data-theme-icon="dark" hidden>'.growthOwnerIcon('sun').'</span></button>'.
            '</div>'.
            '<a class="icon-button account-button" href="'.growthOwnerEscape(growthOwnerHref(['view'=>'settings','section'=>'account'])).'" aria-label="Account settings" title="'.growthOwnerEscape('Account settings · '.$principal['name']).'">'.growthOwnerIcon('account').'</a>'.
            growthOwnerPostStart($route,$csrf,'logout').'<button class="icon-button" aria-label="Sign out" title="Sign out">'.growthOwnerIcon('logout').'</button></form></div></div></header>'.
            growthOwnerNavigation($route).'<div class="nav-overlay" data-nav-overlay hidden></div>'.
            '<main id="main-content" tabindex="-1">'.$content.'</main></div>';
    } else echo '<main class="login"><span class="brand-mark" aria-hidden="true">F</span>'.$content.'</main>';
    echo '</body></html>';
    exit;
}
