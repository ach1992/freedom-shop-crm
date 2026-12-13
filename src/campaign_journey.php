<?php
declare(strict_types=1);

// Supplemental native occurrence bindings extend the existing measurement
// registry without changing its v1 document, digest or immutable arms.
require_once __DIR__.'/measurements.php';

function growthJourneyPositive(mixed $value): int {
    if (!is_int($value)||$value<1) throw new RuntimeException('journey_invalid_identity');
    return $value;
}
function growthJourneyDigest(mixed $value): ?string {
    if ($value!==null&&(!is_string($value)||!preg_match('/^[a-f0-9]{64}$/D',$value)))
        throw new RuntimeException('journey_invalid_digest');
    return $value;
}
function growthJourneyOccurrence(mixed $value): array {
    $keys=['broadcast_id','role','automation_id','template_id','occurrence_at','segment_id','audience_sha256'];
    if (!$value instanceof stdClass||array_diff(array_keys(get_object_vars($value)),$keys)||
        !in_array($value->role??null,['reminder','follow_up','other'],true))
        throw new RuntimeException('journey_invalid_occurrence');
    $r=['broadcast_id'=>growthJourneyPositive($value->broadcast_id??null),'role'=>$value->role];
    foreach (['automation_id','template_id','occurrence_at','segment_id'] as $key)
        $r[$key]=isset($value->{$key})?growthJourneyPositive($value->{$key}):null;
    $r['audience_sha256']=growthJourneyDigest($value->audience_sha256??null);
    if (($r['automation_id']===null)!==($r['template_id']===null)||
        ($r['automation_id']===null)!==($r['occurrence_at']===null)||
        $r['broadcast_id']===$r['template_id']||
        ($r['audience_sha256']!==null&&$r['segment_id']===null))
        throw new RuntimeException('journey_invalid_occurrence_binding');
    return $r;
}
function growthJourneyValidate(mixed $value): array {
    $keys=['campaign_id','instance','source_id','measurement_sha256','original_broadcast_id','rule_id','occurrences'];
    if (!$value instanceof stdClass||array_diff(array_keys(get_object_vars($value)),$keys)||
        !is_string($value->campaign_id??null)||trim($value->campaign_id)===''||
        !is_string($value->instance??null)||trim($value->instance)===''||
        !is_array($value->occurrences??null)||!array_is_list($value->occurrences))
        throw new RuntimeException('journey_invalid_record');
    $r=['campaign_id'=>$value->campaign_id,'instance'=>$value->instance,
        'source_id'=>growthJourneyDigest($value->source_id??null),
        'measurement_sha256'=>growthJourneyDigest($value->measurement_sha256??null),
        'original_broadcast_id'=>growthJourneyPositive($value->original_broadcast_id??null),
        'rule_id'=>growthJourneyPositive($value->rule_id??null),'occurrences'=>[]];
    $seen=[$r['original_broadcast_id']=>true];
    foreach ($value->occurrences as $o) {
        $o=growthJourneyOccurrence($o);
        if (isset($seen[$o['broadcast_id']])) throw new RuntimeException('journey_duplicate_occurrence');
        $seen[$o['broadcast_id']]=true;$r['occurrences'][]=$o;
    }
    usort($r['occurrences'],static fn($a,$b)=>$a['broadcast_id']<=>$b['broadcast_id']);
    return $r;
}
function growthJourneyMeasurementDigest(array $measurement): string {
    return hash('sha256',growthJson($measurement));
}
function growthJourneyMatches(array $j,array $row): bool {
    $m=$row['measurement'];
    return $m!==null&&$m['binding']!=='unbound'&&$j['campaign_id']===$row['campaign_id']&&
        $j['instance']===$row['instance']&&$j['source_id']===$m['source_id']&&
        $j['measurement_sha256']===growthJourneyMeasurementDigest($m)&&
        $j['original_broadcast_id']===$m['broadcast_id']&&$j['rule_id']===$m['rule_id'];
}
function growthJourneyRead(mysqli $db): array {
    $out=[];
    foreach (growthRows($db,'SELECT r.campaign_key,r.campaign_id,r.instance_key,j.source_id,j.measurement_sha256,
        j.original_broadcast_id,j.rule_id,j.occurrences FROM growth_campaign_journey j
        JOIN growth_campaign_reservation r USING(campaign_key) ORDER BY BINARY r.campaign_id') as $row) {
        if ($row['campaign_key']!==hash('sha256',$row['campaign_id'])) throw new RuntimeException('journey_reservation_identity_mismatch');
        $j=growthJourneyValidate((object)['campaign_id'=>$row['campaign_id'],'instance'=>$row['instance_key'],
            'source_id'=>$row['source_id'],'measurement_sha256'=>$row['measurement_sha256'],
            'original_broadcast_id'=>(int)$row['original_broadcast_id'],'rule_id'=>(int)$row['rule_id'],
            'occurrences'=>json_decode($row['occurrences'],false,512,JSON_THROW_ON_ERROR)]);
        if ($j['source_id']===null||$j['measurement_sha256']===null)
            throw new RuntimeException('journey_invalid_stored_binding');
        $out[$j['campaign_id']]=$j;
    }
    return $out;
}
function growthJourneyLoad(array $config): array {
    $db=growthConnect($config['analytics']);
    try {
        $db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $db->begin_transaction(MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
        $rows=growthMeasurementRead($db);$journeys=growthJourneyRead($db);
        $db->commit();return [$rows,$journeys];
    } finally {$db->close();}
}
function growthJourneyDocument(array $records): array {
    return ['format_version'=>1,'journeys'=>array_values($records)];
}
function growthJourneySummary(array $records,array $measurements): array {
    $count=0;$stale=0;
    foreach ($measurements as $row) {
        $j=$records[$row['campaign_id']]??null;
        if ($j!==null&&!growthJourneyMatches($j,$row)) ++$stale;
    }
    foreach ($records as $record) $count+=count($record['occurrences']);
    return ['format_version'=>1,'registered_campaigns'=>count($records),'supplemental_occurrences'=>$count,
        'stale_bindings'=>$stale,'sha256'=>hash('sha256',growthJson(growthJourneyDocument($records)))];
}
function growthJourneyBind(array $config,array $j,?array $row): array {
    if ($row===null||$row['measurement']===null||$row['measurement']['binding']==='unbound')
        throw new RuntimeException('journey_measurement_not_bound');
    growthMeasurementSource($config,$row);
    $j['source_id']??=$row['measurement']['source_id'];
    $j['measurement_sha256']??=growthJourneyMeasurementDigest($row['measurement']);
    if (!growthJourneyMatches($j,$row)) throw new RuntimeException('journey_measurement_binding_mismatch');
    $original=$row['measurement'];
    foreach ($j['occurrences'] as $o)
        if ($o['broadcast_id']===$original['template_id'])
            throw new RuntimeException('journey_template_is_not_occurrence');
    return $j;
}
function growthJourneyWriteLocked(mysqli $db,array $j): void {
    growthPlanningExecute($db,'INSERT INTO growth_campaign_journey(campaign_key,source_id,measurement_sha256,original_broadcast_id,rule_id,occurrences)
        VALUES(?,?,?,?,?,?)','sssiis',[hash('sha256',$j['campaign_id']),$j['source_id'],$j['measurement_sha256'],
            $j['original_broadcast_id'],$j['rule_id'],growthJson($j['occurrences'])]);
}
function growthJourneyImportModels(array $config,mixed $document): array {
    if (!$document instanceof stdClass||array_diff(array_keys(get_object_vars($document)),['format_version','journeys'])||
        ($document->format_version??null)!==1||!is_array($document->journeys??null)||!array_is_list($document->journeys))
        throw new RuntimeException('journey_invalid_document');
    $models=[];
    foreach ($document->journeys as $value) {
        $j=growthJourneyValidate($value);$id=$j['campaign_id'];
        if (isset($models[$id])) throw new RuntimeException('journey_duplicate_campaign');
        $models[$id]=$j;
    }
    ksort($models,SORT_STRING);
    return $models;
}
function growthJourneyImportBind(mysqli $db,array $config,array $models): array {
    $measurements=growthMeasurementRead($db);$byId=array_column($measurements,null,'campaign_id');
    foreach ($models as $id=>&$j) {
        $j=growthJourneyBind($config,$j,$byId[$id]??null);
    }
    unset($j);
    return [$models,$measurements];
}
function growthJourneyImport(array $config,mixed $document,?mysqli $transaction=null): array {
    $models=growthJourneyImportModels($config,$document);
    $db=$transaction??growthConnect($config['analytics']);$owned=$transaction===null;
    try {
        if ($owned) $db->begin_transaction();
        growthOne($db,'SELECT id FROM growth_planning_state WHERE id=1 FOR UPDATE');
        [$models,$measurements]=growthJourneyImportBind($db,$config,$models);
        // Explicit private replacement of only this supplementary registry.
        // Older measurement/policy imports neither delete nor rebind it.
        growthPlanningExecute($db,'DELETE FROM growth_campaign_journey');
        foreach ($models as $j)
            growthJourneyWriteLocked($db,$j);
        $read=growthJourneyRead($db);
        if ($read!==$models) throw new RuntimeException('journey_store_readback_mismatch');
        if ($owned&&!$db->commit()) throw new RuntimeException('operation_commit_unconfirmed');return growthJourneySummary($read,$measurements);
    } catch(Throwable $e) {
        if ($owned) try {$db->rollback();}catch(Throwable){}
        throw $e;
    } finally {if ($owned) $db->close();}
}

// Only this CRM adapter constructs these fields; the child receives exact
// registered bindings, not an HTTP-selected arbitrary native occurrence.
function growthJourneyProject(array $j,array $m,array $input): array {
    if (($j['format_version']??null)!==1||($j['registered']??null)!==$input['registered']||
        !is_int($j['source_cutoff']??null)||!is_bool($j['complete']??null)||!is_bool($j['ok']??null)||
        !is_array($j['occurrences']??null)||!is_array($j['aggregate']??null))
        throw new RuntimeException('journey_report_contract_mismatch');
    $expected=[$m['broadcast_id']=>['original',$m['automation_id'],$m['template_id'],$m['automation_id']===null?null:$m['start'],null]];
    foreach ($input['occurrences'] as $o)
        $expected[$o['broadcast_id']]=[$o['role'],$o['automation_id'],$o['template_id'],$o['occurrence_at'],$o['segment_id']];
    $actual=[];
    foreach ($j['occurrences'] as $o) {
        if (!is_int($o['broadcast_id']??null)||isset($actual[$o['broadcast_id']])||
            !in_array($o['status']??null,['reported','error'],true))
            throw new RuntimeException('journey_report_contract_mismatch');
        $actual[$o['broadcast_id']]=array_map(static fn($k)=>$o[$k]??null,['role','automation_id','template_id','occurrence_at','segment_id']);
    }
    ksort($expected,SORT_NUMERIC);ksort($actual,SORT_NUMERIC);
    if ($expected!==$actual) throw new RuntimeException('journey_report_identity_mismatch');
    return $j;
}
