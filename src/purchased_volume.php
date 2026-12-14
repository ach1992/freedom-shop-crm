<?php
declare(strict_types=1);
require_once __DIR__.'/economics.php';
require_once __DIR__.'/native_source.php';
require_once __DIR__.'/intelligence.php';

const GROWTH_PURCHASE_ECONOMIC_FIELDS=[...GROWTH_DIRECT_COST_FIELDS,'service_reward_toman','acquisition_toman','acquired_accounts','capacity_positive_service_events'];
const GROWTH_PURCHASE_ROUTES=['buy','renew','auto','volume','time'];
const GROWTH_PURCHASE_DIMENSIONS=['purchased_volume_bytes','effective_volume_bytes','bonus_volume_bytes',
    'purchased_duration_seconds','effective_duration_seconds','bonus_duration_seconds'];

function growthPurchaseWindows(array $days,int $end): array {
    $out=[];
    foreach ($days as $d) {
        // Two comparable elapsed windows, using the representable native
        // integer time domain rather than an arbitrary horizon cap.
        $seconds=$d*86400;
        if (!is_int($seconds)||$seconds>intdiv(PHP_INT_MAX,2))
            throw new RuntimeException('purchase_invalid_window');
        $start=$end-$seconds;$prev=$start-$seconds;
        $out[]=['days'=>$d,'current'=>['start'=>$start,'end_exclusive'=>$end],
            'previous'=>['start'=>$prev,'end_exclusive'=>$start]];
    }
    return $out;
}
function growthPurchaseInput(mixed $raw,?string $selected): array {
    if ($raw===null) $raw=new stdClass();
    if (is_string($raw)) {
        try {$raw=json_decode($raw,false,512,JSON_THROW_ON_ERROR);}catch(JsonException){throw new RuntimeException('purchase_invalid_query');}
    }
    if (!$raw instanceof stdClass||array_diff(array_keys(get_object_vars($raw)),['customer_id','days','end_exclusive','limit','offset','costs']))
        throw new RuntimeException('purchase_invalid_query');
    $id=$raw->customer_id??null;$end=$raw->end_exclusive??null;
    if ($id!==null&&(!is_int($id)||$id<1)) throw new RuntimeException('customer_invalid_id');
    if ($end!==null&&(!is_int($end)||$end<1)) throw new RuntimeException('purchase_invalid_window');
    $days=$raw->days??[30,90,180,365];
    if (!is_array($days)||!array_is_list($days)||!$days) throw new RuntimeException('purchase_invalid_window');
    foreach ($days as $d) if (!is_int($d)||$d<1||$d>intdiv(PHP_INT_MAX,172800))
        throw new RuntimeException('purchase_invalid_window');
    $days=growthCohortDays($days);
    $limit=$raw->limit??50;$offset=$raw->offset??0;
    if (!is_int($limit)||$limit<1||!is_int($offset)||$offset<0)
        throw new RuntimeException('customer_invalid_page');
    if ($id===null&&(property_exists($raw,'limit')||property_exists($raw,'offset')))
        throw new RuntimeException('purchase_page_requires_customer');
    $costs=$raw->costs??[];
    if (!is_array($costs)||!array_is_list($costs)) throw new RuntimeException('purchase_invalid_costs');
    if (($id!==null||$costs)&&$selected===null) throw new RuntimeException('purchase_instance_required');
    if ($costs&&$end===null) throw new RuntimeException('purchase_costs_require_exact_window');
    $normalized=[];$available=[];
    if ($end!==null) foreach (growthPurchaseWindows($days,$end) as $w)
        foreach (['current','previous'] as $key) $available[$w[$key]['start'].':'.$w[$key]['end_exclusive']]=true;
    foreach ($costs as $period) {
        growthEconomicShape($period,['start','end_exclusive','entries']);
        $start=$period->start??null;$to=$period->end_exclusive??null;
        if (!is_int($start)||!is_int($to)||!isset($available[$start.':'.$to])||isset($normalized[$start.':'.$to]))
            throw new RuntimeException('purchase_cost_window_mismatch');
        growthEconomicShape($period->entries??null,GROWTH_PURCHASE_ECONOMIC_FIELDS);
        $entries=[];
        foreach (get_object_vars($period->entries) as $field=>$entry) {
            growthEconomicShape($entry,['value','kind','evidence_ref']);
            $value=growthEconomicNumber($entry->value??null);
            $kind=$entry->kind??null;
            if ($value===null||!in_array($kind,['actual','estimate'],true))
                throw new RuntimeException('purchase_invalid_cost_evidence');
            $entries[$field]=['value'=>$value,'kind'=>$kind,'evidence_ref'=>growthEconomicString($entry->evidence_ref??null)];
        }
        ksort($entries,SORT_STRING);
        $normalized[$start.':'.$to]=['start'=>$start,'end_exclusive'=>$to,'entries'=>$entries];
    }
    ksort($normalized,SORT_STRING);
    return ['customer_id'=>$id,'days'=>$days,'end_exclusive'=>$end,'limit'=>$limit,'offset'=>$offset,'costs'=>array_values($normalized)];
}

// Explicit exact integer arithmetic for retained units; a valid native
// per-unit value times retained quantity, or a period sum, can exceed BIGINT.
// Use the existing exact economic product implementation for large products.
// JSON uses integers when representable and canonical decimal strings otherwise.
function growthPurchaseExact(string $n): int|string {
    $i=(int)$n;return (string)$i===$n?$i:$n;
}
function growthPurchaseMultiply(int $a,int $b): int|string {
    $n=$a*$b;
    return is_int($n)?$n:growthPurchaseExact(growthEconomicProductSum([[$a,$b]]));
}
function growthPurchaseAddExact(int|string $a,int|string $b): int|string {
    if (is_int($a)&&is_int($b)&&is_int($n=$a+$b)) return $n;
    $a=(string)$a;$b=(string)$b;$i=strlen($a)-1;$j=strlen($b)-1;$carry=0;$out='';
    while ($i>=0||$j>=0||$carry) {
        $n=$carry+($i>=0?(int)$a[$i--]:0)+($j>=0?(int)$b[$j--]:0);
        $out.=strval($n%10);$carry=intdiv($n,10);
    }
    return growthPurchaseExact(strrev($out));
}
function growthPurchaseUnit(string $state,?int $perUnit,?int $quantity): array {
    if ($state==='finite'&&($perUnit===null||$perUnit<=0)) throw new RuntimeException('purchase_unit_contract');
    return ['state'=>$state,'per_unit'=>$perUnit,'retained_total'=>$state==='finite'&&$quantity!==null?
        growthPurchaseMultiply($perUnit,$quantity):($state==='none'||$state==='nonapplicable'?0:null)];
}
function growthPurchaseEmptyGroup(?array $dimensions=null,?array $metrics=null): array {
    $unit=['finite_total'=>0,'finite_events'=>0,'unknown_events'=>0,'unlimited_events'=>0,
        'nonapplicable_events'=>0,'none_events'=>0,'finite_quantity_unknown_events'=>0,'finite_matched_net_toman'=>0];
    // Existing P10/P11 consumers keep their complete accumulator. Semantic
    // consumers allocate only the requested scalar/identity/unit metrics.
    $g=['positive_events'=>0,'retained_positive_service_net_toman'=>0,'known_retained_units'=>0,
        'unknown_retained_quantity_events'=>0,'missing_current_owner_events'=>0,'legacy_uid_only_events'=>0,'unknown_account_identity_events'=>0,
        'units'=>array_fill_keys($dimensions??GROWTH_PURCHASE_DIMENSIONS,$unit),'_owners'=>[]];
    if ($metrics===null) return $g;
    $keys=['units'];
    foreach ($metrics as $metric) array_push($keys,...match($metric) {
        'positive_events'=>['positive_events'],
        'net_toman'=>['retained_positive_service_net_toman'],
        'retained_units'=>['known_retained_units','unknown_retained_quantity_events'],
        'distinct_known_accounts'=>['unknown_account_identity_events','_owners'],
        default=>[]
    });
    return array_intersect_key($g,array_fill_keys($keys,true));
}
function growthPurchaseAddFact(array &$g,array $fact,?int $uid): void {
    $net=$fact['net_toman'];
    if (isset($g['positive_events'])) ++$g['positive_events'];
    if (isset($g['retained_positive_service_net_toman']))
        $g['retained_positive_service_net_toman']=growthAdd($g['retained_positive_service_net_toman'],$net);
    if (isset($g['known_retained_units'])) {
        $q=$fact['aggregation_quantity'];
        if ($q===null) ++$g['unknown_retained_quantity_events'];
        else $g['known_retained_units']=growthAdd($g['known_retained_units'],$q);
    }
    if (isset($g['missing_current_owner_events'])&&in_array($fact['owner_status'],['missing','different_native_owner'],true)) ++$g['missing_current_owner_events'];
    if (isset($g['legacy_uid_only_events'])&&$fact['owner_status']==='legacy_uid_only') ++$g['legacy_uid_only_events'];
    if (isset($g['_owners'])) {
        if ($uid===null) ++$g['unknown_account_identity_events'];else $g['_owners'][$uid]=true;
    }
    foreach ($g['units'] as $name=>&$u) {
        $v=$fact['units'][$name]??null;
        // Synthetic and legacy consumers can omit a dimension; preserve
        // the existing accumulation contract for dimensions actually present.
        if ($v===null) continue;
        ++$u[$v['state'].'_events'];
        if ($v['state']==='finite') {
            if ($v['retained_total']===null) ++$u['finite_quantity_unknown_events'];
            else {
                $u['finite_total']=growthPurchaseAddExact($u['finite_total'],$v['retained_total']);
                $u['finite_matched_net_toman']=growthAdd($u['finite_matched_net_toman'],$net);
            }
        }
    }
    unset($u);
}
function growthPurchaseFinishGroup(array $g,bool $financeComplete): array {
    if (isset($g['_owners'])) {
        $g['distinct_known_accounts']=count($g['_owners']);unset($g['_owners']);
        $g['exact_retained_account_count']=$g['unknown_account_identity_events']===0&&$financeComplete?$g['distinct_known_accounts']:null;
        if (isset($g['retained_positive_service_net_toman']))
            $g['observed_net_per_known_paying_account_toman']=$g['distinct_known_accounts']&&$g['unknown_account_identity_events']===0?
                $g['retained_positive_service_net_toman']/$g['distinct_known_accounts']:null;
    }
    foreach ($g['units'] as &$u) {
        $u['exact_finite_total']=$financeComplete&&$u['unknown_events']===0&&$u['finite_quantity_unknown_events']===0?
            $u['finite_total']:null;
        $u['retained_unit_evidence_complete']=$u['unknown_events']===0&&$u['finite_quantity_unknown_events']===0;
    }
    unset($u);
    $v=$g['units']['purchased_volume_bytes']??null;
    // Bundle value divided only by matched finite purchased allowance;
    // not marginal price or actual consumed traffic.
    $g['matched_positive_net_per_purchased_gib_toman']=$v!==null&&$v['finite_total']>0?
        $v['finite_matched_net_toman']*1073741824/(float)$v['finite_total']:null;
    return $g;
}
function growthPurchaseEconomic(array $group,array $entries,bool $financeComplete): array {
    $values=[];
    foreach (GROWTH_PURCHASE_ECONOMIC_FIELDS as $f) $values[$f]=$entries[$f]['value']??null;
    $net=$group['retained_positive_service_net_toman'];
    $cost=$direct=$afterAcquisition=null;
    $terms=[];$allCosts=true;
    foreach (GROWTH_DIRECT_COST_FIELDS as $f) {
        if ($values[$f]===null) {$allCosts=false;break;}
        $terms[]=[$values[$f]];
    }
    if ($allCosts) {
        // Use the same exact economic arithmetic for money wider than
        // the native integer sum, without changing the existing P4 model.
        $baseCost=growthPurchaseExact(growthEconomicProductSum($terms));
        if ($values['service_reward_toman']!==null) $terms[]=[$values['service_reward_toman']];
        $cost=growthPurchaseExact(growthEconomicProductSum($terms));
        $terms=array_map(static fn($t)=>[-$t[0]],$terms);$terms[]=[$net];
        $direct=growthPurchaseExact(growthEconomicProductSum($terms));
        if ($values['acquisition_toman']!==null)
            $afterAcquisition=growthPurchaseExact(growthEconomicProductSum([...$terms,[-$values['acquisition_toman']]]));
    }
    $directEstimated=false;
    foreach ([...GROWTH_DIRECT_COST_FIELDS,'service_reward_toman'] as $f) if (($entries[$f]['kind']??null)==='estimate') $directEstimated=true;
    $acquisitionEstimated=($entries['acquisition_toman']['kind']??null)==='estimate';
    $capacity=$values['capacity_positive_service_events'];
    return ['inputs'=>(object)$entries,'unknown_inputs'=>array_keys(array_filter($values,static fn($v)=>$v===null)),
        'financial_coverage_complete'=>$financeComplete,'direct_cost_toman'=>$cost,
        'direct_cost_excluding_separate_reward_toman'=>$baseCost??null,
        'service_reward_toman'=>$values['service_reward_toman'],
        'service_reward_cost_basis'=>$values['service_reward_toman']===null?'not_separately_stated_in_declared_cost_model':$entries['service_reward_toman']['kind'],
        'direct_cost_basis'=>$cost===null?'unknown':($directEstimated?'includes_estimate':'supplied_actual'),
        'retained_contribution_before_acquisition_toman'=>$direct,
        'retained_contribution_after_acquisition_toman'=>$afterAcquisition,
        'contribution_basis'=>$afterAcquisition===null?'unknown':($directEstimated||$acquisitionEstimated?'includes_estimate':'supplied_actual'),
        'contribution_per_known_paying_account_toman'=>$afterAcquisition!==null&&$group['distinct_known_accounts']>0&&
            $group['unknown_account_identity_events']===0?(float)$afterAcquisition/$group['distinct_known_accounts']:null,
        'cac_toman'=>$values['acquisition_toman']!==null&&($values['acquired_accounts']??0)>0?
            $values['acquisition_toman']/$values['acquired_accounts']:null,
        'cac_basis'=>$values['acquisition_toman']===null||!($values['acquired_accounts']??0)?'unknown':
            (($entries['acquisition_toman']['kind']==='estimate'||$entries['acquired_accounts']['kind']==='estimate')?'includes_estimate':'supplied_actual'),
        'capacity_headroom_positive_service_events'=>$capacity!==null&&$financeComplete?growthAdd($capacity,-$group['positive_events']):null,
        'limitations'=>['supplied_scope_totals_not_automatically_verified_costs','positive_retained_net_not_cash_or_profit',
            'contribution_uses_known_retained_net_even_when_coverage_incomplete','capacity_input_not_live_provider_capacity']];
}

function growthPurchaseChild(array $instance,array $options): array {
    $root=realpath($instance['native_root']);
    if ($root===false||!is_readable($root.'/src/Finance/PromotionRules.php')) throw new RuntimeException('native_source_unavailable');
    $payload=growthJson(['instance'=>$instance,'query'=>$options]);
    $stderr=tmpfile();if ($stderr===false) throw new RuntimeException('purchase_diagnostics_unavailable');
    try {
        $p=proc_open([growthGeneratorPhp(),'-d','display_errors=stderr',__DIR__.'/../scripts/read_purchased_volume.php','--crm-stdin'],
            [0=>['pipe','r'],1=>['pipe','w'],2=>$stderr],$pipes,$root,['PATH'=>getenv('PATH')?:'/usr/bin:/bin']);
        if (!is_resource($p)) throw new RuntimeException('purchase_process_start_failed');
        try {
            try {
                $offset=0;$length=strlen($payload);
                while ($offset<$length) {
                    $n=@fwrite($pipes[0],substr($payload,$offset));
                    if (!$n) throw new RuntimeException('purchase_input_write_failed');
                    $offset+=$n;
                }
            } finally {fclose($pipes[0]);}
            $output=stream_get_contents($pipes[1]);
        } finally {fclose($pipes[1]);$exit=proc_close($p);}
        if ($output===false||$output==='') throw new GrowthGeneratorFailure($exit);
        $r=json_decode($output,true,512,JSON_THROW_ON_ERROR);
        if (($r['format_version']??null)!==GROWTH_FORMAT||($r['source_id']??null)!==growthSourceId($instance)||
            ($r['query_sha256']??null)!==hash('sha256',growthJson($options))||!is_bool($r['ok']??null)||($exit===0)!==$r['ok'])
            throw new RuntimeException('purchase_report_identity_mismatch');
        if (!$r['ok']) {
            // Preserve only safe, structured child error fields.
            $e=$r['error']??[];$stage=$e['stage']??null;$code=$e['code']??null;
            if (!is_string($stage)||!preg_match('/^[a-z][a-z0-9_]*$/D',$stage)||
                !is_string($code)||!preg_match('/^[a-z][a-z0-9_]*$/D',$code))
                throw new RuntimeException('purchase_report_contract_mismatch');
            $error=['stage'=>$stage,'code'=>$code];
            foreach (['errno','exit_status'] as $k) if (is_int($e[$k]??null)) $error[$k]=$e[$k];
            if (is_string($e['sqlstate']??null)&&preg_match('/^[A-Z0-9]{5}$/D',$e['sqlstate'])) $error['sqlstate']=$e['sqlstate'];
            return ['error'=>$error];
        }
        $result=$r['result']??null;
        if (!is_array($result)||!is_int($result['source_cutoff']??null)||!is_bool($result['found']??null)||!is_array($result['source']??null))
            throw new RuntimeException('purchase_report_contract_mismatch');
        if (isset($options['customer_detail'])) {
            if (!array_key_exists('customer',$result)||($result['found']&&
                (($result['customer']['customer_id']??null)!==$options['customer_id']||
                 ($result['page']['section']??null)!==$options['customer_detail']['section'])))
                throw new RuntimeException('customer_detail_contract');
        } elseif (!array_key_exists('customer_id',$result)||$result['customer_id']!==$options['customer_id']||!is_array($result['periods']??null))
            throw new RuntimeException('purchase_report_contract_mismatch');
        return $result;
    } finally {fclose($stderr);}
}
function growthPurchaseRun(array $config,?string $selected,mixed $raw): array {
    $options=growthPurchaseInput($raw,$selected);$results=[];$ok=true;
    foreach (growthVisibleInstances($config) as $key=>$i) {
        $key=(string)$key;if ($selected!==null&&$selected!==$key) continue;
        $base=['instance'=>$key,'name'=>is_array($i)&&is_string($i['name']??null)?$i['name']:$key];
        try {
            growthValidateInstance($key,$i,$config['analytics']);
            $result=growthPurchaseChild($i,$options);if (isset($result['error'])) $ok=false;
            $results[$key]=$base+$result;
        } catch(Throwable $e) {$ok=false;$results[$key]=$base+['error'=>growthError($e,'purchase_source')];}
    }
    return ['format_version'=>GROWTH_FORMAT,'command'=>'purchased_volume','ok'=>$ok,'query'=>$options,'instances'=>(object)$results,
        'limitations'=>['purchased_allowance_commercial_demand_proxy_not_actual_usage','independent_current_source_snapshots_not_historical_asof',
            'native_positive_sale_relation_and_current_refund_evidence','no_current_catalogue_substitution',
            'no_cross_instance_person_or_cost_aggregation','no_cash_profit_or_ltv_inference','no_provider_or_campaign_mutation']];
}
