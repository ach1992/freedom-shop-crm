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
