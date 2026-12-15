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
function growthOwnerAnalyticsSchemaPart(array $schema,array $keys,array $values): string {
    $fields=array_intersect_key((array)$schema['properties'],array_fill_keys($keys,true));
    if (!$fields) return '';
    // Preserve registry field ordering and the original required semantics.
    return growthOwnerFormFields(array_replace($schema,['properties'=>(object)$fields,
        'required'=>array_values(array_intersect($schema['required']??[],array_keys($fields)))]),'ws',$values);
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
function growthOwnerAnalyticsConfiguration(array $config,array $principal,array $route,string $csrf,?array $request,array $submitted): string {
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
    $html='<details id="analytics-config" class="panel workspace-request analytics-config" open><summary><span>'.growthOwnerEscape($title).'</span><small>Read only</small></summary>';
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
            '<details class="analytics-options"><summary>Report presets</summary><p class="muted">Open a new configuration using the actual dataset and metric contract.</p><div class="analytics-presets">';
        foreach (growthOwnerAnalyticsPresets() as $key=>$template) {
            $target=array_intersect_key($route,['view'=>true,'command'=>true,'instance'=>true]);
            $target['variant']=growthOwnerAnalyticsVariant($template[1],'aggregate');$target['preset']=$key;
            $html.=growthOwnerLink($template[0],$target);
        }
        $html.='</div></details><p class="muted analytics-grain">'.growthOwnerEscape(growthAnalyticsDatasets()[$schema['properties']->dataset['enum'][0]]['grain']).'</p>';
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
        $html.=growthOwnerAnalyticsSchemaPart($schema,['start','end_exclusive','timezone','sequence_basis'],$values);
        $end=(new DateTimeImmutable('today',new DateTimeZone('UTC')))->getTimestamp();
        $html.='<div class="report-presets" data-report-presets hidden>';
        foreach ([7,30,90] as $days) $html.='<button type="button" class="secondary" data-report-start="'.gmdate('Y-m-d',$end-$days*86400).
            '" data-report-end="'.gmdate('Y-m-d',$end).'">'.$days.' days</button>';
        $html.='</div><p class="help">Presets select complete UTC days, ending at today 00:00 UTC (exclusive). Dates are UTC / exact epoch boundaries; timezone controls calendar grouping.</p>';
        foreach (['group_by','metrics','fields'] as $key) if (isset($p->$key))
            $html.='<details class="analytics-options"><summary>'.growthOwnerEscape(growthOwnerLabel($key)).'<small>'.growthOwnerEscape(growthOwnerAnalyticsSelectionSummary($values,$key)).'</small></summary>'.
                growthOwnerAnalyticsSchemaPart($schema,[$key],$values).'</details>';
        $html.='<details class="analytics-options"><summary>Filters &amp; comparison</summary>'.growthOwnerAnalyticsSchemaPart($schema,['filters','ranges','compare_to'],$values).'</details>'.
            '<details class="analytics-options"><summary>Advanced paging &amp; query echo</summary><p class="help">To run a different report, omit the previous result digest and offset, or open a new configuration.</p>'.
            growthOwnerAnalyticsSchemaPart($schema,['limit','offset','page_bytes','expected_result_sha256','query_echo'],$values).'</details>';
    } elseif ($schema!==null) {
        $primary=$command==='purchased_volume'?['customer_id','days','end_exclusive']:['plan_id','server_id','category_id','active'];
        $html.=growthOwnerAnalyticsSchemaPart($schema,$primary,$values);
        if ($command==='purchased_volume') $html.='<p class="help">Days are rolling lookback lengths. Each current period has its own equally long previous period; overlapping lengths are not additive. A blank end uses the actual source cutoff.</p>';
        $extra=array_diff(array_keys((array)$schema['properties']),$primary);
        if ($extra) $html.='<details class="analytics-options"><summary>Advanced details &amp; paging</summary>'.
            growthOwnerAnalyticsSchemaPart($schema,$extra,$values).'</details>';
    }
    $html.=growthOwnerHidden(['form_complete'=>'1']).'<p data-report-change role="status" class="muted" hidden>Settings changed. Run the report to apply them.</p>'.
        '<div class="form-footer"><button>'.($command==='catalogue'?'View catalogue':'Run report').'</button><span data-pending-status role="status" class="muted" hidden>Loading selected source evidence…</span></div></form>';
    $advanced=$request??['command'=>$command,'method'=>$method,'instance'=>$instance===''?null:$instance,
        'params'=>$command==='analytics'?['query'=>growthJson(growthOwnerAnalyticsDefaultQuery($schema,$route['preset']??null))]:[],'body'=>null];
    return $html.'<details class="advanced-request"><summary>Advanced request</summary><p class="muted">Exact typed request and schema; same dispatcher and authorization.</p>'.
        growthOwnerConsoleForm($config,$principal,array_replace($route,['view'=>'catalog']),$csrf,$advanced,$schema).'</details></details>';
}
function growthOwnerAnalyticsNumber(mixed $v): ?float {
    if (!is_int($v)&&!is_float($v)&&!(is_string($v)&&preg_match('/^[0-9]+$/D',$v))) return null;
    $n=(float)$v;return is_finite($n)&&$n>=0?$n:null;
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
function growthOwnerAnalyticsRecordTable(array $rows,array $columns,string $empty='No records returned in this scope.'): string {
    if (!$rows) return '<p class="muted analytics-empty">'.growthOwnerEscape($empty).'</p>';
    $html='<div class="table-wrap analytics-table" role="region" aria-label="Exact analytical data" tabindex="0"><table><thead><tr>';
    foreach ($columns as $key=>$label) $html.='<th scope="col">'.growthOwnerEscape($label).'</th>';
    $html.='<th scope="col">Details</th></tr></thead><tbody>';
    foreach ($rows as $row) {
        $row=(array)$row;$html.='<tr>';
        foreach ($columns as $key=>$label) $html.='<td>'.growthOwnerAnalyticsTableCells($row[$key]??null,$key).'</td>';
        $html.='<td>'.growthOwnerDetails('Exact record',$row).'</td></tr>';
    }
    return $html.'</tbody></table></div>';
}
function growthOwnerAnalyticsMetricLabel(string $metric): string {
    return match($metric) {
        'net_toman'=>'Retained service net (Toman)','positive_events'=>'Positive events','records'=>'Retained records',
        'distinct_known_accounts'=>'Distinct known accounts','retained_units'=>'Known retained units',
        'mean_gap_seconds'=>'Mean gap (seconds)','gap_net_pearson'=>'Gap / net correlation',
        default=>growthOwnerLabel($metric)
    };
}
// Shared quantitative presentation for Analytics consumers. Values and
// exact tables are separate from approximate SVG geometry.
function growthOwnerAnalyticsBars(string $title,array $points,string $note,bool $comparison=false): string {
    if (!$points) return '';
    $max=0.0;
    foreach ($points as $p) {
        foreach ($comparison?[$p[1],$p[2]??null]:[$p[1]] as $v) {
            $n=growthOwnerAnalyticsNumber($v);if ($n===null) return '';
            $max=max($max,$n);
        }
    }
    // An all-zero known series needs an exact table, not a large empty chart.
    if ($max===0.0) return '';
    $html='<figure class="analytics-chart"><figcaption><h3>'.growthOwnerEscape($title).'</h3><p class="muted">'.growthOwnerEscape($note).'</p></figcaption>';
    if ($comparison) $html.='<div class="analytics-legend"><span><i class="series-current"></i> Current window</span><span><i class="series-previous"></i> Comparison window</span></div>';
    $html.='<div class="metric-chart">';
    foreach ($points as $p) {
        $html.='<div class="analytics-bar-group"><strong class="analytics-group-label">'.growthOwnerEscape($p[0]).'</strong>';
        foreach ($comparison?[['Current',$p[1],'bar-fill'],['Comparison',$p[2],'analytics-previous-fill']]:[['',$p[1],'bar-fill']] as [$label,$v,$class]) {
            $width=$max>0?(float)$v/$max*100:0;
            $html.='<div class="analytics-bar-row"><span class="muted">'.growthOwnerEscape($label).'</span>'.
                '<svg aria-hidden="true" viewBox="0 0 100 8" preserveAspectRatio="none"><rect class="bar-track" width="100" height="8" rx="2"/>'.
                '<rect class="'.$class.'" width="'.number_format($width,6,'.','').'" height="8" rx="2"/></svg><strong>'.growthOwnerAnalyticsExact($v).'</strong></div>';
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
    $unit='';
    foreach (['E'=>1e18,'P'=>1e15,'T'=>1e12,'B'=>1e9,'M'=>1e6,'K'=>1e3] as $name=>$size)
        if ($v>=$size) {$v/=$size;$unit=$name;break;}
    if ($v<0.001||$v>=1e6) return sprintf('%.3g',$v).$unit;
    $precision=$v>=100?0:($v>=10?1:2);
    $text=number_format($v,$precision,'.',',');
    if (str_contains($text,'.')) $text=rtrim(rtrim($text,'0'),'.');
    return $text.$unit;
}
function growthOwnerAnalyticsLine(string $title,string $dimension,array $points,string $timezone,string $note): string {
    if (count($points)<2) return '';
    try {$tz=new DateTimeZone($timezone);}catch(Throwable){return '';}
    $series=[];$max=0.0;
    foreach ($points as [$label,$v]) {
        $bucket=growthOwnerAnalyticsBucket($dimension,(string)$label,$tz);$n=growthOwnerAnalyticsNumber($v);
        if ($bucket===null||$n===null||isset($series[$bucket[0]])) return '';
        $series[$bucket[0]]=['label'=>$label,'next'=>$bucket[1],'value'=>$n];$max=max($max,$n);
    }
    ksort($series,SORT_NUMERIC);$times=array_keys($series);$first=$times[0];$last=$times[count($times)-1];
    if ($last<=$first) return '';
    $upper=$max>0?$max:1;$x=static fn($t)=>92+($t-$first)/($last-$first)*502;
    $y=static fn($v)=>170-$v/$upper*142;
    $coord=static fn($n)=>number_format((float)$n,3,'.','');
    $html='<figure class="analytics-chart analytics-line"><figcaption><h3>'.growthOwnerEscape($title).'</h3><p class="muted">'.growthOwnerEscape($note.' · '.$timezone.' · Missing buckets are not zeros.').'</p></figcaption><div class="analytics-line-scroll" role="region" aria-label="Observed trend chart" tabindex="0">'.
        '<svg viewBox="0 0 660 218" aria-hidden="true" xmlns="http://www.w3.org/2000/svg">';
    foreach ([0,$upper/2,$upper] as $tick) {
        $yy=$coord($y($tick));$html.='<line class="analytics-axis" x1="92" x2="594" y1="'.$yy.'" y2="'.$yy.'"/>'.
            '<text class="analytics-axis-label" x="84" y="'.$coord($y($tick)+4).'" text-anchor="end">'.growthOwnerEscape(growthOwnerAnalyticsAxisLabel((float)$tick)).'</text>';
    }
    $previous=null;
    foreach ($series as $t=>$p) {
        if ($previous!==null&&$series[$previous]['next']===$t)
            $html.='<line class="analytics-series" x1="'.$coord($x($previous)).'" y1="'.$coord($y($series[$previous]['value'])).'" x2="'.$coord($x($t)).'" y2="'.$coord($y($p['value'])).'"/>';
        $html.='<circle class="analytics-point" cx="'.$coord($x($t)).'" cy="'.$coord($y($p['value'])).'" r="3.4"/>';
        $previous=$t;
    }
    foreach ([$first,$last] as $t) $html.='<text class="analytics-axis-label" x="'.$coord($x($t)).'" y="196" text-anchor="'.($t===$first?'start':'end').'">'.growthOwnerEscape($series[$t]['label']).'</text>';
    return $html.'</svg></div><p class="help">Axis labels are abbreviated; exact values and every observed bucket are in the table.<span class="analytics-scroll-hint"> Scroll the chart horizontally when needed.</span></p></figure>';
}
function growthOwnerAnalyticsMetricProjection(string $metric,mixed $value): mixed {
    $v=(array)$value;
    return match($metric) {
        'distinct_known_accounts'=>$v['observed']??null,'retained_units'=>$v['known']??null,
        'gap_net_pearson'=>null,
        default=>in_array($metric,GROWTH_PURCHASE_DIMENSIONS,true)?($v['finite_total']??null):$value
    };
}
function growthOwnerAnalyticsChartTitle(string $metric): string {
    return growthOwnerAnalyticsMetricLabel($metric).(in_array($metric,GROWTH_PURCHASE_DIMENSIONS,true)?' · known finite total':
        ($metric==='distinct_known_accounts'?' · observed':($metric==='retained_units'?' · known':'')));
}
function growthOwnerAnalyticsCharts(array $rows,array $data): string {
    if (count($rows)<2||!isset(((array)$rows[0])['dimensions'])) return '';
    $first=(array)$rows[0];$dims=(array)$first['dimensions'];if (!$dims) return '';
    $comparison=isset($data['comparison']);$page=(array)($data['page']??[]);
    $partial=($page['offset']??0)>0||($page['next_offset']??null)!==null||($page['returned']??null)!==($page['total']??null);
    $note=$partial?'Returned page only; not the full distribution.':'All returned groups for this source and query.';
    $metrics=array_keys((array)$first['metrics']);if (in_array('net_toman',$metrics,true)) $metrics=['net_toman',...array_diff($metrics,['net_toman'])];
    $charts=[];
    foreach ($metrics as $metric) {
        $points=[];$time=count($dims)===1?array_key_first($dims):null;
        foreach ($rows as $row) {
            $row=(array)$row;$d=(array)$row['dimensions'];$labels=[];
            foreach ($d as $key=>$v) $labels[]=($time===$key?'':growthOwnerLabel($key).': ').($v===null?'Unknown':(is_scalar($v)?(string)$v:growthJson($v)));
            $v=growthOwnerAnalyticsMetricProjection($metric,((array)$row['metrics'])[$metric]??null);
            $prev=growthOwnerAnalyticsMetricProjection($metric,((array)($row['previous_metrics']??[]))[$metric]??null);
            $points[]=[implode(' / ',$labels),$v,$prev];
        }
        $title=growthOwnerAnalyticsChartTitle($metric);
        $chart=!$comparison&&$time!==null?growthOwnerAnalyticsLine($title,$time,$points,(string)($data['timezone']??'UTC'),$note):'';
        if ($chart==='') $chart=growthOwnerAnalyticsBars($title,$points,$note,$comparison);
        if ($chart!=='') $charts[]=$chart;
    }
    if (!$charts) return '';
    $html=array_shift($charts);
    if ($charts) $html.='<details class="analytics-options"><summary>Other metric charts</summary>'.implode('',$charts).'</details>';
    return $html;
}
function growthOwnerAnalyticsTable(array $rows): ?string {
    if (!$rows) return null;
    $dimensions=[];$metrics=[];
    foreach ($rows as $row) {
        $row=(array)$row;if (!isset($row['dimensions'],$row['metrics'])) return null;
        foreach ((array)$row['dimensions'] as $key=>$v) $dimensions[$key]=true;
        foreach ((array)$row['metrics'] as $key=>$v) $metrics[$key]=true;
    }
    $html='<div class="table-wrap analytics-table" role="region" aria-label="Exact analytical data" tabindex="0"><table><thead><tr>';
    foreach (array_keys($dimensions) as $key) $html.='<th scope="col">'.growthOwnerEscape(growthOwnerLabel($key)).'</th>';
    foreach (array_keys($metrics) as $key) $html.='<th scope="col">'.growthOwnerEscape(growthOwnerAnalyticsMetricLabel($key)).'</th>';
    $html.='<th scope="col">Details</th></tr></thead><tbody>';
    foreach ($rows as $row) {
        $row=(array)$row;$html.='<tr>';
        foreach (array_keys($dimensions) as $key) $html.='<td>'.growthOwnerDisplayValue(((array)$row['dimensions'])[$key]??null,$key).'</td>';
        foreach (array_keys($metrics) as $key) {
            $value=((array)$row['metrics'])[$key]??null;$comparison=isset($row['previous_metrics']);
            $html.='<td>'.($comparison?'<small class="muted">Current</small>':'').growthOwnerAnalyticsTableCells($value);
            if ($comparison) $html.='<small class="muted analytics-metric-label">Comparison</small>'.growthOwnerAnalyticsTableCells(((array)$row['previous_metrics'])[$key]??null).
                '<small class="muted analytics-metric-label">Change</small>'.growthOwnerAnalyticsTableCells(((array)($row['change']??[]))[$key]??null);
            $html.='</td>';
        }
        $html.='<td>'.growthOwnerDetails('Exact record',$row).'</td></tr>';
    }
    return $html.'</tbody></table></div>';
}
function growthOwnerAnalyticsColumns(array $rows): array {
    $columns=[];
    foreach ($rows as $row) foreach ((array)$row as $key=>$value) $columns[$key]=growthOwnerLabel((string)$key);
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
        $c=(array)$data['comparison'];
        $html.='<div class="analytics-comparison"><h3>Comparison window</h3><p class="muted">'.growthOwnerEscape(growthOwnerAnalyticsWindow((array)($c['previous_window']??[]))).'</p>'.
            '<p class="muted">'.(($c['equal_elapsed_duration']??null)===true?'Equal elapsed duration.':'Unequal or unknown elapsed duration.').' '.(($c['overlapping_windows']??false)?'Windows overlap. ':'').'Same-source observed comparison, not causal attribution.</p>'.
            (array_key_exists('native_evidence_support',$data)?
                '<p class="analytics-coverage muted">Comparison retained records before filters: '.growthOwnerAnalyticsExact(((array)($c['previous_coverage']??[]))['retained_records_in_window']??null).
                ' · Matched observations: '.growthOwnerAnalyticsExact($c['previous_matched_observations']??null).'. Same Native proof limitations apply.</p>':'').
            growthOwnerAnalyticsCoverage((array)($c['previous_coverage']??[]),$dataset).
            growthOwnerDetails('Exact additive comparison totals',$c['additive_totals']??null).'</div>';
    }
    if ($aggregate) $html.=growthOwnerAnalyticsCharts($rows,$data);
    $html.=growthOwnerAnalyticsCoverage($coverage,$dataset,false);
    $html.='<h3>Report results</h3><p class="muted">Exact values · '.growthOwnerEscape($aggregate?'Groups':'Projected records').' · no cross-source deduplication</p>';
    if (!$rows) $html.='<p class="muted analytics-empty">No matching retained observations in this page and scope.</p>';
    else $html.=($aggregate?growthOwnerAnalyticsTable($rows):null)??growthOwnerAnalyticsRecordTable($rows,growthOwnerAnalyticsColumns($rows));
    if (($page['row_exceeds_byte_budget']??false)===true) $html.=growthOwnerNotice('A single row exceeds the requested byte budget; the exact row is retained.');
    $html.=growthOwnerWorkspacePagination($route,$csrf,$request,$page,$instance,$data['result_sha256']??null);
    return $html.growthOwnerDetails('Result identity & execution',array_diff_key($data,['page'=>true,'coverage'=>true,'comparison'=>true]));
}
function growthOwnerAnalyticsIntelligence(array $data,?array $horizons=null): string {
    $q=(array)($data['data_quality']??[]);
    $html='<p class="analytics-coverage"><strong>Current account and evidence coverage</strong> · These counts are not filtered by cohort follow-up days.</p><div class="overview-kpis analytics-kpis">';
    foreach (['customer_accounts'=>'Customer accounts','registered_accounts'=>'Known registration','history_review_accounts'=>'History review','eligible_observed_first_buy_accounts'=>'Eligible observed first BUY'] as $key=>$label)
        $html.=growthOwnerMetricCard($label,null,growthOwnerAnalyticsExact($q[$key]??null),null,'Current source-scoped retained evidence');
    $html.='</div><p class="muted">Registration and purchase stages are separately observed, not a nested conversion funnel. Unknown histories are not nonconversion.</p>'.
        growthOwnerDetails('Data quality evidence',$q);
    foreach (['registration_cohorts'=>'Registration cohorts','first_buy_cohorts'=>'First observed BUY cohorts'] as $key=>$label) {
        $signup=$key==='registration_cohorts';
        $days=$horizons??($signup?GROWTH_SIGNUP_HORIZONS:GROWTH_REPEAT_HORIZONS);
        $rows=(array)($data[$key]??[]);$flat=[];$points=[];
        $denominator=$signup?'mature_eligible':'mature_buyers';
        $observed=$signup?'observed_positive_buy':'observed_repeat_subscription';
        $totals=[];
        foreach ($rows as $row) {
            $row=(array)$row;$metric=$key==='registration_cohorts'?'registered_accounts':'observed_first_buy_accounts';
            $points[]=[$row['month_utc']??'Unknown',$row[$metric]??null];
            foreach ((array)($row['windows']??[]) as $w) {
                $w=(array)$w;$flat[]=array_diff_key($row,['windows'=>true])+$w;
                $d=$w['days'];
                if (!isset($totals[$d])) $totals[$d]=['eligible'=>0,'observed'=>0];
                $totals[$d]['eligible']=growthPurchaseAddExact($totals[$d]['eligible'],$w[$denominator]);
                $totals[$d]['observed']=growthPurchaseAddExact($totals[$d]['observed'],$w[$observed]);
            }
        }
        $html.='<h3>'.growthOwnerEscape($label).'</h3><p class="analytics-coverage"><strong>Applied follow-up: '.growthOwnerEscape(implode(', ',$days)).' days</strong> · '.
            ($signup?'From registration to first observed positive purchase.':'From first observed purchase to repeat subscription.').'</p><div class="overview-kpis analytics-kpis">';
        foreach ($days as $d) {
            $t=$totals[$d]??null;
            $rate=$t!==null&&$t['eligible']>0?number_format(100*(float)$t['observed']/(float)$t['eligible'],1).'%':'Not available';
            $caption=$t===null?'No cohort observations':growthOwnerAnalyticsExact($t['observed']).' of '.growthOwnerAnalyticsExact($t['eligible']).' mature eligible accounts';
            $html.=growthOwnerMetricCard($d.'-day observed rate',null,$rate,$caption,
                $t!==null&&$t['eligible']==0?'No mature eligible accounts; not a zero rate.':'Only eligible cohorts with sufficient elapsed follow-up.');
        }
        $html.='</div>'.growthOwnerAnalyticsLine($label.' · accounts by cohort month','month',$points,'UTC','Observed cohort sizes, independent of the chosen follow-up horizon.').
            growthOwnerAnalyticsRecordTable($flat,growthOwnerAnalyticsColumns($flat),'No retained cohort windows returned.');
    }
    $rows=(array)($data['monthly_sales']??[]);$html.='<h3>Monthly retained service sales</h3><p class="muted">All retained months, independent of cohort follow-up days. UTC month and route; undated and future buckets are not chronological observations. Distinct owner IDs cannot be added across rows.</p>'.
        growthOwnerAnalyticsRecordTable($rows,['period'=>'Period','route'=>'Route','operations'=>'Positive events','retained_positive_net'=>'Retained net (Toman)','distinct_owner_ids'=>'Distinct owner IDs']);
    foreach (['service_operation_stages'=>['Service operation stages','operations'],'payment_attempt_stages'=>['Payment attempt stages','attempts']] as $key=>[$label,$count]) {
        $rows=(array)($data[$key]??[]);$totals=[];
        foreach ($rows as $r) {
            $r=(array)$r;if (!is_int($r[$count]??null)) {$totals=[];break;}
            $stage=(string)($r['stage']??'Unknown');$totals[$stage]=growthPurchaseAddExact($totals[$stage]??0,$r[$count]);
        }
        $points=[];foreach ($totals as $stage=>$n) $points[]=[growthOwnerLabel($stage),$n];
        $html.='<h3>'.growthOwnerEscape($label).'</h3>'.growthOwnerAnalyticsBars($label.' · retained count',$points,'All retained records, independent of cohort follow-up days. Current retained stage, not a transition or conversion rate.').
            growthOwnerAnalyticsRecordTable($rows,growthOwnerAnalyticsColumns($rows));
    }
    return $html;
}
function growthOwnerAnalyticsAllowance(array $source,array $route,string $csrf,?array $request,string $instance): string {
    if (($source['found']??null)===false||($source['identity_known']??null)===false)
        return '<p class="muted analytics-empty">No known customer evidence in this source scope.</p>'.growthOwnerDetails('Exact customer coverage',$source['coverage']??null);
    $rows=[];$volume=[];$duration=[];$summary='';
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
                    'measure'=>$metric,'date_coverage'=>$w['retained_financial_date_coverage_complete']??null]+$u;
                $rows[]=$row;
                if ($side==='current') {
                    // A zero known subtotal is not a measured zero when
                    // the actual allowance is unknown. Only chart exact
                    // finite totals or a subtotal backed by finite events.
                    $v=$u['exact_finite_total']??((($u['finite_events']??0)>0)?($u['finite_total']??null):null);
                    if ($v===null) continue;
                    $point=[($p['days']??'?').' days · '.growthOwnerLabel($metric),$v];
                    if (str_ends_with($metric,'_bytes')) $volume[]=$point;else $duration[]=$point;
                }
            }
        }
    }
    $html='<h3>Purchased allowance</h3><p class="muted">Known recorded original, effective and bonus allowance, not consumed traffic. Windows may overlap; do not add them. Unlimited, unknown and nonapplicable events remain separate from finite values.</p>'.
        '<div class="allowance-windows">'.$summary.'</div>'.
        growthOwnerAnalyticsBars('Known finite volume (bytes)',$volume,'Current windows only; no implied complete total.').
        ($duration?'<details class="analytics-options"><summary>Duration chart</summary>'.(growthOwnerAnalyticsBars('Known finite duration (seconds)',$duration,'Current windows only; no implied complete total.')?:'<p class="muted">No nonzero comparable known finite duration to chart; exact values are below.</p>').'</details>':'').
        '<h3>Exact allowance by window</h3>'.growthOwnerAnalyticsRecordTable($rows,['window_days'=>'Days','window'=>'Window','measure'=>'Measure','exact_finite_total'=>'Exact finite total',
            'finite_total'=>'Known finite subtotal','finite_events'=>'Finite events','unknown_events'=>'Unknown','unlimited_events'=>'Unlimited',
            'nonapplicable_events'=>'Nonapplicable','none_events'=>'None','finite_quantity_unknown_events'=>'Unknown quantity','date_coverage'=>'Date coverage']);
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
function growthOwnerAnalyticsCatalogue(array $route,string $csrf,?array $request,string $instance,array $source): string {
    $page=(array)($source['page']??[]);$rows=(array)($page['rows']??[]);
    return '<h3>Stored Native plans</h3><p class="muted">Stored catalogue, not a checkout quote. Active flags do not establish eligibility or provider availability. Stored zero volume is not inferred unlimited.</p>'.
        '<p class="muted">'.growthOwnerEscape($page['returned']??count($rows)).' returned'.(isset($source['matched'])?' of '.growthOwnerEscape($source['matched']):'').'</p>'.
        growthOwnerAnalyticsRecordTable($rows,['plan_id'=>'Plan ID','title'=>'Plan','server_id'=>'Server ID','server_title'=>'Server',
            'category_title'=>'Category','stored_duration_seconds'=>'Duration (seconds)','stored_volume_bytes'=>'Volume (bytes)',
            'stored_catalogue_price_toman'=>'Stored price (Toman)','raw_active_flag'=>'Stored active flag']).
        growthOwnerWorkspacePagination($route,$csrf,$request,$page,$instance);
}
function growthOwnerAnalyticsResults(array $route,string $csrf,?array $request,?array $result): string {
    if ($result===null) return '<section class="analytics-result"><h2>Report results</h2><p class="muted">Configure and run a report to load actual retained source evidence. No report has been run yet.</p></section>';
    $command=growthOwnerWorkspaceCommand($route);$html='<div class="analytics-results"><div class="analytics-results-heading"><h2>Results</h2><a class="analytics-adjust" href="#analytics-config">Adjust request</a></div>'.
        '<p class="notice" data-report-state role="status" hidden>Previous report. The edited settings have not been applied to these results.</p>';
    if (!($result['ok']??false)) $html.=growthOwnerNotice(isset($result['error'])?growthOwnerError($result):'Some source results are unavailable. Successful source evidence is retained below.',true);
    foreach ((array)($result['instances']??[]) as $key=>$source) {
        $s=(array)$source;$instance=(string)$key;
        $html.='<section class="analytics-result result-instance"><div class="panel-heading"><div><h2>'.growthOwnerEscape($s['name']??$instance).'</h2><p class="muted">'.growthOwnerEscape($instance).' · Source cutoff: '.growthOwnerOverviewTime($s['source_cutoff']??null).'</p></div></div>';
        if (isset($s['error'])) {
            $html.=growthOwnerNotice(growthOwnerError($s),true);
            if ($command==='analytics'&&(((array)$s['error'])['code']??null)==='analytics_result_changed') $html.=growthOwnerAnalyticsRestart($route,$csrf,$request,$instance);
        }
        if ($command==='analytics'&&isset($s['analytics'])) $html.=growthOwnerAnalyticsReport($route,$csrf,$request,$instance,(array)$s['analytics']);
        elseif ($command==='intelligence'&&isset($s['intelligence'])) $html.=growthOwnerAnalyticsIntelligence((array)$s['intelligence'],$result['cohort_days']??null);
        elseif ($command==='purchased_volume'&&isset($s['periods'])) $html.=growthOwnerAnalyticsAllowance($s,$route,$csrf,$request,$instance);
        elseif ($command==='catalogue'&&isset($s['page'])) $html.=growthOwnerAnalyticsCatalogue($route,$csrf,$request,$instance,$s);
        $html.=growthOwnerDetails('Source identity',array_intersect_key($s,array_flip(['instance','name','source_cutoff','source','source_id','schema','inventory','found','identity_known','customer_id']))).'</section>';
    }
    return $html.growthOwnerDetails('Interpretation limitations',$result['limitations']??[]).growthOwnerDetails('Response JSON',$result).'</div>';
}
function growthOwnerAnalyticsWorkspace(array $config,array $principal,array $route,string $csrf,?array $request,?array $result,array $submitted): string {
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
    $form=growthOwnerAnalyticsConfiguration($config,$principal,$route,$csrf,$request,$submitted);
    $results=growthOwnerAnalyticsResults($route,$csrf,$request,$result);
    return $html.'<div class="analytics-layout">'.($result===null?$form.'<div class="analytics-main">'.$results.'</div>':'<div class="analytics-main">'.$results.'</div>'.$form).'</div>';
}
