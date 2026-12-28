<?php
declare(strict_types=1);

// Loaded by the existing isolated Native adapter. No customer entry or
// provisioning command is reachable from these administrative operations.
function growthTrialSupport(mysqli $db): string {
    if (!function_exists('achbotTrialOfferTransitionLocked') || !function_exists('achbotTrialOfferValidateTerms')
        || !function_exists('achbotTrialOfferReport') || !function_exists('achbotTrialOfferAudiencePreview'))
        return 'unsupported';
    try {
        $db->query('SELECT t.current_round,r.round_no,c.user_row_id,i.stage_key,g.id FROM trial_offers t,
            trial_offer_rounds r,trial_claims c,trial_interactions i,trial_offer_guard g LIMIT 0')->free();
        return 'supported';
    } catch (Throwable) {return 'unavailable';}
}
function growthTrialRow(array $r): array {
    return ['id'=>(int)$r['id'],'title'=>$r['name'],'revision'=>$r['revision'],
        'current_round'=>(int)$r['current_round']]+achbotTrialAdminTerms($r);
}
function growthTrialGet(mysqli $db,int $id,bool $lock=false): array {
    $row=achbotProviderRow($db,'SELECT * FROM trial_offers WHERE id=?'.($lock?' FOR UPDATE':''),'i',[$id]);
    if (!$row) throw new DomainException('trial_offer_stale');
    return growthTrialRow($row);
}
function growthTrialDraft(mysqli $db,?int $id): array {
    $offer=$id===null?null:growthTrialGet($db,$id);
    $terms=$offer===null?array_fill_keys(achbotTrialOfferTermKeys(),null):achbotTrialAdminTerms($offer);
    $terms['status']='paused';
    if (!$offer) {$terms['name']='';$terms['priority']=0;$terms['eligibility']='both';}
    return ['mode'=>'trial','id'=>$id,'revision'=>$offer['revision']??null,'title'=>$terms['name'],'terms'=>$terms,'field'=>null];
}
function growthTrialChoices(mysqli $db,array $draft): array {
    if (!in_array($draft['mode'],['campaign','broadcast','trial'],true)||growthTrialSupport($db)!=='supported') return [];
    if ($draft['mode']!=='trial') return ['trial_offers'=>array_map('growthTrialRow',achbotTrialOfferList($db))];
    $groups=$db->query('SELECT id,title FROM customer_segments WHERE archived_at IS NULL ORDER BY id')->fetch_all(MYSQLI_ASSOC);
    $plans=$db->query('SELECT p.id,p.title,p.server_id,s.title server_title FROM server_plans p
        JOIN server_info s ON s.id=p.server_id JOIN server_config sc ON sc.id=s.id JOIN server_categories c ON c.id=p.catid
        WHERE p.active=1 AND p.price=0 AND s.active=1 AND s.state=1 AND s.ucount>0 AND c.active=1 AND c.parent=0
        ORDER BY p.server_id,p.id')->fetch_all(MYSQLI_ASSOC);
    return ['trial_groups'=>$groups,'trial_plans'=>array_values(array_filter($plans,
        static fn($p)=>achbotSupportsPlan($db,(int)$p['id'],(int)$p['server_id'])))];
}
function growthTrialProof(mysqli $db,array $spec,int $now,bool $locked): array {
    $w=$spec['working'];$d=$w['draft'];
    if (!in_array($spec['action'],['apply','save'],true)||$spec['sample']!==null||
        ($d['terms']['status']??null)!=='paused'||$d['field']!==null)
        throw new DomainException('trial_offer_terms');
    if ($locked) achbotTrialOfferGuardLocked($db);
    $r=$d['id']===null?null:growthTrialGet($db,$d['id'],$locked);
    if (($r['revision']??null)!==$d['revision']) throw new DomainException('trial_offer_stale');
    $group=achbotTrialOfferValidateTerms($db,$d['terms'],$now,$locked);
    $proof=[$w['working_revision'],$group['revision'],$group['dependencies']??[]];
    return [substr(hash('sha256',growthJson(growthOpCanonical($proof))),0,24),$group];
}
function growthTrialReport(mysqli $db,array $q): array {
    $report=achbotTrialOfferReport($db,$q['id'],$q['round'],$q['days']??null);
    foreach ($report['dispatches'] as &$dispatch) {
        $dispatch['eligible_entries']=$dispatch['clicks'];unset($dispatch['clicks']);
    }
    return $report;
}

// The advisory intersection uses the authored audience, before message
// consent and stage-specific gates. Never substitute an offer's current round.
function growthTrialDestinations(mysqli $db,array $draft,array $definition,int $now,array $items): array {
    $out=[];$targets=[];$scopes=['benefit'=>$definition];
    if (!empty($draft['config']['trial']['offer_id'])) {
        $benefit=$draft['config']['trial'];
        $targets[]=['offer_id'=>$benefit['offer_id'],'offer_round'=>$benefit['round'],'source'=>'benefit'];
    }
    $messages=$draft['mode']==='broadcast'?[$draft]:array_column($draft['stages']??[],'message');
    foreach ($messages as $index=>$message) {
        $stage=$draft['stages'][$index]??null;
        $plan=$stage===null?null:($items[$stage['key']]??null);
        $scopes[$index]=$stage===null?$definition:(!empty($plan['terminal'])?null:($plan['snapshot']['definition']??null));
        foreach ($message['buttons']??[] as $row) foreach ($row as $button)
            if (($button['kind']??null)==='trial' && isset($button['offer_id']))
                $targets[]=['offer_id'=>$button['offer_id'],'offer_round'=>$button['offer_round']??null,'source'=>$index];
    }
    foreach ($targets as $target) {
        $id=$target['offer_id'];$round=$target['offer_round'];$scope=$scopes[$target['source']];
        $key=$id.':'.$round.':'.$target['source'];
        if (!isset($out[$key])) {
            $item=['offer_id'=>$id,'round'=>$round,'sources'=>[],'status'=>'unpinned'];
            if ($round!==null) {
                $r=achbotProviderRow($db,'SELECT current_round,revision,status FROM trial_offers WHERE id=?','i',[$id]);
                if (!$r || (int)$r['current_round']!==$round) $item['status']='stale';
                else {
                    $item['status']=$r['status'];
                    $item['audience']=$scope===null?null:achbotTrialOfferAudiencePreview($db,$id,$now,$r['revision'],$scope);
                }
            }
            $out[$key]=$item;
        }
        $out[$key]['sources'][]=$target['source'];
    }
    return array_values($out);
}
