<?php
declare(strict_types=1);

/** Managed-byte transition, shared by update activation and compatible
 * code recovery. No release selection, schema change, or public authority. */
if (!function_exists('growthGateDirectory')) require_once __DIR__.'/runtime_gate.php';
require_once __DIR__.'/update_package.php';

function growthUpdateRequireDrain(string $root): void {
    if (($GLOBALS['growth_runtime_maintenance_root']??null)!==$root)
        throw new RuntimeException('update_managed_drain_required');
}

function growthUpdatePrivateTree(string $path): void {
    clearstatcache(true,$path);$stat=@lstat($path);
    if (realpath($path)!==$path||!$stat||($stat['mode']&0170000)!==0040000||
        ($stat['mode']&0077)!==0)
        throw new RuntimeException('update_private_tree_unavailable');
}

function growthUpdateFileMatches(string $path,array $record): bool {
    clearstatcache(true,$path);$stat=@lstat($path);
    return $stat!==false&&($stat['mode']&0170000)===0100000&&$stat['nlink']===1&&
        $stat['size']===$record['size']&&hash_equals($record['sha256'],(string)hash_file('sha256',$path));
}

function growthUpdateFileAbsent(string $path): bool {
    clearstatcache(true,$path);
    if (@lstat($path)!==false) return false;
    $parent=dirname($path);
    while (!is_dir($parent)) {
        if (@lstat($parent)!==false) throw new RuntimeException('release_runtime_parent_invalid');
        $parent=dirname($parent);
    }
    $entries=@scandir($parent);
    if ($entries===false) throw new RuntimeException('update_managed_path_unavailable');
    $relative=substr($path,strlen($parent)+1);
    if (in_array(explode('/',$relative,2)[0],$entries,true))
        throw new RuntimeException('update_managed_path_unavailable');
    return true;
}

function growthUpdateManagedMode(string $path): int {
    clearstatcache(true,$path);$st=@lstat($path);
    if (!$st||($st['mode']&0170000)!==0100000||$st['nlink']!==1)
        throw new RuntimeException('update_managed_source_unavailable');
    return $st['mode']&0777;
}
function growthUpdateAtomicTarget(string $path,string $scratch): void {
    $parent=dirname($path);
    while (!is_dir($parent)) {
        if (@lstat($parent)!==false) throw new RuntimeException('release_runtime_parent_invalid');
        $parent=dirname($parent);
    }
    $a=@stat($parent);$b=@stat($scratch);
    if (!$a||!$b||$a['dev']!==$b['dev'])
        throw new RuntimeException('update_managed_atomic_device_mismatch');
    if (!is_writable($parent)) throw new RuntimeException('update_managed_parent_not_writable');
}

/** Write verified bytes into private same-device scratch, then publish by rename.
 * The caller already verified the allowed previous destination identity.
 * Preserve an existing managed file's mode; new files use private mode. */
function growthUpdateCopyManaged(string $source,string $dest,array $record,int $mode,string $scratch,?array $prior=null): void {
    $in=@fopen($source,'rb');
    if (!$in) throw new RuntimeException('update_managed_source_unavailable');
    $dir=dirname($dest);$temp=false;
    try {
        $st=fstat($in);
        if (!$st||($st['mode']&0170000)!==0100000||$st['nlink']!==1||$st['size']!==$record['size'])
            throw new RuntimeException('update_managed_source_changed');
        growthUpdateAtomicTarget($dest,$scratch);
        $temp=tempnam($scratch,'replace-');
        if ($temp===false||dirname($temp)!==$scratch) throw new RuntimeException('update_managed_write_failed');
        $out=@fopen($temp,'wbe');
        if (!$out) throw new RuntimeException('update_managed_write_failed');
        try {
            $hash=hash_init('sha256');$size=0;
            while (!feof($in)) {
                $chunk=fread($in,65536);
                if ($chunk===false||($chunk===''&&!feof($in))) throw new RuntimeException('update_managed_read_failed');
                $n=strlen($chunk);
                if ($n>$record['size']-$size||fwrite($out,$chunk)!==$n)
                    throw new RuntimeException('update_managed_write_failed');
                hash_update($hash,$chunk);$size+=$n;
            }
            if ($size!==$record['size']||!hash_equals($record['sha256'],hash_final($hash))||
                !chmod($temp,$mode&0777)||!fflush($out)||!fsync($out))
                throw new RuntimeException('update_managed_copy_unverified');
        } finally {fclose($out);}
        if ($prior===null?!growthUpdateFileAbsent($dest):!growthUpdateFileMatches($dest,$prior))
            throw new RuntimeException('update_managed_transition_conflict');
        if (!rename($temp,$dest)) throw new RuntimeException('update_managed_replace_failed');
        growthGateSyncDirectory($dir);
        growthGateSyncDirectory($scratch);
    } finally {
        fclose($in);
        if (is_string($temp)&&is_file($temp)) @unlink($temp);
    }
}

function growthUpdateReplacementScratch(string $root,string $stage,string $backup): string {
    $gate=growthGateDirectory($root);
    growthUpdatePrivateTree($stage);growthUpdatePrivateTree($backup);
    if ($gate===null||!str_starts_with($stage,$gate.'/')||!str_starts_with($backup,$gate.'/')||
        $stage===$backup||str_starts_with($stage,$backup.'/')||str_starts_with($backup,$stage.'/'))
        throw new RuntimeException('update_managed_storage_conflict');
    $gateStat=lstat($gate);
    if (lstat($stage)['uid']!==$gateStat['uid']||lstat($backup)['uid']!==$gateStat['uid'])
        throw new RuntimeException('update_managed_storage_conflict');
    $scratch=$backup.'/.replacement-temp';
    if (!is_dir($scratch)&&@mkdir($scratch,0700)) growthGateSyncDirectory($backup);
    growthUpdatePrivateTree($scratch);
    // Only this private, operation-owned scratch area may contain temporary
    // files from an interrupted atomic copy. Never scan/delete live paths.
    $entries=@scandir($scratch);
    if ($entries===false) throw new RuntimeException('update_managed_scratch_unavailable');
    foreach ($entries as $name) {
        if (in_array($name,['.','..'],true)) continue;
        $path=$scratch.'/'.$name;$st=@lstat($path);
        if (!str_starts_with($name,'replace-')||!$st||($st['mode']&0170000)!==0100000||
            $st['nlink']!==1||!unlink($path))
            throw new RuntimeException('update_managed_scratch_unavailable');
    }
    growthGateSyncDirectory($scratch);
    return $scratch;
}

/** Capture known-good managed bytes before closing writer admission.
 * The exact source tree is checked again under exclusive drain before
 * changes. No live runtime file is written by this preparation. */
function growthUpdateSnapshotManaged(string $root,array $before,string $stage,string $backup): void {
    $scratch=growthUpdateReplacementScratch($root,$stage,$backup);
    if (!growthUpdateVerifyTree($root,$before)['verified'])
        throw new RuntimeException('update_installed_files_changed');
    foreach ($before['members'] as $name=>$record) {
        $source=growthUpdatePath($root,$name);
        $dest=growthUpdatePath($backup,$name,true);
        if (growthUpdateFileMatches($dest,$record)) continue;
        if (!growthUpdateFileAbsent($dest)) throw new RuntimeException('update_recovery_member_changed');
        growthUpdateCopyManaged($source,$dest,$record,growthUpdateManagedMode($source),$scratch);
    }
    if (!growthUpdateVerifyTree($backup,$before)['verified'])
        throw new RuntimeException('update_recovery_verification_failed');
}

/** Before any replacement, verify the exact source and target, reject
 * collisions with unmanaged content, and retain verified old bytes.
 * The returned preparation identity belongs in the durable update record
 * before calling the transition. The snapshot may be resumed before writes. */
function growthUpdatePrepareManaged(string $root,array $before,array $after,string $stage,string $backup): array {
    growthUpdateRequireDrain($root);
    $scratch=growthUpdateReplacementScratch($root,$stage,$backup);
    if (!growthUpdateVerifyTree($root,$before)['verified'])
        throw new RuntimeException('update_installed_files_changed');
    if (!growthUpdateVerifyTree($stage,$after)['verified'])
        throw new RuntimeException('release_stage_verification_failed');
    growthUpdateMigrationLineage($before,$after);
    foreach (array_diff_key($after['members'],$before['members']) as $name=>$record)
        if (!growthUpdateFileAbsent(growthUpdatePath($root,$name)))
            throw new RuntimeException('update_unmanaged_member_collision');
    // Only changed destinations need to support replacement.
    foreach (array_unique(array_merge(array_keys($before['members']),array_keys($after['members']))) as $name) {
        if (($before['members'][$name]??null)!==($after['members'][$name]??null))
            growthUpdateAtomicTarget(growthUpdatePath($root,$name),$scratch);
    }
    growthUpdateSnapshotManaged($root,$before,$stage,$backup);
    return ['format_version'=>1,'before'=>$before['runtime_sha256'],'after'=>$after['runtime_sha256']];
}

/** Apply or resume a prepared transition. Unknown bytes block all changes.
 * Every managed path may be at either known endpoint after an interruption;
 * unmanaged files are never overwritten or removed. Reverse is a byte-only
 * primitive, not authorization to roll back a migrated database. */
function growthUpdateTransitionManaged(string $root,array $before,array $after,string $stage,string $backup,
    array $prepared,bool $reverse=false): array {
    growthUpdateRequireDrain($root);
    $scratch=growthUpdateReplacementScratch($root,$stage,$backup);
    if ($prepared!==['format_version'=>1,'before'=>$before['runtime_sha256'],'after'=>$after['runtime_sha256']])
        throw new RuntimeException('update_managed_preparation_mismatch');
    if (!growthUpdateVerifyTree($backup,$before)['verified'])
        throw new RuntimeException('update_recovery_verification_failed');
    if (!growthUpdateVerifyTree($stage,$after)['verified'])
        throw new RuntimeException('release_stage_verification_failed');
    $from=$reverse?$after:$before;
    $to=$reverse?$before:$after;
    $source=$reverse?$backup:$stage;
    $fromSnapshot=$reverse?$stage:$backup;
    $paths=array_unique(array_merge(array_keys($from['members']),array_keys($to['members'])));
    foreach ($paths as $name) {
        $path=growthUpdatePath($root,$name);
        $a=$from['members'][$name]??null;$b=$to['members'][$name]??null;
        if ($a!==$b) growthUpdateAtomicTarget($path,$scratch);
        if (($a!==null&&growthUpdateFileMatches($path,$a))||($b!==null&&growthUpdateFileMatches($path,$b))||
            (($a===null||$b===null)&&growthUpdateFileAbsent($path))) continue;
        throw new RuntimeException('update_managed_transition_conflict');
    }
    foreach ($to['members'] as $name=>$record) {
        $path=growthUpdatePath($root,$name,true);
        if (growthUpdateFileMatches($path,$record)) continue;
        $prior=$from['members'][$name]??null;
        if ($prior!==null&&!growthUpdateFileMatches($path,$prior))
            throw new RuntimeException('update_managed_transition_conflict');
        if ($prior===null&&!growthUpdateFileAbsent($path))
            throw new RuntimeException('update_unmanaged_member_collision');
        $mode=$reverse?growthUpdateManagedMode(growthUpdatePath($backup,$name)):
            ($prior===null?0600:growthUpdateManagedMode(growthUpdatePath($fromSnapshot,$name)));
        growthUpdateCopyManaged(growthUpdatePath($source,$name),$path,$record,$mode,$scratch,$prior);
    }
    foreach (array_diff_key($from['members'],$to['members']) as $name=>$record) {
        $path=growthUpdatePath($root,$name);
        if (growthUpdateFileAbsent($path)) continue;
        if (!growthUpdateFileMatches($path,$record)) throw new RuntimeException('update_managed_transition_conflict');
        if (!unlink($path)) throw new RuntimeException('update_managed_remove_failed');
        growthGateSyncDirectory(dirname($path));
    }
    $result=growthUpdateVerifyTree($root,$to);
    if (!$result['verified']) throw new RuntimeException('update_managed_verification_failed');
    foreach (array_diff_key($from['members'],$to['members']) as $name=>$record)
        if (!growthUpdateFileAbsent(growthUpdatePath($root,$name)))
            throw new RuntimeException('update_managed_remove_failed');
    return $result;
}
