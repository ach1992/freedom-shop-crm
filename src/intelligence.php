<?php
declare(strict_types=1);

// No persistent customer histories or duplicate financial records. Stream
// the per-account native evidence into aggregate cohorts in one snapshot.
const GROWTH_SIGNUP_HORIZONS=[7,30,90];
const GROWTH_REPEAT_HORIZONS=[30,90];
const GROWTH_JOURNEY_FIELDS=['staff','registered','first_service','first_buy','invalid_dates','unknown_sales',
    'first_request','first_admission','next_sub'];

// The integer seconds domain is the actual bound; maturity is tested by
// elapsed time, not by adding a potentially overflowing future epoch.
function growthCohortDays(mixed $value): array {
    if (is_string($value)) $value=explode(',',$value);
    if (!is_array($value)||!array_is_list($value)||!$value)
        throw new RuntimeException('cohort_invalid_days');
    $out=[];
    foreach ($value as $v) {
        if (is_string($v)&&preg_match('/^[1-9][0-9]*$/D',$v)&&(string)(int)$v===$v) $v=(int)$v;
        if (!is_int($v)||$v<1||$v>intdiv(PHP_INT_MAX,86400))
            throw new RuntimeException('cohort_invalid_days');
        $out[$v]=$v;
    }
    sort($out,SORT_NUMERIC);
    return $out;
}

function growthJourneyInitial(?array $days=null): array {
    return ['quality'=>array_fill_keys(['inventory_accounts','staff_or_agent_accounts','customer_accounts','unknown_registration_accounts',
        'registered_accounts','history_review_accounts','eligible_history_accounts','invalid_sale_date_accounts',
        'unknown_native_sale_accounts','pre_registration_service_accounts',
        'prior_service_without_first_buy_accounts','eligible_observed_first_buy_accounts'],0),
        'registrations'=>[],'first_buys'=>[],'signup_days'=>$days??GROWTH_SIGNUP_HORIZONS,'repeat_days'=>$days??GROWTH_REPEAT_HORIZONS];
}
function growthJourneySignupInitial(array $days): array {
    $r=['registered_accounts'=>0,'history_review_accounts'=>0,'eligible_history_accounts'=>0,'windows'=>[]];
    foreach ($days as $d) $r['windows'][$d]=array_fill_keys(['mature_registered','mature_history_review',
        'mature_eligible','observed_buy_request','observed_checkout_admission','observed_positive_buy'],0);
    return $r;
}
function growthJourneyRepeatInitial(array $days): array {
    $r=['observed_first_buy_accounts'=>0,'windows'=>[]];
    foreach ($days as $d) $r['windows'][$d]=array_fill_keys(['mature_buyers','observed_repeat_subscription',
        'retained_positive_service_net_toman'],0);
    return $r;
}
function growthJourneyAdd(array &$out,array $r,int $cutoff): void {
    $fields=[...GROWTH_JOURNEY_FIELDS,...array_map(static fn($d)=>'value'.$d,$out['repeat_days'])];
    if (array_diff($fields,array_keys($r)) || array_diff(array_keys($r),$fields))
        throw new RuntimeException('journey_fact_contract_mismatch');
    $r=array_map('growthUInt',$r);
    if ($r['staff']>1 || $r['registered']>$cutoff || $r['first_service']>$cutoff || $r['first_buy']>$cutoff ||
        $r['first_request']>$cutoff || $r['first_admission']>$cutoff || $r['next_sub']>$cutoff ||
        ($r['first_buy']>0 && ($r['first_service']===0 || $r['first_service']>$r['first_buy'])) ||
        ($r['next_sub']>0 && ($r['first_buy']===0 || $r['next_sub']<=$r['first_buy'])))
        throw new RuntimeException('journey_invalid_fact');
    $prev=0;foreach ($out['repeat_days'] as $d) {
        if ($r['value'.$d]<$prev) throw new RuntimeException('journey_invalid_fact');
        $prev=$r['value'.$d];
    }
    $q=&$out['quality'];++$q['inventory_accounts'];
    if ($r['staff']) {++$q['staff_or_agent_accounts'];return;}
    ++$q['customer_accounts'];
    $reg=$r['registered'];$buy=$r['first_buy'];$first=$r['first_service'];
    $reasons=['invalid_sale_date_accounts'=>$r['invalid_dates']>0,'unknown_native_sale_accounts'=>$r['unknown_sales']>0,
        'pre_registration_service_accounts'=>$reg>0&&$first>0&&$first<$reg,
        'prior_service_without_first_buy_accounts'=>$first>0&&($buy===0||$first<$buy)];
    foreach ($reasons as $k=>$yes) if ($yes) ++$q[$k];
    if ($reg===0) {++$q['unknown_registration_accounts'];return;}
    $review=in_array(true,$reasons,true);
    ++$q['registered_accounts'];++$q[$review?'history_review_accounts':'eligible_history_accounts'];
    $month=gmdate('Y-m',$reg);
    $out['registrations'][$month]??=growthJourneySignupInitial($out['signup_days']);
    $c=&$out['registrations'][$month];++$c['registered_accounts'];
    ++$c[$review?'history_review_accounts':'eligible_history_accounts'];
    foreach ($out['signup_days'] as $d) {
        $seconds=$d*86400;
        if ($cutoff-$reg<$seconds) continue;
        $w=&$c['windows'][$d];++$w['mature_registered'];
        if ($review) {++$w['mature_history_review'];unset($w);continue;}
        ++$w['mature_eligible'];
        foreach (['first_request'=>'observed_buy_request','first_admission'=>'observed_checkout_admission','first_buy'=>'observed_positive_buy'] as $k=>$v)
            if ($r[$k]>=$reg&&$r[$k]-$reg<$seconds) ++$w[$v];
        unset($w);
    }
    unset($c);
    if ($review||$buy===0) return;
    ++$q['eligible_observed_first_buy_accounts'];
    $month=gmdate('Y-m',$buy);
    $out['first_buys'][$month]??=growthJourneyRepeatInitial($out['repeat_days']);
    $c=&$out['first_buys'][$month];++$c['observed_first_buy_accounts'];
    foreach ($out['repeat_days'] as $d) {
        $seconds=$d*86400;
        if ($cutoff-$buy<$seconds) continue;
        $w=&$c['windows'][$d];++$w['mature_buyers'];
        if ($r['next_sub']>$buy&&$r['next_sub']-$buy<$seconds) ++$w['observed_repeat_subscription'];
        $w['retained_positive_service_net_toman']=growthAdd($w['retained_positive_service_net_toman'],$r['value'.$d]);
        unset($w);
    }
}
function growthJourneyFinish(array $r,int $inventory): array {
    $q=$r['quality'];
    if ($q['inventory_accounts']!==$inventory || $q['customer_accounts']+$q['staff_or_agent_accounts']!==$inventory ||
        $q['unknown_registration_accounts']+$q['registered_accounts']!==$q['customer_accounts'] ||
        $q['eligible_history_accounts']+$q['history_review_accounts']!==$q['registered_accounts'])
        throw new RuntimeException('journey_inventory_mismatch');
    ksort($r['registrations']);ksort($r['first_buys']);
    $reg=[];$buys=[];
    foreach ($r['registrations'] as $month=>$row) {
        $windows=[];
        foreach ($row['windows'] as $d=>$w) {
            $n=$w['mature_eligible'];
            $windows[]=['days'=>$d]+$w+['observed_positive_buy_rate'=>$n?$w['observed_positive_buy']/$n:null];
        }
        $row['windows']=$windows;$reg[]=['month_utc'=>$month]+$row;
    }
    foreach ($r['first_buys'] as $month=>$row) {
        $windows=[];
        foreach ($row['windows'] as $d=>$w) {
            $n=$w['mature_buyers'];
            $windows[]=['days'=>$d]+$w+['observed_repeat_rate'=>$n?$w['observed_repeat_subscription']/$n:null,
                'retained_net_per_buyer_toman'=>$n?$w['retained_positive_service_net_toman']/$n:null];
        }
        $row['windows']=$windows;$buys[]=['month_utc'=>$month]+$row;
    }
    return ['data_quality'=>$q,'registration_cohorts'=>$reg,'first_buy_cohorts'=>$buys];
}
function growthIntelligenceRows(mysqli $db,string $query,array $dimensions,array $counts,string $total,array $bounded=[]): array {
    $rows=[];$seen=[];
    foreach (growthRows($db,$query) as $row) {
        if (array_diff(array_keys($row),[...array_keys($dimensions),...$counts]) ||
            array_diff([...array_keys($dimensions),...$counts],array_keys($row)))
            throw new RuntimeException('intelligence_row_contract_mismatch');
        $r=[];$key=[];
        foreach ($dimensions as $k=>$allowed) {
            $v=$row[$k];
            if (!is_string($v) || ($allowed!==null?!in_array($v,$allowed,true):
                !preg_match($k==='period'?'/^(?:[0-9]{4,}-[0-9]{2}|unknown_date|future_date)$/D':'/^[a-z][a-z0-9_]*$/D',$v)))
                throw new RuntimeException('intelligence_invalid_dimension');
            $r[$k]=$v;$key[]=$v;
        }
        foreach ($counts as $k) $r[$k]=growthUInt($row[$k]);
        $id=growthJson($key);
        if (isset($seen[$id])||$r[$total]===0) throw new RuntimeException('intelligence_invalid_partition');
        foreach ($bounded as $k) if ($r[$k]>$r[$total]) throw new RuntimeException('intelligence_invalid_count');
        $seen[$id]=true;$rows[]=$r;
    }
    return $rows;
}
function growthIntelligenceSource(array $instance,string &$stage,?array $days=null): array {
    $stage='source_connect';$db=growthConnect($instance['source']);
    try {
        $stage='source_snapshot';
        $db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $db->query("SET SESSION optimizer_switch='derived_merge=off,split_materialized=off'");
        $db->query('SET SESSION max_statement_time='.($instance['lifecycle_timeout_seconds']??20));
        $db->begin_transaction(MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
        $meta=growthOne($db,'SELECT UNIX_TIMESTAMP() AS cutoff,@@session.time_zone AS session_time_zone,VERSION() AS server_version');
        $cutoff=growthUInt($meta['cutoff']);$stage='compile_intelligence';
        $root=realpath($instance['native_root']);if ($root===false) throw new RuntimeException('native_source_unavailable');
        $bundle=growthBundle('generate_lifecycle_review_sql.php',$root,$cutoff,'intelligence',$days);
        $queries=$bundle['queries'];
        if (array_keys($queries)!==['journey_rows','sales_monthly','service_stages','payment_stages'])
            throw new RuntimeException('intelligence_query_contract_mismatch');
        $native=growthNativeIdentity([$bundle],$root);$stage='source_schema';$schema=growthSchemaIdentity($db,$queries);
        $stage='journey';
        $i=array_map('growthUInt',growthOne($db,'SELECT COUNT(*) users,COUNT(DISTINCT userid) distinct_users FROM users'));
        if ($i['users']!==$i['distinct_users']) throw new RuntimeException('source_duplicate_customer_identity');
        $data=growthJourneyInitial($days);
        $rows=$db->query($queries['journey_rows'],MYSQLI_USE_RESULT);
        try {while ($r=$rows->fetch_assoc()) growthJourneyAdd($data,$r,$cutoff);}
        finally {$rows->free();}
        $data=growthJourneyFinish($data,$i['users']);
        $stage='sales_monthly';
        $data['monthly_sales']=growthIntelligenceRows($db,$queries['sales_monthly'],
            ['period'=>null,'route'=>['buy','renew','auto','volume','time']],
            ['operations','distinct_owner_ids','retained_positive_net'],'operations',['distinct_owner_ids']);
        $age=['0-2','3-7','8-30','31+','unknown'];$stage='service_stages';
        $data['service_operation_stages']=growthIntelligenceRows($db,$queries['service_stages'],
            ['origin'=>['checkout','automatic_renewal'],'kind'=>['BUY','RENEW','ADD_VOLUME','ADD_TIME'],
             'stage'=>['awaiting_funds','funded','prepared','dispatching','applied','completed','cancelled','other'],'age_band'=>$age],
            ['operations','current_owner_matches','debit_reference_rows','refund_reference_rows','failure_code_present'],'operations',
            ['current_owner_matches','debit_reference_rows','refund_reference_rows','failure_code_present']);
        $stage='payment_stages';
        $data['payment_attempt_stages']=growthIntelligenceRows($db,$queries['payment_stages'],
            ['provider'=>null,'stage'=>['creating','pending','checking','review','fulfilling','done','expired','cancelled','failed','other'],
             'purpose'=>['buy','renew','wallet_topup','volume','time','other'],'age_band'=>$age],
            ['attempts','wallet_credit_reference_rows','service_operation_reference_rows'],'attempts',
            ['wallet_credit_reference_rows','service_operation_reference_rows']);
        $stage='source_reconcile';
        if ($native!==growthNativeIdentity([$bundle],$root)) throw new RuntimeException('native_source_changed_during_refresh');
        if ($schema!==growthSchemaIdentity($db,$queries)) throw new RuntimeException('source_schema_changed_during_refresh');
        $db->commit();
        return ['source_cutoff'=>$cutoff,'source'=>['native'=>$native,'schema'=>$schema,'query_sha256'=>hash('sha256',growthJson($queries)),
            'server_version'=>$meta['server_version'],'session_time_zone'=>$meta['session_time_zone'],
            'native_reference'=>'intelligence_dependency_set_not_lifecycle_reference'],'inventory'=>$i,'intelligence'=>$data];
    } catch (Throwable $e) {
        try {$db->rollback();}catch(Throwable){}
        throw $e;
    } finally {$db->close();}
}
function growthIntelligenceRun(array $config,?string $selected,?array $days=null): array {
    if ($days!==null) $days=growthCohortDays($days);
    $results=[];$ok=true;
    foreach (growthVisibleInstances($config) as $key=>$instance) {
        $key=(string)$key;if ($selected!==null&&$selected!==$key) continue;
        $base=['instance'=>$key,'name'=>is_array($instance)&&is_string($instance['name']??null)?$instance['name']:$key];
        $stage='instance_config';
        try {
            growthValidateInstance($key,$instance,$config['analytics']);
            $results[$key]=$base+growthIntelligenceSource($instance,$stage,$days);
        }catch(Throwable $e){$ok=false;$results[$key]=$base+['error'=>growthError($e,$stage)];}
    }
    return ['format_version'=>GROWTH_FORMAT,'command'=>'intelligence','ok'=>$ok,'instances'=>(object)$results,
        'limitations'=>['independent_current_source_snapshots','retained_history_not_complete_lifetime','request_dates_not_exact_completion_times',
            'current_customer_flags_not_historical_population','cohort_history_review_excluded_not_zero','signup_stages_not_nested_funnel',
            'unobserved_plan_view_first_usage_and_churn_reason','monthly_sales_include_all_retained_owners',
            'stage_counts_current_state_not_historical_or_causal','ledger_references_not_verified_cash_or_service',
            'provider_quality_capacity_consent_cost_not_verified','retained_positive_net_not_ltv_or_profit']]+($days===null?[]:['cohort_days'=>$days]);
}

// Descriptive Wilson score interval for the observed binary primary endpoint.
// No automatic significance/launch gate and no alternative outcome calculation.
function growthExperimentWilson(int $n,int $k): ?array {
    if ($n<0||$k<0||$k>$n) throw new RuntimeException('experiment_invalid_counts');
    if ($n===0) return null;
    $p=$k/$n;$z=1.959963984540054;$z2=$z*$z;$den=1+$z2/$n;
    $center=($p+$z2/(2*$n))/$den;$half=$z*sqrt(($p*(1-$p)+$z2/(4*$n))/$n)/$den;
    return ['lower'=>max(0.0,$center-$half),'upper'=>min(1.0,$center+$half)];
}
// The existing Wilson/Newcombe arithmetic is shared by the fixed primary
// endpoint and the mature all-assigned longitudinal subscription endpoints.
function growthExperimentDifferenceInterval(array $t,array $c,?float $delta): ?array {
    if ($t['wilson_95']===null||$c['wilson_95']===null) return null;
    $p=$t['rate'];$q=$c['rate'];$d=$p-$q;
    if ($delta===null||abs($delta-100*$d)>1e-10) throw new RuntimeException('experiment_difference_mismatch');
    return ['lower_pp'=>100*max(-1.0,$d-hypot($p-$t['wilson_95']['lower'],$c['wilson_95']['upper']-$q)),
        'upper_pp'=>100*min(1.0,$d+hypot($t['wilson_95']['upper']-$p,$q-$c['wilson_95']['lower']))];
}
function growthLongHorizonIntervals(array $value): array {
    $out=[];
    foreach (['subscription'=>['observed_subscription_owners','observed_subscription_rate','observed_subscription_rate_pp'],
        'repeat_subscription'=>['observed_repeat_subscription_owners','observed_repeat_subscription_rate','observed_repeat_subscription_rate_pp']] as $key=>[$count,$rateKey,$difference]) {
        $arms=[];
        foreach (['treatment','control'] as $name) {
            $a=$value['arms'][$name];$n=growthUInt($a['assigned']);$k=growthUInt($a[$count]);$rate=$a[$rateKey];
            if ($k>$n||($rate!==null&&($n===0||$a['coverage_review_accounts']!==0||!$value['observed']||abs($rate-$k/$n)>1e-12)))
                throw new RuntimeException('campaign_value_rate_mismatch');
            $arms[$name]=['rate'=>$rate,'wilson_95'=>$value['window_elapsed']&&$rate!==null?growthExperimentWilson($n,$k):null];
        }
        $t=$arms['treatment'];$c=$arms['control'];$delta=$value['difference'][$difference];
        if (($t['wilson_95']===null||$c['wilson_95']===null)&&$delta!==null)
            throw new RuntimeException('campaign_value_difference_mismatch');
        $out[$key]=['treatment_wilson_95'=>$t['wilson_95'],'control_wilson_95'=>$c['wilson_95'],
            'difference_interval_95_pp'=>growthExperimentDifferenceInterval($t,$c,$delta)];
    }
    return ['method'=>'wilson_95_newcombe_independent_descriptive','endpoints'=>$out,
        'limitations'=>['mature_observed_binary_endpoints_only','later_campaign_exposure_not_measured',
            'interval_assumes_independent_binary_observations','no_sequential_or_multiple_test_adjustment','no_financial_interval_or_causal_claim']];
}
function growthExperimentComparison(array $outcome): array {
    $arms=[];$warnings=[];
    $buy=$outcome['primary_endpoint']==='unique_positive_completed_buy';
    $field=$buy?'unique_positive_buy':'unique_positive_completed';
    foreach (['treatment','control'] as $name) {
        $a=$outcome['arms'][$name];$n=growthUInt($a['assigned']);$k=growthUInt($a[$field]);
        if ($k>$n) throw new RuntimeException('experiment_invalid_counts');
        $rate=$a['rate'];
        if ($rate!==null&&($n===0||$a['unknown']!==0||abs($rate-$k/$n)>1e-12)) throw new RuntimeException('experiment_rate_mismatch');
        $arms[$name]=['assigned'=>$n,'observed_primary'=>$k,'rate'=>$rate,
            'wilson_95'=>$rate===null?null:growthExperimentWilson($n,$k)];
        if (!$n) $warnings[]=$name.'_empty_arm';
        if ($a['unknown']>0) $warnings[]=$name.'_unknown_financial_facts';
    }
    $t=$arms['treatment'];$c=$arms['control'];$delta=$outcome['incremental_rate_pp'];
    // Newcombe's independent score interval remains descriptive.
    $interval=growthExperimentDifferenceInterval($t,$c,$delta);
    if ($outcome['status']==='NOT_STARTED') $warnings[]='observation_not_started';
    elseif ($outcome['status']==='WINDOW_OPEN') $warnings[]='observation_window_open';
    if (!$outcome['admission_window_elapsed']||$outcome['window_days']<$outcome['admission_days'])
        $warnings[]='fixed_admission_not_fully_observed';
    if (isset($outcome['native']['recipient_identity_complete'])&&!$outcome['native']['recipient_identity_complete'])
        $warnings[]='recipient_identity_evidence_incomplete';
    return ['method'=>'wilson_95_newcombe_independent_descriptive','primary_endpoint'=>$outcome['primary_endpoint'],
        'arms'=>$arms,'observed_difference_pp'=>$delta,'difference_interval_95_pp'=>$interval,
        'warnings'=>$warnings,'limitations'=>['observed_fixed_arm_endpoint_not_automatic_causal_proof',
            'interval_assumes_independent_binary_observations','no_sequential_or_multiple_test_adjustment',
            'current_ledger_state_may_change','no_economic_or_launch_decision']];
}
function growthExperimentLearningInput(mixed $raw): bool {
    if ($raw===null) return false;
    try {$q=is_string($raw)?json_decode($raw,false,512,JSON_THROW_ON_ERROR):$raw;}
    catch(JsonException) {throw new RuntimeException('experiment_invalid_view');}
    if (!$q instanceof stdClass||array_diff(array_keys(get_object_vars($q)),['view'])||
        !in_array($q->view??'detail',['detail','learning'],true))
        throw new RuntimeException('experiment_invalid_view');
    return ($q->view??'detail')==='learning';
}
function growthExperimentRun(array $config,?string $selected,?int $days,?string $campaign,bool $journey=false,bool $learning=false): array {
    $r=growthMeasurementRun($config,($journey||$learning)?'campaign_journey':'outcomes',$selected,$days,$campaign,true);
    $r['command']=$journey?'campaign_journey':'experiment_review';
    foreach ($r['campaigns'] as &$row) if ($row['measurement_status']==='reported') {
        if (isset($row['outcome']['long_horizon_error'])) {$r['ok']=false;$r['complete']=false;}
        elseif (isset($row['outcome']['long_horizon'])) {
            try {$row['outcome']['long_horizon']['rate_intervals']=growthLongHorizonIntervals($row['outcome']['long_horizon']);}
            catch(Throwable $e){$row['outcome']['long_horizon']['rate_intervals_error']=growthError($e,'campaign_value_intervals');$r['ok']=false;$r['complete']=false;}
        }
        try {$row['comparison']=growthExperimentComparison($row['outcome']);}
        catch(Throwable $e){$row['comparison']=null;$row['comparison_error']=growthError($e,'experiment_comparison');$r['ok']=false;$r['complete']=false;}
    }
    unset($row);
    if ($learning) {
        $r['view']='learning';
        $r['campaigns']=array_map('growthExperimentLearningEvidence',$r['campaigns']);
        $r['learning_workflow']=[
            'comparison_basis'=>'Each campaign is a separate immutable fixed-arm observation, not a pooled effect or randomized proof. Control is the original assignment, not proven absence of other promotions.',
            'use'=>'Compare primary endpoints only with the same scope, admission and elapsed observation windows. Check coverage, exposure context and uncertainty before choosing a next test. Null is unavailable, not zero.',
            'details'=>['command'=>'campaign_journey','days'=>$days,'campaign'=>'campaign_id from this result'],
            'retrospective'=>['command'=>'decision_intelligence','query'=>['days'=>$days,'view'=>'summary'],
                'description'=>'Existing observed historical return/backtest, separate source and denominator; not validation of an offer effect.'],
            'launch_authorized'=>false];
    }
    return $r;
}

/** A compact consumer projection of the existing measurement, journey
 * and fixed-arm comparison owners. No new scores, effects or pooling. */
function growthExperimentLearningEvidence(array $row): array {
    $out=$row['outcome']??null;$comparison=$row['comparison']??null;
    $m=$row['measurement']??null;$long=$out['long_horizon']??null;$j=$out['journey']??null;
    $evidence=array_intersect_key($row,array_flip(['campaign_id','instance','protected','assigned','measurement_status',
        'journey_status','error','journey_error','comparison_error']));
    $evidence['context']=$m===null?null:array_intersect_key($m,array_flip(['source_id','start','admission_days',
        'primary_endpoint','scope_server_ids','binding',...GROWTH_MEASUREMENT_IDS]));
    $evidence['assignment_sha256']=$out['assignment_sha256']??null;
    $evidence['observed_at']=$out['observed_at']??null;
    $evidence['observation_days']=$out['window_days']??null;
    $evidence['status']=$out['status']??null;
    $evidence['primary']=null;$evidence['long_value']=null;$evidence['exposure']=null;
    if ($out!==null&&$comparison!==null) {
        $primary=$comparison;
        $primary['admission_window_mature']=$out['admission_window_elapsed']&&$out['window_days']>=$out['admission_days']&&$out['status']!=='NOT_STARTED';
        foreach (['treatment','control'] as $arm) {
            $primary['arms'][$arm]+=array_intersect_key($out['arms'][$arm],array_flip(['unknown','admitted','funded','completed',
                'completed_positive_net','completed_net_per_assigned','post_admission_followup']));
        }
        $primary['incremental_completed_net_per_assigned']=$out['incremental_completed_net_per_assigned'];
        $evidence['primary']=$primary;
    }
    if ($long!==null) {
        $value=array_intersect_key($long,array_flip(['window_start','window_end_exclusive','source_cutoff','observed','window_elapsed',
            'native_sha256','schema_sha256','query_sha256','difference','rate_intervals','rate_intervals_error','limitations']));
        foreach (['treatment','control'] as $arm)
            $value['arms'][$arm]=array_intersect_key($long['arms'][$arm],array_flip(['assigned','current_accounts','missing_current_accounts',
                'coverage_review_accounts','invalid_date_events','unknown_sale_events','retained_positive_service_net_toman',
                'retained_net_per_assigned_toman','positive_service_operations','observed_subscription_owners','observed_subscription_rate',
                'observed_repeat_subscription_owners','observed_repeat_subscription_rate','routes']));
        $evidence['long_value']=$value;
    } elseif(isset($out['long_horizon_error'])) $evidence['long_value_error']=$out['long_horizon_error'];
    if (isset($out['native'])) {
        $n=$out['native'];
        $evidence['exposure']=['original'=>array_intersect_key($n,array_flip(['rule_status','frozen_count',
            'retained_recipient_count','recipient_identity_complete','broadcast','audience_evidence','promotion'])),
            'journey'=>$j===null?null:['registered'=>$j['registered'],'complete'=>$j['complete'],'source_cutoff'=>$j['source_cutoff'],
                'aggregate'=>$j['aggregate']],
            'journey_error'=>$out['journey_error']??null,
            'advertising'=>$out['advertising']??null,
            'basis'=>'Original and registered occurrence evidence; acknowledgement is not reading/consent, attribution is not fixed-arm effect.'];
    }
    $evidence['limitations']=['not_pooled','original_control_not_proven_no_other_offer',
        'no_automatic_causal_transfer','retrospective_evidence_not_prediction','no_launch_authority'];
    return $evidence;
}
