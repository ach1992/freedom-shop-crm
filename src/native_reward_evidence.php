<?php
declare(strict_types=1);

// Read-only projection in the isolated Native snapshot. Native owns quote,
// award, money, successful delivery and resolution verification. CRM only
// correlates those facts with the exact retained claim and Wallet entry.
require_once __DIR__.'/native_source.php';
require_once __DIR__.'/operational_facts.php';

function growthNativeRewardLoad(mysqli $db): string {
    $support=growthNativeRewardSupport($db);
    if ($support==='supported') {
        // Cadence identity calls achbotServiceJson from the Native funding
        // contract even in a read-only original-award verification.
        require_once 'src/Services/Funding.php';
        require_once 'src/Finance/ServiceRewards.php';
        require_once 'src/Finance/ServiceConversionFacts.php';
        require_once 'src/Services/ResolutionFacts.php';
    }
    return $support;
}
function growthNativeRewardEmpty(string $support): array {
    $out=array_fill_keys(array_keys(growthOperationalRewardFields()),null);
    $out['native_reward_support']=$support;
    $out['native_reward_state']=$support==='supported'?'unknown':null;
    return $out;
}
function growthNativeRewardQuery(): string {
    // The Native lifecycle verifier also needs the refund ledger actor.
    // Reuse its original lifecycle projection rather than infer identity
    // from a resolution or treat an omitted actor as a zero-valued fact.
    $lifecycle=achbotServiceOriginalLifecycleProjection();
    return 'SELECT '.achbotServiceConversionColumns().','.$lifecycle['owner_row'].' owner_row,'.
        $lifecycle['refund_actor']." refund_actor,
        r.id redemption_id,r.discount_id reward_rule_id,r.userid redemption_uid,r.state usage_state,
        r.award_key,r.award_state,r.award_active_key,r.service_reward_toman,r.wallet_entry_id,
        w.id reward_entry,w.source_kind reward_kind,w.source_ref reward_ref,w.userid reward_uid,
        w.user_row_id reward_owner,w.leg reward_leg,w.delta_toman reward_delta,w.actor_userid reward_actor,
        TIMESTAMPDIFF(MICROSECOND,'1970-01-01 00:00:00',w.created_at) reward_credit_us
        FROM service_operations o".achbotServiceConversionJoins()."
        LEFT JOIN users u ON u.id=o.user_row_id AND u.userid=o.userid
        LEFT JOIN discount_redemptions r ON r.service_operation_id=o.id AND EXISTS
            (SELECT 1 FROM discounts pr WHERE pr.id=r.discount_id AND pr.rule_mode='reward')
        LEFT JOIN wallet_entries w ON w.id=r.wallet_entry_id
        WHERE o.id IN (/*REWARD_IDS*/) ORDER BY o.id";
}
function growthNativeRewardProof(array $row,int $nowUs): array {
    $out=growthNativeRewardEmpty('supported');
    try {
        $original=achbotServiceOriginalFacts($row);
        if ($original===null||!achbotServiceOriginalLifecycleValid($row,$original)) return $out;
        $quote=$original['quote'];$money=$original['money'];
        $uid=(int)$row['userid'];
        $fact=achbotServiceRewardQuoteFact($quote['request'],$uid,$row['command_kind']==='automatic_renewal');
        if ($fact===null) {
            if ($row['redemption_id']!==null) return $out;
            return array_replace($out,['native_reward_state'=>'not_offered','native_reward_maximum_toman'=>0,
                'native_reward_earned_toman'=>0,'native_reward_credited_toman'=>0]);
        }
        // Keep the independently verified immutable promise even when
        // actual claim or ledger evidence is missing or inconsistent.
        $out['native_reward_rule_id']=$fact['id'];
        $out['native_reward_maximum_toman']=$fact['reward'];
        if ($row['redemption_id']===null||(int)$row['reward_rule_id']!==$fact['id']||
            (int)$row['redemption_uid']!==$uid) return $out;
        $expected=achbotServiceRewardEarnedAmount($row,$quote,$fact);
        $amount=$expected>0?$expected:$fact['reward'];
        $state=$row['usage_state'];
        if ((int)$row['service_reward_toman']!==$amount||!in_array($state,['held','released','consumed'],true)) return $out;
        $success=achbotServiceFullSuccessFact($row);
        $full=$success!==null&&$success['successful_at_us']!==null&&$success['successful_at_us']<=$nowUs&&$success['net']===$fact['base'];
        $earned=$expected>0;
        if ($earned&&!$full) {
            // Only a Native partial resolution can replace full success.
            if ($row['resolution_kind']===null) return $out;
            $shape=achbotServiceResolutionShape($row,$quote['request']);
            if ($money['funded']!==1||$shape['amount']!==$money['refunded']||
                $shape['retained']!==(int)$row['recorded']) return $out;
        }
        achbotDiscountVerifyAward($fact,$uid,$row,$state==='released'?['released']:($earned?['earned']:['reserved']));
        if (($expected===0)!==($state==='released')) return $out;
        if ($state==='consumed') {
            if (!$earned||$row['wallet_entry_id']===null||(int)$row['reward_entry']!==(int)$row['wallet_entry_id']||
                $row['reward_kind']!=='wallet_service_reward'||$row['reward_ref']!==(string)$row['redemption_id']||
                (int)$row['reward_owner']!==(int)$row['user_row_id']||(int)$row['reward_uid']!==$uid||
                (int)$row['reward_delta']!==$amount||(int)$row['reward_leg']!==0||(int)$row['reward_actor']!==0) return $out;
            $clock=filter_var($row['reward_credit_us'],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
            $out['native_reward_credited_at_us']=$clock!==false&&$clock<=$nowUs?$clock:null;
        } elseif ($row['wallet_entry_id']!==null) return $out;
        return array_replace($out,[
            'native_reward_state'=>match($state) {'released'=>'released','consumed'=>'credited',default=>$earned?'pending':'reserved'},
            'native_reward_earned_toman'=>$expected,
            'native_reward_credited_toman'=>$state==='consumed'?$amount:0]);
    } catch (DomainException|JsonException|InvalidArgumentException|RuntimeException $error) {return $out;}
}
/** The page size bounds only SQL work, never caller population or result
 * size. Duplicate claims cannot overwrite or fabricate a known fact. */
function growthNativeRewardPage(mysqli $db,array $ids,string $support,int $nowUs): array {
    $out=[];
    foreach (array_chunk(array_values(array_unique($ids)),500) as $batch) {
        foreach ($batch as $id) $out[$id]=growthNativeRewardEmpty($support);
        if ($support!=='supported') continue;
        $query=str_replace('/*REWARD_IDS*/',implode(',',array_fill(0,count($batch),'?')),growthNativeRewardQuery());
        $stmt=achbotProviderStatement($db,$query,str_repeat('i',count($batch)),$batch);
        try {$rows=$stmt->get_result()->fetch_all(MYSQLI_ASSOC);} finally {$stmt->close();}
        $unique=[];$ambiguous=[];
        foreach ($rows as $row) {
            $id=(int)$row['id'];
            if (isset($unique[$id])) $ambiguous[$id]=true;
            $unique[$id]=$row;
        }
        foreach (achbotServiceConversionRetainedPage($db,array_values(array_diff_key($unique,$ambiguous))) as $row)
            $out[(int)$row['id']]=growthNativeRewardProof($row,$nowUs);
    }
    return $out;
}
