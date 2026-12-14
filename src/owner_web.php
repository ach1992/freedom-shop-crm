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
        'crm_committed'=>'CRM committed','native_committed'=>'Native committed','review_required'=>'Review required',
        'input_required'=>'Input required','dependency_pending'=>'Dependency pending','in_progress'=>'In progress',
        'execute'=>'Execute reviewed operation','retry'=>'Retry reviewed operation','preview'=>'Refresh preview',
        'reconcile'=>'Reconcile outcome','cancel'=>'Cancel unapplied operation','plan_continue'=>'Continue plan',
        default=>ucfirst(str_replace('_',' ',$s))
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
function growthOwnerSelect(string $name,array $values,string $selected='',?string $empty=null): string {
    $html='<select name="'.growthOwnerEscape($name).'">';
    if ($empty!==null) $html.='<option value="">'.growthOwnerEscape($empty).'</option>';
    foreach ($values as $v) $html.='<option value="'.growthOwnerEscape($v).'"'.($v===$selected?' selected':'').'>'.growthOwnerEscape(growthOwnerLabel((string)$v)).'</option>';
    return $html.'</select>';
}
function growthOwnerLink(string $label,array $route): string {
    return '<a href="'.growthOwnerEscape(growthOwnerHref($route)).'">'.growthOwnerEscape($label).'</a>';
}
function growthOwnerInbox(array $config,array $principal,array $route): string {
    $history=$route['view']==='history';$plan=($route['kind']??'')==='plans';
    $instances=array_keys(array_filter($principal['instances']));
    if (!in_array('coordinate',$principal['capabilities'],true)||!$instances)
        return growthOwnerNotice('No current Native coordination binding is configured for this Owner.');
    $instance=$route['instance']??$instances[0];
    $states=$plan?growthPlanStates():growthIntentStates();
    $state=$route['state']??($plan&&$history?'completed':'');
    if ($state!==''&&!in_array($state,$states,true)) $state='';
    if ($plan) unset($route['mode'],$route['after_operation_id']);
    else unset($route['after_plan_id']);
    if ($state==='') unset($route['state']); else $route['state']=$state;
    $html='<div class="page-heading"><div><h1>'.($history?'History':($plan?'Plans':'Operations Inbox')).'</h1><p class="muted">Open a stored operation or plan to review its current state and available actions.</p></div>';
    if (!$history&&in_array($instance,$instances,true)) {
        $target=['view'=>'catalog','command'=>'operations','subaction'=>$plan?'plan_prepare':'prepare','instance'=>$instance];
        $html.='<a class="button-link" href="'.growthOwnerEscape(growthOwnerHref($target)).'">'.($plan?'Create plan':'Prepare operation').'</a>';
    }
    $html.='</div>';
    $html.='<div class="record-tabs" aria-label="Record type">';
    foreach (['operations','plans'] as $kind)
        $html.='<a'.(($kind==='plans')===$plan?' aria-current="page"':'').' href="'.
            growthOwnerEscape(growthOwnerHref(array_replace(array_diff_key($route,array_flip(['state','mode','after_plan_id','after_operation_id'])),['kind'=>$kind,'instance'=>$instance]))).'">'.
            growthOwnerEscape(growthOwnerLabel($kind)).'</a>';
    $html.='</div><form class="filters" method="get" action="owner.php">'.growthOwnerHidden(['view'=>$route['view'],'kind'=>$plan?'plans':'operations']).
        '<label>Instance'.growthOwnerInstanceSelect($config,$principal,$instance).'</label>'.
        '<label>Search by title or reference<input name="search" value="'.growthOwnerEscape($route['search']??'').'"></label>'.
        ($plan?'':'<label>Type<input name="mode" value="'.growthOwnerEscape($route['mode']??'').'"></label>').
        '<label>Status'.growthOwnerSelect('state',$states,$state,'All').'</label><button>Filter</button></form>';
    $q=['action'=>$plan?'plan_list':'list'];
    $cursor=$plan?'after_plan_id':'after_operation_id';
    foreach (['search',$cursor] as $k) if (isset($route[$k])) $q[$k]=$route[$k];
    if ($plan) {if ($state!=='') $q['state']=$state;}
    else {
        if (isset($route['mode'])) $q['mode']=$route['mode'];
        if ($state!=='') $q['states']=[$state];
        elseif ($history) $q['states']=['crm_committed','native_committed','cancelled','uncertain','failed'];
    }
    $result=growthOwnerDispatch($config,$principal,$instance,$q);
    if (!$result['ok']) return $html.growthOwnerNotice(growthOwnerError($result),true);
    if (!$result['items']) return $html.growthOwnerNotice('No matching records in this scope.');
    $html.='<div class="table-wrap"><table><thead><tr><th scope="col">Title / reference</th><th scope="col">Instance</th><th scope="col">State</th><th scope="col">Updated</th><th scope="col">Action</th></tr></thead><tbody>';
    foreach ($result['items'] as $row) {
        $row=(array)$row;
        $id=$row[$plan?'plan_id':'operation_id'];$target=growthOwnerWithReturn(growthOwnerRef($instance,$id,$plan),$route);
        $title=$row['title']??(($row['mode']??'').' '.($row['operation_action']??''));
        $state=$row['state']??'';
        $html.='<tr><td>'.growthOwnerLink($title,$target).'<small class="reference">'.growthOwnerEscape($id).'</small></td><td>'.
            growthOwnerEscape($instance).'</td><td>'.growthOwnerStateBadge($state).($plan?'<small class="muted"> '.growthOwnerEscape($row['completed_steps'].' / '.$row['total_steps']).'</small>':'').'</td><td>'.
            growthOwnerEscape($row['intent_updated_at']??$row['updated_at']??$row['completed_at']??$row['created_at']).'</td><td>'.
            growthOwnerLink('Open',$target).'</td></tr>';
    }
    $html.='</tbody></table></div>';
    $next=$result[$plan?'next_after_plan_id':'next_after_operation_id'];
    if ($next!==null) $html.='<p>'.growthOwnerLink('Next page',array_replace($route,[$cursor=>$next])).'</p>';
    return $html;
}
function growthOwnerOperationPage(array $config,array $principal,array $route,string $csrf,?array $outcome): string {
    $instance=$route['instance']??'';$id=$route['operation_id']??'';
    $r=growthOwnerDispatch($config,$principal,$instance,['action'=>'inspect','operation_id'=>$id]);
    $html='<p>'.growthOwnerLink('Back to records',growthOwnerReturn($route,$instance)).'</p>';
    if (!$r['ok']) return $html.growthOwnerNotice(growthOwnerError($r),true);
    $i=(array)$r['intent'];$request=(array)($i['request']??[]);
    $title=((array)($request['draft']??[]))['title']??$request['record_id']??growthOwnerLabel($i['mode']).' / '.growthOwnerLabel($i['operation_action']);
    $html.='<h1>'.growthOwnerEscape($title).'</h1>'.growthOwnerReference($config,$instance,$id).
        '<p><strong>'.growthOwnerEscape(growthOwnerLabel($i['state'])).'</strong> &middot; '.growthOwnerEscape($instance).'</p>';
    if ($outcome!==null) $html.=growthOwnerNotice(($outcome['ok']??false)?'Request processed. Review the current operation state.':growthOwnerError($outcome),!($outcome['ok']??false));
    if ($i['last_error']!==null) $html.=growthOwnerNotice(growthOwnerError(['intent'=>$i]),true);
    if (isset($i['dependency_error'])) $html.=growthOwnerNotice('Plan dependency: '.growthOwnerError(['error'=>$i['dependency_error']]),true);
    if ($i['state']==='uncertain') $html.=growthOwnerNotice('The outcome is unconfirmed. Reconcile evidence before deciding whether to retry.');
    $html.='<p class="muted">'.growthOwnerEscape('Updated: '.$i['updated_at'].' UTC').'</p>';
    if ($i['receipt']!==null) $html.=growthOwnerNotice('A recorded commit is not proof of downstream delivery, payment or Telegram acknowledgment.');
    $html.='<section><h2>Requested change</h2>'.growthOwnerFacts($i['request']).'</section>';
    $summary=growthOwnerCampaignIntentReview($i);
    $html.='<section><h2>Preview and evidence</h2>'.($summary===null?growthOwnerFacts($i['preview']):
        $summary.growthOwnerDetails('Exact preview evidence',$i['preview'])).'</section>';
    if ($i['available_actions']) {
        $html.='<section><h2>Available actions</h2><p>Execution applies the exact reviewed revision using your current configured authority.</p><div class="actions">';
        $primary=null;
        foreach (['reconcile','execute','preview','retry','cancel'] as $candidate)
            if (in_array($candidate,$i['available_actions'],true)) {$primary=$candidate;break;}
        $actions=$i['available_actions'];
        if ($primary!==null) $actions=array_merge([$primary],array_values(array_diff($actions,[$primary])));
        foreach ($actions as $action) {
            $fields=['action'=>$action,'operation_id'=>$id];
            if (in_array($action,['preview','cancel','execute','retry'],true)) $fields['revision']=$i['revision'];
            if (in_array($action,['execute','retry'],true)) $fields['approval']=$i['approval'];
            $html.=growthOwnerPostStart($route,$csrf,'operation_action').growthOwnerHidden($fields).
                '<button class="'.($action===$primary?'primary':'secondary').'">'.growthOwnerEscape(growthOwnerLabel($action)).'</button></form>';
        }
        $html.='</div></section>';
    }
    if ($i['plan_id']!==null) $html.='<p>'.growthOwnerLink('Open associated plan',growthOwnerRef($instance,$i['plan_id'],true)).'</p>';
    $receipt=(array)($i['receipt']??[]);
    if (($receipt['kind']??null)==='draft'&&is_string($receipt['working_key']??null)&&growthOwnerCampaignCanCoordinate($principal,$instance))
        $html.=growthOwnerCampaignCall($csrf,$instance,['operation'=>'prepare','saved_key'=>$receipt['working_key']],'Resume saved draft',null,true);
    return $html.'<section><h2>Result and history</h2>'.growthOwnerFacts($i['receipt']).
        growthOwnerAttemptTimeline($i['attempts']).growthOwnerDetails('Technical record',$i).'</section>';
}
function growthOwnerAttemptTimeline(array $attempts): string {
    if (!$attempts) return '<p class="muted">No execution or reconciliation attempts recorded.</p>';
    $html='<h3>Attempt history</h3><ol class="timeline">';
    foreach ($attempts as $a) {
        $a=(array)$a;$actor=(array)($a['actor']??[]);$outcome=isset($a['outcome'])?(array)$a['outcome']:null;
        $label=$actor['principal']??$actor['authority']??'Unknown principal';
        $html.='<li><strong>'.growthOwnerEscape(growthOwnerLabel($a['action'])).'</strong><p>'.
            growthOwnerEscape($label.' / '.($actor['transport']??'unknown').' / '.$a['started_at'].' UTC').'</p>'.
            '<p>'.growthOwnerEscape($outcome===null?'Outcome not recorded':growthOwnerLabel($outcome['state']??(($outcome['ok']??false)?'Recorded':'Unconfirmed'))).'</p>'.
            growthOwnerDetails('Attempt evidence',$a).'</li>';
    }
    return $html.'</ol>';
}
function growthOwnerPlanPage(array $config,array $principal,array $route,string $csrf,?array $outcome): string {
    $instance=$route['instance']??'';$id=$route['plan_id']??'';
    $r=growthOwnerDispatch($config,$principal,$instance,['action'=>'plan_inspect','plan_id'=>$id]);
    $html='<p>'.growthOwnerLink('Back to plans',growthOwnerReturn($route,$instance,true)).'</p>';
    if (!$r['ok']) return $html.growthOwnerNotice(growthOwnerError($r),true);
    $p=(array)$r['plan'];$definition=(array)$p['definition'];
    $html.='<h1>'.growthOwnerEscape($definition['title']??'Plan').'</h1>'.growthOwnerReference($config,$instance,$id,true).
        '<p>'.growthOwnerEscape($p['completed_steps'].' of '.$p['total_steps'].' completed').'</p>';
    if ($outcome!==null) $html.=growthOwnerNotice(($outcome['ok']??false)?'Plan updated.':growthOwnerError($outcome),!($outcome['ok']??false));
    if ($p['state']!=='completed') $html.=growthOwnerPostStart($route,$csrf,'plan_action').growthOwnerHidden(['action'=>'plan_continue','plan_id'=>$id,'revision'=>$p['revision']]).
        '<button>Continue plan</button><p class="muted">Prepares eligible steps; does not execute them.</p></form>';
    foreach ($p['steps'] as $index=>$step) {
        $step=(array)$step;
        $oid=$step['operation_id'];$spec=(array)$definition['steps'][$index];
        $html.='<section><h2>Step '.($index+1).' &middot; '.growthOwnerEscape(growthOwnerLabel($step['state'])).'</h2><p class="reference">'.growthOwnerEscape($oid).'</p>';
        if ($step['intent']!==null) $html.='<p>'.growthOwnerLink('Open operation',growthOwnerRef($instance,$oid)).'</p>';
        if ($step['blocked_by']) $html.=growthOwnerDetails('Blocked by',$step['blocked_by']);
        if ($step['error']!==null) $html.=growthOwnerFacts($step['error']);
        if ($step['state']==='input_required') {
            $html.='<p>'.growthOwnerEscape($spec['missing_input']??'Provide the missing request.').'</p>'.
                growthOwnerPostStart($route,$csrf,'plan_action').growthOwnerHidden(['action'=>'plan_supply','plan_id'=>$id,'revision'=>$p['revision'],'operation_id'=>$oid]).
                '<label>Exact typed preview request<textarea name="request" rows="6" required></textarea></label><label>Bindings JSON (optional)<textarea name="bindings" rows="2">[]</textarea></label><button>Supply input</button></form>';
        }
        $html.='</section>';
    }
    return $html.growthOwnerDetails('Plan definition and technical evidence',$p);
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
    return $html.growthOwnerFormFields($schema,'typed',$values).
        growthOwnerHidden(['form_complete'=>'1']).
        '<p class="muted">The shared domain validators remain authoritative. Use the advanced request for exact arbitrary JSON.</p><button>Run guided request</button></form></section>';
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
    $html='<h1>Capability Catalog</h1><p class="muted">Discover the installed command contract. Native capability and authorization are checked by the shared dispatcher.</p>';
    $html.='<form class="filters" method="get" action="owner.php">'.growthOwnerHidden(['view'=>'catalog']).'<label>Search commands<input name="search" value="'.growthOwnerEscape($route['search']??'').'"></label><button>Search</button></form>';
    if ($selected===null||!isset($commands[$selected])) {
        $html.='<div class="table-wrap"><table><thead><tr><th scope="col">Command</th><th scope="col">Capability</th><th scope="col">Purpose</th></tr></thead><tbody>';
        foreach ($commands as $name=>$d) {
            if ($search!==''&&!str_contains(strtolower($name.' '.$d['description']),$search)) continue;
            $html.='<tr><td>'.growthOwnerLink($name,['view'=>'catalog','command'=>$name]).'</td><td>'.growthOwnerEscape($d['authorization']??'Authenticated').'</td><td>'.growthOwnerEscape($d['description']).'</td></tr>';
        }
        return $html.'</tbody></table></div>';
    }
    $d=$commands[$selected];$html.='<section><h2>'.growthOwnerEscape($selected).'</h2><p>'.growthOwnerEscape($d['description']).'</p>';
    $schema=$d['parameters']['query']['json_schema']??null;$method=$d['method'];$seed=null;
    if (isset($d['operations'])) {
        $html.='<form class="filters" method="get" action="owner.php">'.growthOwnerHidden(['view'=>'catalog','command'=>$selected]).
            '<label>Operation'.growthOwnerSelect('subaction',array_keys($d['operations']),$route['subaction']??'','Choose operation').'</label><button>Open form</button></form>';
        $op=$route['subaction']??null;
        if (is_string($op)&&isset($d['operations'][$op])) {
            $schema=$d['operations'][$op];$method=$d['operation_methods'][$op]??$method;
            $seed=growthJson((object)[($selected==='operations'?'action':'operation')=>$op]);
        }
    }
    $html.='</section>';
    $instance=$route['instance']??array_key_first($principal['instances']);
    $r=['command'=>$selected,'method'=>$method,'instance'=>$instance,'params'=>$method==='GET'&&$seed!==null?['query'=>$seed]:[],'body'=>$method==='POST'?$seed:null];
    return $html.growthOwnerGuidedForm($config,$principal,$route,$csrf,$r,$schema,$submitted).growthOwnerConsoleForm($config,$principal,$route,$csrf,$request??$r,$schema).growthOwnerDetails('Command contract',$d);
}
function growthOwnerConsolePage(array $config,array $principal,array $route,string $csrf,?array $r,?array $outcome): string {
    $html='<h1>API Console</h1><p class="muted">Import or enter a CRM request. Imported credentials are discarded; requests use your Owner session and the local dispatcher.</p>';
    $html.=growthOwnerPostStart($route,$csrf,'import_request').'<label>Paste CRM JSON, URL or cURL<textarea name="import" rows="5" required></textarea></label>'.
        '<details><summary>Context for a JSON body or query</summary><div class="filters"><label>Command'.
        growthOwnerSelect('command',array_keys(growthApiCommands()),'','Detect from JSON').'</label><label>Method'.
        growthOwnerSelect('method',['GET','POST'],'','Detect from command').'</label><label>Instance'.
        growthOwnerInstanceSelect($config,$principal,null,true).'</label></div></details><button class="secondary">Import request</button></form>';
    return $html.growthOwnerConsoleForm($config,$principal,$route,$csrf,$r??['command'=>'status','method'=>'GET','instance'=>null,'params'=>[],'body'=>null]);
}
function growthOwnerResult(?array $result): string {
    if ($result===null) return '';
    $html='<section><h2>Result</h2>'.growthOwnerNotice(($result['ok']??false)?'Request processed. Inspect the returned state.':growthOwnerError($result),!($result['ok']??false));
    $instance=$result['instance']??null;
    if (is_string($instance)) {
        $intent=(array)($result['intent']??[]);$plan=(array)($result['plan']??[]);
        if (isset($intent['operation_id'])) $html.='<p>'.growthOwnerLink('Open operation',growthOwnerRef($instance,$intent['operation_id'])).'</p>';
        elseif (isset($result['operation_id'])) $html.='<p>'.growthOwnerLink('Open operation',growthOwnerRef($instance,$result['operation_id'])).'</p>';
        if (isset($plan['plan_id'])) $html.='<p>'.growthOwnerLink('Open plan',growthOwnerRef($instance,$plan['plan_id'],true)).'</p>';
    }
    return $html.growthOwnerDetails('Response JSON',$result,true).'</section>';
}
function growthOwnerSettings(array $config,array $principal,array $route,string $csrf,?array $outcome): string {
    $data=['username'=>$principal['name'],'capabilities'=>$principal['capabilities'],'instances'=>[]];
    foreach ($principal['instances'] as $key=>$binding)
        $data['instances'][$key]=['name'=>$config['instances'][$key]['name'],'native_coordination'=>$binding!==[]&&in_array('coordinate',$principal['capabilities'],true)];
    $root=dirname(__DIR__);
    // A real authenticated request running after the activation gate is
    // the Owner-panel readback; the same dispatcher supplies status health.
    $op=growthUpdateOperation($root);
    if (($op['phase']??null)==='awaiting_web'&&growthRun($config,'status')['ok'])
        growthUpdateRecordWeb($root,$config,'owner');
    return '<h1>Settings</h1><section><h2>Owner session</h2>'.growthOwnerFacts($data).'</section>'.
        growthOwnerUpdateSection($root,$config,$principal,$route,$csrf,$outcome);
}
function growthOwnerUpdateSection(string $root,array $config,array $principal,array $route,string $csrf,
    ?array $outcome=null,bool $maintenance=false): string {
    $html='<section><h2>Updates</h2>';
    $allowed=in_array('maintain',$principal['capabilities'],true);
    try {
        $op=growthUpdateOperation($root);$view=growthUpdateOperationView($root);
        if (!$maintenance) {
            $installed=$outcome['installed']??growthUpdateInstalled($root,$config);
            $html.='<p><strong>'.growthOwnerEscape(growthOwnerLabel($installed['state'])).'</strong></p>';
            if ($installed['state']==='unadopted')
                $html.='<p class="muted">No verified installed identity. Use the documented one-time local adoption before managed updates.</p>';
            else {
                $html.=growthOwnerFacts(array_intersect_key($installed,array_flip(['provenance','version','commit','runtime_sha256','adopted_at'])));
                if (isset($installed['error'])) $html.=growthOwnerNotice($installed['error']['code'],true);
                $html.=growthOwnerDetails('Installed verification',$installed);
            }
        } else {
            $installed=null;
            if ($view['maintenance_pending']??false)
                $html.=growthOwnerNotice('CRM writers are drained during activation or recovery.');
            else $html.=growthOwnerNotice('Serving verification is not yet available.',true);
        }
        $active=$op!==null&&!growthUpdateTerminal($op);
        if ($view!==null) {
            $phase=$view['phase'];
            $label=match($phase) {
                'queued'=>'Queued','download'=>'Download and verify','staged'=>'Prepare','preparing'=>'Prepare',
                'prepared'=>'Prepared','migrating'=>'Migrate','migrated'=>'Migrated','activating'=>'Activate',
                'activated'=>'Verify installed runtime','awaiting_web'=>'Verify serving runtime',
                'rolling_back','rollback_activated'=>'Recover previous runtime','rolled_back'=>'Recovered previous runtime',
                'complete'=>'Update verified',default=>growthOwnerLabel($phase)
            };
            $html.='<h3>Update '.growthOwnerEscape($view['version']).'</h3>'.
                '<p role="status"><strong>'.growthOwnerEscape($label).'</strong>'.
                ($view['running']?' — Worker running':'').'</p>'.
                growthOwnerFacts(array_intersect_key($view,array_flip(['id','updated_at','maintenance_pending'])));
            if ($view['error']!==null) $html.=growthOwnerNotice($view['error']['code'],true).growthOwnerDetails('Diagnostic',$view['error']);
            if ($view['cli_verified']!==null) $html.='<p>CLI runtime verified.</p>';
            if ($view['web_verified']!==null) $html.='<p>HTTP serving runtime verified.</p>';
            if ($active) {
                $html.='<p>'.growthOwnerLink('Refresh progress',['view'=>'settings']).'</p>';
                if ($allowed&&!$view['running']) {
                    if (!in_array($phase,['rolling_back','rollback_activated'],true))
                        $html.=growthOwnerPostStart($route,$csrf,'continue_update').
                            growthOwnerHidden(['update_id'=>$view['id']]).'<button>Continue update</button></form>';
                    if (growthUpdateCanRollback($root,$config,$op))
                        $html.=growthOwnerPostStart($route,$csrf,'rollback_update').
                            growthOwnerHidden(['update_id'=>$view['id']]).'<button class="secondary">'.
                            (growthUpdateUnapplied($root,$config,$op)?'Discard unapplied update':'Recover previous runtime').'</button></form>';
                }
                if ($phase==='awaiting_web') $html.='<p class="muted">Activation completed. Refresh to verify this serving runtime.</p>';
            }
        }
        if (!$active&&!$maintenance) {
            if ($outcome!==null&&array_key_exists('available',$outcome)) {
                $available=$outcome['available'];
                if ($available===null) $html.=growthOwnerNotice('No newer published Stable release is available.');
                else {
                    $html.='<h3>Available Stable '.growthOwnerEscape($available['version']).'</h3><p class="value">'.
                        growthOwnerEscape($available['notes']).'</p>';
                    if ($allowed&&($installed['verified']??false))
                        $html.=growthOwnerPostStart($route,$csrf,'start_update').
                            growthOwnerHidden(['release_id'=>$available['release_id'],'selection_sha256'=>$available['selection_sha256']]).
                            '<p class="muted">The selected release is verified before activation. CRM writers pause only for migration and replacement.</p>'.
                            '<button>Update</button></form>';
                }
            }
            $html.=growthOwnerPostStart($route,$csrf,'check_updates').'<button class="secondary">Check for updates</button></form>';
        }
    } catch(Throwable $e) {$html.=growthOwnerNotice(growthError($e,'update_status')['code'],true);}
    return $html.'</section>';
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
        'crm_committed','native_committed','completed','success'=>'success',
        'ready','prepared','in_progress','executing'=>'active',
        'failed','uncertain','review_required','dependency_pending','input_required'=>'attention',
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
        'operation'=>'inbox','plan'=>'plans',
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
            $target=$view==='plans'?['view'=>'inbox','kind'=>'plans']:['view'=>$view];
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
            '<details class="theme-options"><summary class="icon-button" aria-label="Appearance options" title="Appearance options">'.growthOwnerIcon('chevron-down').'</summary><label class="theme-control">Theme<select data-theme-select aria-label="Theme"><option value="system">System</option><option value="light">Light</option><option value="dark">Dark</option></select></label></details></div>'.
            '<a class="icon-button account-button" href="'.growthOwnerEscape(growthOwnerHref(['view'=>'settings'])).'" aria-label="Account settings" title="'.growthOwnerEscape('Account settings · '.$principal['name']).'">'.growthOwnerIcon('account').'</a>'.
            growthOwnerPostStart($route,$csrf,'logout').'<button class="icon-button" aria-label="Sign out" title="Sign out">'.growthOwnerIcon('logout').'</button></form></div></div></header>'.
            growthOwnerNavigation($route).'<div class="nav-overlay" data-nav-overlay hidden></div>'.
            '<main id="main-content" tabindex="-1">'.$content.'</main></div>';
    } else echo '<main class="login"><span class="brand-mark" aria-hidden="true">F</span>'.$content.'</main>';
    echo '</body></html>';
    exit;
}
