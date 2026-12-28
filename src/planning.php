<?php
declare(strict_types=1);

// Planning is a read-only projection. Policy input is private operator
// records in the CRM schema; no HTTP caller supplies policy or filesystem paths.
require_once __DIR__.'/planning_store.php';
require_once __DIR__.'/opportunities.php';
const GROWTH_BEHAVIORS=['single','long_loyal','clustered_repeat','other_repeat','no_positive_subscription'];
const GROWTH_CROSS_FLAGS=['registered','suppressed','stored_order','locally_valid_order','recent_payment','open_draft',
    'pending_payment','nonterminal_service','unattached_create','personal_promo'];

function growthPlanningIds(mixed $ids): array {
    if (!is_array($ids) || !array_is_list($ids)) throw new RuntimeException('planning_invalid_identity_list');
    $set=[];
    foreach ($ids as $id) {
        if (!is_int($id) || $id<=0 || isset($set[$id])) throw new RuntimeException('planning_invalid_or_duplicate_identity');
        $set[$id]=true;
    }
    return $set;
}

function growthValidatePlanningPolicy(array $config,mixed $p,bool $reservationDetails=false): array {
    if (!$p instanceof stdClass || ($p->format_version??null)!==1)
        throw new RuntimeException('planning_invalid_policy_version');
    $sets=$p->reservations??null;$tests=$p->test_accounts??null;
    $reserved=[];$campaigns=[];$reservationSets=[];
    if ($sets!==null) {
        if (!is_array($sets) || !array_is_list($sets)) throw new RuntimeException('planning_invalid_reservations');
        foreach ($sets as $set) {
            if (!$set instanceof stdClass) throw new RuntimeException('planning_invalid_reservation');
            $set=get_object_vars($set);
            if (!is_string($set['campaign_id']??null) || trim($set['campaign_id'])==='' ||
                isset($campaigns[$set['campaign_id']]) || !is_string($set['instance']??null) ||
                !isset($config['instances'][$set['instance']]) ||
                (isset($set['measurement_end']) && (!is_int($set['measurement_end']) || $set['measurement_end']<=0)))
                throw new RuntimeException('planning_invalid_reservation');
            $campaigns[$set['campaign_id']]=true;
            $t=growthPlanningIds($set['treatment']??null);$c=growthPlanningIds($set['control']??null);
            if ($reservationDetails) $reservationSets[$set['campaign_id']]=['instance'=>$set['instance'],'treatment'=>$t,'control'=>$c];
            if (array_intersect_key($t,$c)) throw new RuntimeException('planning_reservation_arm_overlap');
            foreach ($t as $id=>$_) $reserved[$id]=($reserved[$id]??0)|1;
            foreach ($c as $id=>$_) $reserved[$id]=($reserved[$id]??0)|2;
        }
    }
    $testSet=$tests===null?[]:growthPlanningIds($tests);
    $proposals=$p->proposals??[];
    if (!is_array($proposals) || !array_is_list($proposals)) throw new RuntimeException('planning_invalid_proposals');
    $byInstance=[];$seen=[];
    foreach ($proposals as $proposal) {
        if (!$proposal instanceof stdClass) throw new RuntimeException('planning_invalid_proposal');
        $proposal=get_object_vars($proposal);
        if (!is_string($proposal['id']??null) || trim($proposal['id'])==='' ||
            isset($seen[$proposal['id']]) || !is_string($proposal['instance']??null) ||
            !isset($config['instances'][$proposal['instance']]))
            throw new RuntimeException('planning_invalid_proposal');
        $behaviors=$proposal['behaviors']??null;
        if ($behaviors!==null && (!is_array($behaviors) || !array_is_list($behaviors) ||
            array_filter($behaviors,fn($b)=>!is_string($b)||!in_array($b,GROWTH_BEHAVIORS,true)) ||
            count(array_unique($behaviors))!==count($behaviors)))
            throw new RuntimeException('planning_invalid_behaviors');
        $min=$proposal['min_elapsed_days_exclusive']??null;$max=$proposal['max_elapsed_days_inclusive']??null;
        foreach ([$min,$max] as $bound)
            if ($bound!==null && (!is_int($bound)||$bound<0||$bound>intdiv(PHP_INT_MAX,86400)))
                throw new RuntimeException('planning_invalid_elapsed_days');
        if ($min!==null && $max!==null && $min>=$max) throw new RuntimeException('planning_invalid_elapsed_window');
        $seen[$proposal['id']]=true;
        $byInstance[$proposal['instance']][]=['id'=>$proposal['id'],'behaviors'=>$behaviors,
            'min_elapsed_days_exclusive'=>$min,'max_elapsed_days_inclusive'=>$max];
    }
    $summary=['format_version'=>1,'reservations_provided'=>$sets!==null,'test_accounts_provided'=>$tests!==null,
        'reservation_campaigns'=>count($campaigns),'reserved_distinct_ids'=>count($reserved),
        'reserved_treatment_ids'=>count(array_filter($reserved,fn($v)=>($v&1)!==0)),
        'reserved_control_ids'=>count(array_filter($reserved,fn($v)=>($v&2)!==0)),
        'reserved_both_ids'=>count(array_filter($reserved,fn($v)=>$v===3)),
        'test_distinct_ids'=>count($testSet),'sha256'=>hash('sha256',growthJson($p))];
    return ['summary'=>$summary,'reserved'=>$reserved,'tests'=>$testSet,'proposals'=>$byInstance]+($reservationDetails?['reservation_sets'=>$reservationSets]:[]);
}

function growthPlanningPolicy(array $config,bool $reservationDetails=false): array {
    return growthValidatePlanningPolicy($config,growthPlanningLoad($config),$reservationDetails);
}

function growthPlanningBehavior(int $n,int $first,int $last): string {
    return match(true) {
        $n===0=>'no_positive_subscription',
        $n===1=>'single',
        $n>=5 && $last-$first>90*86400=>'long_loyal',
        $last-$first<=30*86400=>'clustered_repeat',
        default=>'other_repeat'
    };
}

function growthPlanningObservedRecency(array $r,int $cutoff): string {
    if ($r['positive_events']===0) return 'no_positive_history';
    if ($r['last_paid']===0) return 'unknown';
    $elapsed=$cutoff-$r['last_paid'];
    return match(true) {
        $elapsed<38*86400=>'0-37',
        $elapsed<=91*86400=>'38-91',
        $elapsed<=180*86400=>'92-180',
        $elapsed<=365*86400=>'181-365',
        $elapsed<=730*86400=>'366-730',
        default=>'731+'
    };
}

function growthPlanningRecency(array $r,int $cutoff): string {
    return $r['unknown_event_dates']>0?'unknown':growthPlanningObservedRecency($r,$cutoff);
}
const GROWTH_PLANNING_ADVISORIES=['recent_failed','inactive_future_order','projected_future_horizon',
    'stored_expired_order','unknown_event_dates','unknown_native_sales','unknown_duration'];

function growthPlanningAddProfile(array &$profiles,array $r,string $recency,string $behavior): void {
    $key=$r['cohort'].'|'.$recency.'|'.$behavior;
    if (!isset($profiles[$key])) $profiles[$key]=['cohort'=>$r['cohort'],'paid_recency'=>$recency,
        'subscription_behavior'=>$behavior,'users'=>0,'history_spend_toman'=>0,'spend90_toman'=>0,
        'wallet_positive'=>0,'renewed'=>0,'addon'=>0,'unknown_native_sales'=>0,'unknown_duration'=>0,
        'subscription_events'=>0,'_last_amounts'=>[]];
    $p=&$profiles[$key];
    $p['users']++;
    foreach (['spend'=>'history_spend_toman','spend90'=>'spend90_toman','wallet_positive'=>'wallet_positive',
        'renewed'=>'renewed','addon'=>'addon','unknown_native_sales'=>'unknown_native_sales',
        'unknown_duration'=>'unknown_duration','subscription_count'=>'subscription_events'] as $src=>$dest)
        $p[$dest]=growthAdd($p[$dest],$r[$src]);
    if ($r['subscription_count']>0) $p['_last_amounts'][]=$r['last_amount'];
}

function growthPlanningFinishProfiles(array $profiles): array {
    ksort($profiles);
    foreach ($profiles as &$p) {
        $v=$p['_last_amounts'];unset($p['_last_amounts']);
        $n=count($v);sort($v,SORT_NUMERIC);
        $p['median_last_subscription_toman']=$n===0?null:($n%2?$v[intdiv($n,2)]:
            $v[intdiv($n,2)-1]/2+$v[intdiv($n,2)]/2);
    }
    unset($p);
    return array_values($profiles);
}

function growthPlanningMatch(array $p,array $r,string $behavior,int $cutoff): bool {
    if (!$r['winback_base']) return false;
    if ($p['behaviors']!==null && !in_array($behavior,$p['behaviors'],true)) return false;
    $elapsed=$cutoff-$r['last_paid'];
    return ($p['min_elapsed_days_exclusive']===null || $elapsed>$p['min_elapsed_days_exclusive']*86400) &&
        ($p['max_elapsed_days_inclusive']===null || $elapsed<=$p['max_elapsed_days_inclusive']*86400);
}

function growthPlanningDisposition(array $r,int $id,array $policy): string {
    // Historical payment failure is an advisory overlay, not an exclusion.
    // The lifecycle compiler already separates current unresolved payments
    // and service operations from the winback base. Preserve other checks.
    if ($r['personal_promo']) return 'existing_personal_promotion';
    if (isset($policy['reserved'][$id])) return match($policy['reserved'][$id]){
        1=>'reserved_treatment',2=>'reserved_control',default=>'reserved_both'};
    if (isset($policy['tests'][$id])) return 'isolated_test';
    if ($r['recent_agent_buy']) return 'agent_purchase_review';
    if ($r['unattached_create']) return 'unattached_create_review';
    return 'local_core';
}

function growthPlanningSource(array $instance,bool $profile,array $proposals,array $policy,string &$stage,bool $captureStrata=false,bool $opportunities=false): array {
    $stage='source_connect';$db=growthConnect($instance['source']);
    try {
        $stage='source_snapshot';
        $db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $db->query("SET SESSION optimizer_switch='derived_merge=off,split_materialized=off'");
        $db->query('SET SESSION max_statement_time='.($instance['lifecycle_timeout_seconds']??20));
        $db->begin_transaction(MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
        $meta=growthOne($db,'SELECT UNIX_TIMESTAMP() AS cutoff,@@session.time_zone AS session_time_zone,VERSION() AS server_version');
        $cutoff=growthUInt($meta['cutoff']);
        $stage='compile_planning';$root=realpath($instance['native_root']);
        if ($root===false) throw new RuntimeException('native_source_unavailable');
        // Read only relevant live rules and groups in the same source
        // snapshot as the profiles and peer checks. The isolated native
        // compiler validates rule and group semantics; the parent keeps
        // only exact individual IDs privately for this run.
        $offerQueries=[
            'rules'=>"SELECT * FROM discounts WHERE is_active=1 AND archived_at IS NULL AND ended_at IS NULL
                AND (expire_date=0 OR expire_date>$cutoff) AND (expire_count=-1 OR expire_count>0)
                AND starts_at<=$cutoff AND (ends_at IS NULL OR ends_at>$cutoff) ORDER BY id",
            'groups'=>'SELECT id,title,definition,revision,archived_at FROM customer_segments ORDER BY id'];
        $input=['rules'=>growthRows($db,$offerQueries['rules']),'groups'=>growthRows($db,$offerQueries['groups'])];
        $bundle=growthBundle('generate_lifecycle_review_sql.php',$root,$cutoff,$opportunities?'opportunities':'planning',null,$input);
        unset($input);
        $queries=$bundle['queries'];
        if (array_keys($queries)!==($opportunities?['planning_rows','planning_cross','catalogue']:['planning_rows','planning_cross']) ||
            substr_count($queries['planning_cross'],'__ACH_PLANNING_IDS__')!==1)
            throw new RuntimeException('planning_query_contract_mismatch');
        $offer=$bundle['personal_offers']??null;unset($bundle['personal_offers']);
        if (!is_array($offer)||!is_int($offer['individual_rules']??null)||$offer['individual_rules']<0||
            !is_int($offer['unresolved_rules']??null)||$offer['unresolved_rules']<0)
            throw new RuntimeException('planning_personal_offer_contract');
        $personal=growthPlanningIds($offer['ids']??null);
        $offerSummary=['individual_rules'=>$offer['individual_rules'],'individual_accounts'=>count($personal),
            'unresolved_rules'=>$offer['unresolved_rules'],'complete'=>$offer['unresolved_rules']===0];
        $queries+=$offerQueries;
        $native=growthNativeIdentity([$bundle],$root);
        $stage='source_schema';$schema=growthSchemaIdentity($db,$queries);
        $summary=['source_cutoff'=>$cutoff,'source'=>['native'=>$native,'schema'=>$schema,
            'query_sha256'=>hash('sha256',growthJson($queries)),
            'server_version'=>$meta['server_version'],'session_time_zone'=>$meta['session_time_zone'],
            'native_reference'=>growthNativeReference($native['sha256'],$opportunities?'opportunities':'planning')]];
        $summary['personal_offer_evidence']=$offerSummary;
        $candidates=[];$reports=[];$catalogue=null;
        if ($profile) {
            $stage='planning_profiles';
            $inventory=array_map('growthUInt',growthOne($db,'SELECT COUNT(*) AS users,COUNT(DISTINCT userid) AS distinct_users FROM users'));
            if ($inventory['users']!==$inventory['distinct_users']) throw new RuntimeException('source_duplicate_customer_identity');
            $profiles=[];$n=0;$signals=$opportunities?growthOpportunityInitial($policy):[];
            foreach ($proposals as $i=>$p) {
                $reports[$i]=['proposal'=>$p,'matched_profile'=>0,'screened_base'=>0,'advisory_counts'=>array_fill_keys(GROWTH_PLANNING_ADVISORIES,0),'dispositions'=>[],'local_core'=>0];
                $candidates[$i]=[];
            }
            // Stream within the same snapshot: only selected proposal IDs
            // and median input values remain in process memory. No profile
            // rows or contact identifiers are retained or returned.
            $rows=$db->query($queries['planning_rows'],MYSQLI_USE_RESULT);
            try {
                while ($r=$rows->fetch_assoc()) {
                    $n++;$cohort=$r['cohort'];$identity=$r['uid'];unset($r['cohort'],$r['uid']);
                    // Preserve the profile inventory even for an invalid
                    // contact identity; it cannot count as a cleared proposal.
                    try {$id=growthUInt($identity);} catch (RuntimeException) {$id=0;}
                    $age=$r['registration_age']??null;unset($r['registration_age']);
                    $r=array_map('growthUInt',$r);$r['personal_promo']=(int)isset($personal[$id]);$r['cohort']=$cohort;$behavior=growthPlanningBehavior($r['subscription_count'],$r['first_sub'],$r['last_sub']);
                    $recency=growthPlanningRecency($r,$cutoff);
                    growthPlanningAddProfile($profiles,$r,$recency,$behavior);
                    if ($opportunities) {
                        $r['registration_age']=$age;
                        growthOpportunityAdd($signals,$r,$id,growthPlanningObservedRecency($r,$cutoff),$behavior,$policy);
                    }
                    foreach ($proposals as $i=>$p) {
                        if (!growthPlanningMatch($p,$r,$behavior,$cutoff)) continue;
                        $d=$id>0?growthPlanningDisposition($r,$id,$policy):'identity_review';
                        $reports[$i]['matched_profile']++;
                        foreach (GROWTH_PLANNING_ADVISORIES as $flag)
                            if ($r[$flag]>0) ++$reports[$i]['advisory_counts'][$flag];
                        if ($d!=='existing_personal_promotion')
                            $reports[$i]['screened_base']++;
                        $reports[$i]['dispositions'][$d]=($reports[$i]['dispositions'][$d]??0)+1;
                        if ($d==='local_core') {
                            if (isset($candidates[$i][$id])) throw new RuntimeException('planning_duplicate_candidate');
                            $candidates[$i][$id]=$captureStrata?$cohort.'|'.$recency.'|'.$behavior:true;$reports[$i]['local_core']++;
                        }
                    }
                }
            } finally {$rows->free();}
            if ($n!==$inventory['users']) throw new RuntimeException('planning_inventory_mismatch');
            $summary['inventory']=$inventory;$summary['profiles']=growthPlanningFinishProfiles($profiles);
            if ($opportunities) {
                $stage='opportunity_catalogue';
                $catalogue=growthEconomicCatalogue(growthRows($db,$queries['catalogue']));
                $summary['opportunity_signals']=(object)$signals;$summary['catalogue']=$catalogue['summary'];
            }
        }
        return ['db'=>$db,'root'=>$root,'bundle'=>$bundle,'schema'=>$schema,'native'=>$native,'queries'=>$queries,
            'summary'=>$summary,'candidates'=>$candidates,'reports'=>$reports,'catalogue'=>$catalogue,'personal'=>$personal];
    } catch (Throwable $e) {
        try {$db->rollback();} catch (Throwable) {}
        $db->close();throw $e;
    }
}

function growthPlanningCross(array $source,array $ids): array {
    $facts=[];$db=$source['db'];$query=$source['queries']['planning_cross'];
    // A batching size is an execution detail, not an audience ceiling.
    // Split the full verified set without silently truncating it.
    foreach (array_chunk(array_keys($ids),500) as $chunk) {
        $relation=implode(' UNION ALL ',array_map(fn(int $id)=>'SELECT '.$id.' AS uid',$chunk));
        foreach (growthRows($db,str_replace('__ACH_PLANNING_IDS__',$relation,$query)) as $r) {
            $id=growthUInt($r['uid']);unset($r['uid']);
            $r['personal_promo']=(int)isset($source['personal'][$id]);
            if (!isset($ids[$id]) || isset($facts[$id]) ||
                array_diff(GROWTH_CROSS_FLAGS,array_keys($r)) || array_diff(array_keys($r),GROWTH_CROSS_FLAGS))
                throw new RuntimeException('planning_cross_identity_mismatch');
            $f=array_map('growthUInt',$r);
            if (array_filter($f,fn($v)=>$v>1)) throw new RuntimeException('planning_cross_invalid_fact');
            $facts[$id]=$f;
        }
    }
    if (count($facts)!==count($ids)) throw new RuntimeException('planning_cross_incomplete');
    return $facts;
}

// Shared per-account cross-instance interpretation for proposal screening
// and commercial preflight. Do not transform advisory evidence into a
// new campaign policy or a global contact restriction.
function growthPlanningPeerObservation(string $key,int $id,array $sources,array $cross,array $crossErrors,
    array $instanceKeys,array &$flags,array &$advisories): array {
    $review=false;$unknown=false;$seenRegistered=false;
    foreach ($instanceKeys as $other) {
        if ((string)$other===$key) continue;
        if (isset($crossErrors[$other]) || !isset($sources[$other]) || !isset($cross[$other][$id])) {
            $unknown=true;continue;
        }
        if (!$sources[$other]['summary']['personal_offer_evidence']['complete']) $unknown=true;
        $f=$cross[$other][$id];$seenRegistered=$seenRegistered||$f['registered']===1;
        foreach ($f as $flag=>$v) {
            if ($flag==='registered'||$v!==1) continue;
            if ($flag==='stored_order') {
                if (!$f['locally_valid_order'])
                    $advisories[$other]['stored_order_without_local_validity']=($advisories[$other]['stored_order_without_local_validity']??0)+1;
                continue;
            }
            $flags[$other][$flag]=($flags[$other][$flag]??0)+1;$review=true;
        }
    }
    return [$review,$unknown,$seenRegistered];
}

function growthPlanningReports(string $key,array $source,array $sources,array $cross,array $crossErrors,
    array $members,array $policy,array $instanceKeys,bool $proposalCoverage,?array &$privateCleared=null): array {
    $reports=$source['reports'];
    foreach ($reports as $i=>&$report) {
        $otherReview=0;$otherUnknown=0;$overlap=0;$provisional=0;$flags=[];$advisories=[];$registered=0;
        $cleared=[];
        foreach ($source['candidates'][$i] as $id=>$stratum) {
            [$review,$unknown,$seenRegistered]=growthPlanningPeerObservation($key,$id,$sources,$cross,$crossErrors,$instanceKeys,$flags,$advisories);
            $duplicate=($members[$id]??0)>1;
            if ($seenRegistered) $registered++;
            if ($review) $otherReview++;
            if ($unknown) $otherUnknown++;
            if ($duplicate) $overlap++;
            if (!$review && !$unknown && !$duplicate) {
                $provisional++;
                if ($privateCleared!==null) $cleared[$id]=$stratum;
            }
        }
        $report['other_instance_registered']=$registered;
        $report['other_instance_review']=$otherReview;$report['other_instance_unknown']=$otherUnknown;
        $report['other_instance_flags']=(object)$flags;
        $report['other_instance_advisory_flags']=(object)$advisories;
        $report['prospective_overlap']=$overlap;
        $report['proposal_overlap_coverage_complete']=$proposalCoverage;
        $report['provisional_core_without_observed_conflicts']=$provisional;
        $complete=$policy['summary']['reservations_provided']&&$policy['summary']['test_accounts_provided']&&
            $otherUnknown===0&&$proposalCoverage&&$source['summary']['personal_offer_evidence']['complete'];
        $report['conflict_coverage_complete']=$complete;
        $report['core_with_complete_configured_checks']=$complete?$provisional:null;
        // The private CLI can collect exactly the same checked identities.
        // Public planning responses remain aggregate-only.
        if ($privateCleared!==null && $complete)
            $privateCleared[$report['proposal']['id']]=$cleared;
        $report['dispositions']=(object)$report['dispositions'];
        $report['launch_authorized']=false;
    }
    unset($report);
    return $reports;
}

function growthPlanningRun(array $config,?string $selected,?array &$privateCleared=null,?array $policy=null,?array $economicModels=null,?array &$scopeReview=null): array {
    $policy??=growthPlanningPolicy($config);
    $sources=[];$errors=[];$cross=[];$crossErrors=[];$results=[];$ok=true;
    $instanceKeys=array_keys($config['instances']);$members=[];$visible=growthVisibleInstances($config);
    // Even a selected-instance plan checks all registered peers. Capture
    // independent source cutoffs; this is not a cross-database atomic snapshot.
    try {
        foreach ($config['instances'] as $key=>$instance) {
            $stage='instance_config';
            try {
                growthValidateInstance((string)$key,$instance,$config['analytics']);
                $profile=$scopeReview!==null?isset($policy['proposals'][$key]):
                    (($selected===null&&isset($visible[$key]))||(string)$key===$selected||isset($policy['proposals'][$key]));
                $sources[$key]=growthPlanningSource($instance,$profile,$policy['proposals'][$key]??[],$policy,$stage,$privateCleared!==null,$economicModels!==null&&$profile);
            } catch (Throwable $e) {$errors[$key]=growthError($e,$stage);$ok=false;}
        }
        foreach ($sources as $key=>$source) {
            if (!$source['summary']['personal_offer_evidence']['complete']) $ok=false;
            $ids=$scopeReview!==null?$scopeReview['members']:[];
            foreach ($sources as $other=>$candidateSource) if ($other!==$key)
                foreach ($candidateSource['candidates'] as $set) $ids+=$set;
            try {$cross[$key]=growthPlanningCross($source,$ids);}
            catch (Throwable $e) {$crossErrors[$key]=growthError($e,'cross_instance');$ok=false;}
        }
        foreach ($sources as $key=>$source) {
            try {
                if ($source['native']!==growthNativeIdentity([$source['bundle']],$source['root']) ||
                    $source['schema']!==growthSchemaIdentity($source['db'],$source['queries']))
                    throw new RuntimeException('planning_source_changed');
            } catch (Throwable $e) {$errors[$key]=growthError($e,'source_reconcile');$ok=false;}
        }
        $proposalCoverage=true;
        foreach ($policy['proposals'] as $key=>$p) if ($p && (isset($errors[$key])||!$sources[$key]['summary']['personal_offer_evidence']['complete'])) $proposalCoverage=false;
        // Invalidated source results are never used as evidence of clearance.
        $valid=array_diff_key($sources,$errors);
        foreach ($valid as $source) foreach ($source['candidates'] as $set)
            foreach ($set as $id=>$_) $members[$id]=($members[$id]??0)+1;
        $planningComplete=$ok;
        foreach ($visible as $key=>$instance) {
            if ($selected!==null&&(string)$key!==$selected) continue;
            $base=['instance'=>(string)$key,'name'=>$instance['name']??(string)$key];
            if (isset($errors[$key])) {$results[$key]=$base+['error'=>$errors[$key]];continue;}
            $s=$valid[$key];
            $results[$key]=$base+$s['summary']+['proposals'=>growthPlanningReports((string)$key,$s,$valid,$cross,$crossErrors,
                $members,$policy,$instanceKeys,$proposalCoverage,$privateCleared)];
            if (growthScopeRestricted($config))
                foreach ($results[$key]['proposals'] as &$report)
                    foreach (['other_instance_flags','other_instance_advisory_flags'] as $field)
                        $report[$field]=(object)array_intersect_key((array)$report[$field],$visible);
            unset($report);
            if ($economicModels!==null) {
                $results[$key]['economic_scenarios']=[];
                foreach ($economicModels as $m) if ($m['instance']===(string)$key) {
                    try {$results[$key]['economic_scenarios'][]=growthEconomicModel($m,$results[$key]['proposals'],$s['catalogue'],$planningComplete);}
                    catch (Throwable $e) {
                        $ok=false;$results[$key]['economic_scenarios'][]=['id'=>$m['id'],'error'=>growthError($e,'economic_calculation'),'launch_authorized'=>false];
                    }
                }
            }
        }
        if ($scopeReview!==null) {
            $scopeReview=growthPlanningReviewScope($config,(string)$selected,$scopeReview,$policy,$valid,$cross,
                $errors+$crossErrors,$instanceKeys,$members,$results[$selected]['proposals']??[],
                $privateCleared??[],$proposalCoverage);
        }
        $checks=[];
        foreach (array_keys($visible) as $key)
            $checks[$key]=isset($errors[$key])?['error'=>$errors[$key]]:
                ['source_cutoff'=>$sources[$key]['summary']['source_cutoff'],'cross_error'=>$crossErrors[$key]??null,
                    'personal_offer_evidence_complete'=>$sources[$key]['summary']['personal_offer_evidence']['complete']];
        return ['format_version'=>GROWTH_FORMAT,'command'=>$economicModels===null?'planning':'opportunities','ok'=>$ok,'instances'=>(object)$results,
            'planning_policy'=>growthPublicPolicySummary($config,$policy['summary']),'source_checks'=>(object)$checks,
            'limitations'=>['dry_run_no_allocation_or_send','configured_reservations_and_test_ids_require_current_owner_records',
                'local_order_not_live_provider_entitlement','marketing_flags_not_affirmative_consent',
                'personal_promo_marker_explicit_singleton_scope_not_full_checkout_eligibility','payment_state_marker_not_confirmed_ledger',
                'historical_and_projected_evidence_is_advisory_not_a_gate',
                'proposal_recency_uses_latest_observed_dated_positive_service_not_proven_complete_history',
                'retained_history_not_lifetime_or_profit','independent_source_snapshots_not_atomic','cost_capacity_and_support_not_verified']]+($economicModels===null?[]:[
                'economic_scenarios'=>growthEconomicSummary(array_values(array_filter($economicModels,fn($m)=>isset($visible[$m['instance']])))),
                'opportunity_limitations'=>['overlapping_signals_not_send_lists','known_reservation_counts_not_clearance',
                    'explicit_quote_assumptions_not_checkout','stored_catalogue_price_not_native_payable_quote',
                    'estimated_contribution_not_actual_profit','wallet_debit_not_new_cash',
                    'normal_approximation_not_power_or_observed_effect','provider_consent_capacity_support_not_live_verified']]);
    } finally {
        foreach ($sources as $s) {
            try {$s['db']->rollback();} catch (Throwable) {}
            $s['db']->close();
        }
    }
}

/** Compose a selected audience against the very same private policy and
 * source observations that own proposal screening/allocation. All counts
 * are for observed members; independent peer reads are not atomic. */
function growthPlanningReviewScope(array $config,string $key,array $scope,array $policy,array $sources,array $cross,
    array $errors,array $keys,array $proposalMembers,array $reports,array $cleared,bool $proposalCoverage): array {
    $visible=growthVisibleInstances($config);$ids=$scope['members'];$deliverable=$scope['deliverable'];
    $empty=['members'=>0,'peer_registered'=>0,'peer_review'=>0,'peer_unknown'=>0,
        'personal_promo'=>0,'personal_promo_unknown'=>0,'proposal_overlap'=>0,'any_existing_proposal_local_core'=>0,
        'other_proposal_local_core'=>0,'other_protected_treatment'=>$policy['summary']['reservations_provided']?0:null,
        'other_protected_control'=>$policy['summary']['reservations_provided']?0:null];
    $counts=['matched'=>$empty,'deliverable'=>$empty];$flags=[];$advisories=[];$digest=hash_init('sha256');
    $sourceChecks=[];$sourceSemantics=[];
    foreach ($keys as $other) {
        $s=$sources[$other]??null;
        $e=$errors[$other]??null;
        $entry=['source_cutoff'=>$s['summary']['source_cutoff']??null,
            'personal_offer_evidence_complete'=>$s['summary']['personal_offer_evidence']['complete']??false,
            'error'=>$e,'source_id'=>$s===null?null:growthSourceId($config['instances'][$other]),
            'native_sha256'=>$s['native']['sha256']??null,'schema_sha256'=>$s['schema']['sha256']??null];
        $sourceSemantics[$other]=array_diff_key($entry,['source_cutoff'=>true]);
        if (isset($visible[$other])) $sourceChecks[$other]=$entry;
    }
    $ownProposal=[];
    foreach ($reports as $i=>$r)
        if ($r['proposal']['id']===($scope['proposal_id']??null))
            $ownProposal=$sources[$key]['candidates'][$i]??[];
    $otherProtection=[];
    foreach ($policy['reservation_sets']??[] as $campaign=>$arms) {
        if ($campaign===($scope['campaign_id']??null)&&$arms['instance']===$key) continue;
        foreach (['treatment'=>1,'control'=>2] as $arm=>$mask)
            foreach ($arms[$arm] as $id=>$_)
                if (isset($ids[$id])) $otherProtection[$id]=($otherProtection[$id]??0)|$mask;
    }
    foreach ($ids as $id=>$_) {
        [$review,$unknown,$registered]=growthPlanningPeerObservation($key,$id,$sources,$cross,$errors,$keys,$flags,$advisories);
        $local=$cross[$key][$id]??null;
        $personalUnknown=isset($errors[$key])||$local===null||!($sources[$key]['summary']['personal_offer_evidence']['complete']??false);
        $facts=['members'=>true,'peer_registered'=>$registered,'peer_review'=>$review,'peer_unknown'=>$unknown,
            'personal_promo'=>!isset($errors[$key])&&($local['personal_promo']??0)===1,'personal_promo_unknown'=>$personalUnknown,
            'proposal_overlap'=>($proposalMembers[$id]??0)>1,
            'any_existing_proposal_local_core'=>($proposalMembers[$id]??0)>0,
            'other_proposal_local_core'=>($proposalMembers[$id]??0)>(isset($ownProposal[$id])?1:0),
            'other_protected_treatment'=>$policy['summary']['reservations_provided']&&(($otherProtection[$id]??0)&1)!==0,
            'other_protected_control'=>$policy['summary']['reservations_provided']&&(($otherProtection[$id]??0)&2)!==0];
        foreach ($facts as $name=>$value) if ($value) {
            ++$counts['matched'][$name];if(isset($deliverable[$id])) ++$counts['deliverable'][$name];
        }
        $perSource=[];foreach ($keys as $other) $perSource[$other]=$cross[$other][$id]??null;
        hash_update($digest,growthJson([$id,$facts,$perSource])."\n");
    }
    $proposal=null;
    if (isset($scope['proposal_id'])) {
        $id=$scope['proposal_id'];$report=null;$index=null;
        foreach ($reports as $i=>$r) if ($r['proposal']['id']===$id) {$report=$r;$index=$i;break;}
        $proposal=['proposal_id'=>$id,'status'=>$report===null?'unavailable':'reported','report'=>$report];
        if ($report!==null) {
            $local=$sources[$key]['candidates'][$index]??[];
            $proposal['matched_local_core']=count(array_intersect_key($ids,$local));
            $proposal['deliverable_local_core']=count(array_intersect_key($deliverable,$local));
            $eligible=$cleared[$id]??null;
            $proposal['matched_complete_screen']=$eligible===null?null:count(array_intersect_key($ids,$eligible));
            $proposal['deliverable_complete_screen']=$eligible===null?null:count(array_intersect_key($deliverable,$eligible));
            // Use the existing approved deterministic allocation helper
            // only when an explicit proposal and split are supplied.
            if (isset($scope['allocation'])) {
                $proposal['allocation']=null;
                if ($eligible!==null) {
                    $a=$scope['allocation'];
                    $split=growthAllocationSplit($eligible,$id,$a['seed'],$a['treatment_basis_points']);
                    $arms=[];foreach ($split['arms'] as $arm=>$members) {
                        $set=array_fill_keys($members,true);
                        $arms[$arm]=['assigned'=>count($set),'matched'=>count(array_intersect_key($ids,$set)),
                            'deliverable'=>count(array_intersect_key($deliverable,$set))];
                    }
                    $proposal['allocation']=['basis'=>'existing_proposal_stratified_preview','arms'=>$arms,
                        'assignment_sha256'=>hash('sha256',growthJson($split['arms'])),
                        'comparison_available'=>$split['comparison_available'],'launch_authorized'=>false];
                }
            }
        }
    }
    if (growthScopeRestricted($config)) {
        $flags=array_intersect_key($flags,$visible);$advisories=array_intersect_key($advisories,$visible);
    }
    hash_update($digest,growthJson([$sourceSemantics,$policy['summary']['sha256'],$proposal,$proposalCoverage]));
    return ['counts'=>$counts,'visible_peer_flags'=>(object)$flags,'visible_peer_advisories'=>(object)$advisories,
        'source_checks'=>(object)$sourceChecks,'configured_sources'=>count($keys),
        'unavailable_sources'=>count($errors),'proposal_overlap_coverage_complete'=>$proposalCoverage,
        'proposal'=>$proposal,'evidence_sha256'=>hash_final($digest),
        'complete'=>$policy['summary']['reservations_provided']&&$policy['summary']['test_accounts_provided']&&$counts['matched']['peer_unknown']===0&&$counts['matched']['personal_promo_unknown']===0&&
            !$errors&&$proposalCoverage&&($proposal===null||($proposal['status']==='reported'&&
                $proposal['report']['conflict_coverage_complete']&&(!isset($scope['allocation'])||$proposal['allocation']!==null))),
        'basis'=>'shared_planning_observations_not_contact_clearance','launch_authorized'=>false];
}
