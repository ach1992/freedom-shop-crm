<?php
declare(strict_types=1);
require_once __DIR__.'/../src/runtime_gate.php';
growthGateCliAdmission(dirname(__DIR__));

if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/../src/economics_store.php';
ini_set('display_errors','0');
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$stage='arguments';
try {
    if (!(($argc===3&&$argv[2]==='status')||($argc===4&&in_array($argv[2],['import','export'],true))))
        throw new RuntimeException('usage_php_economic_scenarios_config_status_import_or_export_file');
    $stage='config';$config=growthConfig($argv[1]);$stage='economic_store';
    if ($argv[2]==='import') {
        $raw=@file_get_contents($argv[3]);
        if ($raw===false) throw new RuntimeException('economic_input_unreadable');
        $summary=growthEconomicImport($config,json_decode($raw,false,512,JSON_THROW_ON_ERROR));
    } else {
        $models=growthEconomicLoad($config);$summary=growthEconomicSummary($models);
        if ($argv[2]==='export') growthWritePrivateJson($argv[3],growthEconomicDocument($models),'economic');
    }
    echo growthJson(['format_version'=>1,'ok'=>true,'command'=>$argv[2],'economic_scenarios'=>$summary]).PHP_EOL;
} catch (Throwable $e) {
    echo growthJson(['format_version'=>1,'ok'=>false,'error'=>growthError($e,$stage)]).PHP_EOL;
    exit(1);
}
