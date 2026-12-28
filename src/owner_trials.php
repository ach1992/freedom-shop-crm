<?php
declare(strict_types=1);

// Presentation only. All commands still enter the registered campaign dispatcher.
function growthOwnerTrialTerms(): array {
    $id=growthApiInteger(1);
    $clock=['type'=>'integer','nullable'=>true,'owner_nullable_number'=>true];
    $fields=['name'=>['type'=>'string','owner_exact_text'=>true,'owner_label'=>'Offer name'],
        'group_id'=>$id+['owner_label'=>'Audience group ID'],
        'server_id'=>$id+['owner_label'=>'Server ID'],'plan_id'=>$id+['owner_label'=>'Free plan ID'],
        'volume_bytes'=>$id+['owner_label'=>'Volume (bytes)'],'duration_seconds'=>$id+['owner_label'=>'Duration (seconds)'],
        'eligibility'=>growthApiEnum(['first','regrant','both'])+['description'=>'First trial, previous trial recipients, or both. A previous purchase alone is not a trial.'],
        'priority'=>['type'=>'integer','description'=>'Higher priority wins. The smaller offer ID breaks ties.'],
        'starts_at'=>$clock+['owner_label'=>'Start (UTC seconds)'],'ends_at'=>$clock+['owner_label'=>'End (UTC seconds)'],
        'status'=>['type'=>'string','owner_retained'=>true]];
    return growthApiObject($fields,array_keys($fields))+['owner_flat'=>true,'owner_label'=>'Offer terms'];
}

function growthOwnerTrialChoices(string $name,array $value): string {
    $raw=$value['_trial_choices']??null;
    if (!is_string($raw)) return '';
    try {$choices=growthOwnerConsoleObject($raw);}catch(Throwable){return '';}
    $out=growthOwnerHidden([$name.'[_trial_choices]'=>$raw]);
    foreach (['trial_offers'=>'Destination','trial_groups'=>'Audience group','trial_plans'=>'Free plan'] as $key=>$label) {
        if (!is_array($choices->$key??null)) continue;
        $out.='<template data-trial-catalog="'.growthOwnerEscape($key).'"><label class="field"><span>'.$label.'</span><select><option value="">Choose '.strtolower($label).'</option>';
        if ($key==='trial_offers') $out.='<option value="0" data-round="0">Public trial</option>';
        foreach ($choices->$key as $row) {
            if (!is_object($row)||!isset($row->id)||!is_numeric($row->id)) continue;
            $caption='#'.$row->id.' · '.($row->title??$row->name??'');
            if ($key==='trial_offers') {
                if (!isset($row->current_round)) continue;
                $caption.=' · Round '.$row->current_round.' · '.($row->status??'Unknown');
            }
            if ($key==='trial_plans') $caption.=' · Server #'.($row->server_id??'Unknown');
            $out.='<option value="'.growthOwnerEscape($row->id).'" data-round="'.growthOwnerEscape($row->current_round??'').
                '" data-server="'.growthOwnerEscape($row->server_id??'').'">'.growthOwnerEscape($caption).'</option>';
        }
        $out.='</select></label></template>';
    }
    return $out;
}

function growthOwnerTrialDetail(string $csrf,string $instance,int $id,array $detail,bool $coordinate,?array $context): string {
    $offer=(array)($detail['offer']??$detail);
    $round=(int)($offer['current_round']??0);
    $html='<div class="page-heading"><div><h1>'.growthOwnerEscape($offer['name']??$offer['title']??'Trial offer').'</h1><p class="muted">'.
        growthOwnerEscape($instance).' · Offer #'.$id.' · Round '.$round.'</p></div>'.growthOwnerCampaignState('trial',$offer).'</div><div class="actions">';
    if ($round>0) $html.=growthOwnerCampaignCall($csrf,$instance,['operation'=>'report','kind'=>'trial','id'=>$id,'round'=>$round],'Round report',$context,true);
    if ($coordinate) {
        $html.=growthOwnerCampaignCall($csrf,$instance,['operation'=>'prepare','mode'=>'trial','id'=>$id],'Edit offer',$context);
        $actions=match($offer['status']??null){'open'=>['pause'=>'Review pause'],'paused'=>['resume'=>'Review opening'],default=>[]};
        foreach ($actions+['regrant'=>'Review new round'] as $action=>$label)
            $html.=growthOwnerCampaignCall($csrf,$instance,['operation'=>'transition','mode'=>'trial','transition'=>$action,
                'id'=>$id,'action'=>'preview','operation_id'=>bin2hex(random_bytes(16))],$label,$context);
    }
    $html.='</div><p class="muted">Edits and new rounds leave the offer paused. Open it separately. Reselect any pinned buttons for a new round.</p>'.
        '<div class="campaign-split"><section class="campaign-panel"><h2>Stored terms</h2>'.
        growthOwnerCampaignFacts($offer,['group_id'=>'Audience group ID','server_id'=>'Server ID','plan_id'=>'Free plan ID',
            'volume_bytes'=>'Volume (bytes)','duration_seconds'=>'Duration (seconds)','eligibility'=>'Trial history','priority'=>'Priority',
            'starts_at'=>'Start (UTC seconds)','ends_at'=>'End (UTC seconds)']).'</section><section class="campaign-panel"><h2>Current audience preview</h2>';
    $audience=(array)($detail['audience']??[]);
    if ($audience) $html.=growthOwnerCampaignFacts($audience,['eligible'=>'Eligible','overlap'=>'Overlapping','winner'=>'Winning offer',
        'unknown'=>'Unknown','plan_available'=>'Plan available']);
    else $html.='<p class="notice">Audience preview unavailable.</p>';
    return $html.'<p class="muted">Assumes the offer is open and in its window. Membership is checked again at confirmation.</p></section></div>'.
        growthOwnerDetails('Exact offer and audience evidence',$detail);
}

function growthOwnerTrialReport(string $csrf,string $instance,array $q,array $report,?array $context): string {
    $id=(int)$q['id'];$round=(int)($report['round']??$q['round']??0);
    $total=(array)($report['total']??[]);$after=(array)($report['after_provision']??[]);$entries=(array)($report['entries']??[]);
    $html='<div class="panel-heading"><h2>Round '.$round.'</h2><div class="actions">'.
        growthOwnerCampaignCall($csrf,$instance,['operation'=>'detail','mode'=>'trial','id'=>$id],'Current offer',$context);
    if ($round>1) $html.=growthOwnerCampaignCall($csrf,$instance,array_replace($q,['round'=>$round-1]),'Previous round',$context);
    $html.='</div></div><div class="overview-kpis campaign-kpis">'.
        growthOwnerCampaignNumber('Eligible entries',$entries['clicks']??null,'Authenticated entries only').
        growthOwnerCampaignNumber('Claims',$total['claims']??null,'Recorded in this round').
        growthOwnerCampaignNumber('Provisioned',$total['provisioned']??null,'Verified service creation').
        growthOwnerCampaignNumber('Delivered',$after['delivered']??null,'Acknowledged service delivery').'</div>'.
        '<section class="campaign-panel"><h2>Observed purchases after claim</h2>'.
        growthOwnerCampaignFacts($total,['paid_customers'=>'Paying customers','paid_purchases'=>'Purchases','paid_amount'=>'Paid (Toman)',
            'paid_unknown'=>'Unknown purchase evidence','pending'=>'Pending claims','failed'=>'Failed claims','unknown'=>'Unknown claims','attribution_unknown'=>'Unknown attribution']).
        '<p class="muted">Observed conversion uses all claims. Provisioning windows below use verified service creation. Neither proves incremental lift.</p>';
    $conversion=(array)($total['conversion']??[]);
    if (($conversion['denominator']??0)>0) $html.='<p>Observed conversion · '.growthOwnerFormatNumber($conversion['numerator']).' / '.growthOwnerFormatNumber($conversion['denominator']).
        ' ('.number_format(100*$conversion['numerator']/$conversion['denominator'],2).'%)'.(empty($conversion['complete'])?' · Incomplete evidence':'').'</p>';
    $html.='</section><section class="campaign-panel"><h2>After verified provisioning</h2>'.
        growthOwnerCampaignFacts($after,['denominator'=>'Verified services','missing_clock'=>'Missing verification time']).
        '<div class="table-wrap campaign-table" tabindex="0" role="region" aria-label="Observed purchase windows"><table><thead><tr><th>Window</th><th>Customers</th><th>Purchases</th><th>Paid (Toman)</th><th>Attributed (Toman)</th><th>Unknown</th><th>Unknown attribution</th></tr></thead><tbody>';
    foreach ($after['windows']??[] as $length=>$window) {
        $w=(array)$window;$html.='<tr><th scope="row">'.((string)$length==='0'?'All observed':growthOwnerEscape($length).' days').'</th>';
        foreach (['customers','purchases','amount','attributed','unknown','attribution_unknown'] as $key)
            $html.='<td>'.growthOwnerFormatNumber($w[$key]??null).'</td>';
        $html.='</tr>';
    }
    $html.='</tbody></table></div><p class="muted">Overlapping windows must not be added together.</p></section>';
    foreach (['claim_sources'=>'Claim sources','campaigns'=>'Campaign evidence','unattributed'=>'Unattributed claims','dispatches'=>'Dispatch evidence'] as $key=>$label)
        if (!empty($report[$key])) $html.='<details class="campaign-panel"><summary>'.$label.'</summary>'.growthOwnerReadable($report[$key]).'</details>';
    return $html;
}

function growthOwnerTrialComparison(string $csrf,array $result): string {
    $data=(array)($result['trial_comparison']??[]);
    if (empty($data['rows'])) return '';
    $html='<section class="campaign-panel"><h2>Trial observations by assignment</h2><p class="muted">Each row retains its source and dispatch. Use the assigned treatment and control comparison to evaluate lift.</p>';
    $html.=growthOwnerCampaignFacts($data,['distinct_destinations'=>'Distinct dispatch destinations','reported_destinations'=>'Reported',
        'conflicting_snapshots'=>'Conflicting snapshots','complete'=>'Complete evidence']);
    if (isset($data['observed_events'])) $html.=growthOwnerCampaignFacts((array)$data['observed_events'],[
        'eligible_entries'=>'Eligible entries','claims'=>'Claims','provisioned'=>'Provisioned']);
    $html.='<p class="muted">Dispatch purchases cover all observed time after provisioning, independently of the assignment window. Revenue is not summed across offers.</p>';
    foreach ($data['rows'] as $row) {
        $r=(array)$row;
        foreach ($r['trial_offers']??[] as $offer) {
            $o=(array)$offer;
            $html.='<h3>'.growthOwnerEscape($r['instance']??'Unknown').' · '.growthOwnerEscape($r['campaign_id']??'Unknown').' · Dispatch #'.growthOwnerEscape($r['broadcast_id']??'Unknown').'</h3>'.
                growthOwnerCampaignFacts($o,['kind'=>'Destination','offer_id'=>'Offer','round'=>'Round','status'=>'Evidence']);
            if (isset($o['dispatch'])) $html.=growthOwnerCampaignFacts((array)$o['dispatch'],['eligible_entries'=>'Eligible entries','unique_entrants'=>'Unique entrants','claims'=>'Claims',
                'provisioned'=>'Verified services','paid_customers'=>'Paying customers','paid_amount'=>'Paid (Toman)']);
            if (isset($r['instance'],$o['offer_id'],$o['round'])&&($o['kind']??null)==='pinned')
                $html.=growthOwnerCampaignCall($csrf,$r['instance'],['operation'=>'report','kind'=>'trial','id'=>(int)$o['offer_id'],'round'=>(int)$o['round']],'Open round report');
        }
    }
    return $html.'</section>';
}
