<?php
declare(strict_types=1);

if (!array_key_exists('growth_runtime_lease',$GLOBALS)) {http_response_code(404);exit(1);}
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once dirname(__DIR__).'/local_maintenance.php';
ini_set('display_errors','0');
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$stage='arguments';
try {
    if (!(($argc===3&&$argv[2]==='status')||($argc===4&&in_array($argv[2],['import','export'],true))||($argc===5&&$argv[2]==='import'&&str_starts_with($argv[4],'--operation-id='))))
        throw new RuntimeException('usage_php_campaign_measurements_config_status_import_or_export_file');
    $stage='config';$config=growthConfig($argv[1]);$stage='measurement_store';
    if ($argv[2]==='import') {
        $raw=@file_get_contents($argv[3]);
        if ($raw===false) throw new RuntimeException('measurement_input_unreadable');
        $import=growthLocalImportCli($config,'measurement',json_decode($raw,false,512,JSON_THROW_ON_ERROR),$argc===5?substr($argv[4],15):null);
        if (!$import['ok']) {echo growthJson(['format_version'=>1]+$import).PHP_EOL;exit(1);}
        $summary=$import['summary'];
    } else {
        $rows=growthMeasurementLoad($config);$summary=growthMeasurementSummary($rows);
        if ($argv[2]==='export') growthWritePrivateJson($argv[3],growthMeasurementDocument($rows),'measurement');
    }
    echo growthJson(['format_version'=>1,'ok'=>true,'command'=>$argv[2],'measurement_registry'=>$summary]+(isset($import)?['operation_id'=>$import['operation_id']]:[])).PHP_EOL;
} catch(Throwable $e) {
    echo growthJson(['format_version'=>1,'ok'=>false,'error'=>growthError($e,$stage)]).PHP_EOL;exit(1);
}
