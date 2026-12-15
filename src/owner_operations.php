<?php
declare(strict_types=1);

// Presentation of the existing durable journal and typed plans.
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
    $html='<div class="page-heading"><div><h1>'.($history?'History':($plan?'Plans':'Operations Inbox')).'</h1><p class="muted">'.($history?'Recorded attempts, outcomes and receipts.':($plan?'Coordinate multi-step work with confirmed dependencies.':'Inspect and resume exact durable operations.')).'</p></div>';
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
    $other=['view'=>$history?'inbox':'history','instance'=>$instance,'kind'=>$plan?'plans':'operations'];
    $html.='</div><p class="muted">'.($history?'Recorded outcomes and attempts; recovery remains available from each exact record.':'Use the review status filters to focus on work needing attention. All records also includes completed activity.').
        ' · '.growthOwnerLink($history?'Open workspace queue':'Open history',$other).'</p><section class="operation-list"><h2>'.($plan?($history?'Plan history':'Saved plans'):($history?'Operation history':'Operation queue')).'</h2><form class="filters" method="get" action="owner.php">'.growthOwnerHidden(['view'=>$route['view'],'kind'=>$plan?'plans':'operations']).
        '<label>Instance'.growthOwnerInstanceSelect($config,$principal,$instance,false,'Instance').'</label>'.
        '<label>Search by title or reference<input name="search" value="'.growthOwnerEscape($route['search']??'').'"></label>'.
        ($plan?'':'<label>Type<input name="mode" value="'.growthOwnerEscape($route['mode']??'').'"></label>').
        '<label>Status'.growthOwnerSelect('state',$states,$state,'All','Status').'</label><button>Filter</button></form>';
    if (!$plan&&!$history) {
        $scope=array_replace(array_diff_key($route,array_flip(['state','after_operation_id','after_plan_id'])),['instance'=>$instance]);
        $html.='<div class="record-tabs" aria-label="Quick status filters">';
        foreach ([''=>'All records','review_required'=>'Review required','uncertain'=>'Uncertain outcome','failed'=>'Failed','ready'=>'Ready for review'] as $filter=>$label) {
            $target=$scope+($filter===''?[]:['state'=>$filter]);
            $html.='<a'.($state===$filter?' aria-current="page"':'').' href="'.growthOwnerEscape(growthOwnerHref($target)).'">'.growthOwnerEscape($label).'</a>';
        }
        $html.='</div>';
    }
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
    if (!$result['ok']) return $html.growthOwnerNotice(growthOwnerError($result),true).'</section>';
    if (!$result['items']) return $html.growthOwnerNotice('No matching records in this scope.').'</section>';
    $counts=[];
    foreach ($result['items'] as $item) {
        $status=(string)(((array)$item)['state']??'unknown');
        $counts[$status]=($counts[$status]??0)+1;
    }
    $html.='<p class="muted">Returned '.count($result['items']).' records on this page · '.growthOwnerEscape($instance).' · '.growthOwnerEscape($state===''?'Selected record scope':growthOwnerLabel($state)).'</p>'.
        '<div class="applied-query"><span class="muted">States on this page (not all records)</span><ul>';
    foreach ($counts as $status=>$count) $html.='<li>'.growthOwnerEscape(growthOwnerLabel($status)).': '.growthOwnerFormatNumber($count).'</li>';
    $html.='</ul></div><div class="table-wrap operation-table" tabindex="0" role="region" aria-label="'.($plan?'Plan records':'Operation records').'"><table><thead><tr><th scope="col">Title / reference</th><th scope="col">Instance</th>'.($plan?'<th scope="col">Progress</th>':'').'<th scope="col">State</th><th scope="col">Updated (UTC)</th><th scope="col">Action</th></tr></thead><tbody>';
    foreach ($result['items'] as $row) {
        $row=(array)$row;
        $id=$row[$plan?'plan_id':'operation_id'];$target=growthOwnerWithReturn(growthOwnerRef($instance,$id,$plan),$route);
        $title=$row['title']??(($row['mode']??'').' '.($row['operation_action']??''));
        $state=$row['state']??'';
        $html.='<tr><td>'.growthOwnerLink($title,$target).'<small class="reference">'.growthOwnerEscape($id).'</small></td><td>'.
            growthOwnerEscape($instance).'</td>'.($plan?'<td>'.growthOwnerPlanProgress($row['completed_steps'],$row['total_steps'],true).'</td>':'').'<td>'.growthOwnerStateBadge($state).growthOwnerInboxStateHint($state).'</td><td>'.
            growthOwnerEscape($row['intent_updated_at']??$row['updated_at']??$row['completed_at']??$row['created_at']).'</td><td>'.
            growthOwnerLink('Open',$target).'</td></tr>';
    }
    $html.='</tbody></table></div>';
    $next=$result[$plan?'next_after_plan_id':'next_after_operation_id'];
    if ($next!==null) $html.='<p>'.growthOwnerLink('Next page',array_replace($route,[$cursor=>$next])).'</p>';
    return $html.'</section>';
}
/** These are reading hints, not an alternative action/authorization model.
 * Exact available actions are read from the inspected durable record. */
function growthOwnerInboxStateHint(string $state): string {
    $hint=match($state) {
        'uncertain'=>'Check reconciliation evidence',
        'review_required'=>'Inspect the current revision',
        'failed'=>'Inspect the error and allowed recovery',
        'ready','prepared'=>'Inspect preview and available actions',
        'in_progress','running','executing'=>'Inspect confirmed progress',
        'completed','crm_committed','native_committed'=>'Inspect retained receipt',
        default=>null
    };
    return $hint===null?'':'<small class="source-age">'.growthOwnerEscape($hint).'</small>';
}
/** Display only actual known material terms. Keep all typed inputs in
 * the exact record; do not infer before-values from a requested change. */
function growthOwnerOperationTitle(array $request,string $mode='',string $action=''): string {
    $draft=(array)($request['draft']??[]);
    if (is_string($draft['title']??null)&&$draft['title']!=='') return $draft['title'];
    foreach (['record_id','campaign_id','proposal_id'] as $key)
        if (is_string($request[$key]??null)&&$request[$key]!=='') return $request[$key];
    return trim(growthOwnerLabel((string)($draft['mode']??$request['mode']??$request['kind']??$mode)).' / '.
        growthOwnerLabel((string)($request['transition']??$request['change']??$request['action']??$action)),' /')?:'Operation';
}
function growthOwnerOperationRequest(array $i): string {
    if ($i['request']===null) return '<p class="muted">Original typed request is not available in this retained record.</p>';
    $request=(array)$i['request'];$draft=(array)($request['draft']??[]);
    $html=growthOwnerReadable(['domain'=>$i['domain'],'type'=>$i['mode'],'requested_action'=>$request['transition']??$i['operation_action']]);
    if ($draft) {
        $material=array_intersect_key($draft,array_flip(['id','title','type','amount','remaining','start','end','relative_duration','schedule_changed','remaining_changed','code','group','purpose','stage_only','copy_new']));
        if (!empty($draft['stage_only'])) {
            $material=array_intersect_key($material,array_flip(['id','title','stage_only']));
            $html.='<p class="muted">Stage-only edit. The parent commercial terms are retained for identity, not changed by this operation.</p>';
        }
        if ($material) $html.='<h3>Requested definition</h3>'.growthOwnerReadable($material);
        if (isset($draft['stages'])&&is_array($draft['stages']))
            $html.='<p class="muted">'.count($draft['stages']).' authored stages in this request.</p>';
    } else {
        $material=array_intersect_key($request,array_flip(['id','record_id','campaign_id','proposal_id','saved_key','measurement_end','treatment_basis_points']));
        if ($material) $html.=growthOwnerReadable($material);
        if (isset($request['record'])&&(is_array($request['record'])||is_object($request['record'])))
            $html.='<h3>Requested record</h3>'.growthOwnerReadable($request['record']);
    }
    return $html.growthOwnerDetails('Exact request',$i['request']);
}
function growthOwnerOperationPreview(array $i): string {
    if ($i['preview']===null) return '<p class="muted">No current preview evidence is retained.</p>';
    $summary=growthOwnerCampaignIntentReview($i);
    if ($summary!==null) return $summary.growthOwnerDetails('Exact preview evidence',$i['preview']);
    $p=(array)$i['preview'];
    // Readable, structured evidence rather than a second business engine.
    // Technical fingerprints and opaque payloads stay in exact evidence.
    $material=array_diff_key($p,array_flip(['approval','native_token','working_key','working_revision','native_sha256','policy_sha256',
        'definition','request_sha256','source_id','revision','launch_authorized']));
    return ($material?growthOwnerReadable($material):'<p class="muted">Inspect exact preview evidence.</p>').
        growthOwnerDetails('Exact preview evidence',$i['preview']);
}
function growthOwnerOperationActions(array $route,string $csrf,array $i): string {
    $html='<section class="operation-panel"><h2>Available actions</h2>';
    if (!$i['available_actions']) return $html.'<p class="muted">No action is currently available. Inspect the retained receipt and history.</p></section>';
    $html.='<p class="muted">Execution applies the exact reviewed revision using your current configured authority.</p>';
    $primary=null;$actions=$i['available_actions'];
    foreach (['reconcile','execute','preview','retry','cancel'] as $candidate)
        if (in_array($candidate,$actions,true)) {$primary=$candidate;break;}
    if ($primary!==null) $actions=array_merge([$primary],array_values(array_diff($actions,[$primary])));
    foreach ($actions as $action) {
        $fields=['action'=>$action,'operation_id'=>$i['operation_id']];
        if (in_array($action,['preview','cancel','execute','retry'],true)) $fields['revision']=$i['revision'];
        if (in_array($action,['execute','retry'],true)) $fields['approval']=$i['approval'];
        $html.=growthOwnerPostStart($route,$csrf,'operation_action').growthOwnerHidden($fields).
            '<button class="'.($action===$primary?'primary':'secondary').'">'.growthOwnerEscape(growthOwnerLabel($action)).'</button></form>';
    }
    if ($i['plan_id']!==null) $html.='<p>'.growthOwnerLink('Open associated plan',growthOwnerRef($i['instance'],$i['plan_id'],true)).'</p>';
    return $html.'</section>';
}
function growthOwnerOperationReceipt(array $principal,string $csrf,array $i): string {
    $receipt=(array)($i['receipt']??[]);
    $html='<section class="operation-panel"><h2>Receipt</h2>';
    if (!$receipt) return $html.'<p class="muted">No confirmed receipt is retained.</p></section>';
    $html.=growthOwnerReadable($receipt);
    if (($receipt['kind']??null)==='draft'&&is_string($receipt['working_key']??null)&&growthOwnerCampaignCanCoordinate($principal,$i['instance']))
        $html.=growthOwnerCampaignCall($csrf,$i['instance'],['operation'=>'prepare','saved_key'=>$receipt['working_key']],'Resume saved draft',null,true);
    if ($i['first_readback']!==null) $html.=growthOwnerDetails('First retained readback',$i['first_readback']);
    return $html.'</section>';
}
function growthOwnerOperationPage(array $config,array $principal,array $route,string $csrf,?array $outcome): string {
    $instance=$route['instance']??'';$id=$route['operation_id']??'';
    $r=growthOwnerDispatch($config,$principal,$instance,['action'=>'inspect','operation_id'=>$id]);
    $html='<p class="campaign-back">'.growthOwnerLink(($route['return_view']??'')==='history'?'Back to history':'Back to records',growthOwnerReturn($route,$instance)).'</p>';
    if (!$r['ok']) return $html.growthOwnerNotice(growthOwnerError($r),true);
    $i=(array)$r['intent'];$title=growthOwnerOperationTitle((array)($i['request']??[]),$i['mode'],$i['operation_action']);
    $html.='<div class="page-heading"><div><h1>'.growthOwnerEscape($title).'</h1><p class="muted">'.
        growthOwnerEscape($instance.' · Durable operation · Updated '.$i['updated_at'].' UTC').'</p></div>'.
        growthOwnerStateBadge($i['state']).'</div>';
    if ($outcome!==null) $html.=growthOwnerNotice(($outcome['ok']??false)?'Request processed. Review the current operation state.':growthOwnerError($outcome),!($outcome['ok']??false));
    if ($i['last_error']!==null) $html.=growthOwnerNotice(growthOwnerError(['intent'=>$i]),true);
    if (isset($i['dependency_error'])) $html.=growthOwnerNotice('Plan dependency: '.growthOwnerError(['error'=>$i['dependency_error']]),true);
    if ($i['state']==='uncertain') $html.=growthOwnerNotice('The outcome is unconfirmed. Reconcile evidence before deciding whether to retry.');
    if ($i['state']==='review_required') $html.=growthOwnerNotice('Review the current revision and preview evidence before executing.');
    if ($i['receipt']!==null) $html.=growthOwnerNotice('A recorded commit is not proof of downstream delivery, payment or Telegram acknowledgment.');
    // The main reading order is request, preview, then actions. On narrow
    // screens the review remains above execution, with no sticky overlay.
    $html.='<div class="operation-layout"><div class="operation-stack"><section class="operation-panel"><h2>Requested change</h2>'.
        growthOwnerOperationRequest($i).'</section><section class="operation-panel"><h2>Preview and evidence</h2>'.
        growthOwnerOperationPreview($i).'</section></div><div class="operation-stack">'.
        growthOwnerOperationActions($route,$csrf,$i).
        '<section class="operation-panel"><h2>Result and history</h2>'.growthOwnerAttemptTimeline($i['attempts']).'</section>'.
        growthOwnerOperationReceipt($principal,$csrf,$i).'</div></div>'.
        '<details class="operation-reference" open><summary>Operation reference and direct link</summary>'.growthOwnerReference($config,$instance,$id).'</details>'.
        growthOwnerDetails('Technical record',$i);
    if ($i['plan_id']!==null&&!$i['available_actions']) $html.='<p>'.growthOwnerLink('Open associated plan',growthOwnerRef($instance,$i['plan_id'],true)).'</p>';
    return $html;
}
function growthOwnerAttemptTimeline(array $attempts): string {
    if (!$attempts) return '<p class="muted">No execution or reconciliation attempts recorded.</p>';
    $html='<h3>Attempt history</h3><ol class="timeline">';
    foreach ($attempts as $a) {
        $a=(array)$a;$actor=(array)($a['actor']??[]);$outcome=isset($a['outcome'])?(array)$a['outcome']:null;
        $label=$actor['principal']??$actor['authority']??'Unknown principal';
        $html.='<li><strong>'.growthOwnerEscape(growthOwnerLabel($a['action'])).'</strong><p>'.
            growthOwnerEscape($label.' / '.($actor['transport']??'unknown').' / '.$a['started_at'].' UTC').'</p>'.
            '<p>'.($outcome===null?'Outcome not recorded':growthOwnerStateBadge($outcome['state']??(($outcome['ok']??false)?'Recorded':'Unconfirmed'))).'</p>'.
            ($outcome!==null&&isset($outcome['error'])?'<p class="muted">'.growthOwnerEscape(growthOwnerError(['error'=>$outcome['error']])).'</p>':'').
            growthOwnerDetails('Attempt evidence',$a).'</li>';
    }
    return $html.'</ol>';
}
function growthOwnerPlanProgress(int $completed,int $total,bool $compact=false): string {
    $label=$completed.' / '.$total;
    return '<div class="plan-progress'.($compact?' compact':'').'"><strong>'.growthOwnerEscape($label).'</strong>'.
        ($total>0?'<progress aria-label="Completed steps" value="'.$completed.'" max="'.$total.'"></progress>':'').
        ($compact?'':'<p class="muted">Confirmed completed steps, not elapsed time.</p>').'</div>';
}
function growthOwnerPlanPage(array $config,array $principal,array $route,string $csrf,?array $outcome): string {
    $instance=$route['instance']??'';$id=$route['plan_id']??'';
    $r=growthOwnerDispatch($config,$principal,$instance,['action'=>'plan_inspect','plan_id'=>$id]);
    $html='<p class="campaign-back">'.growthOwnerLink(($route['return_view']??'')==='history'?'Back to history':'Back to plans',growthOwnerReturn($route,$instance,true)).'</p>';
    if (!$r['ok']) return $html.growthOwnerNotice(growthOwnerError($r),true);
    $p=(array)$r['plan'];$definition=(array)$p['definition'];
    $html.='<div class="page-heading"><div><h1>'.growthOwnerEscape($definition['title']??'Plan').'</h1><p class="muted">'.
        growthOwnerEscape($instance.' · Durable plan · Updated '.$p['updated_at'].' UTC').'</p></div>'.growthOwnerStateBadge($p['state']).'</div>';
    if ($outcome!==null) $html.=growthOwnerNotice(($outcome['ok']??false)?'Plan updated.':growthOwnerError($outcome),!($outcome['ok']??false));
    $html.='<div class="operation-layout"><section class="operation-panel"><h2>Plan steps</h2><p class="muted">Each step has its own durable request, dependencies and receipt.</p><ol class="timeline plan-steps">';
    $byId=[];
    foreach ($definition['steps'] as $index=>$spec) $byId[((array)$spec)['operation_id']]=$index+1;
    foreach ($p['steps'] as $index=>$step) {
        $step=(array)$step;$oid=$step['operation_id'];$spec=(array)$definition['steps'][$index];
        $intent=(array)($step['intent']??[]);$request=(array)($intent['request']??$spec['request']??[]);
        $title=$request?growthOwnerOperationTitle($request,$intent['mode']??'',$intent['operation_action']??''):'Missing input';
        $html.='<li><div class="panel-heading"><h3>Step '.($index+1).' · '.growthOwnerEscape($title).'</h3>'.growthOwnerStateBadge($step['state']).'</div>'.
            '<p class="reference">'.growthOwnerEscape($oid).'</p>';
        if (!empty($spec['depends_on'])) {
            $html.='<p class="muted">Depends on: '.growthOwnerEscape(implode(', ',array_map(static fn($dep)=>isset($byId[$dep])?'Step '.$byId[$dep]:$dep,$spec['depends_on']))).'</p>';
        }
        if ($step['blocked_by']) {
            $html.=growthOwnerNotice('Waiting for confirmed receipt: '.implode(', ',array_map(static fn($dep)=>isset($byId[$dep])?'Step '.$byId[$dep]:$dep,$step['blocked_by']))).
                growthOwnerDetails('Blocked by',$step['blocked_by']);
        }
        if ($step['error']!==null) $html.=growthOwnerNotice(growthOwnerError(['error'=>$step['error']]),true).growthOwnerDetails('Resolution evidence',$step['error']);
        if ($intent) {
            if ($intent['receipt']!==null) $html.=growthOwnerReadable(['receipt'=>$intent['receipt']]);
            if (isset($intent['dependency_error'])) $html.=growthOwnerNotice('Plan dependency: '.growthOwnerError(['error'=>$intent['dependency_error']]),true);
            $html.='<p>'.growthOwnerLink('Open operation',growthOwnerRef($instance,$oid)).'</p>';
        }
        if ($step['state']==='input_required') {
            $html.='<p>'.growthOwnerEscape($spec['missing_input']??'Provide the missing request.').'</p>'.
                growthOwnerPostStart($route,$csrf,'plan_action').growthOwnerHidden(['action'=>'plan_supply','plan_id'=>$id,'revision'=>$p['revision'],'operation_id'=>$oid]).
                '<label>Exact typed preview request<textarea name="request" rows="6" required></textarea></label><label>Bindings JSON (optional)<textarea name="bindings" rows="2">[]</textarea></label><button>Supply input</button></form>';
        }
        $html.='</li>';
    }
    $html.='</ol></section><div class="operation-stack"><section class="operation-panel"><h2>Plan progress</h2>'.
        growthOwnerPlanProgress($p['completed_steps'],$p['total_steps']);
    if ($p['state']!=='completed') $html.=growthOwnerPostStart($route,$csrf,'plan_action').growthOwnerHidden(['action'=>'plan_continue','plan_id'=>$id,'revision'=>$p['revision']]).
        '<button>Continue plan</button><p class="muted">Prepares eligible steps; does not execute them.</p></form>';
    else $html.='<p class="muted">All steps have recorded commits. This does not confirm downstream delivery or payment.</p>';
    return $html.'</section><section class="operation-panel"><h2>Plan reference</h2>'.growthOwnerReference($config,$instance,$id,true).
        '</section></div></div>'.growthOwnerDetails('Plan definition and technical evidence',$p);
}

function growthOwnerPlanEditorSchema(array $schema): array {
    $properties=(array)$schema['properties'];
    $steps=$properties['steps'];$step=$steps['items'];$fields=(array)$step['properties'];
    $fields['operation_id']['owner_generated_reference']=true;
    $fields['operation_id']['owner_label']='Step reference';
    $fields['operation_id']['description']='Unique operation reference. Use the same value inside the typed request; later steps may depend on it.';
    $fields['request']['owner_label']='Typed preview request';
    $fields['request']['description']='Paste an existing Native, registry, transition or allocation preview. Use explicit null for an unresolved input and describe the decision below.';
    $fields['depends_on']['owner_label']='Earlier step references';
    $fields['depends_on']['description']='One earlier step reference per line. Each must have a confirmed receipt before this step can proceed.';
    $fields['missing_input']['owner_label']='Missing input or decision';
    $step['properties']=(object)$fields;
    $step['owner_plan_step']=true;
    $steps['items']=$step;
    $steps['owner_item_template']=(object)['operation_id'=>bin2hex(random_bytes(16)),'request'=>null];
    $properties['steps']=$steps;
    $schema['properties']=(object)$properties;
    return $schema;
}
