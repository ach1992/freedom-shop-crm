<?php
declare(strict_types=1);

if (!array_key_exists('growth_runtime_lease',$GLOBALS)) {http_response_code(404);exit(1);}
require_once dirname(__DIR__).'/application.php';
require_once dirname(__DIR__).'/allocation.php';
ini_set('display_errors','0');
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$stage='arguments';
try {
    if (PHP_SAPI!=='cli'||$argc!==4)
        throw new RuntimeException('usage_php_prepare_allocation_config_spec_output');
    $stage='config';
    $config=growthConfig($argv[1]);
    $spec=@file_get_contents($argv[2]);
    if ($spec===false) throw new RuntimeException('allocation_spec_unreadable');
    $stage='allocation';
    $result=growthPrepareAllocation($config,json_decode($spec,false,512,JSON_THROW_ON_ERROR));
    $stage='output';
    growthWritePrivateManifest($argv[3],$result['manifest']);
    echo growthJson($result['summary']).PHP_EOL;
} catch (Throwable $error) {
    echo growthJson(['format_version'=>1,'ok'=>false,'error'=>growthError($error,$stage)]).PHP_EOL;
    exit(1);
}
