<?php
declare(strict_types=1);
require_once __DIR__.'/../src/runtime_gate.php';
require_once __DIR__.'/../src/runtime.php';
require_once __DIR__.'/../src/schema_migrations.php';
ini_set('display_errors','stderr');
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$db=null;
try {
    if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
    if ($argc!==3||!in_array($argv[2],['status','apply'],true))
        throw new RuntimeException('usage_php_migrate_config_status_or_apply');
    $config=growthConfig($argv[1]);
    foreach ($config['instances'] as $key=>$instance) growthValidateInstance((string)$key,$instance,$config['analytics']);
    $db=growthConnect($config['analytics']);
    $items=growthSchemaMigrationStatus($db);
    if ($argv[2]==='apply') {
        $connection=array_intersect_key($config['analytics'],array_flip(['host','port','socket','database']));
        $items=growthGateMaintenance(dirname(__DIR__),['kind'=>'schema_migration','target'=>hash('sha256',growthJson($connection))],
            fn()=>growthSchemaMigrate($db));
    }
    $result=['format_version'=>GROWTH_FORMAT,'ok'=>true,'migrations'=>$items];
} catch (Throwable $e) {
    $result=['format_version'=>GROWTH_FORMAT,'ok'=>false,'error'=>growthError($e,'schema_migration')];
} finally {if ($db!==null) $db->close();}
echo growthJson($result).PHP_EOL;
exit($result['ok']?0:1);
