<?php
declare(strict_types=1);
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$input=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
$socket=$input['socket'];
if (!is_file(dirname($socket).'/.achbot-access-db') || basename($socket)!=='mysql.sock')
    throw new RuntimeException('fixture_socket_required');
$native=$input['native'];
require_once $native.'/src/Finance/PromotionDrafts.php';
require_once $native.'/src/Broadcast/WorkingDraft.php';
require_once $native.'/src/Telegram/Presentation.php';
require_once __DIR__.'/../../src/planning.php';
require_once __DIR__.'/../../src/campaign_scope_native.php';

function check(bool $ok,string $label): void {if (!$ok) throw new RuntimeException('fixture: '.$label);}
function tx(mysqli $db,callable $fn,bool $readonly=false): mixed {
    $db->begin_transaction($readonly?MYSQLI_TRANS_START_READ_ONLY:0);
    try {$r=$fn();$db->commit();return $r;}
    catch(Throwable $e) {$db->rollback();throw $e;}
}
function rejects(callable $fn,string $code): void {
    try {$fn();} catch(DomainException $e) {check($e->getMessage()===$code,'expected '.$code.' got '.$e->getMessage());return;}
    throw new RuntimeException('expected rejection: '.$code);
}
function digestRows(mysqli $db): string {
    $all=[];
    foreach (['customer_segments','promotion_admin_drafts','discounts','send_list','broadcast_automations','broadcast_recipients','users'] as $table)
        $all[$table]=$db->query('SELECT * FROM '.$table)->fetch_all(MYSQLI_ASSOC);
    return hash('sha256',growthJson($all));
}
$db=growthConnect($input['source']);
$config=$input['crm'];
$now=time();$actor=9002;$primary=9001;
// Public authoring examples must remain valid against the actual Native
// definition owner; discovery never substitutes an independent evaluator.
require_once __DIR__.'/../../src/api_contract.php';
$vocabulary=growthApiAudienceVocabulary();
foreach (array_merge($vocabulary['simple'],$vocabulary['rich']) as $example)
    achbotAudienceValidate($example,$now);
echo "PASS public Native audience vocabulary validation\n";

$document=json_decode('{"format_version":1,"reservations":[{"campaign_id":"existing-pilot","instance":"fixture","treatment":[1001,1002],"control":[1003,1999]}],"test_accounts":[9001]}');
growthPlanningImport($config,$document);
$policy=growthPlanningPolicy($config);$policyBefore=$policy['summary']['sha256'];
$definition=['kind'=>'all','conditions'=>[
    ['kind'=>'any','conditions'=>[['kind'=>'users','ids'=>[1001]],['kind'=>'users','ids'=>[1002,1004]]]],
    ['kind'=>'users','ids'=>[1001,1002,1999]],
    ['kind'=>'everyone']]];
$before=digestRows($db);
$scope=tx($db,fn()=>growthCampaignScopeEvidence($db,$definition,$now,$policy),true);
check($scope['uid_upper_bound']['count']===2 && $scope['uid_upper_bound']['protected_control']===0,'finite nested bound');
check($scope['observed_members']['count']===2 && $scope['observed_deliverable']['count']===1,'separate marketing consent');
check($scope['observed_members']['protected_treatment']===2 && !$scope['launch_authorized'] && !$scope['membership_frozen'],'scope not authority');
$dynamic=tx($db,fn()=>growthCampaignScopeEvidence($db,['kind'=>'any','conditions'=>[
    ['kind'=>'users','ids'=>[1001]],['kind'=>'everyone']]],$now,$policy),true);
check($dynamic['uid_upper_bound']===null && $dynamic['observed_members']['protected_control']===1,'dynamic not fixed');
$absent=tx($db,fn()=>growthCampaignScopeEvidence($db,['kind'=>'users','ids'=>[1999]],$now,$policy),true);
check($absent['uid_upper_bound']['protected_control']===1 && $absent['observed_members']['count']===0,'unregistered protected identity');
$unknown=tx($db,fn()=>growthCampaignScopeEvidence($db,$definition,$now,growthValidatePlanningPolicy($config,json_decode('{"format_version":1}'))),true);
check($unknown['uid_upper_bound']['protected_control']===null && $unknown['observed_members']['test_accounts']===null,'unknown not zero');
$large=['kind'=>'users','ids'=>array_merge([1001,1002],range(100000,165535))];
$largeScope=tx($db,fn()=>growthCampaignScopeEvidence($db,$large,$now,$policy),true);
check($largeScope['uid_upper_bound']['count']===65538 && $largeScope['observed_members']===$scope['observed_members']
    && $largeScope['observed_deliverable']===$scope['observed_deliverable'],'native execution budget partitioning');
check(digestRows($db)===$before,'read-only audience evidence');
echo "PASS native scope: nested bounds, dynamic scope, unregistered identities, unknown coverage, native consent, oversized native parameter plan, no write\n";

function applyDraft(mysqli $db,array $draft,int $actor,int $primary,int $now,string $action='apply'): int {
    $key=bin2hex(random_bytes(16));$revision=bin2hex(random_bytes(16));
    $row=['draft_key'=>$key,'revision'=>$revision,'state'=>'open','draft'=>$draft];
    $preview=tx($db,function()use($db,$actor,$primary,$row,$action,$now){
        achbotPromotionDraftActor($db,$actor,$primary,false);
        return achbotPromotionDraftFacts($db,$row,$actor,$action,$now,false);
    },true);
    check($preview['count']===2 && is_string($preview['token']),'native no-write draft preview');
    tx($db,fn()=>achbotPromotionDraftWriteLocked($db,$actor,$primary,$key,null,$revision,$draft));
    check(achbotPromotionDraftPreview($db,$actor,$primary,$key,$action,$now)['token']===$preview['token'],'stored preview parity');
    $lease=null;
    if ($draft['id']===null && in_array($draft['mode'],['coupon','gift'],true)) {
        $lease=achbotDiscountCodeLease($db,$draft['code']);
        check((int)achbotProviderRow($db,'SELECT GET_LOCK(?,0) AS acquired','s',[$lease])['acquired']===1,'native code lease');
    }
    try {
        $id=tx($db,fn()=>achbotPromotionDraftApplyLocked($db,$actor,$primary,$key,$action,$preview['token'],$now));
        $replay=tx($db,fn()=>achbotPromotionDraftApplyLocked($db,$actor,$primary,$key,$action,$preview['token'],$now));
        check($id===$replay && $id>0,'native apply receipt replay');
        return $id;
    } finally {if ($lease!==null) achbotProviderRow($db,'SELECT RELEASE_LOCK(?) AS released','s',[$lease]);}
}
$segment=['id'=>null,'revision'=>null,'mode'=>'segment','title'=>'CRM fixture exact cohort','definition'=>$definition];
$sid=applyDraft($db,$segment,$actor,$primary,$now);
$original=achbotSegmentRead($db,$sid,$now);
$segment['id']=$sid;$segment['revision']=$original['revision'];$segment['title']='CRM fixture reviewed cohort';
check(applyDraft($db,$segment,$actor,$primary,$now)===$sid,'segment update');
rejects(fn()=>tx($db,fn()=>achbotPromotionDraftFacts($db,['draft_key'=>str_repeat('a',32),'revision'=>str_repeat('b',32),'state'=>'open','draft'=>$segment],$actor,'apply',$now,false),true),'promotion_draft_target_changed');
$campaign=achbotPromotionAdminDraft(null,'campaign',$now);
$campaign['title']='CRM fixture offer';$campaign['type']='percent';$campaign['amount']=40;
$campaign['config']['segments']=[$sid];$campaign['config']['routes']=['standard'];$campaign['config']['scope']=['plans'=>[7]];
$campaign['config']['volume']=['kind'=>'fixed','value'=>2];
$campaign['start']=$now-10;$campaign['end']=$now+3600;
$rid=applyDraft($db,$campaign,$actor,$primary,$now,'activate');
$rule=achbotPromotionAdminRule($db,$rid,'campaign');
$plan=achbotProviderRow($db,'SELECT * FROM server_plans WHERE id=7');
$base=['kind'=>'BUY','variant'=>'standard','price'=>100,'days'=>30,'volume'=>2,'plan_id'=>7,'server_id'=>2,'order_id'=>0,'quantity'=>1];
$fact=tx($db,fn()=>achbotPromotionEvaluateLocked($db,$rule,1001,$base,$plan,$now));
check($fact!==null && $fact['saving']===40 && $fact['volume']===4 && $fact['base_volume']===2,'native commercial calculation');
check(tx($db,fn()=>achbotPromotionEvaluateLocked($db,$rule,1003,$base,$plan,$now))===null,'protected control outside offer');
$coupon=achbotPromotionAdminDraft(null,'coupon',$now);
$coupon['title']='CRM fixture coupon';$coupon['code']='CRM_FIXTURE';$coupon['type']='percent';$coupon['amount']=10;$coupon['config']['segments']=[$sid];
$couponId=applyDraft($db,$coupon,$actor,$primary,$now,'activate');
check(achbotPromotionAdminRule($db,$couponId,'coupon')['hash_id']==='CRM_FIXTURE','coupon native readback');
echo "PASS native segment create/edit, stale rejection, campaign and coupon apply receipts, exact offer audience and Native discount/bonus calculation\n";

function makeBroadcast(int $sid,?array $schedule=null): array {
    $draft=achbotBroadcastWorkingDraft();
    $text='Fixture offer <40%> & 2 GiB';
    $draft['title']='CRM fixture';
    $draft['group']='seg_'.$sid;
    $draft['content']=array_replace($draft['content'],['type'=>'text','text'=>$text,
        'text_html'=>\AchBot\Telegram\Presentation\incomingHtml($text,[])]);
    $draft['buttons']=[[['kind'=>'buy','text'=>'View offer']]];
    $draft['tracking']=3600;$draft['attribution']=7200;$draft['schedule']=$schedule;
    return achbotPromotionWorkingState($draft);
}
$working=makeBroadcast($sid);
$before=digestRows($db);
$preview=tx($db,fn()=>growthCampaignBroadcastPreview($db,$actor,$primary,$working,$now,$policy),true);
check($preview['scope']['observed_deliverable']['count']===1 && digestRows($db)===$before,'true no-write broadcast preview');
check(achbotBroadcastWorkingPreview($db,$actor,$primary,$working,$now)['token']===$preview['token'],'native preview parity');
check($working['draft']['content']['text_html']==='Fixture offer &lt;40%&gt; &amp; 2 GiB','native message escaping');
// Explicit save owns a durable native working draft, not a send_list row.
tx($db,fn()=>achbotPromotionWorkingSaveLocked($db,$actor,$primary,$working));
$saved=achbotPromotionDraftRead($db,$actor,$primary,$working['working_key']);
check($saved['state']==='open' && $saved['mode']==='broadcast' &&
    (int)achbotProviderRow($db,'SELECT COUNT(*) AS n FROM send_list')['n']===0,'saved working draft is not dispatch');
$draft=$working['draft'];$draft['title']='CRM fixture revised';
$working=achbotPromotionWorkingState($draft,$saved);
rejects(fn()=>tx($db,fn()=>achbotBroadcastWorkingConfirmLocked($db,$actor,$primary,$working,$preview['token'],$now)),'broadcast_preview_stale');
$preview=tx($db,fn()=>growthCampaignBroadcastPreview($db,$actor,$primary,$working,$now,$policy),true);
// Test-only external preference change between preview and admission.
$db->query("UPDATE users SET marketing_consent=1,marketing_revision=marketing_revision+1,marketing_changed_at=UTC_TIMESTAMP(6) WHERE userid=1002");
rejects(fn()=>tx($db,fn()=>achbotBroadcastWorkingConfirmLocked($db,1001,$primary,$working,$preview['token'],$now)),'promotion_admin_unauthorized');
$confirmed=tx($db,fn()=>achbotBroadcastWorkingConfirmLocked($db,$actor,$primary,$working,$preview['token'],$now));
check($confirmed['kind']==='dispatch','native immediate admission');
$id=$confirmed['id'];
check(tx($db,fn()=>achbotBroadcastWorkingConfirmLocked($db,$actor,$primary,$working,$preview['token'],$now))===$confirmed,'receipt replay');
$receipt=achbotPromotionDraftRead($db,$actor,$primary,$working['working_key']);
check($receipt['state']==='applied' && (int)$receipt['result_id']===$id,'native durable receipt');
$r=achbotBroadcastOutcomeCounts($db,$id);
check($r['total']===2 && $r['counts']['pending']===2,'actual frozen membership after preview');
$job=achbotProviderRow($db,'SELECT * FROM send_list WHERE id=?','i',[$id]);
check($job['text_html']===$draft['content']['text_html'] && achbotBroadcastHasPurchaseButton($job) &&
    achbotAdDispatchWindows($job)===['track'=>3600,'attribute'=>7200],'native exact content, CTA and tracking');
echo "PASS working draft preview/save, escaped content, CTA/tracking, stale and unauthorized denial, actual frozen admission, receipt replay; membership can change within selected UID bound\n";

$schedule=['mode'=>'schedule','start_at'=>$now+60,'period_seconds'=>0,'grace_seconds'=>120,'cooldown_seconds'=>0];
$scheduled=makeBroadcast($sid,$schedule);
$review=tx($db,fn()=>growthCampaignBroadcastPreview($db,$actor,$primary,$scheduled,$now,$policy),true);
check($review['scheduled'] && $review['scope']['observed_deliverable']['count']===2,'native schedule preview');
$admitted=tx($db,fn()=>achbotBroadcastWorkingConfirmLocked($db,$actor,$primary,$scheduled,$review['token'],$now));
check($admitted['kind']==='rule','native automation receipt');
$automation=$admitted['id'];
check(tx($db,fn()=>achbotBroadcastWorkingConfirmLocked($db,$actor,$primary,$scheduled,$review['token'],$now))===$admitted,'native automation replay');
check(achbotAutomationSlice($db,$primary,$now+60),'native schedule admission');
check(!achbotAutomationSlice($db,$primary,$now+60),'same occurrence not replayed');
$occ=achbotProviderRow($db,'SELECT id FROM send_list WHERE automation_id=? AND occurrence_at=?','ii',[$automation,$now+60]);
check($occ!==null && achbotBroadcastOutcomeCounts($db,(int)$occ['id'])['total']===2,'native occurrence readback');
// New Native contract also supports scheduled essential service notices.
$db->query("UPDATE users SET marketing_consent=0,marketing_revision=marketing_revision+1,marketing_changed_at=UTC_TIMESTAMP(6) WHERE userid=1002");
$serviceDraft=achbotBroadcastWorkingDraft();
$serviceDraft['title']='Fixture service notice';$serviceDraft['group']='seg_'.$sid;
$serviceDraft['purpose']='service';$serviceDraft['content']=array_replace($serviceDraft['content'],
    ['type'=>'text','text'=>'Scheduled service maintenance','text_html'=>'Scheduled service maintenance']);
$serviceDraft['buttons']=[];$serviceDraft['schedule']=array_replace($schedule,['start_at'=>$now+120]);
$service=achbotPromotionWorkingState($serviceDraft);
$serviceReview=tx($db,fn()=>growthCampaignBroadcastPreview($db,$actor,$primary,$service,$now,$policy),true);
check($serviceReview['scheduled'] && $serviceReview['scope']['purpose']==='service' &&
    $serviceReview['scope']['observed_deliverable']['count']===2,'native service purpose and preference');
$serviceRule=tx($db,fn()=>achbotBroadcastWorkingConfirmLocked($db,$actor,$primary,$service,$serviceReview['token'],$now));
check($serviceRule['kind']==='rule' && achbotAutomationSlice($db,$primary,$now+120),'native scheduled service admission');
$serviceJob=achbotProviderRow($db,'SELECT * FROM send_list WHERE automation_id=? AND occurrence_at=?','ii',[$serviceRule['id'],$now+120]);
check($serviceJob!==null && $serviceJob['delivery_purpose']==='service' && achbotAdDispatchWindows($serviceJob)===null &&
    achbotBroadcastOutcomeCounts($db,(int)$serviceJob['id'])['total']===2,'service occurrence, no advertising tracking');
echo "PASS native scheduled service purpose and native delivery preference; no tracking\n";
check(growthPlanningPolicy($config)['summary']['sha256']===$policyBefore,'CRM policy unchanged');
echo "PASS native one-time schedule and actual occurrence readback; repeated slice does not duplicate; CRM reservations unchanged\n";
$walletIds=[];
foreach (['gift','topup'] as $mode) {
    $d=achbotPromotionAdminDraft(null,$mode,$now);
    $d['title']='Native historical '.$mode;$d['type']='amount';$d['amount']=100;
    if ($mode==='gift') $d['code']='NATIVE_FIXTURE_HISTORICAL_GIFT';
    $d['config']['segments']=[$sid];
    $walletId=applyDraft($db,$d,$actor,$primary,$now,'activate');
    foreach (['end','archive'] as $action) {
        $current=achbotPromotionAdminRule($db,$walletId,$mode);
        tx($db,fn()=>achbotPromotionAdminStateLocked($db,$actor,$primary,$walletId,$action,substr(achbotPromotionRuleRevision($current),0,24),$now));
    }
    $walletIds[$mode]=$walletId;
}
echo "RESULT ".growthJson(['segment'=>$sid,'campaign'=>$rid,'coupon'=>$couponId,'broadcast'=>$id,'automation'=>$automation,'occurrence'=>(int)$occ['id'],'gift'=>$walletIds['gift'],'topup'=>$walletIds['topup'],'service_rule'=>$serviceRule['id'],'service_dispatch'=>(int)$serviceJob['id']])."\n";
