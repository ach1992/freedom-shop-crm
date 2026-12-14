<?php
declare(strict_types=1);

// Conditional scenario arithmetic, not checkout or accounting. Prices
// are explicit comparable native quotes supplied by the operator.
require_once __DIR__.'/economics_store.php';

// Exact signed sums of the small integer products used by scenario
// arithmetic. Base-10000 limbs keep every multiplication/carry in native
// integer range even when the accepted BIGINT operands' product is wider.
// Convert to a decimal string before any presentation rounding; no optional
// PHP extension, new input limit, or floating-point feasibility comparison.
function growthEconomicProductSum(array $terms): string {
    $base=10000;$sum=[0];
    foreach ($terms as $factors) {
        $product=[1];
        foreach ($factors as $factor) {
            $digits=[];
            if (is_string($factor)) {
                // Retained unit totals can already exceed a native integer.
                // Split the canonical signed decimal directly into limbs.
                if (!preg_match('/^(?:0|-?[1-9][0-9]*)$/D',$factor))
                    throw new RuntimeException('economic_invalid_exact_operand');
                $negative=$factor[0]==='-';$magnitude=$negative?substr($factor,1):$factor;
                for ($end=strlen($magnitude);$end>0;$end-=4) {
                    $start=max(0,$end-4);$limb=(int)substr($magnitude,$start,$end-$start);
                    $digits[]=$negative?-$limb:$limb;
                }
            } else {
                do {$digits[]=$factor%$base;$factor=intdiv($factor,$base);} while ($factor!==0);
            }
            $next=array_fill(0,count($product)+count($digits),0);
            foreach ($product as $i=>$a) foreach ($digits as $j=>$b) $next[$i+$j]+=$a*$b;
            for ($i=0;$i<count($next)-1;$i++) {
                $next[$i+1]+=intdiv($next[$i],$base);$next[$i]%=$base;
            }
            while (count($next)>1&&end($next)===0) array_pop($next);
            $product=$next;
        }
        foreach ($product as $i=>$v) $sum[$i]=($sum[$i]??0)+$v;
    }
    // Signed remainders first: the highest nonzero limb dominates the
    // sum of the lower limbs, so its sign is exact even after cancellation.
    for ($i=0;$i<count($sum)-1;$i++) {
        $sum[$i+1]+=intdiv($sum[$i],$base);$sum[$i]%=$base;
    }
    while (count($sum)>1&&end($sum)===0) array_pop($sum);
    $sign=end($sum)<=>0;
    if ($sign===0) return '0';
    // Normalize the magnitude with borrows before converting to decimal.
    if ($sign<0) $sum=array_map(static fn(int $v)=>-$v,$sum);
    for ($i=0;$i<count($sum)-1;$i++) if ($sum[$i]<0) {
        $sum[$i]+=$base;$sum[$i+1]--;
    }
    while (count($sum)>1&&end($sum)===0) array_pop($sum);
    $value=(string)array_pop($sum);
    foreach (array_reverse($sum) as $v) $value.=str_pad((string)$v,4,'0',STR_PAD_LEFT);
    return ($sign<0?'-':'').$value;
}
function growthEconomicSign(string $value): int {
    return $value==='0'?0:($value[0]==='-'?-1:1);
}
// Contribution in 1/10000 toman; negative population is used only to
// subtract a counterfactual, not as an input population.
function growthEconomicContributionTerms(?int $n,?int $margin,?int $bps,?int $contact): ?array {
    if ($n===null||$margin===null||$bps===null||$contact===null) return null;
    return [[$n,$bps,$margin],[$n,10000,-$contact]];
}
// Convert only the final scaled result. Dividing a rounded float would
// round twice and lose native integers (including at BIGINT boundaries).
// Whole results in the native signed range remain JSON integers; fractional
// or wider results are numerical estimates of the complete decimal value.
function growthEconomicEstimate(?array $terms): int|float|null {
    if ($terms===null) return null;
    $scaled=growthEconomicProductSum($terms);
    $negative=$scaled[0]==='-';
    $digits=str_pad($negative?substr($scaled,1):$scaled,5,'0',STR_PAD_LEFT);
    $whole=($negative?'-':'').substr($digits,0,-4);
    $fraction=substr($digits,-4);
    if ($fraction==='0000') {
        $integer=(int)$whole;
        if ((string)$integer===$whole) return $integer;
        return (float)$whole;
    }
    return (float)($whole.'.'.$fraction);
}
// Counts and funding projections share the same original population/rate,
// never a rounded intermediate count. Signed bps also support rate deltas.
function growthEconomicProjection(?int $n,?int $bps,?int $perConversion=1): int|float|null {
    return growthEconomicEstimate($n===null||$bps===null||$perConversion===null?
        null:[[$n,$bps,$perConversion]]);
}

function growthEconomicCostTotal(array $a): ?int {
    foreach (GROWTH_DIRECT_COST_FIELDS as $f) if (($a[$f]??null)===null) return null;
    $cost=0;
    foreach (GROWTH_DIRECT_COST_FIELDS as $f) $cost=growthAdd($cost,$a[$f]);
    return $cost;
}

function growthEconomicArm(array $a): array {
    $costFields=GROWTH_DIRECT_COST_FIELDS;
    $missing=[];
    foreach (['payable_toman','refund_toman',...$costFields,'conversion_bps','per_assigned_toman'] as $f)
        if ($a[$f]===null) $missing[]=$f;
    $net=$a['payable_toman']!==null&&$a['refund_toman']!==null?$a['payable_toman']-$a['refund_toman']:null;
    $cost=growthEconomicCostTotal($a);
    // Legacy cost models retain their declared-cost arithmetic. Missing
    // separate reward assumptions are labelled, never inferred as a
    // verified zero. Explicit reward costs must not be in other_toman.
    $reward=$a['service_reward_toman']??null;
    $total=$cost!==null&&$reward!==null?growthAdd($cost,$reward):null;
    $margin=$net!==null&&$cost!==null?$net-($total??$cost):null;
    $perAssigned=growthEconomicEstimate(growthEconomicContributionTerms(1,$margin,$a['conversion_bps'],$a['per_assigned_toman']));
    return ['assumptions'=>$a,'missing_assumptions'=>$missing,
        'expected_net_service_per_conversion_toman'=>$net,'expected_direct_cost_per_conversion_toman'=>$cost,
        'expected_service_reward_per_conversion_toman'=>$reward,
        'service_reward_cost_basis'=>$reward===null?'not_separately_stated_in_declared_cost_model':'explicit_expected_credit_per_conversion',
        'expected_total_cost_including_reward_toman'=>$total,
        'expected_unit_contribution_toman'=>$margin,'expected_contribution_per_assigned_toman'=>$perAssigned];
}

// Solve 10000 * conversions * offer margin >= threshold, where
// threshold = N * (ordinary_bps * ordinary margin + 10000 *
// (offer contact - ordinary contact)) + 10000 * fixed incremental cost.
// Feasibility and the integer boundary are exact over the entire input
// domain. Only the displayed fractional rate is converted to float.
function growthEconomicRateFeasibility(int $atZero,int $atFull,int $marginSign): array {
    $result=['status'=>'unattainable','direction'=>null,'conversion_bps'=>null];
    if ($atZero<=0&&$atFull<=0) $result['status']='any_rate';
    elseif ($marginSign>0&&$atFull<=0) $result=array_replace($result,['status'=>'attainable','direction'=>'at_least']);
    elseif ($marginSign<0&&$atZero<=0) $result=array_replace($result,['status'=>'attainable','direction'=>'at_most']);
    return $result;
}
// Heterogeneous quotes: solve the same scaled contribution inequality
// for an expected common rate, rather than a count of interchangeable
// conversions. Exact integer-bps feasibility; displayed boundary is approximate.
function growthEconomicExpectedRateBreakEven(array $thresholdTerms,array $marginTerms): array {
    $threshold=growthEconomicProductSum($thresholdTerms);
    $margin=growthEconomicProductSum($marginTerms);
    $compare=static fn(int $rate)=>growthEconomicSign(growthEconomicProductSum([
        ...$thresholdTerms,...array_map(static fn($f)=>[...$f,-$rate],$marginTerms)]));
    $result=growthEconomicRateFeasibility(growthEconomicSign($threshold),$compare(10000),growthEconomicSign($margin))+
        ['feasible_integer_bps'=>null];
    if ($result['status']!=='attainable') return $result;
    $lo=0;$hi=10000;
    while ($lo<$hi) {
        if ($result['direction']==='at_least') {
            $mid=$lo+intdiv($hi-$lo,2);
            if ($compare($mid)<=0) $hi=$mid;else $lo=$mid+1;
        } else {
            $mid=$hi-intdiv($hi-$lo,2);
            if ($compare($mid)<=0) $lo=$mid;else $hi=$mid-1;
        }
    }
    $result['conversion_bps']=min(10000.0,max(0.0,(float)$threshold/(float)$margin));
    $result['feasible_integer_bps']=$lo;
    return $result;
}
function growthEconomicBreakEven(?int $n,?int $margin,?int $ordinaryMargin,?int $ordinaryBps,
    ?int $ordinaryContact,?int $contact,?int $fixed): ?array {
    if ($n===null||$n===0||$margin===null||$contact===null||$fixed===null) return null;
    $ordinary=growthEconomicContributionTerms($n,$ordinaryMargin,$ordinaryBps,$ordinaryContact);
    if ($ordinary===null) return null;
    $terms=[...$ordinary,[$n,10000,$contact],[10000,$fixed]];
    $threshold=growthEconomicProductSum($terms);
    $compare=static fn(int $k)=>growthEconomicSign(growthEconomicProductSum([...$terms,[$k,10000,-$margin]]));
    $result=growthEconomicRateFeasibility(growthEconomicSign($threshold),$compare($n),$margin<=>0)+['whole_conversions'=>null];
    if ($result['status']!=='attainable') return $result;
    // Binary search uses exact inequality signs, not ceil/floor of an
    // approximate ratio. The midpoint arithmetic cannot overflow PHP_INT_MAX.
    $lo=0;$hi=$n;
    while ($lo<$hi) {
        if ($margin>0) {
            $mid=$lo+intdiv($hi-$lo,2);
            if ($compare($mid)<=0) $hi=$mid;else $lo=$mid+1;
        } else {
            $mid=$hi-intdiv($hi-$lo,2);
            if ($compare($mid)<=0) $lo=$mid;else $hi=$mid-1;
        }
    }
    $bps=(float)$threshold/(float)growthEconomicProductSum([[$n,$margin]]);
    return ['status'=>'attainable','direction'=>$margin>0?'at_least':'at_most',
        'conversion_bps'=>min(10000.0,max(0.0,$bps)),'whole_conversions'=>$lo];
}
function growthEconomicPrecision(?int $nT,?int $nC,?int $bpT,?int $bpC,?int $split,?int $target,
    int|float|null $expectedT,int|float|null $expectedC): array {
    $out=['normal_95_half_width_bps'=>null,'approx_total_for_target_half_width'=>null,
        'expected_treatment_successes'=>$expectedT,'expected_control_successes'=>$expectedC,'small_expected_cells'=>null];
    if ($bpT===null||$bpC===null) return $out;
    $t=$bpT/10000;$c=$bpC/10000;
    // The variance is approximate; derive it directly from integer bps,
    // without subtracting a rounded probability from one.
    $vT=$bpT*(10000-$bpT)/100000000;$vC=$bpC*(10000-$bpC)/100000000;
    // Normal approximation is descriptive, not a power calculation.
    // Endpoint assumptions or empty cells cannot establish precision.
    if ($nT!==null&&$nC!==null&&$nT>0&&$nC>0) {
        // Floor of each exact quota suffices for the existing <5 warning.
        // A cell of exactly five must not warn due to float cancellation.
        $cells=[growthTreatmentQuota($nT,$bpT)[0],growthTreatmentQuota($nT,10000-$bpT)[0],
            growthTreatmentQuota($nC,$bpC)[0],growthTreatmentQuota($nC,10000-$bpC)[0]];
        $out['small_expected_cells']=min($cells)<5;
        if ($t>0&&$t<1&&$c>0&&$c<1)
            $out['normal_95_half_width_bps']=1.959963984540054*sqrt($vT/$nT+$vC/$nC)*10000;
    }
    if ($target!==null&&$split!==null&&$split>0&&$split<10000&&$t>0&&$t<1&&$c>0&&$c<1) {
        $r=$split/10000;$h=$target/10000;
        $out['approx_total_for_target_half_width']=ceil(1.959963984540054**2*($vT/$r+$vC/(1-$r))/($h*$h));
    }
    return $out;
}

function growthEconomicCatalogue(array $rows): array {
    $byId=[];$min=null;$max=null;$known=0;$active=0;
    foreach ($rows as $r) {
        $id=growthUInt($r['id']);
        if ($id===0||isset($byId[$id])) throw new RuntimeException('economic_catalogue_identity_mismatch');
        try {$price=growthUInt($r['price']);} catch (RuntimeException) {$price=null;}
        $a=(int)$r['active'];$active+=(int)($a===1);
        if ($price!==null) {$known++;$min=$min===null?$price:min($min,$price);$max=$max===null?$price:max($max,$price);}
        $byId[$id]=['plan_id'=>$id,'server_id'=>(int)$r['server_id'],'category_id'=>(int)$r['catid'],
            'stored_catalogue_price_toman'=>$price,'raw_active_flag'=>$a];
    }
    return ['by_id'=>$byId,'summary'=>['stored_plans'=>count($byId),'active_flag_one'=> $active,
        'known_nonnegative_prices'=>$known,'min_stored_price_toman'=>$min,'max_stored_price_toman'=>$max]];
}
function growthEconomicModel(array $m,array $proposals,array $catalogue,bool $planningComplete): array {
    $p=null;$n=null;$population='not_specified';
    if ($m['proposal_id']!==null) {
        foreach ($proposals as $report) if ($report['proposal']['id']===$m['proposal_id']) {$p=$report;break;}
        if ($p===null) $population='proposal_not_found';
        elseif (!$planningComplete||!$p['conflict_coverage_complete']||$p['core_with_complete_configured_checks']===null)
            $population='proposal_evidence_incomplete';
        else {$population='configured_proposal_core';$n=$p['core_with_complete_configured_checks'];}
    } elseif ($m['hypothetical_population']!==null) {$n=$m['hypothetical_population'];$population='hypothetical';}
    $split=$m['treatment_basis_points'];$nT=$n===null||$split===null?null:growthTreatmentCount($n,$split);$nC=$nT===null?null:$n-$nT;
    $ordinary=growthEconomicArm($m['ordinary']);$offer=growthEconomicArm($m['offer']);
    $p0=$m['ordinary']['conversion_bps'];$p1=$m['offer']['conversion_bps'];
    $m0=$ordinary['expected_unit_contribution_toman'];$m1=$offer['expected_unit_contribution_toman'];
    $c0=$m['ordinary']['per_assigned_toman'];$c1=$m['offer']['per_assigned_toman'];
    $fixed=$m['fixed_incremental_toman'];
    $expectedT=growthEconomicProjection($nT,$p1);
    $expectedC=growthEconomicProjection($nC,$p0);
    $expectedBase=growthEconomicProjection($nT,$p0);
    $ordinaryTerms=growthEconomicContributionTerms($nT,$m0,$p0,$c0);
    $offerTerms=growthEconomicContributionTerms($nT,$m1,$p1,$c1);
    if ($offerTerms!==null&&$fixed!==null) $offerTerms[]=[10000,-$fixed];else $offerTerms=null;
    $negativeOrdinary=growthEconomicContributionTerms($nT===null?null:-$nT,$m0,$p0,$c0);
    // Sum the original scaled products, not rounded monetary outputs.
    // This preserves zero/sign at the same boundary as break-even.
    $delta=growthEconomicEstimate($offerTerms!==null&&$negativeOrdinary!==null?[...$offerTerms,...$negativeOrdinary]:null);
    $offerTotal=growthEconomicEstimate($offerTerms);
    $ordinaryCounterfactual=growthEconomicEstimate($ordinaryTerms);
    $controlTotal=growthEconomicEstimate(growthEconomicContributionTerms($nC,$m0,$p0,$c0));
    $plan=$m['plan_id']===null?null:($catalogue['by_id'][$m['plan_id']]??null);
    $priceState=match(true) {
        $m['plan_id']===null=>'not_referenced',
        $plan===null=>'plan_not_found',
        $plan['stored_catalogue_price_toman']===null=>'invalid_catalogue_price',
        $m['catalogue_price_toman']===null=>'reference_price_unknown',
        $m['catalogue_price_toman']!==$plan['stored_catalogue_price_toman']=>'changed',
        default=>'matches_reference'
    };
    $capacity=$m['capacity_conversions'];
    $headroom=growthEconomicEstimate($capacity!==null&&$nT!==null&&$p1!==null?
        [[10000,$capacity],[$nT,-$p1]]:null);
    return ['id'=>$m['id'],'proposal_id'=>$m['proposal_id'],'route'=>$m['route'],
        'scenario_sha256'=>hash('sha256',growthJson($m)),'evidence_reference_provided'=>$m['evidence_ref']!==null,
        'estimate_only'=>true,'launch_authorized'=>false,
        'observation_days'=>$m['observation_days'],'quote_observed_at'=>$m['quote_observed_at'],
        'offer_discount_cap_toman'=>$m['offer_discount_cap_toman'],
        'missing_scenario_assumptions'=>array_values(array_filter(
            ['observation_days','quote_observed_at','offer_discount_cap_toman','treatment_basis_points','fixed_incremental_toman','capacity_conversions','evidence_ref'],
            fn($f)=>$m[$f]===null)),
        'population_basis'=>$population,'population'=>$n,'treatment_basis_points'=>$split,
        'treatment'=>$nT,'control'=>$nC,'comparison_available'=>$nT!==null&&$nT>0&&$nC>0,
        'catalogue'=>['reference_plan_id'=>$m['plan_id'],'reference_price_toman'=>$m['catalogue_price_toman'],
            'observed'=>$plan,'price_reference_status'=>$priceState,'quote_eligibility_verified'=>false],
        'ordinary'=>$ordinary,'offer'=>$offer,
        'payable_reduction_vs_ordinary_toman'=>$m['ordinary']['payable_toman']!==null&&$m['offer']['payable_toman']!==null?
            $m['ordinary']['payable_toman']-$m['offer']['payable_toman']:null,
        'fixed_incremental_toman'=>$fixed,'expected_treatment_conversions'=>$expectedT,'expected_control_conversions'=>$expectedC,
        'expected_ordinary_conversions_on_same_treatment_population'=>$expectedBase,
        'expected_incremental_conversions'=>growthEconomicProjection($nT,$p1!==null&&$p0!==null?$p1-$p0:null),
        'expected_offer_contribution_toman'=>$offerTotal,
        'expected_ordinary_contribution_on_same_treatment_population_toman'=>$ordinaryCounterfactual,
        'expected_control_contribution_toman'=>$controlTotal,
        'expected_incremental_contribution_toman'=>$delta,
        'break_even'=>growthEconomicBreakEven($nT,$m1,$m0,$p0,$c0,$c1,$fixed),
        'capacity'=>['assumed_conversions'=>$capacity,'headroom_conversions'=>$headroom],
        'funding_estimates'=>['treatment_new_cash_toman'=>growthEconomicProjection($nT,$p1,$m['offer']['new_cash_toman']),
            'control_new_cash_toman'=>growthEconomicProjection($nC,$p0,$m['ordinary']['new_cash_toman']),
            'treatment_wallet_debit_toman'=>growthEconomicProjection($nT,$p1,$m['offer']['wallet_debit_toman']),
            'control_wallet_debit_toman'=>growthEconomicProjection($nC,$p0,$m['ordinary']['wallet_debit_toman']),
            'treatment_service_reward_credit_toman'=>growthEconomicProjection($nT,$p1,$m['offer']['service_reward_toman']??null),
            'control_service_reward_credit_toman'=>growthEconomicProjection($nC,$p0,$m['ordinary']['service_reward_toman']??null)],
        'precision'=>growthEconomicPrecision($nT,$nC,$p1,$p0,$split,$m['target_half_width_bps'],$expectedT,$expectedC)+
            ['target_half_width_bps'=>$m['target_half_width_bps']]];
}
