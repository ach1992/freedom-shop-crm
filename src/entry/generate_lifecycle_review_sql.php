<?php
if (!array_key_exists('growth_runtime_lease',$GLOBALS)) {http_response_code(404);exit(1);}
// Read-only analytical SQL generator. Run from the deployed bot directory.
// Input: fixed source cutoff epoch. No config/credentials, no write or live provider call.
if (getenv('ACH_ANALYTICS_FORMAT')==='queries') {
    require_once dirname(__DIR__,2).'/scripts/native_query_bundle.php';
    growthInstallGeneratorErrorHandler();
}
require 'src/Customers/Audience.php';
require 'src/Customers/MarketingPreference.php';
$now=(int)($argv[1]??getenv('ACH_ANALYTICS_ASOF'));
if ($now<=0) throw new RuntimeException('cutoff required');
function predicate(array $def,int $now): string {
    [$sql,$params]=achbotAudienceCompile($def,$now);
    foreach ($params as $v) {
        if (!is_int($v)) throw new RuntimeException('unexpected parameter');
        $sql=preg_replace('/\?/',(string)$v,$sql,1);
    }
    return $sql;
}
// Shared current-account registration evidence for profile and private
// retained-event attribution. Zero remains unknown, not a lifetime origin.
function growthRegistrationSql(int $now,string $column): string {
    return "IF($column REGEXP '^[1-9][0-9]*$' AND CAST($column AS UNSIGNED)<=$now,CAST($column AS UNSIGNED),0)";
}
require_once dirname(__DIR__).'/operational_facts.php';
function growthRegistrationAgeSql(int $now,string $alias=''): string {
    $c=$alias.'cohort';$r=$alias.'registered';
    return "CASE WHEN LEFT($c,11)='never_paid_' THEN CASE WHEN $r=0 THEN 'unknown' WHEN $r>$now-3*86400 THEN '0-2' WHEN $r>=$now-30*86400 THEN '3-30' WHEN $r>=$now-90*86400 THEN '31-90' WHEN $r>=$now-180*86400 THEN '91-180' WHEN $r>=$now-365*86400 THEN '181-365' ELSE '366+' END ELSE '-' END";
}
$trial=predicate(['kind'=>'trial_received'],$now);
$abandoned=predicate(['kind'=>'abandoned_buy','days'=>30],$now);
$marketing=achbotMarketingEnabledSql();
$mode=getenv('ACH_ANALYTICS_REPORT')?:'lifecycle';
if (!in_array($mode,['lifecycle','planning','opportunities','intelligence','campaign_value','customers','customer_detail','purchased_volume','purchased_customer','analytics_events','analytics_sequences'],true)) throw new RuntimeException('unknown_report_mode');
$structured=getenv('ACH_ANALYTICS_FORMAT')==='queries';
$registrationAge=growthRegistrationAgeSql($now);$registration=growthRegistrationSql($now,'u.date');
if (!$structured && $mode!=='lifecycle') throw new RuntimeException('invalid_structured_report_mode');
$sources=achbotServiceSalesSources();
// Named Native source identity owns the relation. CRM adds only its
// reporting projection; no positional dependency or older-layout fallback.
if (array_keys($sources)!==['historical','checkout','automatic'])
    throw new RuntimeException('native_service_sales_layout_incompatible');
$events=[];
$uncertain=[];
$customerEvents=[];
$purchaseMode=in_array($mode,['purchased_volume','purchased_customer','analytics_events','analytics_sequences'],true);
$purchaseCustomer=$mode==='purchased_customer';$purchaseUncertain=[];$purchaseProjection=null;
if (in_array($mode,['analytics_events','analytics_sequences'],true)) {
    require_once dirname(__DIR__).'/analytics.php';
    $purchaseProjection=growthAnalyticsProjectionInput(json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR));
}
$customerMode=in_array($mode,['customers','customer_detail'],true);
$trialOfferField=$customerMode?'IF('.predicate(['kind'=>'trial_offer_received'],$now).',1,0) trial_offer_delivered,':'';
$customerScoped=$mode==='customer_detail';
if ($customerMode||$purchaseMode) require_once dirname(__DIR__,2).'/scripts/customer_queries.php';
foreach ($sources as $source=>$s) {
    $route=$source==='automatic'?"'auto'":"CASE WHEN p.type='BUY_SUB' THEN 'buy' WHEN p.type='RENEW_ACCOUNT' THEN 'renew' WHEN p.type LIKE 'INCREASE!_VOLUME!_%' ESCAPE '!' THEN 'volume' WHEN p.type LIKE 'INCREASE!_DAY!_%' ESCAPE '!' THEN 'time' ELSE 'other' END";
    $legacyAuto=$source==='automatic'?'1':"IF(p.type='RENEW_ACCOUNT' AND p.description IN ('autoRenew_with_wallet','automatic_renewal'),1,0)";
    $assigned=$mode==='campaign_value'?' JOIN assigned av ON av.uid='.$s['owner']:
        ($customerScoped?' JOIN customer_scope cv ON cv.uid='.$s['owner']:'');
    $events[]='SELECT '.$s['owner'].' uid,'.$s['date'].' ts,'.$s['amount'].' amount,'.$route.' route,'.$s['plan'].' plan_id,'.$s['server'].' server_id,'.$legacyAuto.' auto FROM '.$s['from'].$assigned.' WHERE ('.$s['predicate'].') AND ('.$s['amount'].')>0';
    if ($customerMode||$purchaseMode) $customerEvents[]=growthCustomerEventQuery($s,$source,$route,$legacyAuto,$purchaseMode&&!$purchaseCustomer,$purchaseMode,$purchaseProjection);
    // Native unbound terminal invoices (including historical paid) are
    // completed service facts, with legacy UID/recorded-unit provenance.
    // Missing modern bindings are normal for these invoices, not uncertainty.
    if ($purchaseMode && isset($s['unknown'])) {
        // Modern ledger uncertainty keeps its native identity and date.
        $join=($purchaseCustomer?' JOIN selected sel':' LEFT JOIN selected sel').' ON sel.uid='.$s['owner'];
        $ownerMatch='IF(o.user_row_id=sel.customer_id,1,0)';
        $private=",($route) route,sel.customer_id current_customer_id,sel.registered_at,$ownerMatch current_owner_matches";
        $purchaseUncertain[]="SELECT ".$s['date']." ts,'unknown_native_sale' reason".$private." FROM ".$s['from'].$join.
            " WHERE (".$s['unknown'].") AND ($route)<>'other'";
    }
    if ($structured && isset($s['unknown'])) {
        // Native uncertainty is an overlay, not an invented sale or a
        // change to the already approved exclusive lifecycle classes.
        $uncertain[]=$mode==='campaign_value'
            ?'SELECT '.$s['owner'].' uid,'.$s['date'].' ts FROM '.$s['from'].$assigned.' WHERE ('.$s['unknown'].')'
            :'SELECT '.$s['owner'].' uid FROM '.$s['from'].$assigned.' WHERE ('.$s['unknown'].') AND ('.$s['date'].' IS NULL OR '.$s['date'].'<='.$now.')';
    }
}
$events=implode("\nUNION ALL\n",$events);
if ($purchaseMode) {
 growthQueryBundle(growthPurchasedQueries(implode("\nUNION ALL\n",$customerEvents),$purchaseUncertain,$purchaseCustomer,$now,$mode==='analytics_sequences',$purchaseProjection!==null));
 exit;
}
if ($mode==='campaign_value') {
 require_once dirname(__DIR__,2).'/scripts/intelligence_queries.php';
 growthQueryBundle(['campaign_value'=>growthCampaignValueQuery($events,$uncertain,$now)]);
 exit;
}
if ($mode==='intelligence') {
 require_once dirname(__DIR__,2).'/scripts/intelligence_queries.php';
 require_once dirname(__DIR__).'/intelligence.php';
 $h=getenv('ACH_ANALYTICS_COHORT_DAYS');
 $days=$h===false?GROWTH_REPEAT_HORIZONS:growthCohortDays($h);
 growthQueryBundle(growthIntelligenceQueries($events,$uncertain,$now,$days));
 exit;
}

// One row per local order. A historical purchase, account-level trial
// marker or today's catalogue price cannot identify this subscription.
// Use the same Native completion and net-ledger contract as service history.
function growthOrderCoverageSql(array $sources,int $now,string $scope,bool $details): string {
    $sale=static function(string $source,string $match) use ($sources,$now): string {
        $s=$sources[$source];
        return "EXISTS (SELECT 1 FROM ".$s['from']." WHERE $match AND ".$s['owner']."=ob.userid
            AND (".$s['predicate'].") AND (".$s['amount'].")>0
            AND (".$s['date'].") BETWEEN 1 AND $now)";
    };
    // Mirror Native immutable quote binding. Comparing JSON tokens as
    // binary text keeps strings and fractional values out of integer IDs.
    $integer=static fn(string $key,string $column): string=>
        "BINARY JSON_EXTRACT(o.quote_payload,'$.request.$key')=BINARY CAST($column AS CHAR)";
    $bound="BINARY SHA2(o.quote_payload,256)=BINARY o.quote_sha256
        AND JSON_TYPE(JSON_EXTRACT(o.quote_payload,'$.target'))='OBJECT'
        AND BINARY JSON_VALUE(o.quote_payload,'$.request.kind')=BINARY o.kind
        AND ".$integer('price','o.price_toman')." AND ".$integer('order_id','o.subject_order_id')."
        AND ".$integer('server_id','o.target_server_id');
    $buy=$sale('checkout',"$bound AND o.id=CAST(x.source_ref AS UNSIGNED) AND BINARY CAST(o.id AS CHAR)=BINARY x.source_ref
        AND x.reserved_count=0 AND o.subject_order_id=0 AND o.target_server_id=x.target_server_id
        AND BINARY JSON_VALUE(o.quote_payload,'$.target.physical')=BINARY x.target_key
        AND ".$integer('quantity','o.reserved_count')." AND ".$integer('plan_id','x.plan_id')."
        AND o.user_row_id=cu.id AND o.kind='BUY' AND x.ordinal BETWEEN 1 AND CAST(o.reserved_count AS SIGNED)-o.cancelled_count");
    $legacy=$sale('historical',"p.id=x.pay_row_id AND p.type='BUY_SUB' AND p.plan_id=x.plan_id
        AND p.plan_id>0 AND p.server_id>0 AND p.agent_count>=0 AND p.server_id=x.target_server_id
        AND BINARY x.operation_id REGEXP '^[a-f0-9]{32}$'
        AND BINARY x.provider_operation_marker=BINARY CONCAT('achbot:v1:',x.operation_id) AND x.ordinal BETWEEN 1 AND GREATEST(p.agent_count,1)");
    $renew="$bound AND o.id=rn.id AND o.user_row_id=cu.id AND o.subject_order_id=ob.id AND o.kind='RENEW'";
    $manual=$sale('checkout',$renew);$auto=$sale('automatic',$renew);
    $historical=$sale('historical',"p.id=lr.id AND p.type='RENEW_ACCOUNT'");
    // Only customer reports have trial_claims access. Other readers need
    // the same paid boundary, never an extra grant for trial attribution.
    $trial=$details?<<<SQL
 WHEN x.actor_userid=ob.userid AND x.pay_row_id IS NULL
 AND EXISTS (SELECT 1 FROM payment_delivery_intents di WHERE di.effect_id=x.id AND di.order_id=ob.id
     AND di.user_id=ob.userid AND di.service_operation_id IS NULL AND di.state='acknowledged')
 THEN CASE WHEN x.source_kind='free_trial' THEN 'public_trial'
      WHEN x.source_kind='free_trial_offer' AND x.ordinal=1 AND x.provider_state='linked'
      AND EXISTS (SELECT 1 FROM trial_claims tc WHERE tc.userid=ob.userid AND tc.user_row_id=cu.id
         AND tc.dispatch_failed=0 AND x.source_ref=CONCAT('trial_offer:',tc.userid,':',tc.id))
      THEN 'group_trial' ELSE 'unknown' END
SQL:'';
    // Renewal changes the term on the original order without necessarily
    // replacing its creation effect or allocation. Never fall through from
    // a zero/refunded/unproven renewal to an older paid term.
    return <<<SQL
 SELECT ob.id,ob.userid,ob.status,ob.expire_date,ob.autoRenew,
 CASE
 WHEN rn.id IS NOT NULL THEN IF($manual OR $auto,'paid_renewal','unknown')
 WHEN lr.id IS NOT NULL THEN IF($historical,'legacy_paid_renewal','unknown')
 WHEN ob.provider_effect_id IS NULL THEN IF(ob.amount>0 AND
   NOT EXISTS (SELECT 1 FROM service_effects rev WHERE rev.order_id=ob.id),'legacy_amount_proxy','unknown')
 WHEN x.id IS NULL THEN 'unknown'
 WHEN x.source_kind='legacy_migration' AND x.effect_kind='adopt'
   AND x.actor_userid IS NULL AND x.pay_row_id IS NULL AND x.ordinal=1 AND x.reserved_count=0
   AND x.order_id IS NULL AND x.plan_id=0 AND BINARY x.operation_id REGEXP '^[a-f0-9]{32}$'
   AND BINARY x.provider_operation_marker=BINARY CONCAT('achbot:adopt:',x.operation_id)
   AND BINARY SHA2(x.provider_snapshot,256)=BINARY x.request_sha256
   AND CASE WHEN JSON_VALID(x.provider_snapshot) THEN
       BINARY JSON_VALUE(x.provider_snapshot,'$.identity_mode')='historical_cutover'
       AND BINARY JSON_EXTRACT(x.provider_snapshot,'$.migration.version')='1'
       AND JSON_TYPE(JSON_EXTRACT(x.provider_snapshot,'$.migration.references'))='ARRAY'
       AND JSON_CONTAINS(x.provider_snapshot,JSON_OBJECT('order_id',ob.id,'owner_id',ob.userid),'$.migration.references')
       ELSE 0 END
   AND x.provider_reference_id=x.id AND x.provider_state IN ('linked','mutating')
   AND x.provider_remote_user_id=ob.provider_remote_user_id
   AND BINARY x.provider_remote_created_at=BINARY ob.provider_remote_created_at
   AND BINARY x.remote_username=BINARY ob.remark AND ob.amount>0 THEN 'legacy_amount_proxy'
 WHEN x.effect_kind<>'create' OR x.order_id IS NULL OR x.order_id<>ob.id THEN 'unknown'
 WHEN x.source_kind='service_operation' AND x.actor_userid=ob.userid AND x.pay_row_id IS NULL AND $buy THEN 'paid_purchase'
 WHEN x.source_kind IS NULL AND x.actor_userid IS NULL AND x.source_ref IS NULL AND $legacy THEN 'legacy_paid_purchase'
 $trial
 ELSE 'unknown' END coverage_type
 FROM orders_list ob$scope JOIN users cu ON cu.userid=ob.userid
 LEFT JOIN service_effects x ON x.id=ob.provider_effect_id AND x.state='local_recorded'
 LEFT JOIN service_operations rn ON rn.id=(SELECT ro.id FROM service_operations ro FORCE INDEX (idx_service_subject_stage)
   WHERE ro.subject_order_id=ob.id AND ro.kind='RENEW' AND ro.stage='completed'
   ORDER BY COALESCE(ro.successful_at_us,UNIX_TIMESTAMP(ro.created_at)*1000000) DESC,ro.id DESC LIMIT 1)
 LEFT JOIN pays lr ON lr.id=(SELECT lp.id FROM pays lp FORCE INDEX (idx_pays_order_ref_v1) WHERE lp.order_id=ob.id
   AND lp.checkout_operation_id IS NULL AND lp.type='RENEW_ACCOUNT'
   AND lp.state IN ('paid','approved','auto_cart_approved','paid_with_wallet')
   ORDER BY lp.request_date DESC,lp.id DESC LIMIT 1)
SQL;
}

$uncertainCte=$structured?"uncertain_sales AS (".implode("\nUNION ALL\n",$uncertain)."),\nuncertain_by_user AS (SELECT uid,COUNT(*) unknown_sales FROM uncertain_sales GROUP BY uid),\n":"";
$uncertainField=$structured?", COALESCE(us.unknown_sales,0) unknown_sales":"";
$uncertainJoin=$structured?" LEFT JOIN uncertain_by_user us ON us.uid=u.userid":"";
$openDraft=growthOpenDraftSql($now);$pendingPayment=growthPendingPaymentSql();
$nonterminalService=growthNonterminalServiceSql("service_operations");$failedInvoice=growthFailedInvoiceMarkerSql();
$session=<<<SQL
SET SESSION TRANSACTION READ ONLY;
SET SESSION max_statement_time=20;
SET SESSION optimizer_switch='derived_merge=off,split_materialized=off';
START TRANSACTION WITH CONSISTENT SNAPSHOT;
SQL;
// The exact detail uses the same classification CTE but scopes native
// aggregates before materialization; an explorer still evaluates all accounts.
$customerScope=$customerScoped?'customer_scope AS (SELECT id,userid uid FROM users WHERE id=?),': '';
$customerJoin=static fn(string $owner)=>$customerScoped?' JOIN customer_scope cv ON cv.uid='.$owner:'';
$coverage=growthOrderCoverageSql($sources,$now,$customerJoin('ob.userid'),$customerMode);
$paysJoin=$customerJoin('p.user_id');
$operationsJoin=$customerJoin('service_operations.userid');$usersJoin=$customerScoped?' JOIN customer_scope cv ON cv.id=u.id':'';
$prefix=<<<SQL
WITH
$customerScope
events AS ($events),
{$uncertainCte}e AS (
 SELECT uid,COUNT(*) positive_events,SUM(route='buy') buys,SUM(route IN ('renew','auto')) renews,
 SUM(route='volume') volumes,SUM(route='time') times,
 SUM(amount) spend,SUM(IF(ts BETWEEN $now-90*86400 AND $now,amount,0)) spend90,
 MAX(IF(ts>0 AND ts<=$now,ts,0)) last_paid,
 MAX(IF(route='buy' AND ts>0 AND ts<=$now,ts,0)) last_buy,
 MAX(IF(auto=1 AND ts<=$now,ts,0)) last_auto,
 SUM(ts IS NULL OR ts<=0 OR ts>$now) unknown_event_dates,
 SUM(route='buy' AND ts BETWEEN $now-30*86400 AND $now) buys30,
 SUM(route IN ('renew','auto') AND ts BETWEEN $now-30*86400 AND $now) renews30,
 SUM(route='volume' AND ts BETWEEN $now-90*86400 AND $now) volumes90,
 SUM(route='time' AND ts BETWEEN $now-90*86400 AND $now) times90,
 SUM(IF(route='buy' AND ts BETWEEN $now-30*86400 AND $now,amount,0)) buy_sales30,
 SUM(IF(route IN ('renew','auto') AND ts BETWEEN $now-30*86400 AND $now,amount,0)) renew_sales30,
 SUM(IF(route IN ('volume','time') AND ts BETWEEN $now-30*86400 AND $now,amount,0)) addon_sales30,
 SUM(IF(route='buy' AND ts >=$now-60*86400 AND ts<$now-30*86400,amount,0)) buy_sales_prev30,
 SUM(IF(route IN ('renew','auto') AND ts >=$now-60*86400 AND ts<$now-30*86400,amount,0)) renew_sales_prev30,
 SUM(IF(route IN ('volume','time') AND ts >=$now-60*86400 AND ts<$now-30*86400,amount,0)) addon_sales_prev30
 FROM events WHERE route<>'other' AND (ts IS NULL OR ts<=$now) GROUP BY uid
),
order_coverage AS ($coverage),
order_flags AS (
 SELECT *,status=1 AND (expire_date=0 OR expire_date>$now) valid_now,
 coverage_type IN ('paid_purchase','legacy_paid_purchase','paid_renewal','legacy_paid_renewal','legacy_amount_proxy') commercial
 FROM order_coverage
),
o AS (
 SELECT userid uid,SUM(valid_now) valid_orders,
 SUM(valid_now AND commercial) paid_orders,
 SUM(valid_now AND coverage_type='legacy_amount_proxy') proxy_orders,
 SUM(valid_now AND coverage_type IN ('public_trial','group_trial')) trial_orders,
 SUM(valid_now AND coverage_type='unknown') unknown_orders,
 SUM(commercial AND status=1 AND expire_date>$now AND expire_date<=$now+7*86400) paid_expiring7,
 SUM(commercial AND status=1 AND expire_date>$now AND expire_date<=$now+7*86400 AND autoRenew='on') paid_expiring7_auto,
 SUM(expire_date=0 OR expire_date>$now) any_future_order,
 SUM(status=1 AND expire_date>$now AND expire_date<=$now+7*86400) expiring7,
 SUM(status=1 AND expire_date>$now AND expire_date<=$now+7*86400 AND autoRenew='on') expiring7_auto,
 SUM(status=1 AND (expire_date=0 OR expire_date>$now) AND autoRenew='on') auto_on,
 SUM(expire_date>0 AND expire_date<=$now) stored_expired,
 MAX(expire_date) last_expiry FROM order_flags GROUP BY userid
),
horizon AS (
 SELECT a.uid,MAX(a.ts+COALESCE(sp.duration_seconds,0)) latest_projected,
 SUM((sp.duration_seconds IS NULL OR sp.duration_seconds<=0) AND a.ts>=$now-180*86400) unknown_duration
 FROM events a LEFT JOIN server_plans sp ON sp.id=a.plan_id AND sp.server_id=a.server_id
 WHERE a.route IN ('buy','renew','auto') AND a.ts>0 AND a.ts<=$now GROUP BY a.uid
),
p AS (
 SELECT p.user_id uid,
 MAX(IF(p.type='BUY_SUB' AND ($failedInvoice) AND p.request_date>0 AND p.request_date<=$now,p.request_date,0)) last_failed_buy,
 SUM($openDraft) open_drafts
 FROM pays p$paysJoin GROUP BY p.user_id
),
pending AS (
 SELECT p.user_id uid,COUNT(*) n FROM payment_attempts a JOIN pays p ON p.id=a.pay_row_id$paysJoin
 WHERE $pendingPayment
 GROUP BY p.user_id
),
ops AS (
 SELECT userid uid,SUM($nonterminalService) nonterminal FROM service_operations$operationsJoin GROUP BY userid
),
f AS (
 SELECT u.userid uid,IF(u.step='Bot_Blocked',1,0) blocked,IF(u.step='banned',1,0) banned,
 IF(COALESCE(u.isAdmin,0)<>0,1,0) admin,IF(COALESCE(u.is_agent,0)=1,1,0) agent,
 IF($marketing,1,0) enabled,
 $registration registered,
 IF(u.freetrial='used',1,0) trial_marker,IF($trial,1,0) trial_delivered,$trialOfferField IF($abandoned,1,0) abandoned30,
 COALESCE(u.wallet,0) wallet,
 COALESCE(e.positive_events,0) positive_events,COALESCE(e.buys,0) buys,COALESCE(e.renews,0) renews,
 COALESCE(e.volumes,0) volumes,COALESCE(e.times,0) times,COALESCE(e.volumes90,0) volumes90,COALESCE(e.times90,0) times90,
 COALESCE(e.spend,0) spend,COALESCE(e.spend90,0) spend90,COALESCE(e.last_paid,0) last_paid,COALESCE(e.last_buy,0) last_buy,COALESCE(e.last_auto,0) last_auto,
 COALESCE(e.unknown_event_dates,0) unknown_event_dates,
 COALESCE(e.buys30,0) buys30,COALESCE(e.renews30,0) renews30,
 COALESCE(e.buy_sales30,0) buy_sales30,COALESCE(e.renew_sales30,0) renew_sales30,COALESCE(e.addon_sales30,0) addon_sales30,
 COALESCE(e.buy_sales_prev30,0) buy_sales_prev30,COALESCE(e.renew_sales_prev30,0) renew_sales_prev30,COALESCE(e.addon_sales_prev30,0) addon_sales_prev30,
 COALESCE(o.valid_orders,0) valid_orders,COALESCE(o.any_future_order,0) any_future_order,COALESCE(o.expiring7,0) expiring7,COALESCE(o.expiring7_auto,0) expiring7_auto,COALESCE(o.auto_on,0) auto_on,
 COALESCE(o.paid_orders,0) paid_orders,COALESCE(o.proxy_orders,0) proxy_orders,COALESCE(o.trial_orders,0) trial_orders,
 COALESCE(o.unknown_orders,0) unknown_orders,COALESCE(o.paid_expiring7,0) paid_expiring7,COALESCE(o.paid_expiring7_auto,0) paid_expiring7_auto,
 COALESCE(o.stored_expired,0) stored_expired,COALESCE(o.last_expiry,0) last_expiry,
 COALESCE(p.last_failed_buy,0) last_failed_buy,
 COALESCE(p.open_drafts,0)+COALESCE(pending.n,0)+COALESCE(ops.nonterminal,0) unresolved,
 COALESCE(horizon.latest_projected,0) latest_projected,COALESCE(horizon.unknown_duration,0) unknown_duration$uncertainField
 FROM users u$usersJoin LEFT JOIN e ON e.uid=u.userid LEFT JOIN o ON o.uid=u.userid LEFT JOIN p ON p.uid=u.userid
 LEFT JOIN pending ON pending.uid=u.userid LEFT JOIN ops ON ops.uid=u.userid LEFT JOIN horizon ON horizon.uid=u.userid$uncertainJoin
),
classed AS (
 SELECT f.*,CASE
 WHEN admin=1 OR agent=1 THEN 'staff_or_agent'
 WHEN blocked=1 OR banned=1 OR enabled=0 THEN 'not_marketing_reachable'
 WHEN unresolved>0 THEN 'review_payment_or_service'
 WHEN valid_orders>0 THEN IF(positive_events>0,'current_paid_history','current_no_paid_history')
 WHEN positive_events>0 THEN CASE
   WHEN last_paid<=0 OR unknown_event_dates>0 THEN 'paid_unknown_recency'
   WHEN last_paid>$now-38*86400 THEN 'paid_recent_no_valid'
   WHEN last_paid>=$now-91*86400 THEN IF(buys+renews>=2,'repeat_lapsed_38_91','single_or_addon_lapsed_38_91')
   WHEN last_paid>=$now-180*86400 THEN 'paid_lapsed_92_180'
   ELSE 'paid_lapsed_181_plus' END
 WHEN abandoned30=1 THEN 'never_paid_abandoned30'
 WHEN last_failed_buy>=$now-30*86400 THEN 'never_paid_legacy_failed30'
 WHEN trial_delivered=1 THEN 'never_paid_trial_delivered'
 WHEN trial_marker=1 THEN 'never_paid_trial_marker'
 WHEN registered>=$now-30*86400 THEN 'never_paid_signup30'
 ELSE 'never_paid_other' END cohort
 FROM f
 )
SQL;
if ($customerMode) {
 growthQueryBundle(growthCustomerQueries($prefix,implode("\nUNION ALL\n",$customerEvents),$now,$sources));
 exit;
}
if (in_array($mode,['planning','opportunities'],true)) {
 require_once dirname(__DIR__,2).'/scripts/planning_queries.php';
 $input=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
 growthQueryBundle(growthPlanningQueries($prefix,$now,$marketing,$mode==='opportunities'),
    ['personal_offers'=>growthPlanningPersonalOffers($input,$now)]);
 exit;
}
if (!$structured) echo $session."\n".$prefix."\n";
 $age=$structured?"{$registrationAge} AS age,":"";
 $extra=$structured?", SUM(wallet>0) AS wallet_positive, SUM(paid_expiring7_auto>0) AS expiring7_auto, SUM(unresolved>0) AS unresolved_accounts, SUM(unknown_event_dates>0) AS unknown_event_date_accounts, SUM(registered=0) AS unknown_registration_accounts, SUM(unknown_sales) AS unknown_native_sale_events, SUM(unknown_sales>0) AS unknown_native_sale_accounts":"";
 $groupBy=$structured?'cohort,age':'cohort';
 $select=<<<SQL
SELECT cohort,{$age}COUNT(*) AS users,SUM(spend) AS history_spend_toman,SUM(spend90) AS spend90_toman,
 SUM(positive_events>0) paid_history,SUM(positive_events>0 AND valid_orders=0) paid_no_valid,
 SUM(cohort='current_paid_history' AND paid_expiring7>paid_expiring7_auto) expiring7_no_auto,
 SUM(cohort='current_paid_history' AND paid_orders>0 AND volumes90>0) current_volume90,
 SUM(cohort='current_paid_history' AND paid_orders>0 AND times90>0) current_time90,
 SUM(cohort='current_paid_history' AND wallet>0) current_wallet_positive,
 SUM(cohort='never_paid_abandoned30' AND registered>=$now-30*86400) abandoned_new_signup,
 SUM(positive_events>0 AND valid_orders=0 AND blocked=1) blocked_paid_no_valid,
 SUM(trial_delivered=1) trial_delivered,SUM(trial_marker=1) trial_marker,
 SUM(registered>=$now-30*86400) signup30,
 SUM(registered>=$now-30*86400 AND positive_events>0) signup30_paid,
 SUM(abandoned30=1) abandoned30,
 SUM(volumes90>0) paid_volume90,SUM(times90>0) paid_time90,
 SUM(buys30) buys30,SUM(renews30) renews30,
 SUM(buy_sales30) buy_sales30,SUM(renew_sales30) renew_sales30,SUM(addon_sales30) addon_sales30,
 SUM(buy_sales_prev30) buy_sales_prev30,SUM(renew_sales_prev30) renew_sales_prev30,SUM(addon_sales_prev30) addon_sales_prev30$extra
FROM classed GROUP BY $groupBy ORDER BY $groupBy
SQL;
 if ($structured) {
    require_once dirname(__DIR__,2).'/scripts/native_query_bundle.php';
    growthQueryBundle(['lifecycle'=>$prefix."\n".$select]);
 } else echo $select.";\nCOMMIT;";
