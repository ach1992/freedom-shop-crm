<?php
declare(strict_types=1);
require_once __DIR__.'/../src/runtime_gate.php';
growthGateCliAdmission(dirname(__DIR__));


require_once __DIR__.'/../src/application.php';
ini_set('display_errors','stderr');
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$stage='arguments';
try {
    if ($argc<3 || !isset(growthApiCommands()[$argv[2]]))
        throw new RuntimeException('usage_php_growth_config_command_optional_instance');
    [$program,$path,$command]=$argv;
    $stage='config';$config=growthConfig($path);
    // Without a Token, existing trusted local administration (including
    // Cron) retains its filesystem authority for non-coordination commands.
    $token=getenv('GROWTH_API_TOKEN');
    $principal=null;
    if ($token!==false||in_array($command,['campaign_operations','operations'],true)) {
        $stage='auth';$principal=growthAuthenticate($config,$token===false?'':$token);
    }
    if ($command==='operations') {
        if ($argc!==4) throw new RuntimeException('operation_instance_required');
        $selected=$argv[3];$stage='intent_input';$q=growthIntentInput(stream_get_contents(STDIN));
        $stage='auth';$config=growthPrincipalScope($config,$principal,$selected,'coordinate');
        $result=growthOperationRun($config,$selected,$q,$principal['instances'][$selected],true);
        echo growthJson($result).PHP_EOL;
        exit($result['ok']?0:1);
    }
    if ($command==='campaign_operations') {
        if ($argc!==4) throw new RuntimeException('operation_instance_required');
        $selected=$argv[3];$stage='operation_input';$q=growthOperationInput(stream_get_contents(STDIN));
        $stage='auth';$capability=growthOperationCapability($q);
        $config=growthPrincipalScope($config,$principal,$selected,$capability);
        $result=growthOperationRun($config,$selected,$q,$capability==='coordinate'?$principal['instances'][$selected]:null);
        echo growthJson($result).PHP_EOL;
        exit($result['ok']?0:1);
    }
    $stage='arguments';
    $measurement=in_array($command,['measurements','outcomes','experiment_review','campaign_journey'],true);
    $hasDays=in_array($command,['outcomes','experiment_review','campaign_journey'],true);
    $cohortDays=null;$customerQuery=null;
    if ($command==='intelligence'&&$argc>3&&str_starts_with($argv[$argc-1],'--days=')) {
        $cohortDays=growthCohortDays(substr(array_pop($argv),7));--$argc;
    }
    if (in_array($command,['customer','customers','purchased_volume','decision_intelligence','catalogue','analytics','commercial_quote','audience_preview','capabilities','experiment_review'],true)&&$argc>3&&str_starts_with($argv[$argc-1],'--query=')) {
        $customerQuery=substr(array_pop($argv),8);--$argc;
    }
    if (in_array($command,['analytics','commercial_quote','audience_preview'],true)&&$customerQuery==='-') $customerQuery=stream_get_contents(STDIN);
    $offset=$hasDays?4:3;
    if ($argc>$offset+($measurement?2:1)||($hasDays&&$argc<4))
        throw new RuntimeException('invalid_arguments');
    $days=$hasDays?growthMeasurementDays($argv[3]):null;
    $stage='config';
    if ($principal!==null) {
        $stage='auth';
        $config=growthPrincipalScope($config,$principal,$argv[$offset]??null,growthApiCommands()[$command]['authorization']);
    }
    $result=growthRun($config,$command,$argv[$offset]??null,$days,$measurement?($argv[$offset+1]??null):null,$cohortDays,$customerQuery);
} catch (Throwable $error) {
    $result=['format_version'=>GROWTH_FORMAT,'ok'=>false,'error'=>growthError($error,$stage)];
}
echo growthJson($result).PHP_EOL;
exit($result['ok']?0:1);
