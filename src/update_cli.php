<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli'||!isset($root)) {http_response_code(404);exit(1);}
require_once __DIR__.'/update_operation.php';
mysqli_report(MYSQLI_REPORT_ERROR|MYSQLI_REPORT_STRICT);
$stage='update_input';
try {
    if ($argc<3) throw new RuntimeException('usage_php_update_config_command');
    $configPath=realpath($argv[1]);
    if ($configPath===false||!is_file($configPath)) throw new RuntimeException('config_unreadable');
    $config=growthConfig($configPath);$action=$argv[2];
    if (in_array($action,['adopt','adopt-release'],true)) {
        $active=growthUpdateOperation($root);
        if ($active!==null&&!growthUpdateTerminal($active)) throw new RuntimeException('update_operation_active');
    }
    if (in_array($action,['status','check'],true)&&$argc===3) {
        $stage='update_'.$action;
        $result=$action==='status'?['ok'=>true,'installed'=>growthUpdateInstalled($root,$config)]:growthUpdateCheck($root,$config);
        $result['operation']=growthUpdateOperationView($root);
    } elseif ($action==='adopt'&&$argc===5) {
        $stage='update_adoption';$raw=file_get_contents($argv[3]);
        if (!is_string($raw)) throw new RuntimeException('release_manifest_unavailable');
        $result=['ok'=>true,'installed'=>growthUpdateAdopt($root,$config,$raw,$argv[4])];
    } elseif (in_array($action,['adopt-release','start'],true)&&$argc===4) {
        $stage=$action==='start'?'update_start':'update_adoption';
        $id=filter_var($argv[3],FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if ($id===false) throw new RuntimeException('release_identity_invalid');
        if ($action==='adopt-release') $result=['ok'=>true,'installed'=>growthUpdateAdoptOfficial($root,$config,$id)];
        else {
            $op=growthUpdateBegin($root,$config,growthReleaseResolve($id));
            growthUpdateLaunch($root,$configPath,$op['id']);
            $result=['ok'=>true,'operation'=>growthUpdateOperationView($root)];
        }
    } elseif (($argc===4&&in_array($action,['run','continue','rollback','worker'],true))||
        ($argc===5&&in_array($action,['worker','rollback'],true))) {
        $stage='update_'.$action;
        $launch=$argc===5?$argv[4]:null;
        // 'worker' is the internal detached entrypoint; 'run' is the
        // documented foreground command and intentionally claims its attempt.
        if ($action==='worker'&&$launch===null) throw new RuntimeException('update_worker_launch_identity_required');
        if ($action==='continue') growthUpdateLaunch($root,$configPath,$argv[3]);
        elseif ($action==='rollback') growthUpdateRollback($root,$configPath,$argv[3],$launch);
        else growthUpdateRun($root,$configPath,$argv[3],launch:$launch);
        $result=['ok'=>true,'operation'=>growthUpdateOperationView($root)];
    } else throw new RuntimeException('usage_php_update_config_command');
} catch(Throwable $e) {$result=['ok'=>false,'error'=>growthError($e,$stage)];}
echo growthJson(['format_version'=>GROWTH_FORMAT]+$result).PHP_EOL;
exit($result['ok']?0:1);
