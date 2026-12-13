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
/** Atomic metadata readers belong to the stable boundary: do not load
 * replaceable updater code before admission. */
function growthGateReadState(string $dir,string $name): ?array {
    // Atomic replacements publish complete metadata. A reader may observe
    // either inode during rename; it must never read a partial write.
    $path=$dir.'/'.$name;
    for ($attempt=0;$attempt<3;$attempt++) {
        clearstatcache(true,$path);$before=@lstat($path);
        if ($before===false) {
            $entries=@scandir($dir);
            if ($entries!==false&&!in_array($name,$entries,true)) return null;
            continue;
        }
        $parent=@lstat($dir);
        if (!$parent||($before['mode']&0170000)!==0100000||($before['mode']&0077)!==0||
            $before['nlink']!==1||$before['uid']!==$parent['uid'])
            throw new RuntimeException('update_state_unavailable');
        $fp=@fopen($path,'rbe');
        if (!$fp) continue;
        try {
            $actual=fstat($fp);
            if (!$actual||$actual['dev']!==$before['dev']||$actual['ino']!==$before['ino']) continue;
            $raw=stream_get_contents($fp);
            $value=is_string($raw)?json_decode($raw,true,512,JSON_THROW_ON_ERROR):null;
            if (!is_array($value)) throw new RuntimeException('update_state_invalid');
            return $value;
        } finally {fclose($fp);}
    }
    throw new RuntimeException('update_state_unavailable');
}
/** Resolve the known-good control tree without loading mutable runtime
 * code. This is only used by trusted local recovery or the Owner's
 * authenticated maintenance screen, not by ordinary business entrypoints. */
function growthGateUpdateControlRoot(string $root,bool $resume=false): string {
    $dir=growthGateDirectory($root);
    if ($dir===null) return $root;
    $pending=growthGatePending($dir);
    if (!$pending&&!$resume) return $root;
    $op=growthGateReadState($dir,'update.json');
    if (!$pending&&($op===null||in_array($op['phase']??null,['complete','rolled_back'],true))) return $root;
    if ($pending) {
        $marker=growthGateReadState($dir,'activation.pending');
        // Other maintenance owners use their original trusted local path.
        if (($marker['kind']??null)!=='update_release') return $root;
        if (($marker['id']??null)!==($op['id']??null)||
            ($marker['target']??null)!==($op['before']['analytics_target']??null))
            throw new RuntimeException('runtime_update_control_identity_conflict');
    }
    if (!is_string($op['id']??null)||!preg_match('/^[a-f0-9]{32}$/D',$op['id']))
        throw new RuntimeException('runtime_update_control_identity_conflict');
    $before=$op['before']??[];
    $raw=$before['manifest_raw']??null;$sha=$before['manifest_sha256']??null;
    if (!is_string($raw)||!is_string($sha)||!hash_equals($sha,hash('sha256',$raw)))
        throw new RuntimeException('runtime_update_control_identity_conflict');
    $m=json_decode($raw,true,512,JSON_THROW_ON_ERROR);
    if (!is_array($m['members']??null)||!$m['members'])
        throw new RuntimeException('runtime_update_control_identity_conflict');
    $control=(isset($op['snapshot_ready'])||isset($op['prepared']))?$dir.'/update-'.$op['id'].'/previous':$root;
    if (realpath($control)!==$control)
        throw new RuntimeException('runtime_update_control_unavailable');
    if ($control!==$root) {
        $st=@lstat($control);$parent=@lstat($dir);
        if (!$st||!$parent||($st['mode']&0170000)!==0040000||($st['mode']&0077)!==0||$st['uid']!==$parent['uid'])
            throw new RuntimeException('runtime_update_control_unavailable');
    }
    foreach ($m['members'] as $name=>$record) {
        if (!is_string($name)||!preg_match('~^(?:[A-Za-z0-9_][A-Za-z0-9_.-]*/)*[A-Za-z0-9_][A-Za-z0-9_.-]*$~D',$name))
            throw new RuntimeException('runtime_update_control_identity_conflict');
        $path=$control.'/'.$name;clearstatcache(true,$path);$st=@lstat($path);
        if (!$st||($st['mode']&0170000)!==0100000||$st['nlink']!==1||realpath($path)!==$path||
            $st['size']!==($record['size']??null)||hash_file('sha256',$path)!==($record['sha256']??null))
            throw new RuntimeException('runtime_update_control_unavailable');
    }
    return $control;
}
function growthGateServingMetadata(string $dir): ?array {
    try {$state=growthGateReadState($dir,'serving.json');}
    catch(Throwable $e) {throw new RuntimeException('runtime_serving_state_invalid',0,$e);}
    if ($state===null) return null;
    if (($state['format_version']??null)!==1||
        !is_string($state['generation']??null)||!preg_match('/^[a-f0-9]{32}$/D',$state['generation'])||
        !is_string($state['runtime_sha256']??null)||!preg_match('/^[a-f0-9]{64}$/D',$state['runtime_sha256'])||
        !is_array($state['php_members']??null)||!array_is_list($state['php_members']))
        throw new RuntimeException('runtime_serving_state_invalid');
    $seen=[];
    foreach ($state['php_members'] as $name) {
        if (!is_string($name)||!preg_match('~^(?:[A-Za-z0-9_][A-Za-z0-9_.-]*/)*[A-Za-z0-9_][A-Za-z0-9_.-]*\.php$~D',$name)||
            (!in_array($name,['api.php','openapi.php','owner.php'],true)&&
                !str_starts_with($name,'src/')&&!str_starts_with($name,'scripts/'))||isset($seen[$name]))
            throw new RuntimeException('runtime_serving_state_invalid');
        $seen[$name]=true;
    }
    return $state;
}
const GROWTH_SERVING_SENTINEL="<?php return true;\n";
/** Cache a unique, private generation sentinel only after invalidating
 * affected PHP members in the actual serving SAPI. The sentinel is never
 * reused for a different activation. A CLI invalidation alone cannot
 * establish the identity served by PHP-FPM. */
function growthGateRefreshServing(string $root,string $dir): void {
    $state=growthGateServingMetadata($dir);
    if ($state===null) return; // Explicit adoption/activation has not published a generation.
    $marker=$dir.'/serving-'.$state['generation'].'.php';
    $fp=growthGateFile($dir,basename($marker));
    try {if (stream_get_contents($fp)!==GROWTH_SERVING_SENTINEL)
        throw new RuntimeException('runtime_serving_marker_invalid');}
    finally {fclose($fp);}
    $cache=filter_var(ini_get('opcache.enable'),FILTER_VALIDATE_BOOLEAN)&&
        (PHP_SAPI!=='cli'||filter_var(ini_get('opcache.enable_cli'),FILTER_VALIDATE_BOOLEAN));
    if ($cache) {
        if (!function_exists('opcache_get_status')||!function_exists('opcache_is_script_cached')||
            !function_exists('opcache_invalidate')||!is_array(@opcache_get_status(false)))
            throw new RuntimeException('runtime_serving_cache_unavailable');
        $disk=(string)ini_get('opcache.file_cache');
        $only=filter_var(ini_get('opcache.file_cache_only'),FILTER_VALIDATE_BOOLEAN);
        // With both caches enabled, disk-cache presence alone is not proof
        // that this FPM master invalidated its own shared memory cache.
        if ($disk!==''&&!$only) {
            $status=@opcache_get_status(true);
            if (!is_array($status)||!is_array($status['scripts']??null))
                throw new RuntimeException('runtime_serving_cache_unavailable');
            $cached=isset($status['scripts'][$marker]);
        } else $cached=@opcache_is_script_cached($marker);
        if (!$cached) {
            foreach ($state['php_members'] as $name) {
                $path=$root.'/'.$name;clearstatcache(true,$path);
                $wasCached=@opcache_is_script_cached($path);
                if (!@opcache_invalidate($path,true)&&($wasCached||is_file($path)))
                    throw new RuntimeException('runtime_serving_cache_invalidation_failed');
            }
            if ((require $marker)!==true) throw new RuntimeException('runtime_serving_marker_invalid');
        }
    }
    $GLOBALS['growth_runtime_serving']=['generation'=>$state['generation'],
        'runtime_sha256'=>$state['runtime_sha256']];
}
function growthGatePending(string $dir): bool {
    clearstatcache(true,$dir.'/activation.pending');
    if (@lstat($dir.'/activation.pending')!==false) return true;
    $entries=@scandir($dir);
    if ($entries===false||!is_executable($dir)||in_array('activation.pending',$entries,true))
        throw new RuntimeException('runtime_gate_storage_unavailable');
    return false;
}
/** Linux flock inheritance is shared by Native readers and the isolated
 * target-version schema worker. Never infer ownership from a PID or env. */
function growthGateInheritedLease($expectedFile,string $mode) {
    if (getenv('GROWTH_ACTIVATION_FD')!=='3'||PHP_SAPI!=='cli'||!in_array($mode,['READ','WRITE'],true))
        throw new RuntimeException('runtime_gate_child_lease_invalid');
    $lease=@fopen('php://fd/3','r');
    try {
        $actual=is_resource($lease)?fstat($lease):false;$expected=fstat($expectedFile);
        $info=@file_get_contents('/proc/self/fdinfo/3');
        if (!$actual||!$expected||$actual['dev']!==$expected['dev']||$actual['ino']!==$expected['ino']||
            !is_string($info)||preg_match('/^lock:\s+[0-9]+:\s+FLOCK\s+ADVISORY\s+'.$mode.'\s+-?[0-9]+\s+[0-9a-fA-F]+:[0-9a-fA-F]+:([0-9]+)\s+0\s+EOF\s*$/mD',$info,$match)!==1||
            $match[1]!==(string)$actual['ino'])
            throw new RuntimeException('runtime_gate_child_lease_invalid');
        $result=$lease;$lease=null;return $result;
    } finally {if (is_resource($lease)) fclose($lease);}
}
function growthGateAdmit(string $root): void {
    if (array_key_exists('growth_runtime_lease',$GLOBALS)) return;
    $dir=growthGateDirectory($root);
    if ($dir===null) {$GLOBALS['growth_runtime_lease']=null;return;}
    $fp=growthGateFile($dir,'activation.lock');
    $fd=getenv('GROWTH_ACTIVATION_FD');
    if ($fd!==false) {
        try {$lease=growthGateInheritedLease($fp,'READ');}
        finally {fclose($fp);}
        try {growthGateRefreshServing($root,$dir);}
        catch(Throwable $e) {fclose($lease);throw $e;}
        $GLOBALS['growth_runtime_lease']=$lease;
        return;
    }
    if (growthGatePending($dir)||!flock($fp,LOCK_SH|LOCK_NB)||growthGatePending($dir)) {
        fclose($fp);throw new RuntimeException('runtime_maintenance_in_progress');
    }
    // Do not explicitly unlock while a Native child may own the inherited
    // open-file-description. Closing the last descriptor releases it.
    try {growthGateRefreshServing($root,$dir);}
    catch(Throwable $e) {fclose($fp);throw $e;}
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
    if (PHP_SAPI!=='cli'||array_key_exists('growth_runtime_lease',$GLOBALS)||
        array_key_exists('growth_runtime_maintenance_root',$GLOBALS))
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
        $GLOBALS['growth_runtime_maintenance_root']=$root;
        $GLOBALS['growth_runtime_maintenance_lease']=$gate;
        try {$result=$action();}
        finally {unset($GLOBALS['growth_runtime_maintenance_root'],$GLOBALS['growth_runtime_maintenance_lease']);}
        if (!unlink($marker)) throw new RuntimeException('runtime_maintenance_marker_retained');
        growthGateSyncDirectory($dir);
        return $result;
    } finally {fclose($gate);fclose($operation);}
}
