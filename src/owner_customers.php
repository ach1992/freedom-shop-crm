<?php
declare(strict_types=1);

// Presentation only. Customer identity, predicates, paging and retained facts
// remain owned by the registered customers/customer commands.
function growthOwnerCustomerReturn(array $route): array {
    $target=['view'=>'customers','command'=>'customers'];
    if (isset($route['return_context'])) $target['return_context']=$route['return_context'];
    elseif (isset($route['instance'])) $target['instance']=$route['instance'];
    return $target;
}
function growthOwnerCustomerReturnFields(array $route): array {
    return array_intersect_key($route,['return_context'=>true]);
}
function growthOwnerCustomerTarget(string $instance,int $id,string $section='profile',array $context=[],?int $limit=null): array {
    return ['view'=>'customers','command'=>'customer','instance'=>$instance,'customer_id'=>(string)$id,'section'=>$section]+
        ($limit!==null?['customer_limit'=>(string)$limit]:[])+growthOwnerCustomerReturnFields($context);
}
function growthOwnerCustomerValues(array $schema,?array $request,array $submitted): array {
    if (is_array($submitted['ws']??null)) return $submitted['ws'];
    if ($request!==null&&is_string($request['params']['query']??null)) {
        try {
            $values=growthOwnerFormValue($schema,growthOwnerConsoleObject($request['params']['query']));
            if (is_array($values)) return $values;
        } catch (Throwable) { /* The advanced exact request remains available. */ }
    }
    return [];
}
function growthOwnerCustomerScope(array $route,?array $request,array $submitted): ?string {
    $instance=array_key_exists('instance',$submitted)?$submitted['instance']:
        ($request!==null?($request['instance']??null):($route['instance']??null));
    return is_string($instance)&&$instance!==''?$instance:null;
}
function growthOwnerCustomerCohorts(): array {
    // Display suggestions, not an allowed-value list. Arbitrary exact values
    // and multi-valued filters remain editable through the same form schema.
    return [
        'current_paid_history'=>'Current · paid history',
        'current_no_paid_history'=>'Current · no paid history',
        'paid_recent_no_valid'=>'Recently paid · no valid local order',
        'repeat_lapsed_38_91'=>'Repeat lapsed · 38–91 days',
        'single_or_addon_lapsed_38_91'=>'Single / add-on lapsed · 38–91 days',
        'paid_lapsed_92_180'=>'Paid lapsed · 92–180 days',
        'paid_lapsed_181_plus'=>'Paid lapsed · 181+ days',
        'paid_unknown_recency'=>'Paid · unknown recency',
        'never_paid_abandoned30'=>'Never paid · abandoned (30 days)',
        'never_paid_legacy_failed30'=>'Never paid · legacy failed (30 days)',
        'never_paid_trial_delivered'=>'Never paid · public trial delivered',
        'never_paid_trial_marker'=>'Never paid · trial marker',
        'never_paid_signup30'=>'Never paid · signup (30 days)',
        'never_paid_other'=>'Never paid · other',
        'review_payment_or_service'=>'Review payment or service',
        'not_marketing_reachable'=>'Not marketing reachable',
        'staff_or_agent'=>'Staff or agent'
    ];
}
function growthOwnerCustomerRecencies(): array {
    return ['no_positive_history'=>'No positive history','unknown'=>'Unknown','0-37'=>'0–37 days','38-91'=>'38–91 days',
        '92-180'=>'92–180 days','181-365'=>'181–365 days','366-730'=>'366–730 days','731+'=>'731+ days'];
}
function growthOwnerCustomerLabelValue(mixed $value,array $labels=[]): string {
    return $value===null?growthOwnerDisplayValue(null):growthOwnerEscape($labels[(string)$value]??growthOwnerLabel((string)$value));
}
function growthOwnerCustomerListControl(string $key,string $label,array $schema,mixed $value,array $choices): string {
    if ($value!==null&&(!is_array($value)||isset($value['_exact_json'])||isset($value['lines'])&&!is_string($value['lines'])))
        return growthOwnerFormFields(growthApiObject([$key=>['owner_label'=>$label]+$schema]),'ws[filters]',[$key=>$value]);
    $lines=$value['lines']??'';
    $empty=$lines===''&&($value['_form_include']??null)==='1';
    $html='<div class="customer-list-filter" data-list-filter><label data-list-picker hidden>'.growthOwnerEscape($label).
        '<select data-list-choice><option value="" data-list-mode="all">All</option>';
    foreach ($choices as $choice=>$caption)
        $html.='<option value="'.growthOwnerEscape($choice).'">'.growthOwnerEscape($caption).'</option>';
    return $html.'<option value="" data-list-mode="custom">Multiple / exact values</option></select></label>'.
        '<div data-list-editor><label>'.growthOwnerEscape($label).' values<textarea name="ws[filters]['.growthOwnerEscape($key).'][lines]" rows="3" data-list-values>'.
        growthOwnerEscape($lines).'</textarea></label><small class="help">One exact value per line. Alternatives within this filter match any selected value.</small>'.
        '<label class="choice"><input type="checkbox" name="ws[filters]['.growthOwnerEscape($key).'][_form_include]" value="1" data-list-empty'.($empty?' checked':'').
        '> Match an explicitly empty list (no matches)</label></div></div>';
}
function growthOwnerCustomerLookup(array $config,array $principal,?string $selected,array $context=[],string $id=''): string {
    return '<section class="customer-panel customer-lookup"><h2>Find a customer</h2><p class="muted">Open an exact Native numeric customer ID in one source.</p>'.
        '<form method="get" action="owner.php" class="customer-lookup-form">'.growthOwnerHidden(['view'=>'customers','command'=>'customer','section'=>'profile']+growthOwnerCustomerReturnFields($context)).
        '<label>Instance'.growthOwnerInstanceSelect($config,$principal,$selected??array_key_first($principal['instances']),false,'Lookup instance').'</label>'.
        '<label>Customer ID<input type="text" inputmode="numeric" name="customer_id" required value="'.growthOwnerEscape($id).'" placeholder="Exact numeric ID"></label>'.
        '<button>'.growthOwnerIcon('customers').' Open profile</button></form></section>';
}
function growthOwnerCustomerFilterForm(array $config,array $principal,string $csrf,?array $request,array $submitted,?string $selected,bool $hasResults=false): string {
    $schema=growthApiQuerySchemas()['customers'];$properties=(array)$schema['properties'];
    $filterSchema=$properties['filters'];$filterFields=(array)$filterSchema['properties'];
    $values=growthOwnerCustomerValues($schema,$request,$submitted);
    $filters=$values['filters']??[];
    $target=['view'=>'customers','command'=>'customers'];
    $html='<section class="customer-panel customer-filters" id="customer-filters" tabindex="-1" aria-labelledby="customer-filter-heading"><div class="panel-heading"><h2 id="customer-filter-heading">Filters</h2>'.
        ($hasResults?'<a href="#customer-results">View records</a>':'').'</div><p class="muted">Combine criteria across fields. Results are scoped to each source.</p>'.
        str_replace('<form ','<form data-pending-form ',growthOwnerPostStart($target,$csrf,'run_workspace')).
        '<label>Instance scope'.growthOwnerInstanceSelect($config,$principal,$selected,true,'Instance scope').'</label>';
    if (!is_array($filters)||isset($filters['_exact_json'])) {
        $html.=growthOwnerFormFields(growthApiObject(['filters'=>$filterSchema]),'ws',['filters'=>$filters]);
    } else {
        $html.=growthOwnerCustomerListControl('cohorts','Cohort',$filterFields['cohorts'],$filters['cohorts']??null,growthOwnerCustomerCohorts()).
            growthOwnerCustomerListControl('paid_recencies','Paid recency',$filterFields['paid_recencies'],$filters['paid_recencies']??null,growthOwnerCustomerRecencies());
        $common=['locally_valid'=>'Locally valid subscription','marketing_enabled'=>'Marketing enabled (local flags)',
            'min_spend_toman'=>'Min spend (Toman)','max_spend_toman'=>'Max spend (Toman)'];
        $commonFields=[];
        foreach ($common as $key=>$label) $commonFields[$key]=['owner_label'=>$label,'owner_omit_label'=>'Any (no filter)']+$filterFields[$key];
        $html.=growthOwnerFormFields(growthApiObject($commonFields),'ws[filters]',$filters);
        $more=array_diff_key($filterFields,$commonFields,['cohorts'=>true,'paid_recencies'=>true]);
        foreach ($more as &$field) $field['owner_omit_label']='Any (no filter)';
        unset($field);
        $moreValues=array_intersect_key($filters,$more);
        foreach (['behaviors'=>'Subscription behavior','observed_paid_recencies'=>'Observed paid recency',
            'min_spend90_toman'=>'Min 90-day spend (Toman)','max_spend90_toman'=>'Max 90-day spend (Toman)',
            'min_wallet_toman'=>'Min recorded wallet (Toman)','has_unresolved'=>'Unresolved payment / service',
            'trial_delivered'=>'Public trial delivered','trial_offer_delivered'=>'Group trial delivered',
            'any_trial_delivered'=>'Any trial delivered','history_review'=>'History quality review','has_addons'=>'Has retained add-ons'] as $key=>$label)
            if (isset($more[$key])) $more[$key]=['owner_label'=>$label]+$more[$key];
        $html.='<details class="customer-more-filters"'.(growthOwnerFormHasInput($moreValues)?' open':'').'><summary>More filters</summary>'.
            growthOwnerFormFields(growthApiObject($more),'ws[filters]',$moreValues).'</details>';
        if (($filters['_form_include']??null)==='1') $html.=growthOwnerHidden(['ws[filters][_form_include]'=>'1']);
    }
    $sortFields=array_intersect_key($properties,['sort'=>true,'direction'=>true,'limit'=>true]);
    $sortFields['sort']=['owner_label'=>'Sort by']+$sortFields['sort'];
    $sortFields['limit']=['owner_label'=>'Records per source']+$sortFields['limit'];
    foreach ($sortFields as $key=>$field)
        if (!array_key_exists($key,$values)&&isset($field['default'])) $values[$key]=growthOwnerFormValue($field,$field['default']);
    // Applying a new search starts at the first page. Exact offsets remain
    // available in pagination and the advanced request.
    $html.=growthOwnerFormFields(growthApiObject($sortFields),'ws',$values);
    return $html.growthOwnerHidden(['form_complete'=>'1']).'<p class="help">Applying filters starts at the first page of each selected source.</p><div class="form-footer">'.
        '<button>Apply filters</button><a class="button-link secondary-link" href="'.growthOwnerEscape(growthOwnerHref($target+($selected!==null?['instance'=>$selected]:[]))).'">Clear</a>'.
        '<span class="overview-pending" data-pending-status role="status" hidden>Loading customer records…</span></div></form></section>';
}
function growthOwnerCustomerMarketing(array $row): string {
    $enabled=$row['marketing_enabled']??null;
    if (!is_bool($enabled)) return growthOwnerDisplayValue(null);
    return '<span class="state-pill '.($enabled?'success':'neutral').'">'.($enabled?'Enabled':'Disabled').'</span>'.
        '<small class="muted source-age">'.growthOwnerCustomerLabelValue($row['marketing_preference']??null).'</small>';
}
function growthOwnerCustomerLastPaid(array $row): string {
    if (($row['last_paid_days']??null)!==null) return growthOwnerFormatNumber($row['last_paid_days']);
    if (($row['paid_recency']??null)==='no_positive_history') return '<span class="muted">No positive history</span>';
    return growthOwnerDisplayValue(null);
}
function growthOwnerCustomerRowsTable(array $page,string $instance,array $context): string {
    if (!$page['rows']) return '<p class="muted">No matching customer records on this page.</p>';
    $html='<div class="table-wrap customer-table" tabindex="0" role="region" aria-label="Customer records"><table><thead><tr>'.
        '<th scope="col">Customer ID</th><th scope="col">Cohort</th><th scope="col">Last paid (days)</th><th scope="col">Subscriptions</th><th scope="col">Retained service net (Toman)</th><th scope="col">Marketing (local)</th></tr></thead><tbody>';
    foreach ($page['rows'] as $item) {
        $row=(array)$item;$id=$row['customer_id']??null;
        $html.='<tr><th scope="row">'.(is_int($id)&&$id>0?growthOwnerLink((string)$id,growthOwnerCustomerTarget($instance,$id,'profile',$context)):growthOwnerDisplayValue(null)).
            '</th><td>'.growthOwnerCustomerLabelValue($row['cohort']??null,growthOwnerCustomerCohorts()).'</td><td>'.growthOwnerCustomerLastPaid($row).
            '</td><td>'.growthOwnerFormatNumber($row['subscription_count']??null).'</td><td>'.growthOwnerFormatNumber($row['retained_positive_service_net_toman']??null).
            '</td><td>'.growthOwnerCustomerMarketing($row).'</td></tr>';
    }
    return $html.'</tbody></table></div>';
}
function growthOwnerCustomerExplorer(array $config,array $principal,array $route,string $csrf,?array $request,?array $result,array $submitted,?string $failure): string {
    $selected=growthOwnerCustomerScope($route,$request,$submitted);$context=$result===null?[]:growthOwnerCustomerReturnFields($route);
    // Put returned records ahead of the long filter form in the document
    // and narrow layout. Keep the desktop side-by-side grid and exact POST
    // continuation; same-page links work without JS or new source reads.
    $hasResults=$result!==null&&$failure===null;
    $filters=growthOwnerCustomerFilterForm($config,$principal,$csrf,$request,$submitted,$selected,$hasResults);
    $html='<div class="page-heading"><div><h1>Customers</h1><p class="muted">Find source-scoped customer records and inspect their retained evidence.</p></div></div>'.
        growthOwnerWorkspaceTabs($route,'Customers',growthOwnerWorkspaces()['customers'][2]).
        '<div class="customer-explorer-grid'.($hasResults?' has-results':'').'">'.growthOwnerCustomerLookup($config,$principal,$selected,$context).
        ($hasResults?'':$filters).
        '<section class="customer-panel customer-results" id="customer-results" tabindex="-1" aria-labelledby="customer-results-heading"><div class="panel-heading"><div><h2 id="customer-results-heading">Customer records</h2><p class="muted">Live source observations. Identities are not merged across instances.</p></div>'.
        ($hasResults?'<a class="button-link secondary-link" href="#customer-filters">Edit filters</a>':'').'</div>';
    if ($failure!==null) $html.=growthOwnerNotice($failure,true);
    if ($result===null) $html.='<p class="muted">Apply filters to load a customer list, or open an exact customer ID above.</p>';
    else {
        $html.=growthOwnerAppliedQuery($request,['filters','sort','direction','limit','offset'],$result);
        if (!($result['ok']??false)) $html.=growthOwnerNotice(isset($result['error'])?growthOwnerError($result):'Some sources could not return customer records. Inspect the source results below.',true);
        $instances=(array)($result['instances']??[]);
        if (!$instances) $html.='<p class="muted">No source results were returned.</p>';
        foreach ($instances as $id=>$item) {
            $row=(array)$item;$page=(array)($row['page']??[]);
            $html.='<div class="customer-source result-instance"><div class="panel-heading"><div><h3>'.growthOwnerEscape($row['name']??$id).' <small class="muted">'.growthOwnerEscape($id).'</small></h3>';
            if (isset($row['error'])) {$html.='</div></div>'.growthOwnerNotice(growthOwnerError($row),true).'</div>';continue;}
            $html.='<p class="muted">Source cutoff: '.growthOwnerDisplayValue($row['source_cutoff']??null,'source_cutoff').'</p></div>'.
                '<div class="customer-count"><strong>'.growthOwnerFormatNumber($row['matched']??null).'</strong><small>Matched accounts</small></div></div>';
            if (!is_array($page['rows']??null)) {$html.='<p class="muted">No customer page was returned.</p></div>';continue;}
            $html.='<p class="muted">Returned '.growthOwnerFormatNumber($page['returned']??count($page['rows'])).' · offset '.growthOwnerFormatNumber($page['offset']??null).
                ' · each page observes a new source snapshot.</p>'.growthOwnerCustomerRowsTable($page,(string)$id,$context).
                growthOwnerWorkspacePagination($route,$csrf,$request,$page,(string)$id).'</div>';
        }
    }
    $html.='</section>'.($hasResults?$filters:'').'</div>';
    return $html.growthOwnerCustomerAdvanced($config,$principal,$route,$csrf,$request,$result,$selected);
}
function growthOwnerCustomerMetric(string $label,?string $icon,mixed $value,string $description): string {
    return growthOwnerMetricCard($label,$icon,growthOwnerFormatNumber($value),null,$description);
}
function growthOwnerCustomerContext(array $row): string {
    $metrics=[
        'cohort'=>'Cohort','subscription_behavior'=>'Subscription behavior','valid_local_orders'=>'Valid local orders',
        'valid_paid_orders'=>'Active paid orders (incl. proxies)','valid_paid_proxy_orders'=>'Of which: legacy amount only',
        'valid_trial_orders'=>'Active trial orders','valid_unknown_orders'=>'Active orders of unknown type',
        'paid_expiring7_orders'=>'Paid orders expiring within 7 days',
        'last_paid_at'=>'Latest observed paid event','paid_recency'=>'Paid recency','observed_paid_recency'=>'Observed paid recency',
        'registered_at'=>'Registered','identity_known'=>'Known source identity','last_plan_id'=>'Last recorded plan ID',
        'last_server_id'=>'Last recorded server ID','expiring7_orders'=>'Local orders expiring within 7 days',
        'auto_on_orders'=>'Local orders with auto-renew on',
        'trial_delivered'=>'Public trial delivered','trial_offer_delivered'=>'Group trial delivered',
        'any_trial_delivered'=>'Any trial delivered'];
    $html='<section class="customer-panel"><h2>Customer context</h2><dl class="facts customer-facts">';
    foreach ($metrics as $key=>$label) {
        $value=$row[$key]??null;
        $shown=match($key) {
            'cohort'=>growthOwnerCustomerLabelValue($value,growthOwnerCustomerCohorts()),
            'paid_recency','observed_paid_recency'=>growthOwnerCustomerLabelValue($value,growthOwnerCustomerRecencies()),
            'subscription_behavior'=>growthOwnerCustomerLabelValue($value),
            default=>growthOwnerDisplayValue($value,$key)
        };
        $html.='<dt>'.growthOwnerEscape($label).'</dt><dd>'.$shown.'</dd>';
    }
    return $html.'<dt>Marketing preference (local)</dt><dd>'.growthOwnerCustomerMarketing($row).'</dd></dl>'.
        '<p class="chart-note muted">Local order state is not live provider entitlement. Marketing flags do not establish consent or delivery eligibility.</p></section>';
}
function growthOwnerCustomerMilestones(array $row,?array $historyTarget): string {
    $html='<section class="customer-panel"><h2>Recorded activity milestones</h2><p class="muted">Dates returned by this profile, not a complete event timeline.</p>';
    $dates=[];
    foreach (['registered_at'=>'Account registered','first_subscription_at'=>'First recorded subscription event',
        'last_subscription_at'=>'Latest recorded subscription event','last_buy_at'=>'Latest recorded purchase',
        'last_auto_at'=>'Latest recorded automatic renewal','last_paid_at'=>'Latest observed dated positive service event'] as $key=>$label)
        if (is_int($row[$key]??null)&&$row[$key]>0) $dates[]=[$row[$key],$label];
    usort($dates,static fn($a,$b)=>$b[0]<=>$a[0]);
    if (!$dates) $html.='<p class="muted">No dated milestones were returned.</p>';
    else {
        $html.='<ol class="customer-timeline">';
        foreach ($dates as [$date,$label])
            $html.='<li><strong>'.growthOwnerEscape($label).'</strong><small>'.growthOwnerDisplayValue($date,'source_cutoff').'</small></li>';
        $html.='</ol><p class="chart-note muted">Milestones may refer to the same event; missing dates are not inferred.</p>';
    }
    if ($historyTarget!==null) $html.='<p>'.growthOwnerLink('Open full retained history',$historyTarget).'</p>';
    return $html.'</section>';
}
function growthOwnerCustomerQuality(array $row): string {
    $html='<section class="customer-panel"><h2>History and evidence quality</h2><ul class="coverage-list">';
    foreach (['unknown_native_sales'=>'Unknown Native sales','unknown_event_dates'=>'Unknown event dates',
        'unknown_recent_plan_duration'=>'Unknown recent plan duration','unresolved_markers'=>'Unresolved payment / service markers'] as $key=>$label)
        $html.='<li><span>'.growthOwnerEscape($label).'</span><strong>'.growthOwnerFormatNumber($row[$key]??null).'</strong></li>';
    return $html.'</ul><p class="chart-note muted">Zero recorded exceptions is not a guarantee of complete lifetime history. Wallet balances are retained local balances, not additional service revenue.</p></section>';
}
function growthOwnerCustomerPeersPanel(mixed $peer,array $route): string {
    $peer=(array)$peer;$rows=(array)($peer['instances']??[]);
    $html='<section class="customer-panel"><h2>Same numeric ID in other sources</h2><p class="muted">Exact source UID matches only, never a merged person or shared balance.</p>';
    if (($peer['coverage_complete']??null)!==true) $html.='<p class="coverage-warning">Peer coverage is incomplete or unavailable.</p>';
    if (!$rows) return $html.'<p class="muted">No other source observations were returned.</p></section>';
    $html.='<ul class="source-list">';
    foreach ($rows as $id=>$item) {
        $p=(array)$item;$state=$p['status']??'unavailable';
        $html.='<li><strong>'.growthOwnerEscape($id).'</strong> · '.growthOwnerCustomerLabelValue($state);
        if ($state==='matched'&&is_int($p['customer_id']??null)&&$p['customer_id']>0)
            $html.=' · '.growthOwnerLink('Open matched account',growthOwnerCustomerTarget((string)$id,$p['customer_id'],'profile',$route));
        if (isset($p['source_cutoff'])) $html.='<small class="source-age muted">Cutoff: '.growthOwnerDisplayValue($p['source_cutoff'],'source_cutoff').'</small>';
        if (isset($p['error'])) $html.='<small class="source-age">'.growthOwnerEscape(growthOwnerError($p)).'</small>';
        $html.='</li>';
    }
    return $html.'</ul></section>';
}
function growthOwnerCustomerSectionDefinition(string $section): array {
    return match($section) {
        'history'=>['Retained service history','Positive retained service evidence, after recorded refunds. Not complete lifetime revenue or provider consumption.',
            ['request_at'=>'Observed date (UTC)','route'=>'Service route','net_toman'=>'Net (Toman)','source_kind'=>'Evidence source','current_owner_matches'=>'Current owner match','retained_quantity'=>'Retained quantity']],
        'orders'=>['Local subscription orders','Stored local records; validity, expiry and auto-renew flags do not establish live provider entitlement.',
            ['order_id'=>'Order ID','coverage_type'=>'Subscription type','locally_valid'=>'Local validity','current_plan_title'=>'Current catalogue plan','expire_date'=>'Stored expiry (UTC)','auto_renew'=>'Auto-renew','stored_amount_toman'=>'Stored amount (Toman)']],
        'payments'=>['Payment records','Invoice and attempt observations are not paid proof. One invoice may have multiple retained attempts.',
            ['pay_row_id'=>'Payment row','request_date'=>'Requested (UTC)','requested_toman'=>'Requested (Toman)','purpose'=>'Purpose','invoice_state'=>'Invoice state','payment_observation'=>'Payment observation']],
        'operations'=>['Native service operations','Native operation stage and debit/refund evidence, not the CRM durable-operation journal.',
            ['operation_id'=>'Native operation ID','kind'=>'Kind','stage'=>'Stage','quoted_toman'=>'Quote (Toman)','origin'=>'Origin','updated_at'=>'Updated (source time)','debit_evidence'=>'Debit evidence','refund_evidence'=>'Refund evidence']],
        'campaigns'=>['Retained campaign delivery','Delivery and ACK observations are not read receipts or complete exposure history.',
            ['broadcast_id'=>'Broadcast ID','delivery_purpose'=>'Purpose','delivery_state'=>'Delivery state','occurrence_at'=>'Occurrence (UTC)','ack_at'=>'ACK (UTC)','retained_attributed_operation_count'=>'Attributed operations']],
        'attributions'=>['Retained attributions','Recorded attribution links do not prove causal impact or incremental purchases.',
            ['broadcast_id'=>'Broadcast ID','operation_id'=>'Native operation ID','touch_at'=>'Touch (UTC)','admitted_at'=>'Admitted (UTC)','operation_stage'=>'Operation stage']],
        'wallet'=>['Wallet entries','Retained wallet movements are not additional service revenue.',
            ['entry_id'=>'Entry ID','source_kind'=>'Source','delta_toman'=>'Change (Toman)','balance_before'=>'Before (Toman)','balance_after'=>'After (Toman)','created_at'=>'Recorded (source time)']],
        'promotions'=>['Promotion redemptions','Retained redemption records, not current eligibility or offer authorization.',
            ['redemption_id'=>'Redemption ID','rule_id'=>'Rule ID','state'=>'State','held_at'=>'Held (source time)','consumed_at'=>'Consumed (source time)','released_at'=>'Released (source time)','restored_at'=>'Restored (source time)']],
        default=>throw new RuntimeException('customer_invalid_section')
    };
}
function growthOwnerCustomerCell(string $key,mixed $value): string {
    if ($value===null) return growthOwnerDisplayValue(null);
    if (in_array($key,['request_at','request_date','expire_date','occurrence_at','ack_at','touch_at','admitted_at'],true)) {
        if ($key==='expire_date'&&$value===0) return 'No stored time limit (0)';
        if (is_int($value)&&$value>0) return growthOwnerDisplayValue($value,'source_cutoff');
        return growthOwnerDisplayValue($value);
    }
    if ($key==='coverage_type') return growthOwnerCustomerLabelValue($value,[
        'legacy_amount_proxy'=>'Likely paid (stored amount only)','group_trial'=>'Group trial','public_trial'=>'Public trial']);
    if ($key==='locally_valid'&&in_array($value,[0,1],true))
        return '<span class="state-pill '.($value===1?'success':'neutral').'">'.($value===1?'Valid locally':'Not valid locally').'</span>';
    if ($key==='current_owner_matches'&&in_array($value,[0,1],true)) return $value===1?'Matches':'Does not match';
    if (str_ends_with($key,'_toman')||in_array($key,['balance_before','balance_after','retained_quantity','retained_attributed_operation_count'],true))
        return growthOwnerFormatNumber($value);
    if (in_array($key,['route','source_kind','stage','origin','purpose','invoice_state','payment_observation','delivery_purpose','delivery_state','operation_stage','debit_evidence','refund_evidence','state','auto_renew'],true))
        return growthOwnerCustomerLabelValue($value);
    return growthOwnerDisplayValue($value,$key);
}
// Original proof is distinct from observed stages. Preserve every unknown.
function growthOwnerCustomerNativeSummary(string $section,array $row): string {
    if (($row['native_evidence_support']??null)!=='supported') return '';
    $lines=[];
    if ($section==='orders') {
        $consent=$row['native_auto_renew']??null;
        $lines[]='Consent: '.($consent===1?'Enabled':($consent===0?'Disabled':'Unknown'));
        $since=$row['native_consent_since_us']??null;
        if (is_int($since)) $lines[]=(($row['native_consent_start_known']??null)===1?'Enabled at ':'Observed since ').gmdate('Y-m-d H:i:s',intdiv($since,1000000)).' UTC';
    } elseif ($section==='payments') {
        foreach (['native_event_verified'=>'Verified payment','native_event_credited'=>'Wallet credit'] as $key=>$label) {
            $flag=$row[$key]??null;
            $lines[]=$label.': '.($flag===1?'Yes':($flag===0?'No':'Unknown'));
        }
        if (is_string($row['native_payment_method']??null)) {
            $network=$row['native_payment_network']??null;
            $lines[]='Original method: '.$row['native_payment_method'].' · '.($network??(($row['native_payment_network_known']??null)===1?'No network':'Network unknown'));
        }
    } elseif ($section==='operations') {
        foreach (['native_current_completed'=>'Full completion','native_current_partial_retained'=>'Partial retained','native_current_refunded'=>'Refunded'] as $key=>$label) {
            $flag=$row[$key]??null;
            $lines[]=$label.': '.($flag===1?'Yes':($flag===0?'No':'Unknown'));
        }
        if (is_int($row['native_successful_at_us']??null))
            $lines[]='Completed at '.gmdate('Y-m-d H:i:s',intdiv($row['native_successful_at_us'],1000000)).' UTC';
        if (is_int($row['native_retained_toman']??null))
            $lines[]='Verified retained: '.$row['native_retained_toman'].' Toman';
        if (($row['native_reward_support']??null)==='supported') {
            $lines[]='Service reward: '.growthOwnerLabel($row['native_reward_state']??'unknown');
            foreach (['native_reward_maximum_toman'=>'Original maximum','native_reward_earned_toman'=>'Earned','native_reward_credited_toman'=>'Credited'] as $field=>$label)
                if (is_int($row[$field]??null)&&($row['native_reward_state']??null)!=='not_offered')
                    $lines[]=$label.': '.$row[$field].' Toman';
        }
    }
    if (!$lines) return '';
    return '<div class="native-evidence-summary">'.implode('',array_map(static fn(string $line): string=>'<div>'.growthOwnerEscape($line).'</div>',$lines)).'</div>';
}
function growthOwnerCustomerSection(array $source,string $section,array $route,string $csrf,?array $request,string $instance): string {
    [$title,$description,$columns]=growthOwnerCustomerSectionDefinition($section);
    $page=(array)($source['page']??[]);
    $html='<section class="customer-panel"><h2>'.growthOwnerEscape($title).'</h2><p class="muted">'.growthOwnerEscape($description).'</p>';
    if (($source['section_status']??null)!=='observed_retained'||!is_array($page['rows']??null))
        return $html.'<p class="muted">This section is unavailable: '.growthOwnerCustomerLabelValue($source['section_status']??null).'.</p></section>';
    if (isset($source['source'])) {
        $meta=(array)$source['source'];
        $html.='<p class="muted">Source timestamp zone: '.growthOwnerDisplayValue($meta['session_time_zone']??null).'</p>';
    }
    if (isset($source['native_evidence_support'])) {
        $note=$source['native_evidence_support']==='supported'?
            'Original Native evidence is evaluated separately from recorded states. Unknown does not mean no.':
            'This Native source does not provide the newer evidence contract. Recorded facts remain available.';
        $html.='<p class="muted">'.growthOwnerEscape($note).'</p>';
    }
    if (isset($source['native_reward_support'])) $html.='<p class="muted">Service reward evidence: '.growthOwnerCustomerLabelValue($source['native_reward_support']).'. Quoted maximum, earned reward and credited Wallet value are separate.</p>';
    $html.='<p class="muted">Returned '.growthOwnerFormatNumber($page['returned']??count($page['rows'])).' · offset '.growthOwnerFormatNumber($page['offset']??null).'</p>';
    if (!$page['rows']) $html.='<p class="muted">No retained records on this page.</p>';
    else {
        $html.='<div class="table-wrap customer-table customer-history-table" tabindex="0" role="region" aria-label="'.growthOwnerEscape($title).'"><table><thead><tr>';
        foreach ($columns as $label) $html.='<th scope="col">'.growthOwnerEscape($label).'</th>';
        $html.='<th scope="col">Details</th></tr></thead><tbody>';
        foreach ($page['rows'] as $item) {
            $row=(array)$item;$html.='<tr>';
            foreach ($columns as $key=>$label) $html.='<td>'.growthOwnerCustomerCell($key,$row[$key]??null).'</td>';
            $html.='<td>'.growthOwnerCustomerNativeSummary($section,$row).'<details><summary>View evidence</summary>'.growthOwnerFacts(array_diff_key($row,$columns)).'</details></td></tr>';
        }
        $html.='</tbody></table></div>';
    }
    return $html.growthOwnerWorkspacePagination($route,$csrf,$request,$page,$instance).'</section>';
}
function growthOwnerCustomerAdvanced(array $config,array $principal,array $route,string $csrf,?array $request,?array $result,?string $selected): string {
    $command=growthOwnerWorkspaceCommand($route);
    $advanced=$request??['command'=>$command,'method'=>'GET','instance'=>$selected,'params'=>[],'body'=>null];
    return ($result===null?'':growthOwnerDetails('Response JSON',$result)).
        '<details class="advanced-request"><summary>Advanced request</summary><p class="muted">Exact registered contract using the same Owner session and dispatcher.</p>'.
        growthOwnerConsoleForm($config,$principal,['view'=>'catalog','command'=>$command],$csrf,$advanced,growthApiQuerySchemas()[$command]).'</details>';
}
function growthOwnerCustomerProfile(array $config,array $principal,array $route,string $csrf,?array $request,?array $result,array $submitted,?string $failure): string {
    $selected=growthOwnerCustomerScope($route,$request,$submitted);
    $query=(array)($result['query']??[]);
    $id=$query['customer_id']??null;
    $section=$query['section']??'profile';
    $sources=(array)($result['instances']??[]);
    $source=$selected!==null?(array)($sources[$selected]??[]):[];
    $row=(array)($source['customer']??[]);
    $html='<p class="customer-back">'.growthOwnerLink('← Back to customers',growthOwnerCustomerReturn($route)).'</p>';
    if (!$row||!is_int($id)||$id<=0||$selected===null) {
        $raw=$submitted['ws']['customer_id']??$route['customer_id']??$id??'';
        if (!is_scalar($raw)) $raw='';
        $html.='<div class="page-heading"><div><h1>Customer 360</h1><p class="muted">Find a source-scoped account by exact numeric ID.</p></div></div>';
        if ($failure!==null) $html.=growthOwnerNotice($failure,true);
        elseif (isset($source['error'])) $html.=growthOwnerNotice(growthOwnerError($source),true);
        elseif ($result!==null&&!($result['ok']??false)) $html.=growthOwnerNotice(growthOwnerError($result),true);
        elseif (($source['found']??null)===false) $html.='<section class="customer-panel"><h2>Customer not found</h2><p>No account was returned for this ID in '.growthOwnerEscape($source['name']??$selected).'.</p><p class="muted">Source cutoff: '.growthOwnerDisplayValue($source['source_cutoff']??null,'source_cutoff').'</p></section>';
        $html.=growthOwnerCustomerLookup($config,$principal,$selected,$route,(string)$raw);
        // Preserve the existing complete guided lookup for direct requests and
        // invalid typed form repair, including section/limit/offset.
        $html.=growthOwnerWorkspaceForm($config,$principal,$route,$csrf,$request,$submitted,true);
        return $html.($result===null?'':growthOwnerDetails('Response JSON',$result));
    }
    $html.='<div class="page-heading customer-profile-heading"><div><h1>Customer #'.growthOwnerEscape($id).'</h1><p class="muted">'.growthOwnerEscape($source['name']??$selected).' · '.growthOwnerEscape($selected).
        ' · Source cutoff: '.growthOwnerDisplayValue($source['source_cutoff']??null,'source_cutoff').'</p></div><div class="customer-profile-state"><small class="muted">Marketing (local)</small>'.growthOwnerCustomerMarketing($row).'</div></div>';
    $html.='<div class="overview-kpis customer-kpis">'.
        growthOwnerCustomerMetric('Retained service net','wallet',$row['retained_positive_service_net_toman']??null,'Toman · retained history, not lifetime revenue').
        growthOwnerCustomerMetric('Subscriptions','customers',$row['subscription_count']??null,'Retained subscription events').
        growthOwnerCustomerMetric('Recorded wallet','wallet',$row['wallet_toman']??null,'Toman · local recorded balance').
        growthOwnerMetricCard('Last paid','history',growthOwnerCustomerLastPaid($row).(isset($row['last_paid_days'])?' <span class="customer-unit">days</span>':''),null,'Completed days · unknown if history dates are incomplete').'</div>';
    $limit=is_int($query['limit']??null)?$query['limit']:null;
    $sections=array_intersect(GROWTH_CUSTOMER_SECTIONS,(array)($source['available_sections']??[]));
    $html.='<div class="workspace-tabs customer-section-tabs" aria-label="Customer sections">';
    foreach (['profile',...$sections] as $name)
        $html.='<a'.($section===$name?' aria-current="page"':'').' href="'.growthOwnerEscape(growthOwnerHref(growthOwnerCustomerTarget($selected,$id,$name,$route,$limit))).'">'.growthOwnerEscape(growthOwnerLabel($name)).'</a>';
    $html.='</div>';
    if ($section==='profile') {
        $html.='<div class="customer-profile-grid">'.growthOwnerCustomerContext($row).growthOwnerCustomerMilestones($row,in_array('history',$sections,true)?growthOwnerCustomerTarget($selected,$id,'history',$route,$limit):null).'</div>'.
            '<div class="customer-profile-grid">'.growthOwnerCustomerQuality($row).growthOwnerCustomerPeersPanel($result['peer_identity']??null,$route).'</div>';
    } elseif (in_array($section,GROWTH_CUSTOMER_SECTIONS,true)) {
        $target=growthOwnerCustomerTarget($selected,$id,$section,$route,$limit);
        $html.=growthOwnerCustomerSection($source,$section,$target,$csrf,$request,$selected);
    }
    return $html.growthOwnerCustomerAdvanced($config,$principal,$route,$csrf,$request,$result,$selected);
}
function growthOwnerCustomers(array $config,array $principal,array $route,string $csrf,?array $request,?array $result,array $submitted): string {
    $command=growthOwnerWorkspaceCommand($route);$failure=null;
    if ($request!==null&&($request['command']??null)!==$command)
        return growthOwnerWorkspaceForm($config,$principal,$route,$csrf,$request,$submitted,false).growthOwnerWorkspaceResult($route,$csrf,$request,$result,$config,$principal);
    if ($request===null&&$result===null&&!$submitted) {
        try {
            if ($command==='customer'&&isset($route['customer_id'],$route['instance'])) {
                $q=['customer_id'=>growthUInt($route['customer_id']),'section'=>$route['section']??'profile'];
                if (isset($route['customer_limit'])) $q['limit']=growthUInt($route['customer_limit']);
                $request=growthOwnerConsoleRequest(['command'=>$command,'instance'=>$route['instance'],'query'=>(object)$q]);
            }
            if ($request!==null) $result=growthOwnerConsoleRun($config,$principal,$request)['body'];
        } catch (Throwable $e) {
            $failure=$e instanceof GrowthDispatchFailure?$e->getMessage():growthError($e,'owner_customer')['code'];
        }
    }
    return $command==='customers'?growthOwnerCustomerExplorer($config,$principal,$route,$csrf,$request,$result,$submitted,$failure):
        growthOwnerCustomerProfile($config,$principal,$route,$csrf,$request,$result,$submitted,$failure);
}
