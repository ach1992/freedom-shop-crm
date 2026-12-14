<?php
declare(strict_types=1);

// Native owns request semantics and every price, eligibility, audience
// and promotion decision. CRM owns only read transport and summaries.
function growthCommercialInput(string $command,mixed $raw): array {
    try {$obj=is_string($raw)?json_decode($raw,false,512,JSON_THROW_ON_ERROR):$raw;}
    catch (JsonException) {throw new RuntimeException('commercial_invalid_query');}
    if (!$obj instanceof stdClass) throw new RuntimeException('commercial_invalid_query');
    $q=json_decode(growthJson($obj),true,512,JSON_THROW_ON_ERROR);
    if (array_key_exists('include_native_files',$q)&&!is_bool($q['include_native_files']))
        throw new RuntimeException('commercial_invalid_evidence');
    $selection=property_exists($obj,'selection');
    $definition=property_exists($obj,'definition');
    if ($selection&&($definition||!($obj->selection instanceof stdClass)))
        throw new RuntimeException('commercial_invalid_selection');
    if ($command==='audience_preview') {
        if (array_diff(array_keys($q),['definition','selection','purpose','include_native_files'])||
            (!$selection&&!(($obj->definition??null) instanceof stdClass))||
            !in_array(array_key_exists('purpose',$q)?$q['purpose']:'marketing',['marketing','service'],true))
            throw new RuntimeException('commercial_invalid_audience');
        return $q+['purpose'=>'marketing'];
    }
    if (array_diff(array_keys($q),['requests','definition','selection','request','scenario','view','limit','offset','page_bytes','expected_result_sha256','include_native_files','preflight','group_by','economics']))
        throw new RuntimeException('commercial_invalid_query');
    $direct=property_exists($obj,'requests');
    if ($direct) {
        if ($definition||$selection||property_exists($obj,'request')||!is_array($obj->requests)||!$obj->requests)
            throw new RuntimeException('commercial_invalid_requests');
        foreach ($obj->requests as $r)
            if (!$r instanceof stdClass) throw new RuntimeException('commercial_invalid_request');
    } elseif ((!$selection&&!(($obj->definition??null) instanceof stdClass))||!(($obj->request??null) instanceof stdClass)||
        property_exists($obj->request,'customer_id'))
        throw new RuntimeException('commercial_invalid_audience_request');
    if (property_exists($obj,'preflight')) {
        if ($direct||!($obj->preflight instanceof stdClass)||
            array_diff(array_keys($q['preflight']),['purpose','context'])||
            !in_array(array_key_exists('purpose',$q['preflight'])?$q['preflight']['purpose']:'marketing',['marketing','service'],true))
            throw new RuntimeException('commercial_invalid_preflight');
        $q['preflight']+=['purpose'=>'marketing'];
        if (property_exists($obj->preflight,'context')) {
            $c=$obj->preflight->context;
            if (!$c instanceof stdClass||array_diff(array_keys(get_object_vars($c)),['proposal_id','campaign_id','allocation']))
                throw new RuntimeException('commercial_invalid_preflight_context');
            foreach (['proposal_id','campaign_id'] as $field)
                if (property_exists($c,$field)&&(!is_string($c->$field)||trim($c->$field)===''))
                    throw new RuntimeException('commercial_invalid_preflight_context');
            if (property_exists($c,'allocation')) {
                $a=$c->allocation;
                if (!isset($c->proposal_id)||!$a instanceof stdClass||
                    array_diff(array_keys(get_object_vars($a)),['seed','treatment_basis_points'])||
                    !is_string($a->seed??null)||$a->seed===''||!is_int($a->treatment_basis_points??null)||
                    $a->treatment_basis_points<0||$a->treatment_basis_points>10000)
                    throw new RuntimeException('commercial_invalid_preflight_allocation');
            }
        }

    }
    if (property_exists($obj,'scenario')&&!($obj->scenario instanceof stdClass))
        throw new RuntimeException('commercial_invalid_scenario');
    $q+=['view'=>'summary','limit'=>50,'offset'=>0];
    if ($q['view']==='distribution') {
        if (!is_array($obj->group_by??null)||!$obj->group_by||
            array_filter($obj->group_by,static fn($v)=>!is_string($v)||!isset(growthCommercialDistributionFields()[$v]))||
            count(array_unique($obj->group_by))!==count($obj->group_by))
            throw new RuntimeException('commercial_invalid_distribution');
    } elseif (property_exists($obj,'group_by')) throw new RuntimeException('commercial_invalid_distribution');
    if (property_exists($obj,'economics')) {
        if (!isset($q['scenario'])) throw new RuntimeException('commercial_economics_requires_scenario');
        $q['economics']=growthCommercialEconomicInput($obj->economics,isset($q['preflight']));
    }
    if (!in_array($q['view'],['summary','rows','distribution'],true)||!is_int($q['limit'])||$q['limit']<1||
        !is_int($q['offset'])||$q['offset']<0||
        (array_key_exists('page_bytes',$q)&&(!is_int($q['page_bytes'])||$q['page_bytes']<1))||
        (array_key_exists('expected_result_sha256',$q)&&(!is_string($q['expected_result_sha256'])||
            !preg_match('/^[a-f0-9]{64}$/D',$q['expected_result_sha256']))))
        throw new RuntimeException('commercial_invalid_page');
    return $q;
}

function growthCommercialRun(array $config,string $command,?string $selected,mixed $raw): array {
    if ($selected===null) throw new RuntimeException('commercial_instance_required');
    $q=growthCommercialInput($command,$raw);
    $instance=$config['instances'][$selected];
    growthValidateInstance($selected,$instance,$config['analytics']);
    $selection=null;$reservationSelection=null;
    if (isset($q['selection'])) {
        require_once __DIR__.'/selection.php';
        // Reuse the source-bound selection owner; resolve membership before
        // the separate Native snapshot and retain the selection provenance.
        $resolved=growthSelectionResolve(array_replace($config,['instance'=>$selected,'registration'=>$instance,
            'source_id'=>growthSourceId($instance)]),$q['selection']);
        $selection=$resolved['summary'];
        if (($resolved['handle']['selection']['kind']??null)==='reservation') $reservationSelection=$resolved['handle']['selection']['campaign_id'];
        $q['definition']=$resolved['ids']?['kind'=>'users','ids'=>$resolved['ids']]:
            ['kind'=>'everyone','negated'=>true];
        unset($q['selection'],$resolved);
    }
    // Extended preflight is opt-in for a new dynamic definition. A
    // reservation selection already supplies the relevant campaign context.
    if (isset($q['preflight'])&&$reservationSelection!==null) {
        $q['preflight']['context']??=[];
        $q['preflight']['context']['campaign_id']??=$reservationSelection;
    }
    $context=$q['preflight']['context']??null;
    $expected=$q['expected_result_sha256']??null;
    if ($context!==null) unset($q['expected_result_sha256']);
    $policy=$command==='audience_preview'||isset($q['preflight'])?growthPlanningPolicy($config,$context!==null):null;
    $result=growthNativeInvoke('read_native_commercial.php',$instance['native_root'],time(),
        privateInput:['registration'=>$instance,'command'=>$command,'query'=>$q,'policy'=>$policy===null?null:array_diff_key($policy,['reservation_sets'=>true]),'selection'=>$selection],preserveResultObjects:true);
    if (!is_bool($result['ok']??null)) throw new RuntimeException('commercial_result_invalid');
    if ($context!==null&&$result['ok']) {
        $private=$result['preflight_members']??null;
        if (!is_array($private)) throw new RuntimeException('commercial_preflight_context_invalid');
        $members=[];$deliverable=[];
        foreach ($private as $r) {
            if (!is_int($r->id??null)||$r->id<=0||isset($members[$r->id])||!is_bool($r->deliverable??null))
                throw new RuntimeException('commercial_preflight_context_invalid');
            $members[$r->id]=true;if ($r->deliverable) $deliverable[$r->id]=true;
        }
        if (count($members)!==$result['quote']->preflight->scope->observed_members->count||
            count($deliverable)!==$result['quote']->preflight->scope->observed_deliverable->count)
            throw new RuntimeException('commercial_preflight_context_mismatch');
        $scope=['members'=>$members,'deliverable'=>$deliverable]+$context;
        $cleared=isset($context['proposal_id'])?[]:null;
        try {
            growthPlanningRun($config,$selected,$cleared,$policy,null,$scope);
        } catch(Throwable $e) {
            $error=growthError($e,'preflight_planning');
            $scope=['complete'=>false,'error'=>$error,'evidence_sha256'=>hash('sha256',growthJson($error)),
                'launch_authorized'=>false];
        }
        $arms=null;
        if (isset($context['campaign_id'])) {
            try {$arms=growthCommercialReservationEvidence($config,$selected,$context['campaign_id'],$members,$deliverable);}
            catch(Throwable $e) {$arms=['status'=>'unavailable','error'=>growthError($e,'preflight_reservation'),'launch_authorized'=>false];}
        }
        $result['quote']->preflight->context=$scope+['immutable_reservation'=>$arms];
        if ($result['quote']->preflight->scope->unknown_membership->count>0||($arms!==null&&($arms['status']!=='reported'||!$arms['source_verified'])))
            $result['quote']->preflight->context['complete']=false;
        $hash=hash('sha256',growthJson([$result['quote']->result_sha256,$scope['evidence_sha256'],$arms]));
        $result['quote']->result_sha256=$hash;
        if ($expected!==null&&!hash_equals($expected,$hash)) {
            $result['ok']=false;$result['quote']->page=null;
            $result['error']=['stage'=>'commercial_continuation','code'=>'commercial_result_changed',
                'expected_result_sha256'=>$expected,'observed_result_sha256'=>$hash];
        }
    }
    if (isset($result['quote']->preflight)&&$context===null)
        $result['quote']->preflight->context=null;
    unset($result['preflight_members']);

    return ['format_version'=>GROWTH_FORMAT,'command'=>$command,'instance'=>$selected,'source_id'=>growthSourceId($instance)]+$result;
}


function growthCommercialReservationEvidence(array $config,string $instance,string $campaign,array $members,array $deliverable): array {
    $db=growthConnect($config['analytics']);
    try {
        $db->begin_transaction(MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
        $record=growthReservationRecord($db,$campaign);
        if ($record===null||$record['instance']!==$instance)
            return ['status'=>'unavailable','campaign_id'=>$campaign,'launch_authorized'=>false];
        $verified=growthRegistryReservationSource($db,['instance'=>$instance,'source_id'=>growthSourceId($config['instances'][$instance])],$campaign);
        $arms=[];foreach ($record['arms'] as $arm=>$ids) {
            $set=array_fill_keys($ids,true);
            $arms[$arm]=['assigned'=>count($set),'matched'=>count(array_intersect_key($members,$set)),
                'deliverable'=>count(array_intersect_key($deliverable,$set))];
        }
        $db->commit();
        return ['status'=>'reported','campaign_id'=>$campaign,'source_verified'=>$verified,'arms'=>$arms,
            'assignment_sha256'=>hash('sha256',growthJson($record['arms'])),'launch_authorized'=>false];
    } finally {$db->close();}
}

/** Optional distribution over the same Native visitor. Registry keys map
 * to normalized observations, never a second price or eligibility model. */
function growthCommercialRewardMaximum(array $quote): ?int {
    return match($quote['reward_qualification']??null) {
        'none'=>0,
        'known_under_stated_terms'=>((array)($quote['reward']??[]))['maximum_reward_toman']??null,
        default=>null
    };
}
function growthCommercialRewardInitial(): array {
    return ['known_requests'=>0,'none_requests'=>0,'unknown_requests'=>0,'conditional_requests'=>0,
        'maximum_total_toman'=>null];
}
function growthCommercialRewardAdd(array &$stats,array $quote): void {
    $maximum=growthCommercialRewardMaximum($quote);
    if ($maximum===null) {
        ++$stats['unknown_requests'];
        if (($quote['reward_qualification']??null)==='conditional') ++$stats['conditional_requests'];
        return;
    }
    ++$stats['known_requests'];
    if (($quote['reward_qualification']??null)==='none') ++$stats['none_requests'];
    $stats['maximum_total_toman']=growthPurchaseAddExact($stats['maximum_total_toman']??0,$maximum);
}
function growthCommercialDistributionFields(): array {
    $fields=['route'=>'Native request route','offer_outcome'=>'Native prospective outcome (null without scenario or outcome evidence)',
        'offer_eligible'=>'Native prospective eligibility; null if unknown/not evaluated',
        'offer_reason'=>'Native prospective outcome reason; null if not evaluated',
        'offer_capped_fields'=>'Native capped fields; null without outcome evidence',
        'incremental_saving_toman'=>'Paired known price reduction; null for non-comparable quotes',
        'incremental_maximum_reward_toman'=>'Paired Native maximum reward difference; not credited Wallet value'];
    foreach (['ordinary','prospective'] as $arm) {
        foreach (['status'=>'Native quote status','reason'=>'Native quote reason','plan_id'=>'Native quote plan',
            'server_id'=>'Native quote server','order_id'=>'Exact target order','offer_id'=>'Exact configured add-on offer',
            'final_price_toman'=>'Known final price in Toman','conditional_price_toman'=>'Conditional candidate price in Toman, never a known final price',
            'price_qualification'=>'Native price evidence qualification','payment_method'=>'Native selected payment method',
            'payment_network'=>'Native selected incoming network','payment_network_known'=>'Native selected network known marker (false is explicit unknown)',
            'payment_availability'=>'Native selected payment availability',
            'quantity'=>'Native quoted item quantity','units_qualification'=>'Native units qualification',
            'unlimited_volume'=>'Native unlimited volume marker','reward_qualification'=>'Native reward qualification',
            'maximum_reward_toman'=>'Qualified Native maximum Wallet reward (not credited)',
            'reward_delivery'=>'Native service reward delivery policy'] as $name=>$description)
            $fields[$arm.'_'.$name]=$description.'; null if not observed';
        foreach (['duration_seconds','volume_bytes'] as $unit)
            foreach (['purchased_total','effective_total','bonus_total'] as $basis)
                $fields[$arm.'_'.$unit.'_'.$basis]='Native known '.$unit.' '.$basis.'; null for unknown or unlimited volume';
    }
    return $fields;
}
function growthCommercialDistributionValues(array $row,array $keys): array {
    $values=[];
    foreach ($keys as $key) {
        if (in_array($key,['route','incremental_saving_toman','incremental_maximum_reward_toman'],true)) {$values[$key]=$row[$key]??null;continue;}
        if (str_starts_with($key,'offer_')) {
            $field=substr($key,6);$field=$field==='outcome'?'status':$field;
            $v=$row['prospective']['offer_outcome'][$field]??null;
            if ($field==='capped_fields'&&is_array($v)) sort($v,SORT_STRING);
            $values[$key]=$v;continue;
        }
        [$arm,$field]=explode('_',$key,2);$quote=$row[$arm]??[];
        $values[$key]=match($field) {
            'offer_id'=>$quote['offer']['id']??null,
            'maximum_reward_toman'=>growthCommercialRewardMaximum($quote),
            'reward_delivery'=>$quote['reward']['delivery']??null,
            'payment_method'=>$quote['payment']['selected']['method']??null,
            'payment_network'=>$quote['payment']['selected']['network']??null,
            'payment_network_known'=>$quote['payment']['selected']['network_known']??null,
            'payment_availability'=>$quote['payment']['selected_availability']??null,
            default=>$quote[$field]??null
        };
        foreach (['duration_seconds','volume_bytes'] as $unit) if (str_starts_with($field,$unit.'_')) {
            if (($quote['units_qualification']??null)==='known_under_stated_terms'&&
                !($unit==='volume_bytes'&&!empty($quote['unlimited_volume'])))
                $values[$key]=$quote['units'][$unit][substr($field,strlen($unit)+1)]??null;
            break;
        }
    }
    return $values;
}

function growthCommercialEconomicInput(mixed $raw,bool $preflight): array {
    growthEconomicShape($raw,['ordinary','offer','no_action','fixed_incremental_toman','capacity_conversions','observation_days',
        'evidence_ref','offer_conversion_bps','population']);
    $q=[];
    foreach (['ordinary','offer','no_action'] as $arm) {
        $input=$raw->{$arm}??(object)[];
        growthEconomicShape($input,[...array_diff(GROWTH_ECONOMIC_ARM_FIELDS,['payable_toman']),'service_reward_toman']);
        $q[$arm]=growthEconomicArmInput((object)array_diff_key(get_object_vars($input),['service_reward_toman'=>true]));
        $q[$arm]['service_reward_toman']=growthEconomicNumber($input->service_reward_toman??null);
    }
    foreach (['fixed_incremental_toman','capacity_conversions','observation_days'] as $field)
        $q[$field]=growthEconomicNumber($raw->{$field}??null,$field==='observation_days'?1:0);
    $q['evidence_ref']=growthEconomicString($raw->evidence_ref??null,true);
    $q['population']=$raw->population??'requests';
    if (!in_array($q['population'],['requests','deliverable'],true)||($q['population']==='deliverable'&&!$preflight))
        throw new RuntimeException('commercial_economics_invalid_population');
    $rates=$raw->offer_conversion_bps??[];
    if (!is_array($rates)||!array_is_list($rates)) throw new RuntimeException('commercial_economics_invalid_rates');
    foreach ($rates as $rate) if (growthEconomicNumber($rate,0,10000)===null)
        throw new RuntimeException('commercial_economics_invalid_rates');
    $rates=array_values(array_unique($rates));sort($rates,SORT_NUMERIC);$q['offer_conversion_bps']=$rates;
    return $q;
}
function growthCommercialEconomicState(): array {
    return ['scope_requests'=>0,'paired_requests'=>0,'conditional_pairs'=>0,'unpaired_requests'=>0,
        'ordinary'=>['sum_toman'=>0,'minimum_toman'=>null,'rewards'=>growthCommercialRewardInitial()],
        'offer'=>['sum_toman'=>0,'minimum_toman'=>null,'rewards'=>growthCommercialRewardInitial()]];
}
function growthCommercialEconomicAdd(array &$state,array $row,array $q): void {
    if ($q['population']==='deliverable'&&!$row['preflight']['deliverable']) return;
    ++$state['scope_requests'];
    $a=$row['ordinary']['final_price_toman']??null;$b=$row['prospective']['final_price_toman']??null;
    if ($a===null||$b===null) {++$state['unpaired_requests'];return;}
    ++$state['paired_requests'];
    if ($row['ordinary']['status']!=='qualified'||$row['prospective']['status']!=='qualified') ++$state['conditional_pairs'];
    foreach (['ordinary'=>$a,'offer'=>$b] as $key=>$price) {
        $v=&$state[$key];
        $v['sum_toman']=growthAdd($v['sum_toman'],$price);
        $v['minimum_toman']=$v['minimum_toman']===null?$price:min($v['minimum_toman'],$price);
        growthCommercialRewardAdd($v['rewards'],$row[$key==='ordinary'?'ordinary':'prospective']);
        unset($v);
    }
}
/** Expected contribution terms for a common per-request conversion rate
 * over heterogeneous Native prices. Reuse P4 costs, exact product sums
 * and contact terms; never round an average price or predict take-up. */
function growthCommercialEconomicArm(array $a,array $prices,int $n,string $rewardSupport): array {
    $cost=growthEconomicCostTotal($a);$refund=$a['refund_toman'];$contact=$a['per_assigned_toman'];
    $missing=[];
    foreach (['refund_toman',...GROWTH_DIRECT_COST_FIELDS,'conversion_bps','per_assigned_toman'] as $field)
        if ($a[$field]===null) $missing[]=$field;
    // A quoted maximum is not an earned credit or expected cost.
    // Preserve legacy source arithmetic, explicitly labelled as excluding
    // unsupported rewards. New capable sources require an explicit cost
    // assumption unless all paired quotes prove no reward exposure.
    $reward=$a['service_reward_toman']??null;
    $exposure=$prices['rewards']??growthCommercialRewardInitial();
    $rewardBasis=match(true) {
        $reward!==null=>'explicit_expected_credit_per_conversion',
        $n>0&&$exposure['known_requests']===$n&&(string)$exposure['maximum_total_toman']==='0'=>'paired_quotes_no_reward',
        $rewardSupport==='unsupported'=>'legacy_source_reward_not_supported',
        default=>'unknown_expected_credit'
    };
    if (in_array($rewardBasis,['paired_quotes_no_reward','legacy_source_reward_not_supported'],true)) $reward=0;
    if ($reward===null) $missing[]='service_reward_toman';
    $mismatch=$n>0&&$refund!==null&&$refund>$prices['minimum_toman'];
    $margin=$n>0&&$cost!==null&&$refund!==null&&$reward!==null&&!$mismatch?
        [[$prices['sum_toman']],[-$n,$refund],[-$n,$cost],[-$n,$reward]]:null;
    return ['assumptions'=>array_diff_key($a,['payable_toman'=>true]),'missing_assumptions'=>$missing,
        'refund_exceeds_observed_quote'=>$mismatch,'expected_conversions'=>growthEconomicProjection($n,$a['conversion_bps']),
        'quoted_price_total_toman'=>$prices['sum_toman'],'expected_direct_cost_per_conversion_toman'=>$cost,
        'service_reward_cost_basis'=>$rewardBasis,'paired_reward_exposure'=>$exposure,
        'expected_service_reward_per_conversion_toman'=>$rewardBasis==='legacy_source_reward_not_supported'?null:$reward,
        'expected_service_reward_credit_toman'=>$rewardBasis==='legacy_source_reward_not_supported'?null:growthEconomicProjection($n,$a['conversion_bps'],$reward),
        'expected_new_cash_toman'=>growthEconomicProjection($n,$a['conversion_bps'],$a['new_cash_toman']),
        'expected_wallet_debit_toman'=>growthEconomicProjection($n,$a['conversion_bps'],$a['wallet_debit_toman']),
        'margin_terms'=>$margin,'contact_terms'=>$contact===null?null:[[$n,10000,-$contact]]];
}
function growthCommercialEconomicTerms(array $arm,?int $bps): ?array {
    if ($bps===null||$arm['margin_terms']===null||$arm['contact_terms']===null) return null;
    return [...array_map(static fn($f)=>[...$f,$bps],$arm['margin_terms']),...$arm['contact_terms']];
}
function growthCommercialEconomicReport(array $s,array $q,string $rewardSupport='unsupported'): array {
    $n=$s['paired_requests'];$fixed=$q['fixed_incremental_toman'];$capacity=$q['capacity_conversions'];
    $a=growthCommercialEconomicArm($q['ordinary'],$s['ordinary'],$n,$rewardSupport);
    $b=growthCommercialEconomicArm($q['offer'],$s['offer'],$n,$rewardSupport);
    $ordinary=growthCommercialEconomicTerms($a,$q['ordinary']['conversion_bps']);
    $c=growthCommercialEconomicArm($q['no_action'],$s['ordinary'],$n,$rewardSupport);
    $noAction=growthCommercialEconomicTerms($c,$q['no_action']['conversion_bps']);
    $c['expected_contribution_toman']=growthEconomicEstimate($noAction);
    $compare=static function(?int $rate)use($n,$fixed,$capacity,$b,$ordinary,$noAction):array {
        $offer=growthCommercialEconomicTerms($b,$rate);
        if ($offer!==null&&$fixed!==null) $offer[]=[-10000,$fixed];else $offer=null;
        $delta=$offer!==null&&$ordinary!==null?[...$offer,...array_map(static fn($f)=>[...$f,-1],$ordinary)]:null;
        return ['offer_conversion_bps'=>$rate,'expected_conversions'=>growthEconomicProjection($n,$rate),
            'expected_contribution_toman'=>growthEconomicEstimate($offer),
            'expected_service_reward_credit_toman'=>growthEconomicProjection($n,$rate,$b['expected_service_reward_per_conversion_toman']),
            'incremental_contribution_toman'=>growthEconomicEstimate($delta),
            'incremental_vs_no_action_toman'=>growthEconomicEstimate($offer!==null&&$noAction!==null?
                [...$offer,...array_map(static fn($f)=>[...$f,-1],$noAction)]:null),
            'capacity_headroom_conversions'=>growthEconomicEstimate($capacity!==null&&$rate!==null?[[10000,$capacity],[-$n,$rate]]:null)];
    };
    $base=$compare($q['offer']['conversion_bps']);
    $sensitivity=[];foreach ($q['offer_conversion_bps'] as $rate) $sensitivity[]=$compare($rate);
    $threshold=$ordinary!==null&&$b['contact_terms']!==null&&$fixed!==null?
        [...$ordinary,...array_map(static fn($f)=>[...$f,-1],$b['contact_terms']),[10000,$fixed]]:null;
    $breakEven=$threshold!==null&&$b['margin_terms']!==null?
        growthEconomicExpectedRateBreakEven($threshold,$b['margin_terms']):null;
    $a['expected_contribution_toman']=growthEconomicEstimate($ordinary);
    $b=array_merge($b,$base);
    unset($a['margin_terms'],$a['contact_terms'],$b['margin_terms'],$b['contact_terms'],$c['margin_terms'],$c['contact_terms']);
    return ['basis'=>'common_rate_per_paired_independent_request_not_take_up_or_actual_revenue',
        'population'=>$q['population'],'scope_requests'=>$s['scope_requests'],'paired_requests'=>$n,
        'unpaired_requests'=>$s['unpaired_requests'],'conditional_pairs'=>$s['conditional_pairs'],
        'whole_scope_quote_coverage'=>$n===$s['scope_requests'],'estimate_only'=>true,'launch_authorized'=>false,
        'observation_days'=>$q['observation_days'],'evidence_ref'=>$q['evidence_ref'],
        'fixed_incremental_toman'=>$fixed,'capacity_conversions'=>$capacity,
        'ordinary_without_proposed_offer'=>$a,'proposed_offer'=>$b,'no_action_under_ordinary_terms'=>$c,'break_even'=>$breakEven,
        'sensitivity'=>$sensitivity,'limitations'=>['shared_rate_assumption_not_per_customer_prediction',
            'paired_prices_under_stated_terms_not_admission','unknown_quotes_not_zero',
            'ordinary_may_include_existing_offers','no_action_uses_ordinary_terms_and_separate_explicit_assumptions','fixed_cost_applied_to_modeled_paired_scope',
            'capacity_input_not_live_provider_capacity','reward_cost_assumption_excludes_credit_from_other_direct_costs',
            'quote_maximum_is_not_expected_or_actual_credit','legacy_unsupported_source_excludes_service_rewards']];
}
