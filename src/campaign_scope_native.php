<?php
declare(strict_types=1);

/** Internal Native adapter helpers. The caller owns the consistent
 * read-only snapshot and supplies policy from the trusted CRM store.
 * This module neither grants operations authority nor mutates an audience. */
require_once __DIR__.'/runtime.php';

require_once __DIR__.'/audience_scope.php';

function growthCampaignScopeCounters(array $policy): array {
    return ['count'=>0,
        'protected_treatment'=>$policy['summary']['reservations_provided']?0:null,
        'protected_control'=>$policy['summary']['reservations_provided']?0:null,
        'test_accounts'=>$policy['summary']['test_accounts_provided']?0:null];
}
function growthCampaignScopeAdd(array &$counts,int $uid,array $policy): void {
    ++$counts['count'];
    $mask=$policy['reserved'][$uid]??0;
    if ($counts['protected_treatment']!==null && ($mask&1)) ++$counts['protected_treatment'];
    if ($counts['protected_control']!==null && ($mask&2)) ++$counts['protected_control'];
    if ($counts['test_accounts']!==null && isset($policy['tests'][$uid])) ++$counts['test_accounts'];
}

/** Count actual observed membership separately from Native delivery
 * preference/moderation. Preserve uncertainty in CRM policy evidence.
 * Hashes reconcile identity sets; they are private evidence, not authority.
 * The finite bound includes not-yet-registered UIDs. */
function growthCampaignScopeEvidence(mysqli $db,array $definition,int $now,array $policy,?string $purpose='marketing',?callable $observe=null): array {
    $recipient=achbotBroadcastRecipientPredicate($purpose);
    $resolved=achbotAudienceResolveReferences($db,$definition,$now);
    $definition=$resolved['definition'];
    $bound=growthAudienceUidBound($definition);
    $boundCounts=null;
    if ($bound!==null) {
        ksort($bound,SORT_NUMERIC);
        $boundCounts=growthCampaignScopeCounters($policy);
        $hash=hash_init('sha256');
        foreach ($bound as $uid=>$_) {
            growthCampaignScopeAdd($boundCounts,$uid,$policy);
            hash_update($hash,growthJson($uid)."\n");
        }
        $boundCounts['sha256']=hash_final($hash);
    }
    $members=growthCampaignScopeCounters($policy);
    $eligible=growthCampaignScopeCounters($policy);
    $unknown=growthCampaignScopeCounters($policy);
    $memberHash=hash_init('sha256');$eligibleHash=hash_init('sha256');
    // Native owns parameter-budget partitioning and three-valued
    // evaluation on the same physical user rows. Never reconstruct SQL
    // predicates or impose a CRM-specific maximum audience size.
    achbotAudienceVisit($db,$definition,$now,['fields'=>'('.$recipient.') AS deliverable'],
        static function(array $page) use($bound,$policy,&$members,&$eligible,&$unknown,$memberHash,$eligibleHash,$observe):bool {
            foreach ($page as $r) {
                if ($r['matched']===false) continue;
                $row=$r['id'];$uid=$r['userid'];
                if ($row<=0 || $uid<=0 || ($bound!==null && !isset($bound[$uid])))
                    throw new RuntimeException('campaign_scope_identity_mismatch');
                if ($r['matched']===null) {growthCampaignScopeAdd($unknown,$uid,$policy);continue;}
                $identity=growthJson([$row,$uid])."\n";
                growthCampaignScopeAdd($members,$uid,$policy);hash_update($memberHash,$identity);
                if ((int)$r['deliverable']===1) {
                    growthCampaignScopeAdd($eligible,$uid,$policy);hash_update($eligibleHash,$identity);
                }
                if ($observe!==null) $observe($uid,(int)$r['deliverable']===1);
            }
            return true;
        });
    $members['sha256']=hash_final($memberHash);$eligible['sha256']=hash_final($eligibleHash);
    return ['as_of'=>$now,'purpose'=>$purpose,'uid_upper_bound'=>$boundCounts,'observed_members'=>$members,
        'observed_deliverable'=>$eligible,'unknown_membership'=>$unknown,'policy_sha256'=>$policy['summary']['sha256'],
        'group_dependencies'=>$resolved['dependencies'],
        'membership_frozen'=>false,'launch_authorized'=>false];
}

/** Preview the current actor-private Native working definition, without
 * creating a send_list row or modifying a saved draft. The caller owns a
 * consistent read-only snapshot and authenticates the mapped actor. */
function growthCampaignBroadcastPreview(mysqli $db,int $actor,int $primary,array $working,int $now,array $policy): array {
    $facts=achbotBroadcastWorkingFacts($db,$actor,$primary,$working,$now);
    $scope=growthCampaignScopeEvidence($db,$facts['snapshot']['definition'],$now,$policy,$facts['job']['delivery_purpose']);
    if ($facts['count']!==$scope['observed_deliverable']['count'])
        throw new RuntimeException('campaign_scope_preview_mismatch');
    return ['working_key'=>$working['working_key'],'revision'=>$working['working_revision'],'token'=>$facts['token'],
        'scheduled'=>$facts['config']!==null,'scope'=>$scope,'audience_definition'=>$facts['snapshot']['definition']];
}
