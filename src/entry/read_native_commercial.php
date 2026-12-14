<?php
declare(strict_types=1);

if (!array_key_exists('growth_runtime_lease',$GLOBALS)) {http_response_code(404);exit(1);}
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
ini_set('display_errors','0');
require_once dirname(__DIR__).'/runtime.php';
require_once dirname(__DIR__).'/lifecycle.php';
require_once dirname(__DIR__).'/native_source.php';
require_once dirname(__DIR__).'/campaign_scope_native.php';
require_once dirname(__DIR__).'/operational_facts.php';
require_once dirname(__DIR__).'/purchased_volume.php';
require_once dirname(__DIR__).'/commercial.php';
require_once dirname(__DIR__,2).'/scripts/native_query_bundle.php';
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);

// The installation's private Native configuration is trusted by the
// existing adapter; never accept primary identity or hosted evidence from
// an API caller and never forward configuration in the response.
function growthCommercialInstallation(array $instance): array {
    if (!is_file(getcwd().'/baseInfo.php')) throw new RuntimeException('commercial_installation_config_unavailable');
    require getcwd().'/baseInfo.php';
    if (($dbName??null)!==$instance['source']['database'])
        throw new RuntimeException('commercial_installation_source_mismatch');
    $primary=growthUInt($admin??0);
    if ($primary===0) throw new RuntimeException('commercial_primary_unavailable');
    return [$primary,array_intersect_key(get_defined_vars(),array_flip(['nowpaymentsIpnSecret','nowpaymentsSettlementPolicy']))];
}
/** Hash comparable Native evidence, not the wall-clock locator of a
 * freshly evaluated proposal. Preserve actual schedule and price changes.
 * Only an explicitly activation-relative new rule has a moving start;
 * its requested relative duration is already bound by the query digest. */
function growthCommercialSemanticRow(array $row,?array $scenario): array {
    $semantic=array_diff_key($row,array_flip(['observed_at','evaluated_at','scenario_revision']));
    if ($scenario===null||array_key_exists('rule_id',$scenario)||array_key_exists('evaluation_at',$scenario)||
        ($scenario['terms']['start']??0)!==0) return $semantic;
    foreach (['campaign','coupon','reward'] as $kind) {
        $rule=$semantic['prospective'][$kind]??null;
        if (($rule['prospective']??false)!==true||($rule['rule_id']??null)!==null||
            ($rule['terms']['start']??null)!==$row['evaluated_at']) continue;
        $terms=&$semantic['prospective'][$kind]['terms'];
        if (isset($scenario['terms']['relative_duration'])&&
            is_int($terms['end']??null)&&$terms['end']-$terms['start']===$scenario['terms']['relative_duration'])
            $terms['end']=$scenario['terms']['relative_duration'];
        $terms['start']=0;
        unset($terms);
    }
    return $semantic;
}
function growthCommercialMoney(array &$stats,array $quote): void {
    $status=$quote['status'];
    $stats['statuses'][$status]=($stats['statuses'][$status]??0)+1;
    $reason=$quote['reason'];$stats['reasons'][$reason]=($stats['reasons'][$reason]??0)+1;
    $price=$quote['final_price_toman']??null;
    if ($price===null) {++$stats['unknown_price_requests'];return;}
    ++$stats['known_price_requests'];
    $stats['sum_toman']=growthAdd($stats['sum_toman'],$price);
    $stats['min_toman']=$stats['min_toman']===null?$price:min($stats['min_toman'],$price);
    $stats['max_toman']=$stats['max_toman']===null?$price:max($stats['max_toman'],$price);
}

function growthCommercialUnitsInitial(): array {
    $unit=['known_finite_requests'=>0,'unlimited_requests'=>0,'unknown_requests'=>0,
        'purchased_total'=>0,'effective_total'=>0,'bonus_total'=>0];
    return ['duration_seconds'=>$unit,'volume_bytes'=>$unit];
}
function growthCommercialUnitsAdd(array &$stats,array $quote): void {
    foreach ($stats as $field=>&$unit) {
        if (($quote['units_qualification']??null)!=='known_under_stated_terms'||!isset($quote['units'][$field])) {
            ++$unit['unknown_requests'];continue;
        }
        if ($field==='volume_bytes'&&!empty($quote['unlimited_volume'])) {
            ++$unit['unlimited_requests'];continue;
        }
        ++$unit['known_finite_requests'];
        foreach (['purchased_total','effective_total','bonus_total'] as $key) {
            $v=$quote['units'][$field][$key]??null;
            if (!(is_int($v)&&$v>=0)&&!(is_string($v)&&preg_match('/^(0|[1-9][0-9]*)$/D',$v)))
                throw new RuntimeException('commercial_units_contract');
            $unit[$key]=growthPurchaseAddExact($unit[$key],$v);
        }
    }
    unset($unit);
}
function growthCommercialPreflight(array $members,array $scope): array {
    // The scope counts are Native/CRM observed populations, not a new
    // clearance policy. Flags can overlap, even within one account.
    $flags=array_fill_keys(['open_draft','pending_payment','financial_review','payment_processing','payment_review','payment_waiting','payment_observation_unknown','nonterminal_service','has_unresolved',
        'locally_valid_order','retained_failed_invoice_marker'],0);
    $matched=$flags;$deliverable=$flags;
    foreach ($members as $context) foreach ($flags as $name=>$_) {
        if ($context[$name]) {
            ++$matched[$name];if ($context['deliverable']) ++$deliverable[$name];
        }
    }
    return ['scope'=>$scope,'operational_markers'=>['matched'=>$matched,'deliverable'=>$deliverable],
        'deliverable_quote_statuses'=>['ordinary'=>[],'prospective'=>[]],
        'deliverable_quote_reasons'=>['ordinary'=>[],'prospective'=>[]],
        'deliverable_reward_exposure'=>['ordinary'=>growthCommercialRewardInitial(),'prospective'=>growthCommercialRewardInitial()],
        'basis'=>'observed_registered_members_overlapping_advisory_markers',
        'launch_authorized'=>false];
}

$db=null;$stage='commercial_source';
try {
    $in=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
    $instance=$in['registration'];$q=$in['query'];$command=$in['command'];$selection=$in['selection'];
    require_once getcwd().'/src/Customers/Audience.php';
    require_once getcwd().'/src/Broadcast/Storage.php';
    $db=growthConnect($instance['source']);
    $db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $db->query('SET SESSION max_statement_time='.($instance['lifecycle_timeout_seconds']??20));
    $db->begin_transaction(MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
    $now=growthUInt(growthOne($db,'SELECT UNIX_TIMESTAMP() cutoff')['cutoff']);
    $stage='commercial_evaluation';
    if ($command==='audience_preview') {
        achbotAudienceValidate($q['definition'],$now);
        $result=['scope'=>growthCampaignScopeEvidence($db,$q['definition'],$now,$in['policy'],$q['purpose'])];
    } else {
        require_once getcwd().'/src/Finance/CommercialQuote.php';
        $rewardSupport=growthNativeRewardSupport($db);
        growthNativeRequireReward($db,(string)($q['scenario']['mode']??''));
        [$primary,$configuration]=growthCommercialInstallation($instance);
        $audience=null;$preflight=null;$members=[];
        if (isset($q['definition'])) {
            achbotAudienceValidate($q['definition'],$now);
            // Validate the template even for an empty audience. The
            // placeholder identity is validation-only, never evaluated.
            achbotCommercialQuoteRequest(['customer_id'=>1]+$q['request']);
            $ids=[];$unknown=0;$missing=0;
            if (isset($q['preflight'])) {
                $policy=$in['policy'];
                // The exact Native audience/delivery scan supplies both
                // the scope and the quote request population in one pass.
                $scope=growthCampaignScopeEvidence($db,$q['definition'],$now,$policy,$q['preflight']['purpose'],
                    static function(int $uid,bool $deliverable)use(&$members,$policy):void {
                        $mask=$policy['reserved'][$uid]??0;
                        $members[$uid]=['deliverable'=>$deliverable,
                            'protected_treatment'=>$policy['summary']['reservations_provided']?(bool)($mask&1):null,
                            'protected_control'=>$policy['summary']['reservations_provided']?(bool)($mask&2):null,
                            'test_account'=>$policy['summary']['test_accounts_provided']?isset($policy['tests'][$uid]):null];
                    });
                growthOperationalContext($db,$members,$now);
                $preflight=growthCommercialPreflight($members,$scope);
                $ids=array_fill_keys(array_keys($members),true);
                $unknown=$scope['unknown_membership']['count'];$dependencies=$scope['group_dependencies'];
            } else {
                $resolved=achbotAudienceResolveReferences($db,$q['definition'],$now);
                achbotAudienceVisit($db,$resolved['definition'],$now,[],static function(array $page) use(&$ids,&$unknown,&$missing):bool {
                    foreach ($page as $row) {
                        if ($row['matched']===null) {++$unknown;continue;}
                        if ($row['matched']!==true) continue;
                        if ($row['userid']<=0) {++$missing;continue;}
                        $ids[$row['userid']]=true;
                    }
                    return true;
                });
                $dependencies=$resolved['dependencies'];
            }
            ksort($ids,SORT_NUMERIC);
            $requests=(static function()use($ids,$q):iterable {
                foreach ($ids as $id=>$_) yield ['customer_id'=>$id]+$q['request'];
            })();
            $audience=['distinct_matched_ids'=>count($ids),'unknown_membership_rows'=>$unknown,
                'matched_unknown_identity_rows'=>$missing,'group_dependencies'=>$dependencies];
        } else $requests=$q['requests'];
        $page=['query'=>$q,'rows'=>[],'rows_json_bytes'=>2,'page_stopped'=>false,'row_exceeds_byte_budget'=>false];
        $digest=hash_init('sha256');$n=0;
        $empty=['statuses'=>[],'reasons'=>[],'known_price_requests'=>0,'unknown_price_requests'=>0,'sum_toman'=>0,'min_toman'=>null,'max_toman'=>null];
        $ordinary=$empty;$prospective=$empty;$savings=0;$comparable=0;
        $ordinaryUnits=growthCommercialUnitsInitial();$prospectiveUnits=$ordinaryUnits;
        $ordinaryRewards=growthCommercialRewardInitial();$prospectiveRewards=$ordinaryRewards;
        $rewardPairs=['comparable_requests'=>0,'unknown_comparison'=>0,'paired_ordinary_total_toman'=>0,'paired_prospective_total_toman'=>0];
        $groups=[];$groupBy=$q['group_by']??[];
        $economic=isset($q['economics'])?growthCommercialEconomicState():null;
        $comparison=['lower_price'=>0,'equal_price'=>0,'higher_price'=>0,'unknown_comparison'=>0,
            'paired_ordinary_total_toman'=>0,'paired_prospective_total_toman'=>0];
        $summary=achbotCommercialQuoteVisit($db,$primary,$requests,
            static function(array $row)use(&$page,&$n,$digest,&$ordinary,&$prospective,&$savings,&$comparable,&$ordinaryUnits,&$prospectiveUnits,&$comparison,&$ordinaryRewards,&$prospectiveRewards,&$rewardPairs,&$preflight,$members,$q,&$groups,$groupBy,&$economic):void {
                // Observation timestamps and the time-bound hypothetical
                // revision belong to each fresh read, not its comparable
                // substantive price/eligibility projection.
                if ($preflight!==null) {
                    $context=$members[$row['customer_id']];
                    $row['preflight']=$context;
                    if ($context['deliverable']) foreach (['ordinary','prospective'] as $arm) {
                        if (!isset($row[$arm])) continue;
                        $status=$row[$arm]['status'];
                        $counts=&$preflight['deliverable_quote_statuses'][$arm];
                        $counts[$status]=($counts[$status]??0)+1;unset($counts);
                        $reason=$row[$arm]['reason'];
                        $counts=&$preflight['deliverable_quote_reasons'][$arm];
                        $counts[$reason]=($counts[$reason]??0)+1;unset($counts);
                        growthCommercialRewardAdd($preflight['deliverable_reward_exposure'][$arm],$row[$arm]);
                    }
                }
                $semantic=growthCommercialSemanticRow($row,$q['scenario']??null);
                hash_update($digest,growthJson($semantic)."\n");
                growthCommercialMoney($ordinary,$row['ordinary']);
                growthCommercialUnitsAdd($ordinaryUnits,$row['ordinary']);
                growthCommercialRewardAdd($ordinaryRewards,$row['ordinary']);
                if (isset($row['prospective'])) {
                    growthCommercialMoney($prospective,$row['prospective']);
                    growthCommercialUnitsAdd($prospectiveUnits,$row['prospective']);
                    growthCommercialRewardAdd($prospectiveRewards,$row['prospective']);
                    if (($row['incremental_maximum_reward_toman']??null)!==null) {
                        ++$rewardPairs['comparable_requests'];
                        foreach (['ordinary','prospective'] as $arm) {
                            $key='paired_'.$arm.'_total_toman';
                            $rewardPairs[$key]=growthPurchaseAddExact($rewardPairs[$key],growthCommercialRewardMaximum($row[$arm]));
                        }
                    } else ++$rewardPairs['unknown_comparison'];
                    if (($row['incremental_saving_toman']??null)!==null) {
                        $delta=$row['incremental_saving_toman'];
                        if (($delta>0&&$savings>PHP_INT_MAX-$delta)||($delta<0&&$savings<PHP_INT_MIN-$delta))
                            throw new RuntimeException('commercial_summary_numeric_capacity');
                        $savings+=$delta;++$comparable;
                        ++$comparison[$delta>0?'lower_price':($delta===0?'equal_price':'higher_price')];
                        $comparison['paired_ordinary_total_toman']=growthPurchaseAddExact($comparison['paired_ordinary_total_toman'],$row['ordinary']['final_price_toman']);
                        $comparison['paired_prospective_total_toman']=growthPurchaseAddExact($comparison['paired_prospective_total_toman'],$row['prospective']['final_price_toman']);
                    } else ++$comparison['unknown_comparison'];
                }
                if ($economic!==null) growthCommercialEconomicAdd($economic,$row,$q['economics']);
                if ($groupBy) {
                    $key=growthJson((object)growthCommercialDistributionValues($row,$groupBy));
                    $groups[$key]=($groups[$key]??0)+1;
                }
                if ($page['query']['view']==='rows'&&$n>=$page['query']['offset']&&
                    !$page['page_stopped']&&count($page['rows'])<$page['query']['limit'])
                    growthResultPageAppend($page,$row,growthJson($row));
                ++$n;
            },$q['scenario']??null,$configuration);
        if ($summary['count']!==$n) throw new RuntimeException('commercial_count_mismatch');
        $native=growthNativeIdentity([['native_files'=>growthNativeIncludedFiles()]],getcwd());
        $semanticQuery=array_diff_key($q,array_flip(['view','offset','limit','page_bytes','expected_result_sha256','include_native_files']));
        $queryHash=hash('sha256',growthJson([$semanticQuery,$selection['membership_sha256']??null]));
        $scopeSemantic=$preflight===null?null:array_diff_key($preflight['scope'],['as_of'=>true]);
        hash_update($digest,growthJson([array_diff_key($summary,array_flip(['observed_at','evaluated_at','scenario_revision'])),
            $audience,$scopeSemantic,$queryHash,$native['sha256'],growthSourceId($instance),$rewardSupport]));
        $hash=hash_final($digest);$expected=$q['expected_result_sha256']??null;
        $changed=$expected!==null&&!hash_equals($expected,$hash);
        $total=$n;
        if ($groupBy) {
            ksort($groups,SORT_STRING);$total=count($groups);$index=0;
            foreach ($groups as $key=>$count) {
                if ($index++<$q['offset']) continue;
                if ($page['page_stopped']||count($page['rows'])>=$q['limit']) break;
                $group=['dimensions'=>json_decode($key,false,512,JSON_THROW_ON_ERROR),'requests'=>$count];
                growthResultPageAppend($page,$group,growthJson($group));
            }
        }
        if ($preflight!==null) {
            $preflight['reward_exposure_basis']='quoted_maximum_not_earned_or_credited';
            $preflight['reward_support']=$rewardSupport;
            if (!isset($q['scenario'])) $preflight['deliverable_reward_exposure']['prospective']=null;
        }
        $economicReport=$economic===null?null:growthCommercialEconomicReport($economic,$q['economics'],$rewardSupport);
        $rewardPairs['incremental_maximum_reward_toman']=$rewardPairs['comparable_requests']?
            growthEconomicProductSum([[$rewardPairs['paired_prospective_total_toman']],[-1,$rewardPairs['paired_ordinary_total_toman']]]):null;
        $returned=count($page['rows']);$next=$q['offset']<$total?$q['offset']+$returned:$total;
        $result=['quote'=>['native_summary'=>$summary,'audience'=>$audience,
            'ordinary_prices'=>$ordinary,'prospective_prices'=>isset($q['scenario'])?$prospective:null,
            'comparable_requests'=>$comparable,'incremental_saving_toman'=>$comparable?$savings:null,
            'ordinary_units'=>$ordinaryUnits,'prospective_units'=>isset($q['scenario'])?$prospectiveUnits:null,
            'price_comparison'=>isset($q['scenario'])?$comparison:null,'preflight'=>$preflight,
            'reward_evidence'=>['support'=>$rewardSupport,'basis'=>'quoted_maximum_not_earned_or_credited',
                'ordinary'=>$ordinaryRewards,'prospective'=>isset($q['scenario'])?$prospectiveRewards:null,
                'comparison'=>isset($q['scenario'])?$rewardPairs:null],
            'economic_comparison'=>$economicReport,'distribution_dimensions'=>$groupBy?:null,
            'query_sha256'=>$queryHash,'result_sha256'=>$hash,'page'=>$changed||$q['view']==='summary'?null:
                ['offset'=>$q['offset'],'returned'=>$returned,'total'=>$total,'next_offset'=>$next<$total?$next:null,
                    'rows'=>$page['rows'],'rows_json_bytes'=>$page['rows_json_bytes'],
                    'rows_sha256'=>hash('sha256',growthJson($page['rows'])),
                    'row_exceeds_byte_budget'=>$page['row_exceeds_byte_budget']]],
            'limitations'=>['local_quote_not_admission','requests_independent_no_capacity_allocation','live_observations_not_frozen']];
        if (isset($q['preflight']['context'])) {
            // Internal child-to-parent handoff only; never returned by the
            // public dispatcher. No repeated audience enumeration.
            $result['preflight_members']=[];
            foreach ($members as $id=>$member)
                $result['preflight_members'][]=['id'=>$id,'deliverable'=>$member['deliverable']];
        }
        if ($changed) $result['error']=['stage'=>'commercial_continuation','code'=>'commercial_result_changed',
            'expected_result_sha256'=>$expected,'observed_result_sha256'=>$hash];
    }
    $native??=growthNativeIdentity([['native_files'=>growthNativeIncludedFiles()]],getcwd());
    $db->commit();
    // A full include manifest is useful for diagnostics, not every page.
    // Always calculate and retain the exact fingerprint in the result.
    $native['file_count']=count($native['files']);
    if (!($q['include_native_files']??false)) unset($native['files']);
    $result=['ok'=>!isset($result['error']),'source_cutoff'=>$now,'native'=>$native,'selection'=>$selection,
        'peak_child_memory_bytes'=>memory_get_peak_usage(true)]+$result;
} catch(Throwable $e) {
    $error=growthError($e,$stage);
    if (($e instanceof DomainException||$e instanceof InvalidArgumentException)&&
        preg_match('/^[a-z][a-z0-9_]*$/D',$e->getMessage())) $error['code']=$e->getMessage();
    $result=['ok'=>false,'error'=>$error];
} finally {if ($db!==null) $db->close();}
echo growthJson($result).PHP_EOL;
