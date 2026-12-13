<?php
declare(strict_types=1);

if (!array_key_exists('growth_runtime_lease',$GLOBALS)) {http_response_code(404);exit(1);}
if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once dirname(__DIR__).'/local_maintenance.php';
ini_set('display_errors','stderr');
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
try {
    if ($argc!==2) throw new RuntimeException('usage_php_maintenance_config_json_on_stdin');
    $result=growthLocalDispatch(growthConfig($argv[1]),stream_get_contents(STDIN));
} catch(Throwable $e) {$result=['ok'=>false,'error'=>growthError($e,'local_maintenance')];}
echo growthJson(['format_version'=>GROWTH_FORMAT]+$result).PHP_EOL;
exit($result['ok']?0:1);
