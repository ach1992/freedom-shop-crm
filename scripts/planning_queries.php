<?php
declare(strict_types=1);

// Extend the same native finance and exclusive lifecycle CTE. These fields
// stay inside the CRM process. Public results contain aggregates only.
function growthPlanningQueries(string $prefix,int $now,string $marketing,bool $opportunities=false): array {
    // service_effects has no general actor lookup index. Build a distinct
    // owner set in one pass, including legacy effects bound via pay_row_id,
    // instead of a full correlated scan per potential customer.
    $effectOwners="effect_owners AS (
        SELECT x.actor_userid AS uid FROM service_effects x
        WHERE x.actor_userid IS NOT NULL AND x.effect_kind='create'
        AND (x.order_id IS NULL OR x.order_id=0) AND x.state<>'cancelled'
        UNION
        SELECT ep.user_id AS uid FROM service_effects x JOIN pays ep ON ep.id=x.pay_row_id
        WHERE x.effect_kind='create' AND (x.order_id IS NULL OR x.order_id=0) AND x.state<>'cancelled'
    )";
    // All local users contribute to the profile. Only winback-relevant rows
    // run the additional local review predicates; no per-customer export.
    // Planning uses observed purchase facts and actual bot-local validity.
    // Historical gaps and estimated horizons are independent advisories.
    // Keep actual current operational and contact checks.
    $eligible="c.admin=0 AND c.agent=0 AND c.blocked=0 AND c.banned=0 AND c.enabled=1
        AND c.unresolved=0 AND c.valid_orders=0 AND c.last_paid>0 AND COALESCE(s.n,0)>0";
    $openDraft=growthOpenDraftSql($now);$pendingPayment=growthPendingPaymentSql();
    $nonterminalService=growthNonterminalServiceSql();$failedInvoice=growthFailedInvoiceMarkerSql("fp");
    $extra=$opportunities?", ".growthRegistrationAgeSql($now,'c.')." registration_age,
 c.trial_delivered,c.trial_marker,c.paid_orders,c.paid_expiring7 expiring7,c.paid_expiring7_auto expiring7_auto,c.volumes90,c.times90,
 IF(c.registered>=$now-30*86400,1,0) signup30":"";
    $rows=$prefix.<<<SQL
,
subprofile AS (
 SELECT uid,amount,COUNT(*) OVER(PARTITION BY uid) n,
 MIN(ts) OVER(PARTITION BY uid) first_sub,MAX(ts) OVER(PARTITION BY uid) last_sub,
 ROW_NUMBER() OVER(PARTITION BY uid ORDER BY ts DESC,amount DESC,server_id DESC,plan_id DESC) rn
 FROM events WHERE route IN ('buy','renew','auto') AND ts>0 AND ts<=$now
),
$effectOwners
SELECT c.uid,c.cohort,c.positive_events,c.last_paid,c.unknown_event_dates,
 c.spend,c.spend90,IF(c.wallet>0,1,0) wallet_positive,
 IF(c.renews>0,1,0) renewed,IF(c.volumes+c.times>0,1,0) addon,
 IF(c.unknown_sales>0,1,0) unknown_native_sales,
 COALESCE(s.n,0) subscription_count,COALESCE(s.first_sub,0) first_sub,
 COALESCE(s.last_sub,0) last_sub,COALESCE(s.amount,0) last_amount,
 IF($eligible,1,0) winback_base,
 IF(c.any_future_order>c.valid_orders,1,0) inactive_future_order,
 IF(c.latest_projected>$now,1,0) projected_future_horizon,
 IF(c.stored_expired>0,1,0) stored_expired_order,
 IF(c.unknown_duration>0,1,0) unknown_duration,
 CASE WHEN $eligible THEN IF(
 (c.last_failed_buy>=$now-30*86400 AND c.last_failed_buy>c.last_paid)
 OR EXISTS(SELECT 1 FROM pays fp WHERE fp.user_id=c.uid AND fp.type='RENEW_ACCOUNT'
 AND ($failedInvoice)
 AND fp.request_date>=$now-30*86400 AND fp.request_date>c.last_paid AND fp.request_date<=$now),1,0)
 ELSE 0 END recent_failed,
 CASE WHEN $eligible THEN IF(EXISTS(SELECT 1 FROM pays ap WHERE ap.user_id=c.uid
 AND ap.type='BUY_SUB' AND ap.price>0 AND ap.agent_bought>0
 AND ap.state IN ('approved','auto_cart_approved','paid_with_wallet')
 AND ap.request_date>=$now-180*86400 AND ap.request_date<=$now),1,0) ELSE 0 END recent_agent_buy,
 CASE WHEN $eligible THEN IF(eo.uid IS NOT NULL,1,0) ELSE 0 END unattached_create$extra
FROM classed c LEFT JOIN subprofile s ON s.uid=c.uid AND s.rn=1
LEFT JOIN effect_owners eo ON eo.uid=c.uid
SQL;
    // A requested-ID relation is generated only from validated integer IDs
    // already observed on a source. Check operational rows even without a
    // current users row. Each source uses its own authorized connection.
    $cross=<<<SQL
WITH requested AS (__ACH_PLANNING_IDS__),
$effectOwners
SELECT r.uid,
 EXISTS(SELECT 1 FROM users u WHERE u.userid=r.uid) registered,
 EXISTS(SELECT 1 FROM users u WHERE u.userid=r.uid AND
 (u.step IN ('Bot_Blocked','banned') OR NOT ($marketing))) suppressed,
 EXISTS(SELECT 1 FROM orders_list o WHERE o.userid=r.uid) stored_order,
 EXISTS(SELECT 1 FROM orders_list o WHERE o.userid=r.uid AND o.status=1
 AND (o.expire_date=0 OR o.expire_date>$now)) locally_valid_order,
 EXISTS(SELECT 1 FROM pays p WHERE p.user_id=r.uid AND p.type IN ('BUY_SUB','RENEW_ACCOUNT')
 AND p.state IN ('approved','auto_cart_approved','paid_with_wallet','paid')
 AND p.price>0 AND p.request_date>=$now-38*86400 AND p.request_date<=$now) recent_payment,
 EXISTS(SELECT 1 FROM pays p WHERE p.user_id=r.uid AND $openDraft) open_draft,
 EXISTS(SELECT 1 FROM payment_attempts a JOIN pays p ON p.id=a.pay_row_id
 WHERE p.user_id=r.uid AND $pendingPayment) pending_payment,
 EXISTS(SELECT 1 FROM service_operations o WHERE o.userid=r.uid AND ($nonterminalService)) nonterminal_service,
 IF(eo.uid IS NOT NULL,1,0) unattached_create
FROM requested r LEFT JOIN effect_owners eo ON eo.uid=r.uid
SQL;
    return ['planning_rows'=>$rows,'planning_cross'=>$cross]+($opportunities?['catalogue'=>'SELECT id,server_id,catid,price,active FROM server_plans ORDER BY id']:[]);
}

/** Project exact individual-offer intent from Native-validated named groups.
 * Input rows come from the parent source's already-open consistent read
 * snapshot. No second DB connection, SQL audience implementation or quote
 * evaluation. A finite singleton bound is an explicit individual target,
 * not proof of checkout eligibility, membership or delivery. */
function growthPlanningPersonalOffers(array $input,int $now): array {
    require_once 'src/Finance/PromotionRules.php';
    require_once __DIR__.'/../src/audience_scope.php';
    if (!is_array($input['rules']??null)||!is_array($input['groups']??null))
        throw new RuntimeException('planning_personal_offer_input');
    $groups=[];
    foreach ($input['groups'] as $g) $groups[(int)$g['id']]=$g;
    $personal=[];$unresolved=0;$cache=[];$individual=0;
    // Only structural bounds are derived from the parent snapshot. Native
    // owns all definition validation; do not implement condition evaluation.
    $resolve=static function(int $id) use($groups,$now,&$cache): ?array {
        if (!array_key_exists($id,$cache)) {
            $g=$groups[$id]??null;
            $cache[$id]=$g===null||$g['archived_at']!==null?null:achbotSegmentSnapshot($g,$now)['definition'];
        }
        return $cache[$id];
    };

    foreach ($input['rules'] as $r) {
        $terms=achbotPromotionTerms($r,$now);
        if ($terms===null) {++$unresolved;continue;}
        if (!achbotPromotionRuleActive($r,$terms,$now)) continue;
        // Native terms reject retired campaign/coupon authoring. Wallet
        // rules may still have valid retained mandatory predicates. Project
        // only their structural UID bound, never re-evaluate eligibility.
        $config=$terms['config'];
        try {
            $parts=[];
            if (in_array($terms['mode'],['gift','topup'],true)) {
                $classification=$terms['audience']?:'all';
                if ($classification==='user') {
                    $parts[]=['kind'=>'users','ids'=>[achbotAudienceInt($terms['audience_user'],1)]];
                } elseif ($classification!=='all') {
                    $parts[]=achbotAudienceCategory($classification);
                }
                if (isset($config['audience'])) $parts[]=$config['audience'];
            }
            if (isset($config['segments'])) {
                $selected=[];
                foreach ($config['segments'] as $id) {
                    $node=$resolve($id);
                    if ($node===null) throw new DomainException('planning_personal_offer_group_unavailable');
                    $selected[]=$node;
                }
                $parts[]=['kind'=>'any','conditions'=>$selected];
            }
            $bound=$parts?growthAudienceUidBound(['kind'=>'all','conditions'=>$parts],false,$resolve):null;
            if ($bound!==null&&count($bound)===1) {
                $personal+= $bound;++$individual;
            }
        } catch (DomainException|InvalidArgumentException|JsonException|RuntimeException $e) {++$unresolved;}
    }
    return ['ids'=>growthAudienceBoundIds($personal),'individual_rules'=>$individual,'unresolved_rules'=>$unresolved];
}
