<?php
declare(strict_types=1);
// Only owned, disposable Native fixture. Never load an installed bot config.
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$input=json_decode(stream_get_contents(STDIN),true,512,JSON_THROW_ON_ERROR);
$socket=$input['socket'];
if (!is_file(dirname($socket).'/.achbot-access-db') || basename($socket)!=='mysql.sock' ||
    $input['source']['socket']!==$socket)
    throw new RuntimeException('fixture_socket_required');
$native=$input['native'];
// Disposable test-only key for Native payment evidence encryption.
$GLOBALS['telegramWebhookSecret']=bin2hex(random_bytes(32));
require_once __DIR__.'/../../src/runtime.php';
require_once $native.'/src/Broadcast/Automation.php';
require_once $native.'/src/Finance/WalletPromotions.php';
$db=growthConnect($input['source']);
try {
    if ($input['kind']==='schedule') {
        $r=['first'=>achbotAutomationSlice($db,9001,$input['due']),
            'repeat'=>achbotAutomationSlice($db,9001,$input['due'])];
    } elseif ($input['kind']==='campaign_stages') {
        require_once $native.'/src/Broadcast/CampaignStages.php';
        $t=time();$actor=9002;$primary=9001;
        $draft=achbotPromotionAdminDraft(null,'campaign',$t);
        $draft['title']='Linked stage read fixture';$draft['type']='percent';$draft['amount']=5;
        $draft['start']=$t+60;$draft['end']=$t+300;$draft['remaining']=8;
        $draft['config']['segments']=[$input['segment']];$draft['config']['routes']=['standard'];
        $first=achbotCampaignStageNew();$second=achbotCampaignStageNew(true,$first['key']);
        $second['timing']['value']=60;
        foreach ([&$first,&$second] as &$stage) {
            $stage['message']['title']=$stage['conditions']===null?'Initial stage':'Reminder stage';
            $stage['message']['content']=array_replace($stage['message']['content'],['type'=>'text','text'=>$stage['message']['title'],
                'text_html'=>$stage['message']['title']]);
            $stage['message']['buttons']=[];
        }
        unset($stage);
        $draft['stages']=[$first,$second];
        $key=bin2hex(random_bytes(16));$revision=bin2hex(random_bytes(16));
        $db->begin_transaction();
        try {achbotPromotionDraftWriteLocked($db,$actor,$primary,$key,null,$revision,$draft);$db->commit();}
        catch (Throwable $e) {$db->rollback();throw $e;}
        $preview=achbotPromotionDraftPreview($db,$actor,$primary,$key,'activate',$t);
        $db->begin_transaction();
        try {$id=achbotPromotionDraftApplyLocked($db,$actor,$primary,$key,'activate',$preview['token'],$t);$db->commit();}
        catch (Throwable $e) {$db->rollback();throw $e;}
        $records=achbotCampaignStageRecords($db,$id);
        if (!achbotAutomationSlice($db,$primary,$t+60)) throw new RuntimeException('fixture_stage_admission');
        $rule=(int)$records[$first['key']]['rule']['id'];
        $occ=achbotProviderRow($db,'SELECT id FROM send_list WHERE automation_id=? AND state IN (1,2,3,4)','i',[$rule]);
        if ($occ===null) throw new RuntimeException('fixture_stage_occurrence_missing');
        $r=['campaign'=>$id,'first_rule'=>$rule,'first_key'=>$first['key'],'second_key'=>$second['key'],'occurrence'=>(int)$occ['id']];
    } elseif ($input['kind']==='gift') {
        // Test actual Native credit and notification intent, never send it.
        $db->begin_transaction();
        try {
            $r=achbotWalletGiftRedeemLocked($db,1001,991001,$input['code'],time(),9001);
            $db->commit();
        } catch (Throwable $e) {$db->rollback();throw $e;}
    } else throw new RuntimeException('fixture_kind_invalid');
    echo growthJson($r).PHP_EOL;
} finally {$db->close();}
