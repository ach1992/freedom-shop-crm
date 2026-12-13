<?php
declare(strict_types=1);

// CRM-owned planning records. No operational source writes. One read
// snapshot or one atomic operator import; no inline config fallback.
require_once __DIR__.'/runtime.php';

function growthPlanningExecute(mysqli $db,string $sql,string $types='',array $params=[]): void {
    growthStatement($db,$sql,$types,$params)->close();
}

function growthPlanningReadDocument(mysqli $db): stdClass {
    $state=growthOne($db,'SELECT reservations_known,test_accounts_known FROM growth_planning_state WHERE id=1');
    $known=(bool)$state['reservations_known'];$testKnown=(bool)$state['test_accounts_known'];
    $reservations=$known?[]:null;$tests=$testKnown?[]:null;
    if ($known) {
        $records=growthRows($db,'SELECT campaign_key,campaign_id,instance_key,measurement_end FROM growth_campaign_reservation WHERE is_protected=1 ORDER BY BINARY campaign_id');
        $arms=growthRows($db,'SELECT a.campaign_key,a.user_id,a.arm FROM growth_campaign_arm a JOIN growth_campaign_reservation r ON r.campaign_key=a.campaign_key WHERE r.is_protected=1 ORDER BY a.campaign_key,a.user_id');
        $byKey=[];
        foreach ($arms as $a) $byKey[$a['campaign_key']][$a['arm']][]=(int)$a['user_id'];
        foreach ($records as $r) {
            if ($r['campaign_key']!==hash('sha256',$r['campaign_id'])) throw new RuntimeException('planning_campaign_key_mismatch');
            $item=['campaign_id'=>$r['campaign_id'],'instance'=>$r['instance_key'],
                'treatment'=>$byKey[$r['campaign_key']]['treatment']??[],
                'control'=>$byKey[$r['campaign_key']]['control']??[]];
            if ($r['measurement_end']!==null) $item['measurement_end']=(int)$r['measurement_end'];
            $reservations[]=(object)$item;
        }
    }
    if ($testKnown) foreach (growthRows($db,'SELECT user_id FROM growth_planning_test_account ORDER BY user_id') as $r) $tests[]=(int)$r['user_id'];
    $proposals=growthProposalRead($db);
    return (object)['format_version'=>1,'reservations'=>$reservations,'test_accounts'=>$tests,'proposals'=>$proposals];
}

function growthProposalRead(mysqli $db): array {
    $proposals=[];
    foreach (growthRows($db,'SELECT proposal_key,proposal_id,instance_key,behaviors,min_elapsed_days_exclusive,max_elapsed_days_inclusive FROM growth_planning_proposal ORDER BY BINARY proposal_id') as $r) {
        if ($r['proposal_key']!==hash('sha256',$r['proposal_id'])) throw new RuntimeException('planning_proposal_key_mismatch');
        $proposals[]=(object)['id'=>$r['proposal_id'],'instance'=>$r['instance_key'],
            'behaviors'=>$r['behaviors']===null?null:json_decode($r['behaviors'],false,512,JSON_THROW_ON_ERROR),
            'min_elapsed_days_exclusive'=>$r['min_elapsed_days_exclusive']===null?null:(int)$r['min_elapsed_days_exclusive'],
            'max_elapsed_days_inclusive'=>$r['max_elapsed_days_inclusive']===null?null:(int)$r['max_elapsed_days_inclusive']];
    }
    return $proposals;
}

function growthPlanningLoad(array $config): stdClass {
    $db=growthConnect($config['analytics']);
    try {
        $db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $db->begin_transaction(MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
        $p=growthPlanningReadDocument($db);
        $db->commit();
        return $p;
    } finally {$db->close();}
}

function growthReservationRecord(mysqli $db,string $id): ?array {
    $key=hash('sha256',$id);
    $q=growthStatement($db,'SELECT campaign_id,instance_key FROM growth_campaign_reservation WHERE campaign_key=?','s',[$key]);
    try {$r=$q->get_result()->fetch_assoc();} finally {$q->close();}
    if ($r===null) return null;
    if ($r['campaign_id']!==$id) throw new RuntimeException('planning_campaign_key_mismatch');
    $q=growthStatement($db,'SELECT user_id,arm FROM growth_campaign_arm WHERE campaign_key=? ORDER BY user_id','s',[$key]);
    try {
        $arms=['treatment'=>[],'control'=>[]];
        foreach ($q->get_result()->fetch_all(MYSQLI_ASSOC) as $a) $arms[$a['arm']][]=(int)$a['user_id'];
    } finally {$q->close();}
    return ['instance'=>$r['instance_key'],'arms'=>$arms];
}

// Reports may reference the same immutable record after it is no longer
// protected. Binding to the exact instance and campaign is explicit.
function growthReservationArms(array $config,string $id,string $instance): stdClass {
    $db=growthConnect($config['analytics']);
    try {
        $db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $db->begin_transaction(MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
        $r=growthReservationRecord($db,$id);
        if ($r===null||$r['instance']!==$instance) throw new RuntimeException('measurement_reservation_not_found');
        $db->commit();
        return (object)$r['arms'];
    } finally {$db->close();}
}

function growthReservationCheck(mysqli $db,stdClass $r): array {
    $arms=['treatment'=>$r->treatment,'control'=>$r->control];
    foreach ($arms as &$ids) sort($ids,SORT_NUMERIC);
    unset($ids);
    $old=growthReservationRecord($db,$r->campaign_id);
    if ($old!==null&&($old['instance']!==$r->instance||$old['arms']!==$arms))
        throw new RuntimeException('planning_immutable_reservation_mismatch');
    return [$old,$arms];
}

function growthReservationWriteLocked(mysqli $db,stdClass $r): void {
    $id=$r->campaign_id;$key=hash('sha256',$id);$instance=$r->instance;
    $end=$r->measurement_end??null;
    [$old,$arms]=growthReservationCheck($db,$r);
    if ($old!==null) {
        growthPlanningExecute($db,'UPDATE growth_campaign_reservation SET measurement_end=?,is_protected=1 WHERE campaign_key=?','is',[$end,$key]);
    } else {
        growthPlanningExecute($db,'INSERT INTO growth_campaign_reservation(campaign_key,campaign_id,instance_key,measurement_end) VALUES(?,?,?,?)','sssi',[$key,$id,$instance,$end]);
        $stmt=$db->prepare('INSERT INTO growth_campaign_arm(campaign_key,user_id,arm) VALUES(?,?,?)');
        try {
            $uid=0;$arm='';
            $stmt->bind_param('sis',$key,$uid,$arm);
            foreach ($arms as $arm=>$ids) foreach ($ids as $uid) $stmt->execute();
        } finally {$stmt->close();}
    }
}

function growthProposalWriteLocked(mysqli $db,stdClass $p): void {
    growthPlanningExecute($db,'INSERT INTO growth_planning_proposal(proposal_key,proposal_id,instance_key,behaviors,min_elapsed_days_exclusive,max_elapsed_days_inclusive) VALUES(?,?,?,?,?,?)','ssssii',
        [hash('sha256',$p->id),$p->id,$p->instance,isset($p->behaviors)?growthJson($p->behaviors):null,
            $p->min_elapsed_days_exclusive??null,$p->max_elapsed_days_inclusive??null]);
}

// The entire input is validated before any writes. Serialize imports on
// the single state row; historical campaign arms are never replaced or
// deleted. Explicitly omitting a campaign from a known set releases its
// protection, not its immutable experiment record.
function growthPlanningImport(array $config,mixed $document,?mysqli $transaction=null): array {
    growthValidatePlanningPolicy($config,$document);
    foreach ($config['instances'] as $key=>$instance)
        growthValidateInstance((string)$key,$instance,$config['analytics']);
    $db=$transaction??growthConnect($config['analytics']);$owned=$transaction===null;
    try {
        if ($owned) $db->begin_transaction();
        growthOne($db,'SELECT id FROM growth_planning_state WHERE id=1 FOR UPDATE');
        $sets=$document->reservations??null;$tests=$document->test_accounts??null;
        // Unknown remains unknown, rather than silently asserting empty
        // coverage. Historical records remain accessible for measurement.
        if ($sets!==null) growthPlanningExecute($db,'UPDATE growth_campaign_reservation SET is_protected=0 WHERE is_protected=1');
        foreach ($sets??[] as $r) {
            growthReservationWriteLocked($db,$r);
        }
        if ($tests!==null) {
            growthPlanningExecute($db,'DELETE FROM growth_planning_test_account');
            $stmt=$db->prepare('INSERT INTO growth_planning_test_account(user_id) VALUES(?)');
            try {
                $uid=0;$stmt->bind_param('i',$uid);
                foreach ($tests as $uid) $stmt->execute();
            } finally {$stmt->close();}
        }
        growthPlanningExecute($db,'DELETE FROM growth_planning_proposal');
        foreach ($document->proposals??[] as $p)
            growthProposalWriteLocked($db,$p);
        growthPlanningExecute($db,'UPDATE growth_planning_state SET reservations_known=?,test_accounts_known=? WHERE id=1','ii',[(int)($sets!==null),(int)($tests!==null)]);
        $validated=growthValidatePlanningPolicy($config,growthPlanningReadDocument($db));
        if ($owned&&!$db->commit()) throw new RuntimeException('operation_commit_unconfirmed');
        return $validated['summary'];
    } catch (Throwable $e) {
        if ($owned) try {$db->rollback();} catch (Throwable) {}
        throw $e;
    } finally {if ($owned) $db->close();}
}
