<?php
declare(strict_types=1);

// Detail rows use exactly the native positive-sales predicate and amount
// from the shared compiler. Additional facts do not redefine a sale.
require_once 'src/Plans/Units.php';
require_once 'src/Finance/ReceiptMethods.php';

function growthCustomerEventQuery(array $s,string $source,string $route,string $auto,bool $allOwners=false,bool $purchase=false,?array $projection=null): string {
    $legacy=$source==='historical';
    $volumeScale=achbotUnitScale('volume');$dayScale=achbotUnitScale('days');
    $volume=$legacy?"IF(p.volume>0,CAST(p.volume AS UNSIGNED)*$volumeScale,NULL)":'NULL';
    $days=$legacy?"IF(p.day>0,CAST(p.day AS UNSIGNED)*$dayScale,NULL)":'NULL';
    $legacyQty=$legacy?'GREATEST(p.agent_count,1)':'NULL';
    $id=$legacy?'p.id':'o.id';$pay=$source==='automatic'?'NULL':'p.id';$op=$legacy?'NULL':'o.id';
    $owner=$legacy?'NULL':'IF(o.user_row_id=sel.customer_id,1,0)';
    $gross=$legacy?'NULL':'o.price_toman';$refund=$legacy?'NULL':'COALESCE(r.delta_toman,0)';
    $source=match($source) {'historical'=>'legacy','checkout'=>'checkout','automatic'=>'automatic_renewal'};
    // The retained quote and binding fields are private runtime inputs, not
    // exported facts. Validate them with PHP's strict JSON semantics, as the
    // native read-side does; SQL JSON coercion/duplicate keys are not proof.
    $payload=$legacy?'NULL':'o.quote_payload';$digest=$legacy?'NULL':'o.quote_sha256';
    $kind=$legacy?'NULL':'o.kind';$order=$legacy?'NULL':'o.subject_order_id';
    $cancelled=$legacy?'NULL':'o.cancelled_count';$projectionField='';
    if ($projection!==null) {
        // Plan contains only validated integers and booleans. Retain every
        // core fact and compute the heavy projection at the native relation.
        // Do not filter away source-wide coverage or sequence predecessors.
        $condition=$projection['details']?
            '('.$s['date'].')>='.$projection['start'].' AND ('.$s['date'].')<'.$projection['end_exclusive']:'0';
        if ($projection['details']&&isset($projection['compare_to'])) {
            $prior=$projection['compare_to'];
            $condition='(('.$condition.') OR (('.$s['date'].')>='.$prior['start'].' AND ('.$s['date'].')<'.$prior['end_exclusive'].'))';
        }
        if ($projection['customer_id']!==null) $condition.=' AND ('.$s['owner'].')='.$projection['customer_id'];
        $projectionField=",CASE WHEN $condition THEN 1 ELSE 0 END _analytics_detail";
        if (!$legacy) {
            $payload="CASE WHEN $condition THEN $payload ELSE NULL END";
            $digest="CASE WHEN $condition THEN $digest ELSE NULL END";
        }
    }
    $join=$allOwners?' LEFT JOIN selected sel':' JOIN selected sel';
    $registration=$purchase?',sel.registered_at _registered_at':'';
    return 'SELECT '.$s['owner'].' uid,'.$s['date'].' ts,'.$s['amount'].' net_toman,'.$route.' route,'.$auto.' auto,' .
        $s['plan'].' plan_id,'.$s['server'].' server_id,'."'$source' source_kind,$id event_id,$pay pay_row_id,$op operation_id,".
        "$owner current_owner_matches,sel.customer_id _current_customer_id,$gross gross_toman,$refund refund_toman,$legacyQty legacy_invoice_quantity,".
        "$cancelled cancelled_count,$volume recorded_volume_bytes,$days recorded_duration_seconds,".
        "$payload _quote_payload,$digest _quote_sha256,$kind _quote_kind,$order _quote_order_id".$registration.$projectionField.
        ' FROM '.$s['from'].$join.' ON sel.uid='.$s['owner'].' WHERE ('.$s['predicate'].') AND ('.$s['amount'].')>0';
}

// Reuse the same retained positive event rows for P10, preserving
// orphaned retained sale evidence in portfolio scope. The exact customer
// scope instead joins the selected current internal identity.
function growthPurchasedQueries(string $details,array $uncertain,bool $customer,int $now,bool $sequence=false,bool $projected=false): array {
    $selected='WITH selected AS (SELECT id customer_id,userid uid,'.growthRegistrationSql($now,'date').' registered_at FROM users'.($customer?' WHERE id=?':'').')';
    $v=achbotUnitScale('volume');$d=achbotUnitScale('days');
    $vp=bin2hex(achbotUnitPrefix('volume'));$dp=bin2hex(achbotUnitPrefix('days'));
    $projectionField=$projected?',e._analytics_detail':'';
    $order=$sequence?'e.uid,e.ts DESC,e.source_kind,e.event_id DESC':'e.ts DESC,e.source_kind,e.event_id DESC';
    $events=$selected.", events AS ($details)\n".<<<SQL
SELECT e.uid,e.ts,CASE WHEN e.route='renew' AND e.auto=1 THEN 'auto' ELSE e.route END route,e.source_kind,e.event_id,e.pay_row_id,e.operation_id,e.current_owner_matches,
 e.server_id,e.plan_id,e.legacy_invoice_quantity,e.cancelled_count,e.gross_toman,e.refund_toman,e.net_toman,
 e._quote_payload,e._quote_sha256,e._quote_kind,e._quote_order_id,
 $v _volume_scale,$d _day_scale,X'$vp' _volume_prefix,X'$dp' _day_prefix,
 e.recorded_volume_bytes,e.recorded_duration_seconds,e._current_customer_id current_customer_id,e._registered_at registered_at$projectionField
FROM events e
WHERE e.route<>'other'
ORDER BY $order
SQL;
    $coverage=$selected."\n".implode("\nUNION ALL\n",$uncertain);
    return ['purchased_events'=>$events,'purchased_uncertainty'=>$coverage];
}

function growthCustomerQueries(string $prefix,string $details,int $now,array $sources): array {
    // Match planning's subscription count/span and recency definitions;
    // reuse its PHP classifiers in the consumer rather than adding SQL CASEs.
    $profiles=$prefix.<<<SQL
,
subprofile AS (
 SELECT uid,amount,plan_id,server_id,COUNT(*) OVER(PARTITION BY uid) subscription_count,
 MIN(ts) OVER(PARTITION BY uid) first_sub,MAX(ts) OVER(PARTITION BY uid) last_sub,
 ROW_NUMBER() OVER(PARTITION BY uid ORDER BY ts DESC,amount DESC,server_id DESC,plan_id DESC) rn
 FROM events WHERE route IN ('buy','renew','auto') AND ts>0 AND ts<=$now
)
SELECT u.id customer_id,u.userid uid,c.cohort,c.registered,c.positive_events,c.buys,c.renews,c.volumes,c.times,
 c.spend,c.spend90,c.last_paid,c.last_buy,c.last_auto,c.unknown_event_dates,c.unknown_sales,c.unresolved,
 c.paid_orders,c.proxy_orders,c.trial_orders,c.unknown_orders,c.paid_expiring7,c.paid_expiring7_auto,
 c.wallet,c.valid_orders,c.any_future_order,c.stored_expired,c.last_expiry,c.expiring7,c.expiring7_auto,c.auto_on,
 c.latest_projected,c.unknown_duration,c.enabled,c.blocked,c.banned,c.admin,c.agent,c.trial_marker,c.trial_delivered,c.trial_offer_delivered,c.abandoned30,
 CASE WHEN u.marketing_consent=1 THEN 'explicit_on' WHEN u.marketing_reenabled_by IS NOT NULL THEN 'staff_restored'
 WHEN u.marketing_consent=0 THEN 'off' ELSE 'default_on' END marketing_preference,
 COALESCE(s.subscription_count,0) subscription_count,COALESCE(s.first_sub,0) first_sub,
 COALESCE(s.last_sub,0) last_sub,COALESCE(s.amount,0) last_amount,s.plan_id last_plan_id,s.server_id last_server_id
FROM classed c JOIN users u ON u.userid=c.uid LEFT JOIN subprofile s ON s.uid=c.uid AND s.rn=1
/*CUSTOMER_WHERE*/ ORDER BY /*CUSTOMER_ORDER*/
SQL;
    $selected='WITH selected AS (SELECT id customer_id,userid uid FROM users WHERE id=?)';
    // Read the encoding contract from the same native compiler dependency;
    // quote JSON never crosses the compiler process or the public result.
    $volumeScale=achbotUnitScale('volume');$dayScale=achbotUnitScale('days');
    $volumePrefix=bin2hex(achbotUnitPrefix('volume'));$dayPrefix=bin2hex(achbotUnitPrefix('days'));
    $history=$selected.", events AS ($details)\n".<<<SQL
SELECT IF(e.ts>0,e.ts,NULL) request_at,CASE WHEN e.ts IS NULL OR e.ts<=0 THEN 'unknown_date' ELSE 'observed_date' END date_status,
 CASE WHEN e.route='renew' AND e.auto=1 THEN 'auto' ELSE e.route END route,
 e.source_kind,e.event_id,e.pay_row_id,e.operation_id,e.current_owner_matches,e.server_id,e.plan_id,e.legacy_invoice_quantity,e.cancelled_count,e.gross_toman,e.refund_toman,e.net_toman,
 e._quote_payload,e._quote_sha256,e._quote_kind,e._quote_order_id,
 $volumeScale _volume_scale,$dayScale _day_scale,X'$volumePrefix' _volume_prefix,X'$dayPrefix' _day_prefix,
 e.recorded_volume_bytes,e.recorded_duration_seconds,
 CASE WHEN e.source_kind='legacy' THEN 'retained_invoice' ELSE 'retained_quote' END recorded_units_source,
 si.title current_server_title,sp.title current_plan_title,sp.volume_bytes current_catalogue_volume_bytes,
 sp.duration_seconds current_catalogue_duration_seconds
FROM events e LEFT JOIN server_plans sp ON sp.id=e.plan_id AND sp.server_id=e.server_id
LEFT JOIN server_info si ON si.id=e.server_id
WHERE e.route<>'other' AND (e.ts IS NULL OR e.ts<=$now)
ORDER BY e.ts DESC,e.source_kind,e.event_id DESC
SQL;
    $coverage=growthOrderCoverageSql($sources,$now,' JOIN selected cs ON cs.uid=ob.userid',true);
    $orders=$selected.<<<SQL
, order_coverage AS ($coverage)

SELECT o.id order_id,oc.coverage_type,o.server_id,o.fileid plan_id,o.expire_date,o.status local_status,CASE WHEN BINARY o.autoRenew IN ('on','off') THEN o.autoRenew ELSE 'other' END auto_renew,o.amount stored_amount_toman,
 IF(o.status=1 AND (o.expire_date=0 OR o.expire_date>$now),1,0) locally_valid,
 CASE WHEN o.date REGEXP '^[1-9][0-9]{0,18}$' AND CAST(o.date AS UNSIGNED)<=$now THEN CAST(o.date AS UNSIGNED) ELSE NULL END stored_created_epoch,
 si.title current_server_title,sp.title current_plan_title,sp.volume_bytes current_catalogue_volume_bytes,sp.duration_seconds current_catalogue_duration_seconds
FROM orders_list o JOIN order_coverage oc ON oc.id=o.id
LEFT JOIN server_plans sp ON sp.id=o.fileid AND sp.server_id=o.server_id LEFT JOIN server_info si ON si.id=o.server_id
ORDER BY o.id DESC
SQL;
    $providerCase=growthOperationalProviderSql();
    $invoiceStage=growthOperationalStageSql('p.state',GROWTH_OPERATIONAL_INVOICE_STATES);
    $attemptStage=growthOperationalStageSql('a.stage',GROWTH_OPERATIONAL_PAYMENT_STAGES,true);
    $paymentObservation=growthPaymentObservationSql();
    $route=growthOperationalInvoiceRouteSql();
    $payments=$selected.<<<SQL

SELECT p.id pay_row_id,p.request_date,p.price requested_toman,p.server_id,p.plan_id,p.checkout_operation_id operation_id,
 $route purpose,$invoiceStage invoice_state,
 a.id attempt_id,IF(a.id IS NULL,NULL,$providerCase) payment_method,
 $attemptStage attempt_stage,$paymentObservation payment_observation,
 IF(a.id IS NULL,NULL,a.wallet_credit_entry_id IS NOT NULL) wallet_credit_reference_present,
 IF(a.id IS NULL,NULL,a.service_operation_id IS NOT NULL) service_operation_reference_present
FROM pays p JOIN selected s ON s.uid=p.user_id LEFT JOIN payment_attempts a ON a.pay_row_id=p.id
ORDER BY p.request_date DESC,p.id DESC
SQL;
    $operationFrom=$sources['automatic']['from'];
    $operations=$selected.<<<SQL

SELECT o.id operation_id,o.kind,CASE WHEN BINARY o.command_kind IN ('checkout','automatic_renewal','automatic_renewal_refusal') THEN o.command_kind ELSE 'other' END origin,
 CASE WHEN BINARY o.stage IN ('awaiting_funds','funded','prepared','dispatching','applied','completed','cancelled') THEN o.stage ELSE 'other' END stage,
 o.target_server_id server_id,o.subject_order_id order_id,o.price_toman quoted_toman,
 o.created_at,o.updated_at,o.debit_entry_id IS NOT NULL debit_reference_present,o.refund_entry_id IS NOT NULL refund_reference_present,
 IF(o.failure_code IS NOT NULL AND o.failure_code<>'',1,0) failure_present,
 d.delta_toman debit_delta_toman,r.delta_toman refund_delta_toman,
 CASE WHEN o.price_toman=0 AND o.debit_entry_id IS NULL THEN 'zero_quote' WHEN d.id IS NOT NULL THEN 'matched_debit' WHEN o.debit_entry_id IS NULL THEN 'no_debit_reference' ELSE 'unverified_debit' END debit_evidence,
 CASE WHEN o.refund_entry_id IS NULL THEN 'no_refund_reference' WHEN r.id IS NOT NULL THEN 'matched_refund' ELSE 'unverified_refund' END refund_evidence
FROM $operationFrom JOIN selected s ON s.customer_id=o.user_row_id AND s.uid=o.userid
ORDER BY o.id DESC
SQL;
    $campaigns=$selected.<<<SQL
,
exposure AS (
 SELECT b.broadcast_id,s.customer_id,s.uid FROM broadcast_recipients b JOIN selected s ON s.customer_id=b.user_row_id AND s.uid=b.userid
 UNION
 SELECT e.broadcast_id,s.customer_id,s.uid FROM broadcast_ad_entries e JOIN selected s ON s.customer_id=e.user_row_id AND s.uid=e.userid
)
SELECT x.broadcast_id,j.automation_id,j.occurrence_at,j.delivery_purpose,CASE WHEN b.broadcast_id IS NULL THEN NULL WHEN BINARY b.delivery_state IN ('pending','sending','deferred','acknowledged','rejected','unknown','skipped','cancelled') THEN b.delivery_state ELSE 'other' END delivery_state,b.attempted_at,b.resolved_at,b.error_code,
 e.ack_at,e.last_touch_at,e.track_until,
 (SELECT COUNT(*) FROM broadcast_ad_attributions a JOIN service_operations o ON o.id=a.service_operation_id AND o.user_row_id=x.customer_id AND o.userid=x.uid WHERE a.broadcast_id=x.broadcast_id AND a.user_row_id=x.customer_id) retained_attributed_operation_count
FROM exposure x JOIN send_list j ON j.id=x.broadcast_id
LEFT JOIN broadcast_recipients b ON b.broadcast_id=x.broadcast_id AND b.user_row_id=x.customer_id AND b.userid=x.uid
LEFT JOIN broadcast_ad_entries e ON e.broadcast_id=x.broadcast_id AND e.user_row_id=x.customer_id AND e.userid=x.uid
ORDER BY x.broadcast_id DESC
SQL;
    $attributions=$selected.<<<SQL

SELECT a.broadcast_id,a.service_operation_id operation_id,a.touch_at,a.admitted_at,
 CASE WHEN BINARY o.stage IN ('awaiting_funds','funded','prepared','dispatching','applied','completed','cancelled') THEN o.stage ELSE 'other' END operation_stage
FROM broadcast_ad_attributions a JOIN selected s ON s.customer_id=a.user_row_id
JOIN broadcast_ad_entries e ON e.broadcast_id=a.broadcast_id AND e.user_row_id=s.customer_id AND e.userid=s.uid
JOIN service_operations o ON o.id=a.service_operation_id AND o.user_row_id=s.customer_id AND o.userid=s.uid
ORDER BY a.admitted_at DESC,a.service_operation_id DESC
SQL;
    $wallet=$selected.<<<SQL

SELECT w.id entry_id,CASE WHEN BINARY w.source_kind REGEXP '^[a-z][a-z0-9_]{0,31}$' THEN w.source_kind ELSE 'other' END source_kind,
 w.delta_toman,w.balance_before,w.balance_after,w.created_at
FROM wallet_entries w JOIN selected s ON s.customer_id=w.user_row_id AND s.uid=w.userid ORDER BY w.id DESC
SQL;
    $promotions=$selected.<<<SQL

SELECT r.id redemption_id,r.discount_id rule_id,r.service_operation_id operation_id,r.wallet_pay_id,r.state,r.held_at,r.consumed_at,r.released_at,r.restored_at
FROM discount_redemptions r JOIN selected s ON s.uid=r.userid
LEFT JOIN service_operations o ON o.id=r.service_operation_id
WHERE (o.user_row_id=s.customer_id AND o.userid=s.uid) OR (r.service_operation_id IS NULL AND r.wallet_owner_row_id=s.customer_id)
ORDER BY r.id DESC
SQL;
    return ['customer_profiles'=>$profiles,'history'=>$history,'orders'=>$orders,'payments'=>$payments,'operations'=>$operations,
        'campaigns'=>$campaigns,'attributions'=>$attributions,'wallet'=>$wallet,'promotions'=>$promotions];
}
