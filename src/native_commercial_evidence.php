<?php
declare(strict_types=1);

// Only run inside a matching isolated Native child and read-only snapshot.
// Native owns validation of sealed originals, credit, lifecycle, and consent.
// Never expose raw quote, payment proof, physical identity or provider payload.
require_once __DIR__.'/operational_facts.php';
require_once __DIR__.'/api_contract.php';

function growthNativeEvidenceLoad(): void {
    require_once 'src/Customers/Audience.php';
    require_once 'src/Finance/PromotionRules.php';
}
function growthNativeEvidenceSupport(string $kind): bool {
    return match($kind) {
        'orders'=>function_exists('achbotServiceSubjectConsent'),
        'payments'=>function_exists('achbotReceiptLifecycleProjection')&&function_exists('achbotReceiptLifecycleJoins')&&
            function_exists('achbotReceiptLifecycleFact')&&function_exists('achbotReceiptLifecycleMethod'),
        'operations'=>function_exists('achbotServiceOriginalLifecycleProjection')&&function_exists('achbotServiceOriginalEvidenceJson')&&
            function_exists('achbotAudienceServiceLifecycleFact')&&function_exists('achbotServiceOriginalFacts')&&
            function_exists('achbotServiceSubjectFacts'),
        default=>false
    };
}
function growthNativeEvidenceSelect(string $kind): string {
    return match($kind) {
        'orders'=>"JSON_OBJECT('status',o.status,'autoRenew',o.autoRenew,'auto_renew_since_us',o.auto_renew_since_us,'auto_renew_start_known',o.auto_renew_start_known)",
        'payments'=>achbotReceiptLifecycleProjection(false),
        'operations'=>achbotServiceOriginalEvidenceJson(achbotServiceOriginalLifecycleProjection()+[
            'failure_code'=>'o.failure_code','admitted_ts'=>"FLOOR(UNIX_TIMESTAMP(o.created_at))",
            'funded_ts'=>"TIMESTAMPDIFF(SECOND,'1970-01-01 00:00:00',d.created_at)",
            'resolved_ts'=>"FLOOR(UNIX_TIMESTAMP(o.resolved_at))"]),
        default=>throw new RuntimeException('native_evidence_kind')
    };
}
function growthNativeEvidenceFrom(string $kind): string {
    return match($kind) {
        'orders'=>'orders_list o',
        'payments'=>'pays p LEFT JOIN users u ON u.userid=p.user_id'.achbotReceiptLifecycleJoins(false),
        'operations'=>'service_operations o LEFT JOIN users u ON u.userid=o.userid'.achbotServiceConversionJoins(),
        default=>throw new RuntimeException('native_evidence_kind')
    };
}
function growthNativeEvidenceEmpty(string $kind,array $fields,bool $supported): array {
    $out=array_fill_keys(array_keys(array_intersect_key(growthOperationalEvidenceFields($kind),array_fill_keys($fields,true))),null);
    if (array_key_exists('native_evidence_support',$out)) $out['native_evidence_support']=$supported?'supported':'unsupported';
    return $out;
}
function growthNativeEvidenceFlag(?bool $value): ?int {return $value===null?null:(int)$value;}
function growthNativeEvidenceClock(mixed $value,int $now): ?int {
    $n=filter_var($value,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
    return $n!==false&&$n<=$now?$n:null;
}
function growthNativeEvidenceDecode(string $kind,?string $raw,int $nowUs,array $fields): array {
    $now=intdiv($nowUs,1000000);
    $supported=growthNativeEvidenceSupport($kind);
    $out=growthNativeEvidenceEmpty($kind,$fields,$supported);
    if (!$supported||$raw===null) return $out;
    try {$row=json_decode($raw,true,512,JSON_THROW_ON_ERROR);}
    catch (JsonException) {return $out;}
    if (!is_array($row)) return $out;
    $facts=[];
    if ($kind==='orders') {
        $c=achbotServiceSubjectConsent($row,$nowUs);
        $facts=['native_auto_renew'=>match($c['autoRenew']) {'on'=>1,'off'=>0,default=>null},
            'native_consent_since_us'=>$c['auto_renew_since_us'],'native_consent_start_known'=>$c['auto_renew_start_known']];
    } elseif ($kind==='payments') {
        if (!is_array($row['receipt']['pay']??null)||!is_array($row['receipt']['attempt']??null)) return $out;
        $row['receipt']['pay']=array_replace($row['receipt']['pay'],$row['pay_extra']);
        $row['receipt']['attempt']=array_replace($row['receipt']['attempt'],$row['attempt_extra']);
        // The Native payment lifecycle excludes internal Wallet-only purchases.
        if ($row['receipt']['pay']['state']==='paid_with_wallet'&&!(int)$row['receipt']['attempt']['id']) return $out;
        $method=achbotReceiptLifecycleMethod($row);
        $facts=['native_payment_method'=>$method['method']??null,'native_payment_network'=>$method['network']??null,
            'native_payment_network_known'=>growthNativeEvidenceFlag($method['network_known']??null)];
        foreach (['current','event'] as $basis) foreach (achbotAudienceLifecycleStatuses('payment_lifecycle',$basis) as $status) {
            $key='native_'.$basis.'_'.$status;
            if (!array_key_exists($key,$out)&&!array_key_exists($key.'_at',$out)) continue;
            $at=null;$value=achbotReceiptLifecycleFact($row,$basis,$status,$now,$at);
            $facts[$key]=growthNativeEvidenceFlag($value);
            if ($basis==='event') $facts[$key.'_at']=$value===true?growthNativeEvidenceClock($at,$now):null;
        }
    } elseif ($kind==='operations') {
        $original=achbotServiceOriginalFacts($row);
        if ($original===null||!achbotServiceOriginalLifecycleValid($row,$original)) return $out;
        $q=$original['quote']['request'];$money=$original['money'];
        $facts=['native_order_id'=>$q['order_id']?:null,'native_original_plan_id'=>$q['plan_id']?:null,
            'native_funded_toman'=>$money['paid'],'native_refunded_toman'=>$money['refunded'],'native_retained_toman'=>$money['net']];
        $success=achbotServiceFullSuccessFact($row);
        $facts['native_successful_at_us']=growthNativeEvidenceClock($success['successful_at_us']??null,$nowUs);
        $subject=$q['order_id']>0?achbotServiceSubjectFacts($original['quote'],(int)$row['userid']):null;
        if ($subject!==null&&($subject['admitted_at_us']??PHP_INT_MAX)<=$nowUs) {
            $e=$subject['entitlement'];$c=achbotServiceSubjectConsent($subject['consent'],$subject['admitted_at_us']);
            $facts+=['native_subject_observed_at_us'=>$subject['observed_at_us'],
                'native_subject_admitted_at_us'=>$subject['admitted_at_us'],
                'native_subject_ended'=>growthNativeEvidenceFlag($e['ended']),
                'native_subject_time_unlimited'=>growthNativeEvidenceFlag($e['time_unlimited']),
                'native_subject_volume_unlimited'=>growthNativeEvidenceFlag($e['volume_unlimited']),
                'native_subject_remaining_seconds'=>$e['remaining_time'],'native_subject_remaining_bytes'=>$e['remaining_volume'],
                'native_subject_time_ratio_remaining'=>$e['time_ratio'][0]??null,'native_subject_time_ratio_total'=>$e['time_ratio'][1]??null,
                'native_subject_volume_ratio_remaining'=>$e['volume_ratio'][0]??null,'native_subject_volume_ratio_total'=>$e['volume_ratio'][1]??null,
                'native_subject_auto_renew'=>match($c['autoRenew']??null) {'on'=>1,'off'=>0,default=>null},
                'native_subject_consent_since_us'=>$c['auto_renew_since_us']??null,'native_subject_consent_start_known'=>$c['auto_renew_start_known']??null];
        }
        foreach (['current','event'] as $basis) foreach (achbotAudienceLifecycleStatuses('service_lifecycle',$basis) as $status) {
            $key='native_'.$basis.'_'.$status;
            if (!array_key_exists($key,$out)&&!array_key_exists($key.'_at',$out)) continue;
            $value=achbotAudienceServiceLifecycleFact($row,['basis'=>$basis,'status'=>$status],$now,$original);
            $facts[$key]=growthNativeEvidenceFlag($value);
            if ($basis==='event') {
                // The Native lifecycle evaluator owns whether an event is
                // proved. These are its corresponding original clock fields.
                $at=match($status) {
                    'admitted'=>$row['admitted_ts'],'funded'=>$row['funded_ts'],
                    'completed'=>$facts['native_successful_at_us']===null?null:intdiv($facts['native_successful_at_us'],1000000),
                    'resolved','closed','refunded','partial_retained','cancelled'=>$row['resolved_ts'],
                    default=>null
                };
                $facts[$key.'_at']=$value===true?growthNativeEvidenceClock($at,$now):null;
            }
        }
    }
    return array_replace($out,array_intersect_key($facts,$out));
}
function growthNativeEvidencePageQuery(string $kind): ?string {
    if (!growthNativeEvidenceSupport($kind)) return null;
    $identity=match($kind) {'orders','operations'=>'o.id','payments'=>'p.id'};
    $owner=$kind==='payments'?'p.user_id':'o.userid';
    return 'SELECT '.$identity.' evidence_id,'.growthNativeEvidenceSelect($kind).' _native_evidence FROM '.
        growthNativeEvidenceFrom($kind).' WHERE '.$owner.'=? AND '.$identity.' IN (/*EVIDENCE_IDS*/)';
}
function growthNativeEvidencePage(mysqli $db,string $kind,?string $query,int $uid,int $nowUs,array &$rows): void {
    $key=match($kind) {'orders'=>'order_id','payments'=>'pay_row_id','operations'=>'operation_id'};
    $fields=array_keys(growthOperationalEvidenceFields($kind));$evidence=[];
    if ($query!==null) {
        // Bounded SQL batches over the already selected page; no extra
        // per-record query, no new caller page limit or second snapshot.
        foreach (array_chunk(array_values(array_unique(array_column($rows,$key))),500) as $ids) {
            $sql=str_replace('/*EVIDENCE_IDS*/',implode(',',array_fill(0,count($ids),'?')),$query);
            $stmt=growthStatement($db,$sql,str_repeat('i',count($ids)+1),[$uid,...$ids]);
            try {
                foreach ($stmt->get_result() as $r) {
                    $id=growthUInt($r['evidence_id']);
                    if (isset($evidence[$id])) throw new RuntimeException('native_evidence_identity_ambiguous');
                    $evidence[$id]=growthNativeEvidenceDecode($kind,$r['_native_evidence'],$nowUs,$fields);
                }
            } finally {$stmt->close();}
        }
    }
    foreach ($rows as &$row) {
        $id=$row[$key];
        if ($query!==null&&!isset($evidence[$id])) throw new RuntimeException('native_evidence_identity_missing');
        $row+=$evidence[$id]??growthNativeEvidenceEmpty($kind,$fields,false);
    }
    unset($row);
}
