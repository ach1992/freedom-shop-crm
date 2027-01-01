<?php
declare(strict_types=1);

// Runs inside the existing isolated Native PHP reader. Profile and purchase
// facts share the same READ ONLY transaction, native identity and cutoff.
require_once __DIR__.'/decision.php';
require_once __DIR__.'/planning.php';

function growthDecisionBundle(string $root,int $cutoff,?int $id): array {
    $b=growthBundle('generate_lifecycle_review_sql.php',$root,$cutoff,$id===null?'customers':'customer_detail');
    $q=$b['queries']['customer_profiles']??null;
    if (!is_string($q)||array_keys($b['queries'])!==['customer_profiles',...GROWTH_CUSTOMER_SECTIONS]||
        substr_count($q,'/*CUSTOMER_WHERE*/')!==1||substr_count($q,'/*CUSTOMER_ORDER*/')!==1)
        throw new RuntimeException('customer_query_contract_mismatch');
    return $b;
}
// Owner and date qualification are P11 projections of the shared P10
// evidence, not a new sale relation. A compatible legacy date is still a
// UID-only proxy; it does not establish the original internal owner.
function growthDecisionDisposition(string $owner,?int $ts,?int $registered,int $cutoff): array {
    if ($owner==='different_native_owner') return ['different_native_owner',false];
    if ($owner==='missing') return ['unknown_identity',true];
    if ($ts===null||$ts<=0) return ['undated',true];
    if ($ts>$cutoff) return ['future',false];
    if ($owner==='legacy_uid_only'&&$registered===null) return ['legacy_registration_unknown',true];
    if ($registered!==null&&$ts<$registered)
        return $owner==='legacy_uid_only'?['legacy_before_registration',false]:['native_before_registration',true];
    return [null,false];
}
function growthDecisionCountFact(array &$bucket,array $f,bool $sub): void {
    $bucket['positive_events']=growthAdd($bucket['positive_events']??0,1);
    $bucket['retained_net_toman']=growthAdd($bucket['retained_net_toman']??0,$f['net_toman']);
    $bucket['subscription_events']=growthAdd($bucket['subscription_events']??0,(int)$sub);
}
// Unallocated date evidence can affect every window. Dated evidence affects
// only its own financial window; subscription uncertainty before an elapsed
// endpoint can also affect its prior-recency or observed-return membership.
function growthDecisionIssue(array &$s,string $reason,?int $ts,bool $sub,bool $uncertain,array $w): void {
    $s['review_reasons'][$reason]=growthAdd($s['review_reasons'][$reason]??0,1);
    foreach (['current','previous'] as $key) {
        $win=$w[$key];
        if ($ts===null||$ts<=0||growthPurchaseInside($ts,$win)) {
            $kind=$uncertain?'uncertainty':'excluded';
            $s[$key][$kind][$reason]=growthAdd($s[$key][$kind][$reason]??0,1);
        }
        if ($uncertain&&$sub&&($ts===null||$ts<=0||$ts<$win['end_exclusive']))
            $s[$key]['subscription_uncertainty']=growthAdd($s[$key]['subscription_uncertainty']??0,1);
    }
}
function growthDecisionLatestSubscription(?array $old,array $f): array {
    $next=['request_at'=>$f['request_at'],'net_toman'=>$f['net_toman'],'server_id'=>$f['server_id'],
        'plan_id'=>$f['plan_id'],'owner_status'=>$f['owner_status']];
    $key=static fn(array $v)=>[$v['request_at'],$v['net_toman'],$v['server_id']??0,$v['plan_id']??0,$v['owner_status']==='current'?1:0];
    return $old===null||$key($next)>$key($old)?$next:$old;
}
function growthDecisionObserve(array &$states,array $row,array $f,?int $uid,array $w,int $cutoff): void {
    $id=growthCustomerId($row['current_customer_id']);
    if ($id===null) return; // Orphans stay in the P10 portfolio, not a current profile.
    $s=&$states[$id];if ($s===null) $s=[];
    $ts=$f['request_at'];$sub=in_array($f['route'],['buy','renew','auto'],true);
    $owner=$uid===null?'missing':$f['owner_status'];
    $registered=growthCustomerId($row['registered_at']);
    [$reason,$uncertain]=growthDecisionDisposition($owner,$ts,$registered,$cutoff);
    if (!isset($s['owner_evidence'][$owner])) $s['owner_evidence'][$owner]=[];
    growthDecisionCountFact($s['owner_evidence'][$owner],$f,$sub);
    if ($reason!==null) {
        if (!isset($s['unallocated_evidence'][$reason])) $s['unallocated_evidence'][$reason]=[];
        growthDecisionCountFact($s['unallocated_evidence'][$reason],$f,$sub);
        growthDecisionIssue($s,$reason,$ts,$sub,$uncertain,$w);return;
    }
    if (!isset($s['history'])) $s['history']=[];
    $h=&$s['history'];
    growthDecisionCountFact($h,$f,$sub);
    if (!isset($h['by_owner'][$owner])) $h['by_owner'][$owner]=[];
    growthDecisionCountFact($h['by_owner'][$owner],$f,$sub);
    $h['last_paid_at']=max($h['last_paid_at']??0,$ts);
    if ($ts>=$cutoff-90*86400) $h['retained_net90_toman']=growthAdd($h['retained_net90_toman']??0,$f['net_toman']);
    if ($sub) {
        $s['occasions']??=[];
        $unit=$f['units'][$f['source_kind']==='legacy'?'purchased_duration_seconds':'effective_duration_seconds'];
        $duration=$f['aggregation_quantity']===1&&$unit['state']==='finite'?$unit['per_unit']:null;
        growthDecisionOccasion($s['occasions'],$ts,$duration);
        $h['first_subscription_at']=min($h['first_subscription_at']??$ts,$ts);
        $h['last_subscription']=growthDecisionLatestSubscription($h['last_subscription']??null,$f);
    } else $h[$f['route'].'_events']=growthAdd($h[$f['route'].'_events']??0,1);
    unset($h);
    foreach (['current','previous'] as $key) {
        $win=$w[$key];
        if ($sub) {
            if ($ts<$win['start']) {
                $s['prior_days'][$key]??=[];
                growthDecisionOccasion($s['prior_days'][$key],$ts,$duration);
            }
            if ($ts<$win['end_exclusive']) $s[$key]['last_subscription']=growthDecisionLatestSubscription($s[$key]['last_subscription']??null,$f);
            if (growthPurchaseInside($ts,$win)) $s['observed_subscription'][$key]=true;
        }
        if (!growthPurchaseInside($ts,$win)) continue;
        $period=&$s[$key];
        // The account-local window consumes only financial totals,
        // legacy provenance and purchased volume. The portfolio accumulator
        // retains all dimensions, quantities and distinct-account evidence.
        if (!isset($period['group'])) $period['group']=growthPurchaseEmptyGroup(
            ['purchased_volume_bytes'],['positive_events','net_toman'])+['legacy_uid_only_events'=>0];
        growthPurchaseAddFact($period['group'],$f,$uid);
        if ($sub) {
            $period['subscriptions']=growthAdd($period['subscriptions']??0,1);
            $period['subscription_net']=growthAdd($period['subscription_net']??0,$f['net_toman']);
        } else {
            $route=$f['route'];
            $period[$route]=growthAdd($period[$route]??0,1);
            if ($key==='current') {
                // Keep only the latest evidence per route. A tie between
                // different plans cannot identify an upgrade target.
                $last=$s['latest_addons'][$route]??null;
                $pair=[$f['server_id'],$f['plan_id']];
                if (!$last||$last['at']<$ts) $s['latest_addons'][$route]=['at'=>$ts,'pair'=>$pair];
                elseif ($last['at']===$ts&&$last['pair']!==$pair) $s['latest_addons'][$route]['pair']=null;
            }
        }
        unset($period);
    }
}
function growthDecisionObserveUncertainty(array &$states,array $r,?int $ts,array $w,int $cutoff): void {
    $id=growthCustomerId($r['current_customer_id']);if ($id===null) return;
    $s=&$states[$id];if ($s===null) $s=[];
    $route=$r['route'];if (!in_array($route,GROWTH_PURCHASE_ROUTES,true)) throw new RuntimeException('decision_uncertainty_route');
    $sub=in_array($route,['buy','renew','auto'],true);
    $match=$r['current_owner_matches']===null?null:growthUInt($r['current_owner_matches']);
    if ($r['reason']!=='unknown_native_sale'||$match===null||$match>1)
        throw new RuntimeException('decision_uncertainty_owner');
    $owner=$match===1?'current':'different_native_owner';
    [$reason,$uncertain]=growthDecisionDisposition($owner,$ts,growthCustomerId($r['registered_at']),$cutoff);
    // Unverified sale, even with compatible attribution, remains unknown.
    // A proven previous owner or out-of-time event is not current history.
    $why=$r['reason'].($reason===null?'':'_'.$reason);
    growthDecisionIssue($s,$why,$ts,$sub,$reason===null||$uncertain,$w);
}
const GROWTH_DECISION_TIMING_BANDS=['timing_unknown','timing_within_tolerance','timing_overdue','timing_long_overdue'];
function growthDecisionBacktestInitial(array $windows): array {
    $out=[];
    foreach (['previous','current'] as $key) {
        $w=$windows[$key];$out[$key]=$w+array_fill_keys(GROWTH_DECISION_TIMING_BANDS,['accounts'=>0,'observed_next_subscription'=>0])+['prior_recent'=>['accounts'=>0,'observed_next_subscription'=>0],
            'prior_older'=>['accounts'=>0,'observed_next_subscription'=>0],
            'prior_subscription_history_review'=>0,'no_observed_prior_subscription'=>0];
    }
    return $out;
}
function growthDecisionBacktestAdd(array &$backtests,array $p,array $s): void {
    foreach ($backtests as $key=>&$w) {
        $days=$s['prior_days'][$key]??[];
        $prior=$days['last']??null;
        if (!$p['identity_known']||($s[$key]['subscription_uncertainty']??0)>0||
            ($prior!==null&&($p['registered_at']===null||$p['registered_at']>$prior))) {
            ++$w['prior_subscription_history_review'];continue;
        }
        if ($prior===null) {++$w['no_observed_prior_subscription'];continue;}
        $band=$w['start']-$prior<=$w['end_exclusive']-$w['start']?'prior_recent':'prior_older';
        $timing=growthDecisionCadence($days,$w['start'],false);
        foreach ([$band,$timing['timing_band']] as $group) {
            ++$w[$group]['accounts'];
            if ($s['observed_subscription'][$key]??false) ++$w[$group]['observed_next_subscription'];
        }
    }
    unset($w);
}
function growthDecisionBacktestFinish(array $out): array {
    foreach ($out as &$w) foreach (['prior_recent','prior_older',...GROWTH_DECISION_TIMING_BANDS] as $band) {
        $n=$w[$band]['accounts'];$k=$w[$band]['observed_next_subscription'];
        $w[$band]['observed_return_rate']=$n?$k/$n:null;
        $w[$band]['descriptive_interval_95']=growthExperimentWilson($n,$k);
    }
    unset($w);
    return ['retrospective_windows'=>$out,'basis'=>'observed_retained_subscription_before_cutoff_and_next_subscription_within_elapsed_window',
        'limitations'=>['current_surviving_accounts_only','current_refunds_and_retained_history_not_historical_asof',
            'current_status_not_used_as_historical_feature','subscription_uncertainty_scoped_to_each_endpoint','history_review_separate','not_randomized_holdout_or_churn_probability']];
}

// Optional, source-owned state overlays. No titles, text, contact IDs,
// receipt references or assumed acquisition attribution/financial expense.
function growthDecisionAuxiliaryQueries(?int $id): array {
    // Native Tickets/QueueAndHistory uses c.state<>2, c.state=0 and current UID.
    $customer=$id===null?'':($id===0?' WHERE 1=0':" WHERE u.id=$id");
    $support="SELECT u.id customer_id,CASE WHEN c.state=0 THEN 'waiting_staff' WHEN c.state=1 THEN 'waiting_customer' WHEN c.state=2 THEN 'closed' ELSE 'unknown' END state,COUNT(*) n FROM chats c JOIN users u ON u.userid=c.user_id".$customer.' GROUP BY u.id,state';
    // Observed native award states, not verification of wallet credit. Match
    // retained native row ownership when available; legacy UID-only is labeled.
    $parts=[];
    foreach (['buyer','inviter'] as $role) {
        $native='a.service_operation_id IS NOT NULL';
        $resolved=$role==='buyer'?'o.id IS NOT NULL AND o.user_row_id IS NOT NULL':'a.inviter_user_row_id IS NOT NULL';
        $match=$role==='buyer'?'o.user_row_id=u.id AND o.userid=u.userid':'a.inviter_user_row_id=u.id';
        $join=$role==='buyer'?' LEFT JOIN service_operations o ON o.id=a.service_operation_id':'';
        $parts[]="SELECT u.id customer_id,'$role' role,CASE WHEN NOT ($native) THEN 'legacy_uid_only' WHEN NOT ($resolved) THEN 'native_owner_unresolved' WHEN ($match) THEN 'native_row_match' ELSE 'native_owner_mismatch' END owner_evidence,
            CASE WHEN BINARY a.state IN ('CONFIRMED','NEEDS_REVIEW','NOT_ATTEMPTED','DISABLED') THEN a.state ELSE 'unknown' END state,COUNT(*) n
            FROM referral_awards a JOIN users u ON u.userid=a.{$role}_userid".$join.$customer.' GROUP BY u.id,owner_evidence,state';
    }
    return ['support'=> $support,'referrals'=>implode(' UNION ALL ',$parts)];
}
function growthDecisionAuxiliary(mysqli $db,?int $id): array {
    $byId=[];$evidence=[];
    foreach (growthDecisionAuxiliaryQueries($id) as $section=>$query) {
        try {
            $schema=growthSchemaIdentity($db,[$query]);
            $rows=growthRows($db,$query);$counts=[];$n=0;
            foreach ($rows as $r) {
                $i=growthUInt($r['customer_id']);$count=growthUInt($r['n']);$state=$r['state'];
                if ($i<1||$count<1) throw new RuntimeException('decision_auxiliary_contract');
                $k=$section==='support'?$state:$r['role'].'_'.$r['owner_evidence'].'_'.$state;
                if (isset($counts[$i][$k])) throw new RuntimeException('decision_auxiliary_contract');
                $counts[$i][$k]=$count;$n=growthAdd($n,$count);
            }
            if ($schema!==growthSchemaIdentity($db,[$query])) throw new RuntimeException('source_schema_changed_during_refresh');
            $byId[$section]=$counts;
            $evidence[$section]=['status'=>'observed_retained','schema'=>$schema,'query_sha256'=>hash('sha256',$query),
                'matched_current_account_state_rows'=>$n,
                'basis'=>$section==='support'?'current_uid_ticket_state_only':'role_state_and_current_identity_evidence_not_verified_credit'];
        } catch(Throwable $e) {
            $evidence[$section]=['status'=>'unavailable','error'=>growthError($e,'decision_'.$section)];
        }
    }
    return ['by_id'=>$byId,'evidence'=>$evidence];
}
function growthDecisionProfileVisit(mysqli $db,string $query,?int $id,?array $ids,callable $visit): void {
    // IDs are internal validated integer row IDs selected in this same
    // snapshot; no user-controlled SQL expressions or arbitrary paths.
    if ($id===0||($ids!==null&&!$ids)) return;
    if ($ids!==null) {
        $scope='customer_scope AS (SELECT id,userid uid FROM users WHERE id=?)';
        if ($id!==null||substr_count($query,$scope)!==1)
            throw new RuntimeException('decision_page_query_contract_mismatch');
        $query=str_replace($scope,'customer_scope AS (SELECT id,userid uid FROM users WHERE id IN ('.
            implode(',',array_keys(growthPlanningIds($ids))).'))',$query);
    }
    $query=str_replace(['/*CUSTOMER_WHERE*/','/*CUSTOMER_ORDER*/'],['','u.id'],$query);
    growthPurchaseVisit($db,$query,$id,$visit);
}
function growthDecisionProfileReport(mysqli $db,string $query,array $states,array $w,array $options,array $policy,
    ?int $id,int $cutoff,array $inventory,?string $pageQuery=null): array {
    $aux=growthDecisionAuxiliary($db,$id);$ranked=[];$comparison=null;$matched=0;$selected=['ids'=>[],'unknown'=>0];$seen=0;$back=growthDecisionBacktestInitial($w);
    $totals=['current_accounts'=>0,'locally_valid_accounts'=>0,
        'valid_paid_accounts'=>0,'valid_trial_accounts'=>0,'valid_unknown_accounts'=>0,'valid_paid_proxy_accounts'=>0,
        'known_paid_history_accounts'=>0,'known_native_paid_history_accounts'=>0,'legacy_proxy_paid_history_accounts'=>0,
        'paid_without_valid_local_order_accounts'=>0,'history_review_accounts'=>0,
        'current_observed_net_toman'=>0,'current_observed_paying_accounts'=>0,'current_financial_review_accounts'=>0];
    $counts=array_fill_keys(GROWTH_DECISION_SIGNALS,0);$risks=[];
    $make=function(array $r) use ($states,$w,$options,$policy,$cutoff,$aux) {
        $p=growthCustomerProfile($r,$cutoff);$cid=growthUInt($r['customer_id']);$s=$states[$cid]??[];
        $a=['support'=>isset($aux['by_id']['support'])?($aux['by_id']['support'][$cid]??[]):null,
            'referrals'=>isset($aux['by_id']['referrals'])?($aux['by_id']['referrals'][$cid]??[]):null];
        return growthDecisionHealth($p,$s,$w,$options,growthCustomerId($r['uid']),$policy,$cutoff,$a);
    };
    growthDecisionProfileVisit($db,$query,$id,null,function(array $r) use (&$seen,&$ranked,&$matched,&$selected,&$totals,&$counts,&$risks,&$back,&$comparison,$states,$options,$make,$cutoff) {
        ++$seen;$h=$make($r);$p=$h['customer'];$cid=growthUInt($r['customer_id']);$review=$h['retained_history_review'];$history=$h['observed_history'];
        ++$totals['current_accounts'];
        $risk=$h['retention']['risk'];$risks[$risk]=($risks[$risk]??0)+1;
        $totals['locally_valid_accounts']+=(int)($p['valid_local_orders']>0);
        foreach (['paid','trial','unknown','paid_proxy'] as $kind)
            $totals['valid_'.$kind.'_accounts']+=(int)($p['valid_'.$kind.'_orders']>0);
        $totals['known_paid_history_accounts']+=(int)($history['positive_events']>0);
        $totals['known_native_paid_history_accounts']+=(int)(($history['by_owner']['current']['positive_events']??0)>0);
        $totals['legacy_proxy_paid_history_accounts']+=(int)(($history['by_owner']['legacy_uid_only']['positive_events']??0)>0);
        $totals['paid_without_valid_local_order_accounts']+=(int)($history['positive_events']>0&&$p['valid_local_orders']===0);
        $totals['history_review_accounts']+=(int)$review;
        $c=$h['periods']['current'];$net=$c['retained_positive_service_net_toman'];
        $totals['current_observed_net_toman']=growthAdd($totals['current_observed_net_toman'],$net);
        $totals['current_observed_paying_accounts']+=(int)($c['positive_events']>0);
        $totals['current_financial_review_accounts']+=(int)!$c['financial_coverage_complete'];
        growthDecisionBacktestAdd($back,$p,$states[$cid]??[]);
        foreach ($h['signals'] as $k) ++$counts[$k];
        if (($options['filters']&&!growthDecisionMatches($h,$options['filters'],$cutoff))||($options['signals']!==null&&!array_intersect($h['signals'],$options['signals']))) return;
        ++$matched;
        if ($options['collect_selection']??false) {
            if ($p['customer_id']===null) ++$selected['unknown'];
            else $selected['ids'][]=$p['customer_id'];
        }
        if ($options['view']==='summary') {
            if ($options['terms']!==null) $comparison=growthDecisionCompare($h,$options['terms'],$cutoff);
            return;
        }
        $ranked[]=[$h['rank'],-$net,-$h['periods']['previous']['retained_positive_service_net_toman'],-$h['observed_customer_value_toman'],$p['customer_id']??PHP_INT_MAX,$cid];
    });
    if (($id===null&&$seen!==$inventory['users'])||($id!==null&&$seen>1)) throw new RuntimeException('decision_inventory_mismatch');
    sort($ranked,SORT_REGULAR);
    $ids=array_column(array_slice($ranked,$options['offset'],$options['limit']),5);$byId=[];$pageSet=array_fill_keys($ids,true);
    if ($options['view']!=='summary'&&$ids) growthDecisionProfileVisit($db,$pageQuery??$query,$id,$id===null?$ids:null,function(array $r) use (&$byId,$pageSet,$make,$options,$cutoff) {
        $h=$make($r);$cid=growthUInt($r['customer_id']);
        if (!isset($pageSet[$cid])) return;
        if ($options['terms']!==null) $h['offer_comparison']=growthDecisionCompare($h,$options['terms'],$cutoff);
        $byId[$cid]=$h;
    });
    $page=[];foreach ($ids as $cid) {
        if (!isset($byId[$cid])) throw new RuntimeException('decision_page_reconcile');
        $page[]=$byId[$cid];
    }
    $next=$options['offset']<$matched?growthAdd($options['offset'],count($page)):$matched;
    $n=$totals['current_accounts'];$paid=$totals['current_observed_paying_accounts'];$net=$totals['current_observed_net_toman'];
    return ['found'=>$seen>0,'scope'=>$id===null?'current_source_accounts':'exact_current_customer',
        'population'=>$totals+['observed_net_per_current_account_toman'=>$n?$net/$n:null,
            'observed_net_per_current_paying_account_toman'=>$paid?$net/$paid:null,
            'exact_current_account_net_toman'=>$totals['current_financial_review_accounts']===0?$net:null,
            'confirmed_churn_rate'=>null,'forecast_ltv_toman'=>null],
        'signal_counts'=>(object)$counts,'retention_counts'=>(object)$risks,'auxiliary_evidence'=>$aux['evidence'],
        'backtest'=>growthDecisionBacktestFinish($back),'matched'=>$matched,
        'page'=>$options['view']==='summary'?null:['limit'=>$options['limit'],'offset'=>$options['offset'],'returned'=>count($page),
            'next_offset'=>$next<$matched?$next:null,'rows'=>$page],
        'rank_basis'=>'configured_signal_priority_then_current_previous_and_retained_net_desc_then_customer_id_asc',
        'limitations'=>['signal_counts_overlap','portfolio_current_account_denominator_not_historical_arpu',
            'portfolio_purchase_totals_can_include_orphaned_accounts','legacy_uid_only_not_person_identity',
            'support_and_referral_rows_not_contact_or_acquisition_clearance','live_page_not_frozen_selection']]+($options['view']==='summary'&&$options['terms']!==null?['offer_comparison'=>$comparison]:[])
        +(($options['collect_selection']??false)?['selection'=>$selected]:[]);
}
