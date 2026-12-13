<?php
declare(strict_types=1);

require_once __DIR__.'/application.php';
require_once __DIR__.'/operation_journal.php';

/** Installation-local maintenance shares the journal, not Native authority.
 * No HTTP command, shell instruction, path or caller-supplied actor exists
 * in this contract. The existing local CLI invocation is its authority. */
const GROWTH_LOCAL_IMPORTS=['planning','economics','measurement','journey'];

function growthLocalScope(array $config): string {
    $sources=[];
    foreach ($config['instances'] as $key=>$instance) {
        // Preserve the original importer validation boundary; an unrelated
        // registration need not become a new prerequisite for a local import.
        $c=is_array($instance)?($instance['source']??null):null;
        $sources[$key]=is_array($c)?[$c['host']??null,$c['port']??null,$c['socket']??null,$c['database']??null]:null;
    }
    ksort($sources,SORT_STRING);
    return hash('sha256',growthJson(['trusted_local_import',(object)$sources]));
}
function growthLocalContext(): array {return ['principal'=>['transport'=>'trusted_local']];}
function growthLocalRow(mysqli $db,string $id,bool $required=true): ?array {
    $r=growthOpRecord($db,$id);
    if ($r===null) {
        if ($required) throw new RuntimeException('operation_not_found');
        return null;
    }
    if (!growthIntentExplicit($r)||$r['instance_key']!==''||$r['actor_id']!==null||$r['actor_row_id']!==null||
        $r['domain']!=='crm'||$r['operation_action']!=='import'||!in_array($r['mode'],GROWTH_LOCAL_IMPORTS,true))
        throw new RuntimeException('operation_identity_conflict');
    return $r;
}
function growthLocalView(mysqli $db,array $row): array {
    $view=growthIntentView($db,$row);
    $view['instance']=null;$view['authority']='trusted_local';
    return $view;
}
function growthLocalDocument(array $config,string $kind,mixed $document): array {
    return match($kind) {
        'planning'=>growthValidatePlanningPolicy($config,$document)['summary']+
            ['proposal_count'=>count($document->proposals??[])],
        'economics'=>growthEconomicSummary(growthEconomicValidate($config,$document)),
        'measurement'=>['registered_count'=>count(growthMeasurementImportModels($config,$document))],
        'journey'=>['registered_campaigns'=>count(growthJourneyImportModels($config,$document))],
        default=>throw new RuntimeException('local_import_kind_invalid')
    };
}
/** The digest describes actual existing CRM rows, including retained
 * archived assignments. It is not a new business validation rule. */
function growthLocalFingerprint(mysqli $db,string $kind): array {
    $tables=match($kind) {
        'planning'=>['growth_planning_state'=>'id','growth_campaign_reservation'=>'campaign_key',
            'growth_campaign_arm'=>'campaign_key,user_id','growth_planning_test_account'=>'user_id','growth_planning_proposal'=>'proposal_key'],
        'economics'=>['growth_economic_scenario'=>'scenario_key','growth_economic_arm'=>'scenario_key,arm'],
        'measurement'=>['growth_campaign_reservation'=>'campaign_key','growth_campaign_measurement'=>'campaign_key'],
        'journey'=>['growth_campaign_reservation'=>'campaign_key','growth_campaign_measurement'=>'campaign_key','growth_campaign_journey'=>'campaign_key'],
        default=>throw new RuntimeException('local_import_kind_invalid')
    };
    $out=[];
    foreach ($tables as $table=>$order) {
        $hash=hash_init('sha256');$count=0;
        $rows=$db->query("SELECT * FROM $table ORDER BY $order",MYSQLI_USE_RESULT);
        try {
            while ($r=$rows->fetch_assoc()) {hash_update($hash,growthJson($r)."\n");$count++;}
        } finally {$rows->free();}
        $out[$table]=['rows'=>$count,'sha256'=>hash_final($hash)];
    }
    return $out;
}
function growthLocalRequest(array $config,string $id,string $kind,mixed $document): array {
    if (!growthIntentId($id)) throw new RuntimeException('operation_id_invalid');
    if (!in_array($kind,GROWTH_LOCAL_IMPORTS,true)) throw new RuntimeException('local_import_kind_invalid');
    $summary=growthLocalDocument($config,$kind,$document);
    // Preserve the exact typed data. Object key order is not an identity.
    // The planning owner historically ignores extra fields; don't persist
    // ignored fields (which are not part of the actual import).
    if ($kind==='planning') {
        $pick=static fn($value,$keys)=>(object)array_intersect_key(get_object_vars($value),array_flip($keys));
        $document=$pick($document,['format_version','reservations','test_accounts','proposals']);
        if (isset($document->reservations)) $document->reservations=array_map(
            fn($r)=>$pick($r,['campaign_id','instance','measurement_end','treatment','control']),$document->reservations);
        if (isset($document->proposals)) $document->proposals=array_map(
            fn($r)=>$pick($r,['id','instance','behaviors','min_elapsed_days_exclusive','max_elapsed_days_inclusive']),$document->proposals);
    }
    $request=growthPlanCanonical((object)['kind'=>$kind,'document'=>$document]);
    return ['identity'=>['operation_id'=>$id,'instance_key'=>'','source_id'=>growthLocalScope($config),
        'actor_id'=>null,'actor_row_id'=>null,'request_sha256'=>growthPlanDigest($request)],
        'request'=>$request,'summary'=>$summary];
}
function growthLocalStored(array $config,array $row): array {
    $request=json_decode($row['intent_payload'],false,512,JSON_THROW_ON_ERROR);
    if (!$request instanceof stdClass||!isset($request->kind,$request->document))
        throw new RuntimeException('intent_request_unavailable');
    $q=growthLocalRequest($config,$row['operation_id'],$request->kind,$request->document);
    if (!hash_equals($row['source_id'],$q['identity']['source_id'])||!hash_equals($row['request_sha256'],$q['identity']['request_sha256']))
        throw new RuntimeException('local_import_scope_or_identity_changed');
    return $q;
}
function growthLocalPreviewFacts(mysqli $db,array $config,array $q): array {
    $request=$q['request'];
    switch ($request->kind) {
        case 'planning':
            foreach ($request->document->reservations??[] as $r) growthReservationCheck($db,$r);
            break;
        case 'measurement':
            growthMeasurementImportCheck($db,growthMeasurementImportModels($config,$request->document));
            break;
        case 'journey':
            growthJourneyImportBind($db,$config,growthJourneyImportModels($config,$request->document));
            break;
    }
    $before=growthLocalFingerprint($db,$q['request']->kind);
    $approval=hash('sha256',growthJson([$q['identity'],$before]));
    return ['approval'=>$approval,'before'=>$before,'requested'=>$q['summary'],'effect'=>'replace_crm_registry',
        'authority'=>'trusted_local','launch_authorized'=>false];
}
function growthLocalPreview(mysqli $db,array $config,array $row): array {
    try {
        $q=growthLocalStored($config,$row);
        $p=growthOpTx($db,fn()=>growthLocalPreviewFacts($db,$config,$q));
        growthJournalWritePreview($db,$row,$p,$p['approval'],null);
    } catch (Throwable $e) {growthJournalWritePreview($db,$row,null,null,growthError($e,'local_import_preview'));}
    return growthLocalRow($db,$row['operation_id']);
}
function growthLocalPrepare(mysqli $db,array $config,array $q): array {
    $identity=$q['identity'];$id=$identity['operation_id'];$row=growthLocalRow($db,$id,false);
    if ($row!==null) {
        if (!hash_equals($row['request_sha256'],$identity['request_sha256'])||!hash_equals($row['source_id'],$identity['source_id']))
            throw new RuntimeException('operation_identity_conflict');
        return $row;
    }
    growthPlanCheckNewOperation($db,[],$id);
    growthJournalInsert($db,$identity,['crm',$q['request']->kind,'import','local_import',null],
        growthJson($q['request']),json_decode(growthIntentActor(growthLocalContext()),true,512,JSON_THROW_ON_ERROR));
    return growthLocalPreview($db,$config,growthLocalRow($db,$id));
}
function growthLocalApply(mysqli $db,array $config,stdClass $request): array {
    return match($request->kind) {
        'planning'=>growthPlanningImport($config,$request->document,$db),
        'economics'=>growthEconomicImport($config,$request->document,$db),
        'measurement'=>growthMeasurementImport($config,$request->document,$db),
        'journey'=>growthJourneyImport($config,$request->document,$db)
    };
}
/** Local effects and receipt are one MariaDB transaction. A disconnected
 * caller may inspect the same durable ID without reapplying the import. */
function growthLocalExecute(mysqli $db,array $config,array $row,string $revision,string $approval): array {
    if (!hash_equals($row['intent_revision'],$revision)||!is_string($row['approval_sha256'])||!hash_equals($row['approval_sha256'],$approval))
        throw new RuntimeException('intent_approval_or_revision_conflict');
    if ($row['result']!==null) return $row;
    if ($row['intent_state']!=='ready') throw new RuntimeException('intent_preview_required');
    $q=growthLocalStored($config,$row);$id=$row['operation_id'];$ctx=growthLocalContext();
    $attempt=growthIntentAttemptStart($db,$ctx,$row,'execute');
    growthStatement($db,"UPDATE growth_operation SET intent_state='admitted',executed_by=?,intent_updated_at=UTC_TIMESTAMP(6)
        WHERE operation_id=? AND intent_state='ready'",'ss',[growthIntentActor($ctx),$id])->close();
    $error=null;
    try {
        growthOpTx($db,function()use($db,$config,$q,$id,$approval) {
            growthOne($db,'SELECT id FROM growth_planning_state WHERE id=1 FOR UPDATE');
            $p=growthLocalPreviewFacts($db,$config,$q);
            if (!hash_equals($approval,$p['approval'])) throw new RuntimeException('operation_preview_stale');
            $summary=growthLocalApply($db,$config,$q['request']);
            $receipt=['kind'=>'local_import','registry'=>$q['request']->kind,'summary'=>$summary];
            $s=growthStatement($db,"UPDATE growth_operation SET result=?,preview_evidence=?,completed_at=UTC_TIMESTAMP(6),
                intent_error=NULL,intent_updated_at=UTC_TIMESTAMP(6) WHERE operation_id=? AND result IS NULL AND intent_state='admitted'",
                'sss',[growthJson($receipt),growthJson($p),$id]);
            try {if ($s->affected_rows!==1) throw new RuntimeException('operation_intent_unconfirmed');} finally {$s->close();}
        },false);
    } catch(Throwable $e) {$error=growthError($e,'local_import_execute');}
    $latest=growthLocalRow($db,$id);
    if ($latest['result']===null&&$error!==null) {
        growthStatement($db,'UPDATE growth_operation SET intent_state=?,intent_error=?,intent_updated_at=UTC_TIMESTAMP(6)
            WHERE operation_id=? AND result IS NULL','sss',[
            $error['code']==='operation_preview_stale'?'review_required':'failed',growthJson($error),$id])->close();
        $latest=growthLocalRow($db,$id);
    }
    growthIntentAttemptFinish($db,$attempt,$latest,['ok'=>$latest['result']!==null,'error'=>$latest['result']!==null?null:$error]);
    return $latest;
}
function growthLocalReconcile(mysqli $db,array $row): array {
    if ($row['intent_state']!=='admitted'||$row['result']!==null) return $row;
    // The caller holds the same operation lease. No running writer exists,
    // and the receipt and all business changes commit atomically.
    return growthOpTx($db,function()use($db,$row) {
        $error=['stage'=>'local_import_reconcile','code'=>'local_import_not_committed'];
        growthStatement($db,"UPDATE growth_operation SET intent_state='failed',intent_error=?,intent_updated_at=UTC_TIMESTAMP(6)
            WHERE operation_id=? AND result IS NULL",'ss',[growthJson($error),$row['operation_id']])->close();
        $outcome=['ok'=>false,'state'=>'failed','error'=>$error,'receipt_present'=>false,'reconciled'=>true];
        growthStatement($db,"UPDATE growth_operation_attempt SET finished_at=UTC_TIMESTAMP(6),outcome=?
            WHERE operation_id=? AND finished_at IS NULL",'ss',[growthJson($outcome),$row['operation_id']])->close();
        return growthLocalRow($db,$row['operation_id']);
    },false);
}
function growthLocalImportCli(array $config,string $kind,mixed $document,?string $id=null): array {
    $id??=bin2hex(random_bytes(16));$q=growthLocalRequest($config,$id,$kind,$document);
    $db=growthConnect($config['analytics']);
    try {
        return growthOpLease($db,$id,function()use($db,$config,$q,$id) {
            $row=growthLocalPrepare($db,$config,$q);
            if ($row['result']===null) {
                $row=growthLocalReconcile($db,$row);
                if ($row['intent_state']==='cancelled') throw new RuntimeException('intent_cancelled');
                if ($row['intent_state']!=='ready') $row=growthLocalPreview($db,$config,$row);
                if ($row['intent_state']==='ready') $row=growthLocalExecute($db,$config,$row,$row['intent_revision'],$row['approval_sha256']);
            }
            if ($row['result']!==null) return ['ok'=>true,'operation_id'=>$id,'summary'=>json_decode($row['result'],true,512,JSON_THROW_ON_ERROR)['summary']];
            return ['ok'=>false,'operation_id'=>$id,'error'=>json_decode($row['intent_error']??'null',true,512,JSON_THROW_ON_ERROR)??['stage'=>'local_import','code'=>'intent_preview_required']];
        });
    } finally {$db->close();}
}
function growthLocalDispatch(array $config,mixed $raw): array {
    if (!is_string($raw)) throw new RuntimeException('intent_input_required');
    $q=json_decode($raw,false,512,JSON_THROW_ON_ERROR);
    if (!$q instanceof stdClass) throw new RuntimeException('intent_input_invalid');
    $action=$q->action??null;
    $fields=match($action) {
        'prepare'=>['operation_id','kind','document'],'list'=>['after_operation_id','limit'],
        'inspect','reconcile'=>['operation_id'],'preview','cancel'=>['operation_id','revision'],
        'execute'=>['operation_id','revision','approval'],default=>throw new RuntimeException('intent_action_unknown')
    };
    if (array_diff(array_keys(get_object_vars($q)),['action',...$fields])) throw new RuntimeException('intent_unknown_field');
    $db=growthConnect($config['analytics']);
    try {
        if ($action==='list') {
            $limit=$q->limit??20;
            if (!is_int($limit)||$limit<1) throw new RuntimeException('operation_page_invalid');
            $where="instance_key='' AND actor_id IS NULL AND actor_row_id IS NULL AND operation_action='import'";
            $types='';$params=[];
            if (isset($q->after_operation_id)) {
                if (!growthIntentId($q->after_operation_id)) throw new RuntimeException('operation_cursor_invalid');
                $cursor=growthLocalRow($db,$q->after_operation_id);
                $where.=' AND (created_at<? OR (created_at=? AND operation_id<?))';$types='sss';
                $params=[$cursor['created_at'],$cursor['created_at'],$cursor['operation_id']];
            }
            $take=$limit===PHP_INT_MAX?$limit:$limit+1;
            $s=growthStatement($db,'SELECT operation_id,domain,mode,intent_state,intent_revision,created_at,completed_at,result IS NOT NULL AS committed
                FROM growth_operation WHERE '.$where.' ORDER BY created_at DESC,operation_id DESC LIMIT ?',$types.'i',[...$params,$take]);
            try {$rows=$s->get_result()->fetch_all(MYSQLI_ASSOC);} finally {$s->close();}
            $more=count($rows)>$limit;if ($more) array_pop($rows);
            $items=array_map(static function($r)use($db){$r['result']=$r['committed']?'{}':null;$r['state']=growthIntentState($db,$r);unset($r['result'],$r['committed']);return $r;},$rows);
            return ['ok'=>true,'items'=>$items,'next_after_operation_id'=>$more?end($items)['operation_id']:null];
        }
        if (!growthIntentId($id=$q->operation_id??null)) throw new RuntimeException('operation_id_invalid');
        if ($action==='inspect') return ['ok'=>true,'intent'=>growthLocalView($db,growthLocalRow($db,$id))];
        foreach (array_intersect($fields,['revision','approval']) as $key)
            if (!is_string($q->$key??null)||!preg_match('/^[a-f0-9]{64}$/D',$q->$key)) throw new RuntimeException('intent_'.$key.'_invalid');
        return growthOpLease($db,$id,function()use($db,$config,$q,$id,$action) {
            if ($action==='prepare') {
                if (!is_string($q->kind??null)||!(($q->document??null) instanceof stdClass)) throw new RuntimeException('local_import_input_invalid');
                $row=growthLocalPrepare($db,$config,growthLocalRequest($config,$id,$q->kind,$q->document));
            } else {
                $row=growthLocalRow($db,$id);
                if ($action==='reconcile') $row=growthLocalReconcile($db,$row);
                else {
                    if (!hash_equals($row['intent_revision'],$q->revision)) throw new RuntimeException('intent_revision_conflict');
                    if ($action==='execute') $row=growthLocalExecute($db,$config,$row,$q->revision,$q->approval);
                    else {
                        if (!growthIntentPending($row)||$row['intent_state']==='cancelled') throw new RuntimeException('intent_not_editable');
                        if ($action==='preview') $row=growthLocalPreview($db,$config,$row);
                        else {
                            growthStatement($db,"UPDATE growth_operation SET intent_state='cancelled',intent_updated_at=UTC_TIMESTAMP(6) WHERE operation_id=?",'s',[$id])->close();
                            $row=growthLocalRow($db,$id);
                        }
                    }
                }
            }
            return ['ok'=>$action!=='execute'||$row['result']!==null,'intent'=>growthLocalView($db,$row)];
        });
    } finally {$db->close();}
}
