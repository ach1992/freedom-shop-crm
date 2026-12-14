<?php
declare(strict_types=1);
require_once __DIR__.'/analytics.php';
require_once __DIR__.'/decision_native.php';

function growthAnalyticsInit(array $q): array {
    $d=growthAnalyticsDatasets()[$q['dataset']];
    $operational=$d['source']==='retained_operational_records';
    $selected=array_fill_keys(array_merge($q['fields']??[],$q['group_by']??[],array_keys($q['filters']),array_keys($q['ranges'])),true);
    if (in_array('native_reward_credits',$q['metrics']??[],true)) $selected['native_reward_credited_toman']=true;
    $profileFields=array_intersect_key(growthAnalyticsProfileFields(),$selected);
    $factFields=array_diff_key($d['fields'],array_flip(['year','month','iso_week','day','iso_weekday','hour']));
    foreach (array_keys($factFields) as $field)
        if (str_starts_with($field,'native_')&&!isset($selected[$field])) unset($factFields[$field]);
    $s=['profile_fields'=>$profileFields,'profiles'=>[],'query'=>$q,'timezone'=>new DateTimeZone($q['timezone']),'operational'=>$operational,
        'fact_fields'=>$factFields,
        'projection'=>growthAnalyticsProjection($q),'details_materialized'=>0,
        'filter_lookup'=>array_map(static fn($values)=>array_fill_keys(array_map('growthJson',$values),true),$q['filters']),
        'calendar_fields'=>array_values(array_intersect(['year','month','iso_week','day','iso_weekday','hour'],
            array_merge($q['fields']??[],$q['group_by']??[],array_keys($q['filters']),array_keys($q['ranges'])))),
        'units'=>array_values(array_intersect($q['metrics']??[],GROWTH_PURCHASE_DIMENSIONS)),
        'groups'=>[],'rows'=>[],'rows_json_bytes'=>2,'page_stopped'=>false,'row_exceeds_byte_budget'=>false,
        'matched'=>0,'hash'=>hash_init('sha256'),'sequence'=>null,
        'coverage'=>['positive_events_scanned'=>0,'uncertain_records_scanned'=>0,'positive_events_in_window'=>0,'undated_positive_events'=>0,'future_positive_events'=>0,
            'unknown_native_sale_in_window'=>0,
            'undated_uncertainty'=>0,'future_uncertainty'=>0,'uncertain_sales_before_end'=>0,
            'sequence_ineligible_owner_or_date'=>0,'sequence_outside_basis'=>0,
            'sequence_ambiguous_timestamp_events'=>0,'sequence_no_observed_predecessor'=>0]];
    if ($operational) $s['coverage']=['retained_records_scanned'=>0,'retained_records_in_window'=>0,
        'undated_records'=>0,'future_records'=>0];
    if ($q['mode']==='aggregate') $s['group_template']=growthAnalyticsGroup($s);
    if (isset($q['compare_to'])) {
        $prior=array_replace($q,array_intersect_key($q['compare_to'],array_flip(['start','end_exclusive'])));
        unset($prior['compare_to'],$prior['expected_result_sha256']);
        $s['comparison_state']=growthAnalyticsInit($prior);
    }
    return $s;
}
// Optional current-account dimensions reuse the P8 projection once per
// source snapshot, only when selected, grouped or filtered. Store just
// requested safe dimensions; both comparison windows use this same map.
function growthAnalyticsProfiles(array &$s,mysqli $db,string $query,?int $id,int $cutoff,array $inventory): void {
    $seen=0;$fields=$s['profile_fields'];
    growthDecisionProfileVisit($db,$query,$id,null,static function(array $r)use(&$s,&$seen,$fields,$cutoff):void {
        ++$seen;$p=growthCustomerProfile($r,$cutoff);$uid=$p['customer_id'];
        if ($uid===null) return;
        if (isset($s['profiles'][$uid])) throw new RuntimeException('analytics_profile_identity_mismatch');
        $values=[];foreach ($fields as $field=>$owner) $values[$field]=$p[$owner];
        $s['profiles'][$uid]=$values;
    });
    if (($id===null&&$seen!==$inventory['users'])||($id!==null&&$seen!==($id===0?0:1)))
        throw new RuntimeException('analytics_profile_inventory_mismatch');
    if (isset($s['comparison_state'])) $s['comparison_state']['profiles']=$s['profiles'];
}
function growthAnalyticsWindow(array $q,?int $ts): bool {
    return $ts!==null&&$ts>=$q['start']&&$ts<$q['end_exclusive'];
}
function growthAnalyticsProjected(array $s,array $f,?int $uid): array {
    $v=$f+['customer_id'=>$uid];
    if (!$s['calendar_fields']) return $v;
    $t=(new DateTimeImmutable('@'.$f['request_at']))->setTimezone($s['timezone']);
    foreach ($s['calendar_fields'] as $key) $v[$key]=match($key) {
        'year'=>$t->format('Y'),'month'=>$t->format('Y-m'),'iso_week'=>$t->format('o-\WW'),
        'day'=>$t->format('Y-m-d'),'iso_weekday'=>(int)$t->format('N'),'hour'=>(int)$t->format('G')
    };
    return $v;
}
function growthAnalyticsProject(array $row,array $keys): array {
    $v=[];foreach ($keys as $k) {
        if (!array_key_exists($k,$row)) throw new RuntimeException('analytics_fact_contract');
        $v[$k]=$row[$k];
    }
    return $v;
}
function growthAnalyticsGroup(array $s): array {
    if ($s['operational']) {
        $g=[];
        foreach ($s['query']['metrics'] as $metric) {
            if ($metric==='records') $g['records']=0;
            if ($metric==='native_reward_credits') $g['native_reward_credits']=['known_total_toman'=>null,'known_records'=>0,'unknown_records'=>0];
            if ($metric==='distinct_known_accounts') $g+=['_owners'=>[],'unknown_account_identity_events'=>0];
        }
        return $g;
    }
    $g=growthPurchaseEmptyGroup($s['units'],$s['query']['metrics']);
    if (array_intersect($s['query']['metrics'],['mean_gap_seconds','gap_net_pearson']))
        $g['_gap']=['n'=>0,'mean'=>0.0];
    if (in_array('gap_net_pearson',$s['query']['metrics'],true))
        $g['_gap']+=['net_mean'=>0.0,'gap_m2'=>0.0,'net_m2'=>0.0,'co_m2'=>0.0];
    return $g;
}
function growthAnalyticsEmit(array &$s,array $fact,?int $uid): void {
    $q=$s['query'];
    if ($s['projection']['customer_id']!==null&&$uid!==$s['projection']['customer_id']) return;
    $v=growthAnalyticsProjected($s,$fact,$uid);
    foreach ($s['filter_lookup'] as $k=>$values) if (!isset($values[growthJson($v[$k])])) return;
    foreach ($q['ranges'] as $k=>$r) {
        $n=$v[$k];if ($n===null||isset($r['min'])&&$n<$r['min']||isset($r['max'])&&$n>$r['max']) return;
    }
    ++$s['matched'];
    if ($q['mode']==='rows') {
        $row=growthAnalyticsProject($v,$q['fields']);
        $json=growthJson($row);hash_update($s['hash'],$json."\n");
        if ($s['matched']>$q['offset']) growthResultPageAppend($s,$row,$json);
        return;
    }
    $dims=growthAnalyticsProject($v,$q['group_by']);$key=growthJson((object)$dims);
    // The canonical key already contains the dimension tuple. Do not keep
    // another object or unrequested metric state for every result group.
    if (!isset($s['groups'][$key])) $s['groups'][$key]=$s['group_template'];
    $g=&$s['groups'][$key];
    if ($s['operational']) {
        if (isset($g['records'])) ++$g['records'];
        if (isset($g['native_reward_credits'])) {
            $r=&$g['native_reward_credits'];$credit=$fact['native_reward_credited_toman'];
            if ($credit===null) ++$r['unknown_records'];
            else {++$r['known_records'];$r['known_total_toman']=growthPurchaseAddExact($r['known_total_toman']??0,$credit);}
            unset($r);
        }
        if (isset($g['_owners'])) {
            if ($uid===null) ++$g['unknown_account_identity_events'];else $g['_owners'][$uid]=true;
        }
        return;
    }
    growthPurchaseAddFact($g,$fact,$uid);
    if (isset($g['_gap'])) {
        $gap=&$g['_gap'];$n=++$gap['n'];$x=(float)$fact['gap_seconds'];$dx=$x-$gap['mean'];
        $gap['mean']+=$dx/$n;
        if (isset($gap['net_mean'])) {
            $y=(float)$fact['net_toman'];$dy=$y-$gap['net_mean'];
            $gap['net_mean']+=$dy/$n;
            $gap['gap_m2']+=$dx*($x-$gap['mean']);$gap['net_m2']+=$dy*($y-$gap['net_mean']);
            $gap['co_m2']+=$dx*($y-$gap['net_mean']);
        }
    }
}

function growthAnalyticsPair(array &$s,array $later,array $earlier,int $uid): void {
    if (!growthAnalyticsWindow($s['query'],$later['at'])) return;
    if ($later['count']!==1||$earlier['count']!==1) {
        $s['coverage']['sequence_ambiguous_timestamp_events']+=$later['count'];return;
    }
    $f=$later['fact'];$p=$earlier['fact'];
    growthAnalyticsEmit($s,$f+['previous_plan_id'=>$p['plan_id'],'previous_server_id'=>$p['server_id'],
        'previous_route'=>$p['route'],'previous_request_at'=>$p['request_at'],
        'previous_source_kind'=>$p['source_kind'],'previous_event_id'=>$p['event_id'],
        'previous_account_attribution'=>$p['account_attribution'],'previous_net_toman'=>$p['net_toman'],
        'gap_seconds'=>$f['request_at']-$p['request_at']],$uid);
}
function growthAnalyticsFlushSequence(array &$s): void {
    $b=$s['sequence'];if ($b===null) return;
    if ($b['later']!==null) growthAnalyticsPair($s,$b['later'],$b['current'],$b['uid']);
    if (growthAnalyticsWindow($s['query'],$b['current']['at']))
        $s['coverage']['sequence_no_observed_predecessor']+=$b['current']['count'];
    $s['sequence']=null;
}
function growthAnalyticsObserveRow(array &$s,array $row,int $cutoff): void {
    $core=growthPurchaseCoreFact($row,$cutoff);[$fact,$uid]=$core;$p=$s['projection'];
    $need=$p['details']&&(growthAnalyticsWindow($s['query'],$fact['request_at'])||
        (isset($p['compare_to'])&&growthAnalyticsWindow($p['compare_to'],$fact['request_at'])))&&
        ($p['customer_id']===null||$p['customer_id']===$uid);
    // SQL and PHP must agree about projected evidence. Never silently
    // present a deliberately omitted quote as unavailable source evidence.
    if (growthUInt($row['_analytics_detail'])!==(int)$need) throw new RuntimeException('analytics_projection_mismatch');
    if ($need) {
        [$fact,$uid]=growthPurchaseFact($row,$cutoff,$core);
        ++$s['details_materialized'];
    }
    growthAnalyticsObserve($s,$row,$fact,$uid,$cutoff);
}
function growthAnalyticsObserve(array &$s,array $row,array $fact,?int $uid,int $cutoff): void {
    if (isset($s['comparison_state'])) growthAnalyticsObserve($s['comparison_state'],$row,$fact,$uid,$cutoff);
    $q=$s['query'];$ts=$fact['request_at'];$c=&$s['coverage'];++$c['positive_events_scanned'];
    if ($fact['date_status']==='undated') {++$c['undated_positive_events'];return;}
    if ($fact['date_status']==='future') {++$c['future_positive_events'];return;}
    $in=growthAnalyticsWindow($q,$ts);
    if ($in) ++$c['positive_events_in_window'];
    [$reason]=growthDecisionDisposition($uid===null?'missing':$fact['owner_status'],$ts,growthCustomerId($row['registered_at']),$cutoff);
    $fact['account_attribution']=$reason??($fact['owner_status']==='current'?'current_native':'compatible_legacy_uid');
    foreach ($s['profile_fields'] as $field=>$owner)
        $fact[$field]=$reason===null&&$uid!==null?($s['profiles'][$uid][$field]??null):null;
    if ($q['dataset']==='purchase_events') {if ($in) growthAnalyticsEmit($s,$fact,$uid);return;}
    if ($ts>=$q['end_exclusive']) return;
    if ($q['sequence_basis']==='subscription'&&!in_array($fact['route'],['buy','renew','auto'],true)) {
        if ($in) ++$c['sequence_outside_basis'];return;
    }
    if ($reason!==null) {if ($in) ++$c['sequence_ineligible_owner_or_date'];return;}
    // Native sequence mode orders by customer ID then descending date.
    // Only two timestamp buckets for one customer remain in memory.
    // Never fabricate the ordering of two events with the same date.
    if ($s['sequence']!==null&&$s['sequence']['uid']!==$uid) {
        if ($uid<$s['sequence']['uid']) throw new RuntimeException('analytics_sequence_order');
        growthAnalyticsFlushSequence($s);
    }
    $b=&$s['sequence'];
    if ($b===null) {$b=['uid'=>$uid,'later'=>null,'current'=>['at'=>$ts,'count'=>1,'fact'=>$fact]];return;}
    if ($ts>$b['current']['at']) throw new RuntimeException('analytics_sequence_order');
    if ($ts===$b['current']['at']) {++$b['current']['count'];$b['current']['fact']=null;return;}
    if ($b['later']!==null) growthAnalyticsPair($s,$b['later'],$b['current'],$uid);
    $b=['uid'=>$uid,'later'=>$b['current'],'current'=>['at'=>$ts,'count'=>1,'fact'=>$fact]];
}
function growthAnalyticsUncertainty(array &$s,array $row,int $cutoff): void {
    if (isset($s['comparison_state'])) growthAnalyticsUncertainty($s['comparison_state'],$row,$cutoff);
    ++$s['coverage']['uncertain_records_scanned'];
    $reason=$row['reason'];$ts=$row['ts']===null?null:growthCustomerSigned($row['ts']);
    if ($reason!=='unknown_native_sale') throw new RuntimeException('purchase_uncertainty_contract');
    if ($ts===null||$ts<=0) {++$s['coverage']['undated_uncertainty'];return;}
    if ($ts>$cutoff) {++$s['coverage']['future_uncertainty'];return;}
    if ($ts<$s['query']['end_exclusive']) ++$s['coverage']['uncertain_sales_before_end'];
    if (growthAnalyticsWindow($s['query'],$ts)) ++$s['coverage'][$reason.'_in_window'];
}
/** Normalize fixed Native projections without inventing absent dates,
 * status changes, ownership, financial amounts or missing references. */
function growthAnalyticsObserveOperational(array &$s,array $row,int $cutoff): void {
    if (isset($s['comparison_state'])) growthAnalyticsObserveOperational($s['comparison_state'],$row,$cutoff);
    $c=&$s['coverage'];++$c['retained_records_scanned'];
    $ts=$row['request_at']===null?null:growthCustomerSigned($row['request_at']);
    if ($ts===null||$ts<=0) {++$c['undated_records'];return;}
    if ($ts>$cutoff) {++$c['future_records'];return;}
    if (!growthAnalyticsWindow($s['query'],$ts)) return;
    ++$c['retained_records_in_window'];$fact=[];
    foreach ($s['fact_fields'] as $field=>$spec) {
        if (!array_key_exists($field,$row)) throw new RuntimeException('analytics_operational_fact_contract');
        $value=$row[$field];
        if ($spec['type']==='integer') {
            $value=$value===null?null:growthCustomerSigned($value);
            if (($spec['nullable']??false)&&$value!==null&&$value<($spec['minimum']??0)) $value=null;
        }
        if (!growthAnalyticsValue($value,$spec)) throw new RuntimeException('analytics_operational_fact_contract');
        $fact[$field]=$value;
    }
    growthAnalyticsEmit($s,$fact,$fact['customer_id']);
}
// Finalize each window independently; a second window does not change
// the retained-date/uncertainty semantics of the first.
function growthAnalyticsFinalizeWindow(array &$s): bool {
    if (!$s['operational']) growthAnalyticsFlushSequence($s);
    $c=&$s['coverage'];
    $complete=$s['operational']?$c['undated_records']===0:
        $c['undated_positive_events']===0&&$c['undated_uncertainty']===0&&$c['unknown_native_sale_in_window']===0;
    if ($s['operational']) {
        $c['record_date_coverage_complete']=$complete;
        $c['historical_event_population_complete']=null;
    } else {
        $c['financial_date_coverage_complete']=$complete;
        if ($s['query']['dataset']==='purchase_sequences') $c['sequence_population_complete']=null;
    }
    if ($s['query']['mode']==='aggregate'&&!$s['query']['group_by']&&!$s['groups'])
        $s['groups']['{}']=$s['group_template'];
    return $complete&&($s['operational']||$s['query']['dataset']==='purchase_events');
}
function growthAnalyticsFinishMetrics(array $q,array $g,bool $complete): array {
    $d=growthPurchaseFinishGroup($g+['units'=>[]],$complete);$m=[];
    foreach ($q['metrics'] as $metric) $m[$metric]=match($metric) {
        'records'=>$g['records'],
        'native_reward_credits'=>$g['native_reward_credits'],
        'positive_events'=>$d['positive_events'],
        'net_toman'=>$d['retained_positive_service_net_toman'],
        'distinct_known_accounts'=>['observed'=>$d['distinct_known_accounts'],'exact'=>$d['exact_retained_account_count']],
        'retained_units'=>['known'=>$d['known_retained_units'],'unknown_quantity_events'=>$d['unknown_retained_quantity_events']],
        'mean_gap_seconds'=>$g['_gap']['n']?$g['_gap']['mean']:null,
        'gap_net_pearson'=>$g['_gap']['n']>1&&$g['_gap']['gap_m2']>0&&$g['_gap']['net_m2']>0?
            max(-1.0,min(1.0,$g['_gap']['co_m2']/sqrt($g['_gap']['gap_m2'])/sqrt($g['_gap']['net_m2']))):null,
        default=>$d['units'][$metric]
    };
    return $m;
}
// Compare the already-finalized metric components. The exact signed
// product-sum owner also accepts wide retained decimal totals.
function growthAnalyticsComponent(array $values,array $spec): int|float|string|null {
    $v=$values[$spec['metric']];
    return $spec['component']===null?$v:$v[$spec['component']];
}
function growthAnalyticsPutComponent(array &$values,array $spec,array $value): void {
    if ($spec['component']===null) $values[$spec['metric']]=$value;
    else $values[$spec['metric']][$spec['component']]=$value;
}
function growthAnalyticsDelta(int|float|string|null $a,int|float|string|null $b,array $spec): int|float|string|null {
    if ($a===null||$b===null) return null;
    if ($spec['type']==='number'||(is_int($a)&&is_int($b))) return $a-$b;
    return growthPurchaseExact(growthEconomicProductSum([[$a],[(string)$b==='0'?0:'-'.(string)$b]]));
}
function growthAnalyticsRelative(int|float|string|null $delta,int|float|string|null $denominator): ?float {
    if ($delta===null||$denominator===null||(float)$denominator===0.0) return null;
    $ratio=(float)$delta/(float)$denominator;
    // JSON encodes negative floating-point zero as -0; the child report
    // decoder reads it as integer 0. Canonicalize mathematical zero before
    // hashing so the parent can verify the exact serialized page.
    return $ratio===0.0?0.0:$ratio;
}
function growthAnalyticsRankMagnitude(int|float|string|null $a,int|float|string|null $b): int {
    // Exact magnitude comparison for integer and decimal-string deltas;
    // do not use PHP's numeric-string float coercion on wide quantities.
    if ($a===null||$b===null) return ($a===null?0:1)<=>($b===null?0:1);
    if (is_float($a)||is_float($b)) return abs($a)<=>abs($b);
    $a=ltrim((string)$a,'-');$b=ltrim((string)$b,'-');
    return (strlen($a)<=>strlen($b))?:strcmp($a,$b);
}
function growthAnalyticsComparison(array &$s,bool $complete): array {
    $q=$s['query'];$p=&$s['comparison_state'];$pComplete=growthAnalyticsFinalizeWindow($p);
    $keys=array_values(array_unique([...array_keys($s['groups']),...array_keys($p['groups'])]));
    $components=growthAnalyticsComparisonComponents($q['metrics']);
    $additive=array_filter($components,static fn($v)=>$v['additive']);
    $sums=array_fill_keys(array_keys($additive),['current'=>0,'previous'=>0]);
    $rank=$q['compare_to']['rank_by'];$rankValues=[];
    $emptyCurrent=growthAnalyticsFinishMetrics($q,$s['group_template'],$complete);
    $emptyPrevious=growthAnalyticsFinishMetrics($q,$p['group_template'],$pComplete);
    foreach ($additive as $path=>$spec) {
        if (growthAnalyticsComponent($emptyCurrent,$spec)===null) $sums[$path]['current']=null;
        if (growthAnalyticsComponent($emptyPrevious,$spec)===null) $sums[$path]['previous']=null;
    }
    // Finalize each actual group once, releasing its distinct-account
    // accumulator instead of retaining a second map of finalized metrics.
    foreach ($keys as $key) {
        if (isset($s['groups'][$key])) $s['groups'][$key]=growthAnalyticsFinishMetrics($q,$s['groups'][$key],$complete);
        if (isset($p['groups'][$key])) $p['groups'][$key]=growthAnalyticsFinishMetrics($q,$p['groups'][$key],$pComplete);
        $current=$s['groups'][$key]??$emptyCurrent;$previous=$p['groups'][$key]??$emptyPrevious;
        foreach ($additive as $path=>$spec) {
            foreach (['current'=>$current,'previous'=>$previous] as $side=>$values) {
                $v=growthAnalyticsComponent($values,$spec);
                $sum=$sums[$path][$side];
                $sums[$path][$side]=$sum===null||$v===null?null:growthPurchaseAddExact($sum,$v);
            }
        }
        if ($rank!==null) {
            $spec=$components[$rank];
            $rankValues[$key]=growthAnalyticsDelta(growthAnalyticsComponent($current,$spec),growthAnalyticsComponent($previous,$spec),$spec);
        }
    }
    $totals=[];$totalDeltas=[];
    foreach ($additive as $path=>$spec) {
        $a=$sums[$path]['current'];$b=$sums[$path]['previous'];$delta=growthAnalyticsDelta($a,$b,$spec);
        $totalDeltas[$path]=$delta;
        growthAnalyticsPutComponent($totals,$spec,['current'=>$a,'previous'=>$b,'absolute'=>$delta,'relative'=>growthAnalyticsRelative($delta,$b)]);
    }
    if ($rank===null) sort($keys,SORT_STRING);
    else usort($keys,static fn(string $a,string $b):int=>growthAnalyticsRankMagnitude($rankValues[$b],$rankValues[$a])?:strcmp($a,$b));
    $index=0;
    foreach ($keys as $key) {
        $current=$s['groups'][$key]??$emptyCurrent;
        $previous=$p['groups'][$key]??$emptyPrevious;
        $changes=[];
        foreach ($components as $path=>$spec) {
            $a=growthAnalyticsComponent($current,$spec);$b=growthAnalyticsComponent($previous,$spec);
            $delta=$rank===$path?$rankValues[$key]:growthAnalyticsDelta($a,$b,$spec);
            $change=['absolute'=>$delta,'relative'=>$spec['relative']?growthAnalyticsRelative($delta,$b):null];
            if ($spec['additive']) $change['contribution_to_total_change']=growthAnalyticsRelative($delta,$totalDeltas[$path]);
            growthAnalyticsPutComponent($changes,$spec,$change);
        }
        $row=['dimensions'=>json_decode($key,false,512,JSON_THROW_ON_ERROR),'metrics'=>$current,
            'previous_metrics'=>$previous,'change'=>(object)$changes];
        $json=growthJson($row);hash_update($s['hash'],$json."\n");
        if ($index++>=$q['offset']) growthResultPageAppend($s,$row,$json);
    }
    $previousWindow=['start'=>$p['query']['start'],'end_exclusive'=>$p['query']['end_exclusive']];
    return ['total'=>count($keys),'previous_window'=>$previousWindow,'previous_coverage'=>$p['coverage'],
        'previous_matched_observations'=>$p['matched'],'rank_by'=>$rank,'additive_totals'=>(object)$totals,
        'equal_elapsed_duration'=>$q['end_exclusive']-$q['start']===$previousWindow['end_exclusive']-$previousWindow['start'],
        'overlapping_windows'=>$q['start']<$previousWindow['end_exclusive']&&$previousWindow['start']<$q['end_exclusive'],
        'basis'=>'observed_retained_same_source_snapshot_not_causal_driver',
        'absent_group_basis'=>'zero_observed_not_proof_of_no_unretained_events'];
}
function growthAnalyticsFinish(array &$s): array {
    $q=$s['query'];$metricComplete=growthAnalyticsFinalizeWindow($s);$c=$s['coverage'];
    $total=$s['matched'];$comparison=null;
    if (isset($s['comparison_state'])) {
        $comparison=growthAnalyticsComparison($s,$metricComplete);$total=$comparison['total'];
    } elseif ($q['mode']==='aggregate') {
        ksort($s['groups'],SORT_STRING);$total=count($s['groups']);$index=0;
        foreach ($s['groups'] as $key=>$g) {
            $row=['dimensions'=>json_decode($key,false,512,JSON_THROW_ON_ERROR),'metrics'=>growthAnalyticsFinishMetrics($q,$g,$metricComplete)];
            $json=growthJson($row);hash_update($s['hash'],$json."\n");
            if ($index++>=$q['offset']) growthResultPageAppend($s,$row,$json);
        }
    }
    $semantics=growthAnalyticsSemantics($q);
    hash_update($s['hash'],growthJson($comparison===null?[$semantics,$c,$total,$s['matched']]:[$semantics,$c,$total,$s['matched'],$comparison]));
    if (isset($s['native_evidence_support'])) hash_update($s['hash'],growthJson($s['native_evidence_support']));
    if (isset($s['native_reward_support'])) hash_update($s['hash'],growthJson($s['native_reward_support']));
    $digest=hash_final($s['hash']);
    $expected=$q['expected_result_sha256']??null;
    $returned=count($s['rows']);$next=$q['offset']<$total?$q['offset']+$returned:$total;
    $page=$expected!==null&&!hash_equals($expected,$digest)?null:
        ['limit'=>$q['limit'],'offset'=>$q['offset'],'returned'=>$returned,'total'=>$total,
            'next_offset'=>$next<$total?$next:null,'rows'=>$s['rows'],
            'byte_budget'=>$q['page_bytes']??null,'rows_json_bytes'=>$s['rows_json_bytes'],
            'rows_sha256'=>hash('sha256',growthJson($s['rows'])),'row_exceeds_byte_budget'=>$s['row_exceeds_byte_budget']];
    return ['dataset'=>$q['dataset'],'mode'=>$q['mode'],'window'=>['start'=>$q['start'],'end_exclusive'=>$q['end_exclusive']],
        'timezone'=>$q['timezone'],'coverage'=>$c,'matched_observations'=>$s['matched'],'result_sha256'=>$digest,
        'page'=>$page,
        'ordering'=>$comparison!==null&&$comparison['rank_by']!==null?'descending_absolute_change_then_dimension_key':($q['mode']==='aggregate'?'canonical_dimension_json_key':($s['operational']?'native_ascending_record_id':($q['dataset']==='purchase_events'?'native_descending_date_source_event':'customer_then_descending_observed_pair_date'))),
        'execution'=>['source_projection'=>$s['operational']?'retained_record_projection':($s['projection']['details']?'windowed_detail':'core_only'),
            'detail_facts_materialized'=>$s['details_materialized']],
        'peak_child_memory_bytes'=>memory_get_peak_usage(true)]+($comparison===null?[]:['comparison'=>$comparison])+
        (isset($s['native_evidence_support'])?['native_evidence_support'=>$s['native_evidence_support']]:[])+
        (isset($s['native_reward_support'])?['native_reward_support'=>$s['native_reward_support']]:[]);
}
