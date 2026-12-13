<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
ini_set('display_errors','stderr');
require_once __DIR__.'/../src/runtime_gate.php';
$root=dirname(__DIR__);
try {
    $action=$argv[2]??'';
    $dir=growthGateDirectory($root);
    // Hold the update-operation lock before resolving a worker/recovery
    // tree, including when an interrupted preparation has no snapshot yet.
    if ($dir!==null&&in_array($action,['worker','continue','run','rollback','adopt','adopt-release'],true)) {
        $lock=growthGateFile($dir,'update.lock',true);
        if (!flock($lock,LOCK_EX|LOCK_NB)) {fclose($lock);throw new RuntimeException('update_worker_active');}
        $GLOBALS['growth_update_control_lock']=$lock;
    }
    if (in_array($action,['status','check','start'],true)) {
        try {growthGateAdmit($root);}
        catch(RuntimeException $e) {
            if ($action==='start'||$e->getMessage()!=='runtime_maintenance_in_progress') throw $e;
            // While the backup is being prepared, no mutable code can be
            // loaded safely without admission. The stable local status
            // still reports the exact operation identity and phase.
            $op=$dir===null?null:growthGateReadState($dir,'update.json');
            if ($op!==null&&!isset($op['snapshot_ready'])&&!isset($op['prepared'])) {
                if ($action!=='status') throw $e;
                echo json_encode(['format_version'=>1,'ok'=>true,'operation'=>[
                    'id'=>$op['id'],'phase'=>$op['phase'],'maintenance_pending'=>true,'error'=>$op['error']??null]]).PHP_EOL;
                exit;
            }
        }
    }
    $control=growthGateUpdateControlRoot($root,in_array($action,['worker','continue','run','rollback'],true));
    require $control.'/src/update_cli.php';
} catch(Throwable $e) {
    $code=$e instanceof RuntimeException&&preg_match('/^[a-z][a-z0-9_]+$/D',$e->getMessage())?
        $e->getMessage():'update_control_unavailable';
    echo json_encode(['format_version'=>1,'ok'=>false,'error'=>['stage'=>'update_control','code'=>$code]]).PHP_EOL;
    exit(1);
}
