<?php
declare(strict_types=1);

require_once __DIR__.'/planning_store.php';
require_once __DIR__.'/lifecycle.php';

const GROWTH_DIRECT_COST_FIELDS=['provisioning_toman','traffic_toman','payment_fees_toman','support_toman','other_toman'];
const GROWTH_ECONOMIC_FIELDS=['plan_id','catalogue_price_toman','quote_observed_at','observation_days','offer_discount_cap_toman','hypothetical_population','treatment_basis_points',
    'fixed_incremental_toman','capacity_conversions','target_half_width_bps'];
const GROWTH_ECONOMIC_ARM_FIELDS=['conversion_bps','payable_toman','refund_toman','provisioning_toman','traffic_toman',
    'payment_fees_toman','support_toman','other_toman','per_assigned_toman','new_cash_toman','wallet_debit_toman','service_reward_toman'];

function growthEconomicString(mixed $value,bool $optional=false): ?string {
    if ($value===null&&$optional) return null;
    if (!is_string($value)||trim($value)==='') throw new RuntimeException('economic_invalid_text');
    return $value;
}
function growthEconomicNumber(mixed $value,int $min=0,int $max=PHP_INT_MAX): ?int {
    if ($value===null) return null;
    if (!is_int($value)||$value<$min||$value>$max) throw new RuntimeException('economic_invalid_number');
    return $value;
}
function growthEconomicShape(mixed $value,array $fields): void {
    if (!$value instanceof stdClass||array_diff(array_keys(get_object_vars($value)),$fields))
        throw new RuntimeException('economic_invalid_record_shape');
}
// Share arm validation with exact customer offer comparisons. All omitted
// assumptions stay unknown; neither historical net nor quota fills them in.
function growthEconomicArmInput(mixed $a): array {
    growthEconomicShape($a,GROWTH_ECONOMIC_ARM_FIELDS);
    $values=[];
    foreach (GROWTH_ECONOMIC_ARM_FIELDS as $f)
        $values[$f]=growthEconomicNumber($a->{$f}??null,0,$f==='conversion_bps'?10000:PHP_INT_MAX);
    if ($values['service_reward_toman']===null) unset($values['service_reward_toman']);
    if ($values['refund_toman']!==null&&$values['payable_toman']!==null&&$values['refund_toman']>$values['payable_toman'])
        throw new RuntimeException('economic_refund_exceeds_payable');
    return $values;
}
// Normalize once, for both input and database readback. Omitted optional
// assumptions are explicitly unknown. Never silently accept misspelled keys.
function growthEconomicValidate(array $config,mixed $document): array {
    growthEconomicShape($document,['format_version','scenarios']);
    if (($document->format_version??null)!==1||!is_array($document->scenarios??null)||!array_is_list($document->scenarios))
        throw new RuntimeException('economic_invalid_document');
    $models=[];
    foreach ($document->scenarios as $item) {
        growthEconomicShape($item,['id','instance','proposal_id','route','evidence_ref','ordinary','offer',...GROWTH_ECONOMIC_FIELDS]);
        $id=growthEconomicString($item->id??null);$instance=growthEconomicString($item->instance??null);
        if (!isset($config['instances'][$instance])||isset($models[$id])) throw new RuntimeException('economic_invalid_scenario_identity');
        $m=['id'=>$id,'instance'=>$instance,'proposal_id'=>growthEconomicString($item->proposal_id??null,true),
            'route'=>growthEconomicString($item->route??null)];
        foreach (GROWTH_ECONOMIC_FIELDS as $f) {
            $min=in_array($f,['plan_id','quote_observed_at','observation_days','target_half_width_bps'],true)?1:0;
            $max=in_array($f,['treatment_basis_points','target_half_width_bps'],true)?10000:PHP_INT_MAX;
            $m[$f]=growthEconomicNumber($item->{$f}??null,$min,$max);
        }
        if (($m['proposal_id']!==null&&$m['hypothetical_population']!==null)||
            ($m['plan_id']===null&&$m['catalogue_price_toman']!==null))
            throw new RuntimeException('economic_ambiguous_reference');
        $m['evidence_ref']=growthEconomicString($item->evidence_ref??null,true);
        foreach (['ordinary','offer'] as $arm) {
            $m[$arm]=growthEconomicArmInput($item->{$arm}??(object)[]);
        }
        $models[$id]=$m;
    }
    ksort($models,SORT_STRING);
    return array_values($models);
}
function growthEconomicDocument(array $models): stdClass {
    return json_decode(growthJson(['format_version'=>1,'scenarios'=>$models]),false,512,JSON_THROW_ON_ERROR);
}
function growthEconomicSummary(array $models): array {
    return ['format_version'=>1,'scenario_count'=>count($models),'sha256'=>hash('sha256',growthJson(growthEconomicDocument($models)))];
}
function growthEconomicRead(mysqli $db,array $config): array {
    $rows=growthRows($db,'SELECT * FROM growth_economic_scenario ORDER BY BINARY scenario_id');
    $arms=[];
    foreach (growthRows($db,'SELECT * FROM growth_economic_arm ORDER BY scenario_key,arm') as $a) {
        $key=$a['scenario_key'];$arm=$a['arm'];unset($a['scenario_key'],$a['arm']);
        foreach ($a as &$v) if ($v!==null) $v=growthUInt($v);
        unset($v);
        $arms[$key][$arm]=$a;
    }
    $doc=[];
    foreach ($rows as $r) {
        $key=$r['scenario_key'];
        if ($key!==hash('sha256',$r['scenario_id'])||!isset($arms[$key]['ordinary'],$arms[$key]['offer'])||count($arms[$key])!==2)
            throw new RuntimeException('economic_store_incomplete');
        $m=['id'=>$r['scenario_id'],'instance'=>$r['instance_key'],'proposal_id'=>$r['proposal_id'],'route'=>$r['route']];
        foreach (GROWTH_ECONOMIC_FIELDS as $f) $m[$f]=$r[$f]===null?null:growthUInt($r[$f]);
        $m['evidence_ref']=$r['evidence_ref'];$m+=$arms[$key];$doc[]=$m;
        unset($arms[$key]);
    }
    if ($arms) throw new RuntimeException('economic_store_incomplete');
    return growthEconomicValidate($config,growthEconomicDocument($doc));
}
function growthEconomicLoad(array $config): array {
    $db=growthConnect($config['analytics']);
    try {
        $db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $db->begin_transaction(MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
        $models=growthEconomicRead($db,$config);$db->commit();return $models;
    } finally {$db->close();}
}
function growthEconomicWriteLocked(mysqli $db,array $m): void {
    $fields=implode(',',GROWTH_ECONOMIC_FIELDS);
    $armFields=implode(',',GROWTH_ECONOMIC_ARM_FIELDS);
    $slots=implode(',',array_fill(0,count(GROWTH_ECONOMIC_FIELDS)+6,'?'));
    $armSlots=implode(',',array_fill(0,count(GROWTH_ECONOMIC_ARM_FIELDS)+2,'?'));
    $key=hash('sha256',$m['id']);
    growthPlanningExecute($db,"INSERT INTO growth_economic_scenario(scenario_key,scenario_id,instance_key,proposal_id,route,evidence_ref,$fields) VALUES($slots)",
        'ssssss'.str_repeat('i',count(GROWTH_ECONOMIC_FIELDS)),[$key,$m['id'],$m['instance'],$m['proposal_id'],$m['route'],$m['evidence_ref'],
            ...array_map(fn($f)=>$m[$f],GROWTH_ECONOMIC_FIELDS)]);
    foreach (['ordinary','offer'] as $arm)
        growthPlanningExecute($db,"INSERT INTO growth_economic_arm(scenario_key,arm,$armFields) VALUES($armSlots)",
            'ss'.str_repeat('i',count(GROWTH_ECONOMIC_ARM_FIELDS)),[$key,$arm,...array_map(fn($f)=>$m[$arm][$f]??null,GROWTH_ECONOMIC_ARM_FIELDS)]);
}
function growthEconomicImport(array $config,mixed $doc,?mysqli $transaction=null): array {
    $models=growthEconomicValidate($config,$doc);
    foreach ($config['instances'] as $key=>$instance)
        growthValidateInstance((string)$key,$instance,$config['analytics']);
    $db=$transaction??growthConnect($config['analytics']);$owned=$transaction===null;
    try {
        if ($owned) $db->begin_transaction();
        // Use the existing CRM policy transaction coordinator. No writes
        // to proposals, protection state or approved assignments.
        growthOne($db,'SELECT id FROM growth_planning_state WHERE id=1 FOR UPDATE');
        growthPlanningExecute($db,'DELETE FROM growth_economic_arm');
        growthPlanningExecute($db,'DELETE FROM growth_economic_scenario');
        foreach ($models as $m) growthEconomicWriteLocked($db,$m);
        $stored=growthEconomicRead($db,$config);
        if ($stored!==$models) throw new RuntimeException('economic_store_readback_mismatch');
        if ($owned&&!$db->commit()) throw new RuntimeException('operation_commit_unconfirmed');return growthEconomicSummary($stored);
    } catch (Throwable $e) {
        if ($owned) try {$db->rollback();} catch (Throwable) {}
        throw $e;
    } finally {if ($owned) $db->close();}
}
