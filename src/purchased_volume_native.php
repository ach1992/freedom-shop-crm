<?php
declare(strict_types=1);
// Loaded only inside the isolated matching Native CLI child. Reuse P8's
// digest/binding/quantity projection and Native's original-promotion helper.
require_once __DIR__.'/purchased_volume.php';
require_once __DIR__.'/customers.php';

function growthPurchaseDimension(string $route,string $dimension,?int $n,bool $original): string {
    if ($n===null||$n<0) return 'unknown';
    $cross=$dimension==='volume'?$route==='time':$route==='volume';
    if ($cross) return $n===0?'nonapplicable':($original?'unknown':'finite');
    if ($n>0) return 'finite';
    return $dimension==='volume'&&in_array($route,['renew','auto'],true)?'unlimited':'unknown';
}
function growthPurchaseNativeScalar(array $q,mixed $value,string $dimension): ?int {
    return achbotQuoteUnitValid($q,$value,$dimension,0)?achbotUnitDecode($value,$dimension):null;
}
// Optional descriptive identifiers cannot invalidate retained financial evidence.
function growthPurchaseOptionalId(mixed $value): ?int {
    try {return growthCustomerId($value);}catch (RuntimeException) {return null;}
}
function growthPurchaseCoreFact(array $r,int $cutoff): array {
    $route=$r['route'];$source=$r['source_kind'];
    if (!in_array($route,GROWTH_PURCHASE_ROUTES,true)||!in_array($source,['legacy','checkout','automatic_renewal'],true))
        throw new RuntimeException('purchase_event_contract');
    $net=growthUInt($r['net_toman']);
    if ($net===0) throw new RuntimeException('purchase_nonpositive_event');
    $ts=$r['ts']===null?null:growthCustomerSigned($r['ts']);
    $uid=growthCustomerId($r['uid']);
    $current=growthCustomerId($r['current_customer_id']);
    $match=$r['current_owner_matches']===null?null:growthUInt($r['current_owner_matches']);
    if ($match!==null&&$match>1) throw new RuntimeException('purchase_owner_contract');
    $owner=$current===null?'missing':($source==='legacy'?'legacy_uid_only':($match===1?'current':'different_native_owner'));
    return [['event_id'=>growthUInt($r['event_id']),'source_kind'=>$source,'route'=>$route,
        'pay_row_id'=>$r['pay_row_id']===null?null:growthUInt($r['pay_row_id']),
        'operation_id'=>$r['operation_id']===null?null:growthUInt($r['operation_id']),
        'request_at'=>$ts!==null&&$ts>0?$ts:null,'date_status'=>$ts===null||$ts<=0?'undated':($ts>$cutoff?'future':'dated'),
        'server_id'=>growthPurchaseOptionalId($r['server_id']),'plan_id'=>growthPurchaseOptionalId($r['plan_id']),
        'owner_status'=>$owner,'legacy_invoice_quantity'=>$r['legacy_invoice_quantity']===null?null:growthUInt($r['legacy_invoice_quantity']),
        'cancelled_count'=>$r['cancelled_count']===null?null:growthUInt($r['cancelled_count']),
        'gross_toman'=>$r['gross_toman']===null?null:growthUInt($r['gross_toman']),
        'refund_toman'=>$r['refund_toman']===null?null:growthUInt($r['refund_toman']),'net_toman'=>$net],$uid];
}
function growthPurchaseFact(array $row,int $cutoff,?array $core=null): array {
    [$out,$uid]=$core??growthPurchaseCoreFact($row,$cutoff);
    $req=null;$r=growthCustomerHistoryEvidence($row,$req);
    $route=$out['route'];$source=$out['source_kind'];$legacy=$out['legacy_invoice_quantity'];
    $quantity=$source==='legacy'?($route==='buy'||$legacy===1?$legacy:null):$r['retained_quantity'];
    $units=[];$split=$source==='legacy'?'legacy_invoice':'unverified_quote';
    foreach (GROWTH_PURCHASE_DIMENSIONS as $key) $units[$key]=growthPurchaseUnit('unknown',null,null);
    $fields=['volume'=>'volume_bytes','days'=>'duration_seconds'];
    if ($source==='legacy') {
        foreach ($fields as $dim=>$field) {
            $value=$r['recorded_'.$field]===null?null:growthUInt($r['recorded_'.$field]);
            $cross=$dim==='volume'?$route==='time':$route==='volume';
            // Old standard/renewal invoices often store zero/zero. No
            // historical catalogue fallback and no inference of unlimited.
            // Explicit route-specific single-invoice units are a recorded
            // proxy, not proof of effective promotional entitlement.
            if ($cross&&$value===null) $units['purchased_'.$field]=growthPurchaseUnit('nonapplicable',0,$quantity);
            elseif (!$cross&&$value!==null&&$value>0&&$legacy===1)
                $units['purchased_'.$field]=growthPurchaseUnit('finite',$value,1);
        }
    } elseif ($req!==null) {
        $split='unverified_promotion';
        $effective=[];
        foreach ($fields as $dim=>$field) {
            $value=growthPurchaseNativeScalar($req,$req[$dim]??null,$dim);
            $state=growthPurchaseDimension($route,$dim,$value,false);
            $effective[$dim]=['value'=>$value,'state'=>$state];
            $units['effective_'.$field]=growthPurchaseUnit($state,$state==='unknown'?null:$value,$quantity);
        }
        // Do not consult mutable rules, plans, admission time or provider
        // state. Native's sealed original-unit helper validates coupon and
        // campaign facts and independently composes stacked benefits.
        try {
            if (!is_array($req['policy']??null)) throw new DomainException('purchase_promotion_policy_unknown');
            $original=achbotPromotionOriginalQuoteUnits($req);$candidate=[];
            foreach ($fields as $dim=>$field) {
                $base=growthPurchaseNativeScalar($req,$original[$dim]??null,$dim);
                $state=growthPurchaseDimension($route,$dim,$base,true);$e=$effective[$dim];
                if ($state==='unknown'||$e['state']==='unknown'||$e['value']<$base||
                    (($state==='unlimited')!==($e['state']==='unlimited')))
                    throw new DomainException('purchase_promotion_dimensions');
                $candidate['purchased_'.$field]=growthPurchaseUnit($state,$base,$quantity);
                $bonus=$e['value']-$base;
                $candidate['bonus_'.$field]=growthPurchaseUnit($bonus>0?'finite':'none',$bonus,$quantity);
            }
            $units=array_replace($units,$candidate);$split='native_original_and_effective';
        } catch (DomainException|InvalidArgumentException|RuntimeException|TypeError|ValueError $e) {
            // Preserve verified financial and recorded effective facts even
            // if a historical promotion or its base dimensions are invalid.
        }
    }
    $out+=['quote_evidence'=>$r['quote_evidence'],'quantity_evidence'=>$r['quantity_evidence'],
        'quoted_quantity'=>$r['quoted_quantity'],'retained_quantity'=>$r['retained_quantity'],
        'legacy_recorded_volume_bytes'=>$source==='legacy'&&$r['recorded_volume_bytes']!==null?growthUInt($r['recorded_volume_bytes']):null,
        'legacy_recorded_duration_seconds'=>$source==='legacy'&&$r['recorded_duration_seconds']!==null?growthUInt($r['recorded_duration_seconds']):null,
        'aggregation_quantity'=>$quantity,'promotion_split_evidence'=>$split,'units'=>$units];
    return [$out,$uid];
}
function growthPurchaseVisit(mysqli $db,string $query,?int $id,callable $visit): void {
    // All-source reads stream; customer reads use one typed prepared ID.
    // No query is issued on the active unbuffered result.
    $stmt=null;
    try {
        if ($id===null) $rows=$db->query($query,MYSQLI_USE_RESULT);
        else {$stmt=growthStatement($db,$query,'i',[$id]);$rows=$stmt->get_result();}
        if (!$rows instanceof mysqli_result) throw new RuntimeException('purchase_expected_rows');
        try {while ($row=$rows->fetch_assoc()) $visit($row);}
        finally {$rows->free();}
    } finally {if ($stmt!==null) $stmt->close();}
}
function growthPurchaseInside(?int $ts,array $window): bool {
    return $ts!==null&&$ts>0&&$ts>=$window['start']&&$ts<$window['end_exclusive'];
}
function growthPurchaseStartWindow(array $w): array {
    return $w+['uncertainty'=>['unknown_native_sale'=>0],
        'total'=>growthPurchaseEmptyGroup(),'routes'=>array_fill_keys(GROWTH_PURCHASE_ROUTES,growthPurchaseEmptyGroup())];
}
function growthPurchaseRead(array $instance,array $options,string &$stage): array {
    $decision=$options['decision']??null;$analytics=null;
    if (isset($options['analytics'])) {
        require_once __DIR__.'/analytics_native.php';
        $analytics=growthAnalyticsInit($options['analytics']);
    }
    if ($decision!==null) require_once __DIR__.'/decision_native.php';
    $root=realpath($instance['native_root']);
    if ($root===false||realpath(getcwd())!==$root) throw new RuntimeException('native_source_unavailable');
    $stage='native_purchase_helpers';
    require_once 'src/Finance/PromotionRules.php';
    require_once 'src/Plans/Units.php';
    require_once __DIR__.'/../scripts/native_query_bundle.php';
    $helper=['native_files'=>growthNativeIncludedFiles()];
    $stage='source_connect';$db=growthConnect($instance['source']);
    try {
        $stage='source_snapshot';
        $db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $db->query("SET SESSION optimizer_switch='derived_merge=off,split_materialized=off'");
        $db->query('SET SESSION max_statement_time='.($instance['lifecycle_timeout_seconds']??20));
        $db->begin_transaction(MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
        $meta=growthOne($db,"SELECT UNIX_TIMESTAMP() cutoff,TIMESTAMPDIFF(MICROSECOND,'1970-01-01 00:00:00',UTC_TIMESTAMP(6)) cutoff_us,@@session.time_zone session_time_zone,VERSION() server_version");
        $cutoff=growthUInt($meta['cutoff']);$end=$options['end_exclusive']??growthAdd($cutoff,1);
        if ($end>growthAdd($cutoff,1)) throw new RuntimeException('purchase_future_window');
        $customer=$options['customer_id'];$stage='resolve_customer_identity';
        $id=$customer===null?null:(growthCustomerRowId($db,$customer)??0);
        $stage='compile_purchased_volume';
        $mode=$analytics!==null?($options['analytics']['dataset']==='purchase_sequences'?'analytics_sequences':'analytics_events'):($id===null?'purchased_volume':'purchased_customer');
        $operational=$analytics['operational']??false;
        $evidenceKind=null;$evidenceFields=[];$requested=[];$evidenceRequested=false;
        $rewardRequested=[];$rewardSupport=null;
        if ($operational) {
            $stage='compile_operational_records';
            $aq=$options['analytics'];
            $evidenceKind=match($aq['dataset']) {'payment_attempts'=>'payments','service_operations'=>'operations',default=>null};
            if ($evidenceKind!==null) {
                $evidenceFields=array_keys(growthOperationalEvidenceFields($evidenceKind));
                $selected=array_merge($aq['fields']??[],$aq['group_by']??[],array_keys($aq['filters']),array_keys($aq['ranges']));
                if ($evidenceKind==='operations') {
                    if (in_array('native_reward_credits',$aq['metrics']??[],true)) $selected[]='native_reward_credited_toman';
                    $rewardRequested=array_values(array_intersect(array_keys(growthOperationalRewardFields()),$selected));
                    $evidenceFields=array_values(array_diff($evidenceFields,array_keys(growthOperationalRewardFields())));
                    if ($rewardRequested) {
                        require_once __DIR__.'/native_commercial_evidence.php';
                        growthNativeEvidenceLoad();
                        require_once __DIR__.'/native_reward_evidence.php';
                        $rewardSupport=growthNativeRewardLoad($db);
                        $analytics['native_reward_support']=$rewardSupport;
                    }
                }
                $evidenceRequested=(bool)array_intersect($selected,$evidenceFields);
                if ($evidenceRequested) {
                    require_once __DIR__.'/native_commercial_evidence.php';
                    growthNativeEvidenceLoad();
                    // Only requested proof fields need an expensive Native
                    // projection; other analytics keep the old SQL path.
                    $requested=array_values(array_intersect($evidenceFields,$selected));
                }
            }
            if ($evidenceRequested) $analytics['native_evidence_support']=growthNativeEvidenceSupport($evidenceKind)?'supported':'unsupported';
            $evidenceWindows=$evidenceRequested&&$requested!==['native_evidence_support']&&growthNativeEvidenceSupport($evidenceKind)
                ?[$aq,...(isset($aq['compare_to'])?[$aq['compare_to']]:[])]:null;
            $queries=['operational_records'=>growthOperationalFactQuery($aq['dataset'],$cutoff,$evidenceWindows,$rewardSupport==='supported')];
            if ($rewardSupport==='supported') $queries['native_rewards']=growthNativeRewardQuery();
            $helper=['native_files'=>growthNativeIncludedFiles()];$bundles=[$helper];
        } else {
            $bundle=growthBundle('generate_lifecycle_review_sql.php',$root,$cutoff,$mode,null,$analytics['projection']??null);
            $queries=$bundle['queries'];
            if (array_keys($queries)!==['purchased_events','purchased_uncertainty'])
                throw new RuntimeException('purchase_query_contract_mismatch');
            $bundles=[$bundle,$helper];
        }
        $states=[];$decisionWindows=null;
        if ($decision!==null) {
            $stage='compile_decision';$profileBundle=growthDecisionBundle($root,$cutoff,$id);
            $queries['customer_profiles']=$profileBundle['queries']['customer_profiles'];
            $bundles[]=$profileBundle;$decisionWindows=growthPurchaseWindows($options['days'],$end)[0];
            // Use the same customer-detail compiler for the page. Scope the
            // expensive per-customer CTEs before aggregation, not only the
            // final SELECT after materializing the entire source again.
            if ($id===null&&$decision['view']==='ranked') {
                $pageBundle=growthDecisionBundle($root,$cutoff,0);
                $queries['customer_page_profiles']=$pageBundle['queries']['customer_profiles'];
                $bundles[]=$pageBundle;
            }
        }
        $profileId=null;
        if ($analytics!==null&&$analytics['profile_fields']) {
            $stage='compile_analytics_profiles';$profileUid=$analytics['projection']['customer_id'];
            $profileId=$profileUid===null?null:(growthCustomerRowId($db,$profileUid)??0);
            $profileBundle=growthDecisionBundle($root,$cutoff,$profileId);
            $queries['customer_profiles']=$profileBundle['queries']['customer_profiles'];
            $bundles[]=$profileBundle;
        }
        if ($customer!==null) $queries['customer_identity']=GROWTH_CUSTOMER_IDENTITY_QUERY;
        $native=growthNativeIdentity($bundles,$root);$stage='source_schema';$schema=growthSchemaIdentity($db,$queries);
        $stage='purchase_inventory';
        $inventory=array_map('growthUInt',growthOne($db,'SELECT COUNT(*) users,COUNT(DISTINCT userid) distinct_users FROM users'));
        if ($inventory['users']!==$inventory['distinct_users']) throw new RuntimeException('source_duplicate_customer_identity');
        if ($analytics!==null&&$analytics['profile_fields']) {
            $stage='analytics_profiles';
            growthAnalyticsProfiles($analytics,$db,$queries['customer_profiles'],$profileId,$cutoff,$inventory);
        }
        $found=$id!==0;$known=$found;
        $quality=['positive_events'=>0,'undated_positive_events'=>0,'future_positive_events'=>0,'dated_outside_windows'=>0,
            'unknown_native_sale_events'=>0,'undated_uncertainty'=>0,'future_uncertainty'=>0,'dated_uncertainty_outside_windows'=>0];
        $periods=[];$page=[];
        if ($operational) {
            $stage='operational_records';
            $cutoffUs=growthUInt($meta['cutoff_us']);
            $visit=function(array $row) use (&$analytics,$cutoff,$cutoffUs,$evidenceKind,$evidenceRequested,$requested,$rewardRequested,$rewardSupport) {
                    if ($rewardRequested&&!array_key_exists('native_reward_support',$row))
                        $row+=growthNativeRewardEmpty($rewardSupport);
                    if ($evidenceRequested) {
                        // Only decode records in either requested window;
                        // never expose the private original proof packet.
                        $ts=$row['request_at']===null?null:growthCustomerSigned($row['request_at']);
                        $inWindow=$ts!==null&&$ts<=$cutoff&&(growthAnalyticsWindow($analytics['query'],$ts)||
                            isset($analytics['comparison_state'])&&growthAnalyticsWindow($analytics['comparison_state']['query'],$ts));
                        if ($inWindow) $row+=growthNativeEvidenceDecode($evidenceKind,$row['_native_evidence']??null,$cutoffUs,$requested);
                    }
                    unset($row['_native_evidence']);
                    growthAnalyticsObserveOperational($analytics,$row,$cutoff);
                };
            // Only reward-selected reads need a second proof query. Keep
            // the existing streaming proof path unchanged for all others.
            if ($rewardSupport==='supported') {
                $cursor=0;
                do {
                    $stmt=growthStatement($db,$queries['operational_records'],'i',[$cursor]);
                    try {$batch=$stmt->get_result()->fetch_all(MYSQLI_ASSOC);} finally {$stmt->close();}
                    $ids=[];
                    foreach ($batch as $row) {
                        $op=growthUInt($row['event_id']);
                        if ($op<=$cursor) throw new RuntimeException('native_reward_page_identity');
                        $cursor=$op;$ts=$row['request_at']===null?null:growthCustomerSigned($row['request_at']);
                        if ($ts!==null&&$ts<=$cutoff&&(growthAnalyticsWindow($analytics['query'],$ts)||
                            isset($analytics['comparison_state'])&&growthAnalyticsWindow($analytics['comparison_state']['query'],$ts))) $ids[]=$op;
                    }
                    $rewards=growthNativeRewardPage($db,$ids,$rewardSupport,$cutoffUs);
                    foreach ($batch as $row) $visit($row+($rewards[(int)$row['event_id']]??[]));
                } while (count($batch)===500);
            } else growthPurchaseVisit($db,$queries['operational_records'],null,$visit);
        } elseif ($found&&$known) {
            foreach (growthPurchaseWindows($options['days'],$end) as $w)
                $periods[]=['days'=>$w['days'],'current'=>growthPurchaseStartWindow($w['current']),'previous'=>growthPurchaseStartWindow($w['previous'])];
            $stage='purchase_events';
            growthPurchaseVisit($db,$queries['purchased_events'],$id,function(array $row) use (&$quality,&$periods,&$page,&$states,$decisionWindows,$options,$id,$cutoff,&$analytics) {
                if ($analytics!==null) {growthAnalyticsObserveRow($analytics,$row,$cutoff);return;}
                [$f,$uid]=growthPurchaseFact($row,$cutoff);++$quality['positive_events'];$ts=$f['request_at'];
                if ($decisionWindows!==null) growthDecisionObserve($states,$row,$f,$uid,$decisionWindows,$cutoff);
                if ($id!==null&&$quality['positive_events']>$options['offset']&&count($page)<$options['limit']) $page[]=$f;
                if ($f['date_status']==='undated') {++$quality['undated_positive_events'];return;}
                if ($f['date_status']==='future') {++$quality['future_positive_events'];return;}
                $included=false;
                foreach ($periods as &$p) foreach (['current','previous'] as $which) if (growthPurchaseInside($ts,$p[$which])) {
                    $included=true;growthPurchaseAddFact($p[$which]['total'],$f,$uid);
                    growthPurchaseAddFact($p[$which]['routes'][$f['route']],$f,$uid);
                }
                unset($p);
                if (!$included) ++$quality['dated_outside_windows'];
            });
            $stage='purchase_uncertainty';
            growthPurchaseVisit($db,$queries['purchased_uncertainty'],$id,function(array $r) use (&$quality,&$periods,&$states,$decisionWindows,$cutoff,&$analytics) {
                if ($analytics!==null) {growthAnalyticsUncertainty($analytics,$r,$cutoff);return;}
                $reason=$r['reason'];
                if ($reason!=='unknown_native_sale') throw new RuntimeException('purchase_uncertainty_contract');
                ++$quality[$reason.'_events'];$ts=$r['ts']===null?null:growthCustomerSigned($r['ts']);
                if ($decisionWindows!==null) growthDecisionObserveUncertainty($states,$r,$ts,$decisionWindows,$cutoff);
                if ($ts===null||$ts<=0) {++$quality['undated_uncertainty'];return;}
                if ($ts>$cutoff) {++$quality['future_uncertainty'];return;}
                $included=false;
                foreach ($periods as &$p) foreach (['current','previous'] as $which) if (growthPurchaseInside($ts,$p[$which])) {
                    $included=true;++$p[$which]['uncertainty'][$reason];
                }
                unset($p);
                if (!$included) ++$quality['dated_uncertainty_outside_windows'];
            });
            $costs=[];foreach ($options['costs'] as $p) $costs[$p['start'].':'.$p['end_exclusive']]=$p['entries'];
            foreach ($periods as &$p) foreach (['current','previous'] as $which) {
                $w=&$p[$which];
                $complete=$quality['undated_positive_events']===0&&$quality['undated_uncertainty']===0&&!array_sum($w['uncertainty']);
                $w['retained_financial_date_coverage_complete']=$complete;
                $w['total']=growthPurchaseFinishGroup($w['total'],$complete);
                foreach ($w['routes'] as &$g) $g=growthPurchaseFinishGroup($g,$complete);
                unset($g);
                $entries=$costs[$w['start'].':'.$w['end_exclusive']]??[];
                $w['economics']=growthPurchaseEconomic($w['total'],$entries,$complete);
                unset($w);
            }
            unset($p);
        }
        $report=null;
        if ($decision!==null) {
            $stage='decision_profiles';$report=growthDecisionProfileReport($db,$queries['customer_profiles'],$states,$decisionWindows,$decision,
                $options['decision_policy'],$id,$cutoff,$inventory,$queries['customer_page_profiles']??null);
        }
        $stage='analytics_finalize';
        $analyticResult=$analytics===null?null:growthAnalyticsFinish($analytics);
        $stage='source_reconcile';
        if ((!$evidenceRequested&&$helper['native_files']!==growthNativeIncludedFiles())||
            $native!==growthNativeIdentity($bundles,$root)||$schema!==growthSchemaIdentity($db,$queries))
            throw new RuntimeException('purchase_source_changed_during_read');
        if ($evidenceRequested) {
            $bundles[]=['native_files'=>growthNativeIncludedFiles()];
            $native=growthNativeIdentity($bundles,$root);
        }
        $db->commit();
        $next=$id!==null&&$options['offset']<$quality['positive_events']?
            growthAdd($options['offset'],count($page)):$quality['positive_events'];
        return ['source_cutoff'=>$cutoff,'customer_id'=>$customer,'found'=>$found,'identity_known'=>$known,'inventory'=>$inventory,
            'source'=>['source_id'=>growthSourceId($instance),'native'=>$native,'schema'=>$schema,
                'query_sha256'=>hash('sha256',growthJson($queries)),'server_version'=>$meta['server_version'],
                'session_time_zone'=>$meta['session_time_zone']],
            'coverage'=>$found&&$known?$quality:null,'periods'=>$periods,
            'page'=>$id!==null&&$found&&$known?['limit'=>$options['limit'],'offset'=>$options['offset'],
                'returned'=>count($page),'next_offset'=>$next<$quality['positive_events']?$next:null,'rows'=>$page]:null]+
            ($report===null?[]:['decision'=>$report])+($analyticResult===null?[]:['analytics'=>$analyticResult]);
    } catch(Throwable $e) {try{$db->rollback();}catch(Throwable){}throw $e;}
    finally {$db->close();}
}
