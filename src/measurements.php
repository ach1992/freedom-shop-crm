<?php
declare(strict_types=1);

require_once __DIR__.'/planning_store.php';
require_once __DIR__.'/native_source.php';
require_once __DIR__.'/campaign_value.php';
require_once __DIR__.'/trial_measurement.php';

const GROWTH_MEASUREMENT_IDS=['rule_id','broadcast_id','automation_id','template_id'];
function growthMeasurementDays(mixed $value): int {
    if (is_string($value)&&preg_match('/^[1-9][0-9]*$/D',$value)&&(string)(int)$value===$value) $value=(int)$value;
    if (!is_int($value)||$value<1) throw new RuntimeException('measurement_invalid_days');
    return $value;
}
function growthMeasurementValidate(mixed $m): array {
    $fields=['campaign_id','instance','db','source_id','start','admission_days','primary_endpoint','scope_server_ids','binding',...GROWTH_MEASUREMENT_IDS];
    if (!$m instanceof stdClass||array_diff(array_keys(get_object_vars($m)),$fields))
        throw new RuntimeException('measurement_invalid_record');
    $r=[];
    foreach (['campaign_id','instance','db'] as $f) {
        if (!is_string($m->{$f}??null)||trim($m->{$f})==='') throw new RuntimeException('measurement_invalid_identity');
        $r[$f]=$m->{$f};
    }
    if (isset($m->source_id)&&(!is_string($m->source_id)||!preg_match('/^[a-f0-9]{64}$/D',$m->source_id)))
        throw new RuntimeException('measurement_invalid_source_identity');
    $r['source_id']=$m->source_id??null;
    foreach (['start','admission_days'] as $f) {
        if (!is_int($m->{$f}??null)||$m->{$f}<1) throw new RuntimeException('measurement_invalid_window');
        $r[$f]=$m->{$f};
    }
    if ($r['admission_days']>intdiv(PHP_INT_MAX-$r['start'],86400))
        throw new RuntimeException('measurement_invalid_window');
    if (!in_array($m->primary_endpoint??null,['unique_positive_completed_buy','unique_positive_completed_buy_or_renew'],true))
        throw new RuntimeException('measurement_invalid_endpoint');
    $r['primary_endpoint']=$m->primary_endpoint;
    if (!property_exists($m,'scope_server_ids')) throw new RuntimeException('measurement_scope_required');
    $scope=$m->scope_server_ids;
    if ($scope!==null) {
        if (!is_array($scope)||!array_is_list($scope)||array_filter($scope,fn($v)=>!is_int($v)||$v<=0)
            ||count(array_unique($scope))!==count($scope)) throw new RuntimeException('measurement_invalid_scope');
        sort($scope,SORT_NUMERIC);
    }
    $r['scope_server_ids']=$scope;
    $r['binding']=$m->binding??null;
    foreach (GROWTH_MEASUREMENT_IDS as $f) {
        $v=$m->{$f}??null;
        if ($v!==null&&(!is_int($v)||$v<1)) throw new RuntimeException('measurement_invalid_native_identity');
        $r[$f]=$v;
    }
    $present=array_map(fn($f)=>$r[$f]!==null,GROWTH_MEASUREMENT_IDS);
    $expected=match($r['binding']){
        'scheduled'=>[true,true,true,true],
        'manual'=>[true,true,false,false],
        'unbound'=>[false,false,false,false],
        default=>throw new RuntimeException('measurement_invalid_binding')
    };
    if ($present!==$expected||($r['binding']==='scheduled'&&$r['broadcast_id']===$r['template_id']))
        throw new RuntimeException('measurement_invalid_binding');
    return $r;
}

// Read metadata, including archived reservations and unregistered arms,
// in one CRM snapshot. The native adapter resolves the same immutable
// arm record, never an inferred population or an extra copy of IDs.
function growthMeasurementRead(mysqli $db): array {
    $rows=growthRows($db,'SELECT r.campaign_key,r.campaign_id,r.instance_key,r.measurement_end,r.is_protected,
        m.campaign_key AS binding_key,m.source_database,m.source_id,m.start_epoch,m.admission_days,m.primary_endpoint,
        m.scope_server_ids,m.binding,m.rule_id,m.broadcast_id,m.automation_id,m.template_id
        FROM growth_campaign_reservation r LEFT JOIN growth_campaign_measurement m USING(campaign_key)
        ORDER BY BINARY r.campaign_id');
    $counts=[];
    foreach (growthRows($db,'SELECT campaign_key,arm,COUNT(*) AS n FROM growth_campaign_arm GROUP BY campaign_key,arm') as $a)
        $counts[$a['campaign_key']][$a['arm']]=(int)$a['n'];
    $out=[];
    foreach ($rows as $r) {
        $key=$r['campaign_key'];
        if ($key!==hash('sha256',$r['campaign_id'])) throw new RuntimeException('measurement_reservation_identity_mismatch');
        $b=null;
        if ($r['binding_key']!==null) {
            $doc=['campaign_id'=>$r['campaign_id'],'instance'=>$r['instance_key'],'db'=>$r['source_database'],'source_id'=>$r['source_id'],
                'start'=>(int)$r['start_epoch'],'admission_days'=>(int)$r['admission_days'],'primary_endpoint'=>$r['primary_endpoint'],
                'scope_server_ids'=>$r['scope_server_ids']===null?null:json_decode($r['scope_server_ids'],false,512,JSON_THROW_ON_ERROR),
                'binding'=>$r['binding']];
            foreach (GROWTH_MEASUREMENT_IDS as $f) $doc[$f]=$r[$f]===null?null:(int)$r[$f];
            $b=growthMeasurementValidate((object)$doc);
            if ($b['source_id']===null) throw new RuntimeException('measurement_invalid_source_identity');
        }
        $out[]=['campaign_id'=>$r['campaign_id'],'instance'=>$r['instance_key'],
            'protected'=>(bool)$r['is_protected'],'measurement_end'=>$r['measurement_end']===null?null:(int)$r['measurement_end'],
            'assigned'=>['treatment'=>$counts[$key]['treatment']??0,'control'=>$counts[$key]['control']??0],
            'measurement'=>$b];
    }
    return $out;
}
function growthMeasurementLoad(array $config): array {
    $db=growthConnect($config['analytics']);
    try {
        $db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $db->begin_transaction(MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
        $rows=growthMeasurementRead($db);$db->commit();return $rows;
    } finally {$db->close();}
}
function growthMeasurementDocument(array $rows): array {
    return ['format_version'=>1,'measurements'=>array_values(array_filter(array_column($rows,'measurement')))];
}
function growthMeasurementSummary(array $rows): array {
    $doc=growthMeasurementDocument($rows);$n=count($doc['measurements']);
    return ['format_version'=>1,'reservation_count'=>count($rows),'registered_count'=>$n,'unregistered_count'=>count($rows)-$n,
        'sha256'=>hash('sha256',growthJson($doc))];
}
function growthMeasurementNormalize(array $config,mixed $m): array {
    $r=growthMeasurementValidate($m);$instance=$config['instances'][$r['instance']]??null;
    if ($instance===null) throw new RuntimeException('measurement_unknown_instance');
    growthValidateInstance($r['instance'],$instance,$config['analytics']);
    $source=growthSourceId($instance);
    if ($r['db']!==$instance['source']['database']||($r['source_id']!==null&&$r['source_id']!==$source))
        throw new RuntimeException('measurement_source_mismatch');
    $r['source_id']=$source;return $r;
}
function growthMeasurementWriteLocked(mysqli $db,array $m): void {
    growthPlanningExecute($db,'INSERT INTO growth_campaign_measurement(campaign_key,source_database,source_id,start_epoch,admission_days,primary_endpoint,scope_server_ids,binding,rule_id,broadcast_id,automation_id,template_id) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)',
        'sssiisssiiii',[hash('sha256',$m['campaign_id']),$m['db'],$m['source_id'],$m['start'],$m['admission_days'],$m['primary_endpoint'],
            $m['scope_server_ids']===null?null:growthJson($m['scope_server_ids']),$m['binding'],...array_map(fn($f)=>$m[$f],GROWTH_MEASUREMENT_IDS)]);
}
function growthMeasurementImportModels(array $config,mixed $doc): array {
    if (!$doc instanceof stdClass||array_diff(array_keys(get_object_vars($doc)),['format_version','measurements'])
        ||($doc->format_version??null)!==1||!is_array($doc->measurements??null)||!array_is_list($doc->measurements))
        throw new RuntimeException('measurement_invalid_document');
    $models=[];
    foreach ($doc->measurements as $m) {
        $r=growthMeasurementNormalize($config,$m);$id=$r['campaign_id'];
        if (isset($models[$id])) throw new RuntimeException('measurement_duplicate_campaign');
        $models[$id]=$r;
    }
    ksort($models,SORT_STRING);
    return $models;
}
function growthMeasurementImportCheck(mysqli $db,array $models): void {
    $reservations=[];
    foreach (growthRows($db,'SELECT campaign_key,campaign_id,instance_key FROM growth_campaign_reservation') as $r)
        $reservations[$r['campaign_id']]=$r;
    foreach ($models as $id=>$m) {
        $r=$reservations[$id]??null;
        if ($r===null||$r['campaign_key']!==hash('sha256',$m['campaign_id'])||$r['instance_key']!==$m['instance'])
            throw new RuntimeException('measurement_reservation_not_found');
    }
}
function growthMeasurementImport(array $config,mixed $doc,?mysqli $transaction=null): array {
    $models=growthMeasurementImportModels($config,$doc);
    $db=$transaction??growthConnect($config['analytics']);$owned=$transaction===null;
    try {
        if ($owned) $db->begin_transaction();
        // Same existing coordinator as the planning and economic stores.
        growthOne($db,'SELECT id FROM growth_planning_state WHERE id=1 FOR UPDATE');
        growthMeasurementImportCheck($db,$models);
        growthPlanningExecute($db,'DELETE FROM growth_campaign_measurement');
        foreach ($models as $m)
            growthMeasurementWriteLocked($db,$m);
        $rows=growthMeasurementRead($db);
        if (growthMeasurementDocument($rows)['measurements']!==array_values($models)) throw new RuntimeException('measurement_store_readback_mismatch');
        if ($owned&&!$db->commit()) throw new RuntimeException('operation_commit_unconfirmed');return growthMeasurementSummary($rows);
    } catch (Throwable $e) {
        if ($owned) try {$db->rollback();}catch(Throwable){}
        throw $e;
    } finally {if ($owned) $db->close();}
}

// The adapter's native report currently contains aggregate metrics. Keep
// an explicit numeric projection for native-owned nested objects, notably
// archived history summaries which may have extra fields.
function growthMeasurementNumeric(array $data,array $keys): array {
    $out=[];
    foreach ($keys as $key) if (array_key_exists($key,$data)) {
        $v=$data[$key];
        if ($v!==null&&!is_int($v)&&!is_float($v)&&!is_bool($v))
            throw new RuntimeException('measurement_invalid_native_metric');
        $out[$key]=$v;
    }
    return $out;
}
function growthMeasurementBroadcast(array $data): array {
    $out=growthMeasurementNumeric($data,['total','downgraded']);
    $out['counts']=growthMeasurementNumeric($data['counts']??[],['pending','sending','deferred','acknowledged','rejected','unknown','skipped','cancelled']);
    return $out;
}
function growthMeasurementRewardCredits(array $scope): array {
    $credit=$scope['reward_credits']??null;
    if (!is_array($credit)||!array_key_exists('known_total_toman',$credit))
        throw new RuntimeException('measurement_invalid_reward_credit');
    $counts=growthMeasurementNumeric($credit,['known_records','unknown_records']);
    $known=$counts['known_records']??null;$unknown=$counts['unknown_records']??null;$amount=$credit['known_total_toman'];
    if (!is_int($known)||!is_int($unknown)||$known<0||$unknown<0||
        $known+$unknown!==($scope['admitted']??null)||($known===0)!==($amount===null)||
        ($amount!==null&&!((is_int($amount)&&$amount>=0)||(is_string($amount)&&preg_match('/^[1-9][0-9]*$/D',$amount)))))
        throw new RuntimeException('measurement_invalid_reward_credit');
    return $counts+['known_total_toman'=>$amount];
}
function growthMeasurementProject(array $r): array {
    $out=array_intersect_key($r,array_flip(['format_version','campaign_id','instance','manifest_sha256','assignment_sha256','source_id','start','window_days',
        'observed_at','admission_end_exclusive','status','primary_endpoint','scope_server_ids','binding','admission_days','observation_end_exclusive',
        'admission_window_elapsed','limitations','incremental_rate_pp','incremental_completed_net_per_assigned']));
    if (isset($r['service_reward_support'])) {
        if (!in_array($r['service_reward_support'],['supported','unsupported','unavailable'],true)||
            ($r['service_reward_basis']??null)!=='admitted_checkout_buy_or_renew_current_ledger_state')
            throw new RuntimeException('measurement_invalid_reward_basis');
        $out['service_reward_support']=$r['service_reward_support'];$out['service_reward_basis']=$r['service_reward_basis'];
    }
    // These arm fields originate in our existing adapter, not an arbitrary
    // native object. It constructs every field from counts/validated facts.
    foreach (['treatment','control'] as $arm) {
        $a=$r['arms'][$arm]??null;
        if (!is_array($a)) throw new RuntimeException('measurement_invalid_arm_report');
        $out['arms'][$arm]=growthMeasurementNumeric($a,['assigned','admitted','unknown','funded','completed','positive_completed_operations',
            'unique_positive_completed','unique_repeat_positive_completed','paid','refunded','net','completed_positive_net',
            'scope_positive_completed_operations','scope_unique_positive_completed','scope_completed_positive_net',
            'unique_positive_buy','unique_repeat_after_buy','rate','completed_net_per_assigned']);
        $out['arms'][$arm]['post_admission_followup']=growthMeasurementNumeric($a['post_admission_followup']??[],[
            'admitted','unknown','positive_completed_operations','completed_positive_net','window_start','window_end_exclusive','observed','primary_converters','unique_repeat','rate_among_primary']);
        if (isset($out['service_reward_support'])) {
            $out['arms'][$arm]['reward_credits']=growthMeasurementRewardCredits($a);
            $out['arms'][$arm]['post_admission_followup']['reward_credits']=growthMeasurementRewardCredits($a['post_admission_followup']);
        }
    }
    if (isset($r['long_horizon'])) {
        $v=$r['long_horizon'];
        $x=growthMeasurementNumeric($v,['window_start','window_end_exclusive','source_cutoff','observed','window_elapsed']);
        foreach (['native_sha256','schema_sha256','query_sha256'] as $key) {
            if (!is_string($v[$key]??null)||!preg_match('/^[a-f0-9]{64}$/D',$v[$key]))
                throw new RuntimeException('campaign_value_invalid_fingerprint');
            $x[$key]=$v[$key];
        }
        foreach (['treatment','control'] as $arm) {
            $a=$v['arms'][$arm];$x['arms'][$arm]=growthMeasurementNumeric($a,[...GROWTH_VALUE_COUNTS,...GROWTH_VALUE_RATES]);
            if (count($x['arms'][$arm])!==count(GROWTH_VALUE_COUNTS)+count(GROWTH_VALUE_RATES)||
                $x['arms'][$arm]['assigned']!==$r['arms'][$arm]['assigned'])
                throw new RuntimeException('campaign_value_assignment_mismatch');
            foreach (GROWTH_VALUE_ROUTES as $route)
                $x['arms'][$arm]['routes'][$route]=growthMeasurementNumeric($a['routes'][$route],['operations','distinct_owners','retained_positive_net_toman']);
        }
        $x['difference']=growthMeasurementNumeric($v['difference'],GROWTH_VALUE_DIFFERENCES);
        $x['limitations']=$v['limitations'];$out['long_horizon']=$x;
    } elseif (isset($r['long_horizon_error'])) {
        $error=$r['long_horizon_error'];
        $code=$error['code']??null;
        $out['long_horizon_error']=['stage'=>'campaign_value','code'=>is_string($code)&&preg_match('/^[a-z][a-z0-9_]*$/D',$code)?$code:'unexpected_error']
            +growthMeasurementNumeric($error,['errno','exit_status']);
        if (is_string($error['sqlstate']??null)&&preg_match('/^[A-Z0-9]{5}$/D',$error['sqlstate']))
            $out['long_horizon_error']['sqlstate']=$error['sqlstate'];
        if (is_array($error['native']??null)) {
            $details=growthMeasurementNumeric($error['native'],['line']);
            foreach (['code'=>'/^[a-z][a-z0-9_]*$/D','file'=>'/^[a-zA-Z0-9_.-]+\.php$/D'] as $key=>$pattern)
                if (is_string($error['native'][$key]??null)&&preg_match($pattern,$error['native'][$key])) $details[$key]=$error['native'][$key];
            $out['long_horizon_error']['native']=$details;
        }
    }
    if (isset($r['native'])) {
        $n=$r['native'];
        $out['native']=growthMeasurementNumeric($n,[...GROWTH_MEASUREMENT_IDS,'frozen_count','retained_recipient_count','recipient_identity_complete']);
        if (!in_array($n['rule_status']??null,['archived','ended','draft','paused','scheduled','active'],true))
            throw new RuntimeException('measurement_invalid_native_status');
        $out['native']['rule_status']=$n['rule_status'];
        $out['native']['broadcast']=growthMeasurementBroadcast($n['broadcast']);
        $out['native']['audience_evidence']=growthMeasurementNumeric($n['audience_evidence'],
            ['frozen_snapshot_verified','historical_inline_verified','matched_group_redemptions','unknown_redemptions','mismatched_group_redemptions']);
        $mode=$n['rule_mode']??null;
        if ($mode!==null) {
            if (!in_array($mode,['campaign','reward'],true)) throw new RuntimeException('measurement_invalid_native_mode');
            $out['native']['rule_mode']=$mode;
        }
        $out['native']['promotion']=growthMeasurementNumeric($n['promotion'],['held','consumed','released','restored','unknown','funded','completed','recorded','acknowledged',
            'base','saving','paid','refunded','net','volume','days','recorded_volume','recorded_days','unique','audience_unknown','remaining','user_limit','available','bonus','pending','promised','partial']);
        if (isset($n['trial_offers'])) $out['native']['trial_offers']=growthTrialMeasurementProject($n['trial_offers']);
        if (($n['trial_evidence_unavailable']??false)===true) $out['native']['trial_evidence_unavailable']=true;
        if (isset($n['reward_claim_window'])) {
            $window=$n['reward_claim_window'];
            if ($mode!=='reward'||($window['basis']??null)!=='native_claim_held_at_current_ledger_state')
                throw new RuntimeException('measurement_invalid_reward_window');
            $out['native']['reward_claim_window']=growthMeasurementNumeric($window,['start','end_exclusive','observed'])+[
                'basis'=>$window['basis'],'promotion'=>$window['promotion']===null?null:
                    growthMeasurementNumeric($window['promotion'],['held','consumed','released','unknown','funded','completed','partial','net','bonus','pending','promised','unique','audience_unknown'])];
        }
    }
    if (isset($r['advertising'])) {
        $a=$r['advertising'];
        $out['advertising']=growthMeasurementNumeric($a,['measurable','evidence_complete','tracked_ack','unique_entry']);
        $out['advertising']['outcome']=growthMeasurementBroadcast($a['outcome']);
        foreach (['windows'=>['track','attribute'],'entry_rate'=>['numerator','denominator'],'funded_rate'=>['numerator','denominator'],
            'conversion'=>['admitted','unknown','funded','completed','paid_operations','zero_operations','recorded','acknowledged','paid','refunded','net','unique_funded','unique_completed']] as $k=>$keys)
            if (array_key_exists($k,$a)) $out['advertising'][$k]=$a[$k]===null?null:growthMeasurementNumeric($a[$k],$keys);
    }
    return $out;
}
function growthMeasurementSource(array $config,array $row): array {
    $m=$row['measurement'];$instance=$config['instances'][$row['instance']]??null;
    if ($instance===null) throw new RuntimeException('measurement_unknown_instance');
    growthValidateInstance($row['instance'],$instance,$config['analytics']);
    if ($m['source_id']!==growthSourceId($instance)||$m['db']!==$instance['source']['database'])
        throw new RuntimeException('measurement_source_mismatch');
    return $instance;
}
function growthMeasurementOutcome(array $config,array $row,int $days,array $instance,bool $longHorizon=false,?array $journey=null): array {
    $m=$row['measurement'];
    if ($days>intdiv(PHP_INT_MAX-$m['start'],86400)) throw new RuntimeException('measurement_invalid_window');
    $manifest=$m;unset($manifest['source_id']);
    $manifest=['format_version'=>1]+$manifest+['days'=>$days,'arms_source'=>['reservation_id'=>$row['campaign_id']]];
    $raw=growthJson($manifest);
    $input=growthJson(['config'=>['analytics'=>$config['analytics'],'instances'=>[$row['instance']=>$instance]],'manifest'=>$raw,'long_horizon'=>$longHorizon,'journey'=>$journey]);
    $stderr=tmpfile();
    if ($stderr===false) throw new RuntimeException('measurement_diagnostics_unavailable');
    $pipes=[];
    try {
        $p=proc_open([growthGeneratorPhp(),'-d','display_errors=stderr',__DIR__.'/../scripts/read_pilot_outcomes.php','--crm-stdin'],
            [0=>['pipe','r'],1=>['pipe','w'],2=>$stderr],$pipes,null,['PATH'=>getenv('PATH')?:'/usr/bin:/bin']);
        if (!is_resource($p)) throw new RuntimeException('measurement_process_start_failed');
        try {
            try {
                $written=0;$length=strlen($input);
                while ($written<$length) {
                    $n=@fwrite($pipes[0],substr($input,$written));
                    if ($n===false||$n===0) throw new RuntimeException('measurement_input_write_failed');
                    $written+=$n;
                }
            } finally {fclose($pipes[0]);}
            $output=stream_get_contents($pipes[1]);
        } finally {fclose($pipes[1]);$exit=proc_close($p);}
        if ($exit!==0||$output===false) {
            rewind($stderr);$diagnostic=stream_get_contents($stderr);
            // Only the adapter's structured, allowlisted error signature.
            $details=[];
            if (is_string($diagnostic)&&preg_match('/^pilot_report_failed ([A-Za-z]+) code=([0-9]+)(?: reason=([a-z][a-z0-9_]*))?$/m',$diagnostic,$match)) {
                $details=['type'=>$match[1],'code'=>(int)$match[2]];
                if (isset($match[3])) $details['reason']=$match[3];
            }
            throw new GrowthGeneratorFailure($exit,$details);
        }
        $r=json_decode($output,true,512,JSON_THROW_ON_ERROR);
        if (($r['format_version']??null)!==1||($r['campaign_id']??null)!==$row['campaign_id']||($r['instance']??null)!==$row['instance']
            ||($r['source_id']??null)!==$m['source_id']||($r['manifest_sha256']??null)!==hash('sha256',$raw)
            ||($r['window_days']??null)!==$days||($r['admission_days']??null)!==$m['admission_days']
            ||($r['primary_endpoint']??null)!==$m['primary_endpoint']||($r['binding']??null)!==$m['binding']
            ||($r['start']??null)!==$m['start']||!array_key_exists('scope_server_ids',$r)||$r['scope_server_ids']!==$m['scope_server_ids']
            ||!is_string($r['assignment_sha256']??null)||!preg_match('/^[a-f0-9]{64}$/D',$r['assignment_sha256']))
            throw new RuntimeException('measurement_report_identity_mismatch');
        foreach (['treatment','control'] as $arm)
            if (($r['arms'][$arm]['assigned']??null)!==$row['assigned'][$arm]) throw new RuntimeException('measurement_assignment_mismatch');
        if ($m['binding']!=='unbound') {
            if (!is_array($r['native']??null)||!is_array($r['advertising']??null))
                throw new RuntimeException('measurement_report_binding_mismatch');
            foreach (GROWTH_MEASUREMENT_IDS as $f)
                if (!array_key_exists($f,$r['native'])||$r['native'][$f]!==$m[$f])
                    throw new RuntimeException('measurement_report_binding_mismatch');
        } elseif (isset($r['native'])||isset($r['advertising']))
            throw new RuntimeException('measurement_report_binding_mismatch');
        if ($longHorizon) {
            if (isset($r['long_horizon'])===isset($r['long_horizon_error']))
                throw new RuntimeException('campaign_value_report_contract_mismatch');
            if (isset($r['long_horizon'])) {
                $v=$r['long_horizon'];
                if (($v['window_start']??null)!==$m['start']||!is_int($v['source_cutoff']??null)||
                    ($v['window_end_exclusive']??null)!==min($r['observation_end_exclusive'],$v['source_cutoff']))
                    throw new RuntimeException('campaign_value_report_window_mismatch');
            }
        } elseif (isset($r['long_horizon'])||isset($r['long_horizon_error']))
            throw new RuntimeException('campaign_value_report_contract_mismatch');
        $out=growthMeasurementProject($r);
        if ($journey!==null) {
            if (isset($r['journey'])===isset($r['journey_error']))
                throw new RuntimeException('journey_report_contract_mismatch');
            if (isset($r['journey'])) {
                $out['journey']=growthJourneyProject($r['journey'],$m,$journey);
                if (isset($r['long_horizon'])&&$out['journey']['source_cutoff']!==$r['long_horizon']['source_cutoff'])
                    throw new RuntimeException('journey_snapshot_mismatch');
            } else {
                $error=$r['journey_error'];
                $code=$error['code']??null;
                $out['journey_error']=['stage'=>'campaign_journey',
                    'code'=>is_string($code)&&preg_match('/^[a-z][a-z0-9_]*$/D',$code)?$code:'unexpected_error']
                    +growthMeasurementNumeric($error,['errno','exit_status']);
                if (is_string($error['sqlstate']??null)&&preg_match('/^[A-Z0-9]{5}$/D',$error['sqlstate']))
                    $out['journey_error']['sqlstate']=$error['sqlstate'];
            }
        } elseif (isset($r['journey'])||isset($r['journey_error']))
            throw new RuntimeException('journey_report_contract_mismatch');
        return $out;
    } finally {fclose($stderr);}
}

function growthMeasurementRun(array $config,string $command,?string $selected,?int $days,?string $campaign,bool $longHorizon=false): array {
    if ($campaign!==null&&trim($campaign)==='') throw new RuntimeException('measurement_invalid_campaign');
    $isJourney=$command==='campaign_journey';$report=$command==='outcomes'||$isJourney;
    if ($report) $days=growthMeasurementDays($days);
    if ($isJourney) {
        require_once __DIR__.'/campaign_journey.php';
        [$rows,$journeys]=growthJourneyLoad($config);
    } else {$rows=growthMeasurementLoad($config);$journeys=[];}
    if (isset($config['_authorized_instances'])) {
        $visible=growthVisibleInstances($config);
        $rows=array_values(array_filter($rows,fn($r)=>isset($visible[$r['instance']])));
        $journeys=array_intersect_key($journeys,array_fill_keys(array_column($rows,'campaign_id'),true));
    }
    $summary=growthMeasurementSummary($rows);
    $records=[];$ok=true;$complete=true;
    foreach ($rows as $row) {
        if (($selected!==null&&$row['instance']!==$selected)||($campaign!==null&&$row['campaign_id']!==$campaign)) continue;
        $status=$row['measurement']===null?'not_registered':'registered';
        if ($status==='not_registered') $complete=false;
        $row['measurement_status']=$status;
        $journey=null;
        if ($isJourney) {
            $j=$journeys[$row['campaign_id']]??null;
            if ($j!==null&&!growthJourneyMatches($j,$row)) {
                $row['journey_status']='error';
                $row['journey_error']=['stage'=>'journey_registry','code'=>'journey_measurement_binding_mismatch'];
                $ok=false;$complete=false;
            } elseif ($row['measurement']===null||$row['measurement']['binding']==='unbound') {
                $row['journey_status']='unbound';$complete=false;
            } else $journey=['registered'=>$j!==null,'occurrences'=>$j['occurrences']??[]];
        }
        if ($row['measurement']!==null) {
            try {
                $instance=growthMeasurementSource($config,$row);
                if ($report) {
                    $row['outcome']=growthMeasurementOutcome($config,$row,$days,$instance,$longHorizon,$journey);
                    $row['measurement_status']='reported';
                    $native=$row['outcome']['native']??[];
                    if (!empty($native['trial_evidence_unavailable'])||in_array('unavailable',array_column($native['trial_offers']??[],'status'),true))
                        $complete=false;
                    if ($journey!==null) {
                        $r=$row['outcome']['journey']??null;
                        $row['journey_status']=$r===null||!$r['ok']?'error':($r['complete']?'reported':'partial');
                        if ($r===null||!$r['ok']) $ok=false;
                        if ($r===null||!$r['complete']) $complete=false;
                    }
                }
            } catch (Throwable $e) {
                $row['measurement_status']='error';$row['error']=growthError($e,'measurement');$ok=false;$complete=false;
                if ($isJourney) $row['journey_status']='error';
            }
        }
        $records[]=$row;
    }
    if ($campaign!==null&&!$records) throw new RuntimeException('measurement_campaign_not_found');
    $trials=$report?growthTrialComparison($records):null;
    return ($trials===null?[]:['trial_comparison'=>$trials])+['format_version'=>1,'command'=>$command,'ok'=>$ok,'complete'=>$complete,'observation_days'=>$report?$days:null,
        'measurement_registry'=>$summary]+($isJourney?['journey_registry'=>growthJourneySummary($journeys,$rows)]:[])+['campaigns'=>$records,
        'limitations'=>['independent_campaign_source_snapshots','no_cross_campaign_sum','current_ledger_not_historical_asof',
            'observed_net_not_profit','no_launch_authority']];
}
