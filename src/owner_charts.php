<?php
declare(strict_types=1);

/** Presentation only: exact values remain in the associated table. SVG
 * coordinates are approximate. No synthesized observations, aggregation of
 * overlapping groups, implicit source merging or business calculations. */
function growthOwnerChartNumber(mixed $v): ?float {
    if (!is_int($v)&&!is_float($v)&&!(is_string($v)&&preg_match('/^-?[0-9]+$/D',$v))) return null;
    $n=(float)$v;return is_finite($n)?$n:null;
}
function growthOwnerChartCoord(float|int $v): string {return number_format($v,3,'.','');}
function growthOwnerChartSeriesClass(int $i): string {return 'chart-series-'.($i%6);}
// Marker geometry and legend share the same shape mapping. An isolated
// point remains distinguishable without color or a connecting line.
function growthOwnerChartMarker(float $x,float $y,int $i,string $class,string $title=''): string {
    $c='growthOwnerChartCoord';$x0=$c($x);$y0=$c($y);$r=4.;
    $attrs=' class="'.growthOwnerEscape($class).'"';
    $point=static fn(float $a,float $b)=>$c($a).','.$c($b);
    $shape=match($i%6) {
        0=>['circle','cx="'.$x0.'" cy="'.$y0.'" r="3.6"'],
        1=>['rect','x="'.$c($x-$r).'" y="'.$c($y-$r).'" width="8" height="8"'],
        2=>['polygon','points="'.implode(' ',[$point($x,$y-$r-1),$point($x+$r+1,$y),$point($x,$y+$r+1),$point($x-$r-1,$y)]).'"'],
        3=>['polygon','points="'.implode(' ',[$point($x,$y-$r-1),$point($x+$r+1,$y+$r),$point($x-$r-1,$y+$r)]).'"'],
        4=>['polygon','points="'.implode(' ',[$point($x-$r-1,$y-$r),$point($x+$r+1,$y-$r),$point($x,$y+$r+1)]).'"'],
        default=>['path','d="M '.$c($x-5).' '.$c($y-1.5).' h 3.5 v -3.5 h 3 v 3.5 h 3.5 v 3 h -3.5 v 3.5 h -3 v -3.5 h -3.5 z"']
    };
    return '<'.$shape[0].$attrs.' '.$shape[1].'>'.($title===''?'':'<title>'.growthOwnerEscape($title).'</title>').'</'.$shape[0].'>';
}
function growthOwnerChartLegend(array $series,bool $markers=false): string {
    $html='<div class="analytics-legend chart-legend">';
    foreach (array_values($series) as $i=>$label)
        $html.='<span>'.($markers?'<svg viewBox="0 0 14 14" aria-hidden="true">'.growthOwnerChartMarker(7,7,$i,growthOwnerChartSeriesClass($i)).'</svg>':
            '<i class="'.growthOwnerChartSeriesClass($i).'"></i>').' '.growthOwnerEscape(($i+1).'. '.$label).'</span>';
    return $html.'</div>';
}
function growthOwnerChartHeading(string $kind,string $title,string $note): string {
    return '<figure class="analytics-chart '.$kind.'"><figcaption><h3>'.growthOwnerEscape($title).'</h3><p class="muted">'.growthOwnerEscape($note).'</p></figcaption>';
}
function growthOwnerChartScale(array $values): array {
    $lo=0.;$hi=0.;
    foreach ($values as $v) if (($n=growthOwnerChartNumber($v))!==null) {$lo=min($lo,$n);$hi=max($hi,$n);}
    if ($hi===$lo) $hi=1.;
    return [$lo,$hi];
}
function growthOwnerChartTable(array $labels,array $rows,string $caption): string {
    $html='<details class="chart-exact"><summary>'.growthOwnerEscape($caption).'</summary><div class="table-wrap chart-exact-table" role="region" aria-label="Exact chart values" tabindex="0"><table><thead><tr><th scope="col">Group</th>';
    foreach ($labels as $label) $html.='<th scope="col">'.growthOwnerEscape($label).'</th>';
    $html.='</tr></thead><tbody>';
    foreach ($rows as $row) {
        $html.='<tr><th scope="row">'.growthOwnerEscape($row[0]).'</th>';
        foreach ($labels as $i=>$label) $html.='<td>'.growthOwnerAnalyticsExact($row[1][$i]??null).'</td>';
        $html.='</tr>';
    }
    return $html.'</tbody></table></div></details>';
}
/** Each series supplies its own actual temporal labels. Unknown or absent
 * buckets break lines; a single observed point is meaningful and is marked.
 * Do not connect across missing buckets, even if another series has data. */
function growthOwnerChartTrend(string $title,string $dimension,array $series,string $timezone,string $note,bool $boundedPercentage=false): string {
    if (count($series)>6) {
        $html='';
        foreach ($series as $s) $html.=growthOwnerChartTrend($title.' · '.$s['label'],$dimension,[$s],$timezone,$boundedPercentage?$note:$note.' · Separate scale.',$boundedPercentage);
        return $html;
    }
    try {$tz=new DateTimeZone($timezone);}catch(Throwable){return '';}
    $all=[];$labels=[];$values=[];$sets=[];
    foreach (array_values($series) as $i=>$s) {
        $labels[]=$s['label'];$set=[];
        foreach ($s['points'] as $point) {
            [$label,$value]=$point;
            $b=growthOwnerAnalyticsBucket($dimension,(string)$label,$tz);
            if ($b===null||isset($set[$b[0]])) return '';
            $n=growthOwnerChartNumber($value);
            $set[$b[0]]=['next'=>$b[1],'value'=>$n,'exact'=>$point['display']??$value];
            $all[$b[0]]=(string)$label;
            if ($n!==null) $values[]=$n;
        }
        ksort($set,SORT_NUMERIC);$sets[]=$set;
    }
    if (!$values) return $boundedPercentage&&$all?'<p class="muted">'.growthOwnerEscape($title).' · No mature rate available.</p>':'';
    ksort($all,SORT_NUMERIC);$times=array_keys($all);$first=$times[0];$last=end($times);
    [$lo,$hi]=$boundedPercentage?[0.,100.]:growthOwnerChartScale($values);
    $x=static fn($t)=>$last===$first?343:92+($t-$first)/($last-$first)*502;
    $y=static fn($v)=>170-($v-$lo)/($hi-$lo)*142;
    $c='growthOwnerChartCoord';
    $html=growthOwnerChartHeading('analytics-line',$title,$note.' · '.$timezone.' · Missing buckets are not zeros.');
    if (count($labels)>1) $html.=growthOwnerChartLegend($labels,true);
    $html.='<div class="analytics-line-scroll" role="region" aria-label="Observed trend chart" tabindex="0"><svg viewBox="0 0 660 218" aria-hidden="true" xmlns="http://www.w3.org/2000/svg">';
    $ticks=array_unique([$lo,($lo+$hi)/2,0.,$hi],SORT_REGULAR);sort($ticks,SORT_NUMERIC);
    foreach ($ticks as $tick) {
        $yy=$c($y($tick));$html.='<line class="analytics-axis" x1="92" x2="594" y1="'.$yy.'" y2="'.$yy.'"/><text class="analytics-axis-label" x="84" y="'.$c($y($tick)+4).'" text-anchor="end">'.growthOwnerEscape(growthOwnerAnalyticsAxisLabel((float)$tick)).($boundedPercentage?'%':'').'</text>';
    }
    foreach ($sets as $i=>$set) {
        $previous=null;$class=count($sets)===1?'':' '.growthOwnerChartSeriesClass($i);
        foreach ($set as $t=>$p) {
            if ($p['value']===null) {$previous=null;continue;}
            if ($previous!==null&&$set[$previous]['next']===$t)
                $html.='<line class="analytics-series'.$class.'" x1="'.$c($x($previous)).'" y1="'.$c($y($set[$previous]['value'])).'" x2="'.$c($x($t)).'" y2="'.$c($y($p['value'])).'"/>';
            $html.=growthOwnerChartMarker($x($t),$y($p['value']),$i,'analytics-point'.$class,$labels[$i].' · '.$all[$t].' · '.(string)$p['exact']);
            $previous=$t;
        }
    }
    foreach (array_unique([$first,$last]) as $t) $html.='<text class="analytics-axis-label" x="'.$c($x($t)).'" y="196" text-anchor="'.($first===$last?'middle':($t===$first?'start':'end')).'">'.growthOwnerEscape($all[$t]).'</text>';
    $rows=[];
    foreach ($all as $t=>$label) {
        $values=[];foreach ($sets as $set) $values[]=$set[$t]['exact']??null;
        $rows[]=[$label,$values];
    }
    return $html.'</svg></div><p class="help">'.($boundedPercentage?'Rates are rounded. See observed counts and denominators below.':'Axis labels are abbreviated; exact observed values are below.').'<span class="analytics-scroll-hint"> Scroll the chart horizontally when needed.</span></p>'.
        growthOwnerChartTable($labels,$rows,$boundedPercentage?'Rates and exact counts':'Exact trend values').'</figure>';
}
/** Same-unit categorical series. Signed values share a visible zero
 * baseline. A missing value is not drawn; all exact cells remain available.
 * Horizontal presentation is retained for long/high-cardinality labels. */
function growthOwnerChartColumns(string $title,array $labels,array $rows,string $note,int $axisDivisor=1,?string $rawUnit=null,bool $boundedPercentage=false): string {
    if (!$rows||!$labels||count($labels)>6) return '';
    $values=[];foreach ($rows as $row) foreach ($row[1] as $v) if (($n=growthOwnerChartNumber($v))!==null) $values[]=$n/$axisDivisor;
    if (!$values) return '';
    if ($boundedPercentage&&(min($values)<0||max($values)>100)) return '';
    [$lo,$hi]=$boundedPercentage?[0.,100.]:growthOwnerChartScale($values);
    $step=max(76,22*count($labels)+12);$width=max(480,100+$step*count($rows));$plot=$width-110;
    $step=$plot/count($rows);$bw=min(30,($step-12)/count($labels));
    $y=static fn($v)=>155-($v-$lo)/($hi-$lo)*126;$zero=$y(0);$c='growthOwnerChartCoord';
    $html=growthOwnerChartHeading('analytics-columns',$title,$note).growthOwnerChartLegend($labels).
        '<div class="analytics-line-scroll" role="region" aria-label="Grouped column chart" tabindex="0"><svg viewBox="0 0 '.$width.' 215" aria-hidden="true" xmlns="http://www.w3.org/2000/svg">';
    $ticks=array_unique([$lo,($lo+$hi)/2,0.,$hi],SORT_REGULAR);sort($ticks,SORT_NUMERIC);
    foreach ($ticks as $tick) $html.='<line class="analytics-axis" x1="92" x2="'.($width-18).'" y1="'.$c($y($tick)).'" y2="'.$c($y($tick)).'"/><text class="analytics-axis-label" text-anchor="end" x="84" y="'.$c($y($tick)+4).'">'.growthOwnerEscape(growthOwnerAnalyticsAxisLabel((float)$tick)).'</text>';
    foreach (array_values($rows) as $i=>[$label,$vs]) {
        $mid=92+$step*($i+.5);
        foreach ($labels as $j=>$name) {
            $n=growthOwnerChartNumber($vs[$j]??null);if ($n===null) continue;
            $x=$mid-$bw*count($labels)/2+$j*$bw;$yy=$y($n/$axisDivisor);
            if ($n==0) $html.='<line class="chart-column-zero '.growthOwnerChartSeriesClass($j).'" x1="'.$c($x).'" x2="'.$c($x+$bw-2).'" y1="'.$c($zero).'" y2="'.$c($zero).'"/>';
            else $html.='<rect class="chart-column '.growthOwnerChartSeriesClass($j).'" x="'.$c($x).'" y="'.$c(min($zero,$yy)).'" width="'.$c($bw-2).'" height="'.$c(abs($zero-$yy)).'"/>';
        }
        // Long original category names remain in the exact chart table.
        $short=strlen((string)$label)>16?'#'.($i+1):$label;
        $html.='<text class="analytics-axis-label" x="'.$c($mid).'" y="178" text-anchor="middle">'.growthOwnerEscape($short).'</text>';
    }
    return $html.'</svg></div>'.growthOwnerChartTable($rawUnit===null?$labels:array_map(static fn($label)=>$label.' ('.$rawUnit.')',$labels),array_map(static fn($row,$i)=>[strlen((string)$row[0])>16?'#'.($i+1).' · '.$row[0]:$row[0],$row[1]],array_values($rows),array_keys(array_values($rows))),'Exact column values').'</figure>';
}
/** Only called with an established disjoint, complete returned partition
 * and additive nonnegative metric. Missing/negative/zero-total => table. */
function growthOwnerChartComposition(string $title,array $points,string $note,bool $rectangular=false): string {
    $total=0.;$seen=[];
    foreach ($points as [$label,$v]) {
        $n=growthOwnerChartNumber($v);
        if ($n===null||$n<0||isset($seen[(string)$label])) return '';
        $seen[(string)$label]=true;$total+=$n;
    }
    if ($total<=0||!is_finite($total)||count($points)<2||count($points)>6) return '';
    $c='growthOwnerChartCoord';$offset=0.;$labels=[];$rows=[];$ring='';$stack='';
    foreach (array_values($points) as $i=>[$label,$v]) {
        $share=(float)$v/$total*100;$class=growthOwnerChartSeriesClass($i);
        if ($share>0) {
            $ring.='<circle class="chart-donut-part '.$class.'" cx="64" cy="64" r="48" pathLength="100" stroke-dasharray="'.$c($share).' '.$c(100-$share).'" stroke-dashoffset="'.$c(-$offset).'" transform="rotate(-90 64 64)"/>';
            $stack.='<rect class="chart-stack-part '.$class.'" x="'.$c($offset).'" y="0" width="'.$c($share).'" height="10"/>';
        }
        $offset+=$share;$labels[]=$label.' · '.number_format($share,1).'%';$rows[]=[$label,[$v,number_format($share,1).'%']];
    }
    return growthOwnerChartHeading('analytics-composition',$title,$note.' · Shares of the returned observed total, rounded for display.').
        ($rectangular?'<svg class="chart-stack" viewBox="0 0 100 10" preserveAspectRatio="none" aria-hidden="true">'.$stack.'</svg>'.growthOwnerChartLegend($labels):
        '<div class="chart-composition-body"><svg class="chart-donut" viewBox="0 0 128 128" aria-hidden="true">'.$ring.'</svg>'.growthOwnerChartLegend($labels).'</div>').
        growthOwnerChartTable(['Exact value','Share'],$rows,'Exact composition values').'</figure>';
}
