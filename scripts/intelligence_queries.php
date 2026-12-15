<?php
declare(strict_types=1);

// Reuse the same retained positive service-sale relation as lifecycle and
// planning. No alternative receipt/wallet arithmetic or provider queries.
function growthIntelligenceQueries(string $events,array $uncertain,int $now,array $repeatDays): array {
    require_once __DIR__.'/../src/operational_facts.php';
    $providerCase=growthOperationalProviderSql();
    $serviceStage=growthOperationalStageSql('o.stage',GROWTH_OPERATIONAL_SERVICE_STAGES);
    $paymentStage=growthOperationalStageSql('a.stage',GROWTH_OPERATIONAL_PAYMENT_STAGES);
    $purpose=growthOperationalInvoiceRouteSql();
    $age=static fn(string $ts)=>"CASE WHEN $ts IS NULL OR $ts<=0 OR $ts>$now THEN 'unknown' WHEN $ts>$now-3*86400 THEN '0-2' WHEN $ts>$now-8*86400 THEN '3-7' WHEN $ts>$now-31*86400 THEN '8-30' ELSE '31+' END";
    $uncertainSql=implode("\nUNION ALL\n",$uncertain);
    // Annotate each retained event with the first valid BUY of its owner.
    // MariaDB can otherwise materialize the same events CTE three times
    // for sales and buy_follow. Keep the original half-open value windows,
    // including same-time events, without subtracting invalid/earlier dates.
    $valueSums=implode(",\n ",array_map(static fn($d)=>"SUM(CASE WHEN ts>=first_buy AND ts<=$now THEN IF(ts-first_buy<".($d*86400).",amount,0) ELSE 0 END) value$d",$repeatDays));
    $valueColumns=implode(', ',array_map(static fn($d)=>"COALESCE(s.value$d,0) value$d",$repeatDays));
    $journey=<<<SQL
WITH events AS ($events),
uncertain_sales AS ($uncertainSql),
account_base AS (
 SELECT id,userid uid,IF(COALESCE(isAdmin,0)<>0 OR COALESCE(is_agent,0)=1,1,0) staff,
 CASE WHEN date REGEXP '^[1-9][0-9]*$' AND CAST(date AS UNSIGNED)<=$now THEN CAST(date AS UNSIGNED) ELSE 0 END registered
 FROM users
),
sale_rows AS (
 SELECT uid,ts,route,amount,
 MIN(IF(route='buy' AND ts>0 AND ts<=$now,ts,NULL)) OVER (PARTITION BY uid) first_buy
 FROM events WHERE route<>'other'
),
sales AS (
 SELECT uid,MIN(IF(ts>0 AND ts<=$now,ts,NULL)) first_service,
 MAX(first_buy) first_buy,
 SUM(ts IS NULL OR ts<=0 OR ts>$now) invalid_dates,
 MIN(IF(route IN ('buy','renew','auto') AND ts>first_buy AND ts<=$now,ts,NULL)) next_sub,
 $valueSums
 FROM sale_rows GROUP BY uid
),
uncertain_by_user AS (
 SELECT uid,COUNT(*) n FROM uncertain_sales GROUP BY uid
),
buy_requests AS (
 SELECT b.uid,MIN(p.request_date) first_request FROM account_base b JOIN pays p ON p.user_id=b.uid
 WHERE b.registered>0 AND p.type='BUY_SUB' AND p.price>0 AND p.request_date BETWEEN b.registered AND $now
 GROUP BY b.uid
),
buy_admissions AS (
 SELECT b.uid,MIN(FLOOR(UNIX_TIMESTAMP(o.created_at))) first_admission FROM account_base b
 JOIN service_operations o ON o.userid=b.uid AND o.user_row_id=b.id
 WHERE b.registered>0 AND o.command_kind='checkout' AND o.kind='BUY' AND o.price_toman>0
 AND FLOOR(UNIX_TIMESTAMP(o.created_at)) BETWEEN b.registered AND $now GROUP BY b.uid
)
SELECT b.staff,b.registered,COALESCE(s.first_service,0) first_service,COALESCE(s.first_buy,0) first_buy,
 COALESCE(s.invalid_dates,0) invalid_dates,COALESCE(u.n,0) unknown_sales,
 COALESCE(r.first_request,0) first_request,COALESCE(a.first_admission,0) first_admission,
 COALESCE(s.next_sub,0) next_sub,$valueColumns
FROM account_base b LEFT JOIN sales s ON s.uid=b.uid LEFT JOIN uncertain_by_user u ON u.uid=b.uid
 LEFT JOIN buy_requests r ON r.uid=b.uid
 LEFT JOIN buy_admissions a ON a.uid=b.uid
SQL;
    // Use arithmetic UTC conversion rather than the session time zone.
    // Keep invalid/future timestamps separate from dated trends.
    // The existing auto flag identifies marked historical renewals as well
    // as native automatic operations. Only this reporting dimension changes.
    $monthly=<<<SQL
WITH events AS ($events),
dated AS (
 SELECT uid,CASE WHEN route='renew' AND auto=1 THEN 'auto' ELSE route END route,amount,
 CASE WHEN ts IS NULL OR ts<=0 THEN 'unknown_date'
 WHEN ts>$now THEN 'future_date' ELSE DATE_FORMAT(TIMESTAMPADD(SECOND,ts,'1970-01-01 00:00:00'),'%Y-%m') END period
 FROM events WHERE route<>'other'
)
SELECT period,route,COUNT(*) operations,COUNT(DISTINCT uid) distinct_owner_ids,SUM(amount) retained_positive_net
 FROM dated GROUP BY period,route ORDER BY period,route
SQL;
    // Exact byte matching also rejects padding under native PAD SPACE
    // collations. Never return a noncanonical persisted stage label.
    $opAge=$age('FLOOR(UNIX_TIMESTAMP(o.created_at))');
    $service=<<<SQL
SELECT CASE WHEN o.command_kind='checkout' THEN 'checkout' ELSE 'automatic_renewal' END origin,
 o.kind,$serviceStage stage,
 $opAge age_band,COUNT(*) operations,
 SUM(IF(u.id IS NULL,0,1)) current_owner_matches,SUM(o.debit_entry_id IS NOT NULL) debit_reference_rows,
 SUM(o.refund_entry_id IS NOT NULL) refund_reference_rows,
 SUM(o.failure_code IS NOT NULL AND o.failure_code<>'') failure_code_present
FROM service_operations o LEFT JOIN users u ON u.id=o.user_row_id AND u.userid=o.userid
WHERE o.command_kind IN ('checkout','automatic_renewal')
GROUP BY 1,2,3,4 ORDER BY 1,2,3,4
SQL;
    $attemptAge=$age('FLOOR(UNIX_TIMESTAMP(a.created_at))');
    $payments=<<<SQL
SELECT $providerCase provider,
 $paymentStage stage,
 $purpose purpose,
 $attemptAge age_band,COUNT(*) attempts,SUM(a.wallet_credit_entry_id IS NOT NULL) wallet_credit_reference_rows,
 SUM(a.service_operation_id IS NOT NULL) service_operation_reference_rows
FROM payment_attempts a JOIN pays p ON p.id=a.pay_row_id
GROUP BY 1,2,3,4 ORDER BY 1,2,3,4
SQL;
    return ['journey_rows'=>$journey,'sales_monthly'=>$monthly,'service_stages'=>$service,'payment_stages'=>$payments];
}


// A private per-assigned-account aggregate, never a customer export. The
// caller replaces the single static row marker with bound integer slots.
// Reuse the exact native event relation; dates use its request/admission
// convention and current refund corrections, not reconstructed ledgers.
function growthCampaignValueQuery(string $events,array $uncertain,int $now): string {
    $unknown=implode("\nUNION ALL\n",$uncertain);
    $routeCase="CASE WHEN e.route='renew' AND e.auto=1 THEN 'auto' ELSE e.route END";
    $invalid=static fn($ts)=>"($ts IS NULL OR $ts<=0 OR $ts>$now)";
    $inWindow=static fn($ts)=>"($ts>=b.start_epoch AND $ts<b.end_epoch AND $ts<=$now)";
    $eventBad=$invalid('e.ts');$eventWindow=$inWindow('e.ts');
    $unknownBad=$invalid('s.ts');$unknownWindow=$inWindow('s.ts');
    $routeSums=[];$routeColumns=[];
    foreach (['buy','renew','auto','volume','time'] as $route) {
        $routeSums[]="SUM(IF(dated=1 AND route='$route',1,0)) {$route}_ops";
        $routeSums[]="SUM(IF(dated=1 AND route='$route',amount,0)) {$route}_net";
        $routeColumns[]="COALESCE(s.{$route}_ops,0) {$route}_ops";
        $routeColumns[]="COALESCE(s.{$route}_net,0) {$route}_net";
    }
    $sums=implode(', ',$routeSums);$columns=implode(', ',$routeColumns);
    return <<<SQL
WITH assigned AS (/*ASSIGNED_ROWS*/),
bounds AS (SELECT CAST(? AS SIGNED) start_epoch,CAST(? AS SIGNED) end_epoch),
events AS ($events),
uncertain AS ($unknown),
relevant AS (
 SELECT e.uid,e.ts,e.amount,$routeCase route,IF($eventBad,0,1) dated
 FROM events e CROSS JOIN bounds b
 WHERE e.route<>'other' AND b.end_epoch>b.start_epoch AND ($eventBad OR $eventWindow)
),
sale_totals AS (
 SELECT uid,SUM(dated=0) invalid_date_events,
 COALESCE(MIN(IF(dated=1 AND route IN ('buy','renew','auto'),ts,NULL)),0) first_sub,
 COALESCE(MAX(IF(dated=1 AND route IN ('buy','renew','auto'),ts,NULL)),0) last_sub,
 $sums FROM relevant GROUP BY uid
),
unknown_totals AS (
 SELECT s.uid,COUNT(*) n FROM uncertain s CROSS JOIN bounds b
 WHERE b.end_epoch>b.start_epoch AND ($unknownBad OR $unknownWindow) GROUP BY s.uid
),
owners AS (
 SELECT a.uid,COUNT(u.id) current_rows FROM assigned a LEFT JOIN users u ON u.userid=a.uid GROUP BY a.uid
)
SELECT a.uid,o.current_rows,COALESCE(s.invalid_date_events,0) invalid_date_events,
 COALESCE(n.n,0) unknown_sale_events,
 COALESCE(s.first_sub,0) first_sub,COALESCE(s.last_sub,0) last_sub,$columns
 FROM assigned a JOIN owners o ON o.uid=a.uid LEFT JOIN sale_totals s ON s.uid=a.uid
 LEFT JOIN unknown_totals n ON n.uid=a.uid
SQL;
}
