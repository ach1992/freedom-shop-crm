<?php
declare(strict_types=1);

// Shared CRM observation predicates for retained local operational facts.
// These are advisory markers, not new checkout or marketing rules.
/** A known subtotal is not a complete total when some evidence is unknown. */
function growthRewardCreditAggregate(): array {
    return ['known_total_toman'=>null,'known_records'=>0,'unknown_records'=>0];
}
function growthRewardCreditAccumulate(array &$aggregate,?int $credit): void {
    if ($credit===null) {++$aggregate['unknown_records'];return;}
    if ($credit<0) throw new RuntimeException('invalid_reward_credit');
    require_once __DIR__.'/purchased_volume.php';
    ++$aggregate['known_records'];
    $aggregate['known_total_toman']=growthPurchaseAddExact($aggregate['known_total_toman']??0,$credit);
}
function growthLegacyCompletedPaidSql(string $alias='p'): string {
    return "($alias.checkout_operation_id IS NULL AND $alias.state='paid')";
}
// Native recorded-payment projection is independent of whether a linked
// service has been funded, completed, cancelled or recovered into Wallet.
// Preserve the historical unbound paid marker separately for sale evidence.
function growthRecordedPaymentSql(string $alias='p'): string {
    $legacy=growthLegacyCompletedPaidSql($alias);
    return "($legacy OR BINARY $alias.state IN ('paid','approved','auto_cart_approved','paid_with_wallet'))";
}
function growthOpenDraftSql(int $now,string $alias='p'): string {
    $recorded=growthRecordedPaymentSql($alias);
    return "COALESCE($alias.draft_expires_at,0)>$now AND NOT $recorded AND $alias.state NOT IN
        ('declined','expired','expired_have_sent','expired_pending','mismatched_plan','service_superseded')";
}
// Native owns the admitted external receipt/claim predicate. Reuse it
// exactly; delivery-attention intents are not themselves funding claims.
// Preserve original paid-service history and distinguish a recorded active
// attempt from a validated financial claim. This is a read observation.
const GROWTH_OPERATIONAL_PAYMENT_OBSERVATIONS=['financial_review','processing','review','waiting_recorded','recorded_payment','closed','unknown','no_attempt'];
function growthPaymentObservationSql(): string {
    require_once 'src/Finance/GatewayClient.php';
    $claim=achbotGatewayAttentionReceiptScope();
    $recorded=growthRecordedPaymentSql();
    return "CASE
        WHEN $recorded THEN 'recorded_payment'
        WHEN a.id IS NULL THEN CASE
            WHEN BINARY p.state IN ('declined','expired','expired_have_sent','expired_pending','service_superseded','mismatched_plan','low_wallet') THEN 'closed'
            WHEN BINARY p.state='pending' THEN 'no_attempt'
            ELSE 'unknown' END
        WHEN $claim THEN 'financial_review'
        WHEN BINARY a.stage IN ('done','expired','cancelled','failed') THEN 'closed'
        WHEN BINARY p.state='declined' THEN 'closed'
        WHEN BINARY a.stage IN ('creating','checking','fulfilling') THEN 'processing'
        WHEN BINARY a.stage='review' THEN 'review'
        WHEN BINARY a.stage='pending' AND BINARY p.state IN ('pending','send','pending_payment','have_sent') THEN
            CASE WHEN BINARY p.state='have_sent' THEN 'review'
                WHEN COALESCE(a.payment_id,'')<>'' OR COALESCE(a.provider_status,'') NOT IN ('','waiting','pending','receipt_started') THEN 'review'
                ELSE 'waiting_recorded' END
        WHEN BINARY a.stage='pending' AND BINARY p.state IN ('expired','expired_have_sent','expired_pending','service_superseded','mismatched_plan','low_wallet')
            AND COALESCE(a.payment_id,'')='' AND COALESCE(a.provider_status,'') IN ('','waiting','pending') THEN 'closed'
        ELSE 'unknown' END";
}
const GROWTH_OPERATIONAL_UNRESOLVED_PAYMENT_MARKERS=['financial_review'=>'financial_review','processing'=>'payment_processing',
    'review'=>'payment_review','waiting_recorded'=>'payment_waiting'];
function growthPendingPaymentSql(): string {
    $states=implode("','",array_keys(GROWTH_OPERATIONAL_UNRESOLVED_PAYMENT_MARKERS));
    return "(".growthPaymentObservationSql().") IN ('$states')";
}
function growthNonterminalServiceSql(string $alias='o'): string {
    return "$alias.stage NOT IN ('completed','cancelled')";
}
function growthFailedInvoiceMarkerSql(string $alias='p'): string {
    return "$alias.price>0 AND $alias.state IN ('expired','expired_have_sent','expired_pending','declined','low_wallet')";
}

/** Enrich only matched registered owners, inside the same read snapshot.
 * Chunking follows the existing planning cross-source work-page pattern;
 * it is not a limit on the number of accounts. */
function growthOperationalContext(mysqli $db,array &$members,int $now): void {
    $draft=growthOpenDraftSql($now);$observation=growthPaymentObservationSql();
    $service=growthNonterminalServiceSql();$failed=growthFailedInvoiceMarkerSql();
    [$valid,$params]=achbotAudienceOrderStatus('valid',$now,0);
    if ($params!==[$now]) throw new RuntimeException('operational_valid_order_contract');
    $valid=str_replace('?',(string)$now,$valid);
    foreach (array_chunk(array_keys($members),500) as $ids) {
        foreach ($ids as $id) if (!is_int($id)||$id<=0) throw new RuntimeException('operational_invalid_identity');
        $in=implode(',',$ids);$seen=0;
        // Scan retained invoice/attempt pairs once for each batch, not
        // separately for each marker. A missing invoice or unknown state
        // never becomes proof of a financial claim.
        $query="WITH payment_observations AS (
            SELECT p.user_id uid,$observation observation,IF($draft,1,0) open_draft,IF($failed,1,0) failed_marker
            FROM pays p LEFT JOIN payment_attempts a ON a.pay_row_id=p.id WHERE p.user_id IN ($in)
        ), payment_flags AS (
            SELECT uid,MAX(open_draft) open_draft,MAX(failed_marker) retained_failed_invoice_marker,
                MAX(observation='financial_review') financial_review,
                MAX(observation='processing') payment_processing,
                MAX(observation='review') payment_review,
                MAX(observation='waiting_recorded') payment_waiting,
                MAX(observation='unknown') payment_observation_unknown
            FROM payment_observations GROUP BY uid
        )
        SELECT u.userid uid,
            COALESCE(f.open_draft,0) open_draft,
            COALESCE(f.financial_review,0) financial_review,COALESCE(f.payment_processing,0) payment_processing,
            COALESCE(f.payment_review,0) payment_review,COALESCE(f.payment_waiting,0) payment_waiting,
            COALESCE(f.payment_observation_unknown,0) payment_observation_unknown,
            EXISTS(SELECT 1 FROM service_operations o WHERE o.userid=u.userid AND $service) nonterminal_service,
            EXISTS(SELECT 1 FROM orders_list o WHERE o.userid=u.userid AND $valid) locally_valid_order,
            COALESCE(f.retained_failed_invoice_marker,0) retained_failed_invoice_marker
            FROM users u LEFT JOIN payment_flags f ON f.uid=u.userid WHERE u.userid IN ($in)";
        foreach (growthRows($db,$query) as $r) {
            $uid=growthUInt($r['uid']);unset($r['uid']);
            if (!isset($members[$uid])||isset($members[$uid]['open_draft']))
                throw new RuntimeException('operational_identity_mismatch');
            $flags=array_map(static function($value):bool {
                $v=growthUInt($value);
                if ($v>1) throw new RuntimeException('operational_invalid_marker');
                return $v===1;
            },$r);
            $flags['pending_payment']=false;
            foreach (GROWTH_OPERATIONAL_UNRESOLVED_PAYMENT_MARKERS as $marker) $flags['pending_payment']=$flags['pending_payment']||$flags[$marker];
            $flags['has_unresolved']=$flags['open_draft']||$flags['pending_payment']||$flags['nonterminal_service'];
            $members[$uid]+=$flags;++$seen;
        }
        if ($seen!==count($ids)) throw new RuntimeException('operational_identity_incomplete');
    }
}

// Shared retained-record vocabulary. These labels describe recorded state,
// not a reconstructed event log, ledger settlement or inferred conversion.
const GROWTH_OPERATIONAL_PAYMENT_STAGES=['creating','pending','checking','review','fulfilling','done','expired','cancelled','failed'];
const GROWTH_OPERATIONAL_FUNDING_RESULTS=['funded','wallet_only','already_funded','request_invalidated','capacity_unavailable','insufficient_funds'];
const GROWTH_OPERATIONAL_SERVICE_STAGES=['awaiting_funds','funded','prepared','dispatching','applied','completed','cancelled'];
const GROWTH_OPERATIONAL_INVOICE_STATES=['pending','paid','approved','auto_cart_approved','paid_with_wallet','declined','expired','expired_have_sent','expired_pending','low_wallet','service_superseded','pending_payment','have_sent','send','mismatched_plan'];
const GROWTH_OPERATIONAL_ROUTES=['buy','renew','auto','volume','time','wallet_topup','other'];

function growthOperationalStageSql(string $column,array $states,bool $nullable=false): string {
    $values=implode(',',array_map(static fn($v)=>"'".$v."'",$states));
    return "CASE ".($nullable?"WHEN $column IS NULL THEN NULL ":"")."WHEN BINARY $column IN ($values) THEN $column ELSE 'other' END";
}
function growthOperationalInvoiceRouteSql(string $p='p'): string {
    return "CASE WHEN $p.type='BUY_SUB' THEN 'buy' WHEN $p.type='RENEW_ACCOUNT' THEN 'renew'
        WHEN $p.type='INCREASE_WALLET' THEN 'wallet_topup'
        WHEN $p.type LIKE 'INCREASE!_VOLUME!_%' ESCAPE '!' THEN 'volume'
        WHEN $p.type LIKE 'INCREASE!_DAY!_%' ESCAPE '!' THEN 'time' ELSE 'other' END";
}
function growthOperationalProviderSql(string $column='a.provider'): string {
    require_once 'src/Finance/ReceiptMethods.php';
    $providers=array_keys(achbotCreditMethodRegistry());
    $values=implode(',',array_map(static fn($v)=>"X'".bin2hex($v)."'",$providers));
    return $providers?"CASE WHEN BINARY $column IN ($values) THEN $column ELSE 'other' END":"'other'";
}

// Fixed source projections, one retained row per native identity. No
// caller SQL, provider text, quote payload, credentials or mutable rule
// terms. Preserve dangling references and current-owner evidence separately.
// Windows are normalized internal analytics inputs, never caller SQL. Only
// materialize Native proof where a current/compare window can consume it.
// Preserve the full source scan, joins, ordering and coverage counters.
function growthOperationalEvidenceSql(string $kind,string $clock,int $cutoff,array $windows): string {
    $terms=[];
    foreach ($windows as $window) {
        $start=(int)$window['start'];$end=(int)$window['end_exclusive'];
        $terms[]="($clock >= $start AND $clock < $end)";
    }
    return "CASE WHEN $clock > 0 AND $clock <= $cutoff AND (".implode(' OR ',$terms).") THEN ".
        growthNativeEvidenceSelect($kind)." ELSE NULL END";
}
function growthOperationalFactQuery(string $dataset,int $now,?array $nativeEvidenceWindows=null,bool $rewardPage=false): string {
    $nativeEvidence=$nativeEvidenceWindows!==null;
    $paymentClock='FLOOR(UNIX_TIMESTAMP(a.created_at))';
    $serviceClock='FLOOR(UNIX_TIMESTAMP(o.created_at))';
    $route=growthOperationalInvoiceRouteSql();
    $invoiceState=growthOperationalStageSql('p.state',GROWTH_OPERATIONAL_INVOICE_STATES);
    $paymentStage=growthOperationalStageSql('a.stage',GROWTH_OPERATIONAL_PAYMENT_STAGES,true);
    $serviceStage=growthOperationalStageSql('o.stage',GROWTH_OPERATIONAL_SERVICE_STAGES,true);
    $linkedInvoiceStage=growthOperationalStageSql('p.state',GROWTH_OPERATIONAL_INVOICE_STATES,true);
    $funding=growthOperationalStageSql('a.wallet_funding_result',GROWTH_OPERATIONAL_FUNDING_RESULTS,true);
    $draft=growthOpenDraftSql($now);
    $failed=growthFailedInvoiceMarkerSql();
    $legacy=growthLegacyCompletedPaidSql();
    $payment=growthPendingPaymentSql();
    $paymentObservation=growthPaymentObservationSql();
    $service=growthNonterminalServiceSql();
    $serviceRoute="CASE WHEN o.command_kind IN ('automatic_renewal','automatic_renewal_refusal') AND o.kind='RENEW' THEN 'auto'
        WHEN o.kind='BUY' THEN 'buy' WHEN o.kind='RENEW' THEN 'renew'
        WHEN o.kind='ADD_VOLUME' THEN 'volume' WHEN o.kind='ADD_TIME' THEN 'time' ELSE 'other' END";
    $paymentFrom=$nativeEvidence&&$dataset==='payment_attempts'?
        growthNativeEvidenceFrom('payments'):'payment_attempts a JOIN pays p ON p.id=a.pay_row_id LEFT JOIN users u ON u.userid=p.user_id';
    $paymentEvidence=$nativeEvidence&&$dataset==='payment_attempts'?','.growthOperationalEvidenceSql('payments',$paymentClock,$now,$nativeEvidenceWindows).' _native_evidence':'';
    $paymentWhere=$nativeEvidence&&$dataset==='payment_attempts'?' WHERE a.id IS NOT NULL':'';
    $serviceFrom=$nativeEvidence&&$dataset==='service_operations'?
        growthNativeEvidenceFrom('operations'):'service_operations o LEFT JOIN users u ON u.id=o.user_row_id AND u.userid=o.userid';
    $serviceEvidence=$nativeEvidence&&$dataset==='service_operations'?','.growthOperationalEvidenceSql('operations',$serviceClock,$now,$nativeEvidenceWindows).' _native_evidence':'';
    $serviceCursor=$rewardPage?' AND o.id>?':'';$servicePage=$rewardPage?' LIMIT 500':'';
    return match($dataset) {
        'checkout_intents'=>"SELECT p.id event_id,p.user_id customer_id,p.request_date request_at,
            $route route,$invoiceState stage,p.plan_id,p.server_id,p.checkout_operation_id operation_id,
            IF(u.id IS NULL,0,1) current_uid_present,
            IF($draft,1,0) open_draft,IF($failed,1,0) failed_invoice_marker,
            IF($legacy,1,0) historical_paid_marker,
            IF(p.checkout_operation_id IS NOT NULL,1,0) linked_operation,
            a.id payment_attempt_id,$paymentStage linked_payment_stage,$paymentObservation payment_observation,
            IF($payment,1,0) pending_payment,$serviceStage linked_service_stage,
            CASE WHEN o.id IS NULL THEN NULL ELSE IF(o.userid=p.user_id,1,0) END operation_uid_matches
            FROM pays p LEFT JOIN users u ON u.userid=p.user_id
            LEFT JOIN payment_attempts a ON a.pay_row_id=p.id
            LEFT JOIN service_operations o ON o.id=p.checkout_operation_id
            WHERE ($route) IN ('buy','renew','volume','time') ORDER BY p.id",
        'payment_attempts'=>"SELECT a.id event_id,p.user_id customer_id,$paymentClock request_at,
            $route route,".growthOperationalStageSql('a.stage',GROWTH_OPERATIONAL_PAYMENT_STAGES)." stage,
            ".growthOperationalProviderSql()." provider,p.id pay_row_id,a.service_operation_id operation_id,
            p.plan_id,p.server_id,IF(u.id IS NULL,0,1) current_uid_present,
            IF($payment,1,0) pending_payment,$paymentObservation payment_observation,
            IF(a.wallet_credit_entry_id IS NOT NULL,1,0) wallet_credit_reference,
            IF(a.service_operation_id IS NOT NULL,1,0) linked_operation,
            $linkedInvoiceStage invoice_stage,$serviceStage linked_service_stage,$funding funding_result,
            CASE WHEN o.id IS NULL THEN NULL ELSE IF(o.userid=p.user_id,1,0) END operation_uid_matches,
            FLOOR(UNIX_TIMESTAMP(a.updated_at)) record_updated_at$paymentEvidence
            FROM $paymentFrom
            LEFT JOIN service_operations o ON o.id=a.service_operation_id$paymentWhere ORDER BY a.id",
        'service_operations'=>"SELECT o.id event_id,o.userid customer_id,$serviceClock request_at,
            $serviceRoute route,o.command_kind source_kind,
            ".growthOperationalStageSql('o.stage',GROWTH_OPERATIONAL_SERVICE_STAGES)." stage,p.id pay_row_id,
            p.plan_id,o.target_server_id server_id,
            IF(u.id=o.user_row_id,1,0) current_owner_matches,
            IF($service,1,0) nonterminal_service,
            IF(o.debit_entry_id IS NOT NULL,1,0) debit_reference,
            IF(o.refund_entry_id IS NOT NULL,1,0) refund_reference,
            IF(o.failure_code IS NOT NULL AND o.failure_code<>'',1,0) failure_marker,
            CASE WHEN o.command_kind='automatic_renewal_refusal' THEN
                CASE WHEN o.kind='RENEW' AND BINARY o.stage='cancelled' AND BINARY o.failure_code='wallet_balance_insufficient'
                    AND o.price_toman>0 AND o.debit_entry_id IS NULL AND o.refund_entry_id IS NULL AND o.reserved_count=0 THEN 'retained_insufficient_funds_refusal' ELSE 'refusal_evidence_unknown' END
                ELSE 'not_refusal' END refusal_observation,
            $linkedInvoiceStage invoice_stage,o.attempt_count attempt_count,
            FLOOR(UNIX_TIMESTAMP(o.updated_at)) record_updated_at,
            FLOOR(UNIX_TIMESTAMP(o.resolved_at)) resolved_at,
            ".growthOperationalStageSql('o.resolution_kind',['closed','refunded'],true)." resolution_kind$serviceEvidence
            FROM $serviceFrom
            LEFT JOIN pays p ON p.checkout_operation_id=o.id
            WHERE BINARY o.command_kind IN ('checkout','automatic_renewal','automatic_renewal_refusal')$serviceCursor ORDER BY o.id$servicePage",
        'promotion_redemptions'=>"SELECT r.id event_id,r.userid customer_id,FLOOR(UNIX_TIMESTAMP(r.held_at)) request_at,
            r.discount_id rule_id,r.service_operation_id operation_id,r.wallet_pay_id pay_row_id,
            CASE WHEN r.service_operation_id IS NOT NULL THEN 'service' WHEN r.wallet_pay_id IS NOT NULL THEN 'wallet' ELSE 'gift' END source_kind,
            ".growthOperationalStageSql('r.state',['held','consumed','released','restored'])." stage,
            FLOOR(UNIX_TIMESTAMP(r.consumed_at)) consumed_at,FLOOR(UNIX_TIMESTAMP(r.released_at)) released_at,
            FLOOR(UNIX_TIMESTAMP(r.restored_at)) restored_at,IF(u.id IS NULL,0,1) current_uid_present
            FROM discount_redemptions r LEFT JOIN users u ON u.userid=r.userid ORDER BY r.id",
        default=>throw new RuntimeException('analytics_operational_dataset_unsupported')
    };
}

/** Typed projections of source-owned proof, distinct from recorded stages.
 * Keep a single public vocabulary for Customer detail and Analytics.
 * Tri-state facts use 1/0/null so they can be grouped without treating
 * unavailable evidence as a negative. Event clocks are never update times. */
function growthOperationalRewardFields(): array {
    $num=['type'=>'integer','minimum'=>0,'format'=>'int64','nullable'=>true];
    return [
        'native_reward_support'=>['type'=>'string','enum'=>['supported','unsupported','unavailable']],
        'native_reward_state'=>['type'=>'string','enum'=>['not_offered','reserved','pending','credited','released','unknown'],'nullable'=>true,
            'description'=>'Current Native verified reward claim state; unknown is not no reward.'],
        'native_reward_rule_id'=>$num,
        'native_reward_maximum_toman'=>$num+['description'=>'Original immutable promised maximum, not earned or credited.'],
        'native_reward_earned_toman'=>$num+['description'=>'Native qualified earned amount; null if unresolved or unknown.'],
        'native_reward_credited_toman'=>$num+['description'=>'Actual verified Wallet credit; null when unknown.'],
        'native_reward_credited_at_us'=>$num+['description'=>'Exact evidenced credit clock in UTC microseconds, if known.']
    ];
}
function growthOperationalEvidenceFields(string $kind): array {
    $flag=['type'=>'integer','minimum'=>0,'maximum'=>1,'nullable'=>true];
    $num=['type'=>'integer','minimum'=>0,'format'=>'int64','nullable'=>true];
    $clock=$num+['description'=>'Original evidenced epoch seconds; null when the event or clock is unknown.'];
    $micros=$num+['description'=>'Exact evidenced UTC epoch microseconds; null when unknown.'];
    $str=['type'=>'string','nullable'=>true];
    $out=['native_evidence_support'=>['type'=>'string','enum'=>['supported','unsupported'],
        'description'=>'Installed Native proof contract, not proof that this row is qualified.']];
    if ($kind==='orders') return $out+[
        'native_auto_renew'=>$flag+['description'=>'Current local consent on this order reference, not provider eligibility or a renewal event.'],
        'native_consent_since_us'=>$micros,'native_consent_start_known'=>$flag+['description'=>'1: exact recorded enable instant; 0: at most a retained lower-bound observation.'],
    ];
    $lifecycle=match($kind) {'payments'=>'payment_lifecycle','operations'=>'service_lifecycle',default=>null};
    if ($lifecycle===null) return [];
    $v=growthApiAudienceLifecycleVocabulary()[$lifecycle];
    foreach ($v['current'] as $name)
        $out['native_current_'.$name]=$flag+['description'=>'Native qualified current '.$name.' fact, distinct from historical events.'];
    foreach ($v['event'] as $name) {
        $out['native_event_'.$name]=$flag+['description'=>'Native evidenced '.$name.' event; may exist without a reliable original clock.'];
        $out['native_event_'.$name.'_at']=$clock;
    }
    if ($kind==='payments') return $out+[
        'native_payment_method'=>$str+['description'=>'Original pinned method, not current configuration.'],
        'native_payment_network'=>$str,
        'native_payment_network_known'=>$flag+['description'=>'0: unobserved incoming network; 1 with null network: known absence.'],
    ];
    return $out+[
        'native_order_id'=>$num,'native_original_plan_id'=>$num,
        'native_funded_toman'=>$num,'native_refunded_toman'=>$num,'native_retained_toman'=>$num,
        'native_successful_at_us'=>$micros,
        'native_subject_observed_at_us'=>$micros,'native_subject_admitted_at_us'=>$micros,
        'native_subject_ended'=>$flag,'native_subject_time_unlimited'=>$flag,'native_subject_volume_unlimited'=>$flag,
        'native_subject_remaining_seconds'=>$num,'native_subject_remaining_bytes'=>$num,
        'native_subject_time_ratio_remaining'=>$num,'native_subject_time_ratio_total'=>$num,
        'native_subject_volume_ratio_remaining'=>$num,'native_subject_volume_ratio_total'=>$num,
        'native_subject_auto_renew'=>$flag,'native_subject_consent_since_us'=>$micros,'native_subject_consent_start_known'=>$flag,
    ]+growthOperationalRewardFields();
}
