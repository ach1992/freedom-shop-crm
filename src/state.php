<?php
declare(strict_types=1);

// Separate review publication from lifecycle refresh while sharing its
// transactional last-good and interrupted-attempt behavior.
// The meaning of a retained aggregate is independent of the wire envelope
// and source identity. An upgrade must not present an old calculation as
// current merely because its timestamp is recent. Preserve last-good data.
const GROWTH_SNAPSHOT_SEMANTICS='native_completed_legacy_sales_v2';

function growthStateTable(string $kind): string {
    return match($kind) {'refresh'=>'growth_instance_state','review'=>'growth_review_state',
        default=>throw new RuntimeException('snapshot_kind_invalid')};
}

function growthStateRow(mysqli $db,string $key,string $kind='refresh'): ?array {
    $stmt=growthStatement($db,'SELECT * FROM '.growthStateTable($kind).' WHERE instance_key=?','s',[$key]);
    try {return $stmt->get_result()->fetch_assoc();}
    finally {$stmt->close();}
}

function growthLock(mysqli $db,string $key,bool $acquire,string $kind='refresh'): bool {
    $fn=$acquire?'GET_LOCK':'IS_FREE_LOCK';
    $suffix=$acquire?',0':'';
    $prefix=match($kind) {'refresh'=>'ach-growth:','review'=>'ach-growth-review:',
        default=>throw new RuntimeException('snapshot_kind_invalid')};
    $stmt=growthStatement($db,"SELECT $fn(CONCAT(?,SHA2(CONCAT(DATABASE(),':',?),256))$suffix) AS available",'ss',[$prefix,$key]);
    try {return (int)$stmt->get_result()->fetch_assoc()['available']===1;}
    finally {$stmt->close();}
}

function growthStatus(mysqli $db,string $key,array $instance,bool $includeResult=false,string $kind='refresh'): array {
    $row=growthStateRow($db,$key,$kind);
    $id=growthSourceId($instance);
    // A running row may have committed successfully between the read and
    // the lock check. Re-read before reporting an abandoned attempt.
    $same=$row && $row['good_source']===$id && $row['good_result']!==null;
    $last=$row && $row['attempt_source']===$id ? $row['attempt_status']:'not_refreshed';
    if ($last==='running' && growthLock($db,$key,false,$kind)) {
        $row=growthStateRow($db,$key,$kind);
        $same=$row && $row['good_source']===$id && $row['good_result']!==null;
        $last=$row && $row['attempt_source']===$id ? $row['attempt_status']:'not_refreshed';
        if ($last==='running' && growthLock($db,$key,false,$kind)) $last='interrupted';
    }
    $cutoff=$same?(int)$row['good_cutoff']:null;
    $age=$same?time()-$cutoff:null;
    $freshness=match(true) {
        !$same=>'unavailable',
        $last!=='success'=>'last_good_after_'.$last,
        $age<0=>'source_clock_ahead',
        $kind==='refresh' && isset($instance['fresh_for_seconds']) && $age>$instance['fresh_for_seconds']=>'stale',
        $kind==='refresh' && isset($instance['fresh_for_seconds'])=>'within_configured_interval',
        default=>'age_reported'
    };
    $status=['instance'=>$key,'name'=>$instance['name'],'last_attempt'=>$last,
        'attempt_started'=>$row && $row['attempt_source']===$id?(int)$row['attempt_started']:null,
        'attempt_finished'=>$row && $row['attempt_source']===$id && $row['attempt_finished']!==null?(int)$row['attempt_finished']:null,
        'error'=>$row && $row['attempt_source']===$id && $row['attempt_error']!==null?json_decode($row['attempt_error'],true,512,JSON_THROW_ON_ERROR):null,
        'source_cutoff'=>$cutoff,'age_seconds'=>$age,'freshness'=>$freshness,
        'previous_source_result_retained'=>(bool)($row && $row['good_result']!==null && !$same)];
    $status['last_success_at']=null;
    $status['snapshot_semantics']=null;
    $status['current_snapshot_semantics']=GROWTH_SNAPSHOT_SEMANTICS;
    $status['snapshot_semantics_current']=null;
    $status['cadence']=growthCadencePlan($instance,$kind,time(),$status['attempt_started']);
    if ($same) {
        $data=json_decode($row['good_result'],false,512,JSON_THROW_ON_ERROR);
        if (($data->format_version??null)!==GROWTH_FORMAT || $data->source_cutoff!==$cutoff)
            throw new RuntimeException('stored_result_contract_mismatch');
        $status['snapshot_semantics']=$data->snapshot_semantics??null;
        $status['snapshot_semantics_current']=$status['snapshot_semantics']===GROWTH_SNAPSHOT_SEMANTICS;
        if (!$status['snapshot_semantics_current'])
            $status['freshness']='last_good_previous_semantics';
        $status['source']=$data->source;
        $status['last_success_at']=$data->published_at??($last==='success'?$status['attempt_finished']:null);
        if ($kind==='refresh')
            $status['source']->native_reference=growthNativeReference($instance,$data->source->native->sha256);
        if ($includeResult) $status['result']=$data;
    }
    return $status;
}

function growthRefresh(mysqli $db,string $key,array $instance): array {
    return growthSnapshotRun($db,$key,$instance,'refresh','growthExtract');
}

function growthSnapshotRun(mysqli $db,string $key,array $instance,string $kind,callable $extract): array {
    $table=growthStateTable($kind);
    $include=$kind==='review';
    if (!growthLock($db,$key,true,$kind)) return [$kind=>'busy']+growthStatus($db,$key,$instance,$include,$kind);
    $sourceId=growthSourceId($instance);
    $stage='record_attempt';
    $started=time();$recorded=false;
    try {
        growthStatement($db,"INSERT INTO $table(instance_key,attempt_source,attempt_started,attempt_finished,attempt_status,attempt_error)
            VALUES(?,?,?,NULL,'running',NULL) ON DUPLICATE KEY UPDATE attempt_source=VALUES(attempt_source),
            attempt_started=VALUES(attempt_started),attempt_finished=NULL,attempt_status='running',attempt_error=NULL",
            'ssi',[$key,$sourceId,$started])->close();
        $recorded=true;
        $result=$extract($instance,$stage);
        $result['published_at']=time();
        $result['snapshot_semantics']=GROWTH_SNAPSHOT_SEMANTICS;
        $stage='publish_result';
        // Single atomic state write: never delete or replace good data until
        // extraction, reconciliation, source commit and serialization succeed.
        $publication=growthStatement($db,"UPDATE $table SET attempt_finished=?,attempt_status='success',attempt_error=NULL,
            good_source=?,good_cutoff=?,good_result=? WHERE instance_key=?",
            'isiss',[$result['published_at'],$sourceId,$result['source_cutoff'],growthJson($result),$key]);
        try {
            if ($publication->affected_rows!==1) throw new RuntimeException('publication_unconfirmed');
        } finally {$publication->close();}
        $stage='publication_readback';
        $status=growthStatus($db,$key,$instance,$include,$kind);
        if ($status['last_attempt']!=='success' || $status['source_cutoff']!==$result['source_cutoff'] ||
            $status['source']->query_sha256!==$result['source']['query_sha256'])
            throw new RuntimeException('publication_unconfirmed');
        return [$kind=>'success']+$status;
    } catch (Throwable $error) {
        $diagnostic=growthError($error,$stage);
        if ($recorded) {
            try {
                // If publication completed but readback failed, the next
                // authoritative status is success, not a fabricated failed refresh.
                growthStatement($db,"UPDATE $table SET attempt_finished=?,attempt_status='failed',attempt_error=?
                    WHERE instance_key=? AND attempt_status='running'",'iss',[time(),growthJson($diagnostic),$key])->close();
                return [$kind=>'failed',$kind.'_error'=>$diagnostic]+growthStatus($db,$key,$instance,$include,$kind);
            } catch (Throwable $stateError) {
                $diagnostic['state_error']=growthError($stateError,'record_failure');
            }
        }
        return ['instance'=>$key,'name'=>$instance['name'],$kind=>'failed',$kind.'_error'=>$diagnostic,'freshness'=>'unverified'];
    }
    // Named lock lifetime is the analytics connection. The CLI closes that
    // connection after each instance, including all error paths.
}

/** An explicit elapsed-time plan, not an installed scheduler observation.
 * Invalid optional planning metadata never blocks a manual operation. */
function growthCadencePlan(array $instance,string $kind,int $now,?int $attempt): ?array {
    if (!array_key_exists('cadence',$instance)) return null;
    $plans=$instance['cadence'];
    if (!is_array($plans)||array_diff(array_keys($plans),['refresh','review']))
        return ['error'=>'cadence_invalid_plan','actual_job_verified'=>false];
    if (!array_key_exists($kind,$plans)) return null;
    $p=$plans[$kind];
    if (!is_array($p)||array_diff(array_keys($p),['anchor_epoch','interval_seconds'])||
        !is_int($p['anchor_epoch']??null)||$p['anchor_epoch']<=0||
        !is_int($p['interval_seconds']??null)||$p['interval_seconds']<=0)
        return ['error'=>'cadence_invalid_plan','actual_job_verified'=>false];
    $a=$p['anchor_epoch'];$i=$p['interval_seconds'];
    $latest=$now<$a?null:$now-($now-$a)%$i;
    $next=$latest===null?$a:($latest<=PHP_INT_MAX-$i?$latest+$i:null);
    return ['anchor_epoch'=>$a,'interval_seconds'=>$i,'latest_planned_at'=>$latest,'next_planned_at'=>$next,
        'observed_attempt_since_latest_slot'=>$latest===null?null:($attempt!==null&&$attempt>=$latest),
        'actual_job_verified'=>false];
}
