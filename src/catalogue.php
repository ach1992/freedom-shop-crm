<?php
declare(strict_types=1);

// Expose the stored catalogue already used by P4; actual quote and
// eligibility remain Native-owned, never inferred from an active flag.
function growthCatalogueInput(mixed $raw): array {
    if ($raw===null) $raw=new stdClass();
    if (is_string($raw)) $raw=json_decode($raw,false,512,JSON_THROW_ON_ERROR);
    if (!$raw instanceof stdClass||array_diff(array_keys(get_object_vars($raw)),['plan_id','server_id','category_id','active','limit','offset']))
        throw new RuntimeException('catalogue_invalid_query');
    $q=get_object_vars($raw);$limit=$q['limit']??50;$offset=$q['offset']??0;
    foreach (['plan_id','server_id','category_id'] as $field)
        if (isset($q[$field])&&(!is_int($q[$field])||$q[$field]<1)) throw new RuntimeException('catalogue_invalid_identity');
    if (!is_int($limit)||$limit<1||!is_int($offset)||$offset<0||
        (isset($q['active'])&&!is_bool($q['active']))) throw new RuntimeException('catalogue_invalid_page');
    return $q+['limit'=>$limit,'offset'=>$offset];
}
function growthCatalogueRun(array $config,?string $selected,mixed $raw): array {
    $q=growthCatalogueInput($raw);$results=[];$ok=true;
    foreach (growthVisibleInstances($config) as $key=>$i) {
        $key=(string)$key;if ($selected!==null&&$selected!==$key) continue;
        $db=null;$stage='catalogue_config';
        try {
            growthValidateInstance($key,$i,$config['analytics']);$stage='catalogue_source';
            $db=growthConnect($i['source']);$db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $db->query('SET SESSION max_statement_time='.($i['lifecycle_timeout_seconds']??20));
            $db->begin_transaction(MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
            $sql='SELECT p.id,p.catid,p.server_id,p.title,p.duration_seconds,p.volume_bytes,p.price,p.active,
                s.title server_title,s.active server_active,c.title category_title,c.active category_active
                FROM server_plans p LEFT JOIN server_info s ON s.id=p.server_id LEFT JOIN server_categories c ON c.id=p.catid';
            $schema=growthSchemaIdentity($db,[$sql],false);$cutoff=growthUInt(growthOne($db,'SELECT UNIX_TIMESTAMP() cutoff')['cutoff']);
            $where=[];$args=[];
            foreach (['plan_id'=>'p.id','server_id'=>'p.server_id','category_id'=>'p.catid'] as $field=>$column)
                if (isset($q[$field])) {$where[]=$column.'=?';$args[]=$q[$field];}
            if (isset($q['active'])) $where[]=$q['active']?'p.active=1':'p.active<>1';
            $condition=$where?' WHERE '.implode(' AND ',$where):'';
            $count=growthStatement($db,'SELECT COUNT(*) n FROM server_plans p'.$condition,str_repeat('i',count($args)),$args);
            try {$matched=growthUInt($count->get_result()->fetch_assoc()['n']);} finally {$count->close();}
            $stmt=growthStatement($db,$sql.$condition.' ORDER BY p.id LIMIT ? OFFSET ?',str_repeat('i',count($args)+2),[...$args,$q['limit'],$q['offset']]);
            try {$rows=$stmt->get_result()->fetch_all(MYSQLI_ASSOC);} finally {$stmt->close();}
            $base=growthEconomicCatalogue($rows)['by_id'];$items=[];
            foreach ($rows as $r) {
                $id=growthUInt($r['id']);$items[]=$base[$id]+['title'=>$r['title'],'server_title'=>$r['server_title'],
                    'category_title'=>$r['category_title'],'stored_duration_seconds'=>growthUInt($r['duration_seconds']),
                    'stored_volume_bytes'=>growthUInt($r['volume_bytes']),
                    'server_active_flag'=>$r['server_active']===null?null:(int)$r['server_active'],
                    'category_active_flag'=>$r['category_active']===null?null:(int)$r['category_active']];
            }
            if ($schema!==growthSchemaIdentity($db,[$sql],false)) throw new RuntimeException('source_schema_changed_during_refresh');
            $db->commit();$end=$q['offset']<$matched?growthAdd($q['offset'],count($items)):$matched;
            $results[$key]=['instance'=>$key,'name'=>$i['name'],'source_id'=>growthSourceId($i),'source_cutoff'=>$cutoff,
                'schema'=>$schema,'matched'=>$matched,'page'=>['limit'=>$q['limit'],'offset'=>$q['offset'],
                    'returned'=>count($items),'next_offset'=>$end<$matched?$end:null,'rows'=>$items]];
        } catch(Throwable $e) {$ok=false;$results[$key]=['instance'=>$key,'error'=>growthError($e,$stage)];}
        finally {if ($db!==null) $db->close();}
    }
    return ['format_version'=>GROWTH_FORMAT,'command'=>'catalogue','ok'=>$ok,'query'=>$q,'instances'=>(object)$results,
        'limitations'=>['stored_catalogue_not_live_provider_or_checkout','raw_active_flags_not_customer_eligibility',
            'stored_zero_volume_not_inferred_unlimited','live_page_not_frozen_selection']];
}
