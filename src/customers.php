<?php
declare(strict_types=1);

const GROWTH_CUSTOMER_SECTIONS=['history','orders','payments','operations','campaigns','attributions','wallet','promotions'];
const GROWTH_CUSTOMER_SORTS=['customer_id'=>'u.userid','registered'=>'c.registered','last_paid'=>'c.last_paid',
    'spend'=>'c.spend','spend90'=>'c.spend90','subscription_count'=>'COALESCE(s.subscription_count,0)','wallet'=>'c.wallet'];
const GROWTH_CUSTOMER_FILTER_LISTS=['cohorts','behaviors','paid_recencies','observed_paid_recencies'];
const GROWTH_CUSTOMER_FILTER_NUMBERS=['min_spend_toman','max_spend_toman','min_spend90_toman','max_spend90_toman',
    'min_subscription_count','max_subscription_count','min_last_paid_days','max_last_paid_days','min_observed_last_paid_days','max_observed_last_paid_days','min_registration_days','max_registration_days',
    'last_server_id','last_plan_id','min_wallet_toman'];
const GROWTH_CUSTOMER_FILTER_FLAGS=['locally_valid','marketing_enabled','has_unresolved','history_review','has_addons','trial_delivered','trial_offer_delivered','any_trial_delivered'];

function growthCustomerInput(string $command,mixed $raw=null): array {
    if ($raw===null) $raw=new stdClass();
    if (is_string($raw)) {
        try {$raw=json_decode($raw,false,512,JSON_THROW_ON_ERROR);}catch(JsonException){throw new RuntimeException('customer_invalid_query');}
    }
    if (!$raw instanceof stdClass) throw new RuntimeException('customer_invalid_query');
    $q=get_object_vars($raw);$detail=$command==='customer';
    $allowed=$detail?['customer_id','section','limit','offset']:['filters','sort','direction','limit','offset'];
    if (array_diff(array_keys($q),$allowed)) throw new RuntimeException('customer_unknown_query_field');
    $limit=$q['limit']??50;$offset=$q['offset']??0;
    if (!is_int($limit)||$limit<1||!is_int($offset)||$offset<0) throw new RuntimeException('customer_invalid_page');
    if ($detail) {
        $id=$q['customer_id']??null;$section=$q['section']??'history';
        if (!is_int($id)||$id<=0) throw new RuntimeException('customer_invalid_id');
        if (!is_string($section)||!in_array($section,['profile',...GROWTH_CUSTOMER_SECTIONS],true))
            throw new RuntimeException('customer_invalid_section');
        return ['customer_id'=>$id,'section'=>$section,'limit'=>$limit,'offset'=>$offset];
    }
    $sort=$q['sort']??'customer_id';$direction=$q['direction']??'asc';
    if (!is_string($sort)||!array_key_exists($sort,GROWTH_CUSTOMER_SORTS)||!in_array($direction,['asc','desc'],true))
        throw new RuntimeException('customer_invalid_sort');
    $filters=$q['filters']??new stdClass();
    if (!$filters instanceof stdClass) throw new RuntimeException('customer_invalid_filters');
    $f=get_object_vars($filters);
    if (array_diff(array_keys($f),[...GROWTH_CUSTOMER_FILTER_LISTS,...GROWTH_CUSTOMER_FILTER_NUMBERS,...GROWTH_CUSTOMER_FILTER_FLAGS]))
        throw new RuntimeException('customer_unknown_filter');
    foreach ($f as $key=>$value) {
        if (in_array($key,GROWTH_CUSTOMER_FILTER_LISTS,true)) {
            if (!is_array($value)||!array_is_list($value)) throw new RuntimeException('customer_invalid_filter_value');
            foreach ($value as $item) if (!is_string($item)||$item==='') throw new RuntimeException('customer_invalid_filter_value');
            $f[$key]=array_values(array_unique($value));sort($f[$key],SORT_STRING);
        } elseif (in_array($key,GROWTH_CUSTOMER_FILTER_FLAGS,true)) {
            if (!is_bool($value)) throw new RuntimeException('customer_invalid_filter_value');
        } elseif (!is_int($value)||$value<0) throw new RuntimeException('customer_invalid_filter_value');
    }
    foreach (['spend_toman','spend90_toman','subscription_count','last_paid_days','observed_last_paid_days','registration_days'] as $k)
        if (isset($f['min_'.$k],$f['max_'.$k])&&$f['min_'.$k]>$f['max_'.$k])
            throw new RuntimeException('customer_invalid_filter_range');
    ksort($f);
    return ['filters'=>$f,'sort'=>$sort,'direction'=>$direction,'limit'=>$limit,'offset'=>$offset];
}

function growthCustomerSigned(mixed $value): int {
    if (is_int($value)) return $value;
    if (!is_string($value)||!preg_match('/^(0|-?[1-9][0-9]*)$/D',$value)||(string)(int)$value!==$value)
        throw new RuntimeException('customer_invalid_integer_fact');
    return (int)$value;
}
function growthCustomerId(mixed $value): ?int {
    if ($value===null) return null;
    $n=growthCustomerSigned($value);return $n>0?$n:null;
}
// Public customer identity is the Native Telegram numeric ID, never the
// physical users.id. Resolve inside the source snapshot; native history
// ownership still uses the original row ID.
const GROWTH_CUSTOMER_IDENTITY_QUERY='SELECT id FROM users WHERE userid=?';
function growthCustomerRowId(mysqli $db,int $customer): ?int {
    $stmt=growthStatement($db,GROWTH_CUSTOMER_IDENTITY_QUERY,'i',[$customer]);
    try {$rows=$stmt->get_result()->fetch_all(MYSQLI_ASSOC);} finally {$stmt->close();}
    if (count($rows)>1) throw new RuntimeException('source_duplicate_customer_identity');
    if (!$rows) return null;
    $row=growthUInt($rows[0]['id']);
    if ($row===0) throw new RuntimeException('customer_invalid_identity');
    return $row;
}
function growthCustomerProfile(array $row,int $cutoff): array {
    $id=growthUInt($row['customer_id']);if ($id===0) throw new RuntimeException('customer_invalid_identity');
    $identity=growthCustomerId($row['uid']);
    $cohort=$row['cohort'];$preference=$row['marketing_preference'];
    if (!is_string($cohort)||!preg_match('/^[a-z][a-z0-9_]*$/D',$cohort)||!in_array($preference,['explicit_on','staff_restored','off','default_on'],true))
        throw new RuntimeException('customer_invalid_profile');
    $wallet=growthCustomerSigned($row['wallet']);$plan=growthCustomerId($row['last_plan_id']);$server=growthCustomerId($row['last_server_id']);
    $lastAuto=growthCustomerSigned($row['last_auto']);$lastExpiry=growthCustomerSigned($row['last_expiry']);
    unset($row['last_auto'],$row['last_expiry']);
    unset($row['customer_id'],$row['uid'],$row['cohort'],$row['marketing_preference'],$row['wallet'],$row['last_plan_id'],$row['last_server_id']);
    $r=array_map('growthUInt',$row);
    foreach (['registered','last_paid','last_buy','first_sub','last_sub'] as $k)
        if ($r[$k]>$cutoff) throw new RuntimeException('customer_invalid_profile_date');
    if ($lastAuto>$cutoff) throw new RuntimeException('customer_invalid_profile_date');
    if (($r['subscription_count']>0 && ($r['first_sub']===0||$r['last_sub']<$r['first_sub'])) ||
        ($r['subscription_count']===0 && ($r['first_sub']!==0||$r['last_sub']!==0))) throw new RuntimeException('customer_invalid_subscription_span');
    $behavior=growthPlanningBehavior($r['subscription_count'],$r['first_sub'],$r['last_sub']);
    $recency=growthPlanningRecency($r,$cutoff);
    $observedElapsed=$r['last_paid']>0?intdiv($cutoff-$r['last_paid'],86400):null;
    $elapsed=$r['unknown_event_dates']===0?$observedElapsed:null;
    $registered=$r['registered']>0?intdiv($cutoff-$r['registered'],86400):null;
    return ['customer_id'=>$identity,'identity_known'=>$identity!==null,'cohort'=>$cohort,'subscription_behavior'=>$behavior,'paid_recency'=>$recency,
        'observed_paid_recency'=>growthPlanningObservedRecency($r,$cutoff),'observed_last_paid_days'=>$observedElapsed,
        'registered_at'=>$r['registered']?:null,'registration_days'=>$registered,'last_paid_at'=>$r['last_paid']?:null,'last_paid_days'=>$elapsed,
        'last_buy_at'=>$r['last_buy']?:null,'last_auto_at'=>$lastAuto>0?$lastAuto:null,
        'positive_events'=>$r['positive_events'],'buy_count'=>$r['buys'],'renew_count'=>$r['renews'],'volume_count'=>$r['volumes'],'time_count'=>$r['times'],
        'subscription_count'=>$r['subscription_count'],'first_subscription_at'=>$r['first_sub']?:null,'last_subscription_at'=>$r['last_sub']?:null,
        'last_subscription_net_toman'=>$r['subscription_count']?$r['last_amount']:null,'last_plan_id'=>$plan,'last_server_id'=>$server,
        'retained_positive_service_net_toman'=>$r['spend'],'retained_positive_service_net90_toman'=>$r['spend90'],'wallet_toman'=>$wallet,
        'valid_paid_orders'=>$r['paid_orders'],'valid_paid_proxy_orders'=>$r['proxy_orders'],
        'valid_trial_orders'=>$r['trial_orders'],'valid_unknown_orders'=>$r['unknown_orders'],
        'paid_expiring7_orders'=>$r['paid_expiring7'],'paid_expiring7_auto_orders'=>$r['paid_expiring7_auto'],
        'valid_local_orders'=>$r['valid_orders'],'future_local_orders'=>$r['any_future_order'],'stored_expired_orders'=>$r['stored_expired'],
        'last_stored_expiry'=>$lastExpiry>0?$lastExpiry:null,'projected_subscription_horizon'=>$r['latest_projected']?:null,
        'expiring7_orders'=>$r['expiring7'],'expiring7_auto_orders'=>$r['expiring7_auto'],'auto_on_orders'=>$r['auto_on'],
        'marketing_preference'=>$preference,'marketing_enabled'=>$r['enabled']===1,'blocked'=>$r['blocked']===1,'banned'=>$r['banned']===1,
        'staff'=>$r['admin']===1,'agent'=>$r['agent']===1,'trial_marker'=>$r['trial_marker']===1,'trial_delivered'=>$r['trial_delivered']===1,
        'trial_offer_delivered'=>$r['trial_offer_delivered']===1,
        'any_trial_delivered'=>$r['trial_delivered']===1||$r['trial_offer_delivered']===1,
        'abandoned30'=>$r['abandoned30']===1,'unresolved_markers'=>$r['unresolved'],
        'unknown_native_sales'=>$r['unknown_sales'],'unknown_event_dates'=>$r['unknown_event_dates'],'unknown_recent_plan_duration'=>$r['unknown_duration']];
}

function growthCustomerMatches(array $p,array $f): bool {
    foreach (['cohorts'=>'cohort','behaviors'=>'subscription_behavior','paid_recencies'=>'paid_recency','observed_paid_recencies'=>'observed_paid_recency'] as $filter=>$key)
        if (isset($f[$filter])&&!in_array($p[$key],$f[$filter],true)) return false;
    foreach (['spend_toman'=>'retained_positive_service_net_toman','spend90_toman'=>'retained_positive_service_net90_toman',
        'subscription_count'=>'subscription_count','last_paid_days'=>'last_paid_days','observed_last_paid_days'=>'observed_last_paid_days','registration_days'=>'registration_days','wallet_toman'=>'wallet_toman'] as $filter=>$key) {
        if (isset($f['min_'.$filter])&&($p[$key]===null||$p[$key]<$f['min_'.$filter])) return false;
        if (isset($f['max_'.$filter])&&($p[$key]===null||$p[$key]>$f['max_'.$filter])) return false;
    }
    foreach (['last_server_id','last_plan_id'] as $key) if (isset($f[$key])&&$p[$key]!==$f[$key]) return false;
    $flags=['locally_valid'=>$p['valid_local_orders']>0,'marketing_enabled'=>$p['marketing_enabled'],
        'has_unresolved'=>$p['unresolved_markers']>0,
        'history_review'=>$p['unknown_native_sales']>0||$p['unknown_event_dates']>0||!$p['identity_known'],
        'has_addons'=>$p['volume_count']>0||$p['time_count']>0];
    $flags+=array_intersect_key($p,array_flip(['trial_delivered','trial_offer_delivered','any_trial_delivered']));
    foreach ($flags as $key=>$value) if (isset($f[$key])&&$f[$key]!==$value) return false;
    return true;
}

/** Decode a native retained quote scalar using its compiled encoding contract.
 * Whole scalars and tagged fractional units have a single canonical form.
 * Unknown/overflowed values are not zero and do not alter financial facts. */
function growthCustomerQuoteUnit(mixed $value,int $scale,string $prefix): ?int {
    if ($scale<=0 || $prefix==='') throw new RuntimeException('customer_unit_contract_invalid');
    if (is_int($value)) return $value>=0&&$value<=intdiv(PHP_INT_MAX,$scale)?$value*$scale:null;
    if (!is_string($value)||!str_starts_with($value,$prefix)) return null;
    $raw=substr($value,strlen($prefix));
    if (!preg_match('/\A(?:0|[1-9][0-9]*)\z/D',$raw)) return null;
    $n=filter_var($raw,FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
    return $n!==false&&$n%$scale!==0?$n:null;
}

function growthCustomerHistoryEvidence(array $row,?array &$boundRequest=null): array {
    $boundRequest=null;
    // Match achbotServiceReadLocked's retained digest, request/target array
    // structure, and strict kind/order/server/price binding checks. Do not
    // invoke current admission or require the current target still exists.
    // Identity mismatch after account recreation remains separately reported.
    $payload=$row['_quote_payload'];$digest=$row['_quote_sha256'];$kind=$row['_quote_kind'];
    $order=$row['_quote_order_id'];$volumeScale=growthCustomerSigned($row['_volume_scale']);
    $dayScale=growthCustomerSigned($row['_day_scale']);$volumePrefix=$row['_volume_prefix'];$dayPrefix=$row['_day_prefix'];
    unset($row['_quote_payload'],$row['_quote_sha256'],$row['_quote_kind'],$row['_quote_order_id'],
        $row['_volume_scale'],$row['_day_scale'],$row['_volume_prefix'],$row['_day_prefix']);
    $row['quoted_quantity']=null;$row['retained_quantity']=null;
    if ($row['source_kind']==='legacy') {
        $row['quote_evidence']='legacy_invoice';$row['quantity_evidence']='legacy_invoice_only';
        return $row;
    }
    $row['quote_evidence']='unverified_quote';$row['quantity_evidence']='unverified_quote_quantity';
    $row['recorded_volume_bytes']=null;$row['recorded_duration_seconds']=null;
    if (!is_string($payload)||!is_string($digest)||!hash_equals($digest,hash('sha256',$payload))) return $row;
    try {$quote=json_decode($payload,true,512,JSON_THROW_ON_ERROR);}catch(JsonException){return $row;}
    if (!is_array($quote['request']??null)||!is_array($quote['target']??null)) return $row;
    $q=$quote['request'];
    if ($kind!==($q['kind']??null)||$order===null||$row['server_id']===null||$row['gross_toman']===null||
        growthCustomerSigned($order)!==($q['order_id']??null)||growthCustomerSigned($row['server_id'])!==($q['server_id']??null)||
        growthCustomerSigned($row['gross_toman'])!==($q['price']??null)) return $row;
    $boundRequest=$q;
    $row['quote_evidence']='digest_and_binding_match';
    $row['recorded_volume_bytes']=growthCustomerQuoteUnit($q['volume']??null,$volumeScale,$volumePrefix);
    $row['recorded_duration_seconds']=growthCustomerQuoteUnit($q['days']??null,$dayScale,$dayPrefix);
    $quantity=$q['quantity']??null;
    if (!is_int($quantity)||$quantity<=0) return $row;
    $row['quoted_quantity']=$quantity;
    // Native BUY count subtracts recorded cancelled ordinals, not an inferred
    // ratio of money refunded. A positive completed row must retain a unit;
    // incompatible counts are evidence uncertainty, not a new sales filter.
    $row['quantity_evidence']='inconsistent_cancellation';
    if ($row['cancelled_count']===null) return $row;
    $cancelled=growthCustomerSigned($row['cancelled_count']);
    if ($cancelled<0||$cancelled>=$quantity||($kind!=='BUY'&&($quantity!==1||$cancelled!==0))) return $row;
    $row['retained_quantity']=$quantity-$cancelled;$row['quantity_evidence']='native_quote_and_cancellation';
    return $row;
}

function growthCustomerSectionRow(string $section,array $row): array {
    // MariaDB returns some computed integers as canonical strings. Normalize
    // only known numeric facts. Raw native labels/opaque IDs are not exported.
    if ($section==='history') $row=growthCustomerHistoryEvidence($row);
    $numeric=match($section) {
        'history'=>['request_at','event_id','pay_row_id','operation_id','current_owner_matches','server_id','plan_id','legacy_invoice_quantity','quoted_quantity','cancelled_count','retained_quantity','gross_toman','refund_toman','net_toman','recorded_volume_bytes','recorded_duration_seconds','current_catalogue_volume_bytes','current_catalogue_duration_seconds'],
        'orders'=>['order_id','server_id','plan_id','expire_date','local_status','stored_amount_toman','locally_valid','stored_created_epoch','current_catalogue_volume_bytes','current_catalogue_duration_seconds'],
        'payments'=>['pay_row_id','request_date','requested_toman','server_id','plan_id','operation_id','attempt_id','wallet_credit_reference_present','service_operation_reference_present'],
        'operations'=>['operation_id','server_id','order_id','quoted_toman','debit_reference_present','refund_reference_present','failure_present','debit_delta_toman','refund_delta_toman'],
        'campaigns'=>['broadcast_id','automation_id','occurrence_at','error_code','ack_at','last_touch_at','track_until','retained_attributed_operation_count'],
        'attributions'=>['broadcast_id','operation_id','touch_at','admitted_at'],
        'wallet'=>['entry_id','delta_toman','balance_before','balance_after'],
        'promotions'=>['redemption_id','rule_id','operation_id','wallet_pay_id']};
    foreach ($numeric as $k) {
        if (!array_key_exists($k,$row)) throw new RuntimeException('customer_section_contract_mismatch');
        if ($row[$k]!==null) $row[$k]=growthCustomerSigned($row[$k]);
    }
    return $row;
}

function growthCustomerPage(mysqli $db,string $query,int $id,array $options): array {
    // One extra row determines continuation; it is not an audience cap.
    $limit=$options['limit'];$offset=$options['offset'];$take=$limit===PHP_INT_MAX?$limit:$limit+1;
    $stmt=growthStatement($db,$query.' LIMIT ? OFFSET ?','iii',[$id,$take,$offset]);
    try {$rows=$stmt->get_result()->fetch_all(MYSQLI_ASSOC);} finally {$stmt->close();}
    $more=count($rows)>$limit;if ($more) array_pop($rows);
    $n=count($rows);
    return ['section'=>$options['section'],'limit'=>$limit,'offset'=>$offset,'returned'=>$n,
        'next_offset'=>$more?growthAdd($offset,$n):null,'rows'=>array_map(fn($r)=>growthCustomerSectionRow($options['section'],$r),$rows)];
}

function growthCustomerSource(array $instance,string &$stage,string $command,array $options,?array &$selection=null,bool $nativeDetail=false): array {
    $stage='source_connect';$db=growthConnect($instance['source']);
    try {
        $stage='source_snapshot';$db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $db->query("SET SESSION optimizer_switch='derived_merge=off,split_materialized=off'");
        $db->query('SET SESSION max_statement_time='.($instance['lifecycle_timeout_seconds']??20));
        $db->begin_transaction(MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
        $meta=growthOne($db,"SELECT UNIX_TIMESTAMP() cutoff,TIMESTAMPDIFF(MICROSECOND,'1970-01-01 00:00:00',UTC_TIMESTAMP(6)) cutoff_us,@@session.time_zone session_time_zone,VERSION() server_version");
        $cutoff=growthUInt($meta['cutoff']);$stage='compile_customers';
        $root=realpath($instance['native_root']);if ($root===false) throw new RuntimeException('native_source_unavailable');
        $bundle=growthBundle('generate_lifecycle_review_sql.php',$root,$cutoff,$command==='customer'?'customer_detail':'customers');$queries=$bundle['queries'];
        if (array_keys($queries)!==['customer_profiles',...GROWTH_CUSTOMER_SECTIONS]||substr_count($queries['customer_profiles'],'/*CUSTOMER_WHERE*/')!==1||substr_count($queries['customer_profiles'],'/*CUSTOMER_ORDER*/')!==1)
            throw new RuntimeException('customer_query_contract_mismatch');
        $bundles=[$bundle];
        $used=['customer_profiles'=>$queries['customer_profiles']];
        $detail=$command==='customer';$section=$detail?$options['section']:null;
        if ($detail) {
            $used['customer_identity']=GROWTH_CUSTOMER_IDENTITY_QUERY;
            if ($section!=='profile') $used[$section]=$queries[$section];
        }
        $evidenceQuery=null;$rewardSupport=null;$evidenceEnabled=$nativeDetail&&$detail&&in_array($section,['orders','payments','operations'],true);
        if ($evidenceEnabled) {
            $stage='compile_native_customer_evidence';
            require_once __DIR__.'/native_commercial_evidence.php';
            require_once __DIR__.'/../scripts/native_query_bundle.php';
            growthNativeEvidenceLoad();
            $evidenceQuery=growthNativeEvidencePageQuery($section);
            if ($evidenceQuery!==null) $used['native_evidence']=$evidenceQuery;
            if ($section==='operations') {
                require_once __DIR__.'/native_reward_evidence.php';
                $rewardSupport=growthNativeRewardLoad($db);
                if ($rewardSupport==='supported') $used['native_rewards']=growthNativeRewardQuery();
            }
            $bundles[]=['native_files'=>growthNativeIncludedFiles()];
        }
        $native=growthNativeIdentity($bundles,$root);
        $stage='source_schema';$schema=growthSchemaIdentity($db,$used);
        $stage='customer_inventory';$inventory=array_map('growthUInt',growthOne($db,'SELECT COUNT(*) users,COUNT(DISTINCT userid) distinct_users FROM users'));
        if ($inventory['users']!==$inventory['distinct_users']) throw new RuntimeException('source_duplicate_customer_identity');
        $stage='customer_profiles';$privateUid=null;
        if ($detail) {
            $query=str_replace(['/*CUSTOMER_WHERE*/','/*CUSTOMER_ORDER*/'],['','u.id'],$queries['customer_profiles']);
            $rowId=growthCustomerRowId($db,$options['customer_id']);$rows=[];
            if ($rowId!==null) {
                $stmt=growthStatement($db,$query,'i',[$rowId]);
                try {$rows=$stmt->get_result()->fetch_all(MYSQLI_ASSOC);}finally{$stmt->close();}
                if (count($rows)!==1 || growthCustomerId($rows[0]['uid'])!==$options['customer_id'])
                    throw new RuntimeException('customer_identity_mismatch');
            }
            $profile=$rows?growthCustomerProfile($rows[0],$cutoff):null;
            if ($rows) $privateUid=growthCustomerId($rows[0]['uid']);
            $data=['found'=>$profile!==null,'customer'=>$profile,'available_sections'=>GROWTH_CUSTOMER_SECTIONS];
            if ($profile!==null&&$section!=='profile') {
                if ($privateUid===null) {
                    $data['page']=null;$data['section_status']='identity_unknown';
                } else {
                    $stage='customer_'.$section;$data['page']=growthCustomerPage($db,$queries[$section],$rowId,$options);
                    $data['section_status']='observed_retained';
                    if ($evidenceEnabled) {
                        $stage='customer_native_evidence';
                        growthNativeEvidencePage($db,$section,$evidenceQuery,$privateUid,growthUInt($meta['cutoff_us']),$data['page']['rows']);
                        $data['native_evidence_support']=$evidenceQuery===null?'unsupported':'supported';
                        if ($rewardSupport!==null) {
                            $data['native_reward_support']=$rewardSupport;
                            $rewards=growthNativeRewardPage($db,array_column($data['page']['rows'],'operation_id'),$rewardSupport,growthUInt($meta['cutoff_us']));
                            foreach ($data['page']['rows'] as &$row)
                                $row=array_replace($row,$rewards[$row['operation_id']]);
                            unset($row);
                        }
                    }
                }
            }
        } else {
            $sort=GROWTH_CUSTOMER_SORTS[$options['sort']].' '.strtoupper($options['direction']);
            if ($options['sort']!=='customer_id') $sort.=',u.userid ASC';
            $query=str_replace(['/*CUSTOMER_WHERE*/','/*CUSTOMER_ORDER*/'],['',$sort],$queries['customer_profiles']);
            $n=0;$matched=0;$items=[];$rows=$db->query($query,MYSQLI_USE_RESULT);
            try {while ($r=$rows->fetch_assoc()) {
                ++$n;$p=growthCustomerProfile($r,$cutoff);
                if (!growthCustomerMatches($p,$options['filters'])) continue;
                ++$matched;
                if ($selection!==null) {
                    if ($p['customer_id']===null) ++$selection['unknown'];
                    else $selection['ids'][]=$p['customer_id'];
                }
                if ($selection===null && $matched>$options['offset']&&count($items)<$options['limit']) $items[]=$p;
            }}finally{$rows->free();}
            if ($n!==$inventory['users']) throw new RuntimeException('customer_inventory_mismatch');
            $end=$options['offset']<$matched?growthAdd($options['offset'],count($items)):$matched;
            $data=['matched'=>$matched,'page'=>['limit'=>$options['limit'],'offset'=>$options['offset'],'returned'=>count($items),
                'next_offset'=>$selection===null&&$end<$matched?$end:null,'rows'=>$items]];
        }
        $stage='source_reconcile';
        if ($native!==growthNativeIdentity($bundles,$root)) throw new RuntimeException('native_source_changed_during_refresh');
        if ($evidenceEnabled) {
            // Include any Native-owned lazy dependencies actually used by
            // the proof evaluator while preserving all initial identities.
            $bundles[]=['native_files'=>growthNativeIncludedFiles()];
            $native=growthNativeIdentity($bundles,$root);
        }
        if ($schema!==growthSchemaIdentity($db,$used)) throw new RuntimeException('source_schema_changed_during_refresh');
        $db->commit();
        return ['private_uid'=>$privateUid,'result'=>['source_cutoff'=>$cutoff,'source'=>['source_id'=>growthSourceId($instance),
            'native'=>$native,'schema'=>$schema,'query_sha256'=>hash('sha256',growthJson($used)),
            'server_version'=>$meta['server_version'],'session_time_zone'=>$meta['session_time_zone'],
            'native_reference'=>'customers_dependency_set_not_lifecycle_reference'],'inventory'=>$inventory]+$data];
    } catch(Throwable $e) {try{$db->rollback();}catch(Throwable){}throw $e;}
    finally{$db->close();}
}

function growthCustomerPeers(array $config,string $selected,?int $uid): array {
    $out=[];$complete=$uid!==null&&!growthScopeRestricted($config);
    foreach (growthVisibleInstances($config) as $key=>$i) {
        $key=(string)$key;if ($key===$selected) continue;
        if ($uid===null) {$out[$key]=['status'=>'identity_unknown'];continue;}
        $db=null;$stage='peer_config';
        try {
            growthValidateInstance($key,$i,$config['analytics']);$stage='peer_connect';$db=growthConnect($i['source']);
            $stage='peer_snapshot';$db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
            $db->query('SET SESSION max_statement_time='.($i['lifecycle_timeout_seconds']??20));
            $db->begin_transaction(MYSQLI_TRANS_START_READ_ONLY|MYSQLI_TRANS_START_WITH_CONSISTENT_SNAPSHOT);
            $query='SELECT id customer_id FROM users WHERE userid=? ORDER BY id';
            $schema=growthSchemaIdentity($db,[$query]);
            $cutoff=growthUInt(growthOne($db,'SELECT UNIX_TIMESTAMP() cutoff')['cutoff']);
            $stmt=growthStatement($db,$query,'i',[$uid]);
            try{$rows=$stmt->get_result()->fetch_all(MYSQLI_ASSOC);}finally{$stmt->close();}
            if (count($rows)>1) throw new RuntimeException('source_duplicate_customer_identity');
            if ($schema!==growthSchemaIdentity($db,[$query])) throw new RuntimeException('source_schema_changed_during_refresh');
            $db->commit();$out[$key]=['status'=>$rows?'matched':'not_found','source_cutoff'=>$cutoff,'source_id'=>growthSourceId($i),
                'schema_sha256'=>$schema['sha256'],'customer_id'=>$rows?$uid:null];
        } catch(Throwable $e) {$complete=false;$out[$key]=['status'=>'unavailable','error'=>growthError($e,$stage)];if($db!==null)try{$db->rollback();}catch(Throwable){}}
        finally{if($db!==null)$db->close();}
    }
    return ['coverage_complete'=>$complete,'instances'=>(object)$out,'method'=>'exact_source_uid_not_deduplicated_person'];
}

function growthCustomerRun(array $config,string $command,?string $selected,mixed $raw): array {
    $options=growthCustomerInput($command,$raw);$detail=$command==='customer';
    if ($detail&&$selected===null) throw new RuntimeException('customer_instance_required');
    $ok=true;$results=[];$peer=null;
    foreach (growthVisibleInstances($config) as $key=>$instance) {
        $key=(string)$key;if ($selected!==null&&$selected!==$key) continue;
        $base=['instance'=>$key,'name'=>is_array($instance)&&is_string($instance['name']??null)?$instance['name']:$key];$stage='instance_config';
        try {
            growthValidateInstance($key,$instance,$config['analytics']);
            if ($detail&&in_array($options['section'],['orders','payments','operations'],true)) {
                // Reuse the isolated Native reader transport for proof
                // evaluation; no global Native functions in the parent.
                $source=growthPurchaseChild($instance,['customer_id'=>$options['customer_id'],'customer_detail'=>$options]);
                if (isset($source['error'])) {$ok=false;$results[$key]=$base+$source;continue;}
                $results[$key]=$base+$source;
                if ($source['found']) $peer=growthCustomerPeers($config,$key,$source['customer']['customer_id']);
            } else {
                $source=growthCustomerSource($instance,$stage,$command,$options);$results[$key]=$base+$source['result'];
                if ($detail&&$source['result']['found']) $peer=growthCustomerPeers($config,$key,$source['private_uid']);
            }
        }catch(Throwable $e){$ok=false;$results[$key]=$base+['error'=>growthError($e,$stage)];}
    }
    return ['format_version'=>GROWTH_FORMAT,'command'=>$command,'ok'=>$ok,'query'=>$options,'instances'=>(object)$results,
        'peer_identity'=>$peer,'limitations'=>['current_independent_source_snapshots','retained_history_not_complete_lifetime',
            'current_catalogue_not_historical_plan','recorded_units_not_actual_consumption','local_order_not_live_provider_entitlement',
            'positive_retained_service_net_not_cash_profit_or_ltv','payment_stage_not_paid_proof','wallet_entries_not_additional_service_revenue',
            'retained_campaign_rows_not_complete_exposure_history','ack_not_read_and_attribution_not_incrementality',
            'page_offsets_apply_to_each_live_snapshot_not_frozen_selection','customer_id_is_native_telegram_numeric_id','exact_uid_match_not_person_deduplication','not_send_list']];
}
