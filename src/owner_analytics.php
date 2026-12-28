<?php
declare(strict_types=1);

// Analytics is an Owner presentation of registered read contracts. Dataset
// grain, filters, comparison arithmetic, coverage and continuation remain
// owned by the semantic analytics / Native dispatcher.
function growthOwnerAnalyticsQuery(?array $request): ?stdClass {
    if ($request===null) return null;
    $raw=$request['body']??$request['params']['query']??null;
    if (!is_string($raw)) return null;
    try {return growthOwnerConsoleObject($raw);}catch(Throwable){return null;}
}
function growthOwnerAnalyticsVariant(string $dataset,string $mode): ?string {
    foreach (growthAnalyticsSchema()['oneOf'] as $i=>$schema) {
        $p=$schema['properties'];
        if ($p->dataset['enum']===[$dataset]&&$p->mode['enum']===[$mode]) return (string)$i;
    }
    return null;
}
function growthOwnerAnalyticsPresets(): array {
    // Templates, not additional calculations or a second dataset registry.
    $definitions=growthAnalyticsDatasets();
    $templates=[
        'daily_net'=>['Daily retained service net','purchase_events',['day'],['net_toman','positive_events','distinct_known_accounts']],
        'sales_route'=>['Sales by route','purchase_events',['route'],['net_toman','positive_events']],
        'payment_stages'=>['Payment stage counts','payment_attempts',['stage'],['records']],
        'service_stages'=>['Service operations by stage','service_operations',['stage'],['records']]
    ];
    return array_filter($templates,static fn($t)=>isset($definitions[$t[1]])&&
        !array_diff($t[2],array_keys($definitions[$t[1]]['dimensions']))&&
        !array_diff($t[3],array_keys($definitions[$t[1]]['metrics'])));
}
function growthOwnerAnalyticsDefaultQuery(array $schema,?string $preset): stdClass {
    $p=$schema['properties'];$dataset=$p->dataset['enum'][0];$mode=$p->mode['enum'][0];
    // Complete UTC days; date entry uses the existing UTC/epoch contract.
    $end=(new DateTimeImmutable('today',new DateTimeZone('UTC')))->getTimestamp();
    $q=['dataset'=>$dataset,'mode'=>$mode,'start'=>$end-7*86400,'end_exclusive'=>$end,'timezone'=>'UTC'];
    $definition=growthAnalyticsDatasets()[$dataset];
    if ($mode==='aggregate') {
        $t=growthOwnerAnalyticsPresets()[$preset??'']??null;
        if ($t!==null&&$t[1]===$dataset) {$q['group_by']=$t[2];$q['metrics']=$t[3];}
        else {$q['group_by']=array_values(array_intersect(['day'],array_keys($definition['dimensions'])));
            $q['metrics']=growthAnalyticsDefaultMetrics($definition);}
    } else $q['fields']=growthAnalyticsDefaultFields($dataset,$definition);
    return (object)$q;
}
function growthOwnerAnalyticsDateInput(mixed $value): string {
    // Render exact supported epochs as editable dates without changing their
    // meaning; preserve an out-of-calendar-range epoch in its original form.
    if (!is_int($value)||$value<1) return (string)$value;
    $text=gmdate('Y-m-d H:i:s',$value);
    if (!preg_match('/^\d{4}-\d{2}-\d{2} /D',$text)) return (string)$value;
    return str_ends_with($text,' 00:00:00')?substr($text,0,10):$text;
}
function growthOwnerAnalyticsSelectionSummary(array $values,string $key): string {
    $v=$values[$key]??null;
    if (!is_array($v)) return 'API default / exact request';
    if (isset($v['_exact_json'])) return 'Exact selection';
    $labels=[];
    foreach (array_diff_key($v,['_form_include'=>true]) as $encoded) {
        if (!is_string($encoded)) continue;
        $decoded=json_decode($encoded,true);
        if (is_string($decoded)) $labels[]=growthOwnerLabel($decoded);
    }
    return $labels?implode(', ',$labels):'No explicit selection';
}
function growthOwnerAnalyticsConfiguration(array $config,array $principal,array $route,string $csrf,?array $request,array $submitted,bool $collapsed=false): string {
    $command=growthOwnerWorkspaceCommand($route);
    [$descriptor,$schema,$method,$route,$variants]=growthOwnerWorkspaceSchema($route,$command);
    $title=match($command){'analytics'=>'Report configuration','intelligence'=>'Cohort configuration',
        'purchased_volume'=>'Allowance configuration',default=>'Catalogue filters'};
    $q=growthOwnerAnalyticsQuery($request);
    $rawValues=$submitted['ws']??null;
    $values=is_array($rawValues)&&$request===null?$rawValues:($schema!==null&&$q!==null?growthOwnerFormValue($schema,$q):[]);
    if (!is_array($values)) $values=[];
    $instance=$submitted['instance']??($request!==null?($request['instance']??''):($route['instance']??''));
    if (!is_string($instance)) $instance='';
    // Keep submitted/invalid text intact on repair. For an actual typed
    // request, show human-readable exact UTC boundaries again.
    if ($q!==null) {
        foreach (['start','end_exclusive'] as $key) if (is_int($q->$key??null))
            $values[$key]=growthOwnerAnalyticsDateInput($q->$key);
        if (isset($q->compare_to)&&is_array($values['compare_to']??null)&&!isset($values['compare_to']['_exact_json']))
            foreach (['start','end_exclusive'] as $key) if (is_int($q->compare_to->$key??null))
                $values['compare_to'][$key]=growthOwnerAnalyticsDateInput($q->compare_to->$key);
    }
    $html='<details id="analytics-config" class="panel workspace-request analytics-config"'.($collapsed?'':' open').'><summary><span>'.growthOwnerEscape($title).'</span><small>'.($collapsed?'Edit request · Read only':'Read only').'</small></summary>';
    if ($command==='analytics') {
        $preset=$route['preset']??null;
        if ($request===null&&!$submitted) {
            $default=growthOwnerAnalyticsDefaultQuery($schema,$preset);
            $values=growthOwnerFormValue($schema,$default);
            // Date strings remain readable, mapped by the shared UTC parser.
            foreach (['start','end_exclusive'] as $key) $values[$key]=gmdate('Y-m-d',$default->$key);
        }
        $html.='<form method="get" action="owner.php" class="analytics-shape">'.growthOwnerHidden(array_intersect_key($route,['view'=>true,'command'=>true,'instance'=>true])).
            '<label>Dataset and mode<select name="variant">';
        foreach ($variants as $index=>$shape) {
            $p=$shape['properties'];
            $html.='<option value="'.$index.'"'.((string)$index===($route['variant']??'0')?' selected':'').'>'.growthOwnerEscape(growthOwnerLabel($p->dataset['enum'][0]).' · '.growthOwnerLabel($p->mode['enum'][0])).'</option>';
        }
        $html.='</select></label><button class="secondary">Configure</button></form>'.
            '<div class="analytics-preset-panel"><strong>Quick reports</strong><p class="muted">Choose a report, then apply its scope and dates.</p><div class="analytics-presets">';
        foreach (growthOwnerAnalyticsPresets() as $key=>$template) {
            $target=array_intersect_key($route,['view'=>true,'command'=>true,'instance'=>true]);
            $target['variant']=growthOwnerAnalyticsVariant($template[1],'aggregate');$target['preset']=$key;
            $html.=growthOwnerLink($template[0],$target);
        }
        $html.='</div></div><p class="muted analytics-grain">'.growthOwnerEscape(growthAnalyticsDatasets()[$schema['properties']->dataset['enum'][0]]['grain']).'</p>';
    }
    $html.=str_replace('<form ','<form data-report-form data-pending-form ',growthOwnerPostStart($route,$csrf,'run_workspace'));
    if (isset($descriptor['parameters']['instance']))
        $html.='<label>Source instance'.growthOwnerInstanceSelect($config,$principal,$instance===''?null:$instance,true).'</label>';
    if ($command==='intelligence') {
        $html.='<label>Cohort follow-up (days)<input name="days" value="'.growthOwnerEscape($submitted['days']??$request['params']['days']??'').'" placeholder="API defaults"></label>'.
            '<div class="report-presets" data-report-presets hidden>';
        foreach ([7,30,90] as $days) $html.='<button type="button" class="secondary" data-report-horizon="'.$days.'">'.$days.' days</button>';
        $html.='<button type="button" class="secondary" data-report-horizon="7,30,90">Compare horizons</button></div>'.
            '<p class="help">Days after registration or first observed purchase, not the last N days. Enter one or more comma-separated horizons; leave blank for the registered defaults. Monthly sales and current stage counts are independent.</p>';
    }
    if ($command==='analytics') {
        $p=$schema['properties'];$html.=growthOwnerHidden(['ws[dataset]'=>growthJson($p->dataset['enum'][0]),'ws[mode]'=>growthJson($p->mode['enum'][0])]);
        $html.=growthOwnerFormSection($schema,['start','end_exclusive','timezone','sequence_basis'],$values);
        $end=(new DateTimeImmutable('today',new DateTimeZone('UTC')))->getTimestamp();
        $html.='<div class="report-presets" data-report-presets hidden>';
        foreach ([7,30,90] as $days) $html.='<button type="button" class="secondary" data-report-start="'.gmdate('Y-m-d',$end-$days*86400).
            '" data-report-end="'.gmdate('Y-m-d',$end).'">'.$days.' days</button>';
        $html.='</div><p class="help">Presets select complete UTC days, ending at today 00:00 UTC (exclusive). Dates are UTC / exact epoch boundaries; timezone controls calendar grouping.</p>';
        foreach (['group_by','metrics','fields'] as $key) if (isset($p->$key))
            $html.='<details class="analytics-options"><summary>'.growthOwnerEscape(growthOwnerLabel($key)).'<small>'.growthOwnerEscape(growthOwnerAnalyticsSelectionSummary($values,$key)).'</small></summary>'.
                growthOwnerFormSection($schema,[$key],$values).'</details>';
        $html.='<details class="analytics-options"><summary>Filters &amp; comparison</summary>'.growthOwnerFormSection($schema,['filters','ranges','compare_to'],$values).'</details>'.
            '<details class="analytics-options"><summary>Advanced paging &amp; query echo</summary><p class="help">To run a different report, omit the previous result digest and offset, or open a new configuration.</p>'.
            growthOwnerFormSection($schema,['limit','offset','page_bytes','expected_result_sha256','query_echo'],$values).'</details>';
    } elseif ($schema!==null) {
        $primary=$command==='purchased_volume'?['customer_id','days','end_exclusive']:['plan_id','server_id','category_id','active'];
        $html.=growthOwnerFormSection($schema,$primary,$values);
        if ($command==='purchased_volume') $html.='<p class="help">Days are rolling lookback lengths. Each current period has its own equally long previous period; overlapping lengths are not additive. A blank end uses the actual source cutoff.</p>';
        $extra=array_diff(array_keys((array)$schema['properties']),$primary);
        if ($extra) $html.='<details class="analytics-options"><summary>Advanced details &amp; paging</summary>'.
            growthOwnerFormSection($schema,$extra,$values).'</details>';
    }
    $html.=growthOwnerHidden(['form_complete'=>'1']).'<p data-report-change role="status" class="muted" hidden>Settings changed. Run the report to apply them.</p>'.
        '<div class="form-footer"><button>'.($command==='catalogue'?'View catalogue':'Run report').'</button><span data-pending-status role="status" class="muted" hidden>Loading selected source evidence…</span></div></form>';
    $advanced=$request??['command'=>$command,'method'=>$method,'instance'=>$instance===''?null:$instance,
        'params'=>$command==='analytics'?['query'=>growthJson(growthOwnerAnalyticsDefaultQuery($schema,$route['preset']??null))]:[],'body'=>null];
    return $html.'<details class="advanced-request"><summary>Advanced request</summary><p class="muted">Exact typed request and schema; same dispatcher and authorization.</p>'.
        growthOwnerConsoleForm($config,$principal,array_replace($route,['view'=>'catalog']),$csrf,$advanced,$schema).'</details></details>';
}
function growthOwnerAnalyticsExact(mixed $v): string {
    return is_int($v)||is_string($v)&&preg_match('/^-?[0-9]+$/D',$v)?growthOwnerFormatNumber($v):growthOwnerDisplayValue($v);
}
function growthOwnerAnalyticsTableCells(mixed $v,string $key=''): string {
    if ($key==='measure'&&is_string($v)&&in_array($v,GROWTH_PURCHASE_DIMENSIONS,true)) return growthOwnerEscape(growthOwnerLabel($v));
    if (is_array($v)||is_object($v)) return growthOwnerReadable($v);
    if (is_float($v)) return '<span class="value analytics-numeric">'.growthOwnerEscape(growthJson($v)).'</span>';
    if ((is_int($v)||is_string($v)&&preg_match('/^-?[0-9]+$/D',$v))&&
        !in_array($key,['source_cutoff','last_success_at','registered_at','last_paid_at','request_at','created_at','updated_at','completed_at','occurred_at'],true)) {
        $text=($key==='id'||str_ends_with($key,'_id')||str_ends_with($key,'_at')||in_array($key,['start','end_exclusive','year','hour','iso_weekday','raw_active_flag'],true))
            ?(string)$v:growthOwnerFormatNumber($v);
        return '<span class="value analytics-numeric">'.growthOwnerEscape($text).'</span>';
    }
    return growthOwnerDisplayValue($v,$key);
}
function growthOwnerAnalyticsRecordTable(array $rows,array $columns,string $empty='No records returned in this scope.',?array $exactRows=null): string {
    if (!$rows) return '<p class="muted analytics-empty">'.growthOwnerEscape($empty).'</p>';
    $html='<div class="table-wrap analytics-table" role="region" aria-label="Exact analytical data" tabindex="0"><table><thead><tr>';
    foreach ($columns as $key=>$label) $html.='<th scope="col">'.growthOwnerEscape($label).'</th>';
    $html.='<th scope="col">Details</th></tr></thead><tbody>';
    foreach ($rows as $index=>$row) {
        $row=(array)$row;$html.='<tr>';
        foreach ($columns as $key=>$label) $html.='<td>'.growthOwnerAnalyticsTableCells($row[$key]??null,$key).'</td>';
        $html.='<td>'.growthOwnerDetails('Exact record',$exactRows[$index]??$row).'</td></tr>';
    }
    return $html.'</tbody></table></div>';
}
function growthOwnerAnalyticsMetricLabel(string $metric): string {
    return match($metric) {
        'net_toman'=>'Retained service net (Toman)','positive_events'=>'Positive events','records'=>'Retained records',
        'distinct_known_accounts'=>'Distinct known accounts','retained_units'=>'Known retained units',
        'mean_gap_seconds'=>'Mean gap (seconds)','gap_net_pearson'=>'Gap / net correlation',
        default=>growthOwnerDataLabel($metric)
    };
}
// Shared quantitative presentation for Analytics consumers. Values and
// exact tables are separate from approximate SVG geometry.
function growthOwnerAnalyticsBars(string $title,array $points,string $note,bool $comparison=false): string {
    if (!$points) return '';
    $values=[];$known=false;
    foreach ($points as $p) foreach ($comparison?[$p[1],$p[2]??null]:[$p[1]] as $v) {
        $n=growthOwnerChartNumber($v);if ($n===null) return '';
        $values[]=$n;$known=$known||$n!=0;
    }
    if (!$known) return '';
    [$lo,$hi]=growthOwnerChartScale($values);$zero=100*(0-$lo)/($hi-$lo);
    $html=growthOwnerChartHeading('analytics-horizontal',$title,$note);
    if ($comparison) $html.=growthOwnerChartLegend(['Current window','Comparison window']);
    $html.='<div class="metric-chart">';
    foreach ($points as $p) {
        $html.='<div class="analytics-bar-group"><strong class="analytics-group-label">'.growthOwnerEscape($p[0]).'</strong>';
        foreach ($comparison?[['Current',$p[1],'chart-series-0'],['Comparison',$p[2],'chart-series-1']]:[['',$p[1],'chart-series-0']] as [$label,$v,$class]) {
            $x=100*((float)$v-$lo)/($hi-$lo);$width=abs($x-$zero);
            $html.='<div class="analytics-bar-row"><span class="muted">'.growthOwnerEscape($label).'</span>'.
                '<svg aria-hidden="true" viewBox="0 0 100 8" preserveAspectRatio="none"><rect class="bar-track" width="100" height="8" rx="2"/>'.
                '<rect class="'.$class.'" x="'.growthOwnerChartCoord(min($x,$zero)).'" width="'.growthOwnerChartCoord($width).'" height="8" rx="1"/>'.
                '<line class="chart-zero" x1="'.growthOwnerChartCoord($zero).'" x2="'.growthOwnerChartCoord($zero).'" y1="0" y2="8"/></svg><strong>'.growthOwnerAnalyticsExact($v).'</strong></div>';
        }
        $html.='</div>';
    }
    return $html.'</div></figure>';
}
function growthOwnerAnalyticsBucket(string $dimension,string $label,DateTimeZone $tz): ?array {
    $format=match($dimension){'day'=>'Y-m-d','month'=>'Y-m','year'=>'Y','iso_week'=>'o-\WW',default=>null};
    if ($format===null) return null;
    if ($dimension==='iso_week') {
        if (!preg_match('/^([0-9]{4})-W([0-9]{2})$/D',$label,$m)) return null;
        $date=(new DateTimeImmutable('2000-01-01',$tz))->setISODate((int)$m[1],(int)$m[2],1);
    } else $date=DateTimeImmutable::createFromFormat('!'.$format,$label,$tz);
    if (!$date||$date->format($format)!==$label) return null;
    $next=$date->modify(match($dimension){'day'=>'+1 day','month'=>'+1 month','year'=>'+1 year',default=>'+1 week'});
    return [$date->getTimestamp(),$next->getTimestamp()];
}
function growthOwnerAnalyticsAxisLabel(float $v): string {
    if ($v===0.0) return '0';
    if ($v<0) return '−'.growthOwnerAnalyticsAxisLabel(-$v);
    $unit='';
    foreach (['E'=>1e18,'P'=>1e15,'T'=>1e12,'B'=>1e9,'M'=>1e6,'K'=>1e3] as $name=>$size)
        if ($v>=$size) {$v/=$size;$unit=$name;break;}
    // Zero-anchored chart ticks can be fractional after unit conversion.
    // Keep significant digits below one, including scientific notation
    // when needed, instead of rounding a positive tick to zero.
    if ($v<1||$v>=1e6) return sprintf('%.3h',$v).$unit;
    $precision=$v>=100?0:($v>=10?1:2);
    $text=number_format($v,$precision,'.',',');
    if (str_contains($text,'.')) $text=rtrim(rtrim($text,'0'),'.');
    return $text.$unit;
}
function growthOwnerAnalyticsLine(string $title,string $dimension,array $points,string $timezone,string $note): string {
    return growthOwnerChartTrend($title,$dimension,[['label'=>$title,'points'=>$points]],$timezone,$note);
}
function growthOwnerAnalyticsFiniteSubtotal(array $v): mixed {
    if (($v['exact_finite_total']??null)!==null) return $v['exact_finite_total'];
    return ($v['finite_events']??0)>($v['finite_quantity_unknown_events']??0)?($v['finite_total']??null):null;
}
function growthOwnerAnalyticsMetricProjection(string $metric,mixed $value): mixed {
    $v=(array)$value;
    return match($metric) {
        'distinct_known_accounts'=>$v['observed']??null,'retained_units'=>$v['known']??null,
        'gap_net_pearson'=>null,
        default=>in_array($metric,GROWTH_PURCHASE_DIMENSIONS,true)?growthOwnerAnalyticsFiniteSubtotal($v):$value
    };
}
function growthOwnerAnalyticsChartTitle(string $metric): string {
    return growthOwnerAnalyticsMetricLabel($metric).(in_array($metric,GROWTH_PURCHASE_DIMENSIONS,true)?' · known finite total':
        ($metric==='distinct_known_accounts'?' · observed':($metric==='retained_units'?' · known':'')));
}
function growthOwnerAnalyticsPageComplete(array $page): bool {
    return ($page['offset']??null)===0&&array_key_exists('next_offset',$page)&&$page['next_offset']===null&&
        isset($page['rows'],$page['returned'],$page['total'])&&$page['returned']===$page['total']&&count($page['rows'])===$page['returned'];
}
function growthOwnerAnalyticsTemporalDimension(array $dims): ?string {
    $keys=array_intersect(array_keys($dims),['day','month','year','iso_week']);
    return count($keys)===1?reset($keys):null;
}
function growthOwnerAnalyticsSeries(array $rows,array $data,string $metric,string $time): array {
    $series=[];$comparison=$data['comparison']??null;
    if ($comparison!==null&&($comparison['overlapping_windows']??true)) return [];
    try {$tz=new DateTimeZone($data['timezone']??'UTC');}catch(Throwable){return [];}
    foreach ($rows as $row) {
        $d=(array)$row['dimensions'];$bucket=growthOwnerAnalyticsBucket($time,(string)($d[$time]??''),$tz);
        if ($bucket===null) return [];
        $label=(string)$d[$time];unset($d[$time]);
        $name=$d?implode(' / ',array_map(static fn($k,$v)=>growthOwnerLabel($k).': '.($v===null?'(unknown)':(string)$v),array_keys($d),array_values($d))):growthOwnerAnalyticsChartTitle($metric);
        $key=growthJson($d);
        if ($comparison===null) {
            $series[$key]??=['label'=>$name,'points'=>[]];
            $series[$key]['points'][]=[$label,growthOwnerAnalyticsMetricProjection($metric,((array)$row['metrics'])[$metric]??null)];
            continue;
        }
        // Comparison returns a union of calendar groups, with observed
        // zero templates for the absent side. Do not plot those outside its
        // actual window, or ambiguous buckets intersecting both windows.
        $members=[];
        foreach (['Current'=>[$data['window'],'metrics'],'Comparison'=>[$comparison['previous_window'],'previous_metrics']] as $side=>[$window,$field])
            if ($bucket[0]<$window['end_exclusive']&&$bucket[1]>$window['start']) $members[$side]=$field;
        if (count($members)!==1) return [];
        foreach ($members as $side=>$field) {
            $id=$side.':'.$key;
            $series[$id]??=['label'=>$side.($d?' · '.$name:''),'points'=>[]];
            $series[$id]['points'][]=[$label,growthOwnerAnalyticsMetricProjection($metric,((array)$row[$field])[$metric]??null)];
        }
    }
    return array_values($series);
}
/** Shares are allowed only for additive values in a single known exclusive
 * dimension, with a complete returned page and coverage. No account counts,
 * comparison unions, filtered overlap or unknown date evidence. */
function growthOwnerAnalyticsCompositionAllowed(array $data,array $dims,string $metric): bool {
    if (isset($data['comparison'])||!growthOwnerAnalyticsPageComplete((array)($data['page']??[]))||count($dims)!==1) return false;
    $key=array_key_first($dims);$coverage=(array)($data['coverage']??[]);
    return ($data['dataset']==='purchase_events'&&$key==='route'&&in_array($metric,['net_toman','positive_events'],true)&&($coverage['financial_date_coverage_complete']??false)===true)||
        (in_array($data['dataset'],['payment_attempts','service_operations','checkout_intents','promotion_redemptions'],true)&&$key==='stage'&&$metric==='records'&&($coverage['record_date_coverage_complete']??false)===true);
}
function growthOwnerAnalyticsCharts(array $rows,array $data): string {
    if (!$rows||!isset(((array)$rows[0])['dimensions'])) return '';
    $first=(array)$rows[0];$dims=(array)$first['dimensions'];if (!$dims) return '';
    $comparison=isset($data['comparison']);$page=(array)($data['page']??[]);
    $note=growthOwnerAnalyticsPageComplete($page)?'All returned groups for this source and query.':'Returned page only; not the full distribution.';
    $metrics=array_keys((array)$first['metrics']);if (in_array('net_toman',$metrics,true)) $metrics=['net_toman',...array_diff($metrics,['net_toman'])];
    $charts=[];$time=growthOwnerAnalyticsTemporalDimension($dims);
    foreach ($metrics as $metric) {
        $points=[];$categoryRows=[];$unknownGroup=false;
        foreach ($rows as $row) {
            $row=(array)$row;$d=(array)$row['dimensions'];$labels=[];
            foreach ($d as $key=>$v) {
                $unknownGroup=$unknownGroup||$v===null;
                $labels[]=(count($d)===1?'':growthOwnerLabel($key).': ').($v===null?'Unknown':(is_scalar($v)?(string)$v:growthJson($v)));
            }
            $v=growthOwnerAnalyticsMetricProjection($metric,((array)$row['metrics'])[$metric]??null);
            $prev=growthOwnerAnalyticsMetricProjection($metric,((array)($row['previous_metrics']??[]))[$metric]??null);
            $label=implode(' / ',$labels);$points[]=[$label,$v,$prev];$categoryRows[]=[$label,$comparison?[$v,$prev]:[$v]];
        }
        $title=growthOwnerAnalyticsChartTitle($metric);$chart='';
        if ($time!==null&&count($dims)<=2) {
            $series=growthOwnerAnalyticsSeries($rows,$data,$metric,$time);
            $chart=growthOwnerChartTrend($title,$time,$series,(string)($data['timezone']??'UTC'),$note.($comparison?' · Actual calendar dates in each window, not relative day alignment.':''));
        }
        // Choose a compact categorical view only when the labels fit;
        // this is a visual choice, never a query or result size limit.
        if ($chart===''&&count($dims)===1&&count($rows)<=8&&max(array_map(static fn($p)=>strlen($p[0]),$points))<=16)
            $chart=growthOwnerChartColumns($title,$comparison?['Current window','Comparison window']:[$title],$categoryRows,$note);
        if ($chart==='') $chart=growthOwnerAnalyticsBars($title,$points,$note,$comparison);
        if ($chart!=='') $charts[]=$chart;
        if (!$unknownGroup&&growthOwnerAnalyticsCompositionAllowed($data,$dims,$metric)) {
            $composition=growthOwnerChartComposition($title.' · share by '.growthOwnerLabel(array_key_first($dims)),$points,$note.' Not a share of unretained history.',$data['dataset']!=='purchase_events');
            if ($composition!=='') $charts[]=$composition;
        }
    }
    if (!$charts) return '<p class="muted">No comparable chart values for this result. Exact data remain below.</p>';
    $main=array_splice($charts,0,2);
    return '<div class="analytics-visuals">'.implode('',$main).'</div>'.($charts?'<details class="analytics-options"><summary>Other metric charts</summary><div class="analytics-visuals">'.implode('',$charts).'</div></details>':'');
}
/** Combine only independent source series with identical actual query
 * windows, timezone and temporal grain. Keep all per-source reports and
 * cutoffs; do not sum or align partial/failed sources into a total. */
function growthOwnerAnalyticsSourceTrend(array $result): string {
    $series=[];$basis=null;$cutoffs=[];$has=[];
    $query=(array)($result['query']??[]);
    $group=$query['group_by']??[];
    if (count($group)!==1||!in_array($group[0],['day','month','iso_week','year'],true)||!in_array('net_toman',$query['metrics']??[],true)) return '';
    $time=$group[0];
    foreach ((array)($result['instances']??[]) as $key=>$s) {
        $s=(array)$s;$a=(array)($s['analytics']??[]);$page=(array)($a['page']??[]);
        if (isset($s['error'])||isset($a['comparison'])||!growthOwnerAnalyticsPageComplete($page)||($a['mode']??null)!=='aggregate') return '';
        $shape=[$a['dataset'],$a['window'],$a['timezone']];
        if ($basis!==null&&$shape!==$basis) return '';
        $basis=$shape;
        if (!is_int($s['source_cutoff']??null)||$s['source_cutoff']<$a['window']['end_exclusive']-1) return '';
        $name=($s['name']??$key).' ('.$key.')';$cutoffs[]=$name.': '.gmdate('Y-m-d H:i:s',$s['source_cutoff']).' UTC';
        $points=[];
        foreach ($page['rows'] as $row) {
            $d=(array)$row['dimensions'];$m=(array)$row['metrics'];
            if (array_keys($d)!==[$time]||!array_key_exists('net_toman',$m)) return '';
            $points[]=[$d[$time],$m['net_toman']];$has[]=$m['net_toman'];
        }
        $series[]=['label'=>$name,'points'=>$points];
    }
    if (count($series)<2||!$has||$basis[0]!=='purchase_events') return '';
    return growthOwnerChartTrend('Retained service net by source (Toman)',$time,$series,$basis[2],
        growthOwnerAnalyticsWindow($basis[1]).' · Separate retained observations, no cross-source deduplication. Cutoffs: '.implode('; ',$cutoffs));
}
// Use the API's component registry for both scopes. The page can omit groups
// that contribute to the totals, including groups with the opposite sign.
function growthOwnerComparisonTable(array $records,array $metrics,array $dimensions=[],bool $groups=true): string {
    $specs=growthAnalyticsComparisonComponents($metrics);
    if (!$specs) return '';
    $label=$groups?'Changes by returned group':'Totals across all matching groups';
    $columns=['Previous','Current','Change','Relative'];
    $html='<div class="table-wrap analytics-table comparison-values'.($groups?'':' comparison-totals').'" role="region" aria-label="'.$label.'" tabindex="0"><table><thead><tr>';
    foreach ($dimensions as $key) $html.='<th scope="col">'.growthOwnerEscape(growthOwnerDataLabel($key)).'</th>';
    $html.='<th scope="col">Metric</th>';
    foreach ($columns as $heading) $html.='<th scope="col" class="numeric-heading">'.$heading.'</th>';
    if ($groups) $html.='<th scope="col" class="numeric-heading">Share of change</th><th scope="col">Details</th>';
    $html.='</tr></thead>';
    foreach ($records as $record) {
        $row=(array)$record;$span=' rowspan="'.count($specs).'"';
        $html.='<tbody>';$first=true;
        foreach ($specs as $spec) {
            $key=$spec['metric'];$part=$spec['component'];
            $read=static function($values)use($key,$part) {
                $v=((array)$values)[$key]??null;
                return $part===null?$v:(((array)$v)[$part]??null);
            };
            $v=(array)$read($groups?$row['change']:$row);
            $current=$groups?$read($row['metrics']):($v['current']??null);
            $previous=$groups?$read($row['previous_metrics']):($v['previous']??null);
            $title=$key==='retained_units'?'Retained units':growthOwnerAnalyticsMetricLabel($key);
            if ($part!==null) $title.=' · '.match($part) {
                'finite_total'=>'Observed finite subtotal','exact_finite_total'=>'Exact finite total',
                default=>growthOwnerDataLabel($part)
            };
            $html.='<tr>';
            if ($first) foreach ($dimensions as $dim)
                $html.='<th scope="rowgroup"'.$span.'>'.growthOwnerDisplayValue(((array)$row['dimensions'])[$dim]??null,$dim).'</th>';
            $html.='<th scope="row">'.growthOwnerEscape($title).'</th>';
            $values=[growthOwnerDecisionNumber($previous),growthOwnerDecisionNumber($current),
                growthOwnerDecisionNumber($v['absolute']??null,true),
                $spec['relative']?growthOwnerDecisionNumber($v['relative']??null,true,true):'Not applicable'];
            foreach ($values as $i=>$cell)
                $html.='<td>'.($groups?'':'<small aria-hidden="true">'.$columns[$i].'</small>').$cell.'</td>';
            if ($groups) {
                $html.='<td>'.($spec['additive']?growthOwnerDecisionNumber($v['contribution_to_total_change']??null,true,true):'Not additive').'</td>';
                if ($first) $html.='<td'.$span.'>'.growthOwnerDetails('Exact record',$row).'</td>';
            }
            $first=false;$html.='</tr>';
        }
        $html.='</tbody>';
    }
    return $html.'</table></div>';
}

function growthOwnerSalesDrivers(array $totals,array $coverage,array $comparison): string {
    if (!isset($totals['net_toman'],$totals['positive_events'])) return '';
    $money=(array)$totals['net_toman'];$events=(array)$totals['positive_events'];
    $n0=$events['previous']??null;$n1=$events['current']??null;
    $v0=$money['previous']??null;$v1=$money['current']??null;
    $html='<h4>What changed in retained sales?</h4>';
    $reason=match(true) {
        ($coverage['financial_date_coverage_complete']??null)!==true||
        (((array)($comparison['previous_coverage']??[]))['financial_date_coverage_complete']??null)!==true
            =>'Both windows need complete retained financial date coverage.',
        ($comparison['equal_elapsed_duration']??null)!==true||($comparison['overlapping_windows']??null)!==false
            =>'Use equal, non-overlapping windows.',
        $n0<=0||$n1<=0||$v0===null||$v1===null=>'Each window needs positive events and known retained net.',
        default=>null
    };
    if ($reason!==null) return $html.'<p class="muted">Breakdown unavailable. '.$reason.'</p>';
    // Keep a common denominator N0. Cancel exact products before rounding,
    // including when a one-Toman difference is smaller than a float ULP.
    $count=growthEconomicProductSum([[$n1,$v0],[-1,$n0,$v0]]);
    $value=growthEconomicProductSum([[$n0,$v1],[-1,$n1,$v0]]);
    $divide=static function($a,$b,$signed=false) {
        if ((string)$b==='1') return growthOwnerDecisionNumber($a,$signed);
        // For quotients beyond reliable display precision, show the exact fraction.
        if (abs((float)$a)>9007199254740991||$b>9007199254740991)
            return growthOwnerDecisionNumber($a,$signed).' / '.growthOwnerFormatNumber($b);
        return growthOwnerDecisionNumber($a/$b,$signed);
    };
    return $html.'<div class="analytics-report-stats"><div><span>Mean net per event · Toman</span><strong>'.
        $divide($v0,$n0).' → '.$divide($v1,$n1).'</strong><small>Previous → current</small></div>'.
        '<div><span>Event count effect · Toman</span><strong>'.$divide($count,$n0,true).'</strong><small>At the previous mean</small></div>'.
        '<div><span>Mean value effect · Toman</span><strong>'.$divide($value,$n0,true).'</strong><small>At the current event count</small></div></div>'.
        '<p class="muted">The two effects add to the net change before rounding. This describes the arithmetic, not the cause.</p>';
}

function growthOwnerAnalyticsTable(array $rows): ?string {
    if (!$rows) return null;
    $dimensions=[];$metrics=[];
    foreach ($rows as $row) {
        $row=(array)$row;if (!isset($row['dimensions'],$row['metrics'])) return null;
        foreach ((array)$row['dimensions'] as $key=>$v) $dimensions[$key]=true;
        foreach ((array)$row['metrics'] as $key=>$v) $metrics[$key]=true;
    }
    if (isset(((array)$rows[0])['previous_metrics'])) {
        $comparison=growthOwnerComparisonTable($rows,array_keys($metrics),array_keys($dimensions));
        if ($comparison!=='') return '<p class="muted">Relative change uses the previous value. Share divides each group change by the full change for that metric. A zero or unknown denominator has no percentage. Offsetting changes can yield negative shares or shares over 100%.</p>'.$comparison;
    }
    $html='<div class="table-wrap analytics-table" role="region" aria-label="Exact analytical data" tabindex="0"><table><thead><tr>';
    foreach (array_keys($dimensions) as $key) $html.='<th scope="col">'.growthOwnerEscape(growthOwnerDataLabel($key)).'</th>';
    foreach (array_keys($metrics) as $key) $html.='<th scope="col">'.growthOwnerEscape(growthOwnerAnalyticsMetricLabel($key)).'</th>';
    $html.='<th scope="col">Details</th></tr></thead><tbody>';
    foreach ($rows as $row) {
        $row=(array)$row;$html.='<tr>';
        foreach (array_keys($dimensions) as $key) $html.='<td>'.growthOwnerDisplayValue(((array)$row['dimensions'])[$key]??null,$key).'</td>';
        foreach (array_keys($metrics) as $key) {
            $html.='<td>'.growthOwnerAnalyticsTableCells(((array)$row['metrics'])[$key]??null).'</td>';
        }
        $html.='<td>'.growthOwnerDetails('Exact record',$row).'</td></tr>';
    }
    return $html.'</tbody></table></div>';
}
function growthOwnerAnalyticsColumns(array $rows): array {
    $columns=[];
    foreach ($rows as $row) foreach ((array)$row as $key=>$value) $columns[$key]=growthOwnerDataLabel((string)$key);
    return $columns;
}
function growthOwnerAnalyticsWindow(array $w): string {
    $date=static fn($v)=>is_int($v)&&$v>0?gmdate('Y-m-d H:i:s',$v).' UTC':'Unknown';
    return $date($w['start']??null).' – '.$date($w['end_exclusive']??null).' (exclusive)';
}
function growthOwnerAnalyticsCoverageSummary(array $c): string {
    $key=isset($c['financial_date_coverage_complete'])?'financial_date_coverage_complete':'record_date_coverage_complete';
    $v=$c[$key]??null;$label=$v===true?'Retained date coverage complete':($v===false?'Retained date coverage incomplete':'Retained date coverage unknown');
    return '<p class="analytics-coverage '.($v===false?'coverage-warning':'muted').'">'.growthOwnerEscape($label).'. Not proof of complete history.</p>';
}
function growthOwnerAnalyticsCoverage(array $c,string $dataset,bool $summary=true): string {
    $html=$summary?growthOwnerAnalyticsCoverageSummary($c):'';
    $fields=growthAnalyticsCoverageContract()['fields'];$rows=[];
    foreach ($c as $k=>$value) if (!isset($fields[$k])||in_array($dataset,$fields[$k]['datasets'],true))
        $rows[]=['fact'=>growthOwnerLabel($k),'value'=>$value,'meaning'=>$fields[$k]['description']??'Returned source evidence'];
    return $html.'<details class="analytics-options"><summary>Coverage evidence</summary><p class="muted">Source-wide retained evidence before selected filters.</p>'.growthOwnerAnalyticsRecordTable($rows,['fact'=>'Fact','value'=>'Value','meaning'=>'Meaning']).'</details>';
}
// Source support is not row-level coverage. Do not infer proof coverage
// from counts, date completeness, or the absence of NULL on a filtered page.
function growthOwnerAnalyticsNativeEvidence(array $data): string {
    $reward=isset($data['native_reward_support'])?'<p class="analytics-coverage muted"><strong>Service reward evidence: '.growthOwnerEscape(growthOwnerLabel($data['native_reward_support'])).'</strong> · Verified Wallet credit is separate from retained service net. Unknown records are not zero.</p>':'';
    if (!array_key_exists('native_evidence_support',$data)) return $reward;
    $support=$data['native_evidence_support'];
    [$label,$note]=match($support) {
        'supported'=>['Supported','The source can evaluate Native proof. Individual facts may still be unknown.'],
        'unsupported'=>['Unsupported','This source cannot establish the requested Native proof.'],
        default=>['Unknown','Support for the requested Native proof is not established.']
    };
    $html='<div class="analytics-native-evidence"><p class="analytics-coverage '.($support==='supported'?'muted':'coverage-warning').'"><strong>Native evidence: '.$label.'</strong> · '.$note.'</p>';
    $n=((array)($data['coverage']??[]))['retained_records_in_window']??null;
    $html.='<p class="analytics-coverage muted">Retained records in window before filters: '.growthOwnerAnalyticsExact($n).'.'.
        ($n===0?' No retained records in this window.':'').'</p>';
    $html.='<p class="analytics-coverage muted">Proof flags: 1 = established, 0 = known false, Unknown = not established. Zero matches do not prove zero occurrences; filters may exclude unknown facts. Group by a proof flag to inspect known false and unknown separately.</p>';
    return $html.'</div>'.$reward;
}
function growthOwnerAnalyticsRestart(array $route,string $csrf,?array $request,string $instance): string {
    $q=growthOwnerAnalyticsQuery($request);
    if ($q===null) return '';
    unset($q->expected_result_sha256,$q->offset);
    $method=$request['method'];$fields=['command'=>'analytics','method'=>$method,'instance'=>$instance,
        $method==='POST'?'body':'query'=>growthJson($q)];
    return growthOwnerPostStart($route,$csrf,'run_request').growthOwnerHidden($fields).'<button class="secondary">Restart report · fresh evidence</button></form>';
}
function growthOwnerAnalyticsReport(array $route,string $csrf,?array $request,string $instance,array $data): string {
    $dataset=(string)($data['dataset']??'');$page=(array)($data['page']??[]);
    $html='<div class="analytics-report-heading"><h3>'.growthOwnerEscape(growthOwnerLabel($dataset)).'</h3><p class="muted">'.growthOwnerEscape(growthOwnerAnalyticsWindow((array)($data['window']??[]))).' · '.growthOwnerEscape($data['timezone']??'UTC').'</p></div>';
    $coverage=(array)($data['coverage']??[]);
    $html.=growthOwnerAnalyticsCoverageSummary($coverage);
    $html.=growthOwnerAnalyticsNativeEvidence($data);
    if (!isset($data['page'])||!is_array($page['rows']??null)) return $html.growthOwnerAnalyticsCoverage($coverage,$dataset,false);
    $rows=$page['rows'];$aggregate=($data['mode']??null)==='aggregate';
    $html.='<div class="analytics-report-stats"><div><span>Matched observations</span><strong>'.
        growthOwnerAnalyticsExact($data['matched_observations']??null).'</strong></div><div><span>'.($aggregate?'Returned groups':'Returned rows').'</span><strong>'.
        growthOwnerAnalyticsExact($page['returned']??null).'</strong>'.(isset($page['total'])?' <small>of '.growthOwnerAnalyticsExact($page['total']).'</small>':'').'</div></div>';
    if (isset($data['comparison'])) {
        $c=(array)$data['comparison'];$totals=(array)($c['additive_totals']??[]);
        $summary=growthOwnerComparisonTable([$totals],array_keys($totals),[],false);
        $html.='<div class="analytics-comparison"><h3>Comparison window</h3><p class="muted">'.growthOwnerEscape(growthOwnerAnalyticsWindow((array)($c['previous_window']??[]))).'</p>'.
            '<p class="muted">'.(($c['equal_elapsed_duration']??null)===true?'Equal elapsed duration.':'Unequal or unknown elapsed duration.').' '.(($c['overlapping_windows']??false)?'Windows overlap. ':'').'Same-source observed comparison, not causal attribution.</p>'.
            (array_key_exists('native_evidence_support',$data)?
                '<p class="analytics-coverage muted">Comparison retained records before filters: '.growthOwnerAnalyticsExact(((array)($c['previous_coverage']??[]))['retained_records_in_window']??null).
                ' · Matched observations: '.growthOwnerAnalyticsExact($c['previous_matched_observations']??null).'. Same Native proof limitations apply.</p>':'').
            growthOwnerAnalyticsCoverage((array)($c['previous_coverage']??[]),$dataset).
            ($summary===''?'':'<h4>Totals across all matching groups</h4>'.$summary).
            ($dataset==='purchase_events'?growthOwnerSalesDrivers($totals,$coverage,$c):'').
            growthOwnerDetails('Exact additive comparison totals',$c['additive_totals']??null).'</div>';
    }
    if ($aggregate) $html.=growthOwnerAnalyticsCharts($rows,$data);
    $html.=growthOwnerAnalyticsCoverage($coverage,$dataset,false);
    $html.='<h3>Report results</h3><p class="muted">'.(isset($data['comparison'])?'Rounded estimates, exact records available':'Exact values').
        ' · '.growthOwnerEscape($aggregate?'Groups':'Projected records').' · no cross-source deduplication</p>';
    if (!$rows) $html.='<p class="muted analytics-empty">No matching retained observations in this page and scope.</p>';
    else $html.=($aggregate?growthOwnerAnalyticsTable($rows):null)??growthOwnerAnalyticsRecordTable($rows,growthOwnerAnalyticsColumns($rows));
    if (($page['row_exceeds_byte_budget']??false)===true) $html.=growthOwnerNotice('A single row exceeds the requested byte budget; the exact row is retained.');
    $html.=growthOwnerWorkspacePagination($route,$csrf,$request,$page,$instance,$data['result_sha256']??null);
    return $html.growthOwnerDetails('Result identity & execution',array_diff_key($data,['page'=>true,'coverage'=>true,'comparison'=>true]));
}
// Keep exact report tables in the DOM without giving a long secondary
// table the same visual priority as every decision summary.
function growthOwnerReportEvidence(string $label,string $html): string {
    return '<details class="report-evidence"><summary>'.growthOwnerEscape($label).'</summary>'.$html.'</details>';
}
function growthOwnerReportSectionLinks(string $prefix,array $sections): string {
    $html='<nav class="report-section-links" aria-label="Report sections">';
    foreach ($sections as $key=>$label)
        $html.='<a href="#'.growthOwnerEscape($prefix.$key).'">'.growthOwnerEscape($label).'</a>';
    return $html.'</nav>';
}
function growthOwnerAnalyticsIntelligence(array $data,?array $horizons=null,string $instance=''): string {
    $prefix='intelligence-'.hash('sha256',$instance).'-';
    $sections=['registration_cohorts'=>'Registration cohorts','first_buy_cohorts'=>'First observed BUY cohorts',
        'monthly_sales'=>'Monthly sales','service_operation_stages'=>'Service stages','payment_attempt_stages'=>'Payment stages'];
    $q=(array)($data['data_quality']??[]);
    $html='<p class="analytics-coverage"><strong>Current account and evidence coverage</strong> · These counts are not filtered by cohort follow-up days.</p><div class="overview-kpis analytics-kpis">';
    foreach (['customer_accounts'=>'Customer accounts','registered_accounts'=>'Known registration','history_review_accounts'=>'History review','eligible_observed_first_buy_accounts'=>'Eligible observed first BUY'] as $key=>$label)
        $html.=growthOwnerMetricCard($label,null,growthOwnerAnalyticsExact($q[$key]??null),null,'Current source-scoped retained evidence');
    $html.='</div><p class="muted">Registration and purchase stages are separately observed, not a nested conversion funnel. Unknown histories are not nonconversion.</p>'.
        growthOwnerDetails('Data quality evidence',$q).growthOwnerReportSectionLinks($prefix,$sections);
    foreach (['registration_cohorts'=>'Registration cohorts','first_buy_cohorts'=>'First observed BUY cohorts'] as $key=>$label) {
        $signup=$key==='registration_cohorts';
        $days=$horizons??($signup?GROWTH_SIGNUP_HORIZONS:GROWTH_REPEAT_HORIZONS);
        $rows=(array)($data[$key]??[]);$flat=[];$points=[];
        $denominator=$signup?'mature_eligible':'mature_buyers';
        $observed=$signup?'observed_positive_buy':'observed_repeat_subscription';
        $rateKey=$signup?'observed_positive_buy_rate':'observed_repeat_rate';
        $totals=[];$rateRows=[];$trends=[];
        foreach ($rows as $row) {
            $row=(array)$row;$metric=$key==='registration_cohorts'?'registered_accounts':'observed_first_buy_accounts';
            $points[]=[$row['month_utc']??'Unknown',$row[$metric]??null];
            foreach ((array)($row['windows']??[]) as $w) {
                $w=(array)$w;$flat[]=array_diff_key($row,['windows'=>true])+$w;
                $d=$w['days'];
                $rate=$w[$denominator]>0?($w[$rateKey]??null):null;
                $trends[$d]['label']=$d.' days';
                $trends[$d]['points'][]=[$row['month_utc'],$rate===null?null:100*$rate,
                    'display'=>$rate===null?'Not available':growthOwnerDecisionNumber($rate,false,true).' ('.
                        growthOwnerFormatNumber($w[$observed]).' of '.growthOwnerFormatNumber($w[$denominator]).')'];
                if (!isset($totals[$d])) $totals[$d]=['eligible'=>0,'observed'=>0];
                $totals[$d]['eligible']=growthPurchaseAddExact($totals[$d]['eligible'],$w[$denominator]);
                $totals[$d]['observed']=growthPurchaseAddExact($totals[$d]['observed'],$w[$observed]);
            }
        }
        $html.='<section class="report-section" id="'.growthOwnerEscape($prefix.$key).'"><h3>'.growthOwnerEscape($label).'</h3><p class="analytics-coverage"><strong>Applied follow-up: '.growthOwnerEscape(implode(', ',$days)).' days</strong> · '.
            ($signup?'From registration to first observed positive purchase.':'From first observed purchase to repeat subscription.').'</p><div class="overview-kpis analytics-kpis">';
        foreach ($days as $d) {
            $t=$totals[$d]??null;
            $rate=$t!==null&&$t['eligible']>0?number_format(100*(float)$t['observed']/(float)$t['eligible'],1).'%':'Not available';
            $rateRows[]=[$d.' days',[$t!==null&&$t['eligible']>0?100*(float)$t['observed']/(float)$t['eligible']:null]];
            $caption=$t===null?'No cohort observations':growthOwnerAnalyticsExact($t['observed']).' of '.growthOwnerAnalyticsExact($t['eligible']).' mature eligible accounts';
            $html.=growthOwnerMetricCard($d.'-day observed rate',null,$rate,$caption,
                $t!==null&&$t['eligible']==0?'No mature eligible accounts; not a zero rate.':'Only eligible cohorts with sufficient elapsed follow-up.');
        }
        $html.='</div><div class="analytics-visuals">'.(count($rateRows)>1?growthOwnerChartColumns($label.' · observed rate (%)',['Observed rate (%)'],$rateRows,
            'Same cohort endpoint; eligible denominator may vary by horizon. No mature denominator is unknown.',1,null,true):'').
            growthOwnerChartTrend(($signup?'First purchase':'Repeat subscription').' rate by cohort month (%)','month',array_values($trends),'UTC',
                (count($days)===1?$days[0].'-day follow-up. ':'Follow one horizon across months. ').
                'Rates use '.($signup?'mature eligible registrations':'mature first buyers').'. No mature denominator means unknown.',true).
            growthOwnerAnalyticsLine($label.' · accounts by cohort month','month',$points,'UTC','Observed cohort sizes, independent of the chosen follow-up horizon.').'</div>'.
            growthOwnerReportEvidence('Exact cohort windows · '.count($flat).' rows',growthOwnerAnalyticsRecordTable($flat,growthOwnerAnalyticsColumns($flat),'No retained cohort windows returned.')).'</section>';
    }
    $rows=(array)($data['monthly_sales']??[]);$monthly=[];
    foreach ($rows as $r) {
        $r=(array)$r;$period=(string)($r['period']??'');
        if (!preg_match('/^[0-9]{4}-[0-9]{2}$/D',$period)) continue;
        $route=(string)($r['route']??'Unknown');$monthly[$route]??=['label'=>growthOwnerLabel($route),'points'=>[]];
        $monthly[$route]['points'][]=[$period,$r['retained_positive_net']??null];
    }
    $html.='<section class="report-section" id="'.growthOwnerEscape($prefix.'monthly_sales').'"><h3>Monthly retained service sales</h3><p class="muted">All retained months, independent of cohort follow-up days. UTC month and route; undated and future buckets are not chronological observations. Distinct owner IDs cannot be added across rows.</p>'.
        growthOwnerChartTrend('Monthly retained service net by route (Toman)','month',array_values($monthly),'UTC','All retained dated months; independent of the cohort follow-up selection.').
        growthOwnerReportEvidence('Exact monthly sales · '.count($rows).' rows',growthOwnerAnalyticsRecordTable($rows,['period'=>'Period','route'=>'Route','operations'=>'Positive events','retained_positive_net'=>'Retained net (Toman)','distinct_owner_ids'=>'Distinct owner IDs'])).'</section>';
    foreach (['service_operation_stages'=>['Service operation stages','operations'],'payment_attempt_stages'=>['Payment attempt stages','attempts']] as $key=>[$label,$count]) {
        $rows=(array)($data[$key]??[]);$totals=[];
        foreach ($rows as $r) {
            $r=(array)$r;if (!is_int($r[$count]??null)) {$totals=[];break;}
            $stage=(string)($r['stage']??'Unknown');$totals[$stage]=growthPurchaseAddExact($totals[$stage]??0,$r[$count]);
        }
        $points=[];foreach ($totals as $stage=>$n) $points[]=[growthOwnerLabel($stage),$n];
        $html.='<section class="report-section" id="'.growthOwnerEscape($prefix.$key).'"><h3>'.growthOwnerEscape($label).'</h3>'.
            growthOwnerAnalyticsBars($label.' · retained count',$points,'All retained records, independent of cohort follow-up days. Current retained stage, not a transition or conversion rate.').
            growthOwnerReportEvidence('Exact stage evidence · '.count($rows).' rows',growthOwnerAnalyticsRecordTable($rows,growthOwnerAnalyticsColumns($rows))).'</section>';
    }
    return $html;
}
/** Shared readable presentation for stored catalogue and purchased allowance.
 * Preserve raw integer bytes/seconds in the exact tables and original response.
 * Do not round a positive small quantity into a displayed zero. */
function growthOwnerAnalyticsQuantityUnit(string $metric): ?array {
    if (!in_array($metric,[...GROWTH_PURCHASE_DIMENSIONS,'stored_volume_bytes','stored_duration_seconds'],true)) return null;
    return str_ends_with($metric,'_bytes')?['label'=>'GiB','raw'=>'bytes','divisor'=>1073741824]:
        ['label'=>'days','raw'=>'seconds','divisor'=>86400];
}
function growthOwnerAnalyticsQuantityReadable(string $metric,mixed $value): ?string {
    $unit=growthOwnerAnalyticsQuantityUnit($metric);$n=growthOwnerChartNumber($value);
    if ($unit===null||$n===null||$n<0) return null;
    $amount=$n/$unit['divisor'];
    return ($amount>0&&$amount<0.01?'<0.01':number_format($amount,2,'.',',')).' '.$unit['label'];
}
function growthOwnerAnalyticsAllowanceReadable(string $metric,array $unit): ?string {
    $value=growthOwnerAnalyticsQuantityReadable($metric,growthOwnerAnalyticsFiniteSubtotal($unit));
    if ($value===null) return null;
    return $value.(($unit['exact_finite_total']??null)===null?' (partial subtotal)':'');
}
function growthOwnerAnalyticsAllowanceCharts(array $byMetric): string {
    $html='';
    foreach ($byMetric as $metric=>$periods) {
        $unit=growthOwnerAnalyticsQuantityUnit($metric);if ($unit===null) continue;
        $rows=[];
        foreach ($periods as $days=>$values) $rows[]=[$days.' days',[$values['current']??null,$values['previous']??null]];
        $html.=growthOwnerChartColumns(growthOwnerLabel($metric).' · known finite subtotal ('.$unit['label'].')',
            ['Current window','Previous window'],$rows,
            'Approximate '.$unit['label'].' axis; exact chart values in '.$unit['raw'].'. Separate allowance measure; overlapping windows are not additive. Missing quantity is not zero.',
            $unit['divisor'],$unit['raw']);
    }
    return $html===''?'<p class="muted">No comparable finite quantities to chart. Exact allowance evidence is below.</p>':$html;
}
function growthOwnerAnalyticsAllowance(array $source,array $route,string $csrf,?array $request,string $instance): string {
    if (($source['found']??null)===false||($source['identity_known']??null)===false)
        return '<p class="muted analytics-empty">No known customer evidence in this source scope.</p>'.growthOwnerDetails('Exact customer coverage',$source['coverage']??null);
    $rows=[];$unitsByMetric=[];$summary='';
    foreach ((array)($source['periods']??[]) as $period) {
        $p=(array)$period;
        foreach (['current','previous'] as $side) {
            $w=(array)($p[$side]??[]);$total=(array)($w['total']??[]);
            $summary.='<section class="allowance-window"><h3>'.growthOwnerEscape(($p['days']??'?').' days · '.ucfirst($side)).'</h3>'.
                '<p class="muted">'.growthOwnerEscape(growthOwnerAnalyticsWindow($w)).'</p><div class="analytics-report-stats">'.
                '<div><span>Retained service net (Toman)</span><strong>'.growthOwnerAnalyticsExact($total['retained_positive_service_net_toman']??null).'</strong></div>'.
                '<div><span>Positive events</span><strong>'.growthOwnerAnalyticsExact($total['positive_events']??null).'</strong></div></div>'.
                '<p class="muted">'.(($w['retained_financial_date_coverage_complete']??null)===true?'Retained financial date coverage complete.':'Retained financial date coverage incomplete or unknown.').' Observed evidence, not complete lifetime sales.</p></section>';
            foreach ((array)($total['units']??[]) as $metric=>$unit) {
                $u=(array)$unit;$row=['window_days'=>$p['days']??null,'window'=>$side,'start'=>$w['start']??null,'end_exclusive'=>$w['end_exclusive']??null,
                    'measure'=>$metric,'readable_finite_subtotal'=>growthOwnerAnalyticsAllowanceReadable($metric,$u),
                    'date_coverage'=>$w['retained_financial_date_coverage_complete']??null]+$u;
                $rows[]=$row;
                $unitsByMetric[$metric][$p['days']][$side]=growthOwnerAnalyticsFiniteSubtotal($u);
            }
        }
    }
    $html='<h3>Purchased allowance</h3><p class="muted">Known recorded original, effective and bonus allowance, not consumed traffic. Windows may overlap; do not add them. Unlimited, unknown and nonapplicable events remain separate from finite values. Readable GiB/days are approximate finite subtotals, not total allowance.</p>'.
        '<div class="allowance-windows">'.$summary.'</div>'.
        '<div class="analytics-visuals">'.growthOwnerAnalyticsAllowanceCharts($unitsByMetric).'</div>'.
        '<h3>Exact allowance by window</h3>'.growthOwnerReportEvidence('Show exact allowance table · '.count($rows).' rows',growthOwnerAnalyticsRecordTable($rows,['window_days'=>'Days','window'=>'Window','measure'=>'Measure','readable_finite_subtotal'=>'Readable finite subtotal (~GiB / days)','exact_finite_total'=>'Exact finite total (bytes / seconds)',
            'finite_total'=>'Known finite subtotal (bytes / seconds)','finite_events'=>'Finite events','unknown_events'=>'Unknown','unlimited_events'=>'Unlimited',
            'nonapplicable_events'=>'Nonapplicable','none_events'=>'None','finite_quantity_unknown_events'=>'Unknown quantity','date_coverage'=>'Date coverage']));
    foreach ((array)($source['periods']??[]) as $period) {
        $p=(array)$period;
        $html.='<details class="analytics-options"><summary>'.growthOwnerEscape($p['days']??'?').' days · windows, route and economic evidence</summary>'.
            growthOwnerReadable($p).'</details>';
    }
    if (is_array(((array)($source['page']??[]))['rows']??null)) {
        $page=(array)$source['page'];$html.='<h3>Customer retained purchase records</h3>'.growthOwnerAnalyticsRecordTable($page['rows'],growthOwnerAnalyticsColumns($page['rows'])).
            growthOwnerWorkspacePagination($route,$csrf,$request,$page,$instance);
    }
    return $html.growthOwnerDetails('Source coverage',$source['coverage']??null);
}
function growthOwnerAnalyticsCatalogueUnits(array $rows): array {
    foreach ($rows as &$row) {
        $row=(array)$row;
        foreach (['stored_duration_seconds'=>'duration_days','stored_volume_bytes'=>'volume_gib'] as $key=>$readable)
            $row[$readable]=growthOwnerAnalyticsQuantityReadable($key,$row[$key]??null);
    }
    unset($row);return $rows;
}
function growthOwnerAnalyticsCatalogue(array $route,string $csrf,?array $request,string $instance,array $source): string {
    $page=(array)($source['page']??[]);$rows=(array)($page['rows']??[]);
    return '<h3>Stored Native plans</h3><p class="muted">Stored catalogue, not a checkout quote. Active flags do not establish eligibility or provider availability. Stored zero volume is not inferred unlimited.</p>'.
        '<p class="muted">'.growthOwnerEscape($page['returned']??count($rows)).' returned'.(isset($source['matched'])?' of '.growthOwnerEscape($source['matched']):'').'</p>'.
        growthOwnerAnalyticsRecordTable(growthOwnerAnalyticsCatalogueUnits($rows),['plan_id'=>'Plan ID','title'=>'Plan','server_id'=>'Server ID','server_title'=>'Server',
            'category_title'=>'Category','duration_days'=>'Duration (~days)','stored_duration_seconds'=>'Exact seconds','volume_gib'=>'Volume (~GiB)','stored_volume_bytes'=>'Exact bytes',
            'stored_catalogue_price_toman'=>'Stored price (Toman)','raw_active_flag'=>'Stored active flag']).
        growthOwnerWorkspacePagination($route,$csrf,$request,$page,$instance);
}
function growthOwnerAnalyticsResults(array $route,string $csrf,?array $request,?array $result,bool $requestFailed=false): string {
    if ($result===null) return '<section class="analytics-result"><h2>Report results</h2><p class="muted">'.
        ($requestFailed?'No report was returned for this request. Correct the request or retry after resolving the error.':'Configure and run a report to load actual retained source evidence. No report has been run yet.').'</p></section>';
    $command=growthOwnerWorkspaceCommand($route);$html='<div class="analytics-results"><div class="analytics-results-heading"><h2>Results</h2><a class="analytics-adjust" href="#analytics-config">Adjust request</a></div>'.
        '<p class="notice" data-report-state role="status" hidden>Previous report. The edited settings have not been applied to these results.</p>';
    if (!($result['ok']??false)) $html.=growthOwnerNotice(isset($result['error'])?growthOwnerError($result):'Some source results are unavailable. Successful source evidence is retained below.',true);
    if ($command==='analytics'&&($trend=growthOwnerAnalyticsSourceTrend($result))!=='') $html.='<section class="analytics-result">'.$trend.'</section>';
    foreach ((array)($result['instances']??[]) as $key=>$source) {
        $s=(array)$source;$instance=(string)$key;
        $html.='<section class="analytics-result result-instance"><div class="panel-heading"><div><h2>'.growthOwnerEscape($s['name']??$instance).'</h2><p class="muted">'.growthOwnerEscape($instance).' · Source cutoff: '.growthOwnerOverviewTime($s['source_cutoff']??null).'</p></div></div>';
        if (isset($s['error'])) {
            $html.=growthOwnerNotice(growthOwnerError($s),true);
            if ($command==='analytics'&&(((array)$s['error'])['code']??null)==='analytics_result_changed') $html.=growthOwnerAnalyticsRestart($route,$csrf,$request,$instance);
        }
        if ($command==='analytics'&&isset($s['analytics'])) $html.=growthOwnerAnalyticsReport($route,$csrf,$request,$instance,(array)$s['analytics']);
        elseif ($command==='intelligence'&&isset($s['intelligence'])) $html.=growthOwnerAnalyticsIntelligence((array)$s['intelligence'],$result['cohort_days']??null,$instance);
        elseif ($command==='purchased_volume'&&isset($s['periods'])) $html.=growthOwnerAnalyticsAllowance($s,$route,$csrf,$request,$instance);
        elseif ($command==='catalogue'&&isset($s['page'])) $html.=growthOwnerAnalyticsCatalogue($route,$csrf,$request,$instance,$s);
        $html.=growthOwnerDetails('Source identity',array_intersect_key($s,array_flip(['instance','name','source_cutoff','source','source_id','schema','inventory','found','identity_known','customer_id']))).'</section>';
    }
    return $html.growthOwnerDetails('Interpretation limitations',$result['limitations']??[]).growthOwnerDetails('Response JSON',$result).'</div>';
}
function growthOwnerAnalyticsWorkspace(array $config,array $principal,array $route,string $csrf,?array $request,?array $result,array $submitted,bool $requestFailed=false): string {
    $command=growthOwnerWorkspaceCommand($route);$route['command']=$command;
    if ($request!==null&&($request['command']??null)===$command) {
        if (is_string($request['instance']??null)&&isset($principal['instances'][$request['instance']])) $route['instance']=$request['instance'];
        elseif (($request['instance']??null)===null) unset($route['instance']);
        if ($command==='analytics') {
            $q=growthOwnerAnalyticsQuery($request);
            if (is_string($q->dataset??null)&&is_string($q->mode??null)&&($variant=growthOwnerAnalyticsVariant($q->dataset,$q->mode))!==null) $route['variant']=$variant;
        }
    }
    $html='<div class="page-heading"><div><h1>Analytics</h1><p class="muted">Explore retained evidence with explicit source scope, time window and units.</p></div></div>'.
        growthOwnerWorkspaceTabs($route,'Analytics',growthOwnerWorkspaces()['analytics'][2]);
    $source=$route['instance']??array_key_first($principal['instances']);
    if (is_string($source)) $html.='<div class="actions">'.growthOwnerCampaignCall($csrf,$source,['operation'=>'list','mode'=>'trial'],'Trial reports · '.$source).
        growthOwnerLink('Compare experiments',['view'=>'campaigns','command'=>'experiment_review','instance'=>$source]).'</div>';
    $loaded=($result['ok']??false)===true;
    $form=growthOwnerAnalyticsConfiguration($config,$principal,$route,$csrf,$request,$submitted,$loaded);
    $results=growthOwnerAnalyticsResults($route,$csrf,$request,$result,$requestFailed);
    $scope=growthOwnerAppliedQuery($request,['dataset','mode','start','end_exclusive','timezone','days','customer_id','group_by','metrics','fields','filters','ranges','compare_to','active','limit','offset'],$result,$requestFailed);
    return $html.'<div class="analytics-layout'.($result===null?'':' has-results').'">'.$form.
        '<div class="analytics-main">'.$scope.$results.'</div></div>';
}
