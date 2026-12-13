<?php
declare(strict_types=1);
require_once __DIR__.'/../src/runtime_gate.php';
growthGateCliAdmission(dirname(__DIR__));

require_once __DIR__.'/../src/planning.php';
ini_set('display_errors','0');
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$stage='arguments';
try {
    if (PHP_SAPI!=='cli'||!(($argc===3&&$argv[2]==='status')||($argc===4&&in_array($argv[2],['import','export'],true))))
        throw new RuntimeException('usage_php_planning_policy_config_status_import_or_export_file');
    $stage='config';$config=growthConfig($argv[1]);
    $stage='planning_store';
    if ($argv[2]==='import') {
        $raw=@file_get_contents($argv[3]);
        if ($raw===false) throw new RuntimeException('planning_input_unreadable');
        $summary=growthPlanningImport($config,json_decode($raw,false,512,JSON_THROW_ON_ERROR));
    } else {
        $document=growthPlanningLoad($config);
        $summary=growthValidatePlanningPolicy($config,$document)['summary'];
        if ($argv[2]==='export') growthWritePrivateJson($argv[3],$document,'planning');
    }
    echo growthJson(['format_version'=>1,'ok'=>true,'command'=>$argv[2],'planning_policy'=>$summary]).PHP_EOL;
} catch (Throwable $e) {
    echo growthJson(['format_version'=>1,'ok'=>false,'error'=>growthError($e,$stage)]).PHP_EOL;
    exit(1);
}
