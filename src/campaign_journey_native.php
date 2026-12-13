<?php
declare(strict_types=1);

// Called only by the existing pilot adapter inside its native read-only
// snapshot. Native-owned delivery/financial functions supply the facts;
// CRM adds explicit occurrence binding and identity-safe cross-send unions.
require_once __DIR__.'/runtime.php';
require_once __DIR__.'/audience_scope.php';

function growthJourneyRows(mysqli $db,string $sql,string $types,array $params): array {
    $q=achbotProviderStatement($db,$sql,$types,$params);
    try {return $q->get_result()->fetch_all(MYSQLI_ASSOC);}
    finally {$q->close();}
}
function growthJourneyRequire(bool $ok,string $reason): void {
    if (!$ok) throw new RuntimeException($reason);
}
function growthJourneyAudience(array $o,array $job,array $treatment): ?array {
    if ($o['segment_id']===null) return null;
    $snapshot=achbotBroadcastDraftSnapshot($job);
    growthJourneyRequire(($snapshot['kind']??null)==='segment'&&($snapshot['id']??null)===$o['segment_id'],
        'journey_segment_mismatch');
    if ($o['audience_sha256']===null) return null;
    $expected=growthAudienceUidBound($snapshot['definition'],true);
    growthJourneyRequire($expected!==null&&hash_equals($o['audience_sha256'],
        hash('sha256',implode(',',growthAudienceBoundIds($expected)))),'journey_audience_digest_mismatch');
    growthJourneyRequire(!array_diff_key($expected,$treatment),'journey_audience_outside_treatment');
    return $expected;
}
function growthJourneyConversionInitial(): array {
    return array_fill_keys(['admitted','unknown','funded','completed','paid_operations','zero_operations',
        'recorded','acknowledged','paid','refunded','net','positive_completed_operations','positive_completed_net'],0);
}
function growthJourneyAddCounts(array &$to,array $from): void {
    foreach ($from as $key=>$n) {
        $old=$to[$key]??0;
        if (!is_int($n)||$n<0||$old>PHP_INT_MAX-$n) throw new RuntimeException('journey_count_overflow');
        $to[$key]=$old+$n;
    }
}
function growthJourneyStage(string $value,array $allowed): string {
    return in_array($value,$allowed,true)?$value:'other';
}

function growthJourneyOccurrenceNative(mysqli $db,array $o,array $treatment): array {
    $id=$o['broadcast_id'];
    $job=achbotProviderRow($db,'SELECT *,UNIX_TIMESTAMP(audience_frozen_at) AS journey_frozen_epoch FROM send_list WHERE id=?','i',[$id]);
    growthJourneyRequire($job!==null&&$job['delivery_purpose']==='marketing'&&
        in_array((int)$job['state'],[1,2,3,4],true)&&$job['audience_frozen_at']!==null,'journey_occurrence_not_admitted');
    $automation=null;
    if ($o['automation_id']!==null) {
        $a=achbotProviderRow($db,'SELECT id,template_job_id,mode,state,next_due,skipped_occurrences,reason FROM broadcast_automations WHERE id=?',
            'i',[$o['automation_id']]);
        growthJourneyRequire($a!==null&&(int)$a['template_job_id']===$o['template_id']&&
            (int)$job['automation_id']===$o['automation_id']&&(int)$job['occurrence_at']===$o['occurrence_at']&&
            $id!==$o['template_id'],'journey_automation_binding_mismatch');
        $automation=['mode'=>growthJourneyStage($a['mode'],['schedule','condition']),
            'state'=>growthJourneyStage($a['state'],['active','paused','review','finished','ended','archived']),
            'next_due'=>$a['next_due']===null?null:(int)$a['next_due'],
            'skipped_occurrences'=>(int)$a['skipped_occurrences'],'reason_present'=>$a['reason']!==null&&$a['reason']!==''];
    } else growthJourneyRequire((int)$job['automation_id']===0&&(int)$job['occurrence_at']===0,'journey_manual_binding_mismatch');
    $expected=growthJourneyAudience($o,$job,$treatment);
    $allowed=$expected??$treatment;
    $native=achbotBroadcastOutcomeCounts($db,$id);
    $states=['pending','sending','deferred','acknowledged','rejected','unknown','skipped','cancelled'];
    // Native archived summaries may contain additional fields. Never copy
    // arbitrary persisted JSON into a report.
    $broadcast=['total'=>$native['total'],'counts'=>array_intersect_key($native['counts'],array_flip($states))];
    if (isset($native['downgraded'])) $broadcast['downgraded']=$native['downgraded'];
    $sets=['frozen'=>[],'ack'=>[],'tracked'=>[],'entry'=>[],'funded'=>[],'completed'=>[],'positive'=>[],'operations'=>[]];
    $retained=[];$recipientOwners=[];$recipientRows=0;$rejectionCodes=[];
    foreach (growthJourneyRows($db,'SELECT user_row_id,userid,delivery_state,error_code FROM broadcast_recipients WHERE broadcast_id=?','i',[$id]) as $r) {
        $uid=(int)$r['userid'];$owner=(int)$r['user_row_id'];
        growthJourneyRequire(isset($allowed[$uid])&&$owner>0&&!isset($sets['frozen'][$uid]),'journey_recipient_identity_mismatch');
        ++$recipientRows;$sets['frozen'][$uid]=true;$retained[$owner]=[$uid,$r['delivery_state']];
        $recipientOwners[$uid]=$owner;
        if ($r['delivery_state']==='acknowledged') $sets['ack'][$uid]=true;
        if ($r['delivery_state']==='rejected'&&$r['error_code']!==null) {
            $code=(int)$r['error_code'];$rejectionCodes[$code]=($rejectionCodes[$code]??0)+1;
        }
    }
    // A compacted denominator remains subject to the verified occurrence
    // audience (or the original immutable treatment if no subset is known).
    growthJourneyRequire(is_int($native['total'])&&$native['total']<=count($allowed),'journey_frozen_denominator_mismatch');
    $windows=achbotAdDispatchWindows($job);
    $tracking=['measurable'=>$windows!==null,'windows'=>$windows,'tracked_ack'=>null,'unique_entry'=>null,
        'retained_tracked_rows'=>null,'retained_entry_rows'=>null,'identity_complete'=>false,'count_complete'=>false];
    $conversion=null;$stages=null;$kinds=null;$payment=null;$paymentError=null;
    if ($windows!==null) {
        $counts=achbotAdEntryCounts($db,$id);
        $entryRows=0;$touchedRows=0;$entryErrors=0;$validEntries=[];$entryUids=[];
        foreach (growthJourneyRows($db,'SELECT user_row_id,userid,ack_at,track_until,last_touch_at,touch_until FROM broadcast_ad_entries WHERE broadcast_id=?','i',[$id]) as $e) {
            ++$entryRows;$uid=(int)$e['userid'];$owner=(int)$e['user_row_id'];
            growthJourneyRequire(isset($allowed[$uid])&&$owner>0&&!isset($entryUids[$uid])&&
                (!isset($recipientOwners[$uid])||$recipientOwners[$uid]===$owner)&&
                (!isset($retained[$owner])||$retained[$owner]===[$uid,'acknowledged']),'journey_entry_identity_mismatch');
            $entryUids[$uid]=true;
            try {
                $ack=(int)$e['ack_at'];$touch=$e['last_touch_at']===null?null:(int)$e['last_touch_at'];
                if ((int)$e['track_until']!==achbotAdWindowEnd($ack,$windows['track'])||
                    ($touch!==null&&($touch<$ack||$touch>=(int)$e['track_until']||
                        (int)$e['touch_until']!==achbotAdWindowEnd($touch,$windows['attribute']))))
                    throw new DomainException('journey_entry_window');
            } catch (DomainException|InvalidArgumentException $error) {++$entryErrors;continue;}
            // Independent retained ad entry is ACK evidence even if the
            // recipient journal has been compacted. Count account UIDs, not
            // physical row IDs; never expose either identity.
            $sets['frozen'][$uid]=true;$sets['ack'][$uid]=true;$sets['tracked'][$uid]=true;$validEntries[$owner]=$uid;
            if ($touch!==null) {++$touchedRows;$sets['entry'][$uid]=true;}
        }
        $tracking['tracked_ack']=$counts['n'];$tracking['unique_entry']=$counts['touched'];
        $tracking['retained_tracked_rows']=$entryRows;$tracking['retained_entry_rows']=$touchedRows;
        $tracking['invalid_retained_rows']=$entryErrors;
        $tracking['count_complete']=$counts['n']===$broadcast['counts']['acknowledged']&&$entryErrors===0;
        $tracking['identity_complete']=$tracking['count_complete']&&$entryRows===$counts['n']&&$touchedRows===$counts['touched'];
        $conversion=growthJourneyConversionInitial();$stages=[];$kinds=[];
        $payment=['linked_attempts'=>0,'unknown_owner_links'=>0,'operations_with_linked_attempts'=>0,
            'operations_without_retained_linked_attempt'=>0,'stages'=>[]];
        $query="SELECT a.user_row_id attributed_owner,e.userid entry_uid,e.ack_at,e.track_until,a.touch_at,a.admitted_at,".
            achbotServiceConversionColumns()." FROM broadcast_ad_attributions a JOIN service_operations o ON o.id=a.service_operation_id
            JOIN broadcast_ad_entries e ON e.broadcast_id=a.broadcast_id AND e.user_row_id=a.user_row_id".
            achbotServiceConversionJoins()." WHERE a.broadcast_id=? AND a.service_operation_id>? ORDER BY a.service_operation_id LIMIT 500";
        $cursor=0;
        do {
            $page=growthJourneyRows($db,$query,'ii',[$id,$cursor]);$valid=[];
            foreach (achbotServiceConversionRetainedPage($db,$page) as $r) {
                $op=(int)$r['id'];$cursor=$op;++$conversion['admitted'];
                growthJourneyRequire($op>0&&!isset($sets['operations'][$op]),'journey_duplicate_operation');
                $sets['operations'][$op]=true;
                try {
                    $uid=(int)$r['userid'];
                    if (!isset($allowed[$uid])||($validEntries[(int)$r['attributed_owner']]??null)!==$uid||
                        $r['command_kind']!=='checkout'||(int)$r['attributed_owner']!==(int)$r['user_row_id']||
                        (int)$r['entry_uid']!==$uid||(int)$r['touch_at']<(int)$r['ack_at']||
                        (int)$r['touch_at']>=(int)$r['track_until']||(int)$r['admitted_at']<(int)$r['touch_at']||
                        (int)$r['admitted_at']>=achbotAdWindowEnd((int)$r['touch_at'],$windows['attribute']))
                        throw new DomainException('journey_attribution_binding');
                    $facts=achbotServiceConversionFacts($r,achbotServiceConversionQuote($r));
                    achbotServiceConversionAdd($conversion,$facts);
                    if ($facts['funded']) $sets['funded'][$uid]=true;
                    if ($facts['completed']) $sets['completed'][$uid]=true;
                    if ($facts['completed']&&$facts['net']>0) {
                        growthJourneyAddCounts($conversion,['positive_completed_operations'=>1,'positive_completed_net'=>$facts['net']]);
                        $sets['positive'][$uid]=true;
                    }
                    $stage=growthJourneyStage($r['stage'],['awaiting_funds','funded','prepared','dispatching','applied','completed','cancelled']);
                    $kind=growthJourneyStage($r['kind'],['BUY','RENEW','ADD_VOLUME','ADD_TIME']);
                    growthJourneyAddCounts($stages,[$stage=>1]);growthJourneyAddCounts($kinds,[$kind=>1]);
                    $valid[$op]=$uid;
                } catch (DomainException|JsonException|InvalidArgumentException $error) {++$conversion['unknown'];}
            }
            if ($valid&&$payment!==null) {
                try {
                    $ids=array_keys($valid);$slots=implode(',',array_fill(0,count($ids),'?'));$linked=[];
                    // Count only retained attempts explicitly linked to an
                    // attributed operation and its exact native invoice owner.
                    // No inference of external payment or funding from stage.
                    foreach (growthJourneyRows($db,"SELECT a.service_operation_id,a.stage,p.user_id,p.checkout_operation_id
                        FROM payment_attempts a JOIN pays p ON p.id=a.pay_row_id WHERE a.service_operation_id IN ($slots)",
                        str_repeat('i',count($ids)),$ids) as $a) {
                        $op=(int)$a['service_operation_id'];
                        if ((int)$a['user_id']!==$valid[$op]||
                            ($a['checkout_operation_id']!==null&&(int)$a['checkout_operation_id']!==$op)) {
                            ++$payment['unknown_owner_links'];continue;
                        }
                        ++$payment['linked_attempts'];$linked[$op]=true;
                        $stage=growthJourneyStage($a['stage'],['creating','pending','checking','review','fulfilling','done','expired','cancelled','failed']);
                        growthJourneyAddCounts($payment['stages'],[$stage=>1]);
                    }
                    $payment['operations_with_linked_attempts']+=count($linked);
                    $payment['operations_without_retained_linked_attempt']+=count($valid)-count($linked);
                } catch (Throwable $error) {$payment=null;$paymentError=growthError($error,'journey_payment_evidence');}
            }
        } while (count($page)===500);
        $raw=achbotProviderRow($db,'SELECT COUNT(*) n FROM broadcast_ad_attributions WHERE broadcast_id=?','i',[$id]);
        $missing=(int)$raw['n']-$conversion['admitted'];
        growthJourneyRequire($missing>=0,'journey_attribution_count_mismatch');
        growthJourneyAddCounts($conversion,['admitted'=>$missing,'unknown'=>$missing]);
        $conversion['unique_funded_accounts']=count($sets['funded']);
        $conversion['unique_completed_accounts']=count($sets['completed']);
        $conversion['unique_positive_completed_accounts']=count($sets['positive']);
    }
    $frozen=count($sets['frozen']);$ack=count($sets['ack']);
    growthJourneyRequire(is_int($broadcast['total'])&&$frozen<=$broadcast['total']&&$ack<=$broadcast['counts']['acknowledged'],
        'journey_frozen_count_mismatch');
    return [['broadcast_id'=>$id,'role'=>$o['role'],'automation_id'=>$o['automation_id'],'template_id'=>$o['template_id'],
        'occurrence_at'=>$o['occurrence_at'],'segment_id'=>$o['segment_id'],'audience_digest_verified'=>$expected!==null,
        'status'=>'reported','job_state'=>(int)$job['state'],'job_status'=>match((int)$job['state']){1=>'queued',2=>'sending',3=>'finished',4=>'cancelled'},'frozen_at'=>(int)$job['journey_frozen_epoch'],
        'automation'=>$automation,'broadcast'=>$broadcast,'retained_recipient_rows'=>$recipientRows,
        'known_frozen_accounts'=>$frozen,'known_acknowledged_accounts'=>$ack,
        'frozen_identity_complete'=>$frozen===$broadcast['total'],
        'ack_identity_complete'=>$ack===$broadcast['counts']['acknowledged'],
        'retained_rejection_codes'=>(object)$rejectionCodes,'tracking'=>$tracking,
        'conversion'=>$conversion,'service_stages'=>$stages===null?null:(object)$stages,
        'service_kinds'=>$kinds===null?null:(object)$kinds,'payment_attempts'=>$payment,'payment_error'=>$paymentError],$sets];
}

function growthJourneyNative(mysqli $db,array $manifest,array $arms,array $input,int $cutoff): array {
    $original=['broadcast_id'=>$manifest['broadcast_id'],'role'=>'original','automation_id'=>$manifest['automation_id']??null,
        'template_id'=>$manifest['template_id']??null,'occurrence_at'=>isset($manifest['automation_id'])?$manifest['start']:null,
        'segment_id'=>null,'audience_sha256'=>null];
    $expected=[$original,...$input['occurrences']];
    $treatment=array_fill_keys($arms['treatment'],true);
    $occurrences=[];$unions=['frozen'=>[],'ack'=>[],'tracked'=>[],'entry'=>[],'funded'=>[],'completed'=>[],'positive'=>[],'operations'=>[]];
    $sendCounts=[];$totalFrozen=0;$totals=growthJourneyConversionInitial();$stages=[];$kinds=[];
    $paymentTotals=['linked_attempts'=>0,'unknown_owner_links'=>0,'operations_with_linked_attempts'=>0,'operations_without_retained_linked_attempt'=>0];
    $paymentStages=[];$paymentReported=0;
    $reported=0;$measured=0;$ok=true;$frozenComplete=$ackComplete=$trackingComplete=$conversionComplete=$paymentComplete=true;
    foreach ($expected as $o) {
        try {
            [$r,$sets]=growthJourneyOccurrenceNative($db,$o,$treatment);
            growthJourneyRequire(!array_intersect_key($unions['operations'],$sets['operations']),'journey_duplicate_attribution');
        } catch (Throwable $error) {
            $ok=false;$occurrences[]=['broadcast_id'=>$o['broadcast_id'],'role'=>$o['role'],
                'automation_id'=>$o['automation_id'],'template_id'=>$o['template_id'],'occurrence_at'=>$o['occurrence_at'],
                'segment_id'=>$o['segment_id'],'status'=>'error','error'=>growthError($error,'journey_occurrence')];
            continue;
        }
        // Merge only a fully read, identity-checked occurrence. Aggregate
        // overflow is a report error, never a partially merged occurrence.
        foreach ($sets as $key=>$set) $unions[$key]+=$set;
        growthJourneyAddCounts($sendCounts,$r['broadcast']['counts']);
        if ($totalFrozen>PHP_INT_MAX-$r['broadcast']['total']) throw new RuntimeException('journey_count_overflow');
        $totalFrozen+=$r['broadcast']['total'];++$reported;
        $frozenComplete=$frozenComplete&&$r['frozen_identity_complete'];
        $ackComplete=$ackComplete&&$r['ack_identity_complete'];
        $trackingComplete=$trackingComplete&&$r['tracking']['identity_complete'];
        if ($r['conversion']!==null) {
            ++$measured;growthJourneyAddCounts($totals,array_intersect_key($r['conversion'],$totals));
            growthJourneyAddCounts($stages,(array)$r['service_stages']);growthJourneyAddCounts($kinds,(array)$r['service_kinds']);
            $conversionComplete=$conversionComplete&&$r['conversion']['unknown']===0&&$r['tracking']['count_complete'];
        } else $conversionComplete=false;
        $paymentComplete=$paymentComplete&&$r['payment_attempts']!==null&&$r['payment_attempts']['unknown_owner_links']===0;
        if ($r['payment_attempts']!==null) {
            ++$paymentReported;growthJourneyAddCounts($paymentTotals,array_intersect_key($r['payment_attempts'],$paymentTotals));
            growthJourneyAddCounts($paymentStages,$r['payment_attempts']['stages']);
        }
        if ($r['payment_error']!==null) $ok=false;
        $occurrences[]=$r;
    }
    usort($occurrences,static fn($a,$b)=>[($a['occurrence_at']??$a['frozen_at']??PHP_INT_MAX),$a['broadcast_id']]<=>
        [($b['occurrence_at']??$b['frozen_at']??PHP_INT_MAX),$b['broadcast_id']]);
    $scope=$input['registered']&&$reported===count($expected);
    $unique=[];
    foreach (['frozen'=>$frozenComplete,'ack'=>$ackComplete,'tracked'=>$trackingComplete,'entry'=>$trackingComplete,
        'funded'=>$conversionComplete,'completed'=>$conversionComplete,'positive'=>$conversionComplete] as $key=>$complete) {
        $observed=in_array($key,['frozen','ack'],true)?$reported>0:$measured>0;
        $known=$observed?count($unions[$key]):null;$unique[$key]=['known'=>$known,'exact'=>$scope&&$complete?$known:null];
    }
    return ['format_version'=>1,'registered'=>$input['registered'],'source_cutoff'=>$cutoff,'ok'=>$ok,
        'complete'=>$scope&&$ok&&$frozenComplete&&$ackComplete&&$trackingComplete&&$conversionComplete&&$paymentComplete,
        'occurrences'=>$occurrences,'aggregate'=>['registered_occurrences'=>count($expected),'reported_occurrences'=>$reported,
            'measurable_occurrences'=>$measured,'registered_scope_complete'=>$scope,'known_frozen_per_send_total'=>$reported>0?$totalFrozen:null,
            'known_delivery_state_counts'=>$reported>0?(object)$sendCounts:null,'unique_accounts'=>$unique,
            'known_attributed_conversion'=>$measured>0?$totals:null,'known_service_stages'=>$measured>0?(object)$stages:null,
            'known_service_kinds'=>$measured>0?(object)$kinds:null,'retained_attribution_complete'=>$scope&&$conversionComplete,
            'known_payment_attempts'=>$paymentReported>0?$paymentTotals+['stages'=>(object)$paymentStages]:null,
            'payment_reported_occurrences'=>$paymentReported,'payment_link_evidence_complete'=>$scope&&$paymentComplete],
        'limitations'=>['explicit_registered_occurrences_only','account_uid_not_unique_person','ack_not_read_or_consent',
            'retained_identity_lower_bounds_when_incomplete','current_ledger_not_historical_asof','attribution_not_experiment_effect',
            'attribution_windows_independent_of_experiment_horizon','payment_attempt_links_not_provider_confirmation',
            'no_cross_campaign_sum','no_launch_authority']];
}
