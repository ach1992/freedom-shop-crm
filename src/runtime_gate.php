<?php
declare(strict_types=1);

/** Small stable bootstrap: acquire before loading replaceable runtime code.
 * An unadopted installation has no gate. Once initialized, missing or
 * inaccessible private state is not evidence that admission is open. */
function growthGateDirectory(string $root,bool $create=false): ?string {
    $base=$root.'/config';$dir=$base.'/.crm-runtime';
    clearstatcache(true,$dir);
    $stat=@lstat($dir);
    if ($stat===false) {
        $entries=@scandir($base);
        if ($entries===false) {
            $rootEntries=@scandir($root);
            if (!$create&&$rootEntries!==false&&!in_array('config',$rootEntries,true)) return null;
            throw new RuntimeException('runtime_gate_storage_unavailable');
        }
        if (in_array('.crm-runtime',$entries,true)) throw new RuntimeException('runtime_gate_storage_unavailable');
        if (!$create) return null;
        $old=umask(0077);
        try {if (!@mkdir($dir,0700)&&!is_dir($dir)) throw new RuntimeException('runtime_gate_storage_unavailable');}
        finally {umask($old);}
        growthGateSyncDirectory($base);
        clearstatcache(true,$dir);$stat=@lstat($dir);
    }
    if (!$stat||($stat['mode']&0170000)!==0040000||($stat['mode']&0077)!==0||!is_readable($dir)||!is_executable($dir))
        throw new RuntimeException('runtime_gate_storage_unavailable');
    return $dir;
}
function growthGateFile(string $dir,string $name,bool $create=false) {
    $path=$dir.'/'.$name;
    clearstatcache(true,$path);$before=@lstat($path);
    if (!$before&&$create) {
        $old=umask(0077);
        try {$new=@fopen($path,'x+be');if (is_resource($new)) {fclose($new);growthGateSyncDirectory($dir);}}
        finally {umask($old);}
        clearstatcache(true,$path);$before=@lstat($path);
    }
    $parent=@lstat($dir);
    if (!$before||!$parent||($before['mode']&0170000)!==0100000||($before['mode']&0077)!==0||
        $before['nlink']!==1||$before['uid']!==$parent['uid'])
        throw new RuntimeException('runtime_gate_lock_unavailable');
    $fp=@fopen($path,'rbe');
    if (!is_resource($fp)) throw new RuntimeException('runtime_gate_lock_unavailable');
    $actual=fstat($fp);clearstatcache(true,$path);$after=@lstat($path);
    if (!$actual||!$after||$actual['dev']!==$before['dev']||$actual['ino']!==$before['ino']||
        $actual['dev']!==$after['dev']||$actual['ino']!==$after['ino']) {
        fclose($fp);throw new RuntimeException('runtime_gate_lock_changed');
    }
    return $fp;
}
function growthGateSyncDirectory(string $dir): void {
    $fp=@fopen($dir,'r');
    if (!$fp) throw new RuntimeException('runtime_maintenance_directory_sync_failed');
    try {if (!fsync($fp)) throw new RuntimeException('runtime_maintenance_directory_sync_failed');}
    finally {fclose($fp);}
}
function growthGatePending(string $dir): bool {
    clearstatcache(true,$dir.'/activation.pending');
    if (@lstat($dir.'/activation.pending')!==false) return true;
    $entries=@scandir($dir);
    if ($entries===false||!is_executable($dir)||in_array('activation.pending',$entries,true))
        throw new RuntimeException('runtime_gate_storage_unavailable');
    return false;
}
function growthGateAdmit(string $root): void {
    if (array_key_exists('growth_runtime_lease',$GLOBALS)) return;
    $dir=growthGateDirectory($root);
    if ($dir===null) {$GLOBALS['growth_runtime_lease']=null;return;}
    $fp=growthGateFile($dir,'activation.lock');
    $fd=getenv('GROWTH_ACTIVATION_FD');
    if ($fd!==false) {
        $lease=null;
        try {
            if ($fd!=='3'||PHP_SAPI!=='cli') throw new RuntimeException('runtime_gate_child_lease_invalid');
            $lease=@fopen('php://fd/3','r');
            $actual=is_resource($lease)?fstat($lease):false;$expected=fstat($fp);
            $info=@file_get_contents('/proc/self/fdinfo/3');
            if (!$actual||!$expected||$actual['dev']!==$expected['dev']||$actual['ino']!==$expected['ino']||
                !is_string($info)||preg_match('/^lock:\s+[0-9]+:\s+FLOCK\s+ADVISORY\s+READ\s+-?[0-9]+\s+[0-9a-fA-F]+:[0-9a-fA-F]+:([0-9]+)\s+0\s+EOF\s*$/mD',$info,$match)!==1||
                $match[1]!==(string)$actual['ino'])
                throw new RuntimeException('runtime_gate_child_lease_invalid');
            $GLOBALS['growth_runtime_lease']=$lease;$lease=null;
        } finally {fclose($fp);if (is_resource($lease)) fclose($lease);}
        return;
    }
    if (growthGatePending($dir)||!flock($fp,LOCK_SH|LOCK_NB)||growthGatePending($dir)) {
        fclose($fp);throw new RuntimeException('runtime_maintenance_in_progress');
    }
    // Do not explicitly unlock while a Native child may own the inherited
    // open-file-description. Closing the last descriptor releases it.
    $GLOBALS['growth_runtime_lease']=$fp;
}
function growthGateError(Throwable $error): array {
    $code=$error instanceof RuntimeException&&preg_match('/^runtime_[a-z0-9_]+$/D',$error->getMessage())?
        $error->getMessage():'runtime_gate_unavailable';
    return ['format_version'=>1,'ok'=>false,'error'=>['stage'=>'runtime_admission','code'=>$code]];
}
function growthGateCliAdmission(string $root): void {
    if (PHP_SAPI!=='cli') {http_response_code(404);exit;}
    try {growthGateAdmit($root);}
    catch (Throwable $e) {echo json_encode(growthGateError($e),JSON_THROW_ON_ERROR).PHP_EOL;exit(1);}
}
/** Serialize a trusted local CRM maintenance action, drain admitted requests
 * and retain the pending marker on failure. First gate initialization needs
 * a separately coordinated ingress/writer drain of unadopted predecessors. */
function growthGateMaintenance(string $root,array $identity,callable $action): mixed {
    if (PHP_SAPI!=='cli'||array_key_exists('growth_runtime_lease',$GLOBALS))
        throw new RuntimeException('runtime_maintenance_context_invalid');
    $dir=growthGateDirectory($root,true);
    $gate=growthGateFile($dir,'activation.lock',true);
    $operation=growthGateFile($dir,'maintenance.lock',true);
    try {
        if (!flock($operation,LOCK_EX|LOCK_NB)) throw new RuntimeException('runtime_maintenance_in_progress');
        $marker=$dir.'/activation.pending';
        $json=json_encode($identity,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES);
        if (growthGatePending($dir)) {
            $stat=@lstat($marker);
            if (!$stat||($stat['mode']&0170000)!==0100000||($stat['mode']&0077)!==0||$stat['nlink']!==1||
                @file_get_contents($marker)!==$json)
                throw new RuntimeException('runtime_maintenance_identity_conflict');
        } else {
            $old=umask(0077);
            try {
                $temporary=tempnam($dir,'pending-');
                if ($temporary===false||realpath(dirname($temporary))!==realpath($dir)) {
                    if (is_string($temporary)) @unlink($temporary);
                    throw new RuntimeException('runtime_maintenance_marker_failed');
                }
                try {
                    $fp=@fopen($temporary,'wbe');
                    if (!$fp) throw new RuntimeException('runtime_maintenance_marker_failed');
                    try {
                        if (fwrite($fp,$json)!==strlen($json)||!fflush($fp)||!fsync($fp))
                            throw new RuntimeException('runtime_maintenance_marker_failed');
                    } finally {fclose($fp);}
                    if (!rename($temporary,$marker)) throw new RuntimeException('runtime_maintenance_marker_failed');
                    growthGateSyncDirectory($dir);
                } finally {if (is_file($temporary)) @unlink($temporary);}
            } finally {umask($old);}
        }
        if (!flock($gate,LOCK_EX)) throw new RuntimeException('runtime_maintenance_drain_failed');
        $result=$action();
        if (!unlink($marker)) throw new RuntimeException('runtime_maintenance_marker_retained');
        growthGateSyncDirectory($dir);
        return $result;
    } finally {fclose($gate);fclose($operation);}
}
