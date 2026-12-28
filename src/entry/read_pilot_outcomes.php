<?php
declare(strict_types=1);

if (!array_key_exists('growth_runtime_lease',$GLOBALS)) {http_response_code(404);exit(1);}
// Read-only analytical adapter. Run from a verified native installation
// with an explicit approved cohort and exact native identifiers. No writes,
// provider calls, customer identifiers, quote bodies or tokens in output.
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
ini_set('display_errors','0');
require_once dirname(__DIR__).'/audience_scope.php';
function pilotRequire(bool $ok,string $reason): void {
    if (!$ok) throw new RuntimeException($reason);
}
function growthUIntForPilotCutoff(mysqli $db): int {
    require_once dirname(__DIR__).'/lifecycle.php';
    return growthUInt(growthOne($db,'SELECT UNIX_TIMESTAMP() cutoff')['cutoff']);
}
function pilotPositiveIds(mixed $ids): bool {
    return is_array($ids)&&array_is_list($ids)&&
        !array_filter($ids,static fn($v)=>!is_int($v)||$v<=0)&&count(array_unique($ids))===count($ids);
}
/** Resolve an exact immutable arms record without retyping its identities.
 * File paths are local operator input, never accepted by the HTTP API. */
function pilotManifestArms(stdClass $manifest,?string $manifestPath,?array $config=null): stdClass {
    $inline=property_exists($manifest,'arms');$reference=property_exists($manifest,'arms_source');
    pilotRequire($inline!==$reference,'invalid_arm_source');
    if ($inline) {
        pilotRequire($manifest->arms instanceof stdClass,'invalid_arm');
        return $manifest->arms;
    }
    $source=$manifest->arms_source;
    if ($source instanceof stdClass && property_exists($source,'reservation_id')) {
        pilotRequire($config!==null&&is_string($source->reservation_id)&&$source->reservation_id===$manifest->campaign_id
            &&count(get_object_vars($source))===1,'invalid_reservation_source');
        require_once dirname(__DIR__).'/planning_store.php';
        return growthReservationArms($config,$source->reservation_id,$manifest->instance);
    }
    pilotRequire($source instanceof stdClass&&is_string($source->path??null)&&$source->path!==''&&
        is_string($source->sha256??null)&&preg_match('/^[a-f0-9]{64}$/D',$source->sha256)===1&&
        is_array($source->selector??null)&&array_is_list($source->selector),'invalid_arm_source');
    $base=$manifestPath===null?getcwd():dirname($manifestPath);
    $path=realpath(str_starts_with($source->path,DIRECTORY_SEPARATOR)?$source->path:$base.DIRECTORY_SEPARATOR.$source->path);
    pilotRequire($path!==false&&is_file($path),'arm_source_unreadable');
    $raw=@file_get_contents($path);
    pilotRequire(is_string($raw)&&hash_equals($source->sha256,hash('sha256',$raw)),'arm_source_digest_mismatch');
    $value=json_decode($raw,false,512,JSON_THROW_ON_ERROR);
    foreach ($source->selector as $key) {
        if ($value instanceof stdClass&&is_string($key)&&property_exists($value,$key)) $value=$value->{$key};
        elseif (is_array($value)&&is_int($key)&&array_key_exists($key,$value)) $value=$value[$key];
        else throw new RuntimeException('arm_source_selector_missing');
    }
    pilotRequire($value instanceof stdClass,'invalid_arm');
    return $value;
}
$db=null;
try {
    pilotRequire(($argc??1)<=3,'invalid_arguments');
    // A private file avoids environment/argv size limits for larger arms.
    // Keep the original environment manifest transport for existing runbooks.
    // Internal batch transport: the trusted parent passes minimal config
    // and the explicit manifest through a private pipe, not argv or env.
    $pipeMode=($argc??1)===2&&$argv[1]==='--crm-stdin';
    $pipeConfig=null;$longHorizon=false;$journeyInput=null;
    if ($pipeMode) {
        $input=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
        pilotRequire(is_array($input['config']??null)&&is_string($input['manifest']??null),'invalid_config_mode');
        $pipeConfig=$input['config'];$raw=$input['manifest'];$pilotManifestPath=null;
        $longHorizon=($input['long_horizon']??false)===true;
        $journeyInput=$input['journey']??null;
        pilotRequire($journeyInput===null||(is_array($journeyInput)&&is_bool($journeyInput['registered']??null)&&
            is_array($journeyInput['occurrences']??null)&&array_is_list($journeyInput['occurrences'])),'invalid_journey_input');
        unset($input);
    } else {
        $pilotManifestPath=isset($argv[1])?realpath($argv[1]):null;
        pilotRequire($pilotManifestPath!==false,'manifest_unreadable');
        $raw=$pilotManifestPath!==null?@file_get_contents($pilotManifestPath):(string)getenv('ACH_PILOT_MANIFEST');
    }
    pilotRequire(is_string($raw),'manifest_unreadable');
    $typed=json_decode($raw,false,512,JSON_THROW_ON_ERROR);
    pilotRequire($typed instanceof stdClass,'invalid_manifest');
    $m=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    $generic=property_exists($typed,'format_version');
    // Optional CRM config selects the verified native root and connection.
    // Native baseInfo is still loaded for source-owned retained-evidence
    // validation keys; it is never printed or copied. Legacy transport
    // remains standalone and uses the original local native connection.
    $pilotConnection=null;$pilotSourceId=null;$pilotBudget=12;$pilotConfig=null;
    if ($pipeMode||isset($argv[2])) {
        pilotRequire($generic&&($typed->format_version??null)===1&&
            is_string($typed->instance??null),'invalid_config_mode');
        require_once dirname(__DIR__).'/runtime.php';
        $pilotConfig=$pipeMode?$pipeConfig:growthConfig($argv[2]);
        unset($pipeConfig);
        pilotRequire(isset($pilotConfig['instances'][$typed->instance]),'unknown_instance');
        $pilotInstance=$pilotConfig['instances'][$typed->instance];
        growthValidateInstance($typed->instance,$pilotInstance,$pilotConfig['analytics']);
        pilotRequire(($typed->db??null)===$pilotInstance['source']['database'],'wrong_installation');
        pilotRequire(@chdir($pilotInstance['native_root']),'native_source_unavailable');
        $pilotConnection=$pilotInstance['source'];$pilotSourceId=growthSourceId($pilotInstance);
        $pilotBudget=$pilotInstance['lifecycle_timeout_seconds']??12;
        unset($pilotInstance);
    }
    require_once 'src/Finance/PromotionReports.php';
    require_once 'src/Broadcast/AdvertisingReports.php';
    require 'baseInfo.php';
    $start=$m['start']??0;$days=$m['days']??14;
    if ($generic) {
        pilotRequire(($typed->format_version??null)===1&&
            is_string($typed->campaign_id??null)&&trim($typed->campaign_id)!==''&&
            is_string($typed->instance??null)&&trim($typed->instance)!=='','invalid_manifest_version_or_identity');
        pilotRequire(is_string($m['db']??null)&&$dbName===$m['db'],'wrong_installation');
        $endpoint=$typed->primary_endpoint??null;
        pilotRequire(in_array($endpoint,['unique_positive_completed_buy','unique_positive_completed_buy_or_renew'],true),
            'invalid_primary_endpoint');
        $buyOnly=$endpoint==='unique_positive_completed_buy';
        pilotRequire(property_exists($typed,'scope_server_ids')&&
            ($typed->scope_server_ids===null||pilotPositiveIds($typed->scope_server_ids)),'invalid_scope_servers');
        $scope=$typed->scope_server_ids;
        $admissionDays=$typed->admission_days??null;
        pilotRequire(is_int($start)&&$start>0&&is_int($days)&&$days>0&&
            is_int($admissionDays)&&$admissionDays>0&&max($days,$admissionDays)<=intdiv(PHP_INT_MAX-$start,86400),
            'invalid_window');
        $privateArms=pilotManifestArms($typed,$pilotManifestPath,$pilotConfig);
        unset($pilotConfig);
        pilotRequire(pilotPositiveIds($privateArms->treatment??null)&&pilotPositiveIds($privateArms->control??null),
            'invalid_arm');
        // Source records can contain other reviewed metadata; the adapter
        // uses only the two exact arms, in a stable explicit order.
        $m['arms']=['treatment'=>$privateArms->treatment,'control'=>$privateArms->control];
        $binding=$typed->binding??null;
        pilotRequire(in_array($binding,['scheduled','manual','unbound'],true),'invalid_binding');
    } else {
        // Historical standalone reports retain their result shape, but the
        // experiment's endpoint and scope must come from the manifest rather
        // than from installation names. The native database must still match.
        pilotRequire(is_string($m['db']??null)&&$dbName===$m['db'],'wrong_installation');
        $endpoint=$typed->primary_endpoint??null;
        pilotRequire(in_array($endpoint,['unique_positive_completed_buy','unique_positive_completed_buy_or_renew'],true),
            'invalid_primary_endpoint');
        $buyOnly=$endpoint==='unique_positive_completed_buy';
        pilotRequire(property_exists($typed,'scope_server_ids')&&
            ($typed->scope_server_ids===null||pilotPositiveIds($typed->scope_server_ids)),'invalid_scope_servers');
        $scope=$typed->scope_server_ids;
        $admissionDays=$days;
        pilotRequire(is_int($start)&&$start>0&&in_array($days,[3,7,14,30],true),'invalid_window');
    }
    $arms=$m['arms']??null;
    pilotRequire(is_array($arms)&&array_keys($arms)===['treatment','control'],'invalid_arms');
    $all=[];
    foreach ($arms as $a=>$ids) {
        pilotRequire(is_array($ids)&&array_is_list($ids)&&($a!=='treatment'||count($ids)>0||($generic&&$binding==='unbound')),'invalid_arm');
        foreach ($ids as $id) {
            pilotRequire(is_int($id)&&$id>0&&!isset($all[$id]),'invalid_or_overlapping_identity');
            $all[$id]=$a;
        }
    }
    $rule=$m['rule_id']??null;$broadcast=$m['broadcast_id']??null;
    pilotRequire(($rule===null&&$broadcast===null)||(is_int($rule)&&$rule>0&&is_int($broadcast)&&$broadcast>0),'native_ids_required_as_pair');
    $automation=$m['automation_id']??null;$template=$m['template_id']??null;
    pilotRequire(($automation===null&&$template===null)||
        ($rule!==null&&is_int($automation)&&$automation>0&&is_int($template)&&$template>0),
        'scheduled_ids_required_as_pair');
    if ($generic) pilotRequire(match($binding){
        'scheduled'=>$rule!==null&&$automation!==null,
        'manual'=>$rule!==null&&$automation===null,
        'unbound'=>$rule===null&&$automation===null
    },'native_binding_mismatch');
    $now=time();$observationEnd=min($now,$start+$days*86400);
    $until=min($observationEnd,$start+$admissionDays*86400);
    $result=['observed_at'=>$now,'start'=>$start,'window_days'=>$days,'admission_end_exclusive'=>$until,
        'status'=>$now<$start?'NOT_STARTED':($now<$start+$days*86400?'WINDOW_OPEN':'WINDOW_ELAPSED_CURRENT_STATE'),
        'arms'=>[]];
    if($buyOnly)$result['primary_endpoint']='unique_positive_completed_buy';
    if($generic) {
        $ordered=$arms;foreach($ordered as &$ids)sort($ids,SORT_NUMERIC);unset($ids);
        $result+=['format_version'=>1,'campaign_id'=>$m['campaign_id'],'instance'=>$m['instance'],
        'manifest_sha256'=>hash('sha256',$raw),
        'assignment_sha256'=>hash('sha256',json_encode([$m['instance'],$m['db'],$m['campaign_id'],$ordered],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE)),
        'primary_endpoint'=>$endpoint,'scope_server_ids'=>$scope,
        'binding'=>$binding,'admission_days'=>$admissionDays,'observation_end_exclusive'=>$observationEnd,
        'admission_window_elapsed'=>$now>=$start+$admissionDays*86400,
        'limitations'=>['fixed_assigned_itt','current_ledger_state_not_historical_asof',
            'positive_service_net_not_cash_or_profit','attribution_not_causal_proof',
            'advertising_separate_read_snapshot','followup_conditional_on_primary_conversion',
            'buy_endpoint_not_independent_lifetime_first_purchase_proof']];}

    mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
    $db=$pilotConnection===null?new mysqli('localhost',$dbUserName,$dbPassword,$dbName):growthConnect($pilotConnection);
    $db->set_charset('utf8mb4');
    if ($generic) $result['source_id']=$pilotSourceId;
    $db->query('SET SESSION max_statement_time='.$pilotBudget);
    $db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $db->begin_transaction(MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
    $longCutoff=($longHorizon||$journeyInput!==null)?growthUIntForPilotCutoff($db):null;
    if ($generic) {
        require_once dirname(__DIR__).'/native_reward_evidence.php';
        $rewardSupport=growthNativeRewardLoad($db);
        $rewardCutoffUs=(int)achbotProviderRow($db,"SELECT TIMESTAMPDIFF(MICROSECOND,'1970-01-01 00:00:00',UTC_TIMESTAMP(6)) cutoff",'',[])['cutoff'];
        $result['service_reward_support']=$rewardSupport;
        $result['service_reward_basis']='admitted_checkout_buy_or_renew_current_ledger_state';
    }
    if ($rule!==null) {
        $r=achbotPromotionAdminRule($db,$rule,'campaign');
        // A registered reward is a Native commercial rule, never a new
        // campaign engine. Keep the existing frozen-audience and dispatch
        // binding checks for either supported promotion mode.
        if ($generic&&$r===null) {
            require_once dirname(__DIR__).'/native_source.php';
            if (growthNativeRewardSupport($db)==='supported')
                $r=achbotPromotionAdminRule($db,$rule,'reward');
        }
        $j=achbotProviderRow($db,'SELECT * FROM send_list WHERE id=?','i',[$broadcast]);
        pilotRequire($r!==null&&$j!==null&&(int)$r['starts_at']===$start&&$j['delivery_purpose']==='marketing',
            'native_identity_mismatch');
        pilotRequire(in_array((int)$j['state'],[1,2,3,4],true)&&$j['audience_frozen_at']!==null,
            'broadcast_not_admitted');
        if($automation!==null){
            $a=achbotProviderRow($db,'SELECT id,template_job_id,mode,start_at,period_seconds FROM broadcast_automations WHERE id=?','i',[$automation]);
            pilotRequire($a!==null&&(int)$a['template_job_id']===$template&&$a['mode']==='schedule'&&
                (int)$a['start_at']===$start&&(int)$a['period_seconds']===0&&$broadcast!==$template&&
                (int)$j['automation_id']===$automation&&(int)$j['occurrence_at']===$start,'scheduled_occurrence_mismatch');
        }else{
            // Retain the existing explicitly isolated manual-send smoke workflow.
            pilotRequire(($generic||!$buyOnly)&&(int)$j['automation_id']===0&&(int)$j['occurrence_at']===0,'scheduled_identity_required');
        }
        $snapshot=achbotBroadcastDraftSnapshot($j);
        $config=json_decode($r['rule_config'],true,512,JSON_THROW_ON_ERROR);
        pilotRequire(($snapshot['kind']??null)==='segment'&&is_int($snapshot['id']??null)&&
            ($config['segments']??null)===[$snapshot['id']],'rule_broadcast_segment_mismatch');
        // A registered rule and its admitted broadcast share the original
        // group ID. Prove the assigned scope from the frozen definition,
        // never from the mutable current group's membership or count.
        $expected=$arms['treatment'];sort($expected,SORT_NUMERIC);
        $inlineVerified=false;
        if (array_key_exists('audience',$config)) {
            // Historical pre-cutover evidence only. A retired inline
            // predicate is not required by the current authoring contract.
            $inline=$config['audience'];
            pilotRequire(is_array($inline)&&($inline['kind']??null)==='users'&&
                pilotPositiveIds($inline['ids']??null),'rule_treatment_mismatch');
            $ruleIds=$inline['ids'];sort($ruleIds,SORT_NUMERIC);
            pilotRequire($ruleIds===$expected,'rule_treatment_mismatch');
            $inlineVerified=true;
        }
        $definition=$snapshot['definition']??null;
        $bound=is_array($definition)?growthAudienceUidBound($definition,true):null;
        $snapshotVerified=$bound!==null&&growthAudienceBoundIds($bound)===$expected;
        // The documented historical manual smoke had independent exact
        // inline evidence. All current-format or scheduled bindings must
        // prove the original scope directly from the admitted snapshot.
        pilotRequire($snapshotVerified||(!$generic&&$automation===null&&$inlineVerified),
            'snapshot_treatment_mismatch');
        $q=achbotProviderStatement($db,'SELECT userid FROM broadcast_recipients WHERE broadcast_id=?','i',[$broadcast]);
        $frozen=$q->get_result()->fetch_all(MYSQLI_ASSOC);$q->close();
        $seen=[];
        foreach($frozen as $f){
            $uid=(int)$f['userid'];
            pilotRequire(($all[$uid]??null)==='treatment','recipient_outside_treatment');
            pilotRequire(!isset($seen[$uid]),'duplicate_frozen_recipient');
            $seen[$uid]=true;
        }
        $outcome=achbotBroadcastOutcomeCounts($db,$broadcast);
        // Native cleanup can remove identity rows while retaining the original terminal aggregate.
        $total=$outcome['total'];
        pilotRequire(is_int($total)&&$total>=count($frozen)&&$total<=count($arms['treatment']),
            'frozen_denominator_mismatch');
        $q=achbotProviderStatement($db,'SELECT userid,COUNT(*) AS n FROM discount_redemptions WHERE discount_id=? GROUP BY userid','i',[$rule]);
        $redeemers=$q->get_result()->fetch_all(MYSQLI_ASSOC);$q->close();
        foreach($redeemers as $f)pilotRequire(($all[(int)$f['userid']]??null)==='treatment','redemption_outside_treatment');
        $promotion=achbotPromotionReportSnapshot($db,$rule,null,null,null,null,null);
        $audienceEvidence=['frozen_snapshot_verified'=>$snapshotVerified,
            'historical_inline_verified'=>$inlineVerified,'matched_group_redemptions'=>0,
            'unknown_redemptions'=>0,'mismatched_group_redemptions'=>0];
        // Native owns retained admission attribution, including the sealed
        // revision of each actually matched group. A later group edit or
        // archival does not reinterpret these historical facts.
        $journalCount=static fn(array $p):int=>array_sum(array_intersect_key($p,
            array_flip(['held','consumed','released','restored'])));
        if ($redeemers) {
            $matching=achbotPromotionReportSnapshot($db,$rule,null,null,null,null,null,$snapshot['id']);
            $matched=$journalCount($matching);$unknown=$promotion['audience_unknown']??null;
            $journalTotal=$journalCount($promotion);
            $retainedTotal=array_sum(array_column($redeemers,'n'));
            pilotRequire(is_int($retainedTotal)&&$retainedTotal>0&&is_int($unknown)&&$unknown>=0&&
                $matched+$unknown<=$journalTotal&&$journalTotal<=$retainedTotal,'promotion_attribution_evidence_mismatch');
            $audienceEvidence['matched_group_redemptions']=$matched;
            $audienceEvidence['unknown_redemptions']=$unknown+$retainedTotal-$journalTotal;
            $audienceEvidence['mismatched_group_redemptions']=$journalTotal-$matched-$unknown;
        }
        $result['native']=['rule_id'=>$rule,'broadcast_id'=>$broadcast,
            'automation_id'=>$automation,'template_id'=>$template,
            'rule_status'=>achbotPromotionAdminStatus($r,$now),'rule_mode'=>$r['rule_mode'],
            'frozen_count'=>$total,'retained_recipient_count'=>count($frozen),
            'recipient_identity_complete'=>count($frozen)===$total,'broadcast'=>$outcome,
            'promotion'=>$promotion,'audience_evidence'=>$audienceEvidence];
        // The Native report owns actual award, partial-delivery, debit and
        // credit verification. Its filter is claim held_at, not service
        // admission or credit time. Keep that separate from fixed-arm ITT.
        if ($generic&&$r['rule_mode']==='reward') {
            $result['native']['reward_claim_window']=['start'=>$start,'end_exclusive'=>$until,
                'basis'=>'native_claim_held_at_current_ledger_state',
                'observed'=>$until>$start,
                'promotion'=>$until>$start?achbotPromotionReportSnapshot($db,$rule,$start,$until,null,null,null):null];
        }
    }
    foreach($arms as $name=>$ids) {
        $s=['assigned'=>count($ids),'admitted'=>0,'unknown'=>0,'funded'=>0,'completed'=>0,'positive_completed_operations'=>0,
            'unique_positive_completed'=>0,'unique_repeat_positive_completed'=>0,
            'paid'=>0,'refunded'=>0,'net'=>0,'completed_positive_net'=>0,
            'scope_positive_completed_operations'=>0,'scope_unique_positive_completed'=>0,'scope_completed_positive_net'=>0];
        $buyers=[];$scopeBuyers=[];$buyUsers=[];$repeatAfterBuy=[];
        $follow=['admitted'=>0,'unknown'=>0,'positive_completed_operations'=>0,'completed_positive_net'=>0];
        $followUsers=[];
        if ($generic) {$s['reward_credits']=growthRewardCreditAggregate();$follow['reward_credits']=growthRewardCreditAggregate();}
        // A whole identity is in only one batch, preserving chronological
        // processing for that account. Batch sizes are not audience limits.
        if ($ids && $observationEnd>$start) foreach (array_chunk($ids,500) as $batch) {
            $slots=implode(',',array_fill(0,count($batch),'?'));
            $query='SELECT '.achbotServiceConversionColumns().($generic?',UNIX_TIMESTAMP(o.created_at) AS pilot_admitted_epoch':'').
                ' FROM service_operations o'.achbotServiceConversionJoins().
                " WHERE o.userid IN ($slots) AND o.command_kind='checkout' AND o.kind IN ('BUY','RENEW')
                AND o.created_at>=FROM_UNIXTIME(?) AND o.created_at<FROM_UNIXTIME(?) ORDER BY o.created_at,o.id";
            $q=achbotProviderStatement($db,$query,str_repeat('i',count($batch)+2),[...$batch,$start,$observationEnd]);
            $rows=$q->get_result()->fetch_all(MYSQLI_ASSOC);$q->close();
            for ($offset=0;$offset<count($rows);$offset+=500) {
                $page=array_slice($rows,$offset,500);
                $rewards=$generic?growthNativeRewardPage($db,array_map('intval',array_column($page,'id')),$rewardSupport,$rewardCutoffUs):[];
                foreach(achbotServiceConversionRetainedPage($db,$page) as $row) {
                    $uid=(int)$row['userid'];
                    $later=$generic&&(int)$row['pilot_admitted_epoch']>=$until;
                    if ($later) {
                        if (!isset(($buyOnly?$buyUsers:$buyers)[$uid])) continue;
                        ++$follow['admitted'];
                    } else ++$s['admitted'];
                    if ($generic) {
                        $credit=$rewards[(int)$row['id']]['native_reward_credited_toman']??null;
                        if ($later) growthRewardCreditAccumulate($follow['reward_credits'],$credit);
                        else growthRewardCreditAccumulate($s['reward_credits'],$credit);
                    }
                    try {
                        $facts=achbotServiceConversionFacts($row,achbotServiceConversionQuote($row));
                        if ($later) {
                            if ($facts['completed']===1&&$facts['net']>0) {
                                ++$follow['positive_completed_operations'];$follow['completed_positive_net']+=$facts['net'];
                                $followUsers[$uid]=true;
                            }
                            continue;
                        }
                        foreach(['funded','completed','paid','refunded','net'] as $k)$s[$k]+=$facts[$k];
                        if($facts['completed']===1&&$facts['net']>0){
                            ++$s['positive_completed_operations'];$s['completed_positive_net']+=$facts['net'];
                            $buyers[$uid]=($buyers[$uid]??0)+1;
                            if($buyOnly){
                                if(isset($buyUsers[$uid]))$repeatAfterBuy[$uid]=true;
                                if($row['kind']==='BUY')$buyUsers[$uid]=true;
                            }
                            if((!$buyOnly||$row['kind']==='BUY')&&($scope===null||in_array((int)$row['target_server_id'],$scope,true))){
                                ++$s['scope_positive_completed_operations'];$s['scope_completed_positive_net']+=$facts['net'];$scopeBuyers[$uid]=true;
                            }
                        }
                    }catch(DomainException|JsonException|InvalidArgumentException $e){if($later)++$follow['unknown'];else ++$s['unknown'];}
                }
            }
        }
        $s['unique_positive_completed']=count($buyers);
        $s['unique_repeat_positive_completed']=count(array_filter($buyers,static fn($n)=>$n>1));
        $s['scope_unique_positive_completed']=count($scopeBuyers);
        if($buyOnly){
            $s['unique_positive_buy']=count($buyUsers);
            $s['unique_repeat_after_buy']=count($repeatAfterBuy);
        }
        $primary=$buyOnly?count($buyUsers):$s['unique_positive_completed'];
        // Never treat a future window or missing/invalid facts as observed zero conversion.
        $s['rate']=($until>$start&&$s['assigned']>0&&$s['unknown']===0)?$primary/$s['assigned']:null;
        $s['completed_net_per_assigned']=($until>$start&&$s['assigned']>0&&$s['unknown']===0)?$s['completed_positive_net']/$s['assigned']:null;
        if($generic) {
            $follow['window_start']=$start+$admissionDays*86400;
            $follow['window_end_exclusive']=$observationEnd;
            $follow['observed']=$observationEnd>$follow['window_start'];
            $follow['primary_converters']=$primary;
            $follow['unique_repeat']=count($followUsers);
            $follow['rate_among_primary']=$follow['observed']&&$primary>0&&$s['unknown']===0&&$follow['unknown']===0?
                $follow['unique_repeat']/$primary:null;
            $s['post_admission_followup']=$follow;
        }
        $result['arms'][$name]=$s;
    }
    $t=$result['arms']['treatment'];$c=$result['arms']['control'];
    $result['incremental_rate_pp']=$t['rate']!==null&&$c['rate']!==null?100*($t['rate']-$c['rate']):null;
    $result['incremental_completed_net_per_assigned']=$t['completed_net_per_assigned']!==null&&$c['completed_net_per_assigned']!==null?
        $t['completed_net_per_assigned']-$c['completed_net_per_assigned']:null;
    if ($longHorizon) {
        require_once dirname(__DIR__).'/campaign_value.php';
        try {
            $root=realpath(getcwd());
            if ($root===false) throw new RuntimeException('native_source_unavailable');
            $result['long_horizon']=growthCampaignLongHorizon($db,$root,$arms,$start,$observationEnd,$days,$longCutoff);
        } catch (Throwable $e) {
            // A failure in additional longitudinal analytics must not
            // discard the already measured fixed-window outcomes.
            $result['long_horizon_error']=growthError($e,'campaign_value');
        }
    }
    if ($journeyInput!==null) {
        require_once dirname(__DIR__).'/campaign_journey_native.php';
        try {
            pilotRequire($generic&&$broadcast!==null,'journey_original_binding_required');
            $result['journey']=growthJourneyNative($db,$m,$arms,$journeyInput,$longCutoff);
        } catch(Throwable $e) {
            $result['journey_error']=growthError($e,'campaign_journey');
        }
    }
    pilotRequire($db->commit(),'snapshot_commit_unconfirmed');
    // Native advertising report owns its independent read snapshot.
    if($broadcast!==null)$result['advertising']=achbotAdReport($db,$broadcast);
    if ($generic&&$broadcast!==null&&isset($j['button_definition'])) {
        require_once dirname(__DIR__).'/trial_measurement.php';
        try {
            $offers=growthTrialDispatchEvidence($db,$j);
            if ($offers) $result['native']['trial_offers']=$offers;
        } catch (Throwable $e) {
            $result['native']['trial_evidence_unavailable']=true;
        }
    }
    echo json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES).PHP_EOL;
} catch(Throwable $e){
    if($db instanceof mysqli)try{$db->rollback();}catch(Throwable $ignored){}
    fwrite(STDERR,'pilot_report_failed '.get_class($e).' code='.$e->getCode().($e instanceof RuntimeException&&preg_match('/^[a-z][a-z0-9_]*$/D',$e->getMessage())?' reason='.$e->getMessage():'').PHP_EOL);exit(1);
}
