<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
require_once __DIR__.'/../src/update_state.php';
ini_set('display_errors','stderr');
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$stage='update_input';
try {
    $root=dirname(__DIR__);
    if ($argc<3) throw new RuntimeException('usage_php_update_config_status_check_adopt_adopt_release');
    $config=growthConfig($argv[1]);$action=$argv[2];
    if (in_array($action,['status','check'],true)&&$argc===3) {
        $stage='update_'.$action;
        $result=$action==='status'?['ok'=>true,'installed'=>growthUpdateInstalled($root,$config)]:growthUpdateCheck($root,$config);
    } elseif ($action==='adopt'&&$argc===5) {
        $stage='update_adoption';$raw=file_get_contents($argv[3]);
        if (!is_string($raw)) throw new RuntimeException('release_manifest_unavailable');
        $result=['ok'=>true,'installed'=>growthUpdateAdopt($root,$config,$raw,$argv[4])];
    } elseif ($action==='adopt-release'&&$argc===4) {
        $stage='update_adoption';
        $id=filter_var($argv[3],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($id===false) throw new RuntimeException('release_identity_invalid');
        $result=['ok'=>true,'installed'=>growthUpdateAdoptOfficial($root,$config,$id)];
    } else throw new RuntimeException('usage_php_update_config_status_check_adopt_adopt_release');
} catch(Throwable $e) {$result=['ok'=>false,'error'=>growthError($e,$stage)];}
echo growthJson(['format_version'=>GROWTH_FORMAT]+$result).PHP_EOL;
exit($result['ok']?0:1);
