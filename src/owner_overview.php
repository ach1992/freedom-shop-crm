<?php
declare(strict_types=1);

// Owner-only projection of registered snapshot commands. Do not mutate
// dispatcher payloads, assume complete source evidence, or infer eligibility.
function growthOwnerOverviewRead(array $config,array $principal,string $command,?string $instance): array {
    try {
        $request=growthOwnerConsoleRequest(['command'=>$command,'instance'=>$instance]);
        return [growthOwnerConsoleRun($config,$principal,$request)['body'],null];
    } catch (Throwable $e) {
        return [null,$e instanceof GrowthDispatchFailure?$e->getMessage():growthError($e,'owner_overview')['code']];
    }
}
function growthOwnerOverviewRows(?array $result): array {
    return array_map(static fn($row)=>(array)$row,(array)($result['instances']??[]));
}
function growthOwnerOverviewNumber(mixed $value): ?int {
    try {return growthUInt($value);}
    catch (Throwable) {return null;}
}
function growthOwnerOverviewTime(mixed $value): string {
    return growthOwnerDisplayValue($value,'source_cutoff');
}
function growthOwnerOverviewTotals(array $row): array {
    return (array)(((array)($row['lifecycle']??[]))['totals']??[]);
}
function growthOwnerOverviewMetric(array $row,array $keys): int|string|null {
    $totals=growthOwnerOverviewTotals($row);
    $sum=0;
    foreach ($keys as $key) {
        $value=growthOwnerOverviewNumber($totals[$key]??null);
        if ($value===null) return null;
        $sum=growthPurchaseAddExact($sum,$value);
    }
    return $sum;
}
// Only combine snapshots with the current definition. Report a known subtotal
// and its source count separately from a complete selected-scope total.
function growthOwnerOverviewAggregate(array $rows,callable $value): array {
    $sum=0;$known=0;
    foreach ($rows as $row) {
        if (($row['snapshot_semantics_current']??null)!==true) continue;
        $n=$value($row);
        if ($n===null) continue;
        $sum=growthPurchaseAddExact($sum,$n);++$known;
    }
    return [$known?$sum:null,$known];
}
function growthOwnerOverviewKpi(string $label,?string $icon,array $aggregate,int $expected,string $description): string {
    [$value,$known]=$aggregate;
    $partial=$known<$expected;
    $caption=$value===null?'No comparable retained evidence':($partial?'Known subtotal · ':'').$known.' of '.$expected.' sources';
    return growthOwnerMetricCard($label,$icon,growthOwnerFormatNumber($value),$caption,$description,$partial);
}
function growthOwnerOverviewFreshness(array $row): string {
    $state=(string)($row['freshness']??'unverified');
    $label=match($state) {
        'within_configured_interval'=>'Within configured interval','age_reported'=>'Age reported',
        'last_good_previous_semantics'=>'Last good · previous definition',
        'source_clock_ahead'=>'Source clock ahead',
        'last_good_after_failed'=>'Last good · failed attempt',
        'last_good_after_interrupted'=>'Last good · interrupted attempt',
        'last_good_after_running'=>'Last good · attempt running',
        default=>growthOwnerLabel($state)
    };
    $tone=match(true) {
        $state==='within_configured_interval'=>'success',
        in_array($state,['stale','source_clock_ahead','unverified','unavailable'],true)||str_starts_with($state,'last_good_')=>'attention',
        default=>'neutral'
    };
    return '<span class="state-pill '.$tone.'">'.growthOwnerEscape($label).'</span>';
}
function growthOwnerOverviewSourceSummary(array $rows): string {
    if (!$rows) return '';
    $html='<div class="overview-source-summary" aria-label="Retained source freshness">';
    foreach ($rows as $id=>$row) {
        $html.='<div><span>'.growthOwnerEscape($row['name']??$id).'</span>'.growthOwnerOverviewFreshness($row).
            '<small class="muted">Source cutoff: '.growthOwnerOverviewTime($row['source_cutoff']??null).'</small></div>';
    }
    return $html.'</div>';
}
function growthOwnerOverviewResultNotice(?array $result,?string $failure=null): string {
    if ($failure!==null) return growthOwnerNotice($failure,true);
    if ($result===null) return '';
    if (($result['ok']??false)===true) return '';
    if (isset($result['error'])) return growthOwnerNotice(growthOwnerError($result),true);
    return growthOwnerNotice('Some requested source results are unavailable or the action did not complete. Inspect each source below.',true);
}
function growthOwnerOverviewSourceName(string|int $key,array $row): string {
    return '<strong>'.growthOwnerEscape($row['name']??$key).'</strong><small class="reference">'.growthOwnerEscape($key).'</small>';
}
function growthOwnerOverviewHealth(array $rows,string $command,bool $expanded=false): string {
    if (!$rows) return '<p class="muted">No source status was returned for this request.</p>';
    $review=in_array($command,['review','review_status'],true);
    $maintenance=in_array($command,['refresh','review'],true);
    $statusCommand=$review?'review_status':'status';
    $html='<div class="table-wrap overview-table overview-health-table" tabindex="0" role="region" aria-label="Source evidence table"><table><thead><tr><th scope="col">Instance</th><th scope="col">Retained evidence</th><th scope="col">Source cutoff</th>'.
        '<th scope="col">Last attempt</th>'.($expanded?'<th scope="col">Last successful publication</th>':'').($maintenance?'<th scope="col">Action result</th>':'').
        '<th scope="col">Details</th></tr></thead><tbody>';
    foreach ($rows as $key=>$row) {
        $attempt=(string)($row['last_attempt']??'unavailable');
        $html.='<tr><th scope="row">'.growthOwnerOverviewSourceName($key,$row).'</th><td>'.growthOwnerOverviewFreshness($row).
            (is_int($row['age_seconds']??null)?'<small class="muted source-age">'.growthOwnerEscape($row['age_seconds']).' s source age</small>':'').
            '</td><td>'.growthOwnerOverviewTime($row['source_cutoff']??null).'</td><td>'.growthOwnerStateBadge($attempt).
            (isset($row['attempt_finished'])?'<small class="source-age">'.growthOwnerOverviewTime($row['attempt_finished']).'</small>':'').
            '</td>';
        if ($expanded) {
            $cadence=(array)($row['cadence']??[]);
            $html.='<td>'.growthOwnerOverviewTime($row['last_success_at']??null).
                (isset($cadence['next_planned_at'])?'<small class="source-age muted">Next planned: '.growthOwnerOverviewTime($cadence['next_planned_at']).' · scheduler not verified</small>':'').'</td>';
        }
        if ($maintenance) $html.='<td>'.growthOwnerStateBadge((string)($row[$command]??'unavailable')).'</td>';
        $html.='<td>'.($expanded?'<details><summary>Source details</summary>'.growthOwnerReadable(array_diff_key($row,['review_report'=>true,'segments'=>true,'lifecycle'=>true])).'</details>':
            growthOwnerLink('Inspect',['view'=>'overview','command'=>$statusCommand,'instance'=>(string)$key])).'</td></tr>';
        $notes=[];
        foreach (['error','refresh_error','review_error','review_config_error'] as $field)
            if (isset($row[$field])) $notes[]=growthOwnerError(['error'=>$row[$field]]);
        if (($row['previous_source_result_retained']??false)===true) $notes[]='A previous source result is retained but is not current for this instance.';
        if (($row['snapshot_semantics_current']??null)===false) $notes[]='Retained data uses a previous snapshot definition.';
        if (($row['review_window_matches_config']??null)===false) $notes[]='Retained review window differs from the configured window.';
        if ($notes) $html.='<tr><td colspan="'.(5+(int)$expanded+(int)$maintenance).'"><div class="source-exception">'.growthOwnerEscape(implode(' · ',array_unique($notes))).'</div></td></tr>';
    }
    return $html.'</tbody></table></div>';
}
function growthOwnerOverviewBar(int|string|null $value,int|string $max): string {
    if ($value===null) return '<span class="bar-unavailable">No comparable value</span>';
    // The scale is visual only. Every exact integer is rendered as text.
    $width=$max==0?0:100*((float)$value/(float)$max);
    return '<svg class="overview-bar" viewBox="0 0 100 8" preserveAspectRatio="none" aria-hidden="true" focusable="false"><rect class="bar-track" width="100" height="8" rx="1"/><rect class="bar-fill" width="'.
        growthOwnerEscape(sprintf('%.6F',$width)).'" height="8" rx="1"/></svg>';
}
function growthOwnerOverviewSales(array $rows,?string $selected): string {
    $routes=['buy_sales30'=>'Purchase','renew_sales30'=>'Renewal','addon_sales30'=>'Add-on'];
    $max=0;$known=0;
    foreach ($rows as $row) {
        if (($row['snapshot_semantics_current']??null)!==true) continue;
        foreach ($routes as $key=>$label) {
            $n=growthOwnerOverviewNumber(growthOwnerOverviewTotals($row)[$key]??null);
            if ($n!==null) {$max=max($max,$n);++$known;}
        }
    }
    $html='<section class="overview-panel sales-panel"><div class="panel-heading"><div><h2>Retained service net by route</h2><p class="muted">Last 30 days per source cutoff · Toman</p></div>'.
        growthOwnerLink('Explore reports',array_filter(['view'=>'analytics','instance'=>$selected],static fn($v)=>$v!==null)).'</div>';
    if (!$rows) return $html.'<p class="muted">No retained evidence to compare.</p></section>';
    $series=[];$groups=[];
    foreach ($routes as $key=>$label) $groups[$key]=[$label,[]];
    // Only put sources sharing the same snapshot cutoff on a common
    // categorical comparison. Other cutoffs retain the per-source exact bars.
    $cutoff=null;$aligned=true;
    foreach ($rows as $id=>$row) {
        if (($row['snapshot_semantics_current']??null)!==true) continue;
        $end=$row['source_cutoff']??null;
        if (!is_int($end)||($cutoff!==null&&$end!==$cutoff)) {$aligned=false;break;}
        $cutoff=$end;$series[]=($row['name']??$id).' ('.$id.')';
        foreach ($routes as $key=>$label) $groups[$key][1][]=growthOwnerOverviewNumber(growthOwnerOverviewTotals($row)[$key]??null);
    }
    if ($aligned&&$series) $html.=growthOwnerChartColumns('Retained service net by route · Toman',$series,array_values($groups),
        'Comparable retained 30-day snapshot values; common cutoff '.gmdate('Y-m-d H:i:s',$cutoff).' UTC.');
    $html.='<p class="chart-scale muted">'.($known===0?'No comparable returned values.':($max===0?'All comparable returned values are zero.':'Common scale: 0 to '.growthOwnerFormatNumber($max).' Toman for comparable returned values.')).'</p>';
    foreach ($routes as $key=>$label) {
        $html.='<div class="route-group"><h3>'.growthOwnerEscape($label).'</h3>';
        foreach ($rows as $id=>$row) {
            $value=growthOwnerOverviewNumber(growthOwnerOverviewTotals($row)[$key]??null);
            $comparable=($row['snapshot_semantics_current']??null)===true;
            $html.='<div class="overview-bar-row"><span class="bar-label">'.growthOwnerEscape($row['name']??$id).'<small class="muted">'.growthOwnerEscape($id).'</small></span>'.
                growthOwnerOverviewBar($comparable?$value:null,$max).'<strong>'.growthOwnerFormatNumber($value).(!$comparable&&$value!==null?'<small class="muted">Previous / unverified definition</small>':'').'</strong></div>';
        }
        $html.='</div>';
    }
    return $html.'<p class="chart-note muted">Retained dated positive service evidence after recorded refunds; not complete accounting revenue, external cash or profit. Source windows may end at different cutoffs. See Instance health for the actual cutoffs.</p></section>';
}
function growthOwnerOverviewSegmentLabels(): array {
    return ['repeat_lapsed_38_91_proxy'=>'Lapsed repeat (38–91 day proxy)','expiring_7'=>'Any order expiring in 7 days with paid history',
        'abandoned_first_buy_30'=>'Abandoned first buy (30 days)','older_paid_lapsed_over91'=>'Older paid lapsed (over 91 days)',
        'new_never_paid_3_30'=>'Never paid, registered 3–30 days ago','active_paid'=>'Active order with paid history',
        'active_volume_buyers_90'=>'Active volume buyers (90 days)','active_time_buyers_90'=>'Active time buyers (90 days)',
        'verified_trial_no_purchase'=>'Verified trial, no purchase'];
}
function growthOwnerOverviewSignals(?array $result,?string $failure,int $expected,?string $selected): string {
    $rows=growthOwnerOverviewRows($result);$items=[];$max=0;
    foreach (array_slice(growthOwnerOverviewSegmentLabels(),0,4,true) as $key=>$label) {
        $aggregate=growthOwnerOverviewAggregate($rows,static fn($row)=>growthOwnerOverviewNumber(((array)(((array)($row['segments']??[]))[$key]??[]))['matched']??null));
        [$value,$known]=$aggregate;
        if ($value!==null&&growthDecisionCompareExact($value,$max)>0) $max=$value;
        $items[]=[$label,$value,$known];
    }
    $html='<section class="overview-panel signal-panel"><div class="panel-heading"><div><h2>Review opportunities</h2><p class="muted">Stored Native preview counts</p></div>'.
        growthOwnerLink('View all',array_filter(['view'=>'overview','command'=>'segments','instance'=>$selected],static fn($v)=>$v!==null)).'</div>'.
        growthOwnerOverviewResultNotice($result,$failure);
    if (!$rows) return $html.'<p class="muted">No retained audience counts are available.</p></section>';
    foreach ($items as [$label,$value,$known]) {
        $html.='<div class="signal-row"><div><strong>'.growthOwnerEscape($label).'</strong><small class="'.($known<$expected?'coverage-warning':'muted').'">'.
            growthOwnerEscape($value===null?'No comparable retained evidence':($known<$expected?'Known subtotal · ':'').$known.' of '.$expected.' sources').'</small></div><strong>'.growthOwnerFormatNumber($value).'</strong>'.
            growthOwnerOverviewBar($value,$max).'</div>';
    }
    $html.='<p class="chart-note muted">Counts can overlap. Local preview flags are not consent, send eligibility or unique people.</p><details><summary>Preview source cutoffs and exact evidence</summary><ul class="source-list">';
    foreach ($rows as $key=>$row) $html.='<li>'.growthOwnerOverviewSourceName($key,$row).' · '.growthOwnerOverviewTime($row['source_cutoff']??null).' · '.growthOwnerOverviewFreshness($row).'</li>';
    return $html.'</ul>'.growthOwnerDetails('Audience response JSON',$result).'</details></section>';
}
function growthOwnerOverviewTrend(array $config,array $principal,array $route,?string $selected): string {
    $raw=$route['trend_days']??null;
    $html='<section class="overview-panel overview-trend"><div class="panel-heading"><div><h2>Daily retained service net</h2><p class="muted">Live retained evidence · selected complete UTC days · separate from the stored snapshots above.</p></div>'.
        growthOwnerLink('Open report builder',array_filter(['view'=>'analytics','preset'=>'daily_net','instance'=>$selected],static fn($v)=>$v!==null)).'</div>';
    $html.='<form method="get" action="owner.php" class="overview-scope" data-pending-form>'.
        growthOwnerHidden(array_filter(['view'=>'overview','command'=>'lifecycle','instance'=>$selected],static fn($v)=>$v!==null)).
        '<label>Complete UTC days<select name="trend_days">';
    foreach ([7,30,60,90] as $d) $html.='<option value="'.$d.'"'.((string)$d===($raw??'30')?' selected':'').'>'.$d.' days</option>';
    $html.='</select></label><button class="secondary">Load trend</button><span data-pending-status role="status" hidden>Loading source observations…</span></form>';
    if ($raw===null) return $html.'<p class="muted">Load a dated trend to compare authorized sources without refreshing or changing stored snapshots.</p></section>';
    if (!in_array($raw,['7','30','60','90'],true)) return $html.growthOwnerNotice('Choose an offered trend window, or use the report builder for custom dates.',true).'</section>';
    $days=(int)$raw;$end=(new DateTimeImmutable('today',new DateTimeZone('UTC')))->getTimestamp();
    $q=['dataset'=>'purchase_events','mode'=>'aggregate','start'=>$end-$days*86400,'end_exclusive'=>$end,'timezone'=>'UTC',
        'group_by'=>['day'],'metrics'=>['net_toman','positive_events'],'limit'=>$days];
    try {
        $r=growthOwnerConsoleRequest(['command'=>'analytics','instance'=>$selected,'query'=>growthJson($q)]);
        $result=growthOwnerConsoleRun($config,$principal,$r)['body'];
        $html.=growthOwnerOverviewResultNotice($result);
        $html.='<p class="muted">'.growthOwnerEscape(growthOwnerAnalyticsWindow(['start'=>$q['start'],'end_exclusive'=>$end])).'</p>';
        $trend=growthOwnerAnalyticsSourceTrend($result);
        if ($trend!=='') $html.=$trend;
        foreach ((array)($result['instances']??[]) as $key=>$source) {
            $s=(array)$source;$html.='<section class="overview-source-block"><h3>'.growthOwnerOverviewSourceName($key,$s).'</h3>'.
                '<p class="muted">Source cutoff: '.growthOwnerOverviewTime($s['source_cutoff']??null).'</p>';
            if (isset($s['error'])) {$html.=growthOwnerNotice(growthOwnerError($s),true).'</section>';continue;}
            $a=(array)($s['analytics']??[]);$page=(array)($a['page']??[]);$rows=$page['rows']??[];
            $html.=growthOwnerAnalyticsCoverageSummary((array)($a['coverage']??[]));
            if (!$rows) $html.='<p class="muted">No observed dated purchases in this returned window.</p>';
            else {
                // The same semantic result owns the exact rows. Do not
                // claim an overall source total from a truncated page.
                if ($trend==='') $html.=growthOwnerAnalyticsCharts($rows,$a);
                $html.=growthOwnerAnalyticsTable($rows)??'';
            }
            $html.='</section>';
        }
        $html.=growthOwnerDetails('Trend request and response',['request'=>$q,'response'=>$result]);
    } catch(Throwable $e) {$html.=growthOwnerNotice($e instanceof GrowthDispatchFailure?$e->getMessage():growthError($e,'owner_trend')['code'],true);}
    return $html.'</section>';
}
function growthOwnerOverviewBusiness(?array $result,?array $segments,?string $segmentError,int $expected,?string $selected,string $trend=''): string {
    $rows=growthOwnerOverviewRows($result);$html=growthOwnerOverviewSourceSummary($rows).'<div class="overview-kpis">';
    $definitions=[
        ['Recorded accounts','customers',['users'],'Source-scoped account records, not unique people.'],
        ['Accounts with paid history','wallet',['paid_history'],'Observed retained positive events.'],
        ['Retained service net','analytics',['buy_sales30','renew_sales30','addon_sales30'],'Toman · sum of each source’s retained 30-day window.'],
        ['Paid · no valid local subscription','opportunities',['paid_no_valid'],'Local evidence, not provider state.']
    ];
    foreach ($definitions as [$label,$icon,$keys,$caption])
        $html.=growthOwnerOverviewKpi($label,$icon,growthOwnerOverviewAggregate($rows,static fn($row)=>growthOwnerOverviewMetric($row,$keys)),$expected,$caption);
    $html.='</div>';
    $coverage=[];
    foreach (['unknown_event_date_accounts'=>'Accounts with unknown event dates','unknown_native_sale_events'=>'Unknown Native sale events','unresolved_accounts'=>'Accounts with unresolved markers'] as $key=>$label) {
        [$value,$known]=growthOwnerOverviewAggregate($rows,static fn($row)=>growthOwnerOverviewMetric($row,[$key]));
        $coverage[]='<li><span>'.growthOwnerEscape($label).'</span><strong>'.growthOwnerFormatNumber($value).'</strong><small class="muted">'.growthOwnerEscape($known.' of '.$expected.' sources').'</small></li>';
    }
    $html.='<div class="workspace-split">'.growthOwnerOverviewSales($rows,$selected).growthOwnerOverviewSignals($segments,$segmentError,$expected,$selected).'</div>'.$trend;
    $html.='<div class="workspace-split overview-secondary"><section class="overview-panel"><div class="panel-heading"><div><h2>Instance health</h2><p class="muted">Latest retained snapshot · not a live provider check</p></div>'.
        growthOwnerLink('Details',array_filter(['view'=>'overview','command'=>'status','instance'=>$selected],static fn($v)=>$v!==null)).'</div>'.
        growthOwnerOverviewHealth($rows,'lifecycle').'</section><section class="overview-panel"><h2>Evidence coverage</h2><p class="muted">Recorded exceptions, not a guarantee of financial completeness.</p><ul class="coverage-list">'.
        implode('',$coverage).'</ul><details><summary>Per-source account and coverage values</summary>';
    foreach ($rows as $id=>$row) {
        $html.='<div class="overview-source-block"><h3>'.growthOwnerOverviewSourceName($id,$row).'</h3><p class="muted">Source cutoff: '.growthOwnerOverviewTime($row['source_cutoff']??null).' · '.growthOwnerOverviewFreshness($row).'</p><ul class="coverage-list">';
        foreach ($definitions as [$label,$icon,$keys,$caption])
            $html.='<li><span>'.growthOwnerEscape($label).'</span><strong>'.growthOwnerFormatNumber(growthOwnerOverviewMetric($row,$keys)).'</strong></li>';
        foreach (['unknown_event_date_accounts'=>'Accounts with unknown event dates','unknown_native_sale_events'=>'Unknown Native sale events','unresolved_accounts'=>'Accounts with unresolved markers'] as $key=>$label)
            $html.='<li><span>'.growthOwnerEscape($label).'</span><strong>'.growthOwnerFormatNumber(growthOwnerOverviewMetric($row,[$key])).'</strong></li>';
        $html.='</ul></div>';
    }
    $html.='</details></section></div>';
    $html.='<section class="overview-panel"><h2>Workspace actions</h2><div class="overview-actions">';
    foreach (['customers'=>['Find a customer','Search source-scoped customer records.'],'campaigns'=>['Review campaigns','Inspect Native records and results.'],'inbox'=>['Review pending operations','Inspect recorded intent and recovery state.']] as $view=>[$title,$desc]) {
        $html.='<a class="task-link" href="'.growthOwnerEscape(growthOwnerHref(array_filter(['view'=>$view,'instance'=>$selected],static fn($v)=>$v!==null))).'">'.growthOwnerIcon($view).'<span><strong>'.
            growthOwnerEscape($title).'</strong><small>'.growthOwnerEscape($desc).'</small></span>'.growthOwnerIcon('arrow-right').'</a>';
    }
    return $html.'</div></section>';
}
function growthOwnerOverviewAudience(array $rows): string {
    $html='<section class="overview-panel"><h2>Native audience counts</h2><p class="muted">Stored preview counts per source. Counts can overlap; permitted by local flags is not affirmative consent or delivery eligibility.</p>';
    if (!$rows) return $html.'<p class="muted">No retained audience data was returned.</p></section>';
    foreach ($rows as $key=>$row) {
        $html.='<div class="overview-source-block"><div class="panel-heading"><h3>'.growthOwnerOverviewSourceName($key,$row).'</h3>'.growthOwnerOverviewFreshness($row).'</div><p class="muted">Source cutoff: '.growthOwnerOverviewTime($row['source_cutoff']??null).'</p>';
        $segments=(array)($row['segments']??[]);
        if (!$segments) {$html.='<p class="muted">No retained audience counts.</p></div>';continue;}
        $html.='<div class="table-wrap overview-table" tabindex="0" role="region" aria-label="Source evidence table"><table><thead><tr><th scope="col">Audience</th><th scope="col">Matched accounts</th><th scope="col">Permitted by local flags</th></tr></thead><tbody>';
        foreach ($segments as $id=>$count) {
            $count=(array)$count;
            $html.='<tr><th scope="row">'.growthOwnerEscape(growthOwnerOverviewSegmentLabels()[$id]??growthOwnerLabel((string)$id)).'</th><td>'.
                growthOwnerFormatNumber(growthOwnerOverviewNumber($count['matched']??null)).'</td><td>'.
                growthOwnerFormatNumber(growthOwnerOverviewNumber($count['permitted_by_local_flags']??null)).'</td></tr>';
        }
        $html.='</tbody></table></div></div>';
    }
    return $html.'</section>';
}
function growthOwnerOverviewReview(array $rows): string {
    if (!$rows) return '<section class="overview-panel"><h2>Retained review</h2><p class="muted">No retained review source was returned.</p></section>';
    $html='';
    foreach ($rows as $id=>$row) {
        $report=(array)($row['review_report']??[]);
        $html.='<section class="overview-panel"><div class="panel-heading"><div><h2>'.growthOwnerEscape($row['name']??$id).' · retained review</h2><p class="muted">Source cutoff: '.growthOwnerOverviewTime($row['source_cutoff']??null).'</p></div>'.growthOwnerOverviewFreshness($row).'</div>';
        if (!$report) {$html.='<p class="muted">No retained review report. Use Run review to publish one if authorized.</p></section>';continue;}
        $html.='<p>Observation window: '.growthOwnerDisplayValue($report['days']??null).' days · configured: '.growthOwnerDisplayValue($row['configured_review_days']??null).' days.</p><div class="table-wrap overview-table" tabindex="0" role="region" aria-label="Source evidence table"><table><thead><tr><th scope="col">Period (UTC)</th><th scope="col">Positive events</th><th scope="col">Retained service net (Toman)</th><th scope="col">Financial date coverage</th></tr></thead><tbody>';
        foreach (['current'=>'Current','previous'=>'Previous'] as $key=>$label) {
            $p=(array)(((array)($report['periods']??[]))[$key]??[]);
            $coverage=$p['financial_coverage_complete']??null;
            $html.='<tr><th scope="row">'.growthOwnerEscape($label).'<small class="source-age">'.growthOwnerOverviewTime($p['start']??null).' → '.growthOwnerOverviewTime($p['end_exclusive']??null).' (exclusive)</small></th><td>'.
                growthOwnerDisplayValue($p['positive_events']??null).'</td><td>'.growthOwnerDisplayValue($p['retained_positive_service_net_toman']??null).'</td><td>'.
                ($coverage===true?'Complete for returned date evidence':($coverage===false?'Incomplete':'Unknown')).'</td></tr>';
        }
        $html.='</tbody></table></div><p class="muted">Retained aggregate observations do not establish causal lift, profit or launch authorization.</p>';
        $counts=(array)($report['signal_counts']??[]);
        if ($counts) {
            $html.='<h3>Advisory signal counts</h3><ul class="coverage-list">';
            foreach ($counts as $key=>$count) $html.='<li><span>'.growthOwnerEscape(growthOwnerLabel((string)$key)).'</span><strong>'.growthOwnerFormatNumber(growthOwnerOverviewNumber($count)).'</strong></li>';
            $html.='</ul><p class="muted">Signals may overlap and are not eligible audiences.</p>';
        }
        $html.=growthOwnerDetails('Exact retained review evidence',$report).'</section>';
    }
    return $html;
}
function growthOwnerOverview(array $config,array $principal,array $route,string $csrf,?array $request,?array $outcome,array $submitted): string {
    $command=growthOwnerWorkspaceCommand($route);$route['command']=$command;
    if ($request!==null&&array_key_exists('instance',$request)) {
        unset($route['instance']);
        if (is_string($request['instance'])) $route['instance']=$request['instance'];
    }
    $selected=$route['instance']??null;
    $maintenance=in_array($command,['refresh','review'],true);
    $expected=$selected!==null?(int)array_key_exists($selected,$principal['instances']):count($principal['instances']);
    $failure=null;
    // GET read views use the same authenticated dispatcher as all other
    // transports. Neither opening a page nor changing scope runs maintenance.
    if (!$maintenance&&$outcome===null&&$request===null&&!$submitted)
        [$outcome,$failure]=growthOwnerOverviewRead($config,$principal,$command,$selected);
    $html='<div class="page-heading overview-heading"><div><h1>Overview</h1><p class="muted">Business health, retained sales evidence and next actions.</p></div>';
    if (!$maintenance) {
        $html.='<div class="overview-heading-actions"><form method="get" action="owner.php" class="overview-scope" data-pending-form>'.growthOwnerHidden(['view'=>'overview','command'=>$command]+($command==='lifecycle'&&isset($route['trend_days'])?['trend_days'=>$route['trend_days']]:[])).
            '<label>Instance scope'.growthOwnerInstanceSelect($config,$principal,$selected,true,'Instance scope').'</label><button class="secondary">Apply scope</button><span class="overview-pending" data-pending-status role="status" hidden>Loading selected source evidence…</span></form>'.
            '<a class="button-link secondary-link" href="'.growthOwnerEscape(growthOwnerHref(array_filter(['view'=>'overview','command'=>'refresh','instance'=>$selected],static fn($v)=>$v!==null))).'">'.growthOwnerIcon('refresh').' Refresh snapshots</a></div>';
    }
    $html.='</div>'.growthOwnerWorkspaceTabs($route,'Overview',growthOwnerWorkspaces()['overview'][2]);
    $html.=growthOwnerOverviewResultNotice($outcome,$failure);
    if ($request!==null&&($request['command']??null)!==$command) return $html.growthOwnerWorkspaceResult($route,$csrf,$request,$outcome,$config,$principal);
    $rows=growthOwnerOverviewRows($outcome);
    if ($command==='lifecycle') {
        $segments=null;$segmentFailure=null;
        if ($rows) [$segments,$segmentFailure]=growthOwnerOverviewRead($config,$principal,'segments',$selected);
        $html.=growthOwnerOverviewBusiness($outcome,$segments,$segmentFailure,$expected,$selected,growthOwnerOverviewTrend($config,$principal,$route,$selected));
    } elseif ($command==='segments') {
        $html.=growthOwnerOverviewAudience($rows);
        $html.='<section class="overview-panel"><h2>Preview source status</h2>'.growthOwnerOverviewHealth($rows,$command,true).'</section>';
    } elseif ($maintenance) {
        $statusCommand=$command==='refresh'?'status':'review_status';$actionLabel=$command==='refresh'?'Refresh snapshots':'Run review';
        $status=$outcome;$statusFailure=null;
        if ($status===null) [$status,$statusFailure]=growthOwnerOverviewRead($config,$principal,$statusCommand,$selected);
        $html.='<div class="workspace-split maintenance-split"><section class="overview-panel"><h2>'.$actionLabel.'</h2><p class="muted">'.
            ($command==='refresh'?'Rebuild the CRM snapshot from read-only Native source observations.':'Publish the independent retained decision review from read-only Native observations.').
            ' Only CRM retained evidence is written; no campaign or provider action is executed.</p>';
        if (in_array('maintain',$principal['capabilities']??[],true)) {
            $html.=str_replace('<form ', '<form data-pending-form ',growthOwnerPostStart($route,$csrf,'run_workspace')).'<label>Instance scope'.growthOwnerInstanceSelect($config,$principal,
                is_string($submitted['instance']??null)?$submitted['instance']:$selected,true,'Instance scope').'</label>'.growthOwnerHidden(['form_complete'=>'1']).
                '<div class="form-footer"><button>'.growthOwnerIcon('refresh').' '.$actionLabel.'</button><span class="overview-pending" data-pending-status role="status" hidden>Request submitted. Waiting for the retained outcome…</span></div></form>';
        } else $html.=growthOwnerNotice('This Owner session does not have the maintain capability.');
        $html.='</section><section class="overview-panel"><h2>'.($outcome===null?'Current retained status':'Action outcome and retained status').'</h2>'.
            ($outcome===null?growthOwnerOverviewResultNotice($status,$statusFailure):'').growthOwnerOverviewHealth(growthOwnerOverviewRows($status),$outcome===null?$statusCommand:$command,true).'</section></div>';
        if ($command==='review') $html.=growthOwnerOverviewReview(growthOwnerOverviewRows($status));
        if ($outcome===null&&$status!==null) $html.=growthOwnerDetails('Current status JSON',$status);
    } else {
        $html.='<section class="overview-panel"><h2>'.($command==='review_status'?'Review publication status':'Instance snapshot status').'</h2>'.
            '<p class="muted">Last good evidence, last attempt and exact source cutoff. Planned cadence is not an installed scheduler observation.</p>'.
            growthOwnerOverviewHealth($rows,$command,true).'</section>';
        if ($command==='review_status') $html.=growthOwnerOverviewReview($rows);
    }
    if ($outcome!==null) $html.=growthOwnerDetails('Response JSON',$outcome);
    $advanced=$request??growthOwnerConsoleRequest(['command'=>$command,'instance'=>$selected]);
    return $html.'<details class="advanced-request"><summary>Advanced request</summary><p class="muted">Exact registered contract, using the same Owner session and dispatcher.</p>'.
        growthOwnerConsoleForm($config,$principal,['view'=>'catalog','command'=>$command],$csrf,$advanced).'</details>';
}
